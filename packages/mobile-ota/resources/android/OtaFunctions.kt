package com.nativephp.plugins.mobile_ota

import android.app.AlertDialog
import android.content.Context
import android.content.Intent
import android.os.Handler
import android.os.Looper
import android.util.Base64
import android.util.Log
import androidx.fragment.app.FragmentActivity
import com.nativephp.mobile.bridge.BridgeFunction
import com.nativephp.mobile.utils.NativeActionCoordinator
import com.nativephp.mobile.utils.NativeLog
import org.json.JSONArray
import org.json.JSONObject
import java.io.BufferedInputStream
import java.io.File
import java.io.FileInputStream
import java.io.FileOutputStream
import java.net.HttpURLConnection
import java.net.SocketTimeoutException
import java.net.URL
import java.nio.file.Files
import java.nio.file.StandardCopyOption
import java.security.KeyFactory
import java.security.MessageDigest
import java.security.Signature
import java.security.spec.X509EncodedKeySpec
import java.time.Instant
import java.time.OffsetDateTime
import java.util.Locale
import java.util.UUID
import java.util.concurrent.Executors
import java.util.concurrent.TimeUnit
import java.util.concurrent.atomic.AtomicBoolean
import java.util.concurrent.locks.ReentrantLock
import kotlin.concurrent.withLock

/**
 * Plugin init entrypoint (`android.init_function`), run during MainActivity creation
 * before LaravelEnvironment extracts `pending.zip`.
 */
fun initializeOta(context: Context) {
    OtaFunctions.initialize(context)
}

/**
 * Self-hosted S3/R2 signed over-the-air (OTA) update bridge functions.
 * Namespace: "Ota.*"
 */
object OtaFunctions {

    // BEGIN_TRUSTED_OTA_KEYS
    internal val TRUSTED_KEYS: Map<String, String> = mapOf(
        "reelflux-1" to "MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAE7jIergPoYTakyOfHRn5mzFadqlE7O/XrznDVhOWraU/Z/X6n6HJm5D3aVCkQc6P3T2QRkZMqpzgF8ftqRCRPlQ==",
    )
    // END_TRUSTED_OTA_KEYS

    // BEGIN_COMPILED_SHELL_IDENTITY
    private const val COMPILED_SHELL_FINGERPRINT = ""
    private const val COMPILED_SHELL_BUILT_AT = ""
    // END_COMPILED_SHELL_IDENTITY

    private const val TAG = "OtaFunctions"
    private const val MANIFEST_SCHEMA = "nativephp-s3-ota-v1"
    private const val SIGNATURE_DOMAIN = "nativephp-ota-release-v2"
    private const val CHECK_TIMEOUT_MS = 15_000
    private const val DOWNLOAD_CONNECT_TIMEOUT_MS = 15_000
    private const val DOWNLOAD_READ_TIMEOUT_MS = 30_000
    private const val DOWNLOAD_WALL_CLOCK_TIMEOUT_MS = 180_000L
    private const val MAX_REDIRECTS = 5
    private const val RESTART_DELAY_MS = 250L
    private const val MAX_FAILED_BOOTS = 3
    private const val MAX_BLOCKED_RELEASES = 100

    /** Never equals a bundle id, so LaravelEnvironment extracts the bundled shell again on the next start. */
    private const val ROLLBACK_VERSION = "ROLLBACK"

    private const val PREFS_NAME = "nativephp_ota"
    private const val KEY_BOOT_RELEASE_UUID = "ota_boot_release_uuid"
    private const val KEY_FAILED_BOOT_COUNT = "ota_failed_boot_count"
    private const val KEY_BLOCKED_RELEASES = "ota_blocked_releases"

    private const val EVENT_UPDATE_AVAILABLE = "Nativephp\\MobileOta\\Events\\UpdateAvailable"
    private const val EVENT_UPDATE_DOWNLOADED = "Nativephp\\MobileOta\\Events\\UpdateDownloaded"
    private const val EVENT_UPDATE_APPLIED = "Nativephp\\MobileOta\\Events\\UpdateApplied"
    private const val EVENT_UPDATE_FAILED = "Nativephp\\MobileOta\\Events\\UpdateFailed"
    private const val EVENT_ROLLED_BACK = "Nativephp\\MobileOta\\Events\\RolledBack"
    private const val EVENT_PROMPT_ANSWERED = "Nativephp\\MobileOta\\Events\\UpdatePromptAnswered"

    private val workerExecutor = Executors.newSingleThreadExecutor { runnable ->
        Thread(runnable, "nativephp-mobile-ota").apply { isDaemon = true }
    }

    private val mainHandler = Handler(Looper.getMainLooper())

    /** Serializes downloads with each other. Held for a whole transfer, so a rollback must never take it. */
    private val downloadLock = ReentrantLock()

    /** Guards the rollback state below, the promotion of a verified download, and the rollback file changes. */
    private val stateLock = ReentrantLock()

    @Volatile
    private var rollbackGeneration = 0

    @Volatile
    private var rollbackRestartPending = false

    private val launchHandled = AtomicBoolean(false)
    private val initializedThisProcess = AtomicBoolean(false)

    private sealed class MonotonicityResult {
        data class Valid(val publishedAt: Instant) : MonotonicityResult()
        data object InvalidPublishedAt : MonotonicityResult()
        data object InvalidShellBuiltAt : MonotonicityResult()
        data object OlderThanShell : MonotonicityResult()
        data object InvalidInstalledTimestamp : MonotonicityResult()
        data object OlderThanInstalled : MonotonicityResult()
        data object OlderThanPending : MonotonicityResult()
    }

    private class RollbackCancellationException : Exception()

    private data class FileDigestResult(val size: Long, val sha256: String)

    // MARK: - Pre-Boot Initialization (init_function)

    fun initialize(context: Context) {
        if (!initializedThisProcess.compareAndSet(false, true)) {
            return
        }

        val appContext = context.applicationContext
        val updatesDir = updatesDir(appContext)
        cleanupTempFiles(updatesDir)

        val pendingZip = File(updatesDir, "pending.zip")
        val pendingJson = File(updatesDir, "pending.json")
        var validPendingReleaseUuid = ""

        if (pendingZip.exists()) {
            val verifiedUuid = verifyPendingArchiveBeforeBoot(appContext, updatesDir)
            if (verifiedUuid != null) {
                validPendingReleaseUuid = verifiedUuid
            } else {
                Log.w(TAG, "OTA pre-boot check evicted invalid or stale pending.zip")
                pendingZip.delete()
                pendingJson.delete()
            }
        } else if (pendingJson.exists()) {
            pendingJson.delete()
        }

        if (isDebugBundle(appContext) || isShellBundleUpgradePending(appContext)) {
            resetBootHealthTracking(appContext)
            return
        }

        val candidateUuid = validPendingReleaseUuid.ifEmpty { currentActiveReleaseUuid(appContext) }
        if (candidateUuid.isEmpty()) {
            return
        }

        val prefs = otaPrefs(appContext)
        val previousUuid = prefs.getString(KEY_BOOT_RELEASE_UUID, "") ?: ""
        val previousCount = prefs.getInt(KEY_FAILED_BOOT_COUNT, 0)
        val newCount = if (previousUuid == candidateUuid) previousCount + 1 else 1

        if (newCount > MAX_FAILED_BOOTS) {
            Log.e(TAG, "OTA release $candidateUuid failed $MAX_FAILED_BOOTS consecutive boots; rolling back to bundled shell")
            addBlockedRelease(appContext, candidateUuid)
            resetBootHealthTracking(appContext)
            performPreBootRollbackCleanup(appContext)
        } else {
            prefs.edit()
                .putString(KEY_BOOT_RELEASE_UUID, candidateUuid)
                .putInt(KEY_FAILED_BOOT_COUNT, newCount)
                .commit()
        }
    }

    // MARK: - Bridge Functions

    class Check(private val activity: FragmentActivity) : BridgeFunction {
        override fun execute(parameters: Map<String, Any>): Map<String, Any> {
            if (!claimProcessLaunchIfNeeded(parameters)) {
                return mapOf(
                    "available" to false,
                    "up_to_date" to true,
                    "skipped" to true,
                    "reason" to "already handled in this process",
                )
            }
            return performCheck(activity, parameters)
        }
    }

    class Download(private val activity: FragmentActivity) : BridgeFunction {
        override fun execute(parameters: Map<String, Any>): Map<String, Any> {
            val runAsync = parseBool(parameters["async"], default = false)
            if (runAsync) {
                val startGeneration = rollbackGeneration
                workerExecutor.execute {
                    performDownload(activity, parameters, startGeneration)
                }
                return mapOf(
                    "started" to true,
                    "downloaded" to false,
                )
            }

            return performDownload(activity, parameters)
        }
    }

    class Apply(private val activity: FragmentActivity) : BridgeFunction {
        override fun execute(parameters: Map<String, Any>): Map<String, Any> {
            return performApply(activity, parameters)
        }
    }

    class Rollback(private val activity: FragmentActivity) : BridgeFunction {
        override fun execute(parameters: Map<String, Any>): Map<String, Any> {
            return performRollback(activity, parameters)
        }
    }

    class GetStatus(private val activity: FragmentActivity) : BridgeFunction {
        override fun execute(parameters: Map<String, Any>): Map<String, Any> {
            return buildStatus(activity, parameters)
        }
    }

    class Prompt(private val activity: FragmentActivity) : BridgeFunction {
        override fun execute(parameters: Map<String, Any>): Map<String, Any> {
            if (!claimProcessLaunchIfNeeded(parameters)) {
                return mapOf(
                    "started" to false,
                    "prompted" to false,
                    "skipped" to true,
                    "reason" to "already handled in this process",
                )
            }

            val hasDirectRelease = stringParam(parameters["download_url"] ?: parameters["url"]) != null &&
                stringParam(parameters["release_uuid"]) != null &&
                stringParam(parameters["sha256"]) != null &&
                longParam(parameters["size"]) != null

            if (hasDirectRelease) {
                return promptForProvidedRelease(activity, parameters)
            }

            val runAsync = parseBool(parameters["async"], default = true)
            if (runAsync) {
                workerExecutor.execute {
                    val checkResult = performCheck(activity, parameters)
                    if (!parseBool(checkResult["available"], default = false)) {
                        return@execute
                    }
                    val merged = LinkedHashMap<String, Any>(parameters)
                    for ((key, value) in checkResult) {
                        if (!merged.containsKey(key)) {
                            merged[key] = value
                        }
                    }
                    presentPromptDialog(activity, checkResult, merged)
                }

                return mapOf(
                    "started" to true,
                    "prompted" to false,
                )
            }

            val checkResult = performCheck(activity, parameters)
            if (!parseBool(checkResult["available"], default = false)) {
                val out = LinkedHashMap<String, Any>(checkResult)
                out["prompted"] = false
                return out
            }

            val merged = LinkedHashMap<String, Any>(parameters)
            for ((key, value) in checkResult) {
                if (!merged.containsKey(key)) {
                    merged[key] = value
                }
            }

            return presentPromptDialog(activity, checkResult, merged)
        }
    }

    class Silent(private val activity: FragmentActivity) : BridgeFunction {
        override fun execute(parameters: Map<String, Any>): Map<String, Any> {
            if (!claimProcessLaunchIfNeeded(parameters)) {
                return mapOf(
                    "started" to false,
                    "skipped" to true,
                    "reason" to "already handled in this process",
                )
            }

            val runAsync = parseBool(parameters["async"], default = true)
            if (runAsync) {
                workerExecutor.execute {
                    performSilent(activity, parameters)
                }
                return mapOf("started" to true)
            }

            return performSilent(activity, parameters)
        }
    }

    // MARK: - Core OTA Workflows

    private fun performCheck(activity: FragmentActivity, parameters: Map<String, Any>): Map<String, Any> {
        val context = activity.applicationContext

        if (isDebugBundle(context)) {
            return mapOf(
                "available" to false,
                "up_to_date" to true,
                "verified" to false,
                "is_debug_bundle" to true,
                "reason" to "OTA updates are disabled on DEBUG builds",
            )
        }

        val endpoint = resolveSetting(context, parameters, "endpoint", "NATIVEPHP_OTA_ENDPOINT")
        if (endpoint.isNullOrEmpty()) {
            emitFailure(activity, "check", "MISSING_ENDPOINT", "OTA endpoint is not configured")
            return mapOf(
                "available" to false,
                "up_to_date" to false,
                "verified" to false,
                "reason" to "missing endpoint",
            )
        }

        val requestedProject = resolveSetting(context, parameters, "project", "NATIVEPHP_OTA_PROJECT") ?: ""
        val requestedArc = resolveSetting(context, parameters, "arc", "NATIVEPHP_OTA_ARC") ?: "production"
        val requestedFingerprint = resolveShellFingerprint(context, parameters)
        if (requestedFingerprint.isEmpty()) {
            emitFailure(activity, "check", "MISSING_FINGERPRINT", "Device shell fingerprint is missing or unconfigured")
            return mapOf(
                "available" to false,
                "up_to_date" to false,
                "verified" to false,
                "reason" to "missing shell fingerprint",
            )
        }

        val requestedAlgorithm = resolveSetting(
            context = context,
            parameters = parameters,
            key = "algorithm",
            envKey = "NATIVEPHP_OTA_FINGERPRINT_ALGORITHM",
            otaKey = "fingerprint_algorithm",
        ) ?: "1"
        val token = resolveSetting(context, parameters, "token", "NATIVEPHP_OTA_TOKEN") ?: ""
        val heldRelease = stringParam(parameters["current_release"] ?: parameters["held_release"])
            ?: currentHeldReleaseUuid(context)
        val shellBuiltAt = resolveShellBuiltAt(context, parameters)
        val ignoreBlocked = parseBool(parameters["ignore_blocked"], default = false)

        val manifestUrl = try {
            buildManifestUrl(endpoint, requestedProject, requestedArc, requestedFingerprint)
        } catch (e: IllegalArgumentException) {
            emitFailure(activity, "check", "INVALID_URL", e.message ?: "Invalid OTA manifest URL")
            return mapOf(
                "available" to false,
                "up_to_date" to false,
                "verified" to false,
                "reason" to (e.message ?: "invalid manifest url"),
            )
        }

        var connection: HttpURLConnection? = null
        val responseBody: String
        try {
            val initialUrl = URL(manifestUrl)
            connection = openValidatedConnection(
                initialUrl = initialUrl,
                connectTimeoutMs = CHECK_TIMEOUT_MS,
                readTimeoutMs = CHECK_TIMEOUT_MS,
                headers = mapOf(
                    "Accept" to "application/json",
                    "Cache-Control" to "no-cache",
                ),
                authToken = token.ifEmpty { null },
                authOriginUrl = if (token.isNotEmpty()) initialUrl else null,
            )

            val statusCode = connection.responseCode
            if (statusCode == HttpURLConnection.HTTP_NOT_FOUND) {
                return mapOf(
                    "available" to false,
                    "up_to_date" to true,
                    "verified" to false,
                    "reason" to "no release manifest found",
                )
            }

            if (statusCode != HttpURLConnection.HTTP_OK) {
                val message = "Manifest request failed with HTTP $statusCode"
                emitFailure(activity, "check", "HTTP_ERROR", message)
                return mapOf(
                    "available" to false,
                    "up_to_date" to false,
                    "verified" to false,
                    "reason" to message,
                )
            }

            responseBody = connection.inputStream.bufferedReader(Charsets.UTF_8).use { it.readText() }
        } catch (e: SecurityException) {
            val message = e.message ?: "Disallowed redirect or insecure URL"
            emitFailure(activity, "check", "INVALID_URL", message)
            return mapOf(
                "available" to false,
                "up_to_date" to false,
                "verified" to false,
                "reason" to message,
            )
        } catch (e: SocketTimeoutException) {
            val message = e.message ?: "Manifest request timed out"
            emitFailure(activity, "check", "TIMEOUT", message)
            return mapOf(
                "available" to false,
                "up_to_date" to false,
                "verified" to false,
                "reason" to message,
            )
        } catch (e: Exception) {
            val message = e.message ?: "Network error while checking for updates"
            emitFailure(activity, "check", "NETWORK_ERROR", message)
            return mapOf(
                "available" to false,
                "up_to_date" to false,
                "verified" to false,
                "reason" to message,
            )
        } finally {
            connection?.disconnect()
        }

        val body = try {
            JSONObject(responseBody)
        } catch (_: Exception) {
            emitFailure(activity, "check", "INVALID_MANIFEST", "Manifest response is not valid JSON")
            return mapOf(
                "available" to false,
                "up_to_date" to false,
                "verified" to false,
                "reason" to "invalid manifest json",
            )
        }

        val schema = optCleanString(body, "schema")
        if (schema.isNotEmpty() && schema != MANIFEST_SCHEMA) {
            emitFailure(activity, "check", "UNSUPPORTED_SCHEMA", "Unsupported manifest schema: $schema")
            return mapOf(
                "available" to false,
                "up_to_date" to false,
                "verified" to false,
                "reason" to "unsupported manifest schema",
            )
        }

        val manifestFingerprint = optCleanString(body, "shell_fingerprint")
        if (manifestFingerprint.isNotEmpty() && manifestFingerprint != requestedFingerprint) {
            emitFailure(activity, "check", "FINGERPRINT_MISMATCH", "Manifest shell_fingerprint does not match device shell fingerprint")
            return mapOf(
                "available" to false,
                "up_to_date" to false,
                "verified" to false,
                "reason" to "fingerprint mismatch",
            )
        }

        val manifestProject = optCleanString(body, "project")
        if (manifestProject.isNotEmpty() && requestedProject.isNotEmpty() && manifestProject != requestedProject) {
            emitFailure(activity, "check", "PROJECT_MISMATCH", "Manifest project does not match requested project")
            return mapOf(
                "available" to false,
                "up_to_date" to false,
                "verified" to false,
                "reason" to "project mismatch",
            )
        }

        val manifestArc = optCleanString(body, "arc")
        if (manifestArc.isNotEmpty() && requestedArc.isNotEmpty() && manifestArc != requestedArc) {
            emitFailure(activity, "check", "ARC_MISMATCH", "Manifest arc does not match requested arc")
            return mapOf(
                "available" to false,
                "up_to_date" to false,
                "verified" to false,
                "reason" to "arc mismatch",
            )
        }

        val effectiveProject = requestedProject.ifEmpty { manifestProject }
        val effectiveArc = requestedArc.ifEmpty { manifestArc }
        val effectiveFingerprint = requestedFingerprint
        val effectiveAlgorithm = optCleanString(body, "fingerprint_algorithm").ifEmpty { requestedAlgorithm }

        val release = body.optJSONObject("release") ?: JSONObject()
        val releaseUuid = optCleanString(release, "uuid")
        val releaseVersion = optCleanString(release, "version")
        val sha256 = optCleanString(release, "sha256").lowercase(Locale.ROOT)
        val size = longParam(release.opt("size")) ?: 0L
        val commit = optCleanString(release, "commit")
        val publishedAt = optCleanString(release, "published_at")
        val keyId = optCleanString(release, "key_id")
        val signature = optCleanString(release, "signature")
        val downloadUrl = optCleanString(body, "download_url").ifEmpty { optCleanString(release, "download_url") }

        val explicitUpToDate = body.has("up_to_date") && !body.isNull("up_to_date") &&
            parseBool(body.opt("up_to_date"), default = false)

        if (releaseUuid.isEmpty() && sha256.isEmpty() && size == 0L) {
            return mapOf(
                "available" to false,
                "up_to_date" to true,
                "verified" to false,
                "release_uuid" to "",
                "release_version" to "",
            )
        }

        if (publishedAt.isEmpty() || parseIso8601(publishedAt) == null) {
            emitFailure(
                activity,
                "check",
                "INVALID_TIMESTAMP",
                "Manifest release is missing a valid ISO-8601 published_at timestamp",
                releaseUuid,
            )
            return mapOf(
                "available" to false,
                "up_to_date" to false,
                "verified" to false,
                "release_uuid" to releaseUuid,
                "release_version" to releaseVersion,
                "reason" to "invalid published_at timestamp",
            )
        }

        if (!isValidSha256Hex(sha256) || size <= 0L || releaseUuid.isEmpty() || keyId.isEmpty() || signature.isEmpty()) {
            emitFailure(
                activity,
                "check",
                "INVALID_SIGNATURE",
                "Manifest release is missing required cryptographic metadata",
                releaseUuid,
            )
            return mapOf(
                "available" to false,
                "up_to_date" to false,
                "verified" to false,
                "release_uuid" to releaseUuid,
                "release_version" to releaseVersion,
                "reason" to "missing release signature metadata",
            )
        }

        val message = canonicalSignedMessage(
            project = effectiveProject,
            arc = effectiveArc,
            fingerprint = effectiveFingerprint,
            algorithm = effectiveAlgorithm,
            releaseUuid = releaseUuid,
            sha256 = sha256,
            size = size,
            publishedAt = publishedAt,
        )

        if (!verifySignature(message, keyId, signature)) {
            emitFailure(
                activity,
                "check",
                "INVALID_SIGNATURE",
                "Manifest ECDSA P-256 signature verification failed",
                releaseUuid,
            )
            return mapOf(
                "available" to false,
                "up_to_date" to false,
                "verified" to false,
                "release_uuid" to releaseUuid,
                "release_version" to releaseVersion,
                "reason" to "signature verification failed",
            )
        }

        when (checkReleaseMonotonicity(context, releaseUuid, publishedAt, shellBuiltAt)) {
            is MonotonicityResult.Valid -> Unit
            MonotonicityResult.InvalidPublishedAt -> {
                emitFailure(activity, "check", "INVALID_TIMESTAMP", "Manifest published_at is invalid", releaseUuid)
                return mapOf(
                    "available" to false,
                    "up_to_date" to false,
                    "verified" to true,
                    "release_uuid" to releaseUuid,
                    "release_version" to releaseVersion,
                    "reason" to "invalid published_at timestamp",
                )
            }
            MonotonicityResult.InvalidShellBuiltAt -> {
                emitFailure(activity, "check", "INVALID_TIMESTAMP", "Configured shell_built_at is not valid ISO-8601", releaseUuid)
                return mapOf(
                    "available" to false,
                    "up_to_date" to false,
                    "verified" to true,
                    "release_uuid" to releaseUuid,
                    "release_version" to releaseVersion,
                    "reason" to "invalid shell_built_at timestamp",
                )
            }
            MonotonicityResult.OlderThanShell -> {
                return mapOf(
                    "available" to false,
                    "up_to_date" to true,
                    "verified" to true,
                    "release_uuid" to releaseUuid,
                    "release_version" to releaseVersion,
                    "reason" to "release predates shell",
                )
            }
            MonotonicityResult.InvalidInstalledTimestamp -> {
                emitFailure(activity, "check", "INVALID_TIMESTAMP", "Installed OTA ota.json has an invalid published_at timestamp", releaseUuid)
                return mapOf(
                    "available" to false,
                    "up_to_date" to false,
                    "verified" to true,
                    "release_uuid" to releaseUuid,
                    "release_version" to releaseVersion,
                    "reason" to "invalid installed published_at timestamp",
                )
            }
            MonotonicityResult.OlderThanInstalled -> {
                return mapOf(
                    "available" to false,
                    "up_to_date" to true,
                    "verified" to true,
                    "release_uuid" to releaseUuid,
                    "release_version" to releaseVersion,
                    "reason" to "release is not newer than installed update",
                )
            }
            MonotonicityResult.OlderThanPending -> {
                return mapOf(
                    "available" to false,
                    "up_to_date" to true,
                    "verified" to true,
                    "code" to "OLDER_THAN_PENDING",
                    "release_uuid" to releaseUuid,
                    "release_version" to releaseVersion,
                    "reason" to "release is not newer than staged update",
                )
            }
        }

        if (isPendingReleaseStaged(context, releaseUuid)) {
            return mapOf(
                "available" to false,
                "up_to_date" to true,
                "pending" to true,
                "verified" to true,
                "release_uuid" to releaseUuid,
                "release_version" to releaseVersion,
                "reason" to "update already staged",
            )
        }

        if (explicitUpToDate || (heldRelease.isNotEmpty() && releaseUuid == heldRelease)) {
            return mapOf(
                "available" to false,
                "up_to_date" to true,
                "verified" to true,
                "release_uuid" to releaseUuid,
                "release_version" to releaseVersion,
            )
        }

        val blocked = isBlockedRelease(context, releaseUuid)
        if (blocked && !ignoreBlocked) {
            return mapOf(
                "available" to false,
                "up_to_date" to true,
                "verified" to true,
                "blocked" to true,
                "release_uuid" to releaseUuid,
                "release_version" to releaseVersion,
                "reason" to "release was rolled back",
            )
        }

        if (!isAllowedOtaUrlString(downloadUrl)) {
            emitFailure(
                activity,
                "check",
                "INVALID_DOWNLOAD_URL",
                "Manifest download_url must be a valid HTTPS URL (or loopback HTTP)",
                releaseUuid,
            )
            return mapOf(
                "available" to false,
                "up_to_date" to false,
                "verified" to true,
                "release_uuid" to releaseUuid,
                "release_version" to releaseVersion,
                "reason" to "invalid download url",
            )
        }

        dispatchEvent(
            activity,
            EVENT_UPDATE_AVAILABLE,
            JSONObject().apply {
                put("releaseUuid", releaseUuid)
                put("releaseVersion", releaseVersion)
                put("downloadUrl", downloadUrl)
                put("sha256", sha256)
                put("size", size)
                put("commit", commit)
                put("publishedAt", publishedAt)
                put("keyId", keyId)
                put("signature", signature)
                put("arc", effectiveArc)
                put("project", effectiveProject)
                put("fingerprint", effectiveFingerprint)
                put("algorithm", effectiveAlgorithm)
            },
        )

        val result = LinkedHashMap<String, Any>()
        result["available"] = true
        result["up_to_date"] = false
        result["verified"] = true
        result["release_uuid"] = releaseUuid
        result["release_version"] = releaseVersion
        result["download_url"] = downloadUrl
        result["sha256"] = sha256
        result["size"] = size
        result["commit"] = commit
        result["published_at"] = publishedAt
        result["key_id"] = keyId
        result["signature"] = signature
        result["project"] = effectiveProject
        result["arc"] = effectiveArc
        result["fingerprint"] = effectiveFingerprint
        result["algorithm"] = effectiveAlgorithm
        if (blocked) {
            result["blocked"] = true
        }
        return result
    }

    /** `startGeneration` is read before any queue or lock wait, so a rollback also cancels downloads that still wait. */
    private fun performDownload(
        activity: FragmentActivity,
        parameters: Map<String, Any>,
        startGeneration: Int = rollbackGeneration,
    ): Map<String, Any> {
        downloadLock.lock()
        try {
            val context = activity.applicationContext
            if (isDebugBundle(context)) {
                return mapOf(
                    "downloaded" to false,
                    "verified" to false,
                    "is_debug_bundle" to true,
                    "reason" to "OTA updates are disabled on DEBUG builds",
                )
            }

            val downloadUrl = stringParam(parameters["download_url"] ?: parameters["url"]) ?: ""
            val releaseUuid = stringParam(parameters["release_uuid"]) ?: ""

            if (rollbackGeneration != startGeneration) {
                return downloadCancelledByRollback(activity, releaseUuid)
            }

            if (isRollbackRestartPending(context)) {
                val reason = "restart required to complete rollback before installing new updates"
                emitFailure(activity, "download", "RESTART_REQUIRED", reason, releaseUuid)
                return mapOf(
                    "downloaded" to false,
                    "verified" to false,
                    "requires_restart" to true,
                    "code" to "RESTART_REQUIRED",
                    "reason" to reason,
                )
            }

            val releaseVersion = stringParam(parameters["release_version"]) ?: ""
            val expectedSha256 = (stringParam(parameters["sha256"]) ?: "").lowercase(Locale.ROOT)
            val expectedSize = longParam(parameters["size"]) ?: 0L
            val commit = stringParam(parameters["commit"]) ?: ""
            val publishedAt = stringParam(parameters["published_at"]) ?: ""
            val keyId = stringParam(parameters["key_id"]) ?: ""
            val signature = stringParam(parameters["signature"]) ?: ""
            val endpoint = resolveSetting(context, parameters, "endpoint", "NATIVEPHP_OTA_ENDPOINT") ?: ""
            val project = resolveSetting(context, parameters, "project", "NATIVEPHP_OTA_PROJECT") ?: ""
            val arc = resolveSetting(context, parameters, "arc", "NATIVEPHP_OTA_ARC") ?: "production"
            val fingerprint = resolveShellFingerprint(context, parameters)
            val shellBuiltAt = resolveShellBuiltAt(context, parameters)
            val algorithm = resolveSetting(
                context = context,
                parameters = parameters,
                key = "algorithm",
                envKey = "NATIVEPHP_OTA_FINGERPRINT_ALGORITHM",
                otaKey = "fingerprint_algorithm",
            ) ?: "1"
            val token = resolveSetting(context, parameters, "token", "NATIVEPHP_OTA_TOKEN") ?: ""
            val ignoreBlocked = parseBool(parameters["ignore_blocked"], default = false)

            if (fingerprint.isEmpty()) {
                emitFailure(activity, "download", "MISSING_FINGERPRINT", "Device shell fingerprint is missing or unconfigured", releaseUuid)
                return mapOf(
                    "downloaded" to false,
                    "verified" to false,
                    "reason" to "missing shell fingerprint",
                )
            }

            if (!isAllowedOtaUrlString(downloadUrl)) {
                emitFailure(activity, "download", "INVALID_URL", "A valid HTTPS download_url (or loopback HTTP) is required", releaseUuid)
                return mapOf(
                    "downloaded" to false,
                    "verified" to false,
                    "reason" to "invalid download url",
                )
            }

            if (releaseUuid.isEmpty() || !isValidSha256Hex(expectedSha256) || expectedSize <= 0L || keyId.isEmpty() || signature.isEmpty()) {
                emitFailure(activity, "download", "INVALID_PARAMETERS", "release_uuid, sha256, size, key_id, and signature are required", releaseUuid)
                return mapOf(
                    "downloaded" to false,
                    "verified" to false,
                    "reason" to "missing required release parameters",
                )
            }

            if (isBlockedRelease(context, releaseUuid) && !ignoreBlocked) {
                emitFailure(activity, "download", "RELEASE_BLOCKED", "Refusing to download a release that was rolled back", releaseUuid)
                return mapOf(
                    "downloaded" to false,
                    "verified" to false,
                    "blocked" to true,
                    "code" to "RELEASE_BLOCKED",
                    "reason" to "release was rolled back",
                )
            }

            when (checkReleaseMonotonicity(context, releaseUuid, publishedAt, shellBuiltAt)) {
                is MonotonicityResult.Valid -> Unit
                MonotonicityResult.InvalidPublishedAt -> {
                    emitFailure(activity, "download", "INVALID_TIMESTAMP", "A valid ISO-8601 published_at timestamp is required", releaseUuid)
                    return mapOf(
                        "downloaded" to false,
                        "verified" to false,
                        "reason" to "invalid published_at timestamp",
                    )
                }
                MonotonicityResult.InvalidShellBuiltAt -> {
                    emitFailure(activity, "download", "INVALID_TIMESTAMP", "Configured shell_built_at is not valid ISO-8601", releaseUuid)
                    return mapOf(
                        "downloaded" to false,
                        "verified" to false,
                        "reason" to "invalid shell_built_at timestamp",
                    )
                }
                MonotonicityResult.OlderThanShell -> {
                    emitFailure(activity, "download", "OLDER_THAN_SHELL", "Refusing to download release that predates current native shell", releaseUuid)
                    return mapOf(
                        "downloaded" to false,
                        "verified" to false,
                        "reason" to "release predates shell",
                    )
                }
                MonotonicityResult.InvalidInstalledTimestamp -> {
                    emitFailure(activity, "download", "INVALID_TIMESTAMP", "Installed OTA ota.json has an invalid published_at timestamp", releaseUuid)
                    return mapOf(
                        "downloaded" to false,
                        "verified" to false,
                        "reason" to "invalid installed published_at timestamp",
                    )
                }
                MonotonicityResult.OlderThanInstalled -> {
                    emitFailure(activity, "download", "OLDER_THAN_INSTALLED", "Refusing to download release that is not newer than installed update", releaseUuid)
                    return mapOf(
                        "downloaded" to false,
                        "verified" to false,
                        "reason" to "release is not newer than installed update",
                    )
                }
                MonotonicityResult.OlderThanPending -> {
                    emitFailure(activity, "download", "OLDER_THAN_PENDING", "Refusing to download release that is not newer than staged update", releaseUuid)
                    return mapOf(
                        "downloaded" to false,
                        "verified" to false,
                        "code" to "OLDER_THAN_PENDING",
                        "reason" to "release is not newer than staged update",
                    )
                }
            }

            if (!hasTrustedKey(keyId)) {
                emitFailure(activity, "download", "UNTRUSTED_KEY", "Unknown or unconfigured signing key_id: $keyId", releaseUuid)
                return mapOf(
                    "downloaded" to false,
                    "verified" to false,
                    "reason" to "untrusted signing key",
                )
            }

            val preflightMessage = canonicalSignedMessage(
                project = project,
                arc = arc,
                fingerprint = fingerprint,
                algorithm = algorithm,
                releaseUuid = releaseUuid,
                sha256 = expectedSha256,
                size = expectedSize,
                publishedAt = publishedAt,
            )
            if (!verifySignature(preflightMessage, keyId, signature)) {
                emitFailure(
                    activity,
                    "download",
                    "INVALID_SIGNATURE",
                    "Release ECDSA P-256 signature verification failed before download",
                    releaseUuid,
                )
                return mapOf(
                    "downloaded" to false,
                    "verified" to false,
                    "reason" to "signature verification failed",
                )
            }

            val updatesDir = updatesDir(context)
            if (!updatesDir.exists() && !updatesDir.mkdirs()) {
                emitFailure(activity, "download", "STORAGE_ERROR", "Could not create updates directory", releaseUuid)
                return mapOf(
                    "downloaded" to false,
                    "verified" to false,
                    "reason" to "could not create updates directory",
                )
            }

            val uniqueSuffix = UUID.randomUUID().toString()
            val tempZip = File(updatesDir, "pending-$uniqueSuffix.zip.tmp")
            val pendingZip = File(updatesDir, "pending.zip")
            val tempJson = File(updatesDir, "pending-$uniqueSuffix.json.tmp")
            val pendingJson = File(updatesDir, "pending.json")

            var promoted = false
            var connection: HttpURLConnection? = null
            try {
                val initialDownloadUrl = URL(downloadUrl)
                val endpointUrl = if (endpoint.isNotEmpty()) runCatching { URL(endpoint) }.getOrNull() else null
                val sendAuthToken = if (token.isNotEmpty() && endpointUrl != null && isSameOrigin(initialDownloadUrl, endpointUrl)) {
                    token
                } else {
                    null
                }

                connection = openValidatedConnection(
                    initialUrl = initialDownloadUrl,
                    connectTimeoutMs = DOWNLOAD_CONNECT_TIMEOUT_MS,
                    readTimeoutMs = DOWNLOAD_READ_TIMEOUT_MS,
                    headers = mapOf("Cache-Control" to "no-cache"),
                    authToken = sendAuthToken,
                    authOriginUrl = if (sendAuthToken != null) endpointUrl else null,
                )

                val statusCode = connection.responseCode
                if (statusCode != HttpURLConnection.HTTP_OK) {
                    val message = "Archive download failed with HTTP $statusCode"
                    emitFailure(activity, "download", "HTTP_ERROR", message, releaseUuid)
                    return mapOf(
                        "downloaded" to false,
                        "verified" to false,
                        "reason" to message,
                    )
                }

                val declaredLength = connection.contentLengthLong
                if (declaredLength > 0L && declaredLength != expectedSize) {
                    val message = "Content-Length mismatch: expected $expectedSize bytes, got $declaredLength"
                    emitFailure(activity, "download", "SIZE_MISMATCH", message, releaseUuid)
                    return mapOf(
                        "downloaded" to false,
                        "verified" to false,
                        "reason" to "size mismatch",
                    )
                }

                val digest = MessageDigest.getInstance("SHA-256")
                var actualSize = 0L
                val buffer = ByteArray(65_536)
                val deadlineNanos = System.nanoTime() + TimeUnit.MILLISECONDS.toNanos(DOWNLOAD_WALL_CLOCK_TIMEOUT_MS)

                BufferedInputStream(connection.inputStream).use { input ->
                    FileOutputStream(tempZip).use { output ->
                        while (true) {
                            if (rollbackGeneration != startGeneration) {
                                throw RollbackCancellationException()
                            }
                            if (System.nanoTime() > deadlineNanos) {
                                throw SocketTimeoutException("OTA archive download exceeded 180s wall-clock deadline")
                            }
                            val read = input.read(buffer)
                            if (read == -1) break
                            actualSize += read.toLong()
                            if (actualSize > expectedSize) {
                                throw IllegalStateException("Downloaded archive exceeded declared size ($expectedSize bytes)")
                            }
                            digest.update(buffer, 0, read)
                            output.write(buffer, 0, read)
                        }
                        output.fd.sync()
                    }
                }

                if (actualSize <= 0L || actualSize != expectedSize) {
                    val message = "Downloaded size mismatch: expected $expectedSize bytes, got $actualSize"
                    emitFailure(activity, "download", "SIZE_MISMATCH", message, releaseUuid)
                    return mapOf(
                        "downloaded" to false,
                        "verified" to false,
                        "reason" to "size mismatch",
                    )
                }

                val actualSha256 = digest.digest().joinToString("") { "%02x".format(it) }
                if (actualSha256 != expectedSha256) {
                    emitFailure(activity, "download", "HASH_MISMATCH", "Downloaded SHA-256 digest mismatch", releaseUuid)
                    return mapOf(
                        "downloaded" to false,
                        "verified" to false,
                        "reason" to "sha256 mismatch",
                    )
                }

                val canonicalMessage = canonicalSignedMessage(
                    project = project,
                    arc = arc,
                    fingerprint = fingerprint,
                    algorithm = algorithm,
                    releaseUuid = releaseUuid,
                    sha256 = actualSha256,
                    size = actualSize,
                    publishedAt = publishedAt,
                )

                if (!verifySignature(canonicalMessage, keyId, signature)) {
                    emitFailure(
                        activity,
                        "download",
                        "INVALID_SIGNATURE",
                        "Downloaded payload ECDSA P-256 signature verification failed",
                        releaseUuid,
                    )
                    return mapOf(
                        "downloaded" to false,
                        "verified" to false,
                        "reason" to "signature verification failed",
                    )
                }

                val metadata = JSONObject().apply {
                    put("schema", MANIFEST_SCHEMA)
                    put("project", project)
                    put("project_uuid", project)
                    put("arc", arc)
                    put("shell_fingerprint", fingerprint)
                    put("fingerprint_algorithm", algorithm)
                    put("release_uuid", releaseUuid)
                    put("release_version", releaseVersion)
                    put("sha256", actualSha256)
                    put("size", actualSize)
                    put("commit", commit)
                    put("published_at", publishedAt)
                    put("key_id", keyId)
                    put("signature", signature)
                    put("downloaded_at", Instant.now().toString())
                }

                stateLock.withLock {
                    if (rollbackGeneration != startGeneration) {
                        throw RollbackCancellationException()
                    }

                    if (pendingJson.exists()) {
                        pendingJson.delete()
                    }
                    atomicReplace(tempZip, pendingZip)
                    promoted = true

                    try {
                        FileOutputStream(tempJson).use { out ->
                            out.write(metadata.toString(2).toByteArray(Charsets.UTF_8))
                            out.fd.sync()
                        }
                        atomicReplace(tempJson, pendingJson)
                    } catch (e: Exception) {
                        pendingZip.delete()
                        pendingJson.delete()
                        throw e
                    }

                    if (ignoreBlocked) {
                        removeBlockedRelease(context, releaseUuid)
                    }
                }

                dispatchEvent(
                    activity,
                    EVENT_UPDATE_DOWNLOADED,
                    JSONObject().apply {
                        put("releaseUuid", releaseUuid)
                        put("releaseVersion", releaseVersion)
                        put("sha256", actualSha256)
                        put("size", actualSize)
                        put("path", pendingZip.absolutePath)
                    },
                )

                return mapOf(
                    "downloaded" to true,
                    "verified" to true,
                    "release_uuid" to releaseUuid,
                    "release_version" to releaseVersion,
                    "sha256" to actualSha256,
                    "size" to actualSize,
                    "path" to pendingZip.absolutePath,
                )
            } catch (_: RollbackCancellationException) {
                return downloadCancelledByRollback(activity, releaseUuid)
            } catch (e: SecurityException) {
                val message = e.message ?: "Disallowed redirect or insecure URL"
                emitFailure(activity, "download", "INVALID_URL", message, releaseUuid)
                return mapOf(
                    "downloaded" to false,
                    "verified" to false,
                    "reason" to message,
                )
            } catch (e: SocketTimeoutException) {
                val message = e.message ?: "OTA archive download timed out"
                emitFailure(activity, "download", "TIMEOUT", message, releaseUuid)
                return mapOf(
                    "downloaded" to false,
                    "verified" to false,
                    "reason" to message,
                )
            } catch (e: Exception) {
                val message = e.message ?: "Failed to download and verify OTA archive"
                emitFailure(activity, "download", "DOWNLOAD_FAILED", message, releaseUuid)
                return mapOf(
                    "downloaded" to false,
                    "verified" to false,
                    "reason" to message,
                )
            } finally {
                connection?.disconnect()
                if (!promoted && tempZip.exists()) {
                    tempZip.delete()
                }
                if (tempJson.exists()) {
                    tempJson.delete()
                }
            }
        } finally {
            downloadLock.unlock()
        }
    }

    private fun performApply(activity: FragmentActivity, parameters: Map<String, Any>): Map<String, Any> {
        val context = activity.applicationContext
        if (isDebugBundle(context)) {
            return mapOf(
                "applied" to false,
                "staged" to false,
                "requires_restart" to false,
                "is_debug_bundle" to true,
                "reason" to "OTA updates are disabled on DEBUG builds",
            )
        }

        val updatesDir = updatesDir(context)
        val pendingZip = File(updatesDir, "pending.zip")

        if (!pendingZip.isFile || pendingZip.length() <= 0L) {
            emitFailure(activity, "apply", "NO_PENDING_UPDATE", "No pending OTA archive found")
            return mapOf(
                "applied" to false,
                "staged" to false,
                "requires_restart" to false,
                "reason" to "no pending update",
            )
        }

        val pendingMeta = readJsonFile(File(updatesDir, "pending.json"))
        val releaseUuid = pendingMeta?.let { optCleanString(it, "release_uuid") } ?: ""
        val releaseVersion = pendingMeta?.let { optCleanString(it, "release_version") } ?: ""
        val shouldRestart = parseBool(parameters["restart"], default = true)

        dispatchEvent(
            activity,
            EVENT_UPDATE_APPLIED,
            JSONObject().apply {
                put("releaseUuid", releaseUuid)
                put("releaseVersion", releaseVersion)
                put("requiresRestart", true)
            },
        )

        if (shouldRestart) {
            scheduleAppRestart(activity)
        }

        return mapOf(
            "applied" to true,
            "staged" to true,
            "requires_restart" to true,
            "release_uuid" to releaseUuid,
            "release_version" to releaseVersion,
        )
    }

    private fun downloadCancelledByRollback(activity: FragmentActivity, releaseUuid: String): Map<String, Any> {
        val reason = "download cancelled by rollback"
        emitFailure(activity, "download", "CANCELLED_BY_ROLLBACK", reason, releaseUuid)
        return mapOf(
            "downloaded" to false,
            "verified" to false,
            "code" to "CANCELLED_BY_ROLLBACK",
            "reason" to reason,
        )
    }

    /**
     * Android can recreate the activity in the same process. LaravelEnvironment then extracts the bundled shell and
     * replaces the ROLLBACK marker, so the rollback is complete although this process never ended.
     */
    private fun isRollbackRestartPending(context: Context): Boolean = stateLock.withLock {
        if (rollbackRestartPending) {
            val installed = runCatching { File(laravelDir(context), ".version").readText(Charsets.UTF_8).trim() }
            rollbackRestartPending = installed.getOrDefault(ROLLBACK_VERSION) == ROLLBACK_VERSION
        }
        rollbackRestartPending
    }

    private fun performRollback(
        activity: FragmentActivity,
        parameters: Map<String, Any>,
    ): Map<String, Any> = stateLock.withLock {
        rollbackGeneration += 1

        val context = activity.applicationContext
        val updatesDir = updatesDir(context)
        val laravelDir = laravelDir(context)

        val previousReleaseUuid = currentActiveReleaseUuid(context)
        val pendingZip = File(updatesDir, "pending.zip")
        val pendingJson = File(updatesDir, "pending.json")
        val pendingReleaseUuid = readJsonFile(pendingJson)?.let { optCleanString(it, "release_uuid") } ?: ""
        val hadPending = pendingZip.exists() || pendingJson.exists()

        val otaMarker = File(laravelDir, ".ota_applied")
        val otaJson = File(laravelDir, "ota.json")
        val hadActiveOta = previousReleaseUuid.isNotEmpty() || otaMarker.exists()

        if (!hadPending && !hadActiveOta) {
            return mapOf(
                "rolled_back" to false,
                "previous_release_uuid" to "",
                "restored_release_uuid" to "",
                "requires_restart" to false,
                "reason" to "no ota update to roll back",
            )
        }

        if (hadActiveOta) {
            if (laravelDir.isDirectory) {
                try {
                    File(laravelDir, ".version").writeText(ROLLBACK_VERSION, Charsets.UTF_8)
                    rollbackRestartPending = true
                } catch (e: Exception) {
                    val message = "Failed to mark rollback version: ${e.message ?: "unknown error"}"
                    emitFailure(activity, "rollback", "STORAGE_ERROR", message, previousReleaseUuid)
                    return mapOf(
                        "rolled_back" to false,
                        "previous_release_uuid" to previousReleaseUuid,
                        "restored_release_uuid" to "",
                        "requires_restart" to false,
                        "reason" to message,
                    )
                }
            }
            otaMarker.delete()
            otaJson.delete()
        }

        pendingZip.delete()
        pendingJson.delete()
        cleanupTempFiles(updatesDir)

        if (previousReleaseUuid.isNotEmpty()) {
            addBlockedRelease(context, previousReleaseUuid)
        }
        if (pendingReleaseUuid.isNotEmpty()) {
            addBlockedRelease(context, pendingReleaseUuid)
        }
        resetBootHealthTracking(context)

        val rolledBackRelease = previousReleaseUuid.ifEmpty { pendingReleaseUuid }

        dispatchEvent(
            activity,
            EVENT_ROLLED_BACK,
            JSONObject().apply {
                put("previousReleaseUuid", rolledBackRelease)
                put("restoredReleaseUuid", "")
                put("requiresRestart", hadActiveOta)
            },
        )

        val shouldRestart = parseBool(parameters["restart"], default = true)
        if (hadActiveOta && shouldRestart) {
            scheduleAppRestart(activity)
        }

        return mapOf(
            "rolled_back" to true,
            "previous_release_uuid" to rolledBackRelease,
            "restored_release_uuid" to "",
            "requires_restart" to hadActiveOta,
        )
    }

    private fun buildStatus(activity: FragmentActivity, parameters: Map<String, Any> = emptyMap()): Map<String, Any> {
        val context = activity.applicationContext
        if (parseBool(parameters["mark_healthy"], default = false)) {
            markBootHealthy(context)
        }

        val updatesDir = updatesDir(context)
        val laravelDir = laravelDir(context)
        val bundleMeta = readBundleMetaJson(context)
        val otaJson = readJsonFile(File(laravelDir, "ota.json"))
        val pendingZip = File(updatesDir, "pending.zip")
        val pendingJson = readJsonFile(File(updatesDir, "pending.json"))

        val pendingFileSize = if (pendingZip.isFile) pendingZip.length() else 0L
        val hasPendingUpdate = pendingFileSize > 0L

        val shellVersion = bundleMeta?.let { optCleanString(it, "version") }?.ifEmpty { null }
            ?: readEnvValue(context, "NATIVEPHP_APP_VERSION")
            ?: "DEBUG"
        val shellVersionCode = bundleMeta?.let { optAnyString(it, "version_code") }?.ifEmpty { null }
            ?: readEnvValue(context, "NATIVEPHP_APP_VERSION_CODE")
            ?: "0"
        val shellBuiltAt = resolveShellBuiltAt(context, emptyMap())
        val shellCommit = bundleMeta?.let { optCleanString(it, "shell_commit") }?.ifEmpty { null }
            ?: readEnvValue(context, "NATIVEPHP_OTA_SHELL_COMMIT")
            ?: ""
        val shellFingerprint = resolveShellFingerprint(context, emptyMap())

        val currentReleaseUuid = currentActiveReleaseUuid(context)
        val currentReleaseVersion = otaJson?.let { optCleanString(it, "release_version") } ?: ""
        val pendingReleaseUuid = if (hasPendingUpdate) pendingJson?.let { optCleanString(it, "release_uuid") } ?: "" else ""
        val pendingReleaseVersion = if (hasPendingUpdate) pendingJson?.let { optCleanString(it, "release_version") } ?: "" else ""
        val pendingSha256 = if (hasPendingUpdate) pendingJson?.let { optCleanString(it, "sha256") } ?: "" else ""
        val pendingSize = if (hasPendingUpdate) {
            pendingJson?.let { longParam(it.opt("size")) } ?: pendingFileSize
        } else {
            0L
        }

        val configuredKeyIds = JSONArray(
            TRUSTED_KEYS
                .filterValues { it.trim().isNotEmpty() }
                .keys
                .sorted(),
        )

        return mapOf(
            "platform" to "android",
            "shell_version" to shellVersion,
            "shell_version_code" to shellVersionCode,
            "shell_built_at" to shellBuiltAt,
            "shell_commit" to shellCommit,
            "shell_fingerprint" to shellFingerprint,
            "current_release_uuid" to currentReleaseUuid,
            "current_release_version" to currentReleaseVersion,
            "has_pending_update" to hasPendingUpdate,
            "pending_release_uuid" to pendingReleaseUuid,
            "pending_release_version" to pendingReleaseVersion,
            "pending_sha256" to pendingSha256,
            "pending_size" to pendingSize,
            "can_rollback" to (currentReleaseUuid.isNotEmpty() || hasPendingUpdate),
            "trusted_key_ids" to configuredKeyIds,
            "is_debug_bundle" to shellVersion.equals("DEBUG", ignoreCase = true),
        )
    }

    private fun promptForProvidedRelease(activity: FragmentActivity, parameters: Map<String, Any>): Map<String, Any> {
        val context = activity.applicationContext
        if (isDebugBundle(context)) {
            return mapOf(
                "prompted" to false,
                "verified" to false,
                "is_debug_bundle" to true,
                "reason" to "OTA updates are disabled on DEBUG builds",
            )
        }

        val downloadUrl = stringParam(parameters["download_url"] ?: parameters["url"]) ?: ""
        val releaseUuid = stringParam(parameters["release_uuid"]) ?: ""
        val releaseVersion = stringParam(parameters["release_version"]) ?: ""
        val sha256 = (stringParam(parameters["sha256"]) ?: "").lowercase(Locale.ROOT)
        val size = longParam(parameters["size"]) ?: 0L
        val publishedAt = stringParam(parameters["published_at"]) ?: ""
        val keyId = stringParam(parameters["key_id"]) ?: ""
        val signature = stringParam(parameters["signature"]) ?: ""
        val project = resolveSetting(context, parameters, "project", "NATIVEPHP_OTA_PROJECT") ?: ""
        val arc = resolveSetting(context, parameters, "arc", "NATIVEPHP_OTA_ARC") ?: "production"
        val fingerprint = resolveShellFingerprint(context, parameters)
        val shellBuiltAt = resolveShellBuiltAt(context, parameters)
        val algorithm = resolveSetting(
            context = context,
            parameters = parameters,
            key = "algorithm",
            envKey = "NATIVEPHP_OTA_FINGERPRINT_ALGORITHM",
            otaKey = "fingerprint_algorithm",
        ) ?: "1"

        if (fingerprint.isEmpty()) {
            emitFailure(activity, "prompt", "MISSING_FINGERPRINT", "Device shell fingerprint is missing or unconfigured", releaseUuid)
            return mapOf(
                "prompted" to false,
                "verified" to false,
                "release_uuid" to releaseUuid,
                "release_version" to releaseVersion,
                "reason" to "missing shell fingerprint",
            )
        }

        if (!isAllowedOtaUrlString(downloadUrl)) {
            emitFailure(activity, "prompt", "INVALID_URL", "A valid HTTPS download_url (or loopback HTTP) is required", releaseUuid)
            return mapOf(
                "prompted" to false,
                "verified" to false,
                "release_uuid" to releaseUuid,
                "release_version" to releaseVersion,
                "reason" to "invalid download url",
            )
        }

        if (isBlockedRelease(context, releaseUuid) && !parseBool(parameters["ignore_blocked"], default = false)) {
            emitFailure(activity, "prompt", "RELEASE_BLOCKED", "Refusing to prompt for a release that was rolled back", releaseUuid)
            return mapOf(
                "prompted" to false,
                "verified" to false,
                "blocked" to true,
                "code" to "RELEASE_BLOCKED",
                "release_uuid" to releaseUuid,
                "release_version" to releaseVersion,
                "reason" to "release was rolled back",
            )
        }

        when (checkReleaseMonotonicity(context, releaseUuid, publishedAt, shellBuiltAt)) {
            is MonotonicityResult.Valid -> Unit
            MonotonicityResult.InvalidPublishedAt -> {
                emitFailure(activity, "prompt", "INVALID_TIMESTAMP", "A valid ISO-8601 published_at timestamp is required", releaseUuid)
                return mapOf(
                    "prompted" to false,
                    "verified" to false,
                    "release_uuid" to releaseUuid,
                    "release_version" to releaseVersion,
                    "reason" to "invalid published_at timestamp",
                )
            }
            MonotonicityResult.InvalidShellBuiltAt -> {
                emitFailure(activity, "prompt", "INVALID_TIMESTAMP", "Configured shell_built_at is not valid ISO-8601", releaseUuid)
                return mapOf(
                    "prompted" to false,
                    "verified" to false,
                    "release_uuid" to releaseUuid,
                    "release_version" to releaseVersion,
                    "reason" to "invalid shell_built_at timestamp",
                )
            }
            MonotonicityResult.OlderThanShell -> {
                emitFailure(activity, "prompt", "OLDER_THAN_SHELL", "Refusing to prompt for release that predates current native shell", releaseUuid)
                return mapOf(
                    "prompted" to false,
                    "verified" to false,
                    "release_uuid" to releaseUuid,
                    "release_version" to releaseVersion,
                    "reason" to "release predates shell",
                )
            }
            MonotonicityResult.InvalidInstalledTimestamp -> {
                emitFailure(activity, "prompt", "INVALID_TIMESTAMP", "Installed OTA ota.json has an invalid published_at timestamp", releaseUuid)
                return mapOf(
                    "prompted" to false,
                    "verified" to false,
                    "release_uuid" to releaseUuid,
                    "release_version" to releaseVersion,
                    "reason" to "invalid installed published_at timestamp",
                )
            }
            MonotonicityResult.OlderThanInstalled -> {
                emitFailure(activity, "prompt", "OLDER_THAN_INSTALLED", "Refusing to prompt for release that is not newer than installed update", releaseUuid)
                return mapOf(
                    "prompted" to false,
                    "verified" to false,
                    "release_uuid" to releaseUuid,
                    "release_version" to releaseVersion,
                    "reason" to "release is not newer than installed update",
                )
            }
            MonotonicityResult.OlderThanPending -> {
                emitFailure(activity, "prompt", "OLDER_THAN_PENDING", "Refusing to prompt for release that is not newer than staged update", releaseUuid)
                return mapOf(
                    "prompted" to false,
                    "verified" to false,
                    "code" to "OLDER_THAN_PENDING",
                    "release_uuid" to releaseUuid,
                    "release_version" to releaseVersion,
                    "reason" to "release is not newer than staged update",
                )
            }
        }

        val message = canonicalSignedMessage(
            project = project,
            arc = arc,
            fingerprint = fingerprint,
            algorithm = algorithm,
            releaseUuid = releaseUuid,
            sha256 = sha256,
            size = size,
            publishedAt = publishedAt,
        )

        if (!isValidSha256Hex(sha256) || size <= 0L || !verifySignature(message, keyId, signature)) {
            emitFailure(activity, "prompt", "INVALID_SIGNATURE", "Refusing to prompt for unverified OTA release", releaseUuid)
            return mapOf(
                "prompted" to false,
                "verified" to false,
                "release_uuid" to releaseUuid,
                "release_version" to releaseVersion,
                "reason" to "signature verification failed",
            )
        }

        return presentPromptDialog(activity, parameters, parameters)
    }

    private fun presentPromptDialog(
        activity: FragmentActivity,
        release: Map<String, Any>,
        parameters: Map<String, Any>,
    ): Map<String, Any> {
        val releaseUuid = stringParam(release["release_uuid"]) ?: ""
        val releaseVersion = stringParam(release["release_version"]) ?: ""
        val title = stringParam(parameters["title"]) ?: "Update Available"
        val defaultMessage = if (releaseVersion.isEmpty()) {
            "A new update is ready to install."
        } else {
            "Version $releaseVersion is ready to install."
        }
        val message = stringParam(parameters["message"]) ?: defaultMessage
        val updateButton = stringParam(
            parameters["update_button"] ?: parameters["accept_label"] ?: parameters["confirm_label"],
        ) ?: "Update Now"
        val laterButton = stringParam(
            parameters["later_button"] ?: parameters["decline_label"] ?: parameters["cancel_label"],
        ) ?: "Later"
        val promptId = stringParam(parameters["id"]) ?: ""
        val autoDownload = parseBool(parameters["auto_download"], default = true)
        val autoApply = parseBool(parameters["auto_apply"], default = false)

        mainHandler.post {
            if (activity.isFinishing || activity.isDestroyed) {
                return@post
            }

            try {
                AlertDialog.Builder(activity)
                    .setTitle(title)
                    .setMessage(message)
                    .setCancelable(false)
                    .setNegativeButton(laterButton) { dialog, _ ->
                        dialog.dismiss()
                        dispatchEvent(
                            activity,
                            EVENT_PROMPT_ANSWERED,
                            JSONObject().apply {
                                put("accepted", false)
                                put("action", "later")
                                put("releaseUuid", releaseUuid)
                                put("releaseVersion", releaseVersion)
                                put("id", promptId)
                            },
                        )
                    }
                    .setPositiveButton(updateButton) { dialog, _ ->
                        dialog.dismiss()
                        dispatchEvent(
                            activity,
                            EVENT_PROMPT_ANSWERED,
                            JSONObject().apply {
                                put("accepted", true)
                                put("action", "update")
                                put("releaseUuid", releaseUuid)
                                put("releaseVersion", releaseVersion)
                                put("id", promptId)
                            },
                        )

                        if (autoDownload) {
                            val startGeneration = rollbackGeneration
                            workerExecutor.execute {
                                val downloadResult = performDownload(activity, parameters, startGeneration)
                                if (autoApply && parseBool(downloadResult["downloaded"], default = false)) {
                                    performApply(activity, parameters)
                                }
                            }
                        }
                    }
                    .show()
            } catch (e: Exception) {
                Log.e(TAG, "Failed to display OTA update dialog: ${e.message}", e)
                emitFailure(activity, "prompt", "DIALOG_ERROR", e.message ?: "Failed to display dialog", releaseUuid)
            }
        }

        return mapOf(
            "prompted" to true,
            "release_uuid" to releaseUuid,
            "release_version" to releaseVersion,
        )
    }

    private fun performSilent(activity: FragmentActivity, parameters: Map<String, Any>): Map<String, Any> {
        val startGeneration = rollbackGeneration
        val checkResult = performCheck(activity, parameters)
        if (!parseBool(checkResult["available"], default = false)) {
            return checkResult
        }

        val downloadParams = LinkedHashMap<String, Any>(parameters)
        downloadParams.putAll(checkResult)

        val downloadResult = performDownload(activity, downloadParams, startGeneration)
        if (!parseBool(downloadResult["downloaded"], default = false)) {
            return downloadResult
        }

        if (parseBool(parameters["auto_apply"], default = false)) {
            return performApply(activity, parameters)
        }

        return downloadResult
    }

    // MARK: - Pre-Boot Verification & Crash-Loop Helpers

    private fun verifyPendingArchiveBeforeBoot(context: Context, updatesDir: File): String? {
        if (isDebugBundle(context) || isShellBundleUpgradePending(context)) {
            return null
        }

        val pendingZip = File(updatesDir, "pending.zip")
        val pendingJson = readJsonFile(File(updatesDir, "pending.json")) ?: return null

        val releaseUuid = optCleanString(pendingJson, "release_uuid")
        val fingerprint = optCleanString(pendingJson, "shell_fingerprint")
        val sha256 = optCleanString(pendingJson, "sha256").lowercase(Locale.ROOT)
        val expectedSize = longParam(pendingJson.opt("size")) ?: 0L
        val publishedAt = optCleanString(pendingJson, "published_at")
        val keyId = optCleanString(pendingJson, "key_id")
        val signature = optCleanString(pendingJson, "signature")

        if (releaseUuid.isEmpty() ||
            fingerprint.isEmpty() ||
            !isValidSha256Hex(sha256) ||
            expectedSize <= 0L ||
            publishedAt.isEmpty() ||
            keyId.isEmpty() ||
            signature.isEmpty()
        ) {
            return null
        }

        val publishedInstant = parseIso8601(publishedAt) ?: return null

        if (isBlockedRelease(context, releaseUuid)) {
            return null
        }

        val bundleMeta = readBundleMetaJson(context)
        val expectedFingerprint = COMPILED_SHELL_FINGERPRINT.trim().ifEmpty {
            bundleMeta?.let { optCleanString(it, "shell_fingerprint") } ?: ""
        }
        if (expectedFingerprint.isNotEmpty() && fingerprint != expectedFingerprint) {
            return null
        }

        val expectedShellBuiltAt = COMPILED_SHELL_BUILT_AT.trim().ifEmpty {
            bundleMeta?.let { optCleanString(it, "shell_built_at") } ?: ""
        }
        if (expectedShellBuiltAt.isNotEmpty()) {
            val shellBuiltInstant = parseIso8601(expectedShellBuiltAt) ?: return null
            if (!publishedInstant.isAfter(shellBuiltInstant)) {
                return null
            }
        }

        val project = optCleanString(pendingJson, "project").ifEmpty { optCleanString(pendingJson, "project_uuid") }
        val arc = optCleanString(pendingJson, "arc").ifEmpty { "production" }
        val algorithm = optAnyString(pendingJson, "fingerprint_algorithm").ifEmpty { "1" }

        val digestResult = try {
            hashAndMeasureFile(pendingZip, expectedSize)
        } catch (_: Exception) {
            return null
        }

        if (digestResult.size != expectedSize || digestResult.sha256 != sha256) {
            return null
        }

        val canonicalMessage = canonicalSignedMessage(
            project = project,
            arc = arc,
            fingerprint = fingerprint,
            algorithm = algorithm,
            releaseUuid = releaseUuid,
            sha256 = digestResult.sha256,
            size = digestResult.size,
            publishedAt = publishedAt,
        )

        if (!verifySignature(canonicalMessage, keyId, signature)) {
            return null
        }

        return releaseUuid
    }

    private fun isShellBundleUpgradePending(context: Context): Boolean {
        val bundledId = bundledShellVersionId(context) ?: return false
        val versionFile = File(laravelDir(context), ".version")
        if (!versionFile.isFile) return false
        val installed = runCatching { versionFile.readText(Charsets.UTF_8).trim() }.getOrDefault("")
        if (installed.isEmpty()) return false
        return installed != bundledId
    }

    private fun bundledShellVersionId(context: Context): String? {
        val bundleMeta = readBundleMetaJson(context) ?: return null
        val version = optCleanString(bundleMeta, "version")
        if (version.isEmpty()) return null
        if (version.equals("DEBUG", ignoreCase = true)) {
            return "DEBUG"
        }
        val versionCode = optAnyString(bundleMeta, "version_code").ifEmpty { "0" }
        return "${version}b${versionCode}"
    }

    private fun performPreBootRollbackCleanup(context: Context) {
        val updatesDir = updatesDir(context)
        val laravelDir = laravelDir(context)

        File(updatesDir, "pending.zip").delete()
        File(updatesDir, "pending.json").delete()
        cleanupTempFiles(updatesDir)

        if (laravelDir.isDirectory) {
            try {
                File(laravelDir, ".version").writeText(ROLLBACK_VERSION, Charsets.UTF_8)
                File(laravelDir, ".ota_applied").delete()
                File(laravelDir, "ota.json").delete()
            } catch (e: Exception) {
                Log.e(TAG, "Failed to complete pre-boot rollback cleanup: ${e.message}", e)
            }
        }
    }

    private fun otaPrefs(context: Context) =
        context.applicationContext.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)

    private fun markBootHealthy(context: Context) {
        otaPrefs(context).edit()
            .putInt(KEY_FAILED_BOOT_COUNT, 0)
            .commit()
    }

    private fun resetBootHealthTracking(context: Context) {
        otaPrefs(context).edit()
            .putString(KEY_BOOT_RELEASE_UUID, "")
            .putInt(KEY_FAILED_BOOT_COUNT, 0)
            .commit()
    }

    private fun blockedReleases(context: Context): MutableList<String> {
        val raw = otaPrefs(context).getString(KEY_BLOCKED_RELEASES, null) ?: return mutableListOf()
        return try {
            val array = JSONArray(raw)
            val list = ArrayList<String>(array.length())
            for (i in 0 until array.length()) {
                val entry = array.optString(i, "").trim()
                if (entry.isNotEmpty()) {
                    list.add(entry)
                }
            }
            list
        } catch (_: Exception) {
            mutableListOf()
        }
    }

    private fun isBlockedRelease(context: Context, releaseUuid: String): Boolean {
        if (releaseUuid.isEmpty()) return false
        return blockedReleases(context).contains(releaseUuid)
    }

    private fun addBlockedRelease(context: Context, releaseUuid: String) {
        val trimmed = releaseUuid.trim()
        if (trimmed.isEmpty()) return

        val list = blockedReleases(context)
        if (!list.contains(trimmed)) {
            list.add(trimmed)
            val trimmedList = if (list.size > MAX_BLOCKED_RELEASES) {
                list.subList(list.size - MAX_BLOCKED_RELEASES, list.size)
            } else {
                list
            }
            otaPrefs(context).edit()
                .putString(KEY_BLOCKED_RELEASES, JSONArray(trimmedList).toString())
                .commit()
        }
    }

    private fun removeBlockedRelease(context: Context, releaseUuid: String) {
        val list = blockedReleases(context)
        if (list.remove(releaseUuid)) {
            otaPrefs(context).edit()
                .putString(KEY_BLOCKED_RELEASES, JSONArray(list).toString())
                .commit()
        }
    }

    private fun claimProcessLaunchIfNeeded(parameters: Map<String, Any>): Boolean {
        if (!parseBool(parameters["once_per_process"], default = false)) {
            return true
        }
        return launchHandled.compareAndSet(false, true)
    }

    private fun cleanupTempFiles(dir: File) {
        if (!dir.isDirectory) return
        dir.listFiles()?.forEach { file ->
            if (file.isFile && file.name.endsWith(".tmp")) {
                file.delete()
            }
        }
    }

    // MARK: - Cryptography

    internal fun canonicalSignedMessage(
        project: String,
        arc: String,
        fingerprint: String,
        algorithm: String,
        releaseUuid: String,
        sha256: String,
        size: Long,
        publishedAt: String,
    ): String {
        return listOf(
            SIGNATURE_DOMAIN,
            project,
            arc,
            fingerprint,
            algorithm,
            releaseUuid,
            sha256.lowercase(Locale.ROOT),
            size.toString(),
            publishedAt,
        ).joinToString("\n")
    }

    internal fun verifySignature(message: String, keyId: String, signatureBase64: String): Boolean {
        val rawKey = TRUSTED_KEYS[keyId]?.trim()
        if (keyId.isEmpty() || rawKey.isNullOrEmpty() || signatureBase64.isBlank()) {
            return false
        }

        return try {
            val keyBytes = Base64.decode(rawKey, Base64.DEFAULT)
            val sigBytes = Base64.decode(signatureBase64.trim(), Base64.DEFAULT)
            val keySpec = X509EncodedKeySpec(keyBytes)
            val publicKey = KeyFactory.getInstance("EC").generatePublic(keySpec)
            val verifier = Signature.getInstance("SHA256withECDSA")
            verifier.initVerify(publicKey)
            verifier.update(message.toByteArray(Charsets.UTF_8))
            verifier.verify(sigBytes)
        } catch (e: Exception) {
            Log.w(TAG, "OTA signature verification error for key '$keyId': ${e.message}")
            false
        }
    }

    private fun hasTrustedKey(keyId: String): Boolean {
        return keyId.isNotEmpty() && !TRUSTED_KEYS[keyId].isNullOrBlank()
    }

    private fun hashAndMeasureFile(file: File, maxBytes: Long): FileDigestResult {
        val digest = MessageDigest.getInstance("SHA-256")
        var totalBytes = 0L
        val buffer = ByteArray(65_536)

        BufferedInputStream(FileInputStream(file)).use { input ->
            while (true) {
                val read = input.read(buffer)
                if (read == -1) break
                totalBytes += read.toLong()
                if (maxBytes > 0L && totalBytes > maxBytes) {
                    throw IllegalStateException("Archive exceeded declared size ($maxBytes bytes)")
                }
                digest.update(buffer, 0, read)
            }
        }

        val hex = digest.digest().joinToString("") { "%02x".format(it) }
        return FileDigestResult(totalBytes, hex)
    }

    private fun isValidSha256Hex(value: String): Boolean {
        if (value.length != 64) return false
        for (ch in value) {
            val isHex = (ch in '0'..'9') || (ch in 'a'..'f') || (ch in 'A'..'F')
            if (!isHex) return false
        }
        return true
    }

    // MARK: - URL, Network, File & Date Helpers

    private fun openValidatedConnection(
        initialUrl: URL,
        connectTimeoutMs: Int,
        readTimeoutMs: Int,
        headers: Map<String, String>,
        authToken: String?,
        authOriginUrl: URL?,
    ): HttpURLConnection {
        if (!isAllowedOtaUrl(initialUrl)) {
            throw SecurityException("Disallowed OTA URL (HTTPS required except loopback)")
        }

        var currentUrl = initialUrl
        var redirects = 0

        while (true) {
            val conn = (currentUrl.openConnection() as HttpURLConnection).apply {
                requestMethod = "GET"
                connectTimeout = connectTimeoutMs
                readTimeout = readTimeoutMs
                useCaches = false
                instanceFollowRedirects = false
                for ((headerKey, headerValue) in headers) {
                    setRequestProperty(headerKey, headerValue)
                }
                if (!authToken.isNullOrEmpty() && authOriginUrl != null && isSameOrigin(currentUrl, authOriginUrl)) {
                    setRequestProperty("Authorization", "Bearer $authToken")
                }
            }

            val statusCode = conn.responseCode
            val isRedirect = statusCode == HttpURLConnection.HTTP_MOVED_PERM ||
                statusCode == HttpURLConnection.HTTP_MOVED_TEMP ||
                statusCode == HttpURLConnection.HTTP_SEE_OTHER ||
                statusCode == 307 ||
                statusCode == 308

            if (isRedirect) {
                val location = conn.getHeaderField("Location")
                conn.disconnect()

                if (location.isNullOrBlank()) {
                    throw SecurityException("Redirect response missing Location header")
                }

                redirects += 1
                if (redirects > MAX_REDIRECTS) {
                    throw SecurityException("Too many redirects")
                }

                val nextUrl = URL(currentUrl, location)
                if (!isAllowedOtaUrl(nextUrl)) {
                    throw SecurityException("Redirect to insecure or disallowed URL")
                }

                currentUrl = nextUrl
                continue
            }

            if (!isAllowedOtaUrl(conn.url)) {
                conn.disconnect()
                throw SecurityException("Response resolved to an insecure or disallowed URL")
            }

            return conn
        }
    }

    private fun buildManifestUrl(
        endpoint: String,
        project: String,
        arc: String,
        fingerprint: String,
    ): String {
        val trimmed = endpoint.trim().trimEnd('/')
        if (!isAllowedOtaUrlString(trimmed)) {
            throw IllegalArgumentException("Invalid OTA endpoint URL (HTTPS required except loopback)")
        }

        if (trimmed.lowercase(Locale.ROOT).endsWith(".json")) {
            return trimmed
        }

        if (project.isEmpty() || arc.isEmpty() || fingerprint.isEmpty()) {
            throw IllegalArgumentException("project, arc, and fingerprint are required for non-.json endpoints")
        }

        val encodedProject = encodePathSegment(project)
        val encodedArc = encodePathSegment(arc)
        val encodedFingerprint = encodePathSegment(fingerprint)
        val resolved = "$trimmed/$encodedProject/$encodedArc/$encodedFingerprint/manifest.json"
        if (!isAllowedOtaUrlString(resolved)) {
            throw IllegalArgumentException("Failed to construct valid OTA manifest URL")
        }
        return resolved
    }

    private fun encodePathSegment(segment: String): String {
        val bytes = segment.toByteArray(Charsets.UTF_8)
        val sb = StringBuilder(bytes.size)
        for (b in bytes) {
            val code = b.toInt() and 0xFF
            val isUnreserved = (code in 0x30..0x39) ||
                (code in 0x41..0x5A) ||
                (code in 0x61..0x7A) ||
                code == 0x2D || code == 0x2E || code == 0x5F || code == 0x7E
            if (isUnreserved) {
                sb.append(code.toChar())
            } else {
                sb.append("%%%02X".format(code))
            }
        }
        return sb.toString()
    }

    private fun isAllowedOtaUrlString(raw: String): Boolean {
        return try {
            isAllowedOtaUrl(URL(raw))
        } catch (_: Exception) {
            false
        }
    }

    private fun isAllowedOtaUrl(url: URL): Boolean {
        val protocol = url.protocol?.lowercase(Locale.ROOT) ?: return false
        val rawHost = url.host?.trim() ?: return false
        if (rawHost.isEmpty()) return false

        val host = normalizeHost(rawHost)
        if (protocol == "https") {
            return true
        }
        if (protocol == "http") {
            return host == "localhost" || host == "127.0.0.1" || host == "::1"
        }
        return false
    }

    private fun isSameOrigin(a: URL, b: URL): Boolean {
        val protocolA = a.protocol?.lowercase(Locale.ROOT) ?: return false
        val protocolB = b.protocol?.lowercase(Locale.ROOT) ?: return false
        if (protocolA != protocolB) return false

        val hostA = a.host?.let { normalizeHost(it) } ?: return false
        val hostB = b.host?.let { normalizeHost(it) } ?: return false
        if (hostA != hostB) return false

        return effectivePort(a, protocolA) == effectivePort(b, protocolB)
    }

    private fun normalizeHost(host: String): String {
        val lowered = host.lowercase(Locale.ROOT)
        return if (lowered.startsWith("[") && lowered.endsWith("]") && lowered.length > 2) {
            lowered.substring(1, lowered.length - 1)
        } else {
            lowered
        }
    }

    private fun effectivePort(url: URL, protocol: String): Int {
        if (url.port != -1) return url.port
        return when (protocol) {
            "https" -> 443
            "http" -> 80
            else -> -1
        }
    }

    private fun checkReleaseMonotonicity(
        context: Context,
        releaseUuid: String,
        publishedAt: String,
        shellBuiltAt: String,
    ): MonotonicityResult {
        val publishedInstant = parseIso8601(publishedAt) ?: return MonotonicityResult.InvalidPublishedAt

        if (shellBuiltAt.isNotEmpty()) {
            val shellInstant = parseIso8601(shellBuiltAt) ?: return MonotonicityResult.InvalidShellBuiltAt
            if (!publishedInstant.isAfter(shellInstant)) {
                return MonotonicityResult.OlderThanShell
            }
        }

        val otaJson = readJsonFile(File(laravelDir(context), "ota.json"))
        val installedPublishedAt = otaJson?.let { optCleanString(it, "published_at") } ?: ""
        if (installedPublishedAt.isNotEmpty()) {
            val installedInstant = parseIso8601(installedPublishedAt)
                ?: return MonotonicityResult.InvalidInstalledTimestamp
            if (!publishedInstant.isAfter(installedInstant)) {
                return MonotonicityResult.OlderThanInstalled
            }
        }

        val pendingInstant = if (isPendingReleaseStaged(context, releaseUuid)) null else stagedReleaseInstant(context)
        if (pendingInstant != null && !publishedInstant.isAfter(pendingInstant)) {
            return MonotonicityResult.OlderThanPending
        }

        return MonotonicityResult.Valid(publishedInstant)
    }

    private fun parseIso8601(value: String): Instant? {
        val trimmed = value.trim()
        if (trimmed.isEmpty()) return null
        return try {
            OffsetDateTime.parse(trimmed).toInstant()
        } catch (_: Exception) {
            try {
                Instant.parse(trimmed)
            } catch (_: Exception) {
                null
            }
        }
    }

    private fun atomicReplace(source: File, target: File) {
        try {
            Files.move(
                source.toPath(),
                target.toPath(),
                StandardCopyOption.REPLACE_EXISTING,
                StandardCopyOption.ATOMIC_MOVE,
            )
        } catch (_: Exception) {
            Files.move(
                source.toPath(),
                target.toPath(),
                StandardCopyOption.REPLACE_EXISTING,
            )
        }
    }

    // MARK: - Storage & Environment Helpers

    private fun appStorageDir(context: Context): File =
        context.getDir("storage", Context.MODE_PRIVATE)

    private fun laravelDir(context: Context): File =
        File(appStorageDir(context), "laravel")

    private fun updatesDir(context: Context): File =
        File(appStorageDir(context), "updates")

    private fun isDebugBundle(context: Context): Boolean {
        val bundleMeta = readBundleMetaJson(context)
        val shellVersion = bundleMeta?.let { optCleanString(it, "version") }?.ifEmpty { null }
            ?: readEnvValue(context, "NATIVEPHP_APP_VERSION")
            ?: "DEBUG"
        return shellVersion.equals("DEBUG", ignoreCase = true)
    }

    private fun isPendingReleaseStaged(context: Context, releaseUuid: String): Boolean {
        if (releaseUuid.isEmpty()) return false
        val updates = updatesDir(context)
        val pendingZip = File(updates, "pending.zip")
        if (!pendingZip.isFile || pendingZip.length() <= 0L) return false
        val pendingJson = readJsonFile(File(updates, "pending.json")) ?: return false
        val pendingUuid = optCleanString(pendingJson, "release_uuid")
        return pendingUuid == releaseUuid
    }

    private fun stagedReleaseInstant(context: Context): Instant? {
        val updates = updatesDir(context)
        val pendingZip = File(updates, "pending.zip")
        if (!pendingZip.isFile || pendingZip.length() <= 0L) return null
        val pendingJson = readJsonFile(File(updates, "pending.json")) ?: return null
        return parseIso8601(optCleanString(pendingJson, "published_at"))
    }

    private fun currentHeldReleaseUuid(context: Context): String {
        val updates = updatesDir(context)
        val pendingZip = File(updates, "pending.zip")
        if (pendingZip.isFile && pendingZip.length() > 0L) {
            val pendingJson = readJsonFile(File(updates, "pending.json"))
            val pendingUuid = pendingJson?.let { optCleanString(it, "release_uuid") } ?: ""
            if (pendingUuid.isNotEmpty()) {
                return pendingUuid
            }
        }

        return currentActiveReleaseUuid(context)
    }

    private fun currentActiveReleaseUuid(context: Context): String {
        val laravel = laravelDir(context)
        val marker = File(laravel, ".ota_applied")
        if (marker.isFile) {
            val uuid = runCatching { marker.readText(Charsets.UTF_8).trim() }.getOrDefault("")
            if (uuid.isNotEmpty()) {
                return uuid
            }
        }

        val otaJson = readJsonFile(File(laravel, "ota.json"))
        return otaJson?.let { optCleanString(it, "release_uuid") } ?: ""
    }

    private fun readBundleMetaJson(context: Context): JSONObject? {
        return try {
            val text = context.assets.open("bundle_meta.json").bufferedReader(Charsets.UTF_8).use { it.readText() }
            JSONObject(text)
        } catch (_: Exception) {
            null
        }
    }

    private fun readJsonFile(file: File): JSONObject? {
        if (!file.isFile) return null
        return try {
            JSONObject(file.readText(Charsets.UTF_8))
        } catch (_: Exception) {
            null
        }
    }

    private fun readEnvValue(context: Context, key: String): String? {
        val envFile = File(laravelDir(context), ".env")
        if (!envFile.isFile) return null
        return try {
            val content = envFile.readText(Charsets.UTF_8)
            val pattern = Regex("(?m)^${Regex.escape(key)}=(.+)$")
            val match = pattern.find(content) ?: return null
            val cleaned = match.groupValues[1].trim().trim('"', '\'')
            cleaned.ifEmpty { null }
        } catch (_: Exception) {
            null
        }
    }

    /** An OTA payload can change PHP config and .env, but not the compiled identity, so the compiled one always wins. */
    private fun resolveShellFingerprint(context: Context, parameters: Map<String, Any>): String {
        return stringParam(COMPILED_SHELL_FINGERPRINT) ?: resolveSetting(
            context = context,
            parameters = parameters,
            key = "fingerprint",
            envKey = "NATIVEPHP_OTA_FINGERPRINT",
            bundleMetaKey = "shell_fingerprint",
        ) ?: ""
    }

    private fun resolveShellBuiltAt(context: Context, parameters: Map<String, Any>): String {
        return stringParam(COMPILED_SHELL_BUILT_AT) ?: resolveSetting(
            context = context,
            parameters = parameters,
            key = "shell_built_at",
            envKey = "NATIVEPHP_OTA_SHELL_BUILT_AT",
            bundleMetaKey = "shell_built_at",
        ) ?: ""
    }

    private fun resolveSetting(
        context: Context,
        parameters: Map<String, Any>,
        key: String,
        envKey: String,
        otaKey: String? = null,
        bundleMetaKey: String? = null,
    ): String? {
        stringParam(parameters[key])?.let { return it }

        if (bundleMetaKey != null) {
            val bundleMeta = readBundleMetaJson(context)
            val value = bundleMeta?.let { optAnyString(it, bundleMetaKey) }
            if (!value.isNullOrEmpty()) return value
        }

        if (otaKey != null) {
            val otaJson = readJsonFile(File(laravelDir(context), "ota.json"))
            val value = otaJson?.let { optAnyString(it, otaKey) }
            if (!value.isNullOrEmpty()) return value
        }

        return readEnvValue(context, envKey)
    }

    // MARK: - Process Restart & Event Dispatch

    private fun scheduleAppRestart(activity: FragmentActivity) {
        val appContext = activity.applicationContext
        val launchIntent = appContext.packageManager.getLaunchIntentForPackage(appContext.packageName) ?: return
        val component = launchIntent.component ?: return

        mainHandler.postDelayed({
            try {
                val restartIntent = Intent.makeRestartActivityTask(component)
                appContext.startActivity(restartIntent)
                Runtime.getRuntime().exit(0)
            } catch (e: Exception) {
                Log.e(TAG, "Failed to restart application for OTA update: ${e.message}", e)
            }
        }, RESTART_DELAY_MS)
    }

    private fun dispatchEvent(activity: FragmentActivity, eventName: String, payload: JSONObject) {
        mainHandler.post {
            if (activity.isFinishing || activity.isDestroyed) {
                return@post
            }
            try {
                NativeActionCoordinator.dispatchEvent(activity, eventName, payload.toString())
            } catch (e: Exception) {
                NativeLog.d(TAG) { "Skipped OTA event '$eventName' dispatch: ${e.message}" }
            }
        }
    }

    private fun emitFailure(
        activity: FragmentActivity,
        stage: String,
        code: String,
        message: String,
        releaseUuid: String = "",
    ) {
        Log.w(TAG, "OTA [$stage] $code: $message")
        dispatchEvent(
            activity,
            EVENT_UPDATE_FAILED,
            JSONObject().apply {
                put("stage", stage)
                put("code", code)
                put("message", message)
                put("releaseUuid", releaseUuid)
            },
        )
    }

    // MARK: - Parameter Coercion Helpers

    private fun optCleanString(obj: JSONObject, key: String): String {
        if (!obj.has(key) || obj.isNull(key)) return ""
        return obj.optString(key, "").trim()
    }

    private fun optAnyString(obj: JSONObject, key: String): String {
        if (!obj.has(key) || obj.isNull(key)) return ""
        return obj.opt(key)?.toString()?.trim() ?: ""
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

    private fun parseBool(raw: Any?, default: Boolean): Boolean {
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
}
