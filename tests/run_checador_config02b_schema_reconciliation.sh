#!/usr/bin/env bash
set -Eeuo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
API_ROOT="${CONFIG02B_API_ROOT:-$(dirname "$ROOT")/portal-api-v.1.0.1}"
PHP_BIN="${PHP_BIN:-php}"
PODMAN_BIN="${PODMAN_BIN:-podman}"
MARIADB_BIN="${MARIADB_BIN:-mariadb}"
MARIADB_CHECK_BIN="${MARIADB_CHECK_BIN:-mariadb-check}"
OWNER_UID="$(id -u)"
TROOT="$(mktemp -d /tmp/checador-config02b-schema-XXXXXXXX)"
chmod 700 "$TROOT"
SCHEMA_FILE="$TROOT/local-schema-no-data.sql"
SERVER_PID=""
NAME=""
MIGRATION_CLIENT_CNF="$TROOT/migration-client.cnf"
MIGRATION_ACCOUNT_CREATED=0

cleanup() {
  local status=$?
  if (( status != 0 )); then
    if [[ -n "$NAME" ]]; then
      "$PODMAN_BIN" inspect --format 'CONTAINER_STATE={{.State.Status}} EXIT={{.State.ExitCode}} OOM={{.State.OOMKilled}}' "$NAME" >&2 2>/dev/null || true
      "$PODMAN_BIN" logs --tail 40 "$NAME" > "$TROOT/container-failure.log" 2>&1 || true
      if [[ -f "$TROOT/container-failure.log" ]]; then
        chmod 600 "$TROOT/container-failure.log"
        printf 'SANITIZED_CONTAINER_LOG_TAIL=' >&2
        tail -n 25 "$TROOT/container-failure.log" | tr -cd '\11\12\15\40-\176' >&2 || true
      fi
    fi
  fi
  if [[ -n "$NAME" ]]; then "$PODMAN_BIN" rm -f "$NAME" >/dev/null 2>&1 || true; fi
  if [[ "$TROOT" =~ ^/tmp/checador-config02b-schema-[A-Za-z0-9]+$ \
    && "$(realpath "$TROOT")" == "$TROOT" \
    && "$(stat -c %u "$TROOT")" == "$OWNER_UID" ]]; then
    rm -rf -- "$TROOT"
    echo ISOLATED_SCHEMA_FILES_REMOVED=YES
  else
    echo "ISOLATED_SCHEMA_FILES_RETAINED=$TROOT"
  fi
  return "$status"
}
trap cleanup EXIT INT TERM
trap 'rc=$?; echo "FAILED_COMMAND: $BASH_COMMAND (exit $rc)" >&2; exit "$rc"' ERR

[[ -d "$API_ROOT" ]] || { echo "API root missing: $API_ROOT" >&2; exit 2; }
for cmd in "$PHP_BIN" "$PODMAN_BIN" "$MARIADB_BIN" "$MARIADB_CHECK_BIN" openssl; do command -v "$cmd" >/dev/null || { echo "Required command missing: $cmd" >&2; exit 2; }; done

# Export only relevant local table definitions and their FK parents. No row data,
# secrets, routines, or unrelated schema are copied. The source session is READ ONLY.
CONFIG02B_PORTAL_ROOT="$ROOT" CONFIG02B_SCHEMA_OUTPUT="$SCHEMA_FILE" "$PHP_BIN" <<'PHP'
<?php
declare(strict_types=1);
require getenv('CONFIG02B_PORTAL_ROOT') . '/vendor/autoload.php';
Dotenv\Dotenv::createImmutable(getenv('CONFIG02B_PORTAL_ROOT'))->safeLoad();
$db = $_ENV['DB_DATABASE'] ?? '';
if ($db !== 'bd_admongas') {
    fwrite(STDERR, "Refused: configured database is not bd_admongas.\n");
    exit(2);
}
$host = $_ENV['DB_HOST'] ?? '127.0.0.1';
$port = $_ENV['DB_PORT'] ?? '3306';
$pdo = new PDO(
    "mysql:host={$host};port={$port};dbname=bd_admongas;charset=utf8mb4",
    $_ENV['DB_USERNAME'] ?? '',
    $_ENV['DB_PASSWORD'] ?? '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);
$pdo->exec('START TRANSACTION READ ONLY');
$seed = [
    'op_rh_localidades', 'tb_usuarios', 'op_rh_puestos',
    'op_rh_personal_localidad_version', 'op_rh_v2_permission_grants',
    'op_rh_v2_attendance_policy_versions', 'op_rh_v2_evaluaciones_administrativas',
    'op_rh_v2_incidencias_maestro', 'op_rh_v2_incidencias_revisiones',
    'op_rh_v2_solicitudes_acceso_temporal', 'op_rh_checador_periodicidad_version',
    'op_rh_v2_turnos_confirmaciones_periodo',
];
$tables = [];
$present = $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);
$presentSet = array_fill_keys($present, true);
foreach ($seed as $name) {
    if (!isset($presentSet[$name])) {
        fwrite(STDERR, "Required local schema table is missing: {$name}\n");
        exit(3);
    }
    $tables[$name] = true;
}
$edges = $pdo->query("SELECT TABLE_NAME, REFERENCED_TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL")->fetchAll();
$changed = true;
while ($changed) {
    $changed = false;
    foreach ($edges as $edge) {
        if (isset($tables[$edge['TABLE_NAME']]) && !isset($tables[$edge['REFERENCED_TABLE_NAME']])) {
            if (!isset($presentSet[$edge['REFERENCED_TABLE_NAME']])) {
                fwrite(STDERR, "Required FK parent is not a base table: {$edge['REFERENCED_TABLE_NAME']}\n");
                exit(4);
            }
            $tables[$edge['REFERENCED_TABLE_NAME']] = true;
            $changed = true;
        }
    }
}
$names = array_keys($tables);
$out = "USE checador_config02b_schema;\nSET FOREIGN_KEY_CHECKS=0;\n";
foreach ($names as $name) {
    if (!preg_match('/^[A-Za-z0-9_]+$/D', $name)) {
        throw new RuntimeException('Unexpected schema identifier.');
    }
    $stmt = $pdo->query('SHOW CREATE TABLE `' . $name . '`');
    $row = $stmt->fetch(PDO::FETCH_NUM);
    if (!isset($row[1])) {
        throw new RuntimeException('SHOW CREATE TABLE did not return DDL for ' . $name);
    }
    $ddl = preg_replace('/\sAUTO_INCREMENT=\d+(?=\s|$)/', '', (string) $row[1]);
    $out .= $ddl . ";\n";
}
// Keep pre-existing triggers only on migration-touched target tables. They are
// recreated from metadata without a source DEFINER; no trigger executes on source.
$triggerTables = ['op_rh_v2_evaluaciones_administrativas','op_rh_checador_periodicidad_version','op_rh_v2_turnos_confirmaciones_periodo'];
$triggerSql = $pdo->prepare('SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE, ACTION_TIMING, EVENT_MANIPULATION, ACTION_STATEMENT FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE=? ORDER BY TRIGGER_NAME');
$triggerCount = 0;
foreach ($triggerTables as $table) {
    $triggerSql->execute([$table]);
    foreach ($triggerSql->fetchAll() as $trigger) {
        $name = (string) $trigger['TRIGGER_NAME'];
        if (!preg_match('/^[A-Za-z0-9_]+$/D', $name)) {
            throw new RuntimeException('Unexpected trigger identifier.');
        }
        $out .= "DELIMITER $$\nCREATE TRIGGER `{$name}` {$trigger['ACTION_TIMING']} {$trigger['EVENT_MANIPULATION']} ON `{$trigger['EVENT_OBJECT_TABLE']}` FOR EACH ROW\n{$trigger['ACTION_STATEMENT']}$$\nDELIMITER ;\n";
        $triggerCount++;
    }
}
$out .= "SET FOREIGN_KEY_CHECKS=1;\n";
if (file_put_contents(getenv('CONFIG02B_SCHEMA_OUTPUT'), $out, LOCK_EX) === false) {
    throw new RuntimeException('Could not write isolated schema snapshot.');
}
chmod(getenv('CONFIG02B_SCHEMA_OUTPUT'), 0600);
$pdo->rollBack();
echo 'LOCAL_SCHEMA_SNAPSHOT tables=' . count($names) . ' selected_triggers=' . $triggerCount . ' rows=0 bytes=' . strlen($out) . PHP_EOL;
PHP

apply_sql() {
  "$MARIADB_BIN" --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot checador_config02b_schema < "$1"
}
query() {
  "$MARIADB_BIN" --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot -N -B checador_config02b_schema -e "$1"
}
query_schema() {
  local schema="$1" sql="$2"
  "$MARIADB_BIN" --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot -N -B "$schema" -e "$sql"
}
apply_schema_migration() {
  local schema="$1" migration="$2"
  "$MARIADB_BIN" --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot "$schema" < "$migration"
}

apply_limited_migration() {
  local migration="$1"
  "$PODMAN_BIN" exec -i "$NAME" mariadb --defaults-file=/tmp/checador-config02b-migration-client.cnf \
    --database=checador_config02b_schema < "$migration"
}

grant_temporary_references() {
  local state
  printf "GRANT REFERENCES ON checador_config02b_schema.op_rh_v2_attendance_policy_versions TO 'checador_migration_local'@'localhost';\n" \
    | "$PODMAN_BIN" exec -i "$NAME" mariadb --no-defaults --protocol=SOCKET -uroot
  state="$("$PODMAN_BIN" exec "$NAME" mariadb --no-defaults --protocol=SOCKET -uroot --raw -N -B -e \
    "SELECT CONCAT(COUNT(*),CHAR(9),SUM(PRIVILEGE_TYPE='REFERENCES'),CHAR(9),SUM(TABLE_SCHEMA='checador_config02b_schema' AND TABLE_NAME='op_rh_v2_attendance_policy_versions')) FROM information_schema.TABLE_PRIVILEGES WHERE GRANTEE=CONCAT(CHAR(39),'checador_migration_local',CHAR(39),'@',CHAR(39),'localhost',CHAR(39))")"
  [[ "$state" == $'1\t1\t1' ]] || { echo "Temporary REFERENCES grant is not table-scoped: $state" >&2; return 45; }
  echo 'TEMPORARY_REFERENCES=PASS scoped to the M11 policy parent table'
}

revoke_temporary_references() {
  local remaining
  printf "REVOKE REFERENCES ON checador_config02b_schema.op_rh_v2_attendance_policy_versions FROM 'checador_migration_local'@'localhost';\n" \
    | "$PODMAN_BIN" exec -i "$NAME" mariadb --no-defaults --protocol=SOCKET -uroot
  remaining="$("$PODMAN_BIN" exec "$NAME" mariadb --no-defaults --protocol=SOCKET -uroot -N -B -e \
    "SELECT COUNT(*) FROM information_schema.TABLE_PRIVILEGES WHERE GRANTEE=CONCAT(CHAR(39),'checador_migration_local',CHAR(39),'@',CHAR(39),'localhost',CHAR(39))")"
  [[ "$remaining" == 0 ]] || { echo 'Temporary REFERENCES privilege did not revoke' >&2; return 46; }
  echo 'TEMPORARY_REFERENCES_REVOKED=PASS'
}

prepare_limited_migration_account() {
  local password socket grant_state grantee
  command -v openssl >/dev/null || { echo 'openssl is required for isolated account certification' >&2; return 40; }
  password="$(openssl rand -hex 32)"
  socket="$("$PODMAN_BIN" exec "$NAME" mariadb --no-defaults --protocol=SOCKET -uroot -N -B -e 'SELECT @@socket')"
  [[ "$socket" == /* ]] || { echo 'Disposable MariaDB socket path is invalid' >&2; return 41; }
  printf '[client]\nuser=checador_migration_local\npassword=%s\nprotocol=SOCKET\nsocket=%s\n' \
    "$password" "$socket" > "$MIGRATION_CLIENT_CNF"
  chmod 600 "$MIGRATION_CLIENT_CNF"
  printf "CREATE USER 'checador_migration_local'@'localhost' IDENTIFIED BY '%s';\nGRANT CREATE, ALTER ON checador_config02b_schema.* TO 'checador_migration_local'@'localhost';\n" \
    "$password" | "$PODMAN_BIN" exec -i "$NAME" mariadb --no-defaults --protocol=SOCKET -uroot
  unset password
  MIGRATION_ACCOUNT_CREATED=1
  "$PODMAN_BIN" cp "$MIGRATION_CLIENT_CNF" "$NAME:/tmp/checador-config02b-migration-client.cnf" >/dev/null
  "$PODMAN_BIN" exec "$NAME" chmod 600 /tmp/checador-config02b-migration-client.cnf
  grantee="CONCAT(CHAR(39),'checador_migration_local',CHAR(39),'@',CHAR(39),'localhost',CHAR(39))"
  grant_state="$("$PODMAN_BIN" exec "$NAME" mariadb --no-defaults --protocol=SOCKET -uroot --raw -N -B -e \
    "SELECT CONCAT((SELECT COUNT(*) FROM information_schema.SCHEMA_PRIVILEGES WHERE GRANTEE=${grantee}),CHAR(9),(SELECT COUNT(*) FROM information_schema.SCHEMA_PRIVILEGES WHERE GRANTEE=${grantee} AND TABLE_SCHEMA='checador_config02b_schema' AND PRIVILEGE_TYPE IN ('CREATE','ALTER') AND IS_GRANTABLE='NO'),CHAR(9),(SELECT COUNT(*) FROM information_schema.SCHEMA_PRIVILEGES WHERE GRANTEE=${grantee} AND TABLE_SCHEMA<>'checador_config02b_schema'),CHAR(9),(SELECT COUNT(*) FROM information_schema.USER_PRIVILEGES WHERE GRANTEE=${grantee} AND PRIVILEGE_TYPE<>'USAGE'),CHAR(9),(SELECT COUNT(*) FROM information_schema.TABLE_PRIVILEGES WHERE GRANTEE=${grantee}))")"
  [[ "$grant_state" == $'2\t2\t0\t0\t0' ]] || { echo "Unexpected least-privilege state for isolated migrator: $grant_state" >&2; return 42; }
  echo 'LIMITED_MIGRATION_ACCOUNT=PASS CREATE,ALTER only on disposable target schema; no global/table grants or GRANT OPTION'
}

remove_limited_migration_account() {
  local references sessions accounts
  [[ "$MIGRATION_ACCOUNT_CREATED" == 1 ]] || return 0
  references="$("$PODMAN_BIN" exec "$NAME" mariadb --no-defaults --protocol=SOCKET -uroot -N -B -e \
    "SELECT (SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE DEFINER='checador_migration_local@localhost')+(SELECT COUNT(*) FROM information_schema.ROUTINES WHERE DEFINER='checador_migration_local@localhost')+(SELECT COUNT(*) FROM information_schema.VIEWS WHERE DEFINER='checador_migration_local@localhost')+(SELECT COUNT(*) FROM information_schema.EVENTS WHERE DEFINER='checador_migration_local@localhost')")"
  sessions="$("$PODMAN_BIN" exec "$NAME" mariadb --no-defaults --protocol=SOCKET -uroot -N -B -e \
    "SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE USER='checador_migration_local'")"
  [[ "$references" == 0 && "$sessions" == 0 ]] || { echo 'Isolated migration user still has a persistent definer or session' >&2; return 43; }
  printf "DROP USER 'checador_migration_local'@'localhost';\n" | "$PODMAN_BIN" exec -i "$NAME" mariadb --no-defaults --protocol=SOCKET -uroot
  accounts="$("$PODMAN_BIN" exec "$NAME" mariadb --no-defaults --protocol=SOCKET -uroot -N -B -e \
    "SELECT COUNT(*) FROM mysql.user WHERE User='checador_migration_local' AND Host='localhost'")"
  [[ "$accounts" == 0 ]] || { echo 'Isolated migration account removal failed' >&2; return 44; }
  MIGRATION_ACCOUNT_CREATED=0
  rm -f -- "$MIGRATION_CLIENT_CNF"
  echo 'LIMITED_MIGRATION_ACCOUNT_REMOVAL=PASS'
}

exercise_reconciliation_migrations() {
  local schema="checador_config02b_reconciliation_cases"
  local grant_migration="$API_ROOT/migraciones/v2/2026_12_15_000001_reconcile_permission_grant_validity.sql"
  local audit_migration="$API_ROOT/migraciones/v2/2026_12_15_000002_reconcile_m11_permission_change_audit_json.sql"
  local before after state
  [[ -f "$grant_migration" && -f "$audit_migration" ]] || { echo 'Reconciliation migrations are missing from API worktree' >&2; return 20; }
  "$MARIADB_BIN" --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot -e \
    "CREATE DATABASE $schema CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"

  # Grant validity absent: add nullable DATETIME(6), preserve all synthetic row fields.
  "$MARIADB_BIN" --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot "$schema" <<'SQL'
CREATE TABLE op_rh_v2_permission_grants (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  permission_key VARCHAR(80) NOT NULL,
  principal_type ENUM('POSITION','USER','SERVICE') NOT NULL,
  principal_id INT UNSIGNED NOT NULL,
  granted TINYINT(1) NOT NULL DEFAULT 1,
  active TINYINT(1) NOT NULL DEFAULT 1,
  reason VARCHAR(255) NOT NULL,
  source_task VARCHAR(96) NOT NULL,
  updated_by_user_id INT UNSIGNED NULL,
  created_at_utc DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at_utc DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id), UNIQUE KEY uq_cfg02b_grant (permission_key,principal_type,principal_id)
) ENGINE=InnoDB;
INSERT INTO op_rh_v2_permission_grants
 (id,permission_key,principal_type,principal_id,granted,active,reason,source_task,updated_by_user_id)
VALUES
 (9900202,'synthetic.grant.legacy','USER',9900202,1,1,'fixture historical grant','CONFIG02B_FIXTURE',NULL),
 (9900203,'synthetic.grant.bounded','USER',9900203,0,1,'fixture bounded grant','CONFIG02B_FIXTURE',9900202);
SQL
  before="$(query_schema "$schema" "SELECT SHA2(GROUP_CONCAT(CONCAT(id,':',SHA2(CONCAT_WS('|',permission_key,principal_type,principal_id,granted,active,reason,source_task,COALESCE(updated_by_user_id,'NULL'),created_at_utc,updated_at_utc),256)) ORDER BY id SEPARATOR ','),256) FROM op_rh_v2_permission_grants")"
  apply_schema_migration "$schema" "$grant_migration"
  after="$(query_schema "$schema" "SELECT SHA2(GROUP_CONCAT(CONCAT(id,':',SHA2(CONCAT_WS('|',permission_key,principal_type,principal_id,granted,active,reason,source_task,COALESCE(updated_by_user_id,'NULL'),created_at_utc,updated_at_utc),256)) ORDER BY id SEPARATOR ','),256) FROM op_rh_v2_permission_grants")"
  state="$(query_schema "$schema" "SELECT COUNT(*),SUM(valid_from_utc IS NULL AND valid_until_utc IS NULL),SUM((valid_from_utc IS NULL)<>(valid_until_utc IS NULL)) FROM op_rh_v2_permission_grants")"
  [[ -n "$before" && "$before" == "$after" && "$state" == $'2\t2\t0' ]] || { echo "Grant validity absent-state preservation failed: $state" >&2; return 21; }
  apply_schema_migration "$schema" "$grant_migration"
  [[ "$(query_schema "$schema" "SELECT SHA2(GROUP_CONCAT(CONCAT(id,':',SHA2(CONCAT_WS('|',permission_key,principal_type,principal_id,granted,active,reason,source_task,COALESCE(updated_by_user_id,'NULL'),created_at_utc,updated_at_utc),256)) ORDER BY id SEPARATOR ','),256) FROM op_rh_v2_permission_grants")" == "$before" ]] || { echo 'Grant validity repeat changed synthetic grants' >&2; return 22; }
  echo "GRANT_VALIDITY absent/repeat PASS MariaDB=$version rows=$state"

  # Correct shape is recognized without changing the existing bounded date values.
  "$MARIADB_BIN" --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot "$schema" <<'SQL'
DROP TABLE op_rh_v2_permission_grants;
CREATE TABLE op_rh_v2_permission_grants (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, permission_key VARCHAR(80) NOT NULL,
  principal_type ENUM('POSITION','USER','SERVICE') NOT NULL, principal_id INT UNSIGNED NOT NULL,
  granted TINYINT(1) NOT NULL DEFAULT 1, valid_from_utc DATETIME(6) NULL,
  valid_until_utc DATETIME(6) NULL, active TINYINT(1) NOT NULL DEFAULT 1,
  reason VARCHAR(255) NOT NULL, source_task VARCHAR(96) NOT NULL,
  updated_by_user_id INT UNSIGNED NULL, created_at_utc DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at_utc DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id), UNIQUE KEY uq_cfg02b_grant (permission_key,principal_type,principal_id)
) ENGINE=InnoDB;
INSERT INTO op_rh_v2_permission_grants
 (id,permission_key,principal_type,principal_id,granted,valid_from_utc,valid_until_utc,active,reason,source_task)
VALUES (9900204,'synthetic.grant.correct','USER',9900204,1,'2026-12-15 08:00:00.123456','2026-12-16 08:00:00.654321',1,'fixture','CONFIG02B_FIXTURE');
SQL
  before="$(query_schema "$schema" "SELECT SHA2(CONCAT(id,'|',permission_key,'|',principal_type,'|',principal_id,'|',granted,'|',valid_from_utc,'|',valid_until_utc,'|',active,'|',reason,'|',source_task),256) FROM op_rh_v2_permission_grants WHERE id=9900204")"
  apply_schema_migration "$schema" "$grant_migration"
  after="$(query_schema "$schema" "SELECT SHA2(CONCAT(id,'|',permission_key,'|',principal_type,'|',principal_id,'|',granted,'|',valid_from_utc,'|',valid_until_utc,'|',active,'|',reason,'|',source_task),256) FROM op_rh_v2_permission_grants WHERE id=9900204")"
  [[ "$before" == "$after" ]] || { echo 'Correct grant shape was changed' >&2; return 23; }
  echo "GRANT_VALIDITY correct/no-op PASS MariaDB=$version"

  # Partial and incompatible shapes must fail before ALTER and remain unchanged.
  for shape in partial incompatible; do
    "$MARIADB_BIN" --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot "$schema" <<SQL
DROP TABLE op_rh_v2_permission_grants;
CREATE TABLE op_rh_v2_permission_grants (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 valid_from_utc $( [[ "$shape" == partial ]] && echo 'DATETIME(6) NULL' || echo 'DATETIME NULL' )
$( [[ "$shape" == incompatible ]] && echo ', valid_until_utc VARCHAR(32) NULL' )
) ENGINE=InnoDB;
SQL
    local before_columns after_columns
    before_columns="$(query_schema "$schema" "SELECT GROUP_CONCAT(CONCAT(COLUMN_NAME,'=',COLUMN_TYPE,'/',IS_NULLABLE) ORDER BY COLUMN_NAME SEPARATOR ',') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_v2_permission_grants' AND COLUMN_NAME IN ('valid_from_utc','valid_until_utc')")"
    if apply_schema_migration "$schema" "$grant_migration" >/dev/null 2>&1; then echo "Grant validity $shape shape unexpectedly accepted" >&2; return 24; fi
    "$MARIADB_BIN" --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot "$schema" -e 'DROP PROCEDURE IF EXISTS checador_cfg02b_reconcile_grant_validity_20261215' >/dev/null 2>&1 || true
    after_columns="$(query_schema "$schema" "SELECT GROUP_CONCAT(CONCAT(COLUMN_NAME,'=',COLUMN_TYPE,'/',IS_NULLABLE) ORDER BY COLUMN_NAME SEPARATOR ',') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_v2_permission_grants' AND COLUMN_NAME IN ('valid_from_utc','valid_until_utc')")"
    [[ "$before_columns" == "$after_columns" ]] || { echo "Grant validity $shape rejection changed schema" >&2; return 25; }
    echo "GRANT_VALIDITY $shape rejection PASS MariaDB=$version"
  done

  # M11 audit JSON absent: add the proposal's exact JSON NULL + JSON_VALID contract.
  local create_audit_base="CREATE TABLE op_rh_v2_m11_configuration_audit (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, actor_portal_user_id INT UNSIGNED NOT NULL, permission_key VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, workplace_id INT UNSIGNED NULL, entity_type VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, entity_id BIGINT UNSIGNED NULL, action VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, created_at_utc DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
  "$MARIADB_BIN" --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot "$schema" -e "$create_audit_base"
  "$MARIADB_BIN" --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot "$schema" -e \
    "INSERT INTO op_rh_v2_m11_configuration_audit (id,actor_portal_user_id,permission_key,workplace_id,entity_type,entity_id,action) VALUES (9900220,9900220,'synthetic.permission',9900220,'GRANT',9900220,'CREATE')"
  before="$(query_schema "$schema" "SELECT SHA2(CONCAT(id,'|',actor_portal_user_id,'|',permission_key,'|',workplace_id,'|',entity_type,'|',entity_id,'|',action,'|',created_at_utc),256) FROM op_rh_v2_m11_configuration_audit WHERE id=9900220")"
  apply_schema_migration "$schema" "$audit_migration"
  after="$(query_schema "$schema" "SELECT SHA2(CONCAT(id,'|',actor_portal_user_id,'|',permission_key,'|',workplace_id,'|',entity_type,'|',entity_id,'|',action,'|',created_at_utc),256) FROM op_rh_v2_m11_configuration_audit WHERE id=9900220")"
  state="$(query_schema "$schema" "SELECT CONCAT(c.COLUMN_TYPE,'|',c.IS_NULLABLE,'|',COUNT(tc.CONSTRAINT_NAME)) FROM information_schema.COLUMNS c LEFT JOIN information_schema.TABLE_CONSTRAINTS tc ON tc.CONSTRAINT_SCHEMA=c.TABLE_SCHEMA AND tc.TABLE_NAME=c.TABLE_NAME AND tc.CONSTRAINT_TYPE='CHECK' LEFT JOIN information_schema.CHECK_CONSTRAINTS cc ON cc.CONSTRAINT_SCHEMA=tc.CONSTRAINT_SCHEMA AND cc.CONSTRAINT_NAME=tc.CONSTRAINT_NAME AND REPLACE(LOWER(cc.CHECK_CLAUSE),'\`','') LIKE '%json_valid(permission_change_json)%' WHERE c.TABLE_SCHEMA=DATABASE() AND c.TABLE_NAME='op_rh_v2_m11_configuration_audit' AND c.COLUMN_NAME='permission_change_json' GROUP BY c.COLUMN_TYPE,c.IS_NULLABLE")"
  [[ "$before" == "$after" && "$state" == 'longtext|YES|1' ]] || { echo "M11 audit absent-state reconciliation failed: $state" >&2; return 26; }
  apply_schema_migration "$schema" "$audit_migration"
  [[ "$(query_schema "$schema" "SELECT SHA2(CONCAT(id,'|',actor_portal_user_id,'|',permission_key,'|',workplace_id,'|',entity_type,'|',entity_id,'|',action,'|',created_at_utc),256) FROM op_rh_v2_m11_configuration_audit WHERE id=9900220")" == "$before" ]] || { echo 'M11 audit migration repeat changed history' >&2; return 27; }
  "$MARIADB_BIN" --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot "$schema" -e \
    "INSERT INTO op_rh_v2_m11_configuration_audit (actor_portal_user_id,permission_key,entity_type,action,permission_change_json) VALUES (9900220,'synthetic.permission','GRANT','VALID_JSON','{\"before\":null,\"after\":{\"granted\":1}}')"
  if "$MARIADB_BIN" --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot "$schema" -e \
    "INSERT INTO op_rh_v2_m11_configuration_audit (actor_portal_user_id,permission_key,entity_type,action,permission_change_json) VALUES (9900220,'synthetic.permission','GRANT','INVALID_JSON','not-json')" >/dev/null 2>&1; then
    echo 'M11 audit JSON validation accepted invalid JSON' >&2; return 28
  fi
  echo "M11_AUDIT absent/valid-json/invalidation/repeat PASS MariaDB=$version historical_hash_preserved=YES"

  # Existing valid JSON contract is a no-op; missing validation or wrong type is rejected.
  for shape in correct partial incompatible weak-validation; do
    "$MARIADB_BIN" --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot "$schema" <<SQL
DROP TABLE op_rh_v2_m11_configuration_audit;
$create_audit_base;
$( [[ "$shape" == correct ]] && echo 'ALTER TABLE op_rh_v2_m11_configuration_audit ADD COLUMN permission_change_json JSON NULL AFTER action;' )
$( [[ "$shape" == partial ]] && echo 'ALTER TABLE op_rh_v2_m11_configuration_audit ADD COLUMN permission_change_json LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL AFTER action;' )
$( [[ "$shape" == weak-validation ]] && echo "ALTER TABLE op_rh_v2_m11_configuration_audit ADD COLUMN permission_change_json LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL AFTER action, ADD CONSTRAINT chk_cfg02b_weak_json CHECK (JSON_VALID(permission_change_json) OR permission_change_json = 'not-json');" )
$( [[ "$shape" == incompatible ]] && echo 'ALTER TABLE op_rh_v2_m11_configuration_audit ADD COLUMN permission_change_json VARCHAR(100) NULL AFTER action;' )
SQL
    if [[ "$shape" == correct ]]; then
      "$MARIADB_BIN" --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot "$schema" -e \
        "INSERT INTO op_rh_v2_m11_configuration_audit (actor_portal_user_id,permission_key,entity_type,action,permission_change_json) VALUES (9900221,'synthetic.permission','GRANT','KEEP_JSON','{\"granted\":1}')"
      before="$(query_schema "$schema" "SELECT SHA2(CONCAT(id,'|',permission_change_json),256) FROM op_rh_v2_m11_configuration_audit")"
      apply_schema_migration "$schema" "$audit_migration"
      after="$(query_schema "$schema" "SELECT SHA2(CONCAT(id,'|',permission_change_json),256) FROM op_rh_v2_m11_configuration_audit")"
      [[ "$before" == "$after" ]] || { echo 'Correct M11 audit shape/data changed' >&2; return 29; }
      echo "M11_AUDIT correct/no-op PASS MariaDB=$version"
    else
      local before_ddl after_ddl
      before_ddl="$("$MARIADB_BIN" --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot "$schema" -e 'SHOW CREATE TABLE op_rh_v2_m11_configuration_audit' | sha256sum | awk '{print $1}')"
      if apply_schema_migration "$schema" "$audit_migration" >/dev/null 2>&1; then echo "M11 audit $shape shape unexpectedly accepted" >&2; return 30; fi
      "$MARIADB_BIN" --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot "$schema" -e 'DROP PROCEDURE IF EXISTS checador_cfg02b_reconcile_m11_audit_json_20261215' >/dev/null 2>&1 || true
      state="$(query_schema "$schema" "SELECT CONCAT(COLUMN_TYPE,'|',IS_NULLABLE) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_v2_m11_configuration_audit' AND COLUMN_NAME='permission_change_json'")"
      after_ddl="$("$MARIADB_BIN" --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot "$schema" -e 'SHOW CREATE TABLE op_rh_v2_m11_configuration_audit' | sha256sum | awk '{print $1}')"
      expected='longtext|YES'; [[ "$shape" == incompatible ]] && expected='varchar(100)|YES'
      [[ "$state" == "$expected" && "$before_ddl" == "$after_ddl" ]] || { echo "M11 audit $shape rejection changed schema: $state" >&2; return 31; }
      echo "M11_AUDIT $shape rejection PASS MariaDB=$version"
    fi
  done
  "$MARIADB_BIN" --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot -e "DROP DATABASE $schema"
}

for version in 10.11.19 11.8.8; do
  IMAGE="docker.io/library/mariadb:${version}"
  "$PODMAN_BIN" image exists "$IMAGE" || { echo "Disposable image is not already installed: $IMAGE" >&2; exit 5; }
  echo "PREPARING_ISOLATED_VERSION $version"
  NAME="checador-config02b-${version//./}-$$"
  PORT="$(shuf -i 34101-34999 -n 1)"
  "$PODMAN_BIN" run --detach --name "$NAME" --publish "127.0.0.1:${PORT}:3306" \
    --env MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=1 --env MARIADB_ROOT_HOST='%' \
    --env MARIADB_DATABASE=checador_config02b_schema "$IMAGE" >/dev/null
  ready=0
  for _ in $(seq 1 150); do
    if mariadb-admin --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot ping >/dev/null 2>&1; then ready=1; break; fi
    sleep 0.2
  done
  [[ "$ready" == 1 ]] || { echo "MariaDB $version disposable instance failed to start" >&2; exit 6; }
  actual="$("$MARIADB_BIN" --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot -N -e 'SELECT VERSION()')"
  [[ "$actual" == "$version"* ]] || { echo "Expected MariaDB $version; got $actual" >&2; exit 7; }
  published="$("$PODMAN_BIN" port "$NAME" 3306/tcp)"
  [[ "$published" == "127.0.0.1:${PORT}" ]]
  echo "ISOLATED_VERSION $actual TCP_BIND=127.0.0.1:${PORT} SNAPSHOT_ROWS=0"
  echo "IMPORTING_SCHEMA_SNAPSHOT $version"
  "$MARIADB_BIN" --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot < "$SCHEMA_FILE"
  identity="$("$MARIADB_BIN" --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot -N -e 'SELECT @@datadir,@@hostname,@@port,@@skip_networking')"
  [[ "$identity" == *$'\t3306\t0' ]]
  echo "ISOLATED_INSTANCE_IDENTITY $version $identity"

  exercise_reconciliation_migrations

  # Exercise the already-proposed audit extension against the official base
  # table shape in a separate database inside the disposable MariaDB instance.
  "$MARIADB_BIN" --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot <<'SQL'
CREATE DATABASE bd_admongas CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE TABLE bd_admongas.op_rh_v2_m11_configuration_audit (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  actor_portal_user_id INT UNSIGNED NOT NULL,
  permission_key VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  workplace_id INT UNSIGNED NULL,
  entity_type VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  entity_id BIGINT UNSIGNED NULL,
  action VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_at_utc DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_m11_configuration_audit_scope (workplace_id, created_at_utc),
  KEY idx_m11_configuration_audit_entity (entity_type, entity_id, created_at_utc),
  KEY idx_m11_configuration_audit_actor (actor_portal_user_id, created_at_utc)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SQL
  "$MARIADB_BIN" --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot < \
    "$ROOT/docs/v2/CHECADOR_V2_PERMISSION_CHANGE_AUDIT_ADD_COLUMN_PROPOSAL.sql"
  audit_extension="$(query "SELECT CONCAT(c.COLUMN_TYPE,'|',c.IS_NULLABLE,'|',COUNT(k.CONSTRAINT_NAME)) FROM information_schema.COLUMNS c LEFT JOIN information_schema.TABLE_CONSTRAINTS k ON k.TABLE_SCHEMA=c.TABLE_SCHEMA AND k.TABLE_NAME=c.TABLE_NAME AND k.CONSTRAINT_NAME=c.COLUMN_NAME AND k.CONSTRAINT_TYPE='CHECK' WHERE c.TABLE_SCHEMA='bd_admongas' AND c.TABLE_NAME='op_rh_v2_m11_configuration_audit' AND c.COLUMN_NAME='permission_change_json' GROUP BY c.COLUMN_TYPE,c.IS_NULLABLE")"
  [[ "$audit_extension" == 'longtext|YES|1' ]] || { echo "M11 audit extension postcondition failed on MariaDB $version: $audit_extension" >&2; exit 17; }
  "$MARIADB_BIN" --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot < \
    "$ROOT/docs/v2/CHECADOR_V2_PERMISSION_CHANGE_AUDIT_ADD_COLUMN_PROPOSAL.sql" >/dev/null
  [[ "$(query "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='bd_admongas' AND TABLE_NAME='op_rh_v2_m11_configuration_audit' AND COLUMN_NAME='permission_change_json'")" == 1 ]] || { echo "M11 audit extension repeat changed its state on MariaDB $version" >&2; exit 18; }
  echo "M11_AUDIT_EXTENSION $version PASS nullable JSON column/check; proposal repeat unchanged"

  # Seed synthetic pre-migration rows only in this disposable schema.
  "$MARIADB_BIN" --no-defaults --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot checador_config02b_schema <<'SQL'
INSERT INTO op_rh_v2_permission_grants
 (id,permission_key,principal_type,principal_id,granted,valid_from_utc,valid_until_utc,active,reason,source_task,updated_by_user_id)
VALUES (9900202,'checador.acceso','USER',9900202,1,NULL,NULL,1,'Synthetic historical grant','CONFIG02B_ISOLATED',NULL);
INSERT INTO op_rh_v2_attendance_policy_versions
 (id,workplace_id,policy_version,effective_from_local_date,timezone_id,retardo_tolerance_minutes,incidence_deadline_days,actor_portal_user_id,source,idempotency_key)
VALUES (9900202,9900202,1,'2026-01-01','America/Mexico_City',20,5,9900202,'TEST','config02b-policy-synthetic');
INSERT INTO op_rh_v2_incidencias_maestro
 (id,uuid_incidencia,id_personal,id_estacion,id_localidad,tipo_incidencia,alcance_incidencia,fecha_inicio_local,fecha_fin_local,estado_actual,revision_actual)
VALUES (9900202,'config02b-synthetic-incidence',9900202,NULL,NULL,'VACATION','WORKER','2026-01-01','2026-01-01','PENDING_APPROVAL',1);
INSERT INTO op_rh_v2_incidencias_revisiones
 (id,id_incidencia_maestro,revision_numero,estado_revision,motivo,folio_evidencia,creado_por_usuario_id,aprobado_por_usuario_id)
VALUES (9900202,9900202,1,'PENDING_APPROVAL','Synthetic historical revision',NULL,9900202,NULL);
INSERT INTO op_rh_v2_solicitudes_acceso_temporal
 (id,request_uuid,successful_validation_uuid,id_dispositivo,id_estacion,referencia_externa_personal,id_personal_resuelto,reason,status,pin_hash,pin_failed_attempts,requested_at_utc,request_expires_at_utc)
VALUES (9900202,'config02b-synthetic-request',NULL,9900202,9900202,'synthetic-person-ref',9900202,'SYNTHETIC','PENDING',NULL,0,'2026-01-01 00:00:00','2026-01-02 00:00:00');
SQL

  grant_before="$(query "SELECT SHA2(CAST(JSON_OBJECT('id',id,'permission_key',permission_key,'principal_type',principal_type,'principal_id',principal_id,'granted',granted,'valid_from_utc',valid_from_utc,'valid_until_utc',valid_until_utc,'active',active,'reason',reason,'source_task',source_task,'updated_by_user_id',updated_by_user_id) AS CHAR),256) FROM op_rh_v2_permission_grants WHERE id=9900202")"
  policy_before="$(query "SELECT SHA2(CAST(JSON_OBJECT('id',id,'workplace_id',workplace_id,'policy_version',policy_version,'effective_from_local_date',effective_from_local_date,'timezone_id',timezone_id,'retardo_tolerance_minutes',retardo_tolerance_minutes,'incidence_deadline_days',incidence_deadline_days,'actor_portal_user_id',actor_portal_user_id,'source',source,'idempotency_key',idempotency_key) AS CHAR),256) FROM op_rh_v2_attendance_policy_versions WHERE id=9900202")"
  revision_before="$(query "SELECT SHA2(CAST(JSON_OBJECT('id',id,'id_incidencia_maestro',id_incidencia_maestro,'revision_numero',revision_numero,'estado_revision',estado_revision,'motivo',motivo,'folio_evidencia',folio_evidencia,'creado_por_usuario_id',creado_por_usuario_id,'aprobado_por_usuario_id',aprobado_por_usuario_id,'creado_at_utc',creado_at_utc) AS CHAR),256) FROM op_rh_v2_incidencias_revisiones WHERE id=9900202")"
  request_before="$(query "SELECT SHA2(CAST(JSON_OBJECT('id',id,'request_uuid',request_uuid,'successful_validation_uuid',successful_validation_uuid,'id_dispositivo',id_dispositivo,'id_estacion',id_estacion,'referencia_externa_personal',referencia_externa_personal,'id_personal_resuelto',id_personal_resuelto,'reason',reason,'status',status,'pin_hash',pin_hash,'pin_failed_attempts',pin_failed_attempts,'requested_at_utc',requested_at_utc,'request_expires_at_utc',request_expires_at_utc) AS CHAR),256) FROM op_rh_v2_solicitudes_acceso_temporal WHERE id=9900202")"

  prepare_limited_migration_account
  migration_index=0
  for migration in \
    "$API_ROOT/migraciones/v2/2026_11_30_000001_add_v2_temporary_access_punch_binding.sql" \
    "$API_ROOT/migraciones/v2/2026_11_30_000002_temporary_access_dual_origin_v11.sql" \
    "$API_ROOT/migraciones/v2/2026_12_03_000001_add_m11_temporal_attendance_status.sql" \
    "$API_ROOT/migraciones/v2/2026_12_07_000001_add_incidence_authorization_policy_provenance.sql" \
    "$API_ROOT/migraciones/v2/2026_12_11_000001_create_m06_station_responsibility_persistence.sql"; do
    echo "APPLY_ISOLATED_MIGRATION $(basename "$migration") $version"
    if (( migration_index < 4 )); then
      if (( migration_index == 3 )); then grant_temporary_references; fi
      apply_limited_migration "$migration"
      if (( migration_index == 3 )); then revoke_temporary_references; fi
    else
      # The local-only acceptance contract uses root@localhost as M06 trigger DEFINER.
      "$PODMAN_BIN" exec -i "$NAME" mariadb --no-defaults --protocol=SOCKET -uroot \
        --database=checador_config02b_schema < "$migration"
    fi
    "$PODMAN_BIN" exec "$NAME" mariadb-admin --no-defaults --protocol=SOCKET -uroot ping >/dev/null
    ((migration_index += 1))
  done
  remove_limited_migration_account

  grant_after="$(query "SELECT SHA2(CAST(JSON_OBJECT('id',id,'permission_key',permission_key,'principal_type',principal_type,'principal_id',principal_id,'granted',granted,'valid_from_utc',valid_from_utc,'valid_until_utc',valid_until_utc,'active',active,'reason',reason,'source_task',source_task,'updated_by_user_id',updated_by_user_id) AS CHAR),256) FROM op_rh_v2_permission_grants WHERE id=9900202")"
  policy_after="$(query "SELECT SHA2(CAST(JSON_OBJECT('id',id,'workplace_id',workplace_id,'policy_version',policy_version,'effective_from_local_date',effective_from_local_date,'timezone_id',timezone_id,'retardo_tolerance_minutes',retardo_tolerance_minutes,'incidence_deadline_days',incidence_deadline_days,'actor_portal_user_id',actor_portal_user_id,'source',source,'idempotency_key',idempotency_key) AS CHAR),256) FROM op_rh_v2_attendance_policy_versions WHERE id=9900202")"
  revision_after="$(query "SELECT SHA2(CAST(JSON_OBJECT('id',id,'id_incidencia_maestro',id_incidencia_maestro,'revision_numero',revision_numero,'estado_revision',estado_revision,'motivo',motivo,'folio_evidencia',folio_evidencia,'creado_por_usuario_id',creado_por_usuario_id,'aprobado_por_usuario_id',aprobado_por_usuario_id,'creado_at_utc',creado_at_utc) AS CHAR),256) FROM op_rh_v2_incidencias_revisiones WHERE id=9900202")"
  request_after="$(query "SELECT SHA2(CAST(JSON_OBJECT('id',id,'request_uuid',request_uuid,'successful_validation_uuid',successful_validation_uuid,'id_dispositivo',id_dispositivo,'id_estacion',id_estacion,'referencia_externa_personal',referencia_externa_personal,'id_personal_resuelto',id_personal_resuelto,'reason',reason,'status',status,'pin_hash',pin_hash,'pin_failed_attempts',pin_failed_attempts,'requested_at_utc',requested_at_utc,'request_expires_at_utc',request_expires_at_utc) AS CHAR),256) FROM op_rh_v2_solicitudes_acceso_temporal WHERE id=9900202")"
  [[ -n "$grant_before" && "$grant_before" == "$grant_after" ]] || { echo "Grant preservation failed for MariaDB $version" >&2; exit 8; }
  [[ -n "$policy_before" && "$policy_before" == "$policy_after" ]] || { echo "Policy preservation failed for MariaDB $version" >&2; exit 9; }
  [[ -n "$revision_before" && "$revision_before" == "$revision_after" ]] || { echo "Revision preservation failed for MariaDB $version" >&2; exit 10; }
  [[ -n "$request_before" && "$request_before" == "$request_after" ]] || { echo "Temporary-access request preservation failed for MariaDB $version" >&2; exit 11; }
  echo "DATA_PRESERVATION $version PASS synthetic grant/policy/revision/request hashes unchanged"

  m06_tables="$(query "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('op_rh_v2_m06_responsibility_versions','op_rh_v2_m06_responsibility_workplace_control','op_rh_v2_m06_responsibility_rules','op_rh_v2_m06_responsibility_rule_positions','op_rh_v2_m06_responsibility_rule_users','op_rh_v2_m06_responsibility_publication_evidence','op_rh_v2_m06_authorization_evidence','op_rh_v2_m06_authorization_evidence_revisions')")"
  m06_triggers="$(query "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME LIKE 'trg_m06_%'")"
  m06_trigger_definers="$(query "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME LIKE 'trg_m06_%' AND DEFINER='root@localhost'")"
  m06_foreign_keys="$(query "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_TYPE='FOREIGN KEY' AND CONSTRAINT_NAME LIKE 'fk_m06_%'")"
  m06_checks="$(query "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_TYPE='CHECK' AND CONSTRAINT_NAME LIKE 'chk_m06_%'")"
  columns="$(query "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND ((TABLE_NAME='op_rh_v2_incidencias_revisiones' AND COLUMN_NAME IN ('id_politica_m11','id_m06_responsibility_version','modalidad_autorizacion_m06','id_m06_authorization_evidence')) OR (TABLE_NAME='op_rh_v2_attendance_policy_versions' AND COLUMN_NAME IN ('possible_absence_threshold_minutes','incidence_authorization_rules_json')) OR (TABLE_NAME='op_rh_v2_evaluaciones_administrativas' AND COLUMN_NAME IN ('estado_entrada_temporal','umbral_posible_falta_segundos')) OR (TABLE_NAME='op_rh_v2_solicitudes_acceso_temporal' AND COLUMN_NAME IN ('punch_binding_state','linked_punch_event_uuid','request_origin','pin_lookup_key_id','pin_lookup_hmac'))) ")"
  temp_tables="$(query "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('op_rh_v2_temporary_access_biometric_alerts','op_rh_v2_temporary_access_pin_attempts','op_rh_v2_temporary_access_pin_device_limit','op_rh_v2_temporary_access_device_rate_events')")"
  expected_request="$(query "SELECT CONCAT(request_origin,'|',punch_binding_state,'|',COALESCE(pin_lookup_key_id,'NULL'),'|',COALESCE(pin_lookup_hmac,'NULL')) FROM op_rh_v2_solicitudes_acceso_temporal WHERE id=9900202")"
  [[ "$m06_tables" == 8 && "$m06_triggers" == 21 && "$m06_trigger_definers" == 21 \
    && "$m06_foreign_keys" == 25 && "$m06_checks" == 6 && "$columns" == 13 && "$temp_tables" == 4 ]] || {
    echo "Schema postcondition failed on MariaDB $version: m06_tables=$m06_tables m06_triggers=$m06_triggers root_definers=$m06_trigger_definers m06_fks=$m06_foreign_keys m06_checks=$m06_checks columns=$columns temp_tables=$temp_tables" >&2; exit 12;
  }
  [[ "$expected_request" == 'LEGACY_V1|LEGACY_REVIEW|NULL|NULL' ]] || { echo "Legacy temporary-access defaults mismatch on MariaDB $version: $expected_request" >&2; exit 13; }
  [[ "$(query 'SELECT COUNT(*) FROM op_rh_v2_m06_responsibility_versions')" == 0 ]] || { echo 'Unexpected M06 locality activation seeded'; exit 14; }
  [[ "$(query 'SELECT COUNT(*) FROM op_rh_checador_periodicidad_version')" == 0 ]] || { echo 'Unexpected period configuration seeded'; exit 15; }
  [[ "$(query 'SELECT COUNT(*) FROM op_rh_v2_turnos_confirmaciones_periodo')" == 0 ]] || { echo 'Unexpected period confirmation seeded'; exit 16; }
  echo "MIGRATION_MATRIX $version PASS M06=8 tables/$m06_foreign_keys FKs/$m06_checks checks/$m06_triggers root@localhost triggers; M11/TA/M06 columns=$columns; TA tables=$temp_tables; no real activations"

  if ! "$MARIADB_CHECK_BIN" --no-defaults --skip-ssl --protocol=tcp -h127.0.0.1 -P"$PORT" -uroot --check \
    checador_config02b_schema op_rh_v2_solicitudes_acceso_temporal \
    op_rh_v2_attendance_policy_versions op_rh_v2_evaluaciones_administrativas \
    op_rh_v2_incidencias_revisiones op_rh_v2_temporary_access_biometric_alerts \
    op_rh_v2_temporary_access_pin_attempts op_rh_v2_temporary_access_pin_device_limit \
    op_rh_v2_temporary_access_device_rate_events op_rh_v2_m06_responsibility_versions \
    op_rh_v2_m06_responsibility_workplace_control op_rh_v2_m06_responsibility_rules \
    op_rh_v2_m06_responsibility_rule_positions op_rh_v2_m06_responsibility_rule_users \
    op_rh_v2_m06_responsibility_publication_evidence op_rh_v2_m06_authorization_evidence \
    op_rh_v2_m06_authorization_evidence_revisions > "$TROOT/postflight-check.log" 2>&1; then
    echo 'Disposable mariadb-check failed:' >&2
    tr -cd '\11\12\15\40-\176' < "$TROOT/postflight-check.log" >&2
    exit 46
  fi
  checked_tables="$(grep -Ec '(^|[[:space:]])OK$' "$TROOT/postflight-check.log" || true)"
  [[ "$checked_tables" == 16 ]] || { echo "Disposable postflight mariadb-check incomplete for $version: $checked_tables/16" >&2; exit 47; }
  echo "POSTFLIGHT_TABLE_CHECK $version PASS 16/16"

  "$PODMAN_BIN" rm -f "$NAME" >/dev/null
  NAME=""
  PORT=""
done

echo 'RESULT: MariaDB 10.11.19 and 11.8.8 isolated schema migration matrix PASS; local bd_admongas was read-only.'
