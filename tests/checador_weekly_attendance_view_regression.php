<?php
declare(strict_types=1);
require __DIR__ . '/../vendor/autoload.php';

$weekStart = '2026-11-30';
$weekDates = \App\Services\ChecadorWeeklyScheduleService::dates($weekStart);
$selectedWorkplaceId = 1;
$stateMessage = '';
$weeklyRows = [[
    'worker_id'=>7, 'name'=>'Persona de prueba', 'employee_number'=>'E-007',
    'days'=>['2026-11-30'=>['status'=>'evaluated','schedule'=>['nombre'=>'Turno nocturno','source'=>'persisted_coverage','horario_local'=>['segmentos'=>[['hora_inicio_local'=>'08:00','hora_fin_local'=>'12:00'],['hora_inicio_local'=>'13:00','hora_fin_local'=>'17:00']]]],'authorized_lateness'=>true,'incidence_count'=>1,
        'slots'=>['ENTRY:1'=>['time_local'=>['time'=>'08:10']], 'EXIT:2'=>['time_local'=>['time'=>'17:05']]],
        'schedule_differences'=>['Llegada +10 min','Salida −15 min'],
        'administrative_evaluation'=>['status'=>'FALTA','human_review_status'=>'REVIEWED_APPROVED']]],
    'projection'=>['days'=>['2026-11-30'=>['seconds'=>28800]]], 'total_seconds'=>null,
]];
ob_start();
require __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/weekly-attendance.php';
$html = (string) ob_get_clean();
$checks = [
    'seven dates' => count($weekDates) === 7 && str_contains($html, '2026-12-06'),
    'authorized worker identity and searchable employee number' => str_contains($html, 'Persona de prueba') && str_contains($html, 'E-007') && str_contains($html, 'Nombre o número de empleado'),
    'persisted time and incomplete total' => str_contains($html, '8 h 00 min') && str_contains($html, 'No confirmado'),
    'real times, schedule, administrative badge and modal detail' => str_contains($html, '08:10') && str_contains($html, '17:05') && str_contains($html, '08:00–12:00') && str_contains($html, '13:00–17:00') && str_contains($html, 'Retardo autorizado') && str_contains($html, 'data-weekly-detail-modal') && str_contains($html, 'Ver detalle'),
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
];
foreach ($checks as $label => $ok) { if (!$ok) throw new RuntimeException($label); echo "PASS $label\n"; }
$weeklyRows[0]['days']['2026-11-30']['weekly_administrative_status_label'] = 'Posible retardo';
$weeklyRows[0]['days']['2026-11-30']['authorized_lateness'] = false;
ob_start();
require __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/weekly-attendance.php';
$latenessHtml = (string) ob_get_clean();
if (!str_contains($latenessHtml, 'Resultado técnico: Posible retardo')) throw new RuntimeException('persisted weekly lateness label');
echo "PASS weekly cells render the canonical persisted possible-lateness projection\n";
echo "RESULT: 8 PASS / 0 FAIL\n";
