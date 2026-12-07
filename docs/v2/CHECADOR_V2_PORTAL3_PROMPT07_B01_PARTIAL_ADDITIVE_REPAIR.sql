-- Draft only: run manually after schema inventory and explicit authorization.
-- Each missing B01 element is added independently. Do not rerun the complete
-- B01 migration over a partially migrated destination.
SET @schema_name := DATABASE();
SET @table_name := 'op_rh_v2_evaluaciones_administrativas';

SET @ddl := IF(EXISTS(SELECT 1 FROM information_schema.tables WHERE table_schema=@schema_name AND table_name=@table_name)
 AND NOT EXISTS(SELECT 1 FROM information_schema.columns WHERE table_schema=@schema_name AND table_name=@table_name AND column_name='revisado_por_usuario_id'),
 'ALTER TABLE op_rh_v2_evaluaciones_administrativas ADD COLUMN revisado_por_usuario_id INT NULL DEFAULT NULL COMMENT ''ID de tb_usuarios del actor de la decisión humana''', 'DO 0');
PREPARE b01_stmt FROM @ddl; EXECUTE b01_stmt; DEALLOCATE PREPARE b01_stmt;

SET @ddl := IF(EXISTS(SELECT 1 FROM information_schema.tables WHERE table_schema=@schema_name AND table_name=@table_name)
 AND NOT EXISTS(SELECT 1 FROM information_schema.columns WHERE table_schema=@schema_name AND table_name=@table_name AND column_name='revisado_por_puesto_id'),
 'ALTER TABLE op_rh_v2_evaluaciones_administrativas ADD COLUMN revisado_por_puesto_id INT NULL DEFAULT NULL COMMENT ''Puesto institucional del actor al decidir''', 'DO 0');
PREPARE b01_stmt FROM @ddl; EXECUTE b01_stmt; DEALLOCATE PREPARE b01_stmt;

SET @ddl := IF(EXISTS(SELECT 1 FROM information_schema.tables WHERE table_schema=@schema_name AND table_name=@table_name)
 AND NOT EXISTS(SELECT 1 FROM information_schema.columns WHERE table_schema=@schema_name AND table_name=@table_name AND column_name='motivo_revision_humana'),
 'ALTER TABLE op_rh_v2_evaluaciones_administrativas ADD COLUMN motivo_revision_humana TEXT NULL COMMENT ''Motivo expresado por el actor para confirmar FALTA''', 'DO 0');
PREPARE b01_stmt FROM @ddl; EXECUTE b01_stmt; DEALLOCATE PREPARE b01_stmt;

SET @ddl := IF(EXISTS(SELECT 1 FROM information_schema.tables WHERE table_schema=@schema_name AND table_name=@table_name)
 AND NOT EXISTS(SELECT 1 FROM information_schema.columns WHERE table_schema=@schema_name AND table_name=@table_name AND column_name='idempotency_key_hash'),
 'ALTER TABLE op_rh_v2_evaluaciones_administrativas ADD COLUMN idempotency_key_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL COMMENT ''SHA-256 actor-scoped; nunca almacena la clave original''', 'DO 0');
PREPARE b01_stmt FROM @ddl; EXECUTE b01_stmt; DEALLOCATE PREPARE b01_stmt;

SET @ddl := IF(EXISTS(SELECT 1 FROM information_schema.columns WHERE table_schema=@schema_name AND table_name=@table_name AND column_name='idempotency_key_hash')
 AND NOT EXISTS(SELECT 1 FROM information_schema.statistics WHERE table_schema=@schema_name AND table_name=@table_name AND index_name='uk_v2_eval_human_falta_idempotency'),
 'ALTER TABLE op_rh_v2_evaluaciones_administrativas ADD UNIQUE KEY uk_v2_eval_human_falta_idempotency (idempotency_key_hash)', 'DO 0');
PREPARE b01_stmt FROM @ddl; EXECUTE b01_stmt; DEALLOCATE PREPARE b01_stmt;

-- POSTCHECK: all five checks must report READY; resolve duplicate non-NULL
-- idempotency hashes through an audited data decision before adding the index.
SELECT item, IF(present, 'READY', 'MISSING') AS status FROM (
 SELECT 'revisado_por_usuario_id' AS item, EXISTS(SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=@table_name AND column_name='revisado_por_usuario_id') AS present
 UNION ALL SELECT 'revisado_por_puesto_id', EXISTS(SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=@table_name AND column_name='revisado_por_puesto_id')
 UNION ALL SELECT 'motivo_revision_humana', EXISTS(SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=@table_name AND column_name='motivo_revision_humana')
 UNION ALL SELECT 'idempotency_key_hash', EXISTS(SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=@table_name AND column_name='idempotency_key_hash')
 UNION ALL SELECT 'uk_v2_eval_human_falta_idempotency', EXISTS(SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=@table_name AND index_name='uk_v2_eval_human_falta_idempotency' AND non_unique=0)
) AS checks;
