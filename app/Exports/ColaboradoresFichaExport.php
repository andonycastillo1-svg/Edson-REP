<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use PhpOffice\PhpSpreadsheet\Shared\Date;

class ColaboradoresFichaExport extends FormattedExcelExport implements WithStrictNullComparison
{
    public function __construct(
        protected array $fichas,
        string $generatedBy,
        array $filters = [],
    ) {
        $title = count($fichas) === 1
            ? 'Ficha técnica de colaborador'
            : 'Fichas técnicas de colaboradores seleccionados';

        parent::__construct($title, $generatedBy, $filters);
    }

    protected function headings(): array
    {
        return [
            'Tipo de registro',
            'Código colaborador',
            'Colaborador',
            'Puesto',
            'Estado colaborador',
            'Código producto',
            'Producto',
            'Bodega',
            'Cantidad',
            'Costo unitario',
            'Total asignado',
            'Fecha asignación',
            'Fecha vencimiento',
            'Estado / vida útil',
            'Motivo',
            'Fecha del incidente',
            'Registrado por',
            'Estado de revisión',
            'Detalle / observaciones',
        ];
    }

    protected function rows(): array
    {
        $rows = [];

        foreach ($this->fichas as $ficha) {
            $colaborador = $ficha['colaborador'];
            $base = [
                $colaborador['codigo'],
                $colaborador['nombre'],
                $colaborador['puesto'],
                $colaborador['estado'],
            ];

            if (count($ficha['asignaciones']) > 0) {
                foreach ($ficha['asignaciones'] as $item) {
                    $rows[] = $this->makeRow('Inventario directo', $base, [
                        5 => $item['producto_codigo'] ?? '',
                        6 => $item['producto'] ?? '',
                        7 => $item['bodega'] ?? '',
                        8 => (int) ($item['cantidad'] ?? 0),
                        9 => $item['costo_unitario'] ?? 'Por conciliar',
                        10 => $item['total'] ?? null,
                        11 => $this->excelDate($item['fecha_asignacion'] ?? ''),
                        12 => $this->excelDate($item['fecha_vencimiento'] ?? ''),
                        13 => $item['custodia'].' · Vida útil: '.$item['vida_util'].' · '.$item['estado_vida_util'],
                        14 => $item['tipo_entrega'].' · '.$item['condicion_salida'],
                        18 => 'Unidades entregadas: '.$item['cantidad_entregada']
                            .($item['referencia_compra'] !== null ? ' · Compra de referencia (sin cargo): '.number_format($item['referencia_compra'], 2) : ''),
                    ]);
                    foreach ($item['retornos']->concat($item['incidencias']) as $evento) {
                        $rows[] = $this->makeRow($evento['condicion'], $base, [
                            5 => $item['producto_codigo'], 6 => $item['producto'], 7 => $item['bodega'],
                            8 => $evento['cantidad'], 15 => $this->excelDate($evento['fecha']), 16 => $evento['responsable'],
                        ]);
                    }
                }
            } else {
                $rows[] = $this->makeRow('Inventario directo', $base, [
                    6 => 'Sin productos asignados directamente',
                ]);
            }

            foreach ($ficha['incidencias'] as $incidencia) {
                $rows[] = $this->makeRow('Incidencia', $base, [
                    5 => $incidencia['producto_codigo'],
                    6 => $incidencia['producto'],
                    7 => $incidencia['bodega'],
                    8 => $incidencia['cantidad'],
                    11 => $this->excelDate($incidencia['fecha_asignacion']),
                    13 => $incidencia['vida'],
                    14 => $incidencia['motivo'],
                    15 => $this->excelDate($incidencia['fecha_incidente']),
                    16 => $incidencia['registrador'],
                    17 => $incidencia['estado'],
                    18 => $incidencia['detalle'],
                ]);
            }

            $rows[] = $this->makeRow('TOTAL INVENTARIO DIRECTO', $base, [
                10 => $ficha['unidades_sin_costo'] && !$ficha['total_inventario'] ? null : $ficha['total_inventario'],
                18 => $ficha['unidades_sin_costo'] ? $ficha['unidades_sin_costo'].' unidad(es) por valorar' : '',
            ]);
        }

        return $rows;
    }

    protected function numberFormats(): array
    {
        return [
            'I' => '#,##0',
            'J' => '#,##0.00',
            'K' => '#,##0.00',
            'L' => 'dd/mm/yyyy',
            'M' => 'dd/mm/yyyy',
            'P' => 'dd/mm/yyyy hh:mm',
        ];
    }

    private function excelDate(mixed $value): float|string
    {
        if ($value === null || $value === '' || $value === '—') {
            return '';
        }

        foreach (['d/m/Y', 'd/m/Y H:i', 'Y-m-d', 'Y-m-d H:i:s'] as $format) {
            $date = \DateTimeImmutable::createFromFormat($format, (string) $value);
            if ($date !== false) {
                return Date::dateTimeToExcel($date);
            }
        }

        return (string) $value;
    }

    private function makeRow(string $type, array $base, array $values = []): array
    {
        $row = array_pad([$type, ...$base], count($this->headings()), null);

        foreach ($values as $index => $value) {
            $row[$index] = $value;
        }

        return $row;
    }
}
