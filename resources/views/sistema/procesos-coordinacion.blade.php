@php
    $seleccionCoordinacion = (array) old('procesos_coordinacion', []);
@endphp
<fieldset class="rounded-xl border border-slate-200 p-4 space-y-3" data-procesos-coordinacion
    @disabled(!($mostrarCoordinacion ?? true)) @if(!($mostrarCoordinacion ?? true)) hidden @endif>
    <legend class="px-1 font-semibold">Responsables por región y proceso</legend>
    <p class="text-sm">Marca las combinaciones que deseas asignar a esta cuenta. Si ya tienen responsable, revisa su nombre y confirma la transferencia.</p>
    @foreach($formularioCoordinacion['regiones'] as $region)
        <details class="rounded-lg border border-slate-200 p-3" @if(count($seleccionCoordinacion)) open @endif>
            <summary class="cursor-pointer font-semibold">{{ $region->nombre }}</summary>
            <ul class="mt-2 divide-y divide-slate-200">
                @foreach($formularioCoordinacion['procesos'] as $proceso)
                    @php
                        $actual = $formularioCoordinacion['matriz'][$region->id][$proceso->id];
                        $esPropio = $usuario && (int) $actual->id === (int) $usuario->id;
                        $fijado = $esPropio && !$actual->heredado;
                        $valor = $region->id.'/'.$proceso->id.'/'.($actual->id ?? 0);
                    @endphp
                    <li class="py-2">
                        <label class="flex items-start gap-2 text-sm">
                            <input class="mt-1" type="checkbox" name="procesos_coordinacion[]" value="{{ $valor }}"
                                   @checked($fijado || in_array($valor, $seleccionCoordinacion, true))
                                   @disabled($fijado)
                                   @if($actual->id && !$esPropio) data-transferir @endif>
                            <span><strong>{{ $proceso->nombre }}</strong>
                                <span class="block">{{ $esPropio ? 'Asignado a esta cuenta' : $actual->nombre }}
                                @if($actual->id && !$actual->habilitado) · Sin acceso vigente @endif
                                @if($actual->heredado) · Configuración regional existente @endif</span>
                            </span>
                        </label>
                    </li>
                @endforeach
            </ul>
        </details>
    @endforeach
    @if($formularioCoordinacion['regiones']->isEmpty() || $formularioCoordinacion['procesos']->isEmpty())
        <p class="text-sm">Configura regiones y procesos activos en Catálogos operativos.</p>
    @else
        <label class="ui-check" data-confirmacion-coordinacion>
            <input type="checkbox" name="confirmar_coordinacion" value="1" @checked(old('confirmar_coordinacion'))>
            Confirmo el cambio de responsable en las combinaciones ocupadas que marqué.
        </label>
    @endif
    @foreach(['procesos_coordinacion', 'confirmar_coordinacion', 'coordinador_id'] as $claveError)
        @error($claveError)<p class="ui-alert-error" role="alert">{{ $message }}</p>@enderror
    @endforeach
</fieldset>
<script>
    (() => {
        const panel = document.currentScript.previousElementSibling;
        const aviso = panel.querySelector('[data-confirmacion-coordinacion]');
        if (!aviso) return;
        const confirmar = aviso.querySelector('input');
        const actualizar = () => {
            const traslado = !!panel.querySelector('[data-transferir]:checked');
            aviso.hidden = confirmar.disabled = !traslado;
            confirmar.required = traslado;
            if (!traslado) confirmar.checked = false;
        };
        panel.addEventListener('change', actualizar);
        actualizar();
    })();
</script>
