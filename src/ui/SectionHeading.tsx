import type { ReactElement, ReactNode } from "react";
import { StyleSheet, View } from "react-native";
import { colors } from "./theme";
import { Txt } from "./Txt";

export function SectionHeading({
  title,
  subtitle,
  aside,
  big = false,
}: {
  title: string;
  subtitle?: ReactNode;
  aside?: ReactNode;
  big?: boolean;
}): ReactElement {
  return (
    <View style={styles.row}>
      <View style={styles.headMain}>
        <Txt
          style={[styles.title, big && styles.titleBig]}
          accessibilityRole="header"
          numberOfLines={2}
          maxFontSizeMultiplier={1.35}
        >
          {title}
          <Txt style={[styles.dot, big && styles.titleBig]}>.</Txt>
        </Txt>
        {subtitle !== undefined && subtitle !== null ? (
          typeof subtitle === "string" || typeof subtitle === "number" ? (
            <Txt style={styles.subtitle} numberOfLines={1} maxFontSizeMultiplier={1.3}>
              {subtitle}
            </Txt>
          ) : (
            subtitle
          )
        ) : null}
      </View>
      {aside !== undefined && aside !== null && (
        <View style={styles.aside}>
          {typeof aside === "string" || typeof aside === "number" ? (
            <Txt style={styles.asideText} numberOfLines={1} maxFontSizeMultiplier={1.3}>
              {aside}
            </Txt>
          ) : (
            aside
          )}
        </View>
      )}
    </View>
  );
}

const styles = StyleSheet.create({
  row: {
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "space-between",
    gap: 12,
    marginBottom: 16,
  },
  headMain: {
    flexDirection: "row",
    flexWrap: "wrap",
    alignItems: "baseline",
    gap: 10,
    flex: 1,
    minWidth: 0,
  },
  title: {
    fontSize: 23,
    fontWeight: "800",
    lineHeight: 27,
    letterSpacing: -0.7,
    color: colors.ink,
    flexShrink: 1,
  },
  titleBig: {
    fontSize: 27,
    lineHeight: 31,
    letterSpacing: -0.9,
  },
  dot: {
    fontSize: 23,
    fontWeight: "800",
    color: colors.accent,
  },
  subtitle: {
    fontSize: 13,
    fontWeight: "600",
    color: colors.dim,
    fontVariant: ["tabular-nums"],
  },
  aside: {
    marginLeft: "auto",
    flexShrink: 0,
  },
  asideText: {
    fontSize: 13,
    fontWeight: "600",
    color: colors.dim,
    fontVariant: ["tabular-nums"],
  },
});
