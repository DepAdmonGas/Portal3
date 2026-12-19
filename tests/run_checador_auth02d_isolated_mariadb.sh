#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
API_ROOT="${AUTH02B_API_ROOT:-$(dirname "$ROOT")/portal-api-v.1.0.1}"
MIGRATION="$API_ROOT/migraciones/v2/2026_12_11_000001_create_m06_station_responsibility_persistence.sql"
BASELINE="$ROOT/tests/fixtures/checador_auth02b_legacy_schema.sql"
IMAGE="${AUTH02D_MARIADB_IMAGE:-mariadb:10.11.19}"
PORT="$(shuf -i 35101-35999 -n 1)"
NAME="checador-auth02d-$(printf '%x' "$RANDOM")-$$"
HTTP_PORT="$(shuf -i 36101-36999 -n 1)"
HTTP_SERVER_PID=""

[[ -f "$MIGRATION" ]] || { echo "AUTH-02B API migration not found: $MIGRATION" >&2; exit 2; }
[[ -f "$BASELINE" ]] || { echo "AUTH-02B fixture not found: $BASELINE" >&2; exit 2; }

# Re-run the certified predecessors on their own disposable containers first.
bash "$ROOT/tests/run_checador_auth02c_isolated_mariadb.sh"
export AUTH02D_B_REGRESSION_PASS=1
export AUTH02D_C_REGRESSION_PASS=1
php "$ROOT/tests/checador_m06_sql_incidence_regression.php"
export AUTH02D_M06_REGRESSION_PASS=1
bash "$ROOT/tests/run_checador_auth02d_php_compatibility_lint.sh"
export AUTH02D_PHP_LINT_PASS=1

cleanup() {
  local status=$?
  if [[ $status -ne 0 ]]; then podman logs "$NAME" >&2 2>/dev/null || true; fi
  if [[ -n "$HTTP_SERVER_PID" ]]; then kill "$HTTP_SERVER_PID" >/dev/null 2>&1 || true; wait "$HTTP_SERVER_PID" >/dev/null 2>&1 || true; fi
  podman stop "$NAME" >/dev/null 2>&1 || true
}
trap cleanup EXIT

podman run --detach --rm --name "$NAME" \
  --publish "127.0.0.1:${PORT}:3306" \
  --env MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=1 \
  --env MARIADB_ROOT_HOST='%' \
  --env MARIADB_DATABASE=auth02d_bootstrap \
  "$IMAGE" --character-set-server=utf8mb4 --collation-server=utf8mb4_unicode_ci >/dev/null

ready=0
for _ in $(seq 1 150); do
  if mariadb-admin --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot ping >/dev/null 2>&1; then ready=1; break; fi
  sleep 0.2
done
[[ "$ready" == 1 ]] || { echo "MariaDB 10.11.19 disposable instance did not become ready" >&2; exit 1; }

server_version="$(mariadb --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot -N -e 'SELECT VERSION()')"
[[ "$server_version" == 10.11.19* ]] || { echo "Expected MariaDB 10.11.19; got $server_version" >&2; exit 1; }
echo "ISOLATED_MARIADB_VERSION: $server_version"

mariadb --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot \
  -e 'CREATE DATABASE auth02d_upgrade CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
mariadb --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot auth02d_upgrade < "$BASELINE"
mariadb --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot auth02d_upgrade < "$MIGRATION"

export APP_ENV=test
export CHECADOR_AUTH02D_ISOLATED_MARIADB=1
export DB_CONNECTION=mysql
export DB_HOST=127.0.0.1
export DB_PORT="$PORT"
export DB_DATABASE=auth02d_upgrade
export DB_USERNAME=root
export DB_PASSWORD=''
PHP_CLI_SERVER_WORKERS=8 php -S "127.0.0.1:${HTTP_PORT}" "$ROOT/tests/fixtures/checador_auth02d_acl_controller_router.php" >/tmp/checador-auth02d-controller-"$$".log 2>&1 &
HTTP_SERVER_PID=$!
export AUTH02D_CONTROLLER_URL="http://127.0.0.1:${HTTP_PORT}"
http_ready=0
for _ in $(seq 1 100); do
  if curl --silent --output /dev/null --max-time 1 "$AUTH02D_CONTROLLER_URL/?action=unknown"; then http_ready=1; break; fi
  sleep 0.1
done
[[ "$http_ready" == 1 ]] || { echo "AUTH-02D isolated controller endpoint did not start" >&2; exit 1; }
php "$ROOT/tests/checador_auth02d_publication_mariadb_regression.php"
