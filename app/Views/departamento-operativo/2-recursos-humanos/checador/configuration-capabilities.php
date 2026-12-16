<?php

declare(strict_types=1);

$directoryData = is_array($directory ?? null) ? $directory : [];
$positions = is_array($directoryData['positions'] ?? null) ? $directoryData['positions'] : [];
$users = is_array($directoryData['users'] ?? null) ? $directoryData['users'] : [];
$selectedWorkplaceName = trim((string) ($selectedWorkplaceName ?? ''));
$principalType = is_string($principalType ?? null) ? $principalType : null;
$principalId = is_int($principalId ?? null) ? $principalId : null;
$esc = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$capabilityBase = '/departamento-operativo/recursos-humanos/checador/configuracion/permisos-capacidades';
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
foreach ($users as $usr) {
    $uid = (int) ($usr['id'] ?? 0);
    if ($uid > 0) {
        $userNameById[$uid] = (string) ($usr['name'] ?? '');
    }
}
$permissionKeyLabels = [
    'checador.incidencias.crear' => 'Crear incidencias',
    'checador.incidencias.corregir' => 'Corregir incidencias',
    'checador.incidencias.autorizar' => 'Autorizar incidencias',
    'checador.incidencias.rechazar' => 'Rechazar incidencias',
    'checador.incidencias.revocar' => 'Revocar incidencias',
    'checador.incidencias.configurar_responsabilidades' => 'Configurar responsabilidades',
    'checador.configuracion.asistencia.editar' => 'Editar reglas de asistencia',
    'checador.configuracion.incidencias_autorizacion.editar' => 'Editar autorización de incidencias',
    'checador.configuracion.puestos.editar' => 'Administrar puestos',
    'checador.configuracion.periodos.editar' => 'Configurar periodos laborales',
    'checador-v2-dispositivos.leer' => 'Consultar lectores',
    'checador-v2-dispositivos.vincular' => 'Vincular lectores',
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
    'ALLOW', 'GRANT', 'GRANTED', 'PERMIT', 'CREATED' => 'Permitido',
    'DENY', 'DENIED' => 'Denegado',
    'REVOKE', 'REVOKED' => 'Revocado',
    'INHERIT', 'INHERITED', 'DELETE', 'DELETED', 'RESET' => 'Heredar del puesto',
    'UPDATED' => 'Actualizado',
    default => $action !== '' ? ucfirst(mb_strtolower(str_replace('_', ' ', $action), 'UTF-8')) : '—',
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
?>

<style>
    #checador-capabilities-page table thead th { background-color: var(--bs-tertiary-bg); color: var(--bs-body-color); }
    html[data-bs-theme="dark"] #checador-capabilities-page .btn-light { background-color: var(--bs-tertiary-bg); border-color: var(--bs-border-color) !important; color: var(--bs-body-color) !important; }
    html[data-bs-theme="dark"] #checador-capabilities-page .btn-light:hover { background-color: var(--bs-secondary-bg); }
</style>

<div id="checador-capabilities-page" class="mt-2 mb-5" data-portal-table-selection="false">
    <section class="card border shadow-sm mb-3" aria-label="Navegación y alcance de permisos y capacidades">
        <div class="card-body py-3 px-3 px-lg-4 d-flex flex-wrap align-items-center justify-content-between gap-3">
            <div>
                <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                    <span class="badge rounded-pill <?= $screenCanWrite ? 'bg-primary-subtle text-primary border border-primary-subtle' : 'bg-secondary-subtle text-secondary' ?> fw-semibold">
                        <?= $screenCanWrite ? 'Administración habilitada' : 'Solo consulta' ?>
                    </span>
                </div>
                <?php if ($screenReadOnlyReason === 'own_position'): ?>
                    <p class="small text-body-secondary mb-0" role="status">Puedes consultar este puesto, pero no modificarlo porque eso podría ampliar tus propios permisos.</p>
                <?php elseif (!$screenCanWrite): ?>
                    <p class="small text-body-secondary mb-0" role="status">Acceso de consulta. Para modificar permisos se requiere autorización administrativa global.</p>
                <?php else: ?>
                    <p class="small text-body-secondary mb-0">Las denegaciones individuales prevalecen sobre el puesto; «Heredar del puesto» vuelve a aplicar el permiso del puesto.</p>
                <?php endif; ?>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <?php if ($principalType !== null && $principalId !== null): ?>
                    <a href="<?= $esc($capabilityBase) ?>" class="btn btn-sm btn-outline-primary fw-semibold">
                        <i class="ti ti-list me-1" aria-hidden="true"></i>Ver directorio de capacidades
                    </a>
                <?php endif; ?>
                <a href="/departamento-operativo/recursos-humanos/checador/configuracion" class="btn btn-sm btn-light border text-body fw-semibold">
                    <i class="ti ti-arrow-left me-1" aria-hidden="true"></i>Volver a Configuración
                </a>
            </div>
        </div>
    </section>

    <section class="card border shadow-sm mb-3" aria-label="Contexto de estación y alcance de permisos">
        <div class="card-body py-3 px-3 px-lg-4">
            <p class="mb-1">Estación seleccionada para consulta:
                <strong><?= $selectedWorkplaceName !== '' ? $esc($selectedWorkplaceName) : 'Sin estación seleccionada' ?></strong>
            </p>
            <p class="small text-body-secondary mb-0">Las concesiones de capacidades se administran globalmente. Cambiar la estación no crea ni modifica permisos; cada operación vuelve a validar el acceso y el alcance autorizado de la localidad.</p>
        </div>
    </section>

    <?php if (is_array($capabilitiesFeedback ?? null)): ?>
        <?php
        $feedbackCode = (string) ($capabilitiesFeedback['code'] ?? '');
        $feedbackMessages = [
            'saved' => 'El permiso se guardó correctamente.',
            'invalid_input' => 'Revisa la capacidad, decisión y motivo. No incluyas contraseñas ni claves confidenciales.',
            'principal_unavailable' => 'El puesto o usuario ya no está activo.',
            'administrator_permission_denied' => 'No tienes permiso para administrar estas capacidades.',
            'principal_out_of_scope' => 'No puedes asignar capacidades a tu propio usuario o puesto.',
            'capability_not_applicable' => 'La capacidad seleccionada no aplica a este puesto.',
            'already_inherited' => 'El permiso individual ya hereda el permiso del puesto.',
            'state_stale' => 'El permiso cambió desde que abriste esta pantalla. Actualiza e inténtalo nuevamente.',
            'grant_schema_unavailable' => 'Esta configuración no está disponible en este momento; no se guardaron cambios.',
            'audit_schema_pending' => 'El guardado está temporalmente bloqueado en este entorno; no se guardaron cambios.',
            'permission_write_unavailable' => 'No se pudo confirmar el cambio; no se guardaron modificaciones.',
        ];
        ?>
        <div class="alert <?= !empty($capabilitiesFeedback['ok']) ? 'alert-success' : 'alert-warning' ?>" role="status">
            <?= $esc($feedbackMessages[$feedbackCode] ?? 'No fue posible completar el cambio de permiso.') ?>
        </div>
    <?php endif; ?>

    <?php if ($principalType !== null && $principalId !== null && is_array($capabilitiesPanel ?? null)): ?>
        <?php require dirname(__DIR__, 3) . '/sistemas/partials/checador-capability-grants-panel.php'; ?>
    <?php else: ?>
        <?php if (($directoryData['ok'] ?? false) !== true): ?>
            <div class="alert alert-warning" role="alert">No fue posible cargar los puestos y usuarios autorizables.</div>
        <?php else: ?>
            <div class="row row-cols-1 row-cols-xl-2 g-3">
                <div class="col">
                    <section class="card border shadow-sm h-100">
                        <div class="card-header bg-primary text-white d-flex align-items-center gap-2">
                            <i class="ti ti-users-group" aria-hidden="true"></i>
                            <h2 class="h6 mb-0 text-white">Administración por puesto</h2>
                        </div>
                        <div class="card-body">
                            <?php if ($positions === []): ?>
                                <div class="border rounded-3 p-4 text-center bg-body-tertiary">
                                    <i class="ti ti-users-minus fs-1 text-body-secondary d-block mb-2" aria-hidden="true"></i>
                                    <p class="fw-semibold mb-1">Sin puestos aplicables</p>
                                    <p class="small text-body-secondary mb-0">No hay puestos activos aplicables al catálogo de capacidades.</p>
                                </div>
                            <?php else: ?>
                                <div class="table-responsive">
                                    <table class="table table-sm table-striped table-bordered table-hover align-middle mb-0 w-100 portal-table" data-portal-table-selection="false">
                                        <thead><tr><th>Puesto</th><th class="text-end">Acción</th></tr></thead>
                                        <tbody><?php foreach ($positions as $position): ?>
                                            <tr>
                                                <td>
                                                    <div class="d-flex flex-wrap align-items-center gap-2">
                                                        <span><?= $esc($position['name'] ?? '') ?></span>
                                                        <?php if (empty($position['can_manage'])): ?>
                                                            <span class="badge bg-secondary-subtle text-secondary">Solo consulta</span>
                                                        <?php endif; ?>
                                                    </div>
                                                    <?php if (($position['read_only_reason'] ?? null) === 'own_position'): ?>
                                                        <span class="small text-body-secondary d-block mt-1">No puedes administrar tu propio puesto.</span>
                                                    <?php elseif (($position['read_only_reason'] ?? null) === 'read_only_administrator'): ?>
                                                        <span class="small text-body-secondary d-block mt-1">Tu acceso administrativo es de consulta.</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="text-end"><a class="btn btn-sm btn-outline-primary fw-semibold" href="<?= $esc($capabilityBase . '/puestos/' . (int) ($position['id'] ?? 0)) ?>">Consultar capacidades</a></td>
                                            </tr>
                                        <?php endforeach; ?></tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                        </div>
                    </section>
                </div>
                <div class="col">
                    <section class="card border shadow-sm h-100">
                        <div class="card-header bg-primary text-white d-flex align-items-center gap-2">
                            <i class="ti ti-user-shield" aria-hidden="true"></i>
                            <h2 class="h6 mb-0 text-white">Administración por usuario</h2>
                        </div>
                        <div class="card-body">
                            <?php if ($users === []): ?>
                                <div class="border rounded-3 p-4 text-center bg-body-tertiary">
                                    <i class="ti ti-user-off fs-1 text-body-secondary d-block mb-2" aria-hidden="true"></i>
                                    <p class="fw-semibold mb-1">Sin usuarios aplicables</p>
                                    <p class="small text-body-secondary mb-0">No hay usuarios activos en puestos aplicables al catálogo.</p>
                                </div>
                            <?php else: ?>
                                <div class="table-responsive">
                                    <table class="table table-sm table-striped table-bordered table-hover align-middle mb-0 w-100 portal-table" data-portal-table-selection="false">
                                        <thead><tr><th>Usuario</th><th>Puesto</th><th class="text-end">Acción</th></tr></thead>
                                        <tbody><?php foreach ($users as $user): ?>
                                            <tr>
                                                <td><?= $esc($user['name'] ?? '') ?></td>
                                                <td><?= $esc($user['position_name'] ?? '') ?></td>
                                                <td class="text-end"><a class="btn btn-sm btn-outline-primary fw-semibold" href="<?= $esc($capabilityBase . '/usuarios/' . (int) ($user['id'] ?? 0)) ?>">Consultar capacidades</a></td>
                                            </tr>
                                        <?php endforeach; ?></tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                        </div>
                    </section>
                </div>
            </div>
            <?php $globalHistory = is_array($directoryData['history'] ?? null) ? $directoryData['history'] : ['status' => 'unavailable', 'items' => []]; ?>
            <?php if (($globalHistory['status'] ?? '') === 'ready'): ?>
                <section class="card border shadow-sm mt-4">
                    <div class="card-header bg-primary text-white d-flex align-items-center gap-2"><i class="ti ti-history" aria-hidden="true"></i><h2 class="h6 mb-0 text-white">Historial de cambios de capacidades</h2></div>
                    <div class="card-body">
                        <?php if (($globalHistory['items'] ?? []) === []): ?>
                            <div class="border rounded-3 p-4 text-center bg-body-tertiary">
                                <i class="ti ti-history-off fs-1 text-body-secondary d-block mb-2" aria-hidden="true"></i>
                                <p class="fw-semibold mb-1">Sin cambios registrados</p>
                                <p class="small text-body-secondary mb-0">No hay cambios registrados en el historial de capacidades.</p>
                            </div>
                        <?php else: ?>
                            <div class="table-responsive"><table class="table table-sm table-striped table-bordered table-hover align-middle mb-0" data-portal-table-selection="false">
                                <thead><tr><th>Fecha y hora</th><th>Administrador</th><th>Aplica a</th><th>Capacidad</th><th>Decisión</th><th>Motivo</th></tr></thead>
                                <tbody><?php foreach ($globalHistory['items'] as $event): ?>
                                    <tr>
                                        <td class="text-nowrap"><?= $esc($formatLocalDateTime($event['created_at_utc'] ?? '')) ?></td>
                                        <td><?= $esc($event['actor_name'] ?? 'Usuario registrado') ?></td>
                                        <td><?= $esc($formatPrincipal((string) ($event['principal_type'] ?? ''), $event['principal_id'] ?? 0)) ?></td>
                                        <td><?= $esc($formatPermissionKey((string) ($event['permission_key'] ?? ''))) ?></td>
                                        <td><?= $esc($formatCapabilityAction((string) ($event['action'] ?? ''))) ?></td>
                                        <td><?= $esc($event['reason'] ?? '') ?></td>
                                    </tr>
                                <?php endforeach; ?></tbody>
                            </table></div>
                        <?php endif; ?>
                    </div>
                </section>
            <?php elseif (($globalHistory['status'] ?? '') === 'unavailable'): ?>
                <div class="alert alert-warning mt-4" role="status">El historial de cambios no está disponible.</div>
            <?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>
</div>
