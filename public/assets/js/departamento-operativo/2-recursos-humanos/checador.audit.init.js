(function () {
  'use strict';

  const STATE_LABELS = {
    evaluated_no_findings: 'Control evaluado sin observaciones',
    review_required: 'Requiere revisión',
    insufficient_information: 'Información insuficiente',
    pending_validation: 'Pendiente de validación',
    not_applicable: 'No aplicable',
    control_unavailable: 'Control no disponible'
  };

  const TECHNICAL_STATUS_LABELS = {
    VERIFIED: 'Verificado',
    UNKNOWN: 'No determinado',
    INCOMPLETE: 'Incompleto',
    INCOMPLETE_PROVISIONAL: 'Incompleto · Provisional',
    PROVISIONAL: 'Provisional',
    PARTIAL: 'Parcial',
    PARTIAL_DATA: 'Datos parciales',
    AMBIGUOUS: 'Resultado ambiguo',
    COMPLETE: 'Completo',
    SUFFICIENT: 'Completo',
    ACTIVE: 'Activo',
    '1': 'Activo',
    INACTIVE: 'Inactivo',
    '0': 'Inactivo',
    REVOKED: 'Revocado',
    CANCELLED: 'Cancelado',
    CLOSED: 'Cerrado',
    USED: 'Utilizado',
    EXPIRED: 'Expirado',
    SYNCED: 'Sincronización reportada',
    UNSYNCED: 'Desfase reportado',
    DRIFT: 'Desfase reportado',
    OUT_OF_SYNC: 'Desfase reportado',
    CONNECTED: 'Conectado (reportado)',
    ONLINE: 'Conectado (reportado)',
    DISCONNECTED: 'Desconectado (reportado)',
    OFFLINE: 'Desconectado (reportado)',
    RECEIVED: 'Recibida',
    PROCESSED: 'Procesada',
    PAIRED: 'Pareada',
    EXACT_PAIR: 'Pareo exacto',
    UNPAIRED: 'Sin parear',
    SINGLE_ENTRY: 'Marcación única',
    SINGLE_PUNCH: 'Marcación única',
    MISSING_EXIT: 'Sin salida registrada',
    MISSING_ENTRY: 'Sin entrada registrada',
    NO_PUNCHES: 'Sin marcaciones',
    CALCULATED: 'Calculado',
    PENDING_SYNC: 'Sincronización pendiente',
    PENDING_SYNC_COMPLETION: 'Pendiente de cierre de sincronización',
    SCHEDULED: 'Jornada programada',
    DAY_OFF: 'Día de descanso',
    UNSCHEDULED: 'Sin programación',
    UNSCHEDULED_DAY: 'Sin programación',
    TEMPORARY_CODE: 'Código temporal',
    AUTHORIZED_LATENESS_APPLIED: 'Retardo autorizado aplicado',
    AUTHORIZED_EARLY_DEPARTURE_APPLIED: 'Salida anticipada autorizada aplicada',
    EVALUATED: 'Evaluada',
    NOT_REQUIRED: 'No requerida',
    PENDING_REVIEW: 'Pendiente de revisión',
    AUTHORIZED: 'Autorizada',
    APPROVED: 'Autorizada',
    REJECTED: 'Rechazada',
    PENDING: 'Pendiente de autorización',
    PENDING_APPROVAL: 'Pendiente de autorización',
    RESOLVED_PENDING_AUTHORIZATION: 'En revisión para autorización',
    REVIEW_REQUIRED: 'Requiere revisión',
    APPLIED: 'Aplicada'
  };

  function translateTechnicalStatus(raw) {
    const key = String(raw || '').trim().toUpperCase();
    if (!key) return 'No determinado';
    return TECHNICAL_STATUS_LABELS[key] || String(raw);
  }

  function stateLabel(code) {
    return STATE_LABELS[String(code || '')] || 'Control no disponible';
  }

  /**
   * Neutral/warning styling for non-evaluated or incomplete controls;
   * NEVER uses conclusive green for unknown, unavailable, pending, or insufficient states.
   */
  function stateBadgeClass(code) {
    switch (String(code || '')) {
      case 'evaluated_no_findings':
        return 'bg-success-subtle text-success border border-success-subtle';
      case 'review_required':
        return 'bg-danger-subtle text-danger border border-danger-subtle';
      case 'pending_validation':
        return 'bg-warning-subtle text-warning border border-warning-subtle';
      case 'insufficient_information':
        return 'bg-secondary-subtle text-body-secondary border';
      case 'not_applicable':
        return 'bg-light text-body-secondary border';
      case 'control_unavailable':
      default:
        return 'bg-secondary-subtle text-body-secondary border';
    }
  }

  function pad2(n) {
    return String(n).padStart(2, '0');
  }

  function isoFromDateParts(year, month1, day) {
    return year + '-' + pad2(month1) + '-' + pad2(day);
  }

  function addDaysIso(isoDate, deltaDays) {
    const parts = String(isoDate || '').split('-').map(Number);
    if (parts.length !== 3 || parts.some((v) => !Number.isFinite(v))) return isoDate;
    const d = new Date(Date.UTC(parts[0], parts[1] - 1, parts[2] + deltaDays));
    return isoFromDateParts(d.getUTCFullYear(), d.getUTCMonth() + 1, d.getUTCDate());
  }

  function mondayOfIso(isoDate) {
    const parts = String(isoDate || '').split('-').map(Number);
    if (parts.length !== 3 || parts.some((v) => !Number.isFinite(v))) return isoDate;
    const d = new Date(Date.UTC(parts[0], parts[1] - 1, parts[2]));
    const dow = d.getUTCDay(); // 0=Sun..6=Sat
    const offset = dow === 0 ? -6 : (1 - dow);
    d.setUTCDate(d.getUTCDate() + offset);
    return isoFromDateParts(d.getUTCFullYear(), d.getUTCMonth() + 1, d.getUTCDate());
  }

  function computeQuickPeriod(preset, todayIso) {
    const today = /^\d{4}-\d{2}-\d{2}$/.test(String(todayIso || '')) ? String(todayIso) : '2026-12-08';
    const currentMonday = mondayOfIso(today);
    switch (preset) {
      case 'today':
        return { dateFrom: today, dateTo: today };
      case 'current_week':
        return { dateFrom: currentMonday, dateTo: addDaysIso(currentMonday, 6) };
      case 'previous_week': {
        const prevMon = addDaysIso(currentMonday, -7);
        return { dateFrom: prevMon, dateTo: addDaysIso(prevMon, 6) };
      }
      case 'current_month': {
        const parts = today.split('-').map(Number);
        const firstDay = isoFromDateParts(parts[0], parts[1], 1);
        return { dateFrom: firstDay, dateTo: today };
      }
      default:
        return { dateFrom: currentMonday, dateTo: today };
    }
  }

  function formatMinutesAsHours(minutes) {
    if (minutes === null || minutes === undefined || Number.isNaN(Number(minutes))) return '—';
    const hrs = Number(minutes) / 60;
    return hrs.toLocaleString('es-MX', { minimumFractionDigits: 1, maximumFractionDigits: 2 }) + ' h';
  }

  function formatLatency(seconds) {
    if (seconds === null || seconds === undefined || Number.isNaN(Number(seconds))) return 'No disponible';
    const s = Number(seconds);
    const abs = Math.abs(s);
    const sign = s < 0 ? '-' : '';
    if (abs < 60) return sign + abs + ' s';
    if (abs < 3600) return sign + Math.round(abs / 60) + ' min';
    return sign + (abs / 3600).toFixed(1) + ' h';
  }

  if (typeof document !== 'undefined') {
    document.addEventListener('alpine:init', function () {
      window.Alpine.data('checadorAuditWorkspace', function () {
        return {
          dataUrl: '',
          csrfToken: '',
          todayLocal: '',
          workplaceId: 'all',
          workplaceName: 'Todas las estaciones',
          periodPreset: 'current_week',
          dateFrom: '',
          dateTo: '',
          workerId: '',
          captureMethod: '',
          eventType: '',
          reviewStatus: '',
          activeTab: 'summary',

          loading: false,
          errorMessage: '',
          refreshedAtLocal: '',
          workers: [],
          workersLoadedForScope: '',

          summaryData: null,
          attendanceData: null,
          attendancePage: 1,
          journeysData: null,
          journeysPage: 1,
          complianceData: null,
          devicesData: null,
          historyData: null,
          historyPage: 1,
          laborFileData: null,
          integrityData: null,

          punchDetail: null,
          punchDetailLoading: false,
          punchDetailError: '',

          _abortController: null,

          stateLabel: stateLabel,
          stateBadgeClass: stateBadgeClass,
          translateTechnicalStatus: translateTechnicalStatus,
          formatMinutesAsHours: formatMinutesAsHours,
          formatLatency: formatLatency,

          obtenerCsrfToken() {
            const meta = document.querySelector('meta[name="csrf-token"]');
            if (meta && meta.getAttribute('content')) return meta.getAttribute('content');
            return this.csrfToken || '';
          },

          actualizarCsrfToken(token) {
            if (!token) return;
            this.csrfToken = token;
            const meta = document.querySelector('meta[name="csrf-token"]');
            if (meta) meta.setAttribute('content', token);
            if (window.axios?.defaults?.headers?.common) {
              window.axios.defaults.headers.common['X-CSRF-TOKEN'] = token;
            }
          },

          async init() {
            const root = document.getElementById('checador-audit-root');
            this.dataUrl = root?.dataset.auditUrl || '';
            this.csrfToken = root?.dataset.csrfToken || '';
            this.todayLocal = root?.dataset.todayLocal || '';
            const initialWp = root?.dataset.selectedWorkplaceId || '';
            const initialDept = root?.dataset.selectedDepartmentId || '';
            if (initialDept && Number(initialDept) > 0) {
              this.workplaceId = String(initialDept);
            } else if (initialWp && Number(initialWp) > 0) {
              this.workplaceId = String(initialWp);
            } else {
              this.workplaceId = 'all';
            }
            this.workplaceName = root?.dataset.selectedWorkplaceName || 'Todas las estaciones';

            const initialRange = computeQuickPeriod('current_week', this.todayLocal);
            this.dateFrom = initialRange.dateFrom;
            this.dateTo = initialRange.dateTo;

            window.addEventListener('moduleStationChanged', (event) => {
              const detail = event?.detail || {};
              const nextId = detail.id_depto || detail.id_estacion || null;
              this.workplaceId = nextId ? String(nextId) : 'all';
              this.workplaceName = detail.nombre || 'Todas las estaciones';
              this.workerId = '';
              this.workersLoadedForScope = '';
              this.resetPagination();
              this.loadWorkers();
              this.loadActiveTab();
            });

            await this.loadWorkers();
            await this.loadActiveTab();
          },

          applyQuickPeriod(preset) {
            this.periodPreset = preset;
            if (preset !== 'custom') {
              const range = computeQuickPeriod(preset, this.todayLocal);
              this.dateFrom = range.dateFrom;
              this.dateTo = range.dateTo;
              this.resetPagination();
              this.loadActiveTab();
            }
          },

          onCustomDateChange() {
            this.periodPreset = 'custom';
          },

          applyFilters() {
            this.resetPagination();
            this.loadActiveTab();
          },

          resetPagination() {
            this.attendancePage = 1;
            this.journeysPage = 1;
            this.historyPage = 1;
          },

          setTab(tab) {
            if (this.activeTab === tab) return;
            this.activeTab = tab;
            this.errorMessage = '';
            this.loadActiveTab();
          },

          async postAudit(payload, allowRetry = true) {
            if (this._abortController) {
              this._abortController.abort();
            }
            this._abortController = typeof AbortController === 'function' ? new AbortController() : null;

            const headers = {
              'X-CSRF-TOKEN': this.obtenerCsrfToken(),
              Accept: 'application/json'
            };
            const options = { headers };
            if (this._abortController) {
              options.signal = this._abortController.signal;
            }

            try {
              const resp = await window.axios.post(this.dataUrl, payload, options);
              return resp.data;
            } catch (err) {
              if (err?.code === 'ERR_CANCELED' || err?.name === 'CanceledError') {
                return { canceled: true };
              }
              const status = err?.response?.status || 0;
              const body = err?.response?.data || {};
              if (status === 419 && allowRetry && body.new_token) {
                this.actualizarCsrfToken(body.new_token);
                return this.postAudit(payload, false);
              }
              const message = body?.error?.message || body?.message || 'No fue posible consultar la información de auditoría.';
              throw new Error(message);
            }
          },

          async loadWorkers() {
            if (this.workersLoadedForScope === this.workplaceId) return;
            try {
              const resp = await window.axios.post(
                this.dataUrl,
                { section: 'workers', workplace_id: this.workplaceId },
                { headers: { 'X-CSRF-TOKEN': this.obtenerCsrfToken(), Accept: 'application/json' } }
              );
              if (resp?.data?.success && Array.isArray(resp.data.data?.workers)) {
                this.workers = resp.data.data.workers;
                this.workersLoadedForScope = this.workplaceId;
              }
            } catch (e) {
              this.workers = [];
            }
          },

          async loadActiveTab() {
            if (this.activeTab === 'labor_file' && !this.workerId) {
              this.laborFileData = null;
              this.errorMessage = '';
              return;
            }

            this.loading = true;
            this.errorMessage = '';

            const payload = {
              section: this.activeTab,
              workplace_id: this.workplaceId,
              date_from: this.dateFrom,
              date_to: this.dateTo,
              worker_id: this.workerId || '',
              capture_method: this.captureMethod || '',
              event_type: this.eventType || '',
              review_status: this.reviewStatus || '',
              page: this.activeTab === 'attendance'
                ? this.attendancePage
                : (this.activeTab === 'journeys' ? this.journeysPage : (this.activeTab === 'history' ? this.historyPage : 1)),
              per_page: 25
            };

            try {
              const res = await this.postAudit(payload);
              if (res?.canceled) return;
              if (!res?.success) {
                throw new Error(res?.error?.message || 'No fue posible cargar la sección solicitada.');
              }
              const data = res.data || {};
              if (data.refreshed_at_local) {
                this.refreshedAtLocal = data.refreshed_at_local;
              }
              switch (this.activeTab) {
                case 'summary': this.summaryData = data; break;
                case 'attendance': this.attendanceData = data; break;
                case 'journeys': this.journeysData = data; break;
                case 'compliance': this.complianceData = data; break;
                case 'devices': this.devicesData = data; break;
                case 'history': this.historyData = data; break;
                case 'labor_file': this.laborFileData = data; break;
                case 'integrity_privacy': this.integrityData = data; break;
              }
            } catch (err) {
              this.errorMessage = err?.message || 'Ocurrió un error al consultar la auditoría.';
            } finally {
              this.loading = false;
            }
          },

          changePage(section, nextPage) {
            if (nextPage < 1) return;
            if (section === 'attendance') this.attendancePage = nextPage;
            if (section === 'journeys') this.journeysPage = nextPage;
            if (section === 'history') this.historyPage = nextPage;
            this.loadActiveTab();
          },

          async openPunchDetail(eventUuid) {
            if (!eventUuid) return;
            this.punchDetail = null;
            this.punchDetailError = '';
            this.punchDetailLoading = true;
            const modalEl = document.getElementById('aud01-punch-detail-modal');
            if (modalEl && window.bootstrap?.Modal) {
              window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
            }
            try {
              const resp = await window.axios.post(
                this.dataUrl,
                { section: 'punch_detail', workplace_id: this.workplaceId, event_uuid: eventUuid },
                { headers: { 'X-CSRF-TOKEN': this.obtenerCsrfToken(), Accept: 'application/json' } }
              );
              if (resp?.data?.success && resp.data.data?.punch) {
                this.punchDetail = resp.data.data.punch;
              } else {
                this.punchDetailError = resp?.data?.error?.message || 'No fue posible cargar el detalle de la marcación.';
              }
            } catch (err) {
              this.punchDetailError = err?.response?.data?.error?.message || 'No fue posible consultar el detalle de la marcación.';
            } finally {
              this.punchDetailLoading = false;
            }
          },

          async copyReference(uuid) {
            const val = String(uuid || '').trim();
            if (!val) return;
            try {
              if (navigator.clipboard?.writeText) {
                await navigator.clipboard.writeText(val);
                if (window.Notify?.success) window.Notify.success('Referencia copiada');
              }
            } catch (e) {
              if (window.Notify?.warning) window.Notify.warning('No fue posible copiar la referencia.');
            }
          }
        };
      });
    });
  }

  const exported = {
    STATE_LABELS,
    TECHNICAL_STATUS_LABELS,
    stateLabel,
    stateBadgeClass,
    translateTechnicalStatus,
    computeQuickPeriod,
    formatMinutesAsHours,
    formatLatency
  };
  if (typeof module === 'object' && module.exports) {
    module.exports = exported;
  } else if (typeof window !== 'undefined') {
    window.ChecadorAuditHelpers = exported;
  }
}());
