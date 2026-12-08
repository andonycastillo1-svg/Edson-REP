@props(['nombre' => null, 'campo' => null, 'etiqueta', 'placeholder', 'id' => null])

<div data-selector-remoto {{ $attributes->class('relative min-w-0') }}>
    <label class="ui-label block" @if($id) for="{{ $id }}" @endif data-selector-etiqueta>{{ $etiqueta }}</label>
    <input type="text" @if($id) id="{{ $id }}" @endif class="ui-input mt-1" role="combobox" aria-autocomplete="list" required
           aria-expanded="false" autocomplete="off" spellcheck="false" maxlength="100" placeholder="{{ $placeholder }}"
           data-selector-busqueda disabled>
    <input type="hidden" @if($nombre) name="{{ $nombre }}" @endif @if($campo) data-campo="{{ $campo }}" @endif data-selector-valor>
    <div class="absolute inset-x-0 top-full z-20 mt-1 overflow-hidden rounded-lg border border-line bg-white shadow-lg"
         data-selector-desplegable hidden>
        <ul role="listbox" class="max-h-60 overflow-y-auto" data-selector-opciones></ul>
        <p class="px-3 py-2 text-sm text-muted" data-selector-estado role="status" hidden></p>
    </div>
</div>
