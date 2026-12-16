<?php
declare(strict_types=1);
require __DIR__ . '/../vendor/autoload.php';

$capsule = new \Illuminate\Database\Capsule\Manager();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$capsule->setAsGlobal();
$capsule->bootEloquent();

$weekStart = '2026-11-30';
$weekDates = \App\Services\ChecadorWeeklyScheduleService::dates($weekStart);
$selectedWorkplaceId = 1;
$selectedWorkplaceName = 'Estación de prueba';
$_SESSION = [];
$moduleStationSelector = '<div data-station-control>Estación de prueba</div>';
$stateMessage = '';
$todayLocal = gmdate('Y-m-d');
$weeklyRows = [[
    'worker_id'=>7, 'name'=>'Persona de prueba', 'employee_number'=>'E-007',
    'days'=>['2026-11-30'=>['status'=>'evaluated','schedule'=>['nombre'=>'Turno nocturno','source'=>'persisted_coverage','horario_local'=>['segmentos'=>[['hora_inicio_local'=>'08:00','hora_fin_local'=>'12:00'],['hora_inicio_local'=>'13:00','hora_fin_local'=>'17:00']]]],'authorized_lateness'=>true,'incidence_count'=>1,
        'slots'=>['ENTRY:1'=>['time_local'=>['time'=>'08:10']], 'EXIT:2'=>['time_local'=>['time'=>'17:05']]],
        'schedule_differences'=>['Llegada +10 min','Salida −15 min'],
        'administrative_evaluation'=>['status'=>'FALTA','human_review_status'=>'REVIEWED_APPROVED']]],
    'projection'=>['days'=>['2026-11-30'=>['seconds'=>28800]],'partial_seconds'=>28800], 'total_seconds'=>null,
]];
ob_start();
require __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/weekly-attendance.php';
$html = (string) ob_get_clean();
$checks = [
    'seven dates' => count($weekDates) === 7 && str_contains($html, '6 dic 2026'),
    'authorized worker identity and searchable employee number' => str_contains($html, 'Persona de prueba') && str_contains($html, 'E-007') && str_contains($html, 'Colaborador o número'),
    'institutional station selector stays in the shell, outside period filters' => !str_contains($html, 'data-station-control') && str_contains($html, 'weekly-worker-search') && str_contains($html, 'Navegación de periodos')
        && str_contains((string) file_get_contents(__DIR__ . '/../app/Views/layouts/departamento-operativo.php'), 'if (!empty($moduleStationSelector)):')
        && !str_contains((string) file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php'), "'moduleStationSelectorInline' => true"),
    'persisted time and partial total' => str_contains($html, '8 h 00 min') && str_contains($html, 'Parcial'),
    'compact cell shows schedule, identified real marks and authorized incidence' => str_contains($html, 'E 08:10 · S 17:05') && str_contains($html, '08:00–12:00') && str_contains($html, '13:00–17:00') && str_contains($html, 'Retardo autorizado') && str_contains($html, 'data-weekly-detail-modal') && str_contains($html, 'role="button"') && !str_contains($html, '>Detalle</button>') && !str_contains($html, 'btn-link'),
    'weekly view uses native compact table and soft institutional badges without inline styles' => str_contains($html, 'table table-sm table-striped table-bordered') && str_contains($html, 'portal-table')
        && str_contains($html, 'bg-success-subtle border border-success-subtle text-body-emphasis') && !str_contains($html, 'style='),
    'DataTables restores 25 row selector, ascending name order and subtle current-day header hook' => str_contains((string) file_get_contents(__DIR__ . '/../public/assets/js/departamento-operativo/2-recursos-humanos/checador.weekly-attendance.init.js'), 'lengthChange: true')
        && str_contains((string) file_get_contents(__DIR__ . '/../public/assets/js/departamento-operativo/2-recursos-humanos/checador.weekly-attendance.init.js'), 'lengthMenu: [25, 50, 75, 100]')
        && str_contains((string) file_get_contents(__DIR__ . '/../public/assets/js/departamento-operativo/2-recursos-humanos/checador.weekly-attendance.init.js'), "order: [[0, 'asc']]")
        && str_contains($html, 'data-weekly-date='),
    'search control is compact and aligned to the right with existing utilities' => str_contains($html, 'w-auto flex-grow-0 ms-auto'),
    'weekly detail button semantics support keyboard activation in existing script' => str_contains((string) file_get_contents(__DIR__ . '/../public/assets/js/departamento-operativo/2-recursos-humanos/checador.weekly-attendance.init.js'), "['Enter', ' ']")
        && str_contains((string) file_get_contents(__DIR__ . '/../public/assets/js/departamento-operativo/2-recursos-humanos/checador.weekly-attendance.init.js'), 'handleKeydown(event)'),
    'period navigation contains no hash detail links' => str_contains($html, "navigatePeriod('previous')") && str_contains($html, "navigatePeriod('next')") && !str_contains($html, '#detalle='),
    'axios routes preserve authorized server scope' => str_contains((string) file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php'), 'asistencia-semanal/data')
        && str_contains((string) file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php'), 'asistencia-semanal/detalle')
        && str_contains((string) file_get_contents(__DIR__ . '/../routes/web.php'), "Route::auth(['ChecadorController', 'weeklyAttendanceData'])")
        && str_contains((string) file_get_contents(__DIR__ . '/../routes/web.php'), "Route::auth(['ChecadorController', 'weeklyAttendanceDetail'])"),
    'route and server scope' => str_contains((string) file_get_contents(__DIR__ . '/../routes/web.php'), "'/recursos-humanos/checador/asistencia-semanal'")
        && str_contains((string) file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php'), "ChecadorAccessService::authorize(\$workplaceId)")
        && str_contains((string) file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php'), "requireWeeklyJsonRequest()")
        && str_contains((string) file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php'), 'authorizeIncidenceRead')
        && str_contains((string) file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php'), 'ChecadorWeeklyAttendanceProjection::summarize'),
    'table and modal consume the same persisted seconds projection' => str_contains((string) file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php'), 'ChecadorPayrollAttendanceProjection::summarize($dates, $journeys, $confirmedRestDates)')
        && str_contains((string) file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php'), 'ChecadorWeeklyAttendanceProjection::summarize($dayMonday')
        && str_contains((string) file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php'), "\$confirmedSeconds = is_int(\$dayProjection['seconds'] ?? null) ? \$dayProjection['seconds'] : null")
        && str_contains((string) file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php'), "'confirmed_seconds' => \$confirmedSeconds")
        && str_contains((string) file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php'), "'attendance_presentation' => \$attendancePresentation")
        && str_contains((string) file_get_contents(__DIR__ . '/../public/assets/js/departamento-operativo/2-recursos-humanos/checador.weekly-attendance.init.js'), "this.formatSeconds(source.confirmed_seconds)")
        && str_contains($html, 'Horas trabajadas') && str_contains($html, 'Estado de la jornada'),
    'modal matches the weekly table badges without secondary technical labels' => str_contains((string) file_get_contents(__DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/weekly-attendance.php'), 'ChecadorAttendanceResultPresentation::classify')
        && str_contains((string) file_get_contents(__DIR__ . '/../app/Services/ChecadorAttendanceResultPresentation.php'), "'bg-danger-subtle border border-danger-subtle text-body-emphasis'")
        && str_contains((string) file_get_contents(__DIR__ . '/../public/assets/js/departamento-operativo/2-recursos-humanos/checador.weekly-attendance.init.js'), 'source.attendance_presentation')
        && !str_contains($html, 'Técnico:') && !str_contains($html, 'Resultado técnico persistido')
        && !str_contains($html, 'Indicador técnico provisional')
        && str_contains($html, "x-if=\"detail.statusLabel !== 'Retardo autorizado' || detail.authorizedLateness\"")
        && !str_contains($html, 'template x-if="detail.authorizedLateness"'),
    'institutional breadcrumbs and period title are provided by Portal3 shell' => str_contains((string) file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php'), "Breadcrumb::add('Asistencia por periodo', '')")
        && !str_contains((string) file_get_contents(__DIR__ . '/../app/Views/layouts/departamento-operativo.php'), 'moduleStationSelectorInline'),
];
foreach ($checks as $label => $ok) { if (!$ok) throw new RuntimeException($label); echo "PASS $label\n"; }
$testDate = '2026-12-05';
$weeklyRows[0]['days']['2026-11-30']['authorized_lateness'] = false;
$weeklyRows[0]['days']['2026-11-30']['incidence_count'] = 0;
$weeklyRows[0]['days'][$testDate] = [
    'status' => 'evaluated',
    'schedule' => ['estado_jornada' => 'SCHEDULED', 'nombre' => 'Turno matutino', 'horario_local' => ['segmentos' => [
        ['tipo_segmento' => 'WORK', 'hora_inicio_local' => '06:00', 'hora_fin_local' => '14:00'],
    ]]],
    'slots' => ['ENTRY:1' => ['time_local' => ['time' => '09:01']], 'EXIT:1' => ['time_local' => ['time' => '14:03']]],
    'automatic_lateness' => ['status' => 'RETARDO'],
    'authorized_lateness' => false,
    'incidence_count' => 1,
];
$weeklyRows[0]['projection']['days'][$testDate] = ['status' => 'evaluated', 'seconds' => 18116];
$weeklyRows[0]['projection']['partial_seconds'] = 74953;
$renderTable = static function () use (&$weekStart, &$weekDates, &$weeklyRows, $selectedWorkplaceId, $selectedWorkplaceName, $moduleStationSelector, $stateMessage): string {
    ob_start();
    require __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/weekly-attendance.php';
    return (string) ob_get_clean();
};
$cellFor = static function (string $html, string $date): string {
    return preg_match('/<td\\b(?=[^>]*data-weekly-detail)(?=[^>]*data-date="' . preg_quote($date, '/') . '")[^>]*>.*?<\\/td>/s', $html, $matches) === 1
        ? $matches[0] : '';
};
$retardoHtml = $renderTable();
 $retardoCell = $cellFor($retardoHtml, $testDate);
if (!str_contains($retardoCell, '06:00–14:00') || !str_contains($retardoCell, 'E 09:01 · S 14:03')
    || !str_contains($retardoCell, '>Retardo</span>') || !str_contains($retardoCell, '5 h 01 min')
    || !str_contains($retardoCell, 'Horas trabajadas confirmadas: 5 h 01 min')
    || !str_contains($retardoHtml, '20 h 49 min') || !str_contains($retardoHtml, 'Parcial')
    || str_contains($retardoCell, 'Retardo autorizado')) {
    throw new RuntimeException('persisted definitive lateness and seconds are not shown consistently in the weekly cell');
}
echo "PASS definitive persisted retardo and hours are visible directly in the cell\n";

$weeklyRows[0]['days'][$testDate]['automatic_lateness'] = ['status' => 'PROVISIONAL', 'provisional_indicator' => 'POSIBLE_RETARDO'];
$weeklyRows[0]['days'][$testDate]['status'] = 'incomplete';
$weeklyRows[0]['projection']['days'][$testDate]['seconds'] = null;
$provisionalHtml = $renderTable();
 $provisionalCell = $cellFor($provisionalHtml, $testDate);
if (!str_contains($provisionalCell, '>Posible retardo</span>') || str_contains($provisionalCell, '>Retardo</span>')
    || str_contains($provisionalCell, 'Horas trabajadas confirmadas:')) {
    throw new RuntimeException('provisional lateness was promoted to a definitive result or confirmed hours');
}
echo "PASS provisional retardo stays distinct and contributes no confirmed hours\n";

$weeklyRows[0]['days'][$testDate]['automatic_lateness'] = ['status' => 'RETARDO'];
$weeklyRows[0]['days'][$testDate]['status'] = 'incomplete';
$weeklyRows[0]['projection']['days'][$testDate]['seconds'] = null;
$incompleteLatenessHtml = $renderTable();
if (str_contains($cellFor($incompleteLatenessHtml, $testDate), '>Retardo</span>')) throw new RuntimeException('incomplete journey was shown as confirmed retardo');
echo "PASS incomplete journey cannot show definitive retardo\n";

$weeklyRows[0]['days'][$testDate]['automatic_lateness'] = [];
$weeklyRows[0]['days'][$testDate]['status'] = 'evaluated';
$weeklyRows[0]['days'][$testDate]['incidence_count'] = 0;
$weeklyRows[0]['projection']['days'][$testDate]['seconds'] = 28800;
$normalHtml = $renderTable();
 $normalCell = $cellFor($normalHtml, $testDate);
if (!str_contains($normalCell, '>Confirmado</span>') || !str_contains($normalCell, '8 h 00 min')) {
    throw new RuntimeException('normal confirmed journey does not show its persisted hours');
}
echo "PASS normal confirmed journey shows persisted hours in its cell\n";

$weeklyRows[0]['days'][$testDate]['automatic_lateness'] = ['status' => 'RETARDO'];
$weeklyRows[0]['days'][$testDate]['authorized_lateness'] = true;
$weeklyRows[0]['projection']['days'][$testDate]['seconds'] = 23191;
$authorizedHtml = $renderTable();
 $authorizedCell = $cellFor($authorizedHtml, $testDate);
if (!str_contains($authorizedCell, '>Retardo autorizado</span>') || !str_contains($authorizedCell, '6 h 26 min')) {
    throw new RuntimeException('effective authorized lateness does not preserve the technical hours in the cell');
}
echo "PASS effective authorized retardo retains its persisted worked hours\n";

$weeklyRows[0]['days'][$testDate]['automatic_lateness'] = ['status' => 'PROVISIONAL', 'provisional_indicator' => 'POSIBLE_RETARDO'];
$weeklyRows[0]['days'][$testDate]['status'] = 'incomplete';
$weeklyRows[0]['days'][$testDate]['authorized_lateness'] = true;
$weeklyRows[0]['days'][$testDate]['active_lateness_awaiting_evaluation'] = false;
$weeklyRows[0]['days'][$testDate]['incidence_count'] = 1;
$weeklyRows[0]['projection']['days'][$testDate]['seconds'] = null;
$authorizedProvisionalHtml = $renderTable();
$authorizedProvisionalCell = $cellFor($authorizedProvisionalHtml, $testDate);
if (!str_contains($authorizedProvisionalCell, '>Retardo autorizado</span>')
    || str_contains($authorizedProvisionalCell, 'Horas trabajadas confirmadas:')) {
    throw new RuntimeException('authorized provisional M06 effect was not separated from provisional journey totals');
}
echo "PASS weekly table recognizes applied M06 while preserving provisional status and excluding unconfirmed totals\n";

$weeklyRows[0]['total_seconds'] = 201600;
$weeklyRows[0]['projection']['partial_seconds'] = null;
$definitiveTotalHtml = $renderTable();
if (!str_contains($definitiveTotalHtml, '>Confirmado</span>') || !str_contains($definitiveTotalHtml, '56 h 00 min')) {
    throw new RuntimeException('complete weekly persisted total is not presented as definitive');
}
echo "PASS definitive weekly total remains distinct from partial total\n";

$effectiveIncidence = [
    'worker_id' => 7, 'workplace_id' => 1, 'category' => 'AUTHORIZED_LATENESS',
    'current_status' => 'ACTIVE', 'current_revision' => 2, 'scope' => 'WORKER',
    'start_date' => $testDate, 'end_date' => $testDate,
];
$effectiveMethod = new ReflectionMethod(\App\Controllers\ChecadorController::class, 'isEffectiveAuthorizedLateness');
foreach (['PENDING_APPROVAL', 'REJECTED', 'REVOKED', 'CANCELLED', 'SUPERSEDED'] as $inactiveStatus) {
    $candidate = $effectiveIncidence;
    $candidate['current_status'] = $inactiveStatus;
    if ($effectiveMethod->invoke(null, $candidate, 7, 1, $testDate) !== false) {
        throw new RuntimeException($inactiveStatus . ' incidence was treated as an effective authorization');
    }
}
if ($effectiveMethod->invoke(null, $effectiveIncidence, 7, 1, $testDate) !== true) {
    throw new RuntimeException('matching active worker incidence did not remain effective');
}
$wrongScope = $effectiveIncidence;
$wrongScope['worker_id'] = 8;
$wrongStation = $effectiveIncidence;
$wrongStation['workplace_id'] = 2;
$wrongDate = $effectiveIncidence;
$wrongDate['end_date'] = '2026-12-04';
if ($effectiveMethod->invoke(null, $wrongScope, 7, 1, $testDate) !== false
    || $effectiveMethod->invoke(null, $wrongStation, 7, 1, $testDate) !== false
    || $effectiveMethod->invoke(null, $wrongDate, 7, 1, $testDate) !== false) {
    throw new RuntimeException('worker, station or effective-date mismatch authorized lateness');
}
echo "PASS only a matching active incidence authorizes lateness\n";
$weekStart = (new DateTimeImmutable('next monday', new DateTimeZone('UTC')))->format('Y-m-d');
$weekDates = \App\Services\ChecadorWeeklyScheduleService::dates($weekStart);
ob_start();
require __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/weekly-attendance.php';
$futureHtml = (string) ob_get_clean();
if (substr_count($futureHtml, 'ti-clock" aria-hidden="true"></i>Horario no confirmado</span>') !== 7
    || str_contains($futureHtml, '>Programado</span>')) throw new RuntimeException('future days are presented as missing punches or scheduled without confirmation');
echo "PASS future dates are not presented as missing punches\n";
$weekStart = (new DateTimeImmutable('next monday', new DateTimeZone('UTC')))->format('Y-m-d');
$weekDates = \App\Services\ChecadorWeeklyScheduleService::dates($weekStart);
$firstFutureDate = $weekDates[0]['date'];
$weeklyRows[0]['days'] = [$firstFutureDate => [
    'status' => 'no_observed_event',
    'schedule' => ['estado_jornada' => 'SCHEDULED', 'nombre' => 'Turno matutino', 'horario_local' => ['segmentos' => [
        ['tipo_segmento' => 'WORK', 'hora_inicio_local' => '08:00', 'hora_fin_local' => '14:00'],
    ]]],
    'slots' => [], 'incidence_count' => 0,
]];
ob_start();
require __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/weekly-attendance.php';
$scheduledFutureHtml = (string) ob_get_clean();
if (!str_contains($scheduledFutureHtml, '08:00–14:00') || str_contains($scheduledFutureHtml, '>Programado</span>')) {
    throw new RuntimeException('future scheduled cells repeat a Programado badge');
}
echo "PASS future scheduled cells show only the schedule text\n";
if (!str_contains((string) file_get_contents(__DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/weekly-attendance.php'), "\$isFuture = \$todayLocal !== '' && \$date > \$todayLocal;")) {
    throw new RuntimeException('missing locality date must not classify every day as future');
}
echo "PASS missing locality date does not classify historical days as future\n";
$weeklyRows[0]['days'] = [$firstFutureDate => [
    'status' => 'no_observed_event', 'schedule' => ['estado_jornada' => 'DAY_OFF'], 'slots' => [], 'incidence_count' => 0,
]];
ob_start();
require __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/weekly-attendance.php';
$restHtml = (string) ob_get_clean();
if (str_contains($cellFor($restHtml, $firstFutureDate), 'Descanso programado') || !str_contains($cellFor($restHtml, $firstFutureDate), '>Descanso</span>')) {
    throw new RuntimeException('rest day repeats both the schedule text and badge');
}
echo "PASS rest day does not repeat schedule text and badge\n";
$period = ['type' => 'week', 'label' => 'Semana', 'number' => 50, 'year' => 2026, 'start_date' => '2026-12-10', 'end_date' => '2026-12-16'];
$weeklyRowsBeforeDisplay = $weeklyRows;
$weekDates = [];
$weeklyDisplayStart = new DateTimeImmutable('2026-12-10', new DateTimeZone('UTC'));
foreach (['THURSDAY', 'FRIDAY', 'SATURDAY', 'SUNDAY', 'MONDAY', 'TUESDAY', 'WEDNESDAY'] as $offset => $weekday) {
    $weekDates[] = ['date' => $weeklyDisplayStart->modify('+' . $offset . ' days')->format('Y-m-d'), 'weekday' => $weekday, 'label' => $weekday];
}
$weekStart = '2026-12-10'; $periodYear = 2026; $periodNumber = 50; $periodType = 'week';
$periodStart = '2026-12-10'; $periodEnd = '2026-12-16'; $weeklyRows = [];
$selectedDateBlock = 1; $periodConfigurationStatus = 'configured'; $periodConfigurationSource = 'institutional';
ob_start();
require __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/weekly-attendance.php';
$weeklyPeriodHtml = (string) ob_get_clean();
$weeklyRows = $weeklyRowsBeforeDisplay;
if (!str_contains($weeklyPeriodHtml, 'Semana 50 de 2026')
    || !str_contains($weeklyPeriodHtml, 'Del 10 al 16 de diciembre.')
    || str_contains($weeklyPeriodHtml, 'compatibilidad heredada')
    || str_contains($weeklyPeriodHtml, 'configuración institucional')
    || !str_contains($weeklyPeriodHtml, 'data-period-configuration-source=')) {
    throw new RuntimeException('weekly attendance period title, dates, or internal configuration provenance did not render correctly');
}
echo "PASS weekly title and natural dates keep configuration provenance internal\n";
$period = ['type' => 'fortnight', 'label' => 'Quincena', 'number' => 24, 'year' => 2026, 'start_date' => '2026-12-16', 'end_date' => '2026-12-31', 'dates' => []];
$fortnightDisplayStart = new DateTimeImmutable('2026-12-16', new DateTimeZone('UTC'));
for ($offset = 0; $offset < 16; $offset++) {
    $date = $fortnightDisplayStart->modify('+' . $offset . ' days');
    $period['dates'][] = ['date' => $date->format('Y-m-d'), 'weekday' => strtoupper($date->format('l')), 'label' => $date->format('D')];
}
$weekDates = $period['dates']; $weekStart = '2026-12-16'; $periodYear = 2026; $periodNumber = 24; $periodType = 'fortnight';
$periodStart = '2026-12-16'; $periodEnd = '2026-12-31'; $weeklyRows = [];
ob_start();
require __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/weekly-attendance.php';
$fortnight24Html = (string) ob_get_clean();
$weeklyRows = $weeklyRowsBeforeDisplay;
if (!str_contains($fortnight24Html, 'Quincena 24 de 2026')
    || !str_contains($fortnight24Html, 'Del 16 al 31 de diciembre.')) {
    throw new RuntimeException('fortnight 24 did not render its natural selected-period title and dates');
}
echo "PASS fortnight 24 title and natural dates render\n";
$periodLengthCases = [[2027, 4, 13], [2028, 4, 14]];
foreach ($periodLengthCases as [$caseYear, $caseNumber, $expectedDays]) {
    $period = \App\Services\ChecadorPayrollPeriodService::byNumber(6, $caseYear, $caseNumber);
    if (!is_array($period)) throw new RuntimeException("period {$caseYear}/{$caseNumber} did not resolve");
    $weekDates = $period['dates'];
    $periodYear = $caseYear; $periodNumber = $caseNumber; $periodType = 'fortnight';
    $periodStart = $period['start_date']; $periodEnd = $period['end_date']; $weeklyRows = [];
    ob_start();
    require __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/weekly-attendance.php';
    $lengthCaseHtml = (string) ob_get_clean();
    if (count($weekDates) !== $expectedDays
        || substr_count($lengthCaseHtml, 'data-weekly-date=') !== $expectedDays
        || !str_contains($lengthCaseHtml, $period['start_date'])
        || !str_contains($lengthCaseHtml, $period['end_date'])
        || str_contains($lengthCaseHtml, 'data-date-block')
        || preg_match('/data-weekly-date="[^"]+"[^>]*class="[^"]*d-none/', $lengthCaseHtml) === 1) {
        throw new RuntimeException("weekly attendance did not render all {$expectedDays} dates for {$caseYear}/{$caseNumber}");
    }
    echo "PASS full {$expectedDays}-day fortnight renders in the attendance table\n";
}
$weeklyRows = $weeklyRowsBeforeDisplay;
$period = \App\Services\ChecadorPayrollPeriodService::byNumber(6, 2026, 23);
$weekDates = is_array($period) ? $period['dates'] : [];
$periodYear = 2026; $periodNumber = 23; $periodType = 'fortnight';
$periodStart = '2026-12-01'; $periodEnd = '2026-12-15';
$todayLocal = '2026-12-09'; $selectedDateBlock = 1;
$selectedWorkplaceId = 6; $selectedWorkplaceName = 'Esmegas';
ob_start();
require __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/weekly-attendance.php';
$fortnightHtml = (string) ob_get_clean();
$dayHeaders = substr_count($fortnightHtml, 'data-weekly-date=');
$tableRows = preg_match_all('/<tbody>\s*<tr>.*?<\/tr>\s*<\/tbody>/s', $fortnightHtml, $matches);
if (count($weekDates) !== 15 || $dayHeaders !== 15 || $tableRows !== 1
    || !str_contains($fortnightHtml, 'Quincena 23 de 2026')
    || !str_contains($fortnightHtml, 'Del 1 al 15 de diciembre.')
    || !str_contains($fortnightHtml, '1 dic 2026') || !str_contains($fortnightHtml, '15 dic 2026')
    || !str_contains($fortnightHtml, 'Total del periodo') || !str_contains($fortnightHtml, '56 h 00 min')
    || str_contains($fortnightHtml, 'data-period-block') || str_contains($fortnightHtml, 'data-date-block')
    || preg_match('/data-weekly-date="2026-12-0[1-9]"[^>]*class="[^"]*d-none/', $fortnightHtml) === 1
    || !str_contains($fortnightHtml, 'position-sticky start-0 z-3')
    || !str_contains($fortnightHtml, 'position-sticky end-0 z-3')) {
    throw new RuntimeException('fortnight view did not render all fifteen payroll dates, sticky context and total');
}
echo "PASS fortnight attendance renders all dates simultaneously with sticky collaborator/total columns\n";
$selectedDateBlock = 2; // Legacy presentation input is ignored; the complete period stays visible.
ob_start();
require __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/weekly-attendance.php';
$secondBlockHtml = (string) ob_get_clean();
if (substr_count($secondBlockHtml, 'data-weekly-date=') !== 15
    || str_contains($secondBlockHtml, 'data-date-block') || !str_contains($secondBlockHtml, '56 h 00 min')) {
    throw new RuntimeException('legacy date-block input changed the full-period display or total');
}
echo "PASS legacy date-block input cannot hide period dates or alter total\n";

$weeklyRows = [];
ob_start();
require __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/weekly-attendance.php';
$emptyPeriodHtml = (string) ob_get_clean();
if (substr_count($emptyPeriodHtml, 'data-weekly-date=') !== 15
    || !str_contains($emptyPeriodHtml, '2026-12-01')
    || !str_contains($emptyPeriodHtml, '2026-12-15')
    || !str_contains($emptyPeriodHtml, 'id="checador-weekly-attendance-table"')
    || preg_match('/<tbody>\s*<tr>/s', $emptyPeriodHtml) === 1) {
    throw new RuntimeException('empty resolved payroll period did not retain all date columns and an empty body');
}
echo "PASS empty resolved fortnight retains all fifteen date columns without inventing workers or rows\n";
echo "RESULT: 31 PASS / 0 FAIL\n";
