# Sourced by the Systems HTTP runner after the isolated server is ready.
if [[ "$PORTAL3_SYSTEMS_HTTP_POSITION_GRANTS" == fixed ]]; then
    for worker_id in {1000..1037}; do
        "${maria[@]}" portal3_grants_test -e "INSERT INTO op_rh_personal (id,id_estacion,nombre_completo,no_colaborador,estado) VALUES ($worker_id,101,'Trabajador Esmegas aislado $worker_id',$worker_id,1); INSERT INTO op_rh_personal_localidad_version (worker_id,workplace_id,valid_from_utc,recorded_at_utc,recorded_by,reason) VALUES ($worker_id,6,'2026-12-29 06:00:00.000000','2026-12-29 06:00:00.000000',496,'Fixture canónica aislada')" >/dev/null
    done
fi
login 496
position_route="$panel/puestos/6"
invalid='Selecciona si el permiso será permanente o temporal'
saved='El permiso se guardó correctamente.'
reason='Prueba aislada del permiso por puesto'

# Read the same capability metadata, concurrency token and CSRF input as the modal.
form_data() {
    local path=$1 key=$2 expected_temporal=$3
    curl -fsS -b "$fixture/cookies" -c "$fixture/cookies" "$origin$path" -o "$fixture/form" || return
    python3 - "$fixture/form" "$path" "$key" "$expected_temporal" <<'PY'
from html.parser import HTMLParser
from pathlib import Path
from urllib.parse import urlencode
import json
import sys

file, path, key, temporal = sys.argv[1:]

class GrantForm(HTMLParser):
    csrf = None
    capability = None
    in_form = False

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if tag == "form":
            self.in_form = attrs.get("action") == path and attrs.get("method", "").lower() == "post"
        if self.in_form and tag == "input" and attrs.get("name") == "_csrf_token":
            self.csrf = attrs.get("value")
        if "data-capability-payload" in attrs:
            payload = json.loads(attrs["data-capability-payload"])
            if payload["key"] == key:
                self.capability = payload

    def handle_endtag(self, tag):
        if tag == "form":
            self.in_form = False

form = GrantForm()
form.feed(Path(file).read_text())
assert form.csrf and form.capability and form.capability["can_write"], f"Form is not writable for {key}"
assert form.capability["auth_capability"] is (temporal == "yes"), f"Unexpected modal validity for {key}"
assert len(form.capability["expected_state"]) == 64
print(urlencode({
    "_csrf_token": form.csrf,
    "permission_key": key,
    "expected_state": form.capability["expected_state"],
}))
PY
}

grant() {
    local path=$1 key=$2 temporal=$3 decision=$4 marker=$5 fields=${6:-}
    local data
    data=$(form_data "$path" "$key" "$temporal")
    check 200 "$path" "$marker" --data "$data&decision=$decision&reason=$reason$fields"
    printf '  %s · vigencia en el modal: %s\n' "$key" "$temporal"
}

affected_marker=$saved
if [[ "$PORTAL3_SYSTEMS_HTTP_POSITION_GRANTS" == baseline ]]; then affected_marker=$invalid; fi
for key in checador.configuracion.leer checador.programacion.leer checador.programacion.editar \
    checador-v2-dispositivos.leer checador.configuracion.lectores.leer checador.dispositivos.vincular; do
    grant "$position_route" "$key" no allow "$affected_marker"
done
grant "$position_route" checador.turnos.estacion.administrar no allow "$saved"
for key in checador.jornadas.leer checador.admin_pin.emitir checador.admin_pin.revocar; do
    grant "$position_route" "$key" no allow "$saved"
done

grant "$position_route" checador.incidencias.leer yes allow "$invalid"
grant "$position_route" checador.incidencias.leer yes allow "$invalid" \
    '&validity_mode=permanent&valid_from_local=2026-02-30T10:00'
grant "$position_route" checador.incidencias.leer yes allow "$invalid" \
    '&validity_mode=permanent&valid_from_local=2020-01-01T10:00&valid_until_local=invalid'
grant "$position_route" checador.incidencias.leer yes allow "$invalid" \
    '&validity_mode=temporary&valid_from_local=2020-01-01T10:00&valid_until_local=2020-01-01T10:00'
grant "$position_route" checador.incidencias.leer yes allow "$invalid" \
    '&validity_mode=temporary&valid_from_local=2020-01-01T10:00'
grant "$position_route" checador.incidencias.leer yes allow "$invalid" \
    '&valid_from_local=2020-01-01T10:00&valid_until_local=2099-01-01T10:00'
grant "$position_route" checador.incidencias.leer yes allow "$saved" \
    '&validity_mode=permanent&valid_from_local=2020-01-01T10:00'
grant "$position_route" checador.incidencias.crear yes allow "$saved" \
    '&validity_mode=temporary&valid_from_local=2099-01-01T10:00&valid_until_local=2099-01-02T10:00'

login 638
"${maria[@]}" portal3_grants_test -e 'DELETE FROM op_rh_v2_dispositivos' >/dev/null
check 200 "$base/programacion-semanal?workplace_id=6&period_year=2027&period_number=1" 'data-period-start="2027-01-01"'
if rg -Fq 'data-period-end="2027-01-15"' "$fixture/body" \
    && rg -Fq 'data-total-workers="38"' "$fixture/body" \
    && ! rg -Fq 'No se pudo confirmar la zona horaria laboral del centro' "$fixture/body"; then
    printf 'PASS January 1–15 schedule resolves canonical timezone, QUINCENAL period and all 38 workers over HTTP\n'
    passes=$((passes + 1))
else
    period_end=$(rg -o 'data-period-end="[^"]*"' "$fixture/body" | head -1 || true)
    worker_total=$(rg -o 'data-total-workers="[^"]*"' "$fixture/body" | head -1 || true)
    rendered_rows=0
    if rendered_rows_match=$(rg -o '<tr data-worker-name=' "$fixture/body"); then
        rendered_rows=$(printf '%s\n' "$rendered_rows_match" | wc -l | tr -d ' ')
    fi
    roster_error=$(rg -o 'El padrón no está disponible[^<]*|No fue posible leer la programación[^<]*|La programación del periodo no está disponible[^<]*' "$fixture/body" | head -1 || true)
    timezone_error=0
    if rg -Fq 'No se pudo confirmar la zona horaria laboral del centro' "$fixture/body"; then timezone_error=1; fi
    printf 'FAIL January 1–15 schedule checks end=%s workers=%s rows=%s timezone_error=%s roster_error=%s\n' \
        "$period_end" "$worker_total" "$rendered_rows" "$timezone_error" "$roster_error"
    failures=$((failures + 1))
fi
check 200 "$base/configuracion?workplace_id=6" ''
if rg -Fq '38 trabajadores activos se resolvieron' "$fixture/body" \
    && rg -Fq '38 adscripciones canónicas vigentes de 38 trabajadores' "$fixture/body" \
    && rg -Fq 'Vigencia futura' "$fixture/body" \
    && rg -Fq '2027-01-01' "$fixture/body"; then
    printf 'PASS authenticated station readiness resolves 38 canons, Mexico City timezone and future QUINCENAL validity\n'
    passes=$((passes + 1))
else
    printf 'FAIL station readiness did not distinguish the seeded canonical sources or the future cadence\n'
    failures=$((failures + 1))
fi
if rg -Fq 'data-devices="[]"' "$fixture/body" && ! rg -Fq '@click="issue(' "$fixture/body"; then
    printf 'PASS no registered device means no link-code action is offered\n'
    passes=$((passes + 1))
else
    printf 'FAIL link-code action is visible without a registered device\n'
    failures=$((failures + 1))
fi
if [[ "$PORTAL3_SYSTEMS_HTTP_POSITION_GRANTS" == fixed ]]; then
    csrf=$(cat "$fixture/csrf")
    empty_device_pin_status=$(curl -sS -b "$fixture/cookies" -c "$fixture/cookies" -o "$fixture/empty-device-pin-body" \
        -w '%{http_code}' --data-urlencode '_csrf_token='"$csrf" --data-urlencode 'workplace_id=6' \
        --data-urlencode 'device_id=6001' --data-urlencode 'confirm_action=1' "$origin$base/configuracion/admin-pin")
    empty_device_pin_rows=$("${maria[@]}" portal3_grants_test --batch --skip-column-names -e 'SELECT COUNT(*) FROM op_rh_v2_admin_pin')
    empty_device_pin_audit=$("${maria[@]}" portal3_grants_test --batch --skip-column-names -e "SELECT COUNT(*) FROM op_rh_v2_m11_configuration_audit WHERE actor_portal_user_id=638 AND entity_type='ADMIN_PIN' AND action='ISSUE'")
    if [[ "$empty_device_pin_status" == 303 && "$empty_device_pin_rows" == 0 && "$empty_device_pin_audit" == 0 ]]; then
        printf 'PASS configuration PIN issuance is rejected without a registered device and leaves no PIN or audit write\n'
        passes=$((passes + 1))
    else
        printf 'FAIL configuration PIN without a device returned %s rows=%s audit=%s\n' "$empty_device_pin_status" "$empty_device_pin_rows" "$empty_device_pin_audit"
        failures=$((failures + 1))
    fi
    "${maria[@]}" portal3_grants_test -e 'DROP TABLE op_rh_v2_localidades_zonas_horarias; CREATE TABLE op_rh_v2_localidades_zonas_horarias (id BIGINT UNSIGNED NOT NULL PRIMARY KEY,id_localidad INT NOT NULL,valido_desde DATE NOT NULL)' >/dev/null
    check 200 "$base/configuracion?workplace_id=6" 'Falló la lectura SQL de la zona horaria'
    "${maria[@]}" portal3_grants_test -e "DROP TABLE op_rh_v2_localidades_zonas_horarias; CREATE TABLE op_rh_v2_localidades_zonas_horarias (id BIGINT UNSIGNED NOT NULL PRIMARY KEY,id_localidad INT NOT NULL,valido_desde DATE NOT NULL,valido_hasta DATE NULL,timezone_iana VARCHAR(64) NOT NULL) ENGINE=InnoDB; INSERT INTO op_rh_v2_localidades_zonas_horarias (id,id_localidad,valido_desde,valido_hasta,timezone_iana) VALUES (1,6,'2026-12-29',NULL,'America/Mexico_City')" >/dev/null
fi
if [[ "$PORTAL3_SYSTEMS_HTTP_POSITION_GRANTS" == fixed ]]; then
    login 496
    grant "$panel/usuarios/638" checador.programacion.leer no deny "$saved"
    login 638
    check 200 "$base/configuracion?workplace_id=6" 'Se requiere permiso vigente de lectura de programación'
fi
check 200 "$base/horarios-turnos?workplace_id=6" 'data-edit-enabled="1"'
if rg -Fq 'm04-btn-new-template' "$fixture/body"; then
    printf 'PASS position 6 inheritance exposes local template creation to the Encargado\n'
    passes=$((passes + 1))
else
    printf 'FAIL position 6 inheritance did not expose local template creation\n'
    failures=$((failures + 1))
fi
csrf=$(cat "$fixture/csrf")
template_status=$(curl -sS -b "$fixture/cookies" -c "$fixture/cookies" -o "$fixture/station-template-create.json" \
    -w '%{http_code}' -H 'Content-Type: application/json' -H "X-CSRF-Token: $csrf" \
    --data-binary "{\"operation\":\"create\",\"workplace_id\":6,\"template_name\":\"Turno local del puesto 6\",\"template_type\":\"REGULAR\",\"segments\":[{\"tipo_segmento\":\"WORK\",\"hora_inicio_local\":\"08:00\",\"hora_fin_local\":\"16:00\",\"dia_offset_inicio\":0,\"dia_offset_fin\":0}],\"confirm_action\":\"1\",\"idempotency_key\":\"position-six-template-create-01\"}" \
    "$origin$base/horarios-turnos/plantillas")
if [[ "$template_status" == 201 ]] && rg -Fq '"ok":true' "$fixture/station-template-create.json"; then
    printf 'PASS Encargado creates a station-local template over authenticated HTTP\n'
    passes=$((passes + 1))
else
    printf 'FAIL Encargado template create returned %s\n' "$template_status"
    failures=$((failures + 1))
fi
template_key=$(python3 - "$fixture/station-template-create.json" <<'PY'
import json, sys
try:
    print(json.load(open(sys.argv[1]))['template']['clave'])
except Exception:
    print('')
PY
)
version_status=$(curl -sS -b "$fixture/cookies" -c "$fixture/cookies" -o "$fixture/station-template-version.json" \
    -w '%{http_code}' -H 'Content-Type: application/json' -H "X-CSRF-Token: $csrf" \
    --data-binary "{\"operation\":\"version\",\"workplace_id\":6,\"template_key\":\"$template_key\",\"expected_version\":1,\"template_name\":\"Turno local del puesto 6 v2\",\"segments\":[{\"tipo_segmento\":\"WORK\",\"hora_inicio_local\":\"09:00\",\"hora_fin_local\":\"17:00\",\"dia_offset_inicio\":0,\"dia_offset_fin\":0}],\"idempotency_key\":\"position-six-template-version-01\"}" \
    "$origin$base/horarios-turnos/plantillas")
if [[ -n "$template_key" && "$version_status" == 200 ]] && rg -Fq '"version":2' "$fixture/station-template-version.json"; then
    printf 'PASS local template version 2 is appended and read back\n'
    passes=$((passes + 1))
else
    printf 'FAIL station-local versioning returned %s\n' "$version_status"
    failures=$((failures + 1))
fi
local_version_rows=$("${maria[@]}" portal3_grants_test --batch --skip-column-names -e "SELECT COUNT(*) FROM op_rh_v2_turnos_plantillas WHERE clave='$template_key' AND scope='STATION' AND id_estacion=6")
local_audit_rows=$("${maria[@]}" portal3_grants_test --batch --skip-column-names -e "SELECT COUNT(*) FROM op_rh_v2_turnos_audit_log WHERE id_usuario_actor=638 AND id_estacion=6 AND operacion IN ('CREATE','VERSION') AND id_plantilla IN (SELECT id FROM op_rh_v2_turnos_plantillas WHERE clave='$template_key')")
if [[ "$local_version_rows" == 2 && "$local_audit_rows" == 2 ]]; then
    printf 'PASS local template versions and both audit entries persist in isolated MariaDB\n'
    passes=$((passes + 1))
else
    printf 'FAIL local template persistence/audit versions=%s audit=%s\n' "$local_version_rows" "$local_audit_rows"
    failures=$((failures + 1))
fi
"${maria[@]}" portal3_grants_test -e "INSERT INTO op_rh_v2_turnos_plantillas (clave,version,nombre,tipo_turno,scope,id_estacion,scope_id,es_activo,creado_por_usuario_id,creado_at,actualizado_at) VALUES ('GLOBAL_FIX',1,'Global fixture','REGULAR','GLOBAL',NULL,NULL,1,496,NOW(6),NOW(6))" >/dev/null
global_status=$(curl -sS -b "$fixture/cookies" -c "$fixture/cookies" -o "$fixture/global-template-attempt.json" \
    -w '%{http_code}' -H 'Content-Type: application/json' -H "X-CSRF-Token: $csrf" \
    --data-binary '{"operation":"version","workplace_id":6,"template_key":"GLOBAL_FIX","expected_version":1,"template_name":"Intento global","segments":[{"tipo_segmento":"WORK","hora_inicio_local":"08:00","hora_fin_local":"16:00","dia_offset_inicio":0,"dia_offset_fin":0}],"idempotency_key":"position-six-global-deny-01"}' \
    "$origin$base/horarios-turnos/plantillas")
global_versions=$("${maria[@]}" portal3_grants_test --batch --skip-column-names -e "SELECT COUNT(*) FROM op_rh_v2_turnos_plantillas WHERE clave='GLOBAL_FIX' AND scope='GLOBAL'")
if [[ "$global_status" == 403 && "$global_versions" == 1 ]]; then
    printf 'PASS Encargado cannot create a version of a global template\n'
    passes=$((passes + 1))
else
    printf 'FAIL global template modification returned %s rows=%s\n' "$global_status" "$global_versions"
    failures=$((failures + 1))
fi
out_of_scope_status=$(curl -sS -b "$fixture/cookies" -c "$fixture/cookies" -o "$fixture/out-of-scope-template.json" \
    -w '%{http_code}' -H 'Content-Type: application/json' -H "X-CSRF-Token: $csrf" \
    --data-binary '{"operation":"create","workplace_id":7,"template_name":"Fuera de alcance","template_type":"REGULAR","segments":[{"tipo_segmento":"WORK","hora_inicio_local":"08:00","hora_fin_local":"16:00","dia_offset_inicio":0,"dia_offset_fin":0}],"confirm_action":"1","idempotency_key":"position-six-outscope-01"}' \
    "$origin$base/horarios-turnos/plantillas")
if [[ "$out_of_scope_status" == 403 ]]; then
    printf 'PASS Encargado cannot create a template outside the authorized station\n'
    passes=$((passes + 1))
else
    printf 'FAIL out-of-scope template create returned %s\n' "$out_of_scope_status"
    failures=$((failures + 1))
fi

"${maria[@]}" portal3_grants_test -e "INSERT INTO op_rh_v2_dispositivos (id,uuid_dispositivo,id_estacion,nombre,estado) VALUES (6001,'fixture-only-reader-6001',101,'Lector Esmegas aislado',1)" >/dev/null
login 638
check 200 "$base/configuracion?workplace_id=6" 'Generar código'
csrf=$(cat "$fixture/csrf")
link_status=$(curl -sS -b "$fixture/cookies" -c "$fixture/cookies" -o "$fixture/link-token.json" \
    -w '%{http_code}' -H 'Accept: application/json' -H 'Content-Type: application/json' -H "X-CSRF-Token: $csrf" \
    --data-binary '{"workplace_id":6,"device_id":6001}' \
    "$origin$base/configuracion/vinculacion-lector/generar")
link_token_sha=$(python3 - "$fixture/link-token.json" <<'PY'
import hashlib, json, sys
try:
    token = json.load(open(sys.argv[1]))['token']
    print(hashlib.sha256(token.encode()).hexdigest() if len(token) == 64 else '')
except Exception:
    print('')
PY
)
stored_link_sha=$("${maria[@]}" portal3_grants_test --batch --skip-column-names -e "SELECT token_sha256 FROM op_rh_v2_device_link_tokens WHERE id_dispositivo=6001 ORDER BY id DESC LIMIT 1")
if [[ "$link_status" == 200 && -n "$link_token_sha" && "$link_token_sha" == "$stored_link_sha" ]]; then
    printf 'PASS Encargado generates a one-time station link token using DEVICE_LINK alone; only its digest persists\n'
    passes=$((passes + 1))
else
    printf 'FAIL station link-token issuance returned %s\n' "$link_status"
    failures=$((failures + 1))
fi
token_revoke_status=$(curl -sS -b "$fixture/cookies" -c "$fixture/cookies" -o "$fixture/link-token-revoke.json" \
    -w '%{http_code}' -H 'Accept: application/json' -H 'Content-Type: application/json' -H "X-CSRF-Token: $csrf" \
    --data-binary '{"workplace_id":6,"device_id":6001}' \
    "$origin$base/configuracion/vinculacion-lector/revocar-token")
token_revoked=$("${maria[@]}" portal3_grants_test --batch --skip-column-names -e "SELECT COUNT(*) FROM op_rh_v2_device_link_tokens WHERE id_dispositivo=6001 AND revocado_at_utc IS NOT NULL")
if [[ "$token_revoke_status" == 200 && "$token_revoked" == 1 ]]; then
    printf 'PASS pending link-token revocation persists through the scoped HTTP route\n'
    passes=$((passes + 1))
else
    printf 'FAIL pending token revocation returned %s rows=%s\n' "$token_revoke_status" "$token_revoked"
    failures=$((failures + 1))
fi
"${maria[@]}" portal3_grants_test -e "INSERT INTO op_rh_v2_dispositivo_credenciales (id,id_dispositivo,credential_key,secret_hash,estado,valido_desde,valido_hasta,creado_at,revocado_at) VALUES (7001,6001,'fixture-credential-7001','synthetic-hash','ACTIVE',UTC_TIMESTAMP(6)-INTERVAL 1 HOUR,NULL,UTC_TIMESTAMP(6),NULL); INSERT INTO op_rh_v2_device_biometric_grants (id,id_dispositivo,id_estacion,id_credencial,autorizado_por_usuario_id,valido_desde_utc,valido_hasta_utc,activo,revocado_at_utc) VALUES (8001,6001,101,7001,496,UTC_TIMESTAMP(6)-INTERVAL 1 HOUR,NULL,1,NULL)" >/dev/null
pin_status=$(curl -sS -b "$fixture/cookies" -c "$fixture/cookies" -o "$fixture/pin-issue-body" \
    -w '%{http_code}' --data-urlencode '_csrf_token='"$csrf" --data-urlencode 'workplace_id=6' \
    --data-urlencode 'device_id=6001' --data-urlencode 'confirm_action=1' \
    "$origin$base/configuracion/admin-pin")
pin_rows=$("${maria[@]}" portal3_grants_test --batch --skip-column-names -e "SELECT COUNT(*) FROM op_rh_v2_admin_pin WHERE actor_user_id=638 AND locality_id=6 AND state='PENDING'")
pin_lifetime=$("${maria[@]}" portal3_grants_test --batch --skip-column-names -e "SELECT TIMESTAMPDIFF(SECOND,issued_at_utc,expires_at_utc) FROM op_rh_v2_admin_pin WHERE actor_user_id=638 ORDER BY id DESC LIMIT 1")
pin_audit=$("${maria[@]}" portal3_grants_test --batch --skip-column-names -e "SELECT COUNT(*) FROM op_rh_v2_m11_configuration_audit WHERE actor_portal_user_id=638 AND permission_key='checador.admin_pin.emitir' AND entity_type='ADMIN_PIN' AND action='ISSUE'")
pin_hash_only=$("${maria[@]}" portal3_grants_test --batch --skip-column-names -e "SELECT COUNT(*) FROM op_rh_v2_admin_pin WHERE actor_user_id=638 AND pin_hash REGEXP '^[0-9]{6}$'")
if [[ "$pin_status" == 303 && "$pin_rows" == 1 && "$pin_lifetime" == 900 && "$pin_audit" == 1 && "$pin_hash_only" == 0 ]]; then
    printf 'PASS HTTP configuration PIN issue persists a 15-minute hash and audit without logging plaintext\n'
    passes=$((passes + 1))
else
    printf 'FAIL configuration PIN issue returned %s rows=%s lifetime=%s audit=%s\n' "$pin_status" "$pin_rows" "$pin_lifetime" "$pin_audit"
    failures=$((failures + 1))
fi
pin_uuid=$("${maria[@]}" portal3_grants_test --batch --skip-column-names -e "SELECT authorization_uuid FROM op_rh_v2_admin_pin WHERE actor_user_id=638 ORDER BY id DESC LIMIT 1")
pin_revoke_status=$(curl -sS -b "$fixture/cookies" -c "$fixture/cookies" -o "$fixture/pin-revoke-body" \
    -w '%{http_code}' --data-urlencode '_csrf_token='"$csrf" --data-urlencode 'workplace_id=6' \
    --data-urlencode 'confirm_action=1' "$origin$base/configuracion/admin-pin/$pin_uuid/revoke")
pin_revoked=$("${maria[@]}" portal3_grants_test --batch --skip-column-names -e "SELECT COUNT(*) FROM op_rh_v2_admin_pin WHERE authorization_uuid='$pin_uuid' AND state='REVOKED'")
pin_revoke_audit=$("${maria[@]}" portal3_grants_test --batch --skip-column-names -e "SELECT COUNT(*) FROM op_rh_v2_m11_configuration_audit WHERE actor_portal_user_id=638 AND permission_key='checador.admin_pin.revocar' AND entity_type='ADMIN_PIN' AND action='REVOKE'")
if [[ "$pin_revoke_status" == 303 && "$pin_revoked" == 1 && "$pin_revoke_audit" == 1 ]]; then
    printf 'PASS HTTP configuration PIN revocation persists with its own audit permission\n'
    passes=$((passes + 1))
else
    printf 'FAIL configuration PIN revocation returned %s state=%s audit=%s\n' "$pin_revoke_status" "$pin_revoked" "$pin_revoke_audit"
    failures=$((failures + 1))
fi
bio_denied_status=$(curl -sS -b "$fixture/cookies" -c "$fixture/cookies" -o "$fixture/biometric-denied.json" \
    -w '%{http_code}' -H 'Accept: application/json' -H 'Content-Type: application/json' -H "X-CSRF-Token: $csrf" \
    --data-binary '{"workplace_id":6,"device_id":6001}' \
    "$origin$base/configuracion/vinculacion-lector/revocar-biometria")
bio_grant_before=$("${maria[@]}" portal3_grants_test --batch --skip-column-names -e "SELECT COUNT(*) FROM op_rh_v2_device_biometric_grants WHERE id=8001 AND activo=1 AND revocado_at_utc IS NULL")
login 496
grant "$panel/puestos/6" checador.dispositivos.biometria.administrar no allow "$saved"
login 638
csrf=$(cat "$fixture/csrf")
bio_revoke_status=$(curl -sS -b "$fixture/cookies" -c "$fixture/cookies" -o "$fixture/biometric-revoke.json" \
    -w '%{http_code}' -H 'Accept: application/json' -H 'Content-Type: application/json' -H "X-CSRF-Token: $csrf" \
    --data-binary '{"workplace_id":6,"device_id":6001}' \
    "$origin$base/configuracion/vinculacion-lector/revocar-biometria")
bio_revoked=$("${maria[@]}" portal3_grants_test --batch --skip-column-names -e "SELECT COUNT(*) FROM op_rh_v2_device_biometric_grants WHERE id=8001 AND activo=0 AND revocado_at_utc IS NOT NULL")
bio_audit=$("${maria[@]}" portal3_grants_test --batch --skip-column-names -e "SELECT COUNT(*) FROM op_rh_v2_m11_configuration_audit WHERE actor_portal_user_id=638 AND permission_key='checador.dispositivos.biometria.administrar' AND entity_type='DEVICE_LINK' AND action='REVOKE_BIOMETRIC'")
if [[ "$bio_denied_status" == 403 && "$bio_grant_before" == 1 && "$bio_revoke_status" == 200 && "$bio_revoked" == 1 && "$bio_audit" == 1 ]]; then
    printf 'PASS biometric revocation requires its separate position capability and audits the biometric permission\n'
    passes=$((passes + 1))
else
    printf 'FAIL biometric authorization statuses=%s/%s revoked=%s audit=%s\n' "$bio_denied_status" "$bio_revoke_status" "$bio_revoked" "$bio_audit"
    failures=$((failures + 1))
fi
login 496
grant "$panel/usuarios/638" checador.admin_pin.emitir no deny "$saved"
login 638
csrf=$(cat "$fixture/csrf")
pin_denied_status=$(curl -sS -b "$fixture/cookies" -c "$fixture/cookies" -o "$fixture/pin-denied-body" \
    -w '%{http_code}' --data-urlencode '_csrf_token='"$csrf" --data-urlencode 'workplace_id=6' \
    --data-urlencode 'device_id=6001' --data-urlencode 'confirm_action=1' "$origin$base/configuracion/admin-pin")
pin_count_after_deny=$("${maria[@]}" portal3_grants_test --batch --skip-column-names -e "SELECT COUNT(*) FROM op_rh_v2_admin_pin WHERE actor_user_id=638")
if [[ "$pin_denied_status" == 303 && "$pin_count_after_deny" == 1 ]]; then
    printf 'PASS individual PIN denial blocks issuance despite the position allow\n'
    passes=$((passes + 1))
else
    printf 'FAIL individual PIN denial wrote a PIN or returned %s count=%s\n' "$pin_denied_status" "$pin_count_after_deny"
    failures=$((failures + 1))
fi

if [[ "$PORTAL3_SYSTEMS_HTTP_POSITION_GRANTS" == fixed ]]; then
    login 496
    grant "$panel/usuarios/638" checador.turnos.estacion.administrar no deny "$saved"
    login 638
    check 200 "$base/horarios-turnos?workplace_id=6" 'data-edit-enabled="0"'
    if ! rg -Fq 'm04-btn-new-template' "$fixture/body"; then
        printf 'PASS user denial hides the write affordance despite the position grant\n'
        passes=$((passes + 1))
    else
        printf 'FAIL denied user still sees local template creation\n'
        failures=$((failures + 1))
    fi
fi
csrf=$(cat "$fixture/csrf")
reject="permission_key=checador.programacion.leer&decision=allow&reason=$reason&expected_state=$(printf '%064d' 0)"
login 496
csrf=$(cat "$fixture/csrf")
check 200 "$panel/puestos/25" 'No puedes modificar las capacidades de tu propio puesto o usuario.' \
    --data "_csrf_token=$csrf&$reject&validity_mode=permanent&valid_from_local=2020-01-01T10:00"
check 403 "$panel/usuarios/496" '' --data "_csrf_token=$csrf&$reject"
check 419 "$position_route" '' --data "$reject"
printf 'POSITION_GRANT_HTTP_RESULT %d PASS / %d FAIL\n' "$passes" "$failures"
((failures == 0))
php tests/checador_systems_http_integration.php validate-grants
