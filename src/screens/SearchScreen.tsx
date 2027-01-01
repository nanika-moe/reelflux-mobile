import { router } from "expo-router";
import { Search, X } from "lucide-react-native";
import { type ComponentRef, type ReactElement, useRef, useState } from "react";
import {
  ActivityIndicator,
  FlatList,
  Keyboard,
  Pressable,
  StyleSheet,
  TextInput,
  useWindowDimensions,
  View,
} from "react-native";
import { useSafeAreaInsets } from "react-native-safe-area-context";
import { UnauthorizedError } from "@/lib/api";
import { parseSeriesLink, rememberPreview, searchSeries } from "@/lib/catalog";
import { errorText } from "@/lib/errors";
import { checkSession, signIn, useAuthBusy, useSession } from "@/lib/session";
import type { CatalogCard } from "@/lib/types";
import { GoogleSignInButton, SessionErrorBanner } from "@/ui/Brand";
import { Button } from "@/ui/Button";
import { PosterCard } from "@/ui/PosterCard";
import { SectionHeading } from "@/ui/SectionHeading";
import { EmptyState, ErrorState, Skeleton } from "@/ui/States";
import { colors, radius, radiusPill } from "@/ui/theme";
import { useAuthPrompt } from "./auth-prompt";
import {
  dedupeBySlug,
  GRID_GAP,
  gridCardWidth,
  gridColumns,
  gridHorizontalPadding,
} from "./grid";

function formatResultSubtitle(card: CatalogCard): string | undefined {
  const parts: string[] = [];
  if (card.episodesCount && card.episodesCount > 0) {
    parts.push(card.episodesCount === 1 ? "1 episode" : `${card.episodesCount} episodes`);
  }
  if (card.language) {
    parts.push(card.language);
  }
  return parts.length > 0 ? parts.join(" · ") : undefined;
}

export function SearchScreen(): ReactElement {
  const { width } = useWindowDimensions();
  const insets = useSafeAreaInsets();
  const session = useSession();
  const busy = useAuthBusy();
  const { promptSignIn, requireAuth } = useAuthPrompt();

  const safeWidth = width - insets.left - insets.right;
  const columns = gridColumns(safeWidth);
  const pad = gridHorizontalPadding(safeWidth);
  const cardWidth = gridCardWidth(safeWidth, columns, pad);
  const padLeft = insets.left + pad;
  const padRight = insets.right + pad;
  const signedIn = session.status === "in";

  const [query, setQuery] = useState("");
  const [submitted, setSubmitted] = useState("");
  const [results, setResults] = useState<CatalogCard[] | null>(null);
  const [searching, setSearching] = useState(false);
  const [searchError, setSearchError] = useState<string | null>(null);
  const [focused, setFocused] = useState(false);

  const reqIdRef = useRef(0);
  const inputRef = useRef<ComponentRef<typeof TextInput>>(null);

  const runSearch = async (raw: string) => {
    const trimmed = raw.trim();
    if (!trimmed) {
      reqIdRef.current += 1;
      setSubmitted("");
      setResults(null);
      setSearching(false);
      setSearchError(null);
      return;
    }

    const link = parseSeriesLink(trimmed);
    if (link) {
      Keyboard.dismiss();
      if (!requireAuth({ slug: link.slug, episode: link.episode })) {
        return;
      }
      router.push({
        pathname: "/series/[slug]",
        params: { slug: link.slug, episode: String(link.episode) },
      });
      return;
    }

    if (!signedIn) {
      promptSignIn({
        reason: "Sign in to search the full drama catalog.",
        onSuccess: () => {
          void runSearchAuthorized(trimmed);
        },
      });
      return;
    }

    await runSearchAuthorized(trimmed);
  };

  const runSearchAuthorized = async (trimmed: string) => {
    const reqId = ++reqIdRef.current;
    setSubmitted(trimmed);
    setResults(null);
    setSearching(true);
    setSearchError(null);
    Keyboard.dismiss();

    try {
      const data = await searchSeries(trimmed);
      if (reqId !== reqIdRef.current) return;
      const deduped = dedupeBySlug(data);
      for (const card of deduped) {
        rememberPreview(card.slug, {
          title: card.title,
          poster: card.poster,
          episodesCount: card.episodesCount ?? 0,
        });
      }
      setResults(deduped);
    } catch (err) {
      if (reqId !== reqIdRef.current) return;
      if (err instanceof UnauthorizedError) {
        setResults(null);
        setSubmitted("");
        promptSignIn({
          reason: "Your session expired. Sign in to search dramas.",
        });
        return;
      }
      setSearchError(errorText(err));
    } finally {
      if (reqId === reqIdRef.current) {
        setSearching(false);
      }
    }
  };

  const clear = () => {
    reqIdRef.current += 1;
    setQuery("");
    setSubmitted("");
    setResults(null);
    setSearching(false);
    setSearchError(null);
    inputRef.current?.focus();
  };

  const openCard = (card: CatalogCard) => {
    rememberPreview(card.slug, {
      title: card.title,
      poster: card.poster,
      episodesCount: card.episodesCount ?? 0,
    });
    if (!requireAuth({ slug: card.slug, episode: 1, title: card.title, poster: card.poster })) {
      return;
    }
    router.push({
      pathname: "/series/[slug]",
      params: { slug: card.slug, episode: "1" },
    });
  };

  const aside = searching
    ? "Searching…"
    : results !== null
      ? `${results.length} ${results.length === 1 ? "title" : "titles"}`
      : undefined;

  const listHeader = (
    <View style={[styles.header, { paddingLeft: padLeft, paddingRight: padRight }]}>
      <SectionHeading
        big
        title={submitted ? `Results for “${submitted}”` : "Search"}
        subtitle={aside}
      />

      {session.status === "error" ? (
        <SessionErrorBanner
          message={session.message}
          onRetry={() => void checkSession()}
          style={styles.banner}
        />
      ) : null}

      <View style={[styles.inputWrap, focused && styles.inputWrapFocused]}>
        <View style={styles.inputIcon} pointerEvents="none">
          {searching ? (
            <ActivityIndicator size="small" color={colors.accent} />
          ) : (
            <Search size={18} color={focused ? colors.accent : colors.dim} />
          )}
        </View>
        <TextInput
          ref={inputRef}
          value={query}
          onChangeText={setQuery}
          onFocus={() => setFocused(true)}
          onBlur={() => setFocused(false)}
          onSubmitEditing={() => void runSearch(query)}
          placeholder="Search dramas or paste a Reelflux link"
          placeholderTextColor={colors.quiet}
          returnKeyType="search"
          autoCorrect={false}
          autoCapitalize="none"
          keyboardAppearance="dark"
          selectionColor={colors.accent}
          accessibilityLabel="Search dramas"
          maxFontSizeMultiplier={1.4}
          style={styles.input}
        />
        {query.length > 0 ? (
          <Pressable
            onPress={clear}
            accessibilityRole="button"
            accessibilityLabel="Clear search"
            style={({ pressed }) => [styles.clearBtn, pressed && styles.pressed]}
          >
            <X size={18} color={colors.dim} />
          </Pressable>
        ) : null}
      </View>

      {searching ? (
        <View style={styles.skeletonGrid}>
          {Array.from({ length: columns * 2 }).map((_, idx) => (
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

  const listEmpty = searching ? null : !signedIn && !submitted ? (
    <View style={{ paddingLeft: padLeft, paddingRight: padRight }}>
      <EmptyState
        icon={<Search size={28} color={colors.accent} />}
        title="Sign in to search"
        message="Search the full catalog or paste a Reelflux series link to jump straight in."
        action={
          <GoogleSignInButton
            busy={busy === "signin"}
            disabled={busy !== null}
            onPress={() => void signIn().catch(() => {})}
          />
        }
      />
    </View>
  ) : searchError ? (
    <View style={{ paddingLeft: padLeft, paddingRight: padRight }}>
      <ErrorState
        title="The search did not load"
        message={searchError}
        onRetry={() => void runSearch(submitted || query)}
      />
    </View>
  ) : results !== null && results.length === 0 ? (
    <View style={{ paddingLeft: padLeft, paddingRight: padRight }}>
      <EmptyState
        icon={<Search size={28} color={colors.accent} />}
        title={`No dramas found for “${submitted}”`}
        message="Check the spelling, or paste a Reelflux series link."
        action={<Button label="Clear search" size="sm" onPress={clear} />}
      />
    </View>
  ) : !submitted ? (
    <View style={{ paddingLeft: padLeft, paddingRight: padRight }}>
      <EmptyState
        icon={<Search size={28} color={colors.accent} />}
        title="Search dramas by title"
        message="You can also paste a Reelflux link like /series/..."
      />
    </View>
  ) : null;

  return (
    <View style={[styles.screen, { paddingTop: insets.top }]}>
      <FlatList<CatalogCard>
        key={columns}
        data={searching ? [] : (results ?? [])}
        numColumns={columns}
        keyExtractor={(item) => item.slug}
        keyboardShouldPersistTaps="handled"
        keyboardDismissMode="on-drag"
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
        renderItem={({ item }) => (
          <View style={[styles.gridCell, { width: cardWidth }]}>
            <PosterCard
              title={item.title}
              poster={item.poster}
              posterWidth={Math.min(360, Math.max(220, Math.round(cardWidth * 2)))}
              rating={item.rating}
              subtitle={formatResultSubtitle(item)}
              onPress={() => openCard(item)}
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
  header: {
    paddingTop: 14,
    paddingBottom: 16,
  },
  banner: {
    marginBottom: 16,
  },
  inputWrap: {
    position: "relative",
    flexDirection: "row",
    alignItems: "center",
    minHeight: 48,
    paddingLeft: 4,
    paddingRight: 4,
    backgroundColor: colors.surf,
    borderWidth: 1,
    borderColor: colors.line,
    borderRadius: radiusPill,
  },
  inputWrapFocused: {
    borderColor: colors.accent,
  },
  inputIcon: {
    width: 42,
    height: 44,
    alignItems: "center",
    justifyContent: "center",
  },
  input: {
    flex: 1,
    minWidth: 0,
    minHeight: 46,
    paddingRight: 10,
    fontSize: 15,
    fontWeight: "500",
    color: colors.ink,
  },
  clearBtn: {
    width: 40,
    height: 40,
    borderRadius: radiusPill,
    alignItems: "center",
    justifyContent: "center",
  },
  pressed: {
    backgroundColor: colors.raised,
  },
  skeletonGrid: {
    flexDirection: "row",
    flexWrap: "wrap",
    gap: GRID_GAP,
    marginTop: 18,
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
});
