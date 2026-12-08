(() => {
    'use strict';

    const categoryLabels = {
        VACATION: 'Vacaciones', PERMISSION: 'Permiso', DISABILITY: 'Incapacidad',
        AUTHORIZED_LATENESS: 'Retardo autorizado',
        AUTHORIZED_EARLY_DEPARTURE: 'Salida anticipada autorizada', OFFICIAL_MISSION: 'Misión oficial',
    };
    const statusLabels = {
        PENDING_APPROVAL: 'Pendiente de autorización',
        RESOLVED_PENDING_AUTHORIZATION: 'Resuelta · pendiente de autorización',
        ACTIVE: 'Autorizada', REJECTED: 'Rechazada', CANCELLED: 'Cancelada', REVOKED: 'Revocada',
    };
    const attendanceLabels = {
        evaluated: 'Evaluación disponible', incomplete: 'Resultado provisional',
        day_off_recorded: 'Descanso registrado', no_observed_event: 'Sin marcación observada',
        classification_pending: 'Pendiente de clasificación', pending_review: 'Pendiente de revisión',
        review: 'Requiere revisión', ambiguous: 'Información por revisar',
        journey_unavailable: 'Resultado no disponible', journey_not_evaluated: 'Pendiente de evaluación',
        calculation_pending: 'Evaluación pendiente', calculation_unavailable: 'Cálculo no disponible',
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

    function normalizeMonday(value) {
        if (typeof value !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(value)) return '';
        const date = new Date(value + 'T00:00:00Z');
        if (!Number.isFinite(date.getTime()) || date.toISOString().slice(0, 10) !== value) return '';
        date.setUTCDate(date.getUTCDate() - ((date.getUTCDay() + 6) % 7));
        return date.toISOString().slice(0, 10);
    }

    function shiftWeek(value, offset) {
        const monday = normalizeMonday(value);
        if (!monday || !Number.isInteger(offset)) return '';
        const date = new Date(monday + 'T00:00:00Z');
        date.setUTCDate(date.getUTCDate() + (offset * 7));
        return date.toISOString().slice(0, 10);
    }

    function highlightCurrentDay(root) {
        const today = currentLocalDate();
        root?.querySelectorAll('[data-weekly-date]').forEach((header) => {
            const current = header.dataset.weeklyDate === today;
            header.classList.toggle('bg-primary-subtle', current);
            header.classList.toggle('border-primary-subtle', current);
            if (current) header.setAttribute('aria-current', 'date');
            else header.removeAttribute('aria-current');
        });
    }

    function statusClass(status) {
        if (status === 'evaluated') return 'bg-success-subtle border border-success-subtle text-body-emphasis';
        if (status === 'day_off_recorded') return 'bg-primary-subtle border border-primary-subtle text-body-emphasis';
        if (['incomplete', 'journey_not_evaluated', 'calculation_pending'].includes(status)) return 'bg-info-subtle border border-info-subtle text-body-emphasis';
        if (['ambiguous', 'review', 'pending_review', 'classification_pending'].includes(status)) return 'bg-warning-subtle border border-warning-subtle text-body-emphasis';
        if (['journey_unavailable', 'calculation_unavailable'].includes(status)) return 'bg-danger-subtle border border-danger-subtle text-body-emphasis';
        return 'bg-body-secondary border text-body-emphasis';
    }

    function initializeTable(root) {
        const table = root?.querySelector('[data-weekly-attendance-table]');
        if (!table || !window.jQuery?.fn?.DataTable) return null;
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
            dom: 'lrt<"d-flex flex-wrap align-items-center justify-content-between gap-2 mt-2"ip>',
            language: { url: '/assets/libs/datatables.net/js/es-ES.json' },
            columnDefs: [{ targets: [1, 2, 3, 4, 5, 6, 7, 8], orderable: false }],
        });
    }

    function copyTableHeaders(currentTable, nextTable) {
        const currentHeaders = Array.from(currentTable.tHead?.rows?.[0]?.cells || []);
        const nextHeaders = Array.from(nextTable.tHead?.rows?.[0]?.cells || []);
        if (currentHeaders.length !== nextHeaders.length || currentHeaders.length !== 9) {
            throw new Error('La estructura semanal recibida no coincide con la tabla activa.');
        }
        currentHeaders.forEach((current, index) => {
            const next = nextHeaders[index];
            current.replaceChildren(...Array.from(next.childNodes, (node) => node.cloneNode(true)));
            current.className = next.className;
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
        if (nextRows.some((row) => row.cells.length !== 9)) {
            throw new Error('La tabla semanal recibida tiene columnas incompletas.');
        }
        const previousRows = api.rows().nodes().toArray();
        const previousHeaders = Array.from(currentTable.tHead.rows[0].cells, (cell) => ({
            html: cell.innerHTML,
            className: cell.className,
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
            weekStart: '',
            weekInput: '',
            workplaceId: 0,
            workerSearch: '',
            loading: false,
            detailLoading: false,
            error: '',
            detailError: '',
            detail: null,
            detailRequestSequence: 0,
            detailRequestContext: null,
            weekRequestSequence: 0,
            weekAbortController: null,
            init() {
                this.root = this.$root;
                this.weekStart = this.root.dataset.weekStart || '';
                this.weekInput = this.weekStart;
                this.workplaceId = Number(this.root.dataset.workplaceId || 0);
                initializeTable(this.root);
                highlightCurrentDay(this.root);
            },
            filterWorker() {
                const table = this.root?.querySelector('[data-weekly-attendance-table]');
                if (table && window.jQuery?.fn?.DataTable && window.jQuery.fn.DataTable.isDataTable(table)) {
                    window.jQuery(table).DataTable().search(this.workerSearch).draw();
                }
            },
            async changeWeek(value) {
                if (this.loading) return;
                this.weekInput = normalizeMonday(value) || value;
                await this.loadWeek();
            },
            async navigateWeek(offset) {
                if (this.loading) return;
                const nextWeek = shiftWeek(this.weekStart, offset);
                if (!nextWeek) {
                    this.error = 'No se pudo calcular la semana solicitada.';
                    return;
                }
                this.weekInput = nextWeek;
                const request = this.loadWeek();
                await request;
            },
            async changeWorkplace(workplaceId) {
                const nextWorkplaceId = Number(workplaceId);
                if (this.loading || !Number.isSafeInteger(nextWorkplaceId) || nextWorkplaceId < 1) return;
                if (nextWorkplaceId === this.workplaceId) return;
                await this.loadWeek({ workplaceId: nextWorkplaceId });
            },
            async loadWeek(options = {}) {
                const input = this.root?.querySelector('#weekly-start');
                const requestedWeek = normalizeMonday(this.weekInput);
                if (!requestedWeek || (input && !input.checkValidity())) {
                    input?.reportValidity();
                    this.error = 'Selecciona una fecha válida para consultar su semana laboral.';
                    return;
                }
                const token = csrfToken();
                if (!token || !window.axios?.post) {
                    this.error = 'La consulta semanal no está disponible. Recarga la página e inténtalo de nuevo.';
                    return;
                }
                const requestSequence = ++this.weekRequestSequence;
                const requestedWorkplaceId = options.workplaceId ?? this.workplaceId;
                if (!Number.isSafeInteger(requestedWorkplaceId) || requestedWorkplaceId < 1) {
                    this.error = 'Selecciona una localidad autorizada.';
                    return;
                }
                this.weekAbortController?.abort();
                const abortController = new AbortController();
                this.weekAbortController = abortController;
                this.loading = true;
                this.error = '';
                try {
                    const response = await window.axios.post(this.root.dataset.dataUrl, {
                        week_start: requestedWeek,
                        workplace_id: requestedWorkplaceId,
                    }, { ...requestConfig(), signal: abortController.signal });
                    if (requestSequence !== this.weekRequestSequence) return;
                    const result = response?.data;
                    if (!result || result.success !== true || typeof result.html !== 'string') throw new Error('Respuesta semanal no válida.');
                    const parsed = new DOMParser().parseFromString(result.html, 'text/html');
                    const nextRoot = parsed.querySelector('#weekly-attendance-container');
                    const nextResults = parsed.querySelector('[data-weekly-results]');
                    const currentResults = this.root.querySelector('[data-weekly-results]');
                    if (!nextRoot || !nextResults || !currentResults
                        || nextRoot.dataset.weekStart !== requestedWeek
                        || Number(nextRoot.dataset.workplaceId) !== requestedWorkplaceId) {
                        throw new Error('La respuesta semanal no corresponde a la semana y localidad solicitadas.');
                    }
                    const currentTable = currentResults.querySelector('[data-weekly-attendance-table]');
                    const nextTable = nextResults.querySelector('[data-weekly-attendance-table]');
                    const nextContext = nextRoot.querySelector('[data-weekly-context]');
                    const currentContext = this.root.querySelector('[data-weekly-context]');
                    if (!nextContext || !currentContext) throw new Error('La respuesta semanal no incluye su periodo visible.');
                    if (currentTable && nextTable && window.jQuery?.fn?.DataTable
                        && window.jQuery.fn.DataTable.isDataTable(currentTable)) {
                        updateDataTable(currentTable, nextTable);
                    } else if (!currentTable && nextTable) {
                        currentResults.replaceWith(nextResults);
                        const table = initializeTable(this.root);
                        if (!table) throw new Error('No se pudo inicializar la tabla semanal.');
                    } else if (!currentTable || !nextTable) {
                        throw new Error('La respuesta semanal no contiene una tabla consultable.');
                    }
                    currentContext.textContent = nextContext.textContent;
                    this.weekStart = requestedWeek;
                    this.weekInput = requestedWeek;
                    this.workplaceId = requestedWorkplaceId;
                    this.root.dataset.weekStart = requestedWeek;
                    this.root.dataset.workplaceId = String(requestedWorkplaceId);
                    this.invalidateDetail();
                    this.filterWorker();
                    highlightCurrentDay(this.root);
                } catch (error) {
                    if (requestSequence !== this.weekRequestSequence || error?.code === 'ERR_CANCELED' || error?.name === 'AbortError') return;
                    console.error('[AS01] No se pudo actualizar la asistencia semanal.', error);
                    this.weekInput = this.weekStart;
                    this.error = error?.response?.data?.message || 'No fue posible actualizar la semana. Se conserva la última consulta válida.';
                    const attemptedWorkplaceId = options.workplaceId;
                    if (attemptedWorkplaceId && attemptedWorkplaceId !== this.workplaceId) this.restoreWorkplaceSelection();
                } finally {
                    if (requestSequence === this.weekRequestSequence) {
                        this.weekAbortController = null;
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
                    weekStart: this.weekStart,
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
                        week_start: requestContext.weekStart,
                        worker_id: requestContext.workerId,
                        date: requestContext.date,
                    }, requestConfig());
                    if (requestSequence !== this.detailRequestSequence
                        || requestContext.weekStart !== this.weekStart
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
                        || activeContext.weekStart !== requestContext.weekStart
                        || activeContext.date !== requestContext.date) {
                        throw new Error('La respuesta no corresponde al colaborador, localidad y fecha seleccionados.');
                    }
                    const automatic = source.automatic_lateness || {};
                    let technicalLabel = '';
                    if (automatic.status === 'PROVISIONAL' && automatic.provisional_indicator === 'POSIBLE_RETARDO') {
                        technicalLabel = 'Indicador técnico provisional: Posible retardo';
                    } else if (automatic.status === 'PROVISIONAL' && automatic.provisional_indicator === 'SIN_POSIBLE_RETARDO') {
                        technicalLabel = 'Indicador técnico provisional: Dentro de tolerancia';
                    } else if (automatic.status === 'RETARDO') {
                        technicalLabel = 'Resultado técnico persistido: ' + (automatic.justified === true ? 'Retardo justificado' : 'Retardo');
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
                        : [schedule.nombre, scheduleTimes].filter(Boolean).join(' · ')
                            || (source.schedule_error ? 'Horario no confirmado' : 'Horario disponible');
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
                                    ? 'Retardo · autorización no confirmada'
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
                    const confirmed = Number.isInteger(source.confirmed_seconds);
                    const confirmedRest = schedule.estado_jornada === 'DAY_OFF' && timeRows.length === 0;
                    this.detail = {
                        ...source,
                        authorizedLateness: authorizedLatenessEvidence,
                        timesList: timeRows,
                        scheduleLabel: confirmedRest ? '' : scheduleLabel,
                        dateLabel: formatNaturalDate(source.date),
                        scheduleError: source.schedule_error ? 'No fue posible confirmar el horario programado.' : '',
                        statusLabel: confirmedRest
                            ? (confirmed ? 'Descanso confirmado' : 'Descanso programado')
                            : (confirmed ? 'Resultado definitivo' : (attendanceLabels[source.attendance_status] || 'Resultado no confirmado')),
                        statusClass: confirmedRest
                            ? 'bg-primary-subtle border border-primary-subtle text-body-emphasis'
                            : (confirmed ? 'bg-success-subtle border border-success-subtle text-body-emphasis' : statusClass(source.attendance_status)),
                        administrativeStatus,
                        technicalLabel,
                        confirmedHours: Number.isInteger(source.confirmed_seconds) && !confirmedRest
                            ? 'Horas confirmadas: ' + this.formatSeconds(source.confirmed_seconds)
                            : '',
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
