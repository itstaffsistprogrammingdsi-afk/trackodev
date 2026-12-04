<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('roles')) {
            return;
        }

        $hrd = Role::query()
            ->where('name', 'hrd')
            ->where('guard_name', 'web')
            ->first();

        if (! $hrd) {
            return;
        }

        $userRole = Role::firstOrCreate([
            'name' => User::ROLE_USER,
            'guard_name' => 'web',
        ]);

        // User yang hanya punya HRD dipindahkan ke User. Jika user punya role
        // lain juga, cukup lepas HRD agar role lain tidak ikut hilang.
        foreach ($hrd->users()->get() as $user) {
            $otherRoles = $user->roles()
                ->where('roles.id', '!=', $hrd->id)
                ->pluck('name')
                ->all();

            if ($otherRoles === []) {
                $user->syncRoles([$userRole->name]);
            } else {
                $user->removeRole($hrd);
            }
        }

        $hrd->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Role HRD tidak dibuat ulang otomatis. Rollback harus manual agar
        // user tidak mendapat akses HRD tanpa keputusan eksplisit.
    }
};
