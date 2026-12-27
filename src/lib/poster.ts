const RESIZER = "https://wsrv.nl/";

// Hosts whose bot check refuses wsrv.nl and direct requests alike.
const UNREACHABLE_POSTER_HOSTS = ["res.chartdrama.com"];

// Upstream covers run from 200 KB to 2.5 MB; wsrv.nl resizes and caches them as small WebP.
export function resizedPosterUrl(url: string, width: number, format = "webp"): string {
  return `${RESIZER}?url=${encodeURIComponent(url)}&w=${encodeURIComponent(String(width))}&output=${encodeURIComponent(format)}&q=75&we=`;
}

function extractHost(url: string): string | null {
  const match = /^https?:\/\/([^/?#:]+)(?::\d+)?(?:[/?#]|$)/i.exec(url);
  return match ? match[1].toLowerCase() : null;
}

function extractQueryParam(url: string, name: string): string | null {
  const hashIdx = url.indexOf("#");
  const withoutHash = hashIdx >= 0 ? url.slice(0, hashIdx) : url;
  const qIdx = withoutHash.indexOf("?");
  if (qIdx < 0) return null;
  const query = withoutHash.slice(qIdx + 1);
  for (const part of query.split("&")) {
    if (!part) continue;
    const eqIdx = part.indexOf("=");
    const key = eqIdx >= 0 ? part.slice(0, eqIdx) : part;
    if (key !== name) continue;
    const val = eqIdx >= 0 ? part.slice(eqIdx + 1) : "";
    try {
      return decodeURIComponent(val);
    } catch {
      return val;
    }
  }
  return null;
}

// Signed covers (TikTok's `x-expires`) fail everywhere once the signature has expired.
function isUnreachablePoster(url: string, now: number): boolean {
  const host = extractHost(url);
  if (!host) return false;
  if (UNREACHABLE_POSTER_HOSTS.includes(host)) return true;
  const rawExpires = extractQueryParam(url, "x-expires");
  const expiresAt = rawExpires !== null ? Number(rawExpires) : 0;
  return Number.isFinite(expiresAt) && expiresAt > 0 && expiresAt * 1000 < now;
}

// Tried in order until one loads. Hosts that block data-centre IPs only work as the original URL.
// Unreachable covers keep only the wsrv.nl try, which can still answer from its cache.
export function posterSources(url: string, width: number, now = Date.now()): string[] {
  if (!url.startsWith("https://")) return [];
  if (isUnreachablePoster(url, now)) return [resizedPosterUrl(url, width)];
  return [resizedPosterUrl(url, width), url];
}
