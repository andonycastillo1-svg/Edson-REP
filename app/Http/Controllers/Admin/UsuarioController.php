<?php

namespace App\Http\Controllers\Admin;

use App\Sistema\Auditoria;
use App\Sistema\Permisos;
use App\Sistema\Seguridad;
use App\Sistema\ValoresCampos;
use App\Http\Controllers\Controller;
use App\Services\ExportacionesOperativas;
use App\Sistema\ConsultaCampos;
use App\Sistema\Presentacion;
use App\Models\Bodega;
use App\Models\Role;
use App\Models\Region;
use App\Services\RegionesCoordinacion;
use App\Services\VigenciaOperativa;
use App\Models\User;
use App\Services\NotificacionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class UsuarioController extends Controller
{
    public function index(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        $roleId = $request->query('role_id');
        $estado = $request->validate(['estado' => ['nullable', Rule::in(['activos', 'inactivos', 'todos'])]])['estado']
            ?? ($request->boolean('xlsx') ? 'todos' : 'activos');

        $consulta = User::with(['role', 'bodega', 'creator.role', 'supervisoresAsignados', 'almacenistasAsignados'])
            ->when(!$this->esAdmin(), function ($query) {
                $query->where('created_by', auth()->id());
            })
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($w) use ($q) {
                    $w->where('name', 'like', "%{$q}%")
                        ->orWhere('email', 'like', "%{$q}%");
                });
            })
            ->when($estado !== 'todos', fn ($query) => $query->where('acceso_activo', $estado === 'activos'))
            ->when($roleId, fn ($query) => $query->where('role_id', $roleId));
        app(ConsultaCampos::class)->filtrar($consulta, $request, 'usuarios');
        if ($request->boolean('xlsx')) {
            $exportar = app(ExportacionesOperativas::class);
            $exportar->autorizar($request, 'usuarios');

            return $exportar->usuarios($consulta);
        }
        $usuarios = $consulta->orderBy('name')
            ->paginate(15)
            ->appends($request->query());

        $rolesFiltro = $this->esAdmin()
            ? Role::orderBy('nombre')->get()
            : $this->rolesPermitidosParaGestion();

        $tablaCampos = app(Presentacion::class)->operativa('usuarios', $request->user(), $usuarios->pluck('id'));

        return view('admin.usuarios.index', compact('usuarios', 'rolesFiltro', 'tablaCampos', 'estado'));
    }

    public function create()
    {
        $roles = $this->rolesPermitidosParaGestion();
        $coordinadores = $this->coordinadores();
        $formularioCoordinacion = app(Permisos::class)->permite(auth()->user(), 'usuarios.relaciones')
            && $roles->contains(fn (Role $rol) => $rol->ambito() === 5)
            ? app(RegionesCoordinacion::class)->formulario() : null;
        $bodegas = Bodega::activos()->orderBy('nombre')->get();
        $regionesOperativas = Region::with('coordinador')->where('activa', true)->orderBy('nombre')->get();

        $rolAlmacenistaId = $this->rolAlmacenistaId();
        $rolSupervisorId = $this->rolSupervisorId();

        $almacenistas = User::query()
            ->deAmbito($rolAlmacenistaId)
            ->orderBy('name')
            ->get();

        return view('admin.usuarios.create', compact(
            'roles',
            'bodegas',
            'almacenistas', 'coordinadores', 'regionesOperativas', 'formularioCoordinacion',
            'rolAlmacenistaId',
            'rolSupervisorId'
        ));
    }

    public function store(Request $request)
    {
        $rolAlmacenistaId = $this->rolAlmacenistaId();
        $rolSupervisorId = $this->rolSupervisorId();

        $rolesPermitidos = $this->rolesPermitidosParaGestion()->pluck('id')->all();
        $ambito = Role::find($request->integer('role_id'))?->ambito();
        $almacenistasValidos = User::deAmbito($rolAlmacenistaId)->select('users.id');

        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'role_id' => ['required', 'exists:roles,id', Rule::in($rolesPermitidos)],

            'bodega_id' => [
                Rule::requiredIf(fn () => $ambito === $rolAlmacenistaId),
                'nullable',
                Rule::exists('bodegas', 'id')->where('activo', true),
            ],

            'coordinador_id' => $this->reglasCoordinador($ambito),
            'almacenista_id' => [
                Rule::requiredIf(fn () => $ambito === $rolSupervisorId),
                'nullable',
                Rule::exists('users', 'id')->where(fn ($query) => $query->whereIn('id', $almacenistasValidos)),
            ],
        ];

        $data = $request->validate($rules + $this->reglasRegionales($ambito));

        $campos = app(ValoresCampos::class);
        $seguridad = app(Seguridad::class);
        if ($ambito === 1 && app(Permisos::class)->instalado()) {
            $seguridad->crearCuentaAdministrativa($request, $campos, desdeUsuarios: true);

            return redirect()->route($this->usuariosRoutePrefix().'.usuarios.index')->with('ok', 'Usuario creado correctamente.');
        }
        $valores = $campos->preparar($request, 'usuarios', true);
        $usuario = DB::transaction(function () use ($request, $data, $rolAlmacenistaId, $rolSupervisorId, $campos, $valores, $seguridad) {
            $seguridad->bloquear();
            $rol = Role::findOrFail($data['role_id']);
            abort_unless($seguridad->rolAsignable($request->user(), $rol), 403);
            $this->validarNuevasRelaciones($data);
            $usuario = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => bcrypt($data['password']),
                'role_id' => $data['role_id'],
                'bodega_id' => $rol->ambito() === $rolAlmacenistaId
                    ? ($data['bodega_id'] ?? null)
                    : null,
                'coordinador_id' => $rol->ambito() === $rolSupervisorId ? ($data['coordinador_id'] ?? null) : null,
                'created_by' => auth()->id(),
            ]);

            if ($usuario->rolOperativo() === $rolSupervisorId) {
                $usuario->almacenistasAsignados()->sync([
                    (int) $data['almacenista_id'],
                ]);
            }

            app(RegionesCoordinacion::class)->guardarUsuario($request->user(), $usuario, $data);
            $campos->guardar('usuarios', $usuario->id, $valores);
            app(Auditoria::class)->registrar('seguridad', 'crear_usuario', $usuario->id, null, $usuario->only(['role_id', 'bodega_id', 'coordinador_id']));
            return $usuario;
        });

        if ($usuario->rolOperativo() === $rolSupervisorId) {
            $almacenista = User::find((int) $data['almacenista_id']);

            if ($almacenista) {
                app(NotificacionService::class)->safeAction(
                    fn (NotificacionService $service) => $service->notificarRelacionSupervisorAlmacenista(
                        $usuario,
                        $almacenista,
                        $request->user()
                    )
                );
            }
        }

        return redirect()->route($this->usuariosRoutePrefix() . '.usuarios.index')
            ->with('ok', 'Usuario creado correctamente.');
    }

    public function edit(User $usuario)
    {
        if (!$this->puedeEditarUsuario($usuario)) {
            return redirect()->route($this->usuariosRoutePrefix() . '.usuarios.index')
                ->with('error', 'No tienes permiso para editar este usuario.');
        }

        $roles = $this->rolesPermitidosParaGestion();
        $coordinadores = $this->coordinadores();
        $formularioCoordinacion = app(Permisos::class)->permite(auth()->user(), 'usuarios.relaciones')
            && $roles->contains(fn (Role $rol) => $rol->ambito() === 5)
            ? app(RegionesCoordinacion::class)->formulario() : null;
        $bodegas = Bodega::activos()->orderBy('nombre')->get();
        $regionesOperativas = Region::with('coordinador')->where('activa', true)->orderBy('nombre')->get();

        $rolAlmacenistaId = $this->rolAlmacenistaId();
        $rolSupervisorId = $this->rolSupervisorId();

        $almacenistas = User::query()
            ->deAmbito($rolAlmacenistaId)
            ->where('id', '!=', $usuario->id)
            ->orderBy('name')
            ->get();

        $usuario->load('role', 'bodega', 'coordinador', 'almacenistasAsignados', 'regionesOperativas', 'regionesCoordinadas');
        if ($usuario->role?->activo === false) {
            $roles->push($usuario->role);
        }
        if ($usuario->bodega?->activo === false) {
            $bodegas->push($usuario->bodega);
        }
        if (app(Permisos::class)->permite(auth()->user(), 'flujo.configurar') &&
            app(Permisos::class)->permite(auth()->user(), 'usuarios.relaciones') && $usuario->coordinador &&
            !$coordinadores->contains('id', $usuario->coordinador_id)) {
            $coordinadores->push($usuario->coordinador);
        }
        $almacenistas = $almacenistas->merge($usuario->almacenistasAsignados)->unique('id');
        $regionesOperativas = $regionesOperativas->merge($usuario->regionesOperativas)->merge($usuario->regionesCoordinadas)->unique('id')->sortBy('nombre');

        return view('admin.usuarios.edit', compact(
            'usuario',
            'roles',
            'bodegas',
            'almacenistas', 'coordinadores', 'regionesOperativas', 'formularioCoordinacion',
            'rolAlmacenistaId',
            'rolSupervisorId'
        ));
    }

    public function update(Request $request, User $usuario)
    {
        if (!$this->puedeEditarUsuario($usuario)) {
            return redirect()->route($this->usuariosRoutePrefix() . '.usuarios.index')
                ->with('error', 'No tienes permiso para actualizar este usuario.');
        }

        $rolAlmacenistaId = $this->rolAlmacenistaId();
        $rolSupervisorId = $this->rolSupervisorId();

        $rolesPermitidos = $this->rolesPermitidosParaGestion()->pluck('id')->all();
        $mismoRol = $request->integer('role_id') === (int) $usuario->role_id;
        if ($mismoRol) {
            $rolesPermitidos[] = $usuario->role_id;
        }
        $ambito = Role::find($request->integer('role_id'))?->ambito();
        $almacenistaAnteriorId = $usuario->almacenistasAsignados()->value('users.id');
        $almacenistasValidos = User::deAmbito($rolAlmacenistaId)->select('users.id');

        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($usuario->id)],
            'role_id' => ['required', 'exists:roles,id', Rule::in($rolesPermitidos)],
            'password' => ['nullable', 'string', 'min:8', 'confirmed'],

            'bodega_id' => [
                Rule::requiredIf(fn () => $ambito === $rolAlmacenistaId),
                'nullable',
                Rule::exists('bodegas', 'id')->where(fn ($q) => $q->where(fn ($b) => $b->where('activo', true)
                    ->orWhere('id', $mismoRol ? $usuario->bodega_id : null))),
            ],

            'coordinador_id' => $this->reglasCoordinador($ambito, $mismoRol ? $usuario->coordinador_id : null),
            'almacenista_id' => [
                Rule::requiredIf(fn () => $ambito === $rolSupervisorId),
                'nullable',
                Rule::exists('users', 'id')->where(fn ($query) => $query->where(fn ($q) => $q->whereIn('id', $almacenistasValidos)
                    ->orWhere('id', $mismoRol ? $almacenistaAnteriorId : null))),
            ],
        ];

        $data = $request->validate($rules + $this->reglasRegionales($ambito));
        $seguridad = app(Seguridad::class);
        if (app(Permisos::class)->instalado() && ($ambito === 1 || $seguridad->rolAdministrativoPersonalizado($usuario->role))) {
            $seguridad->actualizarCuenta($request, $usuario, app(ValoresCampos::class), desdeUsuarios: true);

            return redirect()->route($this->usuariosRoutePrefix().'.usuarios.index')->with('ok', 'Usuario actualizado correctamente.');
        }
        $campos = app(ValoresCampos::class);
        DB::transaction(function () use ($request, $data, $usuario, $rolAlmacenistaId, $rolSupervisorId, $campos, $seguridad) {
            $seguridad->bloquear();
            $usuario = User::whereKey($usuario->id)->lockForUpdate()->firstOrFail();
            $rol = Role::findOrFail($data['role_id']);
            abort_unless($seguridad->puedeGestionar($request->user(), $usuario)
                && ($seguridad->rolAsignable($request->user(), $rol) ||
                    ($rol->activo === false && (int) $rol->id === (int) $usuario->role_id)), 403);
            $this->validarNuevasRelaciones($data, $usuario);
            abort_if($request->user()->is($usuario) && (int) $usuario->role_id !== (int) $rol->id, 403);
            $ambitoAnterior = $usuario->rolOperativo();
            $antes = $usuario->only(['role_id', 'bodega_id', 'coordinador_id']);
            $valores = $campos->preparar($request, 'usuarios', false, (string) $usuario->id);

            $payload = [
                'name' => $data['name'],
                'email' => $data['email'],
                'role_id' => $rol->id,
                'coordinador_id' => $rol->ambito() === $rolSupervisorId ? ($data['coordinador_id'] ?? $usuario->coordinador_id) : null,
                'bodega_id' => $rol->ambito() === $rolAlmacenistaId
                    ? ($data['bodega_id'] ?? null)
                    : null,
            ];

            if (!empty($data['password'])) {
                $payload['password'] = bcrypt($data['password']);
            }

            if ((int) $usuario->role_id !== (int) $rol->id && app(Permisos::class)->instalado()) {
                $reglas = app(Permisos::class)->reglasUsuario($usuario);
                DB::table('sistema_permisos_usuario')->where('user_id', $usuario->id)->delete();
                if ($reglas !== []) {
                    app(Auditoria::class)->registrar('seguridad', 'retirar_permisos_por_cambio_rol', $usuario->id, $reglas, []);
                }
            }
            $usuario->update($payload);
            $usuario->setRelation('role', $rol);
            app(RegionesCoordinacion::class)->guardarUsuario($request->user(), $usuario, $data, $ambitoAnterior);

            if ($rol->ambito() === $rolSupervisorId) {
                $usuario->almacenistasAsignados()->sync([
                    (int) $data['almacenista_id'],
                ]);
            } else {
                $usuario->almacenistasAsignados()->detach();
            }

            if ($rol->ambito() !== $rolAlmacenistaId) {
                $usuario->supervisoresAsignados()->detach();
            }
            $campos->guardar('usuarios', $usuario->id, $valores);
            app(Auditoria::class)->registrar('seguridad', 'actualizar_usuario', $usuario->id, $antes,
                $usuario->only(['role_id', 'bodega_id', 'coordinador_id']) + ['credencial_actualizada' => isset($payload['password'])]);
        });

        $nuevoAlmacenistaId = $ambito === $rolSupervisorId
            ? (int) $data['almacenista_id']
            : null;

        if ($nuevoAlmacenistaId && (int) $almacenistaAnteriorId !== $nuevoAlmacenistaId) {
            $almacenista = User::find($nuevoAlmacenistaId);

            if ($almacenista) {
                app(NotificacionService::class)->safeAction(
                    fn (NotificacionService $service) => $service->notificarRelacionSupervisorAlmacenista(
                        $usuario->fresh(),
                        $almacenista,
                        $request->user()
                    )
                );
            }
        }

        return redirect()->route($this->usuariosRoutePrefix() . '.usuarios.index')
            ->with('ok', 'Usuario actualizado correctamente.');
    }

    public function destroy(User $usuario)
    {
        if (!app(Seguridad::class)->puedeGestionar(auth()->user(), $usuario)) {
            return redirect()->route($this->usuariosRoutePrefix() . '.usuarios.index')
                ->with('error', 'No tienes permiso para eliminar este usuario.');
        }

        $seguridad = app(Seguridad::class);
        abort_unless(app(Permisos::class)->instalado(), 503);
        DB::transaction(function () use ($seguridad, $usuario) {
            $seguridad->bloquear();
            $usuario = User::whereKey($usuario->id)->lockForUpdate()->firstOrFail();
            abort_unless($seguridad->puedeGestionar(auth()->user(), $usuario) && !auth()->user()->is($usuario), 403);
            $seguridad->activarCuenta($usuario, false);
        });

        return redirect()->route($this->usuariosRoutePrefix() . '.usuarios.index')
            ->with('ok', 'Usuario desactivado.');
    }

    private function validarNuevasRelaciones(array $datos, ?User $actual = null): void
    {
        $mismoRol = (int) ($actual?->role_id ?? 0) === (int) $datos['role_id'];
        if (isset($datos['bodega_id']) && (!$mismoRol || (int) $actual->bodega_id !== (int) $datos['bodega_id'])) {
            app(VigenciaOperativa::class)->bodegas([$datos['bodega_id']]);
        }
        $anteriores = [
            'coordinador_id' => $actual?->coordinador_id,
            'almacenista_id' => $actual?->almacenistasAsignados()->value('users.id'),
        ];
        foreach (['coordinador_id' => 5, 'almacenista_id' => 2] as $campo => $ambito) {
            if (isset($datos[$campo]) && (!$mismoRol || (int) $anteriores[$campo] !== (int) $datos[$campo])
                && !User::deAmbito($ambito)->whereKey($datos[$campo])->exists()) {
                throw \Illuminate\Validation\ValidationException::withMessages([$campo => 'Selecciona un responsable activo.']);
            }
        }
    }

    private function coordinadores(): \Illuminate\Support\Collection
    {
        return app(Permisos::class)->permite(auth()->user(), 'flujo.configurar') && app(Permisos::class)->permite(auth()->user(), 'usuarios.relaciones')
            ? User::deAmbito(5)->orderBy('name')->get(['users.id', 'users.name']) : collect();
    }

    private function reglasRegionales(?int $ambito): array
    {
        $admiteRegiones = in_array($ambito, [2, 3, 5], true) && app(Permisos::class)->permite(auth()->user(), 'usuarios.relaciones');

        return [
            'configurar_regiones' => [$admiteRegiones ? 'sometimes' : 'prohibited', 'boolean'],
            'regiones' => [$admiteRegiones ? 'nullable' : 'prohibited', 'array'],
            'regiones.*' => ['required', 'integer', 'distinct', 'exists:regiones,id'],
            'reasignar_regiones' => [$ambito === 5 && $admiteRegiones ? 'nullable' : 'prohibited', 'boolean'],
        ] + RegionesCoordinacion::reglasProcesos($ambito === 5 && $admiteRegiones);
    }

    private function reglasCoordinador(?int $ambito, ?int $anterior = null): array
    {
        $permitido = $ambito === $this->rolSupervisorId() && app(Permisos::class)->permite(auth()->user(), 'flujo.configurar')
            && app(Permisos::class)->permite(auth()->user(), 'usuarios.relaciones');
        if (!$permitido) {
            return ['prohibited'];
        }

        return [
            Rule::requiredIf(fn () => User::deAmbito(5)->exists()), 'nullable', 'integer',
            Rule::exists('users', 'id')->where(fn ($q) => $q->where(fn ($estado) =>
                $estado->whereIn('id', User::deAmbito(5)->select('users.id'))->orWhere('id', $anterior))),
        ];
    }

    private function usuariosRoutePrefix(): string
    {
        return auth()->user()->rolOperativo() == 4 ? 'rrhh' : 'admin';
    }

    private function rolesPermitidosParaGestion()
    {
        return app(Seguridad::class)->rolesAsignables(auth()->user(), incluirAdministrativos: true);
    }

    private function puedeEditarUsuario(User $usuario): bool
    {
        return app(Seguridad::class)->puedeEditarDesdeUsuarios(auth()->user(), $usuario);
    }

    private function rolAlmacenistaId(): int
    {
        return 2;
    }

    private function rolSupervisorId(): int
    {
        return 3;
    }

    private function esAdmin(): bool
    {
        return auth()->user()->rolOperativo() === 1;
    }
}
