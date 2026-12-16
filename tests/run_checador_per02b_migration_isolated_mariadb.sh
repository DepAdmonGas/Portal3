#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PHP_BIN="${PHP_BIN:-php}"
if ! command -v "$PHP_BIN" >/dev/null 2>&1; then
  echo "PHP interpreter not found: $PHP_BIN" >&2
  exit 2
fi
CONCURRENT_WEEK_START="$("$PHP_BIN" -r '$today = new DateTimeImmutable("today", new DateTimeZone("America/Mexico_City")); echo $today->modify("next thursday")->format("Y-m-d");')"
ROLLBACK_QUINCENA_START="$("$PHP_BIN" -r '$today = new DateTimeImmutable("today", new DateTimeZone("America/Mexico_City")); $latest = new DateTimeImmutable("2027-04-01", $today->getTimezone()); $date = $today > $latest ? $today : $latest; do { $day = (int) $date->format("j"); if ($date > $latest && in_array($day, [1, 16], true)) break; $date = $date->modify("+1 day"); } while (true); echo $date->format("Y-m-d");')"
TROOT="$(mktemp -d /tmp/checador-per02b-mariadb-XXXXXXXX)"

cleanup() {
  local status=$?
  if [[ $status -ne 0 && -f "$TROOT/mariadb.log" ]]; then cat "$TROOT/mariadb.log" >&2; fi
  if [[ -S "$TROOT/mysql.sock" ]]; then mariadb-admin --no-defaults -uroot --socket="$TROOT/mysql.sock" shutdown >/dev/null 2>&1 || true; fi
  if [[ "$TROOT" =~ ^/tmp/checador-per02b-mariadb-[A-Za-z0-9]+$ \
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
  -e 'CREATE DATABASE per02b_migration_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'

mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" per02b_migration_test <<'SQL'
CREATE TABLE op_rh_localidades (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB;
CREATE TABLE tb_usuarios (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB;
INSERT INTO op_rh_localidades (id) VALUES (1), (2);
INSERT INTO tb_usuarios (id) VALUES (7);
SQL

mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" per02b_migration_test \
  < "$ROOT/database/migrations/2026_12_09_000001_create_op_rh_checador_periodicidad_version.sql"

# DDL is an intentional one-time migration. A second invocation must stop on
# existing schema objects without changing the empty, successfully installed schema.
if mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" per02b_migration_test \
  < "$ROOT/database/migrations/2026_12_09_000001_create_op_rh_checador_periodicidad_version.sql" \
  >/dev/null 2>&1; then
  echo 'FAIL repeated one-time migration unexpectedly succeeded'; exit 1
else
  echo 'PASS repeated one-time migration is rejected';
fi
repeat_state="$(mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" -N per02b_migration_test -e \
  "SELECT (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_checador_periodicidad_version'),(SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE='op_rh_checador_periodicidad_version'),(SELECT COUNT(*) FROM op_rh_checador_periodicidad_version)")"
if [[ "$repeat_state" != $'1\t3\t0' ]]; then
  echo "FAIL repeated migration changed the installed schema: $repeat_state"; exit 1
fi
echo 'PASS failed repeat leaves table, three triggers, and zero rows unchanged'
schema_state="$(mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" -N per02b_migration_test -e \
  "SELECT (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_checador_periodicidad_version' AND CONSTRAINT_TYPE='FOREIGN KEY'),(SELECT COUNT(DISTINCT INDEX_NAME) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_checador_periodicidad_version' AND NON_UNIQUE=0),(SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE='op_rh_checador_periodicidad_version')")"
if [[ "$schema_state" != $'3\t6\t3' ]]; then
  echo "FAIL migration schema object counts mismatch: $schema_state"; exit 1
fi
echo 'PASS schema has three foreign keys, six unique indexes including PRIMARY, and three triggers'

mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" per02b_migration_test <<'SQL'
INSERT INTO op_rh_checador_periodicidad_version
    (localidad_id, revision_no, periodicidad, vigencia_desde, supersedes_id,
     responsable_usuario_id, registrada_en_utc, motivo, idempotency_key_sha256, payload_fingerprint)
VALUES
    (1, 1, 'SEMANAL', '2026-12-10', NULL, 7, '2026-12-09 12:00:00.000000', 'Prueba aislada', REPEAT('a', 64), REPEAT('b', 64));

INSERT INTO op_rh_checador_periodicidad_version
    (localidad_id, revision_no, periodicidad, vigencia_desde, supersedes_id,
     responsable_usuario_id, registrada_en_utc, motivo, idempotency_key_sha256, payload_fingerprint)
VALUES
    (1, 2, 'QUINCENAL', '2027-04-01', 1, 7, '2026-12-09 12:01:00.000000', 'Transición aislada', REPEAT('c', 64), REPEAT('d', 64));
SQL

cat > "$TROOT/period_config_write.php" <<'PHP'
<?php
declare(strict_types=1);
require getenv('PER02B_PORTAL3_ROOT') . '/vendor/autoload.php';
$capsule = new Illuminate\Database\Capsule\Manager();
$capsule->addConnection([
    'driver' => 'mysql', 'host' => 'localhost', 'port' => 0,
    'unix_socket' => getenv('PER02B_DB_SOCKET'),
    'database' => 'per02b_migration_test', 'username' => 'root', 'password' => '',
    'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '',
], 'default');
$capsule->setAsGlobal();
$capsule->bootEloquent();
$mode = getenv('PER02B_TEST_MODE');
if ($mode === 'concurrent') {
    file_put_contents(getenv('PER02B_READY_FILE'), 'ready');
    $deadline = microtime(true) + 10;
    while (!is_file(getenv('PER02B_GO_FILE')) && microtime(true) < $deadline) usleep(10000);
    if (!is_file(getenv('PER02B_GO_FILE'))) exit(3);
    $key = (string) getenv('PER02B_KEY');
    $result = App\Services\ChecadorPayrollPeriodConfigurationService::appendConfiguration(
        2, 'SEMANAL', (string) getenv('PER02B_CONCURRENT_WEEK_START'), 'Concurrency regression', $key, 0, 7
    );
} else {
    $result = App\Services\ChecadorPayrollPeriodConfigurationService::appendConfiguration(
        1, 'QUINCENAL', (string) getenv('PER02B_ROLLBACK_QUINCENA_START'), 'Forced rollback regression', str_repeat('c', 48), 2, 7
    );
}
echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
PHP

export PER02B_PORTAL3_ROOT="$ROOT"
export PER02B_DB_SOCKET="$TROOT/mysql.sock"
export PER02B_CONCURRENT_WEEK_START="$CONCURRENT_WEEK_START"
export PER02B_ROLLBACK_QUINCENA_START="$ROLLBACK_QUINCENA_START"
export PER02B_TEST_MODE=concurrent
export PER02B_GO_FILE="$TROOT/concurrent.go"
export PER02B_READY_FILE="$TROOT/concurrent-a.ready"
export PER02B_KEY=per02b_concurrent_writer_aaaaaaaaaaaa
"$PHP_BIN" "$TROOT/period_config_write.php" > "$TROOT/concurrent-a.json" &
writer_a=$!
export PER02B_READY_FILE="$TROOT/concurrent-b.ready"
export PER02B_KEY=per02b_concurrent_writer_bbbbbbbbbbbb
"$PHP_BIN" "$TROOT/period_config_write.php" > "$TROOT/concurrent-b.json" &
writer_b=$!
for _ in $(seq 1 100); do
  if [[ -f "$TROOT/concurrent-a.ready" && -f "$TROOT/concurrent-b.ready" ]]; then break; fi
  sleep 0.02
done
if [[ ! -f "$TROOT/concurrent-a.ready" || ! -f "$TROOT/concurrent-b.ready" ]]; then
  echo 'FAIL concurrent writers did not reach the start barrier'; exit 1
fi
touch "$PER02B_GO_FILE"
wait "$writer_a"
wait "$writer_b"
if [[ $(grep -l '"ok":true' "$TROOT/concurrent-a.json" "$TROOT/concurrent-b.json" | wc -l) -ne 1 \
  || $(grep -l '"error":"stale_revision"' "$TROOT/concurrent-a.json" "$TROOT/concurrent-b.json" | wc -l) -ne 1 \
  || $(mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" -N per02b_migration_test -e \
      'SELECT COUNT(*) FROM op_rh_checador_periodicidad_version WHERE localidad_id=2') -ne 1 ]]; then
  cat "$TROOT/concurrent-a.json" "$TROOT/concurrent-b.json" >&2
  echo 'FAIL concurrent expectedRevision=0 writers did not serialize to one row'; exit 1
fi
echo 'PASS concurrent writers serialize: one insert, one stale-revision rejection'

if mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" per02b_migration_test -e \
  "INSERT INTO op_rh_checador_periodicidad_version (localidad_id,revision_no,periodicidad,vigencia_desde,supersedes_id,responsable_usuario_id,registrada_en_utc,motivo,idempotency_key_sha256,payload_fingerprint) VALUES (1,1,'SEMANAL','2028-01-01',NULL,7,'2026-12-09 12:02:00.000000','Debe fallar por revisión única',REPEAT('k',64),REPEAT('l',64))"; then
  echo 'FAIL duplicate locality revision accepted'; exit 1
else echo 'PASS duplicate locality revision rejected by unique index'; fi

if mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" per02b_migration_test -e \
  "INSERT INTO op_rh_checador_periodicidad_version (localidad_id,revision_no,periodicidad,vigencia_desde,supersedes_id,responsable_usuario_id,registrada_en_utc,motivo,idempotency_key_sha256,payload_fingerprint) VALUES (2,2,'SEMANAL','2027-04-01',3,7,'2026-12-09 12:02:00.000000','Debe fallar por clave idempotente única',REPEAT('a',64),REPEAT('m',64))"; then
  echo 'FAIL duplicate idempotency key accepted'; exit 1
else echo 'PASS duplicate idempotency key rejected by unique index'; fi

mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" per02b_migration_test -e \
  "CREATE TRIGGER trg_per02b_test_force_rollback BEFORE INSERT ON op_rh_checador_periodicidad_version FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='forced isolated rollback'"
export PER02B_TEST_MODE=rollback
rollback_result="$("$PHP_BIN" "$TROOT/period_config_write.php")"
if [[ "$rollback_result" != *'"ok":false'* \
  || $(mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" -N per02b_migration_test -e \
      'SELECT COUNT(*) FROM op_rh_checador_periodicidad_version WHERE localidad_id=1') -ne 2 ]]; then
  echo "FAIL failed append did not roll back: $rollback_result"; exit 1
fi
echo 'PASS forced append failure rolls back without adding a revision'

if mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" per02b_migration_test -e \
  "INSERT INTO op_rh_checador_periodicidad_version (localidad_id,revision_no,periodicidad,vigencia_desde,supersedes_id,responsable_usuario_id,registrada_en_utc,motivo,idempotency_key_sha256,payload_fingerprint) VALUES (2,2,'SEMANAL','2027-04-01',1,7,'2026-12-09 12:02:00.000000','Debe fallar',REPEAT('e',64),REPEAT('f',64))"; then
  echo 'FAIL cross-locality supersedes accepted'; exit 1
else echo 'PASS cross-locality supersedes rejected'; fi

if mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" per02b_migration_test -e \
  "INSERT INTO op_rh_checador_periodicidad_version (localidad_id,revision_no,periodicidad,vigencia_desde,supersedes_id,responsable_usuario_id,registrada_en_utc,motivo,idempotency_key_sha256,payload_fingerprint) VALUES (1,4,'SEMANAL','2027-04-08',2,7,'2026-12-09 12:02:00.000000','Debe fallar',REPEAT('g',64),REPEAT('h',64))"; then
  echo 'FAIL revision gap accepted'; exit 1
else echo 'PASS revision gap rejected'; fi

if mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" per02b_migration_test -e \
  "UPDATE op_rh_checador_periodicidad_version SET motivo='alterado' WHERE id=1"; then
  echo 'FAIL update to immutable history accepted'; exit 1
else echo 'PASS update to immutable history rejected'; fi

if mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" per02b_migration_test -e \
  'DELETE FROM op_rh_checador_periodicidad_version WHERE id=1'; then
  echo 'FAIL delete from immutable history accepted'; exit 1
else echo 'PASS delete from immutable history rejected'; fi

if mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" per02b_migration_test -e \
  "INSERT INTO op_rh_checador_periodicidad_version (localidad_id,revision_no,periodicidad,vigencia_desde,supersedes_id,responsable_usuario_id,registrada_en_utc,motivo,idempotency_key_sha256,payload_fingerprint) VALUES (1,3,'SEMANAL','2027-04-01',2,7,'2026-12-09 12:02:00.000000','Debe fallar',REPEAT('i',64),REPEAT('j',64))"; then
  echo 'FAIL duplicate locality effective date accepted'; exit 1
else echo 'PASS duplicate locality effective date rejected'; fi

printf 'MariaDB isolated version: '
mariadb --no-defaults -uroot --socket="$TROOT/mysql.sock" -N -e 'SELECT VERSION()'
printf 'PER02B MIGRATION ISOLATED: PASS\n'
