# Revisión de las 81 migraciones

[Dictamen](README.md) · [Inventario](INVENTARIO.md) · [Instalación](INSTALACION.md) · [Consultas de control](validacion.sql)

## Qué permite afirmar la evidencia

Los 81 nombres de archivo, normalizados como hace Laravel, coinciden en orden con los 81 registros de la tabla `migrations` de la base de prueba. Se observaron 79 en el lote 1 y uno en cada lote 2 y 3. En el registro de **otra instalación de prueba desde cero**, los mismos 81 identificadores aparecen una sola vez con resultado `DONE`. Esto acredita un recorrido local anterior. La tabla de migraciones no guarda huellas del contenido ni demuestra por sí sola que se aplicara cada cambio. Por eso se contrastó también el esquema físico final. No se repitió la instalación en esta fase.

**No hay dos identificadores iguales ni se necesitan datos de ensayo para completar la cadena.** El orden sí importa. M04 tiene extensión doble `.php.php`. Laravel quita las dos ocurrencias al calcular el identificador y la encontró en ambas evidencias. Conservar el nombre y verificar su inclusión en el paquete de despliegue. M21 añade la vida útil, M22 el tipo y M39 lo convierte en categoría. M40 crea los campos del adjunto Excel y M43 contiene una operación vacía. M50 y M51 repiten columnas con comprobaciones. M59 añade `sustituida_por_id` y M60 solo lo agrega si falta. M63 amplía cantidades, M64 permite inspecciones sin coordinador previo y M72 ajusta fechas y factura. Son etapas acumulativas.

## Cambios que requieren atención antes de ejecutar el historial

| Prioridad | Avance de migraciones | Consecuencia y criterio de aceptación |
|---|---|---|
| Crítica en una base poblada | **M48**, líneas 12–35. Agrupa por supervisor y conserva solo la relación de menor `id`. Elimina las restantes antes de exigir unicidad. | El identificador más bajo no acredita a quién corresponde la custodia. En una base nueva la tabla está vacía. No reutilizar esta cadena para limpiar una base existente. Si falta M48 en un destino poblado, comprobar duplicados, detener la actualización y someter cada vínculo a decisión y preservación histórica. Una migración posterior no puede rescatar lo ya retirado. |
| Alta incluso al instalar | **M08 y M50–M53**. La clave única por producto y bodega se crea y después se intenta retirar. M50 captura cualquier `Throwable` al retirar y al crear la nueva clave. M51 solo completa columnas. M52 inspecciona nombres, retira la anterior e intenta crear la triple. M53 vuelve a retirar la antigua si sigue presente. | Con la antigua no coexisten nuevo y usado. Sin la triple se pueden repetir saldos. Un nombre correcto no prueba columnas, orden o unicidad. El índice retirado también puede sostener una FK. Validar los dos vínculos, otros índices que los cubren y una sola clave única `(producto_codigo,bodega_id,stock_tipo)`. QA cumple. **Incluso en vacío puede ejecutarse una retirada de índice.** |
| Alta | **M23, M27, M31, M56 y M72** dependen del tipo de conexión y de datos previos. M31 añade además la FK al producto del traslado si no existe con el nombre esperado y detiene el avance con detalles huérfanos. | Exigir fechas válidas, comprobar el destino real de la FK y el dominio de `tipo`. El nombre de conexión importa incluso cuando ambos controladores apuntan al mismo servidor MariaDB. Ver [compatibilidad](COMPATIBILIDAD.md). |
| Alta en una actualización | **M32, M39, M44, M45 y M54** agrupan registros anteriores, completan categorías o estados, renombran el rol 3 si corresponde y construyen unidades desde saldos. | Verificar valores originales, identidad del rol 3, agrupación y cardinalidad. M54 puede crear tantas filas como unidades en stock. Riesgo de tiempo, espacio y duplicación si se importan unidades nuevamente. Migrar en vacío antes de la carga. |
| Alta si se interrumpe la instalación | **M57, M60, M67, M69** incluyen datos de configuración. M60 calcula el ID del coordinador y asocia artículos por coincidencia de nombre cuando existe un único producto. | Con datos previos el resultado varía. Un DDL confirmado y una inserción fallida pueden dejar tablas sin registrar la migración. Comparar estructura y contenido esperado. No relanzar a ciegas, editar `migrations` ni fabricar valores. |

### Qué significa revertir

El análisis separa `up` de `down`. En el avance se identificaron las retiradas explícitas de índices de M50, M52 y M53 y la eliminación de relaciones **de datos** en M48. No se identificó una retirada explícita de FK por `dropForeign` en los avances. Las modificaciones de columnas siguen necesitando ensayo en el motor de destino.

En sentido inverso sí se retiran relaciones. M05 no deshace la FK de rol, de modo que intentar revertir M04 después puede fallar por dependencia de usuarios. Por ejemplo, M31 quita la FK del producto y estrecha el dominio de movimientos. M50 quita la referencia de retorno y campos de vida útil. M51 puede retirar columnas que M50 ya había creado. M52 y M53 intentan recuperar una unicidad incompatible con saldos de dos condiciones. M67 puede quitar tablas de delegación y alcance. M72, M75 y M76 retiran estructuras de recepción, evidencia o despacho. Algunas reversiones abortan según los datos y otras lanzan una excepción siempre. **No utilizar una reversión masiva para recuperar la instalación.** Seguir el [plan de recuperación](RESPALDO.md).

## Registro individual

El identificador M corresponde al orden de ejecución y enlaza al archivo íntegro. La última columna señala riesgos del camino inverso encontrado en el código, sin ejecutarlo. «Retira» incluye eliminaciones de tablas, columnas, índices o restricciones. «Condicional» implica que la protección depende de los datos y no garantiza conservación universal.

| ID | Archivo histórico | Finalidad o comprobación del avance | Inversa |
|---|---|---|---|
| M01 | [create users table](../../database/migrations/0001_01_01_000000_create_users_table.php) | Usuarios con correo único, tokens y sesiones. El usuario de sesión es referencia lógica. | Retira |
| M02 | [create cache table](../../database/migrations/0001_01_01_000001_create_cache_table.php) | Caché y bloqueos compartidos para el controlador de base de datos. | Retira |
| M03 | [create jobs table](../../database/migrations/0001_01_01_000002_create_jobs_table.php) | Cola, lotes de trabajos y fallos de Laravel. | Retira |
| M04 | [create roles table](../../database/migrations/2026_02_11_190200_create_roles_table.php.php) | Roles por nombre único. Doble extensión reconocida por Laravel. | Retira |
| M05 | [add role id to users table](../../database/migrations/2026_02_11_190253_add_role_id_to_users_table.php) | Rol de usuario. Requiere M01 y M04. | Sin cambio |
| M06 | [create bodegas table](../../database/migrations/2026_02_11_190258_create_bodegas_table.php) | Sedes de tipo Principal o Regional. No garantiza una única central. | Retira |
| M07 | [create productos table](../../database/migrations/2026_02_11_190304_create_productos_table.php) | Productos identificados por código de texto. | Retira |
| M08 | [create inventarios table](../../database/migrations/2026_02_11_190309_create_inventarios_table.php) | Saldo inicial único por producto y bodega. Sustituido en M50–53. | Retira |
| M09 | [create colaboradores table](../../database/migrations/2026_02_11_190313_create_colaboradores_table.php) | Colaboradores identificados por código de texto. | Retira |
| M10 | [create vehiculos table](../../database/migrations/2026_02_11_190318_create_vehiculos_table.php) | Vehículos. Conservar relaciones aunque estén deshabilitados. | Retira |
| M11 | [create asignaciones vehiculos table](../../database/migrations/2026_02_11_190322_create_asignaciones_vehiculos_table.php) | Asignación de vehículos a colaboradores. | Retira |
| M12 | [create asignaciones inventarios table](../../database/migrations/2026_02_11_190327_create_asignaciones_inventarios_table.php) | Custodia de inventario. Requiere producto, bodega y colaborador. | Retira |
| M13 | [create movimientos table](../../database/migrations/2026_02_11_190332_create_movimientos_table.php) | Registro de movimientos. Preservar origen y destino. | Retira |
| M14 | [create proveedores table](../../database/migrations/2026_02_16_092900_create_proveedores_table.php) | Maestro de proveedores con nombre único. | Retira |
| M15 | [create compras table](../../database/migrations/2026_02_16_092914_create_compras_table.php) | Compra por proveedor y factura. Campo mes modificado en M23. | Retira |
| M16 | [create compra detalles table](../../database/migrations/2026_02_16_092922_create_compra_detalles_table.php) | Detalle de compra, cantidades, precio y total. | Retira |
| M17 | [create compra archivos table](../../database/migrations/2026_02_16_092933_create_compra_archivos_table.php) | Archivos de compra. Conservar también el fichero físico. | Retira |
| M18 | [add bodega id to users table](../../database/migrations/2026_02_24_145806_add_bodega_id_to_users_table.php) | Bodega principal de cada usuario. Alcances adicionales en M67. | Retira, incluye FK |
| M19 | [create operaciones table](../../database/migrations/2026_02_24_151523_create_operaciones_table.php) | Cabeceras de operaciones de bodega y estados. | Retira |
| M20 | [create operacion detalles table](../../database/migrations/2026_02_24_151558_create_operacion_detalles_table.php) | Líneas de operaciones. Ver M31 para la referencia al producto. | Retira |
| M21 | [add vida util y tipo to productos table](../../database/migrations/2026_03_03_132524_add_vida_util_y_tipo_to_productos_table.php) | Vida útil en meses, opcional. El nombre también menciona tipo. | Retira |
| M22 | [add tipo to productos table](../../database/migrations/2026_03_03_133520_add_tipo_to_productos_table.php) | Clasificación tipo, posteriormente categoría en M39. | Retira |
| M23 | [change mes to fecha compra date in compras table](../../database/migrations/2026_03_03_134248_change_mes_to_fecha_compra_date_in_compras_table.php) | Cambio de mes a fecha de compra. Depende del controlador y la calidad de fechas. | Reconvierte o renombra |
| M24 | [update asignaciones inventarios table](../../database/migrations/2026_03_24_060623_update_asignaciones_inventarios_table.php) | Añade costo unitario, medio, evidencia, estado y vencimiento. | Retira |
| M25 | [add pdf firmado to asignaciones](../../database/migrations/2026_03_24_064936_add_pdf_firmado_to_asignaciones.php) | Ruta histórica del PDF firmado. Convive con adjuntos múltiples. | Retira |
| M26 | [add user id to asignaciones inventarios table](../../database/migrations/2026_04_10_120000_add_user_id_to_asignaciones_inventarios_table.php) | Usuario de la asignación. Conservar la atribución. | Retira, incluye FK |
| M27 | [create asignacion movimientos table](../../database/migrations/2026_04_10_130000_create_asignacion_movimientos_table.php) | Eventos de asignación y devolución. Falta Reemplazo hasta M31. | Retira |
| M28 | [add created by to users table](../../database/migrations/2026_04_17_000001_add_created_by_to_users_table.php) | Autor de creación de la cuenta. Autorreferencia. | Retira, incluye FK |
| M29 | [create alertas reemplazos rrhh table](../../database/migrations/2026_04_20_120000_create_alertas_reemplazos_rrhh_table.php) | Alertas a RR. HH. Los códigos de producto y colaborador no tienen FK. | Retira |
| M30 | [create asignacion estado historiales table](../../database/migrations/2026_04_20_120100_create_asignacion_estado_historiales_table.php) | Cronología de estados de custodia. | Retira |
| M31 | [fix inventory consistency constraints](../../database/migrations/2026_04_27_142400_fix_inventory_consistency_constraints.php) | Amplía el enum solo con mysql. Comprueba huérfanos y añade FK de producto. | Retira, incluye FK |
| M32 | [add grupo asignacion to asignaciones inventarios table](../../database/migrations/2026_05_21_134325_add_grupo_asignacion_to_asignaciones_inventarios_table.php) | Agrupa asignaciones previas sin grupo con un identificador legacy por fila. | Retira |
| M33 | [add grupo devolucion to asignacion movimientos table](../../database/migrations/2026_05_21_193932_add_grupo_devolucion_to_asignacion_movimientos_table.php) | UUID de agrupación de devoluciones. | Retira |
| M34 | [add tracking fields to asignaciones vehiculos table](../../database/migrations/2026_05_27_100000_add_tracking_fields_to_asignaciones_vehiculos_table.php) | Seguimiento y atribución de asignaciones de vehículos. | Retira, incluye FK |
| M35 | [create vehiculo producto asignaciones table](../../database/migrations/2026_05_27_100100_create_vehiculo_producto_asignaciones_table.php) | Productos vinculados a vehículos. | Retira |
| M36 | [extend vehiculo producto asignaciones for separated flow](../../database/migrations/2026_05_28_000001_extend_vehiculo_producto_asignaciones_for_separated_flow.php) | Permite refacciones independientes de la asignación de vehículo. | Retira, incluye FK |
| M37 | [add vehicle damage context to alertas reemplazos rrhh](../../database/migrations/2026_05_28_000002_add_vehicle_damage_context_to_alertas_reemplazos_rrhh.php) | Contexto de daño vehicular en alertas. | Retira, incluye FK |
| M38 | [create asignacion vehiculo archivos table](../../database/migrations/2026_05_28_175304_create_asignacion_vehiculo_archivos_table.php) | Archivos de custodia vehicular. | Retira |
| M39 | [rename tipo to categoria on productos table](../../database/migrations/2026_06_02_000001_rename_tipo_to_categoria_on_productos_table.php) | Renombra o completa categoría conservando valores de tipo. | Renombra |
| M40 | [add excel attachment to operaciones table](../../database/migrations/2026_06_03_000001_add_excel_attachment_to_operaciones_table.php) | Metadatos del Excel de operaciones. | Retira |
| M41 | [create asignacion inventario archivos table](../../database/migrations/2026_06_03_000002_create_asignacion_inventario_archivos_table.php) | Evidencias múltiples de asignación. | Retira |
| M42 | [create vehiculo producto archivos table](../../database/migrations/2026_06_03_000003_create_vehiculo_producto_archivos_table.php) | Adjuntos de refacciones. Vocabulario incompatible con el modelo. | Retira, incluye FK |
| M43 | [add archivo excel fields to operaciones table](../../database/migrations/2026_06_03_190203_add_archivo_excel_fields_to_operaciones_table.php) | Sin cambios efectivos. Los campos Excel ya existen por M40. | Sin cambio |
| M44 | [ensure estado on alertas reemplazos rrhh table](../../database/migrations/2026_06_04_000001_ensure_estado_on_alertas_reemplazos_rrhh_table.php) | Asegura la columna de estado y completa nulos con pendiente. | Sin cambio |
| M45 | [rename coordinador role to supervisor](../../database/migrations/2026_06_09_000001_rename_coordinador_role_to_supervisor.php) | Ajusta el nombre histórico del rol 3 en los casos previstos. | Cambia el rol |
| M46 | [create almacenista supervisores table](../../database/migrations/2026_06_09_000002_create_almacenista_supervisores_table.php) | Pivote de almacenista y supervisor con par único. | Retira |
| M47 | [add estado evidencia to asignaciones inventarios](../../database/migrations/2026_06_09_000003_add_estado_evidencia_to_asignaciones_inventarios.php) | Seguimiento del estado de evidencia. | Retira |
| M48 | [limit supervisor to one almacenista](../../database/migrations/2026_06_09_000004_limit_supervisor_to_one_almacenista.php) | Elimina vínculos repetidos por supervisor antes de exigir supervisor único. | Retira |
| M49 | [create notifications table](../../database/migrations/2026_06_09_120000_create_notifications_table.php) | Notificaciones polimórficas de Laravel. | Retira |
| M50 | [add reusable return stock fields](../../database/migrations/2026_07_08_000001_add_reusable_return_stock_fields.php) | Reutilización, devolución, vida restante y cambio de índice. Captura errores genéricos. | Retira, incluye FK |
| M51 | [add stock tipo to inventarios table](../../database/migrations/2026_07_09_164427_add_stock_tipo_to_inventarios_table.php) | Reitera dos columnas de stock si faltan. | Retira |
| M52 | [update unique index in inventarios for stock tipo](../../database/migrations/2026_07_09_164753_update_unique_index_in_inventarios_for_stock_tipo.php) | Comprueba índices por nombre y sustituye unicidad por la triple. | Retira |
| M53 | [drop old unique index from inventarios table](../../database/migrations/2026_07_09_165540_drop_old_unique_index_from_inventarios_table.php) | Vuelve a intentar retirar la clave de dos columnas. | Intenta la clave previa |
| M54 | [create inventario existencias and periodos](../../database/migrations/2026_07_29_000001_create_inventario_existencias_and_periodos.php) | Unidades y períodos. Genera una fila por unidad de los saldos anteriores. | Retira |
| M55 | [add replacement tracking to asignaciones inventarios](../../database/migrations/2026_07_29_000002_add_replacement_tracking_to_asignaciones_inventarios.php) | Historial de reemplazos y vínculo anterior. | Retira, incluye FK |
| M56 | [track vehicle inventory and request keys](../../database/migrations/2026_11_18_000001_track_vehicle_inventory_and_request_keys.php) | Unidades en vehículos y claves de solicitud. El ajuste de enum solo cubre SQLite. | Retira, incluye FK |
| M57 | [create system configuration](../../database/migrations/2026_11_18_000002_create_system_configuration.php) | Configuración, acceso, campos, auditoría y fila de exclusión mutua. | Bloqueada |
| M58 | [create entregas and incidencias](../../database/migrations/2026_11_19_000001_create_entregas_and_incidencias.php) | Entregas, incidencias, actuaciones, estado Cerrada y fecha con hora. | Bloqueada |
| M59 | [add operational assignment tracking](../../database/migrations/2026_11_20_000001_add_operational_assignment_tracking.php) | Lotes, seguimiento operativo y autorreferencia de sustitución. | Bloqueada |
| M60 | [create flujo operativo](../../database/migrations/2026_11_20_000002_create_flujo_operativo.php) | Regiones y requerimientos. Comprueba la autorreferencia e instala catálogos y coordinador. | Bloqueada |
| M61 | [track consolidated purchases](../../database/migrations/2026_11_23_000001_track_consolidated_purchases.php) | Distribución de cantidades de compra por consolidado y constancias de plan. | Retira |
| M62 | [add internal purchase plan to consolidados](../../database/migrations/2026_11_23_000002_add_internal_purchase_plan_to_consolidados.php) | Plan interno en consolidados. | Retira |
| M63 | [widen requirement quantities](../../database/migrations/2026_11_24_000001_widen_requirement_quantities.php) | Amplía cantidades de líneas a enteros grandes sin signo. | Condicional, retira o reduce |
| M64 | [add regional requirement tracking](../../database/migrations/2026_11_24_000002_add_regional_requirement_tracking.php) | Responsable regional, historial y necesidades por persona. Coordinador de inspección opcional. | Condicional, retira o reduce |
| M65 | [add operational regions and internal request origin](../../database/migrations/2026_11_24_000003_add_operational_regions_and_internal_request_origin.php) | Ámbitos regionales y medio Requerimiento interno. | Condicional, retira o reduce |
| M66 | [create requirement cuts](../../database/migrations/2026_11_24_000004_create_requirement_cuts.php) | Cortes, selección y vínculo del consolidado. | Condicional, retira o reduce |
| M67 | [add operational access and inspection processes](../../database/migrations/2026_11_25_000001_add_operational_access_and_inspection_processes.php) | Procesos, alcances y delegaciones. Crea dinámicamente ambos pivotes de delegación. | Condicional, retira o reduce |
| M68 | [scope inventory operations](../../database/migrations/2026_11_25_000002_scope_inventory_operations.php) | Distingue operar inventario y registra bodega de compra. | Condicional, retira o reduce |
| M69 | [add replacement policy snapshot](../../database/migrations/2026_11_27_000001_add_replacement_policy_snapshot.php) | Guarda política en alertas y añade dos motivos con inserción tolerante a duplicados. | Bloqueada |
| M70 | [create document template versions](../../database/migrations/2026_11_27_000002_create_document_template_versions.php) | Formatos y versiones de documentos. | Bloqueada |
| M71 | [create bajas personal](../../database/migrations/2026_12_02_000001_create_bajas_personal.php) | Baja de personal, líneas y actuaciones. | Bloqueada |
| M72 | [track supplier receipts](../../database/migrations/2026_12_07_000001_track_supplier_receipts.php) | Pedido, recepciones parciales y factura y fecha opcionales. Admite legado. | Retira, incluye FK |
| M73 | [snapshot economic reference policy](../../database/migrations/2026_12_07_000002_snapshot_economic_reference_policy.php) | Copia de la referencia económica utilizada en incidencias y alertas. | Retira |
| M74 | [enable direct coordination](../../database/migrations/2026_12_07_000003_enable_direct_coordination.php) | Coordinación directa. Permite consolidado sin operador. | Retira |
| M75 | [link inspection evidence to products](../../database/migrations/2026_12_07_000004_link_inspection_evidence_to_products.php) | Evidencia por producto o necesidad. Verificar la procedencia de la foto. | Retira, incluye FK |
| M76 | [track delivery and regional dispatch](../../database/migrations/2026_12_07_000005_track_delivery_and_regional_dispatch.php) | Seguimiento de entrega, despacho regional y detalle. | Retira, incluye FK |
| M77 | [add catalog availability](../../database/migrations/2026_12_08_000001_add_catalog_availability.php) | Disponibilidad de catálogos sin eliminar registros. | Bloqueada |
| M78 | [add company identity to issued documents](../../database/migrations/2026_12_08_000002_add_company_identity_to_issued_documents.php) | Identidad de empresa al emitir documentos. | Bloqueada |
| M79 | [add search to custom fields](../../database/migrations/2026_12_08_000003_add_search_to_custom_fields.php) | Opción de búsqueda en campos configurables. | Retira |
| M80 | [create region proceso coordinador](../../database/migrations/2026_12_09_000001_create_region_proceso_coordinador.php) | Regla única por región y proceso. Tres referencias obligatorias. | Bloqueada |
| M81 | [snapshot coverage before purchase](../../database/migrations/2026_12_09_000002_snapshot_coverage_before_purchase.php) | Cobertura previa en la distribución. Un nulo histórico no prueba saldo cero. | Bloqueada |
