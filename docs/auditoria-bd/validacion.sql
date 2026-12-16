-- Edson-REP. Consultas independientes para MariaDB con acceso de lectura.
-- Seleccionar exclusivamente una base de prueba identificada y verificar su nombre.
-- En una base nueva usar solo A. B a E requieren las 81 migraciones terminadas.
-- No difundir identificadores de entorno ni resultados de una carga real.

-- A. Antes de instalar, comprobar identidad, cotejamiento y ausencia de objetos.
SELECT DATABASE() AS destino, VERSION() AS motor, @@innodb_page_size AS pagina,
       @@sql_mode AS modo, @@tx_isolation AS aislamiento, @@time_zone AS zona,
       @@character_set_database AS caracteres, @@collation_database AS cotejamiento,
       @@foreign_key_checks AS validar_fk, @@unique_checks AS validar_unicidad;
SELECT (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()) AS tablas_y_vistas,
       (SELECT COUNT(*) FROM information_schema.routines WHERE routine_schema=DATABASE()) AS rutinas,
       (SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema=DATABASE()) AS disparadores,
       (SELECT COUNT(*) FROM information_schema.events WHERE event_schema=DATABASE()) AS eventos;
SELECT JSON_VALID('[1,2]') AS json_valido, JSON_CONTAINS('[1,2]', '2') AS contiene,
       CONVERT('Región' USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE '%region%' ESCAPE '!' AS busqueda;

-- B. En el esquema de referencia, 88 tablas, 745 columnas, 185 FK simples y 23 CHECK.
SELECT engine, row_format, table_collation, COUNT(*) AS tablas
FROM information_schema.tables WHERE table_schema=DATABASE() AND table_type='BASE TABLE'
GROUP BY engine, row_format, table_collation;
SELECT COUNT(*) AS columnas FROM information_schema.columns WHERE table_schema=DATABASE();
SELECT constraint_type, COUNT(*) AS restricciones FROM information_schema.table_constraints
WHERE constraint_schema=DATABASE() GROUP BY constraint_type;
SELECT update_rule, delete_rule, COUNT(*) AS relaciones FROM information_schema.referential_constraints
WHERE constraint_schema=DATABASE() GROUP BY update_rule, delete_rule;
SELECT COUNT(*) AS indices FROM (
    SELECT DISTINCT table_name, index_name FROM information_schema.statistics WHERE table_schema=DATABASE()
) AS indices_por_tabla;
SELECT COUNT(*) AS ejecutadas, COUNT(DISTINCT migration) AS distintas, MAX(batch) AS ultimo_lote FROM migrations;
-- Para cotejo por orden, comparar con M01 a M81. Los lotes pueden diferir.
SELECT migration FROM migrations ORDER BY id;
SELECT table_name, index_name, non_unique, GROUP_CONCAT(column_name ORDER BY seq_in_index) AS columnas
FROM information_schema.statistics
WHERE table_schema=DATABASE() AND table_name IN
    ('inventarios','almacenista_supervisores','region_proceso_coordinador','consolidado_inspeccion')
GROUP BY table_name, index_name, non_unique ORDER BY table_name, index_name;
SELECT table_name, column_name, referenced_table_name, referenced_column_name
FROM information_schema.key_column_usage
WHERE table_schema=DATABASE() AND referenced_table_name IS NOT NULL
  AND table_name IN ('region_proceso_coordinador','operacion_detalles','inventarios','almacenista_supervisores')
ORDER BY table_name, column_name;
SELECT table_name, column_name, column_type, is_nullable FROM information_schema.columns
WHERE table_schema=DATABASE() AND (table_name,column_name) IN (
    ('asignacion_movimientos','tipo'),('compras','fecha_compra'),('compra_detalle_consolidado','stock_previo'),
    ('inventario_lotes_operativos','valor_referencia'),('asignaciones_inventarios','costo_unitario'),
    ('compra_detalles','precio_unitario'),('inventario_existencias','valor_referencia')
) ORDER BY table_name, column_name;

-- C. Antes de seeders, un solo rol de ámbito 5, cuatro permisos y cero usuarios.
SELECT id, nombre, ambito_operativo, activo FROM roles ORDER BY id;
SELECT role_id, permiso, permitido FROM sistema_permisos_rol ORDER BY role_id, permiso;
SELECT (SELECT COUNT(*) FROM sistema_ajustes WHERE clave='seguridad.mutex') AS mutex,
       (SELECT COUNT(*) FROM inspeccion_secciones) AS secciones,
       (SELECT COUNT(*) FROM inspeccion_articulos) AS articulos,
       (SELECT COUNT(*) FROM inspeccion_articulos WHERE activo=0 AND producto_codigo IS NULL) AS sin_vincular,
       (SELECT COUNT(*) FROM motivos_asignacion) AS motivos,
       (SELECT COUNT(*) FROM procesos_inspeccion) AS procesos;
SELECT codigo, politica, activo FROM motivos_asignacion ORDER BY codigo;
SELECT nombre, activo FROM procesos_inspeccion ORDER BY nombre;
SELECT (SELECT COUNT(*) FROM users) AS usuarios,
       (SELECT COUNT(*) FROM users WHERE name='Test User') AS revisar_usuario_de_prueba,
       (SELECT COUNT(*) FROM sistema_superadministradores WHERE activo=1) AS super_activos,
       (SELECT COUNT(*) FROM colaboradores) AS colaboradores, (SELECT COUNT(*) FROM productos) AS productos,
       (SELECT COUNT(*) FROM inspecciones) AS inspecciones, (SELECT COUNT(*) FROM consolidados) AS consolidados,
       (SELECT COUNT(*) FROM compras) AS compras, (SELECT COUNT(*) FROM compra_recepciones) AS recepciones,
       (SELECT COUNT(*) FROM inventarios) AS saldos, (SELECT COUNT(*) FROM movimientos) AS movimientos,
       (SELECT COUNT(*) FROM asignaciones_inventarios) AS custodias;

-- D. Después de la configuración. Las combinaciones válidas de negocio las define la empresa.
SELECT (SELECT COUNT(*) FROM regiones WHERE activa=1) AS regiones_activas,
       (SELECT COUNT(*) FROM procesos_inspeccion WHERE activo=1) AS procesos_activos,
       (SELECT COUNT(*) FROM bodegas WHERE activo=1 AND tipo='Principal') AS principales_activas,
       (SELECT COUNT(*) FROM inspeccion_articulos WHERE activo=1) AS articulos_activos;
SELECT COUNT(*) AS articulos_activos_sin_producto_activo
FROM inspeccion_articulos a LEFT JOIN productos p ON p.codigo=a.producto_codigo
WHERE a.activo=1 AND (p.codigo IS NULL OR p.activo=0);
-- Esta consulta también puede aplicarse antes de M48 si existe el pivote de M46.
SELECT COUNT(*) AS supervisores_con_varios_vinculos FROM (
    SELECT supervisor_id FROM almacenista_supervisores GROUP BY supervisor_id HAVING COUNT(*)>1
) AS repetidos;
-- Control estructural, sin sustituir la verificación de permisos efectivos en Laravel.
SELECT COUNT(*) AS combinaciones_activas, COALESCE(SUM(CASE
    WHEN u.id IS NULL OR u.acceso_activo<>1 OR r.id IS NULL OR r.activo<>1
         OR r.id IN (1,2,3,4) OR COALESCE(r.ambito_operativo,0)<>5
         OR (NOT (u.id <=> g.coordinador_id) AND a.user_id IS NULL)
    THEN 1 ELSE 0 END),0) AS revisar_responsable
FROM regiones g CROSS JOIN procesos_inspeccion p
LEFT JOIN region_proceso_coordinador x ON x.region_id=g.id AND x.proceso_id=p.id
LEFT JOIN users u ON u.id=COALESCE(x.coordinador_id,g.coordinador_id)
LEFT JOIN roles r ON r.id=u.role_id
LEFT JOIN region_coordinador_operativo a ON a.region_id=g.id AND a.user_id=u.id
WHERE g.activa=1 AND p.activo=1;
SELECT COUNT(*) AS excepciones_en_catalogos_inactivos FROM region_proceso_coordinador x
JOIN regiones g ON g.id=x.region_id JOIN procesos_inspeccion p ON p.id=x.proceso_id
WHERE g.activa=0 OR p.activo=0;
SELECT COUNT(*) AS fotos_para_revisar FROM inspeccion_fotos f LEFT JOIN productos p ON p.codigo=f.producto_codigo
WHERE (f.inspeccion_id IS NULL)=(f.consolidado_necesidad_id IS NULL)
   OR (f.producto_codigo IS NOT NULL AND p.codigo IS NULL);
SELECT COUNT(*) AS alertas_con_codigo_sin_maestro FROM alertas_reemplazos_rrhh a
LEFT JOIN productos p ON p.codigo=a.producto_codigo LEFT JOIN colaboradores c ON c.codigo=a.colaborador_codigo
WHERE (a.producto_codigo IS NOT NULL AND p.codigo IS NULL) OR (a.colaborador_codigo IS NOT NULL AND c.codigo IS NULL);

-- E. Después de la apertura. Evaluar solo la modalidad de detalle vigente.
-- Comparar ambas diferencias por separado. Nunca sumar unidades y lotes al saldo.
SELECT COUNT(*) AS claves, COALESCE(SUM(filas>1),0) AS saldos_duplicados,
       COALESCE(SUM(saldo<>lotes),0) AS diferencias_modo_lotes,
       COALESCE(SUM(saldo<>unidades),0) AS diferencias_modo_unidades
FROM (
    SELECT bodega_id, producto_codigo, condicion, SUM(f) AS filas, SUM(s) AS saldo, SUM(l) AS lotes, SUM(u) AS unidades
    FROM (
        SELECT bodega_id, producto_codigo, stock_tipo AS condicion, 1 AS f, cantidad AS s, 0 AS l, 0 AS u
        FROM inventarios WHERE stock_tipo IN ('nuevo','usado')
        UNION ALL
        SELECT bodega_id, producto_codigo, stock_tipo, 0, 0, cantidad, 0
        FROM inventario_lotes_operativos WHERE stock_tipo IN ('nuevo','usado')
        UNION ALL
        SELECT bodega_id, producto_codigo, condicion, 0, 0, 0, 1
        FROM inventario_existencias WHERE condicion IN ('nuevo','usado')
    ) AS detalle GROUP BY bodega_id, producto_codigo, condicion
) AS conciliacion;
SELECT COUNT(*) AS unidades_con_varias_custodias FROM (
    SELECT inventario_existencia_id FROM asignacion_periodos WHERE devuelto_en IS NULL
    GROUP BY inventario_existencia_id HAVING COUNT(*)>1
) AS abiertas;
SELECT COUNT(*) AS verificar_fechas_o_unidades FROM asignacion_periodos p
JOIN inventario_existencias e ON e.id=p.inventario_existencia_id
JOIN asignaciones_inventarios a ON a.id=p.asignacion_inventario_id
WHERE p.devuelto_en<p.asignado_en OR a.producto_codigo<>e.producto_codigo
   OR (p.devuelto_en IS NULL AND e.condicion IN ('nuevo','usado'));
SELECT COUNT(*) AS precios_fuera_del_rango_de_custodia FROM compra_detalles
WHERE precio_unitario>99999999.99 OR precio_unitario<0;
SELECT COUNT(*) AS recepciones_por_revisar FROM compra_detalles d
LEFT JOIN (SELECT compra_detalle_id, SUM(cantidad) AS total FROM compra_recepciones GROUP BY compra_detalle_id) r
       ON r.compra_detalle_id=d.id
WHERE d.cantidad_recibida IS NOT NULL AND (d.cantidad_recibida>d.cantidad OR d.cantidad_recibida<>COALESCE(r.total,0));
SELECT COUNT(*) AS movimientos_de_recepcion_por_revisar FROM compra_recepciones r
JOIN compra_detalles d ON d.id=r.compra_detalle_id JOIN compras c ON c.id=d.compra_id
JOIN movimientos m ON m.id=r.movimiento_id
WHERE m.tipo_movimiento<>'Entrada' OR m.producto_codigo<>d.producto_codigo
   OR m.cantidad<>r.cantidad OR NOT (m.bodega_destino_id <=> c.bodega_id);
SELECT COUNT(*) AS detalles_sobredistribuidos FROM (
    SELECT d.id FROM compra_detalles d JOIN compra_detalle_consolidado x ON x.compra_detalle_id=d.id
    JOIN consolidado_lineas l ON l.id=x.consolidado_linea_id
    GROUP BY d.id, d.cantidad HAVING SUM(x.cantidad)>d.cantidad OR SUM(l.producto_codigo<>d.producto_codigo)>0
) AS distribucion;

-- F. Genera texto de consultas de lectura para las 185 FK simples de este esquema.
-- Revisar las sentencias resultantes antes de usarlas. No es un generador para FK compuestas.
SELECT CONCAT('SELECT ''', constraint_name, ''' AS relacion, COUNT(*) AS huerfanos FROM `',
              table_name, '` h LEFT JOIN `', referenced_table_name, '` p ON h.`', column_name,
              '`=p.`', referenced_column_name, '` WHERE h.`', column_name,
              '` IS NOT NULL AND p.`', referenced_column_name, '` IS NULL;') AS control_fk
FROM information_schema.key_column_usage
WHERE table_schema=DATABASE() AND referenced_table_schema=DATABASE()
  AND constraint_name REGEXP '^[a-zA-Z0-9_]+$' AND table_name REGEXP '^[a-zA-Z0-9_]+$'
  AND referenced_table_name REGEXP '^[a-zA-Z0-9_]+$' AND column_name REGEXP '^[a-zA-Z0-9_]+$'
  AND referenced_column_name REGEXP '^[a-zA-Z0-9_]+$'
ORDER BY table_name, constraint_name;

-- G. Genera el texto del conteo exacto para cada tabla. No usar estimaciones de InnoDB.
-- Revisar los nombres con tablas.csv y ejecutar únicamente en la copia autorizada.
SELECT CONCAT('SELECT ''', table_name, ''' AS tabla, COUNT(*) AS filas FROM `', table_name, '`;') AS control_tabla
FROM information_schema.tables
WHERE table_schema=DATABASE() AND table_type='BASE TABLE' AND table_name REGEXP '^[a-zA-Z0-9_]+$'
ORDER BY table_name;
