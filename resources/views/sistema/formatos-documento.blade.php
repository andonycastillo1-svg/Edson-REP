<x-sistema.pagina titulo="Plantillas de documentos" configuracion>
    @if($tipo === null)
        <div><a class="ui-btn-primary" href="{{ route('sistema.documentos.personalizados.crear') }}">+ Crear documento</a></div>
        <x-sistema.panel titulo="Documentos operativos">
            <div class="ui-table-scroll" tabindex="0" role="region" aria-label="Plantillas disponibles">
                <table class="ui-table">
                    <thead><tr><th scope="col">Documento</th><th scope="col">Plantilla</th><th scope="col">Versión activa</th><th scope="col">Actualización</th><th scope="col">Estado</th><th scope="col">Acciones</th></tr></thead>
                    <tbody>
                        @foreach($tipos as $clave => $version)
                            @php($formatoFila = app(\App\Services\FormatosDocumento::class)->fusionar($clave, $version->configuracion))
                            <tr>
                                <th scope="row">{{ ['asignacion' => 'Asignación', 'traslado' => 'Traslado', 'devolucion' => 'Devolución'][$clave] }}</th>
                                <td>{{ $formatoFila['titulo'] }}
                                    @isset($formatoFila['visual'])<span class="ui-badge ui-badge-info">Visual</span>@endisset
                                </td>
                                <td>{{ $version->id ? '#'.$version->id : 'Inicial' }}</td>
                                <td>{{ isset($version->created_at) ? app(\App\Sistema\IdentidadEmpresa::class)->fecha($version->created_at)->format('d/m/Y H:i') : '—' }}</td>
                                <td><span class="ui-badge ui-badge-success">Vigente</span></td>
                                <td><div class="flex flex-wrap gap-2">
                                    <a href="{{ route('sistema.documentos.editor', $clave) }}" class="ui-btn-primary">Editor visual</a>
                                    <a href="{{ route('sistema.documentos', ['tipo' => $clave]) }}" class="ui-btn-secondary">Plantilla clásica</a>
                                    <a target="_blank" rel="noopener" href="{{ route('sistema.documentos.version', [$clave, $version->id ?? 0]) }}" class="ui-link self-center">Vista previa</a>
                                </div></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-sistema.panel>
        <x-sistema.panel titulo="Documentos personalizados">
            <ul class="divide-y divide-slate-200">
                @forelse($personalizados as $documento)
                    <li class="flex flex-wrap items-center justify-between gap-2 py-3">
                        <div>
                            <a class="ui-link font-semibold" href="{{ route('sistema.documentos.personalizados.editar', $documento['tipo']) }}">{{ $documento['nombre'] }}</a>
                            <p class="text-sm">{{ $documento['descripcion'] ?? '' }}</p>
                        </div>
                        <span class="ui-badge">{{ !$documento['activo'] ? 'Desactivado' : ($documento['version'] ? 'Publicado' : 'Borrador') }}</span>
                    </li>
                @empty
                    <li class="text-sm">Aún no hay documentos personalizados.</li>
                @endforelse
            </ul>
            {{ $personalizados->links() }}
        </x-sistema.panel>
    @else
    <div><a href="{{ route('sistema.documentos') }}" class="ui-btn-secondary">Ver todas las plantillas</a></div>
        <div class="flex flex-wrap items-center gap-3">
            <a class="ui-btn-primary" href="{{ route('sistema.documentos.editor', $tipo) }}">Editor visual</a>
            @isset($formato['visual'])
                <p class="text-sm">Hay un diseño visual vigente. Publicar este formulario activará la plantilla clásica para las nuevas hojas.</p>
            @endisset
        </div>
    <x-sistema.panel :titulo="$vigente->id ? 'Versión vigente #'.$vigente->id : 'Formato corporativo inicial'">
        <form method="POST" enctype="multipart/form-data" action="{{ route('sistema.documentos.publicar', $tipo) }}" class="space-y-3">
            @csrf
            <div class="grid gap-3 md:grid-cols-2">
                @foreach(\App\Services\FormatosDocumento::TEXTOS as $campo => $etiqueta)
                    @php($extendido = in_array($campo, ['introduccion', 'condiciones', 'aceptacion', 'pie']))
                    <label class="ui-label {{ $extendido ? 'md:col-span-2' : '' }}">
                        {{ $etiqueta }}
                        @if($extendido)
                            <textarea class="ui-input mt-1" name="{{ $campo }}" rows="{{ $campo === 'condiciones' ? 5 : 2 }}">{{ old($campo, $formato[$campo]) }}</textarea>
                        @else
                            <input class="ui-input mt-1" name="{{ $campo }}" value="{{ old($campo, $formato[$campo]) }}"
                                @required(in_array($campo, ['empresa', 'titulo', 'firma_1', 'firma_2']))>
                        @endif
                    </label>
                @endforeach
                <label class="ui-label">Logotipo (PNG o JPG)
                    <input class="ui-input mt-1" type="file" name="logo" accept="image/png,image/jpeg">
                </label>
                <label class="ui-check"><input type="checkbox" name="restaurar_logo" value="1"> Restablecer logotipo corporativo</label>
                <label class="ui-label">Tamaño del logotipo
                    <input class="ui-input mt-1" type="number" name="ancho_logo" min="36" max="110" value="{{ old('ancho_logo', $formato['ancho_logo']) }}" required>
                </label>
                <label class="ui-label">Distribución
                    <select class="ui-input mt-1" name="distribucion">
                        <option value="compacta" @selected(old('distribucion', $formato['distribucion']) === 'compacta')>Compacta</option>
                        <option value="vertical" @selected(old('distribucion', $formato['distribucion']) === 'vertical')>Vertical</option>
                    </select>
                </label>
            </div>
            <fieldset class="flex flex-wrap gap-3">
                <legend class="mb-1 font-semibold">Datos adicionales visibles</legend>
                @foreach($campos as $clave => $titulo)
                    <label class="ui-check"><input type="checkbox" name="campos[]" value="{{ $clave }}" @checked(in_array($clave, old('campos', $formato['campos']), true))>{{ $titulo }}</label>
                @endforeach
            </fieldset>
            <div class="flex flex-wrap gap-2">
                <button class="ui-btn-secondary" formaction="{{ route('sistema.documentos.vista_previa', $tipo) }}" formtarget="_blank">Vista previa</button>
                <button class="ui-btn-secondary" formaction="{{ route('sistema.documentos.vista_previa', $tipo) }}" name="pdf" value="1">Descargar muestra PDF</button>
            </div>
            <div class="border-t border-slate-200 pt-3">
                <label class="ui-label block max-w-md">Contraseña actual para publicar
                    <input class="ui-input mt-1" type="password" name="current_password" autocomplete="current-password">
                </label>
                <button class="ui-btn-primary mt-2">Publicar nueva versión</button>
            </div>
        </form>
    </x-sistema.panel>
    <x-sistema.panel titulo="Versiones publicadas">
        <div class="ui-table-scroll" tabindex="0" role="region" aria-label="Historial de versiones">
            <table class="ui-table">
                <thead><tr><th scope="col">Versión</th><th scope="col">Fecha de publicación</th><th scope="col">Estado</th><th scope="col">Acciones</th></tr></thead>
                <tbody>
                    @forelse($versiones as $version)
                        <tr>
                            <th scope="row">#{{ $version->id }}
                                <span class="ui-badge">{{ isset(json_decode($version->configuracion)->visual) ? 'Visual' : 'Clásica' }}</span>
                            </th>
                            <td>{{ app(\App\Sistema\IdentidadEmpresa::class)->fecha($version->created_at)->format('d/m/Y H:i') }}</td>
                            <td>{{ $version->id === $vigente->id ? 'Vigente' : 'Histórica' }}</td>
                            <td>
                                <a class="ui-btn-secondary" href="{{ route('sistema.documentos.version', [$tipo, $version->id]) }}" target="_blank" rel="noopener">Vista previa</a>
                                @if($documento['activo'] ?? true)
                                    <form method="POST" class="inline-block" action="{{ route('sistema.documentos.copiar', [$tipo, $version->id]) }}"
                                          data-confirmar="¿Copiar esta versión al editor? Se sustituirá tu borrador personal de este documento.">
                                        @csrf
                                        <button type="submit" class="ui-link">Copiar a borrador</button>
                                    </form>
                                @endif
                                @if($version->id !== $vigente->id)
                                    <details class="mt-2" @if(old('restaurar_version') == $version->id && $errors->has('current_password')) open @endif>
                                        <summary class="cursor-pointer font-semibold">Restaurar esta versión</summary>
                                        <form method="POST" action="{{ route('sistema.documentos.restaurar', [$tipo, $version->id]) }}" class="mt-2 space-y-2"
                                            data-confirmar="¿Publicar una nueva versión con este formato para los próximos documentos?">
                                            @csrf
                                            <input type="hidden" name="restaurar_version" value="{{ $version->id }}">
                                            <x-sistema.confirmacion />
                                            <button class="ui-btn-primary">Restaurar y publicar</button>
                                        </form>
                                    </details>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4">Aún se usa el formato corporativo inicial.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <form method="POST" action="{{ route('sistema.documentos.copiar', [$tipo, 0]) }}"
              data-confirmar="¿Copiar el formato inicial? Se sustituirá tu borrador personal de este documento.">
            @csrf
            <button type="submit" class="ui-link">Copiar la plantilla clásica inicial a borrador</button>
        </form>
        {{ $versiones->links() }}
    </x-sistema.panel>
    @endif
</x-sistema.pagina>
