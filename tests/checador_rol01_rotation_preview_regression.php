<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Services\ChecadorScheduleRotationPlanner as Planner;

$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) throw new RuntimeException($message);
    $checks++;
};

$weeklyDates = Planner::dates('2026-12-07', 'EVERY_7_DAYS', 'FOUR_WEEKS');
$fourteenDates = Planner::dates('2026-12-07', 'EVERY_14_DAYS', 'FOUR_WEEKS');
$fifteenDates = Planner::dates('2026-12-07', 'EVERY_15_DAYS', 'FOUR_WEEKS');
$calendarDates = Planner::dates('2026-12-01', 'CALENDAR_FORTNIGHT', 'TWO_CALENDAR_FORTNIGHTS');
$calendarSecondHalf = Planner::dates('2026-12-16', 'CALENDAR_FORTNIGHT', 'TWO_CALENDAR_FORTNIGHTS');
$assert(is_array($weeklyDates) && count($weeklyDates) === 28, 'weekly rotation previews exactly four weeks');
$assert(is_array($fourteenDates) && count($fourteenDates) === 28, '14-day rotation remains distinct and previews four weeks');
$assert(is_array($fifteenDates) && count($fifteenDates) === 28, '15-day natural rotation remains distinct and previews four weeks');
$assert(is_array($calendarDates) && $calendarDates[0] === '2026-12-01' && end($calendarDates) === '2026-12-31', 'calendar fortnight preview covers both calendar blocks from day 1');
$assert(is_array($calendarSecondHalf) && $calendarSecondHalf[0] === '2026-12-16' && end($calendarSecondHalf) === '2027-01-15', 'calendar fortnight preview crosses the year boundary correctly');
$calendarMidBlock = Planner::dates('2026-12-10', 'CALENDAR_FORTNIGHT', 'TWO_CALENDAR_FORTNIGHTS');
$assert(is_array($calendarMidBlock) && $calendarMidBlock[0] === '2026-12-10' && end($calendarMidBlock) === '2026-12-31', 'explicit mid-quincena start previews the remainder of its block plus the next calendar block');
$assert(Planner::dates('2026-12-07', 'EVERY_7_DAYS', 'TWO_CALENDAR_FORTNIGHTS') === null, 'weekly cadence cannot be coupled to a payroll/calendar horizon');

$workerRows = [
    ['worker_id' => 11, 'full_name' => 'Colaboradora Rotativa'],
    ['worker_id' => 12, 'full_name' => 'Colaborador Nocturno'],
];
$templates = [
    101 => ['id' => 101, 'nombre' => 'Matutino', 'es_activo' => 1, 'segmentos' => [
        ['ordinal' => 1, 'tipo_segmento' => 'WORK', 'hora_inicio_local' => '09:00', 'hora_fin_local' => '17:00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 0],
        ['ordinal' => 2, 'tipo_segmento' => 'BREAK', 'hora_inicio_local' => '13:00', 'hora_fin_local' => '14:00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 0],
    ]],
    102 => ['id' => 102, 'nombre' => 'Nocturno', 'es_activo' => 1, 'segmentos' => [
        ['ordinal' => 1, 'tipo_segmento' => 'WORK', 'hora_inicio_local' => '22:00', 'hora_fin_local' => '06:00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 1],
    ]],
    103 => ['id' => 103, 'nombre' => 'Madrugada', 'es_activo' => 1, 'segmentos' => [
        ['ordinal' => 1, 'tipo_segmento' => 'WORK', 'hora_inicio_local' => '04:00', 'hora_fin_local' => '12:00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 0],
    ]],
];
$effective = $habitual = [];
foreach ($weeklyDates as $date) {
    foreach ([11, 12] as $workerId) {
        $weekday = App\Services\ChecadorWeeklyScheduleService::weekdayFor($date);
        $cell = ['status' => 'assigned', 'label' => 'Matutino', 'assignment_type' => 'HABITUAL',
            'assignment' => ['tipo_asignacion' => 'HABITUAL'], 'template' => $templates[101]];
        $effective[$workerId][$date] = $cell;
        $habitual[$workerId][$date] = $cell;
    }
}
$habitual[11]['2026-12-09'] = ['status' => 'rest', 'label' => 'Descanso explícito', 'assignment_type' => 'HABITUAL',
    'assignment' => ['tipo_asignacion' => 'HABITUAL'], 'template' => null];
$effective[11]['2026-12-09'] = $habitual[11]['2026-12-09'];
$effective[11]['2026-12-08']['assignment_type'] = 'TEMPORAL';
$effective[11]['2026-12-08']['assignment']['tipo_asignacion'] = 'TEMPORAL';
$effective[11]['2026-12-10'] = ['status' => 'unassigned', 'label' => 'Sin asignación visible', 'assignment' => null, 'template' => null];
$habitual[11]['2026-12-10'] = $effective[11]['2026-12-10'];

$weeklyPlan = Planner::build('2026-12-07', 'EVERY_7_DAYS', $workerRows, $weeklyDates, $effective, $habitual,
    $templates, [101, 102], 0, [12 => 1], [11 => [[
        'start_date' => '2026-12-07', 'end_date' => '2026-12-07', 'category_label' => 'Retardo autorizado · ACTIVE',
    ]]]);
$assert(($weeklyPlan['ok'] ?? false) === true && count($weeklyPlan['entries'] ?? []) === 56, 'group and individual rotations generate one preview entry per selected worker and date');
$worker11Rest = array_values(array_filter($weeklyPlan['entries'], static fn(array $entry): bool => $entry['worker_id'] === 11 && $entry['date'] === '2026-12-09'))[0] ?? [];
$assert(($worker11Rest['proposed'] ?? '') === 'Descanso programado' && ($worker11Rest['planned_hours'] ?? -1) === 0.0, 'habitual rest remains a rest instead of becoming a working shift');
$worker11Temp = array_values(array_filter($weeklyPlan['entries'], static fn(array $entry): bool => $entry['worker_id'] === 11 && $entry['date'] === '2026-12-08'))[0] ?? [];
$assert(($worker11Temp['status'] ?? '') === 'blocked' && str_contains(implode(' ', $worker11Temp['reasons'] ?? []), 'cambio temporal'), 'existing temporary exceptions block the proposed date');
$worker11Missing = array_values(array_filter($weeklyPlan['entries'], static fn(array $entry): bool => $entry['worker_id'] === 11 && $entry['date'] === '2026-12-10'))[0] ?? [];
$assert(($worker11Missing['status'] ?? '') === 'blocked', 'missing habitual schedule is never treated as rest');
$worker12First = array_values(array_filter($weeklyPlan['entries'], static fn(array $entry): bool => $entry['worker_id'] === 12 && $entry['date'] === '2026-12-07'))[0] ?? [];
$assert(($worker12First['proposed'] ?? '') === 'Nocturno' && ($worker12First['planned_hours'] ?? 0) === 8.0, 'individual starting offset and overnight M04 template are reflected in the preview');
$assert(count(array_filter($weeklyPlan['warnings'] ?? [], static fn(array $warning): bool => str_contains((string) ($warning['message'] ?? ''), 'incidencia administrativa'))) === 1, 'incidence overlap is surfaced as a warning');
$assert(count(array_filter($weeklyPlan['warnings'] ?? [], static fn(array $warning): bool => str_contains((string) ($warning['message'] ?? ''), 'inmediatamente antes y después'))) === 0, 'preview no añade una advertencia genérica de límite que no se haya comprobado');
$assert(($weeklyPlan['can_confirm'] ?? true) === false, 'preview explicitly withholds persistence until atomic M03 batch support exists');

$nightPlan = Planner::build('2026-12-07', 'EVERY_7_DAYS', [$workerRows[0]], $weeklyDates,
    [11 => $effective[11]], [11 => array_replace($habitual[11], array_fill_keys(array_slice($weeklyDates, 7, 7), [
        'status' => 'assigned', 'label' => 'Matutino', 'assignment_type' => 'HABITUAL', 'assignment' => ['tipo_asignacion' => 'HABITUAL'], 'template' => $templates[101],
    ]))], $templates, [102, 103], 0);
$assert(($nightPlan['ok'] ?? false) === true, 'night-to-morning sample produces a preview');
$assert(count(array_filter($nightPlan['conflicts'] ?? [], static fn(array $conflict): bool => str_contains((string) ($conflict['message'] ?? ''), 'superponen'))) > 0, 'overnight work intervals crossing into the next date detect a true overlap');

$templates[104] = ['id' => 104, 'nombre' => 'Nocturno segmentado', 'es_activo' => 1, 'segmentos' => [
    ['ordinal' => 1, 'tipo_segmento' => 'WORK', 'hora_inicio_local' => '22:00', 'hora_fin_local' => '23:30', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 0],
    ['ordinal' => 2, 'tipo_segmento' => 'BREAK', 'hora_inicio_local' => '23:30', 'hora_fin_local' => '04:00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 1],
    ['ordinal' => 3, 'tipo_segmento' => 'WORK', 'hora_inicio_local' => '04:00', 'hora_fin_local' => '06:00', 'dia_offset_inicio' => 1, 'dia_offset_fin' => 1],
]];
$splitDates = Planner::dates('2026-12-15', 'CALENDAR_FORTNIGHT', 'TWO_CALENDAR_FORTNIGHTS');
$splitEffective = $splitHabitual = [11 => []];
foreach ($splitDates as $date) {
    $cell = ['status' => 'assigned', 'label' => 'Matutino', 'assignment_type' => 'HABITUAL',
        'assignment' => ['tipo_asignacion' => 'HABITUAL'], 'template' => $templates[101]];
    $splitEffective[11][$date] = $cell;
    $splitHabitual[11][$date] = $cell;
}
$splitPlan = Planner::build('2026-12-15', 'CALENDAR_FORTNIGHT', [$workerRows[0]], $splitDates,
    $splitEffective, $splitHabitual, $templates + [105 => ['id' => 105, 'nombre' => 'Traslape de madrugada', 'es_activo' => 1, 'segmentos' => [
        ['ordinal' => 1, 'tipo_segmento' => 'WORK', 'hora_inicio_local' => '05:00', 'hora_fin_local' => '12:00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 0],
    ]], 106 => ['id' => 106, 'nombre' => 'Mañana cercana', 'es_activo' => 1, 'segmentos' => [
        ['ordinal' => 1, 'tipo_segmento' => 'WORK', 'hora_inicio_local' => '00:30', 'hora_fin_local' => '03:00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 0],
    ]]], [104, 106], 0);
$splitNextDay = array_values(array_filter($splitPlan['entries'] ?? [], static fn(array $entry): bool => $entry['date'] === '2026-12-16'))[0] ?? [];
$assert(($splitNextDay['status'] ?? '') === 'ready'
    && ($splitNextDay['rest_gap_hours'] ?? null) === 1.0
    && count(array_filter($splitPlan['conflicts'] ?? [], static fn(array $item): bool => str_contains((string) ($item['message'] ?? ''), 'superponen'))) === 0,
    'disjoint work segments report their actual nearest gap without a false overlap from the envelope');
$splitOverlapPlan = Planner::build('2026-12-15', 'CALENDAR_FORTNIGHT', [$workerRows[0]], $splitDates,
    $splitEffective, $splitHabitual, $templates + [105 => ['id' => 105, 'nombre' => 'Traslape de madrugada', 'es_activo' => 1, 'segmentos' => [
        ['ordinal' => 1, 'tipo_segmento' => 'WORK', 'hora_inicio_local' => '05:00', 'hora_fin_local' => '12:00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 0],
    ]], 106 => ['id' => 106, 'nombre' => 'Mañana cercana', 'es_activo' => 1, 'segmentos' => [
        ['ordinal' => 1, 'tipo_segmento' => 'WORK', 'hora_inicio_local' => '00:30', 'hora_fin_local' => '03:00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 0],
    ]]], [104, 105], 0);
$splitOverlapDay = array_values(array_filter($splitOverlapPlan['entries'] ?? [], static fn(array $entry): bool => $entry['date'] === '2026-12-16'))[0] ?? [];
$assert(($splitOverlapDay['status'] ?? '') === 'blocked'
    && count(array_filter($splitOverlapPlan['conflicts'] ?? [], static fn(array $item): bool => str_contains((string) ($item['message'] ?? ''), 'superponen'))) > 0,
    'a true overlap with the second work segment blocks the proposed transition');

$fixedPlan = Planner::build('2026-12-07', 'FIXED', [$workerRows[0]], $weeklyDates, [11 => $effective[11]], [11 => $habitual[11]],
    $templates, [101], 0);
$assert(($fixedPlan['ok'] ?? false) === true
    && count(array_filter($fixedPlan['entries'], static fn(array $entry): bool => $entry['proposed'] === 'Matutino')) > 0,
    'fixed shift supports one active M04 template for the finite horizon');

$cleanWorker = [$workerRows[0]];
$cleanEffective = $cleanHabitual = [11 => []];
foreach ($weeklyDates as $date) {
    $cell = ['status' => 'assigned', 'label' => 'Matutino', 'assignment_type' => 'HABITUAL',
        'assignment' => ['tipo_asignacion' => 'HABITUAL'], 'template' => $templates[101]];
    $cleanEffective[11][$date] = $cell;
    $cleanHabitual[11][$date] = $cell;
}
$threeShift = Planner::build('2026-12-07', 'EVERY_7_DAYS', $cleanWorker, $weeklyDates, $cleanEffective, $cleanHabitual,
    $templates, [101, 102, 103], 0);
$threeShiftDates = array_values(array_filter($threeShift['entries'], static fn(array $entry): bool => in_array($entry['date'], ['2026-12-07', '2026-12-14', '2026-12-21', '2026-12-28'], true)));
$assert(array_column($threeShiftDates, 'proposed') === ['Matutino', 'Nocturno', 'Madrugada', 'Matutino'], 'weekly three-shift rotation cycles through each M04 template in order');

$fourteenShift = Planner::build('2026-12-07', 'EVERY_14_DAYS', $cleanWorker, $weeklyDates, $cleanEffective, $cleanHabitual,
    $templates, [101, 102], 0);
$fourteenShiftDates = array_values(array_filter($fourteenShift['entries'], static fn(array $entry): bool => in_array($entry['date'], ['2026-12-07', '2026-12-14', '2026-12-21'], true)));
$assert(array_column($fourteenShiftDates, 'proposed') === ['Matutino', 'Matutino', 'Nocturno'], '14-day cycle changes after two weeks, distinct from weekly rotation');
$fifteenShift = Planner::build('2026-12-07', 'EVERY_15_DAYS', $cleanWorker, $weeklyDates, $cleanEffective, $cleanHabitual,
    $templates, [101, 102], 0);
$fifteenShiftDates = array_values(array_filter($fifteenShift['entries'], static fn(array $entry): bool => in_array($entry['date'], ['2026-12-21', '2026-12-22'], true)));
$assert(array_column($fifteenShiftDates, 'proposed') === ['Matutino', 'Nocturno'], '15-day natural cycle changes on the sixteenth day and is not a payroll fortnight');

$boundaryPlan = Planner::build('2026-12-07', 'EVERY_7_DAYS', $cleanWorker, $weeklyDates, $cleanEffective, $cleanHabitual,
    $templates, [101, 102], 0, [], [], [11 => [
        'previous' => ['date' => '2026-12-06', 'cell' => ['status' => 'assigned', 'template' => $templates[102]]],
        'next' => ['date' => '2027-01-04', 'cell' => ['status' => 'assigned', 'template' => $templates[103]]],
    ]]);
$lastBoundaryEntry = array_values(array_filter($boundaryPlan['entries'], static fn(array $entry): bool => $entry['date'] === '2027-01-03'))[0] ?? [];
$assert(($lastBoundaryEntry['status'] ?? '') === 'blocked'
    && count(array_filter($boundaryPlan['conflicts'] ?? [], static fn(array $item): bool => str_contains((string) ($item['message'] ?? ''), 'superponen'))) === 1,
    'an actual overnight overlap with the day immediately after the horizon blocks confirmation');
$assert(count(array_filter($boundaryPlan['warnings'] ?? [], static fn(array $item): bool => ($item['date'] ?? '') === '2026-12-07' && str_contains((string) ($item['message'] ?? ''), '3.00 horas'))) === 1,
    'the prior-day transition displays its actual gap without applying a legal threshold');

$calendarWorkerDates = Planner::dates('2026-12-01', 'CALENDAR_FORTNIGHT', 'TWO_CALENDAR_FORTNIGHTS');
$calendarEffective = $calendarHabitual = [11 => []];
foreach ($calendarWorkerDates as $date) {
    $cell = ['status' => 'assigned', 'label' => 'Matutino', 'assignment_type' => 'HABITUAL',
        'assignment' => ['tipo_asignacion' => 'HABITUAL'], 'template' => $templates[101]];
    $calendarEffective[11][$date] = $cell;
    $calendarHabitual[11][$date] = $cell;
}
$calendarPlan = Planner::build('2026-12-01', 'CALENDAR_FORTNIGHT', $cleanWorker, $calendarWorkerDates,
    $calendarEffective, $calendarHabitual, $templates, [101, 102], 0);
$calendarSwitchDates = array_values(array_filter($calendarPlan['entries'], static fn(array $entry): bool => in_array($entry['date'], ['2026-12-15', '2026-12-16'], true)));
$assert(array_column($calendarSwitchDates, 'proposed') === ['Matutino', 'Nocturno'], 'calendar fortnight switches exactly at the 16th without using payroll periods');

$controller = (string) file_get_contents(dirname(__DIR__) . '/app/Controllers/ChecadorController.php');
$routeSource = (string) file_get_contents(dirname(__DIR__) . '/routes/web.php');
$viewSource = (string) file_get_contents(dirname(__DIR__) . '/app/Views/departamento-operativo/2-recursos-humanos/checador/schedule-week.php');
$scriptSource = (string) file_get_contents(dirname(__DIR__) . '/public/assets/js/departamento-operativo/2-recursos-humanos/checador.schedule-rotation-preview.init.js');
$previewSource = (string) file_get_contents(dirname(__DIR__) . '/app/Services/ChecadorScheduleRotationPreviewService.php');
$plannerSource = (string) file_get_contents(dirname(__DIR__) . '/app/Services/ChecadorScheduleRotationPlanner.php');
$assert(str_contains($routeSource, "'/recursos-humanos/checador/programacion-semanal/rotacion/preview'")
    && str_contains($controller, 'public function scheduleRotationPreview(): void')
    && str_contains($routeSource, "'/recursos-humanos/checador/programacion-semanal/rotacion/confirmar'")
    && str_contains($controller, 'public function scheduleRotationConfirm(): void'), 'preview and atomic confirmation use clean institutional POST routes');
$assert(str_contains($controller, 'CsrfToken::validate($csrf)')
    && str_contains($controller, "authorizeScheduling(\$workplaceId, 'editar')"), 'server validates CSRF and existing M03 edit scope before preview reads');
$assert(str_contains($previewSource, 'workersForScheduleWeek') && str_contains($previewSource, 'readWeek($user')
    && str_contains($previewSource, 'listForWorkplace'), 'preview reads canonical membership, M03, and permitted M06 sources');
$assert(!str_contains($previewSource, 'ChecadorWeeklyScheduleSqlWriteService') && str_contains($plannerSource, "'can_confirm' => false"), 'preview has no M03 write call and never enables persistence');
$assert(str_contains($viewSource, 'Rotación de turnos') && str_contains($viewSource, 'Confirmar programación</button>')
    && str_contains($viewSource, 'data-rotation-confirm-button disabled') && str_contains($viewSource, 'EVERY_15_DAYS'), 'institutional modal exposes the finite preview and starts with confirmation disabled');
$assert(str_contains($scriptSource, 'window.axios.post') && !str_contains($scriptSource, '.innerHTML')
    && str_contains($scriptSource, 'preview.start_date !== submitted.start_date'), 'browser uses Axios, safe text rendering, and validates preview context');

echo "CHECADOR_ROL01_ROTATION_PREVIEW: {$checks} PASS\n";
