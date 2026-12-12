import {
  ArrowRight,
  CalendarDays,
  Eye,
  Hash,
  Info,
} from "lucide-react";

import type {
  Form,
  FormField,
  FormSubmission,
} from "../../types";

import { formatDate } from "../../utils/formatDate";

import RenderCellValue from "../cells/RenderCellValue";
import { useLanguage } from "@/context/LanguageContext";

type Props = {
  form: Form;

  submissions: FormSubmission[];

  expandedRows: string[];

  summaryFields: FormField[];

  toggleExpanded: (id: string) => void;
};

export default function ResponseMobileList({
  form,
  submissions,
  expandedRows,
  summaryFields,
  toggleExpanded,
}: Props) {
  const { t } = useLanguage();

  return (
    <div className="grid gap-4 xl:hidden">
      {submissions.map((s, i) => {
        const isOpen = expandedRows.includes(
          String(s.id)
        );

        return (
          <div
            key={s.id}
            className="rounded-panel border bg-surface"
          >
            <div className="flex justify-between border-b bg-surface-muted/40 p-4">

              <div>
                <p className="font-semibold">
                  #{i + 1}
                </p>

                <p className="flex items-center gap-1 text-xs text-fg-muted">
                  <CalendarDays className="h-4 w-4" />

                  {formatDate(s.created_at)}
                </p>
              </div>

              <button
                onClick={() =>
                  toggleExpanded(String(s.id))
                }
                className="flex items-center gap-2 rounded-control border px-3 py-2 text-xs"
              >
                <Eye className="h-4 w-4" />

                {isOpen
                  ? t("Tutup", "Close")
                  : t("Detail", "Details")}
              </button>
            </div>

            {s.assignment ? (
              <div className="border-b bg-surface px-4 py-3 text-xs text-fg-muted">
                <div className="flex flex-wrap items-center gap-1">
                  <span className="font-medium text-fg">
                    {t("Koordinator: {name}", "Coordinator: {name}", {
                      name: s.assignment.coordinator?.name || "-",
                    })}
                  </span>

                  <ArrowRight size={11} aria-hidden="true" />

                  <span className="font-medium text-accent">
                    {t("PIC: {name}", "PIC: {name}", {
                      name: s.assignment.designer?.name || "-",
                    })}
                  </span>
                </div>

                {s.assignment.assignment_number ? (
                  <div className="mt-1 flex items-center gap-1 text-[11px] text-fg-subtle">
                    <Hash size={11} aria-hidden="true" />
                    <span className="font-mono">
                      {s.assignment.assignment_number}
                    </span>
                    <span
                      title={t(
                        "Format: DIVISI-WORKSPACE-FORM-PERIODE-URUT. Contoh: DKV-WKS-FOD-202612-0001",
                        "Format: DIVISION-WORKSPACE-FORM-PERIOD-SEQUENCE. Example: DKV-WKS-FOD-202612-0001",
                      )}
                    >
                      <Info size={11} aria-hidden="true" />
                    </span>
                  </div>
                ) : null}
              </div>
            ) : null}

            <div className="space-y-3 p-4">
              {summaryFields.map((f) => (
                <div key={f.id}>
                  <p className="text-xs text-fg-subtle">
                    {f.label}
                  </p>

                  <RenderCellValue
                    value={s.data?.[f.name]}
                    compact
                  />
                </div>
              ))}
            </div>

            {isOpen && (
              <div className="border-t bg-surface-muted/40 p-4">
                {form.fields?.filter((f) => f.type !== "section").map((f) => (
                  <div
                    key={f.id}
                    className="mb-4"
                  >
                    <p className="text-xs text-fg-subtle">
                      {f.label}
                    </p>

                    <RenderCellValue
                      value={s.data?.[f.name]}
                    />
                  </div>
                ))}
              </div>
            )}
          </div>
        );
      })}
    </div>
  );
}
