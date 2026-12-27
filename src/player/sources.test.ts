import { describe, expect, test } from "bun:test";
import { dramaboxKeyFor } from "@/lib/stream-hosts";
import type { EpisodeStreamResult, StreamChainItem } from "@/lib/types";
import {
  classifyStream,
  episodeRangeInfo,
  isEndedEarly,
  mirrorPlaybackSources,
  normalizeEpisodeChain,
  playbackSources,
  type PlaybackSource,
  preferSource,
  resolveMediaRequest,
  shouldSeekResume,
  streamHeaders,
} from "./sources";

const VIEWER_UA = "Mozilla/5.0 Chrome/131.0.0.0 Safari/537.36";

function chainItem(
  rawUrl: string,
  type = "hls",
  source = "Other",
  proxyUrl = "https://proxy.nanika.moe/m3u8?e=1",
): StreamChainItem {
  return { url: proxyUrl, rawUrl, proxyUrl, type, source };
}

function playable(url: string, type = "hls", source = "Other"): PlaybackSource {
  return { url, type, source, key: "k" };
}

describe("playbackSources", () => {
  test("plays each upstream URL once, in the order of the chain, and never a proxy URL", () => {
    const dramabox = "https://hwztvideo.dramaboxdb.com/1/ep1.encrypt.mp4";
    const sources = playbackSources([
      chainItem(dramabox, "dramabox-mp4", "DramaBox", "https://proxy.nanika.moe/dramabox?e=1"),
      chainItem(dramabox, "dramabox-mp4", "DramaBox", "/api/dramabox?u=x"),
      chainItem("https://v3.goodshort.com/ep1.m3u8", "goodshort", "GoodShort"),
      chainItem("https://rr1.googlevideo.com/videoplayback?itag=22", "mp4"),
    ]);

    expect(sources.map((s) => s.url)).toEqual([
      dramabox,
      "https://v3.goodshort.com/ep1.m3u8",
      "https://rr1.googlevideo.com/videoplayback?itag=22",
    ]);
  });

  test("skips entries whose upstream URL is a proxy of ours, relative, empty or not https", () => {
    expect(
      playbackSources([
        chainItem("https://proxy.nanika.moe/ts?e=1", "mp4"),
        chainItem("/api/dramabox?u=x", "dramabox-mp4"),
        chainItem(""),
        chainItem("http://cdn.example.com/ep1.m3u8"),
      ]),
    ).toEqual([]);
  });

  test("uses the CDN of the source site for hosts that refuse direct requests", () => {
    const raw = "https://volcengine-forward.shorttv.live/hls/1/main.m3u8?a=1";
    expect(playbackSources([chainItem(raw), chainItem(raw)])).toEqual([
      {
        url: "https://cdn.dramadizilerim.xyz/https/volcengine-forward.shorttv.live/hls/1/main.m3u8?a=1",
        type: "hls",
        source: "Other",
        key: "site-cdn:volcengine-forward.shorttv.live",
      },
      { url: raw, type: "hls", source: "Other", key: "direct:volcengine-forward.shorttv.live" },
    ]);
  });

  test("keeps the keys of mirrors apart from the keys of the chain", () => {
    const chain = [chainItem("https://video.example.com/ep1.mp4", "mp4")];
    expect(mirrorPlaybackSources(chain)[0].key).not.toBe(playbackSources(chain)[0].key);
  });
});

describe("preferSource", () => {
  const ordered = playbackSources([
    chainItem("https://a.example.com/1.m3u8"),
    chainItem("https://b.example.com/1.m3u8"),
    chainItem("https://c.example.com/1.m3u8"),
  ]);

  test("moves the matching source to the front and keeps the order of the others", () => {
    expect(preferSource(ordered, "direct:c.example.com").map((s) => s.key)).toEqual([
      "direct:c.example.com",
      "direct:a.example.com",
      "direct:b.example.com",
    ]);
  });

  test("changes nothing when the key is missing, unknown or already first", () => {
    expect(preferSource(ordered, undefined)).toBe(ordered);
    expect(preferSource(ordered, "direct:a.example.com")).toBe(ordered);
    expect(preferSource(ordered, "direct:other.example.com")).toBe(ordered);
  });
});

describe("classifyStream", () => {
  test("detects encrypted DramaBox files by path or query", () => {
    const db = "https://hwztvideo.dramaboxdb.com/1/ep1";
    for (const url of [`${db}.encrypt.mp4?sign=1`, `${db}.mp4?etavirp_nuyila=1`]) {
      expect(classifyStream(playable(url, "mp4"))).toEqual({ kind: "dramabox-mp4" });
    }
    expect(classifyStream(playable(`${db}.mp4`, "mp4"))).toEqual({ kind: "mp4" });
  });

  test("finds the DramaBox key by host, with subdomains only", () => {
    const keys = { "one.example": "key-1", "two.example": "key-2" };
    expect(dramaboxKeyFor(keys, "https://v.two.example/1.encrypt.mp4")).toBe("key-2");
    expect(dramaboxKeyFor(keys, "https://one.example/1.encrypt.mp4")).toBe("key-1");
    expect(dramaboxKeyFor(keys, "https://notone.example/1.encrypt.mp4")).toBeNull();
  });

  test("detects GoodShort HLS by type, source or host", () => {
    const other = "https://cdn.example.com/index.m3u8";
    for (const item of [
      playable(other, "goodshort"),
      playable(other, "hls", "GoodShort"),
      playable("https://v2-akm.goodreels.com/index.m3u8"),
    ]) {
      expect(classifyStream(item)).toEqual({ kind: "goodshort-hls" });
    }
  });

  test("detects ShortMax HLS, also behind the CDN of the source site", () => {
    expect(classifyStream(playable("https://cdn.example.com/1.m3u8", "hls-enc"))).toEqual({
      kind: "shortmax-hls",
      fullSegment: false,
    });
    const [viaCdn] = playbackSources([
      chainItem("https://x.shorttv.live/hls-encrypted-full/1.m3u8", "dramawave", "ShortTV"),
    ]);
    expect(classifyStream(viaCdn)).toEqual({ kind: "shortmax-hls", fullSegment: true });
  });

  test("an MP4 is an MP4, whatever its source", () => {
    expect(
      classifyStream(playable("https://cdn.goodreels.com/clip.mp4?token=1", "hls", "GoodShort")),
    ).toEqual({ kind: "mp4" });
  });

  test("relays plain HLS only when its children need headers or the signed query", () => {
    const relay = (url: string) => classifyStream(playable(url));
    expect(relay("https://cdn.example.com/1.m3u8")).toEqual({ kind: "hls", relay: false });
    expect(relay("https://file.flareshort.com/1.m3u8")).toEqual({ kind: "hls", relay: true });
    expect(relay("https://cdn.example.com/1.m3u8?Policy=a&Key-Pair-Id=b")).toEqual({
      kind: "hls",
      relay: true,
    });
  });
});

describe("resolveMediaRequest", () => {
  test("sends the viewer User-Agent and the headers of the host, and nothing else", () => {
    expect(
      resolveMediaRequest(playable("https://rr3.googlevideo.com/videoplayback", "mp4"), VIEWER_UA)
        .headers,
    ).toEqual({ "User-Agent": VIEWER_UA });
    expect(
      resolveMediaRequest(playable("https://cdn.vigloo.com/x.m3u8"), VIEWER_UA).headers,
    ).toEqual({ "User-Agent": VIEWER_UA, Origin: "https://www.vigloo.com" });
  });

  test("matches header hosts with their subdomains only", () => {
    expect(streamHeaders("https://sub.flareshort.com/x.m3u8")).toEqual({
      Referer: "https://reelsolis.com/",
    });
    expect(streamHeaders("https://shortdizilab.com/x.m3u8")).toEqual({
      Referer: "https://dramatip.net/",
    });
    expect(streamHeaders("https://notflareshort.com/x.m3u8")).toBeNull();
  });
});

describe("playback helpers", () => {
  test("normalizeEpisodeChain falls back to single url field when chain is empty", () => {
    const single: EpisodeStreamResult = {
      url: "https://proxy.nanika.moe/m3u8?e=1",
      rawUrl: "https://v2-akm.goodreels.com/1.m3u8",
      proxyUrl: null,
      type: null,
      source: null,
      chain: [],
    };
    expect(normalizeEpisodeChain(single)).toEqual([
      {
        url: "https://proxy.nanika.moe/m3u8?e=1",
        rawUrl: "https://v2-akm.goodreels.com/1.m3u8",
        proxyUrl: "https://proxy.nanika.moe/m3u8?e=1",
        type: "hls",
        source: "GoodShort",
      },
    ]);
  });

  test("shouldSeekResume skips positions within 8s of end", () => {
    expect(shouldSeekResume(12, 90)).toBe(true);
    expect(shouldSeekResume(82, 90)).toBe(false);
    expect(shouldSeekResume(81.5, 90)).toBe(true);
    expect(shouldSeekResume(0, 90)).toBe(false);
    expect(shouldSeekResume(10, 0)).toBe(false);
  });

  test("isEndedEarly flags streams cut more than 5s before duration", () => {
    expect(isEndedEarly(40, 90)).toBe(true);
    expect(isEndedEarly(85, 90)).toBe(false);
    expect(isEndedEarly(84.9, 90)).toBe(true);
    expect(isEndedEarly(0, 0)).toBe(false);
  });

  test("episodeRangeInfo partitions large series into ranges of 100", () => {
    expect(episodeRangeInfo(342, 1, null)).toEqual({
      rangeCount: 4,
      rangeIdx: 0,
      rangeStart: 0,
      rangeEnd: 100,
    });
    expect(episodeRangeInfo(342, 205, null)).toEqual({
      rangeCount: 4,
      rangeIdx: 2,
      rangeStart: 200,
      rangeEnd: 300,
    });
    expect(episodeRangeInfo(342, 205, 3)).toEqual({
      rangeCount: 4,
      rangeIdx: 3,
      rangeStart: 300,
      rangeEnd: 342,
    });
  });
});
