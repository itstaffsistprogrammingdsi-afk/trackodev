import { AlertCircle, Check, Loader2 } from "lucide-react";

import { useLanguage } from "@/context/LanguageContext";
import {
  useCardSaveStatus,
  type CardSavePhase,
} from "../state/cardSaveStatus";

interface Props {
  cardId?: string | number | null;
  className?: string;
}

const phaseStyles: Record<CardSavePhase, string> = {
  saved: "text-fg-subtle",
  dirty: "bg-warning-soft text-warning",
  saving: "bg-accent-soft text-accent",
  error: "bg-danger-soft text-danger",
};

export default function CardSaveStatus({ cardId, className = "" }: Props) {
  const { t, locale } = useLanguage();
  const { phase, error, lastSavedAt } = useCardSaveStatus(cardId);

  const label =
    phase === "saving"
      ? t("Menyimpan...", "Saving...")
      : phase === "dirty"
        ? t("Belum tersimpan", "Unsaved")
        : phase === "error"
          ? t("Gagal menyimpan", "Failed to save")
          : t("Tersimpan", "Saved");

  const savedAt = lastSavedAt
    ? new Date(lastSavedAt).toLocaleTimeString(locale, {
        hour: "2-digit",
        minute: "2-digit",
      })
    : "";

  const title =
    phase === "error"
      ? error
      : phase === "dirty"
        ? t(
            "Perubahan akan disimpan otomatis.",
            "Changes are saved automatically.",
          )
        : phase === "saving"
          ? t(
              "Menyimpan perubahan ke server...",
              "Saving changes to the server...",
            )
          : phase === "saved" && savedAt
            ? t("Tersimpan pukul {time}", "Saved at {time}", { time: savedAt })
            : undefined;

  return (
    <span
      role={phase === "error" ? "alert" : "status"}
      aria-live="polite"
      aria-atomic="true"
      title={title}
      className={`inline-flex shrink-0 items-center gap-1.5 rounded-full px-2 py-1 text-2xs font-medium transition-colors duration-150 ${phaseStyles[phase]} ${className}`}
    >
      {phase === "saving" ? (
        <Loader2
          size={12}
          className="animate-spin motion-reduce:animate-none"
          aria-hidden="true"
        />
      ) : phase === "saved" ? (
        <Check
          size={12}
          strokeWidth={2.5}
          className="text-success"
          aria-hidden="true"
        />
      ) : phase === "dirty" ? (
        <span
          className="h-1.5 w-1.5 rounded-full bg-current"
          aria-hidden="true"
        />
      ) : (
        <AlertCircle size={12} aria-hidden="true" />
      )}

      <span>{label}</span>
    </span>
  );
}
