package com.reelflux.plugins.stream_server

import android.util.Base64
import android.util.Log
import java.io.BufferedInputStream
import java.io.BufferedOutputStream
import java.io.ByteArrayOutputStream
import java.io.IOException
import java.io.InputStream
import java.net.HttpURLConnection
import java.net.InetAddress
import java.net.ServerSocket
import java.net.Socket
import java.net.URI
import java.net.URL
import java.net.URLDecoder
import java.nio.ByteBuffer
import java.nio.ByteOrder
import java.security.MessageDigest
import java.security.SecureRandom
import java.util.Locale
import java.util.concurrent.ConcurrentHashMap
import java.util.concurrent.ExecutorService
import java.util.concurrent.LinkedBlockingQueue
import java.util.concurrent.RejectedExecutionHandler
import java.util.concurrent.ThreadFactory
import java.util.concurrent.ThreadPoolExecutor
import java.util.concurrent.TimeUnit
import java.util.concurrent.atomic.AtomicInteger
import javax.crypto.Cipher
import javax.crypto.spec.IvParameterSpec
import javax.crypto.spec.SecretKeySpec

/**
 * In-process 127.0.0.1 loopback HTTP server for ReelFlux stream playback:
 * - HLS `.m3u8` master and media playlist rewriting (`#EXT-X-KEY`, `#EXT-X-MAP`,
 *   `#EXT-X-MEDIA`, variant/segment URIs, query propagation, local key delivery)
 *   with custom upstream HTTP headers
 * - ShortMax 1024-byte header parsing and AES-128-CBC (IV `shortmax00000000`,
 *   PKCS#7) segment decryption (`mode == "shortmax"` or auto-detected by magic)
 * - DramaBox chunked HTTP `Range` (`206 Partial Content` / `200` / `HEAD`) MP4
 *   sample-table AES-128-ECB decryption (`mode == "dramabox"`)
 *
 * Protected by a random per-process 16-byte hex token; requests without a
 * valid token receive `403 Forbidden`.
 */
internal object ReelfluxLocalStreamServer {

    enum class StreamMode {
        HLS,
        SHORTMAX,
        DRAMABOX,
        ;

        companion object {
            fun parse(raw: String?): StreamMode? {
                if (raw.isNullOrBlank()) return null
                return when (raw.trim().lowercase(Locale.ROOT)) {
                    "hls", "plain" -> HLS
                    "shortmax", "shortmax-ts" -> SHORTMAX
                    "dramabox", "aes-128-ecb-mp4" -> DRAMABOX
                    else -> null
                }
            }
        }
    }

    data class DramaBoxSample(
        val offset: Long,
        val size: Long,
        val encrypted: Boolean,
    )

    data class DramaBoxConfig(
        val totalSize: Long?,
        val moovStart: Long?,
        val moovEnd: Long?,
        val keyBase64: String?,
        val samples: List<DramaBoxSample>,
        val samplesBase64: String?,
    )

    data class RegistrationOptions(
        val mode: StreamMode,
        val headers: Map<String, String>,
        val propagateQuery: Boolean,
        val hlsKeyBase64: String?,
        val fullSegment: Boolean,
        val dramaBox: DramaBoxConfig?,
    )

    private const val TAG = "ReelfluxStreamServer"
    private const val MAX_SESSIONS = 64
    private const val MAX_HEADER_BYTES = 65_536
    private const val MAX_PLAYLIST_BYTES = 16 * 1024 * 1024
    private const val MAX_SHORTMAX_SEGMENT_BYTES = 64 * 1024 * 1024
    private const val MAX_ERROR_BODY_BYTES = 64 * 1024
    private const val MAX_REDIRECTS = 10
    private const val SOCKET_TIMEOUT_MS = 30_000
    private const val CONNECT_TIMEOUT_MS = 15_000
    private const val READ_TIMEOUT_MS = 30_000
    private const val STREAM_BUFFER_SIZE = 32 * 1024
    private const val PEEK_BYTES = 376
    private const val ECB_CHUNK_SIZE = 512 * 1024L
    private const val SHORTMAX_HEADER_BYTES = 1024

    private val SHORTMAX_MAGIC = "shortmax".toByteArray(Charsets.US_ASCII)
    private val SHORTMAX_IV = "shortmax00000000".toByteArray(Charsets.US_ASCII)
    private val URI_ATTR_REGEX = Regex("""URI="([^"]+)"""")
    private val PLAYLIST_URI_TAGS = listOf("#EXT-X-MEDIA:", "#EXT-X-I-FRAME-STREAM-INF:")
    private val FILE_URI_TAGS = listOf(
        "#EXT-X-KEY:",
        "#EXT-X-SESSION-KEY:",
        "#EXT-X-MAP:",
        "#EXT-X-PART:",
        "#EXT-X-PRELOAD-HINT:",
    )

    private val random = SecureRandom()
    private val token: String = randomHex(16)
    private val tokenBytes: ByteArray = token.toByteArray(Charsets.US_ASCII)

    private val serverLock = Any()

    @Volatile
    private var serverSocket: ServerSocket? = null

    @Volatile
    private var port: Int = 0

    private class ClientTask(val socket: Socket) : Runnable {
        override fun run() {
            handleClient(socket)
        }
    }

    private class ResponseWriter(private val output: BufferedOutputStream) {
        var headersSent: Boolean = false
            private set

        fun writeHeaders(
            statusCode: Int,
            statusText: String,
            contentType: String,
            contentLength: Long,
            extraHeaders: Map<String, String> = emptyMap(),
        ) {
            val sb = StringBuilder(256)
            sb.append("HTTP/1.1 ").append(statusCode).append(' ').append(statusText).append("\r\n")
            if (contentType.isNotBlank()) {
                sb.append("Content-Type: ").append(contentType).append("\r\n")
            }
            if (contentLength >= 0L) {
                sb.append("Content-Length: ").append(contentLength).append("\r\n")
            }
            for ((k, v) in extraHeaders) {
                sb.append(k).append(": ").append(v).append("\r\n")
            }
            sb.append("Connection: close\r\n\r\n")
            headersSent = true
            output.write(sb.toString().toByteArray(Charsets.ISO_8859_1))
        }

        fun write(bytes: ByteArray) {
            output.write(bytes)
        }

        fun write(bytes: ByteArray, off: Int, len: Int) {
            output.write(bytes, off, len)
        }

        fun flush() {
            output.flush()
        }
    }

    private val workerCounter = AtomicInteger(1)
    private val executor: ExecutorService = ThreadPoolExecutor(
        4,
        24,
        30L,
        TimeUnit.SECONDS,
        LinkedBlockingQueue(64),
        ThreadFactory { runnable ->
            Thread(runnable, "ReelfluxStreamWorker-${workerCounter.getAndIncrement()}").apply {
                isDaemon = true
            }
        },
        RejectedExecutionHandler { runnable, _ ->
            if (runnable is ClientTask) {
                Log.w(TAG, "Stream worker pool saturated; rejecting connection with 503")
                runCatching {
                    runnable.socket.soTimeout = 1_000
                    val writer = ResponseWriter(BufferedOutputStream(runnable.socket.getOutputStream()))
                    sendSimpleResponse(writer, 503, "Service Unavailable", "Server busy")
                }
                runCatching { runnable.socket.close() }
            }
        },
    ).apply {
        allowCoreThreadTimeOut(true)
    }

    private val sessions = ConcurrentHashMap<String, StreamSession>()

    private class EcbSampleIndex(
        val offsets: LongArray,
        val encLengths: LongArray,
    ) {
        val isEmpty: Boolean
            get() = offsets.isEmpty()

        fun regionAt(pos: Long): Int {
            var lo = 0
            var hi = offsets.size - 1
            var ans = -1
            while (lo <= hi) {
                val mid = (lo + hi) ushr 1
                if (offsets[mid] <= pos) {
                    ans = mid
                    lo = mid + 1
                } else {
                    hi = mid - 1
                }
            }
            return ans
        }

        fun alignRange(start: Long, endInclusive: Long): Pair<Long, Long> {
            if (offsets.isEmpty()) {
                return start to endInclusive
            }

            var alignedStart = start
            val first = regionAt(start)
            if (first >= 0 && start < offsets[first] + encLengths[first]) {
                alignedStart = offsets[first] + ((start - offsets[first]) and -16L)
            }

            var alignedEnd = endInclusive
            val last = regionAt(endInclusive)
            if (last >= 0 && endInclusive < offsets[last] + encLengths[last]) {
                alignedEnd = offsets[last] + ((endInclusive - offsets[last]) or 15L)
            }

            return alignedStart to alignedEnd
        }

        companion object {
            val EMPTY = EcbSampleIndex(LongArray(0), LongArray(0))
        }
    }

    private class StreamSession(
        val id: String,
        val sourceUrl: String,
        val headers: Map<String, String>,
        val mode: StreamMode,
        val propagateQuery: Boolean,
        val hlsKeyBytes: ByteArray?,
        val fullSegment: Boolean,
        val ecbKeyBytes: ByteArray?,
        val ecbSamples: EcbSampleIndex,
        val moovStart: Long?,
        val moovEnd: Long?,
        initialContentLength: Long = -1L,
        val createdAt: Long = System.currentTimeMillis(),
    ) {
        @Volatile
        var contentLength: Long = initialContentLength
    }

    // MARK: - Public API

    fun register(sourceUrl: String, options: RegistrationOptions): String {
        val activePort = ensureStarted()

        val propagateQuery = options.propagateQuery ||
            (extractRawQuery(sourceUrl)?.contains("Key-Pair-Id", ignoreCase = true) == true)
        val hlsKeyBytes = decodeFixedKey(options.hlsKeyBase64)
        val ecbKeyBytes = decodeFixedKey(options.dramaBox?.keyBase64)

        val ecbSamples = when {
            options.dramaBox == null -> EcbSampleIndex.EMPTY
            options.dramaBox.samples.isNotEmpty() -> buildSampleIndex(options.dramaBox.samples)
            !options.dramaBox.samplesBase64.isNullOrBlank() ->
                decodePackedSamples(options.dramaBox.samplesBase64) ?: EcbSampleIndex.EMPTY
            else -> EcbSampleIndex.EMPTY
        }

        val initialLength = options.dramaBox?.totalSize?.takeIf { it > 0L } ?: -1L
        val sessionId = randomHex(8)
        val session = StreamSession(
            id = sessionId,
            sourceUrl = sourceUrl,
            headers = options.headers.toMap(),
            mode = options.mode,
            propagateQuery = propagateQuery,
            hlsKeyBytes = hlsKeyBytes,
            fullSegment = options.fullSegment,
            ecbKeyBytes = ecbKeyBytes,
            ecbSamples = ecbSamples,
            moovStart = options.dramaBox?.moovStart,
            moovEnd = options.dramaBox?.moovEnd,
            initialContentLength = initialLength,
        )

        sessions[sessionId] = session
        pruneOldSessions()

        val entryName = when {
            options.mode == StreamMode.DRAMABOX -> "stream.mp4"
            options.mode == StreamMode.SHORTMAX || hlsKeyBytes != null || propagateQuery || urlHasExtension(sourceUrl, ".m3u8") -> "master.m3u8"
            urlHasExtension(sourceUrl, ".mp4") -> "stream.mp4"
            else -> {
                val ext = extractSafeExtension(sourceUrl)
                if (ext != null) "stream$ext" else "master.m3u8"
            }
        }

        return "http://127.0.0.1:$activePort/$token/$sessionId/$entryName"
    }

    fun clearSessions() {
        sessions.clear()
    }

    // MARK: - Socket Listener Lifecycle

    private fun ensureStarted(): Int {
        val existing = serverSocket
        if (existing != null && !existing.isClosed && port > 0) {
            return port
        }

        synchronized(serverLock) {
            val current = serverSocket
            if (current != null && !current.isClosed && port > 0) {
                return port
            }

            val socket = ServerSocket(0, 50, InetAddress.getByName("127.0.0.1"))
            serverSocket = socket
            port = socket.localPort

            val acceptThread = Thread({ acceptLoop(socket) }, "ReelfluxStreamAccept").apply {
                isDaemon = true
            }
            acceptThread.start()

            Log.d(TAG, "Local stream server started on 127.0.0.1:$port")
            return port
        }
    }

    private fun acceptLoop(socket: ServerSocket) {
        while (!socket.isClosed) {
            try {
                val client = socket.accept()
                executor.execute(ClientTask(client))
            } catch (e: IOException) {
                if (!socket.isClosed) {
                    Log.w(TAG, "Accept error: ${e.message}")
                }
            }
        }
    }

    // MARK: - HTTP Request Handling

    private fun handleClient(socket: Socket) {
        var writer: ResponseWriter? = null
        var isHead = false
        var requestParsed = false
        try {
            socket.soTimeout = SOCKET_TIMEOUT_MS
            socket.tcpNoDelay = true

            val input = BufferedInputStream(socket.getInputStream())
            val responseWriter = ResponseWriter(BufferedOutputStream(socket.getOutputStream()))
            writer = responseWriter

            val request = readHttpRequest(input) ?: return
            requestParsed = true

            if (request.method != "GET" && request.method != "HEAD") {
                sendSimpleResponse(responseWriter, 405, "Method Not Allowed", "Method Not Allowed")
                return
            }

            isHead = request.method == "HEAD"
            val qIdx = request.target.indexOf('?')
            val rawPath = if (qIdx >= 0) request.target.substring(0, qIdx) else request.target
            val rawQuery = if (qIdx >= 0) request.target.substring(qIdx + 1) else ""
            val queryParams = parseQueryParams(rawQuery)

            val segments = rawPath.trimStart('/').split('/')
            val pathToken = segments.getOrNull(0)
            val bearerHeader = request.headers["authorization"]
                ?.takeIf { it.startsWith("Bearer ", ignoreCase = true) }
                ?.substring(7)
                ?.trim()
            val providedToken = pathToken?.takeIf { isValidToken(it) }
                ?: queryParams["t"]?.takeIf { isValidToken(it) }
                ?: bearerHeader?.takeIf { isValidToken(it) }

            if (providedToken == null) {
                sendSimpleResponse(responseWriter, 403, "Forbidden", "Forbidden", isHead = isHead)
                return
            }

            val offset = if (pathToken != null && isValidToken(pathToken)) 1 else 0
            val sessionId = segments.getOrNull(offset)
            val action = segments.getOrNull(offset + 1) ?: ""

            val session = sessionId?.let { sessions[it] }
            if (session == null) {
                sendSimpleResponse(responseWriter, 404, "Not Found", "Session not found", isHead = isHead)
                return
            }

            if (action == "key") {
                val key = session.hlsKeyBytes
                if (key == null) {
                    sendSimpleResponse(responseWriter, 404, "Not Found", "Key not configured", isHead = isHead)
                    return
                }
                sendBytesResponse(
                    writer = responseWriter,
                    statusCode = 200,
                    statusText = "OK",
                    contentType = "application/octet-stream",
                    body = key,
                    extraHeaders = mapOf("Cache-Control" to "no-store"),
                    isHead = isHead,
                )
                return
            }

            val encodedUpstream = queryParams["u"]
            val upstreamUrl = if (encodedUpstream != null) {
                val decoded = decodeBase64Url(encodedUpstream)
                if (decoded == null || !isHttpUrl(decoded)) {
                    sendSimpleResponse(responseWriter, 400, "Bad Request", "Invalid upstream URL", isHead = isHead)
                    return
                }
                decoded
            } else {
                session.sourceUrl
            }

            val rangeHeader = request.headers["range"]
            val isExplicitPlaylist = action.endsWith(".m3u8", ignoreCase = true) ||
                queryParams["ext"].equals(".m3u8", ignoreCase = true)

            when {
                session.mode == StreamMode.DRAMABOX && (encodedUpstream == null || upstreamUrl == session.sourceUrl) -> {
                    handleDramaBoxMp4(session, upstreamUrl, rangeHeader, isHead, responseWriter)
                }
                isExplicitPlaylist || urlHasExtension(upstreamUrl, ".m3u8") -> {
                    handlePlaylistOrProxy(
                        session = session,
                        upstreamUrl = upstreamUrl,
                        rangeHeader = rangeHeader,
                        isHead = isHead,
                        expectPlaylist = true,
                        writer = responseWriter,
                    )
                }
                session.mode == StreamMode.SHORTMAX -> {
                    handleShortmaxSegment(session, upstreamUrl, rangeHeader, isHead, responseWriter)
                }
                else -> {
                    handlePlaylistOrProxy(
                        session = session,
                        upstreamUrl = upstreamUrl,
                        rangeHeader = rangeHeader,
                        isHead = isHead,
                        expectPlaylist = false,
                        writer = responseWriter,
                    )
                }
            }
        } catch (e: IOException) {
            val responseWriter = writer
            if (requestParsed && responseWriter != null && !responseWriter.headersSent) {
                Log.w(TAG, "Stream IO error before headers: ${e.message}")
                runCatching {
                    sendSimpleResponse(responseWriter, 502, "Bad Gateway", "Upstream error", isHead = isHead)
                }
            }
        } catch (e: Exception) {
            Log.e(TAG, "Stream handler error: ${e.message}", e)
            val responseWriter = writer
            if (requestParsed && responseWriter != null && !responseWriter.headersSent) {
                runCatching {
                    sendSimpleResponse(responseWriter, 502, "Bad Gateway", "Stream error", isHead = isHead)
                }
            }
        } finally {
            runCatching { socket.close() }
        }
    }

    // MARK: - Playlist & Plain Proxy (with ShortMax Auto-Detection)

    private fun handlePlaylistOrProxy(
        session: StreamSession,
        upstreamUrl: String,
        rangeHeader: String?,
        isHead: Boolean,
        expectPlaylist: Boolean,
        writer: ResponseWriter,
    ) {
        val upstreamRange = if (expectPlaylist) null else rangeHeader
        val result = openUpstream(
            url = upstreamUrl,
            headers = session.headers,
            rangeHeader = upstreamRange,
            method = if (isHead && !expectPlaylist) "HEAD" else "GET",
            disableCompression = true,
        )

        var refetchShortmax = false
        val conn = result.connection
        try {
            val status = conn.responseCode
            val contentType = conn.contentType ?: ""

            if (status !in 200..299) {
                val errBody = if (isHead) {
                    ByteArray(0)
                } else {
                    runCatching { conn.errorStream?.let { readUpTo(it, MAX_ERROR_BODY_BYTES).first } }.getOrNull()
                        ?: ByteArray(0)
                }
                sendBytesResponse(
                    writer = writer,
                    statusCode = status.coerceIn(400, 599),
                    statusText = httpStatusText(status),
                    contentType = contentType.ifBlank { "text/plain; charset=utf-8" },
                    body = errBody,
                    isHead = isHead,
                )
                return
            }

            val looksLikePlaylist = expectPlaylist ||
                contentType.contains("mpegurl", ignoreCase = true) ||
                urlHasExtension(result.finalUrl, ".m3u8")

            val fullFetch = upstreamRange == null || upstreamRange.equals("bytes=0-", ignoreCase = true)
            if (looksLikePlaylist && fullFetch) {
                val (rawBytes, exceeded) = conn.inputStream.use { readUpTo(it, MAX_PLAYLIST_BYTES) }
                if (exceeded) {
                    sendSimpleResponse(writer, 502, "Bad Gateway", "Playlist too large", isHead = isHead)
                    return
                }

                if (startsWithExtM3U(rawBytes)) {
                    val text = rawBytes.toString(Charsets.UTF_8)
                    val rewritten = rewritePlaylist(session, result.finalUrl, text)
                    val outBytes = rewritten.toByteArray(Charsets.UTF_8)
                    sendBytesResponse(
                        writer = writer,
                        statusCode = 200,
                        statusText = "OK",
                        contentType = "application/vnd.apple.mpegurl; charset=utf-8",
                        body = outBytes,
                        extraHeaders = mapOf("Cache-Control" to "no-store"),
                        isHead = isHead,
                    )
                    return
                }

                if (isShortmaxSegment(rawBytes)) {
                    val decrypted = decryptShortmaxSegment(
                        data = rawBytes,
                        full = isShortmaxFullSegment(session, upstreamUrl, result.finalUrl),
                    )
                    serveBufferedWithOptionalRange(writer, decrypted, "video/mp2t", rangeHeader, isHead)
                    return
                }

                val normalizedType = normalizeContentType(result.finalUrl, contentType, rawBytes)
                serveBufferedWithOptionalRange(writer, rawBytes, normalizedType, rangeHeader, isHead)
                return
            }

            if (isHead) {
                val normalizedType = normalizeContentType(result.finalUrl, contentType, ByteArray(0))
                val upstreamLen = conn.contentLengthLong
                val extra = LinkedHashMap<String, String>()
                conn.getHeaderField("Content-Range")?.let { extra["Content-Range"] = it }
                extra["Accept-Ranges"] = conn.getHeaderField("Accept-Ranges") ?: "bytes"
                writer.writeHeaders(
                    statusCode = status,
                    statusText = httpStatusText(status),
                    contentType = normalizedType,
                    contentLength = upstreamLen,
                    extraHeaders = extra,
                )
                writer.flush()
                return
            }

            // Peek up to 376 bytes to detect disguised playlists, ShortMax segments,
            // or MPEG-TS sync bytes before committing response headers.
            conn.inputStream.use { stream ->
                val initial = readExactUpTo(stream, PEEK_BYTES)

                if (upstreamRange == null && startsWithExtM3U(initial)) {
                    val (playlistBytes, exceeded) = readRemainder(initial, stream, MAX_PLAYLIST_BYTES)
                    if (exceeded) {
                        sendSimpleResponse(writer, 502, "Bad Gateway", "Playlist too large", isHead = false)
                        return
                    }
                    val rewritten = rewritePlaylist(session, result.finalUrl, playlistBytes.toString(Charsets.UTF_8))
                    sendBytesResponse(
                        writer = writer,
                        statusCode = 200,
                        statusText = "OK",
                        contentType = "application/vnd.apple.mpegurl; charset=utf-8",
                        body = rewritten.toByteArray(Charsets.UTF_8),
                        extraHeaders = mapOf("Cache-Control" to "no-store"),
                        isHead = false,
                    )
                    return
                }

                if (startsWithShortmaxMagic(initial)) {
                    val startsAtZero = status == 200 ||
                        (status == 206 && parseContentRange(conn.getHeaderField("Content-Range"))?.start == 0L)

                    if (upstreamRange == null && startsAtZero) {
                        val (fullBody, exceeded) = readRemainder(initial, stream, MAX_SHORTMAX_SEGMENT_BYTES)
                        if (exceeded) {
                            sendSimpleResponse(writer, 502, "Bad Gateway", "Segment too large", isHead = false)
                            return
                        }
                        if (isShortmaxSegment(fullBody)) {
                            val decrypted = decryptShortmaxSegment(
                                data = fullBody,
                                full = isShortmaxFullSegment(session, upstreamUrl, result.finalUrl),
                            )
                            serveBufferedWithOptionalRange(writer, decrypted, "video/mp2t", rangeHeader, isHead = false)
                            return
                        }
                        val normalizedType = normalizeContentType(result.finalUrl, contentType, fullBody)
                        serveBufferedWithOptionalRange(writer, fullBody, normalizedType, rangeHeader, isHead = false)
                        return
                    } else if (startsAtZero) {
                        // Partial upstream range began with ShortMax magic: re-fetch full segment outside try.
                        refetchShortmax = true
                        return@use
                    }
                }

                val normalizedType = normalizeContentType(result.finalUrl, contentType, initial)
                val upstreamLen = conn.contentLengthLong
                val extra = LinkedHashMap<String, String>()
                conn.getHeaderField("Content-Range")?.let { extra["Content-Range"] = it }
                extra["Accept-Ranges"] = conn.getHeaderField("Accept-Ranges") ?: "bytes"

                writer.writeHeaders(
                    statusCode = status,
                    statusText = httpStatusText(status),
                    contentType = normalizedType,
                    contentLength = upstreamLen,
                    extraHeaders = extra,
                )
                if (initial.isNotEmpty()) {
                    writer.write(initial)
                }
                copyStream(stream, writer)
                writer.flush()
            }
        } finally {
            conn.disconnect()
        }

        if (refetchShortmax) {
            handleShortmaxSegment(session, upstreamUrl, rangeHeader, isHead, writer)
        }
    }

    private fun rewritePlaylist(
        session: StreamSession,
        playlistUrl: String,
        content: String,
    ): String {
        val cleanContent = if (content.startsWith('\uFEFF')) content.substring(1) else content
        val playlistQuery = extractRawQuery(playlistUrl)
        val sourceQuery = extractRawQuery(session.sourceUrl)
        val shouldPropagateQuery = session.propagateQuery ||
            (playlistQuery?.contains("Key-Pair-Id", ignoreCase = true) == true) ||
            (sourceQuery?.contains("Key-Pair-Id", ignoreCase = true) == true)

        val lines = cleanContent.split("\n")
        val out = ArrayList<String>(lines.size)
        var expectingVariantPlaylist = false

        for (rawLine in lines) {
            val line = rawLine.trimEnd('\r')
            val trimmed = line.trim()

            if (trimmed.isEmpty()) {
                out.add(line)
                continue
            }

            if (trimmed.startsWith("#")) {
                if (trimmed.startsWith("#EXT-X-STREAM-INF")) {
                    expectingVariantPlaylist = true
                }
                out.add(
                    rewriteTagLine(
                        session = session,
                        line = trimmed,
                        playlistUrl = playlistUrl,
                        playlistQuery = playlistQuery,
                        sourceQuery = sourceQuery,
                        shouldPropagateQuery = shouldPropagateQuery,
                    ),
                )
                continue
            }

            val isPlaylist = expectingVariantPlaylist || urlHasExtension(trimmed, ".m3u8")
            expectingVariantPlaylist = false

            val resolved = resolveUrl(playlistUrl, trimmed)
            if (resolved == null || !isHttpUrl(resolved)) {
                out.add(trimmed)
                continue
            }

            val finalTarget = applyQueryPropagation(
                resolvedUrl = resolved,
                playlistUrl = playlistUrl,
                sourceUrl = session.sourceUrl,
                playlistQuery = playlistQuery,
                sourceQuery = sourceQuery,
                shouldPropagate = shouldPropagateQuery,
            )
            val targetIsPlaylist = isPlaylist || urlHasExtension(finalTarget, ".m3u8")
            out.add(buildProxyUrl(session, finalTarget, targetIsPlaylist, isSegmentLine = !targetIsPlaylist))
        }

        return out.joinToString("\n")
    }

    private fun rewriteTagLine(
        session: StreamSession,
        line: String,
        playlistUrl: String,
        playlistQuery: String?,
        sourceQuery: String?,
        shouldPropagateQuery: Boolean,
    ): String {
        val isPlaylistTag = PLAYLIST_URI_TAGS.any { line.startsWith(it) }
        val isFileTag = FILE_URI_TAGS.any { line.startsWith(it) }
        if (!isPlaylistTag && !isFileTag && !line.contains("URI=\"")) {
            return line
        }

        val isKeyTag = line.startsWith("#EXT-X-KEY:") || line.startsWith("#EXT-X-SESSION-KEY:")

        return URI_ATTR_REGEX.replace(line) { match ->
            val rawUri = match.groupValues[1]

            if (isKeyTag && rawUri.startsWith("local://", ignoreCase = true) && session.hlsKeyBytes != null) {
                val keyUrl = "http://127.0.0.1:$port/$token/${session.id}/key"
                return@replace """URI="$keyUrl""""
            }

            if (rawUri.startsWith("data:", ignoreCase = true) || rawUri.startsWith("skd://", ignoreCase = true)) {
                return@replace match.value
            }

            val resolved = resolveUrl(playlistUrl, rawUri)
            if (resolved == null || !isHttpUrl(resolved)) {
                return@replace match.value
            }

            val finalTarget = applyQueryPropagation(
                resolvedUrl = resolved,
                playlistUrl = playlistUrl,
                sourceUrl = session.sourceUrl,
                playlistQuery = playlistQuery,
                sourceQuery = sourceQuery,
                shouldPropagate = shouldPropagateQuery,
            )
            val proxied = buildProxyUrl(
                session = session,
                upstreamUrl = finalTarget,
                isPlaylist = isPlaylistTag || urlHasExtension(finalTarget, ".m3u8"),
                isSegmentLine = false,
            )
            """URI="$proxied""""
        }
    }

    private fun buildProxyUrl(
        session: StreamSession,
        upstreamUrl: String,
        isPlaylist: Boolean,
        isSegmentLine: Boolean,
    ): String {
        val encoded = Base64.encodeToString(
            upstreamUrl.toByteArray(Charsets.UTF_8),
            Base64.URL_SAFE or Base64.NO_WRAP or Base64.NO_PADDING,
        )
        return if (isPlaylist) {
            "http://127.0.0.1:$port/$token/${session.id}/p.m3u8?u=$encoded&ext=.m3u8"
        } else {
            val pathName = when {
                urlHasExtension(upstreamUrl, ".ts") || (isSegmentLine && session.mode == StreamMode.SHORTMAX) -> "seg.ts"
                urlHasExtension(upstreamUrl, ".m4s") -> "seg.m4s"
                urlHasExtension(upstreamUrl, ".mp4") -> "seg.mp4"
                else -> "file"
            }
            "http://127.0.0.1:$port/$token/${session.id}/$pathName?u=$encoded"
        }
    }

    // MARK: - ShortMax AES-128-CBC Segment Decryption

    private fun handleShortmaxSegment(
        session: StreamSession,
        upstreamUrl: String,
        rangeHeader: String?,
        isHead: Boolean,
        writer: ResponseWriter,
    ) {
        val result = openUpstream(
            url = upstreamUrl,
            headers = session.headers,
            rangeHeader = null,
            method = "GET",
            disableCompression = true,
        )

        val conn = result.connection
        val rawBytes: ByteArray
        val contentType: String
        val status: Int
        try {
            status = conn.responseCode
            contentType = conn.contentType ?: ""
            if (status !in 200..299) {
                val errBody = if (isHead) {
                    ByteArray(0)
                } else {
                    runCatching { conn.errorStream?.let { readUpTo(it, MAX_ERROR_BODY_BYTES).first } }.getOrNull()
                        ?: ByteArray(0)
                }
                sendBytesResponse(
                    writer = writer,
                    statusCode = status.coerceIn(400, 599),
                    statusText = httpStatusText(status),
                    contentType = contentType.ifBlank { "text/plain; charset=utf-8" },
                    body = errBody,
                    isHead = isHead,
                )
                return
            }
            val (body, exceeded) = conn.inputStream.use { readUpTo(it, MAX_SHORTMAX_SEGMENT_BYTES) }
            if (exceeded) {
                sendSimpleResponse(writer, 502, "Bad Gateway", "Segment too large", isHead = isHead)
                return
            }
            rawBytes = body
        } finally {
            conn.disconnect()
        }

        if (isShortmaxSegment(rawBytes)) {
            val decrypted = decryptShortmaxSegment(
                data = rawBytes,
                full = isShortmaxFullSegment(session, upstreamUrl, result.finalUrl),
            )
            serveBufferedWithOptionalRange(writer, decrypted, "video/mp2t", rangeHeader, isHead)
            return
        }

        if (startsWithExtM3U(rawBytes)) {
            val rewritten = rewritePlaylist(session, result.finalUrl, rawBytes.toString(Charsets.UTF_8))
            sendBytesResponse(
                writer = writer,
                statusCode = 200,
                statusText = "OK",
                contentType = "application/vnd.apple.mpegurl; charset=utf-8",
                body = rewritten.toByteArray(Charsets.UTF_8),
                extraHeaders = mapOf("Cache-Control" to "no-store"),
                isHead = isHead,
            )
            return
        }

        val mime = normalizeContentType(result.finalUrl, contentType, rawBytes)
        serveBufferedWithOptionalRange(writer, rawBytes, mime, rangeHeader, isHead)
    }

    private fun isShortmaxFullSegment(session: StreamSession, upstreamUrl: String, finalUrl: String): Boolean =
        session.fullSegment ||
            upstreamUrl.contains("hls-encrypted-full", ignoreCase = true) ||
            finalUrl.contains("hls-encrypted-full", ignoreCase = true) ||
            session.sourceUrl.contains("hls-encrypted-full", ignoreCase = true)

    internal fun startsWithShortmaxMagic(bytes: ByteArray): Boolean {
        if (bytes.size < SHORTMAX_MAGIC.size) return false
        for (i in SHORTMAX_MAGIC.indices) {
            if (bytes[i] != SHORTMAX_MAGIC[i]) return false
        }
        return true
    }

    internal fun isShortmaxSegment(bytes: ByteArray): Boolean =
        bytes.size > SHORTMAX_HEADER_BYTES && startsWithShortmaxMagic(bytes)

    internal fun decryptShortmaxSegment(data: ByteArray, full: Boolean): ByteArray {
        if (data.size <= SHORTMAX_HEADER_BYTES) {
            throw IOException("Truncated shortmax segment: size=${data.size}")
        }

        val keyOffset = String(data, 16, 4, Charsets.US_ASCII).trim().toIntOrNull()
            ?: throw IOException("Malformed shortmax keyOffset")

        if (keyOffset < 0 || keyOffset + 16 > SHORTMAX_HEADER_BYTES) {
            throw IOException("Invalid shortmax keyOffset: $keyOffset")
        }

        val keyBytes = data.copyOfRange(keyOffset, keyOffset + 16)
        val bodyLen = data.size - SHORTMAX_HEADER_BYTES
        val cipherLen = if (full) {
            bodyLen
        } else {
            val parsed = String(data, 20, 4, Charsets.US_ASCII).trim().toIntOrNull()
                ?: throw IOException("Malformed shortmax cipherLen")
            if (parsed <= 0) {
                return data.copyOfRange(SHORTMAX_HEADER_BYTES, data.size)
            }
            if (parsed > bodyLen) {
                val clamped = bodyLen and -16
                if (clamped <= 0) {
                    return data.copyOfRange(SHORTMAX_HEADER_BYTES, data.size)
                }
                clamped
            } else {
                parsed
            }
        }

        val cipher = Cipher.getInstance("AES/CBC/PKCS5Padding")
        cipher.init(Cipher.DECRYPT_MODE, SecretKeySpec(keyBytes, "AES"), IvParameterSpec(SHORTMAX_IV))
        val plain = cipher.doFinal(data, SHORTMAX_HEADER_BYTES, cipherLen)

        val end = SHORTMAX_HEADER_BYTES + cipherLen
        val remaining = data.size - end
        if (remaining == 0) {
            return plain
        }

        val out = ByteArray(plain.size + remaining)
        System.arraycopy(plain, 0, out, 0, plain.size)
        System.arraycopy(data, end, out, plain.size, remaining)
        return out
    }

    // MARK: - DramaBox AES-128-ECB MP4 Byte-Range Decryption

    private fun handleDramaBoxMp4(
        session: StreamSession,
        upstreamUrl: String,
        rangeHeader: String?,
        isHead: Boolean,
        writer: ResponseWriter,
    ) {
        val keyBytes = session.ecbKeyBytes
        if (keyBytes == null || keyBytes.size != 16) {
            sendSimpleResponse(writer, 500, "Internal Server Error", "Missing DramaBox AES-128 key", isHead = isHead)
            return
        }

        val samples = session.ecbSamples
        val totalLength = resolveEcbContentLength(session, upstreamUrl)
        if (totalLength <= 0L) {
            sendSimpleResponse(writer, 502, "Bad Gateway", "Unable to determine upstream MP4 length", isHead = isHead)
            return
        }

        val parsedRange = parseByteRange(rangeHeader, totalLength)
        if (rangeHeader != null && parsedRange == null) {
            writer.writeHeaders(
                statusCode = 416,
                statusText = "Range Not Satisfiable",
                contentType = "text/plain; charset=utf-8",
                contentLength = 0L,
                extraHeaders = mapOf(
                    "Content-Range" to "bytes */$totalLength",
                    "Accept-Ranges" to "bytes",
                ),
            )
            writer.flush()
            return
        }

        val reqStart = parsedRange?.first ?: 0L
        val reqEnd = parsedRange?.second ?: (totalLength - 1L)
        val responseLength = reqEnd - reqStart + 1L
        val isPartial = parsedRange != null

        val cipher = if (!isHead && !samples.isEmpty) {
            Cipher.getInstance("AES/ECB/NoPadding").apply {
                init(Cipher.DECRYPT_MODE, SecretKeySpec(keyBytes, "AES"))
            }
        } else {
            null
        }

        val extraHeaders = LinkedHashMap<String, String>()
        extraHeaders["Accept-Ranges"] = "bytes"
        if (isPartial) {
            extraHeaders["Content-Range"] = "bytes $reqStart-$reqEnd/$totalLength"
        }

        if (isHead) {
            writer.writeHeaders(
                statusCode = if (isPartial) 206 else 200,
                statusText = if (isPartial) "Partial Content" else "OK",
                contentType = "video/mp4",
                contentLength = responseLength,
                extraHeaders = extraHeaders,
            )
            writer.flush()
            return
        }

        var cursor = reqStart
        while (cursor <= reqEnd) {
            val chunkEnd = minOf(cursor + ECB_CHUNK_SIZE - 1L, reqEnd)
            val (alignedStart, alignedEnd) = samples.alignRange(cursor, chunkEnd)
            val clampedAlignedEnd = minOf(alignedEnd, totalLength - 1L)
            val expectedLen = (clampedAlignedEnd - alignedStart + 1L).toInt()

            val fetched = fetchUpstreamRange(session, upstreamUrl, alignedStart, clampedAlignedEnd, expectedLen)
            if (cipher != null) {
                decryptEcbBufferInPlace(cipher, samples, fetched, alignedStart)
            }

            if (!writer.headersSent) {
                writer.writeHeaders(
                    statusCode = if (isPartial) 206 else 200,
                    statusText = if (isPartial) "Partial Content" else "OK",
                    contentType = "video/mp4",
                    contentLength = responseLength,
                    extraHeaders = extraHeaders,
                )
            }

            val sliceStart = (cursor - alignedStart).toInt()
            val sliceLen = (chunkEnd - cursor + 1L).toInt()
            writer.write(fetched, sliceStart, sliceLen)
            writer.flush()

            cursor = chunkEnd + 1L
        }
    }

    private fun resolveEcbContentLength(session: StreamSession, upstreamUrl: String): Long {
        val cached = session.contentLength
        if (cached > 0L) return cached

        val probe = openUpstream(
            url = upstreamUrl,
            headers = session.headers,
            rangeHeader = "bytes=0-1",
            method = "GET",
            disableCompression = true,
        )
        val conn = probe.connection
        try {
            val status = conn.responseCode
            val totalFromRange = parseContentRange(conn.getHeaderField("Content-Range"))?.total
            val resolved = when {
                totalFromRange != null && totalFromRange > 0L -> totalFromRange
                status == 200 && conn.contentLengthLong > 0L -> conn.contentLengthLong
                else -> -1L
            }
            if (resolved > 0L) {
                session.contentLength = resolved
            }
            return resolved
        } finally {
            conn.disconnect()
        }
    }

    private fun fetchUpstreamRange(
        session: StreamSession,
        upstreamUrl: String,
        start: Long,
        endInclusive: Long,
        expectedLen: Int,
    ): ByteArray {
        val result = openUpstream(
            url = upstreamUrl,
            headers = session.headers,
            rangeHeader = "bytes=$start-$endInclusive",
            method = "GET",
            disableCompression = true,
        )
        val conn = result.connection
        try {
            val status = conn.responseCode
            val actualStart = when (status) {
                206 -> {
                    val cr = parseContentRange(conn.getHeaderField("Content-Range"))
                        ?: throw IOException("Upstream 206 missing valid Content-Range for range $start-$endInclusive")
                    cr.start
                }
                200 -> 0L
                else -> throw IOException("Unexpected upstream status $status for range $start-$endInclusive")
            }

            if (actualStart > start) {
                throw IOException("Upstream range start $actualStart exceeds aligned start $start")
            }

            conn.inputStream.use { stream ->
                var skipRemaining = start - actualStart
                val discard = if (skipRemaining > 0L) ByteArray(8192) else null
                while (skipRemaining > 0L) {
                    val toSkip = minOf(skipRemaining, discard!!.size.toLong()).toInt()
                    val n = stream.read(discard, 0, toSkip)
                    if (n < 0) {
                        throw IOException("Upstream EOF while skipping to aligned offset $start")
                    }
                    skipRemaining -= n.toLong()
                }

                val buf = ByteArray(expectedLen)
                var readTotal = 0
                while (readTotal < expectedLen) {
                    val n = stream.read(buf, readTotal, expectedLen - readTotal)
                    if (n < 0) break
                    readTotal += n
                }
                if (readTotal != expectedLen) {
                    throw IOException("Upstream returned $readTotal bytes, expected $expectedLen")
                }
                return buf
            }
        } finally {
            conn.disconnect()
        }
    }

    private fun decryptEcbBufferInPlace(
        cipher: Cipher,
        samples: EcbSampleIndex,
        buffer: ByteArray,
        bufferStartOffset: Long,
    ) {
        if (samples.isEmpty || buffer.isEmpty()) return
        val bufferEndOffset = bufferStartOffset + buffer.size.toLong()
        var idx = samples.regionAt(bufferStartOffset).coerceAtLeast(0)

        while (idx < samples.offsets.size) {
            val sampleStart = samples.offsets[idx]
            if (sampleStart >= bufferEndOffset) break

            val sampleEnd = sampleStart + samples.encLengths[idx]
            val from = maxOf(sampleStart, bufferStartOffset)
            val to = minOf(sampleEnd, bufferEndOffset)
            if (to > from) {
                if ((from - sampleStart) % 16L != 0L) {
                    throw IOException("Unaligned AES-128-ECB sample slice at offset $from")
                }
                val relOffset = (from - bufferStartOffset).toInt()
                val length = (to - from).toInt()
                val blockLength = length and -16
                if (blockLength > 0) {
                    val plain = cipher.doFinal(buffer, relOffset, blockLength)
                    System.arraycopy(plain, 0, buffer, relOffset, plain.size)
                }
            }
            idx++
        }
    }

    // MARK: - HTTP & Network Helpers

    private class UpstreamResult(
        val connection: HttpURLConnection,
        val finalUrl: String,
    )

    private fun openUpstream(
        url: String,
        headers: Map<String, String>,
        rangeHeader: String?,
        method: String,
        disableCompression: Boolean,
    ): UpstreamResult {
        var currentUrl = url
        var activeHeaders = headers
        for (hop in 0..MAX_REDIRECTS) {
            val parsedCurrentUrl = URL(currentUrl)
            val conn = (parsedCurrentUrl.openConnection() as HttpURLConnection).apply {
                instanceFollowRedirects = false
                requestMethod = method
                connectTimeout = CONNECT_TIMEOUT_MS
                readTimeout = READ_TIMEOUT_MS
                useCaches = false
                if (disableCompression) {
                    setRequestProperty("Accept-Encoding", "identity")
                }
                for ((k, v) in activeHeaders) {
                    if (k.equals("Host", ignoreCase = true) ||
                        k.equals("Connection", ignoreCase = true) ||
                        k.equals("Content-Length", ignoreCase = true)
                    ) {
                        continue
                    }
                    if (disableCompression && k.equals("Accept-Encoding", ignoreCase = true)) {
                        continue
                    }
                    setRequestProperty(k, v)
                }
                if (!rangeHeader.isNullOrBlank()) {
                    setRequestProperty("Range", rangeHeader)
                }
            }

            val code = try {
                conn.responseCode
            } catch (e: IOException) {
                conn.disconnect()
                throw e
            }
            if (code in 301..303 || code == 307 || code == 308) {
                val location = conn.getHeaderField("Location")
                conn.disconnect()
                if (location.isNullOrBlank() || hop == MAX_REDIRECTS) {
                    throw IOException("Redirect failed at $currentUrl (HTTP $code)")
                }
                val resolved = resolveUrl(currentUrl, location)
                    ?: throw IOException("Invalid redirect Location: $location")
                if (!isHttpUrl(resolved)) {
                    throw IOException("Refusing non-HTTP redirect: $resolved")
                }
                val nextUrl = URL(resolved)
                if (!nextUrl.host.equals(parsedCurrentUrl.host, ignoreCase = true)) {
                    activeHeaders = activeHeaders.filterKeys { k ->
                        !k.equals("Authorization", ignoreCase = true) &&
                            !k.equals("Cookie", ignoreCase = true) &&
                            !k.equals("Proxy-Authorization", ignoreCase = true)
                    }
                }
                currentUrl = resolved
                continue
            }

            return UpstreamResult(conn, currentUrl)
        }
        throw IOException("Too many redirects for $url")
    }

    private data class HttpRequest(
        val method: String,
        val target: String,
        val headers: Map<String, String>,
    )

    private fun readHttpRequest(input: InputStream): HttpRequest? {
        val headerBuf = ByteArrayOutputStream()
        var matched = 0
        while (headerBuf.size() < MAX_HEADER_BYTES) {
            val b = input.read()
            if (b == -1) return null
            headerBuf.write(b)
            matched = when {
                matched == 0 && b == '\r'.code -> 1
                matched == 1 && b == '\n'.code -> 2
                matched == 2 && b == '\r'.code -> 3
                matched == 3 && b == '\n'.code -> 4
                b == '\r'.code -> 1
                else -> 0
            }
            if (matched == 4) break
        }
        if (matched != 4) return null

        val raw = headerBuf.toString(Charsets.ISO_8859_1.name())
        val lines = raw.split("\r\n")
        if (lines.isEmpty()) return null

        val requestParts = lines[0].split(' ')
        if (requestParts.size < 2) return null

        val headers = HashMap<String, String>()
        for (i in 1 until lines.size) {
            val line = lines[i]
            if (line.isEmpty()) break
            val colon = line.indexOf(':')
            if (colon > 0) {
                val name = line.substring(0, colon).trim().lowercase(Locale.ROOT)
                val value = line.substring(colon + 1).trim()
                headers[name] = value
            }
        }

        return HttpRequest(
            method = requestParts[0].uppercase(Locale.ROOT),
            target = requestParts[1],
            headers = headers,
        )
    }

    private fun serveBufferedWithOptionalRange(
        writer: ResponseWriter,
        bytes: ByteArray,
        contentType: String,
        rangeHeader: String?,
        isHead: Boolean,
    ) {
        val total = bytes.size.toLong()
        if (rangeHeader != null && total > 0L) {
            val parsed = parseByteRange(rangeHeader, total)
            if (parsed == null) {
                writer.writeHeaders(
                    statusCode = 416,
                    statusText = "Range Not Satisfiable",
                    contentType = "text/plain; charset=utf-8",
                    contentLength = 0L,
                    extraHeaders = mapOf(
                        "Content-Range" to "bytes */$total",
                        "Accept-Ranges" to "bytes",
                    ),
                )
                writer.flush()
                return
            }
            val start = parsed.first.toInt()
            val end = parsed.second.toInt()
            val len = end - start + 1
            writer.writeHeaders(
                statusCode = 206,
                statusText = "Partial Content",
                contentType = contentType,
                contentLength = len.toLong(),
                extraHeaders = mapOf(
                    "Accept-Ranges" to "bytes",
                    "Content-Range" to "bytes $start-$end/$total",
                ),
            )
            if (!isHead) {
                writer.write(bytes, start, len)
            }
            writer.flush()
            return
        }

        sendBytesResponse(
            writer = writer,
            statusCode = 200,
            statusText = "OK",
            contentType = contentType,
            body = bytes,
            extraHeaders = mapOf("Accept-Ranges" to "bytes"),
            isHead = isHead,
        )
    }

    private fun sendSimpleResponse(
        writer: ResponseWriter,
        statusCode: Int,
        statusText: String,
        message: String,
        isHead: Boolean = false,
    ) {
        val body = message.toByteArray(Charsets.UTF_8)
        sendBytesResponse(writer, statusCode, statusText, "text/plain; charset=utf-8", body, isHead = isHead)
    }

    private fun sendBytesResponse(
        writer: ResponseWriter,
        statusCode: Int,
        statusText: String,
        contentType: String,
        body: ByteArray,
        extraHeaders: Map<String, String> = emptyMap(),
        isHead: Boolean = false,
    ) {
        writer.writeHeaders(
            statusCode = statusCode,
            statusText = statusText,
            contentType = contentType,
            contentLength = body.size.toLong(),
            extraHeaders = extraHeaders,
        )
        if (!isHead && body.isNotEmpty()) {
            writer.write(body)
        }
        writer.flush()
    }

    private fun copyStream(input: InputStream, writer: ResponseWriter) {
        val buffer = ByteArray(STREAM_BUFFER_SIZE)
        while (true) {
            val read = input.read(buffer)
            if (read == -1) break
            writer.write(buffer, 0, read)
        }
    }

    private fun readExactUpTo(input: InputStream, maxBytes: Int): ByteArray {
        val out = ByteArrayOutputStream(maxBytes)
        val buf = ByteArray(minOf(maxBytes, 4096))
        var total = 0
        while (total < maxBytes) {
            val n = input.read(buf, 0, minOf(buf.size, maxBytes - total))
            if (n < 0) break
            out.write(buf, 0, n)
            total += n
        }
        return out.toByteArray()
    }

    private fun readUpTo(input: InputStream, maxBytes: Int): Pair<ByteArray, Boolean> {
        val out = ByteArrayOutputStream()
        val buf = ByteArray(STREAM_BUFFER_SIZE)
        var total = 0
        while (true) {
            val n = input.read(buf)
            if (n < 0) break
            total += n
            if (total > maxBytes) {
                return out.toByteArray() to true
            }
            out.write(buf, 0, n)
        }
        return out.toByteArray() to false
    }

    private fun readRemainder(initial: ByteArray, input: InputStream, maxBytes: Int): Pair<ByteArray, Boolean> {
        val out = ByteArrayOutputStream(maxOf(initial.size, 8192))
        out.write(initial)
        var total = initial.size
        val buf = ByteArray(STREAM_BUFFER_SIZE)
        while (true) {
            val n = input.read(buf)
            if (n < 0) break
            total += n
            if (total > maxBytes) {
                return out.toByteArray() to true
            }
            out.write(buf, 0, n)
        }
        return out.toByteArray() to false
    }

    // MARK: - Parsing & Utility Helpers

    private data class ContentRange(
        val start: Long,
        val end: Long,
        val total: Long?,
    )

    private fun parseContentRange(header: String?): ContentRange? {
        if (header.isNullOrBlank()) return null
        val trimmed = header.trim()
        if (!trimmed.startsWith("bytes ", ignoreCase = true)) return null
        val rest = trimmed.substring(6).trim()
        val slash = rest.indexOf('/')
        if (slash < 0) return null
        val rangePart = rest.substring(0, slash).trim()
        val totalPart = rest.substring(slash + 1).trim()
        val dash = rangePart.indexOf('-')
        if (dash < 0) return null
        val start = rangePart.substring(0, dash).trim().toLongOrNull() ?: return null
        val end = rangePart.substring(dash + 1).trim().toLongOrNull() ?: return null
        val total = if (totalPart == "*") null else totalPart.toLongOrNull()
        return ContentRange(start = start, end = end, total = total)
    }

    private fun parseByteRange(header: String?, totalLength: Long): Pair<Long, Long>? {
        if (header.isNullOrBlank() || totalLength <= 0L) return null
        val trimmed = header.trim()
        if (!trimmed.startsWith("bytes=", ignoreCase = true)) return null
        val spec = trimmed.substring(6).substringBefore(',').trim()
        val dash = spec.indexOf('-')
        if (dash < 0) return null

        val startPart = spec.substring(0, dash).trim()
        val endPart = spec.substring(dash + 1).trim()

        return if (startPart.isEmpty()) {
            val suffix = endPart.toLongOrNull() ?: return null
            if (suffix <= 0L) return null
            val start = (totalLength - suffix).coerceAtLeast(0L)
            start to (totalLength - 1L)
        } else {
            val start = startPart.toLongOrNull() ?: return null
            if (start < 0L || start >= totalLength) return null
            val end = if (endPart.isEmpty()) {
                totalLength - 1L
            } else {
                val parsedEnd = endPart.toLongOrNull() ?: return null
                minOf(parsedEnd, totalLength - 1L)
            }
            if (end < start) return null
            start to end
        }
    }

    private fun startsWithExtM3U(bytes: ByteArray): Boolean {
        if (bytes.size < 7) return false
        val sampleLen = minOf(bytes.size, 32)
        val text = String(bytes, 0, sampleLen, Charsets.UTF_8)
        return text.trimStart('\uFEFF', ' ', '\t', '\r', '\n').startsWith("#EXTM3U")
    }

    private fun looksLikeMpegTS(bytes: ByteArray): Boolean {
        if (bytes.size < 188) return false
        if ((bytes[0].toInt() and 0xFF) != 0x47) return false
        if (bytes.size >= 376) {
            return (bytes[188].toInt() and 0xFF) == 0x47
        }
        return true
    }

    private fun normalizeContentType(url: String, upstreamContentType: String, sample: ByteArray): String {
        val clean = upstreamContentType.trim()
        val lower = clean.lowercase(Locale.ROOT)
        val isAlreadyMedia = lower.startsWith("video/") || lower.startsWith("audio/")
        if (!isAlreadyMedia) {
            if (urlHasExtension(url, ".ts") || looksLikeMpegTS(sample)) {
                return "video/mp2t"
            }
        }
        return clean.ifEmpty { "application/octet-stream" }
    }

    private fun decodeFixedKey(base64: String?): ByteArray? {
        if (base64.isNullOrBlank()) return null
        return runCatching {
            val decoded = Base64.decode(base64.trim(), Base64.DEFAULT)
            if (decoded.size == 16) decoded else null
        }.getOrNull()
    }

    private fun buildSampleIndex(samples: List<DramaBoxSample>): EcbSampleIndex {
        if (samples.isEmpty()) return EcbSampleIndex.EMPTY
        val rawOffsets = LongArray(samples.size)
        val rawEncLengths = LongArray(samples.size)
        var validCount = 0

        for (sample in samples) {
            if (!sample.encrypted || sample.offset < 0L || sample.size < 16L) continue
            val encLen = sample.size and -16L
            if (encLen < 16L || sample.offset > Long.MAX_VALUE - encLen) continue
            rawOffsets[validCount] = sample.offset
            rawEncLengths[validCount] = encLen
            validCount++
        }

        return normalizeSampleArrays(rawOffsets, rawEncLengths, validCount)
    }

    private fun decodePackedSamples(base64: String?): EcbSampleIndex? {
        if (base64.isNullOrBlank()) return null
        return runCatching {
            val raw = Base64.decode(base64.trim(), Base64.DEFAULT)
            val count = raw.size / 12
            if (count <= 0) return@runCatching EcbSampleIndex.EMPTY

            val buf = ByteBuffer.wrap(raw).order(ByteOrder.BIG_ENDIAN)
            val rawOffsets = LongArray(count)
            val rawEncLengths = LongArray(count)
            var validCount = 0

            for (i in 0 until count) {
                val offset = buf.long
                val size = buf.int.toLong() and 0xFFFFFFFFL
                val encLen = size and -16L
                if (offset >= 0L && encLen >= 16L && offset <= Long.MAX_VALUE - encLen) {
                    rawOffsets[validCount] = offset
                    rawEncLengths[validCount] = encLen
                    validCount++
                }
            }

            normalizeSampleArrays(rawOffsets, rawEncLengths, validCount)
        }.getOrNull()
    }

    private fun normalizeSampleArrays(
        rawOffsets: LongArray,
        rawEncLengths: LongArray,
        validCount: Int,
    ): EcbSampleIndex {
        if (validCount == 0) return EcbSampleIndex.EMPTY

        val order = Array(validCount) { it }
        order.sortWith(
            compareBy<Int> { rawOffsets[it] }.thenByDescending { rawEncLengths[it] },
        )

        val finalOffsets = LongArray(validCount)
        val finalEncLengths = LongArray(validCount)
        var finalCount = 0

        for (i in 0 until validCount) {
            val idx = order[i]
            val offset = rawOffsets[idx]
            val encLen = rawEncLengths[idx]
            val end = offset + encLen

            if (finalCount > 0) {
                val prevEnd = finalOffsets[finalCount - 1] + finalEncLengths[finalCount - 1]
                if (offset < prevEnd) {
                    if (end <= prevEnd) {
                        continue
                    }
                    val clampedStart = prevEnd
                    val clampedLen = (end - clampedStart) and -16L
                    if (clampedLen >= 16L) {
                        finalOffsets[finalCount] = clampedStart
                        finalEncLengths[finalCount] = clampedLen
                        finalCount++
                    }
                    continue
                }
            }

            finalOffsets[finalCount] = offset
            finalEncLengths[finalCount] = encLen
            finalCount++
        }

        if (finalCount == 0) return EcbSampleIndex.EMPTY

        return EcbSampleIndex(
            offsets = if (finalCount == validCount) finalOffsets else finalOffsets.copyOf(finalCount),
            encLengths = if (finalCount == validCount) finalEncLengths else finalEncLengths.copyOf(finalCount),
        )
    }

    private fun decodeBase64Url(value: String): String? {
        return runCatching {
            val bytes = Base64.decode(value, Base64.URL_SAFE or Base64.NO_WRAP or Base64.NO_PADDING)
            String(bytes, Charsets.UTF_8)
        }.getOrNull()
    }

    private fun parseQueryParams(rawQuery: String): Map<String, String> {
        if (rawQuery.isEmpty()) return emptyMap()
        val result = HashMap<String, String>()
        for (pair in rawQuery.split('&')) {
            if (pair.isEmpty()) continue
            val eq = pair.indexOf('=')
            val key = if (eq >= 0) pair.substring(0, eq) else pair
            val value = if (eq >= 0) pair.substring(eq + 1) else ""
            val decodedKey = runCatching { URLDecoder.decode(key, "UTF-8") }.getOrDefault(key)
            val decodedValue = runCatching { URLDecoder.decode(value, "UTF-8") }.getOrDefault(value)
            result[decodedKey] = decodedValue
        }
        return result
    }

    private fun resolveUrl(baseUrl: String, relativeOrAbsolute: String): String? {
        return runCatching {
            URI(baseUrl).resolve(relativeOrAbsolute).toString()
        }.getOrElse {
            runCatching { URL(URL(baseUrl), relativeOrAbsolute).toString() }.getOrNull()
        }
    }

    private fun extractRawQuery(url: String): String? {
        return runCatching { URI(url).rawQuery }.getOrElse {
            runCatching { URL(url).query }.getOrNull()
        }
    }

    private fun sameOrigin(urlA: String, urlB: String): Boolean {
        return runCatching {
            val a = URI(urlA)
            val b = URI(urlB)
            val schemeA = a.scheme?.lowercase(Locale.ROOT) ?: return false
            val schemeB = b.scheme?.lowercase(Locale.ROOT) ?: return false
            val hostA = a.host?.lowercase(Locale.ROOT) ?: return false
            val hostB = b.host?.lowercase(Locale.ROOT) ?: return false
            if (schemeA != schemeB || hostA != hostB) return false
            val portA = if (a.port > 0) a.port else if (schemeA == "https") 443 else 80
            val portB = if (b.port > 0) b.port else if (schemeB == "https") 443 else 80
            portA == portB
        }.getOrDefault(false)
    }

    private fun applyQueryPropagation(
        resolvedUrl: String,
        playlistUrl: String,
        sourceUrl: String,
        playlistQuery: String?,
        sourceQuery: String?,
        shouldPropagate: Boolean,
    ): String {
        if (!shouldPropagate) return resolvedUrl
        val hashIdx = resolvedUrl.indexOf('#')
        val withoutFragment = if (hashIdx >= 0) resolvedUrl.substring(0, hashIdx) else resolvedUrl
        if (withoutFragment.contains('?')) return resolvedUrl

        val queryToApply = when {
            !playlistQuery.isNullOrEmpty() && sameOrigin(resolvedUrl, playlistUrl) -> playlistQuery
            !sourceQuery.isNullOrEmpty() && sameOrigin(resolvedUrl, sourceUrl) -> sourceQuery
            else -> return resolvedUrl
        }

        val fragment = if (hashIdx >= 0) resolvedUrl.substring(hashIdx) else ""
        return "$withoutFragment?$queryToApply$fragment"
    }

    private fun urlHasExtension(url: String, ext: String): Boolean {
        val path = url.substringBefore('?').substringBefore('#')
        return path.endsWith(ext, ignoreCase = true)
    }

    private fun extractSafeExtension(url: String): String? {
        val path = url.substringBefore('?').substringBefore('#')
        val lastSlash = path.lastIndexOf('/')
        val segment = if (lastSlash >= 0) path.substring(lastSlash + 1) else path
        val dot = segment.lastIndexOf('.')
        if (dot <= 0 || dot == segment.length - 1) return null
        val ext = segment.substring(dot).lowercase(Locale.ROOT)
        return if (ext.length in 2..6 && ext.drop(1).all { it.isLetterOrDigit() }) ext else null
    }

    private fun isHttpUrl(url: String): Boolean =
        url.startsWith("http://", ignoreCase = true) || url.startsWith("https://", ignoreCase = true)

    private fun isValidToken(candidate: String): Boolean {
        val candidateBytes = candidate.toByteArray(Charsets.US_ASCII)
        return candidateBytes.size == tokenBytes.size && MessageDigest.isEqual(candidateBytes, tokenBytes)
    }

    private fun pruneOldSessions() {
        if (sessions.size <= MAX_SESSIONS) return
        val oldest = sessions.entries
            .sortedBy { it.value.createdAt }
            .take(sessions.size - MAX_SESSIONS)
        for (entry in oldest) {
            sessions.remove(entry.key)
        }
    }

    private fun randomHex(byteCount: Int): String {
        val bytes = ByteArray(byteCount)
        random.nextBytes(bytes)
        val sb = StringBuilder(byteCount * 2)
        for (b in bytes) {
            sb.append(String.format(Locale.US, "%02x", b.toInt() and 0xFF))
        }
        return sb.toString()
    }

    private fun httpStatusText(code: Int): String = when (code) {
        200 -> "OK"
        206 -> "Partial Content"
        400 -> "Bad Request"
        403 -> "Forbidden"
        404 -> "Not Found"
        405 -> "Method Not Allowed"
        416 -> "Range Not Satisfiable"
        500 -> "Internal Server Error"
        502 -> "Bad Gateway"
        503 -> "Service Unavailable"
        else -> "Error"
    }
}
