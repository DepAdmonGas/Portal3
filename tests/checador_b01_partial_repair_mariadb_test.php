<?php

declare(strict_types=1);

$guard = (string) getenv('CHECADOR_API_TEST_GUARD');
if ($guard === '' || !is_file($guard)) throw new RuntimeException('API_ISOLATION_GUARD_UNAVAILABLE');
require_once $guard;
$socket = TestMariaDbIsolationGuard::requireExplicitAuthorization();
$db = new mysqli('localhost', (string) getenv('DB_USER'), (string) getenv('DB_PASS'), (string) getenv('DB_NAME'), (int) getenv('DB_PORT'), $socket);
$identity = TestMariaDbIsolationGuard::assertConnection($db, $socket);
$version = (string) $db->query('SELECT VERSION() version')->fetch_assoc()['version'];
if (!str_starts_with($version, '10.11.19-MariaDB-')) throw new RuntimeException('EXPECTED_MARIADB_10_11_19');

$passes = 0;
$fails = [];
$assert = static function (bool $condition, string $name) use (&$passes, &$fails): void {
    echo ($condition ? 'PASS ' : 'FAIL ') . $name . PHP_EOL;
    if ($condition) $passes++; else $fails[] = $name;
};
$repair = file_get_contents(__DIR__ . '/../docs/v2/CHECADOR_V2_PORTAL3_PROMPT07_B01_PARTIAL_ADDITIVE_REPAIR.sql');
if (!is_string($repair) || $repair === '') throw new RuntimeException('B01_PARTIAL_REPAIR_SQL_UNAVAILABLE');
$scratch = 'p08_b01_' . bin2hex(random_bytes(5));
if (preg_match('/\A[a-z0-9_]{1,64}\z/D', $scratch) !== 1) throw new RuntimeException('INVALID_SCRATCH_SCHEMA');
$db->query("CREATE DATABASE `{$scratch}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$runRepair = static function (mysqli $db, string $sql): array {
    if (!$db->multi_query($sql)) throw new RuntimeException('B01_REPAIR_SQL_FAILED:' . $db->error);
    $postcheck = [];
    do {
        $result = $db->store_result();
        if ($result instanceof mysqli_result) {
            if ($result->field_count >= 2) while ($row = $result->fetch_assoc()) $postcheck[(string) $row['item']] = (string) $row['status'];
            $result->free();
        }
        if (!$db->more_results()) break;
        if (!$db->next_result()) throw new RuntimeException('B01_REPAIR_SQL_FAILED:' . $db->error);
    } while (true);
    return $postcheck;
};

try {
    $db->select_db($scratch);
    $db->query("CREATE TABLE op_rh_v2_evaluaciones_administrativas (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        estado_revision_humana VARCHAR(32) NULL,
        revisado_por_usuario_id INT(11) NULL DEFAULT NULL
    ) ENGINE=InnoDB");
    $db->query("INSERT INTO op_rh_v2_evaluaciones_administrativas(estado_revision_humana,revisado_por_usuario_id) VALUES('PENDING_REVIEW',NULL)");
    $firstPostcheck = $runRepair($db, $repair);
    $secondPostcheck = $runRepair($db, $repair);
    $columnRows = $db->query("SELECT column_name,column_type,is_nullable,column_default FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='op_rh_v2_evaluaciones_administrativas'")->fetch_all(MYSQLI_ASSOC);
    $columns = array_column($columnRows, 'column_name');
    $actor = array_values(array_filter($columnRows, static fn(array $r): bool => $r['column_name'] === 'revisado_por_usuario_id'))[0] ?? null;
    $index = $db->query("SELECT non_unique,column_name,seq_in_index FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='op_rh_v2_evaluaciones_administrativas' AND index_name='uk_v2_eval_human_falta_idempotency'")->fetch_all(MYSQLI_ASSOC);
    $historical = $db->query('SELECT id,estado_revision_humana,revisado_por_usuario_id,revisado_por_puesto_id,motivo_revision_humana,idempotency_key_hash FROM op_rh_v2_evaluaciones_administrativas ORDER BY id')->fetch_all(MYSQLI_ASSOC);
    $expectedColumns = ['revisado_por_usuario_id','revisado_por_puesto_id','motivo_revision_humana','idempotency_key_hash'];
    $assert(count(array_diff($expectedColumns, $columns)) === 0,
        'B01 repair adds each missing attribution field and the unique idempotency key');
    $assert($actor !== null && $actor['column_type'] === 'int(11)' && $actor['is_nullable'] === 'YES'
        && (string) $actor['column_default'] === 'NULL', 'existing revisado_por_usuario_id definition is preserved');
    $assert(count($index) === 1 && (int) $index[0]['non_unique'] === 0 && $index[0]['column_name'] === 'idempotency_key_hash'
        && (int) $index[0]['seq_in_index'] === 1, 'B01 unique index is exactly actor-decision idempotency hash');
    $assert(count($historical) === 1 && $historical[0]['revisado_por_usuario_id'] === null
        && $historical[0]['revisado_por_puesto_id'] === null && $historical[0]['motivo_revision_humana'] === null
        && $historical[0]['idempotency_key_hash'] === null, 'historical decisions remain unattributed NULL without backfill');
    $assert(count(array_filter($firstPostcheck, static fn(string $status): bool => $status === 'READY')) === 5
        && count(array_filter($secondPostcheck, static fn(string $status): bool => $status === 'READY')) === 5,
        'repair postcheck reports all five requirements READY and replay is idempotent');

    $db->query('DROP TABLE op_rh_v2_evaluaciones_administrativas');
    $db->query("CREATE TABLE op_rh_v2_evaluaciones_administrativas (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        estado_revision_humana VARCHAR(32) NULL,
        revisado_por_usuario_id INT(11) NULL DEFAULT NULL,
        revisado_por_puesto_id INT NULL DEFAULT NULL,
        idempotency_key_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL
    ) ENGINE=InnoDB");
    $db->query("INSERT INTO op_rh_v2_evaluaciones_administrativas(estado_revision_humana,revisado_por_usuario_id,revisado_por_puesto_id,idempotency_key_hash) VALUES('PENDING_REVIEW',NULL,NULL,NULL),('PENDING_REVIEW',NULL,NULL,NULL)");
    $partialPostcheck = $runRepair($db, $repair);
    $partialRows = $db->query('SELECT id,revisado_por_usuario_id,revisado_por_puesto_id,motivo_revision_humana,idempotency_key_hash FROM op_rh_v2_evaluaciones_administrativas ORDER BY id')->fetch_all(MYSQLI_ASSOC);
    $assert(count($partialRows) === 2 && $partialRows[0]['idempotency_key_hash'] === null && $partialRows[1]['idempotency_key_hash'] === null
        && $partialRows[0]['motivo_revision_humana'] === null && $partialRows[1]['motivo_revision_humana'] === null
        && count(array_filter($partialPostcheck, static fn(string $status): bool => $status === 'READY')) === 5,
        'partially repaired schema preserves existing nullable fields and historical NULL rows');
    $hash = str_repeat('a', 64);
    $stmt = $db->prepare("INSERT INTO op_rh_v2_evaluaciones_administrativas(estado_revision_humana,idempotency_key_hash) VALUES('REVIEWED_APPROVED',?)");
    $stmt->bind_param('s', $hash); $stmt->execute(); $stmt->close();
    $duplicateRejected = false;
    try { $stmt = $db->prepare("INSERT INTO op_rh_v2_evaluaciones_administrativas(estado_revision_humana,idempotency_key_hash) VALUES('REVIEWED_APPROVED',?)"); $stmt->bind_param('s', $hash); $stmt->execute(); }
    catch (mysqli_sql_exception $exception) { $duplicateRejected = $exception->getCode() === 1062; }
    finally { if (isset($stmt) && $stmt instanceof mysqli_stmt) $stmt->close(); }
    $assert($duplicateRejected, 'B01 unique index rejects duplicate non-NULL idempotency hashes');
} finally {
    $db->select_db((string) $identity['schema']);
    $db->query("DROP DATABASE `{$scratch}`");
}

echo 'B01_PARTIAL_REPAIR_DB=' . json_encode(['identity' => $identity, 'version' => $version, 'scratch_schema_removed' => true], JSON_UNESCAPED_SLASHES) . PHP_EOL;
echo 'B01_PARTIAL_REPAIR_ASSERTIONS=' . ($passes + count($fails)) . PHP_EOL;
echo 'B01_PARTIAL_REPAIR_FAILURES=' . json_encode($fails, JSON_UNESCAPED_SLASHES) . PHP_EOL;
$db->close();
if ($fails !== []) exit(1);
