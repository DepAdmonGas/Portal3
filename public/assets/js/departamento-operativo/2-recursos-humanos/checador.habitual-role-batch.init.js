(() => {
    'use strict';

    const weekdays = ['LUNES', 'MARTES', 'MIERCOLES', 'JUEVES', 'VIERNES', 'SABADO', 'DOMINGO'];
    const labels = { LUNES: 'Lunes', MARTES: 'Martes', MIERCOLES: 'Miércoles', JUEVES: 'Jueves', VIERNES: 'Viernes', SABADO: 'Sábado', DOMINGO: 'Domingo' };
    const initialized = new WeakSet();
    const parseJson = (id) => { try { return JSON.parse(document.getElementById(id)?.textContent || '[]'); } catch (_) { return []; } };
    const formatDate = (value) => {
        const text = String(value || '');
        if (!/^\d{4}-\d{2}-\d{2}$/.test(text)) return text;
        return new Intl.DateTimeFormat('es-MX', { day: 'numeric', month: 'short', timeZone: 'UTC' }).format(new Date(`${text}T12:00:00Z`));
    };
    const isDate = (value) => {
        const text = String(value || '');
        if (!/^\d{4}-\d{2}-\d{2}$/.test(text)) return false;
        const date = new Date(`${text}T00:00:00Z`);
        return !Number.isNaN(date.getTime()) && date.toISOString().slice(0, 10) === text;
    };
    const makeOption = (label, value) => {
        const option = document.createElement('option');
        option.value = String(value);
        option.textContent = String(label);
        return option;
    };
    const templateLabel = (templates, id) => String(templates.find((item) => String(item.id) === String(id))?.label || 'Horario vigente');

    const initializeModal = (modal) => {
        if (!(modal instanceof HTMLElement) || initialized.has(modal)) return;
        const form = modal.querySelector('[data-habitual-role-form]');
        const body = modal.querySelector('[data-role-batch-rows]');
        const submitButton = modal.querySelector('[data-role-batch-submit]');
        const reviewNoChangeButton = modal.querySelector('[data-role-period-review-submit]');
        const globalStartDate = modal.querySelector('[data-role-batch-start]');
        const startDateNote = modal.querySelector('[data-role-batch-start-note]');
        const errorBox = modal.querySelector('[data-role-batch-error]');
        const statusBox = modal.querySelector('[data-role-batch-status]');
        const modeInput = modal.querySelector('[data-role-mode]');
        const keyInput = modal.querySelector('[data-role-idempotency]');
        const bulkMain = modal.querySelector('[data-role-group-main]');
        const bulkApply = modal.querySelector('[data-role-group-apply]');
        const bulkRests = Array.from(modal.querySelectorAll('[data-role-group-rest]'));
        const roster = parseJson('habitual-role-batch-roster');
        const templates = parseJson('habitual-role-batch-templates');
        if (!form || !body || !submitButton || !modeInput || !keyInput || !Array.isArray(roster) || !Array.isArray(templates)) return;
        initialized.add(modal);

        let sequence = 0;
        let requestTimer = 0;
        let loading = false;
        let saving = false;
        let built = false;
        let requestedWorkerIds = new Set();
        let confirmReviewAfterSave = false;
        let reviewWasRequested = false;
        const csrf = String(form.querySelector('[name="_csrf_token"]')?.value || '');

        const feedback = (kind, message) => {
            const target = kind === 'error' ? errorBox : statusBox;
            const other = kind === 'error' ? statusBox : errorBox;
            other?.classList.add('d-none');
            if (other) other.textContent = '';
            if (target) {
                target.textContent = String(message || '');
                target.classList.toggle('d-none', !message);
            }
        };
        const clearFeedback = () => { [errorBox, statusBox].forEach((box) => { box?.classList.add('d-none'); if (box) box.textContent = ''; }); };
        const selectedRows = () => Array.from(body.querySelectorAll('tr[data-role-worker-id]'))
            .filter((row) => row.querySelector('[data-role-worker-check]')?.checked === true);
        const rowSchedule = (row) => weekdays.map((weekday) => {
            const rest = row.querySelector(`[data-role-rest="${weekday}"]`)?.checked === true;
            const variation = row.querySelector(`[data-role-weekday="${weekday}"]`)?.value || 'MAIN';
            if (rest || variation === 'REST') return 'REST';
            return variation === 'MAIN' ? String(row.querySelector('[data-role-main]')?.value || '') : variation;
        });
        const scheduleIsReady = (row) => {
            const values = rowSchedule(row);
            return values.length === 7 && values.every((value) => value !== '')
                && (values.every((value) => value === 'REST') || values.some((value) => value !== 'REST'));
        };
        const restoreOriginalValues = (row) => {
            if (!row) return;
            const start = row.querySelector('[data-role-start-date]');
            if (start) start.value = row.dataset.roleOriginalStartDate || '';
            const original = JSON.parse(row.dataset.roleOriginalState || '{}');
            const main = row.querySelector('[data-role-main]');
            if (main) main.value = String(original.main || '');
            row.querySelectorAll('[data-role-rest]').forEach((input) => { input.checked = original.rests?.includes(input.dataset.roleRest) === true; });
            row.querySelectorAll('[data-role-weekday]').forEach((select) => { select.value = String(original.variations?.[select.dataset.roleWeekday] || 'MAIN'); });
        };
        const rowHasChanges = (row) => {
            const start = row.querySelector('[data-role-start-date]')?.value || '';
            if (start !== String(row.dataset.roleOriginalStartDate || '')) return true;
            const original = JSON.parse(row.dataset.roleOriginalState || '{}');
            if (String(row.querySelector('[data-role-main]')?.value || '') !== String(original.main || '')) return true;
            return Array.from(row.querySelectorAll('[data-role-rest]')).some((input) => input.checked !== (original.rests || []).includes(input.dataset.roleRest))
                || Array.from(row.querySelectorAll('[data-role-weekday]')).some((select) => String(select.value || 'MAIN') !== String(original.variations?.[select.dataset.roleWeekday] || 'MAIN'));
        };
        const changedRows = () => Array.from(body.querySelectorAll('tr[data-role-worker-id]')).filter(rowHasChanges);
        const hasAnyChanges = () => changedRows().length > 0;
        const syncNoChange = () => {
            if (reviewNoChangeButton) {
                reviewNoChangeButton.disabled = loading || saving || hasAnyChanges();
                reviewNoChangeButton.classList.toggle('d-none', !reviewWasRequested);
            }
        };
        const updateState = () => {
            body.querySelectorAll('tr[data-role-worker-id]').forEach((row) => {
                const check = row.querySelector('[data-role-worker-check]');
                const editable = row.dataset.roleComplete === 'true' && !loading && !saving;
                if (check && row.dataset.roleComplete === 'true' && !loading && !saving) check.disabled = false;
                row.querySelectorAll('[data-role-start-date], [data-role-main], [data-role-rest], [data-role-weekday]').forEach((control) => {
                    control.disabled = !editable || (reviewWasRequested && control.matches('[data-role-start-date]'));
                });
                row.classList.toggle('rol07-row-checked', check?.checked === true);
            });
            const selected = selectedRows();
            const count = modal.querySelector('[data-role-selected-count]');
            if (count) count.textContent = String(selected.length);
            const canBulkApply = selected.length > 0 && !loading && !saving;
            if (bulkMain) bulkMain.disabled = !canBulkApply;
            bulkRests.forEach((input) => { input.disabled = !canBulkApply; });
            if (bulkApply) bulkApply.disabled = !canBulkApply || !bulkMain?.value;
            const changed = changedRows();
            submitButton.disabled = loading || saving || changed.length === 0 || changed.some((row) =>
                row.dataset.roleComplete !== 'true' || !scheduleIsReady(row) || !/^\d{4}-\d{2}-\d{2}$/.test(row.querySelector('[data-role-start-date]')?.value || '')
            ) || form.querySelector('[name="confirm_action"]')?.checked !== true;
            syncNoChange();
        };
        const makeDayEditor = (row, weekday) => {
            const col = document.createElement('div');
            col.className = 'col-6 col-sm-4 col-xl-3';
            const label = document.createElement('label');
            label.className = 'form-label small fw-semibold mb-1 text-body-secondary d-block';
            label.htmlFor = `role-review-${row.dataset.roleWorkerId}-${weekday.toLowerCase()}`;
            label.textContent = labels[weekday];
            const select = document.createElement('select');
            select.id = label.htmlFor;
            select.className = 'form-select form-select-sm';
            select.dataset.roleWeekday = weekday;
            select.setAttribute('aria-label', `${row.dataset.roleWorkerName} · ${labels[weekday]}`);
            select.append(makeOption('Usar horario principal', 'MAIN'));
            templates.forEach((template) => select.append(makeOption(template.label || 'Horario autorizado', template.id)));
            select.append(makeOption('Descanso', 'REST'));
            col.append(label, select);
            return { col, select };
        };
        const buildRows = () => {
            body.replaceChildren();
            roster.forEach((worker) => {
                const workerId = Number(worker.worker_id || 0);
                if (!Number.isSafeInteger(workerId) || workerId < 1) return;
                const row = document.createElement('tr');
                row.dataset.roleWorkerId = String(workerId);
                row.dataset.roleWorkerName = String(worker.full_name || 'Colaborador');
                row.dataset.roleWorkerSearch = `${worker.full_name || ''} ${worker.employee_number || ''}`.toLocaleLowerCase('es-MX');
                row.dataset.roleComplete = 'false';
                row.dataset.roleExpectedIds = '{}';
                row.dataset.roleOriginalState = '{}';
                row.dataset.roleOriginalStartDate = '';

                const person = document.createElement('th');
                person.scope = 'row';
                const personLine = document.createElement('label');
                personLine.className = 'd-inline-flex align-items-center gap-2 mb-0';
                const check = document.createElement('input');
                check.type = 'checkbox';
                check.className = 'form-check-input mt-0';
                check.dataset.roleWorkerCheck = '';
                check.disabled = true;
                check.setAttribute('aria-label', `Seleccionar ${worker.full_name || 'colaborador'}`);
                const name = document.createElement('span');
                name.textContent = String(worker.full_name || 'Colaborador');
                if (String(worker.employee_number || '') !== '') {
                    const number = document.createElement('span');
                    number.className = 'd-block small text-body-secondary';
                    number.textContent = `N.º ${worker.employee_number}`;
                    name.append(number);
                }
                personLine.append(check, name);
                person.append(personLine);

                const currentCell = document.createElement('td');
                const current = document.createElement('span');
                current.className = 'small text-body-secondary';
                current.dataset.roleCurrent = '';
                current.textContent = 'Pendiente de lectura';
                currentCell.append(current);

                const newCell = document.createElement('td');
                const start = document.createElement('input');
                start.type = 'hidden';
                start.min = String(modal.dataset.defaultStart || '');
                start.max = String(modal.dataset.periodEnd || '');
                start.value = String(worker.effective_start_date || modal.dataset.defaultStart || '');
                start.dataset.roleStartDate = '';
                const mainLabel = document.createElement('label');
                mainLabel.className = 'visually-hidden';
                mainLabel.htmlFor = `role-review-main-${workerId}`;
                mainLabel.textContent = `Horario principal para ${worker.full_name || 'colaborador'}`;
                const main = document.createElement('select');
                main.id = mainLabel.htmlFor;
                main.className = 'form-select form-select-sm';
                main.dataset.roleMain = '';
                main.append(makeOption('Seleccionar horario autorizado', ''));
                templates.forEach((template) => main.append(makeOption(template.label || 'Horario autorizado', template.id)));
                const details = document.createElement('details');
                details.className = 'mt-1 rol07-variation-details';
                details.addEventListener('toggle', () => {
                    row.classList.toggle('rol07-row-expanded', details.open);
                });
                const summary = document.createElement('summary');
                summary.className = 'small text-primary fw-medium pointer';
                summary.textContent = 'Variaciones por día';
                const variationGrid = document.createElement('div');
                variationGrid.className = 'row g-2 mt-1 p-2 rounded-2 bg-body-tertiary border';
                weekdays.forEach((weekday) => {
                    const editor = makeDayEditor(row, weekday);
                    variationGrid.append(editor.col);
                });
                details.append(summary, variationGrid);
                const membershipStatus = document.createElement('div');
                membershipStatus.className = 'small text-body-secondary mt-1';
                membershipStatus.dataset.roleStartStatus = '';
                membershipStatus.textContent = 'Pendiente de lectura';
                newCell.append(start, mainLabel, main, details, membershipStatus);

                const restCell = document.createElement('td');
                const restGroup = document.createElement('div');
                restGroup.className = 'd-flex flex-nowrap gap-1 rol07-rest-days';
                restGroup.setAttribute('role', 'group');
                restGroup.setAttribute('aria-label', `Días de descanso de ${worker.full_name || 'colaborador'}`);
                const shorts = { LUNES: 'L', MARTES: 'M', MIERCOLES: 'X', JUEVES: 'J', VIERNES: 'V', SABADO: 'S', DOMINGO: 'D' };
                weekdays.forEach((weekday) => {
                    const input = document.createElement('input');
                    const id = `role-review-rest-${workerId}-${weekday.toLowerCase()}`;
                    input.type = 'checkbox';
                    input.id = id;
                    input.className = 'btn-check';
                    input.dataset.roleRest = weekday;
                    input.disabled = true;
                    const label = document.createElement('label');
                    label.className = 'btn btn-outline-secondary btn-sm rol07-rest-btn';
                    label.htmlFor = id;
                    label.title = labels[weekday];
                    label.textContent = shorts[weekday];
                    restGroup.append(input, label);
                });
                restCell.append(restGroup);
                row.append(person, currentCell, newCell, restCell);
                body.append(row);
            });
            built = true;
        };
        const setMode = (nextMode) => {
            modeInput.value = nextMode === 'initial' ? 'initial' : 'update';
            submitButton.textContent = confirmReviewAfterSave ? 'Guardar cambios y confirmar revisión' : 'Guardar cambios';
            updateState();
        };
        const readback = async () => {
            const requestId = ++sequence;
            loading = true;
            clearFeedback();
            updateState();
            const payload = new FormData();
            payload.set('_csrf_token', csrf);
            ['workplace_id', 'period_year', 'period_number', 'period_start', 'period_end'].forEach((name) => payload.set(name, String(modal.dataset[name.replaceAll('_', '')] || '')));
            payload.set('workplace_id', String(modal.dataset.workplaceId || ''));
            payload.set('period_year', String(modal.dataset.periodYear || ''));
            payload.set('period_number', String(modal.dataset.periodNumber || ''));
            payload.set('period_start', String(modal.dataset.periodStart || ''));
            payload.set('period_end', String(modal.dataset.periodEnd || ''));
            const rows = Array.from(body.querySelectorAll('tr[data-role-worker-id]'));
            rows.forEach((row, index) => {
                payload.set(`workers[${index}][worker_id]`, row.dataset.roleWorkerId || '');
                payload.set(`workers[${index}][effective_start_date]`, row.querySelector('[data-role-start-date]')?.value || '');
            });
            try {
                if (!window.axios?.post) throw new Error('No está disponible la consulta de horarios.');
                const response = await window.axios.post(modal.dataset.readUrl || '', payload, { headers: { Accept: 'application/json' } });
                if (requestId !== sequence) return;
                const context = response.data?.context;
                if (response.data?.ok !== true || Number(context?.workplace_id) !== Number(modal.dataset.workplaceId)
                    || Number(context?.period_year) !== Number(modal.dataset.periodYear)
                    || Number(context?.period_number) !== Number(modal.dataset.periodNumber)
                    || context?.period_start !== modal.dataset.periodStart || context?.period_end !== modal.dataset.periodEnd
                    || !response.data?.workers || typeof response.data.workers !== 'object') {
                    throw new Error(response.data?.message || 'La lectura no corresponde a la localidad y periodo seleccionados.');
                }
                rows.forEach((row) => {
                    const workerId = row.dataset.roleWorkerId || '';
                    const worker = response.data.workers[workerId];
                    const check = row.querySelector('[data-role-worker-check]');
                    const start = row.querySelector('[data-role-start-date]');
                    const current = row.querySelector('[data-role-current]');
                    const main = row.querySelector('[data-role-main]');
                    if (!worker || Number(worker.worker_id) !== Number(workerId) || worker.effective_start_date !== start?.value
                        || !worker.target_dates || !worker.assignments) {
                        row.dataset.roleComplete = 'false';
                        row.querySelector('[data-role-start-status]').textContent = 'Adscripción por confirmar';
                        if (check) { check.checked = false; check.disabled = true; }
                        return;
                    }
                    const expected = {};
                    const actual = {};
                    const workValues = [];
                    const restValues = [];
                    let allVerified = worker.complete === true;
                    weekdays.forEach((weekday) => {
                        const item = worker.assignments[weekday];
                        const date = String(worker.target_dates[weekday] || '');
                        const variation = row.querySelector(`[data-role-weekday="${weekday}"]`);
                        const rest = row.querySelector(`[data-role-rest="${weekday}"]`);
                        const valid = item && item.verified === true && /^\d{4}-\d{2}-\d{2}$/.test(date);
                        if (!valid) allVerified = false;
                        expected[weekday] = valid ? Number(item.assignment_id || 0) : 0;
                        const value = valid && Number(item.assignment_id || 0) > 0
                            ? (item.template_id === 'REST' || item.template_id === null ? 'REST' : String(item.template_id)) : '';
                        actual[weekday] = value;
                        if (value === 'REST') restValues.push(weekday);
                        else if (value !== '') workValues.push(value);
                    });
                    const mainValue = workValues.length > 0
                        ? Array.from(new Set(workValues)).sort((left, right) => workValues.filter((value) => value === right).length - workValues.filter((value) => value === left).length)[0]
                        : '';
                    if (mainValue && !Array.from(main.options).some((item) => item.value === mainValue)) main.append(makeOption('Horario vigente (no disponible en el catálogo)', mainValue));
                    main.value = mainValue;
                    weekdays.forEach((weekday) => {
                        const variation = row.querySelector(`[data-role-weekday="${weekday}"]`);
                        const rest = row.querySelector(`[data-role-rest="${weekday}"]`);
                        const value = actual[weekday];
                        if (rest) rest.checked = value === 'REST';
                        if (variation) {
                            const variationValue = value === '' || value === 'REST' || value === mainValue ? 'MAIN' : value;
                            if (variationValue !== 'MAIN' && variationValue !== 'REST' && !Array.from(variation.options).some((item) => item.value === variationValue)) {
                                variation.append(makeOption('Horario vigente (no disponible en el catálogo)', variationValue));
                            }
                            variation.value = variationValue;
                        }
                    });
                    const shifts = Array.from(new Set(workValues));
                    const restLabels = restValues.map((weekday) => labels[weekday]);
                    const currentSummary = workValues.length === 0 && restValues.length === 0 ? 'Sin horario'
                        : (shifts.length > 1 ? 'Variable · distintos horarios por día' : (shifts.length === 1 ? templateLabel(templates, shifts[0]) : 'Descanso'));
                    if (current) current.textContent = `${currentSummary}${restLabels.length ? ` · descanso ${restLabels.join(', ').toLowerCase()}` : ''}`;
                    row.dataset.roleExpectedIds = JSON.stringify(expected);
                    row.dataset.roleComplete = allVerified ? 'true' : 'false';
                    row.dataset.roleOriginalStartDate = start?.value || '';
                    const original = {
                        main: main.value,
                        rests: Array.from(row.querySelectorAll('[data-role-rest]:checked')).map((input) => input.dataset.roleRest),
                        variations: Object.fromEntries(Array.from(row.querySelectorAll('[data-role-weekday]')).map((input) => [input.dataset.roleWeekday, input.value || 'MAIN'])),
                    };
                    row.dataset.roleOriginalState = JSON.stringify(original);
                    row.querySelector('[data-role-start-status]').textContent = allVerified ? 'Adscripción confirmada para siete días' : 'Adscripción pendiente para uno o más días';
                    if (check) {
                        check.disabled = !allVerified;
                        check.checked = allVerified && requestedWorkerIds.has(workerId);
                    }
                });
                updateState();
            } catch (error) {
                if (requestId !== sequence) return;
                rows.forEach((row) => {
                    row.dataset.roleComplete = 'false';
                    const check = row.querySelector('[data-role-worker-check]');
                    if (check) { check.checked = false; check.disabled = true; }
                    const status = row.querySelector('[data-role-start-status]');
                    if (status) status.textContent = 'No se pudo confirmar la adscripción';
                });
                feedback('error', error.response?.data?.message || error.message || 'No se pudo precargar el horario persistido. El guardado quedó bloqueado.');
            } finally {
                if (requestId === sequence) {
                    loading = false;
                    updateState();
                }
            }
        };
        const submitReview = async () => {
            const payload = new FormData();
            payload.set('_csrf_token', csrf);
            payload.set('workplace_id', String(modal.dataset.workplaceId || ''));
            payload.set('period_year', String(modal.dataset.periodYear || ''));
            payload.set('period_number', String(modal.dataset.periodNumber || ''));
            payload.set('period_start', String(modal.dataset.periodStart || ''));
            payload.set('period_end', String(modal.dataset.periodEnd || ''));
            payload.set('cadence', modal.dataset.periodType === 'week' ? 'SEMANAL' : 'QUINCENAL');
            payload.set('idempotency_key', String(modal.dataset.roleReviewKey || ''));
            payload.set('confirm_action', '1');
            const response = await window.axios.post(modal.dataset.roleReviewUrl || '', payload, { headers: { Accept: 'application/json' } });
            if (response.data?.ok !== true) throw new Error(response.data?.message || 'La revisión sigue pendiente.');
        };

        const buildRowsOnce = () => { if (!built) buildRows(); };
        const openWorkspace = (trigger) => {
            buildRowsOnce();
            clearFeedback();
            keyInput.value = window.crypto?.randomUUID?.() || `${Date.now()}-${Math.random().toString(16).slice(2)}`;
            modeInput.value = trigger?.dataset?.roleBatchMode === 'initial' ? 'initial' : 'update';
            requestedWorkerIds = new Set(String(trigger?.dataset?.roleBatchWorkerIds || '').split(',').map((id) => id.trim()).filter((id) => /^\d+$/.test(id)));
            reviewWasRequested = trigger?.dataset?.roleBatchReview === '1';
            const reviewKey = String(modal.dataset.roleReviewKey || '');
            confirmReviewAfterSave = reviewWasRequested && modal.dataset.roleReviewReady === '1' && /^[a-f0-9]{32}$/i.test(reviewKey);
            modal.dataset.confirmReview = confirmReviewAfterSave ? '1' : '0';
            const title = modal.querySelector('#habitual-role-batch-title');
            if (title) title.textContent = reviewWasRequested ? 'Revisar rol' : 'Crear rol';
            const description = modal.querySelector('[data-role-batch-description]');
            if (description) description.textContent = reviewWasRequested
                ? 'Revisa el padrón completo del periodo institucional seleccionado.'
                : 'Define el horario de inicio para el personal autorizado de la estación.';
            const periodLabel = modal.querySelector('[data-role-batch-period]');
            const periodRange = modal.querySelector('[data-role-batch-period-range]');
            const isWeekly = modal.dataset.periodType === 'week';
            if (periodLabel) periodLabel.textContent = `${isWeekly ? 'Semana' : 'Quincena'} ${modal.dataset.periodNumber || ''} de ${modal.dataset.periodYear || ''}`.trim();
            if (periodRange) periodRange.textContent = `${formatDate(modal.dataset.periodStart)} – ${formatDate(modal.dataset.periodEnd)}`;
            if (globalStartDate) {
                globalStartDate.value = String(modal.dataset.defaultStart || '');
                globalStartDate.disabled = reviewWasRequested;
                globalStartDate.min = String(modal.dataset.defaultStart || '');
                globalStartDate.max = String(modal.dataset.periodEnd || '');
            }
            if (startDateNote) startDateNote.textContent = reviewWasRequested
                ? 'La fecha de inicio del periodo la determina el servidor.'
                : 'El horario elegido se aplicará desde esta fecha.';
            body.querySelectorAll('[data-role-start-date]').forEach((input) => { input.value = String(modal.dataset.defaultStart || ''); });
            if (confirmReviewAfterSave) submitButton.textContent = 'Guardar cambios y confirmar revisión';
            else submitButton.textContent = reviewWasRequested ? 'Guardar cambios' : 'Guardar rol';
            const confirmation = form.querySelector('[name="confirm_action"]');
            if (confirmation) confirmation.checked = false;
            bulkMain && (bulkMain.value = '');
            bulkRests.forEach((input) => { input.checked = false; });
            document.querySelector('[data-schedule-calendar-content]')?.classList.add('d-none');
            modal.classList.remove('d-none');
            modal.setAttribute('aria-hidden', 'false');
            void readback();
            modal.scrollIntoView({ block: 'start' });
        };
        const closeWorkspace = () => {
            sequence++;
            clearTimeout(requestTimer);
            clearFeedback();
            body.querySelectorAll('tr[data-role-worker-id]').forEach((row) => {
                row.dataset.roleComplete = 'false';
                row.dataset.roleExpectedIds = '{}';
                row.dataset.roleOriginalState = '{}';
                row.dataset.roleOriginalStartDate = '';
                row.querySelector('[data-role-worker-check]').checked = false;
                row.querySelector('[data-role-worker-check]').disabled = true;
                row.querySelector('[data-role-start-status]').textContent = 'Pendiente de lectura';
                row.querySelector('[data-role-current]').textContent = 'Pendiente de lectura';
            });
            keyInput.value = '';
            requestedWorkerIds = new Set();
            confirmReviewAfterSave = false;
            reviewWasRequested = false;
            modal.dataset.confirmReview = '0';
            modal.classList.add('d-none');
            modal.setAttribute('aria-hidden', 'true');
            document.querySelector('[data-schedule-calendar-content]')?.classList.remove('d-none');
            updateState();
        };
        body.addEventListener('change', (event) => {
            const target = event.target;
            if (target?.matches?.('[data-role-worker-check]')) { updateState(); return; }
            if (target?.matches?.('[data-role-start-date]')) {
                const row = target.closest('tr[data-role-worker-id]');
                if (row) {
                    row.dataset.roleComplete = 'false';
                    row.querySelector('[data-role-start-status]').textContent = 'Verificando adscripción…';
                    row.querySelector('[data-role-worker-check]').disabled = true;
                    row.querySelector('[data-role-worker-check]').checked = false;
                }
                updateState();
                clearTimeout(requestTimer);
                requestTimer = window.setTimeout(() => void readback(), 180);
                return;
            }
            updateState();
        });
        globalStartDate?.addEventListener('change', () => {
            const start = String(globalStartDate.value || '');
            if (!isDate(start) || start < String(globalStartDate.min || '') || start > String(globalStartDate.max || '')) {
                globalStartDate.value = String(modal.dataset.defaultStart || '');
                feedback('error', 'La fecha de inicio debe pertenecer al periodo seleccionado y ser una fecha futura autorizada.');
                return;
            }
            requestedWorkerIds = new Set(selectedRows().map((row) => String(row.dataset.roleWorkerId || '')).filter((id) => /^\d+$/.test(id)));
            body.querySelectorAll('tr[data-role-worker-id]').forEach((row) => {
                row.querySelector('[data-role-start-date]').value = start;
                row.dataset.roleComplete = 'false';
                row.querySelector('[data-role-start-status]').textContent = 'Verificando adscripción…';
            });
            clearFeedback();
            updateState();
            void readback();
        });
        form.querySelector('[name="confirm_action"]')?.addEventListener('change', updateState);
        modal.querySelector('[data-role-worker-search]')?.addEventListener('input', (event) => {
            const term = String(event.currentTarget.value || '').trim().toLocaleLowerCase('es-MX');
            body.querySelectorAll('tr[data-role-worker-id]').forEach((row) => row.classList.toggle('d-none', term !== '' && !String(row.dataset.roleWorkerSearch || '').includes(term)));
        });
        const groupApplyHandler = () => {
            if (!bulkMain?.value) return;
            selectedRows().forEach((row) => {
                const main = row.querySelector('[data-role-main]');
                if (main && !main.disabled) main.value = bulkMain.value;
                row.querySelectorAll('[data-role-weekday]').forEach((select) => { if (!select.disabled) select.value = 'MAIN'; });
                row.querySelectorAll('[data-role-rest]').forEach((rest) => {
                    const source = bulkRests.find((input) => input.dataset.roleGroupRest === rest.dataset.roleRest);
                    if (!rest.disabled) rest.checked = source?.checked === true;
                });
            });
            updateState();
        };
        bulkApply?.addEventListener('click', groupApplyHandler);
        bulkMain?.addEventListener('change', updateState);
        bulkRests.forEach((input) => input.addEventListener('change', updateState));
        document.addEventListener('click', (event) => {
            const openAction = event.target instanceof Element ? event.target.closest('[data-role-batch-open]') : null;
            if (openAction && document.contains(openAction)) {
                event.preventDefault();
                openWorkspace(openAction);
                return;
            }
            const closeAction = event.target instanceof Element ? event.target.closest('[data-role-batch-close]') : null;
            if (closeAction && modal.contains(closeAction)) {
                event.preventDefault();
                closeWorkspace();
                return;
            }
            const action = event.target instanceof Element ? event.target.closest('[data-role-show-unassigned]') : null;
            if (!action) return;
            const filter = document.querySelector('[data-schedule-programming-filter]');
            if (filter) { filter.value = 'to_schedule'; filter.dispatchEvent(new Event('change', { bubbles: true })); }
            document.querySelector('[data-schedule-matrix-panel]')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
        });
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            if (loading || saving) return;
            if (!form.checkValidity()) { form.reportValidity(); return; }
            const selected = changedRows();
            if (selected.length === 0) { feedback('error', 'No hay cambios de horario para guardar.'); return; }
            const payload = new FormData(form);
            payload.delete('confirm_action');
            const hasExistingAssignment = selected.some((row) => Object.values(JSON.parse(row.dataset.roleExpectedIds || '{}')).some((id) => Number(id) > 0));
            payload.set('mode', hasExistingAssignment ? 'update' : (modeInput.value === 'initial' ? 'initial' : 'update'));
            payload.set('idempotency_key', keyInput.value || window.crypto?.randomUUID?.() || `${Date.now()}-${Math.random().toString(16).slice(2)}`);
            keyInput.value = String(payload.get('idempotency_key'));
            try {
                selected.forEach((row, index) => {
                    const workerId = row.dataset.roleWorkerId || '';
                    const start = row.querySelector('[data-role-start-date]')?.value || '';
                    if (row.dataset.roleComplete !== 'true' || !/^\d{4}-\d{2}-\d{2}$/.test(start)) throw new Error(`No se confirmó la adscripción de ${row.dataset.roleWorkerName}.`);
                    payload.set(`workers[${index}][worker_id]`, workerId);
                    payload.set(`workers[${index}][effective_start_date]`, start);
                    const expected = JSON.parse(row.dataset.roleExpectedIds || '{}');
                    weekdays.forEach((weekday) => {
                        const value = rowSchedule(row)[weekdays.indexOf(weekday)];
                        if (!value) throw new Error(`Selecciona un horario para ${labels[weekday]} de ${row.dataset.roleWorkerName}.`);
                        payload.set(`workers[${index}][schedule][${weekday}]`, value);
                        payload.set(`workers[${index}][expected_assignment_ids][${weekday}]`, String(Number(expected[weekday] || 0)));
                    });
                });
                payload.set('confirm_action', '1');
                saving = true;
                clearFeedback();
                updateState();
                const response = await window.axios.post(modal.dataset.saveUrl || '', payload, { headers: { Accept: 'application/json' } });
                if (response.data?.ok !== true) throw new Error(response.data?.message || 'El servidor no confirmó el rol.');
                if (confirmReviewAfterSave) {
                    try {
                        await submitReview();
                        feedback('status', 'Los cambios se guardaron y la revisión quedó confirmada.');
                        window.setTimeout(() => window.location.reload(), 900);
                        return;
                    } catch (reviewError) {
                        selected.forEach((row) => {
                            row.dataset.roleOriginalStartDate = row.querySelector('[data-role-start-date]')?.value || '';
                            row.dataset.roleOriginalState = JSON.stringify({
                                main: row.querySelector('[data-role-main]')?.value || '',
                                rests: Array.from(row.querySelectorAll('[data-role-rest]:checked')).map((input) => input.dataset.roleRest),
                                variations: Object.fromEntries(Array.from(row.querySelectorAll('[data-role-weekday]')).map((input) => [input.dataset.roleWeekday, input.value || 'MAIN'])),
                            });
                        });
                        feedback('error', `Los horarios se guardaron, pero la revisión sigue pendiente. ${reviewError.response?.data?.message || reviewError.message || 'Confirma la revisión sin volver a guardar.'}`);
                        updateState();
                        return;
                    }
                }
                if (reviewWasRequested) {
                    feedback('status', 'Los horarios quedaron confirmados. La revisión administrativa sigue pendiente porque el sistema no habilitó su confirmación.');
                    window.setTimeout(() => window.location.reload(), 1200);
                    return;
                }
                feedback('status', response.data.message || 'El rol quedó confirmado mediante lectura posterior.');
                window.setTimeout(() => window.location.reload(), 900);
            } catch (error) {
                feedback('error', error.response?.data?.message || error.message || 'No fue posible guardar el rol completo.');
            } finally {
                saving = false;
                updateState();
            }
        });
        modal.dataset.roleBatchReady = '1';
    };

    const scan = (root) => {
        if (root instanceof Element && root.matches('#habitual-role-batch-modal')) initializeModal(root);
        root.querySelectorAll?.('#habitual-role-batch-modal').forEach(initializeModal);
    };
    scan(document);
    if (document.body && 'MutationObserver' in window) {
        const observer = new MutationObserver((records) => records.forEach((record) => record.addedNodes.forEach((node) => {
            if (node instanceof Element) scan(node);
        })));
        observer.observe(document.body, { childList: true, subtree: true });
    }
})();
