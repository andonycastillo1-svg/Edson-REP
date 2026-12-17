<?php

namespace App\Http\Controllers\Flujo;

use App\Http\Controllers\Controller;
use App\Services\ExportacionesOperativas;
use App\Models\Region;
use App\Models\Colaborador;
use App\Models\Consolidado;
use App\Models\Producto;
use App\Models\User;
use App\Services\ConsolidacionInspecciones;
use App\Services\DetalleConsolidado;
use App\Services\FlujoAcceso;
use App\Services\EvidenciaRequerimiento;
use App\Services\DocumentoPrivado;
use App\Models\FotoInspeccion;
use App\Sistema\Permisos;
use App\Services\PlanCompras;
use App\Services\RegionesCoordinacion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ConsolidadoController extends Controller
{
    private const TRANSICIONES = [
        'enviar' => ['enviar_consolidados', ['borrador', 'correccion'], 'enviado'],
        'revisar' => ['revisar', ['enviado'], 'revision'],
        'preparar_detalle' => ['revisar', ['enviado', 'revision'], 'revision'],
        'ajustar' => ['ajustar', ['enviado', 'revision'], 'revision'],
        'aprobar' => ['aprobar', ['enviado', 'revision'], 'aprobado'],
        'devolver' => ['aprobar', ['enviado', 'revision'], 'correccion'],
        'retirar' => ['enviar_consolidados', ['enviado', 'revision'], 'correccion'],
        'reabrir' => ['reabrir', ['aprobado'], 'correccion'],
        'reasignar' => ['configurar', ['enviado', 'revision', 'correccion'], 'enviado'],
        'cerrar' => ['cerrar_compras', ['aprobado'], 'cerrado'],
    ];

    public function __construct(
        private FlujoAcceso $acceso,
        private ConsolidacionInspecciones $consolidacion,
        private PlanCompras $plan,
        private RegionesCoordinacion $regiones,
        private DetalleConsolidado $detalle,
    ) {}

    public function index(Request $request)
    {
        $filtro = $request->validate(['estado' => ['nullable', 'in:borrador,pendientes,correccion,aprobado,cerrado']])['estado'] ?? null;
        $consulta = $this->acceso->consolidados($request->user(), $request->boolean('xlsx') ? 'exportar_consolidados' : 'consolidados')->with('coordinador')->latest('id');
        $consulta->buscar($request->validate(['q' => ['nullable', 'string', 'max:150']])['q'] ?? null);
        if ($filtro !== null) {
            $consulta->whereIn('estado', $filtro === 'pendientes' ? ['enviado', 'revision'] : [$filtro]);
        }
        if ($request->boolean('xlsx')) {
            $id = $request->validate(['consolidado_id' => ['nullable', 'integer']])['consolidado_id'] ?? null;
            if ($id !== null) {
                $consulta->whereKey($id)->firstOrFail();
            }

            return app(ExportacionesOperativas::class)->consolidados($consulta);
        }
        $consolidados = $consulta->paginate(30)->withQueryString();

        return view('flujo.consolidados', compact('consolidados'));
    }

    public function store(Request $request)
    {
        $usuario = $request->user();
        $this->acceso->autorizar($usuario, 'crear_consolidados');
        $this->acceso->autorizar($usuario, 'enviar_consolidados');
        $datos = $request->validate([
            'nombre' => ['required', 'string', 'max:160'], 'desde' => ['required', 'date_format:Y-m-d'],
            'hasta' => ['required', 'date_format:Y-m-d', 'after_or_equal:desde'],
            'coordinador_id' => ['nullable', 'integer', 'exists:users,id'],
            'inspecciones' => ['required', 'array', 'min:1', 'max:200'], 'inspecciones.*' => ['required', 'integer', 'distinct'],
        ]);

        $consolidado = DB::transaction(function () use ($usuario, $datos) {
            abort_unless($this->acceso->inspecciones($usuario)->whereKey($datos['inspecciones'])->count() === count($datos['inspecciones']), 403);
            $inspecciones = $this->consolidacion->bloquearDisponibles($datos['inspecciones']);
            if ($inspecciones->contains(fn ($fila) => $fila->fecha->toDateString() < $datos['desde'] || $fila->fecha->toDateString() > $datos['hasta'])) {
                throw ValidationException::withMessages(['inspecciones' => 'Selecciona inspecciones dentro del período indicado.']);
            }
            $opciones = $this->regiones->porInspeccion($inspecciones, bloquear: true);
            $sinResponsable = $inspecciones->filter(fn ($i) => $opciones[$i->id]->isEmpty())->pluck('region_id')->unique();
            if ($sinResponsable->isNotEmpty()) {
                $nombres = Region::whereKey($sinResponsable->all())->pluck('nombre')->implode(', ');
                throw ValidationException::withMessages(['inspecciones' => 'Configura la coordinación para '.$nombres.'.']);
            }
            $responsables = $inspecciones->filter(fn ($i) => $opciones[$i->id]->contains('id', $i->coordinador_id))
                ->pluck('coordinador_id')->unique();
            if ($responsables->count() > 1 || ($responsables->isNotEmpty() && isset($datos['coordinador_id'])
                && (int) $datos['coordinador_id'] !== (int) $responsables->first())) {
                throw ValidationException::withMessages(['inspecciones' => 'Separa las inspecciones por coordinador asignado.']);
            }
            $coordinador = $this->elegirResponsable(
                $this->regiones->paraConsolidado($inspecciones, collect(), bloquear: true),
                $responsables->first() ?? $datos['coordinador_id'] ?? null
            );
            return $this->consolidacion->generar($usuario, $coordinador, $inspecciones, $datos['nombre'], $datos['desde'], $datos['hasta']);
        }, 3);

        return redirect()->route('flujo.consolidados.show', $consolidado)->with('success', 'Consolidado enviado a coordinación.');
    }

    private function elegirResponsable(\Illuminate\Support\Collection $candidatos, ?int $eleccion): User
    {
        if ($candidatos->isEmpty()) {
            throw ValidationException::withMessages(['inspecciones' => 'Configura un coordinador activo común o separa las inspecciones por responsable.']);
        }
        $responsable = $eleccion !== null ? $candidatos->firstWhere('id', $eleccion) : ($candidatos->count() === 1 ? $candidatos->sole() : null);
        if (!$responsable) {
            throw ValidationException::withMessages(['coordinador_id' => 'Selecciona un coordinador autorizado para todos los registros del consolidado.']);
        }

        return $responsable;
    }

    public function show(Request $request, int $consolidado)
    {
        $usuario = $request->user();
        $consolidado = $this->acceso->consolidados($usuario)->with(['corte', 'coordinador', 'aprobador', 'inspecciones.supervisor',
            'inspecciones.colaborador', 'inspecciones.region', 'inspecciones.lineas', 'inspecciones.fotos.responsable', 'participantes.colaborador', 'participantes.region',
            'participantes.necesidades' => fn ($q) => $q->with('producto', 'fotos.responsable')->withCount('asignaciones'),
            'lineas.producto', 'eventos.user'])->findOrFail($consolidado);
        if ($consolidado->captura_directa && $consolidado->estado === 'aprobado' && $this->acceso->puede($usuario, 'compras')
            && !$consolidado->eventos->contains('accion', 'recibir_central')) {
            DB::transaction(function () use ($usuario, $consolidado) {
                $fila = $this->acceso->consolidados($usuario)->lockForUpdate()->findOrFail($consolidado->id);
                if ($fila->estado === 'aprobado' && !$fila->eventos()->where('accion', 'recibir_central')->exists()) {
                    $this->consolidacion->evento($fila, $usuario, 'recibir_central', null,
                        ['estado' => ['antes' => 'aprobado', 'nuevo' => 'aprobado']]);
                }
            }, 3);
            $consolidado->load('eventos.user');
        }
        $acciones = collect(self::TRANSICIONES)->filter(fn ($regla) => in_array($consolidado->estado, $regla[1], true)
            && $this->acceso->puede($usuario, $regla[0])
            && $this->acceso->consolidados($usuario, $regla[0])->whereKey($consolidado->id)->exists())->keys()->diff(['revisar', 'devolver']);
        $puedeAgregar = $acciones->contains('ajustar');
        $puedeAgregar = $puedeAgregar && $this->acceso->puede($usuario, 'agregar_colaboradores')
            && $this->acceso->consolidados($usuario, 'agregar_colaboradores')->whereKey($consolidado->id)->exists();
        $candidatos = collect();
        if ($acciones->contains('reasignar') || ($acciones->contains('enviar') && $consolidado->estado === 'borrador')) {
            $candidatos = $this->regiones->paraConsolidado($consolidado->inspecciones, $consolidado->participantes->pluck('region_id'),
                conservarResponsable: !$acciones->contains('reasignar'));
        }
        $editar = $acciones->contains('ajustar');
        $productos = $editar ? Producto::activos()->orderBy('nombre')->get(['codigo', 'nombre']) : collect();
        $vista = $request->query('vista') === 'resumen' ? 'resumen' : 'colaborador';
        $puedeCompras = $this->acceso->puede($usuario, 'compras');
        $constancias = $puedeCompras ? $consolidado->constancias : collect();
        $seguimiento = $puedeCompras && in_array($consolidado->estado, ['aprobado', 'cerrado'], true);
        $facturas = $seguimiento ? $this->plan->facturas(collect([$consolidado]))->get($consolidado->id, collect()) : collect();
        $facturasPorProducto = $seguimiento ? DB::table('compra_detalle_consolidado as d')
            ->join('consolidado_lineas as l', 'l.id', '=', 'd.consolidado_linea_id')
            ->join('compra_detalles as cd', 'cd.id', '=', 'd.compra_detalle_id')
            ->join('compras as c', 'c.id', '=', 'cd.compra_id')->where('l.consolidado_id', $consolidado->id)
            ->orderBy('c.fecha_compra')->orderBy('c.id')
            ->get(['l.producto_codigo', 'c.id', 'c.no_factura', 'c.no_pedido', 'd.cantidad'])->groupBy('producto_codigo') : collect();

        $puedeCerrarCompra = $acciones->contains('cerrar') && $this->plan->puedeCerrar($consolidado);

        $evidenciaPendiente = $consolidado->captura_directa && config('flujo.evidencia_por_costo') && $acciones->contains('aprobar')
            ? app(EvidenciaRequerimiento::class)->faltantes($consolidado) : ['costos' => [], 'fotos' => []];

        return view('flujo.consolidado', compact('consolidado', 'acciones', 'productos', 'vista', 'editar', 'facturas',
            'facturasPorProducto', 'constancias', 'seguimiento', 'puedeCerrarCompra', 'puedeAgregar', 'candidatos', 'evidenciaPendiente'));
    }

    public function colaboradores(Request $request, int $consolidado)
    {
        $usuario = $request->user();
        $fila = $this->acceso->consolidados($usuario, 'agregar_colaboradores')->findOrFail($consolidado);
        abort_unless(in_array($fila->estado, ['enviado', 'revision'], true), 404);
        $q = $request->validate(['q' => ['nullable', 'string', 'max:100']])['q'] ?? '';

        return response()->json(Colaborador::with('region')->whereIn('region_id', $this->acceso->regionesRevision($usuario, $fila, 'agregar_colaboradores'))
            ->where('estado', 'Activo')->where(fn ($consulta) => $consulta->where('nombre', 'like', '%'.$q.'%')->orWhere('codigo', 'like', '%'.$q.'%'))
            ->orderBy('nombre')->limit(20)->get(['codigo', 'nombre', 'region_id'])
            ->map(fn ($persona) => ['codigo' => $persona->codigo, 'nombre' => $persona->nombre, 'region' => $persona->region->nombre]))
            ->header('Cache-Control', 'private, no-store');
    }

    public function foto(Request $request, int $consolidado, int $foto)
    {
        $this->acceso->autorizar($request->user(), 'fotografias');
        $fila = $this->acceso->consolidados($request->user())->findOrFail($consolidado);
        $archivo = FotoInspeccion::whereKey($foto)->where(fn ($q) => $q
            ->whereIn('inspeccion_id', $fila->inspecciones()->select('inspecciones.id'))
            ->orWhereHas('necesidad.participante', fn ($p) => $p->where('consolidado_id', $fila->id)))->firstOrFail();

        return DocumentoPrivado::responder($archivo->ruta, $archivo->nombre);
    }

    public function transicion(Request $request, int $consolidado, string $accion, EvidenciaRequerimiento $evidencia)
    {
        abort_if($accion === 'corregir', 403);
        [$permiso, $estados, $destino] = self::TRANSICIONES[$accion] ?? abort(404);
        $usuario = $request->user();
        $this->acceso->autorizar($usuario, $permiso);
        $cantidadEntera = ['integer', 'min:0', Rule::anyOf(['integer:strict', 'string'])];
        $datos = $request->validate([
            'nota' => [in_array($accion, ['devolver', 'retirar', 'reabrir', 'reasignar', 'ajustar'], true) ? 'required' : 'nullable', 'string', 'max:4000'],
            'coordinador_id' => ['nullable', 'integer', 'exists:users,id'],
            'participante_id' => ['nullable', 'integer'],
            'colaborador_codigo' => ['nullable', 'string', 'max:255'],
            'cantidades' => ['nullable', 'array', 'max:1000'],
            'cantidades.*' => ['required', ...$cantidadEntera],
            'producto_codigo' => ['nullable', 'string', Rule::exists('productos', 'codigo')->where('activo', true), 'required_with:cantidad_nueva'],
            'cantidad_nueva' => ['nullable', 'required_with:producto_codigo', ...$cantidadEntera],
            'version' => ['required', 'integer', 'min:1'],
            'fotos_ajuste' => ['nullable', 'array', 'max:30', Rule::prohibitedIf($accion !== 'ajustar')],
            'fotos_ajuste.*' => EvidenciaRequerimiento::IMAGEN,
            'excepcion_costo' => ['nullable', 'string', 'max:1000'],
        ]);

        $archivos = [];
        try {
            if ($request->hasFile('fotos_ajuste')) {
                $origen = $this->acceso->consolidados($usuario, $permiso)->findOrFail($consolidado);
                abort_unless($origen->captura_directa && config('flujo.evidencia_por_costo'), 422);
                foreach ($request->file('fotos_ajuste') as $id => $foto) {
                    $archivos[$id] = $evidencia->guardar($foto, $usuario);
                }
            }
            DB::transaction(function () use ($usuario, $consolidado, $accion, $permiso, $estados, $destino, $datos, $evidencia, $archivos) {
                $fila = $this->acceso->consolidados($usuario, $permiso)->whereKey($consolidado)->lockForUpdate()->firstOrFail();
                $version = (int) $fila->eventos()->max('id');
                if (!in_array($fila->estado, $estados, true) || (int) $datos['version'] !== $version) {
                    throw ValidationException::withMessages(['estado' => 'El consolidado cambió. Abre el detalle y revisa la versión vigente.']);
                }
                if ($accion === 'reabrir' && ($fila->corte_id && $fila->captura_directa || $fila->constancias()->exists() ||
                    DB::table('compra_consolidado')->where('consolidado_id', $fila->id)->exists() ||
                    $fila->participantes()->whereHas('necesidades.asignaciones')->exists())) {
                    throw ValidationException::withMessages(['estado' => 'Una constancia, compra o asignación vinculada conserva esta aprobación.']);
                }
                if ($accion === 'cerrar' && !$this->plan->puedeCerrar($fila, bloquear: true)) {
                    throw ValidationException::withMessages(['estado' => 'Completa la cobertura y concilia las facturas antes de cerrar compras. Si usarás existencias de central, guárdalas en el plan.']);
                }
                $cambios = ['estado' => ['antes' => $fila->estado, 'nuevo' => $destino ?? $fila->estado]];
                if (in_array($accion, ['enviar', 'revisar', 'preparar_detalle', 'ajustar', 'aprobar', 'devolver', 'reasignar'], true)) {
                    $inspecciones = $fila->inspecciones()->get(['inspecciones.id', 'inspecciones.region_id', 'inspecciones.proceso_id', 'inspecciones.coordinador_id']);
                    $candidatos = $this->regiones->paraConsolidado($inspecciones, $fila->participantes()->pluck('region_id'),
                        bloquear: true, conservarResponsable: $accion !== 'reasignar', titular: $fila->coordinador_id);
                    $puedeCambiar = $accion === 'reasignar' || ($accion === 'enviar' && $fila->estado === 'borrador');
                    $eleccion = $puedeCambiar ? ($datos['coordinador_id'] ?? null) : (int) $fila->coordinador_id;
                    try {
                        $elegido = $this->elegirResponsable($candidatos, $eleccion);
                    } catch (ValidationException $e) {
                        if (!$puedeCambiar) {
                            throw ValidationException::withMessages(['estado' => 'La responsabilidad regional cambió. Administración debe reasignar el consolidado.']);
                        }
                        throw $e;
                    }
                    if ((int) $elegido->id !== (int) $fila->coordinador_id) {
                        $cambios['coordinador'] = ['antes' => $fila->coordinador_id, 'nuevo' => $elegido->id];
                        $fila->coordinador_id = $elegido->id;
                    } elseif ($accion === 'reasignar') {
                        throw ValidationException::withMessages(['estado' => 'El consolidado ya tiene el responsable regional vigente.']);
                    }
                    if (in_array($permiso, ['revisar', 'ajustar', 'aprobar'], true)) {
                        $regiones = $this->acceso->regionesRevision($usuario, $fila, $permiso);
                    }
                    if (in_array($accion, ['ajustar', 'aprobar', 'preparar_detalle'], true)) {
                        $this->detalle->inicializar($fila);
                    }
                    if ($accion === 'ajustar') {
                        if (empty($datos['participante_id']) && blank($datos['colaborador_codigo'] ?? null)) {
                            throw ValidationException::withMessages(['colaborador_codigo' => 'Selecciona un colaborador para registrar el ajuste.']);
                        }
                        if (empty($datos['participante_id'])) {
                            $this->acceso->consolidados($usuario, 'agregar_colaboradores')->whereKey($fila->id)->firstOrFail();
                            $regiones = array_intersect($regiones, $this->acceso->regionesRevision($usuario, $fila, 'agregar_colaboradores'));
                        }
                        $cambios['productos'] = $this->detalle->ajustar($fila, $usuario, $datos, collect($regiones));
                        if ($fila->captura_directa && config('flujo.evidencia_por_costo')) {
                            $this->registrarFotosAjuste($fila, $datos, $archivos);
                            $modificados = collect($cambios['productos'])->filter(fn ($cambio) => ($cambio['nuevo'] ?? 0) > 0)
                                ->map(fn ($cambio) => $cambio['colaborador'].' · '.$cambio['producto']);
                            $faltan = $modificados->intersect($evidencia->faltantes($fila)['fotos']);
                            if ($faltan->isNotEmpty()) {
                                throw ValidationException::withMessages(['fotos_ajuste' => 'Adjunta una foto del artículo actual para '.$faltan->implode(', ').'.']);
                            }
                        }
                    } elseif (filled($datos['cantidades'] ?? null) || filled($datos['producto_codigo'] ?? null)) {
                        throw ValidationException::withMessages(['cantidades' => 'Guarda los ajustes por colaborador antes de cambiar el estado.']);
                    }
                }
                if ($destino !== null) {
                    $fila->estado = $destino;
                }
                if ($accion === 'aprobar') {
                    if ($fila->captura_directa && config('flujo.evidencia_por_costo')) {
                        $faltantes = $evidencia->faltantes($fila);
                        if ($faltantes['fotos'] !== []) {
                            throw ValidationException::withMessages(['fotos_ajuste' => 'Faltan fotografías de '.implode(', ', $faltantes['fotos']).'.']);
                        }
                        if ($faltantes['costos'] !== []) {
                            if (!app(Permisos::class)->permite($usuario, 'flujo.evidencia_excepcion') || blank($datos['excepcion_costo'] ?? null)) {
                                throw ValidationException::withMessages(['excepcion_costo' => 'Acredita el costo mediante la factura o solicita una excepción documentada para '.implode(', ', $faltantes['costos']).'.']);
                            }
                            $cambios['excepcion_costo'] = ['productos' => $faltantes['costos'], 'motivo' => $datos['excepcion_costo']];
                        }
                    }
                    $fila->aprobado_por = $usuario->id;
                    $fila->aprobado_en = now();
                } elseif ($accion === 'reabrir') {
                    $fila->aprobado_por = null;
                    $fila->aprobado_en = null;
                    $fila->plan_compra = null;
                }
                $fila->save();
                $this->consolidacion->evento($fila, $usuario, $accion, $datos['nota'] ?? null, $cambios);
            }, 3);
        } catch (\Throwable $error) {
            foreach ($archivos as $archivo) {
                DocumentoPrivado::descartar($archivo['ruta']);
            }
            throw $error;
        }

        return back()->with('success', $accion === 'cerrar' ? 'Compras cerradas. Las entregas se registran por separado.' : 'Consolidado actualizado.');
    }
    private function registrarFotosAjuste(Consolidado $consolidado, array $datos, array $archivos): void
    {
        if ($archivos === []) {
            return;
        }
        $personas = $consolidado->participantes();
        $persona = isset($datos['participante_id']) ? $personas->findOrFail($datos['participante_id'])
            : $personas->where('colaborador_codigo', $datos['colaborador_codigo'])->firstOrFail();
        foreach ($archivos as $id => $archivo) {
            $consulta = $persona->necesidades()->where('cantidad', '>', 0);
            $necesidad = $id === 'nuevo' ? $consulta->where('producto_codigo', $datos['producto_codigo'] ?? null)->first()
                : $consulta->find($id);
            if (!$necesidad) {
                throw ValidationException::withMessages(['fotos_ajuste' => 'Vincula la fotografía a un producto solicitado de este colaborador.']);
            }
            $necesidad->fotos()->create(array_replace($archivo, ['producto_codigo' => $necesidad->producto_codigo]));
        }
    }
}
