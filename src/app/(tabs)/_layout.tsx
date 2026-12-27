import { Tabs } from "expo-router";
import type { ReactElement } from "react";
import { TabBar } from "@/screens/TabBar";
import { colors } from "@/ui/theme";
import { UpdateNotice } from "@/ui/UpdateNotice";

export const unstable_settings = { anchor: "index" };

export default function TabsLayout(): ReactElement {
  return (
    <Tabs
      backBehavior="initialRoute"
      tabBar={(props) => (
        <>
          <UpdateNotice />
          <TabBar {...props} />
        </>
      )}
      screenOptions={{
        headerShown: false,
        animation: "fade",
        sceneStyle: { backgroundColor: colors.bg },
      }}
    >
      <Tabs.Screen name="index" options={{ title: "Home" }} />
      <Tabs.Screen name="search" options={{ title: "Search" }} />
      <Tabs.Screen name="archive" options={{ title: "Archive" }} />
      <Tabs.Screen name="account" options={{ title: "Account" }} />
    </Tabs>
  );
}
