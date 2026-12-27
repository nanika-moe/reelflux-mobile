import { router } from "expo-router";
import { Archive, LogIn, Play, RefreshCw, Star } from "lucide-react-native";
import { type ReactElement, useEffect, useRef, useState } from "react";
import {
  ActivityIndicator,
  FlatList,
  Pressable,
  RefreshControl,
  ScrollView,
  StyleSheet,
  useWindowDimensions,
  View,
} from "react-native";
import { useSafeAreaInsets } from "react-native-safe-area-context";
import { UnauthorizedError } from "@/lib/api";
import { getList, getSeries, peekList, peekSeries, rememberPreview } from "@/lib/catalog";
import { CATEGORIES } from "@/lib/config";
import { formatTime } from "@/lib/format";
import { removeFromHistory, syncHistoryNow, useHistory } from "@/lib/history-store";
import { errorText } from "@/lib/errors";
import { checkSession, useSession } from "@/lib/session";
import type { CatalogCard, SeriesInfo, WatchHistoryItem } from "@/lib/types";
import { SessionErrorBanner } from "@/ui/Brand";
import { Button } from "@/ui/Button";
import { FeaturedCard } from "@/ui/FeaturedCard";
import { PosterCard } from "@/ui/PosterCard";
import { SectionHeading } from "@/ui/SectionHeading";
import { EmptyState, ErrorState, Skeleton } from "@/ui/States";
import { colors, gutter, radius } from "@/ui/theme";
import { Txt } from "@/ui/Txt";
import { useAuthPrompt } from "./auth-prompt";
import {
  appendUniquePage,
  dedupeBySlug,
  GRID_GAP,
  gridCardWidth,
  gridColumns,
  gridHorizontalPadding,
} from "./grid";

const FEATURED_CATEGORY = "all";
const CONTINUE_CARD_WIDTH = 132;

function rememberCards(items: CatalogCard[]) {
  for (const card of items) {
    rememberPreview(card.slug, {
      title: card.title,
      poster: card.poster,
      episodesCount: card.episodesCount ?? 0,
    });
  }
}

export function HomeScreen(): ReactElement {
  const { width } = useWindowDimensions();
  const insets = useSafeAreaInsets();
  const session = useSession();
  const history = useHistory();
  const { promptSignIn, requireAuth } = useAuthPrompt();

  const safeLeft = insets.left;
  const safeRight = insets.right;
  const pad = gridHorizontalPadding(width - safeLeft - safeRight);
  const columns = gridColumns(width - safeLeft - safeRight);
  const cardWidth = gridCardWidth(width - safeLeft - safeRight, columns, pad);
  const padLeft = safeLeft + pad;
  const padRight = safeRight + pad;
  const signedIn = session.status === "in";
  const userId = session.status === "in" ? session.user.id : null;

  const [category, setCategory] = useState(FEATURED_CATEGORY);
  const activeCategory = session.status === "out" ? FEATURED_CATEGORY : category;
  const [cards, setCards] = useState<CatalogCard[] | null>(() => {
    const cached = peekList(FEATURED_CATEGORY, 1);
    return cached ? dedupeBySlug(cached) : null;
  });
  const [listError, setListError] = useState<string | null>(null);
  const [page, setPage] = useState(1);
  const [hasMore, setHasMore] = useState(true);
  const [loadingMore, setLoadingMore] = useState(false);
  const [moreError, setMoreError] = useState(false);
  const [refreshing, setRefreshing] = useState(false);

  const [featured, setFeatured] = useState<{
    card: CatalogCard;
    series: SeriesInfo | null;
  } | null | undefined>(() => {
    const cached = peekList(FEATURED_CATEGORY, 1);
    const first = cached?.find((c) => c.poster.startsWith("https://"));
    if (!first) return undefined;
    return { card: first, series: peekSeries(first.slug) };
  });

  const listReqIdRef = useRef(0);
  const moreInFlightRef = useRef(false);
  const categoryRef = useRef(activeCategory);
  const cardsRef = useRef<CatalogCard[]>(cards ?? []);

  useEffect(() => {
    categoryRef.current = activeCategory;
  }, [activeCategory]);

  useEffect(() => {
    cardsRef.current = cards ?? [];
  }, [cards]);

  const applyFirstPage = (
    cat: string,
    data: CatalogCard[],
  ) => {
    const deduped = dedupeBySlug(data);
    rememberCards(deduped);
    setCards(deduped);
    setPage(1);
    setHasMore(deduped.length > 0);
    setListError(null);
    if (cat === FEATURED_CATEGORY) {
      const first = deduped.find((c) => c.poster.startsWith("https://"));
      setFeatured((prev) => {
        if (!first) return null;
        if (prev && prev.card.slug === first.slug) {
          return { card: first, series: prev.series ?? peekSeries(first.slug) };
        }
        return { card: first, series: peekSeries(first.slug) };
      });
    }
  };

  const loadFirstPage = async (cat: string, opts?: { refresh?: boolean }) => {
    const reqId = ++listReqIdRef.current;
    moreInFlightRef.current = false;
    setLoadingMore(false);
    setMoreError(false);
    setListError(null);

    if (!opts?.refresh) {
      const cached = peekList(cat, 1);
      setCards(cached ? dedupeBySlug(cached) : null);
    }

    try {
      const data = await getList(cat, 1, opts);
      if (reqId !== listReqIdRef.current) return;
      applyFirstPage(cat, data);
    } catch (err) {
      if (reqId !== listReqIdRef.current) return;
      if (err instanceof UnauthorizedError) {
        if (cat !== FEATURED_CATEGORY) {
          setCategory(FEATURED_CATEGORY);
        }
        promptSignIn({
          reason: "Your session expired. Sign in to explore the full catalog.",
        });
        return;
      }
      setListError(errorText(err));
      if (cat === FEATURED_CATEGORY) {
        setFeatured((prev) => (prev === undefined ? null : prev));
      }
    }
  };

  useEffect(() => {
    const reqId = ++listReqIdRef.current;
    moreInFlightRef.current = false;
    let cancelled = false;

    getList(activeCategory, 1)
      .then((data) => {
        if (cancelled || reqId !== listReqIdRef.current) return;
        const deduped = dedupeBySlug(data);
        rememberCards(deduped);
        setCards(deduped);
        setPage(1);
        setHasMore(deduped.length > 0);
        setListError(null);
        setLoadingMore(false);
        setMoreError(false);
        if (activeCategory === FEATURED_CATEGORY) {
          const first = deduped.find((c) => c.poster.startsWith("https://"));
          setFeatured((prev) => {
            if (!first) return null;
            if (prev && prev.card.slug === first.slug) {
              return { card: first, series: prev.series ?? peekSeries(first.slug) };
            }
            return { card: first, series: peekSeries(first.slug) };
          });
        }
      })
      .catch((err) => {
        if (cancelled || reqId !== listReqIdRef.current) return;
        if (err instanceof UnauthorizedError) {
          if (activeCategory !== FEATURED_CATEGORY) {
            setCategory(FEATURED_CATEGORY);
          }
          return;
        }
        setListError(errorText(err));
        if (activeCategory === FEATURED_CATEGORY) {
          setFeatured((prev) => (prev === undefined ? null : prev));
        }
      });

    return () => {
      cancelled = true;
    };
  }, [activeCategory]);

  // Ensure featured is populated even when the user starts on another category later.
  useEffect(() => {
    if (featured !== undefined) return;
    let cancelled = false;
    getList(FEATURED_CATEGORY, 1)
      .then((data) => {
        if (cancelled) return;
        rememberCards(data);
        const first = data.find((c) => c.poster.startsWith("https://"));
        setFeatured(first ? { card: first, series: peekSeries(first.slug) } : null);
      })
      .catch(() => {
        if (!cancelled) setFeatured((prev) => (prev === undefined ? null : prev));
      });
    return () => {
      cancelled = true;
    };
  }, [featured]);

  // Fetch featured synopsis only while signed in so signed-out launch makes zero 401 requests.
  const featuredSlug = featured?.card.slug ?? null;
  useEffect(() => {
    if (!userId || !featuredSlug) return;
    let cancelled = false;
    getSeries(featuredSlug)
      .then((series) => {
        if (cancelled) return;
        rememberPreview(series.slug, {
          title: series.title,
          poster: series.poster,
          episodesCount: series.episodes.length,
        });
        setFeatured((prev) =>
          prev && prev.card.slug === featuredSlug ? { ...prev, series } : prev,
        );
      })
      .catch(() => {
        // The card works without the synopsis.
      });
    return () => {
      cancelled = true;
    };
  }, [userId, featuredSlug]);

  const loadNextPage = async () => {
    if (!signedIn || !hasMore || moreInFlightRef.current || !cards || cards.length === 0) {
      return;
    }
    const reqId = listReqIdRef.current;
    const targetCategory = categoryRef.current;
    const nextPage = page + 1;
    moreInFlightRef.current = true;
    setLoadingMore(true);
    setMoreError(false);

    try {
      const incoming = await getList(targetCategory, nextPage);
      if (reqId !== listReqIdRef.current) return;
      rememberCards(incoming);
      const { items, addedCount } = appendUniquePage(cardsRef.current, incoming);
      cardsRef.current = items;
      setCards(items);
      if (incoming.length === 0 || addedCount === 0) {
        setHasMore(false);
      } else {
        setPage(nextPage);
      }
    } catch (err) {
      if (reqId !== listReqIdRef.current) return;
      if (err instanceof UnauthorizedError) {
        promptSignIn({
          reason: "Your session expired. Sign in to browse more dramas.",
        });
        return;
      }
      setMoreError(true);
    } finally {
      if (reqId === listReqIdRef.current) {
        moreInFlightRef.current = false;
        setLoadingMore(false);
      }
    }
  };

  const handleRefresh = async () => {
    setRefreshing(true);
    try {
      const tasks: Promise<unknown>[] = [loadFirstPage(activeCategory, { refresh: true })];
      if (activeCategory !== FEATURED_CATEGORY) {
        tasks.push(
          getList(FEATURED_CATEGORY, 1, { refresh: true })
            .then((data) => {
              rememberCards(data);
              const first = data.find((c) => c.poster.startsWith("https://"));
              setFeatured(
                first ? { card: first, series: peekSeries(first.slug) } : null,
              );
            })
            .catch(() => {}),
        );
      }
      if (signedIn) {
        tasks.push(syncHistoryNow().catch(() => {}));
      }
      await Promise.allSettled(tasks);
    } finally {
      setRefreshing(false);
    }
  };

  const openSeries = (
    slug: string,
    episode: number,
    preview: { title: string; poster: string; episodesCount?: number },
  ) => {
    rememberPreview(slug, {
      title: preview.title,
      poster: preview.poster,
      episodesCount: preview.episodesCount ?? 0,
    });
    if (!requireAuth({ slug, episode, title: preview.title, poster: preview.poster })) {
      return;
    }
    router.push({
      pathname: "/series/[slug]",
      params: { slug, episode: String(episode) },
    });
  };

  const selectCategory = (catId: string) => {
    if (catId !== FEATURED_CATEGORY && !signedIn) {
      promptSignIn({
        reason: "Sign in to filter by category and browse the full catalog.",
        onSuccess: () => {
          const cached = peekList(catId, 1);
          setCards(cached ? dedupeBySlug(cached) : null);
          setListError(null);
          setCategory(catId);
        },
      });
      return;
    }
    if (catId === activeCategory) return;
    const cached = peekList(catId, 1);
    setCards(cached ? dedupeBySlug(cached) : null);
    setListError(null);
    setLoadingMore(false);
    setMoreError(false);
    setCategory(catId);
  };

  const activeLabel = CATEGORIES.find((c) => c.id === activeCategory)?.label ?? "Catalog";
  const showContinue = signedIn && history.length > 0;
  const browseAside =
    cards === null && !listError
      ? "Loading…"
      : cards
        ? `${cards.length} ${cards.length === 1 ? "title" : "titles"}`
        : undefined;

  const listHeader = (
    <View style={[styles.headerContent, { paddingLeft: padLeft, paddingRight: padRight }]}>
      <View style={styles.topBar}>
        <View style={styles.brand}>
          <Play size={18} color={colors.accent} fill={colors.accent} />
          <Txt style={styles.brandName} maxFontSizeMultiplier={1.3}>
            Reelflux
          </Txt>
        </View>
        {session.status === "out" ? (
          <Pressable
            onPress={() => promptSignIn()}
            accessibilityRole="button"
            accessibilityLabel="Sign in"
            style={({ pressed }) => [styles.signInPill, pressed && styles.signInPillPressed]}
          >
            <LogIn size={14} color={colors.accent} />
            <Txt style={styles.signInPillText} maxFontSizeMultiplier={1.25}>
              Sign in
            </Txt>
          </Pressable>
        ) : null}
      </View>

      {session.status === "error" ? (
        <SessionErrorBanner
          message={session.message}
          onRetry={() => void checkSession()}
          style={styles.sectionGap}
        />
      ) : null}

      {showContinue ? (
        <View style={styles.section}>
          <SectionHeading
            title="Continue Watching"
            aside={
              <Pressable
                onPress={() => router.navigate("/archive")}
                accessibilityRole="button"
                accessibilityLabel="Open Archive"
                hitSlop={8}
                style={({ pressed }) => [styles.archiveLink, pressed && styles.pressed]}
              >
                <Archive size={13} color={colors.text2} />
                <Txt style={styles.archiveLinkText} maxFontSizeMultiplier={1.25}>
                  Archive
                </Txt>
              </Pressable>
            }
          />
          <FlatList<WatchHistoryItem>
            horizontal
            data={history}
            keyExtractor={(item) => item.slug}
            showsHorizontalScrollIndicator={false}
            contentContainerStyle={styles.continueRow}
            renderItem={({ item }) => {
              const progress =
                item.episodesCount > 0
                  ? Math.min(100, (item.episodeNumber / item.episodesCount) * 100)
                  : 0;
              const resumeLabel =
                item.resumeSeconds && item.resumeSeconds > 0
                  ? ` · ${formatTime(item.resumeSeconds)}`
                  : "";
              return (
                <PosterCard
                  title={item.title}
                  poster={item.poster}
                  posterWidth={280}
                  subtitle={`EP ${item.episodeNumber} / ${item.episodesCount}${resumeLabel}`}
                  progress={progress}
                  onPress={() =>
                    openSeries(item.slug, item.episodeNumber, {
                      title: item.title,
                      poster: item.poster,
                      episodesCount: item.episodesCount,
                    })
                  }
                  onRemove={() => removeFromHistory(item.slug)}
                  removeLabel="Move to archive"
                  style={styles.continueCard}
                />
              );
            }}
          />
        </View>
      ) : null}

      {featured !== null ? (
        <View style={styles.section}>
          <SectionHeading title="Featured" aside="Newest" />
          {featured ? (
            <FeaturedCard
              card={featured.card}
              series={signedIn ? featured.series : null}
              onPress={() =>
                openSeries(featured.card.slug, 1, {
                  title: featured.card.title,
                  poster: featured.series?.poster || featured.card.poster,
                  episodesCount:
                    featured.series?.episodes.length ?? featured.card.episodesCount ?? 0,
                })
              }
            />
          ) : (
            <Skeleton style={styles.featuredSkeleton} />
          )}
        </View>
      ) : null}

      <View style={styles.section}>
        <SectionHeading title="Browse" aside={browseAside} />
        <ScrollView
          horizontal
          showsHorizontalScrollIndicator={false}
          contentContainerStyle={[styles.chips, { paddingLeft: padLeft, paddingRight: padRight }]}
          style={{ marginLeft: -padLeft, marginRight: -padRight }}
        >
          {CATEGORIES.map((cat) => {
            const active = cat.id === activeCategory;
            return (
              <Pressable
                key={cat.id}
                onPress={() => selectCategory(cat.id)}
                accessibilityRole="button"
                accessibilityState={{ selected: active }}
                style={({ pressed }) => [
                  styles.chip,
                  active && styles.chipActive,
                  pressed && styles.chipPressed,
                ]}
              >
                <Txt
                  style={[styles.chipText, active && styles.chipTextActive]}
                  numberOfLines={1}
                  maxFontSizeMultiplier={1.3}
                >
                  {cat.label}
                </Txt>
              </Pressable>
            );
          })}
        </ScrollView>
      </View>

      {cards === null && !listError ? (
        <View style={styles.skeletonGrid}>
          {Array.from({ length: columns * 3 }).map((_, idx) => (
            <View key={idx} style={{ width: cardWidth }}>
              <Skeleton style={styles.skeletonPoster} />
              <Skeleton style={styles.skeletonLine} />
            </View>
          ))}
        </View>
      ) : null}
    </View>
  );

  const listEmpty =
    listError && (!cards || cards.length === 0) ? (
      <ErrorState
        title="Couldn’t load dramas."
        message={listError}
        onRetry={() => void loadFirstPage(activeCategory, { refresh: true })}
      />
    ) : cards !== null && cards.length === 0 ? (
      <EmptyState
        title={`No dramas in ${activeLabel} yet`}
        message="Try another category, or search by title."
      />
    ) : null;

  const listFooter = (
    <View style={[styles.footer, { paddingLeft: padLeft, paddingRight: padRight }]}>
      {loadingMore ? (
        <View style={styles.footerRow}>
          <ActivityIndicator size="small" color={colors.accent} />
          <Txt style={styles.footerMuted}>Loading more…</Txt>
        </View>
      ) : moreError ? (
        <View style={styles.footerCard}>
          <Txt style={styles.footerText}>Couldn’t load the next page.</Txt>
          <Button
            label="Retry"
            onPress={() => void loadNextPage()}
            icon={<RefreshCw size={14} color={colors.text2} />}
          />
        </View>
      ) : session.status === "out" && cards && cards.length > 0 ? (
        <View style={styles.footerCard}>
          <View style={styles.footerCopy}>
            <Txt style={styles.footerTitle}>Sign in to explore more dramas</Txt>
            <Txt style={styles.footerMuted}>
              Page 1 is public. Sign in for all categories, pages, and watch history.
            </Txt>
          </View>
          <Button
            label="Sign in"
            variant="primary"
            onPress={() => promptSignIn()}
            icon={<LogIn size={15} color="#000000" />}
          />
        </View>
      ) : !hasMore && cards && cards.length > 0 ? (
        <Txt style={styles.footerEnd}>You’ve reached the end.</Txt>
      ) : null}
    </View>
  );

  return (
    <View style={[styles.screen, { paddingTop: insets.top }]}>
      <FlatList<CatalogCard>
        key={columns}
        data={cards ?? []}
        numColumns={columns}
        keyExtractor={(item) => item.slug}
        ListHeaderComponent={listHeader}
        ListEmptyComponent={listEmpty ?? undefined}
        ListFooterComponent={listFooter}
        columnWrapperStyle={{
          paddingLeft: padLeft,
          paddingRight: padRight,
          gap: GRID_GAP,
        }}
        contentContainerStyle={[
          styles.content,
          { paddingBottom: Math.max(24, insets.bottom + 16) },
        ]}
        refreshControl={
          <RefreshControl
            refreshing={refreshing}
            onRefresh={() => void handleRefresh()}
            tintColor={colors.accent}
            colors={[colors.accent]}
            progressBackgroundColor={colors.bg2}
          />
        }
        onEndReachedThreshold={0.5}
        onEndReached={() => {
          if (signedIn && hasMore && !loadingMore && !moreError) {
            void loadNextPage();
          }
        }}
        renderItem={({ item }) => (
          <View style={[styles.gridCell, { width: cardWidth }]}>
            <PosterCard
              title={item.title}
              poster={item.poster}
              posterWidth={Math.min(360, Math.max(220, Math.round(cardWidth * 2)))}
              subtitle={
                <>
                  {item.episodesCount ? (
                    <Txt style={styles.cardMeta} maxFontSizeMultiplier={1.25}>
                      {item.episodesCount} eps
                    </Txt>
                  ) : null}
                  {item.episodesCount && item.rating ? (
                    <Txt style={styles.cardMeta} maxFontSizeMultiplier={1.25}>
                      ·
                    </Txt>
                  ) : null}
                  {item.rating ? (
                    <View style={styles.ratingBadge}>
                      <Star size={10} color={colors.accent} fill={colors.accent} />
                      <Txt style={styles.cardRating} maxFontSizeMultiplier={1.25}>
                        {item.rating}
                      </Txt>
                    </View>
                  ) : null}
                </>
              }
              onPress={() =>
                openSeries(item.slug, 1, {
                  title: item.title,
                  poster: item.poster,
                  episodesCount: item.episodesCount ?? 0,
                })
              }
            />
          </View>
        )}
      />
    </View>
  );
}

const styles = StyleSheet.create({
  screen: {
    flex: 1,
    backgroundColor: colors.bg,
  },
  content: {
    flexGrow: 1,
  },
  headerContent: {
    paddingTop: 4,
  },
  topBar: {
    minHeight: 48,
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "space-between",
    gap: 12,
    marginBottom: 8,
  },
  brand: {
    flexDirection: "row",
    alignItems: "center",
    gap: 8,
  },
  brandName: {
    fontSize: 16,
    fontWeight: "600",
    letterSpacing: -0.2,
    color: colors.text,
  },
  signInPill: {
    minHeight: 44,
    paddingHorizontal: 14,
    borderRadius: radius,
    borderWidth: 1,
    borderColor: colors.accent,
    backgroundColor: colors.raised,
    flexDirection: "row",
    alignItems: "center",
    gap: 6,
  },
  signInPillPressed: {
    backgroundColor: "rgba(246, 130, 31, 0.14)",
  },
  signInPillText: {
    fontSize: 13,
    fontWeight: "500",
    color: colors.accent,
  },
  sectionGap: {
    marginBottom: 18,
  },
  section: {
    marginTop: 14,
    marginBottom: 6,
  },
  archiveLink: {
    minHeight: 44,
    flexDirection: "row",
    alignItems: "center",
    gap: 5,
    paddingHorizontal: 4,
    marginVertical: -10,
  },
  archiveLinkText: {
    fontSize: 12,
    color: colors.text2,
  },
  pressed: {
    opacity: 0.72,
  },
  continueRow: {
    gap: GRID_GAP,
    paddingBottom: 6,
  },
  continueCard: {
    width: CONTINUE_CARD_WIDTH,
  },
  featuredSkeleton: {
    width: "100%",
    height: 196,
  },
  chips: {
    gap: 8,
    paddingBottom: 12,
  },
  chip: {
    minHeight: 44,
    paddingHorizontal: 14,
    paddingVertical: 8,
    borderRadius: radius,
    borderWidth: 1,
    borderColor: colors.border,
    backgroundColor: colors.bg3,
    justifyContent: "center",
    alignItems: "center",
  },
  chipActive: {
    borderColor: colors.accent,
    backgroundColor: colors.raised,
  },
  chipPressed: {
    borderColor: colors.borderActive,
  },
  chipText: {
    fontSize: 13,
    color: colors.text2,
  },
  chipTextActive: {
    color: colors.accent,
    fontWeight: "500",
  },
  skeletonGrid: {
    flexDirection: "row",
    flexWrap: "wrap",
    gap: GRID_GAP,
    paddingTop: 4,
  },
  skeletonPoster: {
    width: "100%",
    aspectRatio: 2 / 3,
  },
  skeletonLine: {
    width: "74%",
    height: 11,
    marginTop: 8,
    borderRadius: 2,
  },
  gridCell: {
    marginBottom: 16,
  },
  cardMeta: {
    fontSize: 11,
    color: colors.text3,
    fontVariant: ["tabular-nums"],
  },
  ratingBadge: {
    flexDirection: "row",
    alignItems: "center",
    gap: 2,
  },
  cardRating: {
    fontSize: 11,
    color: colors.text2,
    fontVariant: ["tabular-nums"],
  },
  footer: {
    paddingTop: 8,
    paddingBottom: gutter,
  },
  footerRow: {
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "center",
    gap: 10,
    paddingVertical: 16,
  },
  footerCard: {
    padding: 16,
    borderRadius: radius,
    borderWidth: 1,
    borderColor: colors.borderHover,
    backgroundColor: colors.bg2,
    gap: 12,
    alignItems: "center",
  },
  footerCopy: {
    alignItems: "center",
    gap: 4,
  },
  footerTitle: {
    fontSize: 15,
    fontWeight: "600",
    color: colors.text,
    textAlign: "center",
  },
  footerText: {
    fontSize: 13,
    color: colors.text2,
    textAlign: "center",
  },
  footerMuted: {
    fontSize: 12,
    color: colors.text3,
    textAlign: "center",
    lineHeight: 17,
  },
  footerEnd: {
    fontSize: 12,
    color: colors.text3,
    textAlign: "center",
    paddingVertical: 16,
  },
});
