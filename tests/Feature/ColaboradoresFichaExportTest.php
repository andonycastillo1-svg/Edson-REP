<?php

namespace Tests\Feature;

use App\Models\AlertaReemplazo;
use App\Models\AsignacionInventario;
use App\Models\AsignacionVehiculo;
use App\Models\Bodega;
use App\Models\Colaborador;
use App\Models\Producto;
use App\Models\User;
use App\Models\Vehiculo;
use App\Models\VehiculoProductoAsignacion;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\RefreshDatabase;
use Tests\TestCase;

class ColaboradoresFichaExportTest extends TestCase
{
    use RefreshDatabase;

    public static function descargas(): array
    {
        return [
            'individual de Administración' => ['admin', 1, false],
            'masiva de Administración' => ['admin', 1, true],
            'individual de RR. HH.' => ['rrhh', 4, false],
            'masiva de RR. HH.' => ['rrhh', 4, true],
        ];
    }

    #[DataProvider('descargas')]
    public function test_ficha_excel_incluye_solo_inventario_directo(string $perfil, int $rol, bool $masiva): void
    {
        config(['modulos.vehiculos' => true]);
        DB::table('roles')->insert([
            ['id' => 1, 'nombre' => 'Administrador'],
            ['id' => 4, 'nombre' => 'Recursos Humanos'],
        ]);
        $usuario = User::factory()->create(['role_id' => $rol, 'name' => 'Responsable de prueba']);
        $bodega = Bodega::create(['nombre' => 'Central', 'tipo' => 'Principal']);
        $colaborador = Colaborador::create(['codigo' => 'C01', 'nombre' => 'Ana de prueba', 'puesto' => 'Técnica', 'estado' => 'Activo']);
        $sinAsignaciones = Colaborador::create(['codigo' => 'C02', 'nombre' => 'Bruno de prueba', 'puesto' => 'Técnico', 'estado' => 'Activo']);
        $this->registrarAsignacionDirecta($colaborador, $bodega, $usuario);
        $this->registrarEquipoDeVehiculo($colaborador, $bodega);

        $this->actingAs($usuario);
        $detalle = route($perfil.'.colaboradores.detalle', $colaborador);
        $this->getJson($detalle)->assertOk()
            ->assertJsonPath('vehiculo_asignado.vin', 'VIN-DE-PRUEBA')
            ->assertJsonPath('productos_vehiculo.0.producto_codigo', 'REF-EXCLUIDA')
            ->assertJsonPath('total_general', 148.5)
            ->assertJsonCount(3, 'incidencias');

        $binder = Cell::getValueBinder();
        $respuesta = $masiva
            ? $this->post(route($perfil.'.colaboradores.fichas_tecnicas_masivas'), ['codigos' => [$colaborador->codigo, $sinAsignaciones->codigo]])
            : $this->get(route($perfil.'.colaboradores.ficha_tecnica', $colaborador));
        $respuesta->assertOk()->assertDownload();
        $archivo = $respuesta->baseResponse->getFile()->getPathname();
        try {
            Cell::setValueBinder(new DefaultValueBinder);
            $libro = IOFactory::createReader('Xlsx')->load($archivo);
            $hoja = $libro->getActiveSheet();
            $this->assertSame([
                'Tipo de registro', 'Código colaborador', 'Colaborador', 'Puesto', 'Estado colaborador',
                'Código producto', 'Producto', 'Bodega', 'Cantidad', 'Costo unitario', 'Total asignado',
                'Fecha asignación', 'Fecha vencimiento', 'Estado / vida útil', 'Motivo', 'Fecha del incidente',
                'Registrado por', 'Estado de revisión', 'Detalle / observaciones',
            ], $hoja->rangeToArray('A7:S7')[0]);
            $this->assertSame('S', $hoja->getHighestColumn());
            $this->assertSame('A7:S'.($masiva ? 14 : 12), $hoja->getAutoFilter()->getRange());
            $this->assertContains('A1:S1', $hoja->getMergeCells());
            $this->assertTrue($hoja->getStyle('S7')->getFont()->getBold());
            $this->assertGreaterThan(0, $hoja->getColumnDimension('S')->getWidth());
            $this->assertSame('dd/mm/yyyy', $hoja->getStyle('L8')->getNumberFormat()->getFormatCode());
            $this->assertSame('dd/mm/yyyy', $hoja->getStyle('M8')->getNumberFormat()->getFormatCode());
            $this->assertSame('dd/mm/yyyy hh:mm', $hoja->getStyle('P9')->getNumberFormat()->getFormatCode());

            $this->assertSame([
                'Inventario directo', 'Devolución en buen estado', 'Robo', 'Incidencia', 'TOTAL INVENTARIO DIRECTO',
                ...($masiva ? ['Inventario directo', 'TOTAL INVENTARIO DIRECTO'] : []),
            ], array_column($hoja->rangeToArray('A8:S'.$hoja->getHighestDataRow()), 0));
            $this->assertSame('Ana de prueba', $hoja->getCell('C8')->getValue());
            $this->assertSame('Herramienta de prueba', $hoja->getCell('G8')->getValue());
            $this->assertSame(14.25, $hoja->getCell('J8')->getValue());
            $this->assertSame(28.5, $hoja->getCell('K8')->getValue());
            $this->assertSame('Responsable de prueba', $hoja->getCell('Q9')->getValue());
            $this->assertSame('Pendiente de revisión', $hoja->getCell('R11')->getValue());
            $this->assertSame('Incidencia directa conservada', $hoja->getCell('S11')->getValue());
            $this->assertSame(28.5, $hoja->getCell('K12')->getValue());
            if ($masiva) {
                $this->assertSame('Bruno de prueba', $hoja->getCell('C13')->getValue());
                $this->assertSame('Sin productos asignados directamente', $hoja->getCell('G13')->getValue());
                $this->assertSame(0.0, $hoja->getCell('K14')->getValue());
            }

            $contenido = implode("\n", array_merge(...$hoja->toArray()));
            $this->assertDoesNotMatchRegularExpression('/vehículo|refacción|\b(?:Marca|Modelo|Placa|VIN)\b|REF-EXCLUIDA/iu', $contenido);
        } finally {
            Cell::setValueBinder($binder);
            unlink($archivo);
        }
    }

    private function registrarAsignacionDirecta(Colaborador $colaborador, Bodega $bodega, User $usuario): void
    {
        Producto::create(['codigo' => 'H01', 'nombre' => 'Herramienta de prueba']);
        $asignacion = AsignacionInventario::create([
            'colaborador_codigo' => $colaborador->codigo, 'producto_codigo' => 'H01', 'bodega_id' => $bodega->id,
            'cantidad_asignada' => 2, 'costo_unitario' => 14.25, 'user_id' => $usuario->id,
            'fecha' => now()->subDays(5), 'fecha_vencimiento' => now()->addDays(10), 'estado' => 'Activa',
        ]);
        $asignacion->movimientos()->create([
            'tipo' => 'Devolucion', 'estado_devolucion' => 'buen_estado', 'cantidad' => 1,
            'ocurrio_en' => now()->subDays(2), 'user_id' => $usuario->id,
        ]);
        $incidencia = $asignacion->incidencias()->create([
            'motivo' => 'robado', 'cantidad' => 1, 'resultado_stock' => 'sin_retorno', 'ocurrio_en' => now()->subDay(),
            'estado_vida' => 'desconocida', 'registrado_por' => $usuario->id,
        ]);
        AlertaReemplazo::create([
            'incidencia_inventario_id' => $incidencia->id, 'colaborador_codigo' => $colaborador->codigo,
            'producto_codigo' => 'H01', 'cantidad' => 1, 'estado' => AlertaReemplazo::ESTADO_PENDIENTE,
            'fecha_asignacion_anterior' => $asignacion->fecha, 'fecha_dano_reemplazo' => $incidencia->ocurrio_en,
            'detalle' => 'Incidencia directa conservada',
        ]);
    }

    private function registrarEquipoDeVehiculo(Colaborador $colaborador, Bodega $bodega): void
    {
        $vehiculo = Vehiculo::create(['vin' => 'VIN-DE-PRUEBA', 'placa' => 'PLACA-QA', 'marca' => 'Marca QA', 'modelo' => 'Modelo QA']);
        $asignacion = AsignacionVehiculo::create([
            'vehiculo_vin' => $vehiculo->vin, 'colaborador_codigo' => $colaborador->codigo, 'fecha_inicio' => today(), 'activa' => true,
        ]);
        $producto = Producto::create(['codigo' => 'REF-EXCLUIDA', 'nombre' => 'Refacción de prueba', 'categoria' => 'Refacciones']);
        $refaccion = VehiculoProductoAsignacion::create([
            'asignacion_vehiculo_id' => $asignacion->id, 'vehiculo_vin' => $vehiculo->vin,
            'producto_codigo' => $producto->codigo, 'bodega_id' => $bodega->id, 'cantidad' => 3, 'fecha' => today(), 'activa' => true,
        ]);
        $proveedor = DB::table('proveedores')->insertGetId(['nombre' => 'Proveedor de prueba']);
        $compra = DB::table('compras')->insertGetId(['fecha_compra' => today(), 'proveedor_id' => $proveedor, 'bodega_id' => $bodega->id]);
        DB::table('compra_detalles')->insert([
            'compra_id' => $compra, 'producto_codigo' => $producto->codigo, 'cantidad' => 3, 'precio_unitario' => 40, 'valor_total' => 120,
        ]);
        // Hay incidencias históricas identificadas por VIN y otras por la refacción asignada.
        foreach ([['vehiculo_vin' => $vehiculo->vin], ['vehiculo_producto_asignacion_id' => $refaccion->id]] as $referencia) {
            AlertaReemplazo::create($referencia + [
                'colaborador_codigo' => $colaborador->codigo, 'producto_codigo' => $producto->codigo,
                'fecha_asignacion_anterior' => now()->subDays(5), 'fecha_dano_reemplazo' => now()->subDay(),
                'detalle' => 'Incidencia de vehículo excluida',
            ]);
        }
    }
}
