#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
API_ROOT="${AUTH02B_API_ROOT:-$(dirname "$ROOT")/portal-api-v.1.0.1}"
MIGRATION="$API_ROOT/migraciones/v2/2026_12_11_000001_create_m06_station_responsibility_persistence.sql"
BASELINE="$ROOT/tests/fixtures/checador_auth02b_legacy_schema.sql"
IMAGE="${AUTH02C_MARIADB_IMAGE:-mariadb:10.11.19}"
PORT="$(shuf -i 34101-34999 -n 1)"
NAME="checador-auth02c-$(printf '%x' "$RANDOM")-$$"

[[ -f "$MIGRATION" ]] || { echo "AUTH-02B API migration not found: $MIGRATION" >&2; exit 2; }
[[ -f "$BASELINE" ]] || { echo "AUTH-02B baseline fixture not found: $BASELINE" >&2; exit 2; }

# R45 requires the certified migration and persistence regression on its own
# disposable container. This script does not inspect or stop other containers.
bash "$ROOT/tests/run_checador_auth02b_isolated_mariadb.sh"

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
  --env MARIADB_DATABASE=auth02c_bootstrap \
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

mariadb --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot \
  -e 'CREATE DATABASE auth02c_upgrade CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
mariadb --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot auth02c_upgrade < "$BASELINE"
mariadb --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot auth02c_upgrade < "$MIGRATION"

export APP_ENV=test
export CHECADOR_AUTH02C_ISOLATED_MARIADB=1
export CHECADOR_AUTH02B_REGRESSION_PASS=1
export DB_CONNECTION=mysql
export DB_HOST=127.0.0.1
export DB_PORT="$PORT"
export DB_DATABASE=auth02c_upgrade
export DB_USERNAME=root
export DB_PASSWORD=''
php "$ROOT/tests/checador_auth02c_resolver_mariadb_regression.php"
