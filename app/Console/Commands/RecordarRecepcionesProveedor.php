<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\NotificacionService;
use App\Sistema\Ajustes;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class RecordarRecepcionesProveedor extends Command
{
    protected $signature = 'compras:recordar-recepciones';

    protected $description = 'Avisa sobre recepciones de proveedores pendientes en facturas vigentes';

    public function handle(Ajustes $ajustes, NotificacionService $notificaciones): int
    {
        $anticipacion = (int) $ajustes->general('aviso_proveedor_dias', 3);
        $atraso = (int) $ajustes->general('aviso_proveedor_atraso', 1);
        $hoy = today();
        DB::table('compra_detalles as d')->join('compras as c', 'c.id', '=', 'd.compra_id')
            ->whereNotNull('c.responsable_id')->whereColumn('d.cantidad_recibida', '<', 'd.cantidad')
            ->where('d.recepcion_estimada', '<=', $hoy->copy()->addDays($anticipacion)->toDateString())
            ->select('d.id', 'd.compra_id', 'd.recepcion_estimada', 'd.producto_codigo', 'c.responsable_id', 'c.no_factura', 'c.no_pedido', 'c.bodega_id')
            ->chunkById(200, function ($lineas) use ($hoy, $atraso, $notificaciones) {
                $usuarios = User::whereKey($lineas->pluck('responsable_id')->unique())->get()->keyBy('id');
                foreach ($lineas as $linea) {
                    $dias = (int) $hoy->diffInDays(Carbon::parse($linea->recepcion_estimada));
                    $momento = match (true) {
                        $dias === 0 => 'hoy',
                        $dias <= -$atraso => 'vencida',
                        $dias > 0 => 'proxima',
                        default => null,
                    };
                    if ($momento && ($usuario = $usuarios->get($linea->responsable_id))) {
                        DB::transaction(function () use ($notificaciones, $usuario, $linea, $momento) {
                            $pendiente = DB::table('compra_detalles')->where('id', $linea->id)
                                ->where('recepcion_estimada', $linea->recepcion_estimada)->whereColumn('cantidad_recibida', '<', 'cantidad')
                                ->lockForUpdate()->first(['id']);
                            if ($pendiente) {
                                $notificaciones->safeAction(fn ($servicio) => $servicio->notificarProveedorPendiente($usuario, $linea, $momento));
                            }
                        }, 3);
                    }
                }
            }, 'd.id', 'id');

        return self::SUCCESS;
    }
}
