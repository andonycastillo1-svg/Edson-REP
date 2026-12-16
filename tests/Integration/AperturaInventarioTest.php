<?php

namespace Tests\Integration;

use App\Models\AsignacionInventario;
use App\Models\User;
use App\Services\Apertura\AperturaInventario;
use App\Services\Apertura\ArchivoApertura;
use App\Sistema\Seguridad;
use Database\Seeders\AdminSeeder;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AperturaInventarioTest extends TestCase
{
    use DatabaseTransactions;

    private $archivo;

    private string $ruta;

    private string $clave;

    private int $bodega;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        if (! $this->app->environment('testing') || ! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)
            || ! preg_match('/^edson_\w+_(test|qa)$/D', DB::getDatabaseName())
            || config('database.connections.'.DB::getDriverName().'.host') !== 'localhost'
            || User::exists() || DB::table('inventarios')->exists()) {
            throw new \LogicException('Se requiere una base MariaDB local de pruebas migrada y sin usuarios ni saldos.');
        }
        $this->clave = Str::random(32).'aB9!';
        config(['auth.admin_bootstrap' => ['email' => 'prueba@example.invalid', 'password' => $this->clave]]);
    }

    private function preparar(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(AdminSeeder::class);
        $this->admin = User::sole();
        $this->actingAs($this->admin);
        app(Seguridad::class)->cambiarSuper($this->admin, true);
        $this->bodega = DB::table('bodegas')->insertGetId(['nombre' => 'Principal', 'tipo' => 'Principal']);
        $region = DB::table('regiones')->insertGetId(['nombre' => 'Norte']);
        DB::table('productos')->insert(['codigo' => '001', 'nombre' => 'Producto', 'vida_util_meses' => 10]);
        DB::table('colaboradores')->insert(['codigo' => 'C1', 'nombre' => 'Persona', 'region_id' => $region]);
        $this->csv($this->filas());
    }

    private function filas(): array
    {
        return [
            ['A1', 'disponible', $this->bodega, '001', 'nuevo', 8, '11.21', '2024-02-22 12:15:00', 10, 25920000, '', '', '', '', ''],
            ['A2', 'disponible', $this->bodega, '001', 'usado', 1, '0', '2024-02-01 10:00:00', 8, 7200000, '', '', '', '', ''],
            ['H1', 'asignado', $this->bodega, '001', 'usado', 2, '100000000.19', '2023-10-10 14:00:00', 12, 864000, 'C1',
                '2024-02-25 08:00:00', '2024-02-26 09:00:00', 'HOJA-10', $this->admin->id],
        ];
    }

    private function csv(array $filas): void
    {
        $this->archivo = tmpfile();
        $this->ruta = stream_get_meta_data($this->archivo)['uri'];
        foreach ([ArchivoApertura::CAMPOS, ...$filas] as $fila) {
            fputcsv($this->archivo, $fila, ',', '"', '');
        }
        fflush($this->archivo);
    }

    public function test_inicio_idempotente_sin_usuarios_ficticios_ni_concesiones_sobrescritas(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('roles', 5);
        $this->assertDatabaseCount('sistema_permisos_rol', 4);
        $this->seed(AdminSeeder::class);
        $hash = User::sole()->password;
        config(['auth.admin_bootstrap.password' => Str::random(32).'aB9!']);
        $this->seed(AdminSeeder::class);
        $this->assertSame($hash, User::sole()->password);
        DB::table('sistema_permisos_rol')->where('permiso', 'flujo.revisar')->update(['permitido' => false]);
        $this->seed(DatabaseSeeder::class);
        $this->assertDatabaseHas('sistema_permisos_rol', ['permiso' => 'flujo.revisar', 'permitido' => false]);
        $this->assertDatabaseCount('compras', 0);
        $this->assertDatabaseCount('movimientos', 0);
        $this->assertDatabaseCount('sistema_auditoria', 1);
    }

    public function test_la_inicializacion_conserva_nombres_personalizados_y_permisos_en_mariadb(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(AdminSeeder::class);
        $admin = User::sole();
        DB::table('sistema_superadministradores')->insert(['user_id' => $admin->id, 'activo' => true]);
        $this->actingAs($admin);
        $coordinacion = DB::table('roles')->where('ambito_operativo', 5)->sole();
        $regla = ['role_id' => $coordinacion->id, 'permiso' => 'flujo.revisar'];
        DB::table('sistema_permisos_rol')->where($regla)->update(['permitido' => false]);
        $nombres = [1 => 'Dirección', 2 => 'Almacén', 3 => 'Inspección', 4 => 'Personal', $coordinacion->id => 'Revisión'];
        foreach ($nombres as $id => $nombre) {
            $this->patch(route('sistema.rol.renombrar', $id), ['nombre' => $nombre, 'current_password' => $this->clave])
                ->assertSessionHasNoErrors()->assertRedirect(route('sistema.rol', $id));
        }
        $this->patchJson(route('sistema.rol.renombrar', 2), ['nombre' => 'DIRECCIÓN', 'current_password' => $this->clave])
            ->assertUnprocessable()->assertJsonValidationErrors('nombre');

        $this->seed(DatabaseSeeder::class);
        $this->seed(AdminSeeder::class);
        $this->assertSame($nombres, DB::table('roles')->orderBy('id')->pluck('nombre', 'id')->all());
        $this->assertDatabaseHas('sistema_permisos_rol', $regla + ['permitido' => false]);
        $this->assertDatabaseHas('roles', ['id' => $coordinacion->id, 'ambito_operativo' => 5]);
        $this->assertSame(1, $admin->fresh()->rolOperativo());
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('sistema_superadministradores', 1);
        $this->assertSame(5, DB::table('sistema_auditoria')->where('accion', 'renombrar_rol')->count());
    }

    public function test_comando_exige_identidad_y_solo_aplica_con_huella(): void
    {
        $this->preparar();
        $opciones = ['archivo' => $this->ruta, '--usuario' => (string) $this->admin->id];
        $pregunta = 'Contraseña actual del responsable';
        $this->artisan('inventario:apertura', $opciones)->expectsQuestion($pregunta, 'incorrecta')->assertFailed();
        $this->artisan('inventario:apertura', $opciones)->expectsQuestion($pregunta, $this->clave)
            ->expectsOutputToContain('simulación')->assertSuccessful();
        $this->assertDatabaseCount('inventarios', 0);
        $this->actingAs($this->admin);
        $previa = app(AperturaInventario::class)->procesar($this->ruta);
        $this->artisan('inventario:apertura', $opciones + ['--aplicar' => $previa['huella']])
            ->expectsQuestion($pregunta, $this->clave)->expectsOutputToContain('aplicada')->assertSuccessful();
        $this->assertDatabaseCount('inventario_aperturas', 1);
    }

    public function test_no_inicializa_credenciales_por_defecto(): void
    {
        $this->seed(DatabaseSeeder::class);
        config(['auth.admin_bootstrap.password' => null]);
        $this->expectException(ValidationException::class);
        app(AdminSeeder::class)->run();
    }

    public function test_admin_ordinario_no_puede_abrir_inventario(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(AdminSeeder::class);
        $this->actingAs(User::sole());
        $this->expectException(AuthorizationException::class);
        app(AperturaInventario::class)->procesar('sin-acceso.csv');
    }

    public static function modalidades(): array
    {
        return ['lotes' => [false], 'unidades' => [true]];
    }

    #[DataProvider('modalidades')]
    public function test_apertura_atomica_y_repetible_con_custodias_separadas(bool $unidades): void
    {
        config(['inventario.seguimiento_unidades' => $unidades]);
        $this->preparar();
        $servicio = app(AperturaInventario::class);
        DB::enableQueryLog();
        $previa = $servicio->procesar($this->ruta);
        $consultas = DB::getQueryLog();
        DB::disableQueryLog();
        foreach ($consultas as $consulta) {
            $this->assertStringNotContainsString('for update', strtolower($consulta['query']));
            $this->assertMatchesRegularExpression('/^(select|savepoint|release)/i', $consulta['query']);
        }
        $this->assertSame(8, $previa['desglose'][$this->bodega.' / nuevo / disponible']);
        $this->assertSame(9, $previa['disponibles']);
        $this->assertSame(2, $previa['asignadas']);
        $this->assertDatabaseCount('inventario_aperturas', 0);
        $this->assertDatabaseCount('inventarios', 0);
        $this->assertSame('aplicada', $servicio->procesar($this->ruta, $previa['huella'])['estado']);
        $this->assertSame('ya aplicada', $servicio->procesar($this->ruta, $previa['huella'])['estado']);
        $this->assertDatabaseCount('inventario_aperturas', 1);
        $this->assertDatabaseCount('inventario_apertura_lineas', $unidades ? 11 : 4);
        $this->assertDatabaseCount('inventarios', 2);
        $this->assertDatabaseHas('inventarios', ['stock_tipo' => 'nuevo', 'cantidad' => 8]);
        $this->assertDatabaseHas('inventarios', ['stock_tipo' => 'usado', 'cantidad' => 1]);
        $this->assertDatabaseCount('asignaciones_inventarios', 2);
        $this->assertDatabaseCount('entregas_inventario', 1);
        $this->assertDatabaseCount('asignacion_periodos', $unidades ? 2 : 0);
        $this->assertDatabaseCount('inventario_existencias', $unidades ? 11 : 0);
        $this->assertDatabaseCount('movimientos', 0);
        $this->assertDatabaseCount('asignacion_movimientos', 0);
        $this->assertDatabaseCount('asignacion_estado_historiales', 2);
        $this->assertDatabaseCount('alertas_reemplazos_rrhh', 0);
        $this->assertSame(1, DB::table('sistema_auditoria')->where('accion', 'apertura_historica')->count());
        foreach (AsignacionInventario::custodiaActiva()->get() as $fila) {
            $this->assertSame('C1', $fila->colaborador_codigo);
            $this->assertSame(100000000.19, $fila->costoAcreditado());
            $this->assertSame(12, $fila->mesesAcreditados());
            $this->assertSame('2024-02-25 08:00:00', $fila->fecha->toDateTimeString());
            $this->assertSame('2024-03-07 09:00:00', $fila->fecha_vencimiento->toDateTimeString());
        }
        $this->artisan('inventario:contrastar-saldos', $unidades ? [] : ['--lotes' => true])->assertSuccessful();
        $filas = $this->filas();
        $filas[0][5] = 9;
        $this->csv($filas);
        $this->expectException(ValidationException::class);
        $servicio->procesar($this->ruta);
    }

    public function test_no_admite_referencias_inexistentes_ni_duplicados_ni_archivo_cambiado(): void
    {
        $this->preparar();
        $servicio = app(AperturaInventario::class);
        $huella = $servicio->procesar($this->ruta)['huella'];
        foreach ([0 => 'a1', 2 => '999999', 3 => 'OTRO', 5 => '0', 6 => '-1', 7 => '2024-02-30 00:00:00',
            9 => '99999999999', 10 => 'C2', 12 => '2023-05-01 10:00:00', 14 => '999999'] as $campo => $valor) {
            $filas = $this->filas();
            $filas[2][$campo] = $valor;
            $this->csv($filas);
            try {
                $servicio->procesar($this->ruta);
                $this->fail("Se aceptó el campo inválido $campo");
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
        }
        $this->assertDatabaseCount('inventario_aperturas', 0);
        $this->csv([$this->filas()[0]]);
        $this->expectException(ValidationException::class);
        $servicio->procesar($this->ruta, $huella);
    }

    public function test_dos_referencias_no_pueden_contar_la_misma_posicion(): void
    {
        $this->preparar();
        $filas = $this->filas();
        $filas[] = array_replace($filas[0], [0 => 'OTRA', 5 => '7']);
        $this->csv($filas);
        $this->expectExceptionMessage('Contenido repetido');
        app(AperturaInventario::class)->procesar($this->ruta);
    }

    public function test_no_mezcla_una_apertura_con_operaciones_previas(): void
    {
        $this->preparar();
        DB::table('inventarios')->insert(['bodega_id' => $this->bodega, 'producto_codigo' => '001', 'cantidad' => 12]);
        $this->expectException(ValidationException::class);
        app(AperturaInventario::class)->procesar($this->ruta);
    }

    public function test_denegacion_individual_tambien_impide_simular(): void
    {
        $this->preparar();
        DB::table('sistema_permisos_usuario')->insert(['user_id' => $this->admin->id, 'permiso' => 'flujo.importar', 'permitido' => false]);
        $this->expectException(AuthorizationException::class);
        app(AperturaInventario::class)->procesar($this->ruta);
    }

    public function test_fallo_durante_la_aplicacion_revierte_cabecera_y_detalle(): void
    {
        $this->preparar();
        $servicio = app(AperturaInventario::class);
        $previa = $servicio->procesar($this->ruta);
        DB::connection()->beforeExecuting(function ($sql) {
            if (str_starts_with($sql, 'insert into `asignaciones_inventarios`')) {
                throw new \RuntimeException('fallo controlado');
            }
        });
        try {
            $servicio->procesar($this->ruta, $previa['huella']);
            $this->fail('Se esperaba un fallo de la escritura.');
        } catch (\RuntimeException $e) {
            $this->assertSame('fallo controlado', $e->getMessage());
        }
        foreach (['inventario_aperturas', 'inventario_apertura_lineas', 'inventarios', 'inventario_lotes_operativos',
            'inventario_existencias', 'entregas_inventario'] as $tabla) {
            $this->assertDatabaseCount($tabla, 0);
        }
    }
}
