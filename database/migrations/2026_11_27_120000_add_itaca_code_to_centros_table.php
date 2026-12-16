<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Conserva la identitat ITACA del centre separada de la del SAO llegat. */
return new class extends Migration {
    /** Un mateix codi només es pot vincular una vegada dins de l'empresa. */
    public function up(): void
    {
        Schema::table('centros', function (Blueprint $table): void {
            $table->string('itacaCode', 80)->nullable();
            $table->unique(['idEmpresa', 'itacaCode'], 'centros_empresa_itaca_unique');
        });
    }

    /** Retira únicament la correspondència ITACA nova. */
    public function down(): void
    {
        Schema::table('centros', function (Blueprint $table): void {
            $table->dropUnique('centros_empresa_itaca_unique');
            $table->dropColumn('itacaCode');
        });
    }
};
