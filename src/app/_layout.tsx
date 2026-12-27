import "expo-sqlite/localStorage/install";
import { DarkTheme, Stack, ThemeProvider } from "expo-router";
import * as SplashScreen from "expo-splash-screen";
import { StatusBar } from "expo-status-bar";
import { type ReactElement, useEffect, useRef } from "react";
import { AppState } from "react-native";
import { GestureHandlerRootView } from "react-native-gesture-handler";
import { SafeAreaProvider } from "react-native-safe-area-context";
import { flushHistory, startHistorySync, syncHistoryNow } from "@/lib/history-store";
import { checkSession } from "@/lib/session";
import { AuthPromptProvider } from "@/screens/auth-prompt";
import { colors } from "@/ui/theme";

void SplashScreen.preventAutoHideAsync();

const SPLASH_TIMEOUT_MS = 2000;

const theme = {
  ...DarkTheme,
  colors: {
    ...DarkTheme.colors,
    primary: colors.accent,
    background: colors.bg,
    card: colors.bg,
    text: colors.text,
    border: colors.border,
  },
};

export default function RootLayout(): ReactElement {
  const splashHiddenRef = useRef(false);

  useEffect(() => {
    const hideSplash = () => {
      if (splashHiddenRef.current) return;
      splashHiddenRef.current = true;
      void SplashScreen.hideAsync();
    };

    const timer = setTimeout(hideSplash, SPLASH_TIMEOUT_MS);
    void checkSession()
      .catch(() => {})
      .finally(() => {
        clearTimeout(timer);
        hideSplash();
      });

    const stopSync = startHistorySync();

    const subscription = AppState.addEventListener("change", (nextState) => {
      if (nextState === "active") {
        void syncHistoryNow().catch(() => {});
      } else if (nextState === "background" || nextState === "inactive") {
        flushHistory();
      }
    });

    return () => {
      clearTimeout(timer);
      stopSync();
      subscription.remove();
    };
  }, []);

  return (
    <GestureHandlerRootView style={{ flex: 1, backgroundColor: colors.bg }}>
      <SafeAreaProvider>
        <ThemeProvider value={theme}>
          <AuthPromptProvider>
            <Stack
              screenOptions={{
                headerShown: false,
                contentStyle: { backgroundColor: colors.bg },
              }}
            >
              <Stack.Screen name="(tabs)" />
              <Stack.Screen
                name="series/[slug]"
                options={{ animation: "slide_from_right" }}
              />
              <Stack.Screen
                name="series/[slug]/[episode]"
                options={{ animation: "none" }}
              />
              <Stack.Screen
                name="auth/callback"
                options={{ animation: "fade" }}
              />
            </Stack>
            <StatusBar style="light" />
          </AuthPromptProvider>
        </ThemeProvider>
      </SafeAreaProvider>
    </GestureHandlerRootView>
  );
}
