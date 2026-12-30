-- Verificar primero el destino. Ejecutar la segunda consulta solo si el
-- esquema ya contiene la columna opcional aprobada. Todo es solo lectura.
START TRANSACTION READ ONLY;
SELECT DATABASE() AS esquema, CURRENT_USER() AS cuenta_sql, VERSION() AS mariadb;
SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_v2_permission_grants'
  AND COLUMN_NAME='technical_workplace_id';
SELECT id_usuario, estaciones, departamentos_localidades
FROM tb_multiestacion_usuario WHERE id_usuario=496 AND activo=1;
ROLLBACK;

-- Lectura posterior a la instalación aprobada de la columna.
START TRANSACTION READ ONLY;
SELECT g.permission_key, g.principal_type, g.principal_id, g.technical_workplace_id AS localidad,
    l.localidad AS nombre, g.active, g.granted, g.valid_from_utc, g.valid_until_utc, g.updated_by_user_id
FROM op_rh_v2_permission_grants g
LEFT JOIN op_rh_localidades l ON l.id=g.technical_workplace_id
WHERE g.principal_type='USER' AND g.principal_id=496
  AND g.permission_key IN ('checador.asistencia.remota.configuracion_tecnica','checador.configuracion.asistencia.inicializar');

SELECT id, actor_portal_user_id, workplace_id, permission_key, action, created_at_utc,
    JSON_UNQUOTE(JSON_EXTRACT(permission_change_json, '$.reason')) AS motivo
FROM op_rh_v2_m11_configuration_audit
WHERE entity_type='CHECADOR_PERMISSION'
  AND JSON_UNQUOTE(JSON_EXTRACT(permission_change_json, '$.principal_type'))='USER'
  AND JSON_UNQUOTE(JSON_EXTRACT(permission_change_json, '$.principal_id'))='496'
  AND permission_key IN ('checador.asistencia.remota.configuracion_tecnica','checador.configuracion.asistencia.inicializar')
ORDER BY id DESC;
ROLLBACK;
