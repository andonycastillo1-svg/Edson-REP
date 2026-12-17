<?php

namespace App\Services;

use App\Models\AsignacionInventarioArchivo;
use App\Models\AsignacionVehiculo;
use App\Sistema\IdentidadEmpresa;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class FormatosDocumento
{
    public const TIPOS = [
        'asignacion' => 'Formato de entrega de equipos y herramientas',
        'traslado' => 'Hoja de traslado',
        'devolucion' => 'Acta de devolución de artículos',
    ];

    public const CAMPOS = [
        'puesto' => 'Puesto', 'region' => 'Región', 'vida' => 'Vida útil', 'recepcion' => 'Fecha de recepción',
        'valor' => 'Valor histórico', 'observaciones' => 'Observaciones',
    ];

    public function campos(string $tipo): array
    {
        return array_intersect_key(self::CAMPOS, array_flip(match ($tipo) {
            'traslado' => ['recepcion', 'observaciones'],
            'devolucion' => ['puesto', 'region'],
            default => array_keys(self::CAMPOS),
        }));
    }

    public const TEXTOS = [
        'empresa' => 'Empresa', 'encabezado' => 'Encabezado', 'titulo' => 'Título', 'departamento' => 'Departamento',
        'introduccion' => 'Introducción', 'condiciones' => 'Condiciones de responsabilidad', 'aceptacion' => 'Aceptación',
        'firma_1' => 'Etiqueta de primera firma', 'firma_2' => 'Etiqueta de segunda firma', 'pie' => 'Pie de página',
    ];

    public function vigente(string $tipo): object
    {
        return DB::table('documento_formatos')->where('tipo', $tipo)->latest('id')->first()
            ?? (object) ['id' => null, 'configuracion' => null];
    }

    public function fusionar(string $tipo, ?string $configuracion, ?array $identidad = null): array
    {
        $base = $this->base($tipo, $identidad ?? app(IdentidadEmpresa::class)->datos());

        return ($configuracion ? json_decode($configuracion, true, flags: JSON_THROW_ON_ERROR) : []) + $base;
    }

    private function identidadActual(): string
    {
        return json_encode(['version' => 2] + app(IdentidadEmpresa::class)->datos(), JSON_THROW_ON_ERROR);
    }

    private function identidadEmitida(?string $json): array
    {
        $datos = $json === null
            ? require resource_path('documentos/historico/identidad.php')
            : json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        // Las primeras versiones guardaban la empresa, pero dependían del antiguo logo público.
        if (!isset($datos['version'])) {
            $datos['historica'] = true;
        }

        return $datos;
    }

    public function emitir(string $tipo, string $registro): array
    {
        $consulta = DB::table('documento_versiones_emitidas')->where(compact('tipo', 'registro'));
        $version = $consulta->first();
        if (!$version) {
            DB::table('documento_versiones_emitidas')->insertOrIgnore([
                'tipo' => $tipo, 'registro' => $registro, 'formato_id' => $this->vigente($tipo)->id, 'created_at' => now(),
                'identidad' => $this->identidadActual(),
            ]);
            $version = $consulta->first();
        }

        return $this->configuracionEmitida($tipo, $version);
    }

    public function emitido(string $tipo, string $registro): array
    {
        $version = DB::table('documento_versiones_emitidas')->where(compact('tipo', 'registro'))->first();
        if (!$version && $tipo === 'devolucion' && AsignacionInventarioArchivo::where('grupo_devolucion', $registro)
            ->where('tipo_documento', AsignacionInventarioArchivo::DEVOLUCION_GENERADA)->exists()) {
            // Las primeras devoluciones archivadas no tenían fila de versión.
            $version = (object) ['identidad' => null];
        }

        return $this->configuracionEmitida($tipo, $version);
    }

    public function fijarIdentidadVehiculo(string $tipo, string $registro): void
    {
        DB::table('documento_versiones_emitidas')->insertOrIgnore([
            'tipo' => $tipo, 'registro' => $registro,
            'identidad' => $this->identidadActual(), 'created_at' => now(),
        ]);
    }

    public function identidadVehiculo(string $tipo, string $registro): array
    {
        $version = DB::table('documento_versiones_emitidas')->where(compact('tipo', 'registro'))->first();
        $anterior = !$version && AsignacionVehiculo::whereKey($registro)
            ->when($tipo === 'vehiculo-devolucion', fn ($q) => $q->whereNotNull('fecha_fin'))->exists();
        $identidad = $version || $anterior
            ? $this->identidadEmitida($version->identidad ?? null)
            : app(IdentidadEmpresa::class)->datos();

        return [
            'empresa' => IdentidadEmpresa::nombreVisible($identidad),
            'logo' => $this->logo($identidad, vehiculo: true),
        ];
    }

    private function configuracionEmitida(string $tipo, ?object $version): array
    {
        $id = $version->formato_id ?? null;
        $identidad = $version ? $this->identidadEmitida($version->identidad) : app(IdentidadEmpresa::class)->datos();
        $configuracion = $id === null ? null : DB::table('documento_formatos')->where('id', $id)->value('configuracion');

        return $this->fusionar($tipo, $configuracion, $identidad) + [
            'predeterminado' => $id === null && empty($identidad['logo']) && empty($identidad['historica']),
        ];
    }

    private function logo(array $identidad, bool $vehiculo = false): ?string
    {
        $logo = IdentidadEmpresa::logoUri($identidad['logo'] ?? null);
        if ($logo !== null || ($vehiculo && !empty($identidad['historica']))) {
            return $logo;
        }
        $ruta = !empty($identidad['historica']) ? resource_path('documentos/historico/logo.png') : public_path('img/logo.png');

        return 'data:image/png;base64,'.base64_encode(file_get_contents($ruta));
    }

    public function preparar(string $tipo, array $datos): array
    {
        $identidad = app(IdentidadEmpresa::class)->datos();
        $base = $this->base($tipo, $identidad);
        $vigente = $this->vigente($tipo)->configuracion;
        $logo = $datos['logo'] ?? null;
        $config = collect(self::TEXTOS)->mapWithKeys(fn ($etiqueta, $campo) => [$campo => $datos[$campo] ?? ''])->all();
        $config['campos'] = $datos['campos'] ?? [];
        $config['distribucion'] = $datos['distribucion'];
        $config['ancho_logo'] = (int) $datos['ancho_logo'];
        if ($logo instanceof UploadedFile) {
            $config['logo_uri'] = 'data:'.$logo->getMimeType().';base64,'.base64_encode($logo->get());
        } elseif (empty($datos['restaurar_logo']) && $vigente) {
            $config += Arr::only(json_decode($vigente, true, flags: JSON_THROW_ON_ERROR), ['logo_uri']);
        }

        // Heredar los valores sin editar de la identidad que se fije al emitir cada hoja.
        foreach (['empresa', 'condiciones'] as $campo) {
            if (str_replace("\r\n", "\n", $config[$campo]) === $base[$campo]) {
                unset($config[$campo]);
            }
        }

        return $config;
    }

    private function base(string $tipo, array $identidad): array
    {
        $responsable = $identidad['responsable'] ?? $identidad['razon_social'] ?? $identidad['empresa'] ?? 'la empresa';
        $condiciones = <<<TEXTO
Por este acto me reconozco responsable ante {$responsable} de cualquier daño que le ocurra a la herramienta y/o equipo asignado, comprometiéndome a lo siguiente:
• Utilizar la herramienta y equipo única y exclusivamente para fines de los proyectos asignados.
• Notificar inicial e inmediatamente de manera verbal y por escrito vía correo electrónico, adjuntando imágenes según sea el caso, en el plazo de veinticuatro horas cualquier incidente, percance, robo o daño que sufra la herramienta y equipo a mi cargo, junto a denuncia del Ministerio Público cuando aplique.
• Asumir la responsabilidad civil derivada de negligencia, percance, robo o daño.
• Velar porque la herramienta, equipo y uniformes se mantengan en buenas condiciones de funcionamiento durante el tiempo que estén a mi cargo.
• Velar porque los mismos sean almacenados o guardados en lugares seguros mientras no estén siendo utilizados en tareas propias de la labor asignada.
• Permitir que la herramienta y equipo sean objeto de inspecciones, auditorías o revisiones por parte de mis superiores, sin previo aviso, para verificar su estado en cualquier momento.
TEXTO;
        return [
            'empresa' => IdentidadEmpresa::nombreVisible($identidad),
            'identidad' => Arr::only($identidad, ['razon_social', 'direccion', 'telefono', 'correo_corporativo', 'identificacion_tributaria', 'pais']),
            'moneda' => $identidad['moneda'] ?? 'GTQ',
            'encabezado' => '', 'titulo' => self::TIPOS[$tipo] ?? 'Documento personalizado', 'departamento' => '',
            'introduccion' => '', 'condiciones' => $tipo === 'asignacion' ? $condiciones : '',
            'aceptacion' => $tipo === 'asignacion' ? 'He leído y acepto las condiciones del uso de herramienta y equipo de la empresa.' : '',
            'firma_1' => $tipo === 'devolucion' ? 'Firma de quien registra' : 'Firma de quien entrega',
            'firma_2' => $tipo === 'traslado' ? 'Firma de recepción (destino)' : 'Firma del colaborador',
            'pie' => '', 'campos' => array_keys($this->campos($tipo)), 'ancho_logo' => 64, 'distribucion' => 'compacta',
            'logo_uri' => $this->logo($identidad),
        ];
    }
}
