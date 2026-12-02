@php($condiciones = \App\Services\DevolverCustodiaCompleta::CONDICIONES)
<div class="space-y-3" data-clasificacion-baja>
    <ul class="divide-y divide-line">
        @foreach($filas as $fila)
            <li class="py-3 first:pt-0">
                <fieldset data-articulo="{{ $fila['id'] }}" data-total="{{ $fila['cantidad'] }}"
                          class="grid gap-3 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.5fr)]">
                    <legend class="font-semibold">{{ $fila['producto'] }} · {{ $fila['codigo'] }}</legend>
                    <div class="min-w-0 text-sm">
                        <p>{{ $fila['cantidad'] }} bajo custodia · {{ $fila['bodega'] }}</p>
                        <p>Salida {{ $fila['entrega'] ?? 'sin fecha' }}</p>
                        <p>Vida restante {{ $fila['restante'] === null ? 'sin dato' : round($fila['restante'] / 86400, 1).' días' }}</p>
                    </div>
                    <div class="grid grid-cols-3 items-end gap-2">
                        @foreach($condiciones as $clave => $etiqueta)
                            <label class="ui-label mb-0 min-w-0 text-sm">{{ $etiqueta }}
                                <input class="ui-input mt-1" type="number" inputmode="numeric" step="1" min="0" max="{{ $fila['cantidad'] }}" required
                                       name="articulos[{{ $fila['id'] }}][{{ $clave }}]" data-condicion="{{ $clave }}"
                                       value="{{ old('articulos.'.$fila['id'].'.'.$clave, $fila['recepcion'][$clave] ?? 0) }}">
                            </label>
                        @endforeach
                    </div>
                    @if($errors->has('articulos.'.$fila['id']) || $errors->has('articulos.'.$fila['id'].'.*'))
                        <p class="text-sm text-red-800">{{ $errors->first('articulos.'.$fila['id']) ?: $errors->first('articulos.'.$fila['id'].'.*') }}</p>
                    @endif
                    <p class="text-sm text-amber-800 lg:col-span-2" data-cantidad-faltante></p>
                </fieldset>
            </li>
        @endforeach
    </ul>
    <input type="hidden" name="articulos_json" disabled>
    @error('articulos')<p class="ui-alert-error">{{ $message }}</p>@enderror
    <div class="rounded-lg border border-line bg-subtle p-3 text-sm" aria-live="polite">
        <p class="font-semibold">{{ $esVerificacion ? 'Movimientos al confirmar' : 'Totales de la recepción provisional' }}</p>
        <p><span data-total-condicion="buen_estado">0</span> {{ $esVerificacion ? 'ingresarán como usadas' : 'en buen estado' }} ·
            <span data-total-condicion="danado">0</span> dañadas{{ $esVerificacion ? ' fuera de disponibilidad' : '' }} ·
            <span data-total-condicion="sin_retorno">0</span> faltantes{{ $esVerificacion ? ' sin entrada' : '' }}</p>
    </div>
</div>
<script>
(() => {
    const clasificacion = document.querySelector('[data-clasificacion-baja]');
    const formulario = clasificacion.closest('form');
    const grupos = Array.from(clasificacion.querySelectorAll('[data-articulo]'));

    function actualizar() {
        const totales = {buen_estado: 0, danado: 0, sin_retorno: 0};
        for (const grupo of grupos) {
            const campos = Array.from(grupo.querySelectorAll('[data-condicion]'));
            let suma = 0;
            for (const campo of campos) {
                const cantidad = campo.valueAsNumber || 0;
                suma += cantidad;
                totales[campo.dataset.condicion] += cantidad;
            }
            const esperado = Number(grupo.dataset.total);
            const mensaje = suma === esperado ? '' : 'Las condiciones deben sumar ' + esperado + ' unidades.';
            campos[0].setCustomValidity(mensaje);
            grupo.querySelector('[data-cantidad-faltante]').textContent = mensaje;
        }
        for (const [condicion, total] of Object.entries(totales)) {
            clasificacion.querySelector('[data-total-condicion="' + condicion + '"]').textContent = total;
        }
    }

    clasificacion.addEventListener('input', actualizar);
    actualizar();
    formulario.addEventListener('submit', (evento) => {
        if (evento.defaultPrevented) return;
        const cantidades = {};
        for (const grupo of grupos) {
            cantidades[grupo.dataset.articulo] = Object.fromEntries(Array.from(
                grupo.querySelectorAll('[data-condicion]'), campo => [campo.dataset.condicion, campo.valueAsNumber]
            ));
        }
        const datos = formulario.elements.articulos_json;
        datos.value = JSON.stringify(cantidades);
        datos.disabled = false;
        // El JSON evita que PHP recorte formularios con muchos artículos.
        formulario.addEventListener('formdata', ({ formData }) => {
            for (const clave of Array.from(formData.keys())) {
                if (clave.startsWith('articulos[')) formData.delete(clave);
            }
        }, { once: true });
    });
})();
</script>
