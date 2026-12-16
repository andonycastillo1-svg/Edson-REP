<?php

namespace Tests\Feature;

use App\Services\IntegridadMigraciones;
use Illuminate\Database\Events\MigrationStarted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class ProteccionMigracionesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::getDatabaseName());
        Schema::create('almacenista_supervisores', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('supervisor_id');
            $t->unsignedBigInteger('almacenista_id');
        });
    }

    private function vincular(int $almacenista): void
    {
        DB::table('almacenista_supervisores')->insert(['supervisor_id' => 1, 'almacenista_id' => $almacenista]);
    }

    private function iniciar(string $nombre): void
    {
        $migracion = require database_path("migrations/$nombre.php");
        event(new MigrationStarted($migracion, 'up'));
    }

    public function test_m48_se_detiene_antes_de_seleccionar_un_almacenista(): void
    {
        $this->vincular(2);
        $this->vincular(3);
        try {
            $this->iniciar('2026_06_09_000004_limit_supervisor_to_one_almacenista');
            $this->fail('Debió interrumpir la migración.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('M48 detenida', $e->getMessage());
        }
        $this->assertSame([2, 3], DB::table('almacenista_supervisores')->orderBy('id')->pluck('almacenista_id')->all());
    }

    public function test_m48_acepta_una_relacion_y_no_permuta_las_existentes(): void
    {
        $this->vincular(3);
        $this->iniciar('2026_06_09_000004_limit_supervisor_to_one_almacenista');
        $this->assertDatabaseHas('almacenista_supervisores', ['almacenista_id' => 3]);
    }

    private function crearSaldo(): void
    {
        Schema::create('productos', fn (Blueprint $t) => $t->string('codigo')->primary());
        Schema::create('bodegas', fn (Blueprint $t) => $t->id());
        Schema::create('inventarios', function (Blueprint $t) {
            $t->id();
            $t->string('producto_codigo');
            $t->foreign('producto_codigo')->references('codigo')->on('productos')->restrictOnDelete();
            $t->foreignId('bodega_id')->constrained('bodegas')->restrictOnDelete();
            $t->string('stock_tipo');
        });
        DB::table('productos')->insert(['codigo' => 'P1']);
        DB::table('bodegas')->insert(['id' => 1]);
        DB::table('inventarios')->insert(['producto_codigo' => 'P1', 'bodega_id' => 1, 'stock_tipo' => 'nuevo']);
    }

    public function test_completa_indices_ausentes_sin_duplicarlos_y_conserva_ambas_condiciones(): void
    {
        $this->crearSaldo();
        DB::table('inventarios')->insert(['producto_codigo' => 'P1', 'bodega_id' => 1, 'stock_tipo' => 'usado']);
        $proteccion = app(IntegridadMigraciones::class);
        $proteccion->asegurar(DB::connection());
        $proteccion->asegurar(DB::connection());
        $this->assertTrue(Schema::hasIndex('inventarios', ['producto_codigo', 'bodega_id', 'stock_tipo'], 'unique'));
        $this->assertTrue(Schema::hasIndex('almacenista_supervisores', ['supervisor_id'], 'unique'));
        $this->assertDatabaseCount('inventarios', 2);
        $this->assertCount(2, Schema::getForeignKeys('inventarios'));
    }

    public function test_m50_se_detiene_si_existen_saldos_duplicados(): void
    {
        $this->crearSaldo();
        DB::table('inventarios')->insert(['producto_codigo' => 'P1', 'bodega_id' => 1, 'stock_tipo' => 'nuevo']);
        $this->expectExceptionMessage('Hay saldos repetidos');
        $this->iniciar('2026_07_08_000001_add_reusable_return_stock_fields');
    }

    public function test_no_confia_en_el_nombre_de_un_indice_incorrecto(): void
    {
        $this->crearSaldo();
        Schema::table('inventarios', fn (Blueprint $t) => $t->index('bodega_id', 'uq_producto_bodega_stock_tipo'));
        $this->expectExceptionMessage('definición inesperada');
        $this->iniciar('2026_07_09_165540_drop_old_unique_index_from_inventarios_table');
    }
}
