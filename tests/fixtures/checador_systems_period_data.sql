INSERT INTO op_rh_checador_periodicidad_version
    (id, localidad_id, revision_no, periodicidad, vigencia_desde, supersedes_id,
     responsable_usuario_id, registrada_en_utc, motivo, idempotency_key_sha256, payload_fingerprint)
VALUES
    (1, 6, 1, 'QUINCENAL', '2020-01-01', NULL, 639, UTC_TIMESTAMP(6),
     'Configuración inicial sintética para HTTP aislado', SHA2('systems-http-period-base-01', 256),
     SHA2('systems-http-period-payload-01', 256));
