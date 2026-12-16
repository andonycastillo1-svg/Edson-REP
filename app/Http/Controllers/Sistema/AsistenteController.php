<?php

namespace App\Http\Controllers\Sistema;

use App\Http\Controllers\Controller;
use App\Models\Bodega;
use App\Models\Consolidado;
use App\Models\Inspeccion;
use App\Models\Region;
use App\Services\BodegaAccessService;
use App\Services\DocumentoPrivado;
use App\Services\FlujoAcceso;
use App\Sistema\Ajustes;
use App\Sistema\IdentidadEmpresa;
use App\Sistema\Seguridad;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AsistenteController extends Controller
{
    public const PASOS = [1 => 'Empresa', 'Organización', 'Usuarios', 'Parámetros', 'Finalización'];

    public const PARAMETROS = [
        'stock_minimo' => ['Existencias mínimas', 1, 1000000, 5],
        'vida_util' => ['Vida útil inicial de nuevos productos (meses)', 1, 1200, 12],
        'foto_limite' => ['Importe a partir del cual se requieren fotografías', 0, 99999999, 200],
        'aviso_proveedor_dias' => ['Aviso previo a recepción del proveedor (días)', 1, 90, 3],
        'preparacion_horas' => ['Plazo de preparación (horas)', 1, 720, 24],
        'plazo_hoja_horas' => ['Plazo de hoja firmada (horas)', 1, 720, 24],
    ];

    public function __construct(private Ajustes $ajustes) {}

    public function disponible(): bool
    {
        $estado = $this->ajustes->leer('asistente_inicial', []);
        $general = $this->ajustes->general();
        $identidadCompleta = collect(['empresa', 'razon_social', 'pais', 'moneda', 'zona_horaria'])
            ->every(fn ($campo) => filled($general[$campo] ?? null));

        return empty($estado['finalizado']) && ($estado !== [] || !$identidadCompleta)
            && !app(BodegaAccessService::class)->tieneHistorialOperativo() && !Inspeccion::exists() && !Consolidado::exists();
    }

    public function solicitarEmpresa(): bool
    {
        $general = $this->ajustes->general();

        return blank($general['empresa'] ?? null) && blank($general['razon_social'] ?? null)
            && blank($general['logo'] ?? null) && $this->disponible();
    }

    private function estado(): array
    {
        abort_unless($this->disponible(), 404);

        return $this->ajustes->leer('asistente_inicial', []);
    }

    public function index(Request $request, FlujoAcceso $flujo)
    {
        $estado = $this->estado();
        $maximo = $estado['paso'] ?? 1;
        $paso = $request->integer('paso', $maximo);
        abort_unless(isset(self::PASOS[$paso]) && $paso <= $maximo, 404);
        $general = $this->ajustes->general();
        $bodega = app(BodegaAccessService::class)->principal();
        $regiones = Region::where('activa', true)->orderBy('nombre')->limit(10)->pluck('nombre');
        $responsables = $paso === 3 ? $flujo->responsablesCentral() : collect();

        return view('sistema.asistente', compact('paso', 'maximo', 'general', 'estado', 'bodega', 'regiones', 'responsables'));
    }

    public function guardar(Request $request, int $paso, Seguridad $seguridad, IdentidadEmpresa $identidad, FlujoAcceso $flujo)
    {
        $logo = null;
        try {
            DB::transaction(function () use ($request, $paso, $seguridad, $identidad, $flujo, &$logo) {
                $seguridad->bloquear();
                $this->ajustes->refrescar('asistente_inicial');
                $this->ajustes->refrescar('general');
                $estado = $this->estado();
                abort_unless(isset(self::PASOS[$paso]) && $paso <= ($estado['paso'] ?? 1), 404);
                $general = $this->ajustes->general();
                $cambios = [];
                if ($paso === 1) {
                    $reglas = IdentidadEmpresa::reglas();
                    foreach (['empresa', 'razon_social', 'pais', 'moneda', 'zona_horaria'] as $campo) {
                        $reglas[$campo][0] = 'required';
                    }
                    $datos = $request->validate(Arr::except($reglas, ['quitar_logo']));
                    $cambios = Arr::except($datos, ['logo']);
                    $identidad->validarCambioMoneda($general, array_replace($general, $cambios));
                    if ($request->hasFile('logo')) {
                        $cambios['logo'] = $logo = DocumentoPrivado::guardar($request->file('logo'), 'sistema-identidad');
                    }
                } elseif ($paso === 2) {
                    $datos = $request->validate([
                        'region' => ['nullable', 'string', 'max:120'],
                        'bodega' => ['nullable', 'string', 'max:100'],
                        'ubicacion' => ['nullable', 'string', 'max:150'],
                    ]);
                    if (!empty($datos['region'])) {
                        $region = Region::firstOrCreate(['nombre' => $datos['region']]);
                        if (!Region::whereKey($region->id)->where('activa', true)->exists()) {
                            throw ValidationException::withMessages(['region' => 'Reactiva esa región desde Catálogos antes de usarla.']);
                        }
                    }
                    if (!empty($datos['bodega']) && !app(BodegaAccessService::class)->principal()) {
                        $bodega = Bodega::firstOrCreate(['nombre' => $datos['bodega']], [
                            'tipo' => 'Principal', 'ubicacion' => $datos['ubicacion'] ?? 'Central',
                        ]);
                        if (!$bodega->fresh()->activo || $bodega->tipo !== 'Principal') {
                            throw ValidationException::withMessages(['bodega' => 'Selecciona un nombre distinto o configura la bodega principal en Inventario y operaciones.']);
                        }
                        $cambios['bodega_principal'] = $bodega->id;
                    }
                    if (!Region::where('activa', true)->exists() || (!isset($cambios['bodega_principal']) && !app(BodegaAccessService::class)->principal())) {
                        throw ValidationException::withMessages(['region' => 'Registra una región activa y una bodega principal.']);
                    }
                } elseif ($paso === 3) {
                    $datos = $request->validate(['responsable_central_id' => ['nullable', 'integer']]);
                    $id = $datos['responsable_central_id'] ?? null;
                    if ($id !== null && !$flujo->responsablesCentral()->contains('id', (int) $id)) {
                        throw ValidationException::withMessages(['responsable_central_id' => 'Selecciona una cuenta autorizada para compras y consolidados.']);
                    }
                    $cambios = $datos;
                } elseif ($paso === 4) {
                    $reglas = Arr::where(ConfiguracionController::reglasOperativas(), fn ($regla, $campo) =>
                        array_key_exists($campo, self::PARAMETROS) || str_starts_with($campo, 'referencia_economica'));
                    $cambios = $request->validate($reglas);
                    if (isset($cambios['referencia_economica'])) {
                        $cambios['referencia_economica'] = ConfiguracionController::validarReferenciaEconomica($cambios['referencia_economica']);
                    }
                }

                if ($cambios !== []) {
                    $this->ajustes->guardar('general', array_replace($general, $cambios), 'configuracion_inicial');
                }
                $estado['paso'] = min(5, max($paso + 1, $estado['paso'] ?? 1));
                if ($paso === 5) {
                    if (!Region::where('activa', true)->exists() || !app(BodegaAccessService::class)->principal() ||
                        !collect(['empresa', 'razon_social', 'pais', 'moneda', 'zona_horaria'])->every(fn ($campo) => filled($general[$campo] ?? null))) {
                        throw ValidationException::withMessages(['empresa' => 'Revisa la identidad empresarial y la organización antes de finalizar.']);
                    }
                    $estado['finalizado'] = true;
                }
                $this->ajustes->guardar('asistente_inicial', $estado, 'configuracion_inicial');
            });
        } catch (\Throwable $e) {
            if ($logo !== null) {
                DocumentoPrivado::descartar($logo);
            }
            throw $e;
        }

        return $paso === 5
            ? redirect()->route('sistema.configuracion')->with('ok', 'Configuración inicial completada.')
            : redirect()->route('sistema.asistente', ['paso' => $paso + 1])->with('ok', 'Avance guardado.');
    }
}
