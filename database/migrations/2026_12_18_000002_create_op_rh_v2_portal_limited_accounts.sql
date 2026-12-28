-- REMOTE-SIMPLIFY-03: marker and immutable audit for accounts created for
-- an existing active RH employee, restricted by the Portal auth route guard.
-- Apply only after the approved REMOTE-03 identity migration is present.

-- The account-creation form does not collect date of birth. NULL represents
-- unavailable source data; no sentinel or synthetic date is written.
ALTER TABLE `tb_usuarios` MODIFY COLUMN `fecha_nacimiento` DATE NULL;
ALTER TABLE `tb_usuarios`
    ADD COLUMN IF NOT EXISTS `portal_access_profile` ENUM('STANDARD', 'ATTENDANCE_LIMITED') NOT NULL DEFAULT 'STANDARD';

CREATE TABLE IF NOT EXISTS `op_rh_v2_portal_limited_account` (
    `id_usuario` INT NOT NULL,
    `profile_key` VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `created_by_usuario_id` INT NOT NULL,
    `reason` VARCHAR(500) NOT NULL,
    `authorization_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    `created_at_utc` DATETIME(6) NOT NULL,
    PRIMARY KEY (`id_usuario`),
    KEY `ix_remote03_limited_account_actor_time` (`created_by_usuario_id`, `created_at_utc`),
    CONSTRAINT `fk_remote03_limited_account_user`
        FOREIGN KEY (`id_usuario`) REFERENCES `tb_usuarios` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_remote03_limited_account_actor`
        FOREIGN KEY (`created_by_usuario_id`) REFERENCES `tb_usuarios` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `chk_remote03_limited_account_profile`
        CHECK (`profile_key` = 'ATTENDANCE_LIMITED'),
    CONSTRAINT `chk_remote03_limited_account_reason`
        CHECK (CHAR_LENGTH(TRIM(`reason`)) BETWEEN 5 AND 500),
    CONSTRAINT `chk_remote03_limited_account_authorization_json`
        CHECK (JSON_VALID(`authorization_json`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `op_rh_v2_portal_limited_account_audit` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `id_usuario` INT NOT NULL,
    `event_type` ENUM('ACCOUNT_CREATED') NOT NULL,
    `actor_usuario_id` INT NOT NULL,
    `reason` VARCHAR(500) NOT NULL,
    `authorization_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    `before_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    `after_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    `created_at_utc` DATETIME(6) NOT NULL,
    PRIMARY KEY (`id`),
    KEY `ix_remote03_limited_account_audit_user` (`id_usuario`, `id`),
    KEY `ix_remote03_limited_account_audit_actor` (`actor_usuario_id`, `id`),
    CONSTRAINT `fk_remote03_limited_audit_profile`
        FOREIGN KEY (`id_usuario`) REFERENCES `op_rh_v2_portal_limited_account` (`id_usuario`) ON DELETE RESTRICT,
    CONSTRAINT `fk_remote03_limited_audit_actor`
        FOREIGN KEY (`actor_usuario_id`) REFERENCES `tb_usuarios` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `chk_remote03_limited_audit_authorization_json`
        CHECK (JSON_VALID(`authorization_json`)),
    CONSTRAINT `chk_remote03_limited_audit_before_json`
        CHECK (JSON_VALID(`before_json`)),
    CONSTRAINT `chk_remote03_limited_audit_after_json`
        CHECK (JSON_VALID(`after_json`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DELIMITER $$

CREATE TRIGGER IF NOT EXISTS `trg_remote03_limited_account_before_insert`
BEFORE INSERT ON `op_rh_v2_portal_limited_account`
FOR EACH ROW
BEGIN
    IF NEW.`profile_key` <> 'ATTENDANCE_LIMITED'
        OR NEW.`created_by_usuario_id` = NEW.`id_usuario`
        OR CHAR_LENGTH(TRIM(NEW.`reason`)) NOT BETWEEN 5 AND 500
        OR JSON_VALID(NEW.`authorization_json`) <> 1
        OR NOT EXISTS (
            SELECT 1 FROM `tb_usuarios` u
            WHERE u.`id` = NEW.`id_usuario` AND u.`estatus` = 0
              AND u.`portal_access_profile` = 'ATTENDANCE_LIMITED'
        )
        OR NOT EXISTS (
            SELECT 1 FROM `op_rh_v2_portal_worker_identity` i
            WHERE i.`id_usuario` = NEW.`id_usuario` AND i.`estado` = 'ACTIVE'
        ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'REMOTE-SIMPLIFY-03: el perfil limitado requiere una cuenta activa, vínculo laboral y autorización válidos.';
    END IF;
END$$

CREATE TRIGGER IF NOT EXISTS `trg_remote03_limited_account_after_insert_audit`
AFTER INSERT ON `op_rh_v2_portal_limited_account`
FOR EACH ROW
BEGIN
    DECLARE v_worker_id INT;
    DECLARE v_username VARCHAR(50);
    DECLARE v_position_id INT;
    DECLARE v_station_id INT;

    SELECT i.`id_personal`, u.`usuario`, u.`id_puesto`, u.`id_gas`
      INTO v_worker_id, v_username, v_position_id, v_station_id
      FROM `op_rh_v2_portal_worker_identity` i
      JOIN `tb_usuarios` u ON u.`id` = i.`id_usuario`
     WHERE i.`id_usuario` = NEW.`id_usuario` AND i.`estado` = 'ACTIVE'
     ORDER BY i.`id` DESC LIMIT 1;

    INSERT INTO `op_rh_v2_portal_limited_account_audit` (
        `id_usuario`, `event_type`, `actor_usuario_id`, `reason`,
        `authorization_json`, `before_json`, `after_json`, `created_at_utc`
    ) VALUES (
        NEW.`id_usuario`, 'ACCOUNT_CREATED', NEW.`created_by_usuario_id`, NEW.`reason`,
        NEW.`authorization_json`, JSON_OBJECT(),
        JSON_OBJECT(
            'account_user_id', NEW.`id_usuario`, 'rh_employee_id', v_worker_id,
            'username', v_username, 'position_id', v_position_id,
            'physical_station_id', v_station_id, 'profile_key', NEW.`profile_key`,
            'created_by_user_id', NEW.`created_by_usuario_id`, 'created_at_utc', NEW.`created_at_utc`
        ), UTC_TIMESTAMP(6)
    );
END$$

CREATE TRIGGER IF NOT EXISTS `trg_remote03_limited_account_before_update`
BEFORE UPDATE ON `op_rh_v2_portal_limited_account`
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'REMOTE-SIMPLIFY-03: el perfil limitado es inmutable.';
END$$

CREATE TRIGGER IF NOT EXISTS `trg_remote03_limited_account_before_delete`
BEFORE DELETE ON `op_rh_v2_portal_limited_account`
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'REMOTE-SIMPLIFY-03: el historial de cuentas limitadas no se elimina.';
END$$

CREATE TRIGGER IF NOT EXISTS `trg_remote03_limited_audit_before_update`
BEFORE UPDATE ON `op_rh_v2_portal_limited_account_audit`
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'REMOTE-SIMPLIFY-03: la auditoría de cuentas limitadas es inmutable.';
END$$

CREATE TRIGGER IF NOT EXISTS `trg_remote03_limited_audit_before_delete`
BEFORE DELETE ON `op_rh_v2_portal_limited_account_audit`
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'REMOTE-SIMPLIFY-03: la auditoría de cuentas limitadas no se puede eliminar.';
END$$

CREATE TRIGGER IF NOT EXISTS `trg_remote03_limited_user_profile_before_update`
BEFORE UPDATE ON `tb_usuarios`
FOR EACH ROW
BEGIN
    IF OLD.`portal_access_profile` <> NEW.`portal_access_profile` THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'REMOTE-SIMPLIFY-03: el perfil de acceso se establece al crear la cuenta y no se modifica.';
    END IF;
END$$

DELIMITER ;
