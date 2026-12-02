<?php

namespace App\Exports;

use App\Models\BajaPersonal;
use App\Models\BajaPersonalLinea;
use App\Services\DevolverCustodiaCompleta;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

class BajaPersonalExport implements WithMultipleSheets
{
    public function __construct(private readonly BajaPersonal $baja, private readonly string $usuario) {}

    public function sheets(): array
    {
        $baja = $this->baja;
        $resumen = [
            ['Código', $baja->colaborador_codigo], ['Colaborador', $baja->colaborador->nombre],
            ['Puesto', $baja->colaborador->puesto], ['Región', $baja->region->nombre], ['Bodega receptora', $baja->bodega->nombre],
            ['Motivo', BajaPersonal::MOTIVOS[$baja->motivo] ?? 'Sin registrar'],
            ['Recepción', $baja->recibido_en->format('d/m/Y H:i')], ['Registró', $baja->receptor->name],
            ['Verificación', $baja->verificado_en->format('d/m/Y H:i')], ['Verificó', $baja->verificador->name],
            ['Estado', BajaPersonal::ESTADOS[$baja->estado]], ['Observaciones', $baja->observaciones],
            ['Justificación de cambios', $baja->justificacion],
            ['Cierre de RR. HH.', $baja->cerrado_en?->format('d/m/Y H:i')], ['Responsable del cierre', $baja->responsableCierre?->name],
        ];
        $claves = array_keys(DevolverCustodiaCompleta::CONDICIONES);
        $detalle = $baja->lineas->map(fn ($fila) => [
            $fila->custodia['codigo'], $fila->custodia['producto'], $fila->custodia['bodega'], $fila->cantidad,
            ...array_map(fn ($clave) => $fila->recepcion[$clave], $claves),
            ...array_map(fn ($clave) => $fila->verificacion[$clave], $claves),
            $fila->custodia['costo'] === null ? null : (float) $fila->custodia['costo'],
            $fila->custodia['meses'], $fila->custodia['entrega'], $fila->custodia['inicio'],
        ])->all();
        $incidencias = $baja->lineas->flatMap(fn ($fila) => collect($fila->incidencias)->map(fn ($info, $condicion) => [
            $info['id'], $fila->custodia['codigo'], $fila->custodia['producto'], DevolverCustodiaCompleta::CONDICIONES[$condicion],
            $info['cantidad'], $info['costo_total'], self::dias($info['uso_min']), self::dias($info['uso_max']),
            self::dias($info['vida_min']), self::dias($info['vida_max']), $info['importe'],
            BajaPersonalLinea::estadoReferencia($info),
        ])->values())->values()->all();
        $actuaciones = $baja->actuaciones->map(fn ($fila) => [$fila->created_at->format('d/m/Y H:i'), $fila->usuario->name,
            $fila->cierre ? 'Cierre' : 'Seguimiento', $fila->nota])->all();

        return [
            new BajaHojaExcel('Resumen', $this->usuario, ['Dato', 'Valor'], $resumen),
            new BajaHojaExcel('Productos', $this->usuario, [
                'Código', 'Producto', 'Bodega de salida', 'Asignados',
                'Provisional buen estado', 'Provisional dañados', 'Provisional no entregados',
                'Verificado buen estado', 'Verificado dañados', 'Verificado no entregados',
                'Costo unitario (Q)', 'Vida original (meses)', 'Entrega', 'Inicio de uso',
            ], $detalle, ['K' => '"Q" #,##0.00']),
            new BajaHojaExcel('Incidencias', $this->usuario, [
                'Incidencia', 'Código', 'Producto', 'Resultado', 'Cantidad', 'Costo histórico total (Q)',
                'Uso mínimo (días)', 'Uso máximo (días)', 'Restante mínimo (días)', 'Restante máximo (días)',
                'Referencia económica (Q)', 'Datos del cálculo',
            ], $incidencias, ['F' => '"Q" #,##0.00', 'K' => '"Q" #,##0.00']),
            new BajaHojaExcel('Actuaciones', $this->usuario, ['Fecha', 'Responsable', 'Acción', 'Nota'], $actuaciones),
        ];
    }

    private static function dias(?int $segundos): ?float
    {
        return $segundos === null ? null : round($segundos / 86400, 2);
    }
}
