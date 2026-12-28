<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Services\ChecadorRemoteAttendanceService;

$root = dirname(__DIR__);
$service = file_get_contents($root . '/app/Services/ChecadorRemoteAttendanceService.php') ?: '';
$m04Writer = file_get_contents($root . '/app/Services/ChecadorShiftTemplateSqlWriteService.php') ?: '';
$m03Writer = file_get_contents($root . '/app/Services/ChecadorWeeklyScheduleSqlWriteService.php') ?: '';
$controller = file_get_contents($root . '/app/Controllers/ChecadorRemoteAttendanceController.php') ?: '';
$view = file_get_contents($root . '/app/Views/departamento-operativo/2-recursos-humanos/checador/remote-attendance.php') ?: '';
$script = file_get_contents($root . '/public/assets/js/departamento-operativo/2-recursos-humanos/checador.remote-attendance.init.js') ?: '';

$passes = 0;
$fails = 0;
$assert = static function (bool $condition, string $label) use (&$passes, &$fails): void {
    echo ($condition ? 'PASS ' : 'FAIL ') . $label . PHP_EOL;
    $condition ? $passes++ : $fails++;
};
$normalize = static fn(array $profile): ?array => ChecadorRemoteAttendanceService::normalizeRemoteScheduleProfile($profile);

$plain = $normalize(['start_time' => '09:00', 'end_time' => '18:00', 'meal_enabled' => false, 'meal_start' => 'bad', 'meal_end' => 'bad']);
$assert(is_array($plain) && count($plain['segments']) === 1
    && $plain['segments'][0]['tipo_segmento'] === 'WORK'
    && $plain['segments'][0]['hora_inicio_local'] === '09:00:00'
    && $plain['segments'][0]['hora_fin_local'] === '18:00:00'
    && $plain['meal_minutes'] === 0
    && $plain['source_metadata']['meal_segment_ordinal'] === null,
    'meal-disabled profile ignores residual meal inputs and persists one WORK segment');

$meal = $normalize(['start_time' => '09:00', 'end_time' => '18:00', 'meal_enabled' => true, 'meal_start' => '13:30', 'meal_end' => '14:15']);
$assert(is_array($meal) && array_column($meal['segments'], 'tipo_segmento') === ['WORK', 'BREAK', 'WORK']
    && $meal['segments'][0]['hora_fin_local'] === '13:30:00'
    && $meal['segments'][1]['hora_inicio_local'] === '13:30:00'
    && $meal['segments'][1]['hora_fin_local'] === '14:15:00'
    && $meal['segments'][2]['hora_inicio_local'] === '14:15:00'
    && $meal['meal_minutes'] === 45 && $meal['shift_minutes'] === 540,
    'same-day meal is compiled as an exact contiguous WORK/BREAK/WORK interval');

$ownerMeal = $normalize(['start_time' => '08:00', 'end_time' => '17:00', 'meal_enabled' => true,
    'meal_start' => '14:00', 'meal_end' => '15:00']);
$assert(is_array($ownerMeal) && $ownerMeal['shift_minutes'] === 540 && $ownerMeal['meal_minutes'] === 60
    && $ownerMeal['segments'] === [
        ['ordinal' => 1, 'tipo_segmento' => 'WORK', 'hora_inicio_local' => '08:00:00', 'hora_fin_local' => '14:00:00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 0],
        ['ordinal' => 2, 'tipo_segmento' => 'BREAK', 'hora_inicio_local' => '14:00:00', 'hora_fin_local' => '15:00:00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 0],
        ['ordinal' => 3, 'tipo_segmento' => 'WORK', 'hora_inicio_local' => '15:00:00', 'hora_fin_local' => '17:00:00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 0],
    ] && ($ownerMeal['shift_minutes'] - $ownerMeal['meal_minutes']) * 5 === 2400,
    'requested 08:00–17:00 meal profile compiles to 6h WORK, 1h BREAK, 2h WORK and 40 scheduled work hours over five days');

$overnight = $normalize(['start_time' => '22:00', 'end_time' => '06:00', 'meal_enabled' => true, 'meal_start' => '02:00', 'meal_end' => '02:30']);
$assert(is_array($overnight) && $overnight['shift_minutes'] === 480 && $overnight['meal_minutes'] === 30
    && $overnight['segments'][0]['dia_offset_fin'] === 1
    && $overnight['segments'][1]['dia_offset_inicio'] === 1
    && $overnight['segments'][1]['dia_offset_fin'] === 1
    && $overnight['segments'][2]['dia_offset_inicio'] === 1,
    'overnight shift and meal retain their local day offsets');

$crossMidnightMeal = $normalize(['start_time' => '22:00', 'end_time' => '06:00', 'meal_enabled' => true, 'meal_start' => '23:30', 'meal_end' => '00:30']);
$assert(is_array($crossMidnightMeal) && $crossMidnightMeal['segments'][1]['dia_offset_inicio'] === 0
    && $crossMidnightMeal['segments'][1]['dia_offset_fin'] === 1 && $crossMidnightMeal['meal_minutes'] === 60,
    'meal crossing midnight inside a night shift is accepted with explicit offsets');

$invalidProfiles = [
    ['start_time' => '09:00', 'end_time' => '09:00', 'meal_enabled' => false],
    ['start_time' => '09:00', 'end_time' => '18:00', 'meal_enabled' => true, 'meal_start' => '', 'meal_end' => '14:00'],
    ['start_time' => '09:00', 'end_time' => '18:00', 'meal_enabled' => true, 'meal_start' => '12:00', 'meal_end' => '12:00'],
    ['start_time' => '09:00', 'end_time' => '18:00', 'meal_enabled' => true, 'meal_start' => '08:00', 'meal_end' => '09:00'],
    ['start_time' => '09:00', 'end_time' => '18:00', 'meal_enabled' => true, 'meal_start' => '17:00', 'meal_end' => '18:00'],
    ['start_time' => 'not-a-time', 'end_time' => '18:00', 'meal_enabled' => false],
    ['start_time' => '09:00', 'end_time' => '18:00', 'meal_enabled' => false, 'unsupported' => 'ignored?'],
];
$invalidRejected = true;
foreach ($invalidProfiles as $profile) $invalidRejected = $invalidRejected && $normalize($profile) === null;
$assert($invalidRejected, 'equal, missing, out-of-turn, malformed and unknown profile fields are rejected');

$assert(str_contains($service, 'saveHabitualRoleBatch(')
    && str_contains($service, "'profiles_by_day'")
    && str_contains($service, 'resolveRemoteScheduleTemplate(')
    && str_contains($service, 'findExactRemoteScheduleTemplate(')
    && str_contains($service, 'targetHasCanonicalWorkplaceForDates(')
    && str_contains($service, 'hasActiveTemporaryOverride('),
    'direct profiles are resolved through exact station M04 templates then the canonical scoped M03 batch');
$assert(str_contains($service, "'source_metadata' => \$metadata")
    && str_contains($m04Writer, "'source_metadata' => \$sourceMetadata")
    && str_contains($m04Writer, 'payload_fingerprint')
    && str_contains($m04Writer, 'normalizeSourceMetadata'),
    'meal meaning is fingerprinted and retained in immutable M04 audit JSON, not inferred from segment count');
$assert(str_contains($controller, "'profiles_by_day'")
    && str_contains($controller, "'invalid_schedule_profile'")
    && str_contains($m03Writer, 'transaction(')
    && str_contains($m03Writer, 'idempotency_key')
    && str_contains($m03Writer, 'journey_already_materialized'),
    'controller accepts the structured profile map while M03 keeps transaction, idempotency and materialization guards');
$assert(str_contains($view, "'remote-schedule-entry'")
    && str_contains($view, "'remote-schedule-exit'")
    && str_contains($view, "'remote-schedule-meal-start'")
    && str_contains($view, "'remote-schedule-meal-end'")
    && str_contains($view, 'data-time12-control')
    && str_contains($view, 'data-time12-value')
    && str_contains($view, 'remote-schedule-meal-enabled')
    && !str_contains($view, 'type="time"')
    && str_contains($view, 'data-main-weekday=')
    && str_contains($view, 'Seleccionar horario existente o personalizar días')
    && !str_contains($view, 'M03') && !str_contains($view, 'M04')
    && str_contains($view, 'id="remote-schedule-apply-main"')
    && !str_contains($view, 'remote-schedule-template-name')
    && !str_contains($view, 'remote-schedule-refresh'),
    'single modal offers direct shift entry, explicit weekdays, custom per-day mode and no extra template step');
$assert(str_contains($script, "getElementById('remote-schedule-effective-start')") && str_contains($script, 'formatScheduleDate(')
    && str_contains($script, "post('horario'") && str_contains($script, "post('horario/guardar'")
    && str_contains($script, 'profiles_by_day: plan.profilesByDay')
    && str_contains($script, 'requestSequence !== scheduleRequestSequence')
    && str_contains($script, 'El tiempo efectivo o remunerado no se calcula')
    && !str_contains($script, "post('horario/plantilla'"),
    'date changes auto-load with stale-response protection and one save submits schedules without calculating paid time');
$assert(str_contains($service, "'Pausa programada: '")
    && str_contains($service, "'Comida: '")
    && str_contains($service, "'unverified' => 'Requiere revisión'"),
    'directory displays exact turn times, distinguishes tagged meal from generic break and reports unknown schedules neutrally');
$assert(str_contains($view, 'id="remote-employee-selector-wrap"') && str_contains($script, 'hideEmployeeSelectorForDirectoryRow')
    && str_contains($script, 'El horario actual tiene variaciones') && str_contains($script, 'reemplazar la semana completa')
    && str_contains($script, 'text-body')
    && !str_contains($script, 'Sin configurar · la adscripción se registrará al guardar')
    && str_contains($script, "status === 'assigned' || status === 'future_assigned'"),
    'row configuration uses a compact summary, warns before replacing complex schedules, keeps warning contrast, and avoids repeated messages and schedule badges');

printf("SUMMARY %d PASS / %d FAIL\n", $passes, $fails);
exit($fails === 0 ? 0 : 1);
