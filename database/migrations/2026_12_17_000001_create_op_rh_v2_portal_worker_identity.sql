-- REMOTE-03: explicit Portal account <-> RH employee identity bridge.
-- Additive only. This migration is not to be run against production/Plesk
-- without a separately approved deployment procedure.

CREATE TABLE IF NOT EXISTS `op_rh_v2_portal_worker_identity` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `id_usuario` INT NOT NULL,
    `id_personal` INT NOT NULL,
    `valido_desde_utc` DATETIME(6) NOT NULL,
    `valido_hasta_utc` DATETIME(6) NULL,
    `estado` ENUM('ACTIVE','REVOKED') NOT NULL DEFAULT 'ACTIVE',
    `asignado_por_usuario_id` INT NOT NULL,
    `motivo` VARCHAR(500) NOT NULL,
    `autorizacion_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    `creado_at_utc` DATETIME(6) NOT NULL,
    `revocado_por_usuario_id` INT NULL,
    `revocado_at_utc` DATETIME(6) NULL,
    `motivo_revocacion` VARCHAR(500) NULL,
    `autorizacion_revocacion_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
    `active_user_key` INT GENERATED ALWAYS AS (
        CASE WHEN `estado` = 'ACTIVE' THEN `id_usuario` ELSE NULL END
    ) STORED,
    `active_worker_key` INT GENERATED ALWAYS AS (
        CASE WHEN `estado` = 'ACTIVE' THEN `id_personal` ELSE NULL END
    ) STORED,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_remote03_identity_active_user` (`active_user_key`),
    UNIQUE KEY `uq_remote03_identity_active_worker` (`active_worker_key`),
    KEY `ix_remote03_identity_worker_history` (`id_personal`, `id`),
    KEY `ix_remote03_identity_user_history` (`id_usuario`, `id`),
    CONSTRAINT `fk_remote03_identity_user`
        FOREIGN KEY (`id_usuario`) REFERENCES `tb_usuarios` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_remote03_identity_worker`
        FOREIGN KEY (`id_personal`) REFERENCES `op_rh_personal` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_remote03_identity_assigned_by`
        FOREIGN KEY (`asignado_por_usuario_id`) REFERENCES `tb_usuarios` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_remote03_identity_revoked_by`
        FOREIGN KEY (`revocado_por_usuario_id`) REFERENCES `tb_usuarios` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `chk_remote03_identity_validity`
        CHECK (`valido_hasta_utc` IS NULL OR `valido_hasta_utc` > `valido_desde_utc`),
    CONSTRAINT `chk_remote03_identity_reason`
        CHECK (CHAR_LENGTH(TRIM(`motivo`)) BETWEEN 5 AND 500),
    CONSTRAINT `chk_remote03_identity_authorization_json`
        CHECK (JSON_VALID(`autorizacion_json`)),
    CONSTRAINT `chk_remote03_identity_state`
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

CREATE TABLE IF NOT EXISTS `op_rh_v2_portal_worker_identity_audit` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `identity_id` BIGINT UNSIGNED NOT NULL,
    `event_type` ENUM('LINK','REVOKE') NOT NULL,
    `actor_usuario_id` INT NOT NULL,
    `permission_key` VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `authorization_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    `motivo` VARCHAR(500) NOT NULL,
    `before_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    `after_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    `created_at_utc` DATETIME(6) NOT NULL,
    PRIMARY KEY (`id`),
    KEY `ix_remote03_identity_audit_history` (`identity_id`, `id`),
    CONSTRAINT `fk_remote03_identity_audit_identity`
        FOREIGN KEY (`identity_id`) REFERENCES `op_rh_v2_portal_worker_identity` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_remote03_identity_audit_actor`
        FOREIGN KEY (`actor_usuario_id`) REFERENCES `tb_usuarios` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `chk_remote03_identity_audit_authorization_json`
        CHECK (JSON_VALID(`authorization_json`)),
    CONSTRAINT `chk_remote03_identity_audit_before_json`
        CHECK (JSON_VALID(`before_json`)),
    CONSTRAINT `chk_remote03_identity_audit_after_json`
        CHECK (JSON_VALID(`after_json`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DELIMITER $$

CREATE TRIGGER IF NOT EXISTS `trg_remote03_identity_before_insert`
BEFORE INSERT ON `op_rh_v2_portal_worker_identity`
FOR EACH ROW
BEGIN
    IF NEW.`estado` <> 'ACTIVE'
        OR NEW.`revocado_por_usuario_id` IS NOT NULL
        OR NEW.`revocado_at_utc` IS NOT NULL
        OR NEW.`motivo_revocacion` IS NOT NULL
        OR NEW.`autorizacion_revocacion_json` IS NOT NULL
        OR JSON_VALID(NEW.`autorizacion_json`) <> 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'REMOTE-03: el vínculo debe iniciar activo y autorizado.';
    END IF;
END$$

CREATE TRIGGER IF NOT EXISTS `trg_remote03_identity_before_update`
BEFORE UPDATE ON `op_rh_v2_portal_worker_identity`
FOR EACH ROW
BEGIN
    IF OLD.`estado` <> 'ACTIVE' OR NEW.`estado` <> 'REVOKED'
        OR NOT (NEW.`id` <=> OLD.`id`)
        OR NOT (NEW.`id_usuario` <=> OLD.`id_usuario`)
        OR NOT (NEW.`id_personal` <=> OLD.`id_personal`)
        OR NOT (NEW.`valido_desde_utc` <=> OLD.`valido_desde_utc`)
        OR NOT (NEW.`valido_hasta_utc` <=> OLD.`valido_hasta_utc`)
        OR NOT (NEW.`asignado_por_usuario_id` <=> OLD.`asignado_por_usuario_id`)
        OR NOT (NEW.`motivo` <=> OLD.`motivo`)
        OR NOT (NEW.`autorizacion_json` <=> OLD.`autorizacion_json`)
        OR NOT (NEW.`creado_at_utc` <=> OLD.`creado_at_utc`)
        OR NEW.`revocado_por_usuario_id` IS NULL
        OR NEW.`revocado_at_utc` IS NULL
        OR CHAR_LENGTH(TRIM(NEW.`motivo_revocacion`)) NOT BETWEEN 5 AND 500
        OR JSON_VALID(NEW.`autorizacion_revocacion_json`) <> 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'REMOTE-03: el historial de vínculo es inmutable salvo una revocación válida.';
    END IF;
END$$

CREATE TRIGGER IF NOT EXISTS `trg_remote03_identity_before_delete`
BEFORE DELETE ON `op_rh_v2_portal_worker_identity`
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'REMOTE-03: los vínculos históricos no se eliminan.';
END$$

CREATE TRIGGER IF NOT EXISTS `trg_remote03_identity_after_insert_audit`
AFTER INSERT ON `op_rh_v2_portal_worker_identity`
FOR EACH ROW
BEGIN
    INSERT INTO `op_rh_v2_portal_worker_identity_audit` (
        `identity_id`, `event_type`, `actor_usuario_id`, `permission_key`,
        `authorization_json`, `motivo`, `before_json`, `after_json`, `created_at_utc`
    ) VALUES (
        NEW.`id`, 'LINK', NEW.`asignado_por_usuario_id`,
        'checador.identidad.trabajador.vincular', NEW.`autorizacion_json`, NEW.`motivo`,
        JSON_OBJECT(),
        JSON_OBJECT(
            'id_usuario', NEW.`id_usuario`, 'id_personal', NEW.`id_personal`,
            'estado', NEW.`estado`, 'valido_desde_utc', NEW.`valido_desde_utc`,
            'valido_hasta_utc', NEW.`valido_hasta_utc`, 'asignado_por_usuario_id', NEW.`asignado_por_usuario_id`,
            'motivo', NEW.`motivo`, 'creado_at_utc', NEW.`creado_at_utc`
        ),
        UTC_TIMESTAMP(6)
    );
END$$

CREATE TRIGGER IF NOT EXISTS `trg_remote03_identity_after_update_audit`
AFTER UPDATE ON `op_rh_v2_portal_worker_identity`
FOR EACH ROW
BEGIN
    INSERT INTO `op_rh_v2_portal_worker_identity_audit` (
        `identity_id`, `event_type`, `actor_usuario_id`, `permission_key`,
        `authorization_json`, `motivo`, `before_json`, `after_json`, `created_at_utc`
    ) VALUES (
        NEW.`id`, 'REVOKE', NEW.`revocado_por_usuario_id`,
        'checador.identidad.trabajador.vincular', NEW.`autorizacion_revocacion_json`, NEW.`motivo_revocacion`,
        JSON_OBJECT(
            'id_usuario', OLD.`id_usuario`, 'id_personal', OLD.`id_personal`,
            'estado', OLD.`estado`, 'valido_desde_utc', OLD.`valido_desde_utc`,
            'valido_hasta_utc', OLD.`valido_hasta_utc`, 'asignado_por_usuario_id', OLD.`asignado_por_usuario_id`,
            'motivo', OLD.`motivo`, 'creado_at_utc', OLD.`creado_at_utc`
        ),
        JSON_OBJECT(
            'id_usuario', NEW.`id_usuario`, 'id_personal', NEW.`id_personal`,
            'estado', NEW.`estado`, 'valido_desde_utc', NEW.`valido_desde_utc`,
            'valido_hasta_utc', NEW.`valido_hasta_utc`, 'asignado_por_usuario_id', NEW.`asignado_por_usuario_id`,
            'motivo', NEW.`motivo`, 'creado_at_utc', NEW.`creado_at_utc`,
            'revocado_por_usuario_id', NEW.`revocado_por_usuario_id`, 'revocado_at_utc', NEW.`revocado_at_utc`,
            'motivo_revocacion', NEW.`motivo_revocacion`
        ),
        UTC_TIMESTAMP(6)
    );
END$$

CREATE TRIGGER IF NOT EXISTS `trg_remote03_identity_audit_before_update`
BEFORE UPDATE ON `op_rh_v2_portal_worker_identity_audit`
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'REMOTE-03: la auditoría de identidad laboral es inmutable.';
END$$

CREATE TRIGGER IF NOT EXISTS `trg_remote03_identity_audit_before_delete`
BEFORE DELETE ON `op_rh_v2_portal_worker_identity_audit`
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'REMOTE-03: la auditoría de identidad laboral no se puede eliminar.';
END$$

DELIMITER ;
