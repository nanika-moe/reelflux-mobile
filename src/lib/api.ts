import { API_URL, VIEWER_UA } from "./config";
import { ApiError, UnauthorizedError } from "./errors";
import { ensureTokenLoaded, getTokenVersion, isCurrentTokenVersion } from "./token-store";

export { ApiError, UnauthorizedError };

const DEFAULT_TIMEOUT_MS = 15_000;

let unauthorizedHandler: (() => void) | null = null;

export function registerUnauthorizedHandler(handler: (() => void) | null): void {
  unauthorizedHandler = handler;
}

export function notifyUnauthorizedIfCurrent(usedToken: string | null, tokenVersion: number): void {
  if (!usedToken) return;
  if (!isCurrentTokenVersion(tokenVersion)) return;
  unauthorizedHandler?.();
}

/** A signal that aborts after `ms`, or when `parent` aborts. */
export function timeoutSignal(ms: number, parent?: AbortSignal): AbortSignal {
  const controller = new AbortController();
  const abort = () => controller.abort();
  const timer = setTimeout(abort, ms);
  if (parent?.aborted) abort();
  parent?.addEventListener("abort", abort, { once: true });
  controller.signal.addEventListener("abort", () => clearTimeout(timer), { once: true });
  return controller.signal;
}

export type ApiFetchInit = RequestInit & { timeoutMs?: number };

export type ApiFetchMeta = {
  res: Response;
  usedToken: string | null;
  tokenVersion: number;
};

export async function apiFetchWithMeta(path: string, init: ApiFetchInit = {}): Promise<ApiFetchMeta> {
  if (!path.startsWith("/api/")) {
    throw new Error(`API path must start with "/api/": ${path}`);
  }
  const token = await ensureTokenLoaded();
  const version = getTokenVersion();
  const { timeoutMs = DEFAULT_TIMEOUT_MS, signal: parentSignal, headers: rawHeaders, ...rest } = init;
  const headers = new Headers(rawHeaders);
  if (token) {
    headers.set("Authorization", `Bearer ${token}`);
  }
  if (!headers.has("User-Agent")) {
    headers.set("User-Agent", VIEWER_UA);
  }
  try {
    const res = await fetch(`${API_URL}${path}`, {
      ...rest,
      headers,
      credentials: "omit",
      cache: rest.cache ?? "no-store",
      signal: timeoutSignal(timeoutMs, parentSignal ?? undefined),
    });
    return { res, usedToken: token, tokenVersion: version };
  } catch (err) {
    if (err instanceof ApiError) throw err;
    const message = err instanceof Error ? err.message : "Network request failed";
    throw new ApiError(message || "Network request failed", 0);
  }
}

/** `path` starts with "/api/". Adds bearer token and VIEWER_UA; does not throw on HTTP status. */
export async function apiFetch(path: string, init: ApiFetchInit = {}): Promise<Response> {
  const { res } = await apiFetchWithMeta(path, init);
  return res;
}

/** `path` starts with "/api/". 401 => UnauthorizedError, other non-2xx => ApiError. */
export async function apiJson<T>(path: string, init: ApiFetchInit = {}): Promise<T> {
  const { res, usedToken, tokenVersion } = await apiFetchWithMeta(path, init);
  if (res.status === 401) {
    notifyUnauthorizedIfCurrent(usedToken, tokenVersion);
    throw new UnauthorizedError(`401 for ${path}`);
  }
  if (!res.ok) {
    throw new ApiError(`${res.status} for ${path}`, res.status);
  }
  return (await res.json()) as T;
}
