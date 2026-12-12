<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assignment_sequences', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('workspace_id')
                ->constrained()
                ->cascadeOnDelete();
            $table->foreignUuid('form_id')
                ->constrained()
                ->cascadeOnDelete();
            $table->string('period', 6);
            $table->unsignedInteger('last_number')->default(0);
            $table->timestamps();

            $table->unique(['workspace_id', 'form_id', 'period']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assignment_sequences');
    }
};
