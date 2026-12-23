<?php
$state = (string) ($state ?? 'idle');
$periodUiPreset = (string) ($periodUiPreset ?? $periodPreset ?? 'custom');
$sourceDailyContext = [];
if (($sourceWorkplaceId ?? null) !== null && ($sourceWorkDate ?? '') !== '') {
    $sourceDailyContext = [
        'date' => (string) $sourceWorkDate,
    ];
    if (($sourceWorkerId ?? null) !== null) {
        $sourceDailyContext['worker_id'] = (int) $sourceWorkerId;
    }
}
$periodYear = (int) ($periodYear ?? gmdate('Y'));
$periodMonth = (int) ($periodMonth ?? gmdate('n'));

$stationIsWeekly = true;
if (($selectedWorkplaceId ?? null) !== null && class_exists(\App\Services\RecibosNominaService::class)) {
    try {
        $stationIsWeekly = \App\Services\RecibosNominaService::esSemanal((int) $selectedWorkplaceId);
    } catch (\Throwable) {
        $stationIsWeekly = true;
    }
}
$stationDefaultMode = $stationIsWeekly ? 'weekly' : 'fortnightly';

$initialWorkerId = is_array($selectedWorkerOption ?? null)
    ? (string) (int) ($selectedWorkerOption['id'] ?? 0)
    : (string) ($workerId ?? '');
if ($initialWorkerId === '0') {
    $initialWorkerId = '';
}
$initialWorkerLabel = is_array($selectedWorkerOption ?? null)
    ? trim((string) ($selectedWorkerOption['text'] ?? ''))
    : '';

$hasExplicitStateRange = ($sourceDailyContext !== [])
    || (isset($_GET['state']) && ($periodPreset ?? '') === 'custom' && ($fromDate ?? '') !== '' && ($toDate ?? '') !== '');
if ($hasExplicitStateRange) {
    $initialIntegralMode = 'custom';
} elseif (($periodPreset ?? '') === 'month' || $periodUiPreset === 'year') {
    $initialIntegralMode = 'monthly';
} else {
    $initialIntegralMode = $stationDefaultMode;
}

$periodSummaryLabel = 'Rango seleccionado';
if ($periodUiPreset === 'year') {
    $monthNames = [1 => 'Enero', 2 => 'Febrero', 3 => 'Marzo', 4 => 'Abril', 5 => 'Mayo', 6 => 'Junio', 7 => 'Julio', 8 => 'Agosto', 9 => 'Septiembre', 10 => 'Octubre', 11 => 'Noviembre', 12 => 'Diciembre'];
    $periodSummaryLabel = ($monthNames[$periodMonth] ?? 'Mes') . ' de ' . $periodYear;
} elseif (preg_match('/\A(Semana|Quincena)\s+(\d+)\s+de\s+(\d+)/u', (string) ($periodLabel ?? ''), $periodParts) === 1) {
    $periodSummaryLabel = $periodParts[1] . ' ' . $periodParts[2] . ' de ' . $periodParts[3];
} else {
    $periodSummaryLabel = match ((string) ($periodPreset ?? '')) {
        'today' => 'Hoy',
        'last7' => 'Últimos 7 días',
        'month' => 'Mes actual',
        default => $periodSummaryLabel,
    };
}
$naturalCaptureRange = static function (string $start, string $end): string {
    $parse = static function (string $date): ?array {
        if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $date, $parts) !== 1
            || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) return null;
        return ['year' => (int) $parts[1], 'month' => (int) $parts[2], 'day' => (int) $parts[3]];
    };
    $from = $parse($start);
    $to = $parse($end);
    if ($from === null || $to === null || $end < $start) return '';
    $months = [1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
    if ($start === $end) {
        return $from['day'] . ' de ' . $months[$from['month']] . ' de ' . $from['year'];
    }
    if ($from['year'] === $to['year'] && $from['month'] === $to['month']) {
        return 'Del ' . $from['day'] . ' al ' . $to['day'] . ' de ' . $months[$to['month']] . ' de ' . $to['year'];
    }
    $fromLabel = $from['day'] . ' de ' . $months[$from['month']];
    $toLabel = $to['day'] . ' de ' . $months[$to['month']];
    if ($from['year'] !== $to['year']) {
        $fromLabel .= ' de ' . $from['year'];
        $toLabel .= ' de ' . $to['year'];
    } else {
        $toLabel .= ' de ' . $to['year'];
    }
    return 'Del ' . $fromLabel . ' al ' . $toLabel;
};
$captureRangeLabel = $naturalCaptureRange((string) ($fromDate ?? ''), (string) ($toDate ?? ''));
$previousPeriodHref = null;
try {
    $periodStartDate = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($fromDate ?? ''), new \DateTimeZone('UTC'));
    $periodEndDate = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($toDate ?? ''), new \DateTimeZone('UTC'));
    if ($periodStartDate !== false && $periodEndDate !== false && $periodStartDate <= $periodEndDate) {
        if (($periodPreset ?? '') === 'month') {
            $previousStart = $periodStartDate->modify('first day of this month')->modify('-1 month');
            $previousEnd = $previousStart->modify('last day of this month');
        } elseif (($periodPreset ?? '') === 'year' && (int) ($periodMonth ?? 0) > 1) {
            $previousStart = $periodStartDate->modify('first day of this month')->modify('-1 month');
            $previousEnd = $previousStart->modify('last day of this month');
        } else {
            $previousEnd = $periodStartDate->modify('-1 day');
            $periodDays = (int) $periodStartDate->diff($periodEndDate)->days + 1;
            $previousStart = $previousEnd->modify('-' . max(0, $periodDays - 1) . ' days');
        }
        $previousQuery = [
            'from_date' => $previousStart->format('Y-m-d'),
            'to_date' => $previousEnd->format('Y-m-d'),
        ];
        if (($workerId ?? '') !== '' && ($workerId ?? null) !== null) $previousQuery['worker_id'] = (int) $workerId;
        $previousPeriodHref = '/departamento-operativo/recursos-humanos/checador/reporte?'
            . http_build_query($previousQuery, '', '&', PHP_QUERY_RFC3986);
    }
} catch (\Throwable) {
    $previousPeriodHref = null;
}
$startOnPunchesTab = $sourceDailyContext !== []
    || isset($_GET['state'])
    || ($captureMethod ?? '') !== ''
    || ($processingStatus ?? '') !== ''
    || ($deviceId ?? null) !== null
    || $state === 'error'
    || $state === 'unavailable';
?>
<div class="checador-punch-report-root">
    <section class="card mb-3" id="checador-integral-report-section"
        data-integral-endpoint="/departamento-operativo/recursos-humanos/checador/reporte/integral/datos"
        data-xlsx-endpoint="/departamento-operativo/recursos-humanos/checador/reporte/exportar-xlsx"
        data-workers-endpoint="/departamento-operativo/recursos-humanos/checador/reporte/colaboradores"
        data-csrf-token="<?= htmlspecialchars(\App\Core\CsrfToken::token(), ENT_QUOTES, 'UTF-8') ?>"
        data-can-download="<?= !empty($canDownload) ? '1' : '0' ?>"
        data-auto-load="<?= ($selectedWorkplaceId ?? null) !== null ? '1' : '0' ?>"
        data-station-periodicity="<?= htmlspecialchars($stationDefaultMode, ENT_QUOTES, 'UTF-8') ?>"
        data-initial-mode="<?= htmlspecialchars($initialIntegralMode, ENT_QUOTES, 'UTF-8') ?>"
        data-initial-from-date="<?= htmlspecialchars((string) ($fromDate ?? ''), ENT_QUOTES, 'UTF-8') ?>"
        data-initial-to-date="<?= htmlspecialchars((string) ($toDate ?? ''), ENT_QUOTES, 'UTF-8') ?>"
        data-initial-worker-id="<?= htmlspecialchars($initialWorkerId, ENT_QUOTES, 'UTF-8') ?>"
        data-initial-worker-label="<?= htmlspecialchars($initialWorkerLabel, ENT_QUOTES, 'UTF-8') ?>"
        aria-labelledby="punch-report-title">
        <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
            <div class="d-flex flex-wrap align-items-center gap-2">
                <h4 class="card-title mb-0" id="punch-report-title">Consulta de asistencia y marcaciones</h4>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <?php if ($sourceDailyContext !== []): ?>
                    <a class="btn btn-outline-secondary btn-sm d-inline-flex align-items-center" href="/departamento-operativo/recursos-humanos/checador/asistencia">
                        <i class="ti ti-arrow-left me-1" aria-hidden="true"></i>Volver a Asistencia del día
                    </a>
                <?php endif; ?>
                <?php if (!empty($canDownload) && ($selectedWorkplaceId ?? null) !== null): ?>
                    <div class="btn-group">
                        <button type="button" class="btn bg-primary-subtle text-primary btn-sm d-inline-flex align-items-center" id="integral-xlsx-corporate-btn">
                            <i class="ti ti-file-spreadsheet me-1" aria-hidden="true"></i>Exportar Excel
                        </button>
                        <button type="button" class="btn bg-primary-subtle text-primary btn-sm dropdown-toggle dropdown-toggle-split" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Más opciones de exportación Excel"></button>
                        <ul class="dropdown-menu dropdown-menu-end">
                            <li><button type="button" class="dropdown-item" id="integral-xlsx-corporate-item"><i class="ti ti-file-spreadsheet me-1 text-primary" aria-hidden="true"></i>Excel corporativo (5 hojas)</button></li>
                            <li><button type="button" class="dropdown-item" id="integral-xlsx-technical-item"><i class="ti ti-report-analytics me-1 text-secondary" aria-hidden="true"></i>Excel técnico detallado (7 hojas)</button></li>
                        </ul>
                    </div>
                    <form id="integral-report-xlsx-form" method="post" action="/departamento-operativo/recursos-humanos/checador/reporte/exportar-xlsx" class="d-none">
                        <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars(\App\Core\CsrfToken::token(), ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="format" id="integral-xlsx-format" value="corporate">
                        <input type="hidden" name="mode" id="integral-xlsx-mode" value="<?= htmlspecialchars($initialIntegralMode, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="direction" value="current">
                        <input type="hidden" name="anchor_date" id="integral-xlsx-anchor" value="<?= htmlspecialchars((string) ($fromDate ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="from_date" id="integral-xlsx-from" value="<?= htmlspecialchars((string) ($fromDate ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="to_date" id="integral-xlsx-to" value="<?= htmlspecialchars((string) ($toDate ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="year" id="integral-xlsx-year" value="<?= (int) $periodYear ?>">
                        <input type="hidden" name="month" id="integral-xlsx-month" value="<?= (int) $periodMonth ?>">
                        <input type="hidden" name="worker_id" id="integral-xlsx-worker" value="<?= htmlspecialchars($initialWorkerId, ENT_QUOTES, 'UTF-8') ?>">
                    </form>
                <?php endif; ?>
                <div class="dropdown d-inline-block">
                    <button type="button" class="btn btn-outline-secondary btn-sm d-inline-flex align-items-center" id="punch-report-options" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Opciones del reporte">
                        <i class="ti ti-dots-vertical fs-5" aria-hidden="true"></i>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end" aria-labelledby="punch-report-options">
                        <li><button type="button" class="dropdown-item pointer" data-bs-toggle="modal" data-bs-target="#punch-report-filter-modal"><i class="ti ti-search me-1" aria-hidden="true"></i>Buscar marcaciones</button></li>
                    </ul>
                </div>
            </div>
        </div>

        <div class="card-body">
            <?php if (($selectedWorkplaceId ?? null) === null): ?>
                <div class="alert alert-info mb-0" role="status">Selecciona una estación autorizada en el selector superior para consultar reportes de asistencia.</div>
            <?php else: ?>
                <!-- Área principal unificada de filtros -->
                <div class="row g-2 align-items-end mb-3 pb-3 border-bottom">
                    <div class="col-12 col-sm-6 col-lg-2">
                        <label class="form-label mb-1 small fw-semibold" for="integral-mode">Periodo</label>
                        <select class="form-select" id="integral-mode">
                            <option value="weekly" selected>Semanal</option>
                            <option value="fortnightly">Quincenal</option>
                            <option value="monthly">Mensual</option>
                            <option value="custom">Personalizado</option>
                        </select>
                    </div>
                    <div class="col-6 col-lg-2 d-none" id="integral-month-wrap">
                        <label class="form-label mb-1 small fw-semibold" for="integral-month">Mes</label>
                        <select class="form-select" id="integral-month">
                            <?php foreach ([1 => 'Enero', 2 => 'Febrero', 3 => 'Marzo', 4 => 'Abril', 5 => 'Mayo', 6 => 'Junio', 7 => 'Julio', 8 => 'Agosto', 9 => 'Septiembre', 10 => 'Octubre', 11 => 'Noviembre', 12 => 'Diciembre'] as $mNum => $mLabel): ?>
                                <option value="<?= $mNum ?>" <?= $periodMonth === $mNum ? 'selected' : '' ?>><?= htmlspecialchars($mLabel, ENT_QUOTES, 'UTF-8') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6 col-lg-1 d-none" id="integral-year-wrap">
                        <label class="form-label mb-1 small fw-semibold" for="integral-year">Año</label>
                        <input type="number" class="form-control" id="integral-year" min="2024" max="2035" value="<?= $periodYear ?>">
                    </div>
                    <div class="col-6 col-lg-2 d-none" id="integral-from-wrap">
                        <label class="form-label mb-1 small fw-semibold" for="integral-from-date">Inicio</label>
                        <input type="date" class="form-control" id="integral-from-date" value="<?= htmlspecialchars((string) ($fromDate ?? date('Y-m-d')), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="col-6 col-lg-2 d-none" id="integral-to-wrap">
                        <label class="form-label mb-1 small fw-semibold" for="integral-to-date">Fin</label>
                        <input type="date" class="form-control" id="integral-to-date" value="<?= htmlspecialchars((string) ($toDate ?? date('Y-m-d')), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="col-12 col-sm-6 col-lg-4 checador-report-worker-field">
                        <label class="form-label mb-1 small fw-semibold" for="integral-worker">Personal</label>
                        <select class="form-select" id="integral-worker">
                            <option value="">Todo el personal autorizado</option>
                            <?php if ($initialWorkerId !== '' && $initialWorkerLabel !== ''): ?>
                                <option value="<?= htmlspecialchars($initialWorkerId, ENT_QUOTES, 'UTF-8') ?>" selected><?= htmlspecialchars($initialWorkerLabel, ENT_QUOTES, 'UTF-8') ?></option>
                            <?php endif; ?>
                        </select>
                    </div>
                    <div class="col-12 col-lg-auto d-flex flex-wrap gap-2 ms-lg-auto">
                        <div class="btn-group" role="group" aria-label="Navegación de periodo">
                            <button type="button" class="btn btn-outline-secondary" id="integral-prev-btn"><i class="ti ti-chevron-left" aria-hidden="true"></i> Anterior</button>
                            <button type="button" class="btn btn-outline-secondary" id="integral-current-btn">Actual</button>
                            <button type="button" class="btn btn-outline-secondary" id="integral-next-btn">Siguiente <i class="ti ti-chevron-right" aria-hidden="true"></i></button>
                        </div>
                        <button type="button" class="btn bg-primary-subtle text-primary" id="integral-load-btn"><i class="ti ti-search me-1" aria-hidden="true"></i>Consultar</button>
                    </div>
                </div>

                <!-- Contexto activo de colaborador filtrado -->
                <div id="integral-active-worker-banner" class="alert alert-primary py-2 px-3 d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3 <?= $initialWorkerId !== '' ? '' : 'd-none' ?>" role="status" aria-live="polite">
                    <div class="d-flex align-items-center gap-2 small">
                        <i class="ti ti-user-check fs-5" aria-hidden="true"></i>
                        <span>Mostrando información filtrada de: <strong id="integral-active-worker-name"><?= htmlspecialchars($initialWorkerLabel !== '' ? $initialWorkerLabel : 'Colaborador seleccionado', ENT_QUOTES, 'UTF-8') ?></strong></span>
                    </div>
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="integral-clear-worker-btn">
                        <i class="ti ti-users me-1" aria-hidden="true"></i>Ver todo el personal autorizado
                    </button>
                </div>

                <div id="integral-period-meta" class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3 small">
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <span class="badge rounded-pill bg-primary text-white" id="integral-period-badge">Cargando periodo actual…</span>
                        <span class="text-body-secondary fw-medium" id="integral-period-range"></span>
                        <span class="text-muted" id="integral-period-state"></span>
                    </div>
                    <span class="text-muted">N/D = No determinado · Duraciones en formato HH:mm</span>
                </div>

                <!-- Tres pestañas corporativas -->
                <ul class="nav nav-tabs mb-3" id="checador-reports-tabs" role="tablist">
                    <li class="nav-item" role="presentation">
                        <button class="nav-link <?= $startOnPunchesTab ? '' : 'active' ?>" id="tab-btn-summary" data-bs-toggle="tab" data-bs-target="#report-tab-summary" type="button" role="tab" aria-selected="<?= $startOnPunchesTab ? 'false' : 'true' ?>">
                            <i class="ti ti-chart-bar me-1" aria-hidden="true"></i>Resumen de asistencia
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link <?= $startOnPunchesTab ? 'active' : '' ?>" id="tab-btn-punches" data-bs-toggle="tab" data-bs-target="#report-tab-punches" type="button" role="tab" aria-selected="<?= $startOnPunchesTab ? 'true' : 'false' ?>">
                            <i class="ti ti-fingerprint me-1" aria-hidden="true"></i>Marcaciones
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" id="tab-btn-incidences" data-bs-toggle="tab" data-bs-target="#report-tab-incidences" type="button" role="tab" aria-selected="false">
                            <i class="ti ti-clipboard-list me-1" aria-hidden="true"></i>Incidencias
                        </button>
                    </li>
                </ul>

                <div class="tab-content">
                    <!-- Pestaña 1: Resumen de asistencia -->
                    <div class="tab-pane fade <?= $startOnPunchesTab ? '' : 'show active' ?>" id="report-tab-summary" role="tabpanel" aria-labelledby="tab-btn-summary">
                        <div id="integral-error" class="alert alert-danger d-none" role="alert"></div>
                        <div id="integral-loading" class="alert alert-info d-none" role="status">Consultando resumen de asistencia en horas…</div>
                        <div id="integral-results" class="d-none">
                            <div class="row g-2 mb-3" id="integral-kpis"></div>
                            <div id="integral-attention-banner" class="alert alert-warning py-2 small d-none" role="status"></div>
                            <div class="table-responsive checador-report-table-wrap" id="integral-summary-table-wrap"></div>
                        </div>
                    </div>

                    <!-- Pestaña 2: Marcaciones (conserva NAV-01, filtros avanzados y CSV original) -->
                    <div class="tab-pane fade <?= $startOnPunchesTab ? 'show active' : '' ?>" id="report-tab-punches" role="tabpanel" aria-labelledby="tab-btn-punches">
                        <div class="d-flex flex-wrap align-items-end justify-content-between gap-2 mb-3 p-2 bg-body-tertiary rounded border">
                            <form id="punch-report-period-form" method="post" action="/departamento-operativo/recursos-humanos/checador/reporte" class="row g-2 align-items-end flex-grow-1" data-checador-period-form>
                                <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars(\App\Core\CsrfToken::token(), ENT_QUOTES, 'UTF-8') ?>">
                                <div class="col-12 col-sm-5 col-lg-3">
                                    <label class="form-label mb-1 small fw-semibold" for="punch-report-period">Rango de captura (fecha local)</label>
                                    <select class="form-select form-select-sm" id="punch-report-period" name="period">
                                        <?php foreach (['today' => 'Hoy', 'last7' => 'Últimos 7 días', 'month' => 'Mes actual', 'specific' => 'Mes y año específicos', 'custom' => 'Rango personalizado (fecha local)'] as $value => $label): ?>
                                            <option value="<?= htmlspecialchars($value, ENT_QUOTES, 'UTF-8') ?>" <?= (($periodUiPreset ?? '') === $value || ($value === 'specific' && ($periodUiPreset ?? '') === 'year')) ? 'selected' : '' ?>><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-6 col-sm-3 col-lg-2 <?= ($periodUiPreset ?? '') === 'year' ? '' : 'd-none' ?>" data-period-month>
                                    <label class="form-label mb-1 small fw-semibold" for="punch-report-month">Mes</label>
                                    <select class="form-select form-select-sm" id="punch-report-month" name="month">
                                        <?php foreach ([1 => 'Enero', 2 => 'Febrero', 3 => 'Marzo', 4 => 'Abril', 5 => 'Mayo', 6 => 'Junio', 7 => 'Julio', 8 => 'Agosto', 9 => 'Septiembre', 10 => 'Octubre', 11 => 'Noviembre', 12 => 'Diciembre'] as $monthValue => $monthName): ?>
                                            <option value="<?= $monthValue ?>" <?= $periodMonth === $monthValue ? 'selected' : '' ?>><?= htmlspecialchars($monthName, ENT_QUOTES, 'UTF-8') ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-6 col-sm-3 col-lg-2 <?= ($periodUiPreset ?? '') === 'year' ? '' : 'd-none' ?>" data-period-year>
                                    <label class="form-label mb-1 small fw-semibold" for="punch-report-year">Año</label>
                                    <input class="form-control form-control-sm" type="number" id="punch-report-year" name="year" min="2000" max="9999" value="<?= $periodYear ?>" inputmode="numeric">
                                </div>
                                <div class="col-12 col-lg-auto d-flex flex-wrap gap-2">
                                    <button type="submit" class="btn btn-sm bg-primary-subtle text-primary"><i class="ti ti-search me-1" aria-hidden="true"></i>Aplicar rango</button>
                                    <?php if ($previousPeriodHref !== null): ?><button type="submit" class="btn btn-sm btn-outline-secondary" form="punch-report-previous-period-form">Periodo anterior</button><?php endif; ?>
                                    <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#punch-report-filter-modal"><i class="ti ti-adjustments me-1" aria-hidden="true"></i>Filtros avanzados</button>
                                </div>
                                <input type="hidden" name="capture_method" value="<?= htmlspecialchars((string) ($captureMethod ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="processing_status" value="<?= htmlspecialchars((string) ($processingStatus ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="device_id" value="<?= htmlspecialchars((string) ($deviceId ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" id="punch-report-worker-value" name="worker_id" value="<?= htmlspecialchars((string) ($workerId ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                                <?php if ($sourceDailyContext !== []): ?>
                                    <input type="hidden" name="source_work_date" value="<?= htmlspecialchars((string) $sourceWorkDate, ENT_QUOTES, 'UTF-8') ?>">
                                    <?php if (($sourceWorkerId ?? null) !== null): ?><input type="hidden" name="source_worker_id" value="<?= (int) $sourceWorkerId ?>"><?php endif; ?>
                                <?php endif; ?>
                            </form>
                            <?php if ($state === 'success'): ?>
                                <?php if (!empty($canDownload)): ?>
                                    <form id="punch-report-csv-form" method="post" action="/departamento-operativo/recursos-humanos/checador/reporte" data-checador-csv-form>
                                        <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars(\App\Core\CsrfToken::token(), ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="from_date" value="<?= htmlspecialchars((string) ($fromDate ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="to_date" value="<?= htmlspecialchars((string) ($toDate ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="worker_id" value="<?= htmlspecialchars((string) ($workerId ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="capture_method" value="<?= htmlspecialchars((string) ($captureMethod ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="processing_status" value="<?= htmlspecialchars((string) ($processingStatus ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="device_id" value="<?= htmlspecialchars((string) ($deviceId ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="dt_search" value="<?= htmlspecialchars((string) ($tableSearch ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="dt_order_column" value="<?= (int) ($tableOrderColumn ?? 1) ?>">
                                        <input type="hidden" name="dt_order_direction" value="<?= ($sort ?? 'asc') === 'desc' ? 'desc' : 'asc' ?>">
                                        <?php if ($sourceDailyContext !== []): ?><input type="hidden" name="source_work_date" value="<?= htmlspecialchars((string) $sourceWorkDate, ENT_QUOTES, 'UTF-8') ?>"><?php if (($sourceWorkerId ?? null) !== null): ?><input type="hidden" name="source_worker_id" value="<?= (int) $sourceWorkerId ?>"><?php endif; ?><?php endif; ?>
                                        <button class="btn btn-sm btn-success d-inline-flex align-items-center" type="submit" name="export" value="csv"><i class="ti ti-download me-1" aria-hidden="true"></i>Exportar CSV</button>
                                    </form>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                        <?php if ($previousPeriodHref !== null): ?><form id="punch-report-previous-period-form" method="post" action="/departamento-operativo/recursos-humanos/checador/reporte"><input type="hidden" name="_csrf_token" value="<?= htmlspecialchars(\App\Core\CsrfToken::token(), ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="from_date" value="<?= htmlspecialchars($previousQuery['from_date'], ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="to_date" value="<?= htmlspecialchars($previousQuery['to_date'], ENT_QUOTES, 'UTF-8') ?>"><?php if (!empty($previousQuery['worker_id'])): ?><input type="hidden" name="worker_id" value="<?= (int) $previousQuery['worker_id'] ?>"><?php endif; ?><input type="hidden" name="period" value="custom"></form><?php endif; ?>

                        <div id="punch-report-navigation-error" class="alert alert-danger d-none" role="alert" aria-live="assertive"></div>
                        <div class="d-flex flex-wrap align-items-center gap-2 mb-2 small" aria-live="polite">
                            <span class="text-muted"><?= htmlspecialchars($periodSummaryLabel, ENT_QUOTES, 'UTF-8') ?></span>
                            <span class="badge rounded-pill bg-secondary text-white">Fecha local · detalle UTC</span>
                            <?php if ($captureRangeLabel !== ''): ?><span class="text-body-secondary fw-medium"><?= htmlspecialchars($captureRangeLabel, ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?>
                            <?php if (($captureMethod ?? '') !== ''): ?><span class="badge rounded-pill bg-info text-white"><?= htmlspecialchars((string) ($captureMethodOptions[$captureMethod] ?? 'Método filtrado'), ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?>
                            <?php if (($processingStatus ?? '') !== ''): ?><span class="badge rounded-pill bg-info text-white"><?= htmlspecialchars((string) ($processingStatusOptions[$processingStatus] ?? 'Estado filtrado'), ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?>
                        </div>

                        <?php if ($state === 'idle'): ?>
                            <p class="small text-muted mb-0" role="note">Consulta de registros originales. La integridad no está verificada por Portal3; el reporte no evalúa jornadas.</p>
                        <?php elseif ($state === 'error' || $state === 'unavailable'): ?>
                            <div class="alert alert-danger mb-0" role="alert">
                                <i class="ti ti-alert-circle me-1" aria-hidden="true"></i>
                                <?= htmlspecialchars((string) ($stateMessage ?? 'La consulta no está disponible.'), ENT_QUOTES, 'UTF-8') ?>
                            </div>
                        <?php elseif ($state === 'success'): ?>
                            <p class="small text-muted mb-2">Consulta registros originales por fecha local de captura (independiente de la fecha laboral acreditada). Los eventos sin instante de captura confirmado no se incluyen en este filtro. La integridad no está verificada por Portal3 y un periodo sin resultados no confirma ausencia laboral.</p>
                            <div id="punch-report-ajax-error" class="alert alert-danger d-none" role="alert" aria-live="assertive">
                                La consulta no está disponible; no se interpreta como ausencia de marcaciones. Vuelve a consultar o inicia sesión nuevamente.
                            </div>
                            <div class="text-center py-4 d-none" id="punch-report-empty-state" role="status" aria-live="polite">
                                <i class="ti ti-clipboard-off fs-7 text-muted" aria-hidden="true"></i>
                                <p class="fw-semibold mb-1 mt-2" data-empty-title>Sin marcaciones en el periodo consultado</p>
                                <p class="small text-muted mb-0" data-empty-description>Prueba con otro periodo o ajusta los filtros.</p>
                            </div>
                            <div class="datatables" id="punch-report-table-wrap">
                                <div class="table-responsive overflow-x-auto pb-4">
                                    <table id="checador-punch-table" class="table table-striped table-bordered mb-0 text-nowrap align-middle w-100 portal-table" data-portal-table-selection="false" style="font-size: .82rem;" data-endpoint="/departamento-operativo/recursos-humanos/checador/reporte/data">
                                        <caption class="visually-hidden">Listado paginado de marcaciones por estación, fecha y hora UTC, colaborador, método de captura, origen y estado.</caption>
                                        <tbody></tbody>
                                    </table>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>

                    <!-- Pestaña 3: Incidencias -->
                    <div class="tab-pane fade" id="report-tab-incidences" role="tabpanel" aria-labelledby="tab-btn-incidences">
                        <div class="table-responsive checador-report-table-wrap" id="integral-incidences-table-wrap">
                            <p class="small text-muted mb-0">Consultando incidencias del periodo…</p>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <!-- Modal de filtros avanzados de Marcaciones (preserva NAV-01 y Select2) -->
    <div class="modal fade" id="punch-report-filter-modal" tabindex="-1" aria-labelledby="punch-report-filter-modal-title" aria-hidden="true" data-checador-filter-modal>
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                <form id="punch-report-filter-form" method="post" action="/departamento-operativo/recursos-humanos/checador/reporte" data-checador-filter-form>
                    <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars(\App\Core\CsrfToken::token(), ENT_QUOTES, 'UTF-8') ?>">
                    <div class="modal-header modal-colored-header bg-primary text-white">
                        <h5 class="modal-title text-white mb-0" id="punch-report-filter-modal-title"><i class="ti ti-search me-2" aria-hidden="true"></i>Buscar marcaciones</h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar filtros"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3 punch-report-worker-field">
                            <label class="form-label" for="punch-report-worker">Colaborador</label>
                            <select class="form-select w-100" id="punch-report-worker" name="worker_id"
                                data-search-url="/departamento-operativo/recursos-humanos/checador/reporte/colaboradores"
                                aria-describedby="punch-report-worker-help">
                                <option value="">Todos los colaboradores</option>
                                <?php if (is_array($selectedWorkerOption ?? null)): ?>
                                    <option value="<?= (int) $selectedWorkerOption['id'] ?>" selected><?= htmlspecialchars((string) $selectedWorkerOption['text'], ENT_QUOTES, 'UTF-8') ?></option>
                                <?php endif; ?>
                            </select>
                            <span class="visually-hidden" id="punch-report-worker-help">Busca por nombre o apellido; el identificador se conserva de forma interna.</span>
                        </div>
                        <div class="row g-3 mb-3">
                            <div class="col-12 col-md-6"><label class="form-label" for="from_date">Fecha inicial local</label><input class="form-control" id="from_date" name="from_date" type="date" value="<?= htmlspecialchars((string) ($fromDate ?? ''), ENT_QUOTES, 'UTF-8') ?>" required></div>
                            <div class="col-12 col-md-6"><label class="form-label" for="to_date">Fecha final local</label><input class="form-control" id="to_date" name="to_date" type="date" value="<?= htmlspecialchars((string) ($toDate ?? ''), ENT_QUOTES, 'UTF-8') ?>" required></div>
                        </div>
                        <div class="mt-3"><label class="form-label" for="device_id">Dispositivo</label><select class="form-select" id="device_id" name="device_id" aria-describedby="device_id_help"><option value="">Todos los dispositivos</option><?php foreach (($deviceOptions ?? []) as $device): ?><option value="<?= (int)$device['id'] ?>" <?= (int)($deviceId ?? 0) === (int)$device['id'] ? 'selected' : '' ?>><?= htmlspecialchars((string)$device['nombre'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select><div id="device_id_help" class="form-text">Dispositivos con marcaciones observadas en la estación y periodo consultado.</div></div>
                        <div class="mt-3">
                            <label class="form-label" for="capture_method">Método de captura</label>
                            <select class="form-select" id="capture_method" name="capture_method">
                                <option value="">Todos los tipos</option>
                                <?php foreach (($captureMethodOptions ?? []) as $methodCode => $methodLabel): ?>
                                    <option value="<?= htmlspecialchars((string) $methodCode, ENT_QUOTES, 'UTF-8') ?>" <?= ($captureMethod ?? '') === $methodCode ? 'selected' : '' ?>><?= htmlspecialchars((string) $methodLabel, ENT_QUOTES, 'UTF-8') ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="mt-3">
                            <label class="form-label" for="processing_status">Estado de procesamiento</label>
                            <select class="form-select" id="processing_status" name="processing_status">
                                <option value="">Todos los estados</option>
                                <?php foreach (($processingStatusOptions ?? []) as $statusCode => $statusLabel): ?>
                                    <option value="<?= htmlspecialchars((string) $statusCode, ENT_QUOTES, 'UTF-8') ?>" <?= ($processingStatus ?? '') === $statusCode ? 'selected' : '' ?>><?= htmlspecialchars((string) $statusLabel, ENT_QUOTES, 'UTF-8') ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <input type="hidden" id="dt_search" name="dt_search" value="<?= htmlspecialchars((string) ($tableSearch ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" id="dt_order_column" name="dt_order_column" value="<?= (int) ($tableOrderColumn ?? 1) ?>">
                        <input type="hidden" id="dt_order_direction" name="dt_order_direction" value="<?= ($sort ?? 'asc') === 'desc' ? 'desc' : 'asc' ?>">
                        <input type="hidden" id="punch-report-clear-period" name="period" value="today">
                        <?php if ($sourceDailyContext !== []): ?>
                            <input type="hidden" name="source_work_date" value="<?= htmlspecialchars((string) $sourceWorkDate, ENT_QUOTES, 'UTF-8') ?>">
                            <?php if (($sourceWorkerId ?? null) !== null): ?>
                                <input type="hidden" name="source_worker_id" value="<?= (int) $sourceWorkerId ?>">
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn bg-danger-subtle text-danger" data-bs-dismiss="modal">Cancelar</button>
                        <button class="btn btn-outline-secondary" type="button" data-checador-clear-filters>
                            <i class="ti ti-filter-off me-1" aria-hidden="true"></i>Limpiar filtros
                        </button>
                        <button class="btn btn-primary" type="submit">
                            <i class="ti ti-search me-1" aria-hidden="true"></i>Aplicar filtros
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <?php if ($state === 'success'): ?>
        <div class="modal fade" id="checador-punch-detail-modal" tabindex="-1" aria-labelledby="checador-punch-detail-title" aria-hidden="true">
            <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
                <div class="modal-content">
                    <div class="modal-header modal-colored-header bg-primary text-white">
                        <div>
                            <h5 class="modal-title text-white mb-1" id="checador-punch-detail-title"><i class="ti ti-fingerprint me-2" aria-hidden="true"></i>Detalle de marcación</h5>
                            <span class="small text-white-50">Información del registro recibido</span>
                        </div>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar detalle"></button>
                    </div>
                    <div class="modal-body">
                        <dl class="row mb-0">
                            <dt class="col-sm-4">Identificador del registro</dt><dd class="col-sm-8 text-break"><code id="punch-detail-event-uuid">—</code></dd>
                            <dt class="col-sm-4">Estación</dt><dd class="col-sm-8" id="punch-detail-station">—</dd>
                            <dt class="col-sm-4">Colaborador</dt><dd class="col-sm-8" id="punch-detail-collaborator">—</dd>
                            <dt class="col-sm-4">Dispositivo</dt><dd class="col-sm-8" id="punch-detail-device">—</dd>
                            <dt class="col-sm-4">Método de registro</dt><dd class="col-sm-8" id="punch-detail-method">—</dd>
                            <dt class="col-sm-4">Hora original informada por el dispositivo</dt><dd class="col-sm-8 text-break" id="punch-detail-source-time">—</dd>
                            <dt class="col-sm-4">Zona horaria informada por el dispositivo</dt><dd class="col-sm-8" id="punch-detail-source-zone">—</dd>
                            <dt class="col-sm-4">Fecha y hora de marcación (UTC)</dt><dd class="col-sm-8" id="punch-detail-occurred">—</dd>
                            <dt class="col-sm-4">Fecha y hora de recepción (UTC)</dt><dd class="col-sm-8" id="punch-detail-received">—</dd>
                            <dt class="col-sm-4">Estado de la marcación</dt><dd class="col-sm-8" id="punch-detail-status">—</dd>
                            <dt class="col-sm-4">Integridad</dt><dd class="col-sm-8" id="punch-detail-integrity">—</dd>
                        </dl>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn bg-danger-subtle text-danger" data-bs-dismiss="modal"><i class="ti ti-x me-1" aria-hidden="true"></i>Cerrar</button>
                    </div>
                </div>
            </div>
        </div>
    <?php endif; ?>
</div>
