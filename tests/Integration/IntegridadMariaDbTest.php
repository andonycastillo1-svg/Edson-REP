<?php

namespace Tests\Integration;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Solo sobre una base de ensayo nueva. Los objetos se conservan para inspección. */
class IntegridadMariaDbTest extends TestCase
{
    public function test_repara_las_referencias_y_el_dominio_antiguo_sin_perder_filas(): void
    {
        $this->assertTrue($this->app->environment('testing'));
        $this->assertContains(DB::getDriverName(), ['mysql', 'mariadb']);
        $this->assertSame('localhost', DB::connection()->getConfig('host'));
        $this->assertMatchesRegularExpression('/^edson_integridad_\w+_qa$/D', DB::getDatabaseName());
        $this->assertEmpty(Schema::getTables(DB::getDatabaseName()));

        Schema::create('productos', fn (Blueprint $t) => $t->string('codigo', 50)->primary());
        Schema::create('bodegas', fn (Blueprint $t) => $t->id());
        Schema::create('almacenista_supervisores', function (Blueprint $t) {
            $t->id();
            $t->foreignId('supervisor_id');
            $t->foreignId('almacenista_id');
        });
        Schema::create('inventarios', function (Blueprint $t) {
            $t->id();
            $t->string('producto_codigo', 50);
            $t->foreignId('bodega_id');
            $t->string('stock_tipo', 30);
            $t->unsignedInteger('cantidad');
        });
        Schema::create('asignacion_movimientos', fn (Blueprint $t) => $t->enum('tipo', ['Asignacion', 'Devolucion']));
        Schema::create('asignaciones_inventarios', fn (Blueprint $t) => $t->decimal('costo_unitario', 10, 2)->nullable());
        Schema::create('inventario_lotes_operativos', fn (Blueprint $t) => $t->decimal('valor_referencia', 10, 2)->nullable());
        DB::table('asignacion_movimientos')->insert(['tipo' => 'Devolucion']);
        DB::table('asignaciones_inventarios')->insert(['costo_unitario' => '88.25']);
        DB::table('almacenista_supervisores')->insert(['supervisor_id' => 1, 'almacenista_id' => 2]);
        DB::table('inventarios')->insert(['producto_codigo' => 'A', 'bodega_id' => 1, 'stock_tipo' => 'nuevo', 'cantidad' => 8]);

        $integridad = require database_path('migrations/2026_12_16_000001_verify_inventory_and_supervisor_integrity.php');
        $dominio = require database_path('migrations/2026_12_16_000002_align_stock_costs_and_replacement_type.php');
        try {
            $integridad->up();
            $this->fail('Faltan los maestros referenciados.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('sin referencia válida', $e->getMessage());
        }
        $this->assertDatabaseHas('inventarios', ['cantidad' => 8]);
        DB::table('productos')->insert(['codigo' => 'A']);
        DB::table('bodegas')->insert(['id' => 1]);
        foreach (range(1, 2) as $intento) {
            $integridad->up();
            $dominio->up();
        }
        $this->assertCount(2, Schema::getForeignKeys('inventarios'));
        $this->assertTrue(Schema::hasIndex('inventarios', ['producto_codigo', 'bodega_id', 'stock_tipo'], 'unique'));
        $this->assertTrue(Schema::hasIndex('almacenista_supervisores', ['supervisor_id'], 'unique'));
        $this->assertDatabaseHas('almacenista_supervisores', ['supervisor_id' => 1, 'almacenista_id' => 2]);
        $this->assertDatabaseHas('asignaciones_inventarios', ['costo_unitario' => '88.25']);
        DB::table('asignacion_movimientos')->insert(['tipo' => 'Reemplazo']);
        $this->assertDatabaseHas('asignacion_movimientos', ['tipo' => 'Devolucion']);
        $this->assertDatabaseHas('asignacion_movimientos', ['tipo' => 'Reemplazo']);
        $this->assertSame('decimal(12,2)', Schema::getColumnType('inventario_lotes_operativos', 'valor_referencia', true));
        DB::table('inventarios')->insert(['producto_codigo' => 'A', 'bodega_id' => 1, 'stock_tipo' => 'usado', 'cantidad' => 2]);
        foreach ([['A', 1, 1062], ['B', 1, 1452], ['A', 9, 1452]] as [$codigo, $bodega, $error]) {
            try {
                DB::table('inventarios')->insert(['producto_codigo' => $codigo, 'bodega_id' => $bodega, 'stock_tipo' => 'nuevo', 'cantidad' => 1]);
                $this->fail('El motor aceptó una fila inválida.');
            } catch (\Illuminate\Database\QueryException $e) {
                $this->assertSame($error, $e->errorInfo[1]);
            }
        }
        $this->assertDatabaseCount('inventarios', 2);
    }
}
