import { activateKeepAwakeAsync, deactivateKeepAwake } from "expo-keep-awake";
import { useVideoPlayer, type VideoPlayer, type VideoSourceObject } from "expo-video";
import { type RefObject, useEffect, useEffectEvent, useRef, useState } from "react";
import { AppState } from "react-native";
import { UnauthorizedError } from "@/lib/api";
import { VIEWER_UA } from "@/lib/config";
import {
  flushHistory,
  readResumeSeconds,
  recordEpisode,
  saveResumeSeconds,
} from "@/lib/history-store";
import {
  type PlaybackAttempt,
  type PlaybackReport,
  reportPlaybackFailure,
} from "@/lib/playback-report";
import { getPref, setPref, usePref } from "@/lib/prefs";
import {
  forgetStreamKeys,
  getDramaboxKey,
  getEpisode,
  getGoodShortKey,
  getMirrors,
} from "@/lib/streams";
import type { SeriesInfo } from "@/lib/types";
import { clearStreams, prepareStream } from "../../modules/stream-server";
import {
  clampEpisode,
  isEndedEarly,
  mirrorPlaybackSources,
  normalizeEpisodeChain,
  playbackSources,
  type PlaybackSource,
  preferSource,
  resolveMediaRequest,
  RESUME_SAVE_EVERY_SECONDS,
  shouldSeekResume,
  sourceHost,
  STARTUP_TIMEOUT_MS,
} from "./sources";

const KEEP_AWAKE_TAG = "reelflux-player";
const BUFFER_SPINNER_DELAY_MS = 350;
/** The app has no proxied route, unlike the website, which reports the proxy host here. */
const REPORT_VIA = "app-direct";

/** Last working source key per series bookId so subsequent episodes try it first. */
const preferredSourceKeys = new Map<string, string>();

export type PlaybackStatus = "loading" | "playing" | "paused" | "error";

export type ReportContext = Omit<PlaybackReport, "reason" | "note">;

export type PlaybackController = {
  player: VideoPlayer;
  status: PlaybackStatus;
  buffering: boolean;
  isRefreshing: boolean;
  muted: boolean;
  rate: number;
  videoAspect: number | null;
  activeEpisodeNumber: number;
  activeSerial: number;
  episodeKey: string;
  togglePlay: () => void;
  toggleMute: () => void;
  setRate: (rate: number) => void;
  seekTo: (seconds: number) => void;
  retry: () => void;
  onFirstFrameRender: () => void;
  onPiPStart: () => void;
  onPiPStop: () => void;
  getReportContext: () => ReportContext;
};

/** On iOS, setting playbackRate starts a paused player, so re-pause when needed. */
function applyPlayerRate(player: VideoPlayer, rate: number): void {
  if (player.playbackRate === rate) return;
  const paused = !player.playing;
  player.playbackRate = rate;
  if (paused) player.pause();
}

function setPlayerTime(player: VideoPlayer, seconds: number): void {
  player.currentTime = seconds;
}

function setPlayerMuted(player: VideoPlayer, muted: boolean): void {
  player.muted = muted;
}

export function usePlayback({
  series,
  episodeNumber,
  reportOpenRef,
  onAutoAdvance,
}: {
  series: SeriesInfo | null;
  episodeNumber: number;
  reportOpenRef: RefObject<boolean>;
  onAutoAdvance: (nextEpisode: number) => void;
}): PlaybackController {
  const player = useVideoPlayer(
    null,
    (p) => {
      p.timeUpdateEventInterval = 0.25;
      p.staysActiveInBackground = false;
      p.showNowPlayingNotification = false;
      // "doNotMix" activates AVAudioSession .playback on iOS so audio plays with silent switch on.
      p.audioMixingMode = "doNotMix";
      p.preservesPitch = true;
      p.keepScreenOnWhilePlaying = false;
      p.muted = getPref("muted");
      p.playbackRate = getPref("rate");
    },
    { videoChangeFrameRateStrategy: "off" },
  );

  const muted = usePref("muted");
  const rate = usePref("rate");

  const totalEpisodes = series?.episodes.length ?? 0;
  const clamped = clampEpisode(episodeNumber, totalEpisodes);
  const activeEpisodeNumber = clamped.number;
  const activeSerial = series?.episodes[clamped.index] ?? series?.episodes[0] ?? 0;
  const episodeKey = series && totalEpisodes > 0 ? `${series.bookId}:${activeSerial}` : "";

  const [forcedRefresh, setForcedRefresh] = useState({ episodeKey: "", count: 0 });
  const forcedRefreshCount = forcedRefresh.episodeKey === episodeKey ? forcedRefresh.count : 0;
  const runKey = `${episodeKey}:${forcedRefreshCount}`;

  // Keying playback UI state by `runKey` resets it immediately on episode/refresh changes without
  // calling setState synchronously inside the load effect.
  const [playbackUi, setPlaybackUi] = useState<{
    runKey: string;
    status: PlaybackStatus;
    buffering: boolean;
  }>({ runKey, status: "loading", buffering: false });
  const [aspectState, setAspectState] = useState<{
    episodeKey: string;
    aspect: number | null;
  }>({ episodeKey, aspect: null });

  const status: PlaybackStatus = playbackUi.runKey === runKey ? playbackUi.status : "loading";
  const buffering = playbackUi.runKey === runKey ? playbackUi.buffering : false;
  const videoAspect = aspectState.episodeKey === episodeKey ? aspectState.aspect : null;

  const setStatusForRun = (targetKey: string, nextStatus: PlaybackStatus) => {
    setPlaybackUi((prev) => ({
      runKey: targetKey,
      status: nextStatus,
      buffering: prev.runKey === targetKey ? prev.buffering : false,
    }));
  };

  const setBufferingForRun = (targetKey: string, nextBuffering: boolean) => {
    setPlaybackUi((prev) => ({
      runKey: targetKey,
      status: prev.runKey === targetKey ? prev.status : "loading",
      buffering: nextBuffering,
    }));
  };

  // Per-run / per-attempt guards to prevent stale async steps from touching the player.
  const runIdRef = useRef(0);
  const attemptIdRef = useRef(0);
  const lastEpisodeKeyRef = useRef("");
  const recordedEpisodeKeyRef = useRef("");

  // Active source chain and failure tracking for the current episode.
  const chainRef = useRef<PlaybackSource[]>([]);
  const chainIdxRef = useRef(0);
  const chainEpisodeKeyRef = useRef("");
  const autoRefreshedRef = useRef(false);
  const mirrorTriedRef = useRef(false);
  const failedAttemptsRef = useRef<PlaybackAttempt[]>([]);
  const failureReportedRef = useRef(false);
  const unauthorizedRef = useRef(false);

  // Playback progress and lifecycle refs.
  const heldEpisodeKeyRef = useRef<string | null>(null);
  const startedRef = useRef(false);
  const resumeAtRef = useRef(0);
  const resumeSeekDoneRef = useRef(false);
  const lastSavedRef = useRef(0);
  const playedToRef = useRef(0);
  const wantPlayRef = useRef(true);
  const pipActiveRef = useRef(false);
  const firstFrameCallbackRef = useRef<(() => void) | null>(null);

  const emitAutoAdvance = useEffectEvent((nextEp: number) => onAutoAdvance(nextEp));

  const saveCurrent = (syncNow: boolean, overrideSeconds?: number) => {
    if (!series || !startedRef.current || heldEpisodeKeyRef.current !== episodeKey) {
      if (syncNow) flushHistory();
      return;
    }
    const seconds = overrideSeconds ?? player.currentTime;
    const duration = Number.isFinite(player.duration) && player.duration > 0 ? player.duration : 0;
    if (!Number.isFinite(seconds) || seconds < 0) return;
    lastSavedRef.current = seconds;
    saveResumeSeconds(series.slug, activeEpisodeNumber, seconds, duration, syncNow);
  };

  const saveResume = useEffectEvent((syncNow: boolean, overrideSeconds?: number) => {
    saveCurrent(syncNow, overrideSeconds);
  });

  const reportFailure = useEffectEvent((stage: "chain" | "no-sources" | "episode-api") => {
    if (!series || failureReportedRef.current) return;
    failureReportedRef.current = true;
    reportPlaybackFailure({
      slug: series.slug,
      bookId: series.bookId,
      episode: activeEpisodeNumber,
      serial: activeSerial,
      source:
        (stage === "chain" ? chainRef.current[0]?.source : null) ?? series.source ?? "Unknown",
      stage,
      refreshed: autoRefreshedRef.current,
      attempts: failedAttemptsRef.current.slice(-20),
    });
  });

  // Keep screen awake only while video is actively playing.
  useEffect(() => {
    if (status !== "playing") return;
    let active = true;
    void activateKeepAwakeAsync(KEEP_AWAKE_TAG)
      .then(() => {
        if (!active) return deactivateKeepAwake(KEEP_AWAKE_TAG);
      })
      .catch(() => {});
    return () => {
      active = false;
      void deactivateKeepAwake(KEEP_AWAKE_TAG).catch(() => {});
    };
  }, [status]);

  // Sync mute and playback rate preferences to the player.
  useEffect(() => {
    setPlayerMuted(player, muted);
  }, [player, muted]);

  useEffect(() => {
    applyPlayerRate(player, rate);
  }, [player, rate]);

  // Pause when app enters background (unless PiP is active) and flush resume progress.
  useEffect(() => {
    const sub = AppState.addEventListener("change", (nextState) => {
      if (nextState === "inactive" || nextState === "background") {
        saveResume(true);
        flushHistory();
      }
      if (nextState === "background" && !pipActiveRef.current) {
        if (player.playing) {
          wantPlayRef.current = false;
          player.pause();
        }
      }
    });
    return () => sub.remove();
  }, [player]);

  // Record opened episode once per episode visit.
  useEffect(() => {
    if (!series || !episodeKey || recordedEpisodeKeyRef.current === episodeKey) return;
    recordedEpisodeKeyRef.current = episodeKey;
    recordEpisode(series, activeEpisodeNumber);
  }, [series, episodeKey, activeEpisodeNumber]);

  // Track natural video aspect ratio for landscape / portrait layout support.
  useEffect(() => {
    const syncAspect = () => {
      const size = player.videoTrack?.size;
      if (size && size.width > 0 && size.height > 0) {
        setAspectState({ episodeKey, aspect: size.width / size.height });
      }
    };
    const subs = [
      player.addListener("videoTrackChange", syncAspect),
      player.addListener("sourceLoad", ({ availableVideoTracks }) => {
        const size = player.videoTrack?.size ?? availableVideoTracks[0]?.size;
        if (size && size.width > 0 && size.height > 0) {
          setAspectState({ episodeKey, aspect: size.width / size.height });
        }
      }),
    ];
    return () => {
      for (const sub of subs) sub.remove();
    };
  }, [player, episodeKey]);

  // Release stream server entries and halt audio when WatchScreen unmounts.
  useEffect(() => {
    return () => {
      saveResume(true);
      player.pause();
      void player.replaceAsync(null).catch(() => {});
      void clearStreams().catch(() => {});
    };
  }, [player]);

  // Main playback state machine effect: runs on episode change or forced refresh.
  useEffect(() => {
    if (!series || !episodeKey) {
      player.pause();
      return;
    }

    const runId = ++runIdRef.current;
    const currentRunKey = runKey;
    let cancelled = false;
    const isEpisodeChange = lastEpisodeKeyRef.current !== episodeKey;

    if (isEpisodeChange) {
      lastEpisodeKeyRef.current = episodeKey;
      autoRefreshedRef.current = false;
      mirrorTriedRef.current = false;
      failedAttemptsRef.current = [];
      failureReportedRef.current = false;
      unauthorizedRef.current = false;
      startedRef.current = false;
      wantPlayRef.current = true;
      resumeAtRef.current = readResumeSeconds(series.slug, activeEpisodeNumber);
      lastSavedRef.current = resumeAtRef.current;
      playedToRef.current = 0;
    }

    resumeSeekDoneRef.current = false;
    heldEpisodeKeyRef.current = null;
    chainEpisodeKeyRef.current = "";

    player.pause();

    let startupTimer: ReturnType<typeof setTimeout> | undefined;
    let bufferTimer: ReturnType<typeof setTimeout> | undefined;
    let attached = false;
    let firstFrameReached = false;
    let sourceStarted = false;
    let attemptFailed = false;
    let activeItem: PlaybackSource | null = null;
    let initialClock = 0;

    const clearTimers = () => {
      clearTimeout(startupTimer);
      clearTimeout(bufferTimer);
      startupTimer = undefined;
      bufferTimer = undefined;
    };

    const isCurrentRun = () =>
      !cancelled && runIdRef.current === runId && !unauthorizedRef.current;

    // The error state shows only if a newer session is active; otherwise the sign-in gate replaces it.
    const stopUnauthorized = () => {
      clearTimers();
      unauthorizedRef.current = true;
      setPlaybackUi({ runKey: currentRunKey, status: "error", buffering: false });
    };

    const triggerForcedRefresh = () => {
      setForcedRefresh((prev) => ({
        episodeKey,
        count: prev.episodeKey === episodeKey ? prev.count + 1 : 1,
      }));
    };

    const appendMirrors = async (): Promise<number | null> => {
      if (mirrorTriedRef.current) return null;
      mirrorTriedRef.current = true;
      try {
        const mirrors = mirrorPlaybackSources(await getMirrors(series, activeEpisodeNumber));
        if (!isCurrentRun() || mirrors.length === 0) return null;
        const start = chainRef.current.length;
        chainRef.current = [...chainRef.current, ...mirrors];
        return start;
      } catch (err) {
        if (!isCurrentRun()) return null;
        if (err instanceof UnauthorizedError) stopUnauthorized();
        return null;
      }
    };

    const markPlaybackStarted = () => {
      if (!isCurrentRun() || !attached || sourceStarted) return;
      sourceStarted = true;
      firstFrameReached = true;
      clearTimeout(startupTimer);
      startupTimer = undefined;
      clearTimeout(bufferTimer);
      bufferTimer = undefined;
      if (activeItem) {
        preferredSourceKeys.set(series.bookId, activeItem.key);
      }
      startedRef.current = true;
      setPlaybackUi({
        runKey: currentRunKey,
        status: player.playing || wantPlayRef.current ? "playing" : "paused",
        buffering: false,
      });
    };

    const applyResumeSeekIfNeeded = (duration: number) => {
      if (resumeSeekDoneRef.current || duration <= 0) return;
      resumeSeekDoneRef.current = true;
      const target = resumeAtRef.current;
      if (shouldSeekResume(target, duration) && player.currentTime < 1) {
        setPlayerTime(player, target);
        playedToRef.current = target;
        lastSavedRef.current = target;
        initialClock = target;
      }
    };

    const handleReady = () => {
      if (!isCurrentRun() || !attached) return;
      heldEpisodeKeyRef.current = episodeKey;
      const dur = Number.isFinite(player.duration) && player.duration > 0 ? player.duration : 0;
      applyResumeSeekIfNeeded(dur);
      setPlayerMuted(player, getPref("muted"));
      applyPlayerRate(player, getPref("rate"));
      if (wantPlayRef.current) {
        player.play();
        applyPlayerRate(player, getPref("rate"));
      } else {
        // User explicitly paused before first frame; do not treat as a startup stall.
        clearTimeout(startupTimer);
        startupTimer = undefined;
        setPlaybackUi({ runKey: currentRunKey, status: "paused", buffering: false });
      }
    };

    const failSource = async (attemptId: number, at: number, error: string): Promise<void> => {
      if (!isCurrentRun() || attemptIdRef.current !== attemptId || attemptFailed) return;
      attemptFailed = true;
      clearTimers();
      attached = false;
      heldEpisodeKeyRef.current = null;
      firstFrameCallbackRef.current = null;
      player.pause();
      setBufferingForRun(currentRunKey, false);

      if (Number.isFinite(at) && at > 0) {
        resumeAtRef.current = Math.max(resumeAtRef.current, at);
      }
      resumeSeekDoneRef.current = false;

      if (activeItem) {
        // A key that changed on the server looks like any other player error.
        forgetStreamKeys();
        failedAttemptsRef.current.push({
          host: sourceHost(activeItem.url),
          via: REPORT_VIA,
          error: error.slice(0, 200),
        });
      }

      const nextIdx = chainIdxRef.current + 1;
      if (nextIdx < chainRef.current.length) {
        chainIdxRef.current = nextIdx;
        void attachSource(nextIdx);
        return;
      }

      const mirrorIdx = await appendMirrors();
      if (!isCurrentRun()) return;
      if (mirrorIdx !== null) {
        chainIdxRef.current = mirrorIdx;
        void attachSource(mirrorIdx);
        return;
      }

      if (!autoRefreshedRef.current) {
        autoRefreshedRef.current = true;
        triggerForcedRefresh();
        return;
      }

      setPlaybackUi({ runKey: currentRunKey, status: "error", buffering: false });
      reportFailure("chain");
    };

    const attachSource = async (idx: number): Promise<void> => {
      const item = chainRef.current[idx];
      if (!item || !isCurrentRun()) return;

      const attemptId = ++attemptIdRef.current;
      const isCurrentAttempt = () => isCurrentRun() && attemptIdRef.current === attemptId;

      clearTimers();
      attached = false;
      firstFrameReached = false;
      sourceStarted = false;
      attemptFailed = false;
      heldEpisodeKeyRef.current = null;
      activeItem = item;
      setPlaybackUi({ runKey: currentRunKey, status: "loading", buffering: false });

      const { url, headers, streamKind } = resolveMediaRequest(item, VIEWER_UA);
      initialClock = resumeAtRef.current;

      startupTimer = setTimeout(() => {
        if (isCurrentAttempt() && !firstFrameReached && !sourceStarted) {
          void failSource(attemptId, playedToRef.current, "startup timeout");
        }
      }, STARTUP_TIMEOUT_MS);

      firstFrameCallbackRef.current = () => {
        if (!isCurrentAttempt()) return;
        firstFrameReached = true;
        if (attached) {
          // The first frame can come before `readyToPlay`; without this, nothing calls play().
          if (heldEpisodeKeyRef.current !== episodeKey) handleReady();
          markPlaybackStarted();
        }
      };

      let videoSource: VideoSourceObject;
      try {
        switch (streamKind.kind) {
          case "goodshort-hls": {
            const hlsKeyBase64 = await getGoodShortKey();
            if (!isCurrentAttempt()) return;
            const uri = await prepareStream({ mode: "hls", url, headers, hlsKeyBase64 });
            videoSource = { uri, contentType: "hls" };
            break;
          }
          case "shortmax-hls": {
            const { fullSegment } = streamKind;
            const uri = await prepareStream({ mode: "shortmax", url, headers, fullSegment });
            videoSource = { uri, contentType: "hls" };
            break;
          }
          case "dramabox-mp4": {
            const dramaboxMasterKey = await getDramaboxKey(url);
            if (!isCurrentAttempt()) return;
            const uri = await prepareStream({ mode: "dramabox", url, headers, dramaboxMasterKey });
            videoSource = { uri, contentType: "progressive" };
            break;
          }
          case "hls":
            videoSource = streamKind.relay
              ? { uri: await prepareStream({ mode: "hls", url, headers }), contentType: "hls" }
              : { uri: url, headers, contentType: "hls" };
            break;
          case "mp4":
            videoSource = { uri: url, headers, contentType: "progressive" };
        }
        if (!isCurrentAttempt()) return;
      } catch (err) {
        if (!isCurrentAttempt()) return;
        if (err instanceof UnauthorizedError) {
          stopUnauthorized();
          return;
        }
        const message = err instanceof Error ? err.message : "prepare failed";
        void failSource(attemptId, playedToRef.current, message);
        return;
      }

      try {
        await player.replaceAsync(videoSource);
      } catch (err) {
        if (!isCurrentAttempt()) return;
        const message = err instanceof Error ? err.message : "replace failed";
        void failSource(attemptId, playedToRef.current, message);
        return;
      }

      if (!isCurrentAttempt()) return;

      attached = true;
      if (player.status === "readyToPlay") {
        handleReady();
        if (firstFrameReached) markPlaybackStarted();
      } else if (player.status === "error") {
        void failSource(attemptId, playedToRef.current, "player error");
      }
    };

    const subscriptions = [
      player.addListener("statusChange", ({ status: nextState, error }) => {
        if (!isCurrentRun() || !attached) return;
        const currentAttempt = attemptIdRef.current;

        if (!sourceStarted) {
          if (nextState === "readyToPlay") {
            handleReady();
          } else if (nextState === "error") {
            void failSource(currentAttempt, playedToRef.current, error?.message ?? "player error");
          }
          return;
        }

        if (nextState === "loading") {
          clearTimeout(bufferTimer);
          bufferTimer = setTimeout(() => {
            if (isCurrentRun() && attached && sourceStarted) {
              setBufferingForRun(currentRunKey, true);
            }
          }, BUFFER_SPINNER_DELAY_MS);
        } else if (nextState === "readyToPlay") {
          clearTimeout(bufferTimer);
          bufferTimer = undefined;
          applyResumeSeekIfNeeded(player.duration);
          setBufferingForRun(currentRunKey, false);
        } else if (nextState === "error") {
          void failSource(currentAttempt, playedToRef.current, error?.message ?? "player error");
        }
      }),

      player.addListener("sourceLoad", ({ duration }) => {
        if (!isCurrentRun() || !attached) return;
        applyResumeSeekIfNeeded(duration);
      }),

      player.addListener("playingChange", ({ isPlaying }) => {
        if (!isCurrentRun() || !attached) return;
        if (isPlaying) {
          wantPlayRef.current = true;
          if (sourceStarted) {
            setPlaybackUi({ runKey: currentRunKey, status: "playing", buffering: false });
          }
        } else {
          if (sourceStarted && player.status === "readyToPlay") {
            wantPlayRef.current = false;
            setStatusForRun(currentRunKey, "paused");
            saveResume(true);
          }
        }
      }),

      player.addListener("timeUpdate", ({ currentTime }) => {
        if (!isCurrentRun() || !attached || heldEpisodeKeyRef.current !== episodeKey) return;
        if (!sourceStarted && player.playing && currentTime > initialClock + 0.15) {
          markPlaybackStarted();
        }
        if (Number.isFinite(currentTime) && currentTime >= 0) {
          playedToRef.current = currentTime;
          if (
            startedRef.current &&
            Math.abs(currentTime - lastSavedRef.current) >= RESUME_SAVE_EVERY_SECONDS
          ) {
            saveResume(false, currentTime);
          }
        }
      }),

      player.addListener("playToEnd", () => {
        if (!isCurrentRun() || !attached || heldEpisodeKeyRef.current !== episodeKey) return;
        const duration =
          Number.isFinite(player.duration) && player.duration > 0 ? player.duration : 0;
        if (isEndedEarly(playedToRef.current, duration)) {
          // The stop at the cut is not a pause by the user, so the next source must play.
          wantPlayRef.current = true;
          void failSource(attemptIdRef.current, playedToRef.current, "ended early");
          return;
        }
        saveResume(true, duration);
        if (getPref("autoNext") && !reportOpenRef.current && activeEpisodeNumber < totalEpisodes) {
          emitAutoAdvance(activeEpisodeNumber + 1);
        } else {
          wantPlayRef.current = false;
          setStatusForRun(currentRunKey, "paused");
        }
      }),
    ];

    void getEpisode(series.bookId, activeSerial, { refresh: forcedRefreshCount > 0 }).then(
      async (data) => {
        if (!isCurrentRun()) return;
        const list = playbackSources(normalizeEpisodeChain(data));
        if (list.length === 0) {
          chainRef.current = [];
          chainEpisodeKeyRef.current = episodeKey;
          const mirrorIdx = await appendMirrors();
          if (!isCurrentRun()) return;
          if (mirrorIdx !== null) {
            chainIdxRef.current = mirrorIdx;
            void attachSource(mirrorIdx);
            return;
          }
          setPlaybackUi({ runKey: currentRunKey, status: "error", buffering: false });
          reportFailure("no-sources");
          return;
        }

        chainRef.current = preferSource(list, preferredSourceKeys.get(series.bookId));
        chainEpisodeKeyRef.current = episodeKey;
        chainIdxRef.current = 0;
        void attachSource(0);
      },
      async (err: unknown) => {
        if (!isCurrentRun()) return;
        if (err instanceof UnauthorizedError) {
          stopUnauthorized();
          return;
        }
        chainRef.current = [];
        chainEpisodeKeyRef.current = episodeKey;
        const mirrorIdx = await appendMirrors();
        if (!isCurrentRun()) return;
        if (mirrorIdx !== null) {
          chainIdxRef.current = mirrorIdx;
          void attachSource(mirrorIdx);
          return;
        }
        setPlaybackUi({ runKey: currentRunKey, status: "error", buffering: false });
        reportFailure("episode-api");
      },
    );

    return () => {
      saveResume(true);
      cancelled = true;
      attemptIdRef.current += 1;
      attached = false;
      heldEpisodeKeyRef.current = null;
      firstFrameCallbackRef.current = null;
      clearTimers();
      for (const sub of subscriptions) sub.remove();
      player.pause();
    };
  }, [series, episodeKey, runKey, activeSerial, activeEpisodeNumber, totalEpisodes, forcedRefreshCount, player, reportOpenRef]);

  const togglePlay = () => {
    if (status === "error" || status === "loading") return;
    if (player.playing) {
      wantPlayRef.current = false;
      player.pause();
      setStatusForRun(runKey, "paused");
      saveCurrent(true);
      return;
    }
    wantPlayRef.current = true;
    const duration = Number.isFinite(player.duration) && player.duration > 0 ? player.duration : 0;
    if (duration > 0 && player.currentTime >= duration - 0.5) {
      playedToRef.current = 0;
      player.replay();
    } else {
      player.play();
    }
    setStatusForRun(runKey, "playing");
  };

  const toggleMute = () => {
    const next = !getPref("muted");
    setPref("muted", next);
    setPlayerMuted(player, next);
  };

  const setRate = (next: number) => {
    setPref("rate", next);
    applyPlayerRate(player, next);
  };

  const seekTo = (seconds: number) => {
    const duration = Number.isFinite(player.duration) && player.duration > 0 ? player.duration : 0;
    if (duration <= 0) return;
    const target = Math.min(Math.max(0, seconds), Math.max(0, duration - 0.25));
    setPlayerTime(player, target);
    playedToRef.current = target;
    saveCurrent(false, target);
  };

  const retry = () => {
    if (!episodeKey) return;
    mirrorTriedRef.current = false;
    unauthorizedRef.current = false;
    wantPlayRef.current = true;
    setForcedRefresh((prev) => ({
      episodeKey,
      count: prev.episodeKey === episodeKey ? prev.count + 1 : 1,
    }));
  };

  const getReportContext = (): ReportContext => {
    const item =
      chainEpisodeKeyRef.current === episodeKey ? chainRef.current[chainIdxRef.current] : undefined;
    return {
      slug: series?.slug ?? "",
      bookId: series?.bookId ?? "",
      episode: activeEpisodeNumber,
      serial: activeSerial,
      source: (item?.source ?? series?.source ?? "Unknown").slice(0, 100),
      host: item ? sourceHost(item.url).slice(0, 200) : "",
      via: item ? REPORT_VIA : "",
      status,
      position: item ? Math.floor(player.currentTime || 0) : 0,
    };
  };

  return {
    player,
    status,
    buffering,
    isRefreshing: forcedRefreshCount > 0,
    muted,
    rate,
    videoAspect,
    activeEpisodeNumber,
    activeSerial,
    episodeKey,
    togglePlay,
    toggleMute,
    setRate,
    seekTo,
    retry,
    onFirstFrameRender: () => firstFrameCallbackRef.current?.(),
    onPiPStart: () => {
      pipActiveRef.current = true;
    },
    onPiPStop: () => {
      pipActiveRef.current = false;
    },
    getReportContext,
  };
}
