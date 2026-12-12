<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Menjaga kode referensi (workspace/form) tetap pendek, unik, dan stabil.
 *
 * Kode ini dipakai pada nomor assignment, misalnya:
 * DKV-WKS-FOD-202611-0001.
 */
class ReferenceCodeService
{
    /**
     * Buat kode workspace yang unik dari nama workspace.
     */
    public function workspaceCode(string $name): string
    {
        return $this->uniqueCode(
            $this->baseFromName($name, 3),
            'workspaces'
        );
    }

    /**
     * Buat kode form yang unik dari inisial nama form.
     */
    public function formCode(string $name): string
    {
        return $this->uniqueCode(
            $this->initialsFromName($name, 4),
            'forms'
        );
    }

    /**
     * Normalisasi kode yang tersimpan, atau turunkan dari nama sebagai
     * fallback untuk data lama yang belum memiliki kode.
     */
    public function normalize(
        ?string $code,
        ?string $fallbackName,
        string $fallback,
        int $maxLength = 6
    ): string {
        foreach ([$code, $fallbackName] as $candidate) {
            $normalized = strtoupper(
                (string) preg_replace('/[^A-Za-z0-9]/', '', (string) $candidate)
            );

            if ($normalized !== '') {
                return substr($normalized, 0, $maxLength);
            }
        }

        return $fallback;
    }

    private function uniqueCode(string $base, string $table): string
    {
        $base = $base !== '' ? $base : 'GEN';
        $code = $base;
        $suffix = 2;

        while (DB::table($table)->where('code', $code)->exists()) {
            $suffixText = (string) $suffix++;
            $code = substr($base, 0, max(1, 4 - strlen($suffixText)))
                .$suffixText;
        }

        return $code;
    }

    private function baseFromName(string $name, int $maxLength): string
    {
        $normalized = strtoupper(
            (string) preg_replace('/[^A-Za-z0-9]/', '', $name)
        );

        return substr($normalized !== '' ? $normalized : 'GEN', 0, $maxLength);
    }

    private function initialsFromName(string $name, int $maxLength): string
    {
        $words = preg_split(
            '/[^A-Za-z0-9]+/',
            $name,
            -1,
            PREG_SPLIT_NO_EMPTY
        );

        if (! $words) {
            return 'FORM';
        }

        if (count($words) === 1) {
            return strtoupper(substr($words[0], 0, $maxLength));
        }

        $initials = '';

        foreach ($words as $word) {
            $initials .= strtoupper($word[0]);

            if (strlen($initials) >= $maxLength) {
                break;
            }
        }

        return $initials !== '' ? $initials : 'FORM';
    }
}
