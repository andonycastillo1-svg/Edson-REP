<x-sistema.pagina titulo="Despachos regionales" :volver="route('dashboard')">
    @if($preparadas->isNotEmpty())
        <x-sistema.panel titulo="Entregas preparadas en central">
            <form method="post" action="{{ route('flujo.despachos.store') }}" class="space-y-4">
                @csrf
                <div class="grid gap-3 sm:grid-cols-2">
                    <label class="ui-label">Bodega regional de destino
                        <select class="ui-input mt-1" name="bodega_destino_id" required>
                            <option value="">Selecciona una bodega</option>
                            @foreach($bodegas as $bodega)<option value="{{ $bodega->id }}" @selected(old('bodega_destino_id') == $bodega->id)>{{ $bodega->etiqueta }}</option>@endforeach
                        </select>
                    </label>
                    <label class="ui-label">Observaciones
                        <input class="ui-input mt-1" name="observaciones" maxlength="2000" value="{{ old('observaciones') }}">
                    </label>
                </div>
                <p class="text-sm">Selecciona entregas de una misma región. Confirma el despacho cuando los artículos hayan salido de central.</p>
                @foreach($preparadas->groupBy(fn ($entrega) => $entrega->asignaciones->first()->colaborador?->region?->nombre) as $region => $filas)
                    <fieldset class="rounded-lg border border-line p-3">
                        <legend class="font-semibold">{{ $region }}</legend>
                        @foreach($filas as $entrega)
                            <label class="ui-check my-2">
                                <input type="checkbox" name="entregas[]" value="{{ $entrega->id }}" @checked(in_array($entrega->id, old('entregas', [])))>
                                {{ $entrega->asignaciones->first()->colaborador?->nombre }} · {{ $entrega->asignaciones->sum('cantidad_asignada') }} unidades · {{ $entrega->salida_en->format('d/m/Y') }}
                            </label>
                        @endforeach
                    </fieldset>
                @endforeach
                <x-ui.accion type="submit" variante="primaria">Registrar despacho</x-ui.accion>
            </form>
        </x-sistema.panel>
    @endif

    <x-sistema.panel titulo="Historial de despachos">
        <ul class="divide-y divide-line">
            @forelse($despachos as $despacho)
                <li class="flex flex-wrap items-center justify-between gap-2 py-3">
                    <div>
                        <a class="flujo-enlace" href="{{ route('flujo.despachos.show', $despacho) }}">#{{ $despacho->id }} · {{ $despacho->region?->nombre }} · {{ $despacho->destino?->etiqueta }}</a>
                        <p class="text-sm text-muted">{{ $despacho->enviado_en->format('d/m/Y H:i') }} · {{ $despacho->emisor?->name }} · {{ $despacho->lineas_count }} artículos</p>
                    </div>
                    <x-ui.estado :variante="$despacho->recibido_en ? 'exito' : 'pendiente'">{{ $despacho->recibido_en ? 'Recepción registrada' : 'En tránsito' }}</x-ui.estado>
                </li>
            @empty
                <li class="text-sm">Todavía no hay despachos asociados a tus regiones y bodegas.</li>
            @endforelse
        </ul>
        {{ $despachos->links() }}
    </x-sistema.panel>
</x-sistema.pagina>
