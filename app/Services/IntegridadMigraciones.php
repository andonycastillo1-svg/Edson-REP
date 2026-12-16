<?php

namespace App\Services;

use Illuminate\Database\Connection;
use Illuminate\Database\Events\MigrationEnded;
use Illuminate\Database\Events\MigrationStarted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use ReflectionClass;
use RuntimeException;

final class IntegridadMigraciones
{
    private const SALDO = ['producto_codigo', 'bodega_id', 'stock_tipo'];

    private const INDICE = 'uq_producto_bodega_stock_tipo';

    // Una correctiva posterior por sí sola no puede recuperar los vínculos eliminados por M48.
    public function antesDeMigrar(MigrationStarted $evento): void
    {
        if ($evento->method !== 'up') {
            return;
        }
        $archivo = basename((new ReflectionClass($evento->migration))->getFileName());
        $db = DB::connection($evento->migration->getConnection());
        if ($archivo === '2026_06_09_000004_limit_supervisor_to_one_almacenista.php') {
            $this->supervisores($db);

            // Si entra una segunda relación entre la comprobación y el up histórico,
            // bloquear su DELETE antes de enviar la sentencia al motor.
            $enCurso = true;
            $db->beforeExecuting(static function (string $sql) use (&$enCurso) {
                if ($enCurso && preg_match('/^\s*delete\b.*almacenista_supervisores/i', $sql)) {
                    throw new RuntimeException('M48 detenida. Se intentó retirar una relación de supervisión.');
                }
            });
            $id = spl_object_id($evento->migration);
            Event::listen(MigrationEnded::class, static function (MigrationEnded $fin) use (&$enCurso, $id) {
                if (spl_object_id($fin->migration) === $id) {
                    $enCurso = false;
                }
            });
        }
        if (in_array($archivo, [
            '2026_07_08_000001_add_reusable_return_stock_fields.php',
            '2026_07_09_164753_update_unique_index_in_inventarios_for_stock_tipo.php',
            '2026_07_09_165540_drop_old_unique_index_from_inventarios_table.php',
        ], true)) {
            $this->validarSaldos($db, historica: true);
        }
    }

    private function supervisores(Connection $db): void
    {
        if ($db->table('almacenista_supervisores')->groupBy('supervisor_id')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('M48 detenida. Hay supervisores con varios almacenistas. Preserva y concilia los vínculos antes de continuar.');
        }
    }

    private function validarSaldos(Connection $db, bool $historica = false): void
    {
        $schema = $db->getSchemaBuilder();
        $clave = $schema->hasColumn('inventarios', 'stock_tipo') ? self::SALDO : array_slice(self::SALDO, 0, 2);
        if (! $historica && $clave !== self::SALDO) {
            throw new RuntimeException('Falta stock_tipo. Comprueba el historial de migraciones.');
        }
        $columnasNulas = collect($schema->getColumns('inventarios'))->whereIn('name', $clave)->where('nullable', true);
        if ($columnasNulas->isNotEmpty()) {
            throw new RuntimeException('La clave del saldo admite valores nulos. Revisa la definición antes de continuar.');
        }
        $duplicados = $db->table('inventarios')->groupBy(...$clave)->havingRaw('COUNT(*) > 1');
        if ($duplicados->exists()) {
            throw new RuntimeException('Hay saldos repetidos en inventarios. Concilia cada condición sin sumar ni eliminar filas automáticamente.');
        }
        foreach ($schema->getIndexes('inventarios') as $indice) {
            $columnas = $indice['columns'];
            if ($indice['name'] === self::INDICE && (! $indice['unique'] || $columnas !== self::SALDO)) {
                throw new RuntimeException('El índice de inventario tiene una definición inesperada. Revisa sus tres columnas y unicidad.');
            }
            if ($indice['name'] === 'uq_producto_bodega' && (! $indice['unique'] || $columnas !== ['producto_codigo', 'bodega_id'])) {
                throw new RuntimeException('La clave histórica de inventario fue personalizada. Se requiere revisión.');
            }
            if (! $historica && $indice['unique'] && count($columnas) === 2 && ! array_diff(['producto_codigo', 'bodega_id'], $columnas)) {
                throw new RuntimeException('Sigue vigente la unicidad por producto y bodega que impide separar condiciones. Requiere conciliación.');
            }
        }
    }

    public function asegurar(Connection $db): void
    {
        $this->supervisores($db);
        $this->validarSaldos($db);
        $schema = $db->getSchemaBuilder();
        $foraneas = collect($schema->getForeignKeys('inventarios'));
        $faltantes = [];
        foreach (['producto_codigo' => ['productos', 'codigo'], 'bodega_id' => ['bodegas', 'id']] as $campo => [$tabla, $pk]) {
            $actuales = $foraneas->filter(fn ($fk) => in_array($campo, $fk['columns'], true));
            foreach ($actuales as $fk) {
                if ($fk['columns'] !== [$campo] || $fk['foreign_table'] !== $tabla || $fk['foreign_columns'] !== [$pk]
                    || (in_array($db->getDriverName(), ['mysql', 'mariadb'], true) && $fk['foreign_schema'] !== $db->getDatabaseName())
                    || ! in_array(strtolower($fk['on_delete']), ['restrict', 'no action'], true)) {
                    throw new RuntimeException("La relación de inventarios.$campo no coincide con el esquema esperado.");
                }
            }
            if ($db->table('inventarios as i')->leftJoin("$tabla as p", "i.$campo", '=', "p.$pk")->whereNull("p.$pk")->exists()) {
                throw new RuntimeException("Hay inventarios sin referencia válida en $tabla. Se requiere conciliación.");
            }
            if ($actuales->isEmpty()) {
                if (! in_array($db->getDriverName(), ['mysql', 'mariadb'], true)) {
                    throw new RuntimeException("Falta la relación de $campo. No se reconstruirá una tabla con datos.");
                }
                $faltantes[$campo] = [$tabla, $pk];
            }
        }
        foreach (['almacenista_supervisores' => [['supervisor_id'], 'alm_sup_sup_unique'],
            'inventarios' => [self::SALDO, self::INDICE]] as $tabla => [$columnas, $nombre]) {
            $indices = collect($schema->getIndexes($tabla));
            if (! $indices->contains(fn ($i) => $i['unique'] && $i['columns'] === $columnas)) {
                if ($indices->contains('name', $nombre)) {
                    throw new RuntimeException("El nombre $nombre corresponde a otro índice.");
                }
                $schema->table($tabla, fn (Blueprint $t) => $t->unique($columnas, $nombre));
            }
        }
        foreach ($faltantes as $campo => [$tabla, $pk]) {
            $schema->table('inventarios', fn (Blueprint $t) => $t->foreign($campo)->references($pk)
                ->on($tabla)->cascadeOnUpdate()->restrictOnDelete());
        }
    }
}
