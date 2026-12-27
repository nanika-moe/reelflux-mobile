import {
  LIST_TTL_MS,
  mergePreview,
  SEARCH_TTL_MS,
  SERIES_TTL_MS,
} from "./catalog-core";
import { fetchWithCache, readCache } from "./client-cache";
import type { CatalogCard, SeriesInfo, SeriesPreview } from "./types";

export {
  EPISODE_TTL_MS,
  LIST_TTL_MS,
  PAGE_1_ALL_IS_PUBLIC,
  parseSeriesLink,
  SEARCH_TTL_MS,
  SERIES_TTL_MS,
} from "./catalog-core";

const MAX_PREVIEWS = 400;
const previews = new Map<string, SeriesPreview>();

export function rememberPreview(slug: string, p: SeriesPreview): void {
  if (!slug) return;
  const existing = previews.get(slug);
  if (!existing && previews.size >= MAX_PREVIEWS) {
    const oldest = previews.keys().next().value;
    if (oldest !== undefined) previews.delete(oldest);
  }
  previews.set(slug, mergePreview(existing, p));
}

export function previewOf(slug: string): SeriesPreview | null {
  return previews.get(slug) ?? null;
}

function rememberCardPreviews(cards: CatalogCard[]): void {
  for (const card of cards) {
    rememberPreview(card.slug, {
      title: card.title,
      poster: card.poster,
      episodesCount: card.episodesCount ?? 0,
    });
  }
}

export function peekList(category: string, page: number): CatalogCard[] | null {
  const data = readCache<{ results: CatalogCard[] }>(`list:${category}:${page}`, LIST_TTL_MS);
  return data ? (data.results ?? []) : null;
}

export function peekSeries(slug: string): SeriesInfo | null {
  return readCache<SeriesInfo>(`series:${slug}`, SERIES_TTL_MS);
}

export async function getList(
  category: string,
  page: number,
  opts?: { refresh?: boolean },
): Promise<CatalogCard[]> {
  const { data } = await fetchWithCache<{ results: CatalogCard[] }>(
    `/api/list?category=${encodeURIComponent(category)}&page=${page}`,
    `list:${category}:${page}`,
    LIST_TTL_MS,
    { refresh: opts?.refresh },
  );
  const results = data.results ?? [];
  rememberCardPreviews(results);
  return results;
}

export async function searchSeries(q: string): Promise<CatalogCard[]> {
  const trimmed = q.trim();
  if (!trimmed) return [];
  const { data } = await fetchWithCache<{ results: CatalogCard[] }>(
    `/api/search?q=${encodeURIComponent(trimmed)}`,
    `search:${trimmed.toLowerCase()}`,
    SEARCH_TTL_MS,
  );
  const results = data.results ?? [];
  rememberCardPreviews(results);
  return results;
}

export async function getSeries(slug: string, opts?: { refresh?: boolean }): Promise<SeriesInfo> {
  const { data } = await fetchWithCache<SeriesInfo>(
    `/api/series/${encodeURIComponent(slug)}`,
    `series:${slug}`,
    SERIES_TTL_MS,
    { refresh: opts?.refresh },
  );
  rememberPreview(slug, {
    title: data.title,
    poster: data.poster,
    episodesCount: data.episodes.length,
  });
  return data;
}
