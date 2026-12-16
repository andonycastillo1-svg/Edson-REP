<?php

namespace App\Services;

use App\Models\AsignacionInventario;
use App\Models\InventarioExistencia;
use App\Models\Producto;
use App\Models\VehiculoProductoAsignacion;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InventarioStockService
{
    public function __construct(
        private InventarioLifecycleService $lifecycle,
        private LotesInventario $lotes,
    ) {}

    public function incrementar(int $bodegaId, string $codigo, int $cantidad, ?float $valor = null, ?Carbon $ingreso = null): void
    {
        if ($cantidad < 1) {
            throw ValidationException::withMessages(['cantidad' => 'Indica una cantidad positiva para la entrada.']);
        }
        $producto = $this->bloquearProducto($codigo);
        $ingreso ??= now();
        $this->saldo($bodegaId, $codigo, 'nuevo');

        if ($this->porUnidad()) {
            $this->lifecycle->crearNuevas($codigo, $bodegaId, $cantidad, $valor, $ingreso);
        } else {
            $this->lotes->registrar($bodegaId, $codigo, 'nuevo', $cantidad, [
                'ingresado_en' => $ingreso, 'vida_original_meses' => $producto->vida_util_meses,
                'vida_restante_segundos' => $producto->vida_util_meses === null ? null : $producto->vida_util_meses * 30 * 86400,
                'valor_referencia' => $valor,
            ]);
        }

        $this->ajustar($bodegaId, $codigo, 'nuevo', $cantidad);
    }

    /** Los lotes o unidades disponibles ya se registraron en la misma transacción. */
    public function abrirSaldo(int $bodega, string $codigo, string $tipo, int $cantidad): void
    {
        $this->bloquearProducto($codigo);
        if ($cantidad < 1 || !in_array($tipo, InventarioLifecycleService::CONDICIONES_DISPONIBLES, true)
            || $this->inventario($bodega, $codigo, $tipo)->lockForUpdate()->first()) {
            $this->requiereConciliacion($codigo, $bodega);
        }
        $detalle = $this->porUnidad() ? $this->existencias($bodega, $codigo, $tipo)->count()
            : (int) $this->lotes->saldo($bodega, $codigo, $tipo)->sum('cantidad');
        if ($detalle !== $cantidad) {
            $this->requiereConciliacion($codigo, $bodega);
        }
        $this->ajustar($bodega, $codigo, $tipo, $cantidad);
    }

    public function trasladar(int $origen, int $destino, string $codigo, int $cantidad): void
    {
        if ($origen === $destino) {
            throw ValidationException::withMessages(['bodega_destino_id' => 'Elige una bodega de destino diferente.']);
        }
        $this->bloquearProducto($codigo);
        $this->exigirStock($origen, $codigo, 'nuevo', $cantidad);
        $this->saldo($destino, $codigo, 'nuevo');

        if ($this->porUnidad()) {
            $ids = $this->lifecycle->ordenSalida($this->existencias($origen, $codigo, 'nuevo'), 'nuevo')
                ->limit($cantidad)->lockForUpdate()->pluck('id');
            InventarioExistencia::whereKey($ids)->update(['bodega_id' => $destino]);
        } else {
            foreach ($this->lotes->retirar($origen, $codigo, 'nuevo', $cantidad) as $retirado) {
                $this->lotes->registrar($destino, $codigo, 'nuevo', $retirado['cantidad'], $retirado['lote']
                    ->only(['ingresado_en', 'vida_original_meses', 'vida_restante_segundos', 'valor_referencia']));
            }
        }

        $this->ajustar($origen, $codigo, 'nuevo', -$cantidad);
        $this->ajustar($destino, $codigo, 'nuevo', $cantidad);
    }

    public function tipoParaAsignar(int $bodega, string $codigo, bool $excepcionNuevo): string
    {
        $this->bloquearProducto($codigo);
        if (!$excepcionNuevo && $this->saldo($bodega, $codigo, 'usado') > 0) {
            return 'usado';
        }

        $this->exigirStock($bodega, $codigo, 'nuevo', 1);

        return 'nuevo';
    }

    public function asignar(AsignacionInventario $asignacion, string $tipo): Collection
    {
        $bodega = (int) $asignacion->bodega_id;
        $codigo = $asignacion->producto_codigo;
        $cantidad = $asignacion->cantidad_asignada;
        $producto = $this->bloquearProducto($codigo);
        $this->exigirStock($bodega, $codigo, $tipo, $cantidad);

        $unidades = collect();
        if ($this->porUnidad()) {
            $unidades = $this->lifecycle->reservar($asignacion, $tipo, $cantidad, Carbon::parse($asignacion->entrega?->salida_en ?? $asignacion->fecha));
            if ($cantidad === 1) {
                $unidad = $unidades->sole();
                $segundos = $unidad->vida_util_restante_segundos;
                $original = $unidad->vida_util_inicial_segundos;
                $asignacion->update([
                    'vida_util_original_meses' => $original === null ? null : intdiv($original, 30 * 86400),
                    'vida_util_disponible_segundos' => $segundos,
                    'vida_util_restante_meses' => $segundos === null ? null : intdiv($segundos, 30 * 86400),
                    'costo_unitario' => $unidad->valor_referencia ?? $asignacion->costo_unitario,
                ]);
            }
        } else {
            $retirados = $this->lotes->retirar($bodega, $codigo, $tipo, $cantidad);
            if ($cantidad === 1) {
                $lote = $retirados->sole()['lote'];
                $meses = $lote->vida_original_meses ?? ($tipo === 'nuevo' ? $producto->vida_util_meses : null);
                $segundos = $lote->vida_restante_segundos
                    ?? ($tipo === 'nuevo' && $meses > 0 ? $meses * 30 * 86400 : null);
                $asignacion->update([
                    'lote_operativo_id' => $lote->id,
                    'vida_util_original_meses' => $meses,
                    'vida_util_disponible_segundos' => $segundos,
                    'vida_util_restante_meses' => $tipo === 'nuevo'
                        ? $meses : ($segundos === null ? null : intdiv($segundos, 30 * 86400)),
                    'costo_unitario' => $lote->valor_referencia ?? $asignacion->costo_unitario,
                ]);
            }
        }

        $this->ajustar($bodega, $codigo, $tipo, -$cantidad);

        return $unidades;
    }

    public function devolver(
        AsignacionInventario $asignacion,
        int $cantidad,
        string $estado,
        string $detalle,
        ?Carbon $fecha = null,
        ?int $vidaRestante = null,
        ?int $bodegaRetorno = null,
    ): Collection
    {
        $bodega = $bodegaRetorno ?? (int) $asignacion->bodega_id;
        $codigo = $asignacion->producto_codigo;
        $tipo = $estado === 'buen_estado' ? 'usado' : $estado;
        $this->bloquearProducto($codigo);
        $retorno = !in_array($tipo, InventarioLifecycleService::SIN_RETORNO, true);
        if ($retorno) {
            $this->saldo($bodega, $codigo, $tipo);
        }

        $periodos = collect();
        if ($this->porUnidad()) {
            $periodos = $this->lifecycle->devolver($asignacion, $cantidad, $estado, $bodega, $detalle, devueltoEn: $fecha);
        }

        if ($retorno) {
            if (!$this->porUnidad() && $tipo === 'usado') {
                $this->lotes->registrar($bodega, $codigo, $tipo, $cantidad, [
                    'ingresado_en' => $fecha ?? now(),
                    'vida_original_meses' => $asignacion->mesesAcreditados(),
                    'vida_restante_segundos' => $vidaRestante,
                    'valor_referencia' => $asignacion->costoAcreditado(),
                    'retornado_desde_id' => $asignacion->id,
                ]);
            }
            $this->ajustar($bodega, $codigo, $tipo, $cantidad);
        }

        return $periodos;
    }

    public function asignarAVehiculo(VehiculoProductoAsignacion $asignacion): void
    {
        $bodega = (int) $asignacion->bodega_id;
        $codigo = $asignacion->producto_codigo;
        $cantidad = (int) $asignacion->cantidad;
        $this->bloquearProducto($codigo);
        $nuevo = min($cantidad, $this->saldo($bodega, $codigo, 'nuevo'));
        $usado = $cantidad - $nuevo;
        if ($usado > 0) {
            $this->exigirStock($bodega, $codigo, 'usado', $usado);
        }

        foreach (['nuevo' => $nuevo, 'usado' => $usado] as $tipo => $unidades) {
            if ($unidades === 0) {
                continue;
            }

            if ($this->porUnidad()) {
                $ids = $this->lifecycle->ordenSalida($this->existencias($bodega, $codigo, $tipo), $tipo)
                    ->limit($unidades)->lockForUpdate()->pluck('id');
                InventarioExistencia::whereKey($ids)->update([
                    'condicion' => 'asignado_vehiculo',
                    'bodega_id' => null,
                    'disponible_desde' => null,
                    'vehiculo_producto_asignacion_id' => $asignacion->id,
                ]);
            } else {
                $this->lotes->retirar($bodega, $codigo, $tipo, $unidades);
            }
            $this->ajustar($bodega, $codigo, $tipo, -$unidades);
        }
    }

    public function cerrarDeVehiculo(VehiculoProductoAsignacion $asignacion, int $cantidad, string $accion): void
    {
        $bodega = (int) $asignacion->bodega_id;
        $codigo = $asignacion->producto_codigo;
        $tipo = match ($accion) {
            'regresar' => 'usado',
            'danado' => 'danado',
            'baja' => 'baja',
            default => null,
        };
        $this->bloquearProducto($codigo);
        if ($tipo !== null) {
            $this->saldo($bodega, $codigo, $tipo);
        }

        if ($this->porUnidad()) {
            $unidades = InventarioExistencia::where('vehiculo_producto_asignacion_id', $asignacion->id)
                ->where('condicion', 'asignado_vehiculo')->orderBy('id')->lockForUpdate()->get();
            if ($unidades->count() !== (int) $asignacion->cantidad) {
                $this->requiereConciliacion($codigo, $bodega);
            }

            InventarioExistencia::whereKey($unidades->take($cantidad)->modelKeys())->update([
                'condicion' => $tipo ?? 'consumido',
                'bodega_id' => $tipo === null ? null : $bodega,
                'disponible_desde' => $tipo === 'usado' ? now() : null,
                'vida_util_restante_segundos' => null,
            ]);
        }

        if ($tipo !== null) {
            if (!$this->porUnidad() && $tipo === 'usado') {
                $this->lotes->registrar($bodega, $codigo, $tipo, $cantidad, ['ingresado_en' => now()]);
            }
            $this->ajustar($bodega, $codigo, $tipo, $cantidad);
        }
    }

    private function porUnidad(): bool
    {
        return (bool) config('inventario.seguimiento_unidades');
    }

    private function bloquearProducto(string $codigo): Producto
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('Las operaciones de inventario requieren una transacción.');
        }

        return Producto::whereKey($codigo)->lockForUpdate()->firstOrFail();
    }

    private function existencias(int $bodega, string $codigo, string $tipo)
    {
        return InventarioExistencia::where('bodega_id', $bodega)
            ->where('producto_codigo', $codigo)->where('condicion', $tipo);
    }

    private function inventario(int $bodega, string $codigo, string $tipo)
    {
        return DB::table('inventarios')->where([
            'bodega_id' => $bodega, 'producto_codigo' => $codigo, 'stock_tipo' => $tipo,
        ]);
    }

    private function saldo(int $bodega, string $codigo, string $tipo): int
    {
        $filas = $this->inventario($bodega, $codigo, $tipo)->lockForUpdate()->get();
        $saldo = (int) ($filas->first()->cantidad ?? 0);
        if ($filas->count() > 1 || $saldo < 0 ||
            ($this->porUnidad() && $this->existencias($bodega, $codigo, $tipo)->lockForUpdate()->pluck('id')->count() !== $saldo)) {
            $this->requiereConciliacion($codigo, $bodega);
        }

        if (!$this->porUnidad() && in_array($tipo, InventarioLifecycleService::CONDICIONES_DISPONIBLES, true)) {
            $suma = (int) $this->lotes->saldo($bodega, $codigo, $tipo)->lockForUpdate()->pluck('cantidad')->sum();
            $fila = $filas->first();
            if ($suma > $saldo || ($fila?->lotes_inicializados && $suma !== $saldo)) {
                $this->requiereConciliacion($codigo, $bodega);
            }
            if ($suma < $saldo) {
                $this->lotes->registrar($bodega, $codigo, $tipo, $saldo - $suma, [
                    'vida_restante_segundos' => $tipo === 'usado' && $suma === 0 ? $fila->vida_util_disponible_segundos : null,
                ]);
            }
            if ($fila && !$fila->lotes_inicializados) {
                $this->inventario($bodega, $codigo, $tipo)->update(['lotes_inicializados' => true]);
            }
        }

        return $saldo;
    }

    private function exigirStock(int $bodega, string $codigo, string $tipo, int $cantidad): void
    {
        if ($cantidad < 1 || $this->saldo($bodega, $codigo, $tipo) < $cantidad) {
            throw ValidationException::withMessages(['stock' => "Stock {$tipo} insuficiente para {$codigo}."]);
        }
    }

    private function ajustar(int $bodega, string $codigo, string $tipo, int $delta): void
    {
        $consulta = $this->inventario($bodega, $codigo, $tipo);
        $fila = $consulta->lockForUpdate()->first();
        $datos = [
            'cantidad' => (int) ($fila->cantidad ?? 0) + $delta,
            'updated_at' => now(),
        ];
        if ($datos['cantidad'] < 0) {
            throw ValidationException::withMessages(['stock' => "El movimiento de {$codigo} dejaría un saldo negativo."]);
        }
        if ($this->porUnidad() && $tipo === 'usado') {
            $vidaMinima = $this->existencias($bodega, $codigo, $tipo)
                ->whereNotNull('vida_util_restante_segundos')->orderBy('vida_util_restante_segundos')
                ->lockForUpdate()->value('vida_util_restante_segundos');
            $datos['vida_util_restante_meses'] = $vidaMinima === null ? null : intdiv((int) $vidaMinima, 30 * 86400);
        } elseif ($tipo === 'usado') {
            $vidas = $this->lotes->saldo($bodega, $codigo, $tipo)->lockForUpdate()->pluck('vida_restante_segundos')->uniqueStrict();
            $vida = $vidas->count() === 1 ? $vidas->first() : null;
            $datos['vida_util_disponible_segundos'] = $vida;
            $datos['vida_util_restante_meses'] = $vida === null ? null : intdiv((int) $vida, 30 * 86400);
        }

        if ($fila) {
            $consulta->update($datos);
        } else {
            $id = DB::table('inventarios')->insertGetId($datos + [
                'bodega_id' => $bodega, 'producto_codigo' => $codigo, 'stock_tipo' => $tipo, 'created_at' => now(),
                'lotes_inicializados' => !$this->porUnidad() && in_array($tipo, InventarioLifecycleService::CONDICIONES_DISPONIBLES, true),
            ]);
            $campos = app(\App\Sistema\ValoresCampos::class);
            $campos->guardar('inventario', $id, $campos->predeterminadosAutomaticos('inventario'));
        }
        app(\App\Sistema\Auditoria::class)->registrar('inventario', 'movimiento', $codigo.'@'.$bodega.'@'.$tipo, [
            'cantidad' => (int) ($fila->cantidad ?? 0),
        ], ['cantidad' => $datos['cantidad']]);

        $minimo = app(\App\Sistema\Ajustes::class)->general('stock_minimo');
        if ($minimo && in_array($tipo, ['nuevo', 'usado'], true)) {
            $disponible = DB::table('inventarios')->where('producto_codigo', $codigo)->where('bodega_id', $bodega)
                ->whereIn('stock_tipo', ['nuevo', 'usado'])->lockForUpdate()->pluck('cantidad')->sum();
            if ($disponible < $minimo && $disponible - $delta >= $minimo) {
                $id = $consulta->value('id');
                $actor = auth()->user();
                DB::afterCommit(function () use ($id, $disponible, $actor) {
                    $inventario = \App\Models\Inventario::find($id);
                    if ($inventario) {
                        $inventario->cantidad = $disponible;
                        app(NotificacionService::class)->safeAction(
                            fn ($notificaciones) => $notificaciones->notificarStockBajo($inventario, $actor)
                        );
                    }
                });
            }
        }
    }

    private function requiereConciliacion(string $codigo, int $bodega): never
    {
        throw ValidationException::withMessages([
            'stock' => "Inventario de {$codigo} en bodega {$bodega} requiere conciliación.",
        ]);
    }
}
