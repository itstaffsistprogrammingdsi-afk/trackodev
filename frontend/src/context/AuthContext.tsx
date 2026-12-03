import {
  createContext,
  useContext,
  useEffect,
  useState,
  ReactNode,
} from "react";

import {
  getMe,
  User,
} from "../lib/auth.service";

import {
  getToken,
  getUser,
} from "../lib/authStore";

// ============================================
// CONTEXT TYPE
// ============================================

type AuthContextType = {
  user: User | null;

  loading: boolean;

  setUser: (
    user: User | null
  ) => void;

  loadUser: () => Promise<void>;

  hasRole: (
    role: string
  ) => boolean;

  /**
   * Otoritas penuh atas divisi: Manager atau SPV.
   * Cerminan dari User::managesDivision() di backend.
   */
  managesDivision: () => boolean;

  /**
   * Scope data satu divisi: Manager, SPV, Admin, atau Koordinator.
   * Cerminan dari User::hasDivisionScope() di backend.
   */
  hasDivisionScope: () => boolean;

  can: (
    permission: string
  ) => boolean;
};

// ============================================
// CONTEXT
// ============================================

const AuthContext =
  createContext<AuthContextType | null>(
    null
  );

// ============================================
// PROVIDER
// ============================================

export const AuthProvider = ({
  children,
}: {
  children: ReactNode;
}) => {

const [user, setUser] =
  useState<User | null>(null);

const [loading, setLoading] =
  useState(true);

  // ==========================================
  // LOAD USER
  // ==========================================

const loadUser = async (): Promise<void> => {
  setLoading(true);

  try {
    const token = getToken();

    if (!token) {
      setUser(null);
      return;
    }

    const cached = getUser();

    if (cached) {
      setUser(cached);
    }

    const fresh = await getMe();

    if (fresh) {
      setUser(fresh);

      localStorage.setItem(
        "user",
        JSON.stringify(fresh)
      );
    }
  } catch (error) {
    console.error(error);

    /**
     * JANGAN hapus token di sini
     */

    setUser(null);
  } finally {
    setLoading(false);
  }
};

  // ==========================================
  // INIT
  // ==========================================

  useEffect(() => {
    loadUser();
  }, []);

  // ==========================================
  // ROLE CHECK
  // ==========================================

  const hasRole = (
    role: string
  ): boolean => {

    return (
      user?.roles?.includes(role)
      ?? false
    );
  };

  const managesDivision = (): boolean => {
    const roles = user?.roles ?? [];

    return roles.includes("manager") || roles.includes("spv");
  };

  const hasDivisionScope = (): boolean => {
    const roles = user?.roles ?? [];

    return (
      roles.includes("manager") ||
      roles.includes("spv") ||
      roles.includes("admin") ||
      roles.includes("koordinator")
    );
  };

  // ==========================================
  // PERMISSION CHECK
  // ==========================================

const can = (
  permission: string
): boolean => {
  // Super Admin memiliki akses penuh. Menyamakan aturan ini dengan sidebar
  // mencegah menu yang terlihat justru ditolak oleh PermissionRoute.
  if (user?.roles?.includes("super_admin")) {
    return true;
  }

  return (
    user?.permissions?.includes(permission)
    ?? false
  );
};

  // ==========================================
  // PROVIDER
  // ==========================================

  return (
    <AuthContext.Provider
      value={{
        user,
        loading,
        setUser,
        loadUser,
        hasRole,
        managesDivision,
        hasDivisionScope,
        can,
      }}
    >
      {children}
    </AuthContext.Provider>
  );
};

// ============================================
// HOOK
// ============================================

export const useAuth = () => {

  const context =
    useContext(AuthContext);

  if (!context) {
    throw new Error(
      "useAuth must be used within AuthProvider"
    );
  }

  return context;
};