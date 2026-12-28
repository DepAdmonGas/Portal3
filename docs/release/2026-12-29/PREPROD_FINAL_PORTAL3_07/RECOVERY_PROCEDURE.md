# Recuperación de DDL parcial — Portal3 + API

## Regla

Las sentencias DDL de MariaDB pueden confirmar cambios antes de que termine un archivo. Un error no demuestra que el esquema haya quedado intacto. No reejecutar una migración completa ni emitir `DROP`, `ROLLBACK` o reparación improvisada contra preproducción/producción.

## Antes del primer DDL

1. Confirmar `SELECT DATABASE()` igual a `bd_admongas_v2_preprod` y contrastar host, puerto, `server_id`, `datadir` y versión con el preflight revisado.
2. Retener el respaldo institucional y las salidas de ambos preflights de solo lectura.
3. Confirmar que existen las cuatro tablas de identidad/autorización de Portal3 y que el preflight de API informa ausentes las cinco tablas de captura y las dos de completitud.
4. Confirmar RAW: `id_dispositivo INT(11) NOT NULL`, dos referencias `VARCHAR(64) NOT NULL`, charset/collation esperados e índice único `(id_dispositivo,event_uuid)`.
5. No iniciar si hay diferencias de esquema, triggers, migraciones o permisos SQL.

## Si falla cualquier sentencia

1. Detener toda migración posterior. No repetir el archivo fallido.
2. Conservar stdout/stderr, fecha/hora, SHA del paquete, `DATABASE()`, versión e identidad del servidor; no adjuntar credenciales.
3. Ejecutar únicamente consultas de lectura de `PREPROD_PREFLIGHT_READ_ONLY.sql`, `PREPROD_POSTFLIGHT_READ_ONLY.sql` y `VERIFY_REMOTE_CORE_READ_ONLY.sql` con el esquema explícito.
4. Comparar cada objeto parcial por nombre, definición, tipo, nullability, índices, FKs, CHECK, triggers y cuerpos con las migraciones exactas y el estado previo.
5. Si la estructura no es idéntica a una etapa completa documentada o la causa no queda demostrada, escalar al responsable de base de datos/Portal3 y restaurar solo mediante el plan institucional aprobado.
6. Reanudar una migración únicamente cuando el wrapper institucional confirme que los objetos del grupo ya están completos y equivalentes, o cuando un plan de recuperación revisado demuestre que el estado parcial fue restaurado.

La rama de prueba `release07_identity_resume` demuestra solo la reanudación sintética de Portal3 cuando la migración de identidad está completa y la migración de autorización está ausente. No autoriza inferir que otro estado parcial sea reanudable.

## Restauración

La prueba usa un dump sintético anterior al ensayo y lo restaura en otro esquema dentro del mismo contenedor desechable. Comprueba cantidades de filas, firmas sintéticas y triggers fixture. No es un plan de restauración para datos operativos ni sustituye un respaldo de Plesk probado.
