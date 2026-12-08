<?php

declare(strict_types=1);

$esc = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$referenceDisclosure = static function (mixed $value) use ($esc): string {
    $full = trim((string) $value);
    if ($full === '') {
        return '<span class="text-muted">No disponible</span>';
    }
    $short = strlen($full) > 24 ? substr($full, 0, 12) . '…' . substr($full, -8) : $full;
    return '<details class="d-inline-block"><summary><code title="Referencia abreviada">' . $esc($short)
        . '</code></summary><code class="d-inline-block text-break user-select-all mt-1" title="Valor completo">'
        . $esc($full) . '</code></details>';
};
$selectedWorkplaceId = isset($selectedWorkplaceId) ? (int) $selectedWorkplaceId : null;
$selectedWorkplaceName = is_string($selectedWorkplaceName ?? null) ? trim($selectedWorkplaceName) : '';
$selectedWorkplaceDisplayName = $selectedWorkplaceName !== ''
    ? $selectedWorkplaceName
    : ($selectedWorkplaceId === null ? 'Sin centro seleccionado' : 'Centro autorizado');
$selectedDate = is_string($selectedDate ?? null) ? $selectedDate : '';
$selectedDateLabel = $selectedDate;
if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $selectedDate, $dateParts) === 1
    && checkdate((int) $dateParts[2], (int) $dateParts[3], (int) $dateParts[1])) {
    $monthNames = [1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
    $selectedDateLabel = (int) $dateParts[3] . ' de ' . $monthNames[(int) $dateParts[2]] . ' de ' . $dateParts[1];
}
$selectedWorkerId = isset($selectedWorkerId) ? (int) $selectedWorkerId : null;
$workerSelectOptions = is_array($workerSelectOptions ?? null) ? $workerSelectOptions : [];
$workerSelectAvailable = $workerSelectOptions !== [];
$attendanceRows = is_array($attendanceRows ?? null) ? $attendanceRows : [];
$observedOnlyEvents = is_array($observedOnlyEvents ?? null) ? $observedOnlyEvents : [];
$attendanceCoverage = is_array($attendanceCoverage ?? null) ? $attendanceCoverage : [];
$journeyEvaluationState = is_string($journeyEvaluationState ?? null) ? $journeyEvaluationState : 'not_run';
$syntheticDetailPreviewMode = ($syntheticDetailPreviewMode ?? false) === true;
$syntheticDemoMode = ($demoMode ?? false) === true || $syntheticDetailPreviewMode;
$persistentQaFixtureMode = ($persistentQaFixtureMode ?? false) === true;
$attendanceRoster = is_array($attendanceRoster ?? null) ? $attendanceRoster : [];
$attendanceRosterFallbackAllowed = ($attendanceRosterFallbackAllowed ?? false) === true;
$administrativeIncidences = is_array($administrativeIncidences ?? null) ? $administrativeIncidences : [];
$administrativeErrors = is_array($administrativeErrors ?? null) ? $administrativeErrors : [];
$baseUrl = '/departamento-operativo/recursos-humanos/checador/asistencia';
$reportBaseUrl = '/departamento-operativo/recursos-humanos/checador/reporte';
$contextParams = [
    'workplace_id' => $selectedWorkplaceId,
    'date' => $selectedDate !== '' ? $selectedDate : null,
    'snapshot_ref' => is_string($snapshotRef ?? null) && $snapshotRef !== '' ? $snapshotRef : null,
];
$contextParams = array_filter($contextParams, static fn(mixed $value): bool => $value !== null && $value !== '');
$buildWorkspaceUrl = static function (string $path, array $params): string {
    $query = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    return $path . ($query === '' ? '' : '?' . $query);
};
$dashboardHref = is_string($dashboardHref ?? null) && $dashboardHref !== ''
    ? $dashboardHref
    : '/departamento-operativo/recursos-humanos/checador';
$journeyBaseUrl = '/departamento-operativo/recursos-humanos/checador/jornadas';
$incidenceBaseUrl = '/departamento-operativo/recursos-humanos/checador/incidencias';
$state = (string) ($state ?? 'idle');
$successfulM01SqlRead = $state === 'success' && ($m01SqlReadSuccessful ?? false) === true;
$coverageStatus = (string) ($attendanceCoverage['status'] ?? 'unknown');
$showCoverageIndicator = $state === 'success'
    && ($attendanceCoverage['complete'] ?? false) !== true
    && in_array($coverageStatus, ['partial', 'source_completeness_unknown', 'synthetic_qa_fixture', 'synthetic_qa_fixture_partial'], true);
$showJourneyNotEvaluated = $state === 'success'
    && $journeyEvaluationState === 'not_evaluated'
    && !$persistentQaFixtureMode;
$attendanceTableEmptyMessage = match ($state) {
    'success' => 'Sin marcaciones observadas para esta consulta.',
    'loading' => 'Cargando la asistencia…',
    'idle' => 'Selecciona un centro autorizado para consultar la asistencia.',
    'snapshot_expired', 'snapshot_state_unavailable' => 'La consulta ya no está disponible. Vuelve a cargar la asistencia.',
    default => 'No fue posible consultar la asistencia. Intenta nuevamente.',
};
$stateMessageForAttendance = match ($state) {
    'success' => '',
    'idle' => 'Selecciona un centro autorizado para consultar la asistencia.',
    'snapshot_expired', 'snapshot_state_unavailable' => 'La consulta ya no está disponible. Vuelve a cargar la asistencia.',
    'error' => 'No fue posible cargar la asistencia. Intenta nuevamente más tarde.',
    default => 'La asistencia no está disponible para esta consulta.',
};
$slotDefinitions = [
    'ENTRY:1' => 'Entrada 1',
    'EXIT:1' => 'Salida 1',
    'ENTRY:2' => 'Entrada 2',
    'EXIT:2' => 'Salida 2',
];
$statusPresentation = static fn(string $status): array => match ($status) {
    'evaluated' => ['Evaluación disponible', 'bg-success-subtle border border-success-subtle text-body-emphasis', 'ti-circle-check'],
    'review' => ['Requiere revisión', 'bg-warning-subtle border border-warning-subtle text-body-emphasis', 'ti-alert-triangle'],
    'ambiguous' => ['Pendiente de revisión', 'bg-warning-subtle border border-warning-subtle text-body-emphasis', 'ti-alert-triangle'],
    'incomplete' => ['Información insuficiente', 'bg-info-subtle border border-info-subtle text-body-emphasis', 'ti-info-circle'],
    'pending_review' => ['Pendiente de revisión', 'bg-warning-subtle border border-warning-subtle text-body-emphasis', 'ti-clock'],
    'entry_exit_recorded' => ['Entrada y salida registradas', 'bg-success-subtle border border-success-subtle text-body-emphasis', 'ti-circle-check'],
    'exit_pending' => ['Salida pendiente', 'bg-warning-subtle border border-warning-subtle text-body-emphasis', 'ti-clock'],
    'classification_pending' => ['Pendiente de clasificación', 'bg-info-subtle border border-info-subtle text-body-emphasis', 'ti-clock'],
    'no_observed_event' => ['Sin marcación', 'bg-body-secondary border text-body-emphasis', 'ti-minus'],
    'unscheduled_marked' => ['Sin horario asignado', 'bg-info-subtle border border-info-subtle text-body-emphasis', 'ti-calendar-off'],
    'day_off_marked' => ['Marcación en descanso', 'bg-primary-subtle border border-primary-subtle text-body-emphasis', 'ti-info-circle'],
    'automatic_lateness' => ['Retardo', 'bg-warning-subtle border border-warning-subtle text-body-emphasis', 'ti-clock-exclamation'],
    'possible_lateness' => ['Posible retardo', 'bg-warning-subtle border border-warning-subtle text-body-emphasis', 'ti-clock-exclamation'],
    'justified_lateness' => ['Retardo justificado', 'bg-warning-subtle border border-warning-subtle text-body-emphasis', 'ti-circle-check'],
    'm06_authorized_lateness' => ['Retardo autorizado', 'bg-success-subtle border border-success-subtle text-body-emphasis', 'ti-circle-check'],
    'permission_applied' => ['Permiso aplicado', 'bg-success-subtle border border-success-subtle text-body-emphasis', 'ti-circle-check'],
    'vacation_applied' => ['Vacaciones aplicadas', 'bg-success-subtle border border-success-subtle text-body-emphasis', 'ti-calendar-check'],
    'disability_applied' => ['Incapacidad aplicada', 'bg-success-subtle border border-success-subtle text-body-emphasis', 'ti-first-aid-kit'],
    'punches_unavailable' => ['Marcaciones no disponibles', 'bg-danger-subtle border border-danger-subtle text-body-emphasis', 'ti-alert-triangle'],
    'journey_unavailable' => ['Resultado de asistencia no disponible', 'bg-danger-subtle border border-danger-subtle text-body-emphasis', 'ti-alert-triangle'],
    'journey_not_evaluated' => ['Pendiente de evaluación', 'bg-info-subtle border border-info-subtle text-body-emphasis', 'ti-clock'],
    'calculation_pending' => ['Evaluación pendiente', 'bg-info-subtle border border-info-subtle text-body-emphasis', 'ti-clock'],
    'calculation_unavailable' => ['Evaluación no disponible', 'bg-danger-subtle border border-danger-subtle text-body-emphasis', 'ti-alert-triangle'],
    'day_off_recorded' => ['Descanso registrado', 'bg-primary-subtle border border-primary-subtle text-body-emphasis', 'ti-info-circle'],
    'authorized_absence' => ['Falta registrada', 'bg-danger-subtle border border-danger-subtle text-body-emphasis', 'ti-calendar-x'],
    default => ['No determinado', 'bg-body-secondary border text-body-emphasis', 'ti-info-circle'],
};
$localDateTime = static function (mixed $utc, mixed $timezone): string {
    if (!is_string($utc) || trim($utc) === '' || !\App\Services\ChecadorOperationalPeriod::isIanaTimezone(is_string($timezone) ? $timezone : null)) return 'No disponible';
    try {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone((string) $timezone))->format('Y-m-d H:i:s');
    } catch (Throwable) { return 'No disponible'; }
};
$formatSeconds = static function (mixed $seconds): string {
    if (!is_int($seconds)) return 'No disponible';
    $absolute = abs($seconds);
    $minutes = intdiv($absolute, 60);
    $remainder = $absolute % 60;
    return ($seconds > 0 ? '+' : ($seconds < 0 ? '−' : '')) . $minutes . ' min' . ($remainder > 0 ? ' ' . $remainder . ' s' : '');
};
$formatDuration = static function (mixed $seconds): string {
    if (!is_int($seconds) || $seconds < 0) return 'No disponible';
    $minutes = intdiv($seconds, 60);
    $remainder = $seconds % 60;
    return $minutes . ($minutes === 1 ? ' minuto' : ' minutos') . ($remainder > 0 ? ' ' . $remainder . ' s' : '');
};
$formatHoursMinutes = static function (mixed $seconds): string {
    if (!is_int($seconds) || $seconds < 0) return 'No disponible';
    $minutes = intdiv($seconds, 60);
    $hours = intdiv($minutes, 60);
    $remainingMinutes = $minutes % 60;
    return $hours > 0 ? $hours . ' h ' . $remainingMinutes . ' min' : $remainingMinutes . ' min';
};
$scheduleStatusLabel = static fn(string $status): string => match ($status) {
    'DAY_OFF' => 'Descanso programado',
    'UNSCHEDULED', 'UNSCHEDULED_DAY' => 'Sin horario asignado',
    'UNKNOWN' => 'Horario no determinado',
    'INCOMPLETE', 'DATA_INCOMPLETE' => 'Horario no concluyente',
    'SCHEDULED' => 'Horario disponible',
    default => 'Horario no disponible',
};
$incidenceCategoryLabel = static fn(mixed $category): string => match ((string) $category) {
    'VACATION' => 'Vacaciones',
    'PERMISSION' => 'Permiso',
    'DISABILITY' => 'Incapacidad',
    'AUTHORIZED_LATENESS' => 'Retardo autorizado',
    'AUTHORIZED_EARLY_DEPARTURE' => 'Salida anticipada autorizada',
    'OFFICIAL_MISSION' => 'Misión oficial',
    default => 'Tipo no disponible',
};

$viewRows = [];
foreach ($attendanceRows as $rowIndex => $attendanceRow) {
    if (!is_array($attendanceRow)) {
        continue;
    }
    $workerId = (int) ($attendanceRow['worker_id'] ?? 0);
    if ($workerId < 1) {
        continue;
    }

    $name = trim((string) ($attendanceRow['full_name'] ?? ''));
    if ($name === '' || preg_match('/^Trabajador\s+\d+$/u', $name) === 1) {
        $name = 'Nombre no disponible';
    }
    $schedule = is_array($attendanceRow['schedule'] ?? null) ? $attendanceRow['schedule'] : null;
    $scheduleStatus = (string) ($schedule['estado_jornada'] ?? 'UNKNOWN');
    $scheduleText = $scheduleStatusLabel($scheduleStatus);
    $scheduleDetail = $scheduleText;
    $segments = is_array($schedule['horario_local']['segmentos'] ?? null) ? $schedule['horario_local']['segmentos'] : [];
    if ($scheduleStatus === 'SCHEDULED' && $segments !== []) {
        $segmentLabels = [];
        foreach ($segments as $segment) {
            if (!is_array($segment)) {
                continue;
            }
            $start = substr((string) ($segment['hora_inicio_local'] ?? ''), 0, 5);
            $end = substr((string) ($segment['hora_fin_local'] ?? ''), 0, 5);
            $segmentLabels[] = ($start !== '' ? $start : '—') . '–' . ($end !== '' ? $end : '—')
                . ((int) ($segment['dia_offset_fin'] ?? 0) > 0 ? ' (día siguiente)' : '');
        }
        if ($segmentLabels !== []) {
            $scheduleSource = (string) ($schedule['source'] ?? '');
            $schedulePrefix = match ($scheduleSource) {
                'persisted_coverage' => 'Horario de comodín: ' . (trim((string) ($schedule['nombre'] ?? '')) ?: 'Turno') . ' · ',
                'assigned' => 'Horario habitual: ' . (trim((string) ($schedule['nombre'] ?? '')) ?: 'Turno') . ' · ',
                default => 'Horario guardado para la fecha: ',
            };
            $scheduleText = implode('; ', $segmentLabels);
            $scheduleDetail = $schedulePrefix . $scheduleText;
        }
    } elseif ($schedule !== null && ($schedule['source'] ?? '') === 'persisted_coverage'
        && $scheduleStatus === 'DAY_OFF') {
        $scheduleText = 'Descanso de comodín confirmado';
        $scheduleDetail = $scheduleText;
    } elseif ($schedule === null && ($attendanceRow['schedule_error'] ?? null) !== null) {
        $scheduleText = match ($attendanceRow['schedule_error']) {
            'unassigned' => 'Sin programación asignada',
            'ambiguous' => 'Conflicto de asignaciones',
            'membership_unverified' => 'Adscripción no confirmada',
            'coverage_conflict' => 'Cobertura no concluyente',
            'coverage_unavailable' => 'Cobertura no disponible',
            'assignment_read_failed' => 'Programación no disponible',
            default => 'Horario no disponible',
        };
    }

    if (!isset($schedulePrefix)) $scheduleDetail = $scheduleText;
    unset($schedulePrefix);

    $slots = [];
    $ambiguousSlots = [];
    $evidence = [];
    foreach ($slotDefinitions as $slotKey => $label) {
        $slotValue = is_array($attendanceRow['slots'][$slotKey] ?? null) ? $attendanceRow['slots'][$slotKey] : [];
        $localTime = is_array($slotValue['time_local'] ?? null) ? $slotValue['time_local'] : null;
        $event = is_array($slotValue['event'] ?? null) ? $slotValue['event'] : null;
        $slots[$slotKey] = ['label' => $label, 'value' => $slotValue, 'time_local' => $localTime, 'event' => $event];
        if (($slotValue['ambiguous'] ?? false) === true) {
            $ambiguousSlots[$slotKey] = true;
        }
        if ($event !== null) {
            $evidence[] = ['label' => $label, 'event' => $event, 'local' => $localTime];
        }
    }
    // A single confirmed work segment has one final exit, not a meal break.
    $workSegments = array_values(array_filter($segments, static fn(mixed $segment): bool =>
        is_array($segment) && strtoupper((string) ($segment['tipo_segmento'] ?? '')) === 'WORK'));
    $displaySlots = ['ENTRY:1', 'EXIT:1', 'ENTRY:2', 'EXIT:2'];
    if (count($workSegments) === 1 && count($segments) === 1
        && (int) ($workSegments[0]['ordinal'] ?? 0) === 1) {
        $displaySlots = ['ENTRY:1', null, null, 'EXIT:1'];
    } elseif (count($workSegments) !== 2 || count($segments) !== 2
        || (int) ($workSegments[0]['ordinal'] ?? 0) !== 1 || (int) ($workSegments[1]['ordinal'] ?? 0) !== 2) {
        // Do not label an unconfirmed segment as a meal or final exit.
        $displaySlots = ['ENTRY:1', null, null, null];
    }
    foreach (is_array($attendanceRow['additional_events'] ?? null) ? $attendanceRow['additional_events'] : [] as $event) {
        if (!is_array($event)) {
            continue;
        }
        $role = (string) ($event['pairing_role'] ?? '');
        $ordinal = is_int($event['segment_ordinal'] ?? null) ? $event['segment_ordinal'] : null;
        $roleKey = in_array($role, ['ENTRY', 'EXIT'], true) && $ordinal !== null ? $role . ':' . $ordinal : '';
        $evidence[] = [
            'label' => isset($ambiguousSlots[$roleKey]) ? 'Registro con posición repetida' : match ($role) {
                'SURPLUS' => 'Marcación adicional',
                'UNMATCHED' => 'Registro sin emparejar',
                'ENTRY' => $ordinal !== null ? 'Entrada ' . $ordinal : 'Entrada · segmento no disponible',
                'EXIT' => $ordinal !== null ? 'Salida ' . $ordinal : 'Salida · segmento no disponible',
                default => 'Registro pendiente de clasificación',
            },
            'event' => $event,
            'local' => is_array($event['local_time'] ?? null) ? $event['local_time'] : null,
        ];
    }

    $rowStatus = (string) ($attendanceRow['status'] ?? 'unknown');
    $recognized = (string) ($attendanceRow['recognized_attendance'] ?? '');
    if (in_array($recognized, ['entry_exit_recorded', 'exit_pending', 'pending_review'], true)
        && !in_array($rowStatus, ['ambiguous', 'review', 'pending_review', 'journey_unavailable', 'punches_unavailable', 'day_off_recorded'], true)) {
        $rowStatus = $recognized;
    } elseif (($attendanceRow['p1_status'] ?? '') === 'UNMATCHED_NO_PUNCHES'
        && ($attendanceRow['observed_count'] ?? null) === 0 && $rowStatus === 'incomplete') {
        $rowStatus = 'no_observed_event';
    }
    $hasUnclassifiedEvent = false;
    foreach (is_array($attendanceRow['additional_events'] ?? null) ? $attendanceRow['additional_events'] : [] as $event) {
        if (is_array($event) && trim((string) ($event['pairing_role'] ?? '')) === '') $hasUnclassifiedEvent = true;
    }
    $entry = $attendanceRow['slots']['ENTRY:1']['event'] ?? null;
    $exit = $attendanceRow['slots']['EXIT:1']['event'] ?? null;
    $firstObserved = is_array($attendanceRow['first_observed_event'] ?? null)
        ? $attendanceRow['first_observed_event'] : null;
    $entryObservedOnly = false;
    $noScheduleAssigned = in_array($scheduleStatus, ['UNSCHEDULED', 'UNSCHEDULED_DAY'], true)
        || ($schedule === null && ($attendanceRow['schedule_error'] ?? null) === 'unassigned');
    $observedScheduleContext = $scheduleStatus === 'DAY_OFF' || $noScheduleAssigned;
    $protectedObservedState = in_array($rowStatus, [
        'ambiguous', 'review', 'pending_review', 'journey_unavailable', 'punches_unavailable', 'calculation_unavailable',
    ], true);
    if ($observedScheduleContext && !$protectedObservedState && $entry === null && $exit === null
        && is_array($firstObserved['event'] ?? null) && is_array($firstObserved['time_local'] ?? null)) {
        $slots['ENTRY:1']['event'] = $firstObserved['event'];
        $slots['ENTRY:1']['time_local'] = $firstObserved['time_local'];
        $entryObservedOnly = true;
    }
    if ($scheduleStatus === 'DAY_OFF' && $firstObserved !== null && $entry === null && $exit === null
        && !$protectedObservedState) {
        $rowStatus = 'day_off_marked';
    } elseif ($noScheduleAssigned && $firstObserved !== null && $entry === null && $exit === null
        && !$protectedObservedState) {
        $rowStatus = 'unscheduled_marked';
    }
    $status = $statusPresentation($rowStatus);
    if (in_array($rowStatus, ['incomplete', 'journey_not_evaluated', 'classification_pending'], true)) {
        if ($hasUnclassifiedEvent) {
            $status = $statusPresentation('classification_pending');
        } elseif ($rowStatus === 'incomplete' && is_array($entry) && $exit === null) {
            $status = ['Salida pendiente', 'bg-warning-subtle border border-warning-subtle text-body-emphasis', 'ti-clock'];
        } elseif ($rowStatus === 'incomplete' && strtoupper((string) ($attendanceRow['p2_status'] ?? '')) === 'PENDING_SYNC') {
            $status = ['Sincronización pendiente', 'bg-info-subtle border border-info-subtle text-body-emphasis', 'ti-refresh'];
        }
    }
    $evaluation = is_array($attendanceRow['administrative_evaluation'] ?? null) ? $attendanceRow['administrative_evaluation'] : null;
    $lateness = is_array($attendanceRow['automatic_lateness'] ?? null) ? $attendanceRow['automatic_lateness'] : null;
    $evaluationStatus = strtoupper(trim((string) ($evaluation['status'] ?? '')));
    $humanReviewStatus = strtoupper(trim((string) ($evaluation['human_review_status'] ?? '')));
    $latenessStatus = strtoupper(trim((string) ($lateness['status'] ?? '')));
    $latenessIndicator = strtoupper(trim((string) ($lateness['provisional_indicator'] ?? '')));
    $workerIncidences = is_array($administrativeIncidences[$workerId] ?? null) ? $administrativeIncidences[$workerId] : [];
    $hasActiveM06Lateness = count(array_filter($workerIncidences, static fn(mixed $item): bool =>
        is_array($item) && ($item['category'] ?? null) === 'AUTHORIZED_LATENESS' && ($item['current_status'] ?? null) === 'ACTIVE'
    )) > 0;
    $effectiveM06Lateness = \App\Services\ChecadorAttendanceProjection::hasEffectiveAuthorizedLateness(
        $workerIncidences, $lateness ?? [], (int) $workerId, (int) ($selectedWorkplaceId ?? 0), $selectedDate
    );
    $temporaryAttendance = is_array($attendanceRow['temporary_attendance'] ?? null)
        ? $attendanceRow['temporary_attendance'] : null;
    $temporaryAttendanceStatus = strtoupper(trim((string) ($temporaryAttendance['status'] ?? '')));
    $temporaryAttendanceAvailable = ($temporaryAttendance['availability'] ?? '') === 'available';
    $officialCalculationPending = in_array((string) ($attendanceRow['p2_status'] ?? ''), ['PENDING_SYNC', 'PENDING_SYNC_COMPLETION'], true);
    $persistedProvisional = $latenessStatus === 'PROVISIONAL'
        || in_array((string) ($attendanceRow['p1_status'] ?? ''), ['PENDING_SYNC_COMPLETION'], true)
        || in_array((string) ($attendanceRow['p2_status'] ?? ''), ['PENDING_SYNC', 'PENDING_SYNC_COMPLETION'], true);
    $protectedAttendanceStatus = in_array($rowStatus, [
        'review', 'ambiguous', 'pending_review', 'journey_unavailable', 'punches_unavailable',
        'calculation_unavailable', 'day_off_recorded', 'day_off_marked',
    ], true);
    // An automatic pending evaluation is not a human decision. A canonical
    // temporal status may describe a no-punch journey even while J1 is open.
    $temporalWithoutPunches = $temporaryAttendanceAvailable
        && in_array($temporaryAttendanceStatus, ['ENTRADA_PENDIENTE', 'ENTRADA_VENCIDA', 'POSIBLE_FALTA'], true)
        && ($attendanceRow['observed_count'] ?? null) === 0
        && ($attendanceRow['p1_status'] ?? '') === 'PENDING_SYNC_COMPLETION'
        && !$hasUnclassifiedEvent && $ambiguousSlots === []
        && !in_array($rowStatus, ['ambiguous', 'review', 'journey_unavailable', 'punches_unavailable', 'calculation_unavailable', 'day_off_recorded'], true)
        && !in_array($humanReviewStatus, ['REVIEWED_APPROVED', 'REVIEWED_REJECTED'], true)
        && $evaluationStatus !== 'FALTA';
    if ($temporalWithoutPunches) {
        $protectedAttendanceStatus = false;
    }
    if (($humanReviewStatus === 'PENDING_REVIEW' || $evaluationStatus === 'REVIEW_REQUIRED') && !$temporalWithoutPunches) {
        $status = $statusPresentation('pending_review');
    } elseif ($evaluationStatus === 'FALTA' && $humanReviewStatus !== 'REVIEWED_REJECTED') {
        $status = $statusPresentation('authorized_absence');
    } elseif (!$protectedAttendanceStatus && $temporaryAttendanceAvailable && $temporaryAttendanceStatus === 'ENTRADA_PENDIENTE') {
        $status = ['Entrada pendiente', 'bg-info-subtle border border-info-subtle text-body-emphasis', 'ti-clock'];
    } elseif (!$protectedAttendanceStatus && $temporaryAttendanceAvailable && $temporaryAttendanceStatus === 'ENTRADA_VENCIDA') {
        $status = ['Entrada vencida', 'bg-warning-subtle border border-warning-subtle text-body-emphasis', 'ti-clock-exclamation'];
    } elseif (!$protectedAttendanceStatus && $temporaryAttendanceAvailable && $temporaryAttendanceStatus === 'POSIBLE_FALTA') {
        $status = ['Posible falta', 'bg-warning-subtle border border-warning-subtle text-body-emphasis', 'ti-alert-triangle'];
    }
    $punctualityLabel = match (true) {
        $latenessStatus === 'RETARDO' && !empty($lateness['justified']) => 'Retardo justificado',
        $latenessStatus === 'RETARDO' => 'Retardo',
        $latenessStatus === 'SIN_RETARDO' => 'Sin retardo',
        $latenessStatus === 'PROVISIONAL' && $latenessIndicator === 'POSIBLE_RETARDO' => 'Posible retardo',
        $latenessStatus === 'PROVISIONAL' && $latenessIndicator === 'SIN_POSIBLE_RETARDO' => 'Dentro de tolerancia',
        default => null,
    };
    $criticalSyncStatusLabel = null;
    $confirmedAbsence = $evaluationStatus === 'FALTA' && $humanReviewStatus !== 'REVIEWED_REJECTED';
    $criticalAttendanceState = $protectedAttendanceStatus
        || $rowStatus === 'unscheduled_marked'
        || $humanReviewStatus === 'PENDING_REVIEW'
        || $evaluationStatus === 'REVIEW_REQUIRED'
        || $confirmedAbsence;
    if ($effectiveM06Lateness && !$criticalAttendanceState && !$temporalWithoutPunches) {
        $status = $statusPresentation('m06_authorized_lateness');
        $punctualityLabel = $latenessStatus === 'PROVISIONAL' && $latenessIndicator === 'POSIBLE_RETARDO'
            ? 'Posible retardo' : null;
        if ($officialCalculationPending) $criticalSyncStatusLabel = 'Sincronización pendiente';
    } elseif ($latenessStatus === 'RETARDO' && !$criticalAttendanceState && !$temporalWithoutPunches) {
        $status = $statusPresentation($effectiveM06Lateness ? 'm06_authorized_lateness'
            : (!empty($lateness['justified']) ? 'justified_lateness' : 'automatic_lateness'));
        $punctualityLabel = null;
        if ($officialCalculationPending) {
            $criticalSyncStatusLabel = 'Sincronización pendiente';
        }
    } elseif ($latenessStatus === 'PROVISIONAL' && $latenessIndicator === 'POSIBLE_RETARDO'
        && !$criticalAttendanceState && !$temporalWithoutPunches) {
        $status = $statusPresentation('possible_lateness');
        $punctualityLabel = null;
    }
    if (!$criticalAttendanceState && !$temporalWithoutPunches) {
        $appliedEvaluationStatus = match ($evaluationStatus) {
            'PERMISSION_APPLIED' => 'permission_applied',
            'VACATION_APPLIED' => 'vacation_applied',
            'DISABILITY_APPLIED' => 'disability_applied',
            default => null,
        };
        if ($appliedEvaluationStatus !== null) $status = $statusPresentation($appliedEvaluationStatus);
    }
    $administrativeEffectLabels = !$criticalAttendanceState && !$temporalWithoutPunches
        ? \App\Services\ChecadorAttendanceProjection::administrativeEffectLabels($attendanceRow)
        : [];
    $administrativeEffectLabels = array_values(array_filter($administrativeEffectLabels, static fn(string $label): bool =>
        $label !== $status[0] && !($effectiveM06Lateness && $label === 'Retardo justificado')
    ));
    $secondaryAttendanceLabels = $criticalSyncStatusLabel !== null
        ? [$criticalSyncStatusLabel]
        : array_values(array_unique(array_filter([$punctualityLabel, ...$administrativeEffectLabels], 'is_string')));
    $latenessDetailState = match (true) {
        $effectiveM06Lateness => 'Retardo autorizado',
        $latenessStatus === 'RETARDO' && !empty($lateness['justified']) => 'Retardo justificado',
        $latenessStatus === 'RETARDO' => 'Retardo',
        $latenessStatus === 'SIN_RETARDO' => 'Sin retardo',
        $latenessStatus === 'INDETERMINADO' => 'Puntualidad no determinada',
        $latenessStatus === 'PROVISIONAL' && $latenessIndicator === 'POSIBLE_RETARDO' => 'Posible retardo; resultado provisional',
        $latenessStatus === 'PROVISIONAL' && $latenessIndicator === 'SIN_POSIBLE_RETARDO' => 'Dentro de tolerancia; resultado provisional',
        $latenessStatus === 'PROVISIONAL' => 'Puntualidad provisional',
        default => null,
    };
    $latenessScheduledLocal = $lateness === null ? 'No disponible' : $localDateTime($lateness['scheduled_start_utc'] ?? null, $lateness['timezone'] ?? null);
    $latenessEntryLocal = $lateness === null ? 'No disponible' : $localDateTime($lateness['entry_occurred_at_utc'] ?? null, $lateness['timezone'] ?? null);
    $latenessDifference = $lateness === null || !is_int($lateness['delta_seconds'] ?? null) ? 'No disponible'
        : (($lateness['delta_seconds'] < 0 ? 'Entrada anticipada: ' : 'Diferencia de llegada: ') . $formatSeconds($lateness['delta_seconds']));
    $latenessSummary = null;
    if ($latenessStatus === 'RETARDO'
        || ($latenessStatus === 'PROVISIONAL' && $latenessIndicator === 'POSIBLE_RETARDO')) {
        $summaryParts = [];
        if (is_int($lateness['delta_seconds'] ?? null)) {
            $deltaSeconds = $lateness['delta_seconds'];
            $summaryParts[] = 'Llegada: ' . $formatHoursMinutes(abs($deltaSeconds))
                . ($deltaSeconds < 0 ? ' antes' : ' después') . ' del horario programado.';
        }
        if (is_int($lateness['tolerance_seconds'] ?? null) && $lateness['tolerance_seconds'] >= 0) {
            $summaryParts[] = 'Tolerancia: ' . $formatDuration($lateness['tolerance_seconds']) . '.';
        }
        $summaryParts[] = $effectiveM06Lateness
            ? 'Retardo autorizado.'
            : ($latenessStatus === 'PROVISIONAL'
                ? 'Retardo pendiente de confirmación.'
                : (!empty($lateness['justified']) ? 'Retardo justificado.' : 'Retardo confirmado.'));
        $latenessSummary = implode(' ', $summaryParts);
    }
    $evaluatedRawEvents = is_array($attendanceRow['evaluated_raw_events'] ?? null)
        ? $attendanceRow['evaluated_raw_events'] : null;
    $evaluatedRawEventCount = is_int($attendanceRow['evaluated_raw_event_count'] ?? null)
        ? $attendanceRow['evaluated_raw_event_count'] : null;
    $evaluatedRawEventsComplete = ($attendanceRow['evaluated'] ?? null) === true
        && $evaluatedRawEvents !== null
        && $evaluatedRawEventCount !== null
        && $evaluatedRawEventCount === count($evaluatedRawEvents);
    $displayCells = [];
    foreach ($displaySlots as $slotKey) {
        $slot = $slotKey !== null ? $slots[$slotKey] : ['time_local' => null, 'value' => [], 'event' => null];
        if ($entryObservedOnly && $slotKey === 'ENTRY:1') {
            $slot = ['time_local' => null, 'value' => [], 'event' => null];
        }
        $displayCells[] = ['slot' => $slot];
    }
    $observedCellEvents = [];
    $queuedEventKeys = [];
    $queueObservedEvent = static function (mixed $event) use (&$observedCellEvents, &$queuedEventKeys): void {
        if (!is_array($event)) return;
        $reference = trim((string) ($event['event_uuid'] ?? $event['id_evento'] ?? $event['id'] ?? ''));
        $key = $reference !== '' ? $reference : trim((string) ($event['ocurrido_at_utc'] ?? $event['captured_at_utc'] ?? ''));
        if ($key !== '' && isset($queuedEventKeys[$key])) return;
        if ($key !== '') $queuedEventKeys[$key] = true;
        $observedCellEvents[] = [
            'event' => $event,
            'time_local' => is_array($event['local_time'] ?? null) ? $event['local_time'] : null,
        ];
    };
    if ($entryObservedOnly && is_array($firstObserved['event'] ?? null)) {
        $queueObservedEvent($firstObserved['event']);
    }
    foreach (is_array($attendanceRow['additional_events'] ?? null) ? $attendanceRow['additional_events'] : [] as $event) {
        if (!is_array($event)) continue;
        $queueObservedEvent($event);
    }
    $visualObservedOnly = $observedScheduleContext && !$protectedObservedState && $entry === null && $exit === null;
    if ($visualObservedOnly && $observedCellEvents !== []) {
        usort($observedCellEvents, static fn(array $left, array $right): int => strcmp(
            (string) ($left['event']['ocurrido_at_utc'] ?? ''),
            (string) ($right['event']['ocurrido_at_utc'] ?? '')
        ));
        $first = $observedCellEvents[0];
        $displayCells[0]['slot'] = ['event' => $first['event'], 'time_local' => $first['time_local'], 'value' => []];
        if (count($observedCellEvents) > 1) {
            $last = $observedCellEvents[array_key_last($observedCellEvents)];
            $displayCells[3]['slot'] = ['event' => $last['event'], 'time_local' => $last['time_local'], 'value' => []];
        }
    }
    $pathSuffix = '/' . $workerId . '/' . rawurlencode($selectedDate);
    $journeyHref = $journeyBaseUrl . $pathSuffix;
    $incidenceHref = $incidenceBaseUrl . $pathSuffix;
    $reportHref = $selectedWorkplaceId !== null
        && $selectedWorkplaceId > 0
        && preg_match('/^\\d{4}-\\d{2}-\\d{2}$/D', $selectedDate) === 1
        ? $reportBaseUrl . $pathSuffix
        : null;
    $incidenceList = is_array($administrativeIncidences[$workerId] ?? null) ? $administrativeIncidences[$workerId] : null;
    $incidenceError = array_key_exists($workerId, $administrativeErrors);
    $incidenceAccessDenied = (string) ($administrativeErrors[$workerId] ?? '') === 'not_authorized';
    $activeLatenessIncidence = is_array($incidenceList) && count(array_filter($incidenceList, static fn(mixed $item): bool =>
        is_array($item) && ($item['category'] ?? null) === 'AUTHORIZED_LATENESS' && ($item['current_status'] ?? null) === 'ACTIVE'
    )) > 0;
    $activeLatenessAwaitingEvaluation = $activeLatenessIncidence && !$effectiveM06Lateness;
    $canCreateIncidence = ($incidenceCreateAllowed ?? false) === true
        && is_array($incidenceCreateKeys ?? null)
        && is_string($incidenceCreateKeys[$workerId] ?? null)
        && trim($incidenceCreateKeys[$workerId]) !== '';
    $viewRows[] = [
        'worker_id' => $workerId,
        'name' => $name,
        'employee_number' => trim((string) ($attendanceRow['employee_number'] ?? '')),
        'schedule' => $scheduleText,
        'schedule_detail' => $scheduleDetail,
        'schedule_source_label' => match ($schedule['source'] ?? '') {
            'persisted_coverage' => 'Cobertura de comodín',
            'assigned' => 'Horario habitual',
            default => null,
        },
        'worked_seconds' => ($attendanceRow['p1_status'] ?? '') === 'EXACT_PAIR'
            && ($attendanceRow['p2_status'] ?? '') === 'CALCULATED'
            && is_int($attendanceRow['worked_seconds'] ?? null) && $attendanceRow['worked_seconds'] >= 0
            ? $attendanceRow['worked_seconds'] : null,
        'provisional' => $persistedProvisional,
        'schedule_differences' => is_array($attendanceRow['schedule_differences'] ?? null) ? $attendanceRow['schedule_differences'] : [],
        'administrative_evaluation' => $evaluation,
        'automatic_lateness' => $lateness,
        'temporary_attendance' => $temporaryAttendance,
        'punctuality_label' => $punctualityLabel,
        'secondary_attendance_label' => implode(' · ', array_values(array_unique(array_filter([
            ...$secondaryAttendanceLabels,
            $activeLatenessAwaitingEvaluation ? 'Incidencia activa · evaluación pendiente de aplicación' : null,
        ], 'is_string')))) ?: null,
        'active_lateness_awaiting_evaluation' => $activeLatenessAwaitingEvaluation,
        'critical_sync_status_label' => $criticalSyncStatusLabel,
        'lateness_detail_state' => $latenessDetailState,
        'lateness_scheduled_local' => $latenessScheduledLocal,
        'lateness_entry_local' => $latenessEntryLocal,
        'lateness_difference' => $latenessDifference,
        'lateness_summary' => $latenessSummary,
        'slots' => $slots,
        'entry_observed_only' => $entryObservedOnly,
        'display_slots' => $displaySlots,
        'display_cells' => $displayCells,
        'evidence' => $evidence,
        'persisted_pairing_subset' => ($attendanceRow['persisted_pairing_subset'] ?? false) === true,
        'p1_coverage_status' => strtoupper((string) ($attendanceRow['p1_coverage_status'] ?? '')),
        'official_calculation_pending' => $officialCalculationPending,
        'evaluation_incomplete' => !$evaluatedRawEventsComplete
            && ($evaluatedRawEventCount !== null || $evaluatedRawEvents !== null),
        'status' => $status,
        'incidence_count' => is_int($attendanceRow['incidence_count'] ?? null) ? $attendanceRow['incidence_count'] : null,
        'incidences' => $incidenceList,
        'incidence_error' => $incidenceError,
        'incidence_access_denied' => $incidenceAccessDenied,
        'can_create_incidence' => $canCreateIncidence,
        'journey_href' => $journeyHref,
        'incidence_href' => $incidenceHref,
        'report_href' => $reportHref,
        'modal_id' => 'daily-attendance-detail-' . $workerId . '-' . (int) $rowIndex,
    ];
}

$rosterFallbackDisplayed = $state !== 'success'
    && $attendanceRosterFallbackAllowed
    && $viewRows !== [];
if ($rosterFallbackDisplayed) {
    $rosterMessage = trim((string) ($attendanceRoster['message'] ?? ''));
    $stateMessageForAttendance = 'Marcaciones no disponibles. Se muestra el padrón vigente autorizado como referencia; no confirma pertenencia histórica, asistencia ni horario para la fecha.'
        . ($rosterMessage !== '' ? ' ' . $rosterMessage : '');
} elseif ($state !== 'success') {
    // Only a roster explicitly marked displayable by the authenticated
    // controller may survive an unsuccessful API read.
    $viewRows = [];
}
?>

<div id="container" class="mb-4" data-attendance-state="<?= $esc($state) ?>" data-attendance-empty-message="<?= $esc($attendanceTableEmptyMessage) ?>">
    <header class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-3">
        <div>
            <h1 class="visually-hidden">Asistencia del día</h1>
            <div class="d-flex flex-wrap align-items-center gap-3 small text-muted">
                <?php if (!$syntheticDetailPreviewMode): ?>
                    <span class="d-inline-flex align-items-center gap-2">
                        <i class="ti ti-building-store" aria-hidden="true"></i>
                        <span><?= $esc(($selectedWorkplaceKind ?? 'Estación') . ':') ?> <strong class="text-body" data-checador-context-workplace><?= $esc($selectedWorkplaceDisplayName) ?></strong></span>
                    </span>
                <?php endif; ?>
                <?php if ($selectedDate !== ''): ?>
                    <span class="d-inline-flex align-items-center gap-2">
                        <i class="ti ti-calendar" aria-hidden="true"></i>
                        <span>Fecha laboral: <strong class="text-body" data-checador-context-date><?= $esc($selectedDateLabel) ?></strong></span>
                    </span>
                <?php endif; ?>
            </div>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            <button type="button" class="btn btn-primary" id="checador-search-modal-toggle" data-bs-toggle="modal" data-bs-target="#checador-filter-modal" aria-controls="checador-filter-modal">
                <i class="ti ti-search me-1" aria-hidden="true"></i>Buscar
            </button>
        </div>
    </header>

    <div data-checador-attendance-results data-attendance-state="<?= $esc($state) ?>" data-attendance-roster-fallback="<?= $rosterFallbackDisplayed ? 'true' : 'false' ?>" data-workplace-id="<?= $selectedWorkplaceId ?? '' ?>">

    <?php if ($stateMessageForAttendance !== ''): ?>
        <div class="alert <?= $state === 'idle' ? 'alert-info' : 'alert-warning' ?> py-2" role="status">
            <?= $esc($stateMessageForAttendance) ?>
        </div>
    <?php elseif (!$successfulM01SqlRead && ($attendanceCoverage['complete'] ?? false) !== true): ?>
        <div class="alert alert-info py-2" role="status">No se puede confirmar que estén todas las marcaciones del periodo.</div>
    <?php endif; ?>

    <div class="datatables">
        <div class="table-responsive">
            <table class="table table-striped table-bordered mb-0 align-middle w-100 portal-table portal-table--selectable" style="font-size: .82rem;" id="checador-daily-attendance-table">
                    <caption class="<?= ($showCoverageIndicator || $showJourneyNotEvaluated || $rosterFallbackDisplayed) ? 'caption-top text-start small text-body-secondary py-1' : 'visually-hidden' ?>">
                        <span class="visually-hidden"><?= $rosterFallbackDisplayed ? 'Padrón autorizado de referencia; no constituye evidencia de asistencia en la fecha consultada.' : 'Asistencia observada por colaborador para la fecha laboral seleccionada.' ?></span>
                        <?php if ($rosterFallbackDisplayed): ?><span class="d-inline-flex align-items-center gap-1" role="status"><i class="ti ti-info-circle text-warning-emphasis" aria-hidden="true"></i><span>PADRÓN DE REFERENCIA: las marcaciones no están disponibles.</span></span><?php endif; ?>
                        <?php if ($showCoverageIndicator && !$successfulM01SqlRead): ?>
                            <span class="d-inline-flex align-items-center gap-1" role="status"><i class="ti ti-info-circle text-warning-emphasis" aria-hidden="true"></i><span>Cobertura no confirmada</span></span>
                        <?php endif; ?>
                        <?php if ($showJourneyNotEvaluated): ?>
                            <span class="d-inline-flex align-items-center gap-1 ms-2" role="status"><i class="ti ti-info-circle" aria-hidden="true"></i><span>Hay resultados pendientes de evaluación.</span></span>
                        <?php endif; ?>
                        <?php if (!$successfulM01SqlRead): ?><span class="d-inline-flex align-items-center gap-1 ms-2"><i class="ti ti-info-circle" aria-hidden="true"></i><span>Una celda vacía no confirma una ausencia.</span></span><?php endif; ?>
                    </caption>
                    <thead>
                        <tr>
                            <th scope="col">Nombre completo</th>
                            <th scope="col">Horario efectivo</th>
                            <th scope="col" class="text-nowrap">Entrada</th>
                            <th scope="col" class="text-nowrap">Salida a comida</th>
                            <th scope="col" class="text-nowrap">Regreso</th>
                            <th scope="col" class="text-nowrap">Salida</th>
                            <th scope="col">Estado</th>
                            <th scope="col" class="text-center">Incidencias</th>
                            <th scope="col" class="text-center text-nowrap"><i class="ti ti-dots-vertical fs-6" aria-hidden="true"></i><span class="visually-hidden">Acciones</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($viewRows === []): ?>
                            <tr>
                                <td colspan="9" class="text-center text-muted py-4">
                                    <?php if ($state === 'success'): ?>No hay colaboradores atribuibles dentro de la información disponible para esta consulta.<?php else: ?>El padrón no está disponible y no se muestran personas sin una membresía autorizada verificable.<?php endif; ?>
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($viewRows as $viewRow): ?>
                                <tr data-worker-id="<?= (int) $viewRow['worker_id'] ?>">
                                    <th scope="row" class="text-wrap">
                                        <span class="fw-semibold"><?= $esc($viewRow['name']) ?></span>
                                    </th>
                                    <td class="text-wrap"><?= $esc($viewRow['schedule']) ?></td>
                                    <?php foreach ($viewRow['display_cells'] as $displayCell): ?>
                                        <?php $slot = $displayCell['slot']; $time = $slot['time_local']; $slotValue = $slot['value']; ?>
                                        <td>
                                            <?php if (($slotValue['ambiguous'] ?? false) === true): ?>
                                                <span class="text-warning-emphasis">Requiere revisión</span>
                                            <?php elseif ($time !== null): ?>
                                                <time class="fw-semibold" datetime="<?= $esc((string) ($time['utc'] ?? '')) ?>">
                                                    <?= $esc(substr((string) ($time['time'] ?? '—'), 0, 5)) ?>
                                                </time>
                                            <?php else: ?>—<?php endif; ?>
                                        </td>
                                    <?php endforeach; ?>
                                    <td>
                                        <span class="badge checador-attendance-status-badge rounded-pill fw-semibold d-inline-flex align-items-center gap-1 <?= $esc($viewRow['status'][1]) ?>"><i class="ti <?= $esc($viewRow['status'][2]) ?>" aria-hidden="true"></i><?= $esc($viewRow['status'][0]) ?></span>
                                        <?php if (is_string($viewRow['secondary_attendance_label'] ?? null)): ?><span class="d-block small text-muted mt-1"><?= $esc($viewRow['secondary_attendance_label']) ?></span><?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <?php if ($viewRow['incidence_count'] !== null): ?>
                                            <span class="badge rounded-pill <?= $viewRow['incidence_count'] > 0 ? 'text-bg-primary' : 'text-bg-secondary' ?>"><?= (int) $viewRow['incidence_count'] ?></span>
                                            <span class="visually-hidden"><?= $viewRow['incidence_count'] === 1 ? 'incidencia registrada' : 'incidencias registradas' ?></span>
                                        <?php else: ?><span class="text-muted">No disponible</span><?php endif; ?>
                                    </td>
                                    <td class="text-center align-middle text-nowrap">
                                        <div class="dropdown">
                                            <a class="pointer" role="button"
                                               data-bs-toggle="dropdown" data-checador-attendance-actions
                                               aria-expanded="false" aria-haspopup="true"
                                               aria-controls="daily-attendance-actions-<?= (int) $viewRow['worker_id'] ?>"
                                               aria-label="Acciones para <?= $esc($viewRow['name']) ?><?= $rosterFallbackDisplayed ? '. No disponibles: marcaciones y adscripción histórica sin confirmar' : '' ?>"
                                               title="<?= $rosterFallbackDisplayed ? 'Acciones no disponibles sin marcaciones y adscripción histórica confirmadas.' : 'Acciones del colaborador' ?>">
                                                <i class="ti ti-dots-vertical fs-6" aria-hidden="true"></i>
                                            </a>
                                            <div class="dropdown-menu dropdown-menu-end" id="daily-attendance-actions-<?= (int) $viewRow['worker_id'] ?>">
                                                <?php if ($rosterFallbackDisplayed): ?>
                                                    <a class="dropdown-item pointer disabled" aria-disabled="true" tabindex="-1"><i class="ti ti-eye me-1" aria-hidden="true"></i> Ver detalle</a>
                                                    <a class="dropdown-item pointer disabled" aria-disabled="true" tabindex="-1"><i class="ti ti-calendar-time me-1" aria-hidden="true"></i> Resultado</a>
                                                    <a class="dropdown-item pointer disabled" aria-disabled="true" tabindex="-1"><i class="ti ti-alert-circle me-1" aria-hidden="true"></i> Incidencias</a>
                                                <?php elseif ($syntheticDetailPreviewMode): ?>
                                                    <button type="button" class="dropdown-item pointer" data-bs-toggle="modal" data-bs-target="#<?= $esc($viewRow['modal_id']) ?>"><i class="ti ti-eye me-1" aria-hidden="true"></i> Ver detalle</button>
                                                <?php elseif ($syntheticDemoMode): ?>
                                                    <button type="button" class="dropdown-item pointer" data-bs-toggle="modal" data-bs-target="#<?= $esc($viewRow['modal_id']) ?>"><i class="ti ti-eye me-1" aria-hidden="true"></i> Ver detalle</button>
                                                <?php else: ?>
                                                    <button type="button" class="dropdown-item pointer" data-bs-toggle="modal" data-bs-target="#<?= $esc($viewRow['modal_id']) ?>"><i class="ti ti-eye me-1" aria-hidden="true"></i> Ver detalle</button>
                                                    <form method="post" action="<?= $journeyBaseUrl ?>" class="m-0"><input type="hidden" name="_csrf_token" value="<?= $esc(\App\Core\CsrfToken::token()) ?>"><input type="hidden" name="workplace_id" value="<?= (int) ($selectedWorkplaceId ?? 0) ?>"><input type="hidden" name="worker_id" value="<?= (int) $viewRow['worker_id'] ?>"><input type="hidden" name="start_date" value="<?= $esc($selectedDate) ?>"><input type="hidden" name="end_date" value="<?= $esc($selectedDate) ?>"><input type="hidden" name="detail_view" value="1"><button class="dropdown-item pointer" type="submit"><i class="ti ti-calendar-time me-1" aria-hidden="true"></i> Ver resultado</button></form>
                                                    <?php if ($viewRow['report_href'] !== null): ?><form method="post" action="<?= $reportBaseUrl ?>" class="m-0"><input type="hidden" name="_csrf_token" value="<?= $esc(\App\Core\CsrfToken::token()) ?>"><input type="hidden" name="workplace_id" value="<?= (int) ($selectedWorkplaceId ?? 0) ?>"><input type="hidden" name="worker_id" value="<?= (int) $viewRow['worker_id'] ?>"><input type="hidden" name="from_date" value="<?= $esc($selectedDate) ?>"><input type="hidden" name="to_date" value="<?= $esc($selectedDate) ?>"><input type="hidden" name="source_work_date" value="<?= $esc($selectedDate) ?>"><input type="hidden" name="source_worker_id" value="<?= (int) $viewRow['worker_id'] ?>"><button class="dropdown-item pointer" type="submit"><i class="ti ti-list-details me-1" aria-hidden="true"></i> Marcaciones</button></form><?php endif; ?>
                                                    <?php if (!$viewRow['incidence_access_denied']): ?>
                                                        <form method="post" action="<?= $incidenceBaseUrl ?>" class="m-0"><input type="hidden" name="_csrf_token" value="<?= $esc(\App\Core\CsrfToken::token()) ?>"><input type="hidden" name="workplace_id" value="<?= (int) ($selectedWorkplaceId ?? 0) ?>"><input type="hidden" name="worker_id" value="<?= (int) $viewRow['worker_id'] ?>"><input type="hidden" name="date" value="<?= $esc($selectedDate) ?>"><input type="hidden" name="detail_view" value="1"><button class="dropdown-item pointer" type="submit"><i class="ti <?= $viewRow['can_create_incidence'] ? 'ti-plus' : 'ti-alert-circle' ?> me-1" aria-hidden="true"></i><?= $viewRow['can_create_incidence'] ? 'Registrar incidencia' : 'Incidencias' ?></button></form>
                                                    <?php endif; ?>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                    </table>
        </div>
    </div>

    <?php foreach ($rosterFallbackDisplayed ? [] : $viewRows as $viewRow): ?>
        <div class="modal fade" id="<?= $esc($viewRow['modal_id']) ?>" tabindex="-1" aria-labelledby="<?= $esc($viewRow['modal_id']) ?>-title" aria-hidden="true">
            <div class="modal-dialog modal-dialog-scrollable modal-xl">
                <div class="modal-content">
                    <div class="modal-header modal-colored-header bg-primary text-white">
                        <div>
                            <h2 class="modal-title h5 text-white mb-0" id="<?= $esc($viewRow['modal_id']) ?>-title">Detalle de asistencia · <?= $esc($viewRow['name']) ?></h2>
                            <p class="small text-white-50 mb-0"><?= $syntheticDetailPreviewMode ? $esc($selectedDate) : $esc($selectedWorkplaceName ?? 'Centro autorizado') . ' · ' . $esc($selectedDate) ?></p>
                        </div>
                    </div>
                    <div class="modal-body">
                        <section class="mb-3" aria-labelledby="<?= $esc($viewRow['modal_id']) ?>-schedule-title">
                            <h3 class="h6 mb-1" id="<?= $esc($viewRow['modal_id']) ?>-schedule-title">Horario</h3>
                            <p class="mb-1"><?= $esc($viewRow['schedule']) ?></p>
                            <span class="badge rounded-pill fw-semibold d-inline-flex align-items-center gap-1 <?= $esc($viewRow['status'][1]) ?>"><i class="ti <?= $esc($viewRow['status'][2]) ?>" aria-hidden="true"></i><?= $esc($viewRow['status'][0]) ?></span>
                            <?php if (is_int($viewRow['worked_seconds'])): ?>
                                <p class="mb-0">Tiempo trabajado: <?= intdiv($viewRow['worked_seconds'], 3600) ?> h <?= str_pad((string) intdiv($viewRow['worked_seconds'] % 3600, 60), 2, '0', STR_PAD_LEFT) ?> min</p>
                            <?php endif; ?>
                        </section>

                        <?php if (!$viewRow['persisted_pairing_subset'] && $viewRow['evaluation_incomplete']): ?>
                            <p class="alert alert-warning py-2 mt-3" role="status">No se pudo confirmar el total de marcaciones.</p>
                        <?php endif; ?>
                        <section class="mb-3" aria-labelledby="<?= $esc($viewRow['modal_id']) ?>-punches-title">
                        <h3 class="h6 mb-2" id="<?= $esc($viewRow['modal_id']) ?>-punches-title">Detalle de marcaciones</h3>
                        <div class="mt-2">
                        <?php if ($viewRow['evidence'] === []): ?>
                            <p class="text-muted mb-0">No hay marcaciones atribuibles que mostrar en el detalle de esta consulta.</p>
                        <?php else: ?>
                            <div class="table-responsive overflow-x-auto overflow-y-hidden pb-2">
                                <table class="table table-sm table-striped table-bordered align-middle mb-0">
                                    <caption class="visually-hidden">Marcaciones, fecha y hora local, método, estado y referencia del trabajador</caption>
                                    <thead><tr><th class="text-nowrap" scope="col">Marcación</th><th class="text-nowrap" scope="col">Fecha y hora local</th><th class="text-nowrap" scope="col">Método</th><th scope="col">Estado</th><th scope="col">Referencia</th></tr></thead>
                                    <tbody>
                                        <?php foreach ($viewRow['evidence'] as $item): ?>
                                            <?php $event = $item['event']; $local = is_array($item['local']) ? $item['local'] : null; $reference = trim((string) ($event['event_uuid'] ?? $event['id_evento'] ?? $event['id'] ?? '')); ?>
                                            <tr>
                                                <th class="text-nowrap" scope="row"><?= $esc($item['label']) ?></th>
                                                <td class="text-nowrap"><?= $local !== null ? $esc((string) ($local['date'] ?? '') . ' ' . (string) ($local['time_seconds'] ?? $local['time'] ?? '')) : 'No disponible' ?></td>
                                                <td class="text-nowrap"><?= $esc(\App\Services\ChecadorPresentationFormatter::captureMethodLabel($event['metodo_captura'] ?? null)) ?></td>
                                                <td><?= $esc(\App\Services\ChecadorPresentationFormatter::processingStatusLabel($event['estado_procesamiento'] ?? $event['processing_status'] ?? null)) ?></td>
                                                <td class="text-break"><code><?= $esc($reference !== '' ? $reference : 'No disponible') ?></code></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                        </div>
                        </section>

                        <?php if (is_string($viewRow['lateness_summary'] ?? null)): ?>
                            <p class="mb-3"><?= $esc($viewRow['lateness_summary']) ?></p>
                        <?php endif; ?>
                        <?php if (($viewRow['active_lateness_awaiting_evaluation'] ?? false) === true): ?>
                            <p class="small text-body-secondary mb-3">La incidencia está activa; su evaluación administrativa todavía no confirma la aplicación.</p>
                        <?php endif; ?>

                        <section class="border rounded p-3" aria-labelledby="<?= $esc($viewRow['modal_id']) ?>-incidences-title">
                        <h3 class="h6 mb-2" id="<?= $esc($viewRow['modal_id']) ?>-incidences-title">Incidencias relacionadas<?php if (!$viewRow['incidence_error'] && $viewRow['incidences'] !== null): ?> (<?= count($viewRow['incidences']) ?>)<?php endif; ?></h3>
                        <?php if ($viewRow['incidence_error']): ?>
                            <?php if ($viewRow['incidence_access_denied']): ?>
                                <p class="text-muted" role="status">No cuentas con permiso para consultar incidencias en esta localidad.</p>
                            <?php else: ?>
                                <p class="alert alert-warning py-2" role="status">La consulta de incidencias no está disponible; no se confirma un resultado vacío.</p>
                            <?php endif; ?>
                        <?php elseif ($viewRow['incidences'] === null): ?>
                            <p class="text-muted">No hay una lectura de incidencias disponible para este colaborador.</p>
                        <?php elseif ($viewRow['incidences'] === []): ?>
                            <p class="text-muted mb-0">No se encontraron incidencias en esta consulta.</p>
                        <?php else: ?>
                            <div class="table-responsive overflow-x-auto overflow-y-hidden pb-2">
                                <table class="table table-sm table-striped table-bordered align-middle mb-0">
                                    <thead><tr><th class="text-nowrap" scope="col">Tipo</th><th class="text-nowrap" scope="col">Periodo</th><th scope="col">Motivo</th><th class="text-nowrap" scope="col">Estado</th><th class="text-nowrap" scope="col">Revisión</th></tr></thead>
                                    <tbody>
                                        <?php foreach ($viewRow['incidences'] as $incidence): ?>
                                            <tr>
                                                <th class="text-nowrap" scope="row"><?= $esc($incidenceCategoryLabel($incidence['category'] ?? null)) ?></th>
                                                <td class="text-nowrap"><?= $esc($incidence['date_range']['start_date'] ?? 'No disponible') ?> — <?= $esc($incidence['date_range']['end_date'] ?? 'No disponible') ?></td>
                                                <td><?= $esc(is_string($incidence['reason'] ?? null) && trim($incidence['reason']) !== '' ? $incidence['reason'] : 'No disponible') ?></td>
                                                <td class="text-nowrap"><?= $esc(\App\Services\ChecadorPresentationFormatter::incidenceStatusLabel($incidence['current_status'] ?? null)) ?></td>
                                                <td class="text-nowrap"><?= isset($incidence['current_revision']) ? (int) $incidence['current_revision'] : 'No disponible' ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                        </section>


                    </div>
                    <div class="modal-footer">
                        <div class="row g-0 ms-auto w-100 justify-content-end">
                            <div class="col-12 col-md-auto d-grid">
                                <button type="button" class="btn bg-danger-subtle text-danger" data-bs-dismiss="modal"><i class="ti ti-x me-1" aria-hidden="true"></i>Cerrar</button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
    <?php if ($observedOnlyEvents !== []): ?>
        <section class="mt-3" aria-labelledby="m01-observed-outside-roster-title">
            <h2 class="h6" id="m01-observed-outside-roster-title">Eventos observados fuera del padrón acreditado</h2>
            <p class="small text-muted">Estos eventos se muestran aparte. No agregan trabajadores al padrón ni determinan entradas, salidas, faltas u horas trabajadas.</p>
            <div class="table-responsive overflow-x-auto overflow-y-hidden">
                <table class="table table-sm table-striped table-bordered align-middle">
                    <caption class="visually-hidden">Eventos de marcación observados sin adscripción histórica acreditada</caption>
                    <thead><tr><th scope="col">Identidad</th><th scope="col">Adscripción</th><th scope="col">Hora local</th><th scope="col">Fecha y hora UTC</th><th scope="col">Recepción</th><th scope="col">Integridad</th><th scope="col">Referencia</th></tr></thead>
                    <tbody>
                        <?php foreach ($observedOnlyEvents as $observedOnly): if (!is_array($observedOnly) || !is_array($observedOnly['event'] ?? null)) continue; $observedEvent = $observedOnly['event']; $observedLocal = is_array($observedEvent['local_time'] ?? null) ? $observedEvent['local_time'] : null; ?>
                            <tr>
                                <td><?= $esc($observedOnly['worker_label'] ?? 'Identidad no disponible') ?></td>
                                <td><?= $esc($observedOnly['membership_label'] ?? 'Adscripción no confirmada') ?></td>
                                <td class="text-nowrap"><?= $observedLocal !== null ? $esc((string) ($observedLocal['date'] ?? '') . ' ' . (string) ($observedLocal['time'] ?? '')) : 'No disponible' ?></td>
                                <td class="text-nowrap"><?= $esc($observedEvent['ocurrido_at_utc'] ?? 'No disponible') ?></td>
                                <td class="text-nowrap"><?= $esc(\App\Services\ChecadorPresentationFormatter::processingStatusLabel($observedEvent['processing_status'] ?? null)) ?></td>
                                <td><?= !empty($observedEvent['integrity_seal_present']) ? 'Sello almacenado' : 'Sello no disponible' ?>; formato y verificación criptográfica no confirmados por Portal3</td>
                                <td><?= $referenceDisclosure((string) ($observedEvent['event_uuid'] ?? $observedEvent['id'] ?? 'No disponible')) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p class="small text-muted mb-0">El formato del sello no se valida en esta vista. La verificación criptográfica corresponde a API V2 y su resultado no se infiere de esta lectura.</p>
        </section>
    <?php endif; ?>
    </div>

<div class="modal fade" id="checador-filter-modal" tabindex="-1" aria-labelledby="checador-filter-modal-title" aria-hidden="true" data-checador-filter-modal>
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <form id="checador-filter-form" method="post" action="<?= $esc($baseUrl) ?>" data-checador-filter-form data-checador-ajax>
                <div class="modal-header modal-colored-header bg-primary text-white">
                    <h2 class="modal-title h5 text-white" id="checador-filter-modal-title"><i class="ti ti-search" aria-hidden="true"></i> Búsqueda avanzada</h2>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar búsqueda avanzada"></button>
                </div>
                <div class="modal-body">
                    <div class="alert alert-danger py-2 d-none" data-checador-search-error role="alert" aria-live="polite"></div>
                    <div id="checador-filter-controls" data-checador-filter-controls>
                    <div class="mb-3">
                        <label for="date" class="form-label">Fecha laboral</label>
                        <input id="date" name="date" type="date" class="form-control" value="<?= $esc($selectedDate) ?>" required>
                    </div>
                    <div id="checador-worker-select-wrapper" class="select2-modal-field is-select2-pending">
                        <label for="worker_id" class="form-label">Colaborador</label>
                        <select id="worker_id" name="worker_id" class="form-select"<?= !$workerSelectAvailable ? ' disabled' : '' ?>>
                            <option value=""<?= $selectedWorkerId === null ? ' selected' : '' ?>>Todos los colaboradores</option>
                            <?php foreach ($workerSelectOptions as $workerOption): ?>
                                <?php
                                if (!is_array($workerOption)) continue;
                                $optionWorkerId = filter_var($workerOption['worker_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                                $optionName = trim((string) ($workerOption['full_name'] ?? ''));
                                if ($optionWorkerId === false || $optionName === '' || preg_match('/^Trabajador\s+\d+$/u', $optionName) === 1) continue;
                                ?>
                                <option value="<?= (int) $optionWorkerId ?>"<?= $selectedWorkerId === (int) $optionWorkerId ? ' selected' : '' ?>><?= $esc($optionName) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <div class="row g-0 ms-auto w-100 justify-content-end">
                        <div class="col-12 col-md-auto d-grid me-0 me-md-2 mb-1 mb-md-0">
                            <button type="button" class="btn bg-danger-subtle text-danger" data-bs-dismiss="modal"><i class="ti ti-x me-1" aria-hidden="true"></i> Cancelar</button>
                        </div>
                        <div class="col-12 col-md-auto d-grid">
                            <button type="button" class="btn btn-primary" data-checador-search-action="search"><i class="ti ti-search me-1" aria-hidden="true"></i> Buscar</button>
                        </div>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>
</div>
