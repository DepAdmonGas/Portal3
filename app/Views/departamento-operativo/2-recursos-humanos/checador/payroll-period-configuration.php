<?php
$escape = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$cadenceLabel = static fn(string $value): string => match ($value) {
    'SEMANAL' => 'Semanal · jueves a miércoles',
    'QUINCENAL' => 'Quincenal · 1–15 y 16–fin de mes',
    default => 'Sin configurar',
};
$sourceLabel = static fn(string $value): string => match ($value) {
    'institutional' => 'Confirmada',
    'legacy_compatibility' => 'Referencia previa',
    default => 'Pendiente',
};
?>
<style>#checador-period-configuration .table-responsive { overflow-x: auto; overflow-y: clip; }</style>
<div id="checador-period-configuration" class="mt-2 mb-5"
     data-portal-table-selection="false"
     data-period-config data-save-url="<?= $escape($saveUrl ?? '') ?>"
     data-history-url="<?= $escape($historyUrl ?? '') ?>"
     data-csrf-token="<?= $escape($csrfToken ?? '') ?>"
     data-schema-availability="<?= $escape($schemaAvailability ?? 'unavailable') ?>">
    <section class="card border shadow-sm mb-3" aria-label="Resumen y navegación de periodos laborales">
        <div class="card-body py-3 px-3 px-lg-4 d-flex flex-wrap align-items-center justify-content-between gap-3">
            <div>
                <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                    <span class="badge rounded-pill bg-primary-subtle text-primary border border-primary-subtle fw-semibold"><?= $escape($roleLabel ?? '') ?></span>
                    <span class="small fw-semibold text-body-secondary">Configuración de periodos</span>
                </div>
                <p class="small text-body-secondary mb-0">Periodicidad de nómina vigente por localidad. El horario habitual se mantiene independiente.</p>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <a href="/departamento-operativo/recursos-humanos/checador/configuracion" class="btn btn-sm btn-light border text-body fw-semibold">
                    <i class="ti ti-arrow-left me-1" aria-hidden="true"></i>Volver a Configuración
                </a>
            </div>
        </div>
    </section>

    <section class="card border shadow-sm mb-3" aria-labelledby="period-config-title">
        <div class="card-header bg-primary text-white d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
                <h2 class="h5 mb-0 text-white" id="period-config-title"><i class="ti ti-calendar-cog me-1" aria-hidden="true"></i>Periodicidad por localidad</h2>
                <span class="small text-white-50">Semanal (jueves a miércoles) · Quincenal (1–15 y 16–fin de mes)</span>
            </div>
        </div>
        <div class="card-body">
            <?php if (($schemaAvailability ?? '') === 'missing'): ?>
                <div class="alert alert-warning py-2" role="status">La configuración de periodos aún no está habilitada en este entorno. Solo se muestra la referencia actual.</div>
            <?php elseif (($schemaAvailability ?? '') !== 'ready'): ?>
                <div class="alert alert-danger py-2" role="alert">No fue posible verificar la configuración de periodos en este momento.</div>
            <?php endif; ?>
            <div class="alert alert-danger py-2 d-none" role="alert" data-period-config-feedback></div>
            <?php if (($items ?? []) === []): ?>
                <div class="border rounded-3 p-4 text-center bg-body-tertiary" role="status">
                    <i class="ti ti-calendar-off fs-1 text-body-secondary d-block mb-2" aria-hidden="true"></i>
                    <p class="fw-semibold mb-1">Sin localidades autorizadas</p>
                    <p class="small text-body-secondary mb-0">No hay localidades disponibles dentro de tu alcance.</p>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-sm table-striped table-bordered align-middle mb-0 w-100 portal-table" data-portal-table-selection="false">
                        <caption class="visually-hidden">Periodicidad de nómina por localidad autorizada</caption>
                        <thead><tr>
                            <th scope="col">Localidad</th>
                            <th scope="col">Periodicidad vigente</th>
                            <th scope="col">Vigente desde</th>
                            <th scope="col">Próxima configuración</th>
                            <th scope="col">Estado</th>
                            <th scope="col" class="text-center">Acciones</th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($items as $item): ?>
                            <?php
                            $cadence = (string) ($item['cadence'] ?? '');
                            $configured = $cadence !== '';
                            $revision = (int) ($item['revision_no'] ?? 0);
                            ?>
                            <tr data-period-locality-row
                                data-locality-id="<?= (int) $item['locality_id'] ?>"
                                data-locality-name="<?= $escape($item['name']) ?>"
                                data-current-cadence="<?= $escape($cadence) ?>"
                                data-effective-from="<?= $escape($item['effective_from'] ?? '') ?>"
                                data-next-compatible="<?= $escape($item['next_compatible_date'] ?? '') ?>"
                                data-expected-revision="<?= $revision ?>">
                                <th scope="row"><?= $escape($item['name']) ?></th>
                                <td>
                                    <span class="badge rounded-pill <?= $configured ? 'bg-primary-subtle text-primary border border-primary-subtle' : 'bg-secondary-subtle text-secondary' ?> fw-semibold"><?= $escape($cadenceLabel($cadence)) ?></span>
                                    <?php if (($item['status'] ?? '') === 'legacy_compatibility'): ?><div class="small text-body-secondary mt-1">Pendiente de confirmación administrativa.</div><?php elseif (!$configured): ?><div class="small text-body-secondary mt-1">Sin periodicidad asignada.</div><?php endif; ?>
                                </td>
                                <td><?= $escape($item['effective_from'] ?? '') ?: '—' ?></td>
                                <td><?= $escape($item['effective_to_exclusive'] ?? '') ?: '—' ?></td>
                                <td><span class="badge rounded-pill <?= ($item['source'] ?? '') === 'institutional' ? 'bg-success-subtle text-success border border-success-subtle' : 'bg-body-tertiary border text-body-secondary' ?> fw-semibold"><?= $escape($sourceLabel((string) ($item['source'] ?? 'none'))) ?></span></td>
                                <td class="text-center text-nowrap">
                                    <div class="dropdown d-inline-block">
                                        <button type="button" class="btn btn-sm btn-outline-primary fw-semibold dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Acciones para <?= $escape($item['name']) ?>">
                                            Acciones
                                        </button>
                                        <ul class="dropdown-menu dropdown-menu-end shadow-sm">
                                            <?php if (!empty($item['can_edit'])): ?>
                                            <li>
                                                <button type="button" class="dropdown-item" data-period-config-open <?= ($schemaAvailability ?? '') !== 'ready' ? 'disabled' : '' ?>>
                                                    <i class="ti ti-edit text-primary me-2" aria-hidden="true"></i>Configurar
                                                </button>
                                            </li>
                                            <?php endif; ?>
                                            <li>
                                                <button type="button" class="dropdown-item" data-period-history-open>
                                                    <i class="ti ti-history text-body-secondary me-2" aria-hidden="true"></i>Ver historial
                                                </button>
                                            </li>
                                        </ul>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <div class="modal fade" id="period-configuration-modal" tabindex="-1" aria-labelledby="period-configuration-modal-title" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <form class="modal-content" data-period-config-form>
                <div class="modal-header modal-colored-header bg-primary text-white">
                    <h2 class="modal-title text-white h5" id="period-configuration-modal-title">Configurar periodicidad</h2>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
                </div>
                <div class="modal-body">
                    <p class="mb-3">Localidad: <strong data-period-config-locality></strong></p>
                    <input type="hidden" name="_csrf_token" value="<?= $escape($csrfToken ?? '') ?>">
                    <input type="hidden" name="locality_id">
                    <input type="hidden" name="expected_revision">
                    <input type="hidden" name="idempotency_key">
                    <div class="mb-3">
                        <label class="form-label" for="period-config-cadence">Periodicidad</label>
                        <select class="form-select" id="period-config-cadence" name="periodicity" required>
                            <option value="SEMANAL">Semanal · jueves a miércoles</option>
                            <option value="QUINCENAL">Quincenal · 1–15 y 16–fin de mes</option>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="period-config-effective-from">Fecha de vigencia</label>
                        <input class="form-control" type="date" id="period-config-effective-from" name="effective_from" min="<?= $escape($todayLocal ?? '') ?>" required>
                        <div class="form-text" data-period-transition-hint>El cambio debe iniciar en la fecha de inicio de un nuevo periodo.</div>
                    </div>
                    <div class="mb-0">
                        <label class="form-label" for="period-config-reason">Motivo</label>
                        <textarea class="form-control" id="period-config-reason" name="reason" rows="3" maxlength="500" required></textarea>
                    </div>
                    <div class="alert alert-danger d-none mt-3 mb-0" role="alert" data-period-config-form-error></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light border text-body fw-semibold" data-bs-dismiss="modal">Cancelar</button>
                    <button type="submit" class="btn btn-primary fw-semibold" data-period-config-submit>Guardar configuración</button>
                </div>
            </form>
        </div>
    </div>

    <div class="modal fade" id="period-history-modal" tabindex="-1" aria-labelledby="period-history-modal-title" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content">
            <div class="modal-header modal-colored-header bg-primary text-white"><h2 class="modal-title text-white h5" id="period-history-modal-title">Historial de periodicidad</h2><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button></div>
            <div class="modal-body"><div class="alert alert-info d-none" role="status" data-period-history-message></div><div data-period-history-content></div></div>
        </div></div>
    </div>
</div>
