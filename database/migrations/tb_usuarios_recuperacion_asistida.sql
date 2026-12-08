-- Ejecutar después de tb_usuarios_password_hash.sql y antes del código de la segunda entrega.
ALTER TABLE `tb_usuarios`
    ADD COLUMN IF NOT EXISTS `auth_version` INT UNSIGNED NOT NULL DEFAULT 0
        AFTER `responsabilidad_sgm`;

CREATE TABLE IF NOT EXISTS usuarios_recuperacion_asistida (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    usuario_id INT NOT NULL,
    solicitado_por INT NOT NULL,
    aprobado_por INT NULL,
    auth_version INT UNSIGNED NOT NULL,
    estado VARCHAR(16) NOT NULL,
    codigo_digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    vence_utc BIGINT UNSIGNED NOT NULL,
    UNIQUE KEY uq_recuperacion_codigo (codigo_digest),
    KEY ix_recuperacion_usuario (usuario_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS usuarios_recuperacion_auditoria (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    solicitud_id BIGINT UNSIGNED NOT NULL,
    usuario_id INT NOT NULL,
    administrador_id INT NULL,
    evento VARCHAR(24) NOT NULL,
    creado_utc BIGINT UNSIGNED NOT NULL,
    KEY ix_recuperacion_auditoria_solicitud (solicitud_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
