@php
    $etiquetas = \App\Services\PlanCompras::ETAPAS;
    $puedeVincularCompra = app(\App\Services\AccesoInventarioOperativo::class)->tiene(auth()->user(), 'compras.vincular');
    $prefijo = \App\Services\AccesoInventarioOperativo::prefijo(auth()->user());
    $porConsolidado = $lineas->groupBy('consolidado_id');
    $lineasPlan = $lineas->whereIn('consolidado_id', $planificables->modelKeys());
    $comprables = $lineasPlan->where('pendiente', '>', 0)->pluck('consolidado_id')->unique()->values()->all();
    $porConciliar = $facturas->collapse()->whereNull('distribucion_confirmada_en')->unique('id');
@endphp
<x-sistema.pagina titulo="Necesidades de compra" descripcion="Compara lo aprobado con el saldo central y las facturas recibidas." :volver="route('dashboard')">
    <x-slot:acciones>
        @if(app(\App\Services\FlujoAcceso::class)->puede(auth()->user(), 'exportar_compras'))<x-ui.exportar-excel />@endif
        @if($estado === 'aprobado' && $bodega && $comprables)
            @if($puedeVincularCompra)
                <a class="ui-btn-primary" href="{{ route($prefijo.'.compras.create', ['consolidados' => $comprables]) }}">Registrar compra</a>
            @endif
        @endif
    </x-slot:acciones>
    @unless($bodega)
        <p class="ui-alert-warning">Configura la bodega central para consultar existencias y calcular compras.</p>
    @endunless

    <x-sistema.panel>
        <div class="flujo-cabecera-panel">
            <h2 class="text-lg font-bold">Consolidados</h2>
            <nav class="flex flex-wrap gap-1" aria-label="Estado de compra">
                @foreach(['aprobado' => 'Aprobados', 'cerrado' => 'Compras cerradas'] as $clave => $nombre)
                    <a class="flujo-tab" href="{{ route('flujo.compras.index', ['estado' => $clave]) }}" @if($estado === $clave) aria-current="page" @endif>{{ $nombre }}</a>
                @endforeach
            </nav>
        </div>
        <form method="GET" class="mb-3 flex flex-wrap items-end gap-2">
            <input type="hidden" name="estado" value="{{ $estado }}">
            <label class="ui-label grow">Buscar consolidado
                <input class="ui-input mt-1" name="q" type="search" maxlength="150" placeholder="Nombre, producto o colaborador" value="{{ request('q') }}">
            </label>
            <label class="ui-label">Etapa operativa
                <select class="ui-input mt-1" name="etapa">
                    @foreach(['atencion' => 'Por planificar, comprar o conciliar', 'todas' => 'Todas las etapas'] + $etiquetas as $clave => $nombre)
                        <option value="{{ $clave }}" @selected($etapa === $clave)>{{ $clave === 'conciliar' ? 'Por conciliar' : $nombre }}</option>
                    @endforeach
                </select>
            </label>
            <button class="ui-btn-primary">Consultar</button>
        </form>
        <p class="mb-3 text-sm">El plan fija la cobertura por inventario. La entrega requiere confirmar la recepción del colaborador. El resumen usa la página actual o tu selección.</p>
        @if($disponibles->isEmpty())
            <p class="text-sm">No hay consolidados en este estado.</p>
        @else
            <details class="flujo-lectura" @if($seleccion->isEmpty() || request()->has('consolidados')) open @endif>
                <summary>Cambiar selección <span class="ml-2 font-medium text-slate-600">{{ $seleccion->count() }} de {{ $disponibles->total() }} seleccionados</span></summary>
                <form method="GET" class="space-y-3 p-4">
                    <input type="hidden" name="estado" value="{{ $estado }}">
                    <input type="hidden" name="q" value="{{ request('q') }}">
                    <input type="hidden" name="etapa" value="{{ $etapa }}">
                    <input type="hidden" name="lista" value="{{ $disponibles->currentPage() }}">
                    @foreach($seleccion->whereNotIn('id', $disponibles->pluck('id')) as $previa)
                        <input type="hidden" name="consolidados[]" value="{{ $previa->id }}">
                    @endforeach
                    <input type="hidden" name="seleccion_manual" value="1">
                    <fieldset class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                        <legend class="sr-only">Consolidados para el resumen</legend>
                        @foreach($disponibles as $fila)
                            <label class="flujo-eleccion">
                                <input class="mt-1" type="checkbox" name="consolidados[]" value="{{ $fila->id }}" @checked($seleccion->contains('id', $fila->id))>
                                <span class="min-w-0 break-words"><strong class="block text-slate-900">{{ $fila->nombre }}</strong>{{ $fila->coordinador?->name }}
                                    <small class="block">{{ $etiquetas[$etapas[$fila->id]] }}</small></span>
                            </label>
                        @endforeach
                    </fieldset>
                    <button class="ui-btn-primary">Actualizar resumen</button>
                    <a class="ui-btn-secondary" href="{{ request()->fullUrlWithoutQuery(['consolidados', 'seleccion_manual']) }}">Usar esta página</a>
                </form>
            </details>
            {{ $disponibles->links() }}
        @endif
    </x-sistema.panel>

    @if($seleccion->isNotEmpty())
        <x-sistema.panel>
            <div class="flujo-cabecera-panel">
                <div>
                    <h2 class="text-lg font-bold">Resumen por producto</h2>
                    <p class="mt-1 max-w-3xl text-sm">La compra total suma lo recibido y lo pendiente. El saldo actual aparece una vez por producto. Cuando existe un plan guardado, el pendiente sigue sus cantidades.</p>
                </div>
                @if($bodega)<span class="ui-badge ui-badge-info">{{ $bodega->etiqueta }}</span>@endif
            </div>
            @if($porConciliar->isNotEmpty())
                <div class="ui-alert-warning mb-4">
                    <p class="font-semibold">Hay facturas históricas pendientes de conciliación. Sus unidades aún no se suman a las recibidas.</p>
                    @include('flujo.facturas-consolidado', ['facturas' => $porConciliar])
                </div>
            @endif
            @if($resumen->isNotEmpty())
                <dl class="flujo-resumen mb-4">
                    <div><dt>Consolidados</dt><dd>{{ $seleccion->count() }}</dd></div>
                    <div><dt>Productos</dt><dd>{{ $resumen->count() }}</dd></div>
                    <div><dt>Con compra pendiente</dt><dd>{{ $bodega ? $resumen->where('pendiente', '>', 0)->count() : '—' }}</dd></div>
                    <div><dt>Facturas vinculadas</dt><dd>{{ $facturas->collapse()->unique('id')->count() }}</dd></div>
                </dl>
                <div class="ui-table-scroll" tabindex="0" role="region" aria-label="Resumen por producto">
                    <table class="ui-table min-w-[700px]">
                        <thead><tr><th>Producto</th><th>Aprobado</th><th>Saldo central actual</th><th>Stock del plan</th><th>Compra total prevista</th><th>Comprado o pedido</th><th>Recibido</th><th>Pendiente del proveedor</th><th>Pendiente de compra</th></tr></thead>
                        <tbody>
                            @foreach($resumen as $fila)
                                <tr>
                                    <th scope="row">
                                        {{ $fila['producto'] }} <span class="text-xs text-slate-600">· {{ $fila['codigo'] }}</span>
                                        @if($fila['sin_cobertura'] > 0)
                                            <span class="block text-sm text-amber-800">{{ $fila['sin_cobertura'] }} sin plan de cobertura</span>
                                        @endif
                                    </th>
                                    <td>{{ $fila['aprobada'] }}</td><td>{{ $fila['central'] ?? '—' }}</td>
                                    <td>{{ $fila['considerada'] ?? '—' }}</td><td>{{ $fila['compra_total'] ?? '—' }}</td>
                                    <td>{{ $fila['comprada'] }}</td><td>{{ $fila['recibida'] }}</td><td>{{ $fila['pendiente_recepcion'] }}</td>
                                    <td class="{{ $fila['pendiente'] > 0 ? 'font-semibold text-amber-800' : '' }}">{{ $fila['pendiente'] ?? '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <p class="text-sm">Los consolidados seleccionados no tienen productos.</p>
            @endif
        </x-sistema.panel>

        <x-sistema.panel titulo="Seguimiento por consolidado">
            <div class="grid gap-2">
                @foreach($seleccion as $consolidado)
                    @php
                        $filas = $porConsolidado->get($consolidado->id, collect());
                        $vinculadas = $facturas->get($consolidado->id, collect());
                        $requiereConciliar = $vinculadas->contains('distribucion_confirmada_en', null);
                        $cubierto = $filas->sum('aprobada') > 0 && !$requiereConciliar && !$filas->contains(fn ($fila) => $fila['pendiente'] > 0 || $fila['pendiente_recepcion'] > 0 || $fila['sin_cobertura'] > 0);
                    @endphp
                    <details class="flujo-lectura" @if($seleccion->count() === 1) open @endif>
                        <summary>{{ $consolidado->nombre }}
                            <span class="ui-badge {{ $cubierto ? 'ui-badge-success' : 'ui-badge-warning' }} ml-1">{{ $etiquetas[$etapas[$consolidado->id]] }}</span>
                            @if($cubierto)<small>Requerimiento cubierto</small>@endif
                        </summary>
                        <div class="space-y-3 p-4">
                            <div class="ui-table-scroll" tabindex="0" role="region" aria-label="Cantidades de {{ $consolidado->nombre }}">
                                <table class="ui-table min-w-[550px]">
                                    <thead><tr><th>Producto</th><th>Aprobado</th><th>Stock del plan</th><th>Compra decidida</th><th>Comprado o pedido</th><th>Recibido</th><th>Pendiente del proveedor</th><th>Pendiente de compra</th><th>Asignado</th><th>Entregado</th></tr></thead>
                                    <tbody>
                                        @foreach($filas as $fila)
                                            <tr>
                                                <th scope="row">{{ $fila['producto'] }} <span class="text-xs text-slate-600">{{ $fila['codigo'] }}</span></th>
                                                <td>{{ $fila['aprobada'] }}</td><td>{{ $fila['considerada'] ?? '—' }}</td><td>{{ $fila['decidida'] ?? '—' }}</td>
                                                <td>{{ $fila['comprada'] }}</td><td>{{ $fila['recibida'] }}</td><td>{{ $fila['pendiente_recepcion'] }}</td><td>{{ $bodega ? $fila['sugerida'] : '—' }}</td>
                                                <td>{{ $fila['asignadas'] }}</td><td>{{ $fila['entregadas'] }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                            @if($filas->contains(fn ($fila) => $fila['decidida'] === null))
                                <p class="text-sm">El pendiente de las líneas sin plan se estima con el saldo actual en consolidados aprobados.</p>
                            @endif
                            @include('flujo.facturas-consolidado', ['facturas' => $vinculadas])
                            @if($estado === 'aprobado' && $bodega && in_array($consolidado->id, $comprables))
                                @if($puedeVincularCompra)
                                    <a class="ui-btn-secondary" href="{{ route($prefijo.'.compras.create', ['consolidados' => [$consolidado->id]]) }}">Registrar nueva compra</a>
                                @endif
                            @endif
                        </div>
                    </details>
                @endforeach
            </div>
        </x-sistema.panel>

        @if(app(\App\Services\FlujoAcceso::class)->puede(auth()->user(), 'plan_compras') && $estado === 'aprobado' && $bodega && $lineasPlan->isNotEmpty())
            <details class="flujo-lectura" @if($errors->has('propuestas') || $errors->has('propuestas.*')) open @endif>
                <summary>Ajustar plan de compra</summary>
                <form method="POST" action="{{ route('flujo.compras.plan') }}" class="space-y-4 p-4" data-plan-compras>
                    @csrf
                    @foreach($planificables as $fila)<input type="hidden" name="consolidados[]" value="{{ $fila->id }}">@endforeach
                    <p class="text-sm">Guarda el plan si quieres fijar el saldo que se usará y la compra total. Registra la autorización de Gerencia en la factura de compra.</p>
                    <div class="ui-table-scroll" tabindex="0" role="region" aria-label="Líneas del plan">
                        <table class="ui-table min-w-[530px]">
                            <thead><tr><th>Consolidado y producto</th><th>Aprobado</th><th>Comprado o pedido</th><th>Stock central</th><th>Stock a usar</th><th>Compra total</th><th>Pendiente</th></tr></thead>
                            <tbody>
                                @foreach($lineasPlan as $fila)
                                    @php($nombre = $seleccion->find($fila['consolidado_id'])->nombre)
                                    <tr data-plan-linea data-plan-stock="{{ $fila['central'] + $fila['stock_previo'] }}" data-plan-recibido="{{ $fila['comprada'] }}">
                                        <th scope="row">{{ $fila['producto'] }} · {{ $fila['codigo'] }}<span class="block text-xs text-slate-600">{{ $nombre }}</span>
                                            @if($fila['stock_previo'])<small class="block">Ya asignado de inventario previo · {{ $fila['stock_previo'] }}</small>@endif
                                        </th>
                                        <td>{{ $fila['aprobada'] }}</td><td>{{ $fila['comprada'] }}</td><td>{{ $fila['central'] }}</td>
                                        <td><input type="number" min="0" max="{{ $fila['aprobada'] - $fila['comprada'] }}" required class="ui-input w-24"
                                            data-plan-existencia aria-label="Stock a usar para {{ $fila['codigo'] }} en {{ $nombre }}" name="propuestas[{{ $fila['id'] }}][existencia]"
                                            value="{{ old('propuestas.'.$fila['id'].'.existencia', $fila['considerada_sugerida']) }}"></td>
                                        <td><input type="number" min="{{ $fila['comprada'] }}" max="{{ max($fila['comprada'], $fila['aprobada'] - $fila['stock_previo']) }}" required class="ui-input w-24"
                                            data-plan-compra aria-label="Compra total para {{ $fila['codigo'] }} en {{ $nombre }}" name="propuestas[{{ $fila['id'] }}][compra]"
                                            value="{{ old('propuestas.'.$fila['id'].'.compra', $fila['comprada'] + $fila['sugerida']) }}"></td>
                                        <td data-plan-pendiente>{{ $fila['sugerida'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <p class="ui-alert-warning" data-plan-aviso hidden role="status">Una línea supera el stock central actual. Revisa las cantidades antes de guardar.</p>
                    <button class="ui-btn-secondary">Guardar plan de compra</button>
                </form>
            </details>
        @endif
    @endif

    @if($constancias->total())
        <details class="flujo-lectura" @if(request()->has('page')) open @endif>
            <summary>Constancias históricas</summary>
            <div class="px-4 pb-4">
                <ul class="divide-y divide-slate-200 text-sm">
                    @foreach($constancias as $fila)
                        <li class="py-3">
                            <details>
                                <summary class="cursor-pointer font-semibold">{{ $fila->fecha->format('d/m/Y') }} · {{ $fila->autorizo }} · {{ $fila->medio }}</summary>
                                <p class="my-2 whitespace-pre-wrap">{{ $fila->referencia }}</p>
                                @if($fila->ruta)<a class="flujo-enlace" href="{{ route('flujo.compras.documento', $fila) }}">Abrir adjunto</a>@endif
                                @if(!isset($fila->plan[0]['consolidado_id']))
                                    <p class="mt-2 text-amber-800">Constancia histórica con cantidades de planificación sin desglose confirmado.</p>
                                    <p>{{ $fila->consolidados->pluck('nombre')->join(', ') }}</p>
                                @endif
                                <ul class="mt-2">
                                    @foreach($fila->plan as $detalle)
                                        <li>{{ $fila->consolidados->find($detalle['consolidado_id'] ?? null)?->nombre }} {{ $detalle['producto'] }} · {{ $detalle['propuesta'] }} unidades propuestas</li>
                                    @endforeach
                                </ul>
                            </details>
                        </li>
                    @endforeach
                </ul>
                {{ $constancias->links() }}
            </div>
        </details>
    @endif
</x-sistema.pagina>
