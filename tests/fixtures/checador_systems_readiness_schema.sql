CREATE TABLE op_rh_v2_localidades_zonas_horarias (
    id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    id_localidad INT NOT NULL,
    valido_desde DATE NOT NULL,
    valido_hasta DATE NULL,
    timezone_iana VARCHAR(64) NOT NULL
) ENGINE=InnoDB;
INSERT INTO op_rh_v2_localidades_zonas_horarias
    (id,id_localidad,valido_desde,valido_hasta,timezone_iana)
VALUES (1,6,'2026-12-29',NULL,'America/Mexico_City');

CREATE TABLE op_rh_personal (
    id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    id_estacion INT NULL,
    nombre_completo VARCHAR(200) NOT NULL,
    no_colaborador INT NULL,
    estado TINYINT NOT NULL
) ENGINE=InnoDB;

CREATE TABLE op_rh_personal_localidad_version (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    worker_id BIGINT UNSIGNED NOT NULL,
    workplace_id INT NOT NULL,
    valid_from_utc DATETIME(6) NOT NULL,
    valid_to_utc DATETIME(6) NULL,
    recorded_at_utc DATETIME(6) NOT NULL,
    recorded_by BIGINT UNSIGNED NULL,
    reason VARCHAR(500) NULL,
    supersedes_id BIGINT UNSIGNED NULL,
    UNIQUE KEY uq_readiness_supersedes (supersedes_id),
    KEY idx_readiness_worker (worker_id,recorded_at_utc,id)
) ENGINE=InnoDB;

UPDATE op_rh_checador_periodicidad_version
SET vigencia_desde='2027-01-01'
WHERE localidad_id=6 AND revision_no=1;
