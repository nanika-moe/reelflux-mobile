import type { SessionUser } from "./types";

export type SessionLoadResult =
  | { status: "authenticated"; user: SessionUser }
  | { status: "unauthenticated"; user: null }
  | { status: "error"; user: null; message: string };

type SessionPayload = {
  user?: { id?: string; name?: string; email?: string; image?: string | null };
} | null;

const SESSION_ERROR_MESSAGE = "Could not verify your session. Check your connection and try again.";
const RETRY_DELAY_MS = 350;

function isRetryableStatus(status: number): boolean {
  return status >= 500 || status === 429;
}

function defaultWait(ms: number): Promise<void> {
  return new Promise((resolve) => setTimeout(resolve, ms));
}

/** Checks `/api/auth/get-session` with one automatic retry on network error, 429, or 5xx. */
export async function loadSessionWithRetry(
  requestSession: () => Promise<Response>,
  wait: (ms: number) => Promise<void> = defaultWait,
): Promise<SessionLoadResult> {
  for (let attempt = 0; attempt < 2; attempt++) {
    let res: Response;
    try {
      res = await requestSession();
    } catch {
      if (attempt === 0) {
        await wait(RETRY_DELAY_MS);
        continue;
      }
      return { status: "error", user: null, message: SESSION_ERROR_MESSAGE };
    }

    if (res.status === 401 || res.status === 403) {
      return { status: "unauthenticated", user: null };
    }

    if (isRetryableStatus(res.status)) {
      if (attempt === 0) {
        await wait(RETRY_DELAY_MS);
        continue;
      }
      return { status: "error", user: null, message: SESSION_ERROR_MESSAGE };
    }

    if (!res.ok) {
      return { status: "error", user: null, message: SESSION_ERROR_MESSAGE };
    }

    let payload: SessionPayload;
    try {
      payload = (await res.json()) as SessionPayload;
    } catch {
      return { status: "error", user: null, message: SESSION_ERROR_MESSAGE };
    }

    const user = payload?.user;
    if (user && user.id && user.email) {
      return {
        status: "authenticated",
        user: {
          id: user.id,
          name: user.name ?? user.email,
          email: user.email,
          image: user.image ?? null,
        },
      };
    }
    return { status: "unauthenticated", user: null };
  }
  return { status: "error", user: null, message: SESSION_ERROR_MESSAGE };
}

export function extractCallbackParams(url: string): { ott?: string; error?: string } {
  const hashIdx = url.indexOf("#");
  const withoutHash = hashIdx >= 0 ? url.slice(0, hashIdx) : url;
  const qIdx = withoutHash.indexOf("?");
  if (qIdx < 0) return {};
  const query = withoutHash.slice(qIdx + 1);
  let ott: string | undefined;
  let error: string | undefined;
  for (const part of query.split("&")) {
    if (!part) continue;
    const eqIdx = part.indexOf("=");
    const key = eqIdx >= 0 ? part.slice(0, eqIdx) : part;
    const rawVal = eqIdx >= 0 ? part.slice(eqIdx + 1) : "";
    let val: string;
    try {
      val = decodeURIComponent(rawVal.replace(/\+/g, " "));
    } catch {
      val = rawVal;
    }
    if (key === "ott" && val) ott = val;
    if (key === "error" && val) error = val;
  }
  return { ott, error };
}

/**
 * Ensures the same OTT delivered by both WebBrowser and an Android deep link is
 * exchanged only once. Concurrent callers share the same in-flight promise.
 */
export function createSignInCompleter(
  exchange: (ott: string) => Promise<void>,
): (params: { ott?: string; error?: string }) => Promise<"ok" | "cancelled"> {
  const completed = new Set<string>();
  const inflight = new Map<string, Promise<"ok" | "cancelled">>();

  return (params) => {
    if (params.error) {
      if (params.error === "access_denied" || params.error === "cancelled") {
        return Promise.resolve("cancelled");
      }
      return Promise.reject(new Error(`Sign-in failed (${params.error}).`));
    }
    const ott = params.ott?.trim();
    if (!ott) {
      return Promise.resolve("cancelled");
    }
    if (completed.has(ott)) {
      return Promise.resolve("ok");
    }
    const existing = inflight.get(ott);
    if (existing) return existing;

    const promise = exchange(ott)
      .then((): "ok" => {
        completed.add(ott);
        return "ok";
      })
      .finally(() => {
        inflight.delete(ott);
      });
    inflight.set(ott, promise);
    return promise;
  };
}
