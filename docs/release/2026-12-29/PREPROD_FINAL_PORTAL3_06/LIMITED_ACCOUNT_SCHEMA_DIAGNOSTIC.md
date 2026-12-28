# Diagnóstico del perfil de cuenta limitada

`portal_access_profile` no es necesario para usuarios normales, identidad Portal3/RH ni autorizaciones remotas. La corrección incluida en Portal3 primero verifica si la columna existe. Si está ausente, clasifica una cuenta autenticada como `STANDARD`; si la consulta de esquema falla o la cuenta tiene un perfil inválido, se mantiene el cierre seguro con `unavailable`.

Esto evita el error `Unknown column portal_access_profile` en el middleware, que podía convertir cada solicitud autenticada en HTTP 503 aun para cuentas ordinarias. El login/token no necesita la columna; Home, menú y Mi asistencia mantienen la ruta normal cuando no se ha instalado el paso opcional.

La creación de cuentas limitadas sí necesita el paso 3 completo. El servicio de identidad verifica la columna, tablas y triggers antes de crear una cuenta, por lo que la función no se habilita si falta la migración.

La migración limitada también declara `fecha_nacimiento DATE NULL`. El preflight informa tipo y nulabilidad. No la ejecutes si el tipo no es exactamente `DATE`; no hay evidencia de metadatos reales de preproducción/producción en este paquete.

Al agregar el perfil, el default `STANDARD` se aplica a filas existentes. No se insertan filas de identidad, cuenta limitada, permiso ni autorización y no se alteran credentials, Telegram, ACL o marcaciones.
