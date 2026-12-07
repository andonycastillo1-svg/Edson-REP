<x-sistema.panel titulo="Plazos y evidencia operativa">
    <div class="sistema-formulario">
        <label class="text-sm font-semibold">Responsable de requerimientos en central
            <select name="responsable_central_id" class="mt-1 w-full">
                <option value="">Usar operadores autorizados de central</option>
                @foreach($responsablesCentral as $cuenta)
                    <option value="{{ $cuenta->id }}" @selected(old('responsable_central_id', $general['responsable_central_id'] ?? null) == $cuenta->id)>{{ $cuenta->name }}</option>
                @endforeach
            </select>
        </label>
        @foreach([
            'foto_limite' => ['Costo unitario máximo sin foto (Q)', 200, 0, 99999999, '0.01'],
            'plazo_hoja_horas' => ['Plazo de hoja firmada (horas)', 24, 1, 720, 1],
            'preparacion_horas' => ['Plazo de preparación (horas)', 24, 1, 720, 1],
            'aviso_proveedor_dias' => ['Anticipación del aviso de proveedor (días)', 3, 1, 90, 1],
            'aviso_proveedor_atraso' => ['Días de retraso para avisar', 1, 1, 90, 1],
        ] as $clave => [$label, $defecto, $min, $max, $paso])
            <label class="text-sm font-semibold">{{ $label }}
                <input name="{{ $clave }}" type="number" class="mt-1 w-full" min="{{ $min }}" max="{{ $max }}"
                       step="{{ $paso }}" required value="{{ old($clave, $general[$clave] ?? $defecto) }}">
            </label>
        @endforeach
    </div>
</x-sistema.panel>

@php($politica = app(\App\Services\PoliticaReferenciaEconomica::class)->vigente())
<x-sistema.panel titulo="Referencias económicas de RR. HH.">
    <p class="mb-3 text-sm">Los nuevos registros guardan la política aplicada. El resultado sirve para evaluar el caso.</p>
    <div class="grid gap-3 sm:grid-cols-2">
        @foreach($politica['porcentajes'] as $i => $porcentaje)
            <div class="grid grid-cols-2 items-end gap-2 rounded-lg border border-line p-3">
                @if($i < 3)
                    <label class="ui-label">Período {{ $i + 1 }} hasta (%)
                        <input class="ui-input mt-1" type="number" name="referencia_economica[limites][]" required min="1" max="99"
                               value="{{ old('referencia_economica.limites.'.$i, $politica['limites'][$i]) }}">
                    </label>
                @else
                    <p class="text-sm">Antes del vencimiento</p>
                @endif
                <label class="ui-label">Referencia (%)
                    <input class="ui-input mt-1" type="number" name="referencia_economica[porcentajes][]" required min="0" max="100"
                           value="{{ old('referencia_economica.porcentajes.'.$i, $porcentaje) }}">
                </label>
            </div>
        @endforeach
    </div>
    <p class="mt-3 text-sm">La vida útil vencida corresponde al 0 %.</p>
    <fieldset class="mt-3 flex flex-wrap gap-3">
        <legend class="font-semibold">Motivos que usan esta política</legend>
        @foreach(\App\Services\PoliticaReferenciaEconomica::MOTIVOS as $codigo => $motivo)
            <label class="ui-check"><input type="checkbox" name="referencia_economica[motivos][]" value="{{ $codigo }}"
                @checked(in_array($codigo, old('referencia_economica.motivos', $politica['motivos'])))> {{ $motivo }}</label>
        @endforeach
    </fieldset>
</x-sistema.panel>
