-- CONFIG-04C: local, one-time bootstrap evidence for the Systems Checador ACL.
-- This migration adds only its dedicated audit table and does not alter indexes
-- or rows in the canonical modulos/roles_modulos permission tables.
CREATE TABLE IF NOT EXISTS `portal3_acl_bootstrap_audit` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `operation_key` VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `event_type` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `module_key` VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `module_id` INT UNSIGNED NOT NULL,
    `target_position_id` INT NOT NULL,
    `actor_type` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `actor_identifier` VARCHAR(255) NOT NULL,
    `actor_os_uid` INT UNSIGNED NOT NULL,
    `database_principal` VARCHAR(255) NOT NULL,
    `authorization_reference` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `reason` VARCHAR(500) NOT NULL,
    `before_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    `after_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    `created_at_utc` DATETIME(6) NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_portal3_acl_bootstrap_operation` (`operation_key`),
    CONSTRAINT `chk_portal3_acl_bootstrap_before_json` CHECK (JSON_VALID(`before_json`)),
    CONSTRAINT `chk_portal3_acl_bootstrap_after_json` CHECK (JSON_VALID(`after_json`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DELIMITER $$

CREATE TRIGGER IF NOT EXISTS `trg_portal3_acl_bootstrap_audit_no_update`
BEFORE UPDATE ON `portal3_acl_bootstrap_audit`
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La auditoría de habilitación institucional es inmutable.';
END$$

CREATE TRIGGER IF NOT EXISTS `trg_portal3_acl_bootstrap_audit_no_delete`
BEFORE DELETE ON `portal3_acl_bootstrap_audit`
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La auditoría de habilitación institucional no se puede eliminar.';
END$$

DELIMITER ;
