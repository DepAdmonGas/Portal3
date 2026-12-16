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

echo "=== CHECADOR UX-02: Daily Operations Design Regression ===\n";

$dailySrc = (string) file_get_contents(__DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/daily-attendance.php');
$weeklySrc = (string) file_get_contents(__DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/weekly-attendance.php');
$journeysSrc = (string) file_get_contents(__DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/workspace-journeys.php');
$incidencesSrc = (string) file_get_contents(__DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/workspace-incidences.php');

// 1. Asistencia del día (daily-attendance.php)
$assert(
    str_contains($dailySrc, 'data-portal-table-selection="false"')
        && str_contains($dailySrc, '#container table > tbody > tr.selected > *'),
    'daily-attendance.php disables saturated blue row selection for both global and DataTables handlers'
);
$assert(
    str_contains($dailySrc, 'header class="card border shadow-sm mb-3"')
        && str_contains($dailySrc, 'Volver a Checador')
        && str_contains($dailySrc, 'btn btn-sm btn-light border text-body fw-semibold')
        && str_contains($dailySrc, 'id="checador-search-modal-toggle"'),
    'daily-attendance.php uses compact UX-01 toolbar card with Volver a Checador and Buscar'
);
$assert(
    str_contains($dailySrc, 'modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable')
        && str_contains($dailySrc, '<form class="modal-content" id="checador-filter-form"')
        && str_contains($dailySrc, 'modal-dialog modal-dialog-scrollable modal-xl'),
    'daily-attendance.php makes both search and detail modals scrollable with pinned footers'
);

// 2. Asistencia por periodo (weekly-attendance.php)
$assert(
    !str_contains($weeklySrc, 'style=')
        && substr_count($weeklySrc, 'data-portal-table-selection="false"') >= 2,
    'weekly-attendance.php disables blue row selection on both main and modal tables without inline styles'
);
$assert(
    str_contains($weeklySrc, 'btn btn-outline-primary btn-sm fw-semibold')
        && str_contains($weeklySrc, 'btn bg-body-tertiary border text-body btn-sm fw-semibold')
        && str_contains($weeklySrc, 'Volver a Checador')
        && !str_contains($weeklySrc, 'btn-outline-secondary')
        && !str_contains($weeklySrc, 'btn bg-danger-subtle text-danger'),
    'weekly-attendance.php homologates period navigation, back navigation, and modal close buttons with UX-01'
);
$assert(
    str_contains($weeklySrc, 'modal-dialog-centered modal-dialog-scrollable modal-lg')
        && str_contains($weeklySrc, 'ti-calendar-off'),
    'weekly-attendance.php uses centered scrollable modal and UX-01 empty state'
);

// 3. Jornadas laborales (workspace-journeys.php)
preg_match_all('/<table\b[^>]*>/i', $journeysSrc, $journeyTables);
$journeyTableTags = $journeyTables[0] ?? [];
$allJourneyTablesOptedOut = $journeyTableTags !== [];
foreach ($journeyTableTags as $tag) {
    if (!str_contains($tag, 'data-portal-table-selection="false"')) {
        $allJourneyTablesOptedOut = false;
        break;
    }
}
$assert(
    $allJourneyTablesOptedOut,
    'All ' . count($journeyTableTags) . ' tables in workspace-journeys.php disable blue row selection'
);
$assert(
    str_contains($journeysSrc, 'header class="card border shadow-sm mb-3"')
        && str_contains($journeysSrc, 'Volver a Checador')
        && str_contains($journeysSrc, 'id="journey-search-toggle"')
        && str_contains($journeysSrc, 'ti-clock-off'),
    'workspace-journeys.php uses compact UX-01 toolbar card without repeating station name and UX-01 empty state'
);
$assert(
    str_contains($journeysSrc, 'modal-dialog modal-dialog-centered modal-dialog-scrollable')
        && str_contains($journeysSrc, '<form class="modal-content" method="post" action="/departamento-operativo/recursos-humanos/checador/jornadas" data-journey-filter-form>')
        && str_contains($journeysSrc, 'modal-dialog modal-dialog-centered modal-dialog-scrollable modal-xl')
        && substr_count($journeysSrc, 'class="modal-footer') >= 2,
    'workspace-journeys.php makes search and detail modals scrollable with permanently accessible footers'
);

// 4. Incidencias (workspace-incidences.php)
$assert(
    !str_contains($incidencesSrc, '<style')
        && str_contains($incidencesSrc, 'data-portal-table-selection="false"')
        && !preg_match('/>[^<]*Localidad[^<]*</i', $incidencesSrc)
        && !preg_match('/>[^<]*UTC[^<]*</i', $incidencesSrc),
    'workspace-incidences.php disables blue row selection with zero <style> tags and preserves clean Mexican Spanish terminology'
);
$assert(
    str_contains($incidencesSrc, 'class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2"')
        && !str_contains($incidencesSrc, 'card-header bg-primary')
        && !str_contains($incidencesSrc, 'id="m06-incidence-options"')
        && str_contains($incidencesSrc, 'Volver a Checador')
        && str_contains($incidencesSrc, 'Volver a Asistencia del día')
        && str_contains($incidencesSrc, 'btn btn-sm bg-primary-subtle text-primary'),
    'workspace-incidences.php uses neutral Portal3 card header with single contextual back action and no duplicate options dropdown'
);
$assert(
    substr_count($incidencesSrc, 'modal-dialog-scrollable') === 4
        && substr_count($incidencesSrc, 'class="modal-content d-flex flex-column overflow-hidden mh-100"') === 3
        && substr_count($incidencesSrc, 'class="modal-footer') === 4,
    'All 4 modals in workspace-incidences.php are scrollable with fixed footers (detail, action, search, create)'
);

// 5. All 4 views preserve dark mode semantic surfaces (bg-body-tertiary / text-body-secondary)
foreach ([
    'daily-attendance.php' => $dailySrc,
    'weekly-attendance.php' => $weeklySrc,
    'workspace-journeys.php' => $journeysSrc,
    'workspace-incidences.php' => $incidencesSrc,
] as $fileName => $src) {
    $assert(
        str_contains($src, 'bg-body-tertiary') && str_contains($src, 'text-body-secondary'),
        "{$fileName} uses Bootstrap 5.3 dark/light semantic tokens"
    );
}

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
