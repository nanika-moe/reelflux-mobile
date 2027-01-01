import { LinearGradient } from "expo-linear-gradient";
import { router } from "expo-router";
import {
  Archive,
  ChevronRight,
  LogIn,
  Play,
  RefreshCw,
} from "lucide-react-native";
import { type ReactElement, useCallback, useEffect, useRef, useState } from "react";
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
import { errorText } from "@/lib/errors";
import { formatTime } from "@/lib/format";
import { removeFromHistory, syncHistoryNow, useHistory } from "@/lib/history-store";
import { checkSession, useSession } from "@/lib/session";
import type { CatalogCard, SeriesInfo, WatchHistoryItem } from "@/lib/types";
import { BrandMark, SessionErrorBanner } from "@/ui/Brand";
import { Button } from "@/ui/Button";
import { FeaturedCard } from "@/ui/FeaturedCard";
import { Poster } from "@/ui/Poster";
import { PosterCard } from "@/ui/PosterCard";
import { SectionHeading } from "@/ui/SectionHeading";
import { EmptyState, ErrorState, Skeleton } from "@/ui/States";
import { TileIcon, type TileIconName } from "@/ui/TileIcon";
import { colors, gutter, radius, radiusLg, radiusPill } from "@/ui/theme";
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
const SPOTLIGHT_COUNT = 6;

const BROWSE_TILES: readonly { icon: TileIconName; label: string; category: string }[] = [
  { icon: "revenge", label: "Revenge", category: "revenge" },
  { icon: "romance", label: "Romance", category: "romance" },
  { icon: "ceo", label: "Billionaire", category: "ceo-billionaire" },
  { icon: "hidden", label: "Hidden Identity", category: "hidden-identity" },
];

function rememberCards(items: CatalogCard[]) {
  for (const card of items) {
    rememberPreview(card.slug, {
      title: card.title,
      poster: card.poster,
      episodesCount: card.episodesCount ?? 0,
    });
  }
}

function pickSpotlightSlides(items: readonly CatalogCard[]): CatalogCard[] {
  const slides: CatalogCard[] = [];
  for (const card of items) {
    if (card.poster.startsWith("https://")) {
      slides.push(card);
      if (slides.length >= SPOTLIGHT_COUNT) break;
    }
  }
  return slides;
}

function formatCatalogSubtitle(card: CatalogCard): string | undefined {
  const parts: string[] = [];
  if (card.episodesCount && card.episodesCount > 0) {
    parts.push(card.episodesCount === 1 ? "1 episode" : `${card.episodesCount} episodes`);
  }
  if (card.language) {
    parts.push(card.language);
  }
  return parts.length > 0 ? parts.join(" · ") : undefined;
}

function UpNextCard({
  item,
  width,
  onPress,
  onRemove,
}: {
  item: WatchHistoryItem;
  width: number;
  onPress: () => void;
  onRemove: () => void;
}): ReactElement {
  const progress =
    item.episodesCount > 0 ? Math.min(100, (item.episodeNumber / item.episodesCount) * 100) : 0;
  const resumeSeconds = item.resumeSeconds ?? 0;
  const completed =
    item.episodesCount > 0 && item.episodeNumber >= item.episodesCount && resumeSeconds === 0;
  const timeLabel = resumeSeconds > 0 ? formatTime(resumeSeconds) : `Ep ${item.episodeNumber}`;

  return (
    <View style={[styles.upNextCard, { width }]}>
      <Pressable
        onPress={onPress}
        accessibilityRole="button"
        accessibilityLabel={`Continue ${item.title}, episode ${item.episodeNumber}`}
        style={({ pressed }) => [styles.upNextLink, pressed && styles.pressed]}
      >
        <View style={styles.upNextArt}>
          <Poster url={item.poster} title={item.title} width={360} style={styles.upNextPoster} />
          <LinearGradient
            colors={["rgba(0, 0, 0, 0)", "rgba(0, 0, 0, 0.78)"]}
            locations={[0.38, 1]}
            style={StyleSheet.absoluteFill}
            pointerEvents="none"
          />
          <View style={styles.upNextTime} pointerEvents="none">
            <Play size={13} color={colors.ink} fill={colors.ink} />
            <Txt style={styles.upNextTimeText} maxFontSizeMultiplier={1.25}>
              {timeLabel}
            </Txt>
          </View>
          {progress > 0 ? (
            <View style={styles.upNextTrack} accessible={false}>
              <View
                style={[
                  styles.upNextTrackFill,
                  completed && styles.upNextTrackDone,
                  { width: `${progress}%` },
                ]}
              />
            </View>
          ) : null}
        </View>
        <Txt style={styles.upNextTitle} numberOfLines={1} maxFontSizeMultiplier={1.3}>
          {item.title}
        </Txt>
        <Txt style={styles.upNextSub} numberOfLines={1} maxFontSizeMultiplier={1.25}>
          Episode {item.episodeNumber}
          {item.episodesCount > 0 ? ` of ${item.episodesCount}` : ""}
        </Txt>
      </Pressable>
      <Pressable
        onPress={onRemove}
        accessibilityRole="button"
        accessibilityLabel={`Move to archive: ${item.title}`}
        hitSlop={8}
        style={({ pressed }) => [styles.upNextRemove, pressed && styles.upNextRemovePressed]}
      >
        <Archive size={15} color={colors.ink} />
      </Pressable>
    </View>
  );
}

export function HomeScreen(): ReactElement {
  const { width } = useWindowDimensions();
  const insets = useSafeAreaInsets();
  const session = useSession();
  const history = useHistory();
  const { promptSignIn, requireAuth } = useAuthPrompt();

  const safeLeft = insets.left;
  const safeRight = insets.right;
  const safeWidth = width - safeLeft - safeRight;
  const pad = gridHorizontalPadding(safeWidth);
  const columns = gridColumns(safeWidth);
  const cardWidth = gridCardWidth(safeWidth, columns, pad);
  const padLeft = safeLeft + pad;
  const padRight = safeRight + pad;
  const upNextWidth = Math.min(264, Math.max(216, Math.round(safeWidth * 0.7)));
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

  const [spotlightCards, setSpotlightCards] = useState<CatalogCard[] | undefined>(() => {
    const cached = peekList(FEATURED_CATEGORY, 1);
    return cached ? dedupeBySlug(cached) : undefined;
  });
  const [activeSpotlightSlug, setActiveSpotlightSlug] = useState<string | null>(() => {
    const cached = peekList(FEATURED_CATEGORY, 1);
    return cached ? (pickSpotlightSlides(dedupeBySlug(cached))[0]?.slug ?? null) : null;
  });
  const [seriesBySlug, setSeriesBySlug] = useState<ReadonlyMap<string, SeriesInfo>>(() => {
    const cached = peekList(FEATURED_CATEGORY, 1);
    const map = new Map<string, SeriesInfo>();
    if (cached) {
      for (const slide of pickSpotlightSlides(dedupeBySlug(cached))) {
        const info = peekSeries(slide.slug);
        if (info) map.set(slide.slug, info);
      }
    }
    return map;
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

  const applyFirstPage = (cat: string, data: CatalogCard[]) => {
    const deduped = dedupeBySlug(data);
    rememberCards(deduped);
    setCards(deduped);
    setPage(1);
    setHasMore(deduped.length > 0);
    setListError(null);
    if (cat === FEATURED_CATEGORY) {
      setSpotlightCards(deduped);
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
        setSpotlightCards((prev) => (prev === undefined ? [] : prev));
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
          setSpotlightCards(deduped);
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
          setSpotlightCards((prev) => (prev === undefined ? [] : prev));
        }
      });

    return () => {
      cancelled = true;
    };
  }, [activeCategory]);

  // Ensure spotlight is populated even when the user starts on another category later.
  useEffect(() => {
    if (spotlightCards !== undefined) return;
    let cancelled = false;
    getList(FEATURED_CATEGORY, 1)
      .then((data) => {
        if (cancelled) return;
        const deduped = dedupeBySlug(data);
        rememberCards(deduped);
        setSpotlightCards(deduped);
      })
      .catch(() => {
        if (!cancelled) setSpotlightCards((prev) => (prev === undefined ? [] : prev));
      });
    return () => {
      cancelled = true;
    };
  }, [spotlightCards]);

  // Fetch spotlight synopsis only while signed in so signed-out launch makes zero 401 requests.
  useEffect(() => {
    if (!userId || !activeSpotlightSlug) return;
    if (seriesBySlug.has(activeSpotlightSlug)) return;
    let cancelled = false;
    getSeries(activeSpotlightSlug)
      .then((series) => {
        if (cancelled) return;
        rememberPreview(series.slug, {
          title: series.title,
          poster: series.poster,
          episodesCount: series.episodes.length,
        });
        setSeriesBySlug((prev) => {
          if (prev.has(series.slug)) return prev;
          const next = new Map(prev);
          next.set(series.slug, series);
          return next;
        });
      })
      .catch(() => {
        // The spotlight card works without the synopsis.
      });
    return () => {
      cancelled = true;
    };
  }, [userId, activeSpotlightSlug, seriesBySlug]);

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
              const deduped = dedupeBySlug(data);
              rememberCards(deduped);
              setSpotlightCards(deduped);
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

  const handleSurpriseMe = () => {
    const pool = spotlightCards && spotlightCards.length > 0 ? spotlightCards : (cards ?? []);
    if (pool.length === 0) return;
    const pick = pool[Math.floor(Math.random() * pool.length)];
    if (!pick) return;
    openSeries(pick.slug, 1, {
      title: pick.title,
      poster: pick.poster,
      episodesCount: pick.episodesCount ?? 0,
    });
  };

  const handleActiveSpotlightSlug = useCallback((slug: string) => {
    setActiveSpotlightSlug(slug);
  }, []);

  const slides = spotlightCards ? pickSpotlightSlides(spotlightCards) : [];
  const surpriseAvailable =
    (spotlightCards !== undefined && spotlightCards.length > 0) ||
    (cards !== null && cards.length > 0);
  const activeLabel = CATEGORIES.find((c) => c.id === activeCategory)?.label ?? "The catalog";
  const showUpNext = signedIn && history.length > 0;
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
          <BrandMark size={28} color={colors.accent} />
          <Txt style={styles.brandName} maxFontSizeMultiplier={1.3}>
            Reelflux
          </Txt>
        </View>
        {session.status === "out" ? (
          <Button
            label="Sign in"
            variant="primary"
            size="sm"
            onPress={() => promptSignIn()}
            icon={<LogIn size={14} color={colors.onAccent} />}
          />
        ) : null}
      </View>

      {session.status === "error" ? (
        <SessionErrorBanner
          message={session.message}
          onRetry={() => void checkSession()}
          style={styles.sectionGap}
        />
      ) : null}

      {spotlightCards === undefined ? (
        <View style={styles.spotlightWrap}>
          <Skeleton style={styles.featuredSkeleton} />
        </View>
      ) : slides.length > 0 ? (
        <View style={styles.spotlightWrap}>
          <FeaturedCard
            slides={slides}
            seriesBySlug={signedIn ? seriesBySlug : undefined}
            history={signedIn ? history : []}
            onActiveSlugChange={handleActiveSpotlightSlug}
            onSelectCard={(card, episode, series) =>
              openSeries(card.slug, episode, {
                title: card.title,
                poster: series?.poster || card.poster,
                episodesCount: series?.episodes.length ?? card.episodesCount ?? 0,
              })
            }
          />
        </View>
      ) : null}

      <ScrollView
        horizontal
        showsHorizontalScrollIndicator={false}
        contentContainerStyle={[styles.tiles, { paddingLeft: padLeft, paddingRight: padRight }]}
        style={{ marginLeft: -padLeft, marginRight: -padRight }}
      >
        <Pressable
          onPress={handleSurpriseMe}
          disabled={!surpriseAvailable}
          accessibilityRole="button"
          accessibilityLabel="Surprise me"
          accessibilityState={{ disabled: !surpriseAvailable }}
          style={({ pressed }) => [
            styles.tile,
            !surpriseAvailable && styles.tileDisabled,
            pressed && surpriseAvailable && styles.tilePressed,
          ]}
        >
          <TileIcon name="surprise" size={30} />
          <Txt style={styles.tileText} numberOfLines={1} maxFontSizeMultiplier={1.25}>
            Surprise me
          </Txt>
        </Pressable>

        {BROWSE_TILES.map((tile) => (
          <Pressable
            key={tile.category}
            onPress={() => selectCategory(tile.category)}
            accessibilityRole="button"
            accessibilityLabel={tile.label}
            style={({ pressed }) => [
              styles.tile,
              activeCategory === tile.category && styles.tileActive,
              pressed && styles.tilePressed,
            ]}
          >
            <TileIcon name={tile.icon} size={30} />
            <Txt style={styles.tileText} numberOfLines={1} maxFontSizeMultiplier={1.25}>
              {tile.label}
            </Txt>
          </Pressable>
        ))}

        <Pressable
          onPress={() => router.navigate("/archive")}
          accessibilityRole="button"
          accessibilityLabel="My diary"
          style={({ pressed }) => [styles.tile, pressed && styles.tilePressed]}
        >
          <TileIcon name="diary" size={30} />
          <Txt style={styles.tileText} numberOfLines={1} maxFontSizeMultiplier={1.25}>
            My diary
          </Txt>
        </Pressable>
      </ScrollView>

      {showUpNext ? (
        <View style={styles.section}>
          <SectionHeading
            title="Up next"
            subtitle={`${history.length} to watch`}
            aside={
              <Pressable
                onPress={() => router.navigate("/archive")}
                accessibilityRole="button"
                accessibilityLabel="Open diary"
                hitSlop={8}
                style={({ pressed }) => [styles.diaryLink, pressed && styles.pressed]}
              >
                <Txt style={styles.diaryLinkText} maxFontSizeMultiplier={1.25}>
                  Open diary
                </Txt>
                <ChevronRight size={15} color={colors.dim} />
              </Pressable>
            }
          />
          <FlatList<WatchHistoryItem>
            horizontal
            data={history}
            keyExtractor={(item) => item.slug}
            showsHorizontalScrollIndicator={false}
            contentContainerStyle={[
              styles.upNextRow,
              { paddingLeft: padLeft, paddingRight: padRight },
            ]}
            style={{ marginLeft: -padLeft, marginRight: -padRight }}
            renderItem={({ item }) => (
              <UpNextCard
                item={item}
                width={upNextWidth}
                onPress={() =>
                  openSeries(item.slug, item.episodeNumber, {
                    title: item.title,
                    poster: item.poster,
                    episodesCount: item.episodesCount,
                  })
                }
                onRemove={() => removeFromHistory(item.slug)}
              />
            )}
          />
        </View>
      ) : null}

      <View style={styles.section}>
        <SectionHeading big title="The catalog" subtitle={browseAside} />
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
                  pressed && !active && styles.chipPressed,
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
              <Skeleton style={styles.skeletonLineShort} />
            </View>
          ))}
        </View>
      ) : null}
    </View>
  );

  const listEmpty =
    listError && (!cards || cards.length === 0) ? (
      <View style={{ paddingLeft: padLeft, paddingRight: padRight }}>
        <ErrorState
          title="The catalog did not load"
          message={listError}
          onRetry={() => void loadFirstPage(activeCategory, { refresh: true })}
        />
      </View>
    ) : cards !== null && cards.length === 0 ? (
      <View style={{ paddingLeft: padLeft, paddingRight: padRight }}>
        <EmptyState
          title={`No dramas found in ${activeLabel}`}
          message="Try another genre, or search by title."
          action={
            activeCategory !== FEATURED_CATEGORY ? (
              <Button
                label="Clear filters"
                size="sm"
                onPress={() => selectCategory(FEATURED_CATEGORY)}
              />
            ) : undefined
          }
        />
      </View>
    ) : null;

  const listFooter = (
    <View style={[styles.footer, { paddingLeft: padLeft, paddingRight: padRight }]}>
      {loadingMore ? (
        <View style={styles.pagerRow}>
          <View style={styles.pagerPill}>
            <ActivityIndicator size="small" color={colors.onAccent} />
            <Txt style={styles.pagerPillText} maxFontSizeMultiplier={1.25}>
              Loading page {page + 1}…
            </Txt>
          </View>
        </View>
      ) : moreError ? (
        <View style={styles.footerCard}>
          <Txt style={styles.footerText}>Couldn’t load the next page.</Txt>
          <Button
            label="Try again"
            size="sm"
            onPress={() => void loadNextPage()}
            icon={<RefreshCw size={14} color={colors.ink} />}
          />
        </View>
      ) : session.status === "out" && cards && cards.length > 0 ? (
        <View style={styles.footerCard}>
          <View style={styles.footerCopy}>
            <Txt style={styles.footerTitle}>Sign in to explore more dramas</Txt>
            <Txt style={styles.footerMuted}>
              Page 1 is public. Sign in for all genres, pages, and your synced watch diary.
            </Txt>
          </View>
          <Button
            label="Sign in"
            variant="primary"
            size="sm"
            onPress={() => promptSignIn()}
            icon={<LogIn size={15} color={colors.onAccent} />}
          />
        </View>
      ) : signedIn && cards && cards.length > 0 ? (
        <View style={styles.pagerRow}>
          <View style={styles.pagerPill}>
            <Txt style={styles.pagerPillText} maxFontSizeMultiplier={1.25}>
              Page {page}
            </Txt>
          </View>
          {hasMore ? (
            <Button
              label="Load more"
              size="sm"
              onPress={() => void loadNextPage()}
            />
          ) : (
            <Txt style={styles.footerEnd}>You’ve reached the end.</Txt>
          )}
        </View>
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
            progressBackgroundColor={colors.surf}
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
              rating={item.rating}
              subtitle={formatCatalogSubtitle(item)}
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
    paddingTop: 6,
  },
  topBar: {
    minHeight: 54,
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "space-between",
    gap: 12,
    marginBottom: 10,
  },
  brand: {
    flexDirection: "row",
    alignItems: "center",
    gap: 10,
  },
  brandName: {
    fontSize: 22,
    fontWeight: "800",
    letterSpacing: -0.9,
    color: colors.ink,
  },
  sectionGap: {
    marginBottom: 16,
  },
  spotlightWrap: {
    marginBottom: 14,
  },
  featuredSkeleton: {
    width: "100%",
    height: 256,
    borderRadius: radiusLg,
  },
  tiles: {
    gap: 10,
    paddingVertical: 4,
  },
  tile: {
    flexDirection: "row",
    alignItems: "center",
    gap: 10,
    height: 56,
    paddingLeft: 12,
    paddingRight: 16,
    borderRadius: 16,
    borderWidth: 1,
    borderColor: colors.line,
    backgroundColor: colors.surf,
  },
  tileActive: {
    borderColor: colors.accent,
    backgroundColor: colors.raised,
  },
  tilePressed: {
    backgroundColor: colors.raised,
    borderColor: colors.lineStrong,
  },
  tileDisabled: {
    opacity: 0.45,
  },
  tileText: {
    fontSize: 14,
    fontWeight: "700",
    color: colors.ink,
  },
  section: {
    marginTop: 28,
    marginBottom: 4,
  },
  diaryLink: {
    minHeight: 40,
    flexDirection: "row",
    alignItems: "center",
    gap: 3,
    paddingHorizontal: 4,
    marginVertical: -8,
  },
  diaryLinkText: {
    fontSize: 13,
    fontWeight: "700",
    color: colors.dim,
  },
  pressed: {
    opacity: 0.78,
  },
  upNextRow: {
    gap: 12,
    paddingBottom: 4,
  },
  upNextCard: {
    position: "relative",
  },
  upNextLink: {
    minWidth: 0,
  },
  upNextArt: {
    position: "relative",
    width: "100%",
    aspectRatio: 16 / 9,
    borderRadius: radius,
    overflow: "hidden",
    backgroundColor: colors.raised,
    borderWidth: 1,
    borderColor: colors.line,
  },
  upNextPoster: {
    width: "100%",
    height: "100%",
    borderRadius: 0,
  },
  upNextTime: {
    position: "absolute",
    left: 12,
    bottom: 12,
    flexDirection: "row",
    alignItems: "center",
    gap: 6,
  },
  upNextTimeText: {
    fontSize: 13,
    fontWeight: "700",
    color: colors.ink,
    fontVariant: ["tabular-nums"],
  },
  upNextTrack: {
    position: "absolute",
    left: 0,
    right: 0,
    bottom: 0,
    height: 4,
    backgroundColor: "rgba(255, 255, 255, 0.22)",
  },
  upNextTrackFill: {
    height: "100%",
    backgroundColor: colors.accent,
  },
  upNextTrackDone: {
    backgroundColor: colors.done,
  },
  upNextRemove: {
    position: "absolute",
    top: 8,
    right: 8,
    width: 34,
    height: 34,
    borderRadius: 17,
    backgroundColor: colors.scrim,
    borderWidth: 1,
    borderColor: colors.line,
    alignItems: "center",
    justifyContent: "center",
  },
  upNextRemovePressed: {
    backgroundColor: "#3a393f",
  },
  upNextTitle: {
    marginTop: 10,
    fontSize: 15,
    fontWeight: "800",
    letterSpacing: -0.4,
    color: colors.ink,
  },
  upNextSub: {
    marginTop: 3,
    fontSize: 12,
    fontWeight: "600",
    color: colors.dim,
    fontVariant: ["tabular-nums"],
  },
  chips: {
    gap: 8,
    paddingBottom: 14,
  },
  chip: {
    minHeight: 40,
    paddingHorizontal: 16,
    paddingVertical: 8,
    borderRadius: radiusPill,
    borderWidth: 1,
    borderColor: colors.line,
    backgroundColor: colors.surf,
    justifyContent: "center",
    alignItems: "center",
  },
  chipActive: {
    borderColor: colors.accent,
    backgroundColor: colors.accent,
  },
  chipPressed: {
    backgroundColor: colors.raised,
  },
  chipText: {
    fontSize: 13,
    fontWeight: "700",
    color: colors.ink,
  },
  chipTextActive: {
    color: colors.onAccent,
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
    borderRadius: radius,
  },
  skeletonLine: {
    width: "76%",
    height: 13,
    marginTop: 10,
    borderRadius: 6,
  },
  skeletonLineShort: {
    width: "52%",
    height: 10,
    marginTop: 6,
    borderRadius: 5,
  },
  gridCell: {
    marginBottom: 20,
  },
  footer: {
    paddingTop: 12,
    paddingBottom: gutter,
  },
  pagerRow: {
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "center",
    gap: 10,
    paddingVertical: 14,
  },
  pagerPill: {
    minHeight: 40,
    paddingHorizontal: 16,
    borderRadius: radiusPill,
    backgroundColor: colors.accent,
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "center",
    gap: 8,
  },
  pagerPillText: {
    fontSize: 13,
    fontWeight: "800",
    color: colors.onAccent,
    fontVariant: ["tabular-nums"],
  },
  footerCard: {
    padding: 20,
    borderRadius: radiusLg,
    borderWidth: 1,
    borderColor: colors.line,
    backgroundColor: colors.surf,
    gap: 14,
    alignItems: "center",
  },
  footerCopy: {
    alignItems: "center",
    gap: 5,
  },
  footerTitle: {
    fontSize: 17,
    fontWeight: "800",
    letterSpacing: -0.4,
    color: colors.ink,
    textAlign: "center",
  },
  footerText: {
    fontSize: 14,
    fontWeight: "600",
    color: colors.dim,
    textAlign: "center",
  },
  footerMuted: {
    fontSize: 13,
    color: colors.dim,
    textAlign: "center",
    lineHeight: 19,
    maxWidth: 320,
  },
  footerEnd: {
    fontSize: 13,
    fontWeight: "600",
    color: colors.quiet,
  },
});
