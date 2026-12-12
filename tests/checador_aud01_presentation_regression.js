'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const rootDir = path.resolve(__dirname, '..');
const helpers = require(path.join(rootDir, 'public/assets/js/departamento-operativo/2-recursos-humanos/checador.audit.init.js'));
const viewHtml = fs.readFileSync(path.join(rootDir, 'app/Views/departamento-operativo/2-recursos-humanos/checador/audit.php'), 'utf8');
const jsSource = fs.readFileSync(path.join(rootDir, 'public/assets/js/departamento-operativo/2-recursos-humanos/checador.audit.init.js'), 'utf8');

let passes = 0;
function check(name, fn) {
  fn();
  console.log('PASS ' + name);
  passes++;
}

check('Standardized 6 evaluation states map cleanly to exact Spanish labels', () => {
  assert.equal(helpers.stateLabel('evaluated_no_findings'), 'Control evaluado sin observaciones');
  assert.equal(helpers.stateLabel('review_required'), 'Requiere revisión');
  assert.equal(helpers.stateLabel('insufficient_information'), 'Información insuficiente');
  assert.equal(helpers.stateLabel('pending_validation'), 'Pendiente de validación');
  assert.equal(helpers.stateLabel('not_applicable'), 'No aplicable');
  assert.equal(helpers.stateLabel('control_unavailable'), 'Control no disponible');
});

check('Non-evaluated states NEVER receive conclusive green styling', () => {
  for (const code of ['review_required', 'insufficient_information', 'pending_validation', 'not_applicable', 'control_unavailable', 'unknown']) {
    const cls = helpers.stateBadgeClass(code);
    assert.ok(!cls.includes('success'), `State ${code} must never use green success badge`);
  }
  assert.ok(helpers.stateBadgeClass('evaluated_no_findings').includes('bg-success-subtle'));
});

check('Quick period presets compute exact local date windows', () => {
  assert.deepEqual(helpers.computeQuickPeriod('today', '2026-12-08'), { dateFrom: '2026-12-08', dateTo: '2026-12-08' });
  assert.deepEqual(helpers.computeQuickPeriod('current_week', '2026-12-08'), { dateFrom: '2026-12-07', dateTo: '2026-12-13' });
  assert.deepEqual(helpers.computeQuickPeriod('previous_week', '2026-12-08'), { dateFrom: '2026-11-30', dateTo: '2026-12-06' });
  assert.deepEqual(helpers.computeQuickPeriod('current_month', '2026-12-08'), { dateFrom: '2026-12-01', dateTo: '2026-12-08' });
});

check('Null minutes render em-dash (never false zero) and valid minutes format accurately', () => {
  assert.equal(helpers.formatMinutesAsHours(null), '—');
  assert.equal(helpers.formatMinutesAsHours(undefined), '—');
  assert.equal(helpers.formatMinutesAsHours(0), '0.0 h');
  assert.equal(helpers.formatMinutesAsHours(480), '8.0 h');
  assert.equal(helpers.formatLatency(null), 'No disponible');
  assert.equal(helpers.formatLatency(45), '45 s');
  assert.equal(helpers.formatLatency(180), '3 min');
});

check('All 8 tabs, official title/subtitle, 5 quick periods, and A/B/C integrity separation exist in native view', () => {
  for (const label of [
    'Auditoría del Checador',
    'Control operativo y cumplimiento laboral',
    'Resumen ejecutivo',
    'Registro de asistencia',
    'Jornadas laborales',
    'Cumplimiento laboral',
    'Dispositivos',
    'Historial administrativo',
    'Expediente laboral',
    'Integridad y privacidad',
    'Hoy',
    'Semana actual',
    'Semana anterior',
    'Mes actual',
    'Personalizado',
    'A. Controles técnicos observables',
    'B. Verificaciones independientes',
    'C. Requisitos legales y documentales',
  ]) {
    assert.ok(viewHtml.includes(label), `View must include "${label}"`);
  }
  assert.ok(!viewHtml.includes('<style'), 'View must contain zero custom CSS');
  assert.ok(!viewHtml.includes('<aside class="left-sidebar'), 'View must reuse layout sidebar');
  assert.ok(!jsSource.includes('RAW_PUNCH_KEY_RING'), 'JS must never reference HMAC key ring');
  assert.ok(!viewHtml.includes('RAW_PUNCH_KEY_RING'), 'View must never expose environment variable names');
  assert.ok(jsSource.includes('X-CSRF-TOKEN') && jsSource.includes('AbortController'), 'JS enforces CSRF + AbortController');
});

check('AUD01.3 removes duplicate visible heading while keeping executive summary, operative status, compliance matrix, and temporal device separation', () => {
  assert.ok(!/<h2[^>]*>\s*Auditoría del Checador\s*<\/h2>/i.test(viewHtml), 'Duplicate h2 "Auditoría del Checador" must be removed from filter block');
  assert.ok(viewHtml.includes('Estado operativo por componente'), 'Executive summary renders 6-component operative status section');
  assert.ok(viewHtml.includes('Matriz de controles de supervisión laboral'), 'Compliance tab renders compact executive matrix table');
  assert.ok(viewHtml.includes('A. Estado más reciente disponible de lectores vinculados'), 'Devices tab separates latest device state (A)');
  assert.ok(viewHtml.includes('B. Evaluaciones de verificación de entrega en el periodo seleccionado'), 'Devices tab separates period-scoped evaluations (B)');
  assert.ok(viewHtml.includes('Evidencia histórica de verificación de entrega fuera del periodo seleccionado'), 'Devices tab isolates historical evaluations outside period');
});

check('AUD01.3 translates visible technical statuses to Mexican Spanish while preserving internal keys', () => {
  assert.equal(helpers.translateTechnicalStatus('VERIFIED'), 'Verificado');
  assert.equal(helpers.translateTechnicalStatus('UNKNOWN'), 'No determinado');
  assert.equal(helpers.translateTechnicalStatus('INCOMPLETE'), 'Incompleto');
  assert.equal(helpers.translateTechnicalStatus('ACTIVE'), 'Activo');
  assert.equal(helpers.translateTechnicalStatus('SYNCED'), 'Sincronización reportada');
  assert.equal(helpers.translateTechnicalStatus('PENDING_APPROVAL'), 'Pendiente de autorización');
});

check('AUD01.4 view renders false-zero overtime guard, empty integrity label, open-period classification, and filter scope notes without adding custom CSS', () => {
  assert.ok(viewHtml.includes('Tiempo fuera de horario: No determinado'), 'Labor file badge defaults to "Tiempo fuera de horario: No determinado" when null');
  assert.ok(viewHtml.includes('Sin marcaciones en el periodo'), 'Integrity tab renders "Sin marcaciones en el periodo" instead of 0 / 0');
  assert.ok(viewHtml.includes('complianceData.period_classification'), 'Compliance header displays open/elapsed/closed/incomplete period classification');
  assert.ok(viewHtml.includes('summaryData.filter_scope_note') && viewHtml.includes('devicesData.filter_scope_note') && viewHtml.includes('integrityData.filter_scope_note'), 'View exposes worker vs institutional filter scope notes');
  assert.ok(!viewHtml.includes('<style'), 'Frozen visual design still has zero custom CSS');
});

check('AUD01.5 translates all PREPROD technical codes to institutional Mexican Spanish and guards against false zeros in Jornadas', () => {
  assert.equal(helpers.translateTechnicalStatus('TEMPORARY_CODE'), 'Código temporal');
  assert.equal(helpers.translateTechnicalStatus('SCHEDULED'), 'Jornada programada');
  assert.equal(helpers.translateTechnicalStatus('EXACT_PAIR'), 'Pareo exacto');
  assert.equal(helpers.translateTechnicalStatus('CALCULATED'), 'Calculado');
  assert.equal(helpers.translateTechnicalStatus('PENDING_SYNC'), 'Sincronización pendiente');
  assert.equal(helpers.translateTechnicalStatus('PENDING_SYNC_COMPLETION'), 'Pendiente de cierre de sincronización');
  assert.equal(helpers.translateTechnicalStatus('AUTHORIZED_LATENESS_APPLIED'), 'Retardo autorizado aplicado');
  assert.equal(helpers.translateTechnicalStatus('1'), 'Activo');
  assert.equal(helpers.translateTechnicalStatus('0'), 'Inactivo');
  assert.ok(viewHtml.includes("j.chain.outside_schedule_minutes === null ? 'No determinado'"), 'Jornadas table guards null outside_schedule_minutes as No determinado');
  assert.ok(viewHtml.includes('dev.historical_generations_count'), 'Devices tab separates active generation from historical generations');
  assert.ok(viewHtml.includes('item.labor_date_unaccredited_reason'), 'Attendance tab surfaces canonical unaccredited labor date reason');
});

console.log(`\nAUD01_PRESENTATION_JS: ${passes} PASS / 0 FAIL`);
