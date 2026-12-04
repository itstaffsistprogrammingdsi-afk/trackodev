<?php

use App\Support\RoleCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('roles')) {
            return;
        }

        Schema::table('roles', function (Blueprint $table) {
            if (! Schema::hasColumn('roles', 'label')) {
                $table->string('label')->nullable()->after('name');
            }

            if (! Schema::hasColumn('roles', 'description')) {
                $table->text('description')->nullable()->after('label');
            }
        });

        // Isi metadata role yang sudah ada supaya label/deskripsi bisa
        // diedit dari UI tanpa bergantung pada katalog hardcoded.
        DB::table('roles')
            ->where('guard_name', 'web')
            ->orderBy('id')
            ->each(function (object $role): void {
                $metadata = RoleCatalog::for((string) $role->name);

                DB::table('roles')
                    ->where('id', $role->id)
                    ->update([
                        'label' => $metadata['label'],
                        'description' => $metadata['description'],
                    ]);
            });
    }

    public function down(): void
    {
        if (! Schema::hasTable('roles')) {
            return;
        }

        Schema::table('roles', function (Blueprint $table) {
            if (Schema::hasColumn('roles', 'description')) {
                $table->dropColumn('description');
            }

            if (Schema::hasColumn('roles', 'label')) {
                $table->dropColumn('label');
            }
        });
    }
};
