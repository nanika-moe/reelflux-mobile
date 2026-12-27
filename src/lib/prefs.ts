import "expo-sqlite/localStorage/install";
import { useSyncExternalStore } from "react";

export type Prefs = {
  autoNext: boolean;
  rate: number;
  muted: boolean;
};

export type PrefKey = keyof Prefs;

const STORAGE_KEY = "reelflux_prefs";

const DEFAULTS: Prefs = {
  autoNext: true,
  rate: 1,
  muted: false,
};

const listeners = new Set<() => void>();
let state: Prefs | null = null;

function store(): Storage | null {
  try {
    return typeof localStorage !== "undefined" ? localStorage : null;
  } catch {
    return null;
  }
}

function readAll(): Prefs {
  if (state) return state;
  const s = store();
  if (!s) {
    state = { ...DEFAULTS };
    return state;
  }
  try {
    const raw = s.getItem(STORAGE_KEY);
    if (!raw) {
      state = { ...DEFAULTS };
      return state;
    }
    const parsed = JSON.parse(raw) as Partial<Prefs>;
    state = {
      autoNext: typeof parsed.autoNext === "boolean" ? parsed.autoNext : DEFAULTS.autoNext,
      rate:
        typeof parsed.rate === "number" && Number.isFinite(parsed.rate) && parsed.rate > 0
          ? parsed.rate
          : DEFAULTS.rate,
      muted: typeof parsed.muted === "boolean" ? parsed.muted : DEFAULTS.muted,
    };
  } catch {
    state = { ...DEFAULTS };
  }
  return state;
}

function subscribe(listener: () => void): () => void {
  listeners.add(listener);
  return () => listeners.delete(listener);
}

export function getPref<K extends PrefKey>(key: K): Prefs[K] {
  return readAll()[key];
}

export function setPref<K extends PrefKey>(key: K, value: Prefs[K]): void {
  const current = readAll();
  if (current[key] === value) return;
  state = { ...current, [key]: value };
  const s = store();
  if (s) {
    try {
      s.setItem(STORAGE_KEY, JSON.stringify(state));
    } catch {
      // Best effort.
    }
  }
  for (const listener of listeners) listener();
}

export function usePref<K extends PrefKey>(key: K): Prefs[K] {
  return useSyncExternalStore(
    subscribe,
    () => getPref(key),
    () => getPref(key),
  );
}
