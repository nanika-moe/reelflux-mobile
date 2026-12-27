import { describe, expect, test } from "bun:test";
import type { CatalogCard } from "@/lib/types";
import {
  appendUniquePage,
  dedupeBySlug,
  gridCardWidth,
  gridColumns,
  gridHorizontalPadding,
  parseEpisodeSegment,
  parseSeriesParams,
} from "./grid";

function card(slug: string, title = slug): CatalogCard {
  return {
    slug,
    title,
    poster: `https://example.com/${slug}.jpg`,
    episodesCount: 10,
    rating: "4.5",
    language: "EN",
  };
}

describe("grid helpers", () => {
  test("uses 3 columns on normal and narrow phones and scales up on wide widths", () => {
    expect(gridColumns(320)).toBe(3);
    expect(gridColumns(390)).toBe(3);
    expect(gridColumns(539)).toBe(3);
    expect(gridColumns(540)).toBe(4);
    expect(gridColumns(720)).toBe(5);
    expect(gridColumns(900)).toBe(6);
  });

  test("fits columns and gaps inside the viewport width", () => {
    for (const width of [320, 360, 390, 430, 568, 844, 1024]) {
      const cols = gridColumns(width);
      const pad = gridHorizontalPadding(width);
      const cardW = gridCardWidth(width, cols, pad);
      expect(cardW).toBeGreaterThan(0);
      expect(pad * 2 + cols * cardW + (cols - 1) * 10 <= width).toBe(true);
    }
  });
});

describe("catalog deduplication and paging", () => {
  test("removes duplicate and empty slugs while preserving first occurrence", () => {
    const out = dedupeBySlug([card("a", "First"), card(""), card("b"), card("a", "Second")]);
    expect(out.map((c) => c.slug)).toEqual(["a", "b"]);
    expect(out[0]?.title).toBe("First");
  });

  test("reports zero added items when a page is empty or repeats known slugs", () => {
    const initial = [card("a"), card("b")];
    expect(appendUniquePage(initial, [])).toEqual({ items: initial, addedCount: 0 });
    expect(appendUniquePage(initial, [card("a"), card("b")])).toEqual({
      items: initial,
      addedCount: 0,
    });
    const merged = appendUniquePage(initial, [card("b"), card("c"), card("c")]);
    expect(merged.addedCount).toBe(1);
    expect(merged.items.map((c) => c.slug)).toEqual(["a", "b", "c"]);
  });
});

describe("series route parameter validation", () => {
  test("accepts valid slugs and episode numbers", () => {
    expect(parseSeriesParams("billionaire-wife-2", undefined)).toEqual({
      slug: "billionaire-wife-2",
      episode: 1,
    });
    expect(parseSeriesParams("my-drama", "12")).toEqual({
      slug: "my-drama",
      episode: 12,
    });
    expect(parseSeriesParams(["my-drama", "other"], ["3", "9"])).toEqual({
      slug: "my-drama",
      episode: 3,
    });
  });

  test("rejects invalid slugs and non-positive or malformed episode numbers", () => {
    expect(parseSeriesParams("", "1")).toBeNull();
    expect(parseSeriesParams("Bad_Slug", "1")).toBeNull();
    expect(parseSeriesParams("../etc", "1")).toBeNull();
    expect(parseSeriesParams("a".repeat(201), "1")).toBeNull();
    expect(parseSeriesParams("valid-slug", "0")).toBeNull();
    expect(parseSeriesParams("valid-slug", "-2")).toBeNull();
    expect(parseSeriesParams("valid-slug", "2abc")).toBeNull();
    expect(parseSeriesParams("valid-slug", "1.5")).toBeNull();
  });

  test("parses website episode-<n> path segments", () => {
    expect(parseEpisodeSegment("episode-1")).toBe(1);
    expect(parseEpisodeSegment("episode-42")).toBe(42);
    expect(parseEpisodeSegment("EPISODE-7")).toBe(7);
    expect(parseEpisodeSegment("episode-0")).toBeNull();
    expect(parseEpisodeSegment("ep-4")).toBeNull();
    expect(parseEpisodeSegment("episode-4x")).toBeNull();
  });
});
