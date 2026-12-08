<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documento_versiones_emitidas', function (Blueprint $table) {
            $table->json('identidad')->nullable();
        });
    }

    public function down(): void
    {
        throw new LogicException('Conserva la identidad empresarial de los documentos emitidos.');
    }
};
