# Edson-REP · Instalación y apertura inicial

Esta guía actualiza los puntos de [la auditoría](README.md) que cambian con las tres migraciones nuevas. **Mantener las escrituras operativas y las colas pausadas** durante las migraciones y la apertura. Conservar un [respaldo restaurable](RESPALDO.md) antes de cada fase. Ensayar primero en una copia autorizada y aislada.

## 1. Instalar o actualizar

1. Seleccionar una base nueva e independiente para la instalación limpia. Verificar el destino real desde consola, PHP compatible con Composer, InnoDB, `utf8mb4_unicode_ci`, modo estricto, capacidad para índices de 2.040 bytes y espacio temporal. Configurar secretos fuera del repositorio, HTTPS, `APP_DEBUG=false` y una clave de aplicación protegida. Para MariaDB se probó PDO MySQL con `DB_CONNECTION=mysql` y `DB_CONNECTION=mariadb`. El historial M23 requiere soporte para `RENAME COLUMN` con el segundo controlador. Confirmar la versión efectiva en HostGator.
2. Usar `php artisan migrate:status` en una actualización y revisar qué pasos están pendientes. Ejecutar la cadena autorizada con un solo proceso de `php artisan migrate`, sin invocar archivos históricos manualmente. La protección de M48 depende del evento de inicio del migrador de Laravel. Si la política del destino prohíbe incluso la sustitución del índice antiguo por las migraciones históricas, detenerse antes de iniciar esa cadena.
3. Confirmar el registro de 84 migraciones en esta versión y 90 tablas en el esquema estándar, incluidas `inventario_aperturas` e `inventario_apertura_lineas`. Verificar los bloques B y C de [las consultas](validacion.sql) con los nuevos objetos. Deben coexistir las dos FK de inventario, la clave única de producto, bodega y condición y los tres tipos de movimiento.
4. **Solo para la instalación inicial**, ejecutar `php artisan db:seed --class=RolesSeeder`. El seeder general ahora llama únicamente a este seeder. Confirmar los ID 1 a 4 y el rol de coordinación creado por M60, cuyo ID puede variar. El proceso no renombra ni reactiva roles personalizados. Respeta denegaciones y no repone permisos retirados en instalaciones en uso.
5. Con configuración sin cachear, proporcionar `ADMIN_BOOTSTRAP_EMAIL` y `ADMIN_BOOTSTRAP_PASSWORD` temporalmente desde un gestor de secretos. Usar correo corporativo y contraseña aleatoria de al menos 16 caracteres, mayúsculas, minúsculas, números y símbolos. Ejecutar `php artisan db:seed --class=AdminSeeder`. Retirar ambos secretos antes de generar caché. La repetición con el mismo administrador activo no cambia su contraseña. No se crean nuevas cuentas si ya existen usuarios.
6. Confirmar la identidad de la cuenta inicial y ejecutar `php artisan sistema:superadministrador ID` con su ID real y contraseña oculta. Este paso exige que no exista otro superadministrador activo. Comprobar la bitácora. En una actualización, revisar las cuentas heredadas con Seguridad. El cambio no elimina cuentas de ensayo anteriores.
7. Completar el asistente de empresa, bodega principal, regiones, usuarios, ámbitos, productos y colaboradores según el [orden de maestros](CARGA.md). Validar el responsable de cada combinación de región y proceso. No iniciar compras, traslados ni asignaciones antes de cerrar la apertura.

## 2. Qué se modifica

| Área | Protección |
|---|---|
| M48 y M50–M53 | [Control previo](../../app/Services/IntegridadMigraciones.php) de supervisores con múltiples vínculos, saldos repetidos y claves incompatibles. Si hay conflicto, detenerse, conservar la evidencia y conciliar con Administración y Bodega. Una relación ya eliminada solo se puede investigar con respaldos o historial anteriores. |
| [Integridad](../../database/migrations/2026_12_16_000001_verify_inventory_and_supervisor_integrity.php) | Comprueba duplicados, huérfanos, columnas y restricciones. Repone índices únicos y FK de saldo ausentes cuando es seguro. No retira índices heredados ni decide qué fila conservar. Si persiste una clave que impide distinguir nuevo y usado, requiere revisión. |
| [Compatibilidad](../../database/migrations/2026_12_16_000002_align_stock_costs_and_replacement_type.php) | Amplía el dominio conocido de los movimientos con `Reemplazo` y la precisión de lotes y asignaciones a `DECIMAL(12,2)`. Evita estrechar dominios personalizados. Los formularios respetan los límites de código y nombre de colaborador, puesto, bodega y ubicación. |
| [Registro de apertura](../../database/migrations/2026_12_16_000003_create_inventory_opening_ledger.php) | Cabecera única y detalle de referencias, lotes, unidades y custodias. El primer ordinal de cada referencia conserva los campos originales normalizados. La auditoría registra al importador y el resumen sin guardar contraseñas. |

Las migraciones nuevas no borran estructuras ni datos. Sus reversiones se bloquean para conservar la evidencia y la precisión. En MariaDB el DDL puede confirmar cambios por separado. Ante un error, preservar el destino y revisar el estado antes de reintentar.

## 3. Preparar el archivo de apertura

Utilizar [la plantilla vacía](apertura.csv) con una fila por posición de origen. Guardarla como CSV UTF-8 separado por comas, con los encabezados y el orden originales, fuera de `public` y del repositorio. Usar texto para identificadores con ceros iniciales. Acordar un único corte y conservar su acta con el archivo, la zona horaria, moneda, responsable y totales. El límite del archivo es de 10 MiB, 99.999 unidades por fila y 100.000 en el conjunto. Probar capacidad y tiempos del hosting con el volumen real previsto.

| Campo | Regla |
|---|---|
| `referencia` | Identificador de origen único, de 1 a 80 caracteres. Letras sin tilde, dígitos, punto, guion o guion bajo. Empezar con letra o número. La comparación ignora mayúsculas. Conciliar filas idénticas con distinta referencia. |
| `tipo` | `disponible` para el saldo físico **neto** en bodega. `asignado` para una custodia vigente ya entregada a una persona. Cada unidad debe figurar en una sola posición. |
| `bodega_id`, `producto_codigo` | ID de bodega y código exacto del producto activos. Para custodias indicar la bodega de salida histórica. |
| `condicion`, `cantidad` | `nuevo` o `usado`. Entero positivo. Omitir los saldos cero. Una fila de custodia con varias unidades genera asignaciones unitarias de la misma hoja. |
| `costo_unitario` | Costo acreditado, hasta diez enteros y dos decimales con punto. Un cero debe estar documentado. No sustituir un dato desconocido por cero. |
| `ingresado_en` | Fecha de ingreso acreditada. Todas las fechas usan `AAAA-MM-DD HH:MM:SS` en la zona de la aplicación y deben estar dentro del rango admitido, sin fechas futuras. |
| `vida_original_meses`, `vida_disponible_segundos` | Para un producto con vida útil, informar ambos valores. Cada mes equivale a 2.592.000 segundos. Para nuevos usar la duración íntegra. Para usados, el saldo al corte si están disponibles o el saldo **al empezar la custodia** si están asignados. No volver a descontar el tiempo ya consumido. Dejar ambos vacíos únicamente si el producto carece de vida definida. |
| `colaborador_codigo`, `salida_en`, `recibida_en`, `documento` | Campos exclusivos y obligatorios para custodias. Código exacto de colaborador activo con región activa, salida, recepción y referencia de hoja original. Respetar ingreso ≤ salida ≤ recepción. Las líneas de una hoja deben compartir persona, fechas y responsable. |
| `responsable_id` | Solo en custodias, ID del usuario histórico que entregó los bienes si se dispone del dato. Dejar vacío si se desconoce. La identidad del importador queda registrada por separado. |

**Ejemplo contable.** Ocho unidades disponibles y dos ya entregadas producen ocho en stock y dos custodias, sin registrar otra salida. Si el origen informa diez unidades brutas, separar las dos en custodia antes de preparar el archivo. Si no se puede acreditar la separación, detener la carga.

## 4. Simular, aplicar y conciliar

1. Fijar `INVENTARIO_SEGUIMIENTO_UNIDADES` antes de simular. Por defecto se usan lotes. El comando requiere consola interactiva, un superadministrador activo con permisos efectivos `inventario.entrada`, `flujo.importar` y `asignaciones.crear`, y alcance para las bodegas y regiones. Sustituir ARCHIVO e ID en los siguientes comandos. La contraseña se pide oculta.
2. Simular con `php artisan inventario:apertura ARCHIVO --usuario=ID`. La simulación solo lee y no reserva existencias. Revisar totales por bodega, condición, posición y huella con Bodega y RR. HH. Corregir la fuente y repetir ante cualquier error.
3. Una vez aprobada la simulación, indicar su huella exacta en `php artisan inventario:apertura ARCHIVO --usuario=ID --aplicar=HUELLA`. El comando vuelve a comprobar referencias, permisos, modalidad y contenido. Exige una instalación sin operaciones ni custodias previas. El bloqueo y la clave única protegen la apertura completa en una transacción. Un fallo de escritura revierte el lote. Repetir la misma huella no vuelve a registrar la apertura. Una distinta queda bloqueada una vez aplicada.
4. Conciliar con `php artisan inventario:contrastar-saldos --lotes` o `php artisan inventario:contrastar-saldos` en modalidad unitaria. Revisar auditoría, hoja de origen, cantidad por persona, fechas, costos y vida restante. Las custodias figuran como históricas recibidas, sin nueva salida, compra, alerta ni exigencia de firma retroactiva. El registro de estado preserva la fecha histórica. Comparar los totales con el acta antes de habilitar operaciones y respaldar el resultado.

La herramienta registra **una apertura integral** para toda la instalación. No fraccionar el archivo en ejecuciones independientes ni usar la plantilla operativa de Excel para la apertura. Se admiten custodias de entrega directa ya recibidas. Tránsito, daños pendientes, documentos binarios, reemplazos anteriores y operaciones cerradas se concilian por separado. No reconstruir esos eventos sin evidencia.

## 5. Validación en pruebas

- `tests/Feature/ProteccionMigracionesTest.php` usa SQLite en memoria para comprobar las protecciones antes de las migraciones y la unicidad.
- `tests/Integration/IntegridadMariaDbTest.php` requiere una base nueva, local y vacía `edson_integridad_*_qa`. Comprueba la reparación del esquema anterior y la conservación de datos. Sus tablas quedan disponibles para revisión.
- `tests/Integration/AperturaInventarioTest.php` requiere una copia local de pruebas `edson_*_test` o `edson_*_qa` con migraciones completas, sin cuentas ni operación previa. Utiliza transacciones por prueba.
- Ejecutar los dos archivos de integración por separado en `APP_ENV=testing` con `vendor/bin/phpunit --no-configuration --bootstrap vendor/autoload.php RUTA_DEL_TEST`. Verificar previamente destino, aislamiento y conexión de prueba. No apuntar estas pruebas al servidor de producción.

Quedan por confirmar el plan exacto de HostGator, la ventana de DDL, recursos de consola, zona horaria, restauración y calidad de la fuente empresarial. Los adjuntos de refacciones del módulo de vehículos deshabilitado siguen sujetos a la revisión indicada en [compatibilidad](COMPATIBILIDAD.md).
### Resultado de esta revisión

Se partió de copias aisladas de la base de pruebas migrada hasta M81. En MariaDB 11.8.9 se verificaron las tres migraciones nuevas y el estado final con ambos controladores. Dos ejecuciones consecutivas de la siembra general dejaron cinco roles, cuatro reglas explícitas y cero usuarios, saldos y movimientos.

| Validación | Resultado |
|---|---|
| Protección previa, SQLite en memoria | 5 pruebas, 14 aserciones |
| Esquema antiguo sin FK, índice triple ni Reemplazo | 1 prueba y 19 aserciones con cada controlador |
| Inicialización, simulación sin escrituras, permisos, repetición, fallo transaccional y conciliación por lotes y unidades | 11 pruebas y 224 aserciones con cada controlador |
| Verificación general | 321 rutas cargadas, 20 archivos PHP revisados sintácticamente y cambios sin errores de espacios |

Total de 29 ejecuciones y 500 aserciones, incluyendo la repetición en ambos controladores. La validación del historial anterior parte del ensayo documentado en la auditoría. No se volvió a ejecutar la cadena histórica que retira índices, ni se ensayó contra producción.
