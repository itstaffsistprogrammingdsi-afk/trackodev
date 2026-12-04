<?php

namespace App\Support;

use Illuminate\Support\Str;

final class RoleCatalog
{
    /**
     * Role bawaan yang direferensikan oleh kode, policy, dan sinkronisasi HRIS.
     * Role ini tidak boleh diganti nama atau dihapus dari UI.
     *
     * `hrd` adalah nama legacy yang sudah dihapus dari produk. Nama tersebut
     * tetap dicadangkan agar tidak dibuat ulang sebagai role custom.
     */
    public const SYSTEM_ROLES = [
        'super_admin',
        'manager',
        'spv',
        'admin',
        'koordinator',
        'hrd',
        'user',
    ];

    public static function systemNames(): array
    {
        return self::SYSTEM_ROLES;
    }

    public static function isSystem(string $name): bool
    {
        return in_array($name, self::SYSTEM_ROLES, true);
    }

    public static function for(string $name): array
    {
        $metadata = [
            'super_admin' => [
                'label' => 'Super Admin',
                'description' => 'Akses penuh, tidak dapat dibatasi.',
            ],
            'manager' => [
                'label' => 'Manager',
                'description' => 'Otoritas penuh satu divisi, termasuk report.',
            ],
            'spv' => [
                'label' => 'SPV',
                'description' => 'Setara Manager untuk operasional divisi.',
            ],
            'admin' => [
                'label' => 'Admin',
                'description' => 'Operasional divisi tanpa hapus data dan master.',
            ],
            'koordinator' => [
                'label' => 'Koordinator',
                'description' => 'Setara Admin untuk operasional divisi.',
            ],
            'hrd' => [
                'label' => 'HRD',
                'description' => 'Baca lintas divisi.',
            ],
            'user' => [
                'label' => 'User',
                'description' => 'Pekerjaan sendiri dan campaign yang diikuti.',
            ],
        ];

        return [
            'label' => $metadata[$name]['label'] ?? Str::headline($name),
            'description' => $metadata[$name]['description'] ?? '',
        ];
    }
}
