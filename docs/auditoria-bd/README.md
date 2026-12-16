# Edson-REP · Auditoría de base de datos e instalación limpia

> **Auditoría histórica del PR #117.** Para el esquema, seeders y apertura vigentes, sigue el [procedimiento de preproducción](PREPRODUCCION.md). Los conteos y hallazgos siguientes corresponden a la revisión anterior.

**Versión revisada** · [main · 1f81a1b6df6d51da8ab2c80f880b27262af3ae23](https://github.com/andonycastillo1-svg/Edson-REP/commit/1f81a1b6df6d51da8ab2c80f880b27262af3ae23) · PR #117

**Dictamen.** El esquema se pudo construir desde cero en un ensayo previo sobre MariaDB local. El resultado revisado contiene configuración inicial y ninguna operación ficticia. **La apertura de producción queda condicionada** a comprobar el alojamiento, controlar los seeders, validar las relaciones operativas y acordar cómo incorporar saldos y custodias anteriores. Migrar por sí solo deja únicamente el rol de coordinación y ninguna cuenta para entrar.

No hay evidencia para retirar ninguna de las 88 tablas. Para preparar producción se recomienda crear una base independiente y conservar intacta la de pruebas. Esta entrega solo agrega documentación y consultas de lectura. No autoriza ejecutar cambios.

## Resultados y evidencia

| Verificación | Resultado en el entorno identificado de pruebas | Evidencia |
|---|---|---|
| Tablas | 88, incluidas las creadas dinámicamente y el registro de Laravel. 8 con filas iniciales y 80 vacías. | [Inventario por módulo](INVENTARIO.md) y [matriz completa](tablas.csv) |
| Esquema | 745 columnas, 23 comprobaciones JSON, 299 índices y 185 claves foráneas simples. | [Columnas](columnas.csv) · [Índices](indices.csv) · [FK y acciones](foraneas.csv) |
| Migraciones | 81 archivos coinciden con el registro de la base y con los 81 pasos completados en otra instalación de ensayo. | [Revisión individual de avances y reversiones](MIGRACIONES.md) |
| Uso | 49 modelos, 155 métodos de relación y 453 referencias representativas a tablas. Sin tablas enteramente carentes de referencias identificadas. | [Relaciones](relaciones.csv) · [Consumidores](consumidores.csv) |
| Acceso e inicialización | 3 seeders revisados. El predeterminado genera una cuenta ficticia y no instala los roles básicos. | [Procedimiento y controles de arranque](INSTALACION.md) |
| Portabilidad | MariaDB 11.8.9 local, conexión Laravel `mysql`. El controlador `mariadb` sigue una rama distinta. HostGator pendiente. | [Compatibilidad y correcciones propuestas](COMPATIBILIDAD.md) |
| Importación | El Excel disponible registra salidas. Se necesita una decisión específica para custodias ya descontadas. | [Orden, dependencias y conciliación](CARGA.md) |
| Continuidad | Plan para recuperar base, aplicación, claves y archivos del mismo corte. Falta el ensayo en infraestructura equivalente. | [Respaldo y restauración](RESPALDO.md) |

## Decisiones antes de usar datos de la empresa

| Prioridad y momento | Riesgo confirmado en código o condición que se debe descartar | Medida y responsable |
|---|---|---|
| **Crítica si se reutiliza una base** | [M48](../../database/migrations/2026_06_09_000004_limit_supervisor_to_one_almacenista.php#L12) retira vínculos de supervisor conservando el de menor ID. Puede desaparecer la relación vigente. | Administración debe identificar cada vínculo correcto antes de cualquier actualización con datos. Instalar en vacío y no tratar esta migración como mecanismo de depuración. |
| **Crítica antes de la apertura de stock** | [Confirmar el Excel](../../app/Http/Controllers/Flujo/ImportarAsignacionController.php#L186) registra entregas. Aplicarlo a custodias ya deducidas reduce otra vez el disponible. | Bodega y RR. HH. deben separar existencias físicas de custodia y aprobar un mecanismo de apertura sin salidas duplicadas. |
| **Alta antes de instalar** | [M50–M53](MIGRACIONES.md) pueden retirar la clave de inventario. M50 silencia errores y las siguientes comprueban nombres. Una base incompleta puede impedir separar condiciones o permitir duplicados. | Verificar unicidad real por producto, bodega y condición y las dos FK. Ensayar DDL con autorización específica. |
| **Alta antes del primer acceso** | [DatabaseSeeder](../../database/seeders/DatabaseSeeder.php#L20) crea un usuario de prueba mediante fábrica. En una instalación solo migrada faltan los roles 1–4 y el administrador. | Operaciones debe permitir únicamente la secuencia explícita de roles y cuenta segura, retirar los secretos de arranque y revisar el primer superadministrador. |
| **Alta antes de aceptar el motor** | M31 puede dejar fuera `Reemplazo` con el controlador nativo. Tampoco se han confirmado tamaño de página, permisos, versión y límites del alojamiento. | Infraestructura debe comprobar esquema, consultas y concurrencia con la configuración efectiva. Exigir también recuperación ensayada. |
| **Alta antes de recibir productos** | El costo admitido en compra puede superar el de lotes y asignaciones. Algunos formularios admiten códigos y nombres más largos que sus columnas. | Compras y Administración deben validar rangos antes de cargar. [Propuestas sin ejecutar](COMPATIBILIDAD.md). |
| **Alta antes de capturar inspecciones** | En una base nueva faltan regiones y usuarios. Los artículos iniciales están inactivos y una excepción de coordinación inválida bloquea la captura. | Configurar matriz de región y proceso, productos reales y permisos efectivos. Probar principal, excepción y denegación en ensayo. |
| **Media en el alcance actual** | M42 y el modelo de archivos de refacciones discrepan. Las referencias lógicas y los grupos antiguos requieren interpretación. | Conservar el historial y mantener vehículos deshabilitados hasta corregir y probar adjuntos. Revisar los vínculos sin FK con sus dueños. |

## Cómo se verificó y cómo repetir las lecturas

El árbol de `main` coincide con el de `4cd93cf`, la revisión de estabilización del ensayo previo. Se revisaron archivos de migración, seeders, fábricas, configuración, modelos, validadores, servicios, controladores, consultas y rutas. Se utilizó la base local de prueba `edson_estabilizacion_test` mediante socket aislado, sin red, con servidor y transacción de lectura. Se consultó `information_schema` y se contaron filas exactas. No se accedió a producción.

Se verificó la sintaxis de 144 archivos PHP de migraciones, seeders, modelos y configuración de aplicación en `app/Sistema`. Se contrastaron claves y atributos por reflexión y se sometieron al motor consultas de lectura de 155 relaciones y diez proyecciones de módulos. Se verificó la herencia de aprobación del rol de coordinación. Se revisaron las referencias de tablas en consultas literales, pivotes y configuración. Esta inspección no ejecuta cada rama dinámica ni acredita escrituras, integraciones externas o datos que aún no se han recibido.

[validacion.sql](validacion.sql) contiene consultas independientes de MariaDB. Usar una conexión de solo lectura que vea todas las tablas del esquema de ensayo. Asegurarse de estar en el destino correcto antes de cada bloque. Los últimos dos generan texto de consultas. Revisar nombres y sentencias antes de ejecutar ese texto en la misma copia.

| Bloque | Momento | Resultado comprobado o criterio de aceptación |
|---|---|---|
| A | Antes de instalar | En un destino nuevo exigir cero objetos. En la base ya migrada se encontraron 88 tablas, sin rutinas, disparadores, eventos o vistas. Pasaron JSON y búsqueda con acento. |
| B | Después de migrar | Totales anteriores, 81 nombres distintos en orden, clave triple correcta, FK de producto en detalle de traslado, tres FK en M80, `Reemplazo` en el dominio y `stock_previo` que admite nulos de M81. |
| C | Antes y después de los seeders explícitos | Antes se comprobó la matriz de [ocho tablas](INSTALACION.md). Después se deben comprobar cinco roles y una única cuenta legítima inicial. El indicador de nombre de prueba por sí solo no certifica identidad. |
| D | Tras configurar | Revisar combinaciones de región y proceso, cuentas, producto, fotos y referencias lógicas. En QA había dos procesos y ninguna región. Cero combinaciones no demuestra que el flujo esté listo. |
| E | Tras cargar | Conciliar la modalidad aplicable, períodos, precios, recepciones, movimientos y distribuciones. La prueba vacía no tenía diferencias ni registros operativos para evaluar. |
| F y G | Tras migrar y después de cada ensayo de carga | Se comprobaron las 185 relaciones sin encontrar huérfanos y los 88 conteos de referencia. Repetir con las fuentes reales autorizadas. |

**Evidencia de ensayos anteriores.** El registro local de la quinta instalación de prueba recoge controles de [compras y recepciones concurrentes](../../tests/Integration/compras_consolidadas_mysql.php), [cortes y coordinación por proceso](../../tests/Integration/cortes_mysql.php#L139), [repetición de importaciones](../../tests/Integration/flujo_mysql.php) y [custodia y devoluciones](../../tests/Integration/entregas_mysql.php) por lotes y por unidad. Se revisó también la cobertura de [cambios de responsable, permisos revocados y aprobación única](../../tests/Feature/FlujoOperativoTest.php#L78). Los enlaces apuntan al código de prueba. No se publican registros de ejecución del entorno ni se presentan esas pruebas como ejecuciones nuevas.

**Límites de la validación.** No se ejecutaron migraciones, reversiones, seeders, pruebas que reinician esquemas ni operaciones comerciales en esta fase. La instalación desde cero se sustenta en el registro de ejecución anterior y en la estructura física contrastada. Las consultas locales no certifican la configuración de HostGator, la calidad de la futura carga, la recuperación ni el comportamiento bajo concurrencia.

## Criterios para autorizar la apertura

- [ ] Infraestructura valida versión, índices, permisos, configuración y ensayos de concurrencia y recuperación.
- [ ] Seguridad acredita cuenta inicial, ausencia de identidades de ensayo y permisos positivos y negativos por perfil y ámbito.
- [ ] Administración confirma empresa, principal, procesos, regiones y responsables de cada combinación aplicable.
- [ ] Bodega, Compras y RR. HH. aprueban cantidades, valores, custodia y origen documental. Repetir el lote en ensayo no modifica las cifras.
- [ ] El responsable del despliegue conserva acta, manifiesto del respaldo y evidencia de comprobaciones sin exponer datos de la empresa.
