<?php

namespace App\Services;

use App\Models\AsignacionInventario;
use App\Models\BajaPersonal;
use App\Models\BajaPersonalLinea;
use App\Models\Colaborador;
use App\Models\User;
use App\Sistema\Auditoria;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DevolucionPorBaja
{
    public function __construct(
        private readonly AccesoBajas $acceso,
        private readonly ResolverCustodia $resolver,
        private readonly AsignacionVidaUtilService $vida,
        private readonly Auditoria $auditoria,
    ) {}

    public function custodia(Colaborador $colaborador, bool $bloquear = false): Collection
    {
        $consulta = $colaborador->asignaciones()->custodiaAbierta()->with(['producto', 'entrega', 'bodega'])
            ->orderBy('producto_codigo')->orderBy('id');

        return ($bloquear ? $consulta->lockForUpdate() : $consulta)->get();
    }

    private function validarCantidades(Collection $custodia, array $cantidades): void
    {
        if ($custodia->isEmpty() || array_diff(array_keys($cantidades), $custodia->modelKeys()) !== []) {
            throw ValidationException::withMessages(['articulos' => 'La custodia cambió. Revisa todos los artículos antes de continuar.']);
        }

        foreach ($custodia as $fila) {
            if (array_sum($cantidades[$fila->id] ?? []) !== $fila->cantidad_asignada) {
                throw ValidationException::withMessages([
                    'articulos.'.$fila->id => 'Clasifica todas las unidades asignadas de este producto.',
                ]);
            }
        }
    }

    public function recibir(User $usuario, Colaborador $colaborador, array $datos, bool $directa = false): BajaPersonal
    {
        abort_unless($this->acceso->permiteRecepcion($usuario, $colaborador), 403);
        $bodegaId = (int) $datos['bodega_id'];
        abort_if($directa && !in_array($bodegaId, $this->acceso->bodegasRecepcionDirecta($usuario), true), 403);
        $archivo = $datos['evidencia'] ?? null;
        $evidencia = $archivo instanceof UploadedFile ? [
            'ruta' => DocumentoPrivado::guardar($archivo, 'bajas/recepciones'),
            'nombre' => Str::limit($archivo->getClientOriginalName(), 200, ''),
        ] : null;

        try {
            return DB::transaction(function () use ($usuario, $colaborador, $datos, $evidencia, $directa, $bodegaId) {
                app(VigenciaOperativa::class)->bodegas([$bodegaId]);
                $persona = Colaborador::whereKey($colaborador->codigo)->lockForUpdate()->firstOrFail();
                BajaPersonal::protegerCustodia($persona->codigo);
                $cuenta = $directa ? User::whereKey($usuario->id)->lockForUpdate()->firstOrFail() : $usuario->fresh();
                $bodegas = $directa ? $this->acceso->bodegasRecepcionDirecta($cuenta, bloquear: true) : $this->acceso->bodegasRecepcion($cuenta);
                abort_unless($this->acceso->permiteRecepcion($cuenta, $persona)
                    && in_array($bodegaId, $bodegas, true), 403);

                $custodia = $this->custodia($persona, bloquear: true);
                $recibida = Carbon::parse($datos['recibido_en']);
                $this->validarCantidades($custodia, $datos['articulos']);
                if ($custodia->contains(fn ($fila) => $recibida->lt($fila->entrega?->salida_en ?? $fila->fecha))) {
                    throw ValidationException::withMessages(['recibido_en' => 'La recepción debe ser posterior a la salida de todos los artículos.']);
                }

                $baja = BajaPersonal::create([
                    'grupo' => (string) Str::uuid(), 'colaborador_codigo' => $persona->codigo, 'region_id' => $persona->region_id,
                    'custodia_pendiente' => $persona->codigo, 'bodega_id' => $bodegaId, 'recibido_por' => $usuario->id,
                    'recibido_en' => $recibida, 'motivo' => $datos['motivo'] ?? null, 'observaciones' => $datos['observaciones'] ?? null,
                    'evidencia' => $evidencia, 'estado' => 'pendiente',
                ]);

                $lineas = collect();
                foreach ($custodia as $fila) {
                    $lineas->put($fila->id, $baja->lineas()->create([
                        'asignacion_id' => $fila->id, 'cantidad' => $fila->cantidad_asignada,
                        'recepcion' => $this->clasificar($datos['articulos'][$fila->id]),
                        'custodia' => $this->datosCustodia($fila, $recibida),
                    ]));
                }

                $this->auditoria->registrar('bajas', 'recibir', $baja->id, null,
                    ['bodega_id' => $baja->bodega_id, 'region_id' => $baja->region_id] + ($directa ? ['directa' => true] : []));
                if ($directa) {
                    $this->confirmar($baja, $usuario, $custodia, $lineas, $lineas->map->recepcion);
                }

                return $baja;
            }, 3);
        } catch (\Throwable $e) {
            if ($evidencia !== null) {
                DocumentoPrivado::descartar($evidencia['ruta']);
            }
            throw $e;
        }
    }

    public function verificar(User $usuario, BajaPersonal $baja, array $datos): void
    {
        DB::transaction(function () use ($usuario, $baja, $datos) {
            $persona = Colaborador::whereKey($baja->colaborador_codigo)->lockForUpdate()->firstOrFail();
            $registro = BajaPersonal::whereKey($baja->id)->lockForUpdate()->firstOrFail();
            if ($registro->estado !== 'pendiente') {
                throw ValidationException::withMessages(['articulos' => 'Esta devolución ya fue verificada.']);
            }
            abort_unless($this->acceso->puedeVerificar($usuario->fresh(), $registro, bloquear: true), 403);
            if ((int) $persona->region_id !== (int) $registro->region_id) {
                throw ValidationException::withMessages(['articulos' => 'La región del colaborador cambió. Revisa sus relaciones antes de confirmar.']);
            }

            $lineas = $registro->lineas()->get()->keyBy('asignacion_id');
            $custodia = $this->custodia($persona, bloquear: true);
            $this->validarCantidades($custodia, $datos['articulos']);
            if ($custodia->count() !== $lineas->count()
                || $custodia->contains(fn ($fila) => (int) ($lineas->get($fila->id)?->cantidad) !== $fila->cantidad_asignada)) {
                throw ValidationException::withMessages(['articulos' => 'La custodia actual ya no coincide con la recepción original.']);
            }

            $clasificaciones = $custodia->mapWithKeys(fn ($fila) => [$fila->id => $this->clasificar($datos['articulos'][$fila->id])]);
            if ($lineas->contains(fn ($linea) => $this->clasificar($linea->recepcion) !== $clasificaciones[$linea->asignacion_id])
                && blank($datos['justificacion'] ?? null)) {
                throw ValidationException::withMessages(['justificacion' => 'Justifica las diferencias respecto de la recepción provisional.']);
            }

            $this->confirmar($registro, $usuario, $custodia, $lineas, $clasificaciones, $datos['justificacion'] ?? null);
        }, 3);
    }

    private function confirmar(BajaPersonal $registro, User $usuario, Collection $custodia, Collection $lineas, Collection $clasificaciones, ?string $justificacion = null): void
    {
        $fecha = now();
        foreach ($custodia as $fila) {
            $linea = $lineas[$fila->id];
            $verificacion = $clasificaciones[$fila->id];
            $incidencias = $this->resolverLinea($registro, $fila, $linea, $usuario, $verificacion, $fecha);
            $linea->update(['verificacion' => $verificacion, 'incidencias' => $incidencias]);
        }
        $registro->update([
            'estado' => 'verificada', 'custodia_pendiente' => null, 'verificado_en' => $fecha,
            'verificado_por' => $usuario->id, 'justificacion' => $justificacion,
        ]);
        $this->auditoria->registrar('bajas', 'verificar', $registro->id, ['estado' => 'pendiente'], [
            'estado' => 'verificada', 'bodega_id' => $registro->bodega_id, 'grupo' => $registro->grupo,
        ]);
        DB::afterCommit(fn () => app(NotificacionService::class)->safeAction(
            fn (NotificacionService $servicio) => $servicio->notificarBajaVerificada($registro, $usuario)
        ));
    }

    private function datosCustodia(AsignacionInventario $fila, Carbon $fecha): array
    {
        $inicio = $fila->entrega?->recibida_en;

        return [
            'codigo' => $fila->producto_codigo, 'producto' => $fila->producto?->nombre ?? $fila->producto_codigo,
            'bodega' => $fila->bodega?->nombre, 'entrega' => ($fila->entrega?->salida_en ?? $fila->fecha)?->toDateTimeString(),
            'inicio' => $inicio?->toDateTimeString(), 'meses' => $fila->mesesAcreditados(),
            'restante' => $this->vida->restante($fila, $fecha), 'costo' => $fila->costoAcreditado(),
        ];
    }

    private function clasificar(array $valores): array
    {
        $resultado = [];
        foreach (DevolverCustodiaCompleta::CONDICIONES as $condicion => $_) {
            $resultado[$condicion] = (int) $valores[$condicion];
        }

        return $resultado;
    }

    private function resolverLinea(BajaPersonal $baja, AsignacionInventario $fila, BajaPersonalLinea $linea, User $usuario, array $verificacion, Carbon $fecha): array
    {
        $incidencias = [];
        foreach ($verificacion as $condicion => $cantidad) {
            if ($cantidad === 0) {
                continue;
            }
            $datos = [
                'estado_devolucion' => $condicion === 'sin_retorno' ? 'otra' : $condicion,
                'resultado_otra' => $condicion, 'detalle_devolucion' => DevolverCustodiaCompleta::CONDICIONES[$condicion].' por baja de personal',
                'fecha_incidente' => $fecha->toDateTimeString(),
            ];
            $resuelto = $this->resolver->aplicar($fila, $cantidad, $datos, $usuario, $baja->grupo, bajaVerificada: $baja);
            if ($resuelto['incidencia'] !== null) {
                $incidencias[$condicion] = $this->referencia($linea->custodia, $resuelto, $cantidad, $fecha);
            }
        }

        return $incidencias;
    }

    private function referencia(array $custodia, array $resuelto, int $cantidad, Carbon $fecha): array
    {
        $costo = $custodia['costo'];
        $inicio = isset($custodia['inicio']) ? Carbon::parse($custodia['inicio']) : null;
        $usado = $inicio && $inicio->lte($fecha) ? (int) $inicio->diffInSeconds($fecha) : null;
        $periodos = $resuelto['periodos'];
        $vidas = $periodos->isNotEmpty() ? $periodos->pluck('vida_util_restante_segundos')
            : collect([$resuelto['vida_restante']]);
        $usos = $periodos->isNotEmpty() ? $periodos->pluck('tiempo_consumido_segundos') : collect([$usado]);
        $referencia = $resuelto['referencia'];
        $importe = $referencia['total'] ?? null;

        return [
            'id' => $resuelto['incidencia'], 'cantidad' => $cantidad, 'costo_total' => $costo === null ? null : round($costo * $cantidad, 2),
            'politica' => $referencia === null ? 'revision' : 'escalonada', 'falta' => $referencia['falta'] ?? [],
            'importe' => $importe, 'referencia_calculo' => $referencia,
            'vida_min' => $vidas->containsStrict(null) ? null : $vidas->min(), 'vida_max' => $vidas->containsStrict(null) ? null : $vidas->max(),
            'uso_min' => $usos->containsStrict(null) ? null : $usos->min(), 'uso_max' => $usos->containsStrict(null) ? null : $usos->max(),
        ];
    }

    public function seguimiento(User $usuario, BajaPersonal $baja, string $nota, bool $cierre): void
    {
        DB::transaction(function () use ($usuario, $baja, $nota, $cierre) {
            $vigente = BajaPersonal::whereKey($baja->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->acceso->expediente($usuario->fresh(), $vigente, 'bajas.gestionar'), 403);
            if ($vigente->estado === 'cerrada' || !$vigente->lineas()->get()->contains(fn ($linea) => filled($linea->incidencias))) {
                throw ValidationException::withMessages(['nota' => 'Esta devolución no tiene una evaluación abierta.']);
            }
            $vigente->actuaciones()->create(['user_id' => $usuario->id, 'nota' => $nota, 'cierre' => $cierre]);
            $estado = $cierre ? 'cerrada' : 'en_evaluacion';
            $antes = $vigente->estado;
            $vigente->update([
                'estado' => $estado, 'cerrado_por' => $cierre ? $usuario->id : null, 'cerrado_en' => $cierre ? now() : null,
            ]);
            $this->auditoria->registrar('bajas', $cierre ? 'cerrar' : 'seguimiento', $vigente->id, ['estado' => $antes], ['estado' => $estado]);
        }, 3);
    }
}
