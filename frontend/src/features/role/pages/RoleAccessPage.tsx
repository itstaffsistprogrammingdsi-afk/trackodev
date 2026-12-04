import { useEffect, useMemo, useRef, useState } from "react";
import { AxiosError } from "axios";
import {
  AlertCircle,
  KeyRound,
  Pencil,
  Plus,
  RefreshCw,
  Trash2,
} from "lucide-react";

import PageHeader from "@/components/layout/PageHeader";
import { Skeleton } from "@/components/ui/Skeleton";
import { useLanguage } from "@/context/LanguageContext";
import type { PermissionCatalogModule } from "@/features/user/types";
import { confirmDialog, toast } from "@/lib/feedback";
import PermissionMatrix from "../components/PermissionMatrix";
import RoleFormModal, {
  type RoleFormValues,
} from "../components/RoleFormModal";
import RoleList from "../components/RoleList";
import {
  useCreateRole,
  useDeleteRole,
  useRoleAccess,
  useUpdateRole,
  useUpdateRolePermissions,
} from "../hooks/useRoles";
import type { RoleSummary } from "../types";

function getApiErrorMessage(error: unknown, fallback: string): string {
  if (error instanceof AxiosError) {
    const data = error.response?.data as
      | { message?: string; errors?: Record<string, string[]> }
      | undefined;
    const firstValidationMessage = data?.errors
      ? Object.values(data.errors).find((messages) => messages?.length)?.[0]
      : undefined;

    return firstValidationMessage ?? data?.message ?? fallback;
  }

  return fallback;
}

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
  const createRole = useCreateRole();
  const updateRoleDetails = useUpdateRole();
  const deleteRole = useDeleteRole();
  const [selectedRoleId, setSelectedRoleId] = useState<number | null>(null);
  const [selected, setSelected] = useState<Set<string>>(new Set());
  const [baseline, setBaseline] = useState<Set<string>>(new Set());
  const [roleFormOpen, setRoleFormOpen] = useState(false);
  const [editingRole, setEditingRole] = useState<RoleSummary | null>(null);
  const loadedRoleId = useRef<number | null>(null);

  const selectedRole =
    data?.roles.find((role) => role.id === selectedRoleId) ?? null;
  const readOnly = selectedRole?.is_locked ?? false;
  const isSaving = updateRole.isPending;
  const isFormSaving = createRole.isPending || updateRoleDetails.isPending;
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
      toast.error(
        getApiErrorMessage(
          error,
          t("Gagal menyimpan akses role.", "Failed to save role access."),
        ),
      );
    }
  };

  const openCreateRole = async () => {
    if (isSaving || isFormSaving) return;

    if (isDirty) {
      const confirmed = await confirmDialog({
        title: t("Batalkan perubahan?", "Discard changes?"),
        message: t(
          "Perubahan akses pada role ini belum disimpan.",
          "Access changes to this role have not been saved.",
        ),
        confirmText: t("Batalkan", "Discard"),
        cancelText: t("Kembali", "Keep editing"),
        variant: "danger",
      });
      if (!confirmed) return;

      setSelected(new Set(baseline));
    }

    setEditingRole(null);
    setRoleFormOpen(true);
  };

  const openEditRole = () => {
    if (!selectedRole || readOnly || isSaving || isFormSaving) return;
    setEditingRole(selectedRole);
    setRoleFormOpen(true);
  };

  const closeRoleForm = () => {
    if (isFormSaving) return;
    setRoleFormOpen(false);
    setEditingRole(null);
  };

  const handleRoleFormSubmit = async (values: RoleFormValues) => {
    if (isFormSaving) return;

    try {
      if (editingRole) {
        const updated = await updateRoleDetails.mutateAsync({
          roleId: editingRole.id,
          payload: {
            label: values.label,
            description: values.description,
            ...(editingRole.can_edit_name ? { name: values.name } : {}),
          },
        });

        setSelectedRoleId(updated.id);
        toast.success(t("Role diperbarui.", "Role updated."));
      } else {
        const created = await createRole.mutateAsync({
          name: values.name,
          label: values.label,
          description: values.description,
          permissions: values.permissions ?? [],
        });
        const next = new Set(created.permissions);

        setSelectedRoleId(created.id);
        setSelected(next);
        setBaseline(new Set(next));
        loadedRoleId.current = created.id;
        toast.success(t("Role dibuat.", "Role created."));
      }

      setRoleFormOpen(false);
      setEditingRole(null);
    } catch (error) {
      toast.error(
        getApiErrorMessage(
          error,
          t("Gagal menyimpan role.", "Failed to save role."),
        ),
      );
    }
  };

  const handleDeleteRole = async () => {
    if (!selectedRole || !selectedRole.can_delete || deleteRole.isPending) {
      return;
    }

    const confirmed = await confirmDialog({
      title: t("Hapus role?", "Delete role?"),
      message: t(
        'Role "{name}" akan dihapus permanen beserta pengaturan aksesnya.',
        'Role "{name}" will be permanently deleted along with its access settings.',
        { name: selectedRole.label },
      ),
      confirmText: t("Hapus", "Delete"),
      cancelText: t("Batal", "Cancel"),
      variant: "danger",
    });
    if (!confirmed) return;

    try {
      await deleteRole.mutateAsync(selectedRole.id);
      setSelectedRoleId(null);
      setSelected(new Set());
      setBaseline(new Set());
      loadedRoleId.current = null;
      toast.success(t("Role dihapus.", "Role deleted."));
    } catch (error) {
      toast.error(
        getApiErrorMessage(
          error,
          t("Gagal menghapus role.", "Failed to delete role."),
        ),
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
          "Buat role, atur permission, dan kelola akses setiap role. Super Admin selalu memiliki seluruh akses.",
          "Create roles, manage permissions, and control each role's access. Super Admin always has full access.",
        )}
        actions={
          <button
            type="button"
            onClick={() => void openCreateRole()}
            disabled={isSaving || isFormSaving}
            className="inline-flex h-9 items-center gap-1.5 rounded-control bg-accent px-3.5 text-sm font-medium text-accent-fg transition-colors hover:bg-accent-strong disabled:cursor-not-allowed disabled:opacity-50"
          >
            <Plus size={16} aria-hidden="true" />
            {t("Tambah role", "Add role")}
          </button>
        }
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
              <div className="flex flex-wrap items-center gap-2">
                <h2 className="text-lg font-semibold text-fg">
                  {selectedRole?.label ?? t("Pilih role", "Select a role")}
                </h2>
                {selectedRole?.is_locked ? (
                  <span className="rounded-full bg-surface-muted px-2 py-0.5 text-2xs font-medium text-fg-subtle">
                    {t("Terkunci", "Locked")}
                  </span>
                ) : null}
                {selectedRole?.is_custom ? (
                  <span className="rounded-full bg-accent-soft px-2 py-0.5 text-2xs font-medium text-accent">
                    {t("Custom", "Custom")}
                  </span>
                ) : null}
              </div>
              <p className="mt-1 text-sm text-fg-muted">
                {selectedRole?.description ||
                  t("Tidak ada deskripsi.", "No description.")}
              </p>
            </div>

            <div className="flex flex-wrap items-center gap-2">
              {selectedRole && !readOnly ? (
                <button
                  type="button"
                  onClick={openEditRole}
                  disabled={isSaving || isFormSaving}
                  className="inline-flex h-8 items-center gap-1.5 rounded-control border border-line bg-surface px-2.5 text-xs font-medium text-fg-muted transition-colors hover:bg-surface-muted hover:text-fg disabled:cursor-not-allowed disabled:opacity-50"
                >
                  <Pencil size={13} aria-hidden="true" />
                  {t("Edit", "Edit")}
                </button>
              ) : null}

              {selectedRole?.is_custom ? (
                <button
                  type="button"
                  onClick={() => void handleDeleteRole()}
                  disabled={
                    !selectedRole.can_delete ||
                    deleteRole.isPending ||
                    isSaving
                  }
                  title={
                    selectedRole.can_delete
                      ? t("Hapus role", "Delete role")
                      : t(
                          "Role masih digunakan oleh {count} user.",
                          "Role is still assigned to {count} users.",
                          { count: selectedRole.user_count },
                        )
                  }
                  className="inline-flex h-8 items-center gap-1.5 rounded-control border border-danger/20 bg-danger-soft px-2.5 text-xs font-medium text-danger transition-colors hover:bg-danger-soft/70 disabled:cursor-not-allowed disabled:border-line disabled:bg-surface-muted disabled:text-fg-subtle"
                >
                  <Trash2 size={13} aria-hidden="true" />
                  {t("Hapus", "Delete")}
                </button>
              ) : null}

              {selectedRole && !readOnly ? (
                <>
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
                </>
              ) : null}
            </div>
          </header>

          {selectedRole?.is_locked ? (
            <p className="rounded-card bg-accent-soft p-3 text-sm text-accent">
              {t(
                "Super Admin selalu memiliki seluruh akses. Permission role ini tidak dapat diubah.",
                "Super Admin always has full access. This role's permissions cannot be changed.",
              )}
            </p>
          ) : null}

          {selectedRole?.is_custom && !selectedRole.can_delete ? (
            <p className="rounded-card bg-warning-soft px-3 py-2 text-xs font-medium text-warning">
              {t(
                "Role ini masih dipakai oleh {count} user dan belum dapat dihapus.",
                "This role is still assigned to {count} users and cannot be deleted yet.",
                { count: selectedRole.user_count },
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

      {roleFormOpen ? (
        <RoleFormModal
          open={roleFormOpen}
          role={editingRole}
          roles={data.roles}
          saving={isFormSaving}
          onClose={closeRoleForm}
          onSubmit={handleRoleFormSubmit}
        />
      ) : null}
    </div>
  );
}
