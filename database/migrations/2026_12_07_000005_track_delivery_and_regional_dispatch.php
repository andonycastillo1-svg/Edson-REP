<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('entregas_inventario', function (Blueprint $table) {
            $table->boolean('control_documental')->default(false);
            $table->foreignId('responsable_entrega_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('primera_impresion_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('primera_impresion_en')->nullable();
            $table->dateTime('disponible_preparacion_en')->nullable();
            $table->dateTime('vence_preparacion_en')->nullable();
            $table->dateTime('vence_firma_en')->nullable()->index();
            $table->dateTime('atraso_firma_en')->nullable();
        });
        Schema::create('despachos_regionales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('region_id')->constrained('regiones')->restrictOnDelete();
            $table->foreignId('bodega_id')->constrained('bodegas')->restrictOnDelete();
            $table->foreignId('bodega_destino_id')->constrained('bodegas')->restrictOnDelete();
            $table->foreignId('enviado_por')->constrained('users')->restrictOnDelete();
            $table->foreignId('recibido_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('enviado_en');
            $table->dateTime('recibido_en')->nullable();
            $table->text('observaciones')->nullable();
            $table->timestamps();
        });
        Schema::create('despacho_regional_lineas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('despacho_id')->constrained('despachos_regionales')->restrictOnDelete();
            $table->foreignId('asignacion_id')->unique()->constrained('asignaciones_inventarios')->restrictOnDelete();
            $table->unsignedInteger('cantidad');
            $table->string('condicion', 15)->nullable();
            $table->string('observaciones', 700)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('despacho_regional_lineas');
        Schema::dropIfExists('despachos_regionales');
        Schema::table('entregas_inventario', function (Blueprint $table) {
            $table->dropForeign(['responsable_entrega_id']);
            $table->dropForeign(['primera_impresion_por']);
            $table->dropIndex(['vence_firma_en']);
            $table->dropColumn(['control_documental', 'responsable_entrega_id', 'primera_impresion_por', 'primera_impresion_en',
                'disponible_preparacion_en', 'vence_preparacion_en', 'vence_firma_en', 'atraso_firma_en']);
        });
    }
};
