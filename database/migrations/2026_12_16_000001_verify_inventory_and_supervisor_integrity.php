<?php

use App\Services\IntegridadMigraciones;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        app(IntegridadMigraciones::class)->asegurar(DB::connection());
    }

    public function down(): void
    {
        throw new LogicException('Conservar las restricciones de inventario y supervisión.');
    }
};
