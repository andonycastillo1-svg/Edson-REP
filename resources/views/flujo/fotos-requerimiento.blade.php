@if($fotos->isNotEmpty() && app(\App\Services\FlujoAcceso::class)->puede(auth()->user(), 'fotografias'))
    <ul class="flex flex-wrap gap-3">
        @foreach($fotos as $foto)
            @php($url = isset($consolidado) ? route('flujo.consolidados.foto', [$consolidado, $foto]) : route('flujo.inspecciones.foto', [$inspeccion, $foto]))
            <li class="w-32">
                <a href="{{ $url }}" target="_blank" rel="noopener noreferrer" class="block text-sm underline">
                    <img src="{{ $url }}" alt="Foto de {{ $foto->producto_codigo ?? 'la inspección' }}" loading="lazy" class="h-20 w-full rounded-lg object-cover">
                    <span class="break-words">{{ $foto->producto_codigo ?? $foto->nombre }}</span>
                </a>
                @if($foto->cargada_en)<small class="block text-muted">{{ $foto->responsable?->name }} · {{ $foto->cargada_en->format('d/m/Y H:i') }}</small>@endif
            </li>
        @endforeach
    </ul>
@endif
