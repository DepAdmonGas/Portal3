#!/usr/bin/env bash
set -Eeuo pipefail
umask 077

ROOT="$(cd "$(dirname "$0")/.." && pwd -P)"
PHP_BIN=${PHP_BIN-php}
MARIADB_BIN=${MARIADB_BIN-mariadb}
MARIADBD_BIN=${MARIADBD_BIN-mariadbd}
INSTALL_DB_BIN=${INSTALL_DB_BIN-mariadb-install-db}
OWNER_UID="$(id -u)"
WORK="$(mktemp -d /tmp/remote-final07-native-XXXXXXXX)"
chmod 700 "$WORK"
WORK="$(realpath "$WORK")"
DATADIR="$WORK/datadir"
SOCKET="$WORK/mariadb.sock"
PIDFILE="$WORK/mariadbd.pid"
SERVER_LOG="$WORK/mariadbd.log"
SERVER_PID=""
SUCCESS=0
DB_PASSWORD="$(openssl rand -hex 32)"
DB_PORT="$(python3 -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1",0)); print(s.getsockname()[1]); s.close()')"

cleanup() {
  local status=$?
  if [[ -n "$SERVER_PID" ]] && kill -0 "$SERVER_PID" 2>/dev/null; then
    kill "$SERVER_PID" 2>/dev/null || true
    for _ in $(seq 1 40); do
      kill -0 "$SERVER_PID" 2>/dev/null || break
      sleep 0.1
    done
    kill -9 "$SERVER_PID" 2>/dev/null || true
    wait "$SERVER_PID" 2>/dev/null || true
  fi
  if [[ "$SUCCESS" == 1 && "$WORK" == /tmp/remote-final07-native-* \
    && "$(realpath "$WORK")" == "$WORK" && "$(stat -c %u "$WORK")" == "$OWNER_UID" ]]; then
    rm -rf -- "$WORK"
  else
    chmod 700 "$WORK" 2>/dev/null || true
    find "$WORK" -type f -exec chmod 600 {} + 2>/dev/null || true
    echo 'SANITIZED_DIAGNOSTICS_RETAINED=yes' >&2
  fi
  return "$status"
}
trap cleanup EXIT INT TERM
trap 'status=$?; echo "RUNNER_FAILURE_EXIT=$status" >&2; exit "$status"' ERR

for command in "$PHP_BIN" "$MARIADB_BIN" "$MARIADBD_BIN" "$INSTALL_DB_BIN" openssl python3 realpath; do
  command -v "$command" >/dev/null || { echo "REQUIRED_COMMAND_MISSING=$command" >&2; exit 2; }
done
"$PHP_BIN" -m | rg -qi '^pdo_mysql$' || { echo 'REQUIRED_PHP_EXTENSION=pdo_mysql' >&2; exit 3; }
[[ "$DB_PORT" =~ ^[0-9]{1,5}$ ]] && (( DB_PORT > 0 && DB_PORT < 65536 )) || {
  echo 'LOOPBACK_DB_PORT_RESOLUTION=failed' >&2
  exit 4
}
[[ "$WORK" == /tmp/remote-final07-native-* \
  && "$(stat -c %u "$WORK")" == "$OWNER_UID" && -z "$(find "$WORK" -mindepth 1 -maxdepth 1 -print -quit)" ]] || {
  echo 'ISOLATED_TEMP_DIRECTORY_PREFLIGHT=failed' >&2
  exit 5
}
if tr '\0' '\n' < "/proc/$$/cmdline" | rg -F "$WORK" >/dev/null; then
  echo 'ISOLATED_TEMP_DIRECTORY_COLLISION=failed' >&2
  exit 6
fi

mkdir -m 700 "$DATADIR"
[[ ! -e "$SOCKET" && ! -e "$PIDFILE" ]] || { echo 'ISOLATED_SOCKET_PREFLIGHT=failed' >&2; exit 7; }
"$INSTALL_DB_BIN" --no-defaults --datadir="$DATADIR" --auth-root-authentication-method=normal --skip-test-db \
  > "$WORK/install.log" 2>&1

"$MARIADBD_BIN" --no-defaults --basedir=/usr --datadir="$DATADIR" --socket="$SOCKET" \
  --pid-file="$PIDFILE" --port="$DB_PORT" --bind-address=127.0.0.1 --skip-name-resolve \
  --innodb-buffer-pool-size=64M --log-error="$SERVER_LOG" &
SERVER_PID=$!

ready=0
for _ in $(seq 1 180); do
  if "$MARIADB_BIN" --no-defaults --protocol=socket --socket="$SOCKET" -uroot -N -B \
    -e 'SELECT 1' >/dev/null 2>&1; then
    ready=1
    break
  fi
  if ! kill -0 "$SERVER_PID" 2>/dev/null; then break; fi
  sleep 0.25
done
[[ "$ready" == 1 ]] || { echo 'ISOLATED_MARIADB_STARTUP=failed' >&2; exit 8; }

identity="$("$MARIADB_BIN" --no-defaults --protocol=socket --socket="$SOCKET" -uroot -N -B \
  -e 'SELECT @@datadir, @@hostname, VERSION()')"
[[ "$identity" == "$DATADIR/"* ]] \
  && printf '%s\n' "$identity" | rg -q 'MariaDB' || {
  echo 'ISOLATED_MARIADB_IDENTITY=unexpected' >&2
  exit 9
}
SERVER_HOST="$(printf '%s\n' "$identity" | cut -f 2)"
[[ -n "$SERVER_HOST" ]] || { echo 'ISOLATED_MARIADB_HOSTNAME=missing' >&2; exit 9; }

"$MARIADB_BIN" --no-defaults --protocol=socket --socket="$SOCKET" -uroot <<SQL
CREATE DATABASE remote_final07_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'portal3_test_runner'@'127.0.0.1' IDENTIFIED BY '$DB_PASSWORD';
GRANT ALL PRIVILEGES ON remote_final07_test.* TO 'portal3_test_runner'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL

import_sql() {
  "$MARIADB_BIN" --no-defaults --protocol=socket --socket="$SOCKET" -uroot -D remote_final07_test < "$1"
}
import_sql "$ROOT/tests/fixtures/remote_simplify05_schedule_base_schema.sql"
import_sql "$ROOT/tests/fixtures/remote_final07_integrated_extension.sql"
import_sql "$ROOT/database/migrations/2026_12_17_000001_create_op_rh_v2_portal_worker_identity.sql"
import_sql "$ROOT/database/migrations/2026_12_17_000002_create_op_rh_v2_portal_remote_attendance_authorizations.sql"

test_log="$WORK/integrated.test.log"
if ! DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT="$DB_PORT" DB_DATABASE=remote_final07_test \
  DB_USERNAME=portal3_test_runner DB_PASSWORD="$DB_PASSWORD" APP_ENV=testing CHECADOR_ADVANCED_DEMO_ENABLED=0 \
  REMOTE_FINAL07_EXPECTED_HOST="$SERVER_HOST" REMOTE_FINAL07_EXPECTED_DATADIR="$DATADIR" \
  "$PHP_BIN" "$ROOT/tests/remote_final07_integrated_mariadb_regression.php" > "$test_log" 2>&1; then
  chmod 600 "$test_log"
  sed -n '/^PASS /p; /^FAIL /p; /^DIAGNOSTIC /p; /^INTEGRATED_REMOTE_FINAL07=/p; /^EFFECTIVE_SUNDAY=/p' "$test_log" >&2
  echo 'INTEGRATED_TEST_FAILED=sanitized_diagnostics_retained' >&2
  exit 10
fi
chmod 600 "$test_log"
cat "$test_log"
[[ "$(tail -n 2 "$test_log" | head -n 1)" =~ ^INTEGRATED_REMOTE_FINAL07=[0-9]+\ PASS\ /\ 0\ FAIL$ ]] || exit 11

SUCCESS=1
echo 'REMOTE_FINAL07_NATIVE_MARIADB=PASS'
