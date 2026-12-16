<?php

namespace App\Services;

use App\Models\Consolidado;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PlanCompras
{
    public const ETAPAS = [
        'planificar' => 'Pendiente de planificación', 'inventario' => 'Cubierto por inventario',
        'comprar' => 'Pendiente de compra', 'recibir' => 'Comprado pendiente de recepción',
        'asignar' => 'Recibido pendiente de asignación', 'despachar' => 'Pendiente de despacho',
        'entregar' => 'Pendiente de entrega', 'entregado' => 'Entregado', 'cerrado' => 'Cerrado',
        'conciliar' => 'Pendiente de conciliación', 'sin_unidades' => 'Sin cantidades aprobadas',
    ];

    public const ATENCION = ['planificar', 'comprar', 'conciliar'];

    public function aprobados(array $ids, bool $bloquear = false): Collection
    {
        $consulta = Consolidado::whereKey($ids)->where('estado', 'aprobado')->orderBy('id');
        $filas = ($bloquear ? $consulta->lockForUpdate() : $consulta)->get();
        if ($filas->count() !== count($ids)) {
            throw ValidationException::withMessages(['consolidados' => 'Selecciona consolidados aprobados y vigentes.']);
        }

        return $filas;
    }

    public function avance(Collection $consolidados, bool $bloquear = false): Collection
    {
        if ($consolidados->isEmpty()) {
            return collect();
        }
        $lineas = DB::table('consolidado_lineas')->whereIn('consolidado_id', $consolidados->pluck('id'))
            ->join('productos', 'productos.codigo', '=', 'consolidado_lineas.producto_codigo')
            ->orderBy('consolidado_id')->orderBy('consolidado_lineas.id')
            ->when($bloquear, fn ($q) => $q->lockForUpdate())
            ->get(['consolidado_lineas.*', 'productos.nombre']);
        $planes = DB::table('consolidado_planes_compra')->whereIn('consolidado_linea_id', $lineas->pluck('id'))
            ->orderByDesc('constancia_id');
        $vinculos = DB::table('compra_detalle_consolidado')->whereIn('consolidado_linea_id', $lineas->pluck('id'));

        // Tras bloquear el consolidado, MySQL debe leer las distribuciones y los planes ya confirmados.
        $planes = ($bloquear ? $planes->lockForUpdate() : $planes)->get()->unique('consolidado_linea_id')->keyBy('consolidado_linea_id');
        $vinculos = ($bloquear ? $vinculos->lockForUpdate() : $vinculos)->get();
        [$recibidas, $atrasadas] = $this->recepcionesDistribuidas($vinculos->pluck('compra_detalle_id')->unique(), $bloquear);
        $facturadas = $vinculos->groupBy('consolidado_linea_id');

        $salidas = $this->salidas($consolidados, $bloquear);
        $planesInternos = $consolidados->keyBy('id')->map->plan_compra;

        return $lineas->map(function ($fila) use ($planes, $facturadas, $recibidas, $atrasadas, $planesInternos, $salidas) {
            $anterior = $planes->get($fila->id);
            $plan = $planesInternos->get($fila->consolidado_id)[$fila->id] ?? null;
            $distribuciones = $facturadas->get($fila->id, collect());
            $comprada = (int) $distribuciones->sum('cantidad');
            $recibida = $recibidas[$fila->id] ?? 0;
            $decidida = $plan['compra'] ?? ($anterior ? (int) $anterior->cantidad_decidida : null);
            $considerada = $plan['existencia'] ?? ($anterior ? (int) $anterior->existencia_considerada : null);

            $salida = $salidas->get($fila->id);
            $asignadas = (int) ($salida->asignadas ?? 0);
            // La recepción de mañana no puede explicar una salida de ayer. Los cortes de
            // cobertura son acumulativos: se toma el máximo, nunca la suma de facturas.
            $stockPrevio = max(0, $asignadas - $recibida, (int) $distribuciones->max('stock_previo'));
            $cubierta = max($stockPrevio, (int) $considerada);
            $limite = max(0, $fila->cantidad - $cubierta);
            $pendiente = max(0, min($decidida ?? $limite, $limite) - $comprada);

            return [
                'id' => $fila->id, 'consolidado_id' => $fila->consolidado_id,
                'codigo' => $fila->producto_codigo, 'producto' => $fila->nombre, 'aprobada' => (int) $fila->cantidad,
                'comprada' => $comprada, 'recibida' => $recibida, 'pendiente_recepcion' => $comprada - $recibida,
                'detalles_atrasados' => $atrasadas[$fila->id] ?? [],
                'considerada' => $considerada, 'decidida' => $decidida,
                'pendiente' => $pendiente, 'stock_previo' => $stockPrevio,
                'sin_cobertura' => $decidida !== null ? max(0, $limite - $decidida) : 0,
                'asignadas' => $asignadas, 'entregadas' => (int) ($salida->entregadas ?? 0),
                'por_despachar' => (int) ($salida->por_despachar ?? 0),
            ];
        });
    }

    /** Antes de cada ingreso posterior, preservar las salidas que no pudieron proceder de él. */
    public function registrarCoberturaPrevia(int $detalle): void
    {
        $vinculos = DB::table('compra_detalle_consolidado as v')
            ->join('consolidado_lineas as l', 'l.id', '=', 'v.consolidado_linea_id')
            ->where('v.compra_detalle_id', $detalle)->orderBy('l.id')->lockForUpdate()
            ->get(['l.id', 'l.consolidado_id', 'v.stock_previo'])->keyBy('id');
        if ($vinculos->isEmpty()) {
            return;
        }
        $consolidados = Consolidado::whereKey($vinculos->pluck('consolidado_id'))->orderBy('id')->lockForUpdate()->get();
        foreach ($this->avance($consolidados, bloquear: true) as $fila) {
            $vinculo = $vinculos->get($fila['id']);
            if ($vinculo && $fila['stock_previo'] > (int) $vinculo->stock_previo) {
                DB::table('compra_detalle_consolidado')->where('compra_detalle_id', $detalle)
                    ->where('consolidado_linea_id', $fila['id'])->update(['stock_previo' => $fila['stock_previo']]);
            }
        }
    }

    private function salidas(Collection $consolidados, bool $bloquear): Collection
    {
        // Una fila vinculada representa una unidad, incluso después de su devolución.
        return DB::table('consolidado_lineas as l')
            ->join('consolidado_colaboradores as p', 'p.consolidado_id', '=', 'l.consolidado_id')
            ->join('consolidado_necesidades as n', fn ($join) => $join->on('n.consolidado_colaborador_id', '=', 'p.id')
                ->on('n.producto_codigo', '=', 'l.producto_codigo'))
            ->join('asignaciones_inventarios as a', 'a.requerimiento_id', '=', 'n.id')
            ->leftJoin('entregas_inventario as e', 'e.id', '=', 'a.grupo_asignacion')
            ->leftJoin('despacho_regional_lineas as d', 'd.asignacion_id', '=', 'a.id')
            ->whereIn('l.consolidado_id', $consolidados->pluck('id'))
            ->groupBy('l.id')->selectRaw('l.id, COUNT(*) AS asignadas')
            ->selectRaw('SUM(CASE WHEN e.recibida_en IS NOT NULL THEN 1 ELSE 0 END) AS entregadas')
            ->selectRaw("SUM(CASE WHEN e.modalidad = 'regional' AND d.id IS NULL AND e.recibida_en IS NULL THEN 1 ELSE 0 END) AS por_despachar")
            ->when($bloquear, fn ($q) => $q->lockForUpdate())->get()->keyBy('id');
    }

    public function etapa(Consolidado $consolidado, Collection $filas, Collection $facturas): ?string
    {
        if (!in_array($consolidado->estado, ['aprobado', 'cerrado'], true)) {
            return null;
        }
        $activas = $filas->where('aprobada', '>', 0);
        $cerrado = $consolidado->estado === 'cerrado';
        if ($activas->isEmpty()) {
            return $cerrado ? 'cerrado' : 'sin_unidades';
        }
        if ($facturas->contains('distribucion_confirmada_en', null)) {
            return 'conciliar';
        }
        if (!$cerrado && $activas->contains(fn ($f) => $f['sin_cobertura'] > 0 ||
            ($f['decidida'] === null && !$f['comprada'] && $f['pendiente'] > 0))) {
            return 'planificar';
        }
        if (!$cerrado && $activas->contains('pendiente', '>', 0)) {
            return 'comprar';
        }
        if ($activas->contains('pendiente_recepcion', '>', 0)) {
            return 'recibir';
        }
        $sinAsignar = $activas->filter(fn ($f) => $f['asignadas'] < $f['aprobada']);
        if ($sinAsignar->isNotEmpty()) {
            return $sinAsignar->contains(fn ($f) => $f['recibida'] > $f['asignadas'] - $f['stock_previo'])
                ? 'asignar' : ($cerrado && $sinAsignar->contains('pendiente', '>', 0) ? 'cerrado' : 'inventario');
        }
        if ($activas->contains('por_despachar', '>', 0)) {
            return 'despachar';
        }
        if ($activas->contains(fn ($f) => $f['entregadas'] < $f['aprobada'])) {
            return 'entregar';
        }

        return $cerrado ? 'cerrado' : 'entregado';
    }

    public function etapas(Collection $consolidados, Collection $avance, Collection $facturas): Collection
    {
        $grupos = $avance->groupBy('consolidado_id');

        return $consolidados->mapWithKeys(fn ($c) => [$c->id => $this->etapa($c,
            $grupos->get($c->id, collect()), $facturas->get($c->id, collect()))]);
    }

    private function recepcionesDistribuidas(Collection $detalles, bool $bloquear): array
    {
        $consulta = DB::table('compra_detalles as d')->whereIn('d.id', $detalles)
            ->join('compra_detalle_consolidado as r', 'r.compra_detalle_id', '=', 'd.id')
            ->orderBy('d.id')->orderBy('r.consolidado_linea_id');
        $filas = ($bloquear ? $consulta->lockForUpdate() : $consulta)->get([
            'd.id', 'd.cantidad as facturada', 'd.cantidad_recibida', 'd.recepcion_estimada', 'r.consolidado_linea_id', 'r.cantidad',
        ]);
        $restante = [];
        $recibidas = $atrasadas = [];
        $hoy = today()->toDateString();
        foreach ($filas as $fila) {
            // Una recepción se atribuye primero a las líneas de requerimiento más antiguas de la factura.
            $restante[$fila->id] ??= (int) ($fila->cantidad_recibida ?? $fila->facturada);
            $cantidad = min($restante[$fila->id], (int) $fila->cantidad);
            $restante[$fila->id] -= $cantidad;
            if ($cantidad < $fila->cantidad && $fila->recepcion_estimada && $fila->recepcion_estimada < $hoy) {
                $atrasadas[$fila->consolidado_linea_id][] = $fila->id;
            }
            $recibidas[$fila->consolidado_linea_id] = ($recibidas[$fila->consolidado_linea_id] ?? 0) + $cantidad;
        }

        return [$recibidas, $atrasadas];
    }

    /** Misma prioridad por línea que recepcionesDistribuidas, con el tramo de cada ingreso. */
    public function recepcionesDe(Consolidado $consolidado): Collection
    {
        $tramos = DB::table('compra_detalle_consolidado as v')
            ->join('consolidado_lineas as l', 'l.id', '=', 'v.consolidado_linea_id')
            ->where('l.consolidado_id', $consolidado->id)
            ->select('v.compra_detalle_id', 'v.cantidad', 'l.producto_codigo')
            ->selectSub(DB::table('compra_detalle_consolidado as previa')->selectRaw('COALESCE(SUM(previa.cantidad), 0)')
                ->whereColumn('previa.compra_detalle_id', 'v.compra_detalle_id')
                ->whereColumn('previa.consolidado_linea_id', '<', 'v.consolidado_linea_id'), 'inicio')
            ->get()->keyBy('compra_detalle_id');
        $acumulado = [];
        $resultado = collect();
        $recepciones = DB::table('compra_recepciones as r')->join('users as u', 'u.id', '=', 'r.user_id')
            ->whereIn('r.compra_detalle_id', $tramos->keys())->orderBy('r.id')
            ->get(['r.compra_detalle_id', 'r.cantidad', 'r.recibida_en', 'u.name', 'r.observaciones']);
        foreach ($recepciones as $recepcion) {
            $id = $recepcion->compra_detalle_id;
            $tramo = $tramos[$id];
            $desde = $acumulado[$id] ?? 0;
            $hasta = $acumulado[$id] = $desde + $recepcion->cantidad;
            $aplicada = min($hasta, $tramo->inicio + $tramo->cantidad) - max($desde, $tramo->inicio);
            if ($aplicada > 0) {
                $recepcion->producto_codigo = $tramo->producto_codigo;
                $recepcion->cantidad = $aplicada;
                $resultado->push($recepcion);
            }
        }

        return $resultado;
    }

    public function facturas(Collection $consolidados): Collection
    {
        return DB::table('compra_consolidado')->whereIn('consolidado_id', $consolidados->pluck('id'))
            ->join('compras', 'compras.id', '=', 'compra_consolidado.compra_id')
            ->join('proveedores', 'proveedores.id', '=', 'compras.proveedor_id')
            ->orderByRaw('COALESCE(compras.fecha_pedido, compras.fecha_compra) DESC')->orderByDesc('compras.id')
            ->get(['compra_consolidado.consolidado_id', 'compras.id', 'compras.no_factura', 'compras.fecha_compra', 'compras.no_pedido', 'compras.fecha_pedido',
                'compras.distribucion_confirmada_en', 'compras.autorizado_por', 'compras.created_at', 'compras.responsable_id', 'proveedores.nombre as proveedor'])->groupBy('consolidado_id');
    }

    public function conciliacionesPendientes(Collection $consolidados, bool $bloquear = false): bool
    {
        $consulta = DB::table('compra_consolidado')->whereIn('consolidado_id', $consolidados->pluck('id'))
            ->join('compras', 'compras.id', '=', 'compra_consolidado.compra_id')
            ->whereNull('compras.distribucion_confirmada_en');

        return ($bloquear ? $consulta->lockForUpdate() : $consulta)->first(['compras.id']) !== null;
    }

    public function puedeCerrar(Consolidado $consolidado, bool $bloquear = false): bool
    {
        $seleccion = collect([$consolidado]);

        return !$this->conciliacionesPendientes($seleccion, $bloquear)
            && !$this->avance($seleccion, $bloquear)->contains(fn ($fila) => $fila['pendiente'] > 0 || $fila['pendiente_recepcion'] > 0 || $fila['sin_cobertura'] > 0);
    }

    public function saldoCentral(Collection $lineas, int $bodega, bool $bloquear = false): Collection
    {
        return DB::table('inventarios')->where('bodega_id', $bodega)->whereIn('stock_tipo', ['nuevo', 'usado'])
            ->whereIn('producto_codigo', $lineas->pluck('codigo')->unique())->groupBy('producto_codigo')
            ->when($bloquear, fn ($q) => $q->lockForUpdate())
            ->select('producto_codigo')->selectRaw('SUM(cantidad) AS disponible')->pluck('disponible', 'producto_codigo');
    }

    public function sugerencias(Collection $seleccion, Collection $disponible, Collection $saldo): Collection
    {
        $libre = $disponible->all();

        return $seleccion->map(function ($fila) use ($saldo, &$libre) {
            $codigo = $fila['codigo'];
            $considerada = $fila['considerada'];
            if ($considerada === null) {
                $considerada = min($fila['pendiente'], $libre[$codigo] ?? 0);
                $libre[$codigo] = ($libre[$codigo] ?? 0) - $considerada;
            }

            return $fila + [
                'central' => (int) $saldo->get($codigo, 0),
                'considerada_sugerida' => $fila['considerada'] ?? ($considerada + min($fila['stock_previo'], max(0, $fila['aprobada'] - $fila['comprada']))),
                'sugerida' => $fila['decidida'] === null ? $fila['pendiente'] - $considerada : $fila['pendiente'],
            ];
        });
    }

    public function resumen(Collection $lineas, Collection $facturas, ?Collection $saldo): Collection
    {
        $facturasPorId = $facturas->collapse()->keyBy('id');
        $reparto = DB::table('compra_detalle_consolidado as reparto')
            ->join('compra_detalles as detalle', 'detalle.id', '=', 'reparto.compra_detalle_id')
            ->whereIn('reparto.consolidado_linea_id', $lineas->pluck('id'))
            ->get(['reparto.consolidado_linea_id', 'detalle.compra_id', 'reparto.cantidad'])->groupBy('consolidado_linea_id');

        return $lineas->groupBy('codigo')->map(function ($filas, $codigo) use ($saldo, $facturasPorId, $reparto) {
            $comprada = (int) $filas->sum('comprada');
            $pendiente = $saldo !== null ? (int) $filas->sum('sugerida') : null;
            $facturadas = $filas->flatMap(fn ($fila) => $reparto->get($fila['id'], collect()))->groupBy('compra_id');

            return [
                'codigo' => $codigo, 'producto' => $filas->first()['producto'],
                'aprobada' => (int) $filas->sum('aprobada'), 'central' => $saldo !== null ? (int) $saldo->get($codigo, 0) : null,
                'considerada' => $filas->contains(fn ($fila) => $fila['considerada'] !== null) ? (int) $filas->sum('considerada') : null,
                'compra_total' => $pendiente !== null ? $comprada + $pendiente : null,
                'comprada' => $comprada, 'recibida' => $filas->sum('recibida'), 'pendiente_recepcion' => $filas->sum('pendiente_recepcion'),
                'pendiente' => $pendiente, 'sin_cobertura' => $filas->sum('sin_cobertura'),
                'facturas' => $facturadas->map(fn ($grupo, $id) => [
                    'factura' => $facturasPorId->get($id), 'cantidad' => $grupo->sum('cantidad'),
                ])->filter(fn ($registro) => $registro['factura'] !== null)->values(),
            ];
        })->sortBy('producto', SORT_NATURAL | SORT_FLAG_CASE)->values();
    }

    public function saldoParaPlan(Collection $activas, Collection $saldo): Collection
    {
        // El saldo agregado puede incluir recepciones ya atribuidas. El cálculo es conservador y no reserva inventario.
        $cobertura = $activas->groupBy('codigo')->map(fn ($grupo) => $grupo->sum(
            fn ($fila) => max(0, $fila['recibida'] + max($fila['stock_previo'], (int) $fila['considerada']) - $fila['asignadas'])
        ));

        return $saldo->map(fn ($cantidad, $codigo) => max(0, $cantidad - $cobertura->get($codigo, 0)));
    }

    public function validarPlan(Collection $seleccion, Collection $activas, Collection $saldo, array $propuestas): Collection
    {
        if ($seleccion->isEmpty() || array_diff($seleccion->pluck('id')->all(), array_keys($propuestas))
            || array_diff(array_keys($propuestas), $seleccion->pluck('id')->all())) {
            throw ValidationException::withMessages(['propuestas' => 'Completa el plan de cada producto del consolidado vigente.']);
        }

        $filas = $seleccion->map(function ($fila) use ($propuestas) {
            $considerada = (int) $propuestas[$fila['id']]['existencia'];
            $decidida = (int) $propuestas[$fila['id']]['compra'];
            $tope = max($fila['comprada'], $fila['aprobada'] - $fila['stock_previo']);
            if ($decidida < $fila['comprada'] || $decidida > $tope || $considerada + $decidida > $fila['aprobada']) {
                throw ValidationException::withMessages(['propuestas' => "Revisa {$fila['codigo']}. Conserva las unidades recibidas y no superes la cantidad aprobada."]);
            }

            return $fila + ['existencia' => $considerada, 'propuesta' => $decidida];
        });
        $libre = $this->saldoParaPlan($activas, $saldo);
        foreach ($filas->groupBy('codigo') as $codigo => $grupo) {
            $adicional = $grupo->sum(fn ($f) => max($f['stock_previo'], $f['existencia'])
                - max($f['stock_previo'], (int) $f['considerada']));
            if ($adicional > $libre->get($codigo, 0)) {
                throw ValidationException::withMessages(['propuestas' => "El saldo central de {$codigo} no alcanza para las nuevas unidades consideradas. Actualiza las necesidades."]);
            }
        }

        return $filas;
    }
}
