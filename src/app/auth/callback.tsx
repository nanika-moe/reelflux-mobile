import { router, useLocalSearchParams } from "expo-router";
import { type ReactElement, useEffect, useRef, useState } from "react";
import { ActivityIndicator, StyleSheet, View } from "react-native";
import { SafeAreaView } from "react-native-safe-area-context";
import { completeSignIn, isAuthBusy } from "@/lib/session";
import { takePendingSignInTarget } from "@/screens/auth-prompt";
import { firstParam } from "@/screens/grid";
import { Button } from "@/ui/Button";
import { ErrorState } from "@/ui/States";
import { colors, gutter } from "@/ui/theme";
import { Txt } from "@/ui/Txt";

export default function AuthCallbackRoute(): ReactElement {
  const params = useLocalSearchParams<{
    ott?: string | string[];
    error?: string | string[];
  }>();
  const ott = firstParam(params.ott);
  const errorParam = firstParam(params.error);

  const startedRef = useRef(false);
  const [failed, setFailed] = useState<string | null>(null);

  useEffect(() => {
    if (startedRef.current) return;
    startedRef.current = true;

    // Android also delivers the callback to signIn(), which then opens the wanted series itself.
    if (isAuthBusy() === "signin" && router.canGoBack()) {
      router.back();
      return;
    }

    void completeSignIn({ ott, error: errorParam })
      .then((outcome) => {
        const target = outcome === "ok" ? takePendingSignInTarget() : null;
        if (target) {
          router.replace({
            pathname: "/series/[slug]",
            params: { slug: target.slug, episode: String(target.episode) },
          });
        } else {
          router.replace("/");
        }
      })
      .catch((err) => {
        setFailed(err instanceof Error ? err.message : "Could not finish signing in.");
      });
  }, [ott, errorParam]);

  return (
    <SafeAreaView style={styles.screen} edges={["top", "bottom", "left", "right"]}>
      <View style={styles.center}>
        {failed ? (
          <>
            <ErrorState title="Sign-in failed." message={failed} />
            <Button
              label="Go home"
              variant="primary"
              onPress={() => router.replace("/")}
            />
          </>
        ) : (
          <>
            <ActivityIndicator size="large" color={colors.accent} />
            <Txt style={styles.label}>Signing you in…</Txt>
          </>
        )}
      </View>
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  screen: {
    flex: 1,
    backgroundColor: colors.bg,
  },
  center: {
    flex: 1,
    alignItems: "center",
    justifyContent: "center",
    paddingHorizontal: gutter,
    gap: 14,
  },
  label: {
    fontSize: 15,
    color: colors.text2,
  },
});
