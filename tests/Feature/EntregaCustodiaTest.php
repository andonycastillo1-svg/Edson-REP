<?php

namespace Tests\Feature;

use App\Models\AlertaReemplazo;
use App\Models\AsignacionInventario;
use App\Models\Bodega;
use App\Models\Colaborador;
use App\Models\EntregaInventario;
use App\Models\IncidenciaInventario;
use App\Models\InventarioLoteOperativo;
use App\Models\Producto;
use App\Models\Role;
use App\Models\User;
use App\Services\DisenoDocumento;
use App\Services\FormatosDocumento;
use App\Services\InventarioStockService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\RefreshDatabase;
use Tests\Support\ConDevolucionesCompletas;
use Tests\TestCase;

class EntregaCustodiaTest extends TestCase
{
    use RefreshDatabase, ConDevolucionesCompletas;

    private Bodega $regional;
    private Bodega $central;
    private User $almacenista;
    private User $rrhh;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('documentos');
        DB::table('roles')->insert([
            ['id' => 1, 'nombre' => 'Administrador'], ['id' => 2, 'nombre' => 'Almacenista'],
            ['id' => 3, 'nombre' => 'Supervisor'], ['id' => 4, 'nombre' => 'Recursos Humanos'],
        ]);
        $this->central = Bodega::create(['nombre' => 'Central', 'tipo' => 'Principal']);
        $this->regional = Bodega::create(['nombre' => 'Norte', 'tipo' => 'Regional']);
        $this->almacenista = User::factory()->create(['role_id' => 2, 'bodega_id' => $this->regional->id]);
        $this->rrhh = User::factory()->create(['role_id' => 4]);
        Colaborador::create(['codigo' => 'C01', 'nombre' => 'Persona destinataria', 'puesto' => 'Técnico', 'estado' => 'Activo']);
        Producto::create(['codigo' => 'P01', 'nombre' => 'Botas', 'vida_util_meses' => 2]);
        config(['inventario.seguimiento_unidades' => true]);
        $this->agregarStock($this->regional, 3);
        $this->actingAs($this->almacenista);
    }

    #[DataProvider('modosInventario')]
    public function test_costo_y_vida_por_origen_sobreviven_a_cambios_de_catalogo_y_historicos_incompletos(bool $unidades): void
    {
        config(['inventario.seguimiento_unidades' => $unidades]);
        $producto = Producto::create(['codigo' => 'H-01', 'nombre' => 'Histórico de prueba']);
        $stock = app(InventarioStockService::class);
        DB::transaction(fn () => $stock->incrementar($this->regional->id, 'H-01', 1, 57.25));
        $producto->update(['vida_util_meses' => 8]);
        $datos = $this->datosSalida(['costo_unitario' => 0]);
        $datos['items'][0]['producto_codigo'] = 'H-01';
        $this->crearSalida($datos);
        $fila = AsignacionInventario::sole();
        $this->assertSame('57.25', $fila->costo_unitario);
        $this->assertEquals(8, $fila->vida_util_original_meses);
        $this->assertSame(240 * 86400, $fila->vida_util_disponible_segundos);
        if ($unidades) {
            $this->assertSame('57.25', $fila->periodos()->sole()->valor_referencia);
        }
        $producto->update(['vida_util_meses' => 12]);
        DB::transaction(fn () => $stock->incrementar($this->regional->id, 'H-01', 1, 90));
        $vida = app(\App\Services\AsignacionVidaUtilService::class);
        $this->assertSame(180 * 86400, $vida->restante($fila, $fila->entrega->recibida_en->copy()->addDays(60)));
        $this->assertSame(0, $vida->restante($fila, $fila->entrega->recibida_en->copy()->addDays(245)));
        $this->assertNull($vida->restante($fila, $fila->entrega->recibida_en->copy()->subDay()));
        $fila->update(['costo_unitario' => $unidades ? null : 0]);
        $this->actingAs($this->rrhh)->getJson(route('rrhh.colaboradores.detalle', 'C01'))->assertOk()
            ->assertJsonPath('asignaciones.0.costo_unitario', 57.25)->assertJsonPath('total_inventario', 57.25)
            ->assertJsonPath('asignaciones.0.vida_util', '8 meses');
        $this->get(route('rrhh.colaboradores.expediente', ['C01', 'seccion' => 'productos']))->assertOk()
            ->assertSee('57.25')->assertSee('8 meses');
        $this->assertSame($unidades ? null : '0.00', $fila->fresh()->costo_unitario);
        $this->actingAs($this->almacenista)->get(route('operador.asignaciones.index', ['q' => 'Histórico']))
            ->assertOk()->assertSee('Persona destinataria');
    }

    public function test_sin_evidencia_no_inventa_costo_ni_reinicia_vida_de_usado(): void
    {
        $fila = AsignacionInventario::create(['colaborador_codigo' => 'C01', 'bodega_id' => $this->regional->id,
            'user_id' => $this->almacenista->id, 'fecha' => now(), 'producto_codigo' => 'P01', 'cantidad_asignada' => 1,
            'stock_tipo' => 'usado', 'estado' => 'Activa']);
        $this->actingAs($this->rrhh)->getJson(route('rrhh.colaboradores.detalle', 'C01'))->assertOk()
            ->assertJsonPath('asignaciones.0.costo_unitario', null)->assertJsonPath('asignaciones.0.total', null)
            ->assertJsonPath('asignaciones.0.vida_util', '2 meses (catálogo actual)');
        $this->get(route('rrhh.colaboradores.expediente', ['C01', 'seccion' => 'productos']))->assertOk()->assertSee('Por conciliar');
        $this->assertNull(app(\App\Services\AsignacionVidaUtilService::class)->restante($fila, now()));
        $politica = app(\App\Services\PoliticaReferenciaEconomica::class);
        $this->assertNull($politica->calcular('robo', $fila->costoAcreditado(), $fila->mesesAcreditados(), null)['importe']);
        $this->assertNull($politica->calcular('robo', 80, 2, 100 * 86400)['importe']);
        $periodos = collect([(object) ['vida_util_restante_segundos' => 30 * 86400]]);
        $sinFecha = $politica->porCustodia('robo', 80, 2, null, $periodos, 1);
        $this->assertNull($sinFecha['total']);
        $this->assertNotEmpty($sinFecha['falta']);
    }

    public function test_salida_directa_sin_decisiones_manuales_reintento_y_custodia_de_otra_bodega(): void
    {
        $datos = $this->datosSalida();
        unset($datos['fecha'], $datos['aprobado_por'], $datos['medio_solicitud'], $datos['items'][0]['cantidad_asignada']);
        $ruta = route('operador.asignaciones.store');
        $this->get(route('operador.asignaciones.create'))->assertOk()
            ->assertDontSee('Reemplazo por daño')->assertDontSee('Confirma la recepción')->assertDontSee('stock_tipo');
        $this->postJson($ruta, [...$datos, 'items' => [[...$datos['items'][0], 'cantidad_asignada' => 2]]])
            ->assertUnprocessable()->assertJsonValidationErrors('items.0.cantidad_asignada');
        $this->postJson($ruta, [...$datos, 'items' => [...$datos['items'], ...$datos['items']]])
            ->assertUnprocessable()->assertJsonValidationErrors('items.0.producto_codigo');
        $this->crearSalida($datos);
        $primera = AsignacionInventario::sole();
        $this->assertSame('Activa', $primera->estado);
        $this->assertEquals($this->almacenista->id, $primera->entrega->confirmada_por);
        $this->assertNotNull($primera->fecha_vencimiento);
        $this->assertEquals(2, $this->saldo('nuevo'));
        $this->postJson($ruta, $datos)->assertUnprocessable()->assertJsonValidationErrors('solicitud_id');

        $this->agregarStock($this->central, 1);
        $otro = User::factory()->create(['role_id' => 2, 'bodega_id' => $this->central->id]);
        $this->actingAs($otro)->get(route('operador.asignaciones.entrega', $primera->grupo_asignacion))->assertForbidden();
        $this->postJson($ruta, $datos)->assertForbidden();
        $otraBodega = $this->datosSalida();
        $otraBodega['items'][0]['bodega_id'] = $this->central->id;
        $this->crearSalida($otraBodega);
        $segunda = AsignacionInventario::latest('id')->firstOrFail();
        $this->assertNull($primera->refresh()->sustituida_por_id);
        $this->assertNull($segunda->asignacion_anterior_id);
        $this->assertSame('adicional', $segunda->tipo_entrega);
        $this->assertDatabaseCount('asignaciones_inventarios', 2);
        $this->assertDatabaseCount('asignacion_movimientos', 2);
        $this->assertDatabaseHas('inventarios', ['bodega_id' => $this->central->id, 'cantidad' => 0]);
    }

    public function test_reemplazo_explicito_y_devolucion_completa_en_operaciones_independientes(): void
    {
        $salida = now()->subDays(12);
        $recibida = now()->subDays(10);
        $this->crearSalida($this->datosSalida([
            'fecha' => $salida->toDateTimeString(), 'confirmar_recepcion' => 1,
            'medio_confirmacion' => 'presencial', 'recibida_en' => $recibida->toDateTimeString(),
        ]));
        $anterior = AsignacionInventario::sole();
        $this->assertEquals($recibida->timestamp, $anterior->periodos()->sole()->inicio_uso_en->timestamp);
        $this->assertEquals($recibida->copy()->addDays(60)->timestamp, $anterior->fecha_vencimiento->timestamp);

        $this->crearSalida($this->reemplazar($anterior, 'robo'));
        $nueva = AsignacionInventario::custodiaActiva()->sole();
        $this->assertEquals($anterior->id, $nueva->asignacion_anterior_id);
        $this->assertSame('Activa', $anterior->refresh()->estado);
        $this->assertSame('Custodia anterior sin retorno confirmado', $anterior->custodia_etiqueta);
        $this->get(route('sistema.datos.lista', 'asignaciones'))->assertOk()->assertSee($anterior->custodia_etiqueta);
        $this->assertEquals(0, $this->saldo('usado'));
        $this->assertEquals(1, $this->saldo('nuevo'));
        $alerta = AlertaReemplazo::sole();
        $this->assertSame('motivo_asignacion', $alerta->motivo_revision);
        $this->assertEquals($nueva->id, $alerta->asignacion_nueva_id);
        $this->assertNull($alerta->incidencia_inventario_id);

        $this->actingAs($this->rrhh)->get(route('rrhh.alertas.show', $alerta))->assertOk()
            ->assertSee('Robo')->assertSee('Historial del producto');
        $this->post(route('rrhh.alertas.regularizacion', $alerta), ['nota' => 'Verificar el retorno de la unidad.'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('alerta_rrhh_actuaciones', ['accion' => 'solicitar_regularizacion', 'usuario_id' => $this->rrhh->id]);
        $this->assertEquals(0, $this->saldo('usado'));
        $this->actingAs($this->almacenista);
        $devolucion = route('devoluciones.registrar', $anterior->colaborador_codigo);
        $datos = $this->datosDevolucion($anterior);
        $this->postJson($devolucion, $datos)->assertUnprocessable()->assertJsonValidationErrors('articulos.'.$nueva->id);
        $datos['articulos'] += $this->datosDevolucion($nueva, 'sin_retorno')['articulos'];
        $this->post($devolucion, $datos)->assertSessionHasNoErrors();
        $this->assertSame('Devuelta', $anterior->refresh()->estado);
        $this->assertSame('Cerrada', $nueva->refresh()->estado);
        $this->assertEquals(1, $this->saldo('usado'));
        $this->assertGreaterThan(49 * 86400, $anterior->periodos()->sole()->vida_util_restante_segundos);
        $this->assertDatabaseCount('alertas_reemplazos_rrhh', 1);
        $movimiento = $anterior->movimientos()->where('tipo', 'Devolucion')->sole();
        $this->get(route('operador.asignaciones.hoja_devolucion', $movimiento->grupo_devolucion))->assertOk();
        $this->artisan('inventario:contrastar-saldos')->assertSuccessful();
    }

    #[DataProvider('condiciones')]
    public function test_condiciones_separan_devolucion_fisica_de_revision(string $motivo, ?int $dias, string $vida, bool $alerta, bool $retorno): void
    {
        $recibida = $dias === null ? null : now()->subDays($dias);
        $this->crearSalida($this->datosSalida([
            'fecha' => ($recibida ?? now())->copy()->subDay()->toDateTimeString(),
            'confirmar_recepcion' => 1, 'medio_confirmacion' => 'presencial',
            'recibida_en' => $recibida?->toDateTimeString(),
        ]));
        $asignacion = AsignacionInventario::sole();
        $this->assertSame('Activa', $asignacion->estado);
        $ruta = route('devoluciones.registrar', $asignacion->colaborador_codigo);
        $datos = $this->datosDevolucion($asignacion, $motivo);
        $this->postJson($ruta, ['solicitud_id' => $datos['solicitud_id']])->assertUnprocessable()->assertJsonValidationErrors('articulos');
        $this->post($ruta, $datos)->assertSessionHasNoErrors();
        $incidencia = IncidenciaInventario::sole();
        $this->assertSame($retorno ? $motivo : 'otra', $incidencia->motivo);
        $this->assertSame($vida, $incidencia->estado_vida);
        $this->assertEquals($retorno ? 1 : 0, $this->saldo('danado'));
        $this->assertEquals(2, $this->saldo('nuevo'));
        $this->assertDatabaseCount('asignacion_movimientos', 2);
        $this->assertDatabaseCount('alertas_reemplazos_rrhh', $alerta ? 1 : 0);
        $this->assertSame($retorno ? 'Dañada' : 'Cerrada', $asignacion->refresh()->estado);
        if (!$retorno) {
            $this->assertNull($asignacion->periodos()->sole()->bodega_retorno_id);
            $this->assertFalse(DB::table('inventarios')->whereIn('stock_tipo', ['perdido', 'robado'])->exists());
        }
    }

    public static function condiciones(): array
    {
        return [
            'daño vigente' => ['danado', 5, 'vigente', true, true],
            'daño vencido' => ['danado', 70, 'vencida', false, true],
            'daño desconocido' => ['danado', null, 'desconocida', true, true],
            'sin retorno con vida vencida' => ['sin_retorno', 70, 'vencida', false, false],
            'sin retorno con vida desconocida' => ['sin_retorno', null, 'desconocida', false, false],
        ];
    }

    public function test_tercero_confirmacion_posterior_pdf_privado_versionado_y_fotografia_opcional(): void
    {
        $datos = $this->datosSalida(['modalidad' => 'tercero', 'fecha' => now()->subDays(2)->toDateTimeString()]);
        $this->crearSalida([...$datos, 'tercero' => 'Persona de transporte']);
        $entrega = EntregaInventario::sole();
        $fila = $entrega->asignaciones()->sole();
        $ruta = route('operador.asignaciones.entrega', $entrega);
        $confirmacion = route('operador.asignaciones.confirmar_recepcion', $entrega);
        $this->get($ruta)->assertOk()->assertSee('Persona de transporte')->assertSee('Agregar datos de recepción (opcional)');
        $this->post($confirmacion, ['medio_confirmacion' => 'whatsapp'])->assertRedirect($ruta);
        $this->assertNull($entrega->refresh()->recibida_en);
        $this->assertNull($fila->refresh()->fecha_vencimiento);
        $confirmada = $entrega->confirmada_en;
        $this->post($confirmacion, ['recibida_en' => now()->subDay()->toDateTimeString()])->assertRedirect($ruta);
        $this->assertEquals($confirmada, $entrega->refresh()->confirmada_en);
        $this->assertNotNull($fila->refresh()->fecha_vencimiento);
        $documentos = route('operador.asignaciones.documento_entrega', $entrega);
        $pdf = fn ($nombre) => UploadedFile::fake()->create($nombre, 4, 'application/pdf');
        $this->post($documentos, ['pdf_firmado' => $pdf('firmado-1.pdf')])->assertRedirect($ruta);
        $this->post($documentos, ['pdf_firmado' => $pdf('firmado-2.pdf')])->assertRedirect($ruta);
        $this->post($documentos, ['foto' => UploadedFile::fake()->image('evidencia.png')])->assertRedirect($ruta);
        $this->get($ruta)->assertOk()->assertSee('Versión 1')->assertSee('Versión 2');
        $this->get(route('operador.asignaciones.index', ['seguimiento' => 'documentacion']))->assertViewHas('entregas', fn ($entregas) => $entregas->isEmpty());
        $this->assertCount(3, $entrega->documentos);
        $archivo = $entrega->documentos->first();
        Storage::disk('documentos')->assertExists($archivo->ruta);
        $descarga = route('operador.asignaciones.ver_pdf_firmado', $archivo);
        $this->get($descarga)->assertOk();
        $this->actingAs(User::factory()->create(['role_id' => 2, 'bodega_id' => $this->regional->id]))->get($descarga)->assertForbidden();
        $this->assertEquals(2, $this->saldo('nuevo'));
    }

    public function test_recordatorio_solo_alerta_por_pdf_y_notifica_responsables_autorizados(): void
    {
        $supervisor = User::factory()->create(['role_id' => 3]);
        $ajeno = User::factory()->create(['role_id' => 3]);
        $this->almacenista->supervisoresAsignados()->attach($supervisor);
        $this->crearSalida($this->datosSalida(['fecha' => now()->subHours(23)->toDateTimeString(), 'modalidad' => 'tercero']));
        $entrega = EntregaInventario::sole();
        $entrega->update(['responsable_entrega_id' => $supervisor->id]);
        Colaborador::create(['codigo' => 'C-ARCH', 'nombre' => 'Entrega respaldada', 'puesto' => 'Operación', 'estado' => 'Activo']);
        $this->crearSalida($this->datosSalida(['colaborador_codigo' => 'C-ARCH', 'modalidad' => 'tercero',
            'fecha' => now()->subHours(25)->toDateTimeString()]));
        $respaldada = AsignacionInventario::where('colaborador_codigo', 'C-ARCH')->sole()->entrega;
        $this->post(route('operador.asignaciones.documento_entrega', $respaldada), [
            'pdf_firmado' => UploadedFile::fake()->create('firmada.pdf', 2, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        $this->assertNull($respaldada->confirmada_en);
        $this->artisan('inventario:recordar-entregas')->assertSuccessful();
        $this->assertDatabaseCount('entrega_avisos', 0);
        $this->get(route('operador.asignaciones.pdf', $entrega))->assertOk();
        $vencimiento = $entrega->refresh()->vence_firma_en;
        $this->assertNotNull($vencimiento);
        $this->travel(23)->hours();
        $this->get(route('operador.asignaciones.pdf', $entrega))->assertOk();
        $this->assertTrue($vencimiento->equalTo($entrega->refresh()->vence_firma_en));
        $this->artisan('inventario:recordar-entregas')->assertSuccessful();
        $this->assertDatabaseCount('entrega_avisos', 0);
        $this->travel(1)->hours();
        $this->artisan('inventario:recordar-entregas')->assertSuccessful();
        $this->assertDatabaseCount('entrega_avisos', 2);
        foreach ([$supervisor, $this->almacenista] as $usuario) {
            $aviso = $usuario->notifications()->get()->firstWhere('data.entidad_id', $entrega->id);
            $this->assertNotNull($aviso);
            $avisos = $usuario->notifications()->get()->where('data.tipo', 'asignacion_pendiente');
            $this->assertCount(1, $avisos);
            $this->assertStringContainsString('PDF de la hoja firmada', $avisos->sole()->data['mensaje']);
            $this->assertStringNotContainsString('recepción', $avisos->sole()->data['mensaje']);
        }
        $this->assertDatabaseMissing('entrega_avisos', ['user_id' => $ajeno->id]);
        $this->artisan('inventario:recordar-entregas')->assertSuccessful();
        $this->assertDatabaseCount('entrega_avisos', 2);
        $this->assertEquals(1, $this->saldo('nuevo'));
        $this->travelBack();
    }

    public function test_roles_personalizados_y_actuaciones_de_rrhh_con_evidencia(): void
    {
        $rol = Role::create(['nombre' => 'Custodia restringida', 'ambito_operativo' => 2, 'activo' => true]);
        DB::table('sistema_permisos_rol')->insert([
            ['role_id' => $rol->id, 'permiso' => 'asignaciones.consultar', 'permitido' => true],
            ['role_id' => $rol->id, 'permiso' => 'asignaciones.crear', 'permitido' => true],
        ]);
        $operador = User::factory()->create(['role_id' => $rol->id, 'bodega_id' => $this->regional->id]);
        $this->actingAs($operador);
        $this->crearSalida($this->datosSalida());
        $fila = AsignacionInventario::sole();
        $ruta = route('devoluciones.registrar', $fila->colaborador_codigo);
        $datos = $this->datosDevolucion($fila, 'danado');
        $this->postJson($ruta, $datos)->assertForbidden();
        DB::table('sistema_permisos_usuario')->insert([
            'user_id' => $operador->id, 'permiso' => 'asignaciones.devolver', 'permitido' => true,
        ]);
        $this->actingAs($operador->fresh())->post($ruta, $datos)->assertSessionHasNoErrors();

        $alerta = AlertaReemplazo::sole();
        $incidencia = $alerta->incidencia;
        $documento = route('operador.asignaciones.documento_incidencia', $incidencia);
        $archivo = UploadedFile::fake()->create('acta.pdf', 4, 'application/pdf');
        $this->postJson($documento, ['evidencia' => $archivo])->assertForbidden();
        $admin = User::factory()->create(['role_id' => 1]);
        $this->actingAs($admin)->post(route('admin.asignaciones.documento_incidencia', $incidencia), ['evidencia' => $archivo])
            ->assertSessionHasNoErrors();
        $detalle = route('rrhh.alertas.show', $alerta);
        $this->get($detalle)->assertForbidden();
        $this->actingAs($this->rrhh)->get($detalle)->assertOk()->assertSee('Daño')->assertSee('Respaldo del incidente');
        $this->get(route('rrhh.alertas.evidencia', $alerta))->assertOk();
        $this->post(route('rrhh.alertas.actuacion', $alerta), ['nota' => 'Solicitado el acta.'])->assertRedirect($detalle);
        $this->assertSame('en_revision', $alerta->fresh()->estado);
        $fin = route('rrhh.alertas.finalizar', $alerta);
        $this->post($fin, ['nota' => 'Acta revisada.', 'confirmar' => 1])->assertRedirect($detalle);
        $this->postJson($fin, ['nota' => 'Intento repetido.', 'confirmar' => 1])->assertUnprocessable();
        $this->assertDatabaseHas('alertas_reemplazos_rrhh', ['id' => $alerta->id, 'estado' => 'finalizado', 'descuento_aplicable' => false]);
        $this->assertDatabaseHas('alerta_rrhh_actuaciones', ['alerta_id' => $alerta->id, 'usuario_id' => $this->rrhh->id, 'nota' => 'Acta revisada.']);
        $this->assertDatabaseCount('alerta_rrhh_actuaciones', 2);
        $this->get(route('rrhh.alertas.export'))->assertOk();
    }

    public function test_no_devuelto_genera_hoja_sin_ingreso_a_inventario(): void
    {
        $this->crearSalida($this->datosSalida());
        $asignacion = AsignacionInventario::sole();
        $this->post(route('devoluciones.registrar', $asignacion->colaborador_codigo), $this->datosDevolucion($asignacion, 'sin_retorno'))
            ->assertSessionHasNoErrors();
        $this->assertDatabaseCount('asignacion_movimientos', 2);
        $this->assertDatabaseHas('asignacion_inventario_archivos', ['tipo_documento' => 'devolucion_generada']);
        $this->assertDatabaseHas('incidencias_inventario', ['motivo' => 'otra', 'resultado_stock' => 'sin_retorno']);
    }

    public function test_hoja_firmada_es_del_grupo_y_el_respaldo_historico_sigue_disponible(): void
    {
        $otro = Producto::create(['codigo' => 'P02', 'nombre' => 'Casco', 'vida_util_meses' => 12]);
        DB::transaction(fn () => app(InventarioStockService::class)->incrementar($this->regional->id, $otro->codigo, 1));
        $datos = $this->datosSalida();
        $datos['items'][] = [...$datos['items'][0], 'producto_codigo' => $otro->codigo];
        $this->crearSalida($datos);
        $entrega = EntregaInventario::sole();
        $this->assertCount(2, $entrega->asignaciones);
        $this->get(route('operador.dashboard'))->assertOk()->assertDontSeeText('Hojas firmadas faltantes');
        $seguimiento = route('operador.asignaciones.index', ['seguimiento' => 'documentacion']);
        $respuesta = $this->get($seguimiento)->assertOk();
        $html = new \DOMDocument;
        $html->loadHTML($respuesta->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $navegacion = new \DOMXPath($html);
        $this->assertSame('1', trim($navegacion->evaluate(
            'string(//nav[@aria-label="Seguimiento de entregas"]/a[@aria-current="page"]/span)'
        )));
        $pdf = UploadedFile::fake()->create('hoja-grupal.pdf', 4, 'application/pdf');
        $this->post(route('operador.asignaciones.documento_entrega', $entrega), ['pdf_firmado' => $pdf])->assertSessionHasNoErrors();
        $this->assertCount(1, $entrega->documentos);
        $this->get($seguimiento)->assertOk()
            ->assertViewHas('entregas', fn ($entregas) => $entregas->isEmpty());
        $this->get(route('operador.asignaciones.pdf', $entrega->id))->assertOk()
            ->assertViewHas('asignaciones', fn ($filas) => $filas->count() === 2);

        $legado = AsignacionInventario::create([
            'grupo_asignacion' => (string) Str::uuid(), 'user_id' => $this->almacenista->id,
            'bodega_id' => $this->regional->id, 'colaborador_codigo' => 'C01', 'producto_codigo' => 'P01',
            'cantidad_asignada' => 0, 'estado' => 'Devuelta', 'fecha' => now()->subMonths(9),
        ]);
        $this->post(route('operador.asignaciones.upload_pdf_firmado', $legado), [
            'pdf_firmado' => UploadedFile::fake()->create('hoja-historica.pdf', 4, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        $archivo = $legado->evidencias()->sole();
        $this->assertNull($archivo->grupo_entrega);
        $this->get(route('operador.asignaciones.ver_pdf_firmado', $archivo))->assertOk();
        $this->artisan('inventario:recordar-entregas')->assertSuccessful();
        $this->assertDatabaseCount('entrega_avisos', 0);
        $this->assertDatabaseCount('entregas_inventario', 1);
    }

    public function test_documentacion_regional_autoriza_evidencia_y_filtro_sin_acceso_a_central(): void
    {
        $zona = \App\Models\Region::create(['nombre' => 'Norte QA', 'activa' => true]);
        $ajena = \App\Models\Region::create(['nombre' => 'Sur QA', 'activa' => true]);
        Colaborador::findOrFail('C01')->update(['region_id' => $zona->id]);
        $operador = User::factory()->create(['role_id' => 2, 'bodega_id' => $this->central->id]);
        $this->almacenista->regionesOperativas()->attach($zona);
        $this->agregarStock($this->central, 1);
        $datos = $this->datosSalida();
        $datos['items'][0]['bodega_id'] = $this->central->id;
        $this->actingAs($operador)->crearSalida($datos);
        $grupo = EntregaInventario::sole();
        $enlace = route('operador.asignaciones.entrega', $grupo);
        $this->actingAs($this->almacenista)->get($enlace)->assertForbidden();
        DB::table('sistema_permisos_usuario')->insert(['user_id' => $this->almacenista->id,
            'permiso' => 'asignaciones.documentacion_regional', 'permitido' => true]);
        $this->actingAs($this->almacenista->fresh())->get($enlace)->assertOk();
        $this->get(route('operador.asignaciones.pdf', $grupo->id))->assertOk();
        $filtros = ['seguimiento' => 'documentacion', 'q' => 'C01', 'region_id' => $zona->id];
        $this->get(route('operador.asignaciones.index', $filtros))->assertOk()->assertSeeText('Persona destinataria')->assertSeeText('Pendiente de firma');
        $this->get(route('operador.asignaciones.index', array_replace($filtros, ['region_id' => $ajena->id])))
            ->assertOk()->assertDontSeeText('Persona destinataria');
        $this->post(route('operador.asignaciones.documento_entrega', $grupo), [
            'pdf_firmado' => UploadedFile::fake()->create('firmada-regional.pdf', 2, 'application/pdf'),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($this->almacenista->id, $grupo->documentos()->sole()->subido_por_user_id);
        $this->get(route('operador.asignaciones.index', $filtros + ['estado_documental' => 'completa']))
            ->assertOk()->assertSeeText('Hoja recibida')->assertSeeText('Persona destinataria');
        $this->assertContains('hoja_firmada_recibida', $operador->notifications()->get()->pluck('data.tipo')->all());
        $this->assertFalse(app(\App\Services\AccesoInventarioOperativo::class)->alcances($this->almacenista, 'asignaciones.crear')
            ->contains(fn ($alcance) => in_array($this->central->id, $alcance->bodegas ?? [], true)));
        $this->assertDatabaseCount('asignacion_movimientos', 1);

        $this->almacenista->regionesOperativas()->sync([$ajena->id]);
        $this->actingAs($this->almacenista->fresh())->get($enlace)->assertForbidden();
    }

    public function test_excel_de_rrhh_respeta_region_y_conserva_referencia_y_datos_desconocidos(): void
    {
        $zona = \App\Models\Region::create(['nombre' => 'Norte QA', 'activa' => true]);
        $ajena = \App\Models\Region::create(['nombre' => 'Sur QA', 'activa' => true]);
        $this->rrhh->regionesOperativas()->attach($zona);
        Colaborador::findOrFail('C01')->update(['region_id' => $zona->id]);
        Colaborador::create(['codigo' => 'C02', 'nombre' => 'Fuera de alcance', 'region_id' => $ajena->id, 'estado' => 'Activo', 'puesto' => 'QA']);
        $this->crearSalida($this->datosSalida());
        $anterior = AsignacionInventario::sole();
        $anterior->periodos()->sole()->existencia->update(['valor_referencia' => 65]);
        $anterior->update(['costo_unitario' => null]);
        $base = ['producto_codigo' => 'P01', 'cantidad' => 1, 'estado' => 'pendiente', 'fecha_dano_reemplazo' => now(), 'registrado_por_user_id' => $this->almacenista->id];
        AlertaReemplazo::create($base + ['colaborador_codigo' => 'C01', 'asignacion_anterior_id' => $anterior->id,
            'vida_util_meses' => 2, 'vida_restante_segundos' => 30 * 86400, 'referencia_proporcional' => 32.50,
            'politica_motivo' => 'proporcional']);
        AlertaReemplazo::create($base + ['colaborador_codigo' => 'C01']);
        $fuera = AlertaReemplazo::create($base + ['colaborador_codigo' => 'C02']);
        $ruta = route('rrhh.alertas.export', ['region' => $zona->id, 'q' => 'C01']);
        $this->actingAs($this->rrhh->fresh())->get(route('rrhh.alertas.show', $fuera))->assertForbidden();
        $this->get(route('rrhh.alertas.export', ['region' => $ajena->id]))->assertNotFound();
        $archivo = $this->get($ruta)->assertOk()->baseResponse->getFile()->getPathname();
        try {
            $libro = \PhpOffice\PhpSpreadsheet\IOFactory::load($archivo);
            $this->assertSame(['Resumen', 'Detalle de incidencias'], $libro->getSheetNames());
            $hoja = $libro->getSheet(1);
            $this->assertSame('A7:AJ9', $hoja->getAutoFilter()->getRange());
            $this->assertSame('C01', $hoja->getCell('B8')->getValue());
            $this->assertEqualsCanonicalizing([null, 65], [$hoja->getCell('S8')->getValue(), $hoja->getCell('S9')->getValue()]);
            $this->assertEqualsCanonicalizing([null, 32.5], [$hoja->getCell('Z8')->getValue(), $hoja->getCell('Z9')->getValue()]);
            $this->assertContains('No calculable', [$hoja->getCell('AA8')->getValue(), $hoja->getCell('AA9')->getValue()]);
        } finally {
            unlink($archivo);
        }
    }

    private function editorAdmin(): User
    {
        $admin = User::factory()->create(['role_id' => 1]);
        DB::table('sistema_superadministradores')->insert(['user_id' => $admin->id, 'activo' => true]);

        return $admin;
    }

    public function test_editor_de_asignacion_restringe_el_diseno_y_exige_publicacion_autorizada(): void
    {
        $datos = ['base' => 0, 'diseno' => app(DisenoDocumento::class)->inicial()];
        $editor = route('sistema.documentos.editor', 'asignacion');
        $this->actingAs(User::factory()->create(['role_id' => 1]))->get($editor)->assertForbidden();
        foreach (['borrador', 'muestra', 'publicar'] as $accion) {
            $this->postJson($editor.'/'.$accion, $datos)->assertForbidden();
        }

        $this->actingAs($this->editorAdmin())->get($editor)->assertOk()->assertSee('Guardar borrador');
        $this->get(str_replace('/asignacion/', '/otro/', $editor))->assertNotFound();
        $this->postJson($editor.'/publicar', $datos + ['current_password' => 'incorrecta'])
            ->assertUnprocessable()->assertJsonValidationErrors('current_password');
        foreach ([
            ['tipo' => 'html'], ['texto' => '<script>alert(1)</script>'], ['url' => 'https://example.invalid'],
            ['fuente' => 'url(x)'], ['alineacion' => 'left;position:absolute'], ['ancho' => 101],
            ['borde' => -1], ['tamano' => 24], ['tipo' => 'productos'],
        ] as $invalido) {
            $prueba = $datos;
            $prueba['diseno']['bloques'][2] = $invalido + $prueba['diseno']['bloques'][2];
            $this->postJson($editor.'/borrador', $prueba)->assertUnprocessable();
        }
        array_pop($datos['diseno']['bloques']);
        $this->postJson($editor.'/publicar', $datos + ['current_password' => 'password'])
            ->assertUnprocessable()->assertJsonValidationErrors('diseno');
        $this->assertDatabaseCount('documento_formatos', 0);
        $this->assertDatabaseCount('documento_versiones_emitidas', 0);
    }

    public function test_editor_configura_campos_columnas_y_firmas_con_formatos_autorizados(): void
    {
        $admin = $this->editorAdmin();
        $editor = route('sistema.documentos.editor', 'asignacion');
        $this->actingAs($admin);
        $disenos = app(DisenoDocumento::class);
        $diseno = $disenos->inicial();
        $catalogo = $disenos->catalogo();
        $diseno['bloques'][4]['columnas'] = [
            ['campo' => 'Producto', 'etiqueta' => 'Artículo entregado', 'formato' => 'original'],
            ['campo' => 'Código', 'formato' => 'original'],
            ['campo' => 'Cantidad', 'formato' => 'decimal'],
            ['campo' => 'Costo unitario', 'etiqueta' => 'Costo acreditado', 'formato' => 'moneda'],
        ];
        $diseno['bloques'][6]['firmas'] = [
            'campos' => ['nombre', 'firma'], 'distribucion' => 'filas', 'altura' => 33, 'espacio' => 9,
            'titulos' => ['Autorizó salida', 'Confirmó entrega'],
        ];
        $diseno['bloques'][] = ['campo' => 'fecha_registro', 'etiqueta' => 'Fecha formal', 'formato' => 'iso'] + $catalogo['campo']['bloque'];
        $diseno['bloques'][] = ['campo' => 'fecha_recepcion', 'etiqueta' => 'Recepción confirmada', 'formato' => 'hora', 'ocultar_vacio' => true] + $catalogo['campo']['bloque'];
        $diseno['bloques'][] = ['campo' => 'valor_total', 'etiqueta' => 'Total acreditado', 'formato' => 'moneda', 'ocultar_vacio' => true] + $catalogo['campo']['bloque'];
        $datos = ['base' => 0, 'diseno' => $diseno];
        $this->postJson($editor.'/validar', $datos)->assertOk();
        $this->assertDatabaseCount('documento_formatos', 0);

        foreach ([
            [4, 'columnas', [['campo' => 'Producto', 'formato' => 'original']]],
            [7, 'campo', 'usuarios.password'], [7, 'formato', 'moneda'],
            [7, 'etiqueta', '<script>const dato=1</script>'],
            [6, 'firmas', ['campos' => ['dpi']] + $diseno['bloques'][6]['firmas']],
            [6, 'firmas', ['campos' => ['firma']]],
        ] as [$i, $campo, $valor]) {
            $prueba = $datos;
            $prueba['diseno']['bloques'][$i][$campo] = $valor;
            $this->postJson($editor.'/validar', $prueba)->assertUnprocessable();
        }
        $this->postJson($editor.'/muestra', $datos + ['cantidad' => 100])->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $version = $this->postJson($editor.'/publicar', $datos + ['current_password' => 'password'])->assertOk()->json('version');
        $this->get(route('sistema.documentos.version', ['asignacion', $version]))->assertOk()
            ->assertSee('Artículo entregado')->assertSee('Costo acreditado')->assertSee('2.00')
            ->assertSee('Q 55.00')->assertSee('Autorizó salida')->assertSee('Confirmó entrega')
            ->assertSee('padding-top: 33pt')->assertSee(now()->format('Y-m-d'))->assertDontSee('>DPI<', false);

        $this->actingAs($this->almacenista);
        $this->crearSalida($this->datosSalida());
        $grupo = EntregaInventario::sole()->id;
        $this->get(route('operador.asignaciones.pdf', $grupo))->assertOk()->assertSee('Artículo entregado')
            ->assertSee('1.00')->assertSee('Persona destinataria')->assertSee('Recepción confirmada')
            ->assertDontSee('Total acreditado');
    }

    public function test_copiar_plantilla_a_borrador_conserva_origen_y_restaurar_crea_otra_version(): void
    {
        $admin = $this->editorAdmin();
        $this->actingAs($admin);
        $base = ['empresa' => 'Entidad QA', 'firma_1' => 'Entrega', 'firma_2' => 'Recibe',
            'distribucion' => 'compacta', 'ancho_logo' => 64, 'current_password' => 'password'];
        $publicar = route('sistema.documentos.publicar', 'asignacion');
        $this->post($publicar, ['titulo' => 'Clásica anterior'] + $base)->assertSessionHasNoErrors();
        $origin = DB::table('documento_formatos')->max('id');
        $this->post($publicar, ['titulo' => 'Clásica vigente'] + $base)->assertSessionHasNoErrors();
        $vigente = DB::table('documento_formatos')->max('id');
        $ruta = route('sistema.documentos.copiar', ['asignacion', $origin]);
        $this->actingAs($this->almacenista)->post($ruta)->assertForbidden();
        $editor = route('sistema.documentos.editor', 'asignacion');
        $this->actingAs($admin)->post($ruta)->assertRedirect($editor);
        $this->get($editor)->assertViewHas('origen', (int) $origin)->assertSee('Clásica anterior');
        $this->assertDatabaseCount('documento_formatos', 2);
        $this->assertDatabaseCount('documento_versiones_emitidas', 0);

        $datos = ['base' => $vigente, 'origen' => $origin, 'diseno' => app(DisenoDocumento::class)->inicial()];
        $nueva = $this->postJson($editor.'/publicar', $datos + ['current_password' => 'password'])->assertOk()->json('version');
        $servicio = app(FormatosDocumento::class);
        $this->assertSame('Clásica anterior', $servicio->emitir('asignacion', 'copia')['titulo']);
        $this->assertDatabaseHas('sistema_auditoria', ['accion' => 'copiar_plantilla_borrador', 'registro' => 'asignacion']);
        $this->post(route('sistema.documentos.restaurar', ['asignacion', $vigente]), ['current_password' => 'password'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('Clásica vigente', $servicio->emitir('asignacion', 'restaurada')['titulo']);
        $this->assertSame('Clásica anterior', $servicio->emitir('asignacion', 'copia')['titulo']);
        $this->assertDatabaseHas('documento_versiones_emitidas', ['registro' => 'copia', 'formato_id' => $nueva]);
    }

    public function test_editor_separa_borradores_muestras_y_versiones_sin_modificar_hojas_anteriores(): void
    {
        $editor = route('sistema.documentos.editor', 'asignacion');
        $servicio = app(FormatosDocumento::class);
        $anterior = $servicio->emitir('asignacion', 'anterior');
        $admin = $this->editorAdmin();
        $this->actingAs($admin);
        $diseno = app(DisenoDocumento::class)->inicial();
        $diseno['margen'] = 42;
        $diseno['bloques'][2]['texto'] = 'Constancia de equipos';
        $diseno['bloques'][2]['ancho'] = 80;
        $diseno['bloques'][2]['alineacion'] = 'right';
        $diseno['bloques'][6]['salto'] = true;
        $datos = ['base' => 0, 'diseno' => $diseno];
        $this->postJson($editor.'/borrador', $datos)->assertOk();
        $this->get($editor)->assertViewHas('borrador', $datos);
        $this->actingAs($this->editorAdmin())->get($editor)->assertViewHas('borrador', null);
        $muestra = $this->actingAs($admin)->postJson($editor.'/muestra', $datos + ['cantidad' => 100])
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $muestra->getContent());
        $this->assertDatabaseCount('documento_formatos', 0);
        $this->assertDatabaseCount('documento_versiones_emitidas', 1);
        $this->assertDatabaseCount('asignaciones_inventarios', 0);

        $datos['current_password'] = 'password';
        $version = $this->postJson($editor.'/publicar', $datos)->assertOk()->json('version');
        $this->postJson($editor.'/publicar', $datos)->assertUnprocessable()->assertJsonValidationErrors('base');
        $this->assertDatabaseCount('documento_formatos', 1);
        $this->assertDatabaseHas('sistema_auditoria', ['actor_id' => $admin->id, 'accion' => 'publicar_formato_documento']);
        $this->get($editor)->assertOk()->assertViewHas('borrador', null);
        $this->get(route('sistema.documentos', ['tipo' => 'asignacion']))->assertOk()->assertSee('Hay un diseño visual vigente');
        $this->get(route('sistema.documentos.version', ['asignacion', $version]))->assertOk()
            ->assertSee('Constancia de equipos')->assertSee('margin: 42pt')->assertSee('class="ep-salto"', false);
        $this->assertSame($anterior, $servicio->emitir('asignacion', 'anterior'));
        $this->assertArrayNotHasKey('visual', $servicio->fusionar('traslado', null));
        $this->assertArrayNotHasKey('visual', $servicio->fusionar('devolucion', null));

        $this->actingAs($this->almacenista);
        $this->crearSalida($this->datosSalida());
        $grupo = EntregaInventario::sole()->id;
        $hoja = route('operador.asignaciones.pdf', $grupo);
        $saldo = $this->saldo('nuevo');
        $this->get($hoja)->assertOk()->assertSee('Constancia de equipos')->assertSee('Persona destinataria')
            ->assertSee('Botas')->assertSee('P01')->assertSee('Descargar PDF')->assertDontSee('Ana Campo Demo');
        $this->get($hoja.'?pdf=1')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $portatil = app(\App\Services\HojaAsignacion::class)->vista($this->almacenista, $grupo, portatil: true)->render();
        $this->assertStringContainsString('Constancia de equipos', $portatil);
        $this->assertStringContainsString('data:image/png;base64,', $portatil);
        $this->assertStringNotContainsString('Descargar PDF', $portatil);
        $this->assertSame($saldo, $this->saldo('nuevo'));
        $this->assertDatabaseCount('asignacion_movimientos', 1);

        $this->actingAs($admin)->post(route('sistema.documentos.publicar', 'asignacion'), [
            'empresa' => 'Entidad QA', 'titulo' => 'Plantilla clásica QA', 'firma_1' => 'Entrega', 'firma_2' => 'Recibe',
            'distribucion' => 'compacta', 'ancho_logo' => 64, 'current_password' => 'password',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertArrayNotHasKey('visual', $servicio->emitir('asignacion', 'clasica'));
        $this->actingAs($this->almacenista)->get($hoja)->assertSee('Constancia de equipos')->assertDontSee('Plantilla clásica QA');
        $this->actingAs($admin)->post(route('sistema.documentos.restaurar', ['asignacion', $version]),
            ['current_password' => 'password'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($diseno, $servicio->emitir('asignacion', 'restaurada')['visual']);
    }

    public function test_plantillas_solo_superadmin_muestra_pdf_y_fija_version_de_hoja(): void
    {
        $this->crearSalida($this->datosSalida());
        $grupo = EntregaInventario::sole()->id;
        $hoja = route('operador.asignaciones.pdf', $grupo);
        $this->get(route('operador.asignaciones.entrega', $grupo))->assertOk()
            ->assertSee('href="'.$hoja.'"', false)->assertSee('target="_blank" rel="noopener"', false);
        $this->get($hoja)->assertOk()->assertSee('Formato de entrega de equipos y herramientas')
            ->assertSeeText('Imprimir / Guardar PDF');
        $vista = route('sistema.documentos.vista_previa', 'asignacion');
        $datos = ['empresa' => 'Grupo Demo', 'titulo' => 'Versión corporativa QA', 'firma_1' => 'Entrega', 'firma_2' => 'Recibe',
            'distribucion' => 'compacta', 'ancho_logo' => 60, 'campos' => ['region', 'vida'], 'current_password' => 'password'];
        $this->postJson($vista, $datos)->assertForbidden();
        $admin = User::factory()->create(['role_id' => 1]);
        DB::table('sistema_superadministradores')->insert(['user_id' => $admin->id, 'activo' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($admin)->get(route('sistema.documentos'))->assertOk();
        $this->post($vista, $datos)->assertOk()->assertSeeText('Versión corporativa QA')->assertSeeText('Imprimir / Guardar PDF');
        $muestra = $this->post($vista, $datos + ['pdf' => 1])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $muestra->getContent());
        $this->assertDatabaseCount('documento_formatos', 0);
        $this->post(route('sistema.documentos.publicar', 'asignacion'), $datos)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('documento_formatos', 1);
        $this->actingAs($this->almacenista)->get($hoja)->assertOk()->assertDontSee('Versión corporativa QA');
        $nuevo = app(\App\Services\FormatosDocumento::class)->emitir('asignacion', (string) Str::uuid());
        $this->assertSame('Versión corporativa QA', $nuevo['titulo']);
    }

    public function test_stock_agregado_conserva_vida_conocida_al_reutilizar_una_unidad(): void
    {
        config(['inventario.seguimiento_unidades' => false]);
        Producto::create(['codigo' => 'P-LOTE', 'nombre' => 'Equipo por lote', 'vida_util_meses' => 2]);
        DB::transaction(fn () => app(InventarioStockService::class)->incrementar($this->regional->id, 'P-LOTE', 3));
        $recibida = now()->subDays(5)->toDateTimeString();
        $primera = $this->datosSalida(['fecha' => $recibida, 'confirmar_recepcion' => true,
            'medio_confirmacion' => 'presencial', 'recibida_en' => $recibida]);
        $primera['items'][0]['producto_codigo'] = 'P-LOTE';
        $this->crearSalida($primera);
        $anterior = AsignacionInventario::sole();
        $this->post(route('devoluciones.registrar', $anterior->colaborador_codigo), $this->datosDevolucion($anterior))->assertSessionHasNoErrors();
        $vida = (int) DB::table('inventarios')->where('stock_tipo', 'usado')->value('vida_util_disponible_segundos');
        $this->assertGreaterThan(0, $vida);
        $fecha = now()->toDateTimeString();
        $datos = $this->datosSalida(['fecha' => $fecha, 'confirmar_recepcion' => true,
            'recibida_en' => $fecha, 'medio_confirmacion' => 'presencial']);
        Colaborador::create(['codigo' => 'C-LOTE', 'nombre' => 'Nuevo destinatario', 'puesto' => 'Técnico', 'estado' => 'Activo']);
        $datos['colaborador_codigo'] = 'C-LOTE';
        $datos['items'][0]['producto_codigo'] = 'P-LOTE';
        $this->crearSalida($datos);
        $nueva = AsignacionInventario::custodiaActiva()->sole();
        $this->assertSame('usado', $nueva->stock_tipo);
        $this->assertSame($vida, $nueva->vida_util_disponible_segundos);
        $this->assertEquals($anterior->id, InventarioLoteOperativo::findOrFail($nueva->lote_operativo_id)->retornado_desde_id);
        $this->assertEquals($nueva->entrega->recibida_en->copy()->addSeconds($vida), $nueva->fecha_vencimiento);
        $this->assertEquals(0, $this->saldo('usado'));
        $this->assertDatabaseCount('alertas_reemplazos_rrhh', 0);
    }

    #[DataProvider('modosInventario')]
    public function test_peps_considera_ingreso_real_y_conserva_la_fecha_al_trasladar(bool $porUnidad): void
    {
        config(['inventario.seguimiento_unidades' => $porUnidad]);
        $producto = Producto::create(['codigo' => 'P-PEPS', 'nombre' => 'Equipo PEPS', 'vida_util_meses' => 6]);
        $antigua = now()->subDays(10)->startOfDay();
        $stock = app(InventarioStockService::class);
        DB::transaction(function () use ($stock, $producto, $antigua) {
            $stock->incrementar($this->central->id, $producto->codigo, 1, 15, now()->subDay());
            $stock->incrementar($this->central->id, $producto->codigo, 1, 30, $antigua);
            $stock->trasladar($this->central->id, $this->regional->id, $producto->codigo, 2);
        });
        $datos = $this->datosSalida();
        $datos['items'][0]['producto_codigo'] = $producto->codigo;
        $this->crearSalida($datos);
        $asignacion = AsignacionInventario::sole();
        $ingreso = $porUnidad
            ? $asignacion->periodos()->sole()->existencia->ingresado_en
            : InventarioLoteOperativo::findOrFail($asignacion->lote_operativo_id)->ingresado_en;
        $this->assertEquals($antigua, $ingreso);
        $this->assertSame('30.00', $asignacion->costo_unitario);
        $this->assertDatabaseHas('inventarios', ['bodega_id' => $this->central->id, 'producto_codigo' => $producto->codigo, 'cantidad' => 0]);
        $this->assertDatabaseHas('inventarios', ['bodega_id' => $this->regional->id, 'producto_codigo' => $producto->codigo, 'cantidad' => 1]);
    }

    public static function modosInventario(): array
    {
        return ['por unidad' => [true], 'por lotes' => [false]];
    }

    public function test_lotes_usados_mantienen_vidas_distintas_y_primer_saldo_es_el_menor_incluso_vencido(): void
    {
        config(['inventario.seguimiento_unidades' => false]);
        $codigo = 'P-VIDAS';
        Producto::create(['codigo' => $codigo, 'nombre' => 'Equipo con distintos períodos', 'vida_util_meses' => 2]);
        DB::transaction(fn () => app(InventarioStockService::class)->incrementar($this->regional->id, $codigo, 3));
        $t0 = now()->startOfDay();
        foreach (['CU-A', 'CU-B', 'CU-C'] as $persona) {
            Colaborador::create(['codigo' => $persona, 'nombre' => $persona, 'puesto' => 'Pruebas', 'estado' => 'Activo']);
        }
        $entregar = function (string $persona, $fecha) use ($codigo) {
            $datos = $this->datosSalida(['colaborador_codigo' => $persona, 'fecha' => $fecha->toDateTimeString()]);
            $datos['items'][0]['producto_codigo'] = $codigo;
            $this->crearSalida($datos);

            return AsignacionInventario::where('colaborador_codigo', $persona)->latest('id')->firstOrFail();
        };
        $vencida = $entregar('CU-A', $t0->copy()->subDays(80));
        $vigente = $entregar('CU-B', $t0->copy()->subDays(20));
        $this->travelTo($t0);
        foreach ([$vencida, $vigente] as $fila) {
            $this->post(route('devoluciones.registrar', $fila->colaborador_codigo), $this->datosDevolucion($fila))->assertSessionHasNoErrors();
        }
        $this->assertSame([0, 40 * 86400], InventarioLoteOperativo::where('producto_codigo', $codigo)
            ->where('stock_tipo', 'usado')->orderBy('vida_restante_segundos')->pluck('vida_restante_segundos')->all());
        $this->travel(7)->days();
        $primera = $entregar('CU-C', now());
        $segunda = $entregar('C01', now());
        $this->assertSame('usado', $primera->stock_tipo);
        $this->assertSame(0, $primera->vida_util_disponible_segundos);
        $this->assertSame('usado', $segunda->stock_tipo);
        $this->assertSame(40 * 86400, $segunda->vida_util_disponible_segundos);
        $this->assertSame(2, (int) $segunda->vida_util_original_meses);
        $this->assertDatabaseHas('inventarios', ['producto_codigo' => $codigo, 'stock_tipo' => 'nuevo', 'cantidad' => 1]);
        $this->assertDatabaseHas('inventarios', ['producto_codigo' => $codigo, 'stock_tipo' => 'usado', 'cantidad' => 0]);
        $this->assertDatabaseCount('alertas_reemplazos_rrhh', 0);
        $this->artisan('inventario:contrastar-saldos', ['--lotes' => true])->assertSuccessful();
        $this->travelBack();
    }

    public function test_excepcion_de_inventario_nuevo_requiere_permiso_y_guarda_motivo(): void
    {
        $this->crearSalida($this->datosSalida());
        $asignacion = AsignacionInventario::sole();
        $this->post(route('devoluciones.registrar', $asignacion->colaborador_codigo), $this->datosDevolucion($asignacion))->assertSessionHasNoErrors();

        $this->actingAs($this->almacenista);
        $datos = $this->datosSalida();
        $datos['items'][0]['motivo_inventario_nuevo'] = 'Requisito del área de trabajo';
        $this->postJson(route('operador.asignaciones.store'), $datos)->assertForbidden();
        DB::table('sistema_permisos_usuario')->insert([
            'user_id' => $this->almacenista->id, 'permiso' => 'asignaciones.entregar_nuevo', 'permitido' => true,
        ]);
        $this->actingAs($this->almacenista->fresh());
        $this->crearSalida($datos);
        $this->assertDatabaseHas('asignaciones_inventarios', ['stock_tipo' => 'nuevo',
            'motivo_inventario_nuevo' => 'Requisito del área de trabajo', 'tipo_entrega' => 'adicional', 'asignacion_anterior_id' => null]);
        $this->assertEquals(1, $this->saldo('usado'));
        $this->assertDatabaseCount('alertas_reemplazos_rrhh', 0);
    }

    #[DataProvider('situacionesReemplazo')]
    public function test_reemplazo_distingue_vida_vencida_de_datos_insuficientes(string $modalidad, ?string $motivo): void
    {
        $this->crearSalida($this->datosSalida(['fecha' => now()->subDays(90)->toDateTimeString(), 'modalidad' => $modalidad]));
        $this->crearSalida($this->reemplazar(AsignacionInventario::sole(), $motivo === null ? 'desgaste' : 'robo'));
        $this->assertDatabaseCount('incidencias_inventario', 0);
        $this->assertDatabaseCount('asignacion_movimientos', 2);
        $this->assertDatabaseCount('alertas_reemplazos_rrhh', $motivo === null ? 0 : 1);
        if ($motivo !== null) {
            $this->assertDatabaseHas('alertas_reemplazos_rrhh', ['motivo_revision' => $motivo, 'vida_restante_segundos' => null]);
        }
        $anterior = AsignacionInventario::oldest('id')->firstOrFail();
        $this->assertSame('Activa', $anterior->estado);
        $this->assertNotNull($anterior->sustituida_por_id);
    }

    public static function situacionesReemplazo(): array
    {
        return ['vencida' => ['directa', null], 'desconocida' => ['tercero', 'motivo_asignacion']];
    }

    public function test_expediente_muestra_custodias_incidencias_y_documentos_tras_el_reemplazo(): void
    {
        $this->crearSalida($this->datosSalida());
        $anterior = AsignacionInventario::sole();
        $this->post(route('operador.asignaciones.documento_entrega', $anterior->grupo_asignacion), [
            'pdf_firmado' => UploadedFile::fake()->create('respaldo.pdf', 10, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        $this->crearSalida($this->reemplazar($anterior, 'robo'));
        $admin = User::factory()->create(['role_id' => 1]);
        $url = route('admin.colaboradores.detalle', 'C01');
        $this->actingAs($admin)->getJson($url)->assertOk()
            ->assertJsonPath('asignaciones.0.tipo_entrega', 'Reemplazo')
            ->assertJsonPath('asignaciones.1.custodia', 'Custodia anterior sin retorno confirmado')
            ->assertJsonPath('asignaciones.1.documentos.0.nombre', 'respaldo.pdf')
            ->assertJsonPath('incidencias.0.motivo', 'Robo');
        $nueva = AsignacionInventario::custodiaActiva()->sole();
        $datos = $this->datosDevolucion($anterior, 'sin_retorno');
        $datos['articulos'] += $this->datosDevolucion($nueva, 'sin_retorno')['articulos'];
        $this->actingAs($this->almacenista)->post(route('devoluciones.registrar', $anterior->colaborador_codigo), $datos)->assertSessionHasNoErrors();
        $this->actingAs($admin)->getJson($url)->assertOk()
            ->assertJsonPath('asignaciones.1.custodia', 'Cerrada')
            ->assertJsonPath('asignaciones.1.incidencias.0.condicion', 'Otra incidencia')
            ->assertJsonCount(0, 'asignaciones.1.retornos');
        $this->assertDatabaseCount('alertas_reemplazos_rrhh', 1);
        $this->get(route('admin.colaboradores.ficha_tecnica', 'C01'))->assertOk();
    }

    private function reemplazar(AsignacionInventario $anterior, string $motivo): array
    {
        $datos = $this->datosSalida();
        $datos['items'][0] += ['sustituir_asignacion_id' => $anterior->id, 'motivo_asignacion' => $motivo];

        return $datos;
    }

    private function datosSalida(array $cambios = []): array
    {
        return $cambios + [
            'solicitud_id' => (string) Str::uuid(), 'colaborador_codigo' => 'C01', 'fecha' => now()->toDateTimeString(),
            'aprobado_por' => 'Gerencia', 'medio_solicitud' => 'Correo',
            'items' => [['producto_codigo' => 'P01', 'bodega_id' => $this->regional->id, 'cantidad_asignada' => 1]],
        ];
    }

    private function crearSalida(array $datos): void
    {
        $this->post(route('operador.asignaciones.store'), $datos)->assertSessionHasNoErrors()->assertRedirect();
    }

    private function saldo(string $tipo): int
    {
        return (int) DB::table('inventarios')->where('bodega_id', $this->regional->id)->where('stock_tipo', $tipo)->value('cantidad');
    }

    private function agregarStock(Bodega $bodega, int $cantidad): void
    {
        DB::transaction(fn () => app(InventarioStockService::class)->incrementar($bodega->id, 'P01', $cantidad));
    }
}
