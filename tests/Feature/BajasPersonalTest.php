<?php

namespace Tests\Feature;

use App\Models\AsignacionInventario;
use App\Models\BajaPersonal;
use App\Models\Bodega;
use App\Models\Colaborador;
use App\Models\Producto;
use App\Models\Region;
use App\Models\User;
use App\Services\InventarioStockService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Support\RefreshDatabase;
use Tests\TestCase;

class BajasPersonalTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $supervisor;
    private User $almacenista;
    private User $rrhh;
    private User $ajeno;
    private Region $region;
    private Bodega $central;
    private Bodega $destino;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('documentos');
        DB::table('roles')->insert([
            ['id' => 1, 'nombre' => 'Administrador'], ['id' => 2, 'nombre' => 'Almacenista'],
            ['id' => 3, 'nombre' => 'Supervisor'], ['id' => 4, 'nombre' => 'Recursos Humanos'],
        ]);
        $this->central = Bodega::create(['nombre' => 'Central QA', 'tipo' => 'Principal']);
        $this->destino = Bodega::create(['nombre' => 'Norte QA', 'tipo' => 'Regional']);
        $sur = Bodega::create(['nombre' => 'Sur QA', 'tipo' => 'Regional']);
        $this->region = Region::create(['nombre' => 'Región Norte QA', 'activa' => true]);
        $otra = Region::create(['nombre' => 'Región Sur QA', 'activa' => true]);
        $this->admin = User::factory()->create(['role_id' => 1]);
        $this->supervisor = User::factory()->create(['role_id' => 3]);
        $this->almacenista = User::factory()->create(['role_id' => 2, 'bodega_id' => $this->destino->id]);
        $this->rrhh = User::factory()->create(['role_id' => 4]);
        $this->ajeno = User::factory()->create(['role_id' => 4, 'bodega_id' => $sur->id]);
        $this->supervisor->regionesOperativas()->attach($this->region);
        $this->supervisor->almacenistasAsignados()->attach($this->almacenista);
        $this->rrhh->regionesOperativas()->attach($this->region);
        $this->ajeno->regionesOperativas()->attach($otra);
        $this->permisos($this->supervisor, ['bajas.registrar']);
        $this->permisos($this->almacenista, ['bajas.verificar']);
        $this->permisos($this->rrhh, ['bajas.expediente_consultar', 'bajas.expediente_exportar', 'bajas.gestionar']);
        $this->permisos($this->ajeno, ['bajas.expediente_consultar', 'bajas.expediente_exportar']);
    }

    public function test_recepcion_preserva_custodia_y_verificacion_distribuye_saldo_e_incide_una_sola_vez(): void
    {
        $this->central->update(['nombre' => 'COCI', 'ubicacion' => 'Salcajá']);
        $this->destino->update(['nombre' => 'COCI', 'ubicacion' => 'San Marcos']);
        config(['inventario.seguimiento_unidades' => true]);
        $persona = $this->persona('QA-001');
        $this->entregar($persona, ['CASCO' => 100, 'GUANTE' => 120, 'LENTE' => null]);
        $asignaciones = $persona->asignaciones()->get()->keyBy('producto_codigo');
        $original = $asignaciones->mapWithKeys(fn ($fila) => [$fila->id => $this->condicion('buen_estado')])->all();
        $ruta = route('bajas.store', $persona);
        $datos = $this->datos($original);
        $this->actingAs($this->supervisor->fresh())->get(route('bajas.create', $persona))->assertOk()->assertSee('CASCO')
            ->assertSeeText('COCI - Salcajá')->assertSeeText('COCI - San Marcos');
        $this->postJson($ruta, array_replace($datos, ['bodega_id' => $this->central->id]))->assertForbidden();
        $this->postJson($ruta, array_replace($datos, ['articulos' => []]))->assertUnprocessable();
        $this->post($ruta, $datos + ['evidencia' => UploadedFile::fake()->create('evidencia.pdf', 2, 'application/pdf')])
            ->assertRedirect()->assertSessionHasNoErrors();

        $baja = BajaPersonal::sole();
        $show = route('bajas.show', $baja);
        $verificar = route('bajas.verificar', $baja);
        $this->assertSame('pendiente', $baja->estado);
        $this->assertSame(['COCI'], $baja->lineas->pluck('custodia.bodega')->unique()->values()->all());
        $this->assertSame(3, $persona->asignaciones()->custodiaAbierta()->count());
        $this->assertDatabaseCount('asignacion_movimientos', 3);
        $this->assertDatabaseMissing('inventarios', ['bodega_id' => $this->destino->id]);
        $this->assertSame(0, $this->avisos($this->rrhh));
        $this->get(route('bajas.index'))->assertOk()->assertSee('3 recibidos');
        $this->get(route('bajas.evidencia', $baja))->assertDownload('evidencia.pdf');
        $this->postJson($ruta, $datos)->assertForbidden();
        $this->permisos($this->supervisor, ['bajas.verificar']);
        DB::table('bodega_usuario_operativa')->insert(['user_id' => $this->supervisor->id, 'bodega_id' => $this->destino->id, 'opera_inventario' => true]);
        $this->actingAs($this->supervisor->fresh())->postJson($verificar, ['confirmar' => true, 'articulos' => $original])->assertForbidden();
        $this->actingAs($this->admin)->postJson(route('devoluciones.registrar', $persona), [
            'solicitud_id' => (string) Str::uuid(), 'articulos' => $original,
        ])->assertUnprocessable()->assertJsonValidationErrors('articulos');

        $this->actingAs($this->rrhh->fresh())->get($show)->assertNotFound();
        $cambio = $original;
        $cambio[$asignaciones['GUANTE']->id] = $this->condicion('danado');
        $cambio[$asignaciones['LENTE']->id] = $this->condicion('sin_retorno');
        $this->actingAs($this->almacenista->fresh())->get($show)->assertOk()->assertSee('Confirmar devolución');
        $this->postJson($verificar, ['articulos' => $cambio, 'confirmar' => 1])->assertUnprocessable()
            ->assertJsonValidationErrors('justificacion');
        $confirmacion = ['articulos' => $cambio, 'confirmar' => 1, 'justificacion' => 'Clasificación corregida en revisión física.'];
        $this->post($verificar, $confirmacion)->assertRedirect($show)->assertSessionHasNoErrors();
        $this->postJson($verificar, $confirmacion)->assertUnprocessable();
        $this->assertDatabaseCount('asignacion_movimientos', 6);
        $this->assertDatabaseCount('incidencias_inventario', 2);
        $this->assertDatabaseHas('inventarios', ['bodega_id' => $this->destino->id, 'producto_codigo' => 'CASCO', 'stock_tipo' => 'usado', 'cantidad' => 1]);
        $this->assertDatabaseHas('inventarios', ['bodega_id' => $this->destino->id, 'producto_codigo' => 'GUANTE', 'stock_tipo' => 'danado', 'cantidad' => 1]);
        $this->assertDatabaseMissing('inventarios', ['bodega_id' => $this->destino->id, 'producto_codigo' => 'LENTE']);
        $this->assertDatabaseHas('asignacion_movimientos', ['grupo_devolucion' => $baja->grupo, 'estado_devolucion' => 'sin_retorno', 'bodega_retorno_id' => null]);
        $this->assertDatabaseHas('inventario_existencias', ['producto_codigo' => 'CASCO', 'condicion' => 'usado', 'bodega_id' => $this->destino->id]);
        $this->assertSame(0, $persona->asignaciones()->custodiaAbierta()->count());
        $this->assertSame('Activo', $persona->fresh()->estado);
        $this->assertSame(1, $this->avisos($this->rrhh));
        $this->assertSame(0, $this->avisos($this->ajeno));

        $lineas = $baja->lineas()->get()->keyBy('asignacion_id');
        $guante = $lineas[$asignaciones['GUANTE']->id];
        $this->assertSame($original[$guante->asignacion_id], $guante->recepcion);
        $this->assertSame($cambio[$guante->asignacion_id], $guante->verificacion);
        $this->assertGreaterThan(0, $guante->incidencias['danado']['importe']);
        $this->assertNull($lineas[$asignaciones['LENTE']->id]->incidencias['sin_retorno']['importe']);

        $this->actingAs($this->ajeno->fresh())->get($show)->assertNotFound();
        $this->get(route('bajas.exportar', [$baja, 'pdf']))->assertNotFound();
        $this->actingAs($this->rrhh->fresh())->get($show)->assertOk()->assertSee('No calculable')->assertSee('Clasificación corregida');
        $actuar = route('bajas.seguimiento', $baja);
        $this->post($actuar, ['nota' => 'Caso documentado.'])->assertRedirect($show)->assertSessionHasNoErrors();
        $this->post($actuar, ['nota' => 'Se finaliza la evaluación.', 'cierre' => 1])->assertRedirect($show)->assertSessionHasNoErrors();
        $this->postJson($actuar, ['nota' => 'Reintento', 'cierre' => 1])->assertUnprocessable();
        $this->assertSame('cerrada', $baja->fresh()->estado);
        $this->assertDatabaseCount('bajas_personal_actuaciones', 2);

        $excel = $this->get(route('bajas.exportar', [$baja, 'excel']))->assertDownload('expediente-baja-'.$baja->id.'.xlsx');
        $archivo = $excel->baseResponse->getFile()->getPathname();
        try {
            $libro = IOFactory::load($archivo);
            $this->assertSame(['Resumen', 'Productos', 'Incidencias', 'Actuaciones'], $libro->getSheetNames());
            $this->assertSame('COCI - Salcajá', $libro->getSheetByName('Productos')->getCell('C8')->getValue());
            $this->assertStringContainsString('No calculable', $libro->getSheetByName('Incidencias')->getCell('L9')->getValue());
            $this->assertSame('Se finaliza la evaluación.', $libro->getSheetByName('Actuaciones')->getCell('D9')->getValue());
        } finally {
            unlink($archivo);
        }
        $pdf = $this->get(route('bajas.exportar', [$baja, 'pdf']))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
    }

    public function test_clasificacion_por_unidad_conserva_cantidades_y_admite_correccion_justificada(): void
    {
        config(['inventario.seguimiento_unidades' => false]);
        $persona = $this->persona('QA-RADIOS');
        $this->entregar($persona, ['CASCO' => 100]);
        $casco = $persona->asignaciones()->sole();
        Producto::create(['codigo' => 'CUERDA', 'nombre' => 'Cuerda', 'vida_util_meses' => 2]);
        $legado = AsignacionInventario::create([
            'grupo_asignacion' => (string) Str::uuid(), 'producto_codigo' => 'CUERDA', 'colaborador_codigo' => $persona->codigo,
            'bodega_id' => $this->central->id, 'user_id' => $this->admin->id, 'fecha' => today()->subMonth(),
            'cantidad_asignada' => 3, 'estado' => 'Activa',
        ]);
        $ruta = route('bajas.store', $persona);
        $datos = ['bodega_id' => $this->destino->id, 'recibido_en' => now()->subHour()->toDateTimeString(), 'motivo' => 'renuncia'];
        $marcas = [$casco->id => ['buen_estado'], $legado->id => ['buen_estado', 'danado', 'sin_retorno']];

        $this->actingAs($this->supervisor)->get(route('bajas.create', $persona))->assertOk()
            ->assertSee('type="radio"', false)->assertDontSee('type="number"', false)
            ->assertSee('name="clasificacion['.$casco->id.'][0]"', false)
            ->assertDontSee('name="clasificacion['.$casco->id.'][1]"', false)->assertSeeText('Unidad 3 de 3');
        $this->postJson($ruta, $datos + ['clasificacion' => [$casco->id => ['buen_estado']]])
            ->assertUnprocessable()->assertJsonValidationErrors('articulos.'.$legado->id);
        $this->postJson($ruta, $datos + ['clasificacion' => array_replace($marcas, [$legado->id => [0 => 'buen_estado', 2 => 'sin_retorno']])])
            ->assertUnprocessable()->assertJsonValidationErrors('clasificacion.'.$legado->id);
        $this->postJson($ruta, $datos + ['clasificacion' => array_replace($marcas, [$casco->id => ['indefinido']])])
            ->assertUnprocessable()->assertJsonValidationErrors('clasificacion.'.$casco->id.'.0');
        $this->postJson($ruta, $datos + ['clasificacion' => array_replace($marcas, [$casco->id => ['buen_estado', 'danado']])])
            ->assertUnprocessable()->assertJsonValidationErrors('articulos.'.$casco->id);
        $this->assertDatabaseCount('bajas_personal', 0);
        $this->post($ruta, $datos + ['clasificacion' => $marcas])->assertRedirect()->assertSessionHasNoErrors();

        $baja = BajaPersonal::sole();
        $show = route('bajas.show', $baja);
        $linea = $baja->lineas()->where('asignacion_id', $legado->id)->sole();
        $original = ['buen_estado' => 1, 'danado' => 1, 'sin_retorno' => 1];
        $this->assertSame(3, $linea->cantidad);
        $this->assertEquals($original, $linea->recepcion);
        $this->assertDatabaseMissing('inventarios', ['bodega_id' => $this->destino->id]);

        $this->actingAs($this->almacenista)->get($show)->assertOk()->assertSeeText('Unidad 3 de 3');
        $verificar = route('bajas.verificar', $baja);
        $marcas[$legado->id][1] = 'buen_estado';
        $confirmacion = ['confirmar' => 1, 'clasificacion_json' => json_encode($marcas, JSON_THROW_ON_ERROR)];
        $this->from($show)->post($verificar, $confirmacion)->assertRedirect($show)->assertSessionHasErrors('justificacion')
            ->assertSessionHasInput('clasificacion.'.$legado->id.'.1', 'buen_estado');
        $this->assertDatabaseMissing('inventarios', ['bodega_id' => $this->destino->id]);
        $this->post($verificar, $confirmacion + ['justificacion' => 'Se revisó de nuevo la segunda unidad.'])
            ->assertRedirect($show)->assertSessionHasNoErrors();

        $this->assertSame('verificada', $baja->fresh()->estado);
        $this->assertSame('Se revisó de nuevo la segunda unidad.', $baja->fresh()->justificacion);
        $this->assertSame(3, $linea->fresh()->cantidad);
        $this->assertEquals($original, $linea->fresh()->recepcion);
        $this->assertEquals(['buen_estado' => 2, 'danado' => 0, 'sin_retorno' => 1], $linea->fresh()->verificacion);
        $this->assertDatabaseHas('inventarios', ['bodega_id' => $this->destino->id, 'producto_codigo' => 'CUERDA', 'stock_tipo' => 'usado', 'cantidad' => 2]);
        $this->assertDatabaseMissing('inventarios', ['bodega_id' => $this->destino->id, 'producto_codigo' => 'CUERDA', 'stock_tipo' => 'danado']);
        $this->assertSame(0, $persona->asignaciones()->custodiaAbierta()->count());
        $this->assertSame(1, $this->avisos($this->rrhh));
    }

    public function test_almacenista_confirma_baja_directa_en_su_bodega_una_sola_vez(): void
    {
        config(['inventario.seguimiento_unidades' => true]);
        $persona = $this->persona('QA-DIRECTA');
        $this->entregar($persona, ['CASCO' => 100, 'GUANTE' => 120, 'LENTE' => 40]);
        $articulos = $persona->asignaciones()->get()->mapWithKeys(fn ($fila) => [$fila->id => $this->condicion(match ($fila->producto_codigo) {
            'GUANTE' => 'danado', 'LENTE' => 'sin_retorno', default => 'buen_estado',
        })])->all();
        $datos = $this->datos($articulos) + ['directa' => 1, 'confirmar' => 1];
        $ruta = route('bajas.store', $persona);
        $formulario = route('bajas.create', [$persona, 'directa' => 1]);

        $this->permisos($this->supervisor, ['bajas.verificar']);
        $this->actingAs($this->supervisor->fresh())->postJson($ruta, $datos)->assertForbidden();
        $this->actingAs($this->almacenista->fresh())->get($formulario)->assertForbidden();
        $this->permisos($this->almacenista, ['bajas.registrar']);
        $this->almacenista->regionesOperativas()->attach($this->region);
        DB::table('bodega_usuario_operativa')->insert([
            'user_id' => $this->almacenista->id, 'bodega_id' => $this->central->id, 'opera_inventario' => false,
        ]);

        $this->actingAs($this->almacenista->fresh())->get(route('bajas.create', $persona))->assertOk()
            ->assertSee($formulario);
        $this->get($formulario)->assertOk()->assertSeeText('Registrar y confirmar devolución')
            ->assertViewHas('bodegas', fn ($bodegas) => $bodegas->modelKeys() === [$this->destino->id]);
        $this->postJson($ruta, array_replace($datos, ['bodega_id' => $this->central->id]))->assertForbidden();
        $this->postJson($ruta, array_diff_key($datos, ['confirmar' => true]))->assertUnprocessable()->assertJsonValidationErrors('confirmar');
        $this->assertDatabaseCount('bajas_personal', 0);

        $respuesta = $this->post($ruta, $datos)->assertSessionHasNoErrors();
        $baja = BajaPersonal::sole();
        $respuesta->assertRedirect(route('bajas.show', $baja));
        $this->assertSame('verificada', $baja->estado);
        $this->assertSame('renuncia', $baja->motivo);
        $this->assertSame($this->almacenista->id, $baja->recibido_por);
        $this->assertSame($this->almacenista->id, $baja->verificado_por);
        $this->assertNull($baja->custodia_pendiente);
        $this->assertSame($articulos, $baja->lineas->pluck('verificacion', 'asignacion_id')->all());
        $this->assertDatabaseHas('inventarios', ['bodega_id' => $this->destino->id, 'producto_codigo' => 'CASCO', 'stock_tipo' => 'usado', 'cantidad' => 1]);
        $this->assertDatabaseHas('inventarios', ['bodega_id' => $this->destino->id, 'producto_codigo' => 'GUANTE', 'stock_tipo' => 'danado', 'cantidad' => 1]);
        $this->assertDatabaseMissing('inventarios', ['bodega_id' => $this->destino->id, 'producto_codigo' => 'LENTE']);
        $movimientos = DB::table('asignacion_movimientos')->where('grupo_devolucion', $baja->grupo);
        $this->assertGreaterThan(0, (clone $movimientos)->where('estado_devolucion', 'buen_estado')->sole()->vida_restante_segundos);
        $this->assertDatabaseCount('incidencias_inventario', 2);
        $this->assertSame(0, $persona->asignaciones()->custodiaAbierta()->count());

        $this->postJson($ruta, $datos)->assertForbidden();
        $this->postJson(route('bajas.verificar', $baja), $datos)->assertUnprocessable();
        $this->assertSame(3, $movimientos->count());
        $this->assertDatabaseCount('bajas_personal', 1);
        $this->assertSame(1, $this->avisos($this->rrhh));
        $this->actingAs($this->rrhh->fresh())->get(route('bajas.show', $baja))->assertOk()->assertSeeText('Renuncia');
    }

    public function test_inventario_general_requiere_consulta_y_exportacion_independientes_y_excluye_danos(): void
    {
        config(['inventario.seguimiento_unidades' => false]);
        $persona = $this->persona('QA-002');
        $this->entregar($persona, ['CASCO' => 100]);
        $asignacion = $persona->asignaciones()->sole();
        $clasificacion = [$asignacion->id => $this->condicion('buen_estado')];
        $this->actingAs($this->supervisor->fresh())->post(route('bajas.store', $persona), $this->datos($clasificacion))->assertSessionHasNoErrors();
        $baja = BajaPersonal::sole();
        $linea = $baja->lineas()->sole();
        $linea->update(['recepcion' => array_reverse($linea->recepcion, true)]);
        $this->actingAs($this->almacenista->fresh())->post(route('bajas.verificar', $baja), [
            'confirmar' => 1, 'articulos' => $clasificacion,
        ])->assertSessionHasNoErrors();
        $this->assertSame(1, $this->avisos($this->rrhh));
        $this->assertDatabaseCount('incidencias_inventario', 0);
        DB::transaction(fn () => app(InventarioStockService::class)->incrementar($this->destino->id, 'CASCO', 2, 100));
        DB::table('inventarios')->insert(['bodega_id' => $this->destino->id, 'producto_codigo' => 'CASCO', 'stock_tipo' => 'danado', 'cantidad' => 9]);
        $url = route('inventario-general.index');
        $this->get($url)->assertForbidden();
        $cuenta = User::factory()->create(['role_id' => 3, 'bodega_id' => $this->destino->id]);
        $this->permisos($cuenta, ['inventario_general.consultar']);
        $this->actingAs($cuenta->fresh())->get($url.'?q=CASCO&orden=total&direccion=desc')->assertOk()
            ->assertViewHas('existencias', fn ($filas) => $filas->count() === 1 && (int) $filas->first()->nuevos === 2
                && (int) $filas->first()->usados === 1 && (int) $filas->first()->total === 3);
        $this->get($url.'?bodega='.$this->central->id)->assertOk()
            ->assertViewHas('existencias', fn ($filas) => $filas->isEmpty());
        $this->get(route('inventario-general.exportar'))->assertForbidden();
        $this->get(route('operador.asignaciones.create'))->assertForbidden();
        $this->get(route('operador.operaciones.traslados.create'))->assertForbidden();
        $this->permisos($cuenta, ['inventario_general.exportar']);
        $this->actingAs($cuenta->fresh())->get(route('inventario-general.exportar'))->assertDownload('inventario-general.xlsx');
    }

    public function test_verificacion_atomica_si_una_linea_no_se_puede_conciliar(): void
    {
        config(['inventario.seguimiento_unidades' => true]);
        $persona = $this->persona('QA-003');
        $this->entregar($persona, ['CASCO' => 100, 'LENTE' => 40]);
        $articulos = $persona->asignaciones()->get()->mapWithKeys(fn ($fila) => [$fila->id => $this->condicion('buen_estado')])->all();
        $this->actingAs($this->supervisor->fresh())->post(route('bajas.store', $persona), $this->datos($articulos))->assertSessionHasNoErrors();
        $baja = BajaPersonal::sole();
        DB::table('inventario_existencias')->where('producto_codigo', 'LENTE')->update(['condicion' => 'nuevo']);
        $this->actingAs($this->almacenista->fresh())->postJson(route('bajas.verificar', $baja), [
            'articulos' => $articulos, 'confirmar' => 1,
        ])->assertUnprocessable()->assertJsonValidationErrors('stock');
        $this->assertSame('pendiente', $baja->fresh()->estado);
        $this->assertSame(2, $persona->asignaciones()->custodiaAbierta()->count());
        $this->assertDatabaseMissing('inventarios', ['bodega_id' => $this->destino->id]);
        $this->assertDatabaseCount('asignacion_movimientos', 2);
        $this->assertDatabaseCount('incidencias_inventario', 0);
        $this->assertSame(0, $this->avisos($this->rrhh));
    }

    public function test_baja_directa_revierte_el_expediente_y_el_ingreso_si_falla_una_linea(): void
    {
        config(['inventario.seguimiento_unidades' => true]);
        $persona = $this->persona('QA-DIRECTA-FALLO');
        $this->entregar($persona, ['CASCO' => 100, 'LENTE' => 40]);
        $this->permisos($this->almacenista, ['bajas.registrar']);
        $this->almacenista->regionesOperativas()->attach($this->region);
        $articulos = $persona->asignaciones()->get()->mapWithKeys(fn ($fila) => [$fila->id => $this->condicion('buen_estado')])->all();
        DB::table('inventario_existencias')->where('producto_codigo', 'LENTE')->update(['condicion' => 'nuevo']);

        $this->actingAs($this->almacenista->fresh())->postJson(route('bajas.store', $persona), $this->datos($articulos) + [
            'directa' => 1, 'confirmar' => 1, 'evidencia' => UploadedFile::fake()->create('recepcion.pdf', 2, 'application/pdf'),
        ])->assertUnprocessable()->assertJsonValidationErrors('stock');
        $this->assertDatabaseCount('bajas_personal', 0);
        $this->assertDatabaseCount('bajas_personal_lineas', 0);
        $this->assertDatabaseCount('asignacion_movimientos', 2);
        $this->assertDatabaseMissing('inventarios', ['bodega_id' => $this->destino->id]);
        $this->assertSame(2, $persona->asignaciones()->custodiaAbierta()->count());
        $this->assertSame([], Storage::disk('documentos')->allFiles('bajas/recepciones'));
        $this->assertSame(0, $this->avisos($this->rrhh));
    }

    public function test_superadministracion_puede_limitar_y_ampliar_la_creacion_de_traslados_sin_quitar_recepcion(): void
    {
        config(['inventario.seguimiento_unidades' => false]);
        DB::table('sistema_superadministradores')->insert([
            'user_id' => $this->admin->id, 'activo' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('sistema_permisos_rol')->insert(['role_id' => 2, 'permiso' => 'traslados.crear', 'permitido' => false]);
        $ricardo = User::factory()->create(['name' => 'Ricardo QA', 'role_id' => 2, 'bodega_id' => $this->central->id]);
        $ajustar = fn (User $usuario) => $this->actingAs($this->admin)->put(route('sistema.usuario.permisos', $usuario), [
            'reglas' => ['traslados.crear' => 'permitir'], 'current_password' => 'password',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $ajustar($ricardo);
        Producto::create(['codigo' => 'TRAS-QA', 'nombre' => 'Casco de traslado']);
        DB::transaction(fn () => app(InventarioStockService::class)->incrementar($this->central->id, 'TRAS-QA', 5, 20));
        $ruta = route('operador.operaciones.traslados.store');
        $datos = [
            'bodega_origen_id' => $this->central->id, 'bodega_destino_id' => $this->destino->id,
            'solicitud_id' => (string) Str::uuid(), 'lineas' => [['producto_codigo' => 'TRAS-QA', 'cantidad' => 1]],
        ];
        $this->actingAs($this->almacenista->fresh())->postJson($ruta, $datos)->assertForbidden();
        $this->actingAs($ricardo->fresh())->post($ruta, $datos)->assertSessionHasNoErrors();
        $operacion = \App\Models\Operacion::sole();
        $aprobar = route('operador.operaciones.traslados.aprobar', $operacion);
        $this->postJson($aprobar)->assertForbidden();
        $this->actingAs($this->almacenista->fresh())->post($aprobar)->assertSessionHasNoErrors();
        $this->assertSame($ricardo->id, $operacion->fresh()->creado_por);
        $this->assertSame($this->almacenista->id, $operacion->fresh()->aprobado_por);

        $ajustar($this->almacenista);
        $this->actingAs($this->almacenista->fresh())->post($ruta, array_replace($datos, [
            'bodega_origen_id' => $this->destino->id, 'bodega_destino_id' => $this->central->id, 'solicitud_id' => (string) Str::uuid(),
        ]))->assertSessionHasNoErrors();
        $nuevo = \App\Models\Operacion::latest('id')->firstOrFail();
        $this->actingAs($ricardo->fresh())->post(route('operador.operaciones.traslados.rechazar', $nuevo), [
            'motivo_rechazo' => 'Diferencia verificada en la recepción.',
        ])->assertSessionHasNoErrors();
        $this->assertSame($ricardo->id, $nuevo->fresh()->rechazado_por);
    }

    private function permisos(User $usuario, array $permisos): void
    {
        foreach ($permisos as $permiso) {
            DB::table('sistema_permisos_usuario')->insert(['user_id' => $usuario->id, 'permiso' => $permiso, 'permitido' => true]);
        }
    }

    private function persona(string $codigo): Colaborador
    {
        return Colaborador::create(['codigo' => $codigo, 'nombre' => 'Persona '.$codigo, 'puesto' => 'Instalación',
            'region_id' => $this->region->id, 'estado' => 'Activo']);
    }

    private function entregar(Colaborador $persona, array $productos): void
    {
        $items = [];
        foreach ($productos as $codigo => $costo) {
            Producto::create(['codigo' => $codigo, 'nombre' => ucfirst(strtolower($codigo)), 'vida_util_meses' => 2]);
            DB::transaction(fn () => app(InventarioStockService::class)->incrementar($this->central->id, $codigo, 1, $costo));
            $items[] = ['producto_codigo' => $codigo, 'bodega_id' => $this->central->id];
        }
        $this->actingAs($this->admin)->post(route('admin.asignaciones.store'), [
            'solicitud_id' => (string) Str::uuid(), 'colaborador_codigo' => $persona->codigo, 'items' => $items,
            'fecha' => now()->subDays(2)->toDateTimeString(),
        ])->assertSessionHasNoErrors();
    }

    private function condicion(string $elegida): array
    {
        return array_replace(['buen_estado' => 0, 'danado' => 0, 'sin_retorno' => 0], [$elegida => 1]);
    }

    private function datos(array $clasificacion): array
    {
        return ['bodega_id' => $this->destino->id, 'recibido_en' => now()->subHour()->toDateTimeString(),
            'motivo' => 'renuncia', 'articulos' => $clasificacion];
    }

    private function avisos(User $usuario): int
    {
        return $usuario->notifications()->get()->filter(fn ($aviso) => ($aviso->data['tipo'] ?? null) === 'baja_verificada')->count();
    }
}
