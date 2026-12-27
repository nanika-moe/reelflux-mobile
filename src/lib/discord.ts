import "expo-sqlite/localStorage/install";

const STORAGE_KEY = "reelflux_discord_prompt";
const DAY_MS = 86_400_000;
const LATER_DAYS = 14;
const JOINED_DAYS = 400;

type Answer = "joined" | "later";
type StoredAnswer = { answer: Answer; until: number };

function store(): Storage | null {
  try {
    return typeof localStorage !== "undefined" ? localStorage : null;
  } catch {
    return null;
  }
}

export function shouldAskDiscord(now = Date.now()): boolean {
  const s = store();
  if (!s) return false;
  try {
    const raw = s.getItem(STORAGE_KEY);
    if (!raw) return true;
    const parsed = JSON.parse(raw) as Partial<StoredAnswer>;
    if (typeof parsed.until !== "number" || !Number.isFinite(parsed.until)) {
      return true;
    }
    return now >= parsed.until;
  } catch {
    return true;
  }
}

export function answerDiscord(a: Answer, now = Date.now()): void {
  const s = store();
  if (!s) return;
  const days = a === "joined" ? JOINED_DAYS : LATER_DAYS;
  const payload: StoredAnswer = { answer: a, until: now + days * DAY_MS };
  try {
    s.setItem(STORAGE_KEY, JSON.stringify(payload));
  } catch {
    // Best effort.
  }
}
