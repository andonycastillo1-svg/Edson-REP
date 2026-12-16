<?php

namespace App\Services;

use App\Models\AsignacionEstadoHistorial;
use App\Models\AsignacionInventario;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Schema;

class AsignacionVidaUtilService
{
    public function registrarInicio(AsignacionInventario $asignacion, CarbonInterface $inicio): void
    {
        if ($asignacion->estado !== 'Activa' || $asignacion->cantidad_asignada < 1) {
            return;
        }

        $periodos = $asignacion->periodos()->whereNull('devuelto_en');
        $vidas = (clone $periodos)->pluck('vida_util_al_asignar_segundos');

        if ($vidas->isNotEmpty()) {
            $periodos->update(['inicio_uso_en' => $inicio]);
            $segundos = $vidas->containsStrict(null) ? null : (int) $vidas->min();
            $vencimiento = $segundos === null ? null : $inicio->copy()->addSeconds($segundos);
        } elseif ($asignacion->vida_util_disponible_segundos !== null) {
            $vencimiento = $inicio->copy()->addSeconds($asignacion->vida_util_disponible_segundos);
        } else {
            $meses = $asignacion->vida_util_restante_meses
                ?? ($asignacion->stock_tipo === 'nuevo' ? $asignacion->mesesAcreditados() : null);
            $vencimiento = $meses === null ? null : $inicio->copy()->addSeconds($meses * 30 * 86400);
        }

        $asignacion->update(['fecha_vencimiento' => $vencimiento]);
    }

    public function restante(AsignacionInventario $asignacion, ?CarbonInterface $fechaCorte, ?int $cantidad = null): ?int
    {
        if ($fechaCorte === null) {
            return null;
        }

        if (config('inventario.seguimiento_unidades')) {
            $cantidad ??= $asignacion->cantidad_asignada;
            $periodos = $asignacion->relationLoaded('periodosActivos')
                ? $asignacion->periodosActivos->take($cantidad)
                : $asignacion->periodosActivos()->limit($cantidad)->get();
            if ($periodos->isNotEmpty()) {
                $vidas = $periodos->map(function ($periodo) use ($fechaCorte) {
                    $inicio = $periodo->inicio_uso_en;
                    $vida = $periodo->vida_util_al_asignar_segundos;
                    if ($vida === 0) {
                        return 0;
                    }
                    if ($vida === null || $inicio === null || $fechaCorte->lt($inicio)) {
                        return null;
                    }

                    return max(0, (int) $vida - max(0, (int) $inicio->diffInSeconds($fechaCorte)));
                });
                if ($vidas->filter(fn ($vida) => $vida > 0)->isNotEmpty()) {
                    return (int) $vidas->filter(fn ($vida) => $vida > 0)->min();
                }

                return $vidas->containsStrict(null) ? null : 0;
            }
        }

        if ($asignacion->stock_tipo === 'usado' && $asignacion->vida_util_disponible_segundos === 0) {
            return 0;
        }
        $vencimiento = $asignacion->fecha_vencimiento;
        $recibida = $asignacion->entrega?->recibida_en;
        if ($recibida === null || $fechaCorte->lt($recibida)) {
            return null;
        }

        if ($asignacion->vida_util_disponible_segundos !== null) {
            return max(0, $asignacion->vida_util_disponible_segundos - (int) $recibida->diffInSeconds($fechaCorte));
        }

        if ($vencimiento !== null && $vencimiento->gte($recibida)) {
            return max(0, (int) $fechaCorte->diffInSeconds($vencimiento));
        }
        if ($asignacion->stock_tipo === 'nuevo' && ($meses = $asignacion->mesesAcreditados())) {
            return max(0, $meses * 30 * 86400 - (int) $recibida->diffInSeconds($fechaCorte));
        }

        return null;
    }

    public function referenciaProporcional(?float $costo, ?int $meses, ?int $segundos): ?float
    {
        return $costo !== null && $costo >= 0 && $meses > 0 && $segundos !== null && $segundos >= 0 && $segundos <= $meses * 30 * 86400
            ? round($costo * min(1, $segundos / ($meses * 30 * 86400)), 2) : null;
    }

    public function registrarEstado(AsignacionInventario $asignacion, string $estado, ?string $detalle = null): void
    {
        if (!Schema::hasTable('asignacion_estado_historiales')) {
            return;
        }

        AsignacionEstadoHistorial::create([
            'asignacion_inventario_id' => $asignacion->id,
            'estado' => $estado,
            'fecha_evento' => now(),
            'detalle' => $detalle,
            'user_id' => auth()->id(),
        ]);
    }
}
