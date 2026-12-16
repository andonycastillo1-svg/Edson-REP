<?php

namespace App\Services;

use App\Sistema\Ajustes;
use Illuminate\Support\Collection;

class PoliticaReferenciaEconomica
{
    public const MOTIVOS = [
        'cambio_por_dano' => 'Daño',
        'robo' => 'Robo',
        'robo_injustificado' => 'Robo injustificado',
        'faltante_baja' => 'Faltante en baja de personal',
    ];

    public const LIMITES = [25, 50, 75];
    public const PORCENTAJES = [100, 75, 50, 25];

    public function __construct(private Ajustes $ajustes) {}

    public function vigente(): array
    {
        $politica = $this->ajustes->general('referencia_economica', []);
        $politica += ['limites' => self::LIMITES, 'porcentajes' => self::PORCENTAJES, 'motivos' => array_keys(self::MOTIVOS)];

        return $politica + ['version' => hash('sha256', json_encode($politica, JSON_THROW_ON_ERROR))];
    }

    public function calcular(string $motivo, ?float $costo, ?int $meses, ?int $restante): ?array
    {
        $politica = $this->vigente();
        if (!in_array($motivo, $politica['motivos'], true)) {
            return null;
        }

        $faltantes = array_values(array_filter([
            $costo === null || $costo < 0 ? 'Costo unitario histórico' : null,
            $meses < 1 ? 'Vida útil original acreditada' : null,
            $restante !== null && ($restante < 0 || ($meses > 0 && $restante > $meses * 30 * 86400))
                ? 'Vida restante coherente con la original' : null,
            $restante === null ? 'Inicio de uso o vida útil restante acreditados' : null,
        ]));
        $porcentaje = null;
        if ($faltantes === []) {
            $original = $meses * 30 * 86400;
            $consumida = max(0, $original - $restante);
            $porcentaje = 0;
            if ($restante > 0) {
                $tramo = 0;
                foreach ($politica['limites'] as $limite) {
                    if ($consumida * 100 <= $original * $limite) {
                        break;
                    }
                    $tramo++;
                }
                $porcentaje = (int) $politica['porcentajes'][$tramo];
            }
        }

        return [
            'politica' => $politica,
            'motivo' => $motivo,
            'costo_historico' => $costo,
            'vida_util_meses' => $meses,
            'vida_restante_segundos' => $restante,
            'porcentaje' => $porcentaje,
            'importe' => $porcentaje === null ? null : round($costo * $porcentaje / 100, 2),
            'falta' => $faltantes,
        ];
    }

    public function porCustodia(string $motivo, ?float $costo, ?int $meses, ?int $restante, Collection $periodos, int $cantidad): ?array
    {
        $unitaria = $this->calcular($motivo, $costo, $meses, $restante);
        if ($unitaria === null) {
            return null;
        }
        if ($periodos->isEmpty()) {
            return $unitaria + ['cantidad' => $cantidad, 'total' => $unitaria['importe'] === null ? null : round($unitaria['importe'] * $cantidad, 2)];
        }

        $calculos = $periodos->map(fn ($fila) => $this->calcular($motivo, $costo, $meses, $fila->vida_util_restante_segundos));
        // Un período cerrado hoy no acredita por sí mismo la fecha de un incidente anterior.
        $faltantes = $calculos->pluck('falta')->flatten()->merge($unitaria['falta'])->unique()->values()->all();
        if ($calculos->count() !== $cantidad) {
            $faltantes[] = 'Vida restante acreditada de todas las unidades';
        }

        return [
            'politica' => $unitaria['politica'], 'motivo' => $motivo, 'costo_historico' => $costo, 'cantidad' => $cantidad,
            'unidades_por_porcentaje' => $calculos->whereNotNull('porcentaje')->countBy('porcentaje')->all(),
            'total' => $faltantes === [] ? round($calculos->sum('importe'), 2) : null, 'falta' => $faltantes,
        ];
    }
}
