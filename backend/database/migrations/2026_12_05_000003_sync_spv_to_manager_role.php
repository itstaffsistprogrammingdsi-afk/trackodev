<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        $manager = Role::query()
            ->where('name', 'manager')
            ->where('guard_name', 'web')
            ->first();

        $spv = Role::query()
            ->where('name', 'spv')
            ->where('guard_name', 'web')
            ->first();

        if (! $manager || ! $spv) {
            return;
        }

        // SPV harus sejajar dengan permission Manager yang berlaku di
        // production, termasuk kustomisasi yang sudah dibuat lewat UI.
        $spv->syncPermissions($manager->permissions);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Tidak dikembalikan otomatis agar SPV tidak mendapat permission
        // di luar role Manager.
    }
};
