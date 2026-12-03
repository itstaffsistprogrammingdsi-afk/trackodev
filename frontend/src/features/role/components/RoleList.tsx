import { Lock } from "lucide-react";

import { useLanguage } from "@/context/LanguageContext";
import type { RoleSummary } from "../types";

type Props = {
  roles: RoleSummary[];
  selectedId: number | null;
  onSelect: (role: RoleSummary) => void;
};

export default function RoleList({ roles, selectedId, onSelect }: Props) {
  const { t } = useLanguage();

  return (
    <nav
      aria-label={t("Daftar role", "Role list")}
      className="flex gap-2 overflow-x-auto pb-1 lg:flex-col lg:overflow-visible lg:pb-0"
    >
      {roles.map((role) => {
        const active = role.id === selectedId;

        return (
          <button
            key={role.id}
            type="button"
            aria-current={active ? "true" : undefined}
            onClick={() => onSelect(role)}
            className={`flex min-w-44 shrink-0 flex-col gap-1 rounded-card border p-3 text-left transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent/40 lg:min-w-0 ${
              active
                ? "border-accent/40 bg-accent-soft text-fg"
                : "border-line bg-surface text-fg-muted hover:bg-surface-muted hover:text-fg"
            }`}
          >
            <span className="flex items-center gap-1.5 text-sm font-semibold">
              {role.label}
              {role.is_locked ? (
                <Lock className="h-3.5 w-3.5 text-fg-subtle" aria-hidden="true" />
              ) : null}
            </span>
            <span className="text-2xs text-fg-subtle">
              {t(
                "{users} user · {permissions} akses",
                "{users} users · {permissions} permissions",
                {
                  users: role.user_count,
                  permissions: role.permission_count,
                },
              )}
            </span>
          </button>
        );
      })}
    </nav>
  );
}
