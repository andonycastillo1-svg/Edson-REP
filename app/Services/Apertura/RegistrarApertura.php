<?php

namespace App\Services\Apertura;

use App\Models\AsignacionInventario;
use App\Models\AsignacionPeriodo;
use App\Models\EntregaInventario;
use App\Models\InventarioExistencia;
use App\Models\InventarioLoteOperativo;
use App\Services\AsignacionVidaUtilService;
use App\Services\InventarioStockService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Persistencia exclusiva del corte inicial. No ejecuta salidas ni recepciones de compra. */
final class RegistrarApertura
{
    public function __construct(private AsignacionVidaUtilService $vida, private InventarioStockService $stock) {}

    public function guardar(Collection $filas, bool $porUnidad): void
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('La apertura requiere una transacción.');
        }
        $entregas = [];
        $saldos = [];
        foreach ($filas as $fila) {
            $custodia = $fila['tipo'] === 'asignado';
            $cantidad = (int) $fila['cantidad'];
            $meses = $fila['vida_original_meses'] === '' ? null : (int) $fila['vida_original_meses'];
            $segundos = $fila['vida_disponible_segundos'] === '' ? null : (int) $fila['vida_disponible_segundos'];
            $responsable = $fila['responsable_id'] === '' ? null : (int) $fila['responsable_id'];
            $base = [
                'producto_codigo' => $fila['producto_codigo'], 'ingresado_en' => $fila['ingresado_en'],
                'valor_referencia' => $fila['costo_unitario'],
            ];
            if ($custodia) {
                $entrega = $entregas[$fila['documento']] ??= EntregaInventario::create([
                    'id' => (string) Str::uuid(), 'modalidad' => 'directa', 'control_documental' => false,
                    'salida_en' => $fila['salida_en'], 'recibida_en' => $fila['recibida_en'],
                    'responsable_entrega_id' => $responsable,
                ]);
            } else {
                $saldos[$fila['bodega_id']][$fila['producto_codigo']][$fila['condicion']] =
                    ($saldos[$fila['bodega_id']][$fila['producto_codigo']][$fila['condicion']] ?? 0) + $cantidad;
            }

            // Un lote agotado conserva costo y antigüedad sin engrosar el disponible.
            $lote = $porUnidad ? null : InventarioLoteOperativo::create($base + [
                'bodega_id' => $fila['bodega_id'], 'stock_tipo' => $fila['condicion'],
                'cantidad' => $custodia ? 0 : $cantidad, 'vida_original_meses' => $meses,
                'vida_restante_segundos' => $segundos,
            ]);
            $registros = $porUnidad || $custodia ? $cantidad : 1;
            for ($i = 1; $i <= $registros; $i++) {
                $unidad = $porUnidad ? InventarioExistencia::create($base + [
                    'bodega_id' => $custodia ? null : $fila['bodega_id'],
                    'condicion' => $custodia ? 'asignado' : $fila['condicion'],
                    'vida_util_inicial_segundos' => $meses === null ? null : $meses * 2592000,
                    'vida_util_restante_segundos' => $segundos,
                    'disponible_desde' => $custodia ? null : $fila['ingresado_en'],
                    'creado_por_user_id' => auth()->id(),
                ]) : null;
                $asignacion = $custodia
                    ? $this->custodia($fila, $entrega, $lote, $unidad, $meses, $segundos) : null;

                DB::table('inventario_apertura_lineas')->insert([
                    'apertura_id' => 1, 'referencia' => $fila['referencia'], 'ordinal' => $i,
                    'origen' => $i === 1 ? json_encode($fila, JSON_THROW_ON_ERROR) : null,
                    'lote_id' => $lote?->id, 'existencia_id' => $unidad?->id, 'asignacion_id' => $asignacion?->id,
                ]);
            }
        }

        foreach ($saldos as $bodega => $productos) {
            foreach ($productos as $codigo => $condiciones) {
                foreach ($condiciones as $tipo => $cantidad) {
                    $this->stock->abrirSaldo($bodega, (string) $codigo, $tipo, $cantidad);
                }
            }
        }
    }

    private function custodia(array $fila, EntregaInventario $entrega, ?InventarioLoteOperativo $lote,
        ?InventarioExistencia $unidad, ?int $meses, ?int $segundos): AsignacionInventario
    {
        $asignacion = AsignacionInventario::create([
            'grupo_asignacion' => $entrega->id, 'estado' => 'Activa', 'cantidad_asignada' => 1,
            'colaborador_codigo' => $fila['colaborador_codigo'], 'producto_codigo' => $fila['producto_codigo'],
            'bodega_id' => $fila['bodega_id'], 'user_id' => $entrega->responsable_entrega_id,
            'stock_tipo' => $fila['condicion'], 'tipo_entrega' => 'historica',
            'costo_unitario' => $fila['costo_unitario'], 'fecha' => $entrega->salida_en,
            'lote_operativo_id' => $lote?->id, 'vida_util_original_meses' => $meses,
            'vida_util_disponible_segundos' => $segundos,
            'vida_util_restante_meses' => $segundos === null ? null : intdiv($segundos, 2592000),
            'observaciones' => 'Apertura histórica. Hoja de origen '.$fila['documento'],
        ]);
        if ($unidad) {
            AsignacionPeriodo::create([
                'asignacion_inventario_id' => $asignacion->id, 'inventario_existencia_id' => $unidad->id,
                'tipo_inventario' => $fila['condicion'], 'estado_entrega' => 'buen_estado',
                'asignado_en' => $entrega->salida_en, 'vida_util_al_asignar_segundos' => $segundos,
                'bodega_origen_id' => $fila['bodega_id'], 'asignado_por_user_id' => $entrega->responsable_entrega_id,
                'valor_referencia' => $fila['costo_unitario'],
            ]);
        }
        $this->vida->registrarInicio($asignacion, $entrega->recibida_en);
        $asignacion->estadoHistorial()->create([
            'estado' => 'activo', 'fecha_evento' => $entrega->recibida_en,
            'detalle' => 'Custodia vigente al abrir inventario. Referencia '.$fila['referencia'],
            'user_id' => $entrega->responsable_entrega_id,
        ]);

        return $asignacion;
    }
}
