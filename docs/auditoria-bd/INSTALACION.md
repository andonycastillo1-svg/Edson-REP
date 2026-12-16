# Preparación de una instalación limpia

> **Auditoría histórica del PR #117.** Para el esquema, seeders y apertura vigentes, sigue el [procedimiento de preproducción](PREPRODUCCION.md). Los conteos y hallazgos siguientes corresponden a la revisión anterior.

[Dictamen](README.md) · [Carga de datos](CARGA.md) · [Respaldo y restauración](RESPALDO.md)

**Procedimiento para una intervención futura y autorizada.** Los comandos se documentan para planificarla. Esta auditoría no ejecutó migraciones, seeders ni altas de usuarios. Una instalación limpia empieza en una base nueva e independiente. No reutilizar la de desarrollo, copiar un volcado con ejemplos ni intentar vaciar una existente.

## 1. Antes de abrir el sitio

1. Identificar responsable de instalación, responsable de datos y responsable de aprobar la apertura. Registrar versión del código, plan de recuperación y evidencia de un [ensayo de restauración](RESPALDO.md).
2. Pedir en el panel de alojamiento una base **nueva**, motor InnoDB, `utf8mb4` y `utf8mb4_unicode_ci`. Anotar el nombre efectivo con el prefijo del proveedor. Separar el usuario temporal para instalación del usuario habitual y de las cuentas de prueba. No conceder acceso a otros esquemas.
3. Validar la [matriz de compatibilidad](COMPATIBILIDAD.md) en una réplica de las condiciones del alojamiento. Con acceso de lectura al destino autorizado, ejecutar **solo A** de [validacion.sql](validacion.sql). Exigir nombre inequívoco, visibilidad completa del esquema y cero tablas, vistas, rutinas, eventos y disparadores. Si hay objetos o dudas sobre el destino, parar.
4. Preparar el código revisado con archivos de bloqueo, `composer install --no-dev --prefer-dist --optimize-autoloader` y los recursos de `npm ci` y `npm run build` en el entorno de construcción. Revisar scripts de Composer y evitar `composer setup` y el evento de creación de proyecto, pues incluyen migraciones. No incorporar cachés de otra instalación. Mantener deshabilitados acceso web, tareas y trabajadores hasta verificar el arranque.
5. Configurar de forma privada los valores siguientes. Comprobar el destino efectivo desde consola y servidor web sin imprimir secretos.

| Variables o ajuste | Decisión para la instalación |
|---|---|
| `APP_ENV`, `APP_DEBUG`, `APP_URL` | En el destino final usar `production`, `false` y la URL HTTPS aprobada. Ensayos con entorno y dominios separados. |
| `APP_KEY` | Generar una clave única con el mecanismo de Laravel, por ejemplo `php artisan key:generate` para un entorno nuevo sin clave. Resguardarla antes de cifrar datos. En recuperación se usa la original. |
| `DB_CONNECTION`, `DB_CHARSET`, `DB_COLLATION` | Perfil contrastado `mysql` con PDO MySQL hacia MariaDB, `utf8mb4`, `utf8mb4_unicode_ci`. Confirmar el dominio de reemplazos. |
| `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | Inyectar valores del proveedor por canal seguro. Revisar cualquier `DB_URL`, `DB_SOCKET` y configuración en caché que pueda cambiar el destino. Exigir transporte protegido si la conexión es remota. |
| `SESSION_DRIVER`, `CACHE_STORE`, `QUEUE_CONNECTION` | Si usan `database`, esperar a que existan las tablas y aislar sesiones, cachés y trabajadores por entorno. Confirmar ejecución de colas y correo. |
| `INVENTARIO_SEGUIMIENTO_UNIDADES`, `EDSON_VEHICULOS_HABILITADOS` | Ambos son falsos por defecto. Documentar la modalidad de inventario antes de la apertura. Mantener vehículos deshabilitados hasta resolver sus adjuntos. |

## 2. Construir y comprobar el esquema

1. Revisar el [registro M01–M81](MIGRACIONES.md) y la lista exacta de archivos del paquete. M48 elimina asociaciones si encuentra duplicados. **M50, M52 y M53 pueden retirar índices incluso durante una instalación en vacío.** Bajo la prohibición de esta auditoría no es admisible recorrer esa cadena. Tampoco usar una simulación de Artisan como garantía de ausencia de efectos.
2. En otra fase, solo con aprobación explícita del DDL histórico, probar primero en una base de ensayo vacía aislada. El comando normal de instalación es `php artisan migrate`, sin siembra acoplada y con un solo ejecutor. En un entorno marcado como producción conservar la confirmación interactiva. Si la política también prohíbe retirar índices en ese ensayo, detenerse y diseñar una línea base separada y revisada para instalaciones nuevas, con equivalencia de objetos, configuración y seguimiento de versiones. Esa alternativa aún no existe en este informe. No omitir archivos individuales ni alterar el historial.
3. Verificar `php artisan migrate:status` y bloques B y C de las consultas. Comparar identidades y definiciones con los CSV, no solo totales. Si hay errores o diferencias, preservar evidencia y aislar el destino. No reintentar en una base parcialmente construida sin diagnóstico.
4. Aceptar el esquema únicamente con el contrato de esta versión y los contenidos siguientes antes de arrancar cualquier proceso web.

### Contenido real observado inmediatamente después de migrar

| Tabla | Filas | Naturaleza |
|---|---:|---|
| `migrations` | 81 | Control de Laravel. El lote cambia según el número de ejecuciones. |
| `sistema_ajustes` | 1 | M57 crea `seguridad.mutex` para serializar cambios de seguridad. |
| `roles` | 1 | M60 crea Coordinador, ID 5 y ámbito 5 en vacío. En una actualización el ID puede ser mayor. |
| `sistema_permisos_rol` | 4 | M60 habilita `panel.consultar`, `flujo.inspecciones`, `flujo.consolidados` y `flujo.revisar` para ese rol. |
| `inspeccion_secciones` | 6 | Secciones de catálogo de M60. Revisar su correspondencia con la empresa. |
| `inspeccion_articulos` | 4 | Rótulos de reflectivos de M60, inactivos y sin producto en una base nueva. No representan existencias. |
| `motivos_asignacion` | 5 | M60 y M69. Desgaste y cambio por Energuate sin propuesta, robo en revisión, robo injustificado y cambio por daño con política proporcional. Validar con RR. HH. |
| `procesos_inspeccion` | 2 | M67 crea Cortes y Reconexión y Nuevos Suministros. Confirmar pertinencia y vigencia. |

Las restantes **80 tablas tienen cero filas** según conteos exactos en QA. Incluyen usuarios, colaboradores, proveedores, productos, inventarios, compras, facturas, inspecciones, custodias y movimientos. No hay operaciones ni personas de demostración en los avances revisados. Una vez que funcionen el acceso y las colas, tablas como sesiones, auditoría y caché podrán tener contenido legítimo.

## 3. Seeders y acceso seguro

| Seeder | Clasificación y efecto | Decisión |
|---|---|---|
| [RolesSeeder](../../database/seeders/RolesSeeder.php) | Obligatorio para el arranque estándar limpio. Hace `upsert` de cuatro ID y nombres. | Ejecutar explícitamente una vez después de migrar. Verificar previamente que solo existe la fila de coordinación esperada. No usar como reparación en una base poblada. Tanto el ID como el nombre son únicos y un conflicto puede modificar un rol existente. |
| [AdminSeeder](../../database/seeders/AdminSeeder.php) | Necesario para la primera cuenta en el procedimiento disponible. Opcional únicamente si ya existe una cuenta administrativa legítima verificada por otro proceso autorizado. | Validar la presencia del rol 1 y ausencia de cuentas inesperadas. Exige correo válido y contraseña robusta, almacena un hash y rechaza un correo ya registrado. No usarlo para cambiar credenciales. |
| [DatabaseSeeder](../../database/seeders/DatabaseSeeder.php) | Exclusivo de desarrollo o pruebas. Crea **una cuenta ficticia** mediante [UserFactory](../../database/factories/UserFactory.php). La llamada de diez usuarios está comentada. La fábrica incluye una contraseña de prueba previsible. | Excluir del despliegue. No llama a los dos seeders anteriores. Prohibir el comando genérico de siembra, las opciones de siembra automática y cualquier fábrica de prueba en producción. Aunque falten dependencias de desarrollo, no confiar en que la ejecución falle. |

No hay un cuarto seeder opcional de datos operativos. Los valores de empresa y los permisos adicionales se configuran desde la aplicación. No copiar usuarios, roles personalizados, secretos, colas ni registros de auditoría de la base de ensayo.

### Secuencia de acceso para el responsable autorizado

1. Usar `php artisan db:seed --class=RolesSeeder` únicamente tras cumplir las comprobaciones anteriores. Confirmar **cinco roles**. Los nombres históricos 1 Administrador, 2 Encargado, 3 Supervisor y 4 Consultas corresponden a los ámbitos Administrador, Operador, Supervisor y Recursos Humanos. [Role::ambito](../../app/Models/Role.php#L15) interpreta esos cuatro ID de forma especial. No reasignarlos ni identificar RR. HH. por el nombre.
2. Con configuración sin cachear, suministrar `ADMIN_BOOTSTRAP_EMAIL` y `ADMIN_BOOTSTRAP_PASSWORD` temporalmente al proceso por gestor de secretos. Usar un correo bajo control de la empresa y una clave aleatoria de al menos 16 caracteres con mayúsculas, minúsculas, números y símbolos. No pasarla como argumento, guardarla en el repositorio, imprimirla ni dejarla en registros. [Configuración de acceso](../../config/auth.php#L4).
3. Usar `php artisan db:seed --class=AdminSeeder`. Verificar una sola cuenta inicial, activa y con rol 1. Retirar ambos secretos de arranque del entorno antes de generar cualquier caché. Comprobar que la cuenta sea la prevista y entregar el acceso por canal privado.
4. Para constituir la autoridad de seguridad inicial, usar `php artisan sistema:superadministrador ID` sustituyendo ID por el identificador verificado. [El comando](../../app/Console/Commands/InicializarSuperadministrador.php) pide confirmación y contraseña actual oculta, comprueba que no haya otro superadministrador activo y registra el cambio bajo bloqueo. Confirmar la bitácora y un solo superadministrador activo. No promover por SQL.
5. Aplicar una lista explícita de pasos de despliegue. Como mejora futura, bloquear `DatabaseSeeder` fuera de pruebas y probar que un arranque autorizado nunca crea cuentas de ejemplo. Si aparece una cuenta imprevista, detener la apertura, aislar el entorno y revisar el origen. No borrarla automáticamente.

## 4. Configurar empresa y operación

1. Antes de crear historial operativo, inspecciones o consolidados, abrir el [asistente](../../routes/sistema.php#L30) con permiso de seguridad. [AsistenteController](../../app/Http/Controllers/Sistema/AsistenteController.php#L36) condiciona su disponibilidad al estado inicial.
2. Completar identidad, razón social, país, moneda y zona horaria. Validar logo, región activa y bodega principal activa. Configurar el responsable central autorizado para compras y consolidados cuando corresponda. Revisar parámetros de uso y referencia económica y finalizar el asistente.
3. Completar regiones, bodegas y usuarios conforme al [orden de carga](CARGA.md). Verificar permisos individuales, principales, asociaciones adicionales y responsables por proceso. Vincular productos reales a los artículos de inspección y revisar motivos. Los cuatro rótulos sin producto no se activan automáticamente al cargar productos después de M60.
4. Validar en el entorno equivalente apertura de sesión, alcances permitidos y denegados, búsquedas, una inspección por proceso, consolidación, recepción parcial, salida, devolución y reimpresión. En el destino definitivo exigir conciliación y aprobación antes de abrir operaciones. Retirar las credenciales de instalación y usar la cuenta ordinaria. Registrar la versión aprobada y su respaldo.
