<?php
declare(strict_types=1);

$adminHistoryPanel = is_array($administrativePinPanel ?? null) ? $administrativePinPanel : [];
$adminHistoryRows = is_array($adminHistoryPanel['history'] ?? null) ? $adminHistoryPanel['history'] : [];
$adminCanRevoke = ($adminHistoryPanel['can_revoke'] ?? false) === true;
$adminBadgeClass = static fn(string $tone): string => match ($tone) {
    'primary' => 'bg-primary-subtle border border-primary-subtle',
    'success' => 'bg-success-subtle border border-success-subtle',
    'warning' => 'bg-warning-subtle border border-warning-subtle',
    'danger' => 'bg-danger-subtle border border-danger-subtle',
    'info' => 'bg-info-subtle border border-info-subtle',
    default => 'bg-body-secondary border',
};
?>
<section class="card mb-3" id="pin-history" aria-labelledby="pin-history-heading">
    <div class="card-header bg-primary text-white d-flex flex-wrap justify-content-between align-items-center gap-2">
        <h3 class="h5 text-white mb-0" id="pin-history-heading">Historial de PIN administrativo</h3>
    </div>
    <div class="card-body">
        <?php if (($adminHistoryPanel['ok'] ?? false) !== true): ?>
            <div class="alert alert-warning mb-0" role="status">El historial no está disponible; no se confirma que no existan registros.</div>
        <?php else: ?>
            <div class="datatables mt-3">
                <div class="table-responsive">
                    <table id="administrative-pin-history-table" class="table table-striped table-bordered mb-0 align-middle w-100" style="font-size: .82rem;" data-history-source="administrative" data-history-url="/departamento-operativo/recursos-humanos/checador/acceso-temporal" data-workplace-id="<?= (int)($selectedWorkplaceId ?? 0) ?>">
                        <caption class="visually-hidden">Historial de PIN administrativo de la estación seleccionada</caption>
                        <thead>
                            <tr>
                                <th scope="col">Fecha de emisión</th>
                                <th scope="col">Encargado</th>
                                <th scope="col">Checador</th>
                                <th scope="col">Estado del PIN</th>
                                <th scope="col">Sesión administrativa</th>
                                <th scope="col">Vencimiento del PIN</th>
                                <th scope="col">Vencimiento de la sesión</th>
                                <th scope="col" class="text-center"><span class="visually-hidden">Acciones</span><i class="ti ti-dots-vertical" aria-hidden="true"></i></th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($adminHistoryRows as $entry):
                            $pinStatus = \App\Services\ChecadorTemporaryAccessPresentation::administrativePinStatus($entry['state'] ?? '', $entry['expires_at_utc'] ?? '', (string)($adminHistoryPanel['as_of_utc'] ?? gmdate('Y-m-d H:i:s')));
                            $sessionStatus = \App\Services\ChecadorTemporaryAccessPresentation::administrativeSessionStatus($entry['session_state'] ?? null);
                            $issued = \App\Services\ChecadorTemporaryAccessPresentation::dateTime($entry['issued_at_utc'] ?? '');
                            $pinExpiry = \App\Services\ChecadorTemporaryAccessPresentation::dateTime($entry['expires_at_utc'] ?? '');
                            $sessionExpiry = \App\Services\ChecadorTemporaryAccessPresentation::dateTime($entry['session_expires_at_utc'] ?? '');
                            ?>
                            <tr>
                                <td><span title="Hora UTC"><?= $esc($issued['display']) ?></span></td>
                                <td><?= $esc($entry['actor_name'] ?? 'No disponible') ?></td>
                                <td><?= $esc(\App\Services\ChecadorTemporaryAccessPresentation::deviceName($entry['device_name'] ?? '')) ?></td>
                                <td><span class="badge checador-status-badge rounded-pill fw-semibold d-inline-flex align-items-center gap-1 text-body-emphasis <?= $esc($adminBadgeClass((string)$pinStatus['tone'])) ?>"><i class="ti ti-info-circle" aria-hidden="true"></i><?= $esc($pinStatus['label']) ?></span></td>
                                <td><span class="badge checador-status-badge rounded-pill fw-semibold d-inline-flex align-items-center gap-1 text-body-emphasis <?= $esc($adminBadgeClass((string)$sessionStatus['tone'])) ?>"><i class="ti ti-info-circle" aria-hidden="true"></i><?= $esc($sessionStatus['label']) ?></span></td>
                                <td><span title="Hora UTC"><?= $esc($pinExpiry['display']) ?></span></td>
                                <td><span title="Hora UTC"><?= $esc($sessionExpiry['display']) ?></span></td>
                                <td class="text-center">
                                    <?php if ($adminCanRevoke && ($entry['session_state'] ?? '') === 'ACTIVE' && is_string($entry['session_id'] ?? null)): ?>
                                        <div class="dropdown dropstart">
                                            <button class="btn btn-link text-body p-1" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Acciones del PIN administrativo"><i class="ti ti-dots-vertical" aria-hidden="true"></i></button>
                                            <ul class="dropdown-menu"><li class="px-3 py-2">
                                                <form method="post" action="/departamento-operativo/recursos-humanos/checador/configuracion/admin-session/<?= rawurlencode($entry['session_id']) ?>/revoke">
                                                    <input type="hidden" name="_csrf_token" value="<?= $esc(\App\Core\CsrfToken::token()) ?>"><input type="hidden" name="workplace_id" value="<?= (int)($selectedWorkplaceId ?? 0) ?>"><input type="hidden" name="return_to" value="acceso-temporal">
                                                    <label class="form-check small mb-2"><input class="form-check-input" type="checkbox" name="confirm_action" value="1" required> Confirmar revocación</label>
                                                    <button type="submit" class="dropdown-item text-danger p-0"><i class="ti ti-x me-2" aria-hidden="true"></i>Revocar sesión</button>
                                                </form>
                                            </li></ul>
                                        </div>
                                    <?php elseif ($adminCanRevoke && ($pinStatus['label'] ?? '') === 'Vigente' && ($entry['state'] ?? '') === 'PENDING' && is_string($entry['authorization_id'] ?? null)): ?>
                                        <div class="dropdown dropstart">
                                            <button class="btn btn-link text-body p-1" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Acciones del PIN administrativo"><i class="ti ti-dots-vertical" aria-hidden="true"></i></button>
                                            <ul class="dropdown-menu"><li class="px-3 py-2">
                                                <form method="post" action="/departamento-operativo/recursos-humanos/checador/configuracion/admin-pin/<?= rawurlencode($entry['authorization_id']) ?>/revoke">
                                                    <input type="hidden" name="_csrf_token" value="<?= $esc(\App\Core\CsrfToken::token()) ?>"><input type="hidden" name="workplace_id" value="<?= (int)($selectedWorkplaceId ?? 0) ?>"><input type="hidden" name="return_to" value="acceso-temporal">
                                                    <label class="form-check small mb-2"><input class="form-check-input" type="checkbox" name="confirm_action" value="1" required> Confirmar revocación</label>
                                                    <button type="submit" class="dropdown-item text-danger p-0"><i class="ti ti-x me-2" aria-hidden="true"></i>Revocar PIN</button>
                                                </form>
                                            </li></ul>
                                        </div>
                                    <?php else: ?><span class="small text-muted" aria-label="Sin acciones">—</span><?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endif; ?>
    </div>
</section>
