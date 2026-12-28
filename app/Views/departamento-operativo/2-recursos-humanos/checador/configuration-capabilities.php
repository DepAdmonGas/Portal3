<?php

declare(strict_types=1);

$directoryData = is_array($directory ?? null) ? $directory : [];
$positions = is_array($directoryData['positions'] ?? null) ? $directoryData['positions'] : [];
$users = is_array($directoryData['users'] ?? null) ? $directoryData['users'] : [];
$selectedWorkplaceName = trim((string) ($selectedWorkplaceName ?? ''));
$principalType = is_string($principalType ?? null) ? $principalType : null;
$principalId = is_int($principalId ?? null) ? $principalId : null;
$esc = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$capabilityBase = is_string($capabilityBaseUrl ?? null) && $capabilityBaseUrl !== ''
    ? $capabilityBaseUrl
    : '/departamento-operativo/recursos-humanos/checador/configuracion/permisos-capacidades';
$capabilityReturnUrl = is_string($capabilityReturnUrl ?? null) && $capabilityReturnUrl !== ''
    ? $capabilityReturnUrl
    : '/departamento-operativo/recursos-humanos/checador/configuracion';
$systemsCapabilitySurface = strtoupper((string) ($capabilitiesAdminSurface ?? 'OPERATIONAL')) === 'SYSTEMS';
$currentPanel = is_array($capabilitiesPanel ?? null) ? $capabilitiesPanel : null;
$screenCanWrite = $currentPanel !== null
    ? !empty($currentPanel['can_write'])
    : !empty($actorAccess['can_write']);
$screenReadOnlyReason = (string) ($currentPanel['read_only_reason'] ?? '');
$capLocalTimezone = is_string($workplaceTimezone ?? null) && $workplaceTimezone !== '' ? $workplaceTimezone : 'America/Mexico_City';
$formatLocalDateTime = static function (mixed $raw) use ($capLocalTimezone): string {
    $value = trim((string) $raw);
    if ($value === '') {
        return '—';
    }
    try {
        $dt = new DateTimeImmutable($value, new DateTimeZone('UTC'));
        return $dt->setTimezone(new DateTimeZone($capLocalTimezone))->format('d/m/Y · H:i');
    } catch (Throwable) {
        return $value;
    }
};
$positionNameById = [];
foreach ($positions as $pos) {
    $pid = (int) ($pos['id'] ?? 0);
    if ($pid > 0) {
        $positionNameById[$pid] = (string) ($pos['name'] ?? '');
    }
}
$userNameById = [];
$userPositionOptions = [];
foreach ($users as $usr) {
    $uid = (int) ($usr['id'] ?? 0);
    if ($uid > 0) {
        $userNameById[$uid] = (string) ($usr['name'] ?? '');
    }
    $uPosName = trim((string) ($usr['position_name'] ?? ''));
    if ($uPosName !== '') {
        $userPositionOptions[$uPosName] = $uPosName;
    }
}
ksort($userPositionOptions, SORT_NATURAL | SORT_FLAG_CASE);

$permissionKeyLabels = [
    'checador.incidencias.leer' => 'Consultar incidencias',
    'checador.incidencias.crear' => 'Crear incidencias',
    'checador.incidencias.corregir' => 'Corregir incidencias',
    'checador.incidencias.autorizar' => 'Autorizar incidencias',
    'checador.incidencias.rechazar' => 'Rechazar incidencias',
    'checador.incidencias.revocar' => 'Revocar incidencias',
    'checador.incidencias.configurar' => 'Configurar responsabilidades',
    'checador.incidencias.configurar_responsabilidades' => 'Configurar responsabilidades',
    'checador.configuracion.asistencia.editar' => 'Editar reglas de asistencia',
    'checador.configuracion.incidencias_autorizacion.editar' => 'Editar autorización de incidencias',
    'checador.configuracion.puestos.editar' => 'Administrar puestos',
    'checador.configuracion.periodos.editar' => 'Configurar periodos laborales',
    'checador.identidad.trabajador.vincular' => 'Administrar vínculo de cuenta Portal con empleado',
    'checador-v2-dispositivos.leer' => 'Consultar lectores',
    'checador.dispositivos.vincular' => 'Vincular lectores',
    'checador-v2-dispositivos.vincular' => 'Vincular lectores',
    'checador.dispositivos.biometria.administrar' => 'Administrar autorización biométrica',
    'checador.admin_pin.emitir' => 'Emitir PIN de configuración',
    'checador.admin_pin.revocar' => 'Revocar PIN de configuración',
    'checador-v2-pin-admin.emitir' => 'Generar PIN de configuración',
    'checador-v2-pin-admin.revocar' => 'Revocar PIN de configuración',
];
$formatPermissionKey = static function (string $key) use ($permissionKeyLabels): string {
    if (isset($permissionKeyLabels[$key])) {
        return $permissionKeyLabels[$key];
    }
    $clean = preg_replace('/^checador(?:-v2)?[.-]/i', '', trim($key)) ?? $key;
    $clean = str_replace(['.', '_', '-'], ' ', $clean);
    return $clean !== '' ? ucfirst(mb_strtolower($clean, 'UTF-8')) : 'Capacidad';
};
$formatCapabilityAction = static fn(string $action): string => match (strtoupper(trim($action))) {
    'ALLOW', 'GRANT', 'GRANTED', 'PERMIT', 'CREATED', 'SET_ALLOW' => 'Permitido',
    'DENY', 'DENIED', 'SET_DENY' => 'Denegado',
    'REVOKE', 'REVOKED' => 'Revocado',
    'INHERIT', 'INHERITED', 'SET_INHERIT', 'RESTORE_INHERITANCE', 'DELETE', 'DELETED', 'RESET' => 'Heredar del puesto',
    'UPDATED' => 'Actualizado',
    default => $action !== '' ? ucfirst(mb_strtolower(str_replace('_', ' ', $action), 'UTF-8')) : '—',
};
$actionBadgeClass = static function (string $action): string {
    $norm = strtoupper(trim($action));
    if (in_array($norm, ['ALLOW', 'GRANT', 'GRANTED', 'PERMIT', 'CREATED', 'SET_ALLOW'], true)) {
        return 'bg-success text-white';
    }
    if (in_array($norm, ['DENY', 'DENIED', 'SET_DENY', 'REVOKE', 'REVOKED'], true)) {
        return 'bg-danger text-white';
    }
    if (in_array($norm, ['INHERIT', 'INHERITED', 'SET_INHERIT', 'RESTORE_INHERITANCE', 'DELETE', 'DELETED', 'RESET'], true)) {
        return 'bg-info text-white';
    }
    return 'bg-secondary text-white';
};
$formatPrincipal = static function (string $type, mixed $id) use ($positionNameById, $userNameById): string {
    $norm = strtoupper(trim($type));
    $numId = (int) $id;
    if ($norm === 'POSITION') {
        $name = $positionNameById[$numId] ?? '';
        return $name !== '' ? 'Puesto: ' . $name : 'Puesto registrado';
    }
    if ($norm === 'USER') {
        $name = $userNameById[$numId] ?? '';
        return $name !== '' ? 'Usuario: ' . $name : 'Usuario registrado';
    }
    return 'Perfil registrado';
};
$globalHistory = is_array($directoryData['history'] ?? null) ? $directoryData['history'] : ['status' => 'unavailable', 'items' => []];
$historyItems = is_array($globalHistory['items'] ?? null) ? $globalHistory['items'] : [];
$isDetailView = $principalType !== null && $principalId !== null && is_array($capabilitiesPanel ?? null);
?>

<div id="checador-capabilities-page"
     class="mt-3 mb-5"
     data-portal-table-selection="false"
     data-cap-base-url="<?= $esc($capabilityBase) ?>"
     data-cap-view-mode="<?= $isDetailView ? 'detail' : 'directory' ?>">

    <?php if ($isDetailView): ?>
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
            <div class="d-flex flex-wrap align-items-center gap-2">
                <span class="badge rounded-pill <?= $screenCanWrite ? 'bg-primary text-white' : 'bg-secondary text-white' ?>">
                    <?= $screenCanWrite ? 'Administración habilitada' : 'Solo consulta' ?>
                </span>
                <?php if ($screenReadOnlyReason === 'own_position'): ?>
                    <span class="small text-body-secondary" role="status">Puedes consultar este puesto, pero no modificarlo porque podría ampliar tus propios permisos.</span>
                <?php elseif (!$screenCanWrite): ?>
                    <span class="small text-body-secondary" role="status">Acceso de consulta. Se requiere autorización administrativa global para modificar permisos.</span>
                <?php else: ?>
                    <span class="small text-body-secondary">Las denegaciones individuales prevalecen sobre el puesto; «Heredar del puesto» vuelve a aplicar el permiso del puesto.</span>
                <?php endif; ?>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <a href="<?= $esc($capabilityBase) ?>" class="btn btn-sm bg-primary-subtle text-primary d-inline-flex align-items-center" id="cap-back-to-directory">
                    <i class="ti ti-list me-1" aria-hidden="true"></i>Ver directorio de capacidades
                </a>
                <a href="<?= $esc($capabilityReturnUrl) ?>" class="btn btn-sm btn-outline-secondary d-inline-flex align-items-center">
                    <i class="ti ti-arrow-left me-1" aria-hidden="true"></i>Volver a Configuración
                </a>
            </div>
        </div>
        <?php require dirname(__DIR__, 3) . '/sistemas/partials/checador-capability-grants-panel.php'; ?>
    <?php else: ?>
        <section class="card mb-4" aria-labelledby="checador-capabilities-dir-title">
            <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <h4 class="card-title mb-0" id="checador-capabilities-dir-title">Directorio de permisos y capacidades</h4>
                    <span class="badge rounded-pill <?= $screenCanWrite ? 'bg-primary text-white' : 'bg-secondary text-white' ?>">
                        <?= $screenCanWrite ? 'Administración habilitada' : 'Solo consulta' ?>
                    </span>
                </div>
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <a href="<?= $esc($capabilityReturnUrl) ?>" class="btn btn-sm btn-outline-secondary d-inline-flex align-items-center">
                        <i class="ti ti-arrow-left me-1" aria-hidden="true"></i>Volver a Configuración
                    </a>
                </div>
            </div>

            <div class="card-body">
                <div class="small text-body-secondary mb-3">
                    <?php if ($systemsCapabilitySurface): ?>
                        Alcance administrativo: <strong class="text-body">Completo sobre las localidades configuradas del Checador</strong>. Las denegaciones individuales prevalecen sobre el puesto y cada operación valida nuevamente el permiso administrativo.
                        <span class="d-block mt-1">La administración de capacidades no autoriza incidencias laborales ni amplía por sí misma el acceso general a Recursos Humanos.</span>
                    <?php else: ?>
                        Estación en consulta: <strong class="text-body"><?= $selectedWorkplaceName !== '' ? $esc($selectedWorkplaceName) : 'Sin estación seleccionada' ?></strong>. Las concesiones de capacidades se administran globalmente.
                    <?php endif; ?>
                </div>

                <?php if (($directoryData['ok'] ?? false) !== true): ?>
                    <div class="alert alert-warning mb-0" role="alert">No fue posible cargar los puestos y usuarios autorizables.</div>
                <?php else: ?>
                    <!-- Pestañas institucionales: Puestos | Usuarios | Historial -->
                    <ul class="nav nav-tabs mb-3" id="checador-capabilities-tabs" role="tablist">
                        <li class="nav-item" role="presentation">
                            <button class="nav-link active d-inline-flex align-items-center gap-2"
                                    id="cap-tab-btn-positions"
                                    data-bs-toggle="tab"
                                    data-bs-target="#cap-tab-positions"
                                    data-cap-tab="positions"
                                    type="button"
                                    role="tab"
                                    aria-controls="cap-tab-positions"
                                    aria-selected="true">
                                <i class="ti ti-users-group" aria-hidden="true"></i>
                                <span>Puestos</span>
                                <span class="badge rounded-pill bg-primary-subtle text-primary"><?= count($positions) ?></span>
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link d-inline-flex align-items-center gap-2"
                                    id="cap-tab-btn-users"
                                    data-bs-toggle="tab"
                                    data-bs-target="#cap-tab-users"
                                    data-cap-tab="users"
                                    type="button"
                                    role="tab"
                                    aria-controls="cap-tab-users"
                                    aria-selected="false">
                                <i class="ti ti-user-shield" aria-hidden="true"></i>
                                <span>Usuarios</span>
                                <span class="badge rounded-pill bg-primary-subtle text-primary"><?= count($users) ?></span>
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link d-inline-flex align-items-center gap-2"
                                    id="cap-tab-btn-history"
                                    data-bs-toggle="tab"
                                    data-bs-target="#cap-tab-history"
                                    data-cap-tab="history"
                                    type="button"
                                    role="tab"
                                    aria-controls="cap-tab-history"
                                    aria-selected="false">
                                <i class="ti ti-history" aria-hidden="true"></i>
                                <span>Historial</span>
                                <span class="badge rounded-pill bg-secondary-subtle text-secondary"><?= count($historyItems) ?></span>
                            </button>
                        </li>
                    </ul>

                    <div class="tab-content" id="checador-capabilities-tab-content">
                        <!-- Pestaña 1: Puestos -->
                        <div class="tab-pane fade show active" id="cap-tab-positions" role="tabpanel" aria-labelledby="cap-tab-btn-positions">
                            <?php if ($positions === []): ?>
                                <div class="text-center py-4 text-body-secondary">
                                    <i class="ti ti-users-minus fs-7 d-block mb-2" aria-hidden="true"></i>
                                    <p class="fw-semibold text-body mb-1">Sin puestos aplicables</p>
                                    <p class="small mb-0">No hay puestos activos aplicables al catálogo de capacidades.</p>
                                </div>
                            <?php else: ?>
                                <div class="datatables">
                                    <div class="table-responsive">
                                        <table id="cap-positions-table"
                                               class="table table-striped table-bordered align-middle mb-0 w-100 portal-table"
                                               data-portal-table-selection="false">
                                            <thead>
                                                <tr>
                                                    <th scope="col">Puesto</th>
                                                    <th scope="col" class="text-nowrap">Acceso</th>
                                                    <th scope="col" class="text-center text-nowrap" style="width: 1%;">Acciones</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                            <?php foreach ($positions as $position): ?>
                                                <?php
                                                $posId = (int) ($position['id'] ?? 0);
                                                $posName = (string) ($position['name'] ?? '');
                                                $posCanManage = !empty($position['can_manage']);
                                                $posReason = (string) ($position['read_only_reason'] ?? '');
                                                $posHref = $capabilityBase . '/puestos/' . $posId;
                                                ?>
                                                <tr>
                                                    <td>
                                                        <div class="fw-semibold text-body"><?= $esc($posName) ?></div>
                                                        <?php if ($posReason === 'own_position'): ?>
                                                            <div class="small text-body-secondary">No puedes administrar tu propio puesto.</div>
                                                        <?php elseif ($posReason === 'read_only_administrator'): ?>
                                                            <div class="small text-body-secondary">Tu acceso administrativo es de consulta.</div>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td class="text-nowrap">
                                                        <span class="badge rounded-pill <?= $posCanManage ? 'bg-success text-white' : 'bg-secondary text-white' ?>">
                                                            <?= $posCanManage ? 'Administrable' : 'Solo consulta' ?>
                                                        </span>
                                                    </td>
                                                    <td class="text-center text-nowrap">
                                                        <div class="dropdown dropstart">
                                                            <a class="pointer text-body" role="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Acciones para <?= $esc($posName) ?>">
                                                                <i class="ti ti-dots-vertical fs-5" aria-hidden="true"></i>
                                                            </a>
                                                            <ul class="dropdown-menu">
                                                                <li>
                                                                    <a class="dropdown-item" href="<?= $esc($posHref) ?>" data-cap-detail-link>
                                                                        <i class="ti ti-shield-lock me-2 text-primary" aria-hidden="true"></i>Consultar capacidades
                                                                    </a>
                                                                </li>
                                                            </ul>
                                                        </div>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            <?php endif; ?>
                        </div>

                        <!-- Pestaña 2: Usuarios -->
                        <div class="tab-pane fade" id="cap-tab-users" role="tabpanel" aria-labelledby="cap-tab-btn-users">
                            <?php if ($users === []): ?>
                                <div class="text-center py-4 text-body-secondary">
                                    <i class="ti ti-user-off fs-7 d-block mb-2" aria-hidden="true"></i>
                                    <p class="fw-semibold text-body mb-1">Sin usuarios aplicables</p>
                                    <p class="small mb-0">No hay usuarios activos en puestos aplicables al catálogo.</p>
                                </div>
                            <?php else: ?>
                                <div class="row g-2 align-items-end mb-3">
                                    <div class="col-12 col-md-6 col-lg-5">
                                        <label class="form-label small fw-semibold mb-1" for="cap-users-search">Buscar usuario</label>
                                        <div class="input-group input-group-sm">
                                            <span class="input-group-text bg-body-tertiary"><i class="ti ti-search" aria-hidden="true"></i></span>
                                            <input type="search"
                                                   class="form-control"
                                                   id="cap-users-search"
                                                   placeholder="Nombre, usuario o número de cuenta…"
                                                   autocomplete="off">
                                        </div>
                                    </div>
                                    <div class="col-12 col-sm-7 col-md-4 col-lg-4">
                                        <label class="form-label small fw-semibold mb-1" for="cap-users-position-filter">Filtrar por puesto</label>
                                        <select class="form-select form-select-sm" id="cap-users-position-filter">
                                            <option value="">Todos los puestos</option>
                                            <?php foreach ($userPositionOptions as $posOpt): ?>
                                                <option value="<?= $esc($posOpt) ?>"><?= $esc($posOpt) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-12 col-sm-5 col-md-2 col-lg-auto">
                                        <button type="button" class="btn btn-sm btn-outline-secondary d-none" id="cap-users-clear-btn">
                                            <i class="ti ti-filter-off me-1" aria-hidden="true"></i>Limpiar
                                        </button>
                                    </div>
                                </div>

                                <div class="datatables">
                                    <div class="table-responsive">
                                        <table id="cap-users-table"
                                               class="table table-striped table-bordered align-middle mb-0 w-100 portal-table"
                                               data-portal-table-selection="false">
                                            <thead>
                                                <tr>
                                                    <th scope="col">Usuario</th>
                                                    <th scope="col">Puesto</th>
                                                    <th scope="col" class="text-center text-nowrap" style="width: 1%;">Acciones</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                            <?php foreach ($users as $user): ?>
                                                <?php
                                                $uId = (int) ($user['id'] ?? 0);
                                                $uName = trim((string) ($user['name'] ?? ''));
                                                $uUsername = trim((string) ($user['username'] ?? ''));
                                                $uPos = trim((string) ($user['position_name'] ?? ''));
                                                $uHref = $capabilityBase . '/usuarios/' . $uId;
                                                $uMeta = $uUsername !== '' ? '@' . $uUsername . ' · Cuenta #' . $uId : 'Cuenta #' . $uId;
                                                $uSearchText = trim($uName . ' ' . $uUsername . ' #' . $uId . ' ' . $uId);
                                                ?>
                                                <tr data-user-search="<?= $esc($uSearchText) ?>" data-user-position="<?= $esc($uPos) ?>">
                                                    <td>
                                                        <div class="fw-semibold text-body"><?= $esc($uName !== '' ? $uName : 'Usuario registrado') ?></div>
                                                        <div class="small text-body-secondary"><?= $esc($uMeta) ?></div>
                                                    </td>
                                                    <td class="text-nowrap"><?= $esc($uPos !== '' ? $uPos : '—') ?></td>
                                                    <td class="text-center text-nowrap">
                                                        <div class="dropdown dropstart">
                                                            <a class="pointer text-body" role="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Acciones para <?= $esc($uName !== '' ? $uName : ('Cuenta #' . $uId)) ?>">
                                                                <i class="ti ti-dots-vertical fs-5" aria-hidden="true"></i>
                                                            </a>
                                                            <ul class="dropdown-menu">
                                                                <li>
                                                                    <a class="dropdown-item" href="<?= $esc($uHref) ?>" data-cap-detail-link>
                                                                        <i class="ti ti-shield-lock me-2 text-primary" aria-hidden="true"></i>Consultar capacidades
                                                                    </a>
                                                                </li>
                                                            </ul>
                                                        </div>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            <?php endif; ?>
                        </div>

                        <!-- Pestaña 3: Historial -->
                        <div class="tab-pane fade" id="cap-tab-history" role="tabpanel" aria-labelledby="cap-tab-btn-history">
                            <?php if (($globalHistory['status'] ?? '') === 'unavailable'): ?>
                                <div class="alert alert-warning mb-0" role="status">El historial de cambios no está disponible.</div>
                            <?php elseif ($historyItems === []): ?>
                                <div class="text-center py-4 text-body-secondary">
                                    <i class="ti ti-history-off fs-7 d-block mb-2" aria-hidden="true"></i>
                                    <p class="fw-semibold text-body mb-1">Sin cambios registrados</p>
                                    <p class="small mb-0">No hay cambios registrados en el historial de capacidades.</p>
                                </div>
                            <?php else: ?>
                                <div class="datatables">
                                    <div class="table-responsive">
                                        <table id="cap-history-table"
                                               class="table table-striped table-bordered align-middle mb-0 w-100 portal-table"
                                               data-portal-table-selection="false">
                                            <thead>
                                                <tr>
                                                    <th scope="col" class="text-nowrap">Fecha y hora</th>
                                                    <th scope="col">Administrador</th>
                                                    <th scope="col">Aplica a</th>
                                                    <th scope="col">Capacidad</th>
                                                    <th scope="col" class="text-nowrap">Decisión</th>
                                                    <th scope="col">Motivo</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                            <?php foreach ($historyItems as $event): ?>
                                                <?php $rawAction = (string) ($event['action'] ?? ''); ?>
                                                <tr>
                                                    <td class="text-nowrap" data-order="<?= $esc((string) ($event['created_at_utc'] ?? '')) ?>">
                                                        <?= $esc($formatLocalDateTime($event['created_at_utc'] ?? '')) ?>
                                                    </td>
                                                    <td><?= $esc($event['actor_name'] ?? 'Usuario registrado') ?></td>
                                                    <td><?= $esc($formatPrincipal((string) ($event['principal_type'] ?? ''), $event['principal_id'] ?? 0)) ?></td>
                                                    <td><?= $esc($formatPermissionKey((string) ($event['permission_key'] ?? ''))) ?></td>
                                                    <td class="text-nowrap">
                                                        <span class="badge rounded-pill <?= $esc($actionBadgeClass($rawAction)) ?>">
                                                            <?= $esc($formatCapabilityAction($rawAction)) ?>
                                                        </span>
                                                    </td>
                                                    <td><?= $esc($event['reason'] ?? '') ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </section>
    <?php endif; ?>
</div>
