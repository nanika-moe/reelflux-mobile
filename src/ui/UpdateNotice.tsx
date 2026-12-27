import * as Updates from "expo-updates";
import { type ReactElement, useEffect, useState } from "react";
import { AppState, StyleSheet, View } from "react-native";
import { flushHistory } from "@/lib/history-store";
import { Button } from "./Button";
import { colors } from "./theme";
import { Txt } from "./Txt";

const CHECK_EVERY_MS = 60 * 60 * 1000;

/**
 * Tells that a new version of the JavaScript is on the phone. Without a tap on Restart, the app
 * uses it at its next start. expo-updates itself checks at each start.
 */
export function UpdateNotice(): ReactElement | null {
  const { isUpdatePending } = Updates.useUpdates();
  const [hidden, setHidden] = useState(false);

  useEffect(() => {
    if (!Updates.isEnabled) return;
    let checkedAt = Date.now();
    const subscription = AppState.addEventListener("change", (state) => {
      if (state !== "active" || Date.now() - checkedAt < CHECK_EVERY_MS) return;
      checkedAt = Date.now();
      void download().catch(() => {});
    });
    return () => subscription.remove();
  }, []);

  if (!isUpdatePending || hidden) return null;
  return (
    <View style={styles.bar} accessibilityLiveRegion="polite">
      <Txt style={styles.text} maxFontSizeMultiplier={1.3}>
        Update ready
      </Txt>
      <Button label="Later" onPress={() => setHidden(true)} />
      <Button
        label="Restart"
        variant="primary"
        onPress={() => {
          flushHistory();
          void Updates.reloadAsync({
            reloadScreenOptions: { backgroundColor: colors.bg, spinner: { enabled: false } },
          }).catch(() => setHidden(true));
        }}
      />
    </View>
  );
}

async function download(): Promise<void> {
  const result = await Updates.checkForUpdateAsync();
  if (result.isAvailable || result.isRollBackToEmbedded) await Updates.fetchUpdateAsync();
}

const styles = StyleSheet.create({
  bar: {
    flexDirection: "row",
    alignItems: "center",
    gap: 8,
    paddingVertical: 8,
    paddingHorizontal: 16,
    backgroundColor: colors.raised,
    borderTopWidth: StyleSheet.hairlineWidth,
    borderTopColor: colors.borderHover,
  },
  text: { flex: 1, fontSize: 14, fontWeight: "500", color: colors.text },
});
