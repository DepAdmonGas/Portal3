<div id="container" class="mt-2 mb-4 rol07-calendar-shell">
    <?php
    $weekEnd = $weekDates !== [] ? (string) end($weekDates)['date'] : '';
    $habitualWeekDates = is_array($habitualWeekDates ?? null) ? $habitualWeekDates : [];
    $habitualWeekStart = (string) ($habitualWeekDates[0]['date'] ?? $weekStart ?? '');
    $habitualWeekEnd = (string) ($habitualWeekDates[6]['date'] ?? $habitualWeekStart);
    $dailyHref = '/departamento-operativo/recursos-humanos/checador/asistencia';
    $configurationHref = '/departamento-operativo/recursos-humanos/checador/configuracion';
    $templatesHref = '/departamento-operativo/recursos-humanos/checador/horarios-turnos';
    $rosterCoverageState = (string) ($rosterCoverage ?? 'unknown');
    $matrixCoverageState = (string) ($matrixCoverage ?? 'unknown');
    $matrixIncomplete = $rosterCoverageState !== 'ready' || $matrixCoverageState !== 'ready';
    $scheduleRows = is_array($scheduleRows ?? null) ? $scheduleRows : [];
    $habitualRowsById = [];
    foreach (is_array($habitualScheduleRows ?? null) ? $habitualScheduleRows : [] as $habitualRow) {
        $habitualWorkerId = (int) ($habitualRow['worker_id'] ?? 0);
        if ($habitualWorkerId > 0) $habitualRowsById[$habitualWorkerId] = $habitualRow;
    }
    $confirmedScheduleRead = $rosterCoverageState === 'ready' && $matrixCoverageState === 'ready';
    $periodStart = is_string($periodStart ?? null) ? $periodStart : (string) ($weekStart ?? '');
    $todayLocal = (string) ($todayLocal ?? '');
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
    $periodType = (string) ($period['type'] ?? '');
    $periodNumber = (int) ($period['number'] ?? 0);
    $periodYear = (int) ($period['year'] ?? 0);
    $periodTitle = match ($periodType) {
        'week' => $periodNumber > 0 && $periodYear > 0 ? 'Semana ' . $periodNumber . ' de ' . $periodYear : 'Periodo no disponible',
        'fortnight' => $periodNumber > 0 && $periodYear > 0 ? 'Quincena ' . $periodNumber . ' de ' . $periodYear : 'Periodo no disponible',
        default => 'Periodo no disponible',
    };
    $periodDateRange = $naturalDateRange((string) ($period['start_date'] ?? $periodStart), (string) ($period['end_date'] ?? $weekEnd));
    $currentPeriod = is_array($currentPayrollPeriod ?? null) ? $currentPayrollPeriod : null;
    $periodBlocks = is_array($period ?? null) && ($period['type'] ?? '') === 'fortnight'
        ? \App\Services\ChecadorPayrollPeriodService::schedulePresentationBlocks($period)
        : (is_array($period ?? null) ? [['index' => 1, 'dates' => $weekDates]] : []);
    $dateBlockIndex = (int) ($selectedDateBlock ?? 1);
    if ($dateBlockIndex < 1 || $dateBlockIndex > count($periodBlocks)) $dateBlockIndex = 1;
    $selectedPeriodBlock = $periodBlocks[$dateBlockIndex - 1] ?? ['dates' => $weekDates];
    $visibleDateSet = array_fill_keys(array_map(static fn(array $day): string => (string) ($day['date'] ?? ''),
        ($calendarView ?? 'period') === 'month' ? $weekDates : ($selectedPeriodBlock['dates'] ?? [])), true);
    $calendarPeriodsByDate = is_array($calendarPeriodsByDate ?? null) ? $calendarPeriodsByDate : [];
    $previousPeriod = is_array($period ?? null) ? \App\Services\ChecadorPayrollPeriodService::adjacent($period, -1) : null;
    $nextPeriod = is_array($period ?? null) ? \App\Services\ChecadorPayrollPeriodService::adjacent($period, 1) : null;
    $isCurrentPeriod = is_array($period ?? null) && is_array($currentPeriod)
        && (int) ($period['year'] ?? 0) === (int) ($currentPeriod['year'] ?? -1)
        && (int) ($period['number'] ?? 0) === (int) ($currentPeriod['number'] ?? -1);
    $canEditHabitual = ($canEditHabitual ?? false) === true;
    $habitualRoleWorkers = is_array($habitualRoleWorkers ?? null) ? $habitualRoleWorkers : [];
    $rolePeriodStart = (string) ($period['start_date'] ?? '');
    $rolePeriodEnd = (string) ($period['end_date'] ?? '');
    $roleBatchDefaultStart = '';
    if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $todayLocal) === 1) {
        $roleBatchDefaultStart = (new DateTimeImmutable($todayLocal, new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d');
    }
    if (($calendarView ?? 'period') === 'month' && $roleBatchDefaultStart !== '' && $rolePeriodStart !== '') {
        $roleBatchDefaultStart = max($roleBatchDefaultStart, $rolePeriodStart);
    }
    $roleBatchDateAvailable = $roleBatchDefaultStart !== '' && $rolePeriodStart !== '' && $rolePeriodEnd >= $rolePeriodStart
        && $roleBatchDefaultStart <= $rolePeriodEnd;
    $roleBatchRoster = [];
    foreach ($scheduleRows as $roleWorker) {
        if (!is_array($roleWorker)) continue;
        $workerId = (int) ($roleWorker['worker_id'] ?? 0);
        if ($workerId < 1) continue;
        $roleBatchRoster[] = [
            'worker_id' => $workerId,
            'full_name' => trim((string) ($roleWorker['full_name'] ?? 'Nombre no disponible')) ?: 'Nombre no disponible',
            'employee_number' => (string) ($roleWorker['employee_number'] ?? ''),
            'effective_start_date' => $roleBatchDefaultStart,
            'membership_verified' => ($roleWorker['has_versioned_membership'] ?? false) === true,
        ];
    }
    $templateOptionLabel = static fn(array $template): string => \App\Services\ChecadorScheduleCalendarPresenter::templateOptionLabel($template);
    $periodWorkerRows = is_array($scheduleRows ?? null) ? $scheduleRows : [];
    $assignableIds = array_fill_keys(array_map(static fn(array $worker): int => (int) ($worker['worker_id'] ?? 0), $assignableWorkers ?? []), true);
    $summaryCounts = \App\Services\ChecadorScheduleCalendarPresenter::summarizePeriodCounts($periodWorkerRows, $weekDates);
    $abbreviationCatalog = \App\Services\ChecadorScheduleCalendarPresenter::buildAbbreviationCatalog(is_array($templates ?? null) ? $templates : [], $periodWorkerRows);
    $abbrByKey = $abbreviationCatalog['by_key'];
    $usedCatalogLegend = $abbreviationCatalog['used_legend'];
    $reviewReminderVisible = ($roleReviewSummary['reminder_visible'] ?? false) === true;
    $roleReviewLatest = is_array($roleReviewSummary['latest'] ?? null) ? $roleReviewSummary['latest'] : null;
    $roleReviewHistory = is_array($roleReviewSummary['history'] ?? null) ? $roleReviewSummary['history'] : [];
    $safeJson = static fn(array $value): string => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '{}';
    $canShowCreateRole = ($canEditSchedules ?? false) === true && $roleBatchRoster !== [] && $roleBatchDateAvailable;
    $canShowReviewRole = $canShowCreateRole && $reviewReminderVisible && ($calendarView ?? 'period') === 'period';
    $shortMonthNames = [1 => 'ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
    $explicitPeriodFlag = !empty($explicitPeriodRequested) ? '1' : '0';
    ?>

    <div data-schedule-week-ui data-explicit-period="<?= $explicitPeriodFlag ?>" data-workplace-id="<?= (int) ($selectedWorkplaceId ?? 0) ?>" data-workplace-name="<?= htmlspecialchars((string) ($selectedWorkplaceName ?? ''), ENT_QUOTES, 'UTF-8') ?>" data-today-local="<?= htmlspecialchars($todayLocal, ENT_QUOTES, 'UTF-8') ?>" data-period-year="<?= (int) ($period['year'] ?? 0) ?>" data-period-number="<?= (int) ($period['number'] ?? 0) ?>" data-period-type="<?= htmlspecialchars((string) ($period['type'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" data-period-start="<?= htmlspecialchars((string) ($period['start_date'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" data-period-end="<?= htmlspecialchars((string) ($period['end_date'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" data-calendar-view="<?= htmlspecialchars((string) ($calendarView ?? 'period'), ENT_QUOTES, 'UTF-8') ?>" data-calendar-year="<?= (int) ($calendarYear ?? 0) ?>" data-calendar-month="<?= (int) ($calendarMonth ?? 0) ?>" data-calendar-page="<?= (int) ($calendarPage ?? 1) ?>" data-calendar-page-size="<?= (int) ($calendarPageSize ?? 7) ?>" data-calendar-page-count="<?= (int) ($calendarPageCount ?? 1) ?>"<?= ($calendarView ?? 'period') === 'period' && ($period['type'] ?? '') === 'fortnight' ? ' data-date-block="' . $dateBlockIndex . '"' : '' ?> data-period-configuration-status="<?= htmlspecialchars((string) (($periodConfiguration['status'] ?? 'unconfigured')), ENT_QUOTES, 'UTF-8') ?>">
        <div data-schedule-calendar-content>
        <section class="card mb-2" aria-labelledby="week-filter-heading">
            <div class="card-body py-2 px-3">
                <h2 class="visually-hidden" id="week-filter-heading">Navegar periodos de nómina</h2>
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                    <div class="d-flex flex-wrap align-items-center gap-2 me-auto">
                        <div class="lh-sm">
                            <div class="fw-semibold fs-4 text-body"><?= htmlspecialchars(($calendarView ?? 'period') === 'month' ? (string) ($calendarLabel ?? '') : $periodTitle, ENT_QUOTES, 'UTF-8') ?></div>
                            <div class="small text-body-secondary"><?= htmlspecialchars(($calendarView ?? 'period') === 'month' ? $naturalDateRange((string) ($weekDates[0]['date'] ?? ''), (string) ($weekDates[count($weekDates) - 1]['date'] ?? '')) : $periodDateRange, ENT_QUOTES, 'UTF-8') ?></div>
                        </div>
                        <?php if (($demoMode ?? false) === true): ?><span class="badge rounded-pill text-bg-secondary">Demo</span><?php endif; ?>
                        <?php if (($periodConfiguration['status'] ?? '') === 'unconfigured'): ?><span class="badge rounded-pill text-bg-warning border">Sin configurar</span><?php endif; ?>
                    </div>

                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <?php if (($calendarView ?? 'period') !== 'month'): ?>
                            <div class="rol07-nav-group" role="group" aria-label="Navegación de periodo">
                                <?php foreach ([['previous', $previousPeriod, 'Periodo anterior', 'Anterior'], ['current', $currentPeriod, 'Periodo actual', 'Actual'], ['next', $nextPeriod, 'Periodo siguiente', 'Siguiente']] as [$direction, $targetPeriod, $ariaLabel, $shortText]): ?>
                                    <?php if (is_array($targetPeriod)): ?>
                                        <form method="post" action="/departamento-operativo/recursos-humanos/checador/programacion-semanal">
                                            <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars(\App\Core\CsrfToken::token(), ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="workplace_id" value="<?= (int) ($selectedWorkplaceId ?? 0) ?>"><input type="hidden" name="period_year" value="<?= (int) $targetPeriod['year'] ?>"><input type="hidden" name="period_number" value="<?= (int) $targetPeriod['number'] ?>">
                                            <button class="btn btn-outline-secondary btn-sm" type="submit" title="<?= htmlspecialchars($ariaLabel, ENT_QUOTES, 'UTF-8') ?>" aria-label="<?= htmlspecialchars($ariaLabel, ENT_QUOTES, 'UTF-8') ?>" <?= $direction === 'current' && $isCurrentPeriod ? 'disabled aria-current="true"' : '' ?>><?php if ($direction === 'previous'): ?><i class="ti ti-chevron-left" aria-hidden="true"></i><?php elseif ($direction === 'next'): ?><i class="ti ti-chevron-right" aria-hidden="true"></i><?php else: ?><?= htmlspecialchars($shortText, ENT_QUOTES, 'UTF-8') ?><?php endif; ?></button>
                                        </form>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>

                        <label class="visually-hidden" for="schedule-calendar-view">Tipo de consulta</label>
                        <select class="form-select form-select-sm w-auto" id="schedule-calendar-view" data-schedule-calendar-view aria-label="Tipo de consulta">
                            <option value="period"<?= ($calendarView ?? 'period') === 'period' ? ' selected' : '' ?>>Periodo de nómina</option>
                            <option value="month"<?= ($calendarView ?? 'period') === 'month' ? ' selected' : '' ?>>Mes completo</option>
                        </select>

                        <?php if (($calendarView ?? 'period') === 'month'): ?>
                            <label class="visually-hidden" for="schedule-calendar-month">Mes</label>
                            <select class="form-select form-select-sm w-auto" id="schedule-calendar-month" data-schedule-calendar-month aria-label="Mes">
                                <?php foreach ([1 => 'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'] as $monthValue => $monthLabel): ?><option value="<?= $monthValue ?>"<?= (int) ($calendarMonth ?? 0) === $monthValue ? ' selected' : '' ?>><?= $monthLabel ?></option><?php endforeach; ?>
                            </select>
                            <label class="visually-hidden" for="schedule-calendar-year">Año</label>
                            <input class="form-control form-control-sm rol07-year-input" type="number" min="1" max="9998" id="schedule-calendar-year" data-schedule-calendar-year value="<?= (int) ($calendarYear ?? 0) ?>" aria-label="Año">
                            <label class="visually-hidden" for="schedule-calendar-page-size">Días por página</label>
                            <select class="form-select form-select-sm w-auto" id="schedule-calendar-page-size" data-schedule-calendar-page-size aria-label="Días visibles por página"><option value="5"<?= (int) ($calendarPageSize ?? 7) === 5 ? ' selected' : '' ?>>5 días</option><option value="7"<?= (int) ($calendarPageSize ?? 7) === 7 ? ' selected' : '' ?>>7 días</option></select>
                            <div class="btn-group btn-group-sm" role="group" aria-label="Paginación de días del mes">
                                <button type="button" class="btn btn-outline-secondary" data-schedule-calendar-page="previous" aria-label="Fechas anteriores"><i class="ti ti-chevron-left" aria-hidden="true"></i></button>
                                <span class="btn btn-outline-secondary disabled text-body-secondary" data-schedule-calendar-page-label>Pág. <?= (int) ($calendarPage ?? 1) ?>/<?= (int) ($calendarPageCount ?? 1) ?></span>
                                <button type="button" class="btn btn-outline-secondary" data-schedule-calendar-page="next" aria-label="Fechas siguientes"><i class="ti ti-chevron-right" aria-hidden="true"></i></button>
                            </div>
                        <?php endif; ?>

                        <?php if ($canShowCreateRole): ?>
                            <button type="button" class="btn btn-primary btn-sm d-inline-flex align-items-center gap-1" data-role-batch-open data-role-batch-mode="initial"><i class="ti ti-calendar-plus" aria-hidden="true"></i><span>Crear rol</span></button>
                        <?php endif; ?>
                        <?php if ($canShowReviewRole): ?>
                            <button type="button" class="btn btn-outline-primary btn-sm d-inline-flex align-items-center gap-1" data-role-batch-open data-role-batch-mode="update" data-role-batch-review="1"><i class="ti ti-checklist" aria-hidden="true"></i><span>Revisar rol</span></button>
                        <?php endif; ?>

                        <div class="dropdown">
                            <button type="button" class="btn btn-light btn-sm border text-body" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Más opciones de programación" title="Más opciones"><i class="ti ti-dots-vertical" aria-hidden="true"></i></button>
                            <ul class="dropdown-menu dropdown-menu-end shadow-sm">
                                <li><form method="post" action="/departamento-operativo/recursos-humanos/checador/horarios-turnos"><input type="hidden" name="_csrf_token" value="<?= htmlspecialchars(\App\Core\CsrfToken::token(), ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="date" value="<?= htmlspecialchars((string) $periodStart, ENT_QUOTES, 'UTF-8') ?>"><button class="dropdown-item" type="submit"><i class="ti ti-history me-1" aria-hidden="true"></i>Historial y calendario</button></form></li>
                                <?php if (($roleReviewSummary['available'] ?? false) === true): ?>
                                    <li><hr class="dropdown-divider"></li><li><h6 class="dropdown-header">Revisión del periodo</h6></li>
                                    <?php if ($roleReviewLatest !== null): ?>
                                        <li><span class="dropdown-item-text small"><strong>Última confirmación</strong><br><?= htmlspecialchars((string) ($roleReviewLatest['actor_name'] ?? 'Responsable registrado'), ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars((string) ($roleReviewLatest['confirmed_at'] ?? ''), ENT_QUOTES, 'UTF-8') ?></span></li>
                                    <?php else: ?>
                                        <li><span class="dropdown-item-text small">Aún no hay una revisión registrada.</span></li>
                                    <?php endif; ?>
                                    <li><h6 class="dropdown-header">Historial de revisiones</h6></li>
                                    <?php foreach ($roleReviewHistory as $reviewEntry): if (!is_array($reviewEntry)) continue; ?>
                                        <li><span class="dropdown-item-text small">Rev. <?= (int) ($reviewEntry['revision'] ?? 0) ?> · <?= htmlspecialchars((string) ($reviewEntry['actor_name'] ?? 'Responsable registrado'), ENT_QUOTES, 'UTF-8') ?><br><?= htmlspecialchars((string) ($reviewEntry['confirmed_at'] ?? ''), ENT_QUOTES, 'UTF-8') ?></span></li>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                                <?php if (($canEditSchedules ?? false) === true): ?><li><button class="dropdown-item" type="button" data-bs-toggle="modal" data-bs-target="#schedule-rotation-preview-modal"><i class="ti ti-rotate-clockwise me-1" aria-hidden="true"></i>Programar rotación finita</button></li><?php endif; ?>
                                <li><a class="dropdown-item" href="<?= htmlspecialchars($configurationHref, ENT_QUOTES, 'UTF-8') ?>"><i class="ti ti-settings me-1" aria-hidden="true"></i>Configuración</a></li>
                                <li><a class="dropdown-item" href="<?= htmlspecialchars($dailyHref, ENT_QUOTES, 'UTF-8') ?>"><i class="ti ti-calendar-check me-1" aria-hidden="true"></i>Asistencia del día</a></li>
                                <li><a class="dropdown-item" href="<?= htmlspecialchars($templatesHref, ENT_QUOTES, 'UTF-8') ?>"><i class="ti ti-clock me-1" aria-hidden="true"></i><?= ($canManageTemplates ?? false) === true ? 'Administrar turnos' : 'Consultar Horarios y turnos' ?></a></li>
                            </ul>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <?php if (!empty($isDepartmentLocality)): ?>
            <div class="alert alert-warning py-2 mb-2 small" role="status">La consulta de horarios no está habilitada para <?= htmlspecialchars((string) ($selectedWorkplaceName ?? 'esta localidad'), ENT_QUOTES, 'UTF-8') ?>.</div>
        <?php endif; ?>
        <div class="alert alert-warning py-2 mb-2 small d-none" role="status" data-schedule-navigation-message></div>
        <?php if (($errorMessage ?? '') !== ''): ?><div class="alert alert-warning py-2 mb-2 small" role="status"><?= htmlspecialchars((string) $errorMessage, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
        <?php if (is_array($feedback ?? null)): ?><div class="alert alert-<?= htmlspecialchars(in_array(($feedback['type'] ?? ''), ['success', 'info'], true) ? (string) $feedback['type'] : 'warning', ENT_QUOTES, 'UTF-8') ?> py-2 mb-2 small" role="status"><?= htmlspecialchars((string) ($feedback['message'] ?? ''), ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
        <?php if (($demoMode ?? false) === true): ?><div class="alert alert-info py-2 mb-2 small" role="status">Demostración de consulta; no modifica la programación operativa.</div><?php endif; ?>
        <?php if (($matrixIncomplete || $summaryCounts['unverified'] > 0) && trim((string) ($errorMessage ?? '')) === ''): ?>
            <div class="alert alert-warning py-2 px-3 mb-2 small d-flex align-items-center justify-content-between gap-2" role="status" data-schedule-adscription-notice>
                <span>
                    <i class="ti ti-info-circle me-1" aria-hidden="true"></i>
                    <?php if ($summaryCounts['unverified'] > 0): ?>
                        <strong><?= (int) $summaryCounts['unverified'] ?> <?= $summaryCounts['unverified'] === 1 ? 'colaborador pendiente' : 'colaboradores pendientes' ?> de confirmar su adscripción para este periodo.</strong>
                    <?php else: ?>
                        Información parcial disponible para este periodo.
                    <?php endif; ?>
                </span>
                <button type="button" class="btn btn-link btn-sm p-0 text-warning-emphasis text-decoration-none flex-shrink-0" data-bs-toggle="tooltip" data-bs-placement="left" title="La adscripción pendiente no equivale a falta de programación ni descanso. Los cambios sólo se habilitan en personal con adscripción verificada." aria-label="Ayuda sobre adscripción por confirmar">
                    <i class="ti ti-help-circle fs-5" aria-hidden="true"></i>
                </button>
            </div>
        <?php endif; ?>

        <section class="row g-2 mb-2" aria-label="Resumen de programación">
            <?php $kpiColClass = $summaryCounts['unverified'] > 0 ? 'col-6 col-md-4 col-xl' : 'col-6 col-md-3'; ?>
            <div class="<?= $kpiColClass ?>">
                <div class="card mb-0 h-100"><div class="card-body py-2 px-3 d-flex align-items-center gap-2">
                    <span class="round-32 rounded-2 bg-primary-subtle text-primary d-flex align-items-center justify-content-center flex-shrink-0" aria-hidden="true"><i class="ti ti-users fs-5"></i></span>
                    <div class="min-w-0">
                        <div class="fs-5 fw-bold text-body rol07-kpi-value"><?= (int) $summaryCounts['total'] ?></div>
                        <div class="fs-2 text-body-secondary text-truncate">Total de colaboradores</div>
                    </div>
                </div></div>
            </div>
            <div class="<?= $kpiColClass ?>">
                <div class="card mb-0 h-100"><div class="card-body py-2 px-3 d-flex align-items-center gap-2">
                    <span class="round-32 rounded-2 bg-success-subtle text-success d-flex align-items-center justify-content-center flex-shrink-0" aria-hidden="true"><i class="ti ti-calendar-check fs-5"></i></span>
                    <div class="min-w-0">
                        <div class="fs-5 fw-bold text-success rol07-kpi-value"><?= (int) $summaryCounts['scheduled'] ?></div>
                        <div class="fs-2 text-body-secondary text-truncate">Con horario</div>
                    </div>
                </div></div>
            </div>
            <div class="<?= $kpiColClass ?>">
                <div class="card mb-0 h-100"><div class="card-body py-2 px-3 d-flex align-items-center gap-2">
                    <span class="round-32 rounded-2 bg-warning-subtle text-warning d-flex align-items-center justify-content-center flex-shrink-0" aria-hidden="true"><i class="ti ti-clock-pause fs-5"></i></span>
                    <div class="min-w-0">
                        <div class="fs-5 fw-bold text-warning-emphasis rol07-kpi-value"><?= (int) $summaryCounts['pending'] ?></div>
                        <div class="fs-2 text-body-secondary text-truncate">Pendientes</div>
                    </div>
                </div></div>
            </div>
            <div class="<?= $kpiColClass ?>">
                <div class="card mb-0 h-100" data-bs-toggle="tooltip" data-bs-placement="top" title="Porcentaje del padrón con programación registrada en el periodo; no evalúa cobertura de demanda laboral."><div class="card-body py-2 px-3 d-flex align-items-center gap-2">
                    <span class="round-32 rounded-2 bg-info-subtle text-info d-flex align-items-center justify-content-center flex-shrink-0" aria-hidden="true"><i class="ti ti-chart-pie fs-5"></i></span>
                    <div class="min-w-0">
                        <div class="fs-5 fw-bold text-body rol07-kpi-value"><?= htmlspecialchars((string) $summaryCounts['scheduled_percent_label'], ENT_QUOTES, 'UTF-8') ?></div>
                        <div class="fs-2 text-body-secondary text-truncate">Colaboradores programados</div>
                    </div>
                </div></div>
            </div>
            <?php if ($summaryCounts['unverified'] > 0): ?>
                <div class="<?= $kpiColClass ?>">
                    <div class="card mb-0 h-100" data-bs-toggle="tooltip" data-bs-placement="top" title="Personal cuya adscripción aún no está confirmada para todas las fechas del periodo."><div class="card-body py-2 px-3 d-flex align-items-center gap-2">
                        <span class="round-32 rounded-2 bg-secondary-subtle text-secondary d-flex align-items-center justify-content-center flex-shrink-0" aria-hidden="true"><i class="ti ti-alert-circle fs-5"></i></span>
                        <div class="min-w-0">
                            <div class="fs-5 fw-bold text-body rol07-kpi-value"><?= (int) $summaryCounts['unverified'] ?></div>
                            <div class="fs-2 text-body-secondary text-truncate">Adscripción por confirmar</div>
                        </div>
                    </div></div>
                </div>
            <?php endif; ?>
        </section>

        <?php if ($reviewReminderVisible): ?>
            <div class="alert alert-info py-2 px-3 mb-2 d-flex flex-wrap align-items-center justify-content-between gap-2" role="status">
                <div class="small">
                    <strong class="me-1"><i class="ti ti-bell-ringing me-1" aria-hidden="true"></i>Revisa el próximo rol</strong>
                    <span><?= htmlspecialchars($periodTitle, ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars($periodDateRange, ENT_QUOTES, 'UTF-8') ?></span>
                    <?php if (is_string($roleReviewSummary['deadline_text'] ?? null) && trim($roleReviewSummary['deadline_text']) !== ''): ?><span class="ms-2 fw-medium"><?= htmlspecialchars((string) $roleReviewSummary['deadline_text'], ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?>
                    <div class="text-body-secondary">Personal: <?= (int) $summaryCounts['total'] ?> · Programación completa: <?= (int) $summaryCounts['scheduled'] ?> · Pendientes: <?= (int) $summaryCounts['pending'] ?><?php if ($summaryCounts['unverified'] > 0): ?> · Adscripciones por confirmar: <?= (int) $summaryCounts['unverified'] ?><?php endif; ?></div>
                </div>
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <?php if ($canShowCreateRole): ?><button class="btn btn-primary btn-sm" type="button" data-role-batch-open data-role-batch-mode="update" data-role-batch-review="1">Revisar rol</button><?php endif; ?>
                    <?php if ((!$canShowCreateRole) && ($roleReviewSummary['snapshot_ready'] ?? false) === true && is_string($roleReviewIdempotencyKey ?? null) && $roleReviewIdempotencyKey !== ''): ?>
                        <form method="post" action="/departamento-operativo/recursos-humanos/checador/programacion-semanal/roles/confirmar" data-role-period-review-form>
                            <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars(\App\Core\CsrfToken::token(), ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="workplace_id" value="<?= (int) $selectedWorkplaceId ?>"><input type="hidden" name="period_year" value="<?= (int) ($period['year'] ?? 0) ?>"><input type="hidden" name="period_number" value="<?= (int) ($period['number'] ?? 0) ?>"><input type="hidden" name="period_start" value="<?= htmlspecialchars($rolePeriodStart, ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="period_end" value="<?= htmlspecialchars($rolePeriodEnd, ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="cadence" value="<?= ($period['type'] ?? '') === 'week' ? 'SEMANAL' : 'QUINCENAL' ?>"><input type="hidden" name="idempotency_key" value="<?= htmlspecialchars((string) $roleReviewIdempotencyKey, ENT_QUOTES, 'UTF-8') ?>">
                            <div class="form-check form-check-inline"><input class="form-check-input" type="checkbox" name="confirm_action" id="role-period-review-confirm" value="1" required><label class="form-check-label small" for="role-period-review-confirm">Ya revisé el periodo</label></div><button class="btn btn-outline-primary btn-sm" type="submit" aria-label="Confirmar revisión del rol sin cambios" data-role-period-review-submit>Confirmar sin cambios</button>
                            <span class="visually-hidden" data-role-period-review-error></span><span class="visually-hidden" data-role-period-review-status></span>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>


        <?php if (($calendarView ?? 'period') === 'period' && ($period['type'] ?? '') === 'fortnight' && count($periodBlocks) > 1): ?>
            <nav class="nav nav-tabs flex-nowrap overflow-auto mb-2" aria-label="Semanas de la quincena" data-schedule-period-blocks data-date-block="<?= $dateBlockIndex ?>">
                <?php foreach ($periodBlocks as $block): $active = (int) $block['index'] === $dateBlockIndex; ?><button type="button" class="nav-link py-1 px-3 small<?= $active ? ' active' : '' ?>" data-schedule-period-block="<?= (int) $block['index'] ?>" data-start-date="<?= htmlspecialchars((string) $block['start_date'], ENT_QUOTES, 'UTF-8') ?>" data-end-date="<?= htmlspecialchars((string) $block['end_date'], ENT_QUOTES, 'UTF-8') ?>" aria-pressed="<?= $active ? 'true' : 'false' ?>"><?= htmlspecialchars((string) $block['label'], ENT_QUOTES, 'UTF-8') ?></button><?php endforeach; ?>
            </nav>
        <?php endif; ?>

        <section class="card mb-2" aria-labelledby="roster-title" data-schedule-matrix-panel id="habitual-schedule-panel">
            <div class="card-header bg-transparent py-2 px-3 d-flex flex-wrap align-items-center justify-content-between gap-2">
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <h2 class="h6 mb-0 fw-semibold" id="roster-title">Personal de la estación</h2>
                    <span class="badge rounded-pill text-bg-light border fw-normal text-body-secondary" data-schedule-visible-count data-total-workers="<?= (int) $summaryCounts['total'] ?>">Mostrando <?= (int) $summaryCounts['total'] ?> de <?= (int) $summaryCounts['total'] ?></span>
                </div>
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <div class="rol07-search-wrap">
                        <i class="ti ti-search" aria-hidden="true"></i>
                        <label for="schedule-worker-search" class="visually-hidden">Buscar colaborador</label>
                        <input class="form-control form-control-sm" type="search" id="schedule-worker-search" data-schedule-worker-search placeholder="Buscar colaborador o N.º">
                    </div>
                    <label for="schedule-programming-filter" class="visually-hidden">Mostrar</label>
                    <select class="form-select form-select-sm w-auto" id="schedule-programming-filter" data-schedule-programming-filter aria-label="Filtrar personal">
                        <option value="all">Todo el personal</option>
                        <option value="to_schedule">Sin horario</option>
                        <option value="incomplete">Programación incompleta</option>
                        <option value="unverified">Adscripción por confirmar</option>
                    </select>
                    <?php if (($canEditSchedules ?? false) === true): ?><button class="btn btn-primary btn-sm d-none" type="button" data-schedule-group-open>Editar seleccionados <span class="badge text-bg-light text-primary ms-1" data-roster-selected-count>0</span></button><?php endif; ?>
                </div>
            </div>

            <div class="table-responsive rol07-matrix-scroll">
                <?php if ($periodWorkerRows === []): ?><p class="text-muted p-3 mb-0 small">No hay colaboradores disponibles para consultar en estas fechas.</p><?php else: ?>
                    <table class="rol07-matrix-table align-middle mb-0" data-portal-table-selection="false" aria-describedby="roster-title">
                        <colgroup>
                            <col class="rol07-col-worker">
                            <?php foreach ($weekDates as $day): $colDate = (string) ($day['date'] ?? ''); $colVisible = isset($visibleDateSet[$colDate]); ?>
                                <col class="rol07-col-day<?= $colVisible ? '' : ' d-none' ?>" data-schedule-period-date="<?= htmlspecialchars($colDate, ENT_QUOTES, 'UTF-8') ?>">
                            <?php endforeach; ?>
                        </colgroup>
                        <thead><tr>
                            <th scope="col" class="rol07-sticky-corner">Colaborador</th>
                            <?php foreach ($weekDates as $day):
                                $headerDate = (string) ($day['date'] ?? '');
                                $isToday = $headerDate !== '' && $headerDate === $todayLocal;
                                $headerVisible = isset($visibleDateSet[$headerDate]);
                                $weekdayUpper = strtoupper((string) ($day['weekday'] ?? ''));
                                $isWeekend = in_array($weekdayUpper, ['SABADO', 'DOMINGO'], true);
                                $monthNum = (int) substr($headerDate, 5, 2);
                                $monthAbbr = $shortMonthNames[$monthNum] ?? '';
                            ?>
                                <th scope="col" class="text-center text-nowrap<?= $isToday ? ' rol07-day-today' : '' ?><?= $isWeekend ? ' rol07-day-weekend' : '' ?><?= $headerVisible ? '' : ' d-none' ?>" data-schedule-period-date="<?= htmlspecialchars($headerDate, ENT_QUOTES, 'UTF-8') ?>"<?= $isToday ? ' aria-current="date"' : '' ?>>
                                    <span class="<?= $headerVisible ? 'd-block' : 'd-block d-none' ?>" data-schedule-period-date="<?= htmlspecialchars($headerDate, ENT_QUOTES, 'UTF-8') ?>"><span class="text-body-secondary fw-medium"><?= htmlspecialchars((string) ($day['short_label'] ?? $day['label'] ?? ''), ENT_QUOTES, 'UTF-8') ?></span></span>
                                    <span class="d-block lh-1 mt-1"><strong class="fs-3"><?= htmlspecialchars(ltrim(substr($headerDate, 8, 2), '0') ?: substr($headerDate, 8, 2), ENT_QUOTES, 'UTF-8') ?></strong><?php if ($monthAbbr !== ''): ?> <span class="text-body-secondary fw-normal" style="font-size:.68rem;"><?= htmlspecialchars($monthAbbr, ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?></span>
                                </th>
                            <?php endforeach; ?>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($periodWorkerRows as $row):
                            $workerId = (int) ($row['worker_id'] ?? 0);
                            $workerName = trim((string) ($row['full_name'] ?? 'Nombre no disponible')) ?: 'Nombre no disponible';
                            $employeeNumber = trim((string) ($row['employee_number'] ?? ''));
                            $verifiedSet = array_fill_keys(is_array($row['versioned_verified_dates'] ?? null) ? $row['versioned_verified_dates'] : [], true);
                            $rowUnknown = false; $missing = 0; $covered = 0;
                            foreach ($weekDates as $summaryDay) {
                                $summaryDate = (string) ($summaryDay['date'] ?? ''); if ($summaryDate === '') continue;
                                $summaryCell = is_array($row['cells'][$summaryDate] ?? null) ? $row['cells'][$summaryDate] : [];
                                $summaryStatus = (string) ($summaryCell['status'] ?? 'unknown');
                                if (!isset($verifiedSet[$summaryDate]) || !in_array($summaryStatus, ['assigned', 'rest', 'unassigned'], true)) $rowUnknown = true;
                                elseif ($summaryStatus === 'unassigned') $missing++;
                                else $covered++;
                            }
                            $statusKey = $rowUnknown ? 'unknown' : ($missing === 0 ? 'complete' : ($covered === 0 ? 'unassigned' : 'partial'));
                            $searchText = trim($workerName . ' ' . $employeeNumber);
                            $rowVersionedDates = is_array($row['versioned_verified_dates'] ?? null) ? $row['versioned_verified_dates'] : [];
                            $canManage = ($canEditSchedules ?? false) === true && isset($assignableIds[$workerId])
                                && $workerId > 0 && ($row['has_versioned_membership'] ?? false) === true && $rowVersionedDates !== [];
                            ?>
                            <tr data-worker-name="<?= htmlspecialchars($searchText, ENT_QUOTES, 'UTF-8') ?>" data-programming-status="<?= $statusKey === 'unknown' ? 'unverified' : ($statusKey === 'unassigned' ? 'unassigned' : ($statusKey === 'partial' ? 'partial' : 'complete')) ?>">
                                <th scope="row" class="rol07-sticky-col">
                                    <div class="rol07-worker-cell">
                                        <?php if ($canManage): ?><input class="form-check-input mt-0 flex-shrink-0" type="checkbox" data-roster-select value="<?= $workerId ?>" aria-label="Seleccionar <?= htmlspecialchars($workerName, ENT_QUOTES, 'UTF-8') ?>"><?php endif; ?>
                                        <div class="rol07-worker-meta" title="<?= htmlspecialchars($workerName . ($employeeNumber !== '' ? ' · N.º ' . $employeeNumber : ''), ENT_QUOTES, 'UTF-8') ?>">
                                            <span class="rol07-worker-name"><?= htmlspecialchars($workerName, ENT_QUOTES, 'UTF-8') ?></span>
                                            <?php if ($employeeNumber !== ''): ?><span class="rol07-worker-num">N.º <?= htmlspecialchars($employeeNumber, ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?>
                                        </div>
                                        <form method="post" action="/departamento-operativo/recursos-humanos/checador/horarios-turnos" class="d-inline-flex flex-shrink-0">
                                            <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars(\App\Core\CsrfToken::token(), ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="worker_id" value="<?= $workerId ?>">
                                            <input type="hidden" name="date" value="<?= htmlspecialchars((string) $weekStart, ENT_QUOTES, 'UTF-8') ?>">
                                            <button class="btn btn-link btn-sm text-body-secondary p-0" type="submit" aria-label="Ver historial de <?= htmlspecialchars($workerName, ENT_QUOTES, 'UTF-8') ?>" title="Ver historial">
                                                <i class="ti ti-history" aria-hidden="true"></i>
                                            </button>
                                        </form>
                                    </div>
                                </th>
                                <?php foreach ($weekDates as $day):
                                    $date = (string) ($day['date'] ?? '');
                                    $weekdayUpper = strtoupper((string) ($day['weekday'] ?? ''));
                                    $isWeekend = in_array($weekdayUpper, ['SABADO', 'DOMINGO'], true);
                                    $cell = is_array($row['cells'][$date] ?? null) ? $row['cells'][$date] : [];
                                    $cellStatus = (string) ($cell['status'] ?? 'unknown');
                                    $assignment = is_array($cell['assignment'] ?? null) ? $cell['assignment'] : [];
                                    $template = is_array($cell['template'] ?? null) ? $cell['template'] : [];
                                    $templateName = $template !== [] ? $templateOptionLabel($template) : '';
                                    $tplKey = $template !== [] ? \App\Services\ChecadorScheduleCalendarPresenter::templateKey($template) : '';
                                    $abbrMeta = $tplKey !== '' && isset($abbrByKey[$tplKey]) ? $abbrByKey[$tplKey] : null;
                                    $abbrCode = $abbrMeta !== null ? $abbrMeta['code'] : 'Hor';
                                    $temporary = strtoupper((string) ($assignment['tipo_asignacion'] ?? '')) === 'TEMPORAL';
                                    $cellVerified = isset($verifiedSet[$date]) && ($row['has_versioned_membership'] ?? false) === true;
                                    $cellLabel = match ($cellStatus) {
                                        'assigned' => $templateName !== '' ? $templateName : 'Horario registrado',
                                        'rest' => 'Descanso',
                                        'unassigned' => 'Sin horario',
                                        'unknown' => $cellVerified ? 'Información no verificable' : 'Adscripción pendiente',
                                        default => 'Revisar asignación',
                                    };
                                    $habitualCell = is_array($habitualRowsById[$workerId]['cells'][$date] ?? null)
                                        ? $habitualRowsById[$workerId]['cells'][$date] : [];
                                    $habitualTemplate = is_array($habitualCell['template'] ?? null) ? $habitualCell['template'] : [];
                                    $habitualCellStatus = (string) ($habitualCell['status'] ?? 'unknown');
                                    $habitualLabel = match ($habitualCellStatus) {
                                        'assigned' => $templateOptionLabel($habitualTemplate),
                                        'rest' => 'Descanso',
                                        'unassigned' => 'Sin horario',
                                        default => 'No verificable',
                                    };
                                    $assignmentType = strtoupper((string) ($assignment['tipo_asignacion'] ?? 'HABITUAL'));
                                    $cellIsNight = $cellStatus === 'assigned'
                                        && strtoupper((string) ($template['tipo_turno'] ?? '')) === 'NOCTURNO';
                                    $cellTypeLabel = match ($cellStatus) {
                                        'assigned' => $assignmentType === 'TEMPORAL' ? 'Cambio temporal' : 'Horario habitual',
                                        'rest' => $assignmentType === 'TEMPORAL' ? 'Descanso temporal' : 'Descanso habitual',
                                        'unassigned' => 'Sin horario',
                                        'unknown' => $cellVerified ? 'Información no verificable' : 'Adscripción pendiente',
                                        default => 'Información no verificable',
                                    };
                                    if ($cellIsNight) $cellTypeLabel .= ' · Turno nocturno';
                                    $cellIsFuture = $todayLocal !== '' && $date > $todayLocal;
                                    $cellCanEdit = $canManage && $cellVerified && $cellIsFuture;
                                    $periodContext = $calendarPeriodsByDate[$date] ?? [
                                        'year' => (int) ($period['year'] ?? 0), 'number' => (int) ($period['number'] ?? 0),
                                        'type' => (string) ($period['type'] ?? ''), 'start_date' => (string) ($period['start_date'] ?? ''),
                                        'end_date' => (string) ($period['end_date'] ?? ''),
                                    ];
                                    $btnStateClass = match ($cellStatus) {
                                        'assigned' => $temporary ? 'rol07-shift-temporary' : ($cellIsNight ? 'rol07-shift-night' : 'rol07-shift-habitual'),
                                        'rest' => $temporary ? 'rol07-shift-temporary' : 'rol07-shift-rest',
                                        'unassigned' => 'rol07-shift-empty',
                                        default => 'rol07-shift-unknown',
                                    };
                                    $cellTooltip = $cellLabel . ' · ' . $cellTypeLabel;
                                    ?>
                                    <td class="text-center text-nowrap<?= $isWeekend ? ' rol07-day-weekend' : '' ?><?= isset($visibleDateSet[$date]) ? '' : ' d-none' ?>" data-schedule-period-date="<?= htmlspecialchars($date, ENT_QUOTES, 'UTF-8') ?>">
                                        <button type="button" class="rol07-cell-btn <?= $btnStateClass ?>" title="<?= htmlspecialchars($cellTooltip, ENT_QUOTES, 'UTF-8') ?>" data-schedule-cell-open data-schedule-editable="<?= $cellCanEdit ? '1' : '0' ?>" data-schedule-worker-name="<?= htmlspecialchars($workerName, ENT_QUOTES, 'UTF-8') ?>" data-schedule-selected-date="<?= htmlspecialchars($date, ENT_QUOTES, 'UTF-8') ?>" data-schedule-view-effective="<?= htmlspecialchars($cellLabel, ENT_QUOTES, 'UTF-8') ?>" data-schedule-view-type="<?= htmlspecialchars($cellTypeLabel, ENT_QUOTES, 'UTF-8') ?>" data-schedule-view-habitual="<?= htmlspecialchars($habitualLabel, ENT_QUOTES, 'UTF-8') ?>" data-schedule-view-future="<?= $cellIsFuture ? '1' : '0' ?>" data-schedule-view-night="<?= $cellIsNight ? '1' : '0' ?>" aria-label="<?= htmlspecialchars($workerName . ', ' . $date . ', ' . $cellLabel . ', ' . $cellTypeLabel, ENT_QUOTES, 'UTF-8') ?>"<?= $cellCanEdit ? ' data-schedule-change-open data-schedule-worker-id="' . $workerId . '" data-schedule-current="' . htmlspecialchars($cellLabel, ENT_QUOTES, 'UTF-8') . '" data-schedule-period-year="' . (int) ($periodContext['year'] ?? 0) . '" data-schedule-period-number="' . (int) ($periodContext['number'] ?? 0) . '" data-schedule-period-type="' . htmlspecialchars((string) ($periodContext['type'] ?? ''), ENT_QUOTES, 'UTF-8') . '" data-schedule-period-start="' . htmlspecialchars((string) ($periodContext['start_date'] ?? ''), ENT_QUOTES, 'UTF-8') . '" data-schedule-period-end="' . htmlspecialchars((string) ($periodContext['end_date'] ?? ''), ENT_QUOTES, 'UTF-8') . '" data-schedule-change-intent="' . ($cellStatus === 'unassigned' ? 'initial' : 'update') . '"' : '' ?>>
                                            <?php if ($cellStatus === 'rest'): ?>
                                                <?php if ($temporary): ?><i class="ti ti-clock-edit" aria-hidden="true"></i><?php endif; ?>
                                                <span class="rol07-cell-code">Descanso</span>
                                            <?php elseif ($cellStatus === 'unassigned'): ?>
                                                <span aria-hidden="true">—</span>
                                            <?php elseif ($cellStatus === 'assigned'): ?>
                                                <?php if ($temporary): ?><i class="ti ti-clock-edit" aria-hidden="true"></i><?php elseif ($cellIsNight): ?><i class="ti ti-moon" aria-hidden="true"></i><?php endif; ?>
                                                <span class="rol07-cell-code"><?= htmlspecialchars($abbrCode, ENT_QUOTES, 'UTF-8') ?></span>
                                            <?php else: ?>
                                                <span aria-hidden="true">◌</span>
                                            <?php endif; ?>
                                        </button>
                                    </td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    <p class="small text-muted p-3 mb-0 d-none" data-schedule-no-results>No hay colaboradores que coincidan con los filtros aplicados.</p>
                <?php endif; ?>
            </div>

            <div class="card-footer bg-transparent py-2 px-3">
                <div class="d-flex flex-wrap align-items-center gap-3 small text-body-secondary">
                    <span class="d-inline-flex align-items-center gap-1"><span class="rol07-legend-swatch rol07-shift-habitual" aria-hidden="true"></span>Habitual</span>
                    <span class="d-inline-flex align-items-center gap-1"><span class="rol07-legend-swatch rol07-shift-night" aria-hidden="true"><i class="ti ti-moon" style="font-size:.6rem;"></i></span>Nocturno</span>
                    <span class="d-inline-flex align-items-center gap-1"><span class="rol07-legend-swatch rol07-shift-temporary" aria-hidden="true"></span>Temporal</span>
                    <span class="d-inline-flex align-items-center gap-1"><span class="rol07-legend-swatch rol07-shift-rest" aria-hidden="true"></span>Descanso</span>
                    <span class="d-inline-flex align-items-center gap-1"><span class="rol07-legend-swatch rol07-shift-empty border" aria-hidden="true">—</span>Sin horario</span>
                    <span class="d-inline-flex align-items-center gap-1"><span class="rol07-legend-swatch rol07-shift-unknown" aria-hidden="true">◌</span>Por confirmar / no verificable</span>
                </div>
                <?php if ($usedCatalogLegend !== []): ?>
                    <div class="d-flex flex-wrap gap-1 mt-2 pt-2 border-top" aria-label="Clave de abreviaturas de horarios">
                        <?php foreach ($usedCatalogLegend as $legendItem): ?>
                            <span class="badge text-bg-light border fw-normal text-body py-1 px-2">
                                <strong class="me-1"><?= htmlspecialchars($legendItem['code'], ENT_QUOTES, 'UTF-8') ?></strong>
                                <span class="text-body-secondary"><?= htmlspecialchars($legendItem['full_label'], ENT_QUOTES, 'UTF-8') ?></span>
                            </span>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </section>
        </div>
    </div>

    <div class="modal fade" id="schedule-cell-details-modal" tabindex="-1" aria-labelledby="schedule-cell-details-title" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
            <div class="modal-header bg-primary text-white"><div><h2 class="modal-title fs-5 text-white" id="schedule-cell-details-title">Detalle del horario</h2><div class="small text-white" data-schedule-details-person></div></div><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button></div>
            <div class="modal-body"><div class="small text-body-secondary mb-3" data-schedule-details-date></div><span class="badge text-bg-info d-none mb-3" data-schedule-details-future>Programación futura</span><dl class="row mb-0"><dt class="col-sm-5">Horario efectivo</dt><dd class="col-sm-7" data-schedule-details-effective></dd><dt class="col-sm-5">Tipo de programación</dt><dd class="col-sm-7" data-schedule-details-type></dd><dt class="col-sm-5">Horario habitual</dt><dd class="col-sm-7" data-schedule-details-habitual></dd></dl></div>
            <div class="modal-footer"><button type="button" class="btn btn-outline-primary" data-bs-dismiss="modal">Cerrar</button></div>
        </div></div>
    </div>

    <?php if (($canEditSchedules ?? false) === true && $roleBatchRoster !== [] && $roleBatchDateAvailable):
        $roleBatchTemplates = [];
        foreach ($templates ?? [] as $template) if ((int) ($template['es_activo'] ?? 0) === 1) $roleBatchTemplates[] = ['id' => (int) $template['id'], 'label' => $templateOptionLabel($template)];
    ?>
        <script type="application/json" id="habitual-role-batch-roster"><?= $safeJson($roleBatchRoster) ?></script><script type="application/json" id="habitual-role-batch-templates"><?= $safeJson($roleBatchTemplates) ?></script>
        <section class="card mb-3 d-none" id="habitual-role-batch-modal" data-read-url="/departamento-operativo/recursos-humanos/checador/programacion-semanal/roles/readback" data-save-url="/departamento-operativo/recursos-humanos/checador/programacion-semanal/roles/guardar" data-role-review-url="/departamento-operativo/recursos-humanos/checador/programacion-semanal/roles/confirmar" data-role-review-key="<?= htmlspecialchars((string) ($roleReviewIdempotencyKey ?? ''), ENT_QUOTES, 'UTF-8') ?>" data-role-review-ready="<?= ($roleReviewSummary['snapshot_ready'] ?? false) === true ? '1' : '0' ?>" data-workplace-id="<?= (int) $selectedWorkplaceId ?>" data-period-year="<?= (int) ($period['year'] ?? 0) ?>" data-period-number="<?= (int) ($period['number'] ?? 0) ?>" data-period-type="<?= htmlspecialchars((string) ($period['type'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" data-period-start="<?= htmlspecialchars($rolePeriodStart, ENT_QUOTES, 'UTF-8') ?>" data-period-end="<?= htmlspecialchars($rolePeriodEnd, ENT_QUOTES, 'UTF-8') ?>" data-default-start="<?= htmlspecialchars($roleBatchDefaultStart, ENT_QUOTES, 'UTF-8') ?>" aria-labelledby="habitual-role-batch-title" aria-hidden="true">
            <div class="card-header bg-primary text-white py-2 px-3 d-flex flex-wrap align-items-center justify-content-between gap-2">
                <div><h2 class="h5 text-white mb-0" id="habitual-role-batch-title">Crear rol</h2><div class="small text-white-50" data-role-batch-description></div></div>
                <button type="button" class="btn btn-light btn-sm text-primary fw-semibold d-inline-flex align-items-center gap-1" data-role-batch-close><i class="ti ti-arrow-left" aria-hidden="true"></i><span>Regresar al calendario</span></button>
            </div>
                <form id="habitual-role-batch-form" method="post" action="/departamento-operativo/recursos-humanos/checador/programacion-semanal/roles/guardar" data-habitual-role-form><div class="card-body py-3 px-3">
                    <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars(\App\Core\CsrfToken::token(), ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="workplace_id" value="<?= (int) $selectedWorkplaceId ?>"><input type="hidden" name="period_year" value="<?= (int) ($period['year'] ?? 0) ?>"><input type="hidden" name="period_number" value="<?= (int) ($period['number'] ?? 0) ?>"><input type="hidden" name="period_start" value="<?= htmlspecialchars($rolePeriodStart, ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="period_end" value="<?= htmlspecialchars($rolePeriodEnd, ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="mode" value="initial" data-role-mode><input type="hidden" name="idempotency_key" value="" data-role-idempotency>
                    <div class="d-flex flex-wrap align-items-end justify-content-between gap-2 pb-2 mb-3 border-bottom">
                        <div><strong class="fs-4 text-body" data-role-batch-period><?= htmlspecialchars($periodTitle, ENT_QUOTES, 'UTF-8') ?></strong><div class="small text-body-secondary" data-role-batch-period-range><?= htmlspecialchars($periodDateRange, ENT_QUOTES, 'UTF-8') ?></div></div>
                        <div class="d-flex flex-wrap align-items-end gap-2">
                            <div><label class="form-label small mb-1 fw-medium" for="habitual-role-batch-start">Fecha de inicio</label><input type="date" class="form-control form-control-sm" id="habitual-role-batch-start" data-role-batch-start min="<?= htmlspecialchars((string) $roleBatchDefaultStart, ENT_QUOTES, 'UTF-8') ?>" max="<?= htmlspecialchars($rolePeriodEnd, ENT_QUOTES, 'UTF-8') ?>" value="<?= htmlspecialchars((string) $roleBatchDefaultStart, ENT_QUOTES, 'UTF-8') ?>"></div>
                            <span class="small text-body-secondary pb-1" data-role-batch-start-note>El horario elegido se aplicará desde esta fecha.</span>
                        </div>
                    </div>
                    <div class="row g-2 align-items-end mb-2">
                        <div class="col-12 col-lg-3">
                            <label class="form-label small mb-1 fw-medium" for="habitual-role-worker-search">Buscar colaborador</label>
                            <div class="rol07-search-wrap">
                                <i class="ti ti-search" aria-hidden="true"></i>
                                <input class="form-control form-control-sm" type="search" id="habitual-role-worker-search" data-role-worker-search placeholder="Nombre o N.º">
                            </div>
                        </div>
                        <div class="col-12 col-lg-9">
                            <div class="d-flex flex-wrap align-items-end justify-content-lg-end gap-2" data-role-group-controls>
                                <div>
                                    <label class="form-label small mb-1 fw-medium" for="role-group-main">Aplicar a seleccionados (<span data-role-selected-count>0</span>)</label>
                                    <select class="form-select form-select-sm" id="role-group-main" data-role-group-main><option value="">Seleccionar horario</option><?php foreach ($roleBatchTemplates as $template): ?><option value="<?= (int) $template['id'] ?>"><?= htmlspecialchars($template['label'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select>
                                </div>
                                <fieldset class="mb-0">
                                    <legend class="form-label small mb-1 fw-medium">Descansos grupales</legend>
                                    <div class="d-flex flex-nowrap gap-1 rol07-rest-days"><?php foreach (['LUNES' => ['L', 'Lunes'], 'MARTES' => ['M', 'Martes'], 'MIERCOLES' => ['X', 'Miércoles'], 'JUEVES' => ['J', 'Jueves'], 'VIERNES' => ['V', 'Viernes'], 'SABADO' => ['S', 'Sábado'], 'DOMINGO' => ['D', 'Domingo']] as $weekday => [$shortLabel, $fullDay]): ?><input class="btn-check" type="checkbox" id="role-group-rest-<?= $weekday ?>" data-role-group-rest="<?= $weekday ?>" disabled><label class="btn btn-outline-secondary btn-sm rol07-rest-btn" for="role-group-rest-<?= $weekday ?>" title="<?= $fullDay ?>"><?= $shortLabel ?></label><?php endforeach; ?></div>
                                </fieldset>
                                <button class="btn btn-outline-primary btn-sm" type="button" data-role-group-apply disabled>Aplicar</button>
                            </div>
                        </div>
                    </div>
                    <div class="table-responsive border rounded-2"><table class="table table-sm table-hover align-middle mb-0 rol07-batch-table" data-portal-table-selection="false" data-role-batch-table><colgroup><col class="rol07-batch-col-person"><col class="rol07-batch-col-current"><col class="rol07-batch-col-new"><col class="rol07-batch-col-rest"></colgroup><thead><tr><th scope="col">Colaborador</th><th scope="col">Horario vigente</th><th scope="col">Nuevo horario y variaciones</th><th scope="col">Descanso</th></tr></thead><tbody data-role-batch-rows><tr><td colspan="4" class="text-muted text-center py-3">Se leerá la programación persistida al abrir.</td></tr></tbody></table></div>
                    <div class="form-check mt-3"><input class="form-check-input" type="checkbox" id="habitual-role-confirm" name="confirm_action" value="1" required><label class="form-check-label" for="habitual-role-confirm">Confirmo los cambios de horario y descanso.</label></div>
                    <?php if ($reviewReminderVisible && ($summaryCounts['pending'] > 0 || $summaryCounts['unverified'] > 0)): ?><div class="alert alert-warning mt-3 mb-0 py-2" role="status"><?php if ($summaryCounts['pending'] > 0): ?><?= (int) $summaryCounts['pending'] ?> personas seguirán pendientes de programación. <?php endif; ?><?php if ($summaryCounts['unverified'] > 0): ?><?= (int) $summaryCounts['unverified'] ?> adscripciones requieren confirmación; no se habilitarán cambios para ellas.<?php endif; ?></div><?php endif; ?>
                    <div class="alert alert-danger mt-3 mb-0 d-none" role="alert" data-role-batch-error></div><div class="alert alert-success mt-3 mb-0 d-none" role="status" data-role-batch-status></div>
                </div></form>
                <div class="card-footer d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <?php if ($reviewReminderVisible && ($roleReviewSummary['snapshot_ready'] ?? false) === true && is_string($roleReviewIdempotencyKey ?? null) && $roleReviewIdempotencyKey !== ''): ?>
                        <form method="post" action="/departamento-operativo/recursos-humanos/checador/programacion-semanal/roles/confirmar" data-role-period-review-form>
                            <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars(\App\Core\CsrfToken::token(), ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="workplace_id" value="<?= (int) $selectedWorkplaceId ?>"><input type="hidden" name="period_year" value="<?= (int) ($period['year'] ?? 0) ?>"><input type="hidden" name="period_number" value="<?= (int) ($period['number'] ?? 0) ?>"><input type="hidden" name="period_start" value="<?= htmlspecialchars($rolePeriodStart, ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="period_end" value="<?= htmlspecialchars($rolePeriodEnd, ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="cadence" value="<?= ($period['type'] ?? '') === 'week' ? 'SEMANAL' : 'QUINCENAL' ?>"><input type="hidden" name="idempotency_key" value="<?= htmlspecialchars((string) $roleReviewIdempotencyKey, ENT_QUOTES, 'UTF-8') ?>">
                            <div class="form-check form-check-inline"><input class="form-check-input" type="checkbox" name="confirm_action" id="role-period-review-confirm-modal" value="1" required><label class="form-check-label small" for="role-period-review-confirm-modal">Ya revisé el periodo</label></div><button class="btn btn-outline-primary btn-sm" type="submit" aria-label="Confirmar revisión del rol sin cambios" data-role-period-review-submit>Confirmar revisión sin cambios</button>
                            <span class="visually-hidden" data-role-period-review-error></span><span class="visually-hidden" data-role-period-review-status></span>
                        </form>
                    <?php endif; ?>
                    <button type="submit" form="habitual-role-batch-form" class="btn btn-primary" data-role-batch-submit disabled>Guardar cambios</button>
                </div>
        </section>
    <?php endif; ?>

    <?php if (($canEditSchedules ?? false) === true && ($assignableWorkers ?? []) !== []): ?>
        <div class="modal fade" id="schedule-change-modal" data-read-url="/departamento-operativo/recursos-humanos/checador/programacion-semanal/roles/readback" data-save-url="/departamento-operativo/recursos-humanos/checador/programacion-semanal/roles/guardar" data-range-url="/departamento-operativo/recursos-humanos/checador/programacion-semanal/asignaciones/temporal-rango" data-workplace-id="<?= (int) $selectedWorkplaceId ?>" data-period-year="<?= (int) ($period['year'] ?? 0) ?>" data-period-number="<?= (int) ($period['number'] ?? 0) ?>" data-period-type="<?= htmlspecialchars((string) ($period['type'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" data-period-start="<?= htmlspecialchars($rolePeriodStart, ENT_QUOTES, 'UTF-8') ?>" data-period-end="<?= htmlspecialchars($rolePeriodEnd, ENT_QUOTES, 'UTF-8') ?>" data-default-start="<?= htmlspecialchars($roleBatchDefaultStart, ENT_QUOTES, 'UTF-8') ?>" data-today-local="<?= htmlspecialchars($todayLocal, ENT_QUOTES, 'UTF-8') ?>" tabindex="-1" aria-labelledby="schedule-change-title" aria-hidden="true">
            <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
                <form method="post" class="modal-content" data-schedule-change-form>
                    <div class="modal-header bg-primary text-white flex-shrink-0"><div><h2 class="modal-title fs-5 text-white" id="schedule-change-title">Cambiar horario</h2><div class="small text-white-50">Para <strong class="text-white" data-change-worker-name></strong></div><div class="small text-white" data-change-selected-date></div></div><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button></div>
                    <div class="modal-body">
                        <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars(\App\Core\CsrfToken::token(), ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="workplace_id" value="<?= (int) $selectedWorkplaceId ?>"><input type="hidden" name="worker_id" value="" data-change-worker-id><input type="hidden" name="period_year" value="<?= (int) ($period['year'] ?? 0) ?>"><input type="hidden" name="period_number" value="<?= (int) ($period['number'] ?? 0) ?>"><input type="hidden" name="period_start" value="<?= htmlspecialchars($rolePeriodStart, ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="period_end" value="<?= htmlspecialchars($rolePeriodEnd, ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="idempotency_key" value="" data-change-key>
                        <div class="alert alert-light border py-2 mb-3" data-change-current-wrap><div class="d-flex justify-content-between align-items-start gap-2"><div><span class="small text-body-secondary">Horario efectivo</span><div class="fw-semibold text-body" data-change-current></div></div><div class="d-flex flex-wrap gap-1"><span class="badge text-bg-dark d-none" data-change-night>Nocturno</span><span class="badge text-bg-info d-none" data-change-future>Programación futura</span></div></div><div class="small text-body-secondary mt-2">Horario habitual: <span class="fw-semibold text-body" data-change-habitual></span></div></div>
                        <div class="small text-body-secondary d-none mb-3" data-change-group-summary></div>
                        <fieldset class="mb-3" data-change-mode-group><legend class="form-label fs-6 mb-2">Tipo de cambio</legend><div class="d-flex flex-wrap gap-3"><div class="form-check"><input class="form-check-input" type="radio" name="change_mode" id="change-mode-habitual" value="habitual" checked data-change-mode><label class="form-check-label" for="change-mode-habitual">Cambiar horario habitual</label></div><div class="form-check" data-change-temporary-choice><input class="form-check-input" type="radio" name="change_mode" id="change-mode-temporary" value="temporary" data-change-mode><label class="form-check-label" for="change-mode-temporary">Cambiar horario temporalmente</label></div></div></fieldset>
                        <section data-change-panel="habitual">
                            <label class="form-label" for="schedule-change-main-template">Horario autorizado</label>
                            <select class="form-select mb-3" id="schedule-change-main-template" required data-change-main-template><option value="">Selecciona un horario</option><?php foreach ($templates ?? [] as $template): if ((int) ($template['es_activo'] ?? 0) !== 1) continue; ?><option value="<?= (int) $template['id'] ?>"><?= htmlspecialchars($templateOptionLabel($template), ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select>
                            <fieldset class="mb-3"><legend class="form-label fs-6 mb-1">Días de descanso</legend><div class="form-text mb-2" data-change-rest-hint>Elige los días de descanso; ninguno está preseleccionado.</div><div class="d-flex flex-wrap flex-sm-nowrap gap-1" role="group" aria-label="Seleccionar los días de descanso"><?php foreach (['LUNES' => 'Lun', 'MARTES' => 'Mar', 'MIERCOLES' => 'Mié', 'JUEVES' => 'Jue', 'VIERNES' => 'Vie', 'SABADO' => 'Sáb', 'DOMINGO' => 'Dom'] as $weekday => $shortLabel): ?><input class="btn-check" type="checkbox" id="schedule-change-rest-<?= $weekday ?>" data-change-rest-day="<?= $weekday ?>"><label class="btn btn-outline-secondary btn-sm" for="schedule-change-rest-<?= $weekday ?>"><?= $shortLabel ?></label><?php endforeach; ?></div></fieldset>
                            <details class="mb-3" data-change-variations><summary class="text-primary pointer fw-medium">Definir variaciones por día</summary><div class="row g-2 mt-2 p-2 rounded-2 bg-body-tertiary border"><?php foreach (['LUNES' => 'Lunes', 'MARTES' => 'Martes', 'MIERCOLES' => 'Miércoles', 'JUEVES' => 'Jueves', 'VIERNES' => 'Viernes', 'SABADO' => 'Sábado', 'DOMINGO' => 'Domingo'] as $weekday => $label): ?><div class="col-6 col-md-4"><label class="form-label small fw-semibold mb-1" for="schedule-change-variation-<?= $weekday ?>"><?= $label ?></label><select class="form-select form-select-sm" id="schedule-change-variation-<?= $weekday ?>" data-change-weekday="<?= $weekday ?>"><option value="MAIN">Usar horario principal</option><?php foreach ($templates ?? [] as $template): if ((int) ($template['es_activo'] ?? 0) !== 1) continue; ?><option value="<?= (int) $template['id'] ?>"><?= htmlspecialchars($templateOptionLabel($template), ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?><option value="REST">Descanso</option></select></div><?php endforeach; ?></div></details>
                            <label class="form-label" for="schedule-change-effective-start">Fecha de inicio</label><input class="form-control" type="date" id="schedule-change-effective-start" name="effective_start_date" min="<?= htmlspecialchars((string) $roleBatchDefaultStart, ENT_QUOTES, 'UTF-8') ?>" max="<?= htmlspecialchars($rolePeriodEnd, ENT_QUOTES, 'UTF-8') ?>" required data-change-effective-start>
                            <div class="form-text mt-2">El horario habitual continúa hasta que otro lo sustituya.</div>
                        </section>
                        <section data-change-panel="temporary" class="d-none">
                            <label class="form-label" for="schedule-change-temporary-template">Horario temporal autorizado o descanso</label><select class="form-select mb-3" id="schedule-change-temporary-template" name="template_id" disabled required><option value="">Selecciona un horario</option><?php foreach ($templates ?? [] as $template): if ((int) ($template['es_activo'] ?? 0) !== 1) continue; ?><option value="<?= (int) $template['id'] ?>"><?= htmlspecialchars($templateOptionLabel($template), ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?><option value="REST">Descanso durante todo el rango</option></select>
                            <div class="row g-3 mb-3"><div class="col-md-6"><label class="form-label" for="schedule-change-start">Fecha de inicio</label><input class="form-control" type="date" id="schedule-change-start" name="start_date" min="<?= htmlspecialchars((string) $roleBatchDefaultStart, ENT_QUOTES, 'UTF-8') ?>" disabled required data-change-range-start></div><div class="col-md-6"><label class="form-label" for="schedule-change-end">Fecha de término (incluida)</label><input class="form-control" type="date" id="schedule-change-end" name="end_date" min="<?= htmlspecialchars((string) $roleBatchDefaultStart, ENT_QUOTES, 'UTF-8') ?>" disabled required data-change-range-end></div></div>
                            <div class="form-text mb-3">El rango puede cruzar semanas, quincenas, meses y años. Si ambas fechas son iguales, el cambio aplica solo ese día.</div>
                            <div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="schedule-change-preserve-rests" name="preserve_habitual_rests" value="1" checked disabled data-change-preserve-rests><label class="form-check-label" for="schedule-change-preserve-rests">Conservar descansos habituales</label></div>
                            <fieldset class="mb-3" data-change-temp-rest-wrap><legend class="form-label fs-6 mb-1">Descansos temporales</legend><div class="form-text mb-2">Selecciona días adicionales de descanso dentro del intervalo.</div><div class="d-flex flex-wrap flex-sm-nowrap gap-1" role="group" aria-label="Descansos temporales"><?php foreach (['LUNES' => 'Lun', 'MARTES' => 'Mar', 'MIERCOLES' => 'Mié', 'JUEVES' => 'Jue', 'VIERNES' => 'Vie', 'SABADO' => 'Sáb', 'DOMINGO' => 'Dom'] as $weekday => $shortLabel): ?><input class="btn-check" type="checkbox" id="schedule-change-temp-rest-<?= $weekday ?>" name="temporary_rest_weekdays[]" value="<?= $weekday ?>" disabled data-change-temp-rest="<?= $weekday ?>"><label class="btn btn-outline-secondary btn-sm" for="schedule-change-temp-rest-<?= $weekday ?>"><?= $shortLabel ?></label><?php endforeach; ?></div></fieldset>
                            <div class="alert alert-light border py-2 mb-0 small text-body">El rango incluye ambas fechas. Después del último día, continúa el horario habitual vigente.</div>
                        </section>
                        <div class="form-check mt-3"><input class="form-check-input" type="checkbox" id="schedule-change-confirm" name="confirm_action" value="1" required data-change-confirm><label class="form-check-label" for="schedule-change-confirm">Confirmo el cambio indicado.</label></div>
                        <div class="alert alert-danger mt-3 mb-0 d-none" role="alert" data-change-error></div><div class="alert alert-success mt-3 mb-0 d-none" role="status" data-change-status></div>
                    </div>
                    <div class="modal-footer flex-shrink-0"><button class="btn btn-outline-secondary" type="button" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary" type="submit" data-change-submit disabled>Guardar horario</button></div>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <?php if (($canEditSchedules ?? false) === true && ($assignableWorkers ?? []) !== []): ?>
        <div class="modal fade" id="schedule-rotation-preview-modal" tabindex="-1" aria-labelledby="schedule-rotation-preview-title" aria-hidden="true"><div class="modal-dialog modal-xl modal-dialog-scrollable"><div class="modal-content">
            <div class="modal-header modal-colored-header bg-primary text-white"><h2 class="modal-title text-white h5" id="schedule-rotation-preview-title">Rotación de turnos</h2><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button></div>
            <form data-schedule-rotation-form data-confirm-action="/departamento-operativo/recursos-humanos/checador/programacion-semanal/rotacion/confirmar" action="/departamento-operativo/recursos-humanos/checador/programacion-semanal/rotacion/preview" method="post"><div class="modal-body">
                <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars(\App\Core\CsrfToken::token(), ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="workplace_id" value="<?= (int) $selectedWorkplaceId ?>"><input type="hidden" name="horizon" value="FOUR_WEEKS" data-rotation-horizon>
                <div class="row g-3"><div class="col-12 col-lg-5"><label class="form-label" for="rotation-worker-search">Buscar colaboradores</label><input class="form-control mb-2" type="search" id="rotation-worker-search" data-rotation-worker-search><label class="form-label" for="rotation-workers">Colaboradores con adscripción verificada</label><select class="form-select" id="rotation-workers" name="worker_ids[]" multiple size="8" required><?php foreach ($assignableWorkers as $worker): ?><option value="<?= (int) ($worker['worker_id'] ?? 0) ?>"><?= htmlspecialchars((string) ($worker['full_name'] ?? 'Colaborador'), ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></div>
                    <div class="col-12 col-lg-7"><div class="row g-3"><div class="col-md-6"><label class="form-label" for="rotation-start-date">Fecha de inicio</label><input class="form-control" type="date" id="rotation-start-date" name="start_date" min="<?= htmlspecialchars((string) ($todayLocal ?? ''), ENT_QUOTES, 'UTF-8') ?>" required></div><div class="col-md-6"><label class="form-label" for="rotation-mode">Frecuencia</label><select class="form-select" id="rotation-mode" name="mode"><option value="EVERY_7_DAYS">Cada 7 días</option><option value="EVERY_14_DAYS">Cada 14 días</option><option value="EVERY_15_DAYS">Cada 15 días</option><option value="CALENDAR_FORTNIGHT">Quincena calendario</option><option value="FIXED">Turno fijo</option></select></div><div class="col-12"><label class="form-label">Horarios autorizados</label><div class="row g-2" data-rotation-sequence><?php for ($slot = 1; $slot <= 4; $slot++): ?><div class="col-sm-6" data-rotation-slot="<?= $slot ?>"><select class="form-select" data-rotation-template <?= $slot <= 2 ? 'required' : '' ?>><option value="">Turno <?= $slot ?></option><?php foreach ($templates ?? [] as $template): if ((int) ($template['es_activo'] ?? 0) !== 1) continue; ?><option value="<?= (int) $template['id'] ?>"><?= htmlspecialchars($templateOptionLabel($template), ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></div><?php endfor; ?></div></div><div class="col-md-6" data-rotation-group-offset><label class="form-label" for="rotation-group-offset">Turno inicial</label><select class="form-select" id="rotation-group-offset" data-rotation-group-offset-select><option value="0">Primera plantilla</option></select></div><div class="col-md-6"><label class="form-label" for="rotation-horizon-label">Duración</label><input class="form-control" id="rotation-horizon-label" value="4 semanas" readonly data-rotation-horizon-label></div></div></div></div>
                <div class="mt-3"><label class="form-label" for="rotation-reason">Motivo</label><input class="form-control" type="text" id="rotation-reason" name="reason" maxlength="255" required></div><div class="mt-3" data-rotation-worker-offsets></div><div class="alert alert-danger mt-3 mb-0 d-none" role="alert" data-rotation-error></div><div class="mt-3 d-none" data-rotation-result></div>
            </div><div class="modal-footer"><button class="btn btn-outline-secondary" type="button" data-bs-dismiss="modal">Cerrar</button><button class="btn btn-primary" type="submit" data-rotation-preview-button>Vista previa</button><button class="btn btn-primary" type="button" data-rotation-confirm-button disabled>Confirmar programación</button></div></form>
        </div></div></div>
    <?php endif; ?>
</div>
