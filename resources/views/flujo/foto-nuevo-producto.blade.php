@if($consolidado->captura_directa && config('flujo.evidencia_por_costo'))
    <label class="ui-label sm:col-span-2">Foto del artículo actual para el producto agregado
        <input class="ui-input mt-1" type="file" name="fotos_ajuste[nuevo]" accept="image/jpeg,image/png,image/webp">
    </label>
@endif
