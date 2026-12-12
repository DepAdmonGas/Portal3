# Checador V2 — extensión del perfil E2E aislado V1.1

El propietario autoriza extender exclusivamente las pruebas automatizadas del Reporte M01 para que `ChecadorRawPunchReadService` utilice la misma instancia MariaDB desechable definida por `CHECADOR_V2_E2E_ISOLATED_TEST_ADDENDUM_V1.0.md`.

Esta extensión no crea otro perfil y no autoriza conexiones operativas. Sólo se acepta con `APP_ENV=test`, `CHECADOR_E2E_ISOLATED=1`, el esquema sintético `checador_batch_isolated_v1`, configuración MySQL local con usuario de prueba sin contraseña, el socket privado del runner y coincidencia entre ese socket y `pdo_mysql.default_socket`. Antes de devolver la conexión, Portal3 vuelve a llamar `ChecadorE2EIsolation::verify()` sobre la identidad efectiva de MariaDB, incluyendo esquema, socket, directorio de datos, puerto cero, `skip_networking`, PID, proceso y principal.

Si cualquier dato no coincide, la lectura se rechaza. El perfil queda deshabilitado por defecto. Los perfiles local de desarrollo, Fedora, preproducción y producción mantienen sus verificaciones y destinos actuales; esta extensión no amplía `authorizedReadConnection()` para ningún destino operativo. Architecture Freeze, permisos institucionales, filtros de estación, controles de membresía y consultas de sólo lectura permanecen sin cambios.

La autorización cubre únicamente validación aislada del Reporte mediante el runner existente. Los datos son sintéticos y la instancia temporal se elimina al finalizar. No autoriza migraciones operativas, cambios en API/Lector, despliegues ni uso de credenciales reales.
