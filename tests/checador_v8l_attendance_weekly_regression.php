<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Models\Usuario;
use App\Services\ChecadorAttendanceProjection;
use App\Services\ChecadorDailyReadService;
use App\Services\ChecadorLaborPolicy;
use App\Services\ChecadorWeeklyScheduleService;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

$periodCapsule = new \Illuminate\Database\Capsule\Manager();
$periodCapsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$periodCapsule->setAsGlobal();
$periodCapsule->bootEloquent();

$passes = 0;
$fails = 0;
$assert = static function (bool $condition, string $message) use (&$passes, &$fails): void {
    echo ($condition ? 'PASS ' : 'FAIL ') . $message . "\n";
    $condition ? $passes++ : $fails++;
};

$week = ChecadorWeeklyScheduleService::dates('2026-10-19');
$assert(count($week) === 7
    && ($week[0]['weekday'] ?? '') === 'LUNES'
    && ($week[6]['date'] ?? '') === '2026-10-25', 'weekly grid is a Monday-to-Sunday calendar week');
$nowUtc = new DateTimeImmutable('2026-01-05 02:00:00', new DateTimeZone('UTC'));
$assert(ChecadorWeeklyScheduleService::isCurrentOrFutureWeek('2025-12-29', 'America/Los_Angeles', $nowUtc)
    && !ChecadorWeeklyScheduleService::isCurrentOrFutureWeek('2025-12-29', 'Pacific/Kiritimati', $nowUtc), 'week boundary uses the canonical workplace timezone, not server-local time');

$matrix = ChecadorWeeklyScheduleService::matrix(
    [['worker_id' => 7, 'full_name' => 'Trabajadora de prueba']],
    [7 => [
        ['id' => 1, 'id_personal' => 7, 'id_estacion' => 3, 'id_plantilla' => 5, 'dia_semana' => 'LUNES', 'valido_desde' => '2026-10-19', 'valido_hasta' => '2026-10-20', 'es_activo' => 1],
        ['id' => 2, 'id_personal' => 7, 'id_estacion' => 3, 'id_plantilla' => null, 'dia_semana' => 'MARTES', 'valido_desde' => '2026-10-20', 'valido_hasta' => '2026-10-21', 'es_activo' => 1],
    ]],
    [5 => ['nombre' => 'Turno verificado', 'segmentos' => [['ordinal' => 1, 'tipo_segmento' => 'WORK', 'hora_inicio_local' => '22:00', 'hora_fin_local' => '06:00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 1]]]],
    '2026-10-19'
);
$cells = $matrix['workers'][0]['cells'] ?? [];
$assert(($cells['2026-10-19']['status'] ?? '') === 'assigned'
    && ($cells['2026-10-19']['template']['segmentos'][0]['dia_offset_fin'] ?? null) === 1, 'overnight template detail and its next-day offset remain visible');
$assert(($cells['2026-10-20']['status'] ?? '') === 'rest'
    && ($cells['2026-10-21']['status'] ?? '') === 'unassigned', 'explicit rest stays distinct from no assignment');
$ambiguous = ChecadorWeeklyScheduleService::matrix(
    [['worker_id' => 7]],
    [7 => [
        ['es_activo' => 1, 'dia_semana' => 'LUNES', 'valido_desde' => '2026-10-19', 'valido_hasta' => null, 'id_plantilla' => 5],
        ['es_activo' => 1, 'dia_semana' => 'LUNES', 'valido_desde' => '2026-10-19', 'valido_hasta' => null, 'id_plantilla' => 6],
    ]],
    [],
    '2026-10-19'
);
$assert(($ambiguous['workers'][0]['cells']['2026-10-19']['status'] ?? '') === 'ambiguous', 'overlapping active assignments are flagged for review, never arbitrarily selected');

$payrollWeek = \App\Services\ChecadorPayrollPeriodService::currentForDate(3, '2026-10-19');
$weeklyViewData = [
    'period' => $payrollWeek,
    'weekDates' => $payrollWeek['dates'] ?? [],
    'habitualWeekDates' => $week,
    'scheduleRows' => $matrix['workers'],
    'habitualScheduleRows' => $matrix['workers'],
    'selectedWorkplaceId' => 3,
    'selectedWorkplaceName' => 'Centro de prueba',
    'weekStart' => '2026-10-19',
    'todayLocal' => (new DateTimeImmutable((string) ($payrollWeek['start_date'] ?? '2026-10-19'), new DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d'),
    'currentPayrollPeriod' => $payrollWeek,
    'timezone' => 'America/Mexico_City',
    'coverage' => 'ready',
    'errorMessage' => '',
    'feedback' => null,
    'templates' => [['id' => 5, 'nombre' => 'Turno verificado', 'version' => 1, 'tipo_turno' => 'REGULAR', 'es_activo' => 1]],
    'canAssign' => false,
    'canEditSchedules' => true,
    'habitualRoleWorkers' => [[
        'worker_id' => 7, 'full_name' => 'Trabajadora de prueba', 'employee_number' => '700',
        'has_versioned_membership' => true,
        'versioned_verified_dates' => array_column($payrollWeek['dates'] ?? [], 'date'),
    ]],
    'demoMode' => false,
    'legalReference' => ChecadorLaborPolicy::referenceForDate('2026-10-19'),
    'dailyLimits' => ChecadorLaborPolicy::generalDailyReferences(),
];
if (!isset($_SESSION) || !is_array($_SESSION)) $_SESSION = [];
set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
    throw new ErrorException($message, 0, $severity, $file, $line);
});
$renderedScheduleWeek = '';
$scheduleWeekRenderError = null;
ob_start();
try {
    extract($weeklyViewData, EXTR_SKIP);
    include dirname(__DIR__) . '/app/Views/departamento-operativo/2-recursos-humanos/checador/schedule-week.php';
    $renderedScheduleWeek = (string) ob_get_clean();
} catch (Throwable $exception) {
    $scheduleWeekRenderError = $exception::class;
    if (ob_get_level() > 0) ob_end_clean();
} finally {
    restore_error_handler();
}
$assert($scheduleWeekRenderError === null
    && str_contains($renderedScheduleWeek, 'Personal de la estación')
    && str_contains($renderedScheduleWeek, 'data-schedule-cell-open')
    && str_contains($renderedScheduleWeek, 'id="schedule-cell-details-modal"')
    && str_contains($renderedScheduleWeek, 'data-schedule-view-effective')
    && str_contains($renderedScheduleWeek, 'data-schedule-view-habitual')
    && str_contains($renderedScheduleWeek, 'Turno verificado')
    && !str_contains($renderedScheduleWeek, 'id="period-schedule-tab"')
    && !str_contains($renderedScheduleWeek, 'id="habitual-schedule-tab"'),
    'schedule period screen renders the clickable effective/habitual matrix and details modal without PHP view warnings (' . ($scheduleWeekRenderError ?? 'no error') . ')');
$assert(str_contains($renderedScheduleWeek, 'Crear rol')
    && str_contains($renderedScheduleWeek, 'data-role-batch-mode="initial"')
    && str_contains($renderedScheduleWeek, 'id="habitual-role-batch-modal"')
    && str_contains($renderedScheduleWeek, 'data-role-batch-start')
    && str_contains($renderedScheduleWeek, 'data-default-start="' . (string) ($payrollWeek['start_date'] ?? '') . '"')
    && str_contains($renderedScheduleWeek, 'id="habitual-role-batch-roster"')
    && str_contains($renderedScheduleWeek, 'data-habitual-role-form'),
    'weekly schedule renders the full-roster create workspace with an editable server-derived start date');

$fortnight = \App\Services\ChecadorPayrollPeriodService::byNumber(6, 2026, 23);
$unconfirmedHabitualRow = [
    'worker_id' => 7,
    'full_name' => 'Colaborador de prueba',
    'employee_number' => '700',
    'has_versioned_membership' => false,
    'verified_dates' => [],
    'schedule_read_status' => 'available',
    'habitual_coverage' => ['status' => 'unknown', 'label' => 'No confirmada', 'covered_days' => 0, 'total_days' => 7, 'missing_days' => [], 'assignable' => false],
    'cells' => [],
];
foreach ($fortnight['dates'] ?? [] as $day) {
    $unconfirmedHabitualRow['cells'][$day['date']] = ['status' => 'membership_unverified', 'label' => 'Pertenencia no confirmada'];
}
$fortnightViewData = array_replace($weeklyViewData, [
    'period' => $fortnight,
    'periodStart' => '2026-12-01',
    'periodEnd' => '2026-12-15',
    'currentPayrollPeriod' => $fortnight,
    'todayLocal' => '2026-12-10',
    'selectedDateBlock' => 2,
    'weekDates' => $fortnight['dates'] ?? [],
    'habitualWeekDates' => ChecadorWeeklyScheduleService::dates('2026-12-07'),
    'habitualScheduleRows' => [$unconfirmedHabitualRow],
    'assignableWorkers' => [[
        'worker_id' => 7, 'full_name' => 'Colaboradora de prueba', 'employee_number' => '700',
    ]],
    'canEditHabitual' => false,
    'rosterCoverage' => 'ready',
    'matrixCoverage' => 'ready',
    'canEditSchedules' => true,
    'timezone' => 'America/Mexico_City',
]);
$verifiedFortnightRow = [
    'worker_id' => 7, 'full_name' => 'Colaboradora de prueba', 'employee_number' => '700',
    'has_versioned_membership' => true, 'versioned_verified_dates' => array_column($fortnight['dates'] ?? [], 'date'),
    'cells' => [],
];
foreach ($fortnight['dates'] ?? [] as $day) {
    $verifiedFortnightRow['cells'][$day['date']] = [
        'status' => 'assigned', 'assignment' => ['id' => 1, 'id_personal' => 7, 'id_estacion' => 3,
            'id_plantilla' => 5, 'tipo_asignacion' => ($day['date'] ?? '') === '2026-12-10' ? 'TEMPORAL' : 'HABITUAL'],
        'template' => ['id' => 5, 'nombre' => 'Turno verificado', 'tipo_turno' => 'NOCTURNO', 'es_activo' => 1, 'segmentos' => [
            ['ordinal' => 1, 'tipo_segmento' => 'WORK', 'hora_inicio_local' => '09:00', 'hora_fin_local' => '17:00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 0],
        ]],
    ];
}
$fortnightViewData['scheduleRows'] = [$verifiedFortnightRow, $unconfirmedHabitualRow];
$fortnightScheduleHtml = '';
ob_start();
try {
    extract($fortnightViewData, EXTR_OVERWRITE);
    include dirname(__DIR__) . '/app/Views/departamento-operativo/2-recursos-humanos/checador/schedule-week.php';
    $fortnightScheduleHtml = (string) ob_get_clean();
} catch (Throwable $exception) {
    if (ob_get_level() > 0) ob_end_clean();
    throw $exception;
}
$periodDateHeaders = preg_match_all('/<span[^>]*data-schedule-period-date="2026-12-(0[1-9]|1[0-5])"/', $fortnightScheduleHtml, $visibleScheduleHeaders);
$periodHeaderRows = [];
$visiblePeriodDateHeaders = preg_match_all('/<span class="d-block(?:\s+[^\"]*)?"[^>]*data-schedule-period-date="2026-12-(?:09|1[0-5])"/', $fortnightScheduleHtml, $periodHeaderRows);
$fortnightAssertionParts = [
    'dates' => $periodDateHeaders === 15,
    'tabs' => substr_count($fortnightScheduleHtml, 'data-schedule-period-block="') === 2,
    'first_tab' => str_contains($fortnightScheduleHtml, '1–8 dic.'),
    'second_tab' => str_contains($fortnightScheduleHtml, '9–15 dic.'),
    'visible_headers' => $visiblePeriodDateHeaders === 7,
    'period_title' => str_contains($fortnightScheduleHtml, 'Quincena 23 de 2026'),
    'period_dates' => str_contains($fortnightScheduleHtml, 'Del 1 al 15 de diciembre.'),
    'legacy_label_absent' => !str_contains($fortnightScheduleHtml, 'compatibilidad heredada'),
    'institutional_label_absent' => !str_contains($fortnightScheduleHtml, 'configuración institucional'),
    'configuration_status' => str_contains($fortnightScheduleHtml, 'data-period-configuration-status='),
    'station_scope' => str_contains($fortnightScheduleHtml, 'Personal de la estación'),
    'date_07' => str_contains($fortnightScheduleHtml, '2026-12-07'),
    'membership_unverified' => str_contains($fortnightScheduleHtml, 'Adscripción por confirmar'),
    'hidden_date' => str_contains($fortnightScheduleHtml, 'd-none" data-schedule-period-date="2026-12-01'),
    'cell_open' => str_contains($fortnightScheduleHtml, 'data-schedule-cell-open'),
    'temporary_type' => str_contains($fortnightScheduleHtml, 'data-schedule-view-type="Cambio temporal · Turno nocturno"'),
    'night_type' => str_contains($fortnightScheduleHtml, 'data-schedule-view-type="Horario habitual · Turno nocturno"'),
    'old_label_absent' => !str_contains($fortnightScheduleHtml, 'Matriz semanal:'),
];
$assert(!in_array(false, $fortnightAssertionParts, true),
    'fortnight schedule renders fifteen dates in two balanced tabs and selects seven dates in the second tab');
if (in_array(false, $fortnightAssertionParts, true)) echo '  DETAILS ' . json_encode(array_keys(array_filter($fortnightAssertionParts, static fn(bool $result): bool => !$result))) . "\n";
$cellButtons = [];
preg_match_all('/<button[^>]*data-schedule-cell-open[^>]*>/', $fortnightScheduleHtml, $cellButtons);
$sameDayCell = array_values(array_filter($cellButtons[0] ?? [], static fn(string $button): bool => str_contains($button, 'data-schedule-selected-date="2026-12-10"')));
$pastCell = array_values(array_filter($cellButtons[0] ?? [], static fn(string $button): bool => str_contains($button, 'data-schedule-selected-date="2026-12-09"')));
$futureCell = array_values(array_filter($cellButtons[0] ?? [], static fn(string $button): bool => str_contains($button, 'data-schedule-selected-date="2026-12-11"')));
$assert(count($sameDayCell) === 2 && count($pastCell) === 2 && count($futureCell) === 2
    && !str_contains(implode('', $sameDayCell), 'data-schedule-change-open')
    && !str_contains(implode('', $pastCell), 'data-schedule-change-open')
    && str_contains(implode('', $futureCell), 'data-schedule-change-open')
    && str_contains($fortnightScheduleHtml, 'id="schedule-cell-details-modal"'),
    'past and same-day matrix cells open read-only details; only verified future cells expose the schedule editor');

$reviewPeriodData = array_replace($fortnightViewData, [
    'todayLocal' => '2026-12-09',
    'canEditSchedules' => true,
    'roleReviewSummary' => [
        'available' => true, 'status' => 'pending_review', 'reminder_visible' => true,
        'snapshot_ready' => true, 'can_confirm' => true,
        'deadline_text' => 'Fecha límite: 14 de diciembre, 18:00 h.', 'latest' => null, 'history' => [],
    ],
    'roleReviewIdempotencyKey' => str_repeat('a', 32),
    'habitualRoleWorkers' => [[
        'worker_id' => 7, 'full_name' => 'Colaboradora de prueba', 'employee_number' => '700',
        'has_versioned_membership' => true,
        'versioned_verified_dates' => array_column($fortnight['dates'] ?? [], 'date'),
    ]],
    'assignableWorkers' => [['worker_id' => 7, 'full_name' => 'Colaboradora de prueba']],
]);
$reviewModalHtml = '';
ob_start();
try {
    extract($reviewPeriodData, EXTR_OVERWRITE);
    include dirname(__DIR__) . '/app/Views/departamento-operativo/2-recursos-humanos/checador/schedule-week.php';
    $reviewModalHtml = (string) ob_get_clean();
} catch (Throwable $exception) {
    if (ob_get_level() > 0) ob_end_clean();
    throw $exception;
}
$assert(substr_count($reviewModalHtml, 'data-role-period-review-form') === 1
    && str_contains($reviewModalHtml, 'Confirmar revisión sin cambios')
    && str_contains($reviewModalHtml, 'data-role-batch-review="1"')
    && str_contains($reviewModalHtml, 'form="habitual-role-batch-form"')
    && preg_match('/<form[^>]*data-habitual-role-form[\s\S]*?<\/form>\s*<div class="card-footer/', $reviewModalHtml) === 1
    && str_contains($reviewModalHtml, 'id="habitual-role-batch-start" data-role-batch-start')
    && str_contains($reviewModalHtml, 'data-role-review-ready="1"'),
    'PHP-rendered full review workspace keeps ROL05 and M03 forms separate and offers no-change confirmation only for a ready persisted snapshot');

foreach ([[2027, 4, 13], [2028, 4, 14], [2026, 24, 16]] as $case) {
    [$caseYear, $caseNumber] = $case;
    $expectedDays = end($case);
    $casePeriod = \App\Services\ChecadorPayrollPeriodService::byNumber(6, $caseYear, $caseNumber);
    if (!is_array($casePeriod)) throw new RuntimeException("schedule period {$caseYear}/{$caseNumber} did not resolve");
    $caseViewData = array_replace($fortnightViewData, [
        'period' => $casePeriod,
        'periodStart' => $casePeriod['start_date'],
        'periodEnd' => $casePeriod['end_date'],
        'weekDates' => $casePeriod['dates'],
        'selectedDateBlock' => 2,
    ]);
    $caseRow = $verifiedFortnightRow;
    $caseRow['versioned_verified_dates'] = array_column($casePeriod['dates'], 'date');
    $caseRow['cells'] = [];
    foreach ($casePeriod['dates'] as $day) $caseRow['cells'][$day['date']] = $verifiedFortnightRow['cells']['2026-12-01'];
    $caseViewData['scheduleRows'] = [$caseRow];
    $caseHtml = '';
    ob_start();
    try {
        extract($caseViewData, EXTR_OVERWRITE);
        include dirname(__DIR__) . '/app/Views/departamento-operativo/2-recursos-humanos/checador/schedule-week.php';
        $caseHtml = (string) ob_get_clean();
    } catch (Throwable $exception) {
        if (ob_get_level() > 0) ob_end_clean();
        throw $exception;
    }
    $allHeaders = preg_match_all('/<span[^>]*data-schedule-period-date="\d{4}-\d{2}-\d{2}"/', $caseHtml);
    $caseBlocks = \App\Services\ChecadorPayrollPeriodService::schedulePresentationBlocks($casePeriod);
    $caseVisibleHeaders = [];
    $visibleCount = preg_match_all('/<span class="d-block"[^>]*data-schedule-period-date="[^"]+"/', $caseHtml, $caseVisibleHeaders);
    if (count($casePeriod['dates']) !== $expectedDays || $allHeaders !== $expectedDays
        || substr_count($caseHtml, 'data-schedule-period-block="') !== 2
        || $visibleCount !== count($caseBlocks[1]['dates'] ?? [])
        || substr_count($caseHtml, 'data-schedule-period-date="' . $casePeriod['start_date'] . '"') < 1
        || substr_count($caseHtml, 'data-schedule-period-date="' . $casePeriod['end_date'] . '"') < 1
        || ($caseVisibleHeaders[0] ?? []) === []) {
        throw new RuntimeException("schedule view did not render {$expectedDays} dates in two balanced tabs for {$caseYear}/{$caseNumber}; dates=" . count($casePeriod['dates']) . '; headers=' . $allHeaders . '; visible=' . $visibleCount);
    }
    $assert(true, "schedule period {$caseYear}/{$caseNumber} renders {$expectedDays} dates in two balanced tabs");
}

$monthCases = [[2026, 2, 28], [2028, 2, 29], [2026, 4, 30], [2026, 12, 31]];
$monthPaginationResults = [];
$renderMonthPage = static function (array $data): string {
    $outputLevel = ob_get_level();
    ob_start();
    set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
        throw new ErrorException($message, 0, $severity, $file, $line);
    });
    try {
        extract($data, EXTR_OVERWRITE);
        include dirname(__DIR__) . '/app/Views/departamento-operativo/2-recursos-humanos/checador/schedule-week.php';
        return (string) ob_get_clean();
    } catch (Throwable $exception) {
        while (ob_get_level() > $outputLevel) ob_end_clean();
        throw $exception;
    } finally {
        restore_error_handler();
    }
};
foreach ($monthCases as [$monthYear, $monthNumber, $monthDayCount]) {
    $monthStart = new DateTimeImmutable(sprintf('%04d-%02d-01', $monthYear, $monthNumber), new DateTimeZone('UTC'));
    $monthDates = [];
    for ($dayNumber = 0; $dayNumber < $monthDayCount; $dayNumber++) {
        $date = $monthStart->modify('+' . $dayNumber . ' days')->format('Y-m-d');
        $monthDates[] = ['date' => $date, 'weekday' => ChecadorWeeklyScheduleService::weekdayFor($date),
            'label' => $date, 'short_label' => $date];
    }
    foreach ([5, 7] as $monthPageSize) {
        $pages = array_chunk($monthDates, $monthPageSize);
        $flattenedDates = [];
        foreach ($pages as $pageIndex => $pageDates) {
            $pageData = array_replace($weeklyViewData, [
                'calendarView' => 'month', 'calendarYear' => $monthYear, 'calendarMonth' => $monthNumber,
                'calendarPage' => $pageIndex + 1, 'calendarPageSize' => $monthPageSize,
                'calendarPageCount' => count($pages), 'calendarLabel' => sprintf('%02d/%04d', $monthNumber, $monthYear),
                'weekDates' => $pageDates, 'habitualWeekDates' => $pageDates,
            ]);
            $monthHtml = $renderMonthPage($pageData);
            preg_match_all('/<span[^>]*data-schedule-period-date="(\d{4}-\d{2}-\d{2})"/', $monthHtml, $renderedDates);
            $flattenedDates = array_merge($flattenedDates, $renderedDates[1] ?? []);
            $expectedCount = min($monthPageSize, $monthDayCount - $pageIndex * $monthPageSize);
            if (substr_count($monthHtml, 'data-calendar-view="month"') !== 1
                || !str_contains($monthHtml, 'data-calendar-page="' . ($pageIndex + 1) . '"')
                || !str_contains($monthHtml, 'data-calendar-page-count="' . count($pages) . '"')
                || count($renderedDates[1] ?? []) !== $expectedCount) {
                $monthPaginationResults[] = false;
            } else {
                $monthPaginationResults[] = true;
            }
        }
        $monthPaginationResults[] = $flattenedDates === array_column($monthDates, 'date');
    }
}
$assert($monthPaginationResults !== [] && !in_array(false, $monthPaginationResults, true),
    'month matrix renders 28, 29, 30 and 31 days in 5/7-day pages without omitted dates');

$events = [
    ['event_uuid' => 'entry-1', 'ocurrido_at_utc' => '2026-10-20 05:00:00', 'metodo_captura' => 'BIOMETRIC', 'id_dispositivo' => 2, 'pairing_role' => 'ENTRY', 'segment_ordinal' => 1],
    ['event_uuid' => 'exit-1', 'ocurrido_at_utc' => '2026-10-20 12:00:00', 'metodo_captura' => 'BIOMETRIC', 'id_dispositivo' => 2, 'pairing_role' => 'EXIT', 'segment_ordinal' => 1],
    ['event_uuid' => 'entry-2', 'ocurrido_at_utc' => '2026-10-20 13:00:00', 'metodo_captura' => 'BIOMETRIC', 'id_dispositivo' => 2, 'pairing_role' => 'ENTRY', 'segment_ordinal' => 2],
    ['event_uuid' => 'exit-2', 'ocurrido_at_utc' => '2026-10-20 15:00:00', 'metodo_captura' => 'BIOMETRIC', 'id_dispositivo' => 2, 'pairing_role' => 'EXIT', 'segment_ordinal' => 2],
    ['event_uuid' => 'extra', 'ocurrido_at_utc' => '2026-10-20 16:00:00', 'metodo_captura' => 'BIOMETRIC', 'id_dispositivo' => 2, 'pairing_role' => 'SURPLUS', 'segment_ordinal' => 1],
    ['event_uuid' => 'unmatched', 'ocurrido_at_utc' => '2026-10-20 17:00:00', 'metodo_captura' => 'BIOMETRIC', 'id_dispositivo' => 2, 'pairing_role' => 'UNMATCHED', 'segment_ordinal' => null],
];
$projection = ChecadorAttendanceProjection::workerRow(
    ['worker_id' => 7, 'full_name' => 'Trabajadora de prueba', 'employee_number' => '700'],
    $events,
    ['journey_status' => 'REVIEW_REQUIRED', 'evaluated_raw_events' => $events],
    'America/Mexico_City'
);
$assert(($projection['slots']['ENTRY:1']['event']['event_uuid'] ?? '') === 'entry-1'
    && ($projection['slots']['EXIT:1']['event']['event_uuid'] ?? '') === 'exit-1'
    && ($projection['slots']['ENTRY:2']['event']['event_uuid'] ?? '') === 'entry-2'
    && ($projection['slots']['EXIT:2']['event']['event_uuid'] ?? '') === 'exit-2', 'only explicit P3-H role and ordinal populate the four neutral entry/exit segments');
$assert($projection['observed_count'] === 6 && count($projection['additional_events']) === 2
    && $projection['no_absence_inference'] === true, 'SURPLUS and UNMATCHED plus every event remain preserved without an absence inference');
$assert(($projection['slots']['ENTRY:1']['time_local']['date'] ?? '') === '2026-10-19'
    && ($projection['slots']['ENTRY:1']['time_local']['time'] ?? '') === '23:00', 'UTC event time is displayed in workplace IANA time across the local date boundary');
$withoutJourney = ChecadorAttendanceProjection::workerRow(
    ['worker_id' => 7],
    [$events[0]],
    null,
    'America/Mexico_City'
);
$assert($withoutJourney['status'] === 'classification_pending'
    && count($withoutJourney['additional_events']) === 1
    && $withoutJourney['slots']['ENTRY:1']['event'] === null, 'raw events remain visible while unclassified events are not promoted into P3-H slots');
$duplicateEvents = [$events[0], array_merge($events[0], ['event_uuid' => 'entry-1-duplicate'])];
$duplicate = ChecadorAttendanceProjection::workerRow(
    ['worker_id' => 7],
    $duplicateEvents,
    ['journey_status' => 'AMBIGUOUS_PAIRING', 'evaluated_raw_events' => $duplicateEvents],
    'America/Mexico_City'
);
$assert(($duplicate['status'] ?? '') === 'ambiguous'
    && ($duplicate['slots']['ENTRY:1']['event'] ?? null) === null
    && count($duplicate['additional_events']) === 2,
    'ambiguous persisted pairing keeps both original events unclassified and outside attendance slots');

$expectedLimits = [2026 => [48, 9], 2027 => [46, 9], 2028 => [44, 10], 2029 => [42, 11], 2030 => [40, 12]];
foreach ($expectedLimits as $year => [$ordinary, $extraordinary]) {
    $reference = ChecadorLaborPolicy::referenceForDate($year . '-06-01');
    $assert(($reference['ordinary_weekly_max_hours'] ?? null) === $ordinary
        && ($reference['extraordinary_weekly_reference_hours'] ?? null) === $extraordinary,
        "legal weekly references are versioned for {$year}");
}
$daily = ChecadorLaborPolicy::generalDailyReferences();
$assert($daily['diurna'] === 8.0 && $daily['nocturna'] === 7.0 && $daily['mixta'] === 7.5
    && $daily['mixed_nocturnal_max_minutes_exclusive'] === 210
    && $daily['applies_automatically'] === false, 'daily legal references include the night-period threshold and are not applied automatically');

$_ENV['APP_ENV'] = 'testing';
$_ENV['CHECADOR_ADVANCED_DEMO_ENABLED'] = 'false';
putenv('APP_ENV=testing');
putenv('CHECADOR_ADVANCED_DEMO_ENABLED=false');
$jsonResponse = static fn(int $status, array $body): Response => new Response(
    $status,
    ['Content-Type' => 'application/json'],
    json_encode($body, JSON_THROW_ON_ERROR)
);
$requestHistory = [];
$stack = HandlerStack::create(new MockHandler([
    $jsonResponse(200, ['status' => 'success', 'data' => ['page' => 1, 'per_page' => 100, 'items' => [
        ['id' => 5, 'clave' => 'DAY', 'version' => 1, 'nombre' => 'Diurno', 'tipo_turno' => 'REGULAR', 'scope' => 'STATION', 'id_estacion' => 3, 'es_activo' => 1],
    ]]]),
    $jsonResponse(200, ['status' => 'success', 'data' => [
        'id' => 5, 'clave' => 'DAY', 'version' => 1, 'nombre' => 'Diurno', 'tipo_turno' => 'REGULAR', 'es_activo' => 1,
        'scope' => 'STATION', 'id_estacion' => 3,
        'segmentos' => [['ordinal' => 1, 'tipo_segmento' => 'WORK', 'hora_inicio_local' => '08:00:00', 'hora_fin_local' => '16:00:00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 0]],
    ]]),
    $jsonResponse(201, ['status' => 'success', 'data' => [
        'id' => 99, 'id_personal' => 7, 'id_estacion' => 3, 'id_plantilla' => 5, 'dia_semana' => 'LUNES',
        'valido_desde' => '2026-10-19', 'valido_hasta' => '2026-10-20',
    ]]),
]));
$stack->push(Middleware::history($requestHistory));
$scheduleReader = new ChecadorDailyReadService(
    new Client(['handler' => $stack, 'base_uri' => 'https://checador.mock/', 'http_errors' => false]),
    static fn(Usuario $identity): string => 'mock-token',
    'https://checador.mock/'
);
$scheduleUser = new Usuario();
$scheduleUser->id = 7;
$templateList = $scheduleReader->getShiftTemplates($scheduleUser, 1, 100, 3);
$template = $scheduleReader->getShiftTemplateVersion($scheduleUser, 'DAY', 1, 3);
// This isolated test enables the development-only POST gate only while a
// Guzzle MockHandler is installed; no network transport is available here.
$_ENV['APP_ENV'] = 'dev';
$_ENV['CHECADOR_API_REAL_POSTS_ENABLED'] = 'true';
putenv('APP_ENV=dev');
putenv('CHECADOR_API_REAL_POSTS_ENABLED=true');
$assignment = $scheduleReader->createShiftAssignment($scheduleUser, [
    'id_personal' => 7, 'id_estacion' => 3, 'id_plantilla' => 5, 'dia_semana' => 'LUNES',
    'valido_desde' => '2026-10-19', 'valido_hasta' => '2026-10-20',
], 'schedule-v8l-001');
$_ENV['APP_ENV'] = 'testing';
$_ENV['CHECADOR_API_REAL_POSTS_ENABLED'] = 'false';
putenv('APP_ENV=testing');
putenv('CHECADOR_API_REAL_POSTS_ENABLED=false');
$postRequest = $requestHistory[2]['request'] ?? null;
$postBody = $postRequest instanceof RequestInterface
    ? json_decode((string) $postRequest->getBody(), true)
    : null;
$assert(($templateList['ok'] ?? false) && ($template['ok'] ?? false)
    && ($template['data']['segmentos'][0]['dia_offset_fin'] ?? null) === 0
    && ($templateList['data']['items'][0]['scope'] ?? '') === 'STATION'
    && ($templateList['data']['items'][0]['id_estacion'] ?? 0) === 3
    && (string) ($requestHistory[0]['request']->getUri() ?? '') === 'https://checador.mock/api/v2/shift-templates?page=1&per_page=100&station_id=3'
    && (string) ($requestHistory[1]['request']->getUri() ?? '') === 'https://checador.mock/api/v2/shift-templates/DAY/versions/1?station_id=3',
    'station-scoped shift catalog and version detail preserve API scope and contract metadata');
$assert(($assignment['ok'] ?? false) && ($assignment['data']['id'] ?? 0) === 99
    && $postRequest instanceof RequestInterface && $postRequest->getMethod() === 'POST'
    && str_contains((string) $postRequest->getUri(), '/api/v2/shift-assignments')
    && ($postRequest->getHeaderLine('Idempotency-Key') ?? '') === 'schedule-v8l-001'
    && ($postBody['valido_hasta'] ?? null) === '2026-10-20',
    'individual shift assignment uses the frozen API endpoint, validity window and idempotency key');
$invalidRequestHistory = [];
$invalidStack = HandlerStack::create(new MockHandler([]));
$invalidStack->push(Middleware::history($invalidRequestHistory));
$invalidScheduleReader = new ChecadorDailyReadService(
    new Client(['handler' => $invalidStack, 'base_uri' => 'https://checador.mock/', 'http_errors' => false]),
    static fn(Usuario $identity): string => 'mock-token',
    'https://checador.mock/'
);
$invalidAssignment = $invalidScheduleReader->createShiftAssignment($scheduleUser, [
    'id_personal' => 7, 'id_estacion' => 3, 'id_plantilla' => 5, 'dia_semana' => 'LUNES',
    'valido_desde' => '2026-10-20', 'valido_hasta' => '2026-10-19',
], 'schedule-v8l-invalid');
$assert(($invalidAssignment['error']['kind'] ?? '') === 'bad_request' && $invalidRequestHistory === [],
    'invalid or reversed assignment validity fails before any HTTP write');

$root = dirname(__DIR__);
$controller = file_get_contents($root . '/app/Controllers/ChecadorController.php') ?: '';
$view = file_get_contents($root . '/app/Views/departamento-operativo/2-recursos-humanos/checador/daily-attendance.php') ?: '';
$weeklyView = file_get_contents($root . '/app/Views/departamento-operativo/2-recursos-humanos/checador/schedule-week.php') ?: '';
$routes = file_get_contents($root . '/routes/web.php') ?: '';
$roster = file_get_contents($root . '/app/Services/ChecadorAttendanceRosterService.php') ?: '';
$access = file_get_contents($root . '/app/Services/ChecadorAccessService.php') ?: '';
$routeAuth = file_get_contents($root . '/app/Core/Route.php') ?: '';
$weeklyRenderStart = strpos($controller, 'private function renderScheduleWeek(');
$weeklyRenderEnd = strpos($controller, '/** Read the seven effective weekday occurrences', (int) $weeklyRenderStart);
$weeklyRender = substr($controller, (int) $weeklyRenderStart, (int) $weeklyRenderEnd - (int) $weeklyRenderStart);
$habitualReadbackStart = strpos($controller, 'public function habitualAssignmentReadback(): void');
$habitualReadbackEnd = strpos($controller, '/** Execute only the gated Portal3 SQL writer;', (int) $habitualReadbackStart);
$habitualReadback = substr($controller, (int) $habitualReadbackStart, (int) $habitualReadbackEnd - (int) $habitualReadbackStart);
$assert(str_contains($weeklyRender, 'ChecadorWeeklyScheduleSqlReadService')
    && str_contains($habitualReadback, 'ChecadorWeeklyScheduleSqlReadService')
    && !str_contains($weeklyRender, 'resolveWorkplaceLocalDay(')
    && !str_contains($weeklyRender, 'getShiftAssignments(')
    && !str_contains($weeklyRender, 'getShiftTemplates(')
    && !str_contains($habitualReadback, 'resolveWorkplaceLocalDay(')
    && !str_contains($habitualReadback, 'getShiftAssignments('), 'M03 weekly view and readback use Portal3 SQL timezone/schedule reads without HTTP fallbacks');
$assert(str_contains($habitualReadback, 'effective_start_date')
    && str_contains($habitualReadback, 'firstWeekdayOnOrAfter')
    && str_contains($habitualReadback, 'EFFECTIVE_SEVEN_OCCURRENCES')
    && str_contains($habitualReadback, 'versioned_verified_dates'),
    'habitual readback verifies the seven effective dates independently across SQL-backed weeks');
$weeklyWriter = file_get_contents($root . '/app/Services/ChecadorWeeklyScheduleSqlWriteService.php') ?: '';
$weeklyJs = file_get_contents($root . '/public/assets/js/departamento-operativo/2-recursos-humanos/checador.habitual-schedule.init.js') ?: '';
$assert(str_contains($weeklyWriter, 'createHabitualPattern')
    && str_contains($weeklyWriter, '$connection->transaction(function ()')
    && str_contains($weeklyWriter, "'habitual_batch' => \$batch")
    && str_contains($weeklyJs, 'axios.post(form.action, payload')
    && !str_contains($weeklyJs, 'for (const day of pending)'),
    'habitual selections use one SQL transaction and one HTTP request with persisted batch idempotency');
$assert(str_contains($weeklyRender, "in_array(\$coverage, ['ready', 'demo_fixture'], true) ? 'ready' : 'partial'")
    && str_contains($weeklyRender, "'matrixCoverage' => \$errorMessage !== '' ? 'unavailable'"),
    'complete SQL-backed roster reads are marked ready; partial roster and read failure remain distinct');
$createPostStart = strpos($controller, 'public function createScheduleAssignment(): void');
$createPostEnd = strpos($controller, '/** Close an existing assignment', (int) $createPostStart);
$createPost = substr($controller, (int) $createPostStart, (int) $createPostEnd - (int) $createPostStart);
$closePostStart = strpos($controller, 'public function closeScheduleAssignment(): void');
$closePostEnd = strpos($controller, '/** Atomically replace an assignment', (int) $closePostStart);
$closePost = substr($controller, (int) $closePostStart, (int) $closePostEnd - (int) $closePostStart);
$replacePostStart = strpos($controller, 'public function replaceScheduleAssignment(): void');
$replacePostEnd = strpos($controller, '/** Create one immutable version-1 template', (int) $replacePostStart);
$replacePost = substr($controller, (int) $replacePostStart, (int) $replacePostEnd - (int) $replacePostStart);
$assert(str_contains($createPost, "handleM03SqlWrite('create'")
    && str_contains($closePost, "handleM03SqlWrite('close'")
    && str_contains($replacePost, "handleM03SqlWrite('replace'")
    && !str_contains($createPost, 'createShiftAssignment(')
    && !str_contains($closePost, 'closeShiftAssignment(')
    && !str_contains($replacePost, 'replaceShiftAssignment('), 'M03 POST routes use the gated Portal3 SQL writer and cannot fall back to the legacy API writer');
$assert(str_contains($routes, "'/recursos-humanos/checador/programacion-semanal/asignar'")
    && !str_contains($routes, "'/departamento-operativo/recursos-humanos/checador/programacion-semanal/asignar'"), 'POST route is relative to the existing departamento-operativo route group');
$assert(str_contains($roster, "where('estado', 1)")
    && str_contains($roster, 'WorkerWorkplaceAssignmentResolver')
    && !preg_match('/where\([\'\"]id_estacion[\'\"],\s*\$workplaceId/', $roster), 'daily roster uses active Portal3 personnel plus canonical workplace resolution, not legacy station ID equality');
$assert(preg_match('/if \(!\$demoMode && \$requestedWorker !== null[\s\S]{0,600}\$administrativeReadWorkerIds\[\$requestedWorker\] = true;/', $controller) === 1
    && !preg_match('/if \(!\$demoMode && \$requestedWorker !== null\)\s*\{\s*\$canonicalWorkerIds\[\$requestedWorker\] = true;/', $controller),
    'real browser worker filters require an observed event or canonically authorized current roster membership');
$assert(str_contains($access, 'authorizeScheduling(?int $requestedLocalityId, string $action)')
    && str_contains($access, 'ChecadorV2PermissionService::SCHEDULE_READ')
    && str_contains($access, 'ChecadorV2PermissionService::SCHEDULE_EDIT')
    && str_contains($access, 'self::ENCARGADO_PUESTO_ID, self::DIRECCION_OPERACIONES_PUESTO_ID')
    && str_contains($access, "'station_workplaces'")
    && str_contains($access, "getPermiso((int) \$user->id, 'biometricos')"), 'weekly scheduling uses its independent read/edit ACL and station scope while the separate legacy Biométricos ACL remains available');
$assert(str_contains($routes, "'/recursos-humanos/checador/programacion-semanal', Route::auth(['ChecadorController', 'scheduleWeek'])")
    && str_contains($controller, "if (Request::method() === 'GET' && (\$query['schedule_week'] ?? '') === '1')")
    && str_contains($controller, "'schedule-week' => 'Programación de horarios'")
    && str_contains($weeklyView, 'action="/departamento-operativo/recursos-humanos/checador/programacion-semanal"'), 'canonical weekly route and legacy URL compatibility retain the existing authenticated workspace');
$readContextPosition = strpos($weeklyRender, '$reader->authorizeReadContext($currentUser, $workplaceId)');
$currentPeriodPosition = strpos($weeklyRender, 'ChecadorPayrollPeriodService::currentForDate($workplaceId, $today)');
$assert($readContextPosition !== false && $currentPeriodPosition !== false && $readContextPosition < $currentPeriodPosition
    && str_contains($weeklyRender, 'ChecadorPayrollPeriodService::blockIndexForDate($schedulePeriodBlocks, $today)')
    && str_contains($weeklyView, "direction === 'current' && \$isCurrentPeriod"), 'schedule current and historical period links remain behind read access and resolve through the canonical payroll period');
$assert(str_contains($routes, "Route::auth(['ChecadorController', 'createScheduleAssignment'])")
    && str_contains($routeAuth, "['auth', 'csrf', 'dpto-operativo-activo']"), 'individual assignment POST remains behind the existing authentication, CSRF and department-active middleware');
$dailyReadSource = file_get_contents($root . '/app/Services/ChecadorDailyReadService.php') ?: '';
$weeklySqlWriter = file_get_contents($root . '/app/Services/ChecadorWeeklyScheduleSqlWriteService.php') ?: '';
$rangePostStart = strpos($controller, 'public function createTemporaryScheduleRange(): void');
$rangePostEnd = strpos($controller, '    /** Create one immutable version-1 template', (int) $rangePostStart);
$rangePost = $rangePostStart === false || $rangePostEnd === false ? '' : substr($controller, $rangePostStart, $rangePostEnd - $rangePostStart);
$assert(str_contains($weeklyView, 'Crear rol')
    && str_contains($weeklyView, 'Cambiar horario temporalmente')
    && str_contains($weeklyView, 'Conservar descansos habituales')
    && str_contains($controller, 'ChecadorWeeklyScheduleSqlWriteService::enabled()')
    && str_contains($controller, 'createHabitualPattern($user, $input)')
    && str_contains($weeklySqlWriter, '$connection->transaction(')
    && str_contains($weeklySqlWriter, 'createTemporaryRange')
    && str_contains($weeklySqlWriter, 'TEMPORARY_RANGE_CREATE')
    && str_contains($rangePost, 'createTemporaryRange($user, $input)')
    && !str_contains($createPost, 'scheduleApiPostOperationsEnabled()')
    && !str_contains($rangePost, 'scheduleApiPostOperationsEnabled()'),
    'habitual and inclusive temporary-range changes use the authenticated transactional M03 SQL writer');
$roleBatchScript = file_get_contents($root . '/public/assets/js/departamento-operativo/2-recursos-humanos/checador.habitual-role-batch.init.js') ?: '';
$assert(str_contains($roleBatchScript, 'personLine.append(check, name)')
    && str_contains($roleBatchScript, "const editable = row.dataset.roleComplete === 'true' && !loading && !saving")
    && str_contains($roleBatchScript, 'const changedRows = () => Array.from(body.querySelectorAll')
    && str_contains($roleBatchScript, 'const selected = changedRows()')
    && str_contains($roleBatchScript, 'selectedRows().forEach((row) => {')
    && str_contains($roleBatchScript, 'changed.length === 0')
    && str_contains($roleBatchScript, "trigger?.dataset?.roleBatchReview === '1'")
    && str_contains($roleBatchScript, 'globalStartDate.disabled = reviewWasRequested'),
    'role editors remain available individually; checkboxes affect group actions only, and saves contain changed rows');
$assert(str_contains($weeklyView, 'data-change-range-start')
    && str_contains($weeklyView, 'data-change-range-end')
    && !preg_match('/data-change-range-(?:start|end)[^>]*max=/', $weeklyView)
    && str_contains($weeklySqlWriter, 'MAX_TEMPORARY_RANGE_DAYS = 31')
    && str_contains($weeklySqlWriter, 'same_day_not_safe'),
    'temporary range inputs are independent of the displayed payroll period while the server enforces the inclusive limit and same-day block');
$assert(str_contains($view, 'Entrada 1') && str_contains($view, 'Salida 1')
    && str_contains($view, 'Entrada 2') && str_contains($view, 'Salida 2')
    && str_contains($controller, "'segundos_trabajados_totales'")
    && str_contains($controller, "'estado_calculo'")
    && str_contains($controller, "'CALCULATED'")
    && !str_contains($view, 'Crear incidencia'), 'daily attendance remains a four-slot read view and administrative actions stay in their own workspace');

printf("CHECADOR_V8L_ATTENDANCE_WEEKLY: %d PASS / %d FAIL / 0 SKIPPED\n", $passes, $fails);
exit($fails === 0 ? 0 : 1);
