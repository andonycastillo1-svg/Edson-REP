<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('compra_detalle_consolidado', function (Blueprint $table) {
            // Cobertura acumulada por salidas previas, no una cantidad adicional de compra.
            $table->unsignedInteger('stock_previo')->nullable();
        });
    }

    public function down(): void
    {
        throw new LogicException('Conserva los registros históricos. Revierte únicamente la versión de la aplicación.');
    }
};
