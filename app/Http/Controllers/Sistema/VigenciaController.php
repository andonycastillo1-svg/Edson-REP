<?php

namespace App\Http\Controllers\Sistema;

use App\Http\Controllers\Controller;
use App\Models\Bodega;
use App\Models\Producto;
use App\Services\FlujoAcceso;
use App\Services\VigenciaOperativa;
use App\Sistema\Auditoria;
use App\Sistema\Permisos;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class VigenciaController extends Controller
{
    public function __construct(private Permisos $permisos, private FlujoAcceso $flujo) {}

    public function index(Request $request)
    {
        $datos = $request->validate([
            'catalogo' => ['nullable', Rule::in(['bodegas', 'productos'])],
            'estado' => ['nullable', Rule::in(['activos', 'inactivos', 'todos'])],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $catalogos = array_filter([
            'bodegas' => $this->permisos->ruta($request->user(), 'admin.bodegas.edit') ? 'Bodegas' : null,
            'productos' => $this->flujo->puede($request->user(), 'configurar') ? 'Productos' : null,
        ]);
        $catalogo = $datos['catalogo'] ?? array_key_first($catalogos);
        abort_unless(isset($catalogos[$catalogo]), 403);
        $estado = $datos['estado'] ?? 'activos';
        $q = $datos['q'] ?? '';
        $modelo = $catalogo === 'bodegas' ? new Bodega : new Producto;
        $filas = $modelo->newQuery()
            ->when($estado !== 'todos', fn ($c) => $c->where('activo', $estado === 'activos'))
            ->when($q !== '', fn ($c) => $c->where('nombre', 'like', '%'.$q.'%'))
            ->orderBy('nombre')->orderBy($modelo->getKeyName())->paginate(20)->withQueryString();

        return view('sistema.vigencia', compact('filas', 'catalogos', 'catalogo', 'estado', 'q'));
    }

    public function cambiar(Request $request, string $catalogo, string $registro, VigenciaOperativa $vigencia, Auditoria $auditoria)
    {
        $datos = $request->validate(['activo' => ['required', 'boolean']]);
        if ($catalogo === 'bodegas') {
            abort_unless($this->permisos->ruta($request->user(), 'admin.bodegas.edit'), 403);
        } else {
            $this->flujo->autorizar($request->user(), 'configurar');
        }
        $modelo = $catalogo === 'bodegas' ? new Bodega : new Producto;
        DB::transaction(function () use ($modelo, $catalogo, $registro, $datos, $vigencia, $auditoria) {
            $fila = $modelo->newQuery()->lockForUpdate()->findOrFail($registro);
            $activo = (bool) $datos['activo'];
            if ($activo === $fila->activo) {
                return;
            }
            if (!$activo) {
                $fila instanceof Bodega ? $vigencia->inactivarBodega($fila) : $vigencia->inactivarProducto($fila);
            }
            $antes = $fila->activo;
            $fila->forceFill(['activo' => $activo])->save();
            $auditoria->registrar($catalogo, 'cambiar_vigencia', $fila->getKey(), ['activo' => $antes], ['activo' => $activo]);
        }, 3);

        return back()->with('ok', $datos['activo'] ? 'Registro reactivado.' : 'Registro inactivado.');
    }
}
