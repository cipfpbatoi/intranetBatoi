<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Separa el propietari de la lectura del tutor destinatari sense alterar dades prèvies. */
return new class extends Migration {
    /** Les files anteriors amb destí nul continuen referint-se al propietari. */
    public function up(): void
    {
        foreach (['itaca_import_runs', 'itaca_import_drafts'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->string('target_teacher_id', 10)->nullable()->index();
            });
        }
    }

    /** Retira la identitat delegada dels registres auxiliars. */
    public function down(): void
    {
        foreach (['itaca_import_runs', 'itaca_import_drafts'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropIndex(['target_teacher_id']);
                $table->dropColumn('target_teacher_id');
            });
        }
    }
};
