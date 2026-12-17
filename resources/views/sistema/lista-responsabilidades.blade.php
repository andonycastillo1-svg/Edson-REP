<ul class="divide-y divide-slate-200 text-sm">
    @forelse($responsabilidades as $fila)
        <li class="flex flex-wrap items-center gap-2 py-2">
            <strong>{{ $fila['region'] }}</strong>
            <span>{{ $fila['proceso'] }}</span>
            @unless($fila['vigente'])<span class="ui-badge">Sin acceso vigente</span>@endunless
            @if($fila['heredado'])<span class="ui-badge">Configuración regional existente</span>@endif
        </li>
    @empty
        <li class="py-2">Esta cuenta no tiene procesos asignados.</li>
    @endforelse
</ul>
