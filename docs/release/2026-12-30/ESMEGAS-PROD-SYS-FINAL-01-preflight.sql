-- Ejecutar con una cuenta de diagnóstico de solo lectura. Revisar destino y
-- versión en la primera fila antes de usar los resultados del resto del archivo.
START TRANSACTION READ ONLY;
SELECT DATABASE() AS destino, VERSION() AS version_mariadb, UTC_TIMESTAMP(6) AS evaluado_utc;

SELECT TABLE_NAME, ENGINE
FROM INFORMATION_SCHEMA.TABLES
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN ('tb_usuarios','tb_puestos','tb_estaciones','op_rh_localidades',
      'modulos','tb_modulos_config','tb_multiestacion_usuario','tb_multiestacion_puesto',
      'op_rh_v2_permission_grants','op_rh_v2_m11_configuration_audit',
      'op_rh_v2_attendance_policy_versions','op_rh_v2_localidades_zonas_horarias',
      'op_rh_v2_portal_worker_identity','op_rh_v2_portal_worker_identity_audit',
      'op_rh_v2_portal_remote_attendance_authorizations','op_rh_personal_localidad_version',
      'op_rh_checador_periodicidad_version','op_token_telegram')
ORDER BY TABLE_NAME;

SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE
FROM INFORMATION_SCHEMA.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND ((TABLE_NAME = 'op_rh_v2_permission_grants' AND COLUMN_NAME IN ('valid_from_utc','valid_until_utc'))
    OR (TABLE_NAME = 'op_rh_v2_m11_configuration_audit' AND COLUMN_NAME = 'permission_change_json')
    OR (TABLE_NAME = 'op_rh_v2_attendance_policy_versions' AND COLUMN_NAME IN (
        'possible_absence_threshold_minutes','early_entry_allowed_minutes','duplicate_punch_window_minutes',
        'exit_priority_window_minutes','incidence_authorization_rules_json')))
ORDER BY TABLE_NAME, COLUMN_NAME;

SELECT INDEX_NAME, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS columnas
FROM INFORMATION_SCHEMA.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND NON_UNIQUE = 0 AND TABLE_NAME = 'op_rh_v2_attendance_policy_versions'
GROUP BY INDEX_NAME;

SELECT u.id, u.estatus AS estatus_cuenta, u.id_puesto, p.estatus AS estatus_puesto, p.tipo_puesto
FROM tb_usuarios u JOIN tb_puestos p ON p.id = u.id_puesto
WHERE u.id IN (496,638);

-- Filas candidatas del ACL. La precedencia se confirma con los resolutores
-- de Portal3 en la sesión de 496, incluida la pertenencia al submódulo.
SELECT m.clave, m.activo, u.leer AS usuario_leer, u.editar AS usuario_editar,
       r.leer AS puesto_leer, r.editar AS puesto_editar
FROM modulos m
LEFT JOIN usuarios_modulos u ON u.modulo_id = m.id AND u.usuario_id = 496
LEFT JOIN roles_modulos r ON r.modulo_id = m.id AND r.puesto_id = 25
WHERE m.clave = 'configuracion';
SELECT m.clave, m.activo, s.clave AS submodulo, s.activo AS submodulo_activo,
       u.leer AS usuario_leer, u.editar AS usuario_editar,
       r.leer AS puesto_leer, r.editar AS puesto_editar,
       EXISTS (SELECT 1 FROM modulos_sub_usuarios_do su WHERE su.id_sub_modulo=s.id AND su.id_usuario=496) AS submodulo_usuario,
       EXISTS (SELECT 1 FROM modulos_sub_puestos_do sr WHERE sr.id_sub_modulo=s.id AND sr.id_puesto=25) AS submodulo_puesto
FROM modulos_dpto_operativo m JOIN modulos_sub_dpto_operativo s ON s.id_modulo=m.id
LEFT JOIN modulos_usuarios_do u ON u.id_modulo=m.id AND u.id_usuario=496
LEFT JOIN modulos_puestos_do r ON r.id_modulo=m.id AND r.id_puesto=25
WHERE m.clave='recursos-humanos' AND s.clave='checador';

SELECT id, estaciones, departamentos_localidades
FROM tb_multiestacion_usuario WHERE id_usuario = 496 AND activo = 1;
SELECT estaciones, departamentos_localidades
FROM tb_multiestacion_puesto WHERE id_puesto = 25 AND activo = 1;
SELECT tipo, tipo_departamento, estaciones_soportadas, departamentos_soportados, allow_all
FROM tb_modulos_config WHERE modulo_key = 'checador' AND activo = 1;

SELECT e.id AS estacion_fisica, e.numlista, l.id AS localidad,
    (SELECT COUNT(*) FROM tb_estaciones e2 WHERE e2.numlista=e.numlista) AS coincidencias_estacion,
    (SELECT COUNT(*) FROM op_rh_localidades l2 WHERE l2.numlista=e.numlista) AS coincidencias_localidad
FROM tb_estaciones e JOIN op_rh_localidades l ON l.numlista=e.numlista
WHERE e.id=6 AND e.estatus=0;

SELECT timezone_iana, valido_desde, valido_hasta
FROM op_rh_v2_localidades_zonas_horarias WHERE id_localidad=6 ORDER BY valido_desde;
SELECT COUNT(*) AS adscripciones_activas_en_esmegas
FROM op_rh_personal_localidad_version WHERE workplace_id=6 AND valid_from_utc<=UTC_TIMESTAMP(6)
    AND (valid_to_utc IS NULL OR valid_to_utc>UTC_TIMESTAMP(6));
SELECT revision_no, periodicidad, vigencia_desde
FROM op_rh_checador_periodicidad_version WHERE localidad_id=6 ORDER BY revision_no;

SELECT g.id, permission_key, principal_type, principal_id, active, granted, valid_from_utc, valid_until_utc, updated_by_user_id
FROM op_rh_v2_permission_grants g
WHERE ((principal_type='USER' AND principal_id=496) OR (principal_type='POSITION' AND principal_id=25))
  AND permission_key IN ('checador.asistencia.remota.configuracion_tecnica','checador.asistencia.remota.administrar',
      'checador.configuracion.leer','checador.configuracion.asistencia.inicializar','checador.programacion.leer',
      'checador.configuracion.retardo_incidencias.editar','checador.configuracion.incidencias_autorizacion.editar',
      'checador.incidencias.autorizar','checador.incidencias.rechazar','checador.incidencias.revocar')
ORDER BY permission_key, principal_type;

SELECT g.permission_key, a.actor_portal_user_id, a.action, a.created_at_utc
FROM op_rh_v2_permission_grants g JOIN op_rh_v2_m11_configuration_audit a
  ON a.permission_key=g.permission_key AND a.entity_id=g.id AND a.entity_type='CHECADOR_PERMISSION'
WHERE g.principal_type='USER' AND g.principal_id=496
  AND g.permission_key IN ('checador.asistencia.remota.configuracion_tecnica',
      'checador.configuracion.asistencia.inicializar','checador.configuracion.leer','checador.programacion.leer')
ORDER BY a.created_at_utc DESC;

SELECT p.id, p.policy_version, p.effective_from_local_date, p.actor_portal_user_id,
       JSON_LENGTH(p.incidence_authorization_rules_json) AS reglas_persistidas
FROM op_rh_v2_attendance_policy_versions p WHERE p.workplace_id=6 ORDER BY p.policy_version;
SELECT actor_portal_user_id, workplace_id, entity_id, action, created_at_utc,
       JSON_UNQUOTE(JSON_EXTRACT(permission_change_json, '$.effective_from_local_date')) AS vigencia,
       JSON_UNQUOTE(JSON_EXTRACT(permission_change_json, '$.reason')) AS motivo
FROM op_rh_v2_m11_configuration_audit WHERE workplace_id=6 AND action='POLICY_INITIALIZED'
  AND permission_key='checador.configuracion.asistencia.inicializar'
ORDER BY created_at_utc DESC;
ROLLBACK;
