@php
    $esRegional = in_array($ambitoSeleccionado, [2, 3], true);
    $seleccion = old('configurar_regiones') ? old('regiones', []) : ($usuario?->regionesOperativas->modelKeys() ?? []);
@endphp
<fieldset id="regiones-operativas" class="rounded-xl border border-slate-200 p-4 space-y-3" @disabled(!$esRegional) @if(!$esRegional) hidden @endif>
    <legend class="px-1 font-semibold">Regiones operativas</legend>
    <input type="hidden" name="configurar_regiones" value="1">
    <p class="text-sm">Selecciona las regiones en las que trabajará esta cuenta.</p>
    <div class="grid gap-2 sm:grid-cols-2">
        @forelse($regionesOperativas as $region)
            <label class="flujo-eleccion">
                <input name="regiones[]" type="checkbox" value="{{ $region->id }}"
                    @checked(in_array($region->id, $seleccion)) @disabled(!$region->activa)>
                <span><strong>{{ $region->nombre }}</strong>
                    @if(!$region->activa)<small class="block">Inactiva</small>@endif
                </span>
            </label>
        @empty
            <p class="text-sm">Aún no hay regiones configuradas.</p>
        @endforelse
    </div>
    @error('regiones')<p class="ui-alert-error" role="alert">{{ $message }}</p>@enderror
    @error('regiones.*')<p class="ui-alert-error" role="alert">{{ $message }}</p>@enderror
</fieldset>
@if($formularioCoordinacion ?? null)
    @include('sistema.procesos-coordinacion', ['mostrarCoordinacion' => $ambitoSeleccionado === 5])
@endif
<script>
    (() => {
        const rol = document.getElementById('role_id');
        const regiones = document.getElementById('regiones-operativas');
        const procesos = document.querySelector('[data-procesos-coordinacion]');
        const actualizar = () => {
            const ambito = rol.selectedOptions[0]?.dataset.ambito;
            regiones.hidden = regiones.disabled = !['2', '3'].includes(ambito);
            if (procesos) procesos.hidden = procesos.disabled = ambito !== '5';
        };
        rol.addEventListener('change', actualizar);
        actualizar();
    })();
</script>
