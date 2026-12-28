<?php

declare(strict_types=1);

use App\Core\Auth;
use App\Core\Database;
use App\Services\ChecadorRemoteAttendanceService;
use App\Services\WorkerWorkplaceAssignmentResolver;
use App\Services\WorkerWorkplaceAssignmentVersionService;
use Illuminate\Database\Capsule\Manager as Capsule;

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../scripts/migrate_worker_workplace_assignment_versions.php';

foreach (['DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD'] as $key) {
    $value = getenv($key);
    if (!is_string($value) || $value === '') {
        fwrite(STDERR, "REFUSED: missing isolated DB setting {$key}.\n");
        exit(2);
    }
    $_ENV[$key] = $value;
}
if ($_ENV['DB_DATABASE'] !== 'remote_simplify04_test'
    || !in_array($_ENV['DB_HOST'], ['127.0.0.1', 'localhost'], true)) {
    fwrite(STDERR, "REFUSED: only the loopback disposable database is allowed.\n");
    exit(2);
}

Database::initialize();
$connection = Capsule::connection('default');
$database = $connection->selectOne('SELECT DATABASE() AS name, @@hostname AS host, VERSION() AS version');
if ((string) ($database->name ?? '') !== 'remote_simplify04_test'
    || (string) ($database->host ?? '') !== 'remote-s04-test'
    || !str_contains((string) ($database->version ?? ''), 'MariaDB')) {
    fwrite(STDERR, "REFUSED: database identity did not match the disposable MariaDB target.\n");
    exit(2);
}

$assert = static function (bool $condition, string $label): void {
    echo ($condition ? 'PASS ' : 'FAIL ') . $label . "\n";
    if (!$condition) $GLOBALS['remote04_failed']++;
    else $GLOBALS['remote04_passed']++;
};
$GLOBALS['remote04_passed'] = 0;
$GLOBALS['remote04_failed'] = 0;

$_SESSION = ['usuario' => ['id' => 1, 'nombre' => 'Operador fixture']];
Auth::forget();
$deniedWorkplace = 0;
$utcClock = static function () use ($connection): DateTimeImmutable {
    $row = $connection->selectOne('SELECT UTC_TIMESTAMP(6) AS now_utc');
    return new DateTimeImmutable((string) $row->now_utc, new DateTimeZone('UTC'));
};
$serviceFactory = static function () use (&$deniedWorkplace, $utcClock): ChecadorRemoteAttendanceService {
    return new ChecadorRemoteAttendanceService(
        static fn(int $actorId, int $workplaceId): array => ['allowed' => $actorId === 1 && $workplaceId > 0, 'validity_supported' => true],
        static fn(int $workplaceId): array => ['allowed' => $workplaceId > 0 && $workplaceId !== $deniedWorkplace,
            'workplaces' => $workplaceId > 0 ? [['id' => $workplaceId, 'nombre' => 'fixture']] : []],
        null,
        static fn(int $workplaceId, ?string $date = null): string => 'America/Mexico_City',
        $utcClock
    );
};

if (($argv[1] ?? '') === '--confirm-worker') {
    $workerId = (int) ($argv[2] ?? 0);
    $result = $serviceFactory()->confirmWorkplaceAssignment(1, $workerId);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    exit(!empty($result['ok']) ? 0 : 1);
}

if (!Capsule::schema()->hasTable('op_rh_personal_localidad_version')) {
    WorkerWorkplaceAssignmentVersionsMigration::up();
}
$counts = Capsule::table('op_rh_personal_localidad_version')->count();
if ($counts !== 0) {
    fwrite(STDERR, "REFUSED: isolated canonical assignment table must start empty.\n");
    exit(2);
}

$clock = $utcClock();
$writer = new WorkerWorkplaceAssignmentVersionService();
$resolver = new WorkerWorkplaceAssignmentResolver();
$markingsBefore = Capsule::table('op_rh_personal_asistencia')->orderBy('id')->get()
    ->map(static fn(object $row): array => (array) $row)->all();

// A physical station ID (10) maps by numlista 6 to a different canonical locality ID (500).
$first = $serviceFactory()->confirmWorkplaceAssignment(1, 201);
$afterFirstClock = $utcClock();
$afterFirstIso = $afterFirstClock->format('Y-m-d\\TH:i:s.u\\Z');
$readAfterFirst = $resolver->resolveAssignments(201, $afterFirstIso, $afterFirstIso);
$storedFirst = Capsule::table('op_rh_personal_localidad_version')->where('worker_id', 201)->first();
$assert(!empty($first['ok']) && !empty($first['bridged']) && (int) ($first['workplace_id'] ?? 0) === 500
    && (int) ($storedFirst->workplace_id ?? 0) === 500 && (int) ($storedFirst->recorded_by ?? 0) === 1
    && (string) ($storedFirst->reason ?? '') === 'Habilitación de asistencia remota'
    && ($readAfterFirst['status'] ?? '') === 'RESOLVED_SINGLE',
    'bridge uses active RH station numlista mapping, records an effective-now canonical version and audits the actual actor/reason');

$retry = $serviceFactory()->confirmWorkplaceAssignment(1, 201);
$assert(!empty($retry['ok']) && !empty($retry['reused']) && empty($retry['bridged'])
    && (int) ($retry['assignment_id'] ?? 0) === (int) ($first['assignment_id'] ?? 0)
    && Capsule::table('op_rh_personal_localidad_version')->where('worker_id', 201)->count() === 1,
    'repeating bridge reuses the matching canonical history without creating a duplicate');

$priorFrom = $clock->modify('-2 days')->format('Y-m-d\\TH:i:s.u\\Z');
$writer->appendVersion(202, 500, $priorFrom, null, 1, 'Historia canónica fixture');
$beforeReuseCount = Capsule::table('op_rh_personal_localidad_version')->where('worker_id', 202)->count();
$reuse = $serviceFactory()->confirmWorkplaceAssignment(1, 202);
$assert(!empty($reuse['ok']) && !empty($reuse['reused']) && empty($reuse['bridged'])
    && Capsule::table('op_rh_personal_localidad_version')->where('worker_id', 202)->count() === $beforeReuseCount,
    'matching current canonical assignment is reused without inserting another version');

$writer->appendVersion(203, 501, $priorFrom, null, 1, 'Historia diferente fixture');
$mismatch = $serviceFactory()->confirmWorkplaceAssignment(1, 203);
$assert(empty($mismatch['ok']) && ($mismatch['code'] ?? '') === 'rh_workplace_history_conflict'
    && Capsule::table('op_rh_personal_localidad_version')->where('worker_id', 203)->count() === 1,
    'RH and existing canonical locality mismatch blocks without changing history');

$futureFrom = $clock->modify('+1 day')->format('Y-m-d\\TH:i:s.u\\Z');
$writer->appendVersion(204, 500, $futureFrom, null, 1, 'Asignación futura fixture');
$future = $serviceFactory()->confirmWorkplaceAssignment(1, 204);
$assert(empty($future['ok']) && ($future['code'] ?? '') === 'rh_workplace_history_review'
    && Capsule::table('op_rh_personal_localidad_version')->where('worker_id', 204)->count() === 1,
    'future unsuperseded canonical history blocks a new bridge');

$inactiveStation = $serviceFactory()->confirmWorkplaceAssignment(1, 205);
$duplicateStation = $serviceFactory()->confirmWorkplaceAssignment(1, 206);
$duplicateLocality = $serviceFactory()->confirmWorkplaceAssignment(1, 207);
$assert(empty($inactiveStation['ok']) && ($inactiveStation['code'] ?? '') === 'rh_workplace_review'
    && empty($duplicateStation['ok']) && ($duplicateStation['code'] ?? '') === 'rh_workplace_review'
    && empty($duplicateLocality['ok']) && ($duplicateLocality['code'] ?? '') === 'rh_workplace_review'
    && Capsule::table('op_rh_personal_localidad_version')->whereIn('worker_id', [205, 206, 207])->count() === 0,
    'inactive station and non-unique physical/locality mappings fail closed without writes');

$deniedWorkplace = 500;
$outOfScope = $serviceFactory()->confirmWorkplaceAssignment(1, 208);
$deniedWorkplace = 0;
$self = $serviceFactory()->confirmWorkplaceAssignment(1, 209);
$inactiveWorker = $serviceFactory()->confirmWorkplaceAssignment(1, 212);
$assert(empty($outOfScope['ok']) && ($outOfScope['code'] ?? '') === 'permission_denied'
    && empty($self['ok']) && ($self['code'] ?? '') === 'self_assignment_denied'
    && empty($inactiveWorker['ok']) && ($inactiveWorker['code'] ?? '') === 'worker_unavailable'
    && Capsule::table('op_rh_personal_localidad_version')->whereIn('worker_id', [208, 209, 212])->count() === 0,
    'locality scope, self-assignment and employee-active guards reject without writes');

$childEnv = array_merge(getenv() ?: [], $_ENV);
$children = [];
for ($index = 0; $index < 2; $index++) {
    $pipes = [];
    $process = proc_open([PHP_BINARY, __FILE__, '--confirm-worker', '210'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__), $childEnv);
    if (!is_resource($process)) throw new RuntimeException('Could not start isolated bridge concurrency worker.');
    fclose($pipes[0]);
    $children[] = ['process' => $process, 'pipes' => $pipes];
}
$childResults = [];
foreach ($children as $child) {
    $stdout = stream_get_contents($child['pipes'][1]);
    $stderr = stream_get_contents($child['pipes'][2]);
    fclose($child['pipes'][1]);
    fclose($child['pipes'][2]);
    $exit = proc_close($child['process']);
    $parsed = json_decode(trim((string) $stdout), true);
    if ($exit !== 0 && trim((string) $stderr) !== '') fwrite(STDERR, "CONCURRENCY_CHILD_ERROR\n");
    $childResults[] = is_array($parsed) ? $parsed : [];
}
$bridgeResults = array_values(array_filter($childResults, static fn(array $result): bool => !empty($result['ok']) && !empty($result['bridged'])));
$reuseResults = array_values(array_filter($childResults, static fn(array $result): bool => !empty($result['ok']) && !empty($result['reused'])));
$assert(count($bridgeResults) === 1 && count($reuseResults) === 1
    && Capsule::table('op_rh_personal_localidad_version')->where('worker_id', 210)->count() === 1,
    'concurrent bridge requests serialize to one canonical write and one idempotent reuse');

$rawWrites = (int) Capsule::table('op_rh_personal_localidad_version')->whereIn('worker_id', [201, 202, 203, 204, 205, 206, 207, 208, 209, 210, 212])->count();
$assert($rawWrites === 5, 'all successful fixture changes are isolated to the three explicit bridge cases and two setup histories');
$markingsAfter = Capsule::table('op_rh_personal_asistencia')->orderBy('id')->get()
    ->map(static fn(object $row): array => (array) $row)->all();
$assert(json_encode($markingsAfter, JSON_THROW_ON_ERROR) === json_encode($markingsBefore, JSON_THROW_ON_ERROR),
    'historical attendance marking rows remain byte-for-byte equivalent throughout bridge writes and retries');

printf("SUMMARY %d PASS / %d FAIL\n", $GLOBALS['remote04_passed'], $GLOBALS['remote04_failed']);
exit($GLOBALS['remote04_failed'] === 0 ? 0 : 1);
