# Contrato SQL de identidad Portal3–Personal RH para API

**Migración propietaria:** Portal3, `database/migrations/2026_12_17_000001_create_op_rh_v2_portal_worker_identity.sql`.\
**Estado:** estructura de Portal3 compartida para consolidación de migraciones; no se ejecutó ni modificó durante este trabajo.

Portal3 es propietario del vínculo administrativo entre una cuenta y un registro de Recursos Humanos. La API debe referenciar esta estructura instalada por Portal3 y no crear una segunda tabla paralela de identidad. Las tablas referenciadas son `tb_usuarios(id)` y `op_rh_personal(id)`.

## Tabla principal

`op_rh_v2_portal_worker_identity` (InnoDB, `utf8mb4_unicode_ci`):

| Columna | Tipo / regla |
| --- | --- |
| `id` | `BIGINT UNSIGNED`, PK, autoincremento |
| `id_usuario`, `id_personal` | `INT NOT NULL`; cuenta Portal3 y personal RH |
| `valido_desde_utc` | `DATETIME(6) NOT NULL` |
| `valido_hasta_utc` | `DATETIME(6) NULL`; si existe, mayor que inicio |
| `estado` | `ENUM('ACTIVE','REVOKED')`, default `ACTIVE` |
| `asignado_por_usuario_id` | `INT NOT NULL` |
| `motivo` | `VARCHAR(500) NOT NULL`, longitud recortada 5–500 |
| `autorizacion_json` | `LONGTEXT utf8mb4_bin NOT NULL`, JSON válido |
| `creado_at_utc` | `DATETIME(6) NOT NULL` |
| `revocado_por_usuario_id`, `revocado_at_utc`, `motivo_revocacion`, `autorizacion_revocacion_json` | campos nullable; obligatorios y validados por el CHECK al pasar a `REVOKED` |
| `active_user_key` | columna generada stored: `id_usuario` sólo mientras `estado='ACTIVE'` |
| `active_worker_key` | columna generada stored: `id_personal` sólo mientras `estado='ACTIVE'` |

Índices: `PRIMARY KEY(id)`, únicos `uq_remote03_identity_active_user(active_user_key)` y `uq_remote03_identity_active_worker(active_worker_key)`, e históricos `ix_remote03_identity_worker_history(id_personal,id)` y `ix_remote03_identity_user_history(id_usuario,id)`.

Claves foráneas, todas `ON DELETE RESTRICT`: `id_usuario → tb_usuarios(id)`, `id_personal → op_rh_personal(id)`, `asignado_por_usuario_id → tb_usuarios(id)`, `revocado_por_usuario_id → tb_usuarios(id)`.

Checks: `chk_remote03_identity_validity` (vigencia positiva); `chk_remote03_identity_reason` (motivo de asignación 5–500); `chk_remote03_identity_authorization_json`; y `chk_remote03_identity_state` (estado activo sin campos de revocación o estado revocado con responsable, fecha, motivo 5–500 y autorización de revocación JSON válida).

## Auditoría

`op_rh_v2_portal_worker_identity_audit` (InnoDB): `id BIGINT UNSIGNED` PK autoincremental; `identity_id BIGINT UNSIGNED`; `event_type ENUM('LINK','REVOKE')`; `actor_usuario_id INT`; `permission_key VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin`; `authorization_json`, `before_json`, `after_json` como `LONGTEXT utf8mb4_bin`; `motivo VARCHAR(500)`; `created_at_utc DATETIME(6)`. Índice `ix_remote03_identity_audit_history(identity_id,id)`. FKs `identity_id → op_rh_v2_portal_worker_identity(id)` y `actor_usuario_id → tb_usuarios(id)`, ambas `ON DELETE RESTRICT`. Checks `chk_remote03_identity_audit_authorization_json`, `chk_remote03_identity_audit_before_json` y `chk_remote03_identity_audit_after_json` validan los tres JSON.

## Triggers de la migración propietaria

- `trg_remote03_identity_before_insert`: sólo admite vínculos inicialmente activos con JSON válido y sin datos de revocación.
- `trg_remote03_identity_before_update`: sólo admite transición activa→revocada, preserva todos los campos originales y exige evidencia completa.
- `trg_remote03_identity_before_delete`: bloquea borrado del historial.
- `trg_remote03_identity_after_insert_audit` y `trg_remote03_identity_after_update_audit`: escriben eventos `LINK`/`REVOKE`.
- `trg_remote03_identity_audit_before_update` y `trg_remote03_identity_audit_before_delete`: hacen inmutable la auditoría.

La autoridad de Portal3 para vinculación y su permiso `checador.identidad.trabajador.vincular` no otorgan permisos de asistencia remota al API. API valida sus propios grants y membresía. Este documento no define ni autoriza el esquema de políticas de fuente.
