# Portal3 — Integración del historial de modalidades de fuente V1.0

**Fecha:** 22 de diciembre de 2026
**Contrato:** `CHECADOR_V2_REMOTE_SOURCE_POLICY_HISTORY_ADDENDUM_V1.0.md`
**Alcance:** validación de proyección y presentación dentro del modal administrativo existente.

## Proyección aceptada

Portal3 consume únicamente el objeto `data` del contrato. Sus campos son `worker_id` y `workplace_id` (enteros); `effective_date` (fecha local `YYYY-MM-DD`); `status` (`NO_EFFECTIVE_POLICY`, `ACTIVE` o `REVOKED`); `effective_policy` (objeto de política o `null`); `effective_source_mode` (modalidad o `null`); `history` (arreglo, incluso vacío); `history_limit` (entero 100); y `history_may_be_truncated` (booleano).

Cada elemento de `history`, `effective_policy` y POST `data.policy` contiene exactamente estas propiedades: `id` (cadena decimal), `policy_ref` (64 caracteres hexadecimales minúsculos), `id_personal` (entero), `workplace_id` (entero), `policy_version` (entero), `effective_from_local_date` (fecha local), `source_mode` (`BIOMETRIC_ONLY`, `REMOTE_ONLY` o `MIXED`), `policy_state` (`ACTIVE` o `REVOKED`), `approved_by_user_id` (entero), `approval_ref` (cadena), `reason` (cadena) y `created_at_utc` (UTC con seis dígitos de microsegundos, sin sufijo `Z`).

El servicio Portal3 valida nombres de campos, tipos, enumeraciones, alcance, fechas, orden de versiones y coherencia entre `status`, `effective_policy` y `effective_source_mode`. Una respuesta que no satisface el contrato falla cerrada; no se convierte en un historial vacío. En las escrituras, Portal3 comprueba `data.policy`, la referencia, motivo, fecha, trabajador, localidad, estado y actor esperado, además del booleano `idempotent_replay`.

## Presentación

- El aviso superior del modal muestra la modalidad efectiva para la fecha consultada.
- Las versiones posteriores se presentan como cambios futuros programados; una versión futura `REVOKED` se identifica como revocación programada.
- El historial conserva el orden API de fecha efectiva y versión. Solo muestra modalidad, fecha, estado, usuario administrativo de Portal3 y referencia de aprobación.
- No se presenta `policy_ref`, JWT, firma HMAC, nonce ni cuerpo técnico.
- Si `history_may_be_truncated` es `true`, el modal avisa que muestra las 100 versiones más recientes y puede haber anteriores.
- La localidad continúa mostrándose una sola vez en el contexto existente del modal.

## Revocación

La revocación permanece deshabilitada por defecto mediante gates independientes: `CHECADOR_REMOTE_SOURCE_POLICY_LOCAL_REVOCATION_ENABLED`, `CHECADOR_REMOTE_SOURCE_POLICY_PREPROD_REVOCATION_ENABLED` y `CHECADOR_REMOTE_SOURCE_POLICY_PROD_REVOCATION_ENABLED`. No existe control de revocación en el modal. Aunque un gate se habilitara, el cliente conserva el error `SOURCE_POLICY_REVOCATION_SCHEMA_REQUIRED` del API cuando falta la migración opcional de revocación.

## Configuración por ambiente

En Plesk, el perfil `preprod`, `preproduction` o `staging` de Portal3 usa exclusivamente:

- `CHECADOR_REMOTE_SOURCE_POLICY_PREPROD_API_ENABLED` — gate, mantener `0` hasta autorizar el servicio.
- `CHECADOR_REMOTE_SOURCE_POLICY_PREPROD_API_BASE_URL` — origen HTTPS institucional configurado en el servidor.
- `CHECADOR_REMOTE_SOURCE_POLICY_PREPROD_SERVICE_HMAC_SECRET` — secreto dedicado del cliente Portal3 para preproducción.
- `CHECADOR_REMOTE_SOURCE_POLICY_PREPROD_REVOCATION_ENABLED` — mantener `0`; la migración API opcional de revocación no forma parte de esta liberación.

El perfil `production` usa `CHECADOR_REMOTE_SOURCE_POLICY_PROD_API_ENABLED`, `CHECADOR_REMOTE_SOURCE_POLICY_PROD_API_BASE_URL` y `CHECADOR_REMOTE_SOURCE_POLICY_PROD_SERVICE_HMAC_SECRET`. Su gate también permanece en `0` hasta una autorización de despliegue específica. El API aplica gates y secretos propios del servidor; no se reutilizan las claves de Portal3.

Los ejemplos del addendum externo que contienen identificadores se consideran solo muestras de contrato y no forman parte de esta documentación versionada.
