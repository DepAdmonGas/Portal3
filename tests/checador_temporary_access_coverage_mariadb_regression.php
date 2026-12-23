<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
$api = dirname(__DIR__, 2) . '/portal-api-v.1.0.1';
require_once $api . '/tests/test_mariadb_isolation_guard.php';
$socket = TestMariaDbIsolationGuard::requireExplicitAuthorization();
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$verify = new mysqli('localhost', 'root', '', TestMariaDbIsolationGuard::SCHEMA, 0, $socket);
TestMariaDbIsolationGuard::assertConnection($verify, $socket);

$capsule = new Illuminate\Database\Capsule\Manager();
$capsule->addConnection(['driver' => 'mysql', 'unix_socket' => $socket, 'database' => TestMariaDbIsolationGuard::SCHEMA,
    'username' => 'root', 'password' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '']);
$capsule->setAsGlobal();
$capsule->bootEloquent();
$db = $capsule->getConnection();
$method = new ReflectionMethod(App\Services\ChecadorTemporaryAccessSqlService::class, 'selectEffectiveCoverageRevision');
$db->beginTransaction();
try {
    $current = $method->invoke(null, $db, 990001, '2026-11-20');
    if (($current['status'] ?? '') !== 'authorized' || (int) ($current['coverage']['id_coverage_workplace'] ?? 0) !== 52) {
        throw new RuntimeException('real fixture coverage not selected');
    }
    echo "PASS persisted coverage selected from real MariaDB schema\n";
    $homeMethod = new ReflectionMethod(App\Services\ChecadorTemporaryAccessSqlService::class, 'resolveDirectHomeMembership');
    $home = $homeMethod->invoke(null, $db, 990001, '2026-11-20');
    if (($home['workplace_id'] ?? null) !== 51 || (int) ($home['membership_id'] ?? 0) < 1) {
        throw new RuntimeException('canonical home membership not resolved');
    }
    echo "PASS canonical home membership covers the whole local day\n";
    $scheduleMethod = new ReflectionMethod(App\Services\ChecadorTemporaryAccessSqlService::class, 'resolveDirectSchedule');
    $schedule = $scheduleMethod->invoke(null, $db, 990001, 52, '2026-11-20');
    if (($schedule['status'] ?? '') !== 'SCHEDULED' || (int) ($schedule['assignment_id'] ?? 0) < 1) {
        throw new RuntimeException('effective fixture schedule not resolved');
    }
    echo "PASS effective station schedule selected\n";
    $matchesMethod = new ReflectionMethod(App\Services\ChecadorTemporaryAccessSqlService::class, 'directCoverageMatches');
    if ($matchesMethod->invoke(null, $db, $current['coverage'], $home, 52, 42, 990001, '2026-11-20') !== true) {
        throw new RuntimeException('authorized coverage failed validation');
    }
    if ($matchesMethod->invoke(null, $db, $current['coverage'], $home, 51, 41, 990001, '2026-11-20') !== false) {
        throw new RuntimeException('wrong station accepted');
    }
    echo "PASS coverage and wrong-station checks\n";
    $after = $method->invoke(null, $db, 990001, '2026-11-21');
    if (($after['status'] ?? '') !== 'none') throw new RuntimeException('expired coverage selected');
    echo "PASS expired coverage excluded\n";
    $other = new mysqli('localhost', 'root', '', TestMariaDbIsolationGuard::SCHEMA, 0, $socket);
    TestMariaDbIsolationGuard::assertConnection($other, $socket);
    $other->query('SET SESSION innodb_lock_wait_timeout=1');
    $other->begin_transaction();
    $blocked = false;
    try {
        $other->query('SELECT id FROM op_rh_personal WHERE id=990001 FOR UPDATE');
    } catch (mysqli_sql_exception $e) {
        if ((int) $e->getCode() !== 1205) throw $e;
        $blocked = true;
    } finally {
        $other->rollback();
        $other->close();
    }
    if (!$blocked) throw new RuntimeException('worker lock not held during transaction');
    echo "PASS competing transaction cannot acquire worker lock\n";
} finally {
    $db->rollBack();
    $verify->close();
}
echo "RESULT: 6 PASS / 0 FAIL (isolated MariaDB; component checks)\n";
