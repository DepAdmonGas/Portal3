'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.resolve(__dirname, '..');
const helperPath = path.join(root, 'public/assets/js/departamento-operativo/2-recursos-humanos/checador.remote-attendance-time12.js');
const viewPath = path.join(root, 'app/Views/departamento-operativo/2-recursos-humanos/checador/remote-attendance.php');
const controllerPath = path.join(root, 'app/Controllers/ChecadorRemoteAttendanceController.php');
const initializerPath = path.join(root, 'public/assets/js/departamento-operativo/2-recursos-humanos/checador.remote-attendance.init.js');
const helperSource = fs.readFileSync(helperPath, 'utf8');
const viewSource = fs.readFileSync(viewPath, 'utf8');
const controllerSource = fs.readFileSync(controllerPath, 'utf8');
const initializerSource = fs.readFileSync(initializerPath, 'utf8');
const sandbox = { window: {} };
vm.runInNewContext(helperSource, sandbox, { filename: helperPath });
const time12 = sandbox.window.ChecadorRemoteTime12;
let passed = 0;
let failed = 0;

const test = (name, callback) => {
  try {
    callback();
    passed += 1;
    process.stdout.write(`PASS ${name}\n`);
  } catch (error) {
    failed += 1;
    process.stdout.write(`FAIL ${name}: ${error.message}\n`);
  }
};

test('conversiones AM/PM incluyen mañana, tarde, medianoche y mediodía', () => {
  assert.equal(time12.to24('08', '00', 'AM'), '08:00');
  assert.equal(time12.to24('05', '00', 'PM'), '17:00');
  assert.equal(time12.to24('12', '00', 'AM'), '00:00');
  assert.equal(time12.to24('12', '00', 'PM'), '12:00');
  assert.equal(time12.to24('11', '30', 'PM'), '23:30');
});

test('cada minuto del día conserva round-trip exacto al formato interno HH:mm', () => {
  for (let hour = 0; hour < 24; hour += 1) {
    for (let minute = 0; minute < 60; minute += 1) {
      const value = `${String(hour).padStart(2, '0')}:${String(minute).padStart(2, '0')}`;
      const visible = time12.from24(value);
      assert.ok(visible, `from24 rechazó ${value}`);
      assert.equal(time12.to24(visible.hour, visible.minute, visible.period), value, `round-trip falló para ${value}`);
    }
  }
});

test('la edición transforma valores existentes sin mutar el valor canónico', () => {
  assert.deepEqual(JSON.parse(JSON.stringify(time12.from24('17:05'))), { hour: '05', minute: '05', period: 'PM' });
  assert.equal(time12.format24('17:05'), '05:05 PM');
  assert.equal(time12.format24('00:00'), '12:00 AM');
  assert.equal(time12.format24('12:00'), '12:00 PM');
});

test('se rechazan horas, minutos, periodos y valores HH:mm inválidos', () => {
  assert.equal(time12.to24('00', '00', 'AM'), '');
  assert.equal(time12.to24('13', '00', 'PM'), '');
  assert.equal(time12.to24('08', '60', 'AM'), '');
  assert.equal(time12.to24('08', '00', 'XX'), '');
  assert.equal(time12.from24('24:00'), null);
  assert.equal(time12.from24('08:60'), null);
});

test('la vista usa grupos Bootstrap con opciones 01–12, 00–59 y AM/PM en turno y comida', () => {
  assert.match(viewSource, /input-group input-group-sm time12-control/);
  assert.match(viewSource, /range\(1, 12\)/);
  assert.match(viewSource, /range\(0, 59\)/);
  assert.match(viewSource, /value="AM"/);
  assert.match(viewSource, /value="PM"/);
  assert.match(viewSource, /Salida a comer/);
  assert.match(viewSource, /Regreso de comida/);
  assert.doesNotMatch(viewSource, /type="time"|24 horas/);
  assert.match(initializerSource, /data-custom-entry/);
  assert.match(initializerSource, /data-custom-meal-start/);
});

test('la UI muestra el siguiente día en turnos nocturnos y el rango de comida', () => {
  assert.match(initializerSource, /Salida al día siguiente/);
  assert.match(initializerSource, /Comida: \$\{time12\.format24\(profile\.meal_start\)\} a \$\{time12\.format24\(profile\.meal_end\)\}/);
  const start = time12.to24('10', '00', 'PM');
  const end = time12.to24('06', '00', 'AM');
  assert.equal(start, '22:00');
  assert.equal(end, '06:00');
});

test('los horarios consultados se hidratan visualmente y la serialización M03/M04 conserva HH:mm', () => {
  assert.match(initializerSource, /setTime12Value\('remote-schedule-entry', profile\.start_time\)/);
  assert.match(initializerSource, /hidden\.value = value/);
  assert.match(initializerSource, /start_time: String\(document\.getElementById\(`\$\{prefix\}-entry`\)\?\.value/);
  assert.match(initializerSource, /start_time: String\(document\.querySelector\(`\[data-custom-entry=/);
  assert.match(initializerSource, /profiles_by_day: plan\.profilesByDay/);
  assert.match(controllerSource, /checador\.remote-attendance-time12\.js/);
  const scripts = controllerSource.match(/'scripts'\s*=>\s*\[(.*?)\]/s)?.[1] || '';
  assert.ok(scripts.indexOf("asset('js/departamento-operativo/2-recursos-humanos/checador.remote-attendance-time12.js')")
    < scripts.indexOf("asset('js/departamento-operativo/2-recursos-humanos/checador.remote-attendance.init.js')"),
  'controller emits the AM/PM helper before the initializer in the actual layout script list');
});

process.stdout.write(`SUMMARY ${passed} PASS / ${failed} FAIL\n`);
process.exitCode = failed ? 1 : 0;
