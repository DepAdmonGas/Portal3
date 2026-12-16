#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
API_ROOT="${AUTH02B_API_ROOT:-$(dirname "$ROOT")/portal-api-v.1.0.1}"
MIGRATION="$API_ROOT/migraciones/v2/2026_12_11_000001_create_m06_station_responsibility_persistence.sql"
BASELINE="$ROOT/tests/fixtures/checador_auth02b_legacy_schema.sql"
IMAGE="${AUTH02B_MARIADB_IMAGE:-mariadb:10.11.19}"
PORT="$(shuf -i 33101-33999 -n 1)"
NAME="checador-auth02b-$(printf '%x' "$RANDOM")-$$"

[[ -f "$MIGRATION" ]] || { echo "AUTH-02B API migration not found: $MIGRATION" >&2; exit 2; }
[[ -f "$BASELINE" ]] || { echo "AUTH-02B baseline fixture not found: $BASELINE" >&2; exit 2; }

cleanup() {
  local status=$?
  if [[ $status -ne 0 ]]; then podman logs "$NAME" >&2 2>/dev/null || true; fi
  podman stop "$NAME" >/dev/null 2>&1 || true
}
trap cleanup EXIT

podman run --detach --rm --name "$NAME" \
  --publish "127.0.0.1:${PORT}:3306" \
  --env MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=1 \
  --env MARIADB_ROOT_HOST='%' \
  --env MARIADB_DATABASE=auth02b_bootstrap \
  "$IMAGE" --character-set-server=utf8mb4 --collation-server=utf8mb4_unicode_ci >/dev/null

ready=0
for _ in $(seq 1 150); do
  if mariadb-admin --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot ping >/dev/null 2>&1; then ready=1; break; fi
  sleep 0.2
done
[[ "$ready" == 1 ]] || { echo "MariaDB did not become ready" >&2; exit 1; }

server_version="$(mariadb --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot -N -e 'SELECT VERSION()')"
[[ "$server_version" == 10.11.19* ]] || { echo "Expected MariaDB 10.11.19; got $server_version" >&2; exit 1; }
echo "ISOLATED_MARIADB_VERSION: $server_version"

for database in auth02b_clean auth02b_upgrade; do
  mariadb --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot \
    -e "CREATE DATABASE $database CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
  mariadb --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot "$database" < "$BASELINE"
done

# Clean install baseline: retain institutional catalogs, remove all operational fixture rows.
mariadb --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot auth02b_clean <<'SQL'
DELETE FROM op_rh_v2_marcaciones_crudas;
DELETE FROM op_rh_v2_incidencias_revisiones;
DELETE FROM op_rh_v2_incidencias_maestro;
DELETE FROM op_rh_v2_attendance_policy_versions;
DELETE FROM op_rh_v2_permission_grants;
SQL

grants_before="$(mariadb --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot auth02b_upgrade -N -e 'SELECT COUNT(*) FROM op_rh_v2_permission_grants')"
for database in auth02b_clean auth02b_upgrade; do
  mariadb --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot "$database" < "$MIGRATION"
done
grants_after="$(mariadb --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot auth02b_upgrade -N -e 'SELECT COUNT(*) FROM op_rh_v2_permission_grants')"
[[ "$grants_before" == "$grants_after" ]] || { echo 'AUTH-02B migration changed permission grant rows' >&2; exit 1; }
echo 'B01 PASS — migration installs on clean synthetic base schema'

clean_tables="$(mariadb --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot auth02b_clean -N -e \
  "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE 'op_rh_v2_m06_%'")"
clean_rows="$(mariadb --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot auth02b_clean -N -e \
  "SELECT (SELECT COUNT(*) FROM op_rh_v2_m06_responsibility_versions) + (SELECT COUNT(*) FROM op_rh_v2_m06_authorization_evidence)")"
[[ "$clean_tables" -ge 8 && "$clean_rows" == 0 ]] || { echo 'Clean migration seeded unexpected rows or omitted tables' >&2; exit 1; }
echo 'B01a PASS — clean migration creates no responsibility or authorization evidence rows'

historical="$(mariadb --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot auth02b_upgrade -N -e \
  "SELECT COUNT(*) FROM op_rh_v2_incidencias_revisiones WHERE id=1 AND estado_revision='PENDING_APPROVAL' AND id_m06_responsibility_version IS NULL AND modalidad_autorizacion_m06 IS NULL AND id_m06_authorization_evidence IS NULL")"
[[ "$historical" == 1 ]] || { echo 'Historical revision changed during additive migration' >&2; exit 1; }
echo 'B02 PASS — upgrade retains the existing NULL-provenance revision'

export APP_ENV=test
export CHECADOR_ADVANCED_DEMO_ENABLED=0
export CHECADOR_AUTH02B_ISOLATED_MARIADB=1
export DB_CONNECTION=mysql
export DB_HOST=127.0.0.1
export DB_PORT="$PORT"
export DB_DATABASE=auth02b_upgrade
export DB_USERNAME=root
export DB_PASSWORD=''
php "$ROOT/tests/checador_auth02b_mariadb_regression.php"
