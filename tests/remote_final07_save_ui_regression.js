'use strict';

const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');

const sourcePath = path.join(__dirname, '..', 'public/assets/js/departamento-operativo/2-recursos-humanos/checador.remote-attendance.init.js');
const source = fs.readFileSync(sourcePath, 'utf8');
const view = fs.readFileSync(path.join(__dirname, '..', 'app/Views/departamento-operativo/2-recursos-humanos/checador/remote-attendance.php'), 'utf8');
assert.doesNotMatch(source, /remote-config-save/, 'there is no combined save action');

const linkStart = source.indexOf("document.getElementById('remote-link-account')?.addEventListener('click'");
const scheduleStart = source.indexOf("document.getElementById('remote-schedule-save')?.addEventListener('click'");
const authorizeStart = source.indexOf("document.getElementById('remote-authorize-attendance')?.addEventListener('click'");
const revokeStart = source.indexOf("document.getElementById('remote-confirm-revoke')?.addEventListener('click'");
assert.ok(linkStart >= 0 && scheduleStart > linkStart && authorizeStart > scheduleStart && revokeStart > authorizeStart, 'link, schedule and authorization handlers are separate');
const link = source.slice(linkStart, scheduleStart);
const schedule = source.slice(scheduleStart, authorizeStart);
const authorize = source.slice(authorizeStart, revokeStart);
assert.ok(link.includes("post('vincular'") && !link.includes("post('horario/guardar'") && !link.includes("post('autorizar'"), 'link submits only identity operation');
assert.ok(schedule.includes("post('horario/guardar'") && !schedule.includes("post('vincular'") && !schedule.includes("post('autorizar'"), 'schedule submits only schedule operation');
assert.ok(authorize.includes("post('autorizar'") && !authorize.includes("post('vincular'") && !authorize.includes("post('horario/guardar'"), 'authorization submits only authorization operation');
assert.match(source, /const refreshTableConfirmed = \(\) => new Promise\(\(resolve, reject\) => \{[\s\S]*?table\.ajax\.reload\(\(response\) => \{[\s\S]*?\}, false\);/);
assert.ok(link.includes('await refreshTableConfirmed();') && schedule.includes('await refreshTableConfirmed();') && authorize.includes('await refreshTableConfirmed();'), 'each successful operation refreshes the directory independently');
assert.match(link, /currentIdentityId > 0/);
assert.match(schedule, /await readPersistedWorkerRow\(selectedWorker/);
assert.match(authorize, /Telegram se valida al registrar asistencia/);
assert.match(link, /Vinculación #\$\{identityId\} guardada/);
assert.match(schedule, /Horario laboral guardado y verificado/);
assert.match(authorize, /Autorización remota \$\{currentAuthorizationId/);
assert.ok(!source.includes('Cierra la personalización por día para usar estos botones rápidos.'), 'the obsolete custom-day notice is absent');

const scheduleFormStart = view.indexOf('id="remote-schedule-fields"');
const scheduleFormEnd = view.indexOf('id="remote-authorization-fields"', scheduleFormStart);
const scheduleForm = scheduleFormStart < 0 || scheduleFormEnd < 0 ? '' : view.slice(scheduleFormStart, scheduleFormEnd);
assert.ok(scheduleForm.includes('id="remote-schedule-effective-start"')
  && scheduleForm.includes("$renderTime12Control('remote-schedule-entry')")
  && scheduleForm.includes("$renderTime12Control('remote-schedule-exit')"), 'effective date, entry and exit render together');
assert.ok(!view.includes('Fecha local') && !source.includes('remote-schedule-effective-start-display'), 'redundant local-date helper text stays removed');
assert.ok(scheduleForm.includes("$renderTime12Control('remote-schedule-meal-start')")
  && scheduleForm.includes("$renderTime12Control('remote-schedule-meal-end')")
  && source.includes('time12ControlMarkup('), 'meal and per-day controls reuse the AM/PM input group');
assert.equal((view.match(/id="remote-(?:link-account|schedule-save|authorize-attendance)"/g) || []).length, 3, 'view renders the three independent action buttons');

console.log('REMOTE_FINAL07_SEPARATE_ACTIONS_UI=PASS');
