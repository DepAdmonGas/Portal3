# Autenticación

## Propósito

Documentar el sistema de autenticación de Portal3: mecanismos, flujo y componentes.

## Alcance

Login, logout, sesiones, JWT, refresh tokens, 2FA.

---

## Mecanismo de autenticación

### **Confirmado**

Portal3 usa un sistema **dual** de autenticación:

1. **Sesión PHP** (`$_SESSION['usuario']`) — datos del usuario para la aplicación
2. **JWT en cookies HttpOnly** — access token + refresh token para validación por petición

Ambos mecanismos deben estar válidos para que una petición sea autenticada.

---

## Flujo de login (confirmado)

```
POST /login
  → LoginController::login()
  → AuthenticationService::login($usuario, $password, $twoFactorCode)
      → UsuarioRepository::findActiveByUsername($usuario)
      → PasswordService::verify($password, $user->password, $user->password_hash)
      → TwoFactorService::validate($user, $twoFactorCode)  [si 2FA activo]
      → Promueve el hash de la cuenta si su ID pertenece al piloto
      → SessionService::start([datos del usuario])
      → ModuloService::guardarEnSesion($user->id)
      → ModuloDptoOperativoService::guardarEnSesion($user->id)
      → TokenService::issue($user)  → emite JWT + cookies
  → Retorna LoginResult (DTO)
```

---

## Transición de contraseñas

La migración [tb_usuarios_password_hash.sql](../../database/migrations/tb_usuarios_password_hash.sql) agrega una columna nullable en MariaDB. El orden de despliegue es confirmar que el PHP del servidor web admite Argon2id, ejecutar la migración y luego habilitar el código de la aplicación. En el esquema verificado, `password` es obligatorio. En altas nuevas recibe una cadena vacía y la credencial se almacena como hash.

Usuarios, Personal y Perfil escriben las contraseñas nuevas mediante `PasswordService`. Cuando `password_hash` tiene un valor, el login verifica exclusivamente ese hash. El login consulta `password` solo si `password_hash` es `NULL`.

`PASSWORD_HASH_PILOT_USER_IDS` acepta IDs separados por comas desde el entorno del servidor. Su valor por defecto es vacío. Al completar un inicio de sesión con una cuenta incluida, se guarda el hash si todavía es `NULL`. Los formularios administrativos de Usuarios y Personal admiten editar los datos de esas cuentas. El cambio de contraseña de una cuenta incluida en el piloto se hace desde Perfil.

Vaciar la lista detiene nuevas promociones por login. Las cuentas con hash siguen usando ese hash, así que cualquier reversión de código debe conservar la lectura de `password_hash`. La prueba sintética se ejecuta con `php tests/password_hash_credentials_regression.php`.

---

## Recuperación asistida

En **Usuarios**, la opción **Recuperación asistida** está en el menú de tres puntos de cada fila. El puesto 25 puede recuperar cualquier otra cuenta activa, con o sin correo, teléfono o Telegram. La opción aparece deshabilitada en las cuentas eliminadas y en la propia cuenta del administrador. La persona del puesto 25 coteja en persona una identificación oficial o institucional, confirma la comprobación y pulsa **Generar código**, incluso para cuentas privilegiadas o con 2FA. La auditoría registra el ID del administrador y la hora de la comprobación, la emisión, el reemplazo y el canje, y conserva los registros históricos del flujo anterior.

El código se muestra a quien lo emite y vence en 15 minutos. El modal permite copiar la URL de canje y entregar ambos datos a la persona. El mismo administrador puede enviarlos por correo una vez, a una dirección que la persona haya confirmado. Portal3 usa `APP_URL` para armar la URL del correo y el servicio SMTP existente con verificación TLS. La auditoría guarda el intento y el resultado del envío. El correo capturado se usa para esa entrega y el perfil conserva su dirección registrada. La emisión reemplaza los códigos asistidos anteriores de esa cuenta. La recuperación cambia la contraseña y mantiene la configuración de 2FA.

La columna **Telegram** del listado muestra el icono azul cuando la cuenta tiene un chat vinculado y una X roja en los demás casos.

El administrador comparte el enlace **Recuperación asistida** desde el modal de Usuarios. La persona canjea el código en `/recuperacion-asistida` y elige su contraseña. El canje guarda el hash, consume el código y actualiza `auth_version` en una sola transacción. Los tokens de acceso y de renovación anteriores dejan de autorizar solicitudes. El cambio de contraseña desde Perfil o cualquier otro flujo permitido incrementa la misma versión e invalida las solicitudes de recuperación pendientes.

Para habilitar la entrega, ejecutar [tb_usuarios_recuperacion_asistida.sql](../../database/migrations/tb_usuarios_recuperacion_asistida.sql) después de la migración de `password_hash` y antes de desplegar el código. Si hay varias instancias, el directorio privado del limitador debe ser compartido.

Ejecutar `php tests/assisted_recovery_regression.php` para las pruebas sintéticas en SQLite o agregar `--mariadb` para probar también la migración en tablas temporales del servidor local.

---

## Recuperación desde Login

**¿Olvidaste tu contraseña?** solicita el nombre de usuario y muestra la misma confirmación para todas las solicitudes. Portal3 entrega el mismo código al chat de Telegram vinculado y al correo verificado cuando ambos están disponibles. El código vence en 15 minutos y se consume una sola vez. El servidor exige dos minutos entre solicitudes de una misma IP, aunque se escriba otro usuario, y aplica un límite de emisión por cuenta. Al canjear un código, quedan invalidados los demás códigos de recuperación de la cuenta. Si la cuenta carece de un medio verificado disponible, puede acudir al procedimiento asistido.

Para habilitar el correo, aplicar [tb_usuarios_recovery_email.sql](../../database/migrations/tb_usuarios_recovery_email.sql). En **Perfil → Seguridad → Correo de recuperación**, el usuario captura su correo, confirma la contraseña actual y canjea el código enviado a esa dirección. La dirección se guarda al verificarla. **Revocar correo** pide la contraseña actual, invalida los códigos de recuperación enviados a esa dirección y conserva el dato de contacto. Para usar ese correo u otro para recuperación se requiere una nueva verificación. Los envíos de recuperación y verificación usan SMTP con validación TLS.

Los códigos de Login utilizan las tablas de recuperación existentes con `solicitado_por = 0` y un digest ligado a los medios verificados al momento de emitirlos. Cada formulario acepta los códigos de su propio flujo. Al completar cualquiera de los dos canjes, Portal3 invalida las sesiones anteriores, conserva 2FA y vuelve al Login con una confirmación. Si vence el token de seguridad del formulario, Portal3 vuelve a mostrarlo con un aviso y solicita capturar de nuevo los datos.

| Operación | Límite en el servidor |
|---|---|
| Contraseña de inicio de sesión | Cinco intentos por nombre de usuario en cinco minutos. También se limita el volumen total por IP. |
| Segundo paso de inicio de sesión | Cinco intentos por cuenta y treinta por IP en cinco minutos, compartidos entre autenticador, respaldo, correo y Telegram. |
| Solicitud de restablecimiento de contraseña | Cinco solicitudes por IP y cinco emisiones por cuenta en quince minutos, con dos minutos entre solicitudes de una misma IP o emisiones de una misma cuenta. |
| Canje de contraseña | Cinco intentos por IP en cinco minutos, compartidos entre el restablecimiento desde Login y la recuperación asistida. |
| Códigos y claves de Perfil | Cinco envíos o generaciones por cuenta y operación en quince minutos, con un minuto entre solicitudes. Los códigos de segundo factor enviados desde Login comparten el límite por cuenta y tienen un límite adicional de treinta envíos por IP en quince minutos. |
| Recuperación asistida | Cinco generaciones y cinco envíos por administrador en quince minutos, con un minuto entre solicitudes de cada tipo. |

Los contadores se conservan fuera de la sesión, incluso al recargar o abrir otra pestaña. Si hay varias instancias, el directorio privado del limitador debe ser compartido. La aplicación pausa las operaciones limitadas cuando ese almacenamiento no está disponible.

## Flujo de validación por petición (confirmado)

```
AuthMiddleware::handle()
  → TokenService::validateAccessToken()   (lee cookie 'token')
      → Si es de acceso y corresponde a la versión activa de la cuenta: continúa
      → Si inválido/expirado:
          → TokenService::refresh()       (lee cookie 'refresh_token')
          → Si refresh válido: emite nuevo access token
          → Si ambos inválidos: redirectLogin()
  → Verifica que la sesión PHP corresponda a la misma cuenta del token
  → Actualiza LAST_ACTIVITY en sesión
  → Si access token expira en <10 min: renueva automáticamente
```

---

## JWT

### **Confirmado** — `app/Core/JWTService.php`

| Parámetro | Valor |
|---|---|
| Algoritmo | HS256 |
| Access token TTL | 3600 segundos (1 hora) |
| Refresh token TTL | 604800 segundos (7 días) |
| Claim `type` | `'access'` o `'refresh'` |
| Claim `jti` | UUID aleatorio (16 bytes hex) para identificación única |
| Secreto | `JWT_SECRET` (variable de entorno) |

---

## Autenticación de Dos Factores (2FA)

Desde **Perfil → Seguridad**, el usuario vincula una aplicación de autenticación con el QR o con la clave manual. Si el inicio de sesión tiene cinco minutos o más, Portal3 pide confirmar la contraseña antes de mostrar el QR. En la pantalla del QR el usuario ingresa el código TOTP de seis dígitos. La configuración pendiente dura cinco minutos y conserva su clave y el nombre de la cuenta al reabrir el modal. **Generar otra clave** reemplaza el QR y cambia el identificador que aparece en la aplicación. Portal3 muestra diez códigos de respaldo una vez y cierra las sesiones anteriores. Para desactivar 2FA exige la contraseña actual y un código vigente o de respaldo.

En el Login, después de comprobar el usuario y la contraseña, las cuentas con 2FA pasan a `/login/verificar`. La sesión se inicia cuando el servidor valida un código de la aplicación o uno de respaldo. El verificador usa TOTP de 30 segundos, acepta un paso de desfase y registra el último intervalo consumido para impedir su reutilización. Los códigos de respaldo se almacenan como hashes y se consumen una vez.

Con 2FA activa, **Probar otro método** muestra los respaldos disponibles, el correo verificado y el chat de Telegram verificado y exclusivo de la cuenta. El código enviado completa el inicio de sesión y vence junto con la solicitud, cuyo plazo es de cinco minutos. Se aplica un límite por cuenta y una espera de un minuto entre envíos. El medio debe seguir verificado al confirmar el código.

**Revocar autenticador** confirma la contraseña y un código de respaldo disponible o un código nuevo de correo o Telegram. Portal3 desactiva 2FA, invalida todos los respaldos y cierra las sesiones. Los contactos siguen vinculados y vuelven a estar disponibles como segundo factor al configurar un autenticador nuevo. La recuperación de contraseña conserva el estado de 2FA.

Para habilitar la configuración, aplicar [tb_usuarios_totp.sql](../../database/migrations/tb_usuarios_totp.sql) después de las migraciones de `password_hash` y `auth_version`, y configurar `TOTP_ENCRYPTION_KEY` con 32 bytes aleatorios en Base64. Portal3 cifra con esa llave los secretos nuevos y puede verificar secretos Base32 de instalaciones anteriores. La misma llave debe mantenerse disponible para las cuentas configuradas. El QR se genera localmente con BaconQrCode. Si PHP carece de XMLWriter, la clave manual sigue disponible.

---

## Datos de sesión del usuario (confirmados)

```php
$_SESSION['usuario'] = [
    'id'              => $user->id,
    'usuario'         => $user->usuario,
    'nombre'          => $user->nombre,
    'id_estacion'     => $user->id_gas,
    'nombre_estacion' => $estacion?->nombre,
    'multiestacion'   => bool,
]
```

---

## Flujo de logout (confirmado)

```
POST /logout
  → AuthController::logout()
  → AuthenticationService::logout()
      → TokenService::forgetCookies()   (elimina cookies JWT)
      → SessionService::logout()         (destruye sesión)
```

---

## Archivos relevantes

- `app/Controllers/LoginController.php`
- `app/Controllers/AuthController.php`
- `app/Services/AuthenticationService.php`
- `app/Services/TokenService.php`
- `app/Services/SessionService.php`
- `app/Core/JWTService.php`
- `app/Core/Auth.php`
- `app/Core/Session.php`
- `app/Core/PasswordService.php`
- `app/Core/TwoFactorService.php`
- `app/Middleware/AuthMiddleware.php`
- `app/DTO/LoginResult.php`
- `app/Repositories/UsuarioRepository.php`

---

## Preguntas pendientes

- TODO: ¿Existe blacklist de JWT revocados?
- TODO: ¿Cómo se manejan múltiples sesiones simultáneas del mismo usuario?
- TODO: ¿Qué hace exactamente `ModuloDptoOperativoService::guardarEnSesion()`?
- TODO: ¿Qué datos almacena `ModuloService::guardarEnSesion()` en sesión?
- TODO: ¿El 2FA es obligatorio o opcional por usuario?
