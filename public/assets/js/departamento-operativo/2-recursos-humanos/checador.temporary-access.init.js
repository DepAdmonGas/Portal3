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
    const refreshTemporaryAccessHistory = async (url) => {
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
    const init = () => {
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
