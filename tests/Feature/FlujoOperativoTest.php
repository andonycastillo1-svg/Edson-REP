<?php

namespace Tests\Feature;

use App\Models\AlertaReemplazo;
use App\Models\AsignacionInventario;
use App\Models\Bodega;
use App\Models\Colaborador;
use App\Models\Consolidado;
use App\Models\ConstanciaGerencia;
use App\Models\ImportacionAsignacion;
use App\Models\Inspeccion;
use App\Models\Producto;
use App\Models\Region;
use App\Models\Role;
use App\Models\User;
use App\Services\ExcelAsignaciones;
use App\Services\InventarioStockService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\RefreshDatabase;
use Tests\TestCase;

class FlujoOperativoTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $central;
    private User $regional;
    private User $supervisor;
    private User $coordinador;
    private User $ajeno;
    private Bodega $bodega;
    private Region $norte;
    private Region $sur;
    private int $articulo;

    protected function setUp(): void
    {
        parent::setUp();
        config(['flujo.coordinacion_directa' => false, 'flujo.evidencia_por_costo' => false]);
        $this->withoutVite();
        config(['inventario.seguimiento_unidades' => false]);
        Storage::fake('documentos');
        DB::table('roles')->insert([
            ['id' => 1, 'nombre' => 'Administrador'], ['id' => 2, 'nombre' => 'Almacenista'],
            ['id' => 3, 'nombre' => 'Supervisor'], ['id' => 4, 'nombre' => 'Recursos Humanos'],
        ]);
        $rol = Role::where('ambito_operativo', 5)->sole();
        $this->bodega = Bodega::create(['nombre' => 'Central', 'tipo' => 'Principal']);
        $regional = Bodega::create(['nombre' => 'Sucursal', 'tipo' => 'Regional']);
        $this->admin = User::factory()->create(['role_id' => 1]);
        $this->central = User::factory()->create(['role_id' => 2, 'bodega_id' => $this->bodega->id]);
        $this->regional = User::factory()->create(['role_id' => 2, 'bodega_id' => $regional->id]);
        $this->coordinador = User::factory()->create(['role_id' => $rol->id]);
        $this->ajeno = User::factory()->create(['role_id' => $rol->id]);
        $this->supervisor = User::factory()->create(['role_id' => 3, 'coordinador_id' => $this->coordinador->id]);
        $this->supervisor->almacenistasAsignados()->attach($this->regional);
        $this->norte = Region::create(['nombre' => 'Norte', 'activa' => true]);
        $this->sur = Region::create(['nombre' => 'Sur', 'activa' => true]);
        $this->norte->coordinador()->associate($this->coordinador)->save();
        $this->sur->coordinador()->associate($this->ajeno)->save();
        $this->supervisor->regionesOperativas()->attach([$this->norte->id, $this->sur->id]);
        Colaborador::create(['codigo' => 'COL-001', 'nombre' => 'Técnica norte', 'puesto' => 'Instalación', 'estado' => 'Activo', 'region_id' => $this->norte->id]);
        Colaborador::create(['codigo' => 'COL-002', 'nombre' => 'Técnico sur', 'puesto' => 'Mantenimiento', 'estado' => 'Activo', 'region_id' => $this->sur->id]);
        Producto::create(['codigo' => 'P-001', 'nombre' => 'Arnés QA', 'vida_util_meses' => 2]);
        Producto::create(['codigo' => 'P-002', 'nombre' => 'Casco QA', 'vida_util_meses' => 2]);
        $this->articulo = DB::table('inspeccion_articulos')->insertGetId([
            'seccion' => 'rescate', 'producto_codigo' => 'P-001', 'etiqueta' => 'Arnés', 'maximo' => 20, 'activo' => true,
        ]);
    }

    public function test_coordinacion_por_proceso_historial_respaldo_y_aprobacion_unica(): void
    {
        config(['flujo.coordinacion_directa' => true]);
        $ruta = route('flujo.catalogos.coordinacion');
        $datos = $this->datosInspeccion();
        $regla = ['region_id' => $this->norte->id, 'proceso_id' => $datos['proceso_id'], 'coordinador_id' => $this->ajeno->id];
        $cambio = $regla + ['responsable_actual' => $this->coordinador->id];
        $this->actingAs($this->supervisor)->postJson($ruta, $cambio)->assertForbidden();
        $this->actingAs($this->admin)->postJson($ruta, $cambio)->assertJsonValidationErrors('confirmar_coordinacion');
        $this->post($ruta, $cambio + ['confirmar_coordinacion' => 1])->assertSessionHasNoErrors();
        $this->get(route('flujo.catalogos'))->assertOk()->assertSee('Coordinación por región y proceso');
        $captura = route('flujo.inspecciones.store');
        $this->actingAs($this->supervisor)->post($captura, $datos + ['coordinador_id' => $this->coordinador->id])->assertSessionHasNoErrors();
        $primero = Consolidado::sole();
        $this->assertSame($this->ajeno->id, $primero->coordinador_id);
        $this->assertSame($this->ajeno->id, Inspeccion::sole()->coordinador_id);
        $otro = DB::table('procesos_inspeccion')->where('id', '!=', $datos['proceso_id'])->value('id');
        $this->post($captura, ['proceso_id' => $otro] + $this->datosInspeccion())->assertSessionHasNoErrors();
        $this->assertSame($this->coordinador->id, Consolidado::latest('id')->first()->coordinador_id);
        $this->actingAs($this->admin)->post($ruta, [
            'coordinador_id' => $this->coordinador->id, 'responsable_actual' => $this->ajeno->id, 'confirmar_coordinacion' => 1,
        ] + $regla)->assertSessionHasNoErrors();
        $this->actingAs($this->supervisor)->post($captura, $this->datosInspeccion())->assertSessionHasNoErrors();
        $this->assertSame($this->coordinador->id, Inspeccion::latest('id')->first()->coordinador_id);
        $this->assertSame($this->ajeno->id, $primero->fresh()->coordinador_id);
        $this->assertSame(2, DB::table('sistema_auditoria')->where('accion', 'coordinacion_proceso')->count());
        $aprobar = route('flujo.consolidados.transicion', [$primero, 'aprobar']);
        $version = ['version' => $primero->eventos()->max('id')];
        $this->actingAs($this->coordinador)->postJson($aprobar, $version)->assertNotFound();
        $this->actingAs($this->ajeno)->post($aprobar, $version)->assertSessionHasNoErrors();
        $this->postJson($aprobar, $version)->assertUnprocessable();
        $this->assertSame(1, $primero->eventos()->where('accion', 'aprobar')->count());
        DB::table('sistema_permisos_usuario')->insert([
            'user_id' => $this->coordinador->id, 'permiso' => 'flujo.revisar', 'permitido' => false,
        ]);
        $this->actingAs($this->supervisor)->postJson($captura, $this->datosInspeccion())->assertJsonValidationErrors('region_id');
        $this->assertDatabaseCount('inspecciones', 3);
        $this->get(route('flujo.inspecciones.index', ['q' => 'Arnés', 'coordinador' => $this->ajeno->id]))
            ->assertOk()->assertViewHas('inspecciones', fn ($p) => $p->total() === 1);
    }

    public function test_corte_separa_responsables_de_una_region_y_bloquea_regla_revocada(): void
    {
        $datos = $this->datosInspeccion();
        $this->actingAs($this->admin)->post(route('flujo.catalogos.coordinacion'), [
            'region_id' => $this->norte->id, 'proceso_id' => $datos['proceso_id'], 'coordinador_id' => $this->ajeno->id,
            'responsable_actual' => $this->coordinador->id, 'confirmar_coordinacion' => 1,
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->supervisor)->post(route('flujo.inspecciones.store'), $datos)->assertSessionHasNoErrors();
        $otro = DB::table('procesos_inspeccion')->where('id', '!=', $datos['proceso_id'])->value('id');
        $this->post(route('flujo.inspecciones.store'), ['proceso_id' => $otro] + $this->datosInspeccion())->assertSessionHasNoErrors();
        $corte = \App\Models\CorteRequerimiento::create(['nombre' => 'Corte mixto', 'operador_id' => $this->central->id,
            'desde' => today(), 'hasta' => today()]);
        $corte->inspecciones()->attach(Inspeccion::pluck('id'), ['anterior' => false]);
        $resumen = app(\App\Services\CortesRequerimientos::class)->vistaPrevia($corte);
        $this->assertCount(2, $resumen['grupos']);
        $this->assertEmpty($resumen['opciones']);
        $this->actingAs($this->central)->post(route('flujo.cortes.confirmar', $corte), ['firma' => $resumen['firma']])->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing([$this->coordinador->id, $this->ajeno->id], $corte->consolidados()->pluck('coordinador_id')->all());
        DB::table('sistema_permisos_usuario')->insert(['user_id' => $this->ajeno->id, 'permiso' => 'flujo.revisar', 'permitido' => false]);
        $this->actingAs($this->supervisor)->postJson(route('flujo.inspecciones.store'), $this->datosInspeccion())->assertJsonValidationErrors('region_id');
    }

    public function test_usuarios_asignan_procesos_de_una_region_y_catalogos_confirma_traspasos_sin_perder_historial(): void
    {
        $region = Region::create(['nombre' => 'Región compartida QA', 'activa' => true]);
        [$primero, $segundo] = DB::table('procesos_inspeccion')->where('activo', true)->orderBy('id')->limit(2)->pluck('id')->all();
        $comun = ['password' => 'passwordQA', 'password_confirmation' => 'passwordQA', 'role_id' => $this->coordinador->role_id];
        $this->actingAs($this->admin)->get(route('admin.usuarios.create'))->assertOk()->assertSee('Responsables por región y proceso');
        foreach ([$primero, $segundo] as $proceso) {
            $this->post(route('admin.usuarios.store'), [
                'name' => 'Coordinación QA '.$proceso, 'email' => "coord{$proceso}@ejemplo.test",
                'procesos_coordinacion' => ["$region->id/$proceso/0"],
            ] + $comun)->assertRedirect()->assertSessionHasNoErrors();
        }
        $uno = User::where('email', "coord{$primero}@ejemplo.test")->sole();
        $dos = User::where('email', "coord{$segundo}@ejemplo.test")->sole();
        $clave = ['region_id' => $region->id, 'proceso_id' => $primero];
        $this->assertDatabaseCount('region_proceso_coordinador', 2);
        $this->assertDatabaseHas('region_proceso_coordinador', $clave + ['coordinador_id' => $uno->id]);
        $this->assertDatabaseHas('region_proceso_coordinador', ['region_id' => $region->id, 'proceso_id' => $segundo, 'coordinador_id' => $dos->id]);
        $this->assertNull($region->fresh()->coordinador_id);
        $rrhh = User::factory()->create(['role_id' => 4]);
        $this->actingAs($rrhh)->postJson(route('rrhh.usuarios.store'), [
            'name' => 'Coordinación RRHH', 'email' => 'rrhh-coord-proceso@ejemplo.test',
            'procesos_coordinacion' => ["$region->id/$primero/$uno->id"], 'confirmar_coordinacion' => true,
        ] + $comun)->assertJsonValidationErrors('procesos_coordinacion');
        $this->assertDatabaseMissing('users', ['email' => 'rrhh-coord-proceso@ejemplo.test']);
        $this->actingAs($this->admin);
        $this->assertDatabaseMissing('region_coordinador_operativo', ['region_id' => $region->id, 'user_id' => $uno->id]);
        $this->get(route('admin.usuarios.edit', $uno))->assertOk()->assertSee('Asignado a esta cuenta')->assertSee($dos->name);
        $this->get(route('flujo.catalogos'))->assertOk()->assertSee($uno->name)->assertSee($dos->name);

        $datos = ['name' => $dos->name, 'email' => $dos->email, 'role_id' => $dos->role_id,
            'procesos_coordinacion' => ["$region->id/$primero/$uno->id"]];
        $ruta = route('admin.usuarios.update', $dos);
        $this->putJson($ruta, $datos)->assertJsonValidationErrors('confirmar_coordinacion');
        $this->put($ruta, $datos + ['confirmar_coordinacion' => 1])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('region_proceso_coordinador', $clave + ['coordinador_id' => $dos->id]);

        $catalogo = route('flujo.catalogos.coordinacion');
        $this->postJson($catalogo, ['coordinador_id' => $this->coordinador->id, 'responsable_actual' => $uno->id, 'confirmar_coordinacion' => 1] + $clave)
            ->assertJsonValidationErrors('confirmar_coordinacion');
        $this->post($catalogo, ['coordinador_id' => $uno->id, 'responsable_actual' => $dos->id, 'confirmar_coordinacion' => 1] + $clave)
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('region_proceso_coordinador', 2);
        $this->assertDatabaseHas('region_proceso_coordinador', $clave + ['coordinador_id' => $uno->id]);
        $this->assertDatabaseHas('sistema_auditoria', ['accion' => 'coordinacion_proceso', 'registro' => "$region->id/$primero"]);
        $this->get(route('admin.usuarios.regiones', $uno))->assertOk()->assertSee('Historial de responsables por proceso')->assertSee($dos->name);
    }

    public function test_catalogos_y_usuarios_asocian_coordinacion_sin_cambiar_almacenista(): void
    {
        $this->actingAs($this->admin)->get(route('flujo.catalogos'))->assertOk()->assertSee('Robo injustificado')->assertDontSee('Máximo por inspección');
        $this->get(route('flujo.catalogos', ['estado_articulo' => 'todos']))->assertOk()->assertSee('Cinta reflectiva');
        $this->post(route('flujo.catalogos.producto'), ['codigo' => 'P-NUEVO', 'nombre' => 'Equipo de inspección'])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('productos', ['codigo' => 'P-NUEVO']);
        $this->assertDatabaseCount('inventarios', 0);
        $this->post(route('flujo.catalogos.region'), ['nombre' => 'Centro', 'activa' => 1])->assertSessionHasNoErrors();
        $this->post(route('flujo.catalogos.articulo'), [
            'seccion' => 'comun', 'producto_codigo' => 'P-002', 'etiqueta' => 'Casco', 'descripcion' => 'De seguridad', 'orden' => 1, 'activo' => 1,
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('inspeccion_articulos', ['producto_codigo' => 'P-002', 'etiqueta' => 'Casco', 'maximo' => 0]);
        $this->post(route('flujo.catalogos.articulo', $this->articulo), [
            'seccion' => 'rescate', 'producto_codigo' => 'P-001', 'etiqueta' => 'Arnés actualizado', 'orden' => 1, 'activo' => 1,
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('inspeccion_articulos', ['id' => $this->articulo, 'etiqueta' => 'Arnés actualizado', 'maximo' => 20]);
        $this->get(route('admin.usuarios.edit', $this->supervisor))->assertOk()->assertSee('Coordinador de requerimientos');
        $data = [
            'name' => $this->supervisor->name, 'email' => $this->supervisor->email, 'role_id' => 3,
            'almacenista_id' => $this->regional->id, 'coordinador_id' => $this->regional->id,
        ];
        $this->putJson(route('admin.usuarios.update', $this->supervisor), $data)->assertUnprocessable()->assertJsonValidationErrors('coordinador_id');
        $this->put(route('admin.usuarios.update', $this->supervisor), [...$data, 'coordinador_id' => $this->ajeno->id])->assertSessionHasNoErrors();
        $this->assertEquals($this->ajeno->id, $this->supervisor->fresh()->coordinador_id);
        $this->assertEquals($this->regional->id, $this->supervisor->almacenistasAsignados()->sole()->id);
        $this->actingAs($this->ajeno)->get(route('dashboard'))->assertRedirect(route('coordinacion.dashboard'));
        $this->get(route('coordinacion.dashboard'))->assertOk();
        $this->get(route('flujo.catalogos'))->assertForbidden();
    }

    public function test_inspeccion_excluye_productos_inactivos_incluso_si_el_articulo_esta_visible(): void
    {
        Producto::whereKey('P-001')->update(['activo' => false]);
        $this->actingAs($this->supervisor)->get(route('flujo.inspecciones.create'))
            ->assertOk()->assertDontSee('name="cantidades['.$this->articulo.']"', false);
        $this->postJson(route('flujo.inspecciones.store'), $this->datosInspeccion(1))
            ->assertUnprocessable();
        $this->assertDatabaseCount('inspecciones', 0);
        $this->assertDatabaseHas('inspeccion_articulos', ['id' => $this->articulo, 'producto_codigo' => 'P-001', 'activo' => true]);
    }

    public function test_inspeccion_filtra_por_region_registra_puesto_y_protege_fotos(): void
    {
        $this->actingAs($this->supervisor)->get(route('flujo.inspecciones.create'))->assertOk()
            ->assertSee('Equipo de rescate en alturas titular')->assertSee('Observaciones y fotografías');
        $this->getJson(route('flujo.inspecciones.colaboradores', $this->norte))->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.codigo', 'COL-001')->assertJsonPath('0.puesto', 'Instalación');
        $this->postJson(route('flujo.inspecciones.store'), [])->assertUnprocessable()
            ->assertJsonValidationErrors(['fecha', 'region_id', 'colaborador_codigo']);
        $this->postJson(route('flujo.inspecciones.store'), [...$this->datosInspeccion(), 'region_id' => $this->sur->id])
            ->assertUnprocessable()->assertJsonValidationErrors('colaborador_codigo');
        $this->postJson(route('flujo.inspecciones.store'), [...$this->datosInspeccion(), 'cantidades' => [$this->articulo => -1]])
            ->assertUnprocessable()->assertJsonValidationErrors('cantidades.'.$this->articulo);
        $request = $this->datosInspeccion(12);
        $this->post(route('flujo.inspecciones.store'), [...$request, 'supervisor_id' => $this->ajeno->id,
            'fotos' => [UploadedFile::fake()->image('inspeccion.png')]])->assertSessionHasNoErrors();
        $this->postJson(route('flujo.inspecciones.store'), $request)->assertUnprocessable()->assertJsonValidationErrors('solicitud_id');
        $fila = Inspeccion::sole();
        $this->assertEquals($this->supervisor->id, $fila->supervisor_id);
        $this->assertSame('Instalación', $fila->puesto);
        $this->assertEquals(12, $fila->lineas()->sole()->cantidad);
        $foto = $fila->fotos()->sole();
        Storage::disk('documentos')->assertExists($foto->ruta);
        $url = route('flujo.inspecciones.foto', [$fila, $foto]);
        $this->get($url)->assertOk();
        $this->actingAs($this->coordinador)->get($url)->assertOk();
        $this->actingAs($this->ajeno)->get($url)->assertNotFound();
        $otro = User::factory()->create(['role_id' => 3, 'coordinador_id' => $this->coordinador->id]);
        $this->actingAs($otro)->get(route('flujo.inspecciones.show', $fila))->assertNotFound();
        $this->actingAs($this->regional)->get(route('flujo.inspecciones.index'))->assertForbidden();
        $this->assertDatabaseCount('inventarios', 0);
    }

    public function test_inspeccion_acepta_cantidades_enteras_desde_cero_sin_usar_el_maximo_historico(): void
    {
        DB::table('inspeccion_articulos')->where('id', $this->articulo)->update(['seccion' => 'reflectivos', 'maximo' => 7]);
        $this->actingAs($this->supervisor)->get(route('flujo.inspecciones.create'))->assertOk()
            ->assertSee('type="number" name="cantidades['.$this->articulo.']" min="0" step="1"', false)
            ->assertDontSee('max="7"', false);
        $url = route('flujo.inspecciones.store');
        $this->postJson($url, $this->datosInspeccion(0))->assertRedirect();
        $this->assertDatabaseCount('inspeccion_lineas', 0);

        foreach ([10, 50, 100, 65536] as $cantidad) {
            $this->post($url, $this->datosInspeccion($cantidad))->assertSessionHasNoErrors();
            $this->assertDatabaseHas('inspeccion_lineas', ['producto_codigo' => 'P-001', 'cantidad' => $cantidad]);
        }
        foreach ([-1, '1.5', true] as $invalida) {
            $this->postJson($url, [...$this->datosInspeccion(), 'cantidades' => [$this->articulo => $invalida]])
                ->assertUnprocessable()->assertJsonValidationErrors('cantidades.'.$this->articulo);
        }
        $this->assertDatabaseCount('inspecciones', 5);
        $this->assertDatabaseCount('inspeccion_lineas', 4);
        $this->assertDatabaseCount('inventarios', 0);
        $this->assertDatabaseCount('movimientos', 0);
    }

    public function test_coordinador_edita_y_agrega_cantidades_sin_el_tope_anterior(): void
    {
        $this->stock('P-001', 3);
        $this->actingAs($this->supervisor);
        foreach ([4294967296, 50] as $cantidad) {
            $this->post(route('flujo.inspecciones.store'), $this->datosInspeccion($cantidad))->assertSessionHasNoErrors();
        }
        $datos = ['nombre' => 'Equipos de campo', 'desde' => today()->toDateString(), 'hasta' => today()->toDateString(),
            'inspecciones' => Inspeccion::pluck('id')->all()];
        $this->actingAs($this->central)->post(route('flujo.consolidados.store'), $datos)->assertSessionHasNoErrors();
        $consolidado = Consolidado::sole();
        $linea = $consolidado->lineas()->sole();
        $persona = $consolidado->participantes()->sole();
        $necesidad = $persona->necesidades()->sole();
        $this->assertEquals(4294967346, $linea->original);
        $this->assertSame('enviado', $consolidado->estado);

        $this->actingAs($this->coordinador)->get(route('flujo.consolidados.show', $consolidado))->assertOk()
            ->assertSee('name="cantidad_nueva"', false)->assertDontSee('max="2000000"', false);
        $url = route('flujo.consolidados.transicion', [$consolidado, 'ajustar']);
        $version = $consolidado->eventos()->max('id');
        $this->postJson($url, ['version' => $version, 'nota' => 'Ajuste de cantidades',
            'participante_id' => $persona->id, 'cantidades' => [$necesidad->id => -1], 'producto_codigo' => 'P-002', 'cantidad_nueva' => '1.5'])
            ->assertUnprocessable()->assertJsonValidationErrors(['cantidades.'.$necesidad->id, 'cantidad_nueva']);
        $this->estado($consolidado, 'ajustar', ['participante_id' => $persona->id, 'cantidades' => [$necesidad->id => 0], 'producto_codigo' => 'P-002',
            'cantidad_nueva' => 4294967296, 'nota' => 'Redistribución por producto']);
        $this->assertEquals(0, $linea->fresh()->cantidad);
        $this->assertDatabaseHas('consolidado_lineas', ['consolidado_id' => $consolidado->id, 'producto_codigo' => 'P-002',
            'original' => 0, 'cantidad' => 4294967296]);
        $this->estado($consolidado, 'ajustar', ['participante_id' => $persona->id, 'cantidades' => [$necesidad->id => 4294967300], 'nota' => 'Cantidad definitiva']);
        $this->estado($consolidado, 'aprobar');
        $this->assertDatabaseHas('consolidado_lineas', ['id' => $linea->id, 'original' => 4294967346, 'cantidad' => 4294967300]);
        $this->assertEquals(4294967346, DB::table('inspeccion_lineas')->sum('cantidad'));
        $this->assertSame(3, $this->saldo('P-001'));
        $this->assertDatabaseCount('movimientos', 0);
    }

    public function test_consolidar_conserva_las_inspecciones_si_la_suma_no_cabe_en_el_almacenamiento(): void
    {
        $this->actingAs($this->supervisor);
        foreach ([PHP_INT_MAX, 1] as $cantidad) {
            $this->postJson(route('flujo.inspecciones.store'), $this->datosInspeccion($cantidad))->assertRedirect();
        }
        $this->actingAs($this->central)->postJson(route('flujo.consolidados.store'), [
            'nombre' => 'Equipos de campo', 'desde' => today()->toDateString(), 'hasta' => today()->toDateString(),
            'inspecciones' => Inspeccion::pluck('id')->all(),
        ])->assertUnprocessable()->assertJsonValidationErrors('inspecciones');
        $this->assertDatabaseCount('consolidados', 0);
        $this->assertDatabaseCount('consolidado_inspeccion', 0);
        $this->assertDatabaseHas('inspeccion_lineas', ['producto_codigo' => 'P-001', 'cantidad' => PHP_INT_MAX]);
        $this->assertDatabaseCount('inspeccion_lineas', 2);
    }

    public function test_consolidado_suma_ajusta_aprueba_y_conserva_inspecciones_e_historial(): void
    {
        $this->actingAs($this->supervisor);
        foreach ([2, 3] as $cantidad) {
            $this->post(route('flujo.inspecciones.store'), $this->datosInspeccion($cantidad))->assertSessionHasNoErrors();
        }
        $this->actingAs($this->central)->get(route('flujo.inspecciones.index', ['region' => $this->norte->id]))
            ->assertOk()->assertSee('Técnica norte');
        $datos = ['nombre' => 'Noviembre', 'desde' => today()->toDateString(), 'hasta' => today()->toDateString(),
            'inspecciones' => Inspeccion::pluck('id')->all()];
        $this->post(route('flujo.consolidados.store'), $datos)->assertSessionHasNoErrors();
        $this->postJson(route('flujo.consolidados.store'), $datos)->assertUnprocessable()->assertJsonValidationErrors('inspecciones');
        $consolidado = Consolidado::sole();
        $linea = $consolidado->lineas()->sole();
        $persona = $consolidado->participantes()->sole();
        $necesidad = $persona->necesidades()->sole();
        $this->assertEquals(5, $linea->original);
        $this->get(route('flujo.consolidados.show', $consolidado))->assertOk()->assertDontSee('Guardar ajustes');
        $this->assertSame('enviado', $consolidado->estado);
        $this->actingAs($this->ajeno)->get(route('flujo.consolidados.show', $consolidado))->assertNotFound();
        $this->actingAs($this->coordinador)->get(route('flujo.consolidados.show', $consolidado))
            ->assertOk()->assertSee('Aprobar consolidado')->assertSee('Necesidades por colaborador');
        $url = route('flujo.consolidados.transicion', [$consolidado, 'aprobar']);
        $version = $consolidado->eventos()->max('id');
        $this->postJson($url, ['version' => $version, 'participante_id' => $persona->id, 'cantidades' => [$necesidad->id => 6]])->assertUnprocessable()->assertJsonValidationErrors('cantidades');
        $this->estado($consolidado, 'ajustar', ['participante_id' => $persona->id, 'cantidades' => [$necesidad->id => 6], 'producto_codigo' => 'P-002',
            'cantidad_nueva' => 2, 'nota' => 'Ajuste por nuevas cuadrillas.']);
        $this->postJson($url, ['version' => $version])->assertUnprocessable()->assertJsonValidationErrors('estado');
        $this->estado($consolidado, 'aprobar');
        $this->assertSame('aprobado', $consolidado->refresh()->estado);
        $this->assertEquals($this->coordinador->id, $consolidado->aprobado_por);
        $this->assertEquals(6, $linea->refresh()->cantidad);
        $this->assertEquals(5, $linea->original);
        $this->assertEquals(5, DB::table('inspeccion_lineas')->sum('cantidad'));
        $evento = $consolidado->eventos()->where('accion', 'ajustar')->sole();
        $this->assertEquals($this->coordinador->id, $evento->user_id);
        $this->assertEquals(['colaborador' => 'COL-001', 'region_id' => $this->norte->id, 'producto' => 'P-001', 'antes' => 5, 'nuevo' => 6], $evento->cambios['productos'][0]);
        $this->postJson(route('flujo.consolidados.transicion', [$consolidado, 'ajustar']), [
            'version' => $consolidado->eventos()->max('id'), 'participante_id' => $persona->id, 'cantidades' => [$necesidad->id => 8], 'nota' => 'Intento posterior',
        ])->assertUnprocessable()->assertJsonValidationErrors('estado');
        $this->assertDatabaseCount('inventarios', 0);
    }

    public function test_salida_entre_pedido_e_ingreso_no_reabre_el_pendiente_ni_duplica_la_compra(): void
    {
        $fila = $this->operacionAprobada(3, 0);
        $this->permisosNuevos($this->central, ['compras.recibir']);
        $this->actingAs($this->central->fresh());
        $pedido = $this->datosCompra('QA-TRANSITO', ['P-001'], [2], [
            'recibida' => [0], 'recepcion_estimada' => [today()->addDay()->toDateString()],
            'consolidados' => [$fila->id], 'distribucion' => [$fila->id => [bin2hex('P-001') => 2]],
        ]);
        $this->post(route('operador.compras.store'), $pedido)->assertSessionHasNoErrors();
        $this->stock('P-001', 1, 18);
        $this->post(route('operador.asignaciones.store'), ['solicitud_id' => (string) Str::uuid(),
            'colaborador_codigo' => 'COL-001', 'consolidado_id' => $fila->id,
            'items' => [['producto_codigo' => 'P-001', 'bodega_id' => $this->bodega->id]]])->assertSessionHasNoErrors();
        $detalle = DB::table('compra_detalles')->sole();
        $plan = app(\App\Services\PlanCompras::class);
        foreach ([1, 2] as $recibidas) {
            $this->post(route('operador.compras.recibir', $detalle->compra_id), [
                'solicitud_id' => (string) Str::uuid(), 'detalle_id' => $detalle->id, 'cantidad' => 1,
                'recibida_en' => now()->toDateTimeString(),
            ])->assertSessionHasNoErrors();
            $avance = $plan->avance(collect([$fila]))->sole();
            $this->assertSame(1, $avance['stock_previo']);
            $this->assertSame(0, $avance['pendiente']);
            $this->assertSame($recibidas, $avance['recibida']);
        }
        $this->assertSame(2, $this->saldo('P-001'));
    }

    public function test_compra_sin_vinculo_es_solo_referencia_en_expediente_y_excel(): void
    {
        $this->actingAs($this->central);
        $antes = today()->subDays(3);
        $this->post(route('operador.compras.store'), $this->datosCompra('QA-ANTERIOR', ['P-001'], [2], [
            'fecha_compra' => $antes->toDateString(), 'fecha_ingreso' => $antes->toDateTimeString(),
        ]))->assertSessionHasNoErrors();
        $fila = AsignacionInventario::create(['colaborador_codigo' => 'COL-001', 'bodega_id' => $this->bodega->id,
            'user_id' => $this->central->id, 'fecha' => today()->subDay(), 'producto_codigo' => 'P-001',
            'cantidad_asignada' => 1, 'stock_tipo' => 'nuevo', 'estado' => 'Activa']);
        $this->post(route('operador.compras.store'), $this->datosCompra('QA-NUEVA', ['P-001'], [1], [
            'precio_unitario' => ['80.00'],
        ]))->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->getJson(route('admin.colaboradores.detalle', 'COL-001'))->assertOk()
            ->assertJsonPath('asignaciones.0.referencia_compra', 12)->assertJsonPath('asignaciones.0.total', null)
            ->assertJsonPath('total_inventario', 0)->assertJsonPath('unidades_sin_costo', 1);
        $archivo = $this->get(route('admin.colaboradores.ficha_tecnica', 'COL-001'))->assertOk();
        $hoja = IOFactory::load($archivo->baseResponse->getFile()->getPathname())->getActiveSheet();
        $this->assertSame('Por conciliar', $hoja->getCell('J8')->getValue());
        $this->assertNull($hoja->getCell('K8')->getValue());
        $this->assertStringContainsString('2 meses (catálogo actual)', $hoja->getCell('N8')->getValue());
        $this->assertStringContainsString('Compra de referencia (sin cargo): 12.00', $hoja->getCell('S8')->getValue());
        $this->assertNull($fila->fresh()->costo_unitario);
    }

    public function test_compra_solo_el_faltante_tras_salida_previa_y_separa_entrega_del_cierre(): void
    {
        $fila = $this->operacionAprobada(3, 0);
        $this->permisosNuevos($this->central, ['flujo.seguimiento', 'flujo.indicadores', 'compras.recibir']);
        $this->actingAs($this->central->fresh());
        $plan = app(\App\Services\PlanCompras::class);
        $avance = fn () => $plan->avance(collect([$fila->fresh()]));
        $etapa = fn () => $plan->etapa($fila->fresh(), $avance(), collect());
        $this->assertSame('planificar', $etapa());
        $this->stock('P-001', 1, 18);
        $salida = ['colaborador_codigo' => 'COL-001', 'consolidado_id' => $fila->id,
            'items' => [['producto_codigo' => 'P-001', 'bodega_id' => $this->bodega->id]]];
        $ruta = route('operador.asignaciones.store');
        $this->post($ruta, $salida + ['solicitud_id' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->assertSame(2, $avance()->sole()['pendiente']);
        $comprar = route('operador.compras.store');
        $pedido = fn (int $cantidad) => $this->datosCompra('QA-RESTO', ['P-001'], [$cantidad], [
            'recibida' => [1], 'recepcion_estimada' => [today()->addDay()->toDateString()],
            'consolidados' => [$fila->id], 'distribucion' => [$fila->id => [bin2hex('P-001') => $cantidad]],
        ]);
        $this->postJson($comprar, $pedido(3))->assertJsonValidationErrors('distribucion');
        $this->post($comprar, $pedido(2))->assertSessionHasNoErrors();
        $this->assertSame('recibir', $etapa());
        $this->assertSame(1, $avance()->sole()['pendiente_recepcion']);
        $this->assertSame(0, $avance()->sole()['pendiente']);
        $this->get(route('flujo.compras.index'))->assertOk()->assertViewHas('seleccion', fn ($c) => $c->isEmpty());
        $this->get(route('flujo.compras.index', ['etapa' => 'recibir']))->assertOk()->assertSee($fila->nombre);
        $detalle = DB::table('compra_detalles')->sole();
        $this->post(route('operador.compras.recibir', $detalle->compra_id), [
            'solicitud_id' => (string) Str::uuid(), 'detalle_id' => $detalle->id, 'cantidad' => 1,
            'recibida_en' => now()->toDateTimeString(),
        ])->assertSessionHasNoErrors();
        $this->assertSame('asignar', $etapa());
        $this->assertSame(0, $avance()->sole()['pendiente']);
        $this->assertSame(2, $this->saldo('P-001'));
        $salida['items'][0]['cantidad_asignada'] = 2;
        $this->post($ruta, $salida + ['solicitud_id' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->assertSame('entregado', $etapa());
        $this->get(route('flujo.seguimiento.show', $fila))->assertOk()->assertViewHas('etapa', 'entregado');
        $this->get(route('flujo.seguimiento.indicadores'))->assertViewHas('resumen', fn ($r) => $r['Entregado'] === 1);
        $this->get(route('flujo.compras.index', ['etapa' => 'entregado']))->assertOk()->assertSee($fila->nombre)->assertDontSee('Registrar nueva compra');
        $this->estado($fila, 'cerrar');
        $this->assertSame('cerrado', $etapa());
        $this->assertSame(0, $this->saldo('P-001'));
        $this->assertDatabaseCount('asignacion_movimientos', 3);
        $this->assertDatabaseCount('movimientos', 2);
    }

    public function test_paginacion_independiente_y_busqueda_global_de_colaboradores_inactivos(): void
    {
        for ($i = 1; $i <= 12; $i++) {
            Colaborador::create(['codigo' => 'BAJA-'.$i, 'nombre' => sprintf('Anterior %02d', $i), 'puesto' => 'Técnico',
                'estado' => 'Inactivo', 'region_id' => $this->norte->id]);
        }
        $url = route('admin.colaboradores.index');
        $this->actingAs($this->admin)->get($url.'?q=Anterior&inactivos=2')->assertOk()
            ->assertViewHas('inactivos', fn ($p) => $p->count() === 2 && str_contains($p->previousPageUrl(), 'q=Anterior')
                && str_contains($p->previousPageUrl(), 'tab=inactivos'));
        $this->get($url.'?q=BAJA-12')->assertOk()->assertSee('Anterior 12')->assertDontSee('Anterior 11')
            ->assertViewHas('inactivos', fn ($p) => $p->currentPage() === 1 && $p->total() === 1);
    }

    public function test_busqueda_global_de_consolidados_inspecciones_y_compras_respeta_alcance_y_paginacion(): void
    {
        $primero = $this->operacionAprobada(2, 0);
        $primero->update(['nombre' => 'Especial verificación']);
        $origen = Inspeccion::sole();
        for ($i = 0; $i < 32; $i++) {
            $this->aprobado('Serie control '.$i, 1);
            $copia = $origen->replicate();
            $copia->solicitud_id = (string) Str::uuid();
            $copia->puesto = 'Operación';
            $copia->save();
        }
        $url = route('flujo.consolidados.index');
        $this->actingAs($this->central)->get($url)->assertDontSee('Especial verificación');
        $this->get($url.'?q=Especial&estado=aprobado')->assertOk()->assertSee('Especial verificación');
        $this->get($url.'?q=Serie&estado=aprobado&page=2')->assertOk()->assertViewHas('consolidados',
            fn ($p) => $p->count() === 2 && str_contains($p->previousPageUrl(), 'q=Serie') && str_contains($p->previousPageUrl(), 'estado=aprobado'));
        $this->get(route('flujo.compras.index', ['q' => 'Especial']))->assertOk()
            ->assertViewHas('seleccion', fn ($s) => $s->sole()->is($primero));
        $this->actingAs($this->ajeno)->get($url.'?q=Especial')->assertOk()->assertDontSee('Especial verificación');
        $this->actingAs($this->supervisor)->get(route('flujo.inspecciones.index', ['q' => 'Instalación']))
            ->assertOk()->assertViewHas('inspecciones', fn ($p) => $p->total() === 1 && $p->first()->is($origen));
        $this->actingAs($this->central)->post(route('operador.compras.store'), $this->datosCompra('QA-FILTRAR', ['P-001'], [2]))
            ->assertSessionHasNoErrors();
        $this->get(route('operador.compras.index', ['buscar' => 'Arnés']))->assertOk()->assertSee('QA-FILTRAR');
        $this->get(route('operador.compras.index', ['buscar' => 'Casco']))->assertOk()->assertDontSee('QA-FILTRAR');
    }

    public function test_plan_usa_saldo_central_constancia_privada_y_compra_existente_sin_duplicar(): void
    {
        $a = $this->aprobado('Consolidado A', 4);
        $b = $this->aprobado('Consolidado B', 3);
        $this->stock('P-001', 2);
        $this->actingAs($this->central)->get(route('flujo.compras.index'))->assertOk()
            ->assertViewHas('lineas', fn ($filas) => $filas->sum('sugerida') === 5);
        $this->post(route('flujo.compras.constancia'), [
            'consolidados' => [$a->id, $b->id], 'medio' => 'Correo', 'fecha' => today()->toDateString(), 'autorizo' => 'Gerencia QA',
            'referencia' => 'Correo AF-01', 'propuestas' => [
                $a->lineas()->sole()->id => ['existencia' => 1, 'compra' => 3],
                $b->lineas()->sole()->id => ['existencia' => 0, 'compra' => 3],
            ],
            'documento' => UploadedFile::fake()->create('autorizacion.pdf', 10, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        $constancia = ConstanciaGerencia::sole();
        $this->assertEquals(6, array_sum(array_column($constancia->plan, 'propuesta')));
        $this->assertEquals(2, $constancia->consolidados()->count());
        $this->assertSame(2, $this->saldo('P-001'));
        $url = route('flujo.compras.documento', $constancia);
        $this->get($url)->assertOk();
        $this->actingAs($this->coordinador)->get($url)->assertForbidden();

        $factura = [
            'fecha_compra' => today()->toDateString(), 'no_factura' => 'QA-100', 'proveedor_tipo' => 'nuevo',
            'proveedor_nombre' => 'Proveedor flujo', 'autorizado_por' => 'Gerencia QA', 'forma_pago' => 'Al contado', 'producto_tipo' => ['existente'],
            'producto_codigo' => ['P-001'], 'cantidad' => [5], 'precio_unitario' => ['12.00'],
            'consolidados' => [$a->id, $b->id],
            'distribucion' => [$a->id => [bin2hex('P-001') => 2], $b->id => [bin2hex('P-001') => 3]],
        ];
        $ruta = route('operador.compras.store');
        $this->actingAs($this->central)->post($ruta, $factura)->assertSessionHasNoErrors();
        $this->post($ruta, $factura)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('compras', 1);
        $this->assertDatabaseCount('compra_consolidado', 2);
        $this->assertDatabaseCount('movimientos', 1);
        $this->assertSame(7, $this->saldo('P-001'));
        $this->actingAs($this->admin)->postJson(route('flujo.consolidados.transicion', [$a, 'reabrir']), [
            'version' => $a->eventos()->max('id'), 'nota' => 'Cambiar alcance',
        ])->assertUnprocessable()->assertJsonValidationErrors('estado');
    }


    public function test_compras_parciales_por_proveedor_conservan_el_plan_y_el_saldo_actual_independientes(): void
    {
        $consolidado = $this->aprobado('Dotación de noviembre', 22);
        $linea = $consolidado->lineas()->sole();
        $this->stock('P-001', 2);
        $this->actingAs($this->central)->post(route('flujo.compras.constancia'), $this->datosConstancia($consolidado, [
            $linea->id => ['existencia' => 2, 'compra' => 20],
        ]))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('movimientos', 0);

        $ruta = route('operador.compras.store');
        $factura = $this->datosCompra('F-10', ['P-001'], [10], [
            'consolidados' => [$consolidado->id], 'distribucion' => [$consolidado->id => [bin2hex('P-001') => 10]],
            'pdfs' => [UploadedFile::fake()->create('factura.pdf', 10, 'application/pdf')],
        ]);
        $this->post($ruta, $factura)->assertSessionHasNoErrors();
        $this->assertSame(12, $this->saldo('P-001'));
        $this->get(route('operador.compras.index'))->assertOk()->assertSee('F-10')->assertSee('10 pendientes');

        $this->postJson(route('flujo.consolidados.transicion', [$consolidado, 'cerrar']), [
            'version' => $consolidado->eventos()->max('id'),
        ])->assertUnprocessable()->assertJsonValidationErrors('estado');
        $this->get(route('operador.compras.create', ['consolidados' => [$consolidado->id]]))->assertOk()
            ->assertSee('10 pendientes')->assertSee('name="distribucion[', false);
        $url = route('flujo.compras.index', ['consolidados' => [$consolidado->id]]);
        $this->get($url)->assertOk()->assertSee('Registrar nueva compra')->assertSee('F-10')->assertSee('PROVEEDOR A')
            ->assertViewHas('lineas', fn ($filas) => $filas->sole()['sugerida'] === 10 && $filas->sole()['central'] === 12);
        $compra = DB::table('compras')->sole();
        $adjunto = DB::table('compra_archivos')->sole();
        $this->get(route('operador.compras.archivo', [$compra->id, $adjunto->id]))->assertOk();

        // Una salida posterior cambia el saldo actual y deja intacta la ejecución registrada.
        DB::transaction(fn () => app(InventarioStockService::class)->trasladar($this->bodega->id, $this->regional->bodega_id, 'P-001', 11));
        $this->get($url)->assertOk()->assertViewHas('lineas', function ($filas) {
            $fila = $filas->sole();

            return $fila['considerada'] === 2 && $fila['decidida'] === 20 && $fila['comprada'] === 10
                && $fila['pendiente'] === 10 && $fila['central'] === 1;
        });
        $this->postJson(route('flujo.compras.constancia'), $this->datosConstancia($consolidado, [
            $linea->id => ['existencia' => 2, 'compra' => 9],
        ]))->assertUnprocessable()->assertJsonValidationErrors('propuestas');

        $otra = [...$factura, 'proveedor_nombre' => 'Proveedor B', 'pdfs' => [], 'fecha_compra' => today()->subDays(1)->toDateString()];
        $this->post($ruta, $otra)->assertSessionHasNoErrors();
        $this->post($ruta, $otra)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('compras', 2);
        $this->assertDatabaseCount('compra_detalle_consolidado', 2);
        $this->assertDatabaseCount('movimientos', 2);
        $this->assertSame(11, $this->saldo('P-001'));
        $this->get($url)->assertOk()->assertSee('PROVEEDOR B')->assertSee('Requerimiento cubierto')
            ->assertViewHas('lineas', fn ($filas) => $filas->sole()['comprada'] === 20 && $filas->sole()['pendiente'] === 0);
        $this->estado($consolidado, 'cerrar');
        $this->post($ruta, $otra)->assertSessionHasNoErrors();
        $this->get(route('flujo.compras.index', ['estado' => 'cerrado']))->assertOk()->assertSee('Dotación de noviembre');
        $this->get(route('flujo.consolidados.show', $consolidado))->assertOk()->assertSee('Ver seguimiento de compra');
        $this->assertDatabaseCount('movimientos', 2);
    }

    public function test_una_factura_con_varios_productos_distribuye_por_linea_y_respeta_ambos_limites(): void
    {
        $a = $this->aprobado('Equipo A', 5);
        $b = $this->aprobado('Equipo B', 8);
        $a->lineas()->create(['producto_codigo' => 'P-002', 'original' => 3, 'cantidad' => 3]);
        $arnes = bin2hex('P-001');
        $casco = bin2hex('P-002');
        $ruta = route('operador.compras.store');
        $base = $this->datosCompra('F-20', ['P-001', 'P-002'], [10, 4], ['consolidados' => [$a->id, $b->id]]);
        $this->actingAs($this->central)->postJson($ruta, $base)->assertUnprocessable()->assertJsonValidationErrors('distribucion');
        foreach ([
            [$a->id => [$arnes => 5], $b->id => [$arnes => 6]],
            [$a->id => [$arnes => 6], $b->id => [$arnes => 1]],
            [$a->id => [$arnes => 4], $b->id => [$casco => 2]],
        ] as $invalida) {
            $this->postJson($ruta, $base + ['distribucion' => $invalida])->assertUnprocessable()->assertJsonValidationErrors('distribucion');
        }
        $this->postJson($ruta, [...$base, 'producto_codigo' => ['P-001', 'P-001']])
            ->assertUnprocessable()->assertJsonValidationErrors('producto_codigo.1');
        $this->assertDatabaseCount('compras', 0);
        $this->assertDatabaseCount('movimientos', 0);
        $this->post($ruta, $base + ['distribucion' => [$a->id => [$arnes => 4, $casco => 3], $b->id => [$arnes => 6]]])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseCount('compra_detalle_consolidado', 3);
        $this->assertDatabaseCount('compra_detalles', 2);
        $this->assertDatabaseCount('movimientos', 2);
        $this->assertSame(10, $this->saldo('P-001'));
        $this->assertSame(4, $this->saldo('P-002'));

        $this->get(route('flujo.compras.index'))->assertOk()->assertViewHas('lineas', function ($filas) use ($a, $b) {
            $arneses = $filas->where('codigo', 'P-001')->keyBy('consolidado_id');

            return $arneses[$a->id]['comprada'] === 4 && $arneses[$a->id]['sugerida'] === 1
                && $arneses[$b->id]['comprada'] === 6 && $arneses[$b->id]['sugerida'] === 2;
        });
        $this->get(route('operador.compras.show', DB::table('compras')->sole()->id))->assertOk()
            ->assertSee('P-001 · 4 unidades')->assertSee('P-001 · 6 unidades')->assertSee('P-002 · 3 unidades');
    }

    public function test_factura_historica_ambigua_pendiente_se_concilia_sin_movimientos_y_sin_perder_vinculos(): void
    {
        $a = $this->aprobado('Histórico A', 5);
        $b = $this->aprobado('Histórico B', 7);
        $ruta = route('operador.compras.store');
        $this->actingAs($this->central)->post($ruta, $this->datosCompra('F-HIST', ['P-001'], [8]))->assertSessionHasNoErrors();
        $factura = DB::table('compras')->sole();
        $detalle = DB::table('compra_detalles')->sole();
        DB::table('compra_consolidado')->insert([
            ['compra_id' => $factura->id, 'consolidado_id' => $a->id],
            ['compra_id' => $factura->id, 'consolidado_id' => $b->id],
        ]);
        $historica = ConstanciaGerencia::create([
            'user_id' => $this->central->id, 'medio' => 'Correo', 'fecha' => today(), 'autorizo' => 'Gerencia',
            'referencia' => 'Autorización anterior', 'plan' => [['producto' => 'Arnés QA', 'propuesta' => 8]],
        ]);
        $historica->consolidados()->attach([$a->id, $b->id]);
        $this->get(route('flujo.compras.index'))->assertOk()->assertSee('Pendiente de conciliación')
            ->assertSee('planificación sin desglose confirmado')
            ->assertViewHas('lineas', fn ($filas) => $filas->sum('comprada') === 0 && $filas->whereNull('decidida')->count() === 2);
        $this->get(route('operador.compras.show', $factura->id))->assertOk()->assertSee('Confirmar conciliación');
        $this->postJson(route('flujo.compras.constancia'), $this->datosConstancia($b, [
            $b->lineas()->sole()->id => ['existencia' => 7, 'compra' => 0],
        ]))->assertUnprocessable()->assertJsonValidationErrors('propuestas');
        $siguiente = $this->datosCompra('F-NUEVA', ['P-001'], [2], [
            'consolidados' => [$a->id], 'distribucion' => [$a->id => [bin2hex('P-001') => 2]],
        ]);
        $this->postJson($ruta, $siguiente)->assertUnprocessable()->assertJsonValidationErrors('distribucion');
        $conciliar = route('operador.compras.conciliar', $factura->id);
        $this->actingAs($this->regional)->postJson($conciliar, ['confirmar' => 1])->assertForbidden();
        $this->actingAs($this->central)->postJson($conciliar, ['confirmar' => 1, 'distribucion' => [
            $a->id => [$detalle->id => 5], $b->id => [$detalle->id => 4],
        ]])->assertUnprocessable()->assertJsonValidationErrors('distribucion');
        $datos = ['confirmar' => 1, 'distribucion' => [$a->id => [$detalle->id => 3], $b->id => [$detalle->id => 4]]];
        $this->post($conciliar, $datos)->assertSessionHasNoErrors();
        $this->post($conciliar, ['confirmar' => 1])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('movimientos', 1);
        $this->assertDatabaseCount('compra_consolidado', 2);
        $this->assertDatabaseCount('compra_detalle_consolidado', 2);
        $this->assertSame(8, $this->saldo('P-001'));
        $this->post($ruta, $siguiente)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('movimientos', 2);
        $this->assertSame(10, $this->saldo('P-001'));
        $this->get(route('flujo.compras.index'))->assertOk()->assertDontSee('Pendiente de conciliación')
            ->assertViewHas('seleccion', fn ($filas) => $filas->modelKeys() === [$b->id]);
        $this->get(route('flujo.compras.index', ['etapa' => 'todas']))->assertOk()
            ->assertViewHas('lineas', fn ($filas) => $filas->sum('comprada') === 9);
    }

    public function test_plan_distribuye_el_saldo_entre_consolidados_y_un_plan_incompleto_no_permite_cerrar(): void
    {
        $a = $this->aprobado('Primero', 5);
        $b = $this->aprobado('Segundo', 3);
        $idA = $a->lineas()->sole()->id;
        $idB = $b->lineas()->sole()->id;
        $this->stock('P-001', 4);
        $ruta = route('flujo.compras.constancia');

        $this->actingAs($this->central)->post($ruta, $this->datosConstancia($a, [
            $idA => ['existencia' => 4, 'compra' => 0],
        ]))->assertSessionHasNoErrors();
        $this->postJson($ruta, $this->datosConstancia($b, [
            $idB => ['existencia' => 1, 'compra' => 2],
        ]))->assertUnprocessable()->assertJsonValidationErrors('propuestas');
        $this->postJson(route('flujo.consolidados.transicion', [$a, 'cerrar']), [
            'version' => $a->eventos()->max('id'),
        ])->assertUnprocessable()->assertJsonValidationErrors('estado');

        $this->get(route('flujo.compras.index'))->assertOk()
            ->assertViewHas('lineas', fn ($filas) => $filas->keyBy('id')[$idB]['sugerida'] === 3);
        $this->post($ruta, $this->datosConstancia($b, [
            $idB => ['existencia' => 0, 'compra' => 3],
        ]))->assertSessionHasNoErrors();
        $this->assertSame($b->id, ConstanciaGerencia::latest('id')->firstOrFail()->plan[0]['consolidado_id']);
        $this->assertSame(4, $this->saldo('P-001'));
        $this->assertDatabaseCount('movimientos', 0);
    }

    public function test_resumen_totaliza_el_saldo_y_una_factura_compartida_una_sola_vez(): void
    {
        $a = $this->aprobado('Equipo norte', 8);
        $b = $this->aprobado('Equipo sur', 7);
        $this->stock('P-001', 4);
        $ruta = route('flujo.compras.index', ['consolidados' => [$a->id, $b->id]]);
        $this->actingAs($this->central)->get($ruta)->assertOk()->assertSee('Resumen por producto')
            ->assertDontSee('Registrar constancia')->assertViewHas('resumen', fn ($filas) =>
                $filas->sole()['central'] === 4 && $filas->sole()['compra_total'] === 11);
        $this->get(route('flujo.compras.index', ['seleccion_manual' => 1]))->assertOk()
            ->assertViewHas('resumen', fn ($filas) => $filas->isEmpty());

        $datos = $this->datosCompra('REPARTO-06', ['P-001'], [6], [
            'consolidados' => [$a->id, $b->id],
            'distribucion' => [$a->id => [bin2hex('P-001') => 2], $b->id => [bin2hex('P-001') => 4]],
        ]);
        $this->postJson(route('operador.compras.store'), [...$datos, 'autorizado_por' => null])
            ->assertUnprocessable()->assertJsonValidationErrors('autorizado_por');
        $this->assertDatabaseCount('movimientos', 0);
        $this->post(route('operador.compras.store'), $datos)->assertSessionHasNoErrors();

        $this->get($ruta)->assertOk()->assertViewHas('resumen', function ($filas) {
            $fila = $filas->sole();

            return $fila['aprobada'] === 15 && $fila['central'] === 10 && $fila['compra_total'] === 11
                && $fila['comprada'] === 6 && $fila['pendiente'] === 5
                && $fila['facturas']->count() === 1 && (int) $fila['facturas']->first()['cantidad'] === 6;
        });
        $this->get(route('flujo.compras.index', ['consolidados' => [$a->id]]))->assertOk()
            ->assertViewHas('resumen', fn ($filas) => $filas->sole()['comprada'] === 2
                && (int) $filas->sole()['facturas']->sole()['cantidad'] === 2);
        $this->get(route('operador.compras.show', DB::table('compras')->sole()->id))
            ->assertOk()->assertSee('Autorizado por')->assertSee('Gerencia QA');
        $this->assertDatabaseHas('compras', ['no_factura' => 'REPARTO-06', 'autorizado_por' => 'Gerencia QA']);
        $this->assertDatabaseCount('constancias_gerencia', 0);
        $this->assertDatabaseCount('movimientos', 1);
    }

    public function test_plan_interno_cubre_con_existencias_y_cerrar_compras_no_entrega_productos(): void
    {
        $consolidado = $this->aprobado('Reposición de campo', 7);
        $linea = $consolidado->lineas()->sole();
        $this->stock('P-001', 7);
        $url = route('flujo.compras.plan');
        $datos = ['consolidados' => [$consolidado->id], 'propuestas' => [
            $linea->id => ['existencia' => 7, 'compra' => 0],
        ]];
        $this->actingAs($this->coordinador)->post($url, $datos)->assertForbidden();
        $this->actingAs($this->regional)->post($url, $datos)->assertForbidden();
        $this->actingAs($this->central)->post($url, $datos)->assertSessionHasNoErrors();
        $this->assertSame($datos['propuestas'], $consolidado->fresh()->plan_compra);
        $this->get(route('flujo.compras.index'))->assertOk()->assertViewHas('seleccion', fn ($s) => $s->isEmpty());
        $this->get(route('flujo.compras.index', ['etapa' => 'inventario']))->assertOk()
            ->assertViewHas('etapas', fn ($e) => $e[$consolidado->id] === 'inventario')->assertSee('Reposición de campo');
        $this->assertSame('aprobado', $consolidado->fresh()->estado);
        $this->assertSame(7, $this->saldo('P-001'));
        $this->assertDatabaseCount('constancias_gerencia', 0);

        $this->get(route('flujo.consolidados.show', $consolidado))->assertOk()->assertSee('Cerrar compras');
        $this->estado($consolidado, 'cerrar');
        $this->assertSame('cerrado', $consolidado->fresh()->estado);
        $this->get(route('flujo.consolidados.show', $consolidado))->assertOk()
            ->assertSee('Compras cerradas')->assertSee('Consulta las asignaciones para conocer el avance de las entregas');
        $this->assertDatabaseCount('asignaciones_inventarios', 0);
        $this->assertDatabaseCount('movimientos', 0);
        $this->assertSame(7, $this->saldo('P-001'));
    }

    public function test_excel_valida_filas_revierte_si_falta_stock_y_genera_hojas_por_colaborador(): void
    {
        $this->stock('P-001', 3);
        $this->stock('P-002', 2);
        $this->actingAs($this->regional)->get(route('flujo.importar.index'))->assertForbidden();
        $this->actingAs($this->central)->get(route('flujo.importar.index'))->assertOk();
        $plantilla = $this->get(route('flujo.importar.plantilla'))->assertOk()->assertDownload('plantilla-asignaciones.xlsx');
        $rutaPlantilla = tempnam(sys_get_temp_dir(), 'edson-plantilla-');
        try {
            file_put_contents($rutaPlantilla, $plantilla->streamedContent());
            $libro = IOFactory::createReader('Xlsx')->load($rutaPlantilla);
            $this->assertSame('CodigosMotivo', $libro->getSheetByName('Asignaciones')->getCell('G2')->getDataValidation()->getFormula1());
            $this->assertSame('robo_injustificado', $libro->getSheetByName('Motivos')->getCell('A4')->getValue());
            $libro->disconnectWorksheets();
        } finally {
            unlink($rutaPlantilla);
        }
        $dia = today()->toDateString();
        $filas = [
            ['COL-001', 'P-001', 1, $dia, 'Gerencia', 'Correo', '', ''],
            ['COL-001', 'P-002', 1, $dia, 'Gerencia', 'WhatsApp', '', ''],
            ['COL-002', 'P-001', 1, $dia, 'Gerencia', 'Correo', '', ''],
        ];
        $ruta = route('flujo.importar.preview');
        $this->post($ruta, ['excel' => $this->xlsx([$filas[0], $filas[0]])])
            ->assertUnprocessable()->assertSee('El colaborador y el código se repiten');
        $this->post($ruta, ['excel' => $this->xlsx([$filas[0], ['COL-002', 'NO-EXISTE', 2, $dia]])])
            ->assertUnprocessable()->assertSee('Código de producto inexistente');
        $this->assertDatabaseCount('asignaciones_inventarios', 0);
        $this->assertSame(3, $this->saldo('P-001'));

        foreach ([$filas, array_reverse($filas)] as $contenido) {
            $this->post($ruta, ['excel' => $this->xlsx($contenido)])->assertSessionHasNoErrors()->assertRedirect();
        }
        [$primero, $duplicado] = ImportacionAsignacion::get()->values()->all();
        $this->get(route('flujo.importar.show', $primero))->assertOk()->assertSee('Confirmar importación');
        $this->assertSame(3, $this->saldo('P-001'));
        $confirmar = route('flujo.importar.confirmar', $primero);
        $this->post($confirmar)->assertSessionHasNoErrors();
        $this->post($confirmar)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('asignaciones_inventarios', 3);
        $this->assertDatabaseCount('entregas_inventario', 2);
        $this->assertSame(1, $this->saldo('P-001'));
        $this->assertSame(1, $this->saldo('P-002'));
        $this->assertDatabaseMissing('asignaciones_inventarios', ['bodega_id' => $this->regional->bodega_id]);
        $entregas = collect($primero->refresh()->entregas);
        $this->assertSame(2, $entregas->firstWhere('codigo', 'COL-001')['productos']);
        $this->get(route('operador.asignaciones.pdf', $entregas->firstWhere('codigo', 'COL-001')['grupo']))->assertOk()
            ->assertViewHas('asignaciones', fn ($filas) => $filas->count() === 2);
        $descarga = $this->get(route('flujo.importar.hojas', $primero))->assertOk()->assertDownload('hojas-asignacion.zip');
        $rutaZip = $descarga->baseResponse->getFile()->getPathname();
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($rutaZip));
        $this->assertSame(3, $zip->numFiles);
        $this->assertStringContainsString('Técnica norte', $zip->getFromName('001-col-001.html'));
        $this->assertStringContainsString('src="logo.png"', $zip->getFromName('001-col-001.html'));
        $zip->close();
        unlink($rutaZip);
        $this->postJson(route('flujo.importar.confirmar', $duplicado))->assertUnprocessable()->assertJsonValidationErrors('excel');
        $this->assertNull($duplicado->refresh()->confirmada_en);
        $this->assertDatabaseCount('asignaciones_inventarios', 3);
        $this->artisan('inventario:contrastar-saldos', ['--lotes' => true])->assertSuccessful();
    }

    public function test_excel_reemplaza_sin_motivo_solo_con_vida_vencida_y_revalida_al_confirmar(): void
    {
        $this->stock('P-001', 3);
        $ruta = route('operador.asignaciones.store');
        $datos = ['colaborador_codigo' => 'COL-001', 'items' => [['producto_codigo' => 'P-001', 'bodega_id' => $this->bodega->id]]];
        $this->actingAs($this->central)->post($ruta, $datos + ['solicitud_id' => (string) Str::uuid()])
            ->assertSessionHasNoErrors();
        $anterior = AsignacionInventario::sole();
        $fecha = today()->toDateString();
        $reemplazo = [['COL-001', 'P-001', 1, $fecha, 'Gerencia', 'Correo', '', '', $anterior->id]];
        $preview = route('flujo.importar.preview');
        $this->post($preview, ['excel' => $this->xlsx($reemplazo)])
            ->assertUnprocessable()->assertSee('Indica el motivo del reemplazo');

        $anterior->entrega->update(['recibida_en' => now()->subMonths(18), 'salida_en' => now()->subMonths(18)]);
        $anterior->update(['fecha_vencimiento' => now()->subDays(7)]);
        $this->post($preview, ['excel' => $this->xlsx($reemplazo)])->assertRedirect()->assertSessionHasNoErrors();
        $lote = ImportacionAsignacion::sole();
        $confirmar = route('flujo.importar.confirmar', $lote);
        $this->post($confirmar)->assertSessionHasNoErrors();
        $this->post($confirmar)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('asignaciones_inventarios', 2);
        $this->assertDatabaseHas('asignaciones_inventarios', [
            'asignacion_anterior_id' => $anterior->id, 'tipo_entrega' => 'reposicion', 'motivo_registrado' => 'Vencimiento de vida útil',
        ]);
        $this->assertDatabaseCount('alertas_reemplazos_rrhh', 0);
        $this->assertSame(1, $this->saldo('P-001'));
    }

    public function test_la_vista_previa_detecta_saldo_sin_conciliar_sin_movimientos(): void
    {
        $this->stock('P-001', 3);
        DB::table('inventario_lotes_operativos')->where('producto_codigo', 'P-001')->update(['cantidad' => 2]);
        $this->actingAs($this->central)->post(route('flujo.importar.preview'), [
            'excel' => $this->xlsx([['COL-001', 'P-001', 1, today()->toDateString()]]),
        ])->assertUnprocessable()->assertSee('requiere conciliación');
        $this->assertSame(3, $this->saldo('P-001'));
        $this->assertDatabaseCount('asignaciones_inventarios', 0);
        $this->assertDatabaseCount('importaciones_asignacion', 0);
    }

    public function test_confirmar_revalida_stock_y_rechaza_lote_completo_si_cambio(): void
    {
        $this->stock('P-001', 1);
        $this->stock('P-002', 1);
        $this->actingAs($this->central)->post(route('flujo.importar.preview'), [
            'excel' => $this->xlsx([['COL-001', 'P-001', 1, today()->toDateString()], ['COL-001', 'P-002', 1, today()->toDateString()]]),
        ])->assertSessionHasNoErrors();
        $this->post(route('operador.asignaciones.store'), [
            'solicitud_id' => (string) Str::uuid(), 'colaborador_codigo' => 'COL-002',
            'items' => [['producto_codigo' => 'P-002', 'bodega_id' => $this->bodega->id]],
        ])->assertSessionHasNoErrors();
        $lote = ImportacionAsignacion::sole();
        $this->postJson(route('flujo.importar.confirmar', $lote))->assertUnprocessable()->assertJsonValidationErrors('fila_3');
        $this->assertNull($lote->refresh()->confirmada_en);
        $this->assertDatabaseCount('asignaciones_inventarios', 1);
        $this->assertSame(1, $this->saldo('P-001'));
    }

    #[DataProvider('motivos')]
    public function test_motivo_manual_conserva_custodia_y_calcula_referencia_segun_politica(string $codigo, ?string $referencia): void
    {
        $this->stock('P-001', 2, 60);
        $this->travelTo(now()->startOfDay()->addHours(8));
        $item = ['producto_codigo' => 'P-001', 'bodega_id' => $this->bodega->id];
        $base = ['colaborador_codigo' => 'COL-001'];
        $ruta = route('operador.asignaciones.store');
        $this->actingAs($this->central)->post($ruta, $base + ['solicitud_id' => (string) Str::uuid(),
            'fecha' => now()->subDays(30)->toDateTimeString(), 'items' => [$item]])->assertSessionHasNoErrors();
        $this->post($ruta, $base + ['solicitud_id' => (string) Str::uuid(),
            'items' => [$item + ['motivo_asignacion' => $codigo, 'sustituir_asignacion_id' => AsignacionInventario::sole()->id]]])->assertSessionHasNoErrors();
        $this->assertSame(0, $this->saldo('P-001'));
        $this->assertCount(1, AsignacionInventario::custodiaActiva()->get());
        $this->assertDatabaseCount('asignacion_movimientos', 2);
        if (in_array($codigo, ['desgaste', 'cambio_por_energuate'], true)) {
            $this->assertDatabaseCount('alertas_reemplazos_rrhh', 0);
        } else {
            $alerta = AlertaReemplazo::sole();
            $this->assertSame($referencia, $alerta->referencia_proporcional);
            $this->assertFalse($alerta->descuento_aplicable);
        }
        $this->travelBack();
    }

    public function test_primera_entrega_rechaza_motivo_sin_reemplazo_explicito(): void
    {
        $this->stock('P-001', 1);
        $this->actingAs($this->central)->postJson(route('operador.asignaciones.store'), [
            'solicitud_id' => (string) Str::uuid(), 'colaborador_codigo' => 'COL-001',
            'items' => [['producto_codigo' => 'P-001', 'bodega_id' => $this->bodega->id,
                'motivo_asignacion' => 'robo_injustificado']],
        ])->assertUnprocessable()->assertJsonValidationErrors('motivo_asignacion');
        $this->assertDatabaseCount('asignaciones_inventarios', 0);
        $this->assertDatabaseCount('alertas_reemplazos_rrhh', 0);
        $this->assertSame(1, $this->saldo('P-001'));
    }

    public static function motivos(): array
    {
        return [
            'desgaste' => ['desgaste', null], 'robo' => ['robo', '45.00'],
            'robo injustificado' => ['robo_injustificado', '45.00'],
            'cambio por daño' => ['cambio_por_dano', '45.00'],
            'Energuate' => ['cambio_por_energuate', null],
        ];
    }

    public function test_guardar_y_continuar_conserva_fecha_y_region_y_reenvio_no_duplica(): void
    {
        $formulario = route('flujo.inspecciones.create');
        $datos = [...$this->datosInspeccion(10), 'observaciones' => 'Revisar tallas', 'destino' => 'continuar'];
        $continuar = route('flujo.inspecciones.create', ['fecha' => $datos['fecha'], 'region' => $this->norte->id, 'proceso' => $datos['proceso_id'], 'continuar' => 1]);
        $this->actingAs($this->supervisor)->from($formulario)->post(route('flujo.inspecciones.store'),
            [...$datos, 'cantidades' => [$this->articulo => '-1']])->assertRedirect($formulario)
            ->assertSessionHasInput('observaciones', 'Revisar tallas')->assertSessionHasErrors('cantidades.'.$this->articulo);
        $this->post(route('flujo.inspecciones.store'), $datos)->assertRedirect($continuar)->assertSessionHas('success');
        $this->get($continuar)->assertOk()->assertDontSee('Revisar tallas')->assertSee('Guardar y finalizar');
        $this->postJson(route('flujo.inspecciones.store'), $datos)->assertUnprocessable()->assertJsonValidationErrors('solicitud_id');
        $otra = [...$this->datosInspeccion(0), 'region_id' => $this->sur->id, 'colaborador_codigo' => 'COL-002', 'destino' => 'finalizar'];
        $this->post(route('flujo.inspecciones.store'), $otra)->assertRedirect(route('flujo.inspecciones.index'));
        $fila = Inspeccion::where('colaborador_codigo', 'COL-001')->sole();
        $this->get(route('flujo.inspecciones.show', $fila))->assertOk()->assertSee('Revisar tallas')->assertSee('Nueva inspección');
        $this->assertDatabaseCount('inspecciones', 2);
    }

    public function test_configurar_regiones_y_reasignar_pendientes_conserva_responsables_historicos(): void
    {
        $nueva = Region::create(['nombre' => 'Centro', 'activa' => true]);
        $ruta = route('admin.usuarios.regiones.update', $this->coordinador);
        $this->actingAs($this->central)->putJson($ruta, ['regiones' => [$nueva->id]])->assertForbidden();
        $this->actingAs($this->admin)->get(route('admin.usuarios.regiones', $this->coordinador))->assertOk();
        $this->putJson($ruta, ['regiones' => [$this->sur->id]])->assertUnprocessable()->assertJsonValidationErrors('regiones');
        $this->assertDatabaseCount('region_coordinador_historial', 0);
        $this->put($ruta, ['regiones' => [$this->norte->id, $nueva->id]])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('region_coordinador_historial', ['region_id' => $nueva->id, 'coordinador_id' => $this->coordinador->id, 'user_id' => $this->admin->id]);

        $this->actingAs($this->supervisor)->post(route('flujo.inspecciones.store'), $this->datosInspeccion())->assertRedirect();
        $this->post(route('flujo.inspecciones.store'), $this->datosInspeccion())->assertRedirect();
        [$primera, $segunda] = Inspeccion::orderBy('id')->get()->all();
        $aprobado = $this->consolidar([$primera->id], 'Aprobación histórica');
        $pendiente = $this->consolidar([$segunda->id], 'Revisión en curso');
        $this->actingAs($this->coordinador);
        $this->estado($aprobado, 'aprobar');

        $this->actingAs($this->admin)->put(route('admin.usuarios.regiones.update', $this->ajeno), [
            'regiones' => [$this->sur->id, $this->norte->id], 'reasignar' => 1,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('region_coordinador_historial', ['region_id' => $this->norte->id, 'anterior_id' => $this->coordinador->id, 'coordinador_id' => $this->ajeno->id]);
        $this->assertSame($this->coordinador->id, $this->supervisor->fresh()->coordinador_id);
        $this->assertSame($this->coordinador->id, $aprobado->fresh()->coordinador_id);
        $this->assertSame($this->coordinador->id, $pendiente->fresh()->coordinador_id);
        $this->postJson(route('flujo.consolidados.transicion', [$aprobado, 'reasignar']), [
            'version' => $aprobado->eventos()->max('id'), 'nota' => 'No corresponde',
        ])->assertUnprocessable()->assertJsonValidationErrors('estado');
        $this->estado($pendiente, 'reasignar', ['nota' => 'Traspaso de la región Norte']);
        $this->assertSame($this->ajeno->id, $pendiente->fresh()->coordinador_id);
        $this->assertEquals(['antes' => $this->coordinador->id, 'nuevo' => $this->ajeno->id], $pendiente->eventos()->where('accion', 'reasignar')->sole()->cambios['coordinador']);
        $this->actingAs($this->ajeno)->get(route('flujo.consolidados.show', $pendiente))->assertOk();
        $this->get(route('flujo.consolidados.show', $aprobado))->assertNotFound();
        $this->actingAs($this->coordinador)->get(route('flujo.consolidados.show', $pendiente))->assertNotFound();
    }

    public function test_consolidar_bloquea_regiones_sin_responsable_o_con_distinto_coordinador(): void
    {
        $this->actingAs($this->supervisor)->post(route('flujo.inspecciones.store'), $this->datosInspeccion())->assertRedirect();
        $this->post(route('flujo.inspecciones.store'), [...$this->datosInspeccion(), 'region_id' => $this->sur->id, 'colaborador_codigo' => 'COL-002'])->assertRedirect();
        $ids = Inspeccion::pluck('id')->all();
        $datos = ['nombre' => 'Operación regional', 'desde' => today()->toDateString(), 'hasta' => today()->toDateString(), 'inspecciones' => $ids];
        $ruta = route('flujo.consolidados.store');
        $this->actingAs($this->central)->postJson($ruta, $datos)->assertUnprocessable()
            ->assertJsonValidationErrors('inspecciones')->assertJsonPath('errors.inspecciones.0', fn ($m) => str_contains($m, 'Separa'));
        $this->sur->coordinador()->dissociate()->save();
        $this->postJson($ruta, $datos)->assertUnprocessable()->assertJsonValidationErrors('inspecciones')
            ->assertJsonPath('errors.inspecciones.0', fn ($m) => str_contains($m, 'Sur'));
        $this->assertDatabaseCount('consolidados', 0);
        $this->sur->coordinador()->associate($this->coordinador)->save();
        $consolidado = $this->consolidar($ids, 'Mismo responsable');
        $this->assertSame($this->coordinador->id, $consolidado->coordinador_id);
        $this->assertSame('enviado', $consolidado->estado);
        $this->assertEqualsCanonicalizing([$this->norte->id, $this->sur->id], $consolidado->participantes()->pluck('region_id')->all());
    }

    public function test_coordinacion_agrega_colaborador_y_productos_con_auditoria_y_puede_devolver(): void
    {
        Colaborador::create(['codigo' => 'COL-003', 'nombre' => 'Omitido norte', 'puesto' => 'Soporte', 'estado' => 'Activo', 'region_id' => $this->norte->id]);
        $this->actingAs($this->supervisor)->post(route('flujo.inspecciones.store'), $this->datosInspeccion(2))->assertRedirect();
        $consolidado = $this->consolidar(Inspeccion::pluck('id')->all(), 'Necesidades individuales');
        $url = route('flujo.consolidados.transicion', [$consolidado, 'ajustar']);
        $base = ['version' => $consolidado->eventos()->max('id'), 'producto_codigo' => 'P-001', 'cantidad_nueva' => 5, 'nota' => 'Incorporación justificada'];
        $this->postJson($url, [...$base, 'colaborador_codigo' => 'COL-003'])->assertForbidden();
        $this->postJson(route('flujo.consolidados.transicion', [$consolidado, 'corregir']), $base)->assertForbidden();
        $this->actingAs($this->coordinador)->getJson(route('flujo.consolidados.colaboradores', [$consolidado, 'q' => 'COL-00']))
            ->assertOk()->assertJsonCount(2)->assertJsonMissing(['codigo' => 'COL-002']);
        foreach (['COL-002', 'NO-EXISTE'] as $codigo) {
            $this->postJson($url, [...$base, 'colaborador_codigo' => $codigo])->assertUnprocessable()->assertJsonValidationErrors('colaborador_codigo');
        }
        $this->postJson($url, [...$base, 'colaborador_codigo' => 'COL-003', 'nota' => ''])->assertUnprocessable()->assertJsonValidationErrors('nota');
        $this->estado($consolidado, 'ajustar', [...$base, 'colaborador_codigo' => 'COL-003']);
        $this->get(route('flujo.consolidados.show', $consolidado))->assertOk()->assertSee('Incorporado por coordinación');
        $this->get(route('flujo.consolidados.show', [$consolidado, 'vista' => 'resumen']))->assertOk()->assertSee('Totales por producto');
        $this->assertDatabaseHas('consolidado_lineas', ['producto_codigo' => 'P-001', 'original' => 2, 'cantidad' => 7]);
        $persona = $consolidado->participantes()->where('colaborador_codigo', 'COL-003')->sole();
        $this->assertSame($this->coordinador->id, $persona->agregado_por);
        $this->estado($consolidado, 'ajustar', ['colaborador_codigo' => 'COL-003', 'producto_codigo' => 'P-002', 'cantidad_nueva' => 3, 'nota' => 'Falta casco']);
        $this->assertSame(2, $consolidado->participantes()->count());
        $this->assertSame(2, $persona->necesidades()->count());
        $this->assertDatabaseCount('inspecciones', 1);
        $this->assertDatabaseCount('movimientos', 0);
        $this->assertTrue($consolidado->eventos()->where('nota', 'Incorporación justificada')->exists());
        $this->estado($consolidado, 'devolver', ['nota' => 'Validar lugar de entrega']);
        $this->assertSame('correccion', $consolidado->fresh()->estado);
    }

    public function test_entregas_manuales_y_masivas_comparten_el_saldo_aprobado_y_conservan_stock(): void
    {
        $this->stock('P-001', 5);
        $this->stock('P-002', 3);
        $this->actingAs($this->supervisor)->post(route('flujo.inspecciones.store'), $this->datosInspeccion(2))->assertRedirect();
        $consolidado = $this->consolidar(Inspeccion::pluck('id')->all(), 'Entrega autorizada');
        $this->actingAs($this->coordinador);
        $this->estado($consolidado, 'aprobar');
        $this->assertSame(5, $this->saldo('P-001'));
        $this->assertDatabaseCount('movimientos', 0);
        $necesidad = $consolidado->participantes()->sole()->necesidades()->sole();
        $datos = ['consolidado_id' => $consolidado->id, 'colaborador_codigo' => 'COL-001',
            'items' => [['producto_codigo' => 'P-001', 'bodega_id' => $this->bodega->id]]];
        $ruta = route('operador.asignaciones.store');
        $this->actingAs($this->central)->post($ruta, [...$datos, 'solicitud_id' => (string) Str::uuid()])->assertRedirect()->assertSessionHasNoErrors();
        $asignacion = AsignacionInventario::where('requerimiento_id', $necesidad->id)->sole();
        $this->get(route('operador.asignaciones.entrega', $asignacion->grupo_asignacion))->assertOk()->assertSee('Requerimiento #'.$necesidad->id);
        $this->postJson($ruta, [...$datos, 'solicitud_id' => (string) Str::uuid(), 'colaborador_codigo' => 'COL-002'])
            ->assertUnprocessable()->assertJsonValidationErrors('consolidado_id');

        $this->post(route('flujo.importar.preview'), ['consolidado_id' => $consolidado->id,
            'excel' => $this->xlsx([['COL-001', 'P-001', 1, today()->toDateString()]])])->assertRedirect()->assertSessionHasNoErrors();
        $lote = ImportacionAsignacion::sole();
        $this->post(route('flujo.importar.confirmar', $lote))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(2, AsignacionInventario::where('requerimiento_id', $necesidad->id)->count());
        $this->assertSame(3, $this->saldo('P-001'));
        $this->postJson($ruta, [...$datos, 'solicitud_id' => (string) Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors('consolidado_id');
        $this->assertSame(3, $this->saldo('P-001'));
        $this->assertSame(3, $this->saldo('P-002'));
        $this->actingAs($this->admin)->postJson(route('flujo.consolidados.transicion', [$consolidado, 'reabrir']), [
            'version' => $consolidado->eventos()->max('id'), 'nota' => 'Ya hay entregas',
        ])->assertUnprocessable()->assertJsonValidationErrors('estado');
    }

    public function test_exportaciones_excel_conservan_filtros_permisos_y_texto_seguro(): void
    {
        foreach ([
            [$this->admin, 'usuarios.datos_exportar'],
            [$this->admin, 'colaboradores.datos_exportar'],
            [$this->admin, 'compras.datos_exportar'],
            [$this->admin, 'bodegas.datos_exportar'],
            [$this->admin, 'asignaciones.datos_exportar'],
            [$this->regional, 'bodegas.datos_exportar'],
        ] as [$usuario, $permiso]) {
            DB::table('sistema_permisos_usuario')->insert(['user_id' => $usuario->id, 'permiso' => $permiso, 'permitido' => true]);
        }
        for ($i = 1; $i <= 12; $i++) {
            Colaborador::create(['codigo' => sprintf('QA-%02d', $i), 'nombre' => '=QA - Técnico '.$i,
                'puesto' => 'Instalación', 'estado' => 'Activo', 'region_id' => $this->norte->id]);
        }
        Colaborador::create(['codigo' => 'NO-QA', 'nombre' => '=QA - inactivo', 'puesto' => 'Instalación',
            'estado' => 'Inactivo', 'region_id' => $this->sur->id]);
        $url = route('admin.colaboradores.index', ['q' => '=QA', 'estado' => 'Activo', 'xlsx' => 1, 'page' => 2]);
        $ficha = $this->excelDescargado($this->actingAs($this->admin->fresh())->get($url), 'colaboradores.xlsx');
        $this->assertSame(13, $ficha->getHighestDataRow());
        $this->assertSame('A1:E13', $ficha->getAutoFilter()->getRange());
        $this->assertSame('=QA - Técnico 1', (string) $ficha->getCell('B2')->getValue());
        $this->assertSame('inlineStr', $ficha->getCell('B2')->getDataType());
        $this->assertSame('Norte', (string) $ficha->getCell('D2')->getValue());
        $this->assertSame('Activo', (string) $ficha->getCell('E13')->getValue());
        $this->assertSame(15, Colaborador::count());

        $this->coordinador->update(['name' => '@María como texto', 'email' => 'exporta-coord@example.test']);
        $usuarios = $this->excelDescargado($this->get(route('admin.usuarios.index', ['q' => 'exporta-coord', 'xlsx' => 1])), 'usuarios.xlsx');
        $this->assertSame(2, $usuarios->getHighestDataRow());
        $this->assertSame('@María como texto', (string) $usuarios->getCell('A2')->getValue());
        $this->assertSame('Norte', (string) $usuarios->getCell('E2')->getValue());
        $this->assertNotContains($this->coordinador->password, $usuarios->toArray()[1]);
        $this->assertNotContains('Contraseña', $usuarios->toArray()[0]);

        $this->stock('P-001', 3);
        $this->actingAs($this->central)->post(route('operador.compras.store'), $this->datosCompra('QA-F-21', ['P-002'], [2]))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($this->central)->post(route('operador.compras.store'), $this->datosCompra('QA-F-22', ['P-002'], [1]))
            ->assertRedirect()->assertSessionHasNoErrors();
        $compras = $this->excelDescargado($this->actingAs($this->admin->fresh())
            ->get(route('admin.compras.index', ['xlsx' => 1, 'buscar' => 'qa-f-21'])), 'compras.xlsx');
        $this->assertSame(2, $compras->getHighestDataRow());
        $this->assertSame('QA-F-21', (string) $compras->getCell('C2')->getValue());
        $this->assertEquals(2, $compras->getCell('G2')->getValue());
        $this->assertTrue(\PhpOffice\PhpSpreadsheet\Shared\Date::isDateTime($compras->getCell('B2')));
        $this->assertSame(3, $this->saldo('P-002'));
        $this->assertDatabaseCount('movimientos', 2);

        $bodegas = $this->excelDescargado($this->actingAs($this->regional->fresh())
            ->get(route('operador.bodegas.index', ['xlsx' => 1])), 'existencias-por-bodega.xlsx');
        $this->assertSame(2, $bodegas->getHighestDataRow());
        $this->assertSame('Sucursal', (string) $bodegas->getCell('A2')->getValue());
        $this->get(route('operador.compras.index', ['xlsx' => 1]))->assertForbidden();
        $this->actingAs($this->supervisor)->get(route('supervisor.asignaciones.index', ['xlsx' => 1]))->assertForbidden();
    }

    public function test_exportar_flujo_regional_y_plan_de_compra_no_cambia_datos(): void
    {
        $this->actingAs($this->supervisor)->post(route('flujo.inspecciones.store'),
            [...$this->datosInspeccion(3), 'observaciones' => '-Nota norte'])->assertRedirect();
        $this->post(route('flujo.inspecciones.store'), [...$this->datosInspeccion(4), 'region_id' => $this->sur->id, 'colaborador_codigo' => 'COL-002'])
            ->assertRedirect();
        [$primera, $segunda] = Inspeccion::orderBy('id')->get()->all();
        $norte = $this->consolidar([$primera->id], 'Solo Norte');
        $sur = $this->consolidar([$segunda->id], 'Solo Sur');
        $this->actingAs($this->coordinador);
        $this->estado($norte, 'aprobar');
        $this->get(route('flujo.consolidados.index', ['xlsx' => 1, 'consolidado_id' => $sur->id]))->assertNotFound();

        $inspeccion = $this->excelDescargado($this->get(route('flujo.inspecciones.index', ['xlsx' => 1])), 'inspecciones.xlsx');
        $this->assertSame(2, $inspeccion->getHighestDataRow());
        $this->assertSame('COL-001', (string) $inspeccion->getCell('E2')->getValue());
        $this->assertSame('inlineStr', $inspeccion->getCell('K2')->getDataType());
        $hoja = $this->excelDescargado($this->get(route('flujo.consolidados.index', ['xlsx' => 1, 'estado' => 'aprobado'])), 'consolidados.xlsx');
        $this->assertSame(2, $hoja->getHighestDataRow());
        $this->assertSame('Solo Norte', (string) $hoja->getCell('B2')->getValue());
        $this->assertEquals(3, $hoja->getCell('L2')->getValue());
        $this->get(route('flujo.compras.index', ['xlsx' => 1]))->assertForbidden();

        $this->actingAs($this->central)->post(route('operador.compras.store'), $this->datosCompra('QA-NORTE', ['P-001'], [1], [
            'consolidados' => [$norte->id], 'distribucion' => [$norte->id => [bin2hex('P-001') => 1]],
        ]))->assertRedirect()->assertSessionHasNoErrors();
        $plan = $this->excelDescargado($this->get(route('flujo.compras.index', ['xlsx' => 1, 'consolidados' => [$norte->id]])), 'necesidades-de-compra.xlsx');
        $this->assertSame('QA-NORTE (1)', (string) $plan->getCell('K2')->getValue());
        $this->assertEquals(2, $plan->getCell('J2')->getValue());
        $this->assertDatabaseCount('movimientos', 1);
        $this->assertDatabaseCount('asignaciones_inventarios', 0);
        $this->assertSame(1, $this->saldo('P-001'));
    }

    private function excelDescargado(\Illuminate\Testing\TestResponse $respuesta, string $nombre): \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet
    {
        $ruta = tempnam(sys_get_temp_dir(), 'edson-reporte-');
        try {
            $respuesta->assertOk()->assertDownload($nombre)->assertHeader('Content-Type',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            file_put_contents($ruta, $respuesta->streamedContent());

            return IOFactory::createReader('Xlsx')->load($ruta)->getActiveSheet();
        } finally {
            unlink($ruta);
        }
    }

    public function test_plantilla_firmada_importa_entregas_parciales_para_varios_colaboradores_con_origen_interno(): void
    {
        $consolidado = $this->operacionAprobada(3, 2);
        $this->stock('P-001', 10);
        $this->actingAs($this->central);
        $manual = route('operador.asignaciones.store');
        $this->post($manual, ['solicitud_id' => (string) Str::uuid(), 'consolidado_id' => $consolidado->id,
            'colaborador_codigo' => 'COL-001', 'items' => [['producto_codigo' => 'P-001', 'bodega_id' => $this->bodega->id]]])
            ->assertRedirect()->assertSessionHasNoErrors();
        $url = route('flujo.importar.pendientes', ['consolidado_id' => $consolidado->id]);
        $descarga = $this->get($url)->assertOk()->assertDownload("entregas-pendientes-{$consolidado->id}-1.xlsx");
        $contenido = $descarga->streamedContent();
        $libro = $this->libroDescargado($contenido);
        $hoja = $libro->getSheetByName('Asignaciones');
        $this->assertSame('COL-001', $hoja->getCell('A2')->getValue());
        $this->assertEquals(2, $hoja->getCell('C2')->getValue());
        $this->assertEquals(2, $hoja->getCell('C3')->getValue());
        $this->assertSame('COL-002', $hoja->getCell('A3')->getValue());
        $this->assertSame('Requerimiento interno', $hoja->getCell('F2')->getValue());
        $vistaPrevia = route('flujo.importar.preview');
        $segundo = $this->aprobado('Origen diferente', 1);
        $this->postJson($vistaPrevia, ['consolidado_id' => $segundo->id, 'excel' => $this->subirLibro($libro)])
            ->assertUnprocessable()->assertJsonValidationErrors('consolidado_id');
        $hoja->setCellValue('B2', 'P-002');
        $this->post($vistaPrevia, ['excel' => $this->subirLibro($libro)])->assertUnprocessable()->assertSee('Conserva los códigos');
        $this->assertDatabaseCount('importaciones_asignacion', 0);

        $libro = $this->libroDescargado($contenido);
        $libro->getSheetByName('Asignaciones')->setCellValue('C2', 1);
        $this->post($vistaPrevia, ['excel' => $this->subirLibro($libro)])->assertRedirect()->assertSessionHasNoErrors();
        $lote = ImportacionAsignacion::sole();
        $this->assertSame($consolidado->id, $lote->consolidado_id);
        $this->get(route('flujo.importar.show', $lote))->assertOk()->assertSee('Requerimiento interno')->assertSee('Dotación de prueba');
        $confirmar = route('flujo.importar.confirmar', $lote);
        $this->post($confirmar)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($confirmar)->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseCount('asignacion_movimientos', 4);
        $this->assertDatabaseCount('asignaciones_inventarios', 4);
        $this->assertSame(6, $this->saldo('P-001'));
        $this->assertDatabaseCount('alertas_reemplazos_rrhh', 0);
        foreach (['COL-001', 'COL-002'] as $codigo) {
            $necesidad = $consolidado->participantes()->where('colaborador_codigo', $codigo)->sole()->necesidades()->sole();
            $this->assertSame(2, $necesidad->asignaciones()->where('medio_solicitud', 'Requerimiento interno')->count());
        }
        $entrega = collect($lote->fresh()->entregas)->first()['grupo'];
        $this->get(route('operador.asignaciones.entrega', $entrega))->assertOk()->assertSee('Requerimiento #')->assertSee('Requerimiento interno');

        $resto = $this->libroDescargado($this->get($url)->assertOk()->streamedContent())->getSheetByName('Asignaciones');
        $this->assertSame('COL-001', $resto->getCell('A2')->getValue());
        $this->assertEquals(1, $resto->getCell('C2')->getValue());
        $this->assertNull($resto->getCell('A3')->getValue());
    }

    public function test_vista_previa_valida_producto_pendiente_y_confirmacion_revalida_disponibilidad(): void
    {
        $consolidado = $this->operacionAprobada(3, 0);
        $this->stock('P-001', 2);
        $this->stock('P-002', 5);
        $this->actingAs($this->central);
        $dia = today()->toDateString();
        $url = route('flujo.importar.preview');
        foreach ([['COL-001', 'P-002', 1, $dia], ['COL-001', 'P-001', 4, $dia], ['COL-002', 'P-001', 1, $dia]] as $fila) {
            $this->post($url, ['excel' => $this->xlsx([$fila]), 'consolidado_id' => $consolidado->id])
                ->assertUnprocessable()->assertSee('pendiente aprobado');
        }
        $this->post($url, ['excel' => $this->xlsx([['COL-001', 'P-001', 2, $dia]]), 'consolidado_id' => $consolidado->id])
            ->assertRedirect()->assertSessionHasNoErrors();
        $lote = ImportacionAsignacion::sole();
        $this->post(route('operador.asignaciones.store'), ['solicitud_id' => (string) Str::uuid(), 'colaborador_codigo' => 'COL-002',
            'items' => [['producto_codigo' => 'P-001', 'bodega_id' => $this->bodega->id]]])->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson(route('flujo.importar.confirmar', $lote))->assertUnprocessable()->assertJsonValidationErrors('fila_2');
        $this->assertNull($lote->fresh()->confirmada_en);
        $this->assertDatabaseCount('asignaciones_inventarios', 1);
        $this->assertSame(1, $this->saldo('P-001'));
    }

    public function test_conciliar_lote_registrado_con_evidencia_preserva_cantidades_y_no_repite_movimientos(): void
    {
        $consolidado = $this->operacionAprobada(4, 1);
        $this->stock('P-001', 5);
        $this->actingAs($this->central);
        $fecha = today()->toDateString();
        $filas = [['COL-001', 'P-001', 1, $fecha, null, 'Correo'], ['COL-002', 'P-001', 1, $fecha]];
        $this->post(route('flujo.importar.preview'), ['excel' => $this->xlsx($filas)])->assertRedirect()->assertSessionHasNoErrors();
        $lote = ImportacionAsignacion::sole();
        $this->post(route('flujo.importar.confirmar', $lote))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($lote->fresh()->consolidado_id);
        $this->assertDatabaseCount('movimientos', 0);
        $this->assertSame(3, $this->saldo('P-001'));
        $this->get(route('flujo.importar.show', $lote))->assertOk()->assertSee('Conciliar entregas');
        $ruta = route('flujo.importar.conciliar', $lote);
        $datos = ['consolidado_id' => $consolidado->id, 'evidencia' => 'Verifiqué las hojas de ambas entregas y el requerimiento.'];
        $this->postJson($ruta, ['consolidado_id' => $consolidado->id])->assertUnprocessable()->assertJsonValidationErrors('evidencia');
        $fila = AsignacionInventario::where('colaborador_codigo', 'COL-001')->sole();
        $movimiento = $fila->movimientoInicial;
        $movimiento->update(['ocurrio_en' => now()->subDays(3)]);
        $this->postJson($ruta, $datos)->assertUnprocessable()->assertJsonValidationErrors('conciliacion');
        $this->assertNull($fila->fresh()->requerimiento_id);
        $movimiento->update(['ocurrio_en' => now()]);
        $this->post($ruta, $datos)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($ruta, $datos)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($consolidado->id, $lote->fresh()->consolidado_id);
        $this->assertSame(2, AsignacionInventario::whereNotNull('requerimiento_id')->count());
        $this->assertSame('Correo', $fila->fresh()->medio_solicitud);
        $this->assertDatabaseHas('sistema_auditoria', ['accion' => 'conciliar_importacion', 'actor_id' => $this->central->id]);
        $this->assertDatabaseCount('movimientos', 0);
        $this->assertDatabaseCount('asignacion_movimientos', 2);
        $this->assertSame(3, $this->saldo('P-001'));

        $lote->forceFill(['huella_operativa' => null])->save();
        $filas[0][5] = 'WhatsApp';
        $this->post(route('flujo.importar.preview'), ['excel' => $this->xlsx(array_reverse($filas))])->assertRedirect()->assertSessionHasNoErrors();
        $reintento = ImportacionAsignacion::whereNull('confirmada_en')->sole();
        $this->postJson(route('flujo.importar.confirmar', $reintento))->assertUnprocessable()->assertJsonValidationErrors('excel');
        $this->assertDatabaseCount('asignacion_movimientos', 2);
        $this->assertSame(3, $this->saldo('P-001'));
    }

    public function test_asignacion_vinculada_limita_catalogo_y_expone_faltantes_sin_ampliar_permisos(): void
    {
        $consolidado = $this->operacionAprobada(4, 0);
        $this->stock('P-001', 4);
        $this->stock('P-002', 4);
        $parametros = ['colaborador_codigo' => 'COL-001', 'consolidado_id' => $consolidado->id];
        $url = route('operador.asignaciones.contexto', $parametros);
        $this->actingAs($this->regional)->getJson($url)->assertForbidden();
        $this->actingAs($this->central)->getJson($url)->assertOk()->assertJsonCount(1, 'productos')->assertJsonPath('productos.0.codigo', 'P-001')
            ->assertJsonPath('productos.0.pendiente', 4)->assertJsonPath('productos.0.existencias.'.$this->bodega->id, 4);
        $buscador = route('operador.asignaciones.productos_disponibles', [...$parametros, 'bodega_id' => $this->bodega->id]);
        $this->getJson($buscador)->assertOk()->assertJsonCount(1)->assertJsonPath('0.codigo', 'P-001')->assertJsonPath('0.nuevo', 4);
        $this->getJson(route('operador.asignaciones.participantes', ['consolidado_id' => $consolidado->id, 'q' => 'sur']))
            ->assertOk()->assertExactJson([]);
        $carga = [...$parametros, 'solicitud_id' => (string) Str::uuid(),
            'items' => [['producto_codigo' => 'P-001', 'bodega_id' => $this->bodega->id, 'cantidad_asignada' => 2]]];
        $this->post(route('operador.asignaciones.store'), $carga)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('entregas_inventario', 1);
        $this->assertDatabaseCount('asignaciones_inventarios', 2);
        $this->getJson($url)->assertOk()->assertJsonPath('productos.0.entregada', 2)->assertJsonPath('productos.0.pendiente', 2);
        $this->assertSame(2, $this->saldo('P-001'));
        $this->assertSame(4, $this->saldo('P-002'));
        $this->assertDatabaseCount('alertas_reemplazos_rrhh', 0);
    }

    public function test_rrhh_gestiona_regiones_de_roles_operativos_y_preserva_el_ambito_de_bodega(): void
    {
        $rrhh = User::factory()->create(['role_id' => 4]);
        $region = Region::create(['nombre' => 'Este QA', 'activa' => true]);
        $adicional = Region::create(['nombre' => 'Oeste QA', 'activa' => true]);
        $this->actingAs($rrhh)->get(route('rrhh.usuarios.create'))->assertOk()->assertSee('Regiones operativas');
        $ruta = route('rrhh.usuarios.store');
        $comun = ['name' => 'Cuenta de prueba', 'password' => 'passwordQA', 'password_confirmation' => 'passwordQA', 'configurar_regiones' => 1];
        $this->postJson($ruta, $comun + ['email' => 'sin-admin@example.test', 'role_id' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors(['role_id']);
        $datosCoord = $comun + ['email' => 'coord-regiones@example.test', 'role_id' => $this->coordinador->role_id];
        $this->postJson($ruta, $datosCoord + ['regiones' => [$this->norte->id], 'reasignar_regiones' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors('regiones');
        $this->assertDatabaseMissing('users', ['email' => $datosCoord['email']]);
        $this->post($ruta, $datosCoord + ['regiones' => [$region->id, $adicional->id]])->assertRedirect()->assertSessionHasNoErrors();
        $coord = User::where('email', $datosCoord['email'])->sole();
        $this->assertSame($coord->id, $region->fresh()->coordinador_id);
        $this->assertSame($coord->id, $adicional->fresh()->coordinador_id);
        $this->get(route('rrhh.usuarios.regiones', $coord))->assertOk()->assertSee('Historial de responsables');

        $this->post($ruta, $comun + ['email' => 'alm-regiones@example.test', 'role_id' => 2, 'bodega_id' => $this->regional->bodega_id,
            'regiones' => [$region->id]])->assertRedirect()->assertSessionHasNoErrors();
        $almacenista = User::where('email', 'alm-regiones@example.test')->sole();
        $this->assertEquals([$region->id], $almacenista->regionesOperativas->modelKeys());
        $this->assertFalse(app(\App\Services\BodegaAccessService::class)->canModifyStock($almacenista, $this->bodega->id));

        $this->post($ruta, $comun + ['email' => 'super-regiones@example.test', 'role_id' => 3,
            'almacenista_id' => $almacenista->id, 'regiones' => [$region->id]])->assertRedirect()->assertSessionHasNoErrors();
        $supervisor = User::where('email', 'super-regiones@example.test')->sole();
        $this->put(route('rrhh.usuarios.update', $supervisor), [
            'name' => $supervisor->name, 'email' => $supervisor->email, 'role_id' => 3, 'almacenista_id' => $almacenista->id,
            'configurar_regiones' => 1, 'regiones' => [$region->id, $adicional->id],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('sistema_auditoria', ['accion' => 'actualizar_regiones_operativas', 'actor_id' => $rrhh->id]);
        $this->assertEqualsCanonicalizing([$region->id, $adicional->id], $supervisor->fresh()->regionesOperativas->modelKeys());

        $this->actingAs($supervisor)->get(route('flujo.inspecciones.create'))->assertOk()->assertSee('Este QA')->assertDontSee('>Norte<', false);
        $this->getJson(route('flujo.inspecciones.colaboradores', $this->norte))->assertNotFound();
        $this->postJson(route('flujo.inspecciones.store'), $this->datosInspeccion())->assertUnprocessable()->assertJsonValidationErrors('colaborador_codigo');
        Colaborador::findOrFail('COL-001')->update(['region_id' => $region->id]);
        $this->post(route('flujo.inspecciones.store'), [...$this->datosInspeccion(), 'region_id' => $region->id])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($coord->id, $this->consolidar(Inspeccion::pluck('id')->all(), 'Región asignada por RRHH')->coordinador_id);
    }

    public function test_vehiculos_se_oculta_y_puede_reactivarse_con_sus_datos(): void
    {
        $vehiculo = \App\Models\Vehiculo::create(['vin' => 'QA-VIN-01', 'placa' => 'QA01', 'marca' => 'Marca QA', 'estado' => 'Disponible']);
        $ruta = route('admin.vehiculos.show', $vehiculo);
        $this->actingAs($this->admin)->get(route('admin.dashboard'))->assertOk()->assertDontSee(route('admin.vehiculos.index'), false);
        $this->get($ruta)->assertForbidden();
        $this->get(route('admin.vehiculos.asignaciones.index'))->assertForbidden();
        $this->get(route('admin.vehiculos.productos.index'))->assertForbidden();
        $this->get(route('sistema.datos.lista', 'vehiculos'))->assertForbidden();
        $this->actingAs($this->central)->get($ruta)->assertForbidden();
        config(['modulos.vehiculos' => true]);
        $this->actingAs($this->admin)->get(route('admin.vehiculos.index'))->assertOk()->assertSee('QA-VIN-01');
        $this->assertDatabaseHas('vehiculos', ['vin' => $vehiculo->vin]);
    }

    public function test_notifica_envio_y_aprobacion_al_responsable_una_sola_vez(): void
    {
        $this->actingAs($this->supervisor)->post(route('flujo.inspecciones.store'), $this->datosInspeccion(2))
            ->assertSessionHasNoErrors();
        $origen = $this->consolidar(Inspeccion::pluck('id')->all(), 'Dotación con avisos');
        $servicio = app(\App\Services\NotificacionService::class);
        $servicio->notificarConsolidado($origen->eventos()->where('accion', 'enviar')->sole());
        $this->assertSame(['consolidado_enviado'], $this->coordinador->notifications()->get()->pluck('data.tipo')->all());
        $this->assertSame(0, $this->ajeno->notifications()->count());
        $this->actingAs($this->coordinador)->get(route('flujo.consolidados.show', $origen))->assertOk()
            ->assertDontSee('Iniciar revisión')->assertDontSee('Devolver para corrección');
        $this->estado($origen, 'aprobar');
        $servicio->notificarConsolidado($origen->eventos()->where('accion', 'aprobar')->sole());
        $this->assertSame(['consolidado_aprobado'], $this->central->notifications()->get()->pluck('data.tipo')->all());
        $this->assertDatabaseCount('inventarios', 0);
    }

    public function test_excel_por_corte_conserva_origenes_y_excluye_entregas_completas(): void
    {
        $this->stock('P-001', 6);
        $corte = \App\Models\CorteRequerimiento::create(['nombre' => 'Corte QA', 'operador_id' => $this->central->id,
            'desde' => today(), 'hasta' => today(), 'estado' => 'confirmado']);
        $origenes = collect();
        foreach ([['COL-001', $this->norte, $this->coordinador], ['COL-002', $this->sur, $this->ajeno]] as [$codigo, $region, $coordinador]) {
            $origen = $this->aprobado('Lote '.$codigo, 2);
            $origen->forceFill(['coordinador_id' => $coordinador->id, 'corte_id' => $corte->id, 'detalle_individual' => true])->save();
            $origen->participantes()->create(['colaborador_codigo' => $codigo, 'region_id' => $region->id])
                ->necesidades()->create(['producto_codigo' => 'P-001', 'original' => 2, 'cantidad' => 2]);
            $origenes->put($codigo, $origen);
        }
        $this->actingAs($this->central);
        $consulta = route('operador.asignaciones.participantes', ['consolidado_id' => $origenes['COL-001']->id]);
        $this->getJson($consulta)->assertOk()->assertSee('COL-001')->assertDontSee('COL-002');
        $descarga = route('flujo.importar.pendientes', ['corte_id' => $corte]);
        $libro = $this->libroDescargado($this->get($descarga)->assertOk()->streamedContent());
        $previsualizar = route('flujo.importar.preview');
        $hoja = $libro->getSheetByName('Asignaciones');
        $this->assertSame('COL-001', $hoja->getCell('A2')->getValue());
        $this->assertSame('COL-002', $hoja->getCell('A3')->getValue());

        $original = $hoja->getCell('M2')->getValue();
        $hoja->setCellValue('M2', $hoja->getCell('M3')->getValue());
        $this->post($previsualizar, ['excel' => $this->subirLibro($libro)])->assertUnprocessable();
        $hoja->setCellValue('M2', $original);
        $hoja->setCellValue('C2', 1)->setCellValue('C3', 1);
        $archivo = $this->subirLibro($libro);
        $this->post($previsualizar, ['excel' => $archivo])->assertRedirect()->assertSessionHasNoErrors();
        $lote = ImportacionAsignacion::sole();
        $this->get(route('flujo.importar.show', $lote))->assertOk()->assertSee('Técnica norte — COL-001');
        for ($i = 0; $i < 2; $i++) {
            $this->post(route('flujo.importar.confirmar', $lote))->assertRedirect()->assertSessionHasNoErrors();
        }
        $this->post($previsualizar, ['excel' => $archivo])->assertUnprocessable()->assertSee('Cambió el avance');
        $this->assertDatabaseCount('asignacion_movimientos', 2);
        $nuevo = $this->libroDescargado($this->get($descarga)->assertOk()->streamedContent());
        $registro = $this->post($previsualizar, ['excel' => $this->subirLibro($nuevo)])->assertRedirect()->assertSessionHasNoErrors();
        $actualizada = ImportacionAsignacion::whereKeyNot($lote->id)->sole();
        $registro->assertRedirect(route('flujo.importar.show', $actualizada));
        $this->post(route('flujo.importar.confirmar', $actualizada))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('asignacion_movimientos', 4);
        $this->assertSame(2, $this->saldo('P-001'));
        foreach ($origenes as $codigo => $origen) {
            $necesidad = $origen->participantes()->where('colaborador_codigo', $codigo)->sole()->necesidades()->sole();
            $this->assertSame(2, $necesidad->asignaciones()->count());
        }
        $this->getJson($descarga)->assertUnprocessable();
        $this->assertCount(0, app(\App\Services\RequerimientosAsignacion::class)->conPendientes($this->central)->get());
    }

    public function test_compra_rechaza_factura_o_recepcion_futura_antes_de_mover_existencias(): void
    {
        $ruta = route('operador.compras.store');
        $this->actingAs($this->central)->postJson($ruta, $this->datosCompra('FUTURA', ['P-001'], [2], [
            'fecha_compra' => today()->addDay()->toDateString(), 'fecha_ingreso' => now()->addDay()->toDateTimeString(),
        ]))->assertUnprocessable()->assertJsonValidationErrors(['fecha_compra', 'fecha_ingreso']);
        $this->assertDatabaseCount('compras', 0);
        $this->assertDatabaseCount('inventarios', 0);
    }

    public function test_coordinacion_directa_exige_fotos_y_agrupa_aprobaciones_sin_duplicarlas(): void
    {
        config(['flujo.coordinacion_directa' => true, 'flujo.evidencia_por_costo' => true]);
        $this->permisosNuevos($this->central, ['flujo.seguimiento', 'flujo.indicadores']);
        $this->actingAs($this->central->fresh())->post(route('operador.compras.store'), $this->datosCompra('COSTOS', ['P-001', 'P-002'], [1, 1], [
            'precio_unitario' => ['250.00', '200.00'],
        ]))->assertSessionHasNoErrors();
        $casco = DB::table('inspeccion_articulos')->insertGetId([
            'seccion' => 'rescate', 'producto_codigo' => 'P-002', 'etiqueta' => 'Casco', 'maximo' => 0, 'activo' => true,
        ]);
        $ruta = route('flujo.inspecciones.store');
        $datos = $this->datosInspeccion(2);
        $datos['cantidades'][$casco] = 1;
        $this->actingAs($this->supervisor)->postJson($ruta, $datos)->assertUnprocessable()->assertJsonValidationErrors('fotos_producto.'.$this->articulo);
        $this->post($ruta, $datos + ['fotos_producto' => [$this->articulo => UploadedFile::fake()->image('arnes.jpg')]])
            ->assertRedirect()->assertSessionHasNoErrors();
        $inspeccion = Inspeccion::sole();
        $consolidado = Consolidado::sole();
        $this->assertNull($consolidado->operador_id);
        $this->assertSame('enviado', $consolidado->estado);
        $this->assertDatabaseHas('inspeccion_fotos', ['inspeccion_id' => $inspeccion->id, 'producto_codigo' => 'P-001', 'cargada_por' => $this->supervisor->id]);
        $this->assertCount(1, $this->coordinador->notifications()->get()->where('data.tipo', 'consolidado_enviado'));

        $this->get(route('flujo.inspecciones.edit', $inspeccion))->assertOk();
        $this->patch(route('flujo.inspecciones.update', $inspeccion), [
            'version' => $consolidado->eventos()->max('id'), 'cantidades' => [$this->articulo => 3, $casco => 1],
            'observaciones' => 'Se revisó la cantidad.',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('inspeccion_lineas', ['inspeccion_id' => $inspeccion->id, 'producto_codigo' => 'P-001', 'cantidad' => 3]);
        $this->assertDatabaseHas('sistema_auditoria', ['accion' => 'modificar_inspeccion', 'registro' => (string) $inspeccion->id]);

        $foto = route('flujo.consolidados.foto', [$consolidado, $inspeccion->fotos()->sole()]);
        $this->actingAs($this->ajeno)->get($foto)->assertNotFound();
        $this->actingAs($this->coordinador)->get($foto)->assertOk();
        $this->get(route('flujo.consolidados.show', $consolidado))->assertOk()->assertSee('Aprobar consolidado');
        $ajustes = app(\App\Sistema\Ajustes::class);
        $general = $ajustes->general();
        $ajustes->guardar('general', [...$general, 'foto_limite' => 199.99], 'parametros');
        $this->postJson(route('flujo.consolidados.transicion', [$consolidado, 'aprobar']), [
            'version' => $consolidado->eventos()->max('id'),
        ])->assertUnprocessable()->assertJsonPath('errors.fotos_ajuste.0', 'Faltan fotografías de COL-001 · P-002.');
        $this->assertSame('enviado', $consolidado->refresh()->estado);
        $ajustes->guardar('general', $general, 'parametros');

        Colaborador::create(['codigo' => 'COL-003', 'nombre' => 'Persona omitida', 'puesto' => 'Operación', 'estado' => 'Activo', 'region_id' => $this->norte->id]);
        $ajuste = [
            'version' => $consolidado->eventos()->max('id'), 'colaborador_codigo' => 'COL-003', 'producto_codigo' => 'P-001',
            'cantidad_nueva' => 2, 'nota' => 'Colaborador omitido.',
        ];
        $this->postJson(route('flujo.consolidados.transicion', [$consolidado, 'ajustar']), $ajuste)
            ->assertUnprocessable()->assertJsonValidationErrors('fotos_ajuste');
        $this->estado($consolidado, 'ajustar', $ajuste + ['fotos_ajuste' => ['nuevo' => UploadedFile::fake()->image('arnes-omitido.jpg')]]);
        $this->estado($consolidado, 'aprobar');
        $this->assertSame(5, (int) $consolidado->lineas()->where('producto_codigo', 'P-001')->value('cantidad'));
        $this->assertCount(1, $this->central->notifications()->get()->where('data.tipo', 'consolidado_aprobado'));

        $ajustes->guardar('general', [...$general, 'foto_limite' => 200.01], 'parametros');
        $segunda = $this->datosInspeccion();
        $segunda['region_id'] = $this->sur->id;
        $segunda['colaborador_codigo'] = 'COL-002';
        $segunda['cantidades'] = [$casco => 1];
        $this->actingAs($this->supervisor)->post($ruta, $segunda)->assertSessionHasNoErrors();
        $otro = Consolidado::where('id', '!=', $consolidado->id)->sole();
        $this->actingAs($this->ajeno);
        $this->estado($otro, 'aprobar');
        $this->actingAs($this->central->fresh())->get(route('flujo.consolidados.show', $consolidado))->assertOk();
        $this->get(route('flujo.consolidados.show', $consolidado))->assertOk();
        $this->assertSame(1, $consolidado->eventos()->where('accion', 'recibir_central')->count());
        $this->get(route('flujo.cortes.aprobados'))->assertOk()->assertSee($consolidado->nombre);
        $cortar = ['nombre' => 'Corte QA', 'desde' => today()->toDateString(), 'hasta' => today()->toDateString(), 'consolidados' => [$consolidado->id, $otro->id]];
        $this->post(route('flujo.cortes.aprobados.guardar'), $cortar)->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson(route('flujo.cortes.aprobados.guardar'), $cortar)->assertUnprocessable()->assertJsonValidationErrors('consolidados');
        $this->assertSame('aprobado', $consolidado->refresh()->estado);
        $this->assertDatabaseCount('consolidados', 2);
        $this->assertSame($consolidado->corte_id, $otro->refresh()->corte_id);
        $this->assertNotSame($consolidado->coordinador_id, $otro->coordinador_id);
        $this->assertDatabaseCount('cortes_requerimientos', 1);
        $this->get(route('flujo.seguimiento.show', $consolidado))->assertOk()->assertSee('Línea de tiempo')->assertSee('Corte generado');
        $this->get(route('flujo.seguimiento.indicadores'))->assertOk()->assertSee('En coordinación');
    }

    public function test_supervision_exige_foto_sin_costo_y_coordinacion_acepta_la_evidencia(): void
    {
        config(['flujo.coordinacion_directa' => true, 'flujo.evidencia_por_costo' => true]);
        $captura = route('flujo.inspecciones.store');
        $datos = $this->datosInspeccion();
        $this->actingAs($this->supervisor)->postJson($captura, $datos)
            ->assertUnprocessable()->assertJsonValidationErrors('fotos_producto.'.$this->articulo);
        $this->post($captura, $datos + ['fotos_producto' => [$this->articulo => UploadedFile::fake()->image('arnes-sin-costo.jpg')]])
            ->assertRedirect()->assertSessionHasNoErrors();

        $inspeccion = Inspeccion::sole();
        $consolidado = Consolidado::sole();
        $casco = DB::table('inspeccion_articulos')->insertGetId([
            'seccion' => 'rescate', 'producto_codigo' => 'P-002', 'etiqueta' => 'Casco', 'maximo' => 0, 'activo' => true,
        ]);
        $editar = route('flujo.inspecciones.update', $inspeccion);
        $version = $consolidado->eventos()->max('id');
        $this->patchJson($editar, ['version' => $version, 'cantidades' => [$this->articulo => 2, $casco => 1]])
            ->assertUnprocessable()->assertJsonValidationErrors('fotos_producto.'.$casco);
        $this->patch($editar, ['version' => $version, 'cantidades' => [$this->articulo => 2]])
            ->assertRedirect()->assertSessionHasNoErrors();

        $detalle = route('flujo.consolidados.show', $consolidado);
        $this->actingAs($this->coordinador)->get($detalle)->assertOk()
            ->assertSeeText('Costo histórico sin registrar para COL-001 · P-001. En estos casos la fotografía es obligatoria.')
            ->assertDontSeeText('Adjuntar foto requerida');
        $this->estado($consolidado, 'aprobar');
        $this->assertSame('aprobado', $consolidado->refresh()->estado);
        $this->assertSame($this->coordinador->id, $consolidado->aprobado_por);
        $this->assertDatabaseCount('compras', 0);
        $this->assertDatabaseCount('inventarios', 0);
    }

    public function test_coordinacion_adjunta_fotos_faltantes_en_un_consolidado_existente(): void
    {
        $this->actingAs($this->supervisor)->post(route('flujo.inspecciones.store'), $this->datosInspeccion())
            ->assertRedirect()->assertSessionHasNoErrors();
        $consolidado = $this->consolidar([Inspeccion::sole()->id], 'Consolidado pendiente de evidencia');
        $persona = $consolidado->participantes()->sole();
        $necesidad = $persona->necesidades()->sole();
        config(['flujo.evidencia_por_costo' => true]);

        $detalle = route('flujo.consolidados.show', $consolidado);
        $this->actingAs($this->coordinador)->get($detalle)->assertOk()
            ->assertSeeText('Adjunta fotografías de COL-001 · P-001 antes de aprobar.')
            ->assertSee('name="fotos_ajuste['.$necesidad->id.']"', false);
        $this->postJson(route('flujo.consolidados.transicion', [$consolidado, 'aprobar']), [
            'version' => $consolidado->eventos()->max('id'),
        ])->assertUnprocessable()->assertJsonPath('errors.fotos_ajuste.0', 'Faltan fotografías de COL-001 · P-001.');
        $this->assertSame('enviado', $consolidado->refresh()->estado);

        $this->postJson(route('flujo.consolidados.transicion', [$consolidado, 'ajustar']), [
            'version' => $consolidado->eventos()->max('id'), 'participante_id' => $persona->id,
            'producto_codigo' => 'P-002', 'cantidad_nueva' => 1, 'nota' => 'Agregar casco.',
        ])->assertUnprocessable()->assertJsonPath('errors.fotos_ajuste.0', 'Adjunta una foto del artículo actual para COL-001 · P-002.');

        $this->estado($consolidado, 'ajustar', [
            'participante_id' => $persona->id, 'cantidades' => [$necesidad->id => $necesidad->cantidad],
            'nota' => 'Se adjunta la evidencia pendiente.',
            'fotos_ajuste' => [$necesidad->id => UploadedFile::fake()->image('arnes-pendiente.jpg')],
        ]);
        $this->assertSame('P-001', $necesidad->fotos()->sole()->producto_codigo);
        $this->assertSame(1, $necesidad->fresh()->cantidad);
        $this->get($detalle)->assertOk()->assertDontSeeText('Adjuntar foto requerida');
        $this->estado($consolidado, 'aprobar');
        $this->assertSame('aprobado', $consolidado->refresh()->estado);
        $this->assertDatabaseCount('compras', 0);
        $this->assertDatabaseCount('inventarios', 0);
    }

    public function test_compra_parcial_reintentos_recordatorios_y_saldo_del_proveedor(): void
    {
        $this->permisosNuevos($this->central, ['compras.recibir', 'compras.programar', 'flujo.seguimiento', 'flujo.indicadores']);
        $a = $this->aprobado('Primer requerimiento', 2);
        $b = $this->aprobado('Segundo requerimiento', 3);
        $this->actingAs($this->central->fresh());
        $datos = $this->datosCompra('DOS-RECEPCIONES', ['P-001', 'P-002'], [5, 2], [
            'recibida' => [1, 0], 'recepcion_estimada' => [today()->addDays(3)->toDateString(), today()->addDays(20)->toDateString()],
            'consolidados' => [$a->id, $b->id], 'distribucion' => [$a->id => [bin2hex('P-001') => 2], $b->id => [bin2hex('P-001') => 3]],
        ]);
        $this->post(route('operador.compras.store'), $datos)->assertRedirect()->assertSessionHasNoErrors();
        $compra = DB::table('compras')->sole();
        $detalle = DB::table('compra_detalles')->where('producto_codigo', 'P-001')->sole();
        $this->assertSame('84.00', number_format((float) $compra->total_factura, 2, '.', ''));
        $this->assertSame(1, $this->saldo('P-001'));
        $this->assertSame(0, $this->saldo('P-002'));
        $this->assertDatabaseCount('movimientos', 1);
        $this->post(route('operador.compras.store'), $datos)->assertRedirect();
        $this->assertDatabaseCount('compras', 1);
        $this->assertDatabaseCount('movimientos', 1);
        $plan = app(\App\Services\PlanCompras::class);
        $this->assertSame(1, $plan->avance(collect([$a]))->sole()['recibida']);
        $this->assertSame(0, $plan->avance(collect([$b]))->sole()['recibida']);
        $this->assertCount(0, $plan->recepcionesDe($b));
        $this->assertSame(1, $plan->recepcionesDe($a)->sum('cantidad'));
        $this->assertFalse($plan->puedeCerrar($a));
        $this->artisan('compras:recordar-recepciones')->assertSuccessful();
        $this->artisan('compras:recordar-recepciones')->assertSuccessful();
        $this->assertCount(1, $this->central->notifications()->get()->where('data.tipo', 'proveedor_pendiente'));

        $ruta = route('operador.compras.recibir', $compra->id);
        $recepcion = ['solicitud_id' => (string) Str::uuid(), 'detalle_id' => $detalle->id, 'cantidad' => 2,
            'recibida_en' => now()->toDateTimeString()];
        $this->actingAs($this->regional)->postJson($ruta, $recepcion)->assertForbidden();
        $this->actingAs($this->central->fresh())->post($ruta, $recepcion)->assertSessionHasNoErrors();
        $this->postJson($ruta, $recepcion)->assertUnprocessable()->assertJsonValidationErrors('solicitud_id');
        $this->assertSame(3, $this->saldo('P-001'));
        $this->assertSame(2, $plan->avance(collect([$a]))->sole()['recibida']);
        $this->assertSame(1, $plan->avance(collect([$b]))->sole()['recibida']);
        $this->assertSame(1, $plan->recepcionesDe($b)->sole()->cantidad);
        $this->assertSame(2, $plan->recepcionesDe($a)->sum('cantidad'));
        $this->assertTrue($plan->puedeCerrar($a));
        $this->assertFalse($plan->puedeCerrar($b));
        $this->postJson($ruta, [...$recepcion, 'solicitud_id' => (string) Str::uuid(), 'cantidad' => 3])
            ->assertUnprocessable()->assertJsonValidationErrors('cantidad');
        $this->patch(route('operador.compras.programar', $compra->id), [
            'detalle_id' => $detalle->id, 'recepcion_estimada' => today()->subDay()->toDateString(), 'motivo' => 'Nueva fecha informada.',
        ])->assertSessionHasNoErrors();
        foreach ([['Primer requerimiento', 0], ['Segundo requerimiento', 1], ['requerimiento', 1]] as [$q, $atrasos]) {
            $this->get(route('flujo.seguimiento.indicadores', ['q' => $q]))->assertOk()
                ->assertViewHas('resumen', fn ($r) => $r['Líneas de factura atrasadas'] === $atrasos);
        }
        $this->get(route('operador.compras.index', ['buscar' => 'Casco QA']))->assertOk()
            ->assertViewHas('compras', fn ($p) => $p->total() === 1);
        $this->get(route('operador.compras.show', $compra->id))->assertOk()->assertSee('Atrasado')->assertSee('3 de 5 recibidas');
        $this->get(route('operador.compras.index', ['proveedor_pendiente' => 1]))->assertOk()->assertSee('Productos pendientes del proveedor');
        $this->artisan('compras:recordar-recepciones')->assertSuccessful();
        $this->assertCount(2, $this->central->notifications()->get()->where('data.tipo', 'proveedor_pendiente'));
        $this->post($ruta, [...$recepcion, 'solicitud_id' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->assertSame(5, $this->saldo('P-001'));
        $this->assertTrue($plan->puedeCerrar($b));
        $this->assertDatabaseCount('compra_recepciones', 3);
        $this->assertDatabaseCount('movimientos', 3);
        $this->artisan('compras:recordar-recepciones')->assertSuccessful();
        $this->assertCount(2, $this->central->notifications()->get()->where('data.tipo', 'proveedor_pendiente'));
    }

    public function test_despacho_regional_verifica_diferencias_sin_mover_dos_veces_el_inventario(): void
    {
        $consolidado = $this->operacionAprobada(1, 0);
        $this->central->regionesOperativas()->attach($this->norte);
        $this->regional->regionesOperativas()->attach($this->norte);
        $this->permisosNuevos($this->central, ['despachos.consultar', 'despachos.crear', 'flujo.seguimiento', 'flujo.indicadores']);
        $this->permisosNuevos($this->regional, ['despachos.consultar', 'despachos.recibir', 'asignaciones.documentacion_regional']);
        $this->stock('P-001', 2, 250);
        Colaborador::create(['codigo' => 'COL-003', 'nombre' => 'Persona de Norte', 'puesto' => 'Operación', 'estado' => 'Activo', 'region_id' => $this->norte->id]);
        $this->actingAs($this->central->fresh());
        $datos = ['modalidad' => 'regional', 'items' => [['producto_codigo' => 'P-001', 'bodega_id' => $this->bodega->id]]];
        $this->post(route('operador.asignaciones.store'), $datos + [
            'solicitud_id' => (string) Str::uuid(), 'colaborador_codigo' => 'COL-001', 'consolidado_id' => $consolidado->id,
        ])->assertSessionHasNoErrors();
        $this->post(route('operador.asignaciones.store'), $datos + [
            'solicitud_id' => (string) Str::uuid(), 'colaborador_codigo' => 'COL-003',
        ])->assertSessionHasNoErrors();
        $asignaciones = AsignacionInventario::with('entrega')->get()->keyBy('colaborador_codigo');
        $this->assertSame(0, $this->saldo('P-001'));
        $this->assertNull($asignaciones['COL-001']->entrega->disponible_preparacion_en);
        $this->get(route('flujo.seguimiento.show', $consolidado))->assertOk()->assertViewHas('etapa', 'despachar');
        $this->get(route('flujo.despachos.index'))->assertOk()->assertSee('Entregas preparadas en central');
        $envio = ['entregas' => $asignaciones->pluck('grupo_asignacion')->all(), 'bodega_destino_id' => $this->regional->bodega_id];
        $this->post(route('flujo.despachos.store'), $envio)->assertSessionHasNoErrors();
        $this->postJson(route('flujo.despachos.store'), $envio)->assertUnprocessable()->assertJsonValidationErrors('entregas');
        $despacho = \App\Models\DespachoRegional::with('lineas.asignacion')->sole();
        $this->assertCount(1, $this->regional->notifications()->get()->where('data.tipo', 'despacho_enviado'));
        $this->get(route('flujo.seguimiento.show', $consolidado))->assertOk()->assertViewHas('etapa', 'entregar');
        $this->actingAs($this->ajeno)->get(route('flujo.despachos.show', $despacho))->assertForbidden();
        $this->actingAs($this->regional->fresh())->get(route('flujo.despachos.show', $despacho))->assertOk();
        $lineas = $despacho->lineas->keyBy('asignacion.colaborador_codigo');
        $condiciones = [$lineas['COL-001']->id => 'recibido', $lineas['COL-003']->id => 'danado'];
        $recibir = route('flujo.despachos.recibir', $despacho);
        $this->postJson($recibir, ['condiciones' => $condiciones])->assertUnprocessable()->assertJsonValidationErrors('notas.'.$lineas['COL-003']->id);
        $this->post($recibir, ['condiciones' => $condiciones, 'notas' => [$lineas['COL-003']->id => 'Daño en el transporte.']])
            ->assertSessionHasNoErrors();
        $this->assertNotNull($asignaciones['COL-001']->entrega->refresh()->disponible_preparacion_en);
        $this->assertNull($asignaciones['COL-003']->entrega->refresh()->disponible_preparacion_en);
        $this->assertDatabaseCount('asignacion_movimientos', 2);
        $this->assertDatabaseMissing('inventarios', ['bodega_id' => $this->regional->bodega_id, 'producto_codigo' => 'P-001']);
        $this->assertCount(1, $this->central->notifications()->get()->where('data.tipo', 'despacho_diferencias'));

        $grupo = $asignaciones['COL-001']->grupo_asignacion;
        $this->post(route('operador.asignaciones.confirmar_recepcion', $grupo), [
            'medio_confirmacion' => 'presencial', 'recibida_en' => now()->toDateTimeString(),
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->central->fresh())->get(route('operador.asignaciones.pdf', $grupo))->assertOk();
        $this->post(route('operador.asignaciones.documento_entrega', $grupo), [
            'pdf_firmado' => UploadedFile::fake()->create('hoja-firmada.pdf', 2, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        $this->get(route('flujo.seguimiento.show', $consolidado))->assertOk()
            ->assertSee('Despacho regional enviado')->assertSee('Hoja firmada recibida')->assertSee('Entrega completa y documentada');
        $this->get(route('flujo.seguimiento.indicadores', ['region_id' => $this->norte->id]))->assertOk()->assertSee('Hojas firmadas vencidas');
        $this->actingAs($this->ajeno)->get(route('flujo.seguimiento.show', $consolidado))->assertForbidden();
    }

    public function test_excel_de_pendientes_separa_la_cantidad_disponible_de_la_espera_del_proveedor(): void
    {
        $consolidado = $this->operacionAprobada(2, 0);
        $this->stock('P-001', 1, 40);
        $this->actingAs($this->central)->post(route('operador.compras.store'), $this->datosCompra('EXCEL-PROVEEDOR', ['P-001'], [1], [
            'recibida' => [0], 'recepcion_estimada' => [today()->addDays(7)->toDateString()],
            'consolidados' => [$consolidado->id], 'distribucion' => [$consolidado->id => [bin2hex('P-001') => 1]],
        ]))->assertSessionHasNoErrors();
        $this->getJson(route('operador.asignaciones.contexto', ['colaborador_codigo' => 'COL-001', 'consolidado_id' => $consolidado->id]))
            ->assertOk()->assertJsonPath('productos.0.pendiente_proveedor', 1);
        $this->getJson(route('operador.asignaciones.productos_disponibles', ['colaborador_codigo' => 'COL-001',
            'consolidado_id' => $consolidado->id, 'bodega_id' => $this->bodega->id]))
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.nuevo', 1);
        $descarga = $this->get(route('flujo.importar.pendientes', ['consolidado_id' => $consolidado->id]))->assertOk();
        $libro = $this->libroDescargado($descarga->streamedContent());
        $this->assertEquals(1, $libro->getSheetByName('Asignaciones')->getCell('C2')->getValue());
        $this->assertEquals(1, $libro->getSheetByName('Recepciones pendientes')->getCell('C2')->getValue());
        $this->post(route('flujo.importar.preview'), ['excel' => $this->subirLibro($libro)])->assertRedirect()->assertSessionHasNoErrors();
        $lote = ImportacionAsignacion::sole();
        $this->post(route('flujo.importar.confirmar', $lote))->assertSessionHasNoErrors();
        $this->assertSame(0, $this->saldo('P-001'));
        $this->assertDatabaseCount('asignaciones_inventarios', 1);
        $necesidad = $consolidado->participantes()->sole()->necesidades()->sole();
        $this->assertSame(1, $necesidad->cantidad - $necesidad->asignaciones()->count());
    }

    public function test_pedido_puede_recibir_factura_posterior_sin_recrear_lineas_ni_movimientos(): void
    {
        $this->permisosNuevos($this->central, ['compras.recibir']);
        $pedido = $this->datosCompra('NO-USADO', ['P-002'], [2], [
            'no_pedido' => 'PEDIDO-01', 'fecha_pedido' => today()->toDateString(), 'recepcion_estimada' => [today()->addDays(10)->toDateString()],
        ]);
        unset($pedido['no_factura'], $pedido['fecha_compra']);
        $this->actingAs($this->central->fresh())->post(route('operador.compras.store'), $pedido)->assertSessionHasNoErrors();
        $compra = DB::table('compras')->sole();
        $detalle = DB::table('compra_detalles')->sole();
        $this->assertNull($compra->no_factura);
        $this->assertSame(0, $this->saldo('P-002'));
        $this->post(route('operador.compras.store'), $pedido)->assertRedirect();
        $this->assertDatabaseCount('compras', 1);
        $this->get(route('operador.compras.show', $compra->id))->assertOk()->assertSee('Pedido PEDIDO-01');
        $this->post(route('operador.compras.recibir', $compra->id), [
            'solicitud_id' => (string) Str::uuid(), 'detalle_id' => $detalle->id, 'cantidad' => 1, 'recibida_en' => now()->toDateTimeString(),
        ])->assertSessionHasNoErrors();
        $facturar = route('operador.compras.facturar', $compra->id);
        $this->patch($facturar, [
            'no_factura' => 'FACTURA-PEDIDO', 'fecha_compra' => today()->toDateString(),
            'factura_pdf' => UploadedFile::fake()->create('factura.pdf', 2, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        $this->patchJson($facturar, ['no_factura' => 'FACTURA-PEDIDO', 'fecha_compra' => today()->toDateString()])
            ->assertUnprocessable()->assertJsonValidationErrors('no_factura');
        $this->assertDatabaseHas('compras', ['id' => $compra->id, 'no_pedido' => 'PEDIDO-01', 'no_factura' => 'FACTURA-PEDIDO']);
        $this->assertDatabaseCount('compras', 1);
        $this->assertDatabaseCount('compra_detalles', 1);
        $this->assertDatabaseCount('compra_archivos', 1);
        $this->assertDatabaseCount('movimientos', 1);
        $this->assertSame(1, $this->saldo('P-002'));
    }

    public function test_referencia_economica_usa_limites_exactos_y_conserva_la_politica_del_evento(): void
    {
        $politica = app(\App\Services\PoliticaReferenciaEconomica::class);
        $total = 12 * 30 * 86400;
        foreach ([
            [$total, 100, 400], [3 * $total / 4, 100, 400], [3 * $total / 4 - 1, 75, 300],
            [$total / 2, 75, 300], [$total / 2 - 1, 50, 200], [$total / 4, 50, 200],
            [$total / 4 - 1, 25, 100], [1, 25, 100], [0, 0, 0],
        ] as [$restante, $porcentaje, $importe]) {
            $calculo = $politica->calcular('robo', 400, 12, (int) $restante);
            $this->assertSame($porcentaje, $calculo['porcentaje']);
            $this->assertSame((float) $importe, $calculo['importe']);
        }
        $sinDatos = $politica->calcular('faltante_baja', null, null, null);
        $this->assertNull($sinDatos['importe']);
        $this->assertCount(3, $sinDatos['falta']);
        $this->assertNull($politica->calcular('desgaste', 400, 12, $total));

        $this->stock('P-001', 2, 400);
        $ruta = route('operador.asignaciones.store');
        $base = ['colaborador_codigo' => 'COL-001', 'items' => [['producto_codigo' => 'P-001', 'bodega_id' => $this->bodega->id]]];
        $this->actingAs($this->central)->post($ruta, $base + ['solicitud_id' => (string) Str::uuid()])
            ->assertSessionHasNoErrors();
        $base['items'][0]['motivo_asignacion'] = 'robo_injustificado';
        $base['items'][0]['sustituir_asignacion_id'] = AsignacionInventario::sole()->id;
        $this->post($ruta, $base + ['solicitud_id' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $alerta = AlertaReemplazo::sole();
        $guardada = $alerta->referencia_calculo;
        app(\App\Sistema\Ajustes::class)->guardar('general', ['referencia_economica' => [
            'limites' => [20, 40, 60], 'porcentajes' => [80, 60, 40, 10], 'motivos' => ['robo_injustificado'],
        ]], 'parametros');
        $this->assertSame(320.0, app(\App\Services\PoliticaReferenciaEconomica::class)->calcular('robo_injustificado', 400, 12, $total)['importe']);
        $this->assertSame($guardada, $alerta->refresh()->referencia_calculo);
        $this->assertSame('400.00', $alerta->referencia_proporcional);
        $this->assertFalse($alerta->descuento_aplicable);
    }

    private function permisosNuevos(User $usuario, array $claves): void
    {
        foreach ($claves as $clave) {
            DB::table('sistema_permisos_usuario')->insert(['user_id' => $usuario->id, 'permiso' => $clave, 'permitido' => true]);
        }
    }

    private function operacionAprobada(int $cantidadNorte, int $cantidadSur): Consolidado
    {
        $this->sur->coordinador()->associate($this->coordinador)->save();
        $this->actingAs($this->supervisor)->post(route('flujo.inspecciones.store'), $this->datosInspeccion($cantidadNorte))->assertRedirect();
        if ($cantidadSur > 0) {
            $this->post(route('flujo.inspecciones.store'), [...$this->datosInspeccion($cantidadSur),
                'region_id' => $this->sur->id, 'colaborador_codigo' => 'COL-002'])->assertRedirect();
        }
        $consolidado = $this->consolidar(Inspeccion::pluck('id')->all(), 'Dotación de prueba');
        $this->actingAs($this->coordinador);
        $this->estado($consolidado, 'aprobar');

        return $consolidado->fresh();
    }

    private function libroDescargado(string $contenido): \PhpOffice\PhpSpreadsheet\Spreadsheet
    {
        $ruta = tempnam(sys_get_temp_dir(), 'edson-pendientes-');
        try {
            file_put_contents($ruta, $contenido);

            return IOFactory::createReader('Xlsx')->load($ruta);
        } finally {
            unlink($ruta);
        }
    }

    private function subirLibro(\PhpOffice\PhpSpreadsheet\Spreadsheet $libro): UploadedFile
    {
        ob_start();
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($libro))->save('php://output');

        return UploadedFile::fake()->createWithContent('asignaciones.xlsx', ob_get_clean());
    }

    private function consolidar(array $ids, string $nombre): Consolidado
    {
        $this->actingAs($this->central)->post(route('flujo.consolidados.store'), [
            'nombre' => $nombre, 'desde' => today()->toDateString(), 'hasta' => today()->toDateString(), 'inspecciones' => $ids,
        ])->assertRedirect()->assertSessionHasNoErrors();

        return Consolidado::where('nombre', $nombre)->sole();
    }

    private function datosCompra(string $factura, array $productos, array $cantidades, array $extra = []): array
    {
        return $extra + [
            'fecha_compra' => today()->toDateString(), 'no_factura' => $factura, 'proveedor_tipo' => 'nuevo',
            'proveedor_nombre' => 'Proveedor A', 'autorizado_por' => 'Gerencia QA', 'forma_pago' => 'Al contado', 'producto_tipo' => array_fill(0, count($productos), 'existente'),
            'producto_codigo' => $productos, 'cantidad' => $cantidades, 'precio_unitario' => array_fill(0, count($productos), '12.00'),
        ];
    }

    private function datosConstancia(Consolidado $consolidado, array $propuestas): array
    {
        return [
            'consolidados' => [$consolidado->id], 'medio' => 'Correo', 'fecha' => today()->toDateString(),
            'autorizo' => 'Gerencia QA', 'referencia' => 'Correo QA', 'propuestas' => $propuestas,
        ];
    }

    private function datosInspeccion(int $cantidad = 1): array
    {
        return ['proceso_id' => DB::table('procesos_inspeccion')->orderBy('id')->value('id'),
            'solicitud_id' => (string) Str::uuid(), 'fecha' => today()->toDateString(), 'region_id' => $this->norte->id,
            'colaborador_codigo' => 'COL-001', 'cantidades' => [$this->articulo => $cantidad],
        ];
    }

    private function aprobado(string $nombre, int $cantidad): Consolidado
    {
        $fila = Consolidado::create(['nombre' => $nombre, 'coordinador_id' => $this->coordinador->id, 'operador_id' => $this->central->id,
            'desde' => today(), 'hasta' => today(), 'estado' => 'aprobado', 'aprobado_por' => $this->coordinador->id, 'aprobado_en' => now()]);
        $fila->lineas()->create(['producto_codigo' => 'P-001', 'original' => $cantidad, 'cantidad' => $cantidad]);
        $fila->eventos()->create(['accion' => 'aprobar', 'cambios' => [], 'user_id' => $this->coordinador->id]);

        return $fila;
    }

    private function estado(Consolidado $consolidado, string $accion, array $datos = []): void
    {
        $this->post(route('flujo.consolidados.transicion', [$consolidado, $accion]), [
            'version' => $consolidado->eventos()->max('id'), ...$datos,
        ])->assertSessionHasNoErrors()->assertRedirect();
    }

    private function stock(string $codigo, int $cantidad, ?float $valor = null): void
    {
        DB::transaction(fn () => app(InventarioStockService::class)->incrementar($this->bodega->id, $codigo, $cantidad, $valor));
    }

    private function saldo(string $codigo): int
    {
        return (int) DB::table('inventarios')->where('bodega_id', $this->bodega->id)->where('producto_codigo', $codigo)->sum('cantidad');
    }

    private function xlsx(array $filas): UploadedFile
    {
        $archivo = tempnam(sys_get_temp_dir(), 'edson-excel-');
        try {
            app(ExcelAsignaciones::class)->plantilla()->save($archivo);
            $libro = IOFactory::createReader('Xlsx')->load($archivo);
            $libro->getActiveSheet()->fromArray($filas, startCell: 'A2');
            (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($libro))->save($archivo);
            $libro->disconnectWorksheets();

            return UploadedFile::fake()->createWithContent('asignaciones.xlsx', file_get_contents($archivo));
        } finally {
            unlink($archivo);
        }
    }
}
