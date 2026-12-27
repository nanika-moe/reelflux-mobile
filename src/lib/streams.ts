import { ApiError, apiFetchWithMeta, apiJson, notifyUnauthorizedIfCurrent } from "./api";
import { bytesToBase64 } from "./base64";
import { EPISODE_TTL_MS } from "./catalog-core";
import {
  fetchWithCache,
  getCacheEpoch,
  isEpisodeStreamStale,
  readCache,
  removeCache,
  writeCache,
} from "./client-cache";
import { UnauthorizedError } from "./errors";
import { type DramaboxKeys, dramaboxKeyFor } from "./stream-hosts";
import type { EpisodeStreamResult, SeriesInfo, StreamChainItem } from "./types";

// The keys change rarely. A source that fails drops them, so a changed key does not wait this long.
const STREAM_KEY_TTL_MS = 24 * 60 * 60 * 1000;
const GOODSHORT_KEY = "goodshort-key";
const DRAMABOX_KEYS = "dramabox-keys";
// The server can ask its sources for a fresh link several times before it answers.
const STREAM_TIMEOUT_MS = 30_000;

let keyInflight: { promise: Promise<string>; epoch: number } | null = null;

export async function getEpisode(
  bookId: string,
  serial: number,
  opts?: { refresh?: boolean },
): Promise<EpisodeStreamResult> {
  const { data } = await fetchWithCache<EpisodeStreamResult>(
    `/api/episode/${encodeURIComponent(bookId)}/${serial}`,
    // "ep2" matches the website key; older "ep" entries held pre-token relay URLs.
    `ep2:${bookId}:${serial}`,
    EPISODE_TTL_MS,
    {
      refresh: opts?.refresh,
      timeoutMs: STREAM_TIMEOUT_MS,
      isStale: (result) => isEpisodeStreamStale(result.rawUrl ?? result.url),
    },
  );
  return data;
}

export async function getMirrors(series: SeriesInfo, episode: number): Promise<StreamChainItem[]> {
  const path =
    `/api/mirror?title=${encodeURIComponent(series.title)}` +
    `&slug=${encodeURIComponent(series.slug)}` +
    `&ep=${episode}` +
    `&count=${series.episodes.length}`;
  try {
    const data = await apiJson<{ chain: StreamChainItem[] }>(path, { timeoutMs: STREAM_TIMEOUT_MS });
    return data.chain ?? [];
  } catch (err) {
    if (err instanceof UnauthorizedError) throw err;
    return [];
  }
}

/** Makes the next source ask the server for the keys again. */
export function forgetStreamKeys(): void {
  removeCache(GOODSHORT_KEY);
  removeCache(DRAMABOX_KEYS);
}

/** The master key that opens the encrypted DramaBox file at `url`. */
export async function getDramaboxKey(url: string): Promise<string> {
  const { data } = await fetchWithCache<{ keys: DramaboxKeys }>(
    "/api/dramabox-keys",
    DRAMABOX_KEYS,
    STREAM_KEY_TTL_MS,
    { isStale: ({ keys }) => dramaboxKeyFor(keys, url) === null },
  );
  const key = dramaboxKeyFor(data.keys, url);
  if (!key) throw new Error("no DramaBox key for this host");
  return key;
}

/** Base64 of the 16-byte GoodShort AES key. */
export async function getGoodShortKey(): Promise<string> {
  const cached = readCache<string>(GOODSHORT_KEY, STREAM_KEY_TTL_MS);
  if (cached) return cached;
  const epoch = getCacheEpoch();
  if (keyInflight && keyInflight.epoch === epoch) return keyInflight.promise;

  const requestEpoch = epoch;
  const promise = (async () => {
    const { res, usedToken, tokenVersion } = await apiFetchWithMeta("/api/goodshort-key");
    if (res.status === 401) {
      notifyUnauthorizedIfCurrent(usedToken, tokenVersion);
      throw new UnauthorizedError("401 for /api/goodshort-key");
    }
    if (!res.ok) {
      throw new ApiError(`${res.status} for /api/goodshort-key`, res.status);
    }
    const buf = await res.arrayBuffer();
    const b64 = bytesToBase64(new Uint8Array(buf));
    if (getCacheEpoch() === requestEpoch) writeCache(GOODSHORT_KEY, b64);
    return b64;
  })().finally(() => {
    if (keyInflight?.promise === promise) keyInflight = null;
  });

  keyInflight = { promise, epoch: requestEpoch };
  return promise;
}
