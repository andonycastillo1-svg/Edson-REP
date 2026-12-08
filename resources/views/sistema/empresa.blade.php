<x-sistema.pagina titulo="Empresa" :volver="route('sistema.configuracion')" configuracion
    descripcion="Define la identidad que aparece en el sistema y en los nuevos documentos institucionales.">
    <x-sistema.panel>
        <form method="POST" action="{{ route('sistema.parametros.guardar') }}" enctype="multipart/form-data" class="space-y-3">
            @csrf @method('PUT')
            @include('sistema.identidad-campos')
            <button class="ui-btn-primary" type="submit">Guardar identidad empresarial</button>
        </form>
    </x-sistema.panel>
</x-sistema.pagina>
