package moe.nanika.reelflux.streamserver

import java.io.IOException
import java.security.GeneralSecurityException
import java.security.MessageDigest
import java.util.Locale
import javax.crypto.Cipher
import javax.crypto.spec.IvParameterSpec
import javax.crypto.spec.SecretKeySpec

/**
 * The layout and sample key of one DramaBox `*.encrypt.mp4` file.
 *
 * The `moov` box is plain, but the whole 16-byte blocks of every sample are AES-128-ECB encrypted.
 * The sample key is wrapped in the `PrivateKeyUri` metadata item and opens with a per-host master
 * key. This is a port of reelflux/lib/dramabox.ts; keep the two in step with `DramaBoxMp4.swift`.
 *
 * [offsets] and [lengths] hold the encrypted part of each sample, sorted by offset.
 */
internal class DramaBoxMp4 private constructor(
  val size: Long,
  private val key: SecretKeySpec,
  private val offsets: LongArray,
  private val lengths: IntArray,
) {
  class Part(val data: ByteArray, val total: Long)

  /** Widens an inclusive range so that it never cuts an encrypted block in half. */
  fun align(start: Long, end: Long): LongRange {
    var alignedStart = start
    val first = regionAtOrBefore(start)
    if (first >= 0 && start < offsets[first] + lengths[first]) {
      alignedStart = offsets[first] + ((start - offsets[first]) and 15L.inv())
    }
    var alignedEnd = end
    val last = regionAtOrBefore(end)
    if (last >= 0 && end < offsets[last] + lengths[last]) {
      alignedEnd = offsets[last] + ((end - offsets[last]) or 15L)
    }
    return alignedStart..alignedEnd
  }

  /**
   * Decrypts, in place, the encrypted blocks inside [buffer], which holds the file from [start].
   * The range of [buffer] must come from [align].
   */
  fun decrypt(buffer: ByteArray, start: Long) {
    val end = start + buffer.size
    val cipher = Cipher.getInstance("AES/ECB/NoPadding")
    cipher.init(Cipher.DECRYPT_MODE, key)
    var index = maxOf(regionAtOrBefore(start), 0)
    while (index < offsets.size && offsets[index] < end) {
      val from = maxOf(offsets[index], start)
      val to = minOf(offsets[index] + lengths[index], end)
      index++
      if (to <= from) continue
      val at = (from - start).toInt()
      cipher.doFinal(buffer, at, (to - from).toInt(), buffer, at)
    }
  }

  private fun regionAtOrBefore(position: Long): Int {
    val found = offsets.binarySearch(position)
    return if (found >= 0) found else -found - 2
  }

  /** Big-endian reads that throw [IOException] outside the buffer, because the file is not trusted. */
  private class Bytes(private val data: ByteArray) {
    val size: Int get() = data.size

    fun u32(at: Int): Long {
      if (at < 0 || at > data.size - 4) throw IOException("DramaBox box table is cut short")
      return (data[at].toLong() and 0xFF shl 24) or
        (data[at + 1].toLong() and 0xFF shl 16) or
        (data[at + 2].toLong() and 0xFF shl 8) or
        (data[at + 3].toLong() and 0xFF)
    }

    fun u64(at: Int): Long = (u32(at) shl 32) or u32(at + 4)

    fun text(from: Int, to: Int): String =
      if (from < 0 || from >= to || to > data.size) "" else String(data, from, to - from, Charsets.UTF_8)

    fun type(box: Int): String = text(box + 4, box + 8)

    fun indexOf(name: String, from: Int): Int {
      val target = name.toByteArray(Charsets.US_ASCII)
      for (at in from..data.size - target.size) {
        if (target.indices.all { data[at + it] == target[it] }) return at
      }
      return -1
    }
  }

  private class Box(val start: Int, val end: Int) {
    val body: Int get() = start + 8
  }

  companion object {
    private const val HEAD_BYTES = 64 * 1024L
    private const val MAX_MOOV_BYTES = 16 * 1024 * 1024L
    private const val MAX_SAMPLES = 4_000_000L

    /** [fetch] reads an inclusive byte range and also returns the size of the whole file. */
    fun load(masterKey: ByteArray, fetch: (start: Long, end: Long) -> Part): DramaBoxMp4 {
      val headPart = fetch(0, HEAD_BYTES - 1)
      val size = headPart.total
      val head = Bytes(headPart.data)

      // moov normally follows ftyp; when mdat comes first, only box headers are read past it.
      var at = 0L
      var moovSize = 0L
      var boxes = 0
      while (boxes++ < 16 && at + 8 <= size) {
        val inHead = at + 16 <= head.size
        val header = if (inHead) head else Bytes(fetch(at, minOf(at + 15, size - 1)).data)
        val base = if (inHead) at.toInt() else 0
        val boxSize = when (val small = header.u32(base)) {
          0L -> size - at
          1L -> header.u64(base + 8)
          else -> small
        }
        if (header.type(base) == "moov") {
          moovSize = boxSize
          break
        }
        if (boxSize < 8 || boxSize > size - at) break
        at += boxSize
      }
      if (moovSize < 8 || moovSize > MAX_MOOV_BYTES) throw IOException("no moov box")

      val moov = if (at + moovSize <= head.size) {
        Bytes(headPart.data.copyOfRange(at.toInt(), (at + moovSize).toInt()))
      } else {
        Bytes(fetch(at, minOf(at + moovSize, size) - 1).data)
      }

      val wrapped = readPrivateKeyUri(moov) ?: throw IOException("no PrivateKeyUri in moov")
      val sampleKey = try {
        unwrapSampleKey(wrapped, masterKey)
      } catch (e: GeneralSecurityException) {
        throw IOException("malformed DramaBox key envelope", e)
      } catch (e: IllegalArgumentException) {
        throw IOException("malformed DramaBox key envelope", e)
      } catch (e: org.json.JSONException) {
        throw IOException("malformed DramaBox key envelope", e)
      }

      val regions = encryptedRegions(moov)
      return DramaBoxMp4(
        size = size,
        key = SecretKeySpec(sampleKey, "AES"),
        offsets = LongArray(regions.size) { regions[it].first },
        lengths = IntArray(regions.size) { regions[it].second },
      )
    }

    private fun unwrapSampleKey(wrapped: String, masterKey: ByteArray): ByteArray {
      val envelope = org.json.JSONObject(
        String(cbcDecrypt(wrapped, masterKey, masterKey), Charsets.UTF_8),
      )
      val clientRand = envelope.getString("ClientRand").toByteArray(Charsets.UTF_8)
      val clientKey = md5Middle(clientRand)
      val serverRand = cbcDecrypt(envelope.getString("ServerRand"), clientKey, clientKey)
      val sessionKey = md5Middle(clientRand + serverRand)
      val keyText = cbcDecrypt(envelope.getString("PlainText"), sessionKey, clientKey)
      val key = decodeBase64(String(keyText, Charsets.US_ASCII))
      require(key.size == 16) { "DramaBox sample key is ${key.size} bytes" }
      return key
    }

    private fun decodeBase64(text: String): ByteArray =
      android.util.Base64.decode(text, android.util.Base64.DEFAULT)

    /** Characters 8..23 of the hexadecimal MD5, as ASCII bytes. */
    private fun md5Middle(data: ByteArray): ByteArray =
      MessageDigest.getInstance("MD5").digest(data)
        .joinToString("") { String.format(Locale.US, "%02x", it.toInt() and 0xFF) }
        .substring(8, 24)
        .toByteArray(Charsets.US_ASCII)

    private fun cbcDecrypt(base64: String, key: ByteArray, iv: ByteArray): ByteArray {
      val cipher = Cipher.getInstance("AES/CBC/PKCS5Padding")
      cipher.init(Cipher.DECRYPT_MODE, SecretKeySpec(key, "AES"), IvParameterSpec(iv))
      return cipher.doFinal(decodeBase64(base64))
    }

    private fun children(bytes: Bytes, parent: Box, type: String): List<Box> {
      val found = ArrayList<Box>()
      var at = parent.body.toLong()
      while (at + 8 <= parent.end) {
        val size = bytes.u32(at.toInt())
        if (size < 8) break
        if (bytes.type(at.toInt()) == type) {
          found.add(Box(at.toInt(), minOf(at + size, parent.end.toLong()).toInt()))
        }
        at += size
      }
      return found
    }

    /** moov/udta/meta holds a `keys` box (names) and an `ilst` box whose items name them by index. */
    private fun readPrivateKeyUri(moov: Bytes): String? {
      val keysAt = moov.indexOf("keys", 4) - 4
      if (keysAt < 0) return null
      val keysSize = moov.u32(keysAt)
      if (keysSize <= 20 || keysSize >= 10_000) return null
      val nameCount = moov.u32(keysAt + 12)
      val names = ArrayList<String>()
      var at = keysAt + 16
      while (names.size < nameCount) {
        val size = moov.u32(at)
        if (size < 8 || size > keysSize) break
        names.add(moov.text(at + 8, at + size.toInt()))
        at += size.toInt()
      }

      val ilstAt = moov.indexOf("ilst", keysAt) - 4
      if (ilstAt < 0) return null
      val ilstEnd = minOf(ilstAt + moov.u32(ilstAt), moov.size.toLong())
      at = ilstAt + 8
      while (at + 16 <= ilstEnd) {
        val size = moov.u32(at)
        if (size < 8 || size > ilstEnd - at) break
        val name = names.getOrNull((moov.u32(at + 4) - 1).toInt()) ?: ""
        val dataSize = moov.u32(at + 8)
        if (moov.type(at + 8) == "data" && dataSize > 16 && dataSize <= size && "PrivateKeyUri" in name) {
          return moov.text(at + 24, at + 8 + dataSize.toInt()).trim()
        }
        at += size.toInt()
      }
      return null
    }

    private fun encryptedRegions(moov: Bytes): List<Pair<Long, Int>> {
      val regions = ArrayList<Pair<Long, Int>>()
      for (trak in children(moov, Box(0, moov.size), "trak")) {
        val mdia = children(moov, trak, "mdia").firstOrNull() ?: continue
        val minf = children(moov, mdia, "minf").firstOrNull() ?: continue
        val stbl = children(moov, minf, "stbl").firstOrNull() ?: continue
        appendSamples(moov, stbl, regions)
      }
      regions.sortBy { it.first }
      return regions
    }

    /** Each sample's file offset and size, from the stco/stsc/stsz tables of one track. */
    private fun appendSamples(moov: Bytes, stbl: Box, regions: MutableList<Pair<Long, Int>>) {
      val stsz = children(moov, stbl, "stsz").firstOrNull() ?: return
      val stsc = children(moov, stbl, "stsc").firstOrNull() ?: return
      val stco = children(moov, stbl, "stco").firstOrNull()
      val offsets = stco ?: children(moov, stbl, "co64").firstOrNull() ?: return

      val fixedSize = moov.u32(stsz.body + 4)
      val sampleCount = moov.u32(stsz.body + 8)
      val chunkCount = moov.u32(offsets.body + 4)
      val runCount = moov.u32(stsc.body + 4)
      if (sampleCount > MAX_SAMPLES) return

      var sample = 0
      var run = 0
      var chunk = 0
      while (chunk < chunkCount && sample < sampleCount) {
        while (run + 1 < runCount && chunk + 1 >= moov.u32(stsc.body + 8 + 12 * (run + 1))) run++
        var offset = if (stco != null) {
          moov.u32(offsets.body + 8 + 4 * chunk)
        } else {
          moov.u64(offsets.body + 8 + 8 * chunk)
        }
        val perChunk = moov.u32(stsc.body + 12 + 12 * run)
        var inChunk = 0
        while (inChunk < perChunk && sample < sampleCount) {
          val size = if (fixedSize != 0L) fixedSize else moov.u32(stsz.body + 12 + 4 * sample)
          val length = (size and 15L.inv()).coerceAtMost(Int.MAX_VALUE.toLong() and 15L.inv()).toInt()
          if (length > 0) regions.add(offset to length)
          offset += size
          sample++
          inChunk++
        }
        chunk++
      }
    }
  }
}
