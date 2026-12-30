<?php if (!empty($capabilitiesPanel['visible'])): ?>
<?php
$capEsc = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$capPrincipalType = (string) $capabilitiesPanel['principal_type'];
$capPrincipalId = (int) $capabilitiesPanel['principal_id'];
$capPost = $capPrincipalType === 'POSITION';
$capabilityActionBase = is_string($capabilityActionBase ?? null) && $capabilityActionBase !== ''
    ? $capabilityActionBase
    : '/departamento-operativo/recursos-humanos/checador/configuracion/permisos-capacidades';
$capAction = rtrim($capabilityActionBase, '/') . '/'
    . ($capPost ? 'puestos/' : 'usuarios/') . $capPrincipalId;
$capFeedbackMessages = [
    'saved' => 'El permiso se guardó correctamente.',
    'invalid_input' => 'Revisa la decisión y el motivo obligatorio. No incluyas contraseñas ni claves confidenciales.',
    'principal_unavailable' => 'El puesto o usuario ya no está activo.',
    'administrator_permission_denied' => 'No tienes permiso para administrar estas capacidades.',
    'global_scope_required' => 'La administración de permisos globales requiere acceso completo al Checador.',
    'checador_acl_read_denied' => 'No tienes permiso para consultar las capacidades del Checador.',
    'principal_out_of_scope' => 'No puedes modificar las capacidades de tu propio puesto o usuario.',
    'capability_not_applicable' => 'Esta capacidad no aplica al puesto seleccionado.',
    'already_inherited' => 'El permiso individual ya hereda el permiso del puesto.',
    'state_stale' => 'El permiso cambió desde que abriste esta pantalla. Actualiza y vuelve a intentarlo.',
    'grant_schema_unavailable' => 'La configuración de permisos no está disponible en este momento; no se guardaron cambios.',
    'audit_schema_pending' => 'El guardado está temporalmente bloqueado en este entorno; no se guardaron cambios.',
    'technical_workplace_required' => 'Selecciona una estación y una vigencia temporal para la concesión técnica.',
    'technical_workplace_out_of_scope' => 'La estación no está en el alcance del destinatario y de quien administra la capacidad.',
    'technical_scope_schema_unavailable' => 'El esquema de concesiones por estación todavía no está disponible.',
    'permission_write_unavailable' => 'No se pudo guardar el permiso. No se confirmó ningún cambio.',
    'auth_grant_flow_unavailable' => 'La administración de permisos de incidencias aún no está disponible.',
    'grant_not_found' => 'No existe un permiso individual que pueda revocarse.',
    'grant_already_revoked' => 'El permiso ya está revocado.',
    'historical_auth_grant_immutable' => 'El permiso histórico permanece intacto y no puede modificarse.',
    'invalid_validity' => 'Selecciona si el permiso será permanente o temporal e indica un inicio válido. Para permisos temporales, el término debe ser posterior al inicio.',
    'permanent_validity_unavailable' => 'No se puede guardar un permiso permanente porque la columna de término no admite NULL.',
    'grant_validity_unavailable' => 'La configuración de vigencias aún no está disponible en este entorno; no se guardaron cambios.',
];
$capPanelTz = is_string($workplaceTimezone ?? null) && $workplaceTimezone !== '' ? $workplaceTimezone : 'America/Mexico_City';
$capFormatLocal = static function (mixed $raw) use ($capPanelTz): string {
    $value = trim((string) $raw);
    if ($value === '') {
        return '—';
    }
    try {
        $dt = new DateTimeImmutable($value, new DateTimeZone('UTC'));
        return $dt->setTimezone(new DateTimeZone($capPanelTz))->format('d/m/Y · H:i');
    } catch (Throwable) {
        return $value;
    }
};
$capFormatWindow = static function (mixed $from, mixed $until) use ($capFormatLocal): string {
    $fromValue = trim((string) $from);
    $untilValue = trim((string) $until);
    if ($fromValue === '' && $untilValue === '') return 'Vigencia histórica sin límites registrados';
    if ($fromValue !== '' && $untilValue === '') return 'Desde ' . $capFormatLocal($fromValue) . ' · Sin vencimiento';
    return 'Desde ' . ($fromValue === '' ? 'sin inicio' : $capFormatLocal($fromValue))
        . ' · hasta ' . $capFormatLocal($untilValue) . ' (exclusiva)';
};
$capFormatAuthState = static function (string $state, mixed $from, mixed $until): string {
    return $state === 'Permitido vigente' && trim((string) $from) !== '' && ($until === null || trim((string) $until) === '')
        ? 'Permitido vigente · Sin vencimiento'
        : $state;
};
$capActionLabel = static fn(string $action): string => match (strtoupper(trim($action))) {
    'ALLOW', 'GRANT', 'GRANTED', 'PERMIT', 'CREATED', 'SET_ALLOW' => 'Permitido',
    'DENY', 'DENIED', 'SET_DENY' => 'Denegado',
    'REVOKE', 'REVOKED' => 'Revocado',
    'INHERIT', 'INHERITED', 'SET_INHERIT', 'RESTORE_INHERITANCE', 'DELETE', 'DELETED', 'RESET' => 'Heredar del puesto',
    'UPDATED' => 'Actualizado',
    default => $action !== '' ? ucfirst(mb_strtolower(str_replace('_', ' ', $action), 'UTF-8')) : '—',
};
$capFeedbackCode = is_array($capabilitiesFeedback ?? null) ? (string) ($capabilitiesFeedback['code'] ?? '') : '';
$capPanelCanWrite = !empty($capabilitiesPanel['can_write']);
$capBadgeClass = static function (string $state): string {
    $lower = mb_strtolower(trim($state), 'UTF-8');
    if (str_contains($lower, 'permitido') || str_contains($lower, 'vigente')) {
        return 'bg-success-subtle text-success border border-success-subtle';
    }
    if (str_contains($lower, 'denegad') || str_contains($lower, 'inactiva') || str_contains($lower, 'revocad') || str_contains($lower, 'vencid') || str_contains($lower, 'expirad')) {
        return 'bg-danger-subtle text-danger border border-danger-subtle';
    }
    if (str_contains($lower, 'pendiente') || str_contains($lower, 'no verificable') || str_contains($lower, 'futur') || str_contains($lower, 'programad')) {
        return 'bg-warning-subtle text-warning border border-warning-subtle';
    }
    return 'bg-secondary-subtle text-secondary';
};
$capItems = is_array($capabilitiesPanel['items'] ?? null) ? $capabilitiesPanel['items'] : [];
$capAnyWritable = false;
foreach ($capItems as $capCheck) {
    $isAuth = !empty($capCheck['auth_capability']);
    if (!empty($capCheck['applicable']) && ($isAuth ? !empty($capCheck['auth_can_write']) : $capPanelCanWrite)) {
        $capAnyWritable = true;
        break;
    }
}
?>
<style>
    #checador-capability-panel .table-responsive { overflow-x: auto; overflow-y: clip; }
    #checador-capability-panel .modal-dialog-scrollable > form.modal-content { max-height: 100%; overflow: hidden; display: flex; flex-direction: column; }
    #checador-capability-panel .modal-dialog-scrollable > form.modal-content > .modal-header,
    #checador-capability-panel .modal-dialog-scrollable > form.modal-content > .modal-footer { flex-shrink: 0; }
    #checador-capability-panel .modal-dialog-scrollable > form.modal-content > .modal-body { flex: 1 1 auto; min-height: 0; overflow-y: auto; overscroll-behavior: contain; }
    #checador-capability-panel table thead th { background-color: var(--bs-tertiary-bg); color: var(--bs-body-color); }
    html[data-bs-theme="dark"] #checador-capability-panel .btn-light { background-color: var(--bs-tertiary-bg); border-color: var(--bs-border-color) !important; color: var(--bs-body-color) !important; }
    html[data-bs-theme="dark"] #checador-capability-panel .btn-light:hover { background-color: var(--bs-secondary-bg); }
</style>

<div id="checador-capability-panel" data-portal-table-selection="false">
    <section class="card border shadow-sm mb-3" aria-labelledby="checador-capabilities-heading">
        <div class="card-header bg-primary text-white d-flex flex-wrap align-items-center justify-content-between gap-2">
            <div class="d-flex align-items-center gap-3">
                <span class="rounded-circle bg-white text-primary d-inline-flex align-items-center justify-content-center p-2" aria-hidden="true">
                    <i class="ti ti-shield-lock fs-5"></i>
                </span>
                <div>
                    <h2 class="h5 mb-0 text-white" id="checador-capabilities-heading">Capacidades del Checador</h2>
                    <span class="small text-white-50"><?= $capPost ? 'Permisos asignados al puesto' : 'Permisos individuales y herencia del puesto' ?></span>
                    <span class="small text-white d-block" data-cap-target-context>
                        Configurando: <?= $capEsc($capabilitiesPanel['principal_name'] ?? '') ?>
                        <?php if (!$capPost && trim((string) ($capabilitiesPanel['position_name'] ?? '')) !== ''): ?>
                            · <?= $capEsc($capabilitiesPanel['position_name']) ?>
                        <?php endif; ?>
                    </span>
                </div>
            </div>
            <span class="badge rounded-pill <?= $capAnyWritable ? 'bg-white text-primary' : 'bg-white bg-opacity-25 text-white' ?> fw-semibold">
                <?= $capAnyWritable ? 'Edición habilitada' : 'Solo consulta' ?>
            </span>
        </div>
        <div class="card-body">
            <?php if ($capFeedbackCode !== ''): ?>
                <div class="alert <?= !empty($capabilitiesFeedback['ok']) ? 'alert-success' : 'alert-warning' ?> py-2 mb-3" role="status">
                    <?= $capEsc($capFeedbackMessages[$capFeedbackCode] ?? 'No fue posible completar el cambio de permiso.') ?>
                </div>
            <?php endif; ?>
            <?php if (!empty($capabilitiesPanel['blocker'])): ?>
                <div class="alert alert-warning py-2 mb-3 d-flex align-items-center gap-2 small" role="alert">
                    <i class="ti ti-alert-triangle fs-5 flex-shrink-0" aria-hidden="true"></i>
                    <span><?= $capEsc($capabilitiesPanel['blocker']) ?></span>
                </div>
            <?php endif; ?>
            <?php if (!empty($capabilitiesPanel['auth_write_blocker'])): ?>
                <div class="alert alert-warning py-2 mb-3 d-flex align-items-center gap-2 small" role="alert">
                    <i class="ti ti-clock-exclamation fs-5 flex-shrink-0" aria-hidden="true"></i>
                    <span><?= $capEsc($capabilitiesPanel['auth_write_blocker']) ?></span>
                </div>
            <?php endif; ?>
            <p class="small text-body-secondary mb-3">
                <?= $capPost
                    ? 'La tabla muestra la base asignada al puesto; una decisión individual puede prevalecer. El uso de cada permiso conserva la validación de localidad autorizada.'
                    : 'El permiso efectivo considera la asignación individual o, si no existe, la del puesto. Su uso requiere alcance autorizado para la localidad consultada.' ?>
            </p>

            <?php if ($capItems === []): ?>
                <div class="border rounded-3 p-4 text-center bg-body-tertiary">
                    <i class="ti ti-shield-off fs-1 text-body-secondary d-block mb-2" aria-hidden="true"></i>
                    <p class="fw-semibold mb-1">Sin capacidades disponibles</p>
                    <p class="small text-body-secondary mb-0">No hay capacidades aplicables registradas para este perfil.</p>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-sm table-striped table-bordered table-hover align-middle mb-0" data-portal-table-selection="false" id="checador-capabilities-table">
                        <thead>
                            <tr>
                                <th scope="col">Capacidad</th>
                                <th scope="col" class="text-nowrap">Puesto</th>
                                <th scope="col" class="text-nowrap">Individual</th>
                                <th scope="col" class="text-nowrap"><?= $capPost ? 'Base del puesto' : 'Efectivo' ?></th>
                                <th scope="col" class="text-center text-nowrap" style="width: 1%;">Acciones</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($capItems as $capItem): ?>
                            <?php
                            $capKey = (string) ($capItem['key'] ?? '');
                            $capLabel = (string) ($capItem['label'] ?? '');
                            $capDesc = (string) ($capItem['description'] ?? '');
                            $capApplicable = !empty($capItem['applicable']);
                            $capIsAuth = !empty($capItem['auth_capability']);
                            $capDirectExists = !empty($capItem['direct_exists']);
                            $capAuthCanWrite = !empty($capItem['auth_can_write']);
                            $capRowCanWrite = $capApplicable && ($capIsAuth ? $capAuthCanWrite : $capPanelCanWrite);
                            $capPosState = (string) ($capItem['position_state'] ?? '');
                            $capIndState = (string) ($capItem['individual_state'] ?? '');
                            $capEffState = (string) ($capItem['effective_state'] ?? '');
                            if ($capIsAuth) {
                                $capPosState = $capFormatAuthState($capPosState, $capItem['position_valid_from_utc'] ?? null, $capItem['position_valid_until_utc'] ?? null);
                                $capIndState = $capFormatAuthState($capIndState, $capItem['individual_valid_from_utc'] ?? null, $capItem['individual_valid_until_utc'] ?? null);
                                $capEffState = $capFormatAuthState($capEffState, $capItem['effective_valid_from_utc'] ?? null, $capItem['effective_valid_until_utc'] ?? null);
                            }
                            $capEffSource = (string) ($capItem['effective_source'] ?? '');
                            $capEffectiveWindow = $capFormatWindow(
                                $capItem['effective_valid_from_utc'] ?? null,
                                $capItem['effective_valid_until_utc'] ?? null
                            );
                            if (empty($capItem['effective_grant_present'])) $capEffectiveWindow = '—';
                            $capEffectiveScope = (string) ($capItem['effective_scope'] ?? '');
                            $capPayload = htmlspecialchars(
                                json_encode([
                                    'key' => $capKey,
                                    'label' => $capLabel,
                                    'description' => $capDesc,
                                    'expected_state' => (string) ($capItem['expected_state'] ?? ''),
                                    'auth_capability' => $capIsAuth,
                                    'scoped_technical' => !empty($capItem['scoped_technical']),
                                    'technical_workplace_id' => $capItem['technical_workplace_id'] ?? null,
                                    'direct_exists' => $capDirectExists,
                                    'can_write' => $capRowCanWrite,
                                    'permanent_write_ready' => !empty($capItem['auth_permanent_write_ready']),
                                    'position_state' => $capPosState,
                                    'individual_state' => $capIndState,
                                    'effective_state' => $capEffState,
                                    'effective_source' => $capEffSource,
                                    'effective_label' => $capPost ? 'Base del puesto' : 'Efectivo',
                                    'effective_window' => $capEffectiveWindow,
                                    'effective_scope' => $capEffectiveScope,
                                    'target_name' => (string) ($capabilitiesPanel['principal_name'] ?? ''),
                                    'target_position_name' => (string) ($capabilitiesPanel['position_name'] ?? ''),
                                ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
                                ENT_QUOTES,
                                'UTF-8'
                            );
                            ?>
                            <?php if ($capKey === 'checador.incidencias.leer'): ?>
                                <tr class="bg-body-tertiary">
                                    <th colspan="5" scope="colgroup" class="py-2 px-3 small text-uppercase fw-bold text-body-secondary">
                                        <i class="ti ti-file-check me-1 text-primary" aria-hidden="true"></i>Incidencias administrativas
                                    </th>
                                </tr>
                            <?php elseif ($capKey === 'checador.configuracion.leer'): ?>
                                <tr class="bg-body-tertiary">
                                    <th colspan="5" scope="colgroup" class="py-2 px-3 small text-uppercase fw-bold text-body-secondary">
                                        <i class="ti ti-settings me-1 text-primary" aria-hidden="true"></i>Configuración del Checador
                                    </th>
                                </tr>
                            <?php elseif ($capKey === 'checador.jornadas.leer'): ?>
                                <tr class="bg-body-tertiary">
                                    <th colspan="5" scope="colgroup" class="py-2 px-3 small text-uppercase fw-bold text-body-secondary">
                                        <i class="ti ti-calendar-time me-1 text-primary" aria-hidden="true"></i>Jornadas, horarios y turnos
                                    </th>
                                </tr>
                            <?php elseif ($capKey === 'checador.configuracion.lectores.leer'): ?>
                                <tr class="bg-body-tertiary">
                                    <th colspan="5" scope="colgroup" class="py-2 px-3 small text-uppercase fw-bold text-body-secondary">
                                        <i class="ti ti-fingerprint me-1 text-primary" aria-hidden="true"></i>Lectores biométricos
                                    </th>
                                </tr>
                            <?php elseif ($capKey === 'checador.configuracion.puestos.leer'): ?>
                                <tr class="bg-body-tertiary">
                                    <th colspan="5" scope="colgroup" class="py-2 px-3 small text-uppercase fw-bold text-body-secondary">
                                        <i class="ti ti-id-badge-2 me-1 text-primary" aria-hidden="true"></i>Catálogo de puestos
                                    </th>
                                </tr>
                            <?php elseif ($capKey === 'checador.identidad.trabajador.vincular'): ?>
                                <tr class="bg-body-tertiary">
                                    <th colspan="5" scope="colgroup" class="py-2 px-3 small text-uppercase fw-bold text-body-secondary">
                                        <i class="ti ti-id-badge-2 me-1 text-primary" aria-hidden="true"></i>Identidad y asistencia remota
                                    </th>
                                </tr>
                            <?php elseif ($capKey === 'checador-v2-dispositivos.leer'): ?>
                                <tr class="bg-body-tertiary">
                                    <th colspan="5" scope="colgroup" class="py-2 px-3 small text-uppercase fw-bold text-body-secondary">
                                        <i class="ti ti-fingerprint me-1 text-primary" aria-hidden="true"></i>Dispositivos y PIN
                                    </th>
                                </tr>
                            <?php endif; ?>
                            <tr>
                                <th scope="row" class="fw-normal">
                                    <div class="d-flex flex-wrap align-items-center gap-2">
                                        <span class="fw-semibold text-body"><?= $capEsc($capLabel) ?></span>
                                        <?php if ($capIsAuth && $capApplicable): ?>
                                            <span class="badge rounded-pill bg-primary-subtle text-primary fw-semibold">Requiere vigencia</span>
                                        <?php endif; ?>
                                        <?php if (!$capApplicable): ?>
                                            <span class="badge rounded-pill bg-secondary-subtle text-secondary fw-semibold">No aplicable</span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="small text-body-secondary"><?= $capEsc($capDesc) ?></div>
                                </th>
                                <td class="text-nowrap">
                                    <span class="badge rounded-pill fw-semibold <?= $capEsc($capBadgeClass($capPosState)) ?>"><?= $capEsc($capPosState) ?></span>
                                    <?php if ($capIsAuth && (!empty($capItem['position_valid_from_utc'] ?? null) || !empty($capItem['position_valid_until_utc'] ?? null))): ?>
                                        <div class="small text-body-secondary mt-1"><?= $capEsc($capFormatWindow($capItem['position_valid_from_utc'] ?? null, $capItem['position_valid_until_utc'] ?? null)) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-nowrap">
                                    <span class="badge rounded-pill fw-semibold <?= $capEsc($capBadgeClass($capIndState)) ?>"><?= $capEsc($capIndState) ?></span>
                                    <?php if ($capIsAuth && (!empty($capItem['individual_valid_from_utc'] ?? null) || !empty($capItem['individual_valid_until_utc'] ?? null))): ?>
                                        <div class="small text-body-secondary mt-1"><?= $capEsc($capFormatWindow($capItem['individual_valid_from_utc'] ?? null, $capItem['individual_valid_until_utc'] ?? null)) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="badge rounded-pill fw-semibold <?= $capEsc($capBadgeClass($capEffState)) ?>"><?= $capEsc($capEffState) ?></span>
                                    <div class="small text-body-secondary mt-1">Origen: <?= $capEsc($capEffSource) ?></div>
                                    <?php if ($capIsAuth): ?>
                                        <div class="small text-body-secondary"><?= $capEsc($capEffectiveWindow) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center text-nowrap">
                                    <?php if (!$capApplicable): ?>
                                        <span class="small text-body-secondary">No aplicable</span>
                                    <?php elseif (!$capRowCanWrite): ?>
                                        <button type="button"
                                                class="btn btn-sm btn-light border text-body-secondary fw-semibold"
                                                disabled
                                                aria-disabled="true"
                                                title="Solo consulta: edición no habilitada para esta capacidad">
                                            <i class="ti ti-lock me-1" aria-hidden="true"></i>Solo consulta
                                        </button>
                                    <?php else: ?>
                                        <div class="dropdown d-inline-block">
                                            <button type="button"
                                                    class="btn btn-sm btn-outline-primary fw-semibold dropdown-toggle"
                                                    data-bs-toggle="dropdown"
                                                    aria-expanded="false"
                                                    aria-label="Acciones para <?= $capEsc($capLabel) ?>">
                                                Acciones
                                            </button>
                                            <ul class="dropdown-menu dropdown-menu-end shadow-sm">
                                                <li>
                                                    <button type="button"
                                                            class="dropdown-item"
                                                            data-capability-modal-trigger
                                                            data-capability-payload="<?= $capPayload ?>"
                                                            data-preset-decision="allow">
                                                        <i class="ti ti-circle-check text-success me-2" aria-hidden="true"></i>Permitir
                                                    </button>
                                                </li>
                                                <li>
                                                    <button type="button"
                                                            class="dropdown-item"
                                                            data-capability-modal-trigger
                                                            data-capability-payload="<?= $capPayload ?>"
                                                            data-preset-decision="deny">
                                                        <i class="ti ti-ban text-danger me-2" aria-hidden="true"></i>Denegar
                                                    </button>
                                                </li>
                                                <?php if ($capIsAuth && $capDirectExists): ?>
                                                    <li>
                                                        <button type="button"
                                                                class="dropdown-item text-warning-emphasis"
                                                                data-capability-modal-trigger
                                                                data-capability-payload="<?= $capPayload ?>"
                                                                data-preset-decision="revoke">
                                                            <i class="ti ti-rotate-clockwise-2 me-2" aria-hidden="true"></i>Revocar permiso
                                                        </button>
                                                    </li>
                                                <?php endif; ?>
                                                <?php if (!$capPost): ?>
                                                    <li>
                                                        <button type="button"
                                                                class="dropdown-item"
                                                                data-capability-modal-trigger
                                                                data-capability-payload="<?= $capPayload ?>"
                                                                data-preset-decision="inherit"
                                                                <?= !$capDirectExists ? 'disabled aria-disabled="true"' : '' ?>>
                                                            <i class="ti ti-arrow-back-up me-2" aria-hidden="true"></i>Heredar del puesto
                                                        </button>
                                                    </li>
                                                <?php endif; ?>
                                                <li><hr class="dropdown-divider"></li>
                                                <li>
                                                    <button type="button"
                                                            class="dropdown-item"
                                                            data-capability-modal-trigger
                                                            data-capability-payload="<?= $capPayload ?>"
                                                            data-preset-decision="">
                                                        <i class="ti ti-edit me-2 text-primary" aria-hidden="true"></i>Configurar decisión…
                                                    </button>
                                                </li>
                                            </ul>
                                        </div>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <!-- Modal Modernize desplazable único para editar cualquier capacidad -->
    <div class="modal fade"
         id="checador-capability-edit-modal"
         tabindex="-1"
         aria-labelledby="checador-capability-edit-title"
         aria-hidden="true"
         data-bs-backdrop="static"
         data-bs-keyboard="false">
        <div class="modal-dialog modal-md modal-dialog-centered modal-dialog-scrollable">
            <form class="modal-content" method="post" action="<?= $capEsc($capAction) ?>" id="checador-capability-edit-form" aria-label="Administrar capacidad del Checador">
                <div class="modal-header modal-colored-header bg-primary text-white">
                    <div>
                        <h3 class="modal-title h5 text-white mb-0" id="checador-capability-edit-title">
                            <i class="ti ti-shield-lock me-1" aria-hidden="true"></i>
                            <span data-cap-modal-label>Administrar capacidad</span>
                        </h3>
                    </div>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
                </div>

                <input type="hidden" name="_csrf_token" value="<?= $capEsc($capabilitiesCsrfToken ?? '') ?>">
                <input type="hidden" name="permission_key" value="" data-cap-field="permission_key">
                <input type="hidden" name="expected_state" value="" data-cap-field="expected_state">

                <div class="modal-body">
                    <div class="border rounded-3 bg-body-tertiary p-3 mb-3">
                        <p class="fw-semibold text-body mb-2" data-cap-modal-target>Configurando: <?= $capEsc($capabilitiesPanel['principal_name'] ?? '') ?></p>
                        <p class="small text-body-secondary mb-2" data-cap-modal-description>Selecciona una capacidad de la tabla para registrar una decisión administrativa.</p>
                        <div class="row g-2 small">
                            <div class="col-4">
                                <span class="text-body-secondary d-block">Puesto</span>
                                <strong class="text-body" data-cap-modal-position-state>—</strong>
                            </div>
                            <div class="col-4">
                                <span class="text-body-secondary d-block">Individual</span>
                                <strong class="text-body" data-cap-modal-individual-state>—</strong>
                            </div>
                            <div class="col-4">
                                <span class="text-body-secondary d-block" data-cap-modal-effective-label><?= $capPost ? 'Base del puesto' : 'Efectivo' ?></span>
                                <strong class="text-body" data-cap-modal-effective-state>—</strong>
                            </div>
                        </div>
                        <div class="small text-body-secondary mt-2" data-cap-modal-origin>Origen y vigencia: —</div>
                        <div class="small text-body-secondary" data-cap-modal-scope>Alcance: —</div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-semibold" for="cap-modal-decision">Decisión administrativa</label>
                        <select class="form-select" id="cap-modal-decision" name="decision" required <?= !$capAnyWritable ? 'disabled' : '' ?>>
                            <option value="" selected disabled>Selecciona una decisión</option>
                            <option value="allow">Permitir</option>
                            <option value="deny">Denegar</option>
                            <option value="revoke" data-cap-option-revoke hidden disabled>Revocar permiso</option>
                            <?php if (!$capPost): ?>
                                <option value="inherit" data-cap-option-inherit>Heredar del puesto</option>
                            <?php endif; ?>
                        </select>
                    </div>

                    <div class="mb-3 d-none" data-cap-technical-scope>
                        <label class="form-label fw-semibold" for="cap-technical-workplace">Estación autorizada para esta capacidad</label>
                        <select class="form-select" id="cap-technical-workplace" name="technical_workplace_id" disabled>
                            <option value="">Selecciona una estación</option>
                            <?php foreach (($capabilitiesPanel['technical_workplaces'] ?? []) as $place): ?>
                                <option value="<?= (int) $place['id'] ?>"><?= $capEsc($place['nombre'] ?? '') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="border rounded-3 p-3 mb-3 bg-body-tertiary d-none" data-cap-validity-section>
                        <div class="d-flex align-items-center gap-2 mb-2">
                            <i class="ti ti-calendar-clock text-primary" aria-hidden="true"></i>
                            <span class="small fw-semibold text-body">Vigencia del permiso (hora de Ciudad de México)</span>
                        </div>
                        <div class="row g-3">
                            <div class="col-12">
                                <label class="form-label small mb-1" for="cap-modal-validity-mode">Tipo de vigencia</label>
                                <select class="form-select form-select-sm" id="cap-modal-validity-mode" name="validity_mode" required disabled>
                                    <option value="" selected disabled>Selecciona una vigencia</option>
                                    <option value="permanent" data-cap-permanent-option <?= empty($capabilitiesPanel['permanent_ready']) ? 'disabled' : '' ?>>Permanente (sin vencimiento)</option>
                                    <option value="temporary">Temporal</option>
                                </select>
                                <?php if (empty($capabilitiesPanel['permanent_ready'])): ?>
                                    <div class="form-text">La base de datos aún no permite guardar un término indefinido.</div>
                                <?php endif; ?>
                            </div>
                            <div class="col-12 col-sm-6">
                                <label class="form-label small mb-1" for="cap-modal-valid-from">Vigente desde</label>
                                <input class="form-control form-control-sm"
                                       id="cap-modal-valid-from"
                                       type="datetime-local"
                                       name="valid_from_local"
                                       step="60"
                                       <?= !$capAnyWritable ? 'disabled' : '' ?>>
                            </div>
                            <div class="col-12 col-sm-6">
                                <label class="form-label small mb-1" for="cap-modal-valid-until">Vigente hasta (exclusiva)</label>
                                <input class="form-control form-control-sm"
                                       id="cap-modal-valid-until"
                                       type="datetime-local"
                                       name="valid_until_local"
                                       step="60"
                                       disabled
                                       <?= !$capAnyWritable ? 'disabled' : '' ?>>
                            </div>
                        </div>
                        <div class="form-text mt-2 mb-0" data-cap-validity-help>La vigencia empieza en la fecha indicada. El término es obligatorio para permisos temporales y exclusivo.</div>
                    </div>

                    <div class="mb-0">
                        <label class="form-label fw-semibold" for="cap-modal-reason">Motivo administrativo</label>
                        <textarea class="form-control"
                                  id="cap-modal-reason"
                                  name="reason"
                                  rows="3"
                                  minlength="5"
                                  maxlength="200"
                                  required
                                  autocomplete="off"
                                  placeholder="Describe el motivo del cambio (5–200 caracteres). No incluyas contraseñas ni claves confidenciales."
                                  <?= !$capAnyWritable ? 'disabled' : '' ?>></textarea>
                        <div class="form-text">Obligatorio para el registro de cambios (entre 5 y 200 caracteres).</div>
                    </div>
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn btn-light border text-body fw-semibold" data-bs-dismiss="modal">
                        <i class="ti ti-x me-1" aria-hidden="true"></i>Cancelar
                    </button>
                    <button type="submit" class="btn btn-primary fw-semibold" data-cap-submit <?= !$capAnyWritable ? 'disabled' : '' ?>>
                        <i class="ti ti-device-floppy me-1" aria-hidden="true"></i>Guardar decisión
                    </button>
                </div>
            </form>
        </div>
    </div>

    <?php if (($capabilitiesPanel['history']['status'] ?? '') === 'ready'): ?>
        <section class="card border shadow-sm mt-3" aria-labelledby="checador-capabilities-history-heading">
            <div class="card-header bg-primary text-white d-flex align-items-center gap-2">
                <i class="ti ti-history" aria-hidden="true"></i>
                <h3 class="h6 mb-0 text-white" id="checador-capabilities-history-heading">Historial de cambios</h3>
            </div>
            <div class="card-body">
                <?php if (($capabilitiesPanel['history']['items'] ?? []) === []): ?>
                    <div class="border rounded-3 p-4 text-center bg-body-tertiary">
                        <i class="ti ti-history-off fs-1 text-body-secondary d-block mb-2" aria-hidden="true"></i>
                        <p class="fw-semibold mb-1">Sin cambios registrados</p>
                        <p class="small text-body-secondary mb-0">No hay cambios registrados para este usuario o puesto.</p>
                    </div>
                <?php else: ?>
                    <?php
                    $capLabelByKey = [];
                    foreach ($capItems as $capMeta) {
                        $k = (string) ($capMeta['key'] ?? '');
                        if ($k !== '' && !empty($capMeta['label'])) {
                            $capLabelByKey[$k] = (string) $capMeta['label'];
                        }
                    }
                    ?>
                    <div class="table-responsive">
                        <table class="table table-sm table-striped table-bordered table-hover align-middle mb-0" data-portal-table-selection="false">
                            <thead>
                                <tr>
                                    <th scope="col">Fecha y hora</th>
                                    <th scope="col">Administrador</th>
                                    <th scope="col">Capacidad</th>
                                    <th scope="col">Decisión</th>
                                    <th scope="col">Motivo</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($capabilitiesPanel['history']['items'] as $event): ?>
                                <?php
                                $eventKey = (string) ($event['permission_key'] ?? '');
                                $eventCapLabel = $capLabelByKey[$eventKey] ?? ucfirst(mb_strtolower(str_replace(['.', '_', '-'], ' ', preg_replace('/^checador(?:-v2)?[.-]/i', '', $eventKey) ?? $eventKey), 'UTF-8'));
                                ?>
                                <tr>
                                    <td class="text-nowrap"><?= $capEsc($capFormatLocal($event['created_at_utc'] ?? '')) ?></td>
                                    <td><?= $capEsc($event['actor_name'] ?? 'Usuario registrado') ?></td>
                                    <td><?= $capEsc($eventCapLabel) ?></td>
                                    <td><?= $capEsc($capActionLabel((string) ($event['action'] ?? ''))) ?></td>
                                    <td><?= $capEsc($event['reason'] ?? '') ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </section>
    <?php elseif (($capabilitiesPanel['history']['status'] ?? '') === 'unavailable'): ?>
        <div class="alert alert-warning py-2 mt-3 mb-0 small" role="status">El historial no está disponible para consulta.</div>
    <?php endif; ?>
</div>

<script>
(() => {
    const bindCapabilityModal = () => {
        const root = document.getElementById('checador-capability-panel');
        const modalEl = document.getElementById('checador-capability-edit-modal');
        const form = document.getElementById('checador-capability-edit-form');
        if (!root || !modalEl || !form || root.dataset.capModalBound === 'true') return;
        root.dataset.capModalBound = 'true';

        const labelEl = modalEl.querySelector('[data-cap-modal-label]');
        const descEl = modalEl.querySelector('[data-cap-modal-description]');
        const posEl = modalEl.querySelector('[data-cap-modal-position-state]');
        const indEl = modalEl.querySelector('[data-cap-modal-individual-state]');
        const effEl = modalEl.querySelector('[data-cap-modal-effective-state]');
        const effLabelEl = modalEl.querySelector('[data-cap-modal-effective-label]');
        const originEl = modalEl.querySelector('[data-cap-modal-origin]');
        const scopeEl = modalEl.querySelector('[data-cap-modal-scope]');
        const targetEl = modalEl.querySelector('[data-cap-modal-target]');
        const keyInput = form.querySelector('[data-cap-field="permission_key"]');
        const stateInput = form.querySelector('[data-cap-field="expected_state"]');
        const decisionSelect = form.querySelector('#cap-modal-decision');
        const validityModeSelect = form.querySelector('#cap-modal-validity-mode');
        const validityHelp = form.querySelector('[data-cap-validity-help]');
        const revokeOption = form.querySelector('[data-cap-option-revoke]');
        const inheritOption = form.querySelector('[data-cap-option-inherit]');
        const validitySection = form.querySelector('[data-cap-validity-section]');
        const validFromInput = form.querySelector('#cap-modal-valid-from');
        const validUntilInput = form.querySelector('#cap-modal-valid-until');
        const reasonInput = form.querySelector('#cap-modal-reason');
        const submitBtn = form.querySelector('[data-cap-submit]');
        let activeWritable = false;
        let activeIsAuth = false;
        let activeScopedTechnical = false;
        const scopeSection = form.querySelector('[data-cap-technical-scope]');
        const scopeSelect = form.querySelector('#cap-technical-workplace');

        const syncValidityControls = (writable, isAuth) => {
            if (!validitySection || !validFromInput || !validUntilInput || !validityModeSelect || !decisionSelect) return;
            const needsNewWindow = isAuth && ['allow', 'deny'].includes(decisionSelect.value);
            const needsStation = activeScopedTechnical && decisionSelect.value === 'allow';
            scopeSection?.classList.toggle('d-none', !needsStation);
            if (scopeSelect) {
                scopeSelect.disabled = !needsStation || !writable;
                scopeSelect.required = needsStation && writable;
            }
            const mode = validityModeSelect.value;
            validitySection.classList.toggle('d-none', !needsNewWindow);
            validityModeSelect.disabled = !needsNewWindow || !writable;
            validityModeSelect.required = needsNewWindow && writable;
            validFromInput.disabled = !needsNewWindow || !writable;
            validFromInput.required = needsNewWindow && writable;
            const temporary = needsNewWindow && mode === 'temporary';
            validUntilInput.disabled = !temporary || !writable;
            validUntilInput.required = temporary && writable;
            if (mode === 'permanent' && validUntilInput.value !== '') validUntilInput.value = '';
            if (validityHelp) {
                validityHelp.textContent = mode === 'permanent'
                    ? 'El permiso inicia en la fecha indicada y no tiene vencimiento; el término se guarda como NULL.'
                    : 'El término es obligatorio para permisos temporales, exclusivo y se interpreta en hora de Ciudad de México.';
            }
        };

        const openForPayload = (payload, presetDecision) => {
            if (!payload || !payload.key) return;
            const writable = Boolean(payload.can_write);
            const isAuth = Boolean(payload.auth_capability);
            const directExists = Boolean(payload.direct_exists);
            activeWritable = writable;
            activeIsAuth = isAuth;
            activeScopedTechnical = Boolean(payload.scoped_technical);
            if (scopeSelect) scopeSelect.value = String(payload.technical_workplace_id ?? '');

            if (labelEl) labelEl.textContent = payload.label || 'Administrar capacidad';
            if (descEl) descEl.textContent = payload.description || '';
            if (posEl) posEl.textContent = payload.position_state || '—';
            if (indEl) indEl.textContent = payload.individual_state || '—';
            if (effEl) effEl.textContent = (payload.effective_state || '—') + (payload.effective_source ? ' (' + payload.effective_source + ')' : '');
            if (effLabelEl) effLabelEl.textContent = payload.effective_label || 'Efectivo';
            if (originEl) originEl.textContent = 'Origen: ' + (payload.effective_source || '—') + ' · Vigencia: ' + (payload.effective_window || '—');
            if (scopeEl) scopeEl.textContent = 'Alcance: ' + (payload.effective_scope || '—');
            if (targetEl) {
                const targetName = String(payload.target_name || '');
                const targetPosition = String(payload.target_position_name || '');
                targetEl.textContent = 'Configurando: ' + targetName + (targetPosition && targetPosition !== targetName ? ' · Puesto: ' + targetPosition : '');
            }

            if (keyInput) keyInput.value = String(payload.key);
            if (stateInput) stateInput.value = String(payload.expected_state || '');
            if (reasonInput) {
                reasonInput.value = '';
                reasonInput.disabled = !writable;
            }
            if (decisionSelect) {
                decisionSelect.disabled = !writable;
            }
            if (revokeOption) {
                const showRevoke = isAuth && directExists;
                revokeOption.hidden = !showRevoke;
                revokeOption.disabled = !showRevoke;
            }
            if (inheritOption) {
                inheritOption.disabled = !directExists;
            }
            if (validityModeSelect) validityModeSelect.value = activeScopedTechnical ? 'temporary' : '';
            if (validFromInput) validFromInput.value = '';
            if (validUntilInput) validUntilInput.value = '';
            if (decisionSelect) {
                const validPreset = presetDecision
                    && Array.from(decisionSelect.options).some((opt) => opt.value === presetDecision && !opt.disabled && !opt.hidden);
                decisionSelect.value = validPreset ? presetDecision : '';
            }
            if (validityModeSelect) {
                const permanentOption = validityModeSelect.querySelector('[data-cap-permanent-option]');
                if (permanentOption) {
                    permanentOption.disabled = !Boolean(payload.permanent_write_ready);
                }
            }
            syncValidityControls(writable, isAuth);
            if (submitBtn) submitBtn.disabled = !writable;

            if (window.bootstrap?.Modal) {
                window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
            }
        };

        root.addEventListener('click', (event) => {
            const trigger = event.target instanceof Element ? event.target.closest('[data-capability-modal-trigger]') : null;
            if (!trigger || trigger.hasAttribute('disabled')) return;
            try {
                const payload = JSON.parse(trigger.getAttribute('data-capability-payload') || '{}');
                const preset = trigger.getAttribute('data-preset-decision') || '';
                openForPayload(payload, preset);
            } catch (_) {}
        });

        decisionSelect?.addEventListener('change', () => syncValidityControls(activeWritable, activeIsAuth));
        validityModeSelect?.addEventListener('change', () => syncValidityControls(activeWritable, activeIsAuth));

        modalEl.addEventListener('hidden.bs.modal', () => {
            form.reset();
            activeWritable = false;
            activeIsAuth = false;
            activeScopedTechnical = false;
            syncValidityControls(false, false);
        });
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bindCapabilityModal);
    } else {
        bindCapabilityModal();
    }
})();
</script>
<?php endif; ?>
