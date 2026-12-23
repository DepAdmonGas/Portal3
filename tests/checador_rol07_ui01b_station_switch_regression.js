'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');
const assert = require('assert');

const scriptSrc = fs.readFileSync(
    path.join(__dirname, '..', 'public/assets/js/departamento-operativo/2-recursos-humanos/checador.schedule-week-ui.init.js'),
    'utf8'
);

// Minimal deterministic DOM harness to test real execution of changeWorkplace,
// weekly <-> fortnightly switching, month-view switching, AJAX races, and error rollback.
function createFakeElement(tag, attrs = {}) {
    const classes = new Set();
    const listeners = {};
    const el = {
        tagName: tag.toUpperCase(),
        id: attrs.id || '',
        value: attrs.value || '',
        textContent: attrs.textContent || '',
        style: {},
        dataset: { ...(attrs.dataset || {}) },
        options: attrs.options || [],
        selectedIndex: 0,
        children: [],
        _queries: {},
        classList: {
            add: (...c) => c.forEach((x) => classes.add(x)),
            remove: (...c) => c.forEach((x) => classes.delete(x)),
            toggle: (c, force) => (force === undefined ? (classes.has(c) ? classes.delete(c) : classes.add(c)) : (force ? classes.add(c) : classes.delete(c))),
            contains: (c) => classes.has(c),
        },
        addEventListener: (ev, fn) => { (listeners[ev] = listeners[ev] || []).push(fn); },
        querySelector: (sel) => el._queries[sel] || null,
        querySelectorAll: (sel) => el._queries['all:' + sel] || [],
        replaceWith: null,
    };
    return el;
}

function buildStationContainer({ workplaceId, workplaceName, periodType, periodYear, periodNumber, dateBlock = 1, calendarView = 'period', calendarYear = 2026, calendarMonth = 12, calendarPage = 1, hasBlocks = false }) {
    const container = createFakeElement('div', { id: 'container' });
    const root = createFakeElement('div', {
        dataset: {
            workplaceId: String(workplaceId),
            workplaceName,
            periodType,
            periodYear: String(periodYear),
            periodNumber: String(periodNumber),
            dateBlock: String(dateBlock),
            calendarView,
            calendarYear: String(calendarYear),
            calendarMonth: String(calendarMonth),
            calendarPage: String(calendarPage),
            calendarPageSize: '7',
            calendarPageCount: '5',
            todayLocal: '2026-12-10',
            explicitPeriod: '0',
        },
    });
    const searchInput = createFakeElement('input', { value: '' });
    const filterSelect = createFakeElement('select', { value: 'all', options: [{ text: 'Todo el personal', value: 'all' }] });
    const navMsg = createFakeElement('div');
    navMsg.classList.add('d-none');

    root._queries['[data-schedule-worker-search]'] = searchInput;
    root._queries['[data-schedule-programming-filter]'] = filterSelect;
    root._queries['[data-schedule-period-blocks]'] = hasBlocks ? createFakeElement('nav') : null;
    root._queries['all:[data-schedule-matrix-panel]'] = [];
    root._queries['all:[data-roster-select]'] = [];
    root._queries['all:[data-roster-selected-count]'] = [];
    root._queries['all:[data-schedule-group-open]'] = [];
    root._queries['all:[data-schedule-calendar-page]'] = [];
    root._queries['all:[data-bs-toggle="tooltip"]'] = [];

    container._root = root;
    container._navMsg = navMsg;
    container._queries['[data-schedule-week-ui]'] = root;
    container._queries['all:[data-bs-toggle="tooltip"]'] = [];
    return { container, root, searchInput, filterSelect, navMsg };
}

async function runTests() {
    let passes = 0;
    const check = (cond, label) => {
        if (!cond) throw new Error('FAIL: ' + label);
        passes++;
    };

    const storage = new Map();
    const postedPayloads = [];
    const contextSetPayloads = [];
    let activeStationDom = buildStationContainer({
        workplaceId: 1, workplaceName: 'Interlomas', periodType: 'week', periodYear: 2026, periodNumber: 50, hasBlocks: false,
    });

    const selectorEl = createFakeElement('select', {
        id: 'module-station-selector-checador',
        value: 'estacion_1',
        options: [
            { value: 'estacion_1', textContent: 'Interlomas' },
            { value: 'estacion_6', textContent: 'Esmegas' },
            { value: 'estacion_2', textContent: 'Palo Solo' },
            { value: 'estacion_9', textContent: 'Autolavado' },
        ],
    });
    const badgeEl = createFakeElement('span', { id: 'module-station-badge-checador', textContent: 'Interlomas' });
    const csrfMeta = { content: 'csrf-token-123' };

    const domListeners = {};
    const documentMock = {
        addEventListener: (ev, fn) => { (domListeners[ev] = domListeners[ev] || []).push(fn); },
        getElementById: (id) => {
            if (id === 'container') return activeStationDom.container;
            if (id === 'module-station-selector-checador') return selectorEl;
            if (id === 'module-station-badge-checador') return badgeEl;
            return null;
        },
        querySelector: (sel) => {
            if (sel === 'meta[name="csrf-token"]') return csrfMeta;
            if (sel === '[data-schedule-week-ui]') return activeStationDom.root;
            if (sel === '[data-schedule-navigation-message]') return activeStationDom.navMsg;
            return null;
        },
    };

    const nextParsedMap = new Map();
    let axiosHandler = null;
    const windowMock = {
        location: { search: '', pathname: '/departamento-operativo/recursos-humanos/checador/programacion-semanal' },
        history: { state: {}, replaceState: () => {} },
        performance: { getEntriesByType: () => [{ type: 'navigate' }] },
        sessionStorage: {
            getItem: (k) => (storage.has(k) ? storage.get(k) : null),
            setItem: (k, v) => storage.set(k, String(v)),
        },
        axios: {
            post: (url, payload, opts) => {
                if (url === '/api/module-context/set') {
                    contextSetPayloads.push(payload);
                    return Promise.resolve({ data: { ok: true } });
                }
                postedPayloads.push({ url, payload: { ...payload }, signal: opts?.signal });
                return axiosHandler(payload, opts);
            },
        },
        DOMParser: class {
            parseFromString(htmlKey) {
                const target = nextParsedMap.get(htmlKey);
                target.container.replaceWith = (replacement) => {
                    for (const candidate of nextParsedMap.values()) {
                        if (candidate.container === replacement) {
                            activeStationDom = candidate;
                            return;
                        }
                    }
                };
                return {
                    getElementById: (id) => (id === 'container' ? target.container : null),
                    querySelector: (sel) => (sel === '[data-schedule-week-ui]' ? target.root : null),
                };
            }
        },
    };
    activeStationDom.container.replaceWith = (replacement) => {
        for (const candidate of nextParsedMap.values()) {
            if (candidate.container === replacement) {
                activeStationDom = candidate;
                return;
            }
        }
    };

    const sandbox = {
        window: windowMock,
        document: documentMock,
        DOMParser: windowMock.DOMParser,
        AbortController,
        URLSearchParams,
        Element: class {},
        HTMLFormElement: class {},
        FormData: class {},
        console,
    };
    vm.runInNewContext(scriptSrc, sandbox);
    (domListeners.DOMContentLoaded || []).forEach((fn) => fn());

    // Scenario 1: Weekly (Interlomas id=1) -> Fortnightly (Esmegas id=6)
    const esmegasDom = buildStationContainer({
        workplaceId: 6, workplaceName: 'Esmegas', periodType: 'fortnight', periodYear: 2026, periodNumber: 23, dateBlock: 2, hasBlocks: true,
    });
    nextParsedMap.set('HTML_ESMEGAS', esmegasDom);
    axiosHandler = async () => ({
        data: { success: true, html: 'HTML_ESMEGAS', context: { workplace_id: 6, period_year: 2026, period_number: 23, date_block: 2 } },
    });
    activeStationDom.searchInput.value = 'Silvino';
    activeStationDom.filterSelect.value = 'to_schedule';
    selectorEl.value = 'estacion_6';
    badgeEl.textContent = 'Esmegas';

    const ok1 = await windowMock.ChecadorScheduleWeek.changeWorkplace(6);
    const p1 = postedPayloads.at(-1).payload;
    check(ok1 === true && p1.workplace_id === 6 && !('period_year' in p1) && !('period_number' in p1) && !('date_block' in p1) && !('calendar_view' in p1),
        'Weekly -> Fortnightly sends strictly workplace_id without stale period/date_block/month params');
    check(activeStationDom.root.dataset.workplaceId === '6' && badgeEl.textContent === 'Esmegas'
        && activeStationDom.searchInput.value === '' && activeStationDom.filterSelect.value === 'all',
        'Weekly -> Fortnightly updates DOM to Esmegas and resets station-dependent search/filter');

    // Scenario 2 (EXACT P0 REPRO!): Esmegas (fortnightly with [data-schedule-period-blocks] in DOM) -> Interlomas (weekly id=1)
    const interlomasDom = buildStationContainer({
        workplaceId: 1, workplaceName: 'Interlomas', periodType: 'week', periodYear: 2026, periodNumber: 50, dateBlock: 1, hasBlocks: false,
    });
    nextParsedMap.set('HTML_INTERLOMAS', interlomasDom);
    axiosHandler = async (payload) => {
        // Replicate server contract: date_block without period_year/period_number MUST return 422!
        if ('date_block' in payload && !('period_year' in payload)) {
            const err = new Error('El periodo solicitado no es válido.');
            err.response = { status: 422, data: { success: false, message: 'El periodo solicitado no es válido.' } };
            throw err;
        }
        return {
            data: { success: true, html: 'HTML_INTERLOMAS', context: { workplace_id: 1, period_year: 2026, period_number: 50, date_block: 1 } },
        };
    };
    selectorEl.value = 'estacion_1';
    badgeEl.textContent = 'Interlomas';

    const ok2 = await windowMock.ChecadorScheduleWeek.changeWorkplace(1);
    const p2 = postedPayloads.at(-1).payload;
    check(ok2 === true && p2.workplace_id === 1 && !('date_block' in p2) && !('period_year' in p2) && !('period_number' in p2),
        'P0 Fortnightly -> Weekly NEVER sends orphan date_block and resolves current weekly period cleanly');
    check(activeStationDom.root.dataset.workplaceId === '1' && activeStationDom.root.dataset.periodType === 'week'
        && activeStationDom.root.dataset.periodNumber === '50' && badgeEl.textContent === 'Interlomas',
        'P0 Fortnightly -> Weekly updates calendar, period, and badge coherently to Interlomas');

    // Scenario 3: Station switch after being in Month view resets to Period view of new station
    activeStationDom.root.dataset.calendarView = 'month';
    activeStationDom.root.dataset.calendarYear = '2026';
    activeStationDom.root.dataset.calendarMonth = '11';
    activeStationDom.root.dataset.calendarPage = '3';
    const paloSoloDom = buildStationContainer({
        workplaceId: 2, workplaceName: 'Palo Solo', periodType: 'week', periodYear: 2026, periodNumber: 50, dateBlock: 1, hasBlocks: false,
    });
    nextParsedMap.set('HTML_PALOSOLO', paloSoloDom);
    axiosHandler = async () => ({
        data: { success: true, html: 'HTML_PALOSOLO', context: { workplace_id: 2, period_year: 2026, period_number: 50, date_block: 1 } },
    });
    const ok3 = await windowMock.ChecadorScheduleWeek.changeWorkplace(2);
    const p3 = postedPayloads.at(-1).payload;
    check(ok3 === true && p3.workplace_id === 2 && !('calendar_view' in p3) && !('calendar_month' in p3) && activeStationDom.root.dataset.calendarView === 'period',
        'Switching station after Month view resets cleanly to new station institutional period');

    // Scenario 4: Out-of-order AJAX race (request A for station 6 resolves AFTER request B for station 9)
    const slowDom = buildStationContainer({
        workplaceId: 6, workplaceName: 'Esmegas', periodType: 'fortnight', periodYear: 2026, periodNumber: 23, hasBlocks: true,
    });
    const fastDom = buildStationContainer({
        workplaceId: 9, workplaceName: 'Autolavado', periodType: 'week', periodYear: 2026, periodNumber: 50, hasBlocks: false,
    });
    nextParsedMap.set('HTML_SLOW_6', slowDom);
    nextParsedMap.set('HTML_FAST_9', fastDom);
    let resolveSlow;
    axiosHandler = (payload) => {
        if (payload.workplace_id === 6) {
            return new Promise((resolve) => {
                resolveSlow = () => resolve({
                    data: { success: true, html: 'HTML_SLOW_6', context: { workplace_id: 6, period_year: 2026, period_number: 23, date_block: 1 } },
                });
            });
        }
        return Promise.resolve({
            data: { success: true, html: 'HTML_FAST_9', context: { workplace_id: 9, period_year: 2026, period_number: 50, date_block: 1 } },
        });
    };
    const pSlow = windowMock.ChecadorScheduleWeek.changeWorkplace(6);
    const pFast = windowMock.ChecadorScheduleWeek.changeWorkplace(9);
    const fastOk = await pFast;
    resolveSlow();
    const slowOk = await pSlow;
    check(fastOk === true && slowOk === false && activeStationDom.root.dataset.workplaceId === '9' && badgeEl.textContent === 'Autolavado',
        'Out-of-order AJAX race ignores stale response and keeps DOM/badge strictly on latest station');

    // Scenario 5: Failed station switch rolls selector, badge, and context back to coherent active station
    selectorEl.value = 'estacion_6';
    badgeEl.textContent = 'Esmegas';
    axiosHandler = async () => {
        const err = new Error('No autorizado');
        err.response = { status: 403, data: { success: false, message: 'No tienes autorización para esta localidad.' } };
        throw err;
    };
    const failOk = await windowMock.ChecadorScheduleWeek.changeWorkplace(6);
    check(failOk === false && activeStationDom.root.dataset.workplaceId === '9'
        && selectorEl.value === 'estacion_9' && badgeEl.textContent === 'Autolavado'
        && contextSetPayloads.at(-1)?.id_estacion === 9
        && !activeStationDom.navMsg.classList.contains('d-none')
        && activeStationDom.navMsg.textContent.includes('No tienes autorización'),
        'Failed station switch keeps header, selector, session context, and calendar 100% coherent and displays clear message');

    // Scenario 6: sessionStorage persists final station cleanly for F5 reload
    const storedAfter = JSON.parse(storage.get('portal3.checador.schedule-week.state.v1') || '{}');
    check(storedAfter.workplaceId === 9 && storedAfter.periodNumber === 50 && storedAfter.programmingFilter === 'all' && storedAfter.search === '',
        'sessionStorage holds consistent new-station state for F5 reload');

    console.log(`ROL07-UI-01B station switch JS regression OK (${passes} assertions passed)`);
}

runTests().catch((err) => {
    console.error(err.message || err);
    process.exit(1);
});
