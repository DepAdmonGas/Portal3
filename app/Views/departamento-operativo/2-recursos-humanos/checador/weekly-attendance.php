<?php
declare(strict_types=1);

$escape = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$formatSeconds = static fn(int $seconds): string => intdiv($seconds, 3600) . ' h ' . str_pad((string) intdiv($seconds % 3600, 60), 2, '0', STR_PAD_LEFT) . ' min';
$weekdayNames = ['MONDAY' => 'Lun', 'TUESDAY' => 'Mar', 'WEDNESDAY' => 'Mié', 'THURSDAY' => 'Jue', 'FRIDAY' => 'Vie', 'SATURDAY' => 'Sáb', 'SUNDAY' => 'Dom'];
$timeValue = static function (array $daily, string $slotKey): array {
    $slot = is_array($daily['slots'][$slotKey] ?? null) ? $daily['slots'][$slotKey] : [];
    $local = is_array($slot['time_local'] ?? null) ? $slot['time_local'] : [];
    return ['time' => trim((string) ($local['time'] ?? '')), 'ambiguous' => ($slot['ambiguous'] ?? false) === true];
};
$scheduleTimes = static function (array $schedule): string {
    $segments = $schedule['horario_local']['segmentos'] ?? null;
    if (!is_array($segments)) return '';
    $times = [];
    foreach ($segments as $segment) {
        if (!is_array($segment) || strtoupper((string) ($segment['tipo_segmento'] ?? 'WORK')) !== 'WORK') continue;
        $start = (string) ($segment['hora_inicio_local'] ?? '');
        $end = (string) ($segment['hora_fin_local'] ?? '');
        if (preg_match('/\A(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?\z/', $start)
            && preg_match('/\A(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?\z/', $end)) {
            $times[] = substr($start, 0, 5) . '–' . substr($end, 0, 5);
        }
    }
    return implode(' · ', $times);
};
$longDate = static function (string $date): string {
    if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $date, $parts) !== 1
        || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) return $date;
    $months = [1 => 'ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
    return (int) $parts[3] . ' ' . $months[(int) $parts[2]] . ' ' . $parts[1];
};
$naturalDateRange = static function (string $start, string $end): string {
    $parse = static function (string $date): ?array {
        if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $date, $parts) !== 1
            || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) return null;
        return ['year' => (int) $parts[1], 'month' => (int) $parts[2], 'day' => (int) $parts[3]];
    };
    $from = $parse($start);
    $to = $parse($end);
    if ($from === null || $to === null || $end < $start) return '';
    $months = [1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
    if ($from['year'] === $to['year'] && $from['month'] === $to['month']) {
        return 'Del ' . $from['day'] . ' al ' . $to['day'] . ' de ' . $months[$to['month']] . '.';
    }
    $fromLabel = $from['day'] . ' de ' . $months[$from['month']];
    $toLabel = $to['day'] . ' de ' . $months[$to['month']];
    if ($from['year'] !== $to['year']) {
        $fromLabel .= ' de ' . $from['year'];
        $toLabel .= ' de ' . $to['year'];
    }
    return 'Del ' . $fromLabel . ' al ' . $toLabel . '.';
};
$periodNumber = (int) ($period['number'] ?? 0);
$periodYear = (int) ($period['year'] ?? 0);
$periodTitle = match ((string) ($period['type'] ?? '')) {
    'week' => $periodNumber > 0 && $periodYear > 0 ? 'Semana ' . $periodNumber . ' de ' . $periodYear : 'Periodo no disponible',
    'fortnight' => $periodNumber > 0 && $periodYear > 0 ? 'Quincena ' . $periodNumber . ' de ' . $periodYear : 'Periodo no disponible',
    default => (string) ($period['label'] ?? 'Periodo no disponible'),
};
$firstWeekDate = $weekDates[0]['date'] ?? '';
$lastWeekDate = $weekDates !== [] ? (string) end($weekDates)['date'] : '';
$todayLocal = (string) ($todayLocal ?? '');

$weeklyKpiTotal = count($weeklyRows);
$weeklyKpiDays = count($weekDates);
$weeklyKpiConfirmedTotal = 0;
$weeklyKpiPartialTotal = 0;
$weeklyKpiPendingTotal = 0;
$weeklyKpiWithIncidences = 0;
$weeklyKpiWithAlerts = 0;
$weeklyRowFlagsByIndex = [];
foreach ($weeklyRows as $wIdx => $wRow) {
    $rowHasConfirmedTotal = is_int($wRow['total_seconds'] ?? null);
    $rowHasPartialTotal = !$rowHasConfirmedTotal && is_int($wRow['projection']['partial_seconds'] ?? null);
    if ($rowHasConfirmedTotal) {
        $weeklyKpiConfirmedTotal++;
    } elseif ($rowHasPartialTotal) {
        $weeklyKpiPartialTotal++;
    } else {
        $weeklyKpiPendingTotal++;
    }
    $rowHasAnyMarks = false;
    $rowHasIncidence = false;
    $rowHasAlert = false;
    foreach ($weekDates as $wDay) {
        $wDate = (string) $wDay['date'];
        $wDaily = $wRow['days'][$wDate] ?? null;
        if (!is_array($wDaily)) {
            continue;
        }
        foreach (['ENTRY:1', 'EXIT:1', 'ENTRY:2', 'EXIT:2'] as $wSlotKey) {
            $wSlotVal = $timeValue($wDaily, $wSlotKey);
            if ($wSlotVal['time'] !== '' || $wSlotVal['ambiguous']) {
                $rowHasAnyMarks = true;
                break;
            }
        }
        $wAuthLateness = ($wDaily['authorized_lateness'] ?? null) === true;
        if ($wAuthLateness || (int) ($wDaily['incidence_count'] ?? 0) > 0) {
            $rowHasIncidence = true;
        }
        $wAutoLateness = strtoupper((string) ($wDaily['automatic_lateness']['status'] ?? ''));
        $wAutoProv = strtoupper((string) ($wDaily['automatic_lateness']['provisional_indicator'] ?? ''));
        $wEvalStatus = strtoupper((string) ($wDaily['administrative_evaluation']['status'] ?? ''));
        if ((!$wAuthLateness && ($wAutoLateness === 'RETARDO' || $wAutoProv === 'POSIBLE_RETARDO'))
            || $wEvalStatus === 'FALTA') {
            $rowHasAlert = true;
        }
    }
    if ($rowHasIncidence) {
        $weeklyKpiWithIncidences++;
    }
    if ($rowHasAlert) {
        $weeklyKpiWithAlerts++;
    }
    $wFlags = [];
    if ($rowHasConfirmedTotal) {
        $wFlags[] = 'confirmed';
    } else {
        $wFlags[] = 'partial_pending';
    }
    if ($rowHasAlert) {
        $wFlags[] = 'alerts';
    }
    if ($rowHasIncidence) {
        $wFlags[] = 'incidences';
    }
    $wFlags[] = $rowHasAnyMarks ? 'has_marks' : 'no_marks';
    $weeklyRowFlagsByIndex[$wIdx] = implode(' ', $wFlags);
}
$weeklyKpiAttentionRows = count(array_filter(
    $weeklyRowFlagsByIndex,
    static fn(string $flags): bool => str_contains($flags, 'alerts') || str_contains($flags, 'incidences')
));
?>
<div id="weekly-attendance-container" class="mt-2 mb-5" x-data="as01WeeklyAttendance()"
     data-period-year="<?= (int) ($periodYear ?? 0) ?>"
     data-period-number="<?= (int) ($periodNumber ?? 0) ?>"
     data-period-type="<?= $escape($periodType ?? '') ?>"
     data-period-start="<?= $escape($periodStart ?? '') ?>"
     data-period-end="<?= $escape($periodEnd ?? '') ?>"
     data-today-local="<?= $escape($todayLocal) ?>"
     data-workplace-id="<?= (int) ($selectedWorkplaceId ?? 0) ?>"
     data-period-configuration-status="<?= $escape($periodConfigurationStatus ?? 'unavailable') ?>"
     data-period-configuration-source="<?= $escape($periodConfigurationSource ?? 'none') ?>"
     data-worker-search=""
     data-data-url="<?= $escape($weeklyDataUrl ?? '') ?>"
     data-detail-url="<?= $escape($weeklyDetailUrl ?? '') ?>">
    <section class="card mb-3" aria-label="Filtros de asistencia por periodo">
        <div class="card-body py-2 px-3">
            <div class="d-flex flex-wrap align-items-center gap-2">
                <div class="me-auto d-flex flex-wrap align-items-center gap-2" aria-label="Navegación de periodos">
                    <button class="btn btn-outline-primary btn-sm fw-semibold" type="button" aria-label="Periodo anterior" title="Periodo anterior" x-on:click="navigatePeriod('previous')" x-bind:disabled="loading"><i class="ti ti-chevron-left me-1" aria-hidden="true"></i>Anterior</button>
                    <button class="btn bg-body-tertiary border text-body btn-sm fw-semibold" type="button" aria-label="Periodo actual" title="Periodo actual" x-on:click="navigatePeriod('current')" x-bind:disabled="loading">Periodo actual</button>
                    <button class="btn btn-outline-primary btn-sm fw-semibold" type="button" aria-label="Periodo siguiente" title="Periodo siguiente" x-on:click="navigatePeriod('next')" x-bind:disabled="loading">Siguiente<i class="ti ti-chevron-right ms-1" aria-hidden="true"></i></button>
                </div>
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <label for="weekly-status-filter" class="small fw-semibold text-body-secondary mb-0">Estado:</label>
                    <select class="form-select form-select-sm w-auto" id="weekly-status-filter" aria-label="Filtrar colaboradores por estado" x-model="statusFilter" x-on:change="filterWorker()">
                        <option value="">Todos los estados</option>
                        <option value="confirmed">Total confirmado</option>
                        <option value="partial_pending">Parcial o pendiente</option>
                        <option value="alerts">Con retardos o alertas</option>
                        <option value="incidences">Con incidencias</option>
                        <option value="no_marks">Sin marcaciones</option>
                    </select>
                </div>
                <div class="input-group input-group-sm w-auto flex-grow-0 ms-auto">
                    <span class="input-group-text"><i class="ti ti-search" aria-hidden="true"></i></span>
                    <input class="form-control" type="search" id="weekly-worker-search" placeholder="Colaborador o número" aria-label="Buscar por nombre o número de empleado" x-model="workerSearch" x-on:input.debounce.200ms="filterWorker()">
                </div>
                <a href="/departamento-operativo/recursos-humanos/checador" class="btn btn-sm bg-body-tertiary border text-body fw-semibold">
                    <i class="ti ti-arrow-left me-1" aria-hidden="true"></i>Volver a Checador
                </a>
            </div>
        </div>
    </section>

    <div class="alert alert-warning py-2 px-3" role="status" x-show="error" x-cloak>
        <div class="d-flex align-items-center gap-2">
            <i class="ti ti-alert-triangle fs-5 flex-shrink-0" aria-hidden="true"></i>
            <span x-text="error"></span>
        </div>
    </div>
    <div class="alert alert-info py-2 px-3" role="status" x-show="loading" x-cloak>
        <div class="d-flex align-items-center gap-2">
            <span class="spinner-border spinner-border-sm flex-shrink-0" aria-hidden="true"></span>
            <span>Consultando el periodo autorizado…</span>
        </div>
    </div>
    <div data-period-state-message><?php if ($stateMessage !== ''): ?><div class="alert alert-warning py-2 px-3" role="status"><div class="d-flex align-items-center gap-2"><i class="ti ti-alert-triangle fs-5 flex-shrink-0" aria-hidden="true"></i><span><?= $escape($stateMessage) ?></span></div></div><?php endif; ?></div>

    <div data-weekly-summary>
        <?php if ($weekDates !== [] && $weeklyKpiTotal > 0): ?>
            <section class="row row-cols-1 row-cols-sm-2 row-cols-xl-4 g-3 mb-3" aria-label="Resumen del periodo consultado">
                <div class="col">
                    <div class="card h-100 mb-0 overflow-hidden">
                        <div class="card-body py-2 px-3 d-flex align-items-center justify-content-between gap-2">
                            <div class="flex-grow-1 min-w-0">
                                <div class="small text-body-secondary text-truncate">Colaboradores en periodo</div>
                                <div class="fs-6 fw-bolder text-body lh-sm mt-1"><?= $weeklyKpiTotal ?></div>
                                <div class="small text-body-secondary text-truncate mt-1"><?= $weeklyKpiDays ?> días en consulta</div>
                            </div>
                            <span class="rounded-2 bg-primary-subtle text-primary p-2 d-inline-flex align-items-center justify-content-center flex-shrink-0">
                                <i class="ti ti-users fs-6" aria-hidden="true"></i>
                            </span>
                        </div>
                    </div>
                </div>
                <div class="col">
                    <div class="card h-100 mb-0 overflow-hidden">
                        <div class="card-body py-2 px-3 d-flex align-items-center justify-content-between gap-2">
                            <div class="flex-grow-1 min-w-0">
                                <div class="small text-body-secondary text-truncate">Total confirmado</div>
                                <div class="fs-6 fw-bolder text-body lh-sm mt-1"><?= $weeklyKpiConfirmedTotal ?></div>
                                <div class="small text-body-secondary text-truncate mt-1">Con periodo completo</div>
                            </div>
                            <span class="rounded-2 bg-success-subtle text-success p-2 d-inline-flex align-items-center justify-content-center flex-shrink-0">
                                <i class="ti ti-circle-check fs-6" aria-hidden="true"></i>
                            </span>
                        </div>
                    </div>
                </div>
                <div class="col">
                    <div class="card h-100 mb-0 overflow-hidden">
                        <div class="card-body py-2 px-3 d-flex align-items-center justify-content-between gap-2">
                            <div class="flex-grow-1 min-w-0">
                                <div class="small text-body-secondary text-truncate">Parcial o pendiente</div>
                                <div class="fs-6 fw-bolder text-body lh-sm mt-1"><?= $weeklyKpiPartialTotal + $weeklyKpiPendingTotal ?></div>
                                <div class="small text-body-secondary text-truncate mt-1"><?= $weeklyKpiPartialTotal ?> parciales · <?= $weeklyKpiPendingTotal ?> pendientes</div>
                            </div>
                            <span class="rounded-2 bg-info-subtle text-info p-2 d-inline-flex align-items-center justify-content-center flex-shrink-0">
                                <i class="ti ti-clock-hour-4 fs-6" aria-hidden="true"></i>
                            </span>
                        </div>
                    </div>
                </div>
                <div class="col">
                    <div class="card h-100 mb-0 overflow-hidden">
                        <div class="card-body py-2 px-3 d-flex align-items-center justify-content-between gap-2">
                            <div class="flex-grow-1 min-w-0">
                                <div class="small text-body-secondary text-truncate">Incidencias y alertas</div>
                                <div class="fs-6 fw-bolder text-body lh-sm mt-1"><?= $weeklyKpiAttentionRows ?></div>
                                <div class="small text-body-secondary text-truncate mt-1"><?= $weeklyKpiWithIncidences ?> con incidencia · <?= $weeklyKpiWithAlerts ?> con retardo</div>
                            </div>
                            <span class="rounded-2 bg-warning-subtle text-warning p-2 d-inline-flex align-items-center justify-content-center flex-shrink-0">
                                <i class="ti ti-alert-triangle fs-6" aria-hidden="true"></i>
                            </span>
                        </div>
                    </div>
                </div>
            </section>
        <?php endif; ?>
    </div>

    <div class="card" data-weekly-results>
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2" aria-label="Contexto de consulta">
            <div>
                <h4 class="card-title mb-0" data-period-label><?= ($firstWeekDate !== '' && $lastWeekDate !== '') ? $escape($periodTitle) : 'Periodo' ?></h4>
                <small class="text-body-secondary" data-period-context><?= ($firstWeekDate !== '' && $lastWeekDate !== '') ? $escape($naturalDateRange((string) ($period['start_date'] ?? $firstWeekDate), (string) ($period['end_date'] ?? $lastWeekDate))) : 'Selecciona un periodo' ?></small>
            </div>
            <span class="small text-body-secondary d-none d-lg-inline"><i class="ti ti-hand-click me-1" aria-hidden="true"></i>Haz clic en cualquier día para ver el detalle</span>
        </div>
        <div class="px-3 py-2 bg-body-tertiary border-bottom">
            <div class="d-flex flex-wrap align-items-center gap-2 small" aria-label="Estados de asistencia">
                <span class="badge checador-attendance-status-badge rounded-pill fw-semibold d-inline-flex align-items-center gap-1 bg-success-subtle border border-success-subtle text-body-emphasis"><i class="ti ti-circle-check" aria-hidden="true"></i>Confirmado</span>
                <span class="badge checador-attendance-status-badge rounded-pill fw-semibold d-inline-flex align-items-center gap-1 bg-info-subtle border border-info-subtle text-body-emphasis"><i class="ti ti-info-circle" aria-hidden="true"></i>Provisional</span>
                <span class="badge checador-attendance-status-badge rounded-pill fw-semibold d-inline-flex align-items-center gap-1 bg-primary-subtle border border-primary-subtle text-body-emphasis"><i class="ti ti-calendar-off" aria-hidden="true"></i>Descanso</span>
                <span class="badge checador-attendance-status-badge rounded-pill fw-semibold d-inline-flex align-items-center gap-1 bg-warning-subtle border border-warning-subtle text-body-emphasis"><i class="ti ti-alert-triangle" aria-hidden="true"></i>Incidencia</span>
                <span class="badge checador-attendance-status-badge rounded-pill fw-semibold d-inline-flex align-items-center gap-1 bg-body-secondary border text-body-emphasis"><i class="ti ti-minus" aria-hidden="true"></i>Sin marcación</span>
            </div>
        </div>
        <div class="card-body">
            <?php if ($weekDates !== []): ?>
                <div class="datatables">
                <div class="table-responsive overflow-x-auto overflow-y-hidden pb-2" data-weekly-table-scroll>
                    <table class="table table-sm table-striped table-bordered table-hover align-middle mb-0 w-100 portal-table" id="checador-weekly-attendance-table" data-weekly-attendance-table data-portal-table-selection="false" x-ignore>
                            <caption class="visually-hidden">Resumen del periodo de asistencia por colaborador. Activa una celda diaria para consultar su detalle.</caption>
                        <thead><tr>
                            <th scope="col" class="text-nowrap bg-body top-0 position-sticky start-0 z-3 border-end small fw-semibold">Colaborador</th>
                            <?php foreach ($weekDates as $day): $dayDate = (string) $day['date']; ?>
                                <th scope="col" data-period-date="<?= $escape($dayDate) ?>" class="text-center text-nowrap bg-body position-sticky top-0 z-1 small fw-semibold" data-weekly-date="<?= $escape($dayDate) ?>">
                                    <?= $escape($weekdayNames[strtoupper((string) ($day['weekday'] ?? ''))] ?? $day['label']) ?><div class="small text-body-secondary fw-normal"><?= $escape($longDate((string) $day['date'])) ?></div>
                                </th>
                            <?php endforeach; ?>
                            <th scope="col" class="text-nowrap bg-body top-0 position-sticky end-0 z-3 border-start small fw-semibold">Total del periodo</th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($weeklyRows as $wIdx => $row): ?>
                            <tr>
                                <th scope="row" class="bg-body position-sticky start-0 z-2 border-end small" data-weekly-row-flags="<?= $escape($weeklyRowFlagsByIndex[$wIdx] ?? '') ?>">
                                    <span class="fw-semibold text-body d-block lh-sm"><?= $escape($row['name']) ?></span>
                                    <?php if (trim((string) ($row['employee_number'] ?? '')) !== ''): ?><span class="small text-body-secondary"><?= $escape($row['employee_number']) ?></span><?php endif; ?>
                                </th>
                                <?php foreach ($weekDates as $day):
                                    $date = (string) $day['date'];
                                    $daily = $row['days'][$date] ?? null;
                                    $projected = $row['projection']['days'][$date] ?? [];
                                    $schedule = is_array($daily['schedule'] ?? null) ? $daily['schedule'] : [];
                                    $scheduleClock = $scheduleTimes($schedule);
                                    $status = (string) ($daily['status'] ?? 'journey_unavailable');
                                    $slotValues = [
                                        'ENTRY:1' => ['time' => '', 'ambiguous' => false], 'EXIT:1' => ['time' => '', 'ambiguous' => false],
                                        'ENTRY:2' => ['time' => '', 'ambiguous' => false], 'EXIT:2' => ['time' => '', 'ambiguous' => false],
                                    ];
                                    if (is_array($daily)) $slotValues = array_replace($slotValues, [
                                        'ENTRY:1' => $timeValue($daily, 'ENTRY:1'), 'EXIT:1' => $timeValue($daily, 'EXIT:1'),
                                        'ENTRY:2' => $timeValue($daily, 'ENTRY:2'), 'EXIT:2' => $timeValue($daily, 'EXIT:2'),
                                    ]);
                                    $hasTimedMark = array_filter($slotValues, static fn(array $slot): bool => $slot['time'] !== '') !== [];
                                    $hasMarks = $hasTimedMark || array_filter($slotValues, static fn(array $slot): bool => $slot['ambiguous']) !== [];
                                    $workSegments = array_values(array_filter(
                                        is_array($schedule['horario_local']['segmentos'] ?? null) ? $schedule['horario_local']['segmentos'] : [],
                                        static fn(mixed $segment): bool => is_array($segment) && strtoupper((string) ($segment['tipo_segmento'] ?? 'WORK')) === 'WORK'
                                    ));
                                    $markParts = [];
                                    foreach (['ENTRY:1', 'EXIT:1', 'ENTRY:2', 'EXIT:2'] as $slotKey) {
                                        $slot = $slotValues[$slotKey];
                                        if ($slot['time'] === '' && !$slot['ambiguous']) continue;
                                        $slotLabel = match ($slotKey) {
                                            'ENTRY:1' => 'E',
                                            'EXIT:1' => count($workSegments) === 1 ? 'S' : 'C',
                                            'ENTRY:2' => 'R',
                                            default => 'S',
                                        };
                                        $markParts[] = $slotLabel . ' ' . ($slot['ambiguous'] ? 'Revisar' : $slot['time']);
                                    }
                                    $markSummary = implode(' · ', $markParts);
                                    $authorizedLateness = ($daily['authorized_lateness'] ?? null) === true;
                                    $isRest = ($schedule['estado_jornada'] ?? '') === 'DAY_OFF' || ($projected['status'] ?? '') === 'rest';
                                    $secondsConfirmed = is_int($projected['seconds'] ?? null);
                                    $hasIncident = $authorizedLateness || (int) ($daily['incidence_count'] ?? 0) > 0;
                                    $isFuture = $todayLocal !== '' && $date > $todayLocal;
                                    $scheduleStatus = strtoupper((string) ($schedule['estado_jornada'] ?? ''));
                                    $isUnscheduled = in_array($scheduleStatus, ['UNSCHEDULED', 'UNSCHEDULED_DAY'], true)
                                        || ($schedule === [] && ($daily['schedule_error'] ?? '') === 'unassigned');
                                    $hasKnownSchedule = $schedule !== [] && !$isUnscheduled;
                                    $scheduleUnavailable = $schedule === [] && !$isUnscheduled;
                                    $showFutureScheduleOnly = $isFuture && !$hasMarks && $hasKnownSchedule && !$isRest
                                        && !$authorizedLateness && !$hasIncident;
                                    $missingSlotLabel = '';
                                    if ($status === 'incomplete' && $hasTimedMark) {
                                        $hasEntry = $slotValues['ENTRY:1']['time'] !== '';
                                        $hasExit = $slotValues['EXIT:1']['time'] !== '';
                                        if ($hasEntry && !$hasExit) $missingSlotLabel = 'Salida no confirmada';
                                        elseif ($hasExit && !$hasEntry) $missingSlotLabel = 'Entrada no confirmada';
                                    }
                                    $dayState = \App\Services\ChecadorAttendanceResultPresentation::classify([
                                        'status' => $status,
                                        'automatic_lateness' => $daily['automatic_lateness'] ?? null,
                                        'authorized_lateness' => $authorizedLateness,
                                        'confirmed_seconds' => $projected['seconds'] ?? null,
                                        'has_marks' => $hasMarks,
                                        'is_rest' => $isRest,
                                        'is_future' => $isFuture,
                                        'is_unscheduled' => $isUnscheduled,
                                        'schedule_unavailable' => $scheduleUnavailable,
                                        'has_incident' => $hasIncident,
                                        'has_daily' => $daily !== null,
                                        'show_future_schedule_only' => $showFutureScheduleOnly,
                                        'missing_slot_label' => $missingSlotLabel,
                                    ]);
                                    $scheduleText = $scheduleStatus === 'DAY_OFF' || ($isFuture && ($isUnscheduled || $scheduleUnavailable)) ? ''
                                        : ($scheduleClock !== '' ? $scheduleClock
                                            : (in_array($scheduleStatus, ['UNSCHEDULED', 'UNSCHEDULED_DAY'], true)
                                                || ($schedule === [] && ($daily['schedule_error'] ?? '') === 'unassigned') ? 'Sin programación'
                                                : (trim((string) ($schedule['nombre'] ?? '')) !== '' ? (string) $schedule['nombre'] : '')));
                                ?>
                                <td data-period-date="<?= $escape($date) ?>" class="text-center pointer focus-ring" tabindex="0" role="button" aria-label="Abrir detalle de <?= $escape($row['name']) ?>, <?= $escape($longDate($date)) ?>" title="Consultar detalle" data-weekly-detail data-worker-id="<?= (int) $row['worker_id'] ?>" data-date="<?= $escape($date) ?>" data-order="<?= $escape($date) ?>">
                                        <?php if ($scheduleText !== ''): ?><div class="small text-body-secondary text-nowrap mb-1" title="<?= $escape($scheduleText) ?>"><?= $escape($scheduleText) ?></div><?php endif; ?>
                                        <?php if ($markSummary !== ''): ?><div class="small fw-semibold text-nowrap mb-1"><?= $escape($markSummary) ?></div><?php endif; ?>
                                        <?php if (is_array($dayState)): ?><span class="badge checador-attendance-status-badge rounded-pill fw-semibold d-inline-flex align-items-center gap-1 <?= $escape($dayState['class']) ?>"><i class="ti <?= $escape($dayState['icon']) ?>" aria-hidden="true"></i><?= $escape($dayState['label']) ?></span><?php endif; ?>
                                        <?php if (($daily['active_lateness_awaiting_evaluation'] ?? false) === true): ?><div class="small text-body-secondary mt-1">Incidencia activa · evaluación pendiente de aplicación</div><?php endif; ?>
                                        <?php if ($secondsConfirmed): ?><div class="small fw-semibold text-nowrap mt-1" aria-label="Horas trabajadas confirmadas: <?= $escape($formatSeconds($projected['seconds'])) ?>"><?= $escape($formatSeconds($projected['seconds'])) ?></div><?php endif; ?>
                                    </td>
                                <?php endforeach; ?>
                                <td class="position-sticky end-0 bg-body z-2 border-start text-center">
                                    <?php if (is_int($row['total_seconds'] ?? null)): ?>
                                        <span class="badge checador-attendance-status-badge rounded-pill fw-semibold d-inline-flex align-items-center gap-1 bg-success-subtle border border-success-subtle text-body-emphasis"><i class="ti ti-circle-check" aria-hidden="true"></i>Confirmado</span><div class="fw-semibold small mt-1 text-nowrap"><?= $escape($formatSeconds($row['total_seconds'])) ?></div>
                                    <?php else: ?>
                                        <?php if (is_int($row['projection']['partial_seconds'] ?? null)): ?><span class="badge checador-attendance-status-badge rounded-pill fw-semibold d-inline-flex align-items-center gap-1 bg-info-subtle border border-info-subtle text-body-emphasis"><i class="ti ti-info-circle" aria-hidden="true"></i>Parcial</span><div class="fw-semibold small mt-1 text-nowrap"><?= $escape($formatSeconds($row['projection']['partial_seconds'])) ?></div><?php else: ?><span class="badge checador-attendance-status-badge rounded-pill fw-semibold d-inline-flex align-items-center gap-1 bg-body-secondary border text-body-emphasis"><i class="ti ti-clock" aria-hidden="true"></i>Pendiente</span><?php endif; ?>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                </div>
                <p class="small text-body-secondary mt-2 mb-0"><i class="ti ti-info-circle me-1" aria-hidden="true"></i>El total suma únicamente resultados diarios confirmados del periodo.</p>
            <?php else: ?>
                <div class="border rounded-3 p-4 text-center bg-body-tertiary" role="status">
                    <i class="ti ti-calendar-off fs-1 text-body-secondary d-block mb-2" aria-hidden="true"></i>
                    <p class="fw-semibold mb-1">Sin periodo consultado</p>
                    <p class="small text-body-secondary mb-0">Selecciona un periodo y una estación autorizada para consultar.</p>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="modal fade" id="as01-weekly-detail-modal" tabindex="-1" aria-labelledby="as01-weekly-detail-title" aria-hidden="true" data-weekly-detail-modal>
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg"><div class="modal-content">
            <div class="modal-header bg-primary">
                <div>
                    <h5 class="modal-title text-white mb-0" id="as01-weekly-detail-title"><i class="ti ti-eye me-2" aria-hidden="true"></i><span x-text="detail ? detail.worker_name : 'Detalle de asistencia'"></span></h5>
                    <p class="small text-white opacity-75 mb-0" x-show="detail" x-text="detail ? 'Detalle de jornada · ' + detail.dateLabel : ''"></p>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar detalle"></button>
            </div>
            <div class="modal-body">
                <div class="alert alert-warning py-2 px-3" role="status" x-show="detailError" x-cloak>
                    <div class="d-flex align-items-center gap-2">
                        <i class="ti ti-alert-triangle fs-5 flex-shrink-0" aria-hidden="true"></i>
                        <span x-text="detailError"></span>
                    </div>
                </div>
                <div class="text-body-secondary py-3" role="status" x-show="detailLoading" x-cloak>
                    <div class="d-flex align-items-center gap-2">
                        <span class="spinner-border spinner-border-sm text-primary" aria-hidden="true"></span>
                        <span>Cargando detalle del día…</span>
                    </div>
                </div>
                <template x-if="detail">
                    <div>
                        <section class="bg-body-tertiary border rounded-3 p-3 mb-3" aria-labelledby="as01-detail-schedule-heading" x-show="detail && detail.scheduleLabel">
                            <h3 class="small text-body-secondary text-uppercase fw-semibold mb-1" id="as01-detail-schedule-heading">Horario programado</h3>
                            <p class="mb-1 fw-semibold text-body" x-text="detail.scheduleLabel"></p>
                            <div class="small text-body-secondary" x-text="detail.scheduleError"></div>
                        </section>
                        <section class="border rounded-3 p-3 mb-3" aria-labelledby="as01-detail-result-heading">
                            <h3 class="small text-body-secondary text-uppercase fw-semibold mb-2" id="as01-detail-result-heading">Resultado de asistencia</h3>
                            <template x-if="detail.statusLabel !== 'Retardo autorizado' || detail.authorizedLateness"><p class="mb-2"><span class="badge checador-attendance-status-badge rounded-pill fw-semibold d-inline-flex align-items-center gap-1" x-bind:class="detail.statusClass"><i class="ti" x-bind:class="detail.statusIcon" aria-hidden="true"></i><span x-text="detail.statusLabel"></span></span></p></template>
                            <p class="small text-body-secondary mb-2" x-show="detail.activeLatenessAwaitingEvaluation" x-cloak>La incidencia está activa; su evaluación administrativa todavía no confirma la aplicación.</p>
                            <p class="small text-body-secondary mb-2" x-show="detail.confirmedRest">Descanso programado para este día.</p>
                            <div class="row g-3 border-top pt-2 mt-2">
                                <div class="col-12 col-md-6">
                                    <h4 class="h6 mb-1 text-body-secondary small">Horas trabajadas</h4>
                                    <p class="fw-semibold text-body mb-0" x-text="detail.workedHours"></p>
                                </div>
                                <div class="col-12 col-md-6" x-show="detail.journeyStatus">
                                    <h4 class="h6 mb-1 text-body-secondary small">Estado de la jornada</h4>
                                    <p class="fw-semibold text-body mb-0"><i class="ti ti-circle-check text-success me-1" aria-hidden="true" x-show="detail.journeyStatus === 'Confirmada'"></i><span x-text="detail.journeyStatus"></span></p>
                                </div>
                            </div>
                        </section>
                        <section class="border rounded-3 p-3 mb-3" aria-labelledby="as01-detail-times-heading" x-show="detail && detail.timesList.length > 0">
                            <h3 class="h6 fw-semibold mb-2" id="as01-detail-times-heading">Marcaciones reales</h3>
                            <div class="table-responsive overflow-x-auto overflow-y-hidden"><table class="table table-sm table-striped table-bordered table-hover align-middle mb-0" data-portal-table-selection="false"><thead><tr><th class="small fw-semibold">Marcación</th><th class="small fw-semibold">Hora local</th></tr></thead><tbody><template x-for="time in detail.timesList" :key="time.label"><tr><th scope="row" class="small fw-semibold" x-text="time.label"></th><td class="small fw-semibold text-nowrap" x-text="time.time"></td></tr></template></tbody></table></div>
                        </section>
                        <section class="border rounded-3 p-3" aria-labelledby="as01-detail-incidences-heading" x-show="detail && (detail.incidences.length > 0 || detail.m01Incidences.length > 0 || detail.incidenceReasonStatus === 'ready' || detail.incidenceReasonStatus === 'unavailable')">
                            <h3 class="h6 fw-semibold mb-2" id="as01-detail-incidences-heading">Incidencias administrativas</h3>
                            <template x-if="detail.incidences.length === 0 && detail.m01Incidences.length === 0 && detail.incidenceReasonStatus === 'ready'"><p class="small text-body-secondary mb-0">Sin incidencias</p></template>
                            <template x-if="detail.incidenceReasonStatus === 'not_authorized'"><p class="small text-body-secondary mb-0">El motivo administrativo no está disponible para este perfil.</p></template>
                            <template x-if="detail.incidenceReasonStatus === 'unavailable'"><p class="alert alert-warning py-2 mb-0" role="status">No se pudo confirmar la lectura de motivos administrativos.</p></template>
                            <div class="list-group list-group-flush" x-show="detail.incidences.length > 0"><template x-for="(incidence, index) in detail.incidences" :key="index"><div class="list-group-item px-0 bg-transparent"><div class="d-flex flex-wrap gap-2 align-items-center"><span class="fw-semibold" x-text="incidence.categoryLabel"></span><span class="badge rounded-pill" x-bind:class="incidence.statusClass" x-text="incidence.statusLabel"></span><span class="small text-body-secondary" x-show="incidence.revisionLabel" x-text="incidence.revisionLabel"></span><form method="post" action="/departamento-operativo/recursos-humanos/checador/incidencias" class="m-0 ms-auto" x-show="incidence.href"><input type="hidden" name="_csrf_token" value="<?= htmlspecialchars(\App\Core\CsrfToken::token(), ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="workplace_id" x-bind:value="detail.workplace_id"><input type="hidden" name="worker_id" x-bind:value="detail.worker_id"><input type="hidden" name="date" x-bind:value="detail.date"><input type="hidden" name="detail_view" value="1"><button class="btn btn-sm btn-outline-primary fw-semibold py-0 px-2" type="submit">Ver incidencia</button></form></div><p class="mb-0 mt-1 small"><strong>Motivo original:</strong> <span x-text="incidence.originalReason || 'No disponible'"></span></p><template x-if="incidence.authorizationReason"><p class="mb-0 mt-1 small"><strong>Motivo de autorización:</strong> <span x-text="incidence.authorizationReason"></span></p></template></div></template></div>
                            <template x-if="detail.m01Incidences.length > 0"><p class="small text-body-secondary mt-2 mb-0" x-text="detail.m01Incidences.join(' · ')"></p></template>
                        </section>
                    </div>
                </template>
            </div>
            <div class="modal-footer justify-content-end"><button type="button" class="btn bg-body-tertiary border text-body fw-semibold" data-bs-dismiss="modal"><i class="ti ti-x me-1" aria-hidden="true"></i>Cerrar</button></div>
        </div></div>
    </div>
</div>
