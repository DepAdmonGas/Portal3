/*
 * Controlador de interfaz para Planeación de cobertura (Portal3 · Checador · JL06.2.1).
 * Consume exclusivamente fuentes institucionales de solo lectura del backend de Portal3
 * mediante POST autenticado con CSRF (manteniendo URL limpia sin query strings ni fragmentos)
 * y mantiene todas las simulaciones en memoria sin modificar datos operativos reales.
 */
(function () {
  'use strict';

  function cloneDeep(obj) {
    return JSON.parse(JSON.stringify(obj));
  }

  /**
   * Desplaza una fecha ISO (AAAA-MM-DD) exactamente N días en calendario UTC puro
   * sin deriva por zona horaria local.
   */
  function addIsoDaysUtc(isoDate, deltaDays) {
    if (typeof isoDate !== 'string') return '';
    const m = isoDate.trim().match(/^(\d{4})-(\d{2})-(\d{2})$/);
    if (!m) return '';
    const dt = new Date(Date.UTC(parseInt(m[1], 10), parseInt(m[2], 10) - 1, parseInt(m[3], 10)));
    if (Number.isNaN(dt.getTime())) return '';
    dt.setUTCDate(dt.getUTCDate() + Number(deltaDays || 0));
    const y = dt.getUTCFullYear();
    const mo = String(dt.getUTCMonth() + 1).padStart(2, '0');
    const d = String(dt.getUTCDate()).padStart(2, '0');
    return `${y}-${mo}-${d}`;
  }

  function formatDateEsMxShort(isoDate) {
    if (typeof isoDate !== 'string') return '';
    const m = isoDate.trim().match(/^(\d{4})-(\d{2})-(\d{2})$/);
    if (!m) return isoDate;
    return `${m[3]}/${m[2]}/${m[1]}`;
  }

  document.addEventListener('alpine:init', () => {
    Alpine.data('checadorCoveragePlanning', () => ({
      cargando: true,
      consultandoSemana: false,
      errorCarga: '',
      tabActiva: 'resumen',
      themeObserver: null,
      stationSelectorInstance: null,
      _requestSeq: 0,
      _abortController: null,

      baselineUrl: '',
      csrfToken: '',
      weekStart: '',
      semana: {},
      meta: {},
      resumenFuentes: {},
      catalogoPuestos: [],
      escenarios: [],
      localidadesBase: [],
      localidadesSim: [],
      datasetOriginal: null,

      // Contexto institucional y filtros
      alcanceEstacionId: 'all',
      estacionPlaneacionId: 0,
      busquedaEstacion: '',
      filtroEstadoEstacion: 'all',
      ordenColumna: 'deficitHoras',
      ordenDir: 'desc',

      // Controles auxiliares para agregar turnos en demanda simulada y errores de validación
      plantillaSeleccionadaId: '',
      erroresValidacion: {},

      // Parámetros del simulador (aislados de la operación real)
      escenarioId: '2026',
      horasSemanales: 48,
      descansosSemana: 1,
      ausentismoPct: 4,
      comodinesTotales: 0,
      eficienciaComodinesPct: 95,
      estrategia: 'hibrida',
      escenarioPersonalizadoActivo: false,

      // Parámetros económicos capturados por el usuario (sin salarios reales ni nómina)
      economico: {
        costo_mensual_plaza: 13500,
        carga_patronal_pct: 28,
        costo_hora_adicional: 135,
        costo_incorporacion: 3500,
        pct_nuevas_plazas: 80
      },

      escenariosGuardados: [],
      charts: {
        trayectoria: null,
        estaciones: null,
        comparativa: null,
        economico: null
      },

      get engine() {
        return window.ChecadorCoveragePlanningEngine;
      },

      obtenerCsrfToken() {
        const meta = document.querySelector('meta[name="csrf-token"]');
        if (meta && meta.getAttribute('content')) {
          return meta.getAttribute('content');
        }
        return this.csrfToken || '';
      },

      actualizarCsrfToken(nuevoToken) {
        if (!nuevoToken) return;
        this.csrfToken = nuevoToken;
        const meta = document.querySelector('meta[name="csrf-token"]');
        if (meta) meta.setAttribute('content', nuevoToken);
        if (window.axios && window.axios.defaults && window.axios.defaults.headers && window.axios.defaults.headers.common) {
          window.axios.defaults.headers.common['X-CSRF-TOKEN'] = nuevoToken;
        }
      },

      async init() {
        const root = document.getElementById('checador-coverage-planning-root');
        this.baselineUrl = root ? (root.dataset.baselineUrl || '') : '';
        this.csrfToken = root ? (root.dataset.csrfToken || '') : '';
        this.weekStart = root ? (root.dataset.weekStart || '') : '';
        const initialWorkplaceId = root && root.dataset.selectedWorkplaceId
          ? parseInt(root.dataset.selectedWorkplaceId, 10)
          : 0;
        const initialDepartmentId = root && root.dataset.selectedDepartmentId
          ? parseInt(root.dataset.selectedDepartmentId, 10)
          : 0;

        this.configurarSelectorInstitucional();

        await this.cargarBaseline(this.weekStart, false);

        const contextoInicialId = initialWorkplaceId || initialDepartmentId || 0;
        if (contextoInicialId > 0) {
          this.aplicarAlcanceLocalidad(contextoInicialId);
        }

        // Observar cambios de tema claro/oscuro de Portal3
        this.themeObserver = new MutationObserver(() => {
          this.programarRenderGraficas(true);
        });
        this.themeObserver.observe(document.documentElement, {
          attributes: true,
          attributeFilter: ['data-bs-theme']
        });

        this.$watch('estrategia', (val) => {
          if (val === 'plazas') this.economico.pct_nuevas_plazas = 100;
          else if (val === 'horas') this.economico.pct_nuevas_plazas = 0;
          else if (this.economico.pct_nuevas_plazas === 0 || this.economico.pct_nuevas_plazas === 100) {
            this.economico.pct_nuevas_plazas = 80;
          }
          this.programarRenderGraficas(false);
        });

        this.$watch('comodinesTotales', (nuevoTotal) => {
          if (!this.engine || !this.localidadesSim.length) return;
          const reconciliadas = this.engine.reconciliarComodines(
            this.localidadesSim,
            nuevoTotal,
            this.horasSemanales
          );
          reconciliadas.forEach((rec, i) => {
            this.localidadesSim[i].comodines_asignados = rec.comodines_asignados;
          });
          this.programarRenderGraficas(false);
        });

        const reactiveWatchers = [
          'horasSemanales',
          'descansosSemana',
          'ausentismoPct',
          'eficienciaComodinesPct',
          'estrategia',
          'alcanceEstacionId',
          'economico.costo_mensual_plaza',
          'economico.carga_patronal_pct',
          'economico.costo_hora_adicional',
          'economico.costo_incorporacion',
          'economico.pct_nuevas_plazas'
        ];
        reactiveWatchers.forEach((expr) => {
          this.$watch(expr, () => this.programarRenderGraficas(false));
        });

        this.$watch('tabActiva', () => {
          this.destruirGraficasInactivas();
          this.programarRenderGraficas(true);
        });

        this.programarRenderGraficas(true);
      },

      async postBaselineRequest(targetWeekStart, signal) {
        const body = {};
        if (targetWeekStart) body.week_start = targetWeekStart;
        const doPost = () => window.axios.post(this.baselineUrl, body, {
          headers: {
            Accept: 'application/json',
            'X-CSRF-TOKEN': this.obtenerCsrfToken()
          },
          signal
        });

        try {
          return await doPost();
        } catch (err) {
          const resp = err && err.response;
          const newToken = resp && resp.status === 419 && resp.data ? resp.data.new_token : null;
          if (newToken) {
            this.actualizarCsrfToken(newToken);
            return await doPost();
          }
          throw err;
        }
      },

      async cargarBaseline(targetWeekStart, preservarDemandaUsuario = true) {
        if (this._abortController) {
          try { this._abortController.abort(); } catch (_e) {}
        }
        const controller = new AbortController();
        this._abortController = controller;
        const seq = ++this._requestSeq;

        const esPrimeraCarga = !this.datasetOriginal;
        if (esPrimeraCarga) {
          this.cargando = true;
        } else {
          this.consultandoSemana = true;
        }
        this.errorCarga = '';

        const demandasPrevias = {};
        if (preservarDemandaUsuario && this.localidadesSim.length > 0) {
          this.localidadesSim.forEach((loc) => {
            if (loc.demanda && loc.demanda.configurada && loc.demanda.fuente === 'configurada_usuario') {
              demandasPrevias[loc.id] = cloneDeep(loc.demanda);
            }
          });
        }

        try {
          if (!this.baselineUrl || typeof window.axios === 'undefined') {
            throw new Error('No fue posible inicializar la consulta institucional.');
          }
          const resp = await this.postBaselineRequest(targetWeekStart, controller.signal);
          // Ignorar respuestas tardías si ya se disparó una consulta más reciente
          if (seq !== this._requestSeq) return false;

          const payload = resp && resp.data && resp.data.data ? resp.data.data : null;
          if (!payload || !Array.isArray(payload.localidades)) {
            throw new Error('La respuesta institucional no tiene el formato esperado.');
          }
          this.datasetOriginal = cloneDeep(payload);
          this.inicializarDataset(payload, demandasPrevias, preservarDemandaUsuario);
          return true;
        } catch (err) {
          if (seq !== this._requestSeq) return false;
          if (err && (err.code === 'ERR_CANCELED' || err.name === 'CanceledError' || err.name === 'AbortError')) {
            return false;
          }
          const serverMsg = err && err.response && err.response.data && err.response.data.error && err.response.data.error.message
            ? err.response.data.error.message
            : '';
          this.errorCarga = serverMsg || 'No fue posible consultar la información institucional de solo lectura. Intenta nuevamente.';
          return false;
        } finally {
          if (seq === this._requestSeq) {
            this.cargando = false;
            this.consultandoSemana = false;
            this.programarRenderGraficas(true);
          }
        }
      },

      inicializarDataset(dataset, demandasPrevias = {}, mantenerParametros = false) {
        this.meta = dataset.meta || {};
        this.semana = dataset.semana || {};
        this.weekStart = this.semana.week_start || this.weekStart;
        this.resumenFuentes = dataset.resumen_fuentes || {};
        this.catalogoPuestos = cloneDeep(dataset.catalogo_puestos || []);
        this.escenarios = cloneDeep(dataset.escenarios_jornada || []);

        const preparadas = (dataset.localidades || []).map((loc) => {
          const item = cloneDeep(loc);
          item.personal_disponible = item.personal_fijo;
          if (demandasPrevias[item.id]) {
            item.demanda = demandasPrevias[item.id];
          } else {
            // Nunca promover automáticamente programación parcial a demanda operativa validada.
            // Todas las localidades inician sin demanda validada hasta que el usuario cargue
            // la referencia real o configure una simulación explícita.
            const esParcial = Boolean(item.programacion_semanal && item.programacion_semanal.estado === 'parcial');
            item.demanda = {
              configurada: false,
              validada: false,
              es_programacion_parcial: esParcial,
              fuente: 'por_configurar',
              etiqueta_fuente: esParcial ? 'Demanda pendiente de validar' : 'Demanda por configurar',
              ventana_operacion_horas: 0,
              dias_operacion: 7,
              horas_especiales_semana: 0,
              turnos: []
            };
          }
          return item;
        });

        this.localidadesBase = cloneDeep(preparadas);
        this.localidadesSim = cloneDeep(preparadas);

        if (!mantenerParametros) {
          const def = dataset.parametros_default || {};
          this.escenarioId = def.escenario_id || '2026';
          this.horasSemanales = Number(def.horas_semanales || 48);
          this.descansosSemana = Number(def.descansos_semana || 1);
          this.ausentismoPct = Number(def.ausentismo_pct ?? 4);
          this.comodinesTotales = Number(def.comodines_totales ?? 0);
          this.eficienciaComodinesPct = Number(def.eficiencia_comodines_pct ?? 95);
          this.estrategia = def.estrategia || 'hibrida';
          if (def.economico) {
            this.economico = cloneDeep(def.economico);
          }
        }

        if (this.localidadesSim.length > 0 && !this.localidadesSim.some((l) => l.id === Number(this.estacionPlaneacionId))) {
          this.estacionPlaneacionId = this.localidadesSim[0].id;
        }
      },

      configurarSelectorInstitucional() {
        const selector = document.getElementById('module-station-selector-checador');
        const badge = document.getElementById('module-station-badge-checador');

        if (selector) {
          let allOption = selector.querySelector('option[value=""]');
          if (!allOption) {
            allOption = document.createElement('option');
            allOption.value = '';
            selector.insertBefore(allOption, selector.firstChild);
          }
          allOption.textContent = 'Todas las estaciones';
        }

        const sincronizarBadge = () => {
          if (!selector || !badge) return;
          if (!selector.value) {
            badge.textContent = 'Todas las estaciones';
            badge.style.display = '';
          }
        };
        sincronizarBadge();

        if (typeof window.ModuleStationSelector !== 'undefined') {
          this.stationSelectorInstance = window.ModuleStationSelector.init('checador', {
            customReload: () => {
              const value = this.stationSelectorInstance ? this.stationSelectorInstance.getValue() : null;
              const selectedId = value ? (value.id_estacion || value.id_depto || null) : null;
              sincronizarBadge();
              this.aplicarAlcanceLocalidad(selectedId);
            }
          });
        }
      },

      aplicarAlcanceLocalidad(localityId) {
        if (!localityId) {
          this.alcanceEstacionId = 'all';
          this.programarRenderGraficas(true);
          return;
        }
        const match = this.localidadesSim.find((s) => Number(s.id) === Number(localityId));
        if (match) {
          this.alcanceEstacionId = String(match.id);
          this.estacionPlaneacionId = match.id;
        } else {
          this.alcanceEstacionId = 'all';
        }
        this.programarRenderGraficas(true);
      },

      async navegarSemanaRelativa(deltaDias) {
        const baseMonday = (this.semana && this.semana.week_start) ? this.semana.week_start : this.weekStart;
        const target = addIsoDaysUtc(baseMonday, deltaDias);
        if (!target) return;
        this.weekStart = target;
        await this.consultarSemana(target);
      },

      async consultarSemana(nuevaFecha) {
        const target = nuevaFecha || this.weekStart;
        if (!target) return;
        const ok = await this.cargarBaseline(target, true);
        if (ok) {
          const etiqueta = (this.semana && this.semana.label_es_mx)
            ? this.semana.label_es_mx
            : formatDateEsMxShort(this.semana.week_start || target);
          this.avisar('Semana consultada: ' + etiqueta);
        }
      },

      // --- Opciones de puesto sin usar Despachador como valor predeterminado para desconocidos ---
      opcionesPuestoParaLocalidad(loc, prActual) {
        const opciones = [];
        const vistos = new Set();
        const pidActual = prActual ? Number(prActual.puesto_id ?? -1) : -1;

        if (pidActual === -1) {
          opciones.push({ id: -1, nombre: 'Pendiente de configurar' });
          vistos.add(-1);
        }

        const tieneSinPuestoEnLoc = loc && Array.isArray(loc.puestos) && loc.puestos.some((p) => Number(p.id) === 0);
        if (pidActual === 0 || tieneSinPuestoEnLoc) {
          opciones.push({ id: 0, nombre: 'Sin puesto asignado (pendiente de configurar)' });
          vistos.add(0);
        }

        const agregarLista = (lista) => {
          (Array.isArray(lista) ? lista : []).forEach((p) => {
            const id = Number(p.id ?? -1);
            if (id <= 0 || vistos.has(id)) return;
            vistos.add(id);
            opciones.push({ id, nombre: String(p.nombre || 'Puesto') });
          });
        };

        if (loc && Array.isArray(loc.puestos)) {
          agregarLista(loc.puestos);
        }
        agregarLista(this.catalogoPuestos);

        if (pidActual > 0 && !vistos.has(pidActual)) {
          opciones.push({ id: pidActual, nombre: String(prActual.nombre || ('Puesto #' + pidActual)) });
        }

        return opciones;
      },

      personalActivoPorPuesto(loc, puestoId) {
        if (!loc || !Array.isArray(loc.puestos)) return null;
        const pid = Number(puestoId ?? -1);
        if (pid < 0) return null;
        const match = loc.puestos.find((p) => Number(p.id) === pid);
        return match ? Number(match.cantidad || 0) : 0;
      },

      invalidarValidacionLocalidad(loc) {
        if (!loc || !loc.demanda) return;
        const estabaValidada = Boolean(loc.demanda.validada);
        loc.demanda.validada = false;
        loc.demanda.fuente = 'configurada_usuario';
        loc.demanda.etiqueta_fuente = 'Demanda simulada provisional (pendiente de validar)';
        if (this.erroresValidacion && this.erroresValidacion[loc.id]) {
          delete this.erroresValidacion[loc.id];
        }
        if (estabaValidada) {
          this.avisar('La demanda de ' + loc.nombre + ' cambió y requiere volver a validarse.');
        }
      },

      cambiarPuestoEnTurno(loc, turno, pIdx, rawVal, selectEl) {
        if (!loc || !turno || !Array.isArray(turno.puestos_requeridos)) return;
        const pr = turno.puestos_requeridos[pIdx];
        if (!pr) return;

        const nuevoId = Number(rawVal);
        // Evitar filas duplicadas accidentales del mismo puesto dentro de la misma franja
        if (nuevoId > 0 && turno.puestos_requeridos.some((item, idx) => idx !== pIdx && Number(item.puesto_id) === nuevoId)) {
          this.avisar('Ese puesto ya está agregado en esta franja. Ajusta sus posiciones en la fila existente.');
          if (selectEl) {
            selectEl.value = String(pr.puesto_id);
          }
          return;
        }

        const opciones = this.opcionesPuestoParaLocalidad(loc, { puesto_id: nuevoId, nombre: pr.nombre });
        const found = opciones.find((o) => Number(o.id) === nuevoId);
        pr.puesto_id = nuevoId;
        pr.nombre = found
          ? found.nombre
          : (nuevoId === 0 ? 'Sin puesto asignado (pendiente de configurar)' : 'Pendiente de configurar');
        turno.modo_calculo = 'simulado_uniforme';
        this.invalidarValidacionLocalidad(loc);
        this.programarRenderGraficas(false);
      },

      marcarTurnoEditado(loc, turno) {
        if (!loc || !loc.demanda) return;
        if (turno) {
          turno.modo_calculo = 'simulado_uniforme';
        }
        this.invalidarValidacionLocalidad(loc);
        this.programarRenderGraficas(false);
      },

      actualizarHorarioFranja(loc, turno) {
        if (!loc || !turno || !this.engine) return;
        const ini = String(turno.hora_inicio || '').trim();
        const fin = String(turno.hora_fin || '').trim();
        const mIni = ini.match(/^([01]?\d|2[0-3]):([0-5]\d)$/);
        const mFin = fin.match(/^([01]?\d|2[0-3]):([0-5]\d)$/);
        if (mIni && mFin) {
          const sMin = parseInt(mIni[1], 10) * 60 + parseInt(mIni[2], 10);
          let eMin = parseInt(mFin[1], 10) * 60 + parseInt(mFin[2], 10);
          if (eMin <= sMin) eMin += 1440;
          const durHoras = this.engine.round2((eMin - sMin) / 60);
          const info = this.engine.clasificarIntervaloReloj(sMin, eMin);
          turno.horas = durHoras;
          turno.tipo = info.tipo;
          turno.cruza_medianoche = info.cruzaMedianoche;
          turno.horario = ini + '–' + fin + (info.cruzaMedianoche ? ' (+1 día)' : '');
        }
        this.marcarTurnoEditado(loc, turno);
      },

      ajustarPosicionesPuesto(loc, turno, pr, delta) {
        if (!pr) return;
        pr.posiciones = Math.max(0, Math.min(20, Number(pr.posiciones || 0) + delta));
        this.marcarTurnoEditado(loc, turno);
      },

      erroresValidacionActuales(loc) {
        if (!loc || !this.erroresValidacion) return [];
        return Array.isArray(this.erroresValidacion[loc.id]) ? this.erroresValidacion[loc.id] : [];
      },

      alternarValidacionDemanda(loc) {
        if (!loc || !loc.demanda || !loc.demanda.configurada || !this.engine) return;

        if (loc.demanda.validada) {
          loc.demanda.validada = false;
          loc.demanda.fuente = 'configurada_usuario';
          loc.demanda.etiqueta_fuente = 'Demanda simulada provisional (pendiente de validar)';
          this.erroresValidacion[loc.id] = [];
          this.avisar('Demanda simulada de ' + loc.nombre + ' devuelta a estado pendiente de validar.');
          this.programarRenderGraficas(true);
          return;
        }

        const resultado = this.engine.validarEscenarioDemanda(loc);
        if (!resultado.valida) {
          this.erroresValidacion[loc.id] = resultado.errores;
          this.avisar('Faltan requisitos por configurar antes de validar el escenario simulado.');
          return;
        }

        this.erroresValidacion[loc.id] = [];
        loc.demanda.validada = true;
        loc.demanda.fuente = 'configurada_usuario';
        loc.demanda.etiqueta_fuente = 'Demanda validada (solo escenario simulado; no modifica programación real)';
        this.avisar('Escenario simulado de ' + loc.nombre + ' marcado como validado (exclusivo de simulación).');
        this.programarRenderGraficas(true);
      },

      // --- Configuración de Demanda Operativa (escenarios rápidos editables sin inventar puestos) ---
      iniciarDemandaPersonalizada(loc, horasDia = 24, diasOp = 7, horaApertura = null, horaCierre = null) {
        if (!loc || !this.engine) return;
        const propuesta = this.engine.construirFranjasEscenarioRapido(horasDia, diasOp, horaApertura, horaCierre);

        loc.demanda = {
          configurada: true,
          validada: false,
          es_programacion_parcial: Boolean(loc.programacion_semanal && loc.programacion_semanal.estado === 'parcial'),
          fuente: 'configurada_usuario',
          etiqueta_fuente: 'Escenario rápido ' + propuesta.ventana_operacion_horas + ' h (' + propuesta.dias_operacion + ' días) · configura puestos y posiciones',
          ventana_operacion_horas: propuesta.ventana_operacion_horas,
          dias_operacion: propuesta.dias_operacion,
          hora_apertura: propuesta.hora_apertura,
          hora_cierre: propuesta.hora_cierre,
          horas_especiales_semana: 0,
          turnos: propuesta.turnos
        };
        if (this.erroresValidacion) {
          this.erroresValidacion[loc.id] = [];
        }
        this.avisar('Franjas editables cargadas para ' + loc.nombre + ' (' + propuesta.ventana_operacion_horas + ' h · ' + propuesta.dias_operacion + ' días). Configura puestos y posiciones.');
        this.programarRenderGraficas(true);
      },

      aplicarHorarioAperturaCierre(loc) {
        if (!loc || !loc.demanda || !this.engine) return;
        const apertura = loc.demanda.hora_apertura || '06:00';
        const cierre = loc.demanda.hora_cierre || '22:00';
        const dias = Number(loc.demanda.dias_operacion || 7);
        this.iniciarDemandaPersonalizada(loc, Number(loc.demanda.ventana_operacion_horas || 16), dias, apertura, cierre);
      },

      cargarReferenciaProgramacionReal(loc) {
        if (!loc || !loc.demanda_referencia) return;
        const ref = cloneDeep(loc.demanda_referencia);
        loc.demanda = {
          configurada: true,
          validada: false,
          hora_apertura: '',
          hora_cierre: '',
          ...ref
        };
        if (this.erroresValidacion) {
          this.erroresValidacion[loc.id] = [];
        }
        const horasObs = ref.horas_observadas_semana !== undefined ? this.fmtNum(ref.horas_observadas_semana, 1) + ' h' : '';
        this.avisar(
          'Referencia de programación real cargada en ' + loc.nombre +
          (horasObs ? ' (' + horasObs + ' observadas, pendiente de validar).' : ' (pendiente de validar).')
        );
        this.programarRenderGraficas(true);
      },

      limpiarDemandaLocalidad(loc) {
        if (!loc) return;
        const esParcial = Boolean(loc.programacion_semanal && loc.programacion_semanal.estado === 'parcial');
        loc.demanda = {
          configurada: false,
          validada: false,
          es_programacion_parcial: esParcial,
          fuente: 'por_configurar',
          etiqueta_fuente: esParcial ? 'Demanda pendiente de validar' : 'Demanda por configurar',
          ventana_operacion_horas: 0,
          dias_operacion: 7,
          hora_apertura: '',
          hora_cierre: '',
          horas_especiales_semana: 0,
          turnos: []
        };
        if (this.erroresValidacion) {
          this.erroresValidacion[loc.id] = [];
        }
        this.programarRenderGraficas(true);
      },

      agregarTurnoDesdePlantilla(loc) {
        if (!loc || !loc.demanda) return;
        if (!loc.demanda.configurada) {
          loc.demanda = {
            configurada: true,
            validada: false,
            es_programacion_parcial: Boolean(loc.programacion_semanal && loc.programacion_semanal.estado === 'parcial'),
            fuente: 'configurada_usuario',
            etiqueta_fuente: 'Demanda simulada provisional (pendiente de validar)',
            ventana_operacion_horas: 0,
            dias_operacion: 7,
            hora_apertura: '',
            hora_cierre: '',
            horas_especiales_semana: 0,
            turnos: []
          };
        }
        const tplId = Number(this.plantillaSeleccionadaId || 0);
        const tpl = (loc.plantillas_activas || []).find((t) => Number(t.id) === tplId);

        if (tpl) {
          loc.demanda.turnos.push({
            clave: (tpl.clave || 'T') + '-' + (loc.demanda.turnos.length + 1),
            template_id: tpl.id,
            nombre: tpl.nombre,
            hora_inicio: tpl.hora_inicio,
            hora_fin: tpl.hora_fin,
            horario: tpl.hora_inicio + '–' + tpl.hora_fin + (tpl.cruza_medianoche ? ' (+1 día)' : ''),
            tipo: tpl.clasificacion || 'por_determinar',
            cruza_medianoche: Boolean(tpl.cruza_medianoche),
            horas: tpl.duracion_horas > 0 ? tpl.duracion_horas : 8,
            dias: Number(loc.demanda.dias_operacion || 7),
            modo_calculo: 'simulado_uniforme',
            puestos_requeridos: [
              { puesto_id: -1, nombre: 'Pendiente de configurar', posiciones: 0 }
            ]
          });
        } else {
          loc.demanda.turnos.push({
            clave: 'FR-' + (loc.demanda.turnos.length + 1),
            template_id: 0,
            nombre: 'Franja ' + (loc.demanda.turnos.length + 1),
            hora_inicio: '06:00',
            hora_fin: '14:00',
            horario: '06:00–14:00',
            tipo: 'diurna',
            cruza_medianoche: false,
            horas: 8,
            dias: Number(loc.demanda.dias_operacion || 7),
            modo_calculo: 'simulado_uniforme',
            puestos_requeridos: [
              { puesto_id: -1, nombre: 'Pendiente de configurar', posiciones: 0 }
            ]
          });
        }
        this.invalidarValidacionLocalidad(loc);
        this.plantillaSeleccionadaId = '';
        this.programarRenderGraficas(true);
      },

      eliminarTurnoSimulado(loc, idx) {
        if (!loc || !loc.demanda || !Array.isArray(loc.demanda.turnos)) return;
        loc.demanda.turnos.splice(idx, 1);
        if (loc.demanda.turnos.length === 0) {
          this.limpiarDemandaLocalidad(loc);
        } else {
          this.invalidarValidacionLocalidad(loc);
          this.programarRenderGraficas(true);
        }
      },

      agregarPuestoEnTurno(loc, turno) {
        if (!turno) return;
        if (!Array.isArray(turno.puestos_requeridos)) turno.puestos_requeridos = [];
        turno.puestos_requeridos.push({
          puesto_id: -1,
          nombre: 'Pendiente de configurar',
          posiciones: 0
        });
        this.marcarTurnoEditado(loc, turno);
      },

      eliminarPuestoEnTurno(loc, turno, pIdx) {
        if (!turno || !Array.isArray(turno.puestos_requeridos) || turno.puestos_requeridos.length <= 1) return;
        turno.puestos_requeridos.splice(pIdx, 1);
        this.marcarTurnoEditado(loc, turno);
      },

      paramsActuales(override = {}) {
        return {
          horasSemanales: this.horasSemanales,
          descansosSemana: this.descansosSemana,
          ausentismoPct: this.ausentismoPct,
          comodinesTotales: this.comodinesTotales,
          eficienciaComodinesPct: this.eficienciaComodinesPct,
          pctNuevasPlazas: this.economico.pct_nuevas_plazas,
          ...override
        };
      },

      avisar(msg) {
        if (typeof window.Notify !== 'undefined' && typeof window.Notify.info === 'function') {
          window.Notify.info(msg);
        }
      },

      setTab(tab) {
        this.tabActiva = tab;
      },

      seleccionarEscenario(escenario) {
        this.escenarioId = escenario.id;
        this.horasSemanales = Number(escenario.horas_semanales);
        this.escenarioPersonalizadoActivo = false;
        this.avisar('Escenario simulado: ' + escenario.etiqueta);
      },

      marcarPersonalizado() {
        const match = this.escenarios.find((e) => Number(e.horas_semanales) === Number(this.horasSemanales));
        if (match) {
          this.escenarioId = match.id;
          this.escenarioPersonalizadoActivo = false;
        } else {
          this.escenarioId = 'custom';
          this.escenarioPersonalizadoActivo = true;
        }
      },

      restablecerParametros() {
        if (!this.datasetOriginal) return;
        const alcancePrevio = this.alcanceEstacionId;
        this.inicializarDataset(cloneDeep(this.datasetOriginal), {}, false);
        this.alcanceEstacionId = alcancePrevio;
        if (alcancePrevio !== 'all') {
          this.estacionPlaneacionId = Number(alcancePrevio);
        }
        this.busquedaEstacion = '';
        this.filtroEstadoEstacion = 'all';
        this.escenarioPersonalizadoActivo = false;
        this.avisar('Simulación restablecida a los datos institucionales base.');
        this.programarRenderGraficas(true);
      },

      enfocarEstacion(estacionId) {
        this.estacionPlaneacionId = Number(estacionId);
        this.tabActiva = 'planeacion';
      },

      guardarEscenarioComparacion() {
        const res = this.resumenEjecutivo;
        const econ = this.impactoEconomico;
        const nombre = this.escenarioActivoObjeto
          ? this.escenarioActivoObjeto.etiqueta + ' (Simulado)'
          : 'Personalizado · ' + this.horasSemanales + ' h';
        const registro = {
          id: 'snap-' + Date.now(),
          nombre,
          demanda_validada: Boolean(res.todaDemandaValidada),
          estado_demanda_alcance: res.estadoDemandaAlcance || 'desconocida',
          alcance_demanda_texto: res.alcanceDemandaTexto || 'Demanda pendiente de validar',
          deficit_es_cero_legitimo: Boolean(res.deficitEsCeroLegitimo),
          localidades_con_demanda: Number(res.localidadesConDemanda || 0),
          localidades_con_demanda_validada: Number(res.localidadesConDemandaValidada || 0),
          total_localidades_alcance: Number(res.totalLocalidadesAlcance || 0),
          horas_semanales: Number(this.horasSemanales),
          descansos_semana: Number(this.descansosSemana),
          ausentismo_pct: Number(this.ausentismoPct),
          comodines_totales: Number(this.comodinesTotales),
          horas_requeridas: res.horasRequeridas,
          horas_cubiertas: res.horasCubiertas,
          deficit_localizado: res.deficitLocalizado,
          excedente_localizado: res.excedenteLocalizado,
          personal_equivalente: res.personalEquivalente,
          plazas_enteras: res.plazasEnteras,
          cobertura_pct: res.coberturaPct,
          cobertura_provisional_pct: res.coberturaProvisionalPct,
          costo_conocido: Boolean(econ.costoConocido),
          costo_mensual: econ.costoMensualTotal
        };
        this.escenariosGuardados = [registro, ...this.escenariosGuardados].slice(0, 3);
        this.avisar('Escenario guardado temporalmente en memoria (se borra al recargar la página).');
        this.programarRenderGraficas(true);
      },

      eliminarEscenarioGuardado(id) {
        this.escenariosGuardados = this.escenariosGuardados.filter((e) => e.id !== id);
        this.programarRenderGraficas(true);
      },

      // --- Personal comodín ---
      get comodinesAsignadosRed() {
        return this.localidadesSim.reduce((acc, s) => acc + Math.max(0, Number(s.comodines_asignados || 0)), 0);
      },

      get comodinesDisponiblesRed() {
        return Math.max(0, Number(this.comodinesTotales) - this.comodinesAsignadosRed);
      },

      ajustarComodinEstacion(estacionId, delta) {
        const st = this.localidadesSim.find((s) => s.id === Number(estacionId));
        if (!st) return;
        const siguiente = Number(st.comodines_asignados || 0) + delta;
        if (siguiente < 0) return;
        if (delta > 0 && this.comodinesDisponiblesRed <= 0) {
          this.avisar('No hay personal comodín disponible para redistribución.');
          return;
        }
        st.comodines_asignados = siguiente;
        this.programarRenderGraficas(false);
      },

      autoAsignarComodines() {
        if (!this.engine) return;
        const asignadas = this.engine.autoAsignarComodines(this.localidadesSim, this.paramsActuales());
        asignadas.forEach((st, idx) => {
          this.localidadesSim[idx].comodines_asignados = st.comodines_asignados;
        });
        this.avisar('Personal comodín reasignado en simulación a las localidades con mayor déficit.');
        this.programarRenderGraficas(false);
      },

      restaurarLocalidad(estacionId) {
        const base = this.localidadesBase.find((s) => s.id === Number(estacionId));
        const st = this.localidadesSim.find((s) => s.id === Number(estacionId));
        if (!base || !st) return;
        st.personal_fijo = base.personal_fijo;
        st.personal_disponible = base.personal_fijo;
        st.demanda = cloneDeep(base.demanda);
        this.avisar('Simulación de ' + st.nombre + ' restaurada al estado base.');
        this.programarRenderGraficas(true);
      },

      // --- Propiedades computadas ---
      get escenarioActivoObjeto() {
        return this.escenarios.find((e) => e.id === this.escenarioId) || null;
      },

      get resumenEjecutivo() {
        if (!this.engine || !this.localidadesSim.length) return {};
        return this.engine.consolidarResumen(this.localidadesSim, this.alcanceEstacionId, this.paramsActuales());
      },

      get evaluacionEstaciones() {
        return this.resumenEjecutivo.evaluadas || [];
      },

      get evaluacionEstacionesFiltradas() {
        const q = (this.busquedaEstacion || '').trim().toLowerCase();
        const rows = this.evaluacionEstaciones.filter((s) => {
          if (this.filtroEstadoEstacion !== 'all' && s.estado !== this.filtroEstadoEstacion) return false;
          if (q !== '') {
            const hay = (s.nombre + ' ' + s.tipo + ' ' + s.estadoLabel).toLowerCase();
            if (!hay.includes(q)) return false;
          }
          return true;
        });

        const col = this.ordenColumna;
        const mult = this.ordenDir === 'asc' ? 1 : -1;
        return [...rows].sort((a, b) => {
          const va = a[col];
          const vb = b[col];
          if (typeof va === 'string') return va.localeCompare(vb, 'es') * mult;
          return (Number(va || 0) - Number(vb || 0)) * mult;
        });
      },

      ordenarPor(col) {
        if (this.ordenColumna === col) {
          this.ordenDir = this.ordenDir === 'asc' ? 'desc' : 'asc';
        } else {
          this.ordenColumna = col;
          this.ordenDir = col === 'nombre' ? 'asc' : 'desc';
        }
      },

      get impactoEconomico() {
        if (!this.engine || !this.evaluacionEstaciones.length) return { porEstacion: [], costoConocido: false, estadoCosto: 'desconocido' };
        const refSem = this.escenarioActivoObjeto ? this.escenarioActivoObjeto.horas_adic_ref_semanal : 10;
        return this.engine.calcularImpactoEconomico(
          this.evaluacionEstaciones,
          this.paramsActuales(),
          this.economico,
          refSem
        );
      },

      get proyeccionAnualEscenarios() {
        if (!this.engine || !this.localidadesSim.length) return [];
        return this.engine.proyectarEscenarios(
          this.localidadesSim,
          this.alcanceEstacionId,
          this.escenarios,
          this.paramsActuales(),
          this.economico
        );
      },

      get proyeccionCapacidadReferencial() {
        if (!this.engine || !this.localidadesSim.length || typeof this.engine.proyectarCapacidadReferencial !== 'function') {
          return {
            esVistaRed: true,
            alcanceNombre: '',
            personalFijo: 0,
            comodinesAlcance: 0,
            personalActivo: 0,
            ausentismoPct: 0,
            horasBase: 48,
            capacidadBaseAjustada: 0,
            presupuestoValido: false,
            costoUnitarioCargado: null,
            filas: []
          };
        }
        return this.engine.proyectarCapacidadReferencial(
          this.localidadesSim,
          this.alcanceEstacionId,
          this.escenarios,
          this.paramsActuales(),
          this.economico
        );
      },

      get padronFechaReferenciaEsMx() {
        return (this.meta && this.meta.padron_fecha_referencia_es_mx) ? String(this.meta.padron_fecha_referencia_es_mx) : '';
      },

      get semanaContieneFechaPadron() {
        return !this.meta || this.meta.semana_contiene_fecha_padron !== false;
      },

      get avisoPadronVigente() {
        return (this.meta && this.meta.aviso_padron_vigente) ? String(this.meta.aviso_padron_vigente) : '';
      },

      get seriesGraficas() {
        if (!this.engine) return null;
        return this.engine.construirSeriesGraficas(
          this.proyeccionAnualEscenarios,
          this.evaluacionEstaciones,
          this.escenariosGuardados
        );
      },

      get estacionPlaneacionActual() {
        const found = this.localidadesSim.find((s) => s.id === Number(this.estacionPlaneacionId));
        return found || this.localidadesSim[0] || null;
      },

      get evaluacionPlaneacionActual() {
        const st = this.estacionPlaneacionActual;
        if (!st || !this.engine) return null;
        return this.engine.evaluarEstacion(st, this.paramsActuales());
      },

      get matrizSemanalDescansos() {
        if (!this.engine || !this.estacionPlaneacionActual) return [];
        const ev = this.evaluacionPlaneacionActual;
        return this.engine.calcularMatrizSemanalDescansos(
          this.estacionPlaneacionActual,
          this.paramsActuales(),
          null,
          ev ? ev.coberturaEfectiva : null
        );
      },

      clasificacionTurno(tipo) {
        return this.engine ? this.engine.clasificarTurno(tipo) : { etiqueta: 'Por determinar', franja: '', badgeClass: 'bg-secondary-subtle text-body-secondary border' };
      },

      horasEfectivasColaborador() {
        return this.engine ? this.engine.horasEfectivasPorColaborador(this.horasSemanales, this.ausentismoPct) : 0;
      },

      // --- Formateadores en español de México ---
      plural(cantidad, singular, pluralForma) {
        const n = Math.abs(Number(cantidad || 0));
        return n === 1 ? singular : pluralForma;
      },

      fmtFechaEsMx(isoDate) {
        return formatDateEsMxShort(isoDate);
      },

      fmtSemanaEsMx() {
        if (this.semana && this.semana.label_es_mx) return this.semana.label_es_mx;
        if (this.semana && this.semana.week_start && this.semana.week_end) {
          return formatDateEsMxShort(this.semana.week_start) + ' al ' + formatDateEsMxShort(this.semana.week_end);
        }
        return formatDateEsMxShort(this.weekStart);
      },

      fmtNum(val, dec = 0) {
        const clean = this.engine ? this.engine.cleanZero(val) : (Math.abs(Number(val || 0)) < 0.005 ? 0 : Number(val || 0));
        return clean.toLocaleString('es-MX', {
          minimumFractionDigits: dec,
          maximumFractionDigits: dec
        });
      },

      fmtSignedHours(val, dec = 1) {
        const clean = this.engine ? this.engine.cleanZero(val) : (Math.abs(Number(val || 0)) < 0.005 ? 0 : Number(val || 0));
        if (clean === 0) return '0 h';
        const sign = clean > 0 ? '+' : '-';
        return sign + Math.abs(clean).toLocaleString('es-MX', {
          minimumFractionDigits: dec,
          maximumFractionDigits: dec
        }) + ' h';
      },

      fmtMXN(val) {
        const n = Math.round(Number(val || 0));
        return (Math.abs(n) === 0 ? 0 : n).toLocaleString('es-MX', {
          style: 'currency',
          currency: 'MXN',
          maximumFractionDigits: 0
        });
      },

      // --- Gráficas ApexCharts (con destrucción limpia en estados vacíos) ---
      chartThemeColors() {
        const isDark = document.documentElement.getAttribute('data-bs-theme') === 'dark';
        return {
          text: isDark ? '#cbd5e1' : '#5a6a85',
          grid: isDark ? 'rgba(255,255,255,0.08)' : '#e9eef5',
          tooltipTheme: isDark ? 'dark' : 'light'
        };
      },

      destruirChart(key) {
        if (this.charts[key]) {
          try { this.charts[key].destroy(); } catch (_e) {}
          this.charts[key] = null;
        }
      },

      destruirGraficasInactivas() {
        const mapa = {
          resumen: 'trayectoria',
          estaciones: 'estaciones',
          comparativa: 'comparativa',
          economico: 'economico'
        };
        const activaKey = mapa[this.tabActiva] || null;
        Object.keys(this.charts).forEach((k) => {
          if (k !== activaKey) this.destruirChart(k);
        });
      },

      programarRenderGraficas(forceRebuild) {
        this.$nextTick(() => {
          window.requestAnimationFrame(() => this.renderVisibleCharts(forceRebuild));
        });
      },

      renderVisibleCharts(forceRebuild = false) {
        if (typeof window.ApexCharts === 'undefined' || !this.seriesGraficas || this.cargando || this.errorCarga !== '') return;
        if (this.tabActiva === 'resumen') this.renderChartTrayectoria(forceRebuild);
        if (this.tabActiva === 'estaciones') this.renderChartEstaciones(forceRebuild);
        if (this.tabActiva === 'comparativa') this.renderChartComparativa(forceRebuild);
        if (this.tabActiva === 'economico') this.renderChartEconomico(forceRebuild);
      },

      mountOrUpdateChart(key, elId, options, forceRebuild) {
        const el = document.getElementById(elId);
        if (!el) {
          this.destruirChart(key);
          return;
        }
        if (this.charts[key] && (forceRebuild || !el.querySelector('.apexcharts-canvas'))) {
          this.destruirChart(key);
        }
        if (this.charts[key]) {
          this.charts[key].updateOptions(options, true, true);
        } else {
          this.charts[key] = new window.ApexCharts(el, options);
          this.charts[key].render();
        }
      },

      renderChartTrayectoria(forceRebuild) {
        const s = this.seriesGraficas.trayectoria;
        if (!s || !s.tieneDatos) {
          this.destruirChart('trayectoria');
          return;
        }
        const tc = this.chartThemeColors();
        const engineRef = this.engine;

        this.mountOrUpdateChart('trayectoria', 'cobertura-chart-trayectoria', {
          chart: { height: 310, type: 'line', stacked: false, toolbar: { show: false }, fontFamily: 'inherit' },
          stroke: { width: [0, 0, 3], curve: 'smooth' },
          plotOptions: { bar: { borderRadius: 5, columnWidth: '46%' } },
          colors: ['#1f5f9b', '#3aa0d8', '#fa896b'],
          series: [
            { name: 'Horas requeridas', type: 'column', data: s.horasRequeridas },
            { name: 'Horas cubiertas estimadas', type: 'column', data: s.horasCubiertas },
            { name: 'Porcentaje de cobertura', type: 'line', data: s.coberturaPct }
          ],
          xaxis: {
            categories: s.categories,
            labels: { style: { colors: tc.text, fontSize: '12px', fontWeight: 600 } }
          },
          yaxis: [
            {
              seriesName: 'Horas requeridas',
              min: 0,
              max: s.maxHorasEje,
              title: { text: 'Horas semanales', style: { color: tc.text } },
              labels: {
                style: { colors: tc.text },
                formatter: (v) => Math.round(v).toLocaleString('es-MX') + ' h'
              }
            },
            {
              seriesName: 'Horas requeridas',
              min: 0,
              max: s.maxHorasEje,
              show: false
            },
            {
              seriesName: 'Porcentaje de cobertura',
              opposite: true,
              min: 0,
              max: 105,
              title: { text: 'Cobertura (%)', style: { color: tc.text } },
              labels: {
                style: { colors: tc.text },
                formatter: (v) => Math.round(v) + '%'
              }
            }
          ],
          markers: { size: [0, 0, 5] },
          legend: { position: 'top', labels: { colors: tc.text } },
          grid: { borderColor: tc.grid, strokeDashArray: 4 },
          tooltip: {
            shared: true,
            intersect: false,
            theme: tc.tooltipTheme,
            y: {
              formatter: (val, opts) => engineRef.formatearValorTooltipTrayectoria(val, opts.seriesIndex)
            }
          }
        }, forceRebuild);
      },

      renderChartEstaciones() {
        const s = this.seriesGraficas.estaciones;
        if (!s || !s.tieneDatos) {
          this.destruirChart('estaciones');
          return;
        }
        const tc = this.chartThemeColors();
        const esUnaEstacion = s.categories.length === 1;
        const chartHeight = esUnaEstacion ? 240 : Math.max(280, s.categories.length * 44);

        this.mountOrUpdateChart('estaciones', 'cobertura-chart-estaciones', {
          chart: { height: chartHeight, type: 'bar', stacked: true, toolbar: { show: false }, fontFamily: 'inherit' },
          plotOptions: {
            bar: {
              horizontal: !esUnaEstacion,
              borderRadius: 4,
              barHeight: '58%',
              columnWidth: esUnaEstacion ? '34%' : '52%'
            }
          },
          colors: ['#1f5f9b', '#fa896b'],
          series: [
            { name: 'Horas cubiertas estimadas', data: s.horasCubiertas },
            { name: 'Horas de cobertura faltantes', data: s.deficitLocalizado }
          ],
          xaxis: {
            categories: s.categories,
            labels: {
              style: { colors: tc.text, fontWeight: esUnaEstacion ? 600 : 400 },
              formatter: (v) => esUnaEstacion ? String(v) : (Math.round(Number(v || 0)) + ' h')
            }
          },
          yaxis: {
            labels: {
              style: { colors: tc.text, fontWeight: esUnaEstacion ? 400 : 600 },
              formatter: (v) => esUnaEstacion ? (Math.round(Number(v || 0)).toLocaleString('es-MX') + ' h') : String(v)
            }
          },
          dataLabels: { enabled: false },
          legend: { position: 'top', labels: { colors: tc.text } },
          grid: { borderColor: tc.grid, strokeDashArray: 4 },
          tooltip: {
            theme: tc.tooltipTheme,
            y: {
              formatter: (v) => Math.round(Number(v || 0)).toLocaleString('es-MX') + ' h'
            }
          }
        }, true);
      },

      renderChartComparativa(forceRebuild) {
        const s = this.seriesGraficas.comparativa;
        if (!s || !s.tieneDatos) {
          this.destruirChart('comparativa');
          return;
        }
        const tc = this.chartThemeColors();
        this.mountOrUpdateChart('comparativa', 'cobertura-chart-comparativa', {
          chart: { height: 310, type: 'bar', toolbar: { show: false }, fontFamily: 'inherit' },
          plotOptions: { bar: { borderRadius: 5, columnWidth: '48%' } },
          colors: ['#fa896b', '#1f5f9b'],
          series: [
            { name: 'Horas de cobertura faltantes (horas/semana)', data: s.deficitLocalizado },
            { name: 'Plazas adicionales estimadas', data: s.plazasEnteras }
          ],
          xaxis: {
            categories: s.categories,
            labels: { style: { colors: tc.text, fontWeight: 600 } }
          },
          yaxis: [
            {
              seriesName: 'Horas de cobertura faltantes (horas/semana)',
              min: 0,
              title: { text: 'Horas de cobertura faltantes', style: { color: tc.text } },
              labels: { style: { colors: tc.text }, formatter: (v) => Math.round(v) + ' h' }
            },
            {
              seriesName: 'Plazas adicionales estimadas',
              opposite: true,
              min: 0,
              max: s.maxPlazasEje,
              tickAmount: s.ticksPlazasEje,
              forceNiceScale: false,
              title: { text: 'Plazas enteras', style: { color: tc.text } },
              labels: { style: { colors: tc.text }, formatter: (v) => String(Math.round(v)) }
            }
          ],
          dataLabels: { enabled: false },
          legend: { position: 'top', labels: { colors: tc.text } },
          grid: { borderColor: tc.grid, strokeDashArray: 4 },
          tooltip: {
            shared: true,
            intersect: false,
            theme: tc.tooltipTheme,
            y: {
              formatter: (val, opts) => {
                const clean = this.engine ? this.engine.cleanZero(val) : Number(val || 0);
                if (opts.seriesIndex === 1) {
                  const n = Math.round(clean);
                  return n + ' ' + this.plural(n, 'plaza entera', 'plazas enteras');
                }
                return clean.toLocaleString('es-MX', { maximumFractionDigits: 1 }) + ' h';
              }
            }
          }
        }, forceRebuild);
      },

      renderChartEconomico(forceRebuild) {
        const s = this.seriesGraficas.economico;
        if (!s || !s.tieneDatos) {
          this.destruirChart('economico');
          return;
        }
        const tc = this.chartThemeColors();
        this.mountOrUpdateChart('economico', 'cobertura-chart-economico', {
          chart: { height: 300, type: 'bar', stacked: true, toolbar: { show: false }, fontFamily: 'inherit' },
          plotOptions: { bar: { borderRadius: 5, columnWidth: '46%' } },
          colors: ['#1f5f9b', '#3aa0d8'],
          series: [
            { name: 'Nuevas plazas enteras (MXN/mes)', data: s.costoPlazasMes },
            { name: 'Horas adicionales simuladas (MXN/mes)', data: s.costoAdicionalesMes }
          ],
          xaxis: {
            categories: s.categories,
            labels: { style: { colors: tc.text, fontWeight: 600 } }
          },
          yaxis: {
            min: 0,
            title: { text: 'Estimación mensual (MXN)', style: { color: tc.text } },
            labels: {
              style: { colors: tc.text },
              formatter: (v) => '$' + Math.round(v / 1000).toLocaleString('es-MX') + 'k'
            }
          },
          dataLabels: { enabled: false },
          legend: { position: 'top', labels: { colors: tc.text } },
          grid: { borderColor: tc.grid, strokeDashArray: 4 },
          tooltip: {
            theme: tc.tooltipTheme,
            y: {
              formatter: (v) =>
                Math.round(Number(v || 0)).toLocaleString('es-MX', {
                  style: 'currency',
                  currency: 'MXN',
                  maximumFractionDigits: 0
                })
            }
          }
        }, forceRebuild);
      }
    }));
  });
})();
