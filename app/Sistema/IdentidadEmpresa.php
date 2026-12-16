<?php

namespace App\Sistema;

use App\Services\BodegaAccessService;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class IdentidadEmpresa
{
    public const NOMBRE = 'Edson-REP';

    public const CAMPOS = [
        'nombre' => 'Nombre del sistema',
        'empresa' => 'Nombre comercial',
        'razon_social' => 'Razón social',
        'direccion' => 'Dirección',
        'telefono' => 'Teléfono',
        'correo_corporativo' => 'Correo corporativo',
        'identificacion_tributaria' => 'Identificación tributaria',
        'pais' => 'País',
        'moneda' => 'Moneda',
        'zona_horaria' => 'Zona horaria',
    ];

    public function __construct(private Ajustes $ajustes) {}

    public static function reglas(): array
    {
        return [
            'nombre' => ['nullable', 'string', 'max:100'],
            'empresa' => ['nullable', 'string', 'max:100'],
            'razon_social' => ['nullable', 'string', 'max:160'],
            'direccion' => ['nullable', 'string', 'max:240'],
            'telefono' => ['nullable', 'string', 'max:40'],
            'correo_corporativo' => ['nullable', 'email', 'max:160'],
            'identificacion_tributaria' => ['nullable', 'string', 'max:60'],
            'pais' => ['nullable', 'string', 'max:80'],
            'moneda' => ['nullable', 'regex:/^[A-Z]{3}$/'],
            'zona_horaria' => ['nullable', 'timezone:all'],
            'logo' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048', 'dimensions:max_width=2400,max_height=2400'],
            'quitar_logo' => ['nullable', 'boolean'],
        ];
    }

    public function datos(): array
    {
        $datos = array_filter(Arr::only($this->ajustes->general(), [
            ...array_keys(self::CAMPOS), 'logo',
        ]), fn ($valor) => filled($valor));

        $nombre = config('app.name');

        return $datos + [
            'empresa' => config('app.empresa') ?: null,
            'nombre' => $nombre && $nombre !== 'Laravel' ? $nombre : self::NOMBRE,
            'moneda' => 'GTQ',
            'zona_horaria' => config('app.timezone'),
        ];
    }

    public function valor(string $campo): ?string
    {
        return $this->datos()[$campo] ?? null;
    }

    public function marca(): string
    {
        return self::nombreVisible($this->datos());
    }

    public static function nombreVisible(array $datos): string
    {
        return $datos['empresa'] ?? $datos['razon_social'] ?? $datos['nombre'] ?? self::NOMBRE;
    }

    public function simboloMoneda(): string
    {
        return self::simbolo($this->valor('moneda'));
    }

    public static function simbolo(?string $moneda): string
    {
        return $moneda === null || $moneda === 'GTQ' ? 'Q' : $moneda;
    }

    public function fecha(string $fecha): Carbon
    {
        return Carbon::parse($fecha, config('app.timezone'))->setTimezone($this->valor('zona_horaria'));
    }

    public function validarCambioMoneda(array $actual, array $nuevo): void
    {
        if (($actual['moneda'] ?? 'GTQ') !== ($nuevo['moneda'] ?? 'GTQ') &&
            app(BodegaAccessService::class)->tieneHistorialOperativo()) {
            throw ValidationException::withMessages([
                'moneda' => 'La moneda se puede definir antes de registrar operaciones. Los importes históricos deben conservar su moneda.',
            ]);
        }
    }

    public function logoWeb(bool $configurable = true): string
    {
        return $configurable && self::discoLogo($this->valor('logo')) ? route('sistema.logo') : asset('img/logo.png?v=2');
    }

    private static function discoLogo(?string $ruta): ?FilesystemAdapter
    {
        if (!$ruta || !str_starts_with($ruta, 'sistema-identidad/')) {
            return null;
        }
        foreach (['documentos', 'public'] as $nombre) {
            $disco = Storage::disk($nombre);
            if ($disco->exists($ruta)) {
                return $disco;
            }
        }

        return null;
    }

    public static function logoUri(?string $ruta): ?string
    {
        $disco = self::discoLogo($ruta);
        if (!$disco) {
            return null;
        }

        return 'data:'.$disco->mimeType($ruta).';base64,'.base64_encode($disco->get($ruta));
    }
}
