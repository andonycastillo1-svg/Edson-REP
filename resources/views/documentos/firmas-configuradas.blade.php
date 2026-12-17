<table class="ep-firmas ep-firmas-config signature-table" role="presentation" style="page-break-inside: auto">
    @foreach($configFirmas['distribucion'] === 'filas' ? array_chunk($firmantes, 1, true) : [$firmantes] as $grupoFirma)
        <tr>
            @foreach($grupoFirma as $indice => $nombreFirma)
                <td @if(count($grupoFirma) === 1) style="width: 100%" @endif>
                    <b class="ep-titulo">{{ $configFirmas['titulos'][$indice] ?? $formato['firma_'.($indice + 1)] }}</b>
                    @foreach($configFirmas['campos'] as $campoFirma)
                        @php
                            $valorFirma = match ($campoFirma) {
                                'nombre' => $nombreFirma,
                                'puesto' => $puestosFirmantes[$indice] ?? null,
                                default => null,
                            };
                        @endphp
                        <p style="margin-top: {{ $configFirmas['espacio'] }}pt; padding-top: {{ $campoFirma === 'firma' ? $configFirmas['altura'] : 0 }}pt">
                            {{ \App\Services\DatosDocumento::FIRMA_CAMPOS[$campoFirma] }}@if(filled($valorFirma)) · {{ $valorFirma }}@endif
                        </p>
                    @endforeach
                </td>
            @endforeach
        </tr>
    @endforeach
</table>
