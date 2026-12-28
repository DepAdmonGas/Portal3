# REMOTE-SIMPLIFY-01 — Contrato de simplificación de administración remota

**Estado:** implementación local para validación del propietario. No publicado ni desplegado.\
**Alcance:** directorio de personal activo y configuración administrativa desde Asistencia remota.\
**Contratos preservados:** Portal + Telegram V1.0, captura remota V1.1, REMOTE-03 y REMOTE-04.

## Directorio y estado uniforme

El directorio de Sistemas consulta el padrón activo `op_rh_personal` mediante paginación server-side de DataTables. La respuesta tanto global como por localidad siempre incluye `remote_authorization_state`; no se omite para personas sin cuenta, sin adscripción, con historial ambiguo, sin autorización, Telegram pendiente, cuenta inactiva o vínculo revocado. Estados globales incluyen `NO_WORKPLACE`, `WORKPLACE_REVIEW`, `NO_ACCOUNT`, `BLOCKED_IDENTITY`, `BLOCKED_ACCOUNT`, `BLOCKED_TELEGRAM`, `NONE`, `SCHEDULED`, `EXPIRED`, `REVOKED`, `PARTIAL_AUTHORIZATION` y `CURRENT`.

Los nombres, números de empleado e identidades vienen de sus fuentes institucionales. La pantalla no vincula por coincidencia de nombre, correo, teléfono, `id_gas` o ID coincidente.

## Una acción de configuración

Las acciones de fila son Configurar asistencia, Ver historial y Deshabilitar asistencia remota. Configurar abre un solo modal `modal-xl`, centrado y desplazable, con empleado, cuenta existente, Telegram, localidad laboral, horario, autorización y un motivo compartido. Un solo botón Guardar configuración llama, en secuencia, a los escritores existentes:

1. vínculo explícito REMOTE-03;
2. adscripción explícita al historial laboral canónico, cuando falta y es resoluble;
3. lectura del editor M03 y, si se solicita, creación de plantilla fija M04;
4. escritura del horario habitual M03;
5. autorización remota REMOTE-04.

No existe una transacción común entre estos sistemas. Cada escritor conserva su propia transacción, guardas de autorización, auditoría, readback e idempotencia. Si una operación previa se confirmó y la siguiente falla, el modal informa el paso pendiente y conserva los resultados confirmados; volver a guardar reutiliza vínculos/adscripciones idénticos o las claves idempotentes M03/M04. Nunca se presenta éxito completo después de un fallo. El operador debe conservar el mismo motivo al reintentar una operación cuya clave idempotente ya se envió.

Los historiales ambiguos o inválidos se muestran como bloqueo visible y no permiten asignar una localidad desde la pantalla. Una persona sin adscripción canónica confirmada debe recibir una localidad y fecha explícitas del selector autorizado. No se cambia ni se reemplaza historia laboral anterior.

## Horarios antes de autorizar captura

El administrador puede consultar y programar un horario por el lector/escritor canónico M03 antes de crear la autorización individual de captura. Cada lectura/escritura requiere que el actor activo tenga la capacidad efectiva y el alcance Checador correspondiente. Para cada fecha objetivo el servidor vuelve a resolver la localidad laboral canónica única y la zona horaria institucional; la escritura sigue pasando por `ChecadorWeeklyScheduleSqlWriteService`, su transacción, locks, validación de asignaciones esperadas, protección de jornadas materializadas y conflicto con cambios temporales. Crear una plantilla fija sigue usando M04 y sus restricciones de puesto y alcance. No se exige una autorización remota del trabajador para que el operador programe su horario.

## Cuentas limitadas — REMOTE-SIMPLIFY-03

El addendum `REMOTE_SIMPLIFY_03_ADDENDUM_20261218.md` define la creación de una cuenta limitada desde el mismo modal. El perfil se marca explícitamente en `tb_usuarios.portal_access_profile`; la guardia central de `AuthMiddleware` restringe en el servidor las rutas GET y POST, incluidas solicitudes AJAX y URL directas. El Home de esas cuentas contiene únicamente Mi asistencia cuando el servicio canónico confirma elegibilidad. Perfil y el flujo existente de Telegram permanecen accesibles sin cambios al bot ni al token de vinculación.

La cuenta se crea solo para un empleado activo existente en RH y dentro de la misma transacción que su vínculo REMOTE-03. La cuenta usa el puesto institucional de acceso mínimo «Invitado», cuya ausencia de ACL se verifica en el servidor. No se infieren identidades ni se generan localidad, puesto laboral o fecha de nacimiento; el `id_gas` se toma únicamente de una estación física activa verificada en el expediente. Usuario y contraseña se validan con los servicios institucionales, se persisten con el hash Argon2id, y el valor de contraseña se borra del modal después de la respuesta.

La migración aditiva `2026_12_18_000002_create_op_rh_v2_portal_limited_accounts.sql` agrega el marcador y un historial inmutable de creación. Requiere instalación controlada antes de que el flujo pueda operar. No se han creado cuentas reales ni ejecutado la migración como parte del cambio local.

## Límites de captura

Esta simplificación no modifica TelegramService, webhook, `/perfil`, `/start`, `op_token_telegram`, OTP, HMAC ni el cliente de captura. El API V2 conserva el único flujo autorizado de escritura de marcaciones y sus cuatro comandos POST; Portal3 no introduce GET generales al API, no escribe marcas y no cambia J1/J2 ni Lector. La autorización administrativa y un estado Telegram verificado no se presentan como una marcación ni como garantía de sincronización biométrica.

## Validación manual pendiente

En Chrome local, abrir Checador → Asistencia remota y comprobar: carga del padrón completo sin warning DataTables; selector de empleado/cuenta; estado de Telegram; alta/reintento de las operaciones requeridas; mensajes pendientes tras cada paso; consulta y asignación M03; autorización permanente/temporal; historial y revocación. Probar una persona sin adscripción, una con historial ambiguo y una sin cuenta. No crear una cuenta limitada ni una marcación real como parte de esta validación.
