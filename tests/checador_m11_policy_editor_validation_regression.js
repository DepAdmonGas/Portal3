const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');

const source = fs.readFileSync(
    'public/assets/js/departamento-operativo/2-recursos-humanos/checador.attendance-policy.init.js',
    'utf8'
);
let alpineInit;
const definitions = new Map();
const context = {
    document: { addEventListener: (event, callback) => { if (event === 'alpine:init') alpineInit = callback; } },
    Alpine: { data: (name, factory) => definitions.set(name, factory) },
    axios: { post: async () => { throw new Error('Incomplete settings must not send Axios requests'); } },
    FormData: class {},
};
vm.runInNewContext(source, context, { filename: 'checador.attendance-policy.init.js' });
assert.equal(typeof alpineInit, 'function', 'Alpine initialization handler is registered');
alpineInit();
const editorFactory = definitions.get('attendancePolicyEditor');
assert.equal(typeof editorFactory, 'function', 'attendance policy editor is registered');

const types = [
    'AUTHORIZED_LATENESS', 'AUTHORIZED_EARLY_DEPARTURE', 'VACATION', 'PERMISSION', 'DISABILITY',
];
let validityChecks = 0;
const form = {
    dataset: { incidenceRuleEditAllowed: '0', policyRuleState: 'incomplete', latestPolicyVersion: '6' },
    elements: {
        possible_absence_threshold_minutes: { value: '' },
        retardo_tolerance_minutes: { value: '20' },
    },
    action: '/policy',
    querySelectorAll: () => types.map((type) => ({ name: `incidence_authorization_rules[${type}]`, value: '' })),
    checkValidity: () => { validityChecks++; return true; },
};
const editor = editorFactory();
editor.submit({ currentTarget: form }).then(() => {
    assert.equal(validityChecks, 0, 'incomplete mandatory settings are rejected before generic submission');
    assert.match(editor.error, /versión 6/);
    assert.match(editor.error, /Sólo Dirección con el permiso efectivo/);
    assert.match(editor.error, /No se envió ningún cambio/);
    assert.equal(Object.keys(editor.fieldErrors).length, 6, 'all five incidence fields and threshold are marked pending');
    console.log('PASS incomplete version 6 highlights all six pending values, preserves Direction restriction, and sends no Axios request');
    console.log('CHECADOR_M11_POLICY_EDITOR_VALIDATION: PASS (Node VM, isolated DOM contract, no network or database)');
}).catch((error) => {
    console.error(error);
    process.exitCode = 1;
});
