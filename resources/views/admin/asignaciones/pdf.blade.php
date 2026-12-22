@php
    $primera = $asignaciones->first();
    $entrega = $primera->entrega;
    $visible = $formato['campos'];
    $vida = in_array('vida', $visible, true);
    $valor = in_array('valor', $visible, true);
    $datos = [
        'Colaborador' => $colaborador->nombre,
        'Código de identificación' => $colaborador->codigo,
        ...(in_array('puesto', $visible, true) ? ['Puesto' => $colaborador->puesto] : []),
        ...(in_array('region', $visible, true) ? ['Región' => $colaborador->region?->nombre] : []),
        'Bodega de salida' => $primera->bodega?->etiqueta ?? $bodegaAsignador,
        'Fecha de entrega' => ($entrega?->salida_en ?? $primera->fecha)?->format('d/m/Y H:i'),
        'Responsable de entrega' => $asignadorNombre,
        'Responsable de recepción' => $entrega && !$entrega->confirmada_en ? 'Recepción pendiente' : $colaborador->nombre,
        ...(in_array('recepcion', $visible, true) ? ['Fecha de recepción' => $entrega?->recibida_en?->format('d/m/Y H:i')] : []),
        ...($valor && $asignaciones->every(fn ($fila) => $fila->costoAcreditado() !== null) ? ['Valor histórico total' => \App\Sistema\IdentidadEmpresa::simbolo($formato['moneda'] ?? null).' '.number_format($total, 2)] : []),
        ...(in_array('observaciones', $visible, true) && $primera->observaciones ? ['Observaciones' => $primera->observaciones] : []),
    ];
    $columnas = ['Código', 'Producto', 'Cantidad', ...($vida ? ['Vida útil al entregar'] : []), ...($valor ? ['Costo unitario'] : [])];
    $filas = $asignaciones->map(fn ($fila) => [
        $fila->producto_codigo, $fila->producto?->nombre, $fila->cantidad,
        ...($vida ? [$fila->vida_util_disponible_segundos !== null ? floor($fila->vida_util_disponible_segundos / 86400).' días'
            : $fila->vidaEtiqueta()] : []),
        ...($valor ? [$fila->costoAcreditado() !== null ? \App\Sistema\IdentidadEmpresa::simbolo($formato['moneda'] ?? null).' '.number_format((float) $fila->costoAcreditado(), 2) : 'Desconocido'] : []),
    ]);
@endphp
@include(isset($formato['visual']) ? 'documentos.visual' : 'documentos.hoja', [
    'valoresTipados' => [
        'fecha_recepcion' => in_array('recepcion', $visible, true) ? $entrega?->recibida_en?->toIso8601String() : null,
        'valor_total' => array_key_exists('Valor histórico total', $datos) ? $total : null,
    ],
    'filasTipadas' => isset($formato['visual']) && $valor ? $asignaciones->map(fn ($fila) => ['Costo unitario' => $fila->costoAcreditado()]) : [],
    'fechaTipada' => ($entrega?->salida_en ?? $primera->fecha)?->toIso8601String(),
    'tipoDocumento' => 'asignacion', 'fechaDocumento' => ($entrega?->salida_en ?? $primera->fecha)?->format('d/m/Y'),
    'referencia' => 'Asignación · '.$grupo,
    'firmantes' => [$asignadorNombre, $colaborador->nombre],
    'puestosFirmantes' => [null, in_array('puesto', $visible, true) ? $colaborador->puesto : null],
])
