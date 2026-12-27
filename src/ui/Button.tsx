import type { ReactElement } from "react";
import {
  ActivityIndicator,
  Pressable,
  type StyleProp,
  StyleSheet,
  View,
  type ViewStyle,
} from "react-native";
import { colors, radius } from "./theme";
import { Txt } from "./Txt";

export function Button({
  label,
  onPress,
  variant = "plain",
  icon,
  disabled = false,
  busy = false,
  style,
}: {
  label: string;
  onPress: () => void;
  variant?: "primary" | "plain";
  icon?: ReactElement;
  disabled?: boolean;
  busy?: boolean;
  style?: StyleProp<ViewStyle>;
}): ReactElement {
  const isPrimary = variant === "primary";
  const fg = isPrimary ? "#000000" : colors.text2;
  const inactive = disabled || busy;

  return (
    <Pressable
      onPress={onPress}
      disabled={inactive}
      accessibilityRole="button"
      accessibilityLabel={label}
      accessibilityState={{ disabled: inactive, busy }}
      android_ripple={{
        color: isPrimary ? "rgba(0,0,0,0.12)" : "rgba(255,255,255,0.1)",
        foreground: true,
      }}
      style={({ pressed }) => [
        styles.base,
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
        icon && <View style={styles.icon}>{icon}</View>
      )}
      <Txt
        style={[styles.label, isPrimary ? styles.primaryLabel : styles.plainLabel]}
        numberOfLines={1}
        maxFontSizeMultiplier={1.4}
      >
        {label}
      </Txt>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  base: {
    minHeight: 44,
    paddingHorizontal: 16,
    paddingVertical: 10,
    borderRadius: radius,
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "center",
    gap: 8,
    overflow: "hidden",
  },
  primary: {
    backgroundColor: "#ffffff",
    borderWidth: 1,
    borderColor: "#ffffff",
  },
  primaryPressed: {
    backgroundColor: "#e5e5e5",
    borderColor: "#e5e5e5",
  },
  plain: {
    backgroundColor: colors.raised,
    borderWidth: 1,
    borderColor: colors.borderHover,
  },
  plainPressed: {
    borderColor: colors.borderActive,
    backgroundColor: colors.bg3,
  },
  disabled: {
    opacity: 0.4,
  },
  busy: {
    opacity: 0.72,
  },
  icon: {
    flexShrink: 0,
  },
  label: {
    fontSize: 14,
    fontWeight: "500",
    flexShrink: 1,
  },
  primaryLabel: {
    color: "#000000",
  },
  plainLabel: {
    color: colors.text2,
  },
});
