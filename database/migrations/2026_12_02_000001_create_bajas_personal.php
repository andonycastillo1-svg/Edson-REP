<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bajas_personal', function (Blueprint $table) {
            $table->id();
            $table->uuid('grupo')->unique();
            $table->string('colaborador_codigo', 20);
            $table->foreign('colaborador_codigo')->references('codigo')->on('colaboradores')->restrictOnDelete();
            $table->string('custodia_pendiente', 20)->nullable()->unique();
            $table->foreignId('region_id')->constrained('regiones')->restrictOnDelete();
            $table->foreignId('bodega_id')->constrained('bodegas')->restrictOnDelete();
            $table->foreignId('recibido_por')->constrained('users')->restrictOnDelete();
            $table->dateTime('recibido_en');
            $table->string('motivo', 30)->nullable();
            $table->text('observaciones')->nullable();
            $table->json('evidencia')->nullable();
            $table->foreignId('verificado_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('verificado_en')->nullable();
            $table->text('justificacion')->nullable();
            $table->foreignId('cerrado_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('cerrado_en')->nullable();
            $table->string('estado', 25);
            $table->index(['region_id', 'estado']);
            $table->index(['bodega_id', 'estado']);
            $table->timestamps();
        });

        Schema::create('bajas_personal_lineas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('baja_id')->constrained('bajas_personal')->restrictOnDelete();
            $table->foreignId('asignacion_id')->constrained('asignaciones_inventarios')->restrictOnDelete();
            $table->unsignedInteger('cantidad');
            $table->json('recepcion');
            $table->json('verificacion')->nullable();
            $table->json('custodia');
            $table->json('incidencias')->nullable();
            $table->unique(['baja_id', 'asignacion_id']);
        });

        Schema::create('bajas_personal_actuaciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('baja_id')->constrained('bajas_personal')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->text('nota');
            $table->boolean('cierre');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        throw new LogicException('Los expedientes de baja y sus actuaciones forman parte del historial de custodia.');
    }
};
