-- PROD-SYS-04A — preflight de solo lectura para ejecutar después desde Plesk.
-- No imprime identificadores personales ni credenciales. No contiene escrituras.
-- Ejecutar únicamente en admongas_portal y detenerse si la primera fila no
-- confirma el servidor productivo esperado o si faltan objetos requeridos.

USE `admongas_portal`;
START TRANSACTION READ ONLY;

SELECT DATABASE() AS selected_schema,
       VERSION() AS mariadb_version,
       @@hostname AS server_hostname,
       @@server_id AS server_id;

SELECT table_name, engine
FROM information_schema.tables
WHERE table_schema = DATABASE()
  AND table_name IN (
      'modulos', 'roles_modulos', 'usuarios_modulos', 'tb_usuarios', 'tb_puestos',
      'tb_modulos_config', 'tb_multiestacion_usuario', 'tb_multiestacion_puesto',
      'op_rh_localidades', 'op_rh_personal', 'op_rh_personal_localidad_version',
      'op_rh_v2_permission_grants', 'op_rh_v2_m11_configuration_audit',
      'op_rh_v2_localidades_zonas_horarias', 'op_rh_checador_periodicidad_version',
      'op_rh_v2_attendance_policy_versions', 'op_rh_v2_dispositivos',
      'op_rh_v2_dispositivo_credenciales', 'op_rh_v2_device_biometric_grants',
      'op_rh_v2_device_link_tokens'
  )
ORDER BY table_name;

-- ACL general del panel: conteos agregados, sin IDs de cuentas.
SELECT
    (SELECT COUNT(*) FROM modulos WHERE clave = 'configuracion-checador-capacidades') AS module_rows,
    (SELECT COUNT(*) FROM modulos WHERE clave = 'configuracion-checador-capacidades' AND activo = 1) AS active_module_rows,
    (SELECT COUNT(*) FROM roles_modulos rm JOIN modulos m ON m.id = rm.modulo_id
      WHERE m.clave = 'configuracion-checador-capacidades') AS position_acl_rows,
    (SELECT COUNT(*) FROM usuarios_modulos um JOIN modulos m ON m.id = um.modulo_id
      WHERE m.clave = 'configuracion-checador-capacidades') AS user_override_rows;

-- Cuántas cuentas activas ajenas al puesto Sistemas tienen lectura y edición
-- efectivas del panel según la precedencia individual sobre puesto de Portal3.
-- El resultado es solo un conteo; alcance Checador debe confirmarse en la UI.
SELECT COUNT(DISTINCT u.id) AS independent_panel_admin_count
FROM tb_usuarios u
JOIN tb_puestos p ON p.id = u.id_puesto AND p.estatus = 0
JOIN modulos m ON m.clave = 'configuracion-checador-capacidades' AND m.activo = 1
LEFT JOIN usuarios_modulos um ON um.usuario_id = u.id AND um.modulo_id = m.id
LEFT JOIN roles_modulos rm ON rm.puesto_id = u.id_puesto AND rm.modulo_id = m.id
WHERE u.estatus = 0
  AND u.id_puesto <> 25
  AND (CASE WHEN um.id IS NULL THEN COALESCE(rm.leer, 0) ELSE um.leer END) = 1
  AND (CASE WHEN um.id IS NULL THEN COALESCE(rm.editar, 0) ELSE um.editar END) = 1;

-- Alcance explícito de selector y multiestación, únicamente conteos.
SELECT
    COUNT(*) AS active_checador_config_rows,
    SUM(CASE WHEN allow_all = 0
               AND tipo = 'stations_and_departments'
               AND tipo_departamento = 'localidades'
               AND JSON_VALID(estaciones_soportadas) = 1
               AND JSON_LENGTH(estaciones_soportadas) > 0
               AND JSON_VALID(departamentos_soportados) = 1
               AND JSON_LENGTH(departamentos_soportados) > 0
             THEN 1 ELSE 0 END) AS explicit_scope_config_rows
FROM tb_modulos_config
WHERE modulo_key = 'checador' AND activo = 1;

SELECT
    COUNT(*) AS active_user_scope_rows,
    SUM(CASE WHEN JSON_VALID(estaciones) = 1 AND JSON_LENGTH(estaciones) > 0 THEN 1 ELSE 0 END) AS nonempty_user_station_scope_rows
FROM tb_multiestacion_usuario
WHERE activo = 1;

SELECT
    COUNT(*) AS active_position_scope_rows,
    SUM(CASE WHEN JSON_VALID(estaciones) = 1 AND JSON_LENGTH(estaciones) > 0 THEN 1 ELSE 0 END) AS nonempty_position_station_scope_rows
FROM tb_multiestacion_puesto
WHERE activo = 1;

-- Concesiones activas de entrada de Sistemas, por tipo de principal y estado.
-- La consulta no revela los IDs de personas ni reemplaza el servicio efectivo.
SELECT principal_type, active, granted,
       SUM(CASE WHEN valid_from_utc IS NULL OR valid_from_utc <= UTC_TIMESTAMP(6) THEN 1 ELSE 0 END) AS started_rows,
       SUM(CASE WHEN valid_until_utc IS NULL OR valid_until_utc > UTC_TIMESTAMP(6) THEN 1 ELSE 0 END) AS unexpired_rows,
       COUNT(*) AS grant_rows
FROM op_rh_v2_permission_grants
WHERE permission_key = 'checador.sistemas.consultar'
GROUP BY principal_type, active, granted
ORDER BY principal_type, active, granted;

-- Unicidad y actividad del mapeo de Esmegas; solo se devuelven conteos.
SELECT
    COUNT(*) AS matching_station_rows,
    SUM(CASE WHEN e.estatus = 0 THEN 1 ELSE 0 END) AS active_station_rows,
    COUNT(DISTINCT e.numlista) AS distinct_station_numlista,
    (SELECT COUNT(*) FROM op_rh_localidades l
      WHERE l.numlista IN (SELECT e2.numlista FROM tb_estaciones e2
                            WHERE LOWER(TRIM(e2.nombre)) = 'esmegas')) AS matching_workplace_rows
FROM tb_estaciones e
WHERE LOWER(TRIM(e.nombre)) = 'esmegas';

-- Dependencias que requieren lectura completa del estado de la estación.
-- No declarar una estación lista únicamente porque estos conteos sean mayores
-- que cero; los intervalos, identidad, vigencia y conflictos deben resolverse
-- por los servicios institucionales correspondientes.
SELECT
    (SELECT COUNT(*) FROM op_rh_personal p JOIN tb_estaciones e ON e.id = p.id_estacion
      WHERE LOWER(TRIM(e.nombre)) = 'esmegas' AND p.estado = 1) AS active_roster_rows,
    (SELECT COUNT(*) FROM op_rh_personal_localidad_version a JOIN op_rh_localidades l ON l.id = a.workplace_id
      WHERE l.numlista IN (SELECT e.numlista FROM tb_estaciones e WHERE LOWER(TRIM(e.nombre)) = 'esmegas')
        AND a.recorded_at_utc <= UTC_TIMESTAMP(6)) AS assignment_history_rows,
    (SELECT COUNT(*) FROM op_rh_v2_localidades_zonas_horarias z JOIN op_rh_localidades l ON l.id = z.id_localidad
      WHERE l.numlista IN (SELECT e.numlista FROM tb_estaciones e WHERE LOWER(TRIM(e.nombre)) = 'esmegas')) AS timezone_version_rows,
    (SELECT COUNT(*) FROM op_rh_checador_periodicidad_version p JOIN op_rh_localidades l ON l.id = p.localidad_id
      WHERE l.numlista IN (SELECT e.numlista FROM tb_estaciones e WHERE LOWER(TRIM(e.nombre)) = 'esmegas')) AS periodicity_version_rows,
    (SELECT COUNT(*) FROM op_rh_v2_attendance_policy_versions a JOIN op_rh_localidades l ON l.id = a.workplace_id
      WHERE l.numlista IN (SELECT e.numlista FROM tb_estaciones e WHERE LOWER(TRIM(e.nombre)) = 'esmegas')) AS attendance_policy_version_rows;

COMMIT;
