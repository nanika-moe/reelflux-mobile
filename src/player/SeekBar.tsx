import { type ReactElement, useState } from "react";
import { StyleSheet, View } from "react-native";
import { GestureDetector, usePanGesture } from "react-native-gesture-handler";
import { formatTime } from "@/lib/format";
import { colors, mono, radius } from "@/ui/theme";
import { Txt } from "@/ui/Txt";

export function SeekBar({
  time,
  duration,
  buffered,
  onScrub,
  onSeek,
}: {
  time: number;
  duration: number;
  buffered: number;
  onScrub: (active: boolean) => void;
  onSeek: (seconds: number) => void;
}): ReactElement {
  const [width, setWidth] = useState(0);
  const [scrub, setScrub] = useState<number | null>(null);

  const toSeconds = (x: number): number => {
    if (width <= 0 || duration <= 0) return 0;
    const ratio = Math.min(1, Math.max(0, x / width));
    return ratio * duration;
  };

  const pan = usePanGesture({
    runOnJS: true,
    minDistance: 0,
    onActivate: (e) => {
      setScrub(toSeconds(e.x));
      onScrub(true);
    },
    onUpdate: (e) => {
      setScrub(toSeconds(e.x));
    },
    onDeactivate: (e) => {
      onSeek(toSeconds(e.x));
    },
    onFinalize: () => {
      setScrub(null);
      onScrub(false);
    },
  });

  const shown = scrub ?? time;
  const progressPct = duration > 0 ? Math.min(100, Math.max(0, (shown / duration) * 100)) : 0;
  const bufferedPct =
    duration > 0 ? Math.min(100, Math.max(progressPct, (buffered / duration) * 100)) : 0;

  const tipWidth = 54;
  const tipLeft =
    width > 0
      ? Math.min(Math.max(0, width - tipWidth), Math.max(0, (progressPct / 100) * width - tipWidth / 2))
      : 0;

  return (
    <GestureDetector gesture={pan}>
      <View
        style={styles.touch}
        onLayout={(e) => setWidth(e.nativeEvent.layout.width)}
        accessible
        accessibilityRole="adjustable"
        accessibilityLabel="Seek timeline"
        accessibilityValue={{ text: `${formatTime(shown)} of ${formatTime(duration)}` }}
        accessibilityActions={[{ name: "increment" }, { name: "decrement" }]}
        onAccessibilityAction={(e) => {
          const delta = e.nativeEvent.actionName === "increment" ? 10 : -10;
          onSeek(Math.min(duration, Math.max(0, time + delta)));
        }}
      >
        {scrub !== null && duration > 0 && (
          <View style={[styles.tip, { left: tipLeft, width: tipWidth }]} pointerEvents="none">
            <Txt style={styles.tipText} maxFontSizeMultiplier={1.2}>
              {formatTime(scrub)}
            </Txt>
          </View>
        )}

        <View style={styles.track}>
          <View style={[styles.buffered, { width: `${bufferedPct}%` }]} />
          <View style={[styles.fill, { width: `${progressPct}%` }]} />
        </View>

        <View
          style={[
            styles.thumb,
            {
              left: `${progressPct}%`,
              transform: [{ scale: scrub !== null ? 1.35 : 1 }],
            },
          ]}
          pointerEvents="none"
        />
      </View>
    </GestureDetector>
  );
}

const styles = StyleSheet.create({
  touch: {
    height: 44,
    justifyContent: "center",
  },
  track: {
    height: 4,
    borderRadius: 2,
    backgroundColor: "rgba(255, 255, 255, 0.2)",
    overflow: "hidden",
  },
  buffered: {
    position: "absolute",
    left: 0,
    top: 0,
    bottom: 0,
    backgroundColor: "rgba(255, 255, 255, 0.45)",
  },
  fill: {
    position: "absolute",
    left: 0,
    top: 0,
    bottom: 0,
    backgroundColor: colors.accent,
  },
  thumb: {
    position: "absolute",
    width: 12,
    height: 12,
    marginLeft: -6,
    borderRadius: 6,
    backgroundColor: "#ffffff",
  },
  tip: {
    position: "absolute",
    bottom: 34,
    paddingHorizontal: 6,
    paddingVertical: 3,
    borderRadius: radius,
    backgroundColor: "rgba(0, 0, 0, 0.85)",
    alignItems: "center",
  },
  tipText: {
    fontFamily: mono,
    fontSize: 11,
    color: "#ffffff",
    fontVariant: ["tabular-nums"],
  },
});
