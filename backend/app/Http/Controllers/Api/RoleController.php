<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ActivityLogService;
use App\Support\PermissionCatalog;
use App\Support\RoleCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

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
                'roles' => $roles->map(fn (Role $role) => $this->rolePayload($role, $permissions->all()))->all(),
                'permission_catalog' => PermissionCatalog::metadataFor($permissions),
                'dependencies' => $this->dependencyMap($permissions),
                'total_permissions' => $permissions->count(),
            ],
        ]);
    }

    public function update(Request $request, Role $role): JsonResponse
    {
        $this->authorizeSuperAdmin($request);

        abort_unless($role->guard_name === 'web', 404);

        abort_if(
            $role->name === 'super_admin',
            403,
            'Role Super Admin tidak dapat diubah.'
        );

        $validated = $request->validate([
            'permissions' => ['present', 'array', 'min:1'],
            'permissions.*' => [
                'string',
                'distinct',
                Rule::exists('permissions', 'name')->where('guard_name', 'web'),
            ],
        ]);

        $available = Permission::query()
            ->where('guard_name', 'web')
            ->pluck('name')
            ->all();

        $normalized = $this->withDependencies($validated['permissions'], $available);
        $before = $role->permissions()->pluck('name')->sort()->values();

        DB::transaction(function () use ($request, $role, $normalized, $before) {
            $role->syncPermissions($normalized->all());

            ActivityLogService::log(
                $request->user(),
                'role',
                null,
                'permissions_updated',
                "Mengubah akses role {$role->name}",
                [
                    'role_id' => (string) $role->id,
                    'role_name' => $role->name,
                    'added' => $normalized->diff($before)->values()->all(),
                    'removed' => $before->diff($normalized)->values()->all(),
                ]
            );
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $role->load('permissions:id,name');
        $role->users_count = $role->users()->count();

        return response()->json([
            'message' => 'Akses role berhasil diperbarui.',
            'data' => $this->rolePayload($role, $available),
        ]);
    }

    private function withDependencies(array $permissions, array $available): Collection
    {
        $availableLookup = array_flip($available);
        $normalized = collect($permissions)->unique()->values();
        $queue = $normalized->all();

        while ($queue !== []) {
            $permission = array_shift($queue);

            foreach (PermissionCatalog::dependenciesFor($permission) as $dependency) {
                if (
                    $dependency !== $permission
                    && isset($availableLookup[$dependency])
                    && ! $normalized->contains($dependency)
                ) {
                    $normalized->push($dependency);
                    $queue[] = $dependency;
                }
            }
        }

        return $normalized->sort()->values();
    }

    private function rolePayload(Role $role, array $available = []): array
    {
        $metadata = RoleCatalog::for($role->name);

        $permissions = $role->name === 'super_admin' && $available !== []
            ? collect($available)
            : $role->permissions->pluck('name');

        $permissions = $permissions->sort()->values();

        return [
            'id' => $role->id,
            'name' => $role->name,
            'label' => $metadata['label'],
            'description' => $metadata['description'],
            'is_super_admin' => $role->name === 'super_admin',
            'is_locked' => $role->name === 'super_admin',
            'user_count' => $role->users_count ?? 0,
            'permission_count' => $permissions->count(),
            'permissions' => $permissions->all(),
        ];
    }

    private function dependencyMap(iterable $permissions): array
    {
        $available = collect($permissions)->flip();
        $map = [];

        foreach ($permissions as $permission) {
            $map[$permission] = collect(PermissionCatalog::dependenciesFor($permission))
                ->filter(fn (string $dependency) => $dependency !== $permission && $available->has($dependency))
                ->values()
                ->all();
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
