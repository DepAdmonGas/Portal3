'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const sourcePath = __dirname + '/../public/assets/js/departamento-operativo/2-recursos-humanos/checador.weekly-attendance.init.js';
let alpineInit;
let factory;
const requests = [];
const modal = { show() {} };
const document = {
    addEventListener(name, callback) { if (name === 'alpine:init') alpineInit = callback; },
    querySelector() { return { getAttribute: () => 'test-csrf' }; },
    getElementById() { return null; },
};
const window = {
    axios: {
        post(url, payload) {
            return new Promise((resolve, reject) => requests.push({ url, payload, resolve, reject }));
        },
    },
    bootstrap: { Modal: { getOrCreateInstance: () => modal } },
};
const context = { document, window, Intl, Date, Number, String, Array, Object, URLSearchParams, console };
vm.runInNewContext(fs.readFileSync(sourcePath, 'utf8'), context, { filename: sourcePath });
context.Alpine = { data(name, callback) { assert.equal(name, 'as01WeeklyAttendance'); factory = callback; } };
alpineInit();

function createComponent() {
    const component = factory();
    component.root = { dataset: { detailUrl: '/weekly/detail' } };
    component.weekStart = '2026-12-07';
    component.workplaceId = 1;
    return component;
}

function dateInLocalZone() {
    const parts = Object.fromEntries(new Intl.DateTimeFormat('en-CA', {
        year: 'numeric', month: '2-digit', day: '2-digit',
    }).formatToParts(new Date()).map((part) => [part.type, part.value]));
    return `${parts.year}-${parts.month}-${parts.day}`;
}

function response(workerId, date, overrides = {}) {
    return {
        worker_id: workerId,
        workplace_id: 1,
        worker_name: `Colaborador ${workerId}`,
        workplace_name: 'Interlomas',
        date,
        schedule: { nombre: 'Turno', estado_jornada: 'SCHEDULED', horario_local: { segmentos: [
            { tipo_segmento: 'WORK', hora_inicio_local: '14:00', hora_fin_local: '20:00' },
        ] } },
        schedule_error: '',
        times: {},
        attendance_status: 'incomplete',
        confirmed_seconds: null,
        authorized_lateness: false,
        automatic_lateness: { status: 'PROVISIONAL', provisional_indicator: 'POSIBLE_RETARDO' },
        administrative_evaluation: null,
        incidence_reason_status: 'ready',
        incidence_reasons: [],
        incidences: [],
        ...overrides,
    };
}

async function load(component, workerId, date, payload) {
    const index = requests.length;
    const pending = component.loadDetail(workerId, date);
    requests[index].resolve({ data: { success: true, data: payload } });
    await pending;
    return component.detail;
}

async function run() {
    const currentHeaderClasses = new Set();
    const oldHeaderClasses = new Set();
    const makeHeader = (date, classSet) => ({
        dataset: { weeklyDate: date },
        classList: { toggle(name, enabled) { enabled ? classSet.add(name) : classSet.delete(name); } },
        attributes: {},
        setAttribute(name, value) { this.attributes[name] = value; },
        removeAttribute(name) { delete this.attributes[name]; },
    });
    const highlight = createComponent();
    const today = dateInLocalZone();
    const todayHeader = makeHeader(today, currentHeaderClasses);
    const oldHeader = makeHeader('2026-01-01', oldHeaderClasses);
    highlight.$root = {
        dataset: { weekStart: '2026-12-07', workplaceId: '1' },
        querySelector() { return null; },
        querySelectorAll() { return [todayHeader, oldHeader]; },
    };
    highlight.init();
    assert.equal(currentHeaderClasses.has('bg-primary-subtle'), true, 'current day header uses an existing subtle badge color');
    assert.equal(todayHeader.attributes['aria-current'], 'date');
    assert.equal(oldHeader.attributes['aria-current'], undefined, 'other dates are not marked current');

    const noIncidence = createComponent();
    let detail = await load(noIncidence, 565, '2026-12-07', response(565, '2026-12-07'));
    assert.equal(detail.authorizedLateness, false, 'no incidence cannot show authorization');
    assert.equal(detail.statusLabel, 'Resultado provisional', 'one provisional result badge is retained');
    assert.equal(detail.technicalLabel, 'Indicador técnico provisional: Posible retardo');
    assert.equal(detail.administrativeStatus, '', 'technical lateness is not mislabeled administrative');
    assert.equal('resultLabel' in detail, false, 'duplicate provisional result badge is removed');
    assert.equal(detail.dateLabel, '7 de diciembre de 2026', 'modal date is formatted naturally in Spanish');

    for (const status of ['PENDING_APPROVAL', 'REJECTED', 'REVOKED', 'UNKNOWN']) {
        const component = createComponent();
        detail = await load(component, 565, '2026-12-07', response(565, '2026-12-07', {
            incidences: [{ category: 'AUTHORIZED_LATENESS', current_status: status }],
        }));
        assert.equal(detail.authorizedLateness, false, `${status} cannot show authorization`);
        assert.equal(detail.m01Incidences.some((label) => label === 'Retardo autorizado'), false, `${status} is never relabeled authorized`);
    }

    const approved = createComponent();
    detail = await load(approved, 565, '2026-12-07', response(565, '2026-12-07', { authorized_lateness: true }));
    assert.equal(detail.authorizedLateness, true, 'only server-confirmed boolean authorization reaches the badge');
    const stringBoolean = createComponent();
    detail = await load(stringBoolean, 565, '2026-12-07', response(565, '2026-12-07', { authorized_lateness: 'true' }));
    assert.equal(detail.authorizedLateness, false, 'string booleans and unknown types fail closed');

    const future = createComponent();
    detail = await load(future, 566, '2026-12-08', response(566, '2026-12-08', {
        schedule: null, schedule_error: 'persisted_schedule_projection_unavailable', times: {}, authorized_lateness: null,
    }));
    assert.equal(detail.authorizedLateness, false, 'future date without an incidence cannot inherit an old authorization');
    assert.equal(detail.timesList.length, 0, 'unknown future schedule does not invent missing punches');
    assert.equal(detail.scheduleLabel, 'Horario no confirmado');

    const rest = createComponent();
    detail = await load(rest, 567, '2026-12-06', response(567, '2026-12-06', {
        schedule: { estado_jornada: 'DAY_OFF' }, attendance_status: 'day_off_recorded', confirmed_seconds: 0,
    }));
    assert.equal(detail.scheduleLabel, '', 'rest status is not repeated as a schedule caption');
    assert.equal(detail.timesList.length, 0, 'rest without punches has no empty punch rows');
    assert.equal(detail.statusLabel, 'Descanso confirmado');
    assert.equal(detail.confirmedHours, '', 'zero-work rest does not add an hours label');

    const oneSegment = createComponent();
    detail = await load(oneSegment, 565, '2026-12-07', response(565, '2026-12-07', {
        times: { 'ENTRY:1': { time: '14:43' } },
    }));
    assert.equal(detail.timesList.length, 2, 'single segment modal shows its two applicable slots');
    assert.equal(detail.timesList[1].label, 'Salida', 'single segment exit is not labeled meal exit');
    const twoSegments = createComponent();
    detail = await load(twoSegments, 565, '2026-12-07', response(565, '2026-12-07', {
        schedule: { nombre: 'Turno partido', estado_jornada: 'SCHEDULED', horario_local: { segmentos: [
            { tipo_segmento: 'WORK', hora_inicio_local: '08:00', hora_fin_local: '12:00' },
            { tipo_segmento: 'WORK', hora_inicio_local: '13:00', hora_fin_local: '17:00' },
        ] } },
    }));
    assert.equal(twoSegments.detail.timesList.length, 4, 'two segments retain four missing/observed punch slots');

    const reordered = createComponent();
    const firstIndex = requests.length;
    const firstRequest = reordered.loadDetail(565, '2026-12-07');
    const secondIndex = requests.length;
    const secondRequest = reordered.loadDetail(566, '2026-12-08');
    assert.equal(requests[firstIndex].payload.worker_id, 565);
    assert.equal(requests[secondIndex].payload.worker_id, 566);
    requests[secondIndex].resolve({ data: { success: true, data: response(566, '2026-12-08') } });
    await secondRequest;
    requests[firstIndex].resolve({ data: { success: true, data: response(565, '2026-12-07', { authorized_lateness: true }) } });
    await firstRequest;
    assert.equal(reordered.detail.worker_name, 'Colaborador 566', 'late first response cannot replace the latest worker/date');
    assert.equal(reordered.detail.authorizedLateness, false, 'late response cannot leak prior authorization');

    const mismatched = createComponent();
    const mismatchIndex = requests.length;
    const mismatchRequest = mismatched.loadDetail(565, '2026-12-07');
    requests[mismatchIndex].resolve({ data: { success: true, data: response(566, '2026-12-08', { authorized_lateness: true }) } });
    await mismatchRequest;
    assert.equal(mismatched.detail, null, 'mismatched worker/date response is rejected');
    assert.match(mismatched.detailError, /no corresponde/);

    console.log('AS01_MODAL_REGRESSION: 35 PASS / 0 FAIL');
}

run().catch((error) => {
    console.error(error);
    process.exitCode = 1;
});
