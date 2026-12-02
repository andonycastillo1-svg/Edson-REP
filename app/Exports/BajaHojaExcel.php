<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithTitle;

class BajaHojaExcel extends FormattedExcelExport implements WithStrictNullComparison, WithTitle
{
    public function __construct(
        private readonly string $nombre,
        string $usuario,
        private readonly array $cabeceras,
        private readonly array $filas,
        private readonly array $formatos = [],
    ) {
        parent::__construct($nombre, $usuario);
    }

    public function title(): string
    {
        return $this->nombre;
    }

    protected function headings(): array
    {
        return $this->cabeceras;
    }

    protected function rows(): array
    {
        return $this->filas;
    }

    protected function numberFormats(): array
    {
        return $this->formatos;
    }
}
