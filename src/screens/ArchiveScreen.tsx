import { router, useFocusEffect } from "expo-router";
import { Archive, Play } from "lucide-react-native";
import { type ReactElement, useCallback, useRef, useState } from "react";
import {
  FlatList,
  Pressable,
  RefreshControl,
  StyleSheet,
  useWindowDimensions,
  View,
} from "react-native";
import { useSafeAreaInsets } from "react-native-safe-area-context";
import { UnauthorizedError } from "@/lib/api";
import { rememberPreview } from "@/lib/catalog";
import { errorText } from "@/lib/errors";
import { formatTime } from "@/lib/format";
import { fetchArchive, syncHistoryNow, useHistory } from "@/lib/history-store";
import { checkSession, signIn, useAuthBusy, useSession } from "@/lib/session";
import type { ArchivedHistoryItem, WatchHistoryItem } from "@/lib/types";
import { GoogleSignInButton, SessionErrorBanner } from "@/ui/Brand";
import { Poster } from "@/ui/Poster";
import { SectionHeading } from "@/ui/SectionHeading";
import { EmptyState, ErrorState, Skeleton } from "@/ui/States";
import { colors, radiusLg, radiusPill } from "@/ui/theme";
import { Txt } from "@/ui/Txt";
import { useAuthPrompt } from "./auth-prompt";
import { gridHorizontalPadding } from "./grid";

type DiaryItem = {
  slug: string;
  title: string;
  poster: string;
  episodeNumber: number;
  episodesCount: number;
  watchedCount: number;
  resumeSeconds: number;
  timestamp: number;
  completed: boolean;
  archived: boolean;
};

function buildEntries(history: WatchHistoryItem[], archive: ArchivedHistoryItem[]): DiaryItem[] {
  const archivedSlugs = new Set(archive.map((item) => item.slug));
  const entries: DiaryItem[] = [];

  for (const item of history) {
    if (archivedSlugs.has(item.slug)) continue;
    const count = item.episodesCount;
    const watchedCount = item.watched?.length ? item.watched.length : item.episodeNumber;
    const completed = count > 0 && item.episodeNumber >= count && (item.resumeSeconds ?? 0) === 0;
    entries.push({
      slug: item.slug,
      title: item.title,
      poster: item.poster,
      episodeNumber: item.episodeNumber,
      episodesCount: count,
      watchedCount: Math.min(count || watchedCount, watchedCount),
      resumeSeconds: item.resumeSeconds ?? 0,
      timestamp: item.updatedAt || Date.now(),
      completed,
      archived: false,
    });
  }

  for (const item of archive) {
    const count = item.episodesCount;
    const watchedCount = item.watched?.length ? item.watched.length : item.episodeNumber;
    entries.push({
      slug: item.slug,
      title: item.title,
      poster: item.poster,
      episodeNumber: item.episodeNumber,
      episodesCount: count,
      watchedCount: Math.min(count || watchedCount, watchedCount),
      resumeSeconds: item.resumeSeconds ?? 0,
      timestamp: item.archivedAt,
      completed: count > 0 && item.episodeNumber >= count,
      archived: true,
    });
  }

  return entries.sort((a, b) => b.timestamp - a.timestamp);
}

function DiaryDate({ timestamp }: { timestamp: number }): ReactElement {
  const date = new Date(timestamp);
  const year = date.getFullYear();
  const showYear = year !== new Date().getFullYear();
  const month = date.toLocaleDateString(undefined, { month: "short" });
  const day = String(date.getDate()).padStart(2, "0");

  return (
    <View style={styles.dateCol}>
      <Txt style={styles.dateMonth} numberOfLines={1} maxFontSizeMultiplier={1.2}>
        {month}
      </Txt>
      <Txt style={styles.dateDay} numberOfLines={1} maxFontSizeMultiplier={1.2}>
        {day}
      </Txt>
      {showYear ? (
        <Txt style={styles.dateYear} numberOfLines={1} maxFontSizeMultiplier={1.2}>
          {year}
        </Txt>
      ) : null}
    </View>
  );
}

function DiaryRow({
  entry,
  compact,
  onWatch,
}: {
  entry: DiaryItem;
  compact: boolean;
  onWatch: (entry: DiaryItem) => void;
}): ReactElement {
  const action = entry.archived || entry.completed ? "Watch" : "Resume";
  const progress = entry.completed
    ? 100
    : entry.episodesCount > 0
      ? Math.min(100, (entry.watchedCount / entry.episodesCount) * 100)
      : 0;
  const statusLabel = entry.completed ? "Completed" : "In progress";
  const episodeLabel =
    entry.completed && entry.episodesCount > 0
      ? entry.episodesCount === 1
        ? "Watched"
        : `All ${entry.episodesCount} episodes`
      : `Episode ${entry.episodeNumber}${entry.episodesCount > 0 ? ` of ${entry.episodesCount}` : ""}`;

  return (
    <Pressable
      onPress={() => onWatch(entry)}
      accessibilityRole="button"
      accessibilityLabel={`${action} ${entry.title}, episode ${entry.episodeNumber}`}
      style={({ pressed }) => [styles.entry, pressed && styles.entryPressed]}
    >
      <DiaryDate timestamp={entry.timestamp} />

      <View style={styles.posterWrap}>
        <Poster url={entry.poster} title={entry.title} width={180} style={styles.poster} />
      </View>

      <View style={styles.main}>
        <Txt style={styles.entryTitle} numberOfLines={2} maxFontSizeMultiplier={1.3}>
          {entry.title}
        </Txt>
        <View style={styles.statusRow}>
          {entry.archived ? (
            <View style={styles.archivedPill}>
              <Txt style={styles.archivedPillText} maxFontSizeMultiplier={1.2}>
                Archived
              </Txt>
            </View>
          ) : null}
          <Txt
            style={[styles.statusText, entry.completed && styles.statusDone]}
            numberOfLines={1}
            maxFontSizeMultiplier={1.25}
          >
            {statusLabel}
          </Txt>
        </View>
        <Txt style={styles.episodeText} numberOfLines={1} maxFontSizeMultiplier={1.25}>
          {episodeLabel}
          {entry.resumeSeconds > 0 ? ` · ${formatTime(entry.resumeSeconds)}` : ""}
        </Txt>
        {entry.episodesCount > 0 ? (
          <View style={styles.track} accessible={false}>
            <View
              style={[
                styles.trackFill,
                entry.completed && styles.trackDone,
                { width: `${progress}%` },
              ]}
            />
          </View>
        ) : null}
      </View>

      <View style={[styles.actionBtn, compact && styles.actionBtnCompact]} pointerEvents="none">
        <Play size={14} color={colors.ink} fill={colors.ink} />
        {!compact ? (
          <Txt style={styles.actionText} numberOfLines={1} maxFontSizeMultiplier={1.2}>
            {action}
          </Txt>
        ) : null}
      </View>
    </Pressable>
  );
}

export function ArchiveScreen(): ReactElement {
  const { width } = useWindowDimensions();
  const insets = useSafeAreaInsets();
  const session = useSession();
  const busy = useAuthBusy();
  const history = useHistory();
  const { requireAuth } = useAuthPrompt();

  const safeWidth = width - insets.left - insets.right;
  const pad = gridHorizontalPadding(safeWidth);
  const padLeft = insets.left + pad;
  const padRight = insets.right + pad;
  const compactRow = safeWidth < 400;
  const signedIn = session.status === "in";
  const userId = session.status === "in" ? session.user.id : null;

  const [items, setItems] = useState<ArchivedHistoryItem[] | null>(null);
  const [filter, setFilter] = useState<"all" | "archived">("all");
  const [error, setError] = useState<string | null>(null);
  const [refreshing, setRefreshing] = useState(false);
  const reqIdRef = useRef(0);

  const loadArchive = useCallback(async (opts?: { pull?: boolean }) => {
    const reqId = ++reqIdRef.current;
    if (opts?.pull) setRefreshing(true);
    setError(null);
    try {
      const archived = await fetchArchive();
      if (reqId !== reqIdRef.current) return;
      for (const item of archived) {
        rememberPreview(item.slug, {
          title: item.title,
          poster: item.poster,
          episodesCount: item.episodesCount,
        });
      }
      setItems(archived);
    } catch (err) {
      if (reqId !== reqIdRef.current) return;
      if (err instanceof UnauthorizedError) return;
      setError(errorText(err));
    } finally {
      if (reqId === reqIdRef.current && opts?.pull) {
        setRefreshing(false);
      }
    }
  }, []);

  useFocusEffect(
    useCallback(() => {
      if (!userId) {
        reqIdRef.current += 1;
        setItems(null);
        setError(null);
        setRefreshing(false);
        return;
      }
      void loadArchive();
    }, [userId, loadArchive]),
  );

  const openEntry = (entry: DiaryItem) => {
    rememberPreview(entry.slug, {
      title: entry.title,
      poster: entry.poster,
      episodesCount: entry.episodesCount,
    });
    if (
      !requireAuth({
        slug: entry.slug,
        episode: entry.episodeNumber,
        title: entry.title,
        poster: entry.poster,
      })
    ) {
      return;
    }
    router.push({
      pathname: "/series/[slug]",
      params: { slug: entry.slug, episode: String(entry.episodeNumber) },
    });
  };

  const loading = session.status === "loading" || (signedIn && items === null && !error);
  const archive = items ?? [];
  const entries = signedIn ? buildEntries(history, archive) : [];
  const visibleEntries = filter === "archived" ? entries.filter((e) => e.archived) : entries;
  const ready = signedIn && items !== null;

  const subtitle = loading
    ? "Loading…"
    : ready && entries.length > 0
      ? `${entries.length} ${entries.length === 1 ? "show" : "shows"}`
      : undefined;

  const listHeader = (
    <View style={[styles.header, { paddingLeft: padLeft, paddingRight: padRight }]}>
      <SectionHeading big title="Diary" subtitle={subtitle} />
      {session.status === "error" ? (
        <SessionErrorBanner
          message={session.message}
          onRetry={() => void checkSession()}
          style={styles.banner}
        />
      ) : null}
      {ready && entries.length > 0 ? (
        <View style={styles.filters} accessibilityRole="radiogroup">
          <Pressable
            onPress={() => setFilter("all")}
            accessibilityRole="radio"
            accessibilityState={{ checked: filter === "all" }}
            style={({ pressed }) => [
              styles.chip,
              filter === "all" && styles.chipOn,
              pressed && filter !== "all" && styles.chipPressed,
            ]}
          >
            <Txt style={[styles.chipText, filter === "all" && styles.chipTextOn]}>
              All{" "}
              <Txt style={[styles.chipCount, filter === "all" && styles.chipCountOn]}>
                {entries.length}
              </Txt>
            </Txt>
          </Pressable>
          <Pressable
            onPress={() => setFilter("archived")}
            accessibilityRole="radio"
            accessibilityState={{ checked: filter === "archived" }}
            style={({ pressed }) => [
              styles.chip,
              filter === "archived" && styles.chipOn,
              pressed && filter !== "archived" && styles.chipPressed,
            ]}
          >
            <Txt style={[styles.chipText, filter === "archived" && styles.chipTextOn]}>
              Archived{" "}
              <Txt style={[styles.chipCount, filter === "archived" && styles.chipCountOn]}>
                {archive.length}
              </Txt>
            </Txt>
          </Pressable>
        </View>
      ) : null}
      {loading ? (
        <View style={styles.skeletonList}>
          {Array.from({ length: 4 }).map((_, idx) => (
            <View key={idx} style={styles.entry}>
              <Skeleton style={styles.dateSkeleton} />
              <Skeleton style={styles.posterSkeleton} />
              <View style={styles.main}>
                <Skeleton style={styles.titleSkeleton} />
                <Skeleton style={styles.subSkeleton} />
                <Skeleton style={styles.trackSkeleton} />
              </View>
            </View>
          ))}
        </View>
      ) : null}
    </View>
  );

  const listEmpty = loading ? null : !signedIn ? (
    <View style={{ paddingLeft: padLeft, paddingRight: padRight }}>
      <EmptyState
        icon={<Archive size={28} color={colors.accent} />}
        title="Sign in to see your diary"
        message="Dramas you watch or remove from Up Next are kept here and synced across devices."
        action={
          <GoogleSignInButton
            busy={busy === "signin"}
            disabled={busy !== null}
            onPress={() => void signIn().catch(() => {})}
          />
        }
      />
    </View>
  ) : error ? (
    <View style={{ paddingLeft: padLeft, paddingRight: padRight }}>
      <ErrorState
        title="We couldn’t load your diary"
        message={error}
        onRetry={() => {
          if (userId) void loadArchive();
        }}
      />
    </View>
  ) : visibleEntries.length === 0 ? (
    <View style={{ paddingLeft: padLeft, paddingRight: padRight }}>
      <EmptyState
        icon={<Archive size={28} color={colors.accent} />}
        title={filter === "archived" ? "Nothing in your archive yet" : "Your diary is empty"}
        message={
          filter === "archived"
            ? "Series you remove from Up Next show up here."
            : "Episodes you watch or archive will appear here by date."
        }
      />
    </View>
  ) : null;

  return (
    <View style={[styles.screen, { paddingTop: insets.top }]}>
      <FlatList<DiaryItem>
        data={ready ? visibleEntries : []}
        keyExtractor={(item) => `${item.archived ? "a" : "h"}-${item.slug}`}
        ListHeaderComponent={listHeader}
        ListEmptyComponent={listEmpty ?? undefined}
        ItemSeparatorComponent={() => <View style={styles.separator} />}
        contentContainerStyle={[
          styles.content,
          { paddingBottom: Math.max(24, insets.bottom + 16) },
        ]}
        refreshControl={
          signedIn ? (
            <RefreshControl
              refreshing={refreshing}
              onRefresh={() => {
                if (userId) {
                  void Promise.allSettled([loadArchive({ pull: true }), syncHistoryNow()]);
                }
              }}
              tintColor={colors.accent}
              colors={[colors.accent]}
              progressBackgroundColor={colors.surf}
            />
          ) : undefined
        }
        renderItem={({ item }) => (
          <View style={{ paddingLeft: padLeft, paddingRight: padRight }}>
            <DiaryRow entry={item} compact={compactRow} onWatch={openEntry} />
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
  header: {
    paddingTop: 14,
    paddingBottom: 14,
  },
  banner: {
    marginBottom: 16,
  },
  filters: {
    flexDirection: "row",
    alignItems: "center",
    gap: 8,
    marginBottom: 6,
  },
  chip: {
    minHeight: 38,
    paddingHorizontal: 15,
    borderRadius: radiusPill,
    borderWidth: 1,
    borderColor: colors.line,
    backgroundColor: colors.surf,
    justifyContent: "center",
    alignItems: "center",
  },
  chipOn: {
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
  chipTextOn: {
    color: colors.onAccent,
  },
  chipCount: {
    fontSize: 13,
    fontWeight: "700",
    color: colors.dim,
    fontVariant: ["tabular-nums"],
  },
  chipCountOn: {
    color: colors.onAccent,
    opacity: 0.72,
  },
  skeletonList: {
    gap: 10,
    marginTop: 8,
  },
  separator: {
    height: 10,
  },
  entry: {
    flexDirection: "row",
    alignItems: "center",
    gap: 12,
    paddingVertical: 13,
    paddingHorizontal: 12,
    borderRadius: radiusLg,
    borderWidth: 1,
    borderColor: colors.line,
    backgroundColor: colors.surf,
  },
  entryPressed: {
    backgroundColor: colors.raised,
    borderColor: colors.lineStrong,
  },
  dateCol: {
    width: 40,
    alignItems: "center",
    justifyContent: "center",
    flexShrink: 0,
  },
  dateMonth: {
    fontSize: 11,
    fontWeight: "700",
    color: colors.accent,
  },
  dateDay: {
    fontSize: 23,
    fontWeight: "800",
    lineHeight: 26,
    color: colors.ink,
    fontVariant: ["tabular-nums"],
  },
  dateYear: {
    fontSize: 10,
    fontWeight: "600",
    color: colors.dim,
    marginTop: 1,
    fontVariant: ["tabular-nums"],
  },
  posterWrap: {
    width: 50,
    height: 72,
    borderRadius: 10,
    overflow: "hidden",
    backgroundColor: colors.raised,
    borderWidth: 1,
    borderColor: colors.line,
    flexShrink: 0,
  },
  poster: {
    width: "100%",
    height: "100%",
    borderRadius: 0,
  },
  main: {
    flex: 1,
    minWidth: 0,
  },
  entryTitle: {
    fontSize: 15,
    fontWeight: "800",
    lineHeight: 19,
    letterSpacing: -0.35,
    color: colors.ink,
  },
  statusRow: {
    flexDirection: "row",
    flexWrap: "wrap",
    alignItems: "center",
    gap: 6,
    marginTop: 4,
  },
  archivedPill: {
    paddingHorizontal: 7,
    paddingVertical: 2,
    borderRadius: radiusPill,
    backgroundColor: colors.raised,
    borderWidth: 1,
    borderColor: colors.line,
  },
  archivedPillText: {
    fontSize: 10,
    fontWeight: "700",
    color: colors.dim,
  },
  statusText: {
    fontSize: 12,
    fontWeight: "700",
    color: colors.dim,
  },
  statusDone: {
    color: colors.done,
  },
  episodeText: {
    marginTop: 2,
    fontSize: 12,
    fontWeight: "600",
    color: colors.quiet,
    fontVariant: ["tabular-nums"],
  },
  track: {
    height: 4,
    borderRadius: 2,
    backgroundColor: "rgba(255, 255, 255, 0.16)",
    overflow: "hidden",
    marginTop: 8,
    maxWidth: 240,
  },
  trackFill: {
    height: "100%",
    backgroundColor: colors.accent,
  },
  trackDone: {
    backgroundColor: colors.done,
  },
  actionBtn: {
    minHeight: 38,
    paddingHorizontal: 14,
    borderRadius: radiusPill,
    borderWidth: 1,
    borderColor: colors.lineStrong,
    backgroundColor: colors.glass,
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "center",
    gap: 6,
    flexShrink: 0,
  },
  actionBtnCompact: {
    width: 40,
    height: 40,
    paddingHorizontal: 0,
  },
  actionText: {
    fontSize: 13,
    fontWeight: "700",
    color: colors.ink,
  },
  dateSkeleton: {
    width: 36,
    height: 44,
    borderRadius: 10,
  },
  posterSkeleton: {
    width: 50,
    height: 72,
    borderRadius: 10,
  },
  titleSkeleton: {
    width: "70%",
    height: 15,
    borderRadius: 6,
  },
  subSkeleton: {
    width: "46%",
    height: 11,
    marginTop: 8,
    borderRadius: 5,
  },
  trackSkeleton: {
    width: "60%",
    height: 4,
    marginTop: 10,
    borderRadius: 2,
  },
});
