<x-sistema.panel titulo="Productos pendientes del proveedor">
    <div class="ui-table-scroll" role="region" aria-label="Recepciones pendientes" tabindex="0">
        <table class="ui-table min-w-[640px]">
            <thead><tr><th>Producto</th><th>Proveedor y factura</th><th>Pendientes</th><th>Fecha estimada</th><th>Seguimiento</th></tr></thead>
            <tbody>
                @forelse($pendientesProveedor as $detalle)
                    @php($dias = (int) today()->diffInDays(\Illuminate\Support\Carbon::parse($detalle->recepcion_estimada)))
                    <tr>
                        <th scope="row">{{ $detalle->producto_nombre }} <small>{{ $detalle->producto_codigo }}</small></th>
                        <td>{{ $detalle->proveedor_nombre }} · <a class="flujo-enlace" href="{{ route($routePrefix.'.compras.show', $detalle->id) }}">{{ $detalle->no_factura ?? "Pedido ".$detalle->no_pedido }}</a></td>
                        <td>{{ $detalle->cantidad - $detalle->cantidad_recibida }}</td>
                        <td>{{ \Illuminate\Support\Carbon::parse($detalle->recepcion_estimada)->format('d/m/Y') }}</td>
                        <td class="{{ $dias < 0 ? 'text-red-800' : '' }}">{{ $dias === 0 ? 'Previsto para hoy' : abs($dias).($dias < 0 ? ' d de retraso' : ' d restantes') }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5">Las facturas consultadas no tienen recepciones pendientes.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    {{ $pendientesProveedor->links() }}
</x-sistema.panel>
