@php
    $papeles = \App\Services\DisenoDocumento::PAPELES;
@endphp

<x-sistema.pagina :titulo="$documento['nombre'] ?? 'Crear documento'" :volver="route('sistema.documentos')" configuracion>
    @if($tipo)
        <div class="flex flex-wrap items-center gap-3">
            <span class="ui-badge">{{ $documento['activo'] ? 'Activo' : 'Desactivado' }}</span>
            @if($documento['activo'])
                <a class="ui-btn-primary" href="{{ route('sistema.documentos.editor', $tipo) }}">Editor visual</a>
            @endif
            @if($vigente->id && $documento['activo'])
                <form method="POST" action="{{ route('sistema.documentos.personalizados.accion', [$tipo, 'generar']) }}" class="flex flex-wrap items-end gap-2">
                    @csrf
                    @if($requiereColaborador)
                        <label class="ui-label">Código del colaborador
                            <input class="ui-input" name="colaborador" required maxlength="20" value="{{ old('colaborador') }}">
                        </label>
                    @endif
                    <button type="submit" class="ui-btn-secondary">Generar y descargar PDF</button>
                </form>
            @endif
        </div>
    @endif

    <x-sistema.panel titulo="Datos del documento">
        <form method="POST" action="{{ $tipo ? route('sistema.documentos.personalizados.accion', [$tipo, 'editar']) : route('sistema.documentos.personalizados.guardar') }}" class="max-w-2xl space-y-3">
            @csrf
            <label class="ui-label block">Nombre
                <input name="nombre" class="ui-input mt-1" value="{{ old('nombre', $documento['nombre'] ?? '') }}" required maxlength="120">
            </label>
            <label class="ui-label block">Descripción
                <textarea name="descripcion" class="ui-input mt-1" maxlength="600" rows="2">{{ old('descripcion', $documento['descripcion'] ?? '') }}</textarea>
            </label>
            <label class="ui-label block">Tamaño de página
                <select name="papel" class="ui-input mt-1">
                    @foreach($papeles as $clave => [$nombre])
                        <option value="{{ $clave }}" @selected(old('papel', $documento['papel'] ?? 'letter') === $clave)>{{ $nombre }}</option>
                    @endforeach
                </select>
            </label>
            @if($tipo)
                <p class="text-sm">El nombre, la descripción y el tamaño se aplican a los PDF al publicar una versión nueva.</p>
            @endif
            <x-sistema.confirmacion />
            <button class="ui-btn-primary">{{ $tipo ? 'Guardar cambios' : 'Crear y abrir el editor' }}</button>
        </form>
    </x-sistema.panel>

    @if($tipo)
        <x-sistema.panel titulo="Versiones publicadas">
            <div class="ui-table-scroll" tabindex="0">
                <table class="ui-table">
                    <thead><tr><th>Versión</th><th>Fecha</th><th>Acciones</th></tr></thead>
                    <tbody>
                        @forelse($versiones as $version)
                            <tr>
                                <th scope="row">#{{ $version->id }}{{ $version->id === $vigente->id ? ' · Vigente' : '' }}</th>
                                <td>{{ $version->created_at }}</td>
                                <td>
                                    <a class="ui-link" href="{{ route('sistema.documentos.version', [$tipo, $version->id, 'pdf' => 1]) }}">PDF de muestra</a>
                                @if($documento['activo'] ?? true)
                                    <form method="POST" class="inline-block" action="{{ route('sistema.documentos.copiar', [$tipo, $version->id]) }}"
                                          data-confirmar="¿Copiar esta versión al editor? Se sustituirá tu borrador personal de este documento.">
                                        @csrf
                                        <button type="submit" class="ui-link">Copiar a borrador</button>
                                    </form>
                                @endif
                                    @if($version->id !== $vigente->id)
                                        <details class="mt-2">
                                            <summary>Restaurar esta versión</summary>
                                            <form method="POST" action="{{ route('sistema.documentos.restaurar', [$tipo, $version->id]) }}" class="mt-2 space-y-2">
                                                @csrf
                                                <x-sistema.confirmacion />
                                                <button class="ui-btn-secondary">Restaurar y publicar</button>
                                            </form>
                                        </details>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="3">Aún no hay versiones publicadas.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $versiones->links() }}
        </x-sistema.panel>

        <x-sistema.panel titulo="PDF emitidos">
            @forelse($emisiones as $emision)
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 py-2">
                    <span>Versión #{{ $emision->formato_id }} · {{ $emision->created_at }}</span>
                    <a class="ui-link" href="{{ route('sistema.documentos.personalizados.descargar', [$tipo, $emision->registro]) }}">Descargar PDF emitido</a>
                </div>
            @empty
                <p class="text-sm">Aún no se han emitido PDF.</p>
            @endforelse
            {{ $emisiones->links() }}
        </x-sistema.panel>

        <x-sistema.panel titulo="Administrar documento">
            <div class="grid gap-4 md:grid-cols-3">
                @foreach(['duplicar' => 'Duplicar como borrador', 'estado' => $documento['activo'] ? 'Desactivar' : 'Reactivar', 'eliminar' => 'Eliminar'] as $accion => $etiqueta)
                    @if($accion !== 'eliminar' || $puedeEliminar)
                        <details>
                            <summary class="ui-link cursor-pointer">{{ $etiqueta }}</summary>
                            <form method="POST" class="mt-2 space-y-2" action="{{ route('sistema.documentos.personalizados.accion', [$tipo, $accion]) }}"
                                  @if($accion === 'eliminar') data-confirmar="¿Eliminar este documento y sus borradores?" @endif>
                                @csrf
                                @if($accion === 'estado')<input type="hidden" name="activo" value="{{ $documento['activo'] ? 0 : 1 }}">@endif
                                <x-sistema.confirmacion />
                                <button class="ui-btn-secondary">{{ $etiqueta }}</button>
                            </form>
                        </details>
                    @endif
                @endforeach
            </div>
        </x-sistema.panel>
    @endif
</x-sistema.pagina>
