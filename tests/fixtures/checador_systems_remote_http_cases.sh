# Sourced by the Systems HTTP runner. This suite uses only the disposable MariaDB.
remote="$base/asistencia-remota"
operational_panel="$base/configuracion/permisos-capacidades"
target="$operational_panel/puestos/25"
key=checador.asistencia.remota.administrar
saved='El permiso se guardó correctamente.'
reason='Designación institucional de prueba'
start=2020-01-01T10:00
worker_start=$(php -r '$date = new DateTimeImmutable("tomorrow 08:00", new DateTimeZone("America/Mexico_City")); echo $date->format("Y-m-d\TH:i");')


assert_test() {
    local label=$1
    shift
    if "$@"; then
        printf 'PASS %s\n' "$label"
        passes=$((passes + 1))
    else
        printf 'FAIL %s\n' "$label"
        failures=$((failures + 1))
    fi
}
check() {
    local expected=$1 path=$2 marker=$3 response meta status destination
    shift 3
    response=$(curl -sS -L --max-redirs 5 -b "$fixture/cookies" -c "$fixture/cookies" \
        -w '\n%{http_code} %{url_effective}' "$@" "$origin$path")
    meta=${response##*$'\n'}
    status=${meta%% *}
    destination=${meta#* }
    body=${response%$'\n'*}
    if [[ "$status" == "$expected" && "$destination" == "$origin$path" && "$body" == *"$marker"* ]]; then
        printf 'PASS %s %s\n' "$status" "$path"
        passes=$((passes + 1))
    else
        printf 'FAIL %s (expected %s and %s) %s, final path %s\n' "$status" "$expected" "$marker" "$path" "${destination#"$origin"}"
        failures=$((failures + 1))
    fi
}
check_status() {
    local expected=$1 path=$2 status
    shift 2
    status=$(curl -sS -L --max-redirs 5 -b "$fixture/cookies" -c "$fixture/cookies" \
        -o "$fixture/status-body" -w '%{http_code}' "$@" "$origin$path")
    if [[ "$status" == "$expected" ]]; then
        printf 'PASS %s %s\n' "$status" "$path"
        passes=$((passes + 1))
    else
        printf 'FAIL %s (expected %s) %s\n' "$status" "$expected" "$path"
        failures=$((failures + 1))
    fi
}
absent() { [[ "$body" != *"$1"* ]]; }
present() { [[ "$body" == *"$1"* ]]; }
single_group() {
    python3 -c 'import json,sys; groups=json.load(sys.stdin)["data"]; sys.exit(sum(g["nombre"]=="CHECADOR" for g in groups)!=1)' <<< "$body"
}
grant_data() {
    local path=$1 permission=${2:-$key} require_auth=${3:-1}
    curl -sS -L -b "$fixture/cookies" -c "$fixture/cookies" -o "$fixture/capability-panel.html" "$origin$path"
    python3 -c '
import json
import sys
from html.parser import HTMLParser

class Modal(HTMLParser):
    state = None
    def handle_starttag(self, tag, attrs):
        payload = dict(attrs).get("data-capability-payload")
        if payload:
            data = json.loads(payload)
            if data["key"] == sys.argv[1] and data["can_write"] and (sys.argv[2] == "0" or data["auth_capability"]):
                self.state = data["expected_state"]

modal = Modal()
modal.feed(sys.stdin.read())
assert modal.state and len(modal.state) == 64, "Remote grant is not writable with validity in the panel"
print(modal.state)
' "$permission" "$require_auth" < "$fixture/capability-panel.html"
}
capability_meta() {
    local path=$1 permission=$2
    curl -sS -L -b "$fixture/cookies" -c "$fixture/cookies" -o "$fixture/capability-panel.html" "$origin$path"
    python3 -c '
import json
import sys
from html.parser import HTMLParser

class Modal(HTMLParser):
    result = None
    def handle_starttag(self, tag, attrs):
        payload = dict(attrs).get("data-capability-payload")
        if payload:
            data = json.loads(payload)
            if data["key"] == sys.argv[1]:
                self.result = data

modal = Modal()
modal.feed(sys.stdin.read())
if not modal.result:
    print("0||0")
    sys.exit(0)
state = modal.result.get("expected_state", "")
assert len(state) == 64, "Writable capability action has no concurrency state"
print("1|{}|{}".format(state, "1" if modal.result.get("can_write") else "0"))
' "$permission" < "$fixture/capability-panel.html"
}
save_decision() {
    local path=$1 decision=$2 from=$3 until= require_auth=1
    if (( $# >= 4 )); then until=$4; fi
    if (( $# >= 5 )); then require_auth=$5; fi
    local state mode=permanent
    state=$(grant_data "$path" "$key" "$require_auth")
    if [[ "$require_auth" == 0 ]]; then
        check 200 "$path" "$saved" --data-urlencode "reason=$reason" \
            --data "_csrf_token=$(cat "$fixture/csrf")&permission_key=$key&expected_state=$state&decision=$decision"
        return
    fi
    if [[ -n "$until" ]]; then mode=temporary; fi
    check 200 "$path" "$saved" --data-urlencode "reason=$reason" \
        --data "_csrf_token=$(cat "$fixture/csrf")&permission_key=$key&expected_state=$state&decision=$decision&validity_mode=$mode&valid_from_local=$from&valid_until_local=$until"
}
sql() { "${maria[@]}" --batch --skip-column-names portal3_grants_test -e "$1"; }
no_remote_access() {
    check 403 "$remote" ''
    check 200 /home ''
    assert_test 'Home oculta Asistencia remota' absent "href=\"$remote\""
}
personal() {
    login 638
    check 200 /home 'href="/mi-asistencia"'
    check 200 /mi-asistencia 'Telegram verificado'
    assert_test 'La vista personal no expone el identificador de Telegram' absent '87000001'
}

login 496
no_remote_access
check 200 /home 'Checador'
assert_test 'Home exposes the institutionally authorized Checador card' present "$base"
check 200 "$base" 'Asistencia del día'
assert_test 'Initial Systems entry has no technical grant' test "$(sql "
    SELECT COUNT(*) FROM op_rh_v2_permission_grants
    WHERE principal_type='POSITION' AND principal_id=25
       OR principal_type='USER' AND principal_id=496
")" = 0
check 200 /configuracion 'Configuración del Checador'
check 200 "$base/configuracion" ''
check 200 "$base/asistencia" 'Asistencia del día'
assert_test 'Systems daily attendance omits the Dirección breadcrumb' absent 'Dirección de Operaciones'
check_status 403 "$base/asistencia?workplace_id=8"
check_status 403 "$base/asistencia?nav_state=invalid"
csrf=$(cat "$fixture/csrf")
prg_status=$(curl -sS -b "$fixture/cookies" -c "$fixture/cookies" -D "$fixture/attendance-headers" \
    -o "$fixture/attendance-post-body" -w '%{http_code}' --data-urlencode "_csrf_token=$csrf" \
    --data-urlencode 'workplace_id=6' --data-urlencode 'date=2027-01-01' "$origin$base/asistencia")
prg_location=$(sed -n 's/^[Ll]ocation: //p' "$fixture/attendance-headers" | tr -d '\r' | tail -1)
if [[ "$prg_status" == 303 && "$prg_location" =~ ^$base/asistencia\?nav_state=[a-f0-9]{32}$ ]]; then
    printf 'PASS 303 Asistencia del día PRG stores a session-bound nav_state\n'
    passes=$((passes + 1))
    prg_get_status=$(curl -sS -L --max-redirs 5 -b "$fixture/cookies" -c "$fixture/cookies" \
        -D "$fixture/attendance-get-headers" -o "$fixture/attendance-get-body" \
        -w '%{http_code}' "$origin$prg_location")
    if [[ "$prg_get_status" == 200 ]] && rg -Fq 'Asistencia del día' "$fixture/attendance-get-body"; then
        printf 'PASS 200 Asistencia del día PRG restores its authorized station context\n'
        passes=$((passes + 1))
    else
        printf 'FAIL PRG follow-up returned %s for Asistencia del día\n' "$prg_get_status"
        failures=$((failures + 1))
    fi
else
    printf 'FAIL Asistencia del día PRG expected 303 and a session nav_state; got %s %s\n' "$prg_status" "$prg_location"
    failures=$((failures + 1))
fi
check 200 /menu-do '"success":true'
if [[ "$PORTAL3_SYSTEMS_HTTP_REMOTE" == baseline ]]; then
    assert_test 'Línea base omite el acceso institucional a Checador en el lateral' absent 'checador-portada'
else
    assert_test 'Checador en menú sin ACL Departamento Operativo ni grant remoto' present 'checador-portada'
fi
assert_test 'No hay módulos remotos independientes ni permiso general de Departamento Operativo' \
    test "$(sql "SELECT COUNT(*) FROM modulos WHERE clave='configuracion-checador-capacidades' UNION ALL SELECT COUNT(*) FROM roles_modulos WHERE modulo_id=11")" = $'0\n0'
check 200 "$panel" 'Permisos y capacidades del Checador'
self="permission_key=$key&expected_state=$(printf '%064d' 0)&decision=allow&validity_mode=permanent&valid_from_local=$start"
check 200 "$panel/puestos/25" 'No puedes modificar las capacidades de tu propio puesto o usuario.' \
    --data-urlencode "reason=$reason" --data "_csrf_token=$(cat "$fixture/csrf")&$self"
check 403 "$panel/usuarios/496" '' --data-urlencode "reason=$reason" --data "_csrf_token=$(cat "$fixture/csrf")&$self"
check 403 "$remote/autorizar" 'permission_denied' --data-urlencode "reason=$reason" \
    --data "_csrf_token=$(cat "$fixture/csrf")&workplace_id=6&identity_id=1&mode=PERMANENT&valid_from_local=$start"
personal
login 639
save_decision "$target" allow "$start"
assert_test 'Concesión por puesto auditada por Dirección independiente' test "$(sql "
    SELECT COUNT(*) FROM op_rh_v2_permission_grants g
    JOIN op_rh_v2_m11_configuration_audit a ON a.entity_id=g.id AND a.permission_key=g.permission_key
    WHERE g.permission_key='$key' AND g.principal_type='POSITION' AND g.principal_id=25
      AND g.granted=1 AND g.active=1 AND g.updated_by_user_id=639
      AND a.actor_portal_user_id=639 AND a.action='SET_ALLOW'
      AND JSON_UNQUOTE(JSON_EXTRACT(a.permission_change_json,'$.validity_mode'))='permanent'
")" = 1
login 496
if [[ "$PORTAL3_SYSTEMS_HTTP_REMOTE" == baseline ]]; then
    no_remote_access
    printf 'SYSTEMS_REMOTE_BASELINE %d PASS / %d FAIL\n' "$passes" "$failures"
    ((failures == 0))
    return
fi
check 200 "$remote" 'Asistencia remota'
check 200 /home "href=\"$remote\""
check 200 /menu-do 'checador-asistencia-remota'
assert_test 'El menú agrupa los accesos de Checador una sola vez' single_group
assert_test 'El menú incluye el Checador' present 'checador-portada'
assert_test 'El menú no agrega la portada de Recursos Humanos' absent 'recursos-humanos"'
check 200 "$remote?workplace_id=6" 'Esmegas'
check 403 "$remote?workplace_id=7" ''
check 403 "$remote/datos" 'permission_denied' -H "X-CSRF-Token: $(cat "$fixture/csrf")" \
    -H 'Content-Type: application/json' --data '{"workplace_id":0,"draw":1,"start":0,"length":25,"search":{"value":"","regex":false},"order":[]}'
check 200 "$remote/datos" 'Colaborador de prueba' -H "X-CSRF-Token: $(cat "$fixture/csrf")" \
    -H 'Content-Type: application/json' --data '{"workplace_id":6,"draw":1,"start":0,"length":25,"search":{"value":"","regex":false},"order":[]}'
assert_test 'El directorio Esmegas excluye al colaborador de otra estación' absent 'Colaborador fuera de alcance'
check 403 "$remote/autorizar" 'permission_denied' --data-urlencode "reason=$reason" \
    --data "_csrf_token=$(cat "$fixture/csrf")&workplace_id=7&identity_id=1&mode=PERMANENT&valid_from_local=$start"
assert_test 'Grant administrativo no crea autorización individual del trabajador' \
    test "$(sql 'SELECT COUNT(*) FROM op_rh_v2_portal_remote_attendance_authorizations')" = 0
check 200 "$remote/autorizar" '"success":true' --data-urlencode "reason=$reason" \
    --data "_csrf_token=$(cat "$fixture/csrf")&workplace_id=6&identity_id=1&mode=PERMANENT&valid_from_local=$worker_start"
check 419 "$remote/autorizar" '' --data "workplace_id=6&identity_id=1&mode=PERMANENT&valid_from_local=$worker_start"
assert_test 'Autorización laboral separada y auditada en Esmegas' \
    test "$(sql 'SELECT COUNT(*) FROM op_rh_v2_portal_remote_attendance_authorizations r JOIN op_rh_v2_portal_remote_attendance_authorization_audit a ON a.authorization_id=r.id WHERE r.workplace_id=6 AND a.actor_usuario_id=496')" = 1
login 497
no_remote_access
login 498
no_remote_access
login 499
check 200 "$remote" 'Esmegas'
check 403 "$remote?workplace_id=11" ''
login 639
user_target="$operational_panel/usuarios/496"
save_decision "$user_target" deny "$start"
login 496
no_remote_access
login 639
save_decision "$user_target" allow 2099-01-01T10:00
login 496
no_remote_access
login 639
save_decision "$user_target" allow 2000-01-01T10:00 2001-01-01T10:00
login 496
no_remote_access
personal
check 403 "$remote" ''
login 639
check 403 "$remote" ''
check 200 "$operational_panel" 'Permisos y capacidades del Checador'
save_decision "$operational_panel/puestos/6" allow "$start"
login 638
check 200 "$remote" 'Esmegas'
check 403 "$remote?workplace_id=7" ''
login 496
save_decision "$panel/puestos/13" allow "$start"
login 639
check 200 "$remote?workplace_id=6" 'Esmegas'
check 403 "$remote?workplace_id=7" ''
assert_test 'Auditoría incluye la denegación y las dos vigencias individuales' test "$(sql "
    SELECT COUNT(*) FROM op_rh_v2_m11_configuration_audit
    WHERE actor_portal_user_id=639 AND permission_key='$key'
      AND JSON_UNQUOTE(JSON_EXTRACT(permission_change_json,'$.principal_type'))='USER'
      AND JSON_EXTRACT(permission_change_json,'$.principal_id')=496
")" = 3

# SYS-07 technical routes remain closed until their own scoped capabilities are granted.
login 496
check 403 "$base/horarios-turnos" ''
check 403 "$base/programacion-semanal?workplace_id=6" ''
check 200 "$base/configuracion-periodos" 'Periodicidad'
csrf=$(cat "$fixture/csrf")
period_denied_status=$(curl -sS -b "$fixture/cookies" -c "$fixture/cookies" -o "$fixture/period-denied-body" \
    -w '%{http_code}' -H "X-CSRF-Token: $csrf" \
    --data-urlencode "_csrf_token=$csrf" --data-urlencode 'locality_id=6' \
    --data-urlencode 'periodicity=QUINCENAL' --data-urlencode 'effective_from=2027-01-01' \
    --data-urlencode 'reason=Sin capacidad' --data-urlencode 'idempotency_key=systems_http_period_denied_01' \
    --data-urlencode 'expected_revision=1' "$origin$base/configuracion-periodos/guardar")
if [[ "$period_denied_status" == 403 ]]; then
    printf 'PASS Periodicity read is institutional while write remains capability-gated\n'
    passes=$((passes + 1))
else
    printf 'FAIL Periodicity write without its capability returned %s\n' "$period_denied_status"
    failures=$((failures + 1))
fi
login 639
key=checador.programacion.leer
save_decision "$operational_panel/puestos/25" allow "$start"
login 496
check 200 "$base" 'Horarios y turnos'
check 200 "$base/horarios-turnos" 'data-edit-enabled="0"'
assert_test 'Schedule read exposes no template write control' absent 'm04-btn-new-template'
check 200 "$base/programacion-semanal?workplace_id=6" 'Programación de horarios'
csrf=$(cat "$fixture/csrf")
check_status 403 "$base/programacion-semanal/rotacion/preview" \
    -H 'Content-Type: application/json' -H "X-CSRF-Token: $csrf" \
    --data-binary "{\"_csrf_token\":\"$csrf\",\"workplace_id\":6}"
check_status 403 "$base/horarios-turnos/plantillas" \
    -H 'Content-Type: application/json' -H "X-CSRF-Token: $csrf" \
    --data-binary "{\"operation\":\"create\",\"workplace_id\":6,\"template_name\":\"No autorizado\",\"template_type\":\"REGULAR\",\"segments\":[{\"tipo_segmento\":\"WORK\",\"hora_inicio_local\":\"08:00\",\"hora_fin_local\":\"16:00\",\"dia_offset_inicio\":0,\"dia_offset_fin\":0}],\"confirm_action\":\"1\",\"idempotency_key\":\"systems-template-denied-01\"}"
login 639
key=checador.plantillas.administrar
save_decision "$operational_panel/puestos/25" allow "$start"
login 496
check 200 "$base" 'Horarios y turnos'
check 200 "$base/horarios-turnos" 'data-edit-enabled="1"'
assert_test 'System template grant exposes the M04 create control' present 'm04-btn-new-template'
csrf=$(cat "$fixture/csrf")
template_status=$(curl -sS -b "$fixture/cookies" -c "$fixture/cookies" -o "$fixture/template-create-body" \
    -w '%{http_code}' -H 'Content-Type: application/json' -H "X-CSRF-Token: $csrf" \
    --data-binary "{\"operation\":\"create\",\"workplace_id\":6,\"template_name\":\"Turno Sistemas Esmegas\",\"template_type\":\"REGULAR\",\"segments\":[{\"tipo_segmento\":\"WORK\",\"hora_inicio_local\":\"08:00\",\"hora_fin_local\":\"16:00\",\"dia_offset_inicio\":0,\"dia_offset_fin\":0}],\"confirm_action\":\"1\",\"idempotency_key\":\"systems-template-create-01\"}" \
    "$origin$base/horarios-turnos/plantillas")
if [[ "$template_status" == 201 ]] && rg -Fq '"ok":true' "$fixture/template-create-body" \
    && rg -Fq 'Turno Sistemas Esmegas' "$fixture/template-create-body"; then
    printf 'PASS 201 Systems creates an M04 template through the authenticated HTTP SQL writer\n'
    passes=$((passes + 1))
else
    printf 'FAIL Systems M04 write returned %s\n' "$template_status"
    failures=$((failures + 1))
fi
assert_test 'M04 template persists with station 6 and readback audit' test "$(sql "
    SELECT COUNT(*) FROM op_rh_v2_turnos_plantillas t
    JOIN op_rh_v2_turnos_audit_log a ON a.id_plantilla=t.id AND a.entity_id=t.id
    WHERE t.nombre='Turno Sistemas Esmegas' AND t.scope='STATION' AND t.id_estacion=6
      AND a.id_usuario_actor=496 AND a.id_estacion=6 AND a.operacion='CREATE'
")" = 1
check 200 "$base/horarios-turnos" 'Turno Sistemas Esmegas'
check_status 403 "$base/programacion-semanal/rotacion/preview" \
    -H 'Content-Type: application/json' -H "X-CSRF-Token: $csrf" \
    --data-binary "{\"_csrf_token\":\"$csrf\",\"workplace_id\":6}"

login 639
key=checador.periodicidad.configurar
save_decision "$operational_panel/puestos/25" allow "$start"
login 496
check 200 "$base/configuracion" 'Periodos laborales'
assert_test 'Systems period entry is in the technical configuration shell' present 'Periodos laborales'
check 200 "$base/configuracion-periodos" 'Departamento Sistemas'
assert_test 'Periodicity breadcrumb identifies Systems, not Operations Direction' absent 'Dirección de Operaciones'
csrf=$(cat "$fixture/csrf")
period_save_status=$(curl -sS -b "$fixture/cookies" -c "$fixture/cookies" -o "$fixture/period-save-body" \
    -w '%{http_code}' -H "X-CSRF-Token: $csrf" \
    --data-urlencode "_csrf_token=$csrf" --data-urlencode 'locality_id=6' \
    --data-urlencode 'periodicity=QUINCENAL' --data-urlencode 'effective_from=2027-01-01' \
    --data-urlencode 'reason=Capacidad vigente de Sistemas' \
    --data-urlencode 'idempotency_key=systems_http_period_position25_01' \
    --data-urlencode 'expected_revision=1' "$origin$base/configuracion-periodos/guardar")
if [[ "$period_save_status" == 200 ]] && rg -Fq '"success":true' "$fixture/period-save-body"; then
    printf 'PASS Systems saves a versioned period through its explicit capability\n'
    passes=$((passes + 1))
else
    printf 'FAIL Systems period write returned %s\n' "$period_save_status"
    failures=$((failures + 1))
fi
assert_test 'Systems period write persists actor, revision and administrative reason' test "$(sql "
    SELECT COUNT(*) FROM op_rh_checador_periodicidad_version
    WHERE localidad_id=6 AND revision_no=2 AND periodicidad='QUINCENAL'
      AND vigencia_desde='2027-01-01' AND responsable_usuario_id=496
      AND motivo='Capacidad vigente de Sistemas'
")" = 1
check 200 "$base/configuracion-periodos" 'Departamento Sistemas'
assert_test 'Periodicity breadcrumb identifies Systems, not Operations Direction' absent 'Dirección de Operaciones'

# M04's canonical station capability is account-specific for Encargado (6).
login 639
key=checador.turnos.estacion.administrar
position_meta=$(capability_meta "$operational_panel/puestos/6" "$key")
IFS='|' read -r position_action_present position_state position_can_write <<< "$position_meta"
assert_test 'Position 6 cannot receive a role-wide M04 grant' test "$position_action_present" = '0'
position_state=$(printf '%064d' 0)
position_status=$(curl -sS -b "$fixture/cookies" -c "$fixture/cookies" -o "$fixture/position-template-post-body" \
    -w '%{http_code}' --data-urlencode "reason=$reason" \
    --data "_csrf_token=$(cat "$fixture/csrf")&permission_key=$key&expected_state=$position_state&decision=allow" \
    "$origin$operational_panel/puestos/6")
if [[ "$position_status" == 303 ]] && [[ "$(sql "
    SELECT COUNT(*) FROM op_rh_v2_permission_grants
    WHERE permission_key='$key' AND principal_type='POSITION' AND principal_id=6
")" == 0 ]]; then
    printf 'PASS Position 6 M04 attempt is rejected without persisting a role grant\n'
    passes=$((passes + 1))
else
    printf 'FAIL Position 6 M04 attempt returned %s or persisted a grant\n' "$position_status"
    failures=$((failures + 1))
fi
login 496
check_status 200 "$panel/usuarios/638"
user_meta=$(capability_meta "$panel/usuarios/638" "$key")
IFS='|' read -r user_action_present user_state user_can_write <<< "$user_meta"
if [[ "$user_action_present" == 1 && "$user_can_write" == 1 ]]; then
    save_decision "$panel/usuarios/638" allow "$start" '' 0
else
    printf 'FAIL Individual Encargado M04 grant is not eligible in the Systems panel\n'
    failures=$((failures + 1))
fi
assert_test 'Systems M04 grant is audited and position grant remains absent' test "$(sql "
    SELECT COUNT(*) FROM op_rh_v2_permission_grants g
    JOIN op_rh_v2_m11_configuration_audit a ON a.entity_id=g.id AND a.permission_key=g.permission_key
    WHERE g.permission_key='$key' AND g.principal_type='USER' AND g.principal_id=638
      AND a.actor_portal_user_id=496 AND a.action='SET_ALLOW'
")" = 1
login 638
check 200 "$base" 'Horarios y turnos'
check 200 "$base/horarios-turnos" 'data-edit-enabled="1"'
csrf=$(cat "$fixture/csrf")
encargado_template_status=$(curl -sS -b "$fixture/cookies" -c "$fixture/cookies" -o "$fixture/encargado-template-create-body" \
    -w '%{http_code}' -H 'Content-Type: application/json' -H "X-CSRF-Token: $csrf" \
    --data-binary "{\"operation\":\"create\",\"workplace_id\":6,\"template_name\":\"Turno Encargado Esmegas\",\"template_type\":\"REGULAR\",\"segments\":[{\"tipo_segmento\":\"WORK\",\"hora_inicio_local\":\"09:00\",\"hora_fin_local\":\"17:00\",\"dia_offset_inicio\":0,\"dia_offset_fin\":0}],\"confirm_action\":\"1\",\"idempotency_key\":\"encargado-template-create-01\"}" \
    "$origin$base/horarios-turnos/plantillas")
if [[ "$encargado_template_status" == 201 ]] && rg -Fq '"ok":true' "$fixture/encargado-template-create-body"; then
    printf 'PASS 201 individually authorized Encargado creates and confirms an M04 template\n'
    passes=$((passes + 1))
else
    printf 'FAIL Encargado M04 write returned %s\n' "$encargado_template_status"
    failures=$((failures + 1))
fi
check_status 403 "$base/programacion-semanal/rotacion/preview" \
    -H 'Content-Type: application/json' -H "X-CSRF-Token: $csrf" \
    --data-binary "{\"_csrf_token\":\"$csrf\",\"workplace_id\":6}"
printf 'SYSTEMS_REMOTE_HTTP %d PASS / %d FAIL\n' "$passes" "$failures"
((failures == 0))
