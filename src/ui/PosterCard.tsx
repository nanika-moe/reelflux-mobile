import { X } from "lucide-react-native";
import type { ReactElement, ReactNode } from "react";
import { Pressable, type StyleProp, StyleSheet, View, type ViewStyle } from "react-native";
import { Poster } from "./Poster";
import { colors, radius } from "./theme";
import { Txt } from "./Txt";

export function PosterCard({
  title,
  poster,
  posterWidth,
  subtitle,
  progress,
  onPress,
  onRemove,
  removeLabel = "Remove from history",
  footer,
  style,
}: {
  title: string;
  poster: string;
  posterWidth?: number;
  subtitle?: ReactNode;
  progress?: number;
  onPress: () => void;
  onRemove?: () => void;
  removeLabel?: string;
  footer?: ReactNode;
  style?: StyleProp<ViewStyle>;
}): ReactElement {
  const pct =
    progress === undefined ? undefined : Math.max(0, Math.min(100, progress));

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
          {pct !== undefined ? (
            <View style={styles.progressTrack} accessible={false}>
              <View style={[styles.progressFill, { width: `${pct}%` }]} />
            </View>
          ) : null}
        </View>
        <Txt style={styles.title} numberOfLines={2} maxFontSizeMultiplier={1.35}>
          {title}
        </Txt>
        {subtitle !== undefined && subtitle !== null ? (
          typeof subtitle === "string" || typeof subtitle === "number" ? (
            <Txt style={styles.sub} numberOfLines={2} maxFontSizeMultiplier={1.3}>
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
          hitSlop={10}
          style={({ pressed }) => [styles.removeBtn, pressed && styles.removeBtnPressed]}
        >
          <X size={13} color="#ffffff" />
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
    opacity: 0.78,
  },
  posterWrap: {
    position: "relative",
    width: "100%",
    aspectRatio: 2 / 3,
    borderRadius: radius,
    overflow: "hidden",
    backgroundColor: colors.bg3,
    borderWidth: 1,
    borderColor: colors.border,
  },
  poster: {
    width: "100%",
    height: "100%",
    borderRadius: 0,
  },
  progressTrack: {
    position: "absolute",
    left: 0,
    right: 0,
    bottom: 0,
    height: 4,
    backgroundColor: colors.border,
  },
  progressFill: {
    height: "100%",
    backgroundColor: colors.accent,
  },
  removeBtn: {
    position: "absolute",
    top: 6,
    right: 6,
    width: 26,
    height: 26,
    borderRadius: 13,
    backgroundColor: "rgba(0, 0, 0, 0.74)",
    borderWidth: 1,
    borderColor: "rgba(255, 255, 255, 0.16)",
    alignItems: "center",
    justifyContent: "center",
  },
  removeBtnPressed: {
    backgroundColor: "rgba(246, 130, 31, 0.85)",
  },
  title: {
    marginTop: 7,
    fontSize: 13,
    fontWeight: "500",
    lineHeight: 17,
    color: colors.text,
  },
  sub: {
    marginTop: 2,
    fontSize: 11,
    lineHeight: 15,
    color: colors.text3,
    fontVariant: ["tabular-nums"],
  },
  subRow: {
    marginTop: 2,
    flexDirection: "row",
    flexWrap: "wrap",
    alignItems: "center",
    gap: 4,
  },
  footer: {
    marginTop: 6,
  },
});
