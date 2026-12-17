<?php

namespace App\Services;

use App\Sistema\IdentidadEmpresa;
use Illuminate\Support\Carbon;

class DatosDocumento
{
    public const FORMATOS = [
        'original' => 'Original',
        'fecha' => 'Fecha (día/mes/año)',
        'iso' => 'Fecha (año-mes-día)',
        'hora' => 'Fecha y hora',
        'entero' => 'Número entero',
        'decimal' => 'Número con dos decimales',
        'moneda' => 'Moneda del documento',
    ];

    public const FIRMA_CAMPOS = [
        'fecha' => 'Fecha', 'firma' => 'Firma', 'nombre' => 'Nombre', 'puesto' => 'Puesto', 'dpi' => 'DPI',
    ];

    public const FIRMA_INICIAL = [
        'campos' => ['fecha', 'firma', 'nombre', 'puesto', 'dpi'],
        'distribucion' => 'columnas', 'altura' => 12, 'espacio' => 3, 'titulos' => [null, null],
    ];

    private const OPERATIVOS = ['asignacion', 'traslado', 'devolucion'];
    private const PERSONA = ['colaborador', 'codigo', 'puesto', 'region'];

    public function fuentes(string $tipo): array
    {
        $empresa = [
            'empresa' => ['Empresa', 'texto'], 'razon_social' => ['Razón social', 'texto'],
            'direccion' => ['Dirección empresarial', 'texto'], 'telefono' => ['Teléfono empresarial', 'texto'],
            'correo_corporativo' => ['Correo empresarial', 'texto'],
        ];
        $registro = ['referencia' => ['Referencia', 'texto'], 'fecha_registro' => ['Fecha del documento', 'fecha']];
        $personas = [];
        switch ($tipo) {
            case 'asignacion':
                $registro += [
                    'Bodega de salida' => ['Bodega de salida', 'texto'], 'Responsable de entrega' => ['Responsable de entrega', 'texto'],
                    'fecha_recepcion' => ['Fecha de recepción', 'fecha'], 'valor_total' => ['Valor histórico total', 'moneda'],
                ];
                $personas = ['Colaborador' => ['Nombre del colaborador', 'texto'], 'Código de identificación' => ['Código del colaborador', 'texto']];
                break;
            case 'traslado':
                $registro += [
                    'Origen' => ['Bodega de origen', 'texto'], 'Destino' => ['Bodega de destino', 'texto'],
                    'Estado' => ['Estado', 'texto'], 'Solicitó y entrega' => ['Solicitó y entrega', 'texto'],
                    'fecha_recepcion' => ['Fecha de aprobación', 'fecha'],
                ];
                break;
            case 'devolucion':
                $registro += ['Registró' => ['Registró', 'texto']];
                $personas = [
                    'Colaborador' => ['Nombre del colaborador', 'texto'], 'Código' => ['Código del colaborador', 'texto'],
                    'Región' => ['Región', 'texto'],
                ];
                break;
            default:
                $registro += ['responsable' => ['Usuario emisor', 'texto']];
                $personas = [
                    'colaborador' => ['Nombre del colaborador', 'texto'], 'codigo' => ['Código del colaborador', 'texto'],
                    'puesto' => ['Puesto del colaborador', 'texto'], 'region' => ['Región del colaborador', 'texto'],
                ];
        }

        return array_filter([
            'empresa' => ['nombre' => 'Empresa configurada', 'campos' => $empresa],
            'registro' => ['nombre' => match ($tipo) {
                'asignacion' => 'Asignación asociada', 'traslado' => 'Traslado asociado',
                'devolucion' => 'Devolución asociada', default => 'Emisión del documento',
            }, 'campos' => $registro],
            'colaborador' => $personas ? ['nombre' => 'Colaborador asociado', 'campos' => $personas] : null,
        ]);
    }

    public function campos(string $tipo): array
    {
        return array_merge(...array_column($this->fuentes($tipo), 'campos'));
    }

    public function etiquetas(string $tipo): array
    {
        return array_map(fn ($campo) => $campo[0], $this->campos($tipo));
    }

    public static function requiereColaborador(array $diseno): bool
    {
        foreach ($diseno['bloques'] ?? [] as $bloque) {
            if (in_array($bloque['campo'] ?? null, self::PERSONA, true)
                || ($bloque['tipo'] === 'tabla_datos' && array_intersect(array_column($bloque['columnas'] ?? [], 'campo'), self::PERSONA))) {
                return true;
            }
        }

        return false;
    }

    public function columnas(string $tipo): array
    {
        if (!in_array($tipo, self::OPERATIVOS, true)) {
            return $this->campos($tipo);
        }

        return [
            'Código' => ['Código', 'texto'],
            'Producto' => ['Producto', 'texto'],
            'Cantidad' => ['Cantidad', 'numero'],
        ] + match ($tipo) {
            'asignacion' => [
                'Vida útil al entregar' => ['Vida útil al entregar', 'texto', 'vida'],
                'Costo unitario' => ['Costo unitario', 'moneda', 'valor'],
            ],
            'devolucion' => ['Bodega de origen' => ['Bodega de origen', 'texto'], 'Condición' => ['Condición', 'texto']],
            default => [],
        };
    }

    public static function opcionesFormato(string $clase): array
    {
        return match ($clase) {
            'fecha' => ['original', 'fecha', 'iso', 'hora'],
            'moneda' => ['original', 'moneda', 'decimal', 'entero'],
            'numero' => ['original', 'entero', 'decimal'],
            default => ['original'],
        };
    }

    public static function formato(mixed $valor, string $formato, ?string $moneda): mixed
    {
        if (blank($valor) || $formato === 'original') {
            return $valor;
        }
        if (in_array($formato, ['fecha', 'iso', 'hora'], true)) {
            // Las fechas configurables provienen de valores ISO preparados por cada emisor.
            $fecha = Carbon::parse($valor);

            return $fecha->format(match ($formato) {
                'iso' => 'Y-m-d', 'hora' => 'd/m/Y H:i', default => 'd/m/Y',
            });
        }
        if (!is_numeric($valor)) {
            return $valor;
        }
        $numero = number_format((float) $valor, $formato === 'entero' ? 0 : 2);

        return $formato === 'moneda' ? IdentidadEmpresa::simbolo($moneda).' '.$numero : $numero;
    }

    public function tabla(string $tipo, array $config, array $contexto): array
    {
        $catalogo = $this->columnas($tipo);
        $formato = $contexto['formato'];
        $personalizado = !in_array($tipo, self::OPERATIVOS, true);
        $origen = $contexto['columnas'] ?? [];
        $baja = in_array('Asignados', $origen, true);
        if ($baja) {
            // La hoja de baja usa «Asignados» y siempre conserva la clasificación de RR. HH.
            $origen[array_search('Asignados', $origen, true)] = 'Cantidad';
            foreach (['Buen estado', 'Dañados', 'Faltantes', 'Referencia'] as $columna) {
                $config[] = ['campo' => $columna, 'formato' => 'original'];
            }
        }
        $indices = array_flip($origen);
        $config = array_filter($config, fn ($columna) => $personalizado || isset($indices[$columna['campo']]));
        $encabezados = array_values(array_map(function ($columna) use ($catalogo, $baja) {
            $campo = $columna['campo'];

            return $columna['etiqueta'] ?? ($baja && $campo === 'Cantidad' ? 'Asignados' : ($catalogo[$campo][0] ?? $campo));
        }, $config));
        $filas = $personalizado ? array_fill(0, $contexto['filasMuestra'] ?? 1, $contexto['valoresDocumento']) : $contexto['filas'];
        $numericos = $contexto['filasTipadas'] ?? [];
        $resultado = [];
        foreach ($filas as $i => $fila) {
            $celdas = [];
            foreach ($config as $columna) {
                $campo = $columna['campo'];
                $estilo = $columna['formato'] ?? 'original';
                $valor = $personalizado ? ($fila[$campo] ?? null) : ($fila[$indices[$campo]] ?? null);
                if ($estilo !== 'original' && isset($numericos[$i][$campo])) {
                    $valor = $numericos[$i][$campo];
                }
                $celdas[] = self::formato($valor, $estilo, $formato['moneda'] ?? null);
            }
            $resultado[] = $celdas;
        }

        return [$encabezados, $resultado];
    }
}
