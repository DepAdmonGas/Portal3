'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../public/assets/js/departamento-operativo/2-recursos-humanos/checador.temporary-access.init.js'), 'utf8');
const UUIDS = [
    '11111111-2222-4333-8444-555555555555',
    '22222222-3333-4333-8444-555555555555',
    '33333333-4444-4333-8444-555555555555',
];

class FakeEvent {
    constructor(type, options = {}) { this.type = type; this.bubbles = options.bubbles === true; this.defaultPrevented = false; }
    preventDefault() { this.defaultPrevented = true; }
}

class FakeClassList {
    constructor() { this.values = new Set(); }
    add(...values) { values.forEach((value) => this.values.add(value)); }
    remove(...values) { values.forEach((value) => this.values.delete(value)); }
    contains(value) { return this.values.has(value); }
}

class FakeElement {
    constructor() {
        this.listeners = new Map();
        this.jqueryListeners = new Map();
        this.dataset = {};
        this.classList = new FakeClassList();
        this.textContent = '';
        this.innerHTML = '';
        this.disabled = false;
    }
    addEventListener(type, callback) {
        if (!this.listeners.has(type)) this.listeners.set(type, []);
        this.listeners.get(type).push(callback);
    }
    dispatchEvent(event) {
        event.target ||= this;
        event.currentTarget = this;
        for (const callback of this.listeners.get(event.type) || []) callback.call(this, event);
        return !event.defaultPrevented;
    }
    querySelector() { return null; }
    querySelectorAll() { return []; }
}

class FakeOption {
    constructor(text, value) { this.textContent = text; this.value = String(value); this.dataset = {}; this.selected = false; }
}

class FakeSelect extends FakeElement {
    constructor(options = []) {
        super();
        this.options = options;
        this._value = '';
        this.required = false;
        this.name = '';
        this.options.forEach((option) => { if (option.selected) this._value = option.value; });
    }
    get value() { return this._value; }
    set value(value) { this._value = String(value ?? ''); this.options.forEach((option) => { option.selected = option.value === this._value; }); }
    get selectedOptions() { return this.options.filter((option) => option.selected); }
    add(option) { this.options.push(option); }
    replaceChildren(...options) { this.options = options; this.value = ''; }
}

class FakeFormData {
    constructor(form) {
        this.values = new Map([
            ['request_uuid', form.requestUuidField.value],
            ['candidate', form.candidatePair.value],
            ['reason', form.reasonSelect.value],
        ]);
    }
    get(name) { return this.values.get(name) ?? null; }
}

function createHarness() {
    let uuidIndex = 1;
    const modal = new FakeElement();
    modal.id = 'personnel-pin-modal';
    modal.classList.add('show');

    const workerOptionOne = new FakeOption('Ana Gómez', '566');
    workerOptionOne.dataset.authorizedDevices = JSON.stringify([{ device_id: 19, device_name: 'Lector Centro' }]);
    const workerOptionMany = new FakeOption('Zoé López', '565');
    workerOptionMany.dataset.authorizedDevices = JSON.stringify([
        { device_id: 17, device_name: 'Lector Interlomas' },
        { device_id: 18, device_name: 'Lector Satélite' },
    ]);
    const workerSelect = new FakeSelect([new FakeOption('Buscar colaborador', ''), workerOptionOne, workerOptionMany]);
    const deviceSelect = new FakeSelect();
    const deviceField = new FakeElement();
    deviceField.hidden = true;
    const candidatePair = new FakeElement();
    candidatePair.value = '';
    const initialReasonOption = new FakeOption('Huella no reconocida', 'FINGERPRINT_NOT_RECOGNIZED');
    initialReasonOption.selected = true;
    const reasonSelect = new FakeSelect([
        initialReasonOption,
        new FakeOption('Otro', 'OTHER'),
    ]);
    reasonSelect.name = 'reason';

    const button = new FakeElement();
    button.type = 'submit';
    button.textContent = 'Generar PIN';
    const pin = new FakeElement();
    const message = new FakeElement();
    const expiry = new FakeElement();
    const result = new FakeElement();
    result.classList.add('d-none');
    result.querySelector = (selector) => ({
        '[data-one-time-pin]': pin,
        '[data-direct-message]': message,
        '[data-direct-expiry]': expiry,
    })[selector] || null;

    const requestUuidField = { value: UUIDS[0] };
    const form = new FakeElement();
    form.id = 'temporary-direct-form';
    form.action = '/temporary-access/generate';
    form.dataset.temporaryHistoryUrl = '?workplace_id=1';
    form.requestUuidField = requestUuidField;
    form.candidatePair = candidatePair;
    form.reasonSelect = reasonSelect;
    form.closest = () => modal;
    form.querySelector = (selector) => ({
        'button[type="submit"]': button,
        '[data-temporary-pin-result]': result,
        '[data-temporary-worker-select]': workerSelect,
        '[data-temporary-device-select]': deviceSelect,
        '[data-temporary-device-field]': deviceField,
        '[data-temporary-candidate-pair]': candidatePair,
        '[name="reason"]': reasonSelect,
        '[name="request_uuid"]': requestUuidField,
    })[selector] || null;
    form.querySelectorAll = (selector) => selector === 'select' ? [workerSelect, deviceSelect, reasonSelect] : [];

    const historyRegion = new FakeElement();
    historyRegion.innerHTML = 'historial anterior';
    modal.querySelectorAll = (selector) => selector.includes('data-temporary-pin-select2') ? [workerSelect] : [];
    const documentListeners = new Map();
    const document = {
        readyState: 'loading',
        addEventListener(type, callback) {
            if (!documentListeners.has(type)) documentListeners.set(type, []);
            documentListeners.get(type).push(callback);
        },
        querySelector(selector) {
            if (selector === '#temporary-access-requests-table') return null;
            if (selector === '#temporary-access-history-region') return historyRegion;
            return null;
        },
        querySelectorAll(selector) {
            if (selector === '[data-temporary-pin-issue]') return [form];
            if (selector === '#configuration-pin-modal, #personnel-pin-modal') return [modal];
            return [];
        },
    };

    const select2Calls = [];
    function jquery(element) {
        return {
            element,
            hasClass(name) { return name === 'select2-hidden-accessible' && element.select2Initialized === true; },
            select2(argument) {
                if (argument === 'destroy') element.select2Initialized = false;
                else { element.select2Initialized = true; element.select2Options = argument; select2Calls.push({ element, options: argument }); }
                return this;
            },
            next() { return { css() { return this; } }; },
            on(events, callback) {
                for (const eventName of events.split(/\s+/)) {
                    const type = eventName.split('.')[0];
                    if (!element.jqueryListeners.has(type)) element.jqueryListeners.set(type, []);
                    element.jqueryListeners.get(type).push(callback);
                }
                return this;
            },
        };
    }
    jquery.fn = { select2() {} };

    const requests = [];
    const historyRequests = [];
    let nextResponse = { status: 503, payload: { ok: false, message: 'La emisión no se pudo confirmar.' } };
    const fetch = async (url, options) => {
        if (options.method === 'GET') {
            historyRequests.push({ url, options });
            return { ok: true, text: async () => '<section id="temporary-access-history-region"><table>actualizado</table></section>' };
        }
        requests.push(options.body);
        const response = nextResponse;
        return { status: response.status, json: async () => response.payload };
    };
    const window = {
        jQuery: jquery,
        fetch,
        crypto: { randomUUID: () => UUIDS[uuidIndex++] },
        setTimeout() { return 1; },
        clearTimeout() {},
        addEventListener() {},
    };
    class FakeDOMParser {
        parseFromString() { return { querySelector: () => ({ innerHTML: 'historial actualizado' }) }; }
    }
    const sandbox = {
        document,
        window,
        Event: FakeEvent,
        Option: FakeOption,
        FormData: FakeFormData,
        DOMParser: FakeDOMParser,
        fetch,
        Date,
        Number,
        String,
        JSON,
        Math,
        Uint8Array,
        navigator: {},
        setTimeout: window.setTimeout,
        clearTimeout: window.clearTimeout,
    };
    vm.runInNewContext(source, sandbox, { filename: 'checador.temporary-access.init.js' });
    for (const callback of documentListeners.get('DOMContentLoaded') || []) callback();
    modal.dispatchEvent(new FakeEvent('shown.bs.modal'));

    return {
        modal, form, workerSelect, deviceSelect, deviceField, candidatePair, reasonSelect,
        requestUuidField, button, result, pin, message, expiry, historyRegion,
        select2Calls, requests, historyRequests,
        dispatchSelect2(type, id = '') {
            const event = { type, target: workerSelect, params: { data: { id: String(id) } } };
            for (const callback of workerSelect.jqueryListeners.get(type) || []) callback(event);
        },
        setNextResponse(response) { nextResponse = response; },
        successResponse(body, pinValue = '654321') {
            return {
                status: 201,
                payload: {
                    ok: true,
                    worker_name: 'Colaborador',
                    data: {
                        request_uuid: body.get('request_uuid'),
                        temporary_pin: pinValue,
                        pin_expires_at_utc: new Date(Date.now() + 300000).toISOString().slice(0, 19).replace('T', ' '),
                    },
                },
            };
        },
        async selectDirectWorker(id, deviceId = null) {
            workerSelect.value = id;
            this.dispatchSelect2('select2:select', id);
            if (deviceId !== null) {
                deviceSelect.value = String(deviceId);
                deviceSelect.dispatchEvent(new FakeEvent('change'));
            }
            reasonSelect.value = 'OTHER';
            reasonSelect.dispatchEvent(new FakeEvent('change'));
        },
        submitHandler() { return form.listeners.get('submit')[0]; },
        closeModal() {
            modal.dispatchEvent(new FakeEvent('hide.bs.modal'));
            modal.classList.remove('show');
            modal.dispatchEvent(new FakeEvent('hidden.bs.modal'));
        },
        openModal() {
            modal.classList.add('show');
            modal.dispatchEvent(new FakeEvent('shown.bs.modal'));
        },
    };
}

async function main() {
    const harness = createHarness();
    assert.equal(harness.select2Calls.length, 1, 'Select2 initializes on the personnel modal');
    assert.equal(harness.select2Calls[0].options.dropdownParent.element, harness.modal, 'Select2 dropdown stays inside the modal');
    assert.equal(harness.button.disabled, true, 'generation begins disabled until the reason and collaborator are selected');

    harness.reasonSelect.value = 'OTHER';
    harness.reasonSelect.dispatchEvent(new FakeEvent('change'));
    assert.equal(harness.button.disabled, true, 'reason alone does not enable generation');
    await harness.selectDirectWorker('566');
    assert.equal(harness.candidatePair.value, '566:19', 'worker id and single authorized device form the internal candidate pair');
    assert.equal(harness.deviceSelect.value, '19', 'single authorized device is selected internally');
    assert.equal(harness.button.disabled, false, 'valid worker and reason enable PIN generation after Select2 selection');
    console.log('PASS Select2 selection updates worker and single-device IDs and enables generation only with a reason');

    await harness.selectDirectWorker('565');
    assert.equal(harness.deviceField.hidden, false, 'multiple authorized devices require the independent device field');
    assert.equal(harness.deviceSelect.required, true, 'device choice is required when more than one device is authorized');
    assert.equal(harness.candidatePair.value, '', 'no candidate pair is created until one of multiple devices is selected');
    assert.equal(harness.button.disabled, true, 'worker plus reason alone cannot bypass a required device choice');
    harness.deviceSelect.value = '17';
    harness.deviceSelect.dispatchEvent(new FakeEvent('change'));
    assert.equal(harness.candidatePair.value, '565:17', 'explicit authorized device completes the internal candidate pair');
    assert.equal(harness.button.disabled, false, 'valid worker, device, and reason enable generation');
    console.log('PASS multiple-device selection remains required and cannot be bypassed');

    harness.workerSelect.value = '';
    harness.dispatchSelect2('select2:clear');
    assert.equal(harness.candidatePair.value, '', 'clearing the Select2 collaborator clears the internal pair');
    assert.equal(harness.button.disabled, true, 'clearing the collaborator disables generation again');

    // Successful issue, close, reopen, and second issue without a page reload.
    await harness.selectDirectWorker('566');
    const firstUuid = harness.requestUuidField.value;
    const firstSubmit = harness.submitHandler();
    harness.setNextResponse(harness.successResponse(new FakeFormData(harness.form), '123456'));
    await firstSubmit.call(harness.form, new FakeEvent('submit'));
    assert.equal(harness.pin.textContent, '123456', 'confirmed successful response displays the one-time PIN');
    assert.equal(harness.historyRegion.innerHTML, 'historial actualizado', 'successful issuance refreshes persisted history in the background');
    assert.equal(harness.historyRequests.length, 1, 'successful issuance performs one same-origin history read');
    assert.equal(harness.historyRequests[0].options.credentials, 'same-origin', 'automatic history read stays within the Portal3 session');
    assert.equal(harness.pin.textContent, '123456', 'history refresh does not hide the PIN before the operator closes the modal');

    harness.closeModal();
    assert.equal(harness.pin.textContent, '', 'closing after successful display clears the prior PIN');
    assert.equal(harness.message.textContent, '', 'closing after successful display clears the prior success message');
    assert.equal(harness.requestUuidField.value, UUIDS[1], 'confirmed prior issue receives a fresh idempotency UUID for the next request');
    assert.equal(harness.workerSelect.value, '', 'closing after success resets the collaborator Select2 value');
    assert.equal(harness.candidatePair.value, '', 'closing after success clears the internal candidate pair');
    assert.equal(harness.reasonSelect.value, 'FINGERPRINT_NOT_RECOGNIZED', 'closing after success restores the form default reason');
    assert.equal(harness.button.disabled, true, 'new request remains disabled until a new valid selection');
    assert.equal(harness.workerSelect.disabled, false, 'confirmed completion releases the prior submit lock');

    harness.openModal();
    assert.equal(harness.select2Calls.length, 2, 'Select2 is initialized again when the Bootstrap 5 modal is shown');
    await harness.selectDirectWorker('565', '17');
    assert.equal(harness.button.disabled, false, 'reopened Select2 enables the next valid collaborator and device');
    const secondUuid = harness.requestUuidField.value;
    assert.notEqual(secondUuid, firstUuid, 'next legitimate request uses a different idempotency UUID');
    const secondSubmit = harness.submitHandler();
    harness.setNextResponse(harness.successResponse(new FakeFormData(harness.form), '654321'));
    await secondSubmit.call(harness.form, new FakeEvent('submit'));
    assert.equal(harness.requests.length, 2, 'second issuance succeeds without reloading the page');
    assert.equal(harness.requests[0].get('request_uuid'), firstUuid, 'first request is sent with its original idempotency UUID');
    assert.equal(harness.requests[1].get('request_uuid'), secondUuid, 'second request is sent with a new idempotency UUID');
    assert.equal(harness.requests[1].get('candidate'), '565:17', 'second request carries the other collaborator and authorized device');
    assert.equal(harness.pin.textContent, '654321', 'second confirmed PIN is displayed');
    console.log('PASS confirmed issue, close/reopen reset, and a second distinct issue without F5');

    // An uncertain result keeps its UUID/body across close and reopen; only confirmed recovery rotates it.
    const uncertain = createHarness();
    await uncertain.selectDirectWorker('566');
    const uncertainUuid = uncertain.requestUuidField.value;
    const retryHandler = uncertain.submitHandler();
    await retryHandler.call(uncertain.form, new FakeEvent('submit'));
    assert.equal(uncertain.button.disabled, false, 'uncertain response permits same-request recovery');
    const originalBody = uncertain.requests[0];
    assert.equal(originalBody.get('request_uuid'), uncertainUuid, 'uncertain first attempt uses the current idempotency UUID');
    assert.equal(uncertain.workerSelect.disabled, true, 'uncertain request keeps the selected collaborator locked');
    uncertain.closeModal();
    uncertain.openModal();
    assert.equal(uncertain.requestUuidField.value, uncertainUuid, 'closing and reopening after uncertainty preserves the original UUID');
    assert.equal(uncertain.candidatePair.value, '566:19', 'closing and reopening after uncertainty preserves the original target');
    assert.equal(uncertain.workerSelect.disabled, true, 'uncertain recovery cannot switch collaborator to create a duplicate authorization');
    uncertain.setNextResponse(uncertain.successResponse(originalBody, '777777'));
    await retryHandler.call(uncertain.form, new FakeEvent('submit'));
    assert.equal(uncertain.requests.length, 2, 'recovery submits one second attempt');
    assert.equal(uncertain.requests[1], originalBody, 'uncertain retry reuses the exact original body');
    assert.equal(uncertain.requests[1].get('request_uuid'), uncertainUuid, 'uncertain retry retains the original idempotency UUID');
    assert.equal(uncertain.pin.textContent, '', 'PIN is not exposed after its uncertain request was closed');
    assert.equal(uncertain.requestUuidField.value, UUIDS[1], 'only after confirmed recovery does the form prepare a fresh request UUID');
    assert.equal(uncertain.button.disabled, true, 'a fresh request stays disabled until a new collaborator is selected');
    console.log('PASS uncertain close/reopen preserves same-key recovery and rotates only after confirmed completion');
}

main().catch((error) => {
    console.error(error);
    process.exitCode = 1;
});
