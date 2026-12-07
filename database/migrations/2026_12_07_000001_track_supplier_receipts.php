<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('compras', function (Blueprint $table) {
            $table->foreignId('responsable_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->date('fecha_compra')->nullable()->change();
            $table->string('no_factura', 50)->nullable()->change();
            $table->date('fecha_pedido')->nullable();
            $table->string('no_pedido', 50)->nullable();
            $table->unique(['proveedor_id', 'no_pedido']);
        });
        Schema::table('compra_detalles', function (Blueprint $table) {
            $table->unsignedInteger('cantidad_recibida')->nullable();
            $table->date('recepcion_estimada')->nullable()->index();
        });
        Schema::create('compra_recepciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('compra_detalle_id')->constrained('compra_detalles')->restrictOnDelete();
            $table->foreignId('movimiento_id')->unique()->constrained('movimientos')->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('cantidad');
            $table->dateTime('recibida_en');
            $table->text('observaciones')->nullable();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('compra_recepciones');
        Schema::table('compras', function (Blueprint $table) {
            $table->dropConstrainedForeignId('responsable_id');
            $table->dropUnique(['proveedor_id', 'no_pedido']);
            $table->dropColumn(['fecha_pedido', 'no_pedido']);
        });
        Schema::table('compra_detalles', function (Blueprint $table) {
            $table->dropIndex(['recepcion_estimada']);
            $table->dropColumn(['cantidad_recibida', 'recepcion_estimada']);
        });
    }
};
