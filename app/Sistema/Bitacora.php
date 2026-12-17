<?php

namespace App\Sistema;

use Illuminate\Support\Str;

class Bitacora
{
    public static function modulo(string $modulo): string
    {
        return Modulos::DEFINICIONES[$modulo][0] ?? match ($modulo) {
            'configuracion' => 'Configuración',
            'seguridad' => 'Seguridad',
            default => Str::headline($modulo),
        };
    }

    public static function accion(string $accion): string
    {
        if (str_starts_with($accion, 'notificacion_')) {
            $evento = substr($accion, strlen('notificacion_'));

            return 'Regla de aviso: '.(Ajustes::EVENTOS[$evento] ?? Str::headline($evento));
        }

        return match ($accion) {
            'cambiar_vigencia' => 'Cambiar el estado de un registro',
            'configuracion_inicial' => 'Guardar configuración inicial',
            'guardar_borrador_asignacion' => 'Guardar borrador de asignación',
            'copiar_plantilla_borrador' => 'Copiar plantilla al borrador personal',
            'guardar_borrador_documento' => 'Guardar borrador de documento',
            'crear_documento_personalizado' => 'Crear documento personalizado',
            'editar_documento_personalizado' => 'Editar documento personalizado',
            'duplicar_documento_personalizado' => 'Duplicar documento personalizado',
            'estado_documento_personalizado' => 'Cambiar estado de documento personalizado',
            'eliminar_documento_personalizado' => 'Eliminar documento personalizado',
            'emitir_documento_personalizado' => 'Emitir documento personalizado',
            'publicar_formato_documento' => 'Publicar plantilla',
            'restaurar_formato_documento' => 'Restaurar y publicar plantilla',
            'logotipo_empresa' => 'Actualizar logotipo empresarial',
            'parametros' => 'Cambiar parámetros generales',
            'presentacion' => 'Cambiar presentación',
            'crear_campo' => 'Crear campo personalizado',
            'actualizar_campo' => 'Actualizar campo personalizado',
            'archivar_campo' => 'Archivar campo personalizado',
            'opcion_campo' => 'Actualizar opción de lista',
            'guardar_campo' => 'Guardar valor de un campo',
            'crear_rol' => 'Crear rol',
            'renombrar_rol' => 'Renombrar rol',
            'actualizar_rol' => 'Actualizar rol',
            'permiso_rol' => 'Cambiar permiso de un rol',
            'permiso_usuario' => 'Cambiar acceso de una cuenta',
            'retirar_permisos_por_cambio_rol' => 'Retirar excepciones al cambiar el rol',
            'superadministrador' => 'Cambiar acceso de Superadministrador',
            'crear_cuenta_administrativa' => 'Crear cuenta administrativa',
            'actualizar_acceso_cuenta' => 'Actualizar acceso de una cuenta',
            'actualizar_contrasena' => 'Cambiar contraseña de una cuenta',
            'estado_cuenta' => 'Cambiar estado de una cuenta',
            'confirmacion_invalida' => 'Confirmación de seguridad incorrecta',
            default => Str::headline($accion),
        };
    }

    public static function referencia(?string $registro): string
    {
        if ($registro === null) {
            return '—';
        }
        if (str_starts_with($registro, 'presentacion.')) {
            return self::modulo(Str::after($registro, '.'));
        }

        return match ($registro) {
            'general' => 'Parámetros generales',
            'notificaciones' => 'Notificaciones',
            default => $registro,
        };
    }

    public static function persona(object $actor): string
    {
        return $actor->name ?? ($actor->actor_id === null ? 'Sistema' : 'Cuenta histórica');
    }

    public static function detalles(?string $antes, ?string $despues, string $accion): array
    {
        $anterior = $antes ? (array) json_decode($antes, true) : [];
        $actual = $despues ? (array) json_decode($despues, true) : [];
        $etiquetas = [
            ...IdentidadEmpresa::CAMPOS,
            'nombre' => 'Nombre', 'empresa' => 'Empresa', 'descripcion' => 'Descripción', 'etiqueta' => 'Etiqueta',
            'ayuda' => 'Ayuda', 'orden' => 'Posición', 'activo' => 'Activo', 'obligatorio' => 'Obligatorio',
            'formulario' => 'Formulario', 'tabla' => 'Visible en tabla', 'filtro' => 'Filtro',
            'exportacion' => 'Incluido en exportación', 'stock_minimo' => 'Nivel mínimo', 'vida_util' => 'Vida útil (meses)',
            'inactividad' => 'Inactividad (minutos)', 'pagina' => 'Registros por página',
            'buscar' => 'Incluir en búsqueda', 'version' => 'Versión', 'restaurada_desde' => 'Versión restaurada',
            'paso' => 'Paso del asistente', 'finalizado' => 'Asistente finalizado',
        ];
        $opciones = [
            'role_id' => 'Rol', 'bodega_id' => 'Bodega', 'bodega_principal' => 'Bodega principal', 'almacenista_id' => 'Almacenista',
            'categorias' => 'Categorías', 'columnas' => 'Columnas', 'ordenar' => 'Columna de ordenamiento',
            'roles' => 'Roles destinatarios', 'usuarios' => 'Cuentas destinatarias',
            'credencial_actualizada' => 'Contraseña', 'permiso_lectura' => 'Acceso adicional de lectura',
            'permiso_edicion' => 'Acceso adicional de edición',
        ];
        $permisos = in_array($accion, ['permiso_usuario', 'permiso_rol', 'retirar_permisos_por_cambio_rol'], true);
        $cambios = [];
        foreach (array_unique([...array_keys($anterior), ...array_keys($actual)]) as $clave) {
            $valorAnterior = $anterior[$clave] ?? null;
            $valorActual = $actual[$clave] ?? null;
            if ($valorAnterior === $valorActual) {
                continue;
            }
            if ($permisos && str_contains((string) $clave, '.')) {
                $cambios[] = [
                    CatalogoPermisos::presentacion($clave)['titulo'],
                    self::regla($valorAnterior),
                    self::regla($valorActual),
                ];
            } elseif (isset($opciones[$clave]) || (isset($etiquetas[$clave]) && (is_array($valorAnterior) || is_array($valorActual)))) {
                $cambios[] = [$opciones[$clave] ?? $etiquetas[$clave], '—', 'Configuración actualizada'];
            } elseif (isset($etiquetas[$clave])) {
                $etiqueta = $clave === 'direccion' && $accion === 'presentacion' ? 'Sentido del orden' : $etiquetas[$clave];
                $cambios[] = [$etiqueta, self::valor($valorAnterior, $clave), self::valor($valorActual, $clave)];
            }
        }

        return $cambios;
    }

    private static function regla(mixed $valor): string
    {
        return $valor === null ? 'Heredar' : ($valor ? 'Permitir' : 'Denegar');
    }

    private static function valor(mixed $valor, string $clave): string
    {
        if ($valor === null || $valor === '') {
            return '—';
        }
        if ($clave === 'direccion' && in_array($valor, ['asc', 'desc'], true)) {
            return $valor === 'asc' ? 'Ascendente' : 'Descendente';
        }
        if (in_array($clave, ['activo', 'obligatorio', 'formulario', 'tabla', 'filtro', 'buscar', 'exportacion', 'finalizado'], true)) {
            return $valor ? 'Sí' : 'No';
        }

        return is_scalar($valor) ? (string) $valor : '—';
    }
}
