<?php

namespace App\Http\Controllers\Sistema;

use App\Http\Controllers\Controller;
use App\Services\DisenoAsignacion;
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
    public function __construct(private FormatosDocumento $formatos) {}

    public function index(Request $request)
    {
        abort_unless(app(Permisos::class)->esSuperadministrador($request->user()), 403);
        $tipo = $request->query('tipo');
        if ($tipo === null) {
            $tipos = collect(FormatosDocumento::TIPOS)->map(fn ($nombre, $clave) => $this->formatos->vigente($clave));

            return view('sistema.formatos-documento', compact('tipo', 'tipos'));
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

        return redirect()->route('sistema.documentos', ['tipo' => $tipo])->with('ok', 'Plantilla vigente actualizada.');
    }

    private function version(Request $request, string $tipo, int $version): object
    {
        abort_unless(app(Permisos::class)->esSuperadministrador($request->user()), 403);
        abort_unless(isset(FormatosDocumento::TIPOS[$tipo]), 404);

        return DB::table('documento_formatos')->where('tipo', $tipo)->where('id', $version)->firstOrFail();
    }

    public function editor(Request $request, DisenoAsignacion $editor, Ajustes $ajustes)
    {
        $vigente = $this->formatos->vigente('asignacion');
        $formato = $this->formatos->fusionar('asignacion', $vigente->configuracion);
        $borrador = $ajustes->leer('borrador.asignacion.'.$request->user()->id);
        $catalogo = $editor->catalogo();
        $base = (int) $vigente->id;
        $inicial = $formato['visual'] ?? $editor->inicial();
        if ($borrador && $borrador['base'] !== $base && $borrador['diseno'] == $inicial) {
            $borrador = null;
        }

        return view('sistema.editor-asignacion', compact('base', 'inicial', 'borrador', 'catalogo')
            + $this->datosMuestra('asignacion', $formato, 2, true));
    }

    public function guardarDiseno(Request $request, string $accion, DisenoAsignacion $editor, Seguridad $seguridad, Auditoria $auditoria)
    {
        $datos = $request->validate([
            'base' => ['required', 'integer', 'min:0'],
            'cantidad' => ['sometimes', 'integer', 'between:1,100'],
        ]);
        $diseno = $editor->validar($request->input('diseno'), $accion === 'publicar');
        $base = (int) $datos['base'];
        $usuario = $request->user();

        if ($accion === 'muestra') {
            $vigente = $this->baseEditor($base);
            $formato = $this->formatos->fusionar('asignacion', $vigente->configuracion);
            $formato['visual'] = $diseno;

            return $this->muestra($request, 'asignacion', $formato, $datos['cantidad'] ?? 2, true);
        }

        if ($accion === 'borrador') {
            DB::transaction(function () use ($seguridad, $usuario, $base, $diseno, $auditoria) {
                $seguridad->bloquear();
                abort_unless(app(Permisos::class)->esSuperadministrador($usuario->fresh()), 403);
                $this->baseEditor($base);
                DB::table('sistema_ajustes')->upsert([[
                    'clave' => 'borrador.asignacion.'.$usuario->id,
                    'valor' => json_encode(compact('base', 'diseno'), JSON_THROW_ON_ERROR),
                ]], ['clave'], ['valor']);
                $auditoria->registrar('seguridad', 'guardar_borrador_asignacion', $usuario->id, null, ['version' => $base]);
            });

            return response()->json(['mensaje' => 'Borrador guardado.']);
        }

        abort_unless($accion === 'publicar', 404);
        $clave = $request->validate(['current_password' => ['required', 'string', 'max:255']])['current_password'];
        $version = $seguridad->cambiar($usuario, $clave, function ($actor) use ($base, $diseno, $auditoria) {
            $vigente = $this->baseEditor($base);
            // Copiar solo la configuración explícita. La identidad se fija al emitir cada hoja.
            $config = json_decode($vigente->configuracion ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            $config['visual'] = $diseno;

            return $this->publicarVersion('asignacion', $config, $actor->id, $auditoria);
        });

        return response()->json(['mensaje' => 'Versión #'.$version.' publicada.', 'version' => $version]);
    }

    private function baseEditor(int $base): object
    {
        $vigente = $this->formatos->vigente('asignacion');
        if ((int) $vigente->id !== $base) {
            throw ValidationException::withMessages([
                'base' => 'Cambió la versión publicada. Recarga el editor y revisa la nueva base.',
            ]);
        }

        return $vigente;
    }

    private function muestra(Request $request, string $tipo, array $formato, int $cantidad = 1, bool $pdf = false)
    {
        $vista = view(isset($formato['visual']) ? 'documentos.asignacion-visual' : 'documentos.hoja',
            $this->datosMuestra($tipo, $formato, $cantidad, isset($formato['visual'])));

        return ($pdf || $request->boolean('pdf')) ? PdfDocumento::descargar($vista, 'muestra-'.$tipo) : $vista;
    }

    private function datosMuestra(string $tipo, array $formato, int $cantidad, bool $visual = false): array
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
        if ($visual) {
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
            $columnas[] = 'Condición';
            $articulo[] = 'Buen estado';
        }
        if (in_array('vida', $visible, true)) {
            $columnas[] = 'Vida útil al entregar';
            $articulo[] = '60 días';
        }
        if (in_array('valor', $visible, true)) {
            $columnas[] = 'Costo unitario';
            $articulo[] = IdentidadEmpresa::simbolo($formato['moneda'] ?? null).' 55.00';
        }
        $filas = [$articulo];
        for ($i = 2; $i <= $cantidad; $i++) {
            $filas[] = array_replace($articulo, [0 => 'DEMO-'.$i, 1 => $i % 2 ? 'Camisa operativa' : 'Guantes de protección']);
        }

        return [
            'formato' => $formato, 'referencia' => 'Muestra · Datos ficticios',
            'datos' => $datosMuestra, 'columnas' => $columnas, 'filas' => $filas,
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
