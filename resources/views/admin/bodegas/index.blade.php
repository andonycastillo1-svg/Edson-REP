@extends('layouts.app')

@section('title', 'Bodegas')

@section('content')
@php
    $usuario = auth()->user();
    $permisos = app(\App\Sistema\Permisos::class);
    $esAdmin = $usuario->rolOperativo() === 1;
    $prefijo = $esAdmin ? 'admin' : 'operador';
    $traslados = $prefijo.'.operaciones.traslados';
    $origenes = $permisos->ruta($usuario, $traslados.'.create')
        ? app(\App\Services\AccesoInventarioOperativo::class)->bodegasPara($usuario, 'traslados.crear')
        : [];
    $puedeEditar = $esAdmin && $permisos->ruta($usuario, 'admin.bodegas.edit');
    $puedeEliminar = $esAdmin && $permisos->ruta($usuario, 'admin.bodegas.destroy');
    $puedeAgregarStock = $esAdmin && $permisos->ruta($usuario, 'admin.bodegas.entrada');
@endphp

<div class="space-y-4">
    <x-ui.encabezado titulo="Bodegas" descripcion="Consulta las existencias y las operaciones disponibles por bodega.">
        <x-ui.exportar-excel modulo="bodegas" />
        @if($esAdmin && $permisos->ruta($usuario, $traslados.'.index'))
            <x-ui.accion :href="route($traslados.'.index')" icono="traslado">Revisar traslados</x-ui.accion>
        @endif
        @if($puedeEditar)
            <x-ui.accion :href="route('sistema.vigencia', ['catalogo' => 'bodegas'])">Activar o inactivar</x-ui.accion>
        @endif
        @if($esAdmin && $permisos->ruta($usuario, 'admin.bodegas.create'))
            <x-ui.accion :href="route('admin.bodegas.create')" variante="primaria">Nueva bodega</x-ui.accion>
        @endif
    </x-ui.encabezado>

    <div class="flex flex-wrap items-center gap-2">
        <x-sistema.enlace-datos modulo="bodegas" />
    </div>
    <x-sistema.consulta-campos :tabla="$tablaCampos" :conservar="['q', 'estado']" />
    <form method="GET" class="flex flex-wrap items-end gap-2" aria-label="Filtrar bodegas">
        <x-sistema.conservar-filtros-campos :tabla="$tablaCampos" />
        <label class="ui-label grow">Buscar bodega
            <input type="search" name="q" class="ui-input mt-1" value="{{ request('q') }}" maxlength="150" placeholder="Nombre, ubicación o tipo">
        </label>
        <x-sistema.filtro-estado :estado="$estado" />
        <button class="ui-btn-primary">Buscar</button>
        <a class="ui-btn-secondary" href="{{ url()->current() }}">Limpiar</a>
    </form>
    <p class="text-sm">{{ $bodegas->total() }} bodegas · {{ $tipos['Principal'] ?? 0 }} principales · {{ $tipos['Regional'] ?? 0 }} regionales</p>

    <div class="grid gap-4 sm:grid-cols-2 2xl:grid-cols-3">
        @forelse($bodegas as $bodega)
            @php
                $esPropia = (int) $bodega->id === (int) $usuario->bodega_id;
                $puedeTrasladar = in_array($bodega->id, $origenes, true);
                $soloConsulta = !$puedeTrasladar && !$puedeEditar && !$puedeEliminar && !$puedeAgregarStock;
            @endphp

            <article class="ui-card flex min-w-0 flex-col gap-4 p-4 sm:p-5">
                <div class="flex items-start gap-3">
                    <span class="ui-module-icon"><x-ui.icono nombre="bodega" /></span>
                    <div class="min-w-0">
                        <h2 class="break-words text-lg font-semibold">{{ $bodega->etiqueta ?? ('Bodega #'.$bodega->id) }}</h2>
                        <p class="mt-1 break-words text-sm">@if(blank($bodega->ubicacion))Sin ubicación registrada · @endif ID {{ $bodega->id }}</p>
                    </div>
                </div>
                <div class="flex flex-wrap gap-2">
                    <x-ui.estado :variante="$bodega->tipo === 'Principal' ? 'informacion' : 'neutra'">{{ $bodega->tipo ?? 'Sin tipo' }}</x-ui.estado>
                    @unless($bodega->activo)<span class="ui-badge ui-badge-warning">Inactiva</span>@endunless
                    @if($esPropia)<x-ui.estado>Bodega asignada</x-ui.estado>@endif
                    @if(!$esAdmin && !$esPropia && $puedeTrasladar)<x-ui.estado>Acceso operativo</x-ui.estado>@endif
                    @if($soloConsulta)<x-ui.estado>Solo consulta</x-ui.estado>@endif
                </div>
                <dl class="grid grid-cols-2 gap-2 rounded-lg bg-subtle p-3 text-sm">
                    <div><dt class="text-muted">Productos</dt><dd class="mt-1 font-semibold tabular-nums">{{ number_format($bodega->items_count) }}</dd></div>
                    <div><dt class="text-muted">Unidades disponibles</dt><dd class="mt-1 font-semibold tabular-nums">{{ number_format($bodega->stock_total) }}</dd></div>
                </dl>
                <x-sistema.detalle-campos :tabla="$tablaCampos" :registro="$bodega->id" />

                <div class="ui-card-actions mt-auto">
                    @rutaDisponible($prefijo.'.bodegas.show')
                        <x-ui.accion :href="route($prefijo.'.bodegas.show', $bodega)" icono="caja">Inventario</x-ui.accion>
                    @endrutaDisponible
                    @if($puedeTrasladar && $bodega->activo)
                        <x-ui.accion :href="route($traslados.'.create', ['origen' => $bodega->id])" icono="traslado">Trasladar</x-ui.accion>
                    @endif
                    @if($puedeEditar)
                        <x-ui.accion :href="route('admin.bodegas.edit', $bodega)">Editar</x-ui.accion>
                    @endif
                    @if($puedeEliminar)
                        <form method="POST" action="{{ route('admin.bodegas.destroy', $bodega) }}" data-confirmar="¿Eliminar esta bodega?">
                            @csrf @method('DELETE')
                            <x-ui.accion variante="riesgo" type="submit">Eliminar</x-ui.accion>
                        </form>
                    @endif
                </div>
            </article>
        @empty
            <p class="ui-empty-state sm:col-span-full">No hay bodegas con estos filtros.</p>
        @endforelse
    </div>
    {{ $bodegas->links() }}
</div>
@endsection
