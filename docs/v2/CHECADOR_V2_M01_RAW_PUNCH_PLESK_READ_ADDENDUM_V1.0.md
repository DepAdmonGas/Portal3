# Checador V2 — M01 Reporte de marcaciones: lectura SQL Plesk V1.0

**Estado:** aprobado por el propietario para implementación local el 3 de diciembre de 2026.

**Ámbito:** únicamente los métodos M01 usados por el Reporte de marcaciones de Portal3 en preproducción Plesk.

## Aprobación y límites

Se autoriza que M01 consulte los eventos raw mediante la conexión institucional existente `default` cuando el destino efectivo corresponda a `bd_admongas_v2_preprod` y cumpla el perfil de preproducción de la adenda M01 SQL Daily Attendance V1.0. Esta autorización no habilita M02 ni ningún otro consumidor de `ChecadorRawPunchReadService` por consecuencia indirecta. Los métodos del Reporte habilitados se identifican explícitamente en el servicio; la lectura de Nómina por `readPage()` continúa sujeta al perfil previo.

La autorización no modifica Architecture Freeze, API, Lector ni otros contratos congelados. No autoriza producción, escritura, DDL, migraciones operativas, usuarios, grants o una conexión adicional. El perfil E2E se conserva separado, deshabilitado salvo `APP_ENV=test` y su validación de aislamiento; no se utiliza en Plesk.

## Perfil operativo requerido

El lector usa exclusivamente la conexión institucional `default` y rechaza la consulta salvo que:

- el entorno pertenezca al perfil institucional aprobado de preproducción;
- el driver sea MySQL/MariaDB;
- la base configurada y `DATABASE()` efectivo sean exactamente `bd_admongas_v2_preprod`;
- el puerto configurado sea válido y coincida con `@@port`;
- `@@hostname` y `CURRENT_USER()` devuelvan una identidad efectiva no vacía;
- los `SELECT` de cero filas sobre las columnas enumeradas abajo tengan éxito.

El nombre de la base por sí solo no acredita la identidad del servidor. Una discrepancia, permiso insuficiente, error SQL o conexión fallida conserva el resultado `database_unavailable`; nunca se presenta como un historial vacío. El servicio no ejecuta sentencias de escritura.

La comprobación efectiva valida las columnas consultadas de `op_rh_v2_marcaciones_crudas`, `op_rh_localidades`, `op_rh_v2_localidades_zonas_horarias`, `op_rh_personal`, `op_rh_v2_dispositivos`, `op_rh_v2_pareos_marcaciones_asociadas`, `op_rh_v2_pareos_jornada`, `op_rh_v2_pareos_segmentos` y `op_rh_v2_jornadas_programadas`. No solicita permiso sobre tablas ni campos que el lector no utiliza.

La autorización SQL no amplía la autorización de aplicación: actor, permiso M01, localidad/estación, adscripción y trabajador siguen comprobándose en los flujos existentes del servidor. El navegador no controla destino SQL ni aporta un ámbito de estación con autoridad.

## Validación operativa

La habilitación del código no constituye un preflight de PHP-FPM en Plesk. Antes de activar el Reporte allí, una persona operadora debe confirmar desde el runtime PHP-FPM autorizado el perfil de entorno, identidad efectiva, puerto, `DATABASE()`, columnas y permisos `SELECT`, usando las mismas cuentas de Portal3. No se inspeccionan ni muestran credenciales. Sin esa comprobación, el lector falla de forma segura.
