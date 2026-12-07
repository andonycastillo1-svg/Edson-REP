<ul class="mt-2 space-y-1 text-sm">
    @forelse($facturas as $factura)
        <li class="flex flex-wrap items-center gap-x-2">
            @rutaDisponible($prefijo.'.compras.show')
                <a class="flujo-enlace" href="{{ route($prefijo.'.compras.show', $factura->id) }}">{{ $factura->no_factura ? 'Factura '.$factura->no_factura : 'Pedido '.$factura->no_pedido }}</a>
            @else
                <span class="font-semibold">{{ $factura->no_factura ? 'Factura '.$factura->no_factura : 'Pedido '.$factura->no_pedido }}</span>
            @endrutaDisponible
            <span>{{ $factura->proveedor }} · {{ \Illuminate\Support\Carbon::parse($factura->fecha_compra ?? $factura->fecha_pedido)->format('d/m/Y') }}</span>
            @if($factura->autorizado_por)<span class="text-slate-600">· Autorizó {{ $factura->autorizado_por }}</span>@endif
            @if(!$factura->distribucion_confirmada_en)<span class="font-semibold text-amber-800">Pendiente de conciliación</span>@endif
        </li>
    @empty
        <li class="text-slate-600">Sin facturas vinculadas.</li>
    @endforelse
</ul>
