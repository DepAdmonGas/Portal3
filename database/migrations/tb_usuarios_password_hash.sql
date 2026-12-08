-- Portal3: columna nullable para la transición de credenciales.
ALTER TABLE `tb_usuarios`
    ADD COLUMN IF NOT EXISTS `password_hash` VARCHAR(255)
        CHARACTER SET ascii COLLATE ascii_bin NULL
        AFTER `password`;
