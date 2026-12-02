<?php

namespace App\Exports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;

class InventarioGeneralExport extends FormattedExcelExport implements WithStrictNullComparison
{
    public function __construct(private readonly Collection $existencias, string $usuario, array $filtros)
    {
        parent::__construct('Inventario general', $usuario, $filtros);
    }

    protected function headings(): array
    {
        return ['Código', 'Producto', 'Bodega', 'Nuevos', 'Usados', 'Total disponible'];
    }

    protected function rows(): array
    {
        return $this->existencias->map(fn ($fila) => [
            $fila->codigo, $fila->producto, $fila->bodega, (int) $fila->nuevos, (int) $fila->usados, (int) $fila->total,
        ])->all();
    }

    protected function numberFormats(): array
    {
        return ['D' => '#,##0', 'E' => '#,##0', 'F' => '#,##0'];
    }
}
