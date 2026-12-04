'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const source = fs.readFileSync(path.join(__dirname, '../public/assets/js/departamento-operativo/2-recursos-humanos/checador.temporary-access.init.js'), 'utf8');
const listeners = {};
const document = {
    readyState: 'complete', visibilityState: 'visible',
    addEventListener(type, listener) { listeners[type] = listener; },
    querySelector() { return null; }, querySelectorAll() { return []; },
    createElement() { return { remove() {} }; },
};
let resolveConfirmation;
let options;
const window = {
    location: { search: '?workplace_id=7&history_status=AUTHORIZED&history_worker_id=565&history_from=2026-11-01' },
    addEventListener() {}, alert() { throw new Error('unexpected error'); },
    Swal: { fire(value) { options = value; return new Promise((resolve) => { resolveConfirmation = resolve; }); } },
};
vm.runInNewContext(source, { window, document, URLSearchParams, Set, String });
function form() {
    const button = { disabled: false };
    return { dataset: {}, button, fields: [], submitted: 0,
        matches(selector) { return selector === 'form[data-temporary-pin-cancel]'; },
        querySelector() { return button; }, appendChild(input) { this.fields.push(input); },
        submit() { this.submitted++; },
    };
}
function submit(target) {
    const event = { target, prevented: false, preventDefault() { this.prevented = true; } };
    return [event, listeners.submit(event)];
}
(async () => {
    const dismissed = form();
    const [dismissEvent, dismissPromise] = submit(dismissed);
    assert.equal(dismissEvent.prevented, true);
    assert.equal(dismissed.button.disabled, true);
    assert.equal(options.title, '¿Deseas cancelar este PIN temporal?');
    assert.equal(options.text, 'El código dejará de estar disponible para registrar asistencia.');
    assert.equal(options.confirmButtonText, 'Cancelar PIN');
    assert.equal(options.cancelButtonText, 'Volver');
    resolveConfirmation({ isConfirmed: false }); await dismissPromise;
    assert.equal(dismissed.submitted, 0);
    assert.equal(dismissed.fields.length, 0);
    assert.equal(dismissed.button.disabled, false);
    const accepted = form();
    const [, acceptPromise] = submit(accepted);
    const [, duplicatePromise] = submit(accepted);
    await duplicatePromise;
    assert.equal(accepted.submitted, 0);
    assert.equal(accepted.fields.length, 0);
    resolveConfirmation({ isConfirmed: true }); await acceptPromise;
    assert.equal(accepted.submitted, 1);
    assert.equal(accepted.button.disabled, true);
    assert.deepEqual(accepted.fields.map(({ name, value }) => [name, value]), [
        ['confirm_action', '1'], ['history_status', 'AUTHORIZED'],
        ['history_worker_id', '565'], ['history_from', '2026-11-01'],
    ]);
    await submit(accepted)[1];
    assert.equal(accepted.submitted, 1, 'a second submit while navigating cannot duplicate the POST');
    console.log('PASS cancellation dialog: dismiss, explicit confirmation, filters and duplicate protection');
})().catch((error) => { console.error(error); process.exitCode = 1; });
