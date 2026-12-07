<?php
declare(strict_types=1);

$escape = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$formatSeconds = static fn(int $seconds): string => intdiv($seconds, 3600) . ' h ' . str_pad((string) intdiv($seconds % 3600, 60), 2, '0', STR_PAD_LEFT) . ' min';
$labels = [
    'evaluated' => 'Evaluación disponible', 'incomplete' => 'Resultado provisional',
    'day_off_recorded' => 'Descanso registrado', 'no_observed_event' => 'Sin marcación observada',
    'classification_pending' => 'Pendiente de clasificación', 'pending_review' => 'Pendiente de revisión',
    'review' => 'Requiere revisión', 'ambiguous' => 'Información por revisar',
    'journey_unavailable' => 'Resultado no disponible', 'journey_not_evaluated' => 'Pendiente de evaluación',
    'calculation_pending' => 'Evaluación pendiente', 'calculation_unavailable' => 'Cálculo no disponible',
];
$start = $weekDates !== [] ? new DateTimeImmutable($weekStart, new DateTimeZone('UTC')) : null;
$previousWeek = $start?->modify('-7 days')->format('Y-m-d') ?? '';
$nextWeek = $start?->modify('+7 days')->format('Y-m-d') ?? '';
$weekdayNames = ['Monday' => 'Lunes', 'Tuesday' => 'Martes', 'Wednesday' => 'Miércoles', 'Thursday' => 'Jueves', 'Friday' => 'Viernes', 'Saturday' => 'Sábado', 'Sunday' => 'Domingo'];
$timeLabel = static function (array $daily, string $slotKey): string {
    $slot = is_array($daily['slots'][$slotKey] ?? null) ? $daily['slots'][$slotKey] : [];
    if (($slot['ambiguous'] ?? false) === true) return 'Revisar';
    $local = is_array($slot['time_local'] ?? null) ? $slot['time_local'] : [];
    $time = trim((string) ($local['time'] ?? ''));
    return $time !== '' ? $time : '—';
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
?>
<div id="weekly-attendance-container" class="mt-3 mb-5" x-data="as01WeeklyAttendance()"
     data-week-start="<?= $escape($weekStart) ?>"
     data-workplace-id="<?= (int) ($selectedWorkplaceId ?? 0) ?>"
     data-data-url="<?= $escape($weeklyDataUrl ?? '') ?>"
     data-detail-url="<?= $escape($weeklyDetailUrl ?? '') ?>">
    <section class="card mb-3" aria-label="Filtros de asistencia semanal">
        <div class="card-body d-flex flex-wrap align-items-end gap-3">
            <div class="me-auto">
                <div class="small text-body-secondary">Localidad autorizada</div>
                <div class="fw-semibold" data-weekly-workplace-name><?= $escape(trim((string) ($selectedWorkplaceName ?? '')) ?: 'Sin localidad seleccionada') ?></div>
            </div>
            <form class="d-flex flex-wrap align-items-end gap-2" x-on:submit.prevent="loadWeek()">
                <div>
                    <label class="form-label mb-1" for="weekly-start">Semana desde el lunes</label>
                    <input class="form-control form-control-sm" type="date" id="weekly-start" name="week_start" value="<?= $escape($weekStart) ?>" required x-model="weekStart">
                </div>
                <button class="btn btn-primary btn-sm" type="submit" x-bind:disabled="loading"><i class="ti ti-search me-1" aria-hidden="true"></i>Consultar</button>
                <?php if ($start !== null): ?>
                    <button class="btn btn-outline-primary btn-sm" type="button" aria-label="Semana anterior" x-on:click="changeWeek('<?= $escape($previousWeek) ?>')"><i class="ti ti-chevron-left" aria-hidden="true"></i><span class="visually-hidden">Semana anterior</span></button>
                    <button class="btn btn-outline-primary btn-sm" type="button" aria-label="Semana siguiente" x-on:click="changeWeek('<?= $escape($nextWeek) ?>')"><i class="ti ti-chevron-right" aria-hidden="true"></i><span class="visually-hidden">Semana siguiente</span></button>
                <?php endif; ?>
            </form>
        </div>
    </section>

    <div class="alert alert-warning py-2" role="status" x-show="error" x-cloak x-text="error"></div>
    <div class="alert alert-info py-2" role="status" x-show="loading" x-cloak>Consultando la semana autorizada…</div>
    <?php if ($stateMessage !== ''): ?><div class="alert alert-warning py-2" role="status"><?= $escape($stateMessage) ?></div><?php endif; ?>

    <div class="card" data-weekly-results>
        <div class="card-body">
            <div class="d-flex flex-wrap align-items-end justify-content-between gap-3 mb-3">
                <div class="d-flex flex-wrap gap-2 small" aria-label="Periodo consultado">
                    <?php if ($weekDates !== []): ?>
                        <span class="badge text-bg-light border"><strong class="text-body">Semana:</strong> <?= $escape($weekStart) ?> — <?= $escape((string) end($weekDates)['date']) ?></span>
                    <?php endif; ?>
                    <span class="badge text-bg-light border"><strong class="text-body">Localidad:</strong> <?= $escape(trim((string) ($selectedWorkplaceName ?? '')) ?: 'No confirmada') ?></span>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <label class="form-label small mb-0" for="weekly-worker-search">Colaborador</label>
                    <input class="form-control form-control-sm" style="min-width: 15rem" type="search" id="weekly-worker-search" placeholder="Nombre o número de empleado" aria-label="Buscar por nombre o número de empleado" x-model="workerSearch" x-on:input.debounce.200ms="filterWorker()">
                </div>
            </div>

            <div class="d-flex flex-wrap gap-2 small mb-3" aria-label="Estados de asistencia">
                <span class="badge text-bg-success">Confirmado</span>
                <span class="badge text-bg-info">Provisional</span>
                <span class="badge text-bg-primary">Descanso</span>
                <span class="badge text-bg-warning">Incidencia administrativa</span>
                <span class="badge text-bg-secondary">No confirmado</span>
            </div>

            <?php if ($weeklyRows !== [] && $weekDates !== []): ?>
                <div class="table-responsive" data-weekly-table-scroll>
                    <table class="table table-striped table-bordered align-middle mb-0 w-100 portal-table" id="checador-weekly-attendance-table" style="font-size: .8rem; min-width: 1180px" data-weekly-attendance-table data-portal-table-selection="false">
                        <caption class="visually-hidden">Marcaciones observadas y proyecciones persistidas de asistencia semanal por colaborador</caption>
                        <thead><tr>
                            <th scope="col" class="text-nowrap bg-body" style="position: sticky; left: 0; top: 0; z-index: 4; min-width: 15rem">Colaborador</th>
                            <?php foreach ($weekDates as $day): ?>
                                <th scope="col" class="text-center text-nowrap bg-body" style="position: sticky; top: 0; z-index: 3; min-width: 9rem">
                                    <?= $escape($weekdayNames[$day['weekday'] ?? ''] ?? $day['label']) ?><div class="small text-body-secondary fw-normal"><?= $escape($day['date']) ?></div>
                                </th>
                            <?php endforeach; ?>
                            <th scope="col" class="text-nowrap bg-body" style="position: sticky; top: 0; z-index: 3; min-width: 10rem">Horas confirmadas</th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($weeklyRows as $row): ?>
                            <tr>
                                <th scope="row" class="bg-body" style="position: sticky; left: 0; z-index: 2; min-width: 15rem">
                                    <span class="fw-semibold d-block"><?= $escape($row['name']) ?></span>
                                    <?php if (trim((string) ($row['employee_number'] ?? '')) !== ''): ?><span class="small text-body-secondary"><?= $escape($row['employee_number']) ?></span><?php endif; ?>
                                </th>
                                <?php foreach ($weekDates as $day):
                                    $date = (string) $day['date'];
                                    $daily = $row['days'][$date] ?? null;
                                    $projected = $row['projection']['days'][$date] ?? [];
                                    $schedule = is_array($daily['schedule'] ?? null) ? $daily['schedule'] : [];
                                    $scheduleClock = $scheduleTimes($schedule);
                                    $finalExit = $timeLabel(is_array($daily) ? $daily : [], is_array($daily['slots']['EXIT:2'] ?? null) && is_array($daily['slots']['EXIT:2']['time_local'] ?? null) ? 'EXIT:2' : 'EXIT:1');
                                    $arrival = $timeLabel(is_array($daily) ? $daily : [], 'ENTRY:1');
                                    $status = (string) ($daily['status'] ?? 'journey_unavailable');
                                    $statusLabel = $labels[$status] ?? 'Resultado no confirmado';
                                    $statusClass = match ($status) {
                                        'evaluated', 'day_off_recorded' => 'text-bg-success',
                                        'incomplete', 'journey_not_evaluated', 'calculation_pending' => 'text-bg-info',
                                        'ambiguous', 'review', 'pending_review', 'classification_pending' => 'text-bg-warning',
                                        'no_observed_event' => 'text-bg-secondary',
                                        'journey_unavailable', 'calculation_unavailable' => 'text-bg-danger',
                                        default => 'text-bg-light border text-body',
                                    };
                                ?>
                                    <td class="text-center" data-order="<?= $escape($date) ?>">
                                        <?php if (!is_array($daily)): ?>
                                            <span class="badge text-bg-secondary">No confirmado</span>
                                        <?php else: ?>
                                            <?php if (($schedule['estado_jornada'] ?? '') === 'DAY_OFF'): ?>
                                                <div><span class="badge text-bg-primary">Descanso programado</span></div>
                                            <?php elseif (trim((string) ($schedule['nombre'] ?? '')) !== ''): ?>
                                                <div class="small text-body-secondary text-truncate" title="<?= $escape($schedule['nombre']) ?>"><?= $escape($schedule['nombre']) ?></div>
                                            <?php elseif (!empty($daily['schedule_error'])): ?>
                                                <div class="small text-body-secondary">Horario no confirmado</div>
                                            <?php endif; ?>
                                            <?php if ($scheduleClock !== ''): ?><div class="small text-body-secondary">Horario: <?= $escape($scheduleClock) ?></div><?php endif; ?>
                                            <div class="small text-nowrap">Entrada <strong><?= $escape($arrival) ?></strong></div>
                                            <div class="small text-nowrap">Salida <strong><?= $escape($finalExit) ?></strong></div>
                                            <span class="badge rounded-pill <?= $escape($statusClass) ?> mt-1"><?= $escape($statusLabel) ?></span>
                                            <div><span class="badge rounded-pill <?= is_int($projected['seconds'] ?? null) ? 'text-bg-success' : 'text-bg-info' ?> mt-1"><?= is_int($projected['seconds'] ?? null) ? 'Resultado definitivo' : 'Resultado provisional o pendiente' ?></span></div>
                                            <?php if (is_int($projected['seconds'] ?? null)): ?><div class="small fw-semibold mt-1"><?= $escape($formatSeconds($projected['seconds'])) ?> confirmadas</div><?php endif; ?>
                                            <?php if (!empty($daily['authorized_lateness'])): ?><div class="mt-1"><span class="badge rounded-pill text-bg-success">Retardo autorizado</span></div><?php endif; ?>
                                            <?php if (empty($daily['authorized_lateness']) && is_string($daily['weekly_administrative_status_label'] ?? null) && $daily['weekly_administrative_status_label'] !== ''): ?><div class="small text-body-secondary mt-1">Resultado técnico: <?= $escape($daily['weekly_administrative_status_label']) ?></div><?php endif; ?>
                                            <?php if (($daily['incidence_count'] ?? null) !== null && $daily['incidence_count'] > 0): ?><div class="small text-body-secondary mt-1"><?= (int) $daily['incidence_count'] ?> incidencia<?= $daily['incidence_count'] === 1 ? '' : 's' ?></div><?php elseif (($daily['incidence_count'] ?? null) === null): ?><div class="small text-body-secondary mt-1">Incidencias no confirmadas</div><?php endif; ?>
                                            <button type="button" class="btn btn-link btn-sm p-0 mt-1" data-weekly-detail data-worker-id="<?= (int) $row['worker_id'] ?>" data-date="<?= $escape($date) ?>">Ver detalle</button>
                                        <?php endif; ?>
                                    </td>
                                <?php endforeach; ?>
                                <td>
                                    <?php if (is_int($row['total_seconds'] ?? null)): ?>
                                        <span class="badge text-bg-success">Total confirmado</span><div class="fw-semibold mt-1"><?= $escape($formatSeconds($row['total_seconds'])) ?></div>
                                    <?php else: ?>
                                        <span class="badge text-bg-info">Total parcial o pendiente</span>
                                        <?php if (is_int($row['projection']['partial_seconds'] ?? null)): ?><div class="fw-semibold mt-1"><?= $escape($formatSeconds($row['projection']['partial_seconds'])) ?> parciales</div><?php else: ?><div class="small text-body-secondary mt-1">No hay total semanal confirmado</div><?php endif; ?>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <p class="small text-body-secondary mt-2 mb-0">Las horas confirmadas proceden de resultados persistidos. Los días no confirmados no se suman ni se consideran cero.</p>
            <?php elseif ($stateMessage === '' && $weekDates !== []): ?>
                <p class="text-muted mb-0" role="status">No se encontraron colaboradores confirmados para esta semana.</p>
            <?php else: ?>
                <p class="text-muted mb-0" role="status">Selecciona una semana y una localidad autorizada para consultar.</p>
            <?php endif; ?>
        </div>
    </div>

    <div class="modal fade" id="as01-weekly-detail-modal" tabindex="-1" aria-labelledby="as01-weekly-detail-title" aria-hidden="true" data-weekly-detail-modal>
        <div class="modal-dialog modal-dialog-scrollable modal-lg"><div class="modal-content">
            <div class="modal-header modal-colored-header bg-primary text-white">
                <div><h2 class="modal-title h5 text-white mb-0" id="as01-weekly-detail-title" x-text="detail ? detail.worker_name : 'Detalle de asistencia'"></h2><p class="small text-white-50 mb-0" x-show="detail" x-text="detail ? detail.workplace_name + ' · ' + detail.date : ''"></p></div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar detalle"></button>
            </div>
            <div class="modal-body">
                <div class="alert alert-warning py-2" role="status" x-show="detailError" x-cloak x-text="detailError"></div>
                <p class="text-body-secondary" role="status" x-show="detailLoading" x-cloak>Cargando detalle del día…</p>
                <template x-if="detail">
                    <div>
                        <section class="mb-3" aria-labelledby="as01-detail-schedule-heading">
                            <h3 class="h6" id="as01-detail-schedule-heading">Horario programado</h3>
                            <p class="mb-1" x-text="detail.scheduleLabel"></p>
                            <div class="small text-body-secondary" x-text="detail.scheduleError"></div>
                        </section>
                        <section class="mb-3" aria-labelledby="as01-detail-times-heading">
                            <h3 class="h6" id="as01-detail-times-heading">Marcaciones reales</h3>
                            <div class="table-responsive"><table class="table table-sm table-striped table-bordered align-middle mb-0"><thead><tr><th>Marcación</th><th>Hora local</th></tr></thead><tbody><template x-for="time in detail.timesList" :key="time.label"><tr><th scope="row" x-text="time.label"></th><td x-text="time.time"></td></tr></template></tbody></table></div>
                        </section>
                        <section class="mb-3" aria-labelledby="as01-detail-result-heading">
                            <h3 class="h6" id="as01-detail-result-heading">Resultado de asistencia</h3>
                            <span class="badge rounded-pill" x-bind:class="detail.statusClass" x-text="detail.statusLabel"></span>
                            <span class="badge rounded-pill ms-1" x-bind:class="detail.resultClass" x-text="detail.resultLabel"></span>
                            <span class="badge rounded-pill text-bg-success ms-1" x-show="detail.authorizedLateness">Retardo autorizado</span>
                            <div class="small mt-2" x-show="detail.confirmedHours" x-text="detail.confirmedHours"></div>
                            <div class="small text-body-secondary mt-1" x-show="detail.technicalLabel" x-text="detail.technicalLabel"></div>
                        </section>
                        <section aria-labelledby="as01-detail-incidences-heading">
                            <h3 class="h6" id="as01-detail-incidences-heading">Incidencias administrativas</h3>
                            <template x-if="detail.incidences.length === 0 && detail.incidenceReasonStatus === 'ready'"><p class="text-body-secondary">No se encontraron incidencias para este colaborador y fecha.</p></template>
                            <template x-if="detail.incidenceReasonStatus === 'not_authorized'"><p class="text-body-secondary">El motivo administrativo no está disponible para este perfil.</p></template>
                            <template x-if="detail.incidenceReasonStatus === 'unavailable'"><p class="alert alert-warning py-2" role="status">No se pudo confirmar la lectura de motivos administrativos.</p></template>
                            <div class="list-group" x-show="detail.incidences.length > 0"><template x-for="(incidence, index) in detail.incidences" :key="index"><div class="list-group-item px-0"><div class="d-flex flex-wrap gap-2 align-items-center"><span class="fw-semibold" x-text="incidence.categoryLabel"></span><span class="badge rounded-pill" x-bind:class="incidence.statusClass" x-text="incidence.statusLabel"></span></div><p class="mb-0 mt-1" x-text="incidence.reason || 'Motivo original no disponible'"></p></div></template></div>
                            <template x-if="detail.m01Incidences.length > 0"><p class="small text-body-secondary mt-2 mb-0" x-text="detail.m01Incidences.join(' · ')"></p></template>
                        </section>
                    </div>
                </template>
            </div>
            <div class="modal-footer justify-content-end"><button type="button" class="btn bg-danger-subtle text-danger" data-bs-dismiss="modal"><i class="ti ti-x me-1" aria-hidden="true"></i>Cerrar</button></div>
        </div></div>
    </div>
</div>
