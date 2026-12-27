import CommonCrypto
import Darwin
import Foundation
import Security
#if canImport(UIKit)
import UIKit
#endif

/// In-process 127.0.0.1 HTTP/1.1 loopback server for Reelflux playback:
/// - Rewrites master/media HLS playlists so every variant, segment, init map, and key routes
///   through an allowlisted per-session resource table.
/// - Serves the 16-byte AES-128 key for GoodShort `local://offline-key...` URIs.
/// - Decrypts ShortMax 1024-byte-header AES-128-CBC segments (partial and full) and streams
///   non-ShortMax segments without unbounded buffering.
/// - Decrypts DramaBox `*.encrypt.mp4` files by byte range.
final class ReelfluxLocalStreamServer: NSObject, @unchecked Sendable {
  static let shared = ReelfluxLocalStreamServer()

  enum StreamMode: String {
    case hls
    case shortmax
    case dramabox

    static func parse(_ raw: String) -> StreamMode? {
      StreamMode(rawValue: raw.trimmingCharacters(in: .whitespacesAndNewlines).lowercased())
    }
  }

  struct ServerError: Error {
    let message: String
  }

  private static let maxSessions = 24
  private static let maxResourcesPerSession = 4096
  private static let maxRequestHeaderBytes = 64 * 1024
  private static let maxPlaylistBytes = 8 * 1024 * 1024
  private static let maxShortmaxSegmentBytes = 64 * 1024 * 1024
  private static let maxErrorBodyBytes = 64 * 1024
  // A small first piece starts playback fast; larger ones need fewer round trips.
  private static let dramaboxFirstPieceBytes: UInt64 = 512 * 1024
  private static let dramaboxPieceBytes: UInt64 = 2 * 1024 * 1024
  private static let maxDramaboxFetchBytes = 17 * 1024 * 1024
  private static let peekBytes = 376
  private static let shortmaxHeaderSize = 1024
  private static let shortmaxMagic = Data("shortmax".utf8)
  private static let shortmaxIV = Data("shortmax00000000".utf8)
  private static let uriAttrRegex = try! NSRegularExpression(pattern: #"URI="([^"]+)""#, options: [])

  private static let forbiddenHeaderNames: Set<String> = [
    "host",
    "connection",
    "content-length",
    "transfer-encoding",
    "range",
    "accept-encoding",
  ]

  private static let sensitiveHeaderNames: Set<String> = [
    "authorization",
    "cookie",
    "proxy-authorization",
  ]

  private struct RegisteredResource {
    let url: URL
    let isPlaylist: Bool
  }

  private final class StreamSession {
    let token: String
    let upstreamURL: URL
    let headers: [String: String]
    let mode: StreamMode
    let hlsKeyData: Data?
    let fullSegment: Bool
    let dramaboxMasterKey: Data?

    private let dramaboxLock = NSLock()
    private var dramabox: DramaBoxMp4?

    private let resourceLock = NSLock()
    private var nextResourceId: UInt64 = 1
    private var resourcesById: [String: RegisteredResource] = [:]
    private var idByKey: [String: String] = [:]
    private var keyById: [String: String] = [:]
    private var resourceOrder: [String] = []

    init(
      token: String,
      upstreamURL: URL,
      headers: [String: String],
      mode: StreamMode,
      hlsKeyData: Data?,
      fullSegment: Bool,
      dramaboxMasterKey: Data?
    ) {
      self.token = token
      self.upstreamURL = upstreamURL
      self.headers = headers
      self.mode = mode
      self.hlsKeyData = hlsKeyData
      self.fullSegment = fullSegment
      self.dramaboxMasterKey = dramaboxMasterKey
    }

    /// Loads once per session. The lock makes parallel requests of the player wait for one load.
    func dramaboxFile(load: () throws -> DramaBoxMp4) rethrows -> DramaBoxMp4 {
      dramaboxLock.lock()
      defer { dramaboxLock.unlock() }
      if let dramabox { return dramabox }
      let loaded = try load()
      dramabox = loaded
      return loaded
    }

    func registerResource(url: URL, isPlaylist: Bool) -> String {
      let dedupeKey = "\(isPlaylist ? "p" : "f"):\(url.absoluteString)"
      resourceLock.lock()
      defer { resourceLock.unlock() }

      if let existing = idByKey[dedupeKey] {
        return existing
      }

      let id = String(nextResourceId)
      nextResourceId &+= 1
      resourcesById[id] = RegisteredResource(url: url, isPlaylist: isPlaylist)
      idByKey[dedupeKey] = id
      keyById[id] = dedupeKey
      resourceOrder.append(id)

      while resourceOrder.count > ReelfluxLocalStreamServer.maxResourcesPerSession {
        let evicted = resourceOrder.removeFirst()
        resourcesById.removeValue(forKey: evicted)
        if let evictedKey = keyById.removeValue(forKey: evicted) {
          idByKey.removeValue(forKey: evictedKey)
        }
      }
      return id
    }

    func resource(forId id: String) -> RegisteredResource? {
      resourceLock.lock()
      defer { resourceLock.unlock() }
      return resourcesById[id]
    }

    func headers(for targetURL: URL) -> [String: String] {
      guard !headers.isEmpty else { return [:] }
      let sameHost = upstreamURL.host?.lowercased() == targetURL.host?.lowercased()
      if sameHost {
        return headers
      }
      return headers.filter { !ReelfluxLocalStreamServer.sensitiveHeaderNames.contains($0.key.lowercased()) }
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
      guard let nextURL = request.url,
            let scheme = nextURL.scheme?.lowercased(),
            (scheme == "http" || scheme == "https"),
            let newHost = nextURL.host?.lowercased(),
            !newHost.isEmpty else {
        completionHandler(nil)
        return
      }

      lock.lock()
      let headers = taskHeaders[task.taskIdentifier]
      lock.unlock()

      var updated = request
      let originalHost = task.originalRequest?.url?.host?.lowercased()
      let sameHost = originalHost != nil && originalHost == newHost

      if let headers, !headers.isEmpty {
        for (key, value) in headers {
          let lower = key.lowercased()
          if lower == "host" { continue }
          if !sameHost && ReelfluxLocalStreamServer.sensitiveHeaderNames.contains(lower) {
            continue
          }
          updated.setValue(value, forHTTPHeaderField: key)
        }
      }
      if !sameHost {
        updated.setValue(nil, forHTTPHeaderField: "Authorization")
        updated.setValue(nil, forHTTPHeaderField: "Cookie")
        updated.setValue(nil, forHTTPHeaderField: "Proxy-Authorization")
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

  private let stateLock = NSLock()
  private var listenFD: Int32 = -1
  private var port: UInt16 = 0
  private var lastPort: UInt16 = 0
  private var listenerGeneration: UInt64 = 0
  private var sessions: [String: StreamSession] = [:]
  private var sessionOrder: [String] = []
  private var lifecycleObservers: [NSObjectProtocol] = []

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
  // Not lazy: parallel first requests would make several sessions, and `sessionDelegate` finds a task
  // by its identifier, which is unique only inside one session.
  private let urlSession: URLSession

  private static func makeURLSession(delegate: UpstreamSessionDelegate) -> URLSession {
    let config = URLSessionConfiguration.ephemeral
    config.timeoutIntervalForRequest = 30
    config.timeoutIntervalForResource = 120
    config.httpShouldSetCookies = false
    config.requestCachePolicy = .reloadIgnoringLocalCacheData
    let delegateQueue = OperationQueue()
    delegateQueue.name = "Reelflux.StreamServer.urlSession"
    delegateQueue.maxConcurrentOperationCount = 1
    return URLSession(configuration: config, delegate: delegate, delegateQueue: delegateQueue)
  }

  private override init() {
    urlSession = Self.makeURLSession(delegate: sessionDelegate)
    super.init()
    registerLifecycleObservers()
  }

  deinit {
    for observer in lifecycleObservers {
      NotificationCenter.default.removeObserver(observer)
    }
  }

  // MARK: - Public API

  func register(
    urlString: String,
    modeString: String,
    headers: [String: String]?,
    hlsKeyBase64: String?,
    fullSegment: Bool = false,
    dramaboxMasterKey: String? = nil
  ) throws -> URL {
    let trimmedURL = urlString.trimmingCharacters(in: .whitespacesAndNewlines)
    guard !trimmedURL.isEmpty,
          let upstreamURL = URL(string: trimmedURL),
          let scheme = upstreamURL.scheme?.lowercased(),
          (scheme == "http" || scheme == "https"),
          let host = upstreamURL.host,
          !host.isEmpty else {
      throw ServerError(message: "Invalid stream URL: expected an http or https URL with a host")
    }

    guard let mode = StreamMode.parse(modeString) else {
      throw ServerError(message: "Invalid stream mode '\(modeString)': expected 'hls', 'shortmax' or 'dramabox'")
    }
    let masterKeyData = dramaboxMasterKey.map { Data($0.utf8) }
    if mode == .dramabox, masterKeyData?.count != kCCKeySizeAES128 {
      throw ServerError(message: "Invalid dramaboxMasterKey: expected 16 characters")
    }

    let sanitizedHeaders = try Self.sanitizeHeaders(headers)
    let hlsKeyData = try Self.decodeOptionalKey(hlsKeyBase64)

    guard let listeningPort = ensureStarted() else {
      throw ServerError(message: "Failed to start local stream server on 127.0.0.1")
    }

    let sessionToken = Self.randomHex(byteCount: 16)
    let session = StreamSession(
      token: sessionToken,
      upstreamURL: upstreamURL,
      headers: sanitizedHeaders,
      mode: mode,
      hlsKeyData: hlsKeyData,
      fullSegment: fullSegment,
      dramaboxMasterKey: masterKeyData
    )

    stateLock.lock()
    sessions[sessionToken] = session
    sessionOrder.append(sessionToken)
    while sessionOrder.count > Self.maxSessions {
      let evicted = sessionOrder.removeFirst()
      sessions.removeValue(forKey: evicted)
    }
    stateLock.unlock()

    let endpoint = mode == .dramabox ? "video.mp4" : "stream.m3u8"
    guard let localURL = URL(string: "http://127.0.0.1:\(listeningPort)/\(sessionToken)/\(endpoint)") else {
      throw ServerError(message: "Failed to build local stream URL")
    }
    return localURL
  }

  func clearSessions() {
    stateLock.lock()
    sessions.removeAll(keepingCapacity: false)
    sessionOrder.removeAll(keepingCapacity: false)
    stateLock.unlock()
  }

  func ensureListeningAfterForeground() {
    stateLock.lock()
    let shouldVerify = listenFD >= 0 || lastPort != 0 || !sessions.isEmpty
    stateLock.unlock()
    guard shouldVerify else { return }
    _ = ensureStarted()
  }

  // MARK: - Socket Listener Lifecycle

  private func registerLifecycleObservers() {
    #if canImport(UIKit)
    let names: [NSNotification.Name] = [
      UIApplication.willEnterForegroundNotification,
      UIApplication.didBecomeActiveNotification,
    ]
    for name in names {
      let observer = NotificationCenter.default.addObserver(
        forName: name,
        object: nil,
        queue: nil
      ) { [weak self] _ in
        self?.ensureListeningAfterForeground()
      }
      lifecycleObservers.append(observer)
    }
    #endif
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
    guard fd >= 0 else { return nil }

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
    guard Darwin.getsockopt(fd, SOL_SOCKET, SO_ACCEPTCONN, &accepting, &acceptingLen) == 0,
          accepting != 0 else {
      return false
    }

    var socketError: Int32 = 0
    var errorLen = socklen_t(MemoryLayout<Int32>.size)
    guard Darwin.getsockopt(fd, SOL_SOCKET, SO_ERROR, &socketError, &errorLen) == 0,
          socketError == 0 else {
      return false
    }

    var pfd = pollfd(fd: fd, events: Int16(POLLIN), revents: 0)
    let pollResult = Darwin.poll(&pfd, 1, 0)
    if pollResult < 0 {
      if errno != EINTR { return false }
    } else if pollResult > 0 {
      let errorFlags = Int16(POLLERR | POLLHUP | POLLNVAL)
      if (pfd.revents & errorFlags) != 0 { return false }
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
        if err == EINTR || err == EAGAIN || err == EWOULDBLOCK || err == ECONNABORTED {
          continue
        }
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

  // MARK: - HTTP Request Routing

  private struct HTTPRequest {
    let method: String
    let path: String
    let headers: [String: String]
  }

  private func lookupSession(token candidate: String) -> (session: StreamSession?, activePort: UInt16) {
    stateLock.lock()
    defer { stateLock.unlock() }
    let activePort = port != 0 ? port : lastPort
    var matched: StreamSession?
    for (storedToken, session) in sessions {
      if Self.constantTimeEquals(candidate, storedToken) {
        matched = session
      }
    }
    return (matched, activePort)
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
    guard parts.count >= 2 else {
      sendSimpleError(fd: fd, status: 403, reason: "Forbidden", headOnly: headOnly)
      Darwin.close(fd)
      return
    }

    let (session, activePort) = lookupSession(token: parts[0])
    guard let session else {
      sendSimpleError(fd: fd, status: 403, reason: "Forbidden", headOnly: headOnly)
      Darwin.close(fd)
      return
    }

    let endpoint = parts[1]
    if endpoint == "key" && parts.count == 2 {
      handleKeyRequest(session: session, headOnly: headOnly, fd: fd)
      return
    }

    if session.mode == .dramabox {
      if endpoint == "video.mp4" && parts.count == 2 {
        handleDramabox(session: session, headOnly: headOnly, rangeHeader: request.headers["range"], fd: fd)
      } else {
        sendSimpleError(fd: fd, status: 404, reason: "Not Found", headOnly: headOnly)
        Darwin.close(fd)
      }
      return
    }

    if endpoint == "stream.m3u8" && parts.count == 2 {
      handleProxyTarget(
        session: session,
        targetURL: session.upstreamURL,
        explicitPlaylist: true,
        headOnly: headOnly,
        rangeHeader: request.headers["range"],
        port: activePort,
        fd: fd
      )
      return
    }

    if endpoint == "r" && parts.count == 3 {
      let idPart = parts[2]
      let resourceId = idPart.split(separator: ".", maxSplits: 1).first.map(String.init) ?? idPart
      guard let resource = session.resource(forId: resourceId) else {
        sendSimpleError(fd: fd, status: 404, reason: "Not Found", headOnly: headOnly)
        Darwin.close(fd)
        return
      }
      handleProxyTarget(
        session: session,
        targetURL: resource.url,
        explicitPlaylist: resource.isPlaylist,
        headOnly: headOnly,
        rangeHeader: request.headers["range"],
        port: activePort,
        fd: fd
      )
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

  // MARK: - DramaBox MP4

  private struct UpstreamFailure: Error {
    let status: Int
  }

  private func handleDramabox(session: StreamSession, headOnly: Bool, rangeHeader: String?, fd: Int32) {
    defer { Darwin.close(fd) }

    // The player stops reading while its buffer is full, which can take minutes for a whole file.
    var sendTimeout = timeval(tv_sec: 600, tv_usec: 0)
    _ = setsockopt(fd, SOL_SOCKET, SO_SNDTIMEO, &sendTimeout, socklen_t(MemoryLayout<timeval>.size))

    let file: DramaBoxMp4
    do {
      file = try session.dramaboxFile {
        try DramaBoxMp4.load(masterKey: session.dramaboxMasterKey ?? Data()) { start, end in
          try fetchRange(session: session, start: start, end: end)
        }
      }
    } catch {
      let status = (error as? UpstreamFailure)?.status ?? 502
      sendSimpleError(
        fd: fd,
        status: status,
        reason: HTTPURLResponse.localizedString(forStatusCode: status),
        headOnly: headOnly
      )
      return
    }

    var start: UInt64 = 0
    var end = file.size - 1
    let isRange = !(rangeHeader ?? "").isEmpty
    if let rangeHeader, isRange {
      guard let parsed = Self.parseByteRange(rangeHeader, totalLength: file.size) else {
        sendResponse(
          fd: fd,
          status: 416,
          reason: "Range Not Satisfiable",
          headers: [("Content-Range", "bytes */\(file.size)"), ("Accept-Ranges", "bytes")],
          body: Data(),
          headOnly: headOnly
        )
        return
      }
      (start, end) = parsed
    }

    var headers: [(String, String)] = [
      ("Content-Type", "video/mp4"),
      ("Accept-Ranges", "bytes"),
      ("Content-Length", "\(end - start + 1)"),
    ]
    if isRange {
      headers.append(("Content-Range", "bytes \(start)-\(end)/\(file.size)"))
    }

    var headersSent = false
    let sendHeaders = {
      headersSent = true
      return self.sendResponseHeaders(
        fd: fd,
        status: isRange ? 206 : 200,
        reason: isRange ? "Partial Content" : "OK",
        headers: headers
      )
    }
    if headOnly {
      _ = sendHeaders()
      return
    }

    var cursor = start
    while cursor <= end {
      let span = cursor == start ? Self.dramaboxFirstPieceBytes : Self.dramaboxPieceBytes
      let pieceEnd = min(end, cursor + span - 1)
      let aligned = file.align(start: cursor, end: pieceEnd)
      var piece: Data
      do {
        piece = try fetchRange(session: session, start: aligned.start, end: min(aligned.end, file.size - 1)).data
      } catch {
        if !headersSent {
          let status = (error as? UpstreamFailure)?.status ?? 502
          sendSimpleError(
            fd: fd,
            status: status,
            reason: HTTPURLResponse.localizedString(forStatusCode: status),
            headOnly: false
          )
        }
        return
      }
      guard file.decrypt(&piece, from: aligned.start) else {
        if !headersSent { sendSimpleError(fd: fd, status: 502, reason: "Bad Gateway", headOnly: false) }
        return
      }
      if !headersSent, !sendHeaders() { return }
      let from = piece.startIndex + Int(cursor - aligned.start)
      guard writeAll(fd: fd, data: piece[from..<(from + Int(pieceEnd - cursor + 1))]) else { return }
      cursor = pieceEnd + 1
    }
  }

  /// Reads exactly `start...end` (or up to the end of the file) of the session's upstream file.
  private func fetchRange(
    session: StreamSession,
    start: UInt64,
    end: UInt64
  ) throws -> (data: Data, total: UInt64) {
    let headers = session.headers(for: session.upstreamURL)
    let bridge = startUpstreamTask(
      request: buildUpstreamRequest(
        url: session.upstreamURL,
        method: "GET",
        headers: headers,
        rangeHeader: "bytes=\(start)-\(end)",
        disableCompression: true
      ),
      headers: headers
    )
    defer { bridge.cancel() }

    guard let response = bridge.waitForResponse().response else { throw UpstreamFailure(status: 502) }
    guard response.statusCode == 206 else {
      throw UpstreamFailure(status: response.statusCode >= 400 ? response.statusCode : 502)
    }
    guard let range = Self.parseContentRange(response.value(forHTTPHeaderField: "Content-Range") ?? ""),
          let total = range.total, range.start == start else {
      throw UpstreamFailure(status: 502)
    }
    let (data, exceeded, error) = readAll(from: bridge, maxBytes: Self.maxDramaboxFetchBytes)
    guard !exceeded, error == nil, UInt64(data.count) == min(end, total - 1) - start + 1 else {
      throw UpstreamFailure(status: 502)
    }
    return (data, total)
  }

  // MARK: - Upstream Fetching, Playlist Rewriting & Streaming

  private func startUpstreamTask(request: URLRequest, headers: [String: String]) -> StreamBridge {
    let bridge = StreamBridge()
    let task = urlSession.dataTask(with: request)
    sessionDelegate.register(task: task, headers: headers, bridge: bridge)
    task.resume()
    return bridge
  }

  private func readAll(
    from bridge: StreamBridge,
    initial: Data = Data(),
    maxBytes: Int
  ) -> (data: Data, exceededLimit: Bool, error: Error?) {
    var buffer = initial
    if buffer.count > maxBytes {
      bridge.cancel()
      return (buffer, true, nil)
    }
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
    let mayNeedFullSegment = session.mode == .shortmax && !urlLooksLikePlaylist
    let upstreamRange = (urlLooksLikePlaylist || mayNeedFullSegment) ? nil : rangeHeader
    let upstreamMethod = (headOnly && !urlLooksLikePlaylist && !mayNeedFullSegment) ? "HEAD" : "GET"
    let requestHeaders = session.headers(for: targetURL)

    let req = buildUpstreamRequest(
      url: targetURL,
      method: upstreamMethod,
      headers: requestHeaders,
      rangeHeader: upstreamRange,
      disableCompression: !urlLooksLikePlaylist
    )

    let bridge = startUpstreamTask(request: req, headers: requestHeaders)
    defer { bridge.cancel() }

    let (httpResponse, responseError) = bridge.waitForResponse()
    if responseError != nil {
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
    let looksLikePlaylist = urlLooksLikePlaylist
      || contentType.lowercased().contains("mpegurl")
      || effectiveURL.pathExtension.lowercased() == "m3u8"

    if looksLikePlaylist && upstreamRange == nil {
      let (body, exceeded, streamErr) = readAll(from: bridge, maxBytes: Self.maxPlaylistBytes)
      if exceeded || streamErr != nil {
        sendSimpleError(fd: fd, status: 502, reason: "Bad Gateway", headOnly: headOnly)
        return
      }
      if isHLSPlaylist(url: effectiveURL, contentType: contentType, data: body) {
        serveRewrittenPlaylist(body: body, baseURL: effectiveURL, session: session, port: port, headOnly: headOnly, fd: fd)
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
      let ct = normalizedContentType(upstreamContentType: contentType, url: effectiveURL, data: body)
      serveCompleteData(fd: fd, data: body, contentType: ct, rangeHeader: rangeHeader, headOnly: headOnly)
      return
    }

    let reason = HTTPURLResponse.localizedString(forStatusCode: statusCode)
    let contentEncoding = httpResponse.value(forHTTPHeaderField: "Content-Encoding")?
      .trimmingCharacters(in: .whitespacesAndNewlines)
      .lowercased() ?? ""
    let isIdentityEncoding = contentEncoding.isEmpty || contentEncoding == "identity"

    if headOnly && upstreamMethod == "HEAD" {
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
      _ = sendResponseHeaders(fd: fd, status: statusCode, reason: reason, headers: outHeaders)
      return
    }

    // Peek up to 376 bytes to detect disguised playlists, ShortMax magic, or MPEG-TS sync bytes.
    var initialData = Data()
    while initialData.count < Self.peekBytes {
      guard let chunk = bridge.nextChunk() else { break }
      initialData.append(chunk)
    }
    if initialData.isEmpty && bridge.streamError != nil {
      sendSimpleError(fd: fd, status: 502, reason: "Bad Gateway", headOnly: headOnly)
      return
    }

    if upstreamRange == nil && Self.dataStartsWithExtM3U(initialData) {
      let (playlistData, exceeded, streamErr) = readAll(from: bridge, initial: initialData, maxBytes: Self.maxPlaylistBytes)
      if exceeded || streamErr != nil {
        sendSimpleError(fd: fd, status: 502, reason: "Bad Gateway", headOnly: headOnly)
        return
      }
      serveRewrittenPlaylist(body: playlistData, baseURL: effectiveURL, session: session, port: port, headOnly: headOnly, fd: fd)
      return
    }

    if Self.dataStartsWithShortmaxMagic(initialData) {
      let startsAtZero = statusCode == 200
        || (statusCode == 206 && Self.parseContentRange(httpResponse.value(forHTTPHeaderField: "Content-Range") ?? "")?.start == 0)

      if upstreamRange == nil && startsAtZero {
        let (fullBody, exceeded, streamErr) = readAll(from: bridge, initial: initialData, maxBytes: Self.maxShortmaxSegmentBytes)
        if exceeded || streamErr != nil {
          sendSimpleError(fd: fd, status: 502, reason: "Bad Gateway", headOnly: headOnly)
          return
        }
        if Self.hasShortmaxHeader(fullBody) {
          serveDecryptedShortmax(
            body: fullBody,
            targetURL: targetURL,
            effectiveURL: effectiveURL,
            session: session,
            rangeHeader: rangeHeader,
            headOnly: headOnly,
            fd: fd
          )
          return
        }
        let ct = normalizedContentType(upstreamContentType: contentType, url: effectiveURL, data: fullBody)
        serveCompleteData(fd: fd, data: fullBody, contentType: ct, rangeHeader: rangeHeader, headOnly: headOnly)
        return
      } else if startsAtZero {
        bridge.cancel()
        fetchAndServeShortmaxSegment(
          session: session,
          targetURL: targetURL,
          rangeHeader: rangeHeader,
          headOnly: headOnly,
          fd: fd
        )
        return
      }
    }

    // If a client sent a Range header or HEAD in shortmax mode for a non-ShortMax resource,
    // satisfy the Range/HEAD locally without sending unrequested bytes.
    if upstreamRange == nil && (rangeHeader != nil || headOnly) {
      let (body, exceeded, streamErr) = readAll(from: bridge, initial: initialData, maxBytes: Self.maxShortmaxSegmentBytes)
      if exceeded || streamErr != nil {
        sendSimpleError(fd: fd, status: 502, reason: "Bad Gateway", headOnly: headOnly)
        return
      }
      let ct = normalizedContentType(upstreamContentType: contentType, url: effectiveURL, data: body)
      serveCompleteData(fd: fd, data: body, contentType: ct, rangeHeader: rangeHeader, headOnly: headOnly)
      return
    }

    // Stream plain content chunk-by-chunk with backpressure.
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
    let requestHeaders = session.headers(for: targetURL)
    let req = buildUpstreamRequest(
      url: targetURL,
      method: "GET",
      headers: requestHeaders,
      rangeHeader: nil,
      disableCompression: true
    )
    let bridge = startUpstreamTask(request: req, headers: requestHeaders)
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
      let ct = normalizedContentType(upstreamContentType: contentType, url: effectiveURL, data: body)
      serveCompleteData(fd: fd, data: body, contentType: ct, rangeHeader: rangeHeader, headOnly: headOnly)
    }
  }

  private func serveRewrittenPlaylist(
    body: Data,
    baseURL: URL,
    session: StreamSession,
    port: UInt16,
    headOnly: Bool,
    fd: Int32
  ) {
    let rewritten = rewritePlaylist(data: body, baseURL: baseURL, session: session, port: port)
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
    let forceFull = session.fullSegment
      || targetURL.absoluteString.range(of: "hls-encrypted-full", options: .caseInsensitive) != nil
      || effectiveURL.absoluteString.range(of: "hls-encrypted-full", options: .caseInsensitive) != nil
      || session.upstreamURL.absoluteString.range(of: "hls-encrypted-full", options: .caseInsensitive) != nil

    guard let decrypted = Self.decryptShortmaxSegment(data: body, forceFull: forceFull) else {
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

  // MARK: - Playlist Rewriting

  private func isHLSPlaylist(url: URL, contentType: String, data: Data) -> Bool {
    if contentType.lowercased().contains("mpegurl") { return true }
    if Self.dataStartsWithExtM3U(data) { return true }
    if url.pathExtension.lowercased() == "m3u8" && data.isEmpty { return true }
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

    // Swift reads "\r\n" as one Character, so a split on "\n" would not find these line ends.
    let lines = text.split(omittingEmptySubsequences: false, whereSeparator: \.isNewline)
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
          let isKeyTag = trimmed.hasPrefix("#EXT-X-KEY:") || trimmed.hasPrefix("#EXT-X-SESSION-KEY:")
          let isPlaylistTag = trimmed.hasPrefix("#EXT-X-MEDIA:")
            || trimmed.hasPrefix("#EXT-X-I-FRAME-STREAM-INF:")
            || trimmed.hasPrefix("#EXT-X-RENDITION-REPORT:")
          output.append(
            rewriteURIAttributes(
              in: trimmed,
              baseURL: baseURL,
              session: session,
              port: port,
              isKeyTag: isKeyTag,
              forcePlaylist: isPlaylistTag
            )
          )
        } else {
          output.append(trimmed)
        }
        continue
      }

      let isPlaylist = expectingVariantPlaylist || Self.urlStringHasM3U8Extension(trimmed)
      expectingVariantPlaylist = false

      if let rewritten = rewriteResourceURI(
        trimmed,
        baseURL: baseURL,
        session: session,
        port: port,
        isPlaylist: isPlaylist,
        isSegmentLine: !isPlaylist
      ) {
        output.append(rewritten)
      } else {
        output.append(trimmed)
      }
    }

    return Data((output.joined(separator: "\n") + "\n").utf8)
  }

  private func rewriteURIAttributes(
    in line: String,
    baseURL: URL,
    session: StreamSession,
    port: UInt16,
    isKeyTag: Bool,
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

      if isKeyTag && lowerURI.hasPrefix("local://offline-key"), session.hlsKeyData != nil {
        let keyURL = "http://127.0.0.1:\(port)/\(session.token)/key"
        mutable.replaceSubrange(uriRange, with: keyURL)
        continue
      }

      if lowerURI.hasPrefix("data:") || lowerURI.hasPrefix("skd://") {
        continue
      }

      let isPlaylist = forcePlaylist || Self.urlStringHasM3U8Extension(rawURI)
      if let rewritten = rewriteResourceURI(
        rawURI,
        baseURL: baseURL,
        session: session,
        port: port,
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
    isPlaylist: Bool,
    isSegmentLine: Bool
  ) -> String? {
    guard let resolved = URL(string: rawURI, relativeTo: baseURL)
            .map({ Self.inheritSignedQuery($0.absoluteURL, from: baseURL) }),
          let scheme = resolved.scheme?.lowercased(),
          (scheme == "http" || scheme == "https"),
          let host = resolved.host,
          !host.isEmpty else {
      return nil
    }

    let targetIsPlaylist = isPlaylist || resolved.pathExtension.lowercased() == "m3u8"
    let resourceId = session.registerResource(url: resolved, isPlaylist: targetIsPlaylist)

    let suffix: String
    if targetIsPlaylist {
      suffix = ".m3u8"
    } else if let ext = Self.safeExtension(for: resolved) {
      suffix = ".\(ext)"
    } else if isSegmentLine && session.mode == .shortmax {
      suffix = ".ts"
    } else {
      suffix = ""
    }

    return "http://127.0.0.1:\(port)/\(session.token)/r/\(resourceId)\(suffix)"
  }

  /// Vigloo signs only the master playlist; its relative links need the same CloudFront query.
  private static func inheritSignedQuery(_ child: URL, from parent: URL) -> URL {
    guard (child.query ?? "").isEmpty,
          child.scheme == parent.scheme, child.host == parent.host, child.port == parent.port,
          let signed = URLComponents(url: parent, resolvingAgainstBaseURL: true),
          signed.queryItems?.contains(where: { $0.name == "Key-Pair-Id" }) == true,
          var components = URLComponents(url: child, resolvingAgainstBaseURL: true) else {
      return child
    }
    components.percentEncodedQuery = signed.percentEncodedQuery
    return components.url ?? child
  }

  // MARK: - ShortMax AES-128-CBC Decryption

  private static func dataStartsWithShortmaxMagic(_ data: Data) -> Bool {
    data.count >= shortmaxMagic.count && data.prefix(shortmaxMagic.count) == shortmaxMagic
  }

  private static func hasShortmaxHeader(_ data: Data) -> Bool {
    data.count > shortmaxHeaderSize && data.prefix(shortmaxMagic.count) == shortmaxMagic
  }

  static func decryptShortmaxSegment(data: Data, forceFull: Bool) -> Data? {
    guard data.count > shortmaxHeaderSize else { return nil }

    guard let keyOffsetStr = String(data: data.subdata(in: 16..<20), encoding: .ascii)?
            .trimmingCharacters(in: .whitespacesAndNewlines),
          let keyOffset = Int(keyOffsetStr),
          keyOffset >= 0,
          keyOffset + kCCKeySizeAES128 <= shortmaxHeaderSize else {
      return nil
    }

    let key = data.subdata(in: keyOffset..<(keyOffset + kCCKeySizeAES128))
    let body = data.subdata(in: shortmaxHeaderSize..<data.count)

    if forceFull {
      return aes128CBCDecryptPKCS7(ciphertext: body, key: key, iv: shortmaxIV)
    }

    // The 1 KB header has no explicit partial-vs-full flag. Try partial using bytes 20..24
    // when valid; fall back to full decryption if partial fails or looks unaligned vs MPEG-TS.
    let parsedCipherLen = String(data: data.subdata(in: 20..<24), encoding: .ascii)
      .flatMap { Int($0.trimmingCharacters(in: .whitespacesAndNewlines)) }

    if let cipherLen = parsedCipherLen,
       cipherLen > 0,
       cipherLen <= body.count,
       cipherLen % kCCBlockSizeAES128 == 0,
       let plainHead = aes128CBCDecryptPKCS7(ciphertext: body.subdata(in: 0..<cipherLen), key: key, iv: shortmaxIV) {
      if cipherLen == body.count {
        return plainHead
      }

      var partialOut = plainHead
      partialOut.append(body.subdata(in: cipherLen..<body.count))

      if body.count % kCCBlockSizeAES128 != 0 || hasMpegTsTailSync(partialOut, afterOffset: plainHead.count) {
        return partialOut
      }

      if let fullOut = aes128CBCDecryptPKCS7(ciphertext: body, key: key, iv: shortmaxIV),
         mpegTsSyncScore(fullOut) > mpegTsSyncScore(partialOut) {
        return fullOut
      }
      return partialOut
    }

    return aes128CBCDecryptPKCS7(ciphertext: body, key: key, iv: shortmaxIV)
  }

  private static func hasMpegTsTailSync(_ data: Data, afterOffset offset: Int) -> Bool {
    let firstTailPacket = ((offset + 187) / 188) * 188
    guard firstTailPacket < data.count else { return false }
    let start = data.startIndex
    guard data[start + firstTailPacket] == 0x47 else { return false }
    if firstTailPacket + 188 < data.count {
      return data[start + firstTailPacket + 188] == 0x47
    }
    return true
  }

  private static func mpegTsSyncScore(_ data: Data) -> Int {
    let packetCount = data.count / 188
    guard packetCount > 0 else { return 0 }
    let start = data.startIndex
    var score = 0
    let headChecks = min(packetCount, 4)
    for i in 0..<headChecks {
      if data[start + i * 188] == 0x47 { score += 1 }
    }
    if packetCount > 4 {
      let tailStart = max(4, packetCount - 4)
      for i in tailStart..<packetCount {
        if data[start + i * 188] == 0x47 { score += 1 }
      }
    }
    return score
  }

  private static func aes128CBCDecryptPKCS7(ciphertext: Data, key: Data, iv: Data) -> Data? {
    guard key.count == kCCKeySizeAES128,
          iv.count == kCCBlockSizeAES128,
          !ciphertext.isEmpty,
          ciphertext.count % kCCBlockSizeAES128 == 0 else {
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
      return nil
    }

    let pad = Int(outData[outLength - 1])
    guard pad >= 1, pad <= kCCBlockSizeAES128, pad <= outLength else {
      return nil
    }
    var diff: UInt8 = 0
    for i in (outLength - pad)..<outLength {
      diff |= outData[i] ^ UInt8(pad)
    }
    guard diff == 0 else { return nil }

    outData.count = outLength - pad
    return outData
  }

  // MARK: - HTTP & Validation Helpers

  private static func decodeOptionalKey(_ raw: String?) throws -> Data? {
    guard let raw else { return nil }
    let trimmed = raw.trimmingCharacters(in: .whitespacesAndNewlines)
    if trimmed.isEmpty { return nil }
    guard let data = Data(base64Encoded: trimmed, options: .ignoreUnknownCharacters),
          data.count == kCCKeySizeAES128 else {
      throw ServerError(message: "Invalid hlsKeyBase64: expected a base64-encoded 16-byte AES-128 key")
    }
    return data
  }

  private static func sanitizeHeaders(_ raw: [String: String]?) throws -> [String: String] {
    guard let raw, !raw.isEmpty else { return [:] }
    var out: [String: String] = [:]
    for (rawName, rawValue) in raw.sorted(by: { $0.key < $1.key }) {
      let name = trimHTTPWhitespace(rawName)
      guard isValidHeaderName(name) else {
        throw ServerError(message: "Invalid HTTP header name '\(rawName)'")
      }
      if forbiddenHeaderNames.contains(name.lowercased()) {
        continue
      }
      let value = trimHTTPWhitespace(rawValue)
      guard isValidHeaderValue(value) else {
        throw ServerError(message: "Invalid HTTP header value for '\(name)'")
      }
      if let existing = out.keys.first(where: { $0.caseInsensitiveCompare(name) == .orderedSame }),
         existing != name {
        out.removeValue(forKey: existing)
      }
      out[name] = value
    }
    return out
  }

  private static func isValidHeaderName(_ name: String) -> Bool {
    guard !name.isEmpty else { return false }
    for scalar in name.unicodeScalars {
      let v = scalar.value
      let isAlphaNum = (v >= 0x30 && v <= 0x39)
        || (v >= 0x41 && v <= 0x5A)
        || (v >= 0x61 && v <= 0x7A)
      if isAlphaNum { continue }
      switch v {
      case 0x21, 0x23, 0x24, 0x25, 0x26, 0x27, 0x2A, 0x2B, 0x2D, 0x2E,
           0x5E, 0x5F, 0x60, 0x7C, 0x7E:
        continue
      default:
        return false
      }
    }
    return true
  }

  private static func isValidHeaderValue(_ value: String) -> Bool {
    for scalar in value.unicodeScalars {
      let v = scalar.value
      if v == 0x09 { continue }
      if v < 0x20 || v >= 0x7F { return false }
    }
    return true
  }

  private static func trimHTTPWhitespace(_ string: String) -> String {
    var scalars = string.unicodeScalars[...]
    while let first = scalars.first, first.value == 0x20 || first.value == 0x09 {
      scalars = scalars.dropFirst()
    }
    while let last = scalars.last, last.value == 0x20 || last.value == 0x09 {
      scalars = scalars.dropLast()
    }
    return String(scalars)
  }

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
      if url.pathExtension.lowercased() == "ts" || Self.looksLikeMpegTS(data) {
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

  private static func urlStringHasM3U8Extension(_ raw: String) -> Bool {
    let pathOnly = raw.split(separator: "?", maxSplits: 1).first
      .flatMap { $0.split(separator: "#", maxSplits: 1).first }
      .map(String.init) ?? raw
    return pathOnly.lowercased().hasSuffix(".m3u8")
  }

  private static func safeExtension(for url: URL) -> String? {
    let ext = url.pathExtension.lowercased()
    guard !ext.isEmpty, ext.count <= 5 else { return nil }
    guard ext.unicodeScalars.allSatisfy({
      ($0.value >= 0x30 && $0.value <= 0x39) || ($0.value >= 0x61 && $0.value <= 0x7A)
    }) else {
      return nil
    }
    return ext
  }

  // MARK: - Low-level HTTP Wire I/O

  private func readHTTPRequest(fd: Int32) -> HTTPRequest? {
    var buffer = Data()
    buffer.reserveCapacity(1024)
    var chunk = [UInt8](repeating: 0, count: 4096)
    let delimiter = Data([0x0D, 0x0A, 0x0D, 0x0A])

    var headerEndRange: Range<Data.Index>?
    while headerEndRange == nil {
      let n = Darwin.recv(fd, &chunk, chunk.count, 0)
      if n <= 0 {
        if n < 0 && errno == EINTR { continue }
        return nil
      }
      buffer.append(chunk, count: n)
      headerEndRange = buffer.range(of: delimiter)
      if buffer.count > Self.maxRequestHeaderBytes {
        return nil
      }
    }

    guard let headerEndRange else { return nil }
    let headerData = buffer.subdata(in: buffer.startIndex..<headerEndRange.lowerBound)
    guard let headerText = String(data: headerData, encoding: .utf8)
            ?? String(data: headerData, encoding: .isoLatin1) else {
      return nil
    }

    let lines = headerText.components(separatedBy: "\r\n")
    guard let requestLine = lines.first else { return nil }
    let parts = requestLine.split(separator: " ")
    guard parts.count >= 2 else { return nil }

    let method = String(parts[0]).uppercased()
    let rawTarget = String(parts[1])
    let path = rawTarget.split(separator: "?", maxSplits: 1).first.map(String.init) ?? rawTarget

    var headers: [String: String] = [:]
    for line in lines.dropFirst() {
      guard let colon = line.firstIndex(of: ":") else { continue }
      let name = String(line[..<colon]).trimmingCharacters(in: .whitespaces).lowercased()
      let value = String(line[line.index(after: colon)...]).trimmingCharacters(in: .whitespaces)
      headers[name] = value
    }

    return HTTPRequest(method: method, path: path, headers: headers)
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
      var totalSent = 0
      while totalSent < raw.count {
        let n = Darwin.send(fd, base.advanced(by: totalSent), raw.count - totalSent, 0)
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
