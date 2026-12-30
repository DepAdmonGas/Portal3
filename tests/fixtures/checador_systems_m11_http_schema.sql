ALTER TABLE op_rh_v2_dispositivo_credenciales
    ADD COLUMN credential_key VARCHAR(128) NULL,
    ADD COLUMN secret_hash VARCHAR(255) NULL,
    ADD COLUMN valido_desde DATETIME(6) NULL,
    ADD COLUMN valido_hasta DATETIME(6) NULL,
    ADD COLUMN revocado_at DATETIME(6) NULL;

ALTER TABLE op_rh_v2_device_link_tokens
    ADD COLUMN token_sha256 CHAR(64) NULL,
    ADD COLUMN emitido_por_usuario_id INT NULL,
    ADD COLUMN emitido_at_utc DATETIME(6) NULL,
    ADD UNIQUE KEY uq_fixture_link_token_sha256 (token_sha256);

ALTER TABLE op_rh_v2_device_biometric_grants
    ADD COLUMN id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    ADD COLUMN autorizado_por_usuario_id INT NULL;

CREATE TABLE op_rh_v2_admin_pin (
    id INT AUTO_INCREMENT PRIMARY KEY,
    authorization_uuid CHAR(36) NOT NULL UNIQUE,
    device_id INT NOT NULL,
    credential_id INT NOT NULL,
    station_id INT NOT NULL,
    locality_id INT NOT NULL,
    actor_user_id INT NOT NULL,
    pin_hash VARCHAR(255) NOT NULL,
    state VARCHAR(16) NOT NULL,
    failed_attempts INT NOT NULL DEFAULT 0,
    issued_at_utc DATETIME(6) NOT NULL,
    expires_at_utc DATETIME(6) NOT NULL,
    consumed_at_utc DATETIME(6) NULL,
    revoked_at_utc DATETIME(6) NULL
);

CREATE TABLE op_rh_v2_admin_session (
    id INT AUTO_INCREMENT PRIMARY KEY,
    session_uuid CHAR(36) NOT NULL UNIQUE,
    pin_id INT NOT NULL,
    device_id INT NOT NULL,
    credential_id INT NOT NULL,
    station_id INT NOT NULL,
    locality_id INT NOT NULL,
    actor_user_id INT NOT NULL,
    session_hash VARCHAR(255) NOT NULL,
    state VARCHAR(16) NOT NULL,
    created_at_utc DATETIME(6) NOT NULL,
    expires_at_utc DATETIME(6) NOT NULL,
    last_activity_at_utc DATETIME(6) NOT NULL,
    ended_at_utc DATETIME(6) NULL
);

CREATE TABLE op_rh_v2_admin_pin_limit (
    device_id INT PRIMARY KEY,
    window_started_at_utc DATETIME(6) NOT NULL,
    failed_attempts INT NOT NULL DEFAULT 0,
    blocked_until_utc DATETIME(6) NULL
);
