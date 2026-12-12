<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('forms', function (Blueprint $table) {
            $table->string('code', 10)
                ->nullable()
                ->unique()
                ->after('name');
        });

        $this->backfillCodes();
    }

    public function down(): void
    {
        Schema::table('forms', function (Blueprint $table) {
            $table->dropUnique(['code']);
            $table->dropColumn('code');
        });
    }

    private function backfillCodes(): void
    {
        $mapping = [
            'uatformflowtest' => 'UATF',
            'uattrackoquestionnairesignoff' => 'UATQ',
            'formorderdesain' => 'FOD',
            'itnetworksupportrequest' => 'ITN',
        ];

        $used = [];
        $forms = DB::table('forms')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['id', 'name']);

        foreach ($forms as $form) {
            $key = $this->normalizeName((string) $form->name);
            $base = $mapping[$key]
                ?? $this->initialsFromName((string) $form->name);
            $code = $this->uniqueCode($base, $used);

            DB::table('forms')
                ->where('id', $form->id)
                ->update(['code' => $code]);
        }
    }

    private function normalizeName(string $name): string
    {
        return strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', $name));
    }

    private function initialsFromName(string $name): string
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
            return strtoupper(substr($words[0], 0, 4));
        }

        $initials = '';

        foreach ($words as $word) {
            $initials .= strtoupper($word[0]);

            if (strlen($initials) >= 4) {
                break;
            }
        }

        return $initials !== '' ? $initials : 'FORM';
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
