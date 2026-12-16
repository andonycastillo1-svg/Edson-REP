# Edson-REP · Guía de estabilización y actualización

## Antes de habilitar la captura

1. En **Usuarios**, revisa las relaciones regionales del coordinador principal y de los adicionales. La cuenta y el rol de coordinación deben estar activos. Para recibir inspecciones automáticamente se necesitan los permisos de consultar consolidados, revisar y aprobar.
2. En **Catálogos operativos → Coordinación por región y proceso**, abre la región. Elige el responsable para cada excepción y pulsa **Guardar responsable**. Para retirar una excepción elige **Usar principal de la región**. La configuración requiere los permisos existentes de catálogos y regiones.
3. Comprueba cada combinación que se utilice. Si falta una regla se utiliza el principal. Una excepción que perdió su autorización bloquea la captura hasta que Administración corrija la regla. Así se evita remitir la solicitud a otra persona sin revisión.
4. El supervisor sigue escogiendo el proceso. El servidor resuelve el destinatario y guarda su identidad en la inspección. El cambio de una regla rige para capturas posteriores. La auditoría registra operador, combinación, responsable anterior y nuevo.
5. Los cortes respetan al responsable registrado mientras sea válido. Para registros antiguos sin un responsable vigente se conserva la resolución regional del corte. Revisa la vista previa. Las personas de una misma región pueden generar consolidados distintos. Una reasignación explícita del consolidado conserva la captura original y sus eventos.

La coordinación directa y los cortes siguen disponibles según la configuración existente. La aprobación exige el responsable autorizado o una delegación vigente con los permisos y regiones correspondientes. El bloqueo, el estado y la versión de la revisión impiden confirmar dos veces la misma aprobación.

## Cómo leer el seguimiento

**Necesidades de compra** abre los aprobados que requieren planificación, compra o conciliación. Usa **Todas las etapas** para consultar los cubiertos y entregados. En **Compras cerradas** se conserva el historial. La búsqueda se ejecuta antes de paginar. El resumen y la descarga de necesidades corresponden a la página o selección explícita. Para combinar páginas, pulsa **Actualizar resumen** antes de pasar a otra.

| Etapa operativa | Interpretación y acción |
| --- | --- |
| Pendiente de planificación | Falta decidir cómo cubrir una línea o el plan deja unidades sin cubrir. Revisa el saldo y guarda el plan. |
| Cubierto por inventario | El plan cubre la necesidad con existencias y todavía faltan asignaciones. Verifica la disponibilidad física al retirar. |
| Pendiente de compra | Falta pedir parte de la compra decidida o completar una compra parcial. Consulta la distribución antes de registrar otra factura. |
| Comprado pendiente de recepción | El pedido cubre la compra y el proveedor aún debe unidades. Registra únicamente las que lleguen. |
| Recibido pendiente de asignación | Hay unidades recibidas y faltan salidas vinculadas. Prepara las asignaciones. |
| Pendiente de despacho | Las asignaciones regionales todavía requieren envío. |
| Pendiente de entrega | Falta la recepción del colaborador. En un envío regional revisa también tránsito, faltantes o daños. |
| Entregado | Se confirmó la recepción de las unidades aprobadas. Las hojas firmadas tienen sus propios controles. |
| Cerrado | La compra figura cerrada y se completó la entrega, o se conserva el cierre histórico sin evidencia suficiente para inferir otro avance. |

Si hay varias líneas, se muestra la primera tarea por resolver en el recorrido. El detalle separa cantidades aprobadas, pedidas, recibidas, asignadas y entregadas. Los vínculos históricos sin distribución confirmada requieren **conciliación**. Un aprobado sin cantidades positivas se identifica por separado. La etapa se calcula en la consulta y conserva el estado administrativo original. Cerrar compras por sí solo no acredita entregas.

**Ejemplo.** Se aprueban tres botas. Se piden dos y antes de que lleguen se entrega una de bodega vinculada al requerimiento. Al recibir la primera del proveedor ya no hace falta comprar y queda una por recibir. Tras la segunda recepción quedan dos unidades para asignar. Consultar el avance no mueve existencias.

- Solo cuentan las distribuciones por línea. Una recepción compartida cubre primero las líneas de requerimiento de menor identificador de esa factura. El historial muestra el tramo correspondiente y el indicador de atrasos cuenta cada detalle pendiente una vez.
- La cobertura por salidas previas se guarda al distribuir nuevas compras y se comprueba antes de cada ingreso posterior. Es acumulada y se toma su máximo. Una devolución posterior conserva el hecho de que la necesidad ya se atendió.
- El saldo actual sirve para sugerir. El plan conserva lo decidido y no reserva existencias. Al guardar se vuelve a comprobar la cobertura de otros planes del mismo producto. Las salidas exigen saldo físico en la bodega autorizada.
- Una asignación independiente sin vínculo, una factura pendiente de conciliación o una compra sin constancia de ingreso no justifican una entrega. No se reconstruyen secuencias históricas dudosas.

## Expedientes, hojas y Excel

Al entregar se conserva el costo del lote o la unidad y su duración original. Cuando el origen carece de precio se conserva la compatibilidad con el costo declarado para una sola línea. Para una unidad nueva sin duración registrada se utiliza la configuración disponible al asignarla. Un usado conserva el tiempo restante acreditado. El inicio de uso sigue la recepción confirmada y los meses operativos equivalen a 30 días.

| Evidencia disponible | Tratamiento |
| --- | --- |
| Costo positivo guardado en la asignación | Se conserva aunque cambie el precio de compra. |
| Costo ausente o cero sin respaldo en la asignación | Se consulta el lote vinculado o el período y su unidad del mismo producto. Se admite un cero acreditado en origen. |
| Solo existe un precio coincidente en compras históricas hasta la fecha de la asignación | La ficha puede mostrarlo como referencia sin cargo. Se consideran ingresos acreditados y el formato anterior de compras sin contador de recepción. Se excluye de totales y cálculos económicos. |
| Sin evidencia suficiente o varios precios posibles | Se indica **Por conciliar**. El resumen identifica las unidades por valorar. Revisar el documento original con Bodega y RR. HH. antes de resolver la incidencia. |
| Solo existe la configuración actual de vida útil | Se identifica como catálogo actual. El dato informativo no inicia un nuevo período de uso ni acredita depreciación retroactiva. |

El cálculo económico conserva la política registrada en cada evento. Los datos incompletos o incompatibles dejan el cálculo pendiente de revisión. El vencimiento por sí solo no genera un cobro. No se reescriben asignaciones, incidencias ni documentos históricos en la actualización.

## Actualización controlada en HostGator

1. Verificar en una copia de pruebas la misma versión de PHP y extensiones que usa el sitio, MariaDB con InnoDB, límites de memoria, tiempo de ejecución y campos por formulario. Revisar los permisos para crear una tabla, claves externas y agregar una columna. Respaldar base, documentos privados y versión de aplicación, y comprobar la restauración en un entorno aislado.
2. Revisar `php artisan migrate:status` desde la raíz de Laravel. Sobre la base de este cambio solo corresponden las dos migraciones indicadas abajo. Si hay otras pendientes, analizar su impacto antes de avanzar.
3. Preparar los recursos con `npm ci` y `npm run build` en el entorno de compilación. Publicar en la ventana autorizada el código y `public/build` coherentes, conservando la configuración, clave y almacenamiento del sitio. No se agregaron paquetes, tareas programadas ni variables obligatorias.
4. Durante la ventana de mantenimiento, con las escrituras pausadas y el PHP de consola correcto, aplicar `php artisan migrate --force` y verificar el estado de las migraciones. Regenerar las cachés de configuración, rutas y vistas que utilice el sitio. Comprobar que los procesos persistentes usen la nueva versión.
5. Revisar las reglas de responsables. Probar con datos ficticios en pruebas los dos procesos de una región, una recepción parcial, el despacho, la entrega, el expediente, los filtros y el Excel. En producción limitar la verificación a consultas autorizadas. El comando de diagnóstico `php artisan inventario:contrastar-saldos` corresponde al seguimiento por unidad. Para lotes usar `php artisan inventario:contrastar-saldos --lotes`. Investigar discrepancias sin ajustes automáticos.
6. Vigilar latencia de indicadores y búsquedas, bloqueos y rechazos por permisos. Las entradas manuales requieren el identificador único que incluye el formulario actualizado. Recargar formularios abiertos antes del cambio y revisar cualquier cliente externo que envíe esas entradas.

### Cambios de esquema

- `2026_12_09_000001_create_region_proceso_coordinador.php` crea la regla única por región y proceso con claves a los catálogos y al usuario. Se inicia sin excepciones.
- `2026_12_09_000002_snapshot_coverage_before_purchase.php` agrega `stock_previo` opcional a `compra_detalle_consolidado`. Sin esta evidencia, una recepción posterior podría volver a abrir una cantidad ya atendida. Los registros previos quedan sin valor inicial.

Ambas migraciones son aditivas. Si hay que volver a la aplicación anterior, detener escrituras y recuperar la versión previa con sus recursos y cachés, conservando el esquema ampliado. La versión anterior no interpreta las nuevas reglas. Mantener la captura y planificación en pausa hasta comprobar su ejecución segura. Las migraciones bloquean la reversión automática del esquema para conservar las relaciones y cantidades registradas.

### Verificación reproducible

Ejecutar PHPUnit con `APP_ENV=testing`, clave efímera, SQLite en memoria y sin URL de base externa. En una base MariaDB local independiente y vacía de nombre `edson_*_qa`, aplicar las migraciones y ejecutar los cuatro programas PHP de `tests/Integration`. Los escenarios de cortes históricos usan coordinación directa y evidencia por costo desactivadas en esa prueba. Repetir `entregas_mysql.php` con seguimiento por unidad. PHPUnit también cubre la coordinación directa. No ejecutar estas pruebas contra producción.

La validación local no certifica el volumen, el plan de hosting ni los permisos efectivos del servidor contratado. Los precios sin respaldo, las facturas sin desglose y los casos anteriores sin vínculo requieren comprobación documental.
