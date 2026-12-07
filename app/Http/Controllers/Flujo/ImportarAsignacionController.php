<?php

namespace App\Http\Controllers\Flujo;

use App\Http\Controllers\Controller;
use App\Models\Bodega;
use App\Models\AsignacionInventario;
use App\Services\ConciliarImportacionAsignaciones;
use App\Models\Colaborador;
use App\Models\ImportacionAsignacion;
use App\Models\Producto;
use App\Services\ExcelAsignaciones;
use App\Services\AccesoInventarioOperativo;
use App\Services\BodegaAccessService;
use App\Services\AlcanceInventario;
use App\Services\HojaAsignacion;
use ZipArchive;
use App\Services\RegistrarAsignaciones;
use App\Services\RequerimientosAsignacion;
use App\Sistema\Ajustes;
use App\Sistema\Auditoria;
use App\Sistema\ValoresCampos;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ImportarAsignacionController extends Controller
{
    public function __construct(private AccesoInventarioOperativo $acceso, private BodegaAccessService $bodegas, private ExcelAsignaciones $excel) {}

    public function index(Request $request, RequerimientosAsignacion $requerimientos)
    {
        $bodega = $this->bodega($request);
        $importaciones = ImportacionAsignacion::where('user_id', $request->user()->id)->where('bodega_id', $bodega->id)
            ->whereNotNull('confirmada_en')->latest('confirmada_en')->paginate(15);
        $importaciones->setCollection($importaciones->getCollection()->filter(fn ($lote) =>
            $this->acceso->buscar($request->user(), 'flujo.importar', [(int) $bodega->id], $this->regiones($lote->filas)) !== null)->values());

        $consolidadosOrigen = $requerimientos->conPendientes($request->user(), 'flujo.importar')->with('corte:id,nombre', 'coordinador:id,name')->latest('id')->get(['id', 'nombre', 'corte_id', 'coordinador_id']);

        return view('flujo.importar', compact('bodega', 'importaciones', 'consolidadosOrigen'));
    }

    public function plantilla(Request $request)
    {
        $this->bodega($request);

        return response()->streamDownload(fn () => $this->excel->plantilla()->save('php://output'),
            'plantilla-asignaciones.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    public function pendientes(Request $request, RequerimientosAsignacion $requerimientos)
    {
        $this->bodega($request);
        $datos = $request->validate([
            'consolidado_id' => ['required_without:corte_id', 'prohibits:corte_id', 'nullable', 'integer'],
            'corte_id' => ['required_without:consolidado_id', 'nullable', 'integer'],
            'parte' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
        ]);
        $usuario = $request->user();
        $parte = $datos['parte'] ?? 1;
        if (!empty($datos['corte_id'])) {
            $origenes = $requerimientos->conPendientes($usuario, 'flujo.importar')->where('corte_id', $datos['corte_id'])
                ->orderBy('id')->get();
            $pendientes = $origenes->flatMap(fn ($origen) => $requerimientos->pendientes($origen, usuario: $usuario, permiso: 'flujo.importar')
                ->each(fn ($detalle) => $detalle->participante->setRelation('consolidado', $origen)));
            $pendientes = $this->partePendiente($pendientes, (int) $parte);
            $consolidado = null;
            $nombre = 'corte-'.$datos['corte_id'];
        } else {
            $consolidado = $requerimientos->verificar($usuario, $datos['consolidado_id'], permiso: 'flujo.importar');
            $pendientes = $requerimientos->pendientes($consolidado, usuario: $usuario, permiso: 'flujo.importar')->values()->forPage($parte, 500);
            $nombre = (string) $consolidado->id;
        }
        if ($pendientes->isEmpty()) {
            throw ValidationException::withMessages(['consolidado_id' => 'Esta selección no tiene entregas pendientes en la parte elegida.']);
        }

        return response()->streamDownload(fn () => $this->excel->plantilla($consolidado, $pendientes, porCorte: $consolidado === null)->save('php://output'),
            'entregas-pendientes-'.$nombre.'-'.$parte.'.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Cache-Control' => 'private, no-store']);
    }

    private function partePendiente(\Illuminate\Support\Collection $pendientes, int $parte): \Illuminate\Support\Collection
    {
        $restante = RegistrarAsignaciones::MAX_UNIDADES;
        $omitir = ($parte - 1) * $restante;
        $filas = collect();
        foreach ($pendientes as $fila) {
            $cantidad = $fila->cantidad - $fila->asignaciones_count;
            if ($omitir >= $cantidad) {
                $omitir -= $cantidad;
                continue;
            }

            $tomadas = min($cantidad - $omitir, $restante);
            $filas->push((clone $fila)->forceFill([
                'cantidad_en_archivo' => $tomadas,
                'asignadas_antes_de_tramo' => $fila->asignaciones_count + $omitir,
            ]));
            $omitir = 0;
            $restante -= $tomadas;
            if ($restante === 0) {
                break;
            }
        }

        return $filas;
    }

    private function personas(array $filas): \Illuminate\Support\Collection
    {
        return Colaborador::whereKey(array_values(array_unique(array_column($filas, 'colaborador_codigo'))))->pluck('nombre', 'codigo');
    }

    private function origenesPorFila(\App\Models\User $usuario, array $filas, RequerimientosAsignacion $requerimientos, bool $bloquear = false): \Illuminate\Support\Collection
    {
        return collect($filas)->pluck('consolidado_id')->filter()->unique()->sort()->mapWithKeys(fn ($id) =>
            [$id => $requerimientos->verificar($usuario, (int) $id, bloquear: $bloquear, permiso: 'flujo.importar')]);
    }

    public function previsualizar(Request $request, RequerimientosAsignacion $requerimientos)
    {
        $bodega = $this->bodega($request);
        $datos = $request->validate(['excel' => ['required', 'file', 'mimes:xlsx', 'max:4096'], 'consolidado_id' => ['nullable', 'integer']]);
        $archivo = $datos['excel'];
        [$filas, $errores, $origen, $porCorte] = $this->excel->leer($archivo->getRealPath());
        $alcance = $this->autorizarFilas($request->user(), $bodega, $filas);
        if (isset($datos['consolidado_id']) && ($porCorte || ($origen && $origen !== (int) $datos['consolidado_id']))) {
            throw ValidationException::withMessages(['consolidado_id' => 'El archivo descargado corresponde a otro consolidado.']);
        }
        $id = $origen ?? $datos['consolidado_id'] ?? null;
        $consolidado = $id ? $requerimientos->verificar($request->user(), (int) $id, permiso: 'flujo.importar') : null;
        $origenes = $porCorte && $errores === [] ? $this->origenesPorFila($request->user(), $filas, $requerimientos) : null;
        [$filas, $errores] = $this->excel->validar($filas, $bodega, $request->user(), $errores, $consolidado, $origenes);
        if ($errores !== []) {
            $personas = $this->personas($filas);
            return response()->view('flujo.importacion', compact('filas', 'errores', 'bodega', 'consolidado', 'personas'), 422);
        }

        $importacion = ImportacionAsignacion::create([
            'id' => (string) Str::uuid(), 'user_id' => $request->user()->id, 'bodega_id' => $bodega->id, 'filas' => $filas,
            'consolidado_id' => $consolidado?->id,
        ]);

        $this->acceso->registrar($alcance, 'flujo.importar', $importacion->id);

        return redirect()->route('flujo.importar.show', $importacion);
    }

    public function show(Request $request, string $importacion, RequerimientosAsignacion $requerimientos)
    {
        $bodega = $this->bodega($request);
        $importacion = ImportacionAsignacion::with('consolidado')->where('user_id', $request->user()->id)->findOrFail($importacion);
        abort_unless((int) $importacion->bodega_id === (int) $bodega->id, 403);
        $filas = $importacion->filas;
        $alcance = $this->autorizarFilas($request->user(), $bodega, $filas);
        $this->acceso->registrar($alcance, 'flujo.importar', $importacion->id);

        $haySinOrigen = $importacion->confirmada_en && AsignacionInventario::whereNull('requerimiento_id')
            ->whereIn('grupo_asignacion', collect($importacion->entregas)->pluck('grupo'))->exists();
        $consolidadosConciliacion = $haySinOrigen ? $requerimientos->disponibles($request->user(), 'flujo.importar')
            ->when($importacion->consolidado_id, fn ($q, $id) => $q->whereKey($id))->latest('id')->get(['id', 'nombre']) : collect();

        $personas = $this->personas($filas);

        return view('flujo.importacion', compact('importacion', 'filas', 'bodega', 'consolidadosConciliacion', 'personas'));
    }

    public function conciliar(Request $request, string $importacion, ConciliarImportacionAsignaciones $conciliacion)
    {
        $bodega = $this->bodega($request);
        $datos = $request->validate([
            'consolidado_id' => ['required', 'integer'],
            'evidencia' => ['required', 'string', 'min:10', 'max:2000'],
        ]);
        $cantidad = $conciliacion->conciliar($request->user(), $bodega, $importacion, $datos['consolidado_id'], $datos['evidencia']);

        return redirect()->route('flujo.importar.show', $importacion)
            ->with('success', $cantidad ? "Se vincularon {$cantidad} unidades registradas. Se conserva el saldo de inventario." : 'El lote ya está conciliado.');

    }

    public function confirmar(Request $request, string $importacion, RegistrarAsignaciones $registro, ValoresCampos $campos, RequerimientosAsignacion $requerimientos)
    {
        $bodega = $this->bodega($request);
        $usuario = $request->user();
        $modalidad = $request->validate(['modalidad' => ['nullable', 'in:directa,regional']])['modalidad'] ?? 'directa';
        try {
            DB::transaction(function () use ($usuario, $bodega, $importacion, $registro, $campos, $requerimientos, $modalidad) {
                $lote = ImportacionAsignacion::where('user_id', $usuario->id)->whereKey($importacion)->lockForUpdate()->firstOrFail();
                DB::table('sistema_ajustes')->where('clave', 'general')->lockForUpdate()->first();
                app(Ajustes::class)->refrescar('general');
                if ((int) $lote->bodega_id !== (int) $bodega->id || $this->bodegas->principal()?->id !== $bodega->id) {
                    throw ValidationException::withMessages(['excel' => 'La bodega central cambió. Genera una nueva vista previa.']);
                }
                $filas = collect($lote->filas);
                $alcance = $this->autorizarFilas($usuario, $bodega, $lote->filas, bloquear: true);
                if ($lote->confirmada_en !== null) {
                    return;
                }
                $consolidado = $lote->consolidado_id ? $requerimientos->verificar($usuario, (int) $lote->consolidado_id, bloquear: true, permiso: 'flujo.importar') : null;
                $porCorte = $filas->first()['consolidado_id'] ?? null;
                $origenes = $porCorte ? $this->origenesPorFila($usuario, $lote->filas, $requerimientos, bloquear: true) : null;
                Producto::whereKey($filas->pluck('producto_codigo')->unique()->values()->all())->orderBy('codigo')->lockForUpdate()->get();
                $this->registrarHuella($lote, $lote->filas);
                [$filas, $errores] = $this->excel->validar($lote->filas, $bodega, $usuario, consolidado: $consolidado, porCorte: $origenes);
                if ($errores !== []) {
                    throw ValidationException::withMessages(collect($errores)->mapWithKeys(fn ($lista, $fila) =>
                        ['fila_'.$fila => array_map(fn ($mensaje) => 'Fila '.$fila.' · '.$mensaje, $lista)])->all());
                }
                $ordenadas = collect($filas)->sortBy(['colaborador_codigo', 'producto_codigo'])->values();
                $valores = $campos->predeterminadosAutomaticos('asignaciones');
                $entregas = [];
                foreach ($ordenadas->groupBy(fn ($fila) => ($fila['consolidado_id'] ?? 0).'|'.$fila['colaborador_codigo']) as $grupo) {
                    $codigo = $grupo->first()['colaborador_codigo'];
                    $fecha = $this->excel->salida($grupo->first()['fecha']);
                    $datos = ['colaborador_codigo' => (string) $codigo, 'fecha' => $fecha->toDateTimeString(), 'consolidado_id' => $grupo->first()['consolidado_id'] ?? $lote->consolidado_id];
                    $items = $grupo->map(fn ($item) => $item + ['bodega_id' => $bodega->id]);
                    $entrega = $registro->registrar($usuario, $datos + ['modalidad' => $modalidad], $items, $valores, permiso: 'flujo.importar');
                    $entregas[] = ['codigo' => (string) $codigo, 'grupo' => $entrega->id, 'productos' => $grupo->count()];
                }
                $lote->update(['entregas' => $entregas, 'confirmada_en' => now()]);
                $this->acceso->registrar($alcance, 'flujo.importar', $lote->id);
                app(Auditoria::class)->registrar('flujo', 'confirmar_importacion', $lote->id, null, ['entregas' => count($entregas), 'consolidado_id' => $lote->consolidado_id, 'consolidados' => $origenes?->keys()->all(), 'unidades' => collect($filas)->sum('cantidad')]);
            }, 3);
        } catch (UniqueConstraintViolationException $e) {
            if (str_contains($e->getMessage(), 'huella_confirmada') || str_contains($e->getMessage(), 'huella_operativa')) {
                throw ValidationException::withMessages(['excel' => 'Este conjunto de asignaciones ya fue importado.']);
            }
            throw $e;
        }

        return redirect()->route('flujo.importar.show', $importacion)->with('success', 'Importación registrada.');
    }

    private function registrarHuella(ImportacionAsignacion $lote, array $filas): void
    {
        $huella = $this->excel->huellaOperativa($lote->bodega_id, $filas);
        $historicas = ImportacionAsignacion::where('bodega_id', $lote->bodega_id)->whereNull('huella_operativa')
            ->where('confirmada_en', '>=', collect($filas)->max('fecha').' 00:00:00')->orderBy('id')->lazy(100);
        foreach ($historicas as $historica) {
            if ($this->excel->huellaOperativa($lote->bodega_id, $historica->filas) === $huella) {
                throw ValidationException::withMessages(['excel' => 'Estas entregas ya se registraron. Abre el lote confirmado para verificar su vinculación.']);
            }
        }
        $contenido = collect($filas)->sortBy(['colaborador_codigo', 'producto_codigo', 'consolidado_id', 'asignadas_antes_de_tramo'])->values();
        $lote->update(['huella_confirmada' => hash('sha256', $lote->bodega_id.'|'.$contenido->toJson()), 'huella_operativa' => $huella]);
    }

    public function hojas(Request $request, string $importacion, HojaAsignacion $hojas)
    {
        $bodega = $this->bodega($request);
        $usuario = $request->user();
        $lote = ImportacionAsignacion::where('user_id', $usuario->id)->where('bodega_id', $bodega->id)
            ->whereNotNull('confirmada_en')->findOrFail($importacion);
        $this->autorizarFilas($usuario, $bodega, $lote->filas);
        $this->acceso->autorizar($usuario, 'asignaciones.exportar', [(int) $bodega->id], $this->regiones($lote->filas), [$usuario->id]);
        $ruta = tempnam(sys_get_temp_dir(), 'edson-hojas-');
        abort_if($ruta === false, 500);
        try {
            $zip = new ZipArchive();
            if ($zip->open($ruta, ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('No se pudo preparar el archivo de hojas.');
            }
            $zip->addFile(public_path('img/logo.png'), 'logo.png');
            foreach ($lote->entregas as $indice => $entrega) {
                $nombre = sprintf('%03d-%s.html', $indice + 1, Str::limit(Str::slug($entrega['codigo']), 120, ''));
                $zip->addFromString($nombre, $hojas->vista($usuario, $entrega['grupo'], portatil: true)->render());
            }
            if (!$zip->close()) {
                throw new \RuntimeException('No se pudo cerrar el archivo de hojas.');
            }
        } catch (\Throwable $e) {
            if (isset($zip) && $zip->filename) {
                $zip->close();
            }
            unlink($ruta);

            throw $e;
        }

        return response()->download($ruta, 'hojas-asignacion.zip', ['Cache-Control' => 'private, no-store'])->deleteFileAfterSend();
    }

    private function regiones(array $filas, bool $bloquear = false): array
    {
        $codigos = array_values(array_unique(array_column($filas, 'colaborador_codigo')));
        $consulta = Colaborador::whereKey($codigos)->orderBy('codigo');
        $personas = ($bloquear ? $consulta->lockForUpdate() : $consulta)->get(['codigo', 'region_id']);

        return array_values(array_unique([...$personas->pluck('region_id')->all(), ...($personas->count() === count($codigos) ? [] : [null])], SORT_REGULAR));
    }

    private function autorizarFilas(\App\Models\User $usuario, Bodega $bodega, array $filas, bool $bloquear = false): AlcanceInventario
    {
        return $this->acceso->autorizar($usuario, 'flujo.importar', [(int) $bodega->id], $this->regiones($filas, $bloquear), bloquear: $bloquear);
    }

    private function bodega(Request $request): Bodega
    {
        $bodega = $this->bodegas->principal() ?? abort(403);
        $this->acceso->autorizar($request->user(), 'flujo.importar', [(int) $bodega->id]);

        return $bodega;
    }
}
