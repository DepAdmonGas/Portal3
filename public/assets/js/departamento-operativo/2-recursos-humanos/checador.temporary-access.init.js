(() => {
    'use strict';
    const initTemporaryPinSelect2 = (modal) => {
        const $ = window.jQuery;
        if (!$?.fn?.select2 || !modal) return;
        modal.querySelectorAll('[data-temporary-pin-select2]').forEach((select) => {
            const $select = $(select);
            if ($select.hasClass('select2-hidden-accessible')) return;
            $select.select2({
                width: '100%',
                language: 'es',
                minimumResultsForSearch: 0,
                placeholder: 'Buscar colaborador',
                allowClear: true,
                dropdownParent: $(modal),
            });
            $select.next('.select2-container').css('width', '100%');
        });
    };
    const destroyTemporaryPinSelect2 = (modal) => {
        const $ = window.jQuery;
        if (!$?.fn?.select2 || !modal) return;
        modal.querySelectorAll('select.select2-hidden-accessible[data-temporary-pin-select2]').forEach((select) => {
            $(select).select2('destroy');
        });
    };
    const createRequestUuid = () => {
        const cryptoApi = window.crypto;
        if (typeof cryptoApi?.randomUUID === 'function') return cryptoApi.randomUUID();
        if (typeof cryptoApi?.getRandomValues !== 'function') return '';
        const bytes = cryptoApi.getRandomValues(new Uint8Array(16));
        bytes[6] = (bytes[6] & 0x0f) | 0x40;
        bytes[8] = (bytes[8] & 0x3f) | 0x80;
        const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
        return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
    };
    const reloadTemporaryAccessDataTables = (resetPaging = false, source = null) => {
        const $ = window.jQuery;
        if (!$?.fn?.DataTable) return false;
        let refreshed = false;
        document.querySelectorAll('#temporary-access-history-table, #administrative-pin-history-table').forEach((table) => {
            if (source && table.dataset.historySource !== source) return;
            if (!$.fn.DataTable.isDataTable(table)) return;
            if (!resetPaging && table.dataset.historyLoading === '1') return;
            $(table).DataTable().ajax.reload(null, resetPaging);
            refreshed = true;
        });
        return refreshed;
    };
    const refreshTemporaryAccessHistory = async (url) => {
        if (reloadTemporaryAccessDataTables(true, 'attendance')) return;
        const historyRegion = document.querySelector('#temporary-access-history-region');
        if (!url || !historyRegion) return;
        try {
            const response = await fetch(url, { method: 'GET', credentials: 'same-origin', cache: 'no-store', headers: { 'Accept': 'text/html' } });
            if (!response.ok) return;
            const refreshedDocument = new DOMParser().parseFromString(await response.text(), 'text/html');
            const refreshedHistory = refreshedDocument.querySelector('#temporary-access-history-region');
            if (refreshedHistory) historyRegion.innerHTML = refreshedHistory.innerHTML;
        } catch (_) {}
    };
    const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (character) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
    })[character]);
    const statusBadge = (status, type) => {
        const label = status?.label || 'Estado no identificado';
        if (type !== 'display') return label;
        const tones = new Set(['primary', 'success', 'secondary', 'warning', 'danger', 'info']);
        const tone = tones.has(status?.tone) ? status.tone : 'secondary';
        const badgeClass = {
            primary: 'bg-primary-subtle border border-primary-subtle',
            success: 'bg-success-subtle border border-success-subtle',
            warning: 'bg-warning-subtle border border-warning-subtle',
            danger: 'bg-danger-subtle border border-danger-subtle',
            info: 'bg-info-subtle border border-info-subtle',
            secondary: 'bg-body-secondary border',
        }[tone];
        return `<span class="badge checador-status-badge rounded-pill fw-semibold d-inline-flex align-items-center gap-1 text-body-emphasis ${badgeClass}"><i class="ti ti-info-circle" aria-hidden="true"></i>${escapeHtml(label)}</span>`;
    };
    const dateTimeCell = (date, type) => {
        const display = typeof date?.display === 'string' ? date.display : 'No disponible';
        if (type !== 'display') return display;
        const title = date?.local === true && date?.timezone
            ? `Zona horaria: ${date.timezone}`
            : 'Hora UTC';
        return `<span title="${escapeHtml(title)}">${escapeHtml(display)}</span>`;
    };
    const initHistoryDataTables = () => {
        const $ = window.jQuery;
        if (!$?.fn?.DataTable) return;
        const pageQuery = new URLSearchParams(window.location.search || '');
        const attendanceSort = { date: 3, worker: 0, status: 4 };
        document.querySelectorAll('#temporary-access-history-table, #administrative-pin-history-table').forEach((table) => {
            if ($.fn.DataTable.isDataTable(table)) return;
            const source = table.dataset.historySource;
            const workplaceId = String(table.dataset.workplaceId || '');
            const url = table.dataset.historyUrl;
            if (!['attendance', 'administrative'].includes(source) || !/^\d+$/.test(workplaceId) || !url) return;
            const isAttendance = source === 'attendance';
            const columns = isAttendance ? [
                { data: 'worker_name', defaultContent: 'No disponible', render: (value, type) => type === 'display' ? escapeHtml(value) : value },
                { data: 'device_name', defaultContent: 'Dispositivo', render: (value, type) => type === 'display' ? escapeHtml(value) : value },
                { data: 'reason_label', defaultContent: 'Motivo no identificado', render: (value, type) => type === 'display' ? escapeHtml(value) : value },
                { data: 'requested_display', render: dateTimeCell },
                { data: 'status_display', render: statusBadge },
                { data: 'expiry_display', render: dateTimeCell },
                { data: 'actions_html', orderable: false, searchable: false, defaultContent: '—', render: (value, type) => type === 'display' ? (value || '—') : '' },
            ] : [
                { data: 'issued_display', render: dateTimeCell },
                { data: 'actor_name', defaultContent: 'No disponible', render: (value, type) => type === 'display' ? escapeHtml(value) : value },
                { data: 'device_name', defaultContent: 'Dispositivo', render: (value, type) => type === 'display' ? escapeHtml(value) : value },
                { data: 'pin_status', render: statusBadge },
                { data: 'session_status', render: statusBadge },
                { data: 'expires_display', render: dateTimeCell },
                { data: 'session_expires_display', defaultContent: null, render: (value, type) => value ? dateTimeCell(value, type) : (type === 'display' ? '—' : '') },
                { data: 'actions_html', orderable: false, searchable: false, defaultContent: '—', render: (value, type) => type === 'display' ? (value || '—') : '' },
            ];
            const restoredOrder = Number(pageQuery.get('history_table_order'));
            const restoredDirection = pageQuery.get('history_table_direction');
            const hasRestoredOrder = pageQuery.has('history_table_order') && Number.isInteger(restoredOrder)
                && restoredOrder >= 0 && restoredOrder <= 5 && ['asc', 'desc'].includes(restoredDirection);
            const restoredLength = Number(pageQuery.get('history_table_length'));
            const pageLength = isAttendance && [25, 50, 75, 100].includes(restoredLength) ? restoredLength : 25;
            const restoredStart = Number(pageQuery.get('history_table_start'));
            const displayStart = isAttendance && Number.isInteger(restoredStart) && restoredStart >= 0
                && restoredStart <= 1000000 && restoredStart % pageLength === 0 ? restoredStart : 0;
            const initialOrder = isAttendance
                ? [hasRestoredOrder ? [restoredOrder, restoredDirection] : [attendanceSort[pageQuery.get('history_sort')] ?? 3, ['asc', 'desc'].includes(pageQuery.get('history_direction')) ? pageQuery.get('history_direction') : 'desc']]
                : [[0, 'desc']];
            let pendingRequest = null;
            let sequence = 0;
            let lastGood = null;
            let errorBox = null;
            const showHistoryError = (message) => {
                if (!errorBox) {
                    errorBox = document.createElement('div');
                    errorBox.className = 'alert alert-warning mt-2';
                    errorBox.setAttribute('role', 'alert');
                    table.closest('.datatables, .table-responsive')?.before(errorBox);
                }
                errorBox.textContent = message;
                errorBox.hidden = !message;
            };
            $(table).DataTable({
                processing: true,
                serverSide: true,
                deferRender: true,
                autoWidth: false,
                pageLength,
                displayStart,
                search: { search: isAttendance ? (pageQuery.get('history_table_search') || '').slice(0, 100) : '' },
                lengthMenu: [25, 50, 75, 100],
                order: initialOrder,
                searching: true,
                ordering: true,
                stateSave: false,
                columnDefs: [
                    { targets: '_all', className: 'align-middle' },
                    { targets: -1, orderable: false, searchable: false, className: 'align-middle text-center' },
                ],
                ajax: (request, callback, settings) => {
                    const current = ++sequence;
                    if (pendingRequest) pendingRequest.abort();
                    table.dataset.historyLoading = '1';
                    request.table = source;
                    request.workplace_id = workplaceId;
                    if (isAttendance) {
                        ['status', 'search', 'worker_id', 'from', 'to'].forEach((key) => {
                            request[`history_${key}`] = pageQuery.get(`history_${key}`) || '';
                        });
                    }
                    const finishFailure = (message) => {
                        if (settings?.oLanguage) { settings.oLanguage.sEmptyTable = ''; settings.oLanguage.sZeroRecords = ''; }
                        showHistoryError(message + (lastGood ? ' Se muestra la última consulta confirmada; actualiza para reintentar.' : ' No se pudo confirmar el historial.'));
                        callback(lastGood ? { ...lastGood, draw: request.draw } : { draw: request.draw, recordsTotal: 0, recordsFiltered: 0, data: [] });
                    };
                    pendingRequest = $.ajax({ url, type: 'GET', data: request, dataType: 'json', cache: false });
                    pendingRequest.done((json) => {
                        if (current !== sequence) return;
                        pendingRequest = null;
                        delete table.dataset.historyLoading;
                        if (!json || !Number.isInteger(json.draw) || json.draw !== Number(request.draw)
                            || !Number.isInteger(json.recordsTotal) || json.recordsTotal < 0
                            || !Number.isInteger(json.recordsFiltered) || json.recordsFiltered < 0
                            || json.recordsFiltered > json.recordsTotal || !Array.isArray(json.data)
                            || (json.error !== undefined && (typeof json.error !== 'string' || json.error !== ''))) {
                            finishFailure('La respuesta del historial no es válida.');
                            return;
                        }
                        lastGood = json;
                        if (settings?.oLanguage) { settings.oLanguage.sEmptyTable = 'No hay registros en este historial.'; settings.oLanguage.sZeroRecords = 'No se encontraron registros.'; }
                        showHistoryError('');
                        callback(json);
                    }).fail((xhr, status) => {
                        if (current !== sequence || status === 'abort') return;
                        pendingRequest = null;
                        delete table.dataset.historyLoading;
                        if ([401, 403, 422].includes(xhr?.status)) lastGood = null;
                        const messages = {
                            401: 'La sesión terminó. Inicia sesión nuevamente.',
                            403: 'No tienes acceso al historial o cambió la estación. Recarga la página y verifica la estación seleccionada.',
                            422: 'La consulta no es válida o cambió la estación en otra pestaña. Recarga la página y verifica los filtros.',
                            500: 'No fue posible consultar el historial.',
                            503: 'El historial no está disponible en este momento.',
                        };
                        finishFailure(messages[xhr?.status] || (status === 'parsererror' ? 'La respuesta del historial no es válida.' : 'No fue posible conectar para consultar el historial.'));
                    });
                },
                columns,
                language: { url: '/assets/libs/datatables.net/js/es-ES.json' },
                initComplete() {
                    if (isAttendance) document.querySelectorAll('[data-temporary-server-pagination]').forEach((element) => { element.hidden = true; });
                    this.api().columns.adjust();
                },
            });
        });
    };
    const init = () => {
        document.addEventListener('submit', async (event) => {
            const form = event.target;
            if (!form?.matches?.('form[data-temporary-pin-cancel]')) return;
            event.preventDefault();
            if (form.dataset.cancelPending === '1') return;
            form.dataset.cancelPending = '1';
            const button = form.querySelector('button[type="submit"]');
            const addedFields = [];
            if (button) button.disabled = true;
            try {
                const title = '¿Deseas cancelar este PIN temporal?';
                const message = 'El código dejará de estar disponible para registrar asistencia.';
                const confirmed = window.Swal?.fire
                    ? (await window.Swal.fire({ icon: 'warning', title, text: message, showCancelButton: true,
                        confirmButtonText: 'Cancelar PIN', cancelButtonText: 'Volver', reverseButtons: true })).isConfirmed
                    : window.confirm(`${title}\n\n${message}`);
                if (!confirmed) {
                    delete form.dataset.cancelPending;
                    if (button) button.disabled = false;
                    return;
                }
                const addField = (name, value) => {
                    const input = document.createElement('input');
                    input.type = 'hidden'; input.name = name; input.value = value;
                    form.appendChild(input);
                    addedFields.push(input);
                };
                addField('confirm_action', '1');
                const query = new URLSearchParams(window.location.search || '');
                ['status', 'search', 'worker_id', 'from', 'to', 'sort', 'direction', 'page'].forEach((key) => {
                    const value = query.get(`history_${key}`);
                    if (value && value.length <= 100) addField(`history_${key}`, value);
                });
                const table = document.querySelector('#temporary-access-history-table');
                const $ = window.jQuery;
                if (table && $?.fn?.DataTable?.isDataTable(table)) {
                    const api = $(table).DataTable();
                    const info = api.page.info();
                    const order = api.order()[0];
                    addField('history_table_search', api.search().slice(0, 100));
                    addField('history_table_start', String(info.start));
                    addField('history_table_length', String(info.length));
                    if (order) {
                        addField('history_table_order', String(order[0]));
                        addField('history_table_direction', String(order[1]));
                    }
                }
                form.submit();
            } catch (_) {
                addedFields.forEach((field) => field.remove());
                delete form.dataset.cancelPending;
                if (button) button.disabled = false;
                window.alert('No fue posible iniciar la cancelación. Intenta nuevamente.');
            }
        });
        if (typeof window.fetch === 'function') document.querySelectorAll('[data-temporary-pin-issue]').forEach((form) => {
            const button = form.querySelector('button[type="submit"]');
            const result = form.querySelector('[data-temporary-pin-result]');
            const pin = result.querySelector('[data-one-time-pin]');
            const message = result.querySelector('[data-direct-message]');
            const expiry = result.querySelector('[data-direct-expiry]');
            const modal = form.closest('.modal');
            const workerSelect = form.querySelector('[data-temporary-worker-select]');
            const deviceSelect = form.querySelector('[data-temporary-device-select]');
            const deviceField = form.querySelector('[data-temporary-device-field]');
            const candidatePair = form.querySelector('[data-temporary-candidate-pair]');
            const reasonSelect = form.querySelector('[name="reason"]');
            const requestUuidField = form.querySelector('[name="request_uuid"]');
            const initialReason = reasonSelect?.value ?? '';
            let submitted = false;
            let inFlight = false;
            let completed = false;
            let pinWasDisplayed = false;
            let retryBody = null;
            let discarded = false;
            let clearTimer;
            const clearSecret = () => {
                if (pin.textContent) message.textContent = 'PIN emitido. Por seguridad no se vuelve a mostrar. Consulta el historial.';
                pin.textContent = ''; expiry.textContent = ''; window.clearTimeout(clearTimer);
            };
            const resetConfirmedDirectRequest = () => {
                if (form.id !== 'temporary-direct-form') return false;
                const nextUuid = createRequestUuid();
                if (!nextUuid || !requestUuidField) {
                    result.classList.remove('alert-success', 'alert-info');
                    result.classList.add('alert-warning');
                    result.classList.remove('d-none');
                    message.textContent = 'No se pudo preparar una nueva solicitud. La autorización anterior permanece registrada; consulta el historial.';
                    return false;
                }
                destroyTemporaryPinSelect2(modal);
                requestUuidField.value = nextUuid;
                submitted = false;
                inFlight = false;
                completed = false;
                pinWasDisplayed = false;
                retryBody = null;
                discarded = false;
                window.clearTimeout(clearTimer);
                pin.textContent = '';
                expiry.textContent = '';
                message.textContent = '';
                result.classList.remove('alert-info', 'alert-success', 'alert-warning');
                result.classList.add('d-none');
                form.querySelectorAll('select').forEach((field) => { field.disabled = false; });
                if (workerSelect) {
                    workerSelect.value = '';
                    workerSelect.dispatchEvent(new Event('change', { bubbles: true }));
                }
                if (reasonSelect) {
                    reasonSelect.value = initialReason;
                    reasonSelect.dispatchEvent(new Event('change', { bubbles: true }));
                }
                if (candidatePair) candidatePair.value = '';
                button.disabled = true;
                if (modal?.classList.contains('show')) initTemporaryPinSelect2(modal);
                return true;
            };
            modal?.addEventListener('hide.bs.modal', () => { if (submitted) discarded = true; clearSecret(); });
            window.addEventListener('pagehide', () => { discarded = true; clearSecret(); });
            if (workerSelect && deviceSelect && deviceField && candidatePair) {
                const syncCandidate = () => {
                    candidatePair.value = workerSelect.value && deviceSelect.value
                        ? `${workerSelect.value}:${deviceSelect.value}`
                        : '';
                    button.disabled = !candidatePair.value || !reasonSelect?.value;
                };
                const updateDevices = () => {
                    const selectedWorker = workerSelect.selectedOptions[0];
                    let devices = [];
                    try { devices = JSON.parse(selectedWorker?.dataset.authorizedDevices || '[]'); } catch (_) { devices = []; }
                    deviceSelect.replaceChildren(new Option('Seleccionar dispositivo', ''));
                    devices.forEach((device) => {
                        if (!Number.isInteger(Number(device.device_id)) || Number(device.device_id) < 1 || !device.device_name) return;
                        deviceSelect.add(new Option(String(device.device_name), String(device.device_id)));
                    });
                    const deviceCount = deviceSelect.options.length - 1;
                    deviceField.hidden = deviceCount < 2;
                    deviceSelect.required = deviceCount > 1;
                    deviceSelect.disabled = deviceCount < 2;
                    if (deviceCount === 1) deviceSelect.value = deviceSelect.options[1].value;
                    else deviceSelect.value = '';
                    syncCandidate();
                };
                workerSelect.addEventListener('change', updateDevices);
                window.jQuery?.(workerSelect)?.on?.('select2:select.temporaryPin select2:clear.temporaryPin', (event) => {
                    const eventType = String(event.type || '').split('.')[0];
                    const selectedWorkerId = String(event.params?.data?.id ?? '');
                    const hasMatchingWorker = Array.from(workerSelect.options).some((option) => option.value === selectedWorkerId && selectedWorkerId !== '');
                    workerSelect.value = eventType === 'select2:select' && hasMatchingWorker ? selectedWorkerId : '';
                    workerSelect.dispatchEvent(new Event('change', { bubbles: true }));
                });
                deviceSelect.addEventListener('change', syncCandidate);
                reasonSelect?.addEventListener('change', syncCandidate);
                updateDevices();
            } else {
                button.disabled = false;
            }
            modal?.addEventListener('hidden.bs.modal', () => {
                if (completed) resetConfirmedDirectRequest();
            });
            form.addEventListener('submit', async (event) => {
                event.preventDefault();
                if (inFlight || completed) return;
                if (!retryBody) retryBody = new FormData(form);
                const body = retryBody;
                submitted = true;
                inFlight = true;
                button.disabled = true;
                form.querySelectorAll('select').forEach((field) => { field.disabled = true; });
                result.classList.remove('d-none', 'alert-success', 'alert-warning');
                result.classList.add('alert-info');
                message.textContent = 'Generando PIN…';
                clearSecret();
                try {
                    const response = await fetch(form.action, { method: 'POST', body, credentials: 'same-origin', cache: 'no-store', redirect: 'error', headers: { 'Accept': 'application/json' } });
                    const payload = await response.json();
                    result.classList.remove('alert-info');
                    if (response.status === 201 && payload.ok === true && /^[0-9]{6}$/.test(payload.data?.temporary_pin ?? '') && payload.data.request_uuid === body.get('request_uuid')) {
                        completed = true;
                        result.classList.add('alert-success');
                        message.textContent = 'PIN generado para ' + (payload.worker_name || 'el colaborador') + '.';
                        const expires = Date.parse(String(payload.data.pin_expires_at_utc).replace(' ', 'T') + 'Z');
                        if (!discarded && Number.isFinite(expires) && expires > Date.now()) {
                            pin.textContent = payload.data.temporary_pin;
                            pinWasDisplayed = true;
                            expiry.textContent = 'Vence: ' + new Date(expires).toLocaleString('es-MX');
                            clearTimer = window.setTimeout(clearSecret, Math.min(900000, expires - Date.now()));
                        } else {
                            message.textContent = 'PIN emitido. Por seguridad no se vuelve a mostrar. Consulta el historial.';
                        }
                        await refreshTemporaryAccessHistory(form.dataset.temporaryHistoryUrl);
                        if (discarded && !pinWasDisplayed) resetConfirmedDirectRequest();
                    } else {
                        result.classList.add('alert-warning');
                        message.textContent = (payload.message || 'No se pudo confirmar la emisión.') + ' Consulta el historial; si no aparece, puedes reintentar esta misma solicitud.';
                        button.disabled = false;
                    }
                } catch (_) {
                    result.classList.remove('alert-info'); result.classList.add('alert-warning');
                    message.textContent = 'No se pudo confirmar la emisión. Consulta el historial antes de reintentar; se conservará la misma solicitud.';
                    button.disabled = false;
                } finally {
                    inFlight = false;
                }
            });
        });
        const table = document.querySelector('#temporary-access-requests-table');
        if (table && window.jQuery?.fn?.DataTable && !window.jQuery.fn.DataTable.isDataTable(table)) {
            window.jQuery(table).DataTable({
                autoWidth: false,
                pageLength: 10,
                lengthMenu: [5, 10, 25],
                order: [[3, 'desc']],
                columnDefs: [{ targets: -1, orderable: false, searchable: false }],
                language: { url: '/assets/libs/datatables.net/js/es-ES.json' },
            });
            table.tBodies[0]?.addEventListener('click', (event) => {
                if (event.target.closest('a, button, input, label, select, textarea, form')) return;
                const row = event.target.closest('tr');
                if (!row || row.parentElement !== table.tBodies[0]) return;
                row.classList.toggle('table-primary');
                row.setAttribute('aria-selected', row.classList.contains('table-primary') ? 'true' : 'false');
            });
        }
        initHistoryDataTables();
        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'visible') reloadTemporaryAccessDataTables(false);
        });
        document.querySelectorAll('#configuration-pin-modal, #personnel-pin-modal').forEach((modal) => {
            modal.addEventListener('shown.bs.modal', () => {
                if (modal.id === 'personnel-pin-modal') initTemporaryPinSelect2(modal);
                if (modal.id === 'personnel-pin-modal' && table && window.jQuery?.fn?.DataTable?.isDataTable(table)) {
                    window.jQuery(table).DataTable().columns.adjust();
                }
            });
            modal.addEventListener('hidden.bs.modal', () => {
                if (modal.id === 'personnel-pin-modal') destroyTemporaryPinSelect2(modal);
                modal.querySelectorAll('[data-one-time-pin]').forEach((pin) => { pin.textContent = ''; });
                if (modal.id === 'configuration-pin-modal') {
                    const issued = modal.querySelector('[data-configuration-pin-result]');
                    const form = modal.querySelector('#configuration-pin-form');
                    const actions = modal.querySelector('[data-configuration-pin-actions]');
                    if (issued) issued.remove();
                    if (form) { form.hidden = false; form.reset(); }
                    if (actions) actions.hidden = false;
                    modal.querySelector('.modal-body > .alert')?.remove();
                }
            });
            modal.querySelectorAll('[data-copy-pin]').forEach((button) => {
                button.addEventListener('click', async () => {
                    const pin = modal.querySelector('[data-one-time-pin]')?.textContent?.trim();
                    if (!pin || !navigator.clipboard) return;
                    try { await navigator.clipboard.writeText(pin); button.textContent = 'Copiado'; }
                    catch (_) { button.textContent = 'No se pudo copiar'; }
                });
            });
            if (modal.dataset.showFeedback === '1' && window.bootstrap?.Modal) {
                window.bootstrap.Modal.getOrCreateInstance(modal).show();
            }
            if (modal.id === 'personnel-pin-modal' && modal.classList.contains('show')) initTemporaryPinSelect2(modal);
        });
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init, { once: true });
    else init();
})();
