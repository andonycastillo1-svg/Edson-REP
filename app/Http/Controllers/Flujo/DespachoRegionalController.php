<?php

namespace App\Http\Controllers\Flujo;

use App\Http\Controllers\Controller;
use App\Models\AsignacionInventario;
use App\Models\Bodega;
use App\Models\DespachoRegional;
use App\Models\DespachoRegionalLinea;
use App\Models\EntregaInventario;
use App\Models\User;
use App\Services\AccesoInventarioOperativo;
use App\Services\BodegaAccessService;
use App\Services\EntregaSeguimiento;
use App\Services\NotificacionService;
use App\Sistema\Auditoria;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DespachoRegionalController extends Controller
{
    public function __construct(private AccesoInventarioOperativo $acceso, private Auditoria $auditoria) {}

    public function index(Request $request)
    {
        $usuario = $request->user();
        $despachos = $this->consulta($usuario)->with('region', 'destino', 'emisor')->withCount('lineas')
            ->orderByDesc('id')->paginate(20);
        $central = app(BodegaAccessService::class)->principal();
        $preparadas = collect();
        $bodegas = collect();
        if ($central && $this->acceso->tiene($usuario, 'despachos.crear')) {
            $regiones = $this->acceso->alcances($usuario, 'despachos.crear')->flatMap(fn ($alcance) => $alcance->regiones)->unique();
            $preparadas = EntregaInventario::where('modalidad', 'regional')->whereNull('recibida_en')
                ->whereHas('asignaciones', fn ($q) => $q->where('bodega_id', $central->id)
                    ->whereHas('colaborador', fn ($p) => $p->whereIn('region_id', $regiones)))
                ->whereDoesntHave('asignaciones.despachoLinea')->with('asignaciones.colaborador.region')
                ->oldest('created_at')->limit(200)->get();
            $destinos = $this->cuentasActivas()->flatMap(fn ($cuenta) => $this->acceso->alcances($cuenta, 'despachos.recibir')
                ->filter(fn ($alcance) => array_intersect($regiones->all(), $alcance->regiones))
                ->flatMap(fn ($alcance) => $alcance->bodegas))->unique();
            $bodegas = Bodega::activos()->whereKey($destinos->all())->orderBy('nombre')->get();
        }

        return view('flujo.despachos.index', compact('despachos', 'preparadas', 'bodegas'));
    }

    public function store(Request $request)
    {
        $usuario = $request->user();
        abort_unless($this->acceso->tiene($usuario, 'despachos.crear'), 403);
        $datos = $request->validate([
            'entregas' => ['required', 'array', 'min:1', 'max:50'], 'entregas.*' => ['required', 'uuid', 'distinct'],
            'bodega_destino_id' => ['required', 'integer', 'exists:bodegas,id'],
            'observaciones' => ['nullable', 'string', 'max:2000'],
        ]);
        $despacho = DB::transaction(function () use ($usuario, $datos) {
            $central = (int) app(BodegaAccessService::class)->principal()?->id;
            $destino = (int) $datos['bodega_destino_id'];
            $entregas = EntregaInventario::whereKey($datos['entregas'])->where('modalidad', 'regional')
                ->whereNull('recibida_en')->orderBy('id')->lockForUpdate()->get();
            $filas = AsignacionInventario::whereIn('grupo_asignacion', $entregas->modelKeys())
                ->with('colaborador')->orderBy('id')->lockForUpdate()->get();
            $regiones = $filas->pluck('colaborador.region_id')->unique();
            if ($filas->count() > 2500) {
                throw ValidationException::withMessages(['entregas' => 'Agrupa hasta 2,500 artículos por despacho.']);
            }
            if (!$central || $destino === $central || $entregas->count() !== count($datos['entregas'])
                || $regiones->count() !== 1 || !$regiones->sole() || $filas->pluck('grupo_asignacion')->unique()->count() !== $entregas->count()
                || $filas->contains(fn ($fila) => (int) $fila->bodega_id !== $central || $fila->estado !== 'Activa' || $fila->cantidad_asignada < 1)
                || DespachoRegionalLinea::whereIn('asignacion_id', $filas->modelKeys())->exists()) {
                throw ValidationException::withMessages(['entregas' => 'Selecciona entregas pendientes de una misma región desde central.']);
            }
            $region = (int) $regiones->sole();
            $alcance = $this->acceso->autorizar($usuario, 'despachos.crear', [$central], [$region], bloquear: true);
            app(\App\Services\VigenciaOperativa::class)->bodegas([$central, $destino], 'bodega_destino_id');
            $receptores = $this->receptores($destino, $region);
            if ($receptores->isEmpty()) {
                throw ValidationException::withMessages(['bodega_destino_id' => 'La bodega no tiene responsables con permiso para recibir despachos de esta región.']);
            }
            $despacho = DespachoRegional::create([
                'region_id' => $region, 'bodega_id' => $central, 'bodega_destino_id' => $destino,
                'enviado_por' => $usuario->id, 'enviado_en' => now(), 'observaciones' => $datos['observaciones'] ?? null,
            ]);
            $despacho->lineas()->createMany($filas->map(fn ($fila) => [
                'asignacion_id' => $fila->id, 'cantidad' => $fila->cantidad_asignada,
            ]));
            $this->acceso->registrar($alcance, 'despachos.crear', $despacho->id);
            $this->auditoria->registrar('despachos', 'enviar', $despacho->id, ['estado' => 'preparado'], [
                'estado' => 'enviado', 'region_id' => $region, 'entregas' => $entregas->modelKeys(), 'observaciones' => $despacho->observaciones,
            ]);
            DB::afterCommit(fn () => app(NotificacionService::class)->safeAction(fn ($servicio) =>
                $servicio->notificarDespacho($despacho, $usuario, $receptores, 'despacho_enviado')));

            return $despacho;
        }, 3);

        return redirect()->route('flujo.despachos.show', $despacho)->with('success', 'Despacho regional registrado.');
    }

    public function show(Request $request, int $despacho)
    {
        $fila = $this->consulta($request->user())->with('region', 'bodega', 'destino', 'emisor', 'receptor',
            'lineas.asignacion.producto', 'lineas.asignacion.colaborador')->findOrFail($despacho);
        $puedeRecibir = $this->acceso->buscar($request->user(), 'despachos.recibir', [(int) $fila->bodega_destino_id], [(int) $fila->region_id]) !== null;

        return view('flujo.despachos.show', compact('fila', 'puedeRecibir'));
    }

    public function recibir(Request $request, int $despacho, EntregaSeguimiento $entregas)
    {
        if ($request->filled('verificacion_json')) {
            $json = $request->validate(['verificacion_json' => ['required', 'json', 'max:4000000']])['verificacion_json'];
            $datosJson = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            $request->merge([
                'condiciones' => $datosJson['condiciones'] ?? null,
                'notas' => $datosJson['notas'] ?? null,
            ]);
        }
        $datos = $request->validate([
            'condiciones' => ['required', 'array', 'max:2500'],
            'condiciones.*' => ['required', Rule::in(array_keys(DespachoRegionalLinea::CONDICIONES))],
            'notas' => ['nullable', 'array', 'max:2500'], 'notas.*' => ['nullable', 'string', 'max:700'],
        ]);
        $usuario = $request->user();
        DB::transaction(function () use ($despacho, $usuario, $datos, $entregas) {
            $fila = $this->consulta($usuario)->lockForUpdate()->findOrFail($despacho);
            $alcance = $this->acceso->autorizar($usuario, 'despachos.recibir', [(int) $fila->bodega_destino_id], [(int) $fila->region_id], bloquear: true);
            $lineas = $fila->lineas()->with('asignacion')->orderBy('id')->lockForUpdate()->get();
            $pendientes = $lineas->where('condicion', '!=', 'recibido');
            if (array_diff(array_keys($datos['condiciones']), $pendientes->modelKeys()) || $pendientes->count() !== count($datos['condiciones'])) {
                throw ValidationException::withMessages(['condiciones' => 'El despacho cambió. Revisa las líneas pendientes.']);
            }
            $cambios = [];
            foreach ($pendientes as $linea) {
                $condicion = $datos['condiciones'][$linea->id];
                $nota = $datos['notas'][$linea->id] ?? null;
                if (($condicion !== 'recibido' || $linea->condicion !== null) && blank($nota)) {
                    throw ValidationException::withMessages(['notas.'.$linea->id => 'Describe la diferencia o su resolución.']);
                }
                if ($linea->condicion !== $condicion || $linea->observaciones !== $nota) {
                    $cambios[] = ['linea_id' => $linea->id, 'antes' => $linea->condicion, 'nuevo' => $condicion, 'nota' => $nota];
                    $linea->update(['condicion' => $condicion, 'observaciones' => $nota]);
                }
            }
            if ($cambios === []) {
                return;
            }
            $primera = $fila->recibido_en === null;
            if ($primera) {
                $fila->update(['recibido_por' => $usuario->id, 'recibido_en' => now()]);
            }
            foreach ($lineas->groupBy('asignacion.grupo_asignacion') as $grupo => $items) {
                if ($items->every(fn ($item) => $item->condicion === 'recibido')) {
                    $entrega = EntregaInventario::whereKey($grupo)->lockForUpdate()->firstOrFail();
                    if ($entrega->disponible_preparacion_en === null) {
                        $entrega->update(['responsable_entrega_id' => $usuario->id]);
                        $entregas->disponible($entrega, now());
                        DB::afterCommit(fn () => app(NotificacionService::class)->safeAction(fn ($servicio) =>
                            $servicio->notificarResponsableEntrega($entrega, $usuario, $usuario)));
                        $this->auditoria->registrar('asignaciones', 'preparacion_disponible', $grupo, null, ['despacho_id' => $fila->id, 'responsable' => $usuario->id]);
                    }
                }
            }
            $this->acceso->registrar($alcance, 'despachos.recibir', $despacho);
            $tipo = $lineas->contains(fn ($linea) => $linea->condicion !== 'recibido') ? 'despacho_diferencias' : 'despacho_recibido';
            $this->auditoria->registrar('despachos', $primera ? 'recibir' : 'conciliar', $despacho,
                ['estado' => $primera ? 'enviado' : 'con_diferencias'], ['estado' => $tipo, 'lineas' => $cambios]);
            DB::afterCommit(fn () => app(NotificacionService::class)->safeAction(fn ($servicio) =>
                $servicio->notificarDespacho($fila, $usuario, collect([$fila->emisor]), $tipo)));
        }, 3);

        return back()->with('success', 'Verificación regional registrada.');
    }

    private function consulta(User $usuario): Builder
    {
        $alcances = $this->acceso->alcances($usuario, 'despachos.consultar');
        abort_if($alcances->isEmpty(), 403);

        return DespachoRegional::where(function ($q) use ($alcances) {
            foreach ($alcances as $alcance) {
                $q->orWhere(fn ($rama) => $rama->whereIn('region_id', $alcance->regiones)
                    ->where(fn ($b) => $b->whereIn('bodega_id', $alcance->bodegas)->orWhereIn('bodega_destino_id', $alcance->bodegas)));
            }
        });
    }

    private function receptores(int $bodega, int $region): Collection
    {
        return $this->cuentasActivas()->filter(fn ($usuario) => $this->acceso->buscar($usuario, 'despachos.recibir', [$bodega], [$region]) !== null);
    }

    private function cuentasActivas(): Collection
    {
        return User::where('acceso_activo', true)->with('role.reglasSistema', 'reglasSistema')->get();
    }
}
