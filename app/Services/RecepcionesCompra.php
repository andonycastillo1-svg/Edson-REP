<?php

namespace App\Services;

use App\Models\User;
use App\Sistema\Auditoria;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RecepcionesCompra
{
    public function __construct(private InventarioStockService $stock, private Auditoria $auditoria, private PlanCompras $plan) {}

    /** Ejecutar dentro de una transacción, con la factura bloqueada o recién creada. */
    public function registrar(object $detalle, int $bodega, User $usuario, int $cantidad, Carbon $fecha, ?string $nota = null): void
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('La recepción requiere una transacción.');
        }
        // Nunca confiar en el saldo de un objeto leído antes de esperar el bloqueo.
        $detalle = DB::table('compra_detalles as d')->join('compras as c', 'c.id', '=', 'd.compra_id')
            ->where('d.id', $detalle->id)->where('d.compra_id', $detalle->compra_id)->where('c.bodega_id', $bodega)
            ->lockForUpdate()->first(['d.*']);
        if (!$detalle || $detalle->cantidad_recibida === null || $cantidad < 1 || $cantidad > $detalle->cantidad - $detalle->cantidad_recibida) {
            throw ValidationException::withMessages(['cantidad' => 'La recepción debe corresponder a unidades pendientes de esta factura.']);
        }

        $this->plan->registrarCoberturaPrevia($detalle->id);
        $this->stock->incrementar($bodega, $detalle->producto_codigo, $cantidad, (float) $detalle->precio_unitario, $fecha);
        $movimiento = DB::table('movimientos')->insertGetId([
            'producto_codigo' => $detalle->producto_codigo,
            'bodega_destino_id' => $bodega,
            'tipo_movimiento' => 'Entrada',
            'cantidad' => $cantidad,
            'fecha' => $fecha,
            'user_id' => $usuario->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $recepcion = DB::table('compra_recepciones')->insertGetId([
            'compra_detalle_id' => $detalle->id,
            'movimiento_id' => $movimiento,
            'user_id' => $usuario->id,
            'cantidad' => $cantidad,
            'recibida_en' => $fecha,
            'observaciones' => $nota,
            'created_at' => now(),
        ]);

        $recibida = $detalle->cantidad_recibida + $cantidad;
        DB::table('compra_detalles')->where('id', $detalle->id)->update(['cantidad_recibida' => $recibida, 'updated_at' => now()]);
        $this->auditoria->registrar('compras', 'recibir_producto', $detalle->compra_id, ['recibida' => (int) $detalle->cantidad_recibida], [
            'detalle_id' => $detalle->id,
            'producto' => $detalle->producto_codigo,
            'recibida' => $recibida,
            'pendiente' => $detalle->cantidad - $recibida,
            'recepcion_id' => $recepcion,
            'movimiento_id' => $movimiento,
            'recibida_en' => $fecha->toDateTimeString(),
            'observaciones' => $nota,
        ]);
    }
}
