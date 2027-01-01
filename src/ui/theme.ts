import { Platform } from "react-native";

/** The Afterlight design tokens of reelflux/pages/base.css. */
export const colors = {
  bg: "#0b0b0d",
  surf: "#17171a",
  raised: "#212125",
  line: "rgba(255, 255, 255, 0.09)",
  lineStrong: "rgba(255, 255, 255, 0.18)",
  ink: "#faf8f5",
  dim: "#aeaab0",
  quiet: "#88848c",
  accent: "#ff8f33",
  accentHover: "#ffa352",
  accentSoft: "rgba(255, 143, 51, 0.16)",
  onAccent: "#1d0e02",
  star: "#ffbf47",
  done: "#4fd787",
  danger: "#ff6b62",
  dangerSoft: "rgba(255, 107, 98, 0.12)",
  dangerBorder: "rgba(255, 107, 98, 0.4)",
  glass: "rgba(40, 39, 43, 0.78)",
  glassPressed: "rgba(68, 66, 72, 0.88)",
  tabbar: "rgba(15, 14, 17, 0.96)",
  scrim: "rgba(20, 19, 22, 0.88)",
  // Aliases for existing references.
  bg2: "#17171a",
  bg3: "#17171a",
  border: "rgba(255, 255, 255, 0.09)",
  borderHover: "rgba(255, 255, 255, 0.18)",
  borderActive: "rgba(255, 255, 255, 0.28)",
  text: "#faf8f5",
  text2: "#aeaab0",
  text3: "#88848c",
} as const;

export const radius = 15;
export const radiusSm = 11;
export const radiusLg = 20;
export const radiusPill = 999;
export const gutter = 16;
export const mono = Platform.select({ ios: "Menlo", default: "monospace" });
