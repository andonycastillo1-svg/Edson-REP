<?php

namespace App\Http\Controllers\Admin;

use App\Sistema\ValoresCampos;
use App\Http\Controllers\Controller;
use App\Models\Bodega;
use App\Services\BodegaAccessService;
use App\Services\InventarioStockService;
use App\Services\NotificacionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class InventarioController extends Controller
{
    public function __construct(
        private BodegaAccessService $bodegaAccess,
        private InventarioStockService $stockService
    ) {
    }

    public function createEntrada(Bodega $bodega)
    {
        if (!$this->bodegaAccess->canModifyStock(auth()->user(), (int) $bodega->id)) {
            abort(403);
        }

        abort_unless($bodega->activo, 404);
        $productos = DB::table('productos')->where('activo', true)
            ->orderBy('nombre')
            ->get();

        return view('admin.inventario.entrada', compact('bodega', 'productos'));
    }

    public function storeEntrada(Request $request, Bodega $bodega)
    {
        if (!$this->bodegaAccess->canModifyStock(auth()->user(), (int) $bodega->id)) {
            abort(403);
        }

        $data = $request->validate([
            'solicitud_id' => ['required', 'uuid'],
            'producto_codigo' => ['required', 'exists:productos,codigo'],
            'cantidad' => ['required', 'integer', 'min:1'],
        ]);

        DB::transaction(function () use ($request, $data, $bodega) {
            \App\Services\SolicitudInventarioService::registrar('entrada_manual', $data['solicitud_id']);
            $vigencia = app(\App\Services\VigenciaOperativa::class);
            $vigencia->bodegas([$bodega->id]);
            $vigencia->productos([$data['producto_codigo']]);
            $saldo = DB::table('inventarios')->where([
                'producto_codigo' => $data['producto_codigo'], 'bodega_id' => $bodega->id, 'stock_tipo' => 'nuevo',
            ]);
            $id = $saldo->lockForUpdate()->value('id');
            $campos = app(ValoresCampos::class);
            $valores = $campos->preparar($request, 'inventario', $id === null, $id === null ? null : (string) $id);

            // 1) Crear movimiento "Entrada"
            DB::table('movimientos')->insert([
                'producto_codigo'   => $data['producto_codigo'],
                'bodega_origen_id'  => null,
                'bodega_destino_id' => $bodega->id,
                'tipo_movimiento'   => 'Entrada',
                'cantidad'          => $data['cantidad'],
                'fecha'             => now(),
                'user_id'           => Auth::id(),
                'vehiculo_vin'      => null,
                'created_at'        => now(),
                'updated_at'        => now(),
            ]);

            $this->stockService->incrementar((int) $bodega->id, $data['producto_codigo'], (int) $data['cantidad']);
            $campos->guardar('inventario', $saldo->value('id'), $valores);
        }, 3);

        app(NotificacionService::class)->safeAction(
            fn (NotificacionService $service) => $service->notificarMovimientoInventario(
                $bodega,
                $request->user(),
                'Se registró una entrada manual de ' . $data['cantidad'] . ' unidad(es) en ' . $bodega->etiqueta . '.'
            )
        );

        $routePrefix = auth()->user()->rolOperativo() == 2 ? 'operador' : 'admin';

        return redirect()
            ->route($routePrefix . '.bodegas.show', $bodega->id)
            ->with('success', 'Entrada registrada correctamente.');
    }
}
