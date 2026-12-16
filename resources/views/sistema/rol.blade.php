<x-sistema.pagina :titulo="'Rol · '.$rol->nombre" :volver="route('sistema.seguridad')" configuracion>
    <x-sistema.panel titulo="Renombrar rol">
        <p class="mb-3 text-sm text-slate-600">Se conservan las cuentas asociadas, los permisos y el ámbito operativo ({{ \App\Sistema\CatalogoPermisos::AMBITOS[$rol->ambito()] ?? 'Sin ámbito' }}).</p>
        <form method="POST" action="{{ route('sistema.rol.renombrar', $rol) }}" data-validacion-formulario="nombre" class="grid items-end gap-3 sm:grid-cols-2 xl:grid-cols-[1fr_1fr_auto]">
            @csrf @method('PATCH')
            <input type="hidden" name="formulario_rol" value="nombre">
            <label class="block text-sm font-semibold" for="nombre-rol">Nombre del rol
                <input id="nombre-rol" name="nombre" required maxlength="50" value="{{ old('nombre', $rol->nombre) }}"
                    class="ui-input mt-1 scroll-mt-36" autocomplete="off">
            </label>
            <x-sistema.confirmacion />
            <button type="submit" class="ui-btn-primary">Guardar nombre</button>
        </form>
    </x-sistema.panel>
    <x-sistema.panel titulo="Estado y permisos">
        <form method="POST" action="{{ route('sistema.rol.actualizar', $rol) }}" data-validacion-formulario="permisos" class="space-y-4">
            @csrf @method('PUT')
            <input type="hidden" name="formulario_rol" value="permisos">
            <details class="rounded-lg border border-slate-200" @if(old('activo') !== null) open @endif>
                <summary class="sistema-desplegable">Descripción y estado del rol</summary>
                <div class="space-y-3 p-3">
                    <label class="block max-w-lg text-sm font-semibold">Descripción<textarea name="descripcion" maxlength="500" class="mt-1 w-full rounded-xl border-slate-300">{{ old('descripcion', $rol->descripcion) }}</textarea></label>
                    <x-sistema.casilla name="activo" id="rol-activo" :marcada="old('activo', $rol->activo)">Rol activo</x-sistema.casilla>
                </div>
            </details>
            <x-sistema.reglas :catalogo="$catalogo" :reglas="$reglas" :efectivos="$efectivos" :bloqueo="$rol->activo ? null : 'Rol inactivo'" />
            <div id="confirmar-permisos" tabindex="-1" class="scroll-mt-20 space-y-3 rounded-xl border border-slate-200 bg-slate-50 p-3">
                <x-sistema.confirmacion />
                <button class="ui-btn-primary" type="submit">Guardar rol</button>
            </div>
        </form>
    </x-sistema.panel>
    <x-sistema.panel>
        <details>
            <summary class="sistema-desplegable">Cuentas asociadas ({{ $rol->usuarios_count }})</summary>
        <ul class="divide-y divide-slate-200">
            @forelse($usuarioRol as $usuario)
                <li class="py-2"><a class="text-sm font-semibold text-blue-700" href="{{ route('sistema.usuario', $usuario) }}">{{ $usuario->name }} · #{{ $usuario->id }}</a></li>
            @empty<li class="py-2 text-sm text-slate-500">Este rol no tiene cuentas asociadas.</li>@endforelse
        </ul>
        {{ $usuarioRol->links() }}
        </details>
    </x-sistema.panel>
</x-sistema.pagina>
