package moe.nanika.reelflux.streamserver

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
import java.security.MessageDigest
import java.security.SecureRandom
import java.util.Locale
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
 * In-process 127.0.0.1 HTTP/1.1 loopback server for Reelflux playback:
 * - Rewrites master/media HLS playlists so every variant, segment, init map, and key routes
 *   through an allowlisted per-session resource table.
 * - Serves the 16-byte AES-128 key for GoodShort `local://offline-key...` URIs.
 * - Decrypts ShortMax 1024-byte-header AES-128-CBC segments (partial and full) and streams
 *   non-ShortMax segments without unbounded buffering.
 * - Decrypts DramaBox `*.encrypt.mp4` files by byte range.
 */
internal object ReelfluxLocalStreamServer {

  enum class StreamMode {
    HLS,
    SHORTMAX,
    DRAMABOX,
    ;

    companion object {
      fun parse(raw: String): StreamMode? = when (raw.trim().lowercase(Locale.ROOT)) {
        "hls" -> HLS
        "shortmax" -> SHORTMAX
        "dramabox" -> DRAMABOX
        else -> null
      }
    }
  }

  class ServerException(message: String, cause: Throwable? = null) : RuntimeException(message, cause)

  private const val TAG = "ReelfluxStreamServer"
  private const val MAX_SESSIONS = 24
  private const val MAX_RESOURCES_PER_SESSION = 4096
  private const val MAX_HEADER_BYTES = 64 * 1024
  private const val MAX_PLAYLIST_BYTES = 8 * 1024 * 1024
  private const val MAX_SHORTMAX_SEGMENT_BYTES = 64 * 1024 * 1024
  private const val MAX_ERROR_BODY_BYTES = 64 * 1024

  // A small first piece starts playback fast; larger ones need fewer round trips.
  private const val DRAMABOX_FIRST_PIECE_BYTES = 512 * 1024L
  private const val DRAMABOX_PIECE_BYTES = 2 * 1024 * 1024L
  private const val MAX_DRAMABOX_FETCH_BYTES = 17 * 1024 * 1024
  private const val MAX_REDIRECTS = 10
  private const val SOCKET_TIMEOUT_MS = 30_000
  private const val CONNECT_TIMEOUT_MS = 15_000
  private const val READ_TIMEOUT_MS = 30_000
  private const val STREAM_BUFFER_SIZE = 32 * 1024
  private const val PEEK_BYTES = 376
  private const val SHORTMAX_HEADER_BYTES = 1024

  private val SHORTMAX_MAGIC = "shortmax".toByteArray(Charsets.US_ASCII)
  private val SHORTMAX_IV = "shortmax00000000".toByteArray(Charsets.US_ASCII)
  private val URI_ATTR_REGEX = Regex("""URI="([^"]+)"""")
  private val HEADER_NAME_REGEX = Regex("^[!#\$%&'*+\\-.^_`|~0-9A-Za-z]+\$")
  private val FORBIDDEN_HEADERS = setOf(
    "host",
    "connection",
    "content-length",
    "transfer-encoding",
    "range",
    "accept-encoding",
  )
  private val SENSITIVE_HEADERS = setOf(
    "authorization",
    "cookie",
    "proxy-authorization",
  )

  private val random = SecureRandom()
  private val serverLock = Any()
  private val sessionsLock = Any()

  @Volatile
  private var serverSocket: ServerSocket? = null

  @Volatile
  private var port: Int = 0

  private val sessions = LinkedHashMap<String, StreamSession>()

  private data class RegisteredResource(
    val url: String,
    val isPlaylist: Boolean,
  )

  private class StreamSession(
    val token: String,
    val tokenBytes: ByteArray,
    val upstreamUrl: String,
    val upstreamHost: String,
    val headers: Map<String, String>,
    val mode: StreamMode,
    val hlsKeyBytes: ByteArray?,
    val fullSegment: Boolean,
    val dramaboxMasterKey: ByteArray?,
  ) {
    private val dramaboxLock = Any()
    private var dramabox: DramaBoxMp4? = null

    /** Loads once per session. The lock makes parallel requests of the player wait for one load. */
    fun dramaboxFile(load: () -> DramaBoxMp4): DramaBoxMp4 = synchronized(dramaboxLock) {
      dramabox ?: load().also { dramabox = it }
    }

    private val resourceLock = Any()
    private var nextResourceId = 1L
    private val resourcesById = HashMap<String, RegisteredResource>()
    private val idByKey = HashMap<String, String>()
    private val keyById = HashMap<String, String>()
    private val resourceOrder = ArrayDeque<String>()

    fun registerResource(url: String, isPlaylist: Boolean): String {
      val dedupeKey = "${if (isPlaylist) "p" else "f"}:$url"
      synchronized(resourceLock) {
        idByKey[dedupeKey]?.let { return it }
        val id = nextResourceId.toString()
        nextResourceId++
        resourcesById[id] = RegisteredResource(url = url, isPlaylist = isPlaylist)
        idByKey[dedupeKey] = id
        keyById[id] = dedupeKey
        resourceOrder.addLast(id)

        while (resourceOrder.size > MAX_RESOURCES_PER_SESSION) {
          val evicted = resourceOrder.removeFirst()
          resourcesById.remove(evicted)
          keyById.remove(evicted)?.let { idByKey.remove(it) }
        }
        return id
      }
    }

    fun resourceForId(id: String): RegisteredResource? = synchronized(resourceLock) {
      resourcesById[id]
    }

    fun headersForTarget(targetUrl: String): Map<String, String> {
      if (headers.isEmpty()) return emptyMap()
      val targetHost = runCatching { URL(targetUrl).host.lowercase(Locale.ROOT) }.getOrDefault("")
      if (targetHost == upstreamHost) {
        return headers
      }
      return headers.filterKeys { it.lowercase(Locale.ROOT) !in SENSITIVE_HEADERS }
    }
  }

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

  // The core size is also the maximum: a pool adds threads above its core size only when the queue is
  // full, so a few streams that wait for the player would block all other requests.
  private val executor: ExecutorService = ThreadPoolExecutor(
    24,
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

  // MARK: - Public API

  fun register(
    urlString: String,
    modeString: String,
    headers: Map<String, String>?,
    hlsKeyBase64: String?,
    fullSegment: Boolean = false,
    dramaboxMasterKey: String? = null,
  ): String {
    val trimmedUrl = urlString.trim()
    val parsedUrl = runCatching { URL(trimmedUrl) }.getOrNull()
    val scheme = parsedUrl?.protocol?.lowercase(Locale.ROOT)
    val host = parsedUrl?.host?.lowercase(Locale.ROOT)
    if (trimmedUrl.isEmpty() || (scheme != "http" && scheme != "https") || host.isNullOrEmpty()) {
      throw ServerException("Invalid stream URL: expected an http or https URL with a host")
    }

    val mode = StreamMode.parse(modeString)
      ?: throw ServerException("Invalid stream mode '$modeString': expected 'hls', 'shortmax' or 'dramabox'")
    val masterKeyBytes = dramaboxMasterKey?.toByteArray(Charsets.UTF_8)
    if (mode == StreamMode.DRAMABOX && masterKeyBytes?.size != 16) {
      throw ServerException("Invalid dramaboxMasterKey: expected 16 characters")
    }

    val sanitizedHeaders = sanitizeHeaders(headers)
    val hlsKeyBytes = decodeOptionalKey(hlsKeyBase64)

    val activePort = try {
      ensureStarted()
    } catch (e: IOException) {
      throw ServerException("Failed to start local stream server on 127.0.0.1: ${e.message}", e)
    }

    val sessionToken = randomHex(16)
    val session = StreamSession(
      token = sessionToken,
      tokenBytes = sessionToken.toByteArray(Charsets.US_ASCII),
      upstreamUrl = trimmedUrl,
      upstreamHost = host,
      headers = sanitizedHeaders,
      mode = mode,
      hlsKeyBytes = hlsKeyBytes,
      fullSegment = fullSegment,
      dramaboxMasterKey = masterKeyBytes,
    )

    synchronized(sessionsLock) {
      sessions[sessionToken] = session
      while (sessions.size > MAX_SESSIONS) {
        val oldestKey = sessions.keys.firstOrNull() ?: break
        sessions.remove(oldestKey)
      }
    }

    val endpoint = if (mode == StreamMode.DRAMABOX) "video.mp4" else "stream.m3u8"
    return "http://127.0.0.1:$activePort/$sessionToken/$endpoint"
  }

  fun clearSessions() {
    synchronized(sessionsLock) {
      sessions.clear()
    }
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

      val socket = ServerSocket(0, 64, InetAddress.getByName("127.0.0.1"))
      serverSocket = socket
      port = socket.localPort

      val acceptThread = Thread({ acceptLoop(socket) }, "ReelfluxStreamAccept").apply {
        isDaemon = true
      }
      acceptThread.start()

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

  // MARK: - HTTP Request Routing

  private fun lookupSession(candidateToken: String): StreamSession? {
    val candidateBytes = candidateToken.toByteArray(Charsets.US_ASCII)
    synchronized(sessionsLock) {
      var matched: StreamSession? = null
      for (session in sessions.values) {
        if (candidateBytes.size == session.tokenBytes.size &&
          MessageDigest.isEqual(candidateBytes, session.tokenBytes)
        ) {
          matched = session
        }
      }
      return matched
    }
  }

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
      val rawPath = request.target.substringBefore('?')
      val parts = rawPath.split('/').filter { it.isNotEmpty() }
      if (parts.size < 2) {
        sendSimpleResponse(responseWriter, 403, "Forbidden", "Forbidden", isHead = isHead)
        return
      }

      val session = lookupSession(parts[0])
      if (session == null) {
        sendSimpleResponse(responseWriter, 403, "Forbidden", "Forbidden", isHead = isHead)
        return
      }

      val endpoint = parts[1]
      if (endpoint == "key" && parts.size == 2) {
        val key = session.hlsKeyBytes
        if (key == null || key.size != 16) {
          sendSimpleResponse(responseWriter, 404, "Not Found", "Not Found", isHead = isHead)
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

      val rangeHeader = request.headers["range"]
      if (session.mode == StreamMode.DRAMABOX) {
        if (endpoint == "video.mp4" && parts.size == 2) {
          handleDramabox(session, rangeHeader, isHead, responseWriter)
        } else {
          sendSimpleResponse(responseWriter, 404, "Not Found", "Not Found", isHead = isHead)
        }
        return
      }

      if (endpoint == "stream.m3u8" && parts.size == 2) {
        handleProxyTarget(
          session = session,
          upstreamUrl = session.upstreamUrl,
          explicitPlaylist = true,
          rangeHeader = rangeHeader,
          isHead = isHead,
          writer = responseWriter,
        )
        return
      }

      if (endpoint == "r" && parts.size == 3) {
        val resourceId = parts[2].substringBefore('.')
        val resource = session.resourceForId(resourceId)
        if (resource == null) {
          sendSimpleResponse(responseWriter, 404, "Not Found", "Not Found", isHead = isHead)
          return
        }
        handleProxyTarget(
          session = session,
          upstreamUrl = resource.url,
          explicitPlaylist = resource.isPlaylist,
          rangeHeader = rangeHeader,
          isHead = isHead,
          writer = responseWriter,
        )
        return
      }

      sendSimpleResponse(responseWriter, 404, "Not Found", "Not Found", isHead = isHead)
    } catch (e: IOException) {
      val responseWriter = writer
      if (requestParsed && responseWriter != null && !responseWriter.headersSent) {
        Log.w(TAG, "Stream IO error before headers: ${e.message}")
        runCatching {
          sendSimpleResponse(responseWriter, 502, "Bad Gateway", "Bad Gateway", isHead = isHead)
        }
      }
    } catch (e: Exception) {
      Log.e(TAG, "Stream handler error: ${e.message}", e)
      val responseWriter = writer
      if (requestParsed && responseWriter != null && !responseWriter.headersSent) {
        runCatching {
          sendSimpleResponse(responseWriter, 502, "Bad Gateway", "Bad Gateway", isHead = isHead)
        }
      }
    } finally {
      runCatching { socket.close() }
    }
  }

  // MARK: - DramaBox MP4

  private class UpstreamFailure(val status: Int) : IOException("Upstream answered $status")

  private fun handleDramabox(
    session: StreamSession,
    rangeHeader: String?,
    isHead: Boolean,
    writer: ResponseWriter,
  ) {
    try {
      val file = session.dramaboxFile {
        DramaBoxMp4.load(session.dramaboxMasterKey ?: ByteArray(0)) { start, end ->
          fetchRange(session, start, end)
        }
      }
      serveDramabox(session, file, rangeHeader, isHead, writer)
    } catch (e: UpstreamFailure) {
      if (writer.headersSent) throw e
      sendSimpleResponse(writer, e.status, httpStatusText(e.status), "Upstream error", isHead = isHead)
    }
  }

  private fun serveDramabox(
    session: StreamSession,
    file: DramaBoxMp4,
    rangeHeader: String?,
    isHead: Boolean,
    writer: ResponseWriter,
  ) {
    val isRange = !rangeHeader.isNullOrBlank()
    val range = if (isRange) parseByteRange(rangeHeader, file.size) else 0L to file.size - 1
    if (range == null) {
      writer.writeHeaders(
        statusCode = 416,
        statusText = "Range Not Satisfiable",
        contentType = "text/plain; charset=utf-8",
        contentLength = 0L,
        extraHeaders = mapOf("Content-Range" to "bytes */${file.size}", "Accept-Ranges" to "bytes"),
      )
      writer.flush()
      return
    }
    val (start, end) = range

    val sendHeaders = {
      val extra = linkedMapOf("Accept-Ranges" to "bytes")
      if (isRange) extra["Content-Range"] = "bytes $start-$end/${file.size}"
      writer.writeHeaders(
        statusCode = if (isRange) 206 else 200,
        statusText = if (isRange) "Partial Content" else "OK",
        contentType = "video/mp4",
        contentLength = end - start + 1,
        extraHeaders = extra,
      )
    }
    if (isHead) {
      sendHeaders()
      writer.flush()
      return
    }

    var cursor = start
    while (cursor <= end) {
      val span = if (cursor == start) DRAMABOX_FIRST_PIECE_BYTES else DRAMABOX_PIECE_BYTES
      val pieceEnd = minOf(end, cursor + span - 1)
      val aligned = file.align(cursor, pieceEnd)
      val piece = fetchRange(session, aligned.first, minOf(aligned.last, file.size - 1)).data
      file.decrypt(piece, aligned.first)
      if (!writer.headersSent) sendHeaders()
      writer.write(piece, (cursor - aligned.first).toInt(), (pieceEnd - cursor + 1).toInt())
      writer.flush()
      cursor = pieceEnd + 1
    }
  }

  /** Reads exactly `start..end` (or up to the end of the file) of the session's upstream file. */
  private fun fetchRange(session: StreamSession, start: Long, end: Long): DramaBoxMp4.Part {
    val conn = openUpstream(
      url = session.upstreamUrl,
      headers = session.headersForTarget(session.upstreamUrl),
      rangeHeader = "bytes=$start-$end",
      method = "GET",
      disableCompression = true,
    ).connection
    var complete = false
    try {
      val status = conn.responseCode
      if (status != 206) throw UpstreamFailure(if (status in 400..599) status else 502)
      val range = parseContentRange(conn.getHeaderField("Content-Range"))
      val total = range?.total
      if (range == null || total == null || range.start != start) throw UpstreamFailure(502)
      val (data, exceeded) = conn.inputStream.use { readUpTo(it, MAX_DRAMABOX_FETCH_BYTES) }
      if (exceeded || data.size.toLong() != minOf(end, total - 1) - start + 1) throw UpstreamFailure(502)
      complete = true
      return DramaBoxMp4.Part(data, total)
    } finally {
      // A connection that was read to its end stays open, so the next piece can use it again.
      if (!complete) conn.disconnect()
    }
  }

  // MARK: - Upstream Fetching, Playlist Rewriting & Streaming

  private fun handleProxyTarget(
    session: StreamSession,
    upstreamUrl: String,
    explicitPlaylist: Boolean,
    rangeHeader: String?,
    isHead: Boolean,
    writer: ResponseWriter,
  ) {
    val urlLooksLikePlaylist = explicitPlaylist || urlHasExtension(upstreamUrl, ".m3u8")
    val mayNeedFullSegment = session.mode == StreamMode.SHORTMAX && !urlLooksLikePlaylist
    val upstreamRange = if (urlLooksLikePlaylist || mayNeedFullSegment) null else rangeHeader
    val upstreamMethod = if (isHead && !urlLooksLikePlaylist && !mayNeedFullSegment) "HEAD" else "GET"

    val result = openUpstream(
      url = upstreamUrl,
      headers = session.headersForTarget(upstreamUrl),
      rangeHeader = upstreamRange,
      method = upstreamMethod,
      disableCompression = !urlLooksLikePlaylist,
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
          runCatching { conn.errorStream?.use { readUpTo(it, MAX_ERROR_BODY_BYTES).first } }.getOrNull()
            ?: ByteArray(0)
        }
        val extra = LinkedHashMap<String, String>()
        conn.getHeaderField("Content-Range")?.let { extra["Content-Range"] = it }
        val responseStatus = if (status in 100..599) status else 502
        sendBytesResponse(
          writer = writer,
          statusCode = responseStatus,
          statusText = httpStatusText(responseStatus),
          contentType = contentType.ifBlank { "text/plain; charset=utf-8" },
          body = errBody,
          extraHeaders = extra,
          isHead = isHead,
        )
        return
      }

      val looksLikePlaylist = urlLooksLikePlaylist ||
        contentType.contains("mpegurl", ignoreCase = true) ||
        urlHasExtension(result.finalUrl, ".m3u8")

      if (looksLikePlaylist && upstreamRange == null) {
        val (rawBytes, exceeded) = conn.inputStream.use { readUpTo(it, MAX_PLAYLIST_BYTES) }
        if (exceeded) {
          sendSimpleResponse(writer, 502, "Bad Gateway", "Playlist too large", isHead = isHead)
          return
        }
        if (isHlsPlaylist(result.finalUrl, contentType, rawBytes)) {
          serveRewrittenPlaylist(writer, session, result.finalUrl, rawBytes, isHead)
          return
        }
        if (isShortmaxSegment(rawBytes)) {
          serveDecryptedShortmax(writer, session, rawBytes, upstreamUrl, result.finalUrl, rangeHeader, isHead)
          return
        }
        val normalizedType = normalizeContentType(result.finalUrl, contentType, rawBytes)
        serveBufferedWithOptionalRange(writer, rawBytes, normalizedType, rangeHeader, isHead)
        return
      }

      val contentEncoding = conn.contentEncoding?.trim()?.lowercase(Locale.ROOT) ?: ""
      val isIdentityEncoding = contentEncoding.isEmpty() || contentEncoding == "identity"

      if (isHead && upstreamMethod == "HEAD") {
        val normalizedType = normalizeContentType(result.finalUrl, contentType, ByteArray(0))
        val upstreamLen = if (isIdentityEncoding) conn.contentLengthLong else -1L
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

      conn.inputStream.use { stream ->
        val initial = readExactUpTo(stream, PEEK_BYTES)

        if (upstreamRange == null && startsWithExtM3U(initial)) {
          val (playlistBytes, exceeded) = readRemainder(initial, stream, MAX_PLAYLIST_BYTES)
          if (exceeded) {
            sendSimpleResponse(writer, 502, "Bad Gateway", "Playlist too large", isHead = isHead)
            return
          }
          serveRewrittenPlaylist(writer, session, result.finalUrl, playlistBytes, isHead)
          return
        }

        if (startsWithShortmaxMagic(initial)) {
          val startsAtZero = status == 200 ||
            (status == 206 && parseContentRange(conn.getHeaderField("Content-Range"))?.start == 0L)

          if (upstreamRange == null && startsAtZero) {
            val (fullBody, exceeded) = readRemainder(initial, stream, MAX_SHORTMAX_SEGMENT_BYTES)
            if (exceeded) {
              sendSimpleResponse(writer, 502, "Bad Gateway", "Segment too large", isHead = isHead)
              return
            }
            if (isShortmaxSegment(fullBody)) {
              serveDecryptedShortmax(writer, session, fullBody, upstreamUrl, result.finalUrl, rangeHeader, isHead)
              return
            }
            val normalizedType = normalizeContentType(result.finalUrl, contentType, fullBody)
            serveBufferedWithOptionalRange(writer, fullBody, normalizedType, rangeHeader, isHead)
            return
          } else if (startsAtZero) {
            refetchShortmax = true
            return@use
          }
        }

        if (upstreamRange == null && (rangeHeader != null || isHead)) {
          val (fullBody, exceeded) = readRemainder(initial, stream, MAX_SHORTMAX_SEGMENT_BYTES)
          if (exceeded) {
            sendSimpleResponse(writer, 502, "Bad Gateway", "Segment too large", isHead = isHead)
            return
          }
          val normalizedType = normalizeContentType(result.finalUrl, contentType, fullBody)
          serveBufferedWithOptionalRange(writer, fullBody, normalizedType, rangeHeader, isHead)
          return
        }

        val normalizedType = normalizeContentType(result.finalUrl, contentType, initial)
        val upstreamLen = if (isIdentityEncoding) conn.contentLengthLong else -1L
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
      fetchAndServeShortmaxSegment(session, upstreamUrl, rangeHeader, isHead, writer)
    }
  }

  private fun fetchAndServeShortmaxSegment(
    session: StreamSession,
    upstreamUrl: String,
    rangeHeader: String?,
    isHead: Boolean,
    writer: ResponseWriter,
  ) {
    val result = openUpstream(
      url = upstreamUrl,
      headers = session.headersForTarget(upstreamUrl),
      rangeHeader = null,
      method = "GET",
      disableCompression = true,
    )
    val conn = result.connection
    val rawBytes: ByteArray
    val contentType: String
    try {
      val status = conn.responseCode
      contentType = conn.contentType ?: ""
      if (status !in 200..299) {
        val errBody = if (isHead) {
          ByteArray(0)
        } else {
          runCatching { conn.errorStream?.use { readUpTo(it, MAX_ERROR_BODY_BYTES).first } }.getOrNull()
            ?: ByteArray(0)
        }
        val extra = LinkedHashMap<String, String>()
        conn.getHeaderField("Content-Range")?.let { extra["Content-Range"] = it }
        val responseStatus = if (status in 100..599) status else 502
        sendBytesResponse(
          writer = writer,
          statusCode = responseStatus,
          statusText = httpStatusText(responseStatus),
          contentType = contentType.ifBlank { "text/plain; charset=utf-8" },
          body = errBody,
          extraHeaders = extra,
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
      serveDecryptedShortmax(writer, session, rawBytes, upstreamUrl, result.finalUrl, rangeHeader, isHead)
    } else {
      val mime = normalizeContentType(result.finalUrl, contentType, rawBytes)
      serveBufferedWithOptionalRange(writer, rawBytes, mime, rangeHeader, isHead)
    }
  }

  private fun serveRewrittenPlaylist(
    writer: ResponseWriter,
    session: StreamSession,
    baseUrl: String,
    rawBytes: ByteArray,
    isHead: Boolean,
  ) {
    val rewritten = rewritePlaylist(session, baseUrl, rawBytes.toString(Charsets.UTF_8))
    sendBytesResponse(
      writer = writer,
      statusCode = 200,
      statusText = "OK",
      contentType = "application/vnd.apple.mpegurl",
      body = rewritten.toByteArray(Charsets.UTF_8),
      extraHeaders = mapOf("Cache-Control" to "no-store"),
      isHead = isHead,
    )
  }

  private fun serveDecryptedShortmax(
    writer: ResponseWriter,
    session: StreamSession,
    rawBytes: ByteArray,
    upstreamUrl: String,
    finalUrl: String,
    rangeHeader: String?,
    isHead: Boolean,
  ) {
    val forceFull = session.fullSegment ||
      upstreamUrl.contains("hls-encrypted-full", ignoreCase = true) ||
      finalUrl.contains("hls-encrypted-full", ignoreCase = true) ||
      session.upstreamUrl.contains("hls-encrypted-full", ignoreCase = true)

    val decrypted = decryptShortmaxSegment(rawBytes, forceFull)
    if (decrypted == null) {
      sendSimpleResponse(writer, 502, "Bad Gateway", "Bad Gateway", isHead = isHead)
      return
    }
    serveBufferedWithOptionalRange(writer, decrypted, "video/mp2t", rangeHeader, isHead)
  }

  // MARK: - Playlist Rewriting

  private fun isHlsPlaylist(url: String, contentType: String, data: ByteArray): Boolean {
    if (contentType.contains("mpegurl", ignoreCase = true)) return true
    if (startsWithExtM3U(data)) return true
    if (urlHasExtension(url, ".m3u8") && data.isEmpty()) return true
    return false
  }

  private fun rewritePlaylist(session: StreamSession, playlistUrl: String, content: String): String {
    val clean = if (content.startsWith('\uFEFF')) content.substring(1) else content
    val lines = clean.split("\n")
    val out = ArrayList<String>(lines.size)
    var expectingVariantPlaylist = false

    for (rawLine in lines) {
      val trimmed = rawLine.trimEnd('\r').trim()
      if (trimmed.isEmpty()) {
        out.add("")
        continue
      }

      if (trimmed.startsWith("#")) {
        if (trimmed.startsWith("#EXT-X-STREAM-INF")) {
          expectingVariantPlaylist = true
        }
        if (trimmed.contains("URI=\"")) {
          val isKeyTag = trimmed.startsWith("#EXT-X-KEY:") || trimmed.startsWith("#EXT-X-SESSION-KEY:")
          val isPlaylistTag = trimmed.startsWith("#EXT-X-MEDIA:") ||
            trimmed.startsWith("#EXT-X-I-FRAME-STREAM-INF:") ||
            trimmed.startsWith("#EXT-X-RENDITION-REPORT:")
          out.add(rewriteTagLine(session, trimmed, playlistUrl, isKeyTag, isPlaylistTag))
        } else {
          out.add(trimmed)
        }
        continue
      }

      val isPlaylist = expectingVariantPlaylist || urlHasExtension(trimmed, ".m3u8")
      expectingVariantPlaylist = false
      val rewritten = rewriteResourceUri(session, trimmed, playlistUrl, isPlaylist, isSegmentLine = !isPlaylist)
      out.add(rewritten ?: trimmed)
    }

    return out.joinToString("\n") + "\n"
  }

  private fun rewriteTagLine(
    session: StreamSession,
    line: String,
    playlistUrl: String,
    isKeyTag: Boolean,
    forcePlaylist: Boolean,
  ): String {
    return URI_ATTR_REGEX.replace(line) { match ->
      val rawUri = match.groupValues[1]
      if (isKeyTag && rawUri.startsWith("local://offline-key", ignoreCase = true) && session.hlsKeyBytes != null) {
        return@replace """URI="http://127.0.0.1:$port/${session.token}/key""""
      }
      if (rawUri.startsWith("data:", ignoreCase = true) || rawUri.startsWith("skd://", ignoreCase = true)) {
        return@replace match.value
      }
      val isPlaylist = forcePlaylist || urlHasExtension(rawUri, ".m3u8")
      val rewritten = rewriteResourceUri(session, rawUri, playlistUrl, isPlaylist, isSegmentLine = false)
        ?: return@replace match.value
      """URI="$rewritten""""
    }
  }

  private fun rewriteResourceUri(
    session: StreamSession,
    rawUri: String,
    baseUrl: String,
    isPlaylist: Boolean,
    isSegmentLine: Boolean,
  ): String? {
    val resolved = resolveUrl(baseUrl, rawUri)?.let { inheritSignedQuery(it, baseUrl) } ?: return null
    val parsed = runCatching { URL(resolved) }.getOrNull() ?: return null
    val scheme = parsed.protocol.lowercase(Locale.ROOT)
    if ((scheme != "http" && scheme != "https") || parsed.host.isNullOrEmpty()) {
      return null
    }

    val targetIsPlaylist = isPlaylist || urlHasExtension(resolved, ".m3u8")
    val resourceId = session.registerResource(resolved, targetIsPlaylist)
    val suffix = when {
      targetIsPlaylist -> ".m3u8"
      else -> {
        val ext = extractSafeExtension(resolved)
        when {
          ext != null -> ext
          isSegmentLine && session.mode == StreamMode.SHORTMAX -> ".ts"
          else -> ""
        }
      }
    }
    return "http://127.0.0.1:$port/${session.token}/r/$resourceId$suffix"
  }

  /** Vigloo signs only the master playlist; its relative links need the same CloudFront query. */
  private fun inheritSignedQuery(child: String, parent: String): String {
    val childUrl = runCatching { URL(child) }.getOrNull() ?: return child
    val parentUrl = runCatching { URL(parent) }.getOrNull() ?: return child
    val signed = parentUrl.query ?: return child
    if (!childUrl.query.isNullOrEmpty() || signed.split('&').none { it.startsWith("Key-Pair-Id=") }) return child
    val sameOrigin = childUrl.protocol == parentUrl.protocol &&
      childUrl.host.equals(parentUrl.host, ignoreCase = true) &&
      childUrl.port == parentUrl.port
    return if (sameOrigin) "${child.substringBefore('#').substringBefore('?')}?$signed" else child
  }

  // MARK: - ShortMax AES-128-CBC Decryption

  private fun startsWithShortmaxMagic(bytes: ByteArray): Boolean {
    if (bytes.size < SHORTMAX_MAGIC.size) return false
    for (i in SHORTMAX_MAGIC.indices) {
      if (bytes[i] != SHORTMAX_MAGIC[i]) return false
    }
    return true
  }

  private fun isShortmaxSegment(bytes: ByteArray): Boolean =
    bytes.size > SHORTMAX_HEADER_BYTES && startsWithShortmaxMagic(bytes)

  internal fun decryptShortmaxSegment(data: ByteArray, forceFull: Boolean): ByteArray? {
    if (data.size <= SHORTMAX_HEADER_BYTES) return null

    val keyOffset = String(data, 16, 4, Charsets.US_ASCII).trim().toIntOrNull() ?: return null
    if (keyOffset < 0 || keyOffset + 16 > SHORTMAX_HEADER_BYTES) return null

    val keyBytes = data.copyOfRange(keyOffset, keyOffset + 16)
    val bodyLen = data.size - SHORTMAX_HEADER_BYTES

    if (forceFull) {
      return aes128CbcDecryptPkcs7(data, SHORTMAX_HEADER_BYTES, bodyLen, keyBytes)
    }

    // The 1 KB header has no explicit partial-vs-full flag. Try partial using bytes 20..24
    // when valid; fall back to full decryption if partial fails or looks unaligned vs MPEG-TS.
    val cipherLen = String(data, 20, 4, Charsets.US_ASCII).trim().toIntOrNull()
    if (cipherLen != null && cipherLen > 0 && cipherLen <= bodyLen && cipherLen % 16 == 0) {
      val plainHead = aes128CbcDecryptPkcs7(data, SHORTMAX_HEADER_BYTES, cipherLen, keyBytes)
      if (plainHead != null) {
        if (cipherLen == bodyLen) {
          return plainHead
        }
        val tailStart = SHORTMAX_HEADER_BYTES + cipherLen
        val tailLen = data.size - tailStart
        val partialOut = ByteArray(plainHead.size + tailLen)
        System.arraycopy(plainHead, 0, partialOut, 0, plainHead.size)
        System.arraycopy(data, tailStart, partialOut, plainHead.size, tailLen)

        if (bodyLen % 16 != 0 || hasMpegTsTailSync(partialOut, plainHead.size)) {
          return partialOut
        }

        val fullOut = aes128CbcDecryptPkcs7(data, SHORTMAX_HEADER_BYTES, bodyLen, keyBytes)
        if (fullOut != null && mpegTsSyncScore(fullOut) > mpegTsSyncScore(partialOut)) {
          return fullOut
        }
        return partialOut
      }
    }

    return aes128CbcDecryptPkcs7(data, SHORTMAX_HEADER_BYTES, bodyLen, keyBytes)
  }

  private fun hasMpegTsTailSync(data: ByteArray, afterOffset: Int): Boolean {
    val firstTailPacket = ((afterOffset + 187) / 188) * 188
    if (firstTailPacket >= data.size) return false
    if ((data[firstTailPacket].toInt() and 0xFF) != 0x47) return false
    if (firstTailPacket + 188 < data.size) {
      return (data[firstTailPacket + 188].toInt() and 0xFF) == 0x47
    }
    return true
  }

  private fun mpegTsSyncScore(data: ByteArray): Int {
    val packetCount = data.size / 188
    if (packetCount <= 0) return 0
    var score = 0
    val headChecks = minOf(packetCount, 4)
    for (i in 0 until headChecks) {
      if ((data[i * 188].toInt() and 0xFF) == 0x47) score++
    }
    if (packetCount > 4) {
      val tailStart = maxOf(4, packetCount - 4)
      for (i in tailStart until packetCount) {
        if ((data[i * 188].toInt() and 0xFF) == 0x47) score++
      }
    }
    return score
  }

  private fun aes128CbcDecryptPkcs7(
    source: ByteArray,
    offset: Int,
    length: Int,
    keyBytes: ByteArray,
  ): ByteArray? {
    if (length <= 0 || length % 16 != 0 || keyBytes.size != 16) return null
    return runCatching {
      val cipher = Cipher.getInstance("AES/CBC/PKCS5Padding")
      cipher.init(Cipher.DECRYPT_MODE, SecretKeySpec(keyBytes, "AES"), IvParameterSpec(SHORTMAX_IV))
      cipher.doFinal(source, offset, length)
    }.getOrNull()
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
    val originalHost = runCatching { URL(url).host.lowercase(Locale.ROOT) }.getOrDefault("")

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
          val lower = k.lowercase(Locale.ROOT)
          if (lower in FORBIDDEN_HEADERS) continue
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
        val nextUrl = runCatching { URL(resolved) }.getOrNull()
          ?: throw IOException("Invalid redirect URL: $resolved")
        val nextScheme = nextUrl.protocol.lowercase(Locale.ROOT)
        if ((nextScheme != "http" && nextScheme != "https") || nextUrl.host.isNullOrEmpty()) {
          throw IOException("Refusing non-HTTP redirect: $resolved")
        }
        if (!nextUrl.host.equals(originalHost, ignoreCase = true)) {
          activeHeaders = activeHeaders.filterKeys { it.lowercase(Locale.ROOT) !in SENSITIVE_HEADERS }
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
    if (!rangeHeader.isNullOrBlank() && total > 0L) {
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

  // MARK: - Validation & Utility Helpers

  private fun decodeOptionalKey(raw: String?): ByteArray? {
    if (raw == null) return null
    val trimmed = raw.trim()
    if (trimmed.isEmpty()) return null
    val decoded = runCatching { Base64.decode(trimmed, Base64.DEFAULT) }.getOrNull()
    if (decoded == null || decoded.size != 16) {
      throw ServerException("Invalid hlsKeyBase64: expected a base64-encoded 16-byte AES-128 key")
    }
    return decoded
  }

  private fun sanitizeHeaders(raw: Map<String, String>?): Map<String, String> {
    if (raw.isNullOrEmpty()) return emptyMap()
    val out = LinkedHashMap<String, String>()
    for ((rawKey, rawValue) in raw) {
      val name = rawKey.trim { it == ' ' || it == '\t' }
      if (name.isEmpty() || !HEADER_NAME_REGEX.matches(name)) {
        throw ServerException("Invalid HTTP header name '$rawKey'")
      }
      if (name.lowercase(Locale.ROOT) in FORBIDDEN_HEADERS) {
        continue
      }
      val value = rawValue.trim { it == ' ' || it == '\t' }
      for (ch in value) {
        val code = ch.code
        if (code == 0x09) continue
        if (code < 0x20 || code >= 0x7F) {
          throw ServerException("Invalid HTTP header value for '$name'")
        }
      }
      val existing = out.keys.firstOrNull { it.equals(name, ignoreCase = true) }
      if (existing != null && existing != name) {
        out.remove(existing)
      }
      out[name] = value
    }
    return out
  }

  private data class ContentRange(val start: Long, val end: Long, val total: Long?)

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
    if (!isAlreadyMedia && (urlHasExtension(url, ".ts") || looksLikeMpegTS(sample))) {
      return "video/mp2t"
    }
    return clean.ifEmpty { "application/octet-stream" }
  }

  private fun resolveUrl(baseUrl: String, relativeOrAbsolute: String): String? {
    return runCatching {
      URI(baseUrl).resolve(relativeOrAbsolute).toString()
    }.getOrElse {
      runCatching { URL(URL(baseUrl), relativeOrAbsolute).toString() }.getOrNull()
    }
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
