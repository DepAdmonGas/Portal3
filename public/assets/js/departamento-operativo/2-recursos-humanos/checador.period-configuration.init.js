(() => {
    'use strict';

    document.addEventListener('DOMContentLoaded', () => {
        const root = document.querySelector('[data-period-config]');
        if (!root) return;
        const form = root.querySelector('[data-period-config-form]');
        const csrf = root.dataset.csrfToken || '';
        const feedback = root.querySelector('[data-period-config-feedback]');
        const formError = root.querySelector('[data-period-config-form-error]');
        const cadence = form?.elements.namedItem('periodicity');
        const effective = form?.elements.namedItem('effective_from');
        const hint = form?.querySelector('[data-period-transition-hint]');
        const randomKey = () => {
            const bytes = new Uint8Array(24);
            window.crypto.getRandomValues(bytes);
            return Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
        };
        const showError = (element, message) => {
            if (!element) return;
            element.textContent = String(message || 'No fue posible completar la operación.');
            element.classList.remove('d-none');
        };
        const hideError = (element) => element?.classList.add('d-none');
        const updateBoundaryHint = (row) => {
            if (!row || !hint || !effective) return;
            const selectedCadence = cadence?.value || '';
            const current = row.dataset.currentCadence || '';
            const date = row.dataset.nextCompatible || '';
            if (current && selectedCadence && current !== selectedCadence && date) {
                effective.value = date;
                hint.textContent = `Próxima fecha disponible de cambio: ${date}. Los periodos anteriores conservan su periodicidad.`;
            } else {
                hint.textContent = selectedCadence === 'SEMANAL'
                    ? 'La fecha debe ser jueves; los periodos semanales van de jueves a miércoles.'
                    : 'La fecha debe ser día 1 o 16; los periodos quincenales cubren del 1 al 15 y del 16 al fin de mes.';
            }
        };

        root.addEventListener('click', async (event) => {
            const row = event.target.closest('[data-period-locality-row]');
            if (!row) return;
            if (event.target.closest('[data-period-config-open]')) {
                hideError(formError);
                form.elements.namedItem('locality_id').value = row.dataset.localityId || '';
                form.elements.namedItem('expected_revision').value = row.dataset.expectedRevision || '0';
                form.elements.namedItem('idempotency_key').value = randomKey();
                root.querySelector('[data-period-config-locality]').textContent = row.dataset.localityName || '';
                const preferred = row.dataset.currentCadence || 'SEMANAL';
                cadence.value = preferred;
                effective.value = row.dataset.nextCompatible || '';
                updateBoundaryHint(row);
                window.bootstrap?.Modal.getOrCreateInstance(root.querySelector('#period-configuration-modal')).show();
            }
            if (event.target.closest('[data-period-history-open]')) {
                const body = root.querySelector('[data-period-history-content]');
                const message = root.querySelector('[data-period-history-message]');
                body.replaceChildren();
                message.classList.add('d-none');
                window.bootstrap?.Modal.getOrCreateInstance(root.querySelector('#period-history-modal')).show();
                try {
                    const response = await window.axios.post(root.dataset.historyUrl, {
                        _csrf_token: csrf,
                        locality_id: Number(row.dataset.localityId),
                    }, { headers: { 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' } });
                    const items = Array.isArray(response.data?.items) ? response.data.items : [];
                    if (items.length === 0) {
                        message.textContent = response.data?.message || 'No hay versiones registradas.';
                        message.classList.remove('d-none');
                        return;
                    }
                    const formatCadence = (value) => {
                        const code = String(value || '').toUpperCase();
                        if (code === 'SEMANAL') return 'Semanal';
                        if (code === 'QUINCENAL') return 'Quincenal';
                        return String(value || 'Sin configurar');
                    };
                    const table = document.createElement('table');
                    table.className = 'table table-sm table-striped table-bordered align-middle mb-0';
                    table.setAttribute('data-portal-table-selection', 'false');
                    table.innerHTML = '<thead><tr><th>Versión</th><th>Periodicidad</th><th>Vigente desde</th><th>Vigente hasta</th><th>Responsable</th><th>Motivo</th></tr></thead>';
                    const tbody = document.createElement('tbody');
                    items.forEach((item) => {
                        const tr = document.createElement('tr');
                        const actorName = item.responsable_nombre || item.actor_name || (item.responsable_usuario_id ? 'Usuario autorizado' : 'No disponible');
                        [
                            item.revision_no ? `v${item.revision_no}` : '—',
                            formatCadence(item.periodicidad),
                            item.vigencia_desde || '—',
                            item.vigencia_hasta_exclusiva || 'Vigente',
                            actorName,
                            item.motivo || '—',
                        ].forEach((value) => {
                            const td = document.createElement('td');
                            td.textContent = String(value ?? '');
                            tr.appendChild(td);
                        });
                        tbody.appendChild(tr);
                    });
                    table.appendChild(tbody);
                    body.replaceChildren(table);
                } catch (error) {
                    message.textContent = error?.response?.data?.message || 'No fue posible consultar el historial.';
                    message.classList.remove('d-none');
                }
            }
        });

        cadence?.addEventListener('change', () => {
            const rowId = form.elements.namedItem('locality_id').value;
            const row = root.querySelector(`[data-period-locality-row][data-locality-id="${CSS.escape(rowId)}"]`);
            updateBoundaryHint(row);
        });

        form?.addEventListener('submit', async (event) => {
            event.preventDefault();
            hideError(formError);
            hideError(feedback);
            const submit = form.querySelector('[data-period-config-submit]');
            submit.disabled = true;
            const payload = Object.fromEntries(new FormData(form).entries());
            try {
                const response = await window.axios.post(root.dataset.saveUrl, payload, {
                    headers: { 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
                });
                const saved = response.data?.configuration;
                if (!response.data?.success || !saved || Number(saved.localidad_id) !== Number(payload.locality_id)) {
                    throw new Error('La respuesta no confirmó la localidad solicitada.');
                }
                window.location.replace('/departamento-operativo/recursos-humanos/checador/configuracion-periodos');
            } catch (error) {
                showError(formError, error?.response?.data?.message || error?.message || 'No fue posible guardar la configuración.');
                form.elements.namedItem('idempotency_key').value = randomKey();
            } finally {
                submit.disabled = false;
            }
        });
    });
})();
