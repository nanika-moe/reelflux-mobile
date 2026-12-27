import "expo-sqlite/localStorage/install";
import { apiFetchWithMeta, notifyUnauthorizedIfCurrent } from "./api";
import { createCache, type CachedResult } from "./cache-core";
import { isEpisodeStreamStale } from "./stream-expiry";

export type { CachedResult };
export { isEpisodeStreamStale };

function getLocalStorage(): Storage | null {
  try {
    return typeof localStorage !== "undefined" ? localStorage : null;
  } catch {
    return null;
  }
}

// Pruning reads every entry from SQLite, so it does not run for each write.
const cache = createCache(getLocalStorage, { pruneEveryWrites: 20 });

export const readCache = cache.readCache;
export const writeCache = cache.writeCache;
export const removeCache = cache.removeCache;
export const clearProtectedCache = cache.clearProtectedCache;
export const getCacheEpoch = cache.getCacheEpoch;

export async function fetchWithCache<T>(
  path: string,
  key: string,
  ttlMs: number,
  options?: {
    refresh?: boolean;
    isStale?: (data: T) => boolean;
    timeoutMs?: number;
  },
): Promise<CachedResult<T>> {
  return cache.fetchWithCache<T>(
    path,
    key,
    ttlMs,
    async (requestPath) => {
      const { res, usedToken, tokenVersion } = await apiFetchWithMeta(requestPath, {
        timeoutMs: options?.timeoutMs,
      });
      if (res.status === 401) {
        notifyUnauthorizedIfCurrent(usedToken, tokenVersion);
      }
      return res;
    },
    options,
  );
}
