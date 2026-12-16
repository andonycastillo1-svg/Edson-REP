<?php

namespace App\Http\Controllers\Flujo;

use App\Http\Controllers\Controller;
use App\Services\ExportacionesOperativas;
use App\Services\ConsolidacionInspecciones;
use Illuminate\Database\Eloquent\Collection as Registros;
use App\Models\Colaborador;
use App\Models\Inspeccion;
use App\Models\Region;
use App\Models\ProcesoInspeccion;
use App\Services\RegionesCoordinacion;
use App\Models\User;
use App\Services\DocumentoPrivado;
use App\Services\FlujoAcceso;
use App\Services\EvidenciaRequerimiento;
use App\Sistema\Auditoria;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class InspeccionController extends Controller
{
    public function __construct(private FlujoAcceso $acceso, private EvidenciaRequerimiento $evidencia) {}

    public function index(Request $request)
    {
        $filtros = $request->validate([
            'q' => ['nullable', 'string', 'max:150'],
            'desde' => ['nullable', 'date_format:Y-m-d'], 'hasta' => ['nullable', 'date_format:Y-m-d', ...($request->filled('desde') ? ['after_or_equal:desde'] : [])],
            'proceso' => ['nullable', Rule::anyOf(['integer', 'in:historico'])],
            'coordinador' => ['nullable', 'integer'], 'supervisor' => ['nullable', 'integer'], 'region' => ['nullable', 'integer'],
        ]);
        $usuario = $request->user();
        $exportar = $request->boolean('xlsx');
        $consulta = $this->acceso->inspecciones($usuario, $exportar ? 'exportar_inspecciones' : 'inspecciones')->with('region', 'supervisor', 'colaborador', 'coordinador', 'consolidados.coordinador');
        app(\App\Sistema\ConsultaCampos::class)->buscarConRelaciones($consulta, $filtros['q'] ?? null,
            ['inspecciones.id', 'colaborador_codigo', 'proceso_nombre', 'puesto'], [
                'colaborador' => ['nombre'], 'supervisor' => ['name'], 'region' => ['nombre'],
                'lineas' => ['producto_codigo', 'etiqueta'],
            ]);
        foreach (['supervisor' => 'supervisor_id', 'region' => 'region_id'] as $filtro => $campo) {
            if (!empty($filtros[$filtro])) {
                $consulta->where($campo, $filtros[$filtro]);
            }
        }
        if (($filtros['proceso'] ?? null) === 'historico') {
            $consulta->whereNull('proceso_id');
        } elseif (!empty($filtros['proceso'])) {
            $consulta->where('proceso_id', $filtros['proceso']);
        }
        if (!empty($filtros['coordinador'])) {
            $consulta->where(function ($q) use ($filtros) {
                $q->whereHas('consolidados', fn ($c) => $c->where('consolidados.coordinador_id', $filtros['coordinador']))
                    ->orWhere(fn ($i) => $i->whereDoesntHave('consolidados')->where('coordinador_id', $filtros['coordinador']));
            });
        }
        if (!empty($filtros['desde'])) {
            $consulta->where('fecha', '>=', $filtros['desde']);
        }
        if (!empty($filtros['hasta'])) {
            $consulta->where('fecha', '<=', $filtros['hasta']);
        }
        if ($exportar) {
            return app(ExportacionesOperativas::class)->inspecciones($consulta);
        }
        $supervisores = $this->acceso->inspecciones($usuario)->distinct()->pluck('supervisor_id');
        $regiones = Region::whereIn('id', $this->acceso->inspecciones($usuario)->select('region_id'))->orderBy('nombre')->get();
        $opciones = app(RegionesCoordinacion::class)->opciones($regiones->modelKeys());
        $coordinadores = $opciones->flatten(1)->pluck('id')
            ->merge($this->acceso->inspecciones($usuario)->whereNotNull('coordinador_id')->distinct()->pluck('coordinador_id'))
            ->unique()->values();
        $procesos = ProcesoInspeccion::orderBy('nombre')->get();
        $personas = User::whereKey($supervisores->merge($coordinadores)->unique()->all())->get()->keyBy('id');
        $inspecciones = $consulta->latest('id')->paginate($this->acceso->puede($usuario, 'consolidar') ? 100 : 30)->withQueryString();

        return view('flujo.inspecciones', compact('inspecciones', 'regiones', 'personas', 'supervisores', 'coordinadores', 'procesos', 'opciones'));
    }

    public function create(Request $request)
    {
        $this->acceso->autorizar($request->user(), 'capturar');
        $regiones = Region::whereIn('id', $this->acceso->regiones($request->user(), 'capturar'))->orderBy('nombre')->get();
        $secciones = DB::table('inspeccion_secciones')->orderBy('orden')->get();
        $articulos = $this->catalogo()
            ->orderBy('orden')->orderBy('id')->get()->groupBy('seccion');
        $procesos = ProcesoInspeccion::where('activo', true)->orderBy('nombre')->get();
        $preferencias = $request->validate([
            'proceso' => ['nullable', 'integer'],
            'fecha' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'region' => ['nullable', 'integer'],
        ]);

        $costos = $this->evidencia->costos($articulos->flatten(1)->pluck('producto_codigo')->unique());

        return view('flujo.inspeccion-form', compact('regiones', 'secciones', 'articulos', 'preferencias', 'procesos', 'costos'));
    }

    public function colaboradores(Request $request, Region $region)
    {
        $this->acceso->autorizar($request->user(), 'capturar');
        abort_unless($this->acceso->regiones($request->user(), 'capturar')->whereKey($region->id)->exists(), 404);

        return response()->json(Colaborador::where('region_id', $region->id)->where('estado', 'Activo')
            ->orderBy('nombre')->get(['codigo', 'nombre', 'puesto']))->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request)
    {
        $this->acceso->autorizar($request->user(), 'capturar');
        $datos = $request->validate([
            'solicitud_id' => ['required', 'uuid'], 'fecha' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'proceso_id' => ['required', 'integer', 'exists:procesos_inspeccion,id'],
            'region_id' => ['required', 'integer', 'exists:regiones,id'], 'colaborador_codigo' => ['required', 'string', 'max:255'],
            'cantidades' => ['nullable', 'array', 'max:1000'], 'cantidades.*' => ['nullable', 'integer', 'min:0', Rule::anyOf(['integer:strict', 'string'])],
            'observaciones' => ['nullable', 'string', 'max:4000'], 'destino' => ['nullable', 'in:continuar,finalizar'],
            'fotos' => ['nullable', 'array', 'max:8'], 'fotos.*' => EvidenciaRequerimiento::IMAGEN,
            'fotos_producto' => ['nullable', 'array', 'max:30'], 'fotos_producto.*' => EvidenciaRequerimiento::IMAGEN,
        ]);
        $archivos = [];
        $porProducto = [];
        try {
            foreach ($request->file('fotos', []) as $foto) {
                $archivos[] = $this->evidencia->guardar($foto, $request->user());
            }
            foreach ($request->file('fotos_producto', []) as $id => $foto) {
                $porProducto[$id] = $this->evidencia->guardar($foto, $request->user());
            }
            $inspeccion = DB::transaction(function () use ($datos, $request, $archivos, $porProducto) {
                $usuario = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
                $this->acceso->autorizar($usuario, 'capturar');
                app(\App\Services\VigenciaOperativa::class)->regiones([$datos['region_id']]);
                $region = $this->acceso->regiones($usuario, 'capturar')->whereKey($datos['region_id'])->first();
                $proceso = ProcesoInspeccion::whereKey($datos['proceso_id'])->where('activo', true)->lockForUpdate()->first();
                if (!$proceso) {
                    throw ValidationException::withMessages(['proceso_id' => 'Selecciona un proceso activo.']);
                }
                $colaborador = Colaborador::whereKey($datos['colaborador_codigo'])->lockForUpdate()->first();
                if (!$colaborador || $colaborador->estado !== 'Activo' || (int) $colaborador->region_id !== (int) $datos['region_id']
                    || blank($colaborador->puesto) || !$region) {
                    throw ValidationException::withMessages(['colaborador_codigo' => 'Selecciona un colaborador activo de esta región con puesto registrado.']);
                }
                if (Inspeccion::where('supervisor_id', $usuario->id)->where('solicitud_id', $datos['solicitud_id'])->exists()) {
                    throw ValidationException::withMessages(['solicitud_id' => 'La inspección ya se registró.']);
                }
                $lineas = $this->lineas($datos['cantidades'] ?? []);
                $this->evidencia->validarCaptura($lineas, $porProducto, collect());
                $fotos = $this->fotosDeProductos($lineas, $porProducto);
                $directa = (bool) config('flujo.coordinacion_directa');
                $coordinador = app(RegionesCoordinacion::class)->paraProceso($region->id, $proceso->id);
                $fila = Inspeccion::create([
                    'supervisor_id' => $usuario->id, 'coordinador_id' => $coordinador->id,
                    'proceso_id' => $proceso->id, 'proceso_nombre' => $proceso->nombre,
                    'region_id' => $region->id, 'captura_regional' => true, 'observaciones' => $datos['observaciones'] ?? null,
                    'colaborador_codigo' => $colaborador->codigo, 'puesto' => $colaborador->puesto, 'fecha' => $datos['fecha'],
                    'solicitud_id' => $datos['solicitud_id'],
                ]);
                $fila->lineas()->createMany($lineas->values()->all());
                $fila->fotos()->createMany([...$archivos, ...$fotos]);
                $this->acceso->registrarCaptura($usuario, $region->id, $fila->id);
                app(Auditoria::class)->registrar('flujo', 'registrar_inspeccion', $fila->id, null, ['articulos' => count($lineas), 'coordinador_id' => $coordinador->id, 'proceso_id' => $proceso->id]);

                if ($directa && $lineas->isNotEmpty()) {
                    app(ConsolidacionInspecciones::class)->generar($usuario, $coordinador, new Registros([$fila]),
                        'Inspección #'.$fila->id.' · '.Str::limit($colaborador->nombre, 130, ''),
                        $datos['fecha'], $datos['fecha'], directa: true);
                }

                return $fila;
            }, 3);
        } catch (\Throwable $e) {
            foreach ([...$archivos, ...$porProducto] as $archivo) {
                DocumentoPrivado::descartar($archivo['ruta']);
            }
            throw $e;
        }

        $respuesta = match ($datos['destino'] ?? null) {
            'continuar' => redirect()->route('flujo.inspecciones.create', ['fecha' => $datos['fecha'], 'region' => $datos['region_id'], 'proceso' => $datos['proceso_id'], 'continuar' => 1]),
            'finalizar' => redirect()->route('flujo.inspecciones.index'),
            default => redirect()->route('flujo.inspecciones.show', $inspeccion),
        };

        return $respuesta->with('success', 'Inspección registrada.');
    }

    private function lineas(array $cantidades): \Illuminate\Support\Collection
    {
        $solicitadas = collect($cantidades)->filter(fn ($cantidad) => (int) $cantidad > 0);
        $catalogo = $this->catalogo()->whereIn('id', $solicitadas->keys())->lockForUpdate()->get()->keyBy('id');

        app(\App\Services\VigenciaOperativa::class)->productos($catalogo->pluck('producto_codigo')->all(), 'cantidades');

        return $solicitadas->map(function ($cantidad, $id) use ($catalogo) {
            $articulo = $catalogo->get($id);
            if (!$articulo) {
                throw ValidationException::withMessages(['cantidades.'.$id => 'El artículo ya no está disponible.']);
            }

            return ['producto_codigo' => $articulo->producto_codigo, 'etiqueta' => $articulo->etiqueta, 'cantidad' => (int) $cantidad];
        });
    }

    private function catalogo(): \Illuminate\Database\Query\Builder
    {
        return DB::table('inspeccion_articulos')->where('activo', true)
            ->whereIn('producto_codigo', \App\Models\Producto::activos()->select('codigo'));
    }

    private function fotosDeProductos(\Illuminate\Support\Collection $lineas, array $fotos): array
    {
        $resultado = [];
        foreach ($fotos as $id => $archivo) {
            $linea = $lineas->get($id);
            if (!$linea) {
                throw ValidationException::withMessages(['fotos_producto.'.$id => 'Selecciona la cantidad del producto de esta fotografía.']);
            }
            $resultado[] = array_replace($archivo, ['producto_codigo' => $linea['producto_codigo']]);
        }

        return $resultado;
    }

    public function edit(Request $request, int $inspeccion)
    {
        $fila = $this->capturaEditable($request->user(), $inspeccion);
        $catalogo = $this->catalogo()->orderBy('orden')->get();
        $cantidades = $fila->lineas->pluck('cantidad', 'producto_codigo');
        $costos = $this->evidencia->costos($catalogo->pluck('producto_codigo'));

        return view('flujo.inspeccion-editar', compact('fila', 'catalogo', 'cantidades', 'costos'));
    }

    public function update(Request $request, int $inspeccion, ConsolidacionInspecciones $consolidacion)
    {
        $this->capturaEditable($request->user(), $inspeccion);
        $datos = $request->validate([
            'version' => ['required', 'integer'],
            'cantidades' => ['required', 'array', 'max:1000'], 'cantidades.*' => ['nullable', 'integer', 'min:0'],
            'observaciones' => ['nullable', 'string', 'max:4000'],
            'fotos_producto' => ['nullable', 'array', 'max:30'], 'fotos_producto.*' => EvidenciaRequerimiento::IMAGEN,
        ]);
        $fotos = [];
        try {
            foreach ($request->file('fotos_producto', []) as $id => $archivo) {
                $fotos[$id] = $this->evidencia->guardar($archivo, $request->user());
            }
            DB::transaction(function () use ($request, $inspeccion, $datos, $consolidacion, $fotos) {
                $fila = $this->capturaEditable($request->user(), $inspeccion, true);
                $requerimiento = $fila->consolidados()->lockForUpdate()->sole();
                if ($requerimiento->estado !== 'enviado' || $requerimiento->eventos()->max('id') != $datos['version']) {
                    throw ValidationException::withMessages(['version' => 'La inspección cambió o ya está en revisión. Abre su versión actual.']);
                }
                $lineas = $this->lineas($datos['cantidades']);
                $catalogo = $this->catalogo()->pluck('producto_codigo');
                $anteriores = $fila->lineas()->get();
                $inactivas = $anteriores->whereNotIn('producto_codigo', $catalogo)->map->only(['producto_codigo', 'etiqueta', 'cantidad']);
                if ($lineas->isEmpty() && $inactivas->isEmpty()) {
                    throw ValidationException::withMessages(['cantidades' => 'Indica al menos un producto solicitado.']);
                }
                $this->evidencia->validarCaptura($lineas, $fotos, $fila->fotos);
                $cargadas = $this->fotosDeProductos($lineas, $fotos);
                $antes = ['productos' => $anteriores->pluck('cantidad', 'producto_codigo')->all(), 'observaciones' => $fila->observaciones];
                $fila->lineas()->delete();
                $nuevas = $lineas->values()->concat($inactivas);
                $fila->lineas()->createMany($nuevas->all());
                $fila->fotos()->createMany($cargadas);
                $fila->update(['observaciones' => $datos['observaciones'] ?? null]);
                foreach ($requerimiento->participantes as $participante) {
                    $participante->necesidades()->delete();
                }
                $requerimiento->participantes()->delete();
                $requerimiento->lineas()->delete();
                $requerimiento->detalle_individual = false;
                app(\App\Services\DetalleConsolidado::class)->inicializar($requerimiento);
                $requerimiento->save();
                $despues = ['productos' => $nuevas->pluck('cantidad', 'producto_codigo')->all(), 'observaciones' => $fila->observaciones];
                app(Auditoria::class)->registrar('flujo', 'modificar_inspeccion', $fila->id, $antes, $despues);
                $consolidacion->evento($requerimiento, $request->user(), 'actualizar_inspeccion', null, ['inspeccion' => $fila->id]);
            }, 3);
        } catch (\Throwable $error) {
            foreach ($fotos as $foto) {
                DocumentoPrivado::descartar($foto['ruta']);
            }
            throw $error;
        }

        return redirect()->route('flujo.inspecciones.show', $inspeccion)->with('success', 'Inspección actualizada.');
    }

    private function capturaEditable(User $usuario, int $inspeccion, bool $bloquear = false): Inspeccion
    {
        $consulta = $this->acceso->inspecciones($usuario, 'capturar')->where('supervisor_id', $usuario->id)
            ->whereHas('consolidados', fn ($q) => $q->where('captura_directa', true)->where('estado', 'enviado'));

        return ($bloquear ? $consulta->lockForUpdate() : $consulta)->with('consolidados', 'lineas', 'fotos')->findOrFail($inspeccion);
    }

    public function show(Request $request, int $inspeccion)
    {
        $inspeccion = $this->acceso->inspecciones($request->user())->with('supervisor', 'region', 'colaborador', 'lineas', 'fotos.responsable', 'coordinador', 'consolidados.coordinador')->findOrFail($inspeccion);

        $puedeEditar = (int) $inspeccion->supervisor_id === (int) $request->user()->id
            && $this->acceso->puede($request->user(), 'capturar')
            && $inspeccion->consolidados->contains(fn ($fila) => $fila->captura_directa && $fila->estado === 'enviado');

        return view('flujo.inspeccion', compact('inspeccion', 'puedeEditar'));
    }

    public function foto(Request $request, int $inspeccion, int $foto)
    {
        $this->acceso->autorizar($request->user(), 'fotografias');
        $archivo = $this->acceso->inspecciones($request->user())->findOrFail($inspeccion)->fotos()->findOrFail($foto);

        return DocumentoPrivado::responder($archivo->ruta, $archivo->nombre);
    }
}
