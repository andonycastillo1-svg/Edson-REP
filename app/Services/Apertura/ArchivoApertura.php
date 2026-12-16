<?php

namespace App\Services\Apertura;

use Illuminate\Validation\ValidationException;

final class ArchivoApertura
{
    public const CAMPOS = [
        'referencia', 'tipo', 'bodega_id', 'producto_codigo', 'condicion', 'cantidad', 'costo_unitario',
        'ingresado_en', 'vida_original_meses', 'vida_disponible_segundos', 'colaborador_codigo',
        'salida_en', 'recibida_en', 'documento', 'responsable_id',
    ];

    public function leer(string $ruta): array
    {
        if (str_contains($ruta, '://') || ! stream_is_local($ruta) || ! is_file($ruta) || ! is_readable($ruta) || filesize($ruta) > 10 * 1024 * 1024) {
            throw ValidationException::withMessages(['archivo' => 'Selecciona un CSV local legible de hasta 10 MiB.']);
        }
        $archivo = new \SplFileObject($ruta, 'rb');
        $archivo->setCsvControl(',', '"', '');
        $cabecera = $archivo->fgetcsv();
        $cabecera[0] = preg_replace('/^\xEF\xBB\xBF/', '', $cabecera[0] ?? '');
        if ($cabecera !== self::CAMPOS) {
            throw ValidationException::withMessages(['archivo' => 'Usa los encabezados de la plantilla de apertura en el mismo orden.']);
        }

        $filas = $documentos = $firmas = [];
        $total = 0;
        for ($n = 2; ($valores = $archivo->fgetcsv()) !== false; $n++) {
            if ($valores === [null]) {
                continue;
            }
            $error = static function (string $mensaje) use ($n): never {
                throw ValidationException::withMessages(['archivo' => "Fila $n. $mensaje"]);
            };
            if (count($valores) !== count(self::CAMPOS) || ! mb_check_encoding($valores, 'UTF-8')
                || preg_match('/[\x00-\x1F]/', implode('', $valores))) {
                $error('Comprueba las columnas y la codificación UTF-8.');
            }
            $fila = array_combine(self::CAMPOS, array_map('trim', $valores));
            $ref = strtoupper($fila['referencia']);
            if (! preg_match('/^[A-Z0-9][A-Z0-9._-]{0,79}$/D', $ref) || isset($filas[$ref])) {
                $error('La referencia debe ser única y tener de 1 a 80 caracteres simples.');
            }
            $fila['referencia'] = $ref;
            $custodia = $fila['tipo'] === 'asignado';
            if ((! $custodia && $fila['tipo'] !== 'disponible') || ! in_array($fila['condicion'], ['nuevo', 'usado'], true)) {
                $error('Usa disponible o asignado y la condición nuevo o usado.');
            }
            if ($fila['producto_codigo'] === '' || mb_strlen($fila['producto_codigo']) > 50
                || ! preg_match('/^[1-9]\d{0,17}$/D', $fila['bodega_id'])) {
                $error('Revisa el código del producto y el ID de la bodega.');
            }
            if (! preg_match('/^[1-9]\d{0,4}$/D', $fila['cantidad']) || ($total += (int) $fila['cantidad']) > 100000) {
                $error('Usa cantidades positivas y enteras de hasta 99999 por fila y 100000 en total.');
            }
            if (! preg_match('/^\d{1,10}(\.\d{1,2})?$/D', $fila['costo_unitario'])) {
                $error('Indica el costo documentado con punto y hasta dos decimales.');
            }
            [$entero, $fraccion] = array_pad(explode('.', $fila['costo_unitario']), 2, '');
            $fila['costo_unitario'] = (int) $entero.'.'.str_pad($fraccion, 2, '0');
            $meses = $fila['vida_original_meses'];
            $vida = $fila['vida_disponible_segundos'];
            if ($meses !== '' || $vida !== '') {
                if (! preg_match('/^[1-9]\d{0,4}$/D', $meses) || (int) $meses > 65535
                    || ! preg_match('/^(0|[1-9]\d{0,11})$/D', $vida) || (int) $vida > (int) $meses * 2592000
                    || ($fila['condicion'] === 'nuevo' && (int) $vida !== (int) $meses * 2592000)) {
                    $error('Revisa la vida original y los segundos disponibles al inicio del uso o del saldo.');
                }
            }
            if ($custodia) {
                if ($fila['colaborador_codigo'] === '' || mb_strlen($fila['colaborador_codigo']) > 20
                    || $fila['documento'] === '' || mb_strlen($fila['documento']) > 80
                    || ($fila['responsable_id'] !== '' && ! preg_match('/^[1-9]\d{0,17}$/D', $fila['responsable_id']))) {
                    $error('Comprueba el colaborador, la hoja original y el responsable de la custodia.');
                }
                $grupo = array_slice($fila, 10);
                $doc = $fila['documento'];
                if (isset($documentos[$doc]) && $documentos[$doc] !== $grupo) {
                    $error('Una misma hoja debe tener el mismo colaborador, fechas y responsable.');
                }
                $documentos[$doc] = $grupo;
            } elseif (array_filter(array_slice($fila, 10), fn ($valor) => $valor !== '')) {
                $error('Una existencia física no puede incluir datos de custodia.');
            }
            foreach ($custodia ? ['ingresado_en', 'salida_en', 'recibida_en'] : ['ingresado_en'] as $campo) {
                $fecha = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $fila[$campo]);
                if (! $fecha || $fecha->format('Y-m-d H:i:s') !== $fila[$campo]
                    || $fecha->getTimestamp() <= 0 || $fecha->getTimestamp() > now()->timestamp) {
                    $error("Fecha inválida o futura en $campo. Usa AAAA-MM-DD HH:MM:SS.");
                }
            }
            if ($custodia && ($fila['ingresado_en'] > $fila['salida_en'] || $fila['salida_en'] > $fila['recibida_en'])) {
                $error('El ingreso debe preceder a la salida y esta a la recepción.');
            }
            $posicion = $fila;
            unset($posicion['referencia'], $posicion['cantidad']);
            $firma = hash('sha256', json_encode($posicion, JSON_THROW_ON_ERROR));
            if (isset($firmas[$firma])) {
                $error('Contenido repetido con otra referencia. Concilia la cantidad en una sola línea.');
            }
            $firmas[$firma] = true;
            $filas[$ref] = $fila;
        }
        if (! $filas) {
            throw ValidationException::withMessages(['archivo' => 'El archivo no contiene posiciones de apertura.']);
        }

        return array_values($filas);
    }
}
