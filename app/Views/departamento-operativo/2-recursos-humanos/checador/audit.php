<?php

declare(strict_types=1);

$esc = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$selectedWorkplaceId = isset($selectedWorkplaceId) ? (int) $selectedWorkplaceId : 0;
$selectedDepartmentId = isset($selectedDepartmentId) ? (int) $selectedDepartmentId : 0;
$selectedWorkplaceName = is_string($selectedWorkplaceName ?? null) ? $selectedWorkplaceName : 'Todas las estaciones';
$todayLocal = is_string($todayLocal ?? null) ? $todayLocal : date('Y-m-d');
$auditDataUrl = is_string($auditDataUrl ?? null) ? $auditDataUrl : '';
$csrfToken = is_string($csrfToken ?? null) ? $csrfToken : '';
?>

<div id="checador-audit-root"
     class="mt-2 mb-5"
     aria-label="Auditoría del Checador"
     x-data="checadorAuditWorkspace()"
     x-init="init()"
     data-selected-workplace-id="<?= $selectedWorkplaceId ?>"
     data-selected-department-id="<?= $selectedDepartmentId ?>"
     data-selected-workplace-name="<?= $esc($selectedWorkplaceName) ?>"
     data-today-local="<?= $esc($todayLocal) ?>"
     data-audit-url="<?= $esc($auditDataUrl) ?>"
     data-csrf-token="<?= $esc($csrfToken) ?>">

    <!-- Barra superior compacta homologada con Planeación de cobertura (sin título duplicado) -->
    <div class="card border shadow-none mb-3">
        <div class="card-body py-2 px-3">
            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 pb-2 mb-2 border-bottom small">
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <span class="fw-semibold text-body-secondary">Control operativo y cumplimiento laboral</span>
                    <span class="badge bg-success-subtle text-success border border-success-subtle">
                        <i class="ti ti-database me-1" aria-hidden="true"></i>Datos institucionales · Solo lectura
                    </span>
                    <span class="badge bg-primary-subtle text-primary border border-primary-subtle">
                        <i class="ti ti-building-store me-1" aria-hidden="true"></i>
                        <span x-text="workplaceName"></span>
                    </span>
                </div>
                <template x-if="refreshedAtLocal !== ''">
                    <span class="text-body-secondary">
                        Actualizado: <strong class="text-body" x-text="refreshedAtLocal"></strong>
                    </span>
                </template>
            </div>

            <!-- Filtros generales compactos -->
            <form class="row g-2 align-items-end" @submit.prevent="applyFilters()">
                <div class="col-12 col-xl-auto">
                    <label class="form-label small fw-semibold mb-1 d-block">Periodo rápido</label>
                    <div class="btn-group btn-group-sm flex-wrap" role="group" aria-label="Periodos rápidos de consulta">
                        <button type="button" class="btn" :class="periodPreset === 'today' ? 'btn-primary' : 'btn-outline-primary'" @click="applyQuickPeriod('today')">Hoy</button>
                        <button type="button" class="btn" :class="periodPreset === 'current_week' ? 'btn-primary' : 'btn-outline-primary'" @click="applyQuickPeriod('current_week')">Semana actual</button>
                        <button type="button" class="btn" :class="periodPreset === 'previous_week' ? 'btn-primary' : 'btn-outline-primary'" @click="applyQuickPeriod('previous_week')">Semana anterior</button>
                        <button type="button" class="btn" :class="periodPreset === 'current_month' ? 'btn-primary' : 'btn-outline-primary'" @click="applyQuickPeriod('current_month')">Mes actual</button>
                        <button type="button" class="btn" :class="periodPreset === 'custom' ? 'btn-primary' : 'btn-outline-primary'" @click="applyQuickPeriod('custom')">Personalizado</button>
                    </div>
                </div>
                <div class="col-6 col-md-3 col-xl-auto">
                    <label for="aud-date-from" class="form-label small fw-semibold mb-1">Desde</label>
                    <input type="date" id="aud-date-from" class="form-control form-control-sm" x-model="dateFrom" @change="onCustomDateChange()" required>
                </div>
                <div class="col-6 col-md-3 col-xl-auto">
                    <label for="aud-date-to" class="form-label small fw-semibold mb-1">Hasta</label>
                    <input type="date" id="aud-date-to" class="form-control form-control-sm" x-model="dateTo" @change="onCustomDateChange()" required>
                </div>
                <div class="col-12 col-md-6 col-xl-3">
                    <label for="aud-worker" class="form-label small fw-semibold mb-1">Colaborador</label>
                    <select id="aud-worker" class="form-select form-select-sm" x-model="workerId" @change="applyFilters()">
                        <option value="">Todos los colaboradores del alcance</option>
                        <template x-for="w in workers" :key="'w-' + w.worker_id">
                            <option :value="String(w.worker_id)"
                                    x-text="w.full_name + (w.employee_number ? (' · No. ' + w.employee_number) : '') + ' (' + w.workplace_name + ')'"></option>
                        </template>
                    </select>
                </div>
                <template x-if="activeTab === 'attendance'">
                    <div class="col-6 col-md-3 col-xl-auto">
                        <label for="aud-method" class="form-label small fw-semibold mb-1">Método</label>
                        <select id="aud-method" class="form-select form-select-sm" x-model="captureMethod" @change="applyFilters()">
                            <option value="">Todos</option>
                            <option value="BIOMETRIC">Registro biométrico</option>
                            <option value="PIN">PIN / Código temporal</option>
                        </select>
                    </div>
                </template>
                <template x-if="activeTab === 'history'">
                    <div class="col-6 col-md-3 col-xl-auto">
                        <label for="aud-event-type" class="form-label small fw-semibold mb-1">Tipo de evento</label>
                        <select id="aud-event-type" class="form-select form-select-sm" x-model="eventType" @change="applyFilters()">
                            <option value="">Todos</option>
                            <option value="incidences">Incidencias</option>
                            <option value="adjustments">Ajustes administrativos</option>
                            <option value="scheduling">Horarios y programación</option>
                            <option value="comodines">Comodines</option>
                            <option value="configuration">Configuración y permisos</option>
                            <option value="devices">Vinculación de lectores</option>
                            <option value="temporary_access">Acceso temporal</option>
                        </select>
                    </div>
                </template>
                <template x-if="activeTab === 'attendance' || activeTab === 'journeys'">
                    <div class="col-6 col-md-3 col-xl-auto">
                        <label for="aud-review-status" class="form-label small fw-semibold mb-1">Estado de revisión</label>
                        <select id="aud-review-status" class="form-select form-select-sm" x-model="reviewStatus" @change="applyFilters()">
                            <option value="">Todos</option>
                            <option value="evaluated_no_findings">Sin observaciones</option>
                            <option value="review_required">Requiere revisión</option>
                            <option value="pending_validation">Pendiente de validación</option>
                            <option value="insufficient_information">Información insuficiente</option>
                        </select>
                    </div>
                </template>
                <div class="col-12 col-md-auto ms-xl-auto">
                    <button type="submit" class="btn btn-sm btn-primary fw-semibold w-100" :disabled="loading">
                        <i class="ti ti-search me-1" aria-hidden="true"></i>Consultar
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Navegación interna: 8 pestañas homologadas -->
    <ul class="nav nav-pills flex-nowrap overflow-x-auto text-nowrap border-bottom pb-2 mb-3 gap-1" role="tablist">
        <li class="nav-item" role="presentation"><button type="button" class="nav-link py-2 px-3" :class="{ 'active': activeTab === 'summary' }" @click="setTab('summary')"><i class="ti ti-dashboard me-1" aria-hidden="true"></i>Resumen ejecutivo</button></li>
        <li class="nav-item" role="presentation"><button type="button" class="nav-link py-2 px-3" :class="{ 'active': activeTab === 'attendance' }" @click="setTab('attendance')"><i class="ti ti-fingerprint me-1" aria-hidden="true"></i>Registro de asistencia</button></li>
        <li class="nav-item" role="presentation"><button type="button" class="nav-link py-2 px-3" :class="{ 'active': activeTab === 'journeys' }" @click="setTab('journeys')"><i class="ti ti-clock-check me-1" aria-hidden="true"></i>Jornadas laborales</button></li>
        <li class="nav-item" role="presentation"><button type="button" class="nav-link py-2 px-3" :class="{ 'active': activeTab === 'compliance' }" @click="setTab('compliance')"><i class="ti ti-scale me-1" aria-hidden="true"></i>Cumplimiento laboral</button></li>
        <li class="nav-item" role="presentation"><button type="button" class="nav-link py-2 px-3" :class="{ 'active': activeTab === 'devices' }" @click="setTab('devices')"><i class="ti ti-device-desktop-analytics me-1" aria-hidden="true"></i>Dispositivos</button></li>
        <li class="nav-item" role="presentation"><button type="button" class="nav-link py-2 px-3" :class="{ 'active': activeTab === 'history' }" @click="setTab('history')"><i class="ti ti-history me-1" aria-hidden="true"></i>Historial administrativo</button></li>
        <li class="nav-item" role="presentation"><button type="button" class="nav-link py-2 px-3" :class="{ 'active': activeTab === 'labor_file' }" @click="setTab('labor_file')"><i class="ti ti-folder-check me-1" aria-hidden="true"></i>Expediente laboral</button></li>
        <li class="nav-item" role="presentation"><button type="button" class="nav-link py-2 px-3" :class="{ 'active': activeTab === 'integrity_privacy' }" @click="setTab('integrity_privacy')"><i class="ti ti-shield-lock me-1" aria-hidden="true"></i>Integridad y privacidad</button></li>
    </ul>

    <!-- Estado de carga / error -->
    <template x-if="loading">
        <div class="card border shadow-none mb-3">
            <div class="card-body py-4 text-center text-body-secondary">
                <div class="spinner-border spinner-border-sm text-primary me-2" role="status" aria-hidden="true"></div>
                Consultando evidencia institucional…
            </div>
        </div>
    </template>

    <template x-if="!loading && errorMessage !== ''">
        <div class="alert alert-danger text-body d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3" role="alert">
            <div><i class="ti ti-alert-circle me-1" aria-hidden="true"></i><span x-text="errorMessage"></span></div>
            <button type="button" class="btn btn-sm btn-outline-danger bg-body" @click="loadActiveTab()">
                <i class="ti ti-refresh me-1" aria-hidden="true"></i>Reintentar
            </button>
        </div>
    </template>

    <!-- =========================================================
         PESTAÑA 1: RESUMEN EJECUTIVO
         ========================================================= -->
    <template x-if="!loading && activeTab === 'summary' && summaryData">
        <section aria-label="Resumen ejecutivo de auditoría">
            <div class="alert alert-secondary text-body py-2 px-3 small mb-3" role="status">
                <i class="ti ti-info-circle text-primary me-1" aria-hidden="true"></i>
                <strong x-text="summaryData.scope_label"></strong> · Periodo: <strong x-text="summaryData.period_label"></strong>.
                <span x-text="summaryData.disclaimer"></span>
                <template x-if="workerId !== '' && summaryData.filter_scope_note">
                    <div class="text-body-secondary mt-1" x-text="summaryData.filter_scope_note"></div>
                </template>
            </div>

            <!-- 6 tarjetas ejecutivas principales (sin nombres de tablas SQL en cuerpo principal; detalles ampliables) -->
            <div class="row g-3 mb-3">
                <template x-for="grp in (summaryData.executive_groups || [])" :key="'eg-' + grp.key">
                    <div class="col-12 col-sm-6 col-xl-4">
                        <div class="card border h-100 mb-0">
                            <div class="card-body p-3 d-flex flex-column justify-content-between gap-2">
                                <div>
                                    <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                                        <span class="small fw-semibold text-body-secondary lh-sm" x-text="grp.label"></span>
                                        <span class="badge rounded-pill" :class="stateBadgeClass(grp.state)" x-text="grp.state_label"></span>
                                    </div>
                                    <div class="fw-bold mb-1" :class="String(grp.value_display || '').length > 16 ? 'fs-5' : 'fs-4'" x-text="grp.value_display"></div>
                                    <div class="small text-body-secondary" x-text="grp.subtitle"></div>
                                </div>
                                <details class="small border-top pt-2">
                                    <summary class="text-primary fw-semibold">Ver detalle e indicadores secundarios</summary>
                                    <ul class="list-unstyled mb-0 mt-2 d-flex flex-column gap-1">
                                        <template x-for="(det, di) in (grp.details || [])" :key="grp.key + '-d-' + di">
                                            <li class="d-flex justify-content-between gap-2 text-body-secondary">
                                                <span x-text="det.label + ':'"></span>
                                                <span class="text-body text-end text-break" x-text="det.value"></span>
                                            </li>
                                        </template>
                                    </ul>
                                </details>
                            </div>
                        </div>
                    </div>
                </template>
            </div>

            <!-- Sección clara de estado operativo (6 componentes separados) -->
            <div class="card border mb-3">
                <div class="card-header bg-body-tertiary py-2 px-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <h3 class="h6 fw-semibold mb-0"><i class="ti ti-activity-heartbeat text-primary me-1" aria-hidden="true"></i>Estado operativo por componente</h3>
                    <span class="small text-body-secondary">Evaluación diferenciada por capacidad observable · Sin porcentajes globales</span>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0" style="font-size: .84rem;">
                            <thead class="table-light">
                                <tr>
                                    <th class="ps-3">Componente</th>
                                    <th>Estado</th>
                                    <th class="pe-3">Evidencia observada</th>
                                </tr>
                            </thead>
                            <tbody>
                                <template x-for="st in (summaryData.operative_status || [])" :key="'os-' + st.key">
                                    <tr>
                                        <td class="ps-3 fw-semibold text-nowrap" x-text="st.label"></td>
                                        <td>
                                            <span class="badge rounded-pill" :class="stateBadgeClass(st.state)" x-text="st.state_label"></span>
                                        </td>
                                        <td class="pe-3 text-body-secondary" x-text="st.summary"></td>
                                    </tr>
                                </template>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- Alertas operativas y capacidad de evaluación (sin falsa tranquilidad) -->
            <div class="card border mb-0">
                <div class="card-header bg-body-tertiary py-2 px-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <h3 class="h6 fw-semibold mb-0"><i class="ti ti-alert-triangle text-warning me-1" aria-hidden="true"></i>Alertas operativas basadas en evidencia</h3>
                    <template x-if="summaryData.alerts_summary">
                        <span class="badge rounded-pill"
                              :class="summaryData.alerts_summary.detected_count > 0 ? stateBadgeClass('review_required') : (summaryData.alerts_summary.unevaluated_controls_count > 0 ? stateBadgeClass('pending_validation') : stateBadgeClass('evaluated_no_findings'))"
                              x-text="summaryData.alerts_summary.detected_count > 0
                                  ? (summaryData.alerts_summary.detected_count + ' alerta(s) observada(s)')
                                  : (summaryData.alerts_summary.unevaluated_controls_count > 0
                                      ? ('Sin alertas · ' + summaryData.alerts_summary.unevaluated_controls_count + ' componente(s) sin evaluación completa')
                                      : 'Sin alertas en controles evaluados')"></span>
                    </template>
                </div>
                <div class="card-body p-3">
                    <template x-if="!summaryData.alerts || summaryData.alerts.length === 0">
                        <div class="alert alert-secondary text-body small mb-0 py-2 px-3" role="status"
                             x-text="summaryData.alerts_summary?.empty_state_message || 'No existen alertas detectadas con los controles evaluables del periodo.'"></div>
                    </template>
                    <template x-if="summaryData.alerts && summaryData.alerts.length > 0">
                        <div class="d-flex flex-column gap-2">
                            <template x-for="(al, idx) in summaryData.alerts" :key="'al-' + idx">
                                <div class="border rounded p-2 d-flex flex-wrap align-items-start justify-content-between gap-2">
                                    <div class="small">
                                        <div class="fw-semibold" x-text="al.title"></div>
                                        <div class="text-body-secondary" x-text="al.detail"></div>
                                        <div class="text-body-secondary" x-text="'Procedencia: ' + al.source"></div>
                                    </div>
                                    <span class="badge rounded-pill" :class="stateBadgeClass(al.state)" x-text="al.state_label"></span>
                                </div>
                            </template>
                        </div>
                    </template>
                </div>
            </div>
        </section>
    </template>

    <!-- =========================================================
         PESTAÑA 2: REGISTRO DE ASISTENCIA
         ========================================================= -->
    <template x-if="!loading && activeTab === 'attendance' && attendanceData">
        <section aria-label="Registro de asistencia original">
            <div class="card border mb-0">
                <div class="card-header bg-body-tertiary py-2 px-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div>
                        <h3 class="h6 fw-semibold mb-0">Marcaciones originales persistidas</h3>
                        <p class="small text-body-secondary mb-0" x-text="attendanceData.latency_note"></p>
                    </div>
                    <span class="badge bg-secondary-subtle text-body-secondary border"
                          x-text="(attendanceData.pagination?.total ?? 0) + ' registro(s)'"></span>
                </div>
                <div class="card-body p-3">
                    <template x-if="!attendanceData.items || attendanceData.items.length === 0">
                        <p class="text-body-secondary small mb-0">No se encontraron marcaciones originales para los filtros seleccionados.</p>
                    </template>
                    <template x-if="attendanceData.items && attendanceData.items.length > 0">
                        <div class="table-responsive">
                            <table class="table table-sm table-striped table-bordered align-middle mb-3 portal-table" style="font-size: .82rem;">
                                <thead>
                                    <tr>
                                        <th>Colaborador</th>
                                        <th>Estación</th>
                                        <th>Fecha laboral</th>
                                        <th>Captura local</th>
                                        <th>Zona reportada</th>
                                        <th>Recepción local</th>
                                        <th>Método</th>
                                        <th>Dispositivo</th>
                                        <th>Sello de integridad</th>
                                        <th class="text-center">Detalle</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <template x-for="item in attendanceData.items" :key="item.event_uuid">
                                        <tr>
                                            <td>
                                                <div class="fw-semibold" x-text="item.worker_name"></div>
                                                <template x-if="item.employee_number">
                                                    <div class="small text-body-secondary" x-text="'No. ' + item.employee_number"></div>
                                                </template>
                                            </td>
                                            <td x-text="item.workplace_name"></td>
                                            <td>
                                                <div x-text="item.labor_date_display"></div>
                                                <template x-if="!item.labor_date && item.labor_date_unaccredited_reason">
                                                    <div class="small text-body-secondary" x-text="item.labor_date_unaccredited_reason"></div>
                                                </template>
                                            </td>
                                            <td>
                                                <div x-text="item.capture_local_display || 'No disponible'"></div>
                                                <div class="small text-body-secondary" x-text="item.source_timestamp_raw || ''"></div>
                                            </td>
                                            <td x-text="item.source_timezone_reported || item.effective_timezone"></td>
                                            <td>
                                                <div x-text="item.received_local_display || 'No disponible'"></div>
                                                <div class="small text-body-secondary" x-text="'Latencia: ' + formatLatency(item.delivery_latency_seconds)"></div>
                                            </td>
                                            <td x-text="item.capture_method"></td>
                                            <td x-text="item.device_name"></td>
                                            <td>
                                                <span class="badge rounded-pill"
                                                      :class="item.has_seal ? stateBadgeClass('pending_validation') : stateBadgeClass('review_required')"
                                                      x-text="item.has_seal ? 'Sello presente' : 'Sin sello'"></span>
                                            </td>
                                            <td class="text-center">
                                                <button type="button" class="btn btn-sm btn-outline-primary" @click="openPunchDetail(item.event_uuid)">
                                                    <i class="ti ti-eye me-1" aria-hidden="true"></i>Ver
                                                </button>
                                            </td>
                                        </tr>
                                    </template>
                                </tbody>
                            </table>
                        </div>
                    </template>
                    <template x-if="attendanceData.pagination && attendanceData.pagination.total_pages > 1">
                        <div class="d-flex justify-content-between align-items-center small">
                            <span class="text-body-secondary" x-text="'Página ' + attendanceData.pagination.page + ' de ' + attendanceData.pagination.total_pages"></span>
                            <div class="btn-group btn-group-sm">
                                <button type="button" class="btn btn-outline-secondary" :disabled="attendancePage <= 1" @click="changePage('attendance', attendancePage - 1)">Anterior</button>
                                <button type="button" class="btn btn-outline-secondary" :disabled="attendancePage >= attendanceData.pagination.total_pages" @click="changePage('attendance', attendancePage + 1)">Siguiente</button>
                            </div>
                        </div>
                    </template>
                </div>
            </div>
        </section>
    </template>

    <!-- =========================================================
         PESTAÑA 3: JORNADAS LABORALES
         ========================================================= -->
    <template x-if="!loading && activeTab === 'journeys' && journeysData">
        <section aria-label="Trazabilidad de jornadas laborales">
            <div class="card border mb-0">
                <div class="card-header bg-body-tertiary py-2 px-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div>
                        <h3 class="h6 fw-semibold mb-0">Trazabilidad verificable: Marcación original → Pareo → Cálculo → Evaluación administrativa</h3>
                        <p class="small text-body-secondary mb-0">Consulta exclusiva de proyecciones persistidas sin recálculo local.</p>
                    </div>
                    <span class="badge bg-secondary-subtle text-body-secondary border"
                          x-text="(journeysData.pagination?.total ?? 0) + ' jornada(s)'"></span>
                </div>
                <div class="card-body p-3">
                    <template x-if="!journeysData.items || journeysData.items.length === 0">
                        <div class="alert alert-secondary text-body small mb-0" role="status"
                             x-text="journeysData.empty_notice || 'No se encontraron jornadas persistidas para los filtros seleccionados.'"></div>
                    </template>
                    <template x-if="journeysData.items && journeysData.items.length > 0">
                        <div class="table-responsive">
                            <table class="table table-sm table-striped table-bordered align-middle mb-3 portal-table" style="font-size: .82rem;">
                                <thead>
                                    <tr>
                                        <th>Colaborador / Estación</th>
                                        <th>Fecha laboral</th>
                                        <th>Marcaciones pareadas</th>
                                        <th>Pareo / Verificación de entrega</th>
                                        <th>Cálculo persistido</th>
                                        <th>Evaluación admin.</th>
                                        <th>Estado de auditoría</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <template x-for="(j, idx) in journeysData.items" :key="'j-' + idx">
                                        <tr>
                                            <td>
                                                <div class="fw-semibold" x-text="j.worker_name"></div>
                                                <div class="small text-body-secondary" x-text="j.workplace_name"></div>
                                            </td>
                                            <td>
                                                <div x-text="j.labor_date_display"></div>
                                                <div class="small text-body-secondary" x-text="j.schedule_type_label || j.schedule_type"></div>
                                            </td>
                                            <td class="text-center" x-text="j.chain.linked_punches_count"></td>
                                            <td>
                                                <div x-text="j.chain.pairing_status_label || translateTechnicalStatus(j.chain.pairing_status)"></div>
                                                <div class="small text-body-secondary" x-text="'Entrega: ' + (j.chain.level2_status_label || translateTechnicalStatus(j.chain.level2_status))"></div>
                                            </td>
                                            <td>
                                                <div x-text="j.chain.calculation_status_label || translateTechnicalStatus(j.chain.calculation_status)"></div>
                                                <div class="small text-body-secondary"
                                                     x-text="'Trab.: ' + (j.chain.worked_minutes === null ? 'No determinado' : formatMinutesAsHours(j.chain.worked_minutes)) + ' · Fuera horario: ' + (j.chain.outside_schedule_minutes === null ? 'No determinado' : formatMinutesAsHours(j.chain.outside_schedule_minutes))"></div>
                                            </td>
                                            <td>
                                                <div x-text="j.chain.admin_evaluation_status_label || translateTechnicalStatus(j.chain.admin_evaluation_status)"></div>
                                                <template x-if="j.chain.applied_incidences && j.chain.applied_incidences.length > 0">
                                                    <div class="small text-primary" x-text="j.chain.applied_incidences.length + ' incidencia(s) vinculada(s)'"></div>
                                                </template>
                                            </td>
                                            <td>
                                                <span class="badge rounded-pill" :class="stateBadgeClass(j.audit_state)" x-text="j.audit_state_label"></span>
                                                <div class="small text-body-secondary mt-1" x-text="j.audit_detail"></div>
                                            </td>
                                        </tr>
                                    </template>
                                </tbody>
                            </table>
                        </div>
                    </template>
                </div>
            </div>
        </section>
    </template>

    <!-- =========================================================
         PESTAÑA 4: CUMPLIMIENTO LABORAL (Matriz ejecutiva compacta)
         ========================================================= -->
    <template x-if="!loading && activeTab === 'compliance' && complianceData">
        <section aria-label="Indicadores de revisión laboral">
            <!-- Cabecera con reglas aplicables al periodo -->
            <div class="card border mb-3">
                <div class="card-body py-2 px-3 small">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-1">
                        <div class="fw-semibold">
                            <i class="ti ti-scale text-primary me-1" aria-hidden="true"></i>
                            <span x-text="complianceData.rule_version.label"></span>
                        </div>
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <template x-if="complianceData.period_classification">
                                <span class="badge rounded-pill"
                                      :class="stateBadgeClass(complianceData.period_classification.state)"
                                      x-text="complianceData.period_classification.label"></span>
                            </template>
                            <span class="badge bg-primary-subtle text-primary border border-primary-subtle"
                                  x-text="complianceData.period_display || (dateFrom + ' → ' + dateTo)"></span>
                        </div>
                    </div>
                    <div class="text-body-secondary" x-text="complianceData.rule_version.non_retroactive_notice"></div>
                    <template x-if="complianceData.rule_version.open_period_notice">
                        <div class="text-warning-emphasis mt-1"><i class="ti ti-clock-exclamation me-1" aria-hidden="true"></i><span x-text="complianceData.rule_version.open_period_notice"></span></div>
                    </template>
                    <template x-if="complianceData.rule_version.multi_year_notice">
                        <div class="text-warning-emphasis mt-1"><i class="ti ti-calendar-event me-1" aria-hidden="true"></i><span x-text="complianceData.rule_version.multi_year_notice"></span></div>
                    </template>
                    <template x-if="complianceData.rule_version.incomplete_week_notice">
                        <div class="text-warning-emphasis mt-1"><i class="ti ti-alert-triangle me-1" aria-hidden="true"></i><span x-text="complianceData.rule_version.incomplete_week_notice"></span></div>
                    </template>
                    <template x-if="workerId !== '' && complianceData.filter_scope_note">
                        <div class="text-body-secondary mt-1" x-text="complianceData.filter_scope_note"></div>
                    </template>
                    <div class="text-body-secondary mt-1" x-text="complianceData.legal_disclaimer"></div>
                </div>
            </div>

            <!-- Matriz ejecutiva de controles laborales -->
            <div class="card border mb-0">
                <div class="card-header bg-body-tertiary py-2 px-3 d-flex justify-content-between align-items-center">
                    <h3 class="h6 fw-semibold mb-0">Matriz de controles de supervisión laboral</h3>
                    <span class="badge bg-secondary-subtle text-body-secondary border" x-text="(complianceData.controls?.length ?? 0) + ' controles'"></span>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-sm table-striped align-middle mb-0" style="font-size: .83rem;">
                            <thead class="table-light">
                                <tr>
                                    <th class="ps-3">Control</th>
                                    <th>Fundamento normativo</th>
                                    <th>Resultado</th>
                                    <th>Estado</th>
                                    <th class="pe-3">Detalle ampliable</th>
                                </tr>
                            </thead>
                            <tbody>
                                <template x-for="ctrl in complianceData.controls" :key="ctrl.key">
                                    <tr>
                                        <td class="ps-3 fw-semibold" x-text="ctrl.title"></td>
                                        <td class="text-primary small" x-text="ctrl.legal_basis"></td>
                                        <td class="small" x-text="ctrl.result_short || ctrl.summary"></td>
                                        <td>
                                            <span class="badge rounded-pill" :class="stateBadgeClass(ctrl.state)" x-text="ctrl.state_label"></span>
                                        </td>
                                        <td class="pe-3 small">
                                            <details>
                                                <summary class="text-primary fw-semibold">Ver alcance y limitaciones</summary>
                                                <div class="mt-1 text-body" x-text="ctrl.summary"></div>
                                                <div class="mt-1 text-body-secondary" x-text="ctrl.limitation"></div>
                                            </details>
                                        </td>
                                    </tr>
                                </template>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </section>
    </template>

    <!-- =========================================================
         PESTAÑA 5: DISPOSITIVOS (Separación A estado más reciente vs B periodo consultado)
         ========================================================= -->
    <template x-if="!loading && activeTab === 'devices' && devicesData">
        <section aria-label="Monitoreo de lectores vinculados">
            <!-- A. Estado más reciente disponible del dispositivo -->
            <div class="card border mb-3">
                <div class="card-header bg-body-tertiary py-2 px-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div>
                        <h3 class="h6 fw-semibold mb-0">A. Estado más reciente disponible de lectores vinculados</h3>
                        <p class="small text-body-secondary mb-0">
                            Distingue actividad ocurrida dentro del periodo (<strong x-text="devicesData.period_display || (dateFrom + ' → ' + dateTo)"></strong>) frente al último registro histórico conocido.
                            <template x-if="workerId !== '' && devicesData.filter_scope_note">
                                <span x-text="' · ' + devicesData.filter_scope_note"></span>
                            </template>
                        </p>
                    </div>
                    <span class="badge bg-secondary-subtle text-body-secondary border" x-text="(devicesData.devices?.length ?? 0) + ' lector(es)'"></span>
                </div>
                <div class="card-body p-3">
                    <template x-if="!devicesData.devices || devicesData.devices.length === 0">
                        <p class="text-body-secondary small mb-0">No se encontraron lectores vinculados en las estaciones autorizadas.</p>
                    </template>
                    <template x-if="devicesData.devices && devicesData.devices.length > 0">
                        <div class="table-responsive">
                            <table class="table table-sm table-striped table-bordered align-middle mb-3 portal-table" style="font-size: .82rem;">
                                <thead>
                                    <tr>
                                        <th>Lector / Estación</th>
                                        <th>Actividad en periodo</th>
                                        <th>Última telemetría conocida</th>
                                        <th>Última marcación conocida</th>
                                        <th>Secuencias y fronteras</th>
                                        <th>Reloj reportado</th>
                                        <th>Estado observable</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <template x-for="dev in devicesData.devices" :key="'dev-' + dev.device_id">
                                        <tr>
                                            <td>
                                                <div class="fw-semibold" x-text="dev.device_name"></div>
                                                <div class="small text-body-secondary" x-text="dev.workplace_name + ' · ' + (dev.device_status_label || translateTechnicalStatus(dev.device_status))"></div>
                                                <div class="small text-body-secondary" x-text="dev.generation !== null ? ('Generación vigente: ' + dev.generation + (dev.generation_status_label ? ' (' + dev.generation_status_label + ')' : '')) : 'Sin generación'"></div>
                                                <template x-if="dev.historical_generations_count && dev.historical_generations_count > 0">
                                                    <details class="small mt-1">
                                                        <summary class="text-primary" x-text="dev.historical_generations_count + ' generación(es) histórica(s)'"></summary>
                                                        <ul class="mb-0 ps-3 text-body-secondary">
                                                            <template x-for="(hg, hi) in (dev.historical_generations || [])" :key="'hg-' + dev.device_id + '-' + hi">
                                                                <li x-text="hg.generation + ' (' + hg.status_label + ')' + (hg.closed_at_local ? (' · cerrada ' + hg.closed_at_local) : '')"></li>
                                                            </template>
                                                        </ul>
                                                    </details>
                                                </template>
                                            </td>
                                            <td class="small">
                                                <div x-text="(dev.period_punches_count ?? 0) + ' marcación(es)'"></div>
                                                <div class="text-body-secondary" x-text="(dev.period_telemetry_count ?? 0) + ' telemetría(s)'"></div>
                                            </td>
                                            <td class="small">
                                                <div x-text="dev.last_telemetry_local || 'Sin telemetría'"></div>
                                                <div class="text-body-secondary" x-text="dev.last_telemetry_age || '—'"></div>
                                            </td>
                                            <td class="small">
                                                <div x-text="dev.last_punch_local || 'Sin marcaciones'"></div>
                                                <div class="text-body-secondary" x-text="dev.last_punch_age || '—'"></div>
                                            </td>
                                            <td class="small">
                                                <div x-text="dev.sequence_min !== null ? ('Secuencias ' + dev.sequence_min + '–' + dev.sequence_max + ' (' + dev.observed_punches_total + ' totales)') : 'Sin secuencias'"></div>
                                                <details class="mt-1">
                                                    <summary class="text-primary">Detalle de fronteras</summary>
                                                    <div class="text-body-secondary mt-1" x-text="'Frontera de captura: ' + (dev.capture_frontier_seq !== null ? dev.capture_frontier_seq : 'No disponible')"></div>
                                                    <div class="text-body-secondary" x-text="dev.ack_frontier_status"></div>
                                                </details>
                                            </td>
                                            <td class="small">
                                                <div x-text="dev.clock_status_label"></div>
                                                <template x-if="dev.clock_status_reported">
                                                    <div class="text-body-secondary" x-text="'Código reportado: ' + dev.clock_status_reported"></div>
                                                </template>
                                            </td>
                                            <td>
                                                <span class="badge rounded-pill" :class="stateBadgeClass(dev.monitoring_state)" x-text="dev.monitoring_state_label"></span>
                                            </td>
                                        </tr>
                                    </template>
                                </tbody>
                            </table>
                        </div>
                    </template>
                    <ul class="small text-body-secondary mb-0 ps-3">
                        <template x-for="(note, i) in (devicesData.methodology_notes || [])" :key="'dn-' + i">
                            <li x-text="note"></li>
                        </template>
                    </ul>
                </div>
            </div>

            <!-- B. Eventos y evaluaciones de verificación de entrega correspondientes al periodo seleccionado -->
            <div class="card border mb-3">
                <div class="card-header bg-body-tertiary py-2 px-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div>
                        <h3 class="h6 fw-semibold mb-0">B. Evaluaciones de verificación de entrega en el periodo seleccionado</h3>
                        <p class="small text-body-secondary mb-0" x-text="'Periodo filtrado: ' + (devicesData.period_display || (dateFrom + ' → ' + dateTo)) + (devicesData.level2_summary?.temporal_criterion ? (' · ' + devicesData.level2_summary.temporal_criterion) : '')"></p>
                    </div>
                    <span class="badge bg-secondary-subtle text-body-secondary border"
                          x-text="(devicesData.level2_summary?.in_period_unique_windows ?? (devicesData.level2_windows_in_period?.length ?? 0)) + ' ventana(s) única(s)' + ((devicesData.level2_summary?.in_period_total_revisions ?? 0) > (devicesData.level2_summary?.in_period_unique_windows ?? 0) ? (' · ' + devicesData.level2_summary.in_period_total_revisions + ' evaluaciones') : '')"></span>
                </div>
                <div class="card-body p-3">
                    <template x-if="!devicesData.level2_windows_in_period || devicesData.level2_windows_in_period.length === 0">
                        <div class="alert alert-secondary text-body small mb-0 py-2 px-3" role="status">
                            No existen evaluaciones de verificación de entrega correspondientes al periodo seleccionado.
                        </div>
                    </template>
                    <template x-if="devicesData.level2_windows_in_period && devicesData.level2_windows_in_period.length > 0">
                        <div class="table-responsive">
                            <table class="table table-sm table-bordered align-middle mb-0 portal-table" style="font-size: .82rem;">
                                <thead>
                                    <tr>
                                        <th>Estación</th>
                                        <th>Ventana evaluada</th>
                                        <th>Completitud de entrega</th>
                                        <th>Cobertura operativa</th>
                                        <th>Estado de ventana</th>
                                        <th>Fecha de evaluación</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <template x-for="w in devicesData.level2_windows_in_period" :key="w.evaluation_ref">
                                        <tr>
                                            <td class="fw-semibold" x-text="w.workplace_name"></td>
                                            <td class="small" x-text="(w.window_from_local || '—') + ' → ' + (w.window_to_local || '—')"></td>
                                            <td x-text="w.delivery_completeness_label || translateTechnicalStatus(w.delivery_completeness)"></td>
                                            <td x-text="w.operational_coverage_label || translateTechnicalStatus(w.operational_coverage)"></td>
                                            <td x-text="w.window_status_label || translateTechnicalStatus(w.window_status)"></td>
                                            <td x-text="w.evaluated_at_local || '—'"></td>
                                        </tr>
                                    </template>
                                </tbody>
                            </table>
                        </div>
                    </template>
                </div>
            </div>

            <!-- Evidencia histórica separada explícitamente del periodo seleccionado -->
            <template x-if="devicesData.level2_windows_historical && devicesData.level2_windows_historical.length > 0">
                <div class="card border mb-0">
                    <div class="card-body py-2 px-3 small">
                        <details>
                            <summary class="fw-semibold text-body">
                                <i class="ti ti-archive text-warning me-1" aria-hidden="true"></i>
                                Evidencia histórica de verificación de entrega fuera del periodo seleccionado
                                (<span x-text="devicesData.level2_windows_historical.length"></span> evaluación(es) previas · Nivel 2)
                            </summary>
                            <p class="text-body-secondary mt-2 mb-2">
                                Estos registros corresponden a fechas anteriores y se conservan como evidencia histórica; no representan actividad del periodo filtrado.
                            </p>
                            <div class="table-responsive">
                                <table class="table table-sm table-bordered align-middle mb-0 portal-table" style="font-size: .8rem;">
                                    <thead>
                                        <tr>
                                            <th>Estación</th>
                                            <th>Ventana histórica</th>
                                            <th>Completitud de entrega</th>
                                            <th>Cobertura operativa</th>
                                            <th>Estado</th>
                                            <th>Evaluada</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <template x-for="w in devicesData.level2_windows_historical" :key="'h-' + w.evaluation_ref">
                                            <tr>
                                                <td class="fw-semibold" x-text="w.workplace_name"></td>
                                                <td x-text="(w.window_from_local || '—') + ' → ' + (w.window_to_local || '—')"></td>
                                                <td x-text="w.delivery_completeness_label || translateTechnicalStatus(w.delivery_completeness)"></td>
                                                <td x-text="w.operational_coverage_label || translateTechnicalStatus(w.operational_coverage)"></td>
                                                <td x-text="w.window_status_label || translateTechnicalStatus(w.window_status)"></td>
                                                <td x-text="w.evaluated_at_local || '—'"></td>
                                            </tr>
                                        </template>
                                    </tbody>
                                </table>
                            </div>
                        </details>
                    </div>
                </div>
            </template>
        </section>
    </template>

    <!-- =========================================================
         PESTAÑA 6: HISTORIAL ADMINISTRATIVO
         ========================================================= -->
    <template x-if="!loading && activeTab === 'history' && historyData">
        <section aria-label="Historial administrativo cronológico">
            <div class="card border mb-0">
                <div class="card-header bg-body-tertiary py-2 px-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <h3 class="h6 fw-semibold mb-0">Historial administrativo unificado</h3>
                    <span class="badge bg-secondary-subtle text-body-secondary border"
                          x-text="(historyData.pagination?.total ?? 0) + ' evento(s)'"></span>
                </div>
                <div class="card-body p-3">
                    <div class="alert alert-secondary text-body py-2 px-3 small mb-3" role="status">
                        <ul class="mb-0 ps-3">
                            <template x-for="(lim, i) in (historyData.limitations || [])" :key="'hl-' + i">
                                <li x-text="lim"></li>
                            </template>
                        </ul>
                    </div>
                    <template x-if="!historyData.items || historyData.items.length === 0">
                        <p class="text-body-secondary small mb-0">No se registraron movimientos administrativos para los filtros seleccionados.</p>
                    </template>
                    <template x-if="historyData.items && historyData.items.length > 0">
                        <div class="table-responsive">
                            <table class="table table-sm table-striped table-bordered align-middle mb-3 portal-table" style="font-size: .82rem;">
                                <thead>
                                    <tr>
                                        <th>Fecha y hora</th>
                                        <th>Tipo</th>
                                        <th>Acción</th>
                                        <th>Actor</th>
                                        <th>Estación</th>
                                        <th>Colaborador</th>
                                        <th>Motivo / Referencia</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <template x-for="(ev, idx) in historyData.items" :key="'ev-' + idx">
                                        <tr>
                                            <td class="text-nowrap" x-text="ev.date_local_display || 'No disponible'"></td>
                                            <td><span class="badge bg-primary-subtle text-primary border border-primary-subtle" x-text="ev.event_type_label"></span></td>
                                            <td class="fw-semibold" x-text="ev.action"></td>
                                            <td x-text="ev.actor_name"></td>
                                            <td x-text="ev.workplace_name"></td>
                                            <td x-text="ev.worker_name || '—'"></td>
                                            <td class="small">
                                                <template x-if="ev.reason"><div x-text="ev.reason"></div></template>
                                                <div class="text-body-secondary text-break" x-text="ev.reference"></div>
                                            </td>
                                        </tr>
                                    </template>
                                </tbody>
                            </table>
                        </div>
                    </template>
                    <template x-if="historyData.pagination && historyData.pagination.total_pages > 1">
                        <div class="d-flex justify-content-between align-items-center small">
                            <span class="text-body-secondary" x-text="'Página ' + historyData.pagination.page + ' de ' + historyData.pagination.total_pages"></span>
                            <div class="btn-group btn-group-sm">
                                <button type="button" class="btn btn-outline-secondary" :disabled="historyPage <= 1" @click="changePage('history', historyPage - 1)">Anterior</button>
                                <button type="button" class="btn btn-outline-secondary" :disabled="historyPage >= historyData.pagination.total_pages" @click="changePage('history', historyPage + 1)">Siguiente</button>
                            </div>
                        </div>
                    </template>
                </div>
            </div>
        </section>
    </template>

    <!-- =========================================================
         PESTAÑA 7: EXPEDIENTE LABORAL
         ========================================================= -->
    <template x-if="!loading && activeTab === 'labor_file'">
        <section aria-label="Expediente laboral por colaborador">
            <template x-if="!workerId">
                <div class="card border mb-0">
                    <div class="card-body py-4 text-center text-body-secondary">
                        <i class="ti ti-user-search fs-7 d-block mb-2 text-primary" aria-hidden="true"></i>
                        Selecciona un <strong>colaborador</strong> en el filtro superior y pulsa <strong>Consultar</strong> para integrar su expediente laboral del periodo.
                    </div>
                </div>
            </template>

            <template x-if="workerId && laborFileData">
                <div class="d-flex flex-column gap-3">
                    <!-- Avisos de fuentes opcionales no disponibles (sin ocultar errores ni inventar ceros) -->
                    <template x-if="laborFileData.source_warnings && laborFileData.source_warnings.length > 0">
                        <div class="alert alert-warning text-body py-2 px-3 small mb-0" role="status">
                            <div class="fw-semibold mb-1"><i class="ti ti-alert-triangle me-1" aria-hidden="true"></i>Algunas fuentes opcionales no estuvieron disponibles para esta consulta:</div>
                            <ul class="mb-0 ps-3">
                                <template x-for="(sw, i) in laborFileData.source_warnings" :key="'sw-' + i">
                                    <li><strong x-text="sw.source + ':'"></strong> <span x-text="sw.detail"></span></li>
                                </template>
                            </ul>
                        </div>
                    </template>

                    <div class="card border mb-0">
                        <div class="card-body p-3 d-flex flex-wrap justify-content-between align-items-center gap-3">
                            <div>
                                <h3 class="h5 fw-bold mb-1" x-text="laborFileData.worker.full_name"></h3>
                                <div class="small text-body-secondary">
                                    <span x-text="laborFileData.worker.workplace_name"></span>
                                    · <span x-text="laborFileData.worker.position_name"></span>
                                    <template x-if="laborFileData.worker.employee_number">
                                        <span> · No. <strong x-text="laborFileData.worker.employee_number"></strong></span>
                                    </template>
                                    · Periodo: <strong x-text="laborFileData.period_display"></strong>
                                </div>
                            </div>
                            <div class="d-flex flex-wrap gap-2 small">
                                <span class="badge bg-primary-subtle text-primary border border-primary-subtle"
                                      x-text="laborFileData.source_availability?.punches?.available === false ? 'Marcaciones: No disponible' : ((laborFileData.punches?.length ?? 0) + ' marcación(es)')"></span>
                                <span class="badge bg-secondary-subtle text-body-secondary border"
                                      x-text="laborFileData.source_availability?.journeys?.available === false ? 'Jornadas: No disponible' : ((laborFileData.journeys?.length ?? 0) + ' jornada(s)')"></span>
                                <span class="badge bg-secondary-subtle text-body-secondary border"
                                      x-text="laborFileData.source_availability?.incidences?.available === false ? 'Incidencias: No disponible' : ((laborFileData.incidences?.length ?? 0) + ' incidencia(s)')"></span>
                                <span class="badge rounded-pill"
                                      :class="laborFileData.outside_schedule_minutes_total === null ? stateBadgeClass('insufficient_information') : stateBadgeClass(laborFileData.outside_schedule_minutes_state || 'review_required')"
                                      x-text="laborFileData.outside_schedule_minutes_display || (laborFileData.outside_schedule_minutes_total === null ? 'Tiempo fuera de horario: No determinado' : ('Tiempo fuera de horario: ' + formatMinutesAsHours(laborFileData.outside_schedule_minutes_total)))"></span>
                            </div>
                        </div>
                    </div>

                    <div class="row g-3">
                        <div class="col-12 col-lg-6">
                            <div class="card border h-100 mb-0">
                                <div class="card-header bg-body-tertiary py-2 px-3"><h4 class="h6 fw-semibold mb-0">Programación histórica y referencia de nómina</h4></div>
                                <div class="card-body p-3 small">
                                    <template x-if="!laborFileData.schedules || laborFileData.schedules.length === 0">
                                        <p class="text-body-secondary mb-2">Sin asignaciones de turno registradas en el periodo.</p>
                                    </template>
                                    <template x-if="laborFileData.schedules && laborFileData.schedules.length > 0">
                                        <ul class="list-group list-group-flush mb-3">
                                            <template x-for="(sc, i) in laborFileData.schedules" :key="'sc-' + i">
                                                <li class="list-group-item px-0 py-1 d-flex justify-content-between gap-2">
                                                    <span class="fw-semibold" x-text="sc.template_name + ' (' + sc.schedule_window + ')'"></span>
                                                    <span class="text-body-secondary text-nowrap" x-text="sc.valid_from + ' → ' + sc.valid_to"></span>
                                                </li>
                                            </template>
                                        </ul>
                                    </template>
                                    <div class="border-top pt-2">
                                        <div class="d-flex justify-content-between align-items-center mb-1">
                                            <strong>Referencia de nómina (no monetaria)</strong>
                                            <span class="badge rounded-pill" :class="stateBadgeClass(laborFileData.payroll_reference.state)" x-text="laborFileData.payroll_reference.state_label"></span>
                                        </div>
                                        <div class="text-body-secondary" x-text="laborFileData.payroll_reference.message"></div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="col-12 col-lg-6">
                            <div class="card border h-100 mb-0">
                                <div class="card-header bg-body-tertiary py-2 px-3"><h4 class="h6 fw-semibold mb-0">Fuentes faltantes y alcance del expediente</h4></div>
                                <div class="card-body p-3 small d-flex flex-column gap-2">
                                    <template x-for="(me, i) in (laborFileData.missing_evidence || [])" :key="'me-' + i">
                                        <div class="border rounded p-2">
                                            <div class="d-flex justify-content-between align-items-start gap-2 mb-1">
                                                <strong x-text="me.title"></strong>
                                                <span class="badge rounded-pill" :class="stateBadgeClass(me.state)" x-text="me.state_label"></span>
                                            </div>
                                            <div class="text-body-secondary" x-text="me.detail"></div>
                                        </div>
                                    </template>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Marcaciones originales del colaborador en el periodo -->
                    <div class="card border mb-0">
                        <div class="card-header bg-body-tertiary py-2 px-3 d-flex justify-content-between align-items-center">
                            <h4 class="h6 fw-semibold mb-0">Marcaciones originales del periodo</h4>
                            <span class="badge bg-secondary-subtle text-body-secondary border" x-text="(laborFileData.punches?.length ?? 0) + ' registro(s)'"></span>
                        </div>
                        <div class="card-body p-3 small">
                            <template x-if="!laborFileData.punches || laborFileData.punches.length === 0">
                                <p class="text-body-secondary mb-0">Sin marcaciones originales registradas para este colaborador en el periodo seleccionado.</p>
                            </template>
                            <template x-if="laborFileData.punches && laborFileData.punches.length > 0">
                                <div class="table-responsive">
                                    <table class="table table-sm table-striped table-bordered align-middle mb-0 portal-table" style="font-size: .8rem;">
                                        <thead>
                                            <tr>
                                                <th>Fecha laboral</th>
                                                <th>Captura local</th>
                                                <th>Recepción local</th>
                                                <th>Método</th>
                                                <th>Dispositivo</th>
                                                <th>Sello</th>
                                                <th class="text-center">Detalle</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <template x-for="p in laborFileData.punches" :key="'lfp-' + p.event_uuid">
                                                <tr>
                                                    <td x-text="p.labor_date_display"></td>
                                                    <td x-text="p.capture_local_display || '—'"></td>
                                                    <td x-text="p.received_local_display || '—'"></td>
                                                    <td x-text="p.capture_method"></td>
                                                    <td x-text="p.device_name"></td>
                                                    <td>
                                                        <span class="badge rounded-pill"
                                                              :class="p.has_seal ? stateBadgeClass('pending_validation') : stateBadgeClass('review_required')"
                                                              x-text="p.has_seal ? 'Sello presente' : 'Sin sello'"></span>
                                                    </td>
                                                    <td class="text-center">
                                                        <button type="button" class="btn btn-sm btn-outline-primary" @click="openPunchDetail(p.event_uuid)">
                                                            <i class="ti ti-eye" aria-hidden="true"></i>
                                                        </button>
                                                    </td>
                                                </tr>
                                            </template>
                                        </tbody>
                                    </table>
                                </div>
                            </template>
                        </div>
                    </div>

                    <div class="card border mb-0">
                        <div class="card-header bg-body-tertiary py-2 px-3"><h4 class="h6 fw-semibold mb-0">Incidencias y revisiones del periodo</h4></div>
                        <div class="card-body p-3 small">
                            <template x-if="!laborFileData.incidences || laborFileData.incidences.length === 0">
                                <p class="text-body-secondary mb-0">Sin incidencias administrativas registradas en este periodo.</p>
                            </template>
                            <template x-if="laborFileData.incidences && laborFileData.incidences.length > 0">
                                <div class="d-flex flex-column gap-2">
                                    <template x-for="inc in laborFileData.incidences" :key="inc.uuid_incidencia">
                                        <div class="border rounded p-2">
                                            <div class="d-flex flex-wrap justify-content-between gap-2 mb-1">
                                                <strong x-text="(inc.category_label || inc.category) + ' · ' + inc.period_display"></strong>
                                                <span class="badge bg-secondary-subtle text-body-secondary border" x-text="inc.current_status_label || translateTechnicalStatus(inc.current_status)"></span>
                                            </div>
                                            <div class="text-body-secondary mb-1">Referencia: <code x-text="inc.uuid_incidencia"></code></div>
                                            <ul class="mb-0 ps-3">
                                                <template x-for="rev in inc.revisions" :key="inc.uuid_incidencia + '-' + rev.revision_number">
                                                    <li x-text="(rev.created_at_local || '—') + ' · ' + (rev.status_label || translateTechnicalStatus(rev.status)) + (rev.reason ? (' — ' + rev.reason) : '')"></li>
                                                </template>
                                            </ul>
                                        </div>
                                    </template>
                                </div>
                            </template>
                        </div>
                    </div>
                </div>
            </template>
        </section>
    </template>

    <!-- =========================================================
         PESTAÑA 8: INTEGRIDAD Y PRIVACIDAD
         ========================================================= -->
    <template x-if="!loading && activeTab === 'integrity_privacy' && integrityData">
        <section aria-label="Integridad probatoria y privacidad de datos">
            <div class="d-flex flex-column gap-3">
                <!-- A. Controles técnicos observables -->
                <div class="card border mb-0">
                    <div class="card-header bg-primary text-white py-2 px-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <h3 class="h6 text-white fw-semibold mb-0">A. Controles técnicos observables (en tiempo real)</h3>
                        <span class="badge bg-white text-primary" x-text="'Periodo: ' + (integrityData.period_display || (dateFrom + ' → ' + dateTo))"></span>
                    </div>
                    <div class="card-body p-3">
                        <div class="row g-3 mb-3">
                            <div class="col-12 col-md-4">
                                <div class="border rounded p-3 h-100 small d-flex flex-column justify-content-between">
                                    <div>
                                        <div class="text-body-secondary fw-semibold mb-1">Sellos de integridad almacenados en el periodo</div>
                                        <div class="fs-5 fw-bold"
                                             x-text="!integrityData.section_a_technical_controls.punches_seal_stats.available
                                                 ? 'No disponible'
                                                 : (integrityData.section_a_technical_controls.punches_seal_stats.total_queried === 0
                                                     ? 'Sin marcaciones en el periodo'
                                                     : (integrityData.section_a_technical_controls.punches_seal_stats.total_queried + ' marcaciones'))"></div>
                                        <div class="text-body-secondary mt-1" x-show="integrityData.section_a_technical_controls.punches_seal_stats.available && integrityData.section_a_technical_controls.punches_seal_stats.total_queried > 0"
                                             x-text="'Con sello almacenado: ' + integrityData.section_a_technical_controls.punches_seal_stats.with_seal + ' · Sin sello: ' + integrityData.section_a_technical_controls.punches_seal_stats.without_seal"></div>
                                        <template x-if="integrityData.section_a_technical_controls.punches_seal_stats.available && integrityData.section_a_technical_controls.punches_seal_stats.total_queried === 0">
                                            <details class="mt-1">
                                                <summary class="text-primary fw-semibold">Ver conteos del periodo</summary>
                                                <div class="text-body-secondary mt-1">Consultadas: 0 · Con sello: 0 · Sin sello: 0</div>
                                            </details>
                                        </template>
                                    </div>
                                    <div class="text-body-secondary border-top pt-2 mt-2">La presencia o ausencia de marcaciones no acredita por sí sola validez criptográfica ni ausencia de alteraciones.</div>
                                </div>
                            </div>
                            <div class="col-12 col-md-4">
                                <div class="border rounded p-3 h-100 small d-flex flex-column justify-content-between">
                                    <div>
                                        <div class="text-body-secondary fw-semibold mb-1">Disparadores de protección observados (no equivale a inmutabilidad verificada)</div>
                                        <div class="fs-5 fw-bold" x-text="integrityData.section_a_technical_controls.sql_immutability_triggers.available ? (integrityData.section_a_technical_controls.sql_immutability_triggers.count + ' disparador(es) en ' + (integrityData.section_a_technical_controls.sql_immutability_triggers.tables_with_triggers_count ?? (integrityData.section_a_technical_controls.sql_immutability_triggers.tables_protected?.length ?? 0)) + ' tabla(s)') : 'No disponible'"></div>
                                        <div class="text-body-secondary mt-1" x-text="integrityData.section_a_technical_controls.sql_immutability_triggers.note"></div>
                                    </div>
                                    <details class="border-top pt-2 mt-2">
                                        <summary class="text-primary fw-semibold">Ver detalle técnico de disparadores</summary>
                                        <div class="text-body-secondary mt-1" x-text="'Tablas con disparador observado: ' + ((integrityData.section_a_technical_controls.sql_immutability_triggers.tables_protected || []).join(', ') || 'Ninguna')"></div>
                                        <div class="text-body-secondary mt-1" x-text="'Revisiones de incidencias con disparador activo: ' + (integrityData.section_a_technical_controls.sql_immutability_triggers.m06_revisions_protected ? 'Sí' : 'No')"></div>
                                    </details>
                                </div>
                            </div>
                            <div class="col-12 col-md-4">
                                <div class="border rounded p-3 h-100 small d-flex flex-column justify-content-between">
                                    <div>
                                        <div class="text-body-secondary fw-semibold mb-1">Concesiones biométricas (solo metadatos)</div>
                                        <div class="fs-5 fw-bold" x-text="integrityData.section_a_technical_controls.biometric_grants_metadata.available ? (integrityData.section_a_technical_controls.biometric_grants_metadata.active + ' activa(s) / ' + integrityData.section_a_technical_controls.biometric_grants_metadata.revoked + ' revocada(s)') : 'No disponible'"></div>
                                        <div class="text-body-secondary mt-1" x-text="integrityData.section_a_technical_controls.biometric_protection_guarantee"></div>
                                    </div>
                                    <div class="text-body-secondary border-top pt-2 mt-2"
                                         x-text="'Telemetría de reloj en periodo: ' + (integrityData.section_a_technical_controls.device_clock_summary.telemetry_in_selected_period ?? 0) + ' · Lectores con último reporte histórico: ' + (integrityData.section_a_technical_controls.device_clock_summary.devices_with_telemetry ?? 0)"></div>
                                </div>
                            </div>
                        </div>
                        <div class="small text-body-secondary">
                            <div class="mb-1"><i class="ti ti-info-circle text-primary me-1" aria-hidden="true"></i><span x-text="integrityData.section_a_technical_controls.immutability_verification_note || integrityData.section_a_technical_controls.m06_history_limitation"></span></div>
                            <div><i class="ti ti-clock text-primary me-1" aria-hidden="true"></i><span x-text="integrityData.section_a_technical_controls.device_clock_summary.note"></span></div>
                            <template x-if="workerId !== '' && integrityData.filter_scope_note">
                                <div class="mt-1"><i class="ti ti-filter text-primary me-1" aria-hidden="true"></i><span x-text="integrityData.filter_scope_note"></span></div>
                            </template>
                        </div>
                    </div>
                </div>

                <!-- B. Verificaciones independientes -->
                <div class="card border mb-0">
                    <div class="card-header bg-body-tertiary py-2 px-3">
                        <h3 class="h6 fw-semibold mb-0">B. Verificaciones independientes</h3>
                    </div>
                    <div class="card-body p-3 d-flex flex-column gap-2">
                        <template x-for="(item, idx) in integrityData.section_b_independent_verifications" :key="'vb-' + idx">
                            <div class="border rounded p-2 small">
                                <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-1">
                                    <strong x-text="item.title"></strong>
                                    <span class="badge rounded-pill" :class="stateBadgeClass(item.state)" x-text="item.state_label"></span>
                                </div>
                                <div class="text-body-secondary" x-text="item.detail"></div>
                                <template x-if="item.technical_detail">
                                    <details class="mt-1">
                                        <summary class="text-primary">Referencia técnica</summary>
                                        <div class="text-body-secondary mt-1" x-text="item.technical_detail"></div>
                                    </details>
                                </template>
                            </div>
                        </template>
                    </div>
                </div>

                <!-- C. Requisitos legales y documentales -->
                <div class="card border mb-0">
                    <div class="card-header bg-body-tertiary py-2 px-3">
                        <h3 class="h6 fw-semibold mb-0">C. Requisitos legales y documentales (LFT · LFPDPPP · NOM-151)</h3>
                    </div>
                    <div class="card-body p-3 d-flex flex-column gap-2">
                        <template x-for="(req, idx) in integrityData.section_c_legal_documentary_requirements" :key="'vc-' + idx">
                            <div class="border rounded p-2 small">
                                <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-1">
                                    <strong x-text="req.title"></strong>
                                    <span class="badge rounded-pill" :class="stateBadgeClass(req.state)" x-text="req.state_label"></span>
                                </div>
                                <div class="text-body-secondary" x-text="req.detail"></div>
                            </div>
                        </template>
                    </div>
                </div>
            </div>
        </section>
    </template>

    <!-- Modal de detalle de marcación (solo lectura, sin contenido de sello ni plantillas) -->
    <div class="modal fade" id="aud01-punch-detail-modal" tabindex="-1" aria-labelledby="aud01-punch-detail-title" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header modal-colored-header bg-primary text-white">
                    <h3 class="modal-title text-white h5" id="aud01-punch-detail-title"><i class="ti ti-fingerprint me-1" aria-hidden="true"></i>Detalle de marcación original</h3>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
                </div>
                <div class="modal-body small">
                    <template x-if="punchDetailLoading">
                        <div class="text-center py-3 text-body-secondary"><div class="spinner-border spinner-border-sm text-primary me-2"></div>Cargando detalle…</div>
                    </template>
                    <template x-if="!punchDetailLoading && punchDetailError !== ''">
                        <div class="alert alert-danger mb-0" x-text="punchDetailError"></div>
                    </template>
                    <template x-if="!punchDetailLoading && punchDetail">
                        <div class="d-flex flex-column gap-3">
                            <dl class="row mb-0 border rounded p-3">
                                <dt class="col-sm-4 text-body-secondary">Colaborador</dt><dd class="col-sm-8 fw-semibold" x-text="punchDetail.worker_name"></dd>
                                <dt class="col-sm-4 text-body-secondary">Estación</dt><dd class="col-sm-8" x-text="punchDetail.workplace_name"></dd>
                                <dt class="col-sm-4 text-body-secondary">Fecha laboral</dt><dd class="col-sm-8" x-text="punchDetail.labor_date_display"></dd>
                                <dt class="col-sm-4 text-body-secondary">Captura local / original</dt><dd class="col-sm-8" x-text="(punchDetail.capture_local_display || '—') + (punchDetail.source_timestamp_raw ? (' (' + punchDetail.source_timestamp_raw + ')') : '')"></dd>
                                <dt class="col-sm-4 text-body-secondary">Zona reportada / efectiva</dt><dd class="col-sm-8" x-text="(punchDetail.source_timezone_reported || 'No reportada') + ' · Efectiva: ' + punchDetail.effective_timezone"></dd>
                                <dt class="col-sm-4 text-body-secondary">Recepción local</dt><dd class="col-sm-8" x-text="(punchDetail.received_local_display || '—') + ' (latencia: ' + formatLatency(punchDetail.delivery_latency_seconds) + ')'"></dd>
                                <dt class="col-sm-4 text-body-secondary">Método / Dispositivo</dt><dd class="col-sm-8" x-text="punchDetail.capture_method + ' · ' + punchDetail.device_name + (punchDetail.device_sequence !== null ? (' (secuencia ' + punchDetail.device_sequence + ')') : '')"></dd>
                                <dt class="col-sm-4 text-body-secondary">Estado de procesamiento</dt>
                                <dd class="col-sm-8">
                                    <span x-text="punchDetail.processing_status_label || translateTechnicalStatus(punchDetail.processing_status)"></span>
                                    <span class="text-body-secondary" x-text="' (' + punchDetail.processing_status + ')'"></span>
                                </dd>
                                <dt class="col-sm-4 text-body-secondary mb-0">Sello de integridad</dt>
                                <dd class="col-sm-8 mb-0">
                                    <span class="badge rounded-pill" :class="punchDetail.has_seal ? stateBadgeClass('pending_validation') : stateBadgeClass('review_required')"
                                          x-text="punchDetail.has_seal ? 'Sello presente (validez criptográfica pendiente)' : 'Sin sello almacenado'"></span>
                                    <div class="text-body-secondary mt-1" x-text="punchDetail.cryptographic_verification_note"></div>
                                </dd>
                            </dl>
                            <div class="border rounded p-3 d-flex flex-wrap align-items-center justify-content-between gap-2">
                                <div>
                                    <div class="text-body-secondary">Referencia de marcación (UUID)</div>
                                    <code class="text-body text-break user-select-all" x-text="punchDetail.event_uuid"></code>
                                </div>
                                <button type="button" class="btn btn-outline-secondary btn-sm" @click="copyReference(punchDetail.event_uuid)">
                                    <i class="ti ti-copy me-1" aria-hidden="true"></i>Copiar
                                </button>
                            </div>
                            <div class="text-body-secondary" x-text="punchDetail.read_only_notice"></div>
                        </div>
                    </template>
                </div>
            </div>
        </div>
    </div>
</div>
