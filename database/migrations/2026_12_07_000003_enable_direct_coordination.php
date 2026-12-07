<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('consolidados', function (Blueprint $table) {
            $table->unsignedBigInteger('operador_id')->nullable()->change();
            $table->boolean('captura_directa')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('consolidados', fn (Blueprint $table) => $table->dropColumn('captura_directa'));
    }
};
