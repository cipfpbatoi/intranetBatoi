<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Registra l'avís al tutor sense alterar la propietat ni el contingut de la lectura. */
return new class extends Migration {
    /** Els esborranys anteriors continuen disponibles sense avís registrat. */
    public function up(): void
    {
        Schema::table('itaca_import_drafts', function (Blueprint $table): void {
            $table->timestamp('tutor_notified_at')->nullable();
        });
    }

    /** Retira exclusivament la marca de notificació. */
    public function down(): void
    {
        Schema::table('itaca_import_drafts', fn (Blueprint $table) => $table->dropColumn('tutor_notified_at'));
    }
};
