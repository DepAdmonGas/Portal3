# REMOTE-SIMPLIFY-03 — Alta de cuenta limitada desde Asistencia remota

**Estado:** implementación local, pendiente de instalación de migración y validación manual. No publicada ni desplegada. No se creó ninguna cuenta real.

## Contrato

El modal existente ofrece «Vincular cuenta existente» y «Crear cuenta Portal3». El alta limitada solo admite un expediente `op_rh_personal` activo que todavía no tenga vínculo REMOTE-03 vigente. El servidor toma del expediente el nombre, la fecha de ingreso y la estación física; exige que esa estación esté activa en `tb_estaciones`. No infiere empleado por nombre, correo, teléfono o ID coincidente y no asigna localidad laboral canónica. Una adscripción canónica ausente o ambigua continúa sujeta al flujo explícito de REMOTE-04.

La modalidad de alta solicita únicamente nombre de usuario, contraseña inicial y confirmación. El usuario se valida con `UserCredentialsService`; la contraseña se valida con `PasswordValidator` y se persiste mediante `PasswordService` (Argon2id). La pantalla borra los campos de contraseña tras la respuesta. No registra contraseñas, hashes ni secretos en auditoría o logs.

La aplicación resuelve exactamente un puesto institucional activo llamado «Invitado» y verifica que no tenga módulos habilitados en `roles_modulos`. No fija un ID de puesto ni asigna módulos o ACL. Aun si un permiso apareciera en el futuro, el guard de rutas prevalece.

## Atomicidad e historial

La inserción de `tb_usuarios`, el vínculo activo REMOTE-03 y el marcador de cuenta limitada se coordinan en una transacción de base de datos. La cuenta y el vínculo se revierten si falla la validación o auditoría. El marcador es inmutable y registra actor, empleado, puesto, estación física, motivo, autorización efectiva y hora UTC. El flujo existente de asignación M03/M04 y autorización remota conserva sus propias transacciones, auditoría e idempotencia; no existe una transacción distribuida entre esos escritores. Si una etapa posterior falla, se conserva la cuenta/vínculo ya confirmados y el modal informa el paso pendiente para reanudar sin duplicar.

Las escrituras de nombres de usuario de los controladores institucionales protegidos y del alta limitada usan el mismo bloqueo advisory de MariaDB, evitando carreras incluso con la colación de usuario que puede equiparar variantes Unicode. Se aplica además la validación institucional de duplicados dentro de la transacción. No se agrega un índice único ni se limpia el padrón histórico con duplicados existentes.

## Acceso limitado

`tb_usuarios.portal_access_profile` distingue cuentas `STANDARD` y `ATTENDANCE_LIMITED`. Antes de instalar la migración no puede crearse una cuenta limitada y todas las cuentas históricas conservan el flujo normal. Si el esquema no permite verificar el perfil tras la instalación, `AuthMiddleware` falla de forma cerrada.

La allowlist se aplica después de validar el token y su correspondencia con la sesión, antes de llamar al controlador. Permite:

- `GET /home`, `GET /mi-asistencia` y `GET /perfil`.
- `GET /perfil/avatar/{id}` solo cuando `{id}` es el ID autenticado.
- Las operaciones POST de Mi asistencia; cambio de contraseña, actualización del perfil, 2FA y recuperación del correo; estado, generación/revocación del vínculo y verificación de Telegram existentes; actualización del token y cierre de sesión.

Cualquier otro método/ruta, incluso por URL directa o AJAX, recibe 403. Si no se puede verificar el perfil, recibe 503 y no continúa al controlador. `HomeController` muestra solo Mi asistencia cuando su servicio canónico confirma elegibilidad; no expone módulos estándar, tutoriales ni contadores.

## Migración requerida

`database/migrations/2026_12_18_000002_create_op_rh_v2_portal_limited_accounts.sql` es aditiva. Hace `fecha_nacimiento` nullable para representar ausencia real sin fecha ficticia, añade el marcador de acceso, crea las tablas de perfil/auditoría inmutables y sus triggers. Debe instalarse en una base aislada y validarse antes de cualquier instalación local autorizada. No se ejecutó en `bd_admongas` ni en Plesk.

## Captura y contratos preservados

No cambia TelegramService, webhook, `/start`, `op_token_telegram`, OTP, HMAC, API V2, contratos congelados, Lector ni J1/J2. Portal3 no inserta marcaciones. El API sigue siendo el único escritor canónico. El perfil limitado no obtiene automáticamente capacidades laborales ni de administración.

## Validación pendiente

La prueba manual en Chrome debe comprobar ambas opciones en el mismo modal, un usuario limitado solo con Mi asistencia condicional y Perfil, el rechazo de rutas administrativas directas, y la conservación del flujo existente de Telegram. La creación real de una cuenta requiere una autorización operativa separada y no forma parte de esta implementación.
