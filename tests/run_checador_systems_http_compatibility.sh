#!/usr/bin/env bash
set -Eeuo pipefail
cd -- "$(dirname -- "$0")/.."
mode="${1:-1}"
[[ "$mode" =~ ^[012]$ ]] || { echo 'Use 1 for setup, 0 for legacy remote, or 2 for device and position grants.' >&2; exit 2; }
fixture=$(mktemp -d /dev/shm/portal3-systems-http.XXXXXXXX)
name=db-esmegas-sys-final-$$
web=php-esmegas-sys-final-$$
cleanup() {
    podman rm -f "$web" "$name" >/dev/null 2>&1 || true
    rm -rf -- "$fixture"
}
trap cleanup EXIT
mkdir -m 700 "$fixture/db" "$fixture/tmp"
options=(--pull=never --network=none --security-opt label=disable --userns=keep-id --user "$(id -u):$(id -g)" -v "$fixture:$fixture:rw")
db_image=docker.io/library/mariadb:10.11.19
php_image="${PORTAL3_PHP83_TEST_IMAGE:-localhost/prod-sys04-fix01-php83}"
podman run --rm "${options[@]}" --entrypoint mariadb-install-db "$db_image" --no-defaults --datadir="$fixture/db" --auth-root-authentication-method=normal --skip-test-db --innodb-log-file-size=16M > "$fixture/install.log" 2>&1 || { tail -20 "$fixture/install.log"; exit 1; }
podman run -d --name "$name" "${options[@]}" --entrypoint mariadbd "$db_image" --no-defaults --datadir="$fixture/db" --tmpdir="$fixture/tmp" --socket="$fixture/mariadb.sock" --skip-networking --port=0 --innodb-log-file-size=16M --innodb-buffer-pool-size=32M --pid-file="$fixture/db.pid" --log-error="$fixture/db.log" >/dev/null
maria=(mariadb --no-defaults --skip-ssl --protocol=socket --socket="$fixture/mariadb.sock" -uroot)
for i in {1..100}; do
    if "${maria[@]}" -e 'SELECT 1' >/dev/null 2>&1; then break; fi
    sleep .1
done
db_version=$("${maria[@]}" -N -e 'SELECT VERSION(),@@skip_networking,@@port,@@datadir')
[[ "$db_version" == 10.11.19-MariaDB*$'\t1\t0\t'"$fixture/db/" ]]
printf 'MariaDB aislada %s\n' "${db_version%%$'\t'*}"
"${maria[@]}" -e 'CREATE DATABASE portal3_grants_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
export PORTAL3_SYSTEMS_HTTP_FIXTURE="$fixture"
if [[ "$mode" == 2 ]]; then
    export PORTAL3_SYSTEMS_HTTP_REMOTE='' PORTAL3_SYSTEMS_HTTP_INITIALIZATION=0 PORTAL3_SYSTEMS_HTTP_POSITION_GRANTS=fixed
else
    export PORTAL3_SYSTEMS_HTTP_REMOTE=fixed PORTAL3_SYSTEMS_HTTP_INITIALIZATION="$mode" PORTAL3_SYSTEMS_HTTP_POSITION_GRANTS=''
fi
podman run -d --name "$web" "${options[@]}" -v "$PWD:/portal:ro" -w /portal \
    -e PORTAL3_SYSTEMS_HTTP_REMOTE -e PORTAL3_SYSTEMS_HTTP_POSITION_GRANTS -e PORTAL3_SYSTEMS_HTTP_FIXTURE \
    -e APP_TIMEZONE=America/Mexico_City -e PHP_CLI_SERVER_WORKERS=4 \
    -e CHECADOR_M11_API_WRITER_CUT_CONFIRMED=1 -e CHECADOR_M11_SQL_WRITER_ENABLED=1 \
    "$php_image" sleep 600 >/dev/null
php() { podman exec "$web" php "$@"; }
curl() { podman exec "$web" curl "$@"; }
php -v | head -1
php tests/checador_systems_http_integration.php
if [[ "$mode" == 2 ]]; then
    for input in tests/fixtures/checador_systems_template_schema.sql \
        tests/fixtures/checador_systems_m11_http_schema.sql tests/fixtures/checador_systems_readiness_schema.sql; do
        "${maria[@]}" portal3_grants_test < "$input"
    done
else
    for input in database/migrations/2026_12_17_000001_create_op_rh_v2_portal_worker_identity.sql \
        database/migrations/2026_12_17_000002_create_op_rh_v2_portal_remote_attendance_authorizations.sql \
        tests/fixtures/checador_systems_remote_data.sql; do
        "${maria[@]}" portal3_grants_test < "$input"
    done
    "${maria[@]}" portal3_grants_test -e 'DROP TABLE IF EXISTS op_rh_checador_periodicidad_version'
    for input in database/migrations/2026_12_09_000001_create_op_rh_checador_periodicidad_version.sql \
        tests/fixtures/checador_systems_period_data.sql tests/fixtures/checador_systems_template_schema.sql; do
        "${maria[@]}" portal3_grants_test < "$input"
    done
fi
origin=http://127.0.0.1:18653
podman exec -d -e CHECADOR_ADMIN_PIN_ENABLED=1 -e CHECADOR_ADMIN_PIN_HMAC_SECRET=portal3-fixture-only-pin-secret-32bytes "$web" sh -c 'php -S 127.0.0.1:18653 tests/checador_systems_http_integration.php > "$PORTAL3_SYSTEMS_HTTP_FIXTURE/server.log" 2>&1' >/dev/null
for i in {1..60}; do
    if curl -fsS "$origin/__fixture/login?user=496" -o /dev/null 2>/dev/null; then break; fi
    sleep .1
done
login() { curl -fsS -c "$fixture/cookies" "$origin/__fixture/login?user=$1" -o "$fixture/csrf"; }
base=/departamento-operativo/recursos-humanos/checador
panel=/configuracion/checador/permisos-capacidades
passes=0 failures=0
if [[ "$mode" == 2 ]]; then
    check() {
        local expected=$1 path=$2 marker=$3 status
        shift 3
        status=$(curl -sS -L --max-redirs 5 -b "$fixture/cookies" -c "$fixture/cookies" \
            -o "$fixture/body" -w '%{http_code}' "$@" "$origin$path")
        if [[ "$status" == "$expected" ]] && { [[ -z "$marker" ]] || rg -Fq -- "$marker" "$fixture/body"; }; then
            printf 'PASS %s %s\n' "$status" "$path"
            passes=$((passes + 1))
        else
            printf 'FAIL %s (expected %s and %s) %s\n' "$status" "$expected" "$marker" "$path"
            failures=$((failures + 1))
        fi
    }
    source tests/fixtures/checador_position_grants_http_cases.sh
elif source tests/fixtures/checador_systems_remote_http_cases.sh; then
    if ((failures > 0)); then
        sed -n '/PHP Fatal error\|PHP Warning\|Uncaught/p' "$fixture/server.log" | tail -12
        exit 1
    fi
else
    sed -n '/PHP Fatal error\|PHP Warning\|Uncaught/p' "$fixture/server.log" | tail -12
    exit 1
fi
