# Excepción acotada de transporte para políticas de fuente

**Referencia de autorización:** CHECADOR-FINAL-PORTAL3-02 y CHECADOR-FINAL-PORTAL3-03, solicitudes del propietario del 22 de diciembre de 2026.\
**Contrato API:** `REMOTE-SOURCE-ADMIN-P01/V1.0`.\
**Estado:** autorizada para implementación local; no habilitada ni desplegada.

## Alcance

La directiva `CHECADOR_V2_PORTAL3_SQL_ACCESS_OWNER_DIRECTIVE_20261118.md` sigue siendo la regla general para Checador V2. Esta solicitud autorizó expresamente una excepción de transporte administrativo, limitada a:

- `GET /api/v2/attendance-source-policies`
- `POST /api/v2/attendance-source-policies`, acciones `SET_MODE` y `REVOKE`

La API conserva la escritura exclusiva de `op_rh_v2_attendance_source_policy_versions`. Portal3 vuelve a comprobar permiso efectivo y alcance canónico de localidad, firma las solicitudes POST con una clave HMAC dedicada y presenta la respuesta. El navegador sólo se comunica con Portal3. Esta excepción no habilita HTTP para marcaciones, Telegram, horarios, permisos, rotaciones ni otros módulos.

## Condiciones de habilitación

- Cada perfil tiene una puerta Portal3 apagada por omisión: `CHECADOR_REMOTE_SOURCE_POLICY_API_ENABLED` para local, `CHECADOR_REMOTE_SOURCE_POLICY_PREPROD_API_ENABLED` para preproducción y `CHECADOR_REMOTE_SOURCE_POLICY_PROD_API_ENABLED` para producción. La puerta API `CHECADOR_REMOTE_SOURCE_POLICY_ADMIN_ENABLED` es independiente.
- Local (`APP_ENV=local|dev|development|testing|test`) conserva `CHECADOR_API_BASE_URL` y sólo acepta `127.0.0.1` o `::1`.
- Preproducción (`APP_ENV=preprod|preproduction|staging`) sólo lee `CHECADOR_REMOTE_SOURCE_POLICY_PREPROD_API_BASE_URL` del ambiente servidor. Producción (`APP_ENV=prod|production`) sólo lee `CHECADOR_REMOTE_SOURCE_POLICY_PROD_API_BASE_URL`. Ambas URL remotas requieren HTTPS, host válido, sin usuario/contraseña, query, fragmento ni ruta adicional. No hay fallback de un ambiente a otro ni a la URL local.
- El transporte valida el certificado y el nombre del host y no sigue redirecciones. Las puertas y URL remotas no se configuraron ni habilitaron en este candidato; los destinos usados en pruebas son fixtures y el transporte fue simulado.
- POST requiere un secreto HMAC dedicado y distinto por ambiente: `CHECADOR_REMOTE_SOURCE_POLICY_SERVICE_HMAC_SECRET` en local, `CHECADOR_REMOTE_SOURCE_POLICY_PREPROD_SERVICE_HMAC_SECRET` en preproducción y `CHECADOR_REMOTE_SOURCE_POLICY_PROD_SERVICE_HMAC_SECRET` en producción. No hay fallback entre perfiles ni reutilización de `CHECADOR_PORTAL_CAPTURE_SERVICE_HMAC_SECRET`. En cada instancia API, `PORTAL_SOURCE_POLICY_SERVICE_HMAC_SECRET` debe recibir únicamente el valor de su ambiente correspondiente. `CHECADOR_API_JWT_SECRET` también debe provisionarse con valores diferentes por ambiente y nunca reutilizar `JWT_SECRET`.
- El API mantiene sus propias comprobaciones de JWT, permiso, alcance, trabajador, adscripción, fecha futura, firma, nonce e idempotencia.
- Ningún secreto se creó, copió ni configuró en este candidato. No se enviaron solicitudes reales.
- La captura de asistencia mantiene un perfil de producción separado (`CHECADOR_PORTAL_CAPTURE_PROD_ENABLED`, `CHECADOR_PORTAL_CAPTURE_PROD_API_BASE_URL` y `CHECADOR_PORTAL_CAPTURE_PROD_SERVICE_HMAC_SECRET`), además del perfil local. El código no ofrece un perfil de preproducción. Esta intervención no habilita ni configura ninguno; la captura requiere su gate y sus propias claves aprobadas.
- La revocación permanece no disponible en la interfaz mientras la API no confirme el esquema de revocación; la solicitud de prueba devuelve `SOURCE_POLICY_REVOCATION_SCHEMA_REQUIRED` en el estado documentado.

## Historial

El contrato define los campos de presentación esperados para el historial (versión, modalidad/estado, fecha, responsable, referencia y creación), pero no define los nombres ni tipos JSON de cada elemento `history[]`. El consumidor conserva la lista, el límite y la marca de posible truncamiento, y evita inventar una traducción por fila. Para completar la tabla de historial hace falta versionar o completar el esquema de respuesta del contrato API.

El `CHECADOR_V2_ARCHITECTURE_FREEZE_V1.0.md` y los contratos congelados permanecen intactos. Esta nota documenta únicamente la excepción posterior y expresa para políticas de fuente. No autoriza nuevos clientes HTTP ni cambios de transporte para otros módulos.
