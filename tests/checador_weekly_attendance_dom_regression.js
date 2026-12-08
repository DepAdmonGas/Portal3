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

            check(component.weekStart === '2026-11-30', 'initial PHP response sets the first committed week');
            phase = 'weekly AJAX navigation and DataTables row updates';
            for (const week of ['2026-12-07', '2026-12-14', '2026-12-21']) {
                const navigation = component.navigateWeek(1);
                await navigation;
                check(component.weekStart === week, `next arrow requests exactly ${week} (actual ${component.weekStart}; ${component.error || 'no error'})`);
                check(root.querySelector('#weekly-start').value === week, 'date selector follows the committed week');
                check(root.querySelector('[data-weekly-context]').textContent.trim().startsWith(String(Number(week.slice(8, 10)))), 'period header follows the committed week');
                check(window.jQuery.fn.DataTable.isDataTable(tableNode), 'DataTables instance survives the week update');
                check(tableNode.tHead.rows[0].cells[1].dataset.weeklyDate === week, 'day columns match the committed Monday');
            }
            await component.navigateWeek(-1);
            check(component.weekStart === '2026-12-14', 'previous arrow subtracts exactly seven days');

            component.weekInput = '2026-12-09';
            await component.loadWeek();
            check(component.weekStart === '2026-12-07', 'manual Wednesday selection normalizes to Monday');
            component.weekInput = '2026-12-31';
            await component.loadWeek();
            check(component.weekStart === '2026-12-28', 'month boundary normalizes to its Monday');
            component.weekInput = '2027-01-01';
            await component.loadWeek();
            check(component.weekStart === '2026-12-28', 'year boundary normalizes to its Monday');

            component.weekInput = '2026-12-21';
            await component.loadWeek();
            for (let index = 0; index < 10; index += 1) {
                const next = expectedNext(component.weekStart);
                await component.navigateWeek(1);
                check(component.weekStart === next, `consecutive week navigation ${index + 1} advances by seven days`);
            }

            // A delayed earlier response is ignored after a newer request wins.
            phase = 'out-of-order weekly responses';
            window.__as01DeferredWeeks = true;
            component.weekInput = '2027-03-01';
            const earlier = component.loadWeek();
            const earlierRequest = window.__as01Requests.filter((item) => item.payload?.week_start === '2027-03-01').at(-1);
            component.weekInput = '2027-03-08';
            const later = component.loadWeek();
            const laterRequest = window.__as01Requests.filter((item) => item.payload?.week_start === '2027-03-08').at(-1);
            check(earlierRequest.signal.aborted, 'new request aborts the previous request signal');
            laterRequest.resolve({ data: window.AS01_DOM_FIXTURES.weeks['2027-03-08'] });
            await later;
            earlierRequest.resolve({ data: window.AS01_DOM_FIXTURES.weeks['2027-03-01'] });
            await earlier;
            window.__as01DeferredWeeks = false;
            check(component.weekStart === '2027-03-08', 'late response cannot replace the latest committed week');

            const stableRowCount = table.rows().count();
            component.weekInput = '2027-03-15';
            window.__as01FailNextWeek = true;
            await component.loadWeek();
            check(component.weekStart === '2027-03-08', 'failed request preserves the previous committed week');
            check(table.rows().count() === stableRowCount, 'failed request preserves the last valid table rows');
            check(component.error.includes('no disponible'), 'failed request reports a clear message');

            // Run server-generated detail JSON through Alpine and Bootstrap for both existing roles.
            phase = 'modal incidence evidence for puestos 6 and 13';
            component.weekInput = '2026-12-07';
            await component.loadWeek();
            window.__as01DetailScenario = 'active';
            window.__as01PositionId = 6;
            await component.loadDetail(101, '2026-12-07');
            await window.Alpine.nextTick();
            check(component.detail.authorizedLateness === true, 'valid active revision shows the authorized lateness badge');
            check(component.detail.incidences.some((item) => item.categoryLabel === 'Retardo autorizado' && item.revisionLabel === 'Revisión 2'), 'badge is backed by the same visible administrative revision');
            const authorizedBadge = Array.from(document.querySelectorAll('[data-weekly-detail-modal] .badge')).find((item) => item.textContent.trim() === 'Retardo autorizado');
            check(Boolean(authorizedBadge) && getComputedStyle(authorizedBadge).display !== 'none', `authorized badge is rendered and visible in the actual DOM (found=${Boolean(authorizedBadge)}, display=${authorizedBadge ? getComputedStyle(authorizedBadge).display : 'absent'})`);
            const resultSection = document.getElementById('as01-detail-result-heading')?.closest('section');
            check(resultSection?.querySelectorAll('.badge').length === 1, 'attendance result has one primary badge without a duplicate authorization badge');
            check(resultSection?.textContent.includes('Horas trabajadas') && resultSection?.textContent.includes('Estado de la jornada'), 'modal presents hours and journey confirmation in separate columns');
            check(!/Técnico:|Resultado técnico persistido|Indicador técnico provisional/.test(resultSection?.textContent || ''), 'technical processing text is absent from the operational result');
            check(component.detail.incidences[0]?.originalReason === 'Original' && component.detail.incidences[0]?.authorizationReason === 'Autorizada', 'original and effective authorization reasons remain separate in the modal data');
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
            check(component.detail.authorizedLateness === true && Array.from(document.querySelectorAll('[data-weekly-detail-modal] .badge')).some((item) => item.textContent.trim() === 'Retardo autorizado'), 'Dirección receives the same authorized active evidence as Encargado');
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

            check(window.location.search === '' && window.location.hash === '', 'week and station operations keep the URL free of query and hash');
            check(window.__as01HistoryChanges.length === 0, 'week and station operations do not modify browser history');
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
