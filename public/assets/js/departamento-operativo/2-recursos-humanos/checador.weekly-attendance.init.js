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

    function statusClass(status) {
        if (['evaluated', 'day_off_recorded'].includes(status)) return 'text-bg-success';
        if (['incomplete', 'journey_not_evaluated', 'calculation_pending'].includes(status)) return 'text-bg-info';
        if (['ambiguous', 'review', 'pending_review', 'classification_pending'].includes(status)) return 'text-bg-warning';
        if (['journey_unavailable', 'calculation_unavailable'].includes(status)) return 'text-bg-danger';
        return 'text-bg-secondary';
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
            lengthChange: false,
            pageLength: 25,
            order: [[0, 'asc']],
            dom: 'rt<"d-flex flex-wrap align-items-center justify-content-between gap-2 mt-2"ip>',
            language: { url: '/assets/libs/datatables.net/js/es-ES.json' },
            columnDefs: [{ targets: [1, 2, 3, 4, 5, 6, 7, 8], orderable: false }],
        });
    }

    document.addEventListener('alpine:init', () => {
        Alpine.data('as01WeeklyAttendance', () => ({
            root: null,
            weekStart: '',
            workplaceId: 0,
            workerSearch: '',
            loading: false,
            detailLoading: false,
            error: '',
            detailError: '',
            detail: null,
            init() {
                this.root = this.$root;
                this.weekStart = this.root.dataset.weekStart || '';
                this.workplaceId = Number(this.root.dataset.workplaceId || 0);
                initializeTable(this.root);
            },
            filterWorker() {
                const table = this.root?.querySelector('[data-weekly-attendance-table]');
                if (table && window.jQuery?.fn?.DataTable && window.jQuery.fn.DataTable.isDataTable(table)) {
                    window.jQuery(table).DataTable().search(this.workerSearch).draw();
                }
            },
            async changeWeek(value) {
                this.weekStart = value;
                await this.loadWeek();
            },
            async loadWeek() {
                if (this.loading) return;
                const input = this.root?.querySelector('#weekly-start');
                if (!this.weekStart || (input && !input.checkValidity())) {
                    input?.reportValidity();
                    this.error = 'Selecciona una semana válida que comience en lunes.';
                    return;
                }
                const token = csrfToken();
                if (!token || !window.axios?.post) {
                    this.error = 'La consulta semanal no está disponible. Recarga la página e inténtalo de nuevo.';
                    return;
                }
                this.loading = true;
                this.error = '';
                try {
                    const response = await window.axios.post(this.root.dataset.dataUrl, {
                        week_start: this.weekStart,
                        workplace_id: this.workplaceId,
                    }, requestConfig());
                    const result = response?.data;
                    if (!result || result.success !== true || typeof result.html !== 'string') throw new Error('Respuesta semanal no válida.');
                    const parsed = new DOMParser().parseFromString(result.html, 'text/html');
                    const nextResults = parsed.querySelector('[data-weekly-results]');
                    const currentResults = this.root.querySelector('[data-weekly-results]');
                    if (!nextResults || !currentResults) throw new Error('No se pudo actualizar la tabla semanal.');
                    const oldTable = currentResults.querySelector('[data-weekly-attendance-table]');
                    if (oldTable && window.jQuery?.fn?.DataTable && window.jQuery.fn.DataTable.isDataTable(oldTable)) {
                        window.jQuery(oldTable).DataTable().destroy();
                    }
                    currentResults.replaceWith(nextResults);
                    this.root.dataset.weekStart = this.weekStart;
                    if (window.Alpine?.initTree) window.Alpine.initTree(nextResults);
                    const hasTable = Boolean(nextResults.querySelector('[data-weekly-attendance-table]'));
                    const table = initializeTable(nextResults);
                    if (hasTable && !table) throw new Error('No se pudo inicializar la tabla semanal.');
                    this.filterWorker();
                    const params = new URLSearchParams(window.location.search);
                    params.set('week_start', this.weekStart);
                    params.set('workplace_id', String(this.workplaceId));
                    window.history.replaceState({}, '', window.location.pathname + '?' + params.toString());
                } catch (error) {
                    this.error = error?.response?.data?.message || error?.message || 'No fue posible consultar la asistencia semanal.';
                } finally {
                    this.loading = false;
                }
            },
            async handleClick(event) {
                const button = event.target?.closest?.('[data-weekly-detail]');
                if (!button || !this.root?.contains(button)) return;
                await this.loadDetail(Number(button.dataset.workerId || 0), button.dataset.date || '');
            },
            async loadDetail(workerId, date) {
                if (!workerId || !date || this.detailLoading) return;
                const token = csrfToken();
                if (!token || !window.axios?.post) {
                    this.detailError = 'El detalle no está disponible. Recarga la página e inténtalo de nuevo.';
                    return;
                }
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
                        workplace_id: this.workplaceId,
                        week_start: this.weekStart,
                        worker_id: workerId,
                        date,
                    }, requestConfig());
                    const source = response?.data?.data;
                    if (response?.data?.success !== true || !source) throw new Error('No fue posible confirmar el detalle del día.');
                    const automatic = source.automatic_lateness || {};
                    let technicalLabel = '';
                    if (automatic.status === 'PROVISIONAL' && automatic.provisional_indicator === 'POSIBLE_RETARDO') {
                        technicalLabel = 'Indicador técnico provisional: Posible retardo';
                    } else if (automatic.status === 'PROVISIONAL' && automatic.provisional_indicator === 'SIN_POSIBLE_RETARDO') {
                        technicalLabel = 'Indicador técnico provisional: Dentro de tolerancia';
                    } else if (automatic.status === 'RETARDO') {
                        technicalLabel = 'Resultado técnico persistido: ' + (automatic.justified ? 'Retardo justificado' : 'Retardo');
                    }
                    const times = source.times || {};
                    const timeRows = [
                        ['Entrada', times['ENTRY:1']], ['Salida a comida', times['EXIT:1']],
                        ['Regreso', times['ENTRY:2']], ['Salida', times['EXIT:2']],
                    ].map(([label, item]) => ({
                        label,
                        time: item?.ambiguous ? 'Requiere revisión' : (item?.time || 'No confirmada'),
                    }));
                    const schedule = source.schedule || {};
                    const scheduleSegments = schedule.horario_local?.segmentos;
                    const scheduleTimes = Array.isArray(scheduleSegments)
                        ? scheduleSegments.map((segment) => {
                            if (String(segment?.tipo_segmento || 'WORK').toUpperCase() !== 'WORK') return '';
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
                    const incidences = (Array.isArray(source.incidence_reasons) ? source.incidence_reasons : []).map((item) => ({
                        categoryLabel: categoryLabels[item.category] || 'Incidencia administrativa',
                        statusLabel: statusLabels[item.status] || 'Estado no disponible',
                        statusClass: item.status === 'ACTIVE' ? 'text-bg-success' : (item.status === 'PENDING_APPROVAL' || item.status === 'RESOLVED_PENDING_AUTHORIZATION' ? 'text-bg-warning' : 'text-bg-secondary'),
                        revisionLabel: Number.isInteger(item.revision) && item.revision > 0 ? 'Revisión ' + item.revision : '',
                        href: typeof item.href === 'string' && item.href.startsWith('/departamento-operativo/recursos-humanos/checador/incidencias/') ? item.href : '',
                        reason: item.reason || '',
                    }));
                    const m01Incidences = (Array.isArray(source.incidences) ? source.incidences : []).map((item) => {
                        const label = categoryLabels[item.category] || 'Incidencia administrativa';
                        const status = statusLabels[item.current_status] || 'Estado no disponible';
                        if (item.category === 'AUTHORIZED_LATENESS' && item.current_status === 'ACTIVE') return 'Retardo autorizado';
                        return label + ': ' + status;
                    });
                    this.detail = {
                        ...source,
                        timesList: timeRows,
                        scheduleLabel,
                        scheduleError: source.schedule_error ? 'No fue posible confirmar el horario programado.' : '',
                        statusLabel: attendanceLabels[source.attendance_status] || 'Resultado no confirmado',
                        statusClass: statusClass(source.attendance_status),
                        resultLabel: Number.isInteger(source.confirmed_seconds) ? 'Resultado definitivo' : 'Resultado provisional o pendiente',
                        resultClass: Number.isInteger(source.confirmed_seconds) ? 'text-bg-success' : 'text-bg-info',
                        administrativeStatus: typeof source.administrative_status === 'string' ? source.administrative_status : '',
                        technicalLabel,
                        confirmedHours: Number.isInteger(source.confirmed_seconds)
                            ? 'Horas confirmadas: ' + this.formatSeconds(source.confirmed_seconds)
                            : '',
                        incidences,
                        m01Incidences,
                    };
                } catch (error) {
                    this.detailError = error?.response?.data?.message || error?.message || 'No fue posible consultar el detalle.';
                } finally {
                    this.detailLoading = false;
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
                const value = selected.id_estacion ?? selected.id_depto;
                if (!Number.isInteger(value) || value < 1) {
                    window.location.assign(window.location.pathname);
                    return;
                }
                const url = new URL(window.location.href);
                url.searchParams.set('workplace_id', String(value));
                window.location.assign(url.toString());
            },
        });
    });

    document.addEventListener('DOMContentLoaded', () => {
        const root = document.getElementById('weekly-attendance-container');
        if (!root) return;
        root.addEventListener('click', (event) => {
            const button = event.target?.closest?.('[data-weekly-detail]');
            if (!button) return;
            const alpineData = window.Alpine?.$data?.(root);
            alpineData?.handleClick(event);
        });
    });
})();
