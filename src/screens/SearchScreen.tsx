import { router } from "expo-router";
import { LogIn, Search, Star, X } from "lucide-react-native";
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
import { checkSession, useSession } from "@/lib/session";
import type { CatalogCard } from "@/lib/types";
import { SessionErrorBanner } from "@/ui/Brand";
import { Button } from "@/ui/Button";
import { PosterCard } from "@/ui/PosterCard";
import { SectionHeading } from "@/ui/SectionHeading";
import { EmptyState, ErrorState, Skeleton } from "@/ui/States";
import { colors, radius } from "@/ui/theme";
import { Txt } from "@/ui/Txt";
import { useAuthPrompt } from "./auth-prompt";
import {
  dedupeBySlug,
  GRID_GAP,
  gridCardWidth,
  gridColumns,
  gridHorizontalPadding,
} from "./grid";

export function SearchScreen(): ReactElement {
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

  const [query, setQuery] = useState("");
  const [submitted, setSubmitted] = useState("");
  const [results, setResults] = useState<CatalogCard[] | null>(null);
  const [searching, setSearching] = useState(false);
  const [searchError, setSearchError] = useState<string | null>(null);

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
      <SectionHeading title={submitted ? `Results for “${submitted}”` : "Search"} aside={aside} />

      {session.status === "error" ? (
        <SessionErrorBanner
          message={session.message}
          onRetry={() => void checkSession()}
          style={styles.banner}
        />
      ) : null}

      <View style={styles.inputWrap}>
        <View style={styles.inputIcon} pointerEvents="none">
          {searching ? (
            <ActivityIndicator size="small" color={colors.accent} />
          ) : (
            <Search size={18} color={colors.text3} />
          )}
        </View>
        <TextInput
          ref={inputRef}
          value={query}
          onChangeText={setQuery}
          onSubmitEditing={() => void runSearch(query)}
          placeholder="Search dramas or paste a Reelflux link"
          placeholderTextColor={colors.text3}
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
            <X size={18} color={colors.text2} />
          </Pressable>
        ) : null}
      </View>

      {searching ? (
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

  const listEmpty = searching ? null : !signedIn && !submitted ? (
    <View style={[styles.signInBox, { marginLeft: padLeft, marginRight: padRight }]}>
      <Txt style={styles.signInTitle}>Sign in to search</Txt>
      <Txt style={styles.signInText}>
        Search the full catalog or paste a Reelflux series link to jump straight in.
      </Txt>
      <Button
        label="Sign in"
        variant="primary"
        onPress={() => promptSignIn({ reason: "Sign in to search the full drama catalog." })}
        icon={<LogIn size={15} color="#000000" />}
        style={styles.signInAction}
      />
    </View>
  ) : searchError ? (
    <ErrorState
      title="Search failed."
      message={searchError}
      onRetry={() => void runSearch(submitted || query)}
    />
  ) : results !== null && results.length === 0 ? (
    <EmptyState
      title={`No dramas found for “${submitted}”`}
      message="Check the spelling, or paste a Reelflux series link."
    />
  ) : !submitted ? (
    <EmptyState
      title="Search dramas by title"
      message="You can also paste a Reelflux link like /series/..."
    />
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
    paddingBottom: 14,
  },
  banner: {
    marginBottom: 14,
  },
  inputWrap: {
    position: "relative",
    flexDirection: "row",
    alignItems: "center",
    minHeight: 48,
    backgroundColor: colors.bg3,
    borderWidth: 1,
    borderColor: colors.borderHover,
    borderRadius: radius,
  },
  inputIcon: {
    width: 44,
    height: 44,
    alignItems: "center",
    justifyContent: "center",
  },
  input: {
    flex: 1,
    minWidth: 0,
    minHeight: 46,
    paddingRight: 8,
    fontSize: 15,
    color: colors.text,
  },
  clearBtn: {
    width: 44,
    height: 44,
    alignItems: "center",
    justifyContent: "center",
  },
  pressed: {
    opacity: 0.65,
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
});
