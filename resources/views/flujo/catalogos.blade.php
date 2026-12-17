<x-sistema.pagina titulo="Catálogos operativos" :volver="route('dashboard')">
    <x-slot:acciones><x-ui.exportar-excel texto="Exportar regiones" /></x-slot:acciones>
    <x-sistema.panel>
        <form method="GET" class="flex flex-wrap items-end gap-2" aria-label="Filtrar catálogos por estado">
            @foreach(['estado_region' => 'Regiones', 'estado_proceso' => 'Procesos', 'estado_articulo' => 'Artículos', 'estado_motivo' => 'Motivos'] as $nombre => $etiqueta)
                <label class="grid gap-1 text-sm font-semibold">{{ $etiqueta }}
                    <x-sistema.filtro-estado :name="$nombre" :estado="$filtros[$nombre] ?? 'activos'" :etiqueta="'Estado de '.$etiqueta" />
                </label>
            @endforeach
            <button class="ui-btn-secondary">Aplicar filtros</button>
        </form>
    </x-sistema.panel>
    @if(app(\App\Services\FlujoAcceso::class)->puede(auth()->user(), 'configurar_regiones'))
    <x-sistema.panel titulo="Regiones">
        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            @foreach($regiones->concat([null]) as $region)
                <form action="{{ route('flujo.catalogos.region', $region?->id) }}" method="POST" class="space-y-2 rounded-xl border border-slate-200 p-3">
                    @csrf
                    <label class="text-sm font-semibold">{{ $region ? 'Nombre de región' : 'Nueva región' }}
                        <input name="nombre" value="{{ $region?->nombre }}" class="ui-input mt-1" maxlength="120" required>
                    </label>
                    <div class="flex flex-wrap items-center gap-3">
                        <input type="hidden" name="activa" value="0">
                        <label class="text-sm"><input type="checkbox" name="activa" value="1" @checked($region?->activa ?? true)> Activa</label>
                        <button class="ui-btn-secondary">{{ $region ? 'Guardar región' : 'Crear región' }}</button>
                    </div>
                </form>
            @endforeach
        </div>
    </x-sistema.panel>
    <x-sistema.panel titulo="Coordinación por región y proceso">
        <p class="text-sm">Define quién recibe las nuevas inspecciones de cada región y proceso. El cambio se refleja también en Usuarios.</p>
        @foreach($regiones as $region)
            <details class="mt-3 rounded-xl border border-slate-200 p-3">
                <summary class="cursor-pointer font-semibold">{{ $region->nombre }}@unless($region->activa) · Inactiva @endunless</summary>
                @foreach($procesos as $proceso)
                    @php($actual = $responsables[$region->id][$proceso->id])
                    <form method="POST" action="{{ route('flujo.catalogos.coordinacion') }}" class="mt-3 border-t border-slate-100 pt-3">
                        @csrf
                        <input type="hidden" name="region_id" value="{{ $region->id }}">
                        <input type="hidden" name="proceso_id" value="{{ $proceso->id }}">
                        <input type="hidden" name="responsable_actual" value="{{ $actual->id ?? 0 }}">
                        <p class="text-sm"><strong>{{ $proceso->nombre }}</strong> · {{ $actual->nombre }}
                            @if($actual->id && !$actual->habilitado) · Sin acceso vigente @endif
                            @if($actual->heredado) · Configuración regional existente @endif
                        </p>
                        @if($region->activa && $proceso->activo && $opciones->isNotEmpty())
                            <div class="mt-2 flex flex-wrap items-end gap-2">
                                <label class="ui-label grow">Responsable de {{ $proceso->nombre }}
                                    <select class="ui-input mt-1" name="coordinador_id" required>
                                        <option value="" disabled @selected(!$actual->habilitado)>Selecciona un coordinador</option>
                                        @foreach($opciones as $persona)
                                            <option value="{{ $persona->id }}" @selected($actual->id == $persona->id)>{{ $persona->name }}</option>
                                        @endforeach
                                    </select>
                                </label>
                                <button class="ui-btn-secondary">Guardar responsable</button>
                            </div>
                            @if($actual->id)
                                <label class="ui-check mt-2"><input type="checkbox" name="confirmar_coordinacion" value="1">
                                    Confirmo el traspaso de {{ $region->nombre }} · {{ $proceso->nombre }} si el responsable cambia.
                                </label>
                            @endif
                        @endif
                    </form>
                @endforeach
            </details>
        @endforeach
    </x-sistema.panel>
    @endif
    <x-sistema.panel titulo="Procesos de inspección">
        <p class="mb-3 text-sm">Los cambios de nombre y estado se aplican a las nuevas inspecciones.</p>
        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            @foreach($procesos->concat([null]) as $proceso)
                <form action="{{ route('flujo.catalogos.proceso', $proceso?->id) }}" method="POST" class="space-y-2 rounded-xl border border-slate-200 p-3">
                    @csrf
                    <label class="ui-label">{{ $proceso ? 'Nombre del proceso' : 'Nuevo proceso' }}
                        <input name="nombre" class="ui-input mt-1" maxlength="120" value="{{ $proceso?->nombre }}" required>
                    </label>
                    <input type="hidden" name="activo" value="0">
                    <label class="flex min-h-11 items-center gap-2 text-sm"><input type="checkbox" name="activo" value="1" @checked($proceso?->activo ?? true)> Activo</label>
                    <button class="ui-btn-secondary">{{ $proceso ? 'Guardar proceso' : 'Crear proceso' }}</button>
                </form>
            @endforeach
        </div>
    </x-sistema.panel>
    <details class="rounded-xl border border-slate-200 bg-white p-4">
        <summary class="cursor-pointer font-semibold">Dar de alta un producto</summary>
        <form method="POST" enctype="multipart/form-data" action="{{ route('flujo.catalogos.producto') }}" class="mt-3 grid gap-3 sm:grid-cols-2">
            @csrf
            <label class="text-sm">Código<input name="codigo" maxlength="50" required class="ui-input mt-1"></label>
            <label class="text-sm">Nombre<input name="nombre" maxlength="150" required class="ui-input mt-1"></label>
            <label class="text-sm">Categoría<input name="categoria" maxlength="50" class="ui-input mt-1"></label>
            <label class="text-sm">Unidad de medida<input name="unidad_medida" maxlength="50" class="ui-input mt-1"></label>
            <label class="text-sm">Vida útil en meses<input type="number" min="1" max="1200" name="vida_util_meses" class="ui-input mt-1"></label>
            <label class="text-sm">Descripción<textarea name="descripcion" rows="2" maxlength="10000" class="ui-input mt-1"></textarea></label>
            <div class="sm:col-span-2">
                <x-sistema.campos modulo="productos" />
                <button class="ui-btn-primary mt-3">Crear producto</button>
            </div>
        </form>
    </details>
    <datalist id="productos-inspeccion">
        @foreach($productos as $producto)<option value="{{ $producto->codigo }}">{{ $producto->nombre }}</option>@endforeach
    </datalist>
    <x-sistema.panel titulo="Artículos del formulario">
        <p class="mb-3 text-sm">Asocia cada artículo a un código de inventario. Los artículos desactivados se conservan en las inspecciones históricas.</p>
        @foreach($secciones as $seccion)
            <details class="mb-3 rounded-xl border border-slate-200 p-3">
                <summary class="cursor-pointer font-semibold">{{ $seccion->nombre }}</summary>
                <form action="{{ route('flujo.catalogos.seccion', $seccion->clave) }}" method="POST" class="mt-3 flex flex-wrap items-end gap-3 border-b border-slate-200 pb-3">
                    @csrf
                    <label class="text-sm">Nombre de sección<input name="nombre" value="{{ $seccion->nombre }}" required maxlength="160" class="mt-1 block rounded-xl border-slate-300"></label>
                    <label class="text-sm">Orden de sección<input name="orden" type="number" value="{{ $seccion->orden }}" required min="0" max="65535" class="mt-1 block w-24 rounded-xl border-slate-300"></label>
                    <button class="ui-btn-secondary">Guardar sección</button>
                </form>
                <div class="mt-3 grid gap-3 lg:grid-cols-2">
                    @foreach($articulos->get($seccion->clave, collect())->concat([null]) as $articulo)
                        <form action="{{ route('flujo.catalogos.articulo', $articulo?->id) }}" method="POST" class="grid items-end gap-3 rounded-xl border border-slate-200 p-3 sm:grid-cols-2">
                            @csrf
                            <label class="text-sm">Etiqueta
                                <input name="etiqueta" value="{{ $articulo?->etiqueta }}" class="ui-input mt-1" maxlength="160" required>
                            </label>
                            <label class="text-sm">Código de inventario
                                <input name="producto_codigo" value="{{ $articulo?->producto_codigo }}" list="productos-inspeccion" class="ui-input mt-1">
                                @if($articulo?->producto_codigo && !$articulo->producto_activo)<span class="block text-xs">Referencia actual inactiva</span>@endif
                            </label>
                            <label class="text-sm">Sección
                                <select name="seccion" class="ui-input mt-1" required>
                                    @foreach($secciones as $opcion)
                                        <option value="{{ $opcion->clave }}" @selected($opcion->clave === $seccion->clave)>{{ $opcion->nombre }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="text-sm">Descripción
                                <input name="descripcion" value="{{ $articulo?->descripcion }}" class="ui-input mt-1" maxlength="500">
                            </label>
                            <label class="text-sm">Orden
                                <input type="number" name="orden" min="0" max="65535" value="{{ $articulo?->orden ?? 0 }}" class="ui-input mt-1" required>
                            </label>
                            <div class="flex flex-wrap items-center gap-3 sm:col-span-2">
                                <input type="hidden" name="activo" value="0">
                                <label class="text-sm"><input type="checkbox" name="activo" value="1" @checked($articulo?->activo ?? true)> Mostrar en el formulario</label>
                                <button class="ui-btn-secondary">{{ $articulo ? 'Guardar artículo' : 'Agregar artículo' }}</button>
                            </div>
                        </form>
                    @endforeach
                </div>
            </details>
        @endforeach
    </x-sistema.panel>
    <x-sistema.panel titulo="Motivos de asignación">
        <div class="grid gap-3 lg:grid-cols-2">
            @foreach($motivos->concat([null]) as $motivo)
                <form action="{{ route('flujo.catalogos.motivo', $motivo?->id) }}" method="POST" class="grid gap-3 rounded-xl border border-slate-200 p-3 sm:grid-cols-2">
                    @csrf
                    <label class="text-sm">Código de motivo<input name="codigo" maxlength="45" value="{{ $motivo?->codigo }}" class="ui-input mt-1" required></label>
                    <label class="text-sm">Etiqueta<input name="nombre" maxlength="120" value="{{ $motivo?->nombre }}" class="ui-input mt-1" required></label>
                    <label class="text-sm sm:col-span-2">Tratamiento
                        <select name="politica" required class="ui-input mt-1">
                            @foreach(\App\Models\MotivoAsignacion::POLITICAS as $clave => $etiqueta)
                                <option value="{{ $clave }}" @selected($clave === $motivo?->politica)>{{ $etiqueta }}</option>
                            @endforeach
                        </select>
                    </label>
                    <div class="flex flex-wrap items-center gap-3 sm:col-span-2">
                        <input type="hidden" name="activo" value="0">
                        <label class="text-sm"><input type="checkbox" name="activo" value="1" @checked($motivo?->activo ?? true)> Activo</label>
                        <button class="ui-btn-secondary">{{ $motivo ? 'Guardar motivo' : 'Crear motivo' }}</button>
                    </div>
                </form>
            @endforeach
        </div>
    </x-sistema.panel>
</x-sistema.pagina>
