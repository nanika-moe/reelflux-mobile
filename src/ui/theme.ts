import { Platform } from "react-native";

/** The Flux design tokens of reelflux/pages/app.css. */
export const colors = {
  accent: "#f6821f",
  bg: "#0a0a0a",
  bg2: "#0f0f0f",
  bg3: "#111111",
  raised: "#151515",
  border: "#1f1f1f",
  borderHover: "#2a2a2a",
  borderActive: "#3a3a3a",
  text: "#ffffff",
  text2: "#a1a1aa",
  // Lighter than the website's #71717a, which has too little contrast for small text.
  text3: "#8b8b94",
  danger: "#f87171",
} as const;

export const radius = 4;
export const gutter = 16;
export const mono = Platform.select({ ios: "Menlo", default: "monospace" });
