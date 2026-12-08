<x-sistema.pagina titulo="Configuración del sistema" descripcion="Administra los accesos, los formularios y los avisos.">
    @if($asistente)
        <a class="ui-btn-secondary self-start" href="{{ route('sistema.asistente') }}">Abrir configuración inicial</a>
    @endif
    <x-sistema.apartados inicio />
</x-sistema.pagina>
