<?php

namespace App\Services;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DisenoDocumento
{
    public const FUENTES = ['DejaVu Sans', 'DejaVu Serif', 'DejaVu Sans Mono'];

    public const ELEMENTOS = [
        'logo' => ['Logotipo', 'bodega'],
        'empresa' => ['Empresa', 'inicio'],
        'encabezado' => ['Encabezado', 'archivo'],
        'colaborador' => ['Colaborador', 'usuario'],
        'productos' => ['Productos', 'caja'],
        'condiciones' => ['Condiciones', 'lista'],
        'firmas' => ['Firmas', 'personas'],
        'texto' => ['Texto libre', 'capas'],
    ];

    public const PAPELES = [
        'letter' => ['Carta', 8.5, 11],
        'a4' => ['A4', 210 / 25.4, 297 / 25.4],
        'legal' => ['Oficio (Legal)', 8.5, 14],
    ];

    private const ADICIONALES = [
        'campo' => ['Campo dinámico', 'usuario'],
        'fecha' => ['Fecha', 'lista'],
        'imagen' => ['Imagen', 'archivo'],
        'tabla' => ['Tabla de texto', 'lista'],
    ];

    public function __construct(private DatosDocumento $datos) {}

    private function necesarios(string $documento): array
    {
        return match ($documento) {
            'asignacion', 'traslado', 'devolucion' => ['colaborador', 'productos', 'firmas'],
            default => [],
        };
    }

    public function catalogo(string $documento = 'asignacion'): array
    {
        $catalogo = [];
        $elementos = self::ELEMENTOS + self::ADICIONALES;
        if ($documento === 'traslado') {
            $elementos['colaborador'][0] = 'Datos del traslado';
        } elseif (!isset(FormatosDocumento::TIPOS[$documento])) {
            unset($elementos['colaborador'], $elementos['productos'], $elementos['condiciones']);
            $elementos['tabla_datos'] = ['Tabla dinámica', 'lista'];
        }
        foreach ($elementos as $tipo => [$nombre, $icono]) {
            $obligatorio = in_array($tipo, $this->necesarios($documento), true);
            $minimo = ($obligatorio || in_array($tipo, ['tabla', 'tabla_datos'], true)) ? 85 : ($tipo === 'logo' ? 8 : 30);
            $maximo = ($obligatorio || in_array($tipo, ['tabla', 'tabla_datos'], true)) ? 12 : 18;
            $bloque = [
                'tipo' => $tipo, 'fuente' => self::FUENTES[0],
                'tamano' => match ($tipo) {
                    'encabezado' => 13, 'empresa' => 11, 'condiciones' => 8, default => 9,
                },
                'ancho' => match ($tipo) { 'logo' => 10, 'imagen' => 45, default => 100 },
                'alineacion' => in_array($tipo, ['logo', 'empresa', 'encabezado'], true) ? 'center' : 'left',
                'separacion' => 6, 'relleno' => 2, 'borde' => 0, 'salto' => false,
                'texto' => match ($tipo) {
                    'texto' => 'Escribe aquí tu nota.', 'tabla' => "Concepto | Detalle\nEjemplo | Descripción", default => null,
                },
            ];
            if ($tipo === 'campo') {
                $bloque['campo'] = 'empresa';
            }
            if ($tipo === 'tabla_datos') {
                $bloque['columnas'] = [
                    ['campo' => 'empresa', 'formato' => 'original'], ['campo' => 'fecha_registro', 'formato' => 'fecha'],
                ];
            }
            if ($tipo === 'imagen') {
                $bloque['imagen'] = null;
            }
            $repetible = in_array($tipo, ['texto', 'campo', 'imagen', 'tabla', 'fecha', 'tabla_datos'], true);
            $catalogo[$tipo] = compact('nombre', 'icono', 'minimo', 'maximo', 'bloque', 'obligatorio', 'repetible');
        }

        return $catalogo;
    }

    public function inicial(string $documento = 'asignacion'): array
    {
        $catalogo = $this->catalogo($documento);
        $catalogo = array_intersect_key($catalogo, self::ELEMENTOS);
        unset($catalogo['texto']);

        return ['margen' => 30, 'bloques' => array_column($catalogo, 'bloque')];
    }

    public function validar(mixed $diseno, bool $publicar, string $documento = 'asignacion'): array
    {
        $catalogo = $this->catalogo($documento);
        $datos = Validator::make(['diseno' => $diseno], [
            'diseno' => ['required', 'array:margen,bloques'],
            'diseno.margen' => ['required', 'integer', 'between:18,60'],
            'diseno.bloques' => ['required', 'array', 'list', 'max:12'],
            'diseno.bloques.*' => ['required', 'array:tipo,fuente,tamano,ancho,alineacion,separacion,relleno,borde,salto,texto,campo,imagen,etiqueta,formato,ocultar_vacio,columnas,firmas'],
            'diseno.bloques.*.tipo' => ['required', 'string', Rule::in(array_keys($catalogo))],
            'diseno.bloques.*.fuente' => ['required', 'string', Rule::in(self::FUENTES)],
            'diseno.bloques.*.tamano' => ['required', 'integer', 'between:8,18'],
            'diseno.bloques.*.ancho' => ['required', 'integer', 'between:8,100'],
            'diseno.bloques.*.alineacion' => ['required', 'string', Rule::in(['left', 'center', 'right'])],
            'diseno.bloques.*.separacion' => ['required', 'integer', 'between:0,32'],
            'diseno.bloques.*.relleno' => ['required', 'integer', 'between:0,10'],
            'diseno.bloques.*.borde' => ['required', 'integer', 'between:0,3'],
            'diseno.bloques.*.salto' => ['required', 'boolean'],
            'diseno.bloques.*.texto' => ['present', 'nullable', 'string', 'max:1500', 'not_regex:/[<>\x00-\x08\x0B\x0C\x0E-\x1F]/u'],
            'diseno.bloques.*.campo' => ['sometimes', 'required', 'string', Rule::in(array_keys($this->datos->campos($documento)))],
            'diseno.bloques.*.etiqueta' => self::etiqueta(),
            'diseno.bloques.*.formato' => ['sometimes', 'required', Rule::in(array_keys(DatosDocumento::FORMATOS))],
            'diseno.bloques.*.ocultar_vacio' => ['sometimes', 'boolean'],
            'diseno.bloques.*.columnas' => ['sometimes', 'required', 'array', 'list', 'max:8'],
            'diseno.bloques.*.columnas.*' => ['required', 'array:campo,etiqueta,formato'],
            'diseno.bloques.*.columnas.*.campo' => ['required', 'string', Rule::in(array_keys($this->datos->columnas($documento)))],
            'diseno.bloques.*.columnas.*.etiqueta' => self::etiqueta(),
            'diseno.bloques.*.columnas.*.formato' => ['required', Rule::in(array_keys(DatosDocumento::FORMATOS))],
            'diseno.bloques.*.firmas' => ['sometimes', 'required', 'array:campos,distribucion,altura,espacio,titulos'],
            'diseno.bloques.*.firmas.campos' => ['required_with:diseno.bloques.*.firmas', 'array', 'list', 'max:5'],
            'diseno.bloques.*.firmas.campos.*' => ['required', Rule::in(array_keys(DatosDocumento::FIRMA_CAMPOS))],
            'diseno.bloques.*.firmas.distribucion' => ['required_with:diseno.bloques.*.firmas', Rule::in(['columnas', 'filas'])],
            'diseno.bloques.*.firmas.altura' => ['required_with:diseno.bloques.*.firmas', 'integer', 'between:8,54'],
            'diseno.bloques.*.firmas.espacio' => ['required_with:diseno.bloques.*.firmas', 'integer', 'between:0,16'],
            'diseno.bloques.*.firmas.titulos' => ['required_with:diseno.bloques.*.firmas', 'array', 'list', 'size:2'],
            'diseno.bloques.*.firmas.titulos.*' => self::etiqueta(),
            'diseno.bloques.*.imagen' => ['sometimes', 'nullable', 'string', 'max:275000'],
        ], [
            'diseno.bloques.required' => 'Añade un bloque para continuar.',
            'diseno.bloques.max' => 'Puedes utilizar hasta 12 bloques.',
            'diseno.bloques.*.texto.not_regex' => 'Utiliza texto simple sin etiquetas HTML.',
        ])->validate()['diseno'];

        $tipos = [];
        $imagenes = 0;
        foreach ($datos['bloques'] as $i => &$bloque) {
            $tipo = $bloque['tipo'];
            if (!$catalogo[$tipo]['repetible'] && isset($tipos[$tipo])) {
                throw ValidationException::withMessages(['diseno' => 'Ese bloque solo puede aparecer una vez.']);
            }
            $tipos[$tipo] = true;
            if ($bloque['ancho'] < $catalogo[$tipo]['minimo'] || $bloque['tamano'] > $catalogo[$tipo]['maximo']) {
                throw ValidationException::withMessages(['diseno' => 'Ajusta el ancho y la letra del bloque '.$catalogo[$tipo]['nombre'].'.']);
            }
            if ($tipo === 'texto' && blank($bloque['texto'])) {
                throw ValidationException::withMessages(['diseno' => 'Completa el texto libre o elimina ese bloque.']);
            }
            if ($bloque['texto'] !== null && !in_array($tipo, ['texto', 'encabezado', 'condiciones', 'tabla'], true)) {
                throw ValidationException::withMessages(['diseno' => 'No se pueden sustituir datos dinámicos por texto.']);
            }
            if (($tipo === 'campo') !== isset($bloque['campo'])) {
                throw ValidationException::withMessages(['diseno' => 'Selecciona un campo autorizado para cada bloque dinámico.']);
            }
            if ($tipo === 'tabla') {
                $tabla = self::tabla($bloque['texto']);
                $columnas = count($tabla[0] ?? []);
                if ($columnas < 2 || $columnas > 5 || count($tabla) < 2 || count($tabla) > 26
                    || collect($tabla)->contains(fn ($fila) => count($fila) !== $columnas || max(array_map('mb_strlen', $fila)) > 120)) {
                    throw ValidationException::withMessages(['diseno' => 'La tabla admite de 2 a 5 columnas y hasta 25 filas de datos. Usa el mismo número de columnas por fila y separa las celdas con |.']);
                }
            }
            if ($tipo === 'imagen') {
                if (++$imagenes > 2 || (($publicar || filled($bloque['imagen'] ?? null)) && !self::imagenValida($bloque['imagen'] ?? null))) {
                    throw ValidationException::withMessages(['diseno' => 'Incluye hasta dos imágenes PNG o JPEG válidas.']);
                }
            } elseif (array_key_exists('imagen', $bloque)) {
                throw ValidationException::withMessages(['diseno' => 'Las imágenes deben estar en un bloque de imagen.']);
            }
            $this->validarPresentacion($bloque, $documento);
            $bloque['salto'] = $i > 0 && (bool) $bloque['salto'];
            foreach (['ancho', 'tamano', 'borde', 'separacion', 'relleno'] as $campo) {
                $bloque[$campo] = (int) $bloque[$campo];
            }
        }
        unset($bloque);
        if ($publicar && array_diff($this->necesarios($documento), array_keys($tipos))) {
            throw ValidationException::withMessages(['diseno' => 'Para publicar incluye datos del registro, productos y firmas.']);
        }

        return ['margen' => (int) $datos['margen'], 'bloques' => $datos['bloques']];
    }

    private static function etiqueta(): array
    {
        return ['sometimes', 'nullable', 'string', 'max:65', 'not_regex:/[<>\p{C}]/u'];
    }

    private function validarPresentacion(array &$bloque, string $documento): void
    {
        $tipo = $bloque['tipo'];
        if (array_intersect(['etiqueta', 'formato', 'ocultar_vacio'], array_keys($bloque))) {
            if (!in_array($tipo, ['campo', 'fecha'], true)) {
                throw ValidationException::withMessages(['diseno' => 'La etiqueta, el formato y la visibilidad se aplican a los campos dinámicos.']);
            }
            $clase = $tipo === 'fecha' ? 'fecha' : $this->datos->campos($documento)[$bloque['campo']][1];
            $this->validarFormato($clase, $bloque['formato'] ?? 'original');
            if (array_key_exists('ocultar_vacio', $bloque)) {
                $bloque['ocultar_vacio'] = (bool) $bloque['ocultar_vacio'];
            }
        }
        if ($tipo === 'tabla_datos' || isset($bloque['columnas'])) {
            if (!in_array($tipo, ['productos', 'tabla_datos'], true)) {
                throw ValidationException::withMessages(['diseno' => 'Solo las tablas dinámicas admiten columnas.']);
            }
            $columnas = $bloque['columnas'] ?? [];
            $campos = array_column($columnas, 'campo');
            $necesarios = $tipo !== 'productos' ? [] : ['Código', 'Producto', 'Cantidad'];
            if ($tipo === 'productos' && $documento === 'devolucion') {
                $necesarios[] = 'Condición';
            }
            if (!$columnas || count($campos) !== count(array_unique($campos)) || array_diff($necesarios, $campos)) {
                throw ValidationException::withMessages(['diseno' => 'Elige columnas únicas y conserva los datos obligatorios de la tabla.']);
            }
            $catalogo = $this->datos->columnas($documento);
            foreach ($columnas as $columna) {
                $this->validarFormato($catalogo[$columna['campo']][1], $columna['formato']);
            }
        }
        if (isset($bloque['firmas'])) {
            $campos = $bloque['firmas']['campos'];
            if ($tipo !== 'firmas' || !in_array('firma', $campos, true) || count($campos) !== count(array_unique($campos))) {
                throw ValidationException::withMessages(['diseno' => 'Cada cuadro debe incluir la firma y puede mostrar cada campo una vez.']);
            }
            $bloque['firmas']['altura'] = (int) $bloque['firmas']['altura'];
            $bloque['firmas']['espacio'] = (int) $bloque['firmas']['espacio'];
        }
    }

    private function validarFormato(string $clase, string $formato): void
    {
        if (!in_array($formato, DatosDocumento::opcionesFormato($clase), true)) {
            throw ValidationException::withMessages(['diseno' => 'El formato elegido no es compatible con el tipo de dato.']);
        }
    }

    public static function tabla(?string $texto): array
    {
        return array_map(fn ($linea) => array_map('trim', explode('|', $linea)), preg_split('/\R/u', trim($texto ?? ''), -1, PREG_SPLIT_NO_EMPTY));
    }

    private static function imagenValida(?string $uri): bool
    {
        if (!$uri || !preg_match('#\Adata:image/(png|jpeg);base64,#', $uri, $tipo)) {
            return false;
        }
        $datos = base64_decode(substr($uri, strlen($tipo[0])), true);
        $info = $datos !== false ? @getimagesizefromstring($datos) : false;

        return $info && $info['mime'] === 'image/'.$tipo[1] && $info[0] <= 800 && $info[1] <= 800
            && @imagecreatefromstring($datos) !== false;
    }
}
