<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['bodegas', 'productos'] as $tabla) {
            Schema::table($tabla, fn (Blueprint $columnas) => $columnas->boolean('activo')->default(true)->index());
        }
    }

    public function down(): void
    {
        throw new LogicException('Conserva el estado de los catálogos al revertir el código.');
    }
};
