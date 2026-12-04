import api from "@/lib/axios";
import type {
  RoleAccessData,
  RoleCreatePayload,
  RoleOption,
  RoleSummary,
  RoleUpdatePayload,
} from "../types";

export const getRoleAccess = async (): Promise<RoleAccessData> => {
  const res = await api.get("/roles");
  return res.data.data;
};

export const getRoleOptions = async (): Promise<RoleOption[]> => {
  const res = await api.get("/roles/options");
  return res.data.data;
};

export const createRole = async (
  payload: RoleCreatePayload,
): Promise<RoleSummary> => {
  const res = await api.post("/roles", payload);
  return res.data.data;
};

export const updateRole = async (
  roleId: number,
  payload: RoleUpdatePayload,
): Promise<RoleSummary> => {
  const res = await api.put(`/roles/${roleId}`, payload);
  return res.data.data;
};

export const updateRolePermissions = async (
  roleId: number,
  permissions: string[],
): Promise<RoleSummary> => updateRole(roleId, { permissions });

export const deleteRole = async (roleId: number): Promise<void> => {
  await api.delete(`/roles/${roleId}`);
};
