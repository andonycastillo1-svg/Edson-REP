<?php

namespace Tests\Feature;

use App\Models\AsignacionVehiculo;
use App\Models\Bodega;
use App\Models\Colaborador;
use App\Models\Inventario;
use App\Models\Operacion;
use App\Models\Producto;
use App\Models\Region;
use App\Models\Role;
use App\Models\User;
use App\Models\Vehiculo;
use App\Services\FormatosDocumento;
use App\Sistema\Ajustes;
use App\Sistema\Campo;
use App\Sistema\IdentidadEmpresa;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\RefreshDatabase;
use Tests\TestCase;

class AutogestionEmpresarialTest extends TestCase
{
    use RefreshDatabase;

    private User $administrador;
    private Bodega $central;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['app.name' => 'Edson-REP']);
        foreach ([1 => 'Administrador', 2 => 'Almacenista', 3 => 'Supervisor', 4 => 'Recursos Humanos'] as $id => $nombre) {
            DB::table('roles')->insert(compact('id', 'nombre'));
        }
        $this->administrador = User::factory()->create(['role_id' => 1]);
        DB::table('sistema_superadministradores')->insert(['user_id' => $this->administrador->id, 'activo' => true]);
        $this->central = Bodega::create(['nombre' => 'Central QA', 'tipo' => 'Principal']);
        $this->actingAs($this->administrador);
    }

    public function test_el_primer_acceso_es_neutral_y_solo_solicita_la_empresa_al_superadministrador(): void
    {
        $this->post(route('logout'));
        $this->get(route('login'))->assertOk()->assertSee('Edson-REP')->assertSee('img/logo.png')
            ->assertDontSee('NetSolutions')->assertDontSee('GNS')->assertDontSee('ui-acceso-empresa');
        $this->assertNull(app(IdentidadEmpresa::class)->valor('empresa'));
        $operador = User::factory()->create(['role_id' => 2]);
        $this->post(route('login'), ['email' => $operador->email, 'password' => 'password'])
            ->assertRedirect(route('dashboard'));
        $this->post(route('logout'));
        $credenciales = ['email' => $this->administrador->email, 'password' => 'password'];
        $this->post(route('login'), $credenciales)->assertRedirect(route('sistema.asistente'));
        $this->get(route('sistema.asistente'))->assertOk()->assertSee('Configura el nombre comercial')
            ->assertSee('Sin configurar')->assertDontSee('NetSolutions');
        $this->assertDatabaseMissing('sistema_ajustes', ['clave' => 'general']);

        $this->put(route('sistema.parametros.guardar'), ['empresa' => 'Comercial Sierra', 'nombre' => 'Mi inventario'])
            ->assertSessionHasNoErrors();
        $this->post(route('logout'));
        $this->get(route('login'))->assertOk()->assertSee('Comercial Sierra')->assertSee('Mi inventario');
        $this->post(route('login'), $credenciales)->assertRedirect(route('dashboard'));
        $this->get(route('sistema.empresa'))->assertOk()->assertSee('Inicio de Comercial Sierra');
    }

    public function test_las_hojas_neutrales_y_las_plantillas_heredadas_respetan_la_identidad_de_cada_emision(): void
    {
        Storage::fake('documentos');
        $documentos = app(FormatosDocumento::class);
        $icono = 'data:image/png;base64,'.base64_encode(file_get_contents(public_path('img/logo.png')));
        foreach (array_keys(FormatosDocumento::TIPOS) as $tipo) {
            $base = $documentos->fusionar($tipo, null);
            $this->assertSame('Edson-REP', $base['empresa']);
            $this->assertSame($icono, $base['logo_uri']);
            $this->get(route('sistema.documentos.version', [$tipo, 0]))->assertOk()
                ->assertSee('Edson-REP')->assertDontSee('NetSolutions')->assertDontSee('Net Solutions');
        }
        $neutral = $documentos->emitir('asignacion', 'sin-empresa');
        $this->assertStringContainsString('responsable ante la empresa', $neutral['condiciones']);
        $this->assertTrue($neutral['predeterminado']);
        $this->assertSame('Edson-REP', $documentos->identidadVehiculo('vehiculo-asignacion', '99')['empresa']);
        $documentos->fijarIdentidadVehiculo('vehiculo-asignacion', '99');

        $ruta = route('sistema.parametros.guardar');
        $this->put($ruta, ['empresa' => 'Primera', 'razon_social' => 'Primera S.A.', 'direccion' => 'Avenida 1',
            'logo' => UploadedFile::fake()->image('primera.png')])->assertSessionHasNoErrors();
        $base = $documentos->fusionar('asignacion', null);
        $this->post(route('sistema.documentos.publicar', 'asignacion'), [
            'empresa' => $base['empresa'], 'condiciones' => str_replace("\n", "\r\n", $base['condiciones']),
            'titulo' => 'Entrega personalizada', 'firma_1' => 'Entrega', 'firma_2' => 'Recibe',
            'distribucion' => 'compacta', 'ancho_logo' => 64, 'current_password' => 'password',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $primera = $documentos->emitir('asignacion', 'primera');
        $this->assertSame('Primera', $primera['empresa']);
        $this->assertSame('Avenida 1', $primera['identidad']['direccion']);
        $this->assertStringContainsString('ante Primera S.A.', $primera['condiciones']);
        $this->assertNotSame($icono, $primera['logo_uri']);

        $this->put($ruta, ['empresa' => 'Segunda', 'razon_social' => 'Segunda S.A.', 'quitar_logo' => true])
            ->assertSessionHasNoErrors();
        $segunda = $documentos->emitir('asignacion', 'segunda');
        $this->assertSame('Entrega personalizada', $segunda['titulo']);
        $this->assertSame('Segunda', $segunda['empresa']);
        $this->assertStringContainsString('ante Segunda S.A.', $segunda['condiciones']);
        $this->assertSame($icono, $segunda['logo_uri']);
        $this->assertSame($neutral, $documentos->emitido('asignacion', 'sin-empresa'));
        $this->assertSame($primera, $documentos->emitir('asignacion', 'primera'));
        $this->assertSame('Edson-REP', $documentos->identidadVehiculo('vehiculo-asignacion', '99')['empresa']);
        $this->assertDatabaseCount('documento_versiones_emitidas', 4);
    }

    public function test_las_versiones_anteriores_sin_logo_conservan_el_recurso_original_y_su_texto(): void
    {
        $documentos = app(FormatosDocumento::class);
        $datos = json_encode(['empresa' => 'Empresa anterior', 'moneda' => 'HNL'], JSON_THROW_ON_ERROR);
        foreach (['sin-identidad' => null, 'con-identidad' => $datos] as $registro => $identidad) {
            DB::table('documento_versiones_emitidas')->insert(compact('registro', 'identidad') + [
                'tipo' => 'asignacion', 'created_at' => now(),
            ]);
        }
        $anterior = $documentos->emitido('asignacion', 'sin-identidad');
        $this->assertStringContainsString('ante Grupo Net Solutions', $anterior['condiciones']);
        $this->assertFalse($anterior['predeterminado']);
        $this->assertSame('data:image/png;base64,'.base64_encode(file_get_contents(resource_path('documentos/historico/logo.png'))), $anterior['logo_uri']);
        $configurada = $documentos->emitido('asignacion', 'con-identidad');
        $this->assertSame('Empresa anterior', $configurada['empresa']);
        $this->assertSame('HNL', $configurada['moneda']);
        $this->assertSame($anterior['logo_uri'], $configurada['logo_uri']);
        $this->assertNotSame($anterior['logo_uri'], $documentos->fusionar('asignacion', null)['logo_uri']);
        $this->assertDatabaseHas('documento_versiones_emitidas', ['registro' => 'con-identidad', 'identidad' => $datos]);
    }

    public function test_identidad_archivos_versiones_y_auditoria_se_conservan_al_publicar_o_restaurar(): void
    {
        Storage::fake('documentos');
        $documentos = app(FormatosDocumento::class);
        DB::table('documento_versiones_emitidas')->insert(['tipo' => 'traslado', 'registro' => 'legado', 'created_at' => now()]);
        $datos = [
            'empresa' => 'Taller Operativo Demo', 'razon_social' => 'Taller Demo S.A.', 'pais' => 'Honduras', 'moneda' => 'HNL',
            'zona_horaria' => 'America/Tegucigalpa', 'direccion' => 'Zona industrial de prueba', 'identificacion_tributaria' => 'RTN de prueba',
        ];
        $this->get(route('sistema.empresa'))->assertOk()->assertSee('Nombre comercial');
        $this->put(route('sistema.parametros.guardar'), $datos + ['logo' => UploadedFile::fake()->image('marca.png', 128, 64)])
            ->assertSessionHasNoErrors();
        $this->get(route('sistema.logo'))->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get(route('sistema.empresa'))->assertSee('Taller Operativo Demo')->assertSee(route('sistema.logo'), false);
        $this->assertSame('Grupo NetSolutions', $documentos->emitir('traslado', 'legado')['empresa']);
        $inicial = $documentos->emitir('traslado', 'nuevo');
        $this->assertSame('Taller Operativo Demo', $inicial['empresa']);
        $this->assertSame('HNL', $inicial['moneda']);
        // La primera asignación se creó antes de que se guardaran versiones.
        Vehiculo::create(['vin' => 'VIN-DE-PRUEBA', 'placa' => 'PLACA-QA', 'marca' => 'Marca QA', 'modelo' => 'Modelo QA']);
        Colaborador::create(['codigo' => 'C01', 'nombre' => 'Ana de prueba', 'puesto' => 'Técnica', 'estado' => 'Activo']);
        $anterior = AsignacionVehiculo::create(['vehiculo_vin' => 'VIN-DE-PRUEBA', 'colaborador_codigo' => 'C01', 'fecha_inicio' => today(), 'activa' => true]);
        $documentos->fijarIdentidadVehiculo('vehiculo-asignacion', '2');
        $this->assertStringStartsWith('data:image/png;base64,', $inicial['logo_uri']);

        $base = ['empresa' => 'Plantilla demo', 'firma_1' => 'Entrega', 'firma_2' => 'Recibe',
            'distribucion' => 'compacta', 'ancho_logo' => 64, 'current_password' => 'password'];
        $publicar = route('sistema.documentos.publicar', 'traslado');
        $this->post($publicar, $base + ['titulo' => 'Versión original QA'])->assertSessionHasNoErrors();
        $primera = DB::table('documento_formatos')->value('id');
        $documentos->emitir('traslado', 'v1');
        $this->post($publicar, $base + ['titulo' => 'Versión posterior QA'])->assertSessionHasNoErrors();
        $documentos->emitir('traslado', 'v2');

        $this->put(route('sistema.parametros.guardar'), ['empresa' => 'Nueva marca Demo', 'quitar_logo' => true])
            ->assertSessionHasNoErrors();
        $this->assertSame($inicial, $documentos->emitir('traslado', 'nuevo'));
        $this->assertSame('Plantilla demo', $documentos->emitir('traslado', 'plantilla-personalizada')['empresa']);
        $this->assertSame('Taller Operativo Demo', $documentos->identidadVehiculo('vehiculo-asignacion', '2')['empresa']);
        $this->assertSame('Grupo NetSolutions', $documentos->identidadVehiculo('vehiculo-asignacion', (string) $anterior->id)['empresa']);
        $this->get(route('sistema.documentos.version', ['traslado', $primera]))->assertOk()->assertSee('Versión original QA');
        $this->get(route('sistema.documentos.version', ['asignacion', $primera]))->assertNotFound();
        $restaurar = route('sistema.documentos.restaurar', ['traslado', $primera]);
        $this->postJson($restaurar, ['current_password' => 'incorrecta'])->assertUnprocessable();
        $this->post($restaurar, ['current_password' => 'password'])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('documento_formatos', 3);
        $this->assertSame('Versión posterior QA', $documentos->emitido('traslado', 'v2')['titulo']);
        $this->assertSame('Versión original QA', $documentos->emitir('traslado', 'restaurado')['titulo']);
        $this->get(route('sistema.auditoria', ['registro' => 'traslado']))->assertOk()->assertViewHas('eventos',
            fn ($eventos) => $eventos->count() === 3 && $eventos->every(fn ($evento) => $evento->registro === 'traslado'));
    }

    public function test_el_asistente_reanuda_sin_duplicar_y_respeta_instalaciones_configuradas(): void
    {
        $ruta = route('sistema.asistente');
        $this->get($ruta)->assertOk()->assertSee('Empresa');
        $this->postJson(route('sistema.asistente.guardar', 3), [])->assertNotFound();
        $this->post(route('sistema.asistente.guardar', 1), [
            'empresa' => 'Implementación QA', 'razon_social' => 'Implementación QA, S.A.', 'pais' => 'Guatemala',
            'moneda' => 'GTQ', 'zona_horaria' => 'America/Guatemala',
        ])->assertRedirect(route('sistema.asistente', ['paso' => 2]));
        $this->get($ruta)->assertOk()->assertSee('Primera región');
        for ($i = 0; $i < 2; $i++) {
            $this->post(route('sistema.asistente.guardar', 2), ['region' => 'Región piloto', 'bodega' => 'Central QA'])
                ->assertRedirect(route('sistema.asistente', ['paso' => 3]));
        }
        $this->assertDatabaseCount('bodegas', 1);
        $this->assertDatabaseHas('regiones', ['nombre' => 'Región piloto', 'activa' => true]);
        $this->assertSame(1, Region::where('nombre', 'Región piloto')->count());
        $this->get($ruta)->assertOk()->assertSee('Administrar cuentas y roles');
        $this->post(route('sistema.asistente.guardar', 3), [])->assertRedirect();
        $this->post(route('sistema.asistente.guardar', 4), ['stock_minimo' => 21])->assertRedirect();
        $this->get($ruta)->assertOk()->assertSee('Finalizar configuración');
        $this->post(route('sistema.asistente.guardar', 5))->assertRedirect(route('sistema.configuracion'));
        $this->assertDatabaseCount('users', 1);
        $this->get($ruta)->assertNotFound();
        $this->get(route('sistema.configuracion'))->assertOk()->assertDontSee('Abrir configuración inicial');
        $ajustes = app(Ajustes::class);
        $this->assertSame(21, $ajustes->general('stock_minimo'));

        DB::table('sistema_ajustes')->where('clave', 'asistente_inicial')->delete();
        $this->get($ruta)->assertNotFound();
        $this->actingAs(User::factory()->create(['role_id' => 2]))->get($ruta)->assertForbidden();
    }

    public function test_bodegas_y_productos_inactivos_se_restringen_en_altas_y_conservan_su_historial(): void
    {
        $bodega = Bodega::create(['nombre' => 'Bodega retirada QA', 'tipo' => 'Regional']);
        $producto = Producto::create(['codigo' => 'PR-QA-RETIRADO', 'nombre' => 'Artículo retirado QA']);
        $stock = Inventario::create(['producto_codigo' => $producto->codigo, 'bodega_id' => $bodega->id, 'cantidad' => 3]);
        $estadoBodega = route('sistema.vigencia.cambiar', ['bodegas', $bodega]);
        $this->patchJson($estadoBodega, ['activo' => false])->assertUnprocessable()->assertJsonValidationErrors('activo');
        $this->assertSame(3, (int) $stock->fresh()->cantidad);
        $stock->update(['cantidad' => 0]);
        $this->patch($estadoBodega, ['activo' => false])->assertSessionHasNoErrors();
        $this->get(route('sistema.vigencia', ['catalogo' => 'bodegas']))->assertOk()->assertDontSee($bodega->nombre);
        $this->get(route('sistema.vigencia', ['catalogo' => 'bodegas', 'estado' => 'inactivos']))->assertOk()->assertSee($bodega->nombre);
        $this->get(route('admin.bodegas.show', $bodega))->assertOk()->assertSee($bodega->nombre);
        $this->get(route('admin.usuarios.create'))->assertOk()->assertDontSee($bodega->nombre);
        $this->postJson(route('admin.usuarios.store'), [
            'name' => 'Almacenista QA', 'email' => 'almacenista@example.test', 'password' => 'Ejemplo-Operativo-22!',
            'password_confirmation' => 'Ejemplo-Operativo-22!', 'bodega_id' => $bodega->id, 'role_id' => 2,
        ])->assertUnprocessable()->assertJsonValidationErrors('bodega_id');

        $estadoProducto = route('sistema.vigencia.cambiar', ['productos', $producto]);
        $this->patch($estadoProducto, ['activo' => false])->assertSessionHasNoErrors();
        $this->get(route('admin.compras.create'))->assertOk()->assertDontSee($producto->codigo);
        $this->postJson(route('admin.compras.store'), [
            'fecha_compra' => today()->toDateString(), 'no_factura' => 'QA-1', 'proveedor_tipo' => 'nuevo',
            'proveedor_nombre' => 'Proveedor Demo', 'forma_pago' => 'Al contado', 'producto_tipo' => ['existente'],
            'producto_codigo' => [$producto->codigo], 'cantidad' => [1], 'precio_unitario' => ['1.00'],
        ])->assertUnprocessable();
        $this->assertDatabaseCount('compras', 0);
        $this->assertDatabaseCount('movimientos', 0);
        $this->assertDatabaseHas('inventarios', ['id' => $stock->id, 'producto_codigo' => $producto->codigo, 'bodega_id' => $bodega->id]);
        $this->actingAs(User::factory()->create(['role_id' => 2, 'bodega_id' => $this->central->id]))
            ->patchJson($estadoBodega, ['activo' => true])->assertForbidden();
        $this->actingAs($this->administrador)->patch($estadoBodega, ['activo' => true])->assertSessionHasNoErrors();
        $this->patch($estadoProducto, ['activo' => true])->assertSessionHasNoErrors();
        $this->assertTrue($bodega->fresh()->activo);
        $this->assertTrue($producto->fresh()->activo);
    }

    public function test_traslado_abierto_impide_desactivar_su_bodega_y_conserva_la_operacion(): void
    {
        $bodega = Bodega::create(['nombre' => 'Destino en preparación', 'tipo' => 'Regional']);
        $traslado = Operacion::create([
            'tipo' => Operacion::TIPO_TRASLADO, 'estado' => Operacion::ESTADO_PENDIENTE,
            'bodega_origen_id' => $this->central->id, 'bodega_destino_id' => $bodega->id, 'creado_por' => $this->administrador->id,
        ]);
        $ruta = route('sistema.vigencia.cambiar', ['bodegas', $bodega]);
        $this->patchJson($ruta, ['activo' => false])->assertUnprocessable()->assertJsonValidationErrors('activo')
            ->assertSee('traslados pendientes');
        $this->assertTrue($bodega->fresh()->activo);
        $this->putJson(route('sistema.parametros.guardar'), ['moneda' => 'USD'])->assertUnprocessable()->assertJsonValidationErrors('moneda');
        $traslado->update(['estado' => Operacion::ESTADO_RECHAZADO]);
        $this->patch($ruta, ['activo' => false])->assertSessionHasNoErrors();
        $this->assertFalse($bodega->fresh()->activo);
        $this->assertSame($bodega->id, $traslado->fresh()->bodegaDestino->id);
        $this->assertDatabaseCount('movimientos', 0);
    }

    public function test_roles_regiones_y_responsables_inactivos_respetan_filtros_y_dependencias(): void
    {
        $rol = Role::create(['nombre' => 'Rol de pruebas retirado', 'ambito_operativo' => 2, 'activo' => false]);
        $region = Region::create(['nombre' => 'Región retirada QA', 'activa' => false]);
        $archivado = User::factory()->create(['role_id' => 2, 'acceso_activo' => false]);
        $ruta = route('sistema.notificaciones.guardar', 'stock_bajo');
        $this->get(route('admin.usuarios.create'))->assertOk()->assertDontSee($rol->nombre)->assertDontSee($region->nombre);
        $this->get(route('sistema.seguridad', ['estado_rol' => 'inactivos']))->assertOk()->assertSee($rol->nombre);
        $this->get(route('flujo.catalogos', ['estado_region' => 'inactivos']))->assertOk()->assertSee($region->nombre);
        $this->postJson(route('admin.usuarios.store'), [
            'name' => 'Prueba', 'email' => 'prueba@example.test', 'role_id' => $rol->id, 'bodega_id' => $this->central->id,
            'password' => '12345678', 'password_confirmation' => '12345678',
        ])->assertUnprocessable()->assertJsonValidationErrors('role_id');
        $this->putJson($ruta, ['activo' => true, 'usuarios' => [$archivado->id]])->assertUnprocessable()->assertJsonValidationErrors('usuarios');
        $this->putJson($ruta, ['activo' => true, 'roles' => [$rol->id]])->assertUnprocessable()->assertJsonValidationErrors('roles');

        $resp = User::factory()->create(['role_id' => 2, 'bodega_id' => $this->central->id]);
        app(Ajustes::class)->guardar('general', ['responsable_central_id' => $resp->id], 'parametros');
        $this->putJson(route('sistema.usuario.estado', $resp), ['activo' => false, 'current_password' => 'password'])
            ->assertUnprocessable()->assertJsonValidationErrors('activo');
        $this->assertTrue($resp->fresh()->acceso_activo);
        $this->putJson(route('sistema.rol.actualizar', 2), ['nombre' => 'Almacenista', 'activo' => false, 'current_password' => 'password'])
            ->assertUnprocessable()->assertJsonValidationErrors('activo');
        $this->put(route('sistema.rol.actualizar', $rol), ['nombre' => $rol->nombre, 'activo' => true, 'current_password' => 'password'])
            ->assertSessionHasNoErrors();
        $this->assertTrue($rol->fresh()->activo);
    }

    public function test_busqueda_personalizada_respeta_valores_historicos_y_accesos_de_lectura(): void
    {
        $otra = Bodega::create(['nombre' => 'Almacén de prueba', 'tipo' => 'Regional']);
        $campo = Campo::create([
            'modulo' => 'bodegas', 'clave' => 'centro_costos', 'etiqueta' => 'Centro de costos', 'tipo' => 'lista', 'activo' => true,
            'tabla' => true, 'buscar' => true, 'permiso_lectura' => 'sistema.parametros',
        ]);
        $opcion = $campo->opciones()->create(['etiqueta' => 'Década anterior', 'activo' => false, 'orden' => 0]);
        DB::table('sistema_campo_valores')->insert([
            'campo_id' => $campo->id, 'registro' => (string) $otra->id, 'valor' => json_encode($opcion->id), 'busqueda' => (string) $opcion->id,
        ]);
        $consulta = route('sistema.datos.lista', ['modulo' => 'bodegas', 'q' => 'Decada']);
        $this->get($consulta)->assertOk()->assertSee($otra->nombre)->assertDontSee($this->central->nombre);
        $this->get(route('sistema.datos.ficha', ['bodegas', $otra]))->assertOk()->assertSee('Década anterior');
        $this->actingAs(User::factory()->create(['role_id' => 2, 'bodega_id' => $otra->id]))
            ->get($consulta)->assertOk()->assertDontSee($otra->nombre);
    }

    public function test_oculta_solo_el_enlace_lateral_y_preserva_sus_rutas_y_los_modulos(): void
    {
        $this->get(route('sistema.configuracion'))->assertOk()->assertDontSeeText('Datos de los módulos')->assertSeeText('Configuración del sistema');
        $this->get(route('sistema.datos'))->assertOk();
        $operador = User::factory()->create(['role_id' => 2, 'bodega_id' => $this->central->id]);
        $this->actingAs($operador)->get(route('dashboard'))->assertRedirect(route('operador.dashboard'));
        DB::table('sistema_permisos_usuario')->insert(['user_id' => $operador->id, 'permiso' => 'panel.consultar', 'permitido' => false]);
        $this->actingAs($operador->fresh())->get(route('dashboard'))->assertRedirect(route('sistema.datos'));
        $this->get(route('sistema.datos'))->assertOk();
        $this->get(route('operador.bodegas.index'))->assertOk()->assertDontSeeText('Datos de los módulos');
    }
}
