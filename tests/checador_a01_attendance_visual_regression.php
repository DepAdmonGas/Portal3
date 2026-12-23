<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

$passed = 0;
$failed = 0;
$assert = static function (bool $condition, string $label) use (&$passed, &$failed): void {
    if ($condition) {
        $passed++;
        echo "  [OK] {$label}\n";
    } else {
        $failed++;
        echo "  [FAIL] {$label}\n";
    }
};

echo "=== ANTIGRAVITY-A01: Daily & Period Attendance Visual Consolidation Regression ===\n";

$dailyPath = __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/daily-attendance.php';
$weeklyPath = __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/weekly-attendance.php';
$dailyJsPath = __DIR__ . '/../public/assets/js/departamento-operativo/2-recursos-humanos/checador.attendance.datatable.init.js';
$weeklyJsPath = __DIR__ . '/../public/assets/js/departamento-operativo/2-recursos-humanos/checador.weekly-attendance.init.js';

$dailySrc = (string) file_get_contents($dailyPath);
$weeklySrc = (string) file_get_contents($weeklyPath);
$dailyJsSrc = (string) file_get_contents($dailyJsPath);
$weeklyJsSrc = (string) file_get_contents($weeklyJsPath);

// 1. Daily attendance view visual & functional preservation
$assert(
    !str_contains($dailySrc, 'portal-table--selectable')
        && !str_contains($dailySrc, 'style="font-size: .82rem;"')
        && substr_count($dailySrc, 'data-portal-table-selection="false"') >= 4,
    'daily-attendance.php removes portal-table--selectable and inline table font-size, disabling blue selection across all tables'
);
$assert(
    str_contains($dailySrc, 'data-daily-kpi-strip')
        && str_contains($dailySrc, 'data-daily-status-filter-bar')
        && str_contains($dailySrc, 'data-daily-filter-flags='),
    'daily-attendance.php renders real-data KPI summary strip and quick status filter bar'
);
$assert(
    !str_contains($dailySrc, 'Resultado técnico:')
        && str_contains($dailySrc, 'Puntualidad')
        && str_contains($dailySrc, 'btn-close btn-close-white')
        && str_contains($dailySrc, 'bg-success text-white')
        && str_contains($dailySrc, 'bg-danger-subtle text-danger'),
    'daily-attendance.php replaces technical jargon in detail modal, adds header close button, and aligns badges and modal close with Portal3'
);
$assert(
    str_contains($dailyJsSrc, '__portal3DailyStatusFilterRegistered')
        && str_contains($dailyJsSrc, 'data-daily-status-filter')
        && !str_contains($dailyJsSrc, "classList.toggle('selected'"),
    'checador.attendance.datatable.init.js implements scoped status filtering and removes blue row selection toggling'
);

// 2. Weekly/period attendance view visual & functional preservation
$assert(
    !str_contains($weeklySrc, 'style=')
        && str_contains($weeklySrc, 'data-weekly-summary')
        && str_contains($weeklySrc, 'id="weekly-status-filter"')
        && str_contains($weeklySrc, 'data-weekly-row-flags='),
    'weekly-attendance.php adds real-data period summary strip and status filter with zero inline styles'
);
$assert(
    !str_contains($weeklySrc, "detail.workplace_name + ' · ' + detail.dateLabel")
        && str_contains($weeklySrc, "'Detalle de jornada · ' + detail.dateLabel"),
    'weekly-attendance.php detail modal avoids repeating station name in header subtitle'
);
$assert(
    str_contains($weeklyJsSrc, '__portal3WeeklyStatusFilterRegistered')
        && str_contains($weeklyJsSrc, 'statusFilter:')
        && str_contains($weeklyJsSrc, '[data-weekly-summary]')
        && str_contains($weeklyJsSrc, "OFFICIAL_MISSION: 'Comisión oficial'"),
    'checador.weekly-attendance.init.js wires scoped status filter, syncs period summary on AJAX, and harmonizes historical label'
);

// 3. Render daily-attendance.php in empty / error states to confirm ZERO fake KPI cards
$selectedWorkplaceId = 1;
$selectedWorkplaceName = 'Interlomas';
$selectedDate = '2026-12-15';
$attendanceRows = [];
$state = 'error';
$stateMessage = 'Fuente temporalmente no disponible.';
$attendanceCoverage = ['complete' => false];
ob_start();
require $dailyPath;
$dailyErrorHtml = (string) ob_get_clean();
$assert(
    !str_contains($dailyErrorHtml, 'data-daily-kpi-strip')
        && !str_contains($dailyErrorHtml, 'data-daily-status-filter-bar'),
    'daily-attendance.php omits KPI strip and filter bar when operational state is not success (no fake zeros)'
);

// 4. Render daily-attendance.php with real operational rows to confirm KPI counts & flags
$attendanceRows = [
    [
        'worker_id' => 101,
        'full_name' => 'Ana Pérez López',
        'employee_number' => '1001',
        'status' => 'evaluated',
        'p1_status' => 'EXACT_PAIR',
        'p2_status' => 'CALCULATED',
        'worked_seconds' => 28800,
        'incidence_count' => 0,
        'schedule' => ['estado_jornada' => 'SCHEDULED', 'nombre' => 'Matutino', 'horario_local' => ['segmentos' => [
            ['tipo_segmento' => 'WORK', 'hora_inicio_local' => '06:00', 'hora_fin_local' => '14:00'],
        ]]],
        'slots' => [
            'ENTRY:1' => ['event' => ['event_uuid' => 'evt-1', 'ocurrido_at_utc' => '2026-12-15 12:00:00', 'metodo_captura' => 'BIOMETRIC', 'processing_status' => 'RECEIVED'], 'time_local' => ['date' => '2026-12-15', 'time' => '06:00', 'time_seconds' => '06:00:00', 'utc' => '2026-12-15 12:00:00']],
            'EXIT:1' => ['event' => ['event_uuid' => 'evt-2', 'ocurrido_at_utc' => '2026-12-15 20:00:00', 'metodo_captura' => 'BIOMETRIC', 'processing_status' => 'RECEIVED'], 'time_local' => ['date' => '2026-12-15', 'time' => '14:00', 'time_seconds' => '14:00:00', 'utc' => '2026-12-15 20:00:00']],
        ],
        'additional_events' => [],
    ],
    [
        'worker_id' => 102,
        'full_name' => 'Carlos Ruiz Gómez',
        'employee_number' => '1002',
        'status' => 'incomplete',
        'p1_status' => 'PENDING_SYNC_COMPLETION',
        'p2_status' => 'PENDING_SYNC',
        'worked_seconds' => null,
        'automatic_lateness' => ['status' => 'PROVISIONAL', 'provisional_indicator' => 'POSIBLE_RETARDO'],
        'incidence_count' => 1,
        'schedule' => ['estado_jornada' => 'SCHEDULED', 'nombre' => 'Vespertino', 'horario_local' => ['segmentos' => [
            ['tipo_segmento' => 'WORK', 'hora_inicio_local' => '14:00', 'hora_fin_local' => '22:00'],
        ]]],
        'slots' => [
            'ENTRY:1' => ['event' => ['event_uuid' => 'evt-3', 'ocurrido_at_utc' => '2026-12-15 20:18:00', 'metodo_captura' => 'BIOMETRIC', 'processing_status' => 'RECEIVED'], 'time_local' => ['date' => '2026-12-15', 'time' => '14:18', 'time_seconds' => '14:18:00', 'utc' => '2026-12-15 20:18:00']],
        ],
        'additional_events' => [],
    ],
];
$state = 'success';
$stateMessage = '';
$m01SqlReadSuccessful = true;
$attendanceCoverage = ['complete' => true];
$administrativeIncidences = [101 => [], 102 => [['category' => 'PERMISSION', 'current_status' => 'ACTIVE', 'current_revision' => 1, 'reason' => 'Trámite personal', 'date_range' => ['start_date' => '2026-12-15', 'end_date' => '2026-12-15']]]];
ob_start();
require $dailyPath;
$dailySuccessHtml = (string) ob_get_clean();
$assert(
    str_contains($dailySuccessHtml, 'data-daily-kpi-strip')
        && str_contains($dailySuccessHtml, 'Personal en consulta')
        && str_contains($dailySuccessHtml, 'Retardos y alertas')
        && str_contains($dailySuccessHtml, 'data-daily-filter-flags="has_marks alerts provisional incidences"')
        && str_contains($dailySuccessHtml, 'Detalle de jornada · 15 de diciembre de 2026'),
    'daily-attendance.php renders accurate KPIs, row filter flags, and natural Spanish modal date without repeating station name'
);

// 5. Render weekly-attendance.php empty state (no fake KPI strip)
$capsule = new \Illuminate\Database\Capsule\Manager();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$capsule->setAsGlobal();
$capsule->bootEloquent();
$weekStart = '2026-12-07';
$weekDates = \App\Services\ChecadorWeeklyScheduleService::dates($weekStart);
$weeklyRows = [];
$todayLocal = '2026-12-15';
$period = ['type' => 'week', 'label' => 'Semana', 'number' => 50, 'year' => 2026, 'start_date' => '2026-12-07', 'end_date' => '2026-12-13'];
ob_start();
require $weeklyPath;
$weeklyEmptyHtml = (string) ob_get_clean();
$assert(
    !str_contains($weeklyEmptyHtml, 'Colaboradores en periodo')
        && str_contains($weeklyEmptyHtml, 'id="weekly-status-filter"'),
    'weekly-attendance.php omits KPI cards when no rows exist while keeping status filter available'
);

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
