#!/usr/bin/env bash
set -Eeuo pipefail
PORTAL3_ROOT="$(cd "$(dirname "$0")/.." && pwd)"
TROOT="$(mktemp -d /tmp/checador-c01-isolated-XXXXXXXX)"
chmod 700 "$TROOT"
mkdir -m 700 "$TROOT/data" "$TROOT/tmp"
DB_PORT="$(python3 -c 'import socket;s=socket.socket();s.bind(("127.0.0.1",0));print(s.getsockname()[1]);s.close()')"
SERVER_PID=''
cleanup() {
  if [[ -S "$TROOT/mysql.sock" ]]; then mariadb-admin --no-defaults -uroot --socket="$TROOT/mysql.sock" shutdown >/dev/null 2>&1 || true; fi
  if [[ -n "$SERVER_PID" ]]; then wait "$SERVER_PID" 2>/dev/null || true; fi
  if [[ "$TROOT" =~ ^/tmp/checador-c01-isolated-[A-Za-z0-9]+$ && "$(realpath "$TROOT")" == "$TROOT" && "$(stat -c %u "$TROOT")" == "$(id -u)" ]]; then rm -rf -- "$TROOT"; fi
}
trap cleanup EXIT
TMPDIR="$TROOT/tmp" mariadb-install-db --no-defaults --datadir="$TROOT/data" --auth-root-authentication-method=normal --skip-test-db >"$TROOT/install.log" 2>&1
mariadbd --no-defaults --user="$(id -un)" --datadir="$TROOT/data" --tmpdir="$TROOT/tmp" --socket="$TROOT/mysql.sock" --pid-file="$TROOT/mariadb.pid" --bind-address=127.0.0.1 --port="$DB_PORT" --log-error="$TROOT/mariadb.log" &
SERVER_PID=$!
for _ in {1..100}; do [[ -S "$TROOT/mysql.sock" ]] && break; sleep .1; done
[[ -S "$TROOT/mysql.sock" ]]
identity="$(mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" -N -B -e 'SELECT @@datadir, @@socket, @@skip_networking, @@port, @@bind_address')"
expected="$(printf '%s/data/\t%s/mysql.sock\t0\t%s\t127.0.0.1' "$TROOT" "$TROOT" "$DB_PORT")"
[[ "$identity" == "$expected" ]]
mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" -e "CREATE DATABASE checador_c01_isolated CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE TABLE checador_c01_isolated.op_rh_v2_jornadas_programadas (id BIGINT PRIMARY KEY,id_personal INT NOT NULL,id_estacion INT NOT NULL,fecha_jornada_local DATE NOT NULL,id_asignacion_origen BIGINT NULL,id_plantilla_origen BIGINT NULL,tipo_jornada VARCHAR(32) NOT NULL,scheduled_start_utc DATETIME NULL,scheduled_end_utc DATETIME NULL,timezone_local VARCHAR(64) NOT NULL,payload_segmentos_json JSON NULL,creado_at_utc DATETIME NULL,actualizado_at_utc DATETIME NULL);
CREATE TABLE checador_c01_isolated.op_rh_personal (id INT PRIMARY KEY,nombre_completo VARCHAR(255) NULL,no_colaborador VARCHAR(64) NULL);
CREATE TABLE checador_c01_isolated.op_rh_localidades (id INT PRIMARY KEY)"
export APP_ENV=test DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT="$DB_PORT" DB_DATABASE=checador_c01_isolated DB_USERNAME=root DB_PASSWORD=''
export CHECADOR_C01_ISOLATED_DB=1 CHECADOR_C01_DATA_DIR="$TROOT/data/" CHECADOR_C01_SOCKET="$TROOT/mysql.sock" CHECADOR_C01_PORT="$DB_PORT"
php "$PORTAL3_ROOT/tests/checador_c01_persisted_journey_sql_regression.php"
