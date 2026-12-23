#!/usr/bin/env bash
set -Eeuo pipefail
CASE="${1:-}"
if [[ "$CASE" != F && "$CASE" != G && "$CASE" != AUTH_GRANTS ]]; then echo "Usage: $0 F|G|AUTH_GRANTS" >&2; exit 2; fi
API="${AUTH03_API_ROOT:-/home/silvinol/Proyectos/portal-api-v.1.0.1}"
PORTAL="${AUTH03_PORTAL_ROOT:-/home/silvinol/Proyectos/Portal3}"
PHP_IMAGE="${AUTH03_PHP_IMAGE:-localhost/portal3-auth03-php83-test:20261214}"
if [[ "$CASE" == F ]]; then PHP_CERT="$PORTAL/tests/checador_auth03_f01_f16_f_e2e.php"; SKIP_AUTH=1; STOP_AFTER_LEGACY=1
elif [[ "$CASE" == G ]]; then PHP_CERT="$PORTAL/tests/checador_auth03_g_activated_e2e.php"; SKIP_AUTH=0; STOP_AFTER_LEGACY=0
elif [[ "$CASE" == AUTH_GRANTS ]]; then PHP_CERT="$PORTAL/tests/checador_config02a_grant_security_mariadb_e2e.php"; SKIP_AUTH=1; STOP_AFTER_LEGACY=1
else echo "Usage: $0 F|G|AUTH_GRANTS" >&2; exit 2
fi
WORKER_FIXTURE="$PORTAL/tests/fixtures/checador_auth03_concurrency_worker.php"
cd "$API"
TROOT="$(mktemp -d /tmp/checador-batch-validation-XXXXXXXX)"
chmod 700 "$TROOT"; mkdir -m 700 "$TROOT/data" "$TROOT/tmp"
NAME="checador-auth03-e2e-$(printf '%x' "$RANDOM")-$$"
UID_NOW="$(id -u)"; GID_NOW="$(id -g)"; SERVER_PID=''
cleanup() {
  local result=$?
  podman rm -f "$NAME" >/dev/null 2>&1 || true
  if [[ -S "$TROOT/mysql.sock" ]]; then mariadb-admin --no-defaults --skip-ssl --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" shutdown >/dev/null 2>&1 || true; fi
  if (( result != 0 )); then [[ ! -f "$TROOT/install.log" ]] || tail -80 "$TROOT/install.log"; [[ ! -f "$TROOT/mariadb.log" ]] || tail -80 "$TROOT/mariadb.log"; fi
  if [[ -d "$TROOT" && "$(realpath "$TROOT")" == "$TROOT" && "$(stat -c %u "$TROOT")" == "$UID_NOW" && "$TROOT" =~ ^/tmp/checador-batch-validation-[A-Za-z0-9]+$ ]]; then rm -rf -- "$TROOT"; echo ISOLATED_ENVIRONMENT_REMOVED=YES; else echo "ISOLATED_ENVIRONMENT_RETAINED=$TROOT"; fi
  return "$result"
}
trap cleanup EXIT INT TERM
podman run --rm --network=none --pid=host --userns=keep-id --user "$UID_NOW:$GID_NOW" --volume "$TROOT:$TROOT:rw" --entrypoint mariadb-install-db docker.io/library/mariadb:10.11.19 --no-defaults --datadir="$TROOT/data" --auth-root-authentication-method=normal --skip-test-db --user="$UID_NOW" >"$TROOT/install.log" 2>&1
podman run --detach --rm --name "$NAME" --network=none --pid=host --userns=keep-id --user "$UID_NOW:$GID_NOW" --volume "$TROOT:$TROOT:rw" --entrypoint mariadbd docker.io/library/mariadb:10.11.19 --no-defaults --user="$UID_NOW" --datadir="$TROOT/data" --tmpdir="$TROOT/tmp" --socket="$TROOT/mysql.sock" --pid-file="$TROOT/mariadb.pid" --skip-networking --port=0 --log-error="$TROOT/mariadb.log" >/dev/null
for _ in {1..100}; do [[ -S "$TROOT/mysql.sock" ]] && break; sleep .2; done
[[ -S "$TROOT/mysql.sock" ]]
identity="$(mariadb --no-defaults --skip-ssl --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" -N -B -e 'SELECT VERSION(),COALESCE(DATABASE(),"NULL"),@@datadir,@@socket,@@port,@@pid_file')"
[[ "${identity%%$'\t'*}" == 10.11.19* && "$identity" == *"$TROOT/data/"* && "$identity" == *"$TROOT/mysql.sock"* && "$identity" == *"$TROOT/mariadb.pid"* && "$identity" == *$'\t0\t'* ]]
echo "ISOLATION_VERIFIED MariaDB=$identity"
db_pid="$(cat "$TROOT/mariadb.pid")"; proc_cmd="$(tr '\0' ' ' < "/proc/$db_pid/cmdline")"
[[ "$proc_cmd" == *"--datadir=$TROOT/data"* && "$proc_cmd" == *"--socket=$TROOT/mysql.sock"* && "$proc_cmd" == *--skip-networking* && "$proc_cmd" == *--port=0* ]]
mariadb --no-defaults --skip-ssl --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" -e 'CREATE DATABASE checador_batch_isolated_v1 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
mariadb --no-defaults --skip-ssl --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" <<'SQL'
CREATE DATABASE checador_c01_isolated CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE TABLE checador_c01_isolated.op_rh_v2_jornadas_programadas (
  id BIGINT PRIMARY KEY,id_personal INT NOT NULL,id_estacion INT NOT NULL,fecha_jornada_local DATE NOT NULL,
  id_asignacion_origen BIGINT NULL,id_plantilla_origen BIGINT NULL,tipo_jornada VARCHAR(32) NOT NULL,
  scheduled_start_utc DATETIME NULL,scheduled_end_utc DATETIME NULL,timezone_local VARCHAR(64) NOT NULL,
  payload_segmentos_json JSON NULL,creado_at_utc DATETIME NULL,actualizado_at_utc DATETIME NULL
);
CREATE TABLE checador_c01_isolated.op_rh_personal (
  id INT PRIMARY KEY,nombre_completo VARCHAR(255) NULL,no_colaborador VARCHAR(64) NULL
);
CREATE TABLE checador_c01_isolated.op_rh_localidades (id INT PRIMARY KEY);
SQL
apply() { mariadb --no-defaults --skip-ssl --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" checador_batch_isolated_v1 < "$1" >/dev/null; }
for migration in \
  migraciones/bootstrap/preprod_baseline_legacy_schema.sql \
  tests/fixtures/t09_personal_no_colaborador.sql \
  tests/fixtures/op_rh_personal_localidad_version.sql \
  migraciones/v2/2026_09_28_000001_create_v2_raw_punch_tables.sql \
  migraciones/v2/2026_10_02_000002_add_integrity_seal_to_raw_punches.sql \
  migraciones/v2/2026_10_02_000003_add_raw_punch_immutability_triggers.sql \
  migraciones/v2/2026_10_05_000002_create_v2_level2_server_tables.sql \
  migraciones/v2/2026_10_06_000001_create_v2_shift_scheduling_tables.sql \
  migraciones/v2/2026_10_12_000001_create_v2_workplace_timezone_authority.sql \
  migraciones/v2/2026_11_03_000001_create_attendance_policy_versions.sql \
  migraciones/v2/2026_11_02_000001_create_v2_shift_scheduling_permission_grants.sql \
  migraciones/v2/2026_11_03_000004_m11_complete_configuration.sql \
  migraciones/v2/2026_11_03_000005_m03_m04_local_templates_and_habitual_temporary_schedules.sql \
  migraciones/v2/2026_11_02_000002_allow_explicit_day_off_assignments.sql \
  docs/v2/CHECADOR_V2_J1_V11_M11_MIGRATION_20261126.sql \
  migraciones/v2/2026_10_07_000001_create_v2_journey_pairing_tables.sql \
  migraciones/v2/2026_10_07_000002_create_v2_journey_calculation_tables.sql; do apply "$migration"; done
for migration in \
  migraciones/v2/2026_10_07_000003_create_v2_administrative_incidences_tables.sql \
  migraciones/v2/2026_10_07_000004_create_v2_administrative_provenance_tables.sql \
  migraciones/v2/2026_12_02_000001_add_administrative_lateness_provenance.sql \
  migraciones/v2/2026_12_03_000001_add_m11_temporal_attendance_status.sql \
  migraciones/v2/2026_12_04_000001_add_durable_human_falta_attribution.sql \
  migraciones/v2/2026_12_07_000001_add_incidence_authorization_policy_provenance.sql; do apply "$migration"; done
sed 's/`bd_admongas_v2_preprod`/`checador_batch_isolated_v1`/g' migraciones/v2/2026_10_20_000001_create_v2_access_audit_tables.sql | mariadb --no-defaults --skip-ssl --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" checador_batch_isolated_v1 >/dev/null
mariadb --no-defaults --skip-ssl --protocol=SOCKET -uroot --socket="$TROOT/mysql.sock" checador_batch_isolated_v1 <<'SQL'
CREATE TABLE op_rh_puestos (id INT(11) NOT NULL, puesto VARCHAR(128) NOT NULL, status TINYINT(1) NOT NULL DEFAULT 1, PRIMARY KEY(id)) ENGINE=InnoDB;
INSERT INTO op_rh_puestos(id,puesto,status) VALUES (6,'Synthetic Encargado',1),(13,'Synthetic Dirección',1);
SQL
export CHECADOR_DESTRUCTIVE_TESTS=1 JOURNEY_BATCH_TEST_SOCKET="$TROOT/mysql.sock" CHECADOR_TEST_CLOCK_LIB="$TROOT/checador_m11_test_clock.so"
podman run --rm --network=none --pid=host --userns=keep-id --user "$UID_NOW:$GID_NOW" \
  --volume "$TROOT:$TROOT:rw" --volume "$API:$API:ro" --entrypoint gcc "$PHP_IMAGE" \
  -shared -fPIC -O2 -o "$TROOT/checador_m11_test_clock.so" "$API/tests/fixtures/checador_m11_test_clock.c" -ldl
export DB_HOST=localhost DB_PORT=3306 DB_USER=root DB_PASS='' DB_NAME=checador_batch_isolated_v1
export CHECADOR_J1_V11_PERSISTENCE_ENABLED=1 CHECADOR_JOURNEY_CLI_EXECUTION_ENABLED=1 CHECADOR_JOURNEY_BATCH_EXECUTION_ENABLED=1 CHECADOR_V2_WORKPLACE_COVERAGE_ENABLED=0
podman run --rm --network=none --pid=host --userns=keep-id --user "$UID_NOW:$GID_NOW" \
  --volume "$PORTAL:$PORTAL:ro" --volume "$API:$API:ro" --volume "$TROOT:$TROOT:rw" \
  --workdir "$API" --env APP_ENV=test --env CHECADOR_DESTRUCTIVE_TESTS=1 \
  --env JOURNEY_BATCH_TEST_SOCKET="$TROOT/mysql.sock" --env CHECADOR_TEST_CLOCK_LIB="$TROOT/checador_m11_test_clock.so" \
  --env DB_HOST=localhost --env DB_PORT=3306 --env DB_USER=root --env DB_PASS= --env DB_NAME=checador_batch_isolated_v1 \
  --env CHECADOR_J1_V11_PERSISTENCE_ENABLED=1 --env CHECADOR_JOURNEY_CLI_EXECUTION_ENABLED=1 \
  --env CHECADOR_JOURNEY_BATCH_EXECUTION_ENABLED=1 --env CHECADOR_V2_WORKPLACE_COVERAGE_ENABLED=0 \
  --entrypoint php "$PHP_IMAGE" -d "mysqli.default_socket=$TROOT/mysql.sock" "$API/tests/v2_m11_lateness_batch_mariadb_tests.php"
apply "$API/migraciones/v2/2026_12_11_000001_create_m06_station_responsibility_persistence.sql"
export APP_ENV=test CHECADOR_E2E_ISOLATED=1 JOURNEY_BATCH_TEST_SOCKET="$TROOT/mysql.sock" CHECADOR_E2E_TMPDIR="$TROOT/tmp"
runtime="$(podman run --rm --network=none --userns=keep-id --user "$UID_NOW:$GID_NOW" --entrypoint php "$PHP_IMAGE" -r '$required=["mysqli","pdo_mysql","pcntl"]; $missing=array_values(array_filter($required,static fn($e)=>!extension_loaded($e))); echo "PHP=".PHP_VERSION.";extensions=".implode(",",$required).";missing=".implode(",",$missing).PHP_EOL; if(PHP_VERSION!=="8.3.37"||$missing!==[]) exit(1);')"
echo "RUNTIME_VERIFIED $runtime"
for php_file in \
  "$PORTAL/app/Services/ChecadorPermissionGrantAdminService.php" \
  "$PORTAL/app/Controllers/ChecadorController.php" \
  "$PORTAL/app/Views/sistemas/partials/checador-capability-grants-panel.php" \
  "$PORTAL/tests/checador_config02a_fix01_form_controller_regression.php" \
  "$PORTAL/tests/checador_permission_grant_admin_regression.php" \
  "$PORTAL/app/Services/ChecadorAdministrativeIncidenceSqlService.php" \
  "$PORTAL/app/Services/ChecadorStationIncidenceResponsibilityResolver.php" \
  "$PORTAL/app/Services/ChecadorStationIncidenceResponsibilityPublicationService.php" \
  "$API/modelo/v2/journey/AdministrativeEvaluationService.php" \
  "$PHP_CERT" "$WORKER_FIXTURE"; do
  podman run --rm --network=none --userns=keep-id --user "$UID_NOW:$GID_NOW" \
    --volume "$PORTAL:$PORTAL:ro" --volume "$API:$API:ro" \
    --entrypoint php "$PHP_IMAGE" -l "$php_file"
done
podman run --rm --network=none --pid=host --userns=keep-id --user "$UID_NOW:$GID_NOW" \
  --volume "$PORTAL:$PORTAL:ro" --volume "$TROOT:$TROOT:rw" --workdir "$PORTAL" \
  --env APP_ENV=test --env DB_CONNECTION=mysql --env DB_HOST=localhost --env DB_PORT=3306 \
  --env DB_DATABASE=checador_c01_isolated --env DB_USERNAME=root --env DB_PASSWORD= \
  --env CHECADOR_C01_ISOLATED_DB=1 --env CHECADOR_C01_SOCKET_ONLY=1 \
  --env CHECADOR_C01_DATA_DIR="$TROOT/data/" --env CHECADOR_C01_SOCKET="$TROOT/mysql.sock" --env CHECADOR_C01_PORT=0 \
  --entrypoint php "$PHP_IMAGE" -d "pdo_mysql.default_socket=$TROOT/mysql.sock" \
  -d "mysqli.default_socket=$TROOT/mysql.sock" "$PORTAL/tests/checador_c01_persisted_journey_sql_regression.php"
TEST_ENV=(--env AUTH03_API_SOURCE_ROOT="$API" --env AUTH03_PORTAL_SOURCE_ROOT="$PORTAL" --env AUTH03_SKIP_AUTH_ACTIVATION="$SKIP_AUTH" --env AUTH03_MATRIX_STOP_AFTER_LEGACY_API="$STOP_AFTER_LEGACY" --env DB_NAME=checador_batch_isolated_v1)
podman run --rm --network=none --pid=host --userns=keep-id --user "$UID_NOW:$GID_NOW" \
  --volume "$PORTAL:$PORTAL:ro" --volume "$API:$API:ro" --volume "$TROOT:$TROOT:rw" \
  --volume "$PHP_CERT:$PHP_CERT:ro" --volume "$WORKER_FIXTURE:/tmp/checador-auth03-concurrency-worker.php:ro" --workdir "$PORTAL" --env APP_ENV=test \
  --env CHECADOR_E2E_ISOLATED=1 --env JOURNEY_BATCH_TEST_SOCKET="$TROOT/mysql.sock" \
  --env CHECADOR_E2E_TMPDIR="$TROOT/tmp" "${TEST_ENV[@]}" --entrypoint php "$PHP_IMAGE" \
  -d "mysqli.default_socket=$TROOT/mysql.sock" "$PHP_CERT"
for regression_file in \
  "$PORTAL/tests/checador_config02a_fix01_form_controller_regression.php" \
  "$PORTAL/tests/checador_permission_grant_admin_regression.php"; do
  podman run --rm --network=none --userns=keep-id --user "$UID_NOW:$GID_NOW" \
    --volume "$PORTAL:$PORTAL:ro" --workdir "$PORTAL" --env APP_ENV=test \
    --entrypoint php "$PHP_IMAGE" "$regression_file"
done
