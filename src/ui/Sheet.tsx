import { X } from "lucide-react-native";
import { type ReactElement, type ReactNode, useEffect, useState } from "react";
import {
  KeyboardAvoidingView,
  Modal,
  Platform,
  Pressable,
  ScrollView,
  StyleSheet,
  useWindowDimensions,
  View,
} from "react-native";
import {
  GestureDetector,
  GestureHandlerRootView,
  usePanGesture,
} from "react-native-gesture-handler";
import Animated, {
  Easing,
  Extrapolation,
  interpolate,
  useAnimatedStyle,
  useReducedMotion,
  useSharedValue,
  withTiming,
} from "react-native-reanimated";
import { useSafeAreaInsets } from "react-native-safe-area-context";
import { scheduleOnRN } from "react-native-worklets";
import { colors, gutter, radius } from "./theme";
import { Txt } from "./Txt";

const EASE_OUT = Easing.bezier(0.22, 1, 0.36, 1);

export function Sheet({
  open,
  onClose,
  title,
  children,
}: {
  open: boolean;
  onClose: () => void;
  title?: string;
  children: ReactNode;
}): ReactElement {
  const { height } = useWindowDimensions();
  const insets = useSafeAreaInsets();
  const reduced = useReducedMotion();
  const [rendered, setRendered] = useState(open);
  const y = useSharedValue(height);

  if (open && !rendered) {
    setRendered(true);
  }

  useEffect(() => {
    if (open) {
      y.set(withTiming(0, { duration: reduced ? 120 : 280, easing: EASE_OUT }));
      return;
    }
    if (!rendered) return;
    y.set(
      withTiming(height, { duration: reduced ? 100 : 200 }, (finished) => {
        if (finished) scheduleOnRN(setRendered, false);
      }),
    );
  }, [open, rendered, height, reduced, y]);

  const requestClose = () => {
    onClose();
  };

  const pan = usePanGesture({
    activeOffsetY: 6,
    onUpdate: (e) => {
      y.set(Math.max(0, e.translationY));
    },
    onDeactivate: (e) => {
      if (e.translationY > 80 || e.velocityY > 550) {
        scheduleOnRN(requestClose);
      } else {
        y.set(withTiming(0, { duration: reduced ? 100 : 220, easing: EASE_OUT }));
      }
    },
  });

  const sheetStyle = useAnimatedStyle(() => ({
    transform: [{ translateY: y.get() }],
  }));

  const backdropStyle = useAnimatedStyle(() => ({
    opacity: interpolate(y.get(), [0, Math.max(1, height * 0.6)], [1, 0], Extrapolation.CLAMP),
  }));

  if (!rendered) return <></>;

  return (
    <Modal
      visible={rendered}
      transparent
      statusBarTranslucent
      navigationBarTranslucent
      animationType="none"
      onRequestClose={requestClose}
    >
      <GestureHandlerRootView style={styles.fill}>
        <Animated.View style={[StyleSheet.absoluteFill, styles.backdrop, backdropStyle]}>
          <Pressable
            style={styles.fill}
            onPress={requestClose}
            accessibilityRole="button"
            accessibilityLabel="Dismiss"
          />
        </Animated.View>
        <KeyboardAvoidingView
          behavior={Platform.OS === "ios" ? "padding" : "height"}
          style={styles.alignBottom}
          pointerEvents="box-none"
        >
          <Animated.View
            accessibilityViewIsModal
            style={[
              styles.sheet,
              {
                maxHeight: Math.max(240, height - insets.top - 24),
              },
              sheetStyle,
            ]}
          >
            <GestureDetector gesture={pan}>
              <View style={styles.handleArea} collapsable={false}>
                <View style={styles.grip} />
                <View style={styles.headerRow}>
                  <View style={styles.titleWrap}>
                    {title ? (
                      <Txt
                        style={styles.title}
                        accessibilityRole="header"
                        numberOfLines={2}
                        maxFontSizeMultiplier={1.4}
                      >
                        {title}
                      </Txt>
                    ) : null}
                  </View>
                  <Pressable
                    onPress={requestClose}
                    accessibilityRole="button"
                    accessibilityLabel="Close"
                    hitSlop={4}
                    style={({ pressed }) => [styles.closeBtn, pressed && styles.closeBtnPressed]}
                  >
                    <X size={18} color={colors.text2} />
                  </Pressable>
                </View>
              </View>
            </GestureDetector>
            <ScrollView
              bounces={false}
              keyboardShouldPersistTaps="handled"
              contentContainerStyle={[
                styles.body,
                { paddingBottom: Math.max(16, insets.bottom + 12) },
              ]}
            >
              {children}
            </ScrollView>
          </Animated.View>
        </KeyboardAvoidingView>
      </GestureHandlerRootView>
    </Modal>
  );
}

const styles = StyleSheet.create({
  fill: {
    flex: 1,
  },
  backdrop: {
    backgroundColor: "rgba(0, 0, 0, 0.72)",
  },
  alignBottom: {
    flex: 1,
    justifyContent: "flex-end",
  },
  sheet: {
    width: "100%",
    maxWidth: 520,
    alignSelf: "center",
    backgroundColor: colors.bg2,
    borderTopLeftRadius: radius * 2,
    borderTopRightRadius: radius * 2,
    borderWidth: 1,
    borderBottomWidth: 0,
    borderColor: colors.borderHover,
    borderTopWidth: 2,
    borderTopColor: colors.accent,
    overflow: "hidden",
  },
  handleArea: {
    paddingTop: 12,
    paddingHorizontal: gutter,
    paddingBottom: 4,
  },
  grip: {
    alignSelf: "center",
    width: 36,
    height: 4,
    borderRadius: 2,
    backgroundColor: colors.borderActive,
    marginBottom: 8,
  },
  headerRow: {
    flexDirection: "row",
    alignItems: "center",
    gap: 8,
    minHeight: 44,
  },
  titleWrap: {
    flex: 1,
    minWidth: 0,
  },
  title: {
    fontSize: 17,
    fontWeight: "600",
    color: colors.text,
    lineHeight: 22,
  },
  closeBtn: {
    width: 44,
    height: 44,
    borderRadius: radius,
    alignItems: "center",
    justifyContent: "center",
    marginRight: -10,
  },
  closeBtnPressed: {
    backgroundColor: colors.raised,
  },
  body: {
    paddingHorizontal: gutter,
    paddingTop: 8,
  },
});
