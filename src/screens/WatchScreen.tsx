import { NavigationBar } from "expo-navigation-bar";
import { router, Stack } from "expo-router";
import { StatusBar } from "expo-status-bar";
import { ArrowLeft, ChevronLeft, ChevronRight, Play, Star } from "lucide-react-native";
import { type ReactElement, useEffect, useRef, useState } from "react";
import {
  ActivityIndicator,
  BackHandler,
  Platform,
  Pressable,
  ScrollView,
  type ScrollViewInstance,
  StyleSheet,
  useWindowDimensions,
  View,
} from "react-native";
import { SafeAreaView, useSafeAreaInsets } from "react-native-safe-area-context";
import { ApiError, UnauthorizedError } from "@/lib/api";
import { getSeries, peekSeries, previewOf } from "@/lib/catalog";
import { useHistory } from "@/lib/history-store";
import { setPref, usePref } from "@/lib/prefs";
import { getSession, useSession } from "@/lib/session";
import type { SeriesInfo, SeriesPreview } from "@/lib/types";
import { EpisodeGrid } from "@/player/EpisodeGrid";
import { PlayerView } from "@/player/PlayerView";
import { ReportSheet } from "@/player/ReportSheet";
import { clampEpisode } from "@/player/sources";
import { Synopsis } from "@/player/Synopsis";
import { usePlayback } from "@/player/use-playback";
import { SeriesAuthGate } from "@/screens/SeriesAuthGate";
import { Button } from "@/ui/Button";
import { Poster } from "@/ui/Poster";
import { ErrorState, Skeleton } from "@/ui/States";
import { colors, gutter, radiusLg, radiusPill } from "@/ui/theme";
import { Txt } from "@/ui/Txt";

type SeriesError = "missing" | "offline" | "failed";

function navigateBack(): void {
  if (router.canGoBack()) {
    router.back();
  } else {
    router.replace("/");
  }
}

function WatchLoadingSkeleton({ preview }: { preview: SeriesPreview | null }): ReactElement {
  const { width, height } = useWindowDimensions();
  const insets = useSafeAreaInsets();
  const maxHeight = Math.max(240, height - insets.top - 168);
  const playerWidth = Math.min(width - gutter * 2, Math.max(220, Math.min(420, maxHeight * (9 / 16))));
  const playerHeight = playerWidth * (16 / 9);

  return (
    <SafeAreaView style={styles.screen} edges={["top", "left", "right"]}>
      <StatusBar style="light" />
      <View style={styles.header}>
        <Pressable
          onPress={navigateBack}
          accessibilityRole="button"
          accessibilityLabel="Back"
          style={({ pressed }) => [styles.backBtn, pressed && styles.backBtnPressed]}
        >
          <ArrowLeft size={20} color={colors.text} />
          <Txt style={styles.backText}>Back</Txt>
        </Pressable>
      </View>

      <ScrollView
        contentContainerStyle={[styles.scrollContent, { paddingBottom: Math.max(32, insets.bottom + 24) }]}
        showsVerticalScrollIndicator={false}
      >
        <View style={styles.playerWrap}>
          <View style={[styles.skeletonPlayer, { width: playerWidth, height: playerHeight }]}>
            {preview?.poster ? (
              <Poster
                url={preview.poster}
                title={preview.title || "Series"}
                style={styles.skeletonPoster}
              />
            ) : null}
            <View style={styles.skeletonShade} />
            <ActivityIndicator color={colors.accent} size="large" />
            <Txt style={styles.skeletonLabel}>
              {preview?.title ? `Loading ${preview.title}…` : "Loading…"}
            </Txt>
          </View>
        </View>

        <View style={styles.infoBlock}>
          <Skeleton style={styles.skeletonPill} />
          {preview?.title ? (
            <Txt style={styles.title}>{preview.title}</Txt>
          ) : (
            <Skeleton style={styles.skeletonTitle} />
          )}
          <Skeleton style={styles.skeletonLine} />
          <Skeleton style={styles.skeletonLineShort} />
          <View style={styles.skeletonGrid}>
            {Array.from({ length: 12 }, (_, i) => (
              <Skeleton key={i} style={styles.skeletonTile} />
            ))}
          </View>
        </View>
      </ScrollView>
    </SafeAreaView>
  );
}

function AutoNextSwitch({
  value,
  onChange,
}: {
  value: boolean;
  onChange: (next: boolean) => void;
}): ReactElement {
  return (
    <Pressable
      onPress={() => onChange(!value)}
      accessibilityRole="switch"
      accessibilityLabel="Auto-next episode"
      accessibilityState={{ checked: value }}
      style={({ pressed }) => [styles.switchBtn, pressed && styles.switchBtnPressed]}
    >
      <View style={[styles.switchTrack, value && styles.switchTrackOn]}>
        <View style={[styles.switchThumb, value && styles.switchThumbOn]} />
      </View>
      <Txt style={styles.switchLabel} maxFontSizeMultiplier={1.3}>
        Auto-next
      </Txt>
    </Pressable>
  );
}

function WatchContent({
  series,
  episode,
}: {
  series: SeriesInfo;
  episode: number;
}): ReactElement {
  const window = useWindowDimensions();
  const insets = useSafeAreaInsets();
  const scrollRef = useRef<ScrollViewInstance>(null);
  const reportOpenRef = useRef(false);

  const [fullscreen, setFullscreen] = useState(false);
  const autoNext = usePref("autoNext");
  const history = useHistory();

  const totalEpisodes = series.episodes.length;
  const clamped = clampEpisode(episode, totalEpisodes);
  const activeEpisodeNumber = clamped.number;
  const prevEpNum = activeEpisodeNumber > 1 ? activeEpisodeNumber - 1 : null;
  const nextEpNum = activeEpisodeNumber < totalEpisodes ? activeEpisodeNumber + 1 : null;

  const selectEpisode = (epNum: number) => {
    const next = clampEpisode(epNum, totalEpisodes).number;
    if (next === activeEpisodeNumber) return;
    router.setParams({ episode: String(next) });
  };

  const playback = usePlayback({
    series,
    episodeNumber: activeEpisodeNumber,
    reportOpenRef,
    onAutoAdvance: selectEpisode,
  });

  // Hide Android system navigation bar in full-screen mode.
  useEffect(() => {
    if (Platform.OS !== "android") return;
    NavigationBar.setHidden(fullscreen);
    return () => {
      NavigationBar.setHidden(false);
    };
  }, [fullscreen]);

  // Android hardware back exits full-screen mode before navigating away.
  useEffect(() => {
    if (!fullscreen) return;
    const sub = BackHandler.addEventListener("hardwareBackPress", () => {
      setFullscreen(false);
      return true;
    });
    return () => sub.remove();
  }, [fullscreen]);

  const toggleFullscreen = () => {
    setFullscreen((prev) => {
      const next = !prev;
      if (next) {
        scrollRef.current?.scrollTo({ y: 0, animated: false });
      }
      return next;
    });
  };

  const historyEntry = history.find((item) => item.slug === series.slug);
  const watchedEpisodes = historyEntry?.watched ?? [];
  const watchedCount = watchedEpisodes.filter((n) => n >= 1 && n <= totalEpisodes).length;

  // Size the inline player to fit the screen height; adapt naturally if the video is landscape.
  const isLandscapeVideo = playback.videoAspect !== null && playback.videoAspect > 1.1;
  const maxInlineHeight = Math.max(240, window.height - insets.top - 168);
  const maxInlineWidth = Math.max(220, window.width - gutter * 2);

  let inlineWidth: number;
  let inlineHeight: number;
  if (isLandscapeVideo) {
    const aspect = Math.min(playback.videoAspect ?? 16 / 9, 16 / 9);
    inlineWidth = Math.min(maxInlineWidth, maxInlineHeight * aspect);
    inlineHeight = inlineWidth / aspect;
  } else {
    inlineWidth = Math.min(maxInlineWidth, Math.max(220, Math.min(420, maxInlineHeight * (9 / 16))));
    inlineHeight = inlineWidth * (16 / 9);
  }

  const playerWidth = fullscreen ? window.width : inlineWidth;
  const playerHeight = fullscreen ? window.height : inlineHeight;

  return (
    <View style={styles.screen}>
      <StatusBar hidden={fullscreen} style="light" />
      {/* iOS takes the status bar state from the view controller of the screen. */}
      <Stack.Screen options={{ statusBarHidden: fullscreen, autoHideHomeIndicator: fullscreen }} />

      {!fullscreen && (
        <View style={[styles.header, { paddingTop: insets.top, paddingLeft: insets.left + 8, paddingRight: insets.right + 16 }]}>
          <Pressable
            onPress={navigateBack}
            accessibilityRole="button"
            accessibilityLabel="Back"
            style={({ pressed }) => [styles.backBtn, pressed && styles.backBtnPressed]}
          >
            <ArrowLeft size={20} color={colors.text} />
            <Txt style={styles.backText}>Back</Txt>
          </Pressable>
          <Txt style={styles.headerTitle} numberOfLines={1}>
            {series.title}
          </Txt>
          <View style={styles.headerEpPill}>
            <Txt style={styles.headerEp} numberOfLines={1} maxFontSizeMultiplier={1.25}>
              EP {activeEpisodeNumber}/{totalEpisodes}
            </Txt>
          </View>
        </View>
      )}

      <ScrollView
        ref={scrollRef}
        scrollEnabled={!fullscreen}
        showsVerticalScrollIndicator={!fullscreen}
        contentContainerStyle={
          fullscreen
            ? styles.fullscreenScroll
            : [styles.scrollContent, { paddingBottom: Math.max(40, insets.bottom + 32) }]
        }
      >
        <View style={fullscreen ? styles.playerWrapFull : styles.playerWrap}>
          <PlayerView
            playback={playback}
            title={series.title}
            poster={series.poster}
            totalEpisodes={totalEpisodes}
            fullscreen={fullscreen}
            width={playerWidth}
            height={playerHeight}
            onToggleFullscreen={toggleFullscreen}
            onSelectEpisode={selectEpisode}
          />
        </View>

        <View style={fullscreen ? styles.hidden : styles.belowPlayer}>
          <View style={[styles.episodeNav, { maxWidth: Math.max(inlineWidth, 360) }]}>
            <Pressable
              disabled={!prevEpNum}
              onPress={() => prevEpNum && selectEpisode(prevEpNum)}
              accessibilityRole="button"
              accessibilityLabel="Previous episode"
              accessibilityState={{ disabled: !prevEpNum }}
              style={({ pressed }) => [
                styles.epNavBtn,
                !prevEpNum && styles.epNavBtnDisabled,
                pressed && prevEpNum !== null && styles.epNavBtnPressed,
              ]}
            >
              <ChevronLeft size={16} color={colors.ink} />
              <Txt style={styles.epNavBtnText} maxFontSizeMultiplier={1.3}>
                Prev
              </Txt>
            </Pressable>
            <AutoNextSwitch value={autoNext} onChange={(next) => setPref("autoNext", next)} />
            <Pressable
              disabled={!nextEpNum}
              onPress={() => nextEpNum && selectEpisode(nextEpNum)}
              accessibilityRole="button"
              accessibilityLabel="Next episode"
              accessibilityState={{ disabled: !nextEpNum }}
              style={({ pressed }) => [
                styles.epNavBtn,
                !nextEpNum && styles.epNavBtnDisabled,
                pressed && nextEpNum !== null && styles.epNavBtnPressed,
              ]}
            >
              <Txt style={styles.epNavBtnText} maxFontSizeMultiplier={1.3}>
                Next
              </Txt>
              <ChevronRight size={16} color={colors.ink} />
            </Pressable>
          </View>

          <View style={styles.reportWrap}>
            <ReportSheet
              key={playback.episodeKey}
              episodeKey={playback.episodeKey}
              episodeNumber={activeEpisodeNumber}
              getContext={playback.getReportContext}
              onOpenChange={(open) => {
                reportOpenRef.current = open;
              }}
            />
          </View>

          <View style={styles.infoBlock}>
            <View style={styles.metaRow}>
              <View style={styles.typePill}>
                <Txt style={styles.typePillText} maxFontSizeMultiplier={1.3}>
                  Series
                </Txt>
              </View>
              <Txt style={styles.metaText}>{totalEpisodes} episodes</Txt>
              {series.rating ? (
                <View style={styles.ratingRow}>
                  <Star size={14} color={colors.accent} fill={colors.accent} />
                  <Txt style={styles.metaText}>{series.rating}</Txt>
                </View>
              ) : null}
            </View>

            <Txt style={styles.title} accessibilityRole="header">
              {series.title}
            </Txt>

            {series.genres.length > 0 && (
              <ScrollView
                horizontal
                showsHorizontalScrollIndicator={false}
                contentContainerStyle={styles.chips}
              >
                {series.genres.map((genre) => (
                  <View key={genre} style={styles.chip}>
                    <Txt style={styles.chipText} maxFontSizeMultiplier={1.3}>
                      {genre}
                    </Txt>
                  </View>
                ))}
              </ScrollView>
            )}

            {series.description ? <Synopsis key={series.slug} text={series.description} /> : null}

            <View style={styles.actionsRow}>
              {nextEpNum ? (
                <Button
                  label={`Play EP ${nextEpNum}`}
                  variant="primary"
                  icon={<Play size={15} color={colors.onAccent} fill={colors.onAccent} />}
                  onPress={() => selectEpisode(nextEpNum)}
                />
              ) : null}
              <Txt style={styles.watchedSummary}>
                {watchedCount} of {totalEpisodes} watched
              </Txt>
            </View>

            <EpisodeGrid
              slug={series.slug}
              totalEpisodes={totalEpisodes}
              activeEpisodeNumber={activeEpisodeNumber}
              watchedEpisodes={watchedEpisodes}
              onSelectEpisode={selectEpisode}
            />
          </View>
        </View>
      </ScrollView>
    </View>
  );
}

export function WatchScreen({
  slug,
  episode,
}: {
  slug: string;
  episode: number;
}): ReactElement {
  const session = useSession();
  const safeEpisode = Number.isFinite(episode) && episode >= 1 ? Math.floor(episode) : 1;
  const preview = previewOf(slug);

  const [reloadCount, setReloadCount] = useState(0);
  const fetchKey = `${slug}:${reloadCount}`;
  const [state, setState] = useState<{
    fetchKey: string;
    series: SeriesInfo | null;
    error: SeriesError | null;
  }>(() => ({
    fetchKey,
    series: session.status === "in" ? peekSeries(slug) : null,
    error: null,
  }));

  // This screen has no sign-out, so a session that ends while it is open has expired.
  const [wasSignedIn, setWasSignedIn] = useState(false);
  if (session.status === "in" && !wasSignedIn) setWasSignedIn(true);
  const sessionExpired = wasSignedIn && session.status === "out";

  useEffect(() => {
    if (session.status !== "in") return;
    let cancelled = false;
    const cached = peekSeries(slug);

    void getSeries(slug, { refresh: reloadCount > 0 }).then(
      (data) => {
        if (cancelled) return;
        // Each cache read makes a new object, and a new `series` object restarts playback.
        setState((prev) =>
          prev.fetchKey === fetchKey && prev.series ? prev : { fetchKey, series: data, error: null },
        );
      },
      (err: unknown) => {
        if (cancelled) return;
        // The API client signs out only when the refused token is still the current one.
        if (err instanceof UnauthorizedError && getSession().status !== "in") return;
        // Keep cached series on screen if a background refresh fails.
        if (cached) return;
        if (err instanceof ApiError && err.status === 404) {
          setState({ fetchKey, series: null, error: "missing" });
        } else if (err instanceof ApiError && err.status === 0) {
          setState({ fetchKey, series: null, error: "offline" });
        } else {
          setState({ fetchKey, series: null, error: "failed" });
        }
      },
    );

    return () => {
      cancelled = true;
    };
  }, [slug, fetchKey, session.status, reloadCount]);

  if (session.status === "loading") {
    return <WatchLoadingSkeleton preview={preview} />;
  }

  if (session.status === "out" || session.status === "error") {
    return (
      <View style={styles.screen}>
        <Stack.Screen options={{ statusBarHidden: false, autoHideHomeIndicator: false }} />
        {sessionExpired && (
          <SafeAreaView edges={["top", "left", "right"]} style={styles.expiredWrap}>
            <View style={styles.expiredBanner} accessibilityRole="alert">
              <Txt style={styles.expiredTitle}>Session expired</Txt>
              <Txt style={styles.expiredBody}>Sign in again to continue watching.</Txt>
            </View>
          </SafeAreaView>
        )}
        <View style={styles.flexOne}>
          <SeriesAuthGate slug={slug} episode={safeEpisode} />
        </View>
      </View>
    );
  }

  const currentSeries = state.fetchKey === fetchKey ? state.series : null;
  const currentError = state.fetchKey === fetchKey ? state.error : null;

  if (!currentSeries && !currentError) {
    return <WatchLoadingSkeleton preview={preview} />;
  }

  if (!currentSeries && currentError) {
    const errorCopy: Record<SeriesError, { title: string; message: string; retryable: boolean }> = {
      missing: {
        title: "We couldn’t find that series.",
        message: "It may have been removed from the catalog.",
        retryable: false,
      },
      offline: {
        title: "You appear to be offline.",
        message: "Check your connection and try again.",
        retryable: true,
      },
      failed: {
        title: "We couldn’t load that series right now.",
        message: "Check your connection and try again in a moment.",
        retryable: true,
      },
    };
    const copy = errorCopy[currentError];
    return (
      <SafeAreaView style={styles.screen} edges={["top", "bottom", "left", "right"]}>
        <StatusBar style="light" />
        <View style={styles.header}>
          <Pressable
            onPress={navigateBack}
            accessibilityRole="button"
            accessibilityLabel="Back"
            style={({ pressed }) => [styles.backBtn, pressed && styles.backBtnPressed]}
          >
            <ArrowLeft size={20} color={colors.text} />
            <Txt style={styles.backText}>Back</Txt>
          </Pressable>
        </View>
        <View style={styles.errorCenter}>
          <ErrorState
            title={copy.title}
            message={copy.message}
            onRetry={copy.retryable ? () => setReloadCount((c) => c + 1) : undefined}
          />
          <Button
            label="Back to browse"
            onPress={navigateBack}
            icon={<ArrowLeft size={16} color={colors.ink} />}
            style={styles.errorBackBtn}
          />
        </View>
      </SafeAreaView>
    );
  }

  if (!currentSeries) {
    return <WatchLoadingSkeleton preview={preview} />;
  }

  return <WatchContent series={currentSeries} episode={safeEpisode} />;
}

const styles = StyleSheet.create({
  screen: {
    flex: 1,
    backgroundColor: colors.bg,
  },
  flexOne: {
    flex: 1,
  },
  hidden: {
    display: "none",
  },
  header: {
    flexDirection: "row",
    alignItems: "center",
    gap: 10,
    minHeight: 54,
    paddingHorizontal: 8,
    paddingRight: gutter,
    borderBottomWidth: 1,
    borderBottomColor: colors.line,
    backgroundColor: colors.bg,
  },
  backBtn: {
    flexDirection: "row",
    alignItems: "center",
    gap: 6,
    minHeight: 40,
    paddingHorizontal: 10,
    borderRadius: radiusPill,
  },
  backBtnPressed: {
    backgroundColor: colors.raised,
  },
  backText: {
    fontSize: 14,
    fontWeight: "700",
    color: colors.ink,
  },
  headerTitle: {
    flex: 1,
    fontSize: 14,
    fontWeight: "700",
    color: colors.ink,
  },
  headerEpPill: {
    paddingHorizontal: 10,
    paddingVertical: 4,
    borderRadius: radiusPill,
    borderWidth: 1,
    borderColor: colors.line,
    backgroundColor: colors.surf,
  },
  headerEp: {
    fontSize: 11,
    fontWeight: "700",
    color: colors.dim,
    fontVariant: ["tabular-nums"],
  },
  scrollContent: {
    paddingTop: 14,
    paddingHorizontal: gutter,
  },
  fullscreenScroll: {
    flexGrow: 1,
    padding: 0,
  },
  playerWrap: {
    alignItems: "center",
  },
  playerWrapFull: {
    flex: 1,
  },
  belowPlayer: {
    marginTop: 14,
  },
  episodeNav: {
    width: "100%",
    alignSelf: "center",
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "space-between",
    gap: 8,
  },
  epNavBtn: {
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "center",
    gap: 6,
    minWidth: 88,
    minHeight: 42,
    paddingHorizontal: 14,
    borderRadius: radiusPill,
    borderWidth: 1,
    borderColor: colors.lineStrong,
    backgroundColor: colors.glass,
  },
  epNavBtnPressed: {
    backgroundColor: colors.glassPressed,
  },
  epNavBtnDisabled: {
    opacity: 0.35,
  },
  epNavBtnText: {
    fontSize: 13,
    fontWeight: "700",
    color: colors.ink,
  },
  switchBtn: {
    flexDirection: "row",
    alignItems: "center",
    gap: 9,
    minHeight: 42,
    paddingHorizontal: 8,
    borderRadius: 12,
  },
  switchBtnPressed: {
    opacity: 0.78,
  },
  switchTrack: {
    width: 36,
    height: 21,
    borderRadius: 11,
    backgroundColor: "#3a393f",
    justifyContent: "center",
    padding: 3,
  },
  switchTrackOn: {
    backgroundColor: colors.accent,
  },
  switchThumb: {
    width: 15,
    height: 15,
    borderRadius: 7.5,
    backgroundColor: "#ffffff",
  },
  switchThumbOn: {
    backgroundColor: colors.onAccent,
    transform: [{ translateX: 15 }],
  },
  switchLabel: {
    fontSize: 13,
    fontWeight: "700",
    color: colors.dim,
  },
  reportWrap: {
    marginTop: 6,
  },
  infoBlock: {
    marginTop: 18,
  },
  metaRow: {
    flexDirection: "row",
    flexWrap: "wrap",
    alignItems: "center",
    gap: 12,
    marginBottom: 12,
  },
  typePill: {
    paddingHorizontal: 11,
    paddingVertical: 4,
    borderRadius: radiusPill,
    borderWidth: 1,
    borderColor: colors.lineStrong,
    backgroundColor: "rgba(255, 255, 255, 0.08)",
  },
  typePillText: {
    fontSize: 11,
    fontWeight: "800",
    letterSpacing: 1.1,
    textTransform: "uppercase",
    color: colors.accent,
  },
  metaText: {
    fontSize: 13,
    fontWeight: "700",
    color: colors.dim,
  },
  ratingRow: {
    flexDirection: "row",
    alignItems: "center",
    gap: 4,
  },
  title: {
    fontSize: 28,
    fontWeight: "800",
    lineHeight: 32,
    letterSpacing: -0.9,
    color: colors.ink,
    marginBottom: 14,
  },
  chips: {
    flexDirection: "row",
    gap: 8,
    paddingBottom: 2,
  },
  chip: {
    paddingHorizontal: 14,
    paddingVertical: 7,
    borderRadius: radiusPill,
    borderWidth: 1,
    borderColor: colors.line,
    backgroundColor: colors.surf,
  },
  chipText: {
    fontSize: 12,
    fontWeight: "700",
    color: colors.ink,
  },
  actionsRow: {
    flexDirection: "row",
    flexWrap: "wrap",
    alignItems: "center",
    gap: 14,
    marginTop: 10,
  },
  watchedSummary: {
    fontSize: 13,
    fontWeight: "600",
    color: colors.dim,
    fontVariant: ["tabular-nums"],
  },
  skeletonPlayer: {
    borderRadius: radiusLg,
    borderWidth: 1,
    borderColor: colors.line,
    backgroundColor: colors.surf,
    overflow: "hidden",
    alignItems: "center",
    justifyContent: "center",
    gap: 12,
    padding: 24,
  },
  skeletonPoster: {
    ...StyleSheet.absoluteFill,
    opacity: 0.28,
    borderRadius: 0,
  },
  skeletonShade: {
    ...StyleSheet.absoluteFill,
    backgroundColor: "rgba(11, 11, 13, 0.58)",
  },
  skeletonLabel: {
    fontSize: 13,
    fontWeight: "600",
    color: colors.dim,
    textAlign: "center",
  },
  skeletonPill: {
    width: 72,
    height: 24,
    borderRadius: radiusPill,
    marginBottom: 14,
  },
  skeletonTitle: {
    width: "75%",
    height: 30,
    borderRadius: 10,
    marginBottom: 14,
  },
  skeletonLine: {
    width: "100%",
    height: 14,
    borderRadius: 6,
    marginBottom: 8,
  },
  skeletonLineShort: {
    width: "65%",
    height: 14,
    borderRadius: 6,
    marginBottom: 24,
  },
  skeletonGrid: {
    flexDirection: "row",
    flexWrap: "wrap",
    gap: 8,
  },
  skeletonTile: {
    width: "14.5%",
    aspectRatio: 1,
    borderRadius: 12,
  },
  expiredWrap: {
    paddingHorizontal: gutter,
    paddingTop: 12,
    backgroundColor: colors.bg,
  },
  expiredBanner: {
    paddingHorizontal: 16,
    paddingVertical: 14,
    borderRadius: 16,
    borderWidth: 1,
    borderColor: colors.dangerBorder,
    backgroundColor: colors.dangerSoft,
  },
  expiredTitle: {
    fontSize: 14,
    fontWeight: "700",
    color: colors.ink,
  },
  expiredBody: {
    marginTop: 2,
    fontSize: 13,
    color: colors.dim,
  },
  errorCenter: {
    flex: 1,
    justifyContent: "center",
    alignItems: "center",
    paddingHorizontal: gutter,
    gap: 14,
  },
  errorBackBtn: {
    marginTop: 4,
  },
});
