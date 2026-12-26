import CommonCrypto
import Darwin
import Foundation
import Security
#if canImport(UIKit)
import UIKit
#endif

/// In-process HTTP/1.1 loopback server on `127.0.0.1` (ephemeral port) for
/// ReelFlux stream playback:
/// - HLS `.m3u8` master and media playlist rewriting (`#EXT-X-KEY`, `#EXT-X-MAP`,
///   `#EXT-X-MEDIA`, variant/segment URIs, query propagation, local key delivery)
///   with custom upstream HTTP headers
/// - ShortMax 1024-byte header parsing and AES-128-CBC (IV `shortmax00000000`,
///   PKCS#7) segment decryption (`mode == "shortmax"` or auto-detected by magic)
/// - DramaBox chunked HTTP `Range` (`206 Partial Content` / `200` / `HEAD`) MP4
///   sample-table AES-128-ECB decryption (`mode == "dramabox"`)
///
/// Protected by a random per-process 16-byte hex token; requests without a
/// valid token receive `403 Forbidden`.
final class ReelfluxLocalStreamServer: NSObject, @unchecked Sendable {
    static let shared = ReelfluxLocalStreamServer()

    enum StreamMode: String {
        case hls = "hls"
        case shortmax = "shortmax"
        case dramabox = "dramabox"

        static func parse(_ raw: String?) -> StreamMode? {
            guard let raw else { return nil }
            switch raw.trimmingCharacters(in: .whitespacesAndNewlines).lowercased() {
            case "hls", "plain":
                return .hls
            case "shortmax", "shortmax-ts":
                return .shortmax
            case "dramabox", "aes-128-ecb-mp4":
                return .dramabox
            default:
                return nil
            }
        }
    }

    struct DramaBoxSample {
        let offset: UInt64
        let size: UInt64
        let encrypted: Bool
    }

    struct DramaBoxConfig {
        let totalSize: UInt64?
        let moovStart: UInt64?
        let moovEnd: UInt64?
        let keyBase64: String?
        let samples: [DramaBoxSample]
        let samplesBase64: String?
    }

    struct RegistrationOptions {
        let mode: StreamMode
        let headers: [String: String]
        let propagateQuery: Bool
        let hlsKeyBase64: String?
        let fullSegment: Bool
        let dramaBox: DramaBoxConfig?
    }

    private static let maxSessions = 32
    private static let ecbChunkSize: UInt64 = 512 * 1024
    private static let ecbScratchSize = 64 * 1024
    private static let maxPlaylistBytes = 16 * 1024 * 1024
    private static let maxShortmaxSegmentBytes = 64 * 1024 * 1024
    private static let maxErrorBodyBytes = 64 * 1024
    private static let shortmaxHeaderSize = 1024
    private static let shortmaxMagic = Data("shortmax".utf8)
    private static let shortmaxIV = Data("shortmax00000000".utf8)
    private static let uriAttrRegex = try! NSRegularExpression(pattern: #"URI="([^"]+)""#, options: [])

    private struct EncryptedSample {
        let offset: UInt64
        let encryptedLength: UInt64
        var encryptedEnd: UInt64 { offset + encryptedLength }
    }

    private final class StreamSession {
        let id: String
        let upstreamURL: URL
        let headers: [String: String]
        let mode: StreamMode
        let propagateQuery: Bool
        let hlsKeyData: Data?
        let fullSegment: Bool
        let ecbKeyData: Data?
        let ecbSamples: [EncryptedSample]
        let moovStart: UInt64?
        let moovEnd: UInt64?

        private let lengthLock = NSLock()
        private var _totalLength: UInt64?

        var totalLength: UInt64? {
            get {
                lengthLock.lock()
                defer { lengthLock.unlock() }
                return _totalLength
            }
            set {
                lengthLock.lock()
                _totalLength = newValue
                lengthLock.unlock()
            }
        }

        init(
            id: String,
            upstreamURL: URL,
            headers: [String: String],
            mode: StreamMode,
            propagateQuery: Bool,
            hlsKeyData: Data?,
            fullSegment: Bool,
            ecbKeyData: Data?,
            ecbSamples: [EncryptedSample],
            totalLength: UInt64?,
            moovStart: UInt64?,
            moovEnd: UInt64?
        ) {
            self.id = id
            self.upstreamURL = upstreamURL
            self.headers = headers
            self.mode = mode
            self.propagateQuery = propagateQuery
            self.hlsKeyData = hlsKeyData
            self.fullSegment = fullSegment
            self.ecbKeyData = ecbKeyData
            self.ecbSamples = ecbSamples
            self._totalLength = totalLength
            self.moovStart = moovStart
            self.moovEnd = moovEnd
        }
    }

    private final class StreamBridge {
        private let condition = NSCondition()
        private weak var task: URLSessionDataTask?
        private let highWaterMark = 512 * 1024
        private let lowWaterMark = 128 * 1024

        private var response: HTTPURLResponse?
        private var pendingChunks: [Data] = []
        private var pendingBytes = 0
        private var finished = false
        private var completionError: Error?
        private var suspended = false
        private var cancelled = false

        func attach(task: URLSessionDataTask) {
            condition.lock()
            self.task = task
            if cancelled {
                task.cancel()
            }
            condition.unlock()
        }

        func receive(response: HTTPURLResponse) {
            condition.lock()
            self.response = response
            condition.broadcast()
            condition.unlock()
        }

        func receive(data: Data) {
            guard !data.isEmpty else { return }
            condition.lock()
            if !cancelled && !finished {
                pendingChunks.append(data)
                pendingBytes += data.count
                if pendingBytes >= highWaterMark && !suspended {
                    suspended = true
                    task?.suspend()
                }
                condition.broadcast()
            }
            condition.unlock()
        }

        func complete(error: Error?) {
            condition.lock()
            if completionError == nil {
                completionError = error
            }
            finished = true
            suspended = false
            condition.broadcast()
            condition.unlock()
        }

        func waitForResponse() -> (response: HTTPURLResponse?, error: Error?) {
            condition.lock()
            while response == nil && !finished && !cancelled {
                condition.wait()
            }
            let resp = response
            let err = completionError
            condition.unlock()
            return (resp, err)
        }

        func nextChunk() -> Data? {
            condition.lock()
            while pendingChunks.isEmpty && !finished && !cancelled {
                condition.wait()
            }
            var chunk: Data?
            if !cancelled && !pendingChunks.isEmpty {
                let first = pendingChunks.removeFirst()
                pendingBytes -= first.count
                chunk = first
                if suspended && pendingBytes <= lowWaterMark && !finished {
                    suspended = false
                    task?.resume()
                }
            }
            condition.unlock()
            return chunk
        }

        var streamError: Error? {
            condition.lock()
            defer { condition.unlock() }
            return completionError
        }

        func cancel() {
            condition.lock()
            if !cancelled {
                cancelled = true
                pendingChunks.removeAll(keepingCapacity: false)
                pendingBytes = 0
                if let task {
                    task.cancel()
                    if suspended {
                        suspended = false
                        task.resume()
                    }
                }
                condition.broadcast()
            }
            condition.unlock()
        }
    }

    private final class UpstreamSessionDelegate: NSObject, URLSessionDataDelegate, @unchecked Sendable {
        private let lock = NSLock()
        private var taskHeaders: [Int: [String: String]] = [:]
        private var bridges: [Int: StreamBridge] = [:]

        func register(task: URLSessionDataTask, headers: [String: String], bridge: StreamBridge) {
            bridge.attach(task: task)
            lock.lock()
            if !headers.isEmpty {
                taskHeaders[task.taskIdentifier] = headers
            }
            bridges[task.taskIdentifier] = bridge
            lock.unlock()
        }

        func urlSession(
            _ session: URLSession,
            task: URLSessionTask,
            willPerformHTTPRedirection response: HTTPURLResponse,
            newRequest request: URLRequest,
            completionHandler: @escaping (URLRequest?) -> Void
        ) {
            lock.lock()
            let headers = taskHeaders[task.taskIdentifier]
            lock.unlock()

            guard let headers, !headers.isEmpty else {
                completionHandler(request)
                return
            }

            var updated = request
            let oldHost = task.originalRequest?.url?.host?.lowercased()
            let newHost = request.url?.host?.lowercased()
            let sameHost = oldHost != nil && oldHost == newHost

            for (key, value) in headers {
                let lower = key.lowercased()
                if lower == "host" && !sameHost { continue }
                if (lower == "authorization" || lower == "cookie" || lower == "proxy-authorization") && !sameHost {
                    continue
                }
                updated.setValue(value, forHTTPHeaderField: key)
            }
            if let range = task.originalRequest?.value(forHTTPHeaderField: "Range") {
                updated.setValue(range, forHTTPHeaderField: "Range")
            }
            if let acceptEncoding = task.originalRequest?.value(forHTTPHeaderField: "Accept-Encoding") {
                updated.setValue(acceptEncoding, forHTTPHeaderField: "Accept-Encoding")
            }
            completionHandler(updated)
        }

        func urlSession(
            _ session: URLSession,
            dataTask: URLSessionDataTask,
            didReceive response: URLResponse,
            completionHandler: @escaping (URLSession.ResponseDisposition) -> Void
        ) {
            lock.lock()
            let bridge = bridges[dataTask.taskIdentifier]
            lock.unlock()

            guard let bridge, let httpResponse = response as? HTTPURLResponse else {
                bridge?.complete(error: URLError(.badServerResponse))
                completionHandler(.cancel)
                return
            }
            bridge.receive(response: httpResponse)
            completionHandler(.allow)
        }

        func urlSession(_ session: URLSession, dataTask: URLSessionDataTask, didReceive data: Data) {
            lock.lock()
            let bridge = bridges[dataTask.taskIdentifier]
            lock.unlock()
            bridge?.receive(data: data)
        }

        func urlSession(_ session: URLSession, task: URLSessionTask, didCompleteWithError error: Error?) {
            lock.lock()
            taskHeaders.removeValue(forKey: task.taskIdentifier)
            let bridge = bridges.removeValue(forKey: task.taskIdentifier)
            lock.unlock()
            bridge?.complete(error: error)
        }
    }

    private let token: String
    private let stateLock = NSLock()
    private var listenFD: Int32 = -1
    private var port: UInt16 = 0
    private var lastPort: UInt16 = 0
    private var listenerGeneration: UInt64 = 0
    private var sessions: [String: StreamSession] = [:]
    private var sessionOrder: [String] = []
    private var foregroundObserver: NSObjectProtocol?

    private let acceptQueue = DispatchQueue(
        label: "Reelflux.StreamServer.accept",
        qos: .userInitiated,
        attributes: .concurrent
    )
    private let workerQueue = DispatchQueue(
        label: "Reelflux.StreamServer.worker",
        qos: .userInitiated,
        attributes: .concurrent
    )

    private let sessionDelegate = UpstreamSessionDelegate()
    private lazy var urlSession: URLSession = {
        let config = URLSessionConfiguration.ephemeral
        config.timeoutIntervalForRequest = 30
        config.timeoutIntervalForResource = 120
        config.httpShouldSetCookies = false
        config.requestCachePolicy = .reloadIgnoringLocalCacheData
        let delegateQueue = OperationQueue()
        delegateQueue.name = "Reelflux.StreamServer.urlSession"
        delegateQueue.maxConcurrentOperationCount = 1
        return URLSession(configuration: config, delegate: sessionDelegate, delegateQueue: delegateQueue)
    }()

    private override init() {
        self.token = Self.randomHex(byteCount: 16)
        super.init()
        registerLifecycleObservers()
    }

    deinit {
        if let observer = foregroundObserver {
            NotificationCenter.default.removeObserver(observer)
        }
    }

    // MARK: - Public API

    /// Register a stream session on the local `127.0.0.1` loopback server and
    /// return its playable loopback URL, or `nil` if the listener cannot start.
    func register(url: URL, options: RegistrationOptions) -> URL? {
        guard let scheme = url.scheme?.lowercased(), scheme == "http" || scheme == "https" else {
            return nil
        }

        guard let listeningPort = ensureStarted() else {
            print("ReelfluxLocalStreamServer: failed to start loopback listener")
            return nil
        }

        let propagateQuery = options.propagateQuery || (url.query?.contains("Key-Pair-Id") ?? false)
        let hlsKeyData = Self.decodeFixedKey(options.hlsKeyBase64)
        let ecbKeyData = Self.decodeFixedKey(options.dramaBox?.keyBase64)

        let ecbSamples: [EncryptedSample]
        if let dramaBox = options.dramaBox {
            if !dramaBox.samples.isEmpty {
                ecbSamples = Self.normalizeEncryptedSamples(dramaBox.samples)
            } else if let encodedSamples = dramaBox.samplesBase64 {
                let trimmed = encodedSamples.trimmingCharacters(in: .whitespacesAndNewlines)
                if !trimmed.isEmpty, let raw = Data(base64Encoded: trimmed, options: .ignoreUnknownCharacters) {
                    ecbSamples = Self.parsePackedEncryptedSamples(raw)
                } else {
                    ecbSamples = []
                }
            } else {
                ecbSamples = []
            }
        } else {
            ecbSamples = []
        }

        let initialTotalLength: UInt64?
        if let total = options.dramaBox?.totalSize, total > 0 {
            initialTotalLength = total
        } else {
            initialTotalLength = nil
        }

        let sessionID = Self.randomHex(byteCount: 8)
        let session = StreamSession(
            id: sessionID,
            upstreamURL: url,
            headers: options.headers,
            mode: options.mode,
            propagateQuery: propagateQuery,
            hlsKeyData: hlsKeyData,
            fullSegment: options.fullSegment,
            ecbKeyData: ecbKeyData,
            ecbSamples: ecbSamples,
            totalLength: initialTotalLength,
            moovStart: options.dramaBox?.moovStart,
            moovEnd: options.dramaBox?.moovEnd
        )

        stateLock.lock()
        sessions[sessionID] = session
        sessionOrder.append(sessionID)
        while sessionOrder.count > Self.maxSessions {
            let evicted = sessionOrder.removeFirst()
            sessions.removeValue(forKey: evicted)
        }
        stateLock.unlock()

        let isMP4 = options.mode == .dramabox || url.pathExtension.lowercased() == "mp4"
        let filename = isMP4 ? "stream.mp4" : "stream.m3u8"
        let localURLString = "http://127.0.0.1:\(listeningPort)/\(token)/\(sessionID)/\(filename)"
        return URL(string: localURLString)
    }

    /// Evict all registered stream sessions while keeping the loopback listener alive.
    func clearSessions() {
        stateLock.lock()
        sessions.removeAll(keepingCapacity: false)
        sessionOrder.removeAll(keepingCapacity: false)
        stateLock.unlock()
    }

    private static func decodeFixedKey(_ raw: String?) -> Data? {
        guard let raw else { return nil }
        let trimmed = raw.trimmingCharacters(in: .whitespacesAndNewlines)
        guard !trimmed.isEmpty,
              let data = Data(base64Encoded: trimmed, options: .ignoreUnknownCharacters),
              data.count == kCCKeySizeAES128 else {
            return nil
        }
        return data
    }

    // MARK: - Socket Listener Lifecycle

    private func registerLifecycleObservers() {
        #if canImport(UIKit)
        foregroundObserver = NotificationCenter.default.addObserver(
            forName: UIApplication.willEnterForegroundNotification,
            object: nil,
            queue: nil
        ) { [weak self] _ in
            self?.handleWillEnterForeground()
        }
        #endif
    }

    private func handleWillEnterForeground() {
        stateLock.lock()
        let shouldVerify = listenFD >= 0 || lastPort != 0 || !sessions.isEmpty
        stateLock.unlock()

        guard shouldVerify else { return }

        if ensureStarted() == nil {
            print("ReelfluxLocalStreamServer: failed to restore loopback listener on foreground")
        }
    }

    private func ensureStarted() -> UInt16? {
        stateLock.lock()
        if port != 0, listenFD >= 0 {
            if Self.isListenerAlive(fd: listenFD, expectedPort: port) {
                let activePort = port
                stateLock.unlock()
                return activePort
            }

            let deadFD = listenFD
            listenFD = -1
            port = 0
            listenerGeneration &+= 1
            _ = Darwin.shutdown(deadFD, SHUT_RDWR)
            Darwin.close(deadFD)
        }

        let bound: (fd: Int32, port: UInt16)?
        if lastPort != 0, let rebound = createListeningSocket(port: lastPort) {
            bound = rebound
        } else {
            bound = createListeningSocket(port: 0)
        }

        guard let (fd, assignedPort) = bound else {
            stateLock.unlock()
            return nil
        }

        self.listenFD = fd
        self.port = assignedPort
        self.lastPort = assignedPort
        self.listenerGeneration &+= 1
        let generation = self.listenerGeneration
        stateLock.unlock()

        acceptQueue.async { [weak self] in
            self?.runAcceptLoop(serverFD: fd, generation: generation)
        }

        return assignedPort
    }

    private func createListeningSocket(port requestedPort: UInt16) -> (fd: Int32, port: UInt16)? {
        let fd = Darwin.socket(AF_INET, SOCK_STREAM, 0)
        guard fd >= 0 else {
            return nil
        }

        var yes: Int32 = 1
        _ = setsockopt(fd, SOL_SOCKET, SO_REUSEADDR, &yes, socklen_t(MemoryLayout<Int32>.size))
        _ = setsockopt(fd, SOL_SOCKET, SO_NOSIGPIPE, &yes, socklen_t(MemoryLayout<Int32>.size))

        var addr = sockaddr_in()
        addr.sin_len = UInt8(MemoryLayout<sockaddr_in>.size)
        addr.sin_family = sa_family_t(AF_INET)
        addr.sin_port = requestedPort.bigEndian
        addr.sin_addr = in_addr(s_addr: inet_addr("127.0.0.1"))

        let bindResult = withUnsafePointer(to: &addr) { ptr in
            ptr.withMemoryRebound(to: sockaddr.self, capacity: 1) { sockPtr in
                Darwin.bind(fd, sockPtr, socklen_t(MemoryLayout<sockaddr_in>.size))
            }
        }
        guard bindResult == 0 else {
            Darwin.close(fd)
            return nil
        }

        var boundAddr = sockaddr_in()
        var boundLen = socklen_t(MemoryLayout<sockaddr_in>.size)
        let nameResult = withUnsafeMutablePointer(to: &boundAddr) { ptr in
            ptr.withMemoryRebound(to: sockaddr.self, capacity: 1) { sockPtr in
                Darwin.getsockname(fd, sockPtr, &boundLen)
            }
        }
        guard nameResult == 0, Darwin.listen(fd, 64) == 0 else {
            Darwin.close(fd)
            return nil
        }

        let assignedPort = UInt16(bigEndian: boundAddr.sin_port)
        guard assignedPort != 0 else {
            Darwin.close(fd)
            return nil
        }

        return (fd, assignedPort)
    }

    private static func isListenerAlive(fd: Int32, expectedPort: UInt16) -> Bool {
        guard fd >= 0, expectedPort != 0 else { return false }

        var boundAddr = sockaddr_in()
        var boundLen = socklen_t(MemoryLayout<sockaddr_in>.size)
        let nameResult = withUnsafeMutablePointer(to: &boundAddr) { ptr in
            ptr.withMemoryRebound(to: sockaddr.self, capacity: 1) { sockPtr in
                Darwin.getsockname(fd, sockPtr, &boundLen)
            }
        }
        guard nameResult == 0,
              boundAddr.sin_family == sa_family_t(AF_INET),
              UInt16(bigEndian: boundAddr.sin_port) == expectedPort else {
            return false
        }

        var accepting: Int32 = 0
        var acceptingLen = socklen_t(MemoryLayout<Int32>.size)
        let acceptOptResult = Darwin.getsockopt(fd, SOL_SOCKET, SO_ACCEPTCONN, &accepting, &acceptingLen)
        guard acceptOptResult == 0, accepting != 0 else {
            return false
        }

        var socketError: Int32 = 0
        var errorLen = socklen_t(MemoryLayout<Int32>.size)
        let errOptResult = Darwin.getsockopt(fd, SOL_SOCKET, SO_ERROR, &socketError, &errorLen)
        guard errOptResult == 0, socketError == 0 else {
            return false
        }

        var pfd = pollfd(fd: fd, events: Int16(POLLIN), revents: 0)
        let pollResult = Darwin.poll(&pfd, 1, 0)
        if pollResult < 0 {
            if errno != EINTR {
                return false
            }
        } else if pollResult > 0 {
            let errorFlags = Int16(POLLERR | POLLHUP | POLLNVAL)
            if (pfd.revents & errorFlags) != 0 {
                return false
            }
        }

        return true
    }

    private func cleanupDeadListener(serverFD: Int32, generation: UInt64) {
        var fdToClose: Int32 = -1
        stateLock.lock()
        if listenFD == serverFD && listenerGeneration == generation {
            fdToClose = listenFD
            listenFD = -1
            port = 0
            listenerGeneration &+= 1
        }
        stateLock.unlock()

        if fdToClose >= 0 {
            _ = Darwin.shutdown(fdToClose, SHUT_RDWR)
            Darwin.close(fdToClose)
        }
    }

    private func runAcceptLoop(serverFD: Int32, generation: UInt64) {
        defer {
            cleanupDeadListener(serverFD: serverFD, generation: generation)
        }

        while true {
            var clientAddr = sockaddr_storage()
            var clientLen = socklen_t(MemoryLayout<sockaddr_storage>.size)
            let clientFD = withUnsafeMutablePointer(to: &clientAddr) { ptr in
                ptr.withMemoryRebound(to: sockaddr.self, capacity: 1) { sockPtr in
                    Darwin.accept(serverFD, sockPtr, &clientLen)
                }
            }
            if clientFD < 0 {
                let err = errno
                if err == EINTR || err == EAGAIN { continue }
                break
            }

            var yes: Int32 = 1
            _ = setsockopt(clientFD, SOL_SOCKET, SO_NOSIGPIPE, &yes, socklen_t(MemoryLayout<Int32>.size))
            var recvTimeout = timeval(tv_sec: 15, tv_usec: 0)
            _ = setsockopt(clientFD, SOL_SOCKET, SO_RCVTIMEO, &recvTimeout, socklen_t(MemoryLayout<timeval>.size))
            var sendTimeout = timeval(tv_sec: 30, tv_usec: 0)
            _ = setsockopt(clientFD, SOL_SOCKET, SO_SNDTIMEO, &sendTimeout, socklen_t(MemoryLayout<timeval>.size))

            workerQueue.async { [weak self] in
                self?.handleClientConnection(clientFD)
            }
        }
    }

    // MARK: - HTTP Request Handling

    private struct HTTPRequest {
        let method: String
        let path: String
        let query: String
        let headers: [String: String]
    }

    private func handleClientConnection(_ fd: Int32) {
        guard let request = readHTTPRequest(fd: fd) else {
            Darwin.close(fd)
            return
        }

        guard request.method == "GET" || request.method == "HEAD" else {
            sendSimpleError(fd: fd, status: 405, reason: "Method Not Allowed", headOnly: false)
            Darwin.close(fd)
            return
        }

        let headOnly = request.method == "HEAD"
        let parts = request.path.split(separator: "/", omittingEmptySubsequences: true).map(String.init)
        guard parts.count >= 3 else {
            sendSimpleError(fd: fd, status: 403, reason: "Forbidden", headOnly: headOnly)
            Darwin.close(fd)
            return
        }

        guard Self.constantTimeEquals(parts[0], token) else {
            sendSimpleError(fd: fd, status: 403, reason: "Forbidden", headOnly: headOnly)
            Darwin.close(fd)
            return
        }

        let sessionID = parts[1]
        let endpoint = parts[2]

        stateLock.lock()
        let session = sessions[sessionID]
        let currentPort = port != 0 ? port : lastPort
        stateLock.unlock()

        guard let session else {
            sendSimpleError(fd: fd, status: 404, reason: "Not Found", headOnly: headOnly)
            Darwin.close(fd)
            return
        }

        if endpoint == "key" {
            handleKeyRequest(session: session, headOnly: headOnly, fd: fd)
            return
        }

        if endpoint == "stream.m3u8" || endpoint == "stream.mp4" {
            if session.mode == .dramabox {
                handleDramaBoxMp4(
                    session: session,
                    targetURL: session.upstreamURL,
                    headOnly: headOnly,
                    rangeHeader: request.headers["range"],
                    fd: fd
                )
            } else {
                handleProxyTarget(
                    session: session,
                    targetURL: session.upstreamURL,
                    explicitPlaylist: false,
                    headOnly: headOnly,
                    rangeHeader: request.headers["range"],
                    port: currentPort,
                    fd: fd
                )
            }
            return
        }

        if endpoint == "proxy" || endpoint.hasPrefix("proxy.") {
            guard let encodedTarget = queryParam(named: "u", in: request.query),
                  let decoded = Self.base64URLDecode(encodedTarget),
                  let targetURL = URL(string: decoded),
                  let scheme = targetURL.scheme?.lowercased(),
                  scheme == "http" || scheme == "https" else {
                sendSimpleError(fd: fd, status: 400, reason: "Bad Request", headOnly: headOnly)
                Darwin.close(fd)
                return
            }

            if session.mode == .dramabox && targetURL == session.upstreamURL {
                handleDramaBoxMp4(
                    session: session,
                    targetURL: targetURL,
                    headOnly: headOnly,
                    rangeHeader: request.headers["range"],
                    fd: fd
                )
            } else {
                handleProxyTarget(
                    session: session,
                    targetURL: targetURL,
                    explicitPlaylist: endpoint == "proxy.m3u8",
                    headOnly: headOnly,
                    rangeHeader: request.headers["range"],
                    port: currentPort,
                    fd: fd
                )
            }
            return
        }

        sendSimpleError(fd: fd, status: 404, reason: "Not Found", headOnly: headOnly)
        Darwin.close(fd)
    }

    private func handleKeyRequest(session: StreamSession, headOnly: Bool, fd: Int32) {
        defer { Darwin.close(fd) }
        guard let keyData = session.hlsKeyData, keyData.count == kCCKeySizeAES128 else {
            sendSimpleError(fd: fd, status: 404, reason: "Not Found", headOnly: headOnly)
            return
        }
        sendResponse(
            fd: fd,
            status: 200,
            reason: "OK",
            headers: [
                ("Content-Type", "application/octet-stream"),
                ("Cache-Control", "no-store"),
            ],
            body: keyData,
            headOnly: headOnly
        )
    }

    // MARK: - Playlist, ShortMax, and Plain Proxy

    private func startUpstreamTask(request: URLRequest, headers: [String: String]) -> StreamBridge {
        let bridge = StreamBridge()
        let task = urlSession.dataTask(with: request)
        sessionDelegate.register(task: task, headers: headers, bridge: bridge)
        task.resume()
        return bridge
    }

    private func readAll(from bridge: StreamBridge, maxBytes: Int) -> (data: Data, exceededLimit: Bool, error: Error?) {
        var buffer = Data()
        while let chunk = bridge.nextChunk() {
            if buffer.count + chunk.count > maxBytes {
                bridge.cancel()
                return (buffer, true, nil)
            }
            buffer.append(chunk)
        }
        return (buffer, false, bridge.streamError)
    }

    private func handleProxyTarget(
        session: StreamSession,
        targetURL: URL,
        explicitPlaylist: Bool,
        headOnly: Bool,
        rangeHeader: String?,
        port: UInt16,
        fd: Int32
    ) {
        defer { Darwin.close(fd) }

        let urlLooksLikePlaylist = explicitPlaylist || targetURL.pathExtension.lowercased() == "m3u8"
        let isShortmaxMode = session.mode == .shortmax && !urlLooksLikePlaylist

        // Do not forward client Range on playlists (need full text to rewrite)
        // or ShortMax segments (need full encrypted segment + 1024-byte header).
        let upstreamRange = (urlLooksLikePlaylist || isShortmaxMode) ? nil : rangeHeader
        let upstreamMethod = (headOnly && !urlLooksLikePlaylist && !isShortmaxMode) ? "HEAD" : "GET"

        var req = buildUpstreamRequest(
            url: targetURL,
            method: upstreamMethod,
            headers: session.headers,
            rangeHeader: upstreamRange,
            disableCompression: !urlLooksLikePlaylist
        )
        if urlLooksLikePlaylist {
            req.setValue(nil, forHTTPHeaderField: "Range")
        }

        let bridge = startUpstreamTask(request: req, headers: session.headers)
        defer { bridge.cancel() }

        let (httpResponse, responseError) = bridge.waitForResponse()
        if let responseError {
            print("ReelfluxLocalStreamServer upstream error: \(responseError.localizedDescription)")
            sendSimpleError(fd: fd, status: 502, reason: "Bad Gateway", headOnly: headOnly)
            return
        }
        guard let httpResponse else {
            sendSimpleError(fd: fd, status: 502, reason: "Bad Gateway", headOnly: headOnly)
            return
        }

        let statusCode = httpResponse.statusCode
        if statusCode < 200 || statusCode >= 300 {
            var errHeaders: [(String, String)] = []
            if let ct = httpResponse.value(forHTTPHeaderField: "Content-Type") {
                errHeaders.append(("Content-Type", ct))
            }
            if let cr = httpResponse.value(forHTTPHeaderField: "Content-Range") {
                errHeaders.append(("Content-Range", cr))
            }
            let errBody: Data
            if headOnly {
                errBody = Data()
            } else {
                let (data, _, _) = readAll(from: bridge, maxBytes: Self.maxErrorBodyBytes)
                errBody = data
            }
            sendResponse(
                fd: fd,
                status: statusCode,
                reason: HTTPURLResponse.localizedString(forStatusCode: statusCode),
                headers: errHeaders,
                body: errBody,
                headOnly: headOnly
            )
            return
        }

        let contentType = httpResponse.value(forHTTPHeaderField: "Content-Type") ?? ""
        let effectiveURL = httpResponse.url ?? targetURL
        let lowerCT = contentType.lowercased()
        let looksLikePlaylistByMeta = urlLooksLikePlaylist
            || lowerCT.contains("mpegurl")
            || effectiveURL.pathExtension.lowercased() == "m3u8"

        if looksLikePlaylistByMeta && upstreamRange == nil {
            let (body, exceeded, streamErr) = readAll(from: bridge, maxBytes: Self.maxPlaylistBytes)
            if exceeded || streamErr != nil {
                sendSimpleError(fd: fd, status: 502, reason: "Bad Gateway", headOnly: headOnly)
                return
            }
            if isHLSPlaylist(url: effectiveURL, contentType: contentType, data: body) {
                let rewritten = rewritePlaylist(
                    data: body,
                    baseURL: effectiveURL,
                    session: session,
                    port: port
                )
                sendResponse(
                    fd: fd,
                    status: 200,
                    reason: "OK",
                    headers: [
                        ("Content-Type", "application/vnd.apple.mpegurl"),
                        ("Cache-Control", "no-store"),
                    ],
                    body: rewritten,
                    headOnly: headOnly
                )
                return
            }

            if Self.hasShortmaxHeader(body) {
                serveDecryptedShortmax(
                    body: body,
                    targetURL: targetURL,
                    effectiveURL: effectiveURL,
                    session: session,
                    rangeHeader: rangeHeader,
                    headOnly: headOnly,
                    fd: fd
                )
                return
            }

            let normalizedCT = normalizedContentType(
                upstreamContentType: contentType,
                url: effectiveURL,
                data: body
            )
            serveCompleteData(
                fd: fd,
                data: body,
                contentType: normalizedCT,
                rangeHeader: rangeHeader,
                headOnly: headOnly
            )
            return
        }

        if isShortmaxMode {
            let (body, exceeded, streamErr) = readAll(from: bridge, maxBytes: Self.maxShortmaxSegmentBytes)
            if exceeded || streamErr != nil {
                sendSimpleError(fd: fd, status: 502, reason: "Bad Gateway", headOnly: headOnly)
                return
            }
            if Self.hasShortmaxHeader(body) {
                serveDecryptedShortmax(
                    body: body,
                    targetURL: targetURL,
                    effectiveURL: effectiveURL,
                    session: session,
                    rangeHeader: rangeHeader,
                    headOnly: headOnly,
                    fd: fd
                )
                return
            }
            if isHLSPlaylist(url: effectiveURL, contentType: contentType, data: body) {
                let rewritten = rewritePlaylist(
                    data: body,
                    baseURL: effectiveURL,
                    session: session,
                    port: port
                )
                sendResponse(
                    fd: fd,
                    status: 200,
                    reason: "OK",
                    headers: [
                        ("Content-Type", "application/vnd.apple.mpegurl"),
                        ("Cache-Control", "no-store"),
                    ],
                    body: rewritten,
                    headOnly: headOnly
                )
                return
            }
            let normalizedCT = normalizedContentType(
                upstreamContentType: contentType,
                url: effectiveURL,
                data: body
            )
            serveCompleteData(
                fd: fd,
                data: body,
                contentType: normalizedCT,
                rangeHeader: rangeHeader,
                headOnly: headOnly
            )
            return
        }

        handlePlainProxyStream(
            bridge: bridge,
            httpResponse: httpResponse,
            session: session,
            targetURL: targetURL,
            effectiveURL: effectiveURL,
            contentType: contentType,
            headOnly: headOnly,
            rangeHeader: rangeHeader,
            upstreamRange: upstreamRange,
            port: port,
            fd: fd
        )
    }

    private func handlePlainProxyStream(
        bridge: StreamBridge,
        httpResponse: HTTPURLResponse,
        session: StreamSession,
        targetURL: URL,
        effectiveURL: URL,
        contentType: String,
        headOnly: Bool,
        rangeHeader: String?,
        upstreamRange: String?,
        port: UInt16,
        fd: Int32
    ) {
        let statusCode = httpResponse.statusCode
        let reason = HTTPURLResponse.localizedString(forStatusCode: statusCode)
        let contentEncoding = httpResponse.value(forHTTPHeaderField: "Content-Encoding")?
            .trimmingCharacters(in: .whitespacesAndNewlines)
            .lowercased() ?? ""
        let isIdentityEncoding = contentEncoding.isEmpty || contentEncoding == "identity"

        if headOnly {
            var outHeaders: [(String, String)] = [
                ("Content-Type", normalizedContentType(upstreamContentType: contentType, url: effectiveURL, data: Data())),
                ("Accept-Ranges", httpResponse.value(forHTTPHeaderField: "Accept-Ranges") ?? "bytes"),
            ]
            if let contentRange = httpResponse.value(forHTTPHeaderField: "Content-Range") {
                outHeaders.append(("Content-Range", contentRange))
            }
            if isIdentityEncoding,
               let upstreamLength = httpResponse.value(forHTTPHeaderField: "Content-Length"),
               !upstreamLength.isEmpty {
                outHeaders.append(("Content-Length", upstreamLength))
            }
            sendHeadOnlyResponse(fd: fd, status: statusCode, reason: reason, headers: outHeaders)
            return
        }

        // Peek only the first chunk(s) (~376 bytes) to detect disguised playlists,
        // ShortMax encrypted segments, or MPEG-TS sync bytes, then stream chunk-by-chunk.
        var initialData = Data()
        while initialData.count < 376 {
            guard let chunk = bridge.nextChunk() else { break }
            initialData.append(chunk)
        }
        if initialData.isEmpty, bridge.streamError != nil {
            sendSimpleError(fd: fd, status: 502, reason: "Bad Gateway", headOnly: false)
            return
        }

        if upstreamRange == nil && Self.dataStartsWithExtM3U(initialData) {
            var playlistData = initialData
            while let chunk = bridge.nextChunk() {
                if playlistData.count + chunk.count > Self.maxPlaylistBytes {
                    sendSimpleError(fd: fd, status: 502, reason: "Bad Gateway", headOnly: false)
                    return
                }
                playlistData.append(chunk)
            }
            if bridge.streamError != nil {
                sendSimpleError(fd: fd, status: 502, reason: "Bad Gateway", headOnly: false)
                return
            }
            let rewritten = rewritePlaylist(
                data: playlistData,
                baseURL: effectiveURL,
                session: session,
                port: port
            )
            sendResponse(
                fd: fd,
                status: 200,
                reason: "OK",
                headers: [
                    ("Content-Type", "application/vnd.apple.mpegurl"),
                    ("Cache-Control", "no-store"),
                ],
                body: rewritten,
                headOnly: false
            )
            return
        }

        // Auto-detect ShortMax 1024-byte header even when mode is "hls".
        if Self.dataStartsWithShortmaxMagic(initialData) {
            let startsAtZero: Bool
            if statusCode == 200 {
                startsAtZero = true
            } else if statusCode == 206,
                      let cr = httpResponse.value(forHTTPHeaderField: "Content-Range"),
                      let parsed = Self.parseContentRange(cr) {
                startsAtZero = parsed.start == 0
            } else {
                startsAtZero = false
            }

            if upstreamRange == nil && startsAtZero {
                var fullBody = initialData
                while let chunk = bridge.nextChunk() {
                    if fullBody.count + chunk.count > Self.maxShortmaxSegmentBytes {
                        sendSimpleError(fd: fd, status: 502, reason: "Bad Gateway", headOnly: false)
                        return
                    }
                    fullBody.append(chunk)
                }
                if bridge.streamError != nil {
                    sendSimpleError(fd: fd, status: 502, reason: "Bad Gateway", headOnly: false)
                    return
                }
                if Self.hasShortmaxHeader(fullBody) {
                    serveDecryptedShortmax(
                        body: fullBody,
                        targetURL: targetURL,
                        effectiveURL: effectiveURL,
                        session: session,
                        rangeHeader: rangeHeader,
                        headOnly: false,
                        fd: fd
                    )
                    return
                }
                let normalizedCT = normalizedContentType(
                    upstreamContentType: contentType,
                    url: effectiveURL,
                    data: fullBody
                )
                serveCompleteData(
                    fd: fd,
                    data: fullBody,
                    contentType: normalizedCT,
                    rangeHeader: rangeHeader,
                    headOnly: false
                )
                return
            } else if startsAtZero {
                // Client requested a sub-range on a ShortMax segment in HLS mode:
                // fetch the full segment, decrypt, and serve the requested range.
                bridge.cancel()
                fetchAndServeShortmaxSegment(
                    session: session,
                    targetURL: targetURL,
                    rangeHeader: rangeHeader,
                    headOnly: false,
                    fd: fd
                )
                return
            }
        }

        var outHeaders: [(String, String)] = [
            ("Content-Type", normalizedContentType(upstreamContentType: contentType, url: effectiveURL, data: initialData)),
            ("Accept-Ranges", httpResponse.value(forHTTPHeaderField: "Accept-Ranges") ?? "bytes"),
        ]
        if let contentRange = httpResponse.value(forHTTPHeaderField: "Content-Range") {
            outHeaders.append(("Content-Range", contentRange))
        }
        if isIdentityEncoding,
           let upstreamLength = httpResponse.value(forHTTPHeaderField: "Content-Length"),
           !upstreamLength.isEmpty {
            outHeaders.append(("Content-Length", upstreamLength))
        }

        guard sendResponseHeaders(fd: fd, status: statusCode, reason: reason, headers: outHeaders) else {
            return
        }
        if !initialData.isEmpty {
            guard writeAll(fd: fd, data: initialData) else { return }
        }
        while let chunk = bridge.nextChunk() {
            guard writeAll(fd: fd, data: chunk) else { return }
        }
    }

    private func fetchAndServeShortmaxSegment(
        session: StreamSession,
        targetURL: URL,
        rangeHeader: String?,
        headOnly: Bool,
        fd: Int32
    ) {
        let req = buildUpstreamRequest(
            url: targetURL,
            method: "GET",
            headers: session.headers,
            rangeHeader: nil,
            disableCompression: true
        )
        let bridge = startUpstreamTask(request: req, headers: session.headers)
        defer { bridge.cancel() }

        let (httpResponse, responseError) = bridge.waitForResponse()
        if responseError != nil {
            sendSimpleError(fd: fd, status: 502, reason: "Bad Gateway", headOnly: headOnly)
            return
        }
        guard let httpResponse, (200..<300).contains(httpResponse.statusCode) else {
            let code = httpResponse?.statusCode ?? 502
            sendSimpleError(
                fd: fd,
                status: code,
                reason: HTTPURLResponse.localizedString(forStatusCode: code),
                headOnly: headOnly
            )
            return
        }

        let (body, exceeded, streamErr) = readAll(from: bridge, maxBytes: Self.maxShortmaxSegmentBytes)
        if exceeded || streamErr != nil {
            sendSimpleError(fd: fd, status: 502, reason: "Bad Gateway", headOnly: headOnly)
            return
        }
        let effectiveURL = httpResponse.url ?? targetURL
        if Self.hasShortmaxHeader(body) {
            serveDecryptedShortmax(
                body: body,
                targetURL: targetURL,
                effectiveURL: effectiveURL,
                session: session,
                rangeHeader: rangeHeader,
                headOnly: headOnly,
                fd: fd
            )
        } else {
            let contentType = httpResponse.value(forHTTPHeaderField: "Content-Type") ?? ""
            let normalizedCT = normalizedContentType(
                upstreamContentType: contentType,
                url: effectiveURL,
                data: body
            )
            serveCompleteData(
                fd: fd,
                data: body,
                contentType: normalizedCT,
                rangeHeader: rangeHeader,
                headOnly: headOnly
            )
        }
    }

    private func serveDecryptedShortmax(
        body: Data,
        targetURL: URL,
        effectiveURL: URL,
        session: StreamSession,
        rangeHeader: String?,
        headOnly: Bool,
        fd: Int32
    ) {
        guard let decrypted = decryptShortmaxSegment(
            data: body,
            targetURL: targetURL,
            effectiveURL: effectiveURL,
            session: session
        ) else {
            sendSimpleError(fd: fd, status: 502, reason: "Bad Gateway", headOnly: headOnly)
            return
        }
        serveCompleteData(
            fd: fd,
            data: decrypted,
            contentType: "video/mp2t",
            rangeHeader: rangeHeader,
            headOnly: headOnly
        )
    }

    private func isHLSPlaylist(url: URL, contentType: String, data: Data) -> Bool {
        let lowerCT = contentType.lowercased()
        if lowerCT.contains("mpegurl") {
            return true
        }
        if Self.dataStartsWithExtM3U(data) {
            return true
        }
        if url.pathExtension.lowercased() == "m3u8" && data.isEmpty {
            return true
        }
        return false
    }

    private static func dataStartsWithExtM3U(_ data: Data) -> Bool {
        guard data.count >= 7 else { return false }
        let sample = data.prefix(32)
        guard var text = String(data: sample, encoding: .utf8) else { return false }
        if text.hasPrefix("\u{FEFF}") {
            text.removeFirst()
        }
        return text.trimmingCharacters(in: .whitespacesAndNewlines).hasPrefix("#EXTM3U")
    }

    private func rewritePlaylist(data: Data, baseURL: URL, session: StreamSession, port: UInt16) -> Data {
        guard var text = String(data: data, encoding: .utf8) ?? String(data: data, encoding: .isoLatin1) else {
            return data
        }
        if text.hasPrefix("\u{FEFF}") {
            text.removeFirst()
        }

        let shouldPropagate = session.propagateQuery
            || (baseURL.query?.contains("Key-Pair-Id") ?? false)
            || (session.upstreamURL.query?.contains("Key-Pair-Id") ?? false)

        let baseQuery = baseURL.reelfluxPercentEncodedQuery
        let fallbackQuery = session.upstreamURL.reelfluxPercentEncodedQuery

        let lines = text.components(separatedBy: .newlines)
        var output: [String] = []
        output.reserveCapacity(lines.count)

        var expectingVariantPlaylist = false

        for rawLine in lines {
            let trimmed = rawLine.trimmingCharacters(in: .whitespacesAndNewlines)
            if trimmed.isEmpty {
                output.append("")
                continue
            }

            if trimmed.hasPrefix("#") {
                if trimmed.hasPrefix("#EXT-X-STREAM-INF") {
                    expectingVariantPlaylist = true
                }
                if trimmed.contains("URI=\"") {
                    let isPlaylistTag = trimmed.hasPrefix("#EXT-X-MEDIA")
                        || trimmed.hasPrefix("#EXT-X-I-FRAME-STREAM-INF")
                    let rewrittenLine = rewriteURIAttributes(
                        in: trimmed,
                        baseURL: baseURL,
                        session: session,
                        port: port,
                        shouldPropagate: shouldPropagate,
                        baseQuery: baseQuery,
                        fallbackQuery: fallbackQuery,
                        forcePlaylist: isPlaylistTag
                    )
                    output.append(rewrittenLine)
                } else {
                    output.append(trimmed)
                }
                continue
            }

            let isPlaylist = expectingVariantPlaylist || trimmed.lowercased().contains(".m3u8")
            expectingVariantPlaylist = false

            if let rewritten = rewriteResourceURI(
                trimmed,
                baseURL: baseURL,
                session: session,
                port: port,
                shouldPropagate: shouldPropagate,
                baseQuery: baseQuery,
                fallbackQuery: fallbackQuery,
                isPlaylist: isPlaylist,
                isSegmentLine: !isPlaylist
            ) {
                output.append(rewritten)
            } else {
                output.append(trimmed)
            }
        }

        let joined = output.joined(separator: "\n") + "\n"
        return Data(joined.utf8)
    }

    private func rewriteURIAttributes(
        in line: String,
        baseURL: URL,
        session: StreamSession,
        port: UInt16,
        shouldPropagate: Bool,
        baseQuery: String?,
        fallbackQuery: String?,
        forcePlaylist: Bool
    ) -> String {
        let nsLine = line as NSString
        let matches = Self.uriAttrRegex.matches(in: line, options: [], range: NSRange(location: 0, length: nsLine.length))
        guard !matches.isEmpty else { return line }

        var mutable = line
        for match in matches.reversed() {
            guard match.numberOfRanges >= 2,
                  let uriRange = Range(match.range(at: 1), in: mutable) else {
                continue
            }
            let rawURI = String(mutable[uriRange])
            let lowerURI = rawURI.lowercased()

            if lowerURI.hasPrefix("local://"), session.hlsKeyData != nil {
                let keyURL = "http://127.0.0.1:\(port)/\(token)/\(session.id)/key"
                mutable.replaceSubrange(uriRange, with: keyURL)
                continue
            }

            if lowerURI.hasPrefix("data:") || lowerURI.hasPrefix("skd://") {
                continue
            }

            let isPlaylist = forcePlaylist || lowerURI.contains(".m3u8")
            if let rewritten = rewriteResourceURI(
                rawURI,
                baseURL: baseURL,
                session: session,
                port: port,
                shouldPropagate: shouldPropagate,
                baseQuery: baseQuery,
                fallbackQuery: fallbackQuery,
                isPlaylist: isPlaylist,
                isSegmentLine: false
            ) {
                mutable.replaceSubrange(uriRange, with: rewritten)
            }
        }
        return mutable
    }

    private func rewriteResourceURI(
        _ rawURI: String,
        baseURL: URL,
        session: StreamSession,
        port: UInt16,
        shouldPropagate: Bool,
        baseQuery: String?,
        fallbackQuery: String?,
        isPlaylist: Bool,
        isSegmentLine: Bool
    ) -> String? {
        guard var resolved = URL(string: rawURI, relativeTo: baseURL)?.absoluteURL else {
            return nil
        }
        guard let scheme = resolved.scheme?.lowercased(), scheme == "http" || scheme == "https" else {
            return nil
        }

        if shouldPropagate && (resolved.query == nil || resolved.query?.isEmpty == true) {
            if let query = baseQuery, !query.isEmpty, Self.sameOrigin(resolved, baseURL) {
                resolved = Self.appendingPercentEncodedQuery(query, to: resolved)
            } else if let query = fallbackQuery, !query.isEmpty, Self.sameOrigin(resolved, session.upstreamURL) {
                resolved = Self.appendingPercentEncodedQuery(query, to: resolved)
            }
        }

        let targetIsPlaylist = isPlaylist || resolved.pathExtension.lowercased() == "m3u8"
        let encoded = Self.base64URLEncode(resolved.absoluteString)
        let endpoint: String
        if targetIsPlaylist {
            endpoint = "proxy.m3u8"
        } else {
            switch resolved.pathExtension.lowercased() {
            case "ts":
                endpoint = "proxy.ts"
            case "m4s":
                endpoint = "proxy.m4s"
            case "mp4":
                endpoint = "proxy.mp4"
            default:
                endpoint = (isSegmentLine && session.mode == .shortmax) ? "proxy.ts" : "proxy"
            }
        }
        return "http://127.0.0.1:\(port)/\(token)/\(session.id)/\(endpoint)?u=\(encoded)"
    }

    // MARK: - ShortMax AES-128-CBC Segment Decryption

    private static func dataStartsWithShortmaxMagic(_ data: Data) -> Bool {
        data.count >= shortmaxMagic.count && data.prefix(shortmaxMagic.count) == shortmaxMagic
    }

    private static func hasShortmaxHeader(_ data: Data) -> Bool {
        data.count > shortmaxHeaderSize && data.prefix(shortmaxMagic.count) == shortmaxMagic
    }

    private func decryptShortmaxSegment(
        data: Data,
        targetURL: URL,
        effectiveURL: URL,
        session: StreamSession
    ) -> Data? {
        guard data.count > Self.shortmaxHeaderSize else { return nil }

        guard let keyOffsetStr = String(data: data.subdata(in: 16..<20), encoding: .ascii)?
                .trimmingCharacters(in: .whitespacesAndNewlines),
              let keyOffset = Int(keyOffsetStr),
              keyOffset >= 0,
              keyOffset + kCCKeySizeAES128 <= Self.shortmaxHeaderSize else {
            print("ReelfluxLocalStreamServer: invalid shortmax key offset")
            return nil
        }

        let key = data.subdata(in: keyOffset..<(keyOffset + kCCKeySizeAES128))
        let body = data.subdata(in: Self.shortmaxHeaderSize..<data.count)
        let full = session.fullSegment
            || targetURL.absoluteString.range(of: "hls-encrypted-full", options: .caseInsensitive) != nil
            || effectiveURL.absoluteString.range(of: "hls-encrypted-full", options: .caseInsensitive) != nil
            || session.upstreamURL.absoluteString.range(of: "hls-encrypted-full", options: .caseInsensitive) != nil

        if full {
            return Self.aes128CBCDecryptPKCS7(ciphertext: body, key: key, iv: Self.shortmaxIV)
        }

        guard let cipherLenStr = String(data: data.subdata(in: 20..<24), encoding: .ascii)?
                .trimmingCharacters(in: .whitespacesAndNewlines),
              let cipherLen = Int(cipherLenStr) else {
            print("ReelfluxLocalStreamServer: invalid shortmax cipher length")
            return nil
        }

        if cipherLen <= 0 {
            return body
        }

        let clampedCipherLen = cipherLen > body.count ? (body.count & ~15) : cipherLen
        guard clampedCipherLen > 0 else {
            return body
        }

        let encryptedHead = body.subdata(in: 0..<clampedCipherLen)
        guard var decrypted = Self.aes128CBCDecryptPKCS7(ciphertext: encryptedHead, key: key, iv: Self.shortmaxIV) else {
            return nil
        }
        if clampedCipherLen < body.count {
            decrypted.append(body.subdata(in: clampedCipherLen..<body.count))
        }
        return decrypted
    }

    private static func aes128CBCDecryptPKCS7(ciphertext: Data, key: Data, iv: Data) -> Data? {
        guard key.count == kCCKeySizeAES128, iv.count == kCCBlockSizeAES128 else { return nil }
        guard !ciphertext.isEmpty else { return Data() }
        guard ciphertext.count % kCCBlockSizeAES128 == 0 else {
            print("ReelfluxLocalStreamServer: AES-128-CBC ciphertext length \(ciphertext.count) is not block-aligned")
            return nil
        }

        var outData = Data(count: ciphertext.count)
        var outLength: size_t = 0

        let status = outData.withUnsafeMutableBytes { outPtr in
            ciphertext.withUnsafeBytes { inPtr in
                key.withUnsafeBytes { keyPtr in
                    iv.withUnsafeBytes { ivPtr in
                        CCCrypt(
                            CCOperation(kCCDecrypt),
                            CCAlgorithm(kCCAlgorithmAES),
                            CCOptions(0),
                            keyPtr.baseAddress,
                            kCCKeySizeAES128,
                            ivPtr.baseAddress,
                            inPtr.baseAddress,
                            ciphertext.count,
                            outPtr.baseAddress,
                            ciphertext.count,
                            &outLength
                        )
                    }
                }
            }
        }

        guard status == kCCSuccess, outLength == ciphertext.count else {
            print("ReelfluxLocalStreamServer: AES-128-CBC decrypt failed with status \(status)")
            return nil
        }

        let pad = Int(outData[outLength - 1])
        guard pad >= 1, pad <= kCCBlockSizeAES128, pad <= outLength else {
            print("ReelfluxLocalStreamServer: AES-128-CBC invalid PKCS7 padding length \(pad)")
            return nil
        }
        var diff: UInt8 = 0
        for i in (outLength - pad)..<outLength {
            diff |= outData[i] ^ UInt8(pad)
        }
        guard diff == 0 else {
            print("ReelfluxLocalStreamServer: AES-128-CBC invalid PKCS7 padding")
            return nil
        }

        outData.count = outLength - pad
        return outData
    }

    // MARK: - DramaBox AES-128-ECB MP4 Byte-Range Decryption

    private func handleDramaBoxMp4(
        session: StreamSession,
        targetURL: URL,
        headOnly: Bool,
        rangeHeader: String?,
        fd: Int32
    ) {
        defer { Darwin.close(fd) }

        guard let ecbKey = session.ecbKeyData, ecbKey.count == kCCKeySizeAES128 else {
            sendSimpleError(fd: fd, status: 500, reason: "Internal Server Error", headOnly: headOnly)
            return
        }

        let totalLength: UInt64
        if let cached = session.totalLength, cached > 0 {
            totalLength = cached
        } else {
            guard let probed = probeEcbTotalLength(session: session, targetURL: targetURL, headOnly: headOnly, fd: fd) else {
                return
            }
            session.totalLength = probed
            totalLength = probed
        }

        serveDramaBoxMp4WithKnownLength(
            session: session,
            targetURL: targetURL,
            ecbKey: ecbKey,
            totalLength: totalLength,
            headOnly: headOnly,
            rangeHeader: rangeHeader,
            fd: fd
        )
    }

    private func probeEcbTotalLength(
        session: StreamSession,
        targetURL: URL,
        headOnly: Bool,
        fd: Int32
    ) -> UInt64? {
        let probeReq = buildUpstreamRequest(
            url: targetURL,
            method: "GET",
            headers: session.headers,
            rangeHeader: "bytes=0-1",
            disableCompression: true
        )
        let bridge = startUpstreamTask(request: probeReq, headers: session.headers)
        defer { bridge.cancel() }

        let (httpResponse, responseError) = bridge.waitForResponse()
        if let responseError {
            print("ReelfluxLocalStreamServer probe error: \(responseError.localizedDescription)")
            sendSimpleError(fd: fd, status: 502, reason: "Bad Gateway", headOnly: headOnly)
            return nil
        }
        guard let httpResponse, (200..<300).contains(httpResponse.statusCode) else {
            let code = httpResponse?.statusCode ?? 502
            sendSimpleError(
                fd: fd,
                status: code,
                reason: HTTPURLResponse.localizedString(forStatusCode: code),
                headOnly: headOnly
            )
            return nil
        }

        var discoveredTotal: UInt64?
        if let cr = httpResponse.value(forHTTPHeaderField: "Content-Range"),
           let parsed = Self.parseContentRange(cr),
           let total = parsed.total {
            discoveredTotal = total
        } else if httpResponse.statusCode == 200 {
            if let clStr = httpResponse.value(forHTTPHeaderField: "Content-Length"),
               let cl = UInt64(clStr) {
                discoveredTotal = cl
            } else if httpResponse.expectedContentLength > 0 {
                discoveredTotal = UInt64(httpResponse.expectedContentLength)
            }
        }

        guard let totalLength = discoveredTotal, totalLength > 0 else {
            sendSimpleError(fd: fd, status: 502, reason: "Bad Gateway", headOnly: headOnly)
            return nil
        }
        return totalLength
    }

    private func serveDramaBoxMp4WithKnownLength(
        session: StreamSession,
        targetURL: URL,
        ecbKey: Data,
        totalLength: UInt64,
        headOnly: Bool,
        rangeHeader: String?,
        fd: Int32
    ) {
        var knownTotalLength = totalLength
        let reqStart: UInt64
        let reqEnd: UInt64
        let isRangeRequest: Bool

        if let rangeHeader, !rangeHeader.isEmpty {
            guard let parsed = Self.parseByteRange(rangeHeader, totalLength: knownTotalLength) else {
                sendResponse(
                    fd: fd,
                    status: 416,
                    reason: "Range Not Satisfiable",
                    headers: [
                        ("Content-Range", "bytes */\(knownTotalLength)"),
                        ("Accept-Ranges", "bytes"),
                    ],
                    body: Data(),
                    headOnly: headOnly
                )
                return
            }
            reqStart = parsed.start
            reqEnd = parsed.end
            isRangeRequest = true
        } else {
            reqStart = 0
            reqEnd = knownTotalLength - 1
            isRangeRequest = false
        }

        if headOnly {
            var headers: [(String, String)] = [
                ("Content-Type", "video/mp4"),
                ("Accept-Ranges", "bytes"),
                ("Content-Length", "\(reqEnd - reqStart + 1)"),
            ]
            if isRangeRequest {
                headers.append(("Content-Range", "bytes \(reqStart)-\(reqEnd)/\(knownTotalLength)"))
            }
            sendHeadOnlyResponse(
                fd: fd,
                status: isRangeRequest ? 206 : 200,
                reason: isRangeRequest ? "Partial Content" : "OK",
                headers: headers
            )
            return
        }

        var cryptorRef: CCCryptorRef?
        let createStatus = ecbKey.withUnsafeBytes { keyPtr in
            CCCryptorCreate(
                CCOperation(kCCDecrypt),
                CCAlgorithm(kCCAlgorithmAES),
                CCOptions(kCCOptionECBMode),
                keyPtr.baseAddress,
                kCCKeySizeAES128,
                nil,
                &cryptorRef
            )
        }
        guard createStatus == kCCSuccess, let cryptor = cryptorRef else {
            print("ReelfluxLocalStreamServer: CCCryptorCreate failed (\(createStatus))")
            sendSimpleError(fd: fd, status: 500, reason: "Internal Server Error", headOnly: false)
            return
        }
        defer { CCCryptorRelease(cryptor) }

        var scratch = Data(count: Self.ecbScratchSize)
        var headersSent = false
        var cursor = reqStart

        while cursor <= reqEnd {
            let chunkSpan = min(reqEnd - cursor, Self.ecbChunkSize - 1)
            let chunkEnd = cursor + chunkSpan

            let (alignedStart, rawAlignedEnd) = Self.alignEcbRange(
                start: cursor,
                endInclusive: chunkEnd,
                in: session.ecbSamples
            )
            let clampedAlignedEnd = min(rawAlignedEnd, knownTotalLength - 1)
            guard clampedAlignedEnd >= alignedStart else {
                if !headersSent {
                    sendSimpleError(fd: fd, status: 502, reason: "Bad Gateway", headOnly: false)
                }
                return
            }

            let upstreamReq = buildUpstreamRequest(
                url: targetURL,
                method: "GET",
                headers: session.headers,
                rangeHeader: "bytes=\(alignedStart)-\(clampedAlignedEnd)",
                disableCompression: true
            )
            let bridge = startUpstreamTask(request: upstreamReq, headers: session.headers)
            defer { bridge.cancel() }

            let (httpResponse, responseError) = bridge.waitForResponse()
            if let responseError {
                print("ReelfluxLocalStreamServer mp4 fetch error: \(responseError.localizedDescription)")
                if !headersSent {
                    sendSimpleError(fd: fd, status: 502, reason: "Bad Gateway", headOnly: false)
                }
                return
            }
            guard let httpResponse, (200..<300).contains(httpResponse.statusCode) else {
                if !headersSent {
                    let code = httpResponse?.statusCode ?? 502
                    sendSimpleError(
                        fd: fd,
                        status: code,
                        reason: HTTPURLResponse.localizedString(forStatusCode: code),
                        headOnly: false
                    )
                }
                return
            }

            let actualStart: UInt64
            if httpResponse.statusCode == 206 {
                guard let cr = httpResponse.value(forHTTPHeaderField: "Content-Range"),
                      let parsed = Self.parseContentRange(cr) else {
                    if !headersSent {
                        sendSimpleError(fd: fd, status: 502, reason: "Bad Gateway", headOnly: false)
                    }
                    return
                }
                actualStart = parsed.start
                if let parsedTotal = parsed.total, parsedTotal > 0 {
                    session.totalLength = parsedTotal
                    if !headersSent {
                        knownTotalLength = parsedTotal
                    }
                }
            } else if httpResponse.statusCode == 200 {
                actualStart = 0
                if let clStr = httpResponse.value(forHTTPHeaderField: "Content-Length"),
                   let cl = UInt64(clStr), cl > 0 {
                    session.totalLength = cl
                    if !headersSent {
                        knownTotalLength = cl
                    }
                }
            } else {
                if !headersSent {
                    sendSimpleError(fd: fd, status: 502, reason: "Bad Gateway", headOnly: false)
                }
                return
            }

            // Upstream must start at or before our 16-byte aligned start; never emit
            // raw ciphertext if upstream ignored or rounded past the AES block boundary.
            guard actualStart <= alignedStart else {
                if !headersSent {
                    sendSimpleError(fd: fd, status: 502, reason: "Bad Gateway", headOnly: false)
                }
                return
            }

            if !headersSent {
                let updatedClampedEnd = min(rawAlignedEnd, knownTotalLength - 1)
                if reqEnd >= knownTotalLength || clampedAlignedEnd < updatedClampedEnd {
                    sendSimpleError(fd: fd, status: 502, reason: "Bad Gateway", headOnly: false)
                    return
                }
            }

            let targetCount = Int(clampedAlignedEnd - alignedStart + 1)
            var skipRemaining = alignedStart - actualStart
            var chunkBuffer = Data()
            chunkBuffer.reserveCapacity(targetCount)

            while chunkBuffer.count < targetCount {
                guard let piece = bridge.nextChunk() else { break }
                if skipRemaining > 0 {
                    let pieceCount = UInt64(piece.count)
                    if pieceCount <= skipRemaining {
                        skipRemaining -= pieceCount
                        continue
                    }
                    let offset = Int(skipRemaining)
                    skipRemaining = 0
                    let remainingNeeded = targetCount - chunkBuffer.count
                    let take = min(piece.count - offset, remainingNeeded)
                    chunkBuffer.append(piece.subdata(in: offset..<(offset + take)))
                } else {
                    let remainingNeeded = targetCount - chunkBuffer.count
                    if piece.count <= remainingNeeded {
                        chunkBuffer.append(piece)
                    } else {
                        chunkBuffer.append(piece.prefix(remainingNeeded))
                    }
                }
            }
            bridge.cancel()

            guard chunkBuffer.count == targetCount else {
                if !headersSent {
                    sendSimpleError(fd: fd, status: 502, reason: "Bad Gateway", headOnly: false)
                }
                return
            }

            if !session.ecbSamples.isEmpty {
                guard Self.decryptEcbBufferInPlace(
                    buffer: &chunkBuffer,
                    bufferStartOffset: alignedStart,
                    samples: session.ecbSamples,
                    cryptor: cryptor,
                    scratch: &scratch
                ) else {
                    if !headersSent {
                        sendSimpleError(fd: fd, status: 500, reason: "Internal Server Error", headOnly: false)
                    }
                    return
                }
            }

            let sliceStart = Int(cursor - alignedStart)
            let sliceCount = Int(chunkEnd - cursor + 1)
            guard sliceStart >= 0, sliceStart + sliceCount <= chunkBuffer.count else {
                if !headersSent {
                    sendSimpleError(fd: fd, status: 502, reason: "Bad Gateway", headOnly: false)
                }
                return
            }

            if !headersSent {
                var outHeaders: [(String, String)] = [
                    ("Content-Type", "video/mp4"),
                    ("Accept-Ranges", "bytes"),
                    ("Content-Length", "\(reqEnd - reqStart + 1)"),
                ]
                if isRangeRequest {
                    outHeaders.append(("Content-Range", "bytes \(reqStart)-\(reqEnd)/\(knownTotalLength)"))
                }
                guard sendResponseHeaders(
                    fd: fd,
                    status: isRangeRequest ? 206 : 200,
                    reason: isRangeRequest ? "Partial Content" : "OK",
                    headers: outHeaders
                ) else {
                    return
                }
                headersSent = true
            }

            let wroteSlice = chunkBuffer.withUnsafeBytes { raw -> Bool in
                guard let base = raw.baseAddress else { return sliceCount == 0 }
                return writeAll(fd: fd, base: base.advanced(by: sliceStart), count: sliceCount)
            }
            guard wroteSlice else { return }

            if chunkEnd == reqEnd { break }
            cursor = chunkEnd + 1
        }
    }

    private static func normalizeEncryptedSamples(_ input: [DramaBoxSample]) -> [EncryptedSample] {
        var rawSamples: [EncryptedSample] = []
        rawSamples.reserveCapacity(input.count)

        for sample in input {
            guard sample.encrypted, sample.size >= 16 else { continue }
            let encLen = sample.size & ~UInt64(15)
            let (_, overflow) = sample.offset.addingReportingOverflow(encLen)
            guard !overflow else { continue }
            rawSamples.append(EncryptedSample(offset: sample.offset, encryptedLength: encLen))
        }

        return sortAndNormalize(rawSamples)
    }

    private static func parsePackedEncryptedSamples(_ data: Data) -> [EncryptedSample] {
        let count = data.count / 12
        guard count > 0 else { return [] }

        var rawSamples: [EncryptedSample] = []
        rawSamples.reserveCapacity(count)

        data.withUnsafeBytes { raw in
            guard let bytes = raw.baseAddress?.assumingMemoryBound(to: UInt8.self) else { return }

            for i in 0..<count {
                let base = i * 12
                let offset: UInt64 =
                    (UInt64(bytes[base + 0]) << 56) |
                    (UInt64(bytes[base + 1]) << 48) |
                    (UInt64(bytes[base + 2]) << 40) |
                    (UInt64(bytes[base + 3]) << 32) |
                    (UInt64(bytes[base + 4]) << 24) |
                    (UInt64(bytes[base + 5]) << 16) |
                    (UInt64(bytes[base + 6]) << 8) |
                    UInt64(bytes[base + 7])

                let size: UInt32 =
                    (UInt32(bytes[base + 8]) << 24) |
                    (UInt32(bytes[base + 9]) << 16) |
                    (UInt32(bytes[base + 10]) << 8) |
                    UInt32(bytes[base + 11])

                guard size >= 16 else { continue }
                let encLen = UInt64(size & ~UInt32(15))
                let (_, overflow) = offset.addingReportingOverflow(encLen)
                guard !overflow else { continue }
                rawSamples.append(EncryptedSample(offset: offset, encryptedLength: encLen))
            }
        }

        return sortAndNormalize(rawSamples)
    }

    private static func sortAndNormalize(_ input: [EncryptedSample]) -> [EncryptedSample] {
        guard !input.isEmpty else { return [] }

        var rawSamples = input
        // Sort by offset ascending, then wider interval first so normalization
        // preserves maximal coverage and produces strictly disjoint intervals.
        rawSamples.sort { a, b in
            if a.offset != b.offset { return a.offset < b.offset }
            return a.encryptedLength > b.encryptedLength
        }

        var normalized: [EncryptedSample] = []
        normalized.reserveCapacity(rawSamples.count)
        for sample in rawSamples {
            if let prev = normalized.last, sample.offset < prev.encryptedEnd {
                if sample.encryptedEnd <= prev.encryptedEnd {
                    continue
                }
                let clampedStart = prev.encryptedEnd
                let clampedLen = (sample.encryptedEnd - clampedStart) & ~UInt64(15)
                if clampedLen >= 16 {
                    normalized.append(EncryptedSample(offset: clampedStart, encryptedLength: clampedLen))
                }
            } else {
                normalized.append(sample)
            }
        }

        return normalized
    }

    private static func sampleIndexAtOrBefore(_ pos: UInt64, in samples: [EncryptedSample]) -> Int? {
        var lo = 0
        var hi = samples.count
        while lo < hi {
            let mid = lo + (hi - lo) / 2
            if samples[mid].offset <= pos {
                lo = mid + 1
            } else {
                hi = mid
            }
        }
        return lo > 0 ? lo - 1 : nil
    }

    private static func alignEcbRange(
        start: UInt64,
        endInclusive: UInt64,
        in samples: [EncryptedSample]
    ) -> (alignedStart: UInt64, alignedEnd: UInt64) {
        var alignedStart = start
        if let firstIdx = sampleIndexAtOrBefore(start, in: samples) {
            let sample = samples[firstIdx]
            if start < sample.encryptedEnd {
                alignedStart = sample.offset + ((start - sample.offset) & ~UInt64(15))
            }
        }

        var alignedEnd = endInclusive
        if let lastIdx = sampleIndexAtOrBefore(endInclusive, in: samples) {
            let sample = samples[lastIdx]
            if endInclusive < sample.encryptedEnd {
                alignedEnd = sample.offset + ((endInclusive - sample.offset) | UInt64(15))
            }
        }

        return (alignedStart, alignedEnd)
    }

    private static func decryptEcbBufferInPlace(
        buffer: inout Data,
        bufferStartOffset: UInt64,
        samples: [EncryptedSample],
        cryptor: CCCryptorRef,
        scratch: inout Data
    ) -> Bool {
        guard !samples.isEmpty, !buffer.isEmpty else { return true }
        let bufferEndOffset = bufferStartOffset + UInt64(buffer.count)
        var idx = sampleIndexAtOrBefore(bufferStartOffset, in: samples) ?? 0
        let scratchSize = scratch.count
        guard scratchSize >= kCCBlockSizeAES128, scratchSize % kCCBlockSizeAES128 == 0 else {
            return false
        }

        return buffer.withUnsafeMutableBytes { bufRaw in
            guard let bufBase = bufRaw.baseAddress else { return true }
            return scratch.withUnsafeMutableBytes { scratchRaw in
                guard let scratchBase = scratchRaw.baseAddress else { return false }

                while idx < samples.count {
                    let sample = samples[idx]
                    if sample.offset >= bufferEndOffset { break }

                    if sample.encryptedEnd > bufferStartOffset {
                        let from = max(sample.offset, bufferStartOffset)
                        let to = min(sample.encryptedEnd, bufferEndOffset)
                        if to > from {
                            guard (from - sample.offset) % UInt64(kCCBlockSizeAES128) == 0 else {
                                return false
                            }
                            let available = Int(to - from)
                            let blockLength = available & ~15
                            if blockLength > 0 {
                                var localOffset = Int(from - bufferStartOffset)
                                var remaining = blockLength
                                while remaining > 0 {
                                    let step = min(remaining, scratchSize)
                                    var moved: size_t = 0
                                    let status = CCCryptorUpdate(
                                        cryptor,
                                        bufBase.advanced(by: localOffset),
                                        step,
                                        scratchBase,
                                        step,
                                        &moved
                                    )
                                    guard status == kCCSuccess, moved == step else {
                                        print("ReelfluxLocalStreamServer: AES-128-ECB decrypt failed (\(status))")
                                        return false
                                    }
                                    memcpy(bufBase.advanced(by: localOffset), scratchBase, step)
                                    localOffset += step
                                    remaining -= step
                                }
                            }
                        }
                    }
                    idx += 1
                }
                return true
            }
        }
    }

    // MARK: - Helpers

    private func buildUpstreamRequest(
        url: URL,
        method: String,
        headers: [String: String],
        rangeHeader: String?,
        disableCompression: Bool
    ) -> URLRequest {
        var req = URLRequest(url: url)
        req.httpMethod = method
        req.cachePolicy = .reloadIgnoringLocalCacheData
        for (key, value) in headers {
            if key.lowercased() == "host" { continue }
            req.setValue(value, forHTTPHeaderField: key)
        }
        if let rangeHeader, !rangeHeader.isEmpty {
            req.setValue(rangeHeader, forHTTPHeaderField: "Range")
        }
        if disableCompression {
            req.setValue("identity", forHTTPHeaderField: "Accept-Encoding")
        }
        return req
    }

    private func normalizedContentType(upstreamContentType: String, url: URL, data: Data) -> String {
        let trimmed = upstreamContentType.trimmingCharacters(in: .whitespacesAndNewlines)
        let lower = trimmed.lowercased()
        let isAlreadyMedia = lower.hasPrefix("video/") || lower.hasPrefix("audio/")

        if !isAlreadyMedia {
            let ext = url.pathExtension.lowercased()
            if ext == "ts" || Self.looksLikeMpegTS(data) {
                return "video/mp2t"
            }
        }
        return trimmed.isEmpty ? "application/octet-stream" : trimmed
    }

    private static func looksLikeMpegTS(_ data: Data) -> Bool {
        guard data.count >= 188 else { return false }
        let start = data.startIndex
        if data[start] != 0x47 { return false }
        if data.count >= 376 {
            return data[start + 188] == 0x47
        }
        return true
    }

    private func serveCompleteData(
        fd: Int32,
        data: Data,
        contentType: String,
        rangeHeader: String?,
        headOnly: Bool
    ) {
        let total = UInt64(data.count)
        if let rangeHeader, !rangeHeader.isEmpty, total > 0 {
            guard let parsed = Self.parseByteRange(rangeHeader, totalLength: total) else {
                sendResponse(
                    fd: fd,
                    status: 416,
                    reason: "Range Not Satisfiable",
                    headers: [
                        ("Content-Range", "bytes */\(total)"),
                        ("Accept-Ranges", "bytes"),
                    ],
                    body: Data(),
                    headOnly: headOnly
                )
                return
            }
            let slice = data.subdata(in: Int(parsed.start)..<Int(parsed.end + 1))
            sendResponse(
                fd: fd,
                status: 206,
                reason: "Partial Content",
                headers: [
                    ("Content-Type", contentType),
                    ("Accept-Ranges", "bytes"),
                    ("Content-Range", "bytes \(parsed.start)-\(parsed.end)/\(total)"),
                ],
                body: slice,
                headOnly: headOnly
            )
            return
        }

        sendResponse(
            fd: fd,
            status: 200,
            reason: "OK",
            headers: [
                ("Content-Type", contentType),
                ("Accept-Ranges", "bytes"),
            ],
            body: data,
            headOnly: headOnly
        )
    }

    private static func parseByteRange(_ header: String, totalLength: UInt64) -> (start: UInt64, end: UInt64)? {
        guard totalLength > 0 else { return nil }
        let trimmed = header.trimmingCharacters(in: .whitespacesAndNewlines)
        guard trimmed.lowercased().hasPrefix("bytes=") else { return nil }
        let spec = String(trimmed.dropFirst(6)).split(separator: ",").first.map(String.init) ?? ""
        let parts = spec.split(separator: "-", maxSplits: 1, omittingEmptySubsequences: false).map {
            String($0).trimmingCharacters(in: .whitespaces)
        }
        guard parts.count == 2 else { return nil }

        let startStr = parts[0]
        let endStr = parts[1]

        if startStr.isEmpty {
            guard let suffix = UInt64(endStr), suffix > 0 else { return nil }
            let start = suffix >= totalLength ? 0 : totalLength - suffix
            return (start, totalLength - 1)
        }

        guard let start = UInt64(startStr), start < totalLength else { return nil }
        if endStr.isEmpty {
            return (start, totalLength - 1)
        }
        guard let rawEnd = UInt64(endStr), rawEnd >= start else { return nil }
        return (start, min(rawEnd, totalLength - 1))
    }

    private static func parseContentRange(_ header: String) -> (start: UInt64, end: UInt64, total: UInt64?)? {
        let trimmed = header.trimmingCharacters(in: .whitespacesAndNewlines)
        guard trimmed.lowercased().hasPrefix("bytes ") else { return nil }
        let rest = String(trimmed.dropFirst(6)).trimmingCharacters(in: .whitespaces)
        let slashParts = rest.split(separator: "/", maxSplits: 1).map(String.init)
        guard slashParts.count == 2 else { return nil }
        let rangeParts = slashParts[0].split(separator: "-", maxSplits: 1).map(String.init)
        guard rangeParts.count == 2,
              let start = UInt64(rangeParts[0]),
              let end = UInt64(rangeParts[1]) else {
            return nil
        }
        let total = slashParts[1] == "*" ? nil : UInt64(slashParts[1])
        return (start, end, total)
    }

    // MARK: - Low-level HTTP Wire I/O

    private func readHTTPRequest(fd: Int32) -> HTTPRequest? {
        var buffer = Data()
        buffer.reserveCapacity(1024)
        var chunk = [UInt8](repeating: 0, count: 4096)
        let delimiter = Data([0x0D, 0x0A, 0x0D, 0x0A])
        let maxHeaderBytes = 64 * 1024

        var headerEndRange: Range<Data.Index>?
        while headerEndRange == nil {
            let n = Darwin.recv(fd, &chunk, chunk.count, 0)
            if n <= 0 {
                if n < 0 && errno == EINTR { continue }
                return nil
            }
            buffer.append(chunk, count: n)
            headerEndRange = buffer.range(of: delimiter)
            if buffer.count > maxHeaderBytes {
                return nil
            }
        }

        guard let headerEndRange else { return nil }
        let headerData = buffer.subdata(in: buffer.startIndex..<headerEndRange.lowerBound)
        guard let headerText = String(data: headerData, encoding: .utf8) ?? String(data: headerData, encoding: .isoLatin1) else {
            return nil
        }

        let lines = headerText.components(separatedBy: "\r\n")
        guard let requestLine = lines.first else { return nil }
        let parts = requestLine.split(separator: " ")
        guard parts.count >= 2 else { return nil }

        let method = String(parts[0]).uppercased()
        let rawTarget = String(parts[1])
        let path: String
        let query: String
        if let qIndex = rawTarget.firstIndex(of: "?") {
            path = String(rawTarget[..<qIndex])
            query = String(rawTarget[rawTarget.index(after: qIndex)...])
        } else {
            path = rawTarget
            query = ""
        }

        var headers: [String: String] = [:]
        for line in lines.dropFirst() {
            guard let colon = line.firstIndex(of: ":") else { continue }
            let name = String(line[..<colon]).trimmingCharacters(in: .whitespaces).lowercased()
            let value = String(line[line.index(after: colon)...]).trimmingCharacters(in: .whitespaces)
            headers[name] = value
        }

        return HTTPRequest(method: method, path: path, query: query, headers: headers)
    }

    private func sendSimpleError(fd: Int32, status: Int, reason: String, headOnly: Bool) {
        sendResponse(
            fd: fd,
            status: status,
            reason: reason,
            headers: [("Content-Type", "text/plain; charset=utf-8")],
            body: Data(reason.utf8),
            headOnly: headOnly
        )
    }

    private func sendResponseHeaders(
        fd: Int32,
        status: Int,
        reason: String,
        headers: [(String, String)]
    ) -> Bool {
        var head = "HTTP/1.1 \(status) \(reason)\r\n"
        for (name, value) in headers {
            head += "\(name): \(value)\r\n"
        }
        head += "Connection: close\r\n\r\n"
        return writeAll(fd: fd, data: Data(head.utf8))
    }

    private func sendHeadOnlyResponse(fd: Int32, status: Int, reason: String, headers: [(String, String)]) {
        _ = sendResponseHeaders(fd: fd, status: status, reason: reason, headers: headers)
    }

    private func sendResponse(
        fd: Int32,
        status: Int,
        reason: String,
        headers: [(String, String)],
        body: Data,
        headOnly: Bool
    ) {
        var outHeaders = headers
        if !outHeaders.contains(where: { $0.0.lowercased() == "content-length" }) {
            outHeaders.append(("Content-Length", "\(body.count)"))
        }

        guard sendResponseHeaders(fd: fd, status: status, reason: reason, headers: outHeaders) else { return }
        if !headOnly && !body.isEmpty {
            _ = writeAll(fd: fd, data: body)
        }
    }

    private func writeAll(fd: Int32, data: Data) -> Bool {
        data.withUnsafeBytes { raw in
            guard let base = raw.baseAddress else { return true }
            return writeAll(fd: fd, base: base, count: raw.count)
        }
    }

    private func writeAll(fd: Int32, base: UnsafeRawPointer, count: Int) -> Bool {
        var totalSent = 0
        while totalSent < count {
            let n = Darwin.send(fd, base.advanced(by: totalSent), count - totalSent, 0)
            if n > 0 {
                totalSent += n
            } else if n < 0 && errno == EINTR {
                continue
            } else {
                return false
            }
        }
        return true
    }

    // MARK: - URL & Encoding Utilities

    private func queryParam(named name: String, in query: String) -> String? {
        guard !query.isEmpty else { return nil }
        for pair in query.split(separator: "&") {
            let kv = pair.split(separator: "=", maxSplits: 1)
            guard kv.count == 2, String(kv[0]) == name else { continue }
            return String(kv[1]).removingPercentEncoding ?? String(kv[1])
        }
        return nil
    }

    private static func base64URLEncode(_ string: String) -> String {
        Data(string.utf8)
            .base64EncodedString()
            .replacingOccurrences(of: "+", with: "-")
            .replacingOccurrences(of: "/", with: "_")
            .replacingOccurrences(of: "=", with: "")
    }

    private static func base64URLDecode(_ string: String) -> String? {
        var base64 = string
            .replacingOccurrences(of: "-", with: "+")
            .replacingOccurrences(of: "_", with: "/")
        let remainder = base64.count % 4
        if remainder > 0 {
            base64 += String(repeating: "=", count: 4 - remainder)
        }
        guard let data = Data(base64Encoded: base64) else { return nil }
        return String(data: data, encoding: .utf8)
    }

    private static func sameOrigin(_ a: URL, _ b: URL) -> Bool {
        guard let schemeA = a.scheme?.lowercased(),
              let schemeB = b.scheme?.lowercased(),
              schemeA == schemeB,
              let hostA = a.host?.lowercased(),
              let hostB = b.host?.lowercased(),
              hostA == hostB else {
            return false
        }
        let portA = a.port ?? (schemeA == "https" ? 443 : 80)
        let portB = b.port ?? (schemeB == "https" ? 443 : 80)
        return portA == portB
    }

    private static func appendingPercentEncodedQuery(_ query: String, to url: URL) -> URL {
        var str = url.absoluteString
        if let hashIdx = str.firstIndex(of: "#") {
            str.insert(contentsOf: "?\(query)", at: hashIdx)
        } else {
            str += "?\(query)"
        }
        return URL(string: str) ?? url
    }

    private static func constantTimeEquals(_ a: String, _ b: String) -> Bool {
        let aBytes = Array(a.utf8)
        let bBytes = Array(b.utf8)
        guard aBytes.count == bBytes.count else { return false }
        var diff: UInt8 = 0
        for i in 0..<aBytes.count {
            diff |= aBytes[i] ^ bBytes[i]
        }
        return diff == 0
    }

    private static func randomHex(byteCount: Int) -> String {
        var bytes = [UInt8](repeating: 0, count: byteCount)
        let status = SecRandomCopyBytes(kSecRandomDefault, byteCount, &bytes)
        if status != errSecSuccess {
            for i in 0..<byteCount {
                bytes[i] = UInt8.random(in: 0...255)
            }
        }
        return bytes.map { String(format: "%02x", $0) }.joined()
    }
}

private extension URL {
    var reelfluxPercentEncodedQuery: String? {
        guard let qIdx = absoluteString.firstIndex(of: "?") else { return nil }
        let afterQ = absoluteString[absoluteString.index(after: qIdx)...]
        if let hashIdx = afterQ.firstIndex(of: "#") {
            return String(afterQ[..<hashIdx])
        }
        return String(afterQ)
    }
}
