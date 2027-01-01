import { ChevronDown } from "lucide-react-native";
import { type ReactElement, useState } from "react";
import { Pressable, StyleSheet, useWindowDimensions, View } from "react-native";
import { SectionHeading } from "@/ui/SectionHeading";
import { Sheet } from "@/ui/Sheet";
import { colors, radiusPill } from "@/ui/theme";
import { Txt } from "@/ui/Txt";
import { EPISODE_RANGE_SIZE, episodeRangeInfo } from "./sources";

const TILE_GAP = 8;

export function EpisodeGrid({
  slug,
  totalEpisodes,
  activeEpisodeNumber,
  watchedEpisodes,
  onSelectEpisode,
}: {
  slug: string;
  totalEpisodes: number;
  activeEpisodeNumber: number;
  watchedEpisodes: readonly number[];
  onSelectEpisode: (episodeNumber: number) => void;
}): ReactElement {
  const { width } = useWindowDimensions();
  // Reset picked range automatically whenever the series or playing episode changes.
  const [picked, setPicked] = useState<{ key: string; range: number } | null>(null);
  const [sheetOpen, setSheetOpen] = useState(false);

  const selectionKey = `${slug}:${activeEpisodeNumber}`;
  const pickedRange = picked?.key === selectionKey ? picked.range : null;
  const { rangeCount, rangeIdx, rangeStart, rangeEnd } = episodeRangeInfo(
    totalEpisodes,
    activeEpisodeNumber,
    pickedRange,
  );
  const activeRangeIdx = Math.floor(Math.max(0, activeEpisodeNumber - 1) / EPISODE_RANGE_SIZE);

  const watchedSet = new Set(watchedEpisodes);
  const columns = width >= 640 ? 8 : 6;
  const countInRange = Math.max(0, rangeEnd - rangeStart);
  const rowCount = Math.ceil(countInRange / columns);

  return (
    <View style={styles.section}>
      <SectionHeading
        title="Episodes"
        aside={
          rangeCount > 1 ? (
            <Pressable
              onPress={() => setSheetOpen(true)}
              accessibilityRole="button"
              accessibilityLabel={`Episode range ${rangeStart + 1} to ${rangeEnd}. Change range`}
              style={({ pressed }) => [styles.rangeTrigger, pressed && styles.rangeTriggerPressed]}
            >
              <Txt style={styles.rangeTriggerText} maxFontSizeMultiplier={1.3}>
                {rangeStart + 1}–{rangeEnd}
              </Txt>
              <ChevronDown size={15} color={colors.dim} />
            </Pressable>
          ) : undefined
        }
      />

      <View style={styles.grid}>
        {Array.from({ length: rowCount }, (_, rowIdx) => {
          const firstEp = rangeStart + rowIdx * columns + 1;
          return (
            <View key={firstEp} style={styles.row}>
              {Array.from({ length: columns }, (_, colIdx) => {
                const epNum = firstEp + colIdx;
                if (epNum > rangeEnd) {
                  return <View key={colIdx} style={styles.spacer} />;
                }
                const isActive = epNum === activeEpisodeNumber;
                const isSeen = !isActive && watchedSet.has(epNum);
                const statusLabel = isActive ? ", playing" : isSeen ? ", watched" : "";
                return (
                  <Pressable
                    key={epNum}
                    onPress={() => onSelectEpisode(epNum)}
                    accessibilityRole="button"
                    accessibilityLabel={`Episode ${epNum}${statusLabel}`}
                    accessibilityState={{ selected: isActive }}
                    style={({ pressed }) => [
                      styles.tile,
                      isActive && styles.tileOn,
                      pressed && !isActive && styles.tilePressed,
                    ]}
                  >
                    <Txt
                      maxFontSizeMultiplier={1.25}
                      style={[
                        styles.tileText,
                        isActive && styles.tileTextOn,
                        isSeen && styles.tileTextSeen,
                      ]}
                    >
                      {epNum}
                    </Txt>
                    {isActive && <View style={styles.barOn} />}
                    {isSeen && <View style={styles.dotSeen} />}
                  </Pressable>
                );
              })}
            </View>
          );
        })}
      </View>

      <View style={styles.legend}>
        <View style={styles.legendItem}>
          <View style={styles.legendDot} />
          <Txt style={styles.legendText}>Watched</Txt>
        </View>
        <View style={styles.legendItem}>
          <View style={styles.legendBar} />
          <Txt style={styles.legendText}>Playing</Txt>
        </View>
      </View>

      {rangeCount > 1 && (
        <Sheet open={sheetOpen} onClose={() => setSheetOpen(false)} title="Episode range">
          <View style={styles.rangeGrid}>
            {Array.from({ length: rangeCount }, (_, i) => {
              const from = i * EPISODE_RANGE_SIZE + 1;
              const to = Math.min((i + 1) * EPISODE_RANGE_SIZE, totalEpisodes);
              const selected = i === rangeIdx;
              const hasActive = i === activeRangeIdx;
              return (
                <Pressable
                  key={i}
                  onPress={() => {
                    setPicked({ key: selectionKey, range: i });
                    setSheetOpen(false);
                  }}
                  accessibilityRole="button"
                  accessibilityLabel={
                    hasActive
                      ? `Episodes ${from} to ${to}, currently playing Episode ${activeEpisodeNumber}`
                      : `Episodes ${from} to ${to}`
                  }
                  accessibilityState={{ selected }}
                  style={({ pressed }) => [
                    styles.rangeOption,
                    selected && styles.rangeOptionSelected,
                    pressed && !selected && styles.rangeOptionPressed,
                  ]}
                >
                  <Txt
                    style={[styles.rangeOptionText, selected && styles.rangeOptionTextSelected]}
                    maxFontSizeMultiplier={1.25}
                  >
                    {from}–{to}
                  </Txt>
                  {hasActive && <View style={styles.rangeActiveDot} />}
                </Pressable>
              );
            })}
          </View>
        </Sheet>
      )}
    </View>
  );
}

const styles = StyleSheet.create({
  section: {
    marginTop: 32,
  },
  rangeTrigger: {
    flexDirection: "row",
    alignItems: "center",
    gap: 6,
    minHeight: 38,
    paddingHorizontal: 14,
    borderRadius: radiusPill,
    borderWidth: 1,
    borderColor: colors.line,
    backgroundColor: colors.surf,
  },
  rangeTriggerPressed: {
    backgroundColor: colors.raised,
  },
  rangeTriggerText: {
    fontSize: 13,
    fontWeight: "700",
    color: colors.ink,
    fontVariant: ["tabular-nums"],
  },
  grid: {
    gap: TILE_GAP,
  },
  row: {
    flexDirection: "row",
    gap: TILE_GAP,
  },
  spacer: {
    flex: 1,
  },
  tile: {
    flex: 1,
    minHeight: 44,
    aspectRatio: 1,
    borderRadius: 12,
    borderWidth: 1,
    borderColor: colors.line,
    backgroundColor: colors.surf,
    alignItems: "center",
    justifyContent: "center",
  },
  tilePressed: {
    borderColor: colors.lineStrong,
    backgroundColor: colors.raised,
  },
  tileOn: {
    borderColor: colors.accent,
    backgroundColor: colors.accentSoft,
  },
  tileText: {
    fontSize: 14,
    fontWeight: "700",
    color: colors.ink,
    fontVariant: ["tabular-nums"],
  },
  tileTextOn: {
    color: colors.accent,
    fontWeight: "800",
  },
  tileTextSeen: {
    color: colors.dim,
  },
  dotSeen: {
    position: "absolute",
    bottom: 6,
    width: 5,
    height: 5,
    borderRadius: 2.5,
    backgroundColor: colors.done,
  },
  barOn: {
    position: "absolute",
    bottom: 6,
    width: 14,
    height: 3,
    borderRadius: 2,
    backgroundColor: colors.accent,
  },
  legend: {
    flexDirection: "row",
    alignItems: "center",
    gap: 18,
    marginTop: 14,
  },
  legendItem: {
    flexDirection: "row",
    alignItems: "center",
    gap: 6,
  },
  legendDot: {
    width: 6,
    height: 6,
    borderRadius: 3,
    backgroundColor: colors.done,
  },
  legendBar: {
    width: 14,
    height: 3,
    borderRadius: 2,
    backgroundColor: colors.accent,
  },
  legendText: {
    fontSize: 12,
    fontWeight: "600",
    color: colors.quiet,
  },
  rangeGrid: {
    flexDirection: "row",
    flexWrap: "wrap",
    gap: 8,
  },
  rangeOption: {
    width: "31%",
    minHeight: 48,
    borderRadius: 12,
    borderWidth: 1,
    borderColor: colors.line,
    backgroundColor: colors.raised,
    alignItems: "center",
    justifyContent: "center",
    paddingHorizontal: 6,
  },
  rangeOptionSelected: {
    borderColor: colors.accent,
    backgroundColor: colors.accentSoft,
  },
  rangeOptionPressed: {
    borderColor: colors.lineStrong,
  },
  rangeOptionText: {
    fontSize: 13,
    fontWeight: "700",
    color: colors.dim,
    fontVariant: ["tabular-nums"],
  },
  rangeOptionTextSelected: {
    color: colors.accent,
    fontWeight: "800",
  },
  rangeActiveDot: {
    position: "absolute",
    bottom: 6,
    width: 5,
    height: 5,
    borderRadius: 3,
    backgroundColor: colors.accent,
  },
});
