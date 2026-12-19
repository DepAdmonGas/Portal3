'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

function element(value = '') {
    return { value, handlers: {}, addEventListener(name, fn) { this.handlers[name] = fn; } };
}

(async function () {
    const worker = element('23');
    const start = element('2026-11-19');
    const end = element('2026-11-19');
    const notice = { textContent: '' };
    const submit = { disabled: true };
    const modal = element();
    const form = {
        dataset: { m06DeadlineUrl: '/incidencias/data', m06CreateReady: '1' },
        elements: { worker_id: worker, start_date: start, end_date: end, workplace_id: element('1'), _csrf_token: element('test-token') },
        querySelector(selector) { return selector === '[data-m06-deadline]' ? notice : submit; },
        closest() { return modal; }
    };
    const document = {
        readyState: 'complete', addEventListener() {},
        querySelector(selector) { return selector === '[data-m06-create-form]' ? form : null; },
        querySelectorAll() { return []; }
    };
    const pending = [];
    const window = { axios: { post(url, body, options) {
        assert.equal(url, '/incidencias/data');
        assert.equal(options.headers['X-CSRF-TOKEN'], 'test-token');
        return new Promise((resolve, reject) => pending.push({ body, resolve, reject }));
    } } };
    vm.runInNewContext(fs.readFileSync('public/assets/js/departamento-operativo/2-recursos-humanos/checador.incidences.datatable.init.js', 'utf8'), { document, window });

    modal.handlers['shown.bs.modal']();
    assert.equal(submit.disabled, true);
    pending.shift().resolve({ data: { success: true, deadline_date: '2026-11-26', expired: false } });
    await new Promise(resolve => setImmediate(resolve));
    assert.match(notice.textContent, /26\/11\/2026.*Dentro del plazo/);
    assert.equal(submit.disabled, false);

    end.value = '2026-11-20';
    end.handlers.input();
    assert.equal(submit.disabled, true);
    end.value = '2026-11-21';
    end.handlers.input();
    const stale = pending.shift();
    const current = pending.shift();
    current.resolve({ data: { success: true, deadline_date: '2026-11-28', expired: true } });
    await new Promise(resolve => setImmediate(resolve));
    stale.resolve({ data: { success: true, deadline_date: '2026-11-27', expired: false } });
    await new Promise(resolve => setImmediate(resolve));
    assert.match(notice.textContent, /Plazo vencido/);
    assert.equal(submit.disabled, true);

    worker.value = '41';
    worker.handlers.change();
    pending.shift().reject({ response: { data: { message: 'Sin autorización para el periodo.' } } });
    await new Promise(resolve => setImmediate(resolve));
    assert.match(notice.textContent, /Sin autorización/);
    assert.equal(submit.disabled, true);
    console.log('M06_DEADLINE_UI: PASS — decisión del servidor, cambios, respuestas obsoletas y error');
})().catch(error => { console.error(error); process.exitCode = 1; });
