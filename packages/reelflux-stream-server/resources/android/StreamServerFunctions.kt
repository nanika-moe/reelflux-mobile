package com.reelflux.plugins.stream_server

import androidx.fragment.app.FragmentActivity
import com.nativephp.mobile.bridge.BridgeError
import com.nativephp.mobile.bridge.BridgeFunction
import org.json.JSONArray
import org.json.JSONObject
import java.util.Locale

/**
 * Bridge functions for the ReelFlux on-device `127.0.0.1` loopback stream server.
 * Namespace: "ReelfluxStreamServer.*"
 */
object StreamServerFunctions {

    private val HEADER_NAME_REGEX = Regex("^[!#\$%&'*+\\-.^_`|~0-9A-Za-z]+\$")

    private val FORBIDDEN_HEADERS = setOf(
        "host",
        "connection",
        "content-length",
        "transfer-encoding",
        "range",
        "accept-encoding",
    )

    /**
     * Register a stream session on the local `127.0.0.1` loopback server.
     * Parameters:
     *   - url: string - Upstream http(s) stream URL
     *   - mode: (optional) string - "hls" | "shortmax" | "dramabox"
     *   - headers: (optional) map<string, string> | JSONObject | JSON string
     *   - dramaBox: (optional) map | JSONObject | JSON string - DramaBox MP4 decryption metadata
     * Returns:
     *   - url: string - Playable local loopback URL
     *   - success: boolean
     */
    class PrepareStream(
        @Suppress("unused")
        private val activity: FragmentActivity,
    ) : BridgeFunction {
        override fun execute(parameters: Map<String, Any>): Map<String, Any> {
            val rawUrl = (parameters["url"] as? String)?.trim()
            if (rawUrl.isNullOrEmpty() ||
                (!rawUrl.startsWith("http://", ignoreCase = true) && !rawUrl.startsWith("https://", ignoreCase = true))
            ) {
                throw BridgeError.InvalidParameters("A valid http or https url is required")
            }

            val headers = parseHeaders(parameters["headers"])
            val dramaBox = parseDramaBox(parameters)

            val explicitMode = ReelfluxLocalStreamServer.StreamMode.parse(parameters["mode"] as? String)
            val resolvedMode = when {
                explicitMode != null -> explicitMode
                dramaBox?.keyBase64 != null -> ReelfluxLocalStreamServer.StreamMode.DRAMABOX
                else -> ReelfluxLocalStreamServer.StreamMode.HLS
            }

            val propagateQuery = parseBool(
                parameters["propagateQuery"] ?: parameters["propagate_query"],
                default = false,
            )
            val fullSegment = parseBool(
                parameters["fullSegment"] ?: parameters["full_segment"],
                default = false,
            )
            val hlsKeyBase64 = stringParam(
                parameters["hlsKeyBase64"] ?: parameters["hls_key_base64"],
            )

            val options = ReelfluxLocalStreamServer.RegistrationOptions(
                mode = resolvedMode,
                headers = headers,
                propagateQuery = propagateQuery,
                hlsKeyBase64 = hlsKeyBase64,
                fullSegment = fullSegment,
                dramaBox = dramaBox,
            )

            val localUrl = try {
                ReelfluxLocalStreamServer.register(rawUrl, options)
            } catch (e: Exception) {
                throw BridgeError.ExecutionFailed("Failed to start local stream loopback server: ${e.message}")
            }

            return mapOf(
                "url" to localUrl,
                "success" to true,
            )
        }
    }

    /**
     * Evict all registered sessions from the local `127.0.0.1` loopback server.
     * Returns:
     *   - success: boolean
     */
    class ClearStreams(
        @Suppress("unused")
        private val activity: FragmentActivity,
    ) : BridgeFunction {
        override fun execute(parameters: Map<String, Any>): Map<String, Any> {
            ReelfluxLocalStreamServer.clearSessions()
            return mapOf("success" to true)
        }
    }

    // MARK: - Parameter Parsing Helpers

    internal fun parseHeaders(raw: Any?): Map<String, String> {
        if (raw == null || raw === JSONObject.NULL) return emptyMap()

        return when (raw) {
            is String -> {
                if (raw.isBlank()) return emptyMap()
                runCatching { jsonObjectToHeaders(JSONObject(raw)) }.getOrDefault(emptyMap())
            }
            is JSONObject -> jsonObjectToHeaders(raw)
            is Map<*, *> -> {
                val out = LinkedHashMap<String, String>()
                for ((k, v) in raw) {
                    putValidatedHeader(out, k?.toString(), v)
                }
                out
            }
            else -> emptyMap()
        }
    }

    internal fun parseDramaBox(parameters: Map<String, Any>): ReelfluxLocalStreamServer.DramaBoxConfig? {
        val rawMeta = parameters["dramaBox"] ?: parameters["dramabox"] ?: parameters["drama_box"]
        val map = parseObjectMap(rawMeta)

        val totalSize = longParam(
            map?.get("totalSize") ?: map?.get("total_size")
                ?: parameters["totalSize"] ?: parameters["total_size"],
        )
        val moovStart = longParam(
            map?.get("moovStart") ?: map?.get("moov_start")
                ?: parameters["moovStart"] ?: parameters["moov_start"],
        )
        val moovEnd = longParam(
            map?.get("moovEnd") ?: map?.get("moov_end")
                ?: parameters["moovEnd"] ?: parameters["moov_end"],
        )
        val keyBase64 = stringParam(
            map?.get("keyBase64") ?: map?.get("key_base64")
                ?: parameters["keyBase64"] ?: parameters["key_base64"],
        )
        val samplesBase64 = stringParam(
            map?.get("samplesBase64") ?: map?.get("samples_base64")
                ?: parameters["samplesBase64"] ?: parameters["samples_base64"],
        )

        val rawSamples = map?.get("samples") ?: parameters["samples"]
        val samples = parseDramaBoxSamples(rawSamples)

        if (map == null && keyBase64 == null && samplesBase64 == null && samples.isEmpty()) {
            return null
        }

        return ReelfluxLocalStreamServer.DramaBoxConfig(
            totalSize = totalSize,
            moovStart = moovStart,
            moovEnd = moovEnd,
            keyBase64 = keyBase64,
            samples = samples,
            samplesBase64 = samplesBase64,
        )
    }

    private fun parseDramaBoxSamples(raw: Any?): List<ReelfluxLocalStreamServer.DramaBoxSample> {
        if (raw == null || raw === JSONObject.NULL) return emptyList()

        return when (raw) {
            is JSONArray -> {
                val out = ArrayList<ReelfluxLocalStreamServer.DramaBoxSample>(raw.length())
                for (i in 0 until raw.length()) {
                    val entry = raw.opt(i)
                    parseSampleEntry(entry)?.let { out.add(it) }
                }
                out
            }
            is List<*> -> {
                val out = ArrayList<ReelfluxLocalStreamServer.DramaBoxSample>(raw.size)
                for (entry in raw) {
                    parseSampleEntry(entry)?.let { out.add(it) }
                }
                out
            }
            is String -> {
                if (raw.isBlank()) return emptyList()
                runCatching { parseDramaBoxSamples(JSONArray(raw)) }.getOrDefault(emptyList())
            }
            else -> emptyList()
        }
    }

    private fun parseSampleEntry(raw: Any?): ReelfluxLocalStreamServer.DramaBoxSample? {
        val entry = parseObjectMap(raw) ?: return null
        val offset = longParam(entry["offset"]) ?: return null
        val size = longParam(entry["size"]) ?: return null
        if (offset < 0L || size < 0L) return null
        val encrypted = parseBool(entry["encrypted"], default = true)
        return ReelfluxLocalStreamServer.DramaBoxSample(
            offset = offset,
            size = size,
            encrypted = encrypted,
        )
    }

    private fun parseObjectMap(raw: Any?): Map<String, Any?>? {
        if (raw == null || raw === JSONObject.NULL) return null
        return when (raw) {
            is JSONObject -> {
                val out = HashMap<String, Any?>()
                val keys = raw.keys()
                while (keys.hasNext()) {
                    val key = keys.next()
                    val value = raw.opt(key)
                    out[key] = if (value === JSONObject.NULL) null else value
                }
                out
            }
            is Map<*, *> -> {
                val out = HashMap<String, Any?>()
                for ((k, v) in raw) {
                    val key = k?.toString() ?: continue
                    out[key] = if (v === JSONObject.NULL) null else v
                }
                out
            }
            is String -> {
                if (raw.isBlank()) return null
                runCatching { parseObjectMap(JSONObject(raw)) }.getOrNull()
            }
            else -> null
        }
    }

    private fun stringParam(raw: Any?): String? {
        if (raw == null || raw === JSONObject.NULL) return null
        val str = raw as? String ?: return null
        val trimmed = str.trim()
        return trimmed.ifEmpty { null }
    }

    private fun longParam(raw: Any?): Long? {
        if (raw == null || raw === JSONObject.NULL) return null
        return when (raw) {
            is Long -> raw
            is Int -> raw.toLong()
            is Number -> raw.toLong()
            is String -> raw.trim().toLongOrNull()
            else -> null
        }
    }

    internal fun parseBool(raw: Any?, default: Boolean = false): Boolean {
        if (raw == null || raw === JSONObject.NULL) return default
        return when (raw) {
            is Boolean -> raw
            is Number -> raw.toInt() != 0
            is String -> when (raw.trim().lowercase(Locale.ROOT)) {
                "true", "1" -> true
                "false", "0" -> false
                else -> default
            }
            else -> default
        }
    }

    private fun jsonObjectToHeaders(obj: JSONObject): Map<String, String> {
        val out = LinkedHashMap<String, String>()
        val keys = obj.keys()
        while (keys.hasNext()) {
            val rawKey = keys.next()
            putValidatedHeader(out, rawKey, obj.opt(rawKey))
        }
        return out
    }

    private fun putValidatedHeader(
        out: LinkedHashMap<String, String>,
        rawKey: String?,
        rawValue: Any?,
    ) {
        if (rawKey == null || rawValue == null || rawValue === JSONObject.NULL) return
        if (rawValue is JSONObject || rawValue is JSONArray || rawValue is Map<*, *> || rawValue is Iterable<*>) {
            return
        }
        val key = rawKey.trim { it == ' ' || it == '\t' }
        if (!isValidHeaderName(key)) return
        val value = sanitizeHeaderValue(rawValue.toString()) ?: return
        replaceCaseInsensitive(out, key, value)
    }

    private fun replaceCaseInsensitive(
        out: LinkedHashMap<String, String>,
        key: String,
        value: String,
    ) {
        val existingKey = out.keys.firstOrNull { it.equals(key, ignoreCase = true) }
        if (existingKey != null && existingKey != key) {
            out.remove(existingKey)
        }
        out[key] = value
    }

    private fun isValidHeaderName(name: String): Boolean {
        if (name.isEmpty()) return false
        if (!HEADER_NAME_REGEX.matches(name)) return false
        return name.lowercase(Locale.ROOT) !in FORBIDDEN_HEADERS
    }

    private fun sanitizeHeaderValue(raw: String): String? {
        val trimmed = raw.trim { it == ' ' || it == '\t' }
        for (ch in trimmed) {
            val code = ch.code
            if (code == 0x09) continue
            if (code < 0x20 || code >= 0x7F) return null
        }
        return trimmed
    }
}
