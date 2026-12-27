import { router, useLocalSearchParams } from "expo-router";
import { ArrowLeft } from "lucide-react-native";
import type { ReactElement } from "react";
import { StyleSheet, View } from "react-native";
import { SafeAreaView } from "react-native-safe-area-context";
import { parseSeriesParams } from "@/screens/grid";
import { WatchScreen } from "@/screens/WatchScreen";
import { Button } from "@/ui/Button";
import { ErrorState } from "@/ui/States";
import { colors, gutter } from "@/ui/theme";

export default function SeriesRoute(): ReactElement {
  const params = useLocalSearchParams<{
    slug?: string | string[];
    episode?: string | string[];
  }>();
  const parsed = parseSeriesParams(params.slug, params.episode);

  if (!parsed) {
    return (
      <SafeAreaView style={styles.screen} edges={["top", "bottom", "left", "right"]}>
        <View style={styles.center}>
          <ErrorState
            title="Invalid series link."
            message="We couldn’t open that series address."
          />
          <Button
            label="Back to browse"
            variant="primary"
            icon={<ArrowLeft size={16} color="#000000" />}
            onPress={() => router.replace("/")}
          />
        </View>
      </SafeAreaView>
    );
  }

  return <WatchScreen slug={parsed.slug} episode={parsed.episode} />;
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
