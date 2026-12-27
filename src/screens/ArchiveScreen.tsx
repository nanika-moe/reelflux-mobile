import { router, useFocusEffect } from "expo-router";
import { LogIn, Play } from "lucide-react-native";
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
import { fetchArchive } from "@/lib/history-store";
import { errorText } from "@/lib/errors";
import { checkSession, useSession } from "@/lib/session";
import type { ArchivedHistoryItem } from "@/lib/types";
import { SessionErrorBanner } from "@/ui/Brand";
import { Button } from "@/ui/Button";
import { PosterCard } from "@/ui/PosterCard";
import { SectionHeading } from "@/ui/SectionHeading";
import { EmptyState, ErrorState, Skeleton } from "@/ui/States";
import { colors, radius } from "@/ui/theme";
import { Txt } from "@/ui/Txt";
import { useAuthPrompt } from "./auth-prompt";
import {
  formatArchivedDate,
  GRID_GAP,
  gridCardWidth,
  gridColumns,
  gridHorizontalPadding,
} from "./grid";

export function ArchiveScreen(): ReactElement {
  const { width } = useWindowDimensions();
  const insets = useSafeAreaInsets();
  const session = useSession();
  const { promptSignIn, requireAuth } = useAuthPrompt();

  const safeWidth = width - insets.left - insets.right;
  const columns = gridColumns(safeWidth);
  const pad = gridHorizontalPadding(safeWidth);
  const cardWidth = gridCardWidth(safeWidth, columns, pad);
  const padLeft = insets.left + pad;
  const padRight = insets.right + pad;
  const signedIn = session.status === "in";
  const userId = session.status === "in" ? session.user.id : null;

  const [items, setItems] = useState<ArchivedHistoryItem[] | null>(null);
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

  const openItem = (item: ArchivedHistoryItem) => {
    rememberPreview(item.slug, {
      title: item.title,
      poster: item.poster,
      episodesCount: item.episodesCount,
    });
    if (
      !requireAuth({
        slug: item.slug,
        episode: item.episodeNumber,
        title: item.title,
        poster: item.poster,
      })
    ) {
      return;
    }
    router.push({
      pathname: "/series/[slug]",
      params: { slug: item.slug, episode: String(item.episodeNumber) },
    });
  };

  const loading = session.status === "loading" || (signedIn && items === null && !error);
  const aside = loading
    ? "Loading…"
    : signedIn && items
      ? `${items.length} ${items.length === 1 ? "title" : "titles"}`
      : undefined;

  const listHeader = (
    <View style={[styles.header, { paddingLeft: padLeft, paddingRight: padRight }]}>
      <SectionHeading title="Archive" aside={aside} />
      {session.status === "error" ? (
        <SessionErrorBanner
          message={session.message}
          onRetry={() => void checkSession()}
          style={styles.banner}
        />
      ) : null}
      {loading ? (
        <View style={styles.skeletonGrid}>
          {Array.from({ length: columns * 2 }).map((_, idx) => (
            <View key={idx} style={{ width: cardWidth }}>
              <Skeleton style={styles.skeletonPoster} />
              <Skeleton style={styles.skeletonLine} />
            </View>
          ))}
        </View>
      ) : null}
    </View>
  );

  const listEmpty = loading ? null : !signedIn ? (
    <View style={[styles.signInBox, { marginLeft: padLeft, marginRight: padRight }]}>
      <Txt style={styles.signInTitle}>Sign in to see your archive.</Txt>
      <Txt style={styles.signInText}>
        Series you remove from Continue Watching are kept here.
      </Txt>
      <Button
        label="Sign in"
        variant="primary"
        onPress={() => promptSignIn({ reason: "Sign in to view your archived series." })}
        icon={<LogIn size={15} color="#000000" />}
        style={styles.signInAction}
      />
    </View>
  ) : error ? (
    <ErrorState
      title="We couldn’t load your archive."
      message={error}
      onRetry={() => {
        if (userId) void loadArchive();
      }}
    />
  ) : items && items.length === 0 ? (
    <EmptyState
      title="Nothing in your archive yet."
      message="Series you remove from Continue Watching show up here."
    />
  ) : null;

  return (
    <View style={[styles.screen, { paddingTop: insets.top }]}>
      <FlatList<ArchivedHistoryItem>
        key={columns}
        data={signedIn && !loading ? (items ?? []) : []}
        numColumns={columns}
        keyExtractor={(item) => item.slug}
        ListHeaderComponent={listHeader}
        ListEmptyComponent={listEmpty ?? undefined}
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
          signedIn ? (
            <RefreshControl
              refreshing={refreshing}
              onRefresh={() => {
                if (userId) void loadArchive({ pull: true });
              }}
              tintColor={colors.accent}
              colors={[colors.accent]}
              progressBackgroundColor={colors.bg2}
            />
          ) : undefined
        }
        renderItem={({ item }) => {
          const dateLabel = formatArchivedDate(item.archivedAt);
          const subtitle = dateLabel
            ? `EP ${item.episodeNumber} / ${item.episodesCount} · ${dateLabel}`
            : `EP ${item.episodeNumber} / ${item.episodesCount}`;
          return (
            <View style={[styles.gridCell, { width: cardWidth }]}>
              <PosterCard
                title={item.title}
                poster={item.poster}
                posterWidth={Math.min(360, Math.max(220, Math.round(cardWidth * 2)))}
                subtitle={subtitle}
                onPress={() => openItem(item)}
                footer={
                  <Pressable
                    onPress={() => openItem(item)}
                    accessibilityRole="button"
                    accessibilityLabel={`Watch ${item.title} again from episode ${item.episodeNumber}`}
                    style={({ pressed }) => [styles.watchBtn, pressed && styles.watchBtnPressed]}
                  >
                    <Play size={11} color={colors.accent} fill={colors.accent} />
                    <Txt
                      style={styles.watchBtnText}
                      numberOfLines={1}
                      maxFontSizeMultiplier={1.2}
                    >
                      Watch again
                    </Txt>
                  </Pressable>
                }
              />
            </View>
          );
        }}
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
    paddingBottom: 6,
  },
  banner: {
    marginBottom: 14,
  },
  skeletonGrid: {
    flexDirection: "row",
    flexWrap: "wrap",
    gap: GRID_GAP,
    marginTop: 8,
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
  signInBox: {
    marginTop: 24,
    padding: 20,
    borderRadius: radius,
    borderWidth: 1,
    borderColor: colors.borderHover,
    backgroundColor: colors.bg2,
    alignItems: "center",
  },
  signInTitle: {
    fontSize: 16,
    fontWeight: "600",
    color: colors.text,
    textAlign: "center",
  },
  signInText: {
    marginTop: 6,
    fontSize: 13,
    lineHeight: 19,
    color: colors.text2,
    textAlign: "center",
    maxWidth: 320,
  },
  signInAction: {
    marginTop: 16,
  },
  gridCell: {
    marginBottom: 18,
  },
  watchBtn: {
    minHeight: 34,
    paddingHorizontal: 8,
    borderRadius: radius,
    borderWidth: 1,
    borderColor: colors.borderHover,
    backgroundColor: colors.raised,
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "center",
    gap: 5,
  },
  watchBtnPressed: {
    borderColor: colors.accent,
    backgroundColor: "rgba(246, 130, 31, 0.12)",
  },
  watchBtnText: {
    fontSize: 11,
    fontWeight: "500",
    color: colors.text2,
    flexShrink: 1,
  },
});
