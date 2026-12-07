<?php

namespace App\Services;

use App\Models\EntregaInventario;
use App\Models\User;
use App\Sistema\Ajustes;
use App\Sistema\Auditoria;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class EntregaSeguimiento
{
    public function __construct(private Ajustes $ajustes, private Auditoria $auditoria) {}

    public function disponible(EntregaInventario $entrega, Carbon $fecha): void
    {
        if ($entrega->disponible_preparacion_en === null) {
            $entrega->forceFill([
                'disponible_preparacion_en' => $fecha,
                'vence_preparacion_en' => $fecha->copy()->addHours((int) $this->ajustes->general('preparacion_horas', 24)),
            ])->save();
        }
    }

    public function primeraImpresion(string $grupo, User $usuario): void
    {
        DB::transaction(function () use ($grupo, $usuario) {
            $entrega = EntregaInventario::whereKey($grupo)->where('control_documental', true)->lockForUpdate()->first();
            if (!$entrega || $entrega->primera_impresion_en !== null) {
                return;
            }
            $primera = now();
            $entrega->forceFill([
                'primera_impresion_en' => $primera,
                'primera_impresion_por' => $usuario->id,
                'vence_firma_en' => $primera->copy()->addHours((int) $this->ajustes->general('plazo_hoja_horas', 24)),
            ])->save();
            $this->auditoria->registrar('asignaciones', 'primera_impresion', $grupo, null,
                ['vence_firma_en' => $entrega->vence_firma_en->toDateTimeString()]);
        }, 3);
    }
}
