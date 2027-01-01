import { Check, Flag } from "lucide-react-native";
import { type ReactElement, useEffect, useState } from "react";
import { Pressable, StyleSheet, TextInput, View } from "react-native";
import {
  REPORT_NOTE_MAX,
  REPORT_REASON_LABELS,
  REPORT_REASONS,
  type ReportReason,
  type ReportResult,
  sendPlaybackReport,
} from "@/lib/playback-report";
import { Button } from "@/ui/Button";
import { Sheet } from "@/ui/Sheet";
import { colors } from "@/ui/theme";
import { Txt } from "@/ui/Txt";
import type { ReportContext } from "./use-playback";

/** Episodes reported during this session, so a viewer cannot submit the same episode twice. */
const reportedEpisodes = new Set<string>();

/** Mount with `key={episodeKey}` so the form resets cleanly on each episode. */
export function ReportSheet({
  episodeKey,
  episodeNumber,
  getContext,
  onOpenChange,
}: {
  episodeKey: string;
  episodeNumber: number;
  getContext: () => ReportContext;
  onOpenChange: (open: boolean) => void;
}): ReactElement {
  const [open, setOpen] = useState(false);
  const [reason, setReason] = useState<ReportReason | null>(null);
  const [note, setNote] = useState("");
  const [sending, setSending] = useState(false);
  const [result, setResult] = useState<ReportResult | null>(() =>
    reportedEpisodes.has(episodeKey) ? "sent" : null,
  );

  useEffect(() => {
    onOpenChange(open && result !== "sent");
    return () => onOpenChange(false);
  }, [open, result, onOpenChange]);

  const close = () => {
    setOpen(false);
    if (result !== "sent") setResult(null);
  };

  const submit = async () => {
    if (!reason || sending) return;
    setSending(true);
    const sent = await sendPlaybackReport({
      ...getContext(),
      reason,
      note: note.trim(),
    });
    if (sent === "sent") {
      reportedEpisodes.add(episodeKey);
      setOpen(false);
    }
    setSending(false);
    setResult(sent);
  };

  if (result === "sent") {
    return (
      <View style={styles.done} accessibilityRole="text" accessibilityLiveRegion="polite">
        <Check size={15} color={colors.done} />
        <Txt style={styles.doneText}>
          Thanks. We got your report for Episode {episodeNumber}.
        </Txt>
      </View>
    );
  }

  return (
    <>
      <Pressable
        onPress={() => setOpen(true)}
        accessibilityRole="button"
        accessibilityLabel="Report a problem"
        style={({ pressed }) => [styles.trigger, pressed && styles.triggerPressed]}
      >
        <Flag size={14} color={colors.quiet} />
        <Txt style={styles.triggerText}>Report a problem</Txt>
      </Pressable>

      <Sheet
        open={open}
        onClose={close}
        title={`What is wrong with Episode ${episodeNumber}?`}
      >
        <View style={styles.list} accessibilityRole="radiogroup">
          {REPORT_REASONS.map((id) => {
            const selected = reason === id;
            return (
              <Pressable
                key={id}
                onPress={() => {
                  setReason(id);
                  setResult(null);
                }}
                accessibilityRole="radio"
                accessibilityLabel={REPORT_REASON_LABELS[id]}
                accessibilityState={{ checked: selected }}
                style={({ pressed }) => [
                  styles.reasonRow,
                  selected && styles.reasonRowSelected,
                  pressed && styles.reasonRowPressed,
                ]}
              >
                <View style={[styles.radioOuter, selected && styles.radioOuterSelected]}>
                  {selected && <View style={styles.radioInner} />}
                </View>
                <Txt style={[styles.reasonLabel, selected && styles.reasonLabelSelected]}>
                  {REPORT_REASON_LABELS[id]}
                </Txt>
              </Pressable>
            );
          })}
        </View>

        <TextInput
          value={note}
          onChangeText={(value) => {
            setNote(value);
            setResult(null);
          }}
          placeholder="Add details (optional)"
          placeholderTextColor={colors.text3}
          maxLength={REPORT_NOTE_MAX}
          multiline
          numberOfLines={3}
          textAlignVertical="top"
          keyboardAppearance="dark"
          accessibilityLabel="Details"
          style={styles.input}
        />

        {(result === "failed" || result === "limited") && (
          <Txt style={styles.error} accessibilityRole="alert">
            {result === "limited"
              ? "Too many reports from this network. Try again in a few minutes."
              : "Could not send the report. Try again."}
          </Txt>
        )}

        <View style={styles.actions}>
          <Button label="Cancel" onPress={close} style={styles.actionBtn} />
          <Button
            label={sending ? "Sending…" : "Send report"}
            variant="primary"
            disabled={!reason}
            busy={sending}
            onPress={() => void submit()}
            style={styles.actionBtn}
          />
        </View>
      </Sheet>
    </>
  );
}

const styles = StyleSheet.create({
  trigger: {
    alignSelf: "flex-start",
    flexDirection: "row",
    alignItems: "center",
    gap: 7,
    minHeight: 42,
    paddingVertical: 8,
    paddingRight: 10,
  },
  triggerPressed: {
    opacity: 0.72,
  },
  triggerText: {
    fontSize: 13,
    fontWeight: "600",
    color: colors.quiet,
  },
  done: {
    flexDirection: "row",
    alignItems: "center",
    gap: 7,
    minHeight: 42,
    paddingVertical: 8,
  },
  doneText: {
    fontSize: 13,
    fontWeight: "600",
    color: colors.dim,
    flexShrink: 1,
  },
  list: {
    gap: 8,
  },
  reasonRow: {
    flexDirection: "row",
    alignItems: "center",
    gap: 12,
    minHeight: 48,
    paddingHorizontal: 14,
    paddingVertical: 10,
    borderRadius: 12,
    borderWidth: 1,
    borderColor: colors.line,
    backgroundColor: colors.raised,
  },
  reasonRowSelected: {
    borderColor: colors.accent,
    backgroundColor: colors.accentSoft,
  },
  reasonRowPressed: {
    borderColor: colors.lineStrong,
  },
  radioOuter: {
    width: 18,
    height: 18,
    borderRadius: 9,
    borderWidth: 1.5,
    borderColor: colors.lineStrong,
    alignItems: "center",
    justifyContent: "center",
  },
  radioOuterSelected: {
    borderColor: colors.accent,
  },
  radioInner: {
    width: 8,
    height: 8,
    borderRadius: 4,
    backgroundColor: colors.accent,
  },
  reasonLabel: {
    fontSize: 14,
    fontWeight: "600",
    color: colors.dim,
    flex: 1,
  },
  reasonLabelSelected: {
    color: colors.ink,
    fontWeight: "700",
  },
  input: {
    marginTop: 12,
    minHeight: 80,
    paddingHorizontal: 14,
    paddingVertical: 12,
    borderRadius: 12,
    borderWidth: 1,
    borderColor: colors.line,
    backgroundColor: colors.bg,
    color: colors.ink,
    fontSize: 14,
    lineHeight: 20,
  },
  error: {
    marginTop: 10,
    fontSize: 13,
    color: colors.danger,
  },
  actions: {
    flexDirection: "row",
    gap: 10,
    marginTop: 16,
  },
  actionBtn: {
    flex: 1,
  },
});
