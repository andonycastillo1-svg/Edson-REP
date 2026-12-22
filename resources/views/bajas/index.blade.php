@extends('layouts.app')

@section('title', 'Devoluciones por baja')
@section('content')
<div class="space-y-4">
    <x-ui.encabezado titulo="Devoluciones por baja" descripcion="Recepciones, verificaciones y expedientes de tu alcance autorizado." />

    <form class="ui-filtros sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto]" method="get" action="{{ route('bajas.index') }}">
        <label class="ui-label mb-0">Nombre o código del colaborador
            <input class="ui-input mt-1" name="q" type="search" maxlength="100" value="{{ $filtros['q'] ?? '' }}">
        </label>
        <label class="ui-label mb-0">Estado
            <select class="ui-input mt-1" name="estado">
                <option value="">Todos</option>
                @foreach(\App\Models\BajaPersonal::ESTADOS as $valor => $estado)
                    <option value="{{ $valor }}" @selected(($filtros['estado'] ?? '') === $valor)>{{ $estado }}</option>
                @endforeach
            </select>
        </label>
        <x-ui.accion type="submit" variante="primaria" class="self-end">Filtrar</x-ui.accion>
    </form>

    <x-sistema.panel titulo="Recepciones registradas">
        <div class="ui-table-scroll" role="region" aria-label="Recepciones registradas" tabindex="0">
            <table class="ui-table min-w-[730px]">
                <thead><tr><th>Colaborador</th><th>Región y bodega</th><th>Recepción</th><th>Artículos provisionales</th><th>Estado</th><th class="text-right">Acción</th></tr></thead>
                <tbody>
                    @forelse($registros as $registro)
                        <tr>
                            <th scope="row">{{ $registro->colaborador->nombre }} <span class="block text-sm font-normal">{{ $registro->colaborador_codigo }}</span></th>
                            <td>{{ $registro->region->nombre }}<br>{{ $registro->bodega->etiqueta }}</td>
                            <td>{{ $registro->recibido_en->format('d/m/Y H:i') }}<br>{{ $registro->receptor->name }}</td>
                            <td>{{ $registro->provisional_total - $registro->provisional_faltantes }} recibidos<br>{{ (int) $registro->provisional_faltantes }} faltantes</td>
                            <td><x-ui.estado :variante="$registro->estado === 'pendiente' ? 'pendiente' : 'exito'">{{ \App\Models\BajaPersonal::ESTADOS[$registro->estado] }}</x-ui.estado></td>
                            <td class="text-right"><x-ui.accion :href="route('bajas.show', $registro)">Ver devolución</x-ui.accion></td>
                        </tr>
                    @empty
                        <tr><td colspan="6"><p class="ui-empty-state">No hay devoluciones con estos filtros.</p></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $registros->links() }}
    </x-sistema.panel>

    @if($personas)
        <x-sistema.panel titulo="Colaboradores con custodia pendiente">
            <ul class="divide-y divide-line">
                @forelse($personas as $persona)
                    <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                        <div><strong>{{ $persona->nombre }} — {{ $persona->codigo }}</strong><p class="text-sm">{{ $persona->region?->nombre }} · {{ $persona->puesto }}</p></div>
                        <x-ui.accion :href="route('bajas.create', $persona)">Registrar recepción por baja</x-ui.accion>
                    </li>
                @empty
                    <li class="ui-empty-state">No hay colaboradores con artículos pendientes para esta búsqueda.</li>
                @endforelse
            </ul>
            {{ $personas->links() }}
        </x-sistema.panel>
    @endif
</div>
@endsection
