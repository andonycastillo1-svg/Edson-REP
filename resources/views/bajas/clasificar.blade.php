@php
    $condiciones = [
        'buen_estado' => ['Buen estado', 'text-brand has-[:checked]:bg-blue-50'],
        'danado' => ['Dañado', 'text-amber-800 has-[:checked]:bg-amber-50'],
        'sin_retorno' => ['No entregado', 'text-red-800 has-[:checked]:bg-red-50'],
    ];
    $intentoAnterior = old('clasificacion') !== null;
@endphp
<div class="space-y-3" data-clasificacion-baja>
    <div class="ui-table-scroll" role="region" aria-label="Condición de los artículos" tabindex="0">
        <table class="ui-table table-fixed">
            <colgroup>
                <col>
                <col span="2" class="w-[3.125rem] sm:w-[18%]">
                <col class="w-[4.125rem] sm:w-[18%]">
            </colgroup>
            <thead>
                <tr>
                    <th scope="col" class="!px-2 sm:!px-3">Producto</th>
                    @foreach($condiciones as [$etiqueta])
                        <th scope="col" class="break-words !px-0 !text-center !text-xs sm:!text-sm">{{ $etiqueta }}</th>
                    @endforeach
                </tr>
            </thead>
            @foreach($filas as $fila)
                @php
                    $id = $fila['id'];
                    $recepcion = $fila['recepcion'] ?? [];
                    // La recepción almacena un total por condición. Distribúyelo entre las filas en un orden fijo.
                    $fin = 0;
                    $limites = [];
                    foreach ($condiciones as $clave => $_) {
                        $fin += $recepcion[$clave] ?? 0;
                        $limites[$clave] = $fin;
                    }
                    $error = $errors->first('articulos.'.$id)
                        ?: $errors->first('clasificacion.'.$id)
                        ?: $errors->first('clasificacion.'.$id.'.*');
                @endphp
                <tbody data-articulo="{{ $id }}">
                    @for($unidad = 0; $unidad < $fila['cantidad']; $unidad++)
                        @php
                            $seleccion = old('clasificacion.'.$id.'.'.$unidad);
                            if (!$intentoAnterior) {
                                foreach ($limites as $clave => $limite) {
                                    if ($unidad < $limite) {
                                        $seleccion = $clave;
                                        break;
                                    }
                                }
                            }
                            $nombre = $fila['producto'] ?? $fila['codigo'];
                            $ordinal = 'Unidad '.($unidad + 1).' de '.$fila['cantidad'];
                            $nombreUnidad = $fila['cantidad'] > 1 ? $nombre.' · '.$ordinal : $nombre;
                        @endphp
                        <tr>
                            <th scope="row" class="break-words !px-2 sm:!px-3">
                                @if($unidad === 0)
                                    {{ $nombre }}
                                    <span class="block text-xs font-normal text-muted">{{ $fila['codigo'] }} · {{ $fila['bodega'] }}</span>
                                    <span class="block text-xs font-normal text-muted">Salida {{ $fila['entrega'] ?? 'sin fecha' }} · Vida restante {{ $fila['restante'] === null ? 'sin dato' : round($fila['restante'] / 86400, 1).' días' }}</span>
                                @else
                                    <span class="sr-only">{{ $nombre }}</span>
                                @endif
                                @if($fila['cantidad'] > 1)
                                    <span class="block text-xs font-medium text-muted">{{ $ordinal }}</span>
                                @endif
                            </th>
                            @foreach($condiciones as $clave => [$etiqueta, $estilo])
                                <td class="!px-0.5 !py-1 sm:!px-1">
                                    <label class="flex min-h-11 cursor-pointer items-center justify-center rounded-lg {{ $estilo }}">
                                        <input class="h-4 w-4 text-current" type="radio" required
                                               name="clasificacion[{{ $id }}][{{ $unidad }}]" value="{{ $clave }}"
                                               data-condicion aria-label="{{ $nombreUnidad }} · {{ $etiqueta }}" @checked($seleccion === $clave)>
                                    </label>
                                </td>
                            @endforeach
                        </tr>
                    @endfor
                    @if($error)
                        <tr><td colspan="4" class="text-red-800">{{ $error }}</td></tr>
                    @endif
                </tbody>
            @endforeach
        </table>
    </div>
    @error('clasificacion_json')<p class="ui-alert-error">{{ $message }}</p>@enderror
    @error('clasificacion')<p class="ui-alert-error">{{ $message }}</p>@enderror
    @error('articulos')<p class="ui-alert-error">{{ $message }}</p>@enderror
    <div class="rounded-lg border border-line bg-subtle p-3 text-sm" aria-live="polite" data-resumen-clasificacion hidden>
        <p class="font-semibold">{{ $esVerificacion ? 'Movimientos al confirmar' : 'Totales de la recepción provisional' }}</p>
        <p><span data-total-condicion="buen_estado">0</span> {{ $esVerificacion ? 'ingresarán como usadas' : 'en buen estado' }} ·
            <span data-total-condicion="danado">0</span> dañadas{{ $esVerificacion ? ' fuera de disponibilidad' : '' }} ·
            <span data-total-condicion="sin_retorno">0</span> faltantes{{ $esVerificacion ? ' sin entrada' : '' }} ·
            <span data-pendientes>0</span> por clasificar</p>
    </div>
</div>
<script>
(() => {
    const clasificacion = document.querySelector('[data-clasificacion-baja]');
    const formulario = clasificacion.closest('form');
    const grupos = Array.from(clasificacion.querySelectorAll('[data-articulo]'));
    const unidades = new Set(Array.from(clasificacion.querySelectorAll('[data-condicion]'), campo => campo.name));
    const pendientes = clasificacion.querySelector('[data-pendientes]');

    function actualizar() {
        const totales = {buen_estado: 0, danado: 0, sin_retorno: 0};
        const seleccionados = clasificacion.querySelectorAll('[data-condicion]:checked');
        for (const campo of seleccionados) {
            totales[campo.value]++;
        }
        for (const [condicion, total] of Object.entries(totales)) {
            clasificacion.querySelector('[data-total-condicion="' + condicion + '"]').textContent = total;
        }
        pendientes.textContent = unidades.size - seleccionados.length;
    }

    clasificacion.addEventListener('change', actualizar);
    actualizar();
    clasificacion.querySelector('[data-resumen-clasificacion]').hidden = false;

    formulario.addEventListener('formdata', ({ formData }) => {
        const marcas = Object.fromEntries(grupos.map(grupo => [
            grupo.dataset.articulo,
            Array.from(grupo.querySelectorAll('[data-condicion]:checked'), campo => campo.value),
        ]));
        // El JSON evita que PHP recorte formularios con muchos artículos.
        formData.set('clasificacion_json', JSON.stringify(marcas));
        for (const nombre of unidades) formData.delete(nombre);
    });
})();
</script>
