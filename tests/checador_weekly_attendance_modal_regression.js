'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const sourcePath = __dirname + '/../public/assets/js/departamento-operativo/2-recursos-humanos/checador.weekly-attendance.init.js';
let alpineInit;
let factory;
const requests = [];
const modal = { show() {} };
const sessionStore = new Map();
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
    sessionStorage: {
        getItem(key) { return sessionStore.get(key) ?? null; },
        setItem(key, value) { sessionStore.set(key, String(value)); },
    },
    history: {
        state: null,
        replaceState(state) { this.state = state; },
        pushState(state) { this.state = state; },
    },
    location: { pathname: '/departamento-operativo/recursos-humanos/checador/asistencia-semanal' },
    addEventListener() {},
};
const context = { document, window, Intl, Date, Number, String, Array, Object, URLSearchParams, console };
vm.runInNewContext(fs.readFileSync(sourcePath, 'utf8'), context, { filename: sourcePath });
context.Alpine = { data(name, callback) { assert.equal(name, 'as01WeeklyAttendance'); factory = callback; } };
alpineInit();

function reactiveLikeAlpine(target, cache = new WeakMap()) {
    return new Proxy(target, {
        get(object, key, receiver) {
            const value = Reflect.get(object, key, receiver);
            if (!value || typeof value !== 'object') return value;
            if (!cache.has(value)) cache.set(value, reactiveLikeAlpine(value, cache));
            return cache.get(value);
        },
    });
}

function createComponent({ alpineReactive = false } = {}) {
    const state = factory();
    const component = alpineReactive ? reactiveLikeAlpine(state) : state;
    component.root = { dataset: { detailUrl: '/weekly/detail' } };
    component.weekStart = '2026-12-07';
    component.workplaceId = 1;
    return component;
}

const controllerJsonLines = process.env.AS01_CONTROLLER_JSON_FILE
    ? fs.readFileSync(process.env.AS01_CONTROLLER_JSON_FILE, 'utf8').trim().split(/\r?\n/)
    : [];

function controllerJson(scenario, positionId) {
    const expectedPrefix = `${scenario}|${positionId}|`;
    const index = controllerJsonLines.findIndex((line) => line.startsWith(expectedPrefix));
    assert.notEqual(index, -1, `PHP-generated controller JSON exists for ${scenario}, position ${positionId}`);
    const [, , json] = controllerJsonLines.splice(index, 1)[0].split('|');
    return JSON.parse(json);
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
        attendance_presentation: {
            label: 'Posible retardo', class: 'bg-info-subtle border border-info-subtle text-body-emphasis',
            icon: 'ti-info-circle', journey_status: 'Provisional', rest_day: false, hours_confirmed: false,
        },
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
    // This exercises the deployed PHP route/controller response as the JS
    // consumer receives it, including native integer IDs and string date.
    for (const [scenario, positionId, expectedAuthorized] of [
        ['none', 6, false],
        ['active', 6, false],
        ['pending', 6, false],
        ['active', 13, false],
        ['pending', 13, false],
    ]) {
        const envelope = controllerJson(scenario, positionId);
        assert.equal(envelope.success, true, `${scenario} controller JSON is successful for position ${positionId}`);
        assert.equal(typeof envelope.data.worker_id, 'number', 'controller emits worker_id as a JSON integer');
        assert.equal(typeof envelope.data.workplace_id, 'number', 'controller emits workplace_id as a JSON integer');
        assert.equal(typeof envelope.data.date, 'string', 'controller emits date as a JSON string');
        const actual = createComponent({ alpineReactive: true });
        actual.weekStart = '2026-11-30';
        await load(actual, 101, '2026-11-30', envelope.data);
        assert.equal(actual.detail?.worker_id, 101, `real controller JSON opens modal for position ${positionId}`);
        assert.equal(actual.detail?.authorizedLateness, expectedAuthorized, `${scenario} authorization state is preserved for position ${positionId}`);
        if (scenario === 'active') {
            assert.equal(actual.detail?.activeLatenessAwaitingEvaluation, true, `active incidence without current evaluation remains pending for position ${positionId}`);
        }
        assert.equal(actual.detailError, '', 'Alpine reactive request context matches using stable scalar fields');
        if (scenario === 'active') {
            assert.equal(actual.detail.incidences[0]?.originalReason, 'Original', 'original M06 reason comes from the source revision');
            assert.equal(actual.detail.incidences[0]?.authorizationReason, '', 'pending active incidence does not invent an authorization reason');
        }
    }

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
        addEventListener() {},
    };
    highlight.init();
    assert.equal(currentHeaderClasses.has('bg-primary-subtle'), true, 'current day header uses an existing subtle badge color');
    assert.equal(todayHeader.attributes['aria-current'], 'date');
    assert.equal(oldHeader.attributes['aria-current'], undefined, 'other dates are not marked current');

    const noIncidence = createComponent();
    let detail = await load(noIncidence, 565, '2026-12-07', response(565, '2026-12-07'));
    assert.equal(detail.authorizedLateness, false, 'no incidence cannot show authorization');
    assert.equal(detail.statusLabel, 'Posible retardo', 'possible lateness is the primary attendance result');
    assert.equal(detail.journeyStatus, 'Provisional');
    assert.equal(detail.workedHours, 'Pendientes de confirmar');
    assert.equal('technicalLabel' in detail, false, 'operational modal omits redundant technical text');
    assert.equal(detail.administrativeStatus, '', 'technical lateness is not mislabeled administrative');
    assert.equal('resultLabel' in detail, false, 'duplicate provisional result badge is removed');
    assert.equal(detail.dateLabel, '7 de diciembre de 2026', 'modal date is formatted naturally in Spanish');

    const confirmedRetardo = createComponent();
    detail = await load(confirmedRetardo, 565, '2026-12-07', response(565, '2026-12-07', {
        attendance_status: 'evaluated', confirmed_seconds: 21181,
        automatic_lateness: { status: 'RETARDO' },
        attendance_presentation: {
            label: 'Retardo', class: 'bg-danger-subtle border border-danger-subtle text-body-emphasis',
            icon: 'ti-alert-triangle', journey_status: 'Confirmada', rest_day: false, hours_confirmed: true,
        },
        times: { 'ENTRY:1': { time: '08:49' }, 'EXIT:1': { time: '14:42' } },
    }));
    assert.equal(detail.statusLabel, 'Retardo', 'confirmed technical lateness is the primary result');
    assert.match(detail.statusClass, /bg-danger-subtle/, 'retardo uses the same table badge color');
    assert.equal(detail.workedHours, '5 h 53 min', 'worked time uses persisted seconds');
    assert.equal(detail.journeyStatus, 'Confirmada');

    const confirmedNormal = createComponent();
    detail = await load(confirmedNormal, 565, '2026-12-03', response(565, '2026-12-03', {
        attendance_status: 'evaluated', confirmed_seconds: 33646, automatic_lateness: null,
        attendance_presentation: {
            label: 'Confirmado', class: 'bg-success-subtle border border-success-subtle text-body-emphasis',
            icon: 'ti-circle-check', journey_status: 'Confirmada', rest_day: false, hours_confirmed: true,
        },
    }));
    assert.equal(detail.statusLabel, 'Confirmado', 'confirmed hours do not imply punctuality');
    assert.equal(detail.journeyStatus, 'Confirmada');
    assert.equal(detail.workedHours, '9 h 20 min');

    const incompleteExit = createComponent();
    detail = await load(incompleteExit, 565, '2026-12-02', response(565, '2026-12-02', {
        attendance_status: 'incomplete', automatic_lateness: null, times: { 'ENTRY:1': { time: '08:00' } },
        attendance_presentation: {
            label: 'Salida no confirmada', class: 'bg-info-subtle border border-info-subtle text-body-emphasis',
            icon: 'ti-clock', journey_status: 'Provisional', rest_day: false, hours_confirmed: false,
        },
    }));
    assert.equal(detail.statusLabel, 'Salida no confirmada');
    assert.equal(detail.workedHours, 'Pendientes de confirmar');
    assert.equal(detail.journeyStatus, 'Provisional');

    const futureUnknown = createComponent();
    detail = await load(futureUnknown, 566, '2026-12-08', response(566, '2026-12-08', {
        schedule: null, schedule_error: 'persisted_schedule_projection_unavailable', times: {},
        attendance_status: 'journey_not_evaluated', confirmed_seconds: null, automatic_lateness: null,
        attendance_presentation: {
            label: 'Horario no confirmado', class: 'bg-body-secondary border text-body-emphasis',
            icon: 'ti-clock', journey_status: 'No confirmada', rest_day: false, hours_confirmed: false,
        },
    }));
    assert.equal(futureUnknown.detail.statusLabel, 'Horario no confirmado');
    assert.equal(futureUnknown.detail.workedHours, 'Pendientes de confirmar');

    for (const status of ['PENDING_APPROVAL', 'REJECTED', 'REVOKED', 'CANCELLED', 'UNKNOWN']) {
        const component = createComponent();
        detail = await load(component, 565, '2026-12-07', response(565, '2026-12-07', {
            incidences: [{ category: 'AUTHORIZED_LATENESS', current_status: status }],
        }));
        assert.equal(detail.authorizedLateness, false, `${status} cannot show authorization`);
        assert.equal(detail.m01Incidences.some((label) => label === 'Retardo autorizado'), false, `${status} is never relabeled authorized`);
    }

    const approved = createComponent();
    detail = await load(approved, 565, '2026-12-04', response(565, '2026-12-04', {
        authorized_lateness: true,
        attendance_status: 'evaluated', automatic_lateness: { status: 'RETARDO' }, confirmed_seconds: 23191,
        times: { 'ENTRY:1': { time: '08:29' }, 'EXIT:1': { time: '14:55' } },
        attendance_presentation: {
            label: 'Retardo autorizado', class: 'bg-success-subtle border border-success-subtle text-body-emphasis',
            icon: 'ti-circle-check', journey_status: 'Confirmada', rest_day: false, hours_confirmed: true,
        },
        incidence_reasons: [{
            worker_id: 565, workplace_id: 1, start_date: '2026-12-04', end_date: '2026-12-04',
            scope: 'WORKER', category: 'AUTHORIZED_LATENESS', status: 'ACTIVE', revision: 2, authorized: true,
            original_reason: 'No aplicar retardo se le dio permiso', authorization_reason: 'Autorizada',
        }],
    }));
    assert.equal(detail.authorizedLateness, true, 'only server-confirmed boolean authorization reaches the badge');
    assert.equal(detail.statusLabel, 'Retardo autorizado', 'active administrative authorization is the primary result badge');
    assert.equal(detail.journeyStatus, 'Confirmada');
    assert.equal(detail.workedHours, '6 h 26 min');
    assert.equal(detail.incidences[0]?.originalReason, 'No aplicar retardo se le dio permiso', 'modal keeps the source reason');
    assert.equal(detail.incidences[0]?.authorizationReason, 'Autorizada', 'modal keeps the current authorization reason separately');
    assert.equal(detail.incidences[0]?.revisionLabel, 'Revisión 2', 'modal preserves the effective source revision');
    const provisionalApproved = createComponent();
    detail = await load(provisionalApproved, 565, '2026-12-04', response(565, '2026-12-04', {
        authorized_lateness: true,
        automatic_lateness: { status: 'PROVISIONAL', provisional_indicator: 'POSIBLE_RETARDO' },
        attendance_presentation: {
            label: 'Retardo autorizado', class: 'bg-success-subtle border border-success-subtle text-body-emphasis',
            icon: 'ti-circle-check', journey_status: 'Provisional', rest_day: false, hours_confirmed: false,
        },
        incidence_reasons: [{
            worker_id: 565, workplace_id: 1, start_date: '2026-12-04', end_date: '2026-12-04',
            scope: 'WORKER', category: 'AUTHORIZED_LATENESS', status: 'ACTIVE', revision: 2, authorized: true,
            original_reason: 'No aplicar retardo se le dio permiso', authorization_reason: 'Autorizada',
        }],
    }));
    assert.equal(provisionalApproved.detail.statusLabel, 'Retardo autorizado');
    assert.equal(provisionalApproved.detail.journeyStatus, 'Provisional', 'authorization does not upgrade a provisional journey');
    assert.equal(provisionalApproved.detail.workedHours, 'Pendientes de confirmar');
    const missingAdministrativeEvidence = createComponent();
    detail = await load(missingAdministrativeEvidence, 565, '2026-12-07', response(565, '2026-12-07', { authorized_lateness: true }));
    assert.equal(detail.authorizedLateness, false, 'a summary flag without a matching administrative incidence cannot show the badge');
    const wrongIncidenceRevision = createComponent();
    detail = await load(wrongIncidenceRevision, 565, '2026-12-07', response(565, '2026-12-07', {
        authorized_lateness: true,
        incidence_reasons: [{
            worker_id: 565, workplace_id: 1, start_date: '2026-12-07', end_date: '2026-12-07',
            scope: 'WORKER', category: 'AUTHORIZED_LATENESS', status: 'ACTIVE', revision: 0, authorized: true,
        }],
    }));
    assert.equal(wrongIncidenceRevision.detail.authorizedLateness, false, 'an incidence without a valid effective revision cannot authorize the badge');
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
        attendance_presentation: {
            label: 'Descanso', class: 'bg-primary-subtle border border-primary-subtle text-body-emphasis',
            icon: 'ti-calendar-off', journey_status: '', rest_day: true, hours_confirmed: false,
        },
    }));
    assert.equal(detail.scheduleLabel, '', 'rest status is not repeated as a schedule caption');
    assert.equal(detail.timesList.length, 0, 'rest without punches has no empty punch rows');
    assert.equal(detail.statusLabel, 'Descanso');
    assert.equal(detail.workedHours, 'No aplica', 'zero-work rest does not show zero hours');
    assert.equal(detail.journeyStatus, '', 'rest without work does not show a provisional journey status');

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

    const wrongLocality = createComponent();
    const wrongLocalityIndex = requests.length;
    const wrongLocalityRequest = wrongLocality.loadDetail(565, '2026-12-07');
    requests[wrongLocalityIndex].resolve({ data: { success: true, data: response(565, '2026-12-07', { workplace_id: 2 }) } });
    await wrongLocalityRequest;
    assert.equal(wrongLocality.detail, null, 'response for another locality is rejected');

    const wrongIdType = createComponent();
    const wrongIdTypeIndex = requests.length;
    const wrongIdTypeRequest = wrongIdType.loadDetail(565, '2026-12-07');
    requests[wrongIdTypeIndex].resolve({ data: { success: true, data: response('565', '2026-12-07') } });
    await wrongIdTypeRequest;
    assert.equal(wrongIdType.detail, null, 'string worker ID is rejected when the request ID is an integer');

    console.log('AS01_MODAL_REGRESSION: PASS (controller integration and modal regressions)');
}

run().catch((error) => {
    console.error(error);
    process.exitCode = 1;
});
