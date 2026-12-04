<?php
declare(strict_types=1);
require __DIR__ . '/../vendor/autoload.php';

$weekStart = '2026-11-30';
$weekDates = \App\Services\ChecadorWeeklyScheduleService::dates($weekStart);
$selectedWorkplaceId = 1;
$stateMessage = '';
$weeklyRows = [[
    'worker_id'=>7, 'name'=>'Persona de prueba',
    'days'=>['2026-11-30'=>['status'=>'evaluated','schedule'=>['nombre'=>'Turno nocturno','source'=>'persisted_coverage'],'incidence_count'=>1,
        'schedule_differences'=>['Llegada +10 min','Salida −15 min'],
        'administrative_evaluation'=>['status'=>'FALTA','human_review_status'=>'REVIEWED_APPROVED']]],
    'projection'=>['days'=>['2026-11-30'=>['seconds'=>28800]]], 'total_seconds'=>null,
]];
ob_start();
require __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/weekly-attendance.php';
$html = (string) ob_get_clean();
$checks = [
    'seven dates' => count($weekDates) === 7 && str_contains($html, '2026-12-06'),
    'authorized row and coverage' => str_contains($html, 'Persona de prueba') && str_contains($html, 'Cobertura'),
    'persisted time and incomplete total' => str_contains($html, '8 h 00 min') && str_contains($html, 'No confirmado'),
    'factual differences and persisted absence' => str_contains($html, 'Llegada +10 min') && str_contains($html, 'Salida −15 min') && str_contains($html, 'Falta registrada'),
    'navigation and detail' => str_contains($html, 'Semana anterior') && str_contains($html, 'Semana siguiente') && str_contains($html, 'asistencia#detalle=7&amp;fecha=2026-11-30&amp;centro=1') && str_contains($html, 'Ver detalle'),
    'route and server scope' => str_contains((string) file_get_contents(__DIR__ . '/../routes/web.php'), "'/recursos-humanos/checador/asistencia-semanal'")
        && str_contains((string) file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php'), "ChecadorAccessService::authorize(\$workplaceId)")
        && str_contains((string) file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php'), 'ChecadorWeeklyAttendanceProjection::summarize'),
];
foreach ($checks as $label => $ok) { if (!$ok) throw new RuntimeException($label); echo "PASS $label\n"; }
$weeklyRows[0]['days']['2026-11-30']['weekly_administrative_status_label'] = 'Posible retardo';
ob_start();
require __DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/weekly-attendance.php';
$latenessHtml = (string) ob_get_clean();
if (!str_contains($latenessHtml, 'Posible retardo')) throw new RuntimeException('persisted weekly lateness label');
echo "PASS weekly cells render the canonical persisted possible-lateness projection\n";
echo "RESULT: 7 PASS / 0 FAIL\n";
