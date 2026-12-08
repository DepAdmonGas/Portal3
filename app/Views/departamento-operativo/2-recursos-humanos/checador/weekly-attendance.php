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
$firstWeekDate = $weekDates[0]['date'] ?? '';
$lastWeekDate = $weekDates[6]['date'] ?? '';
$todayUtc = gmdate('Y-m-d');
?>
<div id="weekly-attendance-container" class="mt-3 mb-5" x-data="as01WeeklyAttendance()"
     data-week-start="<?= $escape($weekStart) ?>"
     data-workplace-id="<?= (int) ($selectedWorkplaceId ?? 0) ?>"
     data-data-url="<?= $escape($weeklyDataUrl ?? '') ?>"
     data-detail-url="<?= $escape($weeklyDetailUrl ?? '') ?>">
    <section class="card shadow-sm mb-3" aria-label="Filtros de asistencia semanal">
        <div class="card-body py-2">
            <div class="d-flex flex-wrap align-items-center gap-2">
                <div class="me-auto small text-body-secondary" aria-label="Contexto de consulta">
                    <?php if ($firstWeekDate !== '' && $lastWeekDate !== ''): ?>
                        <span class="fw-semibold text-body">Semana:</span> <span data-weekly-context><?= $escape($longDate($firstWeekDate)) ?> — <?= $escape($longDate($lastWeekDate)) ?></span>
                    <?php else: ?>
                        <span data-weekly-context>Selecciona una semana</span>
                    <?php endif; ?>
                </div>
                <form class="d-flex flex-wrap align-items-end gap-2" x-on:submit.prevent="loadWeek()">
                    <button class="btn btn-outline-secondary btn-sm" type="button" aria-label="Semana anterior" title="Semana anterior" x-on:click="navigateWeek(-1)" x-bind:disabled="loading"><i class="ti ti-chevron-left" aria-hidden="true"></i></button>
                    <div>
                        <label class="form-label small mb-1" for="weekly-start">Semana laboral</label>
                        <input class="form-control form-control-sm" type="date" id="weekly-start" name="week_start" value="<?= $escape($weekStart) ?>" required x-model="weekInput" x-bind:disabled="loading">
                    </div>
                    <button class="btn btn-primary btn-sm" type="submit" x-bind:disabled="loading"><i class="ti ti-search me-1" aria-hidden="true"></i>Consultar</button>
                    <button class="btn btn-outline-secondary btn-sm" type="button" aria-label="Semana siguiente" title="Semana siguiente" x-on:click="navigateWeek(1)" x-bind:disabled="loading"><i class="ti ti-chevron-right" aria-hidden="true"></i></button>
                </form>
                <div class="input-group input-group-sm w-auto flex-grow-0 ms-auto">
                    <span class="input-group-text"><i class="ti ti-search" aria-hidden="true"></i></span>
                    <input class="form-control" type="search" id="weekly-worker-search" placeholder="Colaborador o número" aria-label="Buscar por nombre o número de empleado" x-model="workerSearch" x-on:input.debounce.200ms="filterWorker()">
                </div>
            </div>
        </div>
    </section>

    <div class="alert alert-warning py-2" role="status" x-show="error" x-cloak x-text="error"></div>
    <div class="alert alert-info py-2" role="status" x-show="loading" x-cloak>Consultando la semana autorizada…</div>
    <?php if ($stateMessage !== ''): ?><div class="alert alert-warning py-2" role="status"><?= $escape($stateMessage) ?></div><?php endif; ?>

    <div class="card" data-weekly-results>
        <div class="card-header py-2 bg-transparent border-bottom">
            <div class="d-flex flex-wrap align-items-center gap-2 small" aria-label="Estados de asistencia">
                <span class="badge checador-attendance-status-badge rounded-pill fw-semibold d-inline-flex align-items-center gap-1 bg-success-subtle border border-success-subtle text-body-emphasis"><i class="ti ti-circle-check" aria-hidden="true"></i>Confirmado</span>
                <span class="badge checador-attendance-status-badge rounded-pill fw-semibold d-inline-flex align-items-center gap-1 bg-info-subtle border border-info-subtle text-body-emphasis"><i class="ti ti-info-circle" aria-hidden="true"></i>Provisional</span>
                <span class="badge checador-attendance-status-badge rounded-pill fw-semibold d-inline-flex align-items-center gap-1 bg-primary-subtle border border-primary-subtle text-body-emphasis"><i class="ti ti-calendar-off" aria-hidden="true"></i>Descanso</span>
                <span class="badge checador-attendance-status-badge rounded-pill fw-semibold d-inline-flex align-items-center gap-1 bg-warning-subtle border border-warning-subtle text-body-emphasis"><i class="ti ti-alert-triangle" aria-hidden="true"></i>Incidencia</span>
                <span class="badge checador-attendance-status-badge rounded-pill fw-semibold d-inline-flex align-items-center gap-1 bg-body-secondary border text-body-emphasis"><i class="ti ti-minus" aria-hidden="true"></i>Sin marcación</span>
            </div>
        </div>
        <div class="card-body p-2 p-md-3">
            <?php if ($weekDates !== []): ?>
                <div class="table-responsive" data-weekly-table-scroll>
                    <table class="table table-sm table-striped table-bordered align-middle mb-0 w-100 portal-table" id="checador-weekly-attendance-table" data-weekly-attendance-table data-portal-table-selection="false" x-ignore>
                        <caption class="visually-hidden">Resumen semanal de asistencia por colaborador. Activa una celda diaria para consultar su detalle.</caption>
                        <thead><tr>
                            <th scope="col" class="text-nowrap bg-body sticky-top">Colaborador</th>
                            <?php foreach ($weekDates as $day): ?>
                                <th scope="col" class="text-center text-nowrap bg-body sticky-top" data-weekly-date="<?= $escape((string) $day['date']) ?>">
                                    <?= $escape($weekdayNames[strtoupper((string) ($day['weekday'] ?? ''))] ?? $day['label']) ?><div class="small text-body-secondary fw-normal"><?= $escape($longDate((string) $day['date'])) ?></div>
                                </th>
                            <?php endforeach; ?>
                            <th scope="col" class="text-nowrap bg-body sticky-top">Total semanal</th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($weeklyRows as $row): ?>
                            <tr>
                                <th scope="row" class="bg-body">
                                    <span class="fw-semibold d-block"><?= $escape($row['name']) ?></span>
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
                                    $automaticLateness = is_array($daily['automatic_lateness'] ?? null) ? $daily['automatic_lateness'] : [];
                                    $isRest = ($schedule['estado_jornada'] ?? '') === 'DAY_OFF' || ($projected['status'] ?? '') === 'rest';
                                    $secondsConfirmed = is_int($projected['seconds'] ?? null);
                                    $unavailable = in_array($status, ['ambiguous', 'review', 'pending_review', 'journey_unavailable', 'punches_unavailable', 'calculation_unavailable'], true);
                                    $confirmedTechnicalLateness = $secondsConfirmed
                                        && strtoupper((string) ($automaticLateness['status'] ?? '')) === 'RETARDO';
                                    $confirmedTechnicalLatenessLabel = ($automaticLateness['justified'] ?? null) === true
                                        ? 'Retardo justificado' : 'Retardo';
                                    $provisionalTechnicalLateness = !$unavailable
                                        && strtoupper((string) ($automaticLateness['status'] ?? '')) === 'PROVISIONAL'
                                        && strtoupper((string) ($automaticLateness['provisional_indicator'] ?? '')) === 'POSIBLE_RETARDO';
                                    $hasIncident = $authorizedLateness || (int) ($daily['incidence_count'] ?? 0) > 0;
                                    $isFuture = $date > $todayUtc;
                                    $scheduleStatus = strtoupper((string) ($schedule['estado_jornada'] ?? ''));
                                    $isUnscheduled = in_array($scheduleStatus, ['UNSCHEDULED', 'UNSCHEDULED_DAY'], true)
                                        || ($schedule === [] && ($daily['schedule_error'] ?? '') === 'unassigned');
                                    $hasKnownSchedule = $schedule !== [] && !$isUnscheduled;
                                    $scheduleUnavailable = $schedule === [] && !$isUnscheduled;
                                    $showFutureScheduleOnly = $isFuture && !$hasMarks && $hasKnownSchedule && !$isRest
                                        && !$authorizedLateness && !$hasIncident;
                                    $dayState = match (true) {
                                        $showFutureScheduleOnly => null,
                                        $isFuture && !$hasMarks && $isUnscheduled => ['Sin programación', 'bg-info-subtle border border-info-subtle text-body-emphasis', 'ti-calendar-off'],
                                        $isFuture && !$hasMarks && $scheduleUnavailable => ['Horario no confirmado', 'bg-body-secondary border text-body-emphasis', 'ti-clock'],
                                        $isFuture && !$hasMarks && !$isRest => ['Pendiente', 'bg-body-secondary border text-body-emphasis', 'ti-clock'],
                                        $scheduleUnavailable && !$hasMarks && !$isRest => ['Horario no confirmado', 'bg-body-secondary border text-body-emphasis', 'ti-clock'],
                                        $daily === null => ['Pendiente', 'bg-body-secondary border text-body-emphasis', 'ti-clock'],
                                        $authorizedLateness => ['Retardo autorizado', 'bg-success-subtle border border-success-subtle text-body-emphasis', 'ti-circle-check'],
                                        $confirmedTechnicalLateness => [$confirmedTechnicalLatenessLabel, 'bg-danger-subtle border border-danger-subtle text-body-emphasis', 'ti-alert-triangle'],
                                        $provisionalTechnicalLateness => ['Posible retardo', 'bg-info-subtle border border-info-subtle text-body-emphasis', 'ti-info-circle'],
                                        $hasIncident => ['Incidencia', 'bg-warning-subtle border border-warning-subtle text-body-emphasis', 'ti-alert-triangle'],
                                        $isRest => ['Descanso', 'bg-primary-subtle border border-primary-subtle text-body-emphasis', 'ti-calendar-off'],
                                        $secondsConfirmed => ['Confirmado', 'bg-success-subtle border border-success-subtle text-body-emphasis', 'ti-circle-check'],
                                        $hasMarks && !$unavailable => ['Provisional', 'bg-info-subtle border border-info-subtle text-body-emphasis', 'ti-info-circle'],
                                        !$hasMarks && $status === 'no_observed_event' => ['Sin marcación', 'bg-body-secondary border text-body-emphasis', 'ti-minus'],
                                        default => ['No confirmado', 'bg-body-secondary border text-body-emphasis', 'ti-clock'],
                                    };
                                    $scheduleText = $scheduleStatus === 'DAY_OFF' || ($isFuture && ($isUnscheduled || $scheduleUnavailable)) ? ''
                                        : ($scheduleClock !== '' ? $scheduleClock
                                            : (in_array($scheduleStatus, ['UNSCHEDULED', 'UNSCHEDULED_DAY'], true)
                                                || ($schedule === [] && ($daily['schedule_error'] ?? '') === 'unassigned') ? 'Sin programación'
                                                : (trim((string) ($schedule['nombre'] ?? '')) !== '' ? (string) $schedule['nombre'] : '')));
                                ?>
                                    <td class="text-center pointer focus-ring" tabindex="0" role="button" aria-label="Abrir detalle de <?= $escape($row['name']) ?>, <?= $escape($longDate($date)) ?>" title="Consultar detalle" data-weekly-detail data-worker-id="<?= (int) $row['worker_id'] ?>" data-date="<?= $escape($date) ?>" data-order="<?= $escape($date) ?>">
                                        <?php if ($scheduleText !== ''): ?><div class="small text-body-secondary mb-1" title="<?= $escape($scheduleText) ?>"><?= $escape($scheduleText) ?></div><?php endif; ?>
                                        <?php if ($markSummary !== ''): ?><div class="small fw-semibold mb-1"><?= $escape($markSummary) ?></div><?php endif; ?>
                                        <?php if (is_array($dayState)): ?><span class="badge checador-attendance-status-badge rounded-pill fw-semibold d-inline-flex align-items-center gap-1 <?= $escape($dayState[1]) ?>"><i class="ti <?= $escape($dayState[2]) ?>" aria-hidden="true"></i><?= $escape($dayState[0]) ?></span><?php endif; ?>
                                        <?php if ($secondsConfirmed): ?><div class="small fw-semibold text-nowrap" aria-label="Horas trabajadas confirmadas: <?= $escape($formatSeconds($projected['seconds'])) ?>"><?= $escape($formatSeconds($projected['seconds'])) ?></div><?php endif; ?>
                                    </td>
                                <?php endforeach; ?>
                                <td>
                                    <?php if (is_int($row['total_seconds'] ?? null)): ?>
                                        <span class="badge checador-attendance-status-badge rounded-pill fw-semibold d-inline-flex align-items-center gap-1 bg-success-subtle border border-success-subtle text-body-emphasis"><i class="ti ti-circle-check" aria-hidden="true"></i>Confirmado</span><div class="fw-semibold mt-1 text-nowrap"><?= $escape($formatSeconds($row['total_seconds'])) ?></div>
                                    <?php else: ?>
                                        <?php if (is_int($row['projection']['partial_seconds'] ?? null)): ?><span class="badge checador-attendance-status-badge rounded-pill fw-semibold d-inline-flex align-items-center gap-1 bg-info-subtle border border-info-subtle text-body-emphasis"><i class="ti ti-info-circle" aria-hidden="true"></i>Parcial</span><div class="fw-semibold mt-1 text-nowrap"><?= $escape($formatSeconds($row['projection']['partial_seconds'])) ?></div><?php else: ?><span class="badge checador-attendance-status-badge rounded-pill fw-semibold d-inline-flex align-items-center gap-1 bg-body-secondary border text-body-emphasis"><i class="ti ti-clock" aria-hidden="true"></i>Pendiente</span><?php endif; ?>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <p class="small text-body-secondary mt-2 mb-0">El total suma únicamente resultados semanales confirmados.</p>
            <?php else: ?>
                <p class="text-muted mb-0" role="status">Selecciona una semana y una localidad autorizada para consultar.</p>
            <?php endif; ?>
        </div>
    </div>

    <div class="modal fade" id="as01-weekly-detail-modal" tabindex="-1" aria-labelledby="as01-weekly-detail-title" aria-hidden="true" data-weekly-detail-modal>
        <div class="modal-dialog modal-dialog-scrollable modal-lg"><div class="modal-content">
            <div class="modal-header modal-colored-header bg-primary text-white">
                <div><h2 class="modal-title h5 text-white mb-0" id="as01-weekly-detail-title" x-text="detail ? detail.worker_name : 'Detalle de asistencia'"></h2><p class="small text-white-50 mb-0" x-show="detail" x-text="detail ? detail.workplace_name + ' · ' + detail.dateLabel : ''"></p></div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar detalle"></button>
            </div>
            <div class="modal-body">
                <div class="alert alert-warning py-2" role="status" x-show="detailError" x-cloak x-text="detailError"></div>
                <p class="text-body-secondary" role="status" x-show="detailLoading" x-cloak>Cargando detalle del día…</p>
                <template x-if="detail">
                    <div>
                        <section class="mb-3" aria-labelledby="as01-detail-schedule-heading" x-show="detail && detail.scheduleLabel">
                            <h3 class="h6" id="as01-detail-schedule-heading">Horario programado</h3>
                            <p class="mb-1" x-text="detail.scheduleLabel"></p>
                            <div class="small text-body-secondary" x-text="detail.scheduleError"></div>
                        </section>
                        <section class="mb-3" aria-labelledby="as01-detail-times-heading" x-show="detail && detail.timesList.length > 0">
                            <h3 class="h6" id="as01-detail-times-heading">Marcaciones reales</h3>
                            <div class="table-responsive"><table class="table table-sm table-striped table-bordered align-middle mb-0"><thead><tr><th>Marcación</th><th>Hora local</th></tr></thead><tbody><template x-for="time in detail.timesList" :key="time.label"><tr><th scope="row" x-text="time.label"></th><td x-text="time.time"></td></tr></template></tbody></table></div>
                        </section>
                        <section class="mb-3" aria-labelledby="as01-detail-result-heading">
                            <h3 class="h6" id="as01-detail-result-heading">Resultado de asistencia</h3>
                            <div class="d-flex flex-wrap gap-2">
                                <span class="badge checador-attendance-status-badge rounded-pill fw-semibold d-inline-flex align-items-center gap-1" x-bind:class="detail.statusClass"><i class="ti ti-info-circle" aria-hidden="true"></i><span x-text="detail.statusLabel"></span></span>
                                <template x-if="detail.authorizedLateness"><span class="badge checador-attendance-status-badge rounded-pill fw-semibold d-inline-flex align-items-center gap-1 bg-success-subtle border border-success-subtle text-body-emphasis"><i class="ti ti-circle-check" aria-hidden="true"></i>Retardo autorizado</span></template>
                            </div>
                            <p class="small mb-0 mt-2" x-show="detail.technicalLabel"><strong>Técnico:</strong> <span x-text="detail.technicalLabel"></span></p>
                            <p class="small text-body-secondary mb-0 mt-1" x-show="detail.administrativeStatus"><strong>Administrativo:</strong> <span x-text="detail.administrativeStatus"></span></p>
                            <p class="small fw-semibold mb-0 mt-2" x-show="detail.confirmedHours" x-text="detail.confirmedHours"></p>
                        </section>
                        <section aria-labelledby="as01-detail-incidences-heading" x-show="detail && (detail.incidences.length > 0 || detail.m01Incidences.length > 0 || detail.incidenceReasonStatus === 'ready' || detail.incidenceReasonStatus === 'unavailable')">
                            <h3 class="h6" id="as01-detail-incidences-heading">Incidencias administrativas</h3>
                            <template x-if="detail.incidences.length === 0 && detail.m01Incidences.length === 0 && detail.incidenceReasonStatus === 'ready'"><p class="text-body-secondary">Sin incidencias</p></template>
                            <template x-if="detail.incidenceReasonStatus === 'not_authorized'"><p class="text-body-secondary">El motivo administrativo no está disponible para este perfil.</p></template>
                            <template x-if="detail.incidenceReasonStatus === 'unavailable'"><p class="alert alert-warning py-2" role="status">No se pudo confirmar la lectura de motivos administrativos.</p></template>
                            <div class="list-group" x-show="detail.incidences.length > 0"><template x-for="(incidence, index) in detail.incidences" :key="index"><div class="list-group-item px-0"><div class="d-flex flex-wrap gap-2 align-items-center"><span class="fw-semibold" x-text="incidence.categoryLabel"></span><span class="badge rounded-pill" x-bind:class="incidence.statusClass" x-text="incidence.statusLabel"></span><span class="small text-body-secondary" x-show="incidence.revisionLabel" x-text="incidence.revisionLabel"></span><a class="small" x-show="incidence.href" x-bind:href="incidence.href">Ver incidencia</a></div><p class="mb-0 mt-1"><strong>Motivo original:</strong> <span x-text="incidence.originalReason || 'No disponible'"></span></p><template x-if="incidence.authorizationReason"><p class="mb-0 mt-1"><strong>Motivo de autorización:</strong> <span x-text="incidence.authorizationReason"></span></p></template></div></template></div>
                            <template x-if="detail.m01Incidences.length > 0"><p class="small text-body-secondary mt-2 mb-0" x-text="detail.m01Incidences.join(' · ')"></p></template>
                        </section>
                    </div>
                </template>
            </div>
            <div class="modal-footer justify-content-end"><button type="button" class="btn bg-danger-subtle text-danger" data-bs-dismiss="modal"><i class="ti ti-x me-1" aria-hidden="true"></i>Cerrar</button></div>
        </div></div>
    </div>
</div>
