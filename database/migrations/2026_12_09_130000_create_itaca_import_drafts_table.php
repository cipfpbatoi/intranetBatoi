<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Conserva lectures completes per reprendre-les sense consultar novament ITACA. */
return new class extends Migration {
    /** Guarda dades versionades i estats, separats de les estades definitives. */
    public function up(): void
    {
        Schema::create('itaca_import_drafts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('teacher_id', 10)->index();
            $table->longText('payload');
            $table->json('states');
            $table->timestamps();
        });
    }

    /** Elimina només esborranys, mai dades importades. */
    public function down(): void
    {
        Schema::dropIfExists('itaca_import_drafts');
    }
};
