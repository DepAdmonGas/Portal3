<?php
declare(strict_types=1);
require __DIR__ . '/../vendor/autoload.php';

$weekStart = '2026-11-30';
$weekDates = \App\Services\ChecadorWeeklyScheduleService::dates($weekStart);
$selectedWorkplaceId = 1;
$selectedWorkplaceName = 'Estación de prueba';
$moduleStationSelector = '<div data-station-control>Estación de prueba</div>';
$stateMessage = '';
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
    'institutional station selector stays in the shell, outside weekly filters' => !str_contains($html, 'data-station-control') && str_contains($html, 'weekly-worker-search') && str_contains($html, 'Semana laboral')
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
    'navigation contains no hash detail links' => str_contains($html, 'Semana anterior') && str_contains($html, 'Semana siguiente') && !str_contains($html, '#detalle='),
    'axios routes preserve authorized server scope' => str_contains((string) file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php'), 'asistencia-semanal/data')
        && str_contains((string) file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php'), 'asistencia-semanal/detalle')
        && str_contains((string) file_get_contents(__DIR__ . '/../routes/web.php'), "Route::auth(['ChecadorController', 'weeklyAttendanceData'])")
        && str_contains((string) file_get_contents(__DIR__ . '/../routes/web.php'), "Route::auth(['ChecadorController', 'weeklyAttendanceDetail'])"),
    'route and server scope' => str_contains((string) file_get_contents(__DIR__ . '/../routes/web.php'), "'/recursos-humanos/checador/asistencia-semanal'")
        && str_contains((string) file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php'), "ChecadorAccessService::authorize(\$workplaceId)")
        && str_contains((string) file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php'), "requireWeeklyJsonRequest()")
        && str_contains((string) file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php'), 'authorizeIncidenceRead')
        && str_contains((string) file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php'), 'ChecadorWeeklyAttendanceProjection::summarize'),
    'institutional breadcrumbs and title are provided by Portal3 shell' => str_contains((string) file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php'), "Breadcrumb::add('Asistencia semanal', '')")
        && !str_contains((string) file_get_contents(__DIR__ . '/../app/Views/layouts/departamento-operativo.php'), 'moduleStationSelectorInline'),
];
foreach ($checks as $label => $ok) { if (!$ok) throw new RuntimeException($label); echo "PASS $label\n"; }
$weeklyRows[0]['days']['2026-11-30']['weekly_administrative_status_label'] = 'Posible retardo';
$weeklyRows[0]['days']['2026-11-30']['authorized_lateness'] = false;
ob_start();
require __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/weekly-attendance.php';
$latenessHtml = (string) ob_get_clean();
if (str_contains($latenessHtml, 'Posible retardo')) throw new RuntimeException('technical state remains in detail instead of every cell');
echo "PASS weekly summary keeps technical detail out of repeated cells\n";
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
$weeklyRows[0]['days'] = [$firstFutureDate => [
    'status' => 'no_observed_event', 'schedule' => ['estado_jornada' => 'DAY_OFF'], 'slots' => [], 'incidence_count' => 0,
]];
ob_start();
require __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/weekly-attendance.php';
$restHtml = (string) ob_get_clean();
if (str_contains($restHtml, 'Descanso programado') || !str_contains($restHtml, '>Descanso</span>')) {
    throw new RuntimeException('rest day repeats both the schedule text and badge');
}
echo "PASS rest day does not repeat schedule text and badge\n";
echo "RESULT: 17 PASS / 0 FAIL\n";
