import type { VideoPlayer } from "expo-video";
import { useEffect, useState } from "react";

export type PlayerTime = {
  time: number;
  duration: number;
  buffered: number;
  playing: boolean;
};

export function usePlayerTime(player: VideoPlayer): PlayerTime {
  const [state, setState] = useState<PlayerTime>({
    time: 0,
    duration: 0,
    buffered: 0,
    playing: false,
  });

  useEffect(() => {
    const sync = () => {
      const duration = Number.isFinite(player.duration) && player.duration > 0 ? player.duration : 0;
      const time = Number.isFinite(player.currentTime) && player.currentTime >= 0 ? player.currentTime : 0;
      const rawBuffered = player.bufferedPosition;
      const buffered =
        Number.isFinite(rawBuffered) && rawBuffered > 0 ? Math.max(time, rawBuffered) : time;
      setState({
        time,
        duration,
        buffered,
        playing: player.playing,
      });
    };
    sync();
    const subscriptions = [
      player.addListener("timeUpdate", sync),
      player.addListener("playingChange", sync),
      player.addListener("statusChange", sync),
      player.addListener("sourceLoad", sync),
    ];
    return () => {
      for (const subscription of subscriptions) subscription.remove();
    };
  }, [player]);

  return state;
}
