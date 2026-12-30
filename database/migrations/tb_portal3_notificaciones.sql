-- Avisos operativos privados por usuario generados por automatizaciones de Portal3.
-- Ejecutar en el esquema de Portal3 seleccionado, con MariaDB.

CREATE TABLE IF NOT EXISTS portal3_notificaciones (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    usuario_id BIGINT UNSIGNED NOT NULL,
    estacion_id BIGINT UNSIGNED NOT NULL,
    fuente VARCHAR(32) NOT NULL,
    evento_clave VARCHAR(100) NOT NULL,
    titulo VARCHAR(140) NOT NULL,
    mensaje TEXT NOT NULL,
    creado_en DATETIME NOT NULL,
    leido_en DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY not_usuario_evento (usuario_id, fuente, evento_clave),
    KEY not_usuario_lectura_fecha (usuario_id, leido_en, creado_en)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
