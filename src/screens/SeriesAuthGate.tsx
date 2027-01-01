import { Image } from "expo-image";
import { LinearGradient } from "expo-linear-gradient";
import { router } from "expo-router";
import { ArrowLeft } from "lucide-react-native";
import { type ReactElement, useState } from "react";
import { ScrollView, StyleSheet, View } from "react-native";
import { SafeAreaView } from "react-native-safe-area-context";
import { previewOf } from "@/lib/catalog";
import { resizedPosterUrl } from "@/lib/poster";
import { checkSession, signIn, useAuthBusy, useSession } from "@/lib/session";
import { GoogleSignInButton, SessionErrorBanner } from "@/ui/Brand";
import { Button } from "@/ui/Button";
import { Poster } from "@/ui/Poster";
import { colors, gutter, radius, radiusPill } from "@/ui/theme";
import { Txt } from "@/ui/Txt";

const DEFAULT_SIGN_IN_COPY =
  "Free Google sign-in — keeps your place across episodes and devices.";

export function SeriesAuthGate({
  slug,
  episode,
}: {
  slug: string;
  episode: number;
}): ReactElement {
  const session = useSession();
  const busy = useAuthBusy();
  const [error, setError] = useState<string | null>(null);
  const preview = previewOf(slug);
  const posterUrl = preview?.poster && preview.poster.startsWith("https://") ? preview.poster : "";
  const bgUri = posterUrl ? resizedPosterUrl(posterUrl, 360) : null;

  const handleSignIn = async () => {
    setError(null);
    try {
      await signIn();
    } catch (err) {
      setError(err instanceof Error ? err.message : "Could not sign in. Try again.");
    }
  };

  const handleBack = () => {
    if (router.canGoBack()) {
      router.back();
    } else {
      router.replace("/");
    }
  };

  return (
    <SafeAreaView style={styles.screen} edges={["top", "bottom", "left", "right"]}>
      {bgUri ? (
        <View style={styles.backdropArt} pointerEvents="none">
          <Image
            source={{ uri: bgUri }}
            style={StyleSheet.absoluteFill}
            contentFit="cover"
            blurRadius={36}
            cachePolicy="memory-disk"
            accessible={false}
          />
          <LinearGradient
            colors={["rgba(11,11,13,0.82)", "rgba(11,11,13,0.38)", "rgba(11,11,13,0.82)", colors.bg]}
            locations={[0, 0.28, 0.65, 1]}
            style={StyleSheet.absoluteFill}
          />
        </View>
      ) : null}

      <ScrollView
        contentContainerStyle={styles.scroll}
        keyboardShouldPersistTaps="handled"
        showsVerticalScrollIndicator={false}
      >
        {session.status === "error" ? (
          <SessionErrorBanner
            message={session.message}
            onRetry={() => void checkSession()}
            style={styles.banner}
          />
        ) : null}

        <View style={styles.card}>
          <View style={styles.body}>
            {posterUrl ? (
              <Poster
                url={posterUrl}
                title={preview?.title ?? "Series"}
                style={styles.poster}
              />
            ) : null}
            <View style={styles.metaRow}>
              <View style={styles.pill}>
                <Txt style={styles.pillText} maxFontSizeMultiplier={1.3}>
                  SERIES
                </Txt>
              </View>
              {preview && preview.episodesCount > 0 ? (
                <Txt style={styles.meta}>{preview.episodesCount} episodes</Txt>
              ) : null}
              {episode > 1 ? <Txt style={styles.meta}>Episode {episode}</Txt> : null}
            </View>
            <Txt style={styles.title} accessibilityRole="header">
              {preview?.title ? `Sign in to watch ${preview.title}` : "Sign in to watch"}
            </Txt>
            <Txt style={styles.copy}>{DEFAULT_SIGN_IN_COPY}</Txt>
            {error ? (
              <Txt style={styles.error} accessibilityRole="alert">
                {error}
              </Txt>
            ) : null}
            <View style={styles.actions}>
              <GoogleSignInButton
                busy={busy === "signin"}
                disabled={busy !== null}
                onPress={() => void handleSignIn()}
                style={styles.fullWidth}
              />
              <Button
                label="Back to browse"
                onPress={handleBack}
                icon={<ArrowLeft size={16} color={colors.ink} />}
                style={styles.fullWidth}
              />
            </View>
          </View>
        </View>
      </ScrollView>
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  screen: {
    flex: 1,
    backgroundColor: colors.bg,
  },
  backdropArt: {
    position: "absolute",
    top: 0,
    left: 0,
    right: 0,
    height: 460,
    opacity: 0.65,
  },
  scroll: {
    flexGrow: 1,
    justifyContent: "center",
    padding: gutter,
  },
  banner: {
    marginBottom: 16,
    width: "100%",
    maxWidth: 520,
    alignSelf: "center",
  },
  card: {
    width: "100%",
    maxWidth: 520,
    alignSelf: "center",
    overflow: "hidden",
    borderRadius: 24,
    borderWidth: 1,
    borderColor: colors.lineStrong,
    backgroundColor: "rgba(23, 23, 26, 0.88)",
  },
  body: {
    padding: 24,
    alignItems: "center",
  },
  poster: {
    width: 134,
    aspectRatio: 2 / 3,
    borderRadius: radius,
    borderWidth: 1,
    borderColor: colors.lineStrong,
    marginBottom: 20,
  },
  metaRow: {
    flexDirection: "row",
    flexWrap: "wrap",
    alignItems: "center",
    justifyContent: "center",
    gap: 10,
    marginBottom: 12,
  },
  pill: {
    paddingHorizontal: 11,
    paddingVertical: 4,
    borderRadius: radiusPill,
    borderWidth: 1,
    borderColor: colors.lineStrong,
    backgroundColor: "rgba(255, 255, 255, 0.08)",
  },
  pillText: {
    fontSize: 11,
    fontWeight: "800",
    letterSpacing: 1.1,
    color: colors.accent,
  },
  meta: {
    fontSize: 13,
    fontWeight: "600",
    color: colors.dim,
  },
  title: {
    fontSize: 25,
    fontWeight: "800",
    lineHeight: 30,
    letterSpacing: -0.8,
    color: colors.ink,
    textAlign: "center",
  },
  copy: {
    marginTop: 10,
    fontSize: 14,
    fontWeight: "500",
    lineHeight: 21,
    color: colors.dim,
    textAlign: "center",
    maxWidth: 360,
  },
  error: {
    marginTop: 12,
    fontSize: 13,
    color: colors.danger,
    textAlign: "center",
  },
  actions: {
    width: "100%",
    gap: 10,
    marginTop: 22,
  },
  fullWidth: {
    width: "100%",
  },
});
