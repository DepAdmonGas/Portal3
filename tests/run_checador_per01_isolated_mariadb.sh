#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
TROOT="$(mktemp -d /tmp/checador-per01-isolated-XXXXXXXX)"
DB_PORT=$((34000 + ($$ % 20000)))

cleanup() {
  local status=$?
  if [[ $status -ne 0 && -f "$TROOT/mariadb.log" ]]; then
    cat "$TROOT/mariadb.log" >&2
  fi
  if [[ -S "$TROOT/mysql.sock" ]]; then
    mariadb-admin --no-defaults -uroot --socket="$TROOT/mysql.sock" shutdown >/dev/null 2>&1 || true
  fi
  if [[ "$TROOT" =~ ^/tmp/checador-per01-isolated-[A-Za-z0-9]+$ \
    && "$(realpath "$TROOT")" == "$TROOT" \
    && "$(stat -c %u "$TROOT")" == "$(id -u)" ]]; then
    rm -rf -- "$TROOT"
  fi
}
trap cleanup EXIT

mkdir -p "$TROOT/data" "$TROOT/tmp"
TMPDIR="$TROOT/tmp" mariadb-install-db --no-defaults --datadir="$TROOT/data" \
  --auth-root-authentication-method=normal --skip-test-db >"$TROOT/install.log" 2>&1
mariadbd --no-defaults --user="$(id -un)" --datadir="$TROOT/data" --tmpdir="$TROOT/tmp" \
  --socket="$TROOT/mysql.sock" --pid-file="$TROOT/mariadb.pid" --skip-networking \
  --port=0 --log-error="$TROOT/mariadb.log" &
for _ in $(seq 1 80); do
  if mariadb-admin --no-defaults -uroot --socket="$TROOT/mysql.sock" ping >/dev/null 2>&1; then break; fi
  sleep 0.1
done
mariadb-admin --no-defaults -uroot --socket="$TROOT/mysql.sock" ping >/dev/null
mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" \
  -e 'CREATE DATABASE checador_per01_isolated CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'

export APP_ENV=test
export CHECADOR_PER01_ISOLATED_MARIADB=1
export DB_CONNECTION=mysql DB_HOST=localhost DB_PORT=0 DB_SOCKET="$TROOT/mysql.sock"
export DB_DATABASE=checador_per01_isolated DB_USERNAME=root DB_PASSWORD=''
php "$ROOT/tests/checador_per01_mariadb_period_write_regression.php"
