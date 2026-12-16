<x-sistema.pagina :titulo="$indicadores ? 'Indicadores operativos' : 'Seguimiento de solicitudes'" :volver="route('dashboard')">
    <x-slot:acciones>
        @if($indicadores)
            <x-ui.accion :href="route('flujo.seguimiento.index', $filtros)">Ver solicitudes</x-ui.accion>
        @elseif(app(\App\Services\FlujoAcceso::class)->puede(auth()->user(), 'indicadores'))
            <x-ui.accion :href="route('flujo.seguimiento.indicadores', $filtros)">Ver indicadores</x-ui.accion>
        @endif
    </x-slot:acciones>
    <x-sistema.panel titulo="Filtros">
        <form class="grid items-end gap-3 sm:grid-cols-2 lg:grid-cols-4" method="get" action="{{ url()->current() }}">
            <label class="ui-label">Buscar solicitud<input name="q" class="ui-input mt-1" value="{{ $filtros['q'] ?? '' }}" maxlength="100"></label>
            @foreach($opciones as $clave => [$nombre, $filas])
                <label class="ui-label">{{ $nombre }}
                    <select name="{{ $clave }}" class="ui-input mt-1">
                        <option value="">Todos</option>
                        @foreach($filas as $id => $etiqueta)
                            <option value="{{ $id }}" @selected(($filtros[$clave] ?? null) == $id)>{{ $etiqueta }}</option>
                        @endforeach
                    </select>
                </label>
            @endforeach
            <label class="ui-label">Estado
                <select name="estado" class="ui-input mt-1">
                    <option value="">Todos</option>
                    @foreach(\App\Models\Consolidado::ESTADOS as $clave => $nombre)
                        <option value="{{ $clave }}" @selected(($filtros['estado'] ?? null) === $clave)>{{ $nombre }}</option>
                    @endforeach
                </select>
            </label>
            <label class="ui-label">Desde<input name="desde" type="date" class="ui-input mt-1" value="{{ $filtros['desde'] ?? '' }}"></label>
            <label class="ui-label">Hasta<input name="hasta" type="date" class="ui-input mt-1" value="{{ $filtros['hasta'] ?? '' }}"></label>
            <x-ui.accion type="submit" variante="primaria">Aplicar filtros</x-ui.accion>
        </form>
    </x-sistema.panel>
    @if($indicadores)
        <dl class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            @foreach($resumen as $nombre => $valor)
                <div class="ui-card p-4"><dt class="text-sm text-muted">{{ $nombre }}</dt><dd class="text-2xl font-bold">{{ $valor }}</dd></div>
            @endforeach
        </dl>
    @else
        <x-sistema.panel titulo="Solicitudes">
            <ul class="divide-y divide-line">
                @forelse($lista as $fila)
                    <li class="flex flex-wrap items-start justify-between gap-2 py-3">
                        <div>
                            <a class="flujo-enlace" href="{{ route('flujo.seguimiento.show', $fila) }}">{{ $fila->nombre }}</a>
                            <p class="text-sm text-muted">{{ $fila->inspecciones->pluck('region.nombre')->unique()->filter()->implode(' · ') }} · {{ $fila->coordinador?->name }}</p>
                        </div>
                        @include('flujo.estado', ['estado' => $fila->estado])
                        @if($etapas[$fila->id])
                            <p class="mt-1 text-sm font-semibold">{{ \App\Services\PlanCompras::ETAPAS[$etapas[$fila->id]] }}</p>
                        @endif
                    </li>
                @empty
                    <li class="text-sm">No hay solicitudes para los filtros seleccionados.</li>
                @endforelse
            </ul>
            {{ $lista->links() }}
        </x-sistema.panel>
    @endif
</x-sistema.pagina>
