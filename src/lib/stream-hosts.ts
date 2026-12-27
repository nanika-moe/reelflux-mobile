/** Master keys of encrypted DramaBox files by host, from `/api/dramabox-keys`. */
export type DramaboxKeys = Record<string, string>;

export function hostMatches(url: string, targetHost: string): boolean {
  try {
    const host = new URL(url).hostname.toLowerCase();
    return host === targetHost || host.endsWith(`.${targetHost}`);
  } catch {
    return false;
  }
}

export function dramaboxKeyFor(keys: DramaboxKeys, url: string): string | null {
  return Object.entries(keys).find(([host]) => hostMatches(url, host))?.[1] ?? null;
}
