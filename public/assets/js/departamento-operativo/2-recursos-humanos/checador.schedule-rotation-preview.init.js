(() => {
    'use strict';

    const initialize = (root) => {
        if (!root || root.dataset.rotationPreviewInitialized === '1') return;
        root.dataset.rotationPreviewInitialized = '1';
        const form = root.querySelector('[data-schedule-rotation-form]');
        const workers = root.querySelector('#rotation-workers');
        const workerSearch = root.querySelector('[data-rotation-worker-search]');
        const mode = root.querySelector('#rotation-mode');
        const sequenceInputs = Array.from(root.querySelectorAll('[data-rotation-template]'));
        const groupOffset = root.querySelector('[data-rotation-group-offset-select]');
        const horizon = root.querySelector('[data-rotation-horizon]');
        const horizonLabel = root.querySelector('[data-rotation-horizon-label]');
        const offsetContainer = root.querySelector('[data-rotation-worker-offsets]');
        const errorBox = root.querySelector('[data-rotation-error]');
        const resultBox = root.querySelector('[data-rotation-result]');
        const previewButton = root.querySelector('[data-rotation-preview-button]');
        const confirmButton = root.querySelector('[data-rotation-confirm-button]');
        const reasonInput = root.querySelector('[name="reason"]');
        let requestNumber = 0;
        let confirmationToken = '';
        let confirmationValid = false;
        let confirmationInFlight = false;

        const csrf = () => form.querySelector('[name="_csrf_token"]')?.value
            || document.querySelector('meta[name="csrf-token"]')?.content || '';
        const selectedWorkers = () => Array.from(workers.selectedOptions).map((option) => ({
            id: Number(option.value), name: option.textContent.trim(),
        })).filter((worker) => Number.isSafeInteger(worker.id) && worker.id > 0);
        const selectedSequence = () => sequenceInputs.map((input) => Number(input.value))
            .filter((id) => Number.isSafeInteger(id) && id > 0);

        const updateMode = () => {
            const calendar = mode.value === 'CALENDAR_FORTNIGHT';
            const fixed = mode.value === 'FIXED';
            horizon.value = calendar ? 'TWO_CALENDAR_FORTNIGHTS' : 'FOUR_WEEKS';
            horizonLabel.value = calendar ? 'Quincena actual y siguiente' : '4 semanas naturales';
            sequenceInputs.forEach((input, index) => {
                const slot = input.closest('[data-rotation-slot]');
                const visible = !fixed || index === 0;
                if (slot) slot.classList.toggle('d-none', !visible);
                input.required = visible && (fixed || index < 2);
                if (!visible) input.value = '';
            });
            root.querySelector('[data-rotation-group-offset]')?.classList.toggle('d-none', fixed);
            if (fixed) groupOffset.value = '0';
            updateOffsets();
    };

    const invalidatePreview = () => {
        confirmationToken = '';
        confirmationValid = false;
        confirmButton.disabled = true;
        resultBox.classList.add('d-none');
    };

    const updateOffsets = () => {
        const priorOffsets = new Map(Array.from(offsetContainer.querySelectorAll('[data-worker-offset]'))
            .map((select) => [select.dataset.workerOffset, select.value]));
        const sequence = selectedSequence();
        const fixed = mode.value === 'FIXED';
        groupOffset.replaceChildren();
        sequence.forEach((id, index) => {
            const input = sequenceInputs.find((item) => Number(item.value) === id);
            const label = input?.selectedOptions[0]?.textContent.trim() || `Turno ${index + 1}`;
            const option = document.createElement('option');
            option.value = String(index);
            option.textContent = `Turno ${index + 1}: ${label}`;
            groupOffset.append(option);
        });
        if (!sequence.length) {
            const option = document.createElement('option');
            option.value = '0';
            option.textContent = 'Selecciona primero la secuencia';
            groupOffset.append(option);
        }
        if (Number(groupOffset.value) >= sequence.length) groupOffset.value = '0';

        offsetContainer.replaceChildren();
        const selected = selectedWorkers();
        if (selected.length < 2 || fixed || sequence.length < 2) return;
        const heading = document.createElement('p');
        heading.className = 'small fw-semibold mb-2';
        heading.textContent = 'Turno inicial por colaborador (opcional)';
        const table = document.createElement('div');
        table.className = 'table-responsive';
        const body = document.createElement('div');
        body.className = 'list-group list-group-flush';
        selected.forEach((worker) => {
            const row = document.createElement('div');
            row.className = 'list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2 px-0';
            const name = document.createElement('span');
            name.textContent = worker.name;
            const select = document.createElement('select');
            select.className = 'form-select form-select-sm w-auto';
            select.dataset.workerOffset = String(worker.id);
            const inherit = document.createElement('option');
            inherit.value = 'GROUP';
            inherit.textContent = 'Usar turno del grupo';
            select.append(inherit);
            sequence.forEach((id, index) => {
                const source = sequenceInputs.find((item) => Number(item.value) === id);
                const option = document.createElement('option');
                option.value = String(index);
                option.textContent = `Iniciar en turno ${index + 1}: ${source?.selectedOptions[0]?.textContent.trim() || ''}`;
                select.append(option);
            });
            const previousValue = priorOffsets.get(String(worker.id));
            if (previousValue && Array.from(select.options).some((option) => option.value === previousValue)) select.value = previousValue;
            row.append(name, select);
            body.append(row);
        });
        table.append(body);
        offsetContainer.append(heading, table);
    };

    const makeCell = (row, value, className = '') => {
        const cell = document.createElement('td');
        cell.textContent = value == null ? '—' : String(value);
        if (className) cell.className = className;
        row.append(cell);
        return cell;
    };

    const renderList = (container, title, items, tone) => {
        const section = document.createElement('section');
        section.className = `alert alert-${tone} py-2 mb-2`;
        const heading = document.createElement('strong');
        heading.textContent = `${title} (${items.length})`;
        section.append(heading);
        if (items.length) {
            const list = document.createElement('ul');
            list.className = 'mb-0 mt-1';
            items.slice(0, 100).forEach((item) => {
                const line = document.createElement('li');
                const worker = item.worker_name || (item.worker_id ? `Colaborador ${item.worker_id}` : 'Rotación');
                line.textContent = [worker, item.date, item.message].filter(Boolean).join(' · ');
                list.append(line);
            });
            if (items.length > 100) {
                const line = document.createElement('li');
                line.textContent = `Se omitieron ${items.length - 100} mensajes adicionales en esta vista.`;
                list.append(line);
            }
            section.append(list);
        }
        container.append(section);
    };

    const renderPreview = (preview, submitted) => {
        const returnedIds = (preview.workers || []).map((item) => Number(item.worker_id)).sort((a, b) => a - b);
        const requestedIds = submitted.worker_ids.slice().sort((a, b) => a - b);
        if (preview.start_date !== submitted.start_date || preview.mode !== submitted.mode || preview.horizon !== submitted.horizon
            || Number(preview.workplace_id) !== submitted.workplace_id || returnedIds.join(',') !== requestedIds.join(',')) {
            throw new Error('La vista previa no corresponde a la localidad, frecuencia, horizonte, colaboradores y fecha solicitados.');
        }
        resultBox.replaceChildren();
        resultBox.classList.remove('d-none');

        const summary = document.createElement('div');
        summary.className = 'alert alert-secondary py-2';
        summary.textContent = `Propuesta ${preview.start_date} a ${preview.end_date} · ${preview.cycle_count || 1} ciclos · ${preview.workers.length} colaboradores · ${preview.entries.length} fechas-persona. Las horas son programadas desde plantillas M04, no horas trabajadas.`;
        resultBox.append(summary);

        const tableWrap = document.createElement('div');
        tableWrap.className = 'table-responsive';
        const table = document.createElement('table');
        table.className = 'table table-sm table-striped table-bordered align-middle mb-3';
        const thead = document.createElement('thead');
        const header = document.createElement('tr');
        ['Fecha', 'Colaborador', 'Turno vigente', 'Propuesta', 'Horas programadas', 'Intervalo entre turnos', 'Estado'].forEach((value) => {
            const th = document.createElement('th');
            th.scope = 'col';
            th.textContent = value;
            header.append(th);
        });
        thead.append(header);
        const tbody = document.createElement('tbody');
        (preview.entries || []).forEach((entry) => {
            const row = document.createElement('tr');
            makeCell(row, entry.date);
            makeCell(row, entry.worker_name);
            makeCell(row, entry.baseline);
            makeCell(row, entry.proposed);
            makeCell(row, `${Number(entry.planned_hours || 0).toFixed(2)} h`);
            makeCell(row, entry.rest_gap_hours == null ? '—' : `${Number(entry.rest_gap_hours).toFixed(2)} h`);
            const state = makeCell(row, entry.status === 'ready' ? 'Propuesta' : 'Bloqueado');
            state.classList.add(entry.status === 'ready' ? 'text-success' : 'text-danger', 'fw-semibold');
            if (Array.isArray(entry.reasons) && entry.reasons.length) state.title = entry.reasons.join(' ');
            tbody.append(row);
        });
        table.append(thead, tbody);
        tableWrap.append(table);
        resultBox.append(tableWrap);
        if (Array.isArray(preview.post_horizon) && preview.post_horizon.length) {
            const after = document.createElement('p');
            after.className = 'small fw-semibold mb-2';
            after.textContent = `Horario vigente después de la rotación (${preview.post_horizon[0].date})`;
            resultBox.append(after);
            const afterWrap = document.createElement('div');
            afterWrap.className = 'table-responsive';
            const afterTable = document.createElement('table');
            afterTable.className = 'table table-sm table-bordered align-middle mb-3';
            const afterHead = document.createElement('thead');
            const afterHeader = document.createElement('tr');
            ['Colaborador', 'Horario o estado'].forEach((value) => {
                const th = document.createElement('th');
                th.scope = 'col';
                th.textContent = value;
                afterHeader.append(th);
            });
            afterHead.append(afterHeader);
            const afterBody = document.createElement('tbody');
            preview.post_horizon.forEach((item) => {
                const row = document.createElement('tr');
                makeCell(row, item.worker_name);
                makeCell(row, item.label);
                afterBody.append(row);
            });
            afterTable.append(afterHead, afterBody);
            afterWrap.append(afterTable);
            resultBox.append(afterWrap);
        }
        renderList(resultBox, 'Conflictos que bloquean', preview.conflicts || [], 'danger');
        renderList(resultBox, 'Advertencias para revisión', preview.warnings || [], 'warning');

        const note = document.createElement('div');
        note.className = 'alert alert-info mb-0';
        note.textContent = preview.confirmation_block || 'La propuesta no guarda cambios.';
        resultBox.append(note);
        confirmationToken = typeof preview.confirmation_token === 'string' ? preview.confirmation_token : '';
        confirmationValid = preview.can_confirm === true && /^[a-f0-9]{48}$/.test(confirmationToken);
        confirmButton.disabled = !confirmationValid || confirmationInFlight;
    };

    mode.addEventListener('change', updateMode);
    workers.addEventListener('change', () => { updateOffsets(); invalidatePreview(); });
    workerSearch?.addEventListener('input', () => {
        const needle = workerSearch.value.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLocaleLowerCase('es-MX').trim();
        Array.from(workers.options).forEach((option) => {
            const haystack = option.textContent.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLocaleLowerCase('es-MX');
            option.hidden = !option.selected && needle !== '' && !haystack.includes(needle);
        });
    });
    sequenceInputs.forEach((input) => input.addEventListener('change', () => { updateOffsets(); invalidatePreview(); }));
    [mode, form.querySelector('[name="start_date"]'), groupOffset, reasonInput].forEach((input) => {
        input?.addEventListener('input', invalidatePreview);
        input?.addEventListener('change', invalidatePreview);
    });
    offsetContainer.addEventListener('change', invalidatePreview);
    updateMode();
    root.addEventListener('show.bs.modal', (event) => {
        const workerId = String(event.relatedTarget?.dataset?.scheduleRotationWorkerId || '');
        if (workerId !== '' && Array.from(workers.options).some((option) => option.value === workerId)) {
            Array.from(workers.options).forEach((option) => { option.selected = option.value === workerId; });
        }
        updateOffsets();
        invalidatePreview();
        errorBox.textContent = '';
        errorBox.classList.add('d-none');
        resultBox.replaceChildren();
        resultBox.classList.add('d-none');
    });

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        errorBox.classList.add('d-none');
        errorBox.textContent = '';
        resultBox.classList.add('d-none');
        const workerRows = selectedWorkers();
        const sequence = selectedSequence();
        const startDate = form.querySelector('[name="start_date"]').value;
        const reason = reasonInput?.value.trim() || '';
        const token = csrf();
        invalidatePreview();
        if (!token || !workerRows.length || workerRows.length > 25 || !sequence.length || !startDate || !reason || reason.length > 255) {
            errorBox.textContent = 'Selecciona una fecha, una secuencia, entre 1 y 25 colaboradores y escribe el motivo.';
            errorBox.classList.remove('d-none');
            return;
        }
        const offsets = {};
        offsetContainer.querySelectorAll('[data-worker-offset]').forEach((select) => {
            if (select.value !== 'GROUP') offsets[select.dataset.workerOffset] = Number(select.value);
        });
        const submitted = {
            workplace_id: Number(form.querySelector('[name="workplace_id"]').value),
            start_date: startDate,
            mode: mode.value,
            horizon: horizon.value,
            worker_ids: workerRows.map((worker) => worker.id),
            sequence,
            group_offset: Number(groupOffset.value || 0),
            worker_offsets: offsets,
            reason,
        };
        const id = ++requestNumber;
        previewButton.disabled = true;
        const oldText = previewButton.textContent;
        previewButton.textContent = 'Consultando M03 y M04…';
        try {
            const response = await window.axios.post(form.action, { _csrf_token: token, ...submitted }, {
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token, 'X-Requested-With': 'XMLHttpRequest' },
            });
            if (id !== requestNumber) return;
            if (response?.data?.ok !== true || !response.data.preview) {
                throw new Error(response?.data?.message || 'No fue posible generar la vista previa.');
            }
            response.data.preview.workplace_id = Number(response.data.workplace_id);
            renderPreview(response.data.preview, submitted);
        } catch (error) {
            if (id !== requestNumber) return;
            errorBox.textContent = error?.response?.data?.message || error?.message || 'No fue posible generar la vista previa.';
            errorBox.classList.remove('d-none');
        } finally {
            if (id === requestNumber) {
                previewButton.disabled = false;
                previewButton.textContent = oldText;
            }
        }
    });

    confirmButton.addEventListener('click', async () => {
        if (!confirmationValid || confirmationInFlight || !confirmationToken) return;
        const token = csrf();
        if (!token) {
            errorBox.textContent = 'Actualiza la página para renovar la protección de la sesión.';
            errorBox.classList.remove('d-none');
            return;
        }
        confirmationInFlight = true;
        confirmButton.disabled = true;
        confirmButton.textContent = 'Guardando lote…';
        errorBox.classList.add('d-none');
        errorBox.textContent = '';
        try {
            const response = await window.axios.post(form.dataset.confirmAction, {
                _csrf_token: token,
                confirmation_token: confirmationToken,
            }, {
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token, 'X-Requested-With': 'XMLHttpRequest' },
            });
            if (response?.data?.ok !== true) throw new Error(response?.data?.message || 'No se confirmó la programación.');
            const success = document.createElement('div');
            success.className = 'alert alert-success mb-0';
            success.setAttribute('role', 'status');
            const count = Number(response.data?.data?.assignment_count || 0);
            success.textContent = `Programación guardada correctamente: ${count} asignaciones verificadas. Actualizando el periodo…`;
            resultBox.replaceChildren(success);
            resultBox.classList.remove('d-none');
            confirmationValid = false;
            window.setTimeout(() => window.location.reload(), 900);
        } catch (error) {
            const body = error?.response?.data || {};
            errorBox.textContent = body.message || error?.message || 'No se pudo confirmar la programación.';
            errorBox.classList.remove('d-none');
            if ([403, 409, 419, 422].includes(Number(error?.response?.status))) {
                confirmationToken = '';
                confirmationValid = false;
            }
        } finally {
            confirmationInFlight = false;
            confirmButton.disabled = !confirmationValid;
            confirmButton.textContent = 'Confirmar programación';
        }
    });
    };

    window.ChecadorScheduleRotationPreview = { initialize };
    const boot = () => initialize(document.getElementById('schedule-rotation-preview-modal'));
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot, { once: true });
    else boot();
    const observer = new MutationObserver(boot);
    const observeBody = () => {
        if (document.body) observer.observe(document.body, { childList: true, subtree: true });
    };
    if (document.body) observeBody();
    else document.addEventListener('DOMContentLoaded', observeBody, { once: true });
})();
