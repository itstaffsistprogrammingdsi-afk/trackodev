<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        $role = Role::query()
            ->where('name', 'spv')
            ->where('guard_name', 'web')
            ->first();

        $permission = Permission::query()
            ->where('name', 'division.view_all')
            ->where('guard_name', 'web')
            ->first();

        if (! $role || ! $permission) {
            return;
        }

        $role->revokePermissionTo($permission);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // SPV tidak boleh melihat seluruh divisi. Permission ini tidak
        // dikembalikan otomatis saat rollback.
    }
};
