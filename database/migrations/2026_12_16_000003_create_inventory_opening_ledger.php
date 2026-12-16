<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventario_aperturas', function (Blueprint $t) {
            $t->unsignedBigInteger('id')->primary();
            $t->char('huella', 64)->unique();
            $t->foreignId('usuario_id')->constrained('users')->restrictOnDelete();
            $t->boolean('por_unidad');
            $t->unsignedInteger('disponibles');
            $t->unsignedInteger('asignadas');
            $t->timestamp('created_at');
        });

        Schema::create('inventario_apertura_lineas', function (Blueprint $t) {
            $t->foreignId('apertura_id')->constrained('inventario_aperturas')->restrictOnDelete();
            $t->string('referencia', 80);
            $t->unsignedInteger('ordinal');
            $t->primary(['referencia', 'ordinal']);
            $t->json('origen')->nullable();
            $t->foreignId('lote_id')->nullable()->constrained('inventario_lotes_operativos')->restrictOnDelete();
            $t->foreignId('existencia_id')->nullable()->constrained('inventario_existencias')->restrictOnDelete();
            $t->foreignId('asignacion_id')->nullable()->constrained('asignaciones_inventarios')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        throw new LogicException('La apertura conserva la trazabilidad de los saldos y custodias originales.');
    }
};
