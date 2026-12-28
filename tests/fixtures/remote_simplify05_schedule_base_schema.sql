-- Synthetic empty fixture only; never a source database dump.
CREATE TABLE op_rh_localidades (
  id INT NOT NULL PRIMARY KEY
) ENGINE=InnoDB;

CREATE TABLE op_rh_personal (
  id INT NOT NULL PRIMARY KEY,
  estado TINYINT NOT NULL
) ENGINE=InnoDB;

CREATE TABLE op_rh_v2_localidades_zonas_horarias (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  id_localidad INT NOT NULL,
  valido_desde DATE NOT NULL,
  valido_hasta DATE NULL,
  timezone_iana VARCHAR(64) NOT NULL,
  KEY ix_remote_s05_timezone (id_localidad, valido_desde, valido_hasta)
) ENGINE=InnoDB;

CREATE TABLE op_rh_v2_turnos_plantillas (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  clave VARCHAR(64) NOT NULL,
  version INT UNSIGNED NOT NULL DEFAULT 1,
  nombre VARCHAR(128) NOT NULL,
  tipo_turno VARCHAR(32) NOT NULL DEFAULT 'REGULAR',
  scope ENUM('GLOBAL','STATION') NOT NULL DEFAULT 'GLOBAL',
  id_estacion INT NULL DEFAULT NULL,
  scope_id INT GENERATED ALWAYS AS (COALESCE(id_estacion,0)) STORED,
  es_activo TINYINT(1) NOT NULL DEFAULT 1,
  creado_por_usuario_id INT NULL,
  creado_at DATETIME NULL,
  actualizado_at DATETIME NULL,
  UNIQUE KEY uk_remote_s05_template (scope_id, clave, version),
  KEY ix_remote_s05_template_station (scope, id_estacion, es_activo, nombre)
) ENGINE=InnoDB;

CREATE TABLE op_rh_v2_turnos_segmentos (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  id_plantilla INT UNSIGNED NOT NULL,
  ordinal TINYINT UNSIGNED NOT NULL,
  tipo_segmento VARCHAR(32) NOT NULL,
  hora_inicio_local TIME NOT NULL,
  hora_fin_local TIME NOT NULL,
  dia_offset_inicio TINYINT NOT NULL DEFAULT 0,
  dia_offset_fin TINYINT NOT NULL DEFAULT 0,
  UNIQUE KEY uk_remote_s05_segment (id_plantilla, ordinal),
  CONSTRAINT fk_remote_s05_segment_template FOREIGN KEY (id_plantilla)
    REFERENCES op_rh_v2_turnos_plantillas (id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE op_rh_v2_turnos_asignaciones (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  id_personal INT NOT NULL,
  id_estacion INT NOT NULL,
  id_plantilla INT UNSIGNED NULL,
  tipo_asignacion ENUM('HABITUAL','TEMPORAL') NOT NULL DEFAULT 'HABITUAL',
  dia_semana ENUM('LUNES','MARTES','MIERCOLES','JUEVES','VIERNES','SABADO','DOMINGO') NOT NULL,
  valido_desde DATE NOT NULL,
  valido_hasta DATE NULL,
  es_activo TINYINT(1) NOT NULL DEFAULT 1,
  creado_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  registrado_at_utc DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  creado_por_usuario_id INT NULL,
  actualizado_por_usuario_id INT NULL,
  motivo VARCHAR(255) NULL,
  id_cobertura_version BIGINT NULL,
  KEY ix_remote_s05_assignment_history (id_personal,id_estacion,dia_semana,valido_desde,valido_hasta),
  CONSTRAINT fk_remote_s05_assignment_template FOREIGN KEY (id_plantilla)
    REFERENCES op_rh_v2_turnos_plantillas (id) ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE op_rh_v2_jornadas_programadas (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  id_personal INT NOT NULL,
  id_estacion INT NOT NULL,
  fecha_jornada_local DATE NOT NULL,
  UNIQUE KEY uk_remote_s05_journey (id_personal,id_estacion,fecha_jornada_local)
) ENGINE=InnoDB;

CREATE TABLE op_rh_v2_turnos_audit_log (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  entity_type ENUM('TEMPLATE','ASSIGNMENT') NOT NULL,
  entity_id BIGINT UNSIGNED NOT NULL,
  operacion VARCHAR(32) NOT NULL,
  id_usuario_actor INT NOT NULL,
  id_estacion INT NOT NULL,
  id_personal INT NULL,
  tipo_asignacion ENUM('HABITUAL','TEMPORAL') NULL,
  valido_desde DATE NULL,
  valido_hasta DATE NULL,
  id_plantilla INT UNSIGNED NULL,
  version_plantilla INT UNSIGNED NULL,
  detalle_json JSON NULL,
  recorded_at_utc DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_remote_s05_audit_entity (entity_type,entity_id),
  KEY ix_remote_s05_audit_actor (id_usuario_actor,recorded_at_utc),
  KEY ix_remote_s05_audit_station (id_estacion,recorded_at_utc)
) ENGINE=InnoDB;

CREATE TRIGGER trg_remote_s05_audit_no_update BEFORE UPDATE ON op_rh_v2_turnos_audit_log
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='audit is immutable';
CREATE TRIGGER trg_remote_s05_audit_no_delete BEFORE DELETE ON op_rh_v2_turnos_audit_log
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='audit is immutable';

INSERT INTO op_rh_localidades (id) VALUES (1),(2);
INSERT INTO op_rh_personal (id,estado) VALUES (501,1),(502,1);
INSERT INTO op_rh_v2_localidades_zonas_horarias
  (id_localidad,valido_desde,valido_hasta,timezone_iana)
VALUES (1,'2020-01-01',NULL,'America/Mexico_City'),(2,'2020-01-01',NULL,'America/Mexico_City');

-- Historical reference row must remain unchanged after the new profile is created.
INSERT INTO op_rh_v2_turnos_plantillas
  (id,clave,version,nombre,tipo_turno,scope,id_estacion,es_activo,creado_por_usuario_id,creado_at,actualizado_at)
VALUES (900,'HISTORIC_LOCAL',1,'Horario histórico','REGULAR','STATION',1,1,90,UTC_TIMESTAMP(),UTC_TIMESTAMP());
INSERT INTO op_rh_v2_turnos_segmentos
  (id_plantilla,ordinal,tipo_segmento,hora_inicio_local,hora_fin_local,dia_offset_inicio,dia_offset_fin)
VALUES (900,1,'WORK','07:00:00','15:00:00',0,0);
INSERT INTO op_rh_v2_turnos_asignaciones
  (id_personal,id_estacion,id_plantilla,tipo_asignacion,dia_semana,valido_desde,valido_hasta,es_activo,
   creado_por_usuario_id,motivo)
VALUES (502,1,900,'HABITUAL','LUNES','2020-01-06','2020-01-13',0,90,'Histórico aislado');
INSERT INTO op_rh_v2_turnos_audit_log
  (entity_type,entity_id,operacion,id_usuario_actor,id_estacion,id_personal,tipo_asignacion,valido_desde,
   valido_hasta,id_plantilla,version_plantilla,detalle_json)
VALUES ('ASSIGNMENT',1,'LEGACY',90,1,502,'HABITUAL','2020-01-06','2020-01-13',900,1,
        JSON_OBJECT('fixture','historical-preservation'));
