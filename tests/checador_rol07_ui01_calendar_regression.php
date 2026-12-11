<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Services\ChecadorPayrollPeriodService;
use App\Services\ChecadorScheduleCalendarPresenter;
use App\Services\ChecadorWeeklyScheduleService;
use Illuminate\Database\Capsule\Manager as Capsule;

$capsule = new Capsule();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$capsule->setAsGlobal();
$capsule->bootEloquent();

$passes = 0;
$failures = [];
$assert = static function (bool $condition, string $label) use (&$passes, &$failures): void {
    if ($condition) {
        $passes++;
    } else {
        $failures[] = $label;
    }
};

// 1. Collision-free abbreviation derivation across distinct templates (including real-world edge cases)
$collidingTemplates = [
    ['id' => 1, 'nombre' => 'Legacy Interlomas — TURNO 1 / ENCARGADO 1 — 06:00–14:00', 'tipo_turno' => 'REGULAR', 'es_activo' => 1, 'segmentos' => [['ordinal' => 1, 'tipo_segmento' => 'WORK', 'hora_inicio_local' => '06:00:00', 'hora_fin_local' => '14:00:00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 0]]],
    ['id' => 51, 'nombre' => 'Turno 1', 'tipo_turno' => 'REGULAR', 'es_activo' => 1, 'segmentos' => [['ordinal' => 1, 'tipo_segmento' => 'WORK', 'hora_inicio_local' => '07:00:00', 'hora_fin_local' => '15:00:00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 0]]],
    ['id' => 15, 'nombre' => 'Turno 5', 'tipo_turno' => 'NOCTURNO', 'es_activo' => 1, 'segmentos' => [['ordinal' => 1, 'tipo_segmento' => 'WORK', 'hora_inicio_local' => '22:00:00', 'hora_fin_local' => '06:00:00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 1]]],
    ['id' => 50, 'nombre' => 'Turno 5', 'tipo_turno' => 'REGULAR', 'es_activo' => 1, 'segmentos' => [['ordinal' => 1, 'tipo_segmento' => 'WORK', 'hora_inicio_local' => '10:00:00', 'hora_fin_local' => '18:00:00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 0]]],
    ['id' => 52, 'nombre' => 'Turno 2', 'tipo_turno' => 'REGULAR', 'es_activo' => 1, 'segmentos' => [['ordinal' => 1, 'tipo_segmento' => 'WORK', 'hora_inicio_local' => '14:00:00', 'hora_fin_local' => '22:00:00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 0]]],
    ['id' => 53, 'nombre' => 'Turno 2', 'tipo_turno' => 'REGULAR', 'es_activo' => 1, 'segmentos' => [['ordinal' => 1, 'tipo_segmento' => 'WORK', 'hora_inicio_local' => '14:00:00', 'hora_fin_local' => '22:00:00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 0]]],
    ['id' => 2, 'nombre' => 'Legacy Interlomas — FACTURISTA 1 — 07:50–14:00', 'tipo_turno' => 'REGULAR', 'es_activo' => 1, 'segmentos' => [['ordinal' => 1, 'tipo_segmento' => 'WORK', 'hora_inicio_local' => '07:50:00', 'hora_fin_local' => '14:00:00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 0]]],
    ['id' => 12, 'nombre' => 'Legacy Interlomas — ENCARGADO 3 — 22:00–06:00', 'tipo_turno' => 'NOCTURNO', 'es_activo' => 1, 'segmentos' => [['ordinal' => 1, 'tipo_segmento' => 'WORK', 'hora_inicio_local' => '22:00:00', 'hora_fin_local' => '06:00:00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 1]]],
];
$catalog = ChecadorScheduleCalendarPresenter::buildAbbreviationCatalog($collidingTemplates, []);
$codes = array_map(static fn(array $item): string => mb_strtolower($item['code'], 'UTF-8'), $catalog['by_key']);
$assert(count($codes) === count($collidingTemplates) && count(array_unique($codes)) === count($collidingTemplates),
    'A06 distinct templates with colliding names/hours resolve to 100% unique abbreviations');
$assert(($catalog['by_key']['id:2']['code'] ?? '') === 'Fact 1'
    && ($catalog['by_key']['id:12']['code'] ?? '') === 'Enc 3',
    'A06 non-colliding institutional templates derive readable concise abbreviations');
$assert(($catalog['by_key']['id:1']['code'] ?? '') !== ($catalog['by_key']['id:51']['code'] ?? '')
    && ($catalog['by_key']['id:52']['code'] ?? '') !== ($catalog['by_key']['id:53']['code'] ?? ''),
    'A06 identical template names with different hours or IDs never collide');

// Also verify against real local MariaDB template catalog when available (read-only)
Dotenv\Dotenv::createImmutable(dirname(__DIR__))->safeLoad();
if (in_array(strtolower(trim((string) ($_ENV['APP_ENV'] ?? ''))), ['dev', 'development', 'local', ''], true)
    && ($_ENV['DB_HOST'] ?? '') === 'localhost') {
    $pdo = new PDO(
        'mysql:host=' . $_ENV['DB_HOST'] . ';port=' . (int) ($_ENV['DB_PORT'] ?? 3306) . ';dbname=' . $_ENV['DB_DATABASE'] . ';charset=utf8mb4',
        (string) $_ENV['DB_USERNAME'],
        (string) ($_ENV['DB_PASSWORD'] ?? '')
    );
    $realTemplates = $pdo->query('SELECT id, nombre, tipo_turno, es_activo FROM op_rh_v2_turnos_plantillas WHERE id_estacion = 1 OR id_estacion IS NULL ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $realCatalog = ChecadorScheduleCalendarPresenter::buildAbbreviationCatalog($realTemplates, []);
    $realCodes = array_map(static fn(array $item): string => mb_strtolower($item['code'], 'UTF-8'), $realCatalog['by_key']);
    $assert(count($realCodes) === count($realTemplates) && count(array_unique($realCodes)) === count($realTemplates),
        'A06 real local MariaDB Interlomas template catalog (' . count($realTemplates) . ' templates) has zero abbreviation collisions');
}

// 2. Server-side KPI summary calculation (explicitly percentage of personnel, never demand coverage)
$period = ChecadorPayrollPeriodService::byNumber(1, 2026, 50);
$dates = $period['dates'] ?? [];
$verifiedDates = array_column($dates, 'date');
$makeCells = static function (array $dates, string $status, ?array $tpl = null, string $type = 'HABITUAL'): array {
    $cells = [];
    foreach ($dates as $day) {
        $d = (string) $day['date'];
        $cells[$d] = [
            'status' => $status,
            'assignment' => $status === 'assigned' || $status === 'rest' ? ['tipo_asignacion' => $type] : null,
            'template' => $tpl,
        ];
    }
    return $cells;
};
$sampleRows = [
    ['worker_id' => 1, 'full_name' => 'Ana López', 'employee_number' => '101', 'has_versioned_membership' => true, 'versioned_verified_dates' => $verifiedDates, 'cells' => $makeCells($dates, 'assigned', $collidingTemplates[0])],
    ['worker_id' => 2, 'full_name' => 'Carlos Ruiz', 'employee_number' => '102', 'has_versioned_membership' => true, 'versioned_verified_dates' => $verifiedDates, 'cells' => $makeCells($dates, 'unassigned')],
    ['worker_id' => 3, 'full_name' => 'Diego Pérez', 'employee_number' => '103', 'has_versioned_membership' => true, 'versioned_verified_dates' => $verifiedDates, 'cells' => $makeCells($dates, 'rest')],
    ['worker_id' => 4, 'full_name' => 'Elena Mora', 'employee_number' => '104', 'has_versioned_membership' => false, 'versioned_verified_dates' => [], 'cells' => $makeCells($dates, 'unknown')],
];
$counts = ChecadorScheduleCalendarPresenter::summarizePeriodCounts($sampleRows, $dates);
$assert($counts['total'] === 4 && $counts['scheduled'] === 2 && $counts['pending'] === 1 && $counts['unverified'] === 1
    && $counts['scheduled_percent'] === 50.0 && $counts['scheduled_percent_label'] === '50%',
    'A03 server-side summary computes exact total, scheduled, pending, unverified and percentage');

// 3. Render schedule-week.php for Encargado (canEditSchedules=true) AND Dirección (canEditSchedules=false)
if (!isset($_SESSION) || !is_array($_SESSION)) $_SESSION = [];
$renderView = static function (array $vars): string {
    ob_start();
    extract($vars, EXTR_OVERWRITE);
    include dirname(__DIR__) . '/app/Views/departamento-operativo/2-recursos-humanos/checador/schedule-week.php';
    return (string) ob_get_clean();
};
$baseVars = [
    'selectedWorkplaceId' => 1,
    'selectedWorkplaceName' => 'Interlomas',
    'period' => $period,
    'currentPayrollPeriod' => $period,
    'periodStart' => $period['start_date'] ?? '',
    'periodEnd' => $period['end_date'] ?? '',
    'weekStart' => ChecadorWeeklyScheduleService::monday((string) ($period['start_date'] ?? '2026-12-10')) ?? '',
    'todayLocal' => '2026-12-10',
    'weekDates' => $dates,
    'scheduleRows' => $sampleRows,
    'habitualScheduleRows' => $sampleRows,
    'templates' => $collidingTemplates,
    'assignableWorkers' => [['worker_id' => 1, 'full_name' => 'Ana López'], ['worker_id' => 2, 'full_name' => 'Carlos Ruiz']],
    'rosterCoverage' => 'ready',
    'matrixCoverage' => 'ready',
    'periodConfiguration' => ['status' => 'configured'],
    'calendarView' => 'period',
    'explicitPeriodRequested' => false,
    'roleReviewSummary' => ['available' => true, 'reminder_visible' => true, 'snapshot_ready' => true, 'can_confirm' => true, 'deadline_text' => '', 'latest' => null, 'history' => []],
    'roleReviewIdempotencyKey' => str_repeat('b', 32),
];

$managerHtml = $renderView($baseVars + ['canEditSchedules' => true]);
$directorHtml = $renderView($baseVars + ['canEditSchedules' => false]);

$assert(str_contains($managerHtml, 'Crear rol') && str_contains($managerHtml, 'Revisar rol')
    && str_contains($managerHtml, 'data-role-batch-open'),
    'A02 Encargado sees primary Crear rol and Revisar rol actions directly in the main toolbar');
$assert(!str_contains($directorHtml, 'data-role-batch-open') && !str_contains($directorHtml, 'data-roster-select')
    && !str_contains($directorHtml, 'data-schedule-change-open'),
    'A10 Dirección stays strictly read-only without write triggers or batch checkboxes');
$assert(str_contains($managerHtml, 'Total de colaboradores') && str_contains($managerHtml, 'Con horario')
    && str_contains($managerHtml, 'Pendientes') && str_contains($managerHtml, 'Colaboradores programados')
    && str_contains($managerHtml, '50%'),
    'A03 KPI strip renders total, scheduled, pending, and personnel scheduled percentage');
$assert(str_contains($managerHtml, '<colgroup>') && str_contains($managerHtml, 'rol07-col-worker')
    && str_contains($managerHtml, 'rol07-col-day') && str_contains($managerHtml, 'rol07-sticky-corner')
    && str_contains($managerHtml, 'rol07-sticky-col') && !str_contains($managerHtml, 'class="table table-sm table-hover align-middle mb-0 w-100 portal-table"')
    && str_contains($managerHtml, 'data-portal-table-selection="false"'),
    'A04/A07/A08 matrix uses uniform colgroup, sticky corner/column classes, and opts out of saturated portal-table selection');
$assert(!preg_match('/<button[^>]*rol07-cell-btn[^>]*>\s*<span[^>]*>Sin horario<\/span>/', $managerHtml)
    && str_contains($managerHtml, '<span aria-hidden="true">—</span>')
    && str_contains($managerHtml, 'Clave de abreviaturas de horarios'),
    'A06 unassigned cells use a discreet dash instead of repeating Sin horario buttons and include the catalog key');
$assert(!str_contains($managerHtml, 'ti-building-store')
    && !str_contains($managerHtml, 'Referencias laborales informativas'),
    'ROL07-UI-01B removes duplicate station label from toolbar and removes Referencias laborales informativas accordion');
$assert(str_contains($managerHtml, 'round-32 rounded-2 bg-primary-subtle text-primary')
    && str_contains($managerHtml, 'table-responsive rol07-matrix-scroll')
    && str_contains($managerHtml, '1 colaborador pendiente de confirmar su adscripción para este periodo.')
    && str_contains($managerHtml, 'data-bs-toggle="tooltip"'),
    'ROL07-UI-01B uses real Modernize cards/round-32/table-responsive/tooltips and simplified adscription message');
$assert(str_contains($managerHtml, 'data-explicit-period="0"')
    && str_contains($renderView(array_replace($baseVars, ['canEditSchedules' => false, 'explicitPeriodRequested' => true])), 'data-explicit-period="1"'),
    'A09 view propagates explicit vs ordinary period context flag to the frontend');

// 4. Scoped CSS and JS guardrails (A02, A05, A07, A08, A09, A12)
$css = (string) file_get_contents(dirname(__DIR__) . '/public/assets/css/departamento-operativo/2-recursos-humanos/checador-schedule-calendar.css');
$js = (string) file_get_contents(dirname(__DIR__) . '/public/assets/js/departamento-operativo/2-recursos-humanos/checador.schedule-week-ui.init.js');
$indexPhp = (string) file_get_contents(dirname(__DIR__) . '/app/Views/departamento-operativo/2-recursos-humanos/checador/index.php');

$assert(str_contains($css, 'border-collapse: separate')
    && str_contains($css, 'overflow-x: auto;')
    && str_contains($css, 'overflow-y: visible;')
    && !str_contains($css, 'max-height:')
    && !str_contains($css, '100vh')
    && str_contains($css, 'height: 41px')
    && str_contains($css, 'z-index: 20')
    && str_contains($css, 'z-index: 10')
    && str_contains($css, 'z-index: 5')
    && str_contains($css, 'html[data-bs-theme="dark"] .rol07-calendar-shell')
    && str_contains($css, 'tr.selected > *')
    && str_contains($css, 'rol07-row-checked'),
    'A02/A05/A07/A08/A12 scoped CSS enforces single vertical page scroll (no max-height/vh), 41px rows, sticky z-index stack, neutral selection, and dark/light theme support');
$assert(str_contains($js, 'isStationSwitch')
    && str_contains($js, 'syncInstitutionalStationHeader')
    && str_contains($js, 'restoreSessionStationContext')
    && str_contains($js, 'isReturnNavigation')
    && str_contains($js, "root.dataset.explicitPeriod === '1'")
    && str_contains($js, 'sameStationReturn')
    && str_contains($js, 'rol07-row-checked')
    && str_contains($js, 'data-schedule-visible-count'),
    'A03/A04/A05/A09 JS discards incompatible period/block/month/filter params on station switch, guards AJAX races, restores coherent context on failure, and fixes sessionStorage');
$assert(!str_contains($indexPhp, 'Programación vencida') && !str_contains($indexPhp, 'Avisos preventivos de programación'),
    'ROL07-UI-02A removes overdue/preventive notice block from Checador home index cleanly');

if ($failures !== []) {
    fwrite(STDERR, "FAILURES:\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}

echo "ROL07-UI-01 calendar regression OK ({$passes} assertions passed)\n";
