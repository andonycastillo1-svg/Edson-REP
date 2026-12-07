# Flujo operativo de Edson-REP

## Inspección, aprobación y corte

1. El supervisor guarda la inspección de un colaborador activo de su región. Si solicita productos, el sistema abre el requerimiento para el coordinador responsable de la región y le envía el aviso. Las inspecciones sin cantidades positivas siguen disponibles para consulta.
2. Mientras el requerimiento siga enviado, su supervisor puede editar la solicitud. La bitácora guarda las cantidades y las observaciones anteriores. El coordinador puede ajustar cantidades, agregar un producto o incorporar un colaborador de su alcance. El consolidado conserva las cantidades solicitadas y las autorizadas.
3. Al aprobar, central recibe un aviso. La primera consulta de un operador central autorizado se registra como recepción en central.
4. En **Historial de cortes → Nuevo corte**, central selecciona el período de aprobación y agrupa requerimientos de una o más coordinaciones. Cada requerimiento conserva su identificador y su aprobación. El flujo anterior de cortes queda disponible para inspecciones históricas sin consolidar.

### Fotografías y costos

La referencia para decidir si se exige evidencia es el precio unitario de la factura más reciente del producto. Una solicitud superior al umbral inicial de **Q200** requiere una foto del artículo existente. Q200 exactos cumplen el umbral. En coordinación se valida la evidencia del colaborador y producto correspondiente.

Si el producto carece de costo acreditado, se puede registrar la inspección. Para aprobarla, registra la factura correspondiente o utiliza **Autorizar aprobación con costo sin acreditar** y documenta el motivo. Ese permiso se concede individualmente y la aprobación guarda los artículos afectados y la justificación.

Las fotos sirven en el detalle de inspección, el consolidado y el seguimiento. Los archivos nuevos se guardan en el disco privado `documentos`, con usuario y fecha de carga. Cada consulta verifica el permiso y el alcance del registro.

## Pedidos y recepción del proveedor

- En **Compras** se registra un pedido, una factura o ambos. Para un pedido sin factura se puede asociar posteriormente el número, la fecha y el PDF al mismo registro.
- Al capturar, indica cuántas unidades llegaron. **Marcar todas como recibidas** copia las cantidades de la compra a la columna de recepción cuando coincide con lo contado. Las unidades restantes llevan una fecha estimada.
- En el detalle de la compra, **Registrar recepción** permite recibir cantidades adicionales por producto. La fecha estimada es informativa y admite recepción anticipada. Cada recepción conserva al responsable y un vínculo al movimiento correspondiente.
- **Productos pendientes del proveedor** muestra fecha, proveedor, documento y unidades restantes. **Cambiar fecha estimada** exige motivo y deja historial.
- Necesidades de compra distingue lo planificado, comprado, recibido y pendiente. Si una línea de factura se distribuye entre varios consolidados, el seguimiento atribuye las recepciones en orden ascendente de las líneas de consolidado. Esa atribución es una medida de seguimiento.
- Las asignaciones manuales muestran los artículos pendientes de proveedor. El Excel vinculado incluye una hoja informativa de recepciones pendientes y prepara las cantidades disponibles. El servidor vuelve a verificar el saldo al confirmar la importación.
- Los documentos históricos conservan su tratamiento contable. El valor vacío en `compra_detalles.cantidad_recibida` distingue los registros anteriores al control de recepción. La compatibilidad interpreta esas líneas como recibidas a partir de su facturación histórica.

## Despacho y entrega

1. Desde una asignación de central, selecciona **Preparar despacho regional**. La importación Excel también ofrece esta modalidad cuando la cuenta tiene permiso. La asignación descuenta el inventario en su operación habitual.
2. En **Despachos regionales**, selecciona las entregas de una región y la bodega de destino. El envío avisa a las cuentas con alcance de recepción para esa bodega y región.
3. El personal regional indica el resultado por artículo. Un faltante o daño requiere nota. Las entregas completas del despacho pueden continuar aunque otras tengan diferencias. Una corrección se registra con una nota adicional y conserva la actuación previa en la bitácora.
4. El plazo de preparación comienza cuando los artículos de la entrega están disponibles. Una entrega regional espera la verificación de sus artículos. En **Detalle de entrega** se puede identificar al responsable autorizado.
5. **Imprimir hoja de asignación** registra la primera apertura para impresión y fija el vencimiento documental. El plazo inicial es de 24 horas y permanece anclado a esa apertura al volver a imprimir. Se conserva la fecha real de la hoja firmada. Para completar el recorrido se requiere la recepción del colaborador y el PDF firmado.
6. Cuando vence el plazo de una entrega nueva, el sistema guarda el incumplimiento y avisa al responsable y al almacén correspondiente si conservan acceso. Un despacho regional documenta el recorrido de asignaciones existentes. La verificación regional registra la constatación física y sus diferencias.

## Referencias de Recursos Humanos

| Vida útil consumida | Referencia sobre el costo histórico |
| --- | ---: |
| Hasta 25 % inclusive | 100 % |
| Más de 25 % y hasta 50 % inclusive | 75 % |
| Más de 50 % y hasta 75 % inclusive | 50 % |
| Más de 75 % y antes del vencimiento | 25 % |
| Vencida | 0 % |

El cálculo usa los segundos acreditados de la vida útil de la unidad y el costo de la asignación. Si un dato falta, el expediente muestra **No calculable** y los datos pendientes. Por defecto la política cubre daño, robo, robo injustificado y faltantes en bajas de personal. El motivo y el tratamiento de la incidencia se conservan. La referencia es un insumo para la revisión de RR. HH. La decisión de aplicar un cobro se toma fuera del cálculo.

El superadministrador puede cambiar los límites, los porcentajes y los motivos desde **Parámetros generales → Referencias económicas de RR. HH.** Cada incidencia nueva conserva la política y el importe de su registro. La bitácora conserva las versiones anteriores de los parámetros.

## Seguimiento e indicadores

En **Seguimiento de solicitudes**, el personal autorizado ve la línea de tiempo con fecha, responsable y estado registrado. El tablero del requerimiento separa unidades pedidas, recibidas, asignadas, despachadas, entregadas y documentadas. La entrega parcial conserva el requerimiento abierto.

**Indicadores operativos** permite filtrar por región, coordinación, supervisión, responsable de entrega, bodega, fechas y estado. Los tiempos se calculan con los hitos registrados. Los históricos sin un hito verificable omiten esa medición.

Ejemplo de las capturas. El requerimiento de la región Norte contiene dos arneses y dos cascos. Una factura aporta un casco recibido y un arnés pendiente. Central prepara el casco recibido, lo envía por despacho regional y la bodega registra su verificación. El segundo producto sigue esperando al proveedor.

- [Factura y recepción parcial en escritorio](capturas/flujo-transaccional/factura-recepcion-parcial-escritorio.jpg)
- [Verificación regional en móvil](capturas/flujo-transaccional/verificacion-regional-movil.jpg)
- [Línea de tiempo en escritorio](capturas/flujo-transaccional/seguimiento-solicitud-escritorio.jpg)
- [Línea de tiempo en móvil](capturas/flujo-transaccional/seguimiento-solicitud-movil.jpg)
- [Indicadores en móvil](capturas/flujo-transaccional/indicadores-operativos-movil.jpg)

## Permisos y configuración inicial

| Permiso | Alcance operativo |
| --- | --- |
| `flujo.seguimiento` | Consultar solicitudes dentro del alcance de inspección o consolidación |
| `flujo.indicadores` | Consultar indicadores con el alcance de seguimiento |
| `flujo.fotografias` | Ver evidencias de inspecciones o consolidados autorizados. Hereda la lectura de inspecciones |
| `flujo.evidencia_excepcion` | Justificar una aprobación con costo pendiente. Requiere poder aprobar el consolidado |
| `compras.recibir` | Recibir unidades de una factura o pedido de central |
| `compras.programar` | Reprogramar recepciones de compras autorizadas |
| `despachos.consultar` | Consultar despachos de las regiones y bodegas relacionadas |
| `despachos.crear` | Preparar desde central y enviar a una bodega con receptor autorizado para la región |
| `despachos.recibir` | Verificar despachos de la bodega de destino y región autorizadas |
| `asignaciones.gestionar_entrega` | Identificar un responsable que pueda consultar la asignación |

Los permisos se administran en **Configuración del sistema → Cuentas y permisos**. Configura las regiones de los coordinadores y de los receptores de despachos antes de activar el recorrido. Para que un receptor pueda trabajar también con la hoja o con la confirmación del colaborador, conserva los permisos de asignaciones y, si corresponde, **Documentación regional**.

En **Parámetros generales** se selecciona la cuenta responsable de las aprobaciones en central. Si se deja en blanco, se avisa a los operadores activos de central con acceso a compras y consolidados. Los plazos iniciales son 24 horas para preparación y 24 horas para la hoja firmada. El aviso de proveedor se evalúa hasta tres días antes, en la fecha prevista y al primer día de atraso. Tanto el plazo de preparación como los avisos y la ventana documental se pueden ajustar. Cada entrega conserva los vencimientos asignados a sus hitos.

## Actualización y operación

Aplica las cinco migraciones `2026_12_07_000001` a `2026_12_07_000005` en un entorno de ensayo antes de la actualización. Agregan el control de recepción, la política económica, la coordinación directa, las referencias de fotografías y la documentación regional. Verifica el tiempo del cambio de columnas en `compras`, `consolidados` e `inspeccion_fotos` sobre el volumen de datos de la instalación.

```bash
php artisan migrate:status
php artisan migrate
php artisan schedule:list
```

El planificador de Laravel debe ejecutar `php artisan schedule:run` cada minuto. `compras:recordar-recepciones` se programa a las 07:00 según la zona horaria de la aplicación. `inventario:recordar-entregas` se ejecuta cada quince minutos. Una recepción completada sale del conjunto de avisos de proveedor. El sistema identifica los mensajes por destinatario, fecha programada y tipo de aviso. Las preferencias de notificación siguen aplicándose.

La actualización deja activas la coordinación directa y la validación por costo. Las variables `EDSON_COORDINACION_DIRECTA` y `EDSON_EVIDENCIA_POR_COSTO` permiten desactivar esos comportamientos durante una transición planificada. Los pedidos sin factura y las verificaciones generadas ya utilizan el nuevo esquema. Conserva una copia de seguridad antes de aplicar cualquier reversión y acredita esos registros antes de volver a una versión que solo admite facturas y recepciones completas.

### Archivos principales

- `InspeccionController`, `ConsolidadoController`, `CorteRequerimientoController` y `EvidenciaRequerimiento` para coordinación y evidencia.
- `CompraController`, `RecepcionesCompra`, `PlanCompras` y `RecordarRecepcionesProveedor` para pedidos, inventario y aviso.
- `RegistrarAsignaciones`, `ExcelAsignaciones`, `DespachoRegionalController`, `EntregaSeguimiento` y `RecordarEntregas` para asignación, despacho y documentación.
- `PoliticaReferenciaEconomica`, `DetectarReemplazos` y `ResolverCustodia` para referencias económicas.
- `SeguimientoRequerimientos`, `SeguimientoController` y las vistas de `flujo/seguimiento` para el recorrido y los indicadores.

### Verificación reproducible

```bash
php vendor/bin/phpunit --do-not-cache-result
npm run build
php tests/Integration/compras_consolidadas_mysql.php
```

La última instrucción requiere una base local MySQL desechable con nombre `edson_*_qa`, migraciones aplicadas y `APP_ENV=testing`. La prueba fuerza compras y recepciones simultáneas. Las capturas provienen de Chromium en una base MySQL 8.4 de demostración.

En la rama de entrega pasaron 174 pruebas de PHPUnit con 3694 aserciones. MySQL 8.4 ejecutó las cinco migraciones y verificó el bloqueo ante facturas y recepciones simultáneas. En Chromium se recorrieron coordinación, corte, compra parcial, despacho, recepción, impresión, reimpresión y carga del PDF. También se comprobaron la línea de tiempo y los indicadores a 1440 y 390 píxeles. La compilación de Vite y la compilación de las vistas Blade finalizaron correctamente.
