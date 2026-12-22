<x-sistema.pagina titulo="Vigencia de catálogos" :volver="route('sistema.configuracion')" configuracion
    descripcion="Administra qué bodegas y productos están disponibles en operaciones nuevas.">
    <x-sistema.panel>
        <form class="grid items-end gap-3 sm:grid-cols-4" method="get">
            <label class="ui-label">Catálogo
                <select class="ui-input mt-1" name="catalogo">
                    @foreach($catalogos as $clave => $nombre)
                        <option value="{{ $clave }}" @selected($clave === $catalogo)>{{ $nombre }}</option>
                    @endforeach
                </select>
            </label>
            <label class="ui-label">Estado
                <x-sistema.filtro-estado :estado="$estado" class="mt-1 w-full" />
            </label>
            <label class="ui-label">Buscar<input class="ui-input mt-1" name="q" type="search" maxlength="100" value="{{ $q }}"></label>
            <x-ui.accion type="submit">Filtrar</x-ui.accion>
        </form>
        <div class="ui-table-scroll mt-4" role="region" aria-label="Registros del catálogo" tabindex="0">
            <table class="ui-table">
                <thead><tr><th>Registro</th><th>Estado</th><th>Acción</th></tr></thead>
                <tbody>
                    @forelse($filas as $fila)
                        <tr>
                            @php($etiqueta = $fila->etiqueta ?? $fila->nombre)
                            <th scope="row">{{ $etiqueta }} <small class="block text-muted">{{ $fila->getKey() }}</small></th>
                            <td><x-ui.estado :variante="$fila->activo ? 'exito' : 'pendiente'">{{ $fila->activo ? 'Activo' : 'Inactivo' }}</x-ui.estado></td>
                            <td>
                                <form method="post" action="{{ route('sistema.vigencia.cambiar', [$catalogo, $fila]) }}">
                                    @csrf @method('PATCH')
                                    <x-ui.accion type="submit" name="activo" :value="$fila->activo ? '0' : '1'"
                                        :data-confirmar="$fila->activo ? '¿Inactivar '.$etiqueta.'?' : '¿Reactivar '.$etiqueta.'?'">
                                        {{ $fila->activo ? 'Inactivar' : 'Reactivar' }}
                                    </x-ui.accion>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="3">No hay registros con los filtros seleccionados.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $filas->links() }}
    </x-sistema.panel>
</x-sistema.pagina>
