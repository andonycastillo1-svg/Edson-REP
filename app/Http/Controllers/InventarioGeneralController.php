<?php

namespace App\Http\Controllers;

use App\Exports\InventarioGeneralExport;
use App\Models\Bodega;
use App\Services\InventarioLifecycleService;
use App\Sistema\ConsultaCampos;
use App\Sistema\Permisos;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;

class InventarioGeneralController extends Controller
{
    public function __invoke(Request $request, Permisos $permisos)
    {
        $usuario = $request->user();
        abort_unless($permisos->permite($usuario, 'inventario_general.consultar'), 403);
        $exportar = $permisos->permite($usuario, 'inventario_general.exportar');
        $esExportacion = $request->routeIs('inventario-general.exportar');
        abort_if($esExportacion && !$exportar, 403);

        $bodegas = Bodega::orderBy('nombre')->orderBy('id')->get(['id', 'nombre', 'ubicacion']);
        $ordenesBodega = $bodegas->mapWithKeys(fn ($bodega) => ['bodega_'.$bodega->id => $bodega->id]);
        $filtros = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'producto_codigo' => ['nullable', 'string', 'max:50', 'exists:productos,codigo'],
            'bodega' => ['nullable', 'integer', 'min:1', 'exists:bodegas,id'],
            'orden' => ['nullable', Rule::in(['codigo', 'producto', 'bodega', 'nuevos', 'usados', 'total', ...$ordenesBodega->keys()])],
            'direccion' => ['nullable', Rule::in(['asc', 'desc'])],
        ]);
        $bodegaFiltro = $filtros['bodega'] ?? null;
        $bodegasVisibles = $bodegaFiltro === null ? $bodegas : $bodegas->where('id', $bodegaFiltro)->values();
        $orden = $filtros['orden'] ?? 'producto';
        $direccion = $filtros['direccion'] ?? 'asc';
        $bodegaOrden = $ordenesBodega->get($orden);
        if ($bodegaOrden !== null && !$bodegasVisibles->contains('id', $bodegaOrden)) {
            $orden = $filtros['orden'] = 'total';
            $bodegaOrden = null;
        }
        $busqueda = trim($filtros['q'] ?? '');
        $productoCodigo = $filtros['producto_codigo'] ?? null;

        $porBodega = DB::table('inventarios as i')
            ->join('productos as p', 'p.codigo', '=', 'i.producto_codigo')
            ->join('bodegas as b', 'b.id', '=', 'i.bodega_id')
            ->whereIn('i.stock_tipo', InventarioLifecycleService::CONDICIONES_DISPONIBLES)
            ->when($bodegaFiltro, fn ($q, $id) => $q->where('i.bodega_id', $id))
            ->when($productoCodigo !== null, fn ($q) => $q->where('p.codigo', $productoCodigo))
            ->groupBy('p.codigo', 'p.nombre', 'b.id', 'b.nombre')
            ->select('p.codigo', 'p.nombre as producto', 'b.id as bodega_id', 'b.nombre as bodega')
            ->selectRaw("SUM(CASE WHEN i.stock_tipo = 'nuevo' THEN i.cantidad ELSE 0 END) AS nuevos")
            ->selectRaw("SUM(CASE WHEN i.stock_tipo = 'usado' THEN i.cantidad ELSE 0 END) AS usados")
            ->selectRaw('SUM(i.cantidad) AS total')
            ->havingRaw('SUM(i.cantidad) > 0');

        app(ConsultaCampos::class)->buscar($porBodega, $busqueda, ['p.codigo', 'p.nombre', 'p.descripcion']);

        $consulta = DB::query()->fromSub($porBodega, 'saldos')->select('codigo', 'producto')
            ->selectRaw('SUM(nuevos) AS nuevos, SUM(usados) AS usados, SUM(total) AS total')
            ->groupBy('codigo', 'producto');

        if ($bodegaOrden !== null) {
            $consulta->orderByRaw('SUM(CASE WHEN bodega_id = ? THEN total ELSE 0 END) '.$direccion, [$bodegaOrden]);
        } elseif ($orden === 'bodega') {
            $consulta->orderByRaw($direccion === 'asc' ? 'MIN(bodega) asc' : 'MAX(bodega) desc');
        } else {
            $consulta->orderBy($orden, $direccion);
        }
        $consulta->orderBy('codigo');

        if ($esExportacion) {
            $filas = $consulta->get();
        } else {
            $totales = DB::query()->fromSub($porBodega, 'saldos')
                ->selectRaw('COUNT(DISTINCT codigo) AS productos, COALESCE(SUM(nuevos), 0) AS nuevos,
                    COALESCE(SUM(usados), 0) AS usados, COALESCE(SUM(total), 0) AS total')
                ->first();
            $existencias = $consulta->paginate(25, total: (int) $totales->productos)->appends($filtros);
            $filas = $existencias->getCollection();
        }

        if ($filas->isNotEmpty()) {
            $saldos = $porBodega->when(!$esExportacion, fn ($q) => $q->whereIn('p.codigo', $filas->pluck('codigo')))
                ->get()->groupBy('codigo');
            foreach ($filas as $fila) {
                $fila->bodegas = $saldos->get($fila->codigo)?->keyBy('bodega_id');
            }
        }

        if ($esExportacion) {
            return Excel::download(new InventarioGeneralExport($filas, $bodegasVisibles, $usuario->name, [
                'Búsqueda' => $busqueda,
                'Código de producto' => $productoCodigo,
                'Bodega' => $bodegas->find($bodegaFiltro)?->etiqueta,
            ]), 'inventario-general.xlsx');
        }

        $columnas = ['codigo' => 'Código', 'producto' => 'Producto']
            + $bodegasVisibles->mapWithKeys(fn ($bodega) => ['bodega_'.$bodega->id => $bodega->etiqueta])->all()
            + ['nuevos' => 'Total nuevos', 'usados' => 'Total usados', 'total' => 'Total disponible'];

        return view('inventario-general.index', compact(
            'existencias', 'bodegas', 'bodegasVisibles', 'columnas', 'totales', 'filtros', 'orden', 'direccion', 'exportar',
        ));
    }
}
