import type { PermissionCatalogModule } from "@/features/user/types";

export interface RoleSummary {
  id: number;
  name: string;
  label: string;
  description: string;
  is_super_admin: boolean;
  is_locked: boolean;
  is_system: boolean;
  is_custom: boolean;
  can_edit_name: boolean;
  can_delete: boolean;
  user_count: number;
  permission_count: number;
  permissions: string[];
}

export interface RoleOption {
  id: number;
  name: string;
  label: string;
  is_system: boolean;
  is_locked: boolean;
  user_count: number;
  permission_count: number;
}

export interface RoleCreatePayload {
  name: string;
  label: string;
  description: string;
  permissions: string[];
}

export interface RoleUpdatePayload {
  name?: string;
  label?: string;
  description?: string;
  permissions?: string[];
}

export interface RoleAccessData {
  roles: RoleSummary[];
  permission_catalog: PermissionCatalogModule[];
  dependencies: Record<string, string[]>;
  total_permissions: number;
}
