-- REMOTE-04: Portal3-managed, per-employee remote-attendance authorization.
-- Additive administrative policy only. It does not implement capture, OTP,
-- Telegram delivery, API writes, or changes to the frozen capture contract.

CREATE TABLE IF NOT EXISTS `op_rh_v2_portal_remote_attendance_authorizations` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `identity_id` BIGINT UNSIGNED NOT NULL,
    `workplace_id` INT NOT NULL,
    `estado` ENUM('ACTIVE','REVOKED') NOT NULL DEFAULT 'ACTIVE',
    `valido_desde_utc` DATETIME(6) NOT NULL,
    `valido_hasta_utc` DATETIME(6) NULL,
    `autorizado_por_usuario_id` INT NOT NULL,
    `motivo` VARCHAR(500) NOT NULL,
    `permission_key` VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `autorizacion_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    `creado_at_utc` DATETIME(6) NOT NULL,
    `revocado_por_usuario_id` INT NULL,
    `revocado_at_utc` DATETIME(6) NULL,
    `motivo_revocacion` VARCHAR(500) NULL,
    `autorizacion_revocacion_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
    PRIMARY KEY (`id`),
    KEY `ix_remote04_identity_window` (`identity_id`, `valido_desde_utc`, `valido_hasta_utc`, `estado`),
    KEY `ix_remote04_workplace_window` (`workplace_id`, `estado`, `valido_desde_utc`, `valido_hasta_utc`),
    KEY `ix_remote04_actor_history` (`autorizado_por_usuario_id`, `id`),
    CONSTRAINT `fk_remote04_authorization_identity`
        FOREIGN KEY (`identity_id`) REFERENCES `op_rh_v2_portal_worker_identity` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_remote04_authorization_workplace`
        FOREIGN KEY (`workplace_id`) REFERENCES `op_rh_localidades` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_remote04_authorization_actor`
        FOREIGN KEY (`autorizado_por_usuario_id`) REFERENCES `tb_usuarios` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_remote04_authorization_revoker`
        FOREIGN KEY (`revocado_por_usuario_id`) REFERENCES `tb_usuarios` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `chk_remote04_authorization_window`
        CHECK (`valido_hasta_utc` IS NULL OR `valido_hasta_utc` > `valido_desde_utc`),
    CONSTRAINT `chk_remote04_authorization_reason`
        CHECK (CHAR_LENGTH(TRIM(`motivo`)) BETWEEN 5 AND 500),
    CONSTRAINT `chk_remote04_authorization_permission`
        CHECK (`permission_key` = 'checador.asistencia.remota.administrar'),
    CONSTRAINT `chk_remote04_authorization_json`
        CHECK (JSON_VALID(`autorizacion_json`)),
    CONSTRAINT `chk_remote04_authorization_state`
        CHECK (
            (`estado` = 'ACTIVE' AND `revocado_por_usuario_id` IS NULL
                AND `revocado_at_utc` IS NULL AND `motivo_revocacion` IS NULL
                AND `autorizacion_revocacion_json` IS NULL)
            OR
            (`estado` = 'REVOKED' AND `revocado_por_usuario_id` IS NOT NULL
                AND `revocado_at_utc` IS NOT NULL
                AND CHAR_LENGTH(TRIM(`motivo_revocacion`)) BETWEEN 5 AND 500
                AND JSON_VALID(`autorizacion_revocacion_json`))
        )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `op_rh_v2_portal_remote_attendance_authorization_audit` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `authorization_id` BIGINT UNSIGNED NOT NULL,
    `workplace_id` INT NOT NULL,
    `event_type` ENUM('AUTHORIZE','REVOKE') NOT NULL,
    `actor_usuario_id` INT NOT NULL,
    `permission_key` VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `autorizacion_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    `motivo` VARCHAR(500) NOT NULL,
    `before_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    `after_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    `created_at_utc` DATETIME(6) NOT NULL,
    PRIMARY KEY (`id`),
    KEY `ix_remote04_audit_authorization` (`authorization_id`, `id`),
    KEY `ix_remote04_audit_workplace` (`workplace_id`, `id`),
    CONSTRAINT `fk_remote04_audit_authorization`
        FOREIGN KEY (`authorization_id`) REFERENCES `op_rh_v2_portal_remote_attendance_authorizations` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_remote04_audit_workplace`
        FOREIGN KEY (`workplace_id`) REFERENCES `op_rh_localidades` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_remote04_audit_actor`
        FOREIGN KEY (`actor_usuario_id`) REFERENCES `tb_usuarios` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `chk_remote04_audit_permission`
        CHECK (`permission_key` = 'checador.asistencia.remota.administrar'),
    CONSTRAINT `chk_remote04_audit_authorization_json`
        CHECK (JSON_VALID(`autorizacion_json`)),
    CONSTRAINT `chk_remote04_audit_before_json`
        CHECK (JSON_VALID(`before_json`)),
    CONSTRAINT `chk_remote04_audit_after_json`
        CHECK (JSON_VALID(`after_json`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DELIMITER $$

CREATE TRIGGER IF NOT EXISTS `trg_remote04_authorization_before_insert`
BEFORE INSERT ON `op_rh_v2_portal_remote_attendance_authorizations`
FOR EACH ROW
BEGIN
    DECLARE overlapping_count INT DEFAULT 0;
    DECLARE locked_identity_id BIGINT UNSIGNED DEFAULT 0;
    SELECT `id` INTO locked_identity_id
      FROM `op_rh_v2_portal_worker_identity`
     WHERE `id` = NEW.`identity_id`
     FOR UPDATE;
    IF locked_identity_id <> NEW.`identity_id` THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'REMOTE-04: la identidad laboral no está disponible.';
    END IF;
    IF NEW.`estado` <> 'ACTIVE'
        OR NEW.`revocado_por_usuario_id` IS NOT NULL
        OR NEW.`revocado_at_utc` IS NOT NULL
        OR NEW.`motivo_revocacion` IS NOT NULL
        OR NEW.`autorizacion_revocacion_json` IS NOT NULL
        OR NEW.`permission_key` <> 'checador.asistencia.remota.administrar'
        OR JSON_VALID(NEW.`autorizacion_json`) <> 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'REMOTE-04: la autorización debe iniciar activa y autorizada.';
    END IF;

    SELECT COUNT(*) INTO overlapping_count
      FROM `op_rh_v2_portal_remote_attendance_authorizations` AS existing
     WHERE existing.`identity_id` = NEW.`identity_id`
       AND existing.`estado` = 'ACTIVE'
       AND (existing.`valido_hasta_utc` IS NULL OR existing.`valido_hasta_utc` > NEW.`valido_desde_utc`)
       AND (NEW.`valido_hasta_utc` IS NULL OR existing.`valido_desde_utc` < NEW.`valido_hasta_utc`);
    IF overlapping_count > 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'REMOTE-04: el intervalo se superpone con otra autorización.';
    END IF;
END$$

CREATE TRIGGER IF NOT EXISTS `trg_remote04_authorization_before_update`
BEFORE UPDATE ON `op_rh_v2_portal_remote_attendance_authorizations`
FOR EACH ROW
BEGIN
    IF OLD.`estado` <> 'ACTIVE' OR NEW.`estado` <> 'REVOKED'
        OR NOT (NEW.`id` <=> OLD.`id`)
        OR NOT (NEW.`identity_id` <=> OLD.`identity_id`)
        OR NOT (NEW.`workplace_id` <=> OLD.`workplace_id`)
        OR NOT (NEW.`valido_desde_utc` <=> OLD.`valido_desde_utc`)
        OR NOT (NEW.`valido_hasta_utc` <=> OLD.`valido_hasta_utc`)
        OR NOT (NEW.`autorizado_por_usuario_id` <=> OLD.`autorizado_por_usuario_id`)
        OR NOT (NEW.`motivo` <=> OLD.`motivo`)
        OR NOT (NEW.`permission_key` <=> OLD.`permission_key`)
        OR NOT (NEW.`autorizacion_json` <=> OLD.`autorizacion_json`)
        OR NOT (NEW.`creado_at_utc` <=> OLD.`creado_at_utc`)
        OR NEW.`revocado_por_usuario_id` IS NULL
        OR NEW.`revocado_at_utc` IS NULL
        OR CHAR_LENGTH(TRIM(NEW.`motivo_revocacion`)) NOT BETWEEN 5 AND 500
        OR JSON_VALID(NEW.`autorizacion_revocacion_json`) <> 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'REMOTE-04: la autorización es inmutable salvo una revocación válida.';
    END IF;
END$$

CREATE TRIGGER IF NOT EXISTS `trg_remote04_authorization_before_delete`
BEFORE DELETE ON `op_rh_v2_portal_remote_attendance_authorizations`
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'REMOTE-04: las autorizaciones históricas no se eliminan.';
END$$

CREATE TRIGGER IF NOT EXISTS `trg_remote04_authorization_after_insert_audit`
AFTER INSERT ON `op_rh_v2_portal_remote_attendance_authorizations`
FOR EACH ROW
BEGIN
    INSERT INTO `op_rh_v2_portal_remote_attendance_authorization_audit` (
        `authorization_id`, `workplace_id`, `event_type`, `actor_usuario_id`, `permission_key`,
        `autorizacion_json`, `motivo`, `before_json`, `after_json`, `created_at_utc`
    ) VALUES (
        NEW.`id`, NEW.`workplace_id`, 'AUTHORIZE', NEW.`autorizado_por_usuario_id`, NEW.`permission_key`,
        NEW.`autorizacion_json`, NEW.`motivo`, '{}',
        JSON_OBJECT('identity_id', NEW.`identity_id`, 'estado', NEW.`estado`,
            'valido_desde_utc', NEW.`valido_desde_utc`, 'valido_hasta_utc', NEW.`valido_hasta_utc`,
            'autorizado_por_usuario_id', NEW.`autorizado_por_usuario_id`), UTC_TIMESTAMP(6)
    );
END$$

CREATE TRIGGER IF NOT EXISTS `trg_remote04_authorization_after_update_audit`
AFTER UPDATE ON `op_rh_v2_portal_remote_attendance_authorizations`
FOR EACH ROW
BEGIN
    INSERT INTO `op_rh_v2_portal_remote_attendance_authorization_audit` (
        `authorization_id`, `workplace_id`, `event_type`, `actor_usuario_id`, `permission_key`,
        `autorizacion_json`, `motivo`, `before_json`, `after_json`, `created_at_utc`
    ) VALUES (
        NEW.`id`, NEW.`workplace_id`, 'REVOKE', NEW.`revocado_por_usuario_id`, NEW.`permission_key`,
        NEW.`autorizacion_revocacion_json`, NEW.`motivo_revocacion`,
        JSON_OBJECT('identity_id', OLD.`identity_id`, 'estado', OLD.`estado`,
            'valido_desde_utc', OLD.`valido_desde_utc`, 'valido_hasta_utc', OLD.`valido_hasta_utc`,
            'autorizado_por_usuario_id', OLD.`autorizado_por_usuario_id`),
        JSON_OBJECT('identity_id', NEW.`identity_id`, 'estado', NEW.`estado`,
            'valido_desde_utc', NEW.`valido_desde_utc`, 'valido_hasta_utc', NEW.`valido_hasta_utc`,
            'revocado_por_usuario_id', NEW.`revocado_por_usuario_id`, 'revocado_at_utc', NEW.`revocado_at_utc`),
        UTC_TIMESTAMP(6)
    );
END$$

CREATE TRIGGER IF NOT EXISTS `trg_remote04_audit_before_update`
BEFORE UPDATE ON `op_rh_v2_portal_remote_attendance_authorization_audit`
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'REMOTE-04: la auditoría es inmutable.';
END$$

CREATE TRIGGER IF NOT EXISTS `trg_remote04_audit_before_delete`
BEFORE DELETE ON `op_rh_v2_portal_remote_attendance_authorization_audit`
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'REMOTE-04: la auditoría no se puede eliminar.';
END$$

DELIMITER ;
