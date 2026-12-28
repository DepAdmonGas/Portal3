# FINAL-PORTAL3-07 — Ensayo conjunto Portal3 + API

Este paquete acompaña a [PREPROD_FINAL_PORTAL3_06](../PREPROD_FINAL_PORTAL3_06/README.md). Repara la verificación de estado de sus objetos de identidad/autorización y contiene un ensayo reproducible en una MariaDB desechable 10.11.19.

## Alcance

- Valida las migraciones originales de Portal3 y las dos migraciones obligatorias de API en este orden: identidad Portal3, autorización Portal3, captura API, completitud API.
- La API externa se lee desde el ZIP de commit `11ab2e76839cc42e1400e1ede130df6ff9d32357`. El ZIP no se copia al repositorio y las migraciones API no se reconstruyen ni se guardan aquí.
- No ejecuta cuentas limitadas Portal3, revocación opcional de políticas API, seeds, backfills, concesiones de permisos ni configuración de usuarios.
- No accede a Plesk, preproducción real, producción, API HTTP, Telegram o Lector.

## Requisitos y ejecución local

Se requiere Podman rootless, la imagen local `docker.io/library/mariadb:10.11.19`, `unzip`, Python 3, OpenSSL y `sha256sum`. El runner no descarga la imagen. Usa `--network=none`, socket local del contenedor y una contraseña aleatoria que vive solo dentro del contenedor.

```bash
cd /tmp/Portal3-checador-final-02
bash docs/release/2026-12-29/PREPROD_FINAL_PORTAL3_07/RUN_ISOLATED_JOINT_MARIADB.sh \
  --api-zip /home/silvinol/Descargas/PREPROD_FINAL_API_04.zip
```

El runner comprueba el CRC ZIP, el comentario Git, rutas y tipos de archivo, `MANIFEST.sha256`, `MIGRATIONS.sha256` y los hashes aprobados de las dos migraciones requeridas. Solo transmite al contenedor el wrapper API, los pre/postflights oficiales, los manifiestos de migración y las tres migraciones necesarias para verificar sus hashes. Ejecuta las dos migraciones obligatorias; la tercera permanece sin aplicar.

`SYNTHETIC_BASE_FIXTURE.sql` contiene únicamente datos sintéticos. Reproduce los tipos y columnas observados en la evidencia de preproducción que son relevantes para estas migraciones. Los nombres y cuerpos de los ocho triggers previos se aproximan como bloqueos BEFORE UPDATE/DELETE porque su definición real no fue entregada. Este ensayo no prueba equivalencia de esas definiciones con Plesk.

## Instalador Portal3 corregido

`APPLY_MANUAL.sh` del paquete `.06` ahora valida los seis FK de identidad, incluidos `fk_remote03_identity_audit_identity` y `fk_remote03_identity_audit_actor`. También contrasta columnas/tipos/nullability, PK, reglas FK, conteos y orden de índices, expresiones generadas, CHECK y nombre/tabla/momento/evento/fragmentos funcionales de triggers. Un objeto con el nombre correcto pero una definición incompatible se clasifica como parcial y bloquea toda migración.

Los cambios y el hash del instalador se reflejan en `../PREPROD_FINAL_PORTAL3_06/SHA256SUMS`. Las migraciones Portal3 canónicas no cambiaron.

## Evidencia Plesk antes de cualquier DDL

Esta sesión no realizó conexión con Plesk. El operador debe seleccionar explícitamente el esquema y comprobar la salida antes de continuar:

```bash
plesk db -D bd_admongas_v2_preprod -N -B -e \
  "SELECT DATABASE(), VERSION(), @@hostname, @@port, @@server_id, @@datadir"
```

La primera columna debe ser exactamente `bd_admongas_v2_preprod`. Si muestra `psa`, otro nombre o no coincide con la evidencia revisada, detenerse. Esta condición evita asumir qué base seleccionó el cliente.

Ejecutar los preflights oficiales sin DDL:

```bash
API_ZIP=/ruta/externa/PREPROD_FINAL_API_04.zip

plesk db -D bd_admongas_v2_preprod \
  < docs/release/2026-12-29/PREPROD_FINAL_PORTAL3_06/PREPROD_PREFLIGHT_READ_ONLY.sql

unzip -p "$API_ZIP" \
  docs/release/2026-12-29/PREPROD_FINAL_API_04/PREPROD_PREFLIGHT_READ_ONLY.sql \
  | plesk db -D bd_admongas_v2_preprod
```

Comparar host, puerto, `server_id`, `datadir`, versión, tablas y dependencias con la evidencia aceptada. No ejecutar DDL si una tabla API de captura/completitud ya existe parcialmente, si cambió la línea base RAW, o si falta alguna dependencia Portal3.

### Autenticación de los wrappers

Los wrappers de Portal3 y API exigen un archivo de opciones MariaDB externo con modo `0400` o `0600`. El propietario debe provisionar ese archivo mediante el mecanismo institucional de credenciales y mantenerlo fuera del paquete. Este documento y sus comandos no contienen contraseñas. La ruta del archivo no es una contraseña.

Antes de ejecutar los wrappers, verificar que la conexión de ese archivo coincide con el mismo esquema y servidor que devolvió el comando `plesk db` anterior. El wrapper API exige además que se exporten los valores revisados `PREPROD_EXPECTED_HOSTNAME`, `PREPROD_EXPECTED_PORT`, `PREPROD_EXPECTED_SERVER_ID` y `PREPROD_EXPECTED_DATADIR`. El wrapper compara esos valores con la sesión real antes de DDL.

Si no existe un archivo protegido autorizado o su conexión no coincide con la salida de `plesk db`, la instalación queda detenida. No copiar una contraseña a comandos, argumentos, documentación, historial de shell ni al repositorio.

### Invocación después de autorizar el cambio

Ejecutar estos comandos en el servidor/entorno administrativo aprobado, después de revisar la identidad de la conexión. `MYSQL_DEFAULTS_FILE` es la ruta al archivo protegido que provisiona el operador; no escribir su contenido en el shell.

```bash
SCHEMA=bd_admongas_v2_preprod
MYSQL_DEFAULTS_FILE=/ruta/protegida/mariadb-preprod.cnf
P3_PKG=/ruta/exportada/docs/release/2026-12-29/PREPROD_FINAL_PORTAL3_06
API_PKG=/ruta/externa/PREPROD_FINAL_API_04

IFS=$'\t' read -r VALIDATED_SCHEMA VALIDATED_VERSION PREPROD_EXPECTED_HOSTNAME \
  PREPROD_EXPECTED_PORT PREPROD_EXPECTED_SERVER_ID PREPROD_EXPECTED_DATADIR \
  < <(plesk db -D "$SCHEMA" -N -B -e \
      "SELECT DATABASE(),VERSION(),@@hostname,@@port,@@server_id,@@datadir")
test "$VALIDATED_SCHEMA" = "$SCHEMA" || exit 2

"$P3_PKG/APPLY_MANUAL.sh" --defaults-extra-file "$MYSQL_DEFAULTS_FILE" \
  --environment preprod --schema "$SCHEMA" --preflight
```

Conservar y revisar el resultado. Solo tras aprobarlo, ejecutar Portal3 core y después las dos migraciones API con sus wrappers originales:

```bash
"$P3_PKG/APPLY_MANUAL.sh" --defaults-extra-file "$MYSQL_DEFAULTS_FILE" \
  --environment preprod --schema "$SCHEMA" --apply-core --confirm-schema "$SCHEMA"

export MARIADB_DEFAULTS_FILE="$MYSQL_DEFAULTS_FILE"
export PREPROD_EXPECTED_HOSTNAME PREPROD_EXPECTED_PORT PREPROD_EXPECTED_SERVER_ID PREPROD_EXPECTED_DATADIR
bash "$API_PKG/run_migration_preprod.sh" 2026_12_18_000001_create_portal_capture_remote.sql
bash "$API_PKG/run_migration_preprod.sh" 2026_12_22_000001_create_remote_source_completeness.sql
```

No ejecutar la migración opcional `2026_12_22_000002_add_remote_source_policy_revocation_state.sql`. Si una migración termina con error, no ejecutar la siguiente ni repetir la fallida; aplicar el procedimiento de recuperación.

## Orden de ejecución en preproducción

1. Respaldo conforme al procedimiento institucional y preflights oficiales.
2. Portal3 `.06/APPLY_MANUAL.sh --preflight` con esquema literal `bd_admongas_v2_preprod`.
3. Portal3 `--apply-core`: migración de identidad y después autorización.
4. API `run_migration_preprod.sh 2026_12_18_000001_create_portal_capture_remote.sql`.
5. API `run_migration_preprod.sh 2026_12_22_000001_create_remote_source_completeness.sql`.
6. Pre/postflight de ambos paquetes y revisión de las FK, RAW, triggers, filas históricas y resultados.

No ejecutar la migración Portal3 de cuentas limitadas, la revocación opcional API ni scripts de población. Las migraciones MariaDB incluyen DDL que no es una transacción reversible: ante un fallo, detenerse y conservar esquema/log para comparar con [RECOVERY_PROCEDURE.md](RECOVERY_PROCEDURE.md); no volver a ejecutar el archivo completo.

## Integridad

Ejecutar `sha256sum --check` en los `SHA256SUMS` de `.06` y `.07` desde la raíz del candidato. `VERIFY_REMOTE_CORE_READ_ONLY.sql` permite revisar los objetos Portal3 de identidad/autorización y las dependencias API sin listar datos personales.

## Exportar solo los artefactos de liberación

Después del commit local final, se puede generar un ZIP con solo los dos paquetes de liberación y las migraciones canónicas Portal3 que `.06` verifica:

```bash
git -C /tmp/Portal3-checador-final-02 archive \
  --format=zip \
  --output=/tmp/PORTAL3_CHECADOR_FINAL_20261229.zip \
  "$(git -C /tmp/Portal3-checador-final-02 rev-parse HEAD)" \
  docs/release/2026-12-29/PREPROD_FINAL_PORTAL3_06 \
  docs/release/2026-12-29/PREPROD_FINAL_PORTAL3_07 \
  database/migrations/2026_12_17_000001_create_op_rh_v2_portal_worker_identity.sql \
  database/migrations/2026_12_17_000002_create_op_rh_v2_portal_remote_attendance_authorizations.sql \
  database/migrations/2026_12_18_000002_create_op_rh_v2_portal_limited_accounts.sql
```

Confirmar que `HEAD` es el commit local final revisado antes de exportar. Este comando exporta una ruta concreta del commit y no incluye el ZIP API, el bootstrap local excluido ni archivos ajenos.
