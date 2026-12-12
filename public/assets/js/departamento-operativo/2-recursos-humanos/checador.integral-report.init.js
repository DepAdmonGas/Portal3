(function () {
    'use strict';

    var section = document.getElementById('checador-integral-report-section');
    if (!section) return;

    var endpoint = section.dataset.integralEndpoint || '';
    var workersEndpoint = section.dataset.workersEndpoint || '';
    var csrfToken = section.dataset.csrfToken || '';
    var autoLoad = section.dataset.autoLoad === '1';

    var modeEl = document.getElementById('integral-mode');
    var monthWrap = document.getElementById('integral-month-wrap');
    var yearWrap = document.getElementById('integral-year-wrap');
    var fromWrap = document.getElementById('integral-from-wrap');
    var toWrap = document.getElementById('integral-to-wrap');
    var monthEl = document.getElementById('integral-month');
    var yearEl = document.getElementById('integral-year');
    var fromEl = document.getElementById('integral-from-date');
    var toEl = document.getElementById('integral-to-date');
    var workerEl = document.getElementById('integral-worker');

    var prevBtn = document.getElementById('integral-prev-btn');
    var currentBtn = document.getElementById('integral-current-btn');
    var nextBtn = document.getElementById('integral-next-btn');
    var loadBtn = document.getElementById('integral-load-btn');

    var periodBadge = document.getElementById('integral-period-badge');
    var periodRange = document.getElementById('integral-period-range');
    var periodState = document.getElementById('integral-period-state');
    var errorBox = document.getElementById('integral-error');
    var loadingBox = document.getElementById('integral-loading');
    var resultsBox = document.getElementById('integral-results');
    var attentionBanner = document.getElementById('integral-attention-banner');
    var kpisBox = document.getElementById('integral-kpis');
    var summaryWrap = document.getElementById('integral-summary-table-wrap');
    var incidencesWrap = document.getElementById('integral-incidences-table-wrap');

    var xlsxForm = document.getElementById('integral-report-xlsx-form');
    var xlsxFormat = document.getElementById('integral-xlsx-format');
    var xlsxMode = document.getElementById('integral-xlsx-mode');
    var xlsxAnchor = document.getElementById('integral-xlsx-anchor');
    var xlsxFrom = document.getElementById('integral-xlsx-from');
    var xlsxTo = document.getElementById('integral-xlsx-to');
    var xlsxYear = document.getElementById('integral-xlsx-year');
    var xlsxMonth = document.getElementById('integral-xlsx-month');
    var xlsxWorker = document.getElementById('integral-xlsx-worker');

    var corpBtn = document.getElementById('integral-xlsx-corporate-btn');
    var corpItem = document.getElementById('integral-xlsx-corporate-item');
    var techItem = document.getElementById('integral-xlsx-technical-item');

    var state = {
        anchorDate: '',
        prevAnchor: '',
        nextAnchor: '',
        requestSeq: 0,
        captureCustomized: window.location.search.indexOf('state=') !== -1
    };

    var captureFromEl = document.getElementById('from_date');
    var captureToEl = document.getElementById('to_date');
    if (captureFromEl) captureFromEl.addEventListener('change', function () { state.captureCustomized = true; });
    if (captureToEl) captureToEl.addEventListener('change', function () { state.captureCustomized = true; });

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
        return parts.length > 0 ? parts.join(' · ') : (gt.totals_status_label || 'Sin evaluación de asistencia');
    }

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

    function naturalPeriodTitle(period, mode) {
        var type = String(period.period_type || period.type || '');
        var year = Number(period.year || 0);
        var number = Number(period.number || 0);
        if (type === 'week' && number > 0 && year > 0) return 'Semana ' + number + ' de ' + year;
        if (type === 'fortnight' && number > 0 && year > 0) return 'Quincena ' + number + ' de ' + year;
        if (type === 'month' && year > 0 && Number(period.month) >= 1 && Number(period.month) <= 12) {
            var monthNames = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
            var month = monthNames[Number(period.month)];
            return month.charAt(0).toUpperCase() + month.slice(1) + ' de ' + year;
        }
        if (mode === 'custom' || type === 'custom') return 'Rango seleccionado';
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

    function syncControlVisibility() {
        var m = modeEl ? modeEl.value : 'weekly';
        if (monthWrap) monthWrap.classList.toggle('d-none', m !== 'monthly');
        if (yearWrap) yearWrap.classList.toggle('d-none', m !== 'monthly');
        if (fromWrap) fromWrap.classList.toggle('d-none', m !== 'custom');
        if (toWrap) toWrap.classList.toggle('d-none', m !== 'custom');
    }

    function syncXlsxHidden(period) {
        var m = modeEl ? modeEl.value : 'weekly';
        if (xlsxMode) xlsxMode.value = m;
        if (xlsxAnchor) xlsxAnchor.value = (period && period.start_date) ? period.start_date : state.anchorDate;
        if (xlsxFrom) xlsxFrom.value = (period && period.start_date) ? period.start_date : (fromEl ? fromEl.value : '');
        if (xlsxTo) xlsxTo.value = (period && period.end_date) ? period.end_date : (toEl ? toEl.value : '');
        if (xlsxYear) xlsxYear.value = (period && period.year) ? String(period.year) : (yearEl ? yearEl.value : '');
        if (xlsxMonth) xlsxMonth.value = (period && period.month) ? String(period.month) : (monthEl ? monthEl.value : '');
        if (xlsxWorker) xlsxWorker.value = workerEl ? workerEl.value : '';
    }

    function triggerXlsx(format) {
        if (!xlsxForm) return;
        syncXlsxHidden(null);
        if (xlsxFormat) xlsxFormat.value = format;
        xlsxForm.submit();
    }

    function initWorkerSelect2() {
        if (!workerEl || !window.jQuery || !jQuery.fn || !jQuery.fn.select2) return;
        if (jQuery(workerEl).hasClass('select2-hidden-accessible')) return;
        jQuery(workerEl).select2({
            width: '100%',
            placeholder: 'Todo el personal autorizado',
            allowClear: true,
            minimumInputLength: 0,
            language: {
                noResults: function () { return 'Sin colaboradores encontrados.'; },
                searching: function () { return 'Buscando…'; }
            },
            ajax: {
                url: workersEndpoint,
                dataType: 'json',
                delay: 250,
                cache: false,
                data: function (params) {
                    return { term: params.term || '', page: params.page || 1 };
                },
                processResults: function (payload) {
                    return {
                        results: Array.isArray(payload && payload.results) ? payload.results : [],
                        pagination: { more: Boolean(payload && payload.pagination && payload.pagination.more) }
                    };
                }
            }
        });
    }

    function buildTable(headers, bodyHtml, footHtml) {
        return '<table class="table table-sm table-hover table-bordered align-middle mb-0">' +
            '<thead class="table-light"><tr>' + headers.map(function (h) { return '<th class="text-nowrap">' + esc(h) + '</th>'; }).join('') + '</tr></thead>' +
            '<tbody>' + bodyHtml + '</tbody>' +
            (footHtml ? '<tfoot class="table-light fw-semibold">' + footHtml + '</tfoot>' : '') +
            '</table>';
    }

    function renderKpis(data) {
        var gt = data.grand_totals || {};
        var fmt = gt.formatted || {};
        var mc = gt.metric_completeness || {};
        var counts = data.counts || {};
        var schedMc = mc.scheduled_seconds || null;
        var workedMc = mc.worked_seconds || null;
        var restMc = mc.rest_credited_seconds || null;

        var schedLabel = (schedMc && schedMc.state === 'partial') ? 'Horas programadas parciales' : 'Horas programadas';
        var schedSub = schedMc ? schedMc.detail : '';
        var workedLabel = (workedMc && workedMc.state === 'partial') ? 'Horas trabajadas parciales' : 'Horas trabajadas';
        var workedSub = workedMc ? workedMc.detail : '';
        var restSub = restMc ? restMc.detail : '';

        var cards = [
            { label: 'Personal incluido', value: counts.workers != null ? counts.workers : 0, sub: '' },
            { label: 'Información completa', value: counts.workers_complete != null ? counts.workers_complete : 0, sub: 'Asistencia acreditada' },
            { label: 'Pendiente / N/D', value: counts.workers_pending_or_undetermined != null ? counts.workers_pending_or_undetermined : 0, sub: 'Sin evaluación completa' },
            { label: schedLabel, value: fmt.scheduled_hours === 'No determinado' ? 'N/D' : (fmt.scheduled_hours || 'N/D'), sub: schedSub },
            { label: workedLabel, value: fmt.worked_hours === 'No determinado' ? 'N/D' : (fmt.worked_hours || 'N/D'), sub: workedSub },
            { label: 'Descanso acreditado', value: fmt.rest_credited_hours === 'No determinado' ? 'N/D' : (fmt.rest_credited_hours || 'N/D'), sub: restSub },
            { label: 'Incidencias pendientes', value: counts.pending_incidences != null ? counts.pending_incidences : 0, sub: 'Por autorizar' }
        ];
        if (!kpisBox) return;
        kpisBox.innerHTML = cards.map(function (c) {
            return '<div class="col-6 col-md-4 col-xl">' +
                '<div class="border rounded p-2 h-100 bg-light-subtle">' +
                '<div class="small text-muted">' + esc(c.label) + '</div>' +
                '<div class="fs-5 fw-bold font-monospace">' + esc(c.value) + '</div>' +
                (c.sub ? '<div class="small text-muted">' + esc(c.sub) + '</div>' : '') +
                '</div></div>';
        }).join('');

        if (attentionBanner) {
            var msgs = [];
            if ((counts.unique_journeys || 0) === 0) {
                msgs.push('Información de asistencia aún no disponible en este periodo: cero faltas acreditadas no equivale a asistencia completa.');
            }
            if (schedMc && schedMc.state === 'partial') {
                msgs.push(schedMc.label + ' (' + schedMc.detail + ').');
            } else if ((counts.scheduled_from_assignments_days || 0) > 0) {
                msgs.push('Las horas programadas reflejan ' + counts.scheduled_from_assignments_days + ' día(s) desde Programación de turnos vigente.');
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

    function renderTables(data) {
        var rows = Array.isArray(data.summary_rows) ? data.summary_rows : [];
        var gt = data.grand_totals || {};
        var counts = data.counts || {};
        var gFmt = gt.formatted || {};
        var totalsLabel = gt.totals_state === 'complete'
            ? 'TOTALES GENERALES'
            : (gt.totals_state === 'partial' ? 'TOTALES PARCIALES' : 'TOTALES DISPONIBLES');
        var totalWorkedDaysCell = (counts.unique_journeys || 0) > 0
            ? esc(gt.worked_days || 0)
            : '<span class="text-muted" title="No determinado">N/D</span>';

        if (summaryWrap) {
            var sBody = rows.length === 0
                ? '<tr><td colspan="12" class="text-center text-muted py-3">Sin colaboradores en el periodo consultado.</td></tr>'
                : rows.map(function (r) {
                    var f = r.formatted || {};
                    var rowCls = (r.incomplete_journeys > 0 || r.pending_incidences > 0) ? ' class="table-warning"' : '';
                    var workedDaysCell = r.has_attendance_evidence
                        ? esc(r.worked_days)
                        : '<span class="text-muted" title="No determinado">N/D</span>';
                    return '<tr' + rowCls + '>' +
                        '<td class="text-nowrap">' + esc(r.employee_number) + '</td>' +
                        '<td><div class="fw-semibold">' + esc(r.worker_name) + '</div><div class="small text-muted">' + esc(r.position_name) + '</div></td>' +
                        '<td class="text-end">' + workedDaysCell + '</td>' +
                        '<td class="text-end">' + esc(r.rest_days) + '</td>' +
                        '<td class="text-end">' + esc(r.credited_absences) + '</td>' +
                        '<td class="text-end">' + compactDuration(f.scheduled_hours) + '</td>' +
                        '<td class="text-end fw-semibold">' + compactDuration(f.worked_hours) + '</td>' +
                        '<td class="text-end">' + compactDuration(f.rest_credited_hours) + '</td>' +
                        '<td class="text-end">' + compactDuration(f.tardiness_hours) + '</td>' +
                        '<td class="text-end">' + compactDuration(f.outside_schedule_hours) + '</td>' +
                        '<td class="text-end">' + esc(r.pending_incidences) + '</td>' +
                        '<td>' + statusBadge(r.completeness_code, r.completeness_status) + '</td>' +
                        '</tr>';
                }).join('');
            var sFoot = '<tr>' +
                '<td colspan="2">' + esc(totalsLabel) + '</td>' +
                '<td class="text-end">' + totalWorkedDaysCell + '</td>' +
                '<td class="text-end">' + esc(gt.rest_days || 0) + '</td>' +
                '<td class="text-end">' + esc(gt.credited_absences || 0) + '</td>' +
                '<td class="text-end">' + compactDuration(gFmt.scheduled_hours) + '</td>' +
                '<td class="text-end">' + compactDuration(gFmt.worked_hours) + '</td>' +
                '<td class="text-end">' + compactDuration(gFmt.rest_credited_hours) + '</td>' +
                '<td class="text-end">' + compactDuration(gFmt.tardiness_hours) + '</td>' +
                '<td class="text-end">' + compactDuration(gFmt.outside_schedule_hours) + '</td>' +
                '<td class="text-end">' + esc(gt.pending_incidences || 0) + '</td>' +
                '<td class="small">' + esc(perMetricSummaryText(gt)) + '</td>' +
                '</tr>';
            summaryWrap.innerHTML = buildTable(
                ['No.', 'Colaborador', 'Días trab. acred.', 'Desc. prog.', 'Faltas acred.', 'Hrs prog.', 'Hrs trab.', 'Desc. acred.', 'Retardo', 'Fuera horario', 'Incid. pend.', 'Estado'],
                sBody,
                sFoot
            );
        }

        var incs = Array.isArray(data.incidences_rows) ? data.incidences_rows : [];
        if (incidencesWrap) {
            var iBody = incs.length === 0
                ? '<tr><td colspan="7" class="text-center text-muted py-3">Sin incidencias registradas en este periodo.</td></tr>'
                : incs.map(function (i) {
                    var cls = i.is_pending ? ' class="table-warning"' : '';
                    var origRange = i.original_date_range || i.date_range || '';
                    var overlapRange = i.overlap_date_range || i.date_range || '';
                    var overlapHtml = esc(overlapRange) + (i.crosses_period_boundary ? ' <span class="badge bg-info-subtle text-info-emphasis">Parcial en periodo</span>' : '');
                    return '<tr' + cls + '>' +
                        '<td class="fw-semibold">' + esc(i.worker_name) + '</td>' +
                        '<td class="text-nowrap">' + esc(origRange) + '</td>' +
                        '<td class="text-nowrap">' + overlapHtml + '</td>' +
                        '<td>' + esc(i.type_label) + '</td>' +
                        '<td>' + esc(i.status_label) + '</td>' +
                        '<td>' + esc(i.responsible_name) + '</td>' +
                        '<td>' + esc(i.journey_effect) + '</td>' +
                        '</tr>';
                }).join('');
            incidencesWrap.innerHTML = buildTable(
                ['Colaborador', 'Periodo original', 'Fechas en el periodo', 'Tipo', 'Estado', 'Responsable autorizado', 'Efecto administrativo'],
                iBody,
                ''
            );
        }
    }

    function loadIntegral(direction) {
        var mode = modeEl ? modeEl.value : 'weekly';
        var payload = {
            _csrf_token: csrfToken,
            mode: mode,
            direction: direction || 'current',
            worker_id: workerEl ? workerEl.value : ''
        };

        if (direction === 'previous' && state.prevAnchor) {
            payload.anchor_date = state.prevAnchor;
            payload.direction = 'current';
        } else if (direction === 'next' && state.nextAnchor) {
            payload.anchor_date = state.nextAnchor;
            payload.direction = 'current';
        } else if (direction === 'current' && mode !== 'custom' && mode !== 'monthly') {
            payload.anchor_date = '';
        }

        if (mode === 'monthly') {
            if (direction === 'previous' && state.prevAnchor) {
                payload.year = Number(state.prevAnchor.slice(0, 4));
                payload.month = Number(state.prevAnchor.slice(5, 7));
            } else if (direction === 'next' && state.nextAnchor) {
                payload.year = Number(state.nextAnchor.slice(0, 4));
                payload.month = Number(state.nextAnchor.slice(5, 7));
            } else {
                payload.year = yearEl ? Number(yearEl.value) : new Date().getFullYear();
                payload.month = monthEl ? Number(monthEl.value) : (new Date().getMonth() + 1);
            }
        } else if (mode === 'custom') {
            payload.from_date = fromEl ? fromEl.value : '';
            payload.to_date = toEl ? toEl.value : '';
            payload.direction = direction || 'current';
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
                    var msg = (json && json.message) ? json.message : 'No fue posible consultar el resumen de asistencia.';
                    if (errorBox) { errorBox.textContent = msg; errorBox.classList.remove('d-none'); }
                    return;
                }
                var data = json.data;
                var period = data.period || {};
                state.anchorDate = period.start_date || '';
                state.prevAnchor = period.prev_anchor || '';
                state.nextAnchor = period.next_anchor || '';
                if (mode === 'monthly' && period.year && period.month) {
                    if (yearEl) yearEl.value = String(period.year);
                    if (monthEl) monthEl.value = String(period.month);
                } else if (mode === 'custom' && period.start_date && period.end_date) {
                    if (fromEl) fromEl.value = period.start_date;
                    if (toEl) toEl.value = period.end_date;
                }
                if (periodBadge) periodBadge.textContent = naturalPeriodTitle(period, mode);
                if (periodRange) periodRange.textContent = naturalPeriodRange(period.start_date, period.end_date);
                if (periodState) periodState.textContent = period.period_state_label || '';
                if (!state.captureCustomized && period.start_date && period.end_date) {
                    if (captureFromEl) captureFromEl.value = period.start_date;
                    if (captureToEl) captureToEl.value = period.end_date;
                }
                syncXlsxHidden(period);
                renderKpis(data);
                renderTables(data);
                if (resultsBox) resultsBox.classList.remove('d-none');
            });
        }).catch(function () {
            if (reqId !== state.requestSeq) return;
            if (loadingBox) loadingBox.classList.add('d-none');
            if (errorBox) {
                errorBox.textContent = 'Error de conexión al consultar el resumen de asistencia.';
                errorBox.classList.remove('d-none');
            }
        });
    }

    syncControlVisibility();
    initWorkerSelect2();

    if (modeEl) {
        modeEl.addEventListener('change', function () {
            state.anchorDate = '';
            state.prevAnchor = '';
            state.nextAnchor = '';
            syncControlVisibility();
            syncXlsxHidden(null);
        });
    }
    if (prevBtn) prevBtn.addEventListener('click', function () { loadIntegral('previous'); });
    if (currentBtn) currentBtn.addEventListener('click', function () { state.anchorDate = ''; loadIntegral('current'); });
    if (nextBtn) nextBtn.addEventListener('click', function () { loadIntegral('next'); });
    if (loadBtn) loadBtn.addEventListener('click', function () { loadIntegral('current'); });
    if (workerEl) workerEl.addEventListener('change', function () { syncXlsxHidden(null); });
    if (corpBtn) corpBtn.addEventListener('click', function () { triggerXlsx('corporate'); });
    if (corpItem) corpItem.addEventListener('click', function () { triggerXlsx('corporate'); });
    if (techItem) techItem.addEventListener('click', function () { triggerXlsx('technical'); });

    if (autoLoad) {
        loadIntegral('current');
    }
}());
