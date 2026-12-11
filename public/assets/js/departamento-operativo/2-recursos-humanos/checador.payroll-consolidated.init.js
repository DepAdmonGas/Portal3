(function () {
    'use strict';

    var section = document.getElementById('payroll-consolidated-section');
    if (!section) return;

    var endpoint = section.dataset.consolidatedEndpoint || '';
    var workplaceId = section.dataset.workplaceId || '';
    var csrfToken = section.dataset.csrfToken || '';

    var workerEl = document.getElementById('payroll-consolidated-worker');
    var prevBtn = document.getElementById('payroll-prev-btn');
    var currentBtn = document.getElementById('payroll-current-btn');
    var nextBtn = document.getElementById('payroll-next-btn');
    var loadBtn = document.getElementById('payroll-load-btn');

    var periodBadge = document.getElementById('payroll-period-badge');
    var periodRange = document.getElementById('payroll-period-range');
    var periodState = document.getElementById('payroll-period-state');
    var errorBox = document.getElementById('payroll-consolidated-error');
    var loadingBox = document.getElementById('payroll-consolidated-loading');
    var resultsBox = document.getElementById('payroll-consolidated-results');
    var attentionBanner = document.getElementById('payroll-attention-banner');
    var kpisBox = document.getElementById('payroll-consolidated-kpis');
    var bodyEl = document.getElementById('payroll-consolidated-body');
    var footEl = document.getElementById('payroll-consolidated-foot');

    var xlsxForm = document.getElementById('payroll-xlsx-form');
    var xlsxFormat = document.getElementById('payroll-xlsx-format');
    var xlsxAnchor = document.getElementById('payroll-xlsx-anchor');
    var xlsxWorker = document.getElementById('payroll-xlsx-worker');
    var corpBtn = document.getElementById('payroll-xlsx-corporate-btn');
    var corpItem = document.getElementById('payroll-xlsx-corporate-item');
    var techItem = document.getElementById('payroll-xlsx-technical-item');

    var detailModalEl = document.getElementById('payroll-worker-detail-modal');
    var detailTitle = document.getElementById('payroll-worker-detail-title');
    var detailSubtitle = document.getElementById('payroll-worker-detail-subtitle');
    var detailBody = document.getElementById('payroll-worker-detail-body');

    // Sync Buscar comparación modal inputs with current consolidated period (§6)
    var modalYearInput = document.getElementById('comparison-year');
    var modalPeriodInput = document.getElementById('comparison-period');

    var state = {
        anchorDate: '',
        prevAnchor: '',
        nextAnchor: '',
        requestSeq: 0,
        lastData: null,
        rowsByWorkerId: {}
    };

    function esc(v) {
        return String(v == null ? '' : v).replace(/[&<>"']/g, function (ch) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch];
        });
    }

    function naturalPeriodRange(start, end) {
        var parse = function (value) {
            var match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(value || ''));
            if (!match) return null;
            var year = Number(match[1]);
            var month = Number(match[2]);
            var day = Number(match[3]);
            var date = new Date(Date.UTC(year, month - 1, day));
            if (date.getUTCFullYear() !== year || date.getUTCMonth() + 1 !== month || date.getUTCDate() !== day) return null;
            return { year: year, month: month, day: day };
        };
        var from = parse(start);
        var to = parse(end);
        if (!from || !to || String(end) < String(start)) return '';
        var months = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
        if (from.year === to.year && from.month === to.month) return 'Del ' + from.day + ' al ' + to.day + ' de ' + months[to.month] + '.';
        var fromLabel = from.day + ' de ' + months[from.month];
        var toLabel = to.day + ' de ' + months[to.month];
        if (from.year !== to.year) {
            fromLabel += ' de ' + from.year;
            toLabel += ' de ' + to.year;
        }
        return 'Del ' + fromLabel + ' al ' + toLabel + '.';
    }

    function naturalPeriodTitle(period) {
        var type = String(period.period_type || period.type || '');
        var year = Number(period.year || 0);
        var number = Number(period.number || 0);
        if (type === 'week' && number > 0 && year > 0) return 'Semana ' + number + ' de ' + year;
        if (type === 'fortnight' && number > 0 && year > 0) return 'Quincena ' + number + ' de ' + year;
        return 'Periodo seleccionado';
    }

    function compactDuration(val) {
        if (!val || val === 'No determinado') {
            return '<span class="text-muted" title="No determinado">N/D</span>';
        }
        return '<span class="font-monospace">' + esc(val) + '</span>';
    }

    function statusBadge(code, label) {
        var cls = 'bg-secondary-subtle text-secondary';
        if (code === 'complete') cls = 'bg-success-subtle text-success';
        else if (code === 'partial' || code === 'provisional' || code === 'incomplete') cls = 'bg-warning-subtle text-warning-emphasis';
        else if (code === 'scheduled_only') cls = 'bg-info-subtle text-info-emphasis';
        return '<span class="badge rounded-pill ' + cls + '">' + esc(label) + '</span>';
    }

    function syncXlsxAndModal(period) {
        if (xlsxAnchor) xlsxAnchor.value = (period && period.start_date) ? period.start_date : state.anchorDate;
        if (xlsxWorker) xlsxWorker.value = workerEl ? workerEl.value : '';
        if (period && period.year && modalYearInput) {
            modalYearInput.value = String(period.year);
        }
        if (period && period.number && modalPeriodInput) {
            modalPeriodInput.value = String(period.number);
        }
    }

    function triggerXlsx(format) {
        if (!xlsxForm) return;
        syncXlsxAndModal(null);
        if (xlsxFormat) xlsxFormat.value = format;
        xlsxForm.submit();
    }

    function perMetricSummaryText(gt) {
        var mc = gt.metric_completeness || {};
        var parts = [];
        if (mc.scheduled_seconds) {
            var s = mc.scheduled_seconds;
            parts.push((s.state === 'partial' ? 'Hrs prog. parciales' : 'Hrs prog.') + ': ' + s.determined_count + '/' + s.total_workers);
        }
        if (mc.worked_seconds) {
            var w = mc.worked_seconds;
            var wLbl = w.state === 'complete' ? 'Asistencia completa' : (w.state === 'partial' ? 'Asistencia parcial' : 'Sin evaluación de asistencia');
            parts.push(wLbl + ': ' + w.determined_count + '/' + w.total_workers);
        }
        return parts.length > 0 ? parts.join(' · ') : (gt.totals_status_label || 'Consulta no monetaria');
    }

    function renderKpis(data) {
        var gt = data.grand_totals || {};
        var fmt = gt.formatted || {};
        var mc = gt.metric_completeness || {};
        var counts = data.counts || {};
        var schedMc = mc.scheduled_seconds || null;
        var workedMc = mc.worked_seconds || null;
        var workedDisplay = fmt.worked_hours === 'No determinado'
            ? 'N/D'
            : (fmt.worked_hours + ' (' + fmt.worked_decimal + ' h)');
        var schedLabel = (schedMc && schedMc.state === 'partial') ? 'Horas prog. parciales' : 'Horas programadas';
        var schedValue = fmt.scheduled_hours === 'No determinado' ? 'N/D' : (fmt.scheduled_hours || 'N/D');
        var cards = [
            { label: 'Personal', value: counts.workers || 0, sub: (counts.workers_complete || 0) + ' con asistencia completa' },
            { label: schedLabel, value: schedValue, sub: schedMc ? schedMc.detail : 'Programación vigente' },
            { label: (workedMc && workedMc.state === 'partial') ? 'Horas trab. parciales' : 'Horas trabajadas', value: workedDisplay, sub: workedMc ? workedMc.detail : 'Formato HH:mm (decimal)' },
            { label: 'Faltas acreditadas', value: gt.credited_absences || 0, sub: 'Solo evaluaciones acreditadas' },
            { label: 'Vac. / Perm. / Inc.', value: (gt.vacations || 0) + ' / ' + (gt.permissions || 0) + ' / ' + (gt.disabilities || 0), sub: 'Incidencias activas' },
            { label: 'Incomp. / Pend.', value: (counts.incomplete_journeys || 0) + ' / ' + (counts.pending_incidences || 0), sub: 'Jornadas / Incidencias' }
        ];
        if (!kpisBox) return;
        kpisBox.innerHTML = cards.map(function (c) {
            return '<div class="col-6 col-md-4 col-lg">' +
                '<div class="border rounded p-2 h-100 bg-light-subtle">' +
                '<div class="small text-muted">' + esc(c.label) + '</div>' +
                '<div class="fs-6 fw-bold font-monospace">' + esc(c.value) + '</div>' +
                '<div class="small text-muted">' + esc(c.sub) + '</div>' +
                '</div></div>';
        }).join('');

        if (attentionBanner) {
            var msgs = [];
            if ((counts.unique_journeys || 0) === 0) {
                msgs.push('Información de asistencia aún no disponible para este periodo: cero faltas acreditadas no equivale a asistencia completa.');
            }
            if (schedMc && schedMc.state === 'partial') {
                msgs.push(schedMc.label + ' (' + schedMc.detail + ').');
            } else if ((counts.scheduled_from_assignments_days || 0) > 0) {
                msgs.push('Se incluyeron ' + counts.scheduled_from_assignments_days + ' día(s) de horas programadas desde Programación de turnos vigente.');
            }
            if ((gt.qa_records_observed || 0) > 0) {
                msgs.push('Nota local: el padrón activo incluye ' + gt.qa_records_observed + ' registro(s) identificados como pruebas QA.');
            }
            if (msgs.length > 0) {
                attentionBanner.textContent = msgs.join(' ');
                attentionBanner.classList.remove('d-none');
            } else {
                attentionBanner.classList.add('d-none');
            }
        }
    }

    function openWorkerDetail(workerId) {
        var r = state.rowsByWorkerId[String(workerId)];
        if (!r || !detailBody) return;
        var f = r.formatted || {};
        var period = (state.lastData && state.lastData.period) ? state.lastData.period : {};
        var dailyRows = (state.lastData && Array.isArray(state.lastData.daily_rows))
            ? state.lastData.daily_rows.filter(function (d) { return String(d.worker_id) === String(workerId); })
            : [];

        if (detailTitle) detailTitle.textContent = r.worker_name + (r.employee_number ? ' · ' + r.employee_number : '');
        if (detailSubtitle) detailSubtitle.textContent = (r.position_name || '') + ' · ' + (period.label || '');

        var dailyHtml = dailyRows.length === 0
            ? '<p class="small text-muted mb-0">Información de asistencia aún no disponible para este colaborador en el periodo.</p>'
            : '<div class="table-responsive"><table class="table table-sm table-bordered mb-0"><thead class="table-light"><tr><th>Fecha</th><th>Horario programado</th><th>Entrada / Salida</th><th>Prog.</th><th>Trabajado</th><th>Incidencia</th><th>Estado</th></tr></thead><tbody>' +
              dailyRows.map(function (d) {
                  var schedRange = (d.scheduled_start_local && d.scheduled_start_local !== 'N/D')
                      ? (d.shift_name + ' (' + d.scheduled_start_local + '–' + d.scheduled_end_local + ')')
                      : d.shift_name;
                  var entryExit = (d.recorded_entry_local === 'N/D' && d.recorded_exit_local === 'N/D')
                      ? '<span class="text-muted">N/D</span>'
                      : esc(d.recorded_entry_local + ' – ' + d.recorded_exit_local);
                  return '<tr>' +
                      '<td class="text-nowrap">' + esc(d.labor_date) + '</td>' +
                      '<td>' + esc(schedRange) + '</td>' +
                      '<td class="text-nowrap">' + entryExit + '</td>' +
                      '<td class="text-end">' + compactDuration(d.scheduled_hours) + '</td>' +
                      '<td class="text-end">' + compactDuration(d.worked_hours) + '</td>' +
                      '<td>' + esc(d.incidences_text) + '</td>' +
                      '<td>' + esc(d.journey_status || d.result_nature) + '</td>' +
                      '</tr>';
              }).join('') +
              '</tbody></table></div>';

        var workedDaysDisp = r.has_attendance_evidence ? String(r.worked_days) : 'N/D';
        detailBody.innerHTML =
            '<div class="row g-3 mb-3">' +
            '  <div class="col-12 col-md-6"><dl class="row small mb-0">' +
            '    <dt class="col-6">Adscripción</dt><dd class="col-6">' + esc(r.adscription_station) + '</dd>' +
            '    <dt class="col-6">Estación trabajada</dt><dd class="col-6">' + esc(r.worked_station) + '</dd>' +
            '    <dt class="col-6">Días trab. acred. / Desc. prog.</dt><dd class="col-6">' + esc(workedDaysDisp + ' / ' + r.rest_days) + '</dd>' +
            '    <dt class="col-6">Faltas acreditadas</dt><dd class="col-6">' + esc(r.credited_absences) + '</dd>' +
            '    <dt class="col-6">Vac. / Perm. / Incap.</dt><dd class="col-6">' + esc(r.vacations + ' / ' + r.permissions + ' / ' + r.disabilities) + '</dd>' +
            '    <dt class="col-6">Incompletas / Pend.</dt><dd class="col-6">' + esc(r.incomplete_journeys + ' / ' + r.pending_incidences) + '</dd>' +
            '    <dt class="col-6">Ref. documental Nómina</dt><dd class="col-6">' + esc(r.payroll_reference_summary) + '</dd>' +
            '  </dl></div>' +
            '  <div class="col-12 col-md-6"><dl class="row small mb-0">' +
            '    <dt class="col-6">Horas programadas</dt><dd class="col-6">' + compactDuration(f.scheduled_hours) + '</dd>' +
            '    <dt class="col-6">Horas trabajadas</dt><dd class="col-6">' + compactDuration(f.worked_hours) + (f.worked_decimal !== 'No determinado' ? ' <span class="text-muted">(' + esc(f.worked_decimal) + ' h)</span>' : '') + '</dd>' +
            '    <dt class="col-6">Retardo / Salida ant.</dt><dd class="col-6">' + compactDuration(f.tardiness_hours) + ' / ' + compactDuration(f.early_departure_hours) + '</dd>' +
            '    <dt class="col-6">Fuera horario (cand.)</dt><dd class="col-6">' + compactDuration(f.outside_schedule_hours) + (f.outside_schedule_decimal !== 'No determinado' ? ' <span class="text-muted">(' + esc(f.outside_schedule_decimal) + ' h)</span>' : '') + '</dd>' +
            '    <dt class="col-6">Extra reconocidas</dt><dd class="col-6"><span class="text-muted">No determinado</span></dd>' +
            '    <dt class="col-6">Domingo / Festivos</dt><dd class="col-6">' + compactDuration(f.sunday_worked_hours) + ' / ' + compactDuration(f.holiday_worked_hours) + '</dd>' +
            '    <dt class="col-6">Completitud</dt><dd class="col-6">' + statusBadge(r.completeness_code, r.completeness_status) + '</dd>' +
            '  </dl></div>' +
            '</div>' +
            '<h3 class="h6 mb-2">Desglose diario del periodo</h3>' +
            dailyHtml;

        if (detailModalEl && window.bootstrap && window.bootstrap.Modal) {
            window.bootstrap.Modal.getOrCreateInstance(detailModalEl).show();
        }
    }

    function renderTable(data) {
        var rows = Array.isArray(data.summary_rows) ? data.summary_rows : [];
        var gt = data.grand_totals || {};
        var counts = data.counts || {};
        var gFmt = gt.formatted || {};
        state.rowsByWorkerId = {};
        rows.forEach(function (r) { state.rowsByWorkerId[String(r.worker_id)] = r; });

        var totalsLabel = gt.totals_state === 'complete'
            ? 'TOTALES DEL PERIODO'
            : (gt.totals_state === 'partial' ? 'TOTALES PARCIALES' : 'TOTALES DISPONIBLES');
        var totalWorkedDaysCell = (counts.unique_journeys || 0) > 0
            ? esc(gt.worked_days || 0)
            : '<span class="text-muted" title="No determinado">N/D</span>';

        if (bodyEl) {
            if (rows.length === 0) {
                bodyEl.innerHTML = '<tr><td colspan="8" class="text-center text-muted py-3">Sin colaboradores con registros en este periodo.</td></tr>';
            } else {
                bodyEl.innerHTML = rows.map(function (r) {
                    var f = r.formatted || {};
                    var cls = (r.incomplete_journeys > 0 || r.pending_incidences > 0) ? ' class="table-warning"' : '';
                    var workedDaysCell = r.has_attendance_evidence
                        ? esc(r.worked_days)
                        : '<span class="text-muted" title="No determinado">N/D</span>';
                    var workedCell = f.worked_hours === 'No determinado'
                        ? '<span class="text-muted" title="No determinado">N/D</span>'
                        : '<span class="font-monospace fw-semibold">' + esc(f.worked_hours) + '</span><div class="small text-muted font-monospace">' + esc(f.worked_decimal) + ' h</div>';
                    return '<tr' + cls + '>' +
                        '<td class="text-nowrap">' + esc(r.employee_number) + '</td>' +
                        '<td><div class="fw-semibold">' + esc(r.worker_name) + '</div><div class="small text-muted">' + esc(r.position_name) + '</div></td>' +
                        '<td class="text-end">' + workedDaysCell + '</td>' +
                        '<td class="text-end">' + workedCell + '</td>' +
                        '<td class="text-end">' + esc(r.credited_absences) + '</td>' +
                        '<td class="text-end">' + esc(r.pending_incidences) + '</td>' +
                        '<td>' + statusBadge(r.completeness_code, r.completeness_status) + '</td>' +
                        '<td class="text-center"><button type="button" class="btn btn-sm btn-outline-primary py-0 px-2" data-payroll-detail-worker="' + esc(r.worker_id) + '">Ver detalle</button></td>' +
                        '</tr>';
                }).join('');
            }
        }
        if (footEl) {
            var totalWorkedCell = gFmt.worked_hours === 'No determinado'
                ? '<span class="text-muted" title="No determinado">N/D</span>'
                : '<span class="font-monospace">' + esc(gFmt.worked_hours) + '</span> <span class="small text-muted">(' + esc(gFmt.worked_decimal) + ' h)</span>';
            footEl.innerHTML = '<tr>' +
                '<td colspan="2">' + esc(totalsLabel) + '</td>' +
                '<td class="text-end">' + totalWorkedDaysCell + '</td>' +
                '<td class="text-end">' + totalWorkedCell + '</td>' +
                '<td class="text-end">' + esc(gt.credited_absences || 0) + '</td>' +
                '<td class="text-end">' + esc(gt.pending_incidences || 0) + '</td>' +
                '<td colspan="2" class="small">' + esc(perMetricSummaryText(gt)) + '</td>' +
                '</tr>';
        }
    }

    function loadConsolidated(direction) {
        var payload = {
            _csrf_token: csrfToken,
            workplace_id: workplaceId,
            mode: 'auto_payroll',
            direction: 'current',
            worker_id: workerEl ? workerEl.value : ''
        };
        if (direction === 'previous' && state.prevAnchor) {
            payload.anchor_date = state.prevAnchor;
        } else if (direction === 'next' && state.nextAnchor) {
            payload.anchor_date = state.nextAnchor;
        } else if (direction === 'refresh' && state.anchorDate) {
            payload.anchor_date = state.anchorDate;
        }

        var reqId = ++state.requestSeq;
        if (errorBox) { errorBox.classList.add('d-none'); errorBox.textContent = ''; }
        if (loadingBox) loadingBox.classList.remove('d-none');

        fetch(endpoint, {
            method: 'POST',
            credentials: 'same-origin',
            cache: 'no-store',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-Token': csrfToken
            },
            body: JSON.stringify(payload)
        }).then(function (resp) {
            return resp.json().catch(function () { return null; }).then(function (json) {
                if (reqId !== state.requestSeq) return;
                if (loadingBox) loadingBox.classList.add('d-none');
                if (!resp.ok || !json || json.ok !== true || !json.data) {
                    var msg = (json && json.message) ? json.message : 'No fue posible cargar el consolidado de Nómina y asistencia.';
                    if (errorBox) { errorBox.textContent = msg; errorBox.classList.remove('d-none'); }
                    return;
                }
                var data = json.data;
                state.lastData = data;
                var period = data.period || {};
                state.anchorDate = period.start_date || '';
                state.prevAnchor = period.prev_anchor || '';
                state.nextAnchor = period.next_anchor || '';
                if (periodBadge) periodBadge.textContent = naturalPeriodTitle(period);
                if (periodRange) periodRange.textContent = naturalPeriodRange(period.start_date, period.end_date);
                if (periodState) periodState.textContent = period.period_state_label || '';
                syncXlsxAndModal(period);
                renderKpis(data);
                renderTable(data);
                if (resultsBox) resultsBox.classList.remove('d-none');
            });
        }).catch(function () {
            if (reqId !== state.requestSeq) return;
            if (loadingBox) loadingBox.classList.add('d-none');
            if (errorBox) {
                errorBox.textContent = 'Error de conexión al consultar el consolidado de Nómina y asistencia.';
                errorBox.classList.remove('d-none');
            }
        });
    }

    if (bodyEl) {
        bodyEl.addEventListener('click', function (ev) {
            var btn = ev.target && ev.target.closest ? ev.target.closest('[data-payroll-detail-worker]') : null;
            if (!btn) return;
            openWorkerDetail(btn.getAttribute('data-payroll-detail-worker'));
        });
    }

    if (prevBtn) prevBtn.addEventListener('click', function () { loadConsolidated('previous'); });
    if (currentBtn) currentBtn.addEventListener('click', function () { state.anchorDate = ''; loadConsolidated('current'); });
    if (nextBtn) nextBtn.addEventListener('click', function () { loadConsolidated('next'); });
    if (loadBtn) loadBtn.addEventListener('click', function () { loadConsolidated('refresh'); });
    if (workerEl) workerEl.addEventListener('change', function () { loadConsolidated('refresh'); });
    if (corpBtn) corpBtn.addEventListener('click', function () { triggerXlsx('corporate'); });
    if (corpItem) corpItem.addEventListener('click', function () { triggerXlsx('corporate'); });
    if (techItem) techItem.addEventListener('click', function () { triggerXlsx('technical'); });

    loadConsolidated('current');
}());
