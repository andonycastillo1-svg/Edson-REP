<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DespachoRegionalLinea extends Model
{
    public const CONDICIONES = ['recibido' => 'Recibido en buen estado', 'faltante' => 'Faltante', 'danado' => 'Dañado'];

    protected $table = 'despacho_regional_lineas';

    public $timestamps = false;

    protected $fillable = ['asignacion_id', 'cantidad', 'condicion', 'observaciones'];

    public function asignacion() { return $this->belongsTo(AsignacionInventario::class); }
    public function despacho() { return $this->belongsTo(DespachoRegional::class); }
}
