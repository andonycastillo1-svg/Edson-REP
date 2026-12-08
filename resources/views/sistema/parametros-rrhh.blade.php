@php($politica = app(\App\Services\PoliticaReferenciaEconomica::class)->vigente())
<x-sistema.panel titulo="Recursos Humanos">
    <p class="mb-3 text-sm">Los nuevos registros guardan la política aplicada. El resultado sirve para evaluar el caso.</p>
    <div class="grid gap-2 sm:grid-cols-2 xl:grid-cols-4">
        @foreach($politica['porcentajes'] as $i => $porcentaje)
            <div class="grid grid-cols-2 items-end gap-2 rounded-lg border border-line p-2">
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
