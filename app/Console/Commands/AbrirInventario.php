<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Apertura\AperturaInventario;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class AbrirInventario extends Command
{
    protected $signature = 'inventario:apertura {archivo : CSV privado de posiciones al corte}
        {--usuario= : ID del superadministrador autorizado}
        {--aplicar= : Huella exacta de la simulación aprobada}';

    protected $description = 'Simula o registra una única apertura de saldos físicos y custodias históricas';

    public function handle(AperturaInventario $apertura): int
    {
        $id = $this->option('usuario');
        if (! $this->input->isInteractive() || ! is_string($id) || ! ctype_digit($id)) {
            $this->error('Se requiere una sesión interactiva y --usuario con el ID del responsable.');

            return self::FAILURE;
        }
        $usuario = User::find($id);
        $clave = $this->secret('Contraseña actual del responsable', false);
        if (! $usuario || ! is_string($clave) || ! Hash::check($clave, $usuario->password)) {
            $this->error('Acceso no autorizado.');

            return self::FAILURE;
        }
        auth()->setUser($usuario);
        try {
            $resumen = $apertura->procesar($this->argument('archivo'), $this->option('aplicar'));
            $this->info('Apertura · '.$resumen['estado'].' · '.($resumen['por_unidad'] ? 'unidades' : 'lotes'));
            $this->line("Disponibles {$resumen['disponibles']} · En custodia {$resumen['asignadas']}");
            $this->table(['Bodega / condición / posición', 'Unidades'], collect($resumen['desglose'])
                ->map(fn ($cantidad, $grupo) => [$grupo, $cantidad])->values()->all());
            $this->line('Huella SHA-256 '.$resumen['huella']);

            return self::SUCCESS;
        } catch (ValidationException $e) {
            $this->error(collect($e->errors())->flatten()->first());
        } catch (AuthorizationException|AccessDeniedHttpException $e) {
            $this->error('El usuario carece de autorización para la apertura.');
        } catch (QueryException $e) {
            $this->error('Error de base de datos (SQLSTATE '.$e->getCode().'). Verifica el estado de la apertura antes de reintentar.');
        } finally {
            auth()->forgetUser();
        }

        return self::FAILURE;
    }
}
