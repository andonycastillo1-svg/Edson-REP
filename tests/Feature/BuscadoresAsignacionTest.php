<?php

namespace Tests\Feature;

use App\Models\Bodega;
use App\Models\Colaborador;
use App\Models\Producto;
use App\Models\Region;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\RefreshDatabase;
use Tests\TestCase;

class BuscadoresAsignacionTest extends TestCase
{
    use RefreshDatabase;

    private Bodega $principal;
    private Bodega $regional;
    private User $admin;
    private User $operador;
    private string $codigo = 'EMP-001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['inventario.seguimiento_unidades' => false]);
        DB::table('roles')->insert([['id' => 1, 'nombre' => 'Administrador'], ['id' => 2, 'nombre' => 'Operador']]);
        $this->principal = Bodega::create(['nombre' => 'Bodega principal', 'tipo' => 'Principal']);
        $this->regional = Bodega::create(['nombre' => 'Bodega regional', 'tipo' => 'Regional']);
        $this->admin = User::factory()->create(['role_id' => 1]);
        $this->operador = User::factory()->create(['role_id' => 2, 'bodega_id' => $this->regional->id]);
        $region = Region::create(['nombre' => 'Norte', 'activa' => true]);
        Colaborador::create([
            'codigo' => $this->codigo, 'nombre' => 'Ana Torres Luna', 'puesto' => 'Técnica de campo',
            'region_id' => $region->id, 'estado' => 'Activo',
        ]);
        Colaborador::create([
            'codigo' => 'EMP-002', 'nombre' => 'Nora Torres', 'puesto' => 'Supervisora', 'region_id' => $region->id, 'estado' => 'Inactivo',
        ]);

        foreach ([
            ['CAM-2XL', 'Camisa operativa', 'Tela reflectiva impermeable'],
            ['EQUIPO-9', 'Llave de seguridad', null],
            ['SIN-SALDO', 'Camisa de prueba agotada', null],
            ['RETIRADO', 'Camisa de prueba inactiva', null],
        ] as [$codigo, $nombre, $descripcion]) {
            Producto::create(compact('codigo', 'nombre', 'descripcion'));
        }
        Producto::whereKey('RETIRADO')->update(['activo' => false]);
        $this->existencias($this->principal, 'CAM-2XL', 'nuevo', 8);
        $this->existencias($this->principal, 'CAM-2XL', 'usado', 2);
        $this->existencias($this->principal, 'RETIRADO', 'nuevo', 5);
        $this->existencias($this->principal, 'SIN-SALDO', 'nuevo', 0);
        $this->existencias($this->regional, 'CAM-2XL', 'usado', 1);
        $this->existencias($this->regional, 'EQUIPO-9', 'nuevo', 2);
    }

    public function test_busca_por_codigo_nombre_o_apellido_sin_enviar_el_catalogo_completo(): void
    {
        $this->actingAs($this->admin)->get(route('admin.asignaciones.create'))->assertOk()
            ->assertDontSee('Ana Torres Luna')->assertDontSee('Camisa operativa');
        foreach (['EMP-001', 'Ana', 'Torres Luna'] as $q) {
            $this->getJson(route('admin.asignaciones.participantes', compact('q')))
                ->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertExactJson([[
                    'codigo' => $this->codigo, 'nombre' => 'Ana Torres Luna', 'puesto' => 'Técnica de campo', 'region' => 'Norte',
                ]]);
        }
        $this->getJson(route('admin.asignaciones.participantes', ['codigo' => 'EMP-002']))->assertOk()->assertExactJson([]);
        for ($i = 0; $i < 16; $i++) {
            Colaborador::create(['codigo' => 'M-'.$i, 'nombre' => 'Coincidencia '.$i, 'puesto' => 'Técnico', 'estado' => 'Activo']);
        }
        $this->getJson(route('admin.asignaciones.participantes', ['q' => 'Coincidencia']))->assertOk()->assertJsonCount(15);
    }

    public function test_productos_filtran_existencias_y_permisos_por_bodega(): void
    {
        $this->actingAs($this->admin);
        foreach (['CAM-2XL', 'Camisa', 'reflectiva impermeable'] as $q) {
            $this->getJson($this->productos('admin', $this->principal, compact('q')))->assertOk()->assertJsonCount(1)
                ->assertJsonPath('0.codigo', 'CAM-2XL')->assertJsonPath('0.nuevo', 8)->assertJsonPath('0.usado', 2);
        }
        $this->getJson($this->productos('admin', $this->principal, ['codigo' => 'SIN-SALDO']))
            ->assertOk()->assertJsonPath('0.nuevo', 0)->assertJsonPath('0.usado', 0);
        $this->getJson($this->productos('admin', $this->principal, ['codigo' => 'RETIRADO']))->assertOk()->assertExactJson([]);
        $this->actingAs($this->operador)->getJson($this->productos('operador', $this->regional, ['q' => 'camisa']))
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.nuevo', 0)->assertJsonPath('0.usado', 1);
        $this->getJson($this->productos('operador', $this->principal))->assertForbidden();

        DB::table('sistema_permisos_usuario')->insert(['user_id' => $this->operador->id, 'permiso' => 'asignaciones.crear', 'permitido' => false]);
        $this->actingAs($this->operador->fresh())->getJson($this->productos('operador', $this->regional))->assertForbidden();
        $this->getJson(route('operador.asignaciones.participantes'))->assertForbidden();
    }

    public function test_asignacion_independiente_de_varios_productos_conserva_origen_y_prioriza_usados(): void
    {
        $this->actingAs($this->admin);
        $ruta = route('admin.asignaciones.store');
        $datos = ['solicitud_id' => (string) Str::uuid(), 'colaborador_codigo' => $this->codigo];
        $primero = ['producto_codigo' => 'CAM-2XL', 'bodega_id' => $this->principal->id, 'cantidad_asignada' => 1];
        $segundo = ['producto_codigo' => 'EQUIPO-9', 'bodega_id' => $this->regional->id, 'cantidad_asignada' => 1];

        $this->postJson($ruta, $datos + ['items' => [$primero, $primero]])
            ->assertUnprocessable()->assertJsonValidationErrors('items.1.producto_codigo');
        $this->postJson($ruta, $datos + ['items' => [['producto_codigo' => 'SIN-SALDO', 'bodega_id' => $this->principal->id]]])
            ->assertUnprocessable();
        $this->assertDatabaseCount('asignaciones_inventarios', 0);
        $this->post($ruta, $datos + ['items' => [$primero, $segundo]])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('asignaciones_inventarios', ['producto_codigo' => 'CAM-2XL',
            'bodega_id' => $this->principal->id, 'stock_tipo' => 'usado', 'colaborador_codigo' => $this->codigo]);
        $this->assertDatabaseHas('asignaciones_inventarios', ['producto_codigo' => 'EQUIPO-9',
            'bodega_id' => $this->regional->id, 'stock_tipo' => 'nuevo', 'colaborador_codigo' => $this->codigo]);
        $this->assertDatabaseHas('inventarios', ['producto_codigo' => 'CAM-2XL',
            'bodega_id' => $this->principal->id, 'stock_tipo' => 'nuevo', 'cantidad' => 8]);
    }

    private function productos(string $perfil, Bodega $bodega, array $parametros = []): string
    {
        return route($perfil.'.asignaciones.productos_disponibles',
            ['colaborador_codigo' => $this->codigo, 'bodega_id' => $bodega->id, ...$parametros]);
    }

    private function existencias(Bodega $bodega, string $producto, string $tipo, int $cantidad): void
    {
        DB::table('inventarios')->insert([
            'bodega_id' => $bodega->id, 'producto_codigo' => $producto, 'stock_tipo' => $tipo,
            'cantidad' => $cantidad, 'vida_util_disponible_segundos' => 86400,
        ]);
    }
}
