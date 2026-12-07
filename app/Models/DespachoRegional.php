<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DespachoRegional extends Model
{
    protected $table = 'despachos_regionales';

    protected $fillable = ['region_id', 'bodega_id', 'bodega_destino_id', 'enviado_por', 'recibido_por', 'enviado_en', 'recibido_en', 'observaciones'];

    protected $casts = ['enviado_en' => 'datetime', 'recibido_en' => 'datetime'];

    public function region() { return $this->belongsTo(Region::class); }
    public function bodega() { return $this->belongsTo(Bodega::class); }
    public function destino() { return $this->belongsTo(Bodega::class, 'bodega_destino_id'); }
    public function emisor() { return $this->belongsTo(User::class, 'enviado_por'); }
    public function receptor() { return $this->belongsTo(User::class, 'recibido_por'); }
    public function lineas() { return $this->hasMany(DespachoRegionalLinea::class, 'despacho_id'); }
}
