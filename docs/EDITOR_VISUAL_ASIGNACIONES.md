# Editor visual de documentos

## Decisión de diseño

Se conserva Dompdf y el registro de versiones actual. La hoja usa bloques en flujo vertical, en orden de lectura. La alineación y el ancho determinan la posición horizontal. La altura depende del contenido. Así una tabla que crece desplaza el resto de la hoja. Un lienzo con coordenadas libres, capas superpuestas o tablas anidadas editables requeriría otro sistema de composición y queda fuera de esta fase.

El diseño se guarda como datos estructurados en la clave `visual` de la configuración publicada. Solo admite bloques, propiedades y fuentes del catálogo. No interpreta HTML, CSS, expresiones ni rutas introducidas por el usuario. El borrador personal se guarda en `sistema_ajustes` por separado. No se necesitan migraciones.

## Hojas operativas

1. Como superadministrador, abre **Configuración del sistema → Plantillas de documentos** y selecciona **Editor visual** en Asignación, Traslado o Devolución.
2. Arrastra un elemento hasta la posición deseada o pulsa para añadirlo. Selecciónalo en la hoja. Puedes cambiar su orden con las flechas y ajustar el ancho con el tirador o el control de propiedades.
3. Ajusta los márgenes de la hoja, tipografía, alineación, borde, relleno y separación. Activa **Nueva página antes** para separar secciones. Los valores en puntos usan 72 puntos por pulgada.
4. Guarda tu borrador para continuar después. Si alguien publica otra versión, revisa la nueva base antes de recuperar tu diseño.
5. En **Escenario PDF**, prueba una fila, varias páginas o datos vacíos. La vista PDF de Dompdf muestra la paginación definitiva.
6. Pulsa **Publicar versión** para validar el diseño. Corrige los problemas indicados y confirma con tu contraseña. Las nuevas emisiones toman esa versión y las hojas ya emitidas mantienen la suya.

El diseño hereda campos opcionales, textos y logotipo de la plantilla base. Los bloques de datos del registro, productos y firmas son necesarios para publicar las hojas operativas. Para volver al diseño anterior usa **Plantilla clásica** y publica el formulario tradicional, o restaura una versión desde el historial. Ninguna acción cambia el inventario.

## Campos, tablas y firmas

- En **Datos dinámicos**, elige un origen y un campo. El catálogo se limita a la empresa, el registro asociado y los datos autorizados del colaborador cuando corresponda. Los documentos operativos toman los valores del registro que se está imprimiendo. Puedes personalizar las etiquetas, usar los formatos compatibles y omitir el bloque cuando el valor esté vacío.
- Activa **Configurar columnas** en Productos para ordenar columnas y editar encabezados y formatos. Los datos obligatorios se conservan. En las bajas, la tabla incluye siempre la clasificación y la referencia de RR. HH. La plantilla base determina si se dispone de costos, vida útil y fechas opcionales.
- En **Cuadros de firmas**, elige la distribución, las etiquetas y los campos impresos. Los espacios de fecha, firma y DPI están preparados para completarse en el documento. Ajusta la altura para firmar y el espacio entre líneas.
- Usa **Copiar a borrador** junto a una versión para trabajar con su configuración. La copia sustituye tu borrador personal de ese documento. **Restaurar y publicar** crea una versión vigente a partir de la seleccionada.

## Documentos personalizados

1. Pulsa **+ Crear documento** y registra su nombre, descripción y tamaño de página. Puedes usar Carta, A4 u Oficio (Legal).
2. Agrega los bloques necesarios. Los campos dinámicos admiten datos empresariales, el usuario emisor y datos básicos de un colaborador. Los campos del colaborador requieren su código al generar el PDF y el permiso de consulta de colaboradores.
3. Guarda un borrador o revisa el PDF de muestra. Puedes usar una tabla dinámica con campos de la emisión o una tabla de texto. Para las tablas de texto, escribe los encabezados en la primera fila y separa cada columna con `|`. Las imágenes PNG y JPEG se ajustan al bloque.
4. Publica el diseño con tu contraseña y usa **Generar y descargar PDF**. El historial conserva la versión y los datos utilizados en cada emisión.
5. Desde el detalle puedes cambiar los datos del documento, duplicar el diseño como borrador, desactivarlo o volver a activarlo. El borrado está disponible hasta que exista una versión publicada o una emisión.

Los datos de cada documento y sus borradores se registran en `sistema_ajustes`. El editor conserva las versiones en `documento_formatos` y fija sus valores dinámicos en `documento_versiones_emitidas` al emitir un PDF. Las consultas de colaboradores pasan por el permiso operativo al emitir y al descargar. El catálogo de campos y bloques es fijo.
