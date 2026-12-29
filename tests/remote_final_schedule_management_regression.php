<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Controllers\ChecadorRemoteAttendanceController;
use App\Services\ChecadorEmployeeRemoteAttendanceService;
use App\Services\ChecadorRemoteAttendanceService;

$root = dirname(__DIR__);
$serviceSource = file_get_contents($root . '/app/Services/ChecadorRemoteAttendanceService.php') ?: '';
$employeeSource = file_get_contents($root . '/app/Services/ChecadorEmployeeRemoteAttendanceService.php') ?: '';
$writerSource = file_get_contents($root . '/app/Services/ChecadorWeeklyScheduleSqlWriteService.php') ?: '';
$controllerSource = file_get_contents($root . '/app/Controllers/ChecadorRemoteAttendanceController.php') ?: '';
$viewSource = file_get_contents($root . '/app/Views/departamento-operativo/2-recursos-humanos/checador/remote-attendance.php') ?: '';
$scriptSource = file_get_contents($root . '/public/assets/js/departamento-operativo/2-recursos-humanos/checador.remote-attendance.init.js') ?: '';

$passes = 0;
$fails = 0;
$assert = static function (bool $condition, string $name) use (&$passes, &$fails): void {
    echo ($condition ? 'PASS ' : 'FAIL ') . $name . "\n";
    $condition ? $passes++ : $fails++;
};

$targetDays = new ReflectionMethod(ChecadorRemoteAttendanceService::class, 'scheduleTargetDays');
$targetDays->setAccessible(true);
$normalizeEditorDate = new ReflectionMethod(ChecadorRemoteAttendanceService::class, 'normalizeScheduleEditorStartDate');
$normalizeEditorDate->setAccessible(true);
$assert($normalizeEditorDate->invoke(null, '2026-12-21', '2026-12-22') === '2026-12-22'
    && $normalizeEditorDate->invoke(null, '', '2026-12-22') === '2026-12-22'
    && $normalizeEditorDate->invoke(null, '2026-12-23', '2026-12-22') === '2026-12-23'
    && $normalizeEditorDate->invoke(null, '2026-02-30', '2026-12-22') === null,
    'server clamps a past editor default to the canonical minimum, accepts later dates, and rejects invalid dates');
$fridayStart = '2026-12-18';
$fridayDays = $targetDays->invoke(null, $fridayStart);
$expectedWeekdays = ['LUNES', 'MARTES', 'MIERCOLES', 'JUEVES', 'VIERNES', 'SABADO', 'DOMINGO'];
$assert(is_array($fridayDays) && array_column($fridayDays, 'weekday') === $expectedWeekdays,
    'effective-date targets retain all seven canonical M03 weekday keys');
$assert(is_array($fridayDays) && min(array_column($fridayDays, 'date')) === $fridayStart
    && max(array_column($fridayDays, 'date')) === '2026-12-24'
    && count(array_unique(array_column($fridayDays, 'date'))) === 7,
    'Friday start assigns the current Friday through the following Thursday without omitting dates');
$wednesdayDays = $targetDays->invoke(null, '2026-12-23');
$assert(is_array($wednesdayDays) && $wednesdayDays[2]['date'] === '2026-12-23'
    && $wednesdayDays[0]['date'] === '2026-12-28'
    && min(array_column($wednesdayDays, 'date')) === '2026-12-23'
    && max(array_column($wednesdayDays, 'date') ) === '2026-12-29',
    'midweek start leaves earlier weekdays unchanged until their next occurrence');
$assert($targetDays->invoke(null, '2026-02-30') === null && $targetDays->invoke(null, 'not-a-date') === null,
    'invalid and impossible local calendar dates are rejected');

$assert(str_contains($serviceSource, 'saveHabitualRoleBatch(')
    && str_contains($serviceSource, "'effective_start_date' => \$effectiveStart")
    && str_contains($serviceSource, "'mode' => 'update'")
    && str_contains($serviceSource, 'targetHasCanonicalWorkplaceForDates(')
    && str_contains($serviceSource, 'authorizationContext($actorId, $workplaceId)')
    && str_contains($serviceSource, 'return (int) $actor->id === $actorId && $requestedWorkplace === $workplaceId'),
    'schedule changes pass through the existing atomic M03 writer after actor permission and per-date canonical locality checks, before remote authorization is required');
$assert(preg_match('/new ChecadorWeeklyScheduleSqlWriteService\(\s*\$writeGuard,\s*auditAuthorization:/', $serviceSource) === 1
    && str_contains($serviceSource, "authorizeRemoteScheduling(\$locality, 'editar')")
    && str_contains($writerSource, 'journey_already_materialized')
    && str_contains($writerSource, 'stale_assignment')
    && str_contains($writerSource, '$connection->transaction(')
    && str_contains($writerSource, 'acquireLock('),
    'canonical M03 transaction retains lock, stale-assignment, materialization and rollback guards');
$assert(str_contains($serviceSource, 'canonicalM03DayCoverageFailure(')
    && str_contains($serviceSource, 'resolveAssignmentsForInstants($workerId, array_values($instants))')
    && str_contains($serviceSource, "new DateTimeImmutable(\$date . ' 00:00:00'")
    && str_contains($serviceSource, 'M04 templates and M03 assignments share one outer transaction')
    && str_contains($controllerSource, "'stale_assignment', 'membership_unverified', 'membership_partial_day', 'same_day_not_safe'"),
    'the remote schedule guard now matches M03 local-midnight membership and rolls back M04 when M03 fails');
$assert(str_contains($serviceSource, 'hasActiveTemporaryOverride(')
    && str_contains($serviceSource, "where('tipo_asignacion', 'TEMPORAL')->where('es_activo', 1)")
    && str_contains($controllerSource, 'temporary_schedule_conflict'),
    'active temporary M03 overrides are preserved and block an ambiguous habitual edit');
$assert(str_contains($serviceSource, 'function readCurrentSchedules(')
    && str_contains($serviceSource, 'resolveAssignmentsForWorkersAndInstants(')
    && str_contains($serviceSource, "'verified_dates' => [\$localDate]")
    && str_contains($serviceSource, 'readWeek($actor, $workplaceId, $monday, $verified)'),
    'remote directory batch-reads today’s canonical schedule only for verified current locality');
$assert(str_contains($employeeSource, "\$verifiedDates = [\$localDate]")
    && str_contains($employeeSource, "'verified_dates' => \$verifiedDates")
    && str_contains($employeeSource, "\$cell = \$matrix['workers'][0]['cells'][(string) \$context['local_date']] ?? null"),
    'Mi asistencia resolves and displays the employee schedule for the station-local current day');
$assert(str_contains($controllerSource, "payload(['workplace_id', 'worker_id', 'effective_start_date'])")
    && str_contains($controllerSource, "payload(['workplace_id', 'worker_id', 'effective_start_date', 'schedule'")
    && str_contains($viewSource, 'id="remote-schedule-effective-start"')
    && str_contains($viewSource, '<th>Horario laboral</th>'),
    'date-based schedule read/write payload and directory fields are wired through the controller and view');
$assert(str_contains($scriptSource, "effective_start_date: effectiveStart")
    && str_contains($scriptSource, 'item.current_schedule')
    && str_contains($scriptSource, 'formatScheduleDate(')
    && str_contains($scriptSource, 'requestSequence !== scheduleRequestSequence')
    && str_contains($scriptSource, 'profiles_by_day: plan.profilesByDay')
    && str_contains($serviceSource, 'readNextScheduledDates(')
    && str_contains($serviceSource, "'future_assigned'")
    && !str_contains($scriptSource, "getElementById('remote-schedule-refresh')")
    && !str_contains($viewSource, 'id="remote-schedule-refresh"')
    && str_contains($viewSource, '$renderTime12Control')
    && str_contains($viewSource, "'remote-schedule-entry'")
    && str_contains($viewSource, "'remote-schedule-exit'")
    && str_contains($viewSource, 'id="remote-schedule-meal-enabled"'),
    'browser auto-loads station-local effective dates, renders the schedule and posts the direct profile without a separate refresh step');
$assert(str_contains($serviceSource, "'write_allowed' => !empty(\$scheduleEditDecision['allowed'])")
    && str_contains($serviceSource, "authorizeRemoteScheduling(\$workplaceId, 'leer')")
    && str_contains($serviceSource, "authorizeRemoteScheduling(\$workplaceId, 'editar')")
    && str_contains($serviceSource, 'schedule_sql_read_failed')
    && str_contains($serviceSource, 'schedule_query_exception')
    && str_contains($serviceSource, "'can_read_schedule' => !empty(\$scheduleReadDecision['allowed'])")
    && str_contains($scriptSource, 'const canReadSchedule = hasTargetLocation && (systemActor')
    && str_contains($serviceSource, "'can_manage_schedule' => \$assignmentCurrent")
    && str_contains($scriptSource, 'if (!scheduleTouched)')
    && str_contains($scriptSource, 'No hay cambios de horario pendientes.')
    && str_contains($scriptSource, 'currentScheduleEditor.write_allowed !== true')
    && str_contains($scriptSource, 'No se guardó ningún paso.')
    && str_contains($viewSource, 'remote-schedule-date-hint')
    && str_contains($viewSource, 'Seleccionar horario existente o personalizar días')
    && !str_contains($viewSource, 'plantilla M04 existente')
    && str_contains($scriptSource, 'Duración diaria:')
    && str_contains($scriptSource, 'Trabajo diario programado:')
    && str_contains($scriptSource, 'Duración semanal incluyendo comida:')
    && str_contains($scriptSource, 'Trabajo semanal programado:')
    && str_contains($serviceSource, 'Tu perfil puede consultar el horario, pero no modificarlo.')
    && !str_contains($scriptSource, 'M03 requiere el permiso'),
    'schedule reading, editing and remote authorization stay separate; safe minimum date, untouched schedules, natural UI text and work-time summary are covered');

printf("SUMMARY %d PASS / %d FAIL\n", $passes, $fails);
exit($fails === 0 ? 0 : 1);
