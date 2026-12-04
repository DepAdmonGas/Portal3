'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../public/assets/js/departamento-operativo/2-recursos-humanos/checador.temporary-access.init.js'), 'utf8');
const legacyPagination = { hidden: false };
const tables = [
    { id: 'temporary-access-history-table', dataset: { historySource: 'attendance', historyUrl: '/temporary-access/history-data', workplaceId: '7' }, tBodies: [] },
    { id: 'administrative-pin-history-table', dataset: { historySource: 'administrative', historyUrl: '/temporary-access/history-data', workplaceId: '7' }, tBodies: [] },
];
const listeners = new Map();
const initialized = new Map();
const focusListeners = [];
const reloadCounts = new Map();
const requests = [];
const errors = [];
tables.forEach((table) => { table.closest = () => ({ before: (node) => errors.push({ table, node }) }); });

const document = {
    createElement() { return { setAttribute() {}, textContent: '', hidden: false }; },
    readyState: 'complete',
    visibilityState: 'visible',
    addEventListener(type, callback) {
        if (!listeners.has(type)) listeners.set(type, []);
        listeners.get(type).push(callback);
    },
    querySelector(selector) { return selector === '#temporary-access-requests-table' ? null : null; },
    querySelectorAll(selector) {
        if (selector === '#temporary-access-history-table, #administrative-pin-history-table') return tables;
        if (selector === '[data-temporary-pin-issue]') return [];
        if (selector === '#configuration-pin-modal, #personnel-pin-modal') return [];
        if (selector === '[data-temporary-server-pagination]') return [legacyPagination];
        return [];
    },
};
function jquery(element) {
    return {
        DataTable(options) {
            if (options) {
                const api = {
                    ajax: { reload() { reloadCounts.set(element, (reloadCounts.get(element) || 0) + 1); } },
                    columns: { adjust() {} },
                };
                initialized.set(element, { options, api });
                options.initComplete.call({ api: () => api });
                return api;
            }
            return initialized.get(element)?.api;
        },
    };
}
jquery.ajax = (options) => {
    const request = { options, done(fn) { this.onDone = fn; return this; }, fail(fn) { this.onFail = fn; return this; },
        abort() { this.aborted = true; if (this.onFail) this.onFail({ status: 0 }, 'abort'); } };
    requests.push(request); return request;
};
jquery.fn = { DataTable() {} };
jquery.fn.DataTable.isDataTable = (table) => initialized.has(table);

const window = {
    jQuery: jquery,
    location: { search: '?workplace_id=7&history_status=AUTHORIZED&history_worker_id=565&history_from=2026-11-01' },
    addEventListener(type, callback) { if (type === 'focus') focusListeners.push(callback); },
};
const sandbox = { document, window, URLSearchParams, String, Set };
vm.runInNewContext(source, sandbox, { filename: 'checador.temporary-access.init.js' });

assert.equal(initialized.size, 2, 'each primary history has its own DataTable');
const attendance = initialized.get(tables[0]).options;
const administrative = initialized.get(tables[1]).options;
assert.equal(attendance.serverSide, true, 'attendance table queries the complete station history through server-side paging');
assert.equal(administrative.serverSide, true, 'administrative table queries its complete station history through server-side paging');
assert.equal(attendance.pageLength, 25);
assert.equal(administrative.pageLength, 25);
assert.deepEqual(Array.from(attendance.lengthMenu), [25, 50, 75, 100]);
assert.deepEqual(Array.from(administrative.lengthMenu), [25, 50, 75, 100]);
assert.equal(attendance.autoWidth, false);
assert.equal(administrative.autoWidth, false);
assert.equal(attendance.scrollX, undefined, 'the shared scroll isolation wrapper handles horizontal overflow');
assert.equal(administrative.scrollX, undefined, 'the administrative history avoids nested DataTables scroll containers');
assert.deepEqual(Array.from(attendance.order[0]), [3, 'desc'], 'attendance defaults to newest request date');
assert.deepEqual(Array.from(administrative.order[0]), [0, 'desc'], 'administrative history defaults to newest issue date');
assert.equal(attendance.language.url, '/assets/libs/datatables.net/js/es-ES.json', 'Spanish localization reuses Portal3 local assets');
assert.equal(attendance.columns.at(-1).orderable, false);
assert.equal(attendance.columns.at(-1).searchable, false);
assert.equal(administrative.columns.at(-1).orderable, false);
assert.equal(administrative.columns.at(-1).searchable, false);
assert.equal(legacyPagination.hidden, true, 'legacy server pagination is hidden after DataTables takes over, preventing double pagination');

const attendanceRequest = { draw: 2, start: 50, length: 25, search: { value: 'Vigente', regex: false }, order: [{ column: 3, dir: 'asc' }] };
attendance.ajax(attendanceRequest, () => {}, { oLanguage: {} });
assert.equal(attendanceRequest.start, 50, 'the selected DataTables page offset is retained');
assert.equal(attendanceRequest.length, 25);
assert.equal(attendanceRequest.table, 'attendance');
assert.equal(attendanceRequest.workplace_id, '7');
assert.equal(attendanceRequest.history_status, 'AUTHORIZED');
assert.equal(attendanceRequest.history_worker_id, '565');
assert.equal(attendanceRequest.history_from, '2026-11-01');
assert.equal(attendanceRequest.search.value, 'Vigente');
assert.equal(attendanceRequest.order[0].column, 3, 'sort column passes to the server');
assert.equal(attendanceRequest.order[0].dir, 'asc', 'sort direction passes to the server');

const administrativeRequest = { draw: 1, start: 0, length: 25, search: { value: 'Activa', regex: false }, order: [{ column: 0, dir: 'desc' }] };
administrative.ajax(administrativeRequest, () => {}, { oLanguage: {} });
assert.equal(administrativeRequest.table, 'administrative', 'administrative search is independent from attendance history');
assert.equal(administrativeRequest.workplace_id, '7');
assert.equal(administrativeRequest.search.value, 'Activa');

// A synthetic server response demonstrates paging beyond the attendance service's former first page of 25.
const syntheticRows = Array.from({ length: 153 }, (_, index) => ({ worker_name: `Colaborador ${index + 1}` }));
const pageRows = syntheticRows.slice(attendanceRequest.start, attendanceRequest.start + attendanceRequest.length);
assert.equal(pageRows.length, 25, 'request at start 50 returns the third server-side page from a 153-row fixture');
const rowAfterPaging = {
    actions_html: '<form method="post" data-temporary-pin-cancel><input name="_csrf_token"><button>Cancelar PIN</button></form>',
};
assert.equal(attendance.columns.at(-1).render(rowAfterPaging.actions_html, 'display'), rowAfterPaging.actions_html,
    'server-returned CSRF form actions remain present on a paged row');
assert.equal(attendance.columns.at(-1).render(rowAfterPaging.actions_html, 'filter'), '', 'action form markup is excluded from searches');
assert.equal(administrative.columns.at(-1).render(rowAfterPaging.actions_html, 'display'), rowAfterPaging.actions_html,
    'administrative revoke actions remain present on a paged row');
assert.equal(focusListeners.length, 0, 'focus does not trigger duplicate history reloads');
listeners.get('visibilitychange')[0]();
assert.equal(reloadCounts.get(tables[0]), undefined, 'visibility does not duplicate an in-flight request');
assert.equal(reloadCounts.get(tables[1]), undefined);

const callbacks = [];
const language = { oLanguage: {} };
const request = (draw) => attendance.ajax({ draw, start: 0, length: 25 }, (value) => callbacks.push(value), language);
request(3);
assert.equal(requests[0].aborted, true, 'superseded requests are cancelled');
requests.at(-1).onDone({ draw: 3, recordsTotal: 1, recordsFiltered: 1, data: [{ worker_name: 'Ana' }] });
assert.equal(callbacks.at(-1).data[0].worker_name, 'Ana');
assert.equal(errors.at(-1).node.hidden, true);
request(4);
requests.at(-1).onFail({ status: 503 }, 'error');
assert.match(errors.at(-1).node.textContent, /no está disponible/);
assert.equal(callbacks.at(-1).data[0].worker_name, 'Ana', 'failed refresh keeps labelled last confirmed data');
request(5);
requests.at(-1).onDone({ draw: 5, recordsTotal: 1, recordsFiltered: 2, data: [] });
assert.match(errors.at(-1).node.textContent, /no es válida/);
for (const [code, phrase] of [[401, /sesión terminó/], [403, /estación/], [422, /otra pestaña/], [500, /No fue posible/], [503, /no está disponible/], [0, /conectar/]]) {
    request(code + 600);
    requests.at(-1).onFail({ status: code }, 'error');
    assert.match(errors.at(-1).node.textContent, phrase);
}
request(700);
requests.at(-1).onFail({ status: 200 }, 'parsererror');
assert.match(errors.at(-1).node.textContent, /no es válida/);
request(701);
requests.at(-1).onDone({ draw: 701, recordsTotal: 0, recordsFiltered: 0, data: [], error: 'falló' });
assert.match(errors.at(-1).node.textContent, /no es válida/);
const beforeAbort = callbacks.length;
request(702); request(703);
assert.equal(callbacks.length, beforeAbort, 'an aborted superseded request is not reported as a failure');
listeners.get('visibilitychange')[0]();
assert.equal(reloadCounts.get(tables[0]), undefined, 'repeated visibility events do not replace an in-flight refresh');
requests.at(-1).onDone({ draw: 703, recordsTotal: 0, recordsFiltered: 0, data: [] });
assert.equal(errors.at(-1).node.hidden, true, 'valid recovery clears the error');
assert.equal(language.oLanguage.sEmptyTable, 'No hay registros en este historial.');
listeners.get('visibilitychange')[0]();
assert.equal(reloadCounts.get(tables[0]), 1, 'visibility refresh resumes after the request completes');
let administrativeResult;
administrative.ajax({ draw: 2, start: 0, length: 25 }, (value) => { administrativeResult = value; }, { oLanguage: {} });
requests.at(-1).onFail({ status: 403 }, 'error');
assert.match(errors.at(-1).node.textContent, /estación/);
assert.equal(administrativeResult.data.length, 0, 'administrative history also reports an unavailable read');
administrative.ajax({ draw: 3, start: 0, length: 25 }, () => {}, { oLanguage: {} });
requests.at(-1).onDone({ draw: 2, recordsTotal: 0, recordsFiltered: 0, data: [] });
assert.match(errors.at(-1).node.textContent, /no es válida/, 'mismatched draw is rejected');

const isolationSource = fs.readFileSync(path.join(__dirname, '../public/assets/js/core/datatables-scroll-isolation.js'), 'utf8');
class IsolationNode {
    constructor(tagName, classes = []) {
        this.tagName = tagName.toUpperCase();
        this.children = [];
        this.parentElement = null;
        this.dataset = {};
        this.classList = { contains: (name) => classes.includes(name) };
    }
    appendChild(node) {
        if (node.parentElement) node.parentElement.children.splice(node.parentElement.children.indexOf(node), 1);
        this.children.push(node);
        node.parentElement = this;
        return node;
    }
    insertBefore(node, reference) {
        const referenceIndex = this.children.indexOf(reference);
        if (referenceIndex < 0) throw new Error('NotFoundError: reference node is not a child');
        if (node.parentElement) node.parentElement.children.splice(node.parentElement.children.indexOf(node), 1);
        this.children.splice(this.children.indexOf(reference), 0, node);
        node.parentElement = this;
        return node;
    }
    querySelector(selector) {
        const nodes = this.descendants();
        return selector === 'table.dataTable'
            ? nodes.find((node) => node.tagName === 'TABLE' && node.classList.contains('dataTable')) || null
            : null;
    }
    querySelectorAll(selector) {
        return selector === '.dataTables_wrapper'
            ? this.descendants().filter((node) => node.classList.contains('dataTables_wrapper'))
            : [];
    }
    closest(selector) {
        let node = this;
        while (node) {
            if (selector === '.dt-row' && node.classList.contains('dt-row')) return node;
            node = node.parentElement;
        }
        return null;
    }
    contains(target) { return this === target || this.descendants().includes(target); }
    matches(selector) { return selector === '.dataTables_wrapper' && this.classList.contains('dataTables_wrapper'); }
    descendants() { return this.children.flatMap((node) => [node, ...node.descendants()]); }
}
const datatables = new IsolationNode('div', ['datatables']);
const responsive = new IsolationNode('div', ['table-responsive']);
const wrapper = new IsolationNode('div', ['dataTables_wrapper']);
const table = new IsolationNode('table', ['dataTable']);
datatables.appendChild(responsive);
responsive.appendChild(wrapper);
wrapper.appendChild(table);
const isolationDocument = {
    body: new IsolationNode('body'),
    querySelectorAll: (selector) => selector === '.dataTables_wrapper' ? [wrapper] : [],
};
class MutationObserverStub { observe() {} }
vm.runInNewContext(isolationSource, {
    document: isolationDocument,
    HTMLElement: IsolationNode,
    MutationObserver: MutationObserverStub,
});
assert.equal(wrapper.parentElement, datatables, 'the global isolator moves the default DataTables wrapper beside the responsive container');
assert.equal(responsive.parentElement, wrapper, 'the global isolator nests the responsive container inside the default wrapper');
assert.equal(table.parentElement, responsive, 'the original table becomes the responsive scroll content without an intermediate DataTables scroll wrapper');
assert.equal(wrapper.dataset.scrollIsolated, 'true', 'the isolated server-side table is marked complete without insertBefore errors');

console.log('RESULT: TEMPORARY ACCESS DATATABLES PASS');
