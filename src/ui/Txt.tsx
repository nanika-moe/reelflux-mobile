import { StyleSheet, Text, type TextProps } from "react-native";
import { colors } from "./theme";

/** Text with the app defaults. The scale limit keeps large system fonts inside the layout. */
export function Txt({ style, ...props }: TextProps) {
  return <Text maxFontSizeMultiplier={1.6} {...props} style={[styles.base, style]} />;
}

const styles = StyleSheet.create({
  base: { color: colors.text, fontSize: 14, includeFontPadding: false },
});
