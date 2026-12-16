<?php

namespace App\Services\Apertura;

use App\Models\Colaborador;
use App\Models\Producto;
use App\Models\User;
use App\Services\AccesoInventarioOperativo;
use App\Services\BodegaAccessService;
use App\Services\VigenciaOperativa;
use App\Sistema\Auditoria;
use App\Sistema\Permisos;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AperturaInventario
{
    public function __construct(
        private ArchivoApertura $archivo,
        private Permisos $permisos,
        private AccesoInventarioOperativo $acceso,
        private VigenciaOperativa $vigencia,
        private BodegaAccessService $bodegas,
        private RegistrarApertura $registro,
        private Auditoria $auditoria,
    ) {}

    /** Sin huella se ejecutan únicamente lecturas. Cada instalación admite una apertura integral. */
    public function procesar(string $ruta, ?string $confirmacion = null): array
    {
        $actor = auth()->user();
        if (! $actor || ! $this->permisos->esSuperadministrador($actor)) {
            throw new AuthorizationException;
        }
        $filas = collect($this->archivo->leer($ruta));
        $unidades = (bool) config('inventario.seguimiento_unidades');
        $huella = hash('sha256', json_encode([$unidades, $filas], JSON_THROW_ON_ERROR));
        if ($confirmacion !== null && ! hash_equals($huella, $confirmacion)) {
            throw ValidationException::withMessages(['archivo' => 'La huella no coincide. Repite la simulación y revisa el archivo y la modalidad.']);
        }
        $resumen = [
            'huella' => $huella, 'por_unidad' => $unidades,
            'disponibles' => $filas->where('tipo', 'disponible')->sum('cantidad'),
            'asignadas' => $filas->where('tipo', 'asignado')->sum('cantidad'),
        ];

        $desglose = $filas->groupBy(fn ($fila) => $fila['bodega_id'].' / '.$fila['condicion'].' / '.$fila['tipo'])
            ->map(fn ($grupo) => $grupo->sum('cantidad'))->sortKeys()->all();

        return DB::transaction(function () use ($actor, $confirmacion, $filas, $resumen) {
            $aplicar = $confirmacion !== null;
            $mutex = DB::table('sistema_ajustes')->where('clave', 'seguridad.mutex');
            if (! ($aplicar ? $mutex->lockForUpdate() : $mutex)->first()) {
                throw ValidationException::withMessages(['sistema' => 'Falta el bloqueo de seguridad de la instalación.']);
            }
            $consulta = User::whereKey($actor->id);
            $usuario = ($aplicar ? $consulta->lockForUpdate() : $consulta)->firstOrFail();
            if (! $this->permisos->esSuperadministrador($usuario)
                || ! $this->permisos->permite($usuario, 'inventario.entrada')
                || ! $this->permisos->permite($usuario, 'flujo.importar')
                || ! $this->permisos->permite($usuario, 'asignaciones.crear')) {
                throw new AuthorizationException;
            }

            $anterior = DB::table('inventario_aperturas')->first();
            if ($anterior) {
                if (hash_equals($anterior->huella, $resumen['huella'])) {
                    return $resumen + ['estado' => 'ya aplicada'];
                }
                throw ValidationException::withMessages(['archivo' => 'Esta instalación ya tiene otra apertura. No se combinarán saldos.']);
            }

            $this->validarReferencias($filas, $usuario, $aplicar);
            if ($this->bodegas->tieneHistorialOperativo()) {
                throw ValidationException::withMessages(['inventario' => 'La instalación ya tiene historial operativo.']);
            }
            foreach (['inventarios', 'inventario_lotes_operativos', 'inventario_existencias', 'asignaciones_inventarios',
                'entregas_inventario', 'asignacion_periodos', 'vehiculo_producto_asignaciones'] as $tabla) {
                $consulta = DB::table($tabla);
                if (($aplicar ? $consulta->lockForUpdate() : $consulta)->first()) {
                    throw ValidationException::withMessages(['inventario' => "La apertura requiere $tabla sin registros."]);
                }
            }
            if (! $aplicar) {
                return $resumen + ['estado' => 'simulación'];
            }

            DB::table('inventario_aperturas')->insert($resumen + [
                'id' => 1, 'usuario_id' => $usuario->id, 'created_at' => now(),
            ]);
            $this->registro->guardar($filas, $resumen['por_unidad']);
            $this->auditoria->registrar('inventario', 'apertura_historica', 1, null, $resumen);

            return $resumen + ['estado' => 'aplicada'];
        }, 3) + ['desglose' => $desglose];
    }

    private function validarReferencias(Collection $filas, User $actor, bool $aplicar): void
    {
        $bodegas = $filas->pluck('bodega_id')->uniqueStrict()->map(fn ($id) => (int) $id)->all();
        $codigos = $filas->pluck('producto_codigo')->uniqueStrict()->all();
        $this->vigencia->bodegas($bodegas, bloquear: $aplicar);
        $this->vigencia->productos($codigos, bloquear: $aplicar);
        $productos = Producto::whereKey($codigos)->pluck('vida_util_meses', 'codigo');
        $custodias = $filas->where('tipo', 'asignado');
        $personas = $custodias->pluck('colaborador_codigo')->uniqueStrict()->all();
        $consulta = Colaborador::whereKey($personas)->where('estado', 'Activo')->orderBy('codigo');
        $regiones = ($aplicar ? $consulta->lockForUpdate() : $consulta)->pluck('region_id', 'codigo');
        $responsables = $custodias->pluck('responsable_id')->reject(fn ($id) => $id === '')->uniqueStrict();
        if (User::whereKey($responsables->all())->count() !== $responsables->count()) {
            throw ValidationException::withMessages(['responsable' => 'Falta un usuario histórico de entrega.']);
        }
        foreach ($filas as $fila) {
            $ref = $fila['referencia'];
            if (! $productos->has($fila['producto_codigo'])) {
                throw ValidationException::withMessages(['producto' => "Producto sin coincidencia exacta en $ref."]);
            }
            if ($productos[$fila['producto_codigo']] > 0 && $fila['vida_original_meses'] === '') {
                throw ValidationException::withMessages(['vida' => "Falta la vida útil acreditada en $ref."]);
            }
            if ($fila['tipo'] === 'asignado' && ! $regiones->get($fila['colaborador_codigo'])) {
                throw ValidationException::withMessages(['colaborador' => "Colaborador inexistente, inactivo o sin región en $ref."]);
            }
        }
        $ids = $regiones->unique()->values()->all();
        $this->vigencia->regiones($ids, bloquear: $aplicar);
        $this->acceso->autorizar($actor, 'asignaciones.crear', $bodegas, $ids, bloquear: $aplicar);
    }
}
