import { Navigate } from "react-router";
import { useAuth } from "@/context/AuthContext";
import { useLanguage } from "@/context/LanguageContext";

/* -------------------------------------------------------------------------- */
/*                                 ROLE ROUTE                                  */
/* -------------------------------------------------------------------------- */
/*
 * Sama seperti PermissionRoute, tapi gate-nya berdasarkan role
 * (mis. "super_admin"), bukan permission.
 *
 * Dipakai untuk halaman yang memang cuma boleh dibuka satu role tertentu,
 * seperti /dashboard yang cuma untuk Super Admin -- Admin & User diarahkan
 * ke /my-work.
 */

type RoleRouteProps = {
  role: string;
  redirectTo?: string;
  children: React.ReactNode;
};

export default function RoleRoute({
  role,
  redirectTo = "/my-work",
  children,
}: RoleRouteProps) {
  const auth = useAuth();
  const { t } = useLanguage();

  // Tunggu getMe selesai. Tanpa ini, RoleRoute melihat user kosong saat
  // reload halaman dan langsung melempar Super Admin ke dashboard.
  if (auth.loading) {
    return <div>{t("Memuat...", "Loading...")}</div>;
  }

  // try/catch + default false: kalau hasRole() belum siap atau errornya tak
  // terduga, jangan sampai malah meloloskan akses -- fallback-nya aman
  // (redirect), bukan tampil.
  const hasRole = (() => {
    try {
      return typeof auth?.hasRole === "function"
        ? !!auth.hasRole(role)
        : false;
    } catch {
      return false;
    }
  })();

  if (!hasRole) {
    return <Navigate to={redirectTo} replace />;
  }

  return <>{children}</>;
}
