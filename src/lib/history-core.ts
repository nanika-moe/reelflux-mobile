import type { SeriesInfo, SyncedHistoryItem, WatchHistoryItem } from "./types";

export const HISTORY_STORAGE_KEY = "reelflux_history";
export const HISTORY_OWNER_KEY = "reelflux_history_owner";
export const LEGACY_HISTORY_KEY = "dramatip_lite_history_v2";
export const HISTORY_LIMIT = 16;

// Positions this early are not worth resuming; this close to the end counts as finished.
export const RESUME_MIN_SECONDS = 5;
export const RESUME_END_MARGIN_SECONDS = 8;

export type HistoryStore = {
  getItem(key: string): string | null;
  setItem(key: string, value: string): void;
  removeItem(key: string): void;
};

export type ClaimedHistory = {
  items: WatchHistoryItem[];
  discardedOtherOwner: boolean;
};

export type HistoryUpload = Omit<SyncedHistoryItem, "updatedAt">;

export type HistoryChange = {
  upload: HistoryUpload;
  /** The local `updatedAt` this change was made from. */
  version: number;
};

export type HistoryConfirmation = {
  slug: string;
  version: number;
  serverAt: number;
};

export type HistoryMerge = {
  merged: WatchHistoryItem[];
  upload: WatchHistoryItem[];
};

export function recordHistoryOwner(store: HistoryStore | null, userId: string): void {
  if (!userId || !store) return;
  try {
    store.setItem(HISTORY_OWNER_KEY, userId);
  } catch {
    // Best effort.
  }
}

export function clearHistoryOwner(store: HistoryStore | null): void {
  if (!store) return;
  try {
    store.removeItem(HISTORY_OWNER_KEY);
  } catch {
    // Best effort.
  }
}

export function clearLocalHistory(store: HistoryStore | null): void {
  if (!store) return;
  try {
    store.removeItem(HISTORY_STORAGE_KEY);
    store.removeItem(LEGACY_HISTORY_KEY);
  } catch {
    // Best effort.
  }
}

export function loadHistory(store: HistoryStore | null): WatchHistoryItem[] {
  if (!store) return [];
  try {
    let raw = store.getItem(HISTORY_STORAGE_KEY);
    if (raw === null) {
      raw = store.getItem(LEGACY_HISTORY_KEY);
      if (raw !== null) {
        store.setItem(HISTORY_STORAGE_KEY, raw);
        store.removeItem(LEGACY_HISTORY_KEY);
      }
    }
    if (!raw) return [];
    const parsed = JSON.parse(raw) as unknown;
    return Array.isArray(parsed) ? (parsed as WatchHistoryItem[]) : [];
  } catch {
    return [];
  }
}

export function replaceHistory(
  store: HistoryStore | null,
  items: WatchHistoryItem[],
  ownerId?: string,
): WatchHistoryItem[] {
  if (store) {
    try {
      store.setItem(HISTORY_STORAGE_KEY, JSON.stringify(items));
      if (ownerId) recordHistoryOwner(store, ownerId);
    } catch {
      // Best effort.
    }
  }
  return items;
}

export function claimHistoryForUser(
  store: HistoryStore | null,
  userId: string,
  local: WatchHistoryItem[],
): ClaimedHistory {
  if (!store) return { items: local, discardedOtherOwner: false };
  try {
    const owner = store.getItem(HISTORY_OWNER_KEY);
    if (owner !== null && owner !== "" && owner !== userId) {
      store.removeItem(HISTORY_STORAGE_KEY);
      store.removeItem(LEGACY_HISTORY_KEY);
      store.setItem(HISTORY_OWNER_KEY, userId);
      return { items: [], discardedOtherOwner: true };
    }
    store.setItem(HISTORY_OWNER_KEY, userId);
    return { items: local, discardedOtherOwner: false };
  } catch {
    return { items: local, discardedOtherOwner: false };
  }
}

export function historyChange(item: WatchHistoryItem, deleted = false): HistoryChange {
  return {
    upload: {
      slug: item.slug,
      title: item.title,
      poster: item.poster,
      episodeNumber: item.episodeNumber,
      episodesCount: item.episodesCount,
      watched: item.watched ?? [],
      resumeSeconds: item.resumeSeconds ?? 0,
      deleted,
    },
    version: item.updatedAt ?? 0,
  };
}

/**
 * Local changes the server has not confirmed go up when they were made at or after `liveSince`
 * (this app session). Older ones, such as a save whose reply never arrived, go up only if the
 * server copy is still the one they started from, or the server copy is a removal. Otherwise
 * the server copy wins.
 */
export function mergeHistory(
  local: WatchHistoryItem[],
  remote: SyncedHistoryItem[],
  liveSince: number,
): HistoryMerge {
  const remoteBySlug = new Map(remote.map((item) => [item.slug, item]));
  const upload: WatchHistoryItem[] = [];
  const kept = new Set<string>();

  for (const item of local) {
    if (item.synced) continue;
    const server = remoteBySlug.get(item.slug);
    const stale =
      item.updatedAt < liveSince &&
      server !== undefined &&
      !server.deleted &&
      server.updatedAt !== item.serverAt;
    if (stale) continue;
    upload.push(item);
    kept.add(item.slug);
  }

  const fromServer: WatchHistoryItem[] = [];
  for (const item of [...remote].sort((a, b) => b.updatedAt - a.updatedAt)) {
    if (item.deleted || kept.has(item.slug)) continue;
    const { deleted: _deleted, ...entry } = item;
    fromServer.push({ ...entry, serverAt: item.updatedAt, synced: true });
  }

  // Uploads come first: the server stamps them as the newest.
  return { merged: [...upload, ...fromServer].slice(0, HISTORY_LIMIT), upload };
}

export function computeResumeSeconds(seconds: number, duration: number): number {
  if (!Number.isFinite(seconds) || seconds < RESUME_MIN_SECONDS) return 0;
  const finished = duration > 0 && duration - seconds < RESUME_END_MARGIN_SECONDS;
  return finished ? 0 : Math.floor(seconds);
}

export function applyEpisodeRecord(
  prev: WatchHistoryItem[],
  series: SeriesInfo,
  episodeNumber: number,
  now = Date.now(),
): { next: WatchHistoryItem[]; changed: WatchHistoryItem | null } {
  const existing = prev.find((x) => x.slug === series.slug);
  const prevWatched = existing?.watched ?? [];
  const watched = prevWatched.includes(episodeNumber)
    ? prevWatched
    : [...prevWatched, episodeNumber];
  const top = prev[0];
  if (
    top &&
    top === existing &&
    top.episodeNumber === episodeNumber &&
    watched === prevWatched &&
    top.title === series.title &&
    top.poster === series.poster &&
    top.episodesCount === series.episodes.length
  ) {
    return { next: prev, changed: null };
  }
  const item: WatchHistoryItem = {
    slug: series.slug,
    title: series.title,
    poster: series.poster,
    episodeNumber,
    episodesCount: series.episodes.length,
    watched,
    resumeSeconds: existing?.episodeNumber === episodeNumber ? existing.resumeSeconds : 0,
    updatedAt: now,
    serverAt: existing?.serverAt,
    synced: false,
  };
  const next = [item, ...prev.filter((x) => x.slug !== series.slug)].slice(0, HISTORY_LIMIT);
  return { next, changed: item };
}

export function applyConfirmations(
  prev: WatchHistoryItem[],
  confirmed: HistoryConfirmation[],
): { next: WatchHistoryItem[]; changed: boolean } {
  let changed = false;
  const next = prev.map((entry) => {
    const match = confirmed.find((c) => c.slug === entry.slug);
    if (!match) return entry;
    changed = true;
    return {
      ...entry,
      serverAt: match.serverAt,
      synced: entry.updatedAt === match.version ? true : entry.synced,
    };
  });
  return { next: changed ? next : prev, changed };
}
