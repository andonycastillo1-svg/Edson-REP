@extends('layouts.app')
@section('title', 'Nueva asignación')
@section('content')
@php
    $usuario = auth()->user();
    $routePrefix = \App\Services\AccesoInventarioOperativo::prefijo($usuario);
    $puedeElegirNuevo = app(\App\Services\AccesoInventarioOperativo::class)->tiene($usuario, 'asignaciones.entregar_nuevo');
    $configuracion = [
        'contexto' => route($routePrefix.'.asignaciones.contexto'),
        'personas' => route($routePrefix.'.asignaciones.participantes'),
        'productos' => route($routePrefix.'.asignaciones.productos_disponibles'),
        'medioInterno' => \App\Services\RegistrarAsignaciones::MEDIO_INTERNO,
        'maxUnidades' => \App\Services\RegistrarAsignaciones::MAX_UNIDADES,
        'personaInicial' => old('colaborador_codigo', request('colaborador_codigo')),
        'articulosIniciales' => (array) old('items', []),
        'errores' => $errors->getMessages(),
    ];
@endphp
<div class="mx-auto max-w-6xl px-4 py-4">
    <x-ui.encabezado titulo="Nueva asignación">
        <x-ui.accion :href="route($routePrefix.'.asignaciones.index')">Volver a asignaciones</x-ui.accion>
    </x-ui.encabezado>
    <form action="{{ route($routePrefix.'.asignaciones.store') }}" method="POST" class="ui-form space-y-3"
          data-nueva-asignacion="{{ json_encode($configuracion, JSON_THROW_ON_ERROR) }}">
        @csrf
        <input type="hidden" name="solicitud_id" value="{{ old('solicitud_id', (string) \Illuminate\Support\Str::uuid()) }}">
        <section class="ui-panel p-4" aria-labelledby="informacion-asignacion">
            <h2 class="mb-3 text-base font-bold" id="informacion-asignacion">Información de la asignación</h2>
            <div class="grid items-start gap-3 md:grid-cols-3">
                <div class="min-w-0">
                    @if($consolidadosOrigen->isNotEmpty())
                        <x-flujo.consolidado-origen :consolidados="$consolidadosOrigen" />
                    @else
                        <p class="ui-label">Requerimiento de origen</p>
                        <p class="mt-2 text-sm">Asignación independiente</p>
                    @endif
                </div>
                <x-ui.selector-remoto nombre="colaborador_codigo" etiqueta="Colaborador" placeholder="Busca por código, nombre o apellidos"
                    id="buscar-colaborador-asignacion" />
                <label class="ui-label block">Medio de solicitud
                    <select name="medio_solicitud" class="ui-input mt-1">
                        <option value="">Sin especificar</option>
                        @foreach(['Correo', 'WhatsApp'] as $medio)
                            <option value="{{ $medio }}" @selected(old('medio_solicitud') === $medio)>{{ $medio }}</option>
                        @endforeach
                        <option value="{{ \App\Services\RegistrarAsignaciones::MEDIO_INTERNO }}" disabled>Requerimiento interno</option>
                    </select>
                </label>
                <dl class="grid min-w-0 gap-2 rounded-lg border border-line bg-slate-50 px-3 py-2 text-sm sm:grid-cols-2 lg:grid-cols-4 md:col-span-3"
                    id="ficha-colaborador" aria-label="Colaborador seleccionado" hidden>
                    <div class="min-w-0"><dt class="text-xs font-semibold text-muted">Nombre completo</dt><dd class="break-words font-semibold" data-persona="nombre"></dd></div>
                    <div class="min-w-0"><dt class="text-xs font-semibold text-muted">Código</dt><dd class="break-words" data-persona="codigo"></dd></div>
                    <div class="min-w-0"><dt class="text-xs font-semibold text-muted">Puesto</dt><dd class="break-words" data-persona="puesto"></dd></div>
                    <div class="min-w-0"><dt class="text-xs font-semibold text-muted">Región</dt><dd class="break-words" data-persona="region"></dd></div>
                </dl>
            </div>
        </section>

        <section class="ui-panel space-y-3 p-4" aria-labelledby="titulo-productos">
            <h2 class="text-base font-bold" id="titulo-productos">Productos</h2>
            <p class="text-sm text-muted" id="estado-productos" role="status">Selecciona un colaborador para consultar las existencias disponibles.</p>
            <ul class="space-y-1 rounded-lg border border-line px-3" id="productos-pendientes" aria-label="Productos pendientes del requerimiento" hidden></ul>
            <div id="items-wrapper" class="space-y-2"></div>
            <button type="button" class="ui-btn-secondary" id="add-item" disabled>Agregar otro producto</button>
            <template id="item-template">
                <fieldset class="item-row grid gap-3 rounded-lg border border-line p-3 sm:grid-cols-2 lg:grid-cols-4" data-item>
                    <legend class="sr-only" data-numero-producto>Producto</legend>
                    <label class="ui-label min-w-0">Bodega
                        <select data-campo="bodega_id" class="ui-input mt-1" required>
                            <option value="">Selecciona una bodega</option>
                            @foreach($bodegas as $bodega)
                                <option value="{{ $bodega->id }}">{{ $bodega->etiqueta }}</option>
                            @endforeach
                        </select>
                    </label>
                    <x-ui.selector-remoto campo="producto_codigo" etiqueta="Producto" placeholder="Busca por código, nombre o descripción"
                        class="lg:col-span-2" />
                    <div class="flex flex-wrap items-end justify-between gap-2">
                        <label class="ui-label" data-cantidad>Unidades
                            <input type="number" min="1" value="1" step="1" class="ui-input mt-1 w-24" data-campo="cantidad_asignada" required>
                        </label>
                        <button type="button" class="ui-btn-secondary ml-auto !w-auto" data-quitar>Quitar</button>
                    </div>
                    <p class="text-sm text-muted sm:col-span-2 lg:col-span-4" data-surtido role="status" hidden></p>
                    <ul class="space-y-1 text-sm font-medium text-red-700 sm:col-span-2 lg:col-span-4" data-errores-articulo hidden></ul>
                    <label class="ui-label" data-sustitucion hidden>Sustituye una asignación
                        <select data-campo="sustituir_asignacion_id" class="ui-input mt-1" disabled></select>
                    </label>
                    <label class="ui-label" data-motivo-reemplazo hidden>Motivo del reemplazo
                        <select data-campo="motivo_asignacion" class="ui-input mt-1" disabled>
                            <option value="">Selecciona el motivo</option>
                            @foreach($motivos as $razon)
                                <option value="{{ $razon->codigo }}">{{ $razon->nombre }}</option>
                            @endforeach
                        </select>
                    </label>
                    <fieldset data-condicion-anterior class="space-y-2 rounded-lg border border-line p-3 sm:col-span-2 lg:col-span-4" hidden disabled>
                        <legend class="px-1 text-sm font-semibold">Artículo anterior</legend>
                        @include('admin.asignaciones.condicion', [
                            'opcional' => true, 'etiquetaCondicion' => 'Resultado de la verificación',
                            'textoSinCondicion' => 'Sin verificación confirmada',
                        ])
                        <p class="text-sm">Si queda sin verificar, la custodia anterior seguirá identificada como pendiente de retorno.</p>
                    </fieldset>
                    @if($puedeElegirNuevo)
                        <details class="sm:col-span-2 lg:col-span-4">
                            <summary class="cursor-pointer text-sm font-semibold">Entregar inventario nuevo por excepción</summary>
                            <label class="mt-2 block text-sm">Motivo para elegir nuevo
                                <input data-campo="motivo_inventario_nuevo" maxlength="500" class="mt-1 w-full rounded-xl border-slate-300">
                            </label>
                        </details>
                    @endif
                </fieldset>
            </template>
        </section>

        <section class="ui-panel space-y-3 p-4" aria-labelledby="titulo-entrega">
            <h2 class="text-base font-bold" id="titulo-entrega">Entrega</h2>
            <div class="grid gap-3 sm:grid-cols-2">
                <label class="ui-label">Modalidad de entrega
                    <select class="ui-input mt-1" name="modalidad">
                        <option value="directa">Entrega directa</option>
                        <option value="tercero" @selected(old('modalidad') === 'tercero')>Por supervisor, coordinador u otro responsable</option>
                        @if(app(\App\Services\AccesoInventarioOperativo::class)->tiene($usuario, 'despachos.crear'))
                            <option value="regional" @selected(old('modalidad') === 'regional')>Preparar despacho regional</option>
                        @endif
                    </select>
                </label>
                <label class="ui-label" @if(old('modalidad') !== 'tercero') hidden @endif>Nombre del tercero (opcional)
                    <input name="tercero" value="{{ old('tercero') }}" maxlength="180" class="ui-input mt-1" @disabled(old('modalidad') !== 'tercero')>
                </label>
            </div>
            <x-sistema.campos-nativos modulo="asignaciones" />
            <x-sistema.campos modulo="asignaciones" />
            <p class="text-sm text-muted" id="entrega-ayuda">Al guardar, registras la entrega directa al colaborador.</p>
        </section>

        <button type="submit" class="ui-btn-primary" aria-describedby="entrega-ayuda" disabled>Guardar asignación</button>
    </form>
</div>

@include('admin.asignaciones.condicion-script')
@endsection
