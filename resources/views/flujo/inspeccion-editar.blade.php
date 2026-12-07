<x-sistema.pagina :titulo="'Editar inspección #'.$fila->id" :volver="route('flujo.inspecciones.show', $fila)">
    <form class="space-y-3" method="post" action="{{ route('flujo.inspecciones.update', $fila) }}" enctype="multipart/form-data">
        @csrf @method('PATCH')
        <input type="hidden" name="version" value="{{ $fila->consolidados->sole()->eventos()->max('id') }}">
        <x-sistema.panel titulo="Productos solicitados">
            <div class="grid gap-3 sm:grid-cols-2">
                @foreach($catalogo as $articulo)
                    <div class="rounded-lg border border-line p-3">
                        <label class="flex items-center justify-between gap-2 text-sm">
                            {{ $articulo->etiqueta }}
                            <input class="ui-input w-20" type="number" min="0" name="cantidades[{{ $articulo->id }}]"
                                   value="{{ old('cantidades.'.$articulo->id, $cantidades->get($articulo->producto_codigo, 0)) }}">
                        </label>
                        @if(config('flujo.evidencia_por_costo'))
                            <label class="ui-label mt-2">Foto del artículo actual
                                @if($fila->fotos->contains('producto_codigo', $articulo->producto_codigo)) · Evidencia guardada
                                @elseif(app(\App\Services\EvidenciaRequerimiento::class)->exigeFoto($costos->get($articulo->producto_codigo))) · Requerida al solicitar
                                @endif
                                <input class="ui-input mt-1" type="file" name="fotos_producto[{{ $articulo->id }}]" accept="image/jpeg,image/png,image/webp">
                            </label>
                        @endif
                    </div>
                @endforeach
            </div>
        </x-sistema.panel>
        <label class="ui-label">Observaciones
            <textarea name="observaciones" class="ui-input mt-1" rows="3" maxlength="4000">{{ old('observaciones', $fila->observaciones) }}</textarea>
        </label>
        <x-ui.accion type="submit" variante="primaria">Guardar cambios</x-ui.accion>
    </form>
</x-sistema.pagina>
