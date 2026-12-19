-- Synthetic baseline only for AUTH-02B isolated MariaDB tests.
-- Mirrors the signedness and base key types observed in local metadata.
CREATE TABLE op_rh_localidades (
  id INT(11) NOT NULL AUTO_INCREMENT, localidad VARCHAR(128) NOT NULL,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE op_rh_puestos (
  id INT(11) NOT NULL AUTO_INCREMENT, puesto VARCHAR(128) NOT NULL, status INT(11) NOT NULL DEFAULT 1,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE tb_usuarios (
  id INT(11) NOT NULL AUTO_INCREMENT, estatus INT(11) NOT NULL DEFAULT 0, id_puesto INT(11) NOT NULL,
  PRIMARY KEY (id), KEY idx_auth02b_user_position (id_puesto)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE op_rh_v2_permission_grants (
  id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  permission_key VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  principal_type ENUM('POSITION','USER','SERVICE') NOT NULL,
  principal_id INT(10) UNSIGNED NOT NULL,
  granted TINYINT(1) NOT NULL DEFAULT 1,
  valid_from_utc DATETIME(6) NULL,
  valid_until_utc DATETIME(6) NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  reason VARCHAR(255) NOT NULL,
  source_task VARCHAR(96) NOT NULL,
  updated_by_user_id INT(10) UNSIGNED NULL,
  created_at_utc DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at_utc DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id), UNIQUE KEY uk_auth02b_grant (permission_key, principal_type, principal_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE op_rh_v2_attendance_policy_versions (
  id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT, workplace_id INT(10) UNSIGNED NOT NULL,
  PRIMARY KEY (id), KEY idx_auth02b_policy_workplace (workplace_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE op_rh_v2_incidencias_maestro (
  id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT, PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE op_rh_v2_incidencias_revisiones (
  id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  id_incidencia_maestro BIGINT(20) UNSIGNED NOT NULL,
  revision_numero INT(10) UNSIGNED NOT NULL,
  estado_revision VARCHAR(32) NOT NULL,
  creado_por_usuario_id INT(11) NOT NULL,
  creado_at_utc DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id), UNIQUE KEY uk_auth02b_revision (id_incidencia_maestro, revision_numero),
  CONSTRAINT fk_auth02b_revision_master FOREIGN KEY (id_incidencia_maestro)
    REFERENCES op_rh_v2_incidencias_maestro(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE op_rh_v2_marcaciones_crudas (
  id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  event_uuid CHAR(36) NOT NULL,
  occurred_at_utc DATETIME(6) NOT NULL,
  PRIMARY KEY (id), UNIQUE KEY uk_auth02b_punch_uuid (event_uuid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO op_rh_localidades (id, localidad) VALUES
  (1,'Fixture A'),(2,'Fixture B'),(3,'Fixture C'),(4,'Fixture D'),(5,'Fixture E'),
  (6,'Fixture F'),(7,'Fixture G'),(8,'Fixture H'),(9,'Fixture I');
INSERT INTO op_rh_puestos (id, puesto, status) VALUES
  (6,'Fixture position A',1),(7,'Fixture position B',1),(8,'Fixture position C',1),
  (9,'Fixture publisher',1),(13,'Fixture director',1);
INSERT INTO tb_usuarios (id, estatus, id_puesto) VALUES
  (1,0,9),(2,0,6),(3,0,7),(4,1,7),(5,0,9),(6,0,6),(7,0,13),
  (8,0,7),(9,0,13),(10,0,7),(11,0,8),(12,0,6);
INSERT INTO op_rh_v2_permission_grants
  (id,permission_key,principal_type,principal_id,granted,active,reason,source_task)
VALUES
  (1,'checador.incidencias.configurar','POSITION',9,1,1,'synthetic AUTH-02B fixture','AUTH02B_TEST'),
  (2,'checador.incidencias.crear','POSITION',6,1,1,'synthetic AUTH-02B fixture','AUTH02B_TEST'),
  (3,'checador.incidencias.corregir','POSITION',6,1,1,'synthetic AUTH-02B fixture','AUTH02B_TEST'),
  (4,'checador.incidencias.autorizar','POSITION',6,1,1,'synthetic AUTH-02B fixture','AUTH02B_TEST'),
  (5,'checador.incidencias.rechazar','POSITION',6,1,1,'synthetic AUTH-02B fixture','AUTH02B_TEST'),
  (6,'checador.incidencias.revocar','POSITION',6,1,1,'synthetic AUTH-02B fixture','AUTH02B_TEST'),
  (7,'checador.incidencias.crear','USER',2,0,1,'synthetic explicit denial','AUTH02B_TEST'),
  (8,'checador.incidencias.autorizar','POSITION',13,1,1,'synthetic AUTH-02C fixture','AUTH02C_TEST'),
  (9,'checador.incidencias.rechazar','POSITION',13,1,1,'synthetic AUTH-02C fixture','AUTH02C_TEST'),
  (10,'checador.incidencias.revocar','POSITION',13,1,1,'synthetic AUTH-02C fixture','AUTH02C_TEST'),
  (11,'checador.incidencias.crear','POSITION',7,1,1,'synthetic AUTH-02C fixture','AUTH02C_TEST'),
  (12,'checador.incidencias.corregir','POSITION',7,1,1,'synthetic AUTH-02C fixture','AUTH02C_TEST'),
  (13,'checador.incidencias.crear','USER',6,1,1,'synthetic AUTH-02C fixture','AUTH02C_TEST');
INSERT INTO op_rh_v2_attendance_policy_versions (id, workplace_id) VALUES (1,1);
INSERT INTO op_rh_v2_incidencias_maestro (id) VALUES (1);
INSERT INTO op_rh_v2_incidencias_revisiones
  (id,id_incidencia_maestro,revision_numero,estado_revision,creado_por_usuario_id,creado_at_utc)
VALUES (1,1,1,'PENDING_APPROVAL',1,'2026-01-01 00:00:00');
INSERT INTO op_rh_v2_marcaciones_crudas (id,event_uuid,occurred_at_utc)
VALUES (1,'00000000-0000-4000-8000-000000000001','2026-01-01 08:00:00.000000');
