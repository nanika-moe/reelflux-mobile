import { Image } from "expo-image";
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
import { colors, gutter, mono, radius } from "@/ui/theme";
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
          {bgUri ? (
            <Image
              source={{ uri: bgUri }}
              style={StyleSheet.absoluteFill}
              contentFit="cover"
              blurRadius={28}
              cachePolicy="memory-disk"
              accessible={false}
            />
          ) : null}
          <View style={[StyleSheet.absoluteFill, styles.shade]} />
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
                  Series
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
                icon={<ArrowLeft size={16} color={colors.text2} />}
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
    borderRadius: radius * 2,
    borderWidth: 1,
    borderColor: colors.borderHover,
    backgroundColor: colors.bg2,
  },
  shade: {
    backgroundColor: "rgba(10, 10, 10, 0.78)",
  },
  body: {
    padding: 20,
    alignItems: "center",
  },
  poster: {
    width: 128,
    aspectRatio: 2 / 3,
    borderRadius: radius,
    borderWidth: 1,
    borderColor: colors.borderHover,
    marginBottom: 18,
  },
  metaRow: {
    flexDirection: "row",
    flexWrap: "wrap",
    alignItems: "center",
    justifyContent: "center",
    gap: 10,
    marginBottom: 10,
  },
  pill: {
    paddingHorizontal: 6,
    paddingVertical: 2,
    borderRadius: radius,
    borderWidth: 1,
    borderColor: colors.borderHover,
    backgroundColor: colors.raised,
  },
  pillText: {
    fontFamily: mono,
    fontSize: 10,
    letterSpacing: 0.6,
    textTransform: "uppercase",
    color: colors.accent,
  },
  meta: {
    fontSize: 12,
    color: colors.text2,
  },
  title: {
    fontSize: 22,
    fontWeight: "600",
    lineHeight: 28,
    letterSpacing: -0.4,
    color: colors.text,
    textAlign: "center",
  },
  copy: {
    marginTop: 8,
    fontSize: 14,
    lineHeight: 21,
    color: colors.text2,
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
    marginTop: 20,
  },
  fullWidth: {
    width: "100%",
  },
});
