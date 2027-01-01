import type { ReactElement } from "react";
import Svg, { Circle, Defs, G, LinearGradient, Path, Rect, Stop } from "react-native-svg";

/** The home shortcut icons. Each shares the Reelflux frame and warm gold gradient. */
export type TileIconName = "surprise" | "revenge" | "romance" | "ceo" | "hidden" | "diary";

const DARK = "#17171a";

function renderIcon(name: TileIconName, gold: string): ReactElement {
  switch (name) {
    case "surprise":
      return (
        <>
          <G stroke={gold} strokeWidth={4}>
            <Rect x={16} y={12} width={32} height={40} rx={8} />
            <Path d="M27 24v16l13-8-13-8Z" fill={gold} stroke="none" />
          </G>
          <Circle cx={52} cy={14} r={5} fill="#faf8f5" stroke={DARK} strokeWidth={3} />
        </>
      );
    case "revenge":
      return (
        <>
          <Path
            fill={gold}
            d="M34 3c2 9-3 13-8 18-1-3-1-5-3-7-1 7-11 13-11 27 0 12 9 21 20 21s20-9 20-21c0-8-4-13-7-18-1 3-2 5-5 7 2-10-1-20-6-27z"
          />
          <Path d="M27 33v16l13-8-13-8Z" fill={DARK} />
        </>
      );
    case "romance":
      return (
        <>
          <Path
            fill={gold}
            d="M32 56C18 46 8 36 8 23.5 8 15 14.5 9 22.5 9c4.5 0 8 2.2 9.5 5.4C33.5 11.2 37 9 41.5 9 49.5 9 56 15 56 23.5 56 36 46 46 32 56Z"
          />
          <Path d="M28 24v14l11-7-11-7Z" fill="#faf8f5" />
        </>
      );
    case "ceo":
      return (
        <>
          <Path fill={gold} d="M10 46 6 20l14 10 12-18 12 18 14-10-4 26H10Z" />
          <Rect x={10} y={50} width={44} height={6} rx={3} fill="#faf8f5" />
        </>
      );
    case "hidden":
      return (
        <>
          <Path
            stroke={gold}
            strokeWidth={4.5}
            d="M6 32c6-12 16-18 26-18s20 6 26 18c-6 12-16 18-26 18S12 44 6 32Z"
          />
          <Circle cx={32} cy={32} r={10} fill={gold} />
          <Circle cx={32} cy={32} r={4.5} fill={DARK} />
          <Circle cx={35} cy={29} r={2} fill="#faf8f5" />
        </>
      );
    case "diary":
      return (
        <>
          <G stroke={gold} strokeWidth={4}>
            <Rect x={20} y={8} width={24} height={30} rx={6} />
            <Path d="M29 17v12l9-6-9-6Z" fill={gold} stroke="none" />
          </G>
          <Path
            fill="#faf8f5"
            d="M4 38c10-2 20-1 26 4v18c-6-5-16-6-26-4zM60 38c-10-2-20-1-26 4v18c6-5 16-6 26-4z"
          />
        </>
      );
  }
}

export function TileIcon({
  name,
  size = 30,
}: {
  name: TileIconName;
  size?: number;
}): ReactElement {
  const gradientId = `tile-gold-${name}`;
  return (
    <Svg
      width={size}
      height={size}
      viewBox="0 0 64 64"
      fill="none"
      strokeLinecap="round"
      strokeLinejoin="round"
      accessible={false}
    >
      <Defs>
        <LinearGradient
          id={gradientId}
          gradientUnits="userSpaceOnUse"
          x1="14"
          y1="4"
          x2="50"
          y2="60"
        >
          <Stop offset="0" stopColor="#ffc56b" />
          <Stop offset="1" stopColor="#ff7a1a" />
        </LinearGradient>
      </Defs>
      {renderIcon(name, `url(#${gradientId})`)}
    </Svg>
  );
}
