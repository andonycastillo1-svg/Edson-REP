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
    @case('productos')
        <table class="ep-tabla products-table" aria-label="Productos">
            <thead>
                <tr>
                    @foreach($columnas as $columna)
                        <th scope="col" @if(isset($anchosColumnas[$loop->index])) style="width: {{ $anchosColumnas[$loop->index] }}%" @elseif($loop->index === 1) style="width: {{ count($columnas) === 5 ? 27 : 34 }}%" @endif>{{ $columna }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach($filas as $fila)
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
        @break
    @case('fecha')
        <p><b>Fecha</b> · {{ $fechaDocumento ?? '—' }}</p>
        @break
    @case('campo')
        <p><b data-etiqueta-campo>{{ $camposDocumento[$campo ?? 'empresa'] ?? '' }}</b> · <span data-valor-campo>{{ $valoresDocumento[$campo ?? 'empresa'] ?? '—' }}</span></p>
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
