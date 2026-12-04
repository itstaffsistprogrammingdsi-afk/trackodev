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
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RoleController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->authorizeSuperAdmin($request);

        $permissions = $this->permissionNames();

        $roles = $this->rolesQuery()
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

    /**
     * Daftar ringkas untuk dropdown User Management.
     */
    public function options(Request $request): JsonResponse
    {
        $this->authorizeSuperAdmin($request);

        $roles = $this->rolesQuery()
            ->withCount('permissions')
            ->get()
            ->each(fn (Role $role) => $role->users_count = $role->users()->count())
            ->sortBy(fn (Role $role) => $this->roleSortKey($role))
            ->values()
            ->map(fn (Role $role) => [
                'id' => $role->id,
                'name' => $role->name,
                'label' => $this->labelFor($role),
                'is_system' => RoleCatalog::isSystem($role->name),
                'is_locked' => $role->name === 'super_admin',
                'user_count' => (int) ($role->users_count ?? 0),
                'permission_count' => (int) ($role->permissions_count ?? 0),
            ]);

        return response()->json(['data' => $roles]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeSuperAdmin($request);

        if ($request->has('name')) {
            $request->merge(['name' => $this->normalizeRoleName((string) $request->input('name'))]);
        }

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:50',
                'regex:/^[a-z][a-z0-9_]*$/',
                Rule::notIn(RoleCatalog::systemNames()),
                $this->uniqueRoleNameRule(),
            ],
            'label' => ['required', 'string', 'max:100', 'regex:/\S/'],
            'description' => ['nullable', 'string', 'max:500'],
            'permissions' => ['required', 'array', 'min:1'],
            'permissions.*' => $this->permissionRule(),
        ], $this->validationMessages());

        $available = $this->permissionNames()->all();
        $normalized = $this->withDependencies($validated['permissions'], $available);

        $role = DB::transaction(function () use ($request, $validated, $normalized) {
            $role = Role::create([
                'name' => $validated['name'],
                'guard_name' => 'web',
            ]);

            // forceFill: metadata role bukan kolom bawaan Spatie, dan cache
            // guardable-columns Eloquent bisa terbentuk sebelum migration
            // menambahkan kolom label/description.
            $role->forceFill([
                'label' => trim($validated['label']),
                'description' => $this->normalizeDescription($validated['description'] ?? null),
            ])->save();

            $role->syncPermissions($normalized->all());

            ActivityLogService::log(
                $request->user(),
                'role',
                null,
                'created',
                "Membuat role {$role->name}",
                [
                    'role_id' => (string) $role->id,
                    'role_name' => $role->name,
                    'label' => $role->label,
                    'permissions' => $normalized->all(),
                ]
            );

            return $role;
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $role->load('permissions:id,name');
        $role->users_count = 0;

        return response()->json([
            'message' => 'Role berhasil dibuat.',
            'data' => $this->rolePayload($role, $available),
        ], 201);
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

        $isSystem = RoleCatalog::isSystem($role->name);

        if ($request->has('name')) {
            $request->merge(['name' => $this->normalizeRoleName((string) $request->input('name'))]);
        }

        $validated = $request->validate([
            'name' => $isSystem
                ? ['sometimes', 'string', Rule::in([$role->name])]
                : [
                    'sometimes',
                    'required',
                    'string',
                    'max:50',
                    'regex:/^[a-z][a-z0-9_]*$/',
                    Rule::notIn(RoleCatalog::systemNames()),
                    $this->uniqueRoleNameRule($role->id),
                ],
            'label' => ['sometimes', 'required', 'string', 'max:100', 'regex:/\S/'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'permissions' => ['sometimes', 'array', 'min:1'],
            'permissions.*' => $this->permissionRule(),
        ], $this->validationMessages());

        $available = $this->permissionNames()->all();
        $normalized = array_key_exists('permissions', $validated)
            ? $this->withDependencies($validated['permissions'], $available)
            : null;

        $before = $role->permissions()->pluck('name')->sort()->values();
        $previousName = $role->name;
        $previousLabel = $this->labelFor($role);
        $previousDescription = $this->descriptionFor($role);
        $changes = [];

        DB::transaction(function () use (
            $request,
            $role,
            $validated,
            $normalized,
            $before,
            $previousName,
            $previousLabel,
            $previousDescription,
            &$changes
        ) {
            $updates = [];

            if (array_key_exists('name', $validated) && $validated['name'] !== $role->name) {
                $updates['name'] = $validated['name'];
                $changes['name'] = ['from' => $previousName, 'to' => $validated['name']];
            }

            if (array_key_exists('label', $validated)) {
                $label = trim($validated['label']);

                if ($label !== $previousLabel) {
                    $updates['label'] = $label;
                    $changes['label'] = ['from' => $previousLabel, 'to' => $label];
                }
            }

            if (array_key_exists('description', $validated)) {
                $description = $this->normalizeDescription($validated['description']);

                if ($description !== $previousDescription) {
                    $updates['description'] = $description;
                    $changes['description'] = [
                        'from' => $previousDescription,
                        'to' => $description,
                    ];
                }
            }

            if ($updates !== []) {
                $role->forceFill($updates)->save();
            }

            if ($normalized !== null) {
                $role->syncPermissions($normalized->all());
            }

            $action = $normalized !== null ? 'permissions_updated' : 'updated';
            $description = $normalized !== null
                ? "Mengubah akses role {$role->name}"
                : "Mengubah role {$role->name}";

            ActivityLogService::log(
                $request->user(),
                'role',
                null,
                $action,
                $description,
                [
                    'role_id' => (string) $role->id,
                    'role_name' => $role->name,
                    'previous_name' => $previousName,
                    'changes' => $changes,
                    'added' => $normalized?->diff($before)->values()->all() ?? [],
                    'removed' => $normalized !== null
                        ? $before->diff($normalized)->values()->all()
                        : [],
                ]
            );
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $role->load('permissions:id,name');
        $role->users_count = $role->users()->count();

        return response()->json([
            'message' => 'Role berhasil diperbarui.',
            'data' => $this->rolePayload($role, $available),
        ]);
    }

    public function destroy(Request $request, Role $role): JsonResponse
    {
        $this->authorizeSuperAdmin($request);

        abort_unless($role->guard_name === 'web', 404);

        abort_if(
            $role->name === 'super_admin',
            403,
            'Role Super Admin tidak dapat dihapus.'
        );

        abort_if(
            RoleCatalog::isSystem($role->name),
            422,
            'Role sistem tidak dapat dihapus.'
        );

        $userCount = $role->users()->count();

        abort_if(
            $userCount > 0,
            422,
            "Role masih digunakan oleh {$userCount} user."
        );

        $roleName = $role->name;
        $roleId = (string) $role->id;
        $roleLabel = $this->labelFor($role);

        DB::transaction(function () use ($request, $role, $roleName, $roleId, $roleLabel) {
            ActivityLogService::log(
                $request->user(),
                'role',
                null,
                'deleted',
                "Menghapus role {$roleName}",
                [
                    'role_id' => $roleId,
                    'role_name' => $roleName,
                    'label' => $roleLabel,
                ]
            );

            $role->delete();
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return response()->json(['message' => 'Role berhasil dihapus.']);
    }

    private function rolesQuery()
    {
        return Role::query()->where('guard_name', 'web');
    }

    private function permissionNames(): Collection
    {
        return Permission::query()
            ->where('guard_name', 'web')
            ->orderBy('name')
            ->pluck('name');
    }

    private function permissionRule(): array
    {
        return [
            'string',
            'distinct',
            Rule::exists('permissions', 'name')->where('guard_name', 'web'),
        ];
    }

    private function uniqueRoleNameRule(?int $ignoreId = null)
    {
        $rule = Rule::unique('roles', 'name')
            ->where(fn ($query) => $query->where('guard_name', 'web'));

        return $ignoreId !== null ? $rule->ignore($ignoreId) : $rule;
    }

    private function validationMessages(): array
    {
        return [
            'name.required' => 'Nama role wajib diisi.',
            'name.regex' => 'Nama role hanya boleh berisi huruf kecil, angka, dan garis bawah, serta diawali huruf.',
            'name.unique' => 'Nama role sudah digunakan.',
            'name.not_in' => 'Nama role sistem tidak dapat digunakan.',
            'label.required' => 'Label role wajib diisi.',
            'label.regex' => 'Label role tidak boleh kosong.',
            'permissions.required' => 'Pilih minimal satu permission.',
            'permissions.min' => 'Role harus memiliki minimal satu permission.',
            'permissions.*.exists' => 'Permission tidak dikenal.',
        ];
    }

    private function normalizeRoleName(string $name): string
    {
        $normalized = Str::of($name)
            ->lower()
            ->trim()
            ->replaceMatches('/[^a-z0-9]+/', '_')
            ->trim('_')
            ->limit(50, '')
            ->toString();

        if ($normalized === '') {
            return '';
        }

        return preg_match('/^[a-z]/', $normalized) === 1
            ? $normalized
            : 'role_'.$normalized;
    }

    private function normalizeDescription(?string $description): ?string
    {
        if ($description === null) {
            return null;
        }

        $description = trim($description);

        return $description === '' ? null : $description;
    }

    private function labelFor(Role $role): string
    {
        $label = trim((string) ($role->label ?? ''));

        return $label !== '' ? $label : RoleCatalog::for($role->name)['label'];
    }

    private function descriptionFor(Role $role): string
    {
        if ($role->description !== null) {
            return (string) $role->description;
        }

        return RoleCatalog::for($role->name)['description'];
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
        $permissions = $role->name === 'super_admin' && $available !== []
            ? collect($available)
            : $role->permissions->pluck('name');

        $permissions = $permissions->sort()->values();
        $isSystem = RoleCatalog::isSystem($role->name);
        $userCount = (int) ($role->users_count ?? 0);

        return [
            'id' => $role->id,
            'name' => $role->name,
            'label' => $this->labelFor($role),
            'description' => $this->descriptionFor($role),
            'is_super_admin' => $role->name === 'super_admin',
            'is_locked' => $role->name === 'super_admin',
            'is_system' => $isSystem,
            'is_custom' => ! $isSystem,
            'can_edit_name' => ! $isSystem,
            'can_delete' => ! $isSystem && $userCount === 0,
            'user_count' => $userCount,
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
        $index = array_search($role->name, RoleCatalog::systemNames(), true);

        if ($index !== false) {
            return sprintf('%02d-%s', $index, $role->name);
        }

        return sprintf('99-%s-%s', strtolower($this->labelFor($role)), $role->name);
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
