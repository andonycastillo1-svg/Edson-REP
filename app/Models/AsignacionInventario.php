<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class AsignacionInventario extends Model
{
    public const CUSTODIA_ANTERIOR = 'Custodia anterior sin retorno confirmado';

    protected $table = 'asignaciones_inventarios';

    protected $fillable = [
        'grupo_asignacion',
        'tipo_entrega',
        'asignacion_anterior_id',
        'sustituida_por_id',
        'lote_operativo_id',
        'motivo_inventario_nuevo',
        'motivo_asignacion_id',
        'motivo_registrado',
        'colaborador_codigo',
        'producto_codigo',
        'bodega_id',
        'user_id',
        'cantidad_asignada',
        'requerimiento_id',
        'fecha',
        'costo_unitario',
        'aprobado_por',
        'medio_solicitud',
        'imagen',
        'observaciones',
        'fecha_vencimiento',
        'estado',
        'stock_tipo',
        'vida_util_original_meses',
        'vida_util_restante_meses',
        'vida_util_disponible_segundos',
        'estado_evidencia',
        'pdf_firmado',
    ];

    protected $casts = [
        'fecha' => 'datetime',
        'fecha_vencimiento' => 'datetime',
        'vida_util_disponible_segundos' => 'integer',
        'cantidad_asignada' => 'integer',
        'costo_unitario' => 'decimal:2',
    ];

    public function scopeCustodiaActiva(Builder $consulta): Builder
    {
        return $this->scopeCustodiaAbierta($consulta)->whereNull('sustituida_por_id');
    }

    public function scopeCustodiaAbierta(Builder $consulta): Builder
    {
        return $consulta->where('estado', 'Activa')->where('cantidad_asignada', '>', 0);
    }

    public function getCustodiaEtiquetaAttribute(): string
    {
        return match (true) {
            $this->estado === 'Activa' && $this->sustituida_por_id !== null => self::CUSTODIA_ANTERIOR,
            $this->estado === 'Activa' => 'Activa',
            $this->estado === 'Dañada' => 'Devuelta con daño',
            default => $this->estado ?? 'Histórica',
        };
    }

    public function lote()
    {
        return $this->belongsTo(InventarioLoteOperativo::class, 'lote_operativo_id');
    }

    public function costoAcreditado(): ?float
    {
        if ((float) $this->costo_unitario > 0) {
            return (float) $this->costo_unitario;
        }
        $valor = $this->lote?->producto_codigo === $this->producto_codigo ? $this->lote?->valor_referencia : null;
        if ($valor === null && $this->periodos->count() === 1) {
            $periodo = $this->periodos->first();
            if ($periodo->existencia?->producto_codigo === $this->producto_codigo) {
                $valor = (float) $periodo->valor_referencia > 0 ? $periodo->valor_referencia : $periodo->existencia->valor_referencia;
            }
        }

        // Cero documentado en origen es válido. Sin evidencia, no inferir gratuidad.
        return $valor === null ? null : (float) $valor;
    }

    public function mesesAcreditados(): ?int
    {
        $meses = $this->vida_util_original_meses;
        if (!$meses && $this->lote?->producto_codigo === $this->producto_codigo) {
            $meses = $this->lote?->vida_original_meses;
        }
        if ($meses > 0) {
            return (int) $meses;
        }
        if ($this->periodos->count() === 1) {
            $unidad = $this->periodos->first()->existencia;
            $segundos = $unidad?->vida_util_inicial_segundos;
            if ($unidad?->producto_codigo === $this->producto_codigo && $segundos > 0 && $segundos % (30 * 86400) === 0) {
                return intdiv($segundos, 30 * 86400);
            }
        }

        return null;
    }

    public function vidaEtiqueta(): string
    {
        if ($meses = $this->mesesAcreditados()) {
            return $meses.' meses';
        }

        return $this->producto?->vida_util_meses > 0
            ? $this->producto->vida_util_meses.' meses (catálogo actual)' : 'Sin configurar';
    }

    public function entrega()
    {
        return $this->belongsTo(EntregaInventario::class, 'grupo_asignacion');
    }

    public function despachoLinea()
    {
        return $this->hasOne(DespachoRegionalLinea::class, 'asignacion_id');
    }

    public function requerimiento()
    {
        return $this->belongsTo(ConsolidadoNecesidad::class, 'requerimiento_id');
    }

    public function incidencias()
    {
        return $this->hasMany(IncidenciaInventario::class, 'asignacion_id');
    }

    public function colaborador()
    {
        return $this->belongsTo(Colaborador::class, 'colaborador_codigo', 'codigo');
    }

    public function producto()
    {
        return $this->belongsTo(Producto::class, 'producto_codigo', 'codigo');
    }

    public function bodega()
    {
        return $this->belongsTo(Bodega::class, 'bodega_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /** Relación histórica conservada para compatibilidad. */
    public function archivosFirmados()
    {
        return $this->hasMany(AsignacionInventarioArchivo::class, 'asignacion_inventario_id');
    }

    public function evidencias()
    {
        return $this->hasMany(AsignacionInventarioArchivo::class, 'asignacion_inventario_id')
            ->whereIn('tipo_documento', ['asignacion_firmada', 'evidencia_entrega']);
    }

    public function pdfsAsignacionFirmados()
    {
        return $this->hasMany(AsignacionInventarioArchivo::class, 'asignacion_inventario_id')
            ->where('tipo_documento', 'asignacion_firmada');
    }

    public function imagenesEntrega()
    {
        return $this->hasMany(AsignacionInventarioArchivo::class, 'asignacion_inventario_id')
            ->where('tipo_documento', 'evidencia_entrega');
    }

    public function pdfAsignacionFirmado()
    {
        return $this->hasOne(AsignacionInventarioArchivo::class, 'asignacion_inventario_id')
            ->where('tipo_documento', 'asignacion_firmada')
            ->latestOfMany();
    }

    public function movimientos()
    {
        return $this->hasMany(AsignacionMovimiento::class, 'asignacion_inventario_id');
    }

    public function estadoHistorial()
    {
        return $this->hasMany(AsignacionEstadoHistorial::class, 'asignacion_inventario_id');
    }
    public function periodosActivos()
    {
        return $this->periodos()->whereNull('devuelto_en')->orderBy('id');
    }

    public function periodos()
    {
        return $this->hasMany(AsignacionPeriodo::class, 'asignacion_inventario_id');
    }

    public function movimientoInicial()
    {
        return $this->hasOne(AsignacionMovimiento::class, 'asignacion_inventario_id')
            ->ofMany(['id' => 'min'], fn ($query) => $query->where('tipo', 'Asignacion'));
    }
}
