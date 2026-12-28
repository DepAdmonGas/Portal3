-- Empty parent schema for REMOTE-SIMPLIFY-04 isolated service tests.
CREATE TABLE `tb_usuarios` (
    `id` INT NOT NULL,
    `estatus` TINYINT NOT NULL DEFAULT 0,
    `id_puesto` INT NOT NULL DEFAULT 25,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `op_rh_personal` (
    `id` INT NOT NULL,
    `id_estacion` INT NULL,
    `estado` TINYINT NOT NULL DEFAULT 1,
    `puesto` INT NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `tb_estaciones` (
    `id` INT NOT NULL,
    `numlista` INT NULL,
    `nombre` VARCHAR(120) NOT NULL DEFAULT '',
    `estatus` TINYINT NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `op_rh_localidades` (
    `id` INT NOT NULL,
    `numlista` INT NULL,
    `localidad` VARCHAR(120) NOT NULL DEFAULT '',
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `op_rh_v2_portal_worker_identity` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `id_usuario` INT NOT NULL,
    `id_personal` INT NOT NULL,
    `estado` VARCHAR(16) NOT NULL,
    PRIMARY KEY (`id`),
    KEY `identity_worker_actor` (`id_personal`,`id_usuario`,`estado`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `op_rh_personal_asistencia` (
    `id` INT NOT NULL,
    `id_personal` INT NOT NULL,
    `fecha` DATE NOT NULL,
    `hora` TIME NOT NULL,
    `tipo` VARCHAR(16) NOT NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO `tb_usuarios` (`id`,`estatus`,`id_puesto`) VALUES (1,0,25);
INSERT INTO `tb_estaciones` (`id`,`numlista`,`nombre`,`estatus`) VALUES
    (10,6,'Esmegas',0),
    (11,7,'Otra estación',0),
    (12,8,'Estación ambigua A',0),
    (13,8,'Estación ambigua B',0),
    (14,9,'Localidad ambigua',0),
    (15,10,'Estación inactiva',1);
INSERT INTO `op_rh_localidades` (`id`,`numlista`,`localidad`) VALUES
    (500,6,'Esmegas'),
    (501,7,'Otra localidad'),
    (502,8,'Localidad estación ambigua'),
    (503,9,'Localidad duplicada A'),
    (504,9,'Localidad duplicada B'),
    (505,10,'Localidad de estación inactiva');
INSERT INTO `op_rh_personal` (`id`,`id_estacion`,`estado`,`puesto`) VALUES
    (201,10,1,7),
    (202,10,1,7),
    (203,10,1,7),
    (204,10,1,7),
    (205,15,1,7),
    (206,12,1,7),
    (207,14,1,7),
    (208,10,1,7),
    (209,10,1,7),
    (210,10,1,7),
    (211,0,1,7),
    (212,10,0,7);
INSERT INTO `op_rh_v2_portal_worker_identity` (`id_usuario`,`id_personal`,`estado`) VALUES (1,209,'ACTIVE');
INSERT INTO `op_rh_personal_asistencia` (`id`,`id_personal`,`fecha`,`hora`,`tipo`) VALUES
    (9001,201,'2020-01-02','08:01:00','ENTRADA');
