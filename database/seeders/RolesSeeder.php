<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class RolesSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            if (! DB::table('sistema_ajustes')->where('clave', 'seguridad.mutex')->lockForUpdate()->first()) {
                throw new RuntimeException('Completa las migraciones de configuración antes de inicializar los roles.');
            }
            $roles = DB::table('roles')->lockForUpdate()->get()->keyBy('id');
            foreach ([1 => 'Administrador', 2 => 'Encargado', 3 => 'Supervisor', 4 => 'Consultas'] as $id => $nombre) {
                if ($roles->has($id)) {
                    if ($roles[$id]->nombre !== $nombre || ! $roles[$id]->activo) {
                        throw new RuntimeException("El rol base $id está personalizado o inactivo. Revisa su configuración.");
                    }

                    continue;
                }
                if (DB::table('roles')->where('nombre', $nombre)->exists()) {
                    throw new RuntimeException("El nombre del rol $id ya está ocupado. No se reasignarán identificadores.");
                }
                DB::table('roles')->insert(compact('id', 'nombre'));
            }

            // M60 pudo asignar un ID mayor que 5 en instalaciones actualizadas.
            $rol = $roles->first(fn ($rol) => $rol->id > 4 && $rol->ambito_operativo == 5
                && in_array($rol->nombre, ['Coordinador', 'Coordinador de requerimientos'], true));
            if (! $rol || ! $rol->activo) {
                throw new RuntimeException('Verifica el rol de coordinación creado por la migración del flujo operativo.');
            }
            // No restaurar concesiones retiradas por Administración en una instalación en uso.
            if (DB::table('users')->exists()) {
                return;
            }
            if ($roles->count() === 1 && ! DB::table('sistema_ajustes')->whereIn('clave', ['general', 'asistente_inicial'])->exists()) {
                $this->neutralizarMotivoInicial();
            }
            foreach (['panel.consultar', 'flujo.inspecciones', 'flujo.consolidados', 'flujo.revisar'] as $permiso) {
                $clave = ['role_id' => $rol->id, 'permiso' => $permiso];
                if (! DB::table('sistema_permisos_rol')->where($clave)->exists()) {
                    DB::table('sistema_permisos_rol')->insert($clave + ['permitido' => true]);
                }
            }
        });
    }

    private function neutralizarMotivoInicial(): void
    {
        // M69 crea este motivo antes del primer arranque. No tocar catálogos ya personalizados.
        if (DB::table('asignaciones_inventarios')->exists()
            || DB::table('motivos_asignacion')->where('codigo', 'cambio_por_cliente')->exists()) {
            return;
        }
        $motivo = DB::table('motivos_asignacion')->where('codigo', 'cambio_por_energuate')->lockForUpdate()->first();
        if ($motivo && $motivo->codigo === 'cambio_por_energuate' && $motivo->nombre === 'Cambio por Energuate'
            && $motivo->politica === 'sin_propuesta' && $motivo->activo) {
            DB::table('motivos_asignacion')->where('id', $motivo->id)
                ->update(['codigo' => 'cambio_por_cliente', 'nombre' => 'Cambio por solicitud del cliente']);
        }
    }
}
