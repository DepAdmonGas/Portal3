-- Solo lectura. Ejecutar en la sesión local de admongas_portal.
SELECT 'server/schema' AS blocker
WHERE COALESCE(DATABASE(),'') <> 'admongas_portal'
   OR VERSION() NOT LIKE '10.11.19-MariaDB%';
SELECT 'tb_usuarios.fecha_nacimiento' AS blocker
WHERE NOT EXISTS (
 SELECT 1 FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tb_usuarios'
 AND COLUMN_NAME='fecha_nacimiento' AND DATA_TYPE='date' AND IS_NULLABLE='NO'
);
SELECT CONCAT('existing ',TABLE_NAME) AS blocker
FROM information_schema.TABLES
WHERE TABLE_SCHEMA=DATABASE() AND (
 TABLE_NAME IN ('op_rh_personal_localidad_version','portal3_acl_bootstrap_audit')
 OR LEFT(TABLE_NAME,9)='op_rh_v2_' OR LEFT(TABLE_NAME,15)='op_rh_checador_'
);
SELECT 'existing tb_usuarios.portal_access_profile' AS blocker
FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
 AND TABLE_NAME='tb_usuarios' AND COLUMN_NAME='portal_access_profile';
