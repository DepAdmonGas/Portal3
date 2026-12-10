-- Novedades de Portal3. Ejecutar en el esquema de Portal3 seleccionado, con MariaDB.
-- Requiere los catálogos y tablas de permisos de Portal3, incluido Departamento Operativo.
-- Puede ejecutarse nuevamente sin eliminar publicaciones, lecturas ni versiones.

CREATE TABLE IF NOT EXISTS portal3_novedades (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    autor_id BIGINT UNSIGNED NOT NULL,
    solicitud CHAR(36) NOT NULL,
    revision INT UNSIGNED NOT NULL DEFAULT 1,
    creado_en DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    publicado_en DATETIME(6) NULL,
    publicado_por BIGINT UNSIGNED NULL,
    PRIMARY KEY (id),
    UNIQUE KEY nov_solicitud (autor_id, solicitud),
    KEY nov_publicacion (publicado_en, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS portal3_novedad_secciones (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    novedad_id BIGINT UNSIGNED NOT NULL,
    modulo_id BIGINT UNSIGNED NOT NULL,
    posicion SMALLINT UNSIGNED NOT NULL,
    titulo VARCHAR(140) NOT NULL,
    version VARCHAR(50) NULL,
    resumen VARCHAR(280) NOT NULL,
    detalle TEXT NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY nov_seccion (novedad_id, modulo_id),
    KEY nov_modulo (modulo_id, novedad_id),
    CONSTRAINT nov_secciones_publicacion FOREIGN KEY (novedad_id) REFERENCES portal3_novedades (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS portal3_novedad_lecturas (
    novedad_id BIGINT UNSIGNED NOT NULL,
    usuario_id BIGINT UNSIGNED NOT NULL,
    abierta_en DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (usuario_id, novedad_id),
    CONSTRAINT nov_lecturas_publicacion FOREIGN KEY (novedad_id) REFERENCES portal3_novedades (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS portal3_novedad_accesos (
    usuario_id BIGINT UNSIGNED NOT NULL,
    modulo_id BIGINT UNSIGNED NOT NULL,
    habilitado TINYINT NOT NULL,
    vigente_desde DATETIME(6) NULL,
    PRIMARY KEY (usuario_id, modulo_id),
    KEY nov_accesos_modulo (modulo_id, usuario_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Agrega la marca de retiro a instalaciones que ya tenían las tablas de Novedades.
ALTER TABLE portal3_novedad_secciones
    ADD COLUMN IF NOT EXISTS eliminado_en DATETIME(6) NULL DEFAULT NULL;

DELIMITER $$

CREATE PROCEDURE IF NOT EXISTS portal3_novedades_refrescar(
    IN p_usuario BIGINT UNSIGNED,
    IN p_puesto BIGINT UNSIGNED,
    IN p_modulo BIGINT UNSIGNED
)
SQL SECURITY DEFINER
BEGIN
    INSERT INTO portal3_novedad_accesos (usuario_id, modulo_id, habilitado, vigente_desde)
    SELECT calculo.usuario_id, calculo.modulo_id, calculo.nuevo_habilitado,
           IF(calculo.nuevo_habilitado, CURRENT_TIMESTAMP(6), NULL)
    FROM (
        SELECT u.id AS usuario_id, m.id AS modulo_id,
               CASE
                   WHEN u.estatus <> 0 OR u.estatus IS NULL OR m.activo <> 1 OR m.activo IS NULL THEN 0
                   WHEN m.id = 0 THEN 1
                   WHEN m.id = 4294967296 THEN u.id_puesto <=> 25
                   WHEN m.clave = 'sistemas' AND NOT (u.id_puesto <=> 25) THEN 0
                   WHEN COUNT(DISTINCT personal.id) > 0 THEN COUNT(DISTINCT personal.id) = 1 AND MAX(personal.leer) = 1
                   ELSE COUNT(DISTINCT puesto.id) = 1 AND MAX(puesto.leer) = 1
               END AS nuevo_habilitado
        FROM tb_usuarios u
        CROSS JOIN (
            SELECT id, clave, activo FROM modulos
            UNION ALL SELECT 0, '', 1
            UNION ALL SELECT 4294967296, '', 1
        ) m
        LEFT JOIN usuarios_modulos personal ON personal.usuario_id = u.id AND personal.modulo_id = m.id
        LEFT JOIN roles_modulos puesto ON puesto.puesto_id = u.id_puesto AND puesto.modulo_id = m.id
        WHERE (p_usuario IS NULL OR u.id = p_usuario)
          AND (p_puesto IS NULL OR u.id_puesto = p_puesto)
          AND (p_modulo IS NULL OR m.id = p_modulo)
        GROUP BY u.id, u.estatus, u.id_puesto, m.id, m.activo, m.clave
    ) calculo
    ORDER BY calculo.usuario_id, calculo.modulo_id
    ON DUPLICATE KEY UPDATE
        vigente_desde = CASE
            WHEN VALUES(habilitado) = 0 THEN NULL
            WHEN habilitado = 0 THEN VALUES(vigente_desde)
            ELSE vigente_desde
        END,
        habilitado = VALUES(habilitado);
END$$

CREATE TRIGGER IF NOT EXISTS portal3_nov_rol_alta AFTER INSERT ON roles_modulos FOR EACH ROW
BEGIN
    CALL portal3_novedades_refrescar(NULL, NEW.puesto_id, NEW.modulo_id);
END$$

CREATE TRIGGER IF NOT EXISTS portal3_nov_rol_cambio AFTER UPDATE ON roles_modulos FOR EACH ROW
BEGIN
    IF NOT (OLD.puesto_id <=> NEW.puesto_id) OR NOT (OLD.modulo_id <=> NEW.modulo_id) THEN
        CALL portal3_novedades_refrescar(NULL, OLD.puesto_id, OLD.modulo_id);
        CALL portal3_novedades_refrescar(NULL, NEW.puesto_id, NEW.modulo_id);
    ELSEIF NOT (OLD.leer <=> NEW.leer) THEN
        CALL portal3_novedades_refrescar(NULL, NEW.puesto_id, NEW.modulo_id);
    END IF;
END$$

CREATE TRIGGER IF NOT EXISTS portal3_nov_rol_baja AFTER DELETE ON roles_modulos FOR EACH ROW
BEGIN
    CALL portal3_novedades_refrescar(NULL, OLD.puesto_id, OLD.modulo_id);
END$$

CREATE TRIGGER IF NOT EXISTS portal3_nov_individual_alta AFTER INSERT ON usuarios_modulos FOR EACH ROW
BEGIN
    CALL portal3_novedades_refrescar(NEW.usuario_id, NULL, NEW.modulo_id);
END$$

CREATE TRIGGER IF NOT EXISTS portal3_nov_individual_cambio AFTER UPDATE ON usuarios_modulos FOR EACH ROW
BEGIN
    IF NOT (OLD.usuario_id <=> NEW.usuario_id) OR NOT (OLD.modulo_id <=> NEW.modulo_id) THEN
        CALL portal3_novedades_refrescar(OLD.usuario_id, NULL, OLD.modulo_id);
        CALL portal3_novedades_refrescar(NEW.usuario_id, NULL, NEW.modulo_id);
    ELSEIF NOT (OLD.leer <=> NEW.leer) THEN
        CALL portal3_novedades_refrescar(NEW.usuario_id, NULL, NEW.modulo_id);
    END IF;
END$$

CREATE TRIGGER IF NOT EXISTS portal3_nov_individual_baja AFTER DELETE ON usuarios_modulos FOR EACH ROW
BEGIN
    CALL portal3_novedades_refrescar(OLD.usuario_id, NULL, OLD.modulo_id);
END$$

CREATE TRIGGER IF NOT EXISTS portal3_nov_usuario_alta AFTER INSERT ON tb_usuarios FOR EACH ROW
BEGIN
    CALL portal3_novedades_refrescar(NEW.id, NULL, NULL);
END$$

CREATE TRIGGER IF NOT EXISTS portal3_nov_usuario_cambio AFTER UPDATE ON tb_usuarios FOR EACH ROW
BEGIN
    IF NOT (OLD.id_puesto <=> NEW.id_puesto) OR NOT (OLD.estatus <=> NEW.estatus) THEN
        CALL portal3_novedades_refrescar(NEW.id, NULL, NULL);
    END IF;
END$$

CREATE TRIGGER IF NOT EXISTS portal3_nov_usuario_baja AFTER DELETE ON tb_usuarios FOR EACH ROW
BEGIN
    UPDATE portal3_novedad_accesos SET habilitado = 0, vigente_desde = NULL WHERE usuario_id = OLD.id;
END$$

CREATE TRIGGER IF NOT EXISTS portal3_nov_modulo_alta AFTER INSERT ON modulos FOR EACH ROW
BEGIN
    CALL portal3_novedades_refrescar(NULL, NULL, NEW.id);
END$$

CREATE TRIGGER IF NOT EXISTS portal3_nov_modulo_cambio AFTER UPDATE ON modulos FOR EACH ROW
BEGIN
    IF NOT (OLD.activo <=> NEW.activo) OR NOT (OLD.clave <=> NEW.clave) THEN
        CALL portal3_novedades_refrescar(NULL, NULL, NEW.id);
    END IF;
END$$

CREATE TRIGGER IF NOT EXISTS portal3_nov_modulo_baja AFTER DELETE ON modulos FOR EACH ROW
BEGIN
    UPDATE portal3_novedad_accesos SET habilitado = 0, vigente_desde = NULL WHERE modulo_id = OLD.id;
END$$

-- Vigencia del acceso en Departamento Operativo. Los rangos BIGINT coinciden con NovedadesService.
CREATE PROCEDURE IF NOT EXISTS portal3_novedades_refrescar_operativo(
    IN p_usuario BIGINT UNSIGNED,
    IN p_puesto BIGINT UNSIGNED
)
SQL SECURITY DEFINER
BEGIN
    IF p_usuario IS NULL AND p_puesto IS NULL THEN
        -- Los catálogos pueden eliminar físicamente una fila.
        UPDATE portal3_novedad_accesos a
        LEFT JOIN modulos_dpto_operativo m ON a.modulo_id = 8589934592 + m.id
        LEFT JOIN modulos_sub_dpto_operativo s ON a.modulo_id = 17179869184 + s.id
        LEFT JOIN modulos_dpto_operativo padre ON padre.id = s.id_modulo
        SET a.habilitado = 0, a.vigente_desde = NULL
        WHERE a.habilitado = 1
            AND ((a.modulo_id BETWEEN 8589934592 AND 12884901887 AND m.id IS NULL)
                OR (a.modulo_id BETWEEN 17179869184 AND 21474836479 AND (s.id IS NULL OR padre.id IS NULL)));
    END IF;

    INSERT INTO portal3_novedad_accesos (usuario_id, modulo_id, habilitado, vigente_desde)
    WITH usuarios AS (
        SELECT u.id, u.id_puesto, u.estatus,
               EXISTS (
                   SELECT 1 FROM modulos_usuarios_do g
                   JOIN modulos_dpto_operativo vigente ON vigente.id = g.id_modulo AND vigente.activo = 1
                   WHERE g.id_usuario = u.id
               ) AS prioridad_usuario
        FROM tb_usuarios u
        WHERE (p_usuario IS NULL OR u.id = p_usuario)
            AND (p_puesto IS NULL OR u.id_puesto = p_puesto)
    ), permisos AS (
        SELECT u.id AS usuario_id, u.id_puesto, u.prioridad_usuario, u.estatus,
               m.id AS modulo_id, m.activo, m.clave,
               (SELECT COALESCE(g.leer, 0) FROM modulos_usuarios_do g WHERE g.id_usuario = u.id AND g.id_modulo = m.id ORDER BY g.id LIMIT 1) AS leer_usuario,
               (SELECT g.leer FROM modulos_puestos_do g WHERE g.id_puesto = u.id_puesto AND g.id_modulo = m.id ORDER BY g.id LIMIT 1) AS leer_puesto,
               CASE WHEN m.clave = 'acceso-temporal' THEN 'actual'
                    ELSE COALESCE(
                         (SELECT c.modo FROM modulos_sub_usuarios_config_do c WHERE c.id_usuario = u.id AND c.id_modulo = m.id ORDER BY c.id DESC LIMIT 1),
                         IF(EXISTS (
                            SELECT 1 FROM modulos_sub_usuarios_do g
                            JOIN modulos_sub_dpto_operativo s ON s.id = g.id_sub_modulo AND s.activo = 1
                            WHERE g.id_usuario = u.id AND s.id_modulo = m.id
                         ), 'personalizar', 'actual')
                    ) END AS modo
        FROM usuarios u CROSS JOIN modulos_dpto_operativo m
    ), padres AS (
        SELECT p.*,
               CASE WHEN p.estatus = 0 AND p.activo = 1
                    THEN CASE WHEN p.clave <> 'recursos-humanos' AND p.modo IN ('heredar', 'personalizar')
                              THEN COALESCE(p.leer_usuario, p.leer_puesto, 0) = 1
                              WHEN p.prioridad_usuario THEN COALESCE(p.leer_usuario, 0) = 1
                              ELSE COALESCE(p.leer_puesto, 0) = 1 END
                    ELSE 0 END AS habilitado
        FROM permisos p
    ), efectivos AS (
        SELECT p.usuario_id, 8589934592 + p.modulo_id AS modulo_id, p.habilitado FROM padres p
        UNION ALL
        SELECT p.usuario_id, 17179869184 + s.id,
               CASE WHEN p.habilitado = 1 AND s.activo = 1
                    THEN CASE WHEN (s.clave NOT IN ('checador', 'acceso-temporal') AND p.modo = 'personalizar')
                              OR ((s.clave IN ('checador', 'acceso-temporal') OR p.modo = 'actual') AND p.prioridad_usuario)
                              THEN EXISTS (SELECT 1 FROM modulos_sub_usuarios_do g WHERE g.id_usuario = p.usuario_id AND g.id_sub_modulo = s.id)
                              ELSE EXISTS (SELECT 1 FROM modulos_sub_puestos_do g WHERE g.id_puesto = p.id_puesto AND g.id_sub_modulo = s.id)
                         END
                    ELSE 0 END
        FROM padres p JOIN modulos_sub_dpto_operativo s ON s.id_modulo = p.modulo_id
    )
    SELECT e.usuario_id, e.modulo_id, e.habilitado, IF(e.habilitado, CURRENT_TIMESTAMP(6), NULL)
    FROM efectivos e ORDER BY e.usuario_id, e.modulo_id
    ON DUPLICATE KEY UPDATE
        vigente_desde = CASE
            WHEN VALUES(habilitado) = 0 THEN NULL
            WHEN portal3_novedad_accesos.habilitado = 0 THEN VALUES(vigente_desde)
            ELSE vigente_desde
        END,
        habilitado = VALUES(habilitado);
END$$

CREATE TRIGGER IF NOT EXISTS portal3_nov_usuarios_alta AFTER INSERT ON tb_usuarios FOR EACH ROW
BEGIN
    CALL portal3_novedades_refrescar_operativo(NEW.id, NULL);
END$$

CREATE TRIGGER IF NOT EXISTS portal3_nov_usuarios_cambio AFTER UPDATE ON tb_usuarios FOR EACH ROW
BEGIN
    IF NOT (OLD.id_puesto <=> NEW.id_puesto)
        OR NOT (OLD.estatus <=> NEW.estatus) THEN
        IF NOT (OLD.id <=> NEW.id) THEN
            CALL portal3_novedades_refrescar_operativo(OLD.id, NULL);
        END IF;
        CALL portal3_novedades_refrescar_operativo(NEW.id, NULL);
    END IF;
END$$

CREATE TRIGGER IF NOT EXISTS portal3_nov_do_modulos_alta AFTER INSERT ON modulos_dpto_operativo FOR EACH ROW
BEGIN
    CALL portal3_novedades_refrescar_operativo(NULL, NULL);
END$$

CREATE TRIGGER IF NOT EXISTS portal3_nov_do_modulos_cambio AFTER UPDATE ON modulos_dpto_operativo FOR EACH ROW
BEGIN
    IF NOT (OLD.clave <=> NEW.clave)
        OR NOT (OLD.activo <=> NEW.activo) THEN
        CALL portal3_novedades_refrescar_operativo(NULL, NULL);
    END IF;
END$$

CREATE TRIGGER IF NOT EXISTS portal3_nov_do_modulos_baja AFTER DELETE ON modulos_dpto_operativo FOR EACH ROW
BEGIN
    CALL portal3_novedades_refrescar_operativo(NULL, NULL);
END$$

CREATE TRIGGER IF NOT EXISTS portal3_nov_do_submodulos_alta AFTER INSERT ON modulos_sub_dpto_operativo FOR EACH ROW
BEGIN
    CALL portal3_novedades_refrescar_operativo(NULL, NULL);
END$$

CREATE TRIGGER IF NOT EXISTS portal3_nov_do_submodulos_cambio AFTER UPDATE ON modulos_sub_dpto_operativo FOR EACH ROW
BEGIN
    IF NOT (OLD.id_modulo <=> NEW.id_modulo)
        OR NOT (OLD.clave <=> NEW.clave)
        OR NOT (OLD.activo <=> NEW.activo) THEN
        CALL portal3_novedades_refrescar_operativo(NULL, NULL);
    END IF;
END$$

CREATE TRIGGER IF NOT EXISTS portal3_nov_do_submodulos_baja AFTER DELETE ON modulos_sub_dpto_operativo FOR EACH ROW
BEGIN
    CALL portal3_novedades_refrescar_operativo(NULL, NULL);
END$$

CREATE TRIGGER IF NOT EXISTS portal3_nov_do_puesto_alta AFTER INSERT ON modulos_puestos_do FOR EACH ROW
BEGIN
    CALL portal3_novedades_refrescar_operativo(NULL, NEW.id_puesto);
END$$

CREATE TRIGGER IF NOT EXISTS portal3_nov_do_puesto_cambio AFTER UPDATE ON modulos_puestos_do FOR EACH ROW
BEGIN
    IF NOT (OLD.id_modulo <=> NEW.id_modulo)
        OR NOT (OLD.id_puesto <=> NEW.id_puesto)
        OR NOT (OLD.leer <=> NEW.leer) THEN
        IF NOT (OLD.id_puesto <=> NEW.id_puesto) THEN
            CALL portal3_novedades_refrescar_operativo(NULL, OLD.id_puesto);
        END IF;
        CALL portal3_novedades_refrescar_operativo(NULL, NEW.id_puesto);
    END IF;
END$$

CREATE TRIGGER IF NOT EXISTS portal3_nov_do_puesto_baja AFTER DELETE ON modulos_puestos_do FOR EACH ROW
BEGIN
    CALL portal3_novedades_refrescar_operativo(NULL, OLD.id_puesto);
END$$

CREATE TRIGGER IF NOT EXISTS portal3_nov_do_usuario_alta AFTER INSERT ON modulos_usuarios_do FOR EACH ROW
BEGIN
    CALL portal3_novedades_refrescar_operativo(NEW.id_usuario, NULL);
END$$

CREATE TRIGGER IF NOT EXISTS portal3_nov_do_usuario_cambio AFTER UPDATE ON modulos_usuarios_do FOR EACH ROW
BEGIN
    IF NOT (OLD.id_modulo <=> NEW.id_modulo)
        OR NOT (OLD.id_usuario <=> NEW.id_usuario)
        OR NOT (OLD.leer <=> NEW.leer) THEN
        IF NOT (OLD.id_usuario <=> NEW.id_usuario) THEN
            CALL portal3_novedades_refrescar_operativo(OLD.id_usuario, NULL);
        END IF;
        CALL portal3_novedades_refrescar_operativo(NEW.id_usuario, NULL);
    END IF;
END$$

CREATE TRIGGER IF NOT EXISTS portal3_nov_do_usuario_baja AFTER DELETE ON modulos_usuarios_do FOR EACH ROW
BEGIN
    CALL portal3_novedades_refrescar_operativo(OLD.id_usuario, NULL);
END$$

CREATE TRIGGER IF NOT EXISTS portal3_nov_do_sub_puesto_alta AFTER INSERT ON modulos_sub_puestos_do FOR EACH ROW
BEGIN
    CALL portal3_novedades_refrescar_operativo(NULL, NEW.id_puesto);
END$$

CREATE TRIGGER IF NOT EXISTS portal3_nov_do_sub_puesto_cambio AFTER UPDATE ON modulos_sub_puestos_do FOR EACH ROW
BEGIN
    IF NOT (OLD.id_sub_modulo <=> NEW.id_sub_modulo)
        OR NOT (OLD.id_puesto <=> NEW.id_puesto) THEN
        IF NOT (OLD.id_puesto <=> NEW.id_puesto) THEN
            CALL portal3_novedades_refrescar_operativo(NULL, OLD.id_puesto);
        END IF;
        CALL portal3_novedades_refrescar_operativo(NULL, NEW.id_puesto);
    END IF;
END$$

CREATE TRIGGER IF NOT EXISTS portal3_nov_do_sub_puesto_baja AFTER DELETE ON modulos_sub_puestos_do FOR EACH ROW
BEGIN
    CALL portal3_novedades_refrescar_operativo(NULL, OLD.id_puesto);
END$$

CREATE TRIGGER IF NOT EXISTS portal3_nov_do_sub_usuario_alta AFTER INSERT ON modulos_sub_usuarios_do FOR EACH ROW
BEGIN
    CALL portal3_novedades_refrescar_operativo(NEW.id_usuario, NULL);
END$$

CREATE TRIGGER IF NOT EXISTS portal3_nov_do_sub_usuario_cambio AFTER UPDATE ON modulos_sub_usuarios_do FOR EACH ROW
BEGIN
    IF NOT (OLD.id_sub_modulo <=> NEW.id_sub_modulo)
        OR NOT (OLD.id_usuario <=> NEW.id_usuario) THEN
        IF NOT (OLD.id_usuario <=> NEW.id_usuario) THEN
            CALL portal3_novedades_refrescar_operativo(OLD.id_usuario, NULL);
        END IF;
        CALL portal3_novedades_refrescar_operativo(NEW.id_usuario, NULL);
    END IF;
END$$

CREATE TRIGGER IF NOT EXISTS portal3_nov_do_sub_usuario_baja AFTER DELETE ON modulos_sub_usuarios_do FOR EACH ROW
BEGIN
    CALL portal3_novedades_refrescar_operativo(OLD.id_usuario, NULL);
END$$

CREATE TRIGGER IF NOT EXISTS portal3_nov_do_sub_config_alta AFTER INSERT ON modulos_sub_usuarios_config_do FOR EACH ROW
BEGIN
    CALL portal3_novedades_refrescar_operativo(NEW.id_usuario, NULL);
END$$

CREATE TRIGGER IF NOT EXISTS portal3_nov_do_sub_config_cambio AFTER UPDATE ON modulos_sub_usuarios_config_do FOR EACH ROW
BEGIN
    IF NOT (OLD.id_modulo <=> NEW.id_modulo)
        OR NOT (OLD.id_usuario <=> NEW.id_usuario)
        OR NOT (OLD.modo <=> NEW.modo) THEN
        IF NOT (OLD.id_usuario <=> NEW.id_usuario) THEN
            CALL portal3_novedades_refrescar_operativo(OLD.id_usuario, NULL);
        END IF;
        CALL portal3_novedades_refrescar_operativo(NEW.id_usuario, NULL);
    END IF;
END$$

CREATE TRIGGER IF NOT EXISTS portal3_nov_do_sub_config_baja AFTER DELETE ON modulos_sub_usuarios_config_do FOR EACH ROW
BEGIN
    CALL portal3_novedades_refrescar_operativo(OLD.id_usuario, NULL);
END$$

DELIMITER ;

CALL portal3_novedades_refrescar(NULL, NULL, NULL);
CALL portal3_novedades_refrescar_operativo(NULL, NULL);
