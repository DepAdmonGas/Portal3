# Portal3 — Perfil de captura de asistencia para preproducción

**Fecha:** 22 de diciembre de 2026
**Alcance:** cliente Portal3 de captura remota y entrega de códigos Telegram del módulo Checador.

## Captura Portal3 → API

Los valores de `APP_ENV` `preprod`, `preproduction` y `staging` seleccionan un perfil separado. No reutiliza el gate, URL ni HMAC local o productivo. El gate es cerrado por defecto; la URL se configura exclusivamente en el servidor, debe ser HTTPS y pública, y el transporte verifica TLS/hostname y no sigue redirecciones.

Variables de Portal3 requeridas en Plesk para ese perfil:

- `CHECADOR_PORTAL_CAPTURE_PREPROD_ENABLED` — gate; mantener `0` hasta autorizar la instancia.
- `CHECADOR_PORTAL_CAPTURE_PREPROD_API_BASE_URL` — origen HTTPS institucional, sin credenciales, query, fragmento ni ruta de endpoint.
- `CHECADOR_PORTAL_CAPTURE_PREPROD_SERVICE_HMAC_SECRET` — clave dedicada y distinta de local y producción; configurarla por el mecanismo secreto de Plesk.

La API de preproducción debe habilitar de forma independiente el contrato vigente y compartir únicamente la clave correspondiente a ese ambiente. Portal3 no intenta cambiar a producción si falta una variable de preproducción.

## Telegram del flujo Checador

En preproducción, el desafío no se crea si la entrega aislada no está configurada. Cuando se configura, solo las cuentas sintéticas del allowlist pueden completar captura y el OTP se envía únicamente al chat de prueba mediante un bot dedicado. La cuenta debe conservar una vinculación Telegram verificada, pero su chat real no se usa como destino. El `TelegramService` y los demás módulos institucionales no se modifican.

Variables adicionales de Portal3:

- `CHECADOR_REMOTE_ATTENDANCE_TELEGRAM_PREPROD_ENABLED` — gate, apagado por defecto.
- `CHECADOR_REMOTE_ATTENDANCE_TELEGRAM_PREPROD_BOT_TOKEN` — token de un bot dedicado de pruebas; nunca usar el token operativo.
- `CHECADOR_REMOTE_ATTENDANCE_TELEGRAM_PREPROD_TEST_USER_IDS` — IDs de cuentas Portal3 exclusivamente sintéticas, separados por coma.
- `CHECADOR_REMOTE_ATTENDANCE_TELEGRAM_PREPROD_TEST_CHAT_ID` — chat privado de prueba exclusivo del bot anterior.

Si falta el gate, token, allowlist o destino, la captura preproducción queda deshabilitada para esa cuenta. No hay fallback al bot global, al bot productivo ni al chat del trabajador. Los valores reales de estas variables no se versionan.

## Alcance y validación

Los tests usan transporte simulado y valores sintéticos; no llaman a Telegram ni a API real. El perfil local mantiene su gate, URL loopback y clave existentes. El perfil productivo conserva sus variables actuales.
