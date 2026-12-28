#!/usr/bin/env bash
set -Eeuo pipefail
umask 077

ROOT=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../../../.." && pwd -P)
PODMAN_BIN=${PODMAN_BIN:-podman}
IMAGE=${FINAL07_DB_IMAGE:-docker.io/library/mariadb:10.11.19}
API_ZIP=${API_ZIP:-/home/silvinol/Descargas/PREPROD_FINAL_API_04.zip}
readonly API_COMMIT='11ab2e76839cc42e1400e1ede130df6ff9d32357'
readonly API_PREFIX='docs/release/2026-12-29/PREPROD_FINAL_API_04'
readonly P3_PKG='docs/release/2026-12-29/PREPROD_FINAL_PORTAL3_06'
readonly RELEASE07_PKG='docs/release/2026-12-29/PREPROD_FINAL_PORTAL3_07'
readonly TARGET_SCHEMA='bd_admongas_v2_preprod'

usage() {
  cat <<'USAGE'
Uso:
  RUN_ISOLATED_JOINT_MARIADB.sh --api-zip /ruta/PREPROD_FINAL_API_04.zip

El ZIP solo se lee. El runner requiere Podman rootless, la imagen local
MariaDB 10.11.19, unzip, Python 3, OpenSSL y sha256sum. No intenta descargar
imágenes ni abre red desde el contenedor.
USAGE
}

while (($#)); do
  case "$1" in
    --api-zip) (($# >= 2)) || { usage >&2; exit 2; }; API_ZIP=$2; shift 2 ;;
    -h|--help) usage; exit 0 ;;
    *) usage >&2; exit 2 ;;
  esac
done

[[ -f "$API_ZIP" && ! -L "$API_ZIP" ]] || { echo 'API ZIP missing, non-regular, or symlinked.' >&2; exit 2; }
API_ZIP=$(realpath -- "$API_ZIP")
for tool in "$PODMAN_BIN" unzip python3 openssl sha256sum realpath; do
  command -v "$tool" >/dev/null 2>&1 || { printf 'Missing command: %s\n' "$tool" >&2; exit 2; }
done

python3 - "$API_ZIP" "$API_PREFIX" "$API_COMMIT" <<'PY'
import hashlib
import re
import stat
import sys
import zipfile
from pathlib import PurePosixPath

archive_path, prefix, expected_commit = sys.argv[1:]
prefix = prefix.rstrip('/') + '/'
required = {
    'migrations/2026_12_18_000001_create_portal_capture_remote.sql': '719c3efb28d6a31f56bc8761491274b1725f822c08ed2e78871f8b9ddf400eb2',
    'migrations/2026_12_22_000001_create_remote_source_completeness.sql': 'cf3685e3a61ee673b432b1921405956165cb276aac8f8a65d3ec6f281aca3df8',
}
with zipfile.ZipFile(archive_path) as zf:
    bad = zf.testzip()
    if bad is not None:
        raise SystemExit(f'ZIP CRC failure: {bad}')
    try:
        comment = zf.comment.decode('ascii')
    except UnicodeDecodeError:
        raise SystemExit('ZIP comment is not ASCII commit text')
    if comment != expected_commit:
        raise SystemExit('ZIP comment does not match the approved API commit')
    infos = zf.infolist()
    names = [info.filename for info in infos]
    if len(names) != len(set(names)):
        raise SystemExit('ZIP contains duplicate member paths')
    for info in infos:
        path = PurePosixPath(info.filename)
        if path.is_absolute() or '..' in path.parts or '\\' in info.filename:
            raise SystemExit(f'Unsafe ZIP path: {info.filename}')
        mode = info.external_attr >> 16
        if stat.S_ISLNK(mode):
            raise SystemExit(f'Symlink ZIP member: {info.filename}')
        if not info.is_dir() and not info.filename.startswith(prefix):
            raise SystemExit(f'File outside approved API package: {info.filename}')

    manifest_name = prefix + 'MANIFEST.sha256'
    migration_manifest_name = prefix + 'MIGRATIONS.sha256'
    if manifest_name not in names or migration_manifest_name not in names:
        raise SystemExit('API package manifests are missing')
    def parse_manifest(member, strip_dot):
        result = {}
        body = zf.read(member).decode('ascii')
        for line in body.splitlines():
            match = re.fullmatch(r'([0-9a-f]{64})  (.+)', line)
            if not match:
                raise SystemExit(f'Malformed manifest line in {member}')
            digest, rel = match.groups()
            if strip_dot and rel.startswith('./'):
                rel = rel[2:]
            path = PurePosixPath(rel)
            if path.is_absolute() or '..' in path.parts or not rel:
                raise SystemExit(f'Unsafe manifest path in {member}')
            if rel in result:
                raise SystemExit(f'Duplicate manifest path in {member}')
            result[rel] = digest
        return result

    package_manifest = parse_manifest(manifest_name, True)
    migration_manifest = parse_manifest(migration_manifest_name, False)
    package_files = {name[len(prefix):] for name in names if name.startswith(prefix) and not name.endswith('/')}
    expected_package_files = set(package_manifest) | {'MANIFEST.sha256'}
    if package_files != expected_package_files:
        raise SystemExit('API package content differs from MANIFEST.sha256')
    for rel, digest in package_manifest.items():
        if hashlib.sha256(zf.read(prefix + rel)).hexdigest() != digest:
            raise SystemExit(f'API package hash mismatch: {rel}')
    expected_migration_paths = {
        'migrations/2026_12_18_000001_create_portal_capture_remote.sql',
        'migrations/2026_12_22_000001_create_remote_source_completeness.sql',
        'migrations/2026_12_22_000002_add_remote_source_policy_revocation_state.sql',
    }
    if set(migration_manifest) != expected_migration_paths:
        raise SystemExit('API migration manifest contains an unexpected set of files')
    for rel, digest in migration_manifest.items():
        if hashlib.sha256(zf.read(prefix + rel)).hexdigest() != digest:
            raise SystemExit(f'API migration hash mismatch: {rel}')
    for rel, digest in required.items():
        if migration_manifest.get(rel) != digest:
            raise SystemExit(f'API required migration hash differs from approved value: {rel}')
    print(f'API_ZIP=PASS commit={comment} files={len(package_files)} all_manifests=PASS required_migrations=PASS')
PY

[[ $("$PODMAN_BIN" info --format '{{.Host.Security.Rootless}}') == true ]] || { echo 'Rootless Podman required.' >&2; exit 3; }
"$PODMAN_BIN" image exists "$IMAGE" || { printf 'Cached image missing: %s (no pull attempted).\n' "$IMAGE" >&2; exit 3; }

OWNER_UID=$(id -u)
WORK=$(mktemp -d /tmp/portal3-final07-joint-XXXXXXXX)
chmod 700 "$WORK"
DB_PASSWORD=$(openssl rand -hex 24)
DB_NAME=portal3-final07-$$-$RANDOM
SUCCESS=0
cleanup() {
  status=$?
  "$PODMAN_BIN" rm -f "$DB_NAME" >/dev/null 2>&1 || true
  if [[ $SUCCESS == 1 && $WORK == /tmp/portal3-final07-joint-* && $(stat -c %u "$WORK") == "$OWNER_UID" ]]; then
    rm -rf -- "$WORK"
  else
    printf 'DIAGNOSTICS_RETAINED=%s\n' "$WORK" >&2
  fi
  return "$status"
}
trap cleanup EXIT INT TERM
trap 'rc=$?; printf "FAILED_COMMAND=%s (exit %s)\n" "$BASH_COMMAND" "$rc" >&2; exit "$rc"' ERR

"$PODMAN_BIN" run --detach --name "$DB_NAME" --network=none --hostname=portal3-final07-synthetic \
  --label io.portal3.final07-isolated=yes --env MARIADB_ROOT_PASSWORD="$DB_PASSWORD" \
  "$IMAGE" --bind-address=127.0.0.1 >/dev/null
ready=0
for _ in $(seq 1 180); do
  if "$PODMAN_BIN" exec --env MYSQL_PWD="$DB_PASSWORD" "$DB_NAME" mariadb --no-defaults --protocol=socket -uroot -N -B -e 'SELECT 1' >/dev/null 2>&1; then
    ready=1
    break
  fi
  sleep 0.25
done
[[ $ready == 1 ]] || { "$PODMAN_BIN" logs --tail 80 "$DB_NAME" > "$WORK/startup.log" 2>&1; exit 4; }
"$PODMAN_BIN" exec --env FINAL07_TEST_PASSWORD="$DB_PASSWORD" "$DB_NAME" bash -c \
  'umask 077; printf "[client]\nuser=root\npassword=%s\n" "$FINAL07_TEST_PASSWORD" > /run/release07.cnf; chmod 600 /run/release07.cnf; unset FINAL07_TEST_PASSWORD'

"$PODMAN_BIN" exec "$DB_NAME" mkdir -p "/portal3/$P3_PKG" "/portal3/$RELEASE07_PKG" \
  /portal3/database/migrations "/portal3/$API_PREFIX/migrations"
"$PODMAN_BIN" cp "$ROOT/$P3_PKG/." "$DB_NAME:/portal3/$P3_PKG/"
"$PODMAN_BIN" cp "$ROOT/$RELEASE07_PKG/SYNTHETIC_BASE_FIXTURE.sql" \
  "$DB_NAME:/portal3/$RELEASE07_PKG/SYNTHETIC_BASE_FIXTURE.sql"
for migration in \
  2026_12_17_000001_create_op_rh_v2_portal_worker_identity.sql \
  2026_12_17_000002_create_op_rh_v2_portal_remote_attendance_authorizations.sql \
  2026_12_18_000002_create_op_rh_v2_portal_limited_accounts.sql; do
  "$PODMAN_BIN" cp "$ROOT/database/migrations/$migration" "$DB_NAME:/portal3/database/migrations/$migration"
done

stream_api_file() {
  local rel=$1 destination=$2
  unzip -p "$API_ZIP" "$API_PREFIX/$rel" | \
    "$PODMAN_BIN" exec -i "$DB_NAME" sh -c 'cat > "$1"' sh "$destination"
}
stream_api_file run_migration_preprod.sh "/portal3/$API_PREFIX/run_migration_preprod.sh"
stream_api_file MIGRATIONS.sha256 "/portal3/$API_PREFIX/MIGRATIONS.sha256"
stream_api_file PREPROD_PREFLIGHT_READ_ONLY.sql "/portal3/$API_PREFIX/PREPROD_PREFLIGHT_READ_ONLY.sql"
stream_api_file PREPROD_POSTFLIGHT_READ_ONLY.sql "/portal3/$API_PREFIX/PREPROD_POSTFLIGHT_READ_ONLY.sql"
for migration in \
  2026_12_18_000001_create_portal_capture_remote.sql \
  2026_12_22_000001_create_remote_source_completeness.sql \
  2026_12_22_000002_add_remote_source_policy_revocation_state.sql; do
  stream_api_file "migrations/$migration" "/portal3/$API_PREFIX/migrations/$migration"
done

identity=$("$PODMAN_BIN" exec --env MYSQL_PWD="$DB_PASSWORD" "$DB_NAME" mariadb --no-defaults --protocol=socket -uroot -N -B \
  -e 'SELECT @@hostname,VERSION(),@@skip_networking')
[[ $identity == portal3-final07-synthetic$'\t'*MariaDB* ]] || { echo 'Wrong disposable database identity.' >&2; exit 5; }
[[ $("$PODMAN_BIN" inspect --format '{{.HostConfig.NetworkMode}}' "$DB_NAME") == none ]]
[[ $("$PODMAN_BIN" inspect --format '{{ index .Config.Labels "io.portal3.final07-isolated" }}' "$DB_NAME") == yes ]]
printf 'ISOLATED_DATABASE=%s\nISOLATED_DATABASE_IDENTITY=%s\n' "$IMAGE" "$identity"

db() {
  "$PODMAN_BIN" exec -i "$DB_NAME" mariadb --defaults-extra-file=/run/release07.cnf --protocol=socket -uroot \
    --batch --skip-column-names --raw "$@"
}
count_is() {
  local schema=$1 sql=$2 expected=$3 actual
  actual=$(db --database="$schema" --execute "$sql")
  [[ $actual == "$expected" ]] || { printf 'Expected %s, got %s in %s\n' "$expected" "$actual" "$schema" >&2; return 1; }
}
expect_sql_rejected() {
  local schema=$1 sql=$2 out=$3
  if db --database="$schema" --execute "$sql" > "$out" 2>&1; then
    printf 'Expected SQL invariant rejection did not occur in %s.\n' "$schema" >&2
    return 1
  fi
}
create_schema() {
  local schema=$1
  [[ $schema =~ ^[A-Za-z0-9_]{1,64}$ ]] || return 2
  db --execute "CREATE DATABASE \`$schema\` CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci"
  db --database="$schema" < "$ROOT/$RELEASE07_PKG/SYNTHETIC_BASE_FIXTURE.sql"
}
run_p3() {
  local schema=$1 environment=$2 action=$3 out=$4
  if [[ $action == --preflight ]]; then
    "$PODMAN_BIN" exec "$DB_NAME" bash "/portal3/$P3_PKG/APPLY_MANUAL.sh" \
      --defaults-extra-file /run/release07.cnf --environment "$environment" --schema "$schema" --preflight > "$out" 2>&1
  else
    "$PODMAN_BIN" exec "$DB_NAME" bash "/portal3/$P3_PKG/APPLY_MANUAL.sh" \
      --defaults-extra-file /run/release07.cnf --environment "$environment" --schema "$schema" \
      "$action" --confirm-schema "$schema" > "$out" 2>&1
  fi
}
expect_p3_blocked() {
  local schema=$1 out=$2
  if run_p3 "$schema" production --preflight "$out"; then
    printf 'Expected Portal3 partial-state block did not happen in %s.\n' "$schema" >&2
    return 1
  fi
  grep -q 'BLOQUEADO:' "$out"
  grep -q 'IDENTITY_STATE_DETAIL=' "$out"
}
run_api() {
  local migration=$1 out=$2
  "$PODMAN_BIN" exec \
    --env MARIADB_DEFAULTS_FILE=/run/release07.cnf \
    --env PREPROD_EXPECTED_HOSTNAME="$db_host" \
    --env PREPROD_EXPECTED_PORT="$db_port" \
    --env PREPROD_EXPECTED_SERVER_ID="$db_server_id" \
    --env PREPROD_EXPECTED_DATADIR="$db_datadir" \
    "$DB_NAME" bash "/portal3/$API_PREFIX/run_migration_preprod.sh" "$migration" > "$out" 2>&1
}
raw_signature() {
  db --database="$1" --execute "SELECT CONCAT(COUNT(*),':',COALESCE(SHA2(GROUP_CONCAT(CONCAT_WS('|',id,id_dispositivo,event_uuid,referencia_externa_personal,source_timestamp_raw,fecha_hora_utc) ORDER BY id SEPARATOR ';'),256),'none')) FROM op_rh_v2_marcaciones_crudas WHERE id IN (1,2)"
}
pair_signature() {
  db --database="$1" --execute "SELECT CONCAT(COUNT(*),':',COALESCE(SHA2(GROUP_CONCAT(CONCAT_WS('|',id,id_jornada_programada,id_personal,fecha_jornada_local,pair_state) ORDER BY id SEPARATOR ';'),256),'none')) FROM op_rh_v2_pareos_jornada WHERE id IN (8201,8202)"
}
calculation_signature() {
  db --database="$1" --execute "SELECT CONCAT(COUNT(*),':',COALESCE(SHA2(GROUP_CONCAT(CONCAT_WS('|',id,id_jornada_programada,id_personal,fecha_jornada_local,calculation_state) ORDER BY id SEPARATOR ';'),256),'none')) FROM op_rh_v2_calculos_jornada WHERE id IN (8301,8302)"
}
legacy_trigger_signature() {
  db --database="$1" --execute "SELECT SHA2(GROUP_CONCAT(CONCAT_WS('|',TRIGGER_NAME,EVENT_OBJECT_TABLE,ACTION_TIMING,EVENT_MANIPULATION,ACTION_STATEMENT) ORDER BY TRIGGER_NAME SEPARATOR ';'),256) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME LIKE 'trg_fixture_%'"
}

db_identity=$(db --database=mysql --execute 'SELECT @@hostname,@@port,@@server_id,@@datadir')
IFS=$'\t' read -r db_host db_port db_server_id db_datadir <<< "$db_identity"
[[ -n $db_host && -n $db_port && -n $db_server_id && -n $db_datadir ]]

create_schema "$TARGET_SCHEMA"
base_user_count=$(db --database="$TARGET_SCHEMA" --execute 'SELECT COUNT(*) FROM tb_usuarios')
base_worker_count=$(db --database="$TARGET_SCHEMA" --execute 'SELECT COUNT(*) FROM op_rh_personal')
base_locality_count=$(db --database="$TARGET_SCHEMA" --execute 'SELECT COUNT(*) FROM op_rh_localidades')
base_raw_signature=$(raw_signature "$TARGET_SCHEMA")
base_pair_signature=$(pair_signature "$TARGET_SCHEMA")
base_calculation_signature=$(calculation_signature "$TARGET_SCHEMA")
base_trigger_signature=$(legacy_trigger_signature "$TARGET_SCHEMA")

"$PODMAN_BIN" exec "$DB_NAME" mariadb-dump --defaults-extra-file=/run/release07.cnf --protocol=socket -uroot \
  --single-transaction --triggers --skip-comments "$TARGET_SCHEMA" > "$WORK/synthetic-prechange.sql"
chmod 600 "$WORK/synthetic-prechange.sql"

db --database="$TARGET_SCHEMA" < "$ROOT/$P3_PKG/PREPROD_PREFLIGHT_READ_ONLY.sql" > "$WORK/portal3-preflight-sql.log"
grep -q "$TARGET_SCHEMA" "$WORK/portal3-preflight-sql.log"
run_p3 "$TARGET_SCHEMA" preprod --preflight "$WORK/portal3-preflight-wrapper.log"
grep -q 'PREFLIGHT=PASS' "$WORK/portal3-preflight-wrapper.log"

if run_api 2026_12_18_000001_create_portal_capture_remote.sql "$WORK/api-missing-portal3.log"; then
  echo 'API wrapper unexpectedly passed without the Portal3 identity/auth tables.' >&2
  exit 6
fi
grep -q 'required parent tables are missing' "$WORK/api-missing-portal3.log"
count_is "$TARGET_SCHEMA" "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_v2_marcaciones_crudas' AND COLUMN_NAME='id_dispositivo' AND IS_NULLABLE='NO'" 1
count_is "$TARGET_SCHEMA" "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE 'op_rh_v2_portal_capture_%'" 0
echo 'API_DEPENDENCY_BLOCKED_BEFORE_DDL=PASS'

run_p3 "$TARGET_SCHEMA" preprod --apply-core "$WORK/portal3-core.log"
grep -q 'APPLY_CORE=PASS' "$WORK/portal3-core.log"
count_is "$TARGET_SCHEMA" "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('op_rh_v2_portal_worker_identity','op_rh_v2_portal_worker_identity_audit','op_rh_v2_portal_remote_attendance_authorizations','op_rh_v2_portal_remote_attendance_authorization_audit')" 4

unzip -p "$API_ZIP" "$API_PREFIX/PREPROD_PREFLIGHT_READ_ONLY.sql" | \
  db --database="$TARGET_SCHEMA" > "$WORK/api-preflight-sql.log"
grep -q "$TARGET_SCHEMA" "$WORK/api-preflight-sql.log"

# Simula la persistencia del ALTER inicial sin las tablas de captura. El wrapper
# debe bloquear la repetición al detectar que RAW ya no tiene el contrato previo.
db --database="$TARGET_SCHEMA" --execute 'ALTER TABLE op_rh_v2_marcaciones_crudas MODIFY COLUMN id_dispositivo INT(11) NULL'
if run_api 2026_12_18_000001_create_portal_capture_remote.sql "$WORK/api-interrupted-after-alter.log"; then
  echo 'API wrapper unexpectedly passed after a synthetic partial ALTER.' >&2
  exit 7
fi
grep -q 'RAW type/charset differs from official baseline' "$WORK/api-interrupted-after-alter.log"
count_is "$TARGET_SCHEMA" "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE 'op_rh_v2_portal_capture_%'" 0
db --database="$TARGET_SCHEMA" --execute 'ALTER TABLE op_rh_v2_marcaciones_crudas MODIFY COLUMN id_dispositivo INT(11) NOT NULL'
echo 'API_PARTIAL_ALTER_BLOCKED_NO_RERUN=PASS'

run_api 2026_12_18_000001_create_portal_capture_remote.sql "$WORK/api-capture.log"
grep -q 'Completed 2026_12_18_000001_create_portal_capture_remote.sql' "$WORK/api-capture.log"
run_api 2026_12_22_000001_create_remote_source_completeness.sql "$WORK/api-completeness.log"
grep -q 'Completed 2026_12_22_000001_create_remote_source_completeness.sql' "$WORK/api-completeness.log"
echo 'FOUR_REQUIRED_MIGRATIONS=PASS'

count_is "$TARGET_SCHEMA" "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' AND TABLE_NAME IN ('op_rh_v2_portal_worker_identity','op_rh_v2_portal_worker_identity_audit','op_rh_v2_portal_remote_attendance_authorizations','op_rh_v2_portal_remote_attendance_authorization_audit','op_rh_v2_portal_capture_operations','op_rh_v2_portal_capture_challenges','op_rh_v2_portal_capture_confirm_requests','op_rh_v2_portal_capture_service_nonces','op_rh_v2_portal_capture_audit','op_rh_v2_attendance_source_policy_versions','op_rh_v2_source_completeness_evaluations')" 11
count_is "$TARGET_SCHEMA" "SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL AND TABLE_NAME IN ('op_rh_v2_portal_worker_identity','op_rh_v2_portal_worker_identity_audit','op_rh_v2_portal_remote_attendance_authorizations','op_rh_v2_portal_remote_attendance_authorization_audit','op_rh_v2_portal_capture_operations','op_rh_v2_portal_capture_challenges','op_rh_v2_portal_capture_confirm_requests','op_rh_v2_portal_capture_audit','op_rh_v2_attendance_source_policy_versions','op_rh_v2_source_completeness_evaluations','op_rh_v2_pareos_jornada','op_rh_v2_calculos_jornada')" 32
count_is "$TARGET_SCHEMA" "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND ((TABLE_NAME='op_rh_v2_portal_capture_operations' AND COLUMN_NAME='identity_id' AND COLUMN_TYPE='bigint(20) unsigned') OR (TABLE_NAME='op_rh_v2_portal_remote_attendance_authorizations' AND COLUMN_NAME='id' AND COLUMN_TYPE='bigint(20) unsigned') OR (TABLE_NAME='op_rh_v2_portal_remote_attendance_authorization_audit' AND COLUMN_NAME='authorization_id' AND COLUMN_TYPE='bigint(20) unsigned'))" 3
count_is "$TARGET_SCHEMA" "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_v2_marcaciones_crudas' AND ((COLUMN_NAME='id_dispositivo' AND COLUMN_TYPE='int(11)' AND IS_NULLABLE='YES') OR (COLUMN_NAME='referencia_externa_personal' AND COLUMN_TYPE='varchar(64)' AND IS_NULLABLE='YES' AND CHARACTER_SET_NAME='utf8mb4' AND COLLATION_NAME='utf8mb4_unicode_ci') OR (COLUMN_NAME='source_timestamp_raw' AND COLUMN_TYPE='varchar(64)' AND IS_NULLABLE='YES' AND CHARACTER_SET_NAME='utf8mb4' AND COLLATION_NAME='utf8mb4_unicode_ci') OR (COLUMN_NAME='id' AND COLUMN_TYPE='int(11)' AND IS_NULLABLE='NO') OR (COLUMN_NAME='event_uuid' AND COLUMN_TYPE='varchar(64)' AND IS_NULLABLE='NO'))" 5
count_is "$TARGET_SCHEMA" "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_v2_marcaciones_crudas' AND INDEX_NAME='idx_idempotencia_dispositivo_event' AND NON_UNIQUE=0 AND ((SEQ_IN_INDEX=1 AND COLUMN_NAME='id_dispositivo') OR (SEQ_IN_INDEX=2 AND COLUMN_NAME='event_uuid'))" 2
count_is "$TARGET_SCHEMA" "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME LIKE 'trg_fixture_%'" 8
count_is "$TARGET_SCHEMA" "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND (TRIGGER_NAME LIKE 'trg_remote03_identity_%' OR TRIGGER_NAME LIKE 'trg_remote04_%' OR TRIGGER_NAME LIKE 'trg_portal_capture_%' OR TRIGGER_NAME LIKE 'trg_source_%')" 26
count_is "$TARGET_SCHEMA" "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()" 34
[[ $(raw_signature "$TARGET_SCHEMA") == "$base_raw_signature" ]]
[[ $(pair_signature "$TARGET_SCHEMA") == "$base_pair_signature" ]]
[[ $(calculation_signature "$TARGET_SCHEMA") == "$base_calculation_signature" ]]
[[ $(legacy_trigger_signature "$TARGET_SCHEMA") == "$base_trigger_signature" ]]
count_is "$TARGET_SCHEMA" "SELECT COUNT(*) FROM tb_usuarios" "$base_user_count"
count_is "$TARGET_SCHEMA" "SELECT COUNT(*) FROM op_rh_personal" "$base_worker_count"
count_is "$TARGET_SCHEMA" "SELECT COUNT(*) FROM op_rh_localidades" "$base_locality_count"
count_is "$TARGET_SCHEMA" "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tb_usuarios' AND COLUMN_NAME='fecha_nacimiento' AND DATA_TYPE='date' AND IS_NULLABLE='NO'" 1
count_is "$TARGET_SCHEMA" "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tb_usuarios' AND COLUMN_NAME='portal_access_profile'" 0
count_is "$TARGET_SCHEMA" "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('op_rh_v2_portal_limited_account','op_rh_v2_portal_limited_account_audit')" 0
count_is "$TARGET_SCHEMA" "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_v2_attendance_source_policy_versions' AND COLUMN_NAME='policy_state'" 0
count_is "$TARGET_SCHEMA" 'SELECT COUNT(*) FROM op_rh_v2_attendance_source_policy_versions' 0
count_is "$TARGET_SCHEMA" 'SELECT COUNT(*) FROM op_rh_v2_source_completeness_evaluations' 0
count_is "$TARGET_SCHEMA" "SELECT COUNT(*) FROM op_rh_v2_pareos_jornada WHERE id IN (8201,8202) AND source_completeness_ref IS NULL AND source_completeness_status IS NULL AND time_window_attribution IS NULL AND applicable_sources_json IS NULL" 2
count_is "$TARGET_SCHEMA" "SELECT COUNT(*) FROM op_rh_v2_calculos_jornada WHERE id IN (8301,8302) AND source_completeness_ref IS NULL AND source_completeness_status IS NULL AND time_window_attribution IS NULL AND estado_finalidad IS NULL" 2
echo 'TABLES_FKS_RAW_AND_HISTORICAL_DATA=PASS'

expect_sql_rejected "$TARGET_SCHEMA" "INSERT INTO op_rh_v2_marcaciones_crudas (id_dispositivo,event_uuid,referencia_externa_personal,source_timestamp_raw,fecha_hora_utc) VALUES (7001,'fixture-biometric-001','fixture-worker-a','2026-12-20T08:00:00','2026-12-20 14:00:00')" "$WORK/raw-duplicate.log"
expect_sql_rejected "$TARGET_SCHEMA" 'UPDATE op_rh_v2_marcaciones_crudas SET id=id WHERE id=2' "$WORK/raw-update-blocked.log"
expect_sql_rejected "$TARGET_SCHEMA" 'DELETE FROM op_rh_v2_marcaciones_crudas WHERE id=2' "$WORK/raw-delete-blocked.log"
expect_sql_rejected "$TARGET_SCHEMA" 'UPDATE op_rh_v2_marcaciones_intentos_auditoria SET id=id WHERE id=2' "$WORK/attempts-update-blocked.log"
expect_sql_rejected "$TARGET_SCHEMA" 'DELETE FROM op_rh_v2_marcaciones_intentos_auditoria WHERE id=2' "$WORK/attempts-delete-blocked.log"
expect_sql_rejected "$TARGET_SCHEMA" 'UPDATE op_rh_v2_pareos_jornada SET id=id WHERE id=8202' "$WORK/pairs-update-blocked.log"
expect_sql_rejected "$TARGET_SCHEMA" 'DELETE FROM op_rh_v2_pareos_jornada WHERE id=8202' "$WORK/pairs-delete-blocked.log"
expect_sql_rejected "$TARGET_SCHEMA" 'UPDATE op_rh_v2_calculos_jornada SET id=id WHERE id=8302' "$WORK/calculations-update-blocked.log"
expect_sql_rejected "$TARGET_SCHEMA" 'DELETE FROM op_rh_v2_calculos_jornada WHERE id=8302' "$WORK/calculations-delete-blocked.log"
echo 'BIOMETRIC_IDEMPOTENCY_AND_EIGHT_LEGACY_GUARDS=PASS'

# Fixtures below check SQL shape and constraints only. The HMAC-looking strings
# are placeholders, not cryptographic verification or an HTTP/API runtime test.
db --database="$TARGET_SCHEMA" --execute "INSERT INTO op_rh_v2_portal_worker_identity (id_usuario,id_personal,valido_desde_utc,estado,asignado_por_usuario_id,motivo,autorizacion_json,creado_at_utc) VALUES (9001,9011,'2026-12-23 00:00:00','ACTIVE',9002,'synthetic identity','{\"synthetic\":true}','2026-12-23 00:00:00')"
db --database="$TARGET_SCHEMA" --execute "INSERT INTO op_rh_v2_portal_remote_attendance_authorizations (identity_id,workplace_id,estado,valido_desde_utc,autorizado_por_usuario_id,motivo,permission_key,autorizacion_json,creado_at_utc) VALUES (1,9001,'ACTIVE','2026-12-23 00:00:00',9002,'synthetic authorization','checador.asistencia.remota.administrar','{\"synthetic\":true}','2026-12-23 00:00:00')"
expect_sql_rejected "$TARGET_SCHEMA" "INSERT INTO op_rh_v2_portal_remote_attendance_authorizations (identity_id,workplace_id,estado,valido_desde_utc,autorizado_por_usuario_id,motivo,permission_key,autorizacion_json,creado_at_utc) VALUES (999999,9001,'ACTIVE','2026-12-23 00:00:00',9002,'missing identity test','checador.asistencia.remota.administrar','{\"synthetic\":true}','2026-12-23 00:00:00')" "$WORK/authorization-missing-identity.log"
db --database="$TARGET_SCHEMA" --execute "INSERT INTO op_rh_v2_portal_capture_operations (operation_uuid,id_usuario,id_personal,identity_id,telegram_binding_id,workplace_id,estado,operation_key_hash,request_fingerprint,created_at_utc,expires_at_utc) VALUES ('11111111-1111-4111-8111-111111111111',9001,9011,1,7701,9001,'CHALLENGE_REQUIRED',REPEAT('a',64),REPEAT('b',64),'2026-12-23 09:00:00','2026-12-23 10:00:00')"
expect_sql_rejected "$TARGET_SCHEMA" "INSERT INTO op_rh_v2_portal_capture_operations (operation_uuid,id_usuario,id_personal,identity_id,telegram_binding_id,workplace_id,estado,operation_key_hash,request_fingerprint,created_at_utc,expires_at_utc) VALUES ('22222222-2222-4222-8222-222222222222',9001,9011,999999,7701,9001,'CHALLENGE_REQUIRED',REPEAT('c',64),REPEAT('d',64),'2026-12-23 09:00:00','2026-12-23 10:00:00')" "$WORK/capture-missing-identity.log"
db --database="$TARGET_SCHEMA" --execute "INSERT INTO op_rh_v2_portal_capture_challenges (operation_id,generation,idempotency_key_hash,request_fingerprint,otp_verifier_hmac,hmac_key_id,expires_at_utc,estado,disclosed_at_utc) VALUES (1,1,REPEAT('e',64),REPEAT('f',64),REPEAT('a',64),'fixture-key-v1','2026-12-23 09:05:00','ACTIVE','2026-12-23 09:00:00')"
db --database="$TARGET_SCHEMA" --execute "UPDATE op_rh_v2_portal_capture_operations SET challenge_count=1,last_challenge_at_utc='2026-12-23 09:00:00',estado='CHALLENGE_PENDING' WHERE id=1"
db --database="$TARGET_SCHEMA" --execute "INSERT INTO op_rh_v2_portal_capture_confirm_requests (operation_id,challenge_id,idempotency_key_hash,request_fingerprint_hmac,outcome_code,remaining_attempts,created_at_utc) VALUES (1,1,REPEAT('1',64),REPEAT('2',64),'CONFIRMED',4,'2026-12-23 09:01:00')"
db --database="$TARGET_SCHEMA" --execute "INSERT INTO op_rh_v2_marcaciones_crudas (id,id_dispositivo,event_uuid,referencia_externa_personal,source_timestamp_raw,fecha_hora_utc) VALUES (9100,NULL,'fixture-remote-001',NULL,NULL,'2026-12-23 09:01:00')"
db --database="$TARGET_SCHEMA" --execute "UPDATE op_rh_v2_portal_capture_operations SET estado='CONFIRMED',confirmed_at_utc='2026-12-23 09:01:00',id_raw_punch=9100,receipt_json='{\"synthetic\":true}' WHERE id=1"
db --database="$TARGET_SCHEMA" --execute "UPDATE op_rh_v2_portal_capture_challenges SET estado='CONSUMED',consumed_at_utc='2026-12-23 09:01:00' WHERE id=1"
db --database="$TARGET_SCHEMA" --execute "INSERT INTO op_rh_v2_portal_capture_audit (operation_id,actor_usuario_id,event_type,before_json,after_json,created_at_utc) VALUES (1,9002,'PUNCH_CONFIRMED','{}','{\"synthetic\":true}','2026-12-23 09:01:00')"
count_is "$TARGET_SCHEMA" "SELECT COUNT(*) FROM op_rh_v2_portal_capture_operations o JOIN op_rh_v2_portal_worker_identity i ON i.id=o.identity_id JOIN op_rh_v2_portal_remote_attendance_authorizations a ON a.identity_id=i.id WHERE o.id=1 AND o.estado='CONFIRMED' AND i.estado='ACTIVE' AND a.estado='ACTIVE' AND o.id_raw_punch=9100" 1

db --database="$TARGET_SCHEMA" --execute "INSERT INTO op_rh_v2_attendance_source_policy_versions (policy_ref,id_personal,workplace_id,policy_version,effective_from_local_date,source_mode,approved_by_user_id,approval_ref,reason,created_at_utc) VALUES (REPEAT('3',64),9011,9001,1,'2026-12-20','MIXED',9002,'fixture-approval-01','synthetic source completeness test','2026-12-23 00:00:00')"
db --database="$TARGET_SCHEMA" --execute "INSERT INTO op_rh_v2_source_completeness_evaluations (source_completeness_ref,input_fingerprint,source_policy_id,id_jornada_programada,id_personal,workplace_id,fecha_jornada_local,window_from_utc,window_to_utc,source_completeness_status,time_window_attribution,applicable_sources_json,reason_codes_json,source_evidence_json,manifest_digest,evaluated_at_utc) VALUES (REPEAT('4',64),REPEAT('5',64),1,8101,9011,9001,'2026-12-20','2026-12-20 00:00:00','2026-12-21 00:00:00','UNKNOWN','UNKNOWN','[\"BIOMETRIC\",\"REMOTE\"]','[\"SYNTHETIC\"]','{\"fixture\":true}',REPEAT('6',64),'2026-12-23 00:00:00')"
db --database="$TARGET_SCHEMA" --execute "INSERT INTO op_rh_v2_pareos_jornada (id,id_jornada_programada,id_personal,fecha_jornada_local,pair_state,source_completeness_ref,source_completeness_status,source_completeness_contract_version,time_window_attribution,applicable_sources_json) VALUES (8203,8101,9011,'2026-12-20','PAIRED',REPEAT('4',64),'UNKNOWN','synthetic-v1','UNKNOWN','[\"BIOMETRIC\",\"REMOTE\"]')"
db --database="$TARGET_SCHEMA" --execute "INSERT INTO op_rh_v2_calculos_jornada (id,id_jornada_programada,id_personal,fecha_jornada_local,calculation_state,source_completeness_ref,source_completeness_status,source_completeness_contract_version,time_window_attribution,estado_finalidad) VALUES (8303,8101,9011,'2026-12-20','REVIEW_REQUIRED',REPEAT('4',64),'UNKNOWN','synthetic-v1','UNKNOWN','REVIEW_REQUIRED')"
count_is "$TARGET_SCHEMA" "SELECT COUNT(*) FROM op_rh_v2_pareos_jornada p JOIN op_rh_v2_source_completeness_evaluations e ON e.source_completeness_ref=p.source_completeness_ref WHERE p.id=8203 AND p.time_window_attribution='UNKNOWN' AND e.time_window_attribution='UNKNOWN'" 1
count_is "$TARGET_SCHEMA" "SELECT COUNT(*) FROM op_rh_v2_calculos_jornada c JOIN op_rh_v2_source_completeness_evaluations e ON e.source_completeness_ref=c.source_completeness_ref WHERE c.id=8303 AND c.time_window_attribution='UNKNOWN' AND c.estado_finalidad='REVIEW_REQUIRED'" 1
expect_sql_rejected "$TARGET_SCHEMA" 'DELETE FROM op_rh_v2_attendance_source_policy_versions WHERE id=1' "$WORK/source-policy-immutable.log"
expect_sql_rejected "$TARGET_SCHEMA" 'UPDATE op_rh_v2_source_completeness_evaluations SET id=id WHERE id=1' "$WORK/source-completeness-immutable.log"
echo 'SYNTHETIC_CAPTURE_AND_COMPLETENESS_SQL=PASS'

db --execute "CREATE DATABASE release07_identity_resume CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci"
db --database=release07_identity_resume < "$ROOT/$RELEASE07_PKG/SYNTHETIC_BASE_FIXTURE.sql"
db --database=release07_identity_resume < "$ROOT/database/migrations/2026_12_17_000001_create_op_rh_v2_portal_worker_identity.sql"
run_p3 release07_identity_resume production --apply-core "$WORK/identity-resume.log"
grep -q 'APPLY_CORE=PASS' "$WORK/identity-resume.log"
grep -q '2026_12_17_000002_create_op_rh_v2_portal_remote_attendance_authorizations.sql' "$WORK/identity-resume.log"
count_is release07_identity_resume "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('op_rh_v2_portal_worker_identity','op_rh_v2_portal_worker_identity_audit','op_rh_v2_portal_remote_attendance_authorizations','op_rh_v2_portal_remote_attendance_authorization_audit')" 4
echo 'PORTAL3_IDENTITY_COMPLETE_AUTHORIZATION_ABSENT_RESUME=PASS'

for fk_name in fk_remote03_identity_audit_identity fk_remote03_identity_audit_actor; do
  schema="release07_missing_${fk_name#fk_remote03_identity_audit_}"
  db --execute "CREATE DATABASE \`$schema\` CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci"
  db --database="$schema" < "$ROOT/$RELEASE07_PKG/SYNTHETIC_BASE_FIXTURE.sql"
  db --database="$schema" < "$ROOT/database/migrations/2026_12_17_000001_create_op_rh_v2_portal_worker_identity.sql"
  db --database="$schema" --execute "ALTER TABLE op_rh_v2_portal_worker_identity_audit DROP FOREIGN KEY \`$fk_name\`"
  expect_p3_blocked "$schema" "$WORK/$schema.log"
  grep -q 'fk_shape:5 fk_rules:5' "$WORK/$schema.log"
done
echo 'PORTAL3_BOTH_IDENTITY_AUDIT_FKS_REQUIRED=PASS'

db --execute 'CREATE DATABASE release07_wrong_trigger CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci'
db --database=release07_wrong_trigger < "$ROOT/$RELEASE07_PKG/SYNTHETIC_BASE_FIXTURE.sql"
db --database=release07_wrong_trigger < "$ROOT/database/migrations/2026_12_17_000001_create_op_rh_v2_portal_worker_identity.sql"
db --database=release07_wrong_trigger --execute 'DROP TRIGGER trg_remote03_identity_before_delete'
db --database=release07_wrong_trigger --execute 'CREATE TRIGGER trg_remote03_identity_before_delete BEFORE DELETE ON op_rh_v2_portal_worker_identity FOR EACH ROW SET @release07_wrong_trigger=1'
expect_p3_blocked release07_wrong_trigger "$WORK/release07_wrong_trigger.log"
grep -q 'trigger_contract:6' "$WORK/release07_wrong_trigger.log"
echo 'PORTAL3_WRONG_TRIGGER_DEFINITION_BLOCKED=PASS'

# The two official postflights are read-only and select the explicit synthetic schema.
db --database="$TARGET_SCHEMA" < "$ROOT/$P3_PKG/POSTFLIGHT_READ_ONLY.sql" > "$WORK/portal3-postflight-sql.log"
db --database="$TARGET_SCHEMA" < "$ROOT/$RELEASE07_PKG/VERIFY_REMOTE_CORE_READ_ONLY.sql" > "$WORK/core-verify-sql.log"
"$PODMAN_BIN" exec "$DB_NAME" sh -c \
  'mariadb --defaults-extra-file=/run/release07.cnf --protocol=socket -uroot --batch --skip-column-names --raw --database=bd_admongas_v2_preprod < /portal3/docs/release/2026-12-29/PREPROD_FINAL_API_04/PREPROD_POSTFLIGHT_READ_ONLY.sql' \
  > "$WORK/api-postflight-sql.log"
grep -q "$TARGET_SCHEMA" "$WORK/portal3-postflight-sql.log"
grep -q "$TARGET_SCHEMA" "$WORK/core-verify-sql.log"
grep -q "$TARGET_SCHEMA" "$WORK/api-postflight-sql.log"
echo 'OFFICIAL_PREFLIGHT_POSTFLIGHT_SQL=PASS'

db --execute 'CREATE DATABASE release07_restore CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci'
if grep -q '^USE `bd_admongas_v2_preprod`;' "$WORK/synthetic-prechange.sql"; then
  sed 's/USE `bd_admongas_v2_preprod`;/USE `release07_restore`;/g' "$WORK/synthetic-prechange.sql" | db --database=release07_restore
else
  db --database=release07_restore < "$WORK/synthetic-prechange.sql"
fi
count_is release07_restore 'SELECT COUNT(*) FROM tb_usuarios' "$base_user_count"
count_is release07_restore 'SELECT COUNT(*) FROM op_rh_personal' "$base_worker_count"
count_is release07_restore 'SELECT COUNT(*) FROM op_rh_localidades' "$base_locality_count"
[[ $(raw_signature release07_restore) == "$base_raw_signature" ]]
[[ $(pair_signature release07_restore) == "$base_pair_signature" ]]
[[ $(calculation_signature release07_restore) == "$base_calculation_signature" ]]
[[ $(legacy_trigger_signature release07_restore) == "$base_trigger_signature" ]]
echo 'SYNTHETIC_BACKUP_RESTORE_INTEGRITY=PASS'

SUCCESS=1
echo 'FINAL07_JOINT_ISOLATED_MARIADB_RESULT=PASS'
