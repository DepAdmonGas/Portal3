-- Portal3: ejecutar después de las migraciones de password_hash y auth_version.
ALTER TABLE `tb_usuarios`
    ADD COLUMN IF NOT EXISTS `two_factor_enabled` TINYINT(1) NOT NULL DEFAULT 0
        AFTER `responsabilidad_sgm`,
    ADD COLUMN IF NOT EXISTS `two_factor_secret` VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NULL
        AFTER `two_factor_enabled`,
    ADD COLUMN IF NOT EXISTS `two_factor_backup_codes` LONGTEXT NULL
        AFTER `two_factor_secret`,
    ADD COLUMN IF NOT EXISTS `two_factor_last_step` BIGINT UNSIGNED NULL
        AFTER `two_factor_backup_codes`;
