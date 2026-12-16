<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Support\RefreshDatabase;
use Tests\TestCase;

class InstalacionNeutralTest extends TestCase
{
    use RefreshDatabase;

    public function test_el_arranque_limpio_neutraliza_solo_el_motivo_inicial_y_conserva_su_politica(): void
    {
        $id = DB::table('motivos_asignacion')->where('codigo', 'cambio_por_energuate')->value('id');
        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);
        $this->assertDatabaseMissing('motivos_asignacion', ['codigo' => 'cambio_por_energuate']);
        $this->assertDatabaseHas('motivos_asignacion', [
            'id' => $id, 'codigo' => 'cambio_por_cliente', 'nombre' => 'Cambio por solicitud del cliente',
            'politica' => 'sin_propuesta', 'activo' => true,
        ]);
        $this->assertDatabaseMissing('sistema_ajustes', ['clave' => 'general']);
        $this->assertDatabaseCount('users', 0);
    }

    public function test_la_inicializacion_respeta_instalaciones_configuradas(): void
    {
        $general = json_encode(['empresa' => 'Empresa configurada'], JSON_THROW_ON_ERROR);
        DB::table('sistema_ajustes')->insert(['clave' => 'general', 'valor' => $general]);
        $this->seed(DatabaseSeeder::class);
        $this->assertDatabaseHas('motivos_asignacion', ['codigo' => 'cambio_por_energuate']);
        $this->assertDatabaseHas('sistema_ajustes', ['clave' => 'general', 'valor' => $general]);
    }

    public function test_un_motivo_personalizado_no_se_reemplaza_al_inicializar(): void
    {
        DB::table('motivos_asignacion')->where('codigo', 'cambio_por_energuate')->update(['nombre' => 'Convenio especial']);
        $this->seed(DatabaseSeeder::class);
        $this->assertDatabaseHas('motivos_asignacion', ['codigo' => 'cambio_por_energuate', 'nombre' => 'Convenio especial']);
    }

    public function test_recuperar_clave_usa_la_marca_sin_cambiar_la_configuracion_del_correo(): void
    {
        config(['app.name' => 'Edson-REP', 'mail.from.name' => 'Edson-REP', 'mail.default' => 'array']);
        DB::table('sistema_ajustes')->insert([
            'clave' => 'general', 'valor' => json_encode(['nombre' => 'Mi almacén', 'empresa' => 'Comercial Sierra'], JSON_THROW_ON_ERROR),
        ]);
        $usuario = User::factory()->create();
        $this->post(route('password.email'), ['email' => $usuario->email])->assertSessionHasNoErrors();
        $correo = Mail::mailer()->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        $this->assertSame('Comercial Sierra', $correo->getFrom()[0]->getName());
        $this->assertStringContainsString('Mi almacén', $correo->getHtmlBody());
        $this->assertStringNotContainsString('NetSolutions', $correo->getHtmlBody());
        $this->assertSame('Edson-REP', config('mail.from.name'));
        $this->assertSame('Edson-REP', config('app.name'));
    }
}
