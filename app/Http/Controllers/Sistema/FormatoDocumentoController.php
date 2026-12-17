<?php

namespace App\Http\Controllers\Sistema;

use App\Http\Controllers\Controller;
use App\Services\DisenoDocumento;
use App\Services\DatosDocumento;
use App\Services\DocumentosPersonalizados;
use App\Services\FormatosDocumento;
use App\Services\PdfDocumento;
use App\Sistema\Ajustes;
use App\Sistema\Auditoria;
use App\Sistema\IdentidadEmpresa;
use App\Sistema\Permisos;
use App\Sistema\Seguridad;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class FormatoDocumentoController extends Controller
{
    public function __construct(
        private FormatosDocumento $formatos,
        private DocumentosPersonalizados $personalizados,
    ) {}

    public function index(Request $request)
    {
        abort_unless(app(Permisos::class)->esSuperadministrador($request->user()), 403);
        $tipo = $request->query('tipo');
        if ($tipo === null) {
            $tipos = collect(FormatosDocumento::TIPOS)->map(fn ($nombre, $clave) => $this->formatos->vigente($clave));

            $personalizados = $this->personalizados->listar();

            return view('sistema.formatos-documento', compact('tipo', 'tipos', 'personalizados'));
        }
        abort_unless(is_string($tipo) && isset(FormatosDocumento::TIPOS[$tipo]), 404);
        $vigente = $this->formatos->vigente($tipo);
        $formato = $this->formatos->fusionar($tipo, $vigente->configuracion);
        $campos = $this->formatos->campos($tipo);
        $versiones = DB::table('documento_formatos')->where('tipo', $tipo)->latest('id')->paginate(10)->withQueryString();

        return view('sistema.formatos-documento', compact('tipo', 'formato', 'versiones', 'vigente', 'campos'));
    }

    public function vistaPrevia(Request $request, string $tipo)
    {
        $datos = $this->validar($request, $tipo);
        $formato = $this->formatos->preparar($tipo, $datos) + $this->formatos->fusionar($tipo, null);

        return $this->muestra($request, $tipo, $formato);
    }

    public function consultarVersion(Request $request, string $tipo, int $version)
    {
        if ($version === 0) {
            abort_unless(app(Permisos::class)->esSuperadministrador($request->user()), 403);
            abort_unless(isset(FormatosDocumento::TIPOS[$tipo]), 404);

            return $this->muestra($request, $tipo, $this->formatos->fusionar($tipo, null));
        }
        $fila = $this->version($request, $tipo, $version);

        return $this->muestra($request, $tipo, $this->formatos->fusionar($tipo, $fila->configuracion));
    }

    public function restaurar(Request $request, string $tipo, int $version, Seguridad $seguridad, Auditoria $auditoria)
    {
        $fila = $this->version($request, $tipo, $version);
        $clave = $request->validate(['current_password' => ['required', 'string', 'max:255']])['current_password'];
        $seguridad->cambiar($request->user(), $clave, function ($actor) use ($tipo, $fila, $auditoria) {
            $antes = $this->formatos->vigente($tipo)->id;
            if ($antes === $fila->id) {
                return;
            }
            $nueva = DB::table('documento_formatos')->insertGetId([
                'tipo' => $tipo, 'configuracion' => $fila->configuracion,
                'publicado_por' => $actor->id, 'created_at' => now(),
            ]);
            $auditoria->registrar('sistema', 'restaurar_formato_documento', $tipo, ['version' => $antes], [
                'version' => $nueva, 'restaurada_desde' => $fila->id,
            ]);
        });

        $destino = isset(FormatosDocumento::TIPOS[$tipo])
            ? route('sistema.documentos', ['tipo' => $tipo])
            : route('sistema.documentos.personalizados.editar', $tipo);

        return redirect($destino)->with('ok', 'Plantilla vigente actualizada.');
    }

    public function copiarBorrador(Request $request, string $tipo, int $version, DisenoDocumento $editor, Seguridad $seguridad, Auditoria $auditoria)
    {
        $origen = $version === 0 && isset(FormatosDocumento::TIPOS[$tipo])
            ? null : $this->version($request, $tipo, $version);
        DB::transaction(function () use ($request, $tipo, $version, $origen, $editor, $seguridad, $auditoria) {
            $seguridad->bloquear();
            abort_unless(app(Permisos::class)->esSuperadministrador($request->user()->fresh()), 403);
            $personalizado = isset(FormatosDocumento::TIPOS[$tipo]) ? null : $this->personalizados->buscar($tipo);
            abort_if($personalizado && !$personalizado['activo'], 409, 'El documento está desactivado.');
            $vigente = $this->formatos->vigente($tipo);
            $base = (int) $vigente->id;
            $config = json_decode($origen->configuracion ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            $diseno = $config['visual'] ?? $editor->inicial($tipo);
            $this->guardarBorrador($tipo, $request->user()->id, $base, $diseno, $version);
            $auditoria->registrar('seguridad', 'copiar_plantilla_borrador', $tipo, null, ['origen' => $version, 'base' => $base]);
        });

        return redirect()->route('sistema.documentos.editor', $tipo)->with('ok', 'Versión copiada al borrador personal.');
    }

    private function guardarBorrador(string $tipo, int $usuario, int $base, array $diseno, ?int $origen): void
    {
        DB::table('sistema_ajustes')->upsert([[
            'clave' => 'borrador.'.$tipo.'.'.$usuario,
            'valor' => json_encode(compact('base', 'diseno') + ($origen === null ? [] : ['origen' => $origen]), JSON_THROW_ON_ERROR),
        ]], ['clave'], ['valor']);
    }

    private function origenEditor(Request $request, string $tipo, object $vigente, ?int $origen): object
    {
        return match ($origen) {
            null => $vigente,
            0 => isset(FormatosDocumento::TIPOS[$tipo]) ? (object) ['id' => null, 'configuracion' => null] : abort(404),
            default => $this->version($request, $tipo, $origen),
        };
    }

    private function version(Request $request, string $tipo, int $version): object
    {
        abort_unless(app(Permisos::class)->esSuperadministrador($request->user()), 403);
        if (!isset(FormatosDocumento::TIPOS[$tipo])) {
            $this->personalizados->buscar($tipo);
        }

        return DB::table('documento_formatos')->where('tipo', $tipo)->where('id', $version)->firstOrFail();
    }

    public function editor(Request $request, string $tipo, DisenoDocumento $editor, Ajustes $ajustes, DatosDocumento $datos)
    {
        $personalizado = isset(FormatosDocumento::TIPOS[$tipo]) ? null : $this->personalizados->buscar($tipo);
        abort_if($personalizado && !$personalizado['activo'], 409, 'El documento está desactivado.');
        $vigente = $this->formatos->vigente($tipo);
        $borrador = $ajustes->leer('borrador.'.$tipo.'.'.$request->user()->id);
        $catalogo = $editor->catalogo($tipo);
        $fuentes = $datos->fuentes($tipo);
        $columnasEditor = $datos->columnas($tipo);
        $base = (int) $vigente->id;
        $origen = ($borrador['base'] ?? null) === $base ? ($borrador['origen'] ?? null) : null;
        $plantilla = $this->origenEditor($request, $tipo, $vigente, $origen);
        $formato = $this->formatoEditor($tipo, $plantilla, $personalizado);
        $inicial = $formato['visual'] ?? $editor->inicial($tipo);
        if ($borrador && $borrador['base'] !== $base && $borrador['diseno'] == $inicial) {
            $borrador = null;
        }

        return view('sistema.editor-documento', compact('tipo', 'base', 'origen', 'inicial', 'borrador', 'catalogo', 'personalizado', 'fuentes', 'columnasEditor')
            + $this->datosMuestra($tipo, $formato, 2, true));
    }

    public function guardarDiseno(Request $request, string $tipo, string $accion, DisenoDocumento $editor, Seguridad $seguridad, Auditoria $auditoria)
    {
        $datos = $request->validate([
            'base' => ['required', 'integer', 'min:0'],
            'cantidad' => ['sometimes', 'integer', 'between:1,100'],
            'revision' => ['nullable', 'uuid'],
            'origen' => ['nullable', 'integer', 'min:0'],
            'vacios' => ['sometimes', 'boolean'],
        ]);
        $diseno = $editor->validar($request->input('diseno'), in_array($accion, ['publicar', 'validar'], true), $tipo);
        $base = (int) $datos['base'];
        $usuario = $request->user();
        $revision = $datos['revision'] ?? null;

        $origen = isset($datos['origen']) ? (int) $datos['origen'] : null;

        if (in_array($accion, ['muestra', 'validar'], true)) {
            [$vigente, $personalizado] = $this->baseEditor($tipo, $base, $revision);
            $plantilla = $this->origenEditor($request, $tipo, $vigente, $origen);
            if ($accion === 'validar') {
                return response()->json(['mensaje' => 'El diseño cumple las validaciones de publicación.']);
            }
            $formato = $this->formatoEditor($tipo, $plantilla, $personalizado);
            $formato['visual'] = $diseno;

            return $this->muestra($request, $tipo, $formato, $datos['cantidad'] ?? 2, true, (bool) ($datos['vacios'] ?? false));
        }

        if ($accion === 'borrador') {
            DB::transaction(function () use ($request, $seguridad, $usuario, $tipo, $base, $revision, $origen, $diseno, $auditoria) {
                $seguridad->bloquear();
                abort_unless(app(Permisos::class)->esSuperadministrador($usuario->fresh()), 403);
                [$vigente] = $this->baseEditor($tipo, $base, $revision);
                $this->origenEditor($request, $tipo, $vigente, $origen);
                $this->guardarBorrador($tipo, $usuario->id, $base, $diseno, $origen);
                $auditoria->registrar('seguridad', 'guardar_borrador_documento', $tipo, null, ['version' => $base]);
            });

            return response()->json(['mensaje' => 'Borrador guardado.']);
        }

        abort_unless($accion === 'publicar', 404);
        $clave = $request->validate(['current_password' => ['required', 'string', 'max:255']])['current_password'];
        $version = $seguridad->cambiar($usuario, $clave, function ($actor) use ($request, $tipo, $base, $revision, $origen, $diseno, $auditoria) {
            [$vigente, $personalizado] = $this->baseEditor($tipo, $base, $revision);
            // Copiar solo la configuración explícita. La identidad se fija al emitir cada hoja.
            $plantilla = $this->origenEditor($request, $tipo, $vigente, $origen);
            $config = json_decode($plantilla->configuracion ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            $config['visual'] = $diseno;

            if ($personalizado) {
                $config = array_replace($config, $this->datosPersonalizados($personalizado));
            }

            return $this->publicarVersion($tipo, $config, $actor->id, $auditoria);
        });

        return response()->json(['mensaje' => 'Versión #'.$version.' publicada.', 'version' => $version]);
    }

    private function formatoEditor(string $tipo, object $vigente, ?array $personalizado): array
    {
        $formato = $this->formatos->fusionar($tipo, $vigente->configuracion);

        return $personalizado ? $this->datosPersonalizados($personalizado) + $formato : $formato;
    }

    private function datosPersonalizados(array $documento): array
    {
        return ['titulo' => $documento['nombre'], 'papel' => $documento['papel'], 'introduccion' => $documento['descripcion'] ?? ''];
    }

    private function baseEditor(string $tipo, int $base, ?string $revision): array
    {
        $personalizado = isset(FormatosDocumento::TIPOS[$tipo]) ? null : $this->personalizados->buscar($tipo);
        abort_if($personalizado && !$personalizado['activo'], 409, 'El documento está desactivado.');
        if ($personalizado && $personalizado['revision'] !== $revision) {
            throw ValidationException::withMessages(['base' => 'Cambió la configuración del documento. Recarga el editor.']);
        }
        $vigente = $this->formatos->vigente($tipo);
        if ((int) $vigente->id !== $base) {
            throw ValidationException::withMessages([
                'base' => 'Cambió la versión publicada. Recarga el editor y revisa la nueva base.',
            ]);
        }

        return [$vigente, $personalizado];
    }

    private function muestra(Request $request, string $tipo, array $formato, int $cantidad = 1, bool $pdf = false, bool $vacios = false)
    {
        $vista = view(isset($formato['visual']) ? 'documentos.visual' : 'documentos.hoja',
            $this->datosMuestra($tipo, $formato, $cantidad, isset($formato['visual']), $vacios) + ['portatil' => !isset(FormatosDocumento::TIPOS[$tipo])]);

        return ($pdf || $request->boolean('pdf')) ? PdfDocumento::descargar($vista, 'muestra-'.$tipo) : $vista;
    }

    private function datosMuestra(string $tipo, array $formato, int $cantidad, bool $visual = false, bool $vacios = false): array
    {
        $visible = $formato['campos'];
        $datosMuestra = $tipo === 'traslado'
            ? ['Origen' => 'Bodega Central Demo', 'Destino' => 'Bodega Norte Demo', 'Estado' => 'Pendiente']
            : ['Código' => 'DEMO-014', 'Colaborador' => 'Ana Campo Demo'];
        $datosMuestra += ['Fecha' => now()->format('d/m/Y H:i'),
            ...(in_array('region', $visible, true) ? ['Región' => 'Norte Demo'] : []),
            ...(in_array('puesto', $visible, true) ? ['Puesto' => 'Técnica de campo'] : []),
            ...(in_array('recepcion', $visible, true) ? ['Fecha de recepción' => now()->format('d/m/Y H:i')] : []),
            ...(in_array('observaciones', $visible, true) ? ['Observaciones' => 'Información de muestra'] : []),
        ];
        if (!isset(FormatosDocumento::TIPOS[$tipo])) {
            $datosMuestra = [
                'razon_social' => 'Empresa de ejemplo S.A.', 'direccion' => 'Calle de muestra',
                'telefono' => '0000-0000', 'correo_corporativo' => 'contacto@example.invalid',
                'responsable' => 'Responsable Demo', 'colaborador' => 'Ana Campo Demo', 'codigo' => 'DEMO-014',
                'puesto' => 'Técnica de campo', 'region' => 'Norte Demo',
            ];
        } elseif ($visual && $tipo === 'asignacion') {
            $datosMuestra += [
                'Bodega de salida' => 'Bodega Norte Demo',
                'Responsable de entrega' => 'Responsable Demo',
                'Responsable de recepción' => 'Ana Campo Demo',
                ...(in_array('valor', $visible, true) ? ['Valor histórico total' => IdentidadEmpresa::simbolo($formato['moneda']).' '.number_format(110 * $cantidad, 2)] : []),
            ];
        }
        $columnas = ['Código', 'Producto', 'Cantidad'];
        $articulo = ['BOTA-DEMO', 'Bota de seguridad', 2];
        if ($tipo === 'devolucion') {
            if ($visual) {
                array_splice($columnas, 2, 0, ['Bodega de origen', 'Condición']);
                array_splice($articulo, 2, 0, ['Bodega Norte Demo', 'Buen estado']);
            } else {
                $columnas[] = 'Condición';
                $articulo[] = 'Buen estado';
            }
        }
        if (in_array('vida', $visible, true)) {
            $columnas[] = 'Vida útil al entregar';
            $articulo[] = '60 días';
        }
        if (in_array('valor', $visible, true)) {
            $columnas[] = 'Costo unitario';
            $articulo[] = IdentidadEmpresa::simbolo($formato['moneda'] ?? null).' 55.00';
        }
        if ($visual && $tipo === 'asignacion') {
            $datosMuestra['Código de identificación'] = $datosMuestra['Código'];
        }

        $filas = [$articulo];
        for ($i = 2; $i <= $cantidad; $i++) {
            $filas[] = array_replace($articulo, [0 => 'DEMO-'.$i, 1 => $i % 2 ? 'Camisa operativa' : 'Guantes de protección']);
        }

        $fecha = now();
        $tipados = [];
        if ($visual && in_array($tipo, ['asignacion', 'traslado'], true) && in_array('recepcion', $visible, true)) {
            $tipados['fecha_recepcion'] = $vacios ? null : $fecha->toIso8601String();
        }
        if ($visual && $tipo === 'asignacion' && in_array('valor', $visible, true)) {
            $tipados['valor_total'] = $vacios ? null : 110 * $cantidad;
        }
        if ($visual && $tipo === 'traslado') {
            $datosMuestra['Solicitó y entrega'] = 'Responsable Demo';
        }
        if ($visual && $tipo === 'devolucion') {
            $datosMuestra['Registró'] = 'Responsable Demo';
        }
        if ($vacios) {
            foreach (['Región', 'Puesto', 'telefono', 'correo_corporativo', 'direccion', 'region', 'puesto'] as $campo) {
                $datosMuestra[$campo] = null;
            }
        }

        return [
            'fechaTipada' => $fecha->toIso8601String(), 'valoresTipados' => $tipados,
            'filasTipadas' => array_fill(0, $cantidad, ['Costo unitario' => $vacios ? null : 55]),
            'filasMuestra' => $cantidad,
            'formato' => $formato, 'referencia' => 'Muestra · Datos ficticios', 'tipoDocumento' => $tipo,
            'datos' => $datosMuestra, 'fechaDocumento' => now()->format('d/m/Y'), 'columnas' => $columnas, 'filas' => $filas,
            'firmantes' => ['Responsable Demo', 'Ana Campo Demo'],
            'puestosFirmantes' => $tipo === 'asignacion' ? [null, $datosMuestra['Puesto'] ?? null] : null,
        ];
    }

    private function publicarVersion(string $tipo, array $config, int $actor, Auditoria $auditoria): int
    {
        $antes = $this->formatos->vigente($tipo)->id;
        $id = DB::table('documento_formatos')->insertGetId([
            'tipo' => $tipo, 'configuracion' => json_encode($config, JSON_THROW_ON_ERROR),
            'publicado_por' => $actor, 'created_at' => now(),
        ]);
        $auditoria->registrar('sistema', 'publicar_formato_documento', $tipo, ['version' => $antes], ['version' => $id]);

        return $id;
    }

    public function publicar(Request $request, string $tipo, Seguridad $seguridad, Auditoria $auditoria)
    {
        $datos = $this->validar($request, $tipo);
        $clave = $request->validate(['current_password' => ['required', 'string', 'max:255']])['current_password'];
        $seguridad->cambiar($request->user(), $clave, function ($actor) use ($tipo, $datos, $auditoria) {
            $this->publicarVersion($tipo, $this->formatos->preparar($tipo, $datos), $actor->id, $auditoria);
        });

        return redirect()->route('sistema.documentos', ['tipo' => $tipo])->with('ok', 'Nueva versión publicada.');
    }

    private function validar(Request $request, string $tipo): array
    {
        abort_unless(app(Permisos::class)->esSuperadministrador($request->user()), 403);
        abort_unless(isset(FormatosDocumento::TIPOS[$tipo]), 404);

        return $request->validate([
            'empresa' => ['required', 'string', 'max:160'], 'titulo' => ['required', 'string', 'max:160'],
            'firma_1' => ['required', 'string', 'max:100'], 'firma_2' => ['required', 'string', 'max:100'],
            'encabezado' => ['nullable', 'string', 'max:120'], 'departamento' => ['nullable', 'string', 'max:120'],
            'introduccion' => ['nullable', 'string', 'max:2000'], 'condiciones' => ['nullable', 'string', 'max:6000'],
            'aceptacion' => ['nullable', 'string', 'max:1000'], 'pie' => ['nullable', 'string', 'max:500'],
            'logo' => ['nullable', 'image', 'mimes:png,jpg,jpeg', 'max:1024', 'dimensions:max_width=1800,max_height=1800'],
            'restaurar_logo' => ['nullable', 'boolean'], 'distribucion' => ['required', Rule::in(['compacta', 'vertical'])],
            'ancho_logo' => ['required', 'integer', 'between:36,110'],
            'campos' => ['nullable', 'array', 'list', 'max:6'],
            'campos.*' => ['required', 'distinct', Rule::in(array_keys($this->formatos->campos($tipo)))],
        ]);
    }
}
