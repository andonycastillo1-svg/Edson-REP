<?php

namespace App\Http\Controllers\Admin;

use App\Sistema\ValoresCampos;
use App\Exports\ColaboradoresFichaExport;
use App\Http\Controllers\Controller;
use App\Services\ExportacionesOperativas;
use App\Sistema\ConsultaCampos;
use App\Sistema\Presentacion;
use App\Models\AlertaReemplazo;
use App\Models\AsignacionInventario;
use App\Models\Bodega;
use App\Models\Colaborador;
use App\Models\IncidenciaInventario;
use App\Services\AsignacionVidaUtilService;
use App\Services\AccesoCustodia;
use App\Services\DevolverCustodiaCompleta;
use App\Sistema\Permisos;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Schema;
use Maatwebsite\Excel\Facades\Excel;

class ColaboradorController extends Controller
{
    public function index(Request $request)
    {
        $consulta = Colaborador::query();
        $campos = app(ConsultaCampos::class);
        $campos->buscar($consulta, $request->validate(['q' => ['nullable', 'string', 'max:190']])['q'] ?? null, ['codigo', 'nombre', 'puesto']);
        $campos->filtrar($consulta, $request, 'colaboradores');

        if ($request->boolean('xlsx')) {
            $exportar = app(ExportacionesOperativas::class);
            $exportar->autorizar($request, 'colaboradores');

            return $exportar->colaboradores($consulta->when(
                $estado = $request->validate(['estado' => ['nullable', 'in:Activo,Inactivo']])['estado'] ?? null,
                fn ($q) => $q->where('estado', $estado)
            ));
        }
        $activos = (clone $consulta)->where('estado', 'Activo')->orderBy('nombre')->orderBy('codigo')
            ->paginate(10, pageName: 'page')->withQueryString()->appends(['tab' => 'activos']);
        $inactivos = (clone $consulta)->where('estado', 'Inactivo')->orderBy('nombre')->orderBy('codigo')
            ->paginate(10, pageName: 'inactivos')->withQueryString()->appends(['tab' => 'inactivos']);
        $codigos = $activos->pluck('codigo')->merge($inactivos->pluck('codigo'));
        $tablaCampos = app(Presentacion::class)->operativa('colaboradores', $request->user(), $codigos);

        return view('admin.colaboradores.index', compact('activos', 'inactivos', 'tablaCampos'));
    }

    public function create()
    {
        return view('admin.colaboradores.create', ['regiones' => \App\Models\Region::where('activa', true)->orderBy('nombre')->get()]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'codigo' => ['required', 'string', 'max:20', 'unique:colaboradores,codigo'],
            'nombre' => ['required', 'max:100'],
            'puesto' => ['required', 'max:80'],
            'region_id' => ['nullable', 'integer', Rule::exists('regiones', 'id')->where('activa', true)],
            'estado' => ['required', 'in:Activo,Inactivo'],
        ]);

        $campos = app(ValoresCampos::class);
        $valores = $campos->preparar($request, 'colaboradores', true);
        DB::transaction(function () use ($data, $campos, $valores) {
            if (isset($data['region_id'])) {
                app(\App\Services\VigenciaOperativa::class)->regiones([$data['region_id']]);
            }
            $campos->verificarClaveDisponible('colaboradores', $data['codigo']);
            $colaborador = Colaborador::create($data);
            $campos->guardar('colaboradores', $colaborador->codigo, $valores);
        });

        return redirect()
            ->route($this->colaboradoresRoutePrefix().'.colaboradores.index')
            ->with('success', 'Colaborador creado correctamente.');
    }

    public function edit(Colaborador $colaborador)
    {
        $regiones = \App\Models\Region::where('activa', true)->orWhere('id', $colaborador->region_id)->orderBy('nombre')->get();

        return view('admin.colaboradores.edit', compact('colaborador', 'regiones'));
    }

    public function update(Request $request, Colaborador $colaborador)
    {
        $data = $request->validate([
            'codigo' => ['required', 'string', 'max:20', 'unique:colaboradores,codigo,'.$colaborador->codigo.',codigo'],
            'nombre' => ['required', 'max:100'],
            'puesto' => ['required', 'max:80'],
            'region_id' => ['nullable', 'integer', Rule::exists('regiones', 'id')->where(fn ($q) => $q
                ->where(fn ($region) => $region->where('activa', true)->orWhere('id', $colaborador->region_id)))],
            'estado' => ['required', 'in:Activo,Inactivo'],
        ]);

        $campos = app(ValoresCampos::class);
        DB::transaction(function () use ($request, $data, $campos, $colaborador) {
            $colaborador = Colaborador::whereKey($colaborador->codigo)->lockForUpdate()->firstOrFail();
            if (isset($data['region_id']) && (int) $data['region_id'] !== (int) $colaborador->region_id) {
                app(\App\Services\VigenciaOperativa::class)->regiones([$data['region_id']]);
            }
            $anterior = $colaborador->codigo;
            $valores = $campos->preparar($request, 'colaboradores', false, $anterior);
            if ($anterior !== $data['codigo']) {
                $campos->verificarClaveDisponible('colaboradores', $data['codigo']);
            }
            $colaborador->update($data);
            $campos->trasladarClave('colaboradores', $anterior, $colaborador->codigo);
            $campos->guardar('colaboradores', $colaborador->codigo, $valores);
        });

        return redirect()
            ->route($this->colaboradoresRoutePrefix().'.colaboradores.index')
            ->with('success', 'Colaborador actualizado correctamente.');
    }

    public function detalle(Colaborador $colaborador)
    {
        $ficha = $this->generarFichaColaborador($colaborador);

        return response()->json([
            'colaborador' => $ficha['colaborador'],

            'asignaciones' => $ficha['asignaciones'],
            'total_inventario' => $ficha['total_inventario'],
            'unidades_sin_costo' => $ficha['unidades_sin_costo'],

            'vehiculo_asignado' => $ficha['vehiculo_asignado'],
            'productos_vehiculo' => $ficha['productos_vehiculo'],
            'total_productos_vehiculo' => $ficha['total_productos_vehiculo'],

            'total_general' => $ficha['total_general'],

            'incidencias' => $ficha['incidencias'],
        ]);
    }

    public function expediente(Request $request, Colaborador $colaborador)
    {
        $datos = $request->validate(['seccion' => ['nullable', Rule::in(['resumen', 'productos', 'historial', 'incidencias', 'vehiculo'])]]);
        $seccion = $datos['seccion'] ?? 'resumen';
        abort_if($seccion === 'vehiculo' && !config('modulos.vehiculos'), 404);
        $ruta = $this->colaboradoresRoutePrefix().'.colaboradores';
        $ficha = $this->generarFichaColaborador($colaborador, $seccion);
        $acceso = app(\App\Services\AccesoInventarioOperativo::class);
        $puedeHistorial = $ficha['puede_historial'] || $acceso->tiene($request->user(), 'asignaciones.devolver');
        abort_if($seccion === 'historial' && !$puedeHistorial, 403);
        $devoluciones = app(DevolverCustodiaCompleta::class);
        $puedeDevolver = $devoluciones->puedeRegistrar($request->user(), $colaborador);
        $hojasDevolucion = $seccion === 'historial' ? $devoluciones->hojas($request->user(), $colaborador) : null;

        return view('admin.colaboradores.expediente', compact('colaborador', 'seccion', 'ficha', 'ruta',
            'puedeHistorial', 'puedeDevolver', 'hojasDevolucion'));
    }

    public function fichaTecnica(Request $request, Colaborador $colaborador)
    {
        $ficha = $this->generarFichaColaborador($colaborador, incluirVehiculos: false);
        $filename = 'ficha_colaborador_'.$colaborador->codigo.'_'.now()->format('Y-m-d_Hi').'.xlsx';

        return Excel::download(
            new ColaboradoresFichaExport(
                [$ficha],
                $request->user()->name,
                ['Colaborador' => $colaborador->codigo.' - '.$colaborador->nombre]
            ),
            $filename
        );
    }

    public function fichasTecnicasMasivas(Request $request)
    {
        $data = $request->validate([
            'codigos' => ['required', 'array', 'min:1'],
            'codigos.*' => ['required', 'exists:colaboradores,codigo'],
        ], [
            'codigos.required' => 'Debe seleccionar al menos un colaborador.',
            'codigos.min' => 'Debe seleccionar al menos un colaborador.',
        ]);

        $colaboradores = Colaborador::whereIn('codigo', $data['codigos'])
            ->orderBy('nombre')
            ->get();

        if ($colaboradores->isEmpty()) {
            return redirect()
                ->back()
                ->with('error', 'No se encontraron colaboradores para descargar.');
        }

        $fichas = $colaboradores
            ->map(fn (Colaborador $colaborador) => $this->generarFichaColaborador($colaborador, incluirVehiculos: false))
            ->all();
        $filename = 'fichas_colaboradores_seleccionados_'.now()->format('Y-m-d_Hi').'.xlsx';

        return Excel::download(
            new ColaboradoresFichaExport(
                $fichas,
                $request->user()->name,
                ['Colaboradores seleccionados' => $colaboradores->count()]
            ),
            $filename
        );
    }

    private function generarFichaColaborador(Colaborador $colaborador, ?string $seccion = null, bool $incluirVehiculos = true): array
    {
        $usuario = auth()->user();
        $permisos = app(Permisos::class);
        $mostrarVehiculos = $incluirVehiculos && config('modulos.vehiculos');
        $puedeRevisar = $permisos->ruta($usuario, 'rrhh.alertas.show');
        $puedeConsultarInventario = $permisos->ruta($usuario, 'admin.asignaciones.index');
        $puedeHistorial = $puedeConsultarInventario || $puedeRevisar;
        $puedeAbrirArchivos = $permisos->ruta($usuario, 'admin.asignaciones.ver_pdf_firmado');
        $consulta = AsignacionInventario::where('colaborador_codigo', $colaborador->codigo)->latest('id');
        if (!$puedeHistorial || $seccion === 'productos') {
            $consulta->custodiaAbierta();
        }
        $paginador = null;
        $totalInventario = 0;
        $sinCosto = 0;
        $totalEnCustodia = 0;
        if ($seccion === 'resumen') {
            $totalEnCustodia = (int) (clone $consulta)->custodiaAbierta()->sum('cantidad_asignada');
            [$totalInventario, $sinCosto] = $this->valorarCustodia($consulta);
        }
        $asignaciones = collect();
        if ($seccion === null || in_array($seccion, ['productos', 'historial'], true)) {
            $consulta->with('producto', 'bodega', 'entrega', 'lote', 'periodos.existencia');
            $this->incluirReferenciaDeCompra($consulta);
            if ($puedeHistorial) {
                $consulta->with('movimientos.user', 'movimientoInicial', 'incidencias.registrador', 'entrega.documentos', 'evidencias');
            }
            if ($seccion === null) {
                $asignaciones = $consulta->get();
            } else {
                $paginador = $consulta->paginate(10)->withQueryString();
                $asignaciones = $paginador->getCollection();
            }
        }

        if (config('inventario.seguimiento_unidades') && $asignaciones->isNotEmpty()) {
            $asignaciones->load('periodosActivos');
        }
        $vida = app(AsignacionVidaUtilService::class);
        $mostrarDetalle = $seccion !== null && $puedeConsultarInventario;
        $dataAsignaciones = $asignaciones->map(function ($a) use (&$totalInventario, &$sinCosto, $vida, $puedeHistorial, $puedeAbrirArchivos, $usuario, $mostrarDetalle) {
            $costoUnitario = $a->costoAcreditado();
            $total = $costoUnitario === null ? null : $costoUnitario * (int) $a->cantidad_asignada;
            if ($costoUnitario === null) {
                $sinCosto += (int) $a->cantidad_asignada;
            }
            $fechaAsignacion = $a->fecha ? Carbon::parse($a->fecha) : null;
            $fechaVencimiento = $a->fecha_vencimiento ? Carbon::parse($a->fecha_vencimiento) : null;

            $retornos = $puedeHistorial ? $a->movimientos->whereIn('tipo', ['Devolucion', 'Reemplazo'])->where('estado_devolucion', '!==', 'sin_retorno') : collect();
            $incidencias = $puedeHistorial ? $a->incidencias : collect();
            $segundos = $a->estado === 'Activa' ? $vida->restante($a, now())
                : ($retornos->sortByDesc('id')->first()?->vida_restante_segundos ?? $incidencias->sortByDesc('id')->first()?->vida_restante_segundos);
            $documentos = $puedeHistorial ? ($a->entrega?->documentos ?? $a->evidencias) : collect();
            $estadoVidaUtil = match (true) {
                $segundos === null && $a->entrega && !$a->entrega->recibida_en => 'Pendiente de recepción',
                $segundos === null => 'Vigencia sin acreditar',
                $segundos > 0 => 'Vigente',
                default => 'Vencida',
            };

            $totalInventario += $total;

            return [
                'producto' => $a->producto->nombre ?? '—',
                'url' => $mostrarDetalle && app(AccesoCustodia::class)->puedeVer($usuario, $a) ? route('admin.asignaciones.articulo', $a) : null,
                'producto_codigo' => $a->producto_codigo,
                'bodega' => $a->bodega->etiqueta ?? '—',
                'cantidad' => $a->cantidad_asignada,
                'cantidad_entregada' => $puedeHistorial
                    ? ($a->movimientoInicial?->cantidad ?? $a->cantidad_asignada + $retornos->sum('cantidad')
                        + $incidencias->where('resultado_stock', 'sin_retorno')->sum('cantidad'))
                    : $a->cantidad_asignada,
                'custodia' => $a->custodia_etiqueta,
                'tipo_entrega' => match ($a->tipo_entrega) {
                    'adicional' => 'Entrega adicional',
                    'reposicion' => 'Reemplazo',
                    default => 'Asignación inicial',
                },
                'motivo_registrado' => $a->motivo_registrado,
                'condicion_salida' => $a->stock_tipo === 'usado' ? 'Reutilizado' : ($a->stock_tipo === 'nuevo' ? 'Nuevo' : 'No registrada'),
                'retornos' => $retornos->map(fn ($movimiento) => [
                    'condicion' => \App\Services\ResolverCustodia::CONDICIONES[$movimiento->estado_devolucion] ?? 'Retorno físico',
                    'fecha' => ($movimiento->ocurrio_en ?? $movimiento->created_at)?->format('d/m/Y H:i'),
                    'cantidad' => $movimiento->cantidad, 'responsable' => $movimiento->user?->name,
                ])->values(),
                'incidencias' => $incidencias->map(fn ($incidencia) => [
                    'condicion' => $incidencia->motivo_etiqueta, 'fecha' => $incidencia->ocurrio_en?->format('d/m/Y H:i'),
                    'cantidad' => $incidencia->cantidad, 'responsable' => $incidencia->registrador?->name,
                ])->values(),
                'documentos' => $documentos->map(fn ($archivo) => [
                    'nombre' => $puedeAbrirArchivos ? $archivo->nombre_original : null,
                    'tipo' => $archivo->tipo_documento === 'asignacion_firmada' ? 'Hoja firmada' : 'Fotografía',
                    'url' => $puedeAbrirArchivos ? route('admin.asignaciones.ver_pdf_firmado', $archivo) : null,
                ])->values(),
                'costo_unitario' => $costoUnitario,
                'referencia_compra' => $costoUnitario === null && $a->referencia_compra !== null ? (float) $a->referencia_compra : null,
                'vida_util' => $a->vidaEtiqueta(),
                'total' => $total,
                'fecha_asignacion' => ($a->entrega?->salida_en ?? $fechaAsignacion)?->format('d/m/Y H:i'),
                'fecha_vencimiento' => $fechaVencimiento?->format('d/m/Y'),
                'estado_vida_util' => $estadoVidaUtil,
            ];
        })->values();

        $vehiculoAsignado = $mostrarVehiculos && in_array($seccion, [null, 'resumen', 'vehiculo'], true)
            ? $this->obtenerVehiculoAsignado($colaborador) : null;
        $productosVehiculo = collect();
        $totalProductosVehiculo = 0;

        if ($vehiculoAsignado && ! empty($vehiculoAsignado['vin'])) {
            $productosVehiculo = $this->obtenerProductosVehiculo($vehiculoAsignado['vin']);
            $totalProductosVehiculo = (float) $productosVehiculo->sum('total');
        }

        $incidencias = collect();
        $paginaIncidencias = null;
        $totalIncidencias = 0;
        $puedeVerAlertas = $puedeRevisar || $usuario->rolOperativo() === 1;
        $puedeVerOtras = $usuario->rolOperativo() === 1 && $puedeConsultarInventario;
        $alertas = AlertaReemplazo::where('colaborador_codigo', $colaborador->codigo)
            ->when(!$puedeVerAlertas, fn ($q) => $q->whereRaw('1 = 0'))
            ->when($usuario->regionesOperativas()->exists(), fn ($q) => $q->whereHas('colaborador', fn ($persona) =>
                $persona->whereIn('region_id', $usuario->regionesOperativas()->where('regiones.activa', true)->select('regiones.id'))))
            ->when(!$mostrarVehiculos, fn ($q) => $q->whereNull('vehiculo_producto_asignacion_id')->whereNull('vehiculo_vin'));
        $otras = IncidenciaInventario::whereDoesntHave('alerta')
            ->when(!$puedeVerOtras, fn ($q) => $q->whereRaw('1 = 0'))
            ->whereHas('asignacion', fn ($q) => $q->where('colaborador_codigo', $colaborador->codigo));
        if ($seccion === 'resumen') {
            $totalIncidencias = $alertas->count() + $otras->count();
        }

        if ($seccion === 'incidencias') {
            $ids = (clone $alertas)->selectRaw("id, created_at, 'rrhh' AS origen")->toBase()
                ->unionAll((clone $otras)->selectRaw("id, created_at, 'inventario' AS origen")->toBase());
            $paginaIncidencias = DB::query()->fromSub($ids, 'incidencias')
                ->orderByDesc('created_at')->orderBy('origen')->orderByDesc('id')->paginate(10)->withQueryString();
            $referencias = $paginaIncidencias->getCollection()->groupBy('origen');
            $alertas->whereKey($referencias->get('rrhh', collect())->pluck('id')->all());
            $otras->whereKey($referencias->get('inventario', collect())->pluck('id')->all());
        }

        if (in_array($seccion, [null, 'incidencias'], true) && $puedeVerAlertas) {
            $incidencias = $alertas->with([...AlertaReemplazo::RELACIONES_LISTADO, 'actuaciones'])->latest()->get()
                ->map(fn (AlertaReemplazo $alerta) => [
                    'id' => $alerta->id,
                    'producto_codigo' => $alerta->producto_codigo,
                    'producto' => $alerta->producto?->nombre ?? $alerta->producto_codigo,
                    'bodega' => $alerta->bodega_nombre,
                    'cantidad' => $alerta->cantidad,
                    'fecha_asignacion' => $alerta->fecha_asignacion_anterior?->format('d/m/Y'),
                    'fecha_incidente' => $alerta->fecha_incidente?->format('d/m/Y H:i'),
                    'vida' => $alerta->vida_etiqueta,
                    'motivo' => $alerta->motivo_etiqueta,
                    'estado' => $alerta->estado_etiqueta,
                    'registrador' => $alerta->registrador?->name,
                    'detalle' => $alerta->detalle,
                    'resolucion' => $alerta->actuaciones->where('estado', AlertaReemplazo::ESTADO_FINALIZADO)->sortByDesc('id')->first()?->nota,
                    'url' => $puedeRevisar ? route('rrhh.alertas.show', $alerta) : null,
                ])->keyBy(fn ($fila) => 'rrhh:'.$fila['id']);
        }
        if (in_array($seccion, [null, 'incidencias'], true) && $puedeVerOtras) {
            $sinAlerta = $otras->with('asignacion.bodega', 'asignacion.producto', 'registrador')->latest()->get()->map(fn (IncidenciaInventario $incidencia) => [
                    'id' => $incidencia->id,
                    'producto_codigo' => $incidencia->asignacion->producto_codigo,
                    'producto' => $incidencia->asignacion->producto?->nombre,
                    'bodega' => $incidencia->asignacion->bodega?->etiqueta,
                    'cantidad' => $incidencia->cantidad,
                    'fecha_asignacion' => $incidencia->asignacion->fecha?->format('d/m/Y'),
                    'fecha_incidente' => $incidencia->ocurrio_en?->format('d/m/Y H:i'),
                    'vida' => ucfirst($incidencia->estado_vida),
                    'motivo' => $incidencia->motivo_etiqueta,
                    'estado' => 'Registrada en inventario',
                    'registrador' => $incidencia->registrador?->name,
                    'detalle' => $incidencia->observaciones,
                    'resolucion' => \App\Services\ResolverCustodia::RESULTADOS_OTRA[$incidencia->resultado_stock] ?? $incidencia->resultado_stock,
                    'url' => route('admin.asignaciones.incidencia', $incidencia),
                ])->keyBy(fn ($fila) => 'inventario:'.$fila['id']);
            $incidencias = $incidencias->merge($sinAlerta);
        }
        if ($paginaIncidencias) {
            $incidencias = $paginaIncidencias->getCollection()->map(fn ($fila) => $incidencias->get($fila->origen.':'.$fila->id))->filter();
        } else {
            $incidencias = $incidencias->values();
        }

        return [
            'colaborador' => [
                'codigo' => $colaborador->codigo,
                'nombre' => $colaborador->nombre,
                'puesto' => $colaborador->puesto,
                'region' => $colaborador->region?->nombre,
                'estado' => $colaborador->estado,
            ],

            'asignaciones' => $dataAsignaciones,
            'total_inventario' => (float) $totalInventario,
            'unidades_sin_costo' => $sinCosto,

            'vehiculo_asignado' => $vehiculoAsignado,
            'productos_vehiculo' => $productosVehiculo->values(),
            'total_productos_vehiculo' => (float) $totalProductosVehiculo,

            'total_general' => (float) ($totalInventario + $totalProductosVehiculo),

            'incidencias' => $incidencias,
            'paginador' => $paginador,
            'total_incidencias' => $totalIncidencias,
            'pagina_incidencias' => $paginaIncidencias,
            'total_custodia' => $totalEnCustodia,
            'puede_historial' => $puedeHistorial,
        ];
    }

    private function incluirReferenciaDeCompra($consulta): void
    {
        // Una compra sin vínculo físico solo orienta la conciliación. Nunca se suma ni se cobra.
        $consulta->addSelect(['referencia_compra' => DB::table('compra_detalles as d')
            ->join('compras as c', 'c.id', '=', 'd.compra_id')
            ->whereColumn('d.producto_codigo', 'asignaciones_inventarios.producto_codigo')
            ->whereColumn('c.fecha_compra', '<=', 'asignaciones_inventarios.fecha')
            ->where(fn ($q) => $q->whereNull('d.cantidad_recibida')
                ->orWhereExists(fn ($r) => $r->selectRaw('1')->from('compra_recepciones as r')
                    ->whereColumn('r.compra_detalle_id', 'd.id')
                    ->whereRaw('DATE(r.recibida_en) <= DATE(asignaciones_inventarios.fecha)')))
            ->selectRaw('CASE WHEN MIN(d.precio_unitario) = MAX(d.precio_unitario) THEN MIN(d.precio_unitario) END')]);
    }

    private function valorarCustodia($consulta): array
    {
        $total = $sinCosto = 0;
        (clone $consulta)->reorder()->custodiaAbierta()->with('lote', 'periodos.existencia')
            ->chunkById(150, function ($filas) use (&$total, &$sinCosto) {
                foreach ($filas as $fila) {
                    $costo = $fila->costoAcreditado();
                    if ($costo === null) {
                        $sinCosto += $fila->cantidad_asignada;
                    } else {
                        $total += $costo * $fila->cantidad_asignada;
                    }
                }
            });

        return [$total, $sinCosto];
    }

    private function obtenerVehiculoAsignado(Colaborador $colaborador): ?array
    {
        $tablaAsignaciones = $this->detectarTabla([
            'vehiculo_asignaciones',
            'vehiculos_asignaciones',
            'asignaciones_vehiculos',
            'asignacion_vehiculos',
        ]);

        if (! $tablaAsignaciones || ! Schema::hasTable('vehiculos')) {
            return null;
        }

        if (! Schema::hasColumn($tablaAsignaciones, 'colaborador_codigo')) {
            return null;
        }

        $query = DB::table($tablaAsignaciones.' as av')
            ->leftJoin('vehiculos as v', 'v.vin', '=', 'av.vehiculo_vin')
            ->where('av.colaborador_codigo', $colaborador->codigo);

        if (Schema::hasColumn($tablaAsignaciones, 'activa')) {
            $query->where('av.activa', 1);
        } elseif (Schema::hasColumn($tablaAsignaciones, 'estado')) {
            $query->where(function ($q) {
                $q->where('av.estado', 'Activa')
                    ->orWhere('av.estado', 'Activo')
                    ->orWhere('av.estado', 'activa')
                    ->orWhere('av.estado', 'activo');
            });
        } elseif (Schema::hasColumn($tablaAsignaciones, 'fecha_fin')) {
            $query->whereNull('av.fecha_fin');
        }

        if (Schema::hasColumn($tablaAsignaciones, 'fecha_inicio')) {
            $query->orderByDesc('av.fecha_inicio');
        } else {
            $query->orderByDesc('av.id');
        }

        $row = $query->select([
            'av.*',
            'v.marca as vehiculo_marca',
            'v.modelo as vehiculo_modelo',
            'v.placa as vehiculo_placa',
            'v.vin as vehiculo_vin_real',
        ])->first();

        if (! $row) {
            return null;
        }

        $fechaAsignacion = null;

        if (! empty($row->fecha_inicio)) {
            $fechaAsignacion = Carbon::parse($row->fecha_inicio)->format('d/m/Y');
        } elseif (! empty($row->fecha_asignacion)) {
            $fechaAsignacion = Carbon::parse($row->fecha_asignacion)->format('d/m/Y');
        } elseif (! empty($row->created_at)) {
            $fechaAsignacion = Carbon::parse($row->created_at)->format('d/m/Y');
        }

        return [
            'id' => $row->id ?? null,
            'vin' => $row->vehiculo_vin ?? $row->vehiculo_vin_real ?? null,
            'marca' => $row->vehiculo_marca ?? '—',
            'modelo' => $row->vehiculo_modelo ?? '—',
            'placa' => $row->vehiculo_placa ?? '—',
            'fecha_asignacion' => $fechaAsignacion ?? '—',
            'estado' => $row->estado ?? (! empty($row->activa) ? 'Activa' : '—'),
        ];
    }

    private function obtenerProductosVehiculo(string $vehiculoVin)
    {
        $tablaProductosVehiculo = $this->detectarTabla([
            'vehiculo_productos',
            'vehiculos_productos',
            'vehiculo_producto_asignaciones',
            'asignacion_vehiculo_productos',
            'asignaciones_vehiculo_productos',
        ]);

        if (! $tablaProductosVehiculo) {
            return collect();
        }

        if (! Schema::hasColumn($tablaProductosVehiculo, 'vehiculo_vin')) {
            return collect();
        }

        $query = DB::table($tablaProductosVehiculo.' as vp')
            ->leftJoin('productos as p', 'p.codigo', '=', 'vp.producto_codigo')
            ->leftJoin('bodegas as b', 'b.id', '=', 'vp.bodega_id')
            ->where('vp.vehiculo_vin', $vehiculoVin);

        if (Schema::hasColumn($tablaProductosVehiculo, 'activa')) {
            $query->where('vp.activa', 1);
        } elseif (Schema::hasColumn($tablaProductosVehiculo, 'estado')) {
            $query->where(function ($q) {
                $q->where('vp.estado', 'Activo')
                    ->orWhere('vp.estado', 'Activa')
                    ->orWhere('vp.estado', 'activo')
                    ->orWhere('vp.estado', 'activa');
            });
        }

        $rows = $query
            ->select([
                'vp.*',
                'p.nombre as producto_nombre',
                'p.descripcion as producto_descripcion',
                'b.nombre as bodega_nombre',
                'b.ubicacion as bodega_ubicacion',
            ])
            ->orderByDesc(Schema::hasColumn($tablaProductosVehiculo, 'fecha') ? 'vp.fecha' : 'vp.id')
            ->get();

        $codigosProducto = $rows->pluck('producto_codigo')->filter()->unique()->values();
        $ultimosCostos = $this->obtenerUltimosCostos($codigosProducto);

        return $rows->map(function ($row) use ($ultimosCostos) {
            $cantidad = (int) ($row->cantidad ?? 1);

            $costoUnitario = 0;

            if (isset($row->costo_unitario)) {
                $costoUnitario = (float) $row->costo_unitario;
            }

            if ($costoUnitario <= 0 && isset($ultimosCostos[$row->producto_codigo])) {
                $costoUnitario = (float) $ultimosCostos[$row->producto_codigo];
            }

            $total = $cantidad * $costoUnitario;

            $fecha = null;

            if (! empty($row->fecha)) {
                $fecha = Carbon::parse($row->fecha)->format('d/m/Y');
            } elseif (! empty($row->created_at)) {
                $fecha = Carbon::parse($row->created_at)->format('d/m/Y');
            }

            return [
                'id' => $row->id ?? null,
                'producto_codigo' => $row->producto_codigo ?? '—',
                'producto' => $row->producto_descripcion ?: ($row->producto_nombre ?: ($row->producto_codigo ?? '—')),
                'bodega' => Bodega::formatearEtiqueta($row->bodega_nombre, $row->bodega_ubicacion) ?? '—',
                'cantidad' => $cantidad,
                'costo_unitario' => (float) $costoUnitario,
                'total' => (float) $total,
                'fecha' => $fecha ?? '—',
                'motivo' => $row->motivo ?? '—',
                'estado' => $row->estado ?? (! empty($row->activa) ? 'Activo' : '—'),
                'observaciones' => $row->observaciones ?? '—',
            ];
        })->values();
    }

    private function obtenerUltimosCostos($codigosProducto)
    {
        $codigosProducto = collect($codigosProducto)->filter()->unique()->values();

        if ($codigosProducto->isEmpty()) {
            return collect();
        }

        if (! Schema::hasTable('compra_detalles')) {
            return collect();
        }

        $query = DB::table('compra_detalles as cd')
            ->whereIn('cd.producto_codigo', $codigosProducto);

        if (Schema::hasTable('compras') && Schema::hasColumn('compra_detalles', 'compra_id')) {
            $query->leftJoin('compras as c', 'c.id', '=', 'cd.compra_id');

            if (Schema::hasColumn('compras', 'fecha_compra')) {
                $query->orderByDesc('c.fecha_compra');
            }
        }

        $query->orderByDesc('cd.id');

        return $query
            ->get(['cd.producto_codigo', 'cd.precio_unitario'])
            ->unique('producto_codigo')
            ->pluck('precio_unitario', 'producto_codigo');
    }

    private function detectarTabla(array $posiblesTablas): ?string
    {
        foreach ($posiblesTablas as $tabla) {
            if (Schema::hasTable($tabla)) {
                return $tabla;
            }
        }

        return null;
    }

    public function cambiarEstado(Colaborador $colaborador)
    {
        DB::transaction(function () use ($colaborador) {
            $fila = Colaborador::whereKey($colaborador->codigo)->lockForUpdate()->firstOrFail();
            $fila->update(['estado' => $fila->estado === 'Activo' ? 'Inactivo' : 'Activo']);
        }, 3);

        return redirect()
            ->route($this->colaboradoresRoutePrefix().'.colaboradores.index')
            ->with('success', 'Estado del colaborador actualizado correctamente.');
    }

    private function colaboradoresRoutePrefix(): string
    {
        return auth()->user()->rolOperativo() == 4 ? 'rrhh' : 'admin';
    }
}
