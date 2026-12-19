<?php

declare(strict_types=1);

putenv('APP_ENV=test');
$_ENV['APP_ENV'] = 'test';

require_once dirname(__DIR__) . '/vendor/autoload.php';

use App\Models\Usuario;
use App\Services\ChecadorM01IncidenceReadService;
use App\Services\WorkerWorkplaceAssignmentResolver;

$passes = 0;
$fails = 0;
$assert = static function (bool $cond, string $label) use (&$passes, &$fails): void {
    if ($cond) {
        echo "PASS {$label}\n";
        $passes++;
    } else {
        echo "FAIL {$label}\n";
        $fails++;
    }
};

$actor = new Usuario();
$actor->id = 33;

// 1. Multi-day incidence in readForWorkersInRange overlaps all covered days cleanly
$multiDayUuid = '11111111-2222-5333-8444-555555555555';
$rangeCalls = 0;
$reader = new ChecadorM01IncidenceReadService(
    static function (Usuario $u, int $loc, array $filters, int $page, int $perPage) use (&$rangeCalls, $multiDayUuid): array {
        $rangeCalls++;
        return [
            'ok' => true,
            'data' => [
                'items' => [[
                    'uuid_incidencia' => $multiDayUuid,
                    'worker_id' => 142,
                    'workplace_id' => $loc,
                    'category' => 'VACATION',
                    'start_date' => '2026-12-11',
                    'end_date' => '2026-12-13',
                    'current_status' => 'ACTIVE',
                    'current_revision' => 1,
                ]],
                'pagination' => ['page' => 1, 'per_page' => 100, 'total_records' => 1, 'total_pages' => 1],
            ],
        ];
    },
    static fn(Usuario $u, int $loc): bool => $loc === 1
);

$rangeRes = $reader->readForWorkersInRange($actor, 1, '2026-12-10', '2026-12-16', [142, 101], [1]);
$assert(($rangeRes['ok'] ?? false) === true && $rangeCalls === 1, 'readForWorkersInRange queries once for <=25 workers across full range');
$w142Items = $rangeRes['data']['by_worker'][142]['items'] ?? [];
$w101Items = $rangeRes['data']['by_worker'][101]['items'] ?? [];
$assert(count($w142Items) === 1 && count($w101Items) === 0, 'multi-day incidence is assigned only to its worker');

$coveredDays = [];
foreach (['2026-12-10', '2026-12-11', '2026-12-12', '2026-12-13', '2026-12-14'] as $d) {
    $matches = array_filter($w142Items, static fn(array $it): bool =>
        ($it['date_range']['start_date'] ?? '') <= $d && ($it['date_range']['end_date'] ?? '') >= $d
    );
    if ($matches !== []) $coveredDays[] = $d;
}
$assert($coveredDays === ['2026-12-11', '2026-12-12', '2026-12-13'], 'multi-day incidence maps to exact inclusive days');

// 2. Fail-closed on partial chunk error
$chunkCount = 0;
$failingReader = new ChecadorM01IncidenceReadService(
    static function () use (&$chunkCount): array {
        $chunkCount++;
        if ($chunkCount === 2) {
            return ['ok' => false, 'error' => 'sql_unavailable'];
        }
        return ['ok' => true, 'data' => ['items' => [], 'pagination' => ['page' => 1, 'per_page' => 100, 'total_records' => 0, 'total_pages' => 0]]];
    },
    static fn(): bool => true
);
$manyIds = range(1, 30); // forces 2 chunks (25 + 5)
$failRes = $failingReader->readForWorkersInRange($actor, 1, '2026-12-10', '2026-12-16', $manyIds, [1]);
$assert(($failRes['ok'] ?? true) === false && ($failRes['error']['kind'] ?? '') === 'read_unavailable',
    'partial chunk error fails closed across range read');

// 3. Station scope isolation (Encargado out-of-scope station denied before reader)
$outOfScope = $reader->readForWorkersInRange($actor, 2, '2026-12-10', '2026-12-16', [142], [1]);
$assert(($outOfScope['ok'] ?? true) === false && ($outOfScope['error']['kind'] ?? '') === 'not_authorized',
    'out-of-scope locality is rejected fail-closed in range read');

// 4. WorkerWorkplaceAssignmentResolver mid-period change via evaluateWorkerRows matches per-instant evaluation
$resolver = new WorkerWorkplaceAssignmentResolver();
$evalRef = new ReflectionMethod($resolver, 'evaluateWorkerRows');
$evalRef->setAccessible(true);
$rows = [
    (object) [
        'id' => 10, 'worker_id' => 500, 'workplace_id' => 1,
        'valid_from_utc' => '2026-01-01 00:00:00', 'valid_to_utc' => '2026-12-13 06:00:00',
        'recorded_at_utc' => '2026-01-01 00:00:00', 'recorded_by' => 1, 'reason' => 'Inicial', 'supersedes_id' => null,
    ],
    (object) [
        'id' => 11, 'worker_id' => 500, 'workplace_id' => 2,
        'valid_from_utc' => '2026-12-13 06:00:00', 'valid_to_utc' => null,
        'recorded_at_utc' => '2026-12-12 18:00:00', 'recorded_by' => 1, 'reason' => 'Cambio', 'supersedes_id' => null,
    ],
];
$midPeriod = $evalRef->invoke($resolver, 500, $rows, ['2026-12-10 18:00:00.000000', '2026-12-14 18:00:00.000000'], '2026-12-16 12:00:00.000000');
$assert(($midPeriod[0]['status'] ?? '') === 'RESOLVED_SINGLE' && (int) ($midPeriod[0]['assignments'][0]['workplace_id'] ?? 0) === 1
    && ($midPeriod[1]['status'] ?? '') === 'RESOLVED_SINGLE' && (int) ($midPeriod[1]['assignments'][0]['workplace_id'] ?? 0) === 2,
    'WorkerWorkplaceAssignmentResolver batch evaluation preserves mid-period workplace transitions');

printf("PERF02_EQUIVALENCE: %d PASS / %d FAIL\n", $passes, $fails);
exit($fails === 0 ? 0 : 1);
