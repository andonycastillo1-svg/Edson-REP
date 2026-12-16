# Respaldo, recuperación y seguridad de la instalación

[Dictamen](README.md) · [Instalación](INSTALACION.md) · [Conciliación](CARGA.md)

Procedimiento propuesto para ejecución posterior por personal autorizado. La auditoría no realizó copias de datos reales, restauraciones ni cambios de configuración.

## 1. Accesos y protección del entorno

| Identidad | Alcance recomendado |
|---|---|
| Auditoría | Lectura de objetos y metadatos necesarios solo en la copia autorizada. Sin permisos para modificar estructuras o filas. Registrar resúmenes sin datos personales. |
| Instalación | Cuenta temporal limitada a la nueva base. Revisar las necesidades de creación, alteración, índices, referencias y operaciones de datos de cada migración. Validar el detalle con el proveedor. No conceder privilegios globales. Si el plan impide el procedimiento, detener la instalación. |
| Aplicación | Cuenta separada por entorno, limitada al esquema y a las operaciones de lectura y escritura necesarias, incluidas sesiones, caché, colas y pivotes. Sin administración de usuarios, concesión de permisos, cambios de esquema ni acceso a archivos del servidor SQL. Ajustar por tabla si el proveedor lo permite. |
| Respaldo y recuperación | Lectura necesaria para la copia. Restauración con otra identidad temporal sobre un destino nuevo y aislado. Separar aprobación de recuperación y ejecución. Revocar accesos temporales al concluir. |

- Servir únicamente el directorio `public` de Laravel. Impedir acceso web a `.env`, `.git`, registros, caché de configuración, archivos de respaldo y almacenamiento privado. Dar escritura al proceso web solo donde sea necesario. Evitar permisos globales de escritura.
- Separar claves y credenciales por entorno. Inyectar secretos con permisos restringidos y rotar credenciales del instalador. Conservar `APP_KEY` de forma recuperable y cifrada, separada de los archivos. [ExcelAsignaciones](../../app/Services/ExcelAsignaciones.php#L261) utiliza la clave para la integridad de referencias. Generar otra al restaurar puede invalidar datos y enlaces existentes.
- Publicar con HTTPS, sesiones protegidas y `APP_DEBUG=false`. Probar una respuesta de error en ensayo. El visitante no debe recibir trazas, consultas, rutas internas ni datos de personas. Proteger y rotar registros. Alertar ante fallos repetidos, interbloqueos, pérdida de acceso a documentos o falta de espacio sin registrar credenciales.
- [DocumentoPrivado](../../app/Services/DocumentoPrivado.php#L24) resuelve primero el disco `documentos` y luego `public` para archivos históricos. Revisar [las rutas físicas](../../config/filesystems.php). Asegurar que no se pueda acceder a evidencia histórica por una URL directa fuera del flujo autorizado. No publicar todo el almacenamiento con un enlace sin verificarlo.

## 2. Copia antes del despliegue y antes de cada carga

1. Acordar qué pérdida de información y tiempo de recuperación son tolerables, frecuencia, retención y responsables. Confirmar en HostGator disponibilidad de exportación, restauración, límites del panel, tamaño máximo, espacio libre y recuperación a un punto en el tiempo. No dar por hecho que el plan guarda versiones de todos los adjuntos.
2. Inventariar el código y sus archivos de bloqueo, base de origen, archivos privados, adjuntos históricos y ajustes de entorno. Preservar las fuentes reales recibidas con su acta de corte en un repositorio restringido. Si se parte de cero, respaldar el estado configurado antes de la primera carga y repetir después de cada lote aceptado.
3. En una ventana acordada, detener escrituras web, tareas programadas, procesos de importación y trabajadores. Esperar el cierre de transacciones en curso. Registrar hora, zona, versión y último lote. Evitar cambios de esquema durante la copia.
4. Usar una instantánea consistente del proveedor o una exportación lógica compatible con MariaDB que incluya estructura, índices, restricciones y filas. Para InnoDB preferir una sola transacción con lectura incremental. Excluir instrucciones de eliminación y recreación forzada, cambios de base y definiciones de usuarios. Revisar el contenido antes de aceptar la copia. Incluir cualquier objeto adicional legítimo del destino si se detecta.
5. Copiar en el mismo corte `storage/app/private/documentos`, archivos heredados de `storage/app/public` y cualquier otro disco configurado que contenga evidencia. Incluir facturas, hojas firmadas, fotografías, devoluciones, formatos y logos. Guardar también la versión exacta de la aplicación, configuración protegida y referencia a las claves del gestor de secretos.
6. Crear un manifiesto protegido con fecha, versión, zona, tamaños, huellas SHA-256, conteos por tabla, lotes, saldos por condición, custodias y número de archivos. Comprobar finalización, legibilidad y coincidencia. Cifrar, conservar una copia fuera del alojamiento con acceso independiente y otra protegida contra modificaciones. No adjuntar volcados, claves ni documentos al PR.
7. Ensayar restauración antes de autorizar el cambio. Registrar duración y resultados frente a los objetivos acordados. Una exportación sin ensayo de recuperación deja pendiente la autorización.

## 3. Emergencia y ensayo de restauración

1. Si fallan las migraciones, se detectan saldos o permisos incorrectos o faltan documentos, suspender la apertura o detener nuevas escrituras. Preservar el estado afectado, la bitácora y las operaciones desde el último respaldo. No sobrescribir la única copia ni aplicar reversiones históricas a ciegas.
2. Elegir un corte consistente aprobado por el responsable. Verificar huellas y construir una base **distinta y vacía** con versión y cotejamiento compatibles. Preparar almacenamiento separado. Mantener aislados correo, colas, integraciones y acceso público para evitar notificaciones, duplicación de trabajos o movimientos.
3. Restaurar con la herramienta del proveedor o un cliente compatible, tras revisar el contenido y destino. Recuperar la base completa, incluida `migrations`, y los archivos correspondientes al mismo instante. Recuperar el código compatible y la clave original por canal privado. No volver a sembrar roles o administradores ni volver a importar el archivo de apertura.
4. Comprobar el manifiesto y comparar el esquema con la versión respaldada. Para esta versión usar [validacion.sql](validacion.sql), revisar integridad referencial, reglas regionales, historial, importes y [saldos por modalidad](CARGA.md). Comparar el listado de rutas con los archivos y abrir una muestra autorizada de cada tipo. Verificar también que el acceso anónimo y fuera de alcance sea denegado.
5. Revisar sesiones restauradas, trabajos pendientes, archivos temporales y efectos externos antes de reactivarlos. Conciliar las operaciones posteriores al corte una a una por su identificador y con evidencia aprobada. No ejecutar de nuevo una cola completa ni ignorar la diferencia entre la hora de la copia y el incidente.
6. Solo con conformidad de los responsables, pasar al destino recuperado, mantener el anterior aislado, habilitar gradualmente web y trabajadores y vigilar errores y diferencias. Si una comprobación falla, conservar ambos estados y repetir en otro destino aislado. Registrar hora efectiva, datos pendientes, accesos temporales retirados y resultado del incidente.
