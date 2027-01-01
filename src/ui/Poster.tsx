import { Image } from "expo-image";
import { Play } from "lucide-react-native";
import { type ReactElement, useState } from "react";
import { type ImageStyle, type StyleProp, StyleSheet, View, type ViewStyle } from "react-native";
import { posterSources } from "@/lib/poster";
import { colors, radius } from "./theme";
import { Txt } from "./Txt";

const DEFAULT_WIDTH = 360;

function fallbackBoxStyle(style: StyleProp<ImageStyle>): ViewStyle {
  const flat = StyleSheet.flatten(style);
  if (!flat) return {};
  return {
    width: flat.width,
    height: flat.height,
    minWidth: flat.minWidth,
    minHeight: flat.minHeight,
    maxWidth: flat.maxWidth,
    maxHeight: flat.maxHeight,
    aspectRatio: flat.aspectRatio,
    flex: flat.flex,
    flexGrow: flat.flexGrow,
    flexShrink: flat.flexShrink,
    flexBasis: flat.flexBasis,
    alignSelf: flat.alignSelf,
    borderRadius: flat.borderRadius ?? radius,
    margin: flat.margin,
    marginTop: flat.marginTop,
    marginBottom: flat.marginBottom,
    marginLeft: flat.marginLeft,
    marginRight: flat.marginRight,
    marginHorizontal: flat.marginHorizontal,
    marginVertical: flat.marginVertical,
    position: flat.position,
    top: flat.top,
    bottom: flat.bottom,
    left: flat.left,
    right: flat.right,
  };
}

export function Poster({
  url,
  title,
  width = DEFAULT_WIDTH,
  style,
}: {
  url: string;
  title: string;
  width?: number;
  style?: StyleProp<ImageStyle>;
}): ReactElement {
  const sources = posterSources(url, width);
  const key = `${url}|${width}`;
  const [attempt, setAttempt] = useState<{ key: string; idx: number }>({ key, idx: 0 });
  const idx = attempt.key === key ? attempt.idx : 0;
  const src = sources[idx];

  if (!src) {
    return (
      <View style={[styles.fallback, fallbackBoxStyle(style)]} accessible={false}>
        <View style={styles.fallbackMarkWrap}>
          <Play size={28} color={colors.accent} fill={colors.accent} />
        </View>
        <Txt style={styles.fallbackTitle} numberOfLines={4} maxFontSizeMultiplier={1.3}>
          {title}
        </Txt>
      </View>
    );
  }

  return (
    <Image
      source={{ uri: src }}
      recyclingKey={`${key}:${idx}`}
      cachePolicy="memory-disk"
      contentFit="cover"
      transition={{ duration: 180, skipOnCacheHit: "all" }}
      accessible={false}
      style={[styles.image, style]}
      onError={() => {
        setAttempt({ key, idx: idx + 1 });
      }}
    />
  );
}

const styles = StyleSheet.create({
  image: {
    backgroundColor: colors.raised,
    borderRadius: radius,
  },
  fallback: {
    backgroundColor: colors.raised,
    borderWidth: 1,
    borderColor: colors.line,
    borderRadius: radius,
    overflow: "hidden",
    justifyContent: "flex-end",
    padding: 12,
  },
  fallbackMarkWrap: {
    position: "absolute",
    top: "32%",
    left: 0,
    right: 0,
    alignItems: "center",
    opacity: 0.75,
  },
  fallbackTitle: {
    fontSize: 13,
    fontWeight: "700",
    lineHeight: 17,
    color: colors.dim,
  },
});
