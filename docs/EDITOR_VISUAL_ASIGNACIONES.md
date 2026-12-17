# Editor visual de asignaciones · Fase 1

## Decisión de diseño

Se conserva Dompdf y el registro de versiones actual. La hoja usa bloques en flujo vertical, en orden de lectura. La alineación y el ancho determinan la posición horizontal. La altura depende del contenido. Así una tabla que crece desplaza el resto de la hoja. Un lienzo con coordenadas libres, capas superpuestas o tablas anidadas editables requeriría otro sistema de composición y queda fuera de esta fase.

El diseño se guarda como datos estructurados en la clave `visual` de la configuración publicada. Solo admite bloques, propiedades y fuentes del catálogo. No interpreta HTML, CSS, expresiones ni rutas introducidas por el usuario. El borrador personal se guarda en `sistema_ajustes` por separado. No se necesitan migraciones.

## Uso

1. Como superadministrador, abre **Configuración del sistema → Plantillas de documentos → Asignación → Editor visual**.
2. Arrastra un elemento hasta la posición deseada o pulsa para añadirlo. Selecciónalo en la hoja. Puedes cambiar su orden con las flechas y ajustar el ancho con el tirador o el control de propiedades.
3. Ajusta los márgenes de la hoja, tipografía, alineación, borde, relleno y separación. Activa **Nueva página antes** para separar secciones. Los valores en puntos usan 72 puntos por pulgada.
4. Guarda tu borrador para continuar después. Si alguien publica otra versión, revisa la nueva base antes de recuperar tu diseño.
5. Comprueba el PDF con datos ficticios y varias cantidades de productos. El lienzo orienta la edición. La referencia para imprimir es la vista PDF de Dompdf, ya que las métricas de fuentes del navegador pueden variar.
6. Confirma con tu contraseña para publicar. Las nuevas emisiones toman esa versión y la identidad correspondiente. Las hojas ya emitidas mantienen su versión.

El diseño hereda campos opcionales, textos y logotipo de la plantilla base. Los bloques de colaborador, productos y firmas son necesarios para publicar. Para volver al diseño anterior usa **Plantilla clásica** y publica el formulario tradicional, o restaura una versión desde el historial. Ninguna acción cambia el inventario.
