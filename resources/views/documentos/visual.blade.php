@php
    $visual = $formato['visual'];
    $papel = $formato['papel'] ?? 'letter';
    [$nombrePapel, $anchoPapel, $altoPapel] = \App\Services\DisenoDocumento::PAPELES[$papel];
    $tipoDocumento ??= 'asignacion';
    $camposDocumento = app(\App\Services\DatosDocumento::class)->etiquetas($tipoDocumento);
    $valoresDocumento = ['empresa' => $formato['empresa'], 'referencia' => $referencia, 'fecha_registro' => $fechaTipada ?? null]
        + ($valoresTipados ?? []) + $datos + $formato['identidad'];
    $fechaDocumento ??= null;
    $bloquesVisibles = array_filter($visual['bloques'], function ($bloque) use ($valoresDocumento, $fechaDocumento) {
        if (empty($bloque['ocultar_vacio'])) {
            return true;
        }

        return filled($bloque['tipo'] === 'fecha' ? $fechaDocumento : ($valoresDocumento[$bloque['campo']] ?? null));
    });
@endphp
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $formato['titulo'] }}</title>
    @include('documentos.estilos-visual')
    <style>
        @page { size: {{ $papel }}; margin: {{ $visual['margen'] }}pt; }
        body { margin: 0; font: 10pt "DejaVu Sans", sans-serif; }
        .ep-salto { page-break-before: always; break-before: page; }
        .ep-visor { display: none; }
        @media screen {
            body { background: #e9eff6; }
            .ep-visor { display: flex; align-items: center; justify-content: center; gap: 12px; flex-wrap: wrap; padding: 12px; background: #13365c; color: white; }
            .ep-visor button, .ep-visor a { background: white; color: #174c82; font: bold 14px sans-serif; text-decoration: none; border: 0; border-radius: 7px; padding: 10px 14px; cursor: pointer; }
            .ep-carta { box-sizing: border-box; min-height: {{ $altoPapel }}in; width: {{ $anchoPapel }}in; max-width: 100%; margin: 18px auto; padding: min({{ $visual['margen'] }}pt, 5vw); background: white; box-shadow: 0 3px 14px #1234; }
            .ep-salto { border-top: 1px dashed #9cadc0; padding-top: 14px; }
        }
    </style>
</head>
<body>
    @unless($pdfServidor ?? false)
        <div class="ep-visor">
            {{ $nombrePapel }}
            @unless($portatil ?? false)
                <a href="{{ $urlDescarga ?? request()->fullUrlWithQuery(['pdf' => 1]) }}">Descargar PDF</a>
            @endunless
            <button type="button" onclick="window.print()">Imprimir / Guardar PDF</button>
        </div>
    @endunless
    <main class="ep-carta">
        @foreach($bloquesVisibles as $bloque)
            @php
                $resto = 100 - $bloque['ancho'];
                $izquierda = match ($bloque['alineacion']) {
                    'right' => $resto, 'center' => $resto / 2, default => 0,
                };
            @endphp
            <div @class(['ep-salto' => !$loop->first && $bloque['salto']])
                 style="margin-left: {{ $izquierda }}%; margin-right: {{ $resto - $izquierda }}%; padding-bottom: {{ $bloque['separacion'] }}pt">
                <div class="ep-bloque ep-{{ $bloque['tipo'] }}"
                     style="font-family: '{{ $bloque['fuente'] }}'; font-size: {{ $bloque['tamano'] }}pt; text-align: {{ $bloque['alineacion'] }}; padding: {{ $bloque['relleno'] }}pt; border: {{ $bloque['borde'] }}pt solid #426487">
                    @include('documentos.bloque', ['tipoBloque' => $bloque['tipo'], 'texto' => $bloque['texto'], 'campo' => $bloque['campo'] ?? null, 'imagen' => $bloque['imagen'] ?? null, 'ajustesBloque' => $bloque])
                </div>
            </div>
        @endforeach
        @if($formato['pie'])<p>{{ $formato['pie'] }}</p>@endif
    </main>
</body>
</html>
