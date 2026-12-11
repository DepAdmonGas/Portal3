<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Services\ChecadorProgrammingNoticeService;

$checks = 0;
$failures = [];
$assert = static function (bool $condition, string $label) use (&$checks, &$failures): void {
    $checks++;
    if (!$condition) $failures[] = $label;
};

$weekly = ['type' => 'week', 'start_date' => '2026-12-10'];
$weeklyMondayStart = ['type' => 'week', 'start_date' => '2026-12-14'];
$fortnight = ['type' => 'fortnight', 'start_date' => '2026-12-16'];
$weeklyDeadline = ChecadorProgrammingNoticeService::deadlineForPeriod($weekly, 'America/Mexico_City');
$fortnightDeadline = ChecadorProgrammingNoticeService::deadlineForPeriod($fortnight, 'America/Mexico_City');
$assert($weeklyDeadline?->format('Y-m-d H:i') === '2026-12-09 18:00', 'weekly deadline is Wednesday at 18:00 local');
$assert(ChecadorProgrammingNoticeService::deadlineForPeriod($weeklyMondayStart, 'America/Mexico_City')?->format('Y-m-d H:i') === '2026-12-09 18:00', 'weekly deadline resolves the prior Wednesday even when start is not Thursday');
$assert($fortnightDeadline?->format('Y-m-d H:i') === '2026-12-15 18:00', 'fortnight deadline is the previous period final day at 18:00 local');
$assert(ChecadorProgrammingNoticeService::isNoticeWindow('2026-12-07', $weekly), 'notice opens three days before period start');
$assert(ChecadorProgrammingNoticeService::isNoticeWindow('2026-12-10', $weekly), 'notice remains visible on period start');
$assert(!ChecadorProgrammingNoticeService::isNoticeWindow('2026-12-06', $weekly), 'notice is not shown before three-day window');
$assert(!ChecadorProgrammingNoticeService::isNoticeWindow('2026-12-11', $weekly), 'notice is not carried beyond the period start');
$assert(ChecadorProgrammingNoticeService::deadlineForPeriod(['type' => 'unknown', 'start_date' => '2026-12-10'], 'America/Mexico_City') === null, 'unknown period type fails closed');
$assert(ChecadorProgrammingNoticeService::deadlineForPeriod($weekly, 'Not/AZone') === null, 'invalid timezone fails closed');
$assert(ChecadorProgrammingNoticeService::displayPeriodRange($weekly + ['end_date' => '2026-12-16']) === 'Del 10 al 16 de diciembre de 2026', 'period dates use natural Spanish wording');
$assert(ChecadorProgrammingNoticeService::displayDeadline($weeklyDeadline) === 'miércoles 9 de diciembre, 18:00 h.', 'deadline uses a natural Spanish date and time');

$complete = ChecadorProgrammingNoticeService::summarizeWorkerCoverage(
    ['2026-12-10', '2026-12-11'], ['2026-12-10' => 'assigned', '2026-12-11' => 'rest']
);
$assert($complete === ['complete' => 1, 'pending' => 0, 'unassigned' => 0, 'incomplete' => 0], 'assigned schedule and explicit rest are complete coverage');
$unassigned = ChecadorProgrammingNoticeService::summarizeWorkerCoverage(
    ['2026-12-10', '2026-12-11'], ['2026-12-10' => 'unassigned', '2026-12-11' => 'unassigned']
);
$assert($unassigned === ['complete' => 0, 'pending' => 1, 'unassigned' => 1, 'incomplete' => 0], 'a worker without any assigned date is counted separately from a partial schedule');
$pending = ChecadorProgrammingNoticeService::summarizeWorkerCoverage(
    ['2026-12-10', '2026-12-11'], ['2026-12-10' => 'assigned', '2026-12-11' => 'unassigned']
);
$assert($pending === ['complete' => 0, 'pending' => 1, 'unassigned' => 0, 'incomplete' => 1], 'a partly scheduled worker is counted as incomplete');
$unknown = ChecadorProgrammingNoticeService::summarizeWorkerCoverage(
    ['2026-12-10'], ['2026-12-10' => 'membership_unverified']
);
$assert($unknown === ['complete' => 0, 'pending' => 1, 'unassigned' => 0, 'incomplete' => 0], 'unknown membership or schedule remains unclassified and is never counted complete');
$assert(ChecadorProgrammingNoticeService::noticeState(['available' => true, 'pending' => 1, 'unconfirmed' => 0], false) === 'pending', 'before deadline an incomplete period remains pending');
$assert(ChecadorProgrammingNoticeService::noticeState(['available' => true, 'pending' => 1, 'unconfirmed' => 0], true) === 'overdue', 'after deadline an incomplete period is overdue');
$assert(ChecadorProgrammingNoticeService::noticeState(['available' => true, 'pending' => 0, 'unconfirmed' => 0], true) === null, 'a complete period removes its notice even after the deadline');
$assert(ChecadorProgrammingNoticeService::noticeState(['available' => false], true) === 'unavailable', 'unverified coverage is not mislabeled complete');

$controllerClass = App\Controllers\ChecadorController::class;
$controllerSource = file_get_contents(dirname(__DIR__) . '/app/Controllers/ChecadorController.php') ?: '';
$directoryStart = strpos($controllerSource, 'private function renderModuleDirectory');
$directoryEnd = strpos($controllerSource, 'private function buildModuleNavigation', $directoryStart ?: 0);
$directorySource = $directoryStart !== false && $directoryEnd !== false ? substr($controllerSource, $directoryStart, $directoryEnd - $directoryStart) : '';
$assert(!str_contains($directorySource, 'ChecadorProgrammingNoticeService')
    && !str_contains($directorySource, "authorizeScheduling(null, 'leer')"), 'main directory no longer performs notice reads or adds notice queries');

$membershipAt = new ReflectionMethod(ChecadorProgrammingNoticeService::class, 'membershipAt');
$membershipAt->setAccessible(true);
$membershipRow = [[
    'id' => 1, 'workplace_id' => 9, 'valid_from_utc' => '2026-12-01 00:00:00',
    'valid_to_utc' => null, 'recorded_at_utc' => '2026-12-01 00:00:00', 'supersedes_id' => null,
]];
$assert($membershipAt->invoke(null, $membershipRow, 9, '2026-12-10T12:00:00.000000Z') === true, 'versioned membership proves the selected locality on the date');
$assert($membershipAt->invoke(null, $membershipRow, 9, '2026-11-30T12:00:00.000000Z') === false, 'membership before its valid-from date is a verified non-membership');
$overlappingRows = $membershipRow;
$overlappingRows[] = ['id' => 2, 'workplace_id' => 9, 'valid_from_utc' => '2026-12-05 00:00:00', 'valid_to_utc' => null, 'recorded_at_utc' => '2026-12-05 00:00:00', 'supersedes_id' => null];
$assert($membershipAt->invoke(null, $overlappingRows, 9, '2026-12-10T12:00:00.000000Z') === null, 'overlapping same-locality memberships remain unconfirmed');

$moduleNavigation = [];
$isModuleDirectory = true;
$requiresExplicitWorkplaceSelection = false;
$selectedWorkplaceId = 9;
$programmingNotices = [[
    'workplace_id' => 9, 'workplace_name' => 'Estación de prueba', 'status' => 'overdue',
    'period' => ['type' => 'week', 'label' => 'Periodo semanal', 'number' => 50, 'year' => 2026, 'start_date' => '2026-12-10', 'end_date' => '2026-12-16'],
    'period_display' => 'Semana 50', 'period_range_display' => 'Del 10 al 16 de diciembre de 2026',
    'deadline_display' => 'miércoles 9 de diciembre, 18:00 h.',
    'summary' => ['applicable' => 8, 'complete' => 5, 'pending' => 3, 'unassigned' => 1, 'incomplete' => 2, 'unconfirmed' => 0, 'rotation_expiring' => 0],
]];
ob_start();
include dirname(__DIR__) . '/app/Views/departamento-operativo/2-recursos-humanos/checador/index.php';
$directoryHtml = (string) ob_get_clean();
$assert(!str_contains($directoryHtml, 'Programación vencida') && !str_contains($directoryHtml, 'Semana 50 · Del 10 al 16 de diciembre de 2026'), 'directory no longer renders the overdue programming notice');
$assert(!str_contains($directoryHtml, 'Personal: 8 · Programados: 5 · Personal sin programación: 1 · Programación incompleta: 2'), 'directory does not render programming coverage counts');
$assert(!str_contains($directoryHtml, 'America/Mexico_City') && !str_contains($directoryHtml, '2026-12-10')
    && !str_contains($directoryHtml, 'Adscripciones por confirmar: 0') && !str_contains($directoryHtml, 'Roles próximos a vencer: 0'), 'directory omits technical timezone, ISO dates and unhelpful zero counts');
$assert(!str_contains($directoryHtml, 'Política administrativa propuesta, no legal'), 'directory omits the internal policy explanation');
$assert(!str_contains($directoryHtml, 'Revisar programación') && !str_contains($directoryHtml, 'workplace_id=9'), 'directory does not render the programming notice action');
$programmingNotices = [[
    'workplace_id' => 9, 'workplace_name' => 'Estación de prueba', 'status' => 'rotation', 'period' => null,
    'summary' => ['available' => true, 'rotation_expiring' => 1],
]];
ob_start();
include dirname(__DIR__) . '/app/Views/departamento-operativo/2-recursos-humanos/checador/index.php';
$rotationHtml = (string) ob_get_clean();
$assert(!str_contains($rotationHtml, 'Rol próximo a vencer') && !str_contains($rotationHtml, 'Roles con vencimiento acreditado: 1'), 'directory does not render a rotation notice');
$programmingNotices = [[
    'workplace_id' => 9, 'workplace_name' => 'Estación de prueba', 'status' => 'unavailable', 'period' => [],
    'summary' => ['available' => false],
]];
ob_start();
include dirname(__DIR__) . '/app/Views/departamento-operativo/2-recursos-humanos/checador/index.php';
$unavailableHtml = (string) ob_get_clean();
$assert(!str_contains($unavailableHtml, 'Cobertura de programación no disponible')
    && !str_contains($unavailableHtml, 'Revisión pendiente') && !str_contains($unavailableHtml, 'Programación pendiente de confirmar'),
    'directory does not render unavailable programming coverage as an alert');

if ($failures !== []) {
    fwrite(STDERR, "ROL-03A programming notice regression failed: " . implode('; ', $failures) . PHP_EOL);
    exit(1);
}
fwrite(STDOUT, "ROL-03A programming notice regression: {$checks} assertions passed." . PHP_EOL);
