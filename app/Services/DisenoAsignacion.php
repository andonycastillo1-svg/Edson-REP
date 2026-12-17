<?php

namespace App\Services;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DisenoAsignacion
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

    public const OBLIGATORIOS = ['colaborador', 'productos', 'firmas'];

    public function catalogo(): array
    {
        $catalogo = [];
        foreach (self::ELEMENTOS as $tipo => [$nombre, $icono]) {
            $obligatorio = in_array($tipo, self::OBLIGATORIOS, true);
            $minimo = $obligatorio ? 85 : ($tipo === 'logo' ? 8 : 30);
            $maximo = $obligatorio ? 12 : 18;
            $bloque = [
                'tipo' => $tipo, 'fuente' => self::FUENTES[0],
                'tamano' => match ($tipo) {
                    'encabezado' => 13, 'empresa' => 11, 'condiciones' => 8, default => 9,
                },
                'ancho' => $tipo === 'logo' ? 10 : 100,
                'alineacion' => in_array($tipo, ['logo', 'empresa', 'encabezado'], true) ? 'center' : 'left',
                'separacion' => 6, 'relleno' => 2, 'borde' => 0, 'salto' => false,
                'texto' => $tipo === 'texto' ? 'Escribe aquí tu nota.' : null,
            ];
            $catalogo[$tipo] = compact('nombre', 'icono', 'minimo', 'maximo', 'bloque', 'obligatorio');
        }

        return $catalogo;
    }

    public function inicial(): array
    {
        $catalogo = $this->catalogo();
        unset($catalogo['texto']);

        return ['margen' => 30, 'bloques' => array_column($catalogo, 'bloque')];
    }

    public function validar(mixed $diseno, bool $publicar): array
    {
        $catalogo = $this->catalogo();
        $datos = Validator::make(['diseno' => $diseno], [
            'diseno' => ['required', 'array:margen,bloques'],
            'diseno.margen' => ['required', 'integer', 'between:18,60'],
            'diseno.bloques' => ['required', 'array', 'list', 'max:12'],
            'diseno.bloques.*' => ['required', 'array:tipo,fuente,tamano,ancho,alineacion,separacion,relleno,borde,salto,texto'],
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
        ], [
            'diseno.bloques.required' => 'Añade un bloque para continuar.',
            'diseno.bloques.max' => 'Puedes utilizar hasta 12 bloques.',
            'diseno.bloques.*.texto.not_regex' => 'Utiliza texto simple sin etiquetas HTML.',
        ])->validate()['diseno'];

        $tipos = [];
        foreach ($datos['bloques'] as $i => &$bloque) {
            $tipo = $bloque['tipo'];
            if ($tipo !== 'texto' && isset($tipos[$tipo])) {
                throw ValidationException::withMessages(['diseno' => 'Solo el texto libre se puede repetir.']);
            }
            $tipos[$tipo] = true;
            if ($bloque['ancho'] < $catalogo[$tipo]['minimo'] || $bloque['tamano'] > $catalogo[$tipo]['maximo']) {
                throw ValidationException::withMessages(['diseno' => 'Ajusta el ancho y la letra del bloque '.$catalogo[$tipo]['nombre'].'.']);
            }
            if ($tipo === 'texto' && blank($bloque['texto'])) {
                throw ValidationException::withMessages(['diseno' => 'Completa el texto libre o elimina ese bloque.']);
            }
            if ($bloque['texto'] !== null && !in_array($tipo, ['texto', 'encabezado', 'condiciones'], true)) {
                throw ValidationException::withMessages(['diseno' => 'No se pueden sustituir datos dinámicos por texto.']);
            }
            $bloque['salto'] = $i > 0 && (bool) $bloque['salto'];
            foreach (['ancho', 'tamano', 'borde', 'separacion', 'relleno'] as $campo) {
                $bloque[$campo] = (int) $bloque[$campo];
            }
        }
        unset($bloque);
        if ($publicar && array_diff(self::OBLIGATORIOS, array_keys($tipos))) {
            throw ValidationException::withMessages(['diseno' => 'Para publicar incluye colaborador, productos y firmas.']);
        }

        return ['margen' => (int) $datos['margen'], 'bloques' => $datos['bloques']];
    }
}
