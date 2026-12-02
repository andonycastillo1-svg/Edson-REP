@extends('layouts.app')

@section('title', 'Inventario general')
@section('content')
<div class="space-y-4">
    <x-ui.encabezado titulo="Inventario general" descripcion="Selecciona un código de producto para ver sus existencias en todas las bodegas.">
        @if($exportar)
            <x-ui.accion :href="route('inventario-general.exportar', $filtros)" icono="archivo">Exportar Excel</x-ui.accion>
        @endif
    </x-ui.encabezado>

    <form class="ui-filtros sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto]" method="get" action="{{ route('inventario-general.index') }}">
        @foreach(\Illuminate\Support\Arr::only($filtros, ['producto_codigo', 'orden', 'direccion']) as $clave => $valor)
            <input type="hidden" name="{{ $clave }}" value="{{ $valor }}">
        @endforeach
        <label class="ui-label mb-0">Código o producto
            <input class="ui-input mt-1" name="q" type="search" maxlength="100" value="{{ $filtros['q'] ?? '' }}">
        </label>
        <label class="ui-label mb-0">Bodega
            <select class="ui-input mt-1" name="bodega">
                <option value="">Todas las bodegas</option>
                @foreach($bodegas as $bodega)
                    <option value="{{ $bodega->id }}" @selected((int) ($filtros['bodega'] ?? 0) === $bodega->id)>{{ $bodega->nombre }}</option>
                @endforeach
            </select>
        </label>
        <x-ui.accion type="submit" variante="primaria" class="self-end">Filtrar</x-ui.accion>
    </form>

    @if(isset($filtros['producto_codigo']))
        <div class="flex flex-wrap items-center gap-2">
            <span class="text-sm">Producto seleccionado <strong>{{ $filtros['producto_codigo'] }}</strong></span>
            <x-ui.accion :href="route('inventario-general.index', \Illuminate\Support\Arr::except($filtros, 'producto_codigo'))">
                Quitar filtro de producto
            </x-ui.accion>
        </div>
    @endif

    <x-sistema.panel titulo="Existencias disponibles">
        <div class="ui-table-scroll" role="region" aria-label="Existencias disponibles" tabindex="0">
            <table class="ui-table min-w-[610px]">
                <thead><tr>
                    @foreach($columnas as $clave => $etiqueta)
                        <th scope="col" @if($orden === $clave) aria-sort="{{ $direccion === 'asc' ? 'ascending' : 'descending' }}" @endif>
                            <a class="flujo-enlace" href="{{ route('inventario-general.index', array_replace($filtros, [
                                'orden' => $clave, 'direccion' => $orden === $clave && $direccion === 'asc' ? 'desc' : 'asc',
                            ])) }}">
                                {{ $etiqueta }} @if($orden === $clave)<span aria-hidden="true">{{ $direccion === 'asc' ? '↑' : '↓' }}</span>@endif
                            </a>
                        </th>
                    @endforeach
                </tr></thead>
                <tbody>
                    @forelse($existencias as $fila)
                        <tr>
                            <th scope="row">
                                <a class="flujo-enlace" href="{{ route('inventario-general.index', ['producto_codigo' => $fila->codigo, 'orden' => 'bodega']) }}"
                                   aria-label="{{ $fila->codigo }} en todas las bodegas">{{ $fila->codigo }}</a>
                            </th>
                            <td>{{ $fila->producto }}</td><td>{{ $fila->bodega }}</td>
                            <td>{{ $fila->nuevos }}</td><td>{{ $fila->usados }}</td><td class="font-semibold">{{ $fila->total }}</td></tr>
                    @empty
                        <tr><td colspan="6"><p class="ui-empty-state">No hay existencias disponibles para esta selección.</p></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $existencias->links() }}
    </x-sistema.panel>
</div>
@endsection
