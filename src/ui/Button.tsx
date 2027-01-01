import type { ReactElement } from "react";
import {
  ActivityIndicator,
  Pressable,
  type StyleProp,
  StyleSheet,
  View,
  type ViewStyle,
} from "react-native";
import { colors, radiusPill } from "./theme";
import { Txt } from "./Txt";

export function Button({
  label,
  onPress,
  variant = "plain",
  size = "md",
  icon,
  iconPosition = "left",
  disabled = false,
  busy = false,
  style,
}: {
  label: string;
  onPress: () => void;
  variant?: "primary" | "plain";
  size?: "md" | "sm";
  icon?: ReactElement;
  iconPosition?: "left" | "right";
  disabled?: boolean;
  busy?: boolean;
  style?: StyleProp<ViewStyle>;
}): ReactElement {
  const isPrimary = variant === "primary";
  const isSmall = size === "sm";
  const fg = isPrimary ? colors.onAccent : colors.ink;
  const inactive = disabled || busy;

  return (
    <Pressable
      onPress={onPress}
      disabled={inactive}
      accessibilityRole="button"
      accessibilityLabel={label}
      accessibilityState={{ disabled: inactive, busy }}
      android_ripple={{
        color: isPrimary ? "rgba(0,0,0,0.14)" : "rgba(255,255,255,0.12)",
        foreground: true,
      }}
      style={({ pressed }) => [
        styles.base,
        isSmall && styles.small,
        isPrimary ? styles.primary : styles.plain,
        pressed && !inactive && (isPrimary ? styles.primaryPressed : styles.plainPressed),
        disabled && !busy && styles.disabled,
        busy && styles.busy,
        style,
      ]}
    >
      {busy ? (
        <ActivityIndicator size="small" color={fg} />
      ) : (
        icon && iconPosition === "left" && <View style={styles.icon}>{icon}</View>
      )}
      <Txt
        style={[
          styles.label,
          isSmall && styles.smallLabel,
          isPrimary ? styles.primaryLabel : styles.plainLabel,
        ]}
        numberOfLines={1}
        maxFontSizeMultiplier={1.4}
      >
        {label}
      </Txt>
      {!busy && icon && iconPosition === "right" ? <View style={styles.icon}>{icon}</View> : null}
    </Pressable>
  );
}

const styles = StyleSheet.create({
  base: {
    minHeight: 48,
    paddingHorizontal: 22,
    paddingVertical: 12,
    borderRadius: radiusPill,
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "center",
    gap: 8,
    overflow: "hidden",
  },
  small: {
    minHeight: 40,
    paddingHorizontal: 16,
    paddingVertical: 8,
    gap: 6,
  },
  primary: {
    backgroundColor: colors.accent,
  },
  primaryPressed: {
    backgroundColor: colors.accentHover,
  },
  plain: {
    backgroundColor: colors.glass,
    borderWidth: 1,
    borderColor: colors.lineStrong,
  },
  plainPressed: {
    backgroundColor: colors.glassPressed,
  },
  disabled: {
    opacity: 0.38,
  },
  busy: {
    opacity: 0.72,
  },
  icon: {
    flexShrink: 0,
  },
  label: {
    fontSize: 14,
    fontWeight: "700",
    flexShrink: 1,
  },
  smallLabel: {
    fontSize: 13,
  },
  primaryLabel: {
    color: colors.onAccent,
  },
  plainLabel: {
    color: colors.ink,
  },
});
