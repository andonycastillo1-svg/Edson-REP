<x-sistema.pagina titulo="Configuración inicial" :volver="route('sistema.configuracion')" configuracion
    descripcion="Configura la instalación en cinco pasos. Puedes salir y retomar desde el último paso guardado.">
    <nav class="sistema-pestanas" aria-label="Pasos de configuración inicial">
        @foreach(\App\Http\Controllers\Sistema\AsistenteController::PASOS as $numero => $etiqueta)
            @if($numero <= $maximo)
                <a href="{{ route('sistema.asistente', ['paso' => $numero]) }}" @if($numero === $paso) aria-current="step" @endif>{{ $numero }}. {{ $etiqueta }}</a>
            @else
                <span class="px-2 py-1 text-sm text-slate-600">{{ $numero }}. {{ $etiqueta }}</span>
            @endif
        @endforeach
    </nav>

    <x-sistema.panel :titulo="\App\Http\Controllers\Sistema\AsistenteController::PASOS[$paso]">
        <form method="POST" action="{{ route('sistema.asistente.guardar', $paso) }}" enctype="multipart/form-data" class="space-y-3">
            @csrf
            @switch($paso)
                @case(1)
                    <p class="text-sm">Configura el nombre comercial y los datos de tu empresa para los encabezados y los nuevos documentos. Si no cargas un logotipo, se usará el icono genérico.</p>
                    @include('sistema.identidad-campos', ['asistente' => true])
                    @break
                @case(2)
                    <div class="sistema-formulario">
                        <label class="ui-label">{{ $regiones->isEmpty() ? 'Primera región' : 'Región adicional (opcional)' }}
                            <input name="region" value="{{ old('region') }}" maxlength="120" class="ui-input mt-1" @required($regiones->isEmpty())>
                            @if($regiones->isNotEmpty())<span class="block text-xs">Regiones activas: {{ $regiones->join(', ') }}.</span>@endif
                        </label>
                        @if($bodega)
                            <p class="self-center text-sm"><strong>Bodega principal:</strong> {{ $bodega->etiqueta }}</p>
                        @else
                            <label class="ui-label">Nombre de la bodega principal
                                <input name="bodega" value="{{ old('bodega') }}" maxlength="100" class="ui-input mt-1" required>
                            </label>
                            <label class="ui-label">Ubicación
                                <input name="ubicacion" value="{{ old('ubicacion') }}" maxlength="255" class="ui-input mt-1">
                            </label>
                        @endif
                    </div>
                    <a class="ui-btn-secondary" href="{{ route('sistema.vigencia', ['catalogo' => 'bodegas']) }}">Consultar bodegas</a>
                    @break
                @case(3)
                    <p class="text-sm">La cuenta con la que iniciaste sesión administra la instalación. Configura roles, cuentas y relaciones operativas en Usuarios y permisos.</p>
                    <a class="ui-btn-secondary" href="{{ route('sistema.seguridad') }}">Administrar cuentas y roles</a>
                    <label class="ui-label block max-w-lg">Responsable de requerimientos y compras (opcional)
                        <select name="responsable_central_id" class="ui-input mt-1">
                            <option value="">Conservar responsables según los permisos</option>
                            @foreach($responsables as $cuenta)
                                <option value="{{ $cuenta->id }}" @selected(old('responsable_central_id', $general['responsable_central_id'] ?? '') == $cuenta->id)>{{ $cuenta->name }}</option>
                            @endforeach
                        </select>
                    </label>
                    @break
                @case(4)
                    <div class="sistema-formulario">
                        @foreach(\App\Http\Controllers\Sistema\AsistenteController::PARAMETROS as $nombre => [$etiqueta, $min, $max, $predeterminado])
                            <label class="ui-label">{{ $etiqueta }}
                                <input type="number" step="{{ $nombre === 'foto_limite' ? '0.01' : '1' }}" min="{{ $min }}" max="{{ $max }}" name="{{ $nombre }}" required
                                    value="{{ old($nombre, $general[$nombre] ?? $predeterminado) }}" class="ui-input mt-1">
                            </label>
                        @endforeach
                    </div>
                    @include('sistema.parametros-rrhh')
                    <a class="ui-btn-secondary" href="{{ route('sistema.parametros') }}">Revisar parámetros avanzados</a>
                    @break
                @case(5)
                    <dl class="grid gap-3 sm:grid-cols-2">
                        <div><dt class="font-semibold">Empresa</dt><dd>{{ $general['empresa'] ?? 'Pendiente' }}</dd></div>
                        <div><dt class="font-semibold">Moneda y zona horaria</dt><dd>{{ $general['moneda'] ?? 'Pendiente' }} · {{ $general['zona_horaria'] ?? 'Pendiente' }}</dd></div>
                        <div><dt class="font-semibold">Bodega principal</dt><dd>{{ $bodega?->etiqueta }}</dd></div>
                        <div><dt class="font-semibold">Regiones activas</dt><dd>{{ $regiones->join(', ') }}</dd></div>
                    </dl>
                    <p class="text-sm">Usa los pasos anteriores para corregir los datos antes de finalizar.</p>
                    @break
            @endswitch
            <button class="ui-btn-primary" type="submit">{{ $paso === 5 ? 'Finalizar configuración' : 'Guardar y continuar' }}</button>
        </form>
    </x-sistema.panel>
</x-sistema.pagina>
