<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Guarda equivalències sense alterar els cicles ni les claus de les estades. */
return new class extends Migration {
    /** La clau normalitzada identifica una única equivalència compartida. */
    public function up(): void
    {
        Schema::create('itaca_cycle_mappings', function (Blueprint $table): void {
            $table->id();
            $table->string('source_key', 64)->unique();
            $table->text('source_name');
            $table->unsignedInteger('cycle_id');
            $table->timestamps();
        });
    }

    /** Retira només les equivalències ITACA. */
    public function down(): void
    {
        Schema::dropIfExists('itaca_cycle_mappings');
    }
};
