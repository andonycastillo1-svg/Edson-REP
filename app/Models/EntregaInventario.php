<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EntregaInventario extends Model
{
    public const MEDIOS = [
        'presencial' => 'Presencial',
        'telefono' => 'Teléfono',
        'whatsapp' => 'WhatsApp',
        'correo' => 'Correo',
        'otro' => 'Otro medio',
    ];

    protected $table = 'entregas_inventario';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'modalidad', 'tercero', 'salida_en', 'recibida_en', 'confirmada_en',
        'confirmada_por', 'medio_confirmacion', 'control_documental', 'responsable_entrega_id',
    ];

    protected $casts = [
        'salida_en' => 'datetime',
        'recibida_en' => 'datetime',
        'confirmada_en' => 'datetime',
        'primera_impresion_en' => 'datetime',
        'vence_firma_en' => 'datetime',
        'disponible_preparacion_en' => 'datetime',
        'vence_preparacion_en' => 'datetime',
        'atraso_firma_en' => 'datetime',
        'control_documental' => 'boolean',
    ];

    public function asignaciones()
    {
        return $this->hasMany(AsignacionInventario::class, 'grupo_asignacion');
    }

    public function documentos()
    {
        return $this->hasMany(AsignacionInventarioArchivo::class, 'grupo_entrega');
    }

    public function confirmador()
    {
        return $this->belongsTo(User::class, 'confirmada_por');
    }

    public function impresor()
    {
        return $this->belongsTo(User::class, 'primera_impresion_por');
    }

    public function responsableEntrega()
    {
        return $this->belongsTo(User::class, 'responsable_entrega_id');
    }

    public function estadoDocumental(): string
    {
        return match (true) {
            !$this->control_documental => 'Histórica',
            !$this->faltaHojaFirmada() && $this->recibida_en !== null => 'Entrega completada',
            $this->faltaHojaFirmada() && $this->vence_firma_en?->lte(now()) => 'Entrega vencida',
            $this->modalidad === 'regional' && $this->disponible_preparacion_en === null => 'Pendiente de recepción regional',
            $this->primera_impresion_en === null && $this->faltaHojaFirmada() => 'Pendiente de impresión',
            $this->recibida_en === null => 'Pendiente de entrega',
            default => 'Pendiente de hoja firmada',
        };
    }

    public function faltaHojaFirmada(): bool
    {
        return !$this->documentos->contains('tipo_documento', 'asignacion_firmada');
    }
}
