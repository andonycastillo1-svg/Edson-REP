@php
    $condiciones = \App\Services\DevolverCustodiaCompleta::CONDICIONES;
    $actuaciones = $registro->actuaciones->map(fn ($fila) => $fila->created_at->format('d/m/Y H:i').' · '.$fila->usuario->name.' · '.$fila->nota)->implode("\n");
    $datos = [
        'Colaborador' => $registro->colaborador->nombre, 'Código' => $registro->colaborador_codigo,
        'Puesto' => $registro->colaborador->puesto, 'Región' => $registro->region->nombre, 'Bodega' => $registro->bodega->etiqueta,
        'Motivo de baja' => \App\Models\BajaPersonal::MOTIVOS[$registro->motivo] ?? 'Sin registrar',
        'Recibió' => $registro->receptor->name.' · '.$registro->recibido_en->format('d/m/Y H:i'),
        'Verificó' => $registro->verificador->name.' · '.$registro->verificado_en->format('d/m/Y H:i'),
        'Estado' => \App\Models\BajaPersonal::ESTADOS[$registro->estado],
        ...($registro->observaciones ? ['Observaciones' => $registro->observaciones] : []),
        ...($registro->justificacion ? ['Diferencias de verificación' => $registro->justificacion] : []),
        ...($registro->cerrado_en ? ['Cierre de RR. HH.' => $registro->responsableCierre->name.' · '.$registro->cerrado_en->format('d/m/Y H:i')] : []),
    ];
    $plantilla['pie'] = implode("\n\n", array_filter([$plantilla['pie'],
        'Referencia económica para revisión de RR. HH.',
        $actuaciones ? 'Seguimiento de RR. HH.'."\n".$actuaciones : null,
    ]));
@endphp
@include(isset($plantilla['visual']) ? 'documentos.visual' : 'documentos.hoja', [
    'fechaTipada' => $registro->verificado_en->toIso8601String(),
    'tipoDocumento' => 'devolucion', 'fechaDocumento' => $registro->verificado_en->format('d/m/Y'),
    'referencia' => 'Expediente de baja #'.$registro->id,
    'formato' => $plantilla,
    'columnas' => ['Código', 'Producto', 'Asignados', 'Buen estado', 'Dañados', 'Faltantes', 'Referencia'],
    'anchosColumnas' => [14, 19, 11, 11, 9, 9, 27],
    'filas' => $registro->lineas->map(fn ($fila) => [
        $fila->custodia['codigo'], $fila->custodia['producto'], $fila->cantidad,
        $fila->verificacion['buen_estado'], $fila->verificacion['danado'], $fila->verificacion['sin_retorno'],
        collect($fila->incidencias)->map(fn ($info, $clave) =>
            $condiciones[$clave].' · '.($info['importe'] === null ? \App\Models\BajaPersonalLinea::estadoReferencia($info) : \App\Sistema\IdentidadEmpresa::simbolo($plantilla['moneda'] ?? null).' '.number_format($info['importe'], 2)))->implode(' / ') ?: '—',
    ]),
    'firmantes' => [$registro->receptor->name, $registro->verificador->name],
    'pdfServidor' => true,
])
