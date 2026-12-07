<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('alertas_reemplazos_rrhh', fn (Blueprint $table) => $table->json('referencia_calculo')->nullable());
        Schema::table('incidencias_inventario', fn (Blueprint $table) => $table->json('referencia_calculo')->nullable());
    }

    public function down(): void
    {
        Schema::table('alertas_reemplazos_rrhh', fn (Blueprint $table) => $table->dropColumn('referencia_calculo'));
        Schema::table('incidencias_inventario', fn (Blueprint $table) => $table->dropColumn('referencia_calculo'));
    }
};
