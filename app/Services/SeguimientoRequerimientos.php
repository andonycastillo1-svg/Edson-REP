<?php

namespace App\Services;

use App\Models\Consolidado;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SeguimientoRequerimientos
{
    public function __construct(private FlujoAcceso $acceso, private PlanCompras $compras) {}

    public function visibles(User $usuario): Builder
    {
        return Consolidado::query()->where(function ($q) use ($usuario) {
            $q->whereRaw('1 = 0');
            if ($this->acceso->puede($usuario, 'consolidados')) {
                $q->orWhereIn('consolidados.id', $this->acceso->consolidados($usuario)->select('consolidados.id'));
            }
            if ($this->acceso->puede($usuario, 'inspecciones')) {
                $inspecciones = $this->acceso->inspecciones($usuario)->where('supervisor_id', $usuario->id);
                $q->orWhere(fn ($propias) => $propias->where('captura_directa', true)
                    ->whereHas('inspecciones', fn ($i) => $i->whereIn('inspecciones.id', $inspecciones->select('inspecciones.id')))
                    ->whereDoesntHave('participantes', fn ($p) => $p->whereNotExists(fn ($origen) => $origen->selectRaw('1')
                        ->from('consolidado_inspeccion as ci')->join('inspecciones as i', 'i.id', '=', 'ci.inspeccion_id')
                        ->whereColumn('ci.consolidado_id', 'consolidado_colaboradores.consolidado_id')
                        ->whereColumn('i.colaborador_codigo', 'consolidado_colaboradores.colaborador_codigo')
                        ->where('i.supervisor_id', $usuario->id))));
            }
        });
    }

    public function filtros(Builder $consulta, array $datos): Builder
    {
        return $consulta
            ->when($datos['q'] ?? null, fn ($q, $texto) => $q->where('nombre', 'like', '%'.$texto.'%'))
            ->when($datos['estado'] ?? null, fn ($q, $estado) => $q->where('estado', $estado))
            ->when($datos['region_id'] ?? null, fn ($q, $region) => $q->whereHas('inspecciones', fn ($i) => $i->where('region_id', $region)))
            ->when($datos['coordinador_id'] ?? null, fn ($q, $id) => $q->where('coordinador_id', $id))
            ->when($datos['supervisor_id'] ?? null, fn ($q, $id) => $q->whereHas('inspecciones', fn ($i) => $i->where('supervisor_id', $id)))
            ->when($datos['almacenista_id'] ?? null, fn ($q, $id) => $q->whereHas('participantes.necesidades.asignaciones.entrega', fn ($e) =>
                $e->where('responsable_entrega_id', $id)->orWhere('confirmada_por', $id)))
            ->when($datos['bodega_id'] ?? null, fn ($q, $id) => $q->whereHas('participantes.necesidades.asignaciones', fn ($a) =>
                $a->where('bodega_id', $id)->orWhereHas('despachoLinea.despacho', fn ($d) => $d->where('bodega_destino_id', $id))))
            ->when($datos['desde'] ?? null, fn ($q, $desde) => $q->where('created_at', '>=', $desde.' 00:00:00'))
            ->when($datos['hasta'] ?? null, fn ($q, $hasta) => $q->where('created_at', '<=', $hasta.' 23:59:59'));
    }

    public function detalle(Consolidado $consolidado, User $usuario): array
    {
        $consolidado->load(['corte', 'inspecciones.supervisor', 'inspecciones.fotos.responsable', 'coordinador', 'eventos.user',
            'participantes.necesidades.fotos.responsable', 'participantes.necesidades.producto',
            'participantes.necesidades.asignaciones.user', 'participantes.necesidades.asignaciones.incidencias.registrador',
            'participantes.necesidades.asignaciones.incidencias.alerta.actuaciones.usuario',
            'participantes.necesidades.asignaciones.entrega.documentos.subidoPor',
            'participantes.necesidades.asignaciones.entrega.responsableEntrega',
            'participantes.necesidades.asignaciones.entrega.confirmador',
            'participantes.necesidades.asignaciones.entrega.impresor',
            'participantes.necesidades.asignaciones.despachoLinea.despacho.emisor',
            'participantes.necesidades.asignaciones.despachoLinea.despacho.receptor']);
        $verConsolidado = $this->acceso->puede($usuario, 'consolidados') && $this->acceso->consolidados($usuario)->whereKey($consolidado->id)->exists();
        $eventos = collect();
        foreach ($consolidado->inspecciones as $inspeccion) {
            $this->evento($eventos, 'Inspección registrada', $inspeccion->created_at, $inspeccion->supervisor?->name,
                url: $this->acceso->puede($usuario, 'inspecciones') ? route('flujo.inspecciones.show', $inspeccion) : null);
        }

        $acciones = [
            'enviar' => 'Enviado a coordinación', 'revisar' => 'Revisión iniciada', 'ajustar' => 'Requerimiento ajustado',
            'aprobar' => 'Requerimiento aprobado', 'recibir_central' => 'Recibido en central', 'agrupar_en_corte' => 'Corte generado',
            'plan_compra' => 'Compra planificada', 'cerrar' => 'Compras cerradas', 'devolver' => 'Devuelto para corrección',
            'actualizar_inspeccion' => 'Inspección modificada',
        ];
        foreach ($consolidado->eventos->whereIn('accion', array_keys($acciones)) as $evento) {
            $estado = data_get($evento->cambios, 'estado.nuevo');
            $this->evento($eventos, $acciones[$evento->accion], $evento->created_at, $evento->user?->name,
                Consolidado::ESTADOS[$estado] ?? null, $verConsolidado ? $evento->nota : null);
        }
        if ($consolidado->corte && !$consolidado->eventos->contains('accion', 'agrupar_en_corte')) {
            $this->evento($eventos, 'Corte generado', $consolidado->corte->created_at, $consolidado->corte->operador?->name);
        }

        $facturas = $this->compras->facturas(collect([$consolidado]))->get($consolidado->id, collect());
        $compradores = User::whereKey($facturas->pluck('responsable_id')->filter()->unique())->pluck('name', 'id');
        $prefijo = AccesoInventarioOperativo::prefijo($usuario);
        $puedeCompra = app(AccesoInventarioOperativo::class)->buscar($usuario, 'compras.consultar',
            [(int) app(BodegaAccessService::class)->principal()?->id]) !== null;
        foreach ($facturas as $factura) {
            $this->evento($eventos, $factura->no_pedido ? 'Pedido registrado' : 'Factura registrada', $factura->created_at, $compradores->get($factura->responsable_id),
                estado: $factura->no_pedido && !$factura->no_factura ? 'Pendiente de facturar' : ($factura->distribucion_confirmada_en ? 'Registrada' : 'Pendiente de conciliación'),
                url: $puedeCompra ? route($prefijo.'.compras.show', $factura->id) : null);
        }
        $eventosCompra = DB::table('sistema_auditoria as a')->leftJoin('users as u', 'u.id', '=', 'a.actor_id')
            ->where('a.modulo', 'compras')->whereIn('a.registro', $facturas->pluck('id'))
            ->whereIn('a.accion', ['adjuntar_factura', 'recepcion_completa'])->get(['a.accion', 'a.registro', 'a.created_at', 'u.name']);
        foreach ($eventosCompra as $compra) {
            $this->evento($eventos, $compra->accion === 'adjuntar_factura' ? 'Factura asociada al pedido' : 'Compra recibida completamente',
                $compra->created_at, $compra->name, url: $puedeCompra ? route($prefijo.'.compras.show', $compra->registro) : null);
        }
        $recepciones = DB::table('compra_recepciones as r')->join('compra_detalles as d', 'd.id', '=', 'r.compra_detalle_id')
            ->join('compra_detalle_consolidado as v', 'v.compra_detalle_id', '=', 'd.id')
            ->join('consolidado_lineas as l', 'l.id', '=', 'v.consolidado_linea_id')->where('l.consolidado_id', $consolidado->id)
            ->join('users as u', 'u.id', '=', 'r.user_id')->get(['d.producto_codigo', 'r.recibida_en', 'u.name', 'r.observaciones']);
        foreach ($recepciones as $recepcion) {
            $this->evento($eventos, 'Recepción de proveedor e ingreso a inventario', $recepcion->recibida_en, $recepcion->name,
                $recepcion->producto_codigo, $verConsolidado ? $recepcion->observaciones : null);
        }

        $necesidades = $consolidado->participantes->flatMap->necesidades;
        $asignaciones = $necesidades->flatMap->asignaciones;
        $entregas = $asignaciones->pluck('entrega')->filter()->unique('id');
        foreach ($entregas as $entrega) {
            $asignacion = $asignaciones->firstWhere('grupo_asignacion', $entrega->id);
            $this->evento($eventos, 'Asignación registrada', $entrega->created_at, $asignacion?->user?->name);
            $responsable = $entrega->responsableEntrega?->name;
            $this->evento($eventos, 'Disponible para preparar', $entrega->disponible_preparacion_en, $responsable);
            $this->evento($eventos, 'Hoja abierta para imprimir', $entrega->primera_impresion_en, $entrega->impresor?->name);
            $this->evento($eventos, 'Entrega al colaborador', $entrega->recibida_en, $entrega->confirmador?->name);
            $hoja = $entrega->documentos->where('tipo_documento', 'asignacion_firmada')->sortBy('id')->first();
            $this->evento($eventos, 'Hoja firmada recibida', $hoja?->created_at, $hoja?->subidoPor?->name);
            $this->evento($eventos, 'Vencimiento documental', $entrega->atraso_firma_en, $responsable, 'Entrega vencida');
        }
        foreach ($asignaciones->pluck('despachoLinea.despacho')->filter()->unique('id') as $despacho) {
            $this->evento($eventos, 'Despacho regional enviado', $despacho->enviado_en, $despacho->emisor?->name);
            $this->evento($eventos, 'Recepción regional registrada', $despacho->recibido_en, $despacho->receptor?->name);
        }
        foreach ($asignaciones->flatMap->incidencias as $incidencia) {
            $this->evento($eventos, 'Incidencia registrada', $incidencia->created_at, $incidencia->registrador?->name);
            $cierre = $incidencia->alerta?->actuaciones->where('accion', 'finalizar')->last();
            $this->evento($eventos, 'Incidencia finalizada', $cierre?->created_at, $cierre?->usuario?->name);
        }
        $historial = DB::table('sistema_auditoria as a')->leftJoin('users as u', 'u.id', '=', 'a.actor_id')
            ->where('a.modulo', 'asignaciones')->whereIn('a.registro', $entregas->pluck('id'))
            ->whereIn('a.accion', ['identificar_responsable', 'completar_entrega'])->get(['a.accion', 'a.created_at', 'u.name']);
        foreach ($historial as $cambio) {
            $this->evento($eventos, $cambio->accion === 'completar_entrega' ? 'Entrega completada' : 'Responsable de entrega identificado',
                $cambio->created_at, $cambio->name);
        }

        $cantidades = $this->compras->avance(collect([$consolidado]))->map(function ($fila) use ($asignaciones) {
            $articulos = $asignaciones->where('producto_codigo', $fila['codigo']);

            return $fila + [
                'asignadas' => $articulos->count(),
                'despachadas' => $articulos->filter(fn ($a) => $a->despachoLinea !== null)->count(),
                'recibidas_region' => $articulos->filter(fn ($a) => $a->despachoLinea?->condicion === 'recibido')->count(),
                'diferencias_region' => $articulos->filter(fn ($a) => in_array($a->despachoLinea?->condicion, ['faltante', 'danado'], true))->count(),
                'entregadas' => $articulos->filter(fn ($a) => $a->entrega?->recibida_en !== null)->count(),
                'documentadas' => $articulos->filter(fn ($a) => $a->entrega?->recibida_en !== null && !$a->entrega->faltaHojaFirmada())->count(),
            ];
        });
        $completo = $consolidado->aprobado_en !== null && $cantidades->isNotEmpty()
            && $cantidades->every(fn ($fila) => $fila['documentadas'] >= $fila['aprobada']);
        $fotos = $verConsolidado ? $consolidado->inspecciones->flatMap->fotos->concat($necesidades->flatMap->fotos) : collect();

        $ordenados = $eventos->sortBy('fecha')->values();
        $ordenados = $ordenados->map(function ($evento, $indice) use ($ordenados) {
            $previo = $ordenados->get($indice - 1);
            return $evento + ['transcurrido' => $previo && !$previo['fecha']->equalTo($evento['fecha'])
                ? $previo['fecha']->diffForHumans($evento['fecha'], ['parts' => 2, 'syntax' => Carbon::DIFF_ABSOLUTE])
                : null];
        });

        return [
            'eventos' => $ordenados, 'mediciones' => $this->mediciones($ordenados, $completo), 'cantidades' => $cantidades, 'completo' => $completo,
            'fotos' => $fotos, 'verConsolidado' => $verConsolidado,
            'inspeccionesConFotos' => $verConsolidado ? collect() : $consolidado->inspecciones->filter(fn ($i) => $i->fotos->isNotEmpty()),
        ];
    }

    private function mediciones(Collection $eventos, bool $completo): array
    {
        $etapas = [
            'Inspección a aprobación' => ['Inspección registrada', 'Requerimiento aprobado'],
            'Aprobación a compra' => ['Requerimiento aprobado', 'Factura registrada'],
            'Compra a primera recepción' => ['Factura registrada', 'Recepción de proveedor e ingreso a inventario'],
            'Recepción a asignación' => ['Recepción de proveedor e ingreso a inventario', 'Asignación registrada'],
            'Asignación a despacho' => ['Asignación registrada', 'Despacho regional enviado'],
            'Despacho a recepción regional' => ['Despacho regional enviado', 'Recepción regional registrada'],
            'Recepción regional a preparación' => ['Recepción regional registrada', 'Disponible para preparar'],
            'Primera impresión a primera hoja firmada' => ['Hoja abierta para imprimir', 'Hoja firmada recibida'],
        ];
        $fechas = $eventos->unique('etapa')->pluck('fecha', 'etapa');
        if ($fechas->has('Pedido registrado')) {
            $fechas->put('Factura registrada', $fechas->get('Pedido registrado'));
        }
        $duraciones = [];
        foreach ($etapas as $etapa => [$desde, $hasta]) {
            if (isset($fechas[$desde], $fechas[$hasta]) && $fechas[$hasta]->gte($fechas[$desde])) {
                $duraciones[$etapa] = $fechas[$desde]->diffForHumans($fechas[$hasta], ['parts' => 2, 'syntax' => Carbon::DIFF_ABSOLUTE]);
            }
        }
        if (isset($fechas['Inspección registrada'])) {
            $cierre = $completo ? $eventos->whereIn('etapa', ['Entrega completada', 'Hoja firmada recibida', 'Entrega al colaborador'])->last()['fecha'] ?? null : now();
            if ($cierre) {
                $duraciones[$completo ? 'Tiempo total' : 'Tiempo total abierto'] = $fechas['Inspección registrada']
                    ->diffForHumans($cierre, ['parts' => 2, 'syntax' => Carbon::DIFF_ABSOLUTE]);
            }
        }

        return $duraciones;
    }

    private function evento(Collection $eventos, string $etapa, mixed $fecha, ?string $responsable, ?string $estado = null, ?string $nota = null, ?string $url = null): void
    {
        if ($fecha !== null) {
            $eventos->push(compact('etapa', 'responsable', 'estado', 'nota', 'url') + ['fecha' => Carbon::parse($fecha)]);
        }
    }
}
