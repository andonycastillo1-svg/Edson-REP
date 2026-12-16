<x-sistema.pagina :titulo="$fila->nombre" :volver="route('flujo.seguimiento.index')">
    <x-slot:acciones>
        @if($verConsolidado)
            <x-ui.accion :href="route('flujo.consolidados.show', $fila)">Ver consolidado</x-ui.accion>
        @endif
    </x-slot:acciones>
    <x-sistema.panel titulo="Avance por producto">
        @if($etapa)<p class="mb-2 text-sm">{{ \App\Services\PlanCompras::ETAPAS[$etapa] }}</p>@endif
        <p class="mb-3 font-semibold">{{ $completo ? 'Entrega completa y documentada' : 'Seguimiento abierto' }}</p>
        <div class="ui-table-scroll" tabindex="0" role="region" aria-label="Avance por producto">
            <table class="ui-table min-w-[810px]">
                <thead><tr><th>Producto</th><th>Aprobadas</th><th>Compradas o pedidas</th><th>Recibidas</th><th>Pendientes del proveedor</th>
                    <th>Asignadas</th><th>Despacho regional</th><th>Entregadas</th><th>Con hoja firmada</th></tr></thead>
                <tbody>
                    @forelse($cantidades as $producto)
                        <tr>
                            <th scope="row">{{ $producto['producto'] }} <small>{{ $producto['codigo'] }}</small></th>
                            @foreach(['aprobada', 'comprada', 'recibida', 'pendiente_recepcion', 'asignadas'] as $tarea)
                                <td>{{ $producto[$tarea] }}</td>
                            @endforeach
                            <td>
                                @if($producto['despachadas'])
                                    {{ $producto['recibidas_region'] }} de {{ $producto['despachadas'] }} recibidas
                                    @if($producto['diferencias_region'])<p class="text-sm text-amber-800">{{ $producto['diferencias_region'] }} con diferencias</p>@endif
                                @else
                                    —
                                @endif
                            </td>
                            <td>{{ $producto['entregadas'] }}</td><td>{{ $producto['documentadas'] }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="9">Este requerimiento no tiene productos para mostrar.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-sistema.panel>
    @if($mediciones !== [])
        <x-sistema.panel titulo="Tiempos entre etapas">
            <dl class="flujo-dato">
                @foreach($mediciones as $etapa => $duracion)
                    <div><dt>{{ $etapa }}</dt><dd>{{ $duracion }}</dd></div>
                @endforeach
            </dl>
        </x-sistema.panel>
    @endif
    @if($fotos->isNotEmpty())
        <x-sistema.panel titulo="Fotografías">
            @include('flujo.fotos-requerimiento', ['consolidado' => $fila])
        </x-sistema.panel>
    @endif
    @if($inspeccionesConFotos->isNotEmpty() && app(\App\Services\FlujoAcceso::class)->puede(auth()->user(), 'fotografias'))
        <x-sistema.panel titulo="Fotografías de la inspección">
            @foreach($inspeccionesConFotos as $inspeccion)
                @include('flujo.fotos-requerimiento', ['fotos' => $inspeccion->fotos, 'inspeccion' => $inspeccion])
            @endforeach
        </x-sistema.panel>
    @endif
    <x-sistema.panel titulo="Línea de tiempo">
        <ol class="ml-1 border-l-2 border-line pl-4">
            @forelse($eventos as $evento)
                <li class="relative pb-4 last:pb-0">
                    <span aria-hidden="true" class="absolute -left-[1.35rem] top-1.5 h-2.5 w-2.5 rounded-full bg-brand"></span>
                    <h3 class="font-semibold">
                        @if($evento['url'])<a class="flujo-enlace" href="{{ $evento['url'] }}">{{ $evento['etapa'] }}</a>
                        @else{{ $evento['etapa'] }}@endif
                    </h3>
                    <p class="text-sm text-muted"><time datetime="{{ $evento['fecha']->toIso8601String() }}">{{ $evento['fecha']->format('d/m/Y H:i') }}</time>
                        @if($evento['responsable']) · {{ $evento['responsable'] }} @endif
                        @if($evento['estado']) · {{ $evento['estado'] }} @endif
                    </p>
                    @if($evento['transcurrido'])<p class="text-xs text-muted">{{ $evento['transcurrido'] }} desde el evento anterior</p>@endif
                    @if($evento['nota'])<p class="whitespace-pre-wrap break-words text-sm">{{ $evento['nota'] }}</p>@endif
                </li>
            @empty
                <li class="text-sm">El requerimiento histórico no tiene eventos disponibles.</li>
            @endforelse
        </ol>
    </x-sistema.panel>
</x-sistema.pagina>
