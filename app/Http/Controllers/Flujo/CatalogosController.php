<?php

namespace App\Http\Controllers\Flujo;

use App\Http\Controllers\Controller;
use App\Models\MotivoAsignacion;
use App\Models\Producto;
use App\Models\ProcesoInspeccion;
use App\Models\Region;
use App\Services\FlujoAcceso;
use App\Services\RegionesCoordinacion;
use App\Services\ExportarExcel;
use App\Sistema\Auditoria;
use App\Sistema\ValoresCampos;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CatalogosController extends Controller
{
    public function __construct(private FlujoAcceso $acceso, private Auditoria $auditoria) {}

    public function index(Request $request)
    {
        $this->acceso->autorizar($request->user(), 'configurar');
        if ($request->boolean('xlsx') && $this->acceso->puede($request->user(), 'configurar_regiones')) {
            $regiones = Region::orderBy('nombre')->get();
            $procesos = ProcesoInspeccion::orderBy('nombre')->get();
            $coordinacion = app(RegionesCoordinacion::class);
            $matriz = $coordinacion->matriz($regiones, $procesos, $coordinacion->coordinadores());
            $filas = $regiones->flatMap(fn ($region) => $procesos->map(fn ($proceso) => [
                $region->nombre, $region->activa ? 'Activa' : 'Inactiva', $proceso->nombre,
                $proceso->activo ? 'Activo' : 'Inactivo', $matriz[$region->id][$proceso->id]->nombre,
            ]));

            return app(ExportarExcel::class)->descargar('regiones', ['Región', 'Estado', 'Proceso', 'Estado del proceso', 'Responsable'], $filas);
        }
        if ($request->boolean('xlsx')) {
            $filas = Region::with('coordinador')->orderBy('nombre')->orderBy('id')->lazy(250)->map(fn ($region) => [
                $region->nombre, $region->activa ? 'Activa' : 'Inactiva', $region->coordinador?->name,
            ]);

            return app(ExportarExcel::class)->descargar('regiones', ['Región', 'Estado', 'Coordinador configurado'], $filas);
        }
        $estados = ['nullable', Rule::in(['activos', 'inactivos', 'todos'])];
        $filtros = $request->validate(['estado_region' => $estados, 'estado_proceso' => $estados, 'estado_articulo' => $estados, 'estado_motivo' => $estados]);
        $regiones = Region::when(($filtros['estado_region'] ?? 'activos') !== 'todos',
            fn ($q) => $q->where('activa', ($filtros['estado_region'] ?? 'activos') === 'activos'))->orderBy('nombre')->get();
        $secciones = DB::table('inspeccion_secciones')->orderBy('orden')->get();
        $articulos = DB::table('inspeccion_articulos')->leftJoin('productos', 'productos.codigo', '=', 'inspeccion_articulos.producto_codigo')
            ->when(($filtros['estado_articulo'] ?? 'activos') !== 'todos',
                fn ($q) => $q->where('inspeccion_articulos.activo', ($filtros['estado_articulo'] ?? 'activos') === 'activos'))
            ->select('inspeccion_articulos.*', 'productos.activo as producto_activo')->orderBy('inspeccion_articulos.orden')->orderBy('inspeccion_articulos.id')->get()->groupBy('seccion');
        $productos = Producto::activos()->orderBy('nombre')->get(['codigo', 'nombre']);
        $motivos = MotivoAsignacion::when(($filtros['estado_motivo'] ?? 'activos') !== 'todos',
            fn ($q) => $q->where('activo', ($filtros['estado_motivo'] ?? 'activos') === 'activos'))->orderBy('id')->get();

        $procesos = ProcesoInspeccion::when(($filtros['estado_proceso'] ?? 'activos') !== 'todos',
            fn ($q) => $q->where('activo', ($filtros['estado_proceso'] ?? 'activos') === 'activos'))->orderBy('nombre')->get();

        $opciones = $responsables = collect();
        if ($this->acceso->puede($request->user(), 'configurar_regiones')) {
            $coordinacion = app(RegionesCoordinacion::class);
            $opciones = $coordinacion->coordinadores()->sortBy('name');
            $responsables = $coordinacion->matriz($regiones, $procesos, $opciones);
        }

        return view('flujo.catalogos', compact('opciones', 'responsables', 'regiones', 'secciones', 'articulos', 'productos', 'motivos', 'procesos', 'filtros'));
    }

    public function producto(Request $request, ValoresCampos $campos)
    {
        $this->acceso->autorizar($request->user(), 'configurar');
        $datos = $request->validate([
            'codigo' => ['required', 'string', 'max:50', 'unique:productos,codigo'],
            'nombre' => ['required', 'string', 'max:150'],
            'categoria' => ['nullable', 'string', 'max:50'],
            'unidad_medida' => ['nullable', 'string', 'max:50'],
            'vida_util_meses' => ['nullable', 'integer', 'between:1,1200'],
            'descripcion' => ['nullable', 'string', 'max:10000'],
        ]);
        $datos['vida_util_meses'] ??= app(\App\Sistema\Ajustes::class)->general('vida_util');
        $valores = $campos->preparar($request, 'productos', true);
        try {
            DB::transaction(function () use ($datos, $campos, $valores) {
                $campos->verificarClaveDisponible('productos', $datos['codigo']);
                $producto = Producto::create($datos);
                $campos->guardar('productos', $producto->codigo, $valores);
                $this->auditoria->registrar('productos', 'alta_catalogo_inspeccion', $producto->codigo, null, $datos);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['codigo' => 'El código ya existe. Selecciónalo en el artículo.']);
        }

        return back()->with('success', 'Producto creado en el catálogo.');
    }

    public function coordinacion(Request $request, RegionesCoordinacion $coordinacion)
    {
        $this->acceso->autorizar($request->user(), 'configurar');
        $this->acceso->autorizar($request->user(), 'configurar_regiones');
        $datos = $request->validate([
            'region_id' => ['required', 'integer', 'exists:regiones,id'],
            'proceso_id' => ['required', 'integer', 'exists:procesos_inspeccion,id'],
            'coordinador_id' => ['required', 'integer', 'exists:users,id'],
            'responsable_actual' => ['required', 'integer', 'min:0'],
            'confirmar_coordinacion' => ['sometimes', 'boolean'],
        ]);
        $coordinacion->configurarProceso($datos['region_id'], $datos['proceso_id'], $datos['coordinador_id'],
            $request->user(), $datos['responsable_actual'], $request->boolean('confirmar_coordinacion'));

        return back()->with('success', 'Coordinación actualizada para nuevas inspecciones.');
    }

    public function proceso(Request $request, ?int $id = null)
    {
        $this->acceso->autorizar($request->user(), 'configurar');
        $datos = $request->validate([
            'nombre' => ['required', 'string', 'max:120', Rule::unique('procesos_inspeccion')->ignore($id)],
            'activo' => ['required', 'boolean'],
        ]);

        return $this->guardar('procesos_inspeccion', $id, $datos + ['updated_at' => now()], ['created_at' => now()]);
    }

    public function region(Request $request, ?int $id = null)
    {
        $this->acceso->autorizar($request->user(), 'configurar_regiones');
        $datos = $request->validate([
            'nombre' => ['required', 'string', 'max:120', Rule::unique('regiones')->ignore($id)],
            'activa' => ['required', 'boolean'],
        ]);

        return $this->guardar('regiones', $id, $datos + ['updated_at' => now()], ['created_at' => now()]);
    }

    public function seccion(Request $request, string $clave)
    {
        $this->acceso->autorizar($request->user(), 'configurar');
        $datos = $request->validate([
            'nombre' => ['required', 'string', 'max:160'], 'orden' => ['required', 'integer', 'between:0,65535'],
        ]);
        DB::transaction(function () use ($clave, $datos) {
            $consulta = DB::table('inspeccion_secciones')->where('clave', $clave);
            $antes = $consulta->lockForUpdate()->first() ?? abort(404);
            $consulta->update($datos);
            $this->auditoria->registrar('flujo', 'configurar_seccion', $clave, (array) $antes, $datos);
        }, 3);

        return back()->with('success', 'Sección guardada.');
    }

    public function articulo(Request $request, ?int $id = null)
    {
        $this->acceso->autorizar($request->user(), 'configurar');
        $datos = $request->validate([
            'seccion' => ['required', 'string', 'exists:inspeccion_secciones,clave'],
            'etiqueta' => ['required', 'string', 'max:160'],
            'descripcion' => ['nullable', 'string', 'max:500'],
            'producto_codigo' => [Rule::requiredIf(fn () => $request->boolean('activo')), 'nullable', 'string',
                'exists:productos,codigo', Rule::unique('inspeccion_articulos')->ignore($id)],
            'orden' => ['required', 'integer', 'between:0,65535'],
            'activo' => ['required', 'boolean'],
        ]);
        if (filled($datos['producto_codigo'] ?? null)) {
            $datos['producto_codigo'] = Producto::findOrFail($datos['producto_codigo'])->codigo;
        }

        // La columna histórica sigue siendo obligatoria al crear un artículo.
        return $this->guardar('inspeccion_articulos', $id, $datos, ['maximo' => 0]);
    }

    public function motivo(Request $request, ?int $id = null)
    {
        $this->acceso->autorizar($request->user(), 'configurar');
        $datos = $request->validate([
            'codigo' => ['required', 'string', 'regex:/^[a-z0-9_]+$/', 'max:45', Rule::unique('motivos_asignacion')->ignore($id)],
            'nombre' => ['required', 'string', 'max:120'],
            'politica' => ['required', Rule::in(array_keys(MotivoAsignacion::POLITICAS))],
            'activo' => ['required', 'boolean'],
        ]);

        return $this->guardar('motivos_asignacion', $id, $datos);
    }

    private function guardar(string $tabla, ?int $id, array $datos, array $alCrear = [])
    {
        DB::transaction(function () use ($tabla, $id, $datos, $alCrear) {
            $consulta = DB::table($tabla)->where('id', $id);
            $antes = $id ? $consulta->lockForUpdate()->first() ?? abort(404) : null;
            if ($tabla === 'inspeccion_articulos' && isset($datos['producto_codigo']) &&
                (!$antes || $antes->producto_codigo !== $datos['producto_codigo'] || (!$antes->activo && $datos['activo']))) {
                app(\App\Services\VigenciaOperativa::class)->productos([$datos['producto_codigo']]);
            }
            if ($antes) {
                if ($tabla === 'regiones' && $antes->activa && !$datos['activa']) {
                    app(\App\Services\VigenciaOperativa::class)->inactivarRegion((new Region)->newFromBuilder((array) $antes));
                }
                $consulta->update($datos);
            } else {
                $id = DB::table($tabla)->insertGetId($datos + $alCrear);
            }
            $this->auditoria->registrar('flujo', 'configurar_'.$tabla, $id, $antes ? (array) $antes : null, $datos);
        }, 3);

        return back()->with('success', 'Configuración guardada.');
    }
}
