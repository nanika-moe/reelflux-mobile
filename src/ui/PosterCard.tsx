import { Archive, Star } from "lucide-react-native";
import type { ReactElement, ReactNode } from "react";
import { Pressable, type StyleProp, StyleSheet, View, type ViewStyle } from "react-native";
import { Poster } from "./Poster";
import { colors, radius } from "./theme";
import { Txt } from "./Txt";

export function PosterCard({
  title,
  poster,
  posterWidth,
  rating,
  badge,
  subtitle,
  progress,
  completed = false,
  onPress,
  onRemove,
  removeLabel = "Remove from history",
  footer,
  style,
}: {
  title: string;
  poster: string;
  posterWidth?: number;
  rating?: string | null;
  badge?: string | null;
  subtitle?: ReactNode;
  progress?: number;
  completed?: boolean;
  onPress: () => void;
  onRemove?: () => void;
  removeLabel?: string;
  footer?: ReactNode;
  style?: StyleProp<ViewStyle>;
}): ReactElement {
  const pct =
    progress === undefined ? undefined : Math.max(0, Math.min(100, progress));
  const isDone = completed || (pct !== undefined && pct >= 100);

  return (
    <View style={[styles.card, style]}>
      <Pressable
        onPress={onPress}
        accessibilityRole="button"
        accessibilityLabel={title}
        style={({ pressed }) => [styles.mainPress, pressed && styles.pressed]}
      >
        <View style={styles.posterWrap}>
          <Poster
            url={poster}
            title={title}
            width={posterWidth}
            style={styles.poster}
          />
          {badge ? (
            <View style={styles.tag} pointerEvents="none">
              <Txt style={styles.tagText} numberOfLines={1} maxFontSizeMultiplier={1.2}>
                {badge}
              </Txt>
            </View>
          ) : rating ? (
            <View
              style={styles.tag}
              pointerEvents="none"
              accessibilityLabel={`Rating ${rating}`}
            >
              <Star size={11} color={colors.star} fill={colors.star} />
              <Txt style={styles.tagText} numberOfLines={1} maxFontSizeMultiplier={1.2}>
                {rating}
              </Txt>
            </View>
          ) : null}
          {pct !== undefined ? (
            <View style={styles.progressTrack} accessible={false}>
              <View
                style={[
                  styles.progressFill,
                  isDone && styles.progressFillDone,
                  { width: `${pct}%` },
                ]}
              />
            </View>
          ) : null}
        </View>
        <Txt style={styles.title} numberOfLines={2} maxFontSizeMultiplier={1.35}>
          {title}
        </Txt>
        {subtitle !== undefined && subtitle !== null ? (
          typeof subtitle === "string" || typeof subtitle === "number" ? (
            <Txt style={styles.sub} numberOfLines={1} maxFontSizeMultiplier={1.3}>
              {subtitle}
            </Txt>
          ) : (
            <View style={styles.subRow}>{subtitle}</View>
          )
        ) : null}
      </Pressable>

      {onRemove ? (
        <Pressable
          onPress={onRemove}
          accessibilityRole="button"
          accessibilityLabel={`${removeLabel}: ${title}`}
          hitSlop={8}
          style={({ pressed }) => [styles.removeBtn, pressed && styles.removeBtnPressed]}
        >
          <Archive size={14} color={colors.ink} />
        </Pressable>
      ) : null}

      {footer ? <View style={styles.footer}>{footer}</View> : null}
    </View>
  );
}

const styles = StyleSheet.create({
  card: {
    position: "relative",
    minWidth: 0,
  },
  mainPress: {
    minWidth: 0,
  },
  pressed: {
    opacity: 0.8,
  },
  posterWrap: {
    position: "relative",
    width: "100%",
    aspectRatio: 2 / 3,
    borderRadius: radius,
    overflow: "hidden",
    backgroundColor: colors.raised,
    borderWidth: 1,
    borderColor: colors.line,
  },
  poster: {
    width: "100%",
    height: "100%",
    borderRadius: 0,
  },
  tag: {
    position: "absolute",
    top: 8,
    left: 8,
    maxWidth: "82%",
    flexDirection: "row",
    alignItems: "center",
    gap: 4,
    paddingHorizontal: 7,
    height: 24,
    borderRadius: 8,
    backgroundColor: colors.scrim,
  },
  tagText: {
    fontSize: 11,
    fontWeight: "700",
    color: colors.ink,
    fontVariant: ["tabular-nums"],
  },
  progressTrack: {
    position: "absolute",
    left: 0,
    right: 0,
    bottom: 0,
    height: 4,
    backgroundColor: "rgba(255, 255, 255, 0.22)",
  },
  progressFill: {
    height: "100%",
    backgroundColor: colors.accent,
  },
  progressFillDone: {
    backgroundColor: colors.done,
  },
  removeBtn: {
    position: "absolute",
    top: 8,
    right: 8,
    width: 32,
    height: 32,
    borderRadius: 16,
    backgroundColor: colors.scrim,
    borderWidth: 1,
    borderColor: colors.line,
    alignItems: "center",
    justifyContent: "center",
  },
  removeBtnPressed: {
    backgroundColor: "#3a393f",
  },
  title: {
    marginTop: 9,
    fontSize: 14,
    fontWeight: "800",
    lineHeight: 18,
    letterSpacing: -0.35,
    color: colors.ink,
  },
  sub: {
    marginTop: 3,
    fontSize: 12,
    fontWeight: "600",
    lineHeight: 16,
    color: colors.dim,
    fontVariant: ["tabular-nums"],
  },
  subRow: {
    marginTop: 3,
    flexDirection: "row",
    flexWrap: "wrap",
    alignItems: "center",
    gap: 5,
  },
  footer: {
    marginTop: 8,
  },
});
