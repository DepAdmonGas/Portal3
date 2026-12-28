-- Synthetic extension over remote_simplify05_schedule_base_schema.sql.
-- Contains no copied operational records.
ALTER TABLE op_rh_localidades
  ADD COLUMN numlista INT NULL,
  ADD COLUMN localidad VARCHAR(120) NOT NULL DEFAULT '';
UPDATE op_rh_localidades SET numlista=1, localidad='Localidad sintética central' WHERE id=1;
UPDATE op_rh_localidades SET numlista=2, localidad='Localidad de prueba' WHERE id=2;
INSERT INTO op_rh_localidades (id,numlista,localidad) VALUES (6,6,'Localidad sintética norte');

ALTER TABLE op_rh_personal
  ADD COLUMN id_estacion INT NULL,
  ADD COLUMN puesto INT NULL,
  ADD COLUMN nombre_completo VARCHAR(180) NOT NULL DEFAULT '',
  ADD COLUMN no_colaborador INT NULL;

CREATE TABLE tb_usuarios (
  id INT NOT NULL PRIMARY KEY,
  estatus TINYINT NOT NULL DEFAULT 0,
  id_puesto INT NOT NULL,
  id_gas INT NULL,
  nombre VARCHAR(180) NOT NULL DEFAULT '',
  usuario VARCHAR(80) NOT NULL DEFAULT ''
) ENGINE=InnoDB;
CREATE TABLE tb_puestos (
  id INT NOT NULL PRIMARY KEY,
  tipo_puesto VARCHAR(120) NOT NULL,
  estatus TINYINT NOT NULL DEFAULT 0
) ENGINE=InnoDB;
CREATE TABLE modulos (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  nombre VARCHAR(120) NOT NULL,
  clave VARCHAR(100) NOT NULL UNIQUE,
  ruta VARCHAR(255) NULL,
  icono VARCHAR(100) NULL,
  activo TINYINT NOT NULL DEFAULT 1
) ENGINE=InnoDB;
CREATE TABLE roles_modulos (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  modulo_id INT NOT NULL,
  puesto_id INT NOT NULL,
  leer TINYINT NOT NULL DEFAULT 0,
  crear TINYINT NOT NULL DEFAULT 0,
  editar TINYINT NOT NULL DEFAULT 0,
  eliminar TINYINT NOT NULL DEFAULT 0,
  descargar TINYINT NOT NULL DEFAULT 0
) ENGINE=InnoDB;
CREATE TABLE usuarios_modulos (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  modulo_id INT NOT NULL,
  usuario_id INT NOT NULL,
  leer TINYINT NOT NULL DEFAULT 0,
  crear TINYINT NOT NULL DEFAULT 0,
  editar TINYINT NOT NULL DEFAULT 0,
  eliminar TINYINT NOT NULL DEFAULT 0,
  descargar TINYINT NOT NULL DEFAULT 0
) ENGINE=InnoDB;
CREATE TABLE modulos_dpto_operativo (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  nombre VARCHAR(120) NOT NULL,
  clave VARCHAR(100) NOT NULL,
  ruta VARCHAR(255) NULL,
  icono VARCHAR(100) NULL,
  activo TINYINT NOT NULL DEFAULT 1
) ENGINE=InnoDB;
CREATE TABLE modulos_sub_dpto_operativo (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  id_modulo INT NOT NULL,
  nombre VARCHAR(120) NOT NULL,
  clave VARCHAR(100) NOT NULL,
  ruta VARCHAR(255) NULL,
  icono VARCHAR(100) NULL,
  activo TINYINT NOT NULL DEFAULT 1
) ENGINE=InnoDB;
CREATE TABLE op_rh_v2_permission_grants (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  permission_key VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  principal_type ENUM('POSITION','USER') NOT NULL,
  principal_id INT UNSIGNED NOT NULL,
  granted TINYINT(1) NOT NULL DEFAULT 1,
  active TINYINT(1) NOT NULL DEFAULT 1,
  valid_from_utc DATETIME(6) NULL,
  valid_until_utc DATETIME(6) NULL,
  reason VARCHAR(255) NOT NULL,
  source_task VARCHAR(96) NOT NULL,
  updated_by_user_id INT UNSIGNED NULL,
  created_at_utc DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at_utc DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_remote07_permission_grant (permission_key,principal_type,principal_id)
) ENGINE=InnoDB;
CREATE TABLE op_rh_puestos (
  id INT NOT NULL PRIMARY KEY,
  puesto VARCHAR(120) NOT NULL
) ENGINE=InnoDB;
CREATE TABLE tb_estaciones (
  id INT NOT NULL PRIMARY KEY,
  numlista INT NOT NULL,
  nombre VARCHAR(120) NOT NULL,
  estatus TINYINT NOT NULL DEFAULT 0,
  KEY ix_remote07_station_numlista (numlista)
) ENGINE=InnoDB;
CREATE TABLE tb_modulos_config (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  modulo_key VARCHAR(100) NOT NULL,
  tipo VARCHAR(64) NOT NULL,
  estaciones_soportadas JSON NULL,
  departamentos_soportados JSON NULL,
  tipo_departamento VARCHAR(64) NOT NULL,
  allow_all TINYINT(1) NOT NULL DEFAULT 0,
  placeholder VARCHAR(100) NULL,
  activo TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY uq_remote07_modulo_key (modulo_key)
) ENGINE=InnoDB;
CREATE TABLE op_rh_v2_shift_template_station_lineage (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  id_estacion INT NOT NULL,
  source_global_template_id INT UNSIGNED NOT NULL,
  source_global_clave VARCHAR(64) NOT NULL,
  source_global_version INT UNSIGNED NOT NULL,
  local_template_id INT UNSIGNED NOT NULL,
  local_clave VARCHAR(64) NOT NULL
) ENGINE=InnoDB;
CREATE TABLE op_token_telegram (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  id_usuario INT NOT NULL,
  token VARCHAR(32) NOT NULL,
  chat_id BIGINT NOT NULL DEFAULT 0,
  fecha_creacion DATETIME NULL,
  estatus TINYINT NOT NULL DEFAULT 0,
  KEY ix_remote07_telegram_user (id_usuario)
) ENGINE=InnoDB;

INSERT INTO tb_usuarios (id,estatus,id_puesto,nombre,usuario) VALUES
  (9001,0,7,'Cuenta vinculada sintética','cuenta-norte-sintetica'),
  (9002,0,7,'Cuenta recuperada sintética','cuenta-norte-recuperacion'),
  (9003,0,7,'Cuenta central sintética','cuenta-central-sintetica'),
  (9090,0,25,'Administrador fixture','admin-fixture'),
  (9091,0,7,'Operador no Sistemas fixture','operador-no-sistemas'),
  (9092,1,25,'Cuenta inactiva de Sistemas fixture','systems-inactive'),
  (9093,0,2,'Sistemas sin grants fixture','systems-position-two'),
  (9094,0,7,'Empleado sin localidad fixture','empleado-sin-localidad');
INSERT INTO tb_puestos (id,tipo_puesto,estatus) VALUES
  (2,'Sistemas',0),(7,'Asistente Administrativo',0),(25,'Departamento Sistemas',0);
INSERT INTO op_rh_puestos (id,puesto) VALUES (7,'Asistente Administrativo'),(25,'Sistemas');
INSERT INTO tb_estaciones (id,numlista,nombre,estatus) VALUES
  (1,1,'Localidad sintética central',0),(6,6,'Localidad sintética norte',0);
INSERT INTO tb_modulos_config
  (modulo_key,tipo,estaciones_soportadas,departamentos_soportados,tipo_departamento,allow_all,activo)
VALUES
  ('checador','stations_and_departments',JSON_ARRAY(1,6),JSON_ARRAY(1,6),'localidades',0,1);
INSERT INTO modulos (nombre,clave,ruta,icono,activo)
VALUES ('Administración de capacidades del Checador','configuracion-checador-capacidades',
        '/configuracion/checador/permisos-capacidades','ti ti-shield-lock',1);
INSERT INTO roles_modulos (modulo_id,puesto_id,leer,editar)
SELECT id,25,1,1 FROM modulos WHERE clave='configuracion-checador-capacidades';
INSERT INTO modulos_dpto_operativo (id,nombre,clave,ruta,icono,activo)
VALUES (2,'Recursos Humanos','recursos-humanos','/recursos-humanos','ti ti-users',1);
INSERT INTO modulos_sub_dpto_operativo (id,id_modulo,nombre,clave,ruta,icono,activo)
VALUES (63,2,'Checador','checador','/checador','ti ti-fingerprint',1);
INSERT INTO op_rh_v2_localidades_zonas_horarias
  (id_localidad,valido_desde,valido_hasta,timezone_iana)
VALUES (6,'2020-01-01',NULL,'America/Mexico_City');
INSERT INTO op_rh_personal (id,estado,id_estacion,puesto,nombre_completo,no_colaborador) VALUES
  (9300,1,1,7,'Empleado de prueba central',9300),
  (9312,1,6,7,'Empleado de prueba norte',9312),
  (9313,1,6,7,'Recuperación parcial',9313),
  (9315,1,6,7,'Empleado sin vínculo para probar capacidades UI',9315),
  (9320,1,6,7,'Autorización propia fixture',9320),
  (9314,1,6,7,'Vigencia parcial fixture',9314),
  (9321,1,NULL,7,'Vinculación sin localidad fixture',9321),
  (9322,1,NULL,7,'Vinculación de otro empleado sin localidad',9322);
INSERT INTO op_token_telegram (id_usuario,token,chat_id,fecha_creacion,estatus)
VALUES (9003,'pending-fixture',0,UTC_TIMESTAMP(),0);
