@extends('layouts.admin')

@section('title', 'Editar usuario')

@section('content')
@php
    $routePrefix = auth()->user()->rolOperativo() == 4 ? 'rrhh' : 'admin';

    $rolSeleccionadoId = (int) old('role_id', $usuario->role_id);

    $ambitoSeleccionado = $roles->firstWhere('id', $rolSeleccionadoId)?->ambito();
    $mostrarBodega = $ambitoSeleccionado === (int) $rolAlmacenistaId;
    $mostrarAlmacenista = $ambitoSeleccionado === (int) $rolSupervisorId;

    $almacenistaActualId = optional($usuario->almacenistasAsignados->first())->id;
    $almacenistaSeleccionadoId = old('almacenista_id', $almacenistaActualId);
@endphp

<div class="w-full max-w-3xl bg-white/95 backdrop-blur rounded-xl shadow-lg p-6 md:p-8">
    <x-internal-navigation :back-url="route($routePrefix . '.usuarios.index')" />

    <div class="flex items-center justify-between mb-6">
        <div>
            <h1 class="ui-page-title text-gray-800">Editar usuario</h1>
            @if($usuario->rolOperativo() === 5)
                @rutaDisponible($routePrefix.'.usuarios.regiones')
                    <a class="ui-btn-secondary mt-2" href="{{ route($routePrefix.'.usuarios.regiones', $usuario) }}">Historial de coordinación</a>
                @endrutaDisponible
            @endif
            @if(app(\App\Sistema\Permisos::class)->esSuperadministrador(auth()->user()))
                <a class="ui-btn-secondary mt-2" href="{{ route('sistema.usuario', $usuario) }}#permisos">Permisos, relaciones y delegaciones</a>
            @endif
            <p class="text-sm text-gray-500">Modifica la información del usuario</p>
        </div>
    </div>

    <form enctype="multipart/form-data" method="POST" action="{{ route($routePrefix . '.usuarios.update', $usuario->id) }}" class="space-y-5">
        @csrf
        @method('PUT')

        <div class="grid grid-cols-1 md:grid-cols-2 gap-5">

            <div>
                <label for="campo-name" class="block text-sm font-medium text-gray-700">Nombre</label>
                <input id="campo-name" type="text"
                       name="name"
                       value="{{ old('name', $usuario->name) }}"
                       required
                       class="mt-1 w-full rounded-xl border-gray-300 focus:border-blue-500 focus:ring-blue-500">
            </div>

            <div>
                <label for="campo-email" class="block text-sm font-medium text-gray-700">Correo</label>
                <input id="campo-email" type="email"
                       name="email"
                       value="{{ old('email', $usuario->email) }}"
                       required
                       class="mt-1 w-full rounded-xl border-gray-300 focus:border-blue-500 focus:ring-blue-500">
            </div>

            <div>
                <label for="role_id" class="block text-sm font-medium text-gray-700">Rol</label>

                <select name="role_id"
                        id="role_id"
                        required
                        class="mt-1 w-full rounded-xl border-gray-300 focus:border-blue-500 focus:ring-blue-500">

                    @foreach($roles as $rol)
                        @php
                            $tipoRol = 'otro';

                            if ($rol->ambito() === (int) $rolAlmacenistaId) {
                                $tipoRol = 'almacenista';
                            }

                            if ($rol->ambito() === (int) $rolSupervisorId) {
                                $tipoRol = 'supervisor';
                            }
                        @endphp

                        <option value="{{ $rol->id }}"
                                data-role-type="{{ $tipoRol }}" data-ambito="{{ $rol->ambito() }}"
                                {{ $rolSeleccionadoId === (int) $rol->id ? 'selected' : '' }}>
                            {{ $rol->nombre }}@unless($rol->activo) (inactivo)@endunless
                        </option>
                    @endforeach
                </select>
            </div>

            <div id="bodega_wrap" class="{{ $mostrarBodega ? '' : 'hidden' }}">
                <label for="bodega_id" class="block text-sm font-medium text-gray-700">Bodega</label>

                <select name="bodega_id"
                        id="bodega_id"
                        {{ $mostrarBodega ? 'required' : 'disabled' }}
                        class="mt-1 w-full rounded-xl border-gray-300 focus:border-blue-500 focus:ring-blue-500">

                    <option value="">Seleccione...</option>

                    @foreach($bodegas as $b)
                        <option value="{{ $b->id }}"
                            {{ (int) old('bodega_id', $usuario->bodega_id) === (int) $b->id ? 'selected' : '' }}>
                            {{ $b->etiqueta }}@unless($b->activo) (inactiva)@endunless
                        </option>
                    @endforeach
                </select>

                <p class="text-xs text-gray-400 mt-1">
                    Asigna la bodega que administrará este usuario.
                </p>
            </div>

            @if($coordinadores->isNotEmpty())
                <div id="coordinador-wrap" class="{{ $mostrarAlmacenista ? '' : 'hidden' }}">
                    <label class="block text-sm font-medium" for="coordinador_id">Coordinador de requerimientos</label>
                    <select id="coordinador_id" name="coordinador_id" class="mt-1 w-full rounded-xl border-slate-300">
                        <option value="">Selecciona el coordinador</option>
                        @foreach($coordinadores as $coordinador)
                            <option value="{{ $coordinador->id }}" @selected((int) old('coordinador_id', $usuario->coordinador_id) === $coordinador->id)>{{ $coordinador->name }}@unless($coordinador->acceso_activo && $coordinador->role?->activo) (inactivo)@endunless</option>
                        @endforeach
                    </select>
                </div>
            @endif
            <div id="almacenista_wrap" class="{{ $mostrarAlmacenista ? '' : 'hidden' }}">
                <label for="almacenista_id" class="block text-sm font-medium text-gray-700">Almacenista asignado</label>

                <select name="almacenista_id"
                        id="almacenista_id"
                        {{ $mostrarAlmacenista ? 'required' : 'disabled' }}
                        class="mt-1 w-full rounded-xl border-gray-300 focus:border-blue-500 focus:ring-blue-500">

                    <option value="">Seleccione...</option>

                    @foreach($almacenistas as $almacenista)
                        <option value="{{ $almacenista->id }}"
                            {{ (int) $almacenistaSeleccionadoId === (int) $almacenista->id ? 'selected' : '' }}>
                            {{ $almacenista->name }} ({{ $almacenista->email }})@unless($almacenista->acceso_activo && $almacenista->role?->activo) (inactivo)@endunless
                        </option>
                    @endforeach
                </select>

                <p class="text-xs text-gray-400 mt-1">
                    Selecciona el almacenista al que pertenece este supervisor.
                </p>
            </div>

            <div>
                <label class="block text-sm font-medium text-gray-700">
                    Nueva contraseña <span class="text-gray-400">(opcional)</span>
                </label>
                <input type="password"
                       name="password"
                       class="mt-1 w-full rounded-xl border-gray-300 focus:border-blue-500 focus:ring-blue-500">
            </div>

            <div class="md:col-span-2">
                <label for="campo-password-confirmation" class="block text-sm font-medium text-gray-700">
                    Confirmar nueva contraseña
                </label>
                <input id="campo-password-confirmation" type="password"
                       name="password_confirmation"
                       class="mt-1 w-full rounded-xl border-gray-300 focus:border-blue-500 focus:ring-blue-500">
            </div>

        </div>

        <x-sistema.campos modulo="usuarios" :registro="$usuario->id" />
        @if(app(\App\Sistema\Permisos::class)->permite(auth()->user(), 'usuarios.relaciones'))
            @include('admin.usuarios.campos-regiones', ['usuario' => $usuario])
        @endif
        @if(app(\App\Sistema\Permisos::class)->esSuperadministrador(auth()->user()))
            <div id="confirmacion-rol" data-cuenta-protegida="{{ $usuario->role?->ambito() === 1 ? 1 : 0 }}" @if($ambitoSeleccionado !== 1 && $usuario->role?->ambito() !== 1) hidden @endif>
                <p class="mb-2 text-sm">Para administrar un rol del ámbito Administrador, confirma con tu contraseña actual. Si estableces una contraseña nueva para la cuenta, usa 16 caracteres con mayúsculas, minúsculas, números y símbolos.</p>
                <label for="confirmacion-cuenta" class="block text-sm font-semibold">Tu contraseña actual
                    <input id="confirmacion-cuenta" type="password" name="current_password" autocomplete="current-password" class="mt-1 w-full">
                </label>
            </div>
        @endif

        <div class="pt-4 border-t flex flex-col sm:flex-row gap-3 justify-end">
            <a href="{{ route($routePrefix . '.usuarios.index') }}"
               class="inline-flex items-center justify-center rounded-xl border border-gray-200 bg-white px-5 py-2.5 text-gray-700 font-semibold hover:bg-gray-50 transition">
                Cancelar
            </a>

            <button type="submit"
                    class="ui-btn-primary">
                Actualizar
            </button>
        </div>

    </form>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const rolSelect = document.getElementById('role_id');

    const bodegaWrap = document.getElementById('bodega_wrap');
    const bodegaSelect = document.getElementById('bodega_id');

    const almacenistaWrap = document.getElementById('almacenista_wrap');
    const almacenistaSelect = document.getElementById('almacenista_id');

    function actualizarCamposPorRol() {
        if (!rolSelect) {
            return;
        }

        const selectedOption = rolSelect.options[rolSelect.selectedIndex];
        const tipoRol = selectedOption ? selectedOption.dataset.roleType : 'otro';

        const esAlmacenista = tipoRol === 'almacenista';
        const esSupervisor = tipoRol === 'supervisor';
        const coordinador = document.getElementById('coordinador_id');
        if (coordinador) {
            document.getElementById('coordinador-wrap').classList.toggle('hidden', !esSupervisor);
            coordinador.disabled = !esSupervisor;
            coordinador.required = esSupervisor;
        }
        const confirmacion = document.getElementById('confirmacion-rol');
        if (confirmacion) {
            const protegida = confirmacion.dataset.cuentaProtegida === '1' || selectedOption?.dataset.ambito === '1';
            confirmacion.hidden = !protegida;
            const clave = confirmacion.querySelector('input');
            clave.disabled = !protegida;
            clave.required = protegida;
        }

        if (bodegaWrap && bodegaSelect) {
            bodegaWrap.classList.toggle('hidden', !esAlmacenista);
            bodegaSelect.disabled = !esAlmacenista;
            bodegaSelect.required = esAlmacenista;

            if (!esAlmacenista) {
                bodegaSelect.value = '';
            }
        }

        if (almacenistaWrap && almacenistaSelect) {
            almacenistaWrap.classList.toggle('hidden', !esSupervisor);
            almacenistaSelect.disabled = !esSupervisor;
            almacenistaSelect.required = esSupervisor;

            if (!esSupervisor) {
                almacenistaSelect.value = '';
            }
        }
    }

    if (rolSelect) {
        rolSelect.addEventListener('change', actualizarCamposPorRol);
        actualizarCamposPorRol();
    }
});
</script>
@endsection