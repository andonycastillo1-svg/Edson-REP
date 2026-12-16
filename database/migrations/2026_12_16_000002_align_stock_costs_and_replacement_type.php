<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $movimiento = collect(Schema::getColumns('asignacion_movimientos'))->firstWhere('name', 'tipo');
        $tipo = $movimiento['type'] ?? null;
        $original = "enum('Asignacion','Devolucion')";
        $completo = "enum('Asignacion','Devolucion','Reemplazo')";
        if (! in_array($tipo, [$original, $completo], true)
            || ($tipo === $original && ($movimiento['nullable'] || $movimiento['default'] !== null || $movimiento['comment']))) {
            throw new RuntimeException('Dominio de movimientos personalizado. No se reemplazará.');
        }

        // Mantener la misma precisión que compra_detalles e inventario_existencias.
        $ampliar = [];
        foreach (['inventario_lotes_operativos' => 'valor_referencia', 'asignaciones_inventarios' => 'costo_unitario'] as $tabla => $campo) {
            $columna = collect(Schema::getColumns($tabla))->firstWhere('name', $campo);
            if (! $columna || ! $columna['nullable'] || ! preg_match('/^decimal\((\d+),2\)$/', $columna['type'], $partes)) {
                throw new RuntimeException("Revisa el tipo de $tabla.$campo antes de continuar.");
            }
            if ((int) $partes[1] < 12) {
                if (! in_array($columna['default'], [null, 'NULL'], true) || $columna['comment']) {
                    throw new RuntimeException("Revisa la definición personalizada de $tabla.$campo.");
                }
                $ampliar[$tabla] = $campo;
            }
        }
        if ($tipo === $original) {
            DB::statement("ALTER TABLE asignacion_movimientos MODIFY tipo ENUM('Asignacion','Devolucion','Reemplazo') NOT NULL");
        }
        foreach ($ampliar as $tabla => $campo) {
            Schema::table($tabla, fn (Blueprint $t) => $t->decimal($campo, 12, 2)->nullable()->change());
        }
    }

    public function down(): void
    {
        throw new LogicException('No reducir la precisión ni retirar tipos usados por movimientos históricos.');
    }
};
