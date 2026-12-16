<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Controllers\ChecadorController;
use App\Services\ChecadorJourneySqlReadService;

$passes = 0;
$fails = 0;
$assert = static function (bool $condition, string $message) use (&$passes, &$fails): void {
    echo ($condition ? 'PASS ' : 'FAIL ') . $message . "\n";
    $condition ? $passes++ : $fails++;
};

$base = dirname(__DIR__);
$c01SessionPath = sys_get_temp_dir();
$c01SessionStarted = false;
$c01SessionId = null;
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_save_path($c01SessionPath);
    \App\Core\Session::init();
    $c01SessionStarted = true;
    $c01SessionId = session_id();
}
$serviceSource = file_get_contents($base . '/app/Services/ChecadorJourneySqlReadService.php') ?: '';
$controllerSource = file_get_contents($base . '/app/Controllers/ChecadorController.php') ?: '';
$accessSource = file_get_contents($base . '/app/Services/ChecadorAccessService.php') ?: '';
$viewCoreSource = file_get_contents($base . '/app/Core/View.php') ?: '';
$moduleStationServiceSource = file_get_contents($base . '/app/Services/ModuleStationService.php') ?: '';
$coreModuleStationJsSource = file_get_contents($base . '/public/assets/js/core/module-station-selector.js') ?: '';
$moduleStationJsSource = file_get_contents($base . '/public/assets/js/departamento-operativo/2-recursos-humanos/checador.module-station.init.js') ?: '';
$portalTablesCssSource = file_get_contents($base . '/public/assets/css/portal-tables.css') ?: '';
$viewSource = file_get_contents($base . '/app/Views/departamento-operativo/2-recursos-humanos/checador/workspace-journeys.php') ?: '';
$m06ViewSource = file_get_contents($base . '/app/Views/departamento-operativo/2-recursos-humanos/checador/workspace-incidences.php') ?: '';
$jsSource = file_get_contents($base . '/public/assets/js/departamento-operativo/2-recursos-humanos/checador.journeys.datatable.init.js') ?: '';
$m06JsSource = file_get_contents($base . '/public/assets/js/departamento-operativo/2-recursos-humanos/checador.incidences.datatable.init.js') ?: '';
$journeyMethod = preg_match('/public function journeys\([^)]*\): void([\s\S]*?)(?=\n    public function incidences\()/m', $controllerSource, $match) === 1 ? $match[1] : '';
$rosterMethod = preg_match('/private static function journeyWorkerRosterOptions\([\s\S]*?\n    }(?=\n\n    public function incidences\()/m', $controllerSource, $rosterMatch) === 1 ? $rosterMatch[0] : '';

$assert(str_contains($serviceSource, "Capsule::connection('default')") && !preg_match('/Guzzle|curl_|api\/v2|Http::/i', $serviceSource), 'C01 reader uses only the Portal3 default SQL connection, without API HTTP');
$assert(!preg_match('/->(?:insert|update|delete|upsert|statement|unprepared)\s*\(/i', $serviceSource), 'C01 service contains no SQL write or arbitrary statement operation');
$assert(str_contains($serviceSource, "'id_dispositivo' => \$raw['id_dispositivo'] === null ? null : (int) \$raw['id_dispositivo']"), 'nullable device IDs remain null instead of becoming a false zero');
$assert(str_contains($journeyMethod, 'ChecadorJourneySqlReadService') && !str_contains($journeyMethod, 'ChecadorDailyReadService') && !str_contains($journeyMethod, 'evaluateJourney('), 'journey route is isolated from the legacy API journey evaluator');
$searchFilterPosition = strpos($serviceSource, 'if ($workerSearch !== \'\')');
$pageSlicePosition = strpos($serviceSource, '$pageRows = array_slice($verifiedRows, $offset, $perPage);');
$assert(str_contains($journeyMethod, '$page, $perPage, $workerSearch')
    && $searchFilterPosition !== false && $pageSlicePosition !== false && $searchFilterPosition < $pageSlicePosition
    && str_contains($serviceSource, '$total = count($verifiedRows);'), 'worker search filters the complete verified result set before total count and server pagination');
$assert(str_contains($viewSource, 'name="worker_search"')
    && str_contains($viewSource, 'name="per_page"')
    && str_contains($viewSource, 'worker_search')
    && str_contains($jsSource, 'searching: false')
    && str_contains($jsSource, 'paging: false')
    && str_contains($jsSource, "url: '/assets/libs/datatables.net/js/es-ES.json'"), 'journey table keeps PHP search and paging over the full filtered result set with institutional DataTables language');
$assert((str_contains($viewSource, 'data-journey-detail-') || str_contains($viewSource, 'id="journey-detail-'))
    && str_contains($viewSource, 'Diagnóstico técnico')
    && str_contains($viewSource, 'Marcaciones de la jornada'), 'journey detail retains persisted punches and keeps technical trace information in a disclosure');
$assert(str_contains($journeyMethod, 'ChecadorAccessService::authorize(null)')
    && str_contains($journeyMethod, 'ChecadorAccessService::authorize($workplaceId)')
    && str_contains($journeyMethod, 'in_array($workplaceId, $authorizedIds, true)'), 'route revalidates the selected locality against the active session ACL');
$assert(str_contains($journeyMethod, "'moduleStationKey' => ChecadorAccessService::MODULE_KEY")
    && str_contains($journeyMethod, "'moduleStationForceSelector' => \$isOperationsDirector")
    && str_contains($viewCoreSource, "\$viewData['moduleStationForceSelector']")
    && str_contains($moduleStationServiceSource, '$forceSelector || count($stations) + count($depts) > 1'),
    'Jornadas renders the institutional Checador selector for Dirección, including a single authorized choice');
$assert(str_contains($accessSource, "'position_id' => (int) (\$user->id_puesto ?? 0)")
    && str_contains($journeyMethod, "\$isOperationsDirector = (int) (\$access['position_id'] ?? 0) === 13")
    && str_contains($journeyMethod, "\$hasSavedContext = !empty(\$savedChecadorContext['id_depto']) || !empty(\$savedChecadorContext['id_estacion'])")
    && str_contains($journeyMethod, 'if ($isOperationsDirector && !$hasSavedContext)')
    && str_contains($journeyMethod, "!\$isOperationsDirector && isset(\$workplaces[0]['id'])")
    && str_contains($journeyMethod, "'selection_required'")
    && str_contains($journeyMethod, 'journeyWorkerRosterOptions($workplaceId')
    && str_contains($journeyMethod, 'Selecciona una estación o departamento autorizado'),
    'Director is not silently assigned the first locality and no roster/journey query runs before selection');
$assert(str_contains($moduleStationJsSource, "var journeysPath = checadorPath + '/jornadas'")
    && str_contains($moduleStationJsSource, 'currentPath !== journeysPath')
    && str_contains($coreModuleStationJsSource, "axios.post('/api/module-context/set', payload)")
    && str_contains($moduleStationJsSource, "url.searchParams.delete('workplace_id')")
    && str_contains($moduleStationJsSource, "['date', 'worker_id', 'snapshot_ref', 'page', 'per_page']"),
    'shared selector persists authorized scope server-side before navigation and clears untrusted URL scope');
$assert(str_contains($serviceSource, "where('j.id_estacion', \$workplaceId)")
    && str_contains($serviceSource, 'WorkerWorkplaceAssignmentResolver')
    && str_contains($serviceSource, 'sourceAssignmentMatches'), 'SQL scope and historical membership/source assignment checks are present');
$assert(str_contains($serviceSource, "'persisted_pairing_events' => \$associatedEvents")
    && str_contains($serviceSource, "'id' => (int) \$segment['id']")
    && str_contains($serviceSource, "\$associatedEvent['segment_ordinal'] = \$segmentOrdinalById[\$segmentId]"),
    'C01 exposes only persisted P1 role-to-segment ordinal associations for M01 slot projection');
$assert(str_contains($viewSource, 'name="start_date"') && str_contains($viewSource, 'name="end_date"')
    && str_contains($viewSource, 'name="worker_id"') && str_contains($viewSource, 'journeyPagination'), 'server filters and SQL pagination are wired into the existing view');
$assert(str_contains($serviceSource, "where('j.id_personal', \$workerId)")
    && str_contains($journeyMethod, 'elseif ($startDate !== null && $endDate !== null)'), 'worker and date filters are parameterized and no journey read runs without both dates');
$assert(str_contains($rosterMethod, 'workersForAttendanceFilter') && str_contains($rosterMethod, 'timezoneForDate')
    && str_contains($rosterMethod, 'historical_versioned_membership') && str_contains($rosterMethod, 'isCurrentWorkday')
    && str_contains($viewSource, 'employee_number'), 'worker selector uses the canonical roster independently and respects historical date coverage');
$assert(str_contains($jsSource, "dropdownParent: $(modal)") && str_contains($jsSource, "language: 'es'")
    && str_contains($moduleStationJsSource, 'ModuleStationSelector') && str_contains($jsSource, 'rangeDays <= 31')
    && str_contains($viewSource, 'No existen jornadas procesadas para los filtros seleccionados.'),
    'Select2 stays modal-bound, client date limits and empty journey state remain clear');
$assert(str_contains($viewSource, 'class="select2-modal-field w-100"') && str_contains($viewSource, 'class="form-select w-100"')
    && str_contains($m06ViewSource, 'class="select2-modal-field w-100"') && str_contains($m06ViewSource, 'class="form-select w-100"')
    && str_contains($jsSource, "select2-container').css('width', '100%')")
    && str_contains($jsSource, 'shown.bs.modal') && str_contains($jsSource, 'hidden.bs.modal')
    && str_contains($m06JsSource, 'dropdownParent: $(modal)'), 'Journey Select2 uses M06 field markup, width, modal lifecycle and dropdown parent');
$assert(str_contains($viewSource, 'l2_status_persisted') && str_contains($viewSource, 'no verificado de forma independiente')
    && !str_contains($serviceSource, 'evaluateJourney('), 'L2 is presented only as persisted, not recalculated or independently verified');

$fixture = [
    'id' => 701,
    'worker_id' => 558,
    'worker_name' => 'Trabajadora C01',
    'journey_status' => 'CALCULATED',
    'pairing_current_status' => 'ready',
    'p1_status' => 'EXACT_PAIR',
    'p2_status' => 'CALCULATED',
    'context' => ['id_personal' => 558, 'id_estacion' => 1, 'fecha_local' => '2026-11-19', 'timezone' => 'America/Mexico_City'],
    'schedule' => ['estado_jornada' => 'SCHEDULED', 'scheduled_start_utc' => '2026-11-19 13:50:00', 'scheduled_end_utc' => '2026-11-19 20:00:00', 'payload_segmentos_json' => '[{"ordinal":1,"tipo_segmento":"WORK","hora_inicio_local":"07:50:00","hora_fin_local":"14:00:00","dia_offset_fin":0}]'],
    'pairing' => ['id' => 801, 'revision_numero' => 2, 'version_algoritmo' => 'p1-test', 'estado_completitud_l2' => 'INCOMPLETE', 'estado_pareo' => 'PAIRED', 'segments' => [['ordinal' => 1, 'status' => 'EXACT_PAIR', 'entry_event_uuid' => 'event-c01-in', 'exit_event_uuid' => 'event-c01-out'], ['ordinal' => 3, 'status' => 'UNMATCHED', 'created_at_utc' => '2026-11-19 23:30:00']], 'associated_events' => []],
    'calculation' => ['id' => 901, 'revision_numero' => 3, 'version_algoritmo_calculo' => 'p2-test', 'estado_calculo' => 'CALCULATED', 'segundos_trabajados_totales' => 28800, 'segments' => [['ordinal_segmento' => 1, 'tipo_segmento' => 'WORK', 'estado_segmento' => 'CALCULATED', 'segundos_programados' => 28800, 'segundos_trabajados' => null, 'delta_llegada_segundos' => null, 'delta_salida_segundos' => null, 'segundos_candidatos_fuera_horario' => null]]],
    'pairing_history' => [['id' => 800, 'revision_numero' => 1, 'estado_pareo' => 'REVIEW_REQUIRED', 'version_algoritmo' => 'p1-old', 'creado_at_utc' => '2026-11-19 23:00:00', 'fingerprint_ejecucion' => 'p1-old-fp'], ['id' => 801, 'revision_numero' => 2, 'estado_pareo' => 'EXACT_PAIR', 'version_algoritmo' => 'p1-test', 'creado_at_utc' => '2026-11-19 23:05:00', 'fingerprint_ejecucion' => 'p1-current-fp']],
    'calculation_history' => [['id' => 900, 'revision_numero' => 2, 'id_pareo_jornada' => 800, 'estado_calculo' => 'REVIEW_REQUIRED', 'version_algoritmo_calculo' => 'p2-old', 'creado_at_utc' => '2026-11-19 23:10:00', 'fingerprint_ejecucion' => 'p2-old-fp'], ['id' => 901, 'revision_numero' => 3, 'id_pareo_jornada' => 801, 'estado_calculo' => 'CALCULATED', 'version_algoritmo_calculo' => 'p2-test', 'creado_at_utc' => '2026-11-19 23:20:00', 'fingerprint_ejecucion' => 'p2-current-fp']],
    'provenance' => ['journey_created_at_utc' => '2026-11-19 22:00:00', 'l2_status_persisted' => 'INCOMPLETE'],
    'source_evidence' => ['level2_verification' => 'not_independently_verifiable'],
    'persisted_pairing_events' => [
        ['pairing_role' => 'ENTRY', 'segment_ordinal' => 1, 'event_uuid' => 'event-c01-in', 'ocurrido_at_utc' => '2026-11-19 14:00:12', 'local_time' => ['date' => '2026-11-19', 'time' => '08:00', 'time_seconds' => '08:00:12', 'utc' => '2026-11-19 14:00:12'], 'processing_status' => 'RECEIVED'],
        ['pairing_role' => 'SURPLUS', 'event_uuid' => 'event-c01-extra', 'ocurrido_at_utc' => '2026-11-19 22:30:09', 'local_time' => ['date' => '2026-11-19', 'time' => '16:30', 'time_seconds' => '16:30:09', 'utc' => '2026-11-19 22:30:09'], 'processing_status' => 'PENDING_MATCH'],
    ],
    'evaluated_raw_events' => [['pairing_role' => 'ENTRY', 'event_uuid' => 'event-c01-in', 'ocurrido_at_utc' => '2026-11-19 14:00:00', 'id_dispositivo' => 2, 'metodo_captura' => 'FINGERPRINT']],
];
$render = static function (array $vars) use ($base): string {
    extract($vars, EXTR_SKIP);
    ob_start();
    include $base . '/app/Views/departamento-operativo/2-recursos-humanos/checador/workspace-journeys.php';
    return (string) ob_get_clean();
};
$selectionRequiredRendered = $render([
    'state' => 'selection_required', 'stateMessage' => 'Selecciona una estación o departamento autorizado.',
    'journeys' => [], 'journeyErrors' => [], 'journeyPagination' => ['page' => 1, 'total_records' => 0, 'total_pages' => 0],
    'excludedUnverifiedCount' => 0, 'selectedWorkplaceId' => null, 'selectedWorkerId' => null,
    'startDate' => '', 'endDate' => '', 'workerSelectOptions' => [],
]);
$assert(str_contains($selectionRequiredRendered, 'Selecciona una estación o departamento autorizado.')
    && preg_match('/id="journey-search-toggle"[^>]*disabled/', $selectionRequiredRendered) === 1,
    'selection-required state is clear and search stays unavailable without an authorized selected locality');

$viewVars = [
    'state' => 'success', 'stateMessage' => '', 'journeys' => [701 => $fixture], 'journeyErrors' => [],
    'journeyPagination' => ['page' => 1, 'total_records' => 1, 'total_pages' => 1], 'excludedUnverifiedCount' => 0,
    'selectedWorkplaceId' => 1, 'selectedWorkplaceName' => 'Estación Centro', 'selectedWorkerId' => null, 'selectedDate' => '2026-11-19',
    'startDate' => '2026-11-19', 'endDate' => '2026-11-19',
    'workplaces' => [['id' => 1, 'nombre' => 'Estación Centro'], ['id' => 2, 'nombre' => 'Estación Norte']],
    'workerSelectOptions' => [['worker_id' => 558, 'full_name' => 'Trabajadora C01', 'employee_number' => 'C01-558']],
];
$rendered = $render($viewVars);
$assert(session_status() === PHP_SESSION_ACTIVE && is_string($c01SessionId) && $c01SessionId !== '',
    'C01 view fixture initializes the application session before rendering its CSRF token');
$tableEnd = strpos($rendered, '</table>');
$detailModal = strpos($rendered, 'id="journey-detail-701"');
$assert(str_contains($rendered, 'Trabajadora C01') && str_contains($rendered, 'Evaluación disponible')
    && str_contains($rendered, 'Trabajadora C01 · C01-558')
    && str_contains($rendered, 'Entrada 1') && str_contains($rendered, 'Salida 2')
    && str_contains($rendered, 'Estación Centro') && str_contains($rendered, 'Marcación adicional')
    && str_contains($rendered, '07:50–14:00') && str_contains($rendered, 'Horario asignado')
    && str_contains($rendered, '08:00:12') && str_contains($rendered, '2026-11-19 14:00:12')
    && str_contains($rendered, 'Vigente') && str_contains($rendered, 'Histórica')
    && str_contains($rendered, 'journey-search-toggle') && str_contains($rendered, 'journey-filter-workplace')
    && str_contains($rendered, 'Buscar jornadas laborales') && str_contains($rendered, 'Selecciona un periodo de hasta 31 días para consultar las jornadas laborales.')
    && str_contains($rendered, 'Diagnóstico técnico') && str_contains($rendered, 'Resumen de la jornada')
    && str_contains($rendered, 'Marcaciones de la jornada') && str_contains($rendered, 'Recepción')
    && str_contains($rendered, 'Entrada 1') && str_contains($rendered, 'Salida 1')
    && str_contains($rendered, 'Periodo de trabajo') && str_contains($rendered, 'Duración programada')
    && str_contains($rendered, 'Historial de evaluaciones') && str_contains($rendered, 'Evaluación de marcaciones')
    && str_contains($rendered, 'Evaluación de tiempo') && str_contains($rendered, 'Evaluación de marcaciones #2')
    && str_contains($rendered, '17:05:00')
    && $tableEnd !== false && $detailModal !== false && $detailModal > $tableEnd,
    'fixture rendering exposes the persisted detail/history modals after the DataTables table');
$assert(str_contains($rendered, 'Historial original de evaluaciones') && str_contains($rendered, 'Periodos de asistencia registrados')
    && str_contains($rendered, 'Periodos adicionales registrados') && str_contains($rendered, 'Resultados por periodo de trabajo'),
    'technical history and segment tables keep their complete, understandable headings');
$assert(str_contains($rendered, 'Tiempo trabajado original (segundos)') && str_contains($rendered, 'Candidatos fuera de horario (segundos)'),
    'original duration values and outside-schedule candidates remain available in technical diagnosis');
$assert(str_contains($rendered, 'Estado original de recepción') && str_contains($rendered, 'RECEIVED'),
    'the original punch reception code remains available in technical diagnosis');
$businessDetail = explode('<details id="journey-audit-detail-', $rendered, 2)[0];
$technicalDetailsStart = strpos($rendered, '<details id="journey-audit-detail-');
$assert($technicalDetailsStart !== false && preg_match('/<details id="journey-audit-detail-[^"]*"[^>]*open/', $rendered) !== 1
    && str_contains($rendered, '&quot;tipo_segmento&quot;') && !str_contains($businessDetail, '&quot;tipo_segmento&quot;')
    && !str_contains($businessDetail, 'PENDING_SYNC') && !str_contains($businessDetail, 'RECEIVED')
    && !str_contains($businessDetail, 'segmentos P1 persistidos'),
    'the schedule snapshot and raw processing codes are confined to the initially collapsed technical section');
$markingSection = explode('<h4 class="h6">Marcaciones de la jornada', $rendered, 2)[1] ?? '';
$markingSection = explode('<details class="mb-4" id="journey-evaluation-history-', $markingSection, 2)[0];
$assert(!str_contains($markingSection, '2026-11-19'), 'the workday date is not repeated for punches recorded on the same date');
$assert(str_contains($businessDetail, 'Evaluación de marcaciones #1') && str_contains($businessDetail, 'Evaluación de marcaciones #2')
    && str_contains($businessDetail, 'Marcaciones emparejadas') && str_contains($businessDetail, 'Evaluación disponible'),
    'the business history explains current and historical evaluations while preserving exact P2-to-P1 links');
$translatedHistory = $fixture;
$translatedHistory['pairing_history'][0]['estado_pareo'] = 'PENDING_SYNC_COMPLETION';
$translatedHistory['calculation_history'][0]['estado_calculo'] = 'PARTIAL_DATA';
$translatedHistoryHtml = $render(array_replace($viewVars, ['journeys' => [701 => $translatedHistory]]));
$translatedHistorySummary = explode('<details id="journey-audit-detail-', $translatedHistoryHtml, 2)[0];
$assert(str_contains($translatedHistorySummary, 'Pendiente de confirmar las marcaciones')
    && str_contains($translatedHistorySummary, 'Evaluación incompleta')
    && !str_contains($translatedHistorySummary, 'PENDING_SYNC_COMPLETION') && !str_contains($translatedHistorySummary, 'PARTIAL_DATA'),
    'known persisted results use administrative Spanish while their raw codes stay in technical diagnosis');
$pendingCalculationHistory = $fixture;
$pendingCalculationHistory['calculation_history'][0]['estado_calculo'] = 'PENDING_SYNC';
$pendingCalculationHtml = $render(array_replace($viewVars, ['journeys' => [701 => $pendingCalculationHistory]]));
$assert(str_contains(explode('<details id="journey-audit-detail-', $pendingCalculationHtml, 2)[0], 'Evaluación pendiente'),
    'PENDING_SYNC is translated to a neutral pending evaluation in the history');
$missingOutHistory = $fixture;
$missingOutHistory['pairing_history'][0]['estado_pareo'] = 'PARTIAL_MISSING_OUT';
$missingOutHistoryHtml = $render(array_replace($viewVars, ['journeys' => [701 => $missingOutHistory]]));
$assert(str_contains(explode('<details id="journey-audit-detail-', $missingOutHistoryHtml, 2)[0], 'Salida pendiente'),
    'PARTIAL_MISSING_OUT is translated without exposing the internal code');
$unlinkedHistory = $fixture;
$unlinkedHistory['calculation_history'][1]['id_pareo_jornada'] = 899;
$unlinkedHistoryHtml = $render(array_replace($viewVars, ['journeys' => [701 => $unlinkedHistory]]));
$assert(str_contains(explode('<details id="journey-audit-detail-', $unlinkedHistoryHtml, 2)[0], 'Vinculación no disponible'),
    'a P2 history row with no exact P1 reference is not paired with another evaluation');
$crossDayJourney = $fixture;
$crossDayJourney['schedule']['scheduled_start_utc'] = '2026-11-20 03:00:00';
$crossDayJourney['schedule']['scheduled_end_utc'] = '2026-11-20 10:00:00';
$crossDayJourney['schedule']['payload_segmentos_json'] = '[{"ordinal":1,"tipo_segmento":"WORK","hora_inicio_local":"21:00:00","hora_fin_local":"04:00:00","dia_offset_fin":1}]';
$crossDayHtml = $render(array_replace($viewVars, ['journeys' => [701 => $crossDayJourney]]));
$assert(str_contains($crossDayHtml, '2026-11-19 21:00–2026-11-20 04:00') && str_contains($crossDayHtml, '2026-11-20 04:00'),
    'assigned schedule presents the snapshot period end date when it crosses the workday boundary');
$crossDatePunchJourney = $fixture;
$crossDatePunchJourney['persisted_pairing_events'][] = [
    'pairing_role' => 'EXIT', 'segment_ordinal' => 1, 'event_uuid' => 'event-c01-next-day',
    'ocurrido_at_utc' => '2026-11-20 06:00:12',
    'local_time' => ['date' => '2026-11-20', 'time' => '00:00', 'time_seconds' => '00:00:12', 'utc' => '2026-11-20 06:00:12'],
    'processing_status' => 'RECEIVED',
];
$crossDatePunchHtml = $render(array_replace($viewVars, ['journeys' => [701 => $crossDatePunchJourney]]));
$crossDatePunchSection = explode('<h4 class="h6">Marcaciones de la jornada', $crossDatePunchHtml, 2)[1] ?? '';
$crossDatePunchSection = explode('<details class="mb-4" id="journey-evaluation-history-', $crossDatePunchSection, 2)[0];
$assert(str_contains($crossDatePunchSection, '2026-11-20'), 'a punch recorded on another local date displays its explicit date');
$invalidZoneJourney = $fixture;
$invalidZoneJourney['context']['timezone'] = 'America/Mexico_City/Invalid';
$invalidZoneHtml = $render(array_replace($viewVars, ['journeys' => [701 => $invalidZoneJourney]]));
$assert(str_contains($invalidZoneHtml, 'Horario local no disponible') && str_contains($invalidZoneHtml, '2026-11-19 13:50:00'),
    'invalid schedule timezone fails closed while the persisted UTC values remain in technical detail');
$missingZoneJourney = $fixture;
$missingZoneJourney['context']['timezone'] = null;
$missingZoneHtml = $render(array_replace($viewVars, ['journeys' => [701 => $missingZoneJourney]]));
$assert(str_contains($missingZoneHtml, 'Horario local no disponible'), 'missing schedule timezone does not fall back to the server timezone');
$knownPendingJourney = $fixture;
$knownPendingJourney['journey_status'] = 'PENDING_SYNC_COMPLETION';
$knownPendingJourney['p1_status'] = 'PENDING_SYNC_COMPLETION';
$knownPendingJourney['p2_status'] = 'PENDING_SYNC';
$knownPendingJourney['pairing']['estado_pareo'] = 'PENDING_SYNC_COMPLETION';
$knownPendingJourney['pairing']['segments'][0]['status'] = 'PARTIAL_MISSING_OUT';
$knownPendingJourney['calculation']['estado_calculo'] = 'PENDING_SYNC';
$knownPendingJourney['persisted_pairing_events'][] = [
    'pairing_role' => 'EXIT', 'event_uuid' => 'event-c01-out-unassigned', 'ocurrido_at_utc' => '2026-11-19 22:00:12',
    'local_time' => ['date' => '2026-11-19', 'time' => '16:00', 'time_seconds' => '16:00:12', 'utc' => '2026-11-19 22:00:12'],
    'processing_status' => 'RECEIVED',
];
$knownPendingHtml = $render(array_replace($viewVars, ['journeys' => [701 => $knownPendingJourney]]));
$knownPendingSummary = explode('<details id="journey-audit-detail-', $knownPendingHtml, 2)[0];
$assert(str_contains($knownPendingSummary, 'Salida pendiente') && str_contains($knownPendingSummary, 'Evaluación provisional')
    && !str_contains($knownPendingSummary, 'PENDING_SYNC') && !str_contains($knownPendingSummary, 'PARTIAL_MISSING_OUT'),
    'the exact persisted missing-exit case matches M01 wording and keeps technical codes out of the operational summary');
$assert(preg_match('/\b(?:P1|P2|J1|J2|Persistido|Asociaciones|Completitud|PENDING_SYNC_COMPLETION|PENDING_SYNC|PARTIAL_DATA|PARTIAL_MISSING_OUT)\b/i', $knownPendingSummary) !== 1,
    'operational summary avoids internal identifiers, raw states and database terminology');
$partialJourney = $knownPendingJourney;
$partialJourney['pairing']['segments'][0]['status'] = 'PARTIAL_DATA';
$partialHtml = $render(array_replace($viewVars, ['journeys' => [701 => $partialJourney]]));
$partialSummary = explode('<details id="journey-audit-detail-', $partialHtml, 2)[0];
$assert(str_contains($partialSummary, 'Evaluación pendiente') && !str_contains($partialSummary, 'Salida pendiente')
    && str_contains($partialSummary, 'Evaluación provisional'), 'partial data without missing-exit evidence stays neutral and provisional');
$insufficientJourney = $knownPendingJourney;
$insufficientJourney['pairing']['segments'] = [];
$insufficientJourney['persisted_pairing_events'] = [];
$insufficientHtml = $render(array_replace($viewVars, ['journeys' => [701 => $insufficientJourney]]));
$insufficientSummary = explode('<details id="journey-audit-detail-', $insufficientHtml, 2)[0];
$assert(str_contains($insufficientSummary, 'Evaluación pendiente') && !str_contains($insufficientSummary, 'Salida pendiente'),
    'pending statuses without sufficient persisted classification remain neutral');
$unclassifiedJourney = $knownPendingJourney;
$unclassifiedJourney['persisted_pairing_events'][] = [
    'event_uuid' => 'event-c01-unclassified', 'ocurrido_at_utc' => '2026-11-19 22:05:12',
    'local_time' => ['date' => '2026-11-19', 'time' => '16:05', 'time_seconds' => '16:05:12', 'utc' => '2026-11-19 22:05:12'],
    'processing_status' => 'RECEIVED',
];
$unclassifiedHtml = $render(array_replace($viewVars, ['journeys' => [701 => $unclassifiedJourney]]));
$unclassifiedSummary = explode('<details id="journey-audit-detail-', $unclassifiedHtml, 2)[0];
$assert(str_contains($unclassifiedSummary, 'Evaluación pendiente') && !str_contains($unclassifiedSummary, 'Salida pendiente'),
    'a fully unclassified persisted event prevents the specific pending-exit label');
$incompleteWithBothSlots = $fixture;
$incompleteWithBothSlots['p1_status'] = 'EXACT_PAIR';
$incompleteWithBothSlots['p2_status'] = 'PENDING_SYNC';
$incompleteWithBothSlots['calculation']['estado_calculo'] = 'PENDING_SYNC';
$incompleteWithBothSlots['pairing']['segments'][0]['status'] = 'EXACT_PAIR';
$incompleteWithBothSlots['persisted_pairing_events'][] = [
    'pairing_role' => 'EXIT', 'segment_ordinal' => 1, 'event_uuid' => 'event-c01-out',
    'ocurrido_at_utc' => '2026-11-19 22:00:12',
    'local_time' => ['date' => '2026-11-19', 'time' => '16:00', 'time_seconds' => '16:00:12', 'utc' => '2026-11-19 22:00:12'],
    'processing_status' => 'RECEIVED',
];
$incompleteBothHtml = $render(array_replace($viewVars, ['journeys' => [701 => $incompleteWithBothSlots]]));
$incompleteBothSummary = explode('<details id="journey-audit-detail-', $incompleteBothHtml, 2)[0];
$assert(str_contains($incompleteBothSummary, 'Evaluación pendiente') && !str_contains($incompleteBothSummary, 'Salida pendiente')
    && str_contains($incompleteBothSummary, 'Evaluación provisional'), 'both classified slots do not make a pending evaluation definitive');
$assert(str_contains($rendered, 'Evaluación disponible') && !str_contains(explode('<details id="journey-audit-detail-', $rendered, 2)[0], 'Evaluación provisional'),
    'calculated result is definitive and has no provisional indicator');
$unknownStatusJourney = $fixture;
$unknownStatusJourney['journey_status'] = 'FUTURE_P2_STATE';
$unknownStatusJourney['p1_status'] = 'FUTURE_P1_STATE';
$unknownStatusJourney['p2_status'] = 'FUTURE_P2_STATE';
$unknownStatusJourney['pairing']['estado_pareo'] = 'FUTURE_P1_STATE';
$unknownStatusJourney['calculation']['estado_calculo'] = 'FUTURE_P2_STATE';
$unknownStatusHtml = $render(array_replace($viewVars, ['journeys' => [701 => $unknownStatusJourney]]));
$unknownStatusSummary = explode('<details id="journey-audit-detail-', $unknownStatusHtml, 2)[0];
$assert(str_contains($unknownStatusSummary, 'Evaluación pendiente') && !str_contains($unknownStatusSummary, 'FUTURE_P1_STATE')
    && str_contains($unknownStatusHtml, 'FUTURE_P1_STATE') && str_contains($unknownStatusHtml, 'FUTURE_P2_STATE'),
    'unknown status stays neutral while raw persisted values remain available technically');
$durationCases = [22200 => '6 h 10 min', 28800 => '8 h', 3600 => '1 h', 1800 => '30 min', 0 => '0 min'];
foreach ($durationCases as $seconds => $expectedDuration) {
    $durationJourney = $fixture;
    $durationJourney['calculation']['segundos_trabajados_totales'] = $seconds;
    $durationJourney['calculation']['segundos_programados_totales'] = $seconds;
    $durationHtml = $render(array_replace($viewVars, ['journeys' => [701 => $durationJourney]]));
    $durationSummary = explode('<details id="journey-audit-detail-', $durationHtml, 2)[0];
    $assert(str_contains($durationSummary, $expectedDuration), 'persisted duration ' . $seconds . ' seconds displays as ' . $expectedDuration);
}
$nullDurationJourney = $fixture;
$nullDurationJourney['calculation']['segundos_trabajados_totales'] = null;
$nullDurationJourney['calculation']['segundos_programados_totales'] = null;
$nullDurationHtml = $render(array_replace($viewVars, ['journeys' => [701 => $nullDurationJourney]]));
$nullDurationSummary = explode('<details id="journey-audit-detail-', $nullDurationHtml, 2)[0];
$assert(str_contains($nullDurationSummary, 'No disponible') && !str_contains($nullDurationSummary, '0 min'),
    'null persisted durations remain unavailable and are not converted to zero');
$assert(str_contains($viewSource, 'checador-attendance-status-badge')
    && str_contains($portalTablesCssSource, 'table#journey-results-table > tbody > tr.selected .journey-status-badge'),
    'journey badge reuses the M01 status style and keeps readable contrast on selected rows');
$emptyRendered = $render([
    'state' => 'success', 'stateMessage' => '', 'journeys' => [], 'journeyErrors' => [],
    'journeyPagination' => ['page' => 1, 'total_records' => 0, 'total_pages' => 1], 'excludedUnverifiedCount' => 0,
    'selectedWorkplaceId' => 1, 'selectedWorkerId' => null, 'startDate' => '2026-11-19', 'endDate' => '2026-11-19',
    'workerSelectOptions' => [['worker_id' => 558, 'full_name' => 'Trabajadora C01', 'employee_number' => 'C01-558']],
]);
$assert(str_contains($emptyRendered, 'No existen jornadas procesadas para los filtros seleccionados.')
    && str_contains($emptyRendered, 'Trabajadora C01 · C01-558')
    && !str_contains($emptyRendered, 'FALTA') && !str_contains($emptyRendered, 'cero horas'),
    'authorized roster remains available and empty journey results do not imply absence or zero hours');
$errorRendered = $render([
    'state' => 'error', 'stateMessage' => 'La lectura falló.', 'journeys' => [], 'journeyErrors' => [],
    'journeyPagination' => ['page' => 1, 'total_records' => 0, 'total_pages' => 0], 'excludedUnverifiedCount' => 0,
    'selectedWorkplaceId' => 1, 'selectedWorkerId' => null, 'startDate' => '2026-11-19', 'endDate' => '2026-11-19',
    'workerSelectOptions' => [],
]);
$assert(str_contains($errorRendered, 'La lectura falló.') && str_contains($errorRendered, 'id="journey-search-modal"'),
    'filter modal remains available after a query error so the user can correct or retry filters');

$pairingRevisions = [
    ['id' => 10, 'id_jornada_programada' => 9, 'revision_numero' => 1, 'supercedido_por_id' => null],
    ['id' => 14, 'id_jornada_programada' => 9, 'revision_numero' => 2, 'supercedido_por_id' => null],
    ['id' => 15, 'id_jornada_programada' => 9, 'revision_numero' => 3, 'supercedido_por_id' => null],
    ['id' => 16, 'id_jornada_programada' => 9, 'revision_numero' => 4, 'supercedido_por_id' => null],
];
$currentPairing = ChecadorJourneySqlReadService::selectCurrentPairing($pairingRevisions);
$assert(($currentPairing['status'] ?? '') === 'ready' && (int) ($currentPairing['revision']['id'] ?? 0) === 16
    && (int) ($currentPairing['revision']['revision_numero'] ?? 0) === 4,
    'Jornada 9 selects pairing 16/revision 4 when all four append-only rows have NULL supersession pointers');
$currentPairingWithPointers = ChecadorJourneySqlReadService::selectCurrentPairing([
    ['id' => 10, 'id_jornada_programada' => 9, 'revision_numero' => 1, 'supercedido_por_id' => 999],
    ['id' => 16, 'id_jornada_programada' => 9, 'revision_numero' => 4, 'supercedido_por_id' => null],
]);
$assert(($currentPairingWithPointers['status'] ?? '') === 'ready'
    && (int) ($currentPairingWithPointers['revision']['id'] ?? 0) === 16,
    'optional supersession pointers do not change maximum-revision selection or require a chain');
$ambiguousCurrentPairing = ChecadorJourneySqlReadService::selectCurrentPairing([
    ['id' => 16, 'id_jornada_programada' => 9, 'revision_numero' => 4, 'supercedido_por_id' => null],
    ['id' => 17, 'id_jornada_programada' => 9, 'revision_numero' => 4, 'supercedido_por_id' => null],
]);
$assert(($ambiguousCurrentPairing['status'] ?? '') === 'invalid' && ($ambiguousCurrentPairing['revision'] ?? null) === null,
    'duplicate maximum P1 revisions are rejected without arbitrary selection');
$duplicateNonMaximum = ChecadorJourneySqlReadService::selectCurrentPairing([
    ['id' => 10, 'id_jornada_programada' => 9, 'revision_numero' => 1, 'supercedido_por_id' => null],
    ['id' => 11, 'id_jornada_programada' => 9, 'revision_numero' => 1, 'supercedido_por_id' => null],
    ['id' => 16, 'id_jornada_programada' => 9, 'revision_numero' => 4, 'supercedido_por_id' => null],
]);
$assert(($duplicateNonMaximum['status'] ?? '') === 'invalid', 'duplicate P1 revision identity is rejected even below the maximum');
$assert((ChecadorJourneySqlReadService::selectCurrentPairing([])['status'] ?? '') === 'missing', 'a journey without P1 remains a neutral missing result');
$singlePairing = ChecadorJourneySqlReadService::selectCurrentPairing([
    ['id' => 16, 'id_jornada_programada' => 9, 'revision_numero' => 4, 'supercedido_por_id' => null],
]);
$assert(($singlePairing['status'] ?? '') === 'ready' && (int) ($singlePairing['revision']['id'] ?? 0) === 16,
    'one available P1 revision is selected without requiring supersession metadata');
$localTimeResolver = new ReflectionMethod(ChecadorJourneySqlReadService::class, 'localTimeFromHistoricalVersions');
$localTimeResolver->setAccessible(true);
$localAtCapture = $localTimeResolver->invoke(null, ['ocurrido_at_utc' => '2026-11-30 06:00:12'], [
    ['timezone_iana' => 'America/Mexico_City', 'valido_desde' => '2026-01-01 00:00:00', 'valido_hasta' => null],
]);
$assert(($localAtCapture['date'] ?? '') === '2026-11-30' && ($localAtCapture['time_seconds'] ?? '') === '00:00:12'
    && ($localAtCapture['utc'] ?? '') === '2026-11-30 06:00:12',
    'capture time uses the unique historical IANA zone and preserves UTC seconds');
$crossDateLocalTime = $localTimeResolver->invoke(null, ['ocurrido_at_utc' => '2026-11-30 04:00:09'], [
    ['timezone_iana' => 'America/Mexico_City', 'valido_desde' => '2026-01-01 00:00:00', 'valido_hasta' => null],
]);
$assert(($crossDateLocalTime['date'] ?? '') === '2026-11-29' && ($crossDateLocalTime['time_seconds'] ?? '') === '22:00:09',
    'capture conversion reports the local calendar date when it differs from UTC');
$ambiguousLocalTime = $localTimeResolver->invoke(null, ['ocurrido_at_utc' => '2026-11-30 06:00:12'], [
    ['timezone_iana' => 'America/Mexico_City', 'valido_desde' => '2026-01-01 00:00:00', 'valido_hasta' => null],
    ['timezone_iana' => 'America/Cancun', 'valido_desde' => '2026-11-01 00:00:00', 'valido_hasta' => null],
]);
$assert($ambiguousLocalTime === null, 'overlapping historical timezone versions fail closed');
$currentCalculation = ChecadorJourneySqlReadService::selectCurrentCalculation([
    ['id' => 10, 'id_jornada_programada' => 9, 'id_pareo_jornada' => 10, 'revision_numero' => 1],
    ['id' => 14, 'id_jornada_programada' => 9, 'id_pareo_jornada' => 14, 'revision_numero' => 2],
    ['id' => 15, 'id_jornada_programada' => 9, 'id_pareo_jornada' => 15, 'revision_numero' => 3],
], 15, 9);
$assert(($currentCalculation['status'] ?? '') === 'ready' && (int) ($currentCalculation['revision']['id'] ?? 0) === 15
    && (int) ($currentCalculation['revision']['id_pareo_jornada'] ?? 0) === 15,
    'P2 selection requires the exact effective P1 reference');
$staleCalculation = ChecadorJourneySqlReadService::selectCurrentCalculation([
    ['id' => 10, 'id_jornada_programada' => 9, 'id_pareo_jornada' => 10, 'revision_numero' => 1],
    ['id' => 14, 'id_jornada_programada' => 9, 'id_pareo_jornada' => 14, 'revision_numero' => 2],
], 15, 9);
$assert(($staleCalculation['status'] ?? '') === 'missing' && ($staleCalculation['revision'] ?? null) === null,
    'a latest J2 linked to an older P1 is not reused as current');
$assert(App\Services\ChecadorAttendanceProjection::persistedJourneyStatus([
    'p1_status' => 'EXACT_PAIR', 'p2_status' => null, 'pairing_current_status' => 'ready',
]) === 'calculation_pending', 'missing J2 for the effective P1 is presented as pending calculation');
$statusMessageMethod = new ReflectionMethod(ChecadorController::class, 'persistedJourneyStatusMessage');
$statusMessageMethod->setAccessible(true);
$assert(str_contains((string) $statusMessageMethod->invoke(null, [
    'p1_status' => 'EXACT_PAIR', 'p2_status' => null, 'pairing_current_status' => 'ready',
]), 'P2: pendiente para el pareo vigente'), 'M01 detail identifies that the effective P1 has no matching current P2');

$assert(ChecadorJourneySqlReadService::membershipConfirmsWorkplace([
    'status' => 'RESOLVED_SINGLE', 'assignments' => [['workplace_id' => 1]],
], 1), 'historical membership accepts one exact authorized workplace');
$assert(!ChecadorJourneySqlReadService::membershipConfirmsWorkplace([
    'status' => 'RESOLVED_MULTIPLE', 'assignments' => [['workplace_id' => 1], ['workplace_id' => 2]],
], 1), 'historical membership rejects overlapping workplaces instead of leaking rows');
$assert(!ChecadorJourneySqlReadService::membershipConfirmsWorkplace([
    'status' => 'RESOLVED_SINGLE', 'assignments' => [['workplace_id' => 2]],
], 1), 'historical membership rejects a different canonical workplace');

$denied = (new ChecadorJourneySqlReadService(static fn(int $id): bool => false))->read(1, '2026-11-19', '2026-11-19');
$assert(($denied['error'] ?? '') === 'permission_denied', 'service rejects an unauthorized locality before querying');
$invalidRange = (new ChecadorJourneySqlReadService(static fn(int $id): bool => true))->read(1, '2026-11-20', '2026-11-01');
$assert(($invalidRange['error'] ?? '') === 'invalid_date_range', 'invalid and reversed ranges fail closed');

$projectMethod = new ReflectionMethod(ChecadorJourneySqlReadService::class, 'projectJourney');
$projectMethod->setAccessible(true);
$selectedPairingFixture = [
    'id' => (int) $currentPairing['revision']['id'], 'revision_numero' => 4,
    'estado_pareo' => 'PARTIAL_MISSING_OUT',
    'segments' => [['id' => 3001, 'ordinal' => 1, 'status' => 'PARTIAL_MISSING_OUT']],
    'associated_events' => [
        ['id_pareo_segmento' => 3001, 'rol_marcacion' => 'ENTRY', 'event' => ['event_uuid' => 'c01-entry-current', 'ocurrido_at_utc' => '2026-11-25 12:05:00']],
        ['id_pareo_segmento' => null, 'rol_marcacion' => 'SURPLUS', 'event' => ['event_uuid' => 'c01-extra-current', 'ocurrido_at_utc' => '2026-11-25 20:30:00']],
    ],
];
$projectedFixture = $projectMethod->invoke(new ChecadorJourneySqlReadService(static fn(int $id): bool => true), [
    'journey_id' => 701, 'worker_id' => 558, 'worker_name' => 'Fixture C01/M01', 'workplace_id' => 1,
    'work_date' => '2026-11-25',
    'row' => (object) [
        'tipo_jornada' => 'SCHEDULED', 'payload_segmentos_json' => '[{"ordinal":1,"hora_inicio_local":"06:00:00","hora_fin_local":"14:00:00"}]',
        'scheduled_start_utc' => '2026-11-25 12:00:00', 'scheduled_end_utc' => '2026-11-25 20:00:00',
        'timezone_local' => 'America/Mexico_City', 'creado_at_utc' => '2026-11-25 12:00:00', 'actualizado_at_utc' => '2026-11-25 12:00:00',
    ],
], [
    'pairing_status' => 'ready',
    'pairing' => $selectedPairingFixture,
    'calculation' => null,
    'pairing_history' => [], 'calculation_history' => [],
]);
$assert(is_array($projectedFixture)
    && (int) ($projectedFixture['pairing']['id'] ?? 0) === 16
    && ($projectedFixture['persisted_pairing_events'][0]['pairing_role'] ?? '') === 'ENTRY'
    && ($projectedFixture['persisted_pairing_events'][0]['segment_ordinal'] ?? 0) === 1
    && !array_key_exists('segment_ordinal', $projectedFixture['persisted_pairing_events'][1] ?? [])
    && ($projectedFixture['p2_status'] ?? null) === null
    && ($projectedFixture['p1_status'] ?? '') === 'PARTIAL_MISSING_OUT',
    'M01 current projection contains only the MAX P1 associations and preserves SURPLUS without slot metadata');
$projectedM01Fixture = App\Services\ChecadorAttendanceProjection::workerRow(
    ['worker_id' => 558, 'full_name' => 'Fixture C01/M01'], [], $projectedFixture, 'America/Mexico_City'
);
$assert(($projectedM01Fixture['slots']['ENTRY:1']['event']['event_uuid'] ?? '') === 'c01-entry-current'
    && $projectedM01Fixture['slots']['EXIT:1']['event'] === null
    && ($projectedM01Fixture['additional_events'][0]['event_uuid'] ?? '') === 'c01-extra-current'
    && ($projectedM01Fixture['status'] ?? '') === 'calculation_pending',
    'M01 consumes current persisted P1 slots, keeps SURPLUS additional, and marks missing current P2 pending');
$duplicateProjection = App\Services\ChecadorAttendanceProjection::workerRow(
    ['worker_id' => 558, 'full_name' => 'Fixture C01/M01'],
    [['event_uuid' => 'raw-entry'], ['event_uuid' => 'raw-entry']],
    ['pairing_current_status' => 'missing'], 'America/Mexico_City'
);
$assert(count($duplicateProjection['additional_events'] ?? []) === 1
    && count(array_unique(array_column($duplicateProjection['additional_events'], 'event_uuid'))) === 1,
    'M01 deduplicates repeated event associations in the current worker projection');
$assert(str_contains($controllerSource, '$rosterById[$profileId] = $rosterById[$profileId] ?? $profile;')
    && str_contains($controllerSource, '$attendanceRows[$workerId] = $row;'),
    'M01 roster and attendance projections key rows by canonical worker ID to prevent duplicate collaborators');

// Real SQL checks are performed by the explicit isolated MariaDB runner. This
// regression must never load the developer's .env or query an external roster.
if (!getenv('CHECADOR_C01_ISOLATED_DB')) {
    echo "SKIP isolated MariaDB assertions (run tests/run_checador_c01_isolated_mariadb.sh)\n";
} else {
    require_once __DIR__ . '/support/checador_c01_isolated_database.php';
    $isolated = checadorC01InitializeIsolatedDatabase();
    if (($isolated['ok'] ?? false) !== true) echo 'C01_ISOLATION_ERROR: ' . preg_replace('/[^a-z0-9_]/i', '', (string) ($isolated['error'] ?? 'unknown'))
        . ';exception=' . preg_replace('/[^a-z0-9_\\\\]/i', '', (string) ($isolated['exception_class'] ?? 'unknown'))
        . ';code=' . preg_replace('/[^a-z0-9_]/i', '', (string) ($isolated['exception_code'] ?? 'unknown'))
        . ';socket_exists=' . (!empty($isolated['socket_exists']) ? 'yes' : 'no')
        . ';socket_type=' . preg_replace('/[^a-z0-9_]/i', '', (string) ($isolated['socket_file_type'] ?? 'unknown'))
        . ';detail=' . preg_replace('/[^a-z0-9_ .:;\[\]\/\-]/i', '', (string) ($isolated['exception_message'] ?? '')) . "\n";
    if (($isolated['ok'] ?? false) !== true && isset($isolated['data_dir_ok'])) echo 'C01_ISOLATION_CHECKS: ' . implode(',', array_map(static fn(string $key): string => $key . '=' . ((bool) $isolated[$key] ? '1' : '0'), ['data_dir_ok', 'socket_ok', 'network_ok', 'port_ok', 'database_ok'])) . "\n";
    $assert(($isolated['ok'] ?? false) === true, 'isolated MariaDB is verified before C01 SQL reads');
    if (($isolated['ok'] ?? false) === true) {
        $realRead = (new ChecadorJourneySqlReadService(
            static fn(int $id): bool => true,
            static fn(int $workerId, int $workplaceId, string $effective, string $recorded): array => [
                'status' => 'RESOLVED_SINGLE', 'assignments' => [['workplace_id' => $workplaceId]],
            ],
            static fn(): DateTimeImmutable => new DateTimeImmutable('2026-11-20 12:00:00', new DateTimeZone('UTC'))
        ))->read(1, '2026-11-19', '2026-11-19');
        $assert(($realRead['ok'] ?? false) === true, 'isolated MariaDB C01 read completes without mutation');
        $assert(isset($realRead['data']['pagination']) && is_array($realRead['data']['journeys'] ?? null), 'isolated MariaDB result has stable rows and pagination shape');
    }
}

if ($c01SessionStarted && session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
    $c01SessionFile = rtrim($c01SessionPath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'sess_' . $c01SessionId;
    if (is_file($c01SessionFile)) @unlink($c01SessionFile);
}

printf("CHECADOR_C01_SQL_READ_RESULT: %d PASS / %d FAIL\n", $passes, $fails);
exit($fails === 0 ? 0 : 1);
