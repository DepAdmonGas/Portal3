#!/usr/bin/env bash
set -Eeuo pipefail
PORTAL3_E2E_ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "${CHECADOR_API_ROOT:-/home/silvinol/Proyectos/portal-api-v.1.0.1}"
php "$PORTAL3_E2E_ROOT/tests/checador_m11_portal_read_regression.php"
TROOT="$(mktemp -d /tmp/checador-batch-validation-XXXXXXXX)"
chmod 700 "$TROOT"
mkdir -m 700 "$TROOT/data" "$TROOT/tmp" "$TROOT/sessions"
SERVER_PID=''
PORTAL_PID=''
POLICY_API_PID=''
cleanup() {
  if [[ -n "$POLICY_API_PID" ]]; then kill "$POLICY_API_PID" 2>/dev/null || true; wait "$POLICY_API_PID" 2>/dev/null || true; fi
  if [[ -n "$PORTAL_PID" ]]; then kill "$PORTAL_PID" 2>/dev/null || true; wait "$PORTAL_PID" 2>/dev/null || true; fi
  if [[ -n "$SERVER_PID" ]]; then kill "$SERVER_PID" 2>/dev/null || true; wait "$SERVER_PID" 2>/dev/null || true; fi
  if [[ -S "$TROOT/mysql.sock" ]]; then mariadb-admin --no-defaults -uroot --socket="$TROOT/mysql.sock" shutdown >/dev/null 2>&1 || true; fi
  if [[ ! -S "$TROOT/mysql.sock" && "$TROOT" =~ ^/tmp/checador-batch-validation-[A-Za-z0-9]+$ && "$(realpath "$TROOT")" == "$TROOT" && "$(stat -c %u "$TROOT")" == "$(id -u)" ]]; then rm -rf -- "$TROOT"; echo ISOLATED_ENVIRONMENT_REMOVED=YES; else echo "ISOLATED_ENVIRONMENT_RETAINED=$TROOT"; fi
}
trap cleanup EXIT
TMPDIR="$TROOT/tmp" mariadb-install-db --no-defaults --datadir="$TROOT/data" --auth-root-authentication-method=normal --skip-test-db >"$TROOT/install.log" 2>&1
mariadbd --no-defaults --user="$(id -un)" --datadir="$TROOT/data" --tmpdir="$TROOT/tmp" --socket="$TROOT/mysql.sock" --pid-file="$TROOT/mariadb.pid" --skip-networking --port=0 --log-error="$TROOT/mariadb.log" &
for i in {1..100}; do [[ -S "$TROOT/mysql.sock" ]] && break; sleep .1; done
[[ -S "$TROOT/mysql.sock" ]]
identity="$(mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" -N -B -e 'SELECT @@datadir, @@socket, @@port, @@skip_networking')"
expected="$(printf '%s/data/\t%s/mysql.sock\t0\t1' "$TROOT" "$TROOT")"
[[ "$identity" == "$expected" ]]
mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" -e 'CREATE DATABASE checador_batch_isolated_v1 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
files=(migraciones/bootstrap/preprod_baseline_legacy_schema.sql tests/fixtures/op_rh_personal_localidad_version.sql migraciones/v2/2026_09_28_000001_create_v2_raw_punch_tables.sql migraciones/v2/2026_10_02_000002_add_integrity_seal_to_raw_punches.sql migraciones/v2/2026_10_02_000003_add_raw_punch_immutability_triggers.sql migraciones/v2/2026_10_05_000002_create_v2_level2_server_tables.sql migraciones/v2/2026_10_06_000001_create_v2_shift_scheduling_tables.sql migraciones/v2/2026_10_12_000001_create_v2_workplace_timezone_authority.sql migraciones/v2/2026_11_03_000001_create_attendance_policy_versions.sql migraciones/v2/2026_11_02_000001_create_v2_shift_scheduling_permission_grants.sql migraciones/v2/2026_11_03_000004_m11_complete_configuration.sql migraciones/v2/2026_11_03_000005_m03_m04_local_templates_and_habitual_temporary_schedules.sql migraciones/v2/2026_11_02_000002_allow_explicit_day_off_assignments.sql migraciones/v2/2026_11_04_000001_create_v2_shift_template_station_lineage.sql docs/v2/CHECADOR_V2_J1_V11_M11_MIGRATION_20261126.sql migraciones/v2/2026_10_07_000001_create_v2_journey_pairing_tables.sql migraciones/v2/2026_10_07_000002_create_v2_journey_calculation_tables.sql migraciones/v2/2026_10_07_000003_create_v2_administrative_incidences_tables.sql migraciones/v2/2026_10_07_000004_create_v2_administrative_provenance_tables.sql migraciones/v2/2026_12_02_000001_add_administrative_lateness_provenance.sql migraciones/v2/2026_12_03_000001_add_m11_temporal_attendance_status.sql)
if git cat-file -e 187bab5c92dc422d755595f8e9789cedf369d757:migraciones/v2/2026_12_04_000001_add_durable_human_falta_attribution.sql 2>/dev/null; then
  files+=(migraciones/v2/2026_12_04_000001_add_durable_human_falta_attribution.sql)
fi
for f in "${files[@]}"; do mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" checador_batch_isolated_v1 < "$f" >/dev/null; done
# Match the canonical SERVICE principal schema used by the existing isolated
# Comodines CLI acceptance runner. This DDL applies only to the disposable DB.
mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" checador_batch_isolated_v1 \
  -e "ALTER TABLE tb_modulos_config ADD COLUMN departamentos_soportados TEXT NULL; ALTER TABLE op_rh_v2_permission_grants MODIFY principal_type ENUM('POSITION','USER','SERVICE') NOT NULL, ADD valid_from_utc DATETIME(6) NULL, ADD valid_until_utc DATETIME(6) NULL"
for f in \
  migraciones/v2/2026_10_01_000001_create_v2_temporary_access_tables.sql \
  migraciones/v2/2026_11_30_000001_add_v2_temporary_access_punch_binding.sql \
  migraciones/v2/2026_11_30_000002_temporary_access_dual_origin_v11.sql; do
  mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" checador_batch_isolated_v1 < "$f" >/dev/null
done
sed -n '/^CREATE TABLE op_rh_v2_worker_workplace_coverage_versions/,/^-- ============================= POSTFLIGHT/p' \
  docs/v2/CHECADOR_V2_COMODINES_COVERAGE_DDL_PROPOSAL_2026-11-09.sql \
  | mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" checador_batch_isolated_v1
mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" checador_batch_isolated_v1 \
  -e 'ALTER TABLE op_rh_v2_incidencias_maestro ADD COLUMN id_localidad INT NULL'
export CHECADOR_DESTRUCTIVE_TESTS=1 JOURNEY_BATCH_TEST_SOCKET="$TROOT/mysql.sock" DB_HOST=localhost DB_PORT=3306 DB_USER=root DB_PASS='' DB_NAME=checador_batch_isolated_v1 CHECADOR_V2_WORKPLACE_COVERAGE_ENABLED=1 CHECADOR_J1_V11_PERSISTENCE_ENABLED=1 CHECADOR_JOURNEY_CLI_EXECUTION_ENABLED=1 CHECADOR_JOURNEY_BATCH_EXECUTION_ENABLED=1
export JWT_SECRET='synthetic-portal-e2e-only-secret'
export E2E_PORTAL_ROOT="$PORTAL3_E2E_ROOT" E2E_API_ROOT="$PWD" T09_TEST_URL='http://127.0.0.1:18091/api/v2/punch-events'
export CHECADOR_E2E_ISOLATED=1 APP_ENV=test CHECADOR_DEPLOYMENT_PROFILE=testing CHECADOR_E2E_ALLOW_M11_POLICY_WRITE=1 RAW_PUNCH_INTEGRITY_MANDATORY=true RAW_PUNCH_ACTIVE_KEY_ID=test-key-v1
export RAW_PUNCH_KEY_RING='{"test-key-v1":"synthetic-local-hmac-secret-for-integration-only"}'
export CHECADOR_M08_HUMAN_WRITER=PORTAL3 CHECADOR_TEMPORARY_DIRECT_ENABLED=1 CHECADOR_TEMPORARY_PIN_ONLY_ENABLED=1
export CHECADOR_TEMPORARY_PIN_LOOKUP_ACTIVE_KEY_ID=pin-e2e
export CHECADOR_TEMPORARY_PIN_LOOKUP_HMAC_KEY_RING="$(php -r 'echo json_encode(["pin-e2e"=>base64_encode(str_repeat("P",32))], JSON_THROW_ON_ERROR);')"
export CHECADOR_TEMPORARY_PIN_ATTEMPT_ACTIVE_KEY_ID=attempt-e2e
export CHECADOR_TEMPORARY_PIN_ATTEMPT_HMAC_KEY_RING="$(php -r 'echo json_encode(["attempt-e2e"=>base64_encode(str_repeat("A",32))], JSON_THROW_ON_ERROR);')"
export CHECADOR_DEVICE_OPERATION_HMAC_KEY_RING="$(php -r 'echo json_encode(["device-e2e"=>base64_encode(str_repeat("D",32))], JSON_THROW_ON_ERROR);')"
mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" checador_batch_isolated_v1 -e 'ALTER TABLE op_rh_personal ADD COLUMN no_colaborador INT NOT NULL DEFAULT 0'
if ss -ltn | grep -Eq ':18091[[:space:]]'; then echo 'BLOCKED: HTTP test port already occupied'; exit 2; fi
php -d mysqli.default_socket="$TROOT/mysql.sock" -S 127.0.0.1:18091 -t "$PWD" "$PWD/index.php" >"$TROOT/http.log" 2>&1 & SERVER_PID=$!
for i in {1..50}; do status=$(curl -s -o /dev/null -w '%{http_code}' -X POST -H 'Content-Type: application/json' --data '{}' "$T09_TEST_URL" || true); [[ "$status" == 401 ]] && break; sleep .1; done
[[ "$status" == 401 ]]
if ss -ltn | grep -Eq ':18092[[:space:]]'; then echo 'BLOCKED: M11 policy API test port already occupied'; exit 2; fi
APP_ENV=production php -d mysqli.default_socket="$TROOT/mysql.sock" -S 127.0.0.1:18092 -t "$PWD" "$PWD/index.php" >"$TROOT/policy-http.log" 2>&1 & POLICY_API_PID=$!
for i in {1..50}; do policy_status=$(curl -s -o /dev/null -w '%{http_code}' -X POST -H 'Content-Type: application/json' -H 'Idempotency-Key: e2e-readiness-only' --data '{}' 'http://127.0.0.1:18092/api/v2/attendance-policies' || true); [[ "$policy_status" == 400 ]] && break; sleep .1; done
[[ "$policy_status" == 400 ]]
if ss -ltn | grep -Eq ':18093[[:space:]]'; then echo 'BLOCKED: Portal HTTP test port already occupied'; exit 2; fi
php -d mysqli.default_socket="$TROOT/mysql.sock" -d pdo_mysql.default_socket="$TROOT/mysql.sock" -S 127.0.0.1:18093 -t "$PORTAL3_E2E_ROOT/public" "$PORTAL3_E2E_ROOT/tests/checador_e2e_portal_router.php" >"$TROOT/portal-http.log" 2>&1 & PORTAL_PID=$!
export E2E_PORTAL_URL='http://127.0.0.1:18093'
php -d "mysqli.default_socket=$TROOT/mysql.sock" -d "pdo_mysql.default_socket=$TROOT/mysql.sock" \
  "$PORTAL3_E2E_ROOT/tests/checador_e2e_eight_hours_fixture.php" || { cat "$TROOT/http.log" "$TROOT/portal-http.log"; exit 1; }
