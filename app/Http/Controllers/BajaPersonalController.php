<?php

namespace App\Http\Controllers;

use App\Exports\BajaPersonalExport;
use App\Models\BajaPersonal;
use App\Models\Bodega;
use App\Models\Colaborador;
use App\Services\AccesoBajas;
use App\Services\DocumentoPrivado;
use App\Services\DevolucionPorBaja;
use App\Services\DevolverCustodiaCompleta;
use App\Services\FormatosDocumento;
use App\Sistema\Permisos;
use App\Services\PdfDocumento;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;

class BajaPersonalController extends Controller
{
    public function __construct(private readonly AccesoBajas $acceso, private readonly DevolucionPorBaja $devoluciones) {}

    public function index(Request $request, Permisos $permisos)
    {
        $usuario = $request->user();
        $puedeRecibir = $permisos->permite($usuario, 'bajas.registrar');
        abort_unless($puedeRecibir || collect(['bajas.consultar', 'bajas.verificar', 'bajas.expediente_consultar'])
            ->contains(fn ($permiso) => $permisos->permite($usuario, $permiso)), 403);

        $filtros = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'estado' => ['nullable', Rule::in(array_keys(BajaPersonal::ESTADOS))]]);
        $buscar = fn ($consulta, $texto) => $consulta->where(fn ($q) =>
            $q->where('nombre', 'like', '%'.$texto.'%')->orWhere('codigo', 'like', '%'.$texto.'%'));
        $registros = $this->acceso->visibles($usuario)->with(['colaborador', 'region', 'bodega', 'receptor'])
            ->withSum('lineas as provisional_total', 'cantidad')
            ->withSum('lineas as provisional_faltantes', 'recepcion->sin_retorno')
            ->when($filtros['q'] ?? null, fn ($q, $texto) => $q->whereHas('colaborador', fn ($p) => $buscar($p, $texto)))
            ->when($filtros['estado'] ?? null, fn ($q, $estado) => $q->where('estado', $estado))
            ->latest('id')->paginate(20)->withQueryString();

        $personas = $puedeRecibir && $this->acceso->bodegasRecepcion($usuario) !== []
            ? $this->acceso->receptibles($usuario)->with('region')->when($filtros['q'] ?? null, $buscar)
                ->orderBy('nombre')->orderBy('codigo')->simplePaginate(15, pageName: 'personas')->withQueryString()
            : null;

        return view('bajas.index', compact('registros', 'personas', 'filtros'));
    }

    public function create(Request $request, Colaborador $colaborador)
    {
        $usuario = $request->user();
        abort_unless($this->acceso->permiteRecepcion($usuario, $colaborador), 403);
        $directa = $request->boolean('directa');
        $bodegasDirectas = $this->acceso->bodegasRecepcionDirecta($usuario);
        $colaborador->load('region');
        $bodegas = Bodega::activos()->whereKey($directa ? $bodegasDirectas : $this->acceso->bodegasRecepcion($usuario))
            ->orderBy('nombre')->get();
        abort_if($directa && $bodegas->isEmpty(), 403);
        $puedeDirecta = $bodegas->whereIn('id', $bodegasDirectas)->isNotEmpty();
        $articulos = $this->devoluciones->custodia($colaborador);

        return view('bajas.create', compact('colaborador', 'bodegas', 'articulos', 'directa', 'puedeDirecta'));
    }

    public function store(Request $request, Colaborador $colaborador)
    {
        abort_unless($this->acceso->permiteRecepcion($request->user(), $colaborador), 403);
        $directa = $request->boolean('directa');
        $datos = $this->validar($request, [
            'directa' => ['sometimes', 'boolean'],
            'bodega_id' => ['required', 'integer', 'min:1'],
            'recibido_en' => ['required', 'date', 'before_or_equal:now'],
            'motivo' => ['nullable', Rule::in(array_keys(BajaPersonal::MOTIVOS))],
            'observaciones' => ['nullable', 'string', 'max:2000'],
            'evidencia' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240'],
        ] + ($directa ? ['confirmar' => ['accepted']] : []));
        $baja = $this->devoluciones->recibir($request->user(), $colaborador, $datos, directa: $directa);

        return redirect()->route('bajas.show', $baja)->with('success', $directa
            ? 'Devolución directa registrada y contabilizada.'
            : 'Recepción provisional registrada. La bodega debe verificar los artículos.');
    }

    public function show(Request $request, int $baja)
    {
        $usuario = $request->user();
        $registro = $this->registro($usuario, $baja);
        $verificar = $this->acceso->puedeVerificar($usuario, $registro);
        $expediente = $this->acceso->expediente($usuario, $registro);
        $exportar = $this->acceso->expediente($usuario, $registro, 'bajas.expediente_exportar');
        $gestionar = $registro->estado !== 'cerrada' && $registro->lineas->contains(fn ($linea) => filled($linea->incidencias))
            && $this->acceso->expediente($usuario, $registro, 'bajas.gestionar');

        return view('bajas.show', compact('registro', 'verificar', 'expediente', 'exportar', 'gestionar'));
    }

    public function verificar(Request $request, int $baja)
    {
        $registro = $this->registro($request->user(), $baja);
        $datos = $this->validar($request, ['justificacion' => ['nullable', 'string', 'max:2000'], 'confirmar' => ['accepted']]);
        $this->devoluciones->verificar($request->user(), $registro, $datos);

        return redirect()->route('bajas.show', $registro)->with('success', 'Devolución verificada y contabilizada.');
    }

    public function evidencia(Request $request, int $baja)
    {
        $registro = $this->registro($request->user(), $baja);
        abort_unless($registro->evidencia, 404);

        return DocumentoPrivado::responder($registro->evidencia['ruta'], $registro->evidencia['nombre'], true);
    }

    public function seguimiento(Request $request, int $baja)
    {
        $registro = $this->registro($request->user(), $baja);
        $datos = $request->validate(['nota' => ['required', 'string', 'max:2000'], 'cierre' => ['nullable', 'boolean']]);
        $this->devoluciones->seguimiento($request->user(), $registro, $datos['nota'], (bool) ($datos['cierre'] ?? false));

        return redirect()->route('bajas.show', $registro)->with('success', 'Actuación registrada.');
    }

    public function exportar(Request $request, int $baja, string $formato, FormatosDocumento $formatos)
    {
        $registro = $this->registro($request->user(), $baja);
        abort_unless($this->acceso->expediente($request->user(), $registro, 'bajas.expediente_exportar'), 403);
        $nombre = 'expediente-baja-'.$registro->id;
        if ($formato === 'excel') {
            return Excel::download(new BajaPersonalExport($registro, $request->user()->name), $nombre.'.xlsx');
        }

        $plantilla = $formatos->emitir('devolucion', 'baja-'.$registro->id);
        return PdfDocumento::descargar(view('bajas.pdf', compact('registro', 'plantilla')), $nombre);
    }

    private function registro(\App\Models\User $usuario, int $id): BajaPersonal
    {
        return $this->acceso->visibles($usuario)->with([
            'colaborador', 'region', 'bodega', 'receptor', 'verificador', 'responsableCierre', 'actuaciones.usuario',
            'lineas' => fn ($q) => $q->leftJoin('asignaciones_inventarios as asignacion', 'asignacion.id', '=', 'bajas_personal_lineas.asignacion_id')
                ->leftJoin('bodegas as origen', 'origen.id', '=', 'asignacion.bodega_id')
                ->select('bajas_personal_lineas.*', 'origen.ubicacion as bodega_ubicacion'),
        ])->findOrFail($id);
    }

    private function validar(Request $request, array $reglas): array
    {
        $condiciones = array_keys(DevolverCustodiaCompleta::CONDICIONES);
        if ($request->hasAny(['clasificacion', 'clasificacion_json'])) {
            if ($request->has('clasificacion_json')) {
                $json = $request->validate(['clasificacion_json' => ['required', 'json']])['clasificacion_json'];
                $request->merge(['clasificacion' => json_decode($json, true, flags: JSON_THROW_ON_ERROR)]);
            }
            $marcas = $request->validate([
                'clasificacion' => ['required', 'array', 'min:1'],
                'clasificacion.*' => ['required', 'array', 'list', 'min:1'],
                'clasificacion.*.*' => ['required', 'string', Rule::in($condiciones)],
            ], [
                'clasificacion.required' => 'Selecciona una condición para cada artículo.',
                'clasificacion.*.list' => 'Clasifica todas las unidades de este producto.',
                'clasificacion.*.*.required' => 'Selecciona una condición para esta unidad.',
                'clasificacion.*.*.in' => 'Selecciona una condición válida.',
            ])['clasificacion'];
            $vacias = array_fill_keys($condiciones, 0);
            $request->merge(['articulos' => array_map(
                fn (array $unidades) => array_replace($vacias, array_count_values($unidades)),
                $marcas,
            )]);
        } elseif ($request->filled('articulos_json')) {
            $json = $request->validate(['articulos_json' => ['required', 'json']])['articulos_json'];
            $request->merge(['articulos' => json_decode($json, true, flags: JSON_THROW_ON_ERROR)]);
        }
        $claves = implode(',', $condiciones);

        return $request->validate($reglas + [
            'articulos' => ['required', 'array', 'min:1'],
            'articulos.*' => ['required', 'array:'.$claves, 'required_array_keys:'.$claves],
            'articulos.*.*' => ['required', 'integer', 'min:0', 'max:4294967295'],
        ]);
    }
}
