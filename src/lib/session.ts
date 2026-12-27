import "expo-sqlite/localStorage/install";
import * as Crypto from "expo-crypto";
import * as WebBrowser from "expo-web-browser";
import { useSyncExternalStore } from "react";
import { apiFetchWithMeta, registerUnauthorizedHandler, timeoutSignal } from "./api";
import {
  createSignInCompleter,
  extractCallbackParams,
  loadSessionWithRetry,
} from "./auth-core";
import { bytesToBase64Url, toBase64Url } from "./base64";
import { clearProtectedCache } from "./client-cache";
import { API_URL, SITE_URL, VIEWER_UA } from "./config";
import {
  clearHistoryOnSignOut,
  flushHistoryAsync,
  setActiveHistoryUser,
} from "./history-store";
import {
  clearCachedUser,
  clearPendingPkceVerifier,
  clearStoredToken,
  ensureTokenLoaded,
  getTokenVersion,
  isCurrentTokenVersion,
  readCachedUser,
  readPendingPkceVerifier,
  saveCachedUser,
  savePendingPkceVerifier,
  setStoredToken,
} from "./token-store";
import type { SessionUser } from "./types";

export type Session =
  | { status: "loading"; user: null }
  | { status: "in"; user: SessionUser }
  | { status: "out"; user: null }
  | { status: "error"; user: null; message: string };

export type AuthBusy = "signin" | "signout" | null;

const REDIRECT_URI = "reelflux://auth/callback";
const AUTH_REQUEST_TIMEOUT_MS = 15_000;
const SIGN_OUT_TIMEOUT_MS = 5_000;

const sessionListeners = new Set<() => void>();
const busyListeners = new Set<() => void>();

let sessionState: Session = { status: "loading", user: null };
let busyState: AuthBusy = null;
let sessionLoadId = 0;
let memoryPkceVerifier: string | null = null;
let exchangeStartedForCurrentVerifier = false;

function setSessionState(next: Session): void {
  if (
    sessionState.status === next.status &&
    sessionState.user?.id === next.user?.id &&
    sessionState.user?.name === next.user?.name &&
    sessionState.user?.email === next.user?.email &&
    sessionState.user?.image === next.user?.image &&
    (sessionState.status !== "error" ||
      (next.status === "error" && sessionState.message === next.message))
  ) {
    return;
  }
  sessionState = next;
  setActiveHistoryUser(next.status === "in" ? next.user.id : null);
  for (const listener of sessionListeners) listener();
}

function setBusyState(next: AuthBusy): void {
  if (busyState === next) return;
  busyState = next;
  for (const listener of busyListeners) listener();
}

function subscribeSession(listener: () => void): () => void {
  sessionListeners.add(listener);
  return () => sessionListeners.delete(listener);
}

function subscribeBusy(listener: () => void): () => void {
  busyListeners.add(listener);
  return () => busyListeners.delete(listener);
}

export function getSession(): Session {
  return sessionState;
}

export function useSession(): Session {
  return useSyncExternalStore(subscribeSession, getSession, getSession);
}

export function isAuthBusy(): AuthBusy {
  return busyState;
}

export function useAuthBusy(): AuthBusy {
  return useSyncExternalStore(subscribeBusy, isAuthBusy, isAuthBusy);
}

/**
 * The server refused the token (401). Clear token and protected cache,
 * but KEEP local history and its owner so progress can recover on re-sign-in.
 */
export function dropSession(): void {
  sessionLoadId += 1;
  clearStoredToken();
  clearCachedUser();
  clearProtectedCache();
  setSessionState({ status: "out", user: null });
}

registerUnauthorizedHandler(() => dropSession());

/** App start and retry. Uses cached user for offline start when a token is stored. */
export async function checkSession(): Promise<Session> {
  const reqId = ++sessionLoadId;
  const cachedUser = readCachedUser();
  const token = await ensureTokenLoaded();
  if (reqId !== sessionLoadId) return sessionState;

  if (!token) {
    clearCachedUser();
    setSessionState({ status: "out", user: null });
    return sessionState;
  }

  // Show cached user right away when starting offline or checking in background.
  if (sessionState.status === "loading" && cachedUser) {
    setSessionState({ status: "in", user: cachedUser });
  }

  const startTokenVersion = getTokenVersion();
  const result = await loadSessionWithRetry(async () => {
    const { res } = await apiFetchWithMeta("/api/auth/get-session", {
      headers: { Accept: "application/json" },
      cache: "no-store",
    });
    return res;
  });

  if (reqId !== sessionLoadId || !isCurrentTokenVersion(startTokenVersion)) {
    return sessionState;
  }

  if (result.status === "authenticated") {
    saveCachedUser(result.user);
    setSessionState({ status: "in", user: result.user });
    return sessionState;
  }

  if (result.status === "unauthenticated") {
    dropSession();
    return sessionState;
  }

  if (cachedUser) {
    setSessionState({ status: "in", user: cachedUser });
    return sessionState;
  }
  setSessionState({ status: "error", user: null, message: result.message });
  return sessionState;
}

type ExchangeResponse = {
  token?: string;
  expiresAt?: string;
  user?: { id?: string; name?: string; email?: string; image?: string | null };
  error?: string;
};

async function exchangeOtt(ott: string): Promise<void> {
  exchangeStartedForCurrentVerifier = true;
  const verifier = memoryPkceVerifier ?? (await readPendingPkceVerifier());
  // Any app can open reelflux://auth/callback. Without a sign-in that started here, the token could
  // belong to the account of another person.
  if (!verifier) throw new Error("This sign-in link is no longer valid. Please sign in again.");
  const body = { token: ott, codeVerifier: verifier };

  let res: Response;
  try {
    res = await fetch(`${API_URL}/api/auth/mobile/exchange`, {
      method: "POST",
      headers: {
        "Content-Type": "application/json",
        Accept: "application/json",
        "User-Agent": VIEWER_UA,
      },
      body: JSON.stringify(body),
      credentials: "omit",
      cache: "no-store",
      signal: timeoutSignal(AUTH_REQUEST_TIMEOUT_MS),
    });
  } catch {
    throw new Error("Could not finish sign-in. Check your connection and try again.");
  }

  let data: ExchangeResponse | null = null;
  try {
    data = (await res.json()) as ExchangeResponse;
  } catch {
    data = null;
  }

  if (!res.ok) {
    // Definitive rejection: drop the verifier so a fresh sign-in starts clean.
    if (res.status === 400 || res.status === 401) {
      memoryPkceVerifier = null;
      await clearPendingPkceVerifier();
    }
    throw new Error(data?.error || "Could not finish sign-in. Please try again.");
  }

  const user = data?.user;
  if (!data?.token || !user?.id || !user?.email) {
    throw new Error("Invalid sign-in response from server.");
  }

  const sessionUser: SessionUser = {
    id: user.id,
    name: user.name ?? user.email,
    email: user.email,
    image: user.image ?? null,
  };

  sessionLoadId += 1;
  clearProtectedCache();
  await setStoredToken(data.token, data.expiresAt ?? null);
  memoryPkceVerifier = null;
  exchangeStartedForCurrentVerifier = false;
  await clearPendingPkceVerifier();
  saveCachedUser(sessionUser);
  setSessionState({ status: "in", user: sessionUser });
}

const completeSignInInternal = createSignInCompleter(exchangeOtt);

/**
 * Idempotent callback handler for both WebBrowser.openAuthSessionAsync and
 * Android deep links to `/auth/callback`. Exchanges the same `ott` only once.
 */
export async function completeSignIn(params: {
  ott?: string;
  error?: string;
}): Promise<"ok" | "cancelled"> {
  const result = await completeSignInInternal(params);
  if (result === "cancelled") {
    memoryPkceVerifier = null;
    exchangeStartedForCurrentVerifier = false;
    await clearPendingPkceVerifier();
  }
  return result;
}

export async function signIn(): Promise<"ok" | "cancelled"> {
  if (busyState !== null) return "cancelled";
  setBusyState("signin");
  exchangeStartedForCurrentVerifier = false;
  try {
    const randomBytes = await Crypto.getRandomBytesAsync(32);
    const verifier = bytesToBase64Url(randomBytes);
    const digestBase64 = await Crypto.digestStringAsync(
      Crypto.CryptoDigestAlgorithm.SHA256,
      verifier,
      { encoding: Crypto.CryptoEncoding.BASE64 },
    );
    const challenge = toBase64Url(digestBase64);

    memoryPkceVerifier = verifier;
    await savePendingPkceVerifier(verifier);

    const authUrl = `${SITE_URL}/api/auth/mobile/google?scheme=reelflux&code_challenge=${encodeURIComponent(challenge)}`;
    const result = await WebBrowser.openAuthSessionAsync(authUrl, REDIRECT_URI);

    if (result.type === "success") {
      return await completeSignIn(extractCallbackParams(result.url));
    }

    // On Android, the deep link route may already be exchanging this verifier.
    if (!exchangeStartedForCurrentVerifier && memoryPkceVerifier === verifier) {
      memoryPkceVerifier = null;
      await clearPendingPkceVerifier();
    }
    return "cancelled";
  } finally {
    setBusyState(null);
  }
}

/**
 * Flushes waiting history, calls POST /api/auth/sign-out (no body), then clears
 * token, local history, owner, and protected cache even if the network fails.
 */
export async function signOut(): Promise<void> {
  if (busyState !== null) return;
  setBusyState("signout");
  try {
    await flushHistoryAsync(3_000).catch(() => {});
    const token = await ensureTokenLoaded();
    if (token) {
      try {
        await fetch(`${API_URL}/api/auth/sign-out`, {
          method: "POST",
          headers: {
            Authorization: `Bearer ${token}`,
            "User-Agent": VIEWER_UA,
          },
          credentials: "omit",
          cache: "no-store",
          signal: timeoutSignal(SIGN_OUT_TIMEOUT_MS),
        });
      } catch {
        // Offline or server error: still sign the user out locally.
      }
    }
  } finally {
    sessionLoadId += 1;
    clearStoredToken();
    clearCachedUser();
    clearProtectedCache();
    clearHistoryOnSignOut();
    setSessionState({ status: "out", user: null });
    setBusyState(null);
  }
}
