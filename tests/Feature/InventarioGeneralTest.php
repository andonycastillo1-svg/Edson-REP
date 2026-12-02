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
        $central = Bodega::create(['nombre' => 'Central QA', 'tipo' => 'Principal']);
        $coc = Bodega::create(['nombre' => 'COC QA', 'tipo' => 'Regional']);
        $noc = Bodega::create(['nombre' => 'NOC QA', 'tipo' => 'Regional']);
        $vacia = Bodega::create(['nombre' => 'Bodega vacía QA', 'tipo' => 'Regional']);
        Producto::create(['codigo' => 'FTG-0', 'nombre' => 'Alicate']);
        Producto::create(['codigo' => 'FTG-X', 'nombre' => 'Alicate reforzado']);
        foreach ([
            [$central, 'FTG-0', 'nuevo', 15], [$central, 'FTG-0', 'usado', 3], [$central, 'FTG-0', 'danado', 10],
            [$coc, 'FTG-0', 'nuevo', 5], [$coc, 'FTG-0', 'usado', 2], [$noc, 'FTG-0', 'nuevo', 8],
            [$coc, 'FTG-X', 'nuevo', 4], [$vacia, 'FTG-0', 'baja', 1],
        ] as [$bodega, $codigo, $tipo, $cantidad]) {
            $this->existencia($bodega, $codigo, $tipo, $cantidad);
        }
        $antes = DB::table('inventarios')->orderBy('id')->get()->toJson();

        $usuario = User::factory()->create(['role_id' => 3]);
        $this->permisos($usuario, ['inventario_general.consultar' => true, 'inventario_general.exportar' => true]);
        $this->actingAs($usuario->fresh());

        $filtros = ['producto_codigo' => 'FTG-0', 'orden' => 'total', 'direccion' => 'desc'];
        $esperadas = [
            ['FTG-0', 'Alicate', 'Central QA', 15, 3, 18],
            ['FTG-0', 'Alicate', 'NOC QA', 8, 0, 8],
            ['FTG-0', 'Alicate', 'COC QA', 5, 2, 7],
        ];

        $this->get(route('inventario-general.index', $filtros))
            ->assertOk()->assertSee('Bodega vacía QA')->assertSee('Quitar filtro de producto')
            ->assertViewHas('existencias', fn ($resultados) => $resultados->total() === 3
                && $resultados->getCollection()->map(fn ($fila) => [
                    $fila->codigo, $fila->producto, $fila->bodega, (int) $fila->nuevos, (int) $fila->usados, (int) $fila->total,
                ])->all() === $esperadas);
        $this->get(route('inventario-general.index', ['q' => 'reforzado', 'bodega' => $coc->id]))
            ->assertOk()->assertSee(route('inventario-general.index', ['producto_codigo' => 'FTG-X', 'orden' => 'bodega']))
            ->assertViewHas('existencias', fn ($resultados) => $resultados->total() === 1 && $resultados->first()->codigo === 'FTG-X');
        $this->get(route('inventario-general.index', ['q' => '0']))
            ->assertOk()->assertViewHas('existencias', fn ($resultados) => $resultados->total() === 3);
        $this->get(route('inventario-general.index', ['bodega' => $vacia->id]))
            ->assertOk()->assertViewHas('existencias', fn ($resultados) => $resultados->isEmpty());
        $this->getJson(route('inventario-general.index', ['bodega' => 9999]))->assertUnprocessable()
            ->assertJsonValidationErrors('bodega');

        $excel = $this->get(route('inventario-general.exportar', $filtros))->assertDownload('inventario-general.xlsx');
        $archivo = $excel->baseResponse->getFile()->getPathname();
        $binder = Cell::getValueBinder();
        try {
            Cell::setValueBinder(new DefaultValueBinder);
            $libro = IOFactory::load($archivo);
            $this->assertSame($esperadas, $libro->getActiveSheet()->rangeToArray('A8:F10', formatData: false));
            $this->assertSame(10, $libro->getActiveSheet()->getHighestDataRow());
        } finally {
            Cell::setValueBinder($binder);
            unlink($archivo);
        }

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
        foreach (range(1, 26) as $numero) {
            $codigo = sprintf('QA-%02d', $numero);
            Producto::create(['codigo' => $codigo, 'nombre' => 'Pieza '.$codigo]);
            $this->existencia($bodega, $codigo, 'nuevo', $numero);
        }
        $usuario = User::factory()->create(['role_id' => 3]);
        $this->permisos($usuario, ['inventario_general.consultar' => true]);
        $filtros = ['q' => 'Pieza', 'bodega' => $bodega->id, 'orden' => 'total', 'direccion' => 'desc'];

        $respuesta = $this->actingAs($usuario->fresh())->get(route('inventario-general.index', $filtros))->assertOk();
        $registros = $respuesta->viewData('existencias');
        $this->assertSame(26, $registros->total());
        $this->assertSame(25, $registros->count());
        $this->assertSame('QA-26', $registros->first()->codigo);
        $this->get($registros->nextPageUrl())->assertOk()
            ->assertViewHas('existencias', fn ($segunda) => $segunda->count() === 1 && $segunda->first()->codigo === 'QA-01')
            ->assertViewHas('filtros', fn ($activos) => $activos['q'] === 'Pieza' && (int) $activos['bodega'] === $bodega->id);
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
