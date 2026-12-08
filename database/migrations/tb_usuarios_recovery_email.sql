-- Ejecutar después de tb_usuarios_recuperacion_asistida.sql.
-- Un correo registrado solo se habilita para recuperar la cuenta después de comprobarlo.
ALTER TABLE `tb_usuarios`
    ADD COLUMN IF NOT EXISTS `recovery_email_binding` CHAR(96)
        CHARACTER SET ascii COLLATE ascii_bin NULL
        AFTER `responsabilidad_sgm`;
