<?php
declare(strict_types=1);

$esc = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$journeyRows = is_array($journeys ?? null) ? $journeys : [];
$journeyErrors = is_array($journeyErrors ?? null) ? $journeyErrors : [];
$workerNames = [];
foreach (is_array($workerSelectOptions ?? null) ? $workerSelectOptions : [] as $workerOption) {
    if (!is_array($workerOption)) continue;
    $optionWorkerId = (int) ($workerOption['worker_id'] ?? 0);
    $optionName = trim((string) ($workerOption['full_name'] ?? ''));
    if ($optionWorkerId > 0 && $optionName !== '' && preg_match('/^Trabajador\s+\d+$/u', $optionName) !== 1) {
        $workerNames[$optionWorkerId] = $optionName;
    }
}
$operationalStatusLabel = static fn(array $journey): string => match (\App\Services\ChecadorAttendanceProjection::persistedJourneyStatus($journey)) {
    'evaluated' => 'Evaluación disponible',
    'review' => 'Requiere revisión',
    'ambiguous' => 'Registros por revisar',
    'incomplete' => 'Evaluación pendiente',
    'pending_review' => 'Pendiente de revisión',
    'classification_pending' => 'Marcaciones por revisar',
    'no_observed_event' => 'Sin marcación',
    'punches_unavailable' => 'Marcaciones no disponibles',
    'journey_unavailable' => 'Resultado no disponible',
    'journey_not_evaluated', 'calculation_pending', 'calculation_unavailable' => 'Evaluación pendiente',
    'day_off_recorded' => 'Descanso registrado',
    default => 'Evaluación pendiente',
};
$operationalStatusPresentation = static fn(string $status): array => match ($status) {
    'Evaluación disponible' => [$status, 'bg-success text-white', 'ti-circle-check'],
    'Requiere revisión', 'Registros por revisar' => [$status, 'bg-warning text-white', 'ti-alert-triangle'],
    'Pendiente de revisión' => [$status, 'bg-warning text-white', 'ti-clock'],
    'Sin marcación' => [$status, 'bg-secondary text-white', 'ti-minus'],
    'Marcaciones no disponibles', 'Resultado no disponible' => [$status, 'bg-danger text-white', 'ti-alert-triangle'],
    'Descanso registrado' => [$status, 'bg-primary text-white', 'ti-info-circle'],
    'Salida pendiente' => [$status, 'bg-warning text-white', 'ti-clock'],
    'Marcaciones por revisar' => [$status, 'bg-info text-white', 'ti-clock'],
    default => [$status, 'bg-info text-white', 'ti-info-circle'],
};
$naturalDate = static function (string $date): string {
    if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $date, $parts) !== 1
        || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
        return $date;
    }
    $months = [1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
    return (int) $parts[3] . ' de ' . $months[(int) $parts[2]] . ' de ' . $parts[1];
};
$naturalPeriodLabel = static function (string $start, string $end) use ($naturalDate): string {
    if ($start === '' || $end === '') return '';
    if ($start === $end) return $naturalDate($start);
    if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $start, $from) === 1
        && preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $end, $to) === 1
        && checkdate((int) $from[2], (int) $from[3], (int) $from[1])
        && checkdate((int) $to[2], (int) $to[3], (int) $to[1])) {
        $months = [1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
        if ($from[1] === $to[1] && $from[2] === $to[2]) {
            return 'Del ' . (int) $from[3] . ' al ' . (int) $to[3] . ' de ' . $months[(int) $to[2]] . ' de ' . $to[1];
        }
        if ($from[1] === $to[1]) {
            return 'Del ' . (int) $from[3] . ' de ' . $months[(int) $from[2]] . ' al ' . (int) $to[3] . ' de ' . $months[(int) $to[2]] . ' de ' . $to[1];
        }
        return 'Del ' . $naturalDate($start) . ' al ' . $naturalDate($end);
    }
    return $start . ' – ' . $end;
};
$selectedWorkerLabel = '';
if (!empty($selectedWorkerId)) {
    $selectedWorkerLabel = $workerNames[(int) $selectedWorkerId] ?? '';
}
$periodDisplayLabel = $naturalPeriodLabel((string) ($startDate ?? ''), (string) ($endDate ?? ''));
$formatDuration = static function (mixed $seconds): string {
    if (!is_int($seconds) || $seconds < 0) return 'No disponible';
    $hours = intdiv($seconds, 3600);
    $minutes = intdiv($seconds % 3600, 60);
    if ($hours > 0 && $minutes > 0) return $hours . ' h ' . $minutes . ' min';
    if ($hours > 0) return $hours . ' h';
    return $minutes . ' min';
};
$localDateTimeLabel = static function (mixed $timestamp, ?string $timezone): string {
    if (!is_string($timestamp) || trim($timestamp) === '' || !is_string($timezone) || trim($timezone) === '') {
        return 'Fecha local no disponible';
    }
    $local = \App\Services\ChecadorAttendanceProjection::localTime(['ocurrido_at_utc' => $timestamp], $timezone);
    return $local === null ? 'Fecha local no disponible' : $local['date'] . ' ' . ($local['time_seconds'] ?? $local['time']);
};
$evaluationResultLabel = static function (mixed $value, string $stage): string {
    $status = is_string($value) ? strtoupper(trim($value)) : '';
    if ($status === '') return 'Resultado no disponible';
    return match ($status) {
        'PENDING_SYNC' => 'Evaluación pendiente',
        'PENDING_SYNC_COMPLETION' => 'Pendiente de confirmar las marcaciones',
        'PARTIAL_MISSING_OUT' => 'Salida pendiente',
        'PARTIAL_MISSING_IN' => 'Entrada pendiente',
        'PARTIAL_DATA' => 'Evaluación incompleta',
        'CALCULATED' => $stage === 'calculation' ? 'Evaluación disponible' : 'Resultado no reconocido',
        'EXACT_PAIR', 'PAIRED' => $stage === 'pairing' ? 'Marcaciones emparejadas' : 'Resultado no reconocido',
        'REVIEW_REQUIRED', 'PENDING_REVIEW' => 'Requiere revisión',
        'AMBIGUOUS_PAIRING', 'AMBIGUOUS' => 'Marcaciones por revisar',
        'WORKPLACE_MISMATCH' => 'Estación por revisar',
        'DAY_OFF_RECORDED' => 'Descanso registrado',
        'UNKNOWN_SCHEDULE' => 'Horario por confirmar',
        'UNMATCHED_NO_PUNCHES' => 'Sin marcaciones clasificadas',
        default => 'Resultado no reconocido',
    };
};
$schedulePeriodsForDisplay = static function (mixed $snapshotJson, array $calculationSegments, string $workDate) use ($formatDuration): array {
    if (!is_string($snapshotJson) || trim($snapshotJson) === '') return [];
    $decoded = json_decode($snapshotJson, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) return [];
    $periods = [];
    foreach ($decoded as $snapshotSegment) {
        if (!is_array($snapshotSegment)) continue;
        $ordinal = $snapshotSegment['ordinal'] ?? null;
        if (!is_int($ordinal) || $ordinal < 1) continue;
        $rawType = strtoupper(trim((string) ($snapshotSegment['tipo_segmento'] ?? '')));
        $typeLabel = $rawType === 'WORK' ? 'Periodo de trabajo' : 'Tipo de periodo no disponible';
        $startTime = trim((string) ($snapshotSegment['hora_inicio_local'] ?? ''));
        $endTime = trim((string) ($snapshotSegment['hora_fin_local'] ?? ''));
        $startLabel = preg_match('/\A\d{2}:\d{2}(?::\d{2})?\z/', $startTime) === 1 ? substr($startTime, 0, 5) : 'No disponible';
        $endLabel = preg_match('/\A\d{2}:\d{2}(?::\d{2})?\z/', $endTime) === 1 ? substr($endTime, 0, 5) : 'No disponible';
        $dayOffset = $snapshotSegment['dia_offset_fin'] ?? null;
        if (is_int($dayOffset) && $dayOffset > 0 && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $workDate) === 1) {
            $workday = \DateTimeImmutable::createFromFormat('!Y-m-d', $workDate);
            if ($workday instanceof \DateTimeImmutable && $workday->format('Y-m-d') === $workDate) {
                try {
                    $endDate = $workday->modify('+' . $dayOffset . ' days');
                    if ($endDate instanceof \DateTimeImmutable) $endLabel = $endDate->format('Y-m-d') . ' ' . $endLabel;
                } catch (\Throwable) {
                    // Keep the persisted local end time; malformed offsets stay neutral.
                }
            }
        }
        $matchingDurations = array_values(array_filter($calculationSegments, static fn(mixed $segment): bool => is_array($segment)
            && ($segment['ordinal_segmento'] ?? null) === $ordinal
            && strtoupper(trim((string) ($segment['tipo_segmento'] ?? ''))) === $rawType));
        $durationSeconds = count($matchingDurations) === 1 ? ($matchingDurations[0]['segundos_programados'] ?? null) : null;
        $periods[] = [
            'ordinal' => $ordinal,
            'type_label' => $typeLabel,
            'start' => $startLabel,
            'end' => $endLabel,
            'duration' => $formatDuration($durationSeconds),
        ];
    }
    return $periods;
};
$localScheduleSummary = static function (string $startUtc, string $endUtc, string $workDate, ?string $timezone): ?string {
    if ($startUtc === '' || $endUtc === '' || !is_string($timezone) || trim($timezone) === '') return null;
    $start = \App\Services\ChecadorAttendanceProjection::localTime(['ocurrido_at_utc' => $startUtc], $timezone);
    $end = \App\Services\ChecadorAttendanceProjection::localTime(['ocurrido_at_utc' => $endUtc], $timezone);
    if ($start === null || $end === null) return null;
    $sameWorkDate = $start['date'] === $workDate && $end['date'] === $workDate;
    $startLabel = $sameWorkDate ? $start['time'] : $start['date'] . ' ' . $start['time'];
    $endLabel = $sameWorkDate ? $end['time'] : $end['date'] . ' ' . $end['time'];
    return $startLabel . '–' . $endLabel;
};
$persistedSlotTime = static function (array $events, string $role, int $ordinal, string $workDate): string {
    $matches = [];
    foreach ($events as $event) {
        if (!is_array($event) || strtoupper((string) ($event['pairing_role'] ?? '')) !== $role
            || (int) ($event['segment_ordinal'] ?? 0) !== $ordinal) continue;
        $local = is_array($event['local_time'] ?? null) ? $event['local_time'] : [];
        $date = trim((string) ($local['date'] ?? ''));
        $time = trim((string) ($local['time'] ?? ''));
        if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date) === 1 && preg_match('/\A\d{2}:\d{2}\z/', $time) === 1) {
            $matches[$date . ' ' . $time] = true;
        } else {
            $matches['unavailable'] = true;
        }
    }
    if (count($matches) > 1) return 'Por revisar';
    if ($matches === []) return '—';
    $match = (string) array_key_first($matches);
    if ($match === 'unavailable') return 'Hora local no disponible';
    [$date, $time] = explode(' ', $match, 2);
    return $date !== $workDate ? $date . ' ' . $time : $time;
};
$pairingRoleLabel = static function (string $role, mixed $ordinal): string {
    $position = is_int($ordinal) && $ordinal > 0 ? ' ' . $ordinal : '';
    return match (strtoupper($role)) {
        'ENTRY' => 'Entrada' . $position, 'EXIT' => 'Salida' . $position, 'SURPLUS' => 'Marcación adicional',
        'UNMATCHED' => 'Marcación por revisar', default => 'Marcación registrada',
    };
};
$processingStatusLabel = static fn(string $status): string => match (strtoupper(trim($status))) {
    'REJECTED' => 'Rechazada',
    default => \App\Services\ChecadorPresentationFormatter::processingStatusLabel($status),
};
$segmentStatusLabel = static fn(string $status): string => match ($status) {
    'EXACT_PAIR' => 'Emparejamiento exacto',
    'PARTIAL_MISSING_IN' => 'Entrada no disponible',
    'PARTIAL_MISSING_OUT' => 'Salida no disponible',
    'AMBIGUOUS_PAIRING', 'AMBIGUOUS' => 'Requiere revisión por ambigüedad',
    'UNMATCHED_NO_PUNCHES' => 'Sin marcaciones emparejadas',
    'WORKPLACE_MISMATCH' => 'Localidad por revisar',
    'PENDING_SYNC_COMPLETION' => 'Sincronización pendiente',
    default => 'Estado de segmento no disponible',
};
$journeyDetails = [];
?>
<style>
    #container .table-responsive { overflow-x: auto; overflow-y: clip; }
    #container table > tbody > tr.selected > *,
    #container table.table > tbody > tr.selected > * *:not(.dropdown-menu):not(.dropdown-menu *) {
        box-shadow: none !important;
        background-color: inherit !important;
        color: inherit !important;
        -webkit-text-fill-color: inherit !important;
    }
    .modal-dialog-scrollable > form.modal-content { max-height: 100%; overflow: hidden; display: flex; flex-direction: column; }
    .modal-dialog-scrollable > form.modal-content > .modal-header,
    .modal-dialog-scrollable > form.modal-content > .modal-footer { flex-shrink: 0; }
    .modal-dialog-scrollable > form.modal-content > .modal-body { flex: 1 1 auto; min-height: 0; overflow-y: auto; overscroll-behavior: contain; }
    html[data-bs-theme="dark"] #container .btn-light,
    html[data-bs-theme="dark"] .modal .btn-light { background-color: var(--bs-tertiary-bg); border-color: var(--bs-border-color) !important; color: var(--bs-body-color) !important; }
    html[data-bs-theme="dark"] #container .btn-light:hover,
    html[data-bs-theme="dark"] .modal .btn-light:hover { background-color: var(--bs-secondary-bg); }
</style>

<div id="container" class="mt-3 mb-5">
    <header class="card border shadow-sm mb-3" aria-label="Resumen y navegación de jornadas laborales">
        <div class="card-body py-2 px-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div class="d-flex flex-wrap align-items-center gap-2 min-w-0">
                <div class="d-inline-flex align-items-center bg-body-tertiary border rounded-pill px-3 py-1 gap-2 small">
                    <i class="ti ti-calendar-event text-primary fs-4 flex-shrink-0" aria-hidden="true"></i>
                    <span class="text-body-secondary">Periodo consultado: <strong class="text-body"><?= $periodDisplayLabel !== '' ? $esc($periodDisplayLabel) : 'Selecciona hasta 31 días' ?></strong></span>
                </div>
                <?php if ($selectedWorkerLabel !== ''): ?>
                    <span class="badge rounded-pill bg-info text-white fw-semibold d-inline-flex align-items-center gap-1 px-3 py-2">
                        <i class="ti ti-user" aria-hidden="true"></i>
                        <span><?= $esc($selectedWorkerLabel) ?></span>
                    </span>
                <?php elseif (!empty($selectedWorkerId)): ?>
                    <span class="badge rounded-pill bg-info text-white fw-semibold d-inline-flex align-items-center gap-1 px-3 py-2">
                        <i class="ti ti-user" aria-hidden="true"></i>
                        <span>Colaborador filtrado</span>
                    </span>
                <?php endif; ?>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <?php if (!empty($selectedWorkerId)): ?>
                    <a href="/departamento-operativo/recursos-humanos/checador/asistencia" class="btn btn-sm btn-light border text-body fw-semibold">
                        <i class="ti ti-calendar-check me-1" aria-hidden="true"></i>Asistencia del día
                    </a>
                <?php endif; ?>
                <a href="/departamento-operativo/recursos-humanos/checador" class="btn btn-sm btn-light border text-body fw-semibold">
                    <i class="ti ti-arrow-left me-1" aria-hidden="true"></i>Volver a Checador
                </a>
                <button type="button" class="btn btn-sm bg-primary-subtle text-primary fw-semibold" id="journey-search-toggle" data-bs-toggle="modal" data-bs-target="#journey-search-modal" aria-controls="journey-search-modal" <?= empty($selectedWorkplaceId) ? 'disabled' : '' ?>><i class="ti ti-search me-1" aria-hidden="true"></i>Buscar</button>
            </div>
        </div>
    </header>
    <section class="card" aria-label="Resultados de jornadas laborales">
        <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
            <h4 class="card-title mb-0">Resultados de jornadas laborales</h4>
            <?php if (($state ?? '') === 'success'): ?>
                <?php $totalJourneysHeader = (int) (($journeyPagination['total_records'] ?? null) ?? count($journeyRows)); ?>
                <span class="small text-body-secondary"><?= $totalJourneysHeader ?> <?= $totalJourneysHeader === 1 ? 'jornada' : 'jornadas' ?></span>
            <?php endif; ?>
        </div>
        <div class="card-body">
            <?php if (($state ?? '') === 'persisted_read_contract_unavailable'): ?>
                <div class="alert alert-warning d-flex align-items-start gap-2 mb-0" role="status"><i class="ti ti-lock mt-1" aria-hidden="true"></i><span><?= $esc($stateMessage) ?></span></div>
            <?php elseif (in_array(($state ?? ''), ['filter_required', 'selection_required'], true)): ?>
                <div class="alert alert-info d-flex align-items-start gap-2 mb-0" role="status"><i class="ti ti-info-circle mt-1" aria-hidden="true"></i><span><?= $esc($stateMessage) ?></span></div>
            <?php elseif (($state ?? '') !== 'success'): ?>
                <div class="alert alert-warning d-flex align-items-start gap-2 mb-0" role="status"><i class="ti ti-alert-triangle mt-1" aria-hidden="true"></i><span><?= $esc(($stateMessage ?? '') !== '' ? $stateMessage : 'La lectura de la fuente no está disponible. No se confirma un resultado vacío.') ?></span></div>
            <?php elseif ($journeyRows === [] && $journeyErrors === [] && (int) ($excludedUnverifiedCount ?? 0) === 0 && trim((string) ($workerSearch ?? '')) === ''): ?>
                <div class="border rounded-3 py-4 px-3 text-center bg-body-tertiary" role="status">
                    <i class="ti ti-clock-off fs-2 text-body-secondary d-block mb-2" aria-hidden="true"></i>
                    <p class="fw-semibold text-body mb-1">Sin jornadas procesadas</p>
                    <p class="small text-body-secondary mb-3">
                        No existen jornadas procesadas para los filtros seleccionados.<?php if ($selectedWorkerLabel !== ''): ?> (<?= $esc($selectedWorkerLabel) ?>)<?php endif; ?>
                    </p>
                    <div class="d-flex flex-wrap justify-content-center gap-2">
                        <button type="button" class="btn btn-sm bg-primary-subtle text-primary fw-semibold" data-bs-toggle="modal" data-bs-target="#journey-search-modal" <?= empty($selectedWorkplaceId) ? 'disabled' : '' ?>>
                            <i class="ti ti-calendar-search me-1" aria-hidden="true"></i>Consultar otro periodo
                        </button>
                        <?php if (!empty($selectedWorkerId) && ($startDate ?? '') !== '' && ($endDate ?? '') !== ''): ?>
                            <form method="post" action="/departamento-operativo/recursos-humanos/checador/jornadas" class="m-0">
                                <input type="hidden" name="_csrf_token" value="<?= $esc(\App\Core\CsrfToken::token()) ?>">
                                <input type="hidden" name="workplace_id" value="<?= (int) ($selectedWorkplaceId ?? 0) ?>">
                                <input type="hidden" name="start_date" value="<?= $esc($startDate ?? '') ?>">
                                <input type="hidden" name="end_date" value="<?= $esc($endDate ?? '') ?>">
                                <button type="submit" class="btn btn-sm btn-light border text-body fw-semibold">
                                    <i class="ti ti-users me-1" aria-hidden="true"></i>Ver todas las jornadas del periodo
                                </button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            <?php else: ?>
                <?php if ((int) ($excludedUnverifiedCount ?? 0) > 0): ?><div class="alert alert-warning" role="status">Hay <?= (int) $excludedUnverifiedCount ?> registros cuyo alcance o integridad no pudo verificarse. No se muestran como resultados confirmados.</div><?php endif; ?>
                <?php if ($journeyRows === []): ?><p class="text-body-secondary" role="status">No hay resultados verificables para mostrar con los filtros seleccionados.</p><?php endif; ?>
                <?php if ($journeyRows !== [] || (($state ?? '') === 'success' && trim((string) ($workerSearch ?? '')) !== '')): ?>
                <?php $pager = is_array($journeyPagination ?? null) ? $journeyPagination : []; $pageNow = max(1, (int) ($pager['page'] ?? 1)); $pageCount = max(1, (int) ($pager['total_pages'] ?? 1)); $perPageValue = (int) ($pager['per_page'] ?? 25); $perPageNow = in_array($perPageValue, [25, 50, 75, 100], true) ? $perPageValue : 25; ?>
                <div class="datatables">
                    <form method="post" action="/departamento-operativo/recursos-humanos/checador/jornadas" class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3" data-journey-server-filter>
                        <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars(\App\Core\CsrfToken::token(), ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="workplace_id" value="<?= (int) ($selectedWorkplaceId ?? 0) ?>">
                        <input type="hidden" name="start_date" value="<?= $esc($startDate ?? '') ?>">
                        <input type="hidden" name="end_date" value="<?= $esc($endDate ?? '') ?>">
                        <?php if (!empty($selectedWorkerId)): ?><input type="hidden" name="worker_id" value="<?= (int) $selectedWorkerId ?>"><?php endif; ?>
                        <div class="d-flex align-items-center gap-2 small">
                            <label for="journey-page-size" class="text-body-secondary mb-0">Mostrar</label>
                            <select id="journey-page-size" class="form-select form-select-sm w-auto" name="per_page" data-journey-page-size><?php foreach ([25, 50, 75, 100] as $size): ?><option value="<?= $size ?>" <?= $perPageNow === $size ? 'selected' : '' ?>><?= $size ?></option><?php endforeach; ?></select>
                            <span class="text-body-secondary">registros</span>
                        </div>
                        <div class="d-flex flex-wrap align-items-center gap-2 ms-md-auto">
                            <label for="journey-worker-search" class="small text-body-secondary mb-0">Buscar:</label>
                            <input id="journey-worker-search" class="form-control form-control-sm w-auto" type="search" name="worker_search" value="<?= $esc($workerSearch ?? '') ?>" maxlength="120" placeholder="Nombre o número">
                            <button type="submit" class="btn btn-sm bg-primary-subtle text-primary fw-semibold"><i class="ti ti-search me-1" aria-hidden="true"></i>Filtrar</button>
                        </div>
                    </form>
                <div class="table-responsive overflow-x-auto overflow-y-hidden pb-4">
                    <table id="journey-results-table" class="table table-striped table-bordered table-hover mb-0 align-middle w-100 portal-table" data-checador-journeys data-portal-table-selection="false">
                        <caption class="visually-hidden">Resultados de Jornada por trabajador</caption>
                        <thead><tr><th scope="col">Colaborador</th><th scope="col" class="text-nowrap">Fecha</th><th scope="col">Estación</th><th scope="col">Horario</th><th scope="col" class="text-nowrap text-center">Entrada 1</th><th scope="col" class="text-nowrap text-center">Salida 1</th><th scope="col" class="text-nowrap text-center">Entrada 2</th><th scope="col" class="text-nowrap text-center">Salida 2</th><th scope="col">Tiempo trabajado</th><th scope="col">Estado</th><th scope="col" class="text-center text-nowrap"><a class="text-muted"><i class="ti ti-dots-vertical fs-6" aria-hidden="true"></i></a><span class="visually-hidden">Acciones</span></th></tr></thead>
                        <tbody>
                        <?php foreach ($journeyRows as $journeyKey => $journey): ?>
                            <?php
                            if (!is_array($journey)) continue;
                            $journeyId = (int) ($journey['id'] ?? $journeyKey);
                            $workerId = (int) ($journey['worker_id'] ?? 0);
                            $context = is_array($journey['context'] ?? null) ? $journey['context'] : [];
                            $schedule = is_array($journey['schedule'] ?? null) ? $journey['schedule'] : [];
                            $calculation = is_array($journey['calculation'] ?? null) ? $journey['calculation'] : [];
                            $pairing = is_array($journey['pairing'] ?? null) ? $journey['pairing'] : [];
                            $provenance = is_array($journey['provenance'] ?? null) ? $journey['provenance'] : [];
                            $source = is_array($journey['source_evidence'] ?? null) ? $journey['source_evidence'] : [];
                            $auditEvents = is_array($journey['persisted_pairing_events'] ?? null)
                                ? $journey['persisted_pairing_events']
                                : (is_array($journey['evaluated_raw_events'] ?? null) ? $journey['evaluated_raw_events'] : []);
                            $eventCount = $journey['evaluated_raw_event_count'] ?? null;
                            $eventsComplete = false;
                            $segments = is_array($pairing['segments'] ?? null) ? $pairing['segments'] : [];
                            $additionalSegments = array_values(array_filter($segments, static fn(mixed $segment): bool => is_array($segment) && is_int($segment['ordinal'] ?? null) && $segment['ordinal'] >= 3));
                            $seconds = (is_int($calculation['segundos_trabajados_totales'] ?? null)
                                && $calculation['segundos_trabajados_totales'] >= 0)
                                ? $calculation['segundos_trabajados_totales'] : null;
                            $duration = $formatDuration($seconds);
                            $scheduledDuration = $formatDuration($calculation['segundos_programados_totales'] ?? null);
                            $scheduleLabel = match ((string) ($schedule['estado_jornada'] ?? '')) {
                                'SCHEDULED' => 'Horario asignado', 'DAY_OFF' => 'Descanso programado', 'UNSCHEDULED' => 'Sin horario asignado',
                                'NEEDS_REVIEW', 'UNKNOWN' => 'Horario por revisar', default => 'Horario no disponible',
                            };
                            $startUtc = trim((string) ($schedule['scheduled_start_utc'] ?? ''));
                            $endUtc = trim((string) ($schedule['scheduled_end_utc'] ?? ''));
                            $workDate = (string) ($context['fecha_local'] ?? $selectedDate ?? '');
                            $timezoneSnapshot = is_string($context['timezone'] ?? null) ? $context['timezone'] : null;
                            $scheduleSummary = $localScheduleSummary($startUtc, $endUtc, $workDate, $timezoneSnapshot)
                                ?? ($startUtc !== '' && $endUtc !== '' ? 'Horario local no disponible' : $scheduleLabel);
                            $operationalStatus = $operationalStatusLabel($journey);
                            $operationalStatusCode = \App\Services\ChecadorAttendanceProjection::persistedJourneyStatus($journey);
                            $provisionalEvaluation = in_array($operationalStatusCode, [
                                'incomplete', 'calculation_pending', 'pending_review', 'classification_pending', 'journey_not_evaluated',
                            ], true);
                            $p1Status = strtoupper(trim((string) ($journey['p1_status'] ?? '')));
                            $p2Status = strtoupper(trim((string) ($journey['p2_status'] ?? '')));
                            $firstSegmentMissingExit = false;
                            foreach ($segments as $segment) {
                                if (is_array($segment) && (int) ($segment['ordinal'] ?? 0) === 1
                                    && strtoupper(trim((string) ($segment['status'] ?? ''))) === 'PARTIAL_MISSING_OUT') {
                                    $firstSegmentMissingExit = true;
                                    break;
                                }
                            }
                            $hasEntryOne = false;
                            $hasExitOne = false;
                            $hasUnclassifiedEvent = false;
                            foreach ($auditEvents as $event) {
                                if (!is_array($event)) continue;
                                $role = strtoupper(trim((string) ($event['pairing_role'] ?? '')));
                                $ordinal = (int) ($event['segment_ordinal'] ?? 0);
                                if ($role === 'ENTRY' && $ordinal === 1) $hasEntryOne = true;
                                if ($role === 'EXIT' && $ordinal === 1) $hasExitOne = true;
                                if ($role === '') $hasUnclassifiedEvent = true;
                            }
                            if ($operationalStatusCode === 'incomplete'
                                && $p1Status === 'PENDING_SYNC_COMPLETION'
                                && $p2Status === 'PENDING_SYNC'
                                && $firstSegmentMissingExit && $hasEntryOne && !$hasExitOne && !$hasUnclassifiedEvent) {
                                $operationalStatus = 'Salida pendiente';
                            }
                            $statusPresentation = $operationalStatusPresentation($operationalStatus);
                            $slotTimes = [
                                'entry1' => $persistedSlotTime($auditEvents, 'ENTRY', 1, $workDate),
                                'exit1' => $persistedSlotTime($auditEvents, 'EXIT', 1, $workDate),
                                'entry2' => $persistedSlotTime($auditEvents, 'ENTRY', 2, $workDate),
                                'exit2' => $persistedSlotTime($auditEvents, 'EXIT', 2, $workDate),
                            ];
                            $workerName = $workerNames[$workerId] ?? (trim((string) ($journey['worker_name'] ?? '')) ?: 'Nombre no disponible');
                            $calculationSegments = is_array($calculation['segments'] ?? null) ? $calculation['segments'] : [];
                            $schedulePeriods = $schedulePeriodsForDisplay($schedule['payload_segmentos_json'] ?? null, $calculationSegments, $workDate);
                            $journeyDetails[$journeyId] = compact('journeyId', 'workerId', 'workerName', 'journey', 'context', 'schedule', 'calculation', 'pairing', 'provenance', 'source', 'auditEvents', 'eventCount', 'eventsComplete', 'segments', 'additionalSegments', 'calculationSegments', 'schedulePeriods', 'slotTimes', 'seconds', 'duration', 'scheduledDuration', 'scheduleLabel', 'scheduleSummary', 'workDate', 'operationalStatus', 'statusPresentation', 'operationalStatusCode', 'provisionalEvaluation');
                            ?>
                            <tr data-journey-row data-worker-id="<?= $workerId ?>" data-work-date="<?= $esc($workDate) ?>">
                                <th scope="row"><?= $esc($workerName) ?></th>
                                <td><?= $esc($workDate !== '' ? $workDate : 'No disponible') ?></td>
                                <td><?= $esc(($selectedWorkplaceName ?? '') !== '' ? $selectedWorkplaceName : 'No disponible') ?></td>
                                <td><?= $esc($scheduleSummary) ?></td>
                                <?php foreach (['entry1', 'exit1', 'entry2', 'exit2'] as $slotKey): ?><td class="text-center text-nowrap fw-semibold"><?= $esc($slotTimes[$slotKey]) ?></td><?php endforeach; ?>
                                <td><strong><?= $esc($duration) ?></strong><span class="d-block small text-body-secondary">Programado: <?= $esc($scheduledDuration) ?></span></td>
                                <td><span class="badge checador-attendance-status-badge journey-status-badge rounded-pill fw-semibold d-inline-flex align-items-center gap-1 <?= $esc($statusPresentation[1]) ?>"><i class="ti <?= $esc($statusPresentation[2]) ?>" aria-hidden="true"></i><?= $esc($operationalStatus) ?></span><?php if ($provisionalEvaluation): ?><span class="d-block small text-body-secondary mt-1">Evaluación provisional</span><?php endif; ?></td>
                                <td class="text-center text-nowrap"><div class="dropdown dropstart">
                                    <a class="pointer" role="button" data-bs-toggle="dropdown" aria-expanded="false" aria-haspopup="true" aria-label="Acciones para <?= $esc($workerName) ?>" title="Acciones de la jornada"><i class="ti ti-dots-vertical fs-5" aria-hidden="true"></i></a>
                                    <div class="dropdown-menu"><button type="button" class="dropdown-item pointer" data-bs-toggle="modal" data-bs-target="#journey-detail-<?= $journeyId ?>"><i class="ti ti-eye me-1" aria-hidden="true"></i> Ver detalle</button></div>
                                </div></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php foreach ($journeyErrors as $workerId => $errorKind): ?>
                    <div class="alert alert-warning mt-3 d-flex align-items-start gap-2" role="status"><i class="ti ti-alert-triangle mt-1" aria-hidden="true"></i><span>Personal <?= (int) $workerId ?>: el resultado de Jornada no está disponible; no se presenta como cero horas.</span></div>
                <?php endforeach; ?>
                    <div class="row align-items-center mt-3"><div class="col-md-6 small text-body-secondary" role="status">Mostrando <?= $journeyRows !== [] ? (($pageNow - 1) * $perPageNow + 1) : 0 ?> a <?= min($pageNow * $perPageNow, (int) ($pager['total_records'] ?? 0)) ?> de <?= (int) ($pager['total_records'] ?? 0) ?> jornadas</div><div class="col-md-6">
                        <?php $pageQuery = ['workplace_id' => (int) ($selectedWorkplaceId ?? 0), 'start_date' => (string) ($startDate ?? ''), 'end_date' => (string) ($endDate ?? ''), 'per_page' => $perPageNow]; if (!empty($selectedWorkerId)) $pageQuery['worker_id'] = (int) $selectedWorkerId; if (trim((string) ($workerSearch ?? '')) !== '') $pageQuery['worker_search'] = (string) $workerSearch; ?>
                        <?php if ($pageCount > 1): ?><nav aria-label="Paginación de jornadas"><ul class="pagination justify-content-md-end mt-2 mt-md-0 mb-0"><?php for ($pageNumber = 1; $pageNumber <= $pageCount; $pageNumber++): ?><li class="page-item <?= $pageNumber === $pageNow ? 'active' : '' ?>"><form method="post" action="/departamento-operativo/recursos-humanos/checador/jornadas" class="m-0"><input type="hidden" name="_csrf_token" value="<?= $esc(\App\Core\CsrfToken::token()) ?>"><?php foreach ($pageQuery + ['page' => $pageNumber] as $key => $value): ?><input type="hidden" name="<?= $esc($key) ?>" value="<?= $esc($value) ?>"><?php endforeach; ?><button class="page-link" type="submit" <?= $pageNumber === $pageNow ? 'aria-current="page"' : '' ?>><?= $pageNumber ?></button></form></li><?php endfor; ?></ul></nav><?php endif; ?>
                    </div></div>
                </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </section>
</div>

<div class="modal fade" id="journey-search-modal" tabindex="-1" aria-labelledby="journey-search-title" aria-hidden="true" data-journey-search-modal>
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form class="modal-content" method="post" action="/departamento-operativo/recursos-humanos/checador/jornadas" data-journey-filter-form>
            <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars(\App\Core\CsrfToken::token(), ENT_QUOTES, 'UTF-8') ?>">
            <div class="modal-header bg-primary"><h5 class="modal-title text-white" id="journey-search-title"><i class="ti ti-search me-2" aria-hidden="true"></i>Buscar jornadas laborales</h5><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button></div>
            <div class="modal-body">
                <p class="small text-body-secondary">Selecciona un periodo de hasta 31 días para consultar las jornadas laborales.</p>
                <?php $authorizedWorkplaces = is_array($workplaces ?? null) ? $workplaces : []; ?>
                <?php if (count($authorizedWorkplaces) > 1): ?><div class="mb-3"><label for="journey-filter-workplace" class="form-label fw-semibold">Estación</label><select id="journey-filter-workplace" name="workplace_id" class="form-select" required><?php foreach ($authorizedWorkplaces as $workplace): if (!is_array($workplace) || (int) ($workplace['id'] ?? 0) < 1) continue; ?><option value="<?= (int) $workplace['id'] ?>" <?= (int) $workplace['id'] === (int) ($selectedWorkplaceId ?? 0) ? 'selected' : '' ?>><?= $esc($workplace['nombre'] ?? 'Estación autorizada') ?></option><?php endforeach; ?></select></div><?php else: ?><input type="hidden" name="workplace_id" value="<?= (int) ($selectedWorkplaceId ?? 0) ?>"><?php endif; ?>
                <div class="mb-3"><label for="journey-filter-worker" class="form-label fw-semibold">Trabajador</label><div class="select2-modal-field w-100"><select id="journey-filter-worker" name="worker_id" class="form-select w-100" data-journey-worker-select><option value="">Todos</option><?php foreach (is_array($workerSelectOptions ?? null) ? $workerSelectOptions : [] as $workerOption): if (!is_array($workerOption)) continue; $optionWorkerId = (int) ($workerOption['worker_id'] ?? 0); $optionName = trim((string) ($workerOption['full_name'] ?? '')); $employeeNumber = trim((string) ($workerOption['employee_number'] ?? '')); if ($optionWorkerId <= 0 || $optionName === '') continue; ?><option value="<?= $optionWorkerId ?>" <?= $optionWorkerId === (int) ($selectedWorkerId ?? 0) ? 'selected' : '' ?>><?= $esc($optionName . ($employeeNumber !== '' && $employeeNumber !== '0' ? ' · ' . $employeeNumber : '')) ?></option><?php endforeach; ?></select></div><?php if (trim((string) ($workerOptionsMessage ?? '')) !== ''): ?><p class="form-text mb-0" data-journey-worker-roster-status><?= $esc($workerOptionsMessage) ?></p><?php endif; ?></div>
                <div class="row g-3"><div class="col-md-6"><label for="journey-filter-start" class="form-label fw-semibold">Fecha inicial</label><input type="date" id="journey-filter-start" name="start_date" value="<?= $esc($startDate ?? '') ?>" class="form-control" required data-journey-date-start></div><div class="col-md-6"><label for="journey-filter-end" class="form-label fw-semibold">Fecha final</label><input type="date" id="journey-filter-end" name="end_date" value="<?= $esc($endDate ?? '') ?>" class="form-control" required data-journey-date-end></div></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn bg-danger-subtle text-danger me-auto" data-bs-dismiss="modal"><i class="ti ti-x me-1" aria-hidden="true"></i>Cancelar</button>
                <button type="reset" class="btn btn-light border text-body fw-semibold"><i class="ti ti-eraser me-1" aria-hidden="true"></i>Limpiar</button>
                <button type="submit" class="btn btn-primary fw-semibold"><i class="ti ti-search me-1" aria-hidden="true"></i>Buscar</button>
            </div>
        </form>
    </div>
</div>

<?php foreach ($journeyDetails as $journeyDetail): extract($journeyDetail, EXTR_OVERWRITE); ?>
<div class="modal fade" id="journey-detail-<?= (int) $journeyId ?>" tabindex="-1" aria-labelledby="journey-detail-title-<?= (int) $journeyId ?>" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-xl"><div class="modal-content">
        <div class="modal-header bg-primary">
            <div>
                <h5 class="modal-title text-white mb-0" id="journey-detail-title-<?= (int) $journeyId ?>"><i class="ti ti-eye me-2" aria-hidden="true"></i><?= $esc($workerName) ?></h5>
                <p class="small text-white opacity-75 mb-0">Detalle de jornada · <?= $esc($workDate !== '' ? $naturalDate($workDate) : 'Fecha no disponible') ?></p>
            </div>
            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
        </div>
        <div class="modal-body">
            <div class="bg-body-tertiary border rounded-3 p-3 mb-3">
                <div class="row g-3">
                    <div class="col-sm-6 col-lg-4"><span class="small text-body-secondary d-block">Colaborador</span><strong><?= $esc($workerName) ?></strong></div>
                    <div class="col-sm-6 col-lg-4"><span class="small text-body-secondary d-block">Fecha laboral</span><strong><?= $esc($workDate !== '' ? $naturalDate($workDate) : 'No disponible') ?></strong></div>
                    <div class="col-sm-6 col-lg-4"><span class="small text-body-secondary d-block">Horario</span><strong><?= $esc($scheduleSummary) ?></strong></div>
                </div>
            </div>
            <section class="mb-4" aria-labelledby="journey-schedule-title-<?= (int) $journeyId ?>">
                <h4 class="h6" id="journey-schedule-title-<?= (int) $journeyId ?>">Horario asignado</h4>
                <?php if ($schedulePeriods !== []): ?>
                    <div class="table-responsive"><table class="table table-sm table-bordered align-middle mb-0" data-portal-table-selection="false"><thead><tr><th scope="col">Periodo</th><th scope="col">Inicio</th><th scope="col">Fin</th><th scope="col">Duración programada</th></tr></thead><tbody>
                        <?php foreach ($schedulePeriods as $period): ?><tr><th scope="row"><?= $esc($period['type_label']) ?><?php if (count($schedulePeriods) > 1): ?><span class="d-block small text-body-secondary">Periodo <?= (int) $period['ordinal'] ?></span><?php endif; ?></th><td class="text-nowrap"><?= $esc($period['start']) ?></td><td class="text-nowrap"><?= $esc($period['end']) ?></td><td><?= $esc($period['duration']) ?></td></tr><?php endforeach; ?>
                    </tbody></table></div>
                <?php else: ?><p class="text-body-secondary mb-0"><?= $esc($scheduleSummary) ?> <span class="small">· <?= $esc($scheduleLabel) ?></span></p><?php endif; ?>
            </section>
            <section class="mb-3" aria-labelledby="journey-detail-status-<?= (int) $journeyId ?>"><h4 class="h6" id="journey-detail-status-<?= (int) $journeyId ?>">Estado de asistencia</h4><span class="badge checador-attendance-status-badge journey-status-badge rounded-pill fw-semibold d-inline-flex align-items-center gap-1 <?= $esc($statusPresentation[1]) ?>"><i class="ti <?= $esc($statusPresentation[2]) ?>" aria-hidden="true"></i><?= $esc($operationalStatus) ?></span><?php if ($provisionalEvaluation): ?><span class="badge bg-info-subtle border border-info-subtle text-body-emphasis ms-2" role="status">Evaluación provisional</span><?php endif; ?></section>
            <h4 class="h6">Resumen de la jornada</h4>
            <div class="table-responsive mb-4"><table class="table table-sm table-striped table-bordered align-middle mb-0" data-portal-table-selection="false"><thead><tr><th scope="col">Entrada 1</th><th scope="col">Salida 1</th><th scope="col">Entrada 2</th><th scope="col">Salida 2</th></tr></thead><tbody><tr><?php foreach (['entry1' => 'entry1', 'exit1' => 'exit1', 'entry2' => 'entry2', 'exit2' => 'exit2'] as $slotKey): ?><td class="text-nowrap fw-semibold"><?= $esc($slotTimes[$slotKey] ?? '—') ?></td><?php endforeach; ?></tr></tbody></table></div>
            <div class="row g-3 mb-4"><div class="col-sm-6"><div class="bg-body-tertiary border rounded-3 p-3"><span class="small text-body-secondary d-block">Tiempo programado</span><strong><?= $esc($scheduledDuration) ?></strong></div></div><div class="col-sm-6"><div class="bg-primary-subtle border border-primary-subtle rounded-3 p-3"><span class="small text-primary d-block">Tiempo trabajado</span><strong class="text-primary"><?= $esc($duration) ?></strong></div></div></div>
            <h4 class="h6">Marcaciones de la jornada (<?= count($auditEvents) ?>)</h4>
            <p class="small text-muted">La consulta puede no incluir todas las marcaciones del día.</p>
            <?php if ($auditEvents === []): ?><p class="text-muted">No hay marcaciones disponibles para esta jornada.</p><?php else: ?>
                <?php usort($auditEvents, static fn(array $left, array $right): int => strcmp((string) ($left['ocurrido_at_utc'] ?? ''), (string) ($right['ocurrido_at_utc'] ?? ''))); ?>
                <div class="table-responsive mb-4"><table class="table table-sm table-striped table-bordered align-middle" data-portal-table-selection="false"><thead><tr><th>Hora local</th><th>Tipo de marcación</th><th>Recepción</th></tr></thead><tbody>
                    <?php foreach ($auditEvents as $event): if (!is_array($event)) continue; $local = is_array($event['local_time'] ?? null) ? $event['local_time'] : []; $localDate = trim((string) ($local['date'] ?? '')); $localClock = trim((string) ($local['time_seconds'] ?? $local['time'] ?? '')); $eventOrdinal = is_int($event['segment_ordinal'] ?? null) ? $event['segment_ordinal'] : null; ?><tr><td class="text-nowrap fw-semibold"><?= $esc($localClock !== '' ? $localClock : 'Hora local no disponible') ?><?php if ($localDate !== '' && $localDate !== $workDate): ?><span class="d-block small text-muted"><?= $esc($localDate) ?></span><?php endif; ?></td><td><?= $esc($pairingRoleLabel((string) ($event['pairing_role'] ?? ''), $eventOrdinal)) ?></td><td><?= $esc($processingStatusLabel((string) ($event['processing_status'] ?? ''))) ?></td></tr><?php endforeach; ?>
                </tbody></table></div>
            <?php endif; ?>
            <?php
            $pairingHistoryRows = is_array($journey['pairing_history'] ?? null) ? $journey['pairing_history'] : [];
            $calculationHistoryRows = is_array($journey['calculation_history'] ?? null) ? $journey['calculation_history'] : [];
            $pairingRevisionNumbers = [];
            foreach ($pairingHistoryRows as $pairingRevision) {
                if (is_array($pairingRevision) && (int) ($pairingRevision['id'] ?? 0) > 0) {
                    $pairingRevisionNumbers[(int) $pairingRevision['id']] = (int) ($pairingRevision['revision_numero'] ?? 0);
                }
            }
            ?>
            <details class="mb-4" id="journey-evaluation-history-<?= (int) $journeyId ?>">
                <summary class="fw-semibold">Historial de evaluaciones (<?= count($pairingHistoryRows) + count($calculationHistoryRows) ?>)</summary>
                <?php foreach ([
                    ['label' => 'Evaluación de marcaciones', 'stage' => 'pairing', 'rows' => $pairingHistoryRows, 'status_key' => 'estado_pareo'],
                    ['label' => 'Evaluación de tiempo', 'stage' => 'calculation', 'rows' => $calculationHistoryRows, 'status_key' => 'estado_calculo'],
                ] as $historyGroup): ?>
                    <h5 class="h6 mt-3"><?= $esc($historyGroup['label']) ?></h5>
                    <?php if ($historyGroup['rows'] === []): ?><p class="small text-body-secondary">No hay evaluaciones disponibles en este apartado.</p><?php else: ?>
                        <div class="table-responsive"><table class="table table-sm table-bordered align-middle" data-portal-table-selection="false"><thead><tr><th scope="col">Evaluación</th><th scope="col">Fecha y hora local</th><th scope="col">Resultado</th><?php if ($historyGroup['stage'] === 'calculation'): ?><th scope="col">Vinculada a</th><?php endif; ?><th scope="col">Vigencia</th></tr></thead><tbody>
                            <?php foreach ($historyGroup['rows'] as $historyRow): if (!is_array($historyRow)) continue; $isCurrentHistoryRow = $historyGroup['stage'] === 'pairing'
                                ? (int) ($historyRow['id'] ?? 0) === (int) ($pairing['id'] ?? 0)
                                : (int) ($historyRow['id'] ?? 0) === (int) ($calculation['id'] ?? 0); $historyTimestamp = $localDateTimeLabel($historyRow['creado_at_utc'] ?? null, $timezoneSnapshot); $historyLinkedPairingId = (int) ($historyRow['id_pareo_jornada'] ?? 0); ?>
                                <tr>
                                    <th scope="row">#<?= (int) ($historyRow['revision_numero'] ?? 0) ?></th>
                                    <td><?= $esc($historyTimestamp) ?></td>
                                    <td><?= $esc($evaluationResultLabel($historyRow[$historyGroup['status_key']] ?? null, $historyGroup['stage'])) ?></td>
                                    <?php if ($historyGroup['stage'] === 'calculation'): ?><td><?= isset($pairingRevisionNumbers[$historyLinkedPairingId]) && $historyLinkedPairingId > 0 ? 'Evaluación de marcaciones #' . $pairingRevisionNumbers[$historyLinkedPairingId] : 'Vinculación no disponible' ?></td><?php endif; ?>
                                    <td><span class="badge <?= $isCurrentHistoryRow ? 'bg-success-subtle text-success-emphasis' : 'bg-body-secondary text-body-emphasis' ?>"><?= $isCurrentHistoryRow ? 'Vigente' : 'Histórica' ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody></table></div>
                    <?php endif; ?>
                <?php endforeach; ?>
            </details>
            <details id="journey-audit-detail-<?= (int) $journeyId ?>">
                <summary class="fw-semibold">Diagnóstico técnico</summary>
                <p class="small text-muted mt-2">La información y las conclusiones se presentan tal como fueron recibidas; Portal3 no recalcula pareos ni horas. Nunca se activa automáticamente una FALTA en esta pantalla.</p>
                <dl class="row small mt-3 mb-3">
                    <dt class="col-sm-4">Identificador del colaborador</dt><dd class="col-sm-8"><?= isset($context['id_personal']) ? (int) $context['id_personal'] : 'No disponible' ?></dd>
                    <dt class="col-sm-4">Identificador de estación de trabajo</dt><dd class="col-sm-8"><?= isset($context['id_estacion']) ? (int) $context['id_estacion'] : 'No disponible' ?></dd>
                    <dt class="col-sm-4">Fecha laboral</dt><dd class="col-sm-8"><?= $esc($context['fecha_local'] ?? 'No disponible') ?></dd>
                    <dt class="col-sm-4">Zona horaria laboral</dt><dd class="col-sm-8"><?= $esc($context['timezone'] ?? 'No disponible') ?></dd>
                    <dt class="col-sm-4">Clave original de horario</dt><dd class="col-sm-8"><?= $esc($schedule['estado_jornada'] ?? 'No disponible') ?></dd>
                    <dt class="col-sm-4">ID de Jornada</dt><dd class="col-sm-8"><?= (int) $journeyId ?></dd>
                    <dt class="col-sm-4">Estado original de la Jornada</dt><dd class="col-sm-8 text-break"><?= $esc($journey['journey_status'] ?? 'No disponible') ?></dd>
                    <dt class="col-sm-4">Estado original de marcaciones (P1)</dt><dd class="col-sm-8 text-break"><?= $esc($pairing['estado_pareo'] ?? 'No disponible') ?></dd>
                    <dt class="col-sm-4">Estado original de completitud (L2)</dt><dd class="col-sm-8"><?= $esc($provenance['l2_status_persisted'] ?? 'No disponible') ?> · no verificado de forma independiente</dd>
                    <dt class="col-sm-4">Estado de vigencia de marcaciones</dt><dd class="col-sm-8"><?= $esc($journey['pairing_current_status'] ?? 'No disponible') ?></dd>
                    <dt class="col-sm-4">Versión original del algoritmo de marcaciones</dt><dd class="col-sm-8"><?= $esc($provenance['p1_algorithm_version'] ?? $pairing['version_algoritmo'] ?? 'No disponible') ?></dd>
                    <dt class="col-sm-4">Número de evaluación de marcaciones</dt><dd class="col-sm-8"><?= isset($pairing['revision_numero']) ? (int) $pairing['revision_numero'] : 'No aplica' ?></dd>
                    <dt class="col-sm-4">Fecha de evaluación de marcaciones (UTC)</dt><dd class="col-sm-8"><?= $esc($provenance['p1_created_at_utc'] ?? 'No disponible') ?></dd>
                    <dt class="col-sm-4">Versión original del algoritmo de tiempo</dt><dd class="col-sm-8"><?= $esc($provenance['p2_algorithm_version'] ?? $calculation['version_algoritmo_calculo'] ?? 'No disponible') ?></dd>
                    <dt class="col-sm-4">Número de evaluación de tiempo</dt><dd class="col-sm-8"><?= isset($calculation['revision_numero']) ? (int) $calculation['revision_numero'] : 'No aplica' ?></dd>
                    <dt class="col-sm-4">Identificador de evaluación de marcaciones vinculada (P1)</dt><dd class="col-sm-8"><?= isset($calculation['id_pareo_jornada']) ? (int) $calculation['id_pareo_jornada'] : 'No disponible' ?></dd>
                    <dt class="col-sm-4">Fecha de evaluación de tiempo (UTC)</dt><dd class="col-sm-8"><?= $esc($provenance['p2_created_at_utc'] ?? 'No disponible') ?></dd>
                    <dt class="col-sm-4">Estado original de evaluación de tiempo</dt><dd class="col-sm-8 text-break"><?= $esc($calculation['estado_calculo'] ?? 'No disponible') ?></dd>
                    <dt class="col-sm-4">Tiempo programado original (segundos)</dt><dd class="col-sm-8"><?= ($calculation['segundos_programados_totales'] ?? null) === null ? 'No disponible' : (int) $calculation['segundos_programados_totales'] ?></dd>
                    <dt class="col-sm-4">Tiempo trabajado original (segundos)</dt><dd class="col-sm-8"><?= ($calculation['segundos_trabajados_totales'] ?? null) === null ? 'No disponible' : (int) $calculation['segundos_trabajados_totales'] ?></dd>
                    <dt class="col-sm-4">Candidatos fuera de horario (segundos)</dt><dd class="col-sm-8"><?= ($calculation['segundos_candidatos_fuera_horario'] ?? null) === null ? 'No disponible' : (int) $calculation['segundos_candidatos_fuera_horario'] ?></dd>
                    <dt class="col-sm-4">Horario original (UTC)</dt><dd class="col-sm-8 text-break"><?= $esc($schedule['scheduled_start_utc'] ?? 'No disponible') ?> – <?= $esc($schedule['scheduled_end_utc'] ?? 'No disponible') ?></dd>
                    <dt class="col-sm-4">Datos originales del horario</dt><dd class="col-sm-8"><div class="small text-break mb-0" style="white-space:pre-wrap;overflow-wrap:anywhere"><?= $esc($schedule['payload_segmentos_json'] ?? 'No disponible') ?></div></dd>
                </dl>
                <h4 class="h6">Periodos de asistencia registrados (P1) (<?= count($segments) ?>)</h4>
                <?php if ($segments === []): ?><p class="text-muted">No hay periodos de asistencia disponibles para la evaluación seleccionada.</p><?php else: ?><div class="table-responsive"><table class="table table-sm table-bordered align-middle" data-portal-table-selection="false"><thead><tr><th>Número de periodo</th><th>Resultado original</th><th>Fecha de registro (UTC)</th></tr></thead><tbody><?php foreach ($segments as $segment): if (!is_array($segment)) continue; ?><tr><td><?= (int) ($segment['ordinal'] ?? 0) ?></td><td><?= $esc($segment['status'] ?? 'No disponible') ?></td><td><?= $esc($segment['created_at_utc'] ?? 'No disponible') ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
                <?php if ($additionalSegments !== []): ?><p class="small text-muted">Periodos adicionales registrados: <?= count($additionalSegments) ?> (ordinal 3 o posterior).</p><?php endif; ?>
                <h4 class="h6 mt-3">Resultados por periodo de trabajo (P2) (<?= count($calculationSegments) ?>)</h4>
                <?php if ($calculationSegments === []): ?><p class="text-muted">No hay resultados por periodo disponibles para esta evaluación.</p><?php else: ?><div class="table-responsive"><table class="table table-sm table-bordered align-middle" data-portal-table-selection="false"><thead><tr><th>Número de periodo</th><th>Tipo de periodo</th><th>Resultado original</th><th>Tiempo programado (segundos)</th><th>Tiempo trabajado (segundos)</th><th>Diferencia respecto a la hora de entrada (segundos)</th><th>Diferencia respecto a la hora de salida (segundos)</th><th>Candidatos fuera de horario (segundos)</th></tr></thead><tbody><?php foreach ($calculationSegments as $segment): if (!is_array($segment)) continue; ?><tr><td><?= (int) ($segment['ordinal_segmento'] ?? 0) ?></td><td><?= $esc($segment['tipo_segmento'] ?? 'No disponible') ?></td><td><?= $esc($segment['estado_segmento'] ?? 'No disponible') ?></td><?php foreach (['segundos_programados', 'segundos_trabajados', 'delta_llegada_segundos', 'delta_salida_segundos', 'segundos_candidatos_fuera_horario'] as $secondsField): ?><td><?= !array_key_exists($secondsField, $segment) || $segment[$secondsField] === null ? 'No disponible' : (int) $segment[$secondsField] ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
                <details class="mt-3" id="journey-revision-history-<?= (int) $journeyId ?>"><summary>Historial original de evaluaciones (<?= count($journey['pairing_history'] ?? []) + count($journey['calculation_history'] ?? []) ?>)</summary>
                    <?php foreach (['P1' => ($journey['pairing_history'] ?? []), 'P2' => ($journey['calculation_history'] ?? [])] as $revisionKind => $revisionRows): ?>
                        <h4 class="h6 mt-3"><?= $revisionKind === 'P1' ? 'Evaluaciones originales de marcaciones (P1)' : 'Evaluaciones originales de tiempo (P2)' ?></h4>
                        <?php if ($revisionRows === []): ?><p class="text-muted">No hay revisiones persistidas para este resultado.</p><?php else: ?>
                            <div class="table-responsive"><table class="table table-sm table-bordered align-middle" data-portal-table-selection="false">
                                <thead><tr><th>Número de evaluación</th><th>Vigencia</th><?php if ($revisionKind === 'P2'): ?><th>Identificador de evaluación de marcaciones vinculada (P1)</th><?php endif; ?><th>Estado original</th><th>Versión del algoritmo</th><th>Fecha y hora UTC</th><th>Sello de ejecución</th></tr></thead>
                                <tbody><?php foreach ($revisionRows as $revision): if (!is_array($revision)) continue; $isCurrentRevision = $revisionKind === 'P1'
                                    ? (int) ($revision['id'] ?? 0) === (int) ($pairing['id'] ?? 0)
                                    : (int) ($revision['id'] ?? 0) === (int) ($calculation['id'] ?? 0); ?>
                                    <tr class="<?= $isCurrentRevision ? 'table-success' : '' ?>">
                                        <td><?= (int) ($revision['revision_numero'] ?? 0) ?></td>
                                        <td><span class="badge <?= $isCurrentRevision ? 'bg-success-subtle text-success-emphasis' : 'bg-body-secondary text-body-emphasis' ?>"><?= $isCurrentRevision ? 'Vigente' : 'Histórica' ?></span></td>
                                        <?php if ($revisionKind === 'P2'): ?><td><?= isset($revision['id_pareo_jornada']) ? (int) $revision['id_pareo_jornada'] : 'No disponible' ?></td><?php endif; ?>
                                        <td><span class="badge rounded-pill fw-semibold d-inline-flex align-items-center gap-1 bg-info-subtle border border-info-subtle text-body-emphasis"><i class="ti ti-info-circle" aria-hidden="true"></i><?= $esc($revision[$revisionKind === 'P1' ? 'estado_pareo' : 'estado_calculo'] ?? 'No disponible') ?></span></td>
                                        <td><?= $esc($revision[$revisionKind === 'P1' ? 'version_algoritmo' : 'version_algoritmo_calculo'] ?? 'No disponible') ?></td><td><?= $esc($revision['creado_at_utc'] ?? 'No disponible') ?></td><td class="text-break"><code><?= $esc($revision['fingerprint_ejecucion'] ?? 'No disponible') ?></code></td>
                                    </tr>
                                <?php endforeach; ?></tbody>
                            </table></div>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </details>
                <details class="mt-3" id="journey-audit-events-<?= (int) $journeyId ?>"><summary>Marcaciones asociadas al pareo (<?= count($auditEvents) ?>)</summary><p class="small text-muted mt-2">Se muestran únicamente las asociaciones persistidas. Este conjunto no acredita por sí solo la completitud L2.</p>
                    <?php if ($auditEvents === []): ?><p class="text-muted">No hay asociaciones de marcación disponibles para esta revisión.</p><?php else: ?><div class="table-responsive"><table class="table table-sm table-striped table-bordered align-middle" data-portal-table-selection="false"><thead><tr><th>Rol original</th><th>Evento</th><th>Fecha y hora UTC</th><th>Estado original de recepción</th><th>Dispositivo</th><th>Método</th></tr></thead><tbody><?php foreach ($auditEvents as $auditEvent): if (!is_array($auditEvent)) continue; ?><tr><th><?= $esc($auditEvent['pairing_role'] ?? 'No disponible') ?></th><td class="text-break"><code><?= $esc($auditEvent['event_uuid'] ?? 'No disponible') ?></code></td><td><?= $esc($auditEvent['ocurrido_at_utc'] ?? 'No disponible') ?></td><td class="text-break"><?= $esc($auditEvent['processing_status'] ?? 'No disponible') ?></td><td><?= is_int($auditEvent['id_dispositivo'] ?? null) && $auditEvent['id_dispositivo'] > 0 ? (int) $auditEvent['id_dispositivo'] : 'No disponible' ?></td><td><?= $esc(\App\Services\ChecadorPresentationFormatter::captureMethodLabel($auditEvent['metodo_captura'] ?? null)) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
                </details>
            </details>
        </div>
        <div class="modal-footer justify-content-end">
            <button type="button" class="btn bg-danger-subtle text-danger" data-bs-dismiss="modal"><i class="ti ti-x me-1" aria-hidden="true"></i>Cerrar</button>
        </div>
    </div></div>
</div>
<?php endforeach; ?>
