-- ROL-05 candidate only. Do not install in institutional or PREPROD databases
-- before owner approval and target-schema verification.
-- Local read-only metadata verified 2026-12-10:
-- op_rh_localidades.id INT signed; tb_usuarios.id INT signed.
-- Recheck those exact types on each deployment target before installation.
-- M03 assignment IDs are BIGINT UNSIGNED; habitual assignment/template refs are
-- captured in the server-generated immutable JSON snapshot, not client input.

CREATE TABLE op_rh_v2_turnos_confirmaciones_periodo (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    localidad_id INT NOT NULL,
    periodicidad ENUM('SEMANAL', 'QUINCENAL') NOT NULL,
    periodo_anio SMALLINT UNSIGNED NOT NULL,
    periodo_numero SMALLINT UNSIGNED NOT NULL,
    fecha_inicio DATE NOT NULL,
    fecha_fin DATE NOT NULL,
    revision_no INT UNSIGNED NOT NULL,
    confirmacion_anterior_id BIGINT UNSIGNED NULL,
    responsable_usuario_id INT NOT NULL,
    confirmada_en_utc DATETIME(6) NOT NULL,
    snapshot_json LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    snapshot_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    idempotency_key_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    payload_fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_rol05_period_revision
        (localidad_id, periodicidad, periodo_anio, periodo_numero, fecha_inicio, fecha_fin, revision_no),
    UNIQUE KEY uq_rol05_id_localidad (id, localidad_id),
    UNIQUE KEY uq_rol05_previous_branch (confirmacion_anterior_id),
    UNIQUE KEY uq_rol05_actor_idempotency (responsable_usuario_id, idempotency_key_sha256),
    KEY ix_rol05_previous_locality (confirmacion_anterior_id, localidad_id),
    CONSTRAINT chk_rol05_period_number CHECK (
        (periodicidad = 'SEMANAL' AND periodo_numero BETWEEN 1 AND 53)
        OR (periodicidad = 'QUINCENAL' AND periodo_numero BETWEEN 1 AND 24)
    ),
    CONSTRAINT chk_rol05_period_revision CHECK (periodo_anio BETWEEN 1 AND 9998 AND revision_no > 0),
    CONSTRAINT chk_rol05_date_range CHECK (fecha_fin >= fecha_inicio),
    CONSTRAINT chk_rol05_snapshot_json CHECK (JSON_VALID(snapshot_json)),
    CONSTRAINT chk_rol05_hash_lengths CHECK (
        CHAR_LENGTH(snapshot_sha256) = 64
        AND CHAR_LENGTH(idempotency_key_sha256) = 64
        AND CHAR_LENGTH(payload_fingerprint) = 64
    ),
    CONSTRAINT fk_rol05_localidad
        FOREIGN KEY (localidad_id) REFERENCES op_rh_localidades (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_rol05_responsable
        FOREIGN KEY (responsable_usuario_id) REFERENCES tb_usuarios (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_rol05_previous_locality
        FOREIGN KEY (confirmacion_anterior_id, localidad_id)
        REFERENCES op_rh_v2_turnos_confirmaciones_periodo (id, localidad_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DELIMITER $$

CREATE TRIGGER trg_rol05_validate_confirmation
BEFORE INSERT ON op_rh_v2_turnos_confirmaciones_periodo
FOR EACH ROW
BEGIN
    DECLARE parent_revision INT UNSIGNED DEFAULT 0;
    DECLARE parent_cadence VARCHAR(16) DEFAULT '';
    DECLARE parent_year SMALLINT UNSIGNED DEFAULT 0;
    DECLARE parent_number SMALLINT UNSIGNED DEFAULT 0;
    DECLARE parent_start DATE DEFAULT NULL;
    DECLARE parent_end DATE DEFAULT NULL;
    DECLARE parent_found TINYINT DEFAULT 1;
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET parent_found = 0;

    IF NEW.periodo_anio = 0 OR NEW.revision_no = 0
        OR JSON_VALID(NEW.snapshot_json) <> 1
        OR CHAR_LENGTH(NEW.snapshot_sha256) <> 64
        OR CHAR_LENGTH(NEW.idempotency_key_sha256) <> 64
        OR CHAR_LENGTH(NEW.payload_fingerprint) <> 64 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La confirmación ROL-05 contiene datos inválidos.';
    END IF;

    IF NEW.periodicidad = 'SEMANAL' THEN
        IF NEW.periodo_numero > 53 OR DATEDIFF(NEW.fecha_fin, NEW.fecha_inicio) <> 6 THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El rango semanal ROL-05 no es válido.';
        END IF;
    ELSEIF NEW.periodicidad = 'QUINCENAL' THEN
        IF NEW.periodo_numero > 24
            OR DAY(NEW.fecha_inicio) NOT IN (1, 16)
            OR (DAY(NEW.fecha_inicio) = 1 AND
                (DAY(NEW.fecha_fin) <> 15 OR MONTH(NEW.fecha_fin) <> MONTH(NEW.fecha_inicio)
                 OR YEAR(NEW.fecha_fin) <> YEAR(NEW.fecha_inicio)))
            OR (DAY(NEW.fecha_inicio) = 16 AND NEW.fecha_fin <> LAST_DAY(NEW.fecha_inicio))
            OR NEW.periodo_numero <> ((MONTH(NEW.fecha_inicio) - 1) * 2)
                + IF(DAY(NEW.fecha_inicio) = 1, 1, 2) THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El rango quincenal ROL-05 no es válido.';
        END IF;
    ELSE
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La periodicidad ROL-05 no es válida.';
    END IF;

    IF NEW.confirmacion_anterior_id IS NULL THEN
        IF NEW.revision_no <> 1 THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La primera revisión debe ser revisión 1.';
        END IF;
    ELSE
        SELECT revision_no, periodicidad, periodo_anio, periodo_numero, fecha_inicio, fecha_fin
          INTO parent_revision, parent_cadence, parent_year, parent_number, parent_start, parent_end
          FROM op_rh_v2_turnos_confirmaciones_periodo
         WHERE id = NEW.confirmacion_anterior_id
           AND localidad_id = NEW.localidad_id;

        IF parent_found = 0
            OR NEW.revision_no <> parent_revision + 1
            OR NEW.periodicidad <> parent_cadence
            OR NEW.periodo_anio <> parent_year
            OR NEW.periodo_numero <> parent_number
            OR NEW.fecha_inicio <> parent_start
            OR NEW.fecha_fin <> parent_end THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La revisión anterior no pertenece al mismo periodo y localidad.';
        END IF;
    END IF;
END$$

CREATE TRIGGER trg_rol05_no_update
BEFORE UPDATE ON op_rh_v2_turnos_confirmaciones_periodo
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Las confirmaciones ROL-05 son inmutables.';
END$$

CREATE TRIGGER trg_rol05_no_delete
BEFORE DELETE ON op_rh_v2_turnos_confirmaciones_periodo
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El historial ROL-05 no se puede eliminar.';
END$$

DELIMITER ;
