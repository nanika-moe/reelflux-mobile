import { Image } from "expo-image";
import { LinearGradient } from "expo-linear-gradient";
import { ArrowUpRight, Pause, Play, Star } from "lucide-react-native";
import { type ReactElement, useEffect, useState } from "react";
import { Pressable, StyleSheet, useWindowDimensions, View } from "react-native";
import { useReducedMotion } from "react-native-reanimated";
import { resizedPosterUrl } from "@/lib/poster";
import type { CatalogCard, SeriesInfo, WatchHistoryItem } from "@/lib/types";
import { BrandMark } from "./Brand";
import { Button } from "./Button";
import { Poster } from "./Poster";
import { colors, radius, radiusLg, radiusPill } from "./theme";
import { Txt } from "./Txt";

const AUTO_ADVANCE_MS = 8000;

export function FeaturedCard({
  slides,
  seriesBySlug,
  history = [],
  onActiveSlugChange,
  onSelectCard,
}: {
  slides: readonly CatalogCard[];
  seriesBySlug?: ReadonlyMap<string, SeriesInfo>;
  history?: readonly WatchHistoryItem[];
  onActiveSlugChange?: (slug: string) => void;
  onSelectCard: (card: CatalogCard, episode: number, series: SeriesInfo | null) => void;
}): ReactElement | null {
  const { width } = useWindowDimensions();
  const reducedMotion = useReducedMotion();
  const compact = width < 360;
  const [index, setIndex] = useState(0);
  const [paused, setPaused] = useState(false);

  const count = slides.length;
  const active = count > 0 ? index % count : 0;
  const card = slides[active];
  const cardSlug = card?.slug ?? null;

  useEffect(() => {
    if (cardSlug) {
      onActiveSlugChange?.(cardSlug);
    }
  }, [cardSlug, onActiveSlugChange]);

  useEffect(() => {
    if (count <= 1 || paused || reducedMotion) return;
    const timer = setTimeout(() => {
      setIndex((cur) => (cur + 1) % count);
    }, AUTO_ADVANCE_MS);
    return () => clearTimeout(timer);
  }, [active, count, paused, reducedMotion]);

  if (!card) return null;

  const series = seriesBySlug?.get(card.slug) ?? null;
  const historyItem = history.find((item) => item.slug === card.slug);
  const resumeEpisode = historyItem ? historyItem.episodeNumber : 1;
  const poster = series?.poster || card.poster;
  const episodes = series?.episodes.length || card.episodesCount;
  const rating = series?.rating ?? card.rating;
  const genres = series?.genres ?? [];
  const bgUri = poster.startsWith("https://") ? resizedPosterUrl(poster, 360) : null;
  const ctaLabel = historyItem ? `Continue episode ${resumeEpisode}` : "Watch episode 1";

  const metaParts: string[] = [];
  if (episodes && episodes > 0) {
    metaParts.push(episodes === 1 ? "1 episode" : `${episodes} episodes`);
  }
  if (card.language) {
    metaParts.push(card.language);
  }
  for (const genre of genres.slice(0, 2)) {
    metaParts.push(genre);
  }

  const openCurrent = () => onSelectCard(card, resumeEpisode, series);

  return (
    <View style={styles.container}>
      {bgUri ? (
        <Image
          source={{ uri: bgUri }}
          recyclingKey={`spotlight-bg:${card.slug}`}
          style={StyleSheet.absoluteFill}
          contentFit="cover"
          contentPosition="top"
          blurRadius={28}
          cachePolicy="memory-disk"
          accessible={false}
        />
      ) : null}
      <LinearGradient
        colors={["rgba(11,11,13,0.72)", "rgba(11,11,13,0.52)", "rgba(11,11,13,0.92)", colors.bg]}
        locations={[0, 0.34, 0.78, 1]}
        style={StyleSheet.absoluteFill}
        pointerEvents="none"
      />
      <LinearGradient
        colors={["rgba(11,11,13,0.88)", "rgba(11,11,13,0.28)", "rgba(11,11,13,0.54)"]}
        start={{ x: 0, y: 0.5 }}
        end={{ x: 1, y: 0.5 }}
        style={StyleSheet.absoluteFill}
        pointerEvents="none"
      />

      <Pressable
        onPress={openCurrent}
        accessibilityRole="button"
        accessibilityLabel={`Spotlight: ${card.title}. ${ctaLabel}`}
        style={({ pressed }) => [styles.body, compact && styles.bodyCompact, pressed && styles.pressed]}
      >
        <View style={styles.topRow}>
          <View style={styles.copyCol}>
            <View style={styles.eyebrow}>
              <BrandMark size={18} color={colors.accent} />
              <Txt style={styles.eyebrowText} maxFontSizeMultiplier={1.2}>
                SPOTLIGHT
              </Txt>
              <View style={styles.eyebrowBadge}>
                <Txt style={styles.eyebrowBadgeText} maxFontSizeMultiplier={1.2}>
                  Newest
                </Txt>
              </View>
            </View>

            <Txt
              style={[styles.title, compact && styles.titleCompact]}
              numberOfLines={3}
              maxFontSizeMultiplier={1.3}
            >
              {card.title}
            </Txt>

            <View style={styles.metaRow}>
              {rating ? (
                <View style={styles.ratingWrap}>
                  <Star size={13} color={colors.accent} fill={colors.accent} />
                  <Txt style={styles.ratingText} maxFontSizeMultiplier={1.25}>
                    {rating}
                  </Txt>
                </View>
              ) : null}
              {metaParts.map((part, idx) => (
                <View key={`${part}-${idx}`} style={styles.metaItem}>
                  {(rating || idx > 0) && <View style={styles.metaDot} />}
                  <Txt style={styles.metaText} numberOfLines={1} maxFontSizeMultiplier={1.25}>
                    {part}
                  </Txt>
                </View>
              ))}
            </View>

            {series?.description ? (
              <Txt style={styles.desc} numberOfLines={2} maxFontSizeMultiplier={1.25}>
                {series.description}
              </Txt>
            ) : null}
          </View>

          <Poster
            url={poster}
            title={card.title}
            width={360}
            style={[styles.poster, compact && styles.posterCompact]}
          />
        </View>

        <View style={styles.ctaRow}>
          <Button
            label={ctaLabel}
            variant="primary"
            size="sm"
            icon={<ArrowUpRight size={16} color={colors.onAccent} />}
            iconPosition="right"
            onPress={openCurrent}
            style={styles.ctaBtn}
          />
        </View>
      </Pressable>

      {count > 1 ? (
        <View style={[styles.reel, compact && styles.reelCompact]}>
          {!reducedMotion ? (
            <Pressable
              onPress={() => setPaused((p) => !p)}
              accessibilityRole="button"
              accessibilityLabel={paused ? "Resume spotlight" : "Pause spotlight"}
              hitSlop={4}
              style={({ pressed }) => [styles.pauseBtn, pressed && styles.pauseBtnPressed]}
            >
              {paused ? (
                <Play size={13} color={colors.ink} fill={colors.ink} />
              ) : (
                <Pause size={13} color={colors.ink} fill={colors.ink} />
              )}
            </Pressable>
          ) : null}

          <View style={styles.thumbs}>
            {slides.map((slide, i) => {
              const isOn = i === active;
              const thumbUri = slide.poster.startsWith("https://")
                ? resizedPosterUrl(slide.poster, 180)
                : slide.poster;
              return (
                <Pressable
                  key={slide.slug}
                  onPress={() => setIndex(i)}
                  accessibilityRole="button"
                  accessibilityLabel={slide.title}
                  accessibilityState={{ selected: isOn }}
                  style={({ pressed }) => [
                    styles.thumb,
                    isOn && styles.thumbOn,
                    pressed && styles.thumbPressed,
                  ]}
                >
                  <Image
                    source={{ uri: thumbUri }}
                    recyclingKey={`spotlight-thumb:${slide.slug}`}
                    style={styles.thumbImg}
                    contentFit="cover"
                    contentPosition="top"
                    cachePolicy="memory-disk"
                    accessible={false}
                  />
                  {isOn ? <View style={styles.thumbBar} /> : null}
                </Pressable>
              );
            })}
          </View>
        </View>
      ) : null}
    </View>
  );
}

const styles = StyleSheet.create({
  container: {
    position: "relative",
    overflow: "hidden",
    borderRadius: radiusLg,
    borderWidth: 1,
    borderColor: colors.line,
    backgroundColor: colors.surf,
  },
  body: {
    padding: 18,
    paddingBottom: 14,
  },
  bodyCompact: {
    padding: 14,
    paddingBottom: 12,
  },
  pressed: {
    opacity: 0.92,
  },
  topRow: {
    flexDirection: "row",
    alignItems: "flex-start",
    gap: 14,
  },
  copyCol: {
    flex: 1,
    minWidth: 0,
  },
  eyebrow: {
    flexDirection: "row",
    alignItems: "center",
    flexWrap: "wrap",
    gap: 8,
    marginBottom: 12,
  },
  eyebrowText: {
    fontSize: 11,
    fontWeight: "800",
    letterSpacing: 1.8,
    color: "#e8e4e0",
  },
  eyebrowBadge: {
    paddingHorizontal: 9,
    paddingVertical: 3,
    borderRadius: radiusPill,
    backgroundColor: "rgba(255, 255, 255, 0.1)",
  },
  eyebrowBadgeText: {
    fontSize: 11,
    fontWeight: "700",
    color: colors.ink,
  },
  title: {
    fontSize: 22,
    fontWeight: "800",
    lineHeight: 26,
    letterSpacing: -0.8,
    color: colors.ink,
  },
  titleCompact: {
    fontSize: 19,
    lineHeight: 23,
  },
  metaRow: {
    flexDirection: "row",
    flexWrap: "wrap",
    alignItems: "center",
    marginTop: 10,
    rowGap: 4,
  },
  ratingWrap: {
    flexDirection: "row",
    alignItems: "center",
    gap: 4,
  },
  ratingText: {
    fontSize: 12,
    fontWeight: "700",
    color: colors.accent,
    fontVariant: ["tabular-nums"],
  },
  metaItem: {
    flexDirection: "row",
    alignItems: "center",
  },
  metaDot: {
    width: 3,
    height: 3,
    borderRadius: 1.5,
    backgroundColor: colors.quiet,
    marginHorizontal: 7,
  },
  metaText: {
    fontSize: 12,
    fontWeight: "700",
    color: colors.dim,
    fontVariant: ["tabular-nums"],
  },
  desc: {
    marginTop: 10,
    fontSize: 13,
    lineHeight: 19,
    color: "#d5d1d3",
  },
  poster: {
    width: 104,
    aspectRatio: 2 / 3,
    borderRadius: radius,
    borderWidth: 1,
    borderColor: colors.lineStrong,
    flexShrink: 0,
  },
  posterCompact: {
    width: 86,
  },
  ctaRow: {
    marginTop: 16,
    flexDirection: "row",
    alignItems: "center",
  },
  ctaBtn: {
    minHeight: 44,
    paddingHorizontal: 18,
  },
  reel: {
    flexDirection: "row",
    alignItems: "center",
    gap: 8,
    paddingHorizontal: 18,
    paddingBottom: 16,
  },
  reelCompact: {
    paddingHorizontal: 14,
    paddingBottom: 14,
  },
  pauseBtn: {
    width: 36,
    height: 36,
    borderRadius: 18,
    borderWidth: 1,
    borderColor: colors.lineStrong,
    backgroundColor: "rgba(30, 29, 33, 0.84)",
    alignItems: "center",
    justifyContent: "center",
    flexShrink: 0,
  },
  pauseBtnPressed: {
    backgroundColor: colors.raised,
  },
  thumbs: {
    flex: 1,
    flexDirection: "row",
    alignItems: "center",
    gap: 7,
  },
  thumb: {
    flex: 1,
    height: 40,
    borderRadius: 10,
    overflow: "hidden",
    backgroundColor: colors.raised,
    borderWidth: 1.5,
    borderColor: "transparent",
    opacity: 0.58,
  },
  thumbOn: {
    opacity: 1,
    borderColor: colors.accent,
  },
  thumbPressed: {
    opacity: 0.88,
  },
  thumbImg: {
    width: "100%",
    height: "100%",
  },
  thumbBar: {
    position: "absolute",
    left: 4,
    right: 4,
    bottom: 3,
    height: 2.5,
    borderRadius: 2,
    backgroundColor: colors.accent,
  },
});
