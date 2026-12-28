#!/usr/bin/env bash
set -Eeuo pipefail
umask 077
ROOT=$(cd "$(dirname "$0")/.." && pwd -P)
PODMAN_BIN=${PODMAN_BIN:-podman}
IMAGE=${FINAL06_DB_IMAGE:-docker.io/library/mariadb:10.11.19}
OWNER_UID=$(id -u)
WORK=$(mktemp -d /tmp/portal3-final06-db-XXXXXXXX)
chmod 700 "$WORK"
DB_PASSWORD=$(openssl rand -hex 24)
DB_NAME=portal3-final06-$$-$RANDOM
SUCCESS=0
cleanup() {
  status=$?
  "$PODMAN_BIN" rm -f "$DB_NAME" >/dev/null 2>&1 || true
  if [[ $SUCCESS == 1 && $WORK == /tmp/portal3-final06-db-* && $(stat -c %u "$WORK") == "$OWNER_UID" ]]; then rm -rf -- "$WORK"; else printf 'DIAGNOSTICS_RETAINED=%s\n' "$WORK" >&2; fi
  return "$status"
}
trap cleanup EXIT INT TERM
trap 'rc=$?; printf "FAILED_COMMAND=%s (exit %s)\n" "$BASH_COMMAND" "$rc" >&2; exit "$rc"' ERR
for tool in "$PODMAN_BIN" openssl sha256sum; do command -v "$tool" >/dev/null 2>&1 || { echo "Missing command: $tool" >&2; exit 2; }; done
"$PODMAN_BIN" image exists "$IMAGE" || { echo "Cached image missing: $IMAGE (no pull attempted)." >&2; exit 3; }
[[ $("$PODMAN_BIN" info --format '{{.Host.Security.Rootless}}') == true ]] || { echo 'Rootless Podman required.' >&2; exit 4; }
"$PODMAN_BIN" run --detach --name "$DB_NAME" --network=none --hostname=portal3-final06-test \
  --label io.portal3.final06-isolated=yes --env MARIADB_ROOT_PASSWORD="$DB_PASSWORD" \
  --env MARIADB_DATABASE=release06_bootstrap "$IMAGE" --bind-address=127.0.0.1 >/dev/null
ready=0
for _ in $(seq 1 180); do
  if "$PODMAN_BIN" exec --env MYSQL_PWD="$DB_PASSWORD" "$DB_NAME" mariadb --no-defaults --protocol=socket -uroot -N -B -e 'SELECT 1' >/dev/null 2>&1; then ready=1; break; fi
  sleep 0.25
done
[[ $ready == 1 ]] || { "$PODMAN_BIN" logs --tail 80 "$DB_NAME" > "$WORK/startup.log" 2>&1; exit 5; }
"$PODMAN_BIN" exec --env FINAL06_TEST_PASSWORD="$DB_PASSWORD" "$DB_NAME" bash -c \
  'umask 077; printf "[client]\\nuser=root\\npassword=%s\\n" "$FINAL06_TEST_PASSWORD" > /run/release06.cnf; chmod 600 /run/release06.cnf; unset FINAL06_TEST_PASSWORD'
PKG=docs/release/2026-12-29/PREPROD_FINAL_PORTAL3_06
"$PODMAN_BIN" exec "$DB_NAME" mkdir -p "/portal3/$PKG" /portal3/database/migrations
"$PODMAN_BIN" cp "$ROOT/$PKG/." "$DB_NAME:/portal3/$PKG/"
for migration in \
  2026_12_17_000001_create_op_rh_v2_portal_worker_identity.sql \
  2026_12_17_000002_create_op_rh_v2_portal_remote_attendance_authorizations.sql \
  2026_12_18_000002_create_op_rh_v2_portal_limited_accounts.sql; do
  "$PODMAN_BIN" cp "$ROOT/database/migrations/$migration" "$DB_NAME:/portal3/database/migrations/$migration"
done
identity=$("$PODMAN_BIN" exec --env MYSQL_PWD="$DB_PASSWORD" "$DB_NAME" mariadb --no-defaults --protocol=socket -uroot -N -B -e 'SELECT @@hostname,VERSION(),@@skip_networking')
[[ $identity == portal3-final06-test$'\t'*MariaDB* ]] || { echo 'Wrong disposable database identity.' >&2; exit 6; }
[[ $("$PODMAN_BIN" inspect --format '{{.HostConfig.NetworkMode}}' "$DB_NAME") == none ]]
[[ $("$PODMAN_BIN" inspect --format '{{ index .Config.Labels "io.portal3.final06-isolated" }}' "$DB_NAME") == yes ]]
printf 'ISOLATED_DATABASE=%s\nISOLATED_DATABASE_IDENTITY=%s\n' "$IMAGE" "$identity"
db() { "$PODMAN_BIN" exec -i "$DB_NAME" mariadb --defaults-extra-file=/run/release06.cnf --protocol=socket -uroot --batch --skip-column-names --raw "$@"; }
create_schema() {
  name=$1
  db --execute "CREATE DATABASE \`$name\` CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci"
  db --database="$name" < "$ROOT/tests/fixtures/portal3_release06_base_schema.sql"
}
run_wrapper() {
  schema=$1 action=$2 out=$3
  "$PODMAN_BIN" exec "$DB_NAME" bash /portal3/docs/release/2026-12-29/PREPROD_FINAL_PORTAL3_06/APPLY_MANUAL.sh \
    --defaults-extra-file /run/release06.cnf --environment production --schema "$schema" "$action" --confirm-schema "$schema" > "$out" 2>&1
}
expect_blocked() {
  if run_wrapper "$1" "$2" "$3"; then echo "Expected block did not happen: $1 $2" >&2; return 1; fi
  grep -q 'BLOQUEADO:' "$3"
}
expect_sql_rejected() {
  local_schema=$1 query=$2 out=$3
  if db --database="$local_schema" --execute "$query" > "$out" 2>&1; then
    echo "Expected SQL invariant rejection did not occur in $local_schema." >&2
    return 1
  fi
}
count_is() {
  actual=$(db --database="$1" --execute "$2")
  [[ $actual == "$3" ]] || { printf 'Expected %s, got %s in %s\n' "$3" "$actual" "$1" >&2; return 1; }
}

create_schema release06_clean
"$PODMAN_BIN" exec "$DB_NAME" bash /portal3/docs/release/2026-12-29/PREPROD_FINAL_PORTAL3_06/APPLY_MANUAL.sh \
  --defaults-extra-file /run/release06.cnf --environment production --schema release06_clean --preflight > "$WORK/preflight.log" 2>&1
grep -q 'PREFLIGHT=PASS' "$WORK/preflight.log"
run_wrapper release06_clean --apply-core "$WORK/core.log"
grep -q 'APPLY_CORE=PASS' "$WORK/core.log"
count_is release06_clean "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND ENGINE='InnoDB' AND TABLE_NAME IN ('op_rh_v2_portal_worker_identity','op_rh_v2_portal_worker_identity_audit','op_rh_v2_portal_remote_attendance_authorizations','op_rh_v2_portal_remote_attendance_authorization_audit')" 4
count_is release06_clean "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND (TRIGGER_NAME LIKE 'trg_remote03_identity_%' OR TRIGGER_NAME LIKE 'trg_remote04_%')" 14
count_is release06_clean "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tb_usuarios' AND COLUMN_NAME='portal_access_profile'" 0
run_wrapper release06_clean --apply-core "$WORK/core-repeat.log"
! grep -q '^APLICANDO=' "$WORK/core-repeat.log"
run_wrapper release06_clean --apply-limited "$WORK/limited.log"
grep -q 'APPLY_LIMITED=PASS' "$WORK/limited.log"
count_is release06_clean "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND ENGINE='InnoDB' AND TABLE_NAME IN ('op_rh_v2_portal_limited_account','op_rh_v2_portal_limited_account_audit')" 2
count_is release06_clean "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME LIKE 'trg_remote03_limited_%'" 7
run_wrapper release06_clean --apply-limited "$WORK/limited-repeat.log"
! grep -q '^APLICANDO=' "$WORK/limited-repeat.log"
db --database=release06_clean < "$ROOT/docs/release/2026-12-29/PREPROD_FINAL_PORTAL3_06/PREPROD_PREFLIGHT_READ_ONLY.sql" > "$WORK/preflight-sql.log"
db --database=release06_clean < "$ROOT/docs/release/2026-12-29/PREPROD_FINAL_PORTAL3_06/POSTFLIGHT_READ_ONLY.sql" > "$WORK/postflight-sql.log"
grep -q 'release06_clean' "$WORK/preflight-sql.log"
grep -q 'CORE TABLE DATA COUNTS' "$WORK/postflight-sql.log"
echo 'CLEAN_BASE_CORE_LIMITED_IDEMPOTENCY=PASS'

create_schema release06_history
db --database=release06_history < "$ROOT/tests/fixtures/portal3_release06_historical_data.sql"
run_wrapper release06_history --apply-core "$WORK/history-core.log"
run_wrapper release06_history --apply-limited "$WORK/history-limited.log"
count_is release06_history 'SELECT COUNT(*) FROM tb_usuarios' 2
count_is release06_history 'SELECT COUNT(*) FROM op_rh_personal' 2
count_is release06_history 'SELECT COUNT(*) FROM op_rh_personal_localidad_version' 1
count_is release06_history 'SELECT COUNT(*) FROM op_rh_v2_permission_grants' 1
count_is release06_history "SELECT COUNT(*) FROM tb_usuarios WHERE portal_access_profile='STANDARD'" 2
count_is release06_history "SELECT COUNT(*) FROM tb_usuarios WHERE id=9401 AND fecha_nacimiento='1992-02-02' AND portal_access_profile='STANDARD'" 1
count_is release06_history 'SELECT COUNT(*) FROM op_rh_v2_portal_worker_identity' 0
count_is release06_history 'SELECT COUNT(*) FROM op_rh_v2_portal_remote_attendance_authorizations' 0
count_is release06_history 'SELECT COUNT(*) FROM op_rh_v2_portal_limited_account' 0
echo 'HISTORICAL_ROWS_COLLATIONS_NO_BACKFILL=PASS'

# The installed identity/authorization triggers preserve active uniqueness, validity,
# overlap prevention, revocation history, and immutable audit rows.
db --database=release06_history --execute "INSERT INTO op_rh_v2_portal_worker_identity (id_usuario,id_personal,valido_desde_utc,valido_hasta_utc,estado,asignado_por_usuario_id,motivo,autorizacion_json,creado_at_utc) VALUES (9401,9411,'2026-12-23 00:00:00','2026-12-24 00:00:00','ACTIVE',9402,'synthetic identity test','{}','2026-12-23 00:00:00')"
expect_sql_rejected release06_history "INSERT INTO op_rh_v2_portal_worker_identity (id_usuario,id_personal,valido_desde_utc,valido_hasta_utc,estado,asignado_por_usuario_id,motivo,autorizacion_json,creado_at_utc) VALUES (9401,9412,'2026-12-24 00:00:00','2026-12-25 00:00:00','ACTIVE',9402,'duplicate active user test','{}','2026-12-23 00:00:00')" "$WORK/duplicate-active-user.log"
expect_sql_rejected release06_history "INSERT INTO op_rh_v2_portal_worker_identity (id_usuario,id_personal,valido_desde_utc,valido_hasta_utc,estado,asignado_por_usuario_id,motivo,autorizacion_json,creado_at_utc) VALUES (9402,9411,'2026-12-24 00:00:00','2026-12-25 00:00:00','ACTIVE',9401,'duplicate active worker test','{}','2026-12-23 00:00:00')" "$WORK/duplicate-active-worker.log"
expect_sql_rejected release06_history "INSERT INTO op_rh_v2_portal_worker_identity (id_usuario,id_personal,valido_desde_utc,valido_hasta_utc,estado,asignado_por_usuario_id,motivo,autorizacion_json,creado_at_utc) VALUES (9402,9412,'2026-12-24 00:00:00','2026-12-24 00:00:00','ACTIVE',9401,'invalid validity test','{}','2026-12-23 00:00:00')" "$WORK/invalid-validity.log"
count_is release06_history 'SELECT COUNT(*) FROM op_rh_v2_portal_worker_identity_audit' 1
db --database=release06_history --execute "INSERT INTO op_rh_v2_portal_remote_attendance_authorizations (identity_id,workplace_id,estado,valido_desde_utc,valido_hasta_utc,autorizado_por_usuario_id,motivo,permission_key,autorizacion_json,creado_at_utc) VALUES (1,4,'ACTIVE','2026-12-23 00:00:00','2026-12-24 00:00:00',9402,'synthetic authorization test','checador.asistencia.remota.administrar','{}','2026-12-23 00:00:00')"
expect_sql_rejected release06_history "INSERT INTO op_rh_v2_portal_remote_attendance_authorizations (identity_id,workplace_id,estado,valido_desde_utc,valido_hasta_utc,autorizado_por_usuario_id,motivo,permission_key,autorizacion_json,creado_at_utc) VALUES (1,4,'ACTIVE','2026-12-23 12:00:00','2026-12-24 00:00:00',9402,'synthetic overlapping authorization','checador.asistencia.remota.administrar','{}','2026-12-23 00:00:00')" "$WORK/overlapping-authorization.log"
db --database=release06_history --execute "INSERT INTO op_rh_v2_portal_remote_attendance_authorizations (identity_id,workplace_id,estado,valido_desde_utc,valido_hasta_utc,autorizado_por_usuario_id,motivo,permission_key,autorizacion_json,creado_at_utc) VALUES (1,4,'ACTIVE','2026-12-24 00:00:00','2026-12-25 00:00:00',9402,'synthetic scheduled authorization','checador.asistencia.remota.administrar','{}','2026-12-23 00:00:00')"
expect_sql_rejected release06_history 'DELETE FROM op_rh_v2_portal_worker_identity_audit WHERE id=1' "$WORK/identity-audit-immutable.log"
expect_sql_rejected release06_history 'DELETE FROM op_rh_v2_portal_remote_attendance_authorization_audit WHERE id=1' "$WORK/authorization-audit-immutable.log"
db --database=release06_history --execute "UPDATE op_rh_v2_portal_remote_attendance_authorizations SET estado='REVOKED',revocado_por_usuario_id=9402,revocado_at_utc='2026-12-23 01:00:00',motivo_revocacion='synthetic revoke test',autorizacion_revocacion_json='{}' WHERE identity_id=1 AND estado='ACTIVE'"
count_is release06_history 'SELECT COUNT(*) FROM op_rh_v2_portal_remote_attendance_authorization_audit' 4
db --database=release06_history --execute "UPDATE op_rh_v2_portal_worker_identity SET estado='REVOKED',revocado_por_usuario_id=9402,revocado_at_utc='2026-12-23 02:00:00',motivo_revocacion='synthetic identity revoke',autorizacion_revocacion_json='{}' WHERE id=1"
db --database=release06_history --execute "INSERT INTO op_rh_v2_portal_worker_identity (id_usuario,id_personal,valido_desde_utc,valido_hasta_utc,estado,asignado_por_usuario_id,motivo,autorizacion_json,creado_at_utc) VALUES (9401,9412,'2026-12-24 00:00:00',NULL,'ACTIVE',9402,'synthetic replacement link','{}','2026-12-23 03:00:00')"
count_is release06_history 'SELECT COUNT(*) FROM op_rh_v2_portal_worker_identity' 2
count_is release06_history "SELECT COUNT(*) FROM op_rh_v2_portal_worker_identity WHERE estado='ACTIVE'" 1
count_is release06_history 'SELECT COUNT(*) FROM op_rh_v2_portal_worker_identity_audit' 3
echo 'IDENTITY_AUTHORIZATION_INVARIANTS=PASS'

create_schema release06_missing_parent
db --database=release06_missing_parent --execute 'DROP TABLE op_rh_localidades'
expect_blocked release06_missing_parent --apply-core "$WORK/missing-parent.log"
count_is release06_missing_parent "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('op_rh_v2_portal_worker_identity','op_rh_v2_portal_remote_attendance_authorizations')" 0
echo 'MISSING_DEPENDENCY_BLOCKED_BEFORE_DDL=PASS'

create_schema release06_resume
db --database=release06_resume < "$ROOT/database/migrations/2026_12_17_000001_create_op_rh_v2_portal_worker_identity.sql"
run_wrapper release06_resume --apply-core "$WORK/resume.log"
grep -q 'APPLY_CORE=PASS' "$WORK/resume.log"
grep -q '2026_12_17_000002_create_op_rh_v2_portal_remote_attendance_authorizations.sql' "$WORK/resume.log"
count_is release06_resume "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('op_rh_v2_portal_worker_identity','op_rh_v2_portal_worker_identity_audit','op_rh_v2_portal_remote_attendance_authorizations','op_rh_v2_portal_remote_attendance_authorization_audit')" 4
echo 'CONTROLLED_CORE_RESUME=PASS'

create_schema release06_partial
db --database=release06_partial < "$ROOT/database/migrations/2026_12_17_000001_create_op_rh_v2_portal_worker_identity.sql"
db --database=release06_partial --execute 'DROP TRIGGER trg_remote03_identity_before_delete'
expect_blocked release06_partial --apply-core "$WORK/partial-core.log"
count_is release06_partial "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('op_rh_v2_portal_remote_attendance_authorizations','op_rh_v2_portal_remote_attendance_authorization_audit')" 0
echo 'PARTIAL_CORE_DDL_BLOCKED=PASS'

create_schema release06_partial_limited
db --database=release06_partial_limited --execute "ALTER TABLE tb_usuarios ADD COLUMN portal_access_profile ENUM('STANDARD','ATTENDANCE_LIMITED') NOT NULL DEFAULT 'STANDARD'"
expect_blocked release06_partial_limited --apply-core "$WORK/partial-limited.log"
echo 'PARTIAL_LIMITED_DDL_BLOCKED=PASS'
SUCCESS=1
echo 'FINAL06_ISOLATED_MARIADB_RESULT=PASS'
