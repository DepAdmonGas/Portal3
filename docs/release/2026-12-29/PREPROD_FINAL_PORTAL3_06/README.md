# Paquete SQL Portal3 06

Paquete manual y verificable para las dependencias SQL de Portal3 que requiere la liberación del 29 de diciembre de 2026. No contiene credenciales, datos reales ni cambios de API.

## Alcance

Las migraciones canónicas continúan en `database/migrations/`; este paquete las referencia por ruta y SHA-256. No hay copias reconstruidas.

- **Núcleo requerido:** identidad Portal3/RH y autorizaciones remotas, en ese orden. La API `11ab2e76839cc42e1400e1ede130df6ff9d32357` declara estas dos migraciones Portal3 como dependencias externas. Instálelas antes de ejecutar la migración de captura propiedad de API.
- **Opcional:** cuentas limitadas. Solo se requiere al crear cuentas Portal3 restringidas a Mi asistencia. No es necesario para vincular una cuenta existente, autorizarla ni para las dependencias externas de API.

La migración opcional cambia `tb_usuarios.fecha_nacimiento` a `DATE NULL`, añade `portal_access_profile` con valor predeterminado `STANDARD` y crea dos tablas con siete triggers. La ejecución solo es apta cuando el preflight confirma que `fecha_nacimiento` ya es `DATE`; cualquier otro tipo bloquea la instalación opcional.

## Compatibilidad conocida

La información disponible del operador describe preproducción como MariaDB 10.11.19, esquema `bd_admongas_v2_preprod`, con charset/collation predeterminados `utf8mb3_general_ci` y varias collations históricas. También informa que las seis tablas nuevas y `portal_access_profile` no aparecen en el inventario. Este paquete no se conectó a Plesk y no recibió las definiciones exactas de columnas, índices o FKs de esas tablas base; por ello esos datos no equivalen a un preflight ejecutado. El wrapper acepta solo MariaDB 10.11.x, inspecciona motores y tipos reales antes de DDL, y el operador debe conservar la salida del preflight.

Las columnas numéricas que estas migraciones referencian deben ser `INT` signed en `tb_usuarios.id`, `op_rh_personal.id` y `op_rh_localidades.id`. `id_estacion` no participa como FK en estas tres migraciones; el SQL de preflight muestra sus tipos junto con `tb_estaciones.id` para revisión. `identity_id`/`authorization_id` se crean como `BIGINT UNSIGNED`; las FKs existentes se comprueban por nombre y destino. Las collations mixtas no cambian la compatibilidad de esas claves numéricas.

## Verificación antes de cualquier escritura

1. Extrae el paquete desde el SHA indicado en la entrega y ejecuta `sha256sum -c docs/release/2026-12-29/PREPROD_FINAL_PORTAL3_06/SHA256SUMS` desde la raíz extraída.
2. Ejecuta `bash docs/release/2026-12-29/PREPROD_FINAL_PORTAL3_06/APPLY_MANUAL.sh --defaults-extra-file /ruta/a/cliente.cnf --environment preprod --schema bd_admongas_v2_preprod --preflight`.
3. Revisa el esquema seleccionado, versión MariaDB, motores, tipos y signedness de claves, objetos previos y collations. El paquete se detiene si el nombre no se indica explícitamente, si el cliente acaba en `psa`, o si encuentra incompatibilidad o DDL parcial.
4. Para producción, sustituye `preprod` por `production` y `bd_admongas_v2_preprod` por el esquema verificado por el operador. El paquete no supone ningún nombre de producción.
5. Solo después de revisar el resultado, la persona operadora puede ejecutar `--apply-core --confirm-schema NOMBRE_EXACTO`. La migración opcional se ejecuta en una invocación separada con `--apply-limited --confirm-schema NOMBRE_EXACTO`.
6. Conserva stdout/stderr de la sesión como evidencia local y ejecuta `POSTFLIGHT_READ_ONLY.sql` contra el mismo esquema seleccionado.

## Ejecución manual mediante SSH en Plesk

Entra por SSH mediante el procedimiento institucional y extrae el archivo de liberación en una ruta temporal. El archivo debe incluir el paquete y las migraciones canónicas, por ejemplo el resultado del `git archive` indicado en la entrega. Usa un archivo de opciones MariaDB ya aprobado y protegido (modo `0600` o `0400`); el paquete no crea ni modifica secretos.

Desde la raíz extraída, verifica `sha256sum -c docs/release/2026-12-29/PREPROD_FINAL_PORTAL3_06/SHA256SUMS`. Para preproducción, ejecuta el wrapper primero con `--environment preprod --schema bd_admongas_v2_preprod --preflight`. Para producción, usa `--environment production --schema NOMBRE_REAL_CONFIRMADO --preflight`; el nombre se debe obtener del operador/DBA y no se presupone aquí. Conserva y revisa la salida. Si pasa, la persona operadora puede iniciar por separado `--apply-core --confirm-schema NOMBRE_EXACTO`; las cuentas limitadas requieren una segunda invocación explícita `--apply-limited --confirm-schema NOMBRE_EXACTO`.

La inspección SQL manual equivalente es `mariadb --defaults-extra-file=/ruta/protegida/cliente.cnf --database=NOMBRE_EXACTO < docs/release/2026-12-29/PREPROD_FINAL_PORTAL3_06/PREPROD_PREFLIGHT_READ_ONLY.sql`. **No uses `plesk db` sin selección explícita de esquema:** puede abrir `psa`. El wrapper consulta `DATABASE()` y compara el resultado con `--schema` antes de cualquier migración. La opción `preprod` solo admite el nombre confirmado arriba; producción exige un nombre explícito que no tenga sufijo `_preprod`.

No se ejecutó este paquete contra Plesk, preproducción ni producción durante su preparación.

## Límites

- El preflight no sustituye una copia de seguridad institucional ni confirma permisos del operador.
- MariaDB desechable valida el comportamiento de DDL y triggers; no prueba metadatos reales de Plesk.
- Un DDL que se detenga después de `MODIFY fecha_nacimiento DATE NULL` pero antes de agregar `portal_access_profile` no deja una marca inequívoca de esa primera sentencia, porque el cambio de nullable puede coincidir con un esquema previo. Reejecutar esa operación es idempotente; cualquier columna `portal_access_profile`, tabla o trigger parcial sí se bloquea y requiere revisión.
- Si una sentencia DDL falla, no hay rollback global de MariaDB. El wrapper se detiene; sigue `PARTIAL_RECOVERY.md` y no reintentes a ciegas.
- No se crean empleados, cuentas, vínculos, grants, autorizaciones ni marcaciones. La columna opcional asigna `STANDARD` por default a las cuentas preexistentes; no hace backfill de identidades, permisos o autorizaciones.
