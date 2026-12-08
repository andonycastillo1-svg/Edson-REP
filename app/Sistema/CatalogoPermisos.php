<?php

namespace App\Sistema;

class CatalogoPermisos
{
    public const AMBITOS = [1 => 'Administrador', 2 => 'Operador', 3 => 'Supervisor', 4 => 'Recursos Humanos', 5 => 'Coordinador'];

    public const INVENTARIO_OPERATIVO = [
        'compras.consultar' => 'Consultar facturas de la bodega central',
        'compras.crear' => 'Registrar compras e ingresar existencias en central',
        'compras.archivos' => 'Abrir facturas y respaldos',
        'compras.datos_exportar' => 'Exportar facturas de central',
        'compras.vincular' => 'Distribuir una compra entre requerimientos aprobados',
        'compras.conciliar' => 'Conciliar la distribución de facturas anteriores',
        'compras.recibir' => 'Ingresar a central las unidades recibidas de una factura',
        'compras.programar' => 'Reprogramar la fecha de recepción del proveedor',
        'despachos.consultar' => 'Consultar despachos regionales autorizados',
        'despachos.crear' => 'Preparar y enviar despachos desde central',
        'despachos.recibir' => 'Verificar la recepción física del despacho',
        'asignaciones.gestionar_entrega' => 'Identificar al responsable de una entrega',
        'asignaciones.consultar' => 'Consultar custodias y entregas autorizadas',
        'asignaciones.crear' => 'Entregar productos a colaboradores autorizados',
        'asignaciones.vincular' => 'Vincular la entrega con un requerimiento aprobado',
        'asignaciones.confirmar_recepcion' => 'Confirmar la recepción de una entrega',
        'asignaciones.devolver' => 'Registrar devoluciones de artículos y resolver reemplazos',
        'asignaciones.entregar_nuevo' => 'Entregar existencias nuevas por excepción',
        'asignaciones.evidencias' => 'Adjuntar documentos de entrega y devolución',
        'asignaciones.archivos' => 'Ver los respaldos de entregas y devoluciones',
        'asignaciones.exportar' => 'Descargar hojas de entrega o devolución',
        'asignaciones.datos_exportar' => 'Exportar listados de entregas y devoluciones',
        'traslados.crear' => 'Solicitar un traslado desde una bodega autorizada',
        'traslados.consultar' => 'Consultar solicitudes de traslado relacionadas',
        'traslados.aprobar' => 'Recibir y aprobar traslados en la bodega de destino',
        'traslados.rechazar' => 'Rechazar traslados en la bodega de destino',
        'traslados.archivos' => 'Abrir archivos de solicitudes de traslado',
        'traslados.exportar' => 'Descargar la hoja de un traslado',
        'traslados.datos_exportar' => 'Exportar el listado de traslados',
        'flujo.importar' => 'Importar entregas por Excel desde central',
    ];

    public static function permisoRutaInventario(string $ruta): ?string
    {
        [$prefijo, $accion] = array_pad(explode('.', $ruta, 2), 2, '');
        if (!in_array($prefijo, ['admin', 'operador', 'supervisor'], true)
            || !str_starts_with($accion, 'compras.') && !str_starts_with($accion, 'asignaciones.') && !str_starts_with($accion, 'operaciones.traslados.')) {
            return null;
        }
        $ambito = ['admin' => 1, 'operador' => 2, 'supervisor' => 3][$prefijo];
        $permiso = self::rutas($ambito)[$ruta] ?? null;

        return isset(self::INVENTARIO_OPERATIVO[$permiso]) ? $permiso : null;
    }

    public const ACCIONES_OPERATIVAS = [
        'inventario_general.consultar' => ['Consultar inventario general', null],
        'inventario_general.exportar' => ['Exportar inventario general', null],
        'bajas.registrar' => ['Registrar recepción provisional', null],
        'bajas.consultar' => ['Consultar recepciones por baja', null],
        'bajas.verificar' => ['Verificar y confirmar devoluciones por baja', null],
        'bajas.expediente_consultar' => ['Consultar expedientes de baja verificados', null],
        'bajas.expediente_exportar' => ['Exportar expedientes de baja', null],
        'bajas.gestionar' => ['Gestionar incidencias de baja', null],
        'asignaciones.documentacion_regional' => ['Consultar y documentar entregas de central en regiones autorizadas', null],
        'bodegas.consultar' => ['Consultar existencias', null],
        'bodegas.exportar' => ['Exportar existencias', null],
        'inventario.movimientos' => ['Consultar movimientos de bodega', null],
        'flujo.inspecciones' => ['Consultar inspecciones', null],
        'flujo.seguimiento' => ['Consultar el seguimiento de solicitudes autorizadas', null],
        'flujo.indicadores' => ['Consultar indicadores de solicitudes autorizadas', null],
        'flujo.fotografias' => ['Consultar fotografías de requerimientos autorizados', 'flujo.inspecciones'],
        'flujo.evidencia_excepcion' => ['Autorizar aprobación con costo sin acreditar', null],
        'flujo.capturar' => ['Registrar inspecciones', null],
        'flujo.exportar_inspecciones' => ['Exportar inspecciones', 'flujo.inspecciones'],
        'flujo.cortes' => ['Preparar cortes', 'flujo.consolidar'],
        'flujo.crear_consolidados' => ['Crear consolidados', 'flujo.consolidar'],
        'flujo.enviar_consolidados' => ['Enviar y retirar consolidados', 'flujo.consolidar'],
        'flujo.consolidados' => ['Consultar consolidados', null],
        'flujo.exportar_consolidados' => ['Exportar consolidados', 'flujo.consolidados'],
        'flujo.revisar' => ['Revisar consolidados', null],
        'flujo.ajustar' => ['Modificar requerimientos', 'flujo.revisar'],
        'flujo.agregar_colaboradores' => ['Agregar colaboradores omitidos', 'flujo.revisar'],
        'flujo.aprobar' => ['Aprobar o devolver consolidados', 'flujo.revisar'],
        'flujo.compras' => ['Consultar necesidades de compra', null],
        'flujo.plan_compras' => ['Guardar planes de compra', 'flujo.compras'],
        'flujo.exportar_compras' => ['Exportar necesidades de compra', 'flujo.compras'],
        'flujo.constancias' => ['Administrar constancias de compra', 'flujo.compras'],
        'flujo.cerrar_compras' => ['Cerrar compras de un consolidado', 'flujo.consolidar'],
        'flujo.importar' => ['Importar asignaciones', null],
    ];

    public const ACCIONES_RESTRINGIDAS = [
        'compras.conciliar' => ['Conciliar facturas históricas', 'compras.crear'],
        'compras.recibir' => ['Registrar recepciones de proveedor', null],
        'compras.programar' => ['Gestionar fechas pendientes del proveedor', null],
        'asignaciones.gestionar_entrega' => ['Cambiar el responsable de entrega', null],
        'compras.vincular' => ['Vincular compras con requerimientos aprobados', 'flujo.compras'],
        'asignaciones.vincular' => ['Vincular entrega con requerimiento aprobado', 'flujo.compras'],
        'asignaciones.confirmar_recepcion' => ['Confirmar recepción de entregas', 'asignaciones.crear'],
        'traslados.rechazar' => ['Rechazar solicitudes de traslado', 'traslados.aprobar'],
        'alertas.regularizar' => ['Regularizar incidencias de RR. HH.', 'alertas.modificar'],
        'alertas.cerrar' => ['Finalizar incidencias de RR. HH.', 'alertas.modificar'],
        'flujo.configurar_regiones' => ['Configurar regiones', 'flujo.configurar'],
        'usuarios.relaciones' => ['Configurar relaciones operativas', 'usuarios.modificar'],
    ];

    public const CONFIGURACION = [
        'sistema.campos' => 'Administrar campos personalizados',
        'sistema.presentacion' => 'Administrar formularios y tablas',
        'sistema.parametros' => 'Administrar parámetros generales',
        'sistema.notificaciones' => 'Administrar notificaciones',
        'sistema.auditoria' => 'Consultar la bitácora operativa',
    ];

    public static function presentacion(string $permiso): array
    {
        [$modulo, $accion] = explode('.', $permiso, 2);
        $grupo = Modulos::DEFINICIONES[$modulo][0] ?? match ($modulo) {
            'panel' => 'Panel principal',
            'bajas' => 'Devoluciones por baja de personal',
            'inventario_general' => 'Inventario general',
            'flujo' => 'Requerimientos y compras',
            'alertas' => 'Incidencias para revisión de RR. HH.',
            'despachos' => 'Despachos regionales',
            'sistema' => 'Configuración del sistema',
            default => 'Otros permisos',
        };
        $recurso = mb_strtolower($grupo);
        [$titulo, $descripcion] = match ($permiso) {
            'flujo.inspecciones' => ['Consultar inspecciones', 'Consultar requerimientos dentro del ámbito asignado.'],
            'flujo.capturar' => ['Registrar inspecciones', 'Enviar requerimientos para colaboradores inspeccionados.'],
            'flujo.consolidados' => ['Consultar consolidados', 'Ver consolidados y solicitudes relacionadas.'],
            'flujo.consolidar' => ['Consolidar requerimientos', 'Preparar y enviar requerimientos de bodega central.'],
            'flujo.revisar' => ['Revisar y aprobar consolidados', 'Ajustar y aprobar los consolidados del equipo.'],
            'flujo.reabrir' => ['Reabrir aprobaciones', 'Reabrir un consolidado sin constancia ni compras vinculadas.'],
            'flujo.compras' => ['Preparar necesidades de compra', 'Consultar faltantes, seguimiento de facturas y guardar planes de compra.'],
            'flujo.importar' => ['Importar asignaciones', 'Validar y registrar entregas desde un Excel de bodega central.'],
            'flujo.configurar' => ['Administrar catálogos operativos', 'Configurar regiones, artículos de inspección y motivos de asignación.'],
            'panel.consultar' => ['Abrir el panel principal', 'Ver los accesos disponibles para el ámbito.'],
            'inventario.entrada' => ['Registrar entradas de inventario', 'Agregar existencias mediante una entrada manual.'],
            'usuarios.crear' => ['Crear cuentas de usuarios', 'Dar de alta cuentas dentro del ámbito autorizado.'],
            'usuarios.desactivar' => ['Desactivar cuentas de usuarios', 'Suspender el inicio de sesión de una cuenta.'],
            'inventario_general.consultar' => ['Consultar inventario general', 'Ver las existencias nuevas y usadas de todas las bodegas en el catálogo de solo lectura.'],
            'inventario_general.exportar' => ['Exportar inventario general', 'Descargar el inventario general con los filtros aplicados. Requiere también consulta.'],
            'bajas.registrar' => ['Registrar recepción provisional', 'Clasificar la custodia de colaboradores de tus regiones y seleccionar una bodega autorizada.'],
            'bajas.consultar' => ['Consultar recepciones por baja', 'Ver las recepciones de tus regiones y bodegas relacionadas.'],
            'bajas.verificar' => ['Verificar y confirmar devoluciones por baja', 'Confirmar físicamente la devolución en la bodega autorizada para operar.'],
            'bajas.expediente_consultar' => ['Consultar expedientes de baja verificados', 'Ver el expediente, sus incidencias y referencias de las regiones asignadas.'],
            'bajas.expediente_exportar' => ['Exportar expedientes de baja', 'Descargar el Excel o PDF. Requiere consulta del expediente.'],
            'bajas.gestionar' => ['Gestionar incidencias de baja', 'Registrar notas y finalizar la evaluación. Requiere consulta del expediente.'],
            'asignaciones.crear' => ['Asignar inventario', 'Entregar equipo a colaboradores y registrar la asignación.'],
            'asignaciones.entregar_nuevo' => ['Entregar inventario nuevo por excepción', 'Autorizar una salida de inventario nuevo y registrar el motivo.'],
            'asignaciones.devolver' => ['Registrar devoluciones', 'Resolver toda la custodia de un colaborador o verificar el artículo anterior durante un reemplazo autorizado.'],
            'traslados.aprobar' => ['Resolver solicitudes de traslado', 'Aprobar o rechazar traslados de la bodega correspondiente.'],
            'alertas.modificar' => ['Gestionar incidencias de RR. HH.', 'Registrar notas de seguimiento y finalizar incidencias.'],
            'vehiculos.asignar' => ['Asignar y desasignar vehículos', 'Registrar la entrega y el retorno de unidades.'],
            'refacciones.crear' => ['Asignar refacciones', 'Registrar refacciones entregadas a un vehículo.'],
            'refacciones.cerrar' => ['Cerrar asignaciones de refacciones', 'Registrar el cierre o la devolución de refacciones.'],
            'sistema.campos' => [self::CONFIGURACION[$permiso], 'Definir campos, opciones y visibilidad por módulo.'],
            'sistema.presentacion' => [self::CONFIGURACION[$permiso], 'Configurar globalmente las columnas y los campos editables.'],
            'sistema.parametros' => [self::CONFIGURACION[$permiso], 'Editar identidad, bodega principal y parámetros de sesión según la autorización.'],
            'sistema.notificaciones' => [self::CONFIGURACION[$permiso], 'Configurar avisos y sus destinatarios.'],
            'sistema.auditoria' => [self::CONFIGURACION[$permiso], 'Revisar el historial de cambios y eventos autorizados.'],
            default => match ($accion) {
                'consultar' => ["Consultar $recurso", 'Ver listados y registros autorizados.'],
                'crear' => ["Registrar $recurso", 'Guardar registros nuevos en el módulo.'],
                'modificar' => ["Editar $recurso", 'Actualizar los registros existentes.'],
                'eliminar' => ["Eliminar registros de $recurso", 'Realizar las bajas que admite el módulo.'],
                'exportar' => ["Exportar documentos de $recurso", 'Descargar los reportes o comprobantes propios del módulo.'],
                'archivos' => ["Ver documentos de $recurso", 'Abrir archivos y comprobantes adjuntos.'],
                'evidencias' => ["Adjuntar evidencias de $recurso", 'Cargar el documento firmado de la operación.'],
                'campos_editar' => ["Editar campos de $recurso", 'Actualizar campos personalizados autorizados desde el módulo operativo.'],
                'datos_exportar' => ["Exportar datos de $recurso", 'Descargar el listado de datos y los campos habilitados para exportación.'],
                'datos_archivos' => ["Ver archivos personalizados de $recurso", 'Descargar archivos de campos personalizados en la ficha de datos.'],
                default => ["Administrar $recurso", 'Usar la operación autorizada de este módulo.'],
            },
        };

        if (isset((self::ACCIONES_OPERATIVAS + self::ACCIONES_RESTRINGIDAS)[$permiso])) {
            $titulo = (self::ACCIONES_OPERATIVAS + self::ACCIONES_RESTRINGIDAS)[$permiso][0];
        }
        if ($permiso === 'asignaciones.documentacion_regional') {
            $descripcion = 'Amplía la consulta, descarga y carga de evidencias a entregas de central en las regiones activas de la cuenta. Requiere el permiso de cada acción documental.';
        }
        if ($modulo === 'flujo') {
            $grupo = match ($permiso) {
                'flujo.inspecciones', 'flujo.capturar', 'flujo.exportar_inspecciones' => 'Inspecciones',
                'flujo.compras', 'flujo.plan_compras', 'flujo.exportar_compras', 'flujo.constancias', 'flujo.cerrar_compras' => 'Compras',
                'flujo.importar' => 'Asignaciones',
                'flujo.configurar', 'flujo.configurar_regiones' => 'Catálogos operativos',
                default => 'Cortes y consolidados',
            };
        }
        if ($modulo === 'alertas') {
            $grupo = 'Recursos Humanos';
        }
        if (isset(self::INVENTARIO_OPERATIVO[$permiso])) {
            $titulo = self::INVENTARIO_OPERATIVO[$permiso];
            $descripcion = match ($modulo) {
                'compras' => 'Requiere una relación de operación con la bodega central.',
                'asignaciones' => 'Se aplica a las bodegas y colaboradores del ámbito autorizado.',
                'traslados' => 'La solicitud exige acceso al origen. La decisión corresponde a la bodega receptora.',
                default => 'Requiere autorización para asignar inventario desde central y cubrir todas las regiones del archivo.',
            };
        }
        $categoria = match (true) {
            $modulo === 'sistema' => 'Administración',
            str_contains($accion, 'consultar'), in_array($accion, ['inspecciones', 'consolidados', 'seguimiento', 'indicadores'], true) => 'Consulta',
            str_contains($accion, 'exportar') => 'Exportación',
            in_array($accion, ['archivos', 'evidencias', 'datos_archivos', 'documentacion_regional', 'fotografias', 'constancias'], true) => 'Documentación',
            in_array($accion, ['crear', 'capturar', 'registrar', 'entrada', 'importar', 'asignar', 'crear_consolidados'], true) => 'Creación',
            in_array($accion, ['aprobar', 'rechazar', 'reabrir', 'cerrar_compras', 'verificar', 'confirmar_recepcion', 'revisar'], true) => 'Aprobación',
            in_array($accion, ['modificar', 'ajustar', 'agregar_colaboradores', 'gestionar_entrega', 'programar', 'campos_editar'], true) => 'Modificación',
            default => 'Administración',
        };
        $sugerible = !in_array($modulo, ['sistema', 'usuarios'], true) && $categoria !== 'Administración'
            && !isset(self::ACCIONES_RESTRINGIDAS[$permiso]) && !in_array($permiso, ['traslados.aprobar', 'alertas.modificar'], true);

        return compact('grupo', 'categoria', 'titulo', 'descripcion', 'sugerible');
    }

    public static function rutas(int $ambito): array
    {
        $crud = [
            'index' => 'consultar', 'show' => 'consultar', 'create' => 'crear', 'store' => 'crear',
            'edit' => 'modificar', 'update' => 'modificar', 'destroy' => 'eliminar',
        ];
        $asignaciones = [
            'index' => 'consultar', 'create' => 'crear', 'store' => 'crear', 'contexto' => 'crear', 'participantes' => 'crear',
            'productos_disponibles' => 'crear',
            'pdf' => 'exportar', 'hoja_devolucion' => 'exportar', 'upload_pdf_firmado' => 'evidencias',
            'upload_pdf_devolucion_firmado' => 'evidencias', 'ver_pdf_firmado' => 'archivos',
            'entrega' => 'consultar', 'responsable_entrega' => 'gestionar_entrega', 'documento_entrega' => 'evidencias', 'confirmar_recepcion' => 'confirmar_recepcion',
            'incidencia' => 'consultar', 'documento_incidencia' => 'evidencias', 'archivo_incidencia' => 'archivos',
            'historial' => 'consultar', 'colaborador' => 'consultar', 'articulo' => 'consultar',
            'devolver' => 'devolver', 'devolver_lote' => 'devolver', 'devolver_todo_colaborador' => 'devolver',
        ];
        $traslados = array_intersect_key($crud, array_flip(['index', 'show', 'create', 'store'])) + [
            'aprobar' => 'aprobar', 'rechazar' => 'rechazar', 'archivo' => 'archivos', 'hoja' => 'exportar',
        ];
        $compras = array_intersect_key($crud, array_flip(['index', 'show', 'create', 'store'])) + ['archivo' => 'archivos', 'conciliar' => 'conciliar', 'recibir' => 'recibir', 'programar' => 'programar', 'facturar' => 'crear'];
        $colaboradores = array_diff_key($crud, array_flip(['show', 'destroy'])) + [
            'detalle' => 'consultar', 'expediente' => 'consultar', 'estado' => 'modificar', 'ficha_tecnica' => 'exportar', 'fichas_tecnicas_masivas' => 'exportar',
        ];
        $usuarios = array_replace(array_diff_key($crud, ['show' => true]), ['destroy' => 'desactivar', 'regiones' => 'relaciones', 'regiones.update' => 'relaciones']);

        $definiciones = match ($ambito) {
            1 => [
                'usuarios' => ['usuarios', $usuarios],
                'colaboradores' => ['colaboradores', $colaboradores],
                'bodegas' => ['bodegas', $crud + ['inventario.export' => 'exportar']],
                'compras' => ['compras', $compras],
                'asignaciones' => ['asignaciones', $asignaciones],
                'operaciones.traslados' => ['traslados', $traslados],
                'vehiculos' => ['vehiculos', $crud],
                'vehiculos.asignaciones' => ['vehiculos', [
                    'index' => 'consultar', 'create' => 'asignar', 'store' => 'asignar', 'desasignar' => 'asignar',
                    'pdf_asignacion' => 'exportar', 'pdf_desasignacion' => 'exportar',
                    'subir_pdf_firmado' => 'evidencias', 'ver_pdf_firmado' => 'archivos',
                ]],
                'vehiculos.productos' => ['refacciones', [
                    'index' => 'consultar', 'store' => 'crear', 'cerrar' => 'cerrar', 'ver_pdf_firmado' => 'archivos',
                    'pdf_asignacion' => 'exportar', 'pdf_devolucion' => 'exportar', 'subir_pdf_firmado' => 'evidencias',
                ]],
            ],
            2 => [
                'bodegas' => ['bodegas', ['index' => 'consultar', 'show' => 'consultar', 'inventario.export' => 'exportar']],
                'compras' => ['compras', $compras],
                'asignaciones' => ['asignaciones', $asignaciones],
                'operaciones.traslados' => ['traslados', $traslados],
            ],
            3 => ['asignaciones' => ['asignaciones', array_intersect_key($asignaciones, array_flip([
                'index', 'historial', 'colaborador', 'articulo', 'ver_pdf_firmado', 'pdf', 'upload_pdf_firmado', 'entrega', 'documento_entrega', 'responsable_entrega',
                'incidencia', 'documento_incidencia', 'archivo_incidencia',
            ]))]],
            4 => [
                'usuarios' => ['usuarios', $usuarios],
                'colaboradores' => ['colaboradores', $colaboradores],
                'alertas' => ['alertas', [
                    'index' => 'consultar', 'show' => 'consultar', 'evidencia' => 'consultar',
                    'documento' => 'consultar', 'documento_refaccion' => 'consultar',
                    'export' => 'exportar', 'actuacion' => 'modificar', 'regularizacion' => 'regularizar', 'finalizar' => 'cerrar',
                ]],
            ],
            default => [],
        };

        $prefijo = self::prefijo($ambito);
        if ($prefijo === null) {
            return [];
        }

        $rutas = [$prefijo.'.dashboard' => 'panel.consultar'];
        foreach ($definiciones as $grupo => [$modulo, $acciones]) {
            foreach ($acciones as $ruta => $accion) {
                $rutas[$prefijo.'.'.$grupo.'.'.$ruta] = $modulo.'.'.$accion;
            }
        }

        return $rutas + match ($ambito) {
            1 => ['admin.bodegas.entrada' => 'inventario.entrada', 'admin.bodegas.entrada.store' => 'inventario.entrada'],
            3 => ['coordinador.dashboard' => 'panel.consultar'],
            default => [],
        };
    }

    public static function prefijo(int $ambito): ?string
    {
        return [1 => 'admin', 2 => 'operador', 3 => 'supervisor', 4 => 'rrhh', 5 => 'coordinacion'][$ambito] ?? null;
    }

    public static function flujoPara(int $ambito): array
    {
        return match ($ambito) {
            1 => ['flujo.inspecciones', 'flujo.consolidados', 'flujo.consolidar', 'flujo.reabrir', 'flujo.compras', 'flujo.importar', 'flujo.configurar'],
            2 => ['flujo.inspecciones', 'flujo.consolidados', 'flujo.consolidar', 'flujo.compras', 'flujo.importar'],
            3 => ['flujo.inspecciones', 'flujo.capturar'],
            5 => ['flujo.inspecciones', 'flujo.consolidados', 'flujo.revisar'],
            default => [],
        };
    }

    public static function disponibles(int $ambito): array
    {
        if (!isset(self::AMBITOS[$ambito])) {
            return [];
        }

        $base = array_values(array_unique(self::rutas($ambito)));
        $extras = [...array_keys(self::CONFIGURACION), ...self::flujoPara($ambito), ...array_keys(self::ACCIONES_OPERATIVAS), ...array_keys(self::INVENTARIO_OPERATIVO)];
        foreach (self::ACCIONES_RESTRINGIDAS as $accion => [, $anterior]) {
            if (in_array($anterior, [...$base, ...self::flujoPara($ambito)], true)) {
                $extras[] = $accion;
            }
        }
        if (in_array('asignaciones.crear', $base, true)) {
            $extras[] = 'asignaciones.entregar_nuevo';
        }
        foreach (array_keys(Modulos::DEFINICIONES) as $modulo) {
            if (in_array(Modulos::permisoLectura($modulo), $base, true)) {
                $extras[] = $modulo.'.campos_editar';
                $extras[] = $modulo.'.datos_exportar';
                $extras[] = $modulo.'.datos_archivos';
            }
        }
        $permisos = array_values(array_unique([...$base, ...$extras]));
        sort($permisos);

        return $permisos;
    }

    public static function permisoAnterior(string $permiso, int $ambito): ?string
    {
        if (isset(self::INVENTARIO_OPERATIVO[$permiso]) && !in_array($ambito, [1, 2], true)) {
            return null;
        }

        return (self::ACCIONES_OPERATIVAS + self::ACCIONES_RESTRINGIDAS)[$permiso][1] ?? null;
    }
}
