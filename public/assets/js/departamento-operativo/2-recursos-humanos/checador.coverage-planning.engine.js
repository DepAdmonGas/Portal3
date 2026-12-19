/*
 * Motor puro de simulación para Planeación de cobertura (Portal3 · Checador · JL06.2.1).
 * Sin dependencias del DOM; reutilizable en navegador y pruebas automatizadas con Node.js.
 *
 * Principios obligatorios:
 * - No inventar demanda operativa ni asumir 24 horas en localidades sin configurar.
 * - No promover programación semanal parcial a demanda operativa validada ni concluir
 *   suficiencia operativa sin validación explícita.
 * - Preservar fielmente horas observadas de la programación semanal real sin extrapolar picos.
 * - Distinguir simultaneidad operativa normal entre puestos vs huecos reales de reloj vs
 *   conflictos de un mismo colaborador.
 * - Separar Cobertura por horas vs Cobertura por puesto y turno, sin sustituir puestos
 *   específicos con personal sin puesto asignado ni asumir intercambiabilidad de comodines.
 * - Diferenciar cero calculado de información desconocida o pendiente de validar.
 */
(function (root, factory) {
  if (typeof module === 'object' && module.exports) {
    module.exports = factory();
  } else {
    root.ChecadorCoveragePlanningEngine = factory();
  }
})(typeof self !== 'undefined' ? self : this, function () {
  'use strict';

  const DIAS_SEMANA = ['Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb', 'Dom'];
  const SEMANAS_POR_MES = 4.3333;

  const CLASIFICACION_JORNADAS = {
    diurna: {
      clave: 'diurna',
      etiqueta: 'Diurna',
      referenciaDiaria: 8,
      badgeClass: 'bg-primary-subtle text-primary border border-primary-subtle'
    },
    mixta: {
      clave: 'mixta',
      etiqueta: 'Mixta',
      referenciaDiaria: 7.5,
      badgeClass: 'bg-info-subtle text-info border border-info-subtle'
    },
    nocturna: {
      clave: 'nocturna',
      etiqueta: 'Nocturna',
      referenciaDiaria: 7,
      badgeClass: 'bg-dark-subtle text-body border border-secondary-subtle'
    },
    por_determinar: {
      clave: 'por_determinar',
      etiqueta: 'Por determinar',
      referenciaDiaria: null,
      badgeClass: 'bg-secondary-subtle text-body-secondary border'
    }
  };

  function clamp(val, min, max) {
    const n = Number(val);
    if (!Number.isFinite(n)) return min;
    return Math.min(max, Math.max(min, n));
  }

  function cleanZero(n) {
    const num = Number(n);
    if (!Number.isFinite(num) || Math.abs(num) < 1e-9) return 0;
    return num;
  }

  function round1(n) {
    return cleanZero(Math.round(Number(n || 0) * 10) / 10);
  }

  function round2(n) {
    return cleanZero(Math.round(Number(n || 0) * 100) / 100);
  }

  function clasificarTurno(tipo) {
    const key = String(tipo || '').toLowerCase();
    return CLASIFICACION_JORNADAS[key] || CLASIFICACION_JORNADAS.por_determinar;
  }

  function horasEfectivasPorColaborador(horasJornada, ausentismoPct) {
    const jornada = clamp(horasJornada, 20, 60);
    const aus = clamp(ausentismoPct, 0, 35);
    return jornada * (1 - aus / 100);
  }

  /**
   * Extrae posiciones simultáneas de un turno (compatibilidad con puestos_requeridos y formato previo).
   */
  function posicionesDeTurno(turno) {
    if (Array.isArray(turno.puestos_requeridos) && turno.puestos_requeridos.length > 0) {
      return turno.puestos_requeridos.reduce((acc, pr) => acc + Math.max(0, Number(pr.posiciones || 0)), 0);
    }
    return Math.max(0, Number(turno.posiciones || 0));
  }

  /**
   * Parsea un reloj HH:MM a minutos desde 00:00 (0..1439).
   */
  function parseClockMinutes(clockStr) {
    if (typeof clockStr !== 'string') return null;
    const m = clockStr.trim().match(/^([01]?\d|2[0-3]):([0-5]\d)/);
    if (!m) return null;
    return parseInt(m[1], 10) * 60 + parseInt(m[2], 10);
  }

  function formatearMinutosReloj(totalMin) {
    const mod = ((Math.round(Number(totalMin || 0)) % 1440) + 1440) % 1440;
    const h = String(Math.floor(mod / 60)).padStart(2, '0');
    const m = String(mod % 60).padStart(2, '0');
    return h + ':' + m;
  }

  /**
   * Clasifica una franja horaria estrictamente a partir de minutos trabajados
   * dentro de la ventana nocturna referencial (20:00 a 06:00):
   * 0 min = diurna; 1..209 min = mixta; >= 210 min (3.5 h) = nocturna.
   */
  function clasificarIntervaloReloj(startMin, endMin) {
    if (startMin === null || endMin === null || endMin <= startMin) {
      return { tipo: 'por_determinar', cruzaMedianoche: false, minutosNocturnos: 0 };
    }
    let nocturnos = 0;
    const clampedEnd = Math.min(endMin, startMin + 1440);
    for (let m = startMin; m < clampedEnd; m++) {
      const mod = m % 1440;
      if (mod >= 20 * 60 || mod < 6 * 60) nocturnos++;
    }
    const cruzaMedianoche = Math.floor(startMin / 1440) !== Math.floor((clampedEnd - 1) / 1440) || clampedEnd > 1440;
    const tipo = nocturnos === 0 ? 'diurna' : (nocturnos < 210 ? 'mixta' : 'nocturna');
    return { tipo, cruzaMedianoche, minutosNocturnos: nocturnos };
  }

  /**
   * Construye propuestas editables de franjas de cobertura operativa (no jornadas individuales)
   * para escenarios rápidos (24 h/7 d, 16 h/7 d, 12 h/6 d o apertura/cierre personalizados).
   * NUNCA inventa puestos ni cantidades de personal: cada franja inicia con puesto y
   * posiciones pendientes de configurar explícitamente por Dirección de Operaciones.
   */
  function construirFranjasEscenarioRapido(horasDia, diasOp, horaApertura, horaCierre) {
    const dias = clamp(Math.round(Number(diasOp || 7)), 1, 7);
    let ventana = clamp(Number(horasDia || 24), 1, 24);
    let aperturaStr = typeof horaApertura === 'string' && parseClockMinutes(horaApertura) !== null
      ? horaApertura.trim().slice(0, 5)
      : (ventana === 12 ? '07:00' : '06:00');
    const startBase = parseClockMinutes(aperturaStr);
    let cierreStr = '';

    if (typeof horaCierre === 'string' && parseClockMinutes(horaCierre) !== null && ventana < 24) {
      const endExplicit = parseClockMinutes(horaCierre);
      let spanMin = endExplicit - startBase;
      if (spanMin <= 0) spanMin += 1440;
      ventana = clamp(round2(spanMin / 60), 1, 24);
      cierreStr = formatearMinutosReloj(startBase + Math.round(ventana * 60));
    } else {
      cierreStr = formatearMinutosReloj(startBase + Math.round(ventana * 60));
    }

    const crearFranja = (clave, nombre, sMin, durHoras) => {
      const durMin = Math.round(durHoras * 60);
      const eMin = sMin + durMin;
      const ini = formatearMinutosReloj(sMin);
      const fin = formatearMinutosReloj(eMin);
      const info = clasificarIntervaloReloj(sMin, eMin);
      return {
        clave,
        template_id: 0,
        nombre,
        hora_inicio: ini,
        hora_fin: fin,
        horario: ini + '–' + fin + (info.cruzaMedianoche ? ' (+1 día)' : ''),
        tipo: info.tipo,
        cruza_medianoche: info.cruzaMedianoche,
        horas: round2(durHoras),
        dias,
        modo_calculo: 'simulado_uniforme',
        puestos_requeridos: [
          { puesto_id: -1, nombre: 'Pendiente de configurar', posiciones: 0 }
        ]
      };
    };

    const turnos = [];
    if (Math.abs(ventana - 24) < 0.01) {
      aperturaStr = '06:00';
      cierreStr = '06:00';
      turnos.push(crearFranja('FR-MAT', 'Franja 1 · Matutino', 6 * 60, 8));
      turnos.push(crearFranja('FR-VES', 'Franja 2 · Vespertino', 14 * 60, 8));
      turnos.push(crearFranja('FR-NOC', 'Franja 3 · Nocturno', 22 * 60, 8));
    } else if (ventana > 16) {
      const numFranjas = 3;
      const baseH = round2(ventana / numFranjas);
      let cursor = startBase;
      const nombres = ['Franja 1 · Apertura', 'Franja 2 · Intermedia', 'Franja 3 · Cierre'];
      for (let i = 0; i < numFranjas; i++) {
        const dur = i === numFranjas - 1 ? round2(ventana - baseH * (numFranjas - 1)) : baseH;
        turnos.push(crearFranja('FR-' + (i + 1), nombres[i], cursor, dur));
        cursor += Math.round(dur * 60);
      }
    } else if (ventana > 8) {
      const primeraH = round2(ventana / 2);
      const segundaH = round2(ventana - primeraH);
      turnos.push(crearFranja('FR-1', 'Franja 1 · Apertura', startBase, primeraH));
      turnos.push(crearFranja('FR-2', 'Franja 2 · Cierre', startBase + Math.round(primeraH * 60), segundaH));
    } else {
      turnos.push(crearFranja('FR-1', 'Franja 1 · Operación continua', startBase, ventana));
    }

    return {
      ventana_operacion_horas: round1(ventana),
      dias_operacion: dias,
      hora_apertura: aperturaStr,
      hora_cierre: cierreStr,
      turnos
    };
  }

  /**
   * Obtiene el intervalo de reloj [inicioMin, finMin] de un turno, usando la duración
   * configurada (horas) cuando el usuario la edita manualmente.
   */
  function intervaloTurnoMinutos(turno) {
    let startMin = parseClockMinutes(turno.hora_inicio);
    let endMin = parseClockMinutes(turno.hora_fin);
    if ((startMin === null || endMin === null) && typeof turno.horario === 'string') {
      const m = turno.horario.match(/([01]?\d|2[0-3]:[0-5]\d)\s*[–\-]\s*([01]?\d|2[0-3]:[0-5]\d)/);
      if (m) {
        startMin = parseClockMinutes(m[1]);
        endMin = parseClockMinutes(m[2]);
      }
    }
    if (startMin === null) return null;
    const durHoras = Math.max(0, Number(turno.horas || 0));
    if (durHoras > 0) {
      const durMin = Math.round(durHoras * 60);
      // Si el reloj original tenía descanso intermedio o coincide con durHoras, respetamos startMin + durMin
      // para reflejar fielmente reducciones/ampliaciones simuladas por el usuario en el control de duración.
      if (endMin !== null) {
        let clockSpan = endMin - startMin;
        if (clockSpan <= 0) clockSpan += 1440;
        if (Math.abs(clockSpan - durMin) <= 60) {
          return [startMin, startMin + durMin];
        }
      }
      return [startMin, startMin + durMin];
    }
    if (endMin === null) return null;
    if (endMin <= startMin) endMin += 1440;
    return [startMin, endMin];
  }

  /**
   * Analiza cobertura de reloj real (unión de intervalos en ciclo de 24 h = 1440 min)
   * y distingue simultaneidad operativa normal entre diferentes puestos vs huecos de reloj.
   */
  function analizarFranjasHorarias(turnos) {
    const timelineCount = new Uint16Array(1440);
    const timelinePositions = Array.from({ length: 1440 }, () => new Set());
    let intervalosValidos = 0;

    turnos.forEach((t, idx) => {
      const bounds = intervaloTurnoMinutos(t);
      if (!bounds) return;
      intervalosValidos++;
      const [start, end] = bounds;
      const puestosTurno = Array.isArray(t.puestos_requeridos) && t.puestos_requeridos.length > 0
        ? t.puestos_requeridos.map((pr) => Number(pr.puesto_id ?? -1) + ':' + String(pr.nombre || ''))
        : ['turno-' + idx];
      const clampedEnd = Math.min(end, start + 1440);
      for (let m = start; m < clampedEnd; m++) {
        const mod = m % 1440;
        timelineCount[mod] += 1;
        puestosTurno.forEach((pk) => timelinePositions[mod].add(pk));
      }
    });

    if (intervalosValidos === 0) {
      return {
        analizablePorReloj: false,
        horasCubiertasRelojDia: 0,
        horasSimultaneasDia: 0,
        tieneSimultaneidadNormal: false,
        picoFranjasSimultaneas: 0,
        picoPuestosDistintosSimultaneos: 0
      };
    }

    let coveredMinutes = 0;
    let concurrentMinutes = 0;
    let maxFranjas = 0;
    let maxPuestos = 0;
    for (let m = 0; m < 1440; m++) {
      const c = timelineCount[m];
      if (c > 0) coveredMinutes++;
      if (c > 1) concurrentMinutes++;
      if (c > maxFranjas) maxFranjas = c;
      if (timelinePositions[m].size > maxPuestos) maxPuestos = timelinePositions[m].size;
    }

    return {
      analizablePorReloj: true,
      horasCubiertasRelojDia: round2(coveredMinutes / 60),
      horasSimultaneasDia: round2(concurrentMinutes / 60),
      tieneSimultaneidadNormal: concurrentMinutes > 0,
      picoFranjasSimultaneas: maxFranjas,
      picoPuestosDistintosSimultaneos: maxPuestos
    };
  }

  /**
   * Calcula la demanda operativa de una localidad respetando:
   * - Localidades sin configurar (no inventa 24 h).
   * - Referencia real exacta ('observado_diario'): preserva las horas observadas exactas
   *   sin extrapolar picos diarios a días inactivos (233 h reales = 233 h en referencia).
   * - Simultaneidad normal entre puestos vs huecos reales de ventana operativa explícita.
   */
  function calcularDemandaTurnos(estacion) {
    const demandaObj = estacion.demanda || null;
    const tieneConfigExplicita = demandaObj
      ? Boolean(demandaObj.configurada) && Array.isArray(demandaObj.turnos) && demandaObj.turnos.length > 0
      : Array.isArray(estacion.turnos) && estacion.turnos.length > 0;

    const conflictosMismoColaborador = Number(
      estacion.programacion_semanal && estacion.programacion_semanal.conflictos_mismo_colaborador
        ? estacion.programacion_semanal.conflictos_mismo_colaborador
        : 0
    );

    if (!tieneConfigExplicita) {
      return {
        demandaConfigurada: false,
        demandaValidada: false,
        esProgramacionParcialRef: Boolean(
          estacion.programacion_semanal && estacion.programacion_semanal.estado === 'parcial'
        ),
        fuenteDemanda: 'por_configurar',
        ventanaOperacionHoras: 0,
        tieneVentanaExplicita: false,
        diasOperacion: 0,
        sumaHorasDiaTurnos: 0,
        horasCubiertasRelojDia: 0,
        horasSimultaneasDia: 0,
        tieneSimultaneidadNormal: false,
        picoFranjasSimultaneas: 0,
        picoPuestosDistintosSimultaneos: 0,
        conflictosMismoColaborador,
        huecoHorasDia: 0,
        detalleHuecosPorDia: [],
        diasConHuecoOperativo: 0,
        requeridosPorDia: [0, 0, 0, 0, 0, 0, 0],
        solapamientoHorasDia: 0,
        tieneHueco: false,
        tieneSolapamiento: false,
        horasPorTurnos: 0,
        horasHuecoSemana: 0,
        horasSolapamientoSemana: 0,
        horasEspecialesSemana: 0,
        horasRequeridas: 0,
        turnosRequeridos: 0,
        puestosDiariosTotales: 0,
        estadoVentana: 'por_configurar',
        conteoClasificacion: { diurna: 0, mixta: 0, nocturna: 0, por_determinar: 0 },
        riesgosDuracionTurnos: [],
        tieneRiesgoDuracionTurno: false,
        demandaPorPuesto: []
      };
    }

    const turnos = demandaObj ? demandaObj.turnos : estacion.turnos;
    const fuenteDemanda = demandaObj ? (demandaObj.fuente || 'configurada_usuario') : 'configurada_usuario';
    // La demanda únicamente es validada si se marcó explícitamente como validada
    // (o en fixtures heredados sin objeto demanda explícito donde siempre representa escenario validado).
    const demandaValidada = demandaObj ? Boolean(demandaObj.validada === true) : true;
    const esProgramacionParcialRef = Boolean(
      (demandaObj && demandaObj.es_programacion_parcial) ||
      (fuenteDemanda === 'referencia_programacion_real' &&
        estacion.programacion_semanal &&
        estacion.programacion_semanal.estado === 'parcial')
    );

    const ventanaRaw = Number(
      demandaObj ? (demandaObj.ventana_operacion_horas || 0) : (estacion.ventana_operacion_horas || 0)
    );
    const tieneVentanaExplicita = ventanaRaw > 0;
    const ventanaOperacionHoras = tieneVentanaExplicita ? round1(ventanaRaw) : 0;

    const diasOperacion = Math.max(
      1,
      Number((demandaObj ? demandaObj.dias_operacion : estacion.dias_operacion) || 7)
    );
    const horasEspecialesSemana = Math.max(
      0,
      Number((demandaObj ? demandaObj.horas_especiales_semana : 0) || 0)
    );

    let horasPorTurnos = 0;
    let turnosRequeridos = 0;
    let sumaHorasDiaTurnos = 0;
    let puestosDiariosTotales = 0;
    const conteoClasificacion = { diurna: 0, mixta: 0, nocturna: 0, por_determinar: 0 };
    const riesgosDuracionTurnos = [];
    const puestosReqMap = {};

    turnos.forEach((t) => {
      const h = Math.max(0, Number(t.horas || 0));
      const p = posicionesDeTurno(t);
      const d = Math.max(1, Number(t.dias || diasOperacion));
      const info = clasificarTurno(t.tipo);
      const esObservadoDiario = t.modo_calculo === 'observado_diario';

      conteoClasificacion[info.clave] = (conteoClasificacion[info.clave] || 0) + 1;
      sumaHorasDiaTurnos += h;
      puestosDiariosTotales += p;

      if (info.referenciaDiaria !== null && h > info.referenciaDiaria + 0.01) {
        riesgosDuracionTurnos.push({
          clave: t.clave || t.nombre,
          nombre: t.nombre || 'Turno',
          tipo: info.etiqueta,
          horasFranja: round1(h),
          referenciaIndividual: info.referenciaDiaria,
          excesoHoras: round1(h - info.referenciaDiaria)
        });
      }

      if (Array.isArray(t.puestos_requeridos) && t.puestos_requeridos.length > 0) {
        let turnoHorasTotal = 0;
        let turnoTurnosTotal = 0;
        t.puestos_requeridos.forEach((pr) => {
          const posId = Number(pr.puesto_id ?? -1);
          const posNombre = String(pr.nombre || (posId === 0 ? 'Sin puesto asignado' : 'Pendiente de configurar'));
          const posCant = Math.max(0, Number(pr.posiciones || 0));
          if (posCant <= 0) return;

          // En modo observado_diario (referencia real M03), respetar los turnos observados exactos
          // sin extrapolar el pico diario a días con menor o nula asignación.
          let prTurnosSem = posCant * d;
          let prHorasSem = h * posCant * d;
          if (esObservadoDiario) {
            if (Array.isArray(pr.por_dia) && pr.por_dia.length > 0) {
              prTurnosSem = pr.por_dia.reduce((a, v) => a + Math.max(0, Number(v || 0)), 0);
              prHorasSem = pr.horas_observadas_semana !== undefined
                ? Number(pr.horas_observadas_semana)
                : prTurnosSem * h;
            } else if (Number(pr.turnos_semana_observados || 0) > 0) {
              prTurnosSem = Number(pr.turnos_semana_observados);
              prHorasSem = pr.horas_observadas_semana !== undefined
                ? Number(pr.horas_observadas_semana)
                : prTurnosSem * h;
            }
          }

          turnoHorasTotal += prHorasSem;
          turnoTurnosTotal += prTurnosSem;

          const key = posId + '::' + posNombre;
          if (!puestosReqMap[key]) {
            puestosReqMap[key] = {
              puesto_id: posId,
              nombre: posNombre,
              horasRequeridas: 0,
              picoSimultaneo: 0,
              diasCobertura: 0,
              turnosSemana: 0
            };
          }
          puestosReqMap[key].horasRequeridas += prHorasSem;
          puestosReqMap[key].turnosSemana += prTurnosSem;
          const diasPr = esObservadoDiario && Number(pr.dias_observados || 0) > 0 ? Number(pr.dias_observados) : d;
          if (diasPr > puestosReqMap[key].diasCobertura) {
            puestosReqMap[key].diasCobertura = diasPr;
          }
          if (posCant > puestosReqMap[key].picoSimultaneo) {
            puestosReqMap[key].picoSimultaneo = posCant;
          }
        });
        horasPorTurnos += turnoHorasTotal;
        turnosRequeridos += turnoTurnosTotal;
      } else {
        const obsTurnos = esObservadoDiario && Number(t.turnos_semana_observados || 0) > 0
          ? Number(t.turnos_semana_observados)
          : p * d;
        const obsHoras = esObservadoDiario && t.horas_observadas_semana !== undefined
          ? Number(t.horas_observadas_semana)
          : h * obsTurnos;
        horasPorTurnos += obsHoras;
        turnosRequeridos += obsTurnos;
      }
    });

    // Calcular requerimientos por día (Lun..Dom) y detectar huecos por día operativo
    const requeridosPorDia = [0, 0, 0, 0, 0, 0, 0];
    const detalleHuecosPorDia = [];
    for (let dIdx = 0; dIdx < 7; dIdx++) {
      const turnosDia = [];
      let reqDia = 0;
      turnos.forEach((t) => {
        const esObs = t.modo_calculo === 'observado_diario';
        const activoEsteDia = esObs && Array.isArray(t.por_dia)
          ? Number(t.por_dia[dIdx] || 0) > 0
          : Number(t.dias || diasOperacion) > dIdx;
        if (!activoEsteDia) return;
        turnosDia.push(t);
        if (esObs && Array.isArray(t.por_dia)) {
          reqDia += Math.max(0, Number(t.por_dia[dIdx] || 0));
        } else {
          reqDia += posicionesDeTurno(t);
        }
      });
      requeridosPorDia[dIdx] = reqDia;

      if (tieneVentanaExplicita && dIdx < diasOperacion) {
        const relojDia = analizarFranjasHorarias(turnosDia);
        const sumaDia = turnosDia.reduce((acc, t) => acc + Math.max(0, Number(t.horas || 0)), 0);
        const cubiertasDia = relojDia.analizablePorReloj ? relojDia.horasCubiertasRelojDia : sumaDia;
        const huecoDia = round2(Math.max(0, ventanaOperacionHoras - cubiertasDia));
        if (huecoDia > 0.01) {
          detalleHuecosPorDia.push({
            dia: DIAS_SEMANA[dIdx],
            horasCubiertas: round2(cubiertasDia),
            huecoHoras: huecoDia
          });
        }
      }
    }

    const reloj = analizarFranjasHorarias(turnos);

    // Hueco real de reloj: solo se calcula si existe una ventana operativa explícita (> 0).
    // Si los turnos tienen reloj válido, se usa horasCubiertasRelojDia; si no, sumaHorasDiaTurnos.
    const coberturaDiariaEfectiva = reloj.analizablePorReloj ? reloj.horasCubiertasRelojDia : sumaHorasDiaTurnos;
    const huecoHorasDia = tieneVentanaExplicita
      ? round2(Math.max(0, ventanaOperacionHoras - coberturaDiariaEfectiva))
      : 0;
    const tieneHuecoOperativo = huecoHorasDia > 0.01 || detalleHuecosPorDia.length > 0;

    // Ya NO tratamos la simultaneidad normal entre puestos diferentes como "traslape" erróneo.
    const solapamientoHorasDia = 0;

    let horasHuecoSemana = 0;
    if (huecoHorasDia > 0.01 && turnos.length > 0) {
      const fraccionBase = ventanaOperacionHoras / turnos.length;
      const faltantes = turnos.map((t) => ({
        faltante: Math.max(0, fraccionBase - Number(t.horas || 0)),
        posiciones: Math.max(1, posicionesDeTurno(t)),
        dias: Math.max(1, Number(t.dias || diasOperacion))
      }));
      const sumaFaltantes = faltantes.reduce((acc, f) => acc + f.faltante, 0);
      if (sumaFaltantes > 0) {
        const factorEscala = huecoHorasDia / sumaFaltantes;
        horasHuecoSemana = faltantes.reduce(
          (acc, f) => acc + f.faltante * factorEscala * f.posiciones * f.dias,
          0
        );
      } else {
        const minPos = Math.min(...turnos.map((t) => Math.max(1, posicionesDeTurno(t))));
        horasHuecoSemana = huecoHorasDia * minPos * diasOperacion;
      }
    }

    const horasRequeridas = horasPorTurnos + horasHuecoSemana + horasEspecialesSemana;
    let estadoVentana = 'sin_ventana_definida';
    if (tieneVentanaExplicita) {
      estadoVentana = tieneHuecoOperativo ? 'hueco' : 'completa';
    } else if (reloj.tieneSimultaneidadNormal) {
      estadoVentana = 'simultaneidad_normal';
    }

    const demandaPorPuesto = Object.values(puestosReqMap).map((item) => ({
      ...item,
      horasRequeridas: round2(item.horasRequeridas)
    }));

    return {
      demandaConfigurada: true,
      demandaValidada,
      esProgramacionParcialRef,
      fuenteDemanda,
      ventanaOperacionHoras,
      tieneVentanaExplicita,
      diasOperacion,
      sumaHorasDiaTurnos: round2(sumaHorasDiaTurnos),
      horasCubiertasRelojDia: reloj.horasCubiertasRelojDia,
      horasSimultaneasDia: reloj.horasSimultaneasDia,
      tieneSimultaneidadNormal: reloj.tieneSimultaneidadNormal,
      picoFranjasSimultaneas: reloj.picoFranjasSimultaneas,
      picoPuestosDistintosSimultaneos: reloj.picoPuestosDistintosSimultaneos,
      conflictosMismoColaborador,
      huecoHorasDia,
      detalleHuecosPorDia,
      diasConHuecoOperativo: detalleHuecosPorDia.length,
      requeridosPorDia,
      solapamientoHorasDia,
      tieneHueco: tieneHuecoOperativo,
      tieneSolapamiento: false,
      horasPorTurnos: round2(horasPorTurnos),
      horasHuecoSemana: round2(horasHuecoSemana),
      horasSolapamientoSemana: 0,
      horasEspecialesSemana: round2(horasEspecialesSemana),
      horasRequeridas: round2(horasRequeridas),
      turnosRequeridos,
      puestosDiariosTotales,
      estadoVentana,
      conteoClasificacion,
      riesgosDuracionTurnos,
      tieneRiesgoDuracionTurno: riesgosDuracionTurnos.length > 0,
      demandaPorPuesto
    };
  }

  /**
   * Valida estrictamente un escenario simulado antes de permitir marcarlo como "Demanda validada".
   * La validación aplica exclusivamente a la simulación; nunca aprueba ni modifica programación real.
   */
  function validarEscenarioDemanda(estacion, demandaPrevia) {
    const errores = [];
    const dObj = estacion && estacion.demanda ? estacion.demanda : null;
    const demanda = demandaPrevia || calcularDemandaTurnos(estacion || {});

    if (!dObj || !dObj.configurada || !Array.isArray(dObj.turnos) || dObj.turnos.length === 0) {
      errores.push('Configura al menos una franja de cobertura antes de validar el escenario.');
      return { valida: false, errores };
    }

    const ventana = Number(dObj.ventana_operacion_horas || 0);
    if (!Number.isFinite(ventana) || ventana < 1 || ventana > 24) {
      errores.push('Define la ventana de operación diaria (entre 1 y 24 horas/día).');
    }

    const diasOp = Number(dObj.dias_operacion || 0);
    if (!Number.isInteger(diasOp) || diasOp < 1 || diasOp > 7) {
      errores.push('Define los días de operación por semana (1 a 7 días).');
    }

    dObj.turnos.forEach((t, idx) => {
      const etiqueta = t.nombre || ('Franja ' + (idx + 1));
      const h = Number(t.horas || 0);
      const d = Number(t.dias || 0);
      if (!Number.isFinite(h) || h <= 0 || h > 24) {
        errores.push('Define una duración válida (1 a 24 h) en «' + etiqueta + '».');
      }
      if (!Number.isInteger(d) || d < 1 || d > 7) {
        errores.push('Define días de cobertura válidos (1 a 7 días) en «' + etiqueta + '».');
      }
      if (!intervaloTurnoMinutos(t)) {
        errores.push('Define un horario de inicio y fin válido (HH:MM) en «' + etiqueta + '».');
      }

      const puestos = Array.isArray(t.puestos_requeridos) ? t.puestos_requeridos : [];
      if (puestos.length === 0) {
        errores.push('Agrega al menos un puesto institucional requerido en «' + etiqueta + '».');
      } else {
        const vistos = new Set();
        puestos.forEach((pr) => {
          const pid = Number(pr.puesto_id ?? -1);
          const cant = Number(pr.posiciones || 0);
          if (pid <= 0) {
            errores.push('Selecciona un puesto institucional válido en «' + etiqueta + '» (no puede quedar pendiente ni sin puesto asignado).');
          } else if (vistos.has(pid)) {
            errores.push('Elimina el puesto duplicado («' + (pr.nombre || pid) + '») en «' + etiqueta + '».');
          } else {
            vistos.add(pid);
          }
          if (!Number.isInteger(cant) || cant < 1) {
            errores.push('Indica al menos 1 posición requerida en «' + etiqueta + '»' + (pid > 0 ? ' para ' + (pr.nombre || 'el puesto') : '') + '.');
          }
        });
      }
    });

    if (ventana >= 1 && ventana <= 24) {
      if (demanda.huecoHorasDia > 0.01) {
        errores.push('Resuelve el hueco operativo de ' + round1(demanda.huecoHorasDia) + ' h/día respecto a la ventana de ' + round1(ventana) + ' h/día.');
      } else if (Array.isArray(demanda.detalleHuecosPorDia) && demanda.detalleHuecosPorDia.length > 0) {
        const diasStr = demanda.detalleHuecosPorDia.map((x) => x.dia + ' (-' + round1(x.huecoHoras) + ' h)').join(', ');
        errores.push('Existen días de operación con hueco horario sin cubrir: ' + diasStr + '.');
      }
    }

    return {
      valida: errores.length === 0,
      errores: Array.from(new Set(errores))
    };
  }

  function reconciliarComodines(estaciones, comodinesTotales, horasJornada) {
    const limite = Math.max(0, Math.floor(Number(comodinesTotales || 0)));
    const copia = estaciones.map((s) => ({
      ...s,
      comodines_asignados: Math.max(0, Math.floor(Number(s.comodines_asignados || 0)))
    }));

    const asignados = copia.reduce((acc, s) => acc + s.comodines_asignados, 0);
    let exceso = asignados - limite;
    if (exceso > 0) {
      const indicesOrdenados = copia
        .map((s, idx) => {
          const dem = calcularDemandaTurnos(s).horasRequeridas;
          const personal = Number(s.personal_fijo ?? s.personal_disponible ?? 0);
          const cap = personal * Number(horasJornada || 44);
          return { idx, deficit: dem - cap };
        })
        .sort((a, b) => a.deficit - b.deficit);

      for (const item of indicesOrdenados) {
        while (exceso > 0 && copia[item.idx].comodines_asignados > 0) {
          copia[item.idx].comodines_asignados -= 1;
          exceso -= 1;
        }
      }
    }
    return copia;
  }

  /**
   * Cobertura por puesto y turno (antes Nivel B):
   * - No usa personal "Sin puesto asignado" como sustituto automático de puestos específicos.
   * - No asume que los comodines son intercambiables entre puestos sin evidencia de elegibilidad.
   * - Si la demanda no está validada o existen puestos sin definir/evidencia insuficiente,
   *   reporta "Pendiente de verificar" en lugar de "Comprobada".
   */
  function evaluarCoberturaEfectiva(estacion, demanda, params, horasEf) {
    const comodinesAsignados = Math.max(0, Math.floor(Number(estacion.comodines_asignados || 0)));

    if (!demanda.demandaConfigurada) {
      return {
        verificable: false,
        estado: 'por_configurar',
        etiqueta: 'Demanda por configurar',
        puestosEvaluados: [],
        puestosConDeficit: 0,
        puestosPendientesConfigurar: 0,
        deficitHorasPorPuesto: 0,
        diasConBrecha: 0,
        comodinesElegibilidadPendiente: comodinesAsignados > 0,
        completamenteCubierta: false
      };
    }

    const puestosReales = Array.isArray(estacion.puestos) ? estacion.puestos : [];
    const dispById = {};
    puestosReales.forEach((p) => {
      const pid = Number(p.id || 0);
      // Nunca usar personal sin puesto asignado (id=0) para cubrir puestos específicos (>0)
      dispById[pid] = Number(p.cantidad || 0);
    });

    const puestosEvaluados = (demanda.demandaPorPuesto || []).map((req) => {
      const pid = Number(req.puesto_id ?? -1);
      const esPuestoDesconocido = pid <= 0;
      // Para puesto desconocido (puesto_id = -1 o 0), mostramos plantilla sin puesto solo de referencia
      // pero nunca declaramos el puesto "cubierto": queda pendiente de configurar/verificar.
      const disponibles = pid > 0 ? (dispById[pid] || 0) : (pid === 0 ? (dispById[0] || 0) : 0);
      const capacidadPuesto = round2(disponibles * horasEf);
      const deficitPuesto = round2(Math.max(0, req.horasRequeridas - capacidadPuesto));
      const excedentePuesto = round2(Math.max(0, capacidadPuesto - req.horasRequeridas));
      const plazasPuesto = deficitPuesto > 0.01 && horasEf > 0 ? Math.ceil(deficitPuesto / horasEf) : 0;

      let estadoPuesto = 'cubierto';
      if (esPuestoDesconocido) {
        estadoPuesto = 'pendiente_configurar';
      } else if (deficitPuesto > 0.01 || disponibles < req.picoSimultaneo) {
        estadoPuesto = 'deficit';
      } else if (!demanda.demandaValidada) {
        estadoPuesto = 'pendiente_verificar';
      }

      return {
        puesto_id: pid,
        nombre: esPuestoDesconocido
          ? (pid === 0 ? 'Sin puesto asignado (pendiente de configurar)' : 'Puesto pendiente de configurar')
          : req.nombre,
        esPuestoDesconocido,
        disponibles,
        picoSimultaneo: req.picoSimultaneo,
        diasCobertura: req.diasCobertura || demanda.diasOperacion || 0,
        horasRequeridas: req.horasRequeridas,
        capacidadEstimada: capacidadPuesto,
        deficitHoras: deficitPuesto,
        excedenteHoras: excedentePuesto,
        plazasEnteras: plazasPuesto,
        estado: estadoPuesto
      };
    });

    const matriz = calcularMatrizSemanalDescansos(estacion, params, demanda);
    const diasConBrecha = matriz.filter((d) => d.brecha < 0).length;
    const puestosConDeficit = puestosEvaluados.filter((p) => p.estado === 'deficit').length;
    const puestosPendientesConfigurar = puestosEvaluados.filter((p) => p.esPuestoDesconocido).length;
    const deficitHorasPorPuesto = round2(puestosEvaluados.reduce((acc, p) => acc + p.deficitHoras, 0));
    const verificable = puestosEvaluados.length > 0;

    let estado = 'pendiente_verificar';
    let etiqueta = 'Pendiente de verificar';

    if (!verificable) {
      estado = 'pendiente_verificar';
      etiqueta = 'Pendiente de verificar (sin desglose por puesto)';
    } else if (puestosConDeficit > 0 || demanda.tieneHueco || diasConBrecha > 0 || demanda.conflictosMismoColaborador > 0) {
      estado = 'con_brecha';
      etiqueta = 'Brecha por puesto, día o franja';
    } else if (!demanda.demandaValidada || puestosPendientesConfigurar > 0 || comodinesAsignados > 0) {
      estado = 'pendiente_verificar';
      etiqueta = !demanda.demandaValidada
        ? 'Pendiente de verificar (demanda no validada)'
        : (puestosPendientesConfigurar > 0
            ? 'Pendiente de verificar (puestos sin definir)'
            : 'Pendiente de verificar (elegibilidad de comodines)');
    } else {
      estado = 'comprobada';
      etiqueta = 'Cobertura por puesto y turno comprobada';
    }

    return {
      verificable,
      estado,
      etiqueta,
      puestosEvaluados,
      puestosConDeficit,
      puestosPendientesConfigurar,
      deficitHorasPorPuesto,
      diasConBrecha,
      comodinesElegibilidadPendiente: comodinesAsignados > 0,
      completamenteCubierta: estado === 'comprobada'
    };
  }

  /**
   * Evalúa una localidad separando:
   * - Personal activo real vs personal programado vs horas programadas reales.
   * - Demanda operativa validada vs demanda simulada provisional.
   * - Cobertura por horas vs Cobertura por puesto y turno.
   */
  function evaluarEstacion(estacion, params) {
    const horasJornada = clamp(params.horasSemanales, 20, 60);
    const ausentismoPct = clamp(params.ausentismoPct, 0, 35);
    const eficienciaComPct = clamp(params.eficienciaComodinesPct ?? 95, 50, 100);
    const pctNuevasPlazas = clamp(params.pctNuevasPlazas ?? 100, 0, 100);
    const alpha = pctNuevasPlazas / 100;

    const horasEf = horasEfectivasPorColaborador(horasJornada, ausentismoPct);
    const horasPorComodin = horasEf * (eficienciaComPct / 100);
    const demanda = calcularDemandaTurnos(estacion);

    const personalFijo = Math.max(0, Math.floor(Number(estacion.personal_fijo ?? estacion.personal_disponible ?? 0)));
    const comodinesAsignados = Math.max(0, Math.floor(Number(estacion.comodines_asignados || 0)));
    const capacidadFija = round2(personalFijo * horasEf);
    const capacidadComodines = round2(comodinesAsignados * horasPorComodin);
    const capacidadTotal = round2(capacidadFija + capacidadComodines);

    const prog = estacion.programacion_semanal || null;
    const horasProgramadasReales = prog ? round1(prog.horas_programadas_semana || 0) : 0;
    const personalProgramado = prog ? Number(prog.trabajadores_programados || 0) : 0;
    const estadoProgramacion = prog ? String(prog.estado || 'sin_programacion') : 'sin_programacion';

    const coberturaEfectiva = evaluarCoberturaEfectiva(estacion, demanda, params, horasEf);

    if (!demanda.demandaConfigurada) {
      const esParcial = estadoProgramacion === 'parcial';
      return {
        ...estacion,
        personal_fijo: personalFijo,
        personal_disponible: personalFijo,
        personalProgramado,
        estadoProgramacion,
        comodines_asignados: comodinesAsignados,
        personalTotalEstacion: personalFijo + comodinesAsignados,
        ...demanda,
        horasProgramadasReales,
        capacidadFija,
        capacidadComodines,
        capacidadTotal,
        capacidadPotencialEstimada: capacidadTotal,
        horasCubiertas: 0,
        deficitHoras: 0,
        excedenteHoras: 0,
        excedenteValidadoHoras: 0,
        excedenteProvisionalHoras: 0,
        balanceHoras: 0,
        horasPorPlazas: 0,
        horasCubiertasPorPlazasEnteras: 0,
        horasAdicionalesEstrategia: 0,
        personalEquivalente: 0,
        personalEquivalentePlazas: 0,
        plazasContratacionCompleta: 0,
        plazasEnteras: 0,
        coberturaRaw: null,
        coberturaPct: null,
        coberturaProvisionalPct: null,
        coberturaEfectiva,
        estadoDemanda: esParcial ? 'pendiente_validar' : 'por_configurar',
        estado: esParcial ? 'pendiente_validar' : 'por_configurar',
        estadoLabel: esParcial ? 'Demanda pendiente de validar' : 'Demanda por configurar'
      };
    }

    const horasCubiertas = round2(Math.min(demanda.horasRequeridas, capacidadTotal));
    const deficitHoras = round2(Math.max(0, demanda.horasRequeridas - capacidadTotal));
    const excedenteHorasRaw = round2(Math.max(0, capacidadTotal - demanda.horasRequeridas));
    const excedenteValidadoHoras = demanda.demandaValidada ? excedenteHorasRaw : 0;
    const excedenteProvisionalHoras = demanda.demandaValidada ? 0 : excedenteHorasRaw;
    const balanceHoras = round2(excedenteValidadoHoras - deficitHoras);

    const personalEquivalente = horasEf > 0 ? round2(deficitHoras / horasEf) : 0;
    const plazasContratacionCompleta = deficitHoras > 0.01 && horasEf > 0 ? Math.ceil(deficitHoras / horasEf) : 0;

    // Estrategia híbrida sin duplicar horas ya cubiertas por las plazas enteras simuladas:
    const horasObjetivoPlazas = round2(deficitHoras * alpha);
    const personalEquivalentePlazas = horasEf > 0 ? round2(horasObjetivoPlazas / horasEf) : 0;
    const plazasEnteras = horasObjetivoPlazas > 0.01 && horasEf > 0 ? Math.ceil(horasObjetivoPlazas / horasEf) : 0;
    const horasCubiertasPorPlazasEnteras = round2(plazasEnteras * horasEf);
    const horasAdicionalesEstrategia = round2(Math.max(0, deficitHoras - horasCubiertasPorPlazasEnteras));

    const coberturaRaw = demanda.horasRequeridas > 0 ? (capacidadTotal / demanda.horasRequeridas) * 100 : null;
    const coberturaCalculadaPct = demanda.horasRequeridas > 0 ? round1((horasCubiertas / demanda.horasRequeridas) * 100) : null;

    // Si la demanda NO está validada, nunca declaramos "Cubierta" ni "100% cobertura validada"
    let estado = 'pendiente_validar';
    let estadoLabel = 'Demanda pendiente de validar';

    if (!demanda.demandaValidada) {
      if (deficitHoras > 0.01) {
        estado = 'pendiente_validar';
        estadoLabel = 'Simulación provisional (con déficit)';
      } else if (coberturaEfectiva.estado === 'con_brecha') {
        estado = 'pendiente_validar';
        estadoLabel = 'Simulación provisional (brecha por puesto)';
      } else {
        estado = 'pendiente_validar';
        estadoLabel = 'Demanda pendiente de validar';
      }
    } else if (coberturaCalculadaPct < 92) {
      estado = 'deficit';
      estadoLabel = 'Déficit crítico';
    } else if (coberturaCalculadaPct < 99.5 || deficitHoras > 0.01) {
      estado = 'riesgo';
      estadoLabel = 'Déficit parcial';
    } else if (demanda.tieneHueco) {
      estado = 'riesgo';
      estadoLabel = 'Hueco en franja horaria';
    } else if (coberturaEfectiva.estado === 'con_brecha') {
      estado = 'riesgo';
      estadoLabel = 'Brecha por puesto o turno';
    } else if (coberturaEfectiva.estado === 'pendiente_verificar') {
      estado = 'riesgo';
      estadoLabel = 'Horas cubiertas (puesto/turno pendiente)';
    } else {
      estado = 'cubierta';
      estadoLabel = 'Cobertura estimada completa';
    }

    return {
      ...estacion,
      personal_fijo: personalFijo,
      personal_disponible: personalFijo,
      personalProgramado,
      estadoProgramacion,
      comodines_asignados: comodinesAsignados,
      personalTotalEstacion: personalFijo + comodinesAsignados,
      ...demanda,
      horasProgramadasReales,
      capacidadFija,
      capacidadComodines,
      capacidadTotal,
      capacidadPotencialEstimada: capacidadTotal,
      horasCubiertas,
      deficitHoras,
      // Mantener excedenteHoras solo cuando la demanda está validada para no presentar excedentes falsos
      excedenteHoras: excedenteValidadoHoras,
      excedenteValidadoHoras,
      excedenteProvisionalHoras,
      balanceHoras,
      horasPorPlazas: horasObjetivoPlazas,
      horasCubiertasPorPlazasEnteras,
      horasAdicionalesEstrategia,
      personalEquivalente,
      personalEquivalentePlazas,
      plazasContratacionCompleta,
      plazasEnteras,
      coberturaRaw: demanda.demandaValidada && coberturaRaw !== null ? round1(coberturaRaw) : null,
      coberturaPct: demanda.demandaValidada ? coberturaCalculadaPct : null,
      coberturaProvisionalPct: coberturaCalculadaPct,
      coberturaEfectiva,
      estadoDemanda: demanda.demandaValidada ? 'validada' : 'pendiente_validar',
      estado,
      estadoLabel
    };
  }

  function consolidarResumen(todasEstaciones, alcanceEstacionId, params) {
    const comodinesTotalesRed = Math.max(0, Math.floor(Number(params.comodinesTotales || 0)));
    const reconciliadas = reconciliarComodines(todasEstaciones, comodinesTotalesRed, params.horasSemanales);
    const todasEvaluadas = reconciliadas.map((s) => evaluarEstacion(s, params));

    const esVistaRed = alcanceEstacionId === 'all' || alcanceEstacionId === null || alcanceEstacionId === undefined || alcanceEstacionId === '';
    const evaluadas = esVistaRed
      ? todasEvaluadas
      : todasEvaluadas.filter((s) => Number(s.id) === Number(alcanceEstacionId));

    const horasEf = horasEfectivasPorColaborador(params.horasSemanales, params.ausentismoPct);
    const horasPorComodin = horasEf * (clamp(params.eficienciaComodinesPct ?? 95, 50, 100) / 100);

    const comodinesAsignadosRed = todasEvaluadas.reduce((acc, s) => acc + s.comodines_asignados, 0);
    const comodinesDisponiblesRed = Math.max(0, comodinesTotalesRed - comodinesAsignadosRed);

    const personalFijo = evaluadas.reduce((acc, s) => acc + s.personal_fijo, 0);
    const personalProgramado = evaluadas.reduce((acc, s) => acc + s.personalProgramado, 0);
    const comodinesAsignados = evaluadas.reduce((acc, s) => acc + s.comodines_asignados, 0);
    const comodinesTotalesAlcance = esVistaRed ? comodinesTotalesRed : comodinesAsignados;
    const comodinesDisponiblesAlcance = esVistaRed ? comodinesDisponiblesRed : 0;
    const personalTotal = personalFijo + comodinesTotalesAlcance;

    const conDemanda = evaluadas.filter((s) => s.demandaConfigurada);
    const conDemandaValidada = evaluadas.filter((s) => s.demandaConfigurada && s.demandaValidada);
    const conDemandaProvisional = evaluadas.filter((s) => s.demandaConfigurada && !s.demandaValidada);
    const sinDemandaCount = evaluadas.length - conDemanda.length;
    const localidadesPendientesValidar = evaluadas.filter((s) => !s.demandaValidada).length;

    const horasRequeridas = round2(conDemanda.reduce((acc, s) => acc + s.horasRequeridas, 0));
    const horasDemandaValidada = round2(conDemandaValidada.reduce((acc, s) => acc + s.horasRequeridas, 0));
    const horasDemandaSimulada = round2(conDemandaProvisional.reduce((acc, s) => acc + s.horasRequeridas, 0));
    const horasCubiertas = round2(conDemanda.reduce((acc, s) => acc + s.horasCubiertas, 0));
    const horasCubiertasValidadas = round2(conDemandaValidada.reduce((acc, s) => acc + s.horasCubiertas, 0));
    const horasProgramadasReales = round1(evaluadas.reduce((acc, s) => acc + s.horasProgramadasReales, 0));

    const capacidadFija = round2(evaluadas.reduce((acc, s) => acc + s.capacidadFija, 0));
    const capacidadComodinesAsignados = round2(evaluadas.reduce((acc, s) => acc + s.capacidadComodines, 0));
    const capacidadAsignadaEstaciones = round2(capacidadFija + capacidadComodinesAsignados);
    const capacidadConDemanda = round2(conDemanda.reduce((acc, s) => acc + s.capacidadTotal, 0));
    const capacidadComodinesDisponibles = esVistaRed ? round2(comodinesDisponiblesRed * horasPorComodin) : 0;
    const capacidadTotalRed = round2(capacidadAsignadaEstaciones + capacidadComodinesDisponibles);

    const deficitLocalizado = round2(conDemanda.reduce((acc, s) => acc + s.deficitHoras, 0));
    // Solo consolidar excedente oficial sobre localidades con demanda validada
    const excedenteLocalizado = round2(conDemandaValidada.reduce((acc, s) => acc + s.excedenteValidadoHoras, 0));
    const excedenteProvisional = round2(conDemandaProvisional.reduce((acc, s) => acc + s.excedenteProvisionalHoras, 0));
    const balanceNetoEstaciones = round2(excedenteLocalizado - deficitLocalizado);

    const horasAdicionalesEstrategia = round2(conDemanda.reduce((acc, s) => acc + s.horasAdicionalesEstrategia, 0));
    const personalEquivalente = round2(conDemanda.reduce((acc, s) => acc + s.personalEquivalente, 0));
    const personalEquivalentePlazas = round2(conDemanda.reduce((acc, s) => acc + s.personalEquivalentePlazas, 0));
    const plazasContratacionCompleta = conDemanda.reduce((acc, s) => acc + s.plazasContratacionCompleta, 0);
    const plazasEnteras = conDemanda.reduce((acc, s) => acc + s.plazasEnteras, 0);

    // Porcentaje de cobertura oficial únicamente cuando toda la demanda activa en el alcance está validada
    const totalLocalidadesAlcance = evaluadas.length;
    const tieneDemandaValidada = conDemandaValidada.length > 0;
    const todaDemandaValidada = totalLocalidadesAlcance > 0 && conDemandaValidada.length === totalLocalidadesAlcance;
    let estadoDemandaAlcance = 'desconocida';
    if (conDemanda.length > 0 && horasRequeridas > 0) {
      if (todaDemandaValidada) {
        estadoDemandaAlcance = 'validada';
      } else if (conDemandaValidada.length > 0) {
        estadoDemandaAlcance = 'parcial';
      } else {
        estadoDemandaAlcance = 'provisional';
      }
    }
    const alcanceDemandaTexto = estadoDemandaAlcance === 'validada'
      ? ('Demanda validada (' + conDemandaValidada.length + ' de ' + totalLocalidadesAlcance + ')')
      : (estadoDemandaAlcance === 'parcial'
          ? ('Agregación parcial (' + conDemandaValidada.length + ' de ' + totalLocalidadesAlcance + ' localidades validadas)')
          : (estadoDemandaAlcance === 'provisional'
              ? ('Demanda provisional sin validar (' + conDemanda.length + ' de ' + totalLocalidadesAlcance + ')')
              : 'Demanda pendiente de validar'));
    const deficitEsCeroLegitimo = estadoDemandaAlcance === 'validada' && deficitLocalizado <= 0.01;
    const coberturaPct = horasDemandaValidada > 0 && conDemandaProvisional.length === 0
      ? round1((horasCubiertasValidadas / horasDemandaValidada) * 100)
      : null;
    const coberturaProvisionalPct = horasRequeridas > 0
      ? round1((horasCubiertas / horasRequeridas) * 100)
      : null;

    const estacionesCriticas = evaluadas.filter((s) => s.estado === 'deficit').length;
    const estacionesRiesgo = evaluadas.filter((s) => s.estado === 'riesgo').length;
    const estacionesCubiertas = evaluadas.filter((s) => s.estado === 'cubierta').length;
    const estacionesPendientesValidar = evaluadas.filter((s) => s.estado === 'pendiente_validar').length;
    const estacionesConDeficit = conDemanda.filter((s) => s.deficitHoras > 0.01).length;
    const estacionesConExcedente = conDemandaValidada.filter((s) => s.excedenteValidadoHoras > 0.01).length;
    const estacionesConHuecoTurno = conDemanda.filter((s) => s.tieneHueco).length;
    const estacionesConSimultaneidad = conDemanda.filter((s) => s.tieneSimultaneidadNormal).length;
    const estacionesConBrechaPuesto = conDemanda.filter((s) => s.coberturaEfectiva.puestosConDeficit > 0).length;

    const diasLaborados = Math.max(1, 7 - Number(params.descansosSemana || 1));
    const horasDiariasIndividuales = round2(Number(params.horasSemanales) / diasLaborados);

    return {
      esVistaRed,
      estacionSeleccionadaNombre: !esVistaRed && evaluadas[0] ? evaluadas[0].nombre : '',
      evaluadas,
      totalLocalidadesAlcance,
      localidadesConDemanda: conDemanda.length,
      localidadesConDemandaValidada: conDemandaValidada.length,
      localidadesConDemandaProvisional: conDemandaProvisional.length,
      localidadesSinDemanda: sinDemandaCount,
      localidadesPendientesValidar,
      tieneDemandaValidada,
      todaDemandaValidada,
      estadoDemandaAlcance,
      alcanceDemandaTexto,
      deficitEsCeroLegitimo,
      personalFijo,
      personalProgramado,
      comodinesTotales: comodinesTotalesAlcance,
      comodinesAsignados,
      comodinesDisponibles: comodinesDisponiblesAlcance,
      comodinesAsignadosRed,
      comodinesDisponiblesRed,
      comodinesTotalesRed,
      personalTotal,
      horasRequeridas,
      horasDemandaValidada,
      horasDemandaSimulada,
      horasCubiertas,
      horasProgramadasReales,
      capacidadFija,
      capacidadComodinesAsignados,
      capacidadAsignadaEstaciones,
      capacidadPotencialEstimada: capacidadAsignadaEstaciones,
      capacidadConDemanda,
      capacidadComodinesDisponibles,
      capacidadTotalRed,
      deficitLocalizado,
      excedenteLocalizado,
      excedenteProvisional,
      balanceNetoEstaciones,
      horasAdicionalesEstrategia,
      personalEquivalente,
      personalEquivalentePlazas,
      plazasContratacionCompleta,
      plazasEnteras,
      coberturaPct,
      coberturaProvisionalPct,
      estacionesCriticas,
      estacionesRiesgo,
      estacionesCubiertas,
      estacionesPendientesValidar,
      estacionesConDeficit,
      estacionesConExcedente,
      estacionesConHuecoTurno,
      estacionesConSimultaneidad,
      estacionesConSolapamiento: 0,
      estacionesConBrechaPuesto,
      diasLaborados,
      horasDiariasIndividuales
    };
  }

  /**
   * Calcula impacto económico paramétrico estación por estación diferenciando:
   * - Costo desconocido (cuando no hay demanda validada ni simulada en el alcance).
   * - Cero calculado ($0 MXN cuando la demanda simulada/validada tiene déficit 0 h).
   * - Costo calculado sin duplicar horas ya absorbidas por plazas enteras.
   */
  function calcularImpactoEconomico(evaluadas, params, economico, refHorasAdicSem) {
    const horasEf = horasEfectivasPorColaborador(params.horasSemanales, params.ausentismoPct);
    const alpha = clamp(economico.pct_nuevas_plazas, 0, 100) / 100;
    const costoPlaza = Math.max(0, Number(economico?.costo_mensual_plaza || 0));
    const cargaPct = Math.max(0, Number(economico?.carga_patronal_pct || 0));
    const costoHora = Math.max(0, Number(economico?.costo_hora_adicional || 0));
    const costoInc = Math.max(0, Number(economico?.costo_incorporacion || 0));
    const costoUnitarioCargado = Math.round(costoPlaza * (1 + cargaPct / 100));
    const parametrosEconomicosValidos = (alpha > 0 ? costoPlaza > 0 : true)
      && (alpha < 1 ? costoHora > 0 : true)
      && (costoPlaza > 0 || costoHora > 0);

    const porEstacion = evaluadas.map((s) => {
      const demandaConfigurada = Boolean(s.demandaConfigurada) && Number(s.horasRequeridas || 0) > 0;
      const demandaValidada = Boolean(s.demandaValidada) && demandaConfigurada;
      const deficit = demandaConfigurada ? s.deficitHoras : 0;
      const personalEquivalenteTotal = horasEf > 0 ? round2(deficit / horasEf) : 0;
      const plazasContratacionCompleta = deficit > 0.01 && horasEf > 0 ? Math.ceil(deficit / horasEf) : 0;
      const costoMensualContratacionCompleta = plazasContratacionCompleta * costoUnitarioCargado;

      const horasObjetivoPlazas = round2(deficit * alpha);
      const personalEquivalentePlazas = horasEf > 0 ? round2(horasObjetivoPlazas / horasEf) : 0;
      const plazasEnteras = horasObjetivoPlazas > 0.01 && horasEf > 0 ? Math.ceil(horasObjetivoPlazas / horasEf) : 0;

      const horasCubiertasPorPlazas = round2(plazasEnteras * horasEf);
      const horasAdicionales = round2(Math.max(0, deficit - horasCubiertasPorPlazas));

      const costoPlazasMes = plazasEnteras * costoUnitarioCargado;
      const costoAdicionalesMes = Math.round(horasAdicionales * SEMANAS_POR_MES * costoHora);
      const costoMensualTotal = costoPlazasMes + costoAdicionalesMes;
      const costoAnualTotal = costoMensualTotal * 12;
      const costoIncorporacion = plazasEnteras * Math.round(costoInc);

      const estadoCosto = !demandaConfigurada || (!parametrosEconomicosValidos && deficit > 0.01)
        ? 'desconocido'
        : (!demandaValidada
            ? (costoMensualTotal > 0 ? 'provisional' : 'provisional_cero')
            : (costoMensualTotal > 0 ? 'calculado' : 'cero_calculado'));

      return {
        id: s.id,
        nombre: s.nombre,
        tipo: s.tipo || 'estacion',
        demandaConfigurada,
        demandaValidada,
        estadoCosto,
        deficitHoras: deficit,
        horasObjetivoPlazas,
        horasCubiertasPorPlazas,
        horasAdicionales,
        personalEquivalenteTotal,
        personalEquivalentePlazas,
        plazasContratacionCompleta,
        costoMensualContratacionCompleta,
        plazasEnteras,
        costoPlazasMes,
        costoAdicionalesMes,
        costoMensualTotal,
        costoAnualTotal,
        costoIncorporacion
      };
    });

    const conDemanda = porEstacion.filter((e) => e.demandaConfigurada);
    const conDemandaValidada = porEstacion.filter((e) => e.demandaValidada);
    const deficitHorasTotal = round2(porEstacion.reduce((a, e) => a + e.deficitHoras, 0));
    const costoConocido = conDemanda.length > 0 && (parametrosEconomicosValidos || deficitHorasTotal <= 0.01);
    const costoValidado = conDemandaValidada.length > 0
      && conDemandaValidada.length === porEstacion.length
      && (parametrosEconomicosValidos || deficitHorasTotal <= 0.01);

    const horasAdicionales = round2(porEstacion.reduce((a, e) => a + e.horasAdicionales, 0));
    const personalEquivalenteTotal = round2(porEstacion.reduce((a, e) => a + e.personalEquivalenteTotal, 0));
    const personalEquivalentePlazas = round2(porEstacion.reduce((a, e) => a + e.personalEquivalentePlazas, 0));
    const plazasContratacionCompleta = porEstacion.reduce((a, e) => a + e.plazasContratacionCompleta, 0);
    const costoMensualContratacionCompleta = porEstacion.reduce((a, e) => a + e.costoMensualContratacionCompleta, 0);
    const plazasEnteras = porEstacion.reduce((a, e) => a + e.plazasEnteras, 0);

    const costoPlazasMes = porEstacion.reduce((a, e) => a + e.costoPlazasMes, 0);
    const costoAdicionalesMes = porEstacion.reduce((a, e) => a + e.costoAdicionalesMes, 0);
    const costoMensualTotal = porEstacion.reduce((a, e) => a + e.costoMensualTotal, 0);
    const costoAnualTotal = porEstacion.reduce((a, e) => a + e.costoAnualTotal, 0);
    const costoIncorporacionUnico = porEstacion.reduce((a, e) => a + e.costoIncorporacion, 0);

    const personalFijoBase = Math.max(1, evaluadas.reduce((a, s) => a + Number(s.personal_fijo ?? s.personal_disponible ?? 0), 0));
    const horasAdicionalesPromedioPorCol = round2(horasAdicionales / personalFijoBase);
    const referenciaSemanal = Number(refHorasAdicSem || 9);
    const superaReferenciaAdicional = horasAdicionales > 0.01 && horasAdicionalesPromedioPorCol > referenciaSemanal;

    let estadoCosto = 'desconocido';
    if (costoConocido) {
      if (costoMensualTotal > 0) {
        estadoCosto = costoValidado ? 'calculado' : 'provisional';
      } else {
        estadoCosto = costoValidado ? 'cero_calculado' : 'provisional_cero';
      }
    }

    return {
      costoConocido,
      costoValidado,
      parametrosEconomicosValidos,
      estadoCosto,
      costoUnitarioCargado,
      deficitHorasTotal,
      horasAdicionales,
      personalEquivalenteTotal,
      personalEquivalentePlazas,
      plazasContratacionCompleta,
      costoMensualContratacionCompleta,
      costoAnualContratacionCompleta: costoMensualContratacionCompleta * 12,
      plazasEnteras,
      costoPlazasMes,
      costoAdicionalesMes,
      costoMensualTotal,
      costoAnualTotal,
      costoIncorporacionUnico,
      horasAdicionalesPromedioPorCol,
      referenciaSemanal,
      superaReferenciaAdicional,
      porEstacion
    };
  }

  function proyectarEscenarios(estaciones, alcanceEstacionId, escenarios, paramsBase, economico) {
    const pctNuevasPlazas = clamp(economico?.pct_nuevas_plazas ?? paramsBase.pctNuevasPlazas ?? 100, 0, 100);
    return (escenarios || []).map((esc) => {
      const p = { ...paramsBase, horasSemanales: Number(esc.horas_semanales), pctNuevasPlazas };
      const res = consolidarResumen(estaciones, alcanceEstacionId, p);
      const econ = calcularImpactoEconomico(res.evaluadas, p, economico, esc.horas_adic_ref_semanal);
      return {
        ...esc,
        totalLocalidadesAlcance: res.totalLocalidadesAlcance,
        localidadesConDemanda: res.localidadesConDemanda,
        localidadesConDemandaValidada: res.localidadesConDemandaValidada,
        localidadesConDemandaProvisional: res.localidadesConDemandaProvisional,
        todaDemandaValidada: res.todaDemandaValidada,
        estadoDemandaAlcance: res.estadoDemandaAlcance,
        alcanceDemandaTexto: res.alcanceDemandaTexto,
        deficitEsCeroLegitimo: res.deficitEsCeroLegitimo,
        horasRequeridas: res.horasRequeridas,
        horasCubiertas: res.horasCubiertas,
        capacidadAsignada: res.capacidadAsignadaEstaciones,
        deficitLocalizado: res.deficitLocalizado,
        excedenteLocalizado: res.excedenteLocalizado,
        balanceNeto: res.balanceNetoEstaciones,
        personalEquivalente: res.personalEquivalente,
        personalEquivalentePlazas: res.personalEquivalentePlazas,
        plazasContratacionCompleta: res.plazasContratacionCompleta,
        plazasEnteras: res.plazasEnteras,
        horasAdicionalesEstrategia: res.horasAdicionalesEstrategia,
        coberturaPct: res.coberturaPct,
        coberturaProvisionalPct: res.coberturaProvisionalPct,
        costoConocido: econ.costoConocido,
        parametrosEconomicosValidos: econ.parametrosEconomicosValidos,
        estadoCosto: econ.estadoCosto,
        costoMensual: econ.costoMensualTotal,
        costoAnual: econ.costoAnualTotal,
        costoPlazasMes: econ.costoPlazasMes,
        costoAdicionalesMes: econ.costoAdicionalesMes
      };
    });
  }

  /**
   * Proyección ejecutiva de capacidad laboral referencial (2026–2030) con plantilla constante.
   * Reutiliza reconciliarComodines y horasEfectivasPorColaborador sin duplicar el motor de cálculo.
   * Funciona incluso cuando la demanda operativa aún está pendiente de configurar y distingue
   * explícitamente la conservación de capacidad referencial frente a la cobertura de demanda real.
   */
  function proyectarCapacidadReferencial(estaciones, alcanceEstacionId, escenarios, paramsBase, economico) {
    const listaEscenarios = Array.isArray(escenarios) ? escenarios : [];
    const ausentismoPct = clamp(paramsBase?.ausentismoPct ?? 0, 0, 50);
    const efComodinFactor = clamp(paramsBase?.eficienciaComodinesPct ?? 95, 50, 100) / 100;
    const comodinesTotalesRed = Math.max(0, Math.floor(Number(paramsBase?.comodinesTotales || 0)));
    const esVistaRed = alcanceEstacionId === 'all' || alcanceEstacionId === null || alcanceEstacionId === undefined || alcanceEstacionId === '';

    const horasBase = listaEscenarios.length > 0
      ? Number(listaEscenarios[0].horas_semanales || 48)
      : 48;
    const reconciliadas = reconciliarComodines(estaciones || [], comodinesTotalesRed, horasBase);
    const enAlcance = esVistaRed
      ? reconciliadas
      : reconciliadas.filter((s) => Number(s.id) === Number(alcanceEstacionId));

    const personalFijo = enAlcance.reduce((acc, s) => acc + Math.max(0, Number(s.personal_fijo ?? s.personal_disponible ?? 0)), 0);
    const comodinesAsignadosAlcance = enAlcance.reduce((acc, s) => acc + Math.max(0, Number(s.comodines_asignados || 0)), 0);
    const comodinesAlcance = esVistaRed ? comodinesTotalesRed : comodinesAsignadosAlcance;
    const personalActivo = personalFijo + comodinesAlcance;
    const alcanceNombre = esVistaRed
      ? 'Toda la red autorizada'
      : (enAlcance[0] ? enAlcance[0].nombre : 'Estación seleccionada');

    const costoPlaza = Number(economico?.costo_mensual_plaza);
    const cargaPct = Math.max(0, Number(economico?.carga_patronal_pct || 0));
    const presupuestoValido = Number.isFinite(costoPlaza) && costoPlaza > 0;
    const costoUnitarioCargado = presupuestoValido ? Math.round(costoPlaza * (1 + cargaPct / 100)) : null;

    const horasEfBase = horasEfectivasPorColaborador(horasBase, ausentismoPct);
    const capacidadBaseAjustada = round2(
      (personalFijo * horasEfBase) + (comodinesAlcance * horasEfBase * efComodinFactor)
    );

    const filas = listaEscenarios.map((esc) => {
      const horasSem = Number(esc.horas_semanales || 48);
      const horasEf = horasEfectivasPorColaborador(horasSem, ausentismoPct);
      const capacidadSemanalReferencial = round2(
        (personalFijo * horasSem) + (comodinesAlcance * horasSem * efComodinFactor)
      );
      const capacidadAjustadaAusentismo = round2(
        (personalFijo * horasEf) + (comodinesAlcance * horasEf * efComodinFactor)
      );
      const reduccionHorasVsBase = round2(Math.max(0, capacidadBaseAjustada - capacidadAjustadaAusentismo));
      const reduccionPctVsBase = capacidadBaseAjustada > 0
        ? round1((reduccionHorasVsBase / capacidadBaseAjustada) * 100)
        : 0;
      const personalEquivalenteConservarBase = reduccionHorasVsBase > 0.01 && horasEf > 0
        ? round2(reduccionHorasVsBase / horasEf)
        : 0;
      const plazasCompletasAdicionales = reduccionHorasVsBase > 0.01 && horasEf > 0
        ? Math.ceil(reduccionHorasVsBase / horasEf)
        : 0;

      const costoMensualEstimado = presupuestoValido
        ? plazasCompletasAdicionales * costoUnitarioCargado
        : null;
      const costoAnualEstimado = presupuestoValido && costoMensualEstimado !== null
        ? costoMensualEstimado * 12
        : null;
      const estadoPresupuesto = !presupuestoValido
        ? 'no_determinado'
        : (plazasCompletasAdicionales > 0 ? 'estimado' : 'base_cero');

      return {
        ...esc,
        horasSemanales: horasSem,
        personalFijo,
        comodinesAlcance,
        personalActivo,
        capacidadSemanalReferencial,
        capacidadAjustadaAusentismo,
        reduccionHorasVsBase,
        reduccionPctVsBase,
        personalEquivalenteConservarBase,
        plazasCompletasAdicionales,
        presupuestoValido,
        estadoPresupuesto,
        costoUnitarioCargado,
        costoMensualEstimado,
        costoAnualEstimado
      };
    });

    return {
      esVistaRed,
      alcanceNombre,
      personalFijo,
      comodinesAlcance,
      personalActivo,
      ausentismoPct,
      horasBase,
      capacidadBaseAjustada,
      presupuestoValido,
      costoUnitarioCargado,
      filas
    };
  }

  function construirSeriesGraficas(proyeccion, evaluadas, escenariosGuardados) {
    const proy = Array.isArray(proyeccion) ? proyeccion : [];
    const evals = Array.isArray(evaluadas) ? evaluadas : [];
    const saved = Array.isArray(escenariosGuardados) ? escenariosGuardados : [];

    const compAll = [
      ...proy.map((p) => ({
        etiqueta: p.etiqueta,
        deficitLocalizado: round1(p.deficitLocalizado),
        plazasEnteras: p.plazasEnteras
      })),
      ...saved.map((g) => ({
        etiqueta: g.nombre,
        deficitLocalizado: round1(g.deficit_localizado),
        plazasEnteras: g.plazas_enteras
      }))
    ];

    const maxHoras = Math.max(
      100,
      ...proy.map((p) => Math.max(Number(p.horasRequeridas || 0), Number(p.horasCubiertas || 0)))
    );
    const maxHorasEje = Math.ceil((maxHoras * 1.12) / 50) * 50;

    // Eje de plazas enteras sin etiquetas repetidas
    const maxPlazasRaw = Math.max(0, ...compAll.map((c) => Number(c.plazasEnteras || 0)));
    let maxPlazasEje = 2;
    let ticksPlazasEje = 2;
    if (maxPlazasRaw <= 5) {
      maxPlazasEje = Math.max(2, maxPlazasRaw);
      ticksPlazasEje = maxPlazasEje;
    } else {
      const paso = Math.ceil(maxPlazasRaw / 5);
      maxPlazasEje = paso * 5;
      ticksPlazasEje = 5;
    }

    const evalsConDemanda = evals.filter((s) => s.demandaConfigurada);
    const hayDemanda = proy.some((p) => p.horasRequeridas > 0);
    const hayDemandaValidada = evals.some((s) => s.demandaValidada);
    const comparativaTieneValores = compAll.some((c) => c.deficitLocalizado > 0 || c.plazasEnteras > 0);
    const economicoTieneValores = proy.some((p) => p.costoPlazasMes > 0 || p.costoAdicionalesMes > 0);

    return {
      trayectoria: {
        tieneDemanda: hayDemanda,
        tieneDatos: hayDemanda,
        soloProvisional: hayDemanda && !hayDemandaValidada,
        estadoVacio: !hayDemanda ? 'sin_demanda' : 'con_datos',
        categories: proy.map((p) => p.etiqueta),
        horasRequeridas: proy.map((p) => round1(p.horasRequeridas)),
        horasCubiertas: proy.map((p) => round1(p.horasCubiertas)),
        coberturaPct: proy.map((p) => (p.coberturaProvisionalPct === null ? 0 : p.coberturaProvisionalPct)),
        maxHorasEje
      },
      estaciones: {
        tieneDemanda: evalsConDemanda.length > 0,
        tieneDatos: evalsConDemanda.length > 0,
        estadoVacio: evalsConDemanda.length === 0 ? 'sin_demanda' : 'con_datos',
        categories: evalsConDemanda.map((s) => s.nombre),
        horasRequeridas: evalsConDemanda.map((s) => round1(s.horasRequeridas)),
        horasCubiertas: evalsConDemanda.map((s) => round1(s.horasCubiertas)),
        deficitLocalizado: evalsConDemanda.map((s) => round1(s.deficitHoras))
      },
      comparativa: {
        tieneDemanda: hayDemanda,
        tieneDatos: hayDemanda && comparativaTieneValores,
        estadoVacio: !hayDemanda ? 'sin_demanda' : (comparativaTieneValores ? 'con_datos' : 'cero_calculado'),
        categories: compAll.map((c) => c.etiqueta),
        deficitLocalizado: compAll.map((c) => c.deficitLocalizado),
        plazasEnteras: compAll.map((c) => c.plazasEnteras),
        maxPlazasEje,
        ticksPlazasEje
      },
      economico: {
        tieneDemanda: hayDemanda,
        tieneDatos: hayDemanda && economicoTieneValores,
        estadoVacio: !hayDemanda ? 'sin_demanda' : (economicoTieneValores ? 'con_datos' : 'cero_calculado'),
        categories: proy.map((p) => p.etiqueta),
        costoPlazasMes: proy.map((p) => p.costoPlazasMes),
        costoAdicionalesMes: proy.map((p) => p.costoAdicionalesMes)
      }
    };
  }

  function formatearValorTooltipTrayectoria(val, seriesIndex) {
    const clean = cleanZero(val);
    if (seriesIndex === 2) {
      const textoPct = Number.isInteger(clean) ? String(clean) : clean.toFixed(1);
      return textoPct + '%';
    }
    const textoHoras = Number.isInteger(clean)
      ? Math.round(clean).toLocaleString('es-MX')
      : clean.toLocaleString('es-MX', { minimumFractionDigits: 1, maximumFractionDigits: 1 });
    return textoHoras + ' h';
  }

  function autoAsignarComodines(estaciones, params) {
    const limite = Math.max(0, Math.floor(Number(params.comodinesTotales || 0)));
    const horasEf = horasEfectivasPorColaborador(params.horasSemanales, params.ausentismoPct);
    const horasPorComodin = horasEf * (clamp(params.eficienciaComodinesPct ?? 95, 50, 100) / 100);

    const resultado = estaciones.map((s) => ({ ...s, comodines_asignados: 0 }));

    for (let i = 0; i < limite; i++) {
      let candidata = null;
      let mayorDeficit = 0;
      for (const st of resultado) {
        const dem = calcularDemandaTurnos(st);
        if (!dem.demandaConfigurada) continue;
        const personal = Number(st.personal_fijo ?? st.personal_disponible ?? 0);
        const cap = personal * horasEf + st.comodines_asignados * horasPorComodin;
        const deficit = dem.horasRequeridas - cap;
        if (deficit > mayorDeficit) {
          mayorDeficit = deficit;
          candidata = st;
        }
      }
      if (candidata && mayorDeficit > 0.01) {
        candidata.comodines_asignados += 1;
      } else {
        break;
      }
    }
    return resultado;
  }

  function calcularMatrizSemanalDescansos(estacion, params, demandaPrevia, coberturaEfectivaPrevia) {
    if (!estacion) return [];
    const demanda = demandaPrevia || calcularDemandaTurnos(estacion);
    const plantillaTotal = Number(estacion.personal_fijo ?? estacion.personal_disponible ?? 0) + Number(estacion.comodines_asignados || 0);
    const descansos = Number(params.descansosSemana || 1);
    const factorDisp = 1 - clamp(params.ausentismoPct, 0, 35) / 100;

    const totalDescansosSemana = plantillaTotal * descansos;
    const pesosDescanso = [1.28, 1.25, 1.18, 1.12, 0.72, 0.65, 0.8];
    const sumaPesos = pesosDescanso.reduce((a, b) => a + b, 0);

    const progDiaria = estacion.programacion_semanal && Array.isArray(estacion.programacion_semanal.resumen_diario)
      ? estacion.programacion_semanal.resumen_diario
      : [];

    const reqPorDia = Array.isArray(demanda.requeridosPorDia) ? demanda.requeridosPorDia : [0, 0, 0, 0, 0, 0, 0];
    const huecosPorDiaSet = new Set((demanda.detalleHuecosPorDia || []).map((h) => h.dia));
    const coberturaComprobada = coberturaEfectivaPrevia
      ? coberturaEfectivaPrevia.estado === 'comprobada'
      : Boolean(demanda.demandaValidada && !demanda.tieneHueco);

    return DIAS_SEMANA.map((dia, idx) => {
      const requeridos = demanda.demandaConfigurada ? Number(reqPorDia[idx] || 0) : null;
      const enDescanso = Math.round((totalDescansosSemana * pesosDescanso[idx]) / sumaPesos);
      const disponibles = Math.max(0, Math.round((plantillaTotal - enDescanso) * factorDisp));
      const brecha = requeridos !== null ? (disponibles - requeridos) : null;
      const realDia = progDiaria[idx] || null;
      const tieneHuecoDia = huecosPorDiaSet.has(dia);

      // Nunca mostrar excedente verde confirmado si la demanda no está validada o falta verificar puestos/turnos
      let estado = 'pendiente_verificar';
      let etiquetaEstado = 'Pendiente de verificar';
      if (!demanda.demandaConfigurada) {
        estado = 'pendiente_verificar';
        etiquetaEstado = 'Pendiente de verificar';
      } else if (!demanda.demandaValidada) {
        if (tieneHuecoDia) {
          estado = 'deficit_provisional';
          etiquetaEstado = 'Hueco horario';
        } else if (requeridos > 0 && disponibles < requeridos) {
          estado = 'deficit_provisional';
          etiquetaEstado = 'Déficit prov. (' + brecha + ')';
        } else {
          estado = 'pendiente_verificar';
          etiquetaEstado = 'Pendiente de verificar';
        }
      } else if (tieneHuecoDia) {
        estado = 'deficit';
        etiquetaEstado = 'Hueco horario';
      } else if (requeridos > 0 && disponibles < requeridos) {
        estado = 'deficit';
        etiquetaEstado = String(brecha);
      } else if (!coberturaComprobada) {
        estado = 'pendiente_verificar';
        etiquetaEstado = 'Pendiente de verificar';
      } else if (brecha === 0) {
        estado = 'tight';
        etiquetaEstado = 'Justo (0)';
      } else {
        estado = 'ok';
        etiquetaEstado = '+' + brecha;
      }

      return {
        dia,
        requeridos,
        requeridosConfigurados: requeridos,
        disponibles,
        disponiblesSimulados: disponibles,
        enDescanso,
        enDescansoSimulados: enDescanso,
        brecha,
        tieneHuecoDia,
        programadosReal: realDia ? Number(realDia.programados || 0) : 0,
        descansosReal: realDia ? Number(realDia.descansos || 0) : 0,
        estado,
        etiquetaEstado
      };
    });
  }

  return {
    DIAS_SEMANA,
    SEMANAS_POR_MES,
    CLASIFICACION_JORNADAS,
    clamp,
    cleanZero,
    round1,
    round2,
    clasificarTurno,
    formatearMinutosReloj,
    clasificarIntervaloReloj,
    construirFranjasEscenarioRapido,
    validarEscenarioDemanda,
    horasEfectivasPorColaborador,
    analizarFranjasHorarias,
    calcularDemandaTurnos,
    reconciliarComodines,
    evaluarCoberturaEfectiva,
    evaluarEstacion,
    consolidarResumen,
    calcularImpactoEconomico,
    proyectarEscenarios,
    proyectarCapacidadReferencial,
    construirSeriesGraficas,
    formatearValorTooltipTrayectoria,
    autoAsignarComodines,
    calcularMatrizSemanalDescansos
  };
});
