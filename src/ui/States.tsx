import { RefreshCw } from "lucide-react-native";
import { type ReactElement, useEffect } from "react";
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
import { colors, radius } from "./theme";
import { Txt } from "./Txt";

export function ErrorState({
  title,
  message,
  onRetry,
}: {
  title: string;
  message?: string;
  onRetry?: () => void;
}): ReactElement {
  return (
    <View style={styles.container} accessibilityRole="alert">
      <Txt style={styles.title}>{title}</Txt>
      {message ? <Txt style={styles.message}>{message}</Txt> : null}
      {onRetry ? (
        <Button
          label="Try again"
          onPress={onRetry}
          icon={<RefreshCw size={15} color={colors.text2} />}
          style={styles.action}
        />
      ) : null}
    </View>
  );
}

export function EmptyState({
  title,
  message,
}: {
  title: string;
  message?: string;
}): ReactElement {
  return (
    <View style={styles.container}>
      <Txt style={styles.title}>{title}</Txt>
      {message ? <Txt style={styles.message}>{message}</Txt> : null}
    </View>
  );
}

export function Skeleton({ style }: { style?: StyleProp<ViewStyle> }): ReactElement {
  const reduced = useReducedMotion();
  const opacity = useSharedValue(0.65);

  useEffect(() => {
    if (reduced) {
      opacity.set(0.65);
      return;
    }
    opacity.set(
      withRepeat(
        withTiming(1, { duration: 750, easing: Easing.inOut(Easing.ease) }),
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
  container: {
    paddingVertical: 48,
    paddingHorizontal: 24,
    alignItems: "center",
    justifyContent: "center",
  },
  title: {
    fontSize: 15,
    fontWeight: "500",
    color: colors.text2,
    textAlign: "center",
    lineHeight: 21,
  },
  message: {
    marginTop: 6,
    fontSize: 13,
    color: colors.text3,
    textAlign: "center",
    lineHeight: 19,
  },
  action: {
    marginTop: 18,
  },
  skeleton: {
    backgroundColor: colors.bg3,
    borderRadius: radius,
    borderWidth: 1,
    borderColor: colors.border,
  },
});
