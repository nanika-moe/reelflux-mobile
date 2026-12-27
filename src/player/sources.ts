import { hostMatches } from "@/lib/stream-hosts";
import type { EpisodeStreamResult, StreamChainItem } from "@/lib/types";

export const CUT_SHORT_SECONDS = 5;
export const RESUME_MIN_SECONDS = 5;
export const RESUME_END_MARGIN_SECONDS = 8;
export const RESUME_SAVE_EVERY_SECONDS = 5;
export const STARTUP_TIMEOUT_MS = 12_000;
export const EPISODE_RANGE_SIZE = 100;
export const SEEK_STEP_SECONDS = 10;
export const DOUBLE_TAP_WINDOW_MS = 300;
export const SEEK_BURST_MS = 750;
export const HUD_HIDE_MS = 3_000;
export const PLAYBACK_RATES: readonly number[] = [1, 1.25, 1.5, 2];

const DRAMATIP = "https://dramatip.net";

// CDNs that reject direct requests unless they carry the upstream player's Referer or Origin.
// Kept in step with reelflux/lib/stream-urls.ts.
const STREAM_HEADERS: readonly { host: string; headers: Readonly<Record<string, string>> }[] = [
  { host: "flareshort.com", headers: { Referer: "https://reelsolis.com/" } },
  { host: "shortdizilab.com", headers: { Referer: `${DRAMATIP}/` } },
  { host: "hls-store.b-cdn.net", headers: { Referer: `${DRAMATIP}/` } },
  { host: "vigloo.com", headers: { Origin: "https://www.vigloo.com" } },
  { host: "cdn.dramadizilerim.xyz", headers: { Origin: DRAMATIP, Referer: `${DRAMATIP}/` } },
];

// These hosts answer 403 to every direct request, whatever the headers. The source site publishes
// their streams only through its own CDN, which a phone can load with the site's Origin.
const SITE_CDN = "https://cdn.dramadizilerim.xyz/";
const SITE_CDN_ONLY_HOSTS = ["shorttv.live", "storyreel.life", "toonory.com"];

// Our own proxies and API. The app must never play from them.
const OWN_HOST = "nanika.moe";

const SHORTMAX_PATTERN = /hls-enc|shortmax|shorttv/i;

/** One upstream URL that the phone loads itself; `key` identifies the route across episodes. */
export type PlaybackSource = { url: string; type: string; source: string; key: string };

export type StreamKind =
  | { kind: "mp4" }
  | { kind: "dramabox-mp4" }
  /** `relay` sends the playlist through the server on the phone, which adds what a player cannot. */
  | { kind: "hls"; relay: boolean }
  | { kind: "goodshort-hls" }
  | { kind: "shortmax-hls"; fullSegment: boolean };

export type ResolvedMediaRequest = {
  url: string;
  headers: Record<string, string>;
  streamKind: StreamKind;
};

export function streamHeaders(url: string): Record<string, string> | null {
  const match = STREAM_HEADERS.find((r) => hostMatches(url, r.host));
  return match ? { ...match.headers } : null;
}

export function sourceHost(url: string): string {
  try {
    return new URL(url).host;
  } catch {
    return url;
  }
}

/** The host does not count here, so the server can add the key of a new host without an app update. */
function isDramaboxEncrypted(url: string): boolean {
  return /encrypt\.mp4(\?|$)|[?&]etavirp_nuyila(=|&|$)/i.test(url);
}

function isMp4Source(item: PlaybackSource): boolean {
  return (
    item.type === "mp4" ||
    item.type === "dramapops-mp4" ||
    item.type === "dramabox-mp4" ||
    /\.mp4(\?|$)/i.test(item.url)
  );
}

function isGoodShortSource(item: PlaybackSource): boolean {
  const source = item.source.toLowerCase();
  return (
    item.type.toLowerCase() === "goodshort" ||
    source.includes("goodshort") ||
    source.includes("goodreels.com") ||
    hostMatches(item.url, "goodreels.com")
  );
}

function isShortMaxSource(item: PlaybackSource): boolean {
  return [item.type, item.source, item.url].some((text) => SHORTMAX_PATTERN.test(text));
}

function needsRelay(url: string): boolean {
  return streamHeaders(url) !== null || new URL(url).searchParams.has("Key-Pair-Id");
}

export function classifyStream(item: PlaybackSource): StreamKind {
  if (isDramaboxEncrypted(item.url)) return { kind: "dramabox-mp4" };
  if (isMp4Source(item)) return { kind: "mp4" };
  if (isGoodShortSource(item)) return { kind: "goodshort-hls" };
  if (isShortMaxSource(item)) {
    return {
      kind: "shortmax-hls",
      fullSegment: item.url.toLowerCase().includes("hls-encrypted-full"),
    };
  }
  return { kind: "hls", relay: needsRelay(item.url) };
}

function siteCdnUrl(url: string): string | null {
  if (!SITE_CDN_ONLY_HOSTS.some((host) => hostMatches(url, host))) return null;
  const { protocol, host, pathname, search } = new URL(url);
  return `${SITE_CDN}${protocol.replace(":", "")}/${host}${pathname}${search}`;
}

/**
 * The upstream URLs of a chain, in its order. The website needs a proxy for most of them; the app
 * does not, so it ignores `url` and `proxyUrl`, and the entries that differ only in their proxy.
 */
export function playbackSources(chain: StreamChainItem[]): PlaybackSource[] {
  const sources = new Map<string, PlaybackSource>();
  for (const { rawUrl, type, source } of chain) {
    if (!/^https:\/\//i.test(rawUrl) || hostMatches(rawUrl, OWN_HOST)) continue;
    const host = sourceHost(rawUrl);
    const siteCdn = siteCdnUrl(rawUrl);
    if (siteCdn && !sources.has(siteCdn)) {
      sources.set(siteCdn, { url: siteCdn, type, source, key: `site-cdn:${host}` });
    }
    if (!sources.has(rawUrl)) {
      sources.set(rawUrl, { url: rawUrl, type, source, key: `direct:${host}` });
    }
  }
  return [...sources.values()];
}

export function mirrorPlaybackSources(chain: StreamChainItem[]): PlaybackSource[] {
  return playbackSources(chain).map((s) => ({ ...s, key: `mirror:${s.key}` }));
}

export function preferSource(
  sources: PlaybackSource[],
  key: string | undefined,
): PlaybackSource[] {
  if (!key) return sources;
  const idx = sources.findIndex((s) => s.key === key);
  if (idx <= 0) return sources;
  return [sources[idx], ...sources.slice(0, idx), ...sources.slice(idx + 1)];
}

export function normalizeEpisodeChain(data: EpisodeStreamResult): StreamChainItem[] {
  if (data.chain && data.chain.length > 0) return data.chain;
  if (data.url) {
    return [
      {
        url: data.url,
        rawUrl: data.rawUrl ?? data.url,
        proxyUrl: data.proxyUrl ?? data.url,
        type: data.type ?? "hls",
        source: data.source ?? "GoodShort",
      },
    ];
  }
  return [];
}

export function resolveMediaRequest(item: PlaybackSource, viewerUa: string): ResolvedMediaRequest {
  return {
    url: item.url,
    headers: { "User-Agent": viewerUa, ...streamHeaders(item.url) },
    streamKind: classifyStream(item),
  };
}

export function shouldSeekResume(resumeAt: number, duration: number): boolean {
  return (
    Number.isFinite(resumeAt) &&
    Number.isFinite(duration) &&
    resumeAt > 0 &&
    duration > 0 &&
    resumeAt < duration - RESUME_END_MARGIN_SECONDS
  );
}

export function isEndedEarly(playedTo: number, duration: number): boolean {
  return (
    Number.isFinite(playedTo) &&
    Number.isFinite(duration) &&
    duration > 0 &&
    duration - playedTo > CUT_SHORT_SECONDS
  );
}

export function clampEpisode(
  episode: number,
  totalEpisodes: number,
): { index: number; number: number } {
  const safeEp = Number.isFinite(episode) && episode >= 1 ? Math.floor(episode) : 1;
  const maxIndex = Math.max(0, totalEpisodes - 1);
  const index = Math.min(Math.max(0, safeEp - 1), maxIndex);
  return { index, number: index + 1 };
}

export function episodeRangeInfo(
  totalEpisodes: number,
  activeEpisodeNumber: number,
  pickedRange: number | null,
): {
  rangeCount: number;
  rangeIdx: number;
  rangeStart: number;
  rangeEnd: number;
} {
  const rangeCount = Math.max(1, Math.ceil(totalEpisodes / EPISODE_RANGE_SIZE));
  const defaultRange = Math.floor(Math.max(0, activeEpisodeNumber - 1) / EPISODE_RANGE_SIZE);
  const wanted = pickedRange ?? defaultRange;
  const rangeIdx = Math.min(Math.max(0, wanted), rangeCount - 1);
  const rangeStart = rangeIdx * EPISODE_RANGE_SIZE;
  const rangeEnd = Math.min(rangeStart + EPISODE_RANGE_SIZE, totalEpisodes);
  return { rangeCount, rangeIdx, rangeStart, rangeEnd };
}
