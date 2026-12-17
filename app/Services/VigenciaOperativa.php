<?php

namespace App\Services;

use App\Models\AsignacionInventario;
use App\Models\Bodega;
use App\Models\Consolidado;
use App\Models\Inspeccion;
use App\Models\DespachoRegional;
use App\Models\Operacion;
use App\Models\Producto;
use App\Models\Region;
use App\Models\Role;
use App\Models\User;
use App\Sistema\Ajustes;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class VigenciaOperativa
{
    /** Usar dentro de la transacción que crea la operación o la relación. */
    public function bodegas(array $ids, string $campo = 'bodega_id', bool $bloquear = true): void
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            return;
        }
        $filas = Bodega::whereKey($ids)->orderBy('id')->when($bloquear, fn ($q) => $q->lockForUpdate())->get(['id', 'activo']);
        if ($filas->count() !== count($ids) || $filas->contains('activo', false)) {
            $this->impedir($campo, 'Selecciona únicamente bodegas activas.');
        }
    }

    public function productos(array $codigos, string $campo = 'producto_codigo', bool $bloquear = true): void
    {
        $codigos = array_values(array_unique($codigos));
        if ($codigos === []) {
            return;
        }
        $filas = Producto::whereKey($codigos)->orderBy('codigo')->when($bloquear, fn ($q) => $q->lockForUpdate())->get(['codigo', 'activo']);
        if ($filas->count() !== count($codigos) || $filas->contains('activo', false)) {
            $this->impedir($campo, 'Selecciona únicamente productos activos.');
        }
    }

    public function regiones(array $ids, string $campo = 'region_id', bool $bloquear = true): void
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            return;
        }
        $regiones = Region::whereKey($ids)->orderBy('id')->when($bloquear, fn ($q) => $q->lockForUpdate())->get(['id', 'activa']);
        if ($regiones->count() !== count($ids) || $regiones->contains(fn ($region) => !$region->activa)) {
            $this->impedir($campo, 'Selecciona únicamente regiones activas.');
        }
    }

    public function inactivarBodega(Bodega $bodega): void
    {
        $id = $bodega->id;
        $motivo = match (true) {
            (int) app(BodegaAccessService::class)->principal()?->id === $id => 'Selecciona otra bodega principal antes de desactivar esta.',
            $bodega->inventarios()->where('cantidad', '>', 0)->exists() => 'Resuelve las existencias de la bodega antes de desactivarla.',
            $this->trasladosPendientes()->where(fn ($q) => $q->where('bodega_origen_id', $id)->orWhere('bodega_destino_id', $id))->exists()
                => 'Resuelve los traslados pendientes de la bodega.',
            $this->despachosAbiertos()->where(fn ($q) => $q->where('bodega_id', $id)->orWhere('bodega_destino_id', $id))->exists()
                => 'Completa la recepción de los despachos regionales y resuelve sus diferencias.',
            $this->comprasPendientes()->where('c.bodega_id', $id)->exists() => 'Completa las recepciones de proveedor pendientes de esta bodega.',
            DB::table('bajas_personal')->where('bodega_id', $id)->where('estado', 'pendiente')->exists() => 'Resuelve las devoluciones por baja pendientes.',
            AsignacionInventario::custodiaAbierta()->where('bodega_id', $id)->exists()
                || DB::table('vehiculo_producto_asignaciones')->where('bodega_id', $id)->where('activa', true)->exists()
                || $this->entregasAbiertas()->whereHas('asignaciones', fn ($q) => $q->where('bodega_id', $id))->exists()
                => 'Resuelve las custodias o entregas pendientes de esta bodega.',
            User::where('bodega_id', $id)->where('acceso_activo', true)->exists()
                || DB::table('bodega_usuario_operativa as r')->join('users as u', 'u.id', '=', 'r.user_id')
                    ->where('u.acceso_activo', true)->where('r.bodega_id', $id)->exists()
                => 'Reasigna las cuentas y las relaciones operativas que usan esta bodega.',
            default => null,
        };
        if ($motivo !== null) {
            $this->impedir('activo', $motivo);
        }
    }

    public function inactivarProducto(Producto $producto): void
    {
        $codigo = $producto->codigo;
        $pendientes = $this->trasladosPendientes()->whereHas('detalles', fn ($q) => $q->where('producto_codigo', $codigo))->exists()
            || $this->comprasPendientes()->where('d.producto_codigo', $codigo)->exists()
            || $this->despachosAbiertos()->whereHas('lineas.asignacion', fn ($q) => $q->where('producto_codigo', $codigo))->exists()
            || Inspeccion::whereDoesntHave('consolidados')->whereHas('lineas', fn ($q) => $q->where('producto_codigo', $codigo)->where('cantidad', '>', 0))->exists()
            || Consolidado::where('estado', '!=', 'cerrado')->whereHas('lineas', fn ($q) => $q->where('producto_codigo', $codigo)->where('cantidad', '>', 0))->exists()
            || $this->entregasAbiertas()->whereHas('asignaciones', fn ($q) => $q->where('producto_codigo', $codigo))->exists();
        if ($pendientes || AsignacionInventario::custodiaAbierta()->where('producto_codigo', $codigo)->exists()
            || DB::table('vehiculo_producto_asignaciones')->where('producto_codigo', $codigo)->where('activa', true)->exists()) {
            $this->impedir('activo', 'Resuelve las custodias, requerimientos o movimientos pendientes de este producto.');
        }
    }

    public function inactivarRegion(Region $region): void
    {
        $id = $region->id;
        $responsables = User::where('acceso_activo', true)->where(fn ($q) => $q->whereKey($region->coordinador_id ?? 0)
            ->orWhereHas('regionesOperativas', fn ($r) => $r->whereKey($id))
            ->orWhereIn('id', DB::table('region_coordinador_operativo')->where('region_id', $id)->select('user_id'))
            ->orWhereIn('id', DB::table('region_proceso_coordinador as rpc')->join('procesos_inspeccion as p', 'p.id', '=', 'rpc.proceso_id')
                ->where('rpc.region_id', $id)->where('p.activo', true)->select('rpc.coordinador_id')))->exists();
        if ($responsables || $this->despachosAbiertos()->where('region_id', $id)->exists()
            || Consolidado::where('estado', '!=', 'cerrado')->whereHas('participantes', fn ($q) => $q->where('region_id', $id))->exists()
            || Inspeccion::where('region_id', $id)->whereDoesntHave('consolidados')->whereHas('lineas')->exists()
            || DB::table('bajas_personal')->where('region_id', $id)->where('estado', 'pendiente')->exists()
            || $this->entregasAbiertas()->whereHas('asignaciones.colaborador', fn ($q) => $q->where('region_id', $id))->exists()) {
            $this->impedir('activa', 'Resuelve las operaciones pendientes y reasigna o retira los responsables antes de desactivar esta región.');
        }
    }

    public function inactivarRol(Role $rol): void
    {
        if ($rol->usuarios()->where('acceso_activo', true)->exists()) {
            $this->impedir('activo', 'Asigna otro rol a las cuentas activas antes de desactivar este rol.');
        }
    }

    public function inactivarCuenta(User $usuario): void
    {
        $id = $usuario->id;
        $central = (int) app(Ajustes::class)->general('responsable_central_id') === $id;
        if ($central
            || $this->comprasPendientes()->where('c.responsable_id', $id)->exists()
            || $this->entregasAbiertas()->where('responsable_entrega_id', $id)->exists()
            || Consolidado::whereIn('estado', ['enviado', 'revision', 'correccion'])->where('coordinador_id', $id)->exists()
            || $this->despachosAbiertos()->where('enviado_por', $id)->exists()
            || DB::table('cortes_requerimientos')->where('operador_id', $id)->where('estado', 'borrador')->exists()
            || Region::where('activa', true)->where('coordinador_id', $id)->exists()
            || ($usuario->rolOperativo() === 5 && DB::table('region_proceso_coordinador as rpc')
                ->join('procesos_inspeccion as p', 'p.id', '=', 'rpc.proceso_id')->join('regiones as r', 'r.id', '=', 'rpc.region_id')
                ->where('rpc.coordinador_id', $id)->where('p.activo', true)->where('r.activa', true)->exists())
            || ($usuario->rolOperativo() === 2 && $usuario->supervisoresAsignados()->where('users.acceso_activo', true)->exists())
            || ($usuario->rolOperativo() === 5 && User::where('coordinador_id', $id)->where('acceso_activo', true)->exists())) {
            $this->impedir('activo', 'Reasigna las responsabilidades operativas o completa las operaciones pendientes antes de desactivar la cuenta.');
        }
    }

    private function trasladosPendientes()
    {
        return Operacion::where('tipo', Operacion::TIPO_TRASLADO)->where('estado', Operacion::ESTADO_PENDIENTE);
    }

    private function despachosAbiertos()
    {
        return DespachoRegional::where(fn ($q) => $q->whereNull('recibido_en')
            ->orWhereHas('lineas', fn ($l) => $l->whereNull('condicion')->orWhere('condicion', '!=', 'recibido')));
    }

    private function comprasPendientes()
    {
        return DB::table('compras as c')->join('compra_detalles as d', 'd.compra_id', '=', 'c.id')
            ->whereColumn('d.cantidad_recibida', '<', 'd.cantidad');
    }

    private function entregasAbiertas()
    {
        return \App\Models\EntregaInventario::where('control_documental', true)
            ->where(fn ($q) => $q->whereNull('recibida_en')->orWhereDoesntHave('documentos', fn ($d) => $d->where('tipo_documento', 'asignacion_firmada')));
    }

    private function impedir(string $campo, string $motivo): never
    {
        throw ValidationException::withMessages([$campo => $motivo]);
    }
}
