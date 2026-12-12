<?php
declare(strict_types=1);
require __DIR__ . '/../vendor/autoload.php';

use App\Services\ChecadorAttendanceResultPresentation as Presentation;
use App\Services\ChecadorAttendanceProjection as Projection;

$journeyReadSource = file_get_contents(__DIR__ . '/../app/Services/ChecadorJourneySqlReadService.php') ?: '';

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

$activeM06 = [[
    'worker_id' => 565, 'workplace_id' => 1, 'category' => 'AUTHORIZED_LATENESS',
    'current_status' => 'ACTIVE', 'current_revision' => 1, 'scope' => 'WORKER',
    'date_range' => ['start_date' => '2026-12-08', 'end_date' => '2026-12-08'],
    'revisions' => [['revision_number' => 1, 'status' => 'ACTIVE', 'policy_id' => 25]],
]];
$m06Context = ['status' => 'RETARDO', 'm06_justified' => true, 'policy_id' => 25];
$assert(Projection::hasEffectiveAuthorizedLateness($activeM06, $m06Context, 565, 1, '2026-12-08'),
    'active M06 incidence is effective only with matching persisted evaluation linkage');
$provisionalAppliedContext = ['status' => 'PROVISIONAL', 'provisional_indicator' => 'POSIBLE_RETARDO', 'm06_justified' => true, 'policy_id' => 25];
$assert(Projection::hasEffectiveAuthorizedLateness($activeM06, $provisionalAppliedContext, 565, 1, '2026-12-08'),
    'AUTHORIZED_LATENESS_APPLIED recognizes M06 independently of provisional technical status');
$workplaceM06 = $activeM06;
$workplaceM06[0]['scope'] = 'WORKPLACE';
$assert(Projection::hasEffectiveAuthorizedLateness($workplaceM06, $provisionalAppliedContext, 565, 1, '2026-12-08'),
    'effective locality-scoped M06 incidence is recognized in the matching locality');
$missingScopeM06 = $activeM06;
unset($missingScopeM06[0]['scope']);
$assert(!Projection::hasEffectiveAuthorizedLateness($missingScopeM06, $provisionalAppliedContext, 565, 1, '2026-12-08'),
    'missing M06 scope evidence fails closed');
$assert(!Projection::hasEffectiveAuthorizedLateness($activeM06, ['status' => 'PROVISIONAL', 'm06_justified' => false, 'policy_id' => 25], 565, 1, '2026-12-08'),
    'active incidence without a current effective evaluation stays pending');
$assert(!Projection::hasEffectiveAuthorizedLateness($activeM06, ['status' => 'RETARDO', 'm06_justified' => false], 565, 1, '2026-12-08'),
    'unlinked authorization cannot override a calculated technical result');
$assert(!Projection::hasEffectiveAuthorizedLateness($activeM06, ['status' => 'PROVISIONAL', 'm06_justified' => true, 'policy_id' => 99], 565, 1, '2026-12-08'),
    'an M11 policy mismatch cannot authorize the active incidence');
$staleRevision = $activeM06;
$staleRevision[0]['revisions'][0]['status'] = 'SUPERSEDED';
$assert(!Projection::hasEffectiveAuthorizedLateness($staleRevision, $m06Context, 565, 1, '2026-12-08'),
    'a superseded current M06 revision cannot produce an effective result');
$assert(!Projection::hasEffectiveAuthorizedLateness($activeM06, $m06Context, 566, 1, '2026-12-08'),
    'worker context must match the active incidence');
$assert(!Projection::hasEffectiveAuthorizedLateness($activeM06, $m06Context, 565, 2, '2026-12-08'),
    'workplace context must match the active incidence');
$assert(!Projection::hasEffectiveAuthorizedLateness($activeM06, $m06Context, 565, 1, '2026-12-09'),
    'date outside the M06 period cannot inherit its application');
$m06ExpressionStart = strpos($journeyReadSource, '$m06JustificationExpression =');
$m06ExpressionEnd = $m06ExpressionStart === false ? false : strpos($journeyReadSource, '$earlyDepartureExpression =', $m06ExpressionStart);
$m06ExpressionSource = $m06ExpressionStart !== false && $m06ExpressionEnd !== false
    ? substr($journeyReadSource, $m06ExpressionStart, $m06ExpressionEnd - $m06ExpressionStart) : '';
$assert(str_contains($journeyReadSource, 'm06JustificationExpression')
    && str_contains($journeyReadSource, 'op_rh_v2_evaluaciones_incidencias ei')
    && str_contains($journeyReadSource, "ia.estado_aplicacion='APPLIED'")
    && str_contains($journeyReadSource, "e.estado_evaluacion='AUTHORIZED_LATENESS_APPLIED'")
    && str_contains($journeyReadSource, 'ir.id_politica_m11=e.id_politica_m11')
    && !str_contains($m06ExpressionSource, "p.estado_pareo='EXACT_PAIR'")
    && !str_contains($m06ExpressionSource, "c.estado_calculo='CALCULATED'")
    && str_contains($journeyReadSource, 'im.revision_actual=ir.revision_numero')
    && str_contains($journeyReadSource, 'ia.id_jornada_programada=j.id')
    && str_contains($journeyReadSource, 'ia.fecha_jornada_local=j.fecha_jornada_local'),
    'M06 SQL effect requires a persisted APPLIED link to the current J2 and current incidence revision');
$m06UnavailableExpression = <<<'SOURCE'
'm06_justified' => $m06JustificationAvailable ? (int) ($row['authorized_m06_lateness'] ?? 0) === 1 : null
SOURCE;
$assert(str_contains($journeyReadSource, $m06UnavailableExpression),
    'M06 effective evidence stays unavailable when the persisted schema projection cannot be read');
echo "RESULT: 26 PASS / 0 FAIL\n";
