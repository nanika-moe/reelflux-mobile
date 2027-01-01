import { CircleAlert, RefreshCw } from "lucide-react-native";
import { type ReactElement, type ReactNode, useEffect } from "react";
import { type StyleProp, StyleSheet, View, type ViewStyle } from "react-native";
import Animated, {
  Easing,
  useAnimatedStyle,
  useReducedMotion,
  useSharedValue,
  withRepeat,
  withTiming,
} from "react-native-reanimated";
import { Button } from "./Button";
import { colors, radius, radiusLg } from "./theme";
import { Txt } from "./Txt";

export function ErrorState({
  title,
  message,
  onRetry,
  style,
}: {
  title: string;
  message?: string;
  onRetry?: () => void;
  style?: StyleProp<ViewStyle>;
}): ReactElement {
  return (
    <View style={[styles.card, style]} accessibilityRole="alert">
      <View style={styles.iconWrap}>
        <CircleAlert size={28} color={colors.danger} />
      </View>
      <Txt style={styles.title}>{title}</Txt>
      {message ? <Txt style={styles.message}>{message}</Txt> : null}
      {onRetry ? (
        <Button
          label="Try again"
          size="sm"
          onPress={onRetry}
          icon={<RefreshCw size={15} color={colors.ink} />}
          style={styles.action}
        />
      ) : null}
    </View>
  );
}

export function EmptyState({
  title,
  message,
  icon,
  action,
  style,
}: {
  title: string;
  message?: string;
  icon?: ReactNode;
  action?: ReactNode;
  style?: StyleProp<ViewStyle>;
}): ReactElement {
  return (
    <View style={[styles.card, style]}>
      {icon ? <View style={styles.iconWrap}>{icon}</View> : null}
      <Txt style={styles.title}>{title}</Txt>
      {message ? <Txt style={styles.message}>{message}</Txt> : null}
      {action ? <View style={styles.action}>{action}</View> : null}
    </View>
  );
}

export function Skeleton({ style }: { style?: StyleProp<ViewStyle> }): ReactElement {
  const reduced = useReducedMotion();
  const opacity = useSharedValue(0.55);

  useEffect(() => {
    if (reduced) {
      opacity.set(0.65);
      return;
    }
    opacity.set(
      withRepeat(
        withTiming(1, { duration: 800, easing: Easing.inOut(Easing.ease) }),
        -1,
        true,
      ),
    );
  }, [opacity, reduced]);

  const animatedStyle = useAnimatedStyle(() => ({ opacity: opacity.get() }));

  return (
    <Animated.View
      accessible={false}
      importantForAccessibility="no-hide-descendants"
      style={[styles.skeleton, style, animatedStyle]}
    />
  );
}

const styles = StyleSheet.create({
  card: {
    paddingVertical: 40,
    paddingHorizontal: 22,
    borderRadius: radiusLg + 2,
    borderWidth: 1,
    borderColor: colors.line,
    backgroundColor: colors.surf,
    alignItems: "center",
    justifyContent: "center",
  },
  iconWrap: {
    marginBottom: 12,
  },
  title: {
    fontSize: 18,
    fontWeight: "800",
    letterSpacing: -0.45,
    color: colors.ink,
    textAlign: "center",
    lineHeight: 23,
  },
  message: {
    marginTop: 6,
    fontSize: 13,
    fontWeight: "500",
    color: colors.dim,
    textAlign: "center",
    lineHeight: 20,
    maxWidth: 320,
  },
  action: {
    marginTop: 18,
  },
  skeleton: {
    backgroundColor: colors.raised,
    borderRadius: radius,
  },
});
