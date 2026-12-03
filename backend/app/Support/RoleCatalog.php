<?php

namespace App\Support;

use Illuminate\Support\Str;

final class RoleCatalog
{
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
