(() => {
    'use strict';
    const init = () => {
        if (typeof window.fetch === 'function') document.querySelectorAll('[data-temporary-pin-issue]').forEach((form) => {
            const button = form.querySelector('button[type="submit"]');
            const result = form.querySelector('[data-temporary-pin-result]');
            const pin = result.querySelector('[data-one-time-pin]');
            const message = result.querySelector('[data-direct-message]');
            const expiry = result.querySelector('[data-direct-expiry]');
            const modal = form.closest('.modal');
            let submitted = false;
            let discarded = false;
            let clearTimer;
            const clearSecret = () => {
                if (pin.textContent) message.textContent = 'PIN emitido. Por seguridad no se vuelve a mostrar. Consulta el historial.';
                pin.textContent = ''; expiry.textContent = ''; window.clearTimeout(clearTimer);
            };
            modal?.addEventListener('hide.bs.modal', () => { if (submitted) discarded = true; clearSecret(); });
            window.addEventListener('pagehide', () => { discarded = true; clearSecret(); });
            button.disabled = false;
            form.addEventListener('submit', async (event) => {
                event.preventDefault();
                if (submitted) return;
                submitted = true;
                button.disabled = true;
                const body = new FormData(form);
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
                        result.classList.add('alert-success');
                        message.textContent = 'PIN generado para ' + (payload.worker_name || 'el colaborador') + '.';
                        const expires = Date.parse(String(payload.data.pin_expires_at_utc).replace(' ', 'T') + 'Z');
                        if (!discarded && Number.isFinite(expires) && expires > Date.now()) {
                            pin.textContent = payload.data.temporary_pin;
                            expiry.textContent = 'Vence: ' + new Date(expires).toLocaleString('es-MX');
                            clearTimer = window.setTimeout(clearSecret, Math.min(900000, expires - Date.now()));
                        } else {
                            message.textContent = 'PIN emitido. Por seguridad no se vuelve a mostrar. Consulta el historial.';
                        }
                    } else {
                        result.classList.add('alert-warning');
                        message.textContent = payload.message || 'No se pudo confirmar la emisión. Consulta el historial.';
                    }
                } catch (_) {
                    result.classList.remove('alert-info'); result.classList.add('alert-warning');
                    message.textContent = 'No se pudo confirmar la emisión. Consulta el historial antes de generar otro.';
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
                if (modal.id === 'personnel-pin-modal' && table && window.jQuery?.fn?.DataTable?.isDataTable(table)) {
                    window.jQuery(table).DataTable().columns.adjust();
                }
            });
            modal.addEventListener('hidden.bs.modal', () => {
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
        });
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init, { once: true });
    else init();
})();
