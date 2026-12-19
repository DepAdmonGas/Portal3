<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use App\Services\ChecadorPayrollAttendanceProjection;

$journey = static fn(string $date, int $seconds = 28800): array => [
    'context' => ['fecha_local' => $date, 'id_personal' => 7, 'id_estacion' => 1],
    'pairing_current_status' => 'ready', 'p1_status' => 'EXACT_PAIR', 'p2_status' => 'CALCULATED',
    'calculation' => ['segundos_trabajados_totales' => $seconds],
];
$dates = array_map(static fn(string $date): array => ['date' => $date], [
    '2026-12-03', '2026-12-04', '2026-12-05',
]);
$result = ChecadorPayrollAttendanceProjection::summarize(
    $dates, [$journey('2026-12-03'), $journey('2026-12-04')]
);
if ($result['total_seconds'] !== null || $result['partial_seconds'] !== 57600
    || $result['days']['2026-12-05']['status'] !== 'unavailable') {
    throw new RuntimeException('partial payroll-period result was not preserved');
}

$complete = ChecadorPayrollAttendanceProjection::summarize(
    $dates, [$journey('2026-12-03'), $journey('2026-12-04')], ['2026-12-05']
);
if ($complete['total_seconds'] !== 57600 || $complete['partial_seconds'] !== null
    || $complete['days']['2026-12-05']['status'] !== 'rest') {
    throw new RuntimeException('confirmed rest was not included in persisted period aggregation');
}

try {
    ChecadorPayrollAttendanceProjection::summarize($dates, [$journey('2026-12-02')]);
    throw new RuntimeException('out-of-period journey accepted');
} catch (InvalidArgumentException $exception) {
    if ($exception->getMessage() !== 'journey_outside_period') throw $exception;
}

echo "CHECADOR_PAYROLL_ATTENDANCE_PROJECTION: 3 PASS\n";
