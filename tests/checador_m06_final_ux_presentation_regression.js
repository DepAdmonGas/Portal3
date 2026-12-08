'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const jsPath = path.join(
    __dirname,
    '..',
    'public/assets/js/departamento-operativo/2-recursos-humanos/checador.incidences.datatable.init.js'
);
const m06 = require(jsPath);
const source = fs.readFileSync(jsPath, 'utf8');

let passes = 0;
function check(name, fn) {
    fn();
    console.log('PASS ' + name);
    passes++;
}

const UUID = '550e8400-e29b-51d4-a716-446655440000';

// 1. Employee number sanitization & actor formatting
check('sanitizeEmployeeNumber preserves valid institutional numbers and hides 0/empty', () => {
    assert.equal(m06.sanitizeEmployeeNumber('1042'), '1042');
    assert.equal(m06.sanitizeEmployeeNumber('0'), null);
    assert.equal(m06.sanitizeEmployeeNumber('000'), null);
    assert.equal(m06.sanitizeEmployeeNumber(''), null);
    assert.equal(m06.sanitizeEmployeeNumber(null), null);
});

check('formatActor renders human full name + position without numeric user IDs', () => {
    assert.equal(m06.formatActor('María López Hernández', 'Encargado de estación'), 'María López Hernández · Encargado de estación');
    assert.equal(m06.formatActor('Carlos Méndez Ruiz', null), 'Carlos Méndez Ruiz');
    assert.equal(m06.formatActor('', ''), 'No disponible');
});

// 2. Direct ACTIVE lateness history: 1 revision => EXACTLY 1 event (NEVER 2 fake events)
check('Direct ACTIVE lateness with 1 revision renders exactly 1 event ("Incidencia activada directamente")', () => {
    const row = {
        uuid_incidencia: UUID,
        category: 'AUTHORIZED_LATENESS',
        current_status: 'ACTIVE',
        requires_direction: false,
        revisions: [
            {
                revision_number: 1,
                status: 'ACTIVE',
                reason: 'Tráfico extraordinario con aviso previo',
                evidence_reference: 'FOL-RET-01',
                created_by_user_id: 101,
                created_by_user_name: 'María López Hernández',
                created_by_position: 'Encargado de estación',
                approved_by_user_id: 101,
                approved_by_user_name: 'María López Hernández',
                approved_by_position: 'Encargado de estación',
                created_at_utc: '2026-12-08 21:36:00',
                created_at_local: '08/12/2026 · 15:36',
            },
        ],
    };
    const events = m06.buildHistoryEvents(row);
    assert.equal(events.length, 1);
    assert.equal(events[0].actionTitle, 'Incidencia activada directamente');
    assert.equal(events[0].timestampLocal, '08/12/2026 · 15:36');
    assert.equal(events[0].actorDisplay, 'María López Hernández · Encargado de estación');
    assert.equal(events[0].reasonLabel, 'Motivo original');
    assert.equal(events[0].reason, 'Tráfico extraordinario con aviso previo');
    assert.equal(events[0].evidence, 'FOL-RET-01');
    assert.equal(events[0].statusLabel, 'Activa');
    const serialized = JSON.stringify(events);
    assert.ok(!serialized.includes(UUID), 'UUID must not appear in history events');
    assert.ok(!serialized.includes('Revisión 1'), 'Technical revision title must not appear');
    assert.ok(!serialized.includes('UTC'), 'UTC label must not appear');
    assert.ok(!serialized.includes('Usuario ID'), 'Internal user ID must not appear');
});

// 3. Multi-revision history: chronological sequence preserving original reason and decision notes
check('Multi-revision incidence builds exact chronological history preserving original and decision reasons', () => {
    const row = {
        uuid_incidencia: UUID,
        category: 'VACATION',
        current_status: 'CANCELLED',
        requires_direction: true,
        had_prior_active: true,
        revisions: [
            {
                revision_number: 1,
                status: 'PENDING_APPROVAL',
                reason: 'Vacaciones programadas',
                evidence_reference: 'SOL-01',
                created_by_user_id: 101,
                created_by_user_name: 'María López',
                created_by_position: 'Encargado de estación',
                approved_by_user_id: null,
                created_at_local: '08/12/2026 · 10:00',
            },
            {
                revision_number: 2,
                status: 'PENDING_APPROVAL',
                reason: 'Ajuste de fechas por cobertura',
                evidence_reference: 'SOL-01B',
                created_by_user_id: 101,
                created_by_user_name: 'María López',
                created_by_position: 'Encargado de estación',
                approved_by_user_id: null,
                created_at_local: '08/12/2026 · 11:00',
            },
            {
                revision_number: 3,
                status: 'RESOLVED_PENDING_AUTHORIZATION',
                reason: 'Cobertura validada, se envía a Dirección',
                evidence_reference: null,
                created_by_user_id: 101,
                created_by_user_name: 'María López',
                created_by_position: 'Encargado de estación',
                approved_by_user_id: null,
                created_at_local: '08/12/2026 · 12:00',
            },
            {
                revision_number: 4,
                status: 'ACTIVE',
                reason: 'Autorizado por Dirección',
                evidence_reference: null,
                created_by_user_id: 202,
                created_by_user_name: 'Carlos Méndez',
                created_by_position: 'Dirección de Operaciones',
                approved_by_user_id: 202,
                approved_by_user_name: 'Carlos Méndez',
                approved_by_position: 'Dirección de Operaciones',
                created_at_local: '08/12/2026 · 14:00',
            },
            {
                revision_number: 5,
                status: 'CANCELLED',
                reason: 'Revocada por cambio operativo urgente',
                evidence_reference: null,
                created_by_user_id: 202,
                created_by_user_name: 'Carlos Méndez',
                created_by_position: 'Dirección de Operaciones',
                approved_by_user_id: 202,
                approved_by_user_name: 'Carlos Méndez',
                approved_by_position: 'Dirección de Operaciones',
                created_at_local: '08/12/2026 · 16:00',
            },
        ],
    };
    const events = m06.buildHistoryEvents(row);
    assert.deepEqual(
        events.map((e) => e.actionTitle),
        [
            'Solicitud pendiente de autorización',
            'Datos corregidos',
            'Enviada a revisión de Dirección',
            'Incidencia autorizada',
            'Autorización revocada',
        ]
    );
    assert.equal(events[0].reasonLabel, 'Motivo original');
    assert.equal(events[0].reason, 'Vacaciones programadas');
    assert.equal(events[1].reason, 'Ajuste de fechas por cobertura');
    assert.equal(events[2].reason, 'Cobertura validada, se envía a Dirección');
    assert.equal(events[3].reason, 'Autorizado por Dirección');
    assert.equal(events[4].reason, 'Revocada por cambio operativo urgente');
    assert.equal(events[4].statusLabel, 'Revocada');
});

// 4. Permission-aware dropdowns (server-computed allowed_actions + consultation first + clean divider)
const makeTable = (perms) => ({
    dataset: {
        m06WorkplaceId: '1',
        m06CanRevise: perms.revise ? '1' : '0',
        m06CanResolve: perms.resolve ? '1' : '0',
        m06CanAuthorize: perms.authorize ? '1' : '0',
        m06CanReject: perms.reject ? '1' : '0',
        m06CanRevoke: perms.revoke ? '1' : '0',
    },
});

const baseRow = (overrides) => Object.assign({
    uuid_incidencia: UUID,
    workplace_id: 1,
    current_revision: 1,
    current_status: 'PENDING_APPROVAL',
    start_date: '2026-12-10',
    end_date: '2026-12-12',
    requires_direction: true,
    action_context_token: 'ctx-tok-1',
}, overrides);

check('Dropdown for Encargado + direct ACTIVE lateness shows ONLY Ver detalle, Ver historial, Corregir datos', () => {
    const html = m06.renderActions(
        baseRow({
            current_status: 'ACTIVE',
            requires_direction: false,
            allowed_actions: { revise: true, resolve: false, authorize: false, reject: false, revoke: false },
        }),
        makeTable({ revise: true, resolve: true })
    );
    assert.ok(html.includes('Ver detalle'));
    assert.ok(html.includes('Ver historial'));
    assert.ok(html.includes('dropdown-divider'));
    assert.ok(html.includes('Corregir datos'));
    assert.ok(!html.includes('Enviar a revisión'));
    assert.ok(!html.includes('Resolver'));
    assert.ok(!html.includes('Autorizar'));
    assert.ok(!html.includes('Rechazar'));
    assert.ok(!html.includes('Revocar'));
    assert.ok(html.indexOf('Ver detalle') < html.indexOf('Ver historial'));
    assert.ok(html.indexOf('Ver historial') < html.indexOf('dropdown-divider'));
    assert.ok(html.indexOf('dropdown-divider') < html.indexOf('Corregir datos'));
});

check('Dropdown for Encargado + PENDING_APPROVAL vacation shows Corregir datos + Enviar a revisión', () => {
    const html = m06.renderActions(
        baseRow({
            current_status: 'PENDING_APPROVAL',
            requires_direction: true,
            allowed_actions: { revise: true, resolve: true, authorize: false, reject: false, revoke: false },
        }),
        makeTable({ revise: true, resolve: true })
    );
    assert.ok(html.includes('Corregir datos'));
    assert.ok(html.includes('Enviar a revisión'));
    assert.ok(!html.includes('Autorizar'));
    assert.ok(!html.includes('Rechazar'));
    assert.ok(!html.includes('Revocar'));
});

check('Dropdown for Encargado + RESOLVED_PENDING_AUTHORIZATION omits duplicate Enviar a revisión', () => {
    const html = m06.renderActions(
        baseRow({
            current_status: 'RESOLVED_PENDING_AUTHORIZATION',
            requires_direction: true,
            allowed_actions: { revise: true, resolve: false, authorize: false, reject: false, revoke: false },
        }),
        makeTable({ revise: true, resolve: true })
    );
    assert.ok(html.includes('Corregir datos'));
    assert.ok(!html.includes('Enviar a revisión'));
});

check('Dropdown for Direction + PENDING_APPROVAL shows ONLY Autorizar and Rechazar (never Revocar)', () => {
    const html = m06.renderActions(
        baseRow({
            current_status: 'PENDING_APPROVAL',
            requires_direction: true,
            allowed_actions: { revise: false, resolve: false, authorize: true, reject: true, revoke: false },
        }),
        makeTable({ authorize: true, reject: true, revoke: true })
    );
    assert.ok(html.includes('Autorizar'));
    assert.ok(html.includes('Rechazar'));
    assert.ok(!html.includes('Revocar'));
    assert.ok(!html.includes('Corregir datos'));
    assert.ok(!html.includes('Enviar a revisión'));
});

check('Dropdown for Direction + self-created pending incidence omits Autorizar', () => {
    const html = m06.renderActions(
        baseRow({
            current_status: 'PENDING_APPROVAL',
            requires_direction: true,
            allowed_actions: { revise: false, resolve: false, authorize: false, reject: true, revoke: false },
        }),
        makeTable({ authorize: true, reject: true, revoke: true })
    );
    assert.ok(!html.includes('Autorizar'));
    assert.ok(html.includes('Rechazar'));
});

check('Dropdown for Direction + ACTIVE incidence shows ONLY Revocar autorización', () => {
    const html = m06.renderActions(
        baseRow({
            current_status: 'ACTIVE',
            requires_direction: false,
            allowed_actions: { revise: false, resolve: false, authorize: false, reject: false, revoke: true },
        }),
        makeTable({ authorize: true, reject: true, revoke: true })
    );
    assert.ok(html.includes('Revocar autorización'));
    assert.ok(!html.includes('Autorizar'));
    assert.ok(!html.includes('Rechazar'));
    assert.ok(!html.includes('Corregir datos'));
    assert.ok(!html.includes('Enviar a revisión'));
});

check('Dropdown for terminal status or read-only user omits divider and all management actions', () => {
    const html = m06.renderActions(
        baseRow({
            current_status: 'REJECTED',
            allowed_actions: { revise: false, resolve: false, authorize: false, reject: false, revoke: false },
        }),
        makeTable({ revise: true, resolve: true, authorize: true, reject: true, revoke: true })
    );
    assert.ok(html.includes('Ver detalle'));
    assert.ok(html.includes('Ver historial'));
    assert.ok(!html.includes('dropdown-divider'));
    assert.ok(!html.includes('data-m06-open-action'));
});

// 5. Institutional notifications, reference extraction & copy behavior
check('extractIncidenceReference returns full canonical UUID without truncation and rejects numeric/invalid IDs', () => {
    assert.equal(m06.extractIncidenceReference({ uuid_incidencia: UUID, id: 42 }), UUID);
    assert.equal(m06.extractIncidenceReference({ uuid_incidencia: '  ' + UUID + '  ' }), UUID);
    assert.equal(m06.extractIncidenceReference({ uuid_incidencia: '42', id: 42 }), '');
    assert.equal(m06.extractIncidenceReference({ id: 42 }), '');
    assert.equal(m06.extractIncidenceReference(null), '');
});

check('JS uses institutional window.Notify alongside live feedback, populates detail/history reference, and avoids internal ID/UTC jargon', () => {
    assert.ok(source.includes('window.Notify.success'));
    assert.ok(source.includes('window.Notify.warning'));
    assert.ok(source.includes('data-m06-detail-reference'));
    assert.ok(source.includes('data-m06-history-reference'));
    assert.ok(source.includes('data-m06-copy-reference'));
    assert.ok(source.includes("'Referencia copiada'"));
    assert.ok(!source.includes('Usuario ID'));
    assert.ok(!source.includes('Trabajador ID'));
    assert.ok(!source.includes('Registro UTC'));
    assert.ok(!source.includes('Registrada UTC'));
});

(async function runAsyncChecks() {
    let copiedText = '';
    const notifications = [];
    const origNavigatorDesc = Object.getOwnPropertyDescriptor(globalThis, 'navigator');
    const origWindow = globalThis.window;

    Object.defineProperty(globalThis, 'navigator', {
        configurable: true,
        value: {
            clipboard: {
                async writeText(text) {
                    copiedText = text;
                },
            },
        },
    });
    globalThis.window = {
        Notify: {
            success(msg) { notifications.push({ level: 'success', msg }); },
            warning(msg) { notifications.push({ level: 'warning', msg }); },
        },
    };

    try {
        const ok = await m06.copyIncidenceReference(UUID, null);
        assert.equal(ok, true);
        assert.equal(copiedText, UUID);
        assert.deepEqual(notifications, [{ level: 'success', msg: 'Referencia copiada' }]);
        console.log('PASS copyIncidenceReference copies complete UUID to clipboard and notifies "Referencia copiada"');
        passes++;

        const emptyOk = await m06.copyIncidenceReference('', null);
        assert.equal(emptyOk, false);
        assert.equal(notifications.length, 1);
        console.log('PASS copyIncidenceReference ignores empty reference safely');
        passes++;
    } finally {
        if (origNavigatorDesc) Object.defineProperty(globalThis, 'navigator', origNavigatorDesc);
        else delete globalThis.navigator;
        if (origWindow === undefined) delete globalThis.window;
        else globalThis.window = origWindow;
    }

    console.log(`\nM06_FINAL_UX_JS: ${passes} PASS / 0 FAIL`);
}()).catch((err) => {
    console.error(err);
    process.exit(1);
});
