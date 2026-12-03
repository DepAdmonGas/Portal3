<?php
declare(strict_types=1);
require __DIR__ . '/../vendor/autoload.php';

use App\Services\ChecadorWeeklyAttendanceProjection;

$make = static fn(string $date, int $seconds = 28800): array => [
    'context' => ['fecha_local' => $date, 'id_personal' => 7, 'id_estacion' => 1], 'pairing_current_status' => 'ready',
    'p1_status' => 'EXACT_PAIR', 'p2_status' => 'CALCULATED',
    'calculation' => ['segundos_trabajados_totales' => $seconds],
];
$days = [];
for ($i = 0; $i < 7; $i++) $days[] = $make((new DateTimeImmutable('2026-11-30'))->modify("+$i days")->format('Y-m-d'));
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
    echo "PASS $message\n";
};
$assert(ChecadorWeeklyAttendanceProjection::summarize('2026-11-30', $days)['total_seconds'] === 201600, 'seven persisted definitive results sum once');
$partial = $days; $partial[3]['p1_status'] = 'PENDING_SYNC_COMPLETION';
$result = ChecadorWeeklyAttendanceProjection::summarize('2026-11-30', $partial);
$assert($result['total_seconds'] === null && $result['days']['2026-12-03']['seconds'] === null, 'provisional pairing prevents definitive weekly total');
$missing = $days; array_pop($missing);
$assert(ChecadorWeeklyAttendanceProjection::summarize('2026-11-30', $missing)['total_seconds'] === null, 'missing date never becomes zero or a definitive total');
$rest = ChecadorWeeklyAttendanceProjection::summarize('2026-11-30', $missing, ['2026-12-06']);
$assert($rest['total_seconds'] === 172800 && $rest['days']['2026-12-06']['status'] === 'rest', 'confirmed persisted rest contributes zero to a complete week');
$recordedRest = $days;
$recordedRest[6]['p2_status'] = 'DAY_OFF_RECORDED';
$recordedRest[6]['calculation']['segundos_trabajados_totales'] = 0;
$assert(ChecadorWeeklyAttendanceProjection::summarize('2026-11-30', $recordedRest)['total_seconds'] === 172800, 'persisted rest calculation with zero seconds is included');
$recordedRest[6]['calculation']['segundos_trabajados_totales'] = null;
$unknownRest = ChecadorWeeklyAttendanceProjection::summarize('2026-11-30', $recordedRest);
$assert($unknownRest['days']['2026-12-06']['status'] === 'day_off_recorded' && $unknownRest['total_seconds'] === null && $unknownRest['partial_seconds'] === 172800, 'persisted rest with unknown worked time is distinct from a missing result and total remains partial');
$duplicates = $days; $duplicates[] = $days[0];
$result = ChecadorWeeklyAttendanceProjection::summarize('2026-11-30', $duplicates);
$assert($result['total_seconds'] === null && $result['days']['2026-11-30']['status'] === 'ambiguous', 'duplicate journeys are not double counted');
$negative = $days; $negative[0]['calculation']['segundos_trabajados_totales'] = -1;
$assert(ChecadorWeeklyAttendanceProjection::summarize('2026-11-30', $negative)['total_seconds'] === null, 'invalid duration is not counted');
$coverage = ['status'=>'authorized','worker_id'=>7,'effective_workplace_id'=>1,'assignment_id'=>20];
$assert(\App\Services\ChecadorJourneySqlReadService::coverageConfirmsJourney($coverage, 7, 1, 20)
    && !\App\Services\ChecadorJourneySqlReadService::coverageConfirmsJourney($coverage, 7, 2, 20)
    && !\App\Services\ChecadorJourneySqlReadService::coverageConfirmsJourney($coverage, 8, 1, 20)
    && !\App\Services\ChecadorJourneySqlReadService::coverageConfirmsJourney($coverage, 7, 1, 21)
    && !\App\Services\ChecadorJourneySqlReadService::coverageConfirmsJourney(array_replace($coverage,['status'=>'conflict']), 7, 1, 20), 'coverage requires authorized worker, station and exact source assignment');
$journey = ['id'=>9, 'calculation'=>['id'=>42, 'segments'=>[['delta_llegada_segundos'=>600, 'delta_salida_segundos'=>-900]]]];
$assert(\App\Services\ChecadorAttendanceProjection::factualScheduleDifferences($journey) === ['Llegada +10 min', 'Salida −15 min'], 'persisted signed differences are presented without classifying attendance');
$evaluations = [['journey_id'=>9,'calculation_id'=>41,'revision'=>1,'status'=>'FALTA'], ['journey_id'=>9,'calculation_id'=>42,'revision'=>2,'status'=>'REVIEW_REQUIRED']];
$current = \App\Services\ChecadorAttendanceProjection::currentAdministrativeEvaluation($evaluations, $journey);
$assert(($current['status'] ?? '') === 'REVIEW_REQUIRED', 'current evaluation is tied to the selected calculation');
$evaluations[1]['calculation_id'] = 43;
$assert(\App\Services\ChecadorAttendanceProjection::currentAdministrativeEvaluation($evaluations, $journey) === null, 'stale evaluation is not presented as current');
$foreign = $days; $foreign[1]['context']['id_estacion'] = 2;
try { ChecadorWeeklyAttendanceProjection::summarize('2026-11-30', $foreign); throw new RuntimeException('mixed station accepted'); }
catch (InvalidArgumentException $e) { $assert($e->getMessage() === 'mixed_journey_identity', 'mixed station results are rejected'); }
echo "RESULT: 13 PASS / 0 FAIL\n";
