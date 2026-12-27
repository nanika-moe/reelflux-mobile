import { ApiError, UnauthorizedError } from "./errors";

export const CACHE_PREFIX = "reelflux_cache:";
export const PUBLIC_CATALOG_CACHE_KEY = `${CACHE_PREFIX}list:all:1`;
const LEGACY_CACHE_PREFIX = "dramatip_lite_cache:";

// Keep localStorage bounded on mobile SQLite storage.
export const MAX_CACHE_ENTRIES = 200;
export const MAX_CACHE_BYTES = 4 * 1024 * 1024;
const MAX_CACHE_ENTRY_TTL_MS = 30 * 24 * 60 * 60 * 1000;

export type CacheEnvelope<T> = {
  value: T;
  storedAt: number;
};

export type CachedResult<T> = {
  data: T;
  cached: boolean;
};

export type CacheStore = {
  getItem(key: string): string | null;
  setItem(key: string, value: string): void;
  removeItem(key: string): void;
  key(index: number): string | null;
  readonly length: number;
};

export function cacheStorageKey(key: string): string {
  return CACHE_PREFIX + key;
}

type CacheEntryMeta = {
  fullKey: string;
  storedAt: number;
  size: number;
  valid: boolean;
};

function parseEnvelope<T>(raw: string): CacheEnvelope<T> | null {
  try {
    const parsed = JSON.parse(raw) as unknown;
    if (
      typeof parsed === "object" &&
      parsed !== null &&
      "storedAt" in parsed &&
      "value" in parsed &&
      typeof (parsed as { storedAt: unknown }).storedAt === "number" &&
      Number.isFinite((parsed as { storedAt: number }).storedAt)
    ) {
      return parsed as CacheEnvelope<T>;
    }
    return null;
  } catch {
    return null;
  }
}

export function createCache(
  getStore: () => CacheStore | null,
  options?: {
    maxEntries?: number;
    maxBytes?: number;
    maxAgeMs?: number;
    pruneEveryWrites?: number;
    now?: () => number;
  },
) {
  const pruneEveryWrites = options?.pruneEveryWrites ?? 1;
  let writes = 0;
  const maxEntries = options?.maxEntries ?? MAX_CACHE_ENTRIES;
  const maxBytes = options?.maxBytes ?? MAX_CACHE_BYTES;
  const maxAgeMs = options?.maxAgeMs ?? MAX_CACHE_ENTRY_TTL_MS;
  const now = options?.now ?? (() => Date.now());

  let legacyPruned = false;
  // Requests started before a clear must not write gated responses back afterward.
  let epoch = 0;

  function storage(): CacheStore | null {
    try {
      const store = getStore();
      if (!store) return null;
      if (!legacyPruned) {
        legacyPruned = true;
        for (let i = store.length - 1; i >= 0; i--) {
          const key = store.key(i);
          if (key?.startsWith(LEGACY_CACHE_PREFIX)) store.removeItem(key);
        }
      }
      return store;
    } catch {
      return null;
    }
  }

  function prune(store: CacheStore, incomingKey?: string): void {
    const ts = now();
    const entries: CacheEntryMeta[] = [];
    for (let i = store.length - 1; i >= 0; i--) {
      const fullKey = store.key(i);
      if (!fullKey || !fullKey.startsWith(CACHE_PREFIX)) continue;
      const raw = store.getItem(fullKey);
      if (raw === null) continue;
      const envelope = parseEnvelope<unknown>(raw);
      if (!envelope) {
        store.removeItem(fullKey);
        continue;
      }
      if (ts - envelope.storedAt >= maxAgeMs) {
        store.removeItem(fullKey);
        continue;
      }
      entries.push({ fullKey, storedAt: envelope.storedAt, size: raw.length, valid: true });
    }

    let totalBytes = entries.reduce((sum, entry) => sum + entry.size, 0);
    if (entries.length <= maxEntries && totalBytes <= maxBytes) return;

    // Remove oldest entries first; never drop the entry we just wrote unless it alone exceeds limits.
    entries.sort((a, b) => a.storedAt - b.storedAt);
    let remaining = entries.length;
    for (const entry of entries) {
      if (remaining <= maxEntries && totalBytes <= maxBytes) break;
      if (entry.fullKey === incomingKey && remaining > 1) continue;
      store.removeItem(entry.fullKey);
      remaining -= 1;
      totalBytes -= entry.size;
    }
  }

  function readCache<T>(key: string, ttlMs: number): T | null {
    const store = storage();
    if (!store) return null;
    try {
      const fullKey = cacheStorageKey(key);
      const raw = store.getItem(fullKey);
      if (!raw) return null;
      const envelope = parseEnvelope<T>(raw);
      if (!envelope) {
        store.removeItem(fullKey);
        return null;
      }
      if (now() - envelope.storedAt >= ttlMs) {
        store.removeItem(fullKey);
        return null;
      }
      return envelope.value;
    } catch {
      return null;
    }
  }

  function writeCache<T>(key: string, value: T): void {
    const store = storage();
    if (!store) return;
    const fullKey = cacheStorageKey(key);
    let serialized: string;
    try {
      serialized = JSON.stringify({ value, storedAt: now() });
    } catch {
      return;
    }
    try {
      store.setItem(fullKey, serialized);
      if (++writes % pruneEveryWrites === 0) prune(store, fullKey);
    } catch {
      // Storage may be full: prune once and retry.
      try {
        prune(store);
        store.setItem(fullKey, serialized);
      } catch {
        // Caching stays best effort.
      }
    }
  }

  function removeCache(key: string): void {
    try {
      storage()?.removeItem(cacheStorageKey(key));
    } catch {
      // Best effort.
    }
  }

  function clearProtectedCache(): void {
    epoch += 1;
    const store = storage();
    if (!store) return;
    try {
      for (let i = store.length - 1; i >= 0; i--) {
        const key = store.key(i);
        if (key?.startsWith(CACHE_PREFIX) && key !== PUBLIC_CATALOG_CACHE_KEY) {
          store.removeItem(key);
        }
      }
    } catch {
      // Best effort.
    }
  }

  function getCacheEpoch(): number {
    return epoch;
  }

  async function fetchWithCache<T>(
    path: string,
    key: string,
    ttlMs: number,
    request: (requestPath: string) => Promise<Response>,
    options?: {
      refresh?: boolean;
      isStale?: (data: T) => boolean;
    },
  ): Promise<CachedResult<T>> {
    const refresh = options?.refresh === true;

    if (!refresh) {
      const cached = readCache<T>(key, ttlMs);
      if (cached !== null && !(options?.isStale?.(cached) ?? false)) {
        return { data: cached, cached: true };
      }
    }

    const requestPath = refresh ? `${path}${path.includes("?") ? "&" : "?"}refresh=1` : path;
    const requestEpoch = epoch;
    const res = await request(requestPath);
    if (res.status === 401) throw new UnauthorizedError(`401 for ${path}`);
    if (!res.ok) throw new ApiError(`${res.status} for ${path}`, res.status);

    // Every API route returns JSON matching the caller's declared shape.
    const data = (await res.json()) as T;

    if (requestEpoch === epoch && !(options?.isStale?.(data) ?? false)) {
      writeCache(key, data);
    }
    return { data, cached: false };
  }

  return {
    readCache,
    writeCache,
    removeCache,
    clearProtectedCache,
    getCacheEpoch,
    fetchWithCache,
  };
}
