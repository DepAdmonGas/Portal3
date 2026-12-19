(() => {
    'use strict';

    const route = '/departamento-operativo/recursos-humanos/checador/programacion-semanal';
    const stateKey = 'portal3.checador.schedule-week.state.v1';
    let latestRequest = 0;
    let activeController = null;

    const positive = (value) => {
        const number = Number(value);
        return Number.isSafeInteger(number) && number > 0 ? number : 0;
    };

    const readStoredState = () => {
        try {
            const parsed = JSON.parse(window.sessionStorage.getItem(stateKey) || 'null');
            if (!parsed || typeof parsed !== 'object') return null;
            return {
                workplaceId: positive(parsed.workplaceId),
                periodYear: positive(parsed.periodYear),
                periodNumber: positive(parsed.periodNumber),
                dateBlock: Math.min(2, positive(parsed.dateBlock) || 1),
                calendarView: parsed.calendarView === 'month' ? 'month' : 'period',
                calendarYear: positive(parsed.calendarYear), calendarMonth: positive(parsed.calendarMonth),
                calendarPage: Math.min(7, positive(parsed.calendarPage) || 1),
                calendarPageSize: parsed.calendarPageSize === 5 ? 5 : 7,
                programmingFilter: ['all', 'to_schedule', 'incomplete', 'unverified'].includes(parsed.programmingFilter) ? parsed.programmingFilter : 'all',
                tab: typeof parsed.tab === 'string' ? parsed.tab : '#habitual-schedule-panel',
                search: typeof parsed.search === 'string' ? parsed.search.slice(0, 120) : '',
            };
        } catch (_) {
            return null;
        }
    };

    const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.content || '';

    const stateFromRoot = (root) => ({
        workplaceId: positive(root?.dataset.workplaceId),
        periodYear: positive(root?.dataset.periodYear),
        periodNumber: positive(root?.dataset.periodNumber),
        dateBlock: Math.min(2, positive(root?.dataset.dateBlock) || 1),
        calendarView: root?.dataset.calendarView === 'month' ? 'month' : 'period',
        calendarYear: positive(root?.dataset.calendarYear), calendarMonth: positive(root?.dataset.calendarMonth),
        calendarPage: Math.min(7, positive(root?.dataset.calendarPage) || 1),
        calendarPageSize: Number(root?.dataset.calendarPageSize) === 5 ? 5 : 7,
        programmingFilter: 'all',
        tab: '#habitual-schedule-panel',
        search: '',
    });

    const storeState = (state) => {
        const safe = {
            workplaceId: positive(state.workplaceId),
            periodYear: positive(state.periodYear),
            periodNumber: positive(state.periodNumber),
            dateBlock: Math.min(2, positive(state.dateBlock) || 1),
            calendarView: state.calendarView === 'month' ? 'month' : 'period',
            calendarYear: positive(state.calendarYear), calendarMonth: positive(state.calendarMonth),
            calendarPage: Math.min(7, positive(state.calendarPage) || 1),
            calendarPageSize: Number(state.calendarPageSize) === 5 ? 5 : 7,
            programmingFilter: ['all', 'to_schedule', 'incomplete', 'unverified'].includes(state.programmingFilter) ? state.programmingFilter : 'all',
            tab: typeof state.tab === 'string' ? state.tab : '#habitual-schedule-panel',
            search: typeof state.search === 'string' ? state.search.slice(0, 120) : '',
        };
        try { window.sessionStorage.setItem(stateKey, JSON.stringify(safe)); } catch (_) { /* Current page remains usable without storage. */ }
        window.history.replaceState({ ...(window.history.state || {}), portal3ScheduleWeek: safe }, '', route);
    };

    const normalize = (value) => String(value ?? '')
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLocaleLowerCase('es-MX')
        .trim();

    const initialize = (root, preferredState = null) => {
        if (!root) return;
        if (root.dataset.scheduleUiInitialized === '1') {
            root.applyChecadorScheduleNavigationState?.(preferredState || {});
            return;
        }
        root.dataset.scheduleUiInitialized = '1';
        const tabs = root.querySelector('[data-schedule-tabs]');
        const search = root.querySelector('[data-schedule-worker-search]');
        const programmingFilter = root.querySelector('[data-schedule-programming-filter]');
        const blockNav = root.querySelector('[data-schedule-period-blocks]');
        const blockButtons = blockNav ? Array.from(blockNav.querySelectorAll('[data-schedule-period-block]')) : [];
        const buttons = tabs ? Array.from(tabs.querySelectorAll('[data-bs-toggle="tab"][data-bs-target]')) : [];
        const state = { ...stateFromRoot(root), ...(preferredState || {}) };
        const viewSelect = root.querySelector('[data-schedule-calendar-view]');
        const monthSelect = root.querySelector('[data-schedule-calendar-month]');
        const yearInput = root.querySelector('[data-schedule-calendar-year]');
        const pageSizeSelect = root.querySelector('[data-schedule-calendar-page-size]');
        const pageButtons = Array.from(root.querySelectorAll('[data-schedule-calendar-page]'));

        const applySearch = () => {
            const query = normalize(search?.value || '');
            const filter = programmingFilter?.value || 'all';
            root.querySelectorAll('[data-schedule-matrix-panel]').forEach((panel) => {
                const rows = Array.from(panel.querySelectorAll('tbody tr[data-worker-name]'));
                let matches = 0;
                rows.forEach((row) => {
                    const matchesQuery = normalize(row.dataset.workerName).includes(query);
                    const matchesFilter = panel.id !== 'habitual-schedule-panel' || filter === 'all'
                        || (filter === 'to_schedule' && row.dataset.programmingStatus === 'unassigned')
                        || (filter === 'incomplete' && row.dataset.programmingStatus === 'partial')
                        || (filter === 'unverified' && row.dataset.programmingStatus === 'unverified');
                    const visible = matchesQuery && matchesFilter;
                    row.classList.toggle('d-none', !visible);
                    const detailRow = row.nextElementSibling;
                    if (detailRow?.hasAttribute('data-schedule-detail-row-for')) detailRow.classList.toggle('d-none', !visible);
                    if (visible) matches++;
                });
                const counter = panel.querySelector('[data-schedule-visible-count]');
                if (counter) {
                    const total = rows.length;
                    const filterLabel = programmingFilter && filter !== 'all'
                        ? (programmingFilter.options[programmingFilter.selectedIndex]?.text || '')
                        : '';
                    counter.textContent = (query !== '' || filter !== 'all')
                        ? `Mostrando ${matches} de ${total}${filterLabel ? ` · ${filterLabel}` : ''}`
                        : `Mostrando ${total} de ${total}`;
                }
                panel.querySelector('[data-schedule-no-results]')?.classList.toggle('d-none', (query === '' && filter === 'all') || rows.length === 0 || matches > 0);
            });
            state.search = search?.value || '';
            state.programmingFilter = programmingFilter?.value || 'all';
            state.tab = tabs?.querySelector('[data-bs-toggle="tab"].active')?.dataset.bsTarget || state.tab;
            state.workplaceId = positive(root.dataset.workplaceId);
            state.periodYear = positive(root.dataset.periodYear);
            state.periodNumber = positive(root.dataset.periodNumber);
            state.calendarView = root.dataset.calendarView === 'month' ? 'month' : 'period';
            state.calendarYear = positive(root.dataset.calendarYear);
            state.calendarMonth = positive(root.dataset.calendarMonth);
            state.calendarPage = Math.min(7, positive(root.dataset.calendarPage) || 1);
            state.calendarPageSize = Number(root.dataset.calendarPageSize) === 5 ? 5 : 7;
            storeState(state);
        };

        if (programmingFilter && ['all', 'to_schedule', 'incomplete', 'unverified'].includes(state.programmingFilter)) {
            programmingFilter.value = state.programmingFilter;
        }
        if (search) {
            search.value = state.search;
            search.addEventListener('input', applySearch);
        }
        programmingFilter?.addEventListener('change', applySearch);
        const calendarRequest = (overrides = {}) => {
            const currentRoot = document.querySelector('[data-schedule-week-ui]');
            if (!currentRoot) return Promise.resolve(false);
            const calendarView = overrides.calendarView || viewSelect?.value || currentRoot.dataset.calendarView || 'period';
            const requested = {
                workplaceId: positive(currentRoot.dataset.workplaceId),
                periodYear: positive(currentRoot.dataset.periodYear),
                periodNumber: positive(currentRoot.dataset.periodNumber),
                dateBlock: positive(currentRoot.dataset.dateBlock) || 1,
                calendarView,
                calendarYear: positive(overrides.calendarYear || yearInput?.value || currentRoot.dataset.calendarYear),
                calendarMonth: positive(overrides.calendarMonth || monthSelect?.value || currentRoot.dataset.calendarMonth),
                calendarPage: positive(overrides.calendarPage || currentRoot.dataset.calendarPage) || 1,
                calendarPageSize: Number(overrides.calendarPageSize || pageSizeSelect?.value || currentRoot.dataset.calendarPageSize) === 5 ? 5 : 7,
                programmingFilter: programmingFilter?.value || 'all',
                search: search?.value || '',
            };
            if (calendarView === 'month' && (!requested.calendarYear || requested.calendarMonth < 1 || requested.calendarMonth > 12)) {
                const today = String(currentRoot.dataset.todayLocal || '');
                requested.calendarYear = Number(today.slice(0, 4)) || requested.periodYear;
                requested.calendarMonth = Number(today.slice(5, 7)) || 1;
            }
            return requestPeriod(requested);
        };
        viewSelect?.addEventListener('change', () => void calendarRequest({ calendarView: viewSelect.value, calendarPage: 1 }));
        monthSelect?.addEventListener('change', () => void calendarRequest({ calendarPage: 1 }));
        yearInput?.addEventListener('change', () => void calendarRequest({ calendarPage: 1 }));
        pageSizeSelect?.addEventListener('change', () => void calendarRequest({ calendarPage: 1 }));
        pageButtons.forEach((button) => button.addEventListener('click', () => {
            const currentPage = positive(root.dataset.calendarPage) || 1;
            const pageCount = positive(root.dataset.calendarPageCount) || 1;
            const direction = button.dataset.scheduleCalendarPage;
            let year = positive(root.dataset.calendarYear), month = positive(root.dataset.calendarMonth);
            let page = currentPage + (direction === 'next' ? 1 : -1);
            if (page < 1) {
                month -= 1;
                if (month < 1) { month = 12; year -= 1; }
                page = 7;
            } else if (page > pageCount) {
                month += 1;
                if (month > 12) { month = 1; year += 1; }
                page = 1;
            }
            if (year < 1 || year > 9998) return;
            void calendarRequest({ calendarView: 'month', calendarYear: year, calendarMonth: month, calendarPage: page });
        }));
        const savedTab = buttons.find((button) => button.dataset.bsTarget === state.tab);
        if (savedTab && window.bootstrap?.Tab) window.bootstrap.Tab.getOrCreateInstance(savedTab).show();
        tabs?.addEventListener('shown.bs.tab', (event) => {
            state.tab = event.target?.dataset?.bsTarget || '#habitual-schedule-panel';
            applySearch();
        });

        const applyScheduleBlock = (requestedIndex, persist = false) => {
            const index = Math.min(2, positive(requestedIndex) || 1);
            const button = blockButtons.find((item) => Number(item.dataset.schedulePeriodBlock) === index);
            if (!button) return false;
            const start = button.dataset.startDate || '';
            const end = button.dataset.endDate || '';
            root.querySelectorAll('[data-schedule-period-date]').forEach((column) => {
                const date = column.dataset.schedulePeriodDate || '';
                column.classList.toggle('d-none', date < start || date > end);
            });
            blockButtons.forEach((item) => {
                const active = item === button;
                item.classList.toggle('active', active);
                item.setAttribute('aria-pressed', active ? 'true' : 'false');
            });
            state.dateBlock = index;
            root.dataset.dateBlock = String(index);
            if (persist) storeState(state);
            return true;
        };
        blockNav?.addEventListener('click', (event) => {
            const button = event.target.closest('[data-schedule-period-block]');
            if (button && blockNav.contains(button)) applyScheduleBlock(button.dataset.schedulePeriodBlock, true);
        });
        if (blockButtons.length > 0) applyScheduleBlock(state.dateBlock);

        const updateRosterSelection = () => {
            const checkboxes = Array.from(root.querySelectorAll('[data-roster-select]'));
            const selected = [];
            checkboxes.forEach((input) => {
                const checked = input.checked === true;
                input.closest('tr')?.classList.toggle('rol07-row-checked', checked);
                const id = String(input.value || '');
                if (checked && /^\d+$/.test(id)) selected.push(id);
            });
            root.querySelectorAll('[data-roster-selected-count]').forEach((node) => { node.textContent = String(selected.length); });
            root.querySelectorAll('[data-schedule-group-open]').forEach((button) => {
                button.classList.toggle('d-none', selected.length === 0);
                button.dataset.scheduleWorkerIds = selected.join(',');
            });
        };
        root.addEventListener('change', (event) => {
            if (event.target?.matches?.('[data-roster-select]')) updateRosterSelection();
        });
        updateRosterSelection();

        const initTooltips = () => {
            if (!window.bootstrap?.Tooltip) return;
            root.querySelectorAll('[data-bs-toggle="tooltip"]').forEach((el) => {
                window.bootstrap.Tooltip.getOrCreateInstance(el);
            });
        };

        root.applyChecadorScheduleNavigationState = (nextState = {}) => {
            if (search && typeof nextState.search === 'string') search.value = nextState.search.slice(0, 120);
            const targetTab = buttons.find((button) => button.dataset.bsTarget === nextState.tab);
            if (targetTab && window.bootstrap?.Tab) window.bootstrap.Tab.getOrCreateInstance(targetTab).show();
            if (blockButtons.length > 0) applyScheduleBlock(nextState.dateBlock || state.dateBlock);
            applySearch();
        };
        initTooltips();
        applySearch();
    };

    const disposeTooltips = (container) => {
        if (!container || !window.bootstrap?.Tooltip) return;
        container.querySelectorAll('[data-bs-toggle="tooltip"]').forEach((el) => {
            window.bootstrap.Tooltip.getInstance(el)?.dispose();
        });
    };

    const syncInstitutionalStationHeader = (workplaceId, workplaceName, restoreSelector = false) => {
        const selector = document.getElementById('module-station-selector-checador');
        const badge = document.getElementById('module-station-badge-checador');
        let matchedValue = '';
        if (selector && workplaceId > 0) {
            const targetOption = Array.from(selector.options).find(
                (opt) => opt.value === `estacion_${workplaceId}` || opt.value === `depto_${workplaceId}`
            );
            if (targetOption) {
                matchedValue = targetOption.value;
                if (restoreSelector && selector.value !== matchedValue) {
                    selector.value = matchedValue;
                }
                if (badge) {
                    badge.textContent = workplaceName || targetOption.textContent.replace(/\s*\(\d+\)\s*$/, '').trim();
                    badge.style.display = '';
                }
            }
        }
        if (badge && workplaceName && !matchedValue) {
            badge.textContent = workplaceName;
            badge.style.display = '';
        }
        return matchedValue;
    };

    const restoreSessionStationContext = (matchedValue) => {
        if (!matchedValue || !window.axios?.post) return;
        const isDepto = matchedValue.startsWith('depto_');
        const numericId = positive(matchedValue.replace(/^(?:estacion|depto)_/, ''));
        if (!numericId) return;
        window.axios.post('/api/module-context/set', {
            module_key: 'checador',
            id_estacion: isDepto ? null : numericId,
            id_depto: isDepto ? numericId : null,
        }).catch(() => { /* Keep rendered calendar state intact even if context rollback fails. */ });
    };

    const requestPeriod = async (requested) => {
        const root = document.querySelector('[data-schedule-week-ui]');
        const container = document.getElementById('container');
        const token = csrfToken();
        if (!root || !container || !token || !window.axios?.post) return false;
        const workplaceId = positive(requested.workplaceId);
        if (!workplaceId) return false;
        const previousWorkplaceId = positive(root.dataset.workplaceId);
        const previousWorkplaceName = String(root.dataset.workplaceName || '');
        const isStationSwitch = requested.isStationSwitch === true || (previousWorkplaceId > 0 && workplaceId !== previousWorkplaceId);
        const requestId = ++latestRequest;
        activeController?.abort();
        activeController = new AbortController();

        const payload = { _csrf_token: token, workplace_id: workplaceId };
        const calendarView = !isStationSwitch && requested.calendarView === 'month' ? 'month' : 'period';
        const periodYear = isStationSwitch ? 0 : positive(requested.periodYear);
        const periodNumber = isStationSwitch ? 0 : positive(requested.periodNumber);
        const dateBlock = isStationSwitch ? 1 : Math.min(2, positive(requested.dateBlock) || 1);

        if (!isStationSwitch && calendarView === 'period' && periodYear && periodNumber) {
            payload.period_year = periodYear;
            payload.period_number = periodNumber;
            if (root.querySelector('[data-schedule-period-blocks]')) {
                payload.date_block = dateBlock;
            }
        }
        if (!isStationSwitch && calendarView === 'month') {
            payload.calendar_view = 'month';
            payload.calendar_year = positive(requested.calendarYear);
            payload.calendar_month = positive(requested.calendarMonth);
            payload.calendar_page = Math.min(7, positive(requested.calendarPage) || 1);
            payload.calendar_page_size = Number(requested.calendarPageSize) === 5 ? 5 : 7;
        }
        try {
            const response = await window.axios.post(route, payload, {
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': token },
                signal: activeController.signal,
            });
            if (requestId !== latestRequest) return false;
            const result = response?.data;
            if (result?.success !== true || typeof result.html !== 'string' || !result.context) throw new Error(result?.message || 'La programación no está disponible.');
            if (Number(result.context.workplace_id) !== workplaceId) throw new Error('La respuesta no corresponde a la localidad seleccionada.');
            if (!isStationSwitch && calendarView !== 'month' && periodYear && periodNumber && (Number(result.context.period_year) !== periodYear || Number(result.context.period_number) !== periodNumber)) {
                throw new Error('La respuesta no corresponde al periodo solicitado.');
            }
            if (!isStationSwitch && calendarView === 'month' && (result.context.calendar_view !== 'month'
                || Number(result.context.calendar_year) !== positive(requested.calendarYear)
                || Number(result.context.calendar_month) !== positive(requested.calendarMonth)
                || Number(result.context.calendar_page_size) !== (Number(requested.calendarPageSize) === 5 ? 5 : 7))) {
                throw new Error('La respuesta no corresponde al mes solicitado.');
            }
            const parsed = new DOMParser().parseFromString(result.html, 'text/html');
            const nextContainer = parsed.getElementById('container');
            const nextRoot = parsed.querySelector('[data-schedule-week-ui]');
            if (!nextContainer || !nextRoot || Number(nextRoot.dataset.workplaceId) !== workplaceId) throw new Error('La respuesta de programación no es válida.');
            if (!isStationSwitch && calendarView === 'month') {
                const year = positive(requested.calendarYear), month = positive(requested.calendarMonth);
                const size = Number(requested.calendarPageSize) === 5 ? 5 : 7;
                const monthEnd = new Date(0);
                monthEnd.setUTCHours(0, 0, 0, 0);
                monthEnd.setUTCFullYear(year, month, 0);
                const daysInMonth = monthEnd.getUTCDate();
                const pageCount = Math.ceil(daysInMonth / size);
                const expectedPage = Math.min(positive(requested.calendarPage) || 1, pageCount);
                if (positive(nextRoot.dataset.calendarPage) !== expectedPage
                    || positive(nextRoot.dataset.calendarPageCount) !== pageCount
                    || Number(nextRoot.dataset.calendarPageSize) !== size) {
                    throw new Error('La respuesta no corresponde a las fechas de la página solicitada.');
                }
            }
            const previousContainer = document.getElementById('container');
            disposeTooltips(previousContainer);
            window.Alpine?.destroyTree?.(previousContainer);
            previousContainer.replaceWith(nextContainer);
            const refreshedRoot = document.querySelector('[data-schedule-week-ui]');
            const resolvedDateBlock = Math.min(2, positive(result.context.date_block) || positive(refreshedRoot?.dataset.dateBlock) || 1);
            const state = {
                workplaceId,
                periodYear: positive(refreshedRoot?.dataset.periodYear),
                periodNumber: positive(refreshedRoot?.dataset.periodNumber),
                dateBlock: resolvedDateBlock,
                calendarView: refreshedRoot?.dataset.calendarView === 'month' ? 'month' : 'period',
                calendarYear: positive(refreshedRoot?.dataset.calendarYear), calendarMonth: positive(refreshedRoot?.dataset.calendarMonth),
                calendarPage: Math.min(7, positive(refreshedRoot?.dataset.calendarPage) || 1),
                calendarPageSize: Number(refreshedRoot?.dataset.calendarPageSize) === 5 ? 5 : 7,
                programmingFilter: isStationSwitch ? 'all' : (requested.programmingFilter || 'all'),
                tab: isStationSwitch ? '#habitual-schedule-panel' : (requested.tab || '#habitual-schedule-panel'),
                search: isStationSwitch ? '' : (requested.search || ''),
            };
            syncInstitutionalStationHeader(workplaceId, String(refreshedRoot?.dataset.workplaceName || ''), false);
            initialize(refreshedRoot, state);
            storeState(state);
            return true;
        } catch (error) {
            if (error?.name === 'CanceledError' || error?.name === 'AbortError' || requestId !== latestRequest) return false;
            if (isStationSwitch && previousWorkplaceId > 0) {
                const matchedPrev = syncInstitutionalStationHeader(previousWorkplaceId, previousWorkplaceName, true);
                restoreSessionStationContext(matchedPrev);
            }
            const message = document.querySelector('[data-schedule-navigation-message]');
            if (message) {
                message.textContent = error?.response?.data?.message || error?.message || 'No fue posible actualizar la programación.';
                message.classList.remove('d-none');
            } else if (window.Swal?.fire) {
                window.Swal.fire({ icon: 'error', title: 'Programación no disponible', text: error?.response?.data?.message || error?.message || 'No fue posible actualizar la programación.' });
            }
            return false;
        }
    };

    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.action.endsWith('/programacion-semanal')) return;
        if (!document.querySelector('[data-schedule-week-ui]')) return;
        event.preventDefault();
        const values = Object.fromEntries(new FormData(form).entries());
        const root = document.querySelector('[data-schedule-week-ui]');
        requestPeriod({
            workplaceId: positive(values.workplace_id) || positive(root.dataset.workplaceId),
            periodYear: positive(values.period_year), periodNumber: positive(values.period_number),
            dateBlock: positive(root.dataset.dateBlock) || 1,
            calendarView: root.dataset.calendarView,
            calendarYear: positive(root.dataset.calendarYear), calendarMonth: positive(root.dataset.calendarMonth),
            calendarPage: positive(root.dataset.calendarPage), calendarPageSize: Number(root.dataset.calendarPageSize) || 7,
            programmingFilter: root.querySelector('[data-schedule-programming-filter]')?.value || 'all',
            tab: root.querySelector('[data-schedule-tabs] .active')?.dataset.bsTarget || '#habitual-schedule-panel',
            search: root.querySelector('[data-schedule-worker-search]')?.value || '',
        });
    }, true);

    document.addEventListener('click', (event) => {
        const cell = event.target instanceof Element ? event.target.closest('[data-schedule-cell-open]') : null;
        if (!cell || cell.dataset.scheduleEditable === '1') return;
        const modal = document.getElementById('schedule-cell-details-modal');
        if (!modal || !window.bootstrap?.Modal) return;
        const date = String(cell.dataset.scheduleSelectedDate || '');
        const parsed = /^\d{4}-\d{2}-\d{2}$/.test(date) ? new Date(`${date}T12:00:00Z`) : null;
        const naturalDate = parsed && !Number.isNaN(parsed.getTime())
            ? new Intl.DateTimeFormat('es-MX', { day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC' }).format(parsed)
            : '';
        modal.querySelector('[data-schedule-details-person]').textContent = String(cell.dataset.scheduleWorkerName || 'Colaborador');
        modal.querySelector('[data-schedule-details-date]').textContent = naturalDate;
        modal.querySelector('[data-schedule-details-effective]').textContent = String(cell.dataset.scheduleViewEffective || 'Información no disponible');
        modal.querySelector('[data-schedule-details-type]').textContent = String(cell.dataset.scheduleViewType || 'Información no verificable');
        modal.querySelector('[data-schedule-details-habitual]').textContent = String(cell.dataset.scheduleViewHabitual || 'No verificable');
        modal.querySelector('[data-schedule-details-future]')?.classList.toggle('d-none', cell.dataset.scheduleViewFuture !== '1');
        window.bootstrap.Modal.getOrCreateInstance(modal).show(cell);
    });


    window.ChecadorScheduleWeek = {
        changeWorkplace(value) {
            const root = document.querySelector('[data-schedule-week-ui]');
            const id = positive(value);
            if (!root || !id) return Promise.resolve(false);
            // Station switch: resolve new station's canonical periodicity and current period
            // on the server, discarding incompatible period/block/month/filter state from the prior station.
            return requestPeriod({
                workplaceId: id,
                isStationSwitch: true,
                periodYear: 0,
                periodNumber: 0,
                dateBlock: 1,
                calendarView: 'period',
                calendarYear: 0,
                calendarMonth: 0,
                calendarPage: 1,
                calendarPageSize: 7,
                programmingFilter: 'all',
                tab: '#habitual-schedule-panel',
                search: '',
            });
        },
    };

    document.addEventListener('DOMContentLoaded', () => {
        const root = document.querySelector('[data-schedule-week-ui]');
        if (!root) return;
        const serverState = stateFromRoot(root);
        const stored = readStoredState();
        const queryState = new URLSearchParams(window.location.search);
        const serverHasExplicitPeriod = root.dataset.explicitPeriod === '1'
            || queryState.has('nav_state') || queryState.has('period_year')
            || queryState.has('period_number') || queryState.has('week_start')
            || queryState.has('date_block') || queryState.has('calendar_view');
        const navEntry = window.performance?.getEntriesByType?.('navigation')?.[0];
        const navType = navEntry && typeof navEntry.type === 'string' ? navEntry.type : 'navigate';
        const isReturnNavigation = navType === 'reload' || navType === 'back_forward';
        const sameStationReturn = !serverHasExplicitPeriod && isReturnNavigation
            && stored !== null && stored.workplaceId > 0 && stored.workplaceId === serverState.workplaceId;

        if (sameStationReturn) {
            const needsPeriodFetch = stored.periodYear !== serverState.periodYear
                || stored.periodNumber !== serverState.periodNumber
                || stored.calendarView !== serverState.calendarView
                || (stored.calendarView === 'month' && (stored.calendarYear !== serverState.calendarYear
                    || stored.calendarMonth !== serverState.calendarMonth
                    || stored.calendarPage !== serverState.calendarPage
                    || stored.calendarPageSize !== serverState.calendarPageSize));
            window.history.replaceState({ ...(window.history.state || {}), portal3ScheduleWeek: stored }, '', route);
            if (needsPeriodFetch) {
                requestPeriod(stored);
                return;
            }
            initialize(root, stored);
            storeState(stored);
            return;
        }

        // Ordinary access or explicit alert period: honor server period and reset default filter to all personnel.
        window.history.replaceState({ ...(window.history.state || {}), portal3ScheduleWeek: serverState }, '', route);
        initialize(root, serverState);
        storeState(serverState);
    });
})();
