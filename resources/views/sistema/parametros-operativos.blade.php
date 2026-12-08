@php
    $moneda = app(\App\Sistema\IdentidadEmpresa::class)->simboloMoneda();
    $grupos = [
        'Inspecciones' => [
            'foto_limite' => ['Costo unitario máximo sin foto ('.$moneda.')', 200, 0, 99999999, '0.01'],
        ],
        'Compras' => [
            'aviso_proveedor_dias' => ['Anticipación del aviso de proveedor (días)', 3, 1, 90, 1],
            'aviso_proveedor_atraso' => ['Días de retraso para avisar', 1, 1, 90, 1],
        ],
        'Entregas' => [
            'preparacion_horas' => ['Plazo de preparación (horas)', 24, 1, 720, 1],
            'plazo_hoja_horas' => ['Plazo de hoja firmada (horas)', 24, 1, 720, 1],
        ],
    ];
@endphp
<x-sistema.panel>
    <div class="grid gap-4 xl:grid-cols-3">
        @foreach($grupos as $titulo => $campos)
            <fieldset class="grid content-start gap-2">
                <legend class="mb-2 font-bold">{{ $titulo }}</legend>
                @foreach($campos as $clave => [$etiqueta, $defecto, $min, $max, $paso])
                    <label class="text-sm font-semibold">{{ $etiqueta }}
                        <input name="{{ $clave }}" type="number" class="ui-input mt-1" min="{{ $min }}" max="{{ $max }}"
                            step="{{ $paso }}" required value="{{ old($clave, $general[$clave] ?? $defecto) }}">
                    </label>
                @endforeach
                @if($titulo === 'Inspecciones')
                    <label class="text-sm font-semibold">Responsable de requerimientos en central
                        <select name="responsable_central_id" class="ui-input mt-1">
                            <option value="">Usar operadores autorizados de central</option>
                            @foreach($responsablesCentral as $cuenta)
                                <option value="{{ $cuenta->id }}" @selected(old('responsable_central_id', $general['responsable_central_id'] ?? null) == $cuenta->id)>{{ $cuenta->name }}</option>
                            @endforeach
                        </select>
                    </label>
                @endif
            </fieldset>
        @endforeach
    </div>
</x-sistema.panel>
@include('sistema.parametros-rrhh')
