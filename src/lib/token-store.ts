import "expo-sqlite/localStorage/install";
import * as SecureStore from "expo-secure-store";
import type { SessionUser } from "./types";

const TOKEN_KEY = "reelflux_session_token";
const TOKEN_EXPIRES_KEY = "reelflux_session_expires";
const PKCE_VERIFIER_KEY = "reelflux_pkce_verifier";
const CACHED_USER_KEY = "reelflux_cached_user";

let loaded = false;
let loadPromise: Promise<string | null> | null = null;
let currentToken: string | null = null;
let currentExpiresAt: string | null = null;
let tokenVersion = 0;

function safeLocalStorage(): Storage | null {
  try {
    return typeof localStorage !== "undefined" ? localStorage : null;
  } catch {
    return null;
  }
}

export function getTokenExpiresAtSync(): string | null {
  return currentExpiresAt;
}

export function getTokenVersion(): number {
  return tokenVersion;
}

export async function ensureTokenLoaded(): Promise<string | null> {
  if (loaded) return currentToken;
  if (!loadPromise) {
    const startVersion = tokenVersion;
    loadPromise = Promise.all([
      SecureStore.getItemAsync(TOKEN_KEY).catch(() => null),
      SecureStore.getItemAsync(TOKEN_EXPIRES_KEY).catch(() => null),
    ])
      .then(([token, expiresAt]) => {
        // Do not overwrite a token that was set or cleared while SecureStore was reading.
        if (tokenVersion === startVersion) {
          currentToken = token && token.length > 0 ? token : null;
          currentExpiresAt = currentToken ? expiresAt : null;
        }
        loaded = true;
        return currentToken;
      })
      .finally(() => {
        loadPromise = null;
      });
  }
  return loadPromise;
}

export async function setStoredToken(token: string, expiresAt?: string | null): Promise<void> {
  tokenVersion += 1;
  loaded = true;
  currentToken = token;
  currentExpiresAt = expiresAt ?? null;
  await SecureStore.setItemAsync(TOKEN_KEY, token);
  if (expiresAt) {
    await SecureStore.setItemAsync(TOKEN_EXPIRES_KEY, expiresAt);
  } else {
    await SecureStore.deleteItemAsync(TOKEN_EXPIRES_KEY).catch(() => {});
  }
}

export function clearStoredToken(): void {
  tokenVersion += 1;
  loaded = true;
  currentToken = null;
  currentExpiresAt = null;
  void SecureStore.deleteItemAsync(TOKEN_KEY).catch(() => {});
  void SecureStore.deleteItemAsync(TOKEN_EXPIRES_KEY).catch(() => {});
}

export function isCurrentTokenVersion(version: number): boolean {
  return version === tokenVersion;
}

export async function savePendingPkceVerifier(verifier: string): Promise<void> {
  await SecureStore.setItemAsync(PKCE_VERIFIER_KEY, verifier);
}

export async function readPendingPkceVerifier(): Promise<string | null> {
  try {
    return await SecureStore.getItemAsync(PKCE_VERIFIER_KEY);
  } catch {
    return null;
  }
}

export async function clearPendingPkceVerifier(): Promise<void> {
  await SecureStore.deleteItemAsync(PKCE_VERIFIER_KEY).catch(() => {});
}

export function readCachedUser(): SessionUser | null {
  const store = safeLocalStorage();
  if (!store) return null;
  try {
    const raw = store.getItem(CACHED_USER_KEY);
    if (!raw) return null;
    const parsed = JSON.parse(raw) as unknown;
    if (
      typeof parsed === "object" &&
      parsed !== null &&
      typeof (parsed as SessionUser).id === "string" &&
      typeof (parsed as SessionUser).email === "string"
    ) {
      const user = parsed as SessionUser;
      return {
        id: user.id,
        name: typeof user.name === "string" ? user.name : user.email,
        email: user.email,
        image: typeof user.image === "string" ? user.image : null,
      };
    }
    store.removeItem(CACHED_USER_KEY);
    return null;
  } catch {
    return null;
  }
}

export function saveCachedUser(user: SessionUser): void {
  const store = safeLocalStorage();
  if (!store) return;
  try {
    store.setItem(CACHED_USER_KEY, JSON.stringify(user));
  } catch {
    // Best effort.
  }
}

export function clearCachedUser(): void {
  const store = safeLocalStorage();
  if (!store) return;
  try {
    store.removeItem(CACHED_USER_KEY);
  } catch {
    // Best effort.
  }
}
