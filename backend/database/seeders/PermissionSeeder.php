<?php

namespace Database\Seeders;

use App\Support\PermissionCatalog;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class PermissionSeeder extends Seeder
{
    public function run(): void
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->forgetCachedPermissions();

        foreach (PermissionCatalog::names() as $permission) {
            Permission::firstOrCreate([
                'name' => $permission,
                'guard_name' => 'web',
            ]);
        }

        // Permission lama terlalu luas dan tidak lagi digunakan.
        Permission::whereIn('name', ['label.manage', 'brand.manage'])->delete();

        $roleDefaults = [
            'super_admin' => Permission::where('guard_name', 'web')->pluck('name')->all(),
            'admin' => PermissionCatalog::adminPermissions(),
            'manager' => PermissionCatalog::managerPermissions(),
            'spv' => PermissionCatalog::spvPermissions(),
            'koordinator' => PermissionCatalog::coordinatorPermissions(),
            'hrd' => PermissionCatalog::hrdPermissions(),
            'user' => PermissionCatalog::userPermissions(),
        ];

        foreach ($roleDefaults as $roleName => $permissions) {
            $role = Role::firstOrCreate([
                'name' => $roleName,
                'guard_name' => 'web',
            ]);

            if (
                $roleName === 'super_admin'
                || $role->wasRecentlyCreated
                || $role->permissions()->count() === 0
            ) {
                $role->syncPermissions($permissions);
            }
        }

        $registrar->forgetCachedPermissions();
    }
}
