<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

$viewPath = __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/daily-attendance.php';
$controllerSource = file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php') ?: '';
$routesSource = file_get_contents(__DIR__ . '/../routes/web.php') ?: '';
$dashboardWorkspaceStart = strpos($controllerSource, 'private function renderDashboardWorkspace');
$configurationMethodStart = strpos($controllerSource, 'public function configuration(): void');
$dashboardWorkspaceSource = $dashboardWorkspaceStart !== false && $configurationMethodStart !== false
    ? substr($controllerSource, $dashboardWorkspaceStart, $configurationMethodStart - $dashboardWorkspaceStart)
    : '';
$attendanceDataTableSource = file_get_contents(__DIR__ . '/../public/assets/js/departamento-operativo/2-recursos-humanos/checador.attendance.datatable.init.js') ?: '';
$portalTableStyles = file_get_contents(__DIR__ . '/../public/assets/css/portal-tables.css') ?: '';
$dataTablesRuntime = file_get_contents(__DIR__ . '/../public/assets/libs/datatables.net/js/jquery.dataTables.min.js') ?: '';
$render = static function (array $vars) use ($viewPath): string {
    extract($vars, EXTR_SKIP);
    ob_start();
    require $viewPath;
    return (string) ob_get_clean();
};
$assertions = 0;
$failures = 0;
$assert = static function (bool $condition, string $label) use (&$assertions, &$failures): void {
    echo ($condition ? 'PASS ' : 'FAIL ') . $label . "\n";
    $assertions++;
    if (!$condition) $failures++;
};
$mainRowCellTexts = static function (string $markup, int $workerId): array {
    $rowMatch = [];
    preg_match('/<tr data-worker-id="' . preg_quote((string) $workerId, '/') . '"[^>]*>([\\s\\S]*?)<\\/tr>/', $markup, $rowMatch);
    $cellMatches = [];
    preg_match_all('/<td(?:\\s[^>]*)?>([\\s\\S]*?)<\\/td>/', $rowMatch[1] ?? '', $cellMatches);
    return array_map(static fn(string $cell): string => trim(preg_replace('/\\s+/u', ' ', html_entity_decode(strip_tags($cell), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? ''), $cellMatches[1] ?? []);
};
$statusCellsContainOnlyBadge = static function (string $markup): bool {
    $rows = [];
    preg_match_all('/<tr data-worker-id="\\d+"[^>]*>([\\s\\S]*?)<\\/tr>/', $markup, $rows);
    foreach ($rows[1] ?? [] as $row) {
        $cells = [];
        preg_match_all('/<td(?:\\s[^>]*)?>([\\s\\S]*?)<\\/td>/', $row, $cells);
        $statusCell = $cells[1][5] ?? null;
        if (!is_string($statusCell) || !str_contains($cells[0][5] ?? '', 'align-middle')) return false;
        $badges = [];
        preg_match_all('/<span\\b[^>]*class="[^"]*checador-attendance-status-badge[^"]*"[^>]*>[\\s\\S]*?<\\/span>/su', $statusCell, $badges);
        if (count($badges[0] ?? []) !== 1 || trim(str_replace($badges[0][0], '', $statusCell)) !== '') return false;
    }
    return ($rows[0] ?? []) !== [];
};

$event = static function (string $uuid, string $time, string $role, ?int $ordinal, string $status = 'RECEIVED'): array {
    return [
        'event_uuid' => $uuid,
        'id_dispositivo' => 2,
        'metodo_captura' => 'BIOMETRIC',
        'estado_procesamiento' => $status,
        'ocurrido_at_utc' => $time,
        'pairing_role' => $role,
        'segment_ordinal' => $ordinal,
        'integrity' => ['status' => 'UNVERIFIABLE'],
    ];
};
$entry = $event('EVENT-ENTRY-1', '2026-10-23T14:00:00Z', 'ENTRY', 1);
$exit = $event('EVENT-EXIT-1', '2026-10-23T18:00:00Z', 'EXIT', 1);
$surplus = $event('EVENT-SURPLUS', '2026-10-23T19:00:00Z', 'SURPLUS', 1);
$unmatched = $event('EVENT-UNMATCHED', '2026-10-23T20:00:00Z', 'UNMATCHED', null, 'PENDING_MATCH');
$surplus['local_time'] = ['date' => '2026-10-23', 'time' => '19:06', 'utc' => $surplus['ocurrido_at_utc']];
$unmatched['local_time'] = ['date' => '2026-10-23', 'time' => '20:11', 'utc' => $unmatched['ocurrido_at_utc']];
$row = [
    'worker_id' => 900001,
    'full_name' => 'Ana García',
    'employee_number' => 'EMP-009',
    'status' => 'classification_pending',
    'schedule' => [
        'estado_jornada' => 'SCHEDULED',
        'horario_local' => ['segmentos' => [[
            'tipo_segmento' => 'WORK', 'ordinal' => 1,
            'hora_inicio_local' => '08:00:00', 'hora_fin_local' => '17:00:00', 'dia_offset_fin' => 0,
        ]]],
    ],
    'slots' => [
        'ENTRY:1' => ['event' => $entry, 'time_local' => ['date' => '2026-10-23', 'time' => '08:00', 'utc' => $entry['ocurrido_at_utc']], 'ambiguous' => false],
        'EXIT:1' => ['event' => $exit, 'time_local' => ['date' => '2026-10-23', 'time' => '12:00', 'utc' => $exit['ocurrido_at_utc']], 'ambiguous' => false],
        'ENTRY:2' => ['event' => null, 'time_local' => null, 'ambiguous' => false],
        'EXIT:2' => ['event' => null, 'time_local' => null, 'ambiguous' => false],
    ],
    'additional_events' => [$surplus, $unmatched],
    'incidence_count' => 1,
];
$vars = [
    'selectedWorkplaceId' => 14,
    'selectedWorkplaceName' => 'Estación & centro',
    'selectedWorkplaceKind' => 'Estación',
    'selectedDate' => '2026-10-23',
    'selectedWorkerId' => null,
    'snapshotRef' => 'snapshot/ref-1',
    'dashboardHref' => '/departamento-operativo/recursos-humanos/checador?workplace_id=14',
    'demoMode' => true,
    'state' => 'success',
    'attendanceCoverage' => ['complete' => true],
    'attendanceRows' => [$row],
    'workerSelectOptions' => [[
        'worker_id' => 900001,
        'full_name' => 'Ana García',
        'employee_number' => 'EMP-009',
    ]],
    'administrativeIncidences' => [900001 => [[
        'category' => 'PERMISSION',
        'date_range' => ['start_date' => '2026-10-23', 'end_date' => '2026-10-23'],
        'current_status' => 'ACTIVE',
        'current_revision' => 1,
        'uuid_incidencia' => 'INCIDENCE-001',
    ]]],
    'administrativeErrors' => [],
    'incidenceCreateAllowed' => false,
    'incidenceCreateKeys' => [],
];
$html = $render($vars);
$idMatches = [];
preg_match_all('/\bid="([^"]+)"/', $html, $idMatches);
$renderedIds = array_count_values($idMatches[1] ?? []);

preg_match('/<table\b(?=[^>]*\bid="checador-daily-attendance-table")[^>]*>[\s\S]*?<\/table>/u', $html, $tableMatch);
$mainTable = $tableMatch[0] ?? '';
preg_match_all('/<th scope="col"[^>]*>/', $mainTable, $columnMatches);
$assert(count($columnMatches[0] ?? []) === 9, 'daily table exposes the nine operational columns without repeating date');
$assert(preg_match('/<thead>[\s\S]*?<\/thead>/', $mainTable, $mainHeadMatch) === 1
    && trim(preg_replace('/\s+/u', ' ', strip_tags($mainHeadMatch[0]))) === 'Nombre completo Horario efectivo Entrada Salida a comida Regreso Salida Estado Incidencias Acciones',
    'daily table keeps the owner-approved nine-column order and labels');
$assert(str_contains($html, '<h1 class="visually-hidden">Asistencia del día</h1>')
    && str_contains($html, 'Estación:') && str_contains($html, 'Estación &amp; centro')
    && str_contains($html, '23 de octubre de 2026')
    && str_contains($html, 'ti-building-store') && str_contains($html, 'ti-calendar')
    && str_contains($html, 'id="checador-search-modal-toggle"')
    && !str_contains($html, 'Regresar a Checador'), 'compact header restores the prior station/date presentation and primary search action');
$assert(str_contains($html, 'data-bs-target="#checador-filter-modal"')
    && str_contains($html, 'id="checador-filter-modal"')
    && str_contains($html, 'modal-header bg-primary')
    && str_contains($html, 'modal-title text-white')
    && str_contains($html, 'Búsqueda avanzada')
    && str_contains($html, 'id="date" name="date" type="date"')
    && str_contains($html, 'id="worker_id" name="worker_id" class="form-select"')
    && str_contains($html, 'select2-modal-field is-select2-pending')
    && str_contains($html, '<option value="900001">Ana García</option>')
    && str_contains($html, 'data-checador-ajax')
    && !str_contains($html, 'name="workplace_id"')
    && str_contains($html, 'data-checador-search-action="search"')
    && str_contains($html, 'ti ti-x me-1')
    && str_contains($html, 'Cancelar') && str_contains($html, 'Buscar')
    && !str_contains($html, 'Limpiar filtros'), 'filter modal retains only Cancel and Search, with server-derived station scope');
$assert(count(array_filter($renderedIds, static fn(int $count): bool => $count > 1)) === 0
    && str_contains($mainTable, 'portal-table')
    && !str_contains($mainTable, 'style="font-size: .82rem;"'), 'rendered daily view has unique control IDs and institutional table styling without inline typography');
$assert(str_contains($mainTable, 'Ana García')
    && str_contains($mainTable, '<span class="small text-body-secondary">No. EMP-009</span>')
    && strpos($mainTable, 'Ana García') < strpos($mainTable, 'No. EMP-009')
    && str_contains($mainTable, '08:00') && str_contains($mainTable, '>Entrada</th>')
    && str_contains($mainTable, 'Salida a comida') && str_contains($mainTable, '>Regreso</th>') && str_contains($mainTable, '>Salida</th>')
    && str_contains($mainTable, 'Horario efectivo') && str_contains($mainTable, 'Estado'), 'main row shows the requested names and attendance columns');
$singleVars = $vars;
$singleVars['attendanceRows'][0]['schedule']['horario_local']['segmentos'][0]['tipo_segmento'] = 'WORK';
$singleVars['attendanceRows'][0]['schedule']['horario_local']['segmentos'][0]['ordinal'] = 1;
$singleHtml = $render($singleVars);
preg_match('/<tr data-worker-id="900001"[^>]*>([\s\S]*?)<\/tr>/', $singleHtml, $singleRow);
preg_match_all('/<td(?:\s[^>]*)?>([\s\S]*?)<\/td>/', $singleRow[1] ?? '', $singleCells);
$assert(str_contains($singleCells[1][1] ?? '', '08:00') && !str_contains($singleCells[1][2] ?? '', '12:00')
    && !str_contains($singleCells[1][3] ?? '', '12:00') && str_contains($singleCells[1][4] ?? '', '12:00'),
    'a single persisted work segment places its exit in the final column, not lunch');
$splitVars = $singleVars;
$splitVars['attendanceRows'][0]['schedule']['horario_local']['segmentos'][] = [
    'ordinal' => 2, 'tipo_segmento' => 'WORK', 'hora_inicio_local' => '13:00:00', 'hora_fin_local' => '17:00:00', 'dia_offset_fin' => 0,
];
$splitVars['attendanceRows'][0]['slots']['ENTRY:2'] = ['event' => $entry, 'time_local' => ['date' => '2026-10-23', 'time' => '13:00'], 'ambiguous' => false];
$splitVars['attendanceRows'][0]['slots']['EXIT:2'] = ['event' => $exit, 'time_local' => ['date' => '2026-10-23', 'time' => '17:00'], 'ambiguous' => false];
$splitHtml = $render($splitVars);
$splitCellTexts = $mainRowCellTexts($splitHtml, 900001);
$assert(array_slice($splitCellTexts, 1, 4) === ['08:00', '12:00', '13:00', '17:00'],
    'two persisted work segments retain their exact associations in the four existing punch columns');
$assert(str_contains($mainTable, 'Pendiente de clasificación')
    && !str_contains($mainTable, 'Marcaciones observadas: 19:06, 20:11')
    && str_contains($html, '19:06') && str_contains($html, '20:11'),
    'unclassified events remain in detail without repetitive times in the main status');
$assert(str_contains($mainTable, 'badge checador-attendance-status-badge rounded-pill fw-semibold d-inline-flex align-items-center gap-1 bg-info text-white')
    && str_contains($mainTable, 'badge rounded-pill bg-primary text-white fw-semibold px-2">1</span>')
    && !str_contains($mainTable, 'text-bg-light')
    && str_contains($mainTable, 'checador-attendance-status-badge')
    && str_contains($mainTable, 'data-portal-table-selection="false"')
    && !str_contains($attendanceDataTableSource, 'click.portal3AttendanceSelection'),
    'status uses institutional badge utilities and the approved table does not toggle blue row selection');
$zeroIncidenceVars = $vars;
$zeroIncidenceVars['attendanceRows'][0]['incidence_count'] = 0;
$zeroIncidenceHtml = $render($zeroIncidenceVars);
$assert(preg_match('/<span class="badge rounded-pill bg-secondary text-white fw-normal px-2">0<\/span>/', $zeroIncidenceHtml) === 1,
    'zero incidences use the neutral institutional counter');
$assert(str_contains($portalTableStyles, 'table.table#checador-daily-attendance-table > tbody > tr.selected .checador-attendance-status-badge .ti')
    && str_contains($portalTableStyles, '-webkit-text-fill-color: var(--bs-emphasis-color) !important;'),
    'selected M01 status badge and icon retain the theme emphasis color');
$noObservedVars = $vars;
$noObservedVars['attendanceRows'][0]['slots'] = array_fill_keys(['ENTRY:1', 'EXIT:1', 'ENTRY:2', 'EXIT:2'], ['event' => null, 'time_local' => null, 'ambiguous' => false]);
$noObservedVars['attendanceRows'][0]['additional_events'] = [];
$noObservedVars['attendanceRows'][0]['first_observed_event'] = null;
$noObservedVars['attendanceRows'][0]['observed_count'] = 0;
$noObservedVars['attendanceRows'][0]['status'] = 'no_observed_event';
$noObservedVars['attendanceRows'][0]['journey_message'] = 'Jornada pendiente de evaluación.';
$noObservedHtml = $render($noObservedVars);
preg_match('/<table[^>]*id="checador-daily-attendance-table"[^>]*>([\s\S]*?)<\/table>/', $noObservedHtml, $noObservedTable);
$assert(str_contains($noObservedTable[0] ?? '', 'bg-secondary text-white') && str_contains($noObservedTable[0] ?? '', 'Sin marcación')
    && !str_contains($noObservedTable[0] ?? '', 'Jornada pendiente de evaluación.'),
    'neutral attendance uses a single concise badge');
$notEvaluatedVars = $vars;
$notEvaluatedVars['attendanceRows'][0]['slots'] = array_fill_keys(['ENTRY:1', 'EXIT:1', 'ENTRY:2', 'EXIT:2'], ['event' => null, 'time_local' => null, 'ambiguous' => false]);
$notEvaluatedVars['attendanceRows'][0]['additional_events'] = [];
$notEvaluatedVars['attendanceRows'][0]['first_observed_event'] = null;
$notEvaluatedVars['attendanceRows'][0]['observed_count'] = 0;
$notEvaluatedVars['attendanceRows'][0]['status'] = 'journey_not_evaluated';
$notEvaluatedHtml = $render($notEvaluatedVars);
$assert(str_contains($notEvaluatedHtml, 'bg-info text-white') && str_contains($notEvaluatedHtml, 'Pendiente de evaluación'),
    'persisted journey-not-evaluated status uses the requested neutral label');
$pendingCalculationVars = $vars;
$pendingCalculationVars['attendanceRows'][0] = \App\Services\ChecadorAttendanceProjection::workerRow(
    ['worker_id' => 900001, 'full_name' => 'Ana García', 'employee_number' => 'EMP-009'], [],
    ['pairing_current_status' => 'ready', 'p1_status' => 'EXACT_PAIR', 'p2_status' => null],
    'America/Mexico_City'
);
$pendingCalculationHtml = $render($pendingCalculationVars);
$assert(str_contains($pendingCalculationHtml, 'Evaluación pendiente')
    && str_contains($pendingCalculationHtml, 'badge checador-attendance-status-badge')
    && str_contains($pendingCalculationHtml, 'bg-info text-white'),
    'effective P1 without a matching P2 uses the existing neutral pending badge');
$detailFooter = '';
if (preg_match('/<div class="modal-footer\b[^\"]*">([\s\S]*?)<\/div>\s*<\/div>\s*<\/div>\s*<\/div>/', $html, $footerMatches) === 1) {
    $detailFooter = $footerMatches[1];
}
$closePosition = strpos($detailFooter, 'Cerrar');
$assert($detailFooter !== '' && $closePosition !== false
    && str_contains($detailFooter, 'btn bg-danger-subtle text-danger')
    && str_contains($detailFooter, 'ti ti-x me-1')
    && !str_contains($detailFooter, 'Ver incidencias')
    && substr_count($detailFooter, 'data-bs-dismiss="modal"') === 1
    && str_contains($html, 'modal-footer justify-content-end')
    && str_contains($html, 'modal-header bg-primary')
    && str_contains($html, 'btn-close btn-close-white'),
    'detail modal keeps one right-aligned close action and the approved header close control');
$p1PendingVars = $vars;
$p1PendingVars['attendanceRows'][0]['status'] = 'incomplete';
$p1PendingVars['attendanceRows'][0]['journey_message'] = 'P1: completitud de sincronización pendiente · P2: cálculo persistido';
$p1PendingHtml = $render($p1PendingVars);
preg_match('/<table\b(?=[^>]*\bid="checador-daily-attendance-table")[^>]*>[\s\S]*?<\/table>/u', $p1PendingHtml, $p1PendingTableMatch);
$p1PendingTable = $p1PendingTableMatch[0] ?? '';
$assert(str_contains($p1PendingTable, 'Información insuficiente')
    && !str_contains($p1PendingTable, 'completitud de sincronización pendiente'),
    'partial results retain a neutral status without a redundant technical message');
$partialVars = $vars;
$partialVars['selectedDate'] = '2026-11-27';
$partialVars['attendanceRows'][0] = \App\Services\ChecadorAttendanceProjection::workerRow(
    ['worker_id' => 565, 'full_name' => 'Colaborador de prueba'], [],
    ['p1_status' => 'PENDING_SYNC_COMPLETION', 'p2_status' => 'PENDING_SYNC', 'pairing_current_status' => 'ready',
        'persisted_pairing_events' => [['event_uuid' => 'fixture-entry-22', 'pairing_role' => 'ENTRY', 'segment_ordinal' => 1,
            'ocurrido_at_utc' => '2026-11-27 16:57:04']]], 'America/Mexico_City');
$partialVars['attendanceRows'][0]['p2_status'] = 'PENDING_SYNC';
$partialVars['attendanceRows'][0]['p1_status'] = 'PENDING_SYNC_COMPLETION';
$partialVars['attendanceRows'][0]['journey_message'] = 'P1: completitud de sincronización pendiente';
$partialHtml = $render($partialVars);
preg_match('/<table[^>]*id="checador-daily-attendance-table"[^>]*>([\s\S]*?)<\/table>/', $partialHtml, $partialTable);
$assert(str_contains($partialTable[0] ?? '', '10:57') && str_contains($partialTable[0] ?? '', 'Salida pendiente')
    && !str_contains($partialTable[0] ?? '', 'Jornada pendiente de evaluación')
    && !str_contains($partialTable[0] ?? '', 'Marcación observada:'),
    'persisted partial ENTRY renders local time with a single provisional status');
$assert(str_contains($partialHtml, '10:57:04') && str_contains($partialTable[0] ?? '', 'Salida pendiente')
    && !str_contains($partialTable[0] ?? '', 'Salida pendiente · provisional')
    && !str_contains($partialHtml, 'Resultado provisional')
    && !str_contains($partialTable[0] ?? '', '10:57:04'), 'modal shows recorded seconds and provisional status while compact slots keep HH:mm');

$latenessVars = $vars;
$latenessVars['attendanceRows'][0]['status'] = 'evaluated';
$latenessVars['attendanceRows'][0]['recognized_attendance'] = 'entry_exit_recorded';
$latenessVars['attendanceRows'][0]['p1_status'] = 'EXACT_PAIR';
$latenessVars['attendanceRows'][0]['p2_status'] = 'CALCULATED';
$latenessVars['attendanceRows'][0]['automatic_lateness'] = [
    'availability' => 'available', 'status' => 'RETARDO', 'provisional_indicator' => null,
    'tolerance_seconds' => 1200, 'delta_seconds' => 1800,
    'scheduled_start_utc' => '2026-10-23 14:00:00', 'entry_occurred_at_utc' => '2026-10-23 14:30:00',
    'timezone' => 'America/Mexico_City', 'policy_version' => '7', 'policy_effective_from' => '2026-01-01',
    'justified' => false, 'justification_available' => true,
];
$latenessHtml = $render($latenessVars);
preg_match('/<tr data-worker-id="900001"[^>]*>([\\s\\S]*?)<\\/tr>/', $latenessHtml, $latenessRow);
$latenessBadge = [];
preg_match('/<span\\b[^>]*class="[^"]*checador-attendance-status-badge[^"]*"[^>]*>(.*?)<\\/span>/su', $latenessRow[1] ?? '', $latenessBadge);
$latenessBadgeText = trim(preg_replace('/\\s+/u', ' ', strip_tags($latenessBadge[1] ?? '')) ?? '');
$assert($latenessBadgeText === 'Retardo'
    && !str_contains($latenessRow[1] ?? '', 'Puntualidad:')
    && !str_contains($latenessRow[1] ?? '', 'Falta registrada')
    && substr_count($latenessRow[1] ?? '', 'bg-danger-subtle') === 0
    && substr_count($latenessRow[1] ?? '', 'checador-attendance-status-badge') === 1,
    'confirmed persisted lateness is the single primary attendance status');
$assert(str_contains($latenessHtml, 'Llegada: 30 min después del horario programado. Tolerancia: 20 minutos. Retardo confirmado.')
    && str_contains($latenessHtml, 'Puntualidad') && str_contains($latenessHtml, 'Detalle de marcaciones')
    && !str_contains($latenessHtml, 'Resultado técnico:')
    && !str_contains($latenessHtml, 'Referencia de la política') && !str_contains($latenessHtml, 'Vigente desde'),
    'confirmed lateness retains its human-readable explanation inside the detail modal');
$detailHeaderMatch = [];
preg_match('/<section\b[^>]*-punches-title[\s\S]*?<table\b[^>]*>([\s\S]*?)<\/table>/', $latenessHtml, $detailHeaderMatch);
$detailHeadMarkup = [];
preg_match('/<thead>([\s\S]*?)<\/thead>/', $detailHeaderMatch[1] ?? '', $detailHeadMarkup);
$detailHeaders = [];
$detailHeaderBody = $detailHeadMarkup[1] ?? '';
preg_match_all('/<th\b[^>]*>([\s\S]*?)<\/th>/', $detailHeaderBody, $detailHeaders);
$detailHeaderLabels = array_map(static fn(string $label): string => trim(html_entity_decode(strip_tags($label), ENT_QUOTES | ENT_HTML5, 'UTF-8')), $detailHeaders[1] ?? []);
$assert($detailHeaderLabels === ['Marcación', 'Fecha y hora local', 'Método', 'Estado', 'Referencia']
    && preg_match('/<code\b[^>]*>EVENT-ENTRY-1<\/code>/', $detailHeaderMatch[1] ?? '') === 1,
    'detail table preserves its five exact headers and complete punch references');
$possibleVars = $latenessVars;
$possibleVars['attendanceRows'][0]['status'] = 'incomplete';
$possibleVars['attendanceRows'][0]['recognized_attendance'] = 'entry_exit_recorded';
$possibleVars['attendanceRows'][0]['p2_status'] = 'PENDING_SYNC';
$possibleVars['attendanceRows'][0]['automatic_lateness'] = [...$latenessVars['attendanceRows'][0]['automatic_lateness'],
    'status' => 'PROVISIONAL', 'provisional_indicator' => 'POSIBLE_RETARDO', 'justified' => false];
$possibleVars['attendanceRows'][0]['p2_status'] = 'CALCULATED';
$possibleHtml = $render($possibleVars);
preg_match('/<tr data-worker-id="900001"[^>]*>([\\s\\S]*?)<\\/tr>/', $possibleHtml, $possibleRow);
$possibleBadge = [];
preg_match('/<span\\b[^>]*class="[^"]*checador-attendance-status-badge[^"]*"[^>]*>(.*?)<\\/span>/su', $possibleRow[1] ?? '', $possibleBadge);
$possibleBadgeText = trim(preg_replace('/\\s+/u', ' ', strip_tags($possibleBadge[1] ?? '')) ?? '');
$assert($possibleBadgeText === 'Posible retardo'
    && !str_contains($possibleRow[1] ?? '', 'Puntualidad:')
    && substr_count($possibleRow[1] ?? '', 'checador-attendance-status-badge') === 1
    && !str_contains($possibleRow[1] ?? '', 'Salida pendiente'),
    'canonical provisional possible lateness is the single primary attendance status');
$possibleSummaryPosition = strpos($possibleHtml, 'Llegada: 30 min después del horario programado. Tolerancia: 20 minutos. Retardo pendiente de confirmación.');
$possiblePunchTablePosition = strpos($possibleHtml, 'Detalle de marcaciones');
$possibleIncidencePosition = strpos($possibleHtml, 'Incidencias relacionadas');
$assert($possibleSummaryPosition !== false && $possiblePunchTablePosition !== false
    && $possibleIncidencePosition !== false
    && str_contains($possibleRow[1] ?? '', '08:00') && str_contains($possibleRow[1] ?? '', '12:00')
    && str_contains($possibleRow[1] ?? '', 'Posible retardo'),
    'recorded entry and exit retain the provisional indicator and its explanation in the detail modal');
$pendingRetardoVars = $possibleVars;
$pendingRetardoVars['attendanceRows'][0]['status'] = 'incomplete';
$pendingRetardoVars['attendanceRows'][0]['recognized_attendance'] = 'exit_pending';
$pendingRetardoVars['attendanceRows'][0]['p2_status'] = 'PENDING_SYNC';
$pendingRetardoVars['attendanceRows'][0]['p1_status'] = 'INCOMPLETE';
$pendingRetardoVars['attendanceRows'][0]['slots']['EXIT:1']['event'] = null;
$pendingRetardoVars['attendanceRows'][0]['slots']['EXIT:1']['time_local'] = null;
$pendingRetardoHtml = $render($pendingRetardoVars);
preg_match('/<tr data-worker-id="900001"[^>]*>([\\s\\S]*?)<\\/tr>/', $pendingRetardoHtml, $pendingRetardoRow);
$pendingRetardoBadge = [];
preg_match('/<span\\b[^>]*class="[^"]*checador-attendance-status-badge[^"]*"[^>]*>(.*?)<\\/span>/su', $pendingRetardoRow[1] ?? '', $pendingRetardoBadge);
$pendingRetardoBadgeText = trim(preg_replace('/\\s+/u', ' ', strip_tags($pendingRetardoBadge[1] ?? '')) ?? '');
$assert($pendingRetardoBadgeText === 'Posible retardo'
    && !str_contains($pendingRetardoRow[1] ?? '', 'Salida pendiente')
    && !str_contains($pendingRetardoRow[1] ?? '', 'Sincronización pendiente')
    && !str_contains($pendingRetardoRow[1] ?? '', 'Puntualidad:')
    && substr_count($pendingRetardoRow[1] ?? '', 'checador-attendance-status-badge') === 1,
    'M11 possible lateness remains primary over a pending exit and ordinary sync incompleteness');
$confirmedPendingRetardoVars = $pendingRetardoVars;
$confirmedPendingRetardoVars['attendanceRows'][0]['automatic_lateness'] = [...$latenessVars['attendanceRows'][0]['automatic_lateness'],
    'status' => 'RETARDO', 'provisional_indicator' => null, 'justified' => false];
$confirmedPendingRetardoHtml = $render($confirmedPendingRetardoVars);
preg_match('/<tr data-worker-id="900001"[^>]*>([\\s\\S]*?)<\\/tr>/', $confirmedPendingRetardoHtml, $confirmedPendingRetardoRow);
$confirmedPendingRetardoBadge = [];
preg_match('/<span\\b[^>]*class="[^"]*checador-attendance-status-badge[^"]*"[^>]*>(.*?)<\\/span>/su', $confirmedPendingRetardoRow[1] ?? '', $confirmedPendingRetardoBadge);
$confirmedPendingRetardoBadgeText = trim(preg_replace('/\\s+/u', ' ', strip_tags($confirmedPendingRetardoBadge[1] ?? '')) ?? '');
$assert($confirmedPendingRetardoBadgeText === 'Retardo'
    && !str_contains($confirmedPendingRetardoRow[1] ?? '', 'Sincronización pendiente')
    && !str_contains($confirmedPendingRetardoRow[1] ?? '', 'Salida pendiente')
    && !str_contains($confirmedPendingRetardoRow[1] ?? '', 'Puntualidad:')
    && substr_count($confirmedPendingRetardoRow[1] ?? '', 'checador-attendance-status-badge') === 1,
    'confirmed retardo leads when exit is pending while incomplete calculation remains visible');
$effectiveM06Vars = $possibleVars;
$effectiveM06Vars['attendanceRows'][0]['administrative_evaluation'] = [
    'status' => 'AUTHORIZED_LATENESS_APPLIED', 'human_review_status' => 'NOT_REQUIRED',
];
$effectiveM06Vars['attendanceRows'][0]['p1_status'] = 'PENDING_SYNC_COMPLETION';
$effectiveM06Vars['attendanceRows'][0]['p2_status'] = 'PENDING_SYNC';
$effectiveM06Vars['attendanceRows'][0]['automatic_lateness'] = [
    ...$possibleVars['attendanceRows'][0]['automatic_lateness'],
    'status' => 'PROVISIONAL', 'provisional_indicator' => 'POSIBLE_RETARDO',
    'm06_justified' => true, 'policy_id' => 25,
];
$effectiveM06Vars['administrativeIncidences'][900001] = [[
    'worker_id' => 900001, 'workplace_id' => 14, 'scope' => 'WORKPLACE',
    'category' => 'AUTHORIZED_LATENESS', 'current_status' => 'ACTIVE', 'current_revision' => 1,
    'start_date' => '2026-10-23', 'end_date' => '2026-10-23',
    'reason' => 'No aplicar retardo',
    'revisions' => [['revision_number' => 1, 'status' => 'ACTIVE', 'policy_id' => 25]],
]];
$effectiveM06Html = $render($effectiveM06Vars);
preg_match('/<tr data-worker-id="900001"[^>]*>([\\s\\S]*?)<\\/tr>/', $effectiveM06Html, $effectiveM06Row);
$effectiveM06Badge = [];
preg_match('/<span\\b[^>]*class="[^"]*checador-attendance-status-badge[^"]*"[^>]*>(.*?)<\\/span>/su', $effectiveM06Row[1] ?? '', $effectiveM06Badge);
$effectiveM06BadgeText = trim(preg_replace('/\\s+/u', ' ', strip_tags($effectiveM06Badge[1] ?? '')) ?? '');
$assert($effectiveM06BadgeText === 'Retardo autorizado'
    && str_contains($effectiveM06Html, 'Retardo autorizado.')
    && !str_contains($effectiveM06Row[1] ?? '', 'Sincronización pendiente')
    && !str_contains($effectiveM06Html, 'evaluación administrativa todavía no confirma la aplicación')
    && !str_contains($effectiveM06Html, 'Retardo pendiente de confirmación.')
    && str_contains($effectiveM06Html, 'No aplicar retardo'),
    'effective M06 application leads the daily table and modal while provisional journey and sync state remain visible');
$ricardoVars = $effectiveM06Vars;
$ricardoVars['selectedDate'] = '2026-12-08';
$ricardoVars['attendanceRows'][0]['worker_id'] = 565;
$ricardoVars['attendanceRows'][0]['full_name'] = 'Ricardo Villa Mejía';
$ricardoVars['attendanceRows'][0]['employee_number'] = 'EMP-565';
$ricardoVars['attendanceRows'][0]['status'] = 'incomplete';
$ricardoVars['attendanceRows'][0]['schedule']['horario_local']['segmentos'][0]['hora_inicio_local'] = '14:00:00';
$ricardoVars['attendanceRows'][0]['schedule']['horario_local']['segmentos'][0]['hora_fin_local'] = '20:00:00';
$ricardoVars['attendanceRows'][0]['slots']['ENTRY:1']['time_local'] = [
    'date' => '2026-12-08', 'time' => '15:12:56', 'utc' => '2026-12-08T21:12:56Z',
];
$ricardoVars['attendanceRows'][0]['slots']['ENTRY:1']['event']['ocurrido_at_utc'] = '2026-12-08T21:12:56Z';
$ricardoVars['attendanceRows'][0]['slots']['EXIT:1'] = ['event' => null, 'time_local' => null, 'ambiguous' => false];
$ricardoVars['attendanceRows'][0]['automatic_lateness'] = [
    ...$effectiveM06Vars['attendanceRows'][0]['automatic_lateness'],
    'scheduled_start_utc' => '2026-12-08T20:00:00Z', 'entry_occurred_at_utc' => '2026-12-08T21:12:56Z',
    'timezone' => 'America/Mexico_City', 'delta_seconds' => 4376, 'tolerance_seconds' => 1800,
];
$ricardoVars['administrativeIncidences'][565] = [[
    'worker_id' => 565, 'workplace_id' => 14, 'scope' => 'WORKPLACE',
    'category' => 'AUTHORIZED_LATENESS', 'current_status' => 'ACTIVE', 'current_revision' => 1,
    'start_date' => '2026-12-08', 'end_date' => '2026-12-08', 'reason' => 'No aplicar retardo',
    'revisions' => [['revision_number' => 1, 'status' => 'ACTIVE', 'policy_id' => 25]],
]];
$ricardoHtml = $render($ricardoVars);
preg_match('/<tr data-worker-id="565"[^>]*>([\\s\\S]*?)<\\/tr>/', $ricardoHtml, $ricardoRow);
$assert(str_contains($ricardoRow[1] ?? '', 'Ricardo Villa Mejía')
    && str_contains($ricardoRow[1] ?? '', '14:00') && str_contains($ricardoRow[1] ?? '', '15:12')
    && str_contains($ricardoRow[1] ?? '', 'datetime="2026-12-08T21:12:56Z"')
    && str_contains($ricardoRow[1] ?? '', 'Retardo autorizado')
    && str_contains($ricardoHtml, 'No aplicar retardo')
    && !str_contains($ricardoHtml, 'Retardo pendiente de confirmación.'),
    'Ricardo 2026-12-08 fixture keeps exact 15:12:56 actual entry and schedule while showing effective provisional authorization');
$justifiedVars = $latenessVars;
$justifiedVars['attendanceRows'][0]['automatic_lateness']['justified'] = true;
$justifiedHtml = $render($justifiedVars);
preg_match('/<tr data-worker-id="900001"[^>]*>([\\s\\S]*?)<\\/tr>/', $justifiedHtml, $justifiedRow);
$assert(str_contains($justifiedRow[1] ?? '', 'Retardo justificado')
    && str_contains($justifiedHtml, 'Retardo justificado.')
    && !str_contains($justifiedHtml, 'Autorizada y vinculada a esta jornada'),
    'authorized linked justification is retained in the concise summary without restoring the removed block');
$earlyDepartureVars = $latenessVars;
$earlyDepartureVars['attendanceRows'][0]['authorized_early_departure'] = true;
$earlyDepartureHtml = $render($earlyDepartureVars);
preg_match('/<tr data-worker-id="900001"[^>]*>([\\s\\S]*?)<\\/tr>/', $earlyDepartureHtml, $earlyDepartureRow);
$assert(str_contains($earlyDepartureRow[1] ?? '', 'Retardo')
    && !str_contains($earlyDepartureRow[1] ?? '', 'Salida justificada')
    && substr_count($earlyDepartureRow[1] ?? '', 'checador-attendance-status-badge') === 1,
    'authorized early departure does not add a secondary message to the attendance status cell');
$absenceVars = $latenessVars;
$absenceVars['attendanceRows'][0]['administrative_evaluation'] = ['status' => 'FALTA', 'human_review_status' => 'REVIEWED_APPROVED'];
$absenceHtml = $render($absenceVars);
preg_match('/<tr data-worker-id="900001"[^>]*>([\\s\\S]*?)<\\/tr>/', $absenceHtml, $absenceRow);
$assert(str_contains($absenceRow[1] ?? '', 'Falta registrada')
    && !str_contains($absenceRow[1] ?? '', 'Retardo')
    && !str_contains($absenceRow[1] ?? '', 'Puntualidad:')
    && substr_count($absenceRow[1] ?? '', 'checador-attendance-status-badge') === 1,
    'authorized administrative absence remains the main attendance status while punctuality stays separate');
$possibleInsideToleranceVars = $possibleVars;
$possibleInsideToleranceVars['attendanceRows'][0]['automatic_lateness'] = [...$possibleVars['attendanceRows'][0]['automatic_lateness'],
    'provisional_indicator' => 'SIN_POSIBLE_RETARDO'];
$possibleInsideToleranceHtml = $render($possibleInsideToleranceVars);
preg_match('/<tr data-worker-id="900001"[^>]*>([\\s\\S]*?)<\\/tr>/', $possibleInsideToleranceHtml, $possibleInsideToleranceRow);
$possibleInsideToleranceBadge = [];
preg_match('/<span\\b[^>]*class="[^"]*checador-attendance-status-badge[^"]*"[^>]*>(.*?)<\\/span>/su', $possibleInsideToleranceRow[1] ?? '', $possibleInsideToleranceBadge);
$assert(trim(preg_replace('/\\s+/u', ' ', strip_tags($possibleInsideToleranceBadge[1] ?? '')) ?? '') === 'Entrada y salida registradas'
    && !str_contains($possibleInsideToleranceRow[1] ?? '', 'Dentro de tolerancia')
    && !str_contains($possibleInsideToleranceRow[1] ?? '', 'Retardo'),
    'canonical provisional within-tolerance result does not replace or invent a lateness status');
$criticalSyncVars = $possibleVars;
$criticalSyncVars['attendanceRows'][0]['status'] = 'punches_unavailable';
$criticalSyncHtml = $render($criticalSyncVars);
preg_match('/<tr data-worker-id="900001"[^>]*>([\\s\\S]*?)<\\/tr>/', $criticalSyncHtml, $criticalSyncRow);
$criticalSyncBadge = [];
preg_match('/<span\\b[^>]*class="[^"]*checador-attendance-status-badge[^"]*"[^>]*>(.*?)<\\/span>/su', $criticalSyncRow[1] ?? '', $criticalSyncBadge);
$criticalSyncBadgeText = trim(preg_replace('/\\s+/u', ' ', strip_tags($criticalSyncBadge[1] ?? '')) ?? '');
$assert($criticalSyncBadgeText === 'Marcaciones no disponibles',
    'critical punch synchronization failure retains precedence over provisional lateness');
$possibleAbsenceVars = $possibleVars;
$possibleAbsenceVars['attendanceRows'][0]['administrative_evaluation'] = ['status' => 'FALTA', 'human_review_status' => 'REVIEWED_APPROVED'];
$possibleAbsenceHtml = $render($possibleAbsenceVars);
preg_match('/<tr data-worker-id="900001"[^>]*>([\\s\\S]*?)<\\/tr>/', $possibleAbsenceHtml, $possibleAbsenceRow);
$possibleAbsenceBadge = [];
preg_match('/<span\\b[^>]*class="[^"]*checador-attendance-status-badge[^"]*"[^>]*>(.*?)<\\/span>/su', $possibleAbsenceRow[1] ?? '', $possibleAbsenceBadge);
$possibleAbsenceBadgeText = trim(preg_replace('/\\s+/u', ' ', strip_tags($possibleAbsenceBadge[1] ?? '')) ?? '');
$assert($possibleAbsenceBadgeText === 'Falta registrada',
    'confirmed administrative absence retains precedence over a provisional lateness indicator');
$temporaryCases = [
    ['ENTRADA_PENDIENTE', 'Entrada pendiente'],
    ['ENTRADA_VENCIDA', 'Entrada vencida'],
    ['POSIBLE_FALTA', 'Posible falta'],
];
foreach ($temporaryCases as [$temporaryStatus, $expectedLabel]) {
    $temporaryVars = $vars;
    $temporaryVars['attendanceRows'][0]['status'] = 'incomplete';
    $temporaryVars['attendanceRows'][0]['temporary_attendance'] = [
        'availability' => 'available', 'status' => $temporaryStatus, 'threshold_seconds' => 3600,
    ];
    $temporaryHtml = $render($temporaryVars);
    preg_match('/<tr data-worker-id="900001"[^>]*>([\\s\\S]*?)<\\/tr>/', $temporaryHtml, $temporaryRow);
    preg_match('/<span\\b[^>]*class="[^"]*checador-attendance-status-badge[^"]*"[^>]*>(.*?)<\\/span>/su', $temporaryRow[1] ?? '', $temporaryBadge);
    $temporaryLabel = trim(preg_replace('/\\s+/u', ' ', strip_tags($temporaryBadge[1] ?? '')) ?? '');
    $assert($temporaryLabel === $expectedLabel
        && substr_count($temporaryRow[1] ?? '', 'checador-attendance-status-badge') === 1
        && ($temporaryStatus !== 'POSIBLE_FALTA' || !str_contains($temporaryRow[1] ?? '', 'Falta registrada')),
        "persisted {$temporaryStatus} maps to {$expectedLabel} without creating an administrative absence");
}
$recognizedVars = $vars;
$recognizedVars['attendanceRows'][0]['recognized_attendance'] = 'entry_exit_recorded';
$recognizedVars['attendanceRows'][0]['temporary_attendance'] = ['availability' => 'available', 'status' => 'ENTRADA_RECONOCIDA'];
$recognizedHtml = $render($recognizedVars);
preg_match('/<tr data-worker-id="900001"[^>]*>([\\s\\S]*?)<\\/tr>/', $recognizedHtml, $recognizedRow);
$assert(str_contains($recognizedRow[1] ?? '', 'Entrada y salida registradas'),
    'ENTRADA_RECONOCIDA retains the M01 status derived from its recognized marks');
$notApplicableVars = $recognizedVars;
$notApplicableVars['attendanceRows'][0]['temporary_attendance']['status'] = 'NO_APLICA';
$notApplicableHtml = $render($notApplicableVars);
preg_match('/<tr data-worker-id="900001"[^>]*>([\\s\\S]*?)<\\/tr>/', $notApplicableHtml, $notApplicableRow);
$assert(str_contains($notApplicableRow[1] ?? '', 'Entrada y salida registradas'),
    'NO_APLICA does not replace the contractual attendance status');
$indeterminateVars = $vars;
$indeterminateVars['attendanceRows'][0]['status'] = 'pending_review';
$indeterminateVars['attendanceRows'][0]['temporary_attendance'] = ['availability' => 'available', 'status' => 'INDETERMINADO'];
$indeterminateHtml = $render($indeterminateVars);
preg_match('/<tr data-worker-id="900001"[^>]*>([\\s\\S]*?)<\\/tr>/', $indeterminateHtml, $indeterminateRow);
$assert(str_contains($indeterminateRow[1] ?? '', 'Pendiente de revisión')
    && !str_contains($indeterminateRow[1] ?? '', 'Posible falta') && !str_contains($indeterminateRow[1] ?? '', 'Falta registrada'),
    'INDETERMINADO leaves the M01 review state without inventing an absence');
$ambiguousTemporaryVars = $vars;
$ambiguousTemporaryVars['attendanceRows'][0]['status'] = 'ambiguous';
$ambiguousTemporaryVars['attendanceRows'][0]['temporary_attendance'] = ['availability' => 'available', 'status' => 'POSIBLE_FALTA'];
$ambiguousTemporaryHtml = $render($ambiguousTemporaryVars);
preg_match('/<tr data-worker-id="900001"[^>]*>([\\s\\S]*?)<\\/tr>/', $ambiguousTemporaryHtml, $ambiguousTemporaryRow);
$assert(str_contains($ambiguousTemporaryRow[1] ?? '', 'Pendiente de revisión')
    && !str_contains($ambiguousTemporaryRow[1] ?? '', 'Posible falta'),
    'an ambiguous M01 journey is not overwritten by a temporary M11 status');
$ambiguousLatenessVars = $possibleVars;
$ambiguousLatenessVars['attendanceRows'][0]['status'] = 'ambiguous';
$ambiguousLatenessHtml = $render($ambiguousLatenessVars);
preg_match('/<tr data-worker-id="900001"[^>]*>([\\s\\S]*?)<\\/tr>/', $ambiguousLatenessHtml, $ambiguousLatenessRow);
$ambiguousLatenessBadge = [];
preg_match('/<span\\b[^>]*class="[^"]*checador-attendance-status-badge[^"]*"[^>]*>(.*?)<\\/span>/su', $ambiguousLatenessRow[1] ?? '', $ambiguousLatenessBadge);
$ambiguousLatenessBadgeText = trim(preg_replace('/\\s+/u', ' ', strip_tags($ambiguousLatenessBadge[1] ?? '')) ?? '');
$assert($ambiguousLatenessBadgeText === 'Pendiente de revisión',
    'ambiguous identity or pairing retains precedence over a possible lateness projection');
$absenceWithTemporaryVars = $absenceVars;
$absenceWithTemporaryVars['attendanceRows'][0]['temporary_attendance'] = ['availability' => 'available', 'status' => 'POSIBLE_FALTA'];
$absenceWithTemporaryHtml = $render($absenceWithTemporaryVars);
preg_match('/<tr data-worker-id="900001"[^>]*>([\\s\\S]*?)<\\/tr>/', $absenceWithTemporaryHtml, $absenceWithTemporaryRow);
$assert(str_contains($absenceWithTemporaryRow[1] ?? '', 'Falta registrada')
    && !str_contains($absenceWithTemporaryRow[1] ?? '', 'Posible falta'),
    'an authorized human absence decision is not replaced by a temporary status');
$crossDateVars = $vars;
$crossDateVars['attendanceRows'][0]['additional_events'][0]['local_time'] = ['date' => '2026-10-24', 'time' => '00:06', 'time_seconds' => '00:06:42'];
$crossDateHtml = $render($crossDateVars);
$pinVars = $partialVars;
$pinVars['selectedDate'] = '2026-12-03';
$pinVars['attendanceRows'][0]['schedule'] = [
    'estado_jornada' => 'SCHEDULED',
    'horario_local' => ['segmentos' => [['ordinal' => 1, 'tipo_segmento' => 'WORK',
        'hora_inicio_local' => '19:30:00', 'hora_fin_local' => '03:30:00', 'dia_offset_fin' => 1]]],
];
$pinVars['attendanceRows'][0]['slots']['ENTRY:1']['event']['metodo_captura'] = 'TEMPORARY_CODE';
$pinVars['attendanceRows'][0]['slots']['ENTRY:1']['time_local'] = ['date' => '2026-12-03', 'time' => '19:27', 'time_seconds' => '19:27:27'];
$pinVars['attendanceRows'][0]['persisted_pairing_subset'] = true;
$pinVars['attendanceRows'][0]['p1_coverage_status'] = 'PENDING_SYNC_COMPLETION';
$pinVars['administrativeIncidences'][565] = [];
$pinHtml = $render($pinVars);
preg_match('/<div class="modal fade" id="daily-attendance-detail-565-0"[\s\S]*?<div class="modal-footer">/', $pinHtml, $pinModal);
$pinDetail = $pinModal[0] ?? '';
$assert(str_contains($pinDetail, 'Código temporal') && str_contains($pinDetail, 'Salida pendiente')
    && str_contains($pinDetail, '2026-12-03 19:27:27') && str_contains($pinDetail, '19:30–03:30 (día siguiente)')
    && str_contains($pinDetail, 'No se encontraron incidencias en esta consulta.')
    && preg_match('/<th\b[^>]*scope="col">Referencia<\/th>/', $pinDetail) === 1
    && preg_match('/<code\b[^>]*>fixture-entry-22<\/code>/', $pinDetail) === 1
    && !str_contains($pinDetail, 'Información adicional de la jornada')
    && !str_contains($pinDetail, 'La cobertura del Lector no está confirmada')
    && !str_contains($pinDetail, 'El resultado oficial de la jornada está pendiente')
    && !str_contains($pinDetail, 'Se muestran las marcaciones asociadas'),
    'open PIN attendance retains its status and local seconds and displays the reference directly');
$criticalVars = $vars;
$criticalVars['attendanceRows'][0]['evaluated'] = true;
$criticalVars['attendanceRows'][0]['evaluated_raw_event_count'] = 2;
$criticalVars['attendanceRows'][0]['evaluated_raw_events'] = [];
$criticalVars['administrativeErrors'][900001] = 'unavailable';
$criticalHtml = $render($criticalVars);
preg_match('/<div class="modal fade" id="daily-attendance-detail-900001-0"[\s\S]*?<div class="modal-footer">/', $criticalHtml, $criticalModal);
$criticalDetail = $criticalModal[0] ?? '';
$incompleteWarning = strpos($criticalDetail, 'No se pudo confirmar el total de marcaciones.');
$incidenceWarning = strpos($criticalDetail, 'La consulta de incidencias no está disponible');
$assert($incompleteWarning !== false && $incidenceWarning !== false,
    'incomplete evidence and failed incidence reads retain visible warning messages');
preg_match('/<section[^>]*-punches-title[\s\S]*?<\/section>/', $crossDateHtml, $crossDateSection);
$operationalPunchTable = $crossDateSection[0] ?? '';
$assert(str_contains($operationalPunchTable, 'table-responsive')
    && !str_contains($operationalPunchTable, 'title="Referencia abreviada"')
    && !str_contains($operationalPunchTable, '<details')
    && preg_match('/<th\b[^>]*scope="col">Referencia<\/th>/', $operationalPunchTable) === 1
    && preg_match('/<code\b[^>]*>EVENT-ENTRY-1<\/code>/', $operationalPunchTable) === 1
    && preg_match('/<code\b[^>]*>EVENT-EXIT-1<\/code>/', $operationalPunchTable) === 1
    && str_contains($operationalPunchTable, 'Registro biométrico')
    && str_contains($operationalPunchTable, 'Detalle de marcaciones'),
    'operational punch details show fingerprint references in their own responsive table rows');
$assert(str_contains($crossDateSection[0] ?? '', '00:06:42')
    && str_contains($crossDateSection[0] ?? '', 'Fecha local: 2026-10-24')
    && preg_match('/<span class="fw-semibold">2026-10-24 00:06:42<\/span>/', $crossDateSection[0] ?? '') === 1,
    'operational punches show the stored local time including seconds and the different local date');
$assert(str_contains($mainTable, '08:00–17:00') && !str_contains($mainTable, 'Horario guardado para la fecha:')
    && preg_match('/<p\b[^>]*>08:00–17:00<\/p>/', $html) === 1
    && !str_contains($html, 'Horario guardado para la fecha:')
    && !str_contains($html, 'Información técnica'), 'table stays compact and the detail uses a plain schedule description');
$scheduleStateVars = $vars;
$scheduleStateVars['attendanceRows'][0]['schedule']['estado_jornada'] = 'UNSCHEDULED_DAY';
$scheduleStateHtml = $render($scheduleStateVars);
preg_match('/<table\b(?=[^>]*\bid="checador-daily-attendance-table")[^>]*>[\s\S]*?<\/table>/u', $scheduleStateHtml, $scheduleStateTableMatch);
$scheduleStateTable = $scheduleStateTableMatch[0] ?? '';
$assert(str_contains($scheduleStateTable, 'Sin horario asignado')
    && !str_contains($scheduleStateTable, 'Descanso programado'),
    'UNSCHEDULED_DAY remains distinct from explicit DAY_OFF');
$assert(str_contains($html, '<div class="datatables">') && str_contains($html, 'class="table-responsive overflow-x-auto overflow-y-hidden pb-4"')
    && str_contains($mainTable, 'class="dropdown-menu"')
    && str_contains($mainTable, 'data-worker-id="900001"')
    && str_contains($mainTable, 'ti-dots-vertical')
    && str_contains($html, 'Una celda vacía no confirma una ausencia.')
    && !str_contains($html, 'aria-label="Filtros activos"')
    && !preg_match('/\b(?:FALTA|AUSENTE)\b/i', $html), 'flat legacy DataTables layout and three-dot actions return without classifying empty cells as absence');
$incompleteVars = $vars;
$incompleteVars['attendanceCoverage'] = ['complete' => false];
$incompleteHtml = $render($incompleteVars);
$assert(str_contains($incompleteHtml, 'No se puede confirmar que estén todas las marcaciones')
    && str_contains($incompleteHtml, 'Una celda vacía no confirma una ausencia.'), 'incomplete attendance coverage remains explicitly uncertain');
$errorVars = $vars;
$errorVars['state'] = 'error';
$errorVars['attendanceCoverage'] = ['complete' => false];
$errorVars['attendanceRows'] = [];
$errorHtml = $render($errorVars);
$assert(str_contains($errorHtml, 'No fue posible cargar la asistencia')
    && str_contains($errorHtml, 'El padrón no está disponible y no se muestran personas sin una membresía autorizada verificable.'), 'failed attendance and unavailable roster remain distinct errors rather than empty or complete results');
$unavailableRosterRow = $row;
$unavailableRosterRow['status'] = 'punches_unavailable';
$unavailableRosterRow['schedule'] = null;
$unavailableRosterRow['schedule_error'] = 'schedule_not_loaded';
$unavailableRosterRow['incidence_count'] = null;
$unavailableRosterRow['additional_events'] = [];
foreach ($unavailableRosterRow['slots'] as &$unavailableSlot) {
    $unavailableSlot = ['event' => null, 'time_local' => null, 'ambiguous' => false];
}
unset($unavailableSlot);
$rosterFallbackVars = $vars;
$rosterFallbackVars['state'] = 'unavailable';
$rosterFallbackVars['attendanceRosterFallbackAllowed'] = true;
$rosterFallbackVars['attendanceRoster'] = [
    'status' => 'ready',
    'coverage' => 'current_active_roster',
    'workers' => [['worker_id' => 900001, 'full_name' => 'Ana García', 'employee_number' => 'EMP-009']],
    'message' => 'Personal activo atribuido mediante localidad canónica vigente.',
];
$rosterFallbackVars['attendanceRows'] = [$unavailableRosterRow];
$rosterFallbackVars['attendanceCoverage'] = ['complete' => false];
$rosterFallbackVars['administrativeIncidences'] = [];
$rosterFallbackVars['administrativeErrors'] = [];
$rosterFallbackVars['incidenceCreateAllowed'] = true;
$rosterFallbackHtml = $render($rosterFallbackVars);
preg_match('/<table\b(?=[^>]*\bid="checador-daily-attendance-table")[^>]*>[\s\S]*?<\/table>/u', $rosterFallbackHtml, $fallbackTableMatch);
$fallbackTable = $fallbackTableMatch[0] ?? '';
$assert(str_contains($fallbackTable, 'Ana García')
    && str_contains($fallbackTable, 'Marcaciones no disponibles')
    && str_contains($rosterFallbackHtml, 'padrón vigente autorizado como referencia')
    && str_contains($rosterFallbackHtml, 'no confirma pertenencia histórica, asistencia ni horario')
    && str_contains($fallbackTable, 'ti-dots-vertical')
    && str_contains($fallbackTable, 'class="dropdown-menu"')
    && str_contains($fallbackTable, 'aria-label="Acciones para Ana García. No disponibles: marcaciones y adscripción histórica sin confirmar"')
    && str_contains($fallbackTable, 'title="Acciones no disponibles sin marcaciones y adscripción histórica confirmadas."')
    && str_contains($fallbackTable, '<div class="dropdown-menu"')
    && !str_contains($fallbackTable, '<ul class="dropdown-menu')
    && !str_contains($fallbackTable, '<li>')
    && !str_contains($fallbackTable, 'Acciones deshabilitadas: no hay marcaciones ni adscripción histórica confirmadas.')
    && str_contains($fallbackTable, 'dropdown-item pointer disabled" aria-disabled="true" tabindex="-1"')
    && !preg_match('/<a\b[^>]*href=/', $fallbackTable)
    && !preg_match('/\b(?:FALTA|AUSENTE)\b/i', $fallbackTable), 'a verified active roster remains visible on API failure with historical limits, unavailable punches and no invented actions or absences');
$unverifiedFallbackVars = $rosterFallbackVars;
$unverifiedFallbackVars['attendanceRosterFallbackAllowed'] = false;
$unverifiedFallbackHtml = $render($unverifiedFallbackVars);
preg_match('/<table\b(?=[^>]*\bid="checador-daily-attendance-table")[^>]*>[\s\S]*?<\/table>/u', $unverifiedFallbackHtml, $unverifiedTableMatch);
$unverifiedTable = $unverifiedTableMatch[0] ?? '';
$assert(!str_contains($unverifiedTable, 'Ana García')
    && str_contains($unverifiedTable, 'El padrón no está disponible'), 'unverified roster rows remain hidden when the API read fails');
$assert(str_contains($mainTable, 'Ver detalle')
    && str_contains($html, 'id="daily-attendance-detail-900001-0"')
    && str_contains($html, 'Detalle de marcaciones')
    && str_contains($html, 'Marcación adicional') && str_contains($html, 'Registro sin emparejar')
    && str_contains($html, '2026-10-23 19:06') && str_contains($html, '2026-10-23 20:11')
    && str_contains($html, '>Estado</th>') && preg_match('/<code\b[^>]*>EVENT-ENTRY-1<\/code>/', $html) === 1
    && !str_contains($html, 'Referencias de marcaciones') && !str_contains($html, 'Referencias de incidencias')
    && !str_contains($html, 'Integridad no verificada por Portal3'), 'detail modal preserves event references and additional/unmatched events with operational columns');
$temporaryScriptsStart = strpos($dashboardWorkspaceSource, "...(\$workspace === 'temporary-access' ? [");
$temporaryScriptsEnd = $temporaryScriptsStart === false ? false : strpos($dashboardWorkspaceSource, "] : []),", $temporaryScriptsStart);
$dailyWorkspaceSources = $temporaryScriptsStart !== false && $temporaryScriptsEnd !== false
    ? substr_replace($dashboardWorkspaceSource, '', $temporaryScriptsStart, $temporaryScriptsEnd + strlen('] : []),') - $temporaryScriptsStart)
    : $dashboardWorkspaceSource;
$assert(str_contains($html, '<div class="datatables">')
    && str_contains($controllerSource, "\$workspace === 'daily-attendance'")
    && str_contains($controllerSource, 'jquery.dataTables.min.js')
    && !str_contains($dailyWorkspaceSources, 'dataTables.bootstrap5.min.js')
    && str_contains($controllerSource, '/assets/libs/select2/dist/js/select2.full.min.js')
    && str_contains($controllerSource, '/assets/libs/select2/dist/css/select2.min.css')
    && str_contains($attendanceDataTableSource, 'serverSide: false')
    && str_contains($attendanceDataTableSource, 'pageLength: 10')
    && str_contains($attendanceDataTableSource, 'lengthMenu: [10, 25, 50, 100]')
    && !str_contains($attendanceDataTableSource, 'scrollX')
    && str_contains($attendanceDataTableSource, 'searching: true')
    && str_contains($attendanceDataTableSource, 'rowCallback: function (row)') === false
    && !str_contains($attendanceDataTableSource, 'click.portal3AttendanceSelection')
    && str_contains($attendanceDataTableSource, "popperConfig: { strategy: 'fixed' }")
    && str_contains($dataTablesRuntime, 'DataTables 1.13.5')
    && str_contains($attendanceDataTableSource, "targets: [8]")
    && str_contains($attendanceDataTableSource, "url: '/assets/libs/datatables.net/js/es-ES.json'"), 'daily attendance matches Permissions DataTables controls and dropdown handling for the authorized result set');
$assert(str_contains($html, 'Incidencias relacionadas')
    && str_contains($html, 'Permiso') && str_contains($html, 'Activa')
    && !str_contains($mainTable, 'Registrar incidencia'), 'incidence detail is readable while the closed create gate shows no write action');
$assert(str_contains($html, 'Detalle de marcaciones'), 'detail remains focused on the persisted marks and their provenance');

$vars['incidenceCreateAllowed'] = true;
$vars['incidenceCreateKeys'] = [900001 => 'create-key'];
$authorizedHtml = $render($vars);
$assert(!str_contains($authorizedHtml, 'Registrar incidencia')
    && !str_contains($authorizedHtml, 'Jornada · No disponible en demostración')
    && !str_contains($authorizedHtml, 'Incidencias · No disponible en demostración')
    && str_contains($authorizedHtml, 'Ver detalle')
    && !str_contains($authorizedHtml, 'idempotency_key'), 'synthetic M01 menu exposes only detail preview and no administrative actions');
$vars['demoMode'] = false;
$_SESSION = [];
$authorizedHtml = $render($vars);
$assert(substr_count($authorizedHtml, 'method="post" action="/departamento-operativo/recursos-humanos/checador/incidencias"') === 1
    && str_contains($authorizedHtml, 'name="_csrf_token"')
    && str_contains($authorizedHtml, 'name="worker_id" value="900001"')
    && str_contains($authorizedHtml, 'name="date" value="2026-10-23"')
    && !str_contains($authorizedHtml, 'action="/departamento-operativo/recursos-humanos/checador/incidencias/crear"')
    && !str_contains($authorizedHtml, 'name="idempotency_key"'), 'incidence entry preserves CSRF and worker/date through canonical read-only POST navigation');
$authorizedLatenessLinkCases = [
    'possible retardo' => $possibleVars,
    'confirmed retardo' => $latenessVars,
];
foreach ($authorizedLatenessLinkCases as $caseLabel => $latenessLinkVars) {
    $latenessLinkVars['demoMode'] = false;
    $latenessLinkVars['incidenceCreateAllowed'] = true;
    $latenessLinkVars['incidenceCreateKeys'] = [900001 => 'create-key'];
    $latenessLinkHtml = $render($latenessLinkVars);
    $assert(str_contains($latenessLinkHtml, 'Registrar incidencia')
        && str_contains($latenessLinkHtml, 'method="post" action="/departamento-operativo/recursos-humanos/checador/incidencias"')
        && str_contains($latenessLinkHtml, 'name="worker_id" value="900001"')
        && str_contains($latenessLinkHtml, 'name="date" value="2026-10-23"'),
        "existing permission-scoped incidence action preserves worker/date via POST for {$caseLabel}");
}

$previewMethod = new ReflectionMethod(\App\Controllers\ChecadorController::class, 'm01SyntheticDetailPreviewRows');
$previewData = $previewMethod->invoke(null, '2026-11-19');
$previewRows = $previewData['attendance_rows'] ?? [];
$assert(count($previewRows) === 6
    && count(array_filter($previewRows, static fn(array $previewRow): bool => count(array_filter($previewRow['slots'] ?? [], static fn(array $slot): bool => is_array($slot['event'] ?? null))) === 4)) === 1
    && count(array_filter($previewRows, static fn(array $previewRow): bool => ($previewRow['evaluated_raw_event_count'] ?? null) === 2)) === 1
    && count(array_filter($previewRows, static fn(array $previewRow): bool => ($previewRow['schedule']['estado_jornada'] ?? '') === 'DAY_OFF')) === 1
    && count(array_filter($previewRows, static fn(array $previewRow): bool => ($previewRow['status'] ?? '') === 'incomplete')) === 2
    && count($previewData['administrative_incidences'][900005] ?? []) === 1,
    'isolated synthetic fixture defines the six requested cases using reserved fictitious identities');
$assert(array_reduce($previewRows, static fn(bool $syntheticOnly, array $row): bool => $syntheticOnly
    && (int) ($row['worker_id'] ?? 0) >= 900000
    && str_starts_with((string) ($row['employee_number'] ?? ''), 'EMP-10'), true),
    'synthetic fixture identities remain separate from operational worker IDs');
$previewVars = $vars;
$previewVars['syntheticDetailPreviewMode'] = true;
$previewVars['demoMode'] = false;
$previewVars['state'] = 'success';
$previewVars['selectedWorkplaceId'] = 1;
$previewVars['selectedWorkplaceName'] = 'Interlomas';
$previewVars['selectedDate'] = '2026-11-19';
$previewVars['attendanceRows'] = array_values($previewRows);
$previewVars['workerSelectOptions'] = array_map(static fn(array $row): array => [
    'worker_id' => (int) $row['worker_id'],
    'full_name' => (string) $row['full_name'],
    'employee_number' => (string) $row['employee_number'],
], array_values($previewRows));
$previewVars['administrativeIncidences'] = $previewData['administrative_incidences'];
$previewVars['administrativeErrors'] = [];
$previewVars['incidenceCreateAllowed'] = false;
$previewVars['incidenceCreateKeys'] = [];
$previewVars['journeyEvaluationState'] = 'evaluated';
$previewVars['attendanceCoverage'] = ['status' => 'synthetic_qa_fixture', 'complete' => false];
$previewHtml = $render($previewVars);
$assert(!str_contains($previewHtml, 'Ejemplos ficticios exclusivamente visuales; no son asistencia real y no se guardan ni se envían')
    && !str_contains($previewHtml, 'Ejemplos visuales ficticios · sin localidad operativa')
    && !str_contains($previewHtml, 'data-checador-demo-banner')
    && str_contains($previewHtml, 'Ana Mercado') && str_contains($previewHtml, 'Luis Navarro')
    && str_contains($previewHtml, 'Carla Salas') && str_contains($previewHtml, 'Diego Molina')
    && str_contains($previewHtml, 'Elena Fuentes') && str_contains($previewHtml, 'Marcos Gil')
    && substr_count($previewHtml, 'modal-header bg-primary') === 7
    && substr_count($previewHtml, 'btn-close btn-close-white') === 7
    && str_contains($previewHtml, 'Entrada 1') && str_contains($previewHtml, 'Salida 2')
    && str_contains($previewHtml, 'id="checador-search-modal-toggle"')
    && str_contains($previewHtml, 'id="checador-filter-modal"')
    && !str_contains($previewHtml, 'Vista previa</a>')
    && preg_match('/demostraci[oó]n|datos\s+sint[eé]ticos|vista\s+previa|fictici[oa]s?/iu', html_entity_decode(strip_tags($previewHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8')) !== 1,
    'isolated fixture rendering retains six synthetic records and responsive detail modals without redundant warnings or subtitle');
$previewActionMenus = [];
preg_match_all('/<div class="dropdown-menu" id="daily-attendance-actions-\d+">([\s\S]*?)<\/div>/', $previewHtml, $previewActionMenus);
$previewActionTexts = array_map(static fn(string $menu): string => trim(preg_replace('/\s+/u', ' ', strip_tags($menu)) ?? ''), $previewActionMenus[1] ?? []);
$assert(count($previewActionTexts) === 6
    && array_reduce($previewActionTexts, static fn(bool $onlyDetail, string $text): bool => $onlyDetail && $text === 'Ver detalle', true),
    'each isolated synthetic row action menu contains only Ver detalle');
$mainTableMatch = [];
preg_match('/<table[^>]+id="checador-daily-attendance-table"[^>]*>[\s\S]*?<tbody>([\s\S]*?)<\/tbody>/', $previewHtml, $mainTableMatch);
$mainTableRows = [];
preg_match_all('/<tr(?:\s|>)/', $mainTableMatch[1] ?? '', $mainTableRows);
$assert(count($mainTableRows[0] ?? []) === 6, 'isolated synthetic presentation renders only its six fixture rows');
$assert(str_contains($previewHtml, 'modal-dialog-scrollable modal-xl')
    && str_contains($previewHtml, 'modal-header bg-primary')
    && str_contains($previewHtml, 'Detalle de marcaciones')
    && !str_contains($previewHtml, 'Marcaciones evaluadas')
    && !str_contains($previewHtml, 'Marcaciones originales y trazabilidad')
    && !str_contains($previewHtml, 'P1:') && !str_contains($previewHtml, 'P2:'),
    'detail modal consolidates persisted attendance in one readable list without engine labels');
$comodinVars = $vars;
$comodinVars['attendanceRows'][0]['schedule']['source'] = 'persisted_coverage';
$comodinVars['attendanceRows'][0]['schedule']['nombre'] = 'Cobertura de apoyo';
$comodinHtml = $render($comodinVars);
$assert(str_contains($comodinHtml, '08:00–17:00')
    && str_contains($comodinHtml, 'Horario habitual:') === false, 'persisted temporary coverage retains its effective schedule');
$assert(preg_match('/<code\b[^>]*>e7500000-0000-4000-8000-000000000101<\/code>/', $previewHtml) === 1
    && !str_contains($previewHtml, 'Información adicional de la jornada'),
    'complete punch references are visible directly in the table without an additional section');
$serverAccessCheck = strpos($dashboardWorkspaceSource, 'ChecadorAccessService::authorize(null)');
$contextWritePosition = strpos($dashboardWorkspaceSource, 'ModuleStationService::setChecadorWorkplaceContext($requestedWorkplace)');
$rosterReadPosition = strpos($dashboardWorkspaceSource, 'workersForAttendanceFilter($requestedWorkplace, $date, null, false)');
$assert(!str_contains($routesSource, 'asistencia/vista-previa')
    && !str_contains($controllerSource, 'dailyAttendancePreview')
    && $serverAccessCheck !== false
    && $contextWritePosition !== false && $rosterReadPosition !== false && $contextWritePosition < $rosterReadPosition
    && !str_contains($controllerSource, "\$query['preview']")
    && !str_contains($controllerSource, 'preview=detalle-sintetico')
    && !str_contains($dashboardWorkspaceSource, 'syntheticDetailPreviewMode')
    && !str_contains($dashboardWorkspaceSource, 'm01SyntheticDetailPreviewRows(')
    && str_contains($controllerSource, '$m01DemoMode = false;')
    && !str_contains($controllerSource, "if (\$workspace === 'daily-attendance' && \$m01DemoMode)")
    && str_contains($dashboardWorkspaceSource, 'self::readDailySqlAttendance(')
    && str_contains($dashboardWorkspaceSource, 'workersForAttendanceFilter($requestedWorkplace, $date, null, false)')
    && str_contains($dashboardWorkspaceSource, "\$apiPostOperationsEnabled = \$m01DemoMode")
    && !str_contains($dashboardWorkspaceSource, 'm01SyntheticAttendanceRosterRows('),
    'normal M01 request revalidates and persists the selected locality before loading only its authorized roster; isolated fixtures cannot enter the operational path');

$unclassifiedPunch = $event('UNSCHEDULED-OBSERVED-1', '2026-12-04T14:29:11Z', '', null);
$unclassifiedRow = \App\Services\ChecadorAttendanceProjection::workerRow(
    ['worker_id' => 900013, 'full_name' => 'Noel Mauricio Salinas Montoya', 'employee_number' => null],
    [$unclassifiedPunch], null, 'America/Mexico_City'
);
$unclassifiedRow['schedule'] = ['estado_jornada' => 'UNSCHEDULED'];
$unclassifiedRow['schedule_error'] = 'unassigned';
$unclassifiedRow['incidence_count'] = 0;
$unclassifiedVars = $vars;
$unclassifiedVars['attendanceRows'] = [$unclassifiedRow];
$unclassifiedVars['workerSelectOptions'] = [['worker_id' => 900013, 'full_name' => 'Noel Mauricio Salinas Montoya', 'employee_number' => null]];
$unclassifiedVars['administrativeIncidences'] = [];
$unclassifiedVars['selectedDate'] = '2026-12-04';
$unclassifiedHtml = $render($unclassifiedVars);
$unclassifiedCells = $mainRowCellTexts($unclassifiedHtml, 900013);
$unclassifiedRowMatch = [];
preg_match('/<tr data-worker-id="900013"[^>]*>([\\s\\S]*?)<\\/tr>/', $unclassifiedHtml, $unclassifiedRowMatch);
$assert(($unclassifiedRow['first_observed_event']['event']['event_uuid'] ?? '') === 'UNSCHEDULED-OBSERVED-1'
    && array_slice($unclassifiedCells, 1, 4) === ['08:29', '—', '—', '—']
    && !str_contains($unclassifiedRowMatch[1] ?? '', 'Marcación sin clasificar')
    && !str_contains($unclassifiedRowMatch[1] ?? '', 'Primera marcación observada')
    && str_contains($unclassifiedRowMatch[1] ?? '', 'Sin horario asignado')
    && !str_contains(implode(' ', array_slice($unclassifiedCells, 1, 4)), '— 08:29'),
    'one unscheduled punch occupies only Entrada and all other time cells contain only a dash');

$multiUnclassifiedEvents = [
    $event('UNSCHEDULED-OBSERVED-1', '2026-12-04T14:29:11Z', '', null),
    $event('UNSCHEDULED-OBSERVED-2', '2026-12-04T15:15:00Z', '', null),
    $event('UNSCHEDULED-OBSERVED-3', '2026-12-04T16:00:00Z', '', null),
    $event('UNSCHEDULED-OBSERVED-4', '2026-12-04T20:55:41Z', '', null),
    $event('UNSCHEDULED-OBSERVED-5', '2026-12-04T21:10:00Z', '', null),
];
$multiUnclassifiedRow = \App\Services\ChecadorAttendanceProjection::workerRow(
    ['worker_id' => 900015, 'full_name' => 'SALINAS', 'employee_number' => null],
    $multiUnclassifiedEvents, null, 'America/Mexico_City'
);
$multiUnclassifiedRow['schedule'] = ['estado_jornada' => 'UNSCHEDULED'];
$multiUnclassifiedRow['schedule_error'] = 'unassigned';
$multiUnclassifiedRow['incidence_count'] = 0;
$multiUnclassifiedVars = $vars;
$multiUnclassifiedVars['attendanceRows'] = [$multiUnclassifiedRow];
$multiUnclassifiedVars['workerSelectOptions'] = [['worker_id' => 900015, 'full_name' => 'SALINAS', 'employee_number' => null]];
$multiUnclassifiedVars['administrativeIncidences'] = [];
$multiUnclassifiedVars['selectedDate'] = '2026-12-04';
$multiUnclassifiedHtml = $render($multiUnclassifiedVars);
$multiUnclassifiedCells = $mainRowCellTexts($multiUnclassifiedHtml, 900015);
$multiUnclassifiedTableMatch = [];
preg_match('/<table[^>]*id="checador-daily-attendance-table"[^>]*>([\\s\\S]*?)<\\/table>/', $multiUnclassifiedHtml, $multiUnclassifiedTableMatch);
$multiUnclassifiedColumnMatches = [];
preg_match_all('/<th scope="col"[^>]*>/', $multiUnclassifiedTableMatch[0] ?? '', $multiUnclassifiedColumnMatches);
$assert(array_slice($multiUnclassifiedCells, 1, 4) === ['08:29', '—', '—', '15:10']
    && !str_contains(implode(' ', array_slice($multiUnclassifiedCells, 1, 4)), 'Marcación sin clasificar')
    && $multiUnclassifiedCells[5] === 'Sin horario asignado'
    && count($multiUnclassifiedColumnMatches[0] ?? []) === 9,
    'multiple unclassified punches place only the first and last in Entrada and Salida, with meal and return blank');
foreach (['UNSCHEDULED-OBSERVED-1', 'UNSCHEDULED-OBSERVED-2', 'UNSCHEDULED-OBSERVED-3', 'UNSCHEDULED-OBSERVED-4', 'UNSCHEDULED-OBSERVED-5'] as $reference) {
    $assert(preg_match('/<code\b[^>]*>' . preg_quote($reference, '/') . '<\/code>/', $multiUnclassifiedHtml) === 1, "unclassified punch detail retains reference {$reference}");
}

$salinasTwoEvents = \App\Services\ChecadorAttendanceProjection::workerRow(
    ['worker_id' => 900017, 'full_name' => 'SALINAS MONTOYA NOEL MAURICIO', 'employee_number' => null],
    [$event('SALINAS-ENTRY', '2026-12-04T14:29:11Z', '', null), $event('SALINAS-EXIT', '2026-12-04T20:55:41Z', '', null)],
    null, 'America/Mexico_City'
);
$salinasTwoEvents['schedule'] = ['estado_jornada' => 'UNSCHEDULED'];
$salinasTwoEvents['schedule_error'] = 'unassigned';
$salinasTwoEvents['incidence_count'] = 0;
$salinasVars = $vars;
$salinasVars['attendanceRows'] = [$salinasTwoEvents];
$salinasVars['workerSelectOptions'] = [['worker_id' => 900017, 'full_name' => 'SALINAS MONTOYA NOEL MAURICIO', 'employee_number' => null]];
$salinasVars['administrativeIncidences'] = [];
$salinasVars['selectedDate'] = '2026-12-04';
$salinasHtml = $render($salinasVars);
$salinasCells = $mainRowCellTexts($salinasHtml, 900017);
$assert(array_slice($salinasCells, 1, 4) === ['08:29', '—', '—', '14:55']
    && $salinasCells[5] === 'Sin horario asignado'
    && preg_match('/<code\b[^>]*>SALINAS-ENTRY<\/code>/', $salinasHtml) === 1
    && preg_match('/<code\b[^>]*>SALINAS-EXIT<\/code>/', $salinasHtml) === 1,
    'SALINAS 2026-12-04 renders 08:29 in Entrada and 14:55 in Salida with meal and return left as dashes');

$dayOffRow = \App\Services\ChecadorAttendanceProjection::workerRow(
    ['worker_id' => 900014, 'full_name' => 'Urbano Chino Varela', 'employee_number' => null],
    [$event('DAY-OFF-OBSERVED-1', '2026-12-04T14:28:55Z', '', null)], null, 'America/Mexico_City'
);
$dayOffRow['schedule'] = ['estado_jornada' => 'DAY_OFF'];
$dayOffRow['incidence_count'] = 0;
$dayOffVars = $vars;
$dayOffVars['attendanceRows'] = [$dayOffRow];
$dayOffVars['workerSelectOptions'] = [['worker_id' => 900014, 'full_name' => 'Urbano Chino Varela', 'employee_number' => null]];
$dayOffVars['administrativeIncidences'] = [];
$dayOffVars['selectedDate'] = '2026-12-04';
$dayOffHtml = $render($dayOffVars);
$dayOffRowMatch = [];
preg_match('/<tr data-worker-id="900014"[^>]*>([\\s\\S]*?)<\\/tr>/', $dayOffHtml, $dayOffRowMatch);
$dayOffCells = $mainRowCellTexts($dayOffHtml, 900014);
$assert(array_slice($dayOffCells, 1, 4) === ['08:28', '—', '—', '—']
    && !str_contains($dayOffRowMatch[1] ?? '', 'Marcación sin clasificar')
    && str_contains($dayOffRowMatch[1] ?? '', 'Marcación en descanso')
    && ($dayOffRow['worked_seconds'] ?? null) === null
    && !str_contains(strip_tags($dayOffRowMatch[1] ?? ''), 'Tiempo trabajado:'),
    'a single day-off punch occupies only Entrada and preserves the rest-day state without creating work');

$dayOffTwoEvents = \App\Services\ChecadorAttendanceProjection::workerRow(
    ['worker_id' => 900016, 'full_name' => 'CHINO VARELA URBANO', 'employee_number' => null],
    [$event('DAY-OFF-OBSERVED-1', '2026-12-04T14:28:55Z', '', null), $event('DAY-OFF-OBSERVED-2', '2026-12-04T20:55:31Z', '', null)], null, 'America/Mexico_City'
);
$dayOffTwoEvents['schedule'] = ['estado_jornada' => 'DAY_OFF'];
$dayOffTwoEvents['incidence_count'] = 0;
$dayOffTwoVars = $vars;
$dayOffTwoVars['attendanceRows'] = [$dayOffTwoEvents];
$dayOffTwoVars['workerSelectOptions'] = [['worker_id' => 900016, 'full_name' => 'CHINO VARELA URBANO', 'employee_number' => null]];
$dayOffTwoVars['administrativeIncidences'] = [];
$dayOffTwoVars['selectedDate'] = '2026-12-04';
$dayOffTwoHtml = $render($dayOffTwoVars);
preg_match('/<tr data-worker-id="900016"[^>]*>([\\s\\S]*?)<\\/tr>/', $dayOffTwoHtml, $dayOffTwoRowMatch);
$dayOffTwoCells = $mainRowCellTexts($dayOffTwoHtml, 900016);
$assert(array_slice($dayOffTwoCells, 1, 4) === ['08:28', '—', '—', '14:55']
    && !str_contains($dayOffTwoRowMatch[1] ?? '', 'Marcación sin clasificar')
    && str_contains($dayOffTwoRowMatch[1] ?? '', 'Marcación en descanso')
    && preg_match('/<code\b[^>]*>DAY-OFF-OBSERVED-1<\/code>/', $dayOffTwoHtml) === 1
    && preg_match('/<code\b[^>]*>DAY-OFF-OBSERVED-2<\/code>/', $dayOffTwoHtml) === 1,
    'CHINO 2026-12-04 renders 08:28 in Entrada and 14:55 in Salida while preserving Marcación en descanso');

$silvinoVars = $possibleVars;
$silvinoVars['selectedDate'] = '2026-12-04';
$silvinoVars['attendanceRows'][0]['full_name'] = 'SILVINO';
$silvinoVars['attendanceRows'][0]['schedule'] = [
    'estado_jornada' => 'SCHEDULED',
    'horario_local' => ['segmentos' => [[
        'tipo_segmento' => 'WORK', 'ordinal' => 1,
        'hora_inicio_local' => '06:00:00', 'hora_fin_local' => '14:00:00', 'dia_offset_fin' => 0,
    ]]],
];
$silvinoEntry = $event('SILVINO-ENTRY', '2026-12-04T14:29:06Z', 'ENTRY', 1);
$silvinoExit = $event('SILVINO-EXIT', '2026-12-04T20:55:37Z', 'EXIT', 1);
$silvinoVars['attendanceRows'][0]['slots']['ENTRY:1'] = [
    'event' => $silvinoEntry,
    'time_local' => ['date' => '2026-12-04', 'time' => '08:29', 'utc' => '2026-12-04T14:29:06Z'],
    'ambiguous' => false,
];
$silvinoVars['attendanceRows'][0]['slots']['EXIT:1'] = [
    'event' => $silvinoExit,
    'time_local' => ['date' => '2026-12-04', 'time' => '14:55', 'utc' => '2026-12-04T20:55:37Z'],
    'ambiguous' => false,
];
$silvinoVars['attendanceRows'][0]['automatic_lateness'] = [
    'availability' => 'available', 'status' => 'PROVISIONAL', 'provisional_indicator' => 'POSIBLE_RETARDO',
    'tolerance_seconds' => 1200, 'delta_seconds' => 8946,
    'scheduled_start_utc' => '2026-12-04 12:00:00', 'entry_occurred_at_utc' => '2026-12-04 14:29:06',
    'timezone' => 'America/Mexico_City', 'policy_version' => '4', 'policy_effective_from' => '2026-12-01',
    'justified' => false, 'justification_available' => true,
];
$silvinoHtml = $render($silvinoVars);
$silvinoCells = $mainRowCellTexts($silvinoHtml, 900001);
$silvinoRowMatch = [];
preg_match('/<tr data-worker-id="900001"[^>]*>([\\s\\S]*?)<\\/tr>/', $silvinoHtml, $silvinoRowMatch);
$silvinoBadge = [];
preg_match('/<span\\b[^>]*class="[^"]*checador-attendance-status-badge[^"]*"[^>]*>(.*?)<\\/span>/su', $silvinoRowMatch[1] ?? '', $silvinoBadge);
$silvinoStatus = trim(preg_replace('/\\s+/u', ' ', strip_tags($silvinoBadge[1] ?? '')) ?? '');
$assert(array_slice($silvinoCells, 1, 4) === ['08:29', '—', '—', '14:55']
    && $silvinoStatus === 'Posible retardo'
    && !str_contains($silvinoRowMatch[1] ?? '', 'Retardo pendiente de confirmación.')
    && str_contains($silvinoHtml, 'Retardo pendiente de confirmación.'),
    'SILVINO keeps the Posible retardo badge and original punches while its detail retains provisional explanation');

$statusOnlyHtml = [
    $html, $partialHtml, $latenessHtml, $possibleHtml, $pendingRetardoHtml, $confirmedPendingRetardoHtml,
    $effectiveM06Html, $ricardoHtml, $justifiedHtml, $earlyDepartureHtml, $absenceHtml,
    $possibleInsideToleranceHtml, $criticalSyncHtml, $possibleAbsenceHtml, $temporaryHtml,
    $recognizedHtml, $notApplicableHtml, $indeterminateHtml, $ambiguousTemporaryHtml,
    $ambiguousLatenessHtml, $absenceWithTemporaryHtml, $pinHtml, $silvinoHtml,
];
$assert(count(array_filter($statusOnlyHtml, $statusCellsContainOnlyBadge)) === count($statusOnlyHtml),
    'all daily status cells contain exactly one existing badge, vertically centered, with no outside text or icon');

printf("CHECADOR_V8P_DAILY_ATTENDANCE_UI: %d PASS / %d FAIL\n", $assertions - $failures, $failures);
exit($failures === 0 ? 0 : 1);
