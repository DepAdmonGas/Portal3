-- Disposable synthetic schema for REMOTE-SIMPLIFY-03 tests only.
CREATE TABLE `tb_usuarios` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `estatus` TINYINT NOT NULL DEFAULT 0,
    `id_gas` INT NOT NULL DEFAULT 1,
    `id_puesto` INT NOT NULL DEFAULT 1,
    `nombre` VARCHAR(190) NOT NULL DEFAULT '',
    `usuario` VARCHAR(100) CHARACTER SET utf8mb3 COLLATE utf8mb3_spanish_ci NOT NULL DEFAULT '',
    `email` VARCHAR(190) NOT NULL DEFAULT '',
    `telefono` VARCHAR(50) NOT NULL DEFAULT '',
    `password` VARCHAR(255) NOT NULL DEFAULT '',
    `password_hash` VARCHAR(255) NULL,
    `fecha_nacimiento` DATE NOT NULL,
    `fecha_ingreso` DATE NOT NULL,
    `estado_civil` VARCHAR(40) NOT NULL DEFAULT '',
    `seguro_social` VARCHAR(60) NOT NULL DEFAULT '',
    `domicilio` VARCHAR(255) NOT NULL DEFAULT '',
    `firma` VARCHAR(1000) NOT NULL DEFAULT '',
    `bitacora_app` TINYINT NOT NULL DEFAULT 0,
    `responsabilidad_sgm` VARCHAR(255) NOT NULL DEFAULT '',
    PRIMARY KEY (`id`),
    KEY `ix_user_name_fixture` (`usuario`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_spanish_ci;

CREATE TABLE `op_rh_personal` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `id_estacion` INT NOT NULL,
    `estado` TINYINT NOT NULL DEFAULT 1,
    `nombre_completo` VARCHAR(190) NOT NULL DEFAULT '',
    `fecha_ingreso` DATE NOT NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `tb_estaciones` (
    `id` INT NOT NULL,
    `estatus` TINYINT NOT NULL DEFAULT 0,
    `nombre` VARCHAR(100) NOT NULL DEFAULT '',
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `tb_puestos` (
    `id` INT NOT NULL,
    `tipo_puesto` VARCHAR(100) NOT NULL,
    `estatus` TINYINT NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `roles_modulos` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `puesto_id` INT NOT NULL,
    `modulo_id` INT NOT NULL,
    `leer` TINYINT NOT NULL DEFAULT 0,
    `crear` TINYINT NOT NULL DEFAULT 0,
    `editar` TINYINT NOT NULL DEFAULT 0,
    `eliminar` TINYINT NOT NULL DEFAULT 0,
    `descargar` TINYINT NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `ix_roles_modules_position` (`puesto_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `tb_estaciones` (`id`, `estatus`, `nombre`) VALUES (4, 0, 'Estación fixture');
INSERT INTO `tb_puestos` (`id`, `tipo_puesto`, `estatus`) VALUES
    (6, 'Encargado', 0), (25, 'Departamento Sistemas', 0), (26, 'Invitado', 0);
INSERT INTO `tb_usuarios` (`id`, `estatus`, `id_gas`, `id_puesto`, `nombre`, `usuario`, `fecha_nacimiento`, `fecha_ingreso`) VALUES
    (101, 0, 4, 25, 'Administrador fixture', 'admin-fixture', '1980-01-01', '2020-01-01'),
    (102, 0, 4, 6, 'Cuenta existente fixture', 'existing-fixture', '1981-01-01', '2020-01-01');
INSERT INTO `op_rh_personal` (`id`, `id_estacion`, `estado`, `nombre_completo`, `fecha_ingreso`) VALUES
    (201, 4, 1, 'Empleado con cuenta fixture', '2020-01-01'),
    (202, 4, 1, 'Empleado sin cuenta fixture', '2021-02-03'),
    (203, 4, 1, 'Empleado rollback fixture', '2022-03-04');
