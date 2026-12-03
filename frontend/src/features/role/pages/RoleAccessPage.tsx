import { useEffect, useState } from "react";
import { AlertCircle, KeyRound, RefreshCw } from "lucide-react";

import PageHeader from "@/components/layout/PageHeader";
import { Skeleton } from "@/components/ui/Skeleton";
import { useLanguage } from "@/context/LanguageContext";
import RoleList from "../components/RoleList";
import { useRoleAccess } from "../hooks/useRoles";
import type { RoleSummary } from "../types";

export default function RoleAccessPage() {
  const { t } = useLanguage();
  const { data, isLoading, isError, refetch } = useRoleAccess();
  const [selectedRoleId, setSelectedRoleId] = useState<number | null>(null);

  const selectedRole =
    data?.roles.find((role) => role.id === selectedRoleId) ?? null;

  useEffect(() => {
    if (!data?.roles.length) return;
    if (selectedRoleId && data.roles.some((role) => role.id === selectedRoleId)) {
      return;
    }

    const firstEditable =
      data.roles.find((role) => !role.is_locked) ?? data.roles[0];
    setSelectedRoleId(firstEditable.id);
  }, [data, selectedRoleId]);

  if (isLoading) {
    return (
      <div className="w-full space-y-6" role="status" aria-busy="true">
        <span className="sr-only">{t("Memuat role", "Loading roles")}</span>
        <Skeleton className="h-8 w-56" />
        <Skeleton className="h-4 w-96 max-w-full" />
        <div className="grid gap-4 lg:grid-cols-[260px_minmax(0,1fr)]">
          <Skeleton className="h-96 rounded-panel" />
          <Skeleton className="h-96 rounded-panel" />
        </div>
      </div>
    );
  }

  if (isError || !data) {
    return (
      <div className="rounded-panel border border-line bg-surface p-8 text-center">
        <AlertCircle className="mx-auto h-8 w-8 text-danger" aria-hidden="true" />
        <p className="mt-3 text-sm text-fg-muted">
          {t("Gagal memuat daftar role.", "Failed to load roles.")}
        </p>
        <button
          type="button"
          onClick={() => void refetch()}
          className="mt-4 inline-flex h-9 items-center gap-1.5 rounded-control border border-line bg-surface px-3 text-sm font-medium text-fg-muted hover:bg-surface-muted hover:text-fg"
        >
          <RefreshCw className="h-4 w-4" aria-hidden="true" />
          {t("Coba lagi", "Try again")}
        </button>
      </div>
    );
  }

  return (
    <div className="w-full space-y-6">
      <PageHeader
        eyebrow={
          <span className="inline-flex items-center gap-1.5">
            <KeyRound className="h-3 w-3" aria-hidden="true" />
            {t("User management", "User management")}
          </span>
        }
        title={t("Role & akses", "Roles & access")}
        description={t(
          "Atur permission setiap role. Super Admin selalu memiliki seluruh akses.",
          "Manage each role's permissions. Super Admin always has full access.",
        )}
      />

      <div className="grid gap-4 lg:grid-cols-[260px_minmax(0,1fr)]">
        <RoleList
          roles={data.roles}
          selectedId={selectedRoleId}
          onSelect={(role: RoleSummary) => setSelectedRoleId(role.id)}
        />

        <section className="rounded-panel border border-line bg-surface p-5">
          <h2 className="text-lg font-semibold text-fg">
            {selectedRole?.label ?? t("Pilih role", "Select a role")}
          </h2>
          <p className="mt-1 text-sm text-fg-muted">
            {selectedRole?.description ||
              t("Tidak ada deskripsi.", "No description.")}
          </p>
          <p className="mt-4 text-sm text-fg-subtle">
            {t(
              "Matrix permission akan ditambahkan pada task berikutnya.",
              "The permission matrix is added in the next task.",
            )}
          </p>
        </section>
      </div>
    </div>
  );
}
