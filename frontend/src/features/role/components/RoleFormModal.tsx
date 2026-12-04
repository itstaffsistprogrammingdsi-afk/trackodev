import { useState, type FormEvent } from "react";
import { Loader2 } from "lucide-react";

import { Modal } from "@/components/ui/modal";
import { useLanguage } from "@/context/LanguageContext";
import type { RoleSummary } from "../types";

export type RoleFormValues = {
  name: string;
  label: string;
  description: string;
  permissions?: string[];
};

interface Props {
  open: boolean;
  role: RoleSummary | null;
  roles: RoleSummary[];
  saving: boolean;
  onClose: () => void;
  onSubmit: (values: RoleFormValues) => void | Promise<void>;
}

const ROLE_NAME_PATTERN = /^[a-z][a-z0-9_]*$/;

function slugifyRoleName(value: string): string {
  const slug = value
    .normalize("NFKD")
    .replace(/[\u0300-\u036f]/g, "")
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, "_")
    .replace(/^_+|_+$/g, "")
    .replace(/_+/g, "_")
    .slice(0, 50);

  if (!slug) return "";
  return /^[a-z]/.test(slug) ? slug : `role_${slug}`;
}

export default function RoleFormModal({
  open,
  role,
  roles,
  saving,
  onClose,
  onSubmit,
}: Props) {
  const { t } = useLanguage();
  const isEdit = Boolean(role);
  const canEditName = !role || role.can_edit_name;
  const copySources = roles.filter((item) => !item.is_locked);

  const [label, setLabel] = useState(role?.label ?? "");
  const [name, setName] = useState(role?.name ?? "");
  const [description, setDescription] = useState(role?.description ?? "");
  const [nameTouched, setNameTouched] = useState(isEdit);
  const [copyFromId, setCopyFromId] = useState<number | null>(() => {
    if (isEdit) return null;

    return (
      copySources.find((item) => item.name === "user")?.id ??
      copySources[0]?.id ??
      null
    );
  });
  const [error, setError] = useState("");

  const copySource =
    copySources.find((item) => item.id === copyFromId) ?? null;

  const handleLabelChange = (value: string) => {
    setLabel(value);
    setError("");

    if (!nameTouched) {
      setName(slugifyRoleName(value));
    }
  };

  const submit = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();

    const trimmedLabel = label.trim();
    const trimmedName = name.trim();

    if (!trimmedLabel) {
      setError(t("Label role wajib diisi.", "Role label is required."));
      return;
    }

    if (!trimmedName) {
      setError(t("Nama role wajib diisi.", "Role name is required."));
      return;
    }

    if (!ROLE_NAME_PATTERN.test(trimmedName)) {
      setError(
        t(
          "Nama role hanya boleh huruf kecil, angka, dan garis bawah, serta diawali huruf.",
          "Role name must start with a letter and use only lowercase letters, numbers, and underscores.",
        ),
      );
      return;
    }

    if (!isEdit || role?.can_edit_name) {
      const isSystemName = roles.some(
        (item) => item.is_system && item.name === trimmedName,
      );
      if (isSystemName) {
        setError(
          t(
            "Nama role sistem tidak dapat digunakan.",
            "A system role name cannot be used.",
          ),
        );
        return;
      }

      const isDuplicate = roles.some(
        (item) => item.id !== role?.id && item.name === trimmedName,
      );
      if (isDuplicate) {
        setError(t("Nama role sudah digunakan.", "Role name is already used."));
        return;
      }
    }

    if (!isEdit && !copySource) {
      setError(
        t(
          "Pilih role sumber akses terlebih dahulu.",
          "Choose a source role for access first.",
        ),
      );
      return;
    }

    if (!isEdit && copySource && copySource.permissions.length === 0) {
      setError(
        t(
          "Role sumber belum memiliki permission. Pilih role lain.",
          "The source role has no permissions yet. Choose another role.",
        ),
      );
      return;
    }

    setError("");
    void onSubmit({
      name: trimmedName,
      label: trimmedLabel,
      description: description.trim(),
      ...(isEdit ? {} : { permissions: copySource?.permissions ?? [] }),
    });
  };

  return (
    <Modal
      isOpen={open}
      onClose={onClose}
      ariaLabelledBy="role-form-title"
      className="max-w-lg"
    >
      <form onSubmit={submit} className="p-5 sm:p-6">
        <div className="pr-10">
          <h2
            id="role-form-title"
            className="text-lg font-semibold tracking-heading text-fg"
          >
            {isEdit ? t("Edit role", "Edit role") : t("Tambah role", "Add role")}
          </h2>
          <p className="mt-1 text-sm leading-6 text-fg-muted">
            {isEdit
              ? t(
                  "Ubah nama tampilan dan deskripsi role. Akses diatur lewat matrix di halaman utama.",
                  "Change the role label and description. Access is managed in the matrix on the main page.",
                )
              : t(
                  "Buat role baru, lalu sesuaikan aksesnya di matrix.",
                  "Create a new role, then adjust its access in the matrix.",
                )}
          </p>
        </div>

        <div className="mt-5 space-y-4">
          <div>
            <label
              htmlFor="role-label"
              className="mb-1.5 block text-xs font-medium text-fg-muted"
            >
              {t("Label role", "Role label")}
            </label>
            <input
              id="role-label"
              value={label}
              onChange={(event) => handleLabelChange(event.target.value)}
              maxLength={100}
              disabled={saving}
              placeholder={t("Contoh: Content Editor", "Example: Content Editor")}
              className="h-10 w-full rounded-control border border-line bg-surface px-3 text-sm text-fg outline-none transition-colors placeholder:text-fg-subtle focus:border-accent focus:ring-2 focus:ring-accent/15 disabled:cursor-not-allowed disabled:opacity-60"
            />
          </div>

          <div>
            <label
              htmlFor="role-name"
              className="mb-1.5 block text-xs font-medium text-fg-muted"
            >
              {t("Nama role", "Role name")}
            </label>
            <input
              id="role-name"
              value={name}
              onChange={(event) => {
                setName(event.target.value);
                setNameTouched(true);
                setError("");
              }}
              maxLength={50}
              disabled={saving || !canEditName}
              placeholder="content_editor"
              className="h-10 w-full rounded-control border border-line bg-surface px-3 font-mono text-sm text-fg outline-none transition-colors placeholder:text-fg-subtle focus:border-accent focus:ring-2 focus:ring-accent/15 disabled:cursor-not-allowed disabled:bg-surface-muted disabled:text-fg-subtle"
            />
            <p className="mt-1.5 text-2xs leading-4 text-fg-subtle">
              {canEditName
                ? t(
                    "Dipakai oleh API. Huruf kecil, angka, dan garis bawah.",
                    "Used by the API. Lowercase letters, numbers, and underscores.",
                  )
                : t(
                    "Nama role sistem tidak dapat diubah.",
                    "System role names cannot be changed.",
                  )}
            </p>
          </div>

          <div>
            <div className="mb-1.5 flex items-center justify-between gap-2">
              <label
                htmlFor="role-description"
                className="text-xs font-medium text-fg-muted"
              >
                {t("Deskripsi", "Description")}
              </label>
              <span className="text-2xs tabular-nums text-fg-subtle">
                {description.length}/500
              </span>
            </div>
            <textarea
              id="role-description"
              value={description}
              onChange={(event) => {
                setDescription(event.target.value);
                setError("");
              }}
              maxLength={500}
              rows={3}
              disabled={saving}
              placeholder={t(
                "Jelaskan cakupan role ini...",
                "Describe what this role is for...",
              )}
              className="w-full resize-y rounded-control border border-line bg-surface px-3 py-2.5 text-sm text-fg outline-none transition-colors placeholder:text-fg-subtle focus:border-accent focus:ring-2 focus:ring-accent/15 disabled:cursor-not-allowed disabled:opacity-60"
            />
          </div>

          {!isEdit ? (
            <div>
              <label
                htmlFor="role-copy-source"
                className="mb-1.5 block text-xs font-medium text-fg-muted"
              >
                {t("Salin akses dari", "Copy access from")}
              </label>
              <select
                id="role-copy-source"
                value={copyFromId ?? ""}
                onChange={(event) => {
                  setCopyFromId(
                    event.target.value ? Number(event.target.value) : null,
                  );
                  setError("");
                }}
                disabled={saving}
                className="h-10 w-full rounded-control border border-line bg-surface px-3 text-sm text-fg outline-none transition-colors focus:border-accent focus:ring-2 focus:ring-accent/15 disabled:cursor-not-allowed disabled:opacity-60"
              >
                {copySources.length === 0 ? (
                  <option value="">
                    {t("Tidak ada role sumber", "No source role available")}
                  </option>
                ) : null}
                {copySources.map((item) => (
                  <option key={item.id} value={item.id}>
                    {item.label} ({item.permission_count}{" "}
                    {t("akses", "permissions")})
                  </option>
                ))}
              </select>
              <p className="mt-1.5 text-2xs leading-4 text-fg-subtle">
                {t(
                  "Permission awal disalin dari role yang dipilih. Setelah dibuat, atur ulang di matrix.",
                  "Initial permissions are copied from the selected role. Adjust them in the matrix after creation.",
                )}
              </p>
            </div>
          ) : null}

          {error ? (
            <p role="alert" className="text-xs font-medium text-danger">
              {error}
            </p>
          ) : null}
        </div>

        <div className="mt-6 flex justify-end gap-2">
          <button
            type="button"
            onClick={onClose}
            disabled={saving}
            className="h-9 rounded-control border border-line bg-surface px-3.5 text-sm font-medium text-fg-muted transition-colors hover:bg-surface-muted hover:text-fg disabled:cursor-not-allowed disabled:opacity-50"
          >
            {t("Batal", "Cancel")}
          </button>
          <button
            type="submit"
            disabled={saving}
            className="inline-flex h-9 items-center gap-1.5 rounded-control bg-accent px-3.5 text-sm font-medium text-accent-fg transition-colors hover:bg-accent-strong disabled:cursor-not-allowed disabled:opacity-50"
          >
            {saving ? (
              <Loader2
                size={15}
                className="animate-spin motion-reduce:animate-none"
                aria-hidden="true"
              />
            ) : null}
            {saving
              ? t("Menyimpan...", "Saving...")
              : isEdit
                ? t("Simpan perubahan", "Save changes")
                : t("Buat role", "Create role")}
          </button>
        </div>
      </form>
    </Modal>
  );
}
