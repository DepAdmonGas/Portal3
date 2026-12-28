-- CHECADOR-FINAL-PORTAL3-01
-- Preflight de esquema/permisos para phpMyAdmin en preproducción o producción.
-- Solo contiene SELECT sobre information_schema y funciones de identidad.
-- No consulta filas operativas, no incluye datos de prueba y no modifica objetos.
-- Este SQL NO contiene una guardia que detenga la ejecución al detectar una base distinta.
-- Antes de interpretar resultados, verifica la primera fila: base, host, puerto y principal.
-- Si no corresponde exactamente al destino autorizado, detén el análisis y no uses sus resultados.

-- 1. Confirma la base y el principal seleccionados antes de interpretar los resultados.
SELECT DATABASE() AS current_schema,
       @@hostname AS server_hostname,
       @@port AS server_port,
       VERSION() AS server_version,
       CURRENT_USER() AS current_principal;

-- 2. Presencia de dependencias SQL nombradas en Portal3 Checador.
SELECT expected.table_name,
       CASE WHEN actual.TABLE_NAME IS NULL THEN 'MISSING' ELSE 'PRESENT' END AS presence,
       actual.ENGINE,
       actual.TABLE_COLLATION
FROM (
    SELECT 'tb_usuarios' AS table_name
    UNION ALL SELECT 'tb_estaciones'
    UNION ALL SELECT 'tb_modulos_config'
    UNION ALL SELECT 'tb_puestos'
    UNION ALL SELECT 'tb_multiestacion_usuario'
    UNION ALL SELECT 'tb_usuario_modulo_estructura'
    UNION ALL SELECT 'tb_usuario_modulo_permiso'
    UNION ALL SELECT 'op_token_telegram'
    UNION ALL SELECT 'modulos'
    UNION ALL SELECT 'modulos_dpto_operativo'
    UNION ALL SELECT 'modulos_puestos_do'
    UNION ALL SELECT 'modulos_usuarios_do'
    UNION ALL SELECT 'modulos_sub_dpto_operativo'
    UNION ALL SELECT 'modulos_sub_puestos_do'
    UNION ALL SELECT 'modulos_sub_usuarios_do'
    UNION ALL SELECT 'roles_modulos'
    UNION ALL SELECT 'usuarios_modulos'
    UNION ALL SELECT 'op_rh_personal'
    UNION ALL SELECT 'op_rh_personal_localidad_version'
    UNION ALL SELECT 'op_rh_localidades'
    UNION ALL SELECT 'op_rh_localidades_perfil'
    UNION ALL SELECT 'op_rh_puestos'
    UNION ALL SELECT 'op_rh_rol_comodines'
    UNION ALL SELECT 'op_rh_localidades_horario'
    UNION ALL SELECT 'op_rh_comodines_dia'
    UNION ALL SELECT 'op_rh_dias_dobles'
    UNION ALL SELECT 'op_rh_checador_periodicidad_version'
    UNION ALL SELECT 'op_recibo_nomina_v2'
    UNION ALL SELECT 'op_recibos_nomina_v2'
    UNION ALL SELECT 'op_rh_v2_admin_pin'
    UNION ALL SELECT 'op_rh_v2_admin_pin_limit'
    UNION ALL SELECT 'op_rh_v2_admin_session'
    UNION ALL SELECT 'op_rh_v2_ajustes_administrativos'
    UNION ALL SELECT 'op_rh_v2_attendance_policy_versions'
    UNION ALL SELECT 'op_rh_v2_attendance_source_policy_versions'
    UNION ALL SELECT 'op_rh_v2_calculos_jornada'
    UNION ALL SELECT 'op_rh_v2_calculos_segmentos'
    UNION ALL SELECT 'op_rh_v2_device_biometric_grants'
    UNION ALL SELECT 'op_rh_v2_device_link_tokens'
    UNION ALL SELECT 'op_rh_v2_dispositivo_credenciales'
    UNION ALL SELECT 'op_rh_v2_dispositivo_generaciones'
    UNION ALL SELECT 'op_rh_v2_dispositivo_identidad_personal'
    UNION ALL SELECT 'op_rh_v2_dispositivo_telemetria'
    UNION ALL SELECT 'op_rh_v2_dispositivos'
    UNION ALL SELECT 'op_rh_v2_evaluaciones_administrativas'
    UNION ALL SELECT 'op_rh_v2_evaluaciones_ajustes'
    UNION ALL SELECT 'op_rh_v2_evaluaciones_incidencias'
    UNION ALL SELECT 'op_rh_v2_incidencias_aplicaciones'
    UNION ALL SELECT 'op_rh_v2_incidencias_maestro'
    UNION ALL SELECT 'op_rh_v2_incidencias_revisiones'
    UNION ALL SELECT 'op_rh_v2_jornadas_programadas'
    UNION ALL SELECT 'op_rh_v2_level2_window_evaluations'
    UNION ALL SELECT 'op_rh_v2_localidades_zonas_horarias'
    UNION ALL SELECT 'op_rh_v2_m06_authorization_evidence'
    UNION ALL SELECT 'op_rh_v2_m06_authorization_evidence_revisions'
    UNION ALL SELECT 'op_rh_v2_m06_responsibility_publication_evidence'
    UNION ALL SELECT 'op_rh_v2_m06_responsibility_rule_positions'
    UNION ALL SELECT 'op_rh_v2_m06_responsibility_rule_users'
    UNION ALL SELECT 'op_rh_v2_m06_responsibility_rules'
    UNION ALL SELECT 'op_rh_v2_m06_responsibility_versions'
    UNION ALL SELECT 'op_rh_v2_m06_responsibility_workplace_control'
    UNION ALL SELECT 'op_rh_v2_m11_configuration_audit'
    UNION ALL SELECT 'op_rh_v2_marcaciones_crudas'
    UNION ALL SELECT 'op_rh_v2_marcaciones_nivel2_metadata'
    UNION ALL SELECT 'op_rh_v2_pareos_jornada'
    UNION ALL SELECT 'op_rh_v2_pareos_marcaciones_asociadas'
    UNION ALL SELECT 'op_rh_v2_pareos_segmentos'
    UNION ALL SELECT 'op_rh_v2_permission_grants'
    UNION ALL SELECT 'op_rh_v2_portal_limited_account'
    UNION ALL SELECT 'op_rh_v2_portal_limited_account_audit'
    UNION ALL SELECT 'op_rh_v2_portal_remote_attendance_authorization_audit'
    UNION ALL SELECT 'op_rh_v2_portal_remote_attendance_authorizations'
    UNION ALL SELECT 'op_rh_v2_portal_worker_identity'
    UNION ALL SELECT 'op_rh_v2_portal_worker_identity_audit'
    UNION ALL SELECT 'op_rh_v2_shift_template_station_lineage'
    UNION ALL SELECT 'op_rh_v2_solicitudes_acceso_temporal'
    UNION ALL SELECT 'op_rh_v2_temporary_access_biometric_alerts'
    UNION ALL SELECT 'op_rh_v2_temporary_access_device_rate_events'
    UNION ALL SELECT 'op_rh_v2_turnos_asignaciones'
    UNION ALL SELECT 'op_rh_v2_turnos_audit_log'
    UNION ALL SELECT 'op_rh_v2_turnos_confirmaciones_periodo'
    UNION ALL SELECT 'op_rh_v2_turnos_plantillas'
    UNION ALL SELECT 'op_rh_v2_turnos_segmentos'
    UNION ALL SELECT 'op_rh_v2_worker_workplace_coverage_versions'
) AS expected
LEFT JOIN information_schema.TABLES AS actual
  ON actual.TABLE_SCHEMA = DATABASE()
 AND actual.TABLE_NAME = expected.table_name
ORDER BY expected.table_name;

-- 3. Column contract surface for the named shared/core tables and V2 namespace.
-- Compare names, types, nullability, defaults and generated/auto-increment behavior.
SELECT TABLE_NAME, ORDINAL_POSITION, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE,
       COLUMN_DEFAULT, EXTRA, GENERATION_EXPRESSION, CHARACTER_SET_NAME, COLLATION_NAME
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND (LEFT(TABLE_NAME, 9) = 'op_rh_v2_'
       OR TABLE_NAME IN (
           'tb_usuarios', 'tb_estaciones', 'tb_modulos_config', 'tb_puestos',
           'tb_multiestacion_usuario', 'tb_usuario_modulo_estructura', 'tb_usuario_modulo_permiso',
           'modulos', 'modulos_dpto_operativo', 'modulos_puestos_do', 'modulos_usuarios_do',
           'modulos_sub_dpto_operativo', 'modulos_sub_puestos_do', 'modulos_sub_usuarios_do',
           'roles_modulos', 'usuarios_modulos', 'op_rh_personal',
           'op_rh_personal_localidad_version', 'op_rh_localidades', 'op_rh_localidades_perfil',
           'op_rh_puestos', 'op_rh_rol_comodines', 'op_rh_localidades_horario',
           'op_rh_comodines_dia', 'op_rh_dias_dobles', 'op_rh_checador_periodicidad_version',
           'op_recibo_nomina_v2', 'op_recibos_nomina_v2', 'op_token_telegram'
       ))
ORDER BY TABLE_NAME, ORDINAL_POSITION;

-- 4. Index definitions and order for the same schema surface.
SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME,
       SUB_PART, COLLATION, INDEX_TYPE
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE()
  AND (LEFT(TABLE_NAME, 9) = 'op_rh_v2_'
       OR TABLE_NAME IN (
           'tb_usuarios', 'tb_estaciones', 'tb_modulos_config', 'tb_puestos',
           'tb_multiestacion_usuario', 'tb_usuario_modulo_estructura', 'tb_usuario_modulo_permiso',
           'modulos', 'modulos_dpto_operativo', 'modulos_puestos_do', 'modulos_usuarios_do',
           'modulos_sub_dpto_operativo', 'modulos_sub_puestos_do', 'modulos_sub_usuarios_do',
           'roles_modulos', 'usuarios_modulos', 'op_rh_personal',
           'op_rh_personal_localidad_version', 'op_rh_localidades', 'op_rh_localidades_perfil',
           'op_rh_puestos', 'op_rh_rol_comodines', 'op_rh_localidades_horario',
           'op_rh_comodines_dia', 'op_rh_dias_dobles', 'op_rh_checador_periodicidad_version',
           'op_recibo_nomina_v2', 'op_recibos_nomina_v2', 'op_token_telegram'
       ))
ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX;

-- 5. Foreign keys and CHECK constraints; no rows from operational tables are read.
SELECT k.TABLE_NAME, k.CONSTRAINT_NAME, k.COLUMN_NAME,
       k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME,
       r.UPDATE_RULE, r.DELETE_RULE
FROM information_schema.KEY_COLUMN_USAGE AS k
LEFT JOIN information_schema.REFERENTIAL_CONSTRAINTS AS r
  ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA
 AND r.TABLE_NAME = k.TABLE_NAME
 AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
WHERE k.CONSTRAINT_SCHEMA = DATABASE()
  AND k.REFERENCED_TABLE_NAME IS NOT NULL
  AND (LEFT(k.TABLE_NAME, 9) = 'op_rh_v2_'
       OR k.TABLE_NAME IN (
           'op_rh_checador_periodicidad_version', 'op_rh_personal_localidad_version',
           'op_rh_localidades_perfil', 'op_rh_rol_comodines', 'op_token_telegram',
           'op_recibo_nomina_v2', 'op_recibos_nomina_v2'
       ))
ORDER BY k.TABLE_NAME, k.CONSTRAINT_NAME, k.ORDINAL_POSITION;

SELECT tc.TABLE_NAME, tc.CONSTRAINT_NAME, tc.CONSTRAINT_TYPE, cc.CHECK_CLAUSE
FROM information_schema.TABLE_CONSTRAINTS AS tc
LEFT JOIN information_schema.CHECK_CONSTRAINTS AS cc
  ON cc.CONSTRAINT_SCHEMA = tc.CONSTRAINT_SCHEMA
 AND cc.CONSTRAINT_NAME = tc.CONSTRAINT_NAME
WHERE tc.CONSTRAINT_SCHEMA = DATABASE()
  AND tc.CONSTRAINT_TYPE IN ('CHECK', 'UNIQUE', 'PRIMARY KEY')
  AND (LEFT(tc.TABLE_NAME, 9) = 'op_rh_v2_'
       OR tc.TABLE_NAME IN (
           'op_rh_checador_periodicidad_version', 'op_rh_personal_localidad_version',
           'op_rh_localidades_perfil', 'op_rh_rol_comodines', 'op_token_telegram',
           'op_recibo_nomina_v2', 'op_recibos_nomina_v2'
       ))
ORDER BY tc.TABLE_NAME, tc.CONSTRAINT_TYPE, tc.CONSTRAINT_NAME;

-- 6. Trigger names and timing needed by immutable history and lifecycle workflows.
SELECT TRIGGER_NAME, EVENT_MANIPULATION, EVENT_OBJECT_TABLE, ACTION_TIMING
FROM information_schema.TRIGGERS
WHERE TRIGGER_SCHEMA = DATABASE()
  AND (LEFT(EVENT_OBJECT_TABLE, 9) = 'op_rh_v2_'
       OR EVENT_OBJECT_TABLE IN (
           'op_rh_checador_periodicidad_version', 'op_rh_personal_localidad_version',
           'op_rh_personal', 'op_rh_localidades', 'op_rh_localidades_perfil',
           'op_rh_rol_comodines', 'op_token_telegram', 'op_recibo_nomina_v2', 'op_recibos_nomina_v2',
           'tb_usuarios', 'tb_estaciones', 'tb_puestos'
       ))
ORDER BY EVENT_OBJECT_TABLE, TRIGGER_NAME;

-- 7. Effective privilege rows recorded for the current phpMyAdmin principal.
-- This does not reveal passwords or account authentication material.
SELECT 'SCHEMA' AS privilege_scope, TABLE_SCHEMA AS object_schema,
       '' AS object_name, PRIVILEGE_TYPE, IS_GRANTABLE
FROM information_schema.SCHEMA_PRIVILEGES
WHERE GRANTEE = CONCAT(QUOTE(SUBSTRING_INDEX(CURRENT_USER(), '@', 1)), '@',
                       QUOTE(SUBSTRING_INDEX(CURRENT_USER(), '@', -1)))
  AND TABLE_SCHEMA = DATABASE()
UNION ALL
SELECT 'TABLE' AS privilege_scope, TABLE_SCHEMA AS object_schema,
       TABLE_NAME AS object_name, PRIVILEGE_TYPE, IS_GRANTABLE
FROM information_schema.TABLE_PRIVILEGES
WHERE GRANTEE = CONCAT(QUOTE(SUBSTRING_INDEX(CURRENT_USER(), '@', 1)), '@',
                       QUOTE(SUBSTRING_INDEX(CURRENT_USER(), '@', -1)))
  AND TABLE_SCHEMA = DATABASE()
ORDER BY privilege_scope, object_name, PRIVILEGE_TYPE;
