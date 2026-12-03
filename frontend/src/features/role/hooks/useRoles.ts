import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import * as api from "../api/role.api";

export const roleAccessKey = ["roles", "access"] as const;

export const useRoleAccess = () =>
  useQuery({
    queryKey: roleAccessKey,
    queryFn: api.getRoleAccess,
    staleTime: 30_000,
    refetchOnWindowFocus: false,
  });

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
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: roleAccessKey });
    },
  });
};
