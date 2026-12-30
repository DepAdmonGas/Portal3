# Sourced by the Systems HTTP runner after the isolated server is ready.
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
    checador-v2-dispositivos.leer checador.configuracion.lectores.leer; do
    grant "$position_route" "$key" no allow "$affected_marker"
done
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

if [[ "$PORTAL3_SYSTEMS_HTTP_POSITION_GRANTS" == fixed ]]; then
    grant "$panel/usuarios/638" checador.programacion.leer no deny "$saved"
fi
csrf=$(cat "$fixture/csrf")
reject="permission_key=checador.programacion.leer&decision=allow&reason=$reason&expected_state=$(printf '%064d' 0)"
check 200 "$panel/puestos/25" 'No puedes modificar las capacidades de tu propio puesto o usuario.' \
    --data "_csrf_token=$csrf&$reject&validity_mode=permanent&valid_from_local=2020-01-01T10:00"
check 403 "$panel/usuarios/496" '' --data "_csrf_token=$csrf&$reject"
check 419 "$position_route" '' --data "$reject"
printf 'POSITION_GRANT_HTTP_RESULT %d PASS / %d FAIL\n' "$passes" "$failures"
((failures == 0))
php tests/checador_systems_http_integration.php validate-grants
