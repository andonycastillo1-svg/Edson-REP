<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Bodega extends Model
{
    protected $table = 'bodegas';

    protected $casts = ['activo' => 'boolean'];

    public function scopeActivos($consulta)
    {
        return $consulta->where($this->qualifyColumn('activo'), true);
    }

    protected $fillable = [
        'nombre',
        'ubicacion',
        'tipo',
    ];

    public function getEtiquetaAttribute(): ?string
    {
        return self::formatearEtiqueta($this->nombre, $this->ubicacion);
    }

    public static function formatearEtiqueta(?string $nombre, ?string $ubicacion): ?string
    {
        if ($nombre === null) {
            return null;
        }

        $nombre = trim($nombre);
        $ubicacion = trim($ubicacion ?? '');

        return $ubicacion === '' ? $nombre : $nombre.' - '.$ubicacion;
    }

    public function inventarios()
    {
        return $this->hasMany(Inventario::class, 'bodega_id');
    }

    public function movimientosOrigen()
    {
        return $this->hasMany(Movimiento::class, 'bodega_origen_id');
    }

    public function movimientosDestino()
    {
        return $this->hasMany(Movimiento::class, 'bodega_destino_id');
    }
}
