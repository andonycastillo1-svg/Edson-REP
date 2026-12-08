<?php

namespace App\Http\Controllers\Sistema;

use App\Http\Controllers\Controller;
use App\Models\Bodega;
use App\Models\Role;
use App\Models\User;
use App\Services\BodegaAccessService;
use App\Services\DocumentoPrivado;
use App\Services\PoliticaReferenciaEconomica;
use App\Services\FlujoAcceso;
use App\Sistema\Ajustes;
use App\Sistema\Bitacora;
use App\Sistema\IdentidadEmpresa;
use App\Sistema\Modulos;
use App\Sistema\Permisos;
use App\Sistema\Presentacion;
use App\Sistema\Seguridad;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ConfiguracionController extends Controller
{
    public function __construct(private Ajustes $ajustes, private Permisos $permisos) {}

    public function index()
    {
        $asistente = $this->permisos->esSuperadministrador(auth()->user())
            && app(AsistenteController::class)->disponible();

        return view('sistema.index', compact('asistente'));
    }

    public function empresa()
    {
        return view('sistema.empresa', ['general' => $this->ajustes->general()]);
    }

    public function parametros()
    {
        $general = $this->ajustes->general();
        $bodegas = Bodega::activos()->where('tipo', 'Principal')->orderBy('nombre')->get();

        $responsablesCentral = $this->permisos->esSuperadministrador(auth()->user()) ? app(FlujoAcceso::class)->responsablesCentral() : collect();

        return view('sistema.parametros', compact('general', 'bodegas', 'responsablesCentral'));
    }

    public static function reglasOperativas(): array
    {
        return [
            'stock_minimo' => ['nullable', 'integer', 'between:1,1000000'],
            'vida_util' => ['nullable', 'integer', 'between:1,1200'],
            'categorias' => ['nullable', 'string', 'max:2000'],
            'foto_limite' => ['sometimes', 'required', 'decimal:0,2', 'between:0,99999999'],
            'plazo_hoja_horas' => ['sometimes', 'required', 'integer', 'between:1,720'],
            'preparacion_horas' => ['sometimes', 'required', 'integer', 'between:1,720'],
            'aviso_proveedor_dias' => ['sometimes', 'required', 'integer', 'between:1,90'],
            'aviso_proveedor_atraso' => ['sometimes', 'required', 'integer', 'between:1,90'],
            'referencia_economica' => ['sometimes', 'required', 'array:limites,porcentajes,motivos'],
            'referencia_economica.limites' => ['required_with:referencia_economica', 'array', 'list', 'size:3'],
            'referencia_economica.limites.*' => ['required', 'integer', 'between:1,99'],
            'referencia_economica.porcentajes' => ['required_with:referencia_economica', 'array', 'list', 'size:4'],
            'referencia_economica.porcentajes.*' => ['required', 'integer', 'between:0,100'],
            'referencia_economica.motivos' => ['nullable', 'array', 'list', 'max:4'],
            'referencia_economica.motivos.*' => ['required', 'distinct', Rule::in(array_keys(PoliticaReferenciaEconomica::MOTIVOS))],
        ];
    }

    public static function validarReferenciaEconomica(array $referencia): array
    {
        [$primero, $segundo, $tercero] = $referencia['limites'];
        if ($primero >= $segundo || $segundo >= $tercero) {
            throw ValidationException::withMessages(['referencia_economica.limites' => 'Los límites de los tres primeros períodos deben ser crecientes.']);
        }
        $referencia['motivos'] ??= [];

        return $referencia;
    }

    public function guardarParametros(Request $request, Seguridad $seguridad, BodegaAccessService $bodegas)
    {
        $data = $request->validate([
            ...IdentidadEmpresa::reglas(),
            'bodega_principal' => ['nullable', 'integer', Rule::exists('bodegas', 'id')->where('tipo', 'Principal')->where('activo', true)],
            'inactividad' => ['nullable', 'integer', 'between:5,120'],
            ...self::reglasOperativas(),
            'current_password' => ['nullable', 'string', 'max:255'],
            'responsable_central_id' => ['nullable', 'integer'],
        ]);
        if (Arr::hasAny($data, ['responsable_central_id', 'foto_limite', 'plazo_hoja_horas', 'preparacion_horas', 'aviso_proveedor_dias', 'aviso_proveedor_atraso', 'referencia_economica'])) {
            abort_unless($this->permisos->esSuperadministrador($request->user()), 403);
        }
        if (isset($data['responsable_central_id']) && !app(FlujoAcceso::class)->responsablesCentral()->contains('id', $data['responsable_central_id'])) {
            throw ValidationException::withMessages(['responsable_central_id' => 'Selecciona una cuenta activa autorizada para gestionar requerimientos y compras en central.']);
        }
        if (isset($data['referencia_economica'])) {
            $data['referencia_economica'] = self::validarReferenciaEconomica($data['referencia_economica']);
        }
        $critico = array_key_exists('bodega_principal', $data) || array_key_exists('inactividad', $data);
        $logo = null;
        try {
            $cambio = function () use ($request, $data, $bodegas, &$logo) {
                $this->ajustes->refrescar('general');
                $actual = $this->ajustes->general();
                if (array_key_exists('bodega_principal', $data)) {
                    $destino = $data['bodega_principal'] ?? Bodega::activos()->where('tipo', 'Principal')->orderBy('id')->value('id');
                    if ((int) $destino !== (int) $bodegas->principal()?->id &&
                        $bodegas->tieneHistorialOperativo()) {
                        throw ValidationException::withMessages(['bodega_principal' => 'La bodega principal no se puede cambiar con operaciones históricas.']);
                    }
                }
                $general = array_replace($actual, Arr::except($data, ['current_password', 'logo', 'quitar_logo']));
                if (array_key_exists('categorias', $data)) {
                    $general['categorias'] = collect(preg_split('/\R/u', $data['categorias'] ?? ''))->map(fn ($c) => trim($c))->filter()
                        ->unique()->values()->all();
                    if (collect($general['categorias'])->contains(fn ($c) => mb_strlen($c) > 50)) {
                        throw ValidationException::withMessages(['categorias' => 'Cada categoría admite hasta 50 caracteres.']);
                    }
                }
                app(IdentidadEmpresa::class)->validarCambioMoneda($actual, $general);
                if ($request->hasFile('logo')) {
                    $general['logo'] = $logo = DocumentoPrivado::guardar($request->file('logo'), 'sistema-identidad');
                    app(\App\Sistema\Auditoria::class)->registrar('configuracion', 'logotipo_empresa', 'general');
                } elseif ($request->boolean('quitar_logo') && isset($general['logo'])) {
                    unset($general['logo']);
                    app(\App\Sistema\Auditoria::class)->registrar('configuracion', 'logotipo_empresa', 'general');
                }
                $this->ajustes->guardar('general', $general, 'parametros');
            };

            if ($critico) {
                $seguridad->cambiar($request->user(), $data['current_password'] ?? '', $cambio);
            } else {
                DB::transaction(function () use ($seguridad, $cambio) {
                    $seguridad->bloquear();
                    $cambio();
                });
            }
        } catch (\Throwable $e) {
            if ($logo !== null) {
                DocumentoPrivado::descartar($logo);
            }
            throw $e;
        }

        return back()->with('ok', 'Parámetros guardados.');
    }

    public function logo()
    {
        $ruta = $this->ajustes->general('logo');
        abort_unless(is_string($ruta) && str_starts_with($ruta, 'sistema-identidad/'), 404);

        return DocumentoPrivado::responder($ruta);
    }

    public function notificaciones(Request $request)
    {
        $opciones = array_keys(Ajustes::EVENTOS);
        $filtros = $request->validate(['evento' => ['nullable', 'string', Rule::in($opciones)]]);
        $evento = $filtros['evento'] ?? null;
        $configuracion = $this->ajustes->leer('notificaciones', []);
        if ($evento === null) {
            return view('sistema.notificaciones', compact('evento', 'configuracion'));
        }
        $q = $request->string('q')->trim()->limit(100)->toString();
        $regla = $configuracion[$evento] ?? [];
        $envioActivo = $regla['activo'] ?? true;
        if ($request->old('evento_formulario') === $evento) {
            $regla = [
                'activo' => $request->old('activo', true),
                'usuarios' => (array) $request->old('usuarios', []),
                'roles' => (array) $request->old('roles', []),
            ];
        }
        $idsValidos = fn (array $ids) => array_filter($ids, fn ($id) => is_int($id) || (is_string($id) && ctype_digit($id)));
        $roles = Role::where('activo', true)->orWhereIn('id', $idsValidos($regla['roles'] ?? []))->orderBy('nombre')->get();
        $seleccionados = User::with('role')->whereKey($idsValidos($regla['usuarios'] ?? []))->get();
        $coincidencias = $q === '' ? collect() : User::with('role')->where('acceso_activo', true)
            ->whereHas('role', fn ($rol) => $rol->where('activo', true))
            ->where('name', 'like', '%'.$q.'%')->orderBy('name')->limit(20)->get();
        $usuarios = $seleccionados->merge($coincidencias)->unique('id')->sortBy('name');

        return view('sistema.notificaciones', compact('roles', 'usuarios', 'regla', 'evento', 'envioActivo', 'q', 'configuracion'));
    }

    public function guardarNotificaciones(Request $request, string $evento, Seguridad $seguridad)
    {
        abort_unless(isset(Ajustes::EVENTOS[$evento]), 404);
        $data = $request->validate([
            'activo' => ['required', 'boolean'],
            'roles' => ['nullable', 'array', 'max:50'], 'roles.*' => ['integer', 'distinct', 'exists:roles,id'],
            'usuarios' => ['nullable', 'array', 'max:200'], 'usuarios.*' => ['integer', 'distinct', 'exists:users,id'],
        ]);

        DB::transaction(function () use ($evento, $data, $seguridad) {
            $seguridad->bloquear();
            $this->ajustes->refrescar('notificaciones');
            $reglas = $this->ajustes->leer('notificaciones', []);
            $roles = array_map('intval', $data['roles'] ?? []);
            $usuarios = array_map('intval', $data['usuarios'] ?? []);
            $antes = $reglas[$evento] ?? [];
            if (Role::whereKey(array_diff($roles, $antes['roles'] ?? []))->where('activo', false)->exists()) {
                throw ValidationException::withMessages(['roles' => 'Selecciona roles activos como nuevos destinatarios.']);
            }
            if (User::whereKey(array_diff($usuarios, $antes['usuarios'] ?? []))->where(fn ($cuentas) => $cuentas
                ->where('acceso_activo', false)->orWhereDoesntHave('role', fn ($rol) => $rol->where('activo', true)))->exists()) {
                throw ValidationException::withMessages(['usuarios' => 'Selecciona cuentas con acceso activo como nuevos destinatarios.']);
            }
            $reglas[$evento] = ['activo' => (bool) $data['activo'], 'roles' => $roles, 'usuarios' => $usuarios];
            $this->ajustes->guardar('notificaciones', $reglas, 'notificacion_'.$evento);
        });

        return back()->with('ok', 'Regla de notificación guardada.');
    }

    public function auditoria(Request $request)
    {
        $datos = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'actor' => ['nullable', 'integer', 'min:0'], 'modulo' => ['nullable', 'string', 'max:40'],
            'accion' => ['nullable', 'string', 'max:80'], 'desde' => ['nullable', 'date_format:Y-m-d'],
            'hasta' => ['nullable', 'date_format:Y-m-d'], 'registro' => ['nullable', 'string', 'max:255'],
        ]);
        if (isset($datos['desde'], $datos['hasta']) && $datos['desde'] > $datos['hasta']) {
            throw ValidationException::withMessages(['hasta' => 'La fecha final debe ser igual o posterior a la fecha inicial.']);
        }
        $alcance = DB::table('sistema_auditoria')
            ->when(!$this->permisos->esSuperadministrador($request->user()), fn ($q) => $q->where('modulo', '!=', 'seguridad'))
            ->when($request->user()->rolOperativo() !== 1, fn ($q) => $q->where('actor_id', $request->user()->id));
        $usuarios = (clone $alcance)->leftJoin('users', 'users.id', '=', 'sistema_auditoria.actor_id')
            ->select('sistema_auditoria.actor_id', 'users.name')->distinct()->orderBy('users.name')->get();
        $modulos = (clone $alcance)->distinct()->orderBy('modulo')->pluck('modulo');
        $acciones = (clone $alcance)->distinct()->orderBy('accion')->pluck('accion');
        $zona = app(IdentidadEmpresa::class)->valor('zona_horaria');
        $fecha = fn ($dia) => \Illuminate\Support\Carbon::parse($dia, $zona);
        $eventos = (clone $alcance)
            ->when($datos['modulo'] ?? null, fn ($q, $mod) => $q->where('modulo', $mod))
            ->when($datos['accion'] ?? null, fn ($q, $ac) => $q->where('accion', $ac))
            ->when(filled($datos['registro'] ?? null), fn ($q) => $q->where('registro', $datos['registro']))
            ->when($datos['desde'] ?? null, fn ($q, $d) => $q->where('created_at', '>=', $fecha($d)->setTimezone(config('app.timezone'))))
            ->when($datos['hasta'] ?? null, fn ($q, $d) => $q->where('created_at', '<', $fecha($d)->addDay()->setTimezone(config('app.timezone'))));
        if (isset($datos['actor'])) {
            (int) $datos['actor'] === 0 ? $eventos->whereNull('actor_id') : $eventos->where('actor_id', $datos['actor']);
        }
        $actores = $usuarios->keyBy('actor_id');
        $texto = Str::lower(Str::ascii($datos['q'] ?? ''));
        foreach (preg_split('/\s+/', $texto, flags: PREG_SPLIT_NO_EMPTY) as $palabra) {
            $coincide = fn (string $etiqueta) => str_contains(Str::lower(Str::ascii($etiqueta)), $palabra);
            $personas = $usuarios->filter(fn ($actor) => $coincide(Bitacora::persona($actor)));
            $eventos->where(function ($grupo) use ($modulos, $acciones, $coincide, $personas) {
                $grupo->whereIn('modulo', $modulos->filter(fn ($modulo) => $coincide(Bitacora::modulo($modulo))))
                    ->orWhereIn('accion', $acciones->filter(fn ($accion) => $coincide(Bitacora::accion($accion))))
                    ->orWhereIntegerInRaw('actor_id', $personas->pluck('actor_id')->filter());
                if ($personas->contains(fn ($actor) => $actor->actor_id === null)) {
                    $grupo->orWhereNull('actor_id');
                }
            });
        }
        $eventos = $eventos->orderByDesc('id')->paginate(30)->withQueryString();

        return view('sistema.auditoria', compact('eventos', 'usuarios', 'actores', 'modulos', 'acciones', 'datos'));
    }

    public function presentacion(Request $request, Presentacion $catalogo)
    {
        $modulo = $request->string('modulo')->toString() ?: 'bodegas';
        abort_unless(Modulos::habilitado($modulo), 403);
        $definicion = Modulos::definicion($modulo);
        $presentacion = $this->ajustes->leer('presentacion.'.$modulo, []);
        $columnas = $catalogo->tabla($modulo, $presentacion);
        $personalizadas = $catalogo->personalizadas($modulo, $request->user());
        $formularios = $catalogo->nativos($modulo);
        $nativos = Modulos::FORMULARIOS_NATIVOS[$modulo] ?? [];
        $desdeDatos = $request->query('origen') === 'datos';

        return view('sistema.presentacion', compact('modulo', 'definicion', 'presentacion', 'columnas', 'personalizadas', 'formularios', 'nativos', 'desdeDatos'));
    }

    public function guardarPresentacion(Request $request, string $modulo, Seguridad $seguridad, Presentacion $presentacion)
    {
        abort_unless(Modulos::habilitado($modulo), 403);
        [, , $id, $columnas] = Modulos::definicion($modulo);
        $datos = $request->validate([
            'restaurar' => ['nullable', 'boolean'],
            'columnas' => ['nullable', 'array'],
            'columnas.*.etiqueta' => ['nullable', 'string', 'max:100'],
            'columnas.*.visible' => ['required', 'boolean'],
            'columnas.*.orden' => ['required', 'integer', 'between:0,65000'],
            'columnas.*.filtro' => ['required', 'boolean'],
            'columnas.*.buscar' => ['required', 'boolean'],
            'campos' => ['nullable', 'array'],
            'campos.*' => ['array:visible,orden'],
            'campos.*.visible' => ['required', 'boolean'],
            'campos.*.orden' => ['required', 'integer', 'between:0,65000'],
            'formulario' => ['nullable', 'array'],
            'formulario.*.etiqueta' => ['nullable', 'string', 'max:100'],
            'formulario.*.ayuda' => ['nullable', 'string', 'max:500'],
            'formulario.*.visible' => ['required', 'boolean'],
            'formulario.*.obligatorio' => ['required', 'boolean'],
            'formulario.*.orden' => ['required', 'integer', 'between:0,65000'],
            'pagina' => ['nullable', 'integer', Rule::in([10, 15, 20, 30, 50, 100])],
            'ordenar' => ['nullable', Rule::in(array_keys($columnas))],
            'direccion' => ['nullable', Rule::in(['asc', 'desc'])],
        ]);
        $nativos = Modulos::FORMULARIOS_NATIVOS[$modulo] ?? [];
        $cols = $datos['columnas'] ?? [];
        $form = $datos['formulario'] ?? [];
        if (array_diff(array_keys($cols), array_keys($columnas)) || array_diff(array_keys($form), array_keys($nativos))) {
            throw ValidationException::withMessages(['columnas' => 'La configuración menciona campos fuera del catálogo.']);
        }
        foreach ($form as $campo) {
            if ($campo['obligatorio'] && !$campo['visible']) {
                throw ValidationException::withMessages(['formulario' => 'Un campo obligatorio debe estar visible.']);
            }
        }
        foreach (Modulos::esenciales($modulo) as $columna) {
            if (isset($cols[$columna])) {
                $cols[$columna]['visible'] = true;
            }
        }
        $ordenar = $datos['ordenar'] ?? $id;
        $config = [
            'columnas' => $cols, 'formulario' => $form, 'pagina' => (int) ($datos['pagina'] ?? 20),
            'ordenar' => ($cols[$ordenar]['visible'] ?? true) ? $ordenar : $id, 'direccion' => $datos['direccion'] ?? 'desc',
        ];
        DB::transaction(function () use ($request, $modulo, $config, $seguridad, $presentacion, $datos) {
            $seguridad->bloquear();
            $clave = 'presentacion.'.$modulo;
            $this->ajustes->refrescar($clave);
            $campos = $datos['campos'] ?? [];
            if ($campos && array_diff(array_keys($campos), $presentacion->personalizadas($modulo, $request->user())->pluck('id')->all())) {
                throw ValidationException::withMessages(['campos' => 'Hay campos que ya no están disponibles para este módulo.']);
            }
            $config['campos'] = array_replace($this->ajustes->leer($clave, [])['campos'] ?? [], $campos);
            $this->ajustes->guardar($clave, $request->boolean('restaurar') ? null : $config, 'presentacion');
        });

        return back()->with('ok', $request->boolean('restaurar') ? 'Configuración predeterminada restaurada.' : 'Presentación guardada para todas las cuentas.');
    }
}
