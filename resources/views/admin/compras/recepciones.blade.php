<x-sistema.panel titulo="Recepciones de proveedor">
    <ul class="divide-y divide-line">
        @foreach($detalles->whereNotNull('cantidad_recibida') as $detalle)
            @php
                $faltan = $detalle->cantidad - $detalle->cantidad_recibida;
                $dias = $detalle->recepcion_estimada ? (int) today()->diffInDays(\Illuminate\Support\Carbon::parse($detalle->recepcion_estimada)) : null;
                $estado = match (true) {
                    $faltan === 0 => 'Recibido completamente',
                    $dias !== null && $dias < 0 => 'Atrasado',
                    $dias !== null && $dias <= (int) app(\App\Sistema\Ajustes::class)->general('aviso_proveedor_dias', 3) => 'Próximo a recibir',
                    $detalle->cantidad_recibida > 0 => 'Recepción parcial',
                    default => 'Pendiente de recepción',
                };
            @endphp
            <li class="space-y-2 py-3">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div>
                        <p class="font-semibold">{{ $detalle->producto_nombre }}</p>
                        <p class="text-sm">{{ $detalle->cantidad_recibida }} de {{ $detalle->cantidad }} recibidas
                            @if($faltan && $dias !== null)
                                · {{ \Illuminate\Support\Carbon::parse($detalle->recepcion_estimada)->format('d/m/Y') }}
                                · {{ $dias === 0 ? 'Hoy' : abs($dias).($dias < 0 ? ' d de retraso' : ' d restantes') }}
                            @endif
                        </p>
                    </div>
                    <x-ui.estado :variante="$faltan === 0 ? 'exito' : 'pendiente'">{{ $estado }}</x-ui.estado>
                </div>
                @if($recepciones->has($detalle->id))
                    <ul class="space-y-1 text-sm text-muted">
                        @foreach($recepciones[$detalle->id] as $recepcion)
                            <li>{{ \Illuminate\Support\Carbon::parse($recepcion->recibida_en)->format('d/m/Y H:i') }} · {{ $recepcion->cantidad }} unidades · {{ $recepcion->responsable }}
                                @if($recepcion->observaciones) · {{ $recepcion->observaciones }} @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
                @if($faltan && $puedeRecibir)
                    <details>
                        <summary class="cursor-pointer font-semibold text-brand">Registrar recepción</summary>
                        <form method="post" action="{{ route($routePrefix.'.compras.recibir', $compra->id) }}" class="mt-2 grid items-end gap-2 sm:grid-cols-3">
                            @csrf
                            <input type="hidden" name="detalle_id" value="{{ $detalle->id }}">
                            <input type="hidden" name="solicitud_id" value="{{ \Illuminate\Support\Str::uuid() }}">
                            <label class="ui-label">Unidades recibidas<input name="cantidad" class="ui-input mt-1" type="number" required min="1" max="{{ $faltan }}"></label>
                            <label class="ui-label">Fecha y hora<input name="recibida_en" class="ui-input mt-1" type="datetime-local" value="{{ now()->format('Y-m-d\TH:i') }}" required></label>
                            <label class="ui-label">Observaciones<input name="observaciones" class="ui-input mt-1" maxlength="1000"></label>
                            <x-ui.accion type="submit" variante="primaria">Guardar recepción</x-ui.accion>
                        </form>
                    </details>
                @endif
                @if($faltan && $puedeProgramar)
                    <details>
                        <summary class="cursor-pointer font-semibold text-brand">Cambiar fecha estimada</summary>
                        <form method="post" action="{{ route($routePrefix.'.compras.programar', $compra->id) }}" class="mt-2 grid items-end gap-2 sm:grid-cols-3">
                            @csrf
                            @method('PATCH')
                            <input type="hidden" name="detalle_id" value="{{ $detalle->id }}">
                            <label class="ui-label">Nueva fecha<input name="recepcion_estimada" class="ui-input mt-1" type="date" value="{{ $detalle->recepcion_estimada }}" required></label>
                            <label class="ui-label">Motivo<input name="motivo" class="ui-input mt-1" maxlength="1000" required></label>
                            <x-ui.accion type="submit">Guardar fecha</x-ui.accion>
                        </form>
                    </details>
                @endif
            </li>
        @endforeach
    </ul>
</x-sistema.panel>
