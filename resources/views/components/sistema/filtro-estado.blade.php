@props(['estado' => 'activos', 'name' => 'estado', 'archivados' => false, 'etiqueta' => 'Filtrar por estado'])

<select name="{{ $name }}" aria-label="{{ $etiqueta }}" {{ $attributes->class(['ui-input w-auto max-w-full']) }}>
    @foreach(['activos' => 'Activos', 'inactivos' => 'Inactivos', ...($archivados ? ['archivados' => 'Archivados'] : []), 'todos' => 'Todos'] as $valor => $rotulo)
        <option value="{{ $valor }}" @selected($estado === $valor)>{{ $rotulo }}</option>
    @endforeach
</select>
