'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../public/assets/js/departamento-operativo/2-recursos-humanos/checador.temporary-access.init.js'), 'utf8');

class FakeEvent {
    constructor(type, options = {}) {
        this.type = type;
        this.bubbles = options.bubbles === true;
        this.defaultPrevented = false;
    }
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
    constructor(text, value) {
        this.textContent = text;
        this.value = String(value);
        this.dataset = {};
        this.selected = false;
    }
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
    set value(value) {
        this._value = String(value ?? '');
        this.options.forEach((option) => { option.selected = option.value === this._value; });
    }
    get selectedOptions() { return this.options.filter((option) => option.selected); }
    add(option) { this.options.push(option); }
    replaceChildren(...options) {
        this.options = options;
        this.value = '';
    }
}

class FakeFormData {
    constructor(form) {
        this.values = new Map([
            ['request_uuid', form.requestUuid],
            ['candidate', form.candidatePair.value],
            ['reason', form.reasonSelect.value],
        ]);
    }
    get(name) { return this.values.get(name) ?? null; }
}

function createHarness() {
    const modal = new FakeElement();
    modal.id = 'personnel-pin-modal';
    modal.classList.add('show');
    modal.querySelectorAll = (selector) => selector === '[data-temporary-pin-select2]' ? [workerSelect] : [];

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
    const reasonSelect = new FakeSelect([new FakeOption('Otro', 'OTHER')]);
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

    const form = new FakeElement();
    form.action = '/temporary-access/generate';
    form.requestUuid = '11111111-2222-4333-8444-555555555555';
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
    })[selector] || null;
    form.querySelectorAll = (selector) => selector === 'select' ? [workerSelect, deviceSelect, reasonSelect] : [];

    const documentListeners = new Map();
    const document = {
        readyState: 'loading',
        addEventListener(type, callback) {
            if (!documentListeners.has(type)) documentListeners.set(type, []);
            documentListeners.get(type).push(callback);
        },
        querySelector(selector) { return selector === '#temporary-access-requests-table' ? null : null; },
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
                else {
                    element.select2Initialized = true;
                    element.select2Options = argument;
                    select2Calls.push({ element, options: argument });
                }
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
    let nextResponse = { status: 503, payload: { ok: false, message: 'La emisión no se pudo confirmar.' } };
    const fetch = async (_url, options) => {
        requests.push(options.body);
        const response = nextResponse;
        return { status: response.status, json: async () => response.payload };
    };
    const window = {
        jQuery: jquery,
        fetch,
        setTimeout() { return 1; },
        clearTimeout() {},
        addEventListener() {},
    };
    const sandbox = {
        document,
        window,
        Event: FakeEvent,
        Option: FakeOption,
        FormData: FakeFormData,
        fetch,
        Date,
        Number,
        String,
        JSON,
        Math,
        navigator: {},
        setTimeout: window.setTimeout,
        clearTimeout: window.clearTimeout,
    };
    vm.runInNewContext(source, sandbox, { filename: 'checador.temporary-access.init.js' });
    for (const callback of documentListeners.get('DOMContentLoaded') || []) callback();
    modal.dispatchEvent(new FakeEvent('shown.bs.modal'));

    return {
        modal, form, workerSelect, deviceSelect, deviceField, candidatePair, reasonSelect, button, result, message,
        select2Calls, requests,
        dispatchSelect2(type, id = '') {
            const event = { type, target: workerSelect, params: { data: { id: String(id) } } };
            for (const callback of workerSelect.jqueryListeners.get(type) || []) callback(event);
        },
        setNextResponse(response) { nextResponse = response; },
        submitHandler() { return form.listeners.get('submit')[0]; },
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

    // Select2 changes the underlying value and emits its jQuery event. This deliberately
    // does not dispatch a browser-native change event, matching the event bridge used by M03.
    harness.workerSelect.value = '566';
    harness.dispatchSelect2('select2:select', '566');
    assert.equal(harness.candidatePair.value, '566:19', 'worker id and single authorized device form the internal candidate pair');
    assert.equal(harness.deviceSelect.value, '19', 'single authorized device is selected internally');
    assert.equal(harness.button.disabled, false, 'valid worker and reason enable PIN generation after Select2 selection');
    console.log('PASS Select2 selection updates worker and single-device IDs and enables the button only with a reason');

    harness.workerSelect.value = '565';
    harness.dispatchSelect2('select2:select', '565');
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

    harness.workerSelect.value = '566';
    harness.dispatchSelect2('select2:select', '566');
    const submit = harness.submitHandler();
    await submit.call(harness.form, new FakeEvent('submit'));
    assert.equal(harness.button.disabled, false, 'API error unlocks a safe retry');
    assert.match(harness.message.textContent, /historial/i, 'uncertain API result directs the operator to confirm through history');
    const retryRequest = harness.requests[0];
    assert.equal(retryRequest.get('candidate'), '566:19', 'request body contains the worker-device pair');
    assert.equal(retryRequest.get('request_uuid'), '11111111-2222-4333-8444-555555555555', 'first attempt uses the stable idempotency key');

    harness.setNextResponse({ status: 503, payload: { ok: false, message: 'La emisión sigue sin confirmarse.' } });
    await submit.call(harness.form, new FakeEvent('submit'));
    assert.equal(harness.requests.length, 2, 'retry sends the same idempotent request again');
    assert.equal(harness.requests[1], retryRequest, 'retry reuses the exact captured request body');
    assert.equal(harness.requests[1].get('request_uuid'), retryRequest.get('request_uuid'), 'retry retains the original idempotency key');
    assert.equal(harness.button.disabled, false, 'a repeated API error still permits a safe same-key retry');
    assert.match(harness.message.textContent, /historial/i, 'repeated uncertainty continues to direct the operator to history');
    console.log('PASS API errors allow same-key, same-body recovery without fabricating a successful PIN');
}

main().catch((error) => {
    console.error(error);
    process.exitCode = 1;
});
