<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Coordina lectura asíncrona i decisions web sense persistir sessions de navegador. */
return new class extends Migration {
    /** Crea processos privats amb preguntes de cicle i plans revalidables. */
    public function up(): void
    {
        Schema::create('itaca_import_runs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('teacher_id', 10)->index();
            $table->string('status', 30);
            $table->string('stage', 80)->nullable();
            $table->uuid('draft_id')->nullable()->index();
            $table->string('lock_owner', 100)->nullable();
            $table->json('question')->nullable();
            $table->json('response')->nullable();
            $table->longText('review')->nullable();
            $table->uuid('error_reference')->nullable();
            $table->timestamp('deadline')->nullable();
            $table->timestamps();
        });
    }

    /** Retira processos sense eliminar esborranys ni importacions. */
    public function down(): void
    {
        Schema::dropIfExists('itaca_import_runs');
    }
};
