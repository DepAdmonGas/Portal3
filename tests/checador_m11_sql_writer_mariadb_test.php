<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Services\ChecadorAttendancePolicyStoreService;
use Illuminate\Database\Capsule\Manager as Capsule;

$apiGuard = (string) getenv('CHECADOR_API_TEST_GUARD');
if ($apiGuard === '' || !is_file($apiGuard)) throw new RuntimeException('API_ISOLATION_GUARD_UNAVAILABLE');
require_once $apiGuard;
$socket = TestMariaDbIsolationGuard::requireExplicitAuthorization();
// Match the application request bootstrap, but keep the CLI session file
// inside the disposable MariaDB fixture, never in the host session directory.
session_save_path(dirname($socket));
if (session_status() !== PHP_SESSION_ACTIVE) {
    \App\Core\Session::init();
}
$mysqli = new mysqli('localhost', (string) getenv('DB_USER'), (string) getenv('DB_PASS'), (string) getenv('DB_NAME'), (int) getenv('DB_PORT'), $socket);
$identity = TestMariaDbIsolationGuard::assertConnection($mysqli, $socket);
$version = (string) $mysqli->query('SELECT VERSION() version')->fetch_assoc()['version'];
if (!str_starts_with($version, '10.11.19-MariaDB-')) throw new RuntimeException('EXPECTED_MARIADB_10_11_19');
$schema = (string) $identity['schema'];
$writerUser = 'p08_m11_' . getmypid();
$writerPassword = bin2hex(random_bytes(24));
$mysqli->query("CREATE USER '{$writerUser}'@'localhost' IDENTIFIED BY '{$writerPassword}'");
foreach ([
    'SELECT ON op_rh_localidades',
    'SELECT ON op_rh_v2_localidades_zonas_horarias',
    'SELECT, INSERT ON op_rh_v2_attendance_policy_versions',
    'INSERT ON op_rh_v2_m11_configuration_audit',
] as $grant) {
    [$privileges, $table] = explode(' ON ', $grant, 2);
    $mysqli->query("GRANT {$privileges} ON `{$schema}`.`{$table}` TO '{$writerUser}'@'localhost'");
}
$writerGrants = $mysqli->query("SHOW GRANTS FOR '{$writerUser}'@'localhost'")->fetch_all(MYSQLI_NUM);
$writerGrantText = implode("\n", array_column($writerGrants, 0));
if (preg_match('/\b(?:UPDATE|DELETE|CREATE|ALTER|DROP)\b/i', $writerGrantText)) {
    throw new RuntimeException('M11_WRITER_GRANT_EXCEEDS_MINIMUM');
}

$manager = new Capsule();
$manager->addConnection([
    'driver' => 'mysql', 'host' => 'localhost', 'database' => (string) getenv('DB_NAME'),
    'username' => $writerUser, 'password' => $writerPassword,
    'unix_socket' => $socket, 'port' => (int) getenv('DB_PORT'),
    'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '',
], 'default');
$manager->setAsGlobal();
$manager->bootEloquent();

$passes = 0;
$fails = [];
$assert = static function (bool $condition, string $name) use (&$passes, &$fails): void {
    echo ($condition ? 'PASS ' : 'FAIL ') . $name . PHP_EOL;
    if ($condition) $passes++; else $fails[] = $name;
};
$rowsFor = static function (int $workplace): array {
    return Capsule::table('op_rh_v2_attendance_policy_versions')->where('workplace_id', $workplace)
        ->orderBy('policy_version')->get()->map(static fn(object $row): array => (array) $row)->all();
};
$gate = static function (string $key, string $value): void { putenv($key . '=' . $value); $_ENV[$key] = $value; };
$gate('APP_ENV', 'dev');
$gate('CHECADOR_ADVANCED_DEMO_ENABLED', '0');
$gate('CHECADOR_M11_API_WRITER_CUT_CONFIRMED', '0');
$gate('CHECADOR_M11_SQL_WRITER_ENABLED', '1');
$workplaceA = 1;
$workplaceB = 2;
$actorRow = $mysqli->query("SELECT id FROM tb_usuarios WHERE usuario='t11_policy_manager_a' LIMIT 1")->fetch_assoc();
if ($actorRow === null) throw new RuntimeException('SYNTHETIC_M11_ACTOR_NOT_FOUND');
$actorId = (int) $actorRow['id'];
$beforeA = $rowsFor($workplaceA);
$beforeB = $rowsFor($workplaceB);
$beforeAudit = (int) $mysqli->query('SELECT COUNT(*) n FROM op_rh_v2_m11_configuration_audit')->fetch_assoc()['n'];
$today = new DateTimeImmutable('today', new DateTimeZone('UTC'));
$latestDate = new DateTimeImmutable((string) end($beforeA)['effective_from_local_date'], new DateTimeZone('UTC'));
$effectiveDate = max($today->modify('+3 days')->format('Y-m-d'), $latestDate->modify('+1 day')->format('Y-m-d'));
$tolerance = 13;
$deadline = 6;
$threshold = 66;
$key = 'p08-m11-sql-' . bin2hex(random_bytes(12));
$service = new ChecadorAttendancePolicyStoreService();
$closed = $service->createVersion($actorId, $workplaceA, $effectiveDate, $tolerance, $deadline, $threshold, null, null, $key);
$assert(!($closed['ok'] ?? false) && ($closed['error'] ?? '') === 'm11_writer_cut_not_enabled'
    && count($rowsFor($workplaceA)) === count($beforeA), 'Portal3 SQL M11 writer stays closed until the API cut is explicitly confirmed');

$gate('CHECADOR_M11_API_WRITER_CUT_CONFIRMED', '1');
$gate('CHECADOR_M11_SQL_WRITER_ENABLED', '1');
$assert(ChecadorAttendancePolicyStoreService::writesEnabled(), 'Portal3 SQL writer opens only after both coordinated flags');
$created = $service->createVersion($actorId, $workplaceA, $effectiveDate, $tolerance, $deadline, $threshold, null, null, $key);
echo 'PORTAL3_M11_SQL_CREATE_RESULT=' . json_encode($created, JSON_UNESCAPED_SLASHES) . PHP_EOL;
$afterA = $rowsFor($workplaceA);
$afterB = $rowsFor($workplaceB);
$new = end($afterA);
$assert(($created['ok'] ?? false) && ($created['created'] ?? false) === true, 'canonical Portal3 M11 SQL service creates a prospective version');
$assert(count($afterA) === count($beforeA) + 1 && count($afterB) === count($beforeB), 'only the selected station receives an appended policy version');
$assert((int) ($new['actor_portal_user_id'] ?? 0) === $actorId
    && (string) ($new['source'] ?? '') === 'PORTAL3_ADMIN'
    && (string) ($new['effective_from_local_date'] ?? '') === $effectiveDate
    && (int) ($new['retardo_tolerance_minutes'] ?? -1) === $tolerance
    && (int) ($new['incidence_deadline_days'] ?? -1) === $deadline
    && (int) ($new['possible_absence_threshold_minutes'] ?? -1) === $threshold,
    'SQL readback confirms authenticated actor, effective date, versioned M11 values, and source');
$assert((int) ($new['early_entry_allowed_minutes'] ?? -1) === (int) end($beforeA)['early_entry_allowed_minutes']
    && (int) ($new['duplicate_punch_window_minutes'] ?? -1) === (int) end($beforeA)['duplicate_punch_window_minutes']
    && (int) ($new['exit_priority_window_minutes'] ?? -1) === (int) end($beforeA)['exit_priority_window_minutes'],
    'SQL M11 writer carries the same-station J1 V1.1 parameters forward');
$auditAfterCreate = (int) $mysqli->query('SELECT COUNT(*) n FROM op_rh_v2_m11_configuration_audit')->fetch_assoc()['n'];
$assert($auditAfterCreate === $beforeAudit + 1,
    'one M11 audit row is committed with the new version');
$replay = $service->createVersion($actorId, $workplaceA, $effectiveDate, $tolerance, $deadline, $threshold, null, null, $key);
$assert(($replay['ok'] ?? false) && ($replay['created'] ?? true) === false
    && count($rowsFor($workplaceA)) === count($beforeA) + 1
    && (int) $mysqli->query('SELECT COUNT(*) n FROM op_rh_v2_m11_configuration_audit')->fetch_assoc()['n'] === $beforeAudit + 1,
    'identical key/payload is idempotent without another version or audit row');
$conflict = $service->createVersion($actorId, $workplaceA, $effectiveDate, 14, $deadline, $threshold, null, null, $key);
$assert(!($conflict['ok'] ?? true) && ($conflict['error'] ?? '') === 'idempotency_conflict',
    'same key with a changed payload is rejected');
$assert($beforeA === array_slice($afterA, 0, count($beforeA)) && $beforeB === $afterB,
    'historical policy versions and the other station remain byte-equivalent in SQL readback');
$assert($writerGrantText !== '' && !preg_match('/\b(?:UPDATE|DELETE|CREATE|ALTER|DROP)\b/i', $writerGrantText),
    'Portal3 M11 SQL writer account has only locality/timezone reads, policy SELECT/INSERT, and audit INSERT');
$mysqli->query("DROP USER '{$writerUser}'@'localhost'");
$mysqli->close();
echo 'PORTAL3_M11_SQL_WRITER_DB=' . json_encode(['identity' => $identity, 'version' => $version], JSON_UNESCAPED_SLASHES) . PHP_EOL;
echo 'PORTAL3_M11_SQL_WRITER_ASSERTIONS=' . ($passes + count($fails)) . PHP_EOL;
echo 'PORTAL3_M11_SQL_WRITER_FAILURES=' . json_encode($fails, JSON_UNESCAPED_SLASHES) . PHP_EOL;
if ($fails !== []) exit(1);
