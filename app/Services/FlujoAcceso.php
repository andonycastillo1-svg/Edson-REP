<?php

namespace App\Services;

use App\Models\Bodega;
use App\Models\Consolidado;
use App\Models\Inspeccion;
use App\Models\Region;
use App\Models\User;
use App\Sistema\Permisos;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class FlujoAcceso
{
    public function __construct(private Permisos $permisos, private BodegaAccessService $bodegas, private DelegacionesOperativas $delegaciones) {}

    public function puede(User $usuario, string $permiso): bool
    {
        if ($permiso === 'importar') {
            return app(AccesoInventarioOperativo::class)->tiene($usuario, 'flujo.importar');
        }
        if (in_array($permiso, ['compras', 'plan_compras', 'exportar_compras', 'constancias', 'cerrar_compras', 'cortes',
                'consolidar', 'crear_consolidados', 'enviar_consolidados'], true) && !$this->centralRequerimientos($usuario)) {
            return false;
        }

        $consulta = match ($permiso) {
            'capturar', 'exportar_inspecciones', 'cortes' => 'inspecciones',
            'crear_consolidados', 'enviar_consolidados', 'reabrir', 'revisar', 'ajustar', 'agregar_colaboradores', 'aprobar', 'exportar_consolidados', 'cerrar_compras' => 'consolidados',
            'plan_compras', 'exportar_compras', 'constancias' => 'compras',
            default => null,
        };

        return $this->tiene($usuario, $permiso) && ($consulta === null || $this->tiene($usuario, $consulta));
    }

    private function tiene(User $usuario, string $permiso): bool
    {
        $clave = 'flujo.'.$permiso;

        return $this->permanente($usuario, $permiso) || $this->delegaciones->vigentes($usuario, $clave)->isNotEmpty();
    }

    private function permanente(User $usuario, string $permiso): bool
    {
        if (!$this->permisos->permite($usuario, 'flujo.'.$permiso)) {
            return false;
        }

        // El acceso preexistente del operador secundario sigue limitado a su bodega.
        return $usuario->rolOperativo() !== 2 || $this->centralRequerimientos($usuario) !== null
            || ($this->permisos->resultado($usuario, 'flujo.'.$permiso)['origen'] === 'Regla individual'
            && in_array($permiso, ['capturar', 'inspecciones', 'exportar_inspecciones', 'consolidados', 'revisar',
                'ajustar', 'agregar_colaboradores', 'aprobar', 'exportar_consolidados'], true));
    }

    public function autorizar(User $usuario, string $permiso): void
    {
        abort_unless($this->puede($usuario, $permiso), 403);
    }

    public function puedeCortes(User $usuario): bool
    {
        return $this->puede($usuario, 'cortes');
    }

    public function central(User $usuario): ?Bodega
    {
        $bodega = $this->bodegas->principal();

        return $bodega && $this->bodegas->canModifyStock($usuario, (int) $bodega->id) ? $bodega : null;
    }

    public function centralRequerimientos(User $usuario): ?Bodega
    {
        if ($bodega = $this->central($usuario)) {
            return $bodega;
        }
        $bodega = $this->bodegas->principal();

        return $bodega && DB::table('bodega_usuario_operativa')->where('user_id', $usuario->id)
            ->where('bodega_id', $bodega->id)->where('opera_requerimientos', true)->exists() ? $bodega : null;
    }

    public function responsablesCentral(): \Illuminate\Support\Collection
    {
        return User::where('acceso_activo', true)->with('role.reglasSistema', 'reglasSistema')->orderBy('name')->get()
            ->filter(fn (User $cuenta) => $this->puede($cuenta, 'compras') && $this->puede($cuenta, 'consolidados'));
    }

    public function inspecciones(User $usuario, string $permiso = 'inspecciones'): Builder
    {
        $this->autorizar($usuario, $permiso);
        $propio = $this->permanente($usuario, $permiso) && $this->permanente($usuario, 'inspecciones');
        if ($propio && $this->centralRequerimientos($usuario)) {
            return Inspeccion::query();
        }

        return Inspeccion::where(function (Builder $q) use ($usuario, $propio, $permiso) {
            $q->whereRaw('1 = 0');
            if ($propio) {
                $q->orWhere(fn (Builder $scope) => $this->limitarInspecciones($scope, $usuario, $this->regiones($usuario)));
            }
            foreach ($this->delegaciones->vigentes($usuario, 'flujo.'.$permiso) as $delegacion) {
                if (in_array('flujo.inspecciones', $delegacion->permisos, true) && $this->permanente($delegacion->titular, 'inspecciones')) {
                    $q->orWhere(fn (Builder $scope) => $this->limitarInspecciones($scope, $delegacion->titular, $this->delegaciones->regiones($delegacion), $usuario->id));
                }
            }
        });
    }

    private function limitarInspecciones(Builder $consulta, User $usuario, Builder|array $regiones, ?int $sustituto = null): Builder
    {
        if ($usuario->rolOperativo() !== 5) {
            return $consulta->whereIn('region_id', $regiones)
                ->when($usuario->rolOperativo() === 3, fn ($q) => $q->whereIn('supervisor_id', array_filter([$usuario->id, $sustituto])));
        }

        return $consulta->where(function (Builder $q) use ($usuario, $regiones, $sustituto) {
            $q->where(fn (Builder $legado) => $legado->whereIn('inspecciones.region_id', $regiones)
                ->where(fn (Builder $origen) => $origen->whereNull('inspecciones.coordinador_id')->orWhereNotExists($this->reglaDeInspeccion())));
            $q->orWhere(fn (Builder $propia) => $propia->where('inspecciones.coordinador_id', $usuario->id)
                ->whereExists($this->reglaDeInspeccion())
                ->whereIn('inspecciones.region_id', $sustituto !== null ? $regiones : Region::where('activa', true)->select('id')));
        });
    }

    private function reglaDeInspeccion(): \Illuminate\Database\Query\Builder
    {
        return DB::table('region_proceso_coordinador as rpc')->select('rpc.region_id')
            ->whereColumn('rpc.region_id', 'inspecciones.region_id')->whereColumn('rpc.proceso_id', 'inspecciones.proceso_id');
    }

    private function inspeccionDelConsolidado(Builder $consulta): Builder
    {
        // La titularidad del consolidado se comprueba antes de aceptar esta asociación histórica.
        return $consulta->whereExists($this->reglaDeInspeccion())
            ->whereIn('inspecciones.region_id', Region::where('activa', true)->select('id'));
    }

    public function consolidados(User $usuario, string $permiso = 'consolidados'): Builder
    {
        $this->autorizar($usuario, $permiso);
        $propio = $this->permanente($usuario, $permiso) && $this->permanente($usuario, 'consolidados');
        if ($propio && $this->centralRequerimientos($usuario) && !in_array($permiso, ['revisar', 'ajustar', 'agregar_colaboradores', 'aprobar'], true)) {
            return Consolidado::query();
        }

        return Consolidado::where(function (Builder $q) use ($usuario, $permiso, $propio) {
            $q->whereRaw('1 = 0');
            if ($propio) {
                $q->orWhere(fn (Builder $scope) => $this->limitarConsolidados($scope, $usuario, $this->regiones($usuario), porProceso: $usuario->rolOperativo() === 5));
            }
            foreach ($this->delegaciones->vigentes($usuario, 'flujo.'.$permiso) as $delegacion) {
                if (in_array('flujo.consolidados', $delegacion->permisos, true) && $this->permanente($delegacion->titular, 'consolidados')) {
                    $q->orWhere(fn (Builder $scope) => $this->limitarConsolidados($scope, $delegacion->titular, $this->delegaciones->regiones($delegacion)));
                }
            }
        });
    }

    private function limitarConsolidados(Builder $consulta, User $usuario, Builder|array $regiones, bool $porProceso = false): Builder
    {
        $consulta->where('coordinador_id', $usuario->id)->where('estado', '!=', 'borrador')
            ->where(fn (Builder $q) => $q->has('inspecciones')->orHas('participantes'));
        if (!$porProceso) {
            return $consulta->whereDoesntHave('inspecciones', fn (Builder $i) => $i->whereNotIn('inspecciones.region_id', $regiones))
                ->whereDoesntHave('participantes', fn (Builder $p) => $p->whereNotIn('region_id', $regiones));
        }

        return $consulta->whereDoesntHave('inspecciones', fn (Builder $i) => $i->whereNot(fn (Builder $alcance) => $alcance
            ->where(fn (Builder $legado) => $legado->whereIn('inspecciones.region_id', $regiones))
            ->orWhere(fn (Builder $asignada) => $this->inspeccionDelConsolidado($asignada))))
            ->whereDoesntHave('participantes', fn (Builder $p) => $p->whereNotIn('region_id', $regiones)
                ->whereNotExists($this->inspeccionDelConsolidado(Inspeccion::query())
                    ->join('consolidado_inspeccion as ci', 'ci.inspeccion_id', '=', 'inspecciones.id')
                    ->whereColumn('ci.consolidado_id', 'consolidado_colaboradores.consolidado_id')
                    ->whereColumn('inspecciones.region_id', 'consolidado_colaboradores.region_id')->select('ci.inspeccion_id')->toBase()));
    }

    public function regiones(User $usuario, ?string $permiso = null): Builder
    {
        $delegadas = $permiso === null ? [] : $this->delegaciones->vigentes($usuario, 'flujo.'.$permiso)
            ->filter(fn ($fila) => $permiso !== 'capturar' || in_array('flujo.inspecciones', $fila->permisos, true))
            ->filter(fn ($fila) => $permiso !== 'capturar' || $this->permanente($fila->titular, 'inspecciones'))
            ->flatMap(fn ($fila) => $this->delegaciones->regiones($fila))->unique()->all();

        return Region::query()->where('activa', true)->select('regiones.id')->where(function (Builder $q) use ($usuario, $permiso, $delegadas) {
            $q->whereIn('regiones.id', $delegadas);
            if ($permiso === null || ($this->permanente($usuario, $permiso) && $this->permanente($usuario, 'inspecciones'))) {
                $q->orWhereIn('regiones.id', $this->delegaciones->regionesTitular($usuario));
            }
        });
    }

    public function registrarCaptura(User $usuario, int $region, int $inspeccion): void
    {
        if (!$this->permanente($usuario, 'capturar') || !$this->permanente($usuario, 'inspecciones') || !$this->regiones($usuario)->whereKey($region)->exists()) {
            $delegacion = $this->delegaciones->vigentes($usuario, 'flujo.capturar', bloquear: true)->first(fn ($fila) =>
                in_array('flujo.inspecciones', $fila->permisos, true) && $this->permanente($fila->titular, 'inspecciones')
                && in_array($region, $this->delegaciones->regiones($fila), true));
            abort_unless($delegacion, 403);
            $this->delegaciones->registrar($delegacion, 'flujo.capturar', $inspeccion);
        }
    }

    public function regionesRevision(User $usuario, Consolidado $consolidado, string $permiso): array
    {
        if ((int) $consolidado->coordinador_id === (int) $usuario->id && $this->permanente($usuario, $permiso)) {
            $regiones = $this->delegaciones->regionesTitular($usuario);
            if ($usuario->rolOperativo() === 5) {
                $porProceso = $this->inspeccionDelConsolidado($consolidado->inspecciones()->getQuery())->pluck('inspecciones.region_id');
                $regiones = array_values(array_unique([...$regiones, ...$porProceso->map(fn ($id) => (int) $id)->all()]));
            }

            return $regiones;
        }

        $ids = $consolidado->inspecciones()->pluck('inspecciones.region_id')->merge($consolidado->participantes()->pluck('region_id'));
        $mutacion = request()->isMethod('POST');
        $delegacion = $this->delegaciones->vigentes($usuario, 'flujo.'.$permiso, bloquear: $mutacion)->first(fn ($fila) =>
            (int) $fila->titular_id === (int) $consolidado->coordinador_id && in_array('flujo.consolidados', $fila->permisos, true)
            && $ids->diff($this->delegaciones->regiones($fila))->isEmpty());
        abort_unless($delegacion, 403);
        if ($mutacion) {
            $this->delegaciones->registrar($delegacion, 'flujo.'.$permiso, $consolidado->id);
        }

        return $this->delegaciones->regiones($delegacion);
    }
}
