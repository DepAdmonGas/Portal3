<?php

declare(strict_types=1);

$esc = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$selectedWorkplaceId = isset($selectedWorkplaceId) ? (int) $selectedWorkplaceId : 0;
$selectedDepartmentId = isset($selectedDepartmentId) ? (int) $selectedDepartmentId : 0;
$weekStart = is_string($weekStart ?? null) ? $weekStart : date('Y-m-d');
$baselineDataUrl = is_string($baselineDataUrl ?? null) ? $baselineDataUrl : '';
$csrfToken = is_string($csrfToken ?? null) ? $csrfToken : '';
?>

<div id="checador-coverage-planning-root"
     class="mt-3 mb-5"
     x-data="checadorCoveragePlanning()"
     x-init="init()"
     data-selected-workplace-id="<?= $selectedWorkplaceId ?>"
     data-selected-department-id="<?= $selectedDepartmentId ?>"
     data-week-start="<?= $esc($weekStart) ?>"
     data-baseline-url="<?= $esc($baselineDataUrl) ?>"
     data-csrf-token="<?= $esc($csrfToken) ?>">

    <!-- Estado de carga inicial -->
    <template x-if="cargando">
        <div class="card border shadow-none mb-3">
            <div class="card-body py-4 text-center text-body-secondary">
                <div class="spinner-border spinner-border-sm text-primary me-2" role="status" aria-hidden="true"></div>
                Consultando información institucional de solo lectura…
            </div>
        </div>
    </template>

    <!-- Estado de error de lectura (nunca sustituye silenciosamente con datos ficticios) -->
    <template x-if="!cargando && errorCarga !== ''">
        <div class="alert alert-danger text-body d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3" role="alert">
            <div>
                <i class="ti ti-alert-circle me-1" aria-hidden="true"></i>
                <span x-text="errorCarga"></span>
            </div>
            <button type="button" class="btn btn-sm btn-outline-danger bg-body" @click="consultarSemana(weekStart)">
                <i class="ti ti-refresh me-1" aria-hidden="true"></i>Reintentar
            </button>
        </div>
    </template>

    <!-- Contenido principal una vez consultada la fuente institucional -->
    <template x-if="!cargando && errorCarga === ''">
        <div>
            <!-- Barra superior: semana institucional + fecha de padrón + origen de datos + acciones -->
            <div class="card border shadow-none mb-3">
                <div class="card-body py-2 px-3 d-flex flex-wrap align-items-center justify-content-between gap-3">
                    <div class="d-flex flex-wrap align-items-center gap-2 small">
                        <span class="badge bg-success-subtle text-success border border-success-subtle">
                            <i class="ti ti-database me-1" aria-hidden="true"></i>Datos institucionales
                        </span>
                        <span class="badge bg-primary-subtle text-primary border border-primary-subtle">
                            <i class="ti ti-adjustments me-1" aria-hidden="true"></i>Modo simulación
                        </span>
                        <span class="text-body-secondary">
                            Programación semanal: <strong class="text-body" x-text="fmtSemanaEsMx()"></strong>
                        </span>
                        <template x-if="padronFechaReferenciaEsMx !== ''">
                            <span class="text-body-secondary">
                                · Padrón vigente al <strong class="text-body" x-text="padronFechaReferenciaEsMx"></strong>
                            </span>
                        </template>
                        <template x-if="padronFechaReferenciaEsMx !== '' && !semanaContieneFechaPadron">
                            <span class="badge bg-warning-subtle text-warning border border-warning-subtle"
                                  title="El padrón activo refleja el estado vigente actual y no un padrón histórico verificado para la semana consultada.">
                                <i class="ti ti-info-circle me-1" aria-hidden="true"></i>Padrón vigente (no histórico)
                            </span>
                        </template>
                        <template x-if="consultandoSemana">
                            <span class="spinner-border spinner-border-sm text-primary" role="status" aria-label="Consultando semana"></span>
                        </template>
                    </div>

                    <div class="d-flex flex-wrap align-items-center gap-2 ms-auto">
                        <!-- Selector institucional de semana (navegación exacta ±7 días vía POST autenticado, URL limpia) -->
                        <form class="d-flex flex-wrap align-items-center gap-1" @submit.prevent="consultarSemana(weekStart)">
                            <label for="cobertura-week-start" class="visually-hidden">Semana desde el lunes</label>
                            <div class="input-group input-group-sm w-auto">
                                <button type="button" class="btn btn-outline-primary" aria-label="Semana anterior"
                                        @click="navegarSemanaRelativa(-7)">
                                    <i class="ti ti-chevron-left" aria-hidden="true"></i>
                                </button>
                                <input type="date" id="cobertura-week-start" class="form-control" x-model="weekStart" required>
                                <button type="button" class="btn btn-outline-primary" aria-label="Semana siguiente"
                                        @click="navegarSemanaRelativa(7)">
                                    <i class="ti ti-chevron-right" aria-hidden="true"></i>
                                </button>
                            </div>
                            <button type="submit" class="btn btn-sm btn-outline-primary">Consultar</button>
                        </form>

                        <button type="button" class="btn btn-sm btn-primary fw-semibold"
                                title="Almacenamiento temporal en memoria del navegador; se borra al recargar la página"
                                @click="guardarEscenarioComparacion()">
                            <i class="ti ti-bookmark-plus me-1" aria-hidden="true"></i>Guardar escenario temporal
                        </button>
                        <button type="button" class="btn btn-sm btn-light border text-body fw-semibold" @click="restablecerParametros()">
                            <i class="ti ti-refresh me-1" aria-hidden="true"></i>Restablecer
                        </button>
                    </div>
                </div>
                <template x-if="padronFechaReferenciaEsMx !== '' && !semanaContieneFechaPadron && avisoPadronVigente !== ''">
                    <div class="border-top bg-body-tertiary px-3 py-2 small text-body-secondary">
                        <i class="ti ti-alert-circle text-warning me-1" aria-hidden="true"></i>
                        <span x-text="avisoPadronVigente"></span>
                    </div>
                </template>
            </div>

            <!-- Selector rápido de escenarios referenciales 2026–2030 -->
            <section class="mb-3" aria-label="Escenarios referenciales de reducción laboral">
                <div class="row row-cols-2 row-cols-md-3 row-cols-lg-5 g-2">
                    <template x-for="esc in escenarios" :key="esc.id">
                        <div class="col">
                            <button type="button"
                                    class="btn w-100 h-100 text-start p-3 border rounded-2"
                                    :class="escenarioId === esc.id ? 'btn-primary shadow-sm' : 'btn-light bg-body text-body'"
                                    @click="seleccionarEscenario(esc)">
                                <div class="d-flex justify-content-between align-items-center small">
                                    <span class="fw-semibold" :class="escenarioId === esc.id ? 'text-white-50' : 'text-body-secondary'" x-text="esc.anio"></span>
                                    <span class="badge rounded-pill"
                                          :class="escenarioId === esc.id ? 'bg-white text-primary' : 'bg-primary-subtle text-primary'"
                                          x-text="esc.delta_vs_base === 0 ? 'Base' : (esc.delta_vs_base + ' h')"></span>
                                </div>
                                <div class="fs-5 fw-bold lh-sm mt-1" x-text="esc.horas_semanales + ' horas/semana'"></div>
                                <div class="small text-truncate mt-1" :class="escenarioId === esc.id ? 'text-white-50' : 'text-body-secondary'" x-text="esc.titulo"></div>
                            </button>
                        </div>
                    </template>
                </div>
            </section>

            <!-- Navegación interna: 5 pestañas homologadas -->
            <ul class="nav nav-pills flex-nowrap overflow-x-auto text-nowrap border-bottom pb-2 mb-4 gap-1" role="tablist">
                <li class="nav-item" role="presentation">
                    <button type="button" class="nav-link py-2 px-3" :class="{ 'active': tabActiva === 'resumen' }" @click="setTab('resumen')">
                        <i class="ti ti-dashboard me-1" aria-hidden="true"></i>Resumen
                    </button>
                </li>
                <li class="nav-item" role="presentation">
                    <button type="button" class="nav-link py-2 px-3" :class="{ 'active': tabActiva === 'estaciones' }" @click="setTab('estaciones')">
                        <i class="ti ti-building-store me-1" aria-hidden="true"></i>Cobertura por estación
                        <span class="badge rounded-pill ms-1"
                              :class="resumenEjecutivo.estacionesConDeficit > 0 ? 'bg-danger text-white' : 'bg-secondary-subtle text-body'"
                              x-text="evaluacionEstaciones.length"></span>
                    </button>
                </li>
                <li class="nav-item" role="presentation">
                    <button type="button" class="nav-link py-2 px-3" :class="{ 'active': tabActiva === 'planeacion' }" @click="setTab('planeacion')">
                        <i class="ti ti-users-group me-1" aria-hidden="true"></i>Planeación de personal
                    </button>
                </li>
                <li class="nav-item" role="presentation">
                    <button type="button" class="nav-link py-2 px-3" :class="{ 'active': tabActiva === 'comparativa' }" @click="setTab('comparativa')">
                        <i class="ti ti-git-compare me-1" aria-hidden="true"></i>Comparativa
                    </button>
                </li>
                <li class="nav-item" role="presentation">
                    <button type="button" class="nav-link py-2 px-3" :class="{ 'active': tabActiva === 'economico' }" @click="setTab('economico')">
                        <i class="ti ti-report-money me-1" aria-hidden="true"></i>Impacto económico
                    </button>
                </li>
            </ul>

            <!-- =========================================================
                 PESTAÑA 1: RESUMEN
                 ========================================================= -->
            <template x-if="tabActiva === 'resumen'">
                <section aria-label="Resumen de cobertura y simulador">
                    <!-- 6 tarjetas KPI -->
                    <div class="row g-3 mb-4">
                        <!-- 1. Personal activo real -->
                        <div class="col-12 col-sm-6 col-lg-4 col-xxl-2">
                            <div class="card border h-100 mb-0">
                                <div class="card-body p-3 d-flex flex-column justify-content-between">
                                    <div class="d-flex align-items-start justify-content-between gap-2 mb-2">
                                        <div>
                                            <span class="text-body-secondary fw-semibold small d-block lh-sm">Personal activo real</span>
                                            <span class="badge bg-success-subtle text-success mt-1">Dato real</span>
                                        </div>
                                        <span class="round-40 rounded-circle bg-primary-subtle text-primary d-flex align-items-center justify-content-center flex-shrink-0">
                                            <i class="ti ti-users fs-5" aria-hidden="true"></i>
                                        </span>
                                    </div>
                                    <div>
                                        <h4 class="fw-bold mb-1" x-text="fmtNum(resumenEjecutivo.personalTotal) + ' ' + plural(resumenEjecutivo.personalTotal, 'colaborador', 'colaboradores')"></h4>
                                        <div class="small text-body-secondary lh-sm">
                                            <span x-text="resumenEjecutivo.personalFijo + ' ' + plural(resumenEjecutivo.personalFijo, 'fijo', 'fijos')"></span> ·
                                            <span>Programados: <strong class="text-body" x-text="resumenEjecutivo.personalProgramado || 0"></strong></span>
                                            <template x-if="resumenEjecutivo.esVistaRed">
                                                <span class="d-block" x-text="resumenEjecutivo.comodinesAsignados + ' ' + plural(resumenEjecutivo.comodinesAsignados, 'comodín asignado', 'comodines asignados') + ' · ' + resumenEjecutivo.comodinesDisponibles + ' disp.'"></span>
                                            </template>
                                            <template x-if="!resumenEjecutivo.esVistaRed">
                                                <span class="d-block" x-text="resumenEjecutivo.comodinesAsignados + ' ' + plural(resumenEjecutivo.comodinesAsignados, 'comodín asignado', 'comodines asignados')"></span>
                                            </template>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- 2. Demanda operativa (validada vs simulada vs horas programadas reales) -->
                        <div class="col-12 col-sm-6 col-lg-4 col-xxl-2">
                            <div class="card border h-100 mb-0">
                                <div class="card-body p-3 d-flex flex-column justify-content-between">
                                    <div class="d-flex align-items-start justify-content-between gap-2 mb-2">
                                        <div>
                                            <span class="text-body-secondary fw-semibold small d-block lh-sm">Demanda operativa</span>
                                            <span class="badge mt-1"
                                                  :class="resumenEjecutivo.todaDemandaValidada ? 'bg-primary-subtle text-primary' : (resumenEjecutivo.localidadesConDemanda > 0 ? 'bg-warning-subtle text-warning' : 'bg-secondary-subtle text-body-secondary')"
                                                  x-text="resumenEjecutivo.todaDemandaValidada ? 'Validada (sim.)' : (resumenEjecutivo.localidadesConDemanda > 0 ? 'Simulada provisional' : 'Pendiente de validar')"></span>
                                        </div>
                                        <span class="round-40 rounded-circle bg-info-subtle text-info d-flex align-items-center justify-content-center flex-shrink-0">
                                            <i class="ti ti-clock-hour-8 fs-5" aria-hidden="true"></i>
                                        </span>
                                    </div>
                                    <div>
                                        <h4 class="fw-bold mb-1"
                                            x-text="resumenEjecutivo.localidadesConDemanda > 0 ? (fmtNum(resumenEjecutivo.horasRequeridas, 1) + ' h/sem') : 'Pendiente de validar'"></h4>
                                        <div class="small text-body-secondary lh-sm">
                                            <span>Programadas reales: <strong class="text-body" x-text="fmtNum(resumenEjecutivo.horasProgramadasReales, 1) + ' h'"></strong></span>
                                            <template x-if="resumenEjecutivo.horasDemandaValidada > 0">
                                                <span class="d-block">Validada: <strong class="text-primary" x-text="fmtNum(resumenEjecutivo.horasDemandaValidada, 1) + ' h'"></strong></span>
                                            </template>
                                            <template x-if="resumenEjecutivo.localidadesPendientesValidar > 0">
                                                <span class="d-block text-warning"
                                                      x-text="resumenEjecutivo.localidadesPendientesValidar + ' ' + plural(resumenEjecutivo.localidadesPendientesValidar, 'localidad pendiente de validar', 'localidades pendientes de validar')"></span>
                                            </template>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- 3. Capacidad potencial estimada -->
                        <div class="col-12 col-sm-6 col-lg-4 col-xxl-2">
                            <div class="card border h-100 mb-0">
                                <div class="card-body p-3 d-flex flex-column justify-content-between">
                                    <div class="d-flex align-items-start justify-content-between gap-2 mb-2">
                                        <div>
                                            <span class="text-body-secondary fw-semibold small d-block lh-sm">Capacidad potencial</span>
                                            <span class="badge bg-info-subtle text-info mt-1">Simulado</span>
                                        </div>
                                        <span class="round-40 rounded-circle bg-primary-subtle text-primary d-flex align-items-center justify-content-center flex-shrink-0">
                                            <i class="ti ti-gauge fs-5" aria-hidden="true"></i>
                                        </span>
                                    </div>
                                    <div>
                                        <h4 class="fw-bold mb-1" x-text="fmtNum(resumenEjecutivo.capacidadPotencialEstimada, 1) + ' h/sem'"></h4>
                                        <div class="small text-body-secondary lh-sm">
                                            <span>Plantilla activa a <strong class="text-body" x-text="horasSemanales + ' h'"></strong></span>
                                            <template x-if="resumenEjecutivo.capacidadComodinesDisponibles > 0.01">
                                                <span class="d-block" x-text="'Reserva comodín: +' + fmtNum(resumenEjecutivo.capacidadComodinesDisponibles, 0) + ' h'"></span>
                                            </template>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- 4. Déficit localizado / excedente validado -->
                        <div class="col-12 col-sm-6 col-lg-4 col-xxl-2">
                            <div class="card border h-100 mb-0">
                                <div class="card-body p-3 d-flex flex-column justify-content-between">
                                    <div class="d-flex align-items-start justify-content-between gap-2 mb-2">
                                        <div>
                                            <span class="text-body-secondary fw-semibold small d-block lh-sm">Horas de cobertura faltantes</span>
                                            <span class="badge bg-info-subtle text-info mt-1"
                                                  x-text="resumenEjecutivo.todaDemandaValidada ? 'Simulado' : 'Provisional'"></span>
                                        </div>
                                        <span class="round-40 rounded-circle d-flex align-items-center justify-content-center flex-shrink-0"
                                              :class="resumenEjecutivo.localidadesConDemanda === 0 ? 'bg-secondary-subtle text-body-secondary' : (resumenEjecutivo.deficitLocalizado > 0.01 ? 'bg-danger-subtle text-danger' : (resumenEjecutivo.todaDemandaValidada ? 'bg-success-subtle text-success' : 'bg-warning-subtle text-warning'))">
                                            <i class="ti fs-5" :class="resumenEjecutivo.deficitLocalizado > 0.01 ? 'ti-alert-triangle' : (resumenEjecutivo.todaDemandaValidada ? 'ti-circle-check' : 'ti-clock')" aria-hidden="true"></i>
                                        </span>
                                    </div>
                                    <div>
                                        <h4 class="fw-bold mb-1"
                                            :class="resumenEjecutivo.localidadesConDemanda === 0 ? 'text-body-secondary' : (resumenEjecutivo.deficitLocalizado > 0.01 ? 'text-danger' : (resumenEjecutivo.todaDemandaValidada ? 'text-success' : 'text-warning'))"
                                            x-text="resumenEjecutivo.localidadesConDemanda === 0 ? 'Pendiente de validar' : (resumenEjecutivo.deficitLocalizado > 0.01 ? ('-' + fmtNum(resumenEjecutivo.deficitLocalizado, 1) + ' h/sem') : (resumenEjecutivo.todaDemandaValidada ? 'Sin déficit' : 'Sin déficit prov.'))"></h4>
                                        <div class="small text-body-secondary lh-sm">
                                            <template x-if="resumenEjecutivo.todaDemandaValidada">
                                                <span>
                                                    <span x-text="resumenEjecutivo.esVistaRed ? 'Excedente de cobertura: ' : 'Excedente de cobertura: '"></span>
                                                    <strong class="text-success" x-text="resumenEjecutivo.excedenteLocalizado > 0.01 ? ('+' + fmtNum(resumenEjecutivo.excedenteLocalizado, 1) + ' h') : '0 h'"></strong>
                                                </span>
                                            </template>
                                            <template x-if="!resumenEjecutivo.todaDemandaValidada">
                                                <span>Excedente no concluyente sin demanda validada</span>
                                            </template>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- 5. Personal adicional requerido -->
                        <div class="col-12 col-sm-6 col-lg-4 col-xxl-2">
                            <div class="card border h-100 mb-0">
                                <div class="card-body p-3 d-flex flex-column justify-content-between">
                                    <div class="d-flex align-items-start justify-content-between gap-2 mb-2">
                                        <div>
                                            <span class="text-body-secondary fw-semibold small d-block lh-sm">Personal adicional estimado</span>
                                            <span class="badge bg-info-subtle text-info mt-1">Estrategia activa</span>
                                        </div>
                                        <span class="round-40 rounded-circle bg-warning-subtle text-warning d-flex align-items-center justify-content-center flex-shrink-0">
                                            <i class="ti ti-user-plus fs-5" aria-hidden="true"></i>
                                        </span>
                                    </div>
                                    <div>
                                        <h4 class="fw-bold mb-1"
                                            x-text="resumenEjecutivo.localidadesConDemanda === 0 ? 'Pendiente de validar' : (resumenEjecutivo.plazasEnteras + ' ' + plural(resumenEjecutivo.plazasEnteras, 'plaza entera', 'plazas enteras'))"></h4>
                                        <template x-if="resumenEjecutivo.localidadesConDemanda > 0">
                                            <div class="small text-body-secondary lh-sm">
                                                <span>Equivalente: <strong class="text-body" x-text="fmtNum(resumenEjecutivo.personalEquivalente, 2)"></strong></span>
                                                <template x-if="resumenEjecutivo.plazasContratacionCompleta !== resumenEjecutivo.plazasEnteras">
                                                    <span class="d-block" x-text="'Contratación 100%: ' + resumenEjecutivo.plazasContratacionCompleta"></span>
                                                </template>
                                            </div>
                                        </template>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- 6. Cobertura estimada (solo concluyente con demanda validada) -->
                        <div class="col-12 col-sm-6 col-lg-4 col-xxl-2">
                            <div class="card border h-100 mb-0">
                                <div class="card-body p-3 d-flex flex-column justify-content-between">
                                    <div class="d-flex align-items-start justify-content-between gap-2 mb-2">
                                        <div>
                                            <span class="text-body-secondary fw-semibold small d-block lh-sm">Cobertura estimada</span>
                                            <span class="badge bg-info-subtle text-info mt-1">Cobertura por horas</span>
                                        </div>
                                        <span class="round-40 rounded-circle d-flex align-items-center justify-content-center flex-shrink-0"
                                              :class="resumenEjecutivo.coberturaPct === null ? 'bg-warning-subtle text-warning' : (resumenEjecutivo.coberturaPct >= 99.5 && resumenEjecutivo.estacionesConBrechaPuesto === 0 ? 'bg-success-subtle text-success' : (resumenEjecutivo.coberturaPct >= 92 ? 'bg-warning-subtle text-warning' : 'bg-danger-subtle text-danger'))">
                                            <i class="ti ti-shield-check fs-5" aria-hidden="true"></i>
                                        </span>
                                    </div>
                                    <div>
                                        <h4 class="fw-bold mb-1"
                                            x-text="resumenEjecutivo.coberturaPct === null ? 'Pendiente de validar' : (fmtNum(resumenEjecutivo.coberturaPct, 1) + '%')"></h4>
                                        <template x-if="resumenEjecutivo.coberturaPct !== null">
                                            <div class="progress mt-2" style="height: 6px;">
                                                <div class="progress-bar"
                                                     role="progressbar"
                                                     :class="resumenEjecutivo.coberturaPct >= 99.5 ? 'bg-success' : (resumenEjecutivo.coberturaPct >= 92 ? 'bg-warning' : 'bg-danger')"
                                                     :style="'width:' + resumenEjecutivo.coberturaPct + '%'"></div>
                                            </div>
                                        </template>
                                        <template x-if="resumenEjecutivo.coberturaPct === null && resumenEjecutivo.coberturaProvisionalPct !== null">
                                            <div class="small text-body-secondary lh-sm"
                                                 x-text="'Provisional: ' + fmtNum(resumenEjecutivo.coberturaProvisionalPct, 1) + '% (no comprobada)'"></div>
                                        </template>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Simulador + Gráfica de trayectoria -->
                    <div class="row g-3 mb-3">
                        <div class="col-12 col-xl-5">
                            <div class="card border h-100 mb-0">
                                <div class="card-header bg-primary text-white d-flex justify-content-between align-items-center">
                                    <h5 class="card-title text-white mb-0 fs-5">Simulador de reducción laboral</h5>
                                    <span class="badge bg-white text-primary"
                                          x-text="escenarioPersonalizadoActivo ? 'Personalizado' : (escenarioActivoObjeto?.etiqueta || '')"></span>
                                </div>
                                <div class="card-body d-flex flex-column gap-3">
                                    <div>
                                        <div class="d-flex justify-content-between align-items-center mb-1">
                                            <label for="sim-horas" class="form-label fw-semibold mb-0">Jornada semanal simulada</label>
                                            <span class="badge bg-primary-subtle text-primary fw-semibold" x-text="horasSemanales + ' horas/semana'"></span>
                                        </div>
                                        <input type="range" class="form-range" id="sim-horas" min="36" max="48" step="1"
                                               x-model.number="horasSemanales" @input="marcarPersonalizado()">
                                        <div class="d-flex justify-content-between small text-body-secondary">
                                            <span>36 horas</span><span>40 horas</span><span>44 horas</span><span>48 horas</span>
                                        </div>
                                        <div class="form-text" x-text="meta.limitacion_contractual"></div>
                                    </div>

                                    <div class="row g-3">
                                        <div class="col-12 col-sm-6">
                                            <label for="sim-descansos" class="form-label fw-semibold mb-1">Descansos semanales</label>
                                            <select id="sim-descansos" class="form-select form-select-sm" x-model.number="descansosSemana">
                                                <option value="1">1 día por semana</option>
                                                <option value="1.5">1.5 días por semana</option>
                                                <option value="2">2 días por semana</option>
                                            </select>
                                            <div class="form-text">
                                                Promedio por día laborado: <strong x-text="fmtNum(resumenEjecutivo.horasDiariasIndividuales, 1) + ' horas'"></strong>.
                                            </div>
                                        </div>

                                        <div class="col-12 col-sm-6">
                                            <div class="d-flex justify-content-between align-items-center mb-1">
                                                <label for="sim-ausentismo" class="form-label fw-semibold mb-0">Ausentismo estimado</label>
                                                <strong class="text-primary" x-text="ausentismoPct + '%'"></strong>
                                            </div>
                                            <input type="range" id="sim-ausentismo" class="form-range" min="0" max="15" step="1"
                                                   x-model.number="ausentismoPct">
                                            <div class="form-text">
                                                Capacidad estimada individual: <strong x-text="fmtNum(horasEfectivasColaborador(), 1) + ' horas/semana'"></strong>.
                                            </div>
                                        </div>
                                    </div>

                                    <div class="row g-3">
                                        <div class="col-12 col-sm-6">
                                            <div class="d-flex justify-content-between align-items-center mb-1">
                                                <label for="sim-comodines" class="form-label fw-semibold mb-0">Personal comodín de la red</label>
                                                <strong class="text-primary" x-text="comodinesTotales + ' ' + plural(comodinesTotales, 'comodín', 'comodines')"></strong>
                                            </div>
                                            <input type="range" id="sim-comodines" class="form-range" min="0" max="16" step="1"
                                                   x-model.number="comodinesTotales">
                                            <div class="form-text">
                                                <template x-if="!resumenEjecutivo.esVistaRed">
                                                    <span class="d-block text-body">
                                                        En <strong x-text="resumenEjecutivo.estacionSeleccionadaNombre"></strong>:
                                                        <strong x-text="resumenEjecutivo.comodinesAsignados + ' ' + plural(resumenEjecutivo.comodinesAsignados, 'asignado', 'asignados')"></strong>.
                                                    </span>
                                                </template>
                                                <span>
                                                    Toda la red: <strong x-text="comodinesAsignadosRed + ' ' + plural(comodinesAsignadosRed, 'asignado', 'asignados')"></strong> ·
                                                    <strong x-text="comodinesDisponiblesRed + ' ' + plural(comodinesDisponiblesRed, 'disponible', 'disponibles')"></strong> para redistribución.
                                                </span>
                                            </div>
                                        </div>

                                        <div class="col-12 col-sm-6">
                                            <label for="sim-estrategia" class="form-label fw-semibold mb-1">Estrategia ante déficit</label>
                                            <select id="sim-estrategia" class="form-select form-select-sm" x-model="estrategia"
                                                    @change="economico.pct_nuevas_plazas = estrategia === 'contratacion' ? 100 : (estrategia === 'redistribucion' ? 50 : 80)">
                                                <option value="hibrida">Híbrida (80% plazas / 20% horas adicionales)</option>
                                                <option value="contratacion">100% nuevas plazas enteras</option>
                                                <option value="redistribucion">Mixta (50% plazas / 50% horas adicionales)</option>
                                            </select>
                                            <div class="form-text">Sin duplicar costos de horas cubiertas por plazas enteras.</div>
                                        </div>
                                    </div>

                                    <template x-if="resumenEjecutivo.deficitLocalizado > 0.01 || resumenEjecutivo.estacionesConBrechaPuesto > 0 || resumenEjecutivo.estacionesConHuecoTurno > 0">
                                        <div class="alert alert-warning text-body small mb-0 py-2 px-3" role="status">
                                            <i class="ti ti-alert-triangle me-1" aria-hidden="true"></i>
                                            <template x-if="resumenEjecutivo.deficitLocalizado > 0.01">
                                                <span>Déficit horario localizado en <strong x-text="resumenEjecutivo.estacionesConDeficit + ' ' + plural(resumenEjecutivo.estacionesConDeficit, 'localidad', 'localidades')"></strong> (<strong x-text="'-' + fmtNum(resumenEjecutivo.deficitLocalizado, 1) + ' h/sem'"></strong>). </span>
                                            </template>
                                            <template x-if="resumenEjecutivo.estacionesConBrechaPuesto > 0">
                                                <span>Brecha efectiva por puesto en <strong x-text="resumenEjecutivo.estacionesConBrechaPuesto + ' ' + plural(resumenEjecutivo.estacionesConBrechaPuesto, 'localidad', 'localidades')"></strong>. </span>
                                            </template>
                                            La cobertura por suma total de horas no garantiza por sí sola la cobertura efectiva de cada puesto, día y turno.
                                        </div>
                                    </template>
                                </div>
                            </div>
                        </div>

                        <div class="col-12 col-xl-7">
                            <div class="card border h-100 mb-0">
                                <div class="card-body">
                                    <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
                                        <div>
                                            <h5 class="card-title mb-1">Trayectoria de cobertura 2026–2030</h5>
                                            <p class="card-subtitle text-body-secondary small mb-0">Localidades con demanda configurada: horas requeridas frente a horas cubiertas estimadas</p>
                                        </div>
                                        <div class="d-flex flex-wrap gap-1">
                                            <template x-if="resumenEjecutivo.localidadesConDemandaValidada > 0">
                                                <span class="badge bg-primary-subtle text-primary border border-primary-subtle"
                                                      x-text="resumenEjecutivo.localidadesConDemandaValidada + ' validada(s)'"></span>
                                            </template>
                                            <template x-if="resumenEjecutivo.localidadesConDemandaProvisional > 0">
                                                <span class="badge bg-warning-subtle text-warning border border-warning-subtle"
                                                      x-text="resumenEjecutivo.localidadesConDemandaProvisional + ' provisional(es)'"></span>
                                            </template>
                                            <template x-if="resumenEjecutivo.localidadesSinDemanda > 0">
                                                <span class="badge bg-secondary-subtle text-body-secondary border"
                                                      x-text="resumenEjecutivo.localidadesSinDemanda + ' por configurar'"></span>
                                            </template>
                                        </div>
                                    </div>
                                    <template x-if="seriesGraficas && seriesGraficas.trayectoria.soloProvisional">
                                        <div class="alert alert-warning text-body py-2 px-3 small mb-2" role="status">
                                            <i class="ti ti-alert-triangle me-1" aria-hidden="true"></i>
                                            <strong>Simulación provisional:</strong> la demanda mostrada está pendiente de validar; no constituye suficiencia operativa comprobada.
                                        </div>
                                    </template>
                                    <template x-if="seriesGraficas && seriesGraficas.trayectoria.tieneDatos">
                                        <div id="cobertura-chart-trayectoria"></div>
                                    </template>
                                    <template x-if="!seriesGraficas || !seriesGraficas.trayectoria.tieneDatos">
                                        <div class="bg-body-tertiary text-body border rounded p-3 mb-0" role="status">
                                            <div class="fw-semibold mb-1">
                                                <i class="ti ti-info-circle text-primary me-1" aria-hidden="true"></i>
                                                Demanda pendiente de validar
                                            </div>
                                            <p class="small text-body-secondary mb-2">
                                                La programación semanal parcial registrada no constituye demanda operativa validada. Configura un escenario rápido o carga la referencia real en <strong>Planeación de personal</strong> para simular la trayectoria 2026–2030.
                                            </p>
                                            <button type="button" class="btn btn-sm btn-primary" @click="setTab('planeacion')">
                                                Configurar demanda en Planeación de personal
                                            </button>
                                        </div>
                                    </template>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Proyección ejecutiva de capacidad laboral referencial 2026–2030 (disponible aun sin demanda operativa configurada) -->
                    <div class="card border mb-3" data-coverage-reference-capacity-card>
                        <div class="card-header bg-body-tertiary d-flex flex-wrap justify-content-between align-items-center gap-2 py-2 px-3">
                            <div>
                                <h5 class="card-title mb-0 fs-6 fw-semibold">
                                    <i class="ti ti-chart-bar text-primary me-1" aria-hidden="true"></i>
                                    Proyección ejecutiva de capacidad laboral referencial 2026–2030
                                </h5>
                                <p class="small text-body-secondary mb-0">
                                    <strong x-text="proyeccionCapacidadReferencial.alcanceNombre"></strong> ·
                                    Conservación de capacidad referencial con plantilla activa constante (<strong x-text="proyeccionCapacidadReferencial.personalActivo"></strong> colaboradores; ausentismo <strong x-text="ausentismoPct + '%'"></strong>) — distinta de la cobertura de demanda operativa.
                                </p>
                            </div>
                            <span class="badge bg-info-subtle text-info border border-info-subtle">Referencia de capacidad · No implica contratación obligatoria</span>
                        </div>
                        <div class="card-body p-3">
                            <div class="table-responsive">
                                <table class="table table-sm table-striped table-bordered align-middle mb-2 portal-table" style="font-size: .82rem;">
                                    <thead>
                                        <tr>
                                            <th>Escenario</th>
                                            <th class="text-center">Personal activo</th>
                                            <th class="text-end">Capacidad semanal ref.</th>
                                            <th class="text-end">Ajustada por ausentismo</th>
                                            <th class="text-end">Reducción vs. 2026</th>
                                            <th class="text-center">% Reducción</th>
                                            <th class="text-center">Personal equiv. (base)</th>
                                            <th class="text-center">Plazas completas est.</th>
                                            <th class="text-end">Proyección presupuestal</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <template x-for="cap in proyeccionCapacidadReferencial.filas" :key="'cap-ref-' + cap.id">
                                            <tr :class="{ 'table-primary': escenarioId === cap.id }">
                                                <td>
                                                    <strong x-text="cap.etiqueta"></strong>
                                                    <div class="small text-body-secondary" x-text="cap.horasSemanales + ' h/semana'"></div>
                                                </td>
                                                <td class="text-center fw-semibold" x-text="cap.personalActivo"></td>
                                                <td class="text-end" x-text="fmtNum(cap.capacidadSemanalReferencial, 1) + ' h'"></td>
                                                <td class="text-end fw-semibold" x-text="fmtNum(cap.capacidadAjustadaAusentismo, 1) + ' h'"></td>
                                                <td class="text-end fw-semibold"
                                                    :class="cap.reduccionHorasVsBase > 0.01 ? 'text-danger' : 'text-body-secondary'"
                                                    x-text="cap.reduccionHorasVsBase > 0.01 ? ('-' + fmtNum(cap.reduccionHorasVsBase, 1) + ' h') : 'Base (0 h)'"></td>
                                                <td class="text-center fw-semibold"
                                                    :class="cap.reduccionPctVsBase > 0 ? 'text-danger' : 'text-body-secondary'"
                                                    x-text="cap.reduccionPctVsBase > 0 ? ('-' + fmtNum(cap.reduccionPctVsBase, 1) + '%') : '0%'"></td>
                                                <td class="text-center fw-semibold"
                                                    x-text="cap.personalEquivalenteConservarBase > 0 ? fmtNum(cap.personalEquivalenteConservarBase, 2) : '—'"></td>
                                                <td class="text-center fw-bold"
                                                    x-text="cap.plazasCompletasAdicionales > 0 ? ('+' + cap.plazasCompletasAdicionales) : '—'"></td>
                                                <td class="text-end fw-semibold">
                                                    <template x-if="!cap.presupuestoValido">
                                                        <span class="text-body-secondary">No determinado</span>
                                                    </template>
                                                    <template x-if="cap.presupuestoValido && cap.plazasCompletasAdicionales === 0">
                                                        <span class="text-body-secondary">Base</span>
                                                    </template>
                                                    <template x-if="cap.presupuestoValido && cap.plazasCompletasAdicionales > 0">
                                                        <div>
                                                            <div x-text="fmtMXN(cap.costoMensualEstimado) + '/mes'"></div>
                                                            <div class="small text-body-secondary" x-text="fmtMXN(cap.costoAnualEstimado) + '/año'"></div>
                                                        </div>
                                                    </template>
                                                </td>
                                            </tr>
                                        </template>
                                    </tbody>
                                </table>
                            </div>
                            <p class="small text-body-secondary mb-0">
                                <i class="ti ti-info-circle text-primary me-1" aria-hidden="true"></i>
                                Esta tabla estima cuánta capacidad semanal se reduce al disminuir la jornada simulada con la plantilla institucional actual y cuántas plazas completas equivaldrían a conservar la capacidad base de 2026. No sustituye la validación de cobertura por turno y puesto en <strong>Planeación de personal</strong> ni representa contrataciones obligatorias.
                            </p>
                        </div>
                    </div>

                    <!-- Resumen transparente de fuentes institucionales e información faltante -->
                    <template x-if="Array.isArray(resumenFuentes.faltantes) && resumenFuentes.faltantes.length > 0">
                        <div class="card border mb-0">
                            <div class="card-body py-3">
                                <h6 class="fw-semibold mb-2">
                                    <i class="ti ti-clipboard-list text-primary me-1" aria-hidden="true"></i>
                                    Estado de fuentes institucionales y alcances de simulación
                                </h6>
                                <ul class="small text-body-secondary mb-0 ps-3">
                                    <template x-for="(msg, i) in resumenFuentes.faltantes" :key="'falt-' + i">
                                        <li x-text="msg"></li>
                                    </template>
                                </ul>
                            </div>
                        </div>
                    </template>
                </section>
            </template>

            <!-- =========================================================
                 PESTAÑA 2: COBERTURA POR ESTACIÓN
                 ========================================================= -->
            <template x-if="tabActiva === 'estaciones'">
                <section aria-label="Cobertura operativa por estación y departamento">
                    <div class="card border mb-4">
                        <div class="card-header bg-primary text-white d-flex flex-wrap justify-content-between align-items-center gap-2">
                            <h5 class="card-title text-white mb-0 fs-5">Cobertura por estación y departamento autorizado</h5>
                            <button type="button" class="btn btn-sm btn-light text-primary fw-semibold" @click="autoAsignarComodines()">
                                <i class="ti ti-wand me-1" aria-hidden="true"></i>Asignar personal comodín a mayor déficit
                            </button>
                        </div>
                        <div class="card-body">
                            <div class="row g-2 align-items-center mb-3">
                                <div class="col-12 col-md-5">
                                    <div class="input-group input-group-sm">
                                        <span class="input-group-text"><i class="ti ti-search" aria-hidden="true"></i></span>
                                        <input type="search" class="form-control" placeholder="Buscar localidad o estado…" x-model="busquedaEstacion">
                                    </div>
                                </div>
                                <div class="col-12 col-md-7 d-flex flex-wrap justify-content-md-end gap-1">
                                    <button type="button" class="btn btn-sm" :class="filtroEstadoEstacion === 'all' ? 'btn-primary' : 'btn-outline-secondary'" @click="filtroEstadoEstacion = 'all'">Todas</button>
                                    <button type="button" class="btn btn-sm" :class="filtroEstadoEstacion === 'deficit' ? 'btn-danger' : 'btn-outline-danger'" @click="filtroEstadoEstacion = 'deficit'">Críticas</button>
                                    <button type="button" class="btn btn-sm" :class="filtroEstadoEstacion === 'riesgo' ? 'btn-warning' : 'btn-outline-warning'" @click="filtroEstadoEstacion = 'riesgo'">Con brecha</button>
                                    <button type="button" class="btn btn-sm" :class="filtroEstadoEstacion === 'cubierta' ? 'btn-success' : 'btn-outline-success'" @click="filtroEstadoEstacion = 'cubierta'">Cubiertas</button>
                                    <button type="button" class="btn btn-sm" :class="filtroEstadoEstacion === 'pendiente_validar' ? 'btn-info' : 'btn-outline-info'" @click="filtroEstadoEstacion = 'pendiente_validar'">Pendiente validar</button>
                                    <button type="button" class="btn btn-sm" :class="filtroEstadoEstacion === 'por_configurar' ? 'btn-secondary' : 'btn-outline-secondary'" @click="filtroEstadoEstacion = 'por_configurar'">Por configurar</button>
                                </div>
                            </div>

                            <!-- Tabla escritorio -->
                            <div class="table-responsive d-none d-md-block">
                                <table class="table table-striped table-bordered table-hover align-middle mb-0 portal-table" style="font-size: .84rem;">
                                    <thead>
                                        <tr>
                                            <th scope="col" class="pointer" @click="ordenarPor('nombre')">Localidad</th>
                                            <th scope="col" class="text-center pointer" @click="ordenarPor('personal_fijo')">Personal activo real</th>
                                            <th scope="col">Programación real (semana)</th>
                                            <th scope="col" class="text-end pointer" @click="ordenarPor('horasRequeridas')">Demanda operativa</th>
                                            <th scope="col" class="text-end pointer" @click="ordenarPor('capacidadTotal')">Capacidad potencial</th>
                                            <th scope="col" class="text-end pointer" @click="ordenarPor('deficitHoras')">Cobertura por horas</th>
                                            <th scope="col" class="text-center">Cobertura por puesto y turno</th>
                                            <th scope="col" class="text-center">Acción</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <template x-if="evaluacionEstacionesFiltradas.length === 0">
                                            <tr>
                                                <td colspan="8" class="text-center text-body-secondary py-4">No hay localidades que coincidan con el filtro aplicado.</td>
                                            </tr>
                                        </template>
                                        <template x-for="st in evaluacionEstacionesFiltradas" :key="st.id">
                                            <tr>
                                                <td>
                                                    <div class="fw-semibold" x-text="st.nombre"></div>
                                                    <small class="text-body-secondary" x-text="st.tipo === 'departamento' ? 'Departamento autorizado' : 'Estación de servicio'"></small>
                                                </td>
                                                <td class="text-center">
                                                    <span class="fw-semibold" x-text="st.personal_fijo + ' ' + plural(st.personal_fijo, 'fijo', 'fijos')"></span>
                                                    <template x-if="st.comodines_asignados > 0">
                                                        <span class="badge bg-info-subtle text-info border border-info-subtle ms-1"
                                                              x-text="'+' + st.comodines_asignados + ' ' + plural(st.comodines_asignados, 'comodín', 'comodines')"></span>
                                                    </template>
                                                </td>
                                                <td>
                                                    <template x-if="st.programacion_semanal && st.programacion_semanal.trabajadores_programados > 0">
                                                        <div>
                                                            <strong x-text="fmtNum(st.programacion_semanal.horas_programadas_semana, 1) + ' h'"></strong>
                                                            <small class="text-body-secondary d-block"
                                                                   x-text="st.programacion_semanal.trabajadores_programados + ' de ' + st.personal_fijo + ' programados · ' + st.programacion_semanal.descansos_programados_semana + ' descansos'"></small>
                                                        </div>
                                                    </template>
                                                    <template x-if="!st.programacion_semanal || st.programacion_semanal.trabajadores_programados === 0">
                                                        <span class="text-body-secondary small" x-text="st.programacion_semanal ? st.programacion_semanal.mensaje : 'Sin programación'"></span>
                                                    </template>
                                                </td>
                                                <td class="text-end">
                                                    <template x-if="st.demandaConfigurada">
                                                        <div>
                                                            <strong x-text="fmtNum(st.horasRequeridas, 1) + ' h'"></strong>
                                                            <small class="d-block"
                                                                   :class="st.demandaValidada ? 'text-primary' : 'text-warning'"
                                                                   x-text="st.demandaValidada ? 'Validada (simulación)' : 'Simulada · pendiente de validar'"></small>
                                                            <template x-if="st.tieneHueco">
                                                                <span class="badge bg-warning-subtle text-warning border border-warning-subtle"
                                                                      x-text="'Hueco reloj ' + fmtNum(st.huecoHorasDia, 1) + ' h/día'"></span>
                                                            </template>
                                                            <template x-if="st.tieneSimultaneidadNormal">
                                                                <span class="badge bg-light text-body-secondary border"
                                                                      x-text="'Simultaneidad normal (' + st.picoPuestosDistintosSimultaneos + ' puestos)'"></span>
                                                            </template>
                                                        </div>
                                                    </template>
                                                    <template x-if="!st.demandaConfigurada">
                                                        <span class="badge border"
                                                              :class="st.estadoProgramacion === 'parcial' ? 'bg-warning-subtle text-warning border-warning-subtle' : 'bg-secondary-subtle text-body-secondary'"
                                                              x-text="st.estadoProgramacion === 'parcial' ? 'Demanda pendiente de validar' : 'Demanda por configurar'"></span>
                                                    </template>
                                                </td>
                                                <td class="text-end fw-semibold" x-text="fmtNum(st.capacidadPotencialEstimada, 1) + ' h'"></td>
                                                <td class="text-end">
                                                    <template x-if="st.demandaConfigurada && st.demandaValidada">
                                                        <div>
                                                            <span class="fw-bold"
                                                                  :class="st.deficitHoras > 0.01 ? 'text-danger' : 'text-success'"
                                                                  x-text="st.deficitHoras > 0.01 ? ('-' + fmtNum(st.deficitHoras, 1) + ' h') : fmtSignedHours(st.excedenteValidadoHoras, 1)"></span>
                                                            <div class="small text-body-secondary" x-text="fmtNum(st.coberturaPct, 1) + '% cubiertas'"></div>
                                                        </div>
                                                    </template>
                                                    <template x-if="st.demandaConfigurada && !st.demandaValidada">
                                                        <div>
                                                            <span class="badge bg-warning-subtle text-warning border border-warning-subtle">Pendiente de validar</span>
                                                            <template x-if="st.deficitHoras > 0.01">
                                                                <div class="small text-danger fw-semibold" x-text="'Déficit prov.: -' + fmtNum(st.deficitHoras, 1) + ' h'"></div>
                                                            </template>
                                                        </div>
                                                    </template>
                                                    <template x-if="!st.demandaConfigurada">
                                                        <span class="text-body-secondary small">—</span>
                                                    </template>
                                                </td>
                                                <td class="text-center">
                                                    <template x-if="st.demandaConfigurada">
                                                        <span class="badge rounded-pill border text-body-emphasis"
                                                              :class="st.coberturaEfectiva.estado === 'comprobada' ? 'bg-success-subtle border-success-subtle' : (st.coberturaEfectiva.estado === 'con_brecha' ? 'bg-danger-subtle border-danger-subtle' : 'bg-warning-subtle border-warning-subtle')"
                                                              x-text="st.coberturaEfectiva.estado === 'comprobada' ? 'Comprobada' : (st.coberturaEfectiva.puestosConDeficit > 0 ? (st.coberturaEfectiva.puestosConDeficit + ' puesto(s) con déficit') : 'Pendiente de verificar')"></span>
                                                    </template>
                                                    <template x-if="!st.demandaConfigurada">
                                                        <span class="text-body-secondary small">Pendiente de verificar</span>
                                                    </template>
                                                </td>
                                                <td class="text-center">
                                                    <button type="button" class="btn btn-sm btn-outline-primary" @click="enfocarEstacion(st.id)"
                                                            x-text="st.demandaConfigurada ? 'Simular' : 'Configurar'"></button>
                                                </td>
                                            </tr>
                                        </template>
                                    </tbody>
                                </table>
                            </div>

                            <!-- Tarjetas móviles (< md) -->
                            <div class="d-md-none d-flex flex-column gap-2">
                                <template x-for="st in evaluacionEstacionesFiltradas" :key="'mob-' + st.id">
                                    <div class="card border mb-0">
                                        <div class="card-body p-3">
                                            <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                                                <div>
                                                    <div class="fw-semibold" x-text="st.nombre"></div>
                                                    <small class="text-body-secondary" x-text="st.tipo === 'departamento' ? 'Departamento' : 'Estación'"></small>
                                                </div>
                                                <span class="badge rounded-pill border text-body-emphasis"
                                                      :class="st.estado === 'cubierta' ? 'bg-success-subtle border-success-subtle' : (st.estado === 'por_configurar' ? 'bg-secondary-subtle' : (st.estado === 'pendiente_validar' ? 'bg-info-subtle border-info-subtle' : (st.estado === 'riesgo' ? 'bg-warning-subtle border-warning-subtle' : 'bg-danger-subtle border-danger-subtle')))"
                                                      x-text="st.demandaValidada ? (fmtNum(st.coberturaPct, 1) + '%') : st.estadoLabel"></span>
                                            </div>
                                            <div class="row g-2 small mb-2">
                                                <div class="col-6">Activos reales: <strong x-text="st.personal_fijo"></strong></div>
                                                <div class="col-6">Programados: <strong x-text="st.personalProgramado"></strong></div>
                                                <div class="col-6">Prog. real: <strong x-text="fmtNum(st.horasProgramadasReales, 1) + ' h'"></strong></div>
                                                <div class="col-6">Capacidad pot.: <strong x-text="fmtNum(st.capacidadPotencialEstimada, 0) + ' h'"></strong></div>
                                            </div>
                                            <div class="d-flex justify-content-end pt-2 border-top">
                                                <button type="button" class="btn btn-sm btn-primary" @click="enfocarEstacion(st.id)"
                                                        x-text="st.demandaConfigurada ? 'Simular' : 'Configurar demanda'"></button>
                                            </div>
                                        </div>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </div>

                    <div class="card border mb-0">
                        <div class="card-body">
                            <h5 class="card-title mb-1">Cobertura por horas: demanda simulada, cubiertas estimadas y déficit</h5>
                            <p class="card-subtitle text-body-secondary small mb-3">Muestra únicamente localidades con demanda configurada en simulación</p>
                            <template x-if="seriesGraficas && seriesGraficas.estaciones.tieneDatos">
                                <div id="cobertura-chart-estaciones"></div>
                            </template>
                            <template x-if="!seriesGraficas || !seriesGraficas.estaciones.tieneDatos">
                                <div class="bg-body-tertiary text-body border rounded p-3 small mb-0" role="status">
                                    <i class="ti ti-info-circle text-primary me-1" aria-hidden="true"></i>
                                    Sin localidades con demanda configurada. Configura un escenario rápido o carga la referencia real en <strong>Planeación de personal</strong> para visualizar esta gráfica.
                                </div>
                            </template>
                        </div>
                    </div>
                </section>
            </template>

            <!-- =========================================================
                 PESTAÑA 3: PLANEACIÓN DE PERSONAL (DATOS REALES + DEMANDA CONFIGURABLE)
                 ========================================================= -->
            <template x-if="tabActiva === 'planeacion'">
                <section aria-label="Planeación de personal, programación real y configuración de demanda">
                    <div class="row g-3">
                        <div class="col-12 col-xl-7 d-flex flex-column gap-3">
                            <!-- Bloque 1: Programación semanal real (solo lectura) -->
                            <div class="card border mb-0">
                                <div class="card-header bg-primary text-white d-flex flex-wrap justify-content-between align-items-center gap-2">
                                    <h5 class="card-title text-white mb-0 fs-5">Programación semanal real y horarios</h5>
                                    <select class="form-select form-select-sm w-auto bg-white text-dark"
                                            aria-label="Seleccionar localidad para planeación"
                                            :value="String(estacionPlaneacionId)"
                                            @change="estacionPlaneacionId = Number($event.target.value)">
                                        <template x-for="st in localidadesSim" :key="'plan-' + st.id">
                                            <option :value="String(st.id)"
                                                    :selected="Number(st.id) === Number(estacionPlaneacionId)"
                                                    x-text="st.nombre + (st.tipo === 'departamento' ? ' (Depto.)' : '')"></option>
                                        </template>
                                    </select>
                                </div>
                                <div class="card-body">
                                    <template x-if="estacionPlaneacionActual">
                                        <div>
                                            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                                                <div class="small">
                                                    <span class="badge bg-success-subtle text-success border border-success-subtle me-1">Dato institucional real</span>
                                                    <strong x-text="estacionPlaneacionActual.nombre"></strong> ·
                                                    <span x-text="estacionPlaneacionActual.programacion_semanal.mensaje"></span>
                                                </div>
                                                <span class="small text-body-secondary"
                                                      x-text="estacionPlaneacionActual.plantillas_count + ' plantillas de horario activas'"></span>
                                            </div>

                                            <div class="row g-2 small text-center mb-3">
                                                <div class="col-6 col-md-3">
                                                    <div class="border rounded p-2">
                                                        <div class="text-body-secondary">Programados</div>
                                                        <strong x-text="estacionPlaneacionActual.programacion_semanal.trabajadores_programados + ' / ' + estacionPlaneacionActual.personal_fijo"></strong>
                                                    </div>
                                                </div>
                                                <div class="col-6 col-md-3">
                                                    <div class="border rounded p-2">
                                                        <div class="text-body-secondary">Horas programadas</div>
                                                        <strong x-text="fmtNum(estacionPlaneacionActual.programacion_semanal.horas_programadas_semana, 1) + ' h'"></strong>
                                                    </div>
                                                </div>
                                                <div class="col-6 col-md-3">
                                                    <div class="border rounded p-2">
                                                        <div class="text-body-secondary">Descansos prog.</div>
                                                        <strong x-text="estacionPlaneacionActual.programacion_semanal.descansos_programados_semana"></strong>
                                                    </div>
                                                </div>
                                                <div class="col-6 col-md-3">
                                                    <div class="border rounded p-2">
                                                        <div class="text-body-secondary">Nocturnos / Medianoche</div>
                                                        <strong x-text="estacionPlaneacionActual.programacion_semanal.turnos_nocturnos_programados + ' / ' + estacionPlaneacionActual.programacion_semanal.turnos_medianoche_programados"></strong>
                                                    </div>
                                                </div>
                                            </div>

                                            <template x-if="estacionPlaneacionActual.programacion_semanal.turnos_programados.length > 0">
                                                <div class="table-responsive">
                                                    <table class="table table-sm table-bordered align-middle mb-0 portal-table" style="font-size: .82rem;">
                                                        <thead>
                                                            <tr>
                                                                <th>Turno real</th>
                                                                <th>Horario</th>
                                                                <th class="text-center">Duración</th>
                                                                <th>Clasificación</th>
                                                                <th class="text-center">Turnos/sem</th>
                                                                <th>Puestos asignados</th>
                                                            </tr>
                                                        </thead>
                                                        <tbody>
                                                            <template x-for="tr in estacionPlaneacionActual.programacion_semanal.turnos_programados" :key="'real-' + tr.template_id">
                                                                <tr>
                                                                    <td class="fw-semibold" x-text="tr.nombre"></td>
                                                                    <td class="text-nowrap">
                                                                        <span x-text="tr.hora_inicio + '–' + tr.hora_fin"></span>
                                                                        <template x-if="tr.cruza_medianoche">
                                                                            <span class="badge bg-primary-subtle text-primary ms-1">Cruza medianoche</span>
                                                                        </template>
                                                                    </td>
                                                                    <td class="text-center" x-text="fmtNum(tr.duracion_horas, 1) + ' h'"></td>
                                                                    <td>
                                                                        <span class="badge rounded-pill" :class="clasificacionTurno(tr.clasificacion).badgeClass"
                                                                              x-text="clasificacionTurno(tr.clasificacion).etiqueta"></span>
                                                                    </td>
                                                                    <td class="text-center fw-semibold" x-text="tr.turnos_semana"></td>
                                                                    <td class="small">
                                                                        <template x-for="(p, pi) in tr.puestos" :key="'rp-' + p.puesto_id">
                                                                            <span><span x-show="pi > 0">, </span><span x-text="p.nombre + ' (' + p.turnos_semana + ' turnos · pico ' + p.pico_diario + '/día)'"></span></span>
                                                                        </template>
                                                                    </td>
                                                                </tr>
                                                            </template>
                                                        </tbody>
                                                    </table>
                                                </div>
                                            </template>
                                        </div>
                                    </template>
                                </div>
                            </div>

                            <!-- Bloque 2: Configuración de Demanda Operativa (solo simulación) -->
                            <div class="card border mb-0">
                                <div class="card-body">
                                    <template x-if="estacionPlaneacionActual">
                                        <div>
                                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                                                <div>
                                                    <div class="d-flex flex-wrap align-items-center gap-2">
                                                        <h5 class="card-title mb-0">Demanda operativa y simulación de turnos</h5>
                                                        <span class="badge border"
                                                              :class="estacionPlaneacionActual.demanda.validada ? 'bg-primary-subtle text-primary border-primary-subtle' : 'bg-warning-subtle text-warning border-warning-subtle'"
                                                              x-text="estacionPlaneacionActual.demanda.validada ? 'Demanda validada (simulación)' : 'Demanda pendiente de validar'"></span>
                                                    </div>
                                                    <p class="card-subtitle text-body-secondary small mb-0" x-text="estacionPlaneacionActual.demanda.etiqueta_fuente"></p>
                                                </div>
                                                <div class="d-flex flex-wrap gap-1">
                                                    <template x-if="estacionPlaneacionActual.demanda_referencia">
                                                        <button type="button" class="btn btn-sm btn-outline-primary"
                                                                @click="cargarReferenciaProgramacionReal(estacionPlaneacionActual)">
                                                            Usar referencia real (<span x-text="fmtNum(estacionPlaneacionActual.demanda_referencia.horas_observadas_semana, 1) + ' h'"></span>)
                                                        </button>
                                                    </template>
                                                    <template x-if="estacionPlaneacionActual.demanda.configurada">
                                                        <button type="button" class="btn btn-sm"
                                                                :class="estacionPlaneacionActual.demanda.validada ? 'btn-success' : 'btn-outline-success'"
                                                                @click="alternarValidacionDemanda(estacionPlaneacionActual)"
                                                                x-text="estacionPlaneacionActual.demanda.validada ? 'Validada (sim.)' : 'Marcar como validada'"></button>
                                                    </template>
                                                    <button type="button" class="btn btn-sm btn-outline-secondary"
                                                            @click="restaurarLocalidad(estacionPlaneacionActual.id)">
                                                        <i class="ti ti-arrow-back-up me-1" aria-hidden="true"></i>Restaurar
                                                    </button>
                                                </div>
                                            </div>

                                            <!-- Control compacto de personal fijo simulado + escenarios rápidos siempre accesibles -->
                                            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2 small">
                                                <div class="d-flex flex-wrap align-items-center gap-2">
                                                    <span class="fw-semibold">Personal fijo en simulación:</span>
                                                    <div class="btn-group btn-group-sm">
                                                        <button type="button" class="btn btn-outline-primary"
                                                                @click="estacionPlaneacionActual.personal_fijo = Math.max(0, estacionPlaneacionActual.personal_fijo - 1); programarRenderGraficas(false)">−</button>
                                                        <span class="btn btn-light border fw-bold px-3 text-body" x-text="estacionPlaneacionActual.personal_fijo"></span>
                                                        <button type="button" class="btn btn-outline-primary"
                                                                @click="estacionPlaneacionActual.personal_fijo += 1; programarRenderGraficas(false)">+</button>
                                                    </div>
                                                    <span class="text-body-secondary"
                                                          x-text="'Capacidad potencial: ' + fmtNum(evaluacionPlaneacionActual?.capacidadPotencialEstimada, 1) + ' h/sem'"></span>
                                                </div>
                                            </div>

                                            <!-- Escenarios rápidos de franjas operativas editables (sin inventar puestos ni personal) -->
                                            <div class="d-flex flex-wrap align-items-center gap-1 mb-3 small">
                                                <span class="text-body-secondary fw-semibold me-1">Escenario rápido:</span>
                                                <button type="button" class="btn btn-sm btn-outline-primary"
                                                        @click="iniciarDemandaPersonalizada(estacionPlaneacionActual, 24, 7, '06:00', '06:00')">
                                                    Operación 24 h (7 días)
                                                </button>
                                                <button type="button" class="btn btn-sm btn-outline-primary"
                                                        @click="iniciarDemandaPersonalizada(estacionPlaneacionActual, 16, 7, '06:00', '22:00')">
                                                    Operación 16 h (7 días)
                                                </button>
                                                <button type="button" class="btn btn-sm btn-outline-primary"
                                                        @click="iniciarDemandaPersonalizada(estacionPlaneacionActual, 12, 6, '07:00', '19:00')">
                                                    Operación 12 h (6 días)
                                                </button>
                                            </div>

                                            <!-- Errores explícitos al intentar validar escenario incompleto -->
                                            <template x-if="erroresValidacionActuales(estacionPlaneacionActual).length > 0">
                                                <div class="alert alert-warning text-body py-2 px-3 small mb-3" role="alert">
                                                    <div class="fw-semibold mb-1">
                                                        <i class="ti ti-alert-triangle text-warning me-1" aria-hidden="true"></i>
                                                        Faltan requisitos para validar este escenario simulado:
                                                    </div>
                                                    <ul class="mb-0 ps-3">
                                                        <template x-for="(errMsg, ei) in erroresValidacionActuales(estacionPlaneacionActual)" :key="'err-' + ei">
                                                            <li x-text="errMsg"></li>
                                                        </template>
                                                    </ul>
                                                </div>
                                            </template>

                                            <!-- Estado: Demanda por configurar / pendiente de validar -->
                                            <template x-if="!estacionPlaneacionActual.demanda.configurada">
                                                <div class="bg-body-tertiary text-body border rounded p-3 mb-0" role="status">
                                                    <div class="fw-semibold mb-1"
                                                         x-text="(estacionPlaneacionActual.programacion_semanal && estacionPlaneacionActual.programacion_semanal.estado === 'parcial' ? 'Demanda pendiente de validar en ' : 'Demanda por configurar en ') + estacionPlaneacionActual.nombre"></div>
                                                    <p class="small text-body-secondary mb-0">
                                                        La plantilla activa y la programación semanal parcial no determinan automáticamente la demanda operativa completa. Selecciona un escenario rápido arriba (24 h, 16 h o 12 h) para proponer franjas editables, o carga fielmente la referencia real observada. Las franjas son necesidades de cobertura operativa (no jornadas individuales) y los puestos se configuran explícitamente.
                                                    </p>
                                                </div>
                                            </template>

                                            <!-- Estado: Demanda configurada -->
                                            <template x-if="estacionPlaneacionActual.demanda.configurada">
                                                <div>
                                                    <div class="row g-2 mb-2">
                                                        <div class="col-6 col-md-4">
                                                            <label class="form-label small fw-semibold mb-1">Ventana operación (h/día)</label>
                                                            <input type="number" class="form-control form-control-sm" min="0" max="24" step="0.5"
                                                                   x-model.number="estacionPlaneacionActual.demanda.ventana_operacion_horas"
                                                                   @input="marcarTurnoEditado(estacionPlaneacionActual, null)">
                                                        </div>
                                                        <div class="col-6 col-md-4">
                                                            <label class="form-label small fw-semibold mb-1">Días de operación</label>
                                                            <select class="form-select form-select-sm"
                                                                    :value="String(estacionPlaneacionActual.demanda.dias_operacion)"
                                                                    @change="estacionPlaneacionActual.demanda.dias_operacion = Number($event.target.value); marcarTurnoEditado(estacionPlaneacionActual, null)">
                                                                <option value="1" :selected="Number(estacionPlaneacionActual.demanda.dias_operacion) === 1">1 día</option>
                                                                <option value="2" :selected="Number(estacionPlaneacionActual.demanda.dias_operacion) === 2">2 días</option>
                                                                <option value="3" :selected="Number(estacionPlaneacionActual.demanda.dias_operacion) === 3">3 días</option>
                                                                <option value="4" :selected="Number(estacionPlaneacionActual.demanda.dias_operacion) === 4">4 días</option>
                                                                <option value="5" :selected="Number(estacionPlaneacionActual.demanda.dias_operacion) === 5">5 días</option>
                                                                <option value="6" :selected="Number(estacionPlaneacionActual.demanda.dias_operacion) === 6">6 días</option>
                                                                <option value="7" :selected="Number(estacionPlaneacionActual.demanda.dias_operacion) === 7">7 días</option>
                                                            </select>
                                                        </div>
                                                        <div class="col-12 col-md-4">
                                                            <label class="form-label small fw-semibold mb-1">Necesidades especiales (h/sem)</label>
                                                            <input type="number" class="form-control form-control-sm" min="0" max="200" step="1"
                                                                   x-model.number="estacionPlaneacionActual.demanda.horas_especiales_semana"
                                                                   @input="marcarTurnoEditado(estacionPlaneacionActual, null)">
                                                        </div>
                                                    </div>

                                                    <!-- Apertura y cierre configurable para escenarios menores a 24 h -->
                                                    <template x-if="estacionPlaneacionActual.demanda.ventana_operacion_horas > 0 && estacionPlaneacionActual.demanda.ventana_operacion_horas < 24">
                                                        <div class="row g-2 align-items-end mb-2 bg-body-tertiary border rounded p-2">
                                                            <div class="col-5 col-sm-4">
                                                                <label class="form-label small fw-semibold mb-1">Hora de apertura</label>
                                                                <input type="time" class="form-control form-control-sm"
                                                                       x-model="estacionPlaneacionActual.demanda.hora_apertura">
                                                            </div>
                                                            <div class="col-5 col-sm-4">
                                                                <label class="form-label small fw-semibold mb-1">Hora de cierre</label>
                                                                <input type="time" class="form-control form-control-sm"
                                                                       x-model="estacionPlaneacionActual.demanda.hora_cierre">
                                                            </div>
                                                            <div class="col-12 col-sm-4">
                                                                <button type="button" class="btn btn-sm btn-outline-primary w-100"
                                                                        @click="aplicarHorarioAperturaCierre(estacionPlaneacionActual)">
                                                                    Actualizar franjas
                                                                </button>
                                                            </div>
                                                        </div>
                                                    </template>

                                                    <!-- Advertencias y notas operativas condicionales -->
                                                    <template x-if="evaluacionPlaneacionActual && evaluacionPlaneacionActual.tieneRiesgoDuracionTurno">
                                                        <div class="alert alert-warning text-body py-2 px-3 small mb-2" role="status">
                                                            <i class="ti ti-alert-triangle text-warning me-1" aria-hidden="true"></i>
                                                            <strong>Riesgo operativo en duración de franja:</strong>
                                                            <template x-for="(r, idx) in evaluacionPlaneacionActual.riesgosDuracionTurnos" :key="r.clave + idx">
                                                                <span><span x-show="idx > 0">; </span><strong x-text="r.nombre + ' (' + r.tipo + ' · ' + fmtNum(r.horasFranja, 1) + ' h)'"></strong> supera la referencia diaria individual (<span x-text="fmtNum(r.referenciaIndividual, 1) + ' h'"></span>)</span>
                                                            </template>.
                                                            La duración de cobertura operativa no equivale a una jornada ordinaria individual válida.
                                                        </div>
                                                    </template>

                                                    <template x-if="evaluacionPlaneacionActual && evaluacionPlaneacionActual.tieneHueco">
                                                        <div class="alert alert-warning text-body py-2 px-3 small mb-2" role="status">
                                                            <i class="ti ti-alert-triangle text-warning me-1" aria-hidden="true"></i>
                                                            <strong>Franja sin cobertura requerida:</strong>
                                                            <template x-if="evaluacionPlaneacionActual.huecoHorasDia > 0.01">
                                                                <span>las franjas cubren <strong x-text="fmtNum(evaluacionPlaneacionActual.horasCubiertasRelojDia, 1) + ' h/día'"></strong> de reloj frente a <strong x-text="fmtNum(evaluacionPlaneacionActual.ventanaOperacionHoras, 1) + ' h/día'"></strong> configuradas (hueco de <strong x-text="fmtNum(evaluacionPlaneacionActual.huecoHorasDia, 1) + ' h/día'"></strong>). </span>
                                                            </template>
                                                            <template x-if="evaluacionPlaneacionActual.detalleHuecosPorDia && evaluacionPlaneacionActual.detalleHuecosPorDia.length > 0">
                                                                <span>Días con hueco operativo: <strong x-text="evaluacionPlaneacionActual.detalleHuecosPorDia.map((d) => d.dia + ' (-' + fmtNum(d.huecoHoras, 1) + ' h)').join(', ')"></strong>.</span>
                                                            </template>
                                                        </div>
                                                    </template>

                                                    <template x-if="evaluacionPlaneacionActual && evaluacionPlaneacionActual.tieneSimultaneidadNormal">
                                                        <div class="bg-body-tertiary text-body border rounded py-2 px-3 small mb-2" role="status">
                                                            <i class="ti ti-users me-1 text-primary" aria-hidden="true"></i>
                                                            <strong>Simultaneidad operativa normal entre puestos:</strong> existen franjas concurrentes (<strong x-text="fmtNum(evaluacionPlaneacionActual.horasSimultaneasDia, 1) + ' h/día'"></strong> con hasta <strong x-text="evaluacionPlaneacionActual.picoPuestosDistintosSimultaneos"></strong> puestos distintos operando al mismo tiempo; cobertura única de reloj: <strong x-text="fmtNum(evaluacionPlaneacionActual.horasCubiertasRelojDia, 1) + ' h/día'"></strong>). No representa un traslape erróneo.
                                                        </div>
                                                    </template>

                                                    <template x-if="evaluacionPlaneacionActual && evaluacionPlaneacionActual.conflictosMismoColaborador > 0">
                                                        <div class="alert alert-danger text-body py-2 px-3 small mb-2" role="status">
                                                            <i class="ti ti-alert-octagon text-danger me-1" aria-hidden="true"></i>
                                                            <strong>Asignaciones incompatibles de un mismo colaborador:</strong> se detectaron <strong x-text="evaluacionPlaneacionActual.conflictosMismoColaborador"></strong> día(s)-colaborador con conflicto en la programación semanal real.
                                                        </div>
                                                    </template>

                                                    <!-- Agregar franja desde plantillas reales M04 o nueva franja editable -->
                                                    <div class="input-group input-group-sm mb-2">
                                                        <select class="form-select" x-model="plantillaSeleccionadaId" aria-label="Seleccionar plantilla real M04">
                                                            <option value="">Agregar franja nueva o elegir horario real registrado…</option>
                                                            <template x-for="tpl in estacionPlaneacionActual.plantillas_activas" :key="'opt-' + tpl.id">
                                                                <option :value="String(tpl.id)"
                                                                        x-text="tpl.nombre + ' (' + tpl.hora_inicio + '–' + tpl.hora_fin + ' · ' + fmtNum(tpl.duracion_horas, 1) + ' h · ' + clasificacionTurno(tpl.clasificacion).etiqueta + ')'"></option>
                                                            </template>
                                                        </select>
                                                        <button type="button" class="btn btn-primary" @click="agregarTurnoDesdePlantilla(estacionPlaneacionActual)">
                                                            <i class="ti ti-plus me-1" aria-hidden="true"></i>Agregar
                                                        </button>
                                                        <button type="button" class="btn btn-outline-danger" @click="limpiarDemandaLocalidad(estacionPlaneacionActual)">
                                                            Limpiar
                                                        </button>
                                                    </div>

                                                    <!-- Franjas configuradas con horario editable y puestos institucionales (compacto y alineado) -->
                                                    <div class="d-flex flex-column gap-2 mb-3" data-coverage-franjas-list>
                                                        <template x-for="(turno, tIdx) in estacionPlaneacionActual.demanda.turnos" :key="turno.clave + '-' + tIdx">
                                                            <div class="border rounded px-2 py-2 bg-body">
                                                                <div class="row g-2 align-items-center pb-2 mb-2 border-bottom">
                                                                    <div class="col-12 col-md">
                                                                        <div class="d-flex flex-wrap align-items-center gap-1 small">
                                                                            <strong class="me-1" x-text="turno.nombre"></strong>
                                                                            <span class="badge rounded-pill" :class="clasificacionTurno(turno.tipo).badgeClass"
                                                                                  x-text="clasificacionTurno(turno.tipo).etiqueta"></span>
                                                                            <template x-if="turno.cruza_medianoche">
                                                                                <span class="badge bg-primary-subtle text-primary border border-primary-subtle">Cruza medianoche</span>
                                                                            </template>
                                                                            <template x-if="turno.modo_calculo === 'observado_diario'">
                                                                                <span class="badge bg-success-subtle text-success border border-success-subtle"
                                                                                      x-text="'Exacto real: ' + fmtNum(turno.horas_observadas_semana, 1) + ' h'"></span>
                                                                            </template>
                                                                        </div>
                                                                    </div>
                                                                    <div class="col-12 col-md-auto">
                                                                        <div class="d-flex flex-wrap align-items-center gap-1">
                                                                            <div class="input-group input-group-sm w-auto">
                                                                                <input type="time" class="form-control" style="width: 96px;"
                                                                                       aria-label="Hora de inicio de la franja"
                                                                                       x-model="turno.hora_inicio"
                                                                                       @change="actualizarHorarioFranja(estacionPlaneacionActual, turno)">
                                                                                <span class="input-group-text px-1">–</span>
                                                                                <input type="time" class="form-control" style="width: 96px;"
                                                                                       aria-label="Hora de fin de la franja"
                                                                                       x-model="turno.hora_fin"
                                                                                       @change="actualizarHorarioFranja(estacionPlaneacionActual, turno)">
                                                                            </div>
                                                                            <div class="input-group input-group-sm w-auto">
                                                                                <input type="number" class="form-control" style="width: 58px;" min="1" max="16" step="0.5"
                                                                                       aria-label="Duración en horas" x-model.number="turno.horas"
                                                                                       @input="marcarTurnoEditado(estacionPlaneacionActual, turno)">
                                                                                <span class="input-group-text px-1">h</span>
                                                                            </div>
                                                                            <select class="form-select form-select-sm w-auto" aria-label="Días por semana"
                                                                                    :value="String(turno.dias)"
                                                                                    @change="turno.dias = Number($event.target.value); marcarTurnoEditado(estacionPlaneacionActual, turno)">
                                                                                <option value="1" :selected="Number(turno.dias) === 1">1 día</option>
                                                                                <option value="2" :selected="Number(turno.dias) === 2">2 días</option>
                                                                                <option value="3" :selected="Number(turno.dias) === 3">3 días</option>
                                                                                <option value="4" :selected="Number(turno.dias) === 4">4 días</option>
                                                                                <option value="5" :selected="Number(turno.dias) === 5">5 días</option>
                                                                                <option value="6" :selected="Number(turno.dias) === 6">6 días</option>
                                                                                <option value="7" :selected="Number(turno.dias) === 7">7 días</option>
                                                                            </select>
                                                                            <button type="button" class="btn btn-sm btn-outline-danger" aria-label="Eliminar franja"
                                                                                    @click="eliminarTurnoSimulado(estacionPlaneacionActual, tIdx)">
                                                                                <i class="ti ti-trash" aria-hidden="true"></i>
                                                                            </button>
                                                                        </div>
                                                                    </div>
                                                                </div>

                                                                <!-- Puestos requeridos simultáneamente en esta franja -->
                                                                <div class="d-flex flex-column gap-1">
                                                                    <template x-for="(pr, pIdx) in turno.puestos_requeridos" :key="turno.clave + '-pr-' + pIdx + '-' + pr.puesto_id">
                                                                        <div class="row g-2 align-items-center small">
                                                                            <div class="col-12 col-sm">
                                                                                <select class="form-select form-select-sm"
                                                                                        aria-label="Puesto requerido en la franja"
                                                                                        :value="String(pr.puesto_id)"
                                                                                        @change="cambiarPuestoEnTurno(estacionPlaneacionActual, turno, pIdx, $event.target.value, $event.target)">
                                                                                    <template x-for="cat in opcionesPuestoParaLocalidad(estacionPlaneacionActual, pr)" :key="'cat-' + cat.id">
                                                                                        <option :value="String(cat.id)"
                                                                                                :selected="Number(cat.id) === Number(pr.puesto_id)"
                                                                                                x-text="cat.nombre"></option>
                                                                                    </template>
                                                                                </select>
                                                                            </div>
                                                                            <div class="col-auto">
                                                                                <div class="btn-group btn-group-sm">
                                                                                    <button type="button" class="btn btn-outline-secondary"
                                                                                            :disabled="Number(pr.posiciones || 0) <= 0"
                                                                                            @click="ajustarPosicionesPuesto(estacionPlaneacionActual, turno, pr, -1)">−</button>
                                                                                    <span class="btn btn-light border fw-bold text-body" x-text="pr.posiciones + ' pos.'"></span>
                                                                                    <button type="button" class="btn btn-outline-secondary"
                                                                                            @click="ajustarPosicionesPuesto(estacionPlaneacionActual, turno, pr, 1)">+</button>
                                                                                </div>
                                                                            </div>
                                                                            <div class="col-auto d-flex align-items-center gap-2">
                                                                                <template x-if="Number(pr.puesto_id) > 0">
                                                                                    <span class="text-body-secondary text-nowrap"
                                                                                          x-text="'Activos: ' + personalActivoPorPuesto(estacionPlaneacionActual, pr.puesto_id)"></span>
                                                                                </template>
                                                                                <template x-if="turno.modo_calculo === 'observado_diario' && pr.turnos_semana_observados">
                                                                                    <span class="text-body-secondary text-nowrap"
                                                                                          x-text="'(' + pr.turnos_semana_observados + ' obs.)'"></span>
                                                                                </template>
                                                                                <button type="button" class="btn btn-sm btn-link text-danger p-0 text-decoration-none"
                                                                                        x-show="turno.puestos_requeridos.length > 1"
                                                                                        @click="eliminarPuestoEnTurno(estacionPlaneacionActual, turno, pIdx)">
                                                                                    Quitar
                                                                                </button>
                                                                            </div>
                                                                        </div>
                                                                    </template>
                                                                    <div class="pt-1">
                                                                        <button type="button" class="btn btn-sm btn-link p-0 small text-decoration-none"
                                                                                @click="agregarPuestoEnTurno(estacionPlaneacionActual, turno)">
                                                                            + Agregar puesto requerido
                                                                        </button>
                                                                    </div>
                                                                </div>
                                                            </div>
                                                        </template>
                                                    </div>

                                                    <!-- Cobertura por puesto y turno (7 columnas completas) -->
                                                    <template x-if="evaluacionPlaneacionActual && evaluacionPlaneacionActual.coberturaEfectiva.verificable">
                                                        <div>
                                                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                                                                <h6 class="fw-semibold mb-0">Cobertura por puesto y turno</h6>
                                                                <span class="badge rounded-pill border text-body-emphasis"
                                                                      :class="evaluacionPlaneacionActual.coberturaEfectiva.estado === 'comprobada' ? 'bg-success-subtle border-success-subtle' : (evaluacionPlaneacionActual.coberturaEfectiva.estado === 'con_brecha' ? 'bg-danger-subtle border-danger-subtle' : 'bg-warning-subtle border-warning-subtle')"
                                                                      x-text="evaluacionPlaneacionActual.coberturaEfectiva.etiqueta"></span>
                                                            </div>
                                                            <div class="table-responsive">
                                                                <table class="table table-sm table-bordered align-middle mb-2 portal-table" style="font-size: .82rem;">
                                                                    <thead>
                                                                        <tr>
                                                                            <th>Puesto requerido</th>
                                                                            <th class="text-center">Activos reales</th>
                                                                            <th class="text-center">Posiciones req.</th>
                                                                            <th class="text-center">Días cob.</th>
                                                                            <th class="text-end">Horas/sem req.</th>
                                                                            <th class="text-end">Capacidad pot.</th>
                                                                            <th class="text-center">Déficit estimado</th>
                                                                        </tr>
                                                                    </thead>
                                                                    <tbody>
                                                                        <template x-for="pe in evaluacionPlaneacionActual.coberturaEfectiva.puestosEvaluados" :key="'pe-' + pe.puesto_id + '-' + pe.nombre">
                                                                            <tr>
                                                                                <td class="fw-semibold" :class="pe.esPuestoDesconocido ? 'text-warning' : ''" x-text="pe.nombre"></td>
                                                                                <td class="text-center" x-text="pe.disponibles"></td>
                                                                                <td class="text-center" x-text="pe.picoSimultaneo"></td>
                                                                                <td class="text-center" x-text="pe.diasCobertura + ' d'"></td>
                                                                                <td class="text-end" x-text="fmtNum(pe.horasRequeridas, 1) + ' h'"></td>
                                                                                <td class="text-end" x-text="fmtNum(pe.capacidadEstimada, 1) + ' h'"></td>
                                                                                <td class="text-center">
                                                                                    <span class="badge rounded-pill border text-body-emphasis"
                                                                                          :class="pe.estado === 'cubierto' ? 'bg-success-subtle border-success-subtle' : (pe.estado === 'deficit' ? 'bg-danger-subtle border-danger-subtle' : 'bg-warning-subtle border-warning-subtle')"
                                                                                          x-text="pe.estado === 'cubierto' ? '0 h (Cubierto)' : (pe.estado === 'deficit' ? ('-' + fmtNum(pe.deficitHoras, 1) + ' h · +' + pe.plazasEnteras + ' plaza(s)') : (pe.estado === 'pendiente_configurar' ? 'Pendiente de configurar' : 'Pendiente de verificar'))"></span>
                                                                                </td>
                                                                            </tr>
                                                                        </template>
                                                                    </tbody>
                                                                </table>
                                                            </div>
                                                            <p class="small text-body-secondary mb-0">
                                                                El personal sin puesto asignado no sustituye automáticamente puestos específicos y los comodines no se asumen intercambiables entre puestos sin evidencia de elegibilidad.
                                                            </p>
                                                        </div>
                                                    </template>
                                                </div>
                                            </template>
                                        </div>
                                    </template>
                                </div>
                            </div>
                        </div>

                        <!-- Derecha: Personal comodín + Distribución real por puesto -->
                        <div class="col-12 col-xl-5 d-flex flex-column gap-3">
                            <div class="card border mb-0">
                                <div class="card-body">
                                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                                        <div>
                                            <h5 class="card-title mb-1">Asignación de personal comodín</h5>
                                            <p class="card-subtitle text-body-secondary small mb-0">
                                                Red total: <strong x-text="comodinesTotales"></strong> · Asignados en red: <strong x-text="comodinesAsignadosRed"></strong> · Disponibles: <strong class="text-primary" x-text="comodinesDisponiblesRed"></strong>
                                            </p>
                                        </div>
                                        <button type="button" class="btn btn-sm btn-primary" @click="autoAsignarComodines()">
                                            <i class="ti ti-wand me-1" aria-hidden="true"></i>Optimizar
                                        </button>
                                    </div>
                                    <div class="table-responsive">
                                        <table class="table table-sm align-middle mb-0" style="font-size: .84rem;">
                                            <thead class="table-light">
                                                <tr>
                                                    <th>Localidad</th>
                                                    <th class="text-end">Déficit</th>
                                                    <th class="text-center">Comodines</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <template x-for="st in evaluacionEstaciones" :key="'com-' + st.id">
                                                    <tr>
                                                        <td class="fw-semibold" x-text="st.nombre"></td>
                                                        <td class="text-end">
                                                            <template x-if="st.demandaConfigurada">
                                                                <span :class="st.deficitHoras > 0.01 ? 'text-danger fw-semibold' : (st.demandaValidada ? 'text-success' : 'text-warning')"
                                                                      x-text="st.deficitHoras > 0.01 ? ('-' + fmtNum(st.deficitHoras, 1) + ' h') : (st.demandaValidada ? 'Cubierta' : 'Pendiente validar')"></span>
                                                            </template>
                                                            <template x-if="!st.demandaConfigurada">
                                                                <span class="text-body-secondary small"
                                                                      x-text="st.estadoProgramacion === 'parcial' ? 'Pendiente validar' : 'Por configurar'"></span>
                                                            </template>
                                                        </td>
                                                        <td class="text-center">
                                                            <div class="btn-group btn-group-sm">
                                                                <button type="button" class="btn btn-outline-secondary"
                                                                        :disabled="st.comodines_asignados <= 0"
                                                                        @click="ajustarComodinEstacion(st.id, -1)">−</button>
                                                                <span class="btn btn-light border fw-bold px-2 text-body" x-text="st.comodines_asignados"></span>
                                                                <button type="button" class="btn btn-outline-primary"
                                                                        :disabled="comodinesDisponiblesRed <= 0"
                                                                        @click="ajustarComodinEstacion(st.id, 1)">+</button>
                                                            </div>
                                                        </td>
                                                    </tr>
                                                </template>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>

                            <!-- Distribución real por puesto de la localidad -->
                            <div class="card border mb-0">
                                <div class="card-body">
                                    <template x-if="estacionPlaneacionActual">
                                        <div>
                                            <div class="d-flex justify-content-between align-items-center mb-3">
                                                <h5 class="card-title mb-0" x-text="'Plantilla real por puesto · ' + estacionPlaneacionActual.nombre"></h5>
                                                <span class="badge bg-success-subtle text-success">Dato real</span>
                                            </div>
                                            <div class="table-responsive">
                                                <table class="table table-sm align-middle mb-0" style="font-size: .84rem;">
                                                    <thead class="table-light">
                                                        <tr>
                                                            <th>Puesto institucional</th>
                                                            <th class="text-end">Colaboradores activos</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody>
                                                        <template x-for="p in estacionPlaneacionActual.puestos" :key="'pos-' + p.id + p.nombre">
                                                            <tr>
                                                                <td :class="p.id === 0 ? 'text-warning fw-semibold' : ''" x-text="p.nombre"></td>
                                                                <td class="text-end fw-semibold" x-text="p.cantidad"></td>
                                                            </tr>
                                                        </template>
                                                    </tbody>
                                                </table>
                                            </div>
                                        </div>
                                    </template>
                                </div>
                            </div>
                        </div>

                        <!-- Matriz semanal de descansos a ancho completo: 7 columnas uniformes en escritorio, adaptable en pantallas pequeñas -->
                        <div class="col-12">
                            <div class="card border mb-0" data-coverage-weekly-rest-card>
                                <div class="card-body">
                                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                                        <div>
                                            <h5 class="card-title mb-0">Distribución semanal de descansos (simulación vs. real)</h5>
                                            <p class="card-subtitle text-body-secondary small mb-0">Distingue programación real, disponibilidad simulada y requerimientos configurados</p>
                                        </div>
                                        <span class="badge bg-primary-subtle text-primary"
                                              x-text="descansosSemana + ' ' + plural(descansosSemana, 'día de descanso', 'días de descanso')"></span>
                                    </div>
                                    <div class="row g-2 flex-lg-nowrap" data-coverage-weekly-rest-grid>
                                        <template x-for="d in matrizSemanalDescansos" :key="d.dia">
                                            <div class="col-6 col-sm-4 col-md-3 col-lg">
                                                <div class="border rounded p-2 text-center small h-100 d-flex flex-column justify-content-between gap-1"
                                                     :class="d.estado === 'deficit' || d.estado === 'deficit_provisional' ? 'border-danger bg-danger-subtle' : (d.estado === 'tight' ? 'border-warning bg-warning-subtle' : '')">
                                                    <div>
                                                        <div class="fw-bold border-bottom pb-1 mb-1" x-text="d.dia"></div>
                                                        <div class="d-flex justify-content-between gap-1"><span class="text-body-secondary">Prog. real</span><strong x-text="d.programadosReal"></strong></div>
                                                        <div class="d-flex justify-content-between gap-1"><span class="text-body-secondary">Disp. sim.</span><strong x-text="d.disponiblesSimulados"></strong></div>
                                                        <div class="d-flex justify-content-between gap-1"><span class="text-body-secondary">Desc. sim.</span><span x-text="d.enDescansoSimulados"></span></div>
                                                        <div class="d-flex justify-content-between gap-1"><span class="text-body-secondary">Req. conf.</span><strong class="text-body" x-text="d.requeridosConfigurados !== null ? d.requeridosConfigurados : '—'"></strong></div>
                                                    </div>
                                                    <span class="badge rounded-pill mt-1 border text-body-emphasis text-wrap"
                                                          :class="d.estado === 'deficit' || d.estado === 'deficit_provisional' ? 'bg-danger-subtle border-danger-subtle' : (d.estado === 'ok' ? 'bg-success-subtle border-success-subtle' : (d.estado === 'tight' ? 'bg-warning-subtle border-warning-subtle' : 'bg-secondary-subtle'))"
                                                          x-text="d.etiquetaEstado"></span>
                                                </div>
                                            </div>
                                        </template>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </section>
            </template>

            <!-- =========================================================
                 PESTAÑA 4: COMPARATIVA
                 ========================================================= -->
            <template x-if="tabActiva === 'comparativa'">
                <section aria-label="Comparativa de escenarios">
                    <div class="card border mb-0">
                        <div class="card-header bg-primary text-white d-flex flex-wrap justify-content-between align-items-center gap-2">
                            <h5 class="card-title text-white mb-0 fs-5">Comparativa de escenarios 2026–2030</h5>
                            <button type="button" class="btn btn-sm btn-light text-primary fw-semibold"
                                    title="Almacenamiento temporal en memoria del navegador; se borra al recargar la página"
                                    @click="guardarEscenarioComparacion()">
                                <i class="ti ti-bookmark-plus me-1" aria-hidden="true"></i>Guardar escenario temporal
                            </button>
                        </div>
                        <div class="card-body">
                            <template x-if="resumenEjecutivo.estadoDemandaAlcance !== 'validada'">
                                <div class="alert text-body py-2 px-3 small mb-3"
                                     :class="resumenEjecutivo.estadoDemandaAlcance === 'parcial' ? 'alert-warning' : 'alert-secondary'"
                                     role="status" data-coverage-comparativa-scope-notice>
                                    <i class="ti ti-info-circle me-1" aria-hidden="true"></i>
                                    <strong x-text="resumenEjecutivo.alcanceDemandaTexto + ':'"></strong>
                                    <span x-text="resumenEjecutivo.estadoDemandaAlcance === 'parcial'
                                        ? ' los resultados reflejan únicamente el subconjunto con demanda validada y no constituyen el consolidado completo de toda la red.'
                                        : (resumenEjecutivo.estadoDemandaAlcance === 'provisional'
                                            ? ' existe demanda configurada sin validar; los resultados no son concluyentes y no se presentan ceros en verde.'
                                            : ' configura y valida la demanda operativa en Planeación de personal para evaluar cobertura y horas faltantes. Puedes consultar la proyección de capacidad laboral referencial en la pestaña Resumen.')"></span>
                                </div>
                            </template>
                            <div class="bg-body-tertiary text-body border rounded py-2 px-3 small mb-3" role="status">
                                <i class="ti ti-info-circle text-primary me-1" aria-hidden="true"></i>
                                Los escenarios guardados se conservan <strong>temporalmente en memoria del navegador</strong> durante esta sesión y <strong>se borran al recargar la página</strong>. No se guarda nada en base de datos.
                            </div>
                            <div class="table-responsive mb-4">
                                <table class="table table-striped table-bordered align-middle mb-0 portal-table" style="font-size: .84rem;" data-coverage-comparativa-table>
                                    <thead>
                                        <tr>
                                            <th>Escenario</th>
                                            <th class="text-end">Requeridas</th>
                                            <th class="text-end">Cubiertas estimadas</th>
                                            <th class="text-end">Horas de cobertura faltantes</th>
                                            <th class="text-center">Personal equivalente</th>
                                            <th class="text-center">Plazas (estrategia)</th>
                                            <th class="text-center">Plazas (100%)</th>
                                            <th class="text-center">Cobertura por horas</th>
                                            <th class="text-end">Impacto mensual</th>
                                            <th class="text-center">Acción</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <template x-for="row in proyeccionAnualEscenarios" :key="'cmp-' + row.id">
                                            <tr :class="{ 'table-primary': escenarioId === row.id }">
                                                <td>
                                                    <strong x-text="row.etiqueta"></strong>
                                                    <div class="small text-body-secondary" x-text="row.titulo"></div>
                                                    <template x-if="row.estadoDemandaAlcance === 'parcial'">
                                                        <span class="badge bg-warning-subtle text-warning border border-warning-subtle mt-1"
                                                              x-text="'Parcial: ' + row.localidadesConDemandaValidada + ' de ' + row.totalLocalidadesAlcance + ' validadas'"></span>
                                                    </template>
                                                    <template x-if="row.estadoDemandaAlcance === 'provisional'">
                                                        <span class="badge bg-secondary-subtle text-body-secondary border mt-1">Provisional · sin validar</span>
                                                    </template>
                                                </td>
                                                <td class="text-end"
                                                    :class="row.estadoDemandaAlcance === 'desconocida' ? 'text-body-secondary' : ''"
                                                    x-text="row.estadoDemandaAlcance === 'desconocida' ? 'Pendiente de validar' : (fmtNum(row.horasRequeridas, 1) + ' h')"></td>
                                                <td class="text-end"
                                                    :class="row.estadoDemandaAlcance === 'desconocida' ? 'text-body-secondary' : ''"
                                                    x-text="row.estadoDemandaAlcance === 'desconocida' ? '—' : (fmtNum(row.horasCubiertas, 1) + ' h')"></td>
                                                <td class="text-end fw-semibold"
                                                    :class="row.estadoDemandaAlcance === 'desconocida'
                                                        ? 'text-body-secondary'
                                                        : (row.deficitLocalizado > 0.01
                                                            ? 'text-danger'
                                                            : (row.deficitEsCeroLegitimo ? 'text-success' : 'text-warning'))"
                                                    x-text="row.estadoDemandaAlcance === 'desconocida'
                                                        ? 'No determinado'
                                                        : (row.deficitLocalizado > 0.01
                                                            ? ('-' + fmtNum(row.deficitLocalizado, 1) + ' h' + (row.estadoDemandaAlcance !== 'validada' ? ' (parcial)' : ''))
                                                            : (row.deficitEsCeroLegitimo ? '0 h' : 'Pendiente de validar'))"></td>
                                                <td class="text-center"
                                                    :class="row.estadoDemandaAlcance === 'desconocida' || (row.estadoDemandaAlcance !== 'validada' && row.deficitLocalizado <= 0.01) ? 'text-body-secondary' : ''"
                                                    x-text="row.estadoDemandaAlcance === 'desconocida' ? '—' : ((row.estadoDemandaAlcance !== 'validada' && row.deficitLocalizado <= 0.01) ? 'No determinado' : fmtNum(row.personalEquivalente, 2))"></td>
                                                <td class="text-center fw-bold"
                                                    :class="row.estadoDemandaAlcance === 'desconocida' || (row.estadoDemandaAlcance !== 'validada' && row.deficitLocalizado <= 0.01) ? 'text-body-secondary fw-normal' : ''"
                                                    x-text="row.estadoDemandaAlcance === 'desconocida' ? '—' : ((row.estadoDemandaAlcance !== 'validada' && row.deficitLocalizado <= 0.01) ? '—' : row.plazasEnteras)"></td>
                                                <td class="text-center"
                                                    :class="row.estadoDemandaAlcance === 'desconocida' || (row.estadoDemandaAlcance !== 'validada' && row.deficitLocalizado <= 0.01) ? 'text-body-secondary' : ''"
                                                    x-text="row.estadoDemandaAlcance === 'desconocida' ? '—' : ((row.estadoDemandaAlcance !== 'validada' && row.deficitLocalizado <= 0.01) ? '—' : row.plazasContratacionCompleta)"></td>
                                                <td class="text-center fw-semibold"
                                                    :class="row.coberturaPct === null ? 'text-body-secondary fw-normal' : ''"
                                                    x-text="row.coberturaPct !== null ? (fmtNum(row.coberturaPct, 1) + '%') : (row.estadoDemandaAlcance === 'desconocida' ? '—' : 'Pendiente de validar')"></td>
                                                <td class="text-end fw-semibold"
                                                    :class="!row.costoConocido || (row.estadoDemandaAlcance !== 'validada' && row.costoMensual === 0) ? 'text-body-secondary fw-normal' : ''"
                                                    x-text="!row.costoConocido ? 'No determinado' : ((row.estadoDemandaAlcance !== 'validada' && row.costoMensual === 0) ? 'Pendiente de validar' : fmtMXN(row.costoMensual))"></td>
                                                <td class="text-center">
                                                    <button type="button" class="btn btn-sm"
                                                            :class="escenarioId === row.id ? 'btn-primary' : 'btn-outline-primary'"
                                                            @click="seleccionarEscenario(row)"
                                                            x-text="escenarioId === row.id ? 'Activo' : 'Simular'"></button>
                                                </td>
                                            </tr>
                                        </template>
                                        <template x-for="g in escenariosGuardados" :key="'cmp-saved-' + g.id">
                                            <tr class="table-info">
                                                <td>
                                                    <strong x-text="g.nombre"></strong>
                                                    <div class="small text-body-secondary" x-text="'Temporal en memoria · Comodines en red: ' + g.comodines_totales"></div>
                                                </td>
                                                <td class="text-end" x-text="g.horas_requeridas > 0 ? (fmtNum(g.horas_requeridas, 1) + ' h') : 'Pendiente de validar'"></td>
                                                <td class="text-end" x-text="g.horas_requeridas > 0 ? (fmtNum(g.horas_cubiertas, 1) + ' h') : '—'"></td>
                                                <td class="text-end fw-semibold"
                                                    :class="g.horas_requeridas <= 0
                                                        ? 'text-body-secondary'
                                                        : (g.deficit_localizado > 0.01 ? 'text-danger' : (g.deficit_es_cero_legitimo ? 'text-success' : 'text-warning'))"
                                                    x-text="g.horas_requeridas <= 0 ? 'No determinado' : (g.deficit_localizado > 0.01 ? ('-' + fmtNum(g.deficit_localizado, 1) + ' h') : (g.deficit_es_cero_legitimo ? '0 h' : 'Pendiente de validar'))"></td>
                                                <td class="text-center" x-text="g.horas_requeridas > 0 && (g.deficit_es_cero_legitimo || g.deficit_localizado > 0.01) ? fmtNum(g.personal_equivalente, 2) : '—'"></td>
                                                <td class="text-center fw-bold" x-text="g.horas_requeridas > 0 && (g.deficit_es_cero_legitimo || g.deficit_localizado > 0.01) ? g.plazas_enteras : '—'"></td>
                                                <td class="text-center">—</td>
                                                <td class="text-center fw-semibold" x-text="g.cobertura_pct !== null ? (fmtNum(g.cobertura_pct, 1) + '%') : (g.horas_requeridas > 0 ? 'Pendiente de validar' : '—')"></td>
                                                <td class="text-end fw-semibold" x-text="!g.costo_conocido ? 'No determinado' : ((!g.demanda_validada && g.costo_mensual === 0) ? 'Pendiente de validar' : fmtMXN(g.costo_mensual))"></td>
                                                <td class="text-center">
                                                    <button type="button" class="btn btn-sm btn-outline-danger"
                                                            aria-label="Eliminar escenario guardado"
                                                            @click="eliminarEscenarioGuardado(g.id)">
                                                        <i class="ti ti-trash" aria-hidden="true"></i>
                                                    </button>
                                                </td>
                                            </tr>
                                        </template>
                                    </tbody>
                                </table>
                            </div>

                            <template x-if="seriesGraficas && seriesGraficas.comparativa.tieneDatos">
                                <div id="cobertura-chart-comparativa"></div>
                            </template>
                            <template x-if="!seriesGraficas || !seriesGraficas.comparativa.tieneDatos">
                                <div class="bg-body-tertiary text-body border rounded p-3 small mb-0" role="status">
                                    <i class="ti ti-info-circle text-primary me-1" aria-hidden="true"></i>
                                    <span x-text="seriesGraficas && seriesGraficas.comparativa.estadoVacio === 'cero_calculado'
                                        ? (resumenEjecutivo.todaDemandaValidada
                                            ? 'Cero calculado: ninguno de los escenarios 2026–2030 presenta horas de cobertura faltantes ni plazas adicionales estimadas con la demanda validada actual.'
                                            : 'Sin horas faltantes provisionales en el subconjunto configurado; valida la demanda operativa completa para obtener una conclusión definitiva.')
                                        : 'Información pendiente: configura o valida la demanda operativa en Planeación de personal para comparar horas de cobertura faltantes y plazas entre escenarios.'"></span>
                                </div>
                            </template>
                        </div>
                    </div>
                </section>
            </template>

            <!-- =========================================================
                 PESTAÑA 5: IMPACTO ECONÓMICO
                 ========================================================= -->
            <template x-if="tabActiva === 'economico'">
                <section aria-label="Impacto económico estimado">
                    <div class="row g-3 mb-4">
                        <div class="col-12 col-xl-5">
                            <div class="card border h-100 mb-0">
                                <div class="card-header bg-primary text-white">
                                    <h5 class="card-title text-white mb-0 fs-5">Costos de personal</h5>
                                </div>
                                <div class="card-body d-flex flex-column gap-3">
                                    <p class="small text-body-secondary mb-0">
                                        Estimación basada únicamente en importes capturados manualmente; no consulta salarios ni calcula nómina. Las horas adicionales simuladas no constituyen horas extraordinarias autorizadas ni pagaderas y nunca se duplican con horas ya cubiertas por plazas enteras.
                                    </p>

                                    <div>
                                        <label for="eco-plaza" class="form-label fw-semibold mb-1">Costo mensual base estimado por plaza (MXN)</label>
                                        <div class="input-group input-group-sm">
                                            <span class="input-group-text">$</span>
                                            <input type="number" id="eco-plaza" class="form-control" min="0" step="500"
                                                   x-model.number="economico.costo_mensual_plaza">
                                        </div>
                                    </div>

                                    <div class="row g-2">
                                        <div class="col-6">
                                            <label for="eco-carga" class="form-label fw-semibold mb-1">Carga patronal (%)</label>
                                            <div class="input-group input-group-sm">
                                                <input type="number" id="eco-carga" class="form-control" min="0" max="60" step="1"
                                                       x-model.number="economico.carga_patronal_pct">
                                                <span class="input-group-text">%</span>
                                            </div>
                                        </div>
                                        <div class="col-6">
                                            <label for="eco-hora" class="form-label fw-semibold mb-1">Costo por hora adicional</label>
                                            <div class="input-group input-group-sm">
                                                <span class="input-group-text">$</span>
                                                <input type="number" id="eco-hora" class="form-control" min="0" step="5"
                                                       x-model.number="economico.costo_hora_adicional">
                                            </div>
                                        </div>
                                    </div>

                                    <div>
                                        <label for="eco-inc" class="form-label fw-semibold mb-1">Costo único de incorporación por plaza (MXN)</label>
                                        <div class="input-group input-group-sm">
                                            <span class="input-group-text">$</span>
                                            <input type="number" id="eco-inc" class="form-control" min="0" step="500"
                                                   x-model.number="economico.costo_incorporacion">
                                        </div>
                                    </div>

                                    <div>
                                        <div class="d-flex justify-content-between align-items-center mb-1">
                                            <label for="eco-mezcla" class="form-label fw-semibold mb-0">Distribución objetivo</label>
                                            <span class="badge bg-primary-subtle text-primary"
                                                  x-text="economico.pct_nuevas_plazas + '% plazas · ' + (100 - economico.pct_nuevas_plazas) + '% horas adicionales'"></span>
                                        </div>
                                        <input type="range" id="eco-mezcla" class="form-range" min="0" max="100" step="10"
                                               x-model.number="economico.pct_nuevas_plazas">
                                    </div>

                                    <template x-if="impactoEconomico.superaReferenciaAdicional">
                                        <div class="alert alert-warning text-body py-2 px-3 small mb-0" role="status">
                                            <i class="ti ti-alert-triangle me-1" aria-hidden="true"></i>
                                            El promedio de horas adicionales simuladas (<strong x-text="fmtNum(impactoEconomico.horasAdicionalesPromedioPorCol, 1) + ' horas/semana'"></strong> por colaborador) rebasa la referencia anual (<strong x-text="impactoEconomico.referenciaSemanal + ' horas/semana'"></strong>).
                                        </div>
                                    </template>
                                </div>
                            </div>
                        </div>

                        <div class="col-12 col-xl-7 d-flex flex-column gap-3">
                            <div class="row g-3">
                                <div class="col-12 col-sm-4">
                                    <div class="card border h-100 mb-0">
                                        <div class="card-body">
                                            <span class="small text-body-secondary fw-semibold d-block">Impacto mensual (híbrida)</span>
                                            <h4 class="fw-bold mt-1 mb-1"
                                                :class="impactoEconomico.costoConocido ? 'text-primary' : 'text-body-secondary'"
                                                x-text="impactoEconomico.costoConocido ? fmtMXN(impactoEconomico.costoMensualTotal) : 'Desconocido'"></h4>
                                            <small class="text-body-secondary"
                                                   x-text="impactoEconomico.costoConocido
                                                       ? ('Contratación 100%: ' + fmtMXN(impactoEconomico.costoMensualContratacionCompleta))
                                                       : 'Demanda pendiente de validar'"></small>
                                        </div>
                                    </div>
                                </div>
                                <div class="col-12 col-sm-4">
                                    <div class="card border h-100 mb-0">
                                        <div class="card-body">
                                            <span class="small text-body-secondary fw-semibold d-block">Impacto anual (12 meses)</span>
                                            <h4 class="fw-bold mt-1 mb-1"
                                                :class="impactoEconomico.costoConocido ? '' : 'text-body-secondary'"
                                                x-text="impactoEconomico.costoConocido ? fmtMXN(impactoEconomico.costoAnualTotal) : 'Desconocido'"></h4>
                                            <small class="text-body-secondary" x-text="'Unitario plaza cargada: ' + fmtMXN(impactoEconomico.costoUnitarioCargado)"></small>
                                        </div>
                                    </div>
                                </div>
                                <div class="col-12 col-sm-4">
                                    <div class="card border h-100 mb-0">
                                        <div class="card-body">
                                            <span class="small text-body-secondary fw-semibold d-block">Plazas e incorporación</span>
                                            <h4 class="fw-bold mt-1 mb-1"
                                                :class="impactoEconomico.costoConocido ? 'text-info' : 'text-body-secondary'"
                                                x-text="impactoEconomico.costoConocido ? (impactoEconomico.plazasEnteras + ' ' + plural(impactoEconomico.plazasEnteras, 'plaza', 'plazas') + ' · ' + fmtMXN(impactoEconomico.costoIncorporacionUnico)) : 'Pendiente'"></h4>
                                            <small class="text-body-secondary"
                                                   x-text="impactoEconomico.costoConocido
                                                       ? ('100% contratación: ' + impactoEconomico.plazasContratacionCompleta + ' · Horas adic. netas: ' + fmtNum(impactoEconomico.horasAdicionales, 1) + ' h')
                                                       : 'Configura demanda en Planeación'"></small>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="card border mb-0 flex-grow-1">
                                <div class="card-body">
                                    <h5 class="card-title mb-1">Proyección presupuestal mensual (2026–2030)</h5>
                                    <p class="card-subtitle text-body-secondary small mb-3">Plazas enteras y horas adicionales netas no cubiertas por esas plazas</p>
                                    <template x-if="seriesGraficas && seriesGraficas.economico.tieneDatos">
                                        <div id="cobertura-chart-economico"></div>
                                    </template>
                                    <template x-if="!seriesGraficas || !seriesGraficas.economico.tieneDatos">
                                        <div class="bg-body-tertiary text-body border rounded p-3 small mb-0" role="status">
                                            <i class="ti ti-info-circle text-primary me-1" aria-hidden="true"></i>
                                            <span x-text="seriesGraficas && seriesGraficas.economico.estadoVacio === 'cero_calculado'
                                                ? 'Cero calculado ($0 MXN): la simulación actual no presenta déficit horario que requiera inversión adicional en 2026–2030.'
                                                : 'Costo desconocido: no existe demanda operativa configurada o validada para estimar el impacto presupuestal.'"></span>
                                        </div>
                                    </template>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="card border mb-0">
                        <div class="card-body">
                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                                <h5 class="card-title mb-0">Desglose presupuestal por localidad</h5>
                                <small class="text-body-secondary">Distingue costo desconocido (demanda pendiente) de $0 MXN calculado (sin déficit).</small>
                            </div>
                            <div class="table-responsive">
                                <table class="table table-striped table-bordered align-middle mb-0 portal-table" style="font-size: .84rem;">
                                    <thead>
                                        <tr>
                                            <th>Localidad</th>
                                            <th class="text-end">Déficit semanal</th>
                                            <th class="text-center">Plazas (100%)</th>
                                            <th class="text-center">Plazas (híbrida)</th>
                                            <th class="text-end">Horas adic. netas</th>
                                            <th class="text-end">Costo mensual</th>
                                            <th class="text-end">Costo anual</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <template x-for="row in impactoEconomico.porEstacion" :key="'eco-' + row.id">
                                            <tr>
                                                <td class="fw-semibold" x-text="row.nombre"></td>
                                                <td class="text-end">
                                                    <template x-if="row.demandaConfigurada">
                                                        <span :class="row.deficitHoras > 0.01 ? 'text-danger fw-semibold' : 'text-success'"
                                                              x-text="row.deficitHoras > 0.01 ? ('-' + fmtNum(row.deficitHoras, 1) + ' h') : '0 h'"></span>
                                                    </template>
                                                    <template x-if="!row.demandaConfigurada">
                                                        <span class="text-body-secondary small">Pendiente validar</span>
                                                    </template>
                                                </td>
                                                <td class="text-center" x-text="row.demandaConfigurada ? row.plazasContratacionCompleta : '—'"></td>
                                                <td class="text-center fw-semibold" x-text="row.demandaConfigurada ? row.plazasEnteras : '—'"></td>
                                                <td class="text-end" x-text="row.demandaConfigurada ? (fmtNum(row.horasAdicionales, 1) + ' h') : '—'"></td>
                                                <td class="text-end fw-semibold" x-text="row.demandaConfigurada ? fmtMXN(row.costoMensualTotal) : 'Desconocido'"></td>
                                                <td class="text-end fw-bold" x-text="row.demandaConfigurada ? fmtMXN(row.costoAnualTotal) : 'Desconocido'"></td>
                                            </tr>
                                        </template>
                                    </tbody>
                                    <tfoot class="table-light fw-bold">
                                        <tr>
                                            <td>Total consolidado</td>
                                            <td class="text-end" :class="!impactoEconomico.costoConocido ? 'text-body-secondary' : (impactoEconomico.deficitHorasTotal > 0.01 ? 'text-danger' : 'text-success')"
                                                x-text="!impactoEconomico.costoConocido ? '—' : (impactoEconomico.deficitHorasTotal > 0.01 ? ('-' + fmtNum(impactoEconomico.deficitHorasTotal, 1) + ' h') : '0 h')"></td>
                                            <td class="text-center" x-text="impactoEconomico.costoConocido ? impactoEconomico.plazasContratacionCompleta : '—'"></td>
                                            <td class="text-center" x-text="impactoEconomico.costoConocido ? impactoEconomico.plazasEnteras : '—'"></td>
                                            <td class="text-end" x-text="impactoEconomico.costoConocido ? (fmtNum(impactoEconomico.horasAdicionales, 1) + ' h') : '—'"></td>
                                            <td class="text-end text-primary" x-text="impactoEconomico.costoConocido ? fmtMXN(impactoEconomico.costoMensualTotal) : 'Desconocido'"></td>
                                            <td class="text-end" x-text="impactoEconomico.costoConocido ? fmtMXN(impactoEconomico.costoAnualTotal) : 'Desconocido'"></td>
                                        </tr>
                                    </tfoot>
                                </table>
                            </div>
                        </div>
                    </div>
                </section>
            </template>
        </div>
    </template>
</div>
