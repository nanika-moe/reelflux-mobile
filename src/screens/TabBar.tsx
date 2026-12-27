import type { BottomTabBarProps } from "expo-router/js-tabs";
import { Archive, Home, Search, User } from "lucide-react-native";
import type { ReactElement } from "react";
import { Pressable, StyleSheet, View } from "react-native";
import { colors } from "@/ui/theme";
import { Txt } from "@/ui/Txt";

type TabMeta = {
  label: string;
  renderIcon: (color: string) => ReactElement;
};

const TAB_ITEMS = new Map<string, TabMeta>([
  ["index", { label: "Home", renderIcon: (c) => <Home size={20} color={c} /> }],
  ["search", { label: "Search", renderIcon: (c) => <Search size={20} color={c} /> }],
  ["archive", { label: "Archive", renderIcon: (c) => <Archive size={20} color={c} /> }],
  ["account", { label: "Account", renderIcon: (c) => <User size={20} color={c} /> }],
]);

export function TabBar({ state, emitter, navigateToTab, insets }: BottomTabBarProps): ReactElement {
  return (
    <View
      accessibilityRole="tablist"
      style={[
        styles.bar,
        {
          paddingBottom: insets.bottom,
          paddingLeft: insets.left,
          paddingRight: insets.right,
        },
      ]}
    >
      {state.routes.map((route, index) => {
        const meta = TAB_ITEMS.get(route.name);
        if (!meta) return null;
        const focused = index === state.index;
        const color = focused ? colors.accent : colors.text3;

        return (
          <Pressable
            key={route.key}
            accessibilityRole="tab"
            accessibilityLabel={meta.label}
            accessibilityState={{ selected: focused }}
            android_ripple={{ color: "rgba(246,130,31,0.16)", borderless: true, radius: 36 }}
            onPress={() => {
              const event = emitter.emit({
                type: "tabPress",
                target: route.key,
                canPreventDefault: true,
              });
              if (!focused && !event.defaultPrevented) {
                navigateToTab(route.key);
              }
            }}
            style={({ pressed }) => [styles.tab, pressed && styles.tabPressed]}
          >
            <View style={[styles.indicator, focused && styles.indicatorOn]} />
            {meta.renderIcon(color)}
            <Txt
              style={[styles.label, { color }]}
              numberOfLines={1}
              maxFontSizeMultiplier={1.25}
            >
              {meta.label}
            </Txt>
          </Pressable>
        );
      })}
    </View>
  );
}

const styles = StyleSheet.create({
  bar: {
    flexDirection: "row",
    backgroundColor: colors.bg2,
    borderTopWidth: StyleSheet.hairlineWidth,
    borderTopColor: colors.borderHover,
  },
  tab: {
    flex: 1,
    minHeight: 56,
    alignItems: "center",
    justifyContent: "center",
    gap: 4,
    paddingTop: 6,
    paddingBottom: 6,
  },
  tabPressed: {
    opacity: 0.72,
  },
  indicator: {
    position: "absolute",
    top: 0,
    width: 24,
    height: 2,
    backgroundColor: "transparent",
  },
  indicatorOn: {
    backgroundColor: colors.accent,
  },
  label: {
    fontSize: 11,
    fontWeight: "500",
  },
});
