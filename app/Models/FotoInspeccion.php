<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FotoInspeccion extends Model
{
    protected $table = 'inspeccion_fotos';
    public $timestamps = false;
    protected $casts = ['cargada_en' => 'datetime'];
    protected $fillable = ['ruta', 'nombre', 'producto_codigo', 'cargada_por', 'cargada_en'];

    public function necesidad() { return $this->belongsTo(ConsolidadoNecesidad::class, 'consolidado_necesidad_id'); }
    public function responsable() { return $this->belongsTo(User::class, 'cargada_por'); }
}
