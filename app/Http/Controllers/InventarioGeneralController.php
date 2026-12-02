<?php

namespace App\Http\Controllers;

use App\Exports\InventarioGeneralExport;
use App\Models\Bodega;
use App\Services\InventarioLifecycleService;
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
        abort_if($request->routeIs('inventario-general.exportar') && !$exportar, 403);

        $columnas = ['codigo' => 'Código', 'producto' => 'Producto', 'bodega' => 'Bodega', 'nuevos' => 'Nuevos',
            'usados' => 'Usados', 'total' => 'Total disponible'];
        $filtros = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'producto_codigo' => ['nullable', 'string', 'max:50', 'exists:productos,codigo'],
            'bodega' => ['nullable', 'integer', 'min:1', 'exists:bodegas,id'],
            'orden' => ['nullable', Rule::in(array_keys($columnas))],
            'direccion' => ['nullable', Rule::in(['asc', 'desc'])],
        ]);
        $orden = $filtros['orden'] ?? 'producto';
        $direccion = $filtros['direccion'] ?? 'asc';
        $bodegas = Bodega::orderBy('nombre')->orderBy('id')->get(['id', 'nombre']);
        $busqueda = trim($filtros['q'] ?? '');
        $productoCodigo = $filtros['producto_codigo'] ?? null;

        $consulta = DB::table('inventarios as i')
            ->join('productos as p', 'p.codigo', '=', 'i.producto_codigo')
            ->join('bodegas as b', 'b.id', '=', 'i.bodega_id')
            ->whereIn('i.stock_tipo', InventarioLifecycleService::CONDICIONES_DISPONIBLES)
            ->when($filtros['bodega'] ?? null, fn ($q, $id) => $q->where('i.bodega_id', $id))
            ->when($productoCodigo !== null, fn ($q) => $q->where('p.codigo', $productoCodigo))
            ->when($busqueda !== '', fn ($q) => $q->where(fn ($campo) =>
                $campo->where('p.codigo', 'like', '%'.$busqueda.'%')->orWhere('p.nombre', 'like', '%'.$busqueda.'%')))
            ->groupBy('p.codigo', 'p.nombre', 'b.id', 'b.nombre')
            ->select('p.codigo', 'p.nombre as producto', 'b.id as bodega_id', 'b.nombre as bodega')
            ->selectRaw("SUM(CASE WHEN i.stock_tipo = 'nuevo' THEN i.cantidad ELSE 0 END) AS nuevos")
            ->selectRaw("SUM(CASE WHEN i.stock_tipo = 'usado' THEN i.cantidad ELSE 0 END) AS usados")
            ->selectRaw('SUM(i.cantidad) AS total')
            ->havingRaw('SUM(i.cantidad) > 0')
            ->orderBy($orden, $direccion)->orderBy('p.codigo')->orderBy('b.id');

        if ($request->routeIs('inventario-general.exportar')) {
            return Excel::download(new InventarioGeneralExport($consulta->get(), $usuario->name, [
                'Búsqueda' => $busqueda,
                'Código de producto' => $productoCodigo,
                'Bodega' => $bodegas->find($filtros['bodega'] ?? null)?->nombre,
            ]), 'inventario-general.xlsx');
        }

        $existencias = $consulta->paginate(25)->withQueryString();

        return view('inventario-general.index', compact('existencias', 'bodegas', 'columnas', 'filtros', 'orden', 'direccion', 'exportar'));
    }
}
