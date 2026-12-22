<x-sistema.pagina :titulo="'Despacho regional #'.$fila->id" :volver="route('flujo.despachos.index')">
    <dl class="flujo-dato">
        <div><dt>Origen y destino</dt><dd>{{ $fila->bodega?->etiqueta }} → {{ $fila->destino?->etiqueta }} · {{ $fila->region?->nombre }}</dd></div>
        <div><dt>Enviado por</dt><dd>{{ $fila->emisor?->name }} · {{ $fila->enviado_en->format('d/m/Y H:i') }}</dd></div>
        <div><dt>Recepción física</dt><dd>{{ $fila->recibido_en ? $fila->receptor?->name.' · '.$fila->recibido_en->format('d/m/Y H:i') : 'En tránsito' }}</dd></div>
        @if($fila->observaciones)<div><dt>Observaciones</dt><dd>{{ $fila->observaciones }}</dd></div>@endif
    </dl>
    <x-sistema.panel titulo="Artículos por colaborador">
        <form method="post" action="{{ route('flujo.despachos.recibir', $fila) }}" data-recepcion-despacho class="space-y-3">
            @csrf
            <ul class="divide-y divide-line">
                @foreach($fila->lineas as $linea)
                    <li class="grid gap-2 py-3 sm:grid-cols-3">
                        <div>
                            <p class="font-semibold">{{ $linea->asignacion?->producto?->nombre }} · {{ $linea->cantidad }}</p>
                            <p class="text-sm">{{ $linea->asignacion?->colaborador?->nombre }}</p>
                        </div>
                        @if($puedeRecibir && $linea->condicion !== 'recibido')
                            <label class="ui-label">Condición
                                <select class="ui-input mt-1" name="condiciones[{{ $linea->id }}]" required>
                                    <option value="">Selecciona</option>
                                    @foreach(\App\Models\DespachoRegionalLinea::CONDICIONES as $codigo => $condicion)
                                        <option value="{{ $codigo }}" @selected(old('condiciones.'.$linea->id, $linea->condicion) === $codigo)>{{ $condicion }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="ui-label">Nota de diferencia o resolución
                                <input class="ui-input mt-1" name="notas[{{ $linea->id }}]" maxlength="700" value="{{ old('notas.'.$linea->id, $linea->observaciones) }}">
                            </label>
                        @else
                            <p class="text-sm">{{ \App\Models\DespachoRegionalLinea::CONDICIONES[$linea->condicion] ?? 'Por verificar' }}</p>
                            @if($linea->observaciones)<p class="text-sm">{{ $linea->observaciones }}</p>@endif
                        @endif
                    </li>
                @endforeach
            </ul>
            @if($puedeRecibir && $fila->lineas->contains(fn ($linea) => $linea->condicion !== 'recibido'))
                <x-ui.accion type="submit" variante="primaria">Guardar verificación</x-ui.accion>
            @endif
        </form>
    </x-sistema.panel>
    <script>
        (() => {
            const formulario = document.querySelector('[data-recepcion-despacho]');
            formulario.addEventListener('formdata', ({ formData }) => {
                const verificacion = {condiciones: {}, notas: {}};
                for (const [campo, valor] of [...formData.entries()]) {
                    const coincidencia = /^(condiciones|notas)\[(\d+)\]$/.exec(campo);
                    if (coincidencia) {
                        verificacion[coincidencia[1]][coincidencia[2]] = valor;
                        formData.delete(campo);
                    }
                }
                formData.set('verificacion_json', JSON.stringify(verificacion));
            });
        })();
    </script>
</x-sistema.pagina>
