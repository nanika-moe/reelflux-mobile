import { ChevronDown } from "lucide-react-native";
import { type ReactElement, useState } from "react";
import { Pressable, StyleSheet, View } from "react-native";
import { colors } from "@/ui/theme";
import { Txt } from "@/ui/Txt";

const CLAMP_LINES = 3;

export function Synopsis({ text }: { text: string }): ReactElement {
  const [expanded, setExpanded] = useState(false);
  const [overflows, setOverflows] = useState(false);

  return (
    <View style={styles.wrap}>
      {/* Hidden unclamped measurement copy detects >3 lines reliably on both iOS and Android. */}
      {!overflows && (
        <Txt
          style={[styles.text, styles.measure]}
          accessible={false}
          pointerEvents="none"
          onTextLayout={(e) => {
            if (e.nativeEvent.lines.length > CLAMP_LINES) {
              setOverflows(true);
            }
          }}
        >
          {text}
        </Txt>
      )}
      <Txt style={styles.text} numberOfLines={expanded ? undefined : CLAMP_LINES}>
        {text}
      </Txt>
      {overflows && (
        <Pressable
          onPress={() => setExpanded((v) => !v)}
          accessibilityRole="button"
          accessibilityLabel={expanded ? "Show less" : "Show more"}
          accessibilityState={{ expanded }}
          style={({ pressed }) => [styles.toggle, pressed && styles.togglePressed]}
        >
          <Txt style={styles.toggleText} maxFontSizeMultiplier={1.4}>
            {expanded ? "Show less" : "Show more"}
          </Txt>
          <View style={expanded ? styles.chevronUp : undefined}>
            <ChevronDown size={15} color={colors.accent} />
          </View>
        </Pressable>
      )}
    </View>
  );
}

const styles = StyleSheet.create({
  wrap: {
    marginTop: 16,
    marginBottom: 18,
  },
  text: {
    fontSize: 14,
    fontWeight: "500",
    lineHeight: 23,
    color: "#d0ccd0",
  },
  measure: {
    position: "absolute",
    left: 0,
    right: 0,
    opacity: 0,
  },
  toggle: {
    alignSelf: "flex-start",
    flexDirection: "row",
    alignItems: "center",
    gap: 5,
    minHeight: 40,
    marginTop: 0,
    paddingVertical: 6,
    paddingRight: 8,
  },
  togglePressed: {
    opacity: 0.72,
  },
  toggleText: {
    fontSize: 13,
    fontWeight: "700",
    color: colors.accent,
  },
  chevronUp: {
    transform: [{ rotate: "180deg" }],
  },
});
