<?php

namespace App\Http\Controllers\Sistema;

use App\Http\Controllers\Controller;
use App\Services\DisenoDocumento;
use App\Services\DocumentosPersonalizados;
use App\Services\FormatosDocumento;
use App\Services\PdfDocumento;
use App\Sistema\Auditoria;
use App\Sistema\IdentidadEmpresa;
use App\Sistema\Permisos;
use App\Sistema\Seguridad;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class DocumentoPersonalizadoController extends Controller
{
    public function __construct(
        private DocumentosPersonalizados $documentos,
        private FormatosDocumento $formatos,
        private Seguridad $seguridad,
        private Auditoria $auditoria,
    ) {}

    public function crear()
    {
        return view('sistema.documento-personalizado', ['tipo' => null, 'documento' => []]);
    }

    public function guardar(Request $request)
    {
        $datos = $this->metadatos($request);
        $tipo = $this->seguridad->cambiar($request->user(), $this->clave($request), function () use ($datos) {
            $tipo = $this->documentos->guardar(null, $datos + ['activo' => true]);
            $this->auditoria->registrar('seguridad', 'crear_documento_personalizado', $tipo, null, $datos);

            return $tipo;
        });

        return redirect()->route('sistema.documentos.editor', $tipo)->with('ok', 'Documento creado.');
    }

    public function editar(string $tipo)
    {
        $documento = $this->documentos->buscar($tipo);
        $versiones = DB::table('documento_formatos')->where('tipo', $tipo)->latest('id')
            ->paginate(8, pageName: 'versiones')->withQueryString();
        $emisiones = DB::table('documento_versiones_emitidas')->where('tipo', $tipo)->latest('created_at')
            ->paginate(8, ['registro', 'formato_id', 'created_at'], 'emisiones')->withQueryString();
        $puedeEliminar = !$this->documentos->historial($tipo);
        $vigente = $this->formatos->vigente($tipo);
        $formato = json_decode($vigente->configuracion ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $requiereColaborador = $this->requiereColaborador($formato);

        return view('sistema.documento-personalizado', compact('tipo', 'documento', 'versiones', 'emisiones', 'puedeEliminar', 'vigente', 'requiereColaborador'));
    }

    public function administrar(Request $request, string $tipo, string $accion)
    {
        if ($accion === 'generar') {
            return $this->generar($request, $tipo);
        }

        $datos = match ($accion) {
            'editar' => $this->metadatos($request),
            'estado' => ['activo' => (bool) $request->validate(['activo' => ['required', 'boolean']])['activo']],
            default => [],
        };
        $destino = $this->seguridad->cambiar($request->user(), $this->clave($request),
            function ($actor) use ($tipo, $accion, $datos) {
                $documento = $this->documentos->buscar($tipo);
                switch ($accion) {
                    case 'editar':
                        $this->documentos->guardar($tipo, $datos + $documento);
                        break;
                    case 'estado':
                        if ($datos['activo'] === $documento['activo']) {
                            return $tipo;
                        }
                        $this->documentos->guardar($tipo, $datos + $documento);
                        break;
                    case 'duplicar':
                        $copia = [
                            'nombre' => Str::limit($documento['nombre'], 108, '').' (copia)',
                            'activo' => true,
                        ] + $documento;
                        $destino = $this->documentos->guardar(null, $copia);
                        $vigente = $this->formatos->vigente($tipo);
                        $plantilla = json_decode($vigente->configuracion ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                        $borrador = DB::table('sistema_ajustes')->where('clave', 'borrador.'.$tipo.'.'.$actor->id)->value('valor');
                        $diseno = $plantilla['visual'] ?? ($borrador ? json_decode($borrador, true, flags: JSON_THROW_ON_ERROR)['diseno'] : null);
                        if ($diseno) {
                            DB::table('sistema_ajustes')->insert([
                                'clave' => 'borrador.'.$destino.'.'.$actor->id,
                                'valor' => json_encode(['base' => 0, 'diseno' => $diseno], JSON_THROW_ON_ERROR),
                            ]);
                        }
                        $this->auditoria->registrar('seguridad', 'duplicar_documento_personalizado', $destino, null, ['origen' => $tipo]);

                        return $destino;
                    case 'eliminar':
                        $this->documentos->borrar($tipo);
                        break;
                    default:
                        abort(404);
                }
                $antes = array_diff_key($documento, ['revision' => true]);
                $despues = match ($accion) {
                    'editar', 'estado' => $datos + $antes,
                    default => null,
                };
                $this->auditoria->registrar('seguridad', $accion.'_documento_personalizado', $tipo, $antes, $despues);

                return $tipo;
            });

        return $accion === 'eliminar'
            ? redirect()->route('sistema.documentos')->with('ok', 'Documento eliminado.')
            : redirect()->route('sistema.documentos.personalizados.editar', $destino)->with('ok', 'Cambios guardados.');
    }

    private function generar(Request $request, string $tipo)
    {
        $datos = $request->validate(['colaborador' => ['nullable', 'string', 'max:20']]);
        $registro = DB::transaction(function () use ($request, $tipo, $datos) {
            $this->seguridad->bloquear();
            $usuario = $request->user()->fresh();
            abort_unless(app(Permisos::class)->esSuperadministrador($usuario), 403);
            $documento = $this->documentos->buscar($tipo);
            abort_unless($documento['activo'], 409, 'El documento está desactivado.');
            $vigente = $this->formatos->vigente($tipo);
            abort_unless($vigente->id, 409, 'Publica una versión antes de generar el PDF.');
            $config = json_decode($vigente->configuracion, true, flags: JSON_THROW_ON_ERROR);
            $colaborador = null;
            if ($this->requiereColaborador($config)) {
                $codigo = validator($datos, ['colaborador' => ['required']])->validate()['colaborador'];
                $colaborador = $this->documentos->colaborador($usuario, $codigo);
            }
            $registro = (string) Str::uuid();
            $identidad = app(IdentidadEmpresa::class)->datos();
            $variables = $this->documentos->variables($identidad, $usuario->name, $colaborador);
            $fecha = now()->toIso8601String();
            DB::table('documento_versiones_emitidas')->insert([
                'tipo' => $tipo, 'registro' => $registro, 'formato_id' => $vigente->id, 'created_at' => now(),
                'identidad' => json_encode(compact('identidad', 'variables', 'fecha'), JSON_THROW_ON_ERROR),
            ]);
            $this->auditoria->registrar('seguridad', 'emitir_documento_personalizado', $tipo, null, [
                'registro' => $registro, 'version' => $vigente->id,
            ]);

            return $registro;
        });

        return redirect()->route('sistema.documentos.personalizados.descargar', [$tipo, $registro]);
    }

    public function descargar(Request $request, string $tipo, string $registro)
    {
        $this->documentos->buscar($tipo);
        abort_unless(Str::isUuid($registro), 404);
        $emision = DB::table('documento_versiones_emitidas')->where(compact('tipo', 'registro'))->firstOrFail();
        $captura = json_decode($emision->identidad, true, flags: JSON_THROW_ON_ERROR);
        if ($codigo = $captura['variables']['codigo']) {
            // Reevaluar el acceso aunque los valores impresos provengan de la emisión.
            $this->documentos->colaborador($request->user(), $codigo);
        }
        $configuracion = DB::table('documento_formatos')->where('tipo', $tipo)->where('id', $emision->formato_id)->value('configuracion');
        abort_unless($configuracion !== null, 404);
        $formato = $this->formatos->fusionar($tipo, $configuracion, $captura['identidad']);
        $variables = $captura['variables'];

        return PdfDocumento::descargar(view('documentos.visual', [
            'formato' => $formato, 'tipoDocumento' => $tipo, 'referencia' => 'Documento '.$registro,
            'datos' => $variables, 'fechaDocumento' => Carbon::parse($captura['fecha'])->setTimezone($captura['identidad']['zona_horaria'])->format('d/m/Y'),
            'firmantes' => [$variables['responsable'], $variables['colaborador']], 'portatil' => true,
        ]), 'documento-'.$registro);
    }

    private function requiereColaborador(array $config): bool
    {
        return collect($config['visual']['bloques'] ?? [])->contains(
            fn ($bloque) => in_array($bloque['campo'] ?? null, ['colaborador', 'codigo', 'puesto', 'region'], true)
        );
    }

    private function clave(Request $request): string
    {
        return $request->validate(['current_password' => ['required', 'string', 'max:255']])['current_password'];
    }

    private function metadatos(Request $request): array
    {
        return $request->validate([
            'nombre' => ['required', 'string', 'max:120', 'not_regex:/[<>]/u'],
            'descripcion' => ['nullable', 'string', 'max:600', 'not_regex:/[<>]/u'],
            'papel' => ['required', Rule::in(array_keys(DisenoDocumento::PAPELES))],
        ]);
    }
}
