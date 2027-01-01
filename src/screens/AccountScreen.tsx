import Constants from "expo-constants";
import { Image } from "expo-image";
import * as WebBrowser from "expo-web-browser";
import { ExternalLink, LogOut } from "lucide-react-native";
import { type ReactElement, useState } from "react";
import {
  ActivityIndicator,
  Alert,
  Pressable,
  ScrollView,
  StyleSheet,
  View,
} from "react-native";
import { useSafeAreaInsets } from "react-native-safe-area-context";
import { DISCORD_INVITE } from "@/lib/config";
import { answerDiscord } from "@/lib/discord";
import { checkSession, signIn, signOut, useAuthBusy, useSession } from "@/lib/session";
import { BrandMark, DiscordIcon, GoogleSignInButton, SessionErrorBanner } from "@/ui/Brand";
import { SectionHeading } from "@/ui/SectionHeading";
import { colors, gutter, mono, radiusLg, radiusPill } from "@/ui/theme";
import { Txt } from "@/ui/Txt";

const APP_VERSION = Constants.expoConfig?.version ?? "2.0.0";

export function AccountScreen(): ReactElement {
  const insets = useSafeAreaInsets();
  const session = useSession();
  const busy = useAuthBusy();
  const [failedAvatarUri, setFailedAvatarUri] = useState<string | null>(null);
  const [authError, setAuthError] = useState<string | null>(null);

  const handleSignIn = async () => {
    setAuthError(null);
    try {
      const outcome = await signIn();
      if (outcome === "cancelled") return;
    } catch (err) {
      setAuthError(err instanceof Error ? err.message : "Could not sign in. Try again.");
    }
  };

  const confirmSignOut = () => {
    Alert.alert("Sign out", "Your watch progress is synced to your account before signing out.", [
      { text: "Cancel", style: "cancel" },
      {
        text: "Sign out",
        style: "destructive",
        onPress: () => {
          setAuthError(null);
          void signOut().catch((err) => {
            setAuthError(err instanceof Error ? err.message : "Could not sign out. Try again.");
          });
        },
      },
    ]);
  };

  const openDiscord = () => {
    answerDiscord("joined");
    void WebBrowser.openBrowserAsync(DISCORD_INVITE).catch(() => {});
  };

  const user = session.status === "in" ? session.user : null;
  const initial = user ? (user.name || user.email).trim().charAt(0).toUpperCase() || "?" : "?";

  return (
    <View style={[styles.screen, { paddingTop: insets.top }]}>
      <ScrollView
        contentContainerStyle={[
          styles.content,
          {
            paddingLeft: Math.max(gutter, insets.left),
            paddingRight: Math.max(gutter, insets.right),
            paddingBottom: Math.max(24, insets.bottom + 16),
          },
        ]}
      >
        <SectionHeading big title="Account" />

        {session.status === "error" ? (
          <SessionErrorBanner
            message={session.message}
            onRetry={() => void checkSession()}
            style={styles.banner}
          />
        ) : null}

        {session.status === "loading" ? (
          <View style={styles.card}>
            <ActivityIndicator size="small" color={colors.accent} />
            <Txt style={styles.muted}>Checking session…</Txt>
          </View>
        ) : user ? (
          <View style={styles.profileCard}>
            <View style={styles.avatar}>
              {user.image && failedAvatarUri !== user.image ? (
                <Image
                  source={{ uri: user.image }}
                  style={styles.avatarImage}
                  contentFit="cover"
                  cachePolicy="memory-disk"
                  onError={() => setFailedAvatarUri(user.image)}
                  accessible={false}
                />
              ) : (
                <Txt style={styles.avatarInitial} allowFontScaling={false}>
                  {initial}
                </Txt>
              )}
            </View>
            <View style={styles.profileCopy}>
              {user.name ? (
                <Txt style={styles.name} numberOfLines={2}>
                  {user.name}
                </Txt>
              ) : null}
              <Txt style={styles.email} numberOfLines={2}>
                {user.email}
              </Txt>
            </View>
          </View>
        ) : (
          <View style={styles.signedOutCard}>
            <View style={styles.brandRow}>
              <BrandMark size={28} color={colors.accent} />
              <Txt style={styles.brandText}>Reelflux</Txt>
            </View>
            <Txt style={styles.signedOutCopy}>
              Sign in with Google to unlock all genres, search, your watch diary, and synced
              progress across devices.
            </Txt>
            <GoogleSignInButton
              busy={busy === "signin"}
              disabled={busy !== null}
              onPress={() => void handleSignIn()}
              style={styles.googleBtn}
            />
          </View>
        )}

        {authError ? (
          <Txt style={styles.error} accessibilityRole="alert">
            {authError}
          </Txt>
        ) : null}

        <View style={styles.group}>
          <Pressable
            onPress={openDiscord}
            accessibilityRole="button"
            accessibilityLabel="Join Discord"
            style={({ pressed }) => [styles.row, pressed && styles.rowPressed]}
          >
            <View style={styles.discordIcon}>
              <DiscordIcon size={16} color="#ffffff" />
            </View>
            <Txt style={styles.rowLabel}>Join Discord</Txt>
            <ExternalLink size={16} color={colors.quiet} />
          </Pressable>

          <View style={[styles.row, styles.rowBorder]}>
            <Txt style={styles.rowLabelMuted}>Version</Txt>
            <Txt style={styles.version}>{APP_VERSION}</Txt>
          </View>
        </View>

        {user ? (
          <Pressable
            onPress={confirmSignOut}
            disabled={busy !== null}
            accessibilityRole="button"
            accessibilityLabel="Sign out"
            accessibilityState={{ busy: busy === "signout", disabled: busy !== null }}
            style={({ pressed }) => [
              styles.signOutBtn,
              pressed && busy === null && styles.signOutBtnPressed,
              busy !== null && styles.disabled,
            ]}
          >
            {busy === "signout" ? (
              <ActivityIndicator size="small" color={colors.danger} />
            ) : (
              <LogOut size={16} color={colors.danger} />
            )}
            <Txt style={styles.signOutText}>
              {busy === "signout" ? "Signing out…" : "Sign out"}
            </Txt>
          </Pressable>
        ) : null}
      </ScrollView>
    </View>
  );
}

const styles = StyleSheet.create({
  screen: {
    flex: 1,
    backgroundColor: colors.bg,
  },
  content: {
    paddingTop: 14,
    gap: 16,
  },
  banner: {
    marginBottom: 2,
  },
  card: {
    padding: 24,
    borderRadius: radiusLg,
    borderWidth: 1,
    borderColor: colors.line,
    backgroundColor: colors.surf,
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "center",
    gap: 10,
  },
  muted: {
    fontSize: 13,
    fontWeight: "600",
    color: colors.dim,
  },
  profileCard: {
    padding: 20,
    borderRadius: radiusLg,
    borderWidth: 1,
    borderColor: colors.line,
    backgroundColor: colors.surf,
    flexDirection: "row",
    alignItems: "center",
    gap: 15,
  },
  avatar: {
    width: 56,
    height: 56,
    borderRadius: 28,
    overflow: "hidden",
    backgroundColor: colors.raised,
    borderWidth: 1,
    borderColor: colors.lineStrong,
    alignItems: "center",
    justifyContent: "center",
    flexShrink: 0,
  },
  avatarImage: {
    width: "100%",
    height: "100%",
  },
  avatarInitial: {
    fontSize: 22,
    fontWeight: "800",
    color: colors.ink,
  },
  profileCopy: {
    flex: 1,
    minWidth: 0,
    gap: 3,
  },
  name: {
    fontSize: 18,
    fontWeight: "800",
    letterSpacing: -0.4,
    color: colors.ink,
  },
  email: {
    fontSize: 13,
    fontWeight: "500",
    color: colors.dim,
  },
  signedOutCard: {
    padding: 22,
    borderRadius: radiusLg,
    borderWidth: 1,
    borderColor: colors.line,
    backgroundColor: colors.surf,
    gap: 14,
  },
  brandRow: {
    flexDirection: "row",
    alignItems: "center",
    gap: 10,
  },
  brandText: {
    fontSize: 22,
    fontWeight: "800",
    letterSpacing: -0.8,
    color: colors.ink,
  },
  signedOutCopy: {
    fontSize: 14,
    lineHeight: 21,
    color: colors.dim,
  },
  googleBtn: {
    marginTop: 4,
    width: "100%",
  },
  error: {
    fontSize: 13,
    lineHeight: 18,
    color: colors.danger,
  },
  group: {
    borderRadius: radiusLg,
    borderWidth: 1,
    borderColor: colors.line,
    backgroundColor: colors.surf,
    overflow: "hidden",
  },
  row: {
    minHeight: 54,
    paddingHorizontal: 18,
    flexDirection: "row",
    alignItems: "center",
    gap: 12,
  },
  rowBorder: {
    borderTopWidth: 1,
    borderTopColor: colors.line,
  },
  rowPressed: {
    backgroundColor: colors.raised,
  },
  discordIcon: {
    width: 30,
    height: 30,
    borderRadius: 10,
    backgroundColor: "#5865f2",
    alignItems: "center",
    justifyContent: "center",
  },
  rowLabel: {
    flex: 1,
    fontSize: 14,
    fontWeight: "700",
    color: colors.ink,
  },
  rowLabelMuted: {
    flex: 1,
    fontSize: 14,
    fontWeight: "600",
    color: colors.dim,
  },
  version: {
    fontFamily: mono,
    fontSize: 12,
    color: colors.quiet,
  },
  signOutBtn: {
    minHeight: 49,
    paddingHorizontal: 20,
    borderRadius: radiusPill,
    borderWidth: 1,
    borderColor: colors.dangerBorder,
    backgroundColor: colors.surf,
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "center",
    gap: 8,
  },
  signOutBtnPressed: {
    backgroundColor: colors.dangerSoft,
  },
  signOutText: {
    fontSize: 14,
    fontWeight: "700",
    color: colors.danger,
  },
  disabled: {
    opacity: 0.6,
  },
});
