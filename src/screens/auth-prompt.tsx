import { router, usePathname } from "expo-router";
import * as WebBrowser from "expo-web-browser";
import {
  createContext,
  type ReactElement,
  type ReactNode,
  useContext,
  useEffect,
  useRef,
  useState,
} from "react";
import { AppState, Pressable, StyleSheet, View } from "react-native";
import { DISCORD_INVITE } from "@/lib/config";
import { answerDiscord, shouldAskDiscord } from "@/lib/discord";
import { getSession, signIn, useAuthBusy, useSession } from "@/lib/session";
import { DiscordIcon, GoogleSignInButton } from "@/ui/Brand";
import { Button } from "@/ui/Button";
import { Poster } from "@/ui/Poster";
import { Sheet } from "@/ui/Sheet";
import { colors, radiusPill } from "@/ui/theme";
import { Txt } from "@/ui/Txt";

const DEFAULT_SIGN_IN_COPY =
  "Free Google sign-in — keeps your place across episodes and devices.";
const DISCORD_DELAY_MS = 1500;

export type SignInIntent = {
  slug?: string;
  episode?: number;
  title?: string;
  poster?: string;
  reason?: string;
  onSuccess?: () => void;
};

type PendingTarget = { slug: string; episode: number } | null;

let lastPendingTarget: PendingTarget = null;

export function takePendingSignInTarget(): PendingTarget {
  const target = lastPendingTarget;
  lastPendingTarget = null;
  return target;
}

type AuthPromptContextValue = {
  promptSignIn: (intent?: SignInIntent) => void;
  requireAuth: (intent?: SignInIntent) => boolean;
};

const AuthPromptContext = createContext<AuthPromptContextValue | null>(null);

export function useAuthPrompt(): AuthPromptContextValue {
  const ctx = useContext(AuthPromptContext);
  if (!ctx) {
    throw new Error("useAuthPrompt must be used inside AuthPromptProvider");
  }
  return ctx;
}

export function AuthPromptProvider({ children }: { children: ReactNode }): ReactElement {
  const session = useSession();
  const busy = useAuthBusy();
  const pathname = usePathname();

  const [intent, setIntent] = useState<SignInIntent | null>(null);
  const [signInError, setSignInError] = useState<string | null>(null);
  const [discordOpen, setDiscordOpen] = useState(false);

  const wasWatchingRef = useRef(false);
  const discordAskedRef = useRef(false);
  const discordTimerRef = useRef<ReturnType<typeof setTimeout> | null>(null);
  const pathnameRef = useRef(pathname);
  const sessionStatusRef = useRef(session.status);

  useEffect(() => {
    pathnameRef.current = pathname;
  }, [pathname]);

  useEffect(() => {
    sessionStatusRef.current = session.status;
  }, [session.status]);

  // Ask to join Discord once, 1.5 s after a signed-in user returns from the watch screen.
  useEffect(() => {
    const isWatching = pathname.startsWith("/series/");

    if (isWatching) {
      wasWatchingRef.current = true;
      if (discordTimerRef.current) {
        clearTimeout(discordTimerRef.current);
        discordTimerRef.current = null;
      }
      return;
    }

    if (!wasWatchingRef.current) return;
    wasWatchingRef.current = false;

    if (discordAskedRef.current || session.status !== "in" || !shouldAskDiscord()) {
      return;
    }

    discordAskedRef.current = true;
    discordTimerRef.current = setTimeout(() => {
      discordTimerRef.current = null;
      if (
        !pathnameRef.current.startsWith("/series/") &&
        sessionStatusRef.current === "in" &&
        AppState.currentState === "active" &&
        shouldAskDiscord()
      ) {
        setDiscordOpen(true);
      }
    }, DISCORD_DELAY_MS);
  }, [pathname, session.status]);

  useEffect(() => {
    return () => {
      if (discordTimerRef.current) {
        clearTimeout(discordTimerRef.current);
        discordTimerRef.current = null;
      }
    };
  }, []);

  const promptSignIn = (nextIntent: SignInIntent = {}) => {
    setSignInError(null);
    lastPendingTarget =
      nextIntent.slug !== undefined
        ? { slug: nextIntent.slug, episode: Math.max(1, nextIntent.episode ?? 1) }
        : null;
    setIntent(nextIntent);
  };

  const requireAuth = (nextIntent: SignInIntent = {}): boolean => {
    if (getSession().status === "in") return true;
    promptSignIn(nextIntent);
    return false;
  };

  const closeSignIn = () => {
    setSignInError(null);
    setIntent(null);
    lastPendingTarget = null;
  };

  const handleSignIn = async () => {
    const current = intent;
    setSignInError(null);
    try {
      const outcome = await signIn();
      if (outcome === "cancelled") {
        // Cancelling sign-in is not an error.
        return;
      }
      setIntent(null);
      const target = lastPendingTarget;
      lastPendingTarget = null;
      if (current?.slug) {
        router.push({
          pathname: "/series/[slug]",
          params: { slug: current.slug, episode: String(Math.max(1, current.episode ?? 1)) },
        });
      } else if (target) {
        router.push({
          pathname: "/series/[slug]",
          params: { slug: target.slug, episode: String(target.episode) },
        });
      } else {
        current?.onSuccess?.();
      }
    } catch (err) {
      setSignInError(err instanceof Error ? err.message : "Could not sign in. Try again.");
    }
  };

  const handleJoinDiscord = () => {
    answerDiscord("joined");
    setDiscordOpen(false);
    void WebBrowser.openBrowserAsync(DISCORD_INVITE).catch(() => {});
  };

  const handleDiscordLater = () => {
    answerDiscord("later");
    setDiscordOpen(false);
  };

  const showPoster = Boolean(intent?.poster && intent.poster.startsWith("https://"));
  const heading = intent?.title
    ? `Sign in to watch ${intent.title}`
    : "Sign in to explore the full catalog";

  return (
    <AuthPromptContext.Provider value={{ promptSignIn, requireAuth }}>
      {children}

      <Sheet
        open={intent !== null}
        onClose={closeSignIn}
        title={heading}
      >
        <View style={styles.head}>
          {showPoster && intent?.poster ? (
            <Poster
              url={intent.poster}
              title={intent.title ?? "Series"}
              width={240}
              style={styles.poster}
            />
          ) : null}
          <View style={styles.copyCol}>
            <View style={styles.pill}>
              <Txt style={styles.pillText} maxFontSizeMultiplier={1.25}>
                Account required
              </Txt>
            </View>
            <Txt style={styles.copy}>{intent?.reason ?? DEFAULT_SIGN_IN_COPY}</Txt>
          </View>
        </View>

        {signInError ? (
          <Txt style={styles.error} accessibilityRole="alert">
            {signInError}
          </Txt>
        ) : null}

        <View style={styles.actions}>
          <GoogleSignInButton
            busy={busy === "signin"}
            disabled={busy !== null}
            onPress={() => void handleSignIn()}
          />
          <Button label="Not now" onPress={closeSignIn} />
        </View>
      </Sheet>

      <Sheet
        open={discordOpen && !pathname.startsWith("/series/")}
        onClose={handleDiscordLater}
        title="Join us on Discord"
      >
        <View style={styles.discordWrap}>
          <View style={styles.discordBadge}>
            <DiscordIcon size={28} color="#ffffff" />
          </View>
          <Txt style={styles.discordText}>
            Get news about new features, report bugs, and tell us what to build next for the
            nanika.moe apps.
          </Txt>
          <View style={styles.actions}>
            <Pressable
              onPress={handleJoinDiscord}
              accessibilityRole="button"
              accessibilityLabel="Join Discord"
              style={({ pressed }) => [styles.discordBtn, pressed && styles.discordBtnPressed]}
            >
              <DiscordIcon size={18} color="#ffffff" />
              <Txt style={styles.discordBtnText} maxFontSizeMultiplier={1.3}>
                Join Discord
              </Txt>
            </Pressable>
            <Button label="Maybe later" onPress={handleDiscordLater} />
          </View>
        </View>
      </Sheet>
    </AuthPromptContext.Provider>
  );
}

const styles = StyleSheet.create({
  head: {
    flexDirection: "row",
    alignItems: "flex-start",
    gap: 16,
  },
  poster: {
    width: 74,
    aspectRatio: 2 / 3,
    borderRadius: 12,
    borderWidth: 1,
    borderColor: colors.lineStrong,
    flexShrink: 0,
  },
  copyCol: {
    flex: 1,
    minWidth: 0,
    gap: 10,
  },
  pill: {
    alignSelf: "flex-start",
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
    letterSpacing: 1,
    textTransform: "uppercase",
    color: colors.accent,
  },
  copy: {
    fontSize: 13,
    fontWeight: "500",
    lineHeight: 20,
    color: colors.dim,
  },
  error: {
    marginTop: 12,
    fontSize: 13,
    lineHeight: 18,
    color: colors.danger,
  },
  actions: {
    marginTop: 20,
    gap: 10,
    width: "100%",
  },
  discordWrap: {
    alignItems: "center",
    paddingTop: 4,
  },
  discordBadge: {
    width: 56,
    height: 56,
    borderRadius: 18,
    backgroundColor: "#5865f2",
    alignItems: "center",
    justifyContent: "center",
    marginBottom: 14,
  },
  discordText: {
    fontSize: 14,
    fontWeight: "500",
    lineHeight: 21,
    color: colors.dim,
    textAlign: "center",
    maxWidth: 340,
  },
  discordBtn: {
    minHeight: 49,
    borderRadius: radiusPill,
    backgroundColor: "#5865f2",
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "center",
    gap: 9,
  },
  discordBtnPressed: {
    backgroundColor: "#4752c4",
  },
  discordBtnText: {
    color: "#ffffff",
    fontSize: 14,
    fontWeight: "700",
  },
});
