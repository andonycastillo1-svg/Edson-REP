<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BajaPersonalActuacion extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'bajas_personal_actuaciones';

    protected $fillable = ['user_id', 'nota', 'cierre'];

    public function usuario()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
