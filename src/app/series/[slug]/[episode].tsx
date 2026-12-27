import { Redirect, router, useLocalSearchParams } from "expo-router";
import { ArrowLeft } from "lucide-react-native";
import type { ReactElement } from "react";
import { StyleSheet, View } from "react-native";
import { SafeAreaView } from "react-native-safe-area-context";
import { firstParam, parseEpisodeSegment, SLUG_PATTERN } from "@/screens/grid";
import { Button } from "@/ui/Button";
import { ErrorState } from "@/ui/States";
import { colors, gutter } from "@/ui/theme";

export default function SeriesEpisodeRedirectRoute(): ReactElement {
  const params = useLocalSearchParams<{
    slug?: string | string[];
    episode?: string | string[];
  }>();
  const slug = firstParam(params.slug)?.trim() ?? "";
  const episode = parseEpisodeSegment(params.episode);

  if (SLUG_PATTERN.test(slug) && episode !== null) {
    return (
      <Redirect
        href={{
          pathname: "/series/[slug]",
          params: { slug, episode: String(episode) },
        }}
      />
    );
  }

  return (
    <SafeAreaView style={styles.screen} edges={["top", "bottom", "left", "right"]}>
      <View style={styles.center}>
        <ErrorState
          title="Invalid episode link."
          message="We couldn’t open that episode address."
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
