# Inventario general y devoluciones por baja

## Configurar a Ricardo como único creador de traslados

1. En **Configuración del sistema → Cuentas y permisos**, identifica la cuenta activa de Ricardo mediante su correo o identificador verificado.
2. Revisa **Roles** y marca **Denegar** en `traslados.crear` para los roles administrativos, operativos o personalizados que lo concedan. Esta regla sustituye el acceso operativo heredado, incluido el de los almacenistas.
3. Revisa las reglas individuales **Permitir** existentes para `traslados.crear`. Retira ese permiso de las demás cuentas y revisa las delegaciones activas o futuras que contengan la acción. Revoca las delegaciones incompatibles con el alcance acordado.
4. En la cuenta de Ricardo, selecciona **Permitir** para `traslados.crear`. Confirma su bodega de origen y las relaciones operativas de destino que correspondan. Mantén `traslados.consultar`, `traslados.aprobar`, `traslados.rechazar` y `traslados.exportar` según las responsabilidades de cada cuenta.
5. Verifica con una cuenta de bodega receptora que pueda decidir solicitudes dirigidas a su bodega. El sistema comprueba su alcance y exige una persona distinta de quien solicitó el traslado. Registra las identidades de creación y decisión.

Para autorizar a una persona adicional, concede la regla individual. Para autorizar a todos los almacenistas, actualiza el rol y revisa las denegaciones individuales, que tienen prioridad. Esta configuración se aplica desde la interfaz con una cuenta de superadministración. La migración se limita al esquema de bajas.

## Nuevos permisos

| Permiso | Alcance |
| --- | --- |
| `inventario_general.consultar` | Consulta de existencias en las bodegas relacionadas directamente con la cuenta. |
| `inventario_general.exportar` | Exportación de la consulta con los mismos filtros y alcance. Requiere permiso de consulta. |
| `bajas.registrar` | Captura provisional para colaboradores de regiones activas autorizadas y bodegas relacionadas con quien recibe. Una asignación vigente de supervisor a almacenista también delimita las opciones de destino. |
| `bajas.consultar` | Consulta de recepciones dentro de las regiones y bodegas relacionadas. |
| `bajas.verificar` | Consulta y confirmación desde la bodega de destino autorizada para operar. Aplica también la asignación regional cuando el verificador la tiene configurada. |
| `bajas.expediente_consultar` | Expedientes verificados de las regiones autorizadas. |
| `bajas.expediente_exportar` | Excel y PDF del expediente. Requiere consulta del expediente. |
| `bajas.gestionar` | Notas y cierre de la evaluación. Requiere consulta del expediente. |

Concede los permisos nuevos en **Cuentas y permisos**, con las relaciones de región y bodega correspondientes. Para RR. HH., configura explícitamente las regiones de los expedientes y del aviso de verificación. La consulta de inventario está separada de las acciones operativas. El catálogo actual de bodegas carece de una relación regional directa. El inventario general filtra por bodega y las bajas filtran el acceso con la región del colaborador.

## Flujo operativo

1. **Supervisor.** Desde el expediente o la bandeja de devoluciones, abre **Registrar recepción por baja**. Selecciona la bodega, indica la fecha y clasifica todas las unidades. Puedes adjuntar evidencia y registrar el motivo laboral cuando esté disponible. La solicitud queda pendiente y mantiene la custodia protegida hasta la verificación.
2. **Almacenista.** Filtra las recepciones pendientes de su bodega. Revisa físicamente cada artículo, justifica diferencias y confirma el resumen de movimientos. Las unidades en buen estado ingresan como usadas. Las dañadas quedan fuera del saldo disponible. Los faltantes quedan en el historial con su incidencia y sin entrada de existencias.
3. **Recursos Humanos.** Recibe un aviso al finalizar la verificación si tiene permiso para el expediente de la región. Puede consultar la clasificación inicial y la verificada, revisar incidencias, registrar notas y cerrar la evaluación. El PDF usa la plantilla de devolución y el Excel incluye las hojas Resumen, Productos, Incidencias y Actuaciones.

La referencia usa el costo histórico y la proporción de vida útil restante al verificar. Para daños se toma la política vigente del motivo **Cambio por daño**. Para faltantes se aplica la proporción sin atribuir un motivo como robo. Si faltan datos, la vista y los reportes indican **No calculable** e identifican los datos pendientes. RR. HH. registra su decisión en el seguimiento.

## Actualización

La migración `2026_12_02_000001_create_bajas_personal.php` agrega un expediente, sus líneas y las actuaciones. Las cantidades preliminares, las verificadas y los datos utilizados en la evaluación se guardan por separado. La restricción de una custodia pendiente por colaborador y los bloqueos de la transacción protegen la confirmación ante reintentos. Se despliega primero el esquema aditivo en un ambiente autorizado antes de iniciar las solicitudes. Conserva las nuevas tablas al revertir la aplicación para mantener la trazabilidad.

| Área | Archivos principales |
| --- | --- |
| Permisos y avisos | `CatalogoPermisos.php`, `AccesoBajas.php`, `NotificacionService.php`, `Ajustes.php` |
| Consulta de existencias | `InventarioGeneralController.php`, `InventarioGeneralExport.php`, `inventario-general/index.blade.php` |
| Recepción y verificación | `BajaPersonalController.php`, `DevolucionPorBaja.php`, `ResolverCustodia.php`, `InventarioStockService.php` |
| Expediente y formatos | `BajaPersonalExport.php`, `resources/views/bajas/`, `routes/bajas.php` |
| Pruebas | `tests/Feature/BajasPersonalTest.php` y la suite existente |

## Capturas y ejemplos ficticios

| Pantalla | Evidencia |
| --- | --- |
| Inventario general | [Escritorio](capturas/inventario-bajas/01-inventario-general.jpg) · [Móvil](capturas/inventario-bajas/08-inventario-movil.jpg) |
| Supervisor | [Recepción provisional](capturas/inventario-bajas/02-recepcion-provisional.jpg) |
| Almacenista | [Bandeja de pendientes](capturas/inventario-bajas/03-pendientes.jpg) · [Verificación y movimientos](capturas/inventario-bajas/04-verificacion.jpg) |
| Recursos Humanos | [Devolución completa](capturas/inventario-bajas/05-expediente-completo.jpg) · [Caso con faltantes](capturas/inventario-bajas/06-expediente-con-faltantes.jpg) · [Evaluación económica](capturas/inventario-bajas/07-referencias-rrhh.jpg) |
| Devolución | [Consulta móvil](capturas/inventario-bajas/09-devolucion-movil.jpg) |

- Andrea Campo Demo devolvió el casco en buen estado. El expediente cerró la custodia y agregó una unidad usada en la bodega Norte. [PDF de devolución completa](capturas/inventario-bajas/baja-completa.pdf)
- Luis Ruta Demo devolvió el casco y el almacenista verificó un guante dañado que figuraba como faltante. Los lentes siguieron faltantes. El expediente conserva la referencia proporcional del guante y marca el costo faltante de los lentes. [PDF con faltantes](capturas/inventario-bajas/baja-faltantes.pdf) · [Excel de RR. HH.](capturas/inventario-bajas/excel-rrhh-baja.xlsx)

Las pruebas abarcan la configuración individual de traslados y las decisiones del destino, dos modalidades de inventario, alcance regional, recepción provisional, repetición de confirmación, reversión de una verificación incompleta, incidencias, avisos, exportación y seguimiento. Las capturas se tomaron en Chromium con cuentas y existencias de demostración.
