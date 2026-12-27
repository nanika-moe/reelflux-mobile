import type { SeriesPreview } from "./types";

export const PAGE_1_ALL_IS_PUBLIC = true;

export const LIST_TTL_MS = 12 * 60 * 60 * 1000;
export const SEARCH_TTL_MS = 24 * 60 * 60 * 1000;
export const SERIES_TTL_MS = 30 * 24 * 60 * 60 * 1000;
export const EPISODE_TTL_MS = 6 * 60 * 60 * 1000;

export function mergePreview(
  existing: SeriesPreview | undefined,
  next: SeriesPreview,
): SeriesPreview {
  return {
    title: next.title || existing?.title || "",
    poster: next.poster || existing?.poster || "",
    episodesCount: next.episodesCount > 0 ? next.episodesCount : (existing?.episodesCount ?? 0),
  };
}

const SERIES_PATH_RE = /^\/series\/([a-z0-9-]+)(?:\/episode-(\d+))?\/?$/i;
const REELFLUX_HOST_RE = /^(?:www\.)?reelflux\.nanika\.moe$/i;

function parseEpisodeQuery(search: string): number | null {
  if (!search) return null;
  const query = search.startsWith("?") ? search.slice(1) : search;
  for (const part of query.split("&")) {
    if (!part) continue;
    const eqIdx = part.indexOf("=");
    const key = eqIdx >= 0 ? part.slice(0, eqIdx) : part;
    if (key.toLowerCase() !== "episode") continue;
    const val = eqIdx >= 0 ? part.slice(eqIdx + 1) : "";
    const parsed = parseInt(val, 10);
    if (Number.isFinite(parsed) && parsed >= 1) return parsed;
  }
  return null;
}

function parseSeriesPath(pathname: string, search: string): { slug: string; episode: number } | null {
  const m = SERIES_PATH_RE.exec(pathname);
  if (!m) return null;
  const pathEp = m[2] ? parseInt(m[2], 10) : 0;
  const queryEp = parseEpisodeQuery(search);
  const episode = pathEp >= 1 ? pathEp : queryEp !== null ? queryEp : 1;
  return { slug: m[1].toLowerCase(), episode };
}

/** Parses a pasted reelflux.nanika.moe URL, reelflux:// link, or /series/... path. */
export function parseSeriesLink(text: string): { slug: string; episode: number } | null {
  const trimmed = text.trim();
  if (!trimmed) return null;

  if (trimmed.startsWith("/")) {
    const hashIdx = trimmed.indexOf("#");
    const noHash = hashIdx >= 0 ? trimmed.slice(0, hashIdx) : trimmed;
    const qIdx = noHash.indexOf("?");
    const pathname = qIdx >= 0 ? noHash.slice(0, qIdx) : noHash;
    const search = qIdx >= 0 ? noHash.slice(qIdx) : "";
    return parseSeriesPath(pathname, search);
  }

  // Handle http(s)://reelflux.nanika.moe/series/... and reelflux://series/...
  const customScheme = /^reelflux:\/\/(series\/[^?#]*)(\?[^#]*)?(?:#.*)?$/i.exec(trimmed);
  if (customScheme) {
    return parseSeriesPath(`/${customScheme[1]}`, customScheme[2] ?? "");
  }

  const httpMatch = /^https?:\/\/([^/?#:]+)(?::\d+)?(\/[^?#]*)?(\?[^#]*)?(?:#.*)?$/i.exec(trimmed);
  if (httpMatch && REELFLUX_HOST_RE.test(httpMatch[1])) {
    return parseSeriesPath(httpMatch[2] ?? "/", httpMatch[3] ?? "");
  }

  // Also allow bare host form like "reelflux.nanika.moe/series/my-show/episode-3".
  const bareMatch = /^((?:www\.)?reelflux\.nanika\.moe)(\/[^?#]*)(\?[^#]*)?(?:#.*)?$/i.exec(trimmed);
  if (bareMatch) {
    return parseSeriesPath(bareMatch[2], bareMatch[3] ?? "");
  }

  return null;
}
