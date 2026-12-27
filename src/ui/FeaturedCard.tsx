import { Image } from "expo-image";
import { LinearGradient } from "expo-linear-gradient";
import { Play, Star } from "lucide-react-native";
import type { ReactElement } from "react";
import { Pressable, StyleSheet, useWindowDimensions, View } from "react-native";
import { resizedPosterUrl } from "@/lib/poster";
import type { CatalogCard, SeriesInfo } from "@/lib/types";
import { Poster } from "./Poster";
import { colors, mono, radius } from "./theme";
import { Txt } from "./Txt";

export function FeaturedCard({
  card,
  series,
  onPress,
}: {
  card: CatalogCard;
  series: SeriesInfo | null;
  onPress: () => void;
}): ReactElement {
  const { width } = useWindowDimensions();
  const compact = width < 360;
  const poster = series?.poster || card.poster;
  const episodes = series?.episodes.length || card.episodesCount;
  const rating = series?.rating ?? card.rating;
  const bgUri = poster.startsWith("https://") ? resizedPosterUrl(poster, 360) : null;

  return (
    <Pressable
      onPress={onPress}
      accessibilityRole="button"
      accessibilityLabel={`Featured: ${card.title}. Play Episode 1`}
      style={({ pressed }) => [styles.container, pressed && styles.pressed]}
    >
      {bgUri ? (
        <Image
          source={{ uri: bgUri }}
          recyclingKey={`featured-bg:${card.slug}`}
          style={StyleSheet.absoluteFill}
          contentFit="cover"
          blurRadius={28}
          cachePolicy="memory-disk"
          accessible={false}
        />
      ) : null}
      <LinearGradient
        colors={["rgba(10,10,10,0.62)", "rgba(10,10,10,0.88)", colors.bg]}
        locations={[0, 0.55, 1]}
        style={StyleSheet.absoluteFill}
        pointerEvents="none"
      />
      <LinearGradient
        colors={["rgba(10,10,10,0.82)", "rgba(10,10,10,0.3)"]}
        start={{ x: 0, y: 0.5 }}
        end={{ x: 1, y: 0.5 }}
        style={StyleSheet.absoluteFill}
        pointerEvents="none"
      />

      <View style={[styles.body, compact && styles.bodyCompact]}>
        <Poster
          url={poster}
          title={card.title}
          width={360}
          style={[styles.poster, compact && styles.posterCompact]}
        />
        <View style={styles.info}>
          <View style={styles.metaRow}>
            <View style={styles.pill}>
              <Txt style={styles.pillText} maxFontSizeMultiplier={1.25}>
                Series
              </Txt>
            </View>
            {episodes ? (
              <Txt style={styles.meta} maxFontSizeMultiplier={1.3}>
                {episodes} eps
              </Txt>
            ) : null}
            {rating ? (
              <View style={styles.ratingWrap}>
                <Star size={12} color={colors.accent} fill={colors.accent} />
                <Txt style={styles.meta} maxFontSizeMultiplier={1.3}>
                  {rating}
                </Txt>
              </View>
            ) : null}
            {card.language ? (
              <Txt style={styles.meta} maxFontSizeMultiplier={1.3}>
                {card.language}
              </Txt>
            ) : null}
          </View>

          <Txt
            style={[styles.title, compact && styles.titleCompact]}
            numberOfLines={2}
            maxFontSizeMultiplier={1.35}
          >
            {card.title}
          </Txt>

          {series?.description ? (
            <Txt style={styles.desc} numberOfLines={3} maxFontSizeMultiplier={1.3}>
              {series.description}
            </Txt>
          ) : null}

          <View style={styles.cta}>
            <Play size={14} color="#000000" fill="#000000" />
            <Txt style={styles.ctaText} numberOfLines={1} maxFontSizeMultiplier={1.3}>
              Play Episode 1
            </Txt>
          </View>
        </View>
      </View>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  container: {
    position: "relative",
    overflow: "hidden",
    borderRadius: radius,
    borderWidth: 1,
    borderColor: colors.border,
    backgroundColor: colors.bg2,
  },
  pressed: {
    opacity: 0.88,
  },
  body: {
    flexDirection: "row",
    alignItems: "flex-end",
    gap: 16,
    padding: 16,
  },
  bodyCompact: {
    gap: 12,
    padding: 12,
  },
  poster: {
    width: 102,
    aspectRatio: 2 / 3,
    borderRadius: radius,
    borderWidth: 1,
    borderColor: colors.borderHover,
    flexShrink: 0,
  },
  posterCompact: {
    width: 84,
  },
  info: {
    flex: 1,
    minWidth: 0,
  },
  metaRow: {
    flexDirection: "row",
    flexWrap: "wrap",
    alignItems: "center",
    gap: 8,
    marginBottom: 8,
  },
  pill: {
    paddingHorizontal: 6,
    paddingVertical: 2,
    borderRadius: radius,
    borderWidth: 1,
    borderColor: colors.borderHover,
    backgroundColor: colors.raised,
  },
  pillText: {
    fontFamily: mono,
    fontSize: 10,
    letterSpacing: 0.5,
    textTransform: "uppercase",
    color: colors.accent,
  },
  ratingWrap: {
    flexDirection: "row",
    alignItems: "center",
    gap: 3,
  },
  meta: {
    fontSize: 12,
    color: colors.text2,
    fontVariant: ["tabular-nums"],
  },
  title: {
    fontSize: 20,
    fontWeight: "600",
    lineHeight: 24,
    letterSpacing: -0.35,
    color: colors.text,
  },
  titleCompact: {
    fontSize: 17,
    lineHeight: 21,
  },
  desc: {
    marginTop: 6,
    fontSize: 12,
    lineHeight: 17,
    color: colors.text2,
  },
  cta: {
    marginTop: 12,
    alignSelf: "flex-start",
    minHeight: 40,
    paddingHorizontal: 14,
    paddingVertical: 9,
    borderRadius: radius,
    backgroundColor: "#ffffff",
    flexDirection: "row",
    alignItems: "center",
    gap: 7,
  },
  ctaText: {
    color: "#000000",
    fontSize: 13,
    fontWeight: "600",
  },
});
