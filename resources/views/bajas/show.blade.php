@extends('layouts.app')

@section('title', 'Devolución por baja')
@section('content')
@php
    $estados = \App\Models\BajaPersonal::ESTADOS;
    $condiciones = \App\Services\DevolverCustodiaCompleta::CONDICIONES;
    $incidencias = $registro->lineas->contains(fn ($fila) => filled($fila->incidencias));
    $rango = fn ($min, $max) => $min === null ? 'Sin dato' : ($min === $max ? round($min / 86400, 1).' días' : round($min / 86400, 1).'–'.round($max / 86400, 1).' días');
@endphp
<div class="space-y-4">
    <x-ui.encabezado :titulo="'Devolución por baja #'.$registro->id" :descripcion="$registro->colaborador->nombre.' — '.$registro->colaborador_codigo">
        <x-ui.accion :href="route('bajas.index')">Volver a devoluciones</x-ui.accion>
        @if($exportar)
            <x-ui.accion :href="route('bajas.exportar', [$registro, 'excel'])" icono="archivo">Exportar Excel</x-ui.accion>
            <x-ui.accion :href="route('bajas.exportar', [$registro, 'pdf'])" icono="archivo">Descargar PDF</x-ui.accion>
        @endif
    </x-ui.encabezado>
    <x-sistema.panel titulo="Datos del expediente">
        <x-ui.estado :variante="$registro->estado === 'pendiente' ? 'pendiente' : 'exito'">{{ $estados[$registro->estado] }}</x-ui.estado>
        <dl class="flujo-dato mt-3">
            <div><dt>Puesto</dt><dd>{{ $registro->colaborador->puesto ?? '—' }}</dd></div>
            <div><dt>Región y bodega</dt><dd>{{ $registro->region->nombre }} · {{ $registro->bodega->nombre }}</dd></div>
            <div><dt>Motivo de baja</dt><dd>{{ \App\Models\BajaPersonal::MOTIVOS[$registro->motivo] ?? 'Sin registrar' }}</dd></div>
            <div><dt>Recibió</dt><dd>{{ $registro->receptor->name }} · {{ $registro->recibido_en->format('d/m/Y H:i') }}</dd></div>
            @if($registro->verificado_en)
                <div><dt>Verificó</dt><dd>{{ $registro->verificador->name }} · {{ $registro->verificado_en->format('d/m/Y H:i') }}</dd></div>
            @endif
        </dl>
        @if($registro->observaciones)<p class="mt-3 whitespace-pre-wrap">{{ $registro->observaciones }}</p>@endif
        @if($registro->justificacion)<p class="mt-3 whitespace-pre-wrap"><strong>Justificación de la verificación</strong> {{ $registro->justificacion }}</p>@endif
        @if($registro->evidencia)<a class="flujo-enlace mt-3 inline-block" href="{{ route('bajas.evidencia', $registro) }}">Descargar evidencia de recepción</a>@endif
    </x-sistema.panel>

    @if($verificar)
        @php($filas = $registro->lineas->map(fn ($fila) => $fila->custodia + ['id' => $fila->asignacion_id, 'cantidad' => $fila->cantidad, 'recepcion' => $fila->recepcion]))
        <form action="{{ route('bajas.verificar', $registro) }}" method="post" class="space-y-4"
              data-confirmar="¿Confirmar la devolución con la clasificación indicada? La bodega registrará los ingresos correspondientes.">
            @csrf
            <x-sistema.panel titulo="Verificación física">
                <p class="mb-3 text-sm">Revisa la condición de cada artículo. Si cambias la clasificación del supervisor, escribe la justificación.</p>
                @include('bajas.clasificar', ['esVerificacion' => true])
                <label class="ui-label mt-3">Justificación de las diferencias
                    <textarea class="ui-input mt-1" name="justificacion" rows="2" maxlength="2000">{{ old('justificacion') }}</textarea>
                </label>
                @error('justificacion')<p class="ui-alert-error">{{ $message }}</p>@enderror
                <label class="ui-check my-3"><input type="checkbox" name="confirmar" value="1" required> Confirmo la revisión física y los movimientos indicados.</label>
                <x-ui.accion type="submit" variante="primaria">Confirmar devolución</x-ui.accion>
            </x-sistema.panel>
        </form>
    @endif

    <x-sistema.panel titulo="Historial de clasificación">
        <div class="ui-table-scroll" role="region" aria-label="Clasificación original y verificada" tabindex="0">
            <table class="ui-table min-w-[650px]">
                <thead><tr><th>Producto</th><th>Asignados</th><th>Recepción provisional</th><th>Verificación</th>@if($expediente)<th>Costo unitario</th><th>Vida original</th>@endif</tr></thead>
                <tbody>
                    @foreach($registro->lineas as $fila)
                        <tr>
                            <th scope="row">{{ $fila->custodia['producto'] }}<span class="block text-sm font-normal">{{ $fila->custodia['codigo'] }} · {{ $fila->custodia['bodega'] }}</span></th>
                            <td>{{ $fila->cantidad }}</td>
                            @foreach([$fila->recepcion, $fila->verificacion] as $clasificacion)
                                <td>
                                    @if($clasificacion === null)Pendiente
                                    @else
                                        @foreach($condiciones as $clave => $etiqueta)
                                            <p>{{ $etiqueta }} · {{ $clasificacion[$clave] }}</p>
                                        @endforeach
                                    @endif
                                </td>
                            @endforeach
                            @if($expediente)
                                <td>{{ $fila->custodia['costo'] === null ? 'Sin dato' : app(\App\Sistema\IdentidadEmpresa::class)->simboloMoneda().' '.number_format($fila->custodia['costo'], 2) }}</td>
                                <td>{{ $fila->custodia['meses'] ? $fila->custodia['meses'].' meses' : 'Sin dato' }}</td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-sistema.panel>

    @if($expediente)
        <x-sistema.panel titulo="Evaluación de Recursos Humanos">
            @if($incidencias)
                <p class="mb-3 text-sm">Referencia económica para revisión de RR. HH. La decisión queda registrada en el seguimiento.</p>
                <div class="ui-table-scroll" role="region" aria-label="Incidencias y referencias económicas" tabindex="0">
                    <table class="ui-table min-w-[970px]">
                        <thead><tr><th>Producto y condición</th><th>Cantidad</th><th>Costo unitario y total</th><th>Entrega e inicio de uso</th><th>Vida original</th><th>Tiempo utilizado</th><th>Vida restante</th><th>Referencia</th></tr></thead>
                        <tbody>
                            @foreach($registro->lineas as $fila)
                                @foreach($fila->incidencias ?? [] as $condicion => $info)
                                    <tr>
                                        <th scope="row">{{ $fila->custodia['producto'] }}<span class="block text-sm font-normal">{{ $fila->custodia['codigo'] }} · {{ $condiciones[$condicion] }}</span></th>
                                        <td>{{ $info['cantidad'] }}</td>
                                        <td>@if($fila->custodia['costo'] !== null) {{ app(\App\Sistema\IdentidadEmpresa::class)->simboloMoneda() }} {{ number_format($fila->custodia['costo'], 2) }} / {{ app(\App\Sistema\IdentidadEmpresa::class)->simboloMoneda() }} {{ number_format($info['costo_total'], 2) }} @else Sin dato @endif</td>
                                        <td>{{ $fila->custodia['entrega'] ?? 'Sin fecha' }}<br>{{ $fila->custodia['inicio'] ?? 'Inicio sin acreditar' }}</td>
                                        <td>{{ $fila->custodia['meses'] ? $fila->custodia['meses'].' meses' : 'Sin dato' }}</td>
                                        <td>{{ $rango($info['uso_min'], $info['uso_max']) }}</td>
                                        <td>{{ $rango($info['vida_min'], $info['vida_max']) }}</td>
                                        <td>@if($info['importe'] === null){{ \App\Models\BajaPersonalLinea::estadoReferencia($info) }}
                                            @else {{ app(\App\Sistema\IdentidadEmpresa::class)->simboloMoneda() }} {{ number_format($info['importe'], 2) }} @endif</td>
                                    </tr>
                                @endforeach
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <p>Todos los artículos se recibieron en buen estado.</p>
            @endif
            @if($registro->actuaciones->isNotEmpty())
                <ol class="mt-3 divide-y divide-line">
                    @foreach($registro->actuaciones as $actuacion)
                        <li class="py-2">
                            <p class="text-sm font-semibold">{{ $actuacion->usuario->name }} · {{ $actuacion->created_at->format('d/m/Y H:i') }} · {{ $actuacion->cierre ? 'Cierre' : 'Seguimiento' }}</p>
                            <p class="whitespace-pre-wrap">{{ $actuacion->nota }}</p>
                        </li>
                    @endforeach
                </ol>
            @endif
            @if($gestionar)
                <form method="post" action="{{ route('bajas.seguimiento', $registro) }}" class="mt-3 space-y-3">
                    @csrf
                    <label class="ui-label">Nota de Recursos Humanos
                        <textarea required maxlength="2000" class="ui-input mt-1" name="nota" rows="2">{{ old('nota') }}</textarea>
                    </label>
                    <div class="flex flex-wrap gap-2">
                        <x-ui.accion type="submit" variante="primaria">Guardar seguimiento</x-ui.accion>
                        <x-ui.accion type="submit" name="cierre" value="1" data-confirmar="¿Finalizar la evaluación de este expediente?">Cerrar evaluación</x-ui.accion>
                    </div>
                </form>
            @endif
        </x-sistema.panel>
    @endif
</div>
@endsection
