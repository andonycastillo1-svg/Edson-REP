<?php

namespace App\Services;

use App\Models\BajaPersonal;
use App\Models\Colaborador;
use App\Models\User;
use App\Sistema\Permisos;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class AccesoBajas
{
    public function __construct(
        private readonly Permisos $permisos,
        private readonly DelegacionesOperativas $relaciones,
        private readonly AccesoInventarioOperativo $inventario,
    ) {}

    public function bodegasRecepcion(User $usuario): array
    {
        $bodegas = $this->relaciones->bodegasTitular($usuario);

        if ($usuario->rolOperativo() === 3) {
            $almacenistas = $usuario->almacenistasAsignados()->where('users.acceso_activo', true)
                ->whereHas('role', fn ($q) => $q->where('activo', true));
            $bodegas = [...$bodegas, ...(clone $almacenistas)->whereNotNull('users.bodega_id')->pluck('users.bodega_id'),
                ...DB::table('bodega_usuario_operativa')->where('opera_inventario', true)
                    ->whereIn('user_id', $almacenistas->select('users.id'))->pluck('bodega_id')];
        }

        return array_values(array_unique(array_map('intval', $bodegas)));
    }

    public function receptibles(User $usuario): Builder
    {
        return Colaborador::query()->whereIn('region_id', $this->relaciones->regionesTitular($usuario))
            ->whereHas('asignaciones', fn ($q) => $q->custodiaAbierta())
            ->whereNotIn('codigo', BajaPersonal::whereNotNull('custodia_pendiente')->select('custodia_pendiente'));
    }

    public function permiteRecepcion(User $usuario, Colaborador $colaborador): bool
    {
        return $this->permisos->permite($usuario, 'bajas.registrar')
            && $this->bodegasRecepcion($usuario) !== []
            && $this->receptibles($usuario)->whereKey($colaborador->codigo)->exists();
    }

    public function bodegasRecepcionDirecta(User $usuario, bool $bloquear = false): array
    {
        if ($usuario->rolOperativo() !== 2 || !$this->permisos->permite($usuario, 'bajas.registrar')
            || !$this->permisos->permite($usuario, 'bajas.verificar')) {
            return [];
        }

        return $this->bodegasVerificacion($usuario, $bloquear);
    }

    private function bodegasVerificacion(User $usuario, bool $bloquear = false): array
    {
        $bodegas = $this->inventario->propias($usuario, $bloquear);
        if ($usuario->rolOperativo() === 2 && $usuario->bodega_id) {
            $bodegas[] = (int) $usuario->bodega_id;
        }

        return array_values(array_unique($bodegas));
    }

    private function consultaVerificacion(Builder $query, User $usuario): void
    {
        $query->whereIn('bodega_id', $this->bodegasVerificacion($usuario));
        if ($usuario->regionesOperativas()->exists() || $usuario->rolOperativo() === 5) {
            $query->whereIn('region_id', $this->relaciones->regionesTitular($usuario));
        }
    }

    public function visibles(User $usuario): Builder
    {
        $regiones = $this->relaciones->regionesTitular($usuario);

        return BajaPersonal::query()->where(function (Builder $q) use ($usuario, $regiones) {
            $q->whereRaw('1 = 0');
            if ($this->permisos->permite($usuario, 'bajas.registrar') || $this->permisos->permite($usuario, 'bajas.consultar')) {
                $q->orWhere(fn ($rama) => $rama->whereIn('region_id', $regiones)
                    ->whereIn('bodega_id', $this->bodegasRecepcion($usuario)));
            }
            if ($this->permisos->permite($usuario, 'bajas.verificar')) {
                $q->orWhere(fn ($rama) => $this->consultaVerificacion($rama, $usuario));
            }
            if ($this->permisos->permite($usuario, 'bajas.expediente_consultar')) {
                $q->orWhere(fn ($rama) => $rama->whereIn('region_id', $regiones)->whereNotNull('verificado_en'));
            }
        });
    }

    public function puedeVerificar(User $usuario, BajaPersonal $baja, bool $bloquear = false): bool
    {
        return $baja->estado === 'pendiente' && (int) $baja->recibido_por !== $usuario->id
            && $this->permisos->permite($usuario, 'bajas.verificar')
            && in_array((int) $baja->bodega_id, $this->bodegasVerificacion($usuario, $bloquear), true)
            && ((!$usuario->regionesOperativas()->exists() && $usuario->rolOperativo() !== 5)
                || in_array((int) $baja->region_id, $this->relaciones->regionesTitular($usuario, $bloquear), true));
    }

    public function expediente(User $usuario, BajaPersonal $baja, string $permiso = 'bajas.expediente_consultar'): bool
    {
        return $baja->verificado_en !== null
            && $this->permisos->permite($usuario, 'bajas.expediente_consultar')
            && $this->permisos->permite($usuario, $permiso)
            && in_array((int) $baja->region_id, $this->relaciones->regionesTitular($usuario), true);
    }
}
