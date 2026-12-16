<div class="grid gap-x-4 gap-y-3 sm:grid-cols-2 xl:grid-cols-3">
    @foreach(\App\Sistema\IdentidadEmpresa::CAMPOS as $campo => $etiqueta)
        <label class="ui-label">
            {{ $etiqueta }}
            @if($campo === 'zona_horaria')
                <select name="zona_horaria" class="ui-input mt-1">
                    <option value="">Predeterminada del sistema</option>
                    @foreach(timezone_identifiers_list() as $zona)
                        <option value="{{ $zona }}" @selected(old($campo, $general[$campo] ?? config('app.timezone')) === $zona)>{{ $zona }}</option>
                    @endforeach
                </select>
            @else
                <input name="{{ $campo }}" class="ui-input mt-1"
                    type="{{ ['correo_corporativo' => 'email', 'telefono' => 'tel'][$campo] ?? 'text' }}"
                    value="{{ old($campo, $general[$campo] ?? '') }}"
                    @if($campo === 'nombre') placeholder="{{ \App\Sistema\IdentidadEmpresa::NOMBRE }}" @endif
                    @if($campo === 'empresa') placeholder="Sin configurar" @endif
                    @required(($asistente ?? false) && in_array($campo, ['empresa', 'razon_social', 'pais', 'moneda']))
                    @if($campo === 'moneda') maxlength="3" pattern="[A-Z]{3}" placeholder="GTQ" aria-describedby="ayuda-moneda" @endif>
                @if($campo === 'moneda')<span id="ayuda-moneda" class="block text-xs font-normal">Código de tres letras. Con operaciones registradas se conserva la moneda histórica.</span>@endif
            @endif
        </label>
    @endforeach
    <label class="ui-label">
        Logotipo
        <input name="logo" type="file" accept="image/png,image/jpeg,image/webp" class="ui-input mt-1">
        <span class="block text-xs font-normal">PNG, JPG o WebP. Máximo 2 MB y 2400 × 2400 píxeles.</span>
    </label>
    @if(!empty($general['logo']))
        <div class="flex flex-wrap items-center gap-3">
            <x-logo-image class="max-h-12 max-w-32 object-contain" />
            @unless($asistente ?? false)
                <x-sistema.casilla name="quitar_logo" id="quitar-logo" :marcada="old('quitar_logo', false)">Usar el icono genérico</x-sistema.casilla>
            @endunless
        </div>
    @endif
</div>
