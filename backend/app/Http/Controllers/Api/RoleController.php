<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\PermissionCatalog;
use App\Support\RoleCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class RoleController extends Controller
{
    private const ROLE_ORDER = [
        'super_admin',
        'manager',
        'spv',
        'admin',
        'koordinator',
        'hrd',
        'user',
    ];

    public function index(Request $request): JsonResponse
    {
        $this->authorizeSuperAdmin($request);

        $permissions = Permission::query()
            ->where('guard_name', 'web')
            ->orderBy('name')
            ->pluck('name');

        $roles = Role::query()
            ->where('guard_name', 'web')
            ->with('permissions:id,name')
            ->get()
            ->each(fn (Role $role) => $role->users_count = $role->users()->count())
            ->sortBy(fn (Role $role) => $this->roleSortKey($role))
            ->values();

        return response()->json([
            'data' => [
                'roles' => $roles->map(fn (Role $role) => $this->rolePayload($role))->all(),
                'permission_catalog' => PermissionCatalog::metadataFor($permissions),
                'dependencies' => $this->dependencyMap($permissions),
                'total_permissions' => $permissions->count(),
            ],
        ]);
    }

    private function rolePayload(Role $role): array
    {
        $metadata = RoleCatalog::for($role->name);

        return [
            'id' => $role->id,
            'name' => $role->name,
            'label' => $metadata['label'],
            'description' => $metadata['description'],
            'is_super_admin' => $role->name === 'super_admin',
            'is_locked' => $role->name === 'super_admin',
            'user_count' => $role->users_count ?? 0,
            'permission_count' => $role->permissions->count(),
            'permissions' => $role->permissions->pluck('name')->sort()->values()->all(),
        ];
    }

    private function dependencyMap(iterable $permissions): array
    {
        $map = [];

        foreach ($permissions as $permission) {
            $map[$permission] = PermissionCatalog::dependenciesFor($permission);
        }

        return $map;
    }

    private function roleSortKey(Role $role): string
    {
        $index = array_search($role->name, self::ROLE_ORDER, true);

        return sprintf('%02d-%s', $index === false ? 99 : $index, $role->name);
    }

    private function authorizeSuperAdmin(Request $request): void
    {
        abort_unless(
            $request->user()?->isSuperAdmin(),
            403,
            'Hanya Super Admin yang dapat mengelola akses role.'
        );
    }
}
