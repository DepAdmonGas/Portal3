CREATE TABLE op_rh_v2_turnos_plantillas (
    id INT AUTO_INCREMENT PRIMARY KEY,
    clave VARCHAR(64) NOT NULL,
    version INT NOT NULL,
    nombre VARCHAR(128) NOT NULL,
    tipo_turno VARCHAR(32) NOT NULL,
    scope VARCHAR(16) NOT NULL,
    id_estacion INT NULL,
    scope_id INT NULL,
    es_activo TINYINT NOT NULL DEFAULT 1,
    creado_por_usuario_id INT NULL,
    creado_at DATETIME(6) NULL,
    actualizado_at DATETIME(6) NULL,
    UNIQUE KEY uq_checador_template_version (scope, id_estacion, clave, version)
);

CREATE TABLE op_rh_v2_turnos_segmentos (
    id INT AUTO_INCREMENT PRIMARY KEY,
    id_plantilla INT NOT NULL,
    ordinal INT NOT NULL,
    tipo_segmento VARCHAR(32) NOT NULL,
    hora_inicio_local TIME NOT NULL,
    hora_fin_local TIME NOT NULL,
    dia_offset_inicio INT NOT NULL DEFAULT 0,
    dia_offset_fin INT NOT NULL DEFAULT 0,
    UNIQUE KEY uq_checador_template_segment (id_plantilla, ordinal)
);

-- Empty canonical assignment table renders the authorized roster as
-- unassigned in isolated HTTP tests without inventing schedule rows.
CREATE TABLE op_rh_v2_turnos_asignaciones (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    id_personal BIGINT UNSIGNED NOT NULL,
    id_estacion INT NOT NULL,
    id_plantilla INT NULL,
    tipo_asignacion VARCHAR(16) NOT NULL DEFAULT 'HABITUAL',
    dia_semana VARCHAR(16) NOT NULL,
    valido_desde DATE NOT NULL,
    valido_hasta DATE NULL,
    es_activo TINYINT NOT NULL DEFAULT 1,
    creado_at DATETIME(6) NULL,
    registrado_at_utc DATETIME(6) NULL,
    creado_por_usuario_id BIGINT NULL,
    actualizado_por_usuario_id BIGINT NULL,
    motivo VARCHAR(255) NULL,
    id_cobertura_version BIGINT NULL,
    KEY ix_checador_assignment_worker (id_personal, id_estacion, valido_desde, valido_hasta)
) ENGINE=InnoDB;

CREATE TABLE op_rh_v2_shift_template_station_lineage (
    id INT AUTO_INCREMENT PRIMARY KEY,
    id_estacion INT NOT NULL,
    source_global_clave VARCHAR(100) NOT NULL,
    source_global_version INT NOT NULL,
    source_global_template_id INT NOT NULL,
    local_clave VARCHAR(100) NOT NULL,
    local_template_id INT NOT NULL,
    created_by_user_id INT NOT NULL,
    created_at_utc DATETIME(6) NOT NULL,
    UNIQUE KEY uq_checador_lineage_global (id_estacion, source_global_clave),
    UNIQUE KEY uq_checador_lineage_local (id_estacion, local_clave),
    UNIQUE KEY uq_checador_lineage_template (local_template_id)
);

CREATE TABLE op_rh_v2_turnos_audit_log (
    id INT AUTO_INCREMENT PRIMARY KEY,
    entity_type VARCHAR(32) NOT NULL,
    entity_id INT NOT NULL,
    operacion VARCHAR(32) NOT NULL,
    id_usuario_actor INT NOT NULL,
    id_estacion INT NOT NULL,
    id_personal INT NULL,
    tipo_asignacion VARCHAR(32) NULL,
    valido_desde DATE NULL,
    valido_hasta DATE NULL,
    id_plantilla INT NULL,
    version_plantilla INT NULL,
    detalle_json JSON NOT NULL,
    recorded_at_utc DATETIME(6) NOT NULL,
    KEY ix_checador_template_actor (entity_type, id_usuario_actor, id_estacion, operacion)
);
