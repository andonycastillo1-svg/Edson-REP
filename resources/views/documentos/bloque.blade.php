@switch($tipoBloque)
    @case('logo')
        <img src="{{ $formato['logo_uri'] }}" alt="Logotipo de la empresa" style="width: 100%">
        @break
    @case('empresa')
        <p class="ep-titulo">{{ $formato['empresa'] }}@if($formato['departamento']) · {{ $formato['departamento'] }}@endif</p>
        @if($formato['identidad'])
            <p class="ep-meta">{{ implode(' · ', array_filter($formato['identidad'])) }}</p>
        @endif
        @break
    @case('encabezado')
        @if($formato['encabezado'])<p class="ep-meta">{{ $formato['encabezado'] }}</p>@endif
        <p class="ep-titulo ep-texto" data-texto>{{ $texto ?? $formato['titulo'] }}</p>
        <p class="ep-meta">{{ $referencia }}</p>
        @if($formato['introduccion'])<p class="ep-texto">{{ $formato['introduccion'] }}</p>@endif
        @break
    @case('colaborador')
        <table class="ep-datos info-table" role="presentation">
            @foreach(array_chunk(\Illuminate\Support\Arr::except($datos, ['Observaciones']), 2, true) as $par)
                <tr>
                    @foreach($par as $clave => $valor)
                        <td><b>{{ $clave }}</b> · {{ filled($valor) ? $valor : '—' }}</td>
                    @endforeach
                    @if(count($par) === 1)<td></td>@endif
                </tr>
            @endforeach
        </table>
        @if(!empty($datos['Observaciones']))<p class="ep-texto"><b>Observaciones</b> · {{ $datos['Observaciones'] }}</p>@endif
        @break
    @case('tabla_datos')
    @case('productos')
        @php
            $tablaConfigurable = isset($ajustesBloque['columnas']);
            [$encabezados, $renglones] = $tablaConfigurable
                ? app(\App\Services\DatosDocumento::class)->tabla($tipoDocumento, $ajustesBloque['columnas'], [
                    'formato' => $formato, 'columnas' => $columnas ?? [], 'filas' => $filas ?? [],
                    'valoresDocumento' => $valoresDocumento, 'filasTipadas' => $filasTipadas ?? [], 'filasMuestra' => $filasMuestra ?? 1,
                ])
                : [$columnas ?? [], $filas ?? []];
        @endphp
        <table class="ep-tabla products-table" aria-label="Productos">
            <thead>
                <tr>
                    @foreach($encabezados as $columna)
                        <th scope="col" @if(!$tablaConfigurable && isset($anchosColumnas[$loop->index])) style="width: {{ $anchosColumnas[$loop->index] }}%" @elseif(!$tablaConfigurable && $loop->index === 1) style="width: {{ count($columnas) === 5 ? 27 : 34 }}%" @endif>{{ $columna }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach($renglones as $fila)
                    <tr>
                        @foreach($fila as $valor)<td>{{ $valor ?? '—' }}</td>@endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
        @break
    @case('condiciones')
        <p class="ep-texto" data-texto>{{ $texto ?? $formato['condiciones'] }}</p>
        @if($formato['aceptacion'])<p class="ep-texto"><b>{{ $formato['aceptacion'] }}</b></p>@endif
        @break
    @case('firmas')
        @if(isset($ajustesBloque['firmas']))
            @include('documentos.firmas-configuradas', ['configFirmas' => $ajustesBloque['firmas']])
        @else
        <table class="ep-firmas signature-table" role="presentation">
            <tr>
                @foreach($firmantes as $indice => $nombreFirma)
                    <td>
                        <b class="ep-titulo">{{ $formato['firma_'.($indice + 1)] }}</b>
                        <p>Fecha</p>
                        <p class="ep-trazo">Firma</p>
                        <p>Nombre · {{ $nombreFirma }}</p>
                        <p>Puesto · {{ $puestosFirmantes[$indice] ?? '' }}</p>
                        <p>DPI</p>
                    </td>
                @endforeach
            </tr>
        </table>
        @endif
        @break
    @case('fecha')
    @case('campo')
        @php
            $esFecha = $tipoBloque === 'fecha';
            $etiquetaCampo = $ajustesBloque['etiqueta'] ?? ($esFecha ? 'Fecha' : ($camposDocumento[$campo ?? 'empresa'] ?? ''));
            $datoCampo = $esFecha ? $fechaDocumento : ($valoresDocumento[$campo ?? 'empresa'] ?? null);
            $estiloCampo = $ajustesBloque['formato'] ?? 'original';
            if ($esFecha && $estiloCampo !== 'original') {
                $datoCampo = $valoresDocumento['fecha_registro'] ?? null;
            }
            $datoCampo = \App\Services\DatosDocumento::formato($datoCampo, $estiloCampo, $formato['moneda'] ?? null);
        @endphp
        <p><b data-etiqueta-campo>{{ $etiquetaCampo }}</b> · <span data-valor-campo>{{ filled($datoCampo) ? $datoCampo : '—' }}</span></p>
        @break
    @case('imagen')
        @if(filled($imagen ?? null))
            <img class="ep-ilustracion" src="{{ $imagen }}" alt="Imagen del documento">
        @endif
        @break
    @case('tabla')
        @php
            $contenidoTabla = \App\Services\DisenoDocumento::tabla($texto);
            $encabezadosTabla = array_shift($contenidoTabla) ?? [];
        @endphp
        <table class="ep-tabla products-table" data-tabla aria-label="Tabla de contenido">
            <thead><tr>@foreach($encabezadosTabla as $encabezado)<th scope="col">{{ $encabezado }}</th>@endforeach</tr></thead>
            <tbody>
                @foreach($contenidoTabla as $fila)
                    <tr>@foreach($fila as $valor)<td>{{ $valor }}</td>@endforeach</tr>
                @endforeach
            </tbody>
        </table>
        @break
    @case('texto')
        <p class="ep-texto" data-texto>{{ $texto ?? '' }}</p>
        @break
@endswitch
