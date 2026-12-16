<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('region_proceso_coordinador', function (Blueprint $table) {
            $table->foreignId('region_id')->constrained('regiones');
            $table->foreignId('proceso_id')->constrained('procesos_inspeccion');
            $table->foreignId('coordinador_id')->constrained('users');
            $table->primary(['region_id', 'proceso_id']);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        throw new LogicException('Conserva los registros históricos. Revierte únicamente la versión de la aplicación.');
    }
};
