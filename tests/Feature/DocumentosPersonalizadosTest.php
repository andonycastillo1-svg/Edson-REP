<?php

namespace Tests\Feature;

use App\Models\Colaborador;
use App\Models\User;
use App\Services\DisenoDocumento;
use App\Services\DocumentosPersonalizados;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Support\RefreshDatabase;
use Tests\TestCase;

class DocumentosPersonalizadosTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        DB::table('roles')->insert(['id' => 1, 'nombre' => 'Administrador']);
        $usuario = User::factory()->create(['role_id' => 1]);
        DB::table('sistema_superadministradores')->insert(['user_id' => $usuario->id, 'activo' => true]);
        $this->actingAs($usuario);
    }

    private function formulario(array $cambios = []): array
    {
        return $cambios + ['nombre' => 'Constancia', 'descripcion' => 'Constancia de inventario', 'papel' => 'a4', 'current_password' => 'password'];
    }

    private function crear(): string
    {
        $respuesta = $this->post(route('sistema.documentos.personalizados.guardar'), $this->formulario())
            ->assertSessionHasNoErrors()->assertRedirect();
        $tipo = DB::table('sistema_ajustes')->where('clave', 'like', 'documento.personalizado.%')->value('clave');
        $tipo = str_replace('documento.personalizado.', '', $tipo);
        $respuesta->assertRedirect(route('sistema.documentos.editor', $tipo));

        return $tipo;
    }

    private function accion(string $tipo, string $accion): string
    {
        return route('sistema.documentos.personalizados.accion', [$tipo, $accion]);
    }

    private function diseno(string $tipo, bool $colaborador = false): array
    {
        $servicio = app(DisenoDocumento::class);
        $catalogo = $servicio->catalogo($tipo);
        $diseno = $servicio->inicial($tipo);
        $diseno['bloques'][] = ['campo' => $colaborador ? 'colaborador' : 'razon_social'] + $catalogo['campo']['bloque'];
        $diseno['bloques'][] = $catalogo['fecha']['bloque'];
        $diseno['bloques'][] = $catalogo['tabla']['bloque'];
        $imagen = UploadedFile::fake()->image('demo.jpg', 50, 25);
        $diseno['bloques'][] = ['imagen' => 'data:image/jpeg;base64,'.base64_encode(file_get_contents($imagen->getRealPath()))] + $catalogo['imagen']['bloque'];
        $revision = app(DocumentosPersonalizados::class)->buscar($tipo)['revision'];

        return compact('diseno', 'revision') + ['base' => 0, 'current_password' => 'password'];
    }

    public function test_personalizado_publica_emite_y_conserva_version_y_datos_historicos(): void
    {
        $this->get(route('sistema.documentos'))->assertOk()->assertSee('+ Crear documento');
        $tipo = $this->crear();
        $editor = route('sistema.documentos.editor', $tipo);
        $this->get($editor)->assertOk()->assertSee('Constancia')->assertSee('Campo dinámico');
        $colaborador = Colaborador::create(['codigo' => 'C-01', 'nombre' => 'Persona original', 'puesto' => 'Técnico', 'estado' => 'Activo']);

        $datos = $this->diseno($tipo, true);
        $this->postJson($editor.'/borrador', $datos)->assertOk();
        $this->postJson($editor.'/muestra', $datos)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertDatabaseCount('documento_formatos', 0);
        $this->assertDatabaseCount('documento_versiones_emitidas', 0);

        $version = $this->postJson($editor.'/publicar', $datos)->assertOk()->json('version');
        $this->postJson($this->accion($tipo, 'generar'))->assertUnprocessable()->assertJsonValidationErrors('colaborador');
        $respuesta = $this->post($this->accion($tipo, 'generar'), ['colaborador' => $colaborador->codigo])->assertRedirect();
        $emision = DB::table('documento_versiones_emitidas')->sole();
        $url = route('sistema.documentos.personalizados.descargar', [$tipo, $emision->registro]);
        $respuesta->assertRedirect($url);
        $pdf = $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $colaborador->update(['nombre' => 'Persona actual']);
        $this->post($this->accion($tipo, 'editar'), $this->formulario(['nombre' => 'Constancia nueva', 'papel' => 'legal']))
            ->assertSessionHasNoErrors()->assertRedirect();
        $datos['base'] = $version;
        $this->postJson($editor.'/publicar', $datos)->assertUnprocessable()->assertJsonValidationErrors('base');
        $datos['revision'] = app(DocumentosPersonalizados::class)->buscar($tipo)['revision'];
        $nueva = $this->postJson($editor.'/publicar', $datos)->assertOk()->json('version');
        $this->post($this->accion($tipo, 'generar'), ['colaborador' => $colaborador->codigo])->assertRedirect();

        $this->get(route('sistema.documentos.version', [$tipo, $version]))->assertOk()->assertSee('size: a4')->assertDontSee('Constancia nueva');
        $this->get(route('sistema.documentos.version', [$tipo, $nueva]))->assertOk()->assertSee('size: legal')->assertSee('Constancia nueva');
        $capturas = DB::table('documento_versiones_emitidas')->pluck('identidad', 'formato_id');
        $this->assertSame('Persona original', json_decode($capturas[$version], true)['variables']['colaborador']);
        $this->assertSame('Persona actual', json_decode($capturas[$nueva], true)['variables']['colaborador']);
        $this->get($url)->assertOk();

        $this->postJson($this->accion($tipo, 'eliminar'), ['current_password' => 'password'])
            ->assertUnprocessable()->assertJsonValidationErrors('documento');
        $this->post($this->accion($tipo, 'estado'), ['activo' => false, 'current_password' => 'password'])->assertRedirect();
        $this->post($this->accion($tipo, 'estado'), ['activo' => false, 'current_password' => 'password'])->assertRedirect();
        $this->get($editor)->assertConflict();
        $this->post($this->accion($tipo, 'generar'))->assertConflict();
        $this->get($url)->assertOk();
        $this->post($this->accion($tipo, 'estado'), ['activo' => true, 'current_password' => 'password'])->assertRedirect();
        $this->get($editor)->assertOk();
        $this->assertDatabaseCount('movimientos', 0);
        $this->assertDatabaseCount('asignaciones_inventarios', 0);
    }

    public function test_personalizado_duplica_y_elimina_borrador_sin_tocar_el_original(): void
    {
        $tipo = $this->crear();
        $this->postJson(route('sistema.documentos.editor.accion', [$tipo, 'borrador']), $this->diseno($tipo))->assertOk();

        $respuesta = $this->post($this->accion($tipo, 'duplicar'), ['current_password' => 'password'])->assertRedirect();
        $this->get($respuesta->headers->get('Location'))->assertOk()->assertSee('Constancia (copia)');
        $copia = str($respuesta->headers->get('Location'))->afterLast('/')->toString();
        $this->get(route('sistema.documentos.editor', $copia))->assertOk()->assertViewHas('borrador');

        $this->post($this->accion($copia, 'eliminar'), ['current_password' => 'password'])->assertRedirect(route('sistema.documentos'));
        $this->get(route('sistema.documentos.editor', $copia))->assertNotFound();
        $this->get(route('sistema.documentos.editor', $tipo))->assertOk();
        $this->assertDatabaseCount('documento_formatos', 0);
        $this->assertDatabaseMissing('sistema_ajustes', ['clave' => 'borrador.'.$copia.'.'.auth()->id()]);
        $this->assertDatabaseHas('sistema_auditoria', ['accion' => 'eliminar_documento_personalizado', 'registro' => $copia]);
    }

    public function test_tabla_personalizada_usa_el_colaborador_autorizado_y_conserva_su_fecha_de_emision(): void
    {
        $tipo = $this->crear();
        $usuario = auth()->user();
        $editor = route('sistema.documentos.editor', $tipo);
        $disenos = app(DisenoDocumento::class);
        $catalogo = $disenos->catalogo($tipo);
        $datos = $this->diseno($tipo);
        $datos['diseno']['bloques'][] = ['columnas' => [
            ['campo' => 'colaborador', 'etiqueta' => 'Titular de la constancia', 'formato' => 'original'],
            ['campo' => 'fecha_registro', 'etiqueta' => 'Fecha ISO', 'formato' => 'iso'],
        ]] + $catalogo['tabla_datos']['bloque'];
        $version = $this->postJson($editor.'/publicar', $datos)->assertOk()->json('version');
        $this->get(route('sistema.documentos.version', [$tipo, $version]))->assertOk()
            ->assertSee('Titular de la constancia')->assertSee('Ana Campo Demo')->assertSee(now()->format('Y-m-d'));
        $this->postJson($this->accion($tipo, 'generar'), [])->assertUnprocessable()->assertJsonValidationErrors('colaborador');
        $colaborador = Colaborador::create(['codigo' => 'C-03', 'nombre' => 'Persona inicial', 'puesto' => 'Técnico', 'estado' => 'Activo']);
        $url = $this->post($this->accion($tipo, 'generar'), ['colaborador' => $colaborador->codigo])->assertRedirect()
            ->headers->get('Location');
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $emision = json_decode(DB::table('documento_versiones_emitidas')->value('identidad'), true);
        $this->assertSame('Persona inicial', $emision['variables']['colaborador']);
        DB::table('sistema_permisos_usuario')->insert(['user_id' => $usuario->id, 'permiso' => 'colaboradores.consultar', 'permitido' => false]);
        $this->get($url)->assertForbidden();
        $this->post($this->accion($tipo, 'generar'), ['colaborador' => $colaborador->codigo])->assertForbidden();
        $this->assertDatabaseCount('movimientos', 0);
    }

    public function test_personalizado_deniega_campos_imagenes_y_colaboradores_no_autorizados(): void
    {
        $tipo = $this->crear();
        $usuario = auth()->user();
        $editor = route('sistema.documentos.editor', $tipo);
        $datos = $this->diseno($tipo, true);
        $falso = $datos;
        $falso['diseno']['bloques'][4]['campo'] = 'users.password';
        $this->postJson($editor.'/borrador', $falso)->assertUnprocessable();
        $falso = $datos;
        $falso['diseno']['bloques'][7]['imagen'] = 'https://example.invalid/imagen.jpg';
        $this->postJson($editor.'/borrador', $falso)->assertUnprocessable();

        $this->postJson($editor.'/publicar', $datos)->assertOk();
        $colaborador = Colaborador::create(['codigo' => 'C-02', 'nombre' => 'Persona', 'puesto' => 'Técnico', 'estado' => 'Activo']);
        $pdf = $this->post($this->accion($tipo, 'generar'), ['colaborador' => $colaborador->codigo])->assertRedirect()
            ->headers->get('Location');
        DB::table('sistema_permisos_usuario')->insert(['user_id' => $usuario->id, 'permiso' => 'colaboradores.consultar', 'permitido' => false]);
        $this->post($this->accion($tipo, 'generar'), ['colaborador' => $colaborador->codigo])->assertForbidden();
        $this->get($pdf)->assertForbidden();

        $this->actingAs(User::factory()->create(['role_id' => 1]));
        $this->get($editor)->assertForbidden();
        $this->postJson($editor.'/muestra', $datos)->assertForbidden();
        $this->get($pdf)->assertForbidden();
        $this->assertDatabaseCount('documento_versiones_emitidas', 1);
    }
}
