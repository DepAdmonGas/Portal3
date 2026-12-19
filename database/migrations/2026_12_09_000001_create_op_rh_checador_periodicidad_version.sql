-- PER-02B: versioned Checador payroll cadence per canonical locality.
-- Install only after reviewing the schema against the target MariaDB version.
-- This file intentionally does not seed locality classifications.

CREATE TABLE op_rh_checador_periodicidad_version (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    localidad_id INT NOT NULL,
    revision_no INT UNSIGNED NOT NULL,
    periodicidad ENUM('SEMANAL', 'QUINCENAL') NOT NULL,
    vigencia_desde DATE NOT NULL,
    supersedes_id BIGINT UNSIGNED NULL,
    responsable_usuario_id INT NOT NULL,
    registrada_en_utc DATETIME(6) NOT NULL,
    motivo VARCHAR(500) NOT NULL,
    idempotency_key_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    payload_fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_checador_periodicidad_local_revision (localidad_id, revision_no),
    UNIQUE KEY uq_checador_periodicidad_local_vigencia (localidad_id, vigencia_desde),
    UNIQUE KEY uq_checador_periodicidad_supersedes (supersedes_id),
    UNIQUE KEY uq_checador_periodicidad_idempotencia (idempotency_key_sha256),
    UNIQUE KEY uq_checador_periodicidad_id_local (id, localidad_id),
    KEY ix_checador_periodicidad_localidad_fecha (localidad_id, vigencia_desde, revision_no),
    CONSTRAINT chk_checador_periodicidad_revision CHECK (revision_no > 0),
    CONSTRAINT chk_checador_periodicidad_reason CHECK (CHAR_LENGTH(TRIM(motivo)) > 0),
    CONSTRAINT chk_checador_periodicidad_parent CHECK (
        (revision_no = 1 AND supersedes_id IS NULL)
        OR (revision_no > 1 AND supersedes_id IS NOT NULL)
    ),
    CONSTRAINT fk_checador_periodicidad_localidad
        FOREIGN KEY (localidad_id) REFERENCES op_rh_localidades (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_checador_periodicidad_responsable
        FOREIGN KEY (responsable_usuario_id) REFERENCES tb_usuarios (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_checador_periodicidad_anterior_local
        FOREIGN KEY (supersedes_id, localidad_id)
        REFERENCES op_rh_checador_periodicidad_version (id, localidad_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DELIMITER $$

CREATE TRIGGER trg_checador_periodicidad_validate_insert
BEFORE INSERT ON op_rh_checador_periodicidad_version
FOR EACH ROW
BEGIN
    DECLARE parent_revision INT UNSIGNED DEFAULT 0;
    DECLARE parent_effective_from DATE DEFAULT NULL;
    DECLARE parent_found TINYINT DEFAULT 1;
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET parent_found = 0;

    IF NEW.supersedes_id IS NULL THEN
        IF NEW.revision_no <> 1 THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La primera revisión debe ser revision_no=1.';
        END IF;
    ELSE
        SELECT revision_no, vigencia_desde
          INTO parent_revision, parent_effective_from
          FROM op_rh_checador_periodicidad_version
         WHERE id = NEW.supersedes_id
           AND localidad_id = NEW.localidad_id;

        IF parent_found = 0
            OR NEW.revision_no <> parent_revision + 1
            OR NEW.vigencia_desde <= parent_effective_from THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La versión antecedente no forma una cadena válida para la localidad.';
        END IF;
    END IF;
END$$

CREATE TRIGGER trg_checador_periodicidad_no_update
BEFORE UPDATE ON op_rh_checador_periodicidad_version
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El historial de periodicidad es inmutable.';
END$$

CREATE TRIGGER trg_checador_periodicidad_no_delete
BEFORE DELETE ON op_rh_checador_periodicidad_version
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El historial de periodicidad no se puede eliminar.';
END$$

DELIMITER ;
