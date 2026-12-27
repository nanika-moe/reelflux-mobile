import { decodeBase64Flexible } from "./base64";

const STALE_MARGIN_MS = 120_000;

// Parses a query parameter without URL.searchParams, which varies across Hermes builds.
function getQueryParam(url: string, name: string): string | null {
  const hashIdx = url.indexOf("#");
  const withoutHash = hashIdx >= 0 ? url.slice(0, hashIdx) : url;
  const qIdx = withoutHash.indexOf("?");
  if (qIdx < 0) return null;
  const query = withoutHash.slice(qIdx + 1);
  const target = name.toLowerCase();
  for (const part of query.split("&")) {
    if (!part) continue;
    const eqIdx = part.indexOf("=");
    const key = eqIdx >= 0 ? part.slice(0, eqIdx) : part;
    if (key.toLowerCase() !== target) continue;
    const rawVal = eqIdx >= 0 ? part.slice(eqIdx + 1) : "";
    try {
      return decodeURIComponent(rawVal.replace(/\+/g, " "));
    } catch {
      return rawVal;
    }
  }
  return null;
}

// CloudFront custom-policy URLs (Vigloo) keep the expiry inside the base64 `Policy` JSON.
function cloudFrontPolicyExpiry(url: string): number | null {
  const policy = getQueryParam(url, "Policy");
  if (!policy) return null;
  // CloudFront replaces `+` -> `-`, `=` -> `_`, `/` -> `~`.
  const normalized = policy.replace(/-/g, "+").replace(/_/g, "=").replace(/~/g, "/");
  const json = decodeBase64Flexible(normalized);
  if (!json) return null;
  const epoch = /"AWS:EpochTime"\s*:\s*(\d{10})/.exec(json)?.[1];
  return epoch ? Number(epoch) : null;
}

// S3-style links hold the signing time and a lifetime in seconds.
function sigV4Expiry(url: string): number | null {
  const date = /[?&]X-Amz-Date=(\d{4})(\d\d)(\d\d)T(\d\d)(\d\d)(\d\d)Z/i.exec(url);
  const life = /[?&]X-Amz-Expires=(\d{1,7})(?:&|$)/i.exec(url);
  if (!date || !life) return null;
  const [y, mo, d, h, mi, s] = date.slice(1).map(Number);
  return Date.UTC(y, mo - 1, d, h, mi, s) / 1000 + Number(life[1]);
}

/** When a signed stream URL expires, in epoch seconds; null when the URL does not say. */
export function streamExpirySeconds(url: string): number | null {
  const hexTime = /[?&](?:wsTime|txTime)=([0-9a-f]{8})(?:&|$)/i.exec(url)?.[1];
  return (
    Number(url.match(/(?:exp|expires)=(\d{10})/i)?.[1]) ||
    Number(/[?&]auth_key=(\d{10})-/i.exec(url)?.[1]) ||
    cloudFrontPolicyExpiry(url) ||
    sigV4Expiry(url) ||
    (hexTime ? parseInt(hexTime, 16) : null)
  );
}

/**
 * Signed stream URLs carry an expiry token. Treat an entry as stale once the
 * token is close to expiry so the player re-fetches instead of playing a dead link.
 */
export function isEpisodeStreamStale(url: string | null | undefined, now = Date.now()): boolean {
  if (!url) return true;
  const expiry = streamExpirySeconds(url);
  if (!expiry) return false;
  return expiry * 1000 < now + STALE_MARGIN_MS;
}
