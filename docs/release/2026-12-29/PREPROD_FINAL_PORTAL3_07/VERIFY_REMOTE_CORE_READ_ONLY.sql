-- Solo lectura. Conectar con bd_admongas_v2_preprod y verificar DATABASE() primero.
SELECT 'bd_admongas_v2_preprod' AS expected_schema,
       DATABASE() AS selected_schema,
       VERSION() AS server_version,
       @@hostname AS server_hostname,
       @@port AS server_port,
       @@server_id AS server_id,
       @@datadir AS server_datadir;

SELECT expected.table_name,
       CASE WHEN t.TABLE_NAME IS NULL THEN 'MISSING' ELSE 'PRESENT' END AS object_state,
       t.ENGINE,
       t.TABLE_COLLATION
FROM (
  SELECT 'op_rh_v2_portal_worker_identity' table_name UNION ALL
  SELECT 'op_rh_v2_portal_worker_identity_audit' UNION ALL
  SELECT 'op_rh_v2_portal_remote_attendance_authorizations' UNION ALL
  SELECT 'op_rh_v2_portal_remote_attendance_authorization_audit'
) expected
LEFT JOIN information_schema.TABLES t
  ON t.TABLE_SCHEMA='bd_admongas_v2_preprod' AND t.TABLE_NAME=expected.table_name
ORDER BY expected.table_name;

SELECT TABLE_NAME,COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,EXTRA,
       CHARACTER_SET_NAME,COLLATION_NAME
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA='bd_admongas_v2_preprod'
  AND (
    (TABLE_NAME='op_rh_v2_portal_worker_identity' AND COLUMN_NAME IN
      ('id','id_usuario','id_personal','estado','active_user_key','active_worker_key'))
    OR (TABLE_NAME='op_rh_v2_portal_worker_identity_audit' AND COLUMN_NAME IN
      ('id','identity_id','actor_usuario_id','event_type','created_at_utc'))
    OR (TABLE_NAME='op_rh_v2_portal_remote_attendance_authorizations' AND COLUMN_NAME IN
      ('id','identity_id','workplace_id','estado','permission_key','valido_desde_utc','valido_hasta_utc'))
    OR (TABLE_NAME='op_rh_v2_portal_remote_attendance_authorization_audit' AND COLUMN_NAME IN
      ('id','authorization_id','workplace_id','actor_usuario_id','event_type','created_at_utc'))
  )
ORDER BY TABLE_NAME,ORDINAL_POSITION;

SELECT kcu.TABLE_NAME,kcu.CONSTRAINT_NAME,kcu.COLUMN_NAME,
       kcu.REFERENCED_TABLE_NAME,kcu.REFERENCED_COLUMN_NAME,
       child.COLUMN_TYPE AS child_type,parent.COLUMN_TYPE AS parent_type,
       rc.DELETE_RULE,rc.UPDATE_RULE
FROM information_schema.KEY_COLUMN_USAGE kcu
JOIN information_schema.COLUMNS child
  ON child.TABLE_SCHEMA=kcu.TABLE_SCHEMA AND child.TABLE_NAME=kcu.TABLE_NAME AND child.COLUMN_NAME=kcu.COLUMN_NAME
JOIN information_schema.COLUMNS parent
  ON parent.TABLE_SCHEMA=kcu.REFERENCED_TABLE_SCHEMA AND parent.TABLE_NAME=kcu.REFERENCED_TABLE_NAME AND parent.COLUMN_NAME=kcu.REFERENCED_COLUMN_NAME
LEFT JOIN information_schema.REFERENTIAL_CONSTRAINTS rc
  ON rc.CONSTRAINT_SCHEMA=kcu.CONSTRAINT_SCHEMA AND rc.TABLE_NAME=kcu.TABLE_NAME AND rc.CONSTRAINT_NAME=kcu.CONSTRAINT_NAME
WHERE kcu.TABLE_SCHEMA='bd_admongas_v2_preprod'
  AND kcu.TABLE_NAME IN ('op_rh_v2_portal_worker_identity','op_rh_v2_portal_worker_identity_audit',
    'op_rh_v2_portal_remote_attendance_authorizations','op_rh_v2_portal_remote_attendance_authorization_audit')
  AND kcu.REFERENCED_TABLE_NAME IS NOT NULL
ORDER BY kcu.TABLE_NAME,kcu.CONSTRAINT_NAME,kcu.ORDINAL_POSITION;

SELECT TABLE_NAME,INDEX_NAME,NON_UNIQUE,SEQ_IN_INDEX,COLUMN_NAME,INDEX_TYPE
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA='bd_admongas_v2_preprod'
  AND TABLE_NAME IN ('op_rh_v2_portal_worker_identity','op_rh_v2_portal_worker_identity_audit',
    'op_rh_v2_portal_remote_attendance_authorizations','op_rh_v2_portal_remote_attendance_authorization_audit')
ORDER BY TABLE_NAME,INDEX_NAME,SEQ_IN_INDEX;

SELECT tc.TABLE_NAME,tc.CONSTRAINT_NAME,cc.CHECK_CLAUSE
FROM information_schema.TABLE_CONSTRAINTS tc
JOIN information_schema.CHECK_CONSTRAINTS cc
  ON cc.CONSTRAINT_SCHEMA=tc.CONSTRAINT_SCHEMA AND cc.CONSTRAINT_NAME=tc.CONSTRAINT_NAME
WHERE tc.CONSTRAINT_SCHEMA='bd_admongas_v2_preprod'
  AND tc.TABLE_NAME IN ('op_rh_v2_portal_worker_identity','op_rh_v2_portal_worker_identity_audit',
    'op_rh_v2_portal_remote_attendance_authorizations','op_rh_v2_portal_remote_attendance_authorization_audit')
  AND tc.CONSTRAINT_TYPE='CHECK'
ORDER BY tc.TABLE_NAME,tc.CONSTRAINT_NAME;

SELECT EVENT_OBJECT_TABLE,TRIGGER_NAME,ACTION_TIMING,EVENT_MANIPULATION,ACTION_STATEMENT
FROM information_schema.TRIGGERS
WHERE TRIGGER_SCHEMA='bd_admongas_v2_preprod'
  AND EVENT_OBJECT_TABLE IN ('op_rh_v2_portal_worker_identity','op_rh_v2_portal_worker_identity_audit',
    'op_rh_v2_portal_remote_attendance_authorizations','op_rh_v2_portal_remote_attendance_authorization_audit')
ORDER BY EVENT_OBJECT_TABLE,TRIGGER_NAME;

SELECT 'portal_access_profile_columns' AS check_name,COUNT(*) AS value
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA='bd_admongas_v2_preprod' AND TABLE_NAME='tb_usuarios' AND COLUMN_NAME='portal_access_profile'
UNION ALL
SELECT 'fecha_nacimiento_date_not_null',COUNT(*)
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA='bd_admongas_v2_preprod' AND TABLE_NAME='tb_usuarios'
  AND COLUMN_NAME='fecha_nacimiento' AND DATA_TYPE='date' AND IS_NULLABLE='NO';
