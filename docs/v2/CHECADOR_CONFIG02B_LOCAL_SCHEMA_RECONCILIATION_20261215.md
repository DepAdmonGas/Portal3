# CHECADOR-CONFIG-02B — Reconciliación de esquema local

**Fecha:** 15 de diciembre de 2026
**Estado:** ensayo aislado aprobado; instalación local e institucional no ejecutada.

## 1. Alcance y línea base

Se compararon metadatos de `bd_admongas` con los DDL del checkout Portal3 y del checkout API. Las consultas a la base local se ejecutaron en `START TRANSACTION READ ONLY`; no se leyeron valores de personas, salarios, marcaciones, razones de incidencias ni detalles de grants. El volcado estructural temporal del ensayo contiene DDL, ocho cuerpos de triggers y cero filas; se eliminó al finalizar.

| Repositorio | Rama / HEAD observado | Estado relevante |
|---|---|---|
| Portal3 `/home/silvinol/Proyectos/Portal3` | `work`, `eabe2a7930e65511c1eb4b53cf530cf6009885b7` = `origin/work` | Worktree ya tenía cambios locales. Se preservaron. Las migraciones PER02B y el runner de configuración local están sin seguimiento; no están en ese HEAD publicado. |
| API `/home/silvinol/Proyectos/portal-api-v.1.0.1` | `work`, `4a21f8dedeae36d62bf858899f349f535ff6d4bb` = `origin/work` | Worktree ya tenía dos archivos modificados y una migración M06 sin seguimiento. No se modificó el API. |

La tabla de migraciones del proyecto no se pudo usar como evidencia de ejecución. Por ello, `ALREADY_APPLIED` abajo significa que las postcondiciones del DDL se observan en `information_schema`; no certifica quién/cuándo ejecutó el archivo. Antes de aplicar cualquier DDL a otra instancia se debe comparar el esquema entero del destino.

## 2. Inventario local observado

Instancia obtenida a través de la configuración existente de Portal3, sin revelar credenciales: `bd_admongas`, MariaDB `11.8.8-MariaDB`, servidor `fedora`, socket `/var/lib/mysql/mysql.sock`. La conexión fue `dev@localhost`. La sesión fue de lectura. `@@read_only` vale `0`, por lo que la protección de esta inspección fue la transacción `READ ONLY`, no una configuración global del servidor.

La cuenta de conexión tiene privilegios globales amplios (`ALL PRIVILEGES ON *.*` y `WITH GRANT OPTION`) además de privilegios sobre la base. No se cambiaron. No usar esa cuenta para ejecutar migraciones; preparar y verificar una cuenta de migración dedicada, con el mínimo privilegio temporal requerido y sin `GRANT OPTION`.

### Objetos y conteos agregados

| Área | Resultado local |
|---|---|
| Incidencias | Existen maestro, revisiones, aplicaciones, ajustes administrativos y evaluaciones. `op_rh_v2_incidencias_revisiones` tiene 4 filas y `op_rh_v2_evaluaciones_administrativas`, 0. |
| Procedencia administrativa | Existen las tablas de relación de evaluaciones con incidencias y ajustes, y las columnas de revisión de `op_rh_v2_ajustes_administrativos` esperadas por la migración de procedencia. |
| Políticas M11 | `op_rh_v2_attendance_policy_versions` existe con 17 filas. No tiene `possible_absence_threshold_minutes` ni `incidence_authorization_rules_json`. |
| Auditoría M11 | `op_rh_v2_m11_configuration_audit` existe, InnoDB. Los conteos agregados de las seis capacidades de configuración sembradas por la migración M11 coinciden con sus entradas por tipo de principal. No se consultaron identidades. No volver a ejecutar esa migración. |
| Auditoría de cambios de grants | Portal3 `ChecadorPermissionGrantAdminService` requiere `permission_change_json`. La columna local existe como `LONGTEXT NULL` con `CHECK(JSON_VALID(...))`, pero no pertenece al DDL base versionado de auditoría M11. Hay una propuesta existente, no una migración ejecutable: `docs/v2/CHECADOR_V2_PERMISSION_CHANGE_AUDIT_ADD_COLUMN_PROPOSAL.sql`, SHA-256 `1aff47d5547c3789e9eb99c0e5ed8332dfa5ef8a999b1b976084e4900a8ad68a`. |
| Grants | `op_rh_v2_permission_grants` existe con 23 filas. `valid_from_utc` y `valid_until_utc` existen como `DATETIME(6) NULL`. 22 filas tienen ambos valores `NULL`, ninguna tiene solo uno, y una tiene ambos con valor. No se modificó ninguna fila. |
| Revisiones M06/M11 | Faltan `id_politica_m11`, `id_m06_responsibility_version`, `modalidad_autorizacion_m06` e `id_m06_authorization_evidence`. |
| Solicitudes de acceso temporal | La tabla base existe. Faltan `punch_binding_state`, `linked_punch_event_uuid`, `request_origin`, `pin_lookup_key_id` y `pin_lookup_hmac`. |
| Tablas de accesos temporales | Faltan `op_rh_v2_temporary_access_biometric_alerts`, `..._pin_attempts`, `..._pin_device_limit` y `..._device_rate_events`. |
| Periodicidad PER02B | `op_rh_checador_periodicidad_version` existe, InnoDB, 0 filas. No crear una versión inicial ficticia. |
| Confirmación ROL05 | `op_rh_v2_turnos_confirmaciones_periodo` existe, InnoDB, 0 filas. |
| Responsabilidades M06 | No existen las ocho tablas de persistencia M06. No hay versiones/responsables locales registrados por ese esquema. |
| Tipos de claves institucionales | `tb_usuarios.id`, `op_rh_localidades.id` y `op_rh_puestos.id` son `INT(11)` signed. Las migraciones ensayadas de M06/ROL05 usan referencias `INT` signed compatibles; los IDs propios de historial usan `BIGINT UNSIGNED`. |
| Motor/collation | Los objetos Checador examinados y los padres de FK usados por el ensayo son InnoDB. Las tablas nuevas definen `utf8mb4_unicode_ci`; las tablas base conservan collations institucionales existentes (incluidas `utf8mb3` y `latin1` en catálogos). |

### Metadatos exactos de las tablas de configuración existentes

El snapshot reproducible incluye estas 21 tablas y todos sus padres de FK: `op_rh_checador_periodicidad_version`, `op_rh_localidades`, `op_rh_personal`, `op_rh_personal_localidad_version`, `op_rh_puestos`, `op_rh_v2_attendance_policy_versions`, `op_rh_v2_calculos_jornada`, `op_rh_v2_evaluaciones_administrativas`, `op_rh_v2_incidencias_maestro`, `op_rh_v2_incidencias_revisiones`, `op_rh_v2_jornadas_programadas`, `op_rh_v2_level2_window_evaluations`, `op_rh_v2_pareos_jornada`, `op_rh_v2_permission_grants`, `op_rh_v2_solicitudes_acceso_temporal`, `op_rh_v2_turnos_asignaciones`, `op_rh_v2_turnos_confirmaciones_periodo`, `op_rh_v2_turnos_plantillas`, `op_rh_v2_worker_workplace_coverage_versions`, `tb_estaciones`, `tb_usuarios`. Las 21 son InnoDB; `tb_estaciones`/`tb_usuarios` usan `latin1_swedish_ci`, `op_rh_localidades`/`op_rh_puestos`/`op_rh_personal` usan `utf8mb3_spanish_ci`, las demás `utf8mb4_unicode_ci`.

- `op_rh_checador_periodicidad_version`: 11 columnas: `id BIGINT UNSIGNED PK AUTO_INCREMENT`; `localidad_id INT(11) NOT NULL`; `revision_no INT UNSIGNED NOT NULL`; `periodicidad ENUM('SEMANAL','QUINCENAL') NOT NULL`; `vigencia_desde DATE NOT NULL`; `supersedes_id BIGINT UNSIGNED NULL`; `responsable_usuario_id INT(11) NOT NULL`; `registrada_en_utc DATETIME(6) NOT NULL`; `motivo VARCHAR(500) NOT NULL`; `idempotency_key_sha256 CHAR(64) NOT NULL`; `payload_fingerprint CHAR(64) NOT NULL`. Tiene 3 FKs, 3 CHECK, 5 índices únicos más PK y 3 triggers `trg_checador_periodicidad_{validate_insert,no_update,no_delete}`.
- `op_rh_v2_turnos_confirmaciones_periodo`: 15 columnas según el DDL local: `id BIGINT UNSIGNED PK AUTO_INCREMENT`; `localidad_id INT(11)`; `periodicidad ENUM`; `periodo_anio`/`periodo_numero SMALLINT UNSIGNED`; `fecha_inicio`/`fecha_fin DATE`; `revision_no INT UNSIGNED`; `confirmacion_anterior_id BIGINT UNSIGNED NULL`; `responsable_usuario_id INT(11)`; `confirmada_en_utc DATETIME(6)`; `snapshot_json LONGTEXT`; `snapshot_sha256`, `idempotency_key_sha256`, `payload_fingerprint CHAR(64)`. Tiene 3 FKs, 5 CHECK, 4 índices únicos además de PK y 3 triggers `trg_rol05_{validate_confirmation,no_update,no_delete}`.
- `op_rh_v2_permission_grants`: `id BIGINT UNSIGNED PK`; `permission_key VARCHAR(80)`; `principal_type ENUM('POSITION','USER','SERVICE')`; `principal_id INT UNSIGNED`; `granted TINYINT(1) DEFAULT 1`; `valid_from_utc`, `valid_until_utc DATETIME(6) NULL`; `active TINYINT(1) DEFAULT 1`; `reason VARCHAR(255)`; `source_task VARCHAR(96)`; `updated_by_user_id INT UNSIGNED NULL`; `created_at_utc DATETIME DEFAULT CURRENT_TIMESTAMP`; `updated_at_utc DATETIME ON UPDATE CURRENT_TIMESTAMP`. Tiene índice único `(permission_key,principal_type,principal_id)`, índice `(permission_key,active,granted)`, dos CHECK más el CHECK de vigencia SERVICE.
- `op_rh_v2_m11_configuration_audit`: columnas base versionadas: `id BIGINT UNSIGNED PK`; `actor_portal_user_id INT UNSIGNED`; `permission_key VARCHAR(80)`; `workplace_id INT UNSIGNED NULL`; `entity_type VARCHAR(32)`; `entity_id BIGINT UNSIGNED NULL`; `action VARCHAR(32)`; `created_at_utc DATETIME DEFAULT CURRENT_TIMESTAMP`. En el esquema local se añade `permission_change_json LONGTEXT NULL` con `JSON_VALID` CHECK. La tabla tiene tres índices de auditoría además de PK.

La inspección de DDL completa —incluyendo defaults, collation, índices, FKs, CHECK y triggers— se puede regenerar sin filas ni secretos con el runner citado en la sección 4; el runner lo elimina al finalizar por protección del esquema local.

Las columnas de vigencia de grants están presentes en esta instancia, pero **no existe un archivo de migración de API ni Portal3 que las cree**: las búsquedas en ambas carpetas de migraciones no encontraron `valid_from_utc` ni `valid_until_utc`; las pruebas locales las crean como fixture. La presencia local no demuestra origen ni disponibilidad en otra base. Ésta es una brecha que requiere migración versionada y aprobada antes de considerar completa la homologación.

## 3. Manifiesto y secuencia de migraciones

Los estados se basan en postcondiciones actuales. `ALREADY_APPLIED` no equivale a autorización para volver a ejecutar DDL. Los SHA son del archivo exacto disponible en los worktrees indicados. El registro de migraciones no estuvo disponible como evidencia; clasificar por postcondición no prueba quién/cuándo ejecutó un archivo.

| Orden / estado | Archivo y repositorio | SHA-256 | Finalidad y dependencia | Riesgo / precondición |
|---|---|---|---|---|
| Base · ALREADY_APPLIED | API `migraciones/v2/2026_10_01_000001_create_v2_temporary_access_tables.sql` | `60b27aa23bded1f128e63bca261ba9ea9ad55c8e379e5af62b048a156b4b756b` | Tablas base de solicitudes temporales; padre de adiciones 11/30. | Objeto base existe. No repetir. |
| Base · ALREADY_APPLIED | API `migraciones/v2/2026_10_07_000003_create_v2_administrative_incidences_tables.sql` | `fcac402726af80854eaf99fcb0c4b074712738d652942e78ca5c6444bd819f03` | Maestro, revisiones, aplicaciones, ajustes y evaluación administrativa. | Tablas base existen y se observan cuatro revisiones. No repetir. |
| Base · ALREADY_APPLIED | API `migraciones/v2/2026_10_07_000004_create_v2_administrative_provenance_tables.sql` | `24914f38612e94ce012f5d1ea8360685ca9dd3a9c51122e80e5160582ade1eea` | Procedencia/versionado de ajustes y enlaces a evaluaciones. | Postcondiciones presentes. No repetir. |
| Base · ALREADY_APPLIED | API `migraciones/v2/2026_11_02_000001_create_v2_shift_scheduling_permission_grants.sql` | `51c87b0c807a3248fd94099b3d271b2569996cf78f6101258ebcc13b361a708e` | Tabla de grants y `INSERT IGNORE` de capacidades base. | Tabla presente. No repetir ni modificar grant 25 o grants históricos. |
| Base · ALREADY_APPLIED | API `migraciones/v2/2026_11_03_000001_create_attendance_policy_versions.sql` | `20b190d8a0817ae7593d637e2acb44779ae7bc43c58a2d78ba289952b7a63786` | Versiones de política M11; padre de adiciones posteriores. | Tabla con 17 filas presente. No repetir. |
| Base · ALREADY_APPLIED | API `migraciones/v2/2026_11_03_000004_m11_complete_configuration.sql` | `aa372e1eb8d37ce5d06bb421f6828e54a7b5c5c198cf7ba37ed9981936887d50` | Auditoría M11 y grants iniciales de configuración. | Auditoría y conteos agregados de capacidades presentes. Incluye escrituras de grants: **no ejecutar de nuevo**. |
| Extension · PROPOSAL_ONLY / local postcondition present | Portal3 `docs/v2/CHECADOR_V2_PERMISSION_CHANGE_AUDIT_ADD_COLUMN_PROPOSAL.sql` | `1aff47d5547c3789e9eb99c0e5ed8332dfa5ef8a999b1b976084e4900a8ad68a` | Añade `permission_change_json` a auditoría M11, requerido por el administrador de grants; usa `JSON NULL` y postflight de sólo lectura. | No es migración versionada y la propuesta prohíbe ejecutarla sin aprobación separada. La columna/check ya existen en esta base. Ensayo aislado añadido en esta intervención. |
| 1 · PENDING | API `migraciones/v2/2026_11_30_000001_add_v2_temporary_access_punch_binding.sql` | `e48f548321013d5817b0f1b455570bfd42708bca33e41c15422b6c7a56549181` | Añade estado de vinculación de marcación y UUID a solicitudes temporales. | Base existe y faltan ambas columnas. Validar que estén ausentes como par. |
| 2 · PENDING | API `migraciones/v2/2026_11_30_000002_temporary_access_dual_origin_v11.sql` | `d5cd56b127e021a6a2c7067ef0f3f1d1b60e79e76cde1e1f5becb6e12ddb2e26` | Añade origen/datos HMAC y crea alertas biométricas, intentos PIN, límites por dispositivo y eventos de rate. | Después de 1. Agrega defaults legacy conservadores (`LEGACY_V1`, `LEGACY_REVIEW`, referencias PIN `NULL`). Cuatro tablas ausentes. |
| 3 · PENDING | API `migraciones/v2/2026_12_03_000001_add_m11_temporal_attendance_status.sql` | `4553451e50873d35a483d9ec6d5857a614c490c35653a6613788e2823c63f4b7` | Añade umbral de posible falta a política y estado/umbral temporal a evaluación. | Tablas base existen y cuatro columnas faltan; no crear políticas/resultados. |
| 4 · PENDING | API `migraciones/v2/2026_12_07_000001_add_incidence_authorization_policy_provenance.sql` | `4d0878cce700deacb68f112a477b0d7adbabde0af638da39797a9edcdee406a3` | Añade reglas de autorización a política M11 e `id_politica_m11` a revisión. | Después de base y antes de M06. No completar referencias históricas con una política inventada. |
| 5 · CANDIDATE_UNPUBLISHED | API `migraciones/v2/2026_12_11_000001_create_m06_station_responsibility_persistence.sql` | `b2c5af4fdc2d030355ce51270febe3ea8d6348b7d44e27a6ab7d89472052631a` | Crea ocho tablas de responsabilidad/evidencia M06 y añade tres columnas de procedencia a revisión. | Archivo sin seguimiento en worktree API; no está en `HEAD`/`origin/work`. No tratarlo como fuente oficial publicada. Revisión/publicación coordinada antes de ejecutar fuera del ensayo. El DDL no crea activaciones. |
| PER02B · ALREADY_APPLIED / fuente local no publicada | Portal3 `database/migrations/2026_12_09_000001_create_op_rh_checador_periodicidad_version.sql` | `44224af6cff897b1c981f8d950d52a138d7d29a209938037520da4e803e5473e` | Historial versionado de periodicidad por localidad. | Tabla existe vacía, con tres triggers; archivo sin seguimiento/no está en `origin/work`. No insertar periodicidades iniciales. |
| ROL05 · ALREADY_APPLIED / fuente local no publicada | Portal3 `database/migrations/2026_12_10_000001_create_op_rh_v2_turnos_confirmaciones_periodo.sql` | `123e737b0a47d85b2b182b30dc2ffae1eb6447a1977049dd8d8d6c3b323bcc32` | Confirmaciones inmutables de revisión de periodos/ROL07. | Tabla vacía, con FKs, checks y triggers; archivo sin seguimiento/no está en `origin/work`. No crear confirmaciones sintéticas. |
| Vigencias grants · UNVERIFIED / falta fuente | No se encontró migración en `database/migrations` de Portal3 ni `migraciones/v2` de API. | N/A | Debe declarar `valid_from_utc DATETIME(6) NULL` y `valid_until_utc DATETIME(6) NULL`. | Brecha de procedencia. Propuesta mínima no aprobada: agregar ambas columnas nullable en una migración versionada y no actualizar filas existentes. |

La extensión de auditoría es prerrequisito separado después de la tabla M11 base y antes de que el administrador de grants escriba auditorías. Sólo usar la propuesta existente tras aprobación y si la columna falta; no alterarla en esta instancia donde ya está presente. La secuencia 1–5 se ensayó sobre snapshot estructural local. En instalación aprobada se omiten objetos ya satisfechos, se detiene cualquier estado parcial y se conserva el orden. No ejecutar los archivos PER02B/ROL05/M06 desde estos worktrees como si fueran versiones publicadas.

### Propuesta mínima de DDL para vigencias (no creada ni ejecutada)

```sql
ALTER TABLE op_rh_v2_permission_grants
  ADD COLUMN valid_from_utc DATETIME(6) NULL,
  ADD COLUMN valid_until_utc DATETIME(6) NULL;
```

La migración aprobada debe comprobar que ambas columnas falten. Si sólo una existe, detenerse y reconciliar manualmente. Columnas nullable preservan los grants históricos como `NULL`; no rellenan fechas ni modifican autorizaciones. No ejecutar este SQL desde el informe.

## 4. Ensayo aislado y preservación de datos

Comando reproducible:

```bash
cd /home/silvinol/Proyectos/Portal3
bash tests/run_checador_config02b_schema_reconciliation.sh
```

El runner inicia MariaDB `10.11.19` y `11.8.8` desechables, publica cada puerto sólo en `127.0.0.1`, extrae DDL de las tablas Checador y padres FK mediante transacción de sólo lectura, no copia filas/secretos, usa filas sintéticas exclusivamente en los contenedores y elimina contenedores/archivo temporal al terminar.

| Prueba | MariaDB 10.11.19 | MariaDB 11.8.8 |
|---|---:|---:|
| Importar snapshot: 21 tablas relevantes, 8 triggers preexistentes, 0 filas | PASS | PASS |
| Aplicar secuencia pending 11/30–12/11 sobre esquema realista vacío | PASS | PASS |
| M06: 8 tablas; 3 columnas de procedencia M06; FKs/constraints/triggers | PASS | PASS |
| M11/acceso temporal: columnas, 4 tablas y defaults legacy conservadores | PASS | PASS |
| Propuesta de columna de auditoría M11 sobre tabla base vacía y repetición | PASS | PASS |
| Hash de filas sintéticas grant/política/revisión/solicitud antes/después | PASS | PASS |
| Activaciones/periodicidad/confirmaciones creadas por DDL | Ninguna | Ninguna |

También pasó `tests/run_checador_auth02b_isolated_mariadb.sh`: 41 PASS / 0 FAIL en MariaDB 10.11.19; incluye FKs signed, triggers, conservación de revisiones con procedencia `NULL`, idempotencia y concurrencia. `tests/run_checador_auth03_f_g_isolated_mariadb.sh AUTH_GRANTS` pasó con MariaDB 10.11.19 y PHP 8.3.37 (`mysqli`, `pdo_mysql`, `pcntl`): grants 37 PASS / 0 FAIL; FIX01 14 PASS; regresión de administrador 34 PASS. Todo usa fixtures, no datos institucionales.

Las fechas antiguas fijas de fixtures PER02B se cambiaron por fechas futuras calculadas; no se modificó la lógica del servicio. `checador_payroll_period_configuration_regression.php`: 19 casos; servicio: 31; bloques: 32. `run_checador_per02b_migration_isolated_mariadb.sh`: PASS en MariaDB 11.8.8, incluyendo cadena de versiones, inmutabilidad, rechazo de revisiones/antecedentes incorrectos, concurrencia y rollback. Ese runner usó PHP CLI 8.5.13 y no se cuenta como certificación PHP 8.3.37.

**Restauración aislada:** se importó y verificó snapshot DDL sin datos en ambos MariaDB desechables; PASS. No se creó/restauró un respaldo íntegro con datos en esta intervención. Los comandos del apartado 5 son un procedimiento para antes de DDL real.

## 5. Respaldo y recuperación — comandos para el propietario

Usar archivo de cliente MariaDB protegido (`0600`); no poner contraseñas en comandos, historial o logs. Estos pasos no se ejecutaron.

```bash
set -euo pipefail
DB_CNF="${DB_CNF:?Define DB_CNF al archivo de cliente protegido}"
test -r "$DB_CNF"
mariadb --defaults-extra-file="$DB_CNF" --database=bd_admongas --batch --raw \
  -e 'SELECT DATABASE(), VERSION(), @@hostname, @@port, @@socket, @@read_only;'
mariadb --defaults-extra-file="$DB_CNF" --batch --raw -e \
  "SELECT ENGINE, COUNT(*) FROM information_schema.TABLES
   WHERE TABLE_SCHEMA='bd_admongas' AND TABLE_TYPE='BASE TABLE'
   GROUP BY ENGINE ORDER BY ENGINE;"

BACKUP_DIR="${BACKUP_DIR:-$HOME/secure-db-backups}"
install -d -m 700 "$BACKUP_DIR"
BACKUP="$BACKUP_DIR/bd_admongas-$(date +%Y%m%d-%H%M%S).sql"
# Use only if every base table is InnoDB:
mariadb-dump --defaults-extra-file="$DB_CNF" --single-transaction --quick \
  --routines --events --triggers --hex-blob --databases bd_admongas > "$BACKUP"
chmod 600 "$BACKUP"
test -s "$BACKUP"
sha256sum "$BACKUP" | tee "$BACKUP.sha256"
chmod 600 "$BACKUP.sha256"
sha256sum -c "$BACKUP.sha256"
```

Si hay cualquier motor no transaccional, no usar `--single-transaction`: coordinar ventana sin escrituras y usar `--lock-all-tables --quick` en su lugar. No combinar esas opciones.

Restaurar sólo en un datadir/socket desechable bajo `/tmp`, sin red; nunca usar `bd_admongas` como destino:

```bash
set -euo pipefail
BACKUP="${BACKUP:?Define el archivo respaldado}"
RESTORE_ROOT="$(mktemp -d /tmp/bd-admongas-restore-XXXXXXXX)"
chmod 700 "$RESTORE_ROOT"
install -d -m 700 "$RESTORE_ROOT/data" "$RESTORE_ROOT/tmp"
mariadb-install-db --no-defaults --datadir="$RESTORE_ROOT/data" \
  --auth-root-authentication-method=normal --skip-test-db --user="$(id -u)"
mariadbd --no-defaults --user="$(id -u)" --datadir="$RESTORE_ROOT/data" \
  --tmpdir="$RESTORE_ROOT/tmp" --socket="$RESTORE_ROOT/mysql.sock" \
  --pid-file="$RESTORE_ROOT/mysql.pid" --skip-networking --port=0 \
  --log-error="$RESTORE_ROOT/mysql.log" &
SERVER_PID=$!
trap 'mariadb-admin --no-defaults --protocol=SOCKET -uroot --socket="$RESTORE_ROOT/mysql.sock" shutdown >/dev/null 2>&1 || true; wait "$SERVER_PID" 2>/dev/null || true; rm -rf -- "$RESTORE_ROOT"' EXIT
for _ in $(seq 1 100); do
  mariadb-admin --no-defaults --protocol=SOCKET -uroot --socket="$RESTORE_ROOT/mysql.sock" ping >/dev/null 2>&1 && break
  sleep 0.2
done
test -S "$RESTORE_ROOT/mysql.sock"
mariadb --no-defaults --protocol=SOCKET -uroot --socket="$RESTORE_ROOT/mysql.sock" < "$BACKUP"
mariadb-check --no-defaults --protocol=SOCKET -uroot --socket="$RESTORE_ROOT/mysql.sock" --databases bd_admongas
```

Antes de respaldar, guardar localmente y con permisos protegidos el inventario de tabla/columnas/índices/FKs/triggers y conteos exactos por tabla. Repetir en la restauración aislada y comparar con `diff -u`; no imprimir filas ni contenido personal. Verificar también checksum y `mariadb-check`. La restauración de ensayo debe terminar con el `trap`, que elimina sólo el directorio bajo `/tmp`.

Este bloque produce un conteo exacto por tabla sin seleccionar filas. Ejecútelo una vez con el cliente local y otra con el cliente de socket desechable; compare los dos archivos antes de salir del `trap`:

```bash
count_tables() {
  local schema="$1" out="$2"; shift 2
  local names="${out}.tables" table count
  mariadb "$@" --batch --skip-column-names -e \
    "SELECT TABLE_NAME FROM information_schema.TABLES
     WHERE TABLE_SCHEMA='${schema}' AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME" > "$names"
  : > "$out"
  while IFS= read -r table; do
    [[ "$table" =~ ^[A-Za-z0-9_]+$ ]] || return 2
    count="$(mariadb "$@" --database="$schema" --batch --skip-column-names \
      -e "SELECT COUNT(*) FROM \`$table\`")"
    printf '%s\t%s\n' "$table" "$count" >> "$out"
  done < "$names"
  rm -f -- "$names"
  chmod 600 "$out"
}
count_tables bd_admongas "$BACKUP_DIR/source-counts.tsv" --defaults-extra-file="$DB_CNF"
count_tables bd_admongas "$RESTORE_ROOT/restored-counts.tsv" \
  --no-defaults --protocol=SOCKET -uroot --socket="$RESTORE_ROOT/mysql.sock"
diff -u "$BACKUP_DIR/source-counts.tsv" "$RESTORE_ROOT/restored-counts.tsv"

mariadb-dump --defaults-extra-file="$DB_CNF" --no-data --skip-dump-date \
  --routines --events --triggers --databases bd_admongas > "$BACKUP_DIR/source-ddl.sql"
mariadb-dump --no-defaults --protocol=SOCKET -uroot --socket="$RESTORE_ROOT/mysql.sock" \
  --no-data --skip-dump-date --routines --events --triggers --databases bd_admongas \
  > "$RESTORE_ROOT/restored-ddl.sql"
diff -u "$BACKUP_DIR/source-ddl.sql" "$RESTORE_ROOT/restored-ddl.sql"
```

El diff del volcado `--no-data` compara tablas, columnas, defaults, índices, FKs, checks, triggers, rutinas y eventos. No imprimir contenido de aplicación.

## 6. Preflight y aplicación futura

1. Confirmar identidad del destino y versión con los `SELECT` del apartado 7.
2. Verificar que padres/FKs, motores, signedness y precisión coincidan; cada migración debe estar completamente ausente o completa. Ante estado parcial, detenerse.
3. Tener respaldo verificado y restauración completa en entorno desechable.
4. Versionar/aprobar migración de vigencias; revisar/publicar M06; publicar fuentes PER02B/ROL05 antes de instalación fuera del checkout.
5. Usar cuenta aprobada de migración, temporal y de mínimo privilegio; no usar `dev@localhost` ni cuenta con `GRANT OPTION`.
6. Aplicar sólo migraciones `PENDING`, una por una, en orden; detenerse ante error. DDL MariaDB puede hacer commit implícito: `ROLLBACK` no recupera la secuencia.
7. No insertar periodicidades, responsables, confirmaciones, políticas ni grants para completar el esquema.

Orden pendiente probado: 11/30/000001 → 11/30/000002 → 12/03/000001 → 12/07/000001 → M06 sólo después de aprobación/publicación. La migración faltante de vigencias debe aprobarse antes de declarar completa la homologación. No volver a ejecutar migraciones base ya satisfechas, especialmente las que contienen `INSERT IGNORE` para grants.

## 7. SQL posterior de sólo lectura

```sql
SELECT VERSION() AS version, DATABASE() AS schema_name, @@hostname AS host,
       @@port AS port, @@socket AS socket, @@read_only AS read_only;

SELECT TABLE_NAME, ENGINE, TABLE_COLLATION
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN (
    'op_rh_v2_m06_responsibility_versions','op_rh_v2_m06_responsibility_workplace_control',
    'op_rh_v2_m06_responsibility_rules','op_rh_v2_m06_responsibility_rule_positions',
    'op_rh_v2_m06_responsibility_rule_users','op_rh_v2_m06_responsibility_publication_evidence',
    'op_rh_v2_m06_authorization_evidence','op_rh_v2_m06_authorization_evidence_revisions',
    'op_rh_v2_temporary_access_biometric_alerts','op_rh_v2_temporary_access_pin_attempts',
    'op_rh_v2_temporary_access_pin_device_limit','op_rh_v2_temporary_access_device_rate_events',
    'op_rh_checador_periodicidad_version','op_rh_v2_turnos_confirmaciones_periodo'
  ) ORDER BY TABLE_NAME;

SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, DATETIME_PRECISION
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND ((TABLE_NAME='op_rh_v2_permission_grants' AND COLUMN_NAME IN ('valid_from_utc','valid_until_utc'))
    OR (TABLE_NAME='op_rh_v2_attendance_policy_versions' AND COLUMN_NAME IN ('possible_absence_threshold_minutes','incidence_authorization_rules_json'))
    OR (TABLE_NAME='op_rh_v2_evaluaciones_administrativas' AND COLUMN_NAME IN ('estado_entrada_temporal','umbral_posible_falta_segundos'))
    OR (TABLE_NAME='op_rh_v2_incidencias_revisiones' AND COLUMN_NAME IN ('id_politica_m11','id_m06_responsibility_version','modalidad_autorizacion_m06','id_m06_authorization_evidence'))
    OR (TABLE_NAME='op_rh_v2_solicitudes_acceso_temporal' AND COLUMN_NAME IN ('punch_binding_state','linked_punch_event_uuid','request_origin','pin_lookup_key_id','pin_lookup_hmac')))
ORDER BY TABLE_NAME, ORDINAL_POSITION;

SELECT COUNT(*) AS m06_responsibility_versions FROM op_rh_v2_m06_responsibility_versions;
SELECT COUNT(*) AS periodicity_versions FROM op_rh_checador_periodicidad_version;
SELECT COUNT(*) AS period_confirmations FROM op_rh_v2_turnos_confirmaciones_periodo;
SELECT SUM(valid_from_utc IS NULL AND valid_until_utc IS NULL) AS both_null,
       SUM((valid_from_utc IS NULL) <> (valid_until_utc IS NULL)) AS partial_null
FROM op_rh_v2_permission_grants;

SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE, ACTION_TIMING, EVENT_MANIPULATION
FROM information_schema.TRIGGERS
WHERE TRIGGER_SCHEMA=DATABASE()
  AND (TRIGGER_NAME LIKE 'trg_m06_%' OR TRIGGER_NAME LIKE 'trg_rol05_%'
       OR EVENT_OBJECT_TABLE='op_rh_checador_periodicidad_version')
ORDER BY EVENT_OBJECT_TABLE, TRIGGER_NAME;
```

Esperado al instalar sólo estructura: ocho tablas M06 con cero versiones; PER02B/ROL05 continúan vacías; precisión de vigencias `6`; columnas M11/M06/acceso temporal enumeradas; triggers según DDL. La distribución local actual de vigencias es 22 pares `NULL`, 0 parciales y 1 par completo; comparar y conservar, no normalizarla.

## 8. Bootstrap y bloqueos

El DDL no concede permisos, no designa administradores ni activa localidades. El administrador debe estar activo, tener ya autorización efectiva para administrar grants y alcance suficiente sobre el principal/localidad. Operaciones AUTH usan vigencia UTC explícita con fin exclusivo, motivo, auditoría transaccional y precedencia de denegaciones, además de impedir autoescalación directa/indirecta. No puede otorgarse su propia capacidad ni ampliar su alcance con un bootstrap. Si no hay administrador autorizado, el propietario debe aprobar por separado cómo designar al primero; no resolverlo con SQL manual ni permisos implícitos de migración.

Responsabilidades M06 se publican sólo por el flujo administrativo después de aprobar política, alcance y usuarios. Las 17 políticas M11 y las cuatro revisiones históricas permanecen intactas; no completar valores `NULL` con supuestos.

### Bloqueos restantes

- Migración versionada aún no disponible para las columnas de vigencia de grants.
- `permission_change_json` de auditoría AUTH tiene propuesta-only, no migración versionada; su DDL se probó aislado, pero requiere aprobación para instalarlo donde falte.
- Migración M06 API es un archivo sin seguimiento en el worktree local, no publicado.
- Migraciones PER02B/ROL05 de Portal3 también están sin seguimiento respecto al HEAD observado.
- Cuenta local `dev@localhost` tiene privilegios globales y `GRANT OPTION`; no usarla para migraciones.
- No se inspeccionó ni modificó Plesk.
- No se tomó ni restauró un respaldo íntegro de datos; debe hacerse antes del DDL real.
- M06 tiene cero versiones; no se activó localidad, responsabilidad ni grant en el ensayo.

**READY_FOR_OWNER_LOCAL_MIGRATION_APPROVAL: NO** hasta versionar/aprobar vigencias, revisar/publicar M06/PER02B/ROL05 y completar backup/restauración aislada de respaldo íntegro del destino.
**READY_FOR_INSTITUTIONAL_ACTIVATION: NO.** Homologar el esquema no autoriza grants, responsables, políticas ni activaciones.

## 9. Archivos de esta intervención

- Creado: `tests/run_checador_config02b_schema_reconciliation.sh` — exporta sólo DDL de tablas relevantes bajo lectura y prueba migraciones en MariaDB desechables.
- Creado: este informe.
- Modificado: `tests/run_checador_per02b_migration_isolated_mariadb.sh` y `tests/checador_payroll_period_configuration_regression.php` — fixtures con fechas pasadas sustituidos por fechas futuras calculadas; lógica del servicio sin cambios.

No se modificaron servicios productivos, migraciones, API, `.env`, autorizaciones, grants ni datos. No hubo staging, commit, push o despliegue.
