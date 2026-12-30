# Sourced by the authenticated Systems HTTP suite after its helpers are loaded.
technical=checador.asistencia.remota.configuracion_tecnica
initial=checador.configuracion.asistencia.inicializar
target="$operational_panel/usuarios/496"
policy="$base/configuracion/politica-asistencia"
until=2099-01-02T00:00
today=$(php -r 'echo (new DateTimeImmutable("tomorrow", new DateTimeZone("America/Mexico_City")))->format("Y-m-d");')

sql "UPDATE tb_modulos_config SET estaciones_soportadas='[6,102]' WHERE modulo_key='checador';
    INSERT INTO tb_multiestacion_usuario (id_usuario,estaciones,departamentos_localidades) VALUES (496,'[6,102]','[]');
    INSERT INTO op_rh_v2_localidades_zonas_horarias (id_localidad,valido_desde,timezone_iana) VALUES (7,'2020-01-01','America/Mexico_City')"
"${maria[@]}" portal3_grants_test < docs/release/2026-12-30/ESMEGAS-PROD-SYS-FINAL-04-scoped-grant-schema.sql
sql "CREATE TABLE op_rh_v2_attendance_policy_versions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, workplace_id INT NOT NULL, policy_version INT NOT NULL,
  effective_from_local_date DATE NOT NULL, timezone_id VARCHAR(80) NOT NULL,
  retardo_tolerance_minutes SMALLINT NOT NULL, incidence_deadline_days SMALLINT NOT NULL,
  possible_absence_threshold_minutes SMALLINT, early_entry_allowed_minutes SMALLINT,
  duplicate_punch_window_minutes SMALLINT, exit_priority_window_minutes SMALLINT,
  incidence_authorization_rules_json JSON, actor_portal_user_id INT NOT NULL, source VARCHAR(32) NOT NULL,
  idempotency_key VARCHAR(64) NOT NULL, created_at_utc DATETIME NOT NULL,
  UNIQUE (workplace_id,policy_version), UNIQUE (workplace_id,effective_from_local_date),
  UNIQUE (workplace_id,idempotency_key)) ENGINE=InnoDB"

policy_request() {
    local locality=$1 operation=$2 key_id=$3
    printf '%s' "_csrf_token=$(cat "$fixture/csrf")&workplace_id=$locality&effective_from_local_date=$today&retardo_tolerance_minutes=10&incidence_deadline_days=5&possible_absence_threshold_minutes=45&early_entry_allowed_minutes=2&duplicate_punch_window_minutes=4&exit_priority_window_minutes=60&incidence_authorization_rules[AUTHORIZED_LATENESS]=1&incidence_authorization_rules[AUTHORIZED_EARLY_DEPARTURE]=1&incidence_authorization_rules[VACATION]=1&incidence_authorization_rules[PERMISSION]=0&incidence_authorization_rules[DISABILITY]=0&confirm_policy=1&idempotency_key=$key_id$operation"
}
init_fields='&initialize_policy=1&initialization_reason=Configuracion+sintetica+verificada'
login 496
no_remote_access
check 403 "$policy" 'permission_denied' -H 'Accept: application/json' --data "$(policy_request 6 "$init_fields" setup-denied)"
check 403 "$panel/usuarios/496" '' --data "_csrf_token=$(cat "$fixture/csrf")&permission_key=$initial&decision=allow"

login 639
for key in "$technical" "$initial"; do
    state=$(grant_data "$target")
    check 200 "$target" 'Selecciona una estación y una vigencia temporal' \
        --data "_csrf_token=$(cat "$fixture/csrf")&permission_key=$key&expected_state=$state&decision=allow&validity_mode=temporary&valid_from_local=$start&valid_until_local=$until&reason=Prueba+sin+estacion"
    check 200 "$target" 'La estación no está en el alcance' \
        --data "_csrf_token=$(cat "$fixture/csrf")&permission_key=$key&expected_state=$state&decision=allow&validity_mode=temporary&valid_from_local=$start&valid_until_local=$until&technical_workplace_id=8&reason=Prueba+estacion+fuera+de+alcance"
    save_decision "$target" allow "$start" "$until" 1 6
done
for key in checador.configuracion.leer checador.programacion.leer; do
    save_decision "$target" allow "$start" "$until"
done
assert_test 'Cuatro grants individuales con vigencia, actor independiente y auditoría' test "$(sql "
    SELECT COUNT(*) FROM op_rh_v2_permission_grants g
    JOIN op_rh_v2_m11_configuration_audit a ON a.entity_id=g.id AND a.permission_key=g.permission_key
    WHERE g.principal_type='USER' AND g.principal_id=496 AND g.granted=1
      AND g.updated_by_user_id=639 AND g.valid_until_utc IS NOT NULL AND a.action='SET_ALLOW'
")" = 4
login 496
assert_test 'Ambas concesiones técnicas guardan localidad 6 y el actor independiente' test "$(sql "
    SELECT COUNT(*) FROM op_rh_v2_permission_grants g
    JOIN op_rh_v2_m11_configuration_audit a ON a.entity_id=g.id AND a.permission_key=g.permission_key
    WHERE g.principal_type='USER' AND g.principal_id=496 AND g.permission_key IN ('$technical','$initial')
      AND g.technical_workplace_id=6 AND a.workplace_id=6 AND a.actor_portal_user_id=639
      AND JSON_EXTRACT(a.permission_change_json,'$.after.technical_workplace_id')=6
")" = 2
check 200 /api/module-context/set '"ok":true' -H "X-CSRF-Token: $(cat "$fixture/csrf")" -H 'Content-Type: application/json' \
    --data '{"module_key":"checador","id_estacion":7}'
check 200 "$base" 'Estación dos'
assert_test 'La tarjeta remota queda fuera de la estación 7 pese al alcance general' absent "$remote?workplace_id=7"
check 200 /api/module-context/set '"ok":true' -H "X-CSRF-Token: $(cat "$fixture/csrf")" -H 'Content-Type: application/json' \
    --data '{"module_key":"checador","id_estacion":6}'
check 200 "$base" "$remote?workplace_id=6"
assert_test 'Portada incluye el destino canónico de Reglas de asistencia' present 'configuracion#reglas-asistencia'
assert_test 'Portada incluye Periodos laborales para Sistemas' present 'configuracion-periodos'
check 200 /home "href=\"$remote\""
check 200 /menu-do 'checador-asistencia-remota'
check 200 "$remote" 'data-technical-only="1"'
check 200 "$remote?workplace_id=6" 'Esmegas'
check 200 "$base" "$remote?workplace_id=6"
check 403 "$remote?workplace_id=7" ''
check 200 "$remote/datos" 'Colaborador de prueba' -H "X-CSRF-Token: $(cat "$fixture/csrf")"     -H 'Content-Type: application/json' --data '{"workplace_id":6,"draw":1,"start":0,"length":25,"search":{"value":"","regex":false},"order":[]}'
assert_test 'La consulta excluye personal de otra estación' absent 'Colaborador fuera de alcance'
check 403 "$remote/autorizar" 'permission_denied' --data "_csrf_token=$(cat "$fixture/csrf")&workplace_id=6&identity_id=1&mode=PERMANENT&valid_from_local=$worker_start&reason=Fixture+restringido"
check 403 "$remote/revocar" 'permission_denied' --data "_csrf_token=$(cat "$fixture/csrf")&workplace_id=6&authorization_id=1&reason=Fixture+restringido"
check 403 "$remote/adscripcion/confirmar" 'permission_denied' --data "_csrf_token=$(cat "$fixture/csrf")&worker_id=601"
check 200 "$remote/historial" '"success":true' --data "_csrf_token=$(cat "$fixture/csrf")&workplace_id=6&worker_id=601"
sql "UPDATE tb_usuarios SET id_gas=6 WHERE id=640; INSERT INTO op_rh_personal VALUES (603,1,6,6,'Segundo colaborador de prueba',603); INSERT INTO op_rh_personal_localidad_version (worker_id,workplace_id,valid_from_utc,recorded_at_utc,recorded_by) VALUES (603,6,'2020-01-01','2020-01-01',639)"
check 200 "$remote/cuentas" 'synthetic-g' --data "_csrf_token=$(cat "$fixture/csrf")&workplace_id=6&worker_id=603&search=640"
check 200 "$remote/vincular" '"success":true' --data "_csrf_token=$(cat "$fixture/csrf")&workplace_id=6&worker_id=603&account_id=640&reason=Vinculo+sintetico+Esmegas"
identity=$(sql "SELECT id FROM op_rh_v2_portal_worker_identity WHERE id_personal=603 AND estado='ACTIVE'")
check 200 "$remote/vincular/desvincular" '"success":true' --data "_csrf_token=$(cat "$fixture/csrf")&workplace_id=6&worker_id=603&identity_id=$identity&current_account_id=640&reason=Reversion+sintetica+Esmegas"
assert_test 'Vínculo y revocación de identidad registran actor y capacidad técnica' test "$(sql "
    SELECT COUNT(*) FROM op_rh_v2_portal_worker_identity_audit
    WHERE identity_id='${identity:-0}' AND actor_usuario_id=496
      AND permission_key='checador.identidad.trabajador.vincular'
      AND JSON_UNQUOTE(JSON_EXTRACT(authorization_json,'$.permission'))='$technical'
")" = 2
assert_test 'El acceso técnico no escribe autorizaciones laborales' test "$(sql 'SELECT COUNT(*) FROM op_rh_v2_portal_remote_attendance_authorizations')" = 0

check 200 "$base/configuracion" 'Configuración inicial pendiente'
check 403 "$policy" 'permission_denied' -H 'Accept: application/json' --data "$(policy_request 7 "$init_fields" setup-other)"
check 419 "$policy" '' -H 'Accept: application/json' --data "workplace_id=6"
login 496
check 403 "$policy" 'permission_denied' -H 'Accept: application/json' --data "$(policy_request 6 '' setup-edit)"
check 422 "$policy" 'first_policy_rules_required' -H 'Accept: application/json'     --data "$(policy_request 6 "$init_fields" setup-incomplete | sed 's/&incidence_authorization_rules\[VACATION\]=1//')"
assert_test 'Una política incompleta no deja filas ni una inicialización parcial' test "$(sql 'SELECT COUNT(*) FROM op_rh_v2_attendance_policy_versions')" = 0

sql "CREATE TRIGGER fixture_block_policy_audit BEFORE INSERT ON op_rh_v2_m11_configuration_audit FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture audit failure'"
check 503 "$policy" 'attendance_policy_write_failed' -H 'Accept: application/json' --data "$(policy_request 6 "$init_fields" setup-audit-failure)"
assert_test 'El fallo de auditoría revierte la política inicial' test "$(sql 'SELECT COUNT(*) FROM op_rh_v2_attendance_policy_versions')" = 0
sql 'DROP TRIGGER fixture_block_policy_audit'
# Separate session cookies avoid PHP's per-session lock during this race.
for n in 1 2; do curl -fsS -c "$fixture/race-cookie-$n" "$origin/__fixture/login?user=496" -o "$fixture/race-csrf-$n"; done
for n in 1 2; do
    race_post=$(policy_request 6 "$init_fields" "setup-race-$n")
    race_post="_csrf_token=$(cat "$fixture/race-csrf-$n")&${race_post#*&}"
    curl -sS -b "$fixture/race-cookie-$n" -o "$fixture/race-body-$n" -w '%{http_code}\n'         -H 'Accept: application/json' --data "$race_post" "$origin$policy" > "$fixture/race-result-$n" &
    if [[ "$n" == 1 ]]; then first=$!; else second=$!; fi
done
wait "$first" "$second"
assert_test 'Dos solicitudes de inicialización producen un 200 y un 409' test "$(sort "$fixture/race-result-1" "$fixture/race-result-2")" = $'200\n409'
assert_test 'Una única versión persiste con reglas, motivo, vigencia y auditoría M11' test "$(sql "
    SELECT COUNT(*) FROM op_rh_v2_attendance_policy_versions p
    JOIN op_rh_v2_m11_configuration_audit a ON a.workplace_id=p.workplace_id AND a.entity_id=p.id
    WHERE p.workplace_id=6 AND p.policy_version=1 AND p.actor_portal_user_id=496
      AND JSON_LENGTH(p.incidence_authorization_rules_json)=5 AND a.actor_portal_user_id=496
      AND a.action='POLICY_INITIALIZED' AND a.permission_key='$initial'
      AND JSON_UNQUOTE(JSON_EXTRACT(a.permission_change_json,'$.effective_from_local_date'))='$today'
      AND JSON_UNQUOTE(JSON_EXTRACT(a.permission_change_json,'$.reason'))='Configuracion sintetica verificada'
")" = 1
check 409 "$policy" 'policy_already_initialized' -H 'Accept: application/json' --data "$(policy_request 6 "$init_fields" setup-retry)"
check 200 "$base/configuracion" ''
assert_test 'La acción inicial desaparece al programarse la primera política' absent 'Inicializar configuración'
check 403 "$policy" 'permission_denied' -H 'Accept: application/json' --data "$(policy_request 6 '' setup-edit-after)"
sql "UPDATE op_rh_v2_attendance_policy_versions SET effective_from_local_date='2020-01-01' WHERE workplace_id=6"
check 409 "$policy" 'policy_already_initialized' -H 'Accept: application/json' --data "$(policy_request 6 "$init_fields" setup-history)"
sql "INSERT INTO op_rh_v2_permission_grants (permission_key,principal_type,principal_id,active,granted,valid_from_utc) VALUES
    ('checador.configuracion.leer','POSITION',6,1,1,'2020-01-01'),
    ('checador.configuracion.leer','POSITION',13,1,1,'2020-01-01'),
    ('checador.configuracion.retardo_incidencias.editar','POSITION',13,1,1,'2020-01-01'),
    ('checador.configuracion.incidencias_autorizacion.editar','POSITION',13,1,1,'2020-01-01')"
login 638
check 200 "$base/configuracion" 'Reglas de asistencia'
assert_test 'Encargado conserva consulta y no recibe acción de inicialización' absent 'Inicializar configuración'
check 403 "$policy" 'permission_denied' -H 'Accept: application/json' --data "$(policy_request 6 "$init_fields" setup-encargado)"
login 639
check 200 "$policy" '"ok":true' -H 'Accept: application/json' --data "$(policy_request 6 '' setup-direction)"
assert_test 'Dirección conserva la publicación ordinaria de una nueva vigencia' test "$(sql "
    SELECT COUNT(*) FROM op_rh_v2_attendance_policy_versions WHERE workplace_id=6 AND policy_version=2 AND actor_portal_user_id=639
")" = 1
login 639
for key in "$technical" "$initial"; do
    save_decision "$target" allow 2000-01-01T00:00 2001-01-01T00:00 1 6
done
login 496
no_remote_access
check 403 "$policy" 'permission_denied' -H 'Accept: application/json' --data "$(policy_request 6 "$init_fields" setup-expired)"
login 639
for key in "$technical" "$initial"; do
    save_decision "$target" deny "$start" "$until"
done
login 496
no_remote_access
check 403 "$policy" 'permission_denied' -H 'Accept: application/json' --data "$(policy_request 6 "$init_fields" setup-individual-denial)"
assert_test 'Multiestación 496 conserva sus estaciones originales [6,102]' test "$(sql "SELECT estaciones FROM tb_multiestacion_usuario WHERE id_usuario=496 AND activo=1")" = '[6,102]'
verify_preflight() {
    "${maria[@]}" portal3_grants_test < docs/release/2026-12-30/ESMEGAS-PROD-SYS-FINAL-01-preflight.sql > /dev/null
}
assert_test 'El preflight de solo lectura se ejecuta sobre el esquema aislado' verify_preflight
printf 'SYSTEMS_SETUP_HTTP %d PASS / %d FAIL\n' "$passes" "$failures"
((failures == 0))
