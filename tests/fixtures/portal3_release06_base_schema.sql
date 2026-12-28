-- Synthetic Portal3 base schema only; disposable MariaDB tests, never production.
CREATE TABLE `tb_usuarios` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `estatus` TINYINT NOT NULL DEFAULT 0,
    `id_gas` INT NOT NULL DEFAULT 1,
    `id_puesto` INT NOT NULL DEFAULT 1,
    `nombre` VARCHAR(190) NOT NULL DEFAULT '',
    `usuario` VARCHAR(100) CHARACTER SET utf8mb3 COLLATE utf8mb3_spanish_ci NOT NULL DEFAULT '',
    `fecha_nacimiento` DATE NOT NULL,
    `fecha_ingreso` DATE NOT NULL,
    PRIMARY KEY (`id`),
    KEY `ix_release06_user_name` (`usuario`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

CREATE TABLE `op_rh_personal` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `id_estacion` INT NOT NULL,
    `estado` TINYINT NOT NULL DEFAULT 1,
    `nombre_completo` VARCHAR(190) NOT NULL DEFAULT '',
    `fecha_ingreso` DATE NOT NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `op_rh_localidades` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `nombre` VARCHAR(100) NOT NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=latin1 COLLATE=latin1_swedish_ci;

CREATE TABLE `tb_estaciones` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `nombre` VARCHAR(100) NOT NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `op_rh_personal_localidad_version` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `id_personal` INT NOT NULL,
    `id_localidad` INT NOT NULL,
    `vigente_desde` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    KEY `ix_release06_localidad_history` (`id_personal`, `id_localidad`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `op_rh_v2_permission_grants` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `usuario_id` INT NOT NULL,
    `permission_key` VARCHAR(100) NOT NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
