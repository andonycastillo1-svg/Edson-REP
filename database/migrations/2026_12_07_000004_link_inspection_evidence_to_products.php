<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inspeccion_fotos', function (Blueprint $table) {
            $table->unsignedBigInteger('inspeccion_id')->nullable()->change();
            $table->foreignId('consolidado_necesidad_id')->nullable()->constrained('consolidado_necesidades', indexName: 'foto_necesidad_fk')->restrictOnDelete();
            $table->string('producto_codigo', 50)->nullable();
            $table->foreignId('cargada_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('cargada_en')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('inspeccion_fotos', function (Blueprint $table) {
            $table->dropForeign('foto_necesidad_fk');
            $table->dropForeign(['cargada_por']);
            $table->dropColumn(['consolidado_necesidad_id', 'producto_codigo', 'cargada_por', 'cargada_en']);
        });
    }
};
