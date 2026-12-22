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
                    <option value="{{ $bodega->id }}" @selected((int) ($filtros['bodega'] ?? 0) === $bodega->id)>{{ $bodega->etiqueta }}</option>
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
        <dl aria-label="Totales de la selección" class="mb-4 flex flex-wrap gap-x-6 gap-y-2 text-sm">
            @foreach(['nuevos' => 'Total nuevos', 'usados' => 'Total usados', 'total' => 'Total disponible'] as $clave => $etiqueta)
                <div class="flex items-baseline gap-2">
                    <dt>{{ $etiqueta }}</dt>
                    <dd class="font-semibold tabular-nums">{{ $totales->$clave }}</dd>
                </div>
            @endforeach
        </dl>
        <div class="ui-table-scroll" role="region" aria-label="Existencias disponibles" tabindex="0">
            <table class="ui-table min-w-[610px]">
                <thead><tr>
                    @foreach($columnas as $clave => $etiqueta)
                        <th scope="col" class="whitespace-nowrap" @if($orden === $clave) aria-sort="{{ $direccion === 'asc' ? 'ascending' : 'descending' }}" @endif>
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
                            <td class="min-w-36">{{ $fila->producto }}</td>
                            @foreach($bodegasVisibles as $bodega)
                                @php($saldo = $fila->bodegas[$bodega->id] ?? null)
                                <td class="whitespace-nowrap">
                                    <div class="flex flex-col items-start gap-1">
                                        <x-ui.estado variante="informacion">Nuevos {{ $saldo->nuevos ?? 0 }}</x-ui.estado>
                                        <x-ui.estado>Usados {{ $saldo->usados ?? 0 }}</x-ui.estado>
                                    </div>
                                </td>
                            @endforeach
                            <td>{{ $fila->nuevos }}</td>
                            <td>{{ $fila->usados }}</td>
                            <td class="font-semibold">{{ $fila->total }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="{{ count($columnas) }}"><p class="ui-empty-state">No hay existencias disponibles para esta selección.</p></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $existencias->links() }}
    </x-sistema.panel>
</div>
@endsection
