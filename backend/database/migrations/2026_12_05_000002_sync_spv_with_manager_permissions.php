<?php

use App\Support\PermissionCatalog;
use Illuminate\Database\Migrations\Migration;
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

        if (! $role) {
            return;
        }

        // SPV setara Manager. Sinkronkan penuh agar sisa permission lama
        // (mis. division.create) tidak tertinggal.
        $role->syncPermissions(PermissionCatalog::managerPermissions());

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Tidak dikembalikan otomatis agar SPV tidak mendapat permission
        // yang bukan bagian dari role Manager.
    }
};
