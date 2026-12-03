import { useEffect, useMemo, useRef, useState } from "react";
import { AxiosError } from "axios";
import { AlertCircle, KeyRound, RefreshCw } from "lucide-react";

import PageHeader from "@/components/layout/PageHeader";
import { Skeleton } from "@/components/ui/Skeleton";
import { useLanguage } from "@/context/LanguageContext";
import type { PermissionCatalogModule } from "@/features/user/types";
import { confirmDialog, toast } from "@/lib/feedback";
import PermissionMatrix from "../components/PermissionMatrix";
import RoleList from "../components/RoleList";
import { useRoleAccess, useUpdateRolePermissions } from "../hooks/useRoles";
import type { RoleSummary } from "../types";

function addDependencies(
  target: Set<string>,
  name: string,
  dependencies: Record<string, string[]>,
  seen = new Set<string>(),
) {
  if (seen.has(name)) return;
  seen.add(name);
  target.add(name);
  for (const dependency of dependencies[name] ?? []) {
    addDependencies(target, dependency, dependencies, seen);
  }
}

export default function RoleAccessPage() {
  const { t } = useLanguage();
  const { data, isLoading, isError, refetch } = useRoleAccess();
  const updateRole = useUpdateRolePermissions();
  const [selectedRoleId, setSelectedRoleId] = useState<number | null>(null);
  const [selected, setSelected] = useState<Set<string>>(new Set());
  const [baseline, setBaseline] = useState<Set<string>>(new Set());
  const loadedRoleId = useRef<number | null>(null);

  const selectedRole =
    data?.roles.find((role) => role.id === selectedRoleId) ?? null;
  const readOnly = selectedRole?.is_locked ?? false;
  const isSaving = updateRole.isPending;
  const matrixReadOnly = readOnly || isSaving;

  useEffect(() => {
    if (!data?.roles.length) return;
    if (selectedRoleId && data.roles.some((role) => role.id === selectedRoleId)) {
      return;
    }

    const firstEditable =
      data.roles.find((role) => !role.is_locked) ?? data.roles[0];
    setSelectedRoleId(firstEditable.id);
  }, [data, selectedRoleId]);

  useEffect(() => {
    if (!selectedRole || !data) return;
    if (loadedRoleId.current === selectedRole.id) return;

    const next = new Set<string>();
    for (const permission of selectedRole.permissions) {
      addDependencies(next, permission, data.dependencies);
    }
    setSelected(next);
    setBaseline(new Set(next));
    loadedRoleId.current = selectedRole.id;
  }, [selectedRole, data]);

  const isDirty = useMemo(() => {
    if (selected.size !== baseline.size) return true;
    for (const permission of selected) {
      if (!baseline.has(permission)) return true;
    }
    return false;
  }, [baseline, selected]);

  const changeCount = useMemo(() => {
    let count = 0;
    for (const permission of selected) {
      if (!baseline.has(permission)) count += 1;
    }
    for (const permission of baseline) {
      if (!selected.has(permission)) count += 1;
    }
    return count;
  }, [baseline, selected]);

  const addWithDependencies = (
    next: Set<string>,
    name: string,
    seen = new Set<string>(),
  ) => {
    addDependencies(next, name, data?.dependencies ?? {}, seen);
  };

  const removeWithDependents = (
    next: Set<string>,
    name: string,
    seen = new Set<string>(),
  ) => {
    if (seen.has(name)) return;
    seen.add(name);
    next.delete(name);
    for (const [permission, dependencies] of Object.entries(
      data?.dependencies ?? {},
    )) {
      if (dependencies.includes(name)) {
        removeWithDependents(next, permission, seen);
      }
    }
  };

  const togglePermission = (name: string, checked: boolean) => {
    if (matrixReadOnly) return;
    const next = new Set(selected);
    if (checked) addWithDependencies(next, name);
    else removeWithDependents(next, name);
    setSelected(next);
  };

  const toggleModule = (
    module: PermissionCatalogModule,
    checked: boolean,
  ) => {
    if (matrixReadOnly) return;
    const next = new Set(selected);
    for (const permission of module.permissions) {
      if (checked) addWithDependencies(next, permission.name);
      else removeWithDependents(next, permission.name);
    }
    setSelected(next);
  };

  const selectAll = () => {
    if (matrixReadOnly || !data) return;
    const next = new Set<string>();
    for (const module of data.permission_catalog) {
      for (const permission of module.permissions) {
        addWithDependencies(next, permission.name);
      }
    }
    setSelected(next);
  };

  const clearAll = () => {
    if (matrixReadOnly) return;
    setSelected(new Set());
  };

  const handleSelectRole = async (role: RoleSummary) => {
    if (role.id === selectedRoleId) return;
    if (isSaving) return;
    if (isDirty) {
      const confirmed = await confirmDialog({
        title: t("Batalkan perubahan?", "Discard changes?"),
        message: t(
          "Perubahan pada role ini belum disimpan.",
          "Changes to this role have not been saved.",
        ),
        confirmText: t("Batalkan", "Discard"),
        cancelText: t("Kembali", "Keep editing"),
        variant: "danger",
      });
      if (!confirmed) return;
    }
    setSelectedRoleId(role.id);
  };

  const save = async () => {
    if (!selectedRole || readOnly || isSaving || !isDirty || selected.size === 0) {
      return;
    }

    try {
      const updated = await updateRole.mutateAsync({
        roleId: selectedRole.id,
        permissions: [...selected].sort(),
      });
      const next = new Set(updated.permissions);
      setSelected(next);
      setBaseline(new Set(next));
      loadedRoleId.current = updated.id;
      toast.success(t("Akses role disimpan.", "Role access saved."));
    } catch (error) {
      const message =
        error instanceof AxiosError
          ? (error.response?.data as { message?: string } | undefined)?.message
          : undefined;
      toast.error(
        message ??
          t("Gagal menyimpan akses role.", "Failed to save role access."),
      );
    }
  };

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
          onSelect={(role) => void handleSelectRole(role)}
        />

        <section className="space-y-4 rounded-panel border border-line bg-surface p-5">
          <header className="flex flex-wrap items-start justify-between gap-3">
            <div className="min-w-0">
              <h2 className="flex items-center gap-2 text-lg font-semibold text-fg">
                {selectedRole?.label ?? t("Pilih role", "Select a role")}
                {selectedRole?.is_locked ? (
                  <span className="rounded-full bg-surface-muted px-2 py-0.5 text-2xs font-medium text-fg-subtle">
                    {t("Terkunci", "Locked")}
                  </span>
                ) : null}
              </h2>
              <p className="mt-1 text-sm text-fg-muted">
                {selectedRole?.description ||
                  t("Tidak ada deskripsi.", "No description.")}
              </p>
            </div>

            {!readOnly ? (
              <div className="flex items-center gap-2">
                <button
                  type="button"
                  onClick={selectAll}
                  disabled={isSaving}
                  className="h-8 rounded-control border border-line bg-surface px-2.5 text-xs font-medium text-fg-muted hover:bg-surface-muted hover:text-fg disabled:cursor-not-allowed disabled:opacity-50"
                >
                  {t("Pilih semua", "Select all")}
                </button>
                <button
                  type="button"
                  onClick={clearAll}
                  disabled={isSaving}
                  className="h-8 rounded-control border border-line bg-surface px-2.5 text-xs font-medium text-fg-muted hover:bg-surface-muted hover:text-fg disabled:cursor-not-allowed disabled:opacity-50"
                >
                  {t("Kosongkan", "Clear")}
                </button>
              </div>
            ) : null}
          </header>

          {selectedRole?.is_locked ? (
            <p className="rounded-card bg-accent-soft p-3 text-sm text-accent">
              {t(
                "Super Admin selalu memiliki seluruh akses. Permission role ini tidak dapat diubah.",
                "Super Admin always has full access. This role's permissions cannot be changed.",
              )}
            </p>
          ) : null}

          <PermissionMatrix
            modules={data.permission_catalog}
            selected={selected}
            readOnly={matrixReadOnly}
            onToggle={togglePermission}
            onToggleModule={toggleModule}
          />

          {!readOnly ? (
            <footer className="sticky bottom-0 -mx-5 -mb-5 mt-4 border-t border-line bg-surface/95 px-5 py-3 backdrop-blur-sm">
              <div className="flex flex-wrap items-center justify-between gap-3">
                <div className="text-sm text-fg-muted">
                  {selected.size === 0
                    ? t(
                        "Role harus memiliki minimal satu permission.",
                        "A role must have at least one permission.",
                      )
                    : changeCount > 0
                      ? t("{count} perubahan", "{count} changes", {
                          count: changeCount,
                        })
                      : t("Tidak ada perubahan", "No changes")}
                  <span className="mt-0.5 block text-2xs text-fg-subtle">
                    {t(
                      "Perubahan berlaku setelah pengguna memuat ulang halaman.",
                      "Changes apply after users reload the page.",
                    )}
                  </span>
                </div>

                <div className="flex items-center gap-2">
                  <button
                    type="button"
                    onClick={() => setSelected(new Set(baseline))}
                    disabled={!isDirty || isSaving}
                    className="h-9 rounded-control border border-line bg-surface px-3 text-sm font-medium text-fg-muted hover:bg-surface-muted hover:text-fg disabled:cursor-not-allowed disabled:opacity-50"
                  >
                    {t("Batal", "Reset")}
                  </button>
                  <button
                    type="button"
                    onClick={() => void save()}
                    disabled={!isDirty || selected.size === 0 || isSaving}
                    className="inline-flex h-9 items-center gap-1.5 rounded-control bg-accent px-3.5 text-sm font-medium text-accent-fg hover:bg-accent-strong disabled:cursor-not-allowed disabled:opacity-50"
                  >
                    {isSaving
                      ? t("Menyimpan...", "Saving...")
                      : t("Simpan", "Save")}
                  </button>
                </div>
              </div>
            </footer>
          ) : null}
        </section>
      </div>
    </div>
  );
}
