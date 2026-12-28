#!/usr/bin/env bash
set -Eeuo pipefail
umask 077

usage() {
  cat <<'USAGE'
Uso:
  APPLY_MANUAL.sh --defaults-extra-file ARCHIVO --environment preprod|production \
    --schema ESQUEMA --preflight
  APPLY_MANUAL.sh --defaults-extra-file ARCHIVO --environment preprod|production \
    --schema ESQUEMA --apply-core --confirm-schema ESQUEMA
  APPLY_MANUAL.sh --defaults-extra-file ARCHIVO --environment preprod|production \
    --schema ESQUEMA --apply-limited --confirm-schema ESQUEMA

El archivo de opciones debe existir, ser regular, no ser enlace simbólico y tener
modo 0400 o 0600. El wrapper no lo crea, lee ni imprime.
USAGE
}

die() { printf 'BLOQUEADO: %s\n' "$*" >&2; exit 2; }
cnf=''; environment=''; schema=''; action=''; confirm_schema=''
while (($#)); do
  case "$1" in
    --defaults-extra-file) (($# >= 2)) || { usage >&2; exit 2; }; cnf=$2; shift 2 ;;
    --environment) (($# >= 2)) || { usage >&2; exit 2; }; environment=$2; shift 2 ;;
    --schema) (($# >= 2)) || { usage >&2; exit 2; }; schema=$2; shift 2 ;;
    --confirm-schema) (($# >= 2)) || { usage >&2; exit 2; }; confirm_schema=$2; shift 2 ;;
    --preflight|--apply-core|--apply-limited)
      [[ -z "$action" ]] || die 'indica una sola operación.'; action=$1; shift ;;
    -h|--help) usage; exit 0 ;;
    *) usage >&2; die "argumento no reconocido: $1" ;;
  esac
done

[[ -n "$cnf" && -n "$environment" && -n "$schema" && -n "$action" ]] || { usage >&2; exit 2; }
[[ "$cnf" = /* && -f "$cnf" && ! -L "$cnf" ]] || die 'el archivo de opciones debe ser una ruta absoluta a un archivo regular que no sea enlace.'
cnf_mode=$(stat -c '%a' -- "$cnf") || die 'no se pudo validar el modo del archivo de opciones.'
[[ "$cnf_mode" == 400 || "$cnf_mode" == 600 ]] || die 'el archivo de opciones debe tener modo 0400 o 0600.'
[[ "$schema" =~ ^[A-Za-z0-9_]{1,64}$ ]] || die 'nombre de esquema inválido.'
[[ "${schema,,}" != psa ]] || die 'el esquema psa está prohibido.'
case "$environment" in
  preprod) [[ "$schema" == bd_admongas_v2_preprod ]] || die 'preprod requiere el esquema confirmado bd_admongas_v2_preprod.' ;;
  production) [[ "${schema,,}" != *_preprod ]] || die 'el esquema indicado parece ser de preproducción.' ;;
  *) die 'environment debe ser preprod o production.' ;;
esac
if [[ "$action" != --preflight ]]; then
  [[ "$confirm_schema" == "$schema" ]] || die 'confirma literalmente el mismo esquema con --confirm-schema.'
else
  [[ -z "$confirm_schema" ]] || die '--confirm-schema solo se usa para una operación de escritura.'
fi

client=${MARIADB_BIN:-mariadb}
command -v "$client" >/dev/null 2>&1 || die "no se encontró el cliente MariaDB '$client'."
command -v sha256sum >/dev/null 2>&1 || die 'sha256sum no está disponible.'
script_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
repo_root=$(cd -- "$script_dir/../../../.." && pwd -P)
pkg_rel='docs/release/2026-12-29/PREPROD_FINAL_PORTAL3_06'
cd -- "$repo_root"
[[ -f "$pkg_rel/SHA256SUMS" ]] || die 'falta SHA256SUMS; el paquete no está completo.'
sha256sum --check --status "$pkg_rel/SHA256SUMS" || die 'falló la verificación SHA-256 del paquete o de una migración canónica.'

db() {
  MYSQL_HISTFILE=/dev/null "$client" "--defaults-extra-file=$cnf" --batch --skip-column-names --raw \
    --database="$schema" "$@"
}
scalar() { db --execute "$1"; }
expect_count() {
  local label=$1 sql=$2 expected=$3 got
  got=$(scalar "$sql") || die "falló la consulta de preflight: $label."
  [[ "$got" == "$expected" ]] || die "$label: esperado $expected, obtenido $got."
}

selected_schema=$(scalar 'SELECT DATABASE()') || die 'no se pudo consultar DATABASE().'
[[ "$selected_schema" == "$schema" ]] || die "el cliente seleccionó '$selected_schema' y se pidió '$schema'."
server_version=$(scalar 'SELECT VERSION()') || die 'no se pudo consultar VERSION().'
[[ "$server_version" == 10.11.*MariaDB* ]] || die "versión no ensayada; se requiere MariaDB 10.11.x y se detectó '$server_version'."
printf 'ENVIRONMENT=%s\nSCHEMA=%s\nSERVER_VERSION=%s\n' "$environment" "$selected_schema" "$server_version"

expect_count 'tablas base requeridas InnoDB' \
  "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' AND ENGINE='InnoDB' AND TABLE_NAME IN ('tb_usuarios','op_rh_personal','op_rh_localidades')" 3
expect_count 'claves primarias requeridas INT signed' \
  "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND DATA_TYPE='int' AND COLUMN_TYPE NOT LIKE '%unsigned%' AND ((TABLE_NAME='tb_usuarios' AND COLUMN_NAME='id') OR (TABLE_NAME='op_rh_personal' AND COLUMN_NAME='id') OR (TABLE_NAME='op_rh_localidades' AND COLUMN_NAME='id'))" 3
expect_count 'claves requeridas indexadas como PRIMARY KEY' \
  "SELECT COUNT(DISTINCT TABLE_NAME) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND INDEX_NAME='PRIMARY' AND COLUMN_NAME='id' AND TABLE_NAME IN ('tb_usuarios','op_rh_personal','op_rh_localidades')" 3

state_identity() {
  local tables columns column_contract engines primary_keys fk fk_rules index_total index_contract generated checks check_contract triggers trigger_total trigger_contract
  tables=$(scalar "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' AND TABLE_NAME IN ('op_rh_v2_portal_worker_identity','op_rh_v2_portal_worker_identity_audit')") || die 'no se pudo leer estado de identidad.'
  columns=$(scalar "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('op_rh_v2_portal_worker_identity','op_rh_v2_portal_worker_identity_audit')") || die 'no se pudo leer columnas de identidad.'
  engines=$(scalar "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND ENGINE='InnoDB' AND TABLE_COLLATION='utf8mb4_unicode_ci' AND TABLE_NAME IN ('op_rh_v2_portal_worker_identity','op_rh_v2_portal_worker_identity_audit')") || die 'no se pudo leer motores/collations de identidad.'
  column_contract=$(scalar "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND ((TABLE_NAME='op_rh_v2_portal_worker_identity' AND ((COLUMN_NAME='id' AND DATA_TYPE='bigint' AND COLUMN_TYPE LIKE '%unsigned%' AND IS_NULLABLE='NO' AND EXTRA LIKE '%auto_increment%') OR (COLUMN_NAME IN ('id_usuario','id_personal','asignado_por_usuario_id') AND DATA_TYPE='int' AND COLUMN_TYPE NOT LIKE '%unsigned%' AND IS_NULLABLE='NO') OR (COLUMN_NAME='revocado_por_usuario_id' AND DATA_TYPE='int' AND COLUMN_TYPE NOT LIKE '%unsigned%' AND IS_NULLABLE='YES') OR (COLUMN_NAME='valido_desde_utc' AND DATA_TYPE='datetime' AND DATETIME_PRECISION=6 AND IS_NULLABLE='NO') OR (COLUMN_NAME='valido_hasta_utc' AND DATA_TYPE='datetime' AND DATETIME_PRECISION=6 AND IS_NULLABLE='YES') OR (COLUMN_NAME='estado' AND DATA_TYPE='enum' AND COLUMN_TYPE LIKE '%ACTIVE%' AND COLUMN_TYPE LIKE '%REVOKED%' AND IS_NULLABLE='NO' AND COLUMN_DEFAULT LIKE '%ACTIVE%') OR (COLUMN_NAME='motivo' AND DATA_TYPE='varchar' AND CHARACTER_MAXIMUM_LENGTH=500 AND IS_NULLABLE='NO') OR (COLUMN_NAME='autorizacion_json' AND DATA_TYPE='longtext' AND CHARACTER_SET_NAME='utf8mb4' AND COLLATION_NAME='utf8mb4_bin' AND IS_NULLABLE='NO') OR (COLUMN_NAME='creado_at_utc' AND DATA_TYPE='datetime' AND DATETIME_PRECISION=6 AND IS_NULLABLE='NO') OR (COLUMN_NAME='revocado_at_utc' AND DATA_TYPE='datetime' AND DATETIME_PRECISION=6 AND IS_NULLABLE='YES') OR (COLUMN_NAME='motivo_revocacion' AND DATA_TYPE='varchar' AND CHARACTER_MAXIMUM_LENGTH=500 AND IS_NULLABLE='YES') OR (COLUMN_NAME='autorizacion_revocacion_json' AND DATA_TYPE='longtext' AND CHARACTER_SET_NAME='utf8mb4' AND COLLATION_NAME='utf8mb4_bin' AND IS_NULLABLE='YES') OR (COLUMN_NAME IN ('active_user_key','active_worker_key') AND DATA_TYPE='int' AND COLUMN_TYPE NOT LIKE '%unsigned%' AND IS_NULLABLE='YES' AND EXTRA LIKE '%STORED GENERATED%'))) OR (TABLE_NAME='op_rh_v2_portal_worker_identity_audit' AND ((COLUMN_NAME='id' AND DATA_TYPE='bigint' AND COLUMN_TYPE LIKE '%unsigned%' AND IS_NULLABLE='NO' AND EXTRA LIKE '%auto_increment%') OR (COLUMN_NAME='identity_id' AND DATA_TYPE='bigint' AND COLUMN_TYPE LIKE '%unsigned%' AND IS_NULLABLE='NO') OR (COLUMN_NAME='actor_usuario_id' AND DATA_TYPE='int' AND COLUMN_TYPE NOT LIKE '%unsigned%' AND IS_NULLABLE='NO') OR (COLUMN_NAME='event_type' AND DATA_TYPE='enum' AND COLUMN_TYPE LIKE '%LINK%' AND COLUMN_TYPE LIKE '%REVOKE%' AND IS_NULLABLE='NO') OR (COLUMN_NAME='permission_key' AND DATA_TYPE='varchar' AND CHARACTER_MAXIMUM_LENGTH=100 AND CHARACTER_SET_NAME='ascii' AND COLLATION_NAME='ascii_bin' AND IS_NULLABLE='NO') OR (COLUMN_NAME IN ('authorization_json','before_json','after_json') AND DATA_TYPE='longtext' AND CHARACTER_SET_NAME='utf8mb4' AND COLLATION_NAME='utf8mb4_bin' AND IS_NULLABLE='NO') OR (COLUMN_NAME='motivo' AND DATA_TYPE='varchar' AND CHARACTER_MAXIMUM_LENGTH=500 AND IS_NULLABLE='NO') OR (COLUMN_NAME='created_at_utc' AND DATA_TYPE='datetime' AND DATETIME_PRECISION=6 AND IS_NULLABLE='NO'))))") || die 'no se pudo validar columnas críticas de identidad.'
  primary_keys=$(scalar "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND INDEX_NAME='PRIMARY' AND NON_UNIQUE=0 AND SEQ_IN_INDEX=1 AND COLUMN_NAME='id' AND TABLE_NAME IN ('op_rh_v2_portal_worker_identity','op_rh_v2_portal_worker_identity_audit')") || die 'no se pudo validar PK de identidad.'
  fk=$(scalar "SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONCAT(CONSTRAINT_NAME,'|',COLUMN_NAME,'|',REFERENCED_TABLE_NAME,'|',REFERENCED_COLUMN_NAME) IN ('fk_remote03_identity_user|id_usuario|tb_usuarios|id','fk_remote03_identity_worker|id_personal|op_rh_personal|id','fk_remote03_identity_assigned_by|asignado_por_usuario_id|tb_usuarios|id','fk_remote03_identity_revoked_by|revocado_por_usuario_id|tb_usuarios|id','fk_remote03_identity_audit_identity|identity_id|op_rh_v2_portal_worker_identity|id','fk_remote03_identity_audit_actor|actor_usuario_id|tb_usuarios|id')") || die 'no se pudo validar FKs de identidad.'
  fk_rules=$(scalar "SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_NAME IN ('fk_remote03_identity_user','fk_remote03_identity_worker','fk_remote03_identity_assigned_by','fk_remote03_identity_revoked_by','fk_remote03_identity_audit_identity','fk_remote03_identity_audit_actor') AND DELETE_RULE='RESTRICT' AND UPDATE_RULE='RESTRICT'") || die 'no se pudieron validar reglas de FK de identidad.'
  index_total=$(scalar "SELECT COUNT(*) FROM (SELECT TABLE_NAME,INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('op_rh_v2_portal_worker_identity','op_rh_v2_portal_worker_identity_audit') GROUP BY TABLE_NAME,INDEX_NAME) AS idx") || die 'no se pudieron contar índices de identidad.'
  index_contract=$(scalar "SELECT COUNT(*) FROM (SELECT TABLE_NAME,INDEX_NAME,NON_UNIQUE,GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ',') AS columns_ordered FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('op_rh_v2_portal_worker_identity','op_rh_v2_portal_worker_identity_audit') GROUP BY TABLE_NAME,INDEX_NAME,NON_UNIQUE HAVING (TABLE_NAME='op_rh_v2_portal_worker_identity' AND INDEX_NAME='PRIMARY' AND NON_UNIQUE=0 AND columns_ordered='id') OR (TABLE_NAME='op_rh_v2_portal_worker_identity_audit' AND INDEX_NAME='PRIMARY' AND NON_UNIQUE=0 AND columns_ordered='id') OR (TABLE_NAME='op_rh_v2_portal_worker_identity' AND INDEX_NAME='uq_remote03_identity_active_user' AND NON_UNIQUE=0 AND columns_ordered='active_user_key') OR (TABLE_NAME='op_rh_v2_portal_worker_identity' AND INDEX_NAME='uq_remote03_identity_active_worker' AND NON_UNIQUE=0 AND columns_ordered='active_worker_key') OR (TABLE_NAME='op_rh_v2_portal_worker_identity' AND INDEX_NAME='ix_remote03_identity_worker_history' AND NON_UNIQUE=1 AND columns_ordered='id_personal,id') OR (TABLE_NAME='op_rh_v2_portal_worker_identity' AND INDEX_NAME='ix_remote03_identity_user_history' AND NON_UNIQUE=1 AND columns_ordered='id_usuario,id') OR (TABLE_NAME='op_rh_v2_portal_worker_identity_audit' AND INDEX_NAME='ix_remote03_identity_audit_history' AND NON_UNIQUE=1 AND columns_ordered='identity_id,id')) AS idx") || die 'no se pudo validar orden/tipo de índices de identidad.'
  generated=$(scalar "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_v2_portal_worker_identity' AND COLUMN_NAME IN ('active_user_key','active_worker_key') AND EXTRA LIKE '%STORED GENERATED%' AND LOWER(REPLACE(REPLACE(REPLACE(REPLACE(GENERATION_EXPRESSION,'\`',''),' ',''),'(',''),')','')) IN ('casewhenestado=''active''thenid_usuarioelsenullend','casewhenestado=''active''thenid_personalelsenullend')") || die 'no se pudieron validar expresiones de identidad activa.'
  checks=$(scalar "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME IN ('op_rh_v2_portal_worker_identity','op_rh_v2_portal_worker_identity_audit') AND CONSTRAINT_TYPE='CHECK'") || die 'no se pudieron contar CHECK de identidad.'
  check_contract=$(scalar "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS t JOIN information_schema.CHECK_CONSTRAINTS c ON c.CONSTRAINT_SCHEMA=t.CONSTRAINT_SCHEMA AND c.CONSTRAINT_NAME=t.CONSTRAINT_NAME WHERE t.CONSTRAINT_SCHEMA=DATABASE() AND t.CONSTRAINT_TYPE='CHECK' AND ((t.TABLE_NAME='op_rh_v2_portal_worker_identity' AND ((t.CONSTRAINT_NAME='chk_remote03_identity_validity' AND LOWER(c.CHECK_CLAUSE) LIKE '%valido_hasta_utc%' AND LOWER(c.CHECK_CLAUSE) LIKE '%valido_desde_utc%') OR (t.CONSTRAINT_NAME='chk_remote03_identity_reason' AND LOWER(c.CHECK_CLAUSE) LIKE '%motivo%') OR (t.CONSTRAINT_NAME='chk_remote03_identity_authorization_json' AND LOWER(c.CHECK_CLAUSE) LIKE '%json_valid%') OR (t.CONSTRAINT_NAME='chk_remote03_identity_state' AND LOWER(c.CHECK_CLAUSE) LIKE '%active%' AND LOWER(c.CHECK_CLAUSE) LIKE '%revoked%' AND LOWER(c.CHECK_CLAUSE) LIKE '%revocado%'))) OR (t.TABLE_NAME='op_rh_v2_portal_worker_identity_audit' AND ((t.CONSTRAINT_NAME='chk_remote03_identity_audit_authorization_json' AND LOWER(c.CHECK_CLAUSE) LIKE '%authorization_json%' AND LOWER(c.CHECK_CLAUSE) LIKE '%json_valid%') OR (t.CONSTRAINT_NAME='chk_remote03_identity_audit_before_json' AND LOWER(c.CHECK_CLAUSE) LIKE '%before_json%' AND LOWER(c.CHECK_CLAUSE) LIKE '%json_valid%') OR (t.CONSTRAINT_NAME='chk_remote03_identity_audit_after_json' AND LOWER(c.CHECK_CLAUSE) LIKE '%after_json%' AND LOWER(c.CHECK_CLAUSE) LIKE '%json_valid%'))))") || die 'no se pudieron validar cláusulas CHECK de identidad.'
  triggers=$(scalar "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME IN ('trg_remote03_identity_before_insert','trg_remote03_identity_before_update','trg_remote03_identity_before_delete','trg_remote03_identity_after_insert_audit','trg_remote03_identity_after_update_audit','trg_remote03_identity_audit_before_update','trg_remote03_identity_audit_before_delete')") || die 'no se pudieron contar triggers de identidad.'
  trigger_total=$(scalar "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE IN ('op_rh_v2_portal_worker_identity','op_rh_v2_portal_worker_identity_audit')") || die 'no se pudo contar total de triggers de identidad.'
  trigger_contract=$(scalar "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND ((TRIGGER_NAME='trg_remote03_identity_before_insert' AND EVENT_OBJECT_TABLE='op_rh_v2_portal_worker_identity' AND ACTION_TIMING='BEFORE' AND EVENT_MANIPULATION='INSERT' AND LOWER(REPLACE(ACTION_STATEMENT,'\`','')) LIKE '%new.estado%' AND LOWER(ACTION_STATEMENT) LIKE '%json_valid%' AND LOWER(ACTION_STATEMENT) LIKE '%signal sqlstate%') OR (TRIGGER_NAME='trg_remote03_identity_before_update' AND EVENT_OBJECT_TABLE='op_rh_v2_portal_worker_identity' AND ACTION_TIMING='BEFORE' AND EVENT_MANIPULATION='UPDATE' AND LOWER(REPLACE(ACTION_STATEMENT,'\`','')) LIKE '%old.estado%' AND LOWER(REPLACE(ACTION_STATEMENT,'\`','')) LIKE '%new.estado%' AND LOWER(ACTION_STATEMENT) LIKE '%json_valid%' AND LOWER(ACTION_STATEMENT) LIKE '%signal sqlstate%') OR (TRIGGER_NAME='trg_remote03_identity_before_delete' AND EVENT_OBJECT_TABLE='op_rh_v2_portal_worker_identity' AND ACTION_TIMING='BEFORE' AND EVENT_MANIPULATION='DELETE' AND LOWER(ACTION_STATEMENT) LIKE '%signal sqlstate%') OR (TRIGGER_NAME='trg_remote03_identity_after_insert_audit' AND EVENT_OBJECT_TABLE='op_rh_v2_portal_worker_identity' AND ACTION_TIMING='AFTER' AND EVENT_MANIPULATION='INSERT' AND LOWER(ACTION_STATEMENT) LIKE '%op_rh_v2_portal_worker_identity_audit%' AND LOWER(ACTION_STATEMENT) LIKE '%link%') OR (TRIGGER_NAME='trg_remote03_identity_after_update_audit' AND EVENT_OBJECT_TABLE='op_rh_v2_portal_worker_identity' AND ACTION_TIMING='AFTER' AND EVENT_MANIPULATION='UPDATE' AND LOWER(ACTION_STATEMENT) LIKE '%op_rh_v2_portal_worker_identity_audit%' AND LOWER(ACTION_STATEMENT) LIKE '%revoke%') OR (TRIGGER_NAME='trg_remote03_identity_audit_before_update' AND EVENT_OBJECT_TABLE='op_rh_v2_portal_worker_identity_audit' AND ACTION_TIMING='BEFORE' AND EVENT_MANIPULATION='UPDATE' AND LOWER(ACTION_STATEMENT) LIKE '%signal sqlstate%') OR (TRIGGER_NAME='trg_remote03_identity_audit_before_delete' AND EVENT_OBJECT_TABLE='op_rh_v2_portal_worker_identity_audit' AND ACTION_TIMING='BEFORE' AND EVENT_MANIPULATION='DELETE' AND LOWER(ACTION_STATEMENT) LIKE '%signal sqlstate%'))") || die 'no se pudieron validar evento y comportamiento de triggers de identidad.'
  if [[ "$tables $columns $engines $column_contract $primary_keys $fk $fk_rules $index_total $index_contract $generated $checks $check_contract $triggers $trigger_total $trigger_contract" == '0 0 0 0 0 0 0 0 0 0 0 0 0 0 0' ]]; then echo absent
  elif [[ "$tables $columns $engines $column_contract $primary_keys $fk $fk_rules $index_total $index_contract $generated $checks $check_contract $triggers $trigger_total $trigger_contract" == '2 26 2 26 2 6 6 10 7 2 7 7 7 7 7' ]]; then echo complete
  else
    printf 'IDENTITY_STATE_DETAIL=tables:%s columns:%s engines:%s column_contract:%s pks:%s fk_shape:%s fk_rules:%s indexes:%s index_contract:%s generated:%s checks:%s check_contract:%s triggers:%s trigger_total:%s trigger_contract:%s\n' \
      "$tables" "$columns" "$engines" "$column_contract" "$primary_keys" "$fk" "$fk_rules" "$index_total" "$index_contract" "$generated" "$checks" "$check_contract" "$triggers" "$trigger_total" "$trigger_contract" >&2
    echo partial
  fi
}
state_authorization() {
  local tables columns engines column_contract primary_keys fk fk_rules index_total index_contract checks check_contract triggers trigger_total trigger_contract
  tables=$(scalar "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' AND TABLE_NAME IN ('op_rh_v2_portal_remote_attendance_authorizations','op_rh_v2_portal_remote_attendance_authorization_audit')") || die 'no se pudo leer estado de autorizaciones.'
  columns=$(scalar "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('op_rh_v2_portal_remote_attendance_authorizations','op_rh_v2_portal_remote_attendance_authorization_audit')") || die 'no se pudieron leer columnas de autorizaciones.'
  engines=$(scalar "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND ENGINE='InnoDB' AND TABLE_COLLATION='utf8mb4_unicode_ci' AND TABLE_NAME IN ('op_rh_v2_portal_remote_attendance_authorizations','op_rh_v2_portal_remote_attendance_authorization_audit')") || die 'no se pudieron leer motores/collations de autorizaciones.'
  column_contract=$(scalar "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND ((TABLE_NAME='op_rh_v2_portal_remote_attendance_authorizations' AND ((COLUMN_NAME='id' AND DATA_TYPE='bigint' AND COLUMN_TYPE LIKE '%unsigned%' AND IS_NULLABLE='NO' AND EXTRA LIKE '%auto_increment%') OR (COLUMN_NAME='identity_id' AND DATA_TYPE='bigint' AND COLUMN_TYPE LIKE '%unsigned%' AND IS_NULLABLE='NO') OR (COLUMN_NAME='workplace_id' AND DATA_TYPE='int' AND COLUMN_TYPE NOT LIKE '%unsigned%' AND IS_NULLABLE='NO') OR (COLUMN_NAME='estado' AND DATA_TYPE='enum' AND COLUMN_TYPE LIKE '%ACTIVE%' AND COLUMN_TYPE LIKE '%REVOKED%' AND IS_NULLABLE='NO' AND COLUMN_DEFAULT LIKE '%ACTIVE%') OR (COLUMN_NAME='valido_desde_utc' AND DATA_TYPE='datetime' AND DATETIME_PRECISION=6 AND IS_NULLABLE='NO') OR (COLUMN_NAME='valido_hasta_utc' AND DATA_TYPE='datetime' AND DATETIME_PRECISION=6 AND IS_NULLABLE='YES') OR (COLUMN_NAME='autorizado_por_usuario_id' AND DATA_TYPE='int' AND COLUMN_TYPE NOT LIKE '%unsigned%' AND IS_NULLABLE='NO') OR (COLUMN_NAME='motivo' AND DATA_TYPE='varchar' AND CHARACTER_MAXIMUM_LENGTH=500 AND IS_NULLABLE='NO') OR (COLUMN_NAME='permission_key' AND DATA_TYPE='varchar' AND CHARACTER_MAXIMUM_LENGTH=100 AND CHARACTER_SET_NAME='ascii' AND COLLATION_NAME='ascii_bin' AND IS_NULLABLE='NO') OR (COLUMN_NAME='autorizacion_json' AND DATA_TYPE='longtext' AND CHARACTER_SET_NAME='utf8mb4' AND COLLATION_NAME='utf8mb4_bin' AND IS_NULLABLE='NO') OR (COLUMN_NAME='creado_at_utc' AND DATA_TYPE='datetime' AND DATETIME_PRECISION=6 AND IS_NULLABLE='NO') OR (COLUMN_NAME='revocado_por_usuario_id' AND DATA_TYPE='int' AND COLUMN_TYPE NOT LIKE '%unsigned%' AND IS_NULLABLE='YES') OR (COLUMN_NAME='revocado_at_utc' AND DATA_TYPE='datetime' AND DATETIME_PRECISION=6 AND IS_NULLABLE='YES') OR (COLUMN_NAME='motivo_revocacion' AND DATA_TYPE='varchar' AND CHARACTER_MAXIMUM_LENGTH=500 AND IS_NULLABLE='YES') OR (COLUMN_NAME='autorizacion_revocacion_json' AND DATA_TYPE='longtext' AND CHARACTER_SET_NAME='utf8mb4' AND COLLATION_NAME='utf8mb4_bin' AND IS_NULLABLE='YES'))) OR (TABLE_NAME='op_rh_v2_portal_remote_attendance_authorization_audit' AND ((COLUMN_NAME='id' AND DATA_TYPE='bigint' AND COLUMN_TYPE LIKE '%unsigned%' AND IS_NULLABLE='NO' AND EXTRA LIKE '%auto_increment%') OR (COLUMN_NAME='authorization_id' AND DATA_TYPE='bigint' AND COLUMN_TYPE LIKE '%unsigned%' AND IS_NULLABLE='NO') OR (COLUMN_NAME='workplace_id' AND DATA_TYPE='int' AND COLUMN_TYPE NOT LIKE '%unsigned%' AND IS_NULLABLE='NO') OR (COLUMN_NAME='event_type' AND DATA_TYPE='enum' AND COLUMN_TYPE LIKE '%AUTHORIZE%' AND COLUMN_TYPE LIKE '%REVOKE%' AND IS_NULLABLE='NO') OR (COLUMN_NAME='actor_usuario_id' AND DATA_TYPE='int' AND COLUMN_TYPE NOT LIKE '%unsigned%' AND IS_NULLABLE='NO') OR (COLUMN_NAME='permission_key' AND DATA_TYPE='varchar' AND CHARACTER_MAXIMUM_LENGTH=100 AND CHARACTER_SET_NAME='ascii' AND COLLATION_NAME='ascii_bin' AND IS_NULLABLE='NO') OR (COLUMN_NAME='autorizacion_json' AND DATA_TYPE='longtext' AND CHARACTER_SET_NAME='utf8mb4' AND COLLATION_NAME='utf8mb4_bin' AND IS_NULLABLE='NO') OR (COLUMN_NAME='motivo' AND DATA_TYPE='varchar' AND CHARACTER_MAXIMUM_LENGTH=500 AND IS_NULLABLE='NO') OR (COLUMN_NAME IN ('before_json','after_json') AND DATA_TYPE='longtext' AND CHARACTER_SET_NAME='utf8mb4' AND COLLATION_NAME='utf8mb4_bin' AND IS_NULLABLE='NO') OR (COLUMN_NAME='created_at_utc' AND DATA_TYPE='datetime' AND DATETIME_PRECISION=6 AND IS_NULLABLE='NO'))))") || die 'no se pudieron validar columnas críticas de autorizaciones.'
  primary_keys=$(scalar "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND INDEX_NAME='PRIMARY' AND NON_UNIQUE=0 AND SEQ_IN_INDEX=1 AND COLUMN_NAME='id' AND TABLE_NAME IN ('op_rh_v2_portal_remote_attendance_authorizations','op_rh_v2_portal_remote_attendance_authorization_audit')") || die 'no se pudieron validar PK de autorizaciones.'
  fk=$(scalar "SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONCAT(CONSTRAINT_NAME,'|',COLUMN_NAME,'|',REFERENCED_TABLE_NAME,'|',REFERENCED_COLUMN_NAME) IN ('fk_remote04_authorization_identity|identity_id|op_rh_v2_portal_worker_identity|id','fk_remote04_authorization_workplace|workplace_id|op_rh_localidades|id','fk_remote04_authorization_actor|autorizado_por_usuario_id|tb_usuarios|id','fk_remote04_authorization_revoker|revocado_por_usuario_id|tb_usuarios|id','fk_remote04_audit_authorization|authorization_id|op_rh_v2_portal_remote_attendance_authorizations|id','fk_remote04_audit_workplace|workplace_id|op_rh_localidades|id','fk_remote04_audit_actor|actor_usuario_id|tb_usuarios|id')") || die 'no se pudieron validar FKs de autorizaciones.'
  fk_rules=$(scalar "SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_NAME IN ('fk_remote04_authorization_identity','fk_remote04_authorization_workplace','fk_remote04_authorization_actor','fk_remote04_authorization_revoker','fk_remote04_audit_authorization','fk_remote04_audit_workplace','fk_remote04_audit_actor') AND DELETE_RULE='RESTRICT' AND UPDATE_RULE='RESTRICT'") || die 'no se pudieron validar reglas FK de autorizaciones.'
  index_total=$(scalar "SELECT COUNT(*) FROM (SELECT TABLE_NAME,INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('op_rh_v2_portal_remote_attendance_authorizations','op_rh_v2_portal_remote_attendance_authorization_audit') GROUP BY TABLE_NAME,INDEX_NAME) AS idx") || die 'no se pudieron contar índices de autorizaciones.'
  index_contract=$(scalar "SELECT COUNT(*) FROM (SELECT TABLE_NAME,INDEX_NAME,NON_UNIQUE,GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ',') AS columns_ordered FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('op_rh_v2_portal_remote_attendance_authorizations','op_rh_v2_portal_remote_attendance_authorization_audit') GROUP BY TABLE_NAME,INDEX_NAME,NON_UNIQUE HAVING (TABLE_NAME='op_rh_v2_portal_remote_attendance_authorizations' AND INDEX_NAME='PRIMARY' AND NON_UNIQUE=0 AND columns_ordered='id') OR (TABLE_NAME='op_rh_v2_portal_remote_attendance_authorization_audit' AND INDEX_NAME='PRIMARY' AND NON_UNIQUE=0 AND columns_ordered='id') OR (TABLE_NAME='op_rh_v2_portal_remote_attendance_authorizations' AND INDEX_NAME='ix_remote04_identity_window' AND NON_UNIQUE=1 AND columns_ordered='identity_id,valido_desde_utc,valido_hasta_utc,estado') OR (TABLE_NAME='op_rh_v2_portal_remote_attendance_authorizations' AND INDEX_NAME='ix_remote04_workplace_window' AND NON_UNIQUE=1 AND columns_ordered='workplace_id,estado,valido_desde_utc,valido_hasta_utc') OR (TABLE_NAME='op_rh_v2_portal_remote_attendance_authorizations' AND INDEX_NAME='ix_remote04_actor_history' AND NON_UNIQUE=1 AND columns_ordered='autorizado_por_usuario_id,id') OR (TABLE_NAME='op_rh_v2_portal_remote_attendance_authorization_audit' AND INDEX_NAME='ix_remote04_audit_authorization' AND NON_UNIQUE=1 AND columns_ordered='authorization_id,id') OR (TABLE_NAME='op_rh_v2_portal_remote_attendance_authorization_audit' AND INDEX_NAME='ix_remote04_audit_workplace' AND NON_UNIQUE=1 AND columns_ordered='workplace_id,id')) AS idx") || die 'no se pudo validar orden de índices de autorizaciones.'
  checks=$(scalar "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME IN ('op_rh_v2_portal_remote_attendance_authorizations','op_rh_v2_portal_remote_attendance_authorization_audit') AND CONSTRAINT_TYPE='CHECK'") || die 'no se pudieron contar CHECK de autorizaciones.'
  check_contract=$(scalar "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS t JOIN information_schema.CHECK_CONSTRAINTS c ON c.CONSTRAINT_SCHEMA=t.CONSTRAINT_SCHEMA AND c.CONSTRAINT_NAME=t.CONSTRAINT_NAME WHERE t.CONSTRAINT_SCHEMA=DATABASE() AND t.CONSTRAINT_TYPE='CHECK' AND ((t.TABLE_NAME='op_rh_v2_portal_remote_attendance_authorizations' AND ((t.CONSTRAINT_NAME='chk_remote04_authorization_window' AND LOWER(c.CHECK_CLAUSE) LIKE '%valido_hasta_utc%' AND LOWER(c.CHECK_CLAUSE) LIKE '%valido_desde_utc%') OR (t.CONSTRAINT_NAME='chk_remote04_authorization_reason' AND LOWER(c.CHECK_CLAUSE) LIKE '%motivo%') OR (t.CONSTRAINT_NAME='chk_remote04_authorization_permission' AND LOWER(c.CHECK_CLAUSE) LIKE '%permission_key%' AND LOWER(c.CHECK_CLAUSE) LIKE '%checador.asistencia.remota.administrar%') OR (t.CONSTRAINT_NAME='chk_remote04_authorization_json' AND LOWER(c.CHECK_CLAUSE) LIKE '%json_valid%') OR (t.CONSTRAINT_NAME='chk_remote04_authorization_state' AND LOWER(c.CHECK_CLAUSE) LIKE '%active%' AND LOWER(c.CHECK_CLAUSE) LIKE '%revoked%'))) OR (t.TABLE_NAME='op_rh_v2_portal_remote_attendance_authorization_audit' AND ((t.CONSTRAINT_NAME='chk_remote04_audit_permission' AND LOWER(c.CHECK_CLAUSE) LIKE '%permission_key%') OR (t.CONSTRAINT_NAME='chk_remote04_audit_authorization_json' AND LOWER(c.CHECK_CLAUSE) LIKE '%json_valid%') OR (t.CONSTRAINT_NAME='chk_remote04_audit_before_json' AND LOWER(c.CHECK_CLAUSE) LIKE '%before_json%' AND LOWER(c.CHECK_CLAUSE) LIKE '%json_valid%') OR (t.CONSTRAINT_NAME='chk_remote04_audit_after_json' AND LOWER(c.CHECK_CLAUSE) LIKE '%after_json%' AND LOWER(c.CHECK_CLAUSE) LIKE '%json_valid%'))))") || die 'no se pudieron validar CHECK de autorizaciones.'
  triggers=$(scalar "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME IN ('trg_remote04_authorization_before_insert','trg_remote04_authorization_before_update','trg_remote04_authorization_before_delete','trg_remote04_authorization_after_insert_audit','trg_remote04_authorization_after_update_audit','trg_remote04_audit_before_update','trg_remote04_audit_before_delete')") || die 'no se pudieron contar triggers de autorizaciones.'
  trigger_total=$(scalar "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE IN ('op_rh_v2_portal_remote_attendance_authorizations','op_rh_v2_portal_remote_attendance_authorization_audit')") || die 'no se pudo contar total de triggers de autorizaciones.'
  trigger_contract=$(scalar "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND ((TRIGGER_NAME='trg_remote04_authorization_before_insert' AND EVENT_OBJECT_TABLE='op_rh_v2_portal_remote_attendance_authorizations' AND ACTION_TIMING='BEFORE' AND EVENT_MANIPULATION='INSERT' AND LOWER(REPLACE(ACTION_STATEMENT,'\`','')) LIKE '%new.identity_id%' AND LOWER(ACTION_STATEMENT) LIKE '%overlapping_count%' AND LOWER(ACTION_STATEMENT) LIKE '%signal sqlstate%' AND LOWER(ACTION_STATEMENT) LIKE '%checador.asistencia.remota.administrar%') OR (TRIGGER_NAME='trg_remote04_authorization_before_update' AND EVENT_OBJECT_TABLE='op_rh_v2_portal_remote_attendance_authorizations' AND ACTION_TIMING='BEFORE' AND EVENT_MANIPULATION='UPDATE' AND LOWER(REPLACE(ACTION_STATEMENT,'\`','')) LIKE '%old.estado%' AND LOWER(REPLACE(ACTION_STATEMENT,'\`','')) LIKE '%new.estado%' AND LOWER(ACTION_STATEMENT) LIKE '%signal sqlstate%') OR (TRIGGER_NAME='trg_remote04_authorization_before_delete' AND EVENT_OBJECT_TABLE='op_rh_v2_portal_remote_attendance_authorizations' AND ACTION_TIMING='BEFORE' AND EVENT_MANIPULATION='DELETE' AND LOWER(ACTION_STATEMENT) LIKE '%signal sqlstate%') OR (TRIGGER_NAME='trg_remote04_authorization_after_insert_audit' AND EVENT_OBJECT_TABLE='op_rh_v2_portal_remote_attendance_authorizations' AND ACTION_TIMING='AFTER' AND EVENT_MANIPULATION='INSERT' AND LOWER(ACTION_STATEMENT) LIKE '%op_rh_v2_portal_remote_attendance_authorization_audit%' AND LOWER(ACTION_STATEMENT) LIKE '%authorize%') OR (TRIGGER_NAME='trg_remote04_authorization_after_update_audit' AND EVENT_OBJECT_TABLE='op_rh_v2_portal_remote_attendance_authorizations' AND ACTION_TIMING='AFTER' AND EVENT_MANIPULATION='UPDATE' AND LOWER(ACTION_STATEMENT) LIKE '%op_rh_v2_portal_remote_attendance_authorization_audit%' AND LOWER(ACTION_STATEMENT) LIKE '%revoke%') OR (TRIGGER_NAME='trg_remote04_audit_before_update' AND EVENT_OBJECT_TABLE='op_rh_v2_portal_remote_attendance_authorization_audit' AND ACTION_TIMING='BEFORE' AND EVENT_MANIPULATION='UPDATE' AND LOWER(ACTION_STATEMENT) LIKE '%signal sqlstate%') OR (TRIGGER_NAME='trg_remote04_audit_before_delete' AND EVENT_OBJECT_TABLE='op_rh_v2_portal_remote_attendance_authorization_audit' AND ACTION_TIMING='BEFORE' AND EVENT_MANIPULATION='DELETE' AND LOWER(ACTION_STATEMENT) LIKE '%signal sqlstate%'))") || die 'no se pudieron validar evento y comportamiento de triggers de autorizaciones.'
  if [[ "$tables $columns $engines $column_contract $primary_keys $fk $fk_rules $index_total $index_contract $checks $check_contract $triggers $trigger_total $trigger_contract" == '0 0 0 0 0 0 0 0 0 0 0 0 0 0' ]]; then echo absent
  elif [[ "$tables $columns $engines $column_contract $primary_keys $fk $fk_rules $index_total $index_contract $checks $check_contract $triggers $trigger_total $trigger_contract" == '2 26 2 26 2 7 7 9 7 9 9 7 7 7' ]]; then echo complete
  else
    printf 'AUTHORIZATION_STATE_DETAIL=tables:%s columns:%s engines:%s column_contract:%s pks:%s fk_shape:%s fk_rules:%s indexes:%s index_contract:%s checks:%s check_contract:%s triggers:%s trigger_total:%s trigger_contract:%s\n' \
      "$tables" "$columns" "$engines" "$column_contract" "$primary_keys" "$fk" "$fk_rules" "$index_total" "$index_contract" "$checks" "$check_contract" "$triggers" "$trigger_total" "$trigger_contract" >&2
    echo partial
  fi
}
state_limited() {
  local tables triggers prefix engine fk profile profile_ok profile_type profile_default profile_nullable
  tables=$(scalar "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' AND TABLE_NAME IN ('op_rh_v2_portal_limited_account','op_rh_v2_portal_limited_account_audit')") || die 'no se pudo leer estado de cuentas limitadas.'
  triggers=$(scalar "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME IN ('trg_remote03_limited_account_before_insert','trg_remote03_limited_account_after_insert_audit','trg_remote03_limited_account_before_update','trg_remote03_limited_account_before_delete','trg_remote03_limited_audit_before_update','trg_remote03_limited_audit_before_delete','trg_remote03_limited_user_profile_before_update')") || die 'no se pudo leer triggers de cuentas limitadas.'
  prefix=$(scalar "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME LIKE 'trg_remote03_limited_%'") || die 'no se pudo leer triggers de cuentas limitadas.'
  engine=$(scalar "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND ENGINE='InnoDB' AND TABLE_NAME IN ('op_rh_v2_portal_limited_account','op_rh_v2_portal_limited_account_audit')") || die 'no se pudo leer motores de cuentas limitadas.'
  fk=$(scalar "SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONCAT(CONSTRAINT_NAME,'|',REFERENCED_TABLE_NAME,'|',REFERENCED_COLUMN_NAME) IN ('fk_remote03_limited_account_user|tb_usuarios|id','fk_remote03_limited_account_actor|tb_usuarios|id','fk_remote03_limited_audit_profile|op_rh_v2_portal_limited_account|id_usuario','fk_remote03_limited_audit_actor|tb_usuarios|id')") || die 'no se pudo leer FKs de cuentas limitadas.'
  profile=$(scalar "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tb_usuarios' AND COLUMN_NAME='portal_access_profile'") || die 'no se pudo leer la columna de perfil.'
  profile_type=$(scalar "SELECT COALESCE(COLUMN_TYPE,'') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tb_usuarios' AND COLUMN_NAME='portal_access_profile'") || die 'no se pudo leer el tipo de perfil.'
  profile_default=$(scalar "SELECT COALESCE(COLUMN_DEFAULT,'') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tb_usuarios' AND COLUMN_NAME='portal_access_profile'") || die 'no se pudo leer el default de perfil.'
  profile_nullable=$(scalar "SELECT COALESCE(IS_NULLABLE,'') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tb_usuarios' AND COLUMN_NAME='portal_access_profile'") || die 'no se pudo leer nulabilidad del perfil.'
  profile_ok=0
  if [[ "$profile_type" == "enum('STANDARD','ATTENDANCE_LIMITED')" \
    && ( "$profile_default" == STANDARD || "$profile_default" == "'STANDARD'" ) \
    && "$profile_nullable" == NO ]]; then profile_ok=1; fi
  if [[ "$tables $triggers $prefix $engine $fk $profile" == '0 0 0 0 0 0' ]]; then echo absent
  elif [[ "$tables $triggers $prefix $engine $fk $profile $profile_ok" == '2 7 7 2 4 1 1' ]]; then echo complete
  else
    printf 'LIMITED_STATE_DETAIL=tables:%s triggers:%s named_triggers:%s innodb:%s foreign_keys:%s profile_column:%s profile_contract:%s type:%s default:%s nullable:%s\n' \
      "$tables" "$triggers" "$prefix" "$engine" "$fk" "$profile" "$profile_ok" "$profile_type" "$profile_default" "$profile_nullable" >&2
    echo partial
  fi
}

identity_state=$(state_identity)
authorization_state=$(state_authorization)
limited_state=$(state_limited)
printf 'IDENTITY_SCHEMA=%s\nAUTHORIZATION_SCHEMA=%s\nLIMITED_ACCOUNT_SCHEMA=%s\n' \
  "$identity_state" "$authorization_state" "$limited_state"
[[ "$identity_state" != partial && "$authorization_state" != partial && "$limited_state" != partial ]] || \
  die 'se detectó DDL parcial o una estructura incompatible; no se ejecutará ninguna sentencia de migración.'
[[ "$authorization_state" == absent || "$identity_state" == complete ]] || \
  die 'autorizaciones presentes sin identidad completa; estado inconsistente.'

if [[ "$action" == --apply-limited ]]; then
  [[ "$identity_state" == complete && "$authorization_state" == complete ]] || die 'instala y verifica primero las dos migraciones núcleo.'
  expect_count 'fecha_nacimiento debe ser DATE antes de migración limitada' \
    "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tb_usuarios' AND COLUMN_NAME='fecha_nacimiento' AND DATA_TYPE='date'" 1
fi

if [[ "$action" == --preflight ]]; then
  printf 'PREFLIGHT=PASS (solo lectura; no se ejecutó DDL)\n'
  exit 0
fi

run_migration() {
  local migration=$1
  printf 'APLICANDO=%s\n' "$migration"
  MYSQL_HISTFILE=/dev/null "$client" "--defaults-extra-file=$cnf" --database="$schema" < "$migration"
}

if [[ "$action" == --apply-core ]]; then
  if [[ "$identity_state" == absent ]]; then
    run_migration database/migrations/2026_12_17_000001_create_op_rh_v2_portal_worker_identity.sql
    [[ "$(state_identity)" == complete ]] || die 'la primera migración no quedó completa; se detiene sin ejecutar la siguiente.'
  fi
  if [[ "$authorization_state" == absent ]]; then
    run_migration database/migrations/2026_12_17_000002_create_op_rh_v2_portal_remote_attendance_authorizations.sql
    [[ "$(state_authorization)" == complete ]] || die 'la segunda migración no quedó completa; se detiene.'
  fi
  printf 'APPLY_CORE=PASS\n'
elif [[ "$action" == --apply-limited ]]; then
  if [[ "$limited_state" == absent ]]; then
    run_migration database/migrations/2026_12_18_000002_create_op_rh_v2_portal_limited_accounts.sql
    [[ "$(state_limited)" == complete ]] || die 'la migración opcional no quedó completa; se detiene.'
  fi
  printf 'APPLY_LIMITED=PASS\n'
fi

printf 'POSTFLIGHT_READ_ONLY_SQL=%s/%s\n' "$pkg_rel" 'POSTFLIGHT_READ_ONLY.sql'
