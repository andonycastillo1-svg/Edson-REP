<?php

namespace App\Services;

use App\Models\Inspeccion;
use App\Models\ProcesoInspeccion;
use App\Models\Region;
use App\Models\User;
use App\Sistema\Auditoria;
use App\Sistema\Permisos;
use App\Sistema\Seguridad;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RegionesCoordinacion
{
    public function opciones(array $ids, bool $bloquear = false, bool $paraCaptura = false): Collection
    {
        $consulta = Region::whereKey(array_unique($ids))->orderBy('id');
        $filas = ($bloquear ? $consulta->lockForUpdate() : $consulta)->get();
        $consulta = DB::table('region_coordinador_operativo')->whereIn('region_id', $filas->modelKeys())
            ->orderBy('region_id')->orderBy('user_id');
        $adicionales = ($bloquear ? $consulta->lockForUpdate() : $consulta)->get();
        $idsUsuarios = $filas->pluck('coordinador_id')->merge($adicionales->pluck('user_id'))->filter()->unique()->all();
        $activos = $this->coordinadores($idsUsuarios, $bloquear, $paraCaptura);
        $asignaciones = $adicionales->groupBy('region_id');

        return $filas->mapWithKeys(fn (Region $region) => [
            $region->id => !$region->activa ? collect() : collect([$region->coordinador_id])
                ->merge($asignaciones->get($region->id, collect())->pluck('user_id'))
                ->filter()->unique()->map(fn ($id) => $activos->get($id))->filter()->values(),
        ]);
    }

    public function coordinadores(?array $ids = null, bool $bloquear = false, bool $paraCaptura = true): Collection
    {
        $consulta = User::deAmbito(5)->when($ids !== null, fn ($q) => $q->whereKey($ids))->orderBy('id');
        $permisos = app(Permisos::class);

        return ($bloquear ? $consulta->lockForUpdate() : $consulta)->with('role.reglasSistema', 'reglasSistema')->get()
            ->filter(fn (User $usuario) => $permisos->permite($usuario, 'flujo.consolidados') && $permisos->permite($usuario, 'flujo.revisar')
                && (!$paraCaptura || $permisos->permite($usuario, 'flujo.aprobar')))
            ->keyBy('id');
    }

    public function matriz(Collection $regiones, Collection $procesos, Collection $habilitados): Collection
    {
        $reglas = DB::table('region_proceso_coordinador')->whereIn('region_id', $regiones->pluck('id'))
            ->whereIn('proceso_id', $procesos->pluck('id'))->get()->keyBy(fn ($fila) => "$fila->region_id/$fila->proceso_id");
        $nombres = User::whereKey($reglas->pluck('coordinador_id')->merge($regiones->pluck('coordinador_id'))->filter()->unique()->all())
            ->pluck('name', 'id');

        return $regiones->mapWithKeys(fn (Region $region) => [$region->id => $procesos->mapWithKeys(function (ProcesoInspeccion $proceso) use ($region, $reglas, $nombres, $habilitados) {
            $explicito = $reglas->get("$region->id/$proceso->id")?->coordinador_id;
            $id = $explicito ?? $region->coordinador_id;

            return [$proceso->id => (object) [
                'id' => $id, 'nombre' => $nombres->get($id, 'Sin responsable'),
                'habilitado' => $habilitados->has($id), 'heredado' => $id !== null && $explicito === null,
            ]];
        })]);
    }

    public function formulario(): array
    {
        $regiones = Region::where('activa', true)->orderBy('nombre')->get();
        $procesos = ProcesoInspeccion::where('activo', true)->orderBy('nombre')->get();

        return ['regiones' => $regiones, 'procesos' => $procesos, 'matriz' => $this->matriz($regiones, $procesos, $this->coordinadores())];
    }

    public function responsabilidades(User $usuario): Collection
    {
        $regiones = Region::where('coordinador_id', $usuario->id)
            ->orWhereIn('id', DB::table('region_proceso_coordinador')->where('coordinador_id', $usuario->id)->select('region_id'))
            ->orderBy('nombre')->get();
        $procesos = ProcesoInspeccion::orderBy('nombre')->get();
        $matriz = $this->matriz($regiones, $procesos, $this->coordinadores([$usuario->id]));

        return $regiones->flatMap(fn (Region $region) => $procesos
            ->filter(fn (ProcesoInspeccion $proceso) => (int) $matriz[$region->id][$proceso->id]->id === (int) $usuario->id)
            ->map(fn (ProcesoInspeccion $proceso) => [
                'region' => $region->nombre, 'proceso' => $proceso->nombre, 'vigente' => $region->activa && $proceso->activo
                    && $matriz[$region->id][$proceso->id]->habilitado,
                'heredado' => $matriz[$region->id][$proceso->id]->heredado,
            ]));
    }

    public function paraProceso(int $regionId, int $procesoId): User
    {
        $region = Region::whereKey($regionId)->lockForUpdate()->firstOrFail();
        $id = DB::table('region_proceso_coordinador')->where('region_id', $regionId)
            ->where('proceso_id', $procesoId)->lockForUpdate()->value('coordinador_id') ?? $region->coordinador_id;
        $responsable = $region->activa && $id ? $this->coordinadores([(int) $id], bloquear: true)->get($id) : null;
        if (!$responsable) {
            throw ValidationException::withMessages(['region_id' =>
                "No hay un coordinador válido para este proceso en {$region->nombre}. Solicita a Administración revisar Catálogos operativos."]);
        }

        return $responsable;
    }

    public static function reglasProcesos(bool $admite = true): array
    {
        return [
            'procesos_coordinacion' => [$admite ? 'sometimes' : 'prohibited', 'array', 'list', 'max:200'],
            'procesos_coordinacion.*' => ['required', 'string', 'distinct', 'regex:/\A[1-9][0-9]{0,17}\/[1-9][0-9]{0,17}\/[0-9]{1,18}\z/'],
            'confirmar_coordinacion' => [$admite ? 'sometimes' : 'prohibited', 'boolean'],
        ];
    }

    public function guardarProcesos(User $actor, User $usuario, array $datos): void
    {
        $seleccion = [];
        foreach ($datos['procesos_coordinacion'] ?? [] as $valor) {
            [$region, $proceso, $esperado] = array_map('intval', explode('/', $valor));
            $clave = "$region/$proceso";
            if (isset($seleccion[$clave])) {
                throw ValidationException::withMessages(['procesos_coordinacion' => 'Selecciona cada combinación de región y proceso una sola vez.']);
            }
            $seleccion[$clave] = [$region, $proceso, $esperado];
        }
        ksort($seleccion, SORT_NATURAL);
        foreach ($seleccion as [$region, $proceso, $esperado]) {
            $this->configurarProceso($region, $proceso, $usuario->id, $actor, $esperado, (bool) ($datos['confirmar_coordinacion'] ?? false));
        }
    }

    public function configurarProceso(int $regionId, int $procesoId, int $coordinadorId, User $actor, int $esperado, bool $confirmado): void
    {
        DB::transaction(function () use ($regionId, $procesoId, $coordinadorId, $actor, $esperado, $confirmado) {
            app(Seguridad::class)->bloquear();
            $region = Region::whereKey($regionId)->lockForUpdate()->first();
            $proceso = ProcesoInspeccion::whereKey($procesoId)->lockForUpdate()->first();
            $clave = ['region_id' => $regionId, 'proceso_id' => $procesoId];
            $consulta = DB::table('region_proceso_coordinador')->where($clave);
            $antes = $consulta->lockForUpdate()->first();
            if (!$region?->activa || !$proceso?->activo || !$this->coordinadores([$coordinadorId], bloquear: true)->has($coordinadorId)) {
                throw ValidationException::withMessages(['coordinador_id' =>
                    'Selecciona una región y proceso activos y un coordinador habilitado para revisar y aprobar.']);
            }
            $actual = (int) ($antes?->coordinador_id ?? $region->coordinador_id);
            if ($actual === $coordinadorId && $antes) {
                return;
            }
            if ($actual !== $esperado) {
                throw ValidationException::withMessages(['confirmar_coordinacion' => "Cambió el responsable de {$region->nombre} · {$proceso->nombre}. Recarga el formulario."]);
            }
            if ($actual && $actual !== $coordinadorId) {
                if ($actor->rolOperativo() === 4 && !app(Seguridad::class)->puedeGestionar($actor, User::findOrFail($actual))) {
                    throw ValidationException::withMessages(['procesos_coordinacion' => 'Administración debe autorizar el cambio del responsable que ya está asignado.']);
                }
                if (!$confirmado) {
                    throw ValidationException::withMessages(['confirmar_coordinacion' => "Confirma el cambio de responsable de {$region->nombre} · {$proceso->nombre}."]);
                }
            }
            $consulta->updateOrInsert($clave, ['coordinador_id' => $coordinadorId,
                'created_at' => $antes?->created_at ?? now(), 'updated_at' => now()]);
            app(Auditoria::class)->registrar('flujo', 'coordinacion_proceso', "$regionId/$procesoId",
                $clave + ['coordinador_id' => $actual ?: null, 'regla_explicita' => $antes !== null],
                $clave + ['coordinador_id' => $coordinadorId, 'regla_explicita' => true]);
        }, 3);
    }

    public function porInspeccion(Collection $inspecciones, bool $bloquear = false, bool $conservarResponsable = true, ?int $titular = null): Collection
    {
        $regiones = $inspecciones->pluck('region_id')->unique()->all();
        $legado = $this->opciones($regiones, $bloquear);
        $activas = Region::whereKey($regiones)->where('activa', true)->pluck('id')->flip();
        $consulta = DB::table('region_proceso_coordinador')->whereIn('region_id', $regiones)
            ->whereIn('proceso_id', $inspecciones->pluck('proceso_id')->filter()->unique())->orderBy('region_id')->orderBy('proceso_id');
        $reglas = ($bloquear ? $consulta->lockForUpdate() : $consulta)->get()->keyBy(fn ($fila) => "$fila->region_id/$fila->proceso_id");
        $registrados = $conservarResponsable ? $inspecciones->pluck('coordinador_id')->push($titular)->filter() : collect();
        $candidatos = $this->coordinadores($reglas->pluck('coordinador_id')->merge($registrados)->unique()->all(), $bloquear, paraCaptura: false);

        return $inspecciones->mapWithKeys(function (Inspeccion $fila) use ($reglas, $legado, $activas, $candidatos, $conservarResponsable, $titular) {
            $regla = $reglas->get("$fila->region_id/$fila->proceso_id");
            if (!$regla) {
                return [$fila->id => $legado->get($fila->region_id, collect())];
            }
            $ids = $conservarResponsable ? [$fila->coordinador_id, $titular, $regla->coordinador_id] : [$regla->coordinador_id];

            return [$fila->id => $activas->has($fila->region_id)
                ? collect($ids)->filter()->unique()->map(fn ($id) => $candidatos->get($id))->filter()->values()
                : collect()];
        });
    }

    public function paraConsolidado(Collection $inspecciones, Collection $regiones, bool $bloquear = false, bool $conservarResponsable = true, ?int $titular = null): Collection
    {
        $otras = $regiones->diff($inspecciones->pluck('region_id'))->unique()->all();
        $opciones = $this->porInspeccion($inspecciones, $bloquear, $conservarResponsable, $titular)->values()
            ->concat($this->opciones($otras, $bloquear)->values());

        return $opciones->first()?->filter(fn (User $usuario) => $opciones->every(fn ($grupo) => $grupo->contains('id', $usuario->id))) ?? collect();
    }

    public function guardarAdicionales(User $usuario, array $ids): void
    {
        if (!User::deAmbito(5)->whereKey($usuario->id)->exists()) {
            throw ValidationException::withMessages(['coordinacion' => 'Selecciona una cuenta activa de coordinación.']);
        }
        $consulta = DB::table('region_coordinador_operativo')->where('user_id', $usuario->id);
        $antes = $consulta->orderBy('region_id')->pluck('region_id')->all();
        $regiones = Region::whereKey(array_unique([...$antes, ...$ids]))->orderBy('id')->lockForUpdate()->get();
        if ($regiones->whereIn('id', $ids)->where('activa', false)->isNotEmpty()) {
            throw ValidationException::withMessages(['coordinacion' => 'Selecciona únicamente regiones activas.']);
        }
        $ids = array_values(array_unique([...$ids, ...$regiones->where('activa', false)->whereIn('id', $antes)->modelKeys()]));
        $consulta->whereNotIn('region_id', $ids)->delete();
        $altas = array_diff($ids, $antes);
        if ($altas !== []) {
            DB::table('region_coordinador_operativo')->insert(array_map(fn ($id) => [
                'region_id' => $id, 'user_id' => $usuario->id, 'created_at' => now(), 'updated_at' => now(),
            ], $altas));
        }
        app(\App\Sistema\Auditoria::class)->registrar('seguridad', 'actualizar_coordinacion_adicional', $usuario->id,
            ['regiones' => $antes], ['regiones' => $ids]);
    }

    public function guardarUsuario(User $actor, User $usuario, array $datos, ?int $ambitoAnterior = null): void
    {
        $ambito = $usuario->rolOperativo();
        if ($ambito === 5) {
            $this->guardarProcesos($actor, $usuario, $datos);
        }
        if ($ambitoAnterior === 5 && $ambito !== 5) {
            foreach ($usuario->regionesCoordinadas()->orderBy('id')->lockForUpdate()->get() as $region) {
                $this->cambiarResponsable($region, null, $actor);
            }
        }
        if (!isset($datos['configurar_regiones']) && !array_key_exists('regiones', $datos) && $ambito === $ambitoAnterior) {
            return;
        }
        $ids = array_map('intval', $datos['regiones'] ?? []);
        if ($ambito === 5) {
            if (isset($datos['configurar_regiones']) || array_key_exists('regiones', $datos)) {
                $this->asignar($actor, $usuario, $ids, (bool) ($datos['reasignar_regiones'] ?? false));
            }
        }
        if (!in_array($ambito, [2, 3], true)) {
            $ids = [];
        }
        app(VigenciaOperativa::class)->regiones($ids, 'regiones');
        $antes = $usuario->regionesOperativas()->orderBy('regiones.id')->pluck('regiones.id')->map(fn ($id) => (int) $id)->all();
        if ($ambito === $ambitoAnterior) {
            $ids = array_unique([...$ids, ...Region::whereKey($antes)->where('activa', false)->pluck('id')->map(fn ($id) => (int) $id)->all()]);
        }
        sort($ids);
        if ($antes !== $ids) {
            $usuario->regionesOperativas()->sync($ids);
            app(\App\Sistema\Auditoria::class)->registrar('seguridad', 'actualizar_regiones_operativas', $usuario->id,
                ['regiones' => $antes, 'ambito' => $ambitoAnterior], ['regiones' => $ids, 'ambito' => $ambito]);
        }
    }

    public function asignar(User $actor, User $coordinador, array $ids, bool $reasignar): void
    {
        DB::transaction(function () use ($actor, $coordinador, $ids, $reasignar) {
            app(\App\Sistema\Seguridad::class)->bloquear();
            abort_unless(User::deAmbito(5)->whereKey($coordinador->id)->exists(), 404);
            $regiones = Region::where(fn ($q) => $q->where('coordinador_id', $coordinador->id)->orWhereIn('id', $ids))
                ->orderBy('id')->lockForUpdate()->get();
            foreach ($regiones as $region) {
                $elegida = in_array((int) $region->id, $ids, true);
                $nuevo = $elegida ? $coordinador->id : null;
                if ($elegida && !$region->activa) {
                    throw ValidationException::withMessages(['regiones' => 'Activa '.$region->nombre.' antes de asignarle un coordinador.']);
                }
                if ($elegida && $region->coordinador_id && (int) $region->coordinador_id !== (int) $coordinador->id) {
                    $seguridad = app(\App\Sistema\Seguridad::class);
                    if ($actor->rolOperativo() === 4 && !$seguridad->puedeGestionar($actor, User::findOrFail($region->coordinador_id))) {
                        throw ValidationException::withMessages(['regiones' => 'Administración debe autorizar el cambio de responsable de '.$region->nombre.'.']);
                    }
                    if (!$reasignar) {
                        throw ValidationException::withMessages(['regiones' => $region->nombre.' ya tiene responsable. Confirma la reasignación.']);
                    }
                }
                if (!$region->activa || $region->coordinador_id == $nuevo) {
                    continue;
                }
                $this->cambiarResponsable($region, $nuevo, $actor);
            }
        }, 3);
    }

    private function cambiarResponsable(Region $region, ?int $nuevo, User $actor): void
    {
        DB::table('region_coordinador_historial')->insert([
            'region_id' => $region->id, 'anterior_id' => $region->coordinador_id, 'coordinador_id' => $nuevo,
            'user_id' => $actor->id, 'created_at' => now(),
        ]);
        $region->coordinador_id = $nuevo;
        $region->save();
    }
}
