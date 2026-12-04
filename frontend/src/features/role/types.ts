import type { PermissionCatalogModule } from "@/features/user/types";

export interface RoleSummary {
  id: number;
  name: string;
  label: string;
  description: string;
  is_super_admin: boolean;
  is_locked: boolean;
  user_count: number;
  permission_count: number;
  permissions: string[];
}

export interface RoleAccessData {
  roles: RoleSummary[];
  permission_catalog: PermissionCatalogModule[];
  dependencies: Record<string, string[]>;
  total_permissions: number;
}
