import { router } from "expo-router";
import { ArrowLeft } from "lucide-react-native";
import type { ReactElement } from "react";
import { StyleSheet, View } from "react-native";
import { SafeAreaView } from "react-native-safe-area-context";
import { Button } from "@/ui/Button";
import { EmptyState } from "@/ui/States";
import { colors, gutter } from "@/ui/theme";

export default function NotFoundRoute(): ReactElement {
  return (
    <SafeAreaView style={styles.screen} edges={["top", "bottom", "left", "right"]}>
      <View style={styles.center}>
        <EmptyState
          title="Page not found"
          message="That link doesn’t point to a screen in Reelflux."
        />
        <Button
          label="Back to browse"
          variant="primary"
          icon={<ArrowLeft size={16} color={colors.onAccent} />}
          onPress={() => router.replace("/")}
        />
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
    gap: 8,
  },
});
