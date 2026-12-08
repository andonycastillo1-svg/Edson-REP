<x-sistema.pagina titulo="Campos personalizados" :volver="route('sistema.configuracion')" configuracion
                 descripcion="Agrega datos a los módulos. Al archivar un campo, sus valores anteriores se conservan.">
    <x-sistema.panel>
        <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
            <form method="GET" class="flex flex-wrap gap-2">
                <input type="search" name="q" value="{{ $q }}" aria-label="Buscar campo por etiqueta" placeholder="Buscar por etiqueta" maxlength="100">
                <select name="modulo" aria-label="Filtrar por módulo" class="rounded-xl border-slate-300">
                    <option value="">Todos los módulos</option>
                    @foreach(\App\Sistema\Modulos::visibles() as $key => $spec)<option value="{{ $key }}" @selected($modulo === $key)>{{ $spec[0] }}</option>@endforeach
                </select>
                <x-sistema.filtro-estado :estado="$estado" archivados />
                <button type="submit" class="ui-btn-secondary">Filtrar</button>
            </form>
            <a href="{{ route('sistema.campos.crear', array_filter(['modulo' => $modulo])) }}" class="ui-btn-primary">Nuevo campo</a>
        </div>
        <div class="ui-table-scroll" tabindex="0" role="region" aria-label="Listado de campos personalizados">
            <table class="ui-table">
                <thead><tr><th scope="col">Campo</th><th scope="col">Módulo</th><th scope="col">Tipo</th><th scope="col">Estado</th><th scope="col">Acción</th></tr></thead>
                <tbody class="divide-y divide-slate-200">
                    @forelse($campos as $campo)
                        <tr>
                            <td class="px-2 py-1.5"><strong>{{ $campo->etiqueta }}</strong></td>
                            <td class="px-2 py-1.5">{{ \App\Sistema\Modulos::DEFINICIONES[$campo->modulo][0] ?? $campo->modulo }}</td>
                            <td class="px-2 py-1.5">{{ \App\Sistema\ValoresCampos::TIPOS[$campo->tipo] }}</td>
                            <td class="px-2 py-1.5"><span @class(['ui-badge', 'ui-badge-success' => $campo->activo && !$campo->archivado_en, 'ui-badge-warning' => !$campo->activo && !$campo->archivado_en])>{{ $campo->archivado_en ? 'Archivado' : ($campo->activo ? 'Activo' : 'Inactivo') }}</span></td>
                            <td><a class="ui-btn-secondary" href="{{ route('sistema.campos.editar', $campo) }}">{{ $campo->archivado_en ? 'Consultar' : 'Editar' }}<span class="sr-only"> {{ $campo->etiqueta }}</span></a></td>
                        </tr>
                    @empty<tr><td colspan="5" class="p-3 text-slate-600">Sin campos para este filtro.</td></tr>@endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-4">{{ $campos->links() }}</div>
    </x-sistema.panel>
</x-sistema.pagina>
