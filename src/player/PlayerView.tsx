import * as Haptics from "expo-haptics";
import { LinearGradient } from "expo-linear-gradient";
import { isPictureInPictureSupported, VideoView } from "expo-video";
import {
  Check,
  ChevronDown,
  Maximize2,
  Minimize2,
  Pause,
  PictureInPicture2,
  Play,
  RefreshCw,
  SkipBack,
  SkipForward,
  Volume2,
  VolumeX,
} from "lucide-react-native";
import { type ReactElement, useEffect, useRef, useState } from "react";
import {
  AccessibilityInfo,
  ActivityIndicator,
  Pressable,
  StyleSheet,
  View,
} from "react-native";
import {
  GestureDetector,
  useExclusiveGestures,
  usePanGesture,
  useTapGesture,
} from "react-native-gesture-handler";
import Animated, {
  FadeIn,
  FadeOut,
  useAnimatedStyle,
  useReducedMotion,
  useSharedValue,
  withTiming,
} from "react-native-reanimated";
import { useSafeAreaInsets } from "react-native-safe-area-context";
import { formatTime } from "@/lib/format";
import { Button } from "@/ui/Button";
import { Poster } from "@/ui/Poster";
import { Sheet } from "@/ui/Sheet";
import { colors, radiusLg, radiusPill } from "@/ui/theme";
import { Txt } from "@/ui/Txt";
import { SeekBar } from "./SeekBar";
import {
  DOUBLE_TAP_WINDOW_MS,
  HUD_HIDE_MS,
  PLAYBACK_RATES,
  SEEK_BURST_MS,
  SEEK_STEP_SECONDS,
} from "./sources";
import type { PlaybackController } from "./use-playback";
import { usePlayerTime } from "./use-player-time";

type SeekSide = "left" | "right";

type SeekFeedback = {
  episodeKey: string;
  side: SeekSide;
  seconds: number;
  pulse: number;
};

const SWIPE_THRESHOLD_PX = 70;
const SWIPE_VELOCITY = 650;

export function PlayerView({
  playback,
  title,
  poster,
  totalEpisodes,
  fullscreen,
  width,
  height,
  onToggleFullscreen,
  onSelectEpisode,
}: {
  playback: PlaybackController;
  title: string;
  poster?: string | null;
  totalEpisodes: number;
  fullscreen: boolean;
  width: number;
  height: number;
  onToggleFullscreen: () => void;
  onSelectEpisode: (episodeNumber: number) => void;
}): ReactElement {
  const insets = useSafeAreaInsets();
  const reducedMotion = useReducedMotion();
  const videoViewRef = useRef<VideoView>(null);
  const { time, duration, buffered, playing } = usePlayerTime(playback.player);

  const [hudVisible, setHudVisible] = useState(true);
  const [hudTouch, setHudTouch] = useState(0);
  const [scrubbing, setScrubbing] = useState(false);
  const [speedSheetKey, setSpeedSheetKey] = useState<string | null>(null);
  const [screenReader, setScreenReader] = useState(false);
  const [seekFeedbackState, setSeekFeedbackState] = useState<SeekFeedback | null>(null);
  const [swipeHint, setSwipeHint] = useState<string | null>(null);

  const pipSupported = isPictureInPictureSupported();
  const { activeEpisodeNumber, episodeKey, status } = playback;
  const speedSheetOpen = speedSheetKey === episodeKey;
  const seekFeedback =
    seekFeedbackState?.episodeKey === episodeKey ? seekFeedbackState : null;
  const prevEpNum = activeEpisodeNumber > 1 ? activeEpisodeNumber - 1 : null;
  const nextEpNum = activeEpisodeNumber < totalEpisodes ? activeEpisodeNumber + 1 : null;

  const dragY = useSharedValue(0);

  const pendingTapRef = useRef<{
    side: SeekSide;
    timer: ReturnType<typeof setTimeout>;
  } | null>(null);
  const seekBurstRef = useRef<{
    side: SeekSide;
    seconds: number;
    target: number;
    timer: ReturnType<typeof setTimeout>;
  } | null>(null);
  const transitionTimerRef = useRef<ReturnType<typeof setTimeout> | null>(null);

  useEffect(() => {
    let alive = true;
    void AccessibilityInfo.isScreenReaderEnabled().then((on) => {
      if (alive) setScreenReader(on);
    });
    const sub = AccessibilityInfo.addEventListener("screenReaderChanged", setScreenReader);
    return () => {
      alive = false;
      sub.remove();
    };
  }, []);

  // Clear seek gesture timers when switching episodes or unmounting.
  useEffect(() => {
    if (pendingTapRef.current) {
      clearTimeout(pendingTapRef.current.timer);
      pendingTapRef.current = null;
    }
    if (seekBurstRef.current) {
      clearTimeout(seekBurstRef.current.timer);
      seekBurstRef.current = null;
    }
  }, [episodeKey]);

  useEffect(() => {
    return () => {
      if (pendingTapRef.current) clearTimeout(pendingTapRef.current.timer);
      if (seekBurstRef.current) clearTimeout(seekBurstRef.current.timer);
      if (transitionTimerRef.current) clearTimeout(transitionTimerRef.current);
    };
  }, []);

  // Show HUD when playback stops.
  useEffect(() => {
    const sub = playback.player.addListener("playingChange", ({ isPlaying }) => {
      if (!isPlaying) setHudVisible(true);
    });
    return () => sub.remove();
  }, [playback.player]);

  // Auto-hide controls after 3 s of uninterrupted playback.
  useEffect(() => {
    if (!hudVisible || status !== "playing" || scrubbing || speedSheetOpen || screenReader) {
      return;
    }
    const timer = setTimeout(() => setHudVisible(false), HUD_HIDE_MS);
    return () => clearTimeout(timer);
  }, [hudVisible, hudTouch, status, scrubbing, speedSheetOpen, screenReader]);

  const bumpHud = () => {
    setHudVisible(true);
    setHudTouch((n) => n + 1);
  };

  const stepSeekBurst = (side: SeekSide) => {
    if (duration <= 0) return;
    const delta = side === "right" ? SEEK_STEP_SECONDS : -SEEK_STEP_SECONDS;
    const prev = seekBurstRef.current;
    if (prev) clearTimeout(prev.timer);

    const base = prev ? prev.target : playback.player.currentTime;
    const target = Math.min(Math.max(0, base + delta), Math.max(0, duration - 0.25));
    const seconds = prev && prev.side === side ? prev.seconds + SEEK_STEP_SECONDS : SEEK_STEP_SECONDS;

    playback.seekTo(target);
    void Haptics.selectionAsync().catch(() => {});

    const timer = setTimeout(() => {
      seekBurstRef.current = null;
      setSeekFeedbackState(null);
    }, SEEK_BURST_MS);

    seekBurstRef.current = { side, seconds, target, timer };
    setSeekFeedbackState((cur) => ({
      episodeKey,
      side,
      seconds,
      pulse: (cur?.pulse ?? 0) + 1,
    }));
  };

  const handleVideoTap = (x: number) => {
    if (status === "error") return;
    const zone: SeekSide | "center" =
      x < width * 0.35 ? "left" : x > width * 0.65 ? "right" : "center";

    // Active seek burst: additional taps on the same side keep stepping 10s.
    if (seekBurstRef.current) {
      if (zone === seekBurstRef.current.side) {
        stepSeekBurst(zone);
        return;
      }
      clearTimeout(seekBurstRef.current.timer);
      seekBurstRef.current = null;
      setSeekFeedbackState(null);
    }

    if (zone === "center" || status === "loading") {
      if (pendingTapRef.current) {
        clearTimeout(pendingTapRef.current.timer);
        pendingTapRef.current = null;
      }
      setHudVisible((on) => (screenReader ? true : !on));
      setHudTouch((n) => n + 1);
      return;
    }

    if (pendingTapRef.current && pendingTapRef.current.side === zone) {
      clearTimeout(pendingTapRef.current.timer);
      pendingTapRef.current = null;
      stepSeekBurst(zone);
      return;
    }

    if (pendingTapRef.current) {
      clearTimeout(pendingTapRef.current.timer);
      pendingTapRef.current = null;
    }

    const timer = setTimeout(() => {
      pendingTapRef.current = null;
      setHudVisible((on) => (screenReader ? true : !on));
      setHudTouch((n) => n + 1);
    }, DOUBLE_TAP_WINDOW_MS);
    pendingTapRef.current = { side: zone, timer };
  };

  const triggerSwipeEpisode = (direction: "next" | "prev", targetEp: number) => {
    void Haptics.impactAsync(Haptics.ImpactFeedbackStyle.Light).catch(() => {});
    setSwipeHint(null);
    if (reducedMotion) {
      dragY.set(0);
      onSelectEpisode(targetEp);
      return;
    }
    const exitY = direction === "next" ? -48 : 48;
    const enterY = direction === "next" ? 36 : -36;
    dragY.set(withTiming(exitY, { duration: 110 }));
    if (transitionTimerRef.current) clearTimeout(transitionTimerRef.current);
    transitionTimerRef.current = setTimeout(() => {
      onSelectEpisode(targetEp);
      dragY.set(enterY);
      dragY.set(withTiming(0, { duration: 180 }));
    }, 110);
  };

  const panGesture = usePanGesture({
    runOnJS: true,
    enabled: fullscreen && !scrubbing && !speedSheetOpen,
    maxPointers: 1,
    activeOffsetY: [-18, 18],
    failOffsetX: [-24, 24],
    onUpdate: (e) => {
      const y = e.translationY;
      const canMove = (y < 0 && nextEpNum !== null) || (y > 0 && prevEpNum !== null);
      const damped = canMove ? Math.max(-110, Math.min(110, y * 0.45)) : Math.max(-36, Math.min(36, y * 0.15));
      dragY.set(damped);
      if (y < -30) {
        setSwipeHint(nextEpNum ? `Next · EP ${nextEpNum}` : "Last episode");
      } else if (y > 30) {
        setSwipeHint(prevEpNum ? `Previous · EP ${prevEpNum}` : "First episode");
      } else {
        setSwipeHint(null);
      }
    },
    onDeactivate: (e) => {
      const y = e.translationY;
      const vy = e.velocityY;
      if ((y < -SWIPE_THRESHOLD_PX || vy < -SWIPE_VELOCITY) && nextEpNum !== null) {
        triggerSwipeEpisode("next", nextEpNum);
        return;
      }
      if ((y > SWIPE_THRESHOLD_PX || vy > SWIPE_VELOCITY) && prevEpNum !== null) {
        triggerSwipeEpisode("prev", prevEpNum);
        return;
      }
      setSwipeHint(null);
      dragY.set(withTiming(0, { duration: 180 }));
    },
    onFinalize: () => {
      setSwipeHint(null);
    },
  });

  const tapGesture = useTapGesture({
    runOnJS: true,
    maxDistance: 16,
    onActivate: (e) => handleVideoTap(e.x),
  });

  const surfaceGesture = useExclusiveGestures(panGesture, tapGesture);

  const stageShiftStyle = useAnimatedStyle(() => ({
    transform: [{ translateY: dragY.get() }],
  }));

  const ready = status === "playing" || status === "paused";
  const showControls = ready && (hudVisible || screenReader || scrubbing || status === "paused");
  const showTopBar = showControls || fullscreen;
  const ended = ready && duration > 0 && !playing && time >= duration - 0.5;

  const padTop = fullscreen ? Math.max(8, insets.top) : 6;
  const padBottom = fullscreen ? Math.max(10, insets.bottom) : 6;
  const padLeft = fullscreen ? Math.max(12, insets.left) : 8;
  const padRight = fullscreen ? Math.max(12, insets.right) : 8;

  return (
    <View style={[styles.frame, fullscreen && styles.frameFullscreen, { width, height }]}>
      {/* Single VideoView: stays mounted across inline/fullscreen toggles to avoid restarting playback. */}
      <Animated.View style={[StyleSheet.absoluteFill, stageShiftStyle]}>
        <VideoView
          ref={videoViewRef}
          player={playback.player}
          style={StyleSheet.absoluteFill}
          nativeControls={false}
          contentFit="contain"
          allowsPictureInPicture
          startsPictureInPictureAutomatically
          allowsVideoFrameAnalysis={false}
          onFirstFrameRender={playback.onFirstFrameRender}
          onPictureInPictureStart={playback.onPiPStart}
          onPictureInPictureStop={playback.onPiPStop}
        />
      </Animated.View>

      <GestureDetector gesture={surfaceGesture}>
        <View
          style={StyleSheet.absoluteFill}
          accessible
          accessibilityLabel={`Video player. ${title}, Episode ${activeEpisodeNumber}`}
          accessibilityActions={[{ name: "activate", label: "Toggle controls" }]}
          onAccessibilityAction={() => setHudVisible((on) => !on)}
        />
      </GestureDetector>

      {/* Double-tap seek burst badge */}
      {seekFeedback && (
        <View
          style={[
            styles.seekZone,
            seekFeedback.side === "left" ? styles.seekZoneLeft : styles.seekZoneRight,
          ]}
          pointerEvents="none"
          accessibilityLiveRegion="polite"
        >
          <View style={styles.seekBadge}>
            {seekFeedback.side === "left" ? (
              <>
                <Txt style={styles.seekArrows}>«</Txt>
                <Txt style={styles.seekText}>{seekFeedback.seconds}s</Txt>
              </>
            ) : (
              <>
                <Txt style={styles.seekText}>{seekFeedback.seconds}s</Txt>
                <Txt style={styles.seekArrows}>»</Txt>
              </>
            )}
          </View>
        </View>
      )}

      {/* Fullscreen vertical swipe episode hint */}
      {fullscreen && swipeHint && (
        <View style={[styles.swipeHintWrap, { top: padTop + 56 }]} pointerEvents="none">
          <View style={styles.swipeHintPill}>
            <Txt style={styles.swipeHintText}>{swipeHint}</Txt>
          </View>
        </View>
      )}

      {/* Loading overlay */}
      {status === "loading" && (
        <View style={styles.centerOverlay} pointerEvents="box-none">
          {poster ? (
            <Poster
              url={poster}
              title={title}
              style={styles.loadingPoster}
            />
          ) : null}
          <View style={styles.loadingShade} pointerEvents="none" />
          <ActivityIndicator color={colors.accent} size="large" />
          <Txt style={styles.centerMessage}>
            {playback.isRefreshing
              ? `Fetching a fresh stream for Episode ${activeEpisodeNumber}…`
              : `Loading Episode ${activeEpisodeNumber}…`}
          </Txt>
        </View>
      )}

      {/* Mid-playback buffering spinner */}
      {playback.buffering && status !== "loading" && status !== "error" && (
        <View style={styles.bufferingOverlay} pointerEvents="none" accessibilityLabel="Buffering">
          <View style={styles.bufferingBadge}>
            <ActivityIndicator color={colors.accent} size="large" />
          </View>
        </View>
      )}

      {/* Error overlay */}
      {status === "error" && (
        <View style={styles.centerOverlay} accessibilityRole="alert">
          <Txt style={styles.errorTitle}>Stream failed or expired</Txt>
          <Txt style={styles.centerMessage}>
            The signed URL no longer works. Fetch a fresh one to keep watching.
          </Txt>
          <Button
            label="Fetch fresh URL"
            variant="primary"
            icon={<RefreshCw size={16} color={colors.onAccent} />}
            onPress={playback.retry}
            style={styles.retryBtn}
          />
        </View>
      )}

      {/* Muted hint pill */}
      {playback.muted && ready && !showControls && (
        <Pressable
          onPress={() => {
            playback.toggleMute();
            bumpHud();
          }}
          accessibilityRole="button"
          accessibilityLabel="Tap to unmute"
          hitSlop={8}
          style={[styles.mutedHint, { top: padTop + 48 }]}
        >
          <VolumeX size={14} color="#ffffff" />
          <Txt style={styles.mutedHintText} maxFontSizeMultiplier={1.3}>
            Tap to unmute
          </Txt>
        </Pressable>
      )}

      {/* Top gradient + bar */}
      {showTopBar && (
        <Animated.View
          entering={FadeIn.duration(140)}
          exiting={FadeOut.duration(180)}
          style={styles.topOverlay}
          pointerEvents="box-none"
        >
          <LinearGradient
            colors={["rgba(0, 0, 0, 0.72)", "rgba(0, 0, 0, 0)"]}
            style={StyleSheet.absoluteFill}
            pointerEvents="none"
          />
          <View
            style={[
              styles.topBar,
              { paddingTop: padTop, paddingLeft: padLeft, paddingRight: padRight },
            ]}
            pointerEvents="box-none"
          >
            <View style={styles.topLeft} pointerEvents="box-none">
              {fullscreen && (
                <Pressable
                  onPress={onToggleFullscreen}
                  accessibilityRole="button"
                  accessibilityLabel="Exit full screen"
                  style={({ pressed }) => [styles.iconBtn, pressed && styles.iconBtnPressed]}
                >
                  <ChevronDown size={22} color="#ffffff" />
                </Pressable>
              )}
              <View style={styles.titleStack} pointerEvents="none">
                {fullscreen && (
                  <Txt style={styles.topTitle} numberOfLines={1} maxFontSizeMultiplier={1.3}>
                    {title}
                  </Txt>
                )}
                <View style={styles.topEpPill}>
                  <Txt style={styles.topEp} numberOfLines={1} maxFontSizeMultiplier={1.3}>
                    EP {activeEpisodeNumber}
                  </Txt>
                </View>
              </View>
            </View>

            {ready && (
              <View style={styles.topRight}>
                <Pressable
                  onPress={() => {
                    playback.toggleMute();
                    bumpHud();
                  }}
                  accessibilityRole="button"
                  accessibilityLabel={playback.muted ? "Unmute" : "Mute"}
                  style={({ pressed }) => [styles.iconBtn, pressed && styles.iconBtnPressed]}
                >
                  {playback.muted ? (
                    <VolumeX size={19} color="#ffffff" />
                  ) : (
                    <Volume2 size={19} color="#ffffff" />
                  )}
                </Pressable>

                <Pressable
                  onPress={() => {
                    bumpHud();
                    setSpeedSheetKey(episodeKey);
                  }}
                  accessibilityRole="button"
                  accessibilityLabel={`Playback speed ${playback.rate}x`}
                  style={({ pressed }) => [styles.rateBtn, pressed && styles.iconBtnPressed]}
                >
                  <Txt
                    style={[styles.rateText, playback.rate !== 1 && styles.rateTextActive]}
                    maxFontSizeMultiplier={1.25}
                  >
                    {playback.rate}×
                  </Txt>
                </Pressable>

                {pipSupported && (
                  <Pressable
                    onPress={() => {
                      bumpHud();
                      void videoViewRef.current?.startPictureInPicture().catch(() => {});
                    }}
                    accessibilityRole="button"
                    accessibilityLabel="Picture in Picture"
                    style={({ pressed }) => [styles.iconBtn, pressed && styles.iconBtnPressed]}
                  >
                    <PictureInPicture2 size={19} color="#ffffff" />
                  </Pressable>
                )}
              </View>
            )}
          </View>
        </Animated.View>
      )}

      {/* Center transport controls */}
      {showControls && !scrubbing && (
        <Animated.View
          entering={FadeIn.duration(140)}
          exiting={FadeOut.duration(180)}
          style={styles.centerControls}
          pointerEvents="box-none"
        >
          <Pressable
            onPress={() => {
              if (!prevEpNum) return;
              bumpHud();
              onSelectEpisode(prevEpNum);
            }}
            disabled={!prevEpNum}
            accessibilityRole="button"
            accessibilityLabel="Previous episode"
            style={({ pressed }) => [
              styles.transportBtn,
              !prevEpNum && styles.disabledBtn,
              pressed && prevEpNum !== null && styles.iconBtnPressed,
            ]}
          >
            <SkipBack size={22} color="#ffffff" fill="#ffffff" />
          </Pressable>

          <Pressable
            onPress={() => {
              bumpHud();
              playback.togglePlay();
            }}
            accessibilityRole="button"
            accessibilityLabel={ended ? "Replay" : playing ? "Pause" : "Play"}
            style={({ pressed }) => [styles.playBtn, pressed && styles.playBtnPressed]}
          >
            {playing && !ended ? (
              <Pause size={26} color="#ffffff" fill="#ffffff" />
            ) : (
              <Play size={26} color="#ffffff" fill="#ffffff" style={styles.playIconShift} />
            )}
          </Pressable>

          <Pressable
            onPress={() => {
              if (!nextEpNum) return;
              bumpHud();
              onSelectEpisode(nextEpNum);
            }}
            disabled={!nextEpNum}
            accessibilityRole="button"
            accessibilityLabel="Next episode"
            style={({ pressed }) => [
              styles.transportBtn,
              !nextEpNum && styles.disabledBtn,
              pressed && nextEpNum !== null && styles.iconBtnPressed,
            ]}
          >
            <SkipForward size={22} color="#ffffff" fill="#ffffff" />
          </Pressable>
        </Animated.View>
      )}

      {/* Bottom HUD: seek bar + time + fullscreen toggle */}
      {showControls && (
        <Animated.View
          entering={FadeIn.duration(140)}
          exiting={FadeOut.duration(180)}
          style={styles.bottomOverlay}
          pointerEvents="box-none"
        >
          <LinearGradient
            colors={["rgba(0, 0, 0, 0)", "rgba(0, 0, 0, 0.85)"]}
            style={StyleSheet.absoluteFill}
            pointerEvents="none"
          />
          <View
            style={[
              styles.bottomHud,
              { paddingBottom: padBottom, paddingLeft: padLeft, paddingRight: padRight },
            ]}
          >
            <SeekBar
              time={time}
              duration={duration}
              buffered={buffered}
              onScrub={(active) => {
                setScrubbing(active);
                if (active) bumpHud();
              }}
              onSeek={(sec) => {
                playback.seekTo(sec);
                bumpHud();
              }}
            />

            <View style={styles.bottomRow}>
              <Txt style={styles.timeText} numberOfLines={1} maxFontSizeMultiplier={1.25}>
                {formatTime(time)} / {formatTime(duration)}
              </Txt>
              <Pressable
                onPress={() => {
                  bumpHud();
                  onToggleFullscreen();
                }}
                accessibilityRole="button"
                accessibilityLabel={fullscreen ? "Exit full screen" : "Full screen"}
                style={({ pressed }) => [styles.iconBtn, pressed && styles.iconBtnPressed]}
              >
                {fullscreen ? (
                  <Minimize2 size={19} color="#ffffff" />
                ) : (
                  <Maximize2 size={19} color="#ffffff" />
                )}
              </Pressable>
            </View>
          </View>
        </Animated.View>
      )}

      {/* Playback speed sheet */}
      <Sheet
        open={speedSheetOpen}
        onClose={() => setSpeedSheetKey(null)}
        title="Playback speed"
      >
        <View style={styles.speedList}>
          {PLAYBACK_RATES.map((option) => {
            const active = playback.rate === option;
            return (
              <Pressable
                key={option}
                onPress={() => {
                  playback.setRate(option);
                  setSpeedSheetKey(null);
                  bumpHud();
                }}
                accessibilityRole="radio"
                accessibilityLabel={option === 1 ? "Normal speed, 1x" : `${option}x speed`}
                accessibilityState={{ checked: active }}
                style={({ pressed }) => [
                  styles.speedRow,
                  active && styles.speedRowActive,
                  pressed && styles.speedRowPressed,
                ]}
              >
                <Txt style={[styles.speedLabel, active && styles.speedLabelActive]}>
                  {option === 1 ? "1× (Normal)" : `${option}×`}
                </Txt>
                {active && <Check size={16} color={colors.accent} />}
              </Pressable>
            );
          })}
        </View>
      </Sheet>
    </View>
  );
}

const styles = StyleSheet.create({
  frame: {
    position: "relative",
    overflow: "hidden",
    backgroundColor: "#000000",
    borderRadius: radiusLg,
    borderWidth: 1,
    borderColor: colors.line,
  },
  frameFullscreen: {
    borderRadius: 0,
    borderWidth: 0,
  },
  seekZone: {
    position: "absolute",
    top: 0,
    bottom: 0,
    width: "42%",
    alignItems: "center",
    justifyContent: "center",
    backgroundColor: "rgba(255, 255, 255, 0.1)",
  },
  seekZoneLeft: {
    left: 0,
    borderTopRightRadius: 160,
    borderBottomRightRadius: 160,
  },
  seekZoneRight: {
    right: 0,
    borderTopLeftRadius: 160,
    borderBottomLeftRadius: 160,
  },
  seekBadge: {
    flexDirection: "row",
    alignItems: "center",
    gap: 5,
    paddingHorizontal: 14,
    paddingVertical: 7,
    borderRadius: radiusPill,
    borderWidth: 1,
    borderColor: colors.lineStrong,
    backgroundColor: colors.scrim,
  },
  seekArrows: {
    fontSize: 13,
    fontWeight: "700",
    color: colors.accent,
  },
  seekText: {
    fontSize: 13,
    fontWeight: "700",
    color: "#ffffff",
    fontVariant: ["tabular-nums"],
  },
  swipeHintWrap: {
    position: "absolute",
    left: 0,
    right: 0,
    alignItems: "center",
  },
  swipeHintPill: {
    paddingHorizontal: 14,
    paddingVertical: 7,
    borderRadius: radiusPill,
    backgroundColor: colors.scrim,
    borderWidth: 1,
    borderColor: colors.lineStrong,
  },
  swipeHintText: {
    fontSize: 12,
    fontWeight: "700",
    color: "#ffffff",
  },
  centerOverlay: {
    ...StyleSheet.absoluteFill,
    backgroundColor: "rgba(11, 11, 13, 0.68)",
    alignItems: "center",
    justifyContent: "center",
    gap: 12,
    padding: 24,
  },
  loadingPoster: {
    ...StyleSheet.absoluteFill,
    opacity: 0.25,
    borderRadius: 0,
  },
  loadingShade: {
    ...StyleSheet.absoluteFill,
    backgroundColor: "rgba(11, 11, 13, 0.56)",
  },
  errorTitle: {
    fontSize: 16,
    fontWeight: "800",
    color: colors.ink,
    textAlign: "center",
  },
  centerMessage: {
    maxWidth: 260,
    fontSize: 13,
    fontWeight: "500",
    lineHeight: 19,
    color: colors.dim,
    textAlign: "center",
  },
  retryBtn: {
    marginTop: 4,
  },
  bufferingOverlay: {
    ...StyleSheet.absoluteFill,
    alignItems: "center",
    justifyContent: "center",
  },
  bufferingBadge: {
    width: 56,
    height: 56,
    borderRadius: 28,
    backgroundColor: colors.scrim,
    borderWidth: 1,
    borderColor: colors.line,
    alignItems: "center",
    justifyContent: "center",
  },
  mutedHint: {
    position: "absolute",
    alignSelf: "center",
    flexDirection: "row",
    alignItems: "center",
    gap: 7,
    paddingHorizontal: 14,
    paddingVertical: 8,
    borderRadius: radiusPill,
    borderWidth: 1,
    borderColor: colors.lineStrong,
    backgroundColor: colors.scrim,
  },
  mutedHintText: {
    fontSize: 12,
    fontWeight: "700",
    color: "#ffffff",
  },
  topOverlay: {
    position: "absolute",
    top: 0,
    left: 0,
    right: 0,
    paddingBottom: 22,
  },
  topBar: {
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "space-between",
    gap: 8,
  },
  topLeft: {
    flex: 1,
    minWidth: 0,
    flexDirection: "row",
    alignItems: "center",
    gap: 6,
  },
  titleStack: {
    flex: 1,
    minWidth: 0,
    paddingLeft: 4,
    alignItems: "flex-start",
    gap: 4,
  },
  topTitle: {
    fontSize: 15,
    fontWeight: "800",
    color: "#ffffff",
  },
  topEpPill: {
    paddingHorizontal: 9,
    paddingVertical: 3,
    borderRadius: radiusPill,
    backgroundColor: "rgba(20, 19, 22, 0.72)",
    borderWidth: 1,
    borderColor: colors.line,
  },
  topEp: {
    fontSize: 11,
    fontWeight: "700",
    color: "rgba(255, 255, 255, 0.9)",
    fontVariant: ["tabular-nums"],
  },
  topRight: {
    flexDirection: "row",
    alignItems: "center",
    gap: 2,
  },
  iconBtn: {
    width: 42,
    height: 42,
    borderRadius: radiusPill,
    alignItems: "center",
    justifyContent: "center",
  },
  iconBtnPressed: {
    backgroundColor: "rgba(255, 255, 255, 0.14)",
  },
  rateBtn: {
    minWidth: 42,
    height: 40,
    paddingHorizontal: 10,
    borderRadius: radiusPill,
    alignItems: "center",
    justifyContent: "center",
  },
  rateText: {
    fontSize: 12,
    fontWeight: "700",
    color: "#ffffff",
    fontVariant: ["tabular-nums"],
  },
  rateTextActive: {
    color: colors.accent,
  },
  centerControls: {
    ...StyleSheet.absoluteFill,
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "center",
    gap: 22,
  },
  transportBtn: {
    width: 44,
    height: 44,
    borderRadius: 22,
    backgroundColor: "rgba(20, 19, 22, 0.65)",
    borderWidth: 1,
    borderColor: colors.line,
    alignItems: "center",
    justifyContent: "center",
  },
  disabledBtn: {
    opacity: 0.35,
  },
  playBtn: {
    width: 60,
    height: 60,
    borderRadius: 30,
    borderWidth: 1,
    borderColor: colors.lineStrong,
    backgroundColor: "rgba(20, 19, 22, 0.78)",
    alignItems: "center",
    justifyContent: "center",
  },
  playBtnPressed: {
    backgroundColor: "rgba(20, 19, 22, 0.92)",
  },
  playIconShift: {
    marginLeft: 2,
  },
  bottomOverlay: {
    position: "absolute",
    left: 0,
    right: 0,
    bottom: 0,
    paddingTop: 32,
  },
  bottomHud: {
    gap: 0,
  },
  bottomRow: {
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "space-between",
    marginTop: -6,
  },
  timeText: {
    fontSize: 12,
    fontWeight: "700",
    color: "rgba(255, 255, 255, 0.85)",
    fontVariant: ["tabular-nums"],
    paddingLeft: 4,
  },
  speedList: {
    gap: 8,
  },
  speedRow: {
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "space-between",
    minHeight: 48,
    paddingHorizontal: 16,
    borderRadius: 12,
    borderWidth: 1,
    borderColor: colors.line,
    backgroundColor: colors.raised,
  },
  speedRowActive: {
    borderColor: colors.accent,
    backgroundColor: colors.accentSoft,
  },
  speedRowPressed: {
    borderColor: colors.lineStrong,
  },
  speedLabel: {
    fontSize: 14,
    fontWeight: "700",
    color: colors.dim,
    fontVariant: ["tabular-nums"],
  },
  speedLabelActive: {
    color: colors.accent,
    fontWeight: "800",
  },
});
