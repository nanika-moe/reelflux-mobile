// The JSON shapes of the reelflux API. Keep them the same as reelflux/lib/dramatip.ts and
// reelflux/lib/history.ts.

export type SessionUser = { id: string; name: string; email: string; image: string | null };

export type CatalogCard = {
  slug: string;
  title: string;
  poster: string;
  episodesCount: number | null;
  rating: string | null;
  language: string | null;
};

export type SeriesInfo = {
  slug: string;
  bookId: string;
  title: string;
  poster: string;
  description: string;
  rating: string | null;
  genres: string[];
  source: string | null;
  /** The upstream serial of each episode. Episode N is at index N - 1. */
  episodes: number[];
  firstSerial: number;
};

/** What a card already knows about a series, to show while the series loads. */
export type SeriesPreview = { title: string; poster: string; episodesCount: number };

export type StreamChainItem = {
  /** `url` and `proxyUrl` are for browsers. The app plays only `rawUrl`, the upstream URL. */
  url: string;
  rawUrl: string;
  proxyUrl: string;
  /** "hls", "mp4", "dramapops-mp4", "dramabox-mp4", "goodshort" or another upstream name. */
  type: string;
  source: string;
};

export type EpisodeStreamResult = {
  url: string | null;
  rawUrl: string | null;
  proxyUrl: string | null;
  type: string | null;
  source: string | null;
  chain: StreamChainItem[];
  fetchedAt?: number;
};

export type WatchHistoryItem = {
  slug: string;
  title: string;
  poster: string;
  episodeNumber: number;
  episodesCount: number;
  watched?: number[];
  /** Playback position inside `episodeNumber`, in seconds. */
  resumeSeconds?: number;
  /** This device's clock. It only identifies a local version; the server never compares it. */
  updatedAt: number;
  /** Server time of the server copy this entry was last confirmed against. */
  serverAt?: number;
  /** True while the server holds this exact version. */
  synced?: boolean;
};

export type SyncedHistoryItem = Required<Omit<WatchHistoryItem, "serverAt" | "synced">> & {
  deleted: boolean;
};

export type ArchivedHistoryItem = Pick<
  SyncedHistoryItem,
  "slug" | "title" | "poster" | "episodeNumber" | "episodesCount"
> & { archivedAt: number; watched?: number[]; resumeSeconds?: number };
