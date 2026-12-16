<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

class AdminSeeder extends Seeder
{
    public function run(): void
    {
        $credenciales = Validator::make([
            'email' => config('auth.admin_bootstrap.email'),
            'password' => config('auth.admin_bootstrap.password'),
        ], [
            'email' => ['required', 'email'],
            'password' => ['required', Password::min(16)->mixedCase()->letters()->numbers()->symbols()],
        ])->validate();

        DB::transaction(function () use ($credenciales) {
            if (! DB::table('sistema_ajustes')->where('clave', 'seguridad.mutex')->lockForUpdate()->first()
                || ! DB::table('roles')->where(['id' => 1, 'activo' => true])->lockForUpdate()->first()) {
                throw new \RuntimeException('Inicializa primero la configuración y los roles.');
            }
            $usuario = User::where('email', $credenciales['email'])->lockForUpdate()->first();
            if ($usuario && $usuario->acceso_activo && (int) $usuario->role_id === 1) {
                return;
            }
            if ($usuario || User::exists()) {
                throw new \RuntimeException('La instalación ya tiene cuentas. Gestiona el acceso desde Seguridad.');
            }

            $admin = User::create([
                'email' => $credenciales['email'],
                'name' => 'Administrador',
                'password' => Hash::make($credenciales['password']),
                'role_id' => 1,
            ]);
            app(\App\Sistema\Auditoria::class)->registrar('seguridad', 'administrador_inicial', $admin->id);
        });
    }
}
