@props(['inicio' => false])
@php
    $usuario = auth()->user();
    $acceso = app(\App\Sistema\Permisos::class);
    $super = $acceso->esSuperadministrador($usuario);
    $permiso = fn ($clave) => $acceso->permite($usuario, 'sistema.'.$clave);
    $vigencia = $acceso->ruta($usuario, 'admin.bodegas.edit') || app(\App\Services\FlujoAcceso::class)->puede($usuario, 'configurar');
    $apartados = [
        ['Empresa', 'Identidad, logotipo y datos institucionales.', ['empresa' => ['Identidad empresarial', $permiso('parametros')]]],
        ['Usuarios y permisos', 'Roles, excepciones individuales y alcances operativos.', ['seguridad' => ['Roles y permisos', $super]]],
        ['Inventario y operaciones', 'Parámetros, plazos y catálogos activos e inactivos.', [
            'parametros' => ['Parámetros operativos', $permiso('parametros')],
            'vigencia' => ['Estado de bodegas y productos', $vigencia],
        ]],
        ['Personalización', 'Campos y presentación de los módulos.', [
            'campos' => ['Campos personalizados', $permiso('campos')],
            'presentacion' => ['Formularios y tablas', $permiso('presentacion')],
        ]],
        ['Notificaciones', 'Eventos, destinatarios y recordatorios.', ['notificaciones' => ['Eventos y destinatarios', $permiso('notificaciones')]]],
        ['Documentos', 'Formatos de asignación, traslado y devolución.', ['documentos' => ['Plantillas de documentos', $super]]],
        ['Auditoría', 'Consulta de cambios y responsables.', ['auditoria' => ['Bitácora', $permiso('auditoria')]]],
    ];
@endphp
<nav aria-label="Apartados de configuración" @class(['grid gap-3 md:grid-cols-2 xl:grid-cols-3' => $inicio, 'sistema-pestanas' => !$inicio])>
    @foreach($apartados as [$titulo, $descripcion, $enlaces])
        @php($visibles = array_filter($enlaces, fn ($enlace) => $enlace[1]))
        @continue(!$visibles)
        @if($inicio)
            <section class="rounded-lg border border-line bg-white p-3">
                <h2 class="font-bold">{{ $titulo }}</h2>
                <p class="mb-2 text-sm text-slate-600">{{ $descripcion }}</p>
        @endif
        @if($inicio)<div class="flex flex-wrap gap-x-4 gap-y-1">@endif
        @foreach($visibles as $seccion => [$etiqueta, $visible])
            <a href="{{ route('sistema.'.$seccion) }}" @if(request()->routeIs('sistema.'.$seccion.'*') || ($seccion === 'seguridad' && request()->routeIs('sistema.rol*', 'sistema.usuario*'))) aria-current="page" @endif
                @class(['text-sm font-semibold text-blue-800 underline decoration-blue-300 underline-offset-4 hover:decoration-blue-800' => $inicio])>{{ $inicio ? $etiqueta : ($seccion === array_key_first($visibles) && count($visibles) === 1 ? $titulo : $etiqueta) }}</a>
        @endforeach
        @if($inicio)</div></section>@endif
    @endforeach
</nav>
