'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');

const rootDir = path.resolve(__dirname, '..');
const engine = require(
  path.join(rootDir, 'public/assets/js/departamento-operativo/2-recursos-humanos/checador.coverage-planning.engine.js')
);
const viewSource = fs.readFileSync(
  path.join(rootDir, 'app/Views/departamento-operativo/2-recursos-humanos/checador/coverage-planning.php'),
  'utf8'
);
const initSource = fs.readFileSync(
  path.join(rootDir, 'public/assets/js/departamento-operativo/2-recursos-humanos/checador.coverage-planning.init.js'),
  'utf8'
);

// Load real read-only baseline from local MariaDB via ChecadorCoverageBaselineSqlReadService
const phpLoader = `
require ${JSON.stringify(path.join(rootDir, 'vendor/autoload.php'))};
$dotenv = Dotenv\\Dotenv::createImmutable(${JSON.stringify(rootDir)});
$dotenv->safeLoad();
App\\Core\\Bootstrap::init();
App\\Core\\Database::initialize();
$user = App\\Models\\Usuario::query()->where('id_puesto', 13)->where('estatus', 0)->first();
$stationIds = [1, 2, 3, 4, 5, 6, 7, 14];
$deptIds = [9];
$locs = App\\Models\\Operativo\\RhLocalidades::query()->whereIn('id', array_merge($stationIds, $deptIds))->get()->keyBy('id');
$sw = []; foreach ($stationIds as $id) if ($locs->has($id)) $sw[] = ['id' => $id, 'nombre' => (string) $locs[$id]->localidad];
$dw = []; foreach ($deptIds as $id) if ($locs->has($id)) $dw[] = ['id' => $id, 'nombre' => (string) $locs[$id]->localidad];
$access = ['allowed' => true, 'position_id' => 13, 'station_workplaces' => $sw, 'department_workplaces' => $dw, 'workplaces' => array_merge($sw, $dw)];
$wr = new App\\Services\\ChecadorWeeklyScheduleSqlReadService(static fn($u, $w): bool => true);
$svc = new App\\Services\\ChecadorCoverageBaselineSqlReadService(null, $wr);
$res = $svc->readBaseline($user, $access, '2026-12-07');
echo json_encode($res['data'], JSON_UNESCAPED_UNICODE);
`;
const baseline = JSON.parse(execFileSync('php', ['-r', phpLoader], { encoding: 'utf8' }));

function clone(obj) {
  return JSON.parse(JSON.stringify(obj));
}

function defaultParams(override = {}) {
  const def = baseline.parametros_default;
  return {
    horasSemanales: def.horas_semanales,
    descansosSemana: def.descansos_semana,
    ausentismoPct: def.ausentismo_pct,
    comodinesTotales: baseline.comodines.totales,
    eficienciaComodinesPct: def.eficiencia_comodines_pct,
    pctNuevasPlazas: def.economico.pct_nuevas_plazas,
    ...override,
  };
}

function buildValidatedSampleLocalities() {
  return [
    {
      id: 1,
      nombre: 'Interlomas',
      tipo: 'estacion',
      personal_fijo: 17,
      comodines_asignados: 1,
      puestos: [
        { id: 4, nombre: 'Despachador', cantidad: 14 },
        { id: 6, nombre: 'Encargado Gasolinera', cantidad: 3 },
      ],
      demanda: {
        configurada: true,
        validada: true,
        fuente: 'configurada_usuario',
        ventana_operacion_horas: 24,
        dias_operacion: 7,
        horas_especiales_semana: 0,
        turnos: [
          {
            clave: 'MAT',
            nombre: 'Matutino',
            hora_inicio: '06:00',
            hora_fin: '14:00',
            horario: '06:00–14:00',
            tipo: 'diurna',
            cruza_medianoche: false,
            horas: 8,
            dias: 7,
            puestos_requeridos: [
              { puesto_id: 4, nombre: 'Despachador', posiciones: 4 },
              { puesto_id: 6, nombre: 'Encargado Gasolinera', posiciones: 1 },
            ],
          },
          {
            clave: 'VES',
            nombre: 'Vespertino',
            hora_inicio: '14:00',
            hora_fin: '22:00',
            horario: '14:00–22:00',
            tipo: 'mixta',
            cruza_medianoche: false,
            horas: 8,
            dias: 7,
            puestos_requeridos: [
              { puesto_id: 4, nombre: 'Despachador', posiciones: 4 },
              { puesto_id: 6, nombre: 'Encargado Gasolinera', posiciones: 1 },
            ],
          },
          {
            clave: 'NOC',
            nombre: 'Nocturno',
            hora_inicio: '22:00',
            hora_fin: '06:00',
            horario: '22:00–06:00 (+1 día)',
            tipo: 'nocturna',
            cruza_medianoche: true,
            horas: 8,
            dias: 7,
            puestos_requeridos: [
              { puesto_id: 4, nombre: 'Despachador', posiciones: 2 },
              { puesto_id: 6, nombre: 'Encargado Gasolinera', posiciones: 1 },
            ],
          },
        ],
      },
    },
    {
      id: 2,
      nombre: 'Palo Solo',
      tipo: 'estacion',
      personal_fijo: 10,
      comodines_asignados: 0,
      puestos: [
        { id: 4, nombre: 'Despachador', cantidad: 8 },
        { id: 6, nombre: 'Encargado Gasolinera', cantidad: 2 },
      ],
      demanda: {
        configurada: true,
        validada: true,
        fuente: 'configurada_usuario',
        ventana_operacion_horas: 24,
        dias_operacion: 7,
        horas_especiales_semana: 12,
        turnos: [
          {
            clave: 'MAT',
            nombre: 'Matutino',
            hora_inicio: '06:00',
            hora_fin: '14:00',
            horario: '06:00–14:00',
            tipo: 'diurna',
            cruza_medianoche: false,
            horas: 8,
            dias: 7,
            puestos_requeridos: [
              { puesto_id: 4, nombre: 'Despachador', posiciones: 3 },
              { puesto_id: 6, nombre: 'Encargado Gasolinera', posiciones: 1 },
            ],
          },
          {
            clave: 'VES',
            nombre: 'Vespertino',
            hora_inicio: '14:00',
            hora_fin: '22:00',
            horario: '14:00–22:00',
            tipo: 'mixta',
            cruza_medianoche: false,
            horas: 8,
            dias: 7,
            puestos_requeridos: [
              { puesto_id: 4, nombre: 'Despachador', posiciones: 3 },
              { puesto_id: 6, nombre: 'Encargado Gasolinera', posiciones: 1 },
            ],
          },
          {
            clave: 'NOC',
            nombre: 'Nocturno',
            hora_inicio: '22:00',
            hora_fin: '06:00',
            horario: '22:00–06:00 (+1 día)',
            tipo: 'nocturna',
            cruza_medianoche: true,
            horas: 8,
            dias: 7,
            puestos_requeridos: [
              { puesto_id: 4, nombre: 'Despachador', posiciones: 1 },
              { puesto_id: 6, nombre: 'Encargado Gasolinera', posiciones: 1 },
            ],
          },
        ],
      },
    },
  ];
}

test('1. Programación parcial (6 de 46 en Interlomas) y preservación exacta de 233 h reales sin inflar a 305 h', () => {
  const interlomas = clone(baseline.localidades.find((l) => l.id === 1));
  assert.equal(interlomas.personal_fijo, 46);
  assert.equal(interlomas.programacion_semanal.trabajadores_programados, 6);
  assert.equal(interlomas.programacion_semanal.horas_programadas_semana, 233);

  // Sin activar demanda aún: debe reportar Demanda pendiente de validar (NO cubierta ni 100%)
  const evalSinDemanda = engine.evaluarEstacion(interlomas, defaultParams({ horasSemanales: 46 }));
  assert.equal(evalSinDemanda.estado, 'pendiente_validar');
  assert.equal(evalSinDemanda.estadoLabel, 'Demanda pendiente de validar');
  assert.equal(evalSinDemanda.coberturaPct, null);
  assert.equal(evalSinDemanda.excedenteHoras, 0);

  // Al cargar "Usar referencia real": preserva EXACTAMENTE 233 h (NO 305 h) y sigue pendiente de validar!
  interlomas.demanda = {
    configurada: true,
    ...clone(interlomas.demanda_referencia),
  };
  const evalRef = engine.evaluarEstacion(interlomas, defaultParams({ horasSemanales: 46 }));
  assert.equal(evalRef.horasRequeridas, 233, 'Usar referencia real debe preservar exactamente 233 h observadas sin extrapolar picos');
  assert.equal(evalRef.demandaValidada, false);
  assert.equal(evalRef.estado, 'pendiente_validar');
  assert.equal(evalRef.coberturaPct, null, 'No debe declarar 100% de cobertura validada sobre programación parcial');
  assert.equal(evalRef.excedenteValidadoHoras, 0, 'No debe declarar +1,726.3 h de excedente validado sin demanda validada');
  assert.equal(evalRef.coberturaEfectiva.estado, 'pendiente_verificar', 'Sin validación y con Sin puesto asignado debe quedar Pendiente de verificar');
});

test('2. Simultaneidad normal entre diferentes puestos NO se marca como traslape erróneo', () => {
  const interlomas = clone(baseline.localidades.find((l) => l.id === 1));
  interlomas.demanda = {
    configurada: true,
    ...clone(interlomas.demanda_referencia),
  };
  const dem = engine.calcularDemandaTurnos(interlomas);
  assert.equal(dem.tieneSimultaneidadNormal, true, 'Turnos concurrentes de distintos puestos deben detectarse como simultaneidad normal');
  assert.equal(dem.tieneSolapamiento, false, 'La simultaneidad normal entre puestos no debe reportarse como traslape');
  assert.equal(dem.tieneHueco, false, 'Sin ventana operativa explícita no se inventa hueco');
  assert.ok(dem.horasCubiertasRelojDia > 0 && dem.horasCubiertasRelojDia <= 24);
});

test('3. Cobertura por puesto y turno: puestos desconocidos, sin sustitución por Sin puesto asignado ni comodines', () => {
  // Caso real: Autolavado con referencia real (158 h observadas exactas, sin validar -> Pendiente de verificar)
  const autoReal = clone(baseline.localidades.find((l) => l.id === 9));
  autoReal.demanda = {
    configurada: true,
    ...clone(autoReal.demanda_referencia),
  };
  const evalAuto = engine.evaluarEstacion(autoReal, defaultParams({ horasSemanales: 48 }));
  assert.equal(evalAuto.horasRequeridas, 158, 'Autolavado referencia real debe preservar exactamente 158 h observadas');
  assert.equal(evalAuto.coberturaEfectiva.estado, 'pendiente_verificar', 'Sin demanda validada debe quedar Pendiente de verificar');
  assert.notEqual(evalAuto.estado, 'cubierta');

  // Caso determinista: estación con 10 trabajadores Sin puesto asignado (id=0) + 2 comodines + 1 Encargado,
  // requiriendo 3 turnos de Encargado (168 h/sem). Ni "Sin puesto asignado" ni comodines deben cubrir Encargado!
  const est = buildValidatedSampleLocalities()[0];
  est.puestos = [
    { id: 0, nombre: 'Sin puesto asignado', cantidad: 10 },
    { id: 4, nombre: 'Despachador', cantidad: 20 },
    { id: 6, nombre: 'Encargado Gasolinera', cantidad: 1 },
  ];
  est.personal_fijo = 31;
  est.comodines_asignados = 3;
  const evalEst = engine.evaluarEstacion(est, defaultParams({ horasSemanales: 48 }));
  assert.equal(evalEst.coberturaPct, 100, 'Capacidad global en horas es 100%');
  const enc = evalEst.coberturaEfectiva.puestosEvaluados.find((p) => p.puesto_id === 6);
  assert.equal(enc.disponibles, 1, 'Personal Sin puesto asignado ni comodines deben sumarse a Encargado Gasolinera');
  assert.equal(enc.estado, 'deficit');
  assert.equal(evalEst.coberturaEfectiva.estado, 'con_brecha');
  assert.equal(evalEst.coberturaEfectiva.comodinesElegibilidadPendiente, true);
  assert.notEqual(evalEst.estado, 'cubierta');

  // Caso puesto pendiente de configurar (puesto_id = -1) nunca puede marcarse Comprobada
  const estPend = buildValidatedSampleLocalities()[0];
  estPend.personal_fijo = 40;
  estPend.comodines_asignados = 0;
  estPend.demanda.turnos[0].puestos_requeridos = [{ puesto_id: -1, nombre: 'Pendiente de configurar', posiciones: 1 }];
  const evalPend = engine.evaluarEstacion(estPend, defaultParams({ horasSemanales: 48 }));
  assert.notEqual(evalPend.coberturaEfectiva.estado, 'comprobada');
  assert.ok(evalPend.coberturaEfectiva.puestosPendientesConfigurar >= 1);
});

test('4. Línea base real consolidada sin duplicar personal ni comodines', () => {
  const locs = clone(baseline.localidades);
  assert.equal(locs.length, 9);
  const resRed = engine.consolidarResumen(locs, 'all', defaultParams());
  assert.equal(resRed.personalFijo, 261);
  assert.equal(resRed.personalProgramado, 10);
  assert.equal(resRed.horasProgramadasReales, 391);
  assert.equal(resRed.comodinesTotales, 6);
  assert.equal(resRed.comodinesAsignados, 0);
  assert.equal(resRed.comodinesDisponibles, 6);
  assert.equal(resRed.personalTotal, 267);
  assert.equal(resRed.horasRequeridas, 0);
  assert.equal(resRed.coberturaPct, null);

  locs[0].comodines_asignados = 1;
  locs[1].comodines_asignados = 2;
  const resEst = engine.consolidarResumen(locs, locs[0].id, defaultParams({ comodinesTotales: 6 }));
  assert.equal(resEst.personalFijo, 46);
  assert.equal(resEst.comodinesAsignados, 1);
  assert.equal(resEst.comodinesAsignadosRed, 3);
  assert.equal(resEst.comodinesDisponiblesRed, 3);
});

test('5. Costos desconocidos vs costos calculados en cero vs escenarios con déficit', () => {
  const econParams = { ...baseline.parametros_default.economico, pct_nuevas_plazas: 80 };
  const p48 = defaultParams({ horasSemanales: 48, pctNuevasPlazas: 80 });

  // A) Sin demanda configurada -> costo DESCONOCIDO y gráficas en estado vacío sin_demanda
  const resSin = engine.consolidarResumen(clone(baseline.localidades), 'all', p48);
  const econSin = engine.calcularImpactoEconomico(resSin.evaluadas, p48, econParams, 9);
  assert.equal(econSin.costoConocido, false);
  assert.equal(econSin.estadoCosto, 'desconocido');
  const proySin = engine.proyectarEscenarios(clone(baseline.localidades), 'all', baseline.escenarios_jornada, p48, econParams);
  const seriesSin = engine.construirSeriesGraficas(proySin, resSin.evaluadas);
  assert.equal(seriesSin.comparativa.tieneDatos, false);
  assert.equal(seriesSin.comparativa.estadoVacio, 'sin_demanda');
  assert.equal(seriesSin.economico.tieneDatos, false);
  assert.equal(seriesSin.economico.estadoVacio, 'sin_demanda');

  // B) Demanda validada con plantilla sobrada (sin déficit) -> CERO CALCULADO ($0 MXN) y estado vacío cero_calculado
  const sinDef = buildValidatedSampleLocalities();
  sinDef[0].personal_fijo = 40;
  sinDef[1].personal_fijo = 40;
  const resCero = engine.consolidarResumen(sinDef, 'all', p48);
  const econCero = engine.calcularImpactoEconomico(resCero.evaluadas, p48, econParams, 9);
  assert.equal(econCero.costoConocido, true);
  assert.equal(econCero.costoMensualTotal, 0);
  assert.equal(econCero.estadoCosto, 'cero_calculado');
  const proyCero = engine.proyectarEscenarios(sinDef, 'all', baseline.escenarios_jornada, p48, econParams);
  const seriesCero = engine.construirSeriesGraficas(proyCero, resCero.evaluadas);
  assert.equal(seriesCero.comparativa.tieneDatos, false);
  assert.equal(seriesCero.comparativa.estadoVacio, 'cero_calculado');
  assert.equal(seriesCero.economico.tieneDatos, false);
  assert.equal(seriesCero.economico.estadoVacio, 'cero_calculado');

  // C) Escenarios con déficit -> costo calculado exacto sin doble conteo de horas adicionales
  for (const pctPlazas of [100, 80, 50, 0]) {
    for (const horas of [48, 46, 44, 42, 40]) {
      const ep = { ...baseline.parametros_default.economico, pct_nuevas_plazas: pctPlazas };
      const p = defaultParams({ horasSemanales: horas, pctNuevasPlazas: pctPlazas });
      const res = engine.consolidarResumen(buildValidatedSampleLocalities(), 'all', p);
      const econ = engine.calcularImpactoEconomico(res.evaluadas, p, ep, 10);

      assert.equal(econ.costoConocido, true);
      assert.equal(res.plazasEnteras, econ.plazasEnteras);
      assert.equal(res.horasAdicionalesEstrategia, econ.horasAdicionales);
      assert.equal(econ.costoMensualTotal, econ.porEstacion.reduce((a, e) => a + e.costoMensualTotal, 0));
      assert.equal(econ.costoAnualTotal, econ.costoMensualTotal * 12);

      const horasEf = engine.horasEfectivasPorColaborador(p.horasSemanales, p.ausentismoPct);
      for (const e of res.evaluadas) {
        const esperadaAdic = engine.round2(Math.max(0, e.deficitHoras - (e.plazasEnteras * horasEf)));
        assert.equal(e.horasAdicionalesEstrategia, esperadaAdic);
      }
    }
  }
});

test('6. Turnos 24 h: huecos reales de reloj, horas especiales y riesgo nocturno 8 h vs 7 h', () => {
  const interlomas = buildValidatedSampleLocalities()[0];
  const base = engine.calcularDemandaTurnos(interlomas);
  assert.equal(base.horasRequeridas, 728);
  assert.equal(base.horasCubiertasRelojDia, 24);
  assert.equal(base.tieneHueco, false);
  assert.equal(base.tieneRiesgoDuracionTurno, true);
  assert.ok(base.riesgosDuracionTurnos.some((r) => r.clave === 'NOC' && r.referenciaIndividual === 7));

  interlomas.demanda.turnos[1].horas = 7.5;
  interlomas.demanda.turnos[2].horas = 7.0;
  const conHueco = engine.calcularDemandaTurnos(interlomas);
  assert.equal(conHueco.tieneHueco, true);
  assert.equal(conHueco.huecoHorasDia, 1.5);
  assert.equal(conHueco.horasRequeridas, 728);
  assert.equal(conHueco.tieneRiesgoDuracionTurno, false);
});

test('7. Comodines sin duplicidad y -0.0 normalizado', () => {
  assert.equal(Object.is(engine.cleanZero(-0), 0), true);
  assert.equal(Object.is(engine.round1(-0.0001), 0), true);

  const sample = buildValidatedSampleLocalities();
  sample[0].comodines_asignados = 4;
  sample[1].comodines_asignados = 3;
  const reconciliadas = engine.reconciliarComodines(sample, 2, 44);
  assert.equal(reconciliadas.reduce((a, s) => a + s.comodines_asignados, 0), 2);

  const auto = engine.autoAsignarComodines(buildValidatedSampleLocalities(), defaultParams({
    horasSemanales: 40,
    comodinesTotales: 5,
  }));
  assert.ok(auto.reduce((a, s) => a + s.comodines_asignados, 0) <= 5);
});

test('8. Navegación semanal limpia (POST + CSRF + AbortController + ±7 días) y selectores de puesto reactivos', () => {
  // POST autenticado con CSRF, sin axios.get ni mutación de query string
  assert.match(initSource, /window\.axios\.post\(this\.baselineUrl/);
  assert.match(initSource, /'X-CSRF-TOKEN':\s*this\.obtenerCsrfToken\(\)/);
  assert.match(initSource, /AbortController/);
  assert.match(initSource, /seq !== this\._requestSeq/);
  assert.match(initSource, /addIsoDaysUtc/);
  assert.doesNotMatch(initSource, /window\.axios\.get\(/);
  assert.doesNotMatch(initSource, /history\.(pushState|replaceState)/);

  // Selectores reactivos de puesto: sin fallback a Despachador, con :selected y deduplicación
  assert.match(viewSource, /:selected="Number\(cat\.id\) === Number\(pr\.puesto_id\)"/);
  assert.match(viewSource, /cambiarPuestoEnTurno/);
  assert.match(viewSource, /<option value="1"/);
  assert.match(initSource, /Pendiente de configurar/);
  assert.match(initSource, /Ese puesto ya está agregado en esta franja/);
});

test('9. Consistencia de 5 pestañas, terminología limpia, estado vacío en gráficas y cero CSS propio', () => {
  assert.equal(engine.formatearValorTooltipTrayectoria(728, 0), '728 h');
  assert.equal(engine.formatearValorTooltipTrayectoria(728, 1), '728 h');
  assert.equal(engine.formatearValorTooltipTrayectoria(100, 2), '100%');

  assert.match(viewSource, /col-12 col-sm-6 col-lg-4 col-xxl-2/);
  assert.match(viewSource, /Cobertura por horas/);
  assert.match(viewSource, /Cobertura por puesto y turno/);
  assert.match(viewSource, /Demanda pendiente de validar/);
  assert.match(viewSource, /Simultaneidad operativa normal entre puestos/);
  assert.match(viewSource, /se borran al recargar la página/);
  assert.match(viewSource, /fmtSemanaEsMx\(\)/);
  assert.doesNotMatch(viewSource, /Nivel A|Nivel B/i);
  assert.doesNotMatch(viewSource, /alert-light/, 'No debe usar alert-light (texto y fondo #f6f9fc idénticos en Modernize)');
  assert.doesNotMatch(viewSource, /<style\b/i);
  assert.doesNotMatch(viewSource, /d-inline-block[^>]*x-show|x-show[^>]*d-inline-block/);
});

test('10. Escenarios rápidos 24 h (7 d), 16 h (7 d) y 12 h (6 d): franjas editables con cruce de medianoche y sin inventar puestos', () => {
  const esc24 = engine.construirFranjasEscenarioRapido(24, 7, '06:00', '06:00');
  assert.equal(esc24.ventana_operacion_horas, 24);
  assert.equal(esc24.dias_operacion, 7);
  assert.equal(esc24.turnos.length, 3);
  assert.equal(esc24.turnos[0].hora_inicio, '06:00');
  assert.equal(esc24.turnos[0].hora_fin, '14:00');
  assert.equal(esc24.turnos[0].tipo, 'diurna');
  assert.equal(esc24.turnos[1].hora_inicio, '14:00');
  assert.equal(esc24.turnos[1].hora_fin, '22:00');
  assert.equal(esc24.turnos[1].tipo, 'mixta');
  assert.equal(esc24.turnos[2].hora_inicio, '22:00');
  assert.equal(esc24.turnos[2].hora_fin, '06:00');
  assert.equal(esc24.turnos[2].tipo, 'nocturna');
  assert.equal(esc24.turnos[2].cruza_medianoche, true);
  // Nunca inventa puestos ni cantidades de personal
  for (const t of esc24.turnos) {
    assert.equal(t.puestos_requeridos.length, 1);
    assert.equal(t.puestos_requeridos[0].puesto_id, -1);
    assert.equal(t.puestos_requeridos[0].posiciones, 0);
  }

  const esc16 = engine.construirFranjasEscenarioRapido(16, 7, '07:00', '23:00');
  assert.equal(esc16.ventana_operacion_horas, 16);
  assert.equal(esc16.dias_operacion, 7);
  assert.equal(esc16.hora_apertura, '07:00');
  assert.equal(esc16.hora_cierre, '23:00');
  assert.equal(esc16.turnos.length, 2);
  assert.equal(esc16.turnos[0].horas + esc16.turnos[1].horas, 16);
  assert.equal(esc16.turnos[1].puestos_requeridos[0].posiciones, 0);

  const esc12 = engine.construirFranjasEscenarioRapido(12, 6, '08:00', '20:00');
  assert.equal(esc12.ventana_operacion_horas, 12);
  assert.equal(esc12.dias_operacion, 6);
  assert.equal(esc12.turnos.length, 2);
  assert.equal(esc12.turnos[0].horas + esc12.turnos[1].horas, 12);
  assert.equal(esc12.turnos[0].dias, 6);
});

test('11. Detección de huecos por día y validación estricta e invalidación de demanda', () => {
  const interlomas = clone(baseline.localidades.find((l) => l.id === 1));
  const esc24 = engine.construirFranjasEscenarioRapido(24, 7, '06:00', '06:00');
  interlomas.demanda = {
    configurada: true,
    validada: false,
    fuente: 'configurada_usuario',
    ...esc24,
    horas_especiales_semana: 0,
  };

  // Recién creado (sin puestos ni posiciones): validación debe fallar indicando exactamente qué falta
  const valIncompleta = engine.validarEscenarioDemanda(interlomas);
  assert.equal(valIncompleta.valida, false);
  assert.ok(valIncompleta.errores.some((e) => /puesto institucional válido/i.test(e)));
  assert.ok(valIncompleta.errores.some((e) => /al menos 1 posición requerida/i.test(e)));

  // Costo debe permanecer DESCONOCIDO mientras haya 0 posiciones configuradas
  const evInc = engine.evaluarEstacion(interlomas, defaultParams());
  const econInc = engine.calcularImpactoEconomico([evInc], defaultParams(), baseline.parametros_default.economico, 9);
  assert.equal(econInc.costoConocido, false);

  // Configurar puestos institucionales válidos, pero dejar Nocturno solo 5 días -> detectar hueco en Sáb y Dom
  interlomas.demanda.turnos[0].puestos_requeridos = [{ puesto_id: 4, nombre: 'Despachador', posiciones: 2 }];
  interlomas.demanda.turnos[1].puestos_requeridos = [{ puesto_id: 4, nombre: 'Despachador', posiciones: 2 }];
  interlomas.demanda.turnos[2].puestos_requeridos = [{ puesto_id: 4, nombre: 'Despachador', posiciones: 1 }];
  interlomas.demanda.turnos[2].dias = 5;

  const demHuecoDia = engine.calcularDemandaTurnos(interlomas);
  assert.equal(demHuecoDia.tieneHueco, true);
  assert.equal(demHuecoDia.diasConHuecoOperativo, 2);
  assert.deepEqual(demHuecoDia.detalleHuecosPorDia.map((d) => d.dia), ['Sáb', 'Dom']);

  const valHueco = engine.validarEscenarioDemanda(interlomas);
  assert.equal(valHueco.valida, false);
  assert.ok(valHueco.errores.some((e) => /Sáb.*Dom/i.test(e)));

  // Completar los 7 días -> ahora la validación pasa y todas las 7 columnas por puesto existen
  interlomas.demanda.turnos[2].dias = 7;
  const valOk = engine.validarEscenarioDemanda(interlomas);
  assert.equal(valOk.valida, true);
  assert.equal(valOk.errores.length, 0);

  interlomas.demanda.validada = true;
  const evVal = engine.evaluarEstacion(interlomas, defaultParams({ horasSemanales: 48 }));
  assert.equal(evVal.coberturaEfectiva.puestosEvaluados[0].diasCobertura, 7);
  assert.equal(evVal.coberturaEfectiva.estado, 'comprobada');

  // Restaurar referencia real conserva exactamente 233 h originales
  interlomas.demanda = { configurada: true, ...clone(interlomas.demanda_referencia) };
  assert.equal(engine.evaluarEstacion(interlomas, defaultParams()).horasRequeridas, 233);
  // init.js invalida automáticamente la validación en cualquier modificación posterior
  assert.match(initSource, /invalidarValidacionLocalidad\(loc\)/);
});

test('12. Distribución semanal de descansos: nunca muestra excedente verde sin demanda validada ni cobertura verificada', () => {
  const interlomas = clone(baseline.localidades.find((l) => l.id === 1));
  interlomas.demanda = {
    configurada: true,
    ...clone(interlomas.demanda_referencia),
  };

  // Programación parcial (sin validar): ningún día puede marcarse "ok" (excedente verde)
  const matrizParcial = engine.calcularMatrizSemanalDescansos(interlomas, defaultParams({ horasSemanales: 46 }));
  assert.equal(matrizParcial.length, 7);
  assert.equal(matrizParcial.every((d) => d.estado === 'pendiente_verificar'), true);
  assert.equal(matrizParcial.every((d) => d.etiquetaEstado === 'Pendiente de verificar'), true);
  assert.equal(matrizParcial[0].programadosReal, 6);

  // Escenario completo y validado con puestos suficientes -> sí puede verificar días
  const esc24 = engine.construirFranjasEscenarioRapido(24, 7, '06:00', '06:00');
  esc24.turnos.forEach((t) => { t.puestos_requeridos = [{ puesto_id: 4, nombre: 'Despachador', posiciones: 2 }]; });
  interlomas.demanda = { configurada: true, validada: true, fuente: 'configurada_usuario', ...esc24, horas_especiales_semana: 0 };
  const ev = engine.evaluarEstacion(interlomas, defaultParams({ horasSemanales: 48 }));
  const matrizValidada = engine.calcularMatrizSemanalDescansos(interlomas, defaultParams({ horasSemanales: 48 }), null, ev.coberturaEfectiva);
  assert.equal(matrizValidada.every((d) => d.requeridosConfigurados === 6), true);
  assert.equal(matrizValidada.some((d) => d.estado === 'ok'), true);
});

test('13. Proyección ejecutiva de capacidad laboral referencial 2026–2030 sin demanda configurada (ausentismo 0% y >0%, economía válida vs desconocida)', () => {
  const locs = clone(baseline.localidades); // sin demanda operativa configurada
  const econValido = { ...baseline.parametros_default.economico, costo_mensual_plaza: 13500, carga_patronal_pct: 28 };
  const econDesconocido = { ...baseline.parametros_default.economico, costo_mensual_plaza: 0, carga_patronal_pct: 28 };

  // A) Red completa, ausentismo 0%, parámetros económicos válidos
  const refRed0 = engine.proyectarCapacidadReferencial(
    locs, 'all', baseline.escenarios_jornada,
    defaultParams({ ausentismoPct: 0, comodinesTotales: 6, eficienciaComodinesPct: 95 }),
    econValido
  );
  assert.equal(refRed0.personalFijo, 261);
  assert.equal(refRed0.comodinesAlcance, 6);
  assert.equal(refRed0.personalActivo, 267);
  assert.equal(refRed0.filas.length, 5);
  assert.deepEqual(refRed0.filas.map((f) => f.horasSemanales), [48, 46, 44, 42, 40]);

  const f2026_0 = refRed0.filas[0];
  const f2030_0 = refRed0.filas[4];
  assert.equal(f2026_0.capacidadSemanalReferencial, f2026_0.capacidadAjustadaAusentismo);
  assert.equal(f2026_0.reduccionHorasVsBase, 0);
  assert.equal(f2026_0.reduccionPctVsBase, 0);
  assert.equal(f2026_0.personalEquivalenteConservarBase, 0);
  assert.equal(f2026_0.plazasCompletasAdicionales, 0);
  assert.equal(f2026_0.estadoPresupuesto, 'base_cero');

  // Con plantilla constante: reducción de 48h -> 40h = 16.7%, personal equiv = (261 + 6*0.95) * (8/40) = 53.34 -> 54 plazas completas
  assert.equal(f2030_0.reduccionPctVsBase, 16.7);
  assert.equal(f2030_0.personalEquivalenteConservarBase, 53.34);
  assert.equal(f2030_0.plazasCompletasAdicionales, 54);
  assert.equal(f2030_0.presupuestoValido, true);
  assert.equal(f2030_0.costoMensualEstimado, 54 * Math.round(13500 * 1.28));
  assert.equal(f2030_0.costoAnualEstimado, f2030_0.costoMensualEstimado * 12);

  // B) Ausentismo > 0% (4%): capacidad ajustada disminuye proporcionalmente y plazas completas mantienen exactitud
  const refRed4 = engine.proyectarCapacidadReferencial(
    locs, 'all', baseline.escenarios_jornada,
    defaultParams({ ausentismoPct: 4, comodinesTotales: 6, eficienciaComodinesPct: 95 }),
    econValido
  );
  assert.ok(refRed4.filas[0].capacidadAjustadaAusentismo < refRed4.filas[0].capacidadSemanalReferencial);
  assert.equal(refRed4.filas[4].reduccionPctVsBase, 16.7);
  assert.equal(refRed4.filas[4].personalEquivalenteConservarBase, 53.34);
  assert.equal(refRed4.filas[4].plazasCompletasAdicionales, 54);

  // C) Estación individual (Interlomas, 46 fijos) con parámetros económicos desconocidos/cero -> presupuesto No determinado
  const refIntDesc = engine.proyectarCapacidadReferencial(
    locs, 1, baseline.escenarios_jornada,
    defaultParams({ ausentismoPct: 4, comodinesTotales: 6 }),
    econDesconocido
  );
  assert.equal(refIntDesc.personalFijo, 46);
  assert.equal(refIntDesc.presupuestoValido, false);
  assert.equal(refIntDesc.filas[4].presupuestoValido, false);
  assert.equal(refIntDesc.filas[4].costoMensualEstimado, null);
  assert.equal(refIntDesc.filas[4].costoAnualEstimado, null);
  assert.equal(refIntDesc.filas[4].estadoPresupuesto, 'no_determinado');
  // 46 * (8/40) = 9.20 -> 10 plazas completas estimadas
  assert.equal(refIntDesc.filas[4].personalEquivalenteConservarBase, 9.2);
  assert.equal(refIntDesc.filas[4].plazasCompletasAdicionales, 10);
});

test('14. Comparativa 2026–2030: demanda desconocida sin falsos ceros, demanda provisional, agregación parcial y déficit cero legítimo', () => {
  const econValido = { ...baseline.parametros_default.economico, pct_nuevas_plazas: 80 };

  // A) Demanda desconocida (ninguna localidad configurada)
  const proyDesc = engine.proyectarEscenarios(clone(baseline.localidades), 'all', baseline.escenarios_jornada, defaultParams(), econValido);
  assert.equal(proyDesc.every((r) => r.estadoDemandaAlcance === 'desconocida'), true);
  assert.equal(proyDesc.every((r) => r.deficitEsCeroLegitimo === false), true);
  assert.equal(proyDesc.every((r) => r.costoConocido === false), true);

  // B) Demanda provisional (sin validar) -> nunca marca deficitEsCeroLegitimo aunque déficit sea 0
  const locsProv = clone(baseline.localidades);
  locsProv[0].demanda = { configurada: true, validada: false, ...clone(locsProv[0].demanda_referencia) };
  const proyProv = engine.proyectarEscenarios(locsProv, 1, baseline.escenarios_jornada, defaultParams(), econValido);
  assert.equal(proyProv.every((r) => r.estadoDemandaAlcance === 'provisional'), true);
  assert.equal(proyProv.every((r) => r.deficitEsCeroLegitimo === false), true);

  // C) Agregación parcial (1 de 9 localidades validadas en vista de red) -> identifica alcance parcial y nunca marca cero definitivo de red
  const locsParcial = clone(baseline.localidades);
  const esc12 = engine.construirFranjasEscenarioRapido(12, 6, '07:00', '19:00');
  esc12.turnos.forEach((t) => { t.puestos_requeridos = [{ puesto_id: 4, nombre: 'Despachador', posiciones: 1 }]; });
  locsParcial[0].demanda = { configurada: true, validada: true, fuente: 'configurada_usuario', ...esc12, horas_especiales_semana: 0 };
  const proyParcial = engine.proyectarEscenarios(locsParcial, 'all', baseline.escenarios_jornada, defaultParams(), econValido);
  assert.equal(proyParcial[0].estadoDemandaAlcance, 'parcial');
  assert.equal(proyParcial[0].localidadesConDemandaValidada, 1);
  assert.equal(proyParcial[0].totalLocalidadesAlcance, 9);
  assert.match(proyParcial[0].alcanceDemandaTexto, /1 de 9/);
  assert.equal(proyParcial[0].deficitEsCeroLegitimo, false);

  // D) Demanda completa validada con déficit 0 legítimo (vista individual de la estación validada con suficiente capacidad)
  const proyVal = engine.proyectarEscenarios(locsParcial, 1, baseline.escenarios_jornada, defaultParams(), econValido);
  assert.equal(proyVal[0].estadoDemandaAlcance, 'validada');
  assert.equal(proyVal[0].deficitLocalizado, 0);
  assert.equal(proyVal[0].deficitEsCeroLegitimo, true);
  assert.equal(proyVal[0].estadoCosto, 'cero_calculado');

  // E) Demanda completa validada con déficit > 0 y costos económicos en 0 (inválidos) -> costo desconocido
  const sampleDef = buildValidatedSampleLocalities();
  sampleDef[0].personal_fijo = 2;
  sampleDef[0].comodines_asignados = 0;
  const econInvalido = { costo_mensual_plaza: 0, carga_patronal_pct: 28, costo_hora_adicional: 0, costo_incorporacion: 0, pct_nuevas_plazas: 80 };
  const proySinCosto = engine.proyectarEscenarios(sampleDef, 1, baseline.escenarios_jornada, defaultParams({ comodinesTotales: 0 }), econInvalido);
  assert.ok(proySinCosto[0].deficitLocalizado > 0);
  assert.equal(proySinCosto[0].costoConocido, false);
  assert.equal(proySinCosto[0].estadoCosto, 'desconocido');
});

test('15. Refinamiento ejecutivo UI: terminología ejecutiva, 7 columnas uniformes de descansos, franjas compactas y fecha de padrón vigente', () => {
  // Tarjeta ejecutiva de capacidad referencial en Resumen
  assert.match(viewSource, /data-coverage-reference-capacity-card/);
  assert.match(viewSource, /Proyección ejecutiva de capacidad laboral referencial 2026–2030/);
  assert.match(viewSource, /No implica contratación obligatoria/);

  // Comparativa con aviso de alcance y sin falsos ceros verdes
  assert.match(viewSource, /data-coverage-comparativa-scope-notice/);
  assert.match(viewSource, /row\.deficitEsCeroLegitimo \? 'text-success'/);
  assert.match(viewSource, /Pendiente de validar/);
  assert.match(viewSource, /No determinado/);

  // Distribución semanal de descansos: 7 columnas uniformes en escritorio (flex-lg-nowrap + col-lg)
  assert.match(viewSource, /data-coverage-weekly-rest-grid/);
  assert.match(viewSource, /row g-2 flex-lg-nowrap/);
  assert.match(viewSource, /col-6 col-sm-4 col-md-3 col-lg/);

  // Franjas compactas
  assert.match(viewSource, /data-coverage-franjas-list/);

  // Terminología ejecutiva obligatoria y ausencia de etiquetas anteriores
  assert.match(viewSource, /Datos institucionales/);
  assert.match(viewSource, /Modo simulación/);
  assert.match(viewSource, /Jornada semanal simulada/);
  assert.match(viewSource, /Horas de cobertura faltantes/);
  assert.match(viewSource, /Personal adicional estimado/);
  assert.match(viewSource, /Costos de personal/);
  assert.match(viewSource, /Guardar escenario temporal/);
  assert.doesNotMatch(viewSource, /Datos reales \(solo lectura\)/);
  assert.doesNotMatch(viewSource, /Simulación aislada/);
  assert.doesNotMatch(viewSource, /Jornada ordinaria individual referencial/);
  assert.doesNotMatch(viewSource, />Déficit localizado</);
  assert.doesNotMatch(viewSource, /Parámetros económicos capturados/);

  // Etiquetado de padrón vigente vs semana de programación
  assert.match(viewSource, /Padrón vigente al/);
  assert.match(viewSource, /Padrón vigente \(no histórico\)/);
  assert.ok(baseline.meta.padron_fecha_referencia);
  assert.equal(baseline.meta.padron_es_vigente_actual, true);
  assert.equal(typeof baseline.meta.semana_contiene_fecha_padron, 'boolean');
});
