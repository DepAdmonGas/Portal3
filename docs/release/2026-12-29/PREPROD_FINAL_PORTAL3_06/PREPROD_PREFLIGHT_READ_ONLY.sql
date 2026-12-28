-- Purely read-only. Connect with --database=<explicit target schema> first.
-- The first result set proves which schema the remaining metadata refers to.
SELECT DATABASE() AS selected_schema, VERSION() AS server_version,
       @@character_set_database AS database_charset,
       @@collation_database AS database_collation,
       @@default_storage_engine AS default_storage_engine;

SELECT TABLE_NAME, ENGINE, TABLE_COLLATION
  FROM information_schema.TABLES
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'
   AND TABLE_NAME IN (
       'tb_usuarios', 'op_rh_personal', 'op_rh_localidades', 'tb_estaciones',
       'op_rh_v2_portal_worker_identity', 'op_rh_v2_portal_worker_identity_audit',
       'op_rh_v2_portal_remote_attendance_authorizations',
       'op_rh_v2_portal_remote_attendance_authorization_audit',
       'op_rh_v2_portal_limited_account', 'op_rh_v2_portal_limited_account_audit'
   )
 ORDER BY TABLE_NAME;

SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT,
       EXTRA, CHARACTER_SET_NAME, COLLATION_NAME
  FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE()
   AND ((TABLE_NAME = 'tb_usuarios' AND COLUMN_NAME IN ('id', 'fecha_nacimiento', 'portal_access_profile'))
     OR (TABLE_NAME = 'op_rh_personal' AND COLUMN_NAME IN ('id', 'id_estacion'))
     OR (TABLE_NAME = 'op_rh_localidades' AND COLUMN_NAME = 'id')
     OR (TABLE_NAME = 'tb_estaciones' AND COLUMN_NAME = 'id')
     OR TABLE_NAME IN (
       'op_rh_v2_portal_worker_identity', 'op_rh_v2_portal_worker_identity_audit',
       'op_rh_v2_portal_remote_attendance_authorizations',
       'op_rh_v2_portal_remote_attendance_authorization_audit',
       'op_rh_v2_portal_limited_account', 'op_rh_v2_portal_limited_account_audit'
     ))
 ORDER BY TABLE_NAME, ORDINAL_POSITION;

SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME
  FROM information_schema.STATISTICS
 WHERE TABLE_SCHEMA = DATABASE()
   AND TABLE_NAME IN (
       'op_rh_v2_portal_worker_identity',
       'op_rh_v2_portal_remote_attendance_authorizations',
       'op_rh_v2_portal_limited_account'
   )
 ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX;

SELECT TABLE_NAME, CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME,
       REFERENCED_COLUMN_NAME
  FROM information_schema.KEY_COLUMN_USAGE
 WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL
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
