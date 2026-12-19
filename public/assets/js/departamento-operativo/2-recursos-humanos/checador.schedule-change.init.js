(() => {
    'use strict';

    const weekdays = ['LUNES', 'MARTES', 'MIERCOLES', 'JUEVES', 'VIERNES', 'SABADO', 'DOMINGO'];
    const weekdayShort = { LUNES: 'lun', MARTES: 'mar', MIERCOLES: 'mie', JUEVES: 'jue', VIERNES: 'vie', SABADO: 'sab', DOMINGO: 'dom' };
    const initialized = new WeakSet();

    const isDate = (value) => {
        const text = String(value || '');
        if (!/^\d{4}-\d{2}-\d{2}$/.test(text)) return false;
        const date = new Date(`${text}T00:00:00Z`);
        return !Number.isNaN(date.getTime()) && date.toISOString().slice(0, 10) === text;
    };
    const daysInclusive = (from, to) => Math.floor((Date.parse(`${to}T00:00:00Z`) - Date.parse(`${from}T00:00:00Z`)) / 86400000) + 1;
    const newKey = () => window.crypto?.randomUUID?.() || `${Date.now()}-${Math.random().toString(16).slice(2)}`;
    const optionExists = (select, value) => Array.from(select.options).some((option) => option.value === String(value));

    const initialize = (modal) => {
        if (!(modal instanceof HTMLElement) || initialized.has(modal)) return;
        const form = modal.querySelector('[data-schedule-change-form]');
        if (!form) return;
        const nameNode = modal.querySelector('[data-change-worker-name]');
        const currentNode = modal.querySelector('[data-change-current]');
        const habitualNode = modal.querySelector('[data-change-habitual]');
        const futureNode = modal.querySelector('[data-change-future]');
        const nightNode = modal.querySelector('[data-change-night]');
        const currentWrap = modal.querySelector('[data-change-current-wrap]');
        const groupSummary = modal.querySelector('[data-change-group-summary]');
        const workerIdInput = form.querySelector('[data-change-worker-id]');
        const mainTemplate = form.querySelector('[data-change-main-template]');
        const effectiveStart = form.querySelector('[data-change-effective-start]');
        const temporaryTemplate = form.querySelector('#schedule-change-temporary-template');
        const rangeStart = form.querySelector('[data-change-range-start]');
        const rangeEnd = form.querySelector('[data-change-range-end]');
        const preserveRests = form.querySelector('[data-change-preserve-rests]');
        const temporaryRestInputs = Array.from(form.querySelectorAll('[data-change-temp-rest]'));
        const temporaryRestWrap = form.querySelector('[data-change-temp-rest-wrap]');
        const keyInput = form.querySelector('[data-change-key]');
        const confirm = form.querySelector('[data-change-confirm]');
        const saveButton = form.querySelector('[data-change-submit]');
        const errorBox = form.querySelector('[data-change-error]');
        const statusBox = form.querySelector('[data-change-status]');
        const templateChoice = modal.querySelector('[data-change-temporary-choice]');
        const csrf = String(form.querySelector('[name="_csrf_token"]')?.value || '');
        if (!nameNode || !workerIdInput || !mainTemplate || !effectiveStart || !temporaryTemplate || !rangeStart || !rangeEnd
            || !preserveRests || !keyInput || !confirm || !saveButton || !errorBox || !statusBox) return;

        initialized.add(modal);
        let currentMode = 'habitual';
        let intent = 'update';
        let workers = [];
        let expectedAssignments = {};
        let readbackReady = false;
        let loading = false;
        let saving = false;
        let sequence = 0;

        const feedback = (kind, message) => {
            const box = kind === 'error' ? errorBox : statusBox;
            const other = kind === 'error' ? statusBox : errorBox;
            other.textContent = '';
            other.classList.add('d-none');
            box.textContent = String(message || '');
            box.classList.toggle('d-none', !message);
        };
        const clearFeedback = () => { feedback('error', ''); feedback('status', ''); };
        const setMode = (mode) => {
            currentMode = mode === 'temporary' && workers.length === 1 && intent !== 'initial' ? 'temporary' : 'habitual';
            form.querySelectorAll('[data-change-mode]').forEach((radio) => { radio.checked = radio.value === currentMode; });
            form.querySelectorAll('[data-change-panel]').forEach((panel) => {
                const active = panel.dataset.changePanel === currentMode;
                panel.classList.toggle('d-none', !active);
                panel.querySelectorAll('input,select,textarea').forEach((control) => { control.disabled = !active; });
            });
            if (temporaryRestWrap) temporaryRestWrap.classList.toggle('d-none', currentMode !== 'temporary' || temporaryTemplate.value === 'REST');
            temporaryRestInputs.forEach((input) => { input.disabled = currentMode !== 'temporary' || temporaryTemplate.value === 'REST' || loading || saving; });
            if (templateChoice) templateChoice.classList.toggle('d-none', workers.length !== 1 || intent === 'initial');
            if (saveButton) saveButton.textContent = currentMode === 'temporary' ? 'Guardar cambio temporal'
                : (intent === 'initial' ? 'Guardar horario' : 'Guardar cambio habitual');
            updateSubmitState();
        };
        const selectedRestDays = () => new Set(Array.from(form.querySelectorAll('[data-change-rest-day]:checked')).map((node) => node.dataset.changeRestDay));
        const scheduleValueForDay = (weekday) => {
            const rest = selectedRestDays();
            const variation = form.querySelector(`[data-change-weekday="${weekday}"]`)?.value || 'MAIN';
            if (variation === 'REST' || rest.has(weekday)) return 'REST';
            return variation === 'MAIN' ? String(mainTemplate.value || '') : variation;
        };
        const updateSubmitState = () => {
            if (!saveButton) return;
            let valid = !loading && !saving && workers.length > 0 && confirm.checked;
            if (currentMode === 'habitual') {
                valid = valid && readbackReady && isDate(effectiveStart.value)
                    && effectiveStart.value >= String(modal.dataset.periodStart || '')
                    && effectiveStart.value <= String(modal.dataset.periodEnd || '')
                    && mainTemplate.value !== ''
                    && workers.every((worker) => worker.complete === true)
                    && weekdays.every((weekday) => scheduleValueForDay(weekday) !== '');
            } else {
                const count = isDate(rangeStart.value) && isDate(rangeEnd.value) && rangeEnd.value >= rangeStart.value
                    ? daysInclusive(rangeStart.value, rangeEnd.value) : 0;
                valid = valid && workers.length === 1 && temporaryTemplate.value !== ''
                    && isDate(rangeStart.value) && isDate(rangeEnd.value) && rangeEnd.value >= rangeStart.value
                    && count >= 1 && count <= 31;
            }
            saveButton.disabled = !valid;
        };
        const restHintNode = form.querySelector('[data-change-rest-hint]');
        const syncRestHint = (hasPreloadedRests) => {
            if (!restHintNode) return;
            restHintNode.textContent = hasPreloadedRests
                ? 'Descansos vigentes precargados; puedes ajustarlos si lo requieres.'
                : 'Elige los días de descanso; ninguno está preseleccionado.';
        };
        const resetHabitualFields = () => {
            expectedAssignments = {};
            readbackReady = false;
            mainTemplate.value = '';
            form.querySelectorAll('[data-change-rest-day]').forEach((input) => { input.checked = false; });
            form.querySelectorAll('[data-change-weekday]').forEach((select) => { select.value = 'MAIN'; });
            syncRestHint(false);
        };
        const modalContext = () => ({
            workplace_id: String(modal.dataset.workplaceId || ''),
            period_year: String(modal.dataset.periodYear || ''),
            period_number: String(modal.dataset.periodNumber || ''),
            period_start: String(modal.dataset.periodStart || ''),
            period_end: String(modal.dataset.periodEnd || ''),
        });
        const buildReadbackPayload = () => {
            const payload = new FormData();
            payload.set('_csrf_token', csrf);
            Object.entries(modalContext()).forEach(([key, value]) => payload.set(key, value));
            workers.forEach((worker, index) => {
                payload.set(`workers[${index}][worker_id]`, String(worker.id));
                payload.set(`workers[${index}][effective_start_date]`, effectiveStart.value);
            });
            return payload;
        };
        const populateIndividual = (worker) => {
            if (!worker || worker.complete !== true || !worker.assignments) return;
            expectedAssignments = worker.assignments;
            const values = weekdays.map((weekday) => {
                const assignment = worker.assignments[weekday];
                if (!assignment || assignment.verified !== true) return '';
                return Number(assignment.assignment_id || 0) > 0
                    ? (assignment.template_id === 'REST' || assignment.template_id === null ? 'REST' : String(assignment.template_id)) : '';
            });
            const workingValues = values.filter((value) => value !== '' && value !== 'REST');
            const counts = new Map();
            workingValues.forEach((value) => counts.set(value, (counts.get(value) || 0) + 1));
            const main = Array.from(counts.entries()).sort((left, right) => right[1] - left[1])[0]?.[0] || '';
            if (main !== '' && !optionExists(mainTemplate, main)) {
                const extra = document.createElement('option');
                extra.value = main;
                extra.textContent = 'Horario vigente (no disponible para nuevos cambios)';
                mainTemplate.append(extra);
            }
            mainTemplate.value = main;
            weekdays.forEach((weekday, index) => {
                const value = values[index];
                const rest = form.querySelector(`[data-change-rest-day="${weekday}"]`);
                const variation = form.querySelector(`[data-change-weekday="${weekday}"]`);
                if (rest) rest.checked = value === 'REST';
                if (variation) {
                    if (value !== '' && value !== 'REST' && value !== main && !optionExists(variation, value)) {
                        const extra = document.createElement('option');
                        extra.value = value;
                        extra.textContent = 'Horario vigente (no disponible para nuevos cambios)';
                        variation.append(extra);
                    }
                    variation.value = value === '' || value === 'REST' || value === main ? 'MAIN' : value;
                }
            });
            syncRestHint(values.includes('REST'));
        };
        const readPersisted = async () => {
            const currentSequence = ++sequence;
            loading = true;
            resetHabitualFields();
            clearFeedback();
            updateSubmitState();
            if (!isDate(effectiveStart.value) || effectiveStart.value < String(modal.dataset.periodStart || '')
                || effectiveStart.value > String(modal.dataset.periodEnd || '')) {
                loading = false;
                feedback('error', 'La fecha de inicio debe estar dentro del periodo seleccionado. Elige el periodo vigente o uno futuro.');
                updateSubmitState();
                return;
            }
            try {
                if (!window.axios?.post) throw new Error('No está disponible el servicio de consulta de horarios.');
                const response = await window.axios.post(modal.dataset.readUrl || '', buildReadbackPayload(), { headers: { Accept: 'application/json' } });
                if (currentSequence !== sequence) return;
                const context = response.data?.context;
                if (response.data?.ok !== true || Number(context?.workplace_id) !== Number(modal.dataset.workplaceId)
                    || Number(context?.period_year) !== Number(modal.dataset.periodYear)
                    || Number(context?.period_number) !== Number(modal.dataset.periodNumber)
                    || context?.period_start !== modal.dataset.periodStart || context?.period_end !== modal.dataset.periodEnd) {
                    throw new Error(response.data?.message || 'La lectura no corresponde a la estación y periodo seleccionados.');
                }
                const returnedWorkers = response.data?.workers || {};
                workers = workers.map((item) => {
                    const read = returnedWorkers[String(item.id)];
                    if (!read || Number(read.worker_id) !== item.id || read.effective_start_date !== effectiveStart.value
                        || !read.assignments || !read.target_dates) return { ...item, complete: false };
                    return { ...item, complete: read.complete === true, read };
                });
                readbackReady = workers.length > 0 && workers.every((item) => item.complete === true);
                if (workers.length === 1 && workers[0].read) populateIndividual(workers[0].read);
                if (!readbackReady) feedback('error', 'No se pudo confirmar la adscripción para todos los días. El guardado permanece bloqueado.');
            } catch (error) {
                if (currentSequence !== sequence) return;
                workers = workers.map((worker) => ({ ...worker, complete: false }));
                readbackReady = false;
                feedback('error', error.response?.data?.message || error.message || 'No se pudo leer el horario persistido.');
            } finally {
                if (currentSequence === sequence) {
                    loading = false;
                    updateSubmitState();
                }
            }
        };
        const payloadContext = (payload) => Object.entries(modalContext()).forEach(([key, value]) => payload.set(key, value));
        const buildHabitualPayload = () => {
            const payload = new FormData();
            payload.set('_csrf_token', csrf);
            payloadContext(payload);
            const allInitial = intent === 'initial' && workers.every((worker) => weekdays.every((weekday) =>
                Number(expectedAssignments[String(worker.id)]?.[weekday]?.assignment_id || 0) === 0));
            payload.set('mode', allInitial ? 'initial' : 'update');
            payload.set('idempotency_key', keyInput.value || newKey());
            payload.set('confirm_action', '1');
            workers.forEach((worker, index) => {
                payload.set(`workers[${index}][worker_id]`, String(worker.id));
                payload.set(`workers[${index}][effective_start_date]`, effectiveStart.value);
                weekdays.forEach((weekday) => {
                    const item = worker.read?.assignments?.[weekday];
                    payload.set(`workers[${index}][schedule][${weekday}]`, scheduleValueForDay(weekday));
                    payload.set(`workers[${index}][expected_assignment_ids][${weekday}]`, String(Number(item?.assignment_id || 0)));
                });
            });
            keyInput.value = String(payload.get('idempotency_key'));
            return payload;
        };
        const buildTemporaryPayload = () => {
            const payload = new FormData();
            payload.set('_csrf_token', csrf);
            payload.set('workplace_id', String(modal.dataset.workplaceId || ''));
            payload.set('worker_id', String(workers[0]?.id || ''));
            payload.set('start_date', rangeStart.value);
            payload.set('end_date', rangeEnd.value);
            payload.set('template_id', temporaryTemplate.value);
            payload.set('preserve_habitual_rests', preserveRests.checked ? '1' : '0');
            temporaryRestInputs.filter((input) => input.checked).forEach((input) => payload.append('temporary_rest_weekdays[]', input.dataset.changeTempRest));
            payload.set('idempotency_key', keyInput.value || newKey());
            payload.set('confirm_action', '1');
            keyInput.value = String(payload.get('idempotency_key'));
            return payload;
        };
        const rowForWorker = (id) => document.querySelector(`[data-roster-select][value="${Number(id)}"]`)?.closest('tr[data-worker-name]') || null;
        const showFrom = (trigger) => {
            const workerId = Number(trigger?.dataset.scheduleWorkerId || 0);
            const groupIds = String(trigger?.dataset.scheduleWorkerIds || '').split(',').map((value) => Number(value)).filter((id) => Number.isSafeInteger(id) && id > 0);
            const ids = groupIds.length > 0 ? groupIds : (workerId > 0 ? [workerId] : []);
            if (ids.length === 0) return;
            const group = groupIds.length > 0;
            const selectedRows = ids.map((id) => ({ id, row: rowForWorker(id) })).filter((item) => item.row);
            workers = selectedRows.map(({ id, row }) => ({
                id,
                name: row.querySelector('th[scope="row"]')?.textContent.trim() || 'Colaborador',
                complete: false,
                read: null,
            }));
            intent = group ? (selectedRows.some(({ row }) => row.dataset.programmingStatus !== 'unassigned') ? 'update' : 'initial')
                : (trigger.dataset.scheduleChangeIntent === 'initial' ? 'initial' : 'update');
            workerIdInput.value = group ? '' : String(workerId);
            nameNode.textContent = group ? `${workers.length} colaboradores seleccionados` : String(trigger.dataset.scheduleWorkerName || workers[0]?.name || 'Colaborador');
            if (currentNode) currentNode.textContent = group ? 'Se aplicará el horario elegido a cada persona seleccionada.' : String(trigger.dataset.scheduleCurrent || 'Consulta del horario vigente pendiente.');
            if (habitualNode) habitualNode.textContent = group ? 'Se revisa por colaborador.' : String(trigger.dataset.scheduleViewHabitual || (intent === 'initial' ? 'Sin horario' : 'No verificable'));
            nightNode?.classList.toggle('d-none', trigger.dataset.scheduleViewNight !== '1');
            currentWrap?.classList.toggle('d-none', group);
            if (groupSummary) {
                groupSummary.textContent = group ? `Se actualizarán ${workers.length} colaboradores en una operación.` : '';
                groupSummary.classList.toggle('d-none', !group);
            }
            const selectedDate = isDate(trigger?.dataset.scheduleSelectedDate)
                ? String(trigger.dataset.scheduleSelectedDate) : String(modal.dataset.defaultStart || '');
            futureNode?.classList.toggle('d-none', !isDate(selectedDate)
                || !isDate(modal.dataset.todayLocal) || selectedDate <= modal.dataset.todayLocal);
            const period = {
                year: String(trigger?.dataset.schedulePeriodYear || modal.dataset.periodYear || ''),
                number: String(trigger?.dataset.schedulePeriodNumber || modal.dataset.periodNumber || ''),
                type: String(trigger?.dataset.schedulePeriodType || modal.dataset.periodType || ''),
                start: String(trigger?.dataset.schedulePeriodStart || modal.dataset.periodStart || ''),
                end: String(trigger?.dataset.schedulePeriodEnd || modal.dataset.periodEnd || ''),
            };
            Object.assign(modal.dataset, { periodYear: period.year, periodNumber: period.number, periodType: period.type,
                periodStart: period.start, periodEnd: period.end, defaultStart: selectedDate });
            form.querySelector('[name="period_year"]').value = period.year;
            form.querySelector('[name="period_number"]').value = period.number;
            form.querySelector('[name="period_start"]').value = period.start;
            form.querySelector('[name="period_end"]').value = period.end;
            effectiveStart.min = selectedDate;
            effectiveStart.max = period.end;
            effectiveStart.value = selectedDate;
            rangeStart.min = selectedDate;
            rangeEnd.min = selectedDate;
            rangeStart.value = selectedDate;
            rangeEnd.value = selectedDate;
            temporaryTemplate.value = '';
            preserveRests.checked = true;
            temporaryRestInputs.forEach((input) => { input.checked = false; });
            const selectedDateText = modal.querySelector('[data-change-selected-date]');
            if (selectedDateText) selectedDateText.textContent = isDate(selectedDate)
                ? new Intl.DateTimeFormat('es-MX', { day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC' }).format(new Date(`${selectedDate}T12:00:00Z`))
                : '';
            confirm.checked = false;
            keyInput.value = newKey();
            const firstPanel = modal.querySelector('[data-change-panel="habitual"] details[data-change-variations]');
            if (firstPanel) firstPanel.open = false;
            const tempRadio = form.querySelector('#change-mode-temporary');
            if (tempRadio) tempRadio.disabled = group || intent === 'initial';
            setMode('habitual');
            if (intent === 'initial') {
                resetHabitualFields();
                workers = workers.map((worker) => ({ ...worker, complete: false, read: null }));
                if (currentNode) currentNode.textContent = 'No hay horario habitual registrado.';
            }
            void readPersisted();
        };

        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            if (loading || saving) return;
            if (!form.checkValidity()) { form.reportValidity(); return; }
            if (currentMode === 'habitual' && (!readbackReady || workers.some((worker) => worker.complete !== true))) {
                feedback('error', 'La lectura de la adscripción y del horario no está confirmada. No se guardó el cambio.');
                return;
            }
            if (currentMode === 'temporary' && workers.length !== 1) {
                feedback('error', 'Los cambios temporales por rango se registran para una persona a la vez.');
                return;
            }
            saving = true;
            clearFeedback();
            updateSubmitState();
            try {
                if (!window.axios?.post) throw new Error('No está disponible el servicio de guardado.');
                const payload = currentMode === 'habitual' ? buildHabitualPayload() : buildTemporaryPayload();
                const endpoint = currentMode === 'habitual' ? modal.dataset.saveUrl : modal.dataset.rangeUrl;
                const response = await window.axios.post(endpoint || '', payload, { headers: { Accept: 'application/json' } });
                if (response.data?.ok !== true) throw new Error(response.data?.message || 'El servidor no confirmó el cambio.');
                feedback('status', response.data.message || 'Cambio confirmado mediante lectura posterior.');
                if (response.data.changed !== false) window.setTimeout(() => window.location.reload(), 900);
            } catch (error) {
                feedback('error', error.response?.data?.message || error.message || 'No se pudo guardar el cambio. La captura se conserva para corregirlo.');
            } finally {
                saving = false;
                updateSubmitState();
            }
        });
        modal.addEventListener('show.bs.modal', (event) => showFrom(event.relatedTarget));
        modal.addEventListener('hidden.bs.modal', () => {
            sequence++;
            loading = false;
            saving = false;
            workers = [];
            workerIdInput.value = '';
            nameNode.textContent = '';
            if (currentNode) currentNode.textContent = '';
            if (habitualNode) habitualNode.textContent = '';
            futureNode?.classList.add('d-none');
            nightNode?.classList.add('d-none');
            confirm.checked = false;
            keyInput.value = '';
            resetHabitualFields();
            clearFeedback();
            updateSubmitState();
        });
        form.querySelectorAll('[data-change-mode]').forEach((radio) => radio.addEventListener('change', () => {
            if (radio.checked) setMode(radio.value);
        }));
        form.addEventListener('change', (event) => {
            const target = event.target;
            if (target === effectiveStart) { keyInput.value = newKey(); void readPersisted(); return; }
            if (target === rangeStart) rangeEnd.min = rangeStart.value || String(modal.dataset.defaultStart || '');
            if (target === rangeStart || target === rangeEnd || target === mainTemplate || target === temporaryTemplate || target.matches?.('[data-change-rest-day], [data-change-weekday], [data-change-temp-rest], [data-change-preserve-rests], [name="confirm_action"], #schedule-change-temporary-template')) {
                if (saving) keyInput.value = newKey();
                if (target === rangeEnd && isDate(rangeStart.value) && isDate(rangeEnd.value) && rangeEnd.value >= rangeStart.value
                    && daysInclusive(rangeStart.value, rangeEnd.value) > 31) feedback('error', 'El rango máximo es de 31 días.');
                else if (target === rangeStart || target === rangeEnd) feedback('error', '');
                if (target === temporaryTemplate) {
                    if (temporaryTemplate.value === 'REST') temporaryRestInputs.forEach((input) => { input.checked = false; });
                    setMode(currentMode);
                }
                updateSubmitState();
            }
        });
        const confirmChange = () => updateSubmitState();
        confirm.addEventListener('change', confirmChange);
        modal.dataset.scheduleChangeReady = '1';
    };

    const scan = (root) => {
        if (root instanceof Element && root.matches('#schedule-change-modal')) initialize(root);
        root.querySelectorAll?.('#schedule-change-modal').forEach(initialize);
    };
    scan(document);
    if (document.body && 'MutationObserver' in window) {
        const observer = new MutationObserver((records) => records.forEach((record) => record.addedNodes.forEach((node) => {
            if (node instanceof Element) scan(node);
        })));
        observer.observe(document.body, { childList: true, subtree: true });
    }
    document.addEventListener('click', (event) => {
        const trigger = event.target instanceof Element ? event.target.closest('[data-schedule-change-open], [data-schedule-group-open]') : null;
        if (!trigger) return;
        const modal = document.getElementById('schedule-change-modal');
        if (!modal || !window.bootstrap?.Modal) return;
        event.preventDefault();
        initialize(modal);
        window.bootstrap.Modal.getOrCreateInstance(modal).show(trigger);
    });
})();
