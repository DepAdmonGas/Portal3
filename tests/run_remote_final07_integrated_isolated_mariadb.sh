#!/usr/bin/env bash
set -Eeuo pipefail
umask 077

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PODMAN_BIN="${PODMAN_BIN:-podman}"
PHP_BIN="${PHP_BIN:-php}"
OWNER_UID="$(id -u)"
WORK="$(mktemp -d /tmp/remote-final07-test-XXXXXXXX)"
chmod 700 "$WORK"
DB_PASSWORD="$(openssl rand -hex 32)"
CONTAINER=""
SUCCESS=0

cleanup() {
  local status=$?
  if [[ -n "$CONTAINER" ]]; then "$PODMAN_BIN" rm -f "$CONTAINER" >/dev/null 2>&1 || true; fi
  if [[ "$SUCCESS" == 1 && "$WORK" =~ ^/tmp/remote-final07-test-[A-Za-z0-9]+$ \
    && "$(realpath "$WORK")" == "$WORK" && "$(stat -c %u "$WORK")" == "$OWNER_UID" ]]; then
    rm -rf -- "$WORK"
  else
    chmod 700 "$WORK" 2>/dev/null || true
    find "$WORK" -type f -exec chmod 600 {} + 2>/dev/null || true
    echo "SANITIZED_DIAGNOSTICS=$WORK" >&2
  fi
  return "$status"
}
trap cleanup EXIT INT TERM
trap 'status=$?; echo "RUNNER_FAILURE_EXIT=$status LINE=${BASH_LINENO[0]:-unknown}" >&2; exit "$status"' ERR

for command in "$PODMAN_BIN" "$PHP_BIN" openssl; do
  command -v "$command" >/dev/null || { echo "REQUIRED_COMMAND_MISSING=$command" >&2; exit 2; }
done
"$PHP_BIN" -m | rg -qi '^pdo_mysql$' || { echo 'REQUIRED_PHP_EXTENSION=pdo_mysql' >&2; exit 3; }
[[ "$("$PODMAN_BIN" info --format '{{.Host.Security.Rootless}}')" == true ]] || {
  echo 'ROOTLESS_PODMAN_REQUIRED=yes' >&2
  exit 4
}

read -r -a IMAGES <<< "${REMOTE_FINAL07_DB_IMAGES:-docker.io/library/mariadb:10.11.19 docker.io/library/mariadb:11.8.8}"
for image in "${IMAGES[@]}"; do
  "$PODMAN_BIN" image exists "$image" || { echo "ISOLATED_IMAGE_NOT_CACHED=$image" >&2; exit 5; }
  CONTAINER="remote-final07-$$-$RANDOM"
  "$PODMAN_BIN" run --detach --name "$CONTAINER" --hostname remote-final07-isolated \
    --publish 127.0.0.1::3306 --label io.portal3.remote-final07.isolated=yes \
    --env MARIADB_ROOT_PASSWORD="$DB_PASSWORD" --env MARIADB_ROOT_HOST=% \
    --env MARIADB_DATABASE=remote_final07_test "$image" --bind-address=0.0.0.0 >/dev/null

  [[ "$("$PODMAN_BIN" inspect --format '{{.HostConfig.NetworkMode}}' "$CONTAINER")" != host ]]
  [[ "$("$PODMAN_BIN" inspect --format '{{ index .Config.Labels "io.portal3.remote-final07.isolated" }}' "$CONTAINER")" == yes ]]
  published="$("$PODMAN_BIN" port "$CONTAINER" 3306/tcp | sed -n 's/.*:\([0-9][0-9]*\)$/\1/p' | head -n 1)"
  [[ "$published" =~ ^[0-9]{1,5}$ ]] || { echo 'LOOPBACK_DB_PORT_RESOLUTION=failed' >&2; exit 6; }

  ready=0
  for _ in $(seq 1 180); do
    if "$PODMAN_BIN" exec --env MYSQL_PWD="$DB_PASSWORD" "$CONTAINER" mariadb \
      --no-defaults --protocol=TCP -h127.0.0.1 -uroot -N -B -e 'SELECT 1' >/dev/null 2>&1; then
      ready=1
      break
    fi
    sleep 0.25
  done
  [[ "$ready" == 1 ]] || {
    "$PODMAN_BIN" logs --tail 60 "$CONTAINER" > "$WORK/startup.log" 2>&1
    chmod 600 "$WORK/startup.log"
    echo 'ISOLATED_MARIADB_STARTUP=failed; sanitized diagnostics retained' >&2
    exit 7
  }
  identity="$("$PODMAN_BIN" exec --env MYSQL_PWD="$DB_PASSWORD" "$CONTAINER" mariadb \
    --no-defaults --protocol=TCP -h127.0.0.1 -uroot -D remote_final07_test -N -B \
    -e 'SELECT @@hostname, VERSION(), DATABASE()')"
  [[ "$identity" == remote-final07-isolated*'MariaDB'*'remote_final07_test' ]] || {
    echo 'ISOLATED_MARIADB_IDENTITY=unexpected' >&2
    exit 8
  }
  echo "ISOLATED_MARIADB_IMAGE=$image IDENTITY=$identity"

  import_sql() {
    local sql_file="$1"
    "$PODMAN_BIN" exec -i --env MYSQL_PWD="$DB_PASSWORD" "$CONTAINER" mariadb \
      --no-defaults --protocol=TCP -h127.0.0.1 -uroot -D remote_final07_test < "$sql_file"
  }
  import_sql "$ROOT/tests/fixtures/remote_simplify05_schedule_base_schema.sql"
  import_sql "$ROOT/tests/fixtures/remote_final07_integrated_extension.sql"
  import_sql "$ROOT/database/migrations/2026_12_17_000001_create_op_rh_v2_portal_worker_identity.sql"
  import_sql "$ROOT/database/migrations/2026_12_17_000002_create_op_rh_v2_portal_remote_attendance_authorizations.sql"

  test_log="$WORK/${image##*/}.test.log"
  if ! DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT="$published" DB_DATABASE=remote_final07_test \
    DB_USERNAME=root DB_PASSWORD="$DB_PASSWORD" APP_ENV=testing CHECADOR_ADVANCED_DEMO_ENABLED=0 \
    "$PHP_BIN" "$ROOT/tests/remote_final07_integrated_mariadb_regression.php" > "$test_log" 2>&1; then
    chmod 600 "$test_log"
    # The permanent test log contains assertion labels only; do not print connection data.
    sed -n '/^PASS /p; /^FAIL /p; /^DIAGNOSTIC /p; /^INTEGRATED_REMOTE_FINAL07=/p; /^EFFECTIVE_SUNDAY=/p' "$test_log" >&2
    echo 'INTEGRATED_TEST_FAILED=sanitized diagnostics retained' >&2
    exit 9
  fi
  chmod 600 "$test_log"
  cat "$test_log"
  [[ "$(tail -n 2 "$test_log" | head -n 1)" =~ ^INTEGRATED_REMOTE_FINAL07=[0-9]+\ PASS\ /\ 0\ FAIL$ ]] || exit 10

  "$PODMAN_BIN" rm -f "$CONTAINER" >/dev/null
  CONTAINER=""
done

SUCCESS=1
echo 'REMOTE_FINAL07_INTEGRATED_MARIADB=PASS'
