<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BajaPersonalLinea extends Model
{
    public $timestamps = false;

    protected $table = 'bajas_personal_lineas';

    protected $fillable = ['asignacion_id', 'cantidad', 'recepcion', 'verificacion', 'custodia', 'incidencias'];

    protected $casts = ['recepcion' => 'array', 'verificacion' => 'array', 'custodia' => 'array', 'incidencias' => 'array'];

    public function getBodegaEtiquetaAttribute(): ?string
    {
        return Bodega::formatearEtiqueta($this->custodia['bodega'] ?? null, $this->bodega_ubicacion ?? null);
    }

    public static function estadoReferencia(array $incidencia): string
    {
        if (!in_array($incidencia['politica'], ['proporcional', 'escalonada'], true)) {
            return 'Sin propuesta por política vigente';
        }

        return $incidencia['importe'] === null
            ? 'No calculable · '.implode(', ', $incidencia['falta'])
            : 'Referencia calculada';
    }
}
