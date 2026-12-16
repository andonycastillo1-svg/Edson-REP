<x-sistema.pagina titulo="Nuevo corte de requerimientos aprobados" :volver="route('flujo.cortes.index')">
    <x-sistema.panel titulo="Período de aprobación">
        <form method="get" class="grid items-end gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <label class="ui-label">Desde<input type="date" name="desde" class="ui-input mt-1" value="{{ $desde }}" required></label>
            <label class="ui-label">Hasta<input type="date" name="hasta" class="ui-input mt-1" value="{{ $hasta }}" required></label>
            <label class="ui-label">Buscar requerimiento<input type="search" class="ui-input mt-1" name="q" maxlength="150" value="{{ request('q') }}"></label>
            <x-ui.accion type="submit">Consultar</x-ui.accion>
        </form>
    </x-sistema.panel>
    <x-sistema.panel titulo="Requerimientos disponibles">
        @if($requerimientos->isEmpty())
            <p class="text-sm">El período no contiene requerimientos aprobados sin corte.</p>
        @else
            @if($requerimientos->hasPages())
                <p class="text-sm">Selecciona en esta página o filtra antes de elegir. Cada corte admite hasta 200 requerimientos.</p>
            @endif
            <form method="post" action="{{ route('flujo.cortes.aprobados.guardar') }}" class="space-y-3"
                  data-confirmar="¿Agrupar en el corte los requerimientos seleccionados?">
                @csrf
                <input type="hidden" name="desde" value="{{ $desde }}">
                <input type="hidden" name="hasta" value="{{ $hasta }}">
                <label class="ui-label">Nombre del corte<input name="nombre" class="ui-input mt-1" maxlength="160" value="{{ old('nombre') }}" required></label>
                <ul class="divide-y divide-line">
                    @foreach($requerimientos as $fila)
                        <li>
                            <label class="ui-check flex py-2">
                                <input type="checkbox" name="consolidados[]" value="{{ $fila->id }}" @checked(in_array($fila->id, old('consolidados', [])))>
                                <span><strong>{{ $fila->nombre }}</strong><span class="block text-sm text-muted">{{ $fila->coordinador?->name }} · {{ $fila->aprobado_en->format('d/m/Y H:i') }}</span></span>
                            </label>
                        </li>
                    @endforeach
                </ul>
                <x-ui.accion type="submit" variante="primaria">Generar corte</x-ui.accion>
            </form>
            {{ $requerimientos->links() }}
        @endif
    </x-sistema.panel>
</x-sistema.pagina>
