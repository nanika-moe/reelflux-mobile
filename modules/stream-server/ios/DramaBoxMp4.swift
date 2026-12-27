import CommonCrypto
import CryptoKit
import Foundation

/// The layout and sample key of one DramaBox `*.encrypt.mp4` file.
///
/// The `moov` box is plain, but the whole 16-byte blocks of every sample are AES-128-ECB encrypted.
/// The sample key is wrapped in the `PrivateKeyUri` metadata item and opens with a per-host master
/// key. This is a port of reelflux/lib/dramabox.ts; keep the two in step with `DramaBoxMp4.kt`.
struct DramaBoxMp4 {
  struct ParseError: Error {
    let message: String
  }

  /// The encrypted part of one sample: its whole 16-byte blocks.
  struct Region {
    let offset: UInt64
    let length: UInt64
    var end: UInt64 { offset + length }
  }

  let size: UInt64
  let key: Data
  let regions: [Region]

  private static let headBytes: UInt64 = 64 * 1024
  private static let maxMoovBytes: UInt64 = 16 * 1024 * 1024
  private static let maxSamples = 4_000_000

  /// `fetch` reads an inclusive byte range and also returns the size of the whole file.
  static func load(
    masterKey: Data,
    fetch: (_ start: UInt64, _ end: UInt64) throws -> (data: Data, total: UInt64)
  ) throws -> DramaBoxMp4 {
    let (headData, size) = try fetch(0, headBytes - 1)
    let head = Bytes(headData)

    // moov normally follows ftyp; when mdat comes first, only box headers are read past it.
    var at: UInt64 = 0
    var moovSize: UInt64 = 0
    for _ in 0..<16 where at + 8 <= size {
      let header: Bytes
      let base: Int
      if at + 16 <= UInt64(head.count) {
        header = head
        base = Int(at)
      } else {
        header = Bytes(try fetch(at, min(at + 15, size - 1)).data)
        base = 0
      }
      guard let small = header.u32(base) else { break }
      let boxSize: UInt64
      switch small {
      case 0: boxSize = size - at
      case 1: boxSize = header.u64(base + 8) ?? 0
      default: boxSize = UInt64(small)
      }
      if header.type(base) == "moov" {
        moovSize = boxSize
        break
      }
      guard boxSize >= 8, boxSize <= size - at else { break }
      at += boxSize
    }
    guard moovSize >= 8, moovSize <= maxMoovBytes else { throw ParseError(message: "no moov box") }

    let moov: Bytes
    if at + moovSize <= UInt64(head.count) {
      moov = head.slice(Int(at), Int(at + moovSize))
    } else {
      moov = Bytes(try fetch(at, min(at + moovSize, size) - 1).data)
    }

    guard let wrapped = readPrivateKeyUri(moov) else {
      throw ParseError(message: "no PrivateKeyUri in moov")
    }
    return DramaBoxMp4(
      size: size,
      key: try unwrapSampleKey(wrapped, masterKey: masterKey),
      regions: encryptedRegions(moov)
    )
  }

  // MARK: - Decryption

  /// Widens an inclusive range so that it never cuts an encrypted block in half.
  func align(start: UInt64, end: UInt64) -> (start: UInt64, end: UInt64) {
    var alignedStart = start
    if let index = regionIndex(atOrBefore: start), start < regions[index].end {
      let region = regions[index]
      alignedStart = region.offset + ((start - region.offset) & ~15)
    }
    var alignedEnd = end
    if let index = regionIndex(atOrBefore: end), end < regions[index].end {
      let region = regions[index]
      alignedEnd = region.offset + ((end - region.offset) | 15)
    }
    return (alignedStart, alignedEnd)
  }

  /// Decrypts, in place, the encrypted blocks inside `buffer`, which holds the file from `start`.
  /// The range of `buffer` must come from `align`.
  func decrypt(_ buffer: inout Data, from start: UInt64) -> Bool {
    let end = start + UInt64(buffer.count)
    var cryptor: CCCryptorRef?
    let created = key.withUnsafeBytes {
      CCCryptorCreate(
        CCOperation(kCCDecrypt),
        CCAlgorithm(kCCAlgorithmAES),
        CCOptions(kCCOptionECBMode),
        $0.baseAddress,
        key.count,
        nil,
        &cryptor
      )
    }
    guard created == kCCSuccess, let cryptor else { return false }
    defer { CCCryptorRelease(cryptor) }

    return buffer.withUnsafeMutableBytes { raw in
      guard let base = raw.baseAddress else { return true }
      var index = regionIndex(atOrBefore: start) ?? 0
      while index < regions.count, regions[index].offset < end {
        let from = max(regions[index].offset, start)
        let to = min(regions[index].end, end)
        index += 1
        guard to > from else { continue }
        let span = base.advanced(by: Int(from - start))
        let length = Int(to - from)
        var moved = 0
        let status = CCCryptorUpdate(cryptor, span, length, span, length, &moved)
        guard status == kCCSuccess, moved == length else { return false }
      }
      return true
    }
  }

  private func regionIndex(atOrBefore position: UInt64) -> Int? {
    var low = 0
    var high = regions.count
    while low < high {
      let mid = (low + high) / 2
      if regions[mid].offset <= position {
        low = mid + 1
      } else {
        high = mid
      }
    }
    return low > 0 ? low - 1 : nil
  }

  // MARK: - Sample key

  private struct KeyEnvelope: Decodable {
    let ClientRand: String
    let ServerRand: String
    let PlainText: String
  }

  private static func unwrapSampleKey(_ wrapped: String, masterKey: Data) throws -> Data {
    let failure = ParseError(message: "malformed DramaBox key envelope")
    guard let json = cbcDecrypt(base64: wrapped, key: masterKey, iv: masterKey),
          let envelope = try? JSONDecoder().decode(KeyEnvelope.self, from: json) else {
      throw failure
    }
    let clientKey = md5Middle(Data(envelope.ClientRand.utf8))
    guard let serverRand = cbcDecrypt(base64: envelope.ServerRand, key: clientKey, iv: clientKey) else {
      throw failure
    }
    let sessionKey = md5Middle(Data(envelope.ClientRand.utf8) + serverRand)
    guard let keyText = cbcDecrypt(base64: envelope.PlainText, key: sessionKey, iv: clientKey),
          let key = Data(base64Encoded: keyText, options: .ignoreUnknownCharacters),
          key.count == kCCKeySizeAES128 else {
      throw failure
    }
    return key
  }

  /// Characters 8..<24 of the hexadecimal MD5, as ASCII bytes.
  private static func md5Middle(_ data: Data) -> Data {
    let hex = Insecure.MD5.hash(data: data).map { String(format: "%02x", $0) }.joined()
    return Data(hex.utf8.dropFirst(8).prefix(16))
  }

  private static func cbcDecrypt(base64: String, key: Data, iv: Data) -> Data? {
    guard key.count == kCCKeySizeAES128, iv.count == kCCBlockSizeAES128,
          let cipher = Data(base64Encoded: base64, options: .ignoreUnknownCharacters),
          !cipher.isEmpty else {
      return nil
    }
    var plain = Data(count: cipher.count + kCCBlockSizeAES128)
    let capacity = plain.count
    var moved = 0
    let status = plain.withUnsafeMutableBytes { out in
      cipher.withUnsafeBytes { input in
        key.withUnsafeBytes { keyBytes in
          iv.withUnsafeBytes { ivBytes in
            CCCrypt(
              CCOperation(kCCDecrypt),
              CCAlgorithm(kCCAlgorithmAES),
              CCOptions(kCCOptionPKCS7Padding),
              keyBytes.baseAddress,
              key.count,
              ivBytes.baseAddress,
              input.baseAddress,
              cipher.count,
              out.baseAddress,
              capacity,
              &moved
            )
          }
        }
      }
    }
    return status == kCCSuccess ? plain.prefix(moved) : nil
  }

  // MARK: - MP4 boxes

  /// Big-endian reads that return nil outside the buffer, because the file is not trusted.
  private struct Bytes {
    private let storage: [UInt8]

    init(_ data: Data) { storage = [UInt8](data) }
    private init(_ bytes: [UInt8]) { storage = bytes }

    var count: Int { storage.count }

    func slice(_ from: Int, _ to: Int) -> Bytes { Bytes(Array(storage[from..<to])) }

    func u32(_ at: Int) -> Int? {
      guard at >= 0, at <= storage.count - 4 else { return nil }
      return Int(storage[at]) << 24 | Int(storage[at + 1]) << 16 | Int(storage[at + 2]) << 8
        | Int(storage[at + 3])
    }

    func u64(_ at: Int) -> UInt64? {
      guard let high = u32(at), let low = u32(at + 4) else { return nil }
      return UInt64(high) << 32 | UInt64(low)
    }

    func text(_ from: Int, _ to: Int) -> String {
      guard from >= 0, from < to, to <= storage.count else { return "" }
      return String(decoding: storage[from..<to], as: UTF8.self)
    }

    func type(_ box: Int) -> String { text(box + 4, box + 8) }

    func index(of name: String, from: Int) -> Int? {
      let target = Array(name.utf8)
      guard from >= 0, storage.count >= target.count else { return nil }
      var at = from
      while at <= storage.count - target.count {
        if storage[at] == target[0], storage[at..<(at + target.count)].elementsEqual(target) {
          return at
        }
        at += 1
      }
      return nil
    }
  }

  private struct Box {
    let start: Int
    let end: Int
    var body: Int { start + 8 }
  }

  private static func children(_ bytes: Bytes, _ parent: Box, _ type: String) -> [Box] {
    var found: [Box] = []
    var at = parent.body
    while at + 8 <= parent.end, let size = bytes.u32(at), size >= 8 {
      if bytes.type(at) == type { found.append(Box(start: at, end: min(at + size, parent.end))) }
      at += size
    }
    return found
  }

  /// moov/udta/meta holds a `keys` box (names) and an `ilst` box whose items name them by index.
  private static func readPrivateKeyUri(_ moov: Bytes) -> String? {
    guard let keysType = moov.index(of: "keys", from: 4) else { return nil }
    let keysAt = keysType - 4
    guard let keysSize = moov.u32(keysAt), keysSize > 20, keysSize < 10_000,
          let nameCount = moov.u32(keysAt + 12) else {
      return nil
    }
    var names: [String] = []
    var at = keysAt + 16
    while names.count < nameCount, let size = moov.u32(at), size >= 8 {
      names.append(moov.text(at + 8, at + size))
      at += size
    }

    guard let ilstType = moov.index(of: "ilst", from: keysAt),
          let ilstSize = moov.u32(ilstType - 4) else {
      return nil
    }
    let ilstEnd = ilstType - 4 + ilstSize
    at = ilstType + 4
    while at + 8 < ilstEnd, let size = moov.u32(at), size >= 8,
          let keyIndex = moov.u32(at + 4), let dataSize = moov.u32(at + 8) {
      if moov.type(at + 8) == "data", dataSize > 16,
         keyIndex >= 1, keyIndex <= names.count, names[keyIndex - 1].contains("PrivateKeyUri") {
        return moov.text(at + 24, at + 8 + dataSize).trimmingCharacters(in: .whitespacesAndNewlines)
      }
      at += size
    }
    return nil
  }

  private static func encryptedRegions(_ moov: Bytes) -> [Region] {
    var regions: [Region] = []
    for trak in children(moov, Box(start: 0, end: moov.count), "trak") {
      guard let mdia = children(moov, trak, "mdia").first,
            let minf = children(moov, mdia, "minf").first,
            let stbl = children(moov, minf, "stbl").first else {
        continue
      }
      appendSamples(moov, stbl, to: &regions)
    }
    regions.sort { $0.offset < $1.offset }
    return regions
  }

  /// Each sample's file offset and size, from the stco/stsc/stsz tables of one track.
  private static func appendSamples(_ moov: Bytes, _ stbl: Box, to regions: inout [Region]) {
    let stco = children(moov, stbl, "stco").first
    guard let stsz = children(moov, stbl, "stsz").first,
          let stsc = children(moov, stbl, "stsc").first,
          let offsets = stco ?? children(moov, stbl, "co64").first,
          let fixedSize = moov.u32(stsz.body + 4),
          let sampleCount = moov.u32(stsz.body + 8),
          let chunkCount = moov.u32(offsets.body + 4),
          let runCount = moov.u32(stsc.body + 4),
          sampleCount <= maxSamples else {
      return
    }

    var sample = 0
    var run = 0
    var chunk = 0
    while chunk < chunkCount, sample < sampleCount {
      while run + 1 < runCount, let next = moov.u32(stsc.body + 8 + 12 * (run + 1)), chunk + 1 >= next {
        run += 1
      }
      let chunkOffset = stco != nil
        ? moov.u32(offsets.body + 8 + 4 * chunk).map(UInt64.init)
        : moov.u64(offsets.body + 8 + 8 * chunk)
      guard var offset = chunkOffset, offset < UInt64(Int64.max),
            let perChunk = moov.u32(stsc.body + 12 + 12 * run) else {
        return
      }
      var inChunk = 0
      while inChunk < perChunk, sample < sampleCount {
        guard let size = fixedSize != 0 ? fixedSize : moov.u32(stsz.body + 12 + 4 * sample) else { return }
        let length = UInt64(size) & ~15
        if length > 0 { regions.append(Region(offset: offset, length: length)) }
        offset += UInt64(size)
        sample += 1
        inChunk += 1
      }
      chunk += 1
    }
  }
}
