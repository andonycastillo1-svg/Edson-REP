@props(['name', 'valor', 'etiqueta', 'compacto' => false])
<div @class(['flex items-end gap-1.5', 'flex-wrap' => !$compacto])>
    <label class="text-xs font-semibold"><span @class(['sr-only' => $compacto])>Orden</span>
        <input type="number" name="{{ $name }}" value="{{ $valor }}" data-posicion min="0" max="65000" required
               aria-label="Posición de {{ $etiqueta }}" @class(['block w-20', 'mt-1' => !$compacto])>
    </label>
    <button type="button" class="ui-btn-secondary min-h-10 w-auto px-2" aria-label="Subir {{ $etiqueta }}" data-mover="arriba" hidden>↑</button>
    <button type="button" class="ui-btn-secondary min-h-10 w-auto px-2" aria-label="Bajar {{ $etiqueta }}" data-mover="abajo" hidden>↓</button>
</div>
