import CryptoKit
import Foundation
import UIKit

// MARK: - NativePHP Mobile OTA Bridge Functions

/// Self-hosted S3/R2 signed over-the-air (OTA) update bridge functions.
/// Namespace: "Ota.*"
enum OtaFunctions {

    // BEGIN_TRUSTED_OTA_KEYS
    static let trustedKeys: [String: String] = [
        "reelflux-1": "MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAE7jIergPoYTakyOfHRn5mzFadqlE7O/XrznDVhOWraU/Z/X6n6HJm5D3aVCkQc6P3T2QRkZMqpzgF8ftqRCRPlQ==",
    ]
    // END_TRUSTED_OTA_KEYS

    // BEGIN_COMPILED_SHELL_IDENTITY
    private static let compiledShellFingerprint = ""
    private static let compiledShellBuiltAt = ""
    // END_COMPILED_SHELL_IDENTITY

    private static let manifestSchema = "nativephp-s3-ota-v1"
    private static let signatureDomain = "nativephp-ota-release-v2"
    private static let checkTimeoutSeconds: TimeInterval = 15
    private static let downloadRequestTimeoutSeconds: TimeInterval = 60
    private static let downloadResourceTimeoutSeconds: TimeInterval = 300
    private static let downloadSemaphoreTimeoutSeconds: TimeInterval = 305
    private static let maxFailedBoots = 3
    private static let maxBlockedReleases = 100

    private static let bootReleaseUuidKey = "ota_boot_release_uuid"
    private static let failedBootCountKey = "ota_failed_boot_count"
    private static let blockedReleasesKey = "ota_blocked_releases"

    private static let backgroundQueue = DispatchQueue(label: "com.nativephp.mobile-ota.worker", qos: .utility)

    /// Serializes downloads with each other. Held for a whole transfer, so a rollback must never take it.
    private static let downloadLock = NSLock()

    /// Guards the rollback state below, the promotion of a verified download, and the rollback file changes.
    private static let stateLock = NSLock()
    private static var rollbackGeneration = 0
    private static var rollbackRestartPending = false
    private static var activeDownloadTask: URLSessionDownloadTask?

    private static let launchLock = NSLock()
    private static let initLock = NSLock()
    private static var launchHandled = false
    private static var initializedThisProcess = false

    private enum EventName {
        static let updateAvailable = "Nativephp\\MobileOta\\Events\\UpdateAvailable"
        static let updateDownloaded = "Nativephp\\MobileOta\\Events\\UpdateDownloaded"
        static let updateApplied = "Nativephp\\MobileOta\\Events\\UpdateApplied"
        static let updateFailed = "Nativephp\\MobileOta\\Events\\UpdateFailed"
        static let rolledBack = "Nativephp\\MobileOta\\Events\\RolledBack"
        static let updatePromptAnswered = "Nativephp\\MobileOta\\Events\\UpdatePromptAnswered"
    }

    private enum MonotonicityResult {
        case valid(Date)
        case invalidPublishedAt
        case invalidShellBuiltAt
        case olderThanShell
        case invalidInstalledTimestamp
        case olderThanInstalled
        case olderThanPending
    }

    // MARK: - Pre-Boot Initialization (init_function)

    /// Runs from PluginBridgeFunctionRegistration during app startup BEFORE AppUpdateManager extracts pending.zip.
    static func initialize() {
        initLock.lock()
        if initializedThisProcess {
            initLock.unlock()
            return
        }
        initializedThisProcess = true
        initLock.unlock()

        let updatesURL = updatesDirectoryURL()
        cleanupTempFiles(in: updatesURL)

        let pendingZipURL = updatesURL.appendingPathComponent("pending.zip")
        let pendingJsonURL = updatesURL.appendingPathComponent("pending.json")
        var validPendingReleaseUuid = ""

        if FileManager.default.fileExists(atPath: pendingZipURL.path) {
            if let verifiedUuid = verifyPendingArchiveBeforeBoot(updatesURL: updatesURL) {
                validPendingReleaseUuid = verifiedUuid
            } else {
                NativeLog.error("OTA pre-boot check evicted invalid or stale pending.zip")
                try? FileManager.default.removeItem(at: pendingZipURL)
                try? FileManager.default.removeItem(at: pendingJsonURL)
            }
        } else if FileManager.default.fileExists(atPath: pendingJsonURL.path) {
            try? FileManager.default.removeItem(at: pendingJsonURL)
        }

        if isDebugBundle() || isShellBundleUpgradePending() {
            resetBootHealthTracking()
            return
        }

        let candidateUuid = !validPendingReleaseUuid.isEmpty
            ? validPendingReleaseUuid
            : currentActiveReleaseUuid()

        guard !candidateUuid.isEmpty else {
            return
        }

        let defaults = UserDefaults.standard
        let previousUuid = defaults.string(forKey: bootReleaseUuidKey) ?? ""
        let previousCount = previousUuid == candidateUuid ? defaults.integer(forKey: failedBootCountKey) : 0

        if previousCount >= maxFailedBoots {
            NativeLog.error("OTA release \(candidateUuid) failed \(maxFailedBoots) consecutive boots; rolling back to bundled shell")
            addBlockedRelease(candidateUuid)
            resetBootHealthTracking()
            performPreBootRollbackCleanup()
        } else if ProcessInfo.processInfo.environment["ActivePrewarm"] != "1" {
            // iOS can prewarm the process and never show the app, so a prewarm says nothing about boot health.
            defaults.set(candidateUuid, forKey: bootReleaseUuidKey)
            defaults.set(previousCount + 1, forKey: failedBootCountKey)
        }
    }

    // MARK: - Ota.Check

    class Check: BridgeFunction {
        func execute(parameters: [String: Any]) throws -> [String: Any] {
            guard OtaFunctions.claimProcessLaunchIfNeeded(parameters) else {
                return [
                    "available": false,
                    "up_to_date": true,
                    "skipped": true,
                    "reason": "already handled in this process",
                ]
            }
            return OtaFunctions.performCheck(parameters: parameters)
        }
    }

    // MARK: - Ota.Download

    class Download: BridgeFunction {
        func execute(parameters: [String: Any]) throws -> [String: Any] {
            let runAsync = OtaFunctions.boolParam(parameters["async"], default: false)

            if runAsync {
                let startGeneration = OtaFunctions.currentRollbackGeneration()
                OtaFunctions.backgroundQueue.async {
                    _ = OtaFunctions.performDownload(parameters: parameters, startGeneration: startGeneration)
                }

                return [
                    "started": true,
                    "downloaded": false,
                ]
            }

            return OtaFunctions.performDownload(parameters: parameters)
        }
    }

    // MARK: - Ota.Apply

    class Apply: BridgeFunction {
        func execute(parameters: [String: Any]) throws -> [String: Any] {
            return OtaFunctions.performApply(parameters: parameters)
        }
    }

    // MARK: - Ota.Rollback

    class Rollback: BridgeFunction {
        func execute(parameters: [String: Any]) throws -> [String: Any] {
            return OtaFunctions.performRollback(parameters: parameters)
        }
    }

    // MARK: - Ota.GetStatus

    class GetStatus: BridgeFunction {
        func execute(parameters: [String: Any]) throws -> [String: Any] {
            return OtaFunctions.buildStatus(parameters: parameters)
        }
    }

    // MARK: - Ota.Prompt

    class Prompt: BridgeFunction {
        func execute(parameters: [String: Any]) throws -> [String: Any] {
            guard OtaFunctions.claimProcessLaunchIfNeeded(parameters) else {
                return [
                    "started": false,
                    "prompted": false,
                    "skipped": true,
                    "reason": "already handled in this process",
                ]
            }

            let hasDirectRelease = OtaFunctions.stringParam(parameters["download_url"] ?? parameters["url"]) != nil
                && OtaFunctions.stringParam(parameters["release_uuid"]) != nil
                && OtaFunctions.stringParam(parameters["sha256"]) != nil
                && OtaFunctions.int64Param(parameters["size"]) != nil

            if hasDirectRelease {
                return OtaFunctions.promptForProvidedRelease(parameters: parameters)
            }

            let runAsync = OtaFunctions.boolParam(parameters["async"], default: true)

            if runAsync {
                OtaFunctions.backgroundQueue.async {
                    let checkResult = OtaFunctions.performCheck(parameters: parameters)
                    guard OtaFunctions.boolParam(checkResult["available"], default: false) else {
                        return
                    }
                    var merged = parameters
                    for (key, value) in checkResult where merged[key] == nil {
                        merged[key] = value
                    }
                    _ = OtaFunctions.presentPromptDialog(release: checkResult, parameters: merged)
                }

                return [
                    "started": true,
                    "prompted": false,
                ]
            }

            let checkResult = OtaFunctions.performCheck(parameters: parameters)
            guard OtaFunctions.boolParam(checkResult["available"], default: false) else {
                var result = checkResult
                result["prompted"] = false
                return result
            }

            var merged = parameters
            for (key, value) in checkResult where merged[key] == nil {
                merged[key] = value
            }

            return OtaFunctions.presentPromptDialog(release: checkResult, parameters: merged)
        }
    }

    // MARK: - Ota.Silent

    class Silent: BridgeFunction {
        func execute(parameters: [String: Any]) throws -> [String: Any] {
            guard OtaFunctions.claimProcessLaunchIfNeeded(parameters) else {
                return [
                    "started": false,
                    "skipped": true,
                    "reason": "already handled in this process",
                ]
            }

            let runAsync = OtaFunctions.boolParam(parameters["async"], default: true)

            if runAsync {
                OtaFunctions.backgroundQueue.async {
                    _ = OtaFunctions.performSilent(parameters: parameters)
                }

                return [
                    "started": true,
                ]
            }

            return OtaFunctions.performSilent(parameters: parameters)
        }
    }

    // MARK: - Core OTA Workflows

    private static func performCheck(parameters: [String: Any]) -> [String: Any] {
        if isDebugBundle() {
            return [
                "available": false,
                "up_to_date": true,
                "verified": false,
                "is_debug_bundle": true,
                "reason": "OTA updates are disabled on DEBUG builds",
            ]
        }

        guard let endpoint = resolveSetting(parameters, key: "endpoint", envKey: "NATIVEPHP_OTA_ENDPOINT"),
              !endpoint.isEmpty else {
            emitFailure(stage: "check", code: "MISSING_ENDPOINT", message: "OTA endpoint is not configured")
            return [
                "available": false,
                "up_to_date": false,
                "verified": false,
                "reason": "missing endpoint",
            ]
        }

        let requestedProject = resolveSetting(parameters, key: "project", envKey: "NATIVEPHP_OTA_PROJECT") ?? ""
        let requestedArc = resolveSetting(parameters, key: "arc", envKey: "NATIVEPHP_OTA_ARC") ?? "production"
        let requestedFingerprint = resolveShellFingerprint(parameters)
        if requestedFingerprint.isEmpty {
            emitFailure(stage: "check", code: "MISSING_FINGERPRINT", message: "Device shell fingerprint is missing or unconfigured")
            return [
                "available": false,
                "up_to_date": false,
                "verified": false,
                "reason": "missing shell fingerprint",
            ]
        }

        let requestedAlgorithm = resolveSetting(
            parameters,
            key: "algorithm",
            envKey: "NATIVEPHP_OTA_FINGERPRINT_ALGORITHM",
            otaKey: "fingerprint_algorithm"
        ) ?? "1"
        let token = resolveSetting(parameters, key: "token", envKey: "NATIVEPHP_OTA_TOKEN") ?? ""
        let heldRelease = stringParam(parameters["current_release"] ?? parameters["held_release"]) ?? currentHeldReleaseUuid()
        let shellBuiltAt = resolveShellBuiltAt(parameters)
        let ignoreBlocked = boolParam(parameters["ignore_blocked"], default: false)

        let manifestURL: URL
        switch buildManifestURL(endpoint: endpoint, project: requestedProject, arc: requestedArc, fingerprint: requestedFingerprint) {
        case .success(let url):
            manifestURL = url
        case .failure(let error):
            emitFailure(stage: "check", code: "INVALID_URL", message: error.localizedDescription)
            return [
                "available": false,
                "up_to_date": false,
                "verified": false,
                "reason": error.localizedDescription,
            ]
        }

        var request = URLRequest(url: manifestURL, cachePolicy: .reloadIgnoringLocalAndRemoteCacheData, timeoutInterval: checkTimeoutSeconds)
        request.httpMethod = "GET"
        request.setValue("application/json", forHTTPHeaderField: "Accept")
        request.setValue("no-cache", forHTTPHeaderField: "Cache-Control")
        if !token.isEmpty {
            request.setValue("Bearer \(token)", forHTTPHeaderField: "Authorization")
        }

        let redirectDelegate = OtaRedirectDelegate(initialOriginURL: manifestURL)
        let session = makeEphemeralSession(
            requestTimeout: checkTimeoutSeconds,
            resourceTimeout: checkTimeoutSeconds,
            delegate: redirectDelegate
        )
        defer { session.finishTasksAndInvalidate() }

        let semaphore = DispatchSemaphore(value: 0)
        var responseData: Data?
        var httpResponse: HTTPURLResponse?
        var networkError: Error?

        let task = session.dataTask(with: request) { data, response, error in
            responseData = data
            httpResponse = response as? HTTPURLResponse
            networkError = error
            semaphore.signal()
        }
        task.resume()

        if semaphore.wait(timeout: .now() + checkTimeoutSeconds + 5) == .timedOut {
            task.cancel()
            emitFailure(stage: "check", code: "TIMEOUT", message: "Manifest request timed out")
            return [
                "available": false,
                "up_to_date": false,
                "verified": false,
                "reason": "manifest request timed out",
            ]
        }

        if let blockedReason = redirectDelegate.blockedRedirectReason {
            emitFailure(stage: "check", code: "INVALID_URL", message: blockedReason)
            return [
                "available": false,
                "up_to_date": false,
                "verified": false,
                "reason": blockedReason,
            ]
        }

        if let networkError {
            emitFailure(stage: "check", code: "NETWORK_ERROR", message: networkError.localizedDescription)
            return [
                "available": false,
                "up_to_date": false,
                "verified": false,
                "reason": networkError.localizedDescription,
            ]
        }

        guard let response = httpResponse else {
            emitFailure(stage: "check", code: "INVALID_RESPONSE", message: "Missing HTTP response")
            return [
                "available": false,
                "up_to_date": false,
                "verified": false,
                "reason": "missing http response",
            ]
        }

        if let finalURL = response.url, !isAllowedOtaUrl(finalURL) {
            emitFailure(stage: "check", code: "INVALID_URL", message: "Manifest response came from an insecure or disallowed URL")
            return [
                "available": false,
                "up_to_date": false,
                "verified": false,
                "reason": "disallowed response url",
            ]
        }

        let statusCode = response.statusCode
        if statusCode == 404 {
            return [
                "available": false,
                "up_to_date": true,
                "verified": false,
                "reason": "no release manifest found",
            ]
        }

        guard statusCode == 200, let responseData else {
            let message = "Manifest request failed with HTTP \(statusCode)"
            emitFailure(stage: "check", code: "HTTP_ERROR", message: message)
            return [
                "available": false,
                "up_to_date": false,
                "verified": false,
                "reason": message,
            ]
        }

        guard let body = (try? JSONSerialization.jsonObject(with: responseData)) as? [String: Any] else {
            emitFailure(stage: "check", code: "INVALID_MANIFEST", message: "Manifest response is not valid JSON")
            return [
                "available": false,
                "up_to_date": false,
                "verified": false,
                "reason": "invalid manifest json",
            ]
        }

        if let schema = stringParam(body["schema"]), schema != manifestSchema {
            emitFailure(stage: "check", code: "UNSUPPORTED_SCHEMA", message: "Unsupported manifest schema: \(schema)")
            return [
                "available": false,
                "up_to_date": false,
                "verified": false,
                "reason": "unsupported manifest schema",
            ]
        }

        let manifestFingerprint = stringParam(body["shell_fingerprint"]) ?? ""
        if !manifestFingerprint.isEmpty && manifestFingerprint != requestedFingerprint {
            emitFailure(stage: "check", code: "FINGERPRINT_MISMATCH", message: "Manifest shell_fingerprint does not match device shell fingerprint")
            return [
                "available": false,
                "up_to_date": false,
                "verified": false,
                "reason": "fingerprint mismatch",
            ]
        }

        let manifestProject = stringParam(body["project"]) ?? ""
        if !manifestProject.isEmpty && !requestedProject.isEmpty && manifestProject != requestedProject {
            emitFailure(stage: "check", code: "PROJECT_MISMATCH", message: "Manifest project does not match requested project")
            return [
                "available": false,
                "up_to_date": false,
                "verified": false,
                "reason": "project mismatch",
            ]
        }

        let manifestArc = stringParam(body["arc"]) ?? ""
        if !manifestArc.isEmpty && !requestedArc.isEmpty && manifestArc != requestedArc {
            emitFailure(stage: "check", code: "ARC_MISMATCH", message: "Manifest arc does not match requested arc")
            return [
                "available": false,
                "up_to_date": false,
                "verified": false,
                "reason": "arc mismatch",
            ]
        }

        let effectiveProject = !requestedProject.isEmpty ? requestedProject : manifestProject
        let effectiveArc = !requestedArc.isEmpty ? requestedArc : manifestArc
        let effectiveFingerprint = requestedFingerprint
        let effectiveAlgorithm = stringParam(body["fingerprint_algorithm"]) ?? requestedAlgorithm

        let release = body["release"] as? [String: Any] ?? [:]
        let releaseUuid = stringParam(release["uuid"]) ?? ""
        let releaseVersion = stringParam(release["version"]) ?? ""
        let sha256 = (stringParam(release["sha256"]) ?? "").lowercased()
        let size = int64Param(release["size"]) ?? 0
        let commit = stringParam(release["commit"]) ?? ""
        let publishedAt = stringParam(release["published_at"]) ?? ""
        let keyId = stringParam(release["key_id"]) ?? ""
        let signature = stringParam(release["signature"]) ?? ""
        let downloadUrl = stringParam(body["download_url"]) ?? stringParam(release["download_url"]) ?? ""

        let explicitUpToDate = body["up_to_date"] != nil && boolParam(body["up_to_date"], default: false)
        if releaseUuid.isEmpty && sha256.isEmpty && size == 0 {
            return [
                "available": false,
                "up_to_date": true,
                "verified": false,
                "release_uuid": "",
                "release_version": "",
            ]
        }

        guard !publishedAt.isEmpty, parseIso8601(publishedAt) != nil else {
            emitFailure(
                stage: "check",
                code: "INVALID_TIMESTAMP",
                message: "Manifest release is missing a valid ISO-8601 published_at timestamp",
                releaseUuid: releaseUuid
            )
            return [
                "available": false,
                "up_to_date": false,
                "verified": false,
                "release_uuid": releaseUuid,
                "release_version": releaseVersion,
                "reason": "invalid published_at timestamp",
            ]
        }

        guard isValidSha256Hex(sha256), size > 0, !releaseUuid.isEmpty, !keyId.isEmpty, !signature.isEmpty else {
            emitFailure(
                stage: "check",
                code: "INVALID_SIGNATURE",
                message: "Manifest release is missing required cryptographic metadata",
                releaseUuid: releaseUuid
            )
            return [
                "available": false,
                "up_to_date": false,
                "verified": false,
                "release_uuid": releaseUuid,
                "release_version": releaseVersion,
                "reason": "missing release signature metadata",
            ]
        }

        let message = canonicalSignedMessage(
            project: effectiveProject,
            arc: effectiveArc,
            fingerprint: effectiveFingerprint,
            algorithm: effectiveAlgorithm,
            releaseUuid: releaseUuid,
            sha256: sha256,
            size: size,
            publishedAt: publishedAt
        )

        guard verifySignature(message: message, keyId: keyId, signatureBase64: signature) else {
            emitFailure(
                stage: "check",
                code: "INVALID_SIGNATURE",
                message: "Manifest ECDSA P-256 signature verification failed",
                releaseUuid: releaseUuid
            )
            return [
                "available": false,
                "up_to_date": false,
                "verified": false,
                "release_uuid": releaseUuid,
                "release_version": releaseVersion,
                "reason": "signature verification failed",
            ]
        }

        switch checkReleaseMonotonicity(releaseUuid: releaseUuid, publishedAt: publishedAt, shellBuiltAt: shellBuiltAt) {
        case .valid:
            break
        case .invalidPublishedAt:
            emitFailure(stage: "check", code: "INVALID_TIMESTAMP", message: "Manifest published_at is invalid", releaseUuid: releaseUuid)
            return [
                "available": false,
                "up_to_date": false,
                "verified": true,
                "release_uuid": releaseUuid,
                "release_version": releaseVersion,
                "reason": "invalid published_at timestamp",
            ]
        case .invalidShellBuiltAt:
            emitFailure(stage: "check", code: "INVALID_TIMESTAMP", message: "Configured shell_built_at is not valid ISO-8601", releaseUuid: releaseUuid)
            return [
                "available": false,
                "up_to_date": false,
                "verified": true,
                "release_uuid": releaseUuid,
                "release_version": releaseVersion,
                "reason": "invalid shell_built_at timestamp",
            ]
        case .olderThanShell:
            return [
                "available": false,
                "up_to_date": true,
                "verified": true,
                "release_uuid": releaseUuid,
                "release_version": releaseVersion,
                "reason": "release predates shell",
            ]
        case .invalidInstalledTimestamp:
            emitFailure(stage: "check", code: "INVALID_TIMESTAMP", message: "Installed OTA ota.json has an invalid published_at timestamp", releaseUuid: releaseUuid)
            return [
                "available": false,
                "up_to_date": false,
                "verified": true,
                "release_uuid": releaseUuid,
                "release_version": releaseVersion,
                "reason": "invalid installed published_at timestamp",
            ]
        case .olderThanInstalled:
            return [
                "available": false,
                "up_to_date": true,
                "verified": true,
                "release_uuid": releaseUuid,
                "release_version": releaseVersion,
                "reason": "release is not newer than installed update",
            ]
        case .olderThanPending:
            return [
                "available": false,
                "up_to_date": true,
                "verified": true,
                "code": "OLDER_THAN_PENDING",
                "release_uuid": releaseUuid,
                "release_version": releaseVersion,
                "reason": "release is not newer than staged update",
            ]
        }

        if isPendingReleaseStaged(releaseUuid: releaseUuid) {
            return [
                "available": false,
                "up_to_date": true,
                "pending": true,
                "verified": true,
                "release_uuid": releaseUuid,
                "release_version": releaseVersion,
                "reason": "update already staged",
            ]
        }

        if explicitUpToDate || (!heldRelease.isEmpty && releaseUuid == heldRelease) {
            return [
                "available": false,
                "up_to_date": true,
                "verified": true,
                "release_uuid": releaseUuid,
                "release_version": releaseVersion,
            ]
        }

        let blocked = isBlockedRelease(releaseUuid)
        if blocked && !ignoreBlocked {
            return [
                "available": false,
                "up_to_date": true,
                "verified": true,
                "blocked": true,
                "release_uuid": releaseUuid,
                "release_version": releaseVersion,
                "reason": "release was rolled back",
            ]
        }

        guard isAllowedOtaUrlString(downloadUrl) else {
            emitFailure(
                stage: "check",
                code: "INVALID_DOWNLOAD_URL",
                message: "Manifest download_url must be a valid HTTPS URL (or loopback HTTP)",
                releaseUuid: releaseUuid
            )
            return [
                "available": false,
                "up_to_date": false,
                "verified": true,
                "release_uuid": releaseUuid,
                "release_version": releaseVersion,
                "reason": "invalid download url",
            ]
        }

        dispatchEvent(EventName.updateAvailable, payload: [
            "releaseUuid": releaseUuid,
            "releaseVersion": releaseVersion,
            "downloadUrl": downloadUrl,
            "sha256": sha256,
            "size": size,
            "commit": commit,
            "publishedAt": publishedAt,
            "keyId": keyId,
            "signature": signature,
            "arc": effectiveArc,
            "project": effectiveProject,
            "fingerprint": effectiveFingerprint,
            "algorithm": effectiveAlgorithm,
        ])

        var result: [String: Any] = [
            "available": true,
            "up_to_date": false,
            "verified": true,
            "release_uuid": releaseUuid,
            "release_version": releaseVersion,
            "download_url": downloadUrl,
            "sha256": sha256,
            "size": size,
            "commit": commit,
            "published_at": publishedAt,
            "key_id": keyId,
            "signature": signature,
            "project": effectiveProject,
            "arc": effectiveArc,
            "fingerprint": effectiveFingerprint,
            "algorithm": effectiveAlgorithm,
        ]
        if blocked {
            result["blocked"] = true
        }
        return result
    }

    /// `startGeneration` is read before any queue or lock wait, so a rollback also cancels downloads that still wait.
    private static func performDownload(
        parameters: [String: Any],
        startGeneration: Int = currentRollbackGeneration()
    ) -> [String: Any] {
        downloadLock.lock()
        defer { downloadLock.unlock() }

        if isDebugBundle() {
            return [
                "downloaded": false,
                "verified": false,
                "is_debug_bundle": true,
                "reason": "OTA updates are disabled on DEBUG builds",
            ]
        }

        let downloadUrl = stringParam(parameters["download_url"] ?? parameters["url"]) ?? ""
        let releaseUuid = stringParam(parameters["release_uuid"]) ?? ""

        if currentRollbackGeneration() != startGeneration {
            return downloadCancelledByRollback(releaseUuid: releaseUuid)
        }

        if isRollbackRestartPending() {
            let reason = "restart required to complete rollback before installing new updates"
            emitFailure(stage: "download", code: "RESTART_REQUIRED", message: reason, releaseUuid: releaseUuid)
            return [
                "downloaded": false,
                "verified": false,
                "requires_restart": true,
                "code": "RESTART_REQUIRED",
                "reason": reason,
            ]
        }

        let releaseVersion = stringParam(parameters["release_version"]) ?? ""
        let expectedSha256 = (stringParam(parameters["sha256"]) ?? "").lowercased()
        let expectedSize = int64Param(parameters["size"]) ?? 0
        let commit = stringParam(parameters["commit"]) ?? ""
        let publishedAt = stringParam(parameters["published_at"]) ?? ""
        let keyId = stringParam(parameters["key_id"]) ?? ""
        let signature = stringParam(parameters["signature"]) ?? ""
        let endpoint = resolveSetting(parameters, key: "endpoint", envKey: "NATIVEPHP_OTA_ENDPOINT") ?? ""
        let project = resolveSetting(parameters, key: "project", envKey: "NATIVEPHP_OTA_PROJECT") ?? ""
        let arc = resolveSetting(parameters, key: "arc", envKey: "NATIVEPHP_OTA_ARC") ?? "production"
        let fingerprint = resolveShellFingerprint(parameters)
        let shellBuiltAt = resolveShellBuiltAt(parameters)
        let algorithm = resolveSetting(
            parameters,
            key: "algorithm",
            envKey: "NATIVEPHP_OTA_FINGERPRINT_ALGORITHM",
            otaKey: "fingerprint_algorithm"
        ) ?? "1"
        let token = resolveSetting(parameters, key: "token", envKey: "NATIVEPHP_OTA_TOKEN") ?? ""
        let ignoreBlocked = boolParam(parameters["ignore_blocked"], default: false)

        if fingerprint.isEmpty {
            emitFailure(stage: "download", code: "MISSING_FINGERPRINT", message: "Device shell fingerprint is missing or unconfigured", releaseUuid: releaseUuid)
            return [
                "downloaded": false,
                "verified": false,
                "reason": "missing shell fingerprint",
            ]
        }

        guard isAllowedOtaUrlString(downloadUrl), let url = URL(string: downloadUrl) else {
            emitFailure(stage: "download", code: "INVALID_URL", message: "A valid HTTPS download_url (or loopback HTTP) is required", releaseUuid: releaseUuid)
            return [
                "downloaded": false,
                "verified": false,
                "reason": "invalid download url",
            ]
        }

        guard !releaseUuid.isEmpty, isValidSha256Hex(expectedSha256), expectedSize > 0, !keyId.isEmpty, !signature.isEmpty else {
            emitFailure(stage: "download", code: "INVALID_PARAMETERS", message: "release_uuid, sha256, size, key_id, and signature are required", releaseUuid: releaseUuid)
            return [
                "downloaded": false,
                "verified": false,
                "reason": "missing required release parameters",
            ]
        }

        if isBlockedRelease(releaseUuid) && !ignoreBlocked {
            emitFailure(stage: "download", code: "RELEASE_BLOCKED", message: "Refusing to download a release that was rolled back", releaseUuid: releaseUuid)
            return [
                "downloaded": false,
                "verified": false,
                "blocked": true,
                "code": "RELEASE_BLOCKED",
                "reason": "release was rolled back",
            ]
        }

        switch checkReleaseMonotonicity(releaseUuid: releaseUuid, publishedAt: publishedAt, shellBuiltAt: shellBuiltAt) {
        case .valid:
            break
        case .invalidPublishedAt:
            emitFailure(stage: "download", code: "INVALID_TIMESTAMP", message: "A valid ISO-8601 published_at timestamp is required", releaseUuid: releaseUuid)
            return [
                "downloaded": false,
                "verified": false,
                "reason": "invalid published_at timestamp",
            ]
        case .invalidShellBuiltAt:
            emitFailure(stage: "download", code: "INVALID_TIMESTAMP", message: "Configured shell_built_at is not valid ISO-8601", releaseUuid: releaseUuid)
            return [
                "downloaded": false,
                "verified": false,
                "reason": "invalid shell_built_at timestamp",
            ]
        case .olderThanShell:
            emitFailure(stage: "download", code: "OLDER_THAN_SHELL", message: "Refusing to download release that predates current native shell", releaseUuid: releaseUuid)
            return [
                "downloaded": false,
                "verified": false,
                "reason": "release predates shell",
            ]
        case .invalidInstalledTimestamp:
            emitFailure(stage: "download", code: "INVALID_TIMESTAMP", message: "Installed OTA ota.json has an invalid published_at timestamp", releaseUuid: releaseUuid)
            return [
                "downloaded": false,
                "verified": false,
                "reason": "invalid installed published_at timestamp",
            ]
        case .olderThanInstalled:
            emitFailure(stage: "download", code: "OLDER_THAN_INSTALLED", message: "Refusing to download release that is not newer than installed update", releaseUuid: releaseUuid)
            return [
                "downloaded": false,
                "verified": false,
                "reason": "release is not newer than installed update",
            ]
        case .olderThanPending:
            emitFailure(stage: "download", code: "OLDER_THAN_PENDING", message: "Refusing to download release that is not newer than staged update", releaseUuid: releaseUuid)
            return [
                "downloaded": false,
                "verified": false,
                "code": "OLDER_THAN_PENDING",
                "reason": "release is not newer than staged update",
            ]
        }

        guard hasTrustedKey(keyId) else {
            emitFailure(stage: "download", code: "UNTRUSTED_KEY", message: "Unknown or unconfigured signing key_id: \(keyId)", releaseUuid: releaseUuid)
            return [
                "downloaded": false,
                "verified": false,
                "reason": "untrusted signing key",
            ]
        }

        let preflightMessage = canonicalSignedMessage(
            project: project,
            arc: arc,
            fingerprint: fingerprint,
            algorithm: algorithm,
            releaseUuid: releaseUuid,
            sha256: expectedSha256,
            size: expectedSize,
            publishedAt: publishedAt
        )
        guard verifySignature(message: preflightMessage, keyId: keyId, signatureBase64: signature) else {
            emitFailure(stage: "download", code: "INVALID_SIGNATURE", message: "Release ECDSA P-256 signature verification failed before download", releaseUuid: releaseUuid)
            return [
                "downloaded": false,
                "verified": false,
                "reason": "signature verification failed",
            ]
        }

        let updatesURL = updatesDirectoryURL()
        do {
            try FileManager.default.createDirectory(at: updatesURL, withIntermediateDirectories: true)
            excludeFromBackup(updatesURL)
        } catch {
            emitFailure(stage: "download", code: "STORAGE_ERROR", message: "Could not create updates directory: \(error.localizedDescription)", releaseUuid: releaseUuid)
            return [
                "downloaded": false,
                "verified": false,
                "reason": "could not create updates directory",
            ]
        }

        let tempZipURL = updatesURL.appendingPathComponent("pending-\(UUID().uuidString).zip.tmp")
        let pendingZipURL = updatesURL.appendingPathComponent("pending.zip")
        let pendingJsonURL = updatesURL.appendingPathComponent("pending.json")

        try? FileManager.default.removeItem(at: tempZipURL)

        var promoted = false
        defer {
            if !promoted {
                try? FileManager.default.removeItem(at: tempZipURL)
            }
        }

        var request = URLRequest(
            url: url,
            cachePolicy: .reloadIgnoringLocalAndRemoteCacheData,
            timeoutInterval: downloadRequestTimeoutSeconds
        )
        request.httpMethod = "GET"
        request.setValue("no-cache", forHTTPHeaderField: "Cache-Control")
        if !token.isEmpty,
           !endpoint.isEmpty,
           let endpointURL = URL(string: endpoint),
           isSameOrigin(url, endpointURL) {
            request.setValue("Bearer \(token)", forHTTPHeaderField: "Authorization")
        }

        let semaphore = DispatchSemaphore(value: 0)
        let downloadDelegate = OtaDownloadDelegate(
            initialOriginURL: url,
            destinationURL: tempZipURL,
            expectedSize: expectedSize,
            semaphore: semaphore
        )
        let session = makeEphemeralSession(
            requestTimeout: downloadRequestTimeoutSeconds,
            resourceTimeout: downloadResourceTimeoutSeconds,
            delegate: downloadDelegate
        )
        defer { session.finishTasksAndInvalidate() }

        let task = session.downloadTask(with: request)
        stateLock.lock()
        let cancelledBeforeStart = rollbackGeneration != startGeneration
        if !cancelledBeforeStart {
            activeDownloadTask = task
        }
        stateLock.unlock()

        if cancelledBeforeStart {
            task.cancel()
            return downloadCancelledByRollback(releaseUuid: releaseUuid)
        }

        task.resume()
        let waitResult = semaphore.wait(timeout: .now() + downloadSemaphoreTimeoutSeconds)

        stateLock.lock()
        activeDownloadTask = nil
        let cancelledInFlight = rollbackGeneration != startGeneration
        stateLock.unlock()

        if cancelledInFlight {
            return downloadCancelledByRollback(releaseUuid: releaseUuid)
        }

        if waitResult == .timedOut {
            task.cancel()
            emitFailure(stage: "download", code: "TIMEOUT", message: "OTA archive download timed out", releaseUuid: releaseUuid)
            return [
                "downloaded": false,
                "verified": false,
                "reason": "download timed out",
            ]
        }

        if let blockedReason = downloadDelegate.blockedRedirectReason {
            emitFailure(stage: "download", code: "INVALID_URL", message: blockedReason, releaseUuid: releaseUuid)
            return [
                "downloaded": false,
                "verified": false,
                "reason": blockedReason,
            ]
        }

        if let response = downloadDelegate.httpResponse, response.statusCode != 200 {
            let message = "Archive download failed with HTTP \(response.statusCode)"
            emitFailure(stage: "download", code: "HTTP_ERROR", message: message, releaseUuid: releaseUuid)
            return [
                "downloaded": false,
                "verified": false,
                "reason": message,
            ]
        }

        if let earlyAbort = downloadDelegate.earlyAbortError {
            emitFailure(stage: "download", code: "SIZE_MISMATCH", message: earlyAbort, releaseUuid: releaseUuid)
            return [
                "downloaded": false,
                "verified": false,
                "reason": "size mismatch",
            ]
        }

        if let networkError = downloadDelegate.networkError {
            emitFailure(stage: "download", code: "NETWORK_ERROR", message: networkError.localizedDescription, releaseUuid: releaseUuid)
            return [
                "downloaded": false,
                "verified": false,
                "reason": networkError.localizedDescription,
            ]
        }

        guard let response = downloadDelegate.httpResponse else {
            emitFailure(stage: "download", code: "HTTP_ERROR", message: "Archive download failed without an HTTP response", releaseUuid: releaseUuid)
            return [
                "downloaded": false,
                "verified": false,
                "reason": "missing http response",
            ]
        }

        if let finalURL = response.url, !isAllowedOtaUrl(finalURL) {
            emitFailure(stage: "download", code: "INVALID_URL", message: "Archive download resolved to an insecure or disallowed URL", releaseUuid: releaseUuid)
            return [
                "downloaded": false,
                "verified": false,
                "reason": "disallowed response url",
            ]
        }

        if response.expectedContentLength > 0 && response.expectedContentLength != expectedSize {
            let message = "Content-Length mismatch: expected \(expectedSize) bytes, got \(response.expectedContentLength)"
            emitFailure(stage: "download", code: "SIZE_MISMATCH", message: message, releaseUuid: releaseUuid)
            return [
                "downloaded": false,
                "verified": false,
                "reason": "size mismatch",
            ]
        }

        guard let verifiedSourceURL = downloadDelegate.downloadedLocation else {
            let message = "Archive download finished without a file"
            emitFailure(stage: "download", code: "STORAGE_ERROR", message: message, releaseUuid: releaseUuid)
            return [
                "downloaded": false,
                "verified": false,
                "reason": message,
            ]
        }

        let actualSize: Int64
        let actualSha256: String
        do {
            let digestResult = try hashAndMeasureFile(at: verifiedSourceURL, maxBytes: expectedSize)
            actualSize = digestResult.size
            actualSha256 = digestResult.sha256
        } catch {
            // A rollback removes the temporary file, which looks like a read error here.
            if currentRollbackGeneration() != startGeneration {
                return downloadCancelledByRollback(releaseUuid: releaseUuid)
            }
            emitFailure(stage: "download", code: "VERIFICATION_ERROR", message: error.localizedDescription, releaseUuid: releaseUuid)
            return [
                "downloaded": false,
                "verified": false,
                "reason": error.localizedDescription,
            ]
        }

        guard actualSize > 0, actualSize == expectedSize else {
            let message = "Downloaded size mismatch: expected \(expectedSize) bytes, got \(actualSize)"
            emitFailure(stage: "download", code: "SIZE_MISMATCH", message: message, releaseUuid: releaseUuid)
            return [
                "downloaded": false,
                "verified": false,
                "reason": "size mismatch",
            ]
        }

        guard actualSha256 == expectedSha256 else {
            let message = "Downloaded SHA-256 digest mismatch"
            emitFailure(stage: "download", code: "HASH_MISMATCH", message: message, releaseUuid: releaseUuid)
            return [
                "downloaded": false,
                "verified": false,
                "reason": "sha256 mismatch",
            ]
        }

        let canonicalMessage = canonicalSignedMessage(
            project: project,
            arc: arc,
            fingerprint: fingerprint,
            algorithm: algorithm,
            releaseUuid: releaseUuid,
            sha256: actualSha256,
            size: actualSize,
            publishedAt: publishedAt
        )

        guard verifySignature(message: canonicalMessage, keyId: keyId, signatureBase64: signature) else {
            emitFailure(stage: "download", code: "INVALID_SIGNATURE", message: "Downloaded payload ECDSA P-256 signature verification failed", releaseUuid: releaseUuid)
            return [
                "downloaded": false,
                "verified": false,
                "reason": "signature verification failed",
            ]
        }

        stateLock.lock()
        defer { stateLock.unlock() }

        if rollbackGeneration != startGeneration {
            return downloadCancelledByRollback(releaseUuid: releaseUuid)
        }

        do {
            try? FileManager.default.removeItem(at: pendingJsonURL)

            if FileManager.default.fileExists(atPath: pendingZipURL.path) {
                _ = try FileManager.default.replaceItemAt(pendingZipURL, withItemAt: tempZipURL)
            } else {
                try FileManager.default.moveItem(at: tempZipURL, to: pendingZipURL)
            }
            promoted = true
            excludeFromBackup(pendingZipURL)

            let pendingMetadata: [String: Any] = [
                "schema": manifestSchema,
                "project": project,
                "project_uuid": project,
                "arc": arc,
                "shell_fingerprint": fingerprint,
                "fingerprint_algorithm": algorithm,
                "release_uuid": releaseUuid,
                "release_version": releaseVersion,
                "sha256": actualSha256,
                "size": actualSize,
                "commit": commit,
                "published_at": publishedAt,
                "key_id": keyId,
                "signature": signature,
                "downloaded_at": iso8601Now(),
            ]

            do {
                let metadataData = try JSONSerialization.data(withJSONObject: pendingMetadata, options: [.prettyPrinted, .sortedKeys])
                try metadataData.write(to: pendingJsonURL, options: .atomic)
                excludeFromBackup(pendingJsonURL)
            } catch {
                try? FileManager.default.removeItem(at: pendingZipURL)
                try? FileManager.default.removeItem(at: pendingJsonURL)
                throw error
            }
        } catch {
            emitFailure(stage: "download", code: "STORAGE_ERROR", message: "Failed to stage pending update: \(error.localizedDescription)", releaseUuid: releaseUuid)
            return [
                "downloaded": false,
                "verified": false,
                "reason": "failed to stage pending update",
            ]
        }

        if ignoreBlocked {
            removeBlockedRelease(releaseUuid)
        }

        dispatchEvent(EventName.updateDownloaded, payload: [
            "releaseUuid": releaseUuid,
            "releaseVersion": releaseVersion,
            "sha256": actualSha256,
            "size": actualSize,
            "path": pendingZipURL.path,
        ])

        return [
            "downloaded": true,
            "verified": true,
            "release_uuid": releaseUuid,
            "release_version": releaseVersion,
            "sha256": actualSha256,
            "size": actualSize,
            "path": pendingZipURL.path,
        ]
    }

    private static func performApply(parameters: [String: Any]) -> [String: Any] {
        if isDebugBundle() {
            return [
                "applied": false,
                "staged": false,
                "requires_restart": false,
                "is_debug_bundle": true,
                "reason": "OTA updates are disabled on DEBUG builds",
            ]
        }

        let pendingZipURL = updatesDirectoryURL().appendingPathComponent("pending.zip")
        guard let attrs = try? FileManager.default.attributesOfItem(atPath: pendingZipURL.path),
              let fileSize = attrs[.size] as? NSNumber,
              fileSize.int64Value > 0 else {
            emitFailure(stage: "apply", code: "NO_PENDING_UPDATE", message: "No pending OTA archive found")
            return [
                "applied": false,
                "staged": false,
                "requires_restart": false,
                "reason": "no pending update",
            ]
        }

        let pendingMeta = readJsonFile(updatesDirectoryURL().appendingPathComponent("pending.json"))
        let releaseUuid = stringParam(pendingMeta?["release_uuid"]) ?? ""
        let releaseVersion = stringParam(pendingMeta?["release_version"]) ?? ""

        dispatchEvent(EventName.updateApplied, payload: [
            "releaseUuid": releaseUuid,
            "releaseVersion": releaseVersion,
            "requiresRestart": true,
        ])

        return [
            "applied": true,
            "staged": true,
            "requires_restart": true,
            "release_uuid": releaseUuid,
            "release_version": releaseVersion,
        ]
    }

    private static func currentRollbackGeneration() -> Int {
        stateLock.lock()
        defer { stateLock.unlock() }
        return rollbackGeneration
    }

    private static func isRollbackRestartPending() -> Bool {
        stateLock.lock()
        defer { stateLock.unlock() }
        return rollbackRestartPending
    }

    private static func downloadCancelledByRollback(releaseUuid: String) -> [String: Any] {
        let reason = "download cancelled by rollback"
        emitFailure(stage: "download", code: "CANCELLED_BY_ROLLBACK", message: reason, releaseUuid: releaseUuid)
        return [
            "downloaded": false,
            "verified": false,
            "code": "CANCELLED_BY_ROLLBACK",
            "reason": reason,
        ]
    }

    private static func performRollback(parameters: [String: Any]) -> [String: Any] {
        stateLock.lock()
        defer { stateLock.unlock() }

        rollbackGeneration += 1
        activeDownloadTask?.cancel()

        let updatesURL = updatesDirectoryURL()
        let appURL = appDirectoryURL()

        let previousReleaseUuid = currentActiveReleaseUuid()
        let pendingZipURL = updatesURL.appendingPathComponent("pending.zip")
        let pendingJsonURL = updatesURL.appendingPathComponent("pending.json")
        let pendingReleaseUuid = stringParam(readJsonFile(pendingJsonURL)?["release_uuid"]) ?? ""
        let hadPending = FileManager.default.fileExists(atPath: pendingZipURL.path)
            || FileManager.default.fileExists(atPath: pendingJsonURL.path)

        let backupDirs = ((try? FileManager.default.contentsOfDirectory(atPath: updatesURL.path)) ?? [])
            .filter { $0.hasPrefix("backup_") }

        let otaReleaseURL = appURL.appendingPathComponent(".ota_release")
        let otaJsonURL = appURL.appendingPathComponent("ota.json")
        let installedVersionURL = appURL.appendingPathComponent("installed.version")
        let hadActiveOta = !previousReleaseUuid.isEmpty
            || FileManager.default.fileExists(atPath: otaReleaseURL.path)

        if !hadPending && !hadActiveOta {
            return [
                "rolled_back": false,
                "previous_release_uuid": "",
                "restored_release_uuid": "",
                "requires_restart": false,
                "reason": "no ota update to roll back",
            ]
        }

        if hadActiveOta {
            if FileManager.default.fileExists(atPath: installedVersionURL.path) {
                do {
                    try FileManager.default.removeItem(at: installedVersionURL)
                } catch {
                    let message = "Failed to remove installed.version: \(error.localizedDescription)"
                    emitFailure(stage: "rollback", code: "STORAGE_ERROR", message: message, releaseUuid: previousReleaseUuid)
                    return [
                        "rolled_back": false,
                        "previous_release_uuid": previousReleaseUuid,
                        "restored_release_uuid": "",
                        "requires_restart": false,
                        "reason": message,
                    ]
                }
            }
            rollbackRestartPending = true
            try? FileManager.default.removeItem(at: otaReleaseURL)
            try? FileManager.default.removeItem(at: otaJsonURL)
        }

        try? FileManager.default.removeItem(at: pendingZipURL)
        try? FileManager.default.removeItem(at: pendingJsonURL)
        cleanupTempFiles(in: updatesURL)
        for backup in backupDirs {
            try? FileManager.default.removeItem(at: updatesURL.appendingPathComponent(backup))
        }

        if !previousReleaseUuid.isEmpty {
            addBlockedRelease(previousReleaseUuid)
        }
        if !pendingReleaseUuid.isEmpty {
            addBlockedRelease(pendingReleaseUuid)
        }
        resetBootHealthTracking()

        let rolledBackRelease = !previousReleaseUuid.isEmpty ? previousReleaseUuid : pendingReleaseUuid

        dispatchEvent(EventName.rolledBack, payload: [
            "previousReleaseUuid": rolledBackRelease,
            "restoredReleaseUuid": "",
            "requiresRestart": hadActiveOta,
        ])

        return [
            "rolled_back": true,
            "previous_release_uuid": rolledBackRelease,
            "restored_release_uuid": "",
            "requires_restart": hadActiveOta,
        ]
    }

    private static func buildStatus(parameters: [String: Any] = [:]) -> [String: Any] {
        if boolParam(parameters["mark_healthy"], default: false) {
            markBootHealthy()
        }

        let updatesURL = updatesDirectoryURL()
        let bundleMeta = readBundleMetaJson()
        let otaJson = readJsonFile(appDirectoryURL().appendingPathComponent("ota.json"))
        let pendingZipURL = updatesURL.appendingPathComponent("pending.zip")
        let pendingJson = readJsonFile(updatesURL.appendingPathComponent("pending.json"))

        let pendingFileSize: Int64 = {
            guard let attrs = try? FileManager.default.attributesOfItem(atPath: pendingZipURL.path),
                  let size = attrs[.size] as? NSNumber else {
                return 0
            }
            return size.int64Value
        }()
        let hasPendingUpdate = pendingFileSize > 0

        let shellVersion = stringParam(bundleMeta?["version"])
            ?? readEnvValue("NATIVEPHP_APP_VERSION")
            ?? "DEBUG"
        let shellVersionCode = stringifyValue(bundleMeta?["version_code"])
            ?? readEnvValue("NATIVEPHP_APP_VERSION_CODE")
            ?? "0"
        let shellBuiltAt = resolveShellBuiltAt([:])
        let shellCommit = stringParam(bundleMeta?["shell_commit"])
            ?? readEnvValue("NATIVEPHP_OTA_SHELL_COMMIT")
            ?? ""
        let shellFingerprint = resolveShellFingerprint([:])

        let currentReleaseUuid = currentActiveReleaseUuid()
        let currentReleaseVersion = stringParam(otaJson?["release_version"]) ?? ""
        let pendingReleaseUuid = hasPendingUpdate ? (stringParam(pendingJson?["release_uuid"]) ?? "") : ""
        let pendingReleaseVersion = hasPendingUpdate ? (stringParam(pendingJson?["release_version"]) ?? "") : ""
        let pendingSha256 = hasPendingUpdate ? (stringParam(pendingJson?["sha256"]) ?? "") : ""
        let pendingSize = hasPendingUpdate ? (int64Param(pendingJson?["size"]) ?? pendingFileSize) : 0

        let configuredKeyIds = trustedKeys
            .filter { !$0.value.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty }
            .map { $0.key }
            .sorted()

        return [
            "platform": "ios",
            "shell_version": shellVersion,
            "shell_version_code": shellVersionCode,
            "shell_built_at": shellBuiltAt,
            "shell_commit": shellCommit,
            "shell_fingerprint": shellFingerprint,
            "current_release_uuid": currentReleaseUuid,
            "current_release_version": currentReleaseVersion,
            "has_pending_update": hasPendingUpdate,
            "pending_release_uuid": pendingReleaseUuid,
            "pending_release_version": pendingReleaseVersion,
            "pending_sha256": pendingSha256,
            "pending_size": pendingSize,
            "can_rollback": !currentReleaseUuid.isEmpty || hasPendingUpdate,
            "trusted_key_ids": configuredKeyIds,
            "is_debug_bundle": shellVersion.caseInsensitiveCompare("DEBUG") == .orderedSame,
        ]
    }

    private static func promptForProvidedRelease(parameters: [String: Any]) -> [String: Any] {
        if isDebugBundle() {
            return [
                "prompted": false,
                "verified": false,
                "is_debug_bundle": true,
                "reason": "OTA updates are disabled on DEBUG builds",
            ]
        }

        let downloadUrl = stringParam(parameters["download_url"] ?? parameters["url"]) ?? ""
        let releaseUuid = stringParam(parameters["release_uuid"]) ?? ""
        let releaseVersion = stringParam(parameters["release_version"]) ?? ""
        let sha256 = (stringParam(parameters["sha256"]) ?? "").lowercased()
        let size = int64Param(parameters["size"]) ?? 0
        let publishedAt = stringParam(parameters["published_at"]) ?? ""
        let keyId = stringParam(parameters["key_id"]) ?? ""
        let signature = stringParam(parameters["signature"]) ?? ""
        let project = resolveSetting(parameters, key: "project", envKey: "NATIVEPHP_OTA_PROJECT") ?? ""
        let arc = resolveSetting(parameters, key: "arc", envKey: "NATIVEPHP_OTA_ARC") ?? "production"
        let fingerprint = resolveShellFingerprint(parameters)
        let shellBuiltAt = resolveShellBuiltAt(parameters)
        let algorithm = resolveSetting(
            parameters,
            key: "algorithm",
            envKey: "NATIVEPHP_OTA_FINGERPRINT_ALGORITHM",
            otaKey: "fingerprint_algorithm"
        ) ?? "1"

        if fingerprint.isEmpty {
            emitFailure(stage: "prompt", code: "MISSING_FINGERPRINT", message: "Device shell fingerprint is missing or unconfigured", releaseUuid: releaseUuid)
            return [
                "prompted": false,
                "verified": false,
                "release_uuid": releaseUuid,
                "release_version": releaseVersion,
                "reason": "missing shell fingerprint",
            ]
        }

        guard isAllowedOtaUrlString(downloadUrl) else {
            emitFailure(stage: "prompt", code: "INVALID_URL", message: "A valid HTTPS download_url (or loopback HTTP) is required", releaseUuid: releaseUuid)
            return [
                "prompted": false,
                "verified": false,
                "release_uuid": releaseUuid,
                "release_version": releaseVersion,
                "reason": "invalid download url",
            ]
        }

        if isBlockedRelease(releaseUuid) && !boolParam(parameters["ignore_blocked"], default: false) {
            emitFailure(stage: "prompt", code: "RELEASE_BLOCKED", message: "Refusing to prompt for a release that was rolled back", releaseUuid: releaseUuid)
            return [
                "prompted": false,
                "verified": false,
                "blocked": true,
                "code": "RELEASE_BLOCKED",
                "release_uuid": releaseUuid,
                "release_version": releaseVersion,
                "reason": "release was rolled back",
            ]
        }

        switch checkReleaseMonotonicity(releaseUuid: releaseUuid, publishedAt: publishedAt, shellBuiltAt: shellBuiltAt) {
        case .valid:
            break
        case .invalidPublishedAt:
            emitFailure(stage: "prompt", code: "INVALID_TIMESTAMP", message: "A valid ISO-8601 published_at timestamp is required", releaseUuid: releaseUuid)
            return [
                "prompted": false,
                "verified": false,
                "release_uuid": releaseUuid,
                "release_version": releaseVersion,
                "reason": "invalid published_at timestamp",
            ]
        case .invalidShellBuiltAt:
            emitFailure(stage: "prompt", code: "INVALID_TIMESTAMP", message: "Configured shell_built_at is not valid ISO-8601", releaseUuid: releaseUuid)
            return [
                "prompted": false,
                "verified": false,
                "release_uuid": releaseUuid,
                "release_version": releaseVersion,
                "reason": "invalid shell_built_at timestamp",
            ]
        case .olderThanShell:
            emitFailure(stage: "prompt", code: "OLDER_THAN_SHELL", message: "Refusing to prompt for release that predates current native shell", releaseUuid: releaseUuid)
            return [
                "prompted": false,
                "verified": false,
                "release_uuid": releaseUuid,
                "release_version": releaseVersion,
                "reason": "release predates shell",
            ]
        case .invalidInstalledTimestamp:
            emitFailure(stage: "prompt", code: "INVALID_TIMESTAMP", message: "Installed OTA ota.json has an invalid published_at timestamp", releaseUuid: releaseUuid)
            return [
                "prompted": false,
                "verified": false,
                "release_uuid": releaseUuid,
                "release_version": releaseVersion,
                "reason": "invalid installed published_at timestamp",
            ]
        case .olderThanInstalled:
            emitFailure(stage: "prompt", code: "OLDER_THAN_INSTALLED", message: "Refusing to prompt for release that is not newer than installed update", releaseUuid: releaseUuid)
            return [
                "prompted": false,
                "verified": false,
                "release_uuid": releaseUuid,
                "release_version": releaseVersion,
                "reason": "release is not newer than installed update",
            ]
        case .olderThanPending:
            emitFailure(stage: "prompt", code: "OLDER_THAN_PENDING", message: "Refusing to prompt for release that is not newer than staged update", releaseUuid: releaseUuid)
            return [
                "prompted": false,
                "verified": false,
                "code": "OLDER_THAN_PENDING",
                "release_uuid": releaseUuid,
                "release_version": releaseVersion,
                "reason": "release is not newer than staged update",
            ]
        }

        let message = canonicalSignedMessage(
            project: project,
            arc: arc,
            fingerprint: fingerprint,
            algorithm: algorithm,
            releaseUuid: releaseUuid,
            sha256: sha256,
            size: size,
            publishedAt: publishedAt
        )

        guard isValidSha256Hex(sha256), size > 0, verifySignature(message: message, keyId: keyId, signatureBase64: signature) else {
            emitFailure(stage: "prompt", code: "INVALID_SIGNATURE", message: "Refusing to prompt for unverified OTA release", releaseUuid: releaseUuid)
            return [
                "prompted": false,
                "verified": false,
                "release_uuid": releaseUuid,
                "release_version": releaseVersion,
                "reason": "signature verification failed",
            ]
        }

        return presentPromptDialog(release: parameters, parameters: parameters)
    }

    private static func presentPromptDialog(release: [String: Any], parameters: [String: Any]) -> [String: Any] {
        let releaseUuid = stringParam(release["release_uuid"]) ?? ""
        let releaseVersion = stringParam(release["release_version"]) ?? ""
        let title = stringParam(parameters["title"]) ?? "Update Available"
        let defaultMessage = releaseVersion.isEmpty
            ? "A new update is ready to install."
            : "Version \(releaseVersion) is ready to install."
        let message = stringParam(parameters["message"]) ?? defaultMessage
        let updateButton = stringParam(parameters["update_button"] ?? parameters["accept_label"] ?? parameters["confirm_label"]) ?? "Update Now"
        let laterButton = stringParam(parameters["later_button"] ?? parameters["decline_label"] ?? parameters["cancel_label"]) ?? "Later"
        let promptId = stringParam(parameters["id"]) ?? ""
        let autoDownload = boolParam(parameters["auto_download"], default: true)
        let autoApply = boolParam(parameters["auto_apply"], default: false)

        DispatchQueue.main.async {
            guard let presenter = topViewController() else {
                emitFailure(stage: "prompt", code: "NO_VIEW_CONTROLLER", message: "No active view controller available to present update prompt", releaseUuid: releaseUuid)
                return
            }

            let alert = UIAlertController(title: title, message: message, preferredStyle: .alert)

            alert.addAction(UIAlertAction(title: laterButton, style: .cancel) { _ in
                dispatchEvent(EventName.updatePromptAnswered, payload: [
                    "accepted": false,
                    "action": "later",
                    "releaseUuid": releaseUuid,
                    "releaseVersion": releaseVersion,
                    "id": promptId,
                ])
            })

            alert.addAction(UIAlertAction(title: updateButton, style: .default) { _ in
                dispatchEvent(EventName.updatePromptAnswered, payload: [
                    "accepted": true,
                    "action": "update",
                    "releaseUuid": releaseUuid,
                    "releaseVersion": releaseVersion,
                    "id": promptId,
                ])

                if autoDownload {
                    let startGeneration = currentRollbackGeneration()
                    backgroundQueue.async {
                        let downloadResult = performDownload(parameters: parameters, startGeneration: startGeneration)
                        if autoApply && boolParam(downloadResult["downloaded"], default: false) {
                            _ = performApply(parameters: parameters)
                        }
                    }
                }
            })

            presenter.present(alert, animated: true)
        }

        return [
            "prompted": true,
            "release_uuid": releaseUuid,
            "release_version": releaseVersion,
        ]
    }

    private static func performSilent(parameters: [String: Any]) -> [String: Any] {
        let startGeneration = currentRollbackGeneration()
        let checkResult = performCheck(parameters: parameters)
        guard boolParam(checkResult["available"], default: false) else {
            return checkResult
        }

        var downloadParams = parameters
        for (key, value) in checkResult {
            downloadParams[key] = value
        }

        let downloadResult = performDownload(parameters: downloadParams, startGeneration: startGeneration)
        guard boolParam(downloadResult["downloaded"], default: false) else {
            return downloadResult
        }

        if boolParam(parameters["auto_apply"], default: false) {
            return performApply(parameters: parameters)
        }

        return downloadResult
    }

    // MARK: - Pre-Boot Verification & Crash-Loop Helpers

    private static func verifyPendingArchiveBeforeBoot(updatesURL: URL) -> String? {
        guard !isDebugBundle(), !isShellBundleUpgradePending() else {
            return nil
        }

        let pendingZipURL = updatesURL.appendingPathComponent("pending.zip")
        let pendingJsonURL = updatesURL.appendingPathComponent("pending.json")

        guard let pendingJson = readJsonFile(pendingJsonURL),
              let releaseUuid = stringParam(pendingJson["release_uuid"]),
              let fingerprint = stringParam(pendingJson["shell_fingerprint"]),
              let sha256 = stringParam(pendingJson["sha256"])?.lowercased(),
              let expectedSize = int64Param(pendingJson["size"]),
              expectedSize > 0,
              isValidSha256Hex(sha256),
              let publishedAt = stringParam(pendingJson["published_at"]),
              let publishedDate = parseIso8601(publishedAt),
              let keyId = stringParam(pendingJson["key_id"]),
              let signature = stringParam(pendingJson["signature"]) else {
            return nil
        }

        if isBlockedRelease(releaseUuid) {
            return nil
        }

        let expectedFingerprint = stringParam(compiledShellFingerprint)
            ?? stringParam(readBundleMetaJson()?["shell_fingerprint"])
            ?? ""
        if !expectedFingerprint.isEmpty && fingerprint != expectedFingerprint {
            return nil
        }

        let expectedShellBuiltAt = stringParam(compiledShellBuiltAt)
            ?? stringParam(readBundleMetaJson()?["shell_built_at"])
            ?? ""
        if !expectedShellBuiltAt.isEmpty {
            guard let shellBuiltDate = parseIso8601(expectedShellBuiltAt),
                  publishedDate > shellBuiltDate else {
                return nil
            }
        }

        let project = stringParam(pendingJson["project"]) ?? stringParam(pendingJson["project_uuid"]) ?? ""
        let arc = stringParam(pendingJson["arc"]) ?? "production"
        let algorithm = stringifyValue(pendingJson["fingerprint_algorithm"]) ?? "1"

        guard let digest = try? hashAndMeasureFile(at: pendingZipURL, maxBytes: expectedSize),
              digest.size == expectedSize,
              digest.sha256 == sha256 else {
            return nil
        }

        let canonicalMessage = canonicalSignedMessage(
            project: project,
            arc: arc,
            fingerprint: fingerprint,
            algorithm: algorithm,
            releaseUuid: releaseUuid,
            sha256: digest.sha256,
            size: digest.size,
            publishedAt: publishedAt
        )

        guard verifySignature(message: canonicalMessage, keyId: keyId, signatureBase64: signature) else {
            return nil
        }

        return releaseUuid
    }

    private static func isShellBundleUpgradePending() -> Bool {
        guard let bundledId = bundledShellVersionId(), !bundledId.isEmpty else {
            return false
        }

        let installedURL = appDirectoryURL().appendingPathComponent("installed.version")
        guard let installed = try? String(contentsOf: installedURL, encoding: .utf8)
            .trimmingCharacters(in: .whitespacesAndNewlines),
              !installed.isEmpty else {
            return false
        }

        return installed != bundledId
    }

    private static func bundledShellVersionId() -> String? {
        guard let bundleMeta = readBundleMetaJson(),
              let version = stringParam(bundleMeta["version"]) else {
            return nil
        }
        if version.caseInsensitiveCompare("DEBUG") == .orderedSame {
            return "DEBUG"
        }
        // AppUpdateManager writes the build number as an integer, so "01" must compare as 1.
        let rawVersionCode = bundleMeta["version_code"]
        let versionCode = (rawVersionCode as? NSNumber)?.intValue ?? stringParam(rawVersionCode).flatMap { Int($0) } ?? 0
        return "\(version)b\(versionCode)"
    }

    private static func performPreBootRollbackCleanup() {
        let updatesURL = updatesDirectoryURL()
        let appURL = appDirectoryURL()

        try? FileManager.default.removeItem(at: updatesURL.appendingPathComponent("pending.zip"))
        try? FileManager.default.removeItem(at: updatesURL.appendingPathComponent("pending.json"))
        cleanupTempFiles(in: updatesURL)

        let backupDirs = ((try? FileManager.default.contentsOfDirectory(atPath: updatesURL.path)) ?? [])
            .filter { $0.hasPrefix("backup_") }
        for backup in backupDirs {
            try? FileManager.default.removeItem(at: updatesURL.appendingPathComponent(backup))
        }

        try? FileManager.default.removeItem(at: appURL.appendingPathComponent("installed.version"))
        try? FileManager.default.removeItem(at: appURL.appendingPathComponent("ota.json"))
        try? FileManager.default.removeItem(at: appURL.appendingPathComponent(".ota_release"))
    }

    private static func markBootHealthy() {
        UserDefaults.standard.set(0, forKey: failedBootCountKey)
    }

    private static func resetBootHealthTracking() {
        let defaults = UserDefaults.standard
        defaults.set("", forKey: bootReleaseUuidKey)
        defaults.set(0, forKey: failedBootCountKey)
    }

    private static func blockedReleases() -> [String] {
        return UserDefaults.standard.stringArray(forKey: blockedReleasesKey) ?? []
    }

    private static func isBlockedRelease(_ releaseUuid: String) -> Bool {
        guard !releaseUuid.isEmpty else { return false }
        return blockedReleases().contains(releaseUuid)
    }

    private static func addBlockedRelease(_ releaseUuid: String) {
        let trimmed = releaseUuid.trimmingCharacters(in: .whitespacesAndNewlines)
        guard !trimmed.isEmpty else { return }

        var list = blockedReleases()
        if !list.contains(trimmed) {
            list.append(trimmed)
            if list.count > maxBlockedReleases {
                list = Array(list.suffix(maxBlockedReleases))
            }
            UserDefaults.standard.set(list, forKey: blockedReleasesKey)
        }
    }

    private static func removeBlockedRelease(_ releaseUuid: String) {
        let list = blockedReleases()
        if list.contains(releaseUuid) {
            UserDefaults.standard.set(list.filter { $0 != releaseUuid }, forKey: blockedReleasesKey)
        }
    }

    private static func claimProcessLaunchIfNeeded(_ parameters: [String: Any]) -> Bool {
        guard boolParam(parameters["once_per_process"], default: false) else {
            return true
        }
        launchLock.lock()
        defer { launchLock.unlock() }
        if launchHandled {
            return false
        }
        launchHandled = true
        return true
    }

    private static func cleanupTempFiles(in directoryURL: URL) {
        guard let entries = try? FileManager.default.contentsOfDirectory(atPath: directoryURL.path) else {
            return
        }
        for name in entries where name.hasSuffix(".tmp") {
            try? FileManager.default.removeItem(at: directoryURL.appendingPathComponent(name))
        }
    }

    // MARK: - Cryptography

    static func canonicalSignedMessage(
        project: String,
        arc: String,
        fingerprint: String,
        algorithm: String,
        releaseUuid: String,
        sha256: String,
        size: Int64,
        publishedAt: String
    ) -> String {
        return [
            signatureDomain,
            project,
            arc,
            fingerprint,
            algorithm,
            releaseUuid,
            sha256.lowercased(),
            String(size),
            publishedAt,
        ].joined(separator: "\n")
    }

    static func verifySignature(message: String, keyId: String, signatureBase64: String) -> Bool {
        guard !keyId.isEmpty,
              let rawKey = trustedKeys[keyId]?.trimmingCharacters(in: .whitespacesAndNewlines),
              !rawKey.isEmpty,
              let keyData = Data(base64Encoded: rawKey, options: .ignoreUnknownCharacters),
              let sigData = Data(base64Encoded: signatureBase64.trimmingCharacters(in: .whitespacesAndNewlines), options: .ignoreUnknownCharacters) else {
            return false
        }

        do {
            let publicKey = try P256.Signing.PublicKey(derRepresentation: keyData)
            let signature = try P256.Signing.ECDSASignature(derRepresentation: sigData)
            return publicKey.isValidSignature(signature, for: Data(message.utf8))
        } catch {
            NativeLog.error("OTA signature verification error for key '\(keyId)': \(error)")
            return false
        }
    }

    private static func hasTrustedKey(_ keyId: String) -> Bool {
        guard !keyId.isEmpty,
              let rawKey = trustedKeys[keyId]?.trimmingCharacters(in: .whitespacesAndNewlines) else {
            return false
        }
        return !rawKey.isEmpty
    }

    private static func hashAndMeasureFile(at url: URL, maxBytes: Int64) throws -> (size: Int64, sha256: String) {
        let handle = try FileHandle(forReadingFrom: url)
        defer { try? handle.close() }

        var hasher = SHA256()
        var totalBytes: Int64 = 0
        let chunkSize = 65_536

        while true {
            let chunk: Data
            if #available(iOS 13.4, *) {
                chunk = try handle.read(upToCount: chunkSize) ?? Data()
            } else {
                chunk = handle.readData(ofLength: chunkSize)
            }

            if chunk.isEmpty {
                break
            }

            totalBytes += Int64(chunk.count)
            if maxBytes > 0 && totalBytes > maxBytes {
                throw NSError(
                    domain: "OtaFunctions",
                    code: 1001,
                    userInfo: [NSLocalizedDescriptionKey: "Downloaded archive exceeded declared size (\(maxBytes) bytes)"]
                )
            }

            hasher.update(data: chunk)
        }

        let digest = hasher.finalize()
        let hex = digest.map { String(format: "%02x", $0) }.joined()
        return (totalBytes, hex)
    }

    private static func isValidSha256Hex(_ value: String) -> Bool {
        guard value.count == 64 else { return false }
        for scalar in value.unicodeScalars {
            let v = scalar.value
            let isHex = (v >= 0x30 && v <= 0x39)
                || (v >= 0x61 && v <= 0x66)
                || (v >= 0x41 && v <= 0x46)
            if !isHex {
                return false
            }
        }
        return true
    }

    // MARK: - URL & Date Helpers

    private static func buildManifestURL(
        endpoint: String,
        project: String,
        arc: String,
        fingerprint: String
    ) -> Result<URL, Error> {
        let trimmed = endpoint.trimmingCharacters(in: .whitespacesAndNewlines).trimmingCharacters(in: CharacterSet(charactersIn: "/"))
        guard isAllowedOtaUrlString(trimmed) else {
            return .failure(NSError(domain: "OtaFunctions", code: 1002, userInfo: [NSLocalizedDescriptionKey: "Invalid OTA endpoint URL (HTTPS required except loopback)"]))
        }

        let resolved: String
        if trimmed.lowercased().hasSuffix(".json") {
            resolved = trimmed
        } else {
            guard !project.isEmpty, !arc.isEmpty, !fingerprint.isEmpty else {
                return .failure(NSError(
                    domain: "OtaFunctions",
                    code: 1003,
                    userInfo: [NSLocalizedDescriptionKey: "project, arc, and fingerprint are required for non-.json endpoints"]
                ))
            }
            let encodedProject = encodePathSegment(project)
            let encodedArc = encodePathSegment(arc)
            let encodedFingerprint = encodePathSegment(fingerprint)
            resolved = "\(trimmed)/\(encodedProject)/\(encodedArc)/\(encodedFingerprint)/manifest.json"
        }

        guard let url = URL(string: resolved), isAllowedOtaUrl(url) else {
            return .failure(NSError(domain: "OtaFunctions", code: 1004, userInfo: [NSLocalizedDescriptionKey: "Failed to construct valid OTA manifest URL"]))
        }

        return .success(url)
    }

    private static func encodePathSegment(_ segment: String) -> String {
        var allowed = CharacterSet()
        allowed.insert(charactersIn: "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~")
        return segment.addingPercentEncoding(withAllowedCharacters: allowed) ?? segment
    }

    private static func isAllowedOtaUrlString(_ raw: String) -> Bool {
        guard let url = URL(string: raw) else {
            return false
        }
        return isAllowedOtaUrl(url)
    }

    fileprivate static func isAllowedOtaUrl(_ url: URL) -> Bool {
        guard let scheme = url.scheme?.lowercased(),
              let rawHost = url.host?.lowercased(),
              !rawHost.isEmpty else {
            return false
        }

        let host = normalizeHost(rawHost)
        if scheme == "https" {
            return true
        }
        if scheme == "http" {
            return host == "localhost" || host == "127.0.0.1" || host == "::1"
        }
        return false
    }

    fileprivate static func isSameOrigin(_ a: URL, _ b: URL) -> Bool {
        guard let schemeA = a.scheme?.lowercased(),
              let schemeB = b.scheme?.lowercased(),
              schemeA == schemeB,
              let hostA = a.host?.lowercased(),
              let hostB = b.host?.lowercased(),
              normalizeHost(hostA) == normalizeHost(hostB) else {
            return false
        }

        let portA = effectivePort(for: a, scheme: schemeA)
        let portB = effectivePort(for: b, scheme: schemeB)
        return portA == portB
    }

    private static func normalizeHost(_ host: String) -> String {
        var normalized = host.lowercased()
        if normalized.hasPrefix("[") && normalized.hasSuffix("]") && normalized.count > 2 {
            normalized.removeFirst()
            normalized.removeLast()
        }
        return normalized
    }

    private static func effectivePort(for url: URL, scheme: String) -> Int? {
        if let port = url.port {
            return port
        }
        if scheme == "https" {
            return 443
        }
        if scheme == "http" {
            return 80
        }
        return nil
    }

    private static func checkReleaseMonotonicity(
        releaseUuid: String,
        publishedAt: String,
        shellBuiltAt: String
    ) -> MonotonicityResult {
        guard !publishedAt.isEmpty, let publishedDate = parseIso8601(publishedAt) else {
            return .invalidPublishedAt
        }

        if !shellBuiltAt.isEmpty {
            guard let shellDate = parseIso8601(shellBuiltAt) else {
                return .invalidShellBuiltAt
            }
            if publishedDate <= shellDate {
                return .olderThanShell
            }
        }

        if let otaJson = readJsonFile(appDirectoryURL().appendingPathComponent("ota.json")),
           let installedPublishedAt = stringParam(otaJson["published_at"]) {
            guard let installedDate = parseIso8601(installedPublishedAt) else {
                return .invalidInstalledTimestamp
            }
            if publishedDate <= installedDate {
                return .olderThanInstalled
            }
        }

        if !isPendingReleaseStaged(releaseUuid: releaseUuid),
           let pendingDate = stagedReleaseDate(),
           publishedDate <= pendingDate {
            return .olderThanPending
        }

        return .valid(publishedDate)
    }

    private static func parseIso8601(_ value: String) -> Date? {
        let trimmed = value.trimmingCharacters(in: .whitespacesAndNewlines)
        guard !trimmed.isEmpty else { return nil }

        let fractional = ISO8601DateFormatter()
        fractional.formatOptions = [.withInternetDateTime, .withFractionalSeconds]
        if let date = fractional.date(from: trimmed) {
            return date
        }

        let standard = ISO8601DateFormatter()
        standard.formatOptions = [.withInternetDateTime]
        return standard.date(from: trimmed)
    }

    private static func iso8601Now() -> String {
        let formatter = ISO8601DateFormatter()
        formatter.formatOptions = [.withInternetDateTime]
        return formatter.string(from: Date())
    }

    // MARK: - Storage & Environment Helpers

    private static func documentsURL() -> URL {
        return FileManager.default.urls(for: .documentDirectory, in: .userDomainMask).first!
    }

    private static func appDirectoryURL() -> URL {
        return documentsURL().appendingPathComponent("app")
    }

    private static func updatesDirectoryURL() -> URL {
        return documentsURL().appendingPathComponent("updates")
    }

    private static func excludeFromBackup(_ url: URL) {
        var target = url
        var values = URLResourceValues()
        values.isExcludedFromBackup = true
        try? target.setResourceValues(values)
    }

    private static func isDebugBundle() -> Bool {
        let bundleMeta = readBundleMetaJson()
        let shellVersion = stringParam(bundleMeta?["version"])
            ?? readEnvValue("NATIVEPHP_APP_VERSION")
            ?? "DEBUG"
        return shellVersion.caseInsensitiveCompare("DEBUG") == .orderedSame
    }

    private static func isPendingReleaseStaged(releaseUuid: String) -> Bool {
        guard !releaseUuid.isEmpty else { return false }
        let updatesURL = updatesDirectoryURL()
        let pendingZipURL = updatesURL.appendingPathComponent("pending.zip")
        guard let attrs = try? FileManager.default.attributesOfItem(atPath: pendingZipURL.path),
              let size = attrs[.size] as? NSNumber,
              size.int64Value > 0,
              let pendingJson = readJsonFile(updatesURL.appendingPathComponent("pending.json")),
              let pendingUuid = stringParam(pendingJson["release_uuid"]) else {
            return false
        }
        return pendingUuid == releaseUuid
    }

    private static func stagedReleaseDate() -> Date? {
        let updatesURL = updatesDirectoryURL()
        let pendingZipURL = updatesURL.appendingPathComponent("pending.zip")
        guard let attrs = try? FileManager.default.attributesOfItem(atPath: pendingZipURL.path),
              let size = attrs[.size] as? NSNumber,
              size.int64Value > 0,
              let pendingJson = readJsonFile(updatesURL.appendingPathComponent("pending.json")),
              let pendingPublishedAt = stringParam(pendingJson["published_at"]) else {
            return nil
        }
        return parseIso8601(pendingPublishedAt)
    }

    private static func currentHeldReleaseUuid() -> String {
        let updatesURL = updatesDirectoryURL()
        let pendingZipURL = updatesURL.appendingPathComponent("pending.zip")
        if let attrs = try? FileManager.default.attributesOfItem(atPath: pendingZipURL.path),
           let size = attrs[.size] as? NSNumber,
           size.int64Value > 0,
           let pendingJson = readJsonFile(updatesURL.appendingPathComponent("pending.json")),
           let pendingUuid = stringParam(pendingJson["release_uuid"]) {
            return pendingUuid
        }

        return currentActiveReleaseUuid()
    }

    private static func currentActiveReleaseUuid() -> String {
        let markerURL = appDirectoryURL().appendingPathComponent(".ota_release")
        if let content = try? String(contentsOf: markerURL, encoding: .utf8) {
            let trimmed = content.trimmingCharacters(in: .whitespacesAndNewlines)
            if !trimmed.isEmpty {
                return trimmed
            }
        }

        if let otaJson = readJsonFile(appDirectoryURL().appendingPathComponent("ota.json")),
           let uuid = stringParam(otaJson["release_uuid"]) {
            return uuid
        }

        return ""
    }

    private static func readBundleMetaJson() -> [String: Any]? {
        guard let path = Bundle.main.path(forResource: "bundle_meta", ofType: "json"),
              let data = FileManager.default.contents(atPath: path) else {
            return nil
        }
        return try? JSONSerialization.jsonObject(with: data) as? [String: Any]
    }

    private static func readJsonFile(_ url: URL) -> [String: Any]? {
        guard let data = try? Data(contentsOf: url) else {
            return nil
        }
        return try? JSONSerialization.jsonObject(with: data) as? [String: Any]
    }

    private static func readEnvValue(_ key: String) -> String? {
        let envPath = appDirectoryURL().appendingPathComponent(".env").path
        guard let content = try? String(contentsOfFile: envPath, encoding: .utf8) else {
            return nil
        }

        let pattern = "^\(NSRegularExpression.escapedPattern(for: key))=(.+)$"
        guard let regex = try? NSRegularExpression(pattern: pattern, options: [.anchorsMatchLines]) else {
            return nil
        }

        let range = NSRange(location: 0, length: content.utf16.count)
        guard let match = regex.firstMatch(in: content, range: range),
              let valueRange = Range(match.range(at: 1), in: content) else {
            return nil
        }

        let value = String(content[valueRange])
            .trimmingCharacters(in: .whitespacesAndNewlines)
            .trimmingCharacters(in: CharacterSet(charactersIn: "\"'"))
        return value.isEmpty ? nil : value
    }

    /// An OTA payload can change PHP config and .env, but not the compiled identity, so the compiled one always wins.
    private static func resolveShellFingerprint(_ parameters: [String: Any]) -> String {
        return stringParam(compiledShellFingerprint) ?? resolveSetting(
            parameters,
            key: "fingerprint",
            envKey: "NATIVEPHP_OTA_FINGERPRINT",
            bundleMetaKey: "shell_fingerprint"
        ) ?? ""
    }

    private static func resolveShellBuiltAt(_ parameters: [String: Any]) -> String {
        return stringParam(compiledShellBuiltAt) ?? resolveSetting(
            parameters,
            key: "shell_built_at",
            envKey: "NATIVEPHP_OTA_SHELL_BUILT_AT",
            bundleMetaKey: "shell_built_at"
        ) ?? ""
    }

    private static func resolveSetting(
        _ parameters: [String: Any],
        key: String,
        envKey: String,
        otaKey: String? = nil,
        bundleMetaKey: String? = nil
    ) -> String? {
        if let param = stringParam(parameters[key]) {
            return param
        }
        if let bundleMetaKey,
           let bundleMeta = readBundleMetaJson(),
           let metaValue = stringifyValue(bundleMeta[bundleMetaKey]) {
            return metaValue
        }
        if let otaKey,
           let otaJson = readJsonFile(appDirectoryURL().appendingPathComponent("ota.json")),
           let otaValue = stringifyValue(otaJson[otaKey]) {
            return otaValue
        }
        return readEnvValue(envKey)
    }

    // MARK: - Networking, UI & Events

    private static func makeEphemeralSession(
        requestTimeout: TimeInterval,
        resourceTimeout: TimeInterval,
        delegate: URLSessionDelegate? = nil
    ) -> URLSession {
        let config = URLSessionConfiguration.ephemeral
        config.timeoutIntervalForRequest = requestTimeout
        config.timeoutIntervalForResource = resourceTimeout
        config.requestCachePolicy = .reloadIgnoringLocalAndRemoteCacheData
        config.urlCache = nil
        return URLSession(configuration: config, delegate: delegate, delegateQueue: nil)
    }

    private static func dispatchEvent(_ eventName: String, payload: [String: Any?]) {
        DispatchQueue.main.async {
            LaravelBridge.shared.send?(eventName, payload)
        }
    }

    private static func emitFailure(stage: String, code: String, message: String, releaseUuid: String = "") {
        NativeLog.error("OTA [\(stage)] \(code): \(message)")
        dispatchEvent(EventName.updateFailed, payload: [
            "stage": stage,
            "code": code,
            "message": message,
            "releaseUuid": releaseUuid,
        ])
    }

    private static func topViewController() -> UIViewController? {
        guard let scene = UIApplication.shared.connectedScenes
            .compactMap({ $0 as? UIWindowScene })
            .first(where: { $0.activationState == .foregroundActive }),
              var top = scene.windows.first(where: { $0.isKeyWindow })?.rootViewController else {
            return nil
        }

        while let presented = top.presentedViewController {
            top = presented
        }

        return top
    }

    // MARK: - Parameter Coercion Helpers

    private static func stringParam(_ raw: Any?) -> String? {
        guard let str = raw as? String else { return nil }
        let trimmed = str.trimmingCharacters(in: .whitespacesAndNewlines)
        return trimmed.isEmpty ? nil : trimmed
    }

    private static func stringifyValue(_ raw: Any?) -> String? {
        if let str = stringParam(raw) {
            return str
        }
        if let number = raw as? NSNumber {
            let rendered = number.stringValue.trimmingCharacters(in: .whitespacesAndNewlines)
            return rendered.isEmpty ? nil : rendered
        }
        return nil
    }

    private static func int64Param(_ raw: Any?) -> Int64? {
        if let value = raw as? Int64 { return value }
        if let value = raw as? Int { return Int64(value) }
        if let number = raw as? NSNumber { return number.int64Value }
        if let str = raw as? String {
            return Int64(str.trimmingCharacters(in: .whitespacesAndNewlines))
        }
        return nil
    }

    private static func boolParam(_ raw: Any?, default defaultValue: Bool) -> Bool {
        if let b = raw as? Bool { return b }
        if let n = raw as? NSNumber { return n.boolValue }
        if let s = raw as? String {
            switch s.trimmingCharacters(in: .whitespacesAndNewlines).lowercased() {
            case "true", "1":
                return true
            case "false", "0":
                return false
            default:
                return defaultValue
            }
        }
        return defaultValue
    }
}

// MARK: - URLSession Delegates

private class OtaRedirectDelegate: NSObject, URLSessionTaskDelegate {
    private let initialOriginURL: URL
    private let maxRedirects = 5
    private var redirectCount = 0
    fileprivate var blockedRedirectReason: String?

    init(initialOriginURL: URL) {
        self.initialOriginURL = initialOriginURL
    }

    func urlSession(
        _ session: URLSession,
        task: URLSessionTask,
        willPerformHTTPRedirection response: HTTPURLResponse,
        newRequest request: URLRequest,
        completionHandler: @escaping (URLRequest?) -> Void
    ) {
        redirectCount += 1
        if redirectCount > maxRedirects {
            blockedRedirectReason = "too many redirects"
            completionHandler(nil)
            return
        }

        guard let targetURL = request.url, OtaFunctions.isAllowedOtaUrl(targetURL) else {
            blockedRedirectReason = "redirect to insecure or disallowed URL"
            completionHandler(nil)
            return
        }

        var sanitized = request
        if !OtaFunctions.isSameOrigin(initialOriginURL, targetURL) {
            sanitized.setValue(nil, forHTTPHeaderField: "Authorization")
        }
        completionHandler(sanitized)
    }
}

private final class OtaDownloadDelegate: OtaRedirectDelegate, URLSessionDownloadDelegate {
    private let destinationURL: URL
    private let expectedSize: Int64
    private let semaphore: DispatchSemaphore

    var httpResponse: HTTPURLResponse?
    var downloadedLocation: URL?
    var networkError: Error?
    var earlyAbortError: String?

    init(
        initialOriginURL: URL,
        destinationURL: URL,
        expectedSize: Int64,
        semaphore: DispatchSemaphore
    ) {
        self.destinationURL = destinationURL
        self.expectedSize = expectedSize
        self.semaphore = semaphore
        super.init(initialOriginURL: initialOriginURL)
    }

    func urlSession(
        _ session: URLSession,
        downloadTask: URLSessionDownloadTask,
        didWriteData bytesWritten: Int64,
        totalBytesWritten: Int64,
        totalBytesExpectedToWrite: Int64
    ) {
        // Stop reading an error page, and keep its status: its size says nothing about the archive.
        if let response = downloadTask.response as? HTTPURLResponse, response.statusCode != 200 {
            httpResponse = response
            downloadTask.cancel()
            return
        }

        if totalBytesExpectedToWrite > 0 && totalBytesExpectedToWrite != expectedSize {
            earlyAbortError = "Content-Length mismatch: expected \(expectedSize) bytes, server advertised \(totalBytesExpectedToWrite)"
            downloadTask.cancel()
            return
        }

        if expectedSize > 0 && totalBytesWritten > expectedSize {
            earlyAbortError = "Downloaded archive exceeded declared size (\(expectedSize) bytes)"
            downloadTask.cancel()
        }
    }

    func urlSession(
        _ session: URLSession,
        downloadTask: URLSessionDownloadTask,
        didFinishDownloadingTo location: URL
    ) {
        httpResponse = downloadTask.response as? HTTPURLResponse

        guard earlyAbortError == nil,
              blockedRedirectReason == nil,
              let response = httpResponse,
              response.statusCode == 200 else {
            return
        }

        if let finalURL = response.url, !OtaFunctions.isAllowedOtaUrl(finalURL) {
            blockedRedirectReason = "redirect to insecure or disallowed URL"
            return
        }

        if response.expectedContentLength > 0 && response.expectedContentLength != expectedSize {
            earlyAbortError = "Content-Length mismatch: expected \(expectedSize) bytes, server advertised \(response.expectedContentLength)"
            return
        }

        do {
            try? FileManager.default.removeItem(at: destinationURL)
            try FileManager.default.moveItem(at: location, to: destinationURL)
            downloadedLocation = destinationURL
        } catch {
            networkError = error
        }
    }

    func urlSession(
        _ session: URLSession,
        task: URLSessionTask,
        didCompleteWithError error: Error?
    ) {
        if httpResponse == nil {
            httpResponse = task.response as? HTTPURLResponse
        }
        if networkError == nil, let error {
            networkError = error
        }
        semaphore.signal()
    }
}
