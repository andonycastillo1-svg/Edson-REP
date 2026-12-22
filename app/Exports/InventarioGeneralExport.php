<?php

namespace App\Exports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;

class InventarioGeneralExport extends FormattedExcelExport implements WithStrictNullComparison
{
    protected int $headingRow = 8;

    private array $filas;

    private array $totales;

    public function __construct(Collection $existencias, private readonly Collection $bodegas, string $usuario, array $filtros)
    {
        parent::__construct('Inventario general', $usuario, $filtros);

        $this->filas = $existencias->map(function ($fila) {
            $valores = [$fila->codigo, $fila->producto];
            foreach ($this->bodegas as $bodega) {
                $saldo = $fila->bodegas[$bodega->id] ?? null;
                $valores[] = (int) ($saldo->nuevos ?? 0);
                $valores[] = (int) ($saldo->usados ?? 0);
            }

            return [...$valores, (int) $fila->nuevos, (int) $fila->usados, (int) $fila->total];
        })->all();
        $this->totales = [
            'Totales generales', null, ...array_fill(0, 2 * $bodegas->count(), null),
            (int) $existencias->sum('nuevos'), (int) $existencias->sum('usados'), (int) $existencias->sum('total'),
        ];
    }

    protected function headings(): array
    {
        $encabezados = ['Código', 'Producto'];
        foreach ($this->bodegas as $bodega) {
            $encabezados[] = 'Nuevos';
            $encabezados[] = 'Usados';
        }

        return [...$encabezados, 'Total nuevos', 'Total usados', 'Total disponible'];
    }

    protected function rows(): array
    {
        return $this->filas;
    }

    protected function totals(): array
    {
        return [$this->totales];
    }

    protected function numberFormats(): array
    {
        $columnas = array_map(Coordinate::stringFromColumnIndex(...), range(3, count($this->totales)));

        return array_fill_keys($columnas, '#,##0');
    }

    public function array(): array
    {
        $filas = parent::array();
        $grupos = [null, null];
        foreach ($this->bodegas as $bodega) {
            $grupos[] = $bodega->etiqueta;
            $grupos[] = null;
        }
        array_splice($filas, $this->headingRow - 2, 0, [[...$grupos, 'Totales por producto']]);

        return $filas;
    }

    public function registerEvents(): array
    {
        $formatoBase = parent::registerEvents()[AfterSheet::class];

        return [AfterSheet::class => function (AfterSheet $event) use ($formatoBase): void {
            $formatoBase($event);
            $hoja = $event->sheet->getDelegate();
            $filaGrupos = $this->headingRow - 1;
            $ultimaColumna = Coordinate::stringFromColumnIndex(count($this->totales));
            $columna = 3;
            foreach ($this->bodegas as $bodega) {
                $inicio = Coordinate::stringFromColumnIndex($columna);
                $fin = Coordinate::stringFromColumnIndex($columna + 1);
                $hoja->mergeCells("{$inicio}{$filaGrupos}:{$fin}{$filaGrupos}");
                $columna += 2;
            }
            $inicioTotales = Coordinate::stringFromColumnIndex($columna);
            $hoja->mergeCells("{$inicioTotales}{$filaGrupos}:{$ultimaColumna}{$filaGrupos}");
            $hoja->getStyle("A{$filaGrupos}:{$ultimaColumna}{$filaGrupos}")->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E3A5F']],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            ]);
            $hoja->getRowDimension($filaGrupos)->setRowHeight(32);
            $filaTotales = $this->headingRow + count($this->filas) + 2;
            $hoja->getStyle("{$inicioTotales}{$filaTotales}:{$ultimaColumna}{$filaTotales}")
                ->getNumberFormat()->setFormatCode('#,##0');
            $hoja->freezePane('C'.($this->headingRow + 1));
        }];
    }
}
