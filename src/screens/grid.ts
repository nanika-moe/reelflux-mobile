import type { CatalogCard } from "@/lib/types";

export const GRID_GAP = 10;
export const SLUG_PATTERN = /^[a-z0-9-]{1,200}$/;
const EPISODE_SEGMENT_PATTERN = /^episode-(\d+)$/i;

export function gridColumns(width: number): number {
  if (width >= 900) return 6;
  if (width >= 720) return 5;
  if (width >= 540) return 4;
  return 3;
}

export function gridHorizontalPadding(width: number): number {
  return width < 360 ? 12 : 16;
}

export function gridCardWidth(width: number, columns: number, pad: number): number {
  const usable = Math.max(0, width - pad * 2 - GRID_GAP * (columns - 1));
  return Math.floor(usable / columns);
}

export function dedupeBySlug(items: CatalogCard[]): CatalogCard[] {
  const seen = new Set<string>();
  const out: CatalogCard[] = [];
  for (const item of items) {
    if (!item.slug || seen.has(item.slug)) continue;
    seen.add(item.slug);
    out.push(item);
  }
  return out;
}

export function appendUniquePage(
  current: CatalogCard[],
  incoming: CatalogCard[],
): { items: CatalogCard[]; addedCount: number } {
  if (incoming.length === 0) return { items: current, addedCount: 0 };
  const seen = new Set<string>();
  for (const item of current) seen.add(item.slug);
  const additions: CatalogCard[] = [];
  for (const item of incoming) {
    if (!item.slug || seen.has(item.slug)) continue;
    seen.add(item.slug);
    additions.push(item);
  }
  if (additions.length === 0) return { items: current, addedCount: 0 };
  return { items: [...current, ...additions], addedCount: additions.length };
}

export function firstParam(value: string | string[] | undefined): string | undefined {
  return Array.isArray(value) ? value[0] : value;
}

export function parseSeriesParams(
  rawSlug: string | string[] | undefined,
  rawEpisode: string | string[] | undefined,
): { slug: string; episode: number } | null {
  const slug = firstParam(rawSlug)?.trim() ?? "";
  if (!SLUG_PATTERN.test(slug)) return null;
  const epStr = firstParam(rawEpisode);
  let episode = 1;
  if (epStr !== undefined && epStr !== "") {
    if (!/^\d+$/.test(epStr)) return null;
    const parsed = Number.parseInt(epStr, 10);
    if (!Number.isSafeInteger(parsed) || parsed < 1) return null;
    episode = parsed;
  }
  return { slug, episode };
}

export function parseEpisodeSegment(segment: string | string[] | undefined): number | null {
  const value = firstParam(segment)?.trim() ?? "";
  const match = value.match(EPISODE_SEGMENT_PATTERN);
  if (!match) return null;
  const parsed = Number.parseInt(match[1], 10);
  if (!Number.isSafeInteger(parsed) || parsed < 1) return null;
  return parsed;
}

export function formatArchivedDate(ms: number): string {
  if (!Number.isFinite(ms)) return "";
  const date = new Date(ms);
  const sameYear = date.getFullYear() === new Date().getFullYear();
  return date.toLocaleDateString(undefined, {
    day: "numeric",
    month: "short",
    year: sameYear ? undefined : "numeric",
  });
}
