-- SOLO ENSAYO DESECHABLE. No contiene ni reproduce datos operativos.
-- Aproxima únicamente las columnas y dependencias observadas en la evidencia
-- de PREPROD. Los nombres/cuerpos de los ocho triggers heredados son sintéticos.

CREATE TABLE `tb_usuarios` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `estatus` TINYINT NOT NULL DEFAULT 1,
  `id_gas` INT(11) NOT NULL DEFAULT 1,
  `id_puesto` INT(11) NOT NULL DEFAULT 1,
  `nombre` VARCHAR(190) NOT NULL,
  `usuario` VARCHAR(100) CHARACTER SET utf8mb3 COLLATE utf8mb3_spanish_ci NOT NULL,
  `fecha_nacimiento` DATE NOT NULL,
  `fecha_ingreso` DATE NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_fixture_user_login` (`usuario`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

CREATE TABLE `op_rh_personal` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `id_estacion` INT(11) NOT NULL,
  `estado` TINYINT NOT NULL DEFAULT 1,
  `nombre_completo` VARCHAR(190) NOT NULL,
  `fecha_ingreso` DATE NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `op_rh_localidades` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `nombre` VARCHAR(100) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `tb_estaciones` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `nombre` VARCHAR(100) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=latin1 COLLATE=latin1_swedish_ci;

CREATE TABLE `op_rh_v2_marcaciones_crudas` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `id_dispositivo` INT(11) NOT NULL,
  `event_uuid` VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `referencia_externa_personal` VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `source_timestamp_raw` VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `fecha_hora_utc` DATETIME(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_idempotencia_dispositivo_event` (`id_dispositivo`,`event_uuid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `op_rh_v2_marcaciones_intentos_auditoria` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `id_usuario` INT(11) NOT NULL,
  `created_at_utc` DATETIME(6) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `op_rh_v2_jornadas_programadas` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `id_personal` INT(11) NOT NULL,
  `id_estacion` INT(11) NOT NULL,
  `fecha_jornada_local` DATE NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_fixture_shift_worker` (`id_personal`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `op_rh_v2_pareos_jornada` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `id_jornada_programada` BIGINT UNSIGNED NOT NULL,
  `id_personal` INT(11) NOT NULL,
  `fecha_jornada_local` DATE NOT NULL,
  `pair_state` VARCHAR(24) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_fixture_pair_worker_date` (`id_personal`,`fecha_jornada_local`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `op_rh_v2_calculos_jornada` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `id_jornada_programada` BIGINT UNSIGNED NOT NULL,
  `id_personal` INT(11) NOT NULL,
  `fecha_jornada_local` DATE NOT NULL,
  `calculation_state` VARCHAR(24) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_fixture_calculation_worker_date` (`id_personal`,`fecha_jornada_local`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `tb_usuarios` (`id`,`estatus`,`id_gas`,`id_puesto`,`nombre`,`usuario`,`fecha_nacimiento`,`fecha_ingreso`) VALUES
  (9001,1,1,1,'Fixture User A','fixture-user-a','1980-01-01','2020-01-01'),
  (9002,1,1,1,'Fixture User B','fixture-user-b','1981-01-01','2020-01-01');
INSERT INTO `tb_estaciones` (`id`,`nombre`) VALUES (8001,'Synthetic Station');
INSERT INTO `op_rh_localidades` (`id`,`nombre`) VALUES (9001,'Synthetic Locality');
INSERT INTO `op_rh_personal` (`id`,`id_estacion`,`estado`,`nombre_completo`,`fecha_ingreso`) VALUES
  (9011,8001,1,'Fixture Worker A','2020-01-01'),
  (9012,8001,1,'Fixture Worker B','2020-01-01');
INSERT INTO `op_rh_v2_marcaciones_crudas`
  (`id`,`id_dispositivo`,`event_uuid`,`referencia_externa_personal`,`source_timestamp_raw`,`fecha_hora_utc`) VALUES
  (1,7001,'fixture-biometric-001','fixture-worker-a','2026-12-20T08:00:00','2026-12-20 14:00:00.000000'),
  (2,7001,'fixture-biometric-002','fixture-worker-b','2026-12-20T09:00:00','2026-12-20 15:00:00.000000');
INSERT INTO `op_rh_v2_marcaciones_intentos_auditoria` (`id`,`id_usuario`,`created_at_utc`) VALUES
  (1,9001,'2026-12-20 14:01:00.000000'),
  (2,9002,'2026-12-20 15:01:00.000000');
INSERT INTO `op_rh_v2_jornadas_programadas` (`id`,`id_personal`,`id_estacion`,`fecha_jornada_local`) VALUES
  (8101,9011,8001,'2026-12-20'),
  (8102,9012,8001,'2026-12-20');
INSERT INTO `op_rh_v2_pareos_jornada` (`id`,`id_jornada_programada`,`id_personal`,`fecha_jornada_local`,`pair_state`) VALUES
  (8201,8101,9011,'2026-12-20','PAIRED'),
  (8202,8102,9012,'2026-12-20','PAIRED');
INSERT INTO `op_rh_v2_calculos_jornada` (`id`,`id_jornada_programada`,`id_personal`,`fecha_jornada_local`,`calculation_state`) VALUES
  (8301,8101,9011,'2026-12-20','CALCULATED'),
  (8302,8102,9012, '2026-12-20','CALCULATED');

-- Ocho triggers de fixture conservan únicamente la propiedad observada:
-- BEFORE UPDATE/DELETE inmutables. No pretenden reproducir nombres reales.
DELIMITER $$
CREATE TRIGGER `trg_fixture_raw_before_update` BEFORE UPDATE ON `op_rh_v2_marcaciones_crudas` FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture immutable raw'; END$$
CREATE TRIGGER `trg_fixture_raw_before_delete` BEFORE DELETE ON `op_rh_v2_marcaciones_crudas` FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture immutable raw'; END$$
CREATE TRIGGER `trg_fixture_attempts_before_update` BEFORE UPDATE ON `op_rh_v2_marcaciones_intentos_auditoria` FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture immutable attempts'; END$$
CREATE TRIGGER `trg_fixture_attempts_before_delete` BEFORE DELETE ON `op_rh_v2_marcaciones_intentos_auditoria` FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture immutable attempts'; END$$
CREATE TRIGGER `trg_fixture_pairs_before_update` BEFORE UPDATE ON `op_rh_v2_pareos_jornada` FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture immutable pairs'; END$$
CREATE TRIGGER `trg_fixture_pairs_before_delete` BEFORE DELETE ON `op_rh_v2_pareos_jornada` FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture immutable pairs'; END$$
CREATE TRIGGER `trg_fixture_calculations_before_update` BEFORE UPDATE ON `op_rh_v2_calculos_jornada` FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture immutable calculations'; END$$
CREATE TRIGGER `trg_fixture_calculations_before_delete` BEFORE DELETE ON `op_rh_v2_calculos_jornada` FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture immutable calculations'; END$$
DELIMITER ;
