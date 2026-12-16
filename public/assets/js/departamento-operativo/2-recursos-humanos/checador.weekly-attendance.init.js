(() => {
    'use strict';

    const weeklyStateKey = 'portal3.checador.weekly-attendance.state.v1';

    function readWeeklyNavigationState() {
        try {
            const state = JSON.parse(window.sessionStorage.getItem(weeklyStateKey) || 'null');
            if (!state || typeof state !== 'object') return null;
            const positive = (value) => Number.isSafeInteger(Number(value)) && Number(value) > 0 ? Number(value) : 0;
            return {
                workplaceId: positive(state.workplaceId), periodYear: positive(state.periodYear),
                periodNumber: positive(state.periodNumber),
                workerSearch: typeof state.workerSearch === 'string' ? state.workerSearch.slice(0, 120) : '',
            };
        } catch (_) { return null; }
    }

    const categoryLabels = {
        VACATION: 'Vacaciones', PERMISSION: 'Permiso', DISABILITY: 'Incapacidad',
        AUTHORIZED_LATENESS: 'Retardo autorizado',
        AUTHORIZED_EARLY_DEPARTURE: 'Salida anticipada autorizada', OFFICIAL_MISSION: 'Comisión oficial',
    };
    const statusLabels = {
        PENDING_APPROVAL: 'Pendiente de autorización',
        RESOLVED_PENDING_AUTHORIZATION: 'Resuelta · pendiente de autorización',
        ACTIVE: 'Autorizada', REJECTED: 'Rechazada', CANCELLED: 'Cancelada', REVOKED: 'Revocada',
    };
    function csrfToken() {
        return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    }

    function requestConfig() {
        return {
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': csrfToken(),
            },
            validateStatus: (status) => status >= 200 && status < 300,
        };
    }

    function formatNaturalDate(value) {
        if (typeof value !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(value)) return String(value || '');
        const date = new Date(value + 'T12:00:00Z');
        if (!Number.isFinite(date.getTime())) return value;
        return new Intl.DateTimeFormat('es-MX', {
            day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC',
        }).format(date);
    }

    function currentLocalDate() {
        const parts = new Intl.DateTimeFormat('en-CA', {
            year: 'numeric', month: '2-digit', day: '2-digit',
        }).formatToParts(new Date());
        const values = Object.fromEntries(parts.map((part) => [part.type, part.value]));
        return values.year && values.month && values.day
            ? values.year + '-' + values.month + '-' + values.day
            : '';
    }

    function highlightCurrentDay(root) {
        const today = root && Object.prototype.hasOwnProperty.call(root.dataset, 'todayLocal')
            ? root.dataset.todayLocal : currentLocalDate();
        root?.querySelectorAll('[data-weekly-date]').forEach((header) => {
            const current = header.dataset.weeklyDate === today;
            header.classList.toggle('bg-primary-subtle', current);
            header.classList.toggle('border-primary-subtle', current);
            if (current) header.setAttribute('aria-current', 'date');
            else header.removeAttribute('aria-current');
        });
    }

    function initializeTable(root) {
        const table = root?.querySelector('[data-weekly-attendance-table]');
        if (!table || !window.jQuery?.fn?.DataTable) return null;
        if (!window.__portal3WeeklyStatusFilterRegistered && window.jQuery.fn.dataTable?.ext?.search) {
            window.__portal3WeeklyStatusFilterRegistered = true;
            window.jQuery.fn.dataTable.ext.search.push((settings, _data, dataIndex) => {
                const currentTable = settings?.nTable;
                if (!currentTable || currentTable.id !== 'checador-weekly-attendance-table') return true;
                const activeStatus = String(currentTable.dataset.activeStatusFilter || '');
                if (activeStatus === '') return true;
                const rowNode = settings?.aoData?.[dataIndex]?.nTr;
                const flagNode = rowNode?.querySelector?.('[data-weekly-row-flags]');
                if (!flagNode) return true;
                const flags = String(flagNode.dataset.weeklyRowFlags || '').split(/\s+/).filter(Boolean);
                return flags.includes(activeStatus);
            });
        }
        if (window.jQuery.fn.DataTable.isDataTable(table)) return window.jQuery(table).DataTable();
        return window.jQuery(table).DataTable({
            processing: false,
            serverSide: false,
            deferRender: true,
            autoWidth: false,
            stateSave: false,
            searching: true,
            paging: true,
            info: true,
            lengthChange: true,
            pageLength: 25,
            lengthMenu: [25, 50, 75, 100],
            order: [[0, 'asc']],
            dom: 'lrtip',
            language: { url: '/assets/libs/datatables.net/js/es-ES.json' },
            columnDefs: [{ targets: Array.from({ length: Math.max(0, (table.tHead?.rows?.[0]?.cells?.length || 0) - 2) }, (_, index) => index + 1), orderable: false }],
        });
    }

    function copyTableHeaders(currentTable, nextTable) {
        const currentHeaders = Array.from(currentTable.tHead?.rows?.[0]?.cells || []);
        const nextHeaders = Array.from(nextTable.tHead?.rows?.[0]?.cells || []);
        if (currentHeaders.length !== nextHeaders.length || currentHeaders.length < 3) {
            throw new Error('La estructura del periodo recibido no coincide con la tabla activa.');
        }
        currentHeaders.forEach((current, index) => {
            const next = nextHeaders[index];
            current.replaceChildren(...Array.from(next.childNodes, (node) => node.cloneNode(true)));
            current.className = next.className;
            if (next.hasAttribute('data-period-date')) current.dataset.periodDate = next.dataset.periodDate;
            else delete current.dataset.periodDate;
            if (next.hasAttribute('data-weekly-date')) current.dataset.weeklyDate = next.dataset.weeklyDate;
            else delete current.dataset.weeklyDate;
            if (next.hasAttribute('scope')) current.setAttribute('scope', next.getAttribute('scope'));
            if (next.hasAttribute('aria-label')) current.setAttribute('aria-label', next.getAttribute('aria-label'));
            else current.removeAttribute('aria-label');
        });
    }

    function updateDataTable(currentTable, nextTable) {
        const api = window.jQuery(currentTable).DataTable();
        const nextRows = Array.from(nextTable.tBodies?.[0]?.rows || []);
        if (nextRows.some((row) => row.cells.length !== currentTable.tHead.rows[0].cells.length)) {
            throw new Error('La tabla del periodo recibida tiene columnas incompletas.');
        }
        const previousRows = api.rows().nodes().toArray();
        const previousHeaders = Array.from(currentTable.tHead.rows[0].cells, (cell) => ({
            html: cell.innerHTML,
            className: cell.className,
            periodDate: cell.dataset.periodDate || '',
            weeklyDate: cell.dataset.weeklyDate || '',
        }));
        try {
            copyTableHeaders(currentTable, nextTable);
            api.clear();
            api.rows.add(nextRows);
            api.draw(false);
            api.columns.adjust();
            return api;
        } catch (error) {
            currentTable.tHead.rows[0].cells.forEach((cell, index) => {
                const previous = previousHeaders[index];
                cell.innerHTML = previous.html;
                cell.className = previous.className;
                if (previous.periodDate) cell.dataset.periodDate = previous.periodDate;
                else delete cell.dataset.periodDate;
                if (previous.weeklyDate) cell.dataset.weeklyDate = previous.weeklyDate;
                else delete cell.dataset.weeklyDate;
            });
            api.clear();
            api.rows.add(previousRows);
            api.draw(false);
            throw error;
        }
    }

    document.addEventListener('alpine:init', () => {
        Alpine.data('as01WeeklyAttendance', () => ({
            root: null,
            periodYear: 0,
            periodNumber: 0,
            periodType: '',
            periodStart: '',
            periodEnd: '',
            workplaceId: 0,
            workerSearch: '',
            statusFilter: '',
            loading: false,
            detailLoading: false,
            error: '',
            detailError: '',
            detail: null,
            detailRequestSequence: 0,
            detailRequestContext: null,
            periodRequestSequence: 0,
            periodAbortController: null,
            init() {
                this.root = this.$root;
                this.periodYear = Number(this.root.dataset.periodYear || 0);
                this.periodNumber = Number(this.root.dataset.periodNumber || 0);
                this.periodType = this.root.dataset.periodType || '';
                this.periodStart = this.root.dataset.periodStart || '';
                this.periodEnd = this.root.dataset.periodEnd || '';
                this.workplaceId = Number(this.root.dataset.workplaceId || 0);
                const savedState = readWeeklyNavigationState();
                if (savedState?.workplaceId) this.workerSearch = savedState.workerSearch;
                initializeTable(this.root);
                highlightCurrentDay(this.root);
                const serverState = { workplaceId: this.workplaceId, periodYear: this.periodYear,
                    periodNumber: this.periodNumber, workerSearch: this.workerSearch };
                const initialState = savedState?.workplaceId ? savedState : serverState;
                window.history.replaceState({ ...(window.history.state || {}), portal3WeeklyAttendance: initialState }, '', window.location.pathname);
                if (savedState?.workplaceId && (savedState.workplaceId !== serverState.workplaceId
                    || savedState.periodYear !== serverState.periodYear || savedState.periodNumber !== serverState.periodNumber)) {
                    this.loadPeriod({ direction: savedState.periodYear > 0 ? '' : 'current',
                        workplaceId: savedState.workplaceId, periodYear: savedState.periodYear,
                        periodNumber: savedState.periodNumber });
                } else {
                    this.workerSearch = initialState.workerSearch || '';
                    this.filterWorker();
                    this.persistNavigationState();
                }
            },
            filterWorker() {
                const table = this.root?.querySelector('[data-weekly-attendance-table]');
                if (table) {
                    table.dataset.activeStatusFilter = String(this.statusFilter || '');
                }
                if (table && window.jQuery?.fn?.DataTable && window.jQuery.fn.DataTable.isDataTable(table)) {
                    window.jQuery(table).DataTable().search(this.workerSearch).draw();
                }
                this.persistNavigationState();
            },
            persistNavigationState() {
                const state = { workplaceId: Number(this.workplaceId) || 0, periodYear: Number(this.periodYear) || 0,
                    periodNumber: Number(this.periodNumber) || 0,
                    workerSearch: String(this.workerSearch || '').slice(0, 120) };
                try { window.sessionStorage.setItem(weeklyStateKey, JSON.stringify(state)); } catch (_) { /* Current view remains available. */ }
                window.history.replaceState({ ...(window.history.state || {}), portal3WeeklyAttendance: state }, '', window.location.pathname);
            },
            async navigatePeriod(direction) {
                if (this.loading) return;
                if (!['previous', 'current', 'next'].includes(direction)) {
                    this.error = 'No se pudo determinar el periodo solicitado.';
                    return;
                }
                await this.loadPeriod({ direction });
            },
            async changeWorkplace(workplaceId) {
                const nextWorkplaceId = Number(workplaceId);
                if (this.loading || !Number.isSafeInteger(nextWorkplaceId) || nextWorkplaceId < 1) return;
                if (nextWorkplaceId === this.workplaceId) return;
                await this.loadPeriod({ workplaceId: nextWorkplaceId, direction: 'current' });
            },
            async loadPeriod(options = {}) {
                const requestedDirection = options.direction || '';
                const requestedYear = Number(options.periodYear ?? this.periodYear);
                const requestedNumber = Number(options.periodNumber ?? this.periodNumber);
                if (requestedDirection !== 'current' && (!Number.isSafeInteger(requestedYear) || requestedYear < 1
                    || !Number.isSafeInteger(requestedNumber) || requestedNumber < 1)) {
                    this.error = 'No se pudo confirmar el periodo actual.';
                    return;
                }
                const token = csrfToken();
                if (!token || !window.axios?.post) {
                    this.error = 'La consulta semanal no está disponible. Recarga la página e inténtalo de nuevo.';
                    return;
                }
                const requestSequence = ++this.periodRequestSequence;
                const requestedWorkplaceId = options.workplaceId ?? this.workplaceId;
                if (!Number.isSafeInteger(requestedWorkplaceId) || requestedWorkplaceId < 1) {
                    this.error = 'Selecciona una localidad autorizada.';
                    return;
                }
                this.periodAbortController?.abort();
                const abortController = new AbortController();
                this.periodAbortController = abortController;
                const targetYear = requestedYear > 0 ? requestedYear : 1;
                const targetNumber = requestedNumber > 0 ? requestedNumber : 1;
                this.loading = true;
                this.error = '';
                try {
                    const response = await window.axios.post(this.root.dataset.dataUrl, {
                        period_year: targetYear,
                        period_number: targetNumber,
                        direction: requestedDirection,
                        workplace_id: requestedWorkplaceId,
                    }, { ...requestConfig(), signal: abortController.signal });
                    if (requestSequence !== this.periodRequestSequence) return;
                    const result = response?.data;
                    if (!result || result.success !== true || typeof result.html !== 'string') throw new Error('Respuesta del periodo no válida.');
                    const parsed = new DOMParser().parseFromString(result.html, 'text/html');
                    const nextRoot = parsed.querySelector('#weekly-attendance-container');
                    const nextResults = parsed.querySelector('[data-weekly-results]');
                    const currentResults = this.root.querySelector('[data-weekly-results]');
                    const nextYear = Number(nextRoot?.dataset.periodYear || 0);
                    const nextNumber = Number(nextRoot?.dataset.periodNumber || 0);
                    if (!nextRoot || !nextResults || !currentResults
                        || !Number.isSafeInteger(nextYear) || nextYear < 1
                        || !Number.isSafeInteger(nextNumber) || nextNumber < 1
                        || (requestedDirection === '' && (nextYear !== targetYear || nextNumber !== targetNumber))
                        || Number(nextRoot.dataset.workplaceId) !== requestedWorkplaceId) {
                        throw new Error('La respuesta no corresponde al periodo y estación solicitados.');
                    }
                    const currentTable = currentResults.querySelector('[data-weekly-attendance-table]');
                    const nextTable = nextResults.querySelector('[data-weekly-attendance-table]');
                    const nextContext = nextRoot.querySelector('[data-period-context]');
                    const currentContext = this.root.querySelector('[data-period-context]');
                    const nextLabel = nextRoot.querySelector('[data-period-label]');
                    const currentLabel = this.root.querySelector('[data-period-label]');
                    if (!nextContext || !currentContext || !nextLabel || !currentLabel) throw new Error('La respuesta no incluye el periodo visible.');
                    const nextStateMessage = nextRoot.querySelector('[data-period-state-message]');
                    const currentStateMessage = this.root.querySelector('[data-period-state-message]');
                    if (!nextStateMessage || !currentStateMessage) throw new Error('La respuesta no incluye el estado del periodo.');
                    if (currentTable && nextTable && window.jQuery?.fn?.DataTable
                        && window.jQuery.fn.DataTable.isDataTable(currentTable)) {
                        if (currentTable.tHead.rows[0].cells.length !== nextTable.tHead?.rows?.[0]?.cells?.length) {
                            window.jQuery(currentTable).DataTable().destroy();
                            currentResults.replaceWith(nextResults);
                            if (!initializeTable(this.root)) throw new Error('No se pudo reinicializar la tabla del periodo.');
                        } else {
                            updateDataTable(currentTable, nextTable);
                        }
                    } else if (!currentTable && nextTable) {
                        currentResults.replaceWith(nextResults);
                        const table = initializeTable(this.root);
                        if (!table) throw new Error('No se pudo inicializar la tabla del periodo.');
                    } else if (!currentTable || !nextTable) {
                        throw new Error('La respuesta del periodo no contiene una tabla consultable.');
                    }
                    currentContext.textContent = nextContext.textContent;
                    currentLabel.textContent = nextLabel.textContent;
                    currentStateMessage.replaceWith(nextStateMessage.cloneNode(true));
                    const nextSummary = nextRoot.querySelector('[data-weekly-summary]');
                    const currentSummary = this.root.querySelector('[data-weekly-summary]');
                    if (nextSummary && currentSummary) {
                        currentSummary.replaceWith(nextSummary.cloneNode(true));
                    }
                    this.periodYear = nextYear;
                    this.periodNumber = nextNumber;
                    this.periodType = nextRoot.dataset.periodType || '';
                    this.periodStart = nextRoot.dataset.periodStart || '';
                    this.periodEnd = nextRoot.dataset.periodEnd || '';
                    this.workplaceId = requestedWorkplaceId;
                    this.root.dataset.periodYear = String(nextYear);
                    this.root.dataset.periodNumber = String(nextNumber);
                    this.root.dataset.periodType = this.periodType;
                    this.root.dataset.periodStart = this.periodStart;
                    this.root.dataset.periodEnd = this.periodEnd;
                    this.root.dataset.todayLocal = nextRoot.dataset.todayLocal || '';
                    this.root.dataset.workplaceId = String(requestedWorkplaceId);
                    this.invalidateDetail();
                    this.filterWorker();
                    highlightCurrentDay(this.root);
                    this.persistNavigationState();
                } catch (error) {
                    if (requestSequence !== this.periodRequestSequence || error?.code === 'ERR_CANCELED' || error?.name === 'AbortError') return;
                    console.error('[PER-01] No se pudo actualizar la asistencia por periodo.', error);
                    this.error = error?.response?.data?.message || 'No fue posible actualizar el periodo. Se conserva la última consulta válida.';
                    const attemptedWorkplaceId = options.workplaceId;
                    if (attemptedWorkplaceId && attemptedWorkplaceId !== this.workplaceId) this.restoreWorkplaceSelection();
                } finally {
                    if (requestSequence === this.periodRequestSequence) {
                        this.periodAbortController = null;
                        this.loading = false;
                    }
                }
            },
            restoreWorkplaceSelection() {
                const selectorApi = typeof ModuleStationSelector !== 'undefined'
                    ? ModuleStationSelector
                    : window.ModuleStationSelector;
                const selector = selectorApi?.init?.('checador');
                const select = selector?.selector;
                if (!select) return;
                const option = Array.from(select.options).find((item) => {
                    const value = Number(String(item.value).replace(/^(?:estacion_|depto_)/, ''));
                    return value === this.workplaceId;
                });
                if (option) {
                    select.value = option.value;
                    selector.updateBadge?.();
                    const saved = selector.saveContext?.();
                    saved?.catch((error) => {
                        console.error('[AS01] No se pudo restaurar la localidad anterior.', error);
                    });
                }
            },
            invalidateDetail() {
                this.detailRequestSequence += 1;
                this.detailRequestContext = null;
                this.detail = null;
                this.detailError = '';
                const modalElement = document.querySelector('[data-weekly-detail-modal]');
                if (modalElement && window.bootstrap?.Modal) {
                    window.bootstrap.Modal.getOrCreateInstance(modalElement).hide();
                }
            },
            async handleClick(event) {
                const cell = event.target?.closest?.('[data-weekly-detail]');
                if (!cell || !this.root?.contains(cell)) return;
                await this.loadDetail(Number(cell.dataset.workerId || 0), cell.dataset.date || '');
            },
            async handleKeydown(event) {
                if (!['Enter', ' '].includes(event.key)) return;
                const cell = event.target?.closest?.('[data-weekly-detail]');
                if (!cell || !this.root?.contains(cell)) return;
                event.preventDefault();
                await this.loadDetail(Number(cell.dataset.workerId || 0), cell.dataset.date || '');
            },
            async loadDetail(workerId, date) {
                if (!workerId || !date) return;
                const token = csrfToken();
                if (!token || !window.axios?.post) {
                    this.detailError = 'El detalle no está disponible. Recarga la página e inténtalo de nuevo.';
                    return;
                }
                const requestSequence = ++this.detailRequestSequence;
                const requestContext = {
                    requestSequence,
                    workplaceId: this.workplaceId,
                    periodYear: this.periodYear,
                    periodNumber: this.periodNumber,
                    workerId,
                    date,
                };
                this.detailRequestContext = requestContext;
                this.detail = null;
                this.detailError = '';
                this.detailLoading = true;
                const modalElement = document.querySelector('[data-weekly-detail-modal]');
                const modal = modalElement && window.bootstrap?.Modal
                    ? window.bootstrap.Modal.getOrCreateInstance(modalElement)
                    : null;
                modal?.show();
                try {
                    const response = await window.axios.post(this.root.dataset.detailUrl, {
                        workplace_id: requestContext.workplaceId,
                        period_year: requestContext.periodYear,
                        period_number: requestContext.periodNumber,
                        worker_id: requestContext.workerId,
                        date: requestContext.date,
                    }, requestConfig());
                    if (requestSequence !== this.detailRequestSequence
                        || requestContext.periodYear !== this.periodYear
                        || requestContext.periodNumber !== this.periodNumber
                        || requestContext.workplaceId !== this.workplaceId) return;
                    const source = response?.data?.data;
                    if (response?.data?.success !== true || !source) throw new Error('No fue posible confirmar el detalle del día.');
                    const activeContext = this.detailRequestContext;
                    if (source.worker_id !== requestContext.workerId
                        || source.workplace_id !== requestContext.workplaceId
                        || source.date !== requestContext.date
                        || !activeContext
                        || activeContext.requestSequence !== requestContext.requestSequence
                        || activeContext.workerId !== requestContext.workerId
                        || activeContext.workplaceId !== requestContext.workplaceId
                        || activeContext.periodYear !== requestContext.periodYear
                        || activeContext.periodNumber !== requestContext.periodNumber
                        || activeContext.date !== requestContext.date) {
                        throw new Error('La respuesta no corresponde al colaborador, localidad y fecha seleccionados.');
                    }
                    const schedule = source.schedule || {};
                    const scheduleSegments = schedule.horario_local?.segmentos;
                    const workSegments = Array.isArray(scheduleSegments)
                        ? scheduleSegments.filter((segment) => String(segment?.tipo_segmento || 'WORK').toUpperCase() === 'WORK')
                        : [];
                    const scheduleTimes = workSegments.length > 0
                        ? workSegments.map((segment) => {
                            const start = String(segment?.hora_inicio_local || '');
                            const end = String(segment?.hora_fin_local || '');
                            const validTime = /^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/;
                            return validTime.test(start) && validTime.test(end)
                                ? start.slice(0, 5) + '–' + end.slice(0, 5)
                                : '';
                        }).filter(Boolean).join(' · ')
                        : '';
                    const scheduleLabel = schedule.estado_jornada === 'DAY_OFF'
                        ? 'Descanso programado'
                        : (source.schedule_error === 'unassigned' ? 'Sin programación'
                            : ([schedule.nombre, scheduleTimes].filter(Boolean).join(' · ')
                                || (source.schedule_error ? 'Horario no confirmado' : 'Horario disponible')));
                    const times = source.times || {};
                    const slots = [
                        ['ENTRY:1', 'Entrada'], ['EXIT:1', workSegments.length === 1 ? 'Salida' : 'Salida a comida'],
                        ['ENTRY:2', 'Regreso'], ['EXIT:2', 'Salida'],
                    ];
                    const expectedSlots = schedule.estado_jornada === 'DAY_OFF'
                        ? []
                        : (workSegments.length === 1 ? slots.slice(0, 2) : (workSegments.length > 1 ? slots : []));
                    const timeRows = slots
                        .filter(([key]) => expectedSlots.some(([expectedKey]) => expectedKey === key)
                            || (schedule.estado_jornada === 'DAY_OFF' && (times[key]?.time || times[key]?.ambiguous))
                            || (!expectedSlots.length && schedule.estado_jornada !== 'DAY_OFF' && (times[key]?.time || times[key]?.ambiguous)))
                        .map(([key, label]) => ({
                            label,
                            time: times[key]?.ambiguous ? 'Requiere revisión' : (times[key]?.time || 'No confirmada'),
                        }));
                    const incidenceEvidence = (Array.isArray(source.incidence_reasons) ? source.incidence_reasons : []).filter((item) =>
                        item && item.worker_id === requestContext.workerId
                        && item.workplace_id === requestContext.workplaceId
                        && typeof item.start_date === 'string' && typeof item.end_date === 'string'
                        && item.start_date <= requestContext.date && item.end_date >= requestContext.date
                        && typeof item.scope === 'string' && typeof item.category === 'string'
                        && typeof item.status === 'string' && Number.isInteger(item.revision) && item.revision > 0
                    );
                    const authorizedLatenessEvidence = source.authorized_lateness === true
                        && source.incidence_reason_status === 'ready'
                        && incidenceEvidence.some((item) => item.scope === 'WORKER'
                            && item.category === 'AUTHORIZED_LATENESS'
                            && item.status === 'ACTIVE'
                            && item.authorized === true);
                    const incidences = incidenceEvidence.map((item) => ({
                        categoryLabel: categoryLabels[item.category] || 'Incidencia administrativa',
                        statusLabel: statusLabels[item.status] || 'Estado no disponible',
                        statusClass: item.status === 'ACTIVE' ? 'bg-success-subtle border border-success-subtle text-body-emphasis' : (item.status === 'PENDING_APPROVAL' || item.status === 'RESOLVED_PENDING_AUTHORIZATION' ? 'bg-warning-subtle border border-warning-subtle text-body-emphasis' : 'bg-body-secondary border text-body-emphasis'),
                        revisionLabel: Number.isInteger(item.revision) && item.revision > 0 ? 'Revisión ' + item.revision : '',
                        href: typeof item.href === 'string' && item.href.startsWith('/departamento-operativo/recursos-humanos/checador/incidencias/') ? item.href : '',
                        originalReason: typeof item.original_reason === 'string' ? item.original_reason : '',
                        authorizationReason: typeof item.authorization_reason === 'string' ? item.authorization_reason : '',
                    }));
                    const m01Incidences = (Array.isArray(source.incidences) ? source.incidences : []).map((item) => {
                        const label = categoryLabels[item.category] || 'Incidencia administrativa';
                        const status = statusLabels[item.current_status] || 'Estado no disponible';
                        if (item.category === 'AUTHORIZED_LATENESS') {
                            return item.current_status === 'ACTIVE' && authorizedLatenessEvidence
                                ? 'Retardo autorizado'
                                : (item.current_status === 'ACTIVE'
                                    ? 'Incidencia activa · evaluación pendiente de aplicación'
                                    : label + ': ' + status);
                        }
                        return label + ': ' + status;
                    });
                    const administrativeEvaluation = source.administrative_evaluation || {};
                    const evaluationStatus = String(administrativeEvaluation.status || '').toUpperCase();
                    const humanReviewStatus = String(administrativeEvaluation.human_review_status || '').toUpperCase();
                    const administrativeLabels = {
                        FALTA: 'Falta registrada',
                        PERMISSION_APPLIED: 'Permiso aplicado',
                        VACATION_APPLIED: 'Vacaciones aplicadas',
                        DISABILITY_APPLIED: 'Incapacidad aplicada',
                        REVIEW_REQUIRED: 'Pendiente de revisión',
                    };
                    let administrativeStatus = administrativeLabels[evaluationStatus] || '';
                    if (humanReviewStatus === 'PENDING_REVIEW') administrativeStatus = 'Pendiente de revisión';
                    else if (evaluationStatus === 'FALTA' && humanReviewStatus === 'REVIEWED_REJECTED') administrativeStatus = 'Clasificación rechazada';
                    else if (evaluationStatus === 'FALTA' && humanReviewStatus !== 'REVIEWED_APPROVED') administrativeStatus = '';
                    const presentation = source.attendance_presentation;
                    if (!presentation || typeof presentation.label !== 'string' || typeof presentation.class !== 'string'
                        || typeof presentation.icon !== 'string' || typeof presentation.journey_status !== 'string'
                        || typeof presentation.rest_day !== 'boolean' || typeof presentation.hours_confirmed !== 'boolean') {
                        throw new Error('No fue posible confirmar el resultado de asistencia para este día.');
                    }
                    if (presentation.label === 'Retardo autorizado' && !authorizedLatenessEvidence) {
                        throw new Error('No fue posible confirmar la autorización administrativa de esta incidencia.');
                    }
                    const hoursConfirmed = presentation.hours_confirmed === true && Number.isInteger(source.confirmed_seconds);
                    this.detail = {
                        ...source,
                        authorizedLateness: authorizedLatenessEvidence,
                        activeLatenessAwaitingEvaluation: source.active_lateness_awaiting_evaluation === true,
                        timesList: timeRows,
                        scheduleLabel: presentation.rest_day ? '' : scheduleLabel,
                        dateLabel: formatNaturalDate(source.date),
                        scheduleError: source.schedule_error && source.schedule_error !== 'unassigned'
                            ? 'No fue posible confirmar el horario programado.' : '',
                        statusLabel: presentation.label,
                        statusClass: presentation.class,
                        statusIcon: presentation.icon,
                        journeyStatus: presentation.journey_status,
                        confirmedRest: presentation.rest_day,
                        administrativeStatus,
                        workedHours: presentation.rest_day ? 'No aplica'
                            : (hoursConfirmed ? this.formatSeconds(source.confirmed_seconds) : 'Pendientes de confirmar'),
                        hasConfirmedHours: hoursConfirmed,
                        incidences,
                        m01Incidences,
                    };
                } catch (error) {
                    if (requestSequence === this.detailRequestSequence) {
                        this.detailError = error?.response?.data?.message || error?.message || 'No fue posible consultar el detalle.';
                    }
                } finally {
                    if (requestSequence === this.detailRequestSequence) this.detailLoading = false;
                }
            },
            formatSeconds(seconds) {
                const value = Math.max(0, Number(seconds) || 0);
                return Math.floor(value / 3600) + ' h ' + String(Math.floor((value % 3600) / 60)).padStart(2, '0') + ' min';
            },
        }));
    });

    // Keep the institutional locality selector on the weekly route and carry
    // its newly saved, server-authorized selection into the next page request.
    document.addEventListener('DOMContentLoaded', () => {
        const selectorApi = typeof ModuleStationSelector !== 'undefined'
            ? ModuleStationSelector
            : window.ModuleStationSelector;
        if (!selectorApi || window.location.pathname.replace(/\/$/, '')
            !== '/departamento-operativo/recursos-humanos/checador/asistencia-semanal') return;
        selectorApi.init('checador', {
            customReload(selector) {
                const selected = selector?.getValue?.() || {};
                const workplaceId = Number(selected.id_estacion ?? selected.id_depto);
                const root = document.getElementById('weekly-attendance-container');
                const component = root && window.Alpine?.$data?.(root);
                if (Number.isSafeInteger(workplaceId) && workplaceId > 0 && component) {
                    component.changeWorkplace(workplaceId);
                }
            },
        });
    });

    document.addEventListener('DOMContentLoaded', () => {
        const root = document.getElementById('weekly-attendance-container');
        if (!root) return;
        root.addEventListener('click', (event) => {
            const cell = event.target?.closest?.('[data-weekly-detail]');
            if (!cell) return;
            const alpineData = window.Alpine?.$data?.(root);
            alpineData?.handleClick(event);
        });
        root.addEventListener('keydown', (event) => {
            const cell = event.target?.closest?.('[data-weekly-detail]');
            if (!cell) return;
            const alpineData = window.Alpine?.$data?.(root);
            alpineData?.handleKeydown(event);
        });
    });
})();
