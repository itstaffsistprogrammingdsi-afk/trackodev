import api from "@/lib/axios";
import type { RoleAccessData, RoleSummary } from "../types";

export const getRoleAccess = async (): Promise<RoleAccessData> => {
  const res = await api.get("/roles");
  return res.data.data;
};

export const updateRolePermissions = async (
  roleId: number,
  permissions: string[],
): Promise<RoleSummary> => {
  const res = await api.put(`/roles/${roleId}`, { permissions });
  return res.data.data;
};
