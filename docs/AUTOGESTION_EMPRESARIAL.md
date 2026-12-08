# Configuración y autogestión empresarial

La configuración de Edson-REP agrupa sus controles administrativos en siete apartados. Cada cuenta sigue viendo los módulos operativos que tiene autorizados.

| Apartado | Qué permite hacer |
| --- | --- |
| Empresa | Configurar nombre comercial, razón social, logotipo, dirección, teléfono, correo, identificación tributaria, país, moneda y zona horaria. |
| Usuarios y permisos | Administrar roles y cuentas, excepciones individuales, alcances operativos y delegaciones. |
| Inventario y operaciones | Ajustar existencias mínimas, vida útil, categorías, evidencia de inspecciones, avisos de compras, entregas y referencias de RR. HH. También permite administrar la vigencia de bodegas y productos. |
| Personalización | Organizar los campos, formularios y tablas de los módulos que admiten configuración. |
| Notificaciones | Consultar eventos, activar avisos configurables y elegir roles o cuentas dentro de los destinatarios autorizados. |
| Documentos | Previsualizar, editar, publicar y restaurar plantillas de asignación, traslado y devolución. |
| Auditoría | Buscar por cuenta, módulo, acción, fechas o identificador exacto del registro. |

## Permisos y personalización

En **Roles y permisos**, selecciona un módulo para ver sus permisos por propósito. **Solo lectura**, **Operación** y **Administración** preparan una propuesta para el módulo seleccionado. Puedes ajustar cada regla manualmente, abrir **Revisar cambios antes de guardar** y confirmar con tu contraseña actual. Las propuestas excluyen permisos sensibles y siguen sujetas al ámbito y a las relaciones de cada cuenta.

**Heredar** aplica el acceso base del rol o, en una cuenta, la regla del rol asignado. **Permitir** y **Denegar** fijan una excepción en el nivel que estás editando. El acceso efectivo que ves en pantalla refleja las reglas guardadas.

La tabla de presentación permite cambiar etiquetas, visibilidad, filtros, búsqueda, paginación y orden inicial. Cambia la posición con las flechas o el campo numérico. Los formularios mantienen las validaciones obligatorias. La búsqueda de campos personalizados se usa en las consultas configurables del módulo, con los permisos de lectura y los filtros de exportación.

**Datos de los módulos** conserva sus rutas y la redirección inicial de cuentas sin panel. Se retiró su enlace duplicado del menú lateral.

## Empresa y documentos

El nombre comercial y el logotipo se usan en el acceso y en los encabezados. La empresa figura en las propiedades de los nuevos archivos Excel. El logotipo admite PNG, JPG y WebP de hasta 2 MB y 2,400 × 2,400 píxeles.

Las hojas de asignación, traslado y devolución fijan la plantilla y la identidad al emitirse. Las hojas que ya tenían una versión, las plantillas publicadas y los PDF firmados conservan su formato. Restaurar una plantilla publica otra versión para los próximos documentos.

La moneda se define antes de registrar operaciones. La zona horaria se aplica en la bitácora y en el historial de publicación de plantillas. Los importes y fechas almacenados se conservan.

El Superadministrador puede retomar el asistente desde **Configuración del sistema**. El asistente permite registrar la identidad, confirmar la bodega principal y las regiones, administrar cuentas desde el módulo existente, elegir un responsable y revisar parámetros. Las instalaciones con operaciones, con identidad completa o que ya terminaron el asistente siguen entrando directamente a sus módulos.

## Activar, inactivar y archivar

- **Activos** es el filtro inicial. **Inactivos** y **Todos** permiten consultar las referencias y, según permisos, reactivarlas.
- Las altas usan registros activos dentro del alcance autorizado. El servidor vuelve a comprobar los identificadores al guardar.
- Antes de inactivar una bodega, deben resolverse sus existencias, custodias, recepciones, entregas, despachos, traslados y responsabilidades abiertas.
- Antes de inactivar un producto, deben resolverse las custodias y los requerimientos o movimientos pendientes que lo incluyan.
- Antes de inactivar un rol, reasigna sus cuentas activas. Antes de inactivar una cuenta o región, completa sus operaciones pendientes o reasigna sus responsabilidades.
- Las referencias inactivas siguen visibles en los registros que ya las usaron. Los campos archivados se consultan en **Archivados** y conservan sus valores.

## Actualizar una instalación

1. Respalda la base de datos y los archivos del disco de documentos, incluidos los logotipos. Las emisiones conservan referencias a los logotipos anteriores.
2. Ejecuta la instalación habitual de dependencias. Compila los recursos con **npm ci** y **npm run build**.
3. Aplica las migraciones con **php artisan migrate --force** antes de habilitar la versión. Limpia y reconstruye las cachés que use la instalación.
4. Comprueba el acceso administrativo, la consulta de registros históricos y una hoja emitida anteriormente.

| Migración | Cambio |
| --- | --- |
| 2026_12_08_000001_add_catalog_availability | Estado para bodegas y productos. Los registros existentes empiezan activos. |
| 2026_12_08_000002_add_company_identity_to_issued_documents | Identidad opcional fijada para nuevas emisiones. |
| 2026_12_08_000003_add_search_to_custom_fields | Activación de búsqueda por campo personalizado. Los campos existentes mantienen su comportamiento hasta habilitarla. |

En una instalación con catálogos grandes, la creación del índice de vigencia puede tardar. La migración de documentos protege las identidades fijadas frente a un rollback que las descartaría. Para una reversión de base de datos, utiliza el respaldo. Antes de publicar una plantilla con textos largos, revisa su vista previa en PDF.

## Archivos principales

| Área | Ubicación |
| --- | --- |
| Configuración y seguridad | app/Http/Controllers/Sistema, app/Sistema y routes/sistema.php |
| Vigencia | app/Services/VigenciaOperativa.php y las transacciones que consumen los catálogos |
| Identidad, plantillas y reportes | app/Sistema/IdentidadEmpresa.php, app/Services/FormatosDocumento.php y app/Services/ExportarExcel.php |
| Vistas y controles | resources/views/sistema, resources/views/components/sistema y resources/js/app.js |
| Pruebas | tests/Feature/AutogestionEmpresarialTest.php y las suites existentes de configuración, inventario y documentos |

## Verificación

- PHPUnit en SQLite en memoria. 182 pruebas y 3,841 aserciones aprobadas.
- MySQL 8.4. Actualización desde el esquema de main con inventario y una emisión histórica. Se verificaron los datos conservados, el bloqueo de bodegas con existencias, el rechazo de productos inactivos y la identidad en emisiones nuevas.
- Chromium. 15 pantallas a 1,440, 820 y 390 píxeles. Se verificaron filtros, revisión por teclado de permisos, orden de columnas, foco y ausencia de errores de JavaScript o desbordamiento de la página.
- Vista previa y PDF. Se verificó una muestra de una página tamaño carta para asignación, traslado y devolución.
- Compilación de Blade y Vite verificada.

## Capturas

Las capturas comparan main en **8b6d952** con la nueva interfaz. Se usaron datos ficticios.

| Pantalla | Antes | Después |
| --- | --- | --- |
| Configuración · escritorio | [Ver](capturas/autogestion/antes-inicio-1440.jpg) | [Ver](capturas/autogestion/despues-inicio-1440.jpg) |
| Permisos · escritorio | [Ver](capturas/autogestion/antes-permisos-1440.jpg) | [Ver](capturas/autogestion/despues-permisos-1440.jpg) |
| Presentación · escritorio | [Ver](capturas/autogestion/antes-presentacion-1440.jpg) | [Ver](capturas/autogestion/despues-presentacion-1440.jpg) |
| Configuración · teléfono | [Ver](capturas/autogestion/antes-inicio-390.jpg) | [Ver](capturas/autogestion/despues-inicio-390.jpg) |

También están disponibles las capturas en tablet de [Empresa](capturas/autogestion/despues-empresa-820.jpg), [Notificaciones](capturas/autogestion/despues-notificaciones-820.jpg) y [Vigencia](capturas/autogestion/despues-vigencia-820.jpg).
