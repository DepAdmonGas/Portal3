<?php

declare(strict_types=1);

$esc = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$selectedWorkplaceId = isset($selectedWorkplaceId) ? (int) $selectedWorkplaceId : 0;
$selectedWorkplaceName = is_string($selectedWorkplaceName ?? null) ? $selectedWorkplaceName : '';
$dataUrl = is_string($dataUrl ?? null) ? $dataUrl : '';
$previewUrl = is_string($previewUrl ?? null) ? $previewUrl : '';
$publishUrl = is_string($publishUrl ?? null) ? $publishUrl : '';
$configurationUrl = is_string($configurationUrl ?? null) ? $configurationUrl : '/departamento-operativo/recursos-humanos/checador/configuracion';
$csrfToken = is_string($csrfToken ?? null) ? $csrfToken : '';
$initialJson = json_encode(
    is_array($initialPayload ?? null) ? $initialPayload : ['ok' => false, 'state' => 'load_error'],
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
) ?: '{}';
?>

<div id="checador-responsibilities-root"
     class="mt-2 mb-5"
     aria-label="Responsabilidades administrativas"
     x-data="checadorResponsibilitiesWorkspace()"
     x-init="init()"
     data-workplace-id="<?= $selectedWorkplaceId ?>"
     data-data-url="<?= $esc($dataUrl) ?>"
     data-preview-url="<?= $esc($previewUrl) ?>"
     data-publish-url="<?= $esc($publishUrl) ?>"
     data-csrf-token="<?= $esc($csrfToken) ?>">

    <script type="application/json" id="checador-responsibilities-bootstrap"><?= $initialJson ?></script>

    <!-- Cabecera operativa compacta (sin repetir el nombre de la localidad ya mostrado en la cabecera institucional) -->
    <section class="card border shadow-sm mb-3" aria-label="Resumen de estado y acciones">
        <div class="card-body py-3 px-3 px-lg-4">
            <div class="d-flex flex-wrap align-items-center justify-content-between gap-3">
                <div>
                    <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                        <span class="badge rounded-pill fw-semibold"
                              :class="badgeClass(model.badge_variant)"
                              x-text="cleanDisplayText(model.badge_label) || 'Consultando'"></span>
                        <template x-if="draftMode">
                            <span class="badge rounded-pill bg-warning-subtle text-warning border border-warning-subtle fw-semibold">
                                <i class="ti ti-pencil me-1" aria-hidden="true"></i>Borrador en preparación
                            </span>
                        </template>
                    </div>
                    <p class="text-body-secondary small mb-0">
                        Define quién puede crear, corregir, autorizar, rechazar y revocar incidencias en esta localidad.
                    </p>
                </div>

                <div class="d-flex flex-wrap align-items-center gap-2 resp-header-actions">
                    <a href="<?= $esc($configurationUrl) ?>" class="btn btn-sm btn-light border text-body fw-semibold">
                        <i class="ti ti-arrow-left me-1" aria-hidden="true"></i>Volver a Configuración
                    </a>
                    <button type="button"
                            class="btn btn-sm btn-outline-primary fw-semibold"
                            @click="reloadWorkspace()"
                            :disabled="loading">
                        <i class="ti ti-refresh me-1" aria-hidden="true"></i>Actualizar
                    </button>

                    <template x-if="canConfigure && !draftMode && workspaceState !== 'load_error' && workspaceState !== 'out_of_scope'">
                        <button type="button"
                                class="btn btn-sm btn-primary fw-semibold"
                                @click="startDraft()"
                                :disabled="loading">
                            <i class="ti ti-edit me-1" aria-hidden="true"></i>
                            <span x-text="expectedVersion > 0 ? 'Preparar nueva versión' : 'Preparar configuración'"></span>
                        </button>
                    </template>

                    <template x-if="canConfigure && draftMode">
                        <div class="d-flex flex-wrap gap-2">
                            <button type="button"
                                    class="btn btn-sm btn-outline-primary fw-semibold"
                                    @click="discardDraft()"
                                    :disabled="submitting">
                                <i class="ti ti-x me-1" aria-hidden="true"></i>Descartar borrador
                            </button>
                            <button type="button"
                                    class="btn btn-sm btn-primary fw-semibold"
                                    @click="openReviewModal()"
                                    :disabled="submitting || loading">
                                <i class="ti ti-send me-1" aria-hidden="true"></i>Revisar y publicar
                            </button>
                        </div>
                    </template>
                </div>
            </div>
        </div>
    </section>

    <!-- Mensajes de estado, alertas operativas y conflictos -->
    <div aria-live="polite">
        <template x-if="loading">
            <div class="alert alert-light border d-flex align-items-center gap-2 py-2 mb-3" role="status">
                <span class="spinner-border spinner-border-sm text-primary" aria-hidden="true"></span>
                <span>Consultando configuración de responsabilidades...</span>
            </div>
        </template>

        <template x-if="feedback.message !== ''">
            <div class="alert d-flex flex-wrap align-items-center justify-content-between gap-2 py-2 mb-3"
                 :class="feedback.type === 'success' ? 'alert-success' : (feedback.type === 'warning' ? 'alert-warning' : 'alert-danger')"
                 :role="feedback.type === 'error' ? 'alert' : 'status'">
                <div class="d-flex align-items-center gap-2">
                    <i class="ti" :class="feedback.type === 'success' ? 'ti-circle-check' : 'ti-alert-triangle'" aria-hidden="true"></i>
                    <span x-text="feedback.message"></span>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <template x-if="feedback.requiresReload">
                        <button type="button" class="btn btn-sm btn-outline-primary fw-semibold" @click="reloadWorkspace(true)">
                            <i class="ti ti-refresh me-1" aria-hidden="true"></i>Recargar versión vigente
                        </button>
                    </template>
                    <button type="button" class="btn-close btn-sm" aria-label="Cerrar aviso" @click="clearFeedback()"></button>
                </div>
            </div>
        </template>

        <template x-if="!canConfigure && permissions.read_only_notice && workspaceState !== 'out_of_scope'">
            <div class="alert alert-info d-flex align-items-center gap-2 py-2 mb-3" role="status">
                <i class="ti ti-eye fs-5 flex-shrink-0" aria-hidden="true"></i>
                <span x-text="cleanDisplayText(permissions.read_only_notice)"></span>
            </div>
        </template>

        <template x-if="workspaceState === 'out_of_scope'">
            <div class="alert alert-danger d-flex align-items-center gap-2 mb-3" role="alert">
                <i class="ti ti-lock fs-5 flex-shrink-0" aria-hidden="true"></i>
                <span x-text="cleanDisplayText(globalMessage) || 'No tienes autorización para consultar esta localidad.'"></span>
            </div>
        </template>

        <template x-if="workspaceState === 'load_error'">
            <div class="alert alert-warning d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3" role="alert">
                <div class="d-flex align-items-center gap-2">
                    <i class="ti ti-alert-circle fs-5 flex-shrink-0" aria-hidden="true"></i>
                    <span x-text="cleanDisplayText(model.summary_message) || 'No fue posible consultar las responsabilidades administrativas.'"></span>
                </div>
                <button type="button" class="btn btn-sm btn-outline-primary fw-semibold" @click="reloadWorkspace()">
                    <i class="ti ti-refresh me-1" aria-hidden="true"></i>Reintentar
                </button>
            </div>
        </template>

        <template x-if="workspaceState === 'expired' || workspaceState === 'invalid_configuration'">
            <div class="alert alert-danger d-flex align-items-start gap-2 mb-3" role="alert">
                <i class="ti ti-shield-exclamation fs-5 flex-shrink-0 mt-1" aria-hidden="true"></i>
                <div>
                    <strong class="d-block" x-text="cleanDisplayText(model.summary_title)"></strong>
                    <span class="small" x-text="cleanDisplayText(model.summary_message)"></span>
                </div>
            </div>
        </template>

        <template x-if="workspaceState === 'future_only'">
            <div class="alert alert-primary d-flex align-items-start gap-2 mb-3" role="status">
                <i class="ti ti-calendar-event fs-5 flex-shrink-0 mt-1" aria-hidden="true"></i>
                <div>
                    <strong class="d-block" x-text="cleanDisplayText(model.summary_title)"></strong>
                    <span class="small" x-text="cleanDisplayText(model.summary_message)"></span>
                </div>
            </div>
        </template>

        <template x-if="model.next_scheduled && workspaceState === 'effective'">
            <div class="alert alert-primary d-flex align-items-center gap-2 py-2 mb-3" role="status">
                <i class="ti ti-calendar-time fs-5 flex-shrink-0" aria-hidden="true"></i>
                <span class="small">
                    Hay una versión programada (<strong x-text="'Versión ' + model.next_scheduled.version"></strong>) que entrará en vigor el
                    <strong x-text="model.next_scheduled.effective_from_local"></strong>.
                </span>
            </div>
        </template>

        <template x-if="workspaceState !== 'load_error'">
            <div>
                <template x-for="notice in catalogs.notices" :key="notice.code">
                    <div class="alert alert-warning d-flex align-items-center gap-2 py-2 mb-3" role="status">
                        <i class="ti ti-info-circle fs-5 flex-shrink-0" aria-hidden="true"></i>
                        <span class="small" x-text="notice.message"></span>
                    </div>
                </template>
            </div>
        </template>
    </div>

    <!-- Resumen ejecutivo compacto sin repeticiones -->
    <div class="row g-3 mb-3" x-show="workspaceState !== 'out_of_scope'" x-cloak>
        <div class="col-12 col-md-4">
            <div class="card resp-kpi-card shadow-none h-100 mb-0">
                <div class="card-body py-3 px-3 d-flex align-items-center gap-3">
                    <span class="resp-kpi-icon rounded-3 bg-info-subtle text-info d-inline-flex align-items-center justify-content-center">
                        <i class="ti ti-calendar-check fs-5" aria-hidden="true"></i>
                    </span>
                    <div class="min-w-0">
                        <div class="text-body-secondary small">Versión y vigencia</div>
                        <div class="fw-semibold text-truncate" x-text="workspaceState === 'load_error' ? 'No determinado' : (model.version > 0 ? ('Versión ' + model.version + ' · ' + cleanDisplayText(model.effective_from_local || '')) : 'Sin versión publicada')"></div>
                        <div class="small text-body-secondary text-truncate" x-text="workspaceState === 'load_error' ? 'Sin confirmación' : (model.version > 0 ? cleanDisplayText(model.effective_until_local || 'Sin vencimiento') : 'Aplica configuración general')"></div>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-12 col-md-4">
            <div class="card resp-kpi-card shadow-none h-100 mb-0">
                <div class="card-body py-3 px-3 d-flex align-items-center gap-3">
                    <span class="resp-kpi-icon rounded-3 d-inline-flex align-items-center justify-content-center"
                          :class="workspaceState === 'load_error' ? 'bg-warning-subtle text-warning' : 'bg-success-subtle text-success'">
                        <i class="ti ti-list-check fs-5" aria-hidden="true"></i>
                    </span>
                    <div class="min-w-0">
                        <div class="text-body-secondary small">Acciones personalizadas</div>
                        <div class="fw-semibold" x-text="actionsKpiValue()"></div>
                        <div class="small text-body-secondary" x-text="actionsKpiSubtext()"></div>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-12 col-md-4">
            <div class="card resp-kpi-card shadow-none h-100 mb-0">
                <div class="card-body py-3 px-3 d-flex align-items-center gap-3">
                    <span class="resp-kpi-icon rounded-3 d-inline-flex align-items-center justify-content-center"
                          :class="canConfigure ? 'bg-primary-subtle text-primary' : 'bg-secondary-subtle text-secondary'">
                        <i class="ti fs-5" :class="canConfigure ? 'ti-user-cog' : 'ti-eye'" aria-hidden="true"></i>
                    </span>
                    <div class="min-w-0">
                        <div class="text-body-secondary small">Nivel de acceso</div>
                        <div class="fw-semibold text-truncate" x-text="permissions.capability_label || 'Solo consulta'"></div>
                        <div class="small text-body-secondary text-truncate" x-text="canConfigure ? 'Edición y publicación habilitadas' : 'Solo consulta'"></div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Navegación por pestañas (Modernize ui-tab.html) -->
    <section class="card border shadow-sm" x-show="workspaceState !== 'out_of_scope'" x-cloak>
        <div class="card-header bg-transparent border-bottom py-2 px-3">
            <ul class="nav nav-pills flex-nowrap overflow-x-auto text-nowrap gap-2" role="tablist" aria-label="Secciones de responsabilidades administrativas">
                <li class="nav-item" role="presentation">
                    <button type="button"
                            class="nav-link py-2 px-3 fw-semibold"
                            :class="activeTab === 'responsibilities' ? 'active' : ''"
                            id="tab-btn-responsibilities"
                            role="tab"
                            :aria-selected="activeTab === 'responsibilities' ? 'true' : 'false'"
                            aria-controls="tab-pane-responsibilities"
                            @click="activeTab = 'responsibilities'">
                        <i class="ti ti-users-group me-1" aria-hidden="true"></i>Responsabilidades
                    </button>
                </li>
                <li class="nav-item" role="presentation">
                    <button type="button"
                            class="nav-link py-2 px-3 fw-semibold"
                            :class="activeTab === 'policies' ? 'active' : ''"
                            id="tab-btn-policies"
                            role="tab"
                            :aria-selected="activeTab === 'policies' ? 'true' : 'false'"
                            aria-controls="tab-pane-policies"
                            @click="activeTab = 'policies'">
                        <i class="ti ti-checklist me-1" aria-hidden="true"></i>Políticas de autorización
                    </button>
                </li>
                <li class="nav-item" role="presentation">
                    <button type="button"
                            class="nav-link py-2 px-3 fw-semibold"
                            :class="activeTab === 'history' ? 'active' : ''"
                            id="tab-btn-history"
                            role="tab"
                            :aria-selected="activeTab === 'history' ? 'true' : 'false'"
                            aria-controls="tab-pane-history"
                            @click="activeTab = 'history'">
                        <i class="ti ti-history me-1" aria-hidden="true"></i>Historial de versiones
                        <span class="badge rounded-pill ms-1"
                              :class="history.status === 'unavailable' ? 'bg-warning-subtle text-warning' : (activeTab === 'history' ? 'bg-white text-primary' : 'bg-secondary-subtle text-secondary')"
                              x-text="historyBadgeLabel()"></span>
                    </button>
                </li>
            </ul>
        </div>

        <div class="card-body p-3 p-lg-4">
            <!-- Pestaña 1: Matriz de cinco acciones administrativas -->
            <div id="tab-pane-responsibilities"
                 role="tabpanel"
                 aria-labelledby="tab-btn-responsibilities"
                 x-show="activeTab === 'responsibilities'">

                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                    <div>
                        <h2 class="h6 fw-semibold mb-1" x-text="draftMode ? 'Borrador de responsabilidades por acción' : 'Responsabilidades por acción administrativa'"></h2>
                        <p class="small text-body-secondary mb-0">
                            <span x-show="!draftMode">Cada acción administrativa define quién puede ejecutarla mediante regla general y, cuando se requiera, reglas específicas por tipo de incidencia.</span>
                            <span x-show="draftMode">Configura las cinco acciones generales antes de revisar y publicar. Tus cambios permanecen en borrador local hasta confirmar la publicación.</span>
                        </p>
                    </div>
                    <template x-if="draftMode">
                        <span class="badge rounded-pill bg-primary-subtle text-primary border border-primary-subtle px-3 py-2">
                            <span x-text="configuredActionsCount() + ' / 5 acciones listas'"></span>
                        </span>
                    </template>
                </div>

                <template x-if="workspaceState === 'load_error'">
                    <div class="border rounded p-4 text-center bg-body-tertiary">
                        <i class="ti ti-database-off fs-1 text-warning d-block mb-2" aria-hidden="true"></i>
                        <p class="fw-semibold mb-1">Información de responsabilidades no disponible</p>
                        <p class="small text-body-secondary mb-0">No se muestran contadores ni reglas supuestas mientras la consulta no pueda confirmarse.</p>
                    </div>
                </template>

                <div class="table-responsive" style="overflow-y: clip;" x-show="workspaceState !== 'load_error'">
                    <table class="table table-bordered align-middle mb-0 resp-table" data-portal-table-selection="false">
                        <caption class="visually-hidden">Responsabilidades por acción administrativa de incidencias</caption>
                        <thead class="table-light">
                            <tr>
                                <th scope="col" style="min-width: 190px;">Acción administrativa</th>
                                <th scope="col" style="min-width: 160px;">Modo de asignación</th>
                                <th scope="col" style="min-width: 260px;">Responsables asignados</th>
                                <th scope="col" style="min-width: 210px;">Reglas específicas</th>
                                <th scope="col" class="text-end" style="width: 145px;">Acciones</th>
                            </tr>
                        </thead>
                        <tbody>
                            <template x-for="row in displayedActionRows()" :key="row.action">
                                <tr :class="draftMode ? 'resp-row-draft' : ''">
                                    <th scope="row" class="fw-semibold">
                                        <div x-text="row.label"></div>
                                        <div class="small fw-normal text-body-secondary" x-text="row.description"></div>
                                    </th>
                                    <td>
                                        <template x-if="row.general">
                                            <div>
                                                <span class="badge rounded-pill bg-primary-subtle text-primary border border-primary-subtle fw-semibold"
                                                      x-text="row.general.mode_label"></span>
                                                <template x-if="row.general.mode === 'POSITION_AND_USER'">
                                                    <div class="small text-body-secondary mt-1">Exige puesto y persona simultáneamente.</div>
                                                </template>
                                            </div>
                                        </template>
                                        <template x-if="!row.general">
                                            <span class="badge rounded-pill bg-secondary-subtle text-secondary fw-semibold"
                                                  x-text="workspaceState === 'legacy_model' && !draftMode ? 'General' : 'Pendiente'"></span>
                                        </template>
                                    </td>
                                    <td>
                                        <template x-if="row.general">
                                            <div>
                                                <template x-if="row.general.positions.length > 0">
                                                    <div class="mb-1">
                                                        <span class="small text-body-secondary d-block mb-1">Puestos:</span>
                                                        <div class="resp-chip-list">
                                                            <template x-for="pos in row.general.positions" :key="'p-' + row.action + '-' + pos.id">
                                                                <span class="badge bg-body-tertiary text-body border fw-normal" x-text="pos.name"></span>
                                                            </template>
                                                        </div>
                                                    </div>
                                                </template>
                                                <template x-if="row.general.users.length > 0">
                                                    <div>
                                                        <span class="small text-body-secondary d-block mb-1">Personas:</span>
                                                        <div class="resp-chip-list">
                                                            <template x-for="usr in row.general.users" :key="'u-' + row.action + '-' + usr.id">
                                                                <span class="badge bg-info-subtle text-body border border-info-subtle fw-normal"
                                                                      x-text="usr.position_name ? (usr.name + ' · ' + usr.position_name) : usr.name"></span>
                                                            </template>
                                                        </div>
                                                    </div>
                                                </template>
                                                <template x-if="row.general.has_substitutes">
                                                    <div class="small text-body-secondary mt-1">
                                                        <i class="ti ti-users me-1" aria-hidden="true"></i>Incluye cobertura alterna.
                                                    </div>
                                                </template>
                                            </div>
                                        </template>
                                        <template x-if="!row.general">
                                            <span class="small text-body-secondary"
                                                  x-text="draftMode ? 'Haz clic en «Configurar» para elegir puestos o personas.' : (workspaceState === 'legacy_model' ? 'Configuración general' : 'Sin responsable asignado.')"></span>
                                        </template>
                                    </td>
                                    <td>
                                        <template x-if="row.specific_rules.length > 0">
                                            <div class="d-flex flex-column gap-1">
                                                <template x-for="spec in row.specific_rules" :key="'sp-' + row.action + '-' + spec.incidence_type">
                                                    <div class="small border rounded px-2 py-1 bg-body-tertiary">
                                                        <div class="d-flex align-items-center justify-content-between gap-1">
                                                            <strong x-text="spec.incidence_type_label"></strong>
                                                            <span class="badge"
                                                                  :class="spec.valid ? 'bg-primary-subtle text-primary' : 'bg-danger-subtle text-danger'"
                                                                  x-text="spec.valid ? spec.mode_label : 'Inválida (sin respaldo)'"></span>
                                                        </div>
                                                        <div class="text-body-secondary" x-text="formatRuleSummaryInline(spec)"></div>
                                                    </div>
                                                </template>
                                            </div>
                                        </template>
                                        <template x-if="row.specific_rules.length === 0">
                                            <span class="small text-body-secondary">—</span>
                                        </template>
                                    </td>
                                    <td class="text-end">
                                        <template x-if="draftMode && canConfigure">
                                            <button type="button"
                                                    class="btn btn-sm"
                                                    :class="row.general ? 'btn-outline-primary' : 'btn-primary'"
                                                    @click="openRuleModal(row.action)">
                                                <i class="ti ti-adjustments-horizontal me-1" aria-hidden="true"></i>
                                                <span x-text="row.general ? 'Editar' : 'Configurar'"></span>
                                            </button>
                                        </template>
                                        <template x-if="!draftMode">
                                            <span class="small text-body-secondary" x-text="row.general ? 'Solo lectura' : '—'"></span>
                                        </template>
                                    </td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>

                <!-- Detalles adicionales bajo demanda -->
                <details class="mt-3 border rounded-3 bg-body-tertiary px-3 py-2 small">
                    <summary class="fw-semibold text-body cursor-pointer">
                        <i class="ti ti-info-circle text-primary me-1" aria-hidden="true"></i>Consideraciones sobre reglas específicas y permisos
                    </summary>
                    <ul class="mb-0 mt-2 ps-3 text-body-secondary">
                        <li class="mb-1">Las reglas específicas aplican solo al tipo de incidencia indicado; si quedan sin efecto, no se regresa automáticamente a la regla general.</li>
                        <li>Asignar un puesto o persona aquí no otorga permisos adicionales; cada responsable debe mantener vigente su permiso operativo y alcance en la localidad.</li>
                    </ul>
                </details>
            </div>

            <!-- Pestaña 2: Políticas de autorización (solo lectura) -->
            <div id="tab-pane-policies"
                 role="tabpanel"
                 aria-labelledby="tab-btn-policies"
                 x-show="activeTab === 'policies'"
                 x-cloak>

                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                    <div>
                        <h2 class="h6 fw-semibold mb-1">Políticas vigentes de autorización de incidencias</h2>
                        <p class="small text-body-secondary mb-0" x-text="policies.message || 'Consulta informativa de solo lectura.'"></p>
                    </div>
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <span class="badge rounded-pill bg-light text-body border" x-text="policies.version_label"></span>
                        <span class="small text-body-secondary" x-show="policies.effective_from && policies.effective_from !== '—'">
                            Vigente desde: <strong x-text="policies.effective_from"></strong>
                        </span>
                        <a href="<?= $esc($configurationUrl) ?>#reglas-asistencia" class="btn btn-sm btn-outline-primary fw-semibold">
                            <i class="ti ti-external-link me-1" aria-hidden="true"></i>Ir a Reglas de asistencia
                        </a>
                    </div>
                </div>

                <template x-if="policies.status === 'unavailable'">
                    <div class="alert alert-warning mb-0" role="status" x-text="policies.message || 'No fue posible consultar las políticas vigentes de autorización de incidencias.'"></div>
                </template>

                <template x-if="policies.status === 'permission_denied'">
                    <div class="alert alert-info mb-0" role="status" x-text="policies.message || 'No cuentas con permiso para consultar estas políticas.'"></div>
                </template>

                <template x-if="policies.status === 'ready' || policies.status === 'not_configured'">
                    <div class="table-responsive" style="overflow-y: clip;">
                        <table class="table table-bordered align-middle mb-0 resp-table" data-portal-table-selection="false">
                            <caption class="visually-hidden">Políticas de autorización y separación de responsabilidades por tipo de incidencia</caption>
                            <thead class="table-light">
                                <tr>
                                    <th scope="col">Tipo de incidencia</th>
                                    <th scope="col">Flujo de autorización</th>
                                    <th scope="col">Separación de responsabilidades</th>
                                </tr>
                            </thead>
                            <tbody>
                                <template x-for="pol in policies.items" :key="pol.incidence_type">
                                    <tr>
                                        <th scope="row" class="fw-semibold" x-text="pol.label"></th>
                                        <td>
                                            <span class="badge rounded-pill fw-semibold"
                                                  :class="pol.requires_authorization === true ? 'bg-warning-subtle text-warning border border-warning-subtle' : (pol.requires_authorization === false ? 'bg-success-subtle text-success border border-success-subtle' : 'bg-secondary-subtle text-secondary')"
                                                  x-text="pol.authorization_label"></span>
                                        </td>
                                        <td class="small text-body-secondary" x-text="pol.separation_label"></td>
                                    </tr>
                                </template>
                            </tbody>
                        </table>
                    </div>
                </template>
            </div>

            <!-- Pestaña 3: Historial de versiones (solo lectura) -->
            <div id="tab-pane-history"
                 role="tabpanel"
                 aria-labelledby="tab-btn-history"
                 x-show="activeTab === 'history'"
                 x-cloak>

                <div class="mb-3">
                    <h2 class="h6 fw-semibold mb-1">Historial de configuraciones publicadas</h2>
                    <p class="small text-body-secondary mb-0">Consulta de versiones publicadas anteriormente.</p>
                </div>

                <template x-if="history.status === 'unavailable'">
                    <div class="alert alert-warning mb-0" role="status" x-text="history.message"></div>
                </template>

                <template x-if="history.status === 'empty'">
                    <div class="border rounded p-4 text-center bg-body-tertiary">
                        <i class="ti ti-history-off fs-1 text-body-secondary d-block mb-2" aria-hidden="true"></i>
                        <p class="fw-semibold mb-1">Sin versiones publicadas</p>
                        <p class="small text-body-secondary mb-0" x-text="history.message"></p>
                    </div>
                </template>

                <template x-if="history.status === 'ready'">
                    <div class="table-responsive" style="overflow-y: clip;">
                        <table class="table table-bordered align-middle mb-0 resp-table" data-portal-table-selection="false">
                            <caption class="visually-hidden">Historial de versiones publicadas de responsabilidades administrativas</caption>
                            <thead class="table-light">
                                <tr>
                                    <th scope="col" style="width: 95px;">Versión</th>
                                    <th scope="col">Publicación</th>
                                    <th scope="col">Responsable</th>
                                    <th scope="col">Vigencia</th>
                                    <th scope="col">Estado</th>
                                    <th scope="col">Resumen de cambios</th>
                                    <th scope="col" class="text-end" style="width: 115px;">Detalle</th>
                                </tr>
                            </thead>
                            <tbody>
                                <template x-for="item in history.items" :key="'hist-' + item.version">
                                    <tr>
                                        <th scope="row" class="fw-semibold" x-text="'v' + item.version"></th>
                                        <td class="small text-nowrap" x-text="item.published_at_local"></td>
                                        <td class="small">
                                            <div class="fw-semibold" x-text="item.actor_name"></div>
                                            <div class="text-body-secondary" x-show="item.actor_position" x-text="item.actor_position"></div>
                                        </td>
                                        <td class="small">
                                            <div><span class="text-body-secondary">Desde:</span> <span x-text="item.effective_from_local"></span></div>
                                            <div><span class="text-body-secondary">Hasta:</span> <span x-text="item.effective_until_local"></span></div>
                                        </td>
                                        <td>
                                            <span class="badge rounded-pill fw-semibold"
                                                  :class="badgeClass(item.status_variant)"
                                                  x-text="item.status_label"></span>
                                        </td>
                                        <td class="small">
                                            <div x-text="item.change_summary"></div>
                                            <div class="text-body-secondary mt-1" x-show="item.reason" x-text="'Motivo: ' + item.reason"></div>
                                        </td>
                                        <td class="text-end">
                                            <button type="button"
                                                    class="btn btn-sm btn-outline-primary fw-semibold"
                                                    @click="openHistoryDetail(item)">
                                                <i class="ti ti-eye me-1" aria-hidden="true"></i>Ver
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
    </section>

    <!-- MODAL 1: Edición de regla general y reglas específicas por acción (Modernize scrollable modal) -->
    <div class="modal fade" id="resp-rule-modal" tabindex="-1" aria-labelledby="resp-rule-modal-title" aria-hidden="true">
        <div class="modal-dialog modal-dialog-scrollable modal-lg">
            <form class="modal-content" @submit.prevent="saveRuleModal()">
                <div class="modal-header modal-colored-header bg-primary text-white">
                    <div>
                        <h2 class="modal-title h5 text-white mb-0" id="resp-rule-modal-title" x-text="'Configurar: ' + (ruleEditor.actionLabel || '')"></h2>
                        <div class="small text-white-50" x-text="ruleEditor.actionDescription"></div>
                    </div>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
                </div>

                <div class="modal-body">
                    <template x-if="ruleEditor.error !== ''">
                        <div class="alert alert-danger py-2 small" role="alert" x-text="ruleEditor.error"></div>
                    </template>

                    <!-- Regla general -->
                    <div class="mb-4">
                        <h3 class="h6 fw-semibold mb-2">Regla general (aplica a todos los tipos de incidencia)</h3>

                        <div class="mb-3">
                            <label class="form-label fw-semibold small" for="resp-general-mode">Modo de asignación</label>
                            <select id="resp-general-mode" class="form-select form-select-sm" x-model="ruleEditor.general.mode">
                                <template x-for="m in catalogs.modes" :key="m.key">
                                    <option :value="m.key" x-text="m.label"></option>
                                </template>
                            </select>
                            <div class="form-text" x-text="modeDescription(ruleEditor.general.mode)"></div>
                        </div>

                        <template x-if="ruleEditor.general.mode === 'POSITION_AND_USER'">
                            <div class="alert alert-info py-2 small mb-3" role="note">
                                <i class="ti ti-info-circle me-1" aria-hidden="true"></i>
                                <strong>Condición conjunta:</strong> quien ejecute esta acción deberá estar en la lista de personas seleccionadas y, además, ocupar alguno de los puestos marcados.
                            </div>
                        </template>

                        <!-- Selector de puestos -->
                        <div class="mb-3" x-show="ruleEditor.general.mode === 'POSITION' || ruleEditor.general.mode === 'POSITION_AND_USER'">
                            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-1">
                                <label class="form-label fw-semibold small mb-0" for="resp-pos-filter">Puestos autorizados</label>
                                <span class="badge bg-primary-subtle text-primary" x-text="ruleEditor.general.position_ids.length + ' seleccionado(s)'"></span>
                            </div>
                            <input type="search"
                                   id="resp-pos-filter"
                                   class="form-control form-control-sm mb-2"
                                   placeholder="Buscar puesto por nombre..."
                                   x-model="ruleEditor.positionSearch">
                            <template x-if="filteredPositions(ruleEditor.positionSearch).length === 0">
                                <div class="alert alert-warning py-2 small mb-0">No hay puestos activos que coincidan con la búsqueda.</div>
                            </template>
                            <div class="resp-picker-list" x-show="filteredPositions(ruleEditor.positionSearch).length > 0">
                                <template x-for="pos in filteredPositions(ruleEditor.positionSearch)" :key="'ed-pos-' + pos.id">
                                    <label class="resp-picker-item" :class="hasId(ruleEditor.general.position_ids, pos.id) ? 'is-selected' : ''">
                                        <input type="checkbox"
                                               class="form-check-input mt-1 flex-shrink-0"
                                               :checked="hasId(ruleEditor.general.position_ids, pos.id)"
                                               @change="toggleId(ruleEditor.general.position_ids, pos.id)">
                                        <span class="small fw-medium" x-text="pos.name"></span>
                                    </label>
                                </template>
                            </div>
                        </div>

                        <!-- Selector de personas -->
                        <div class="mb-2" x-show="ruleEditor.general.mode === 'USER' || ruleEditor.general.mode === 'POSITION_AND_USER'">
                            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-1">
                                <label class="form-label fw-semibold small mb-0" for="resp-usr-filter">Personas elegibles en la localidad</label>
                                <span class="badge bg-primary-subtle text-primary" x-text="ruleEditor.general.user_ids.length + ' seleccionada(s)'"></span>
                            </div>
                            <input type="search"
                                   id="resp-usr-filter"
                                   class="form-control form-control-sm mb-2"
                                   placeholder="Buscar persona por nombre o puesto..."
                                   x-model="ruleEditor.userSearch">
                            <template x-if="filteredUsers(ruleEditor.userSearch).length === 0">
                                <div class="alert alert-warning py-2 small mb-0">No hay usuarios activos elegibles en el alcance de esta localidad.</div>
                            </template>
                            <div class="resp-picker-list" x-show="filteredUsers(ruleEditor.userSearch).length > 0">
                                <template x-for="usr in filteredUsers(ruleEditor.userSearch)" :key="'ed-usr-' + usr.id">
                                    <label class="resp-picker-item" :class="hasId(ruleEditor.general.user_ids, usr.id) ? 'is-selected' : ''">
                                        <input type="checkbox"
                                               class="form-check-input mt-1 flex-shrink-0"
                                               :checked="hasId(ruleEditor.general.user_ids, usr.id)"
                                               @change="toggleId(ruleEditor.general.user_ids, usr.id)">
                                        <div class="flex-grow-1 min-w-0">
                                            <div class="small fw-medium" x-text="usr.name"></div>
                                            <div class="small text-body-secondary d-flex flex-wrap align-items-center gap-2">
                                                <span x-text="usr.position_name"></span>
                                                <span class="badge"
                                                      :class="usr.capabilities && usr.capabilities[ruleEditor.action] ? 'bg-success-subtle text-success' : 'bg-secondary-subtle text-secondary'"
                                                      x-text="usr.capabilities && usr.capabilities[ruleEditor.action] ? 'Capacidad vigente' : 'Sin capacidad activa'"></span>
                                            </div>
                                        </div>
                                    </label>
                                </template>
                            </div>
                            <div class="form-text">Puedes seleccionar más de una persona o puesto para contar con suplencia manual. No se activa ninguna sustitución automática.</div>
                        </div>
                    </div>

                    <hr>

                    <!-- Reglas específicas por tipo de incidencia -->
                    <div>
                        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
                            <div>
                                <h3 class="h6 fw-semibold mb-0">Reglas específicas por tipo de incidencia (opcional)</h3>
                                <div class="small text-body-secondary">Úsalas solo cuando un tipo de incidencia deba tener responsables distintos a la regla general.</div>
                            </div>
                            <button type="button"
                                    class="btn btn-sm btn-outline-primary"
                                    @click="addSpecificRuleRow()"
                                    :disabled="availableSpecificTypes().length === 0">
                                <i class="ti ti-plus me-1" aria-hidden="true"></i>Agregar regla específica
                            </button>
                        </div>

                        <template x-if="ruleEditor.specifics.length === 0">
                            <p class="small text-body-secondary mb-0">Sin reglas específicas. Todos los tipos de incidencia usarán la regla general.</p>
                        </template>

                        <div class="d-flex flex-column gap-3">
                            <template x-for="(spec, idx) in ruleEditor.specifics" :key="'spec-row-' + idx">
                                <div class="resp-specific-card p-3">
                                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
                                        <strong class="small">Regla específica #<span x-text="idx + 1"></span></strong>
                                        <button type="button" class="btn btn-sm btn-outline-danger py-0 px-2" @click="removeSpecificRuleRow(idx)">
                                            <i class="ti ti-trash me-1" aria-hidden="true"></i>Quitar
                                        </button>
                                    </div>

                                    <div class="row g-2 mb-2">
                                        <div class="col-12 col-md-6">
                                            <label class="form-label small fw-semibold mb-1" :for="'spec-type-' + idx">Tipo de incidencia</label>
                                            <select :id="'spec-type-' + idx" class="form-select form-select-sm" x-model="spec.incidence_type">
                                                <template x-for="t in catalogs.incidence_types" :key="'opt-t-' + idx + '-' + t.key">
                                                    <option :value="t.key"
                                                            :disabled="isTypeUsedByOtherSpecific(t.key, idx)"
                                                            x-text="t.label"></option>
                                                </template>
                                            </select>
                                        </div>
                                        <div class="col-12 col-md-6">
                                            <label class="form-label small fw-semibold mb-1" :for="'spec-mode-' + idx">Modo de asignación</label>
                                            <select :id="'spec-mode-' + idx" class="form-select form-select-sm" x-model="spec.mode">
                                                <template x-for="m in catalogs.modes" :key="'opt-m-' + idx + '-' + m.key">
                                                    <option :value="m.key" x-text="m.label"></option>
                                                </template>
                                            </select>
                                        </div>
                                    </div>

                                    <div class="mb-2" x-show="spec.mode === 'POSITION' || spec.mode === 'POSITION_AND_USER'">
                                        <span class="form-label small fw-semibold d-block mb-1">Puestos (<span x-text="spec.position_ids.length"></span>)</span>
                                        <div class="resp-picker-list">
                                            <template x-for="pos in catalogs.positions" :key="'sp-p-' + idx + '-' + pos.id">
                                                <label class="resp-picker-item" :class="hasId(spec.position_ids, pos.id) ? 'is-selected' : ''">
                                                    <input type="checkbox"
                                                           class="form-check-input mt-1 flex-shrink-0"
                                                           :checked="hasId(spec.position_ids, pos.id)"
                                                           @change="toggleId(spec.position_ids, pos.id)">
                                                    <span class="small" x-text="pos.name"></span>
                                                </label>
                                            </template>
                                        </div>
                                    </div>

                                    <div x-show="spec.mode === 'USER' || spec.mode === 'POSITION_AND_USER'">
                                        <span class="form-label small fw-semibold d-block mb-1">Personas (<span x-text="spec.user_ids.length"></span>)</span>
                                        <div class="resp-picker-list">
                                            <template x-for="usr in catalogs.users" :key="'sp-u-' + idx + '-' + usr.id">
                                                <label class="resp-picker-item" :class="hasId(spec.user_ids, usr.id) ? 'is-selected' : ''">
                                                    <input type="checkbox"
                                                           class="form-check-input mt-1 flex-shrink-0"
                                                           :checked="hasId(spec.user_ids, usr.id)"
                                                           @change="toggleId(spec.user_ids, usr.id)">
                                                    <span class="small" x-text="usr.name + ' · ' + usr.position_name"></span>
                                                </label>
                                            </template>
                                        </div>
                                    </div>
                                </div>
                            </template>
                        </div>
                    </div>
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn btn-light border text-body fw-semibold" data-bs-dismiss="modal">Cancelar</button>
                    <button type="submit" class="btn btn-primary fw-semibold">
                        <i class="ti ti-check me-1" aria-hidden="true"></i>Aplicar al borrador
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL 2: Revisión previa y publicación atómica (Modernize scrollable modal) -->
    <div class="modal fade" id="resp-review-modal" tabindex="-1" aria-labelledby="resp-review-modal-title" aria-hidden="true">
        <div class="modal-dialog modal-dialog-scrollable modal-lg">
            <form class="modal-content" @submit.prevent="confirmPublish()">
                <div class="modal-header modal-colored-header bg-primary text-white">
                    <div>
                        <h2 class="modal-title h5 text-white mb-0" id="resp-review-modal-title">Revisar y publicar responsabilidades</h2>
                        <div class="small text-white-50">Verifica vigencias, cambios y advertencias antes de confirmar la nueva versión.</div>
                    </div>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
                </div>

                <div class="modal-body">
                    <template x-if="review.error !== ''">
                        <div class="alert alert-danger py-2 small d-flex flex-wrap align-items-center justify-content-between gap-2" role="alert">
                            <span x-text="review.error"></span>
                            <template x-if="review.conflict">
                                <button type="button" class="btn btn-sm btn-outline-primary fw-semibold" @click="reloadWorkspace(true)">Recargar versión vigente</button>
                            </template>
                        </div>
                    </template>

                    <div class="row g-3 mb-3">
                        <div class="col-12 col-md-6">
                            <label class="form-label fw-semibold small" for="resp-effective-from">Vigente desde (hora local)</label>
                            <input type="datetime-local"
                                   id="resp-effective-from"
                                   class="form-control form-control-sm"
                                   x-model="review.effectiveFromLocal"
                                   @change="refreshServerPreview()"
                                   required>
                            <div class="form-text">Debe ser igual o posterior a la hora actual.</div>
                        </div>
                        <div class="col-12 col-md-6">
                            <label class="form-label fw-semibold small" for="resp-effective-until">Vigente hasta (opcional)</label>
                            <input type="datetime-local"
                                   id="resp-effective-until"
                                   class="form-control form-control-sm"
                                   x-model="review.effectiveUntilLocal"
                                   @change="refreshServerPreview()">
                            <div class="form-text">Déjalo vacío para mantener vigencia indefinida hasta la siguiente versión.</div>
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-semibold small" for="resp-publish-reason">Motivo administrativo de la publicación</label>
                            <textarea id="resp-publish-reason"
                                      class="form-control form-control-sm"
                                      rows="2"
                                      maxlength="500"
                                      placeholder="Describe brevemente el cambio administrativo o transición operativa..."
                                      x-model="review.reason"
                                      @blur="refreshServerPreview()"
                                      required></textarea>
                        </div>
                    </div>

                    <div class="d-flex align-items-center justify-content-between mb-2">
                        <h3 class="h6 fw-semibold mb-0">Revisión antes de publicar</h3>
                        <button type="button" class="btn btn-sm btn-outline-primary" @click="refreshServerPreview()" :disabled="review.loading">
                            <i class="ti ti-refresh me-1" aria-hidden="true"></i>Actualizar revisión
                        </button>
                    </div>

                    <template x-if="review.loading">
                        <div class="alert alert-light border py-2 small d-flex align-items-center gap-2" role="status">
                            <span class="spinner-border spinner-border-sm text-primary" aria-hidden="true"></span>
                            <span>Verificando reglas, vigencias y diferencias...</span>
                        </div>
                    </template>

                    <template x-if="!review.loading && review.preview">
                        <div>
                            <template x-if="review.preview.blockers && review.preview.blockers.length > 0">
                                <div class="alert alert-danger py-2 small" role="alert">
                                    <strong class="d-block mb-1">Corrige los siguientes puntos antes de publicar:</strong>
                                    <ul class="mb-0 ps-3">
                                        <template x-for="(b, bi) in review.preview.blockers" :key="'blk-' + bi">
                                            <li x-text="b"></li>
                                        </template>
                                    </ul>
                                </div>
                            </template>

                            <template x-if="review.preview.warnings && review.preview.warnings.length > 0">
                                <div class="alert alert-warning py-2 small" role="status">
                                    <strong class="d-block mb-1">Consideraciones importantes:</strong>
                                    <ul class="mb-0 ps-3">
                                        <template x-for="(w, wi) in review.preview.warnings" :key="'wrn-' + wi">
                                            <li x-text="w"></li>
                                        </template>
                                    </ul>
                                </div>
                            </template>

                            <div class="mb-3">
                                <div class="small fw-semibold mb-2">
                                    Diferencias respecto a la configuración previa
                                    <span class="badge bg-primary-subtle text-primary ms-1" x-text="'Versión destino: v' + review.preview.next_version"></span>
                                </div>
                                <template x-if="review.preview.diff && review.preview.diff.items && review.preview.diff.items.length > 0">
                                    <div class="table-responsive">
                                        <table class="table table-sm table-bordered align-middle mb-0 small" data-portal-table-selection="false">
                                            <thead class="table-light">
                                                <tr>
                                                    <th scope="col">Cambio</th>
                                                    <th scope="col">Acción y alcance</th>
                                                    <th scope="col">Antes</th>
                                                    <th scope="col">Después</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <template x-for="(ch, ci) in review.preview.diff.items" :key="'diff-' + ci">
                                                    <tr>
                                                        <td>
                                                            <span class="badge"
                                                                  :class="ch.kind === 'added' ? 'bg-success-subtle text-success' : (ch.kind === 'removed' ? 'bg-danger-subtle text-danger' : 'bg-warning-subtle text-warning')"
                                                                  x-text="ch.kind_label"></span>
                                                        </td>
                                                        <td>
                                                            <div class="fw-semibold" x-text="ch.action_label"></div>
                                                            <div class="text-body-secondary" x-text="ch.scope_label"></div>
                                                        </td>
                                                        <td class="text-body-secondary" x-text="ch.before"></td>
                                                        <td class="fw-medium" x-text="ch.after"></td>
                                                    </tr>
                                                </template>
                                            </tbody>
                                        </table>
                                    </div>
                                </template>
                                <template x-if="!review.preview.diff || !review.preview.diff.items || review.preview.diff.items.length === 0">
                                    <p class="small text-body-secondary mb-0">Sin cambios en las reglas respecto a la versión vigente (se publicará una nueva versión con la vigencia y motivo indicados).</p>
                                </template>
                            </div>
                        </div>
                    </template>
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn btn-light border text-body fw-semibold" data-bs-dismiss="modal" :disabled="submitting">Cancelar</button>
                    <button type="submit"
                            class="btn btn-primary fw-semibold"
                            :disabled="submitting || review.loading || !review.preview || !review.preview.can_publish">
                        <span class="spinner-border spinner-border-sm me-1" x-show="submitting" aria-hidden="true"></span>
                        <i class="ti ti-check me-1" x-show="!submitting" aria-hidden="true"></i>
                        Confirmar y publicar
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL 3: Detalle de solo lectura de versión histórica (Modernize scrollable modal) -->
    <div class="modal fade" id="resp-history-detail-modal" tabindex="-1" aria-labelledby="resp-history-modal-title" aria-hidden="true">
        <div class="modal-dialog modal-dialog-scrollable modal-lg">
            <div class="modal-content">
                <div class="modal-header modal-colored-header bg-primary text-white">
                    <div>
                        <h2 class="modal-title h5 text-white mb-0" id="resp-history-modal-title"
                            x-text="historyDetail ? ('Versión ' + historyDetail.version + ' · Detalle de solo lectura') : 'Detalle de versión'"></h2>
                        <div class="small text-white-50" x-text="historyDetail ? historyDetail.status_label : ''"></div>
                    </div>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
                </div>
                <div class="modal-body" x-show="historyDetail">
                    <div class="row g-2 mb-3 small border rounded p-3 bg-body-tertiary">
                        <div class="col-12 col-md-6">
                            <span class="text-body-secondary d-block">Responsable de publicación</span>
                            <strong x-text="historyDetail?.actor_name || '—'"></strong>
                            <span class="text-body-secondary" x-show="historyDetail?.actor_position" x-text="' · ' + historyDetail?.actor_position"></span>
                        </div>
                        <div class="col-12 col-md-6">
                            <span class="text-body-secondary d-block">Fecha de publicación</span>
                            <strong x-text="historyDetail?.published_at_local || '—'"></strong>
                        </div>
                        <div class="col-12 col-md-6">
                            <span class="text-body-secondary d-block">Vigente desde</span>
                            <strong x-text="historyDetail?.effective_from_local || '—'"></strong>
                        </div>
                        <div class="col-12 col-md-6">
                            <span class="text-body-secondary d-block">Vigente hasta</span>
                            <strong x-text="historyDetail?.effective_until_local || 'Sin vencimiento'"></strong>
                        </div>
                        <div class="col-12" x-show="historyDetail?.reason">
                            <span class="text-body-secondary d-block">Motivo registrado</span>
                            <span x-text="historyDetail?.reason"></span>
                        </div>
                    </div>

                    <div class="table-responsive">
                        <table class="table table-sm table-bordered align-middle mb-0 small" data-portal-table-selection="false">
                            <thead class="table-light">
                                <tr>
                                    <th scope="col">Acción</th>
                                    <th scope="col">Alcance</th>
                                    <th scope="col">Modo</th>
                                    <th scope="col">Responsables</th>
                                </tr>
                            </thead>
                            <tbody>
                                <template x-for="(r, ri) in (historyDetail?.rules || [])" :key="'hd-' + ri">
                                    <tr>
                                        <th scope="row" class="fw-semibold" x-text="r.action_label"></th>
                                        <td x-text="r.incidence_type_label"></td>
                                        <td x-text="r.mode_label"></td>
                                        <td x-text="formatRuleSummaryInline(r)"></td>
                                    </tr>
                                </template>
                            </tbody>
                        </table>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light border text-body fw-semibold" data-bs-dismiss="modal">Cerrar</button>
                </div>
            </div>
        </div>
    </div>
</div>
