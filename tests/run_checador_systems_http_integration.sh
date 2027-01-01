#!/usr/bin/env bash
set -euo pipefail
cd -- "$(dirname -- "$0")/.."
fixture=$(mktemp -d /dev/shm/portal3-systems-http.XXXXXXXX)
mariadb_tmp=
server=
db_server=
cleanup() {
    if [[ -n "$server" ]]; then
        if [[ "${PORTAL3_SYSTEMS_HTTP_INITIALIZATION:-}" == 1 ]]; then pkill -TERM -P "$server" 2>/dev/null || true; fi
        kill "$server" 2>/dev/null || true
        wait "$server" 2>/dev/null || true
    fi
    if [[ -n "$db_server" ]]; then kill "$db_server" 2>/dev/null || true; wait "$db_server" 2>/dev/null || true; fi
    if [[ -n "$mariadb_tmp" ]]; then rm -rf -- "$mariadb_tmp"; fi
    if [[ "${PORTAL3_SYSTEMS_HTTP_KEEP_FIXTURE:-0}" == '1' ]]; then
        printf 'SYSTEMS_HTTP_FIXTURE %s\n' "$fixture"
    else
        rm -rf -- "$fixture"
    fi
}
trap cleanup EXIT
export PORTAL3_SYSTEMS_HTTP_FIXTURE="$fixture"
if [[ "${PORTAL3_SYSTEMS_HTTP_POSITION_GRANTS:-}" =~ ^(baseline|fixed)$ || "${PORTAL3_SYSTEMS_HTTP_REMOTE:-}" =~ ^(baseline|fixed)$ ]]; then
    mariadb_tmp="$fixture/tmp"
    mkdir -p "$mariadb_tmp"
    TMPDIR="$mariadb_tmp" mariadb-install-db --no-defaults --datadir="$fixture/db" --auth-root-authentication-method=normal \
        --skip-test-db --innodb-log-file-size=16M >"$fixture/db-install.log" 2>&1 || { tail -20 "$fixture/db-install.log" >&2; exit 1; }
    mariadbd --no-defaults --skip-networking --datadir="$fixture/db" --tmpdir="$mariadb_tmp" --socket="$fixture/mariadb.sock" \
        --innodb-log-file-size=16M --innodb-buffer-pool-size=32M \
        --pid-file="$fixture/db.pid" --log-error="$fixture/db.log" &
    db_server=$!
    maria=(mariadb --no-defaults --protocol=socket --socket="$fixture/mariadb.sock" -uroot)
    for attempt in {1..50}; do
        kill -0 "$db_server" 2>/dev/null || { tail -20 "$fixture/db.log" >&2; exit 1; }
        if "${maria[@]}" -e 'SELECT 1' >/dev/null 2>&1; then break; fi
        sleep .1
    done
    "${maria[@]}" -N -e 'SELECT VERSION(), @@skip_networking'
    "${maria[@]}" -e 'CREATE DATABASE portal3_grants_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
else
    touch "$fixture/portal.sqlite"
fi
php tests/checador_systems_http_integration.php
if [[ "${PORTAL3_SYSTEMS_HTTP_POSITION_GRANTS:-}" =~ ^(baseline|fixed)$ ]]; then
    "${maria[@]}" portal3_grants_test < tests/fixtures/checador_systems_template_schema.sql
    "${maria[@]}" portal3_grants_test < tests/fixtures/checador_systems_m11_http_schema.sql
    "${maria[@]}" portal3_grants_test < tests/fixtures/checador_systems_readiness_schema.sql
fi
if [[ "${PORTAL3_SYSTEMS_HTTP_REMOTE:-}" =~ ^(baseline|fixed)$ ]]; then
    "${maria[@]}" portal3_grants_test < database/migrations/2026_12_17_000001_create_op_rh_v2_portal_worker_identity.sql
    "${maria[@]}" portal3_grants_test < database/migrations/2026_12_17_000002_create_op_rh_v2_portal_remote_attendance_authorizations.sql
    "${maria[@]}" portal3_grants_test < tests/fixtures/checador_systems_remote_data.sql
    "${maria[@]}" portal3_grants_test -e 'DROP TABLE IF EXISTS op_rh_checador_periodicidad_version'
    "${maria[@]}" portal3_grants_test < database/migrations/2026_12_09_000001_create_op_rh_checador_periodicidad_version.sql
    "${maria[@]}" portal3_grants_test < tests/fixtures/checador_systems_period_data.sql
    "${maria[@]}" portal3_grants_test < tests/fixtures/checador_systems_template_schema.sql
fi
port=${PORTAL3_SYSTEMS_HTTP_PORT:-18653}
origin="http://127.0.0.1:$port"
if [[ "${PORTAL3_SYSTEMS_HTTP_POSITION_GRANTS:-}" == fixed ]]; then
    HTTPS=on APP_TIMEZONE=America/Mexico_City CHECADOR_ADMIN_PIN_ENABLED=1 CHECADOR_ADMIN_PIN_HMAC_SECRET='portal3-isolated-pin-hmac-secret-32bytes' \
        php -S "127.0.0.1:$port" tests/checador_systems_http_integration.php >"$fixture/server.log" 2>&1 &
else
    if [[ "${PORTAL3_SYSTEMS_HTTP_INITIALIZATION:-}" == 1 ]]; then
        export PHP_CLI_SERVER_WORKERS=4
        export CHECADOR_M11_API_WRITER_CUT_CONFIRMED=1 CHECADOR_M11_SQL_WRITER_ENABLED=1
    fi
    php -S "127.0.0.1:$port" tests/checador_systems_http_integration.php >"$fixture/server.log" 2>&1 &
fi
server=$!
for attempt in {1..30}; do
    kill -0 "$server" 2>/dev/null || { cat "$fixture/server.log" >&2; exit 1; }
    if curl -fsS "$origin/__fixture/login?user=496" -o /dev/null 2>/dev/null; then break; fi
    sleep .1
done

login() {
    curl -fsS -c "$fixture/cookies" "$origin/__fixture/login?user=$1" -o "$fixture/csrf"
}
base=/departamento-operativo/recursos-humanos/checador
panel=/configuracion/checador/permisos-capacidades
passes=0 failures=0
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
if [[ "${PORTAL3_SYSTEMS_HTTP_POSITION_GRANTS:-}" =~ ^(baseline|fixed)$ ]]; then
    source tests/fixtures/checador_position_grants_http_cases.sh
    exit
fi
if [[ "${PORTAL3_SYSTEMS_HTTP_REMOTE:-}" =~ ^(baseline|fixed)$ ]]; then
    source tests/fixtures/checador_systems_remote_http_cases.sh
    exit
fi
login 496
check 200 /home "$base"
check 200 "$base" 'Checador'
check 200 "$base/configuracion?workplace_id=6" 'data-reader-profiles='
check 200 "$base/configuracion" 'Perfil Esmegas de prueba'
check 200 "$base/configuracion" 'Dispositivo Esmegas de prueba'
check 200 /configuracion 'Permisos y capacidades'
if rg -q 'Perfil ajeno Esmegas|Dispositivo ajeno Esmegas|fixture-secret-never-rendered' "$fixture/body"; then
    printf 'FAIL configuration disclosed foreign data or secret\n'
    failures=$((failures + 1))
else
    printf 'PASS configuration filters foreign data and credentials\n'
    passes=$((passes + 1))
fi
check 200 "$base/horarios-turnos" 'Horarios y turnos'
check 200 "$base/programacion-semanal?workplace_id=7" 'Programación'
check 200 "$base/configuracion-periodos" 'Periodicidad por localidad'
check 200 "$panel" 'Permisos y capacidades del Checador'
check 200 "$base/configuracion/permisos-capacidades" 'Permisos y capacidades del Checador'
check 403 "$base/configuracion?workplace_id=8" ''
check 403 "$base/horarios-turnos?workplace_id=8" ''
check 403 "$base/programacion-semanal?workplace_id=8" ''
csrf=$(cat "$fixture/csrf")
check 200 "$base/configuracion-periodos/historial" 'QUINCENAL' -d "_csrf_token=$csrf&locality_id=6"
check 403 "$base/configuracion-periodos/historial" 'locality_out_of_scope' -d "_csrf_token=$csrf&locality_id=8"
check 403 "$base/configuracion-periodos/guardar" 'locality_out_of_scope' -d "_csrf_token=$csrf&locality_id=6"
check 403 "$base/programacion-semanal/rotacion/preview" 'permission_denied' -d "_csrf_token=$csrf&workplace_id=6"
check 403 "$base/incidencias" ''
check 403 "$base/configuracion/vinculacion-lector/generar" '' -H 'Accept: application/json' -d "_csrf_token=$csrf&workplace_id=6&device_id=1"
check 403 "$base/configuracion/perfiles-lector" 'No tienes permiso' -H 'Accept: application/json' -H "X-CSRF-Token: $csrf" -d "_csrf_token=$csrf&workplace_id=6&profile_id=1&username=fixture&confirm_action=1"
own_grant="_csrf_token=$csrf&permission_key=checador.periodicidad.configurar&decision=allow&reason=Fixture+self+grant&expected_state=$(printf '%064d' 0)&validity_mode=permanent&valid_from_local=2027-01-01T00:00"
check 200 "$panel/puestos/25" 'No puedes modificar las capacidades de tu propio puesto o usuario.' -d "$own_grant"
check 403 "$panel/usuarios/496" '' -d "$own_grant"
check 419 "$base/configuracion-periodos/guardar" '' -d 'locality_id=6'
login 497
check 403 "$base/configuracion-periodos/guardar" 'locality_out_of_scope' -d "_csrf_token=$(cat "$fixture/csrf")&locality_id=6"
check 200 "$base/configuracion" 'data-readers-initial-tab='
check 403 "$base/programacion-semanal" ''
login 498
check 403 "$base/configuracion" ''
login 499
csrf=$(cat "$fixture/csrf")
check 200 /api/module-context/set '"ok":true' -H "X-CSRF-Token: $csrf" -H 'Content-Type: application/json' -d '{"module_key":"checador","id_estacion":6}'
check 403 /api/module-context/set '' -H "X-CSRF-Token: $csrf" -H 'Content-Type: application/json' -d '{"module_key":"checador","id_estacion":7}'
check 403 "$base/programacion-semanal?workplace_id=7" ''
check 403 "$panel" ''
effective=$(php -r '$d = new DateTimeImmutable("first day of next month", new DateTimeZone("America/Mexico_City")); echo $d->format("Y-m-d");')
check 200 "$base/configuracion-periodos/guardar" '"responsable_usuario_id":499' \
    -d "_csrf_token=$(cat "$fixture/csrf")&locality_id=6&periodicity=QUINCENAL&effective_from=$effective&reason=Fixture+validado&idempotency_key=systems_http_integration_period_01&expected_revision=1"
login 638
check 200 "$base/configuracion" 'data-readers-initial-tab='
check 403 /api/module-context/set '' -H "X-CSRF-Token: $(cat "$fixture/csrf")" -H 'Content-Type: application/json' -d '{"module_key":"checador","id_estacion":7}'
login 639
check 200 "$base/configuracion-periodos" 'Periodicidad por localidad'
check 200 "$base/configuracion/permisos-capacidades" 'Permisos y capacidades del Checador'
login 640
check 403 "$base/configuracion" ''
printf 'SYSTEMS_HTTP_RESULT %d PASS / %d FAIL\n' "$passes" "$failures"
if ((failures > 0)); then rg 'PHP Fatal|Uncaught|SQLSTATE' "$fixture/server.log" | cut -c1-260 || true; exit 1; fi
