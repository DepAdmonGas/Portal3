<?php
declare(strict_types=1);

$esc = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$validEmployeeNumber = static function (mixed $raw): ?string {
    if ($raw === null) return null;
    $trimmed = trim((string) $raw);
    return $trimmed !== '' && preg_match('/\A0+\z/', $trimmed) !== 1 ? $trimmed : null;
};
$workers = is_array($incidenceWorkers ?? null) ? $incidenceWorkers : [];
$categories = is_array($incidenceCategories ?? null) ? $incidenceCategories : [];
$createCategories = is_array($incidenceCreateCategories ?? null)
    ? array_diff_key($incidenceCreateCategories, ['OFFICIAL_MISSION' => true])
    : array_diff_key($categories, ['OFFICIAL_MISSION' => true]);
$feedback = is_array($incidenceFeedback ?? null) ? $incidenceFeedback : null;
$feedbackMessage = is_string($feedback['message'] ?? null) && trim($feedback['message']) !== ''
    ? trim($feedback['message'])
    : null;
$readErrorMessage = 'No fue posible consultar las incidencias. Intenta nuevamente.';
$formValues = is_array($incidenceFormValues ?? null) ? $incidenceFormValues : [];
$writerBlockMessage = match ((string) ($incidenceWriterBlockReason ?? '')) {
    'm06_writer_gate_closed' => 'El registro y modificación de incidencias no está habilitado para este entorno; no se guardó ningún cambio.',
    'schema_preflight_failed' => 'El servicio de incidencias no está disponible en este momento; no se guardó ningún cambio.',
    default => 'No se pudo confirmar la disponibilidad del servicio de incidencias; no se guardó ningún cambio.',
};
$lifecyclePermissions = is_array($incidenceLifecyclePermissions ?? null) ? $incidenceLifecyclePermissions : [];
$canReviseIncidences = ($incidenceCanRevise ?? false) === true;
$m06WriterReady = ($incidenceWriterReady ?? false) === true;
$canManageIncidences = ($incidenceCanCreate ?? false) === true || $canReviseIncidences || in_array(true, $lifecyclePermissions, true);
$individualIncidenceContext = ($incidencePathWorkerId ?? null) !== null && is_string($incidencePathDate ?? null) && $incidencePathDate !== '';
$individualDateDisplay = is_string($incidencePathDateDisplay ?? null) && trim($incidencePathDateDisplay) !== ''
    ? $incidencePathDateDisplay
    : ($incidencePathDate ?? '');
$incidenceDataUrl = '/departamento-operativo/recursos-humanos/checador/incidencias/data';
?>
<link rel="stylesheet" href="/assets/css/departamento-operativo/2-recursos-humanos/checador-incidences-select2.css?v=20261216-1">
<div id="container" class="checador-incidences-root mt-3 mb-5" data-portal-table-selection="false">
    <section class="card mb-4" aria-labelledby="incidence-workspace-heading">
        <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
            <div>
                <h4 class="card-title mb-0" id="incidence-workspace-heading">Listado de incidencias</h4>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <?php if ($individualIncidenceContext): ?>
                    <form class="m-0" method="post" action="<?= $esc($incidenceAttendanceHref ?? '/departamento-operativo/recursos-humanos/checador/asistencia') ?>"><input type="hidden" name="_csrf_token" value="<?= $esc(\App\Core\CsrfToken::token()) ?>"><input type="hidden" name="workplace_id" value="<?= (int) ($selectedWorkplaceId ?? 0) ?>"><input type="hidden" name="worker_id" value="<?= (int) ($incidencePathWorkerId ?? 0) ?>"><input type="hidden" name="date" value="<?= $esc($incidencePathDate ?? '') ?>"><button class="btn btn-outline-secondary btn-sm d-inline-flex align-items-center" type="submit"><i class="ti ti-arrow-left me-1" aria-hidden="true"></i>Volver a Asistencia del día</button></form>
                <?php else: ?>
                    <a href="/departamento-operativo/recursos-humanos/checador" class="btn btn-outline-secondary btn-sm d-inline-flex align-items-center">
                        <i class="ti ti-arrow-left me-1" aria-hidden="true"></i>Volver a Checador
                    </a>
                <?php endif; ?>
                <button type="button" class="btn btn-sm bg-primary-subtle text-primary d-inline-flex align-items-center" data-bs-toggle="modal" data-bs-target="#m06-incidence-search-modal"><i class="ti ti-search me-1" aria-hidden="true"></i>Buscar incidencias</button>
                <?php if (($incidenceCanCreate ?? false) === true): ?>
                    <button type="button" class="btn btn-sm btn-primary d-inline-flex align-items-center" data-bs-toggle="modal" data-bs-target="#m06-incidence-create-modal"><i class="ti ti-plus me-1" aria-hidden="true"></i>Nueva incidencia</button>
                <?php endif; ?>
            </div>
        </div>
        <div class="card-body">
            <?php if ($individualIncidenceContext): ?>
                <div class="bg-body-tertiary border rounded-3 py-2 px-3 mb-3 d-flex flex-wrap align-items-center justify-content-between gap-3" aria-label="Persona y fecha consultadas">
                    <div class="d-flex flex-wrap align-items-center gap-3 small">
                        <div>
                            <span class="text-body-secondary">Nombre completo:</span>
                            <strong class="ms-1"><?= $esc(trim((string) ($incidencePathWorkerName ?? '')) ?: 'Nombre no disponible') ?></strong>
                        </div>
                        <span class="text-body-tertiary d-none d-sm-inline" aria-hidden="true">|</span>
                        <div>
                            <span class="text-body-secondary">Fecha laboral:</span>
                            <strong class="ms-1"><?= $esc($individualDateDisplay) ?></strong>
                        </div>
                    </div>
                    <span class="badge rounded-pill bg-primary text-white">Consulta individual</span>
                </div>
            <?php endif; ?>
            <?php if (!$m06WriterReady && $canManageIncidences): ?><div class="alert alert-warning text-body d-flex align-items-start gap-2" role="status"><i class="ti ti-lock mt-1" aria-hidden="true"></i><span><?= $esc($writerBlockMessage) ?></span></div><?php endif; ?>
            <?php if ($feedbackMessage !== null): ?>
                <?php $feedbackSuccess = ($feedback['type'] ?? '') === 'success'; ?>
                <div class="alert alert-<?= $feedbackSuccess ? 'success' : 'warning' ?> text-body d-flex align-items-start gap-2" role="status">
                    <i class="ti <?= $feedbackSuccess ? 'ti-circle-check' : 'ti-alert-triangle' ?> mt-1" aria-hidden="true"></i>
                    <?= $esc($feedbackMessage) ?>
                </div>
            <?php endif; ?>
            <div class="alert d-none" role="status" aria-live="polite" data-m06-operation-feedback></div>

            <?php if (($incidenceState ?? '') === 'denied'): ?>
                <div class="alert alert-danger text-body d-flex align-items-start gap-2" role="alert"><i class="ti ti-lock mt-1" aria-hidden="true"></i><span>No tienes permiso efectivo para consultar incidencias en esta estación.</span></div>
            <?php elseif (($incidenceState ?? '') !== 'ready'): ?>
                <div class="alert alert-warning text-body d-flex align-items-start gap-2" role="alert"><i class="ti ti-alert-triangle mt-1" aria-hidden="true"></i><span><?= $esc($readErrorMessage) ?></span></div>
            <?php else: ?>
                <?php if (($incidenceCanCreate ?? false) === true): ?>
                    <p class="small text-body-secondary">Según el tipo de incidencia y las reglas vigentes de la estación, el registro puede quedar pendiente de autorización o activarse de manera directa. El registro no genera faltas ni modifica marcaciones.</p>
                <?php endif; ?>
                <div class="text-body-secondary text-center py-3 mb-3" role="status" data-m06-list-state>Cargando incidencias…</div>
                <div class="datatables d-none" data-m06-datatables-container hidden><div class="table-responsive overflow-x-auto overflow-y-hidden" data-m06-table-wrapper>
                    <table id="m06-incidences-table" class="table table-sm table-striped table-bordered table-hover align-middle w-100 portal-table" style="font-size: .82rem;"
                           data-portal-table-selection="false"
                           data-checador-m06-incidences
                           data-m06-workplace-id="<?= (int) ($selectedWorkplaceId ?? 0) ?>"
                           data-m06-initial-worker="<?= (int) (($incidenceInitialFilters['worker_id'] ?? null) ?? 0) ?>"
                           data-m06-initial-date="<?= $esc($incidencePathDate ?? '') ?>"
                           data-m06-initial-category="<?= $esc($incidenceInitialFilters['category'] ?? '') ?>"
                           data-m06-initial-status="<?= $esc($incidenceInitialFilters['status'] ?? '') ?>"
                           data-m06-initial-start="<?= $esc($incidenceInitialFilters['start_date'] ?? '') ?>"
                           data-m06-initial-end="<?= $esc($incidenceInitialFilters['end_date'] ?? '') ?>"
                           data-m06-initial-search="<?= $esc($incidenceInitialFilters['search'] ?? '') ?>"
                           data-m06-initial-page="<?= (int) ($incidenceInitialFilters['page'] ?? 1) ?>"
                           data-m06-initial-length="<?= (int) ($incidenceInitialFilters['per_page'] ?? 25) ?>"
                           data-m06-context-token="<?= $esc($incidenceContextToken ?? '') ?>"
                           data-m06-workplace-name="<?= $esc($selectedWorkplaceName ?? 'Estación') ?>"
                           data-m06-can-revise="<?= $canReviseIncidences ? '1' : '0' ?>"
                           data-m06-can-resolve="<?= !empty($lifecyclePermissions['resolve']) ? '1' : '0' ?>"
                           data-m06-can-authorize="<?= !empty($lifecyclePermissions['authorize']) ? '1' : '0' ?>"
                           data-m06-can-reject="<?= !empty($lifecyclePermissions['reject']) ? '1' : '0' ?>"
                           data-m06-can-revoke="<?= !empty($lifecyclePermissions['revoke']) ? '1' : '0' ?>"
                           data-m06-data-url="<?= $esc($incidenceDataUrl) ?>">
                        <caption class="visually-hidden">Incidencias administrativas de <?= $esc($selectedWorkplaceName ?? 'la estación seleccionada') ?></caption>
                        <thead><tr>
                            <th scope="col">Trabajador / número de empleado</th><th scope="col">Estación</th>
                            <th scope="col">Tipo</th><th scope="col">Periodo</th><th scope="col">Motivo</th>
                            <th scope="col">Estado</th><th scope="col">Fecha de registro</th>
                            <th scope="col" class="text-center"><span class="visually-hidden">Acciones</span><i class="ti ti-dots-vertical" aria-hidden="true"></i></th>
                        </tr></thead><tbody></tbody>
                    </table>
                </div></div>
                <div class="modal fade" id="m06-incidence-detail-modal" tabindex="-1" aria-labelledby="m06-incidence-detail-title" aria-hidden="true">
                    <div class="modal-dialog modal-dialog-scrollable modal-lg"><div class="modal-content">
                        <div class="modal-header modal-colored-header bg-primary text-white">
                            <h3 class="modal-title text-white h5" id="m06-incidence-detail-title"><i class="ti ti-file-description me-1" aria-hidden="true"></i><span data-m06-detail-heading>Detalle de incidencia</span></h3>
                            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
                        </div>
                        <div class="modal-body">
                            <ul class="nav nav-tabs mb-3" role="tablist">
                                <li class="nav-item" role="presentation"><button class="nav-link active" id="m06-incidence-detail-tab" data-bs-toggle="tab" data-bs-target="#m06-incidence-detail-pane" type="button" role="tab" aria-controls="m06-incidence-detail-pane" aria-selected="true"><i class="ti ti-eye me-1" aria-hidden="true"></i>Detalle</button></li>
                                <li class="nav-item" role="presentation"><button class="nav-link" id="m06-incidence-history-tab" data-bs-toggle="tab" data-bs-target="#m06-incidence-history-pane" type="button" role="tab" aria-controls="m06-incidence-history-pane" aria-selected="false"><i class="ti ti-history me-1" aria-hidden="true"></i>Historial (<span data-m06-history-count>0</span>)</button></li>
                            </ul>
                            <div class="tab-content">
                                <div class="tab-pane fade show active" id="m06-incidence-detail-pane" role="tabpanel" aria-labelledby="m06-incidence-detail-tab" tabindex="0">
                                    <div class="border rounded p-3 mb-3">
                                        <h4 class="h6 fw-semibold text-primary mb-2">Identificación</h4>
                                        <dl class="row mb-0 small">
                                            <dt class="col-sm-4 text-body-secondary">Trabajador</dt><dd class="col-sm-8 fw-semibold" data-m06-detail-worker>No disponible</dd>
                                            <dt class="col-sm-4 text-body-secondary" data-m06-detail-employee-row hidden>Número de empleado</dt><dd class="col-sm-8" data-m06-detail-employee data-m06-detail-employee-row hidden></dd>
                                            <dt class="col-sm-4 text-body-secondary">Estación</dt><dd class="col-sm-8" data-m06-detail-workplace>No disponible</dd>
                                            <dt class="col-sm-4 text-body-secondary">Tipo de incidencia</dt><dd class="col-sm-8" data-m06-detail-category>No disponible</dd>
                                            <dt class="col-sm-4 text-body-secondary">Fecha o periodo</dt><dd class="col-sm-8" data-m06-detail-period>No disponible</dd>
                                            <dt class="col-sm-4 text-body-secondary mb-0">Estado actual</dt><dd class="col-sm-8 mb-0" data-m06-detail-status>No disponible</dd>
                                        </dl>
                                    </div>
                                    <div class="border rounded p-3 mb-3">
                                        <h4 class="h6 fw-semibold text-primary mb-2">Información de la incidencia</h4>
                                        <dl class="row mb-0 small">
                                            <dt class="col-sm-4 text-body-secondary">Motivo original</dt><dd class="col-sm-8 text-break" data-m06-detail-reason>No disponible</dd>
                                            <dt class="col-sm-4 text-body-secondary" data-m06-detail-evidence-row hidden>Evidencia</dt><dd class="col-sm-8 text-break" data-m06-detail-evidence data-m06-detail-evidence-row hidden></dd>
                                            <dt class="col-sm-4 text-body-secondary" data-m06-detail-requires-auth-row hidden>Requiere autorización</dt><dd class="col-sm-8" data-m06-detail-requires-auth data-m06-detail-requires-auth-row hidden></dd>
                                            <dt class="col-sm-4 text-body-secondary mb-0">Situación administrativa</dt><dd class="col-sm-8 mb-0" data-m06-detail-situation>No disponible</dd>
                                        </dl>
                                    </div>
                                    <div class="border rounded p-3">
                                        <h4 class="h6 fw-semibold text-primary mb-2">Registro y decisión</h4>
                                        <dl class="row mb-0 small">
                                            <dt class="col-sm-4 text-body-secondary">Registrada por</dt><dd class="col-sm-8" data-m06-detail-registered-by>No disponible</dd>
                                            <dt class="col-sm-4 text-body-secondary">Fecha y hora de registro</dt><dd class="col-sm-8" data-m06-detail-created>No disponible</dd>
                                            <dt class="col-sm-4 text-body-secondary" data-m06-detail-authorized-row hidden>Autorizada por</dt><dd class="col-sm-8" data-m06-detail-authorized-by data-m06-detail-authorized-row hidden></dd>
                                            <dt class="col-sm-4 text-body-secondary" data-m06-detail-authorized-at-row hidden>Fecha de autorización</dt><dd class="col-sm-8" data-m06-detail-authorized-at data-m06-detail-authorized-at-row hidden></dd>
                                            <dt class="col-sm-4 text-body-secondary" data-m06-detail-decision-row hidden><span data-m06-detail-decision-label>Decisión registrada por</span></dt><dd class="col-sm-8" data-m06-detail-decision-by data-m06-detail-decision-row hidden></dd>
                                            <dt class="col-sm-4 text-body-secondary" data-m06-detail-decision-at-row hidden>Fecha de la decisión</dt><dd class="col-sm-8" data-m06-detail-decision-at data-m06-detail-decision-at-row hidden></dd>
                                            <dt class="col-sm-4 text-body-secondary mb-0" data-m06-detail-decision-reason-row hidden>Motivo de la decisión</dt><dd class="col-sm-8 text-break mb-0" data-m06-detail-decision-reason data-m06-detail-decision-reason-row hidden></dd>
                                        </dl>
                                    </div>
                                    <div class="border rounded-3 bg-body-tertiary p-3 mt-3 d-flex flex-wrap align-items-center justify-content-between gap-2" data-m06-detail-reference-box hidden>
                                        <div class="small">
                                            <div class="text-body-secondary">Referencia de incidencia</div>
                                            <code class="text-body text-break user-select-all" data-m06-detail-reference></code>
                                        </div>
                                        <button type="button" class="btn btn-outline-primary btn-sm fw-semibold" data-m06-copy-reference aria-label="Copiar referencia de incidencia"><i class="ti ti-copy me-1" aria-hidden="true"></i>Copiar</button>
                                    </div>
                                </div>
                                <div class="tab-pane fade" id="m06-incidence-history-pane" role="tabpanel" aria-labelledby="m06-incidence-history-tab" tabindex="0">
                                    <div class="border rounded-3 bg-body-tertiary p-3 mb-3 d-flex flex-wrap align-items-center justify-content-between gap-2" data-m06-history-reference-box hidden>
                                        <div class="small">
                                            <div class="text-body-secondary">Referencia de incidencia</div>
                                            <code class="text-body text-break user-select-all" data-m06-history-reference></code>
                                        </div>
                                        <button type="button" class="btn btn-outline-primary btn-sm fw-semibold" data-m06-copy-reference aria-label="Copiar referencia de incidencia"><i class="ti ti-copy me-1" aria-hidden="true"></i>Copiar</button>
                                    </div>
                                    <p class="text-body-secondary mb-0" data-m06-history-empty>No hay eventos registrados en el historial de esta incidencia.</p>
                                    <ol class="list-group list-group-flush" data-m06-history-list></ol>
                                </div>
                            </div>
                        </div>
                        <div class="modal-footer justify-content-end">
                            <button type="button" class="btn bg-danger-subtle text-danger" data-bs-dismiss="modal"><i class="ti ti-x me-1" aria-hidden="true"></i>Cerrar</button>
                        </div>
                    </div></div>
                </div>
            <?php endif; ?>
        </div>
    </section>
</div>

<?php if ($canReviseIncidences || in_array(true, $lifecyclePermissions, true)): ?>
<div class="modal fade" id="m06-incidence-action-modal" tabindex="-1" aria-labelledby="m06-incidence-action-title" aria-hidden="true" data-m06-action-modal data-m06-writer-ready="<?= $m06WriterReady ? '1' : '0' ?>">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
        <form class="modal-content d-flex flex-column overflow-hidden mh-100" method="post" action="" data-m06-action-form>
            <div class="modal-header modal-colored-header bg-primary text-white flex-shrink-0"><h2 class="modal-title text-white h5" id="m06-incidence-action-title"><i class="ti ti-edit me-1" aria-hidden="true"></i><span data-m06-action-title>Administrar incidencia</span></h2><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button></div>
            <div class="modal-body overflow-y-auto">
                <div class="row g-3">
                    <input type="hidden" name="_csrf_token" value="<?= $esc(\App\Core\CsrfToken::token()) ?>">
                    <input type="hidden" name="workplace_id" value="">
                    <input type="hidden" name="expected_current_revision" value="">
                    <input type="hidden" name="incidence_context_token" value="">
                    <div class="col-12" data-m06-action-summary-wrap hidden><div class="bg-body-tertiary text-body border rounded py-2 px-3 small" data-m06-action-summary></div></div>
                    <div class="col-12"><label class="form-label fw-semibold" for="m06-action-reason" data-m06-reason-label>Motivo</label><textarea class="form-control" id="m06-action-reason" name="reason" rows="3" maxlength="5000" data-m06-reason required></textarea></div>
                    <div class="col-12"><label class="form-label fw-semibold" for="m06-action-evidence">Referencia de evidencia (opcional)</label><input class="form-control" id="m06-action-evidence" name="evidence_reference" maxlength="100"></div>
                    <div class="col-12 col-md-6" data-m06-revision-date><label class="form-label fw-semibold" for="m06-action-start">Fecha de inicio</label><input class="form-control" type="date" id="m06-action-start" name="start_date"></div>
                    <div class="col-12 col-md-6" data-m06-revision-date><label class="form-label fw-semibold" for="m06-action-end">Fecha de término</label><input class="form-control" type="date" id="m06-action-end" name="end_date"></div>
                    <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" id="m06-confirm-action" name="confirm_action" value="1" required><label class="form-check-label" for="m06-confirm-action" data-m06-confirm-label>Confirmo esta acción sobre la incidencia.</label></div></div>
                </div>
            </div>
            <div class="modal-footer flex-shrink-0 justify-content-end">
                <button type="button" class="btn bg-danger-subtle text-danger" data-bs-dismiss="modal"><i class="ti ti-x me-1" aria-hidden="true"></i>Cancelar</button>
                <button type="submit" class="btn btn-primary fw-semibold" data-m06-action-submit <?= $m06WriterReady ? '' : 'disabled' ?>><i class="ti ti-check me-1" aria-hidden="true"></i><span data-m06-submit-label>Confirmar</span></button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<div class="modal fade" id="m06-incidence-search-modal" tabindex="-1" aria-labelledby="m06-incidence-search-title" aria-hidden="true" data-m06-select2-modal>
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form class="modal-content d-flex flex-column overflow-hidden mh-100" method="post" action="/departamento-operativo/recursos-humanos/checador/incidencias/data" data-m06-filter-form x-data="m06IncidenceFilters" @submit.prevent="buscar">
            <div class="modal-header modal-colored-header bg-primary text-white flex-shrink-0"><h2 class="modal-title text-white h5" id="m06-incidence-search-title"><i class="ti ti-search me-1" aria-hidden="true"></i>Buscar incidencias</h2><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button></div>
            <div class="modal-body overflow-y-auto">
                <div class="row g-3">
                    <input type="hidden" name="_csrf_token" value="<?= $esc(\App\Core\CsrfToken::token()) ?>">
                    <div class="col-12"><label class="form-label fw-semibold" for="m06-filter-worker">Trabajador</label><div class="select2-modal-field w-100"><select class="form-select w-100" id="m06-filter-worker" name="worker_id" x-model="filters.worker_id" data-m06-worker-select="filter"><option value="">Todos</option><?php foreach ($workers as $worker): $empNo = $validEmployeeNumber($worker['employee_number'] ?? null); ?><option value="<?= (int) ($worker['worker_id'] ?? 0) ?>" <?= (int) ($incidenceInitialFilters['worker_id'] ?? 0) === (int) ($worker['worker_id'] ?? 0) ? 'selected' : '' ?>><?= $esc($worker['full_name'] ?? 'Nombre no disponible') ?><?= $empNo !== null ? ' · No. ' . $esc($empNo) : '' ?></option><?php endforeach; ?></select></div></div>
                    <div class="col-12"><label class="form-label fw-semibold" for="m06-filter-category">Tipo de incidencia</label><select class="form-select" id="m06-filter-category" name="category" x-model="filters.category"><option value="">Todos</option><?php foreach ($categories as $code => $label): ?><option value="<?= $esc($code) ?>" <?= ($incidenceInitialFilters['category'] ?? '') === $code ? 'selected' : '' ?>><?= $esc($label) ?></option><?php endforeach; ?></select></div>
                    <div class="col-sm-6"><label class="form-label fw-semibold" for="m06-filter-start">Desde</label><input class="form-control" type="date" id="m06-filter-start" name="start_date" value="<?= $esc($incidenceInitialFilters['start_date'] ?? '') ?>" x-model="filters.start_date"></div>
                    <div class="col-sm-6"><label class="form-label fw-semibold" for="m06-filter-end">Hasta</label><input class="form-control" type="date" id="m06-filter-end" name="end_date" value="<?= $esc($incidenceInitialFilters['end_date'] ?? '') ?>" x-model="filters.end_date"></div>
                    <div class="col-12"><label class="form-label fw-semibold" for="m06-filter-status">Estado</label><select class="form-select" id="m06-filter-status" name="status" x-model="filters.status"><option value="">Todos</option><?php foreach (['PENDING_APPROVAL' => 'Pendiente de autorización', 'RESOLVED_PENDING_AUTHORIZATION' => 'Resuelta · pendiente de autorización', 'ACTIVE' => 'Activa', 'REVIEW_REQUIRED' => 'Requiere revisión', 'REJECTED' => 'Rechazada', 'CANCELLED' => 'Revocada / Cancelada', 'REVOKED' => 'Revocada', 'SUPERSEDED' => 'Sustituida'] as $code => $label): ?><option value="<?= $esc($code) ?>" <?= ($incidenceInitialFilters['status'] ?? '') === $code ? 'selected' : '' ?>><?= $esc($label) ?></option><?php endforeach; ?></select></div>
                </div>
            </div>
            <div class="modal-footer flex-shrink-0 justify-content-end">
                <button type="button" class="btn bg-danger-subtle text-danger me-auto" data-bs-dismiss="modal"><i class="ti ti-x me-1" aria-hidden="true"></i>Cancelar</button>
                <button class="btn bg-primary-subtle text-primary" type="button" @click="limpiar"><i class="ti ti-refresh me-1" aria-hidden="true"></i>Limpiar</button>
                <button type="submit" class="btn btn-primary fw-semibold" :disabled="cargando"><i class="ti ti-search me-1" aria-hidden="true"></i>Buscar</button>
            </div>
        </form>
    </div>
</div>

<?php if (($incidenceCanCreate ?? false) === true): ?>
<div class="modal fade" id="m06-incidence-create-modal" tabindex="-1" aria-labelledby="m06-incidence-create-title" aria-hidden="true" data-m06-auto-open="<?= $feedback !== null && ($feedback['type'] ?? '') === 'error' ? '1' : '0' ?>" data-m06-select2-modal>
    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
        <form class="modal-content d-flex flex-column overflow-hidden mh-100" method="post" action="/departamento-operativo/recursos-humanos/checador/incidencias/crear" data-m06-create-form data-m06-deadline-url="/departamento-operativo/recursos-humanos/checador/incidencias/data" data-m06-create-ready="<?= (($incidenceWriterReady ?? false) === true && ($incidenceRosterAvailable ?? false) === true) ? '1' : '0' ?>">
            <div class="modal-header modal-colored-header bg-primary text-white flex-shrink-0"><h2 class="modal-title text-white h5" id="m06-incidence-create-title"><i class="ti ti-plus me-1" aria-hidden="true"></i>Nueva incidencia</h2><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button></div>
            <div class="modal-body overflow-y-auto">
                <div class="row g-3">
                    <input type="hidden" name="_csrf_token" value="<?= $esc(\App\Core\CsrfToken::token()) ?>">
                    <input type="hidden" name="workplace_id" value="<?= (int) ($selectedWorkplaceId ?? 0) ?>">
                    <input type="hidden" name="idempotency_key" value="<?= $esc($incidenceIdempotencyKey ?? '') ?>">
                    <input type="hidden" name="incidence_context_token" value="<?= $esc($incidenceContextToken ?? '') ?>">
                    <?php if (!$m06WriterReady): ?><div class="col-12"><div class="alert alert-warning text-body mb-0 small" role="status"><i class="ti ti-lock me-1" aria-hidden="true"></i>El guardado está deshabilitado temporalmente en este entorno. Puedes consultar el plazo de registro, pero no se almacenarán cambios.</div></div><?php endif; ?>
                    <?php if (($incidenceRosterAvailable ?? false) !== true): ?><div class="col-12"><div class="alert alert-warning text-body mb-0" role="status">No se pudo confirmar el padrón autorizado. No hay trabajadores disponibles para seleccionar.</div></div><?php endif; ?>
                    <div class="col-12"><label class="form-label fw-semibold" for="m06-create-worker">Trabajador</label><div class="select2-modal-field w-100"><select class="form-select w-100" id="m06-create-worker" name="worker_id" data-m06-worker-select="create" required <?= ($incidenceRosterAvailable ?? false) !== true ? 'disabled' : '' ?>><option value="">Selecciona un trabajador</option><?php foreach ($workers as $worker): $empNo = $validEmployeeNumber($worker['employee_number'] ?? null); ?><option value="<?= (int) ($worker['worker_id'] ?? 0) ?>" <?= (string) ($formValues['worker_id'] ?? '') === (string) ($worker['worker_id'] ?? '') ? 'selected' : '' ?>><?= $esc($worker['full_name'] ?? 'Nombre no disponible') ?><?= $empNo !== null ? ' · No. ' . $esc($empNo) : '' ?></option><?php endforeach; ?></select></div></div>
                    <div class="col-12 col-md-6"><label class="form-label fw-semibold" for="m06-create-category">Tipo</label><select class="form-select" id="m06-create-category" name="category" required><option value="">Selecciona</option><?php foreach ($createCategories as $code => $label): ?><option value="<?= $esc($code) ?>" <?= ($formValues['category'] ?? '') === $code ? 'selected' : '' ?>><?= $esc($label) ?></option><?php endforeach; ?></select></div>
                    <div class="col-12 col-md-6"><label class="form-label fw-semibold" for="m06-create-start">Fecha de inicio</label><input class="form-control" type="date" id="m06-create-start" name="start_date" value="<?= $esc($formValues['start_date'] ?? '') ?>" required></div>
                    <div class="col-12 col-md-6"><label class="form-label fw-semibold" for="m06-create-end">Fecha de término</label><input class="form-control" type="date" id="m06-create-end" name="end_date" value="<?= $esc($formValues['end_date'] ?? '') ?>" required></div>
                    <div class="col-12"><div class="alert alert-secondary text-body mb-0" role="status" aria-live="polite" data-m06-deadline>Selecciona al trabajador y el periodo para consultar la fecha límite.</div></div>
                    <div class="col-12"><label class="form-label fw-semibold" for="m06-create-reason">Motivo o descripción</label><textarea class="form-control" id="m06-create-reason" name="reason" rows="3" maxlength="5000" required><?= $esc($formValues['reason'] ?? '') ?></textarea></div>
                    <div class="col-12"><label class="form-label fw-semibold" for="m06-create-evidence">Referencia de evidencia (opcional)</label><input class="form-control" id="m06-create-evidence" name="evidence_reference" maxlength="100" value="<?= $esc($formValues['evidence_reference'] ?? '') ?>"></div>
                    <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" id="m06-confirm-create" name="confirm_create" value="1" required><label class="form-check-label" for="m06-confirm-create">Confirmo el registro de esta incidencia para la persona y periodo seleccionados.</label></div></div>
                </div>
            </div>
            <div class="modal-footer flex-shrink-0 justify-content-end">
                <button type="button" class="btn bg-danger-subtle text-danger" data-bs-dismiss="modal"><i class="ti ti-x me-1" aria-hidden="true"></i>Cancelar</button>
                <button type="submit" class="btn btn-success fw-semibold" data-m06-create-submit disabled><i class="ti ti-check me-1" aria-hidden="true"></i>Guardar incidencia</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>
