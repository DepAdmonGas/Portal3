<?php
declare(strict_types=1);
require __DIR__ . '/../vendor/autoload.php';

use App\Services\ChecadorAttendanceResultPresentation as Presentation;

$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
    echo "PASS $message\n";
};
$base = [
    'status' => 'evaluated', 'automatic_lateness' => null, 'authorized_lateness' => false,
    'confirmed_seconds' => null, 'has_marks' => false, 'is_rest' => false, 'is_future' => false,
    'is_unscheduled' => false, 'schedule_unavailable' => false, 'has_incident' => false,
    'has_daily' => true, 'show_future_schedule_only' => false, 'missing_slot_label' => '',
];
$classify = static fn(array $override = []): ?array => Presentation::classify(array_replace($base, $override));

$retardo = $classify(['automatic_lateness' => ['status' => 'RETARDO'], 'confirmed_seconds' => 21181, 'has_marks' => true]);
$assert($retardo['label'] === 'Retardo' && str_contains($retardo['class'], 'bg-danger-subtle')
    && $retardo['journey_status'] === 'Confirmada' && $retardo['hours_confirmed'], 'confirmed technical lateness uses the shared table badge');

$authorized = $classify(['authorized_lateness' => true, 'confirmed_seconds' => 23191, 'has_marks' => true]);
$assert($authorized['label'] === 'Retardo autorizado' && str_contains($authorized['class'], 'bg-success-subtle')
    && $authorized['journey_status'] === 'Confirmada' && $authorized['hours_confirmed'], 'effective authorization takes precedence without recalculating hours');

$authorizedProvisional = $classify(['authorized_lateness' => true, 'automatic_lateness' => ['status' => 'PROVISIONAL'], 'has_marks' => true]);
$assert($authorizedProvisional['label'] === 'Retardo autorizado' && $authorizedProvisional['journey_status'] === 'Provisional'
    && !$authorizedProvisional['hours_confirmed'], 'authorization does not upgrade a provisional journey');

$possible = $classify(['status' => 'incomplete', 'automatic_lateness' => ['status' => 'PROVISIONAL', 'provisional_indicator' => 'POSIBLE_RETARDO'], 'has_marks' => true]);
$assert($possible['label'] === 'Posible retardo' && $possible['journey_status'] === 'Provisional' && !$possible['hours_confirmed'], 'possible lateness remains provisional');

$normal = $classify(['confirmed_seconds' => 33646]);
$assert($normal['label'] === 'Confirmado' && $normal['journey_status'] === 'Confirmada' && $normal['hours_confirmed'], 'confirmed attendance does not claim punctuality');

$missingExit = $classify(['status' => 'incomplete', 'has_marks' => true, 'missing_slot_label' => 'Salida no confirmada']);
$assert($missingExit['label'] === 'Salida no confirmada' && $missingExit['journey_status'] === 'Provisional' && !$missingExit['hours_confirmed'], 'incomplete entry keeps worked time pending');

$rest = $classify(['status' => 'no_observed_event', 'is_rest' => true]);
$assert($rest['label'] === 'Descanso' && $rest['rest_day'] && $rest['journey_status'] === '' && !$rest['hours_confirmed'], 'rest without punches does not invent hours or a provisional state');

$restWithMarks = $classify(['status' => 'incomplete', 'is_rest' => true, 'has_marks' => true]);
$assert($restWithMarks['rest_day'] === false, 'rest day with real punches preserves the normal result path');

$noMark = $classify(['status' => 'no_observed_event']);
$assert($noMark['label'] === 'Sin marcación' && $noMark['journey_status'] === 'No confirmada', 'no observed event remains distinct from unavailable data');

$futureScheduled = $classify(['status' => 'journey_not_evaluated', 'is_future' => true]);
$assert($futureScheduled['label'] === 'Pendiente' && $futureScheduled['journey_status'] === 'Pendiente', 'future scheduled day remains pending');

$unscheduled = $classify(['status' => 'journey_not_evaluated', 'is_future' => true, 'is_unscheduled' => true]);
$assert($unscheduled['label'] === 'Sin programación', 'unscheduled day is not mislabeled unavailable');

$unknownFuture = $classify(['status' => 'journey_not_evaluated', 'is_future' => true, 'schedule_unavailable' => true]);
$assert($unknownFuture['label'] === 'Horario no confirmado', 'unknown schedule remains distinct from no schedule');

$assert($classify(['is_future' => true, 'show_future_schedule_only' => true]) === null, 'table retains schedule-only presentation for future assigned days');
echo "RESULT: 13 PASS / 0 FAIL\n";
