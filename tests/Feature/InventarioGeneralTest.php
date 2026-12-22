<?php

namespace Tests\Feature;

use App\Models\Bodega;
use App\Models\Operacion;
use App\Models\Producto;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\Support\RefreshDatabase;
use Tests\TestCase;

class InventarioGeneralTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        DB::table('roles')->insert([
            ['id' => 2, 'nombre' => 'Almacenista'],
            ['id' => 3, 'nombre' => 'Supervisor'],
        ]);
    }

    public function test_una_cuenta_sin_bodega_consulta_todas_las_existencias_y_exporta_los_mismos_resultados(): void
    {
        $central = Bodega::create(['nombre' => 'CENTRAL QA', 'tipo' => 'Principal']);
        $coc = Bodega::create(['nombre' => 'COCI', 'ubicacion' => ' Salcajá ', 'tipo' => 'Regional']);
        $noc = Bodega::create(['nombre' => 'COCI', 'ubicacion' => 'San Marcos', 'tipo' => 'Regional']);
        $vacia = Bodega::create(['nombre' => 'Bodega vacía QA', 'ubicacion' => ' ', 'tipo' => 'Regional']);
        Producto::create(['codigo' => 'FTG-0', 'nombre' => 'Alicate']);
        Producto::create(['codigo' => 'FTG-X', 'nombre' => 'Alicate reforzado']);
        Producto::create(['codigo' => 'FTG-Z', 'nombre' => 'Alicate sin saldo']);
        foreach ([
            [$central, 'FTG-0', 'nuevo', 15], [$central, 'FTG-0', 'usado', 3], [$central, 'FTG-0', 'danado', 10],
            [$coc, 'FTG-0', 'nuevo', 5], [$coc, 'FTG-0', 'usado', 2], [$noc, 'FTG-0', 'nuevo', 8],
            [$coc, 'FTG-X', 'nuevo', 4], [$vacia, 'FTG-0', 'baja', 1],
            [$central, 'FTG-Z', 'nuevo', 0], [$central, 'FTG-Z', 'danado', 7],
        ] as [$bodega, $codigo, $tipo, $cantidad]) {
            $this->existencia($bodega, $codigo, $tipo, $cantidad);
        }
        $antes = DB::table('inventarios')->orderBy('id')->get()->toJson();

        $usuario = User::factory()->create(['role_id' => 3]);
        $this->permisos($usuario, ['inventario_general.consultar' => true, 'inventario_general.exportar' => true]);
        $this->actingAs($usuario->fresh());

        $filtros = ['producto_codigo' => 'FTG-0', 'orden' => 'total', 'direccion' => 'desc'];
        $respuesta = $this->get(route('inventario-general.index', $filtros))
            ->assertOk()->assertSee('Bodega vacía QA')->assertSee('Quitar filtro de producto')
            ->assertSee('<option value="'.$coc->id.'" >COCI - Salcajá</option>', false)
            ->assertSee('<option value="'.$noc->id.'" >COCI - San Marcos</option>', false)
            ->assertViewHas('columnas', fn ($columnas) => $columnas['bodega_'.$coc->id] === 'COCI - Salcajá'
                && $columnas['bodega_'.$noc->id] === 'COCI - San Marcos')
            ->assertSeeText('Nuevos 0')->assertSeeText('Usados 0');
        $registros = $respuesta->viewData('existencias');
        $this->assertSame(1, $registros->total());
        $fila = $registros->first();
        $this->assertSame(['FTG-0', 'Alicate', 28, 5, 33], [$fila->codigo, $fila->producto, $fila->nuevos, $fila->usados, $fila->total]);
        $saldoCentral = $fila->bodegas[$central->id];
        $this->assertSame([15, 3, 18], [$saldoCentral->nuevos, $saldoCentral->usados, $saldoCentral->total]);
        $this->get(route('inventario-general.index', ['q' => 'reforzado', 'bodega' => $coc->id]))
            ->assertOk()->assertSee(route('inventario-general.index', ['producto_codigo' => 'FTG-X', 'orden' => 'bodega']))
            ->assertViewHas('bodegasVisibles', fn ($visibles) => $visibles->modelKeys() === [$coc->id])
            ->assertViewHas('existencias', fn ($resultados) => $resultados->total() === 1 && $resultados->first()->codigo === 'FTG-X');
        $this->get(route('inventario-general.index', ['q' => '0']))
            ->assertOk()->assertViewHas('existencias', fn ($resultados) => $resultados->total() === 1);
        $this->get(route('inventario-general.index', ['orden' => 'bodega_'.$coc->id]))
            ->assertOk()->assertViewHas('existencias', fn ($resultados) => $resultados->pluck('codigo')->all() === ['FTG-X', 'FTG-0']);
        $this->get(route('inventario-general.index', ['bodega' => $vacia->id]))
            ->assertOk()->assertViewHas('existencias', fn ($resultados) => $resultados->isEmpty())
            ->assertViewHas('totales', fn ($totales) => [$totales->nuevos, $totales->usados, $totales->total] === [0, 0, 0]);
        $this->getJson(route('inventario-general.index', ['bodega' => 9999]))->assertUnprocessable()
            ->assertJsonValidationErrors('bodega');

        $hoja = $this->leerExcel($filtros)->getActiveSheet();
        $this->assertSame('Bodega vacía QA', $hoja->getCell('C7')->getValue());
        $this->assertSame('CENTRAL QA', $hoja->getCell('E7')->getValue());
        $this->assertSame('COCI - Salcajá', $hoja->getCell('G7')->getValue());
        $this->assertSame('COCI - San Marcos', $hoja->getCell('I7')->getValue());
        $this->assertArrayHasKey('E7:F7', $hoja->getMergeCells());
        $this->assertSame([
            ['Código', 'Producto', 'Nuevos', 'Usados', 'Nuevos', 'Usados', 'Nuevos', 'Usados', 'Nuevos', 'Usados', 'Total nuevos', 'Total usados', 'Total disponible'],
            ['FTG-0', 'Alicate', 0, 0, 15, 3, 5, 2, 8, 0, 28, 5, 33],
        ], $hoja->rangeToArray('A8:M9', formatData: false));
        $this->assertSame('A8:M9', $hoja->getAutoFilter()->getRange());
        $this->assertSame('Totales generales', $hoja->getCell('A11')->getValue());
        $this->assertSame([[28, 5, 33]], $hoja->rangeToArray('K11:M11', formatData: false));

        $hojaFiltrada = $this->leerExcel(['bodega' => $coc->id, 'orden' => 'nuevos'])->getActiveSheet();
        $this->assertSame('COCI - Salcajá', $hojaFiltrada->getCell('C7')->getValue());
        $this->assertSame('Bodega: COCI - Salcajá', $hojaFiltrada->getCell('B5')->getValue());
        $this->assertSame([
            ['FTG-X', 'Alicate reforzado', 4, 0, 4, 0, 4],
            ['FTG-0', 'Alicate', 5, 2, 5, 2, 7],
        ], $hojaFiltrada->rangeToArray('A9:G10', formatData: false));
        $this->assertSame([[9, 2, 11]], $hojaFiltrada->rangeToArray('E12:G12', formatData: false));

        $this->assertSame($antes, DB::table('inventarios')->orderBy('id')->get()->toJson());
    }

    public function test_la_consulta_global_no_concede_acceso_a_operaciones_de_bodega_ni_a_exportar(): void
    {
        $central = Bodega::create(['nombre' => 'Central QA', 'tipo' => 'Principal']);
        $norte = Bodega::create(['nombre' => 'Norte QA', 'tipo' => 'Regional']);
        $producto = Producto::create(['codigo' => 'P-QA', 'nombre' => 'Casco de prueba']);
        $this->existencia($central, $producto->codigo, 'nuevo', 5);

        $operador = User::factory()->create(['role_id' => 2, 'bodega_id' => $norte->id]);
        $creador = User::factory()->create(['role_id' => 2, 'bodega_id' => $central->id]);
        $traslado = Operacion::create([
            'tipo' => Operacion::TIPO_TRASLADO, 'estado' => Operacion::ESTADO_PENDIENTE,
            'bodega_origen_id' => $central->id, 'bodega_destino_id' => $norte->id, 'creado_por' => $creador->id,
        ]);
        $traslado->detalles()->create(['producto_codigo' => $producto->codigo, 'cantidad' => 1]);

        $this->actingAs($operador)->get(route('inventario-general.index'))->assertForbidden();
        $this->permisos($operador, [
            'inventario_general.consultar' => true, 'asignaciones.crear' => false,
            'traslados.crear' => false, 'traslados.aprobar' => false,
        ]);
        $this->actingAs($operador->fresh())->get(route('inventario-general.index', ['bodega' => $central->id]))
            ->assertOk()->assertSeeText('Casco de prueba');
        $this->get(route('inventario-general.exportar'))->assertForbidden();
        $this->get(route('operador.bodegas.show', $central))->assertForbidden();
        $this->postJson(route('admin.bodegas.entrada.store', $central), ['producto_codigo' => $producto->codigo, 'cantidad' => 1])
            ->assertForbidden();
        $this->postJson(route('operador.asignaciones.store'))->assertForbidden();
        $this->postJson(route('operador.operaciones.traslados.store'))->assertForbidden();
        $this->postJson(route('operador.operaciones.traslados.aprobar', $traslado))->assertForbidden();

        $soloExportar = User::factory()->create(['role_id' => 3]);
        $this->permisos($soloExportar, ['inventario_general.exportar' => true]);
        $this->actingAs($soloExportar->fresh())->get(route('inventario-general.exportar'))->assertForbidden();
        $this->assertDatabaseCount('inventarios', 1);
        $this->assertDatabaseHas('inventarios', ['bodega_id' => $central->id, 'producto_codigo' => $producto->codigo, 'cantidad' => 5]);
        $this->assertDatabaseCount('operaciones', 1);
        $this->assertDatabaseHas('operaciones', ['id' => $traslado->id, 'estado' => Operacion::ESTADO_PENDIENTE]);
    }

    public function test_la_paginacion_conserva_busqueda_bodega_y_orden(): void
    {
        $bodega = Bodega::create(['nombre' => 'Principal QA', 'tipo' => 'Principal']);
        $regional = Bodega::create(['nombre' => 'Regional QA', 'tipo' => 'Regional']);
        foreach (range(1, 26) as $numero) {
            $codigo = sprintf('QA-%02d', $numero);
            Producto::create(['codigo' => $codigo, 'nombre' => 'Pieza '.$codigo]);
            $this->existencia($bodega, $codigo, 'nuevo', $numero);
        }
        $this->existencia($regional, 'QA-26', 'usado', 2);
        $usuario = User::factory()->create(['role_id' => 3]);
        $this->permisos($usuario, ['inventario_general.consultar' => true]);
        $filtros = ['q' => 'Pieza', 'bodega' => $bodega->id, 'orden' => 'total', 'direccion' => 'desc'];

        $this->actingAs($usuario->fresh());
        DB::enableQueryLog();
        try {
            $this->get(route('inventario-general.index'))->assertOk()
                ->assertViewHas('existencias', fn ($primera) => $primera->total() === 26 && $primera->count() === 25);
            $consultasStock = collect(DB::getQueryLog())->filter(fn ($consulta) => str_contains($consulta['query'], 'inventarios'));
            $this->assertCount(3, $consultasStock);
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $respuesta = $this->get(route('inventario-general.index', $filtros))->assertOk();
        $registros = $respuesta->viewData('existencias');
        $this->assertSame(26, $registros->total());
        $this->assertSame(25, $registros->count());
        $this->assertSame('QA-26', $registros->first()->codigo);
        $this->get($registros->nextPageUrl())->assertOk()
            ->assertViewHas('existencias', fn ($segunda) => $segunda->count() === 1 && $segunda->first()->codigo === 'QA-01')
            ->assertViewHas('totales', fn ($totales) => [$totales->nuevos, $totales->usados, $totales->total] === [351, 0, 351])
            ->assertViewHas('filtros', fn ($activos) => $activos['q'] === 'Pieza' && (int) $activos['bodega'] === $bodega->id);
    }

    private function leerExcel(array $filtros): Spreadsheet
    {
        $excel = $this->get(route('inventario-general.exportar', $filtros))->assertDownload('inventario-general.xlsx');
        $archivo = $excel->baseResponse->getFile()->getPathname();
        $binder = Cell::getValueBinder();

        try {
            Cell::setValueBinder(new DefaultValueBinder);

            return IOFactory::load($archivo);
        } finally {
            Cell::setValueBinder($binder);
            unlink($archivo);
        }
    }

    private function existencia(Bodega $bodega, string $codigo, string $tipo, int $cantidad): void
    {
        DB::table('inventarios')->insert([
            'bodega_id' => $bodega->id, 'producto_codigo' => $codigo, 'stock_tipo' => $tipo, 'cantidad' => $cantidad,
        ]);
    }

    private function permisos(User $usuario, array $reglas): void
    {
        foreach ($reglas as $permiso => $permitido) {
            DB::table('sistema_permisos_usuario')->insert(['user_id' => $usuario->id, 'permiso' => $permiso, 'permitido' => $permitido]);
        }
    }
}
