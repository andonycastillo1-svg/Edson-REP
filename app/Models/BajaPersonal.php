<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class BajaPersonal extends Model
{
    public const ESTADOS = [
        'pendiente' => 'Pendiente de verificación por almacenista',
        'verificada' => 'Verificada',
        'en_evaluacion' => 'En evaluación por RR. HH.',
        'cerrada' => 'Evaluación finalizada',
    ];

    public const MOTIVOS = ['renuncia' => 'Renuncia', 'despido' => 'Despido'];

    protected $table = 'bajas_personal';

    protected $fillable = [
        'grupo', 'colaborador_codigo', 'custodia_pendiente', 'region_id', 'bodega_id', 'recibido_por',
        'recibido_en', 'motivo', 'observaciones', 'evidencia', 'verificado_por', 'verificado_en',
        'justificacion', 'cerrado_por', 'cerrado_en', 'estado',
    ];

    protected $casts = [
        'recibido_en' => 'datetime', 'verificado_en' => 'datetime', 'cerrado_en' => 'datetime', 'evidencia' => 'array',
    ];

    public static function protegerCustodia(string $codigo): void
    {
        if (self::where('custodia_pendiente', $codigo)->exists()) {
            throw ValidationException::withMessages([
                'articulos' => 'La custodia tiene una recepción por baja pendiente. Confirma la devolución desde su expediente.',
            ]);
        }
    }

    public function colaborador()
    {
        return $this->belongsTo(Colaborador::class, 'colaborador_codigo');
    }

    public function region()
    {
        return $this->belongsTo(Region::class);
    }

    public function bodega()
    {
        return $this->belongsTo(Bodega::class);
    }

    public function receptor()
    {
        return $this->belongsTo(User::class, 'recibido_por');
    }

    public function verificador()
    {
        return $this->belongsTo(User::class, 'verificado_por');
    }

    public function responsableCierre()
    {
        return $this->belongsTo(User::class, 'cerrado_por');
    }

    public function lineas()
    {
        return $this->hasMany(BajaPersonalLinea::class, 'baja_id')->orderBy('id');
    }

    public function actuaciones()
    {
        return $this->hasMany(BajaPersonalActuacion::class, 'baja_id')->orderBy('id');
    }
}
