import { useEffect, useMemo, useRef, useState } from "react";
import { Search, X } from "lucide-react";

import { useLanguage } from "@/context/LanguageContext";
import type { PermissionCatalogModule } from "@/features/user/types";

type Props = {
  modules: PermissionCatalogModule[];
  selected: Set<string>;
  readOnly: boolean;
  onToggle: (name: string, checked: boolean) => void;
  onToggleModule: (module: PermissionCatalogModule, checked: boolean) => void;
};

function ModuleCheckbox({
  checked,
  indeterminate,
  disabled,
  onChange,
  label,
}: {
  checked: boolean;
  indeterminate: boolean;
  disabled: boolean;
  onChange: (checked: boolean) => void;
  label: string;
}) {
  const ref = useRef<HTMLInputElement>(null);

  useEffect(() => {
    if (ref.current) ref.current.indeterminate = indeterminate;
  }, [indeterminate]);

  return (
    <input
      ref={ref}
      type="checkbox"
      checked={checked}
      disabled={disabled}
      aria-label={label}
      onChange={(event) => onChange(event.target.checked)}
      className="size-4 rounded border-line text-accent focus:ring-accent/40 disabled:cursor-not-allowed disabled:opacity-60"
    />
  );
}

export default function PermissionMatrix({
  modules,
  selected,
  readOnly,
  onToggle,
  onToggleModule,
}: Props) {
  const { t, locale } = useLanguage();
  const [query, setQuery] = useState("");

  const visibleModules = useMemo(() => {
    const keyword = query.trim().toLocaleLowerCase(locale);
    if (!keyword) return modules;

    return modules.flatMap((module) => {
      const moduleMatches = `${module.key} ${module.label} ${module.description}`
        .toLocaleLowerCase(locale)
        .includes(keyword);

      const permissions = moduleMatches
        ? module.permissions
        : module.permissions.filter((permission) =>
            `${permission.name} ${permission.label}`
              .toLocaleLowerCase(locale)
              .includes(keyword),
          );

      return permissions.length ? [{ ...module, permissions }] : [];
    });
  }, [locale, modules, query]);

  return (
    <div className="space-y-4">
      <div className="relative">
        <Search
          className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-fg-subtle"
          aria-hidden="true"
        />
        <input
          type="search"
          value={query}
          onChange={(event) => setQuery(event.target.value)}
          placeholder={t("Cari permission", "Search permissions")}
          aria-label={t("Cari permission", "Search permissions")}
          className="h-9 w-full rounded-control border border-transparent bg-surface-muted/60 pl-9 pr-9 text-sm text-fg outline-none transition-colors placeholder:text-fg-subtle focus:border-accent/40 focus:bg-surface focus:ring-2 focus:ring-accent/15 [&::-webkit-search-cancel-button]:hidden"
        />
        {query ? (
          <button
            type="button"
            onClick={() => setQuery("")}
            aria-label={t("Hapus pencarian", "Clear search")}
            className="absolute right-1 top-1/2 flex h-7 w-7 -translate-y-1/2 items-center justify-center rounded-[7px] text-fg-subtle hover:bg-surface-muted hover:text-fg"
          >
            <X className="h-3.5 w-3.5" aria-hidden="true" />
          </button>
        ) : null}
      </div>

      {visibleModules.length === 0 ? (
        <p className="rounded-card border border-line bg-surface-muted/40 p-4 text-sm text-fg-muted">
          {t("Tidak ada permission yang cocok.", "No matching permissions.")}
        </p>
      ) : (
        visibleModules.map((module) => {
          const total = module.permissions.length;
          const count = module.permissions.filter((permission) =>
            selected.has(permission.name),
          ).length;
          const all = total > 0 && count === total;
          const some = count > 0 && !all;

          return (
            <section
              key={module.key}
              className="rounded-card border border-line bg-surface"
            >
              <header className="flex items-start gap-3 border-b border-line p-4">
                <ModuleCheckbox
                  checked={all}
                  indeterminate={some}
                  disabled={readOnly}
                  onChange={(checked) => onToggleModule(module, checked)}
                  label={t("Pilih semua {module}", "Select all {module}", {
                    module: module.label,
                  })}
                />
                <div className="min-w-0 flex-1">
                  <h3 className="text-sm font-semibold text-fg">
                    {module.label}
                  </h3>
                  <p className="mt-0.5 text-xs text-fg-muted">
                    {module.description}
                  </p>
                </div>
                <span className="shrink-0 text-2xs tabular-nums text-fg-subtle">
                  {count}/{total}
                </span>
              </header>

              <div className="divide-y divide-line/70">
                {module.permissions.map((permission) => (
                  <label
                    key={permission.name}
                    className={`flex items-start gap-3 px-4 py-2.5 ${
                      readOnly
                        ? "cursor-not-allowed"
                        : "cursor-pointer hover:bg-surface-muted/40"
                    }`}
                  >
                    <input
                      type="checkbox"
                      checked={selected.has(permission.name)}
                      disabled={readOnly}
                      onChange={(event) =>
                        onToggle(permission.name, event.target.checked)
                      }
                      className="mt-0.5 size-4 rounded border-line text-accent focus:ring-accent/40 disabled:cursor-not-allowed disabled:opacity-60"
                    />
                    <span className="min-w-0 flex-1">
                      <span className="block text-sm text-fg">
                        {permission.label}
                      </span>
                      <span className="block font-mono text-2xs text-fg-subtle">
                        {permission.name}
                      </span>
                    </span>
                  </label>
                ))}
              </div>
            </section>
          );
        })
      )}
    </div>
  );
}
