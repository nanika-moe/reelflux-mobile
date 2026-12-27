export const API_URL = (process.env.EXPO_PUBLIC_API_URL ?? "https://mobile-api.nanika.moe").replace(
  /\/+$/,
  "",
);

export const SITE_URL = (process.env.EXPO_PUBLIC_SITE_URL ?? "https://reelflux.nanika.moe").replace(
  /\/+$/,
  "",
);

// DramaTip.io links are bound to the User-Agent that requested them.
export const VIEWER_UA =
  "Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36";

export const CATEGORIES: { id: string; label: string }[] = [
  { id: "all", label: "All Latest" },
  { id: "revenge", label: "Revenge" },
  { id: "romance", label: "Romance" },
  { id: "ceo-billionaire", label: "CEO & Billionaire" },
  { id: "rich-family", label: "Rich Family" },
  { id: "second-chance", label: "Second Chance" },
  { id: "strong-women", label: "Strong Women" },
  { id: "family-drama", label: "Family Drama" },
  { id: "hidden-identity", label: "Hidden Identity" },
  { id: "enemies-to-lovers", label: "Enemies to Lovers" },
  { id: "marriage-love", label: "Marriage & Love" },
  { id: "fantasy", label: "Fantasy" },
  { id: "historical", label: "Historical" },
];

export const DISCORD_INVITE = "https://discord.gg/R5xtRUZyK7";
