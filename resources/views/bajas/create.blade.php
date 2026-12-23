@extends('layouts.app')

@section('title', $directa ? 'Registrar devolución directa' : 'Registrar recepción por baja')
@section('content')
@php
    $vida = app(\App\Services\AsignacionVidaUtilService::class);
    $filas = $articulos->map(fn ($fila) => [
        'id' => $fila->id, 'producto' => $fila->producto?->nombre, 'codigo' => $fila->producto_codigo,
        'bodega' => $fila->bodega?->etiqueta, 'cantidad' => $fila->cantidad_asignada,
        'entrega' => ($fila->entrega?->salida_en ?? $fila->fecha)?->format('d/m/Y H:i'),
        'restante' => $vida->restante($fila, now()),
    ]);
@endphp
<div class="space-y-4">
    <x-ui.encabezado :titulo="$directa ? 'Registrar devolución directa' : 'Registrar recepción por baja'" :descripcion="$colaborador->nombre.' — '.$colaborador->codigo">
        <x-ui.accion :href="route('bajas.index')">Volver a devoluciones</x-ui.accion>
        @if($directa)
            <x-ui.accion :href="route('bajas.create', $colaborador)">Recepción provisional</x-ui.accion>
        @elseif($puedeDirecta)
            <x-ui.accion :href="route('bajas.create', [$colaborador, 'directa' => 1])">Registrar devolución directa</x-ui.accion>
        @endif
    </x-ui.encabezado>
    <div class="ui-panel p-3 text-sm"><strong>{{ $colaborador->region?->nombre }}</strong> · {{ $colaborador->puesto }} · Registra {{ auth()->user()->name }}</div>

    <form action="{{ route('bajas.store', $colaborador) }}" method="post" enctype="multipart/form-data" class="space-y-4">
        @csrf
        @if($directa)<input type="hidden" name="directa" value="1">@endif
        <x-sistema.panel :titulo="$directa ? 'Datos de la devolución' : 'Datos de recepción provisional'">
            <div class="grid gap-3 md:grid-cols-3">
                <label class="ui-label">Bodega de destino
                    <select required name="bodega_id" class="ui-input mt-1">
                        <option value="">Selecciona una bodega</option>
                        @foreach($bodegas as $bodega)
                            <option value="{{ $bodega->id }}" @selected((string) $bodega->id === (string) old('bodega_id', $bodegas->count() === 1 ? $bodega->id : ''))>{{ $bodega->etiqueta }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="ui-label">Fecha y hora de recepción
                    <input required class="ui-input mt-1" type="datetime-local" name="recibido_en" value="{{ old('recibido_en', now()->format('Y-m-d\TH:i')) }}">
                </label>
                <label class="ui-label">Motivo de baja
                    <select name="motivo" class="ui-input mt-1">
                        <option value="">Sin registrar</option>
                        @foreach(\App\Models\BajaPersonal::MOTIVOS as $valor => $motivo)
                            <option value="{{ $valor }}" @selected(old('motivo') === $valor)>{{ $motivo }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="ui-label md:col-span-2">Observaciones
                    <textarea class="ui-input mt-1" name="observaciones" maxlength="2000" rows="2">{{ old('observaciones') }}</textarea>
                </label>
                <label class="ui-label">Evidencia opcional
                    <input type="file" name="evidencia" accept=".pdf,.png,.jpg,.jpeg,.webp" class="ui-input mt-1">
                </label>
            </div>
        </x-sistema.panel>
        <x-sistema.panel titulo="Clasifica los artículos">
            <p class="mb-3 text-sm">{{ $directa
                ? 'Clasifica cada artículo. Al confirmar se registrarán las entradas correspondientes en la bodega seleccionada.'
                : 'Selecciona una condición por artículo. La bodega revisará esta recepción antes de registrar las entradas de inventario.' }}</p>
            @include('bajas.clasificar', ['esVerificacion' => false])
        </x-sistema.panel>
        @if($directa)
            <label class="ui-check my-3"><input type="checkbox" name="confirmar" value="1" required> Confirmo la revisión física y el ingreso a la bodega seleccionada.</label>
        @endif
        <x-ui.accion type="submit" variante="primaria">{{ $directa ? 'Registrar y confirmar devolución' : 'Guardar recepción provisional' }}</x-ui.accion>
    </form>
</div>
@endsection
