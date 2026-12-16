CREATE TABLE IF NOT EXISTS `op_recibo_nomina_aguinaldo_periodos` (
    `year` SMALLINT UNSIGNED NOT NULL,
    `semana` TINYINT UNSIGNED NOT NULL,
    `actualizado_por` BIGINT UNSIGNED NOT NULL,
    `actualizado_en` DATETIME NOT NULL,
    PRIMARY KEY (`year`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
