import {
  useMutation,
  useQuery,
  useQueryClient,
  type QueryClient,
} from "@tanstack/react-query";

import * as api from "../api/role.api";
import type {
  RoleAccessData,
  RoleCreatePayload,
  RoleSummary,
  RoleUpdatePayload,
} from "../types";

export const roleAccessKey = ["roles", "access"] as const;
export const roleOptionsKey = ["roles", "options"] as const;

const ROLE_ORDER = [
  "super_admin",
  "manager",
  "spv",
  "admin",
  "koordinator",
  "user",
];

const sortRoles = (roles: RoleSummary[]): RoleSummary[] =>
  [...roles].sort((left, right) => {
    const leftIndex = ROLE_ORDER.indexOf(left.name);
    const rightIndex = ROLE_ORDER.indexOf(right.name);
    const leftKey = leftIndex === -1 ? ROLE_ORDER.length : leftIndex;
    const rightKey = rightIndex === -1 ? ROLE_ORDER.length : rightIndex;

    if (leftKey !== rightKey) return leftKey - rightKey;

    return left.label.localeCompare(right.label);
  });

const upsertRole = (
  roles: RoleSummary[],
  updated: RoleSummary,
): RoleSummary[] => {
  const exists = roles.some((role) => role.id === updated.id);

  return sortRoles(
    exists
      ? roles.map((role) => (role.id === updated.id ? updated : role))
      : [...roles, updated],
  );
};

const syncRoleCache = (queryClient: QueryClient, updated: RoleSummary) => {
  queryClient.setQueryData<RoleAccessData>(roleAccessKey, (current) =>
    current
      ? { ...current, roles: upsertRole(current.roles, updated) }
      : current,
  );
  void queryClient.invalidateQueries({ queryKey: roleAccessKey });
  void queryClient.invalidateQueries({ queryKey: roleOptionsKey });
};

export const useRoleAccess = () =>
  useQuery({
    queryKey: roleAccessKey,
    queryFn: api.getRoleAccess,
    staleTime: 30_000,
    refetchOnWindowFocus: false,
  });

export const useRoleOptions = () =>
  useQuery({
    queryKey: roleOptionsKey,
    queryFn: api.getRoleOptions,
    staleTime: 60_000,
    refetchOnWindowFocus: false,
  });

export const useCreateRole = () => {
  const queryClient = useQueryClient();

  return useMutation({
    mutationFn: (payload: RoleCreatePayload) => api.createRole(payload),
    onSuccess: (created) => {
      queryClient.setQueryData<RoleAccessData>(roleAccessKey, (current) =>
        current
          ? { ...current, roles: upsertRole(current.roles, created) }
          : current,
      );
      void queryClient.invalidateQueries({ queryKey: roleAccessKey });
      void queryClient.invalidateQueries({ queryKey: roleOptionsKey });
    },
  });
};

export const useUpdateRole = () => {
  const queryClient = useQueryClient();

  return useMutation({
    mutationFn: ({
      roleId,
      payload,
    }: {
      roleId: number;
      payload: RoleUpdatePayload;
    }) => api.updateRole(roleId, payload),
    onSuccess: (updated) => syncRoleCache(queryClient, updated),
  });
};

export const useUpdateRolePermissions = () => {
  const queryClient = useQueryClient();

  return useMutation({
    mutationFn: ({
      roleId,
      permissions,
    }: {
      roleId: number;
      permissions: string[];
    }) => api.updateRolePermissions(roleId, permissions),
    onSuccess: (updated) => syncRoleCache(queryClient, updated),
  });
};

export const useDeleteRole = () => {
  const queryClient = useQueryClient();

  return useMutation({
    mutationFn: (roleId: number) => api.deleteRole(roleId),
    onSuccess: (_data, roleId) => {
      queryClient.setQueryData<RoleAccessData>(roleAccessKey, (current) =>
        current
          ? {
              ...current,
              roles: current.roles.filter((role) => role.id !== roleId),
            }
          : current,
      );
      void queryClient.invalidateQueries({ queryKey: roleAccessKey });
      void queryClient.invalidateQueries({ queryKey: roleOptionsKey });
    },
  });
};
