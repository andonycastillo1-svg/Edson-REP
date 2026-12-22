<?php

namespace App\Http\Controllers\Flujo;

use App\Http\Controllers\Controller;
use App\Models\Bodega;
use App\Models\Consolidado;
use App\Models\Region;
use App\Models\User;
use App\Services\FlujoAcceso;
use App\Services\PlanCompras;
use App\Services\SeguimientoRequerimientos;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SeguimientoController extends Controller
{
    public function __construct(private FlujoAcceso $acceso, private SeguimientoRequerimientos $seguimiento) {}

    public function index(Request $request, PlanCompras $compras)
    {
        $usuario = $request->user();
        $indicadores = $request->routeIs('flujo.seguimiento.indicadores');
        $this->acceso->autorizar($usuario, 'seguimiento');
        if ($indicadores) {
            $this->acceso->autorizar($usuario, 'indicadores');
        }

        $filtros = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'estado' => ['nullable', Rule::in(array_keys(Consolidado::ESTADOS))],
            'region_id' => ['nullable', 'integer'],
            'supervisor_id' => ['nullable', 'integer'],
            'coordinador_id' => ['nullable', 'integer'],
            'almacenista_id' => ['nullable', 'integer'],
            'bodega_id' => ['nullable', 'integer'],
            'desde' => ['nullable', 'date_format:Y-m-d'],
            'hasta' => ['nullable', 'date_format:Y-m-d', ...($request->filled('desde') ? ['after_or_equal:desde'] : [])],
        ]);
        $visible = $this->seguimiento->visibles($usuario);
        $seleccion = $this->seguimiento->filtros(clone $visible, $filtros);
        $lista = $indicadores ? null : (clone $seleccion)->with('coordinador', 'inspecciones.region')
            ->latest('id')->paginate(20)->withQueryString();
        $etapas = $lista ? $compras->etapas($lista->getCollection(), $compras->avance($lista->getCollection()),
            $compras->facturas($lista->getCollection())) : collect();
        $resumen = $indicadores ? $this->indicadores($seleccion, $compras) : [];

        $ids = (clone $visible)->select('consolidados.id');
        $inspecciones = DB::table('consolidado_inspeccion as ci')->join('inspecciones as i', 'i.id', '=', 'ci.inspeccion_id')
            ->whereIn('ci.consolidado_id', clone $ids);
        $asignaciones = DB::table('asignaciones_inventarios as a')->join('consolidado_necesidades as n', 'n.id', '=', 'a.requerimiento_id')
            ->join('consolidado_colaboradores as p', 'p.id', '=', 'n.consolidado_colaborador_id')
            ->whereIn('p.consolidado_id', clone $ids);
        $bodegas = Bodega::whereIn('id', (clone $asignaciones)->select('a.bodega_id'))
            ->orWhereIn('id', (clone $asignaciones)->join('despacho_regional_lineas as dl', 'dl.asignacion_id', '=', 'a.id')
                ->join('despachos_regionales as d', 'd.id', '=', 'dl.despacho_id')->select('d.bodega_destino_id'))
            ->orderBy('nombre')->get(['id', 'nombre', 'ubicacion'])->pluck('etiqueta', 'id');
        $opciones = [
            'region_id' => ['Región', Region::whereIn('id', (clone $inspecciones)->select('i.region_id'))->orderBy('nombre')->pluck('nombre', 'id')],
            'coordinador_id' => ['Coordinación', User::whereIn('id', (clone $visible)->select('coordinador_id'))->orderBy('name')->pluck('name', 'id')],
            'supervisor_id' => ['Supervisión', User::whereIn('id', (clone $inspecciones)->select('i.supervisor_id'))->orderBy('name')->pluck('name', 'id')],
            'almacenista_id' => ['Responsable de entrega', User::whereIn('id', (clone $asignaciones)
                ->join('entregas_inventario as e', 'e.id', '=', 'a.grupo_asignacion')->select('e.responsable_entrega_id'))->orderBy('name')->pluck('name', 'id')],
            'bodega_id' => ['Bodega', $bodegas],
        ];

        return view('flujo.seguimiento.index', compact('lista', 'etapas', 'resumen', 'indicadores', 'filtros', 'opciones'));
    }

    public function show(Request $request, int $consolidado)
    {
        $this->acceso->autorizar($request->user(), 'seguimiento');
        $fila = $this->seguimiento->visibles($request->user())->findOrFail($consolidado);

        return view('flujo.seguimiento.show', ['fila' => $fila] + $this->seguimiento->detalle($fila, $request->user()));
    }

    private function indicadores($seleccion, PlanCompras $compras): array
    {
        $resultado = [
            'En coordinación' => 0, 'Aprobados sin corte' => 0, 'Unidades pendientes del proveedor' => 0,
            'Líneas de factura atrasadas' => 0, 'Unidades recibidas pendientes de asignación' => 0,
            'Despachos en tránsito' => 0, 'Entregas pendientes de preparación' => 0,
            'Hojas firmadas pendientes' => 0, 'Hojas firmadas vencidas' => 0,
        ];
        $resultado += array_fill_keys(array_values(PlanCompras::ETAPAS), 0);
        $duraciones = [
            'Aprobación a compra' => ['total' => 0, 'n' => 0],
            'Pedido a recepción' => ['total' => 0, 'n' => 0],
            'Asignación a entrega' => ['total' => 0, 'n' => 0],
        ];
        $despachos = $entregasVistas = $detallesVistos = $atrasadas = [];
        $seleccion->chunkById(100, function ($lote) use ($compras, &$resultado, &$duraciones, &$despachos, &$entregasVistas, &$detallesVistos, &$atrasadas) {
            $lote->load(['participantes.necesidades.asignaciones.entrega.documentos', 'participantes.necesidades.asignaciones.despachoLinea.despacho']);
            $facturas = $compras->facturas($lote);
            $avance = $compras->avance($lote)->groupBy('consolidado_id');
            foreach ($lote as $fila) {
                $etapa = $compras->etapa($fila, $avance->get($fila->id, collect()), $facturas->get($fila->id, collect()));
                if ($etapa !== null) {
                    $resultado[PlanCompras::ETAPAS[$etapa]]++;
                }
                $resultado['En coordinación'] += (int) in_array($fila->estado, ['enviado', 'revision', 'correccion'], true);
                $resultado['Aprobados sin corte'] += (int) ($fila->estado === 'aprobado' && $fila->corte_id === null);
                $asignadas = $fila->participantes->flatMap->necesidades->flatMap->asignaciones;
                foreach ($avance->get($fila->id, collect()) as $linea) {
                    $resultado['Unidades pendientes del proveedor'] += $linea['pendiente_recepcion'];
                    foreach ($linea['detalles_atrasados'] as $detalle) {
                        $atrasadas[$detalle] = true;
                    }
                    $resultado['Unidades recibidas pendientes de asignación'] += max(0, min(
                        $linea['aprobada'] - $linea['asignadas'], $linea['recibida'] - ($linea['asignadas'] - $linea['stock_previo'])
                    ));
                }
                if ($fila->aprobado_en && ($primera = $facturas->get($fila->id, collect())->sortBy('created_at')->first())?->created_at) {
                    $this->sumarDuracion($duraciones['Aprobación a compra'], $fila->aprobado_en, $primera->created_at);
                }
                foreach ($asignadas->pluck('entrega')->filter()->unique('id') as $entrega) {
                    if (isset($entregasVistas[$entrega->id])) {
                        continue;
                    }
                    $entregasVistas[$entrega->id] = true;
                    $firmaPendiente = $entrega->faltaHojaFirmada();
                    $resultado['Hojas firmadas pendientes'] += (int) ($entrega->primera_impresion_en !== null && $firmaPendiente);
                    $resultado['Hojas firmadas vencidas'] += (int) ($firmaPendiente && $entrega->vence_firma_en?->lte(now()));
                    $resultado['Entregas pendientes de preparación'] += (int) ($entrega->disponible_preparacion_en !== null && $entrega->primera_impresion_en === null && $firmaPendiente);
                    if ($entrega->recibida_en) {
                        $this->sumarDuracion($duraciones['Asignación a entrega'], $entrega->created_at, $entrega->recibida_en);
                    }
                }
                foreach ($asignadas->pluck('despachoLinea.despacho')->filter() as $despacho) {
                    if ($despacho->recibido_en === null) {
                        $despachos[$despacho->id] = true;
                    }
                }
            }

            $lineas = DB::table('compra_detalle_consolidado as v')->join('consolidado_lineas as l', 'l.id', '=', 'v.consolidado_linea_id')
                ->join('compra_detalles as d', 'd.id', '=', 'v.compra_detalle_id')->join('compras as c', 'c.id', '=', 'd.compra_id')
                ->leftJoin('compra_recepciones as r', 'r.compra_detalle_id', '=', 'd.id')->whereIn('l.consolidado_id', $lote->modelKeys())
                ->whereColumn('d.cantidad_recibida', 'd.cantidad')->get(['d.id',
                    'c.fecha_compra', 'c.fecha_pedido', 'r.recibida_en'])->groupBy('id');
            foreach ($lineas as $id => $recepciones) {
                if (isset($detallesVistos[$id])) {
                    continue;
                }
                $detallesVistos[$id] = true;
                $linea = $recepciones->first();
                if ($ultima = $recepciones->max('recibida_en')) {
                    $this->sumarDuracion($duraciones['Pedido a recepción'], $linea->fecha_pedido ?? $linea->fecha_compra, $ultima);
                }
            }
        });
        $resultado['Líneas de factura atrasadas'] = count($atrasadas);
        $resultado['Despachos en tránsito'] = count($despachos);
        foreach ($duraciones as $etapa => $datos) {
            $resultado[$etapa] = $datos['n'] ? round($datos['total'] / $datos['n'] / 3600, 1).' h' : 'Sin datos';
        }

        return $resultado;
    }

    private function sumarDuracion(array &$acumulado, mixed $desde, mixed $hasta): void
    {
        if ($desde !== null && $hasta !== null && ($segundos = \Illuminate\Support\Carbon::parse($desde)->diffInSeconds($hasta)) >= 0) {
            $acumulado['total'] += $segundos;
            $acumulado['n']++;
        }
    }
}
