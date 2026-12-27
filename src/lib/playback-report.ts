import { apiFetch } from "./api";

export type PlaybackAttempt = { host: string; via: string; error: string };

export type PlaybackFailure = {
  slug: string;
  bookId: string;
  episode: number;
  serial: number;
  source: string;
  stage: "chain" | "no-sources" | "episode-api";
  refreshed: boolean;
  attempts: PlaybackAttempt[];
};

export function reportPlaybackFailure(failure: PlaybackFailure): void {
  void apiFetch("/api/playback-failure", {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify(failure),
    timeoutMs: 10_000,
  }).catch(() => {
    // Reporting must never break the player.
  });
}

export const REPORT_REASONS = ["wrong-video", "stops", "audio-subtitles", "other"] as const;

export type ReportReason = (typeof REPORT_REASONS)[number];

export const REPORT_REASON_LABELS: Record<ReportReason, string> = {
  "wrong-video": "Wrong show or episode",
  stops: "Stops or does not play",
  "audio-subtitles": "No sound or wrong subtitles",
  other: "Other",
};

export const REPORT_NOTE_MAX = 300;

export type PlaybackReport = {
  slug: string;
  bookId: string;
  episode: number;
  serial: number;
  reason: ReportReason;
  note: string;
  source: string;
  host: string;
  via: string;
  status: string;
  position: number;
};

export type ReportResult = "sent" | "limited" | "failed";

export async function sendPlaybackReport(report: PlaybackReport): Promise<ReportResult> {
  try {
    const res = await apiFetch("/api/playback-report", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify(report),
      timeoutMs: 10_000,
    });
    if (res.ok) return "sent";
    return res.status === 429 ? "limited" : "failed";
  } catch {
    return "failed";
  }
}
