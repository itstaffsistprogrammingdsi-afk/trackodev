<?php

use App\Support\PermissionCatalog;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Struktur role baru:
     *
     *   Super Admin
     *   ├── Manager, SPV          → otoritas penuh satu divisi (termasuk Report)
     *   ├── Admin, Koordinator    → scope satu divisi, CRUD & Report terbatas
     *   └── HRD                   → baca lintas divisi (role khusus existing)
     *       User                  → pekerjaan sendiri / campaign yang diikuti
     *
     * User existing yang ber-role `admin` sengaja TIDAK dinaikkan. Sesuai
     * keputusan produk, akun tersebut mengikuti definisi baru Admin yang
     * lebih terbatas.
     */
    public function up(): void
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->forgetCachedPermissions();

        foreach (PermissionCatalog::names() as $permission) {
            Permission::firstOrCreate([
                'name' => $permission,
                'guard_name' => 'web',
            ]);
        }

        $roles = [
            'super_admin' => PermissionCatalog::names(),
            'manager' => PermissionCatalog::managerPermissions(),
            'spv' => PermissionCatalog::spvPermissions(),
            'admin' => PermissionCatalog::adminPermissions(),
            'koordinator' => PermissionCatalog::coordinatorPermissions(),
            'hrd' => PermissionCatalog::hrdPermissions(),
            'user' => PermissionCatalog::userPermissions(),
        ];

        foreach ($roles as $name => $permissions) {
            Role::firstOrCreate([
                'name' => $name,
                'guard_name' => 'web',
            ])->syncPermissions($permissions);
        }

        $registrar->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Permission/role tidak dicabut saat rollback. Role bisa sudah dipakai
        // user produksi dan penurunan akses otomatis berisiko.
    }
};
