<x-sistema.pagina :titulo="'Regiones de '.$usuario->name" :volver="route(auth()->user()->rolOperativo() === 4 ? 'rrhh.usuarios.edit' : 'admin.usuarios.edit', $usuario)">
    <x-sistema.panel titulo="Responsabilidad actual">
        <p class="mb-3 text-sm">Edita el usuario o abre Catálogos operativos para cambiar la coordinación de próximas inspecciones.</p>
        @include('sistema.lista-responsabilidades')
    </x-sistema.panel>
    <x-sistema.panel titulo="Historial de responsables por proceso">
        <ul class="divide-y text-sm">
            @forelse($cambios as $cambio)
                <li class="py-3">
                    <strong>{{ $regiones->get($cambio->despues['region_id'] ?? null) }} · {{ $procesos->get($cambio->despues['proceso_id'] ?? null) }}</strong>
                    <span>{{ $nombres->get($cambio->antes['coordinador_id'] ?? null, 'Sin responsable') }}
                        → {{ $nombres->get($cambio->despues['coordinador_id'] ?? null, 'Sin responsable') }}</span>
                    <span class="block text-slate-600">{{ $cambio->actor ?? 'Cuenta histórica' }} · {{ $cambio->created_at }}</span>
                </li>
            @empty
                <li>Todavía no hay cambios por proceso.</li>
            @endforelse
        </ul>
        {{ $cambios->links() }}
    </x-sistema.panel>
    <x-sistema.panel titulo="Historial de responsables por región">
        <ul class="divide-y text-sm">
            @forelse($historial as $cambio)
                <li class="py-3"><strong>{{ $cambio->region }}</strong> · {{ $cambio->anterior ?? 'Sin responsable' }} → {{ $cambio->nuevo ?? 'Sin responsable' }}
                    <span class="block text-slate-600">{{ $cambio->actor }} · {{ $cambio->created_at }}</span></li>
            @empty
                <li>Todavía no hay cambios registrados.</li>
            @endforelse
        </ul>
        {{ $historial->links() }}
    </x-sistema.panel>
</x-sistema.pagina>
