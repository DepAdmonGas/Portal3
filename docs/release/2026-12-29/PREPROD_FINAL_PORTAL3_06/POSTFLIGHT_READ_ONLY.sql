-- Purely read-only. Connect to the same explicitly selected schema as preflight.
SELECT DATABASE() AS selected_schema, VERSION() AS server_version,
       @@character_set_database AS database_charset,
       @@collation_database AS database_collation;

SELECT t.TABLE_NAME, t.ENGINE, t.TABLE_COLLATION,
       (SELECT COUNT(*) FROM information_schema.TRIGGERS g
         WHERE g.TRIGGER_SCHEMA = DATABASE()
           AND g.EVENT_OBJECT_TABLE = t.TABLE_NAME) AS trigger_count,
       (SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE k
         WHERE k.CONSTRAINT_SCHEMA = DATABASE()
           AND k.TABLE_NAME = t.TABLE_NAME
           AND k.REFERENCED_TABLE_NAME IS NOT NULL) AS foreign_key_count
  FROM information_schema.TABLES t
 WHERE t.TABLE_SCHEMA = DATABASE() AND t.TABLE_TYPE = 'BASE TABLE'
   AND t.TABLE_NAME IN (
       'op_rh_v2_portal_worker_identity', 'op_rh_v2_portal_worker_identity_audit',
       'op_rh_v2_portal_remote_attendance_authorizations',
       'op_rh_v2_portal_remote_attendance_authorization_audit',
       'op_rh_v2_portal_limited_account', 'op_rh_v2_portal_limited_account_audit'
   )
 ORDER BY t.TABLE_NAME;

SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA
  FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE()
   AND ((TABLE_NAME = 'tb_usuarios' AND COLUMN_NAME IN ('id', 'fecha_nacimiento', 'portal_access_profile'))
     OR TABLE_NAME IN (
       'op_rh_v2_portal_worker_identity', 'op_rh_v2_portal_worker_identity_audit',
       'op_rh_v2_portal_remote_attendance_authorizations',
       'op_rh_v2_portal_remote_attendance_authorization_audit',
       'op_rh_v2_portal_limited_account', 'op_rh_v2_portal_limited_account_audit'
     ))
 ORDER BY TABLE_NAME, ORDINAL_POSITION;

SELECT TABLE_NAME, CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME,
       REFERENCED_COLUMN_NAME
  FROM information_schema.KEY_COLUMN_USAGE
 WHERE CONSTRAINT_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL
   AND TABLE_NAME IN (
       'op_rh_v2_portal_worker_identity', 'op_rh_v2_portal_worker_identity_audit',
       'op_rh_v2_portal_remote_attendance_authorizations',
       'op_rh_v2_portal_remote_attendance_authorization_audit',
       'op_rh_v2_portal_limited_account', 'op_rh_v2_portal_limited_account_audit'
   )
 ORDER BY TABLE_NAME, CONSTRAINT_NAME;

SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE, ACTION_TIMING, EVENT_MANIPULATION
  FROM information_schema.TRIGGERS
 WHERE TRIGGER_SCHEMA = DATABASE()
   AND (TRIGGER_NAME LIKE 'trg_remote03_identity_%'
     OR TRIGGER_NAME LIKE 'trg_remote04_%'
     OR TRIGGER_NAME LIKE 'trg_remote03_limited_%')
 ORDER BY TRIGGER_NAME;

SELECT 'CORE TABLE DATA COUNTS' AS check_name,
       (SELECT COUNT(*) FROM op_rh_v2_portal_worker_identity) AS identity_rows,
       (SELECT COUNT(*) FROM op_rh_v2_portal_worker_identity_audit) AS identity_audit_rows,
       (SELECT COUNT(*) FROM op_rh_v2_portal_remote_attendance_authorizations) AS authorization_rows,
       (SELECT COUNT(*) FROM op_rh_v2_portal_remote_attendance_authorization_audit) AS authorization_audit_rows;
