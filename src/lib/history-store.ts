import "expo-sqlite/localStorage/install";
import { useSyncExternalStore } from "react";
import { apiFetchWithMeta, apiJson, notifyUnauthorizedIfCurrent } from "./api";
import {
  applyConfirmations,
  applyEpisodeRecord,
  claimHistoryForUser,
  clearHistoryOwner,
  clearLocalHistory,
  computeResumeSeconds,
  HISTORY_LIMIT,
  historyChange,
  loadHistory,
  mergeHistory,
  recordHistoryOwner,
  replaceHistory,
  type HistoryChange,
  type HistoryConfirmation,
} from "./history-core";
import type {
  ArchivedHistoryItem,
  SeriesInfo,
  SyncedHistoryItem,
  WatchHistoryItem,
} from "./types";

const DEFERRED_PUSH_MS = 30_000;
const APP_STARTED_AT = Date.now();
const EMPTY_HISTORY: WatchHistoryItem[] = [];

function store(): Storage | null {
  try {
    return typeof localStorage !== "undefined" ? localStorage : null;
  } catch {
    return null;
  }
}

const listeners = new Set<() => void>();
let activeUserId: string | null = null;
let snapshot: WatchHistoryItem[] = EMPTY_HISTORY;

const deferred = new Map<string, HistoryChange>();
let lastPushAt = 0;
let syncRunId = 0;
let syncSubscribers = 0;

function emit(): void {
  for (const listener of listeners) listener();
}

function subscribe(listener: () => void): () => void {
  listeners.add(listener);
  return () => listeners.delete(listener);
}

function getSnapshot(): WatchHistoryItem[] {
  return activeUserId ? snapshot : EMPTY_HISTORY;
}

function setSnapshot(next: WatchHistoryItem[]): void {
  if (next === snapshot) return;
  snapshot = next;
  emit();
}

function currentOwnerId(): string | undefined {
  return activeUserId ?? undefined;
}

function confirmLocal(confirmed: HistoryConfirmation[], ownerId: string): void {
  if (activeUserId !== ownerId || confirmed.length === 0) return;
  const s = store();
  const prev = loadHistory(s);
  const { next, changed } = applyConfirmations(prev, confirmed);
  if (changed) {
    replaceHistory(s, next, ownerId);
    setSnapshot(next);
  }
}

function queueChanges(changes: HistoryChange[]): HistoryChange[] {
  for (const change of changes) {
    const waiting = deferred.get(change.upload.slug);
    if (!waiting || waiting.version <= change.version) {
      deferred.set(change.upload.slug, change);
    }
  }
  if (deferred.size === 0) return [];
  const batch = [...deferred.values()];
  deferred.clear();
  lastPushAt = Date.now();
  return batch;
}

async function sendBatch(
  batch: HistoryChange[],
  ownerId: string,
  runId: number,
  timeoutMs?: number,
): Promise<void> {
  if (batch.length === 0) return;
  try {
    const { res, usedToken, tokenVersion } = await apiFetchWithMeta("/api/history", {
      method: "PUT",
      headers: { "content-type": "application/json" },
      body: JSON.stringify({ items: batch.map((change) => change.upload) }),
      ...(timeoutMs ? { timeoutMs } : {}),
    });
    if (res.status === 401) {
      notifyUnauthorizedIfCurrent(usedToken, tokenVersion);
      return;
    }
    if (!res.ok) return;
    if (runId !== syncRunId || activeUserId !== ownerId) return;
    const data = (await res.json()) as { items: { slug: string; updatedAt: number }[] };
    const stamps = new Map(data.items.map((item) => [item.slug, item.updatedAt]));
    const confirmed: HistoryConfirmation[] = [];
    for (const change of batch) {
      const serverAt = stamps.get(change.upload.slug);
      if (serverAt !== undefined) {
        confirmed.push({ slug: change.upload.slug, version: change.version, serverAt });
      }
    }
    confirmLocal(confirmed, ownerId);
  } catch {
    // Offline or timed out; entries stay unconfirmed for the next merge.
  }
}

function pushHistory(changes: HistoryChange[]): void {
  const ownerId = activeUserId;
  if (!ownerId) return;
  const batch = queueChanges(changes);
  if (batch.length === 0) return;
  void sendBatch(batch, ownerId, syncRunId);
}

function deferHistoryPush(change: HistoryChange): void {
  if (!activeUserId) return;
  deferred.set(change.upload.slug, change);
  if (Date.now() - lastPushAt >= DEFERRED_PUSH_MS) {
    pushHistory([]);
  }
}

async function fetchRemoteHistory(): Promise<SyncedHistoryItem[]> {
  const data = await apiJson<{ items: SyncedHistoryItem[] }>("/api/history");
  return data.items;
}

function claimForCurrentUser(userId: string): WatchHistoryItem[] {
  const s = store();
  const claimed = claimHistoryForUser(s, userId, loadHistory(s));
  if (claimed.discardedOtherOwner) {
    clearLocalHistory(s);
    recordHistoryOwner(s, userId);
    setSnapshot([]);
    return [];
  }
  recordHistoryOwner(s, userId);
  setSnapshot(claimed.items);
  return claimed.items;
}

async function runSync(ownerId: string, runId: number): Promise<void> {
  try {
    const remote = await fetchRemoteHistory();
    if (runId !== syncRunId || activeUserId !== ownerId) return;
    const s = store();
    const local = claimHistoryForUser(s, ownerId, loadHistory(s));
    if (local.discardedOtherOwner) {
      clearLocalHistory(s);
      setSnapshot([]);
    }
    const { merged, upload } = mergeHistory(local.items, remote, APP_STARTED_AT);
    replaceHistory(s, merged, ownerId);
    setSnapshot(merged);
    pushHistory(upload.map((item) => historyChange(item)));
  } catch {
    // UnauthorizedError already notified dropSession if the token is still current.
    // On network failure, keep the local list until the next sync.
  }
}

/** Internal: called by session.ts when auth state changes. */
export function setActiveHistoryUser(userId: string | null): void {
  if (activeUserId === userId) return;
  syncRunId += 1;
  deferred.clear();
  activeUserId = userId;
  if (!userId) {
    snapshot = EMPTY_HISTORY;
    emit();
    return;
  }
  claimForCurrentUser(userId);
  if (syncSubscribers > 0) {
    void runSync(userId, syncRunId);
  }
}

/** Internal: called by session.ts on explicit sign-out after flushing waiting saves. */
export function clearHistoryOnSignOut(): void {
  syncRunId += 1;
  deferred.clear();
  const s = store();
  clearLocalHistory(s);
  clearHistoryOwner(s);
  activeUserId = null;
  snapshot = EMPTY_HISTORY;
  emit();
}

/** Internal: best-effort flush before sign-out clears local history. */
export async function flushHistoryAsync(timeoutMs = 3_000): Promise<void> {
  const ownerId = activeUserId;
  if (!ownerId) return;
  const batch = queueChanges([]);
  if (batch.length === 0) return;
  await sendBatch(batch, ownerId, syncRunId, timeoutMs);
}

/** Local watch history, newest first; returns [] when signed out. */
export function useHistory(): WatchHistoryItem[] {
  return useSyncExternalStore(subscribe, getSnapshot, getSnapshot);
}

export function historyItem(slug: string): WatchHistoryItem | null {
  if (!activeUserId) return null;
  return snapshot.find((x) => x.slug === slug) ?? null;
}

export function recordEpisode(series: SeriesInfo, episode: number): void {
  const ownerId = currentOwnerId();
  const s = store();
  const prev = loadHistory(s);
  const { next, changed } = applyEpisodeRecord(prev, series, episode);
  if (!changed) {
    if (ownerId) recordHistoryOwner(s, ownerId);
    return;
  }
  replaceHistory(s, next, ownerId);
  if (ownerId) setSnapshot(next);
  pushHistory([historyChange(changed)]);
}

export function readResumeSeconds(slug: string, episode: number): number {
  const item = loadHistory(store()).find((x) => x.slug === slug);
  return item?.episodeNumber === episode ? (item.resumeSeconds ?? 0) : 0;
}

export function saveResumeSeconds(
  slug: string,
  episode: number,
  seconds: number,
  duration: number,
  syncNow: boolean,
): void {
  const s = store();
  const ownerId = currentOwnerId();
  const history = loadHistory(s);
  const idx = history.findIndex((x) => x.slug === slug);
  const item = idx >= 0 ? history[idx] : undefined;
  const resumeSeconds = computeResumeSeconds(seconds, duration);
  if (item && item.episodeNumber === episode && item.resumeSeconds !== resumeSeconds) {
    const updated: WatchHistoryItem = {
      ...item,
      resumeSeconds,
      updatedAt: Date.now(),
      synced: false,
    };
    const next = history.slice(0, HISTORY_LIMIT);
    next[idx] = updated;
    replaceHistory(s, next, ownerId);
    if (ownerId) setSnapshot(next);
    if (!syncNow) {
      deferHistoryPush(historyChange(updated));
      return;
    }
    pushHistory([historyChange(updated)]);
  } else if (syncNow) {
    // Nothing new, but a deferred save may still be waiting to go out.
    pushHistory([]);
  }
}

/** Removes a series from local history and moves it to the archive on the server. */
export function removeFromHistory(slug: string): void {
  const s = store();
  const ownerId = currentOwnerId();
  const prev = loadHistory(s);
  const removed = prev.find((x) => x.slug === slug);
  const next = prev.filter((x) => x.slug !== slug);
  replaceHistory(s, next, ownerId);
  if (ownerId) setSnapshot(next);
  if (removed) {
    pushHistory([historyChange({ ...removed, updatedAt: Date.now() }, true)]);
  }
}

/** Starts history sync for the signed-in account. Returns a stop function. */
export function startHistorySync(): () => void {
  syncSubscribers += 1;
  const ownerId = activeUserId;
  if (ownerId) {
    claimForCurrentUser(ownerId);
    void runSync(ownerId, syncRunId);
  }
  let stopped = false;
  return () => {
    if (stopped) return;
    stopped = true;
    syncSubscribers = Math.max(0, syncSubscribers - 1);
    if (syncSubscribers === 0) {
      syncRunId += 1;
      deferred.clear();
    }
  };
}

/** Re-syncs with the server, e.g. when the app returns to the foreground. */
export async function syncHistoryNow(): Promise<void> {
  const ownerId = activeUserId;
  if (!ownerId) return;
  await runSync(ownerId, syncRunId);
}

/** Sends any waiting position saves, e.g. when the app goes to the background. */
export function flushHistory(): void {
  pushHistory([]);
}

export async function fetchArchive(): Promise<ArchivedHistoryItem[]> {
  const data = await apiJson<{ items: ArchivedHistoryItem[] }>("/api/history/archive");
  return data.items;
}
