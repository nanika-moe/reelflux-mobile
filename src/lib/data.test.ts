import { describe, expect, test } from "bun:test";
import { createSignInCompleter, extractCallbackParams, loadSessionWithRetry } from "./auth-core";
import { bytesToBase64, bytesToBase64Url, decodeBase64Flexible } from "./base64";
import { createCache, PUBLIC_CATALOG_CACHE_KEY, type CacheStore } from "./cache-core";
import { mergePreview, parseSeriesLink } from "./catalog-core";
import { formatTime } from "./format";
import {
  applyConfirmations,
  applyEpisodeRecord,
  claimHistoryForUser,
  computeResumeSeconds,
  HISTORY_LIMIT,
  HISTORY_OWNER_KEY,
  HISTORY_STORAGE_KEY,
  LEGACY_HISTORY_KEY,
  loadHistory,
  mergeHistory,
} from "./history-core";
import { posterSources, resizedPosterUrl } from "./poster";
import { isEpisodeStreamStale, streamExpirySeconds } from "./stream-expiry";
import type { SeriesInfo, SyncedHistoryItem, WatchHistoryItem } from "./types";

function makeMemoryStore(): CacheStore {
  const map = new Map<string, string>();
  return {
    getItem: (key) => map.get(key) ?? null,
    setItem: (key, value) => {
      map.set(key, value);
    },
    removeItem: (key) => {
      map.delete(key);
    },
    key: (index) => [...map.keys()][index] ?? null,
    get length() {
      return map.size;
    },
  };
}

function makeLocalItem(overrides: Partial<WatchHistoryItem> & { slug: string }): WatchHistoryItem {
  return {
    title: overrides.slug,
    poster: "https://cdn.example.com/p.jpg",
    episodeNumber: 1,
    episodesCount: 10,
    watched: [1],
    resumeSeconds: 0,
    updatedAt: 1000,
    ...overrides,
  };
}

function makeRemoteItem(
  overrides: Partial<SyncedHistoryItem> & { slug: string },
): SyncedHistoryItem {
  return {
    title: overrides.slug,
    poster: "https://cdn.example.com/p.jpg",
    episodeNumber: 1,
    episodesCount: 10,
    watched: [1],
    resumeSeconds: 0,
    updatedAt: 5000,
    deleted: false,
    ...overrides,
  };
}

describe("mergeHistory", () => {
  test("live unsynced local change beats newer server copy", () => {
    const local = [makeLocalItem({ slug: "a", episodeNumber: 4, updatedAt: 2000, synced: false })];
    const remote = [makeRemoteItem({ slug: "a", episodeNumber: 2, updatedAt: 9999 })];
    const { merged, upload } = mergeHistory(local, remote, 2000);
    expect(upload.map((x) => x.slug)).toEqual(["a"]);
    expect(merged[0].episodeNumber).toBe(4);
  });

  test("pre-session unsynced item loses when server moved ahead", () => {
    const local = [
      makeLocalItem({ slug: "a", episodeNumber: 3, updatedAt: 100, serverAt: 500, synced: false }),
    ];
    const remote = [makeRemoteItem({ slug: "a", episodeNumber: 7, updatedAt: 800 })];
    const { merged, upload } = mergeHistory(local, remote, 2000);
    expect(upload).toEqual([]);
    expect(merged[0].episodeNumber).toBe(7);
    expect(merged[0].synced).toBe(true);
    expect(merged[0].serverAt).toBe(800);
  });

  test("pre-session unsynced item uploads when server version matches serverAt", () => {
    const local = [
      makeLocalItem({ slug: "a", episodeNumber: 5, updatedAt: 100, serverAt: 500, synced: false }),
    ];
    const remote = [makeRemoteItem({ slug: "a", episodeNumber: 2, updatedAt: 500 })];
    const { merged, upload } = mergeHistory(local, remote, 2000);
    expect(upload.map((x) => x.slug)).toEqual(["a"]);
    expect(merged[0].episodeNumber).toBe(5);
  });

  test("pre-session unsynced item revives a deleted server entry", () => {
    const local = [
      makeLocalItem({ slug: "a", episodeNumber: 2, updatedAt: 100, serverAt: 500, synced: false }),
    ];
    const remote = [makeRemoteItem({ slug: "a", deleted: true, updatedAt: 900 })];
    const { merged, upload } = mergeHistory(local, remote, 2000);
    expect(upload.map((x) => x.slug)).toEqual(["a"]);
    expect(merged[0].slug).toBe("a");
  });

  test("synced local item disappears if server deleted or dropped it", () => {
    const local = [
      makeLocalItem({ slug: "deleted", synced: true, serverAt: 100 }),
      makeLocalItem({ slug: "gone", synced: true, serverAt: 100 }),
    ];
    const remote = [makeRemoteItem({ slug: "deleted", deleted: true, updatedAt: 200 })];
    const { merged, upload } = mergeHistory(local, remote, 2000);
    expect(upload).toEqual([]);
    expect(merged).toEqual([]);
  });

  test("uploads precede server entries ordered newest-first and cap at HISTORY_LIMIT", () => {
    const local = [makeLocalItem({ slug: "local-new", updatedAt: 3000, synced: false })];
    const remote = Array.from({ length: 20 }, (_, i) =>
      makeRemoteItem({ slug: `s-${i}`, updatedAt: i * 10 }),
    );
    const { merged } = mergeHistory(local, remote, 2000);
    expect(merged.length).toBe(HISTORY_LIMIT);
    expect(merged[0].slug).toBe("local-new");
    expect(merged[1].slug).toBe("s-19");
    expect(merged[2].slug).toBe("s-18");
  });
});

describe("claimHistoryForUser & history helpers", () => {
  test("discards local history belonging to a different account", () => {
    const store = makeMemoryStore();
    store.setItem(HISTORY_OWNER_KEY, "user-a");
    store.setItem(HISTORY_STORAGE_KEY, JSON.stringify([makeLocalItem({ slug: "a" })]));
    store.setItem(LEGACY_HISTORY_KEY, JSON.stringify([makeLocalItem({ slug: "legacy" })]));

    const claimed = claimHistoryForUser(store, "user-b", [makeLocalItem({ slug: "a" })]);
    expect(claimed.discardedOtherOwner).toBe(true);
    expect(claimed.items).toEqual([]);
    expect(store.getItem(HISTORY_OWNER_KEY)).toBe("user-b");
    expect(store.getItem(HISTORY_STORAGE_KEY)).toBeNull();
    expect(store.getItem(LEGACY_HISTORY_KEY)).toBeNull();
  });

  test("keeps local history for the same account after expired session", () => {
    const store = makeMemoryStore();
    const items = [makeLocalItem({ slug: "a", synced: false })];
    store.setItem(HISTORY_OWNER_KEY, "user-a");
    store.setItem(HISTORY_STORAGE_KEY, JSON.stringify(items));

    const claimed = claimHistoryForUser(store, "user-a", items);
    expect(claimed.discardedOtherOwner).toBe(false);
    expect(claimed.items).toEqual(items);
  });

  test("claims unowned legacy history on first sign-in and migrates key", () => {
    const store = makeMemoryStore();
    const items = [makeLocalItem({ slug: "legacy-show" })];
    store.setItem(LEGACY_HISTORY_KEY, JSON.stringify(items));

    const loaded = loadHistory(store);
    expect(loaded).toEqual(items);
    expect(store.getItem(LEGACY_HISTORY_KEY)).toBeNull();
    expect(store.getItem(HISTORY_STORAGE_KEY)).not.toBeNull();

    const claimed = claimHistoryForUser(store, "user-a", loaded);
    expect(claimed.discardedOtherOwner).toBe(false);
    expect(claimed.items).toEqual(items);
    expect(store.getItem(HISTORY_OWNER_KEY)).toBe("user-a");
  });

  test("applyConfirmations keeps synced false when item changed after upload started", () => {
    const prev = [
      makeLocalItem({ slug: "changed", updatedAt: 200, synced: false }),
      makeLocalItem({ slug: "same", updatedAt: 100, synced: false }),
    ];
    const { next, changed } = applyConfirmations(prev, [
      { slug: "changed", version: 100, serverAt: 900 },
      { slug: "same", version: 100, serverAt: 900 },
    ]);
    expect(changed).toBe(true);
    expect(next[0].synced).toBe(false);
    expect(next[0].serverAt).toBe(900);
    expect(next[1].synced).toBe(true);
    expect(next[1].serverAt).toBe(900);
  });

  test("applyEpisodeRecord preserves resumeSeconds on same episode and resets on switch", () => {
    const series: SeriesInfo = {
      slug: "show",
      bookId: "b1",
      title: "Show",
      poster: "https://cdn.example.com/s.jpg",
      description: "",
      rating: null,
      genres: [],
      source: null,
      episodes: [1, 2, 3],
      firstSerial: 1,
    };
    const start = [makeLocalItem({ slug: "show", title: "Show", poster: series.poster, episodesCount: 3, episodeNumber: 2, resumeSeconds: 42, watched: [1, 2] })];
    const same = applyEpisodeRecord(start, series, 2, 2000);
    expect(same.changed).toBeNull();
    expect(same.next).toBe(start);

    const switched = applyEpisodeRecord(start, series, 3, 2000);
    expect(switched.changed?.episodeNumber).toBe(3);
    expect(switched.changed?.resumeSeconds).toBe(0);
    expect(switched.changed?.watched).toEqual([1, 2, 3]);
  });

  test("computeResumeSeconds zeroes early positions and near-end positions", () => {
    expect(computeResumeSeconds(4.9, 100)).toBe(0);
    expect(computeResumeSeconds(5.7, 100)).toBe(5);
    expect(computeResumeSeconds(92.1, 100)).toBe(0);
    expect(computeResumeSeconds(91.9, 100)).toBe(91);
    expect(computeResumeSeconds(NaN, 100)).toBe(0);
  });
});

describe("streamExpirySeconds & isEpisodeStreamStale", () => {
  test("parses exp, expires, auth_key, SigV4, hex wsTime/txTime, and CloudFront Policy", () => {
    expect(streamExpirySeconds("https://cdn.example.com/v.m3u8?exp=1700000000")).toBe(1700000000);
    expect(streamExpirySeconds("https://cdn.example.com/v.m3u8?Expires=1700000123")).toBe(1700000123);
    expect(streamExpirySeconds("https://cdn.example.com/v.m3u8?auth_key=1700000456-0-0-abc")).toBe(1700000456);
    expect(
      streamExpirySeconds(
        "https://s3.example.com/v.mp4?X-Amz-Date=20260101T000000Z&X-Amz-Expires=3600",
      ),
    ).toBe(Date.UTC(2026, 0, 1, 1, 0, 0) / 1000);
    expect(streamExpirySeconds("https://cdn.example.com/v.m3u8?wsTime=65a00000")).toBe(0x65a00000);
    expect(streamExpirySeconds("https://cdn.example.com/v.m3u8?txTime=65a00001")).toBe(0x65a00001);

    // CloudFront Policy uses `-`, `~`, and `_` (padding).
    const policyJson = JSON.stringify({
      Statement: [{ Condition: { DateLessThan: { "AWS:EpochTime": 1750000000 } } }],
    });
    const cfPolicy = btoa(policyJson).replace(/\+/g, "-").replace(/=/g, "_").replace(/\//g, "~");
    expect(streamExpirySeconds(`https://cf.example.com/v.m3u8?Policy=${cfPolicy}`)).toBe(1750000000);

    expect(streamExpirySeconds("https://cdn.example.com/plain.m3u8")).toBeNull();
  });

  test("marks URLs stale within 2 minutes of expiry", () => {
    const now = 1_700_000_000_000;
    expect(isEpisodeStreamStale(null, now)).toBe(true);
    expect(isEpisodeStreamStale("https://cdn.example.com/plain.m3u8", now)).toBe(false);
    expect(isEpisodeStreamStale("https://cdn.example.com/v.m3u8?exp=1700000119", now)).toBe(true);
    expect(isEpisodeStreamStale("https://cdn.example.com/v.m3u8?exp=1700000120", now)).toBe(false);
  });
});

describe("createCache", () => {
  test("expires stale entries and clears corrupt JSON envelopes", () => {
    let now = 1_000;
    const store = makeMemoryStore();
    const cache = createCache(() => store, { now: () => now });

    cache.writeCache("k1", { ok: true });
    expect(cache.readCache("k1", 500)).toEqual({ ok: true });

    now = 1_500;
    expect(cache.readCache("k1", 500)).toBeNull();
    expect(store.getItem("reelflux_cache:k1")).toBeNull();

    store.setItem("reelflux_cache:bad", "{not-json");
    expect(cache.readCache("bad", 5_000)).toBeNull();
    expect(store.getItem("reelflux_cache:bad")).toBeNull();
  });

  test("prunes oldest entries when exceeding maxEntries", () => {
    let now = 1_000;
    const store = makeMemoryStore();
    const cache = createCache(() => store, { maxEntries: 3, now: () => now });

    cache.writeCache("a", 1);
    now += 10;
    cache.writeCache("b", 2);
    now += 10;
    cache.writeCache("c", 3);
    now += 10;
    cache.writeCache("d", 4);

    expect(cache.readCache("a", 10_000)).toBeNull();
    expect(cache.readCache("b", 10_000)).toBe(2);
    expect(cache.readCache("c", 10_000)).toBe(3);
    expect(cache.readCache("d", 10_000)).toBe(4);
  });

  test("prunes oldest entries when exceeding maxBytes and drops legacy prefix", () => {
    let now = 1_000;
    const store = makeMemoryStore();
    store.setItem("dramatip_lite_cache:old", "x");
    const cache = createCache(() => store, { maxEntries: 10, maxBytes: 120, now: () => now });

    cache.writeCache("k1", "a".repeat(35));
    now += 10;
    cache.writeCache("k2", "b".repeat(35));

    expect(store.getItem("dramatip_lite_cache:old")).toBeNull();
    expect(cache.readCache("k1", 10_000)).toBeNull();
    expect(cache.readCache("k2", 10_000)).toBe("b".repeat(35));
  });

  test("clearProtectedCache preserves public catalog and blocks pre-clear writes via epoch", async () => {
    const store = makeMemoryStore();
    const cache = createCache(() => store);
    cache.writeCache("list:all:1", { results: [{ slug: "public" }] });
    cache.writeCache("series:secret", { slug: "secret" });

    let resolveFetch!: (res: Response) => void;
    const inflight = cache.fetchWithCache<{ slug: string }>(
      "/api/series/late",
      "series:late",
      60_000,
      () => new Promise<Response>((resolve) => { resolveFetch = resolve; }),
    );

    cache.clearProtectedCache();
    expect(store.getItem(PUBLIC_CATALOG_CACHE_KEY)).not.toBeNull();
    expect(cache.readCache("series:secret", 60_000)).toBeNull();

    resolveFetch(new Response(JSON.stringify({ slug: "late" }), { status: 200 }));
    const res = await inflight;
    expect(res.data).toEqual({ slug: "late" });
    expect(cache.readCache("series:late", 60_000)).toBeNull();
  });

  test("skips reading and writing cache when isStale returns true", async () => {
    const store = makeMemoryStore();
    const cache = createCache(() => store);
    cache.writeCache("ep2:b:1", { url: "old-stale" });

    let calls = 0;
    const result = await cache.fetchWithCache<{ url: string }>(
      "/api/episode/b/1",
      "ep2:b:1",
      60_000,
      async () => {
        calls += 1;
        return new Response(JSON.stringify({ url: "still-stale" }), { status: 200 });
      },
      { isStale: () => true },
    );

    expect(calls).toBe(1);
    expect(result.cached).toBe(false);
    expect(cache.readCache("ep2:b:1", 60_000)).toEqual({ url: "old-stale" });
  });
});

describe("parseSeriesLink & mergePreview", () => {
  test("parses supported link forms and defaults episode to 1", () => {
    expect(parseSeriesLink("/series/my-show")).toEqual({ slug: "my-show", episode: 1 });
    expect(parseSeriesLink("/series/My-Show/episode-7/")).toEqual({ slug: "my-show", episode: 7 });
    expect(parseSeriesLink("/series/my-show?episode=12")).toEqual({ slug: "my-show", episode: 12 });
    expect(parseSeriesLink("https://reelflux.nanika.moe/series/my-show/episode-3?x=1#t")).toEqual({
      slug: "my-show",
      episode: 3,
    });
    expect(parseSeriesLink("reelflux://series/my-show?episode=5")).toEqual({
      slug: "my-show",
      episode: 5,
    });
    expect(parseSeriesLink("reelflux.nanika.moe/series/my-show/episode-2")).toEqual({
      slug: "my-show",
      episode: 2,
    });
  });

  test("rejects non-reelflux hosts and invalid paths", () => {
    expect(parseSeriesLink("https://evil.example.com/series/my-show")).toBeNull();
    expect(parseSeriesLink("/series/bad_slug")).toBeNull();
    expect(parseSeriesLink("/archive")).toBeNull();
    expect(parseSeriesLink("   ")).toBeNull();
    expect(parseSeriesLink("/series/my-show/episode-0")).toEqual({ slug: "my-show", episode: 1 });
  });

  test("mergePreview keeps existing non-empty values", () => {
    expect(
      mergePreview(
        { title: "Old", poster: "https://a.test/p.jpg", episodesCount: 10 },
        { title: "", poster: "", episodesCount: 0 },
      ),
    ).toEqual({ title: "Old", poster: "https://a.test/p.jpg", episodesCount: 10 });
  });
});

describe("posterSources", () => {
  test("tries the resized image, then the original", () => {
    const url = "https://cdn.example.com/poster.jpg";
    expect(posterSources(url, 360)).toEqual([resizedPosterUrl(url, 360), url]);
  });

  test("keeps only wsrv.nl cache try for unreachable hosts or expired x-expires", () => {
    const blocked = "https://res.chartdrama.com/cover.jpg";
    expect(posterSources(blocked, 360)).toEqual([resizedPosterUrl(blocked, 360)]);
    const expired = "https://tiktok.example.com/c.jpg?x-expires=1700000000";
    expect(posterSources(expired, 360, 1_700_000_001_000)).toEqual([
      resizedPosterUrl(expired, 360),
    ]);
    const valid = "https://tiktok.example.com/c.jpg?x-expires=1700000500";
    expect(posterSources(valid, 360, 1_700_000_001_000).length).toBe(2);
    expect(posterSources("http://insecure.example.com/a.jpg", 360)).toEqual([]);
  });
});

describe("auth-core", () => {
  test("completeSignIn is idempotent for concurrent and repeated calls with the same ott", async () => {
    let calls = 0;
    let release!: () => void;
    const complete = createSignInCompleter(async () => {
      calls += 1;
      await new Promise<void>((resolve) => {
        release = resolve;
      });
    });

    const p1 = complete({ ott: "same-token" });
    const p2 = complete({ ott: "same-token" });
    release();
    expect(await Promise.all([p1, p2])).toEqual(["ok", "ok"]);
    expect(calls).toBe(1);

    expect(await complete({ ott: "same-token" })).toBe("ok");
    expect(calls).toBe(1);
  });

  test("completeSignIn allows retry after transient failure and handles errors/cancel", async () => {
    let attempts = 0;
    const complete = createSignInCompleter(async () => {
      attempts += 1;
      if (attempts === 1) throw new Error("offline");
    });

    await expect(complete({ ott: "retry-ott" })).rejects.toThrow("offline");
    expect(await complete({ ott: "retry-ott" })).toBe("ok");
    expect(attempts).toBe(2);
    expect(await complete({ error: "access_denied" })).toBe("cancelled");
    await expect(complete({ error: "server_error" })).rejects.toThrow("server_error");
    expect(await complete({})).toBe("cancelled");
  });

  test("extractCallbackParams decodes ott and error", () => {
    expect(extractCallbackParams("reelflux://auth/callback?ott=abc%2B123")).toEqual({
      ott: "abc+123",
      error: undefined,
    });
    expect(extractCallbackParams("reelflux://auth/callback?error=unauthorized#frag")).toEqual({
      ott: undefined,
      error: "unauthorized",
    });
  });

  test("loadSessionWithRetry retries once on 5xx/429/network and stops on 401", async () => {
    let n = 0;
    const okAfterRetry = await loadSessionWithRetry(
      async () => {
        n += 1;
        if (n === 1) return new Response(null, { status: 503 });
        return new Response(JSON.stringify({ user: { id: "u1", email: "a@b.c", name: null } }), {
          status: 200,
        });
      },
      async () => {},
    );
    expect(n).toBe(2);
    expect(okAfterRetry).toEqual({
      status: "authenticated",
      user: { id: "u1", email: "a@b.c", name: "a@b.c", image: null },
    });

    let authCalls = 0;
    const unauth = await loadSessionWithRetry(
      async () => {
        authCalls += 1;
        return new Response(null, { status: 401 });
      },
      async () => {},
    );
    expect(authCalls).toBe(1);
    expect(unauth).toEqual({ status: "unauthenticated", user: null });
  });
});

describe("base64 & formatTime", () => {
  test("encodes and decodes base64/base64url accurately", () => {
    const sample = new Uint8Array([0, 1, 2, 251, 252, 253, 254, 255]);
    expect(bytesToBase64(sample)).toBe("AAEC+/z9/v8=");
    expect(bytesToBase64Url(sample)).toBe("AAEC-_z9_v8");
    expect(decodeBase64Flexible("aGVsbG8td29ybGQ")).toBe("hello-world");
    expect(decodeBase64Flexible("AAEC-_z9_v8")).toBe(
      String.fromCharCode(0, 1, 2, 251, 252, 253, 254, 255),
    );
    expect(decodeBase64Flexible("SGVsbG8=")).toBe("Hello");
  });

  test("formatTime handles edge cases", () => {
    expect(formatTime(-5)).toBe("0:00");
    expect(formatTime(NaN)).toBe("0:00");
    expect(formatTime(Infinity)).toBe("0:00");
    expect(formatTime(5)).toBe("0:05");
    expect(formatTime(125.9)).toBe("2:05");
  });
});
