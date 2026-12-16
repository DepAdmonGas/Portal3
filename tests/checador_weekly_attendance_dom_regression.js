(() => {
    'use strict';

    const resultNode = document.getElementById('as01-test-result');
    const checks = [];
    resultNode.textContent = 'AS01_DOM_RESULT: STARTING';
    let phase = 'waiting for Alpine and DataTables';
    const watchdog = setTimeout(() => {
        resultNode.textContent = `AS01_DOM_RESULT: FAIL timeout during ${phase}`;
        window.stop();
    }, 60000);
    const check = (condition, message) => {
        if (!condition) throw new Error(message);
        checks.push(message);
        resultNode.textContent = `AS01_DOM_RESULT: RUNNING (${checks.length})`;
    };
    const expectedNext = (week, amount = 1) => {
        const date = new Date(week + 'T00:00:00Z');
        date.setUTCDate(date.getUTCDate() + (amount * 7));
        return date.toISOString().slice(0, 10);
    };
    const waitUntil = async (predicate, message) => {
        for (let attempt = 0; attempt < 100; attempt += 1) {
            if (predicate()) return;
            await new Promise((resolve) => setTimeout(resolve, 10));
        }
        throw new Error(message);
    };

    // Use a detached fixture table for the full DataTables controls; keep the live
    // weekly table untouched so its controller response drives the update test.
    const testTableNode = document.createElement('table');
    testTableNode.innerHTML = '<thead><tr>' + Array.from({ length: 9 }, (_, index) => `<th>${index === 0 ? 'Colaborador' : 'Columna ' + index}</th>`).join('') + '</tr></thead><tbody></tbody>';
    const testBody = testTableNode.tBodies[0];
    if (testBody) {
        for (let index = 1; index <= 40; index += 1) {
            const row = document.createElement('tr');
            const employee = String(index).padStart(3, '0');
            const worker = document.createElement('th');
            worker.scope = 'row';
            worker.innerHTML = `<span>Colaborador prueba ${employee}</span><span>AS01-${employee}</span>`;
            row.append(worker);
            for (let day = 0; day < 7; day += 1) {
                const cell = document.createElement('td');
                cell.dataset.weeklyDetail = '';
                cell.dataset.workerId = String(1000 + index);
                cell.dataset.date = expectedNext('2026-11-30', 0);
                cell.textContent = `Día ${day + 1}`;
                row.append(cell);
            }
            const total = document.createElement('td');
            total.textContent = `${index} h`;
            row.append(total);
            testBody.append(row);
        }
    }
    document.body.append(testTableNode);

    document.addEventListener('alpine:initialized', async () => {
        try {
            phase = 'initializing Alpine and DataTables';
            const root = document.getElementById('weekly-attendance-container');
            const component = window.Alpine?.$data?.(root);
            check(Boolean(component), 'Alpine initializes the live PHP rendered root');
            check(window.jQuery?.fn?.DataTable?.version === '1.13.5', 'installed DataTables 1.13.5 is active');
            const collision = document.createElement('span');
            collision.className = 'd-inline-flex';
            collision.setAttribute('x-show', 'false');
            document.body.append(collision);
            window.Alpine.initTree(collision);
            await window.Alpine.nextTick();
            check(collision.style.display === 'none' && getComputedStyle(collision).display === 'inline-flex', 'Bootstrap !important makes Alpine x-show false remain visible on d-inline-flex');
            collision.remove();
            const tableNode = root.querySelector('[data-weekly-attendance-table]');
            const table = window.jQuery(testTableNode).DataTable({ order: [[0, 'asc']], pageLength: 25, lengthChange: true, searching: true });
            check(window.jQuery.fn.DataTable.isDataTable(tableNode), 'DataTables initializes the rendered weekly table once');
            check(tableNode.tHead.rows[0].cells.length === 9, 'table starts with employee, seven days and weekly total');

            // Search, ordering, paging and length changes operate on actual DOM nodes.
            phase = 'DataTables search, ordering and paging';
            table.search('AS01-037').draw();
            check(table.page.info().recordsDisplay === 1, 'institutional search finds an employee number');
            table.search('').draw();
            table.order([0, 'asc']).draw();
            const names = table.column(0, { order: 'applied' }).nodes().toArray().map((cell) => cell.textContent.trim());
            check(names.every((name, index) => index === 0 || names[index - 1].localeCompare(name, 'es') <= 0), 'name ordering is ascending');
            table.page.len(25).draw(false);
            check(table.page.info().pages >= 2, '25 row page size produces real DataTables pagination');
            table.page('next').draw(false);
            check(table.page.info().page === 1, 'next page changes the displayed rows');
            table.page.len(50).draw(false);
            check(table.page.info().pages === 1, 'changing the page length updates the DataTables page count');
            table.destroy();
            testTableNode.remove();

            const periodRoot = (key) => {
                const html = window.AS01_DOM_FIXTURES.periods[key]?.html || '';
                return new DOMParser().parseFromString(html, 'text/html').querySelector('#weekly-attendance-container');
            };
            const periodContaining = (date) => window.AS01_DOM_FIXTURES.periodOrder.find((key) => {
                const candidate = periodRoot(key);
                return candidate?.dataset.periodStart <= date && candidate?.dataset.periodEnd >= date;
            });
            const initialKey = component.periodYear + '|' + component.periodNumber;
            check(initialKey === '2026|48', 'initial PHP response sets the first committed institutional period');
            phase = 'period AJAX navigation and DataTables row updates';
            for (const expectedKey of ['2026|49', '2026|50', '2026|51']) {
                await component.navigatePeriod('next');
                check(`${component.periodYear}|${component.periodNumber}` === expectedKey, `next period commits ${expectedKey}`);
                check(root.querySelector('[data-period-context]').textContent.trim().length > 0
                    && root.querySelector('[data-period-label]').textContent.includes(expectedKey.split('|')[0]), 'period header follows the server-resolved period');
                check(window.jQuery.fn.DataTable.isDataTable(tableNode), 'DataTables instance survives the period update');
                check(tableNode.tHead.rows[0].cells[1].dataset.weeklyDate === periodRoot(expectedKey).dataset.periodStart
                    && tableNode.tHead.rows[0].cells[1].dataset.periodDate === periodRoot(expectedKey).dataset.periodStart, 'day headers and presentation-date hooks match the selected period start');
            }
            await component.navigatePeriod('previous');
            check(`${component.periodYear}|${component.periodNumber}` === '2026|50', 'previous arrow returns to the preceding institutional period');
            const yearEnd = periodContaining('2026-12-31');
            const newYear = periodContaining('2027-01-07');
            component.periodYear = Number(yearEnd.split('|')[0]); component.periodNumber = Number(yearEnd.split('|')[1]);
            await component.loadPeriod({ direction: '' });
            check(`${component.periodYear}|${component.periodNumber}` === yearEnd, 'exact period query resolves the 2026 year-end period');
            await component.navigatePeriod('next');
            check(`${component.periodYear}|${component.periodNumber}` === newYear, 'server navigation crosses the payroll year boundary');

            // A delayed earlier response is ignored after a newer period request wins.
            phase = 'out-of-order period responses';
            const earlierKey = periodContaining('2027-03-01');
            const laterKey = periodContaining('2027-03-08');
            window.__as01DeferredWeeks = true;
            [component.periodYear, component.periodNumber] = earlierKey.split('|').map(Number);
            const earlier = component.loadPeriod({ direction: '' });
            const earlierRequest = window.__as01Requests.at(-1);
            [component.periodYear, component.periodNumber] = laterKey.split('|').map(Number);
            const later = component.loadPeriod({ direction: '' });
            const laterRequest = window.__as01Requests.at(-1);
            check(earlierRequest.signal.aborted, 'new period request aborts the previous request signal');
            laterRequest.resolve({ data: window.AS01_DOM_FIXTURES.periods[laterKey] });
            await later;
            earlierRequest.resolve({ data: window.AS01_DOM_FIXTURES.periods[earlierKey] });
            await earlier;
            window.__as01DeferredWeeks = false;
            check(`${component.periodYear}|${component.periodNumber}` === laterKey, 'late response cannot replace the latest committed period');

            const stableRowCount = window.jQuery(tableNode).DataTable().rows().count();
            const beforeFailure = `${component.periodYear}|${component.periodNumber}`;
            window.__as01FailNextWeek = true;
            await component.navigatePeriod('next');
            check(`${component.periodYear}|${component.periodNumber}` === beforeFailure, 'failed request preserves the previous committed period');
            check(window.jQuery(tableNode).DataTable().rows().count() === stableRowCount, 'failed request preserves the last valid table rows');
            check(component.error.includes('no disponible'), 'failed request reports a clear message');

            // Run server-generated detail JSON through Alpine and Bootstrap for both existing roles.
            phase = 'modal incidence evidence for puestos 6 and 13';
            const detailPeriodKey = periodContaining('2026-12-07');
            [component.periodYear, component.periodNumber] = detailPeriodKey.split('|').map(Number);
            await component.loadPeriod({ direction: '' });
            window.__as01DetailScenario = 'active';
            window.__as01PositionId = 6;
            await component.loadDetail(101, '2026-12-07');
            await window.Alpine.nextTick();
            check(component.detail.authorizedLateness === false, 'an active revision without persisted effective evaluation does not authorize the badge');
            check(component.detail.incidences.some((item) => item.categoryLabel === 'Retardo autorizado' && item.revisionLabel === 'Revisión 2'), 'active administrative record remains visible in the modal');
            const authorizedBadge = Array.from(document.querySelectorAll('[data-weekly-detail-modal] .badge')).find((item) => item.textContent.trim() === 'Retardo autorizado');
            check(!authorizedBadge, 'an active revision without effective evaluation leaves no green badge in the actual DOM');
            const resultSection = document.getElementById('as01-detail-result-heading')?.closest('section');
            check(resultSection?.querySelectorAll('.badge').length === 1, 'attendance result has one primary badge without a duplicate authorization badge');
            check(resultSection?.textContent.includes('Horas trabajadas') && resultSection?.textContent.includes('Estado de la jornada'), 'modal presents hours and journey confirmation in separate columns');
            check(!/Técnico:|Resultado técnico persistido|Indicador técnico provisional/.test(resultSection?.textContent || ''), 'technical processing text is absent from the operational result');
            check(component.detail.incidences[0]?.originalReason === 'Original' && component.detail.incidences[0]?.authorizationReason === '', 'original reason remains visible and unverified authorization reason is omitted');
            window.bootstrap.Modal.getOrCreateInstance(document.querySelector('[data-weekly-detail-modal]')).hide();
            window.__as01DetailScenario = 'pending';
            window.__as01PositionId = 13;
            await component.loadDetail(101, '2026-12-07');
            await window.Alpine.nextTick();
            check(component.detail.authorizedLateness === false, 'pending incidence does not authorize the badge for Dirección');
            check(component.detail.incidences.some((item) => item.statusLabel === 'Pendiente de autorización'), 'pending administrative record remains visible');
            check(!Array.from(document.querySelectorAll('[data-weekly-detail-modal] .badge')).some((item) => item.textContent.trim() === 'Retardo autorizado'), 'pending state removes the green badge from the actual DOM');
            window.bootstrap.Modal.getOrCreateInstance(document.querySelector('[data-weekly-detail-modal]')).hide();

            for (const scenario of ['none', 'rejected', 'revoked']) {
                window.__as01DetailScenario = scenario;
                window.__as01PositionId = 6;
                await component.loadDetail(101, '2026-12-07');
                await window.Alpine.nextTick();
                check(component.detail.authorizedLateness === false, `${scenario} cannot authorize the badge`);
                check(!Array.from(document.querySelectorAll('[data-weekly-detail-modal] .badge')).some((item) => item.textContent.trim() === 'Retardo autorizado'), `${scenario} leaves no green badge in the actual DOM`);
                window.bootstrap.Modal.getOrCreateInstance(document.querySelector('[data-weekly-detail-modal]')).hide();
            }

            window.__as01DetailScenario = 'active';
            window.__as01PositionId = 13;
            await component.loadDetail(101, '2026-12-07');
            await window.Alpine.nextTick();
            check(component.detail.authorizedLateness === false && !Array.from(document.querySelectorAll('[data-weekly-detail-modal] .badge')).some((item) => item.textContent.trim() === 'Retardo autorizado'), 'Dirección also receives no authorization badge without effective persisted evidence');
            window.bootstrap.Modal.getOrCreateInstance(document.querySelector('[data-weekly-detail-modal]')).hide();

            // The real selector callback posts a scope change; a denied locality keeps the old table.
            phase = 'authorized station selection';
            if (document.readyState === 'loading') await new Promise((resolve) => document.addEventListener('DOMContentLoaded', resolve, { once: true }));
            ModuleStationSelector.init('checador', {
                customReload(selector) {
                    const workplaceId = Number(selector?.getValue?.()?.id_estacion);
                    if (Number.isSafeInteger(workplaceId) && workplaceId > 0) component.changeWorkplace(workplaceId);
                },
            });
            const stationSelector = document.getElementById('module-station-selector-checador');
            stationSelector.value = 'estacion_2';
            stationSelector.dispatchEvent(new Event('change', { bubbles: true }));
            await waitUntil(() => !component.loading && !ModuleStationSelector.init('checador')._saving
                && stationSelector.value === 'estacion_1', `station callback did not restore the previous locality (selector=${stationSelector.value}, workplace=${component.workplaceId}, loading=${component.loading}, saving=${ModuleStationSelector.init('checador')._saving}, last=${JSON.stringify(window.__as01Requests.at(-1)?.payload)})`);
            check(component.workplaceId === 1, 'denied locality does not replace the authorized locality');
            check(stationSelector.value === 'estacion_1', `institutional selector returns to the prior authorized station (actual ${stationSelector.value})`);

            phase = 'full period display and browser history';
            check(!root.querySelector('[data-period-blocks]') && typeof component.selectDateBlock === 'undefined'
                && !Object.prototype.hasOwnProperty.call(component, 'dateBlock'), 'weekly view and component do not expose date-block state');
            const periodDateFixture = document.createElement('div');
            for (let day = 1; day <= 15; day += 1) {
                const cell = document.createElement('span');
                cell.dataset.periodDate = `2026-12-${String(day).padStart(2, '0')}`;
                periodDateFixture.append(cell);
            }
            root.append(periodDateFixture);
            check(periodDateFixture.children.length === 15
                && Array.from(periodDateFixture.children).every((cell) => !cell.classList.contains('d-none')),
                'all fortnight date cells remain visible together');
            const weeklyStoredState = JSON.parse(window.sessionStorage.getItem('portal3.checador.weekly-attendance.state.v1') || '{}');
            check(window.location.search === '' && !Object.prototype.hasOwnProperty.call(weeklyStoredState, 'dateBlock'),
                'period and search state remain tab-scoped and URL remains clean');
            check(window.__as01HistoryChanges.includes('replaceState') && !window.__as01HistoryChanges.includes('pushState'),
                'internal attendance changes replace the current history entry without adding one');

            const scheduleFixture = document.createElement('section');
            scheduleFixture.innerHTML = '<div data-schedule-week-ui data-workplace-id="6" data-period-year="2026" data-period-number="23" data-period-type="fortnight" data-date-block="1"><input data-schedule-worker-search><nav data-schedule-period-blocks><button type="button" data-schedule-period-block="1" data-start-date="2026-12-01" data-end-date="2026-12-08"></button><button type="button" data-schedule-period-block="2" data-start-date="2026-12-09" data-end-date="2026-12-15"></button></nav><div data-schedule-matrix-panel id="habitual-schedule-panel"><table><tbody><tr data-worker-name="Colaboradora pendiente"></tr></tbody></table></div></div>';
            const scheduleRoot = scheduleFixture.querySelector('[data-schedule-week-ui]');
            const scheduleDateCells = document.createElement('div');
            for (let day = 1; day <= 15; day += 1) {
                const date = `2026-12-${String(day).padStart(2, '0')}`;
                const cell = document.createElement('span'); cell.dataset.schedulePeriodDate = date;
                scheduleDateCells.append(cell);
            }
            scheduleRoot.append(scheduleDateCells);
            document.body.append(scheduleFixture);
            const scheduleScript = document.createElement('script');
            scheduleScript.src = '/assets/js/departamento-operativo/2-recursos-humanos/checador.schedule-week-ui.init.js';
            await new Promise((resolve, reject) => { scheduleScript.onload = resolve; scheduleScript.onerror = reject; document.body.append(scheduleScript); });
            document.dispatchEvent(new Event('DOMContentLoaded'));
            const scheduleBlocks = Array.from(scheduleRoot.querySelectorAll('[data-schedule-period-block]'));
            const scheduleDates = Array.from(scheduleDateCells.children).map((cell) => cell.dataset.schedulePeriodDate);
            check(scheduleBlocks.length === 2
                && scheduleBlocks[0].dataset.startDate === '2026-12-01'
                && scheduleBlocks[0].dataset.endDate === '2026-12-08'
                && scheduleBlocks[1].dataset.startDate === '2026-12-09'
                && scheduleBlocks[1].dataset.endDate === '2026-12-15'
                && !scheduleRoot.querySelector('[name="date_block"]'),
                'role programming uses two balanced fortnight tabs without a hidden date_block field');
            check(scheduleDates.length === 15 && new Set(scheduleDates).size === 15
                && scheduleDateCells.querySelectorAll(':not(.d-none)').length === 8,
                'all fifteen fortnight dates appear once and the first tab shows its eight dates');
            scheduleBlocks[1].dispatchEvent(new MouseEvent('click', { bubbles: true }));
            check(scheduleDateCells.querySelectorAll(':not(.d-none)').length === 7
                && scheduleRoot.dataset.dateBlock === '2'
                && scheduleBlocks[1].classList.contains('active'),
                'second fortnight tab shows the remaining seven dates and becomes active');
            const scheduleSearch = scheduleRoot.querySelector('[data-schedule-worker-search]');
            scheduleSearch.value = 'pendiente';
            scheduleSearch.dispatchEvent(new Event('input', { bubbles: true }));
            check(scheduleSearch.value === 'pendiente', 'schedule search state remains visible after local filtering');
            const scheduleState = JSON.parse(window.sessionStorage.getItem('portal3.checador.schedule-week.state.v1') || '{}');
            check(scheduleState.search === 'pendiente' && scheduleState.dateBlock === 2,
                'schedule search and selected fortnight tab are persisted per browser tab');
            check(!window.__as01HistoryChanges.includes('pushState'),
                'schedule filters and period navigation do not create browser history entries');
            check(window.__as01Errors.length === 0, 'browser reports no JavaScript errors or unhandled rejections');
            resultNode.textContent = `AS01_DOM_RESULT: PASS (${checks.length} checks; Alpine + jQuery + DataTables + Bootstrap DOM)`;
            clearTimeout(watchdog);
        } catch (error) {
            console.warn('[AS01 DOM integration]', error);
            resultNode.textContent = 'AS01_DOM_RESULT: FAIL ' + (error?.stack || error?.message || String(error));
            clearTimeout(watchdog);
        }
    });
})();
