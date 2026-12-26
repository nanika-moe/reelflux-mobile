import Foundation

// MARK: - ReelfluxStreamServer Bridge Function Namespace

/// Bridge functions for the ReelFlux on-device `127.0.0.1` loopback stream server.
/// Namespace: "ReelfluxStreamServer.*"
enum StreamServerFunctions {

    private static let forbiddenHeaderNames: Set<String> = [
        "host",
        "connection",
        "content-length",
        "transfer-encoding",
        "range",
        "accept-encoding",
    ]

    // MARK: - ReelfluxStreamServer.PrepareStream

    /// Register a stream session on the local `127.0.0.1` loopback server.
    /// Parameters:
    ///   - url: string - Upstream http(s) stream URL
    ///   - mode: (optional) string - "hls" | "shortmax" | "dramabox"
    ///   - headers: (optional) map<string, string> or JSON string - Upstream HTTP headers
    ///   - dramaBox: (optional) map or JSON string - DramaBox MP4 decryption metadata
    /// Returns:
    ///   - url: string - Playable local loopback URL
    ///   - success: boolean
    class PrepareStream: BridgeFunction {
        func execute(parameters: [String: Any]) throws -> [String: Any] {
            guard let rawURL = (parameters["url"] as? String)?
                .trimmingCharacters(in: .whitespacesAndNewlines),
                  !rawURL.isEmpty,
                  let upstreamURL = URL(string: rawURL),
                  let scheme = upstreamURL.scheme?.lowercased(),
                  scheme == "http" || scheme == "https" else {
                throw BridgeError.invalidParameters("A valid http or https url is required")
            }

            let headers = StreamServerFunctions.parseHeaders(parameters["headers"])
            let dramaBox = StreamServerFunctions.parseDramaBox(parameters)

            let explicitMode = ReelfluxLocalStreamServer.StreamMode.parse(parameters["mode"] as? String)
            let resolvedMode: ReelfluxLocalStreamServer.StreamMode
            if let explicitMode {
                resolvedMode = explicitMode
            } else if dramaBox?.keyBase64 != nil {
                resolvedMode = .dramabox
            } else {
                resolvedMode = .hls
            }

            let propagateQuery = StreamServerFunctions.boolParam(
                parameters["propagateQuery"] ?? parameters["propagate_query"],
                default: false
            )
            let fullSegment = StreamServerFunctions.boolParam(
                parameters["fullSegment"] ?? parameters["full_segment"],
                default: false
            )
            let hlsKeyBase64 = (parameters["hlsKeyBase64"] as? String)
                ?? (parameters["hls_key_base64"] as? String)

            let options = ReelfluxLocalStreamServer.RegistrationOptions(
                mode: resolvedMode,
                headers: headers,
                propagateQuery: propagateQuery,
                hlsKeyBase64: hlsKeyBase64,
                fullSegment: fullSegment,
                dramaBox: dramaBox
            )

            guard let localURL = ReelfluxLocalStreamServer.shared.register(url: upstreamURL, options: options) else {
                throw BridgeError.executionFailed("Failed to start local stream loopback server")
            }

            return [
                "url": localURL.absoluteString,
                "success": true,
            ]
        }
    }

    // MARK: - ReelfluxStreamServer.ClearStreams

    /// Evict all registered sessions from the local `127.0.0.1` loopback server.
    /// Returns:
    ///   - success: boolean
    class ClearStreams: BridgeFunction {
        func execute(parameters: [String: Any]) throws -> [String: Any] {
            ReelfluxLocalStreamServer.shared.clearSessions()
            return ["success": true]
        }
    }

    // MARK: - Parameter Parsing Helpers

    static func parseHeaders(_ raw: Any?) -> [String: String] {
        if let dict = raw as? [String: String] {
            var out: [String: String] = [:]
            for (rawKey, rawValue) in dict.sorted(by: { $0.key < $1.key }) {
                guard let (key, value) = sanitizeHeader(name: rawKey, value: rawValue) else {
                    continue
                }
                replaceCaseInsensitive(&out, key: key, value: value)
            }
            return out
        }
        if let dict = raw as? [String: Any] {
            var out: [String: String] = [:]
            for (rawKey, rawValue) in dict.sorted(by: { $0.key < $1.key }) {
                guard !(rawValue is NSNull),
                      !(rawValue is [Any]),
                      !(rawValue is [String: Any]) else {
                    continue
                }
                let stringValue: String
                if let s = rawValue as? String {
                    stringValue = s
                } else {
                    stringValue = "\(rawValue)"
                }
                guard let (key, value) = sanitizeHeader(name: rawKey, value: stringValue) else {
                    continue
                }
                replaceCaseInsensitive(&out, key: key, value: value)
            }
            return out
        }
        if let json = raw as? String,
           !json.isEmpty,
           let data = json.data(using: .utf8),
           let obj = try? JSONSerialization.jsonObject(with: data) as? [String: Any] {
            return parseHeaders(obj)
        }
        return [:]
    }

    static func parseDramaBox(_ parameters: [String: Any]) -> ReelfluxLocalStreamServer.DramaBoxConfig? {
        let rawMeta = parameters["dramaBox"] ?? parameters["dramabox"] ?? parameters["drama_box"]
        let dict = parseDictionary(rawMeta)

        let totalSize = uint64Param(
            dict?["totalSize"] ?? dict?["total_size"] ?? parameters["totalSize"] ?? parameters["total_size"]
        )
        let moovStart = uint64Param(
            dict?["moovStart"] ?? dict?["moov_start"] ?? parameters["moovStart"] ?? parameters["moov_start"]
        )
        let moovEnd = uint64Param(
            dict?["moovEnd"] ?? dict?["moov_end"] ?? parameters["moovEnd"] ?? parameters["moov_end"]
        )
        let keyBase64 = stringParam(
            dict?["keyBase64"] ?? dict?["key_base64"] ?? parameters["keyBase64"] ?? parameters["key_base64"]
        )
        let samplesBase64 = stringParam(
            dict?["samplesBase64"] ?? dict?["samples_base64"] ?? parameters["samplesBase64"] ?? parameters["samples_base64"]
        )

        let rawSamples = dict?["samples"] ?? parameters["samples"]
        let samples = parseDramaBoxSamples(rawSamples)

        if dict == nil && keyBase64 == nil && samplesBase64 == nil && samples.isEmpty {
            return nil
        }

        return ReelfluxLocalStreamServer.DramaBoxConfig(
            totalSize: totalSize,
            moovStart: moovStart,
            moovEnd: moovEnd,
            keyBase64: keyBase64,
            samples: samples,
            samplesBase64: samplesBase64
        )
    }

    private static func parseDramaBoxSamples(_ raw: Any?) -> [ReelfluxLocalStreamServer.DramaBoxSample] {
        let items: [Any]
        if let array = raw as? [Any] {
            items = array
        } else if let json = raw as? String,
                  !json.isEmpty,
                  let data = json.data(using: .utf8),
                  let parsed = try? JSONSerialization.jsonObject(with: data) as? [Any] {
            items = parsed
        } else {
            return []
        }

        var result: [ReelfluxLocalStreamServer.DramaBoxSample] = []
        result.reserveCapacity(items.count)

        for item in items {
            guard let entry = item as? [String: Any],
                  let offset = uint64Param(entry["offset"]),
                  let size = uint64Param(entry["size"]) else {
                continue
            }
            let encrypted = boolParam(entry["encrypted"], default: true)
            result.append(
                ReelfluxLocalStreamServer.DramaBoxSample(
                    offset: offset,
                    size: size,
                    encrypted: encrypted
                )
            )
        }
        return result
    }

    private static func parseDictionary(_ raw: Any?) -> [String: Any]? {
        if let dict = raw as? [String: Any] {
            return dict
        }
        if let json = raw as? String,
           !json.isEmpty,
           let data = json.data(using: .utf8),
           let obj = try? JSONSerialization.jsonObject(with: data) as? [String: Any] {
            return obj
        }
        return nil
    }

    private static func stringParam(_ raw: Any?) -> String? {
        guard let str = raw as? String else { return nil }
        let trimmed = str.trimmingCharacters(in: .whitespacesAndNewlines)
        return trimmed.isEmpty ? nil : trimmed
    }

    private static func uint64Param(_ raw: Any?) -> UInt64? {
        if let u = raw as? UInt64 { return u }
        if let i = raw as? Int, i >= 0 { return UInt64(i) }
        if let i64 = raw as? Int64, i64 >= 0 { return UInt64(i64) }
        if let num = raw as? NSNumber {
            let value = num.int64Value
            return value >= 0 ? UInt64(value) : nil
        }
        if let s = raw as? String {
            return UInt64(s.trimmingCharacters(in: .whitespacesAndNewlines))
        }
        return nil
    }

    static func boolParam(_ value: Any?, default defaultValue: Bool) -> Bool {
        if let b = value as? Bool { return b }
        if let n = value as? NSNumber { return n.boolValue }
        if let s = value as? String {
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

    private static func replaceCaseInsensitive(_ dict: inout [String: String], key: String, value: String) {
        if let existing = dict.keys.first(where: { $0.caseInsensitiveCompare(key) == .orderedSame }),
           existing != key {
            dict.removeValue(forKey: existing)
        }
        dict[key] = value
    }

    private static func sanitizeHeader(name rawName: String, value rawValue: String) -> (String, String)? {
        let name = trimHTTPWhitespace(rawName)
        guard isValidHeaderName(name),
              !forbiddenHeaderNames.contains(name.lowercased()) else {
            return nil
        }

        let value = trimHTTPWhitespace(rawValue)
        for scalar in value.unicodeScalars {
            let v = scalar.value
            if v == 0x09 { continue }
            if v < 0x20 || v >= 0x7F {
                return nil
            }
        }

        return (name, value)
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
}
