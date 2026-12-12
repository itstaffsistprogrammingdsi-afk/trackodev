<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspaces', function (Blueprint $table) {
            $table->string('code', 10)
                ->nullable()
                ->unique()
                ->after('name');
        });

        $this->backfillCodes();
    }

    public function down(): void
    {
        Schema::table('workspaces', function (Blueprint $table) {
            $table->dropUnique(['code']);
            $table->dropColumn('code');
        });
    }

    /**
     * Kode lama diturunkan dari nama workspace. Pemetaan eksplisit dipakai
     * agar kode yang sudah beredar tetap stabil dan mudah dibaca.
     */
    private function backfillCodes(): void
    {
        $mapping = [
            'uatformflowworkspace' => 'UAT',
            'workspace2026' => 'WKS',
            'immoderma' => 'IMM',
            'derma9' => 'DRM',
            'ayuko' => 'AYK',
            'djc' => 'DJC',
            'marketplace' => 'MKT',
            'publicexperience' => 'PEX',
            'it26' => 'IT26',
            'medika' => 'MED',
            'administrasimarketing' => 'ADM',
            'comben' => 'CBN',
            'regulasiorganisationdevelopment' => 'ROD',
            'hcoperationalunitbisnisjasa' => 'HCJ',
            'hcoperasioanalunitbisnisnonjasa' => 'HCN',
        ];

        $used = [];
        $workspaces = DB::table('workspaces')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['id', 'name']);

        foreach ($workspaces as $workspace) {
            $key = $this->normalizeName((string) $workspace->name);
            $base = $mapping[$key]
                ?? $this->baseFromName((string) $workspace->name);
            $code = $this->uniqueCode($base, $used);

            DB::table('workspaces')
                ->where('id', $workspace->id)
                ->update(['code' => $code]);
        }
    }

    private function normalizeName(string $name): string
    {
        return strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', $name));
    }

    private function baseFromName(string $name): string
    {
        $base = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $name));

        return substr($base !== '' ? $base : 'WS', 0, 3);
    }

    private function uniqueCode(string $base, array &$used): string
    {
        $code = $base;
        $suffix = 2;

        while (in_array($code, $used, true)) {
            $suffixText = (string) $suffix++;
            $code = substr($base, 0, max(1, 4 - strlen($suffixText)))
                .$suffixText;
        }

        $used[] = $code;

        return $code;
    }
};
