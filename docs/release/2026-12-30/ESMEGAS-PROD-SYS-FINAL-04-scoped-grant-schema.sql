-- DDL aditivo propuesto para revisión del propietario del esquema.
-- Aplicar manualmente solo en una ventana aprobada. No crea grants,
-- no modifica Multiestación y no rellena datos históricos.
ALTER TABLE op_rh_v2_permission_grants
    ADD COLUMN IF NOT EXISTS technical_workplace_id INT UNSIGNED NULL DEFAULT NULL;
