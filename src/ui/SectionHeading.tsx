import type { ReactElement, ReactNode } from "react";
import { StyleSheet, View } from "react-native";
import { colors, mono } from "./theme";
import { Txt } from "./Txt";

export function SectionHeading({
  title,
  aside,
}: {
  title: string;
  aside?: ReactNode;
}): ReactElement {
  return (
    <View style={styles.row}>
      <View style={styles.line} />
      <Txt
        style={styles.title}
        accessibilityRole="header"
        numberOfLines={2}
        maxFontSizeMultiplier={1.4}
      >
        {title}
      </Txt>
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
    gap: 10,
    marginBottom: 14,
    minHeight: 24,
  },
  line: {
    width: 24,
    height: 1,
    backgroundColor: colors.accent,
    flexShrink: 0,
  },
  title: {
    fontFamily: mono,
    fontSize: 12,
    fontWeight: "400",
    letterSpacing: 1.2,
    textTransform: "uppercase",
    color: colors.accent,
    flexShrink: 1,
  },
  aside: {
    marginLeft: "auto",
    flexShrink: 0,
    paddingLeft: 8,
  },
  asideText: {
    fontSize: 12,
    color: colors.text3,
    fontVariant: ["tabular-nums"],
  },
});
