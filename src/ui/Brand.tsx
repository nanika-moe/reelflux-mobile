import { Image } from "expo-image";
import { CircleAlert, RefreshCw } from "lucide-react-native";
import type { ReactElement } from "react";
import {
  ActivityIndicator,
  Pressable,
  type StyleProp,
  StyleSheet,
  View,
  type ViewStyle,
} from "react-native";
import Svg, { Line, Path, Rect } from "react-native-svg";
import { colors, radiusPill } from "./theme";
import { Txt } from "./Txt";

const GOOGLE_G = require("../../assets/google-g.png");

const DISCORD_LOGO_PATH =
  "M20.317 4.37a19.79 19.79 0 0 0-4.885-1.515.074.074 0 0 0-.079.037c-.21.375-.444.864-.608 1.25a18.27 18.27 0 0 0-5.487 0 12.64 12.64 0 0 0-.617-1.25.077.077 0 0 0-.079-.037A19.74 19.74 0 0 0 3.677 4.37a.07.07 0 0 0-.032.027C.533 9.046-.32 13.58.099 18.057a.082.082 0 0 0 .031.057 19.9 19.9 0 0 0 5.993 3.03.078.078 0 0 0 .084-.028c.462-.63.874-1.295 1.226-1.994a.076.076 0 0 0-.041-.106 13.1 13.1 0 0 1-1.872-.892.077.077 0 0 1-.008-.128c.126-.094.252-.192.372-.291a.074.074 0 0 1 .077-.01c3.928 1.793 8.18 1.793 12.062 0a.074.074 0 0 1 .078.01c.12.098.246.198.373.292a.077.077 0 0 1-.006.127 12.3 12.3 0 0 1-1.873.892.077.077 0 0 0-.041.107c.36.698.772 1.362 1.225 1.993a.076.076 0 0 0 .084.028 19.84 19.84 0 0 0 6.002-3.03.077.077 0 0 0 .032-.054c.5-5.177-.838-9.674-3.549-13.66a.061.061 0 0 0-.031-.03zM8.02 15.33c-1.183 0-2.157-1.085-2.157-2.419 0-1.333.956-2.419 2.157-2.419 1.21 0 2.176 1.096 2.157 2.42 0 1.333-.956 2.418-2.157 2.418zm7.975 0c-1.183 0-2.157-1.085-2.157-2.419 0-1.333.955-2.419 2.157-2.419 1.21 0 2.176 1.096 2.157 2.42 0 1.333-.946 2.418-2.157 2.418z";

/** Vertical cinema-reel play emblem for Reelflux. */
export function BrandMark({
  size = 28,
  color = colors.accent,
}: {
  size?: number;
  color?: string;
}): ReactElement {
  return (
    <Svg width={size} height={size} viewBox="0 0 64 64" fill="none" accessible={false}>
      <Rect
        x="13"
        y="6"
        width="38"
        height="52"
        rx="10"
        stroke={color}
        strokeWidth="3.6"
        strokeLinecap="round"
        strokeLinejoin="round"
      />
      <Line x1="6" y1="18" x2="13" y2="18" stroke={color} strokeWidth="3.6" strokeLinecap="round" />
      <Line x1="6" y1="32" x2="13" y2="32" stroke={color} strokeWidth="3.6" strokeLinecap="round" />
      <Line x1="6" y1="46" x2="13" y2="46" stroke={color} strokeWidth="3.6" strokeLinecap="round" />
      <Line x1="51" y1="18" x2="58" y2="18" stroke={color} strokeWidth="3.6" strokeLinecap="round" />
      <Line x1="51" y1="32" x2="58" y2="32" stroke={color} strokeWidth="3.6" strokeLinecap="round" />
      <Line x1="51" y1="46" x2="58" y2="46" stroke={color} strokeWidth="3.6" strokeLinecap="round" />
      <Path d="M27 22.5v19l15.5-9.5L27 22.5Z" fill={color} />
    </Svg>
  );
}

export function DiscordIcon({ size = 18, color = "#ffffff" }: { size?: number; color?: string }): ReactElement {
  return (
    <Svg width={size} height={size} viewBox="0 0 24 24" accessible={false}>
      <Path d={DISCORD_LOGO_PATH} fill={color} />
    </Svg>
  );
}

export function GoogleSignInButton({
  busy = false,
  disabled = false,
  onPress,
  style,
}: {
  busy?: boolean;
  disabled?: boolean;
  onPress: () => void;
  style?: StyleProp<ViewStyle>;
}): ReactElement {
  const inactive = busy || disabled;
  return (
    <Pressable
      onPress={onPress}
      disabled={inactive}
      accessibilityRole="button"
      accessibilityLabel={busy ? "Signing in" : "Continue with Google"}
      accessibilityState={{ busy, disabled: inactive }}
      android_ripple={{ color: "rgba(0,0,0,0.12)", foreground: true }}
      style={({ pressed }) => [
        styles.googleBtn,
        pressed && !inactive && styles.googleBtnPressed,
        inactive && styles.googleBtnDisabled,
        style,
      ]}
    >
      {busy ? (
        <ActivityIndicator size="small" color="#141417" />
      ) : (
        <Image source={GOOGLE_G} style={styles.googleMark} contentFit="contain" accessible={false} />
      )}
      <Txt style={styles.googleLabel} numberOfLines={1} maxFontSizeMultiplier={1.4}>
        {busy ? "Signing in…" : "Continue with Google"}
      </Txt>
    </Pressable>
  );
}

export function SessionErrorBanner({
  message,
  onRetry,
  style,
}: {
  message: string;
  onRetry: () => void;
  style?: StyleProp<ViewStyle>;
}): ReactElement {
  const detail = message.trim().replace(/^could(?:n['’]t| not) verify your session\.?\s*/i, "");
  return (
    <View style={[styles.banner, style]} accessibilityRole="alert">
      <View style={styles.bannerMain}>
        <CircleAlert size={20} color={colors.danger} />
        <View style={styles.bannerCopy}>
          <Txt style={styles.bannerTitle}>Couldn’t verify your session.</Txt>
          {detail ? <Txt style={styles.bannerDetail}>{detail}</Txt> : null}
        </View>
      </View>
      <Pressable
        onPress={onRetry}
        accessibilityRole="button"
        accessibilityLabel="Retry session check"
        style={({ pressed }) => [styles.retryBtn, pressed && styles.retryBtnPressed]}
      >
        <RefreshCw size={14} color={colors.onAccent} />
        <Txt style={styles.retryLabel} maxFontSizeMultiplier={1.3}>
          Retry
        </Txt>
      </Pressable>
    </View>
  );
}

const styles = StyleSheet.create({
  googleBtn: {
    minHeight: 49,
    paddingHorizontal: 22,
    paddingVertical: 12,
    borderRadius: radiusPill,
    backgroundColor: "#faf8f5",
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "center",
    gap: 10,
    overflow: "hidden",
  },
  googleBtnPressed: {
    backgroundColor: "#ece8e1",
  },
  googleBtnDisabled: {
    opacity: 0.6,
  },
  googleMark: {
    width: 18,
    height: 18,
  },
  googleLabel: {
    color: "#141417",
    fontSize: 14,
    fontWeight: "700",
    flexShrink: 1,
  },
  banner: {
    flexDirection: "row",
    flexWrap: "wrap",
    alignItems: "center",
    justifyContent: "space-between",
    gap: 12,
    paddingVertical: 14,
    paddingHorizontal: 16,
    borderRadius: 16,
    borderWidth: 1,
    borderColor: colors.dangerBorder,
    backgroundColor: colors.dangerSoft,
  },
  bannerMain: {
    flexDirection: "row",
    alignItems: "center",
    gap: 12,
    flex: 1,
    minWidth: 180,
  },
  bannerCopy: {
    flex: 1,
    minWidth: 0,
  },
  bannerTitle: {
    fontSize: 14,
    fontWeight: "700",
    color: colors.ink,
  },
  bannerDetail: {
    marginTop: 2,
    fontSize: 13,
    color: colors.dim,
    lineHeight: 18,
  },
  retryBtn: {
    minHeight: 40,
    paddingHorizontal: 16,
    borderRadius: radiusPill,
    backgroundColor: colors.accent,
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "center",
    gap: 6,
  },
  retryBtnPressed: {
    backgroundColor: colors.accentHover,
  },
  retryLabel: {
    color: colors.onAccent,
    fontSize: 13,
    fontWeight: "700",
  },
});
