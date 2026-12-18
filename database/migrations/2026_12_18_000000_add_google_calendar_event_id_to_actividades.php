<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /** Afig l'identificador de l'esdeveniment publicat. */
    public function up(): void
    {
        Schema::table('actividades', function (Blueprint $table): void {
            $table->string('google_calendar_event_id')->nullable();
        });
    }

    /** Retira l'identificador de l'esdeveniment publicat. */
    public function down(): void
    {
        Schema::table('actividades', function (Blueprint $table): void {
            $table->dropColumn('google_calendar_event_id');
        });
    }
};
