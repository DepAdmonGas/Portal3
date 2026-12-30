<?php

declare(strict_types=1);

$esc = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$workplaces = is_array($workplaces ?? null) ? $workplaces : [];
$selectedWorkplaceId = (int) ($selectedWorkplaceId ?? 0);
$selectedWorkplaceName = (string) ($selectedWorkplaceName ?? '');
$selectedTimezone = (string) ($selectedTimezone ?? '');
$csrfToken = (string) ($csrfToken ?? '');
$baseUrl = (string) ($baseUrl ?? '');
$schemaReady = !empty($schemaReady);
$globalDirectory = !empty($globalDirectory);
$systemsDepartmentPolicy = !empty($systemsDepartmentPolicy);
$canLoadDirectory = $schemaReady && ($selectedWorkplaceId > 0 || $globalDirectory);
$renderTime12Control = static function (string $id, ?string $customAttribute = null, ?string $customDay = null) use ($esc): string {
    $hours = '<option value="">hh</option>';
    foreach (range(1, 12) as $hour) {
        $value = sprintf('%02d', $hour);
        $hours .= '<option value="' . $value . '">' . $value . '</option>';
    }
    $minutes = '<option value="">mm</option>';
    foreach (range(0, 59) as $minute) {
        $value = sprintf('%02d', $minute);
        $minutes .= '<option value="' . $value . '">' . $value . '</option>';
    }
    $extraAttribute = in_array($customAttribute, ['data-custom-entry', 'data-custom-exit', 'data-custom-meal-start', 'data-custom-meal-end'], true)
        ? ' ' . $customAttribute . '="' . $esc($customDay) . '"'
        : '';

    return '<div class="input-group input-group-sm time12-control" data-time12-control>'
        . '<select id="' . $esc($id) . '-hour" class="form-select time12-hour" data-time12-hour aria-label="Hora, de 01 a 12">' . $hours . '</select>'
        . '<span class="input-group-text" aria-hidden="true">:</span>'
        . '<select id="' . $esc($id) . '-minute" class="form-select time12-minute" data-time12-minute aria-label="Minutos, de 00 a 59">' . $minutes . '</select>'
        . '<select id="' . $esc($id) . '-period" class="form-select time12-period" data-time12-period aria-label="AM o PM"><option value="AM">AM</option><option value="PM">PM</option></select>'
        . '<input type="hidden" id="' . $esc($id) . '" data-time12-value value=""' . $extraAttribute . '>'
        . '</div>';
};
?>

<div id="checador-remote-attendance-root" class="mt-3 mb-4"
     data-workplace-id="<?= $selectedWorkplaceId ?>"
     data-actor-id="<?= (int) ($actorId ?? 0) ?>"
     data-workplace-name="<?= $esc($selectedWorkplaceName) ?>"
     data-workplace-today="<?= $esc($selectedToday ?? '') ?>"
     data-timezone="<?= $esc($selectedTimezone) ?>"
     data-global-directory="<?= $globalDirectory ? '1' : '0' ?>"
     data-technical-only="<?= !empty($technicalOnly) ? '1' : '0' ?>"
     data-systems-department-policy="<?= $systemsDepartmentPolicy ? '1' : '0' ?>"
     data-csrf-token="<?= $esc($csrfToken) ?>"
     data-base-url="<?= $esc($baseUrl) ?>"
     data-schema-ready="<?= $schemaReady ? '1' : '0' ?>">

    <?php if (!$schemaReady): ?>
        <div class="alert alert-warning text-body d-flex align-items-start gap-2 mb-3" role="alert">
            <i class="ti ti-database-exclamation fs-5 mt-1" aria-hidden="true"></i>
            <div>
                <strong>La configuración de asistencia remota está pendiente.</strong>
                <div class="small">Sistemas debe revisar la instalación antes de habilitar esta pantalla.</div>
            </div>
        </div>
    <?php endif; ?>

    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
        <div class="small text-body">
            <i class="ti ti-info-circle me-1 text-primary" aria-hidden="true"></i>
            <?php if (!empty($technicalOnly)): ?>
                <strong>Configuración técnica de cuentas Portal3.</strong>
                <span>Cada persona verifica su Telegram desde su propio perfil. Puedes consultar aquí el estado de vinculación.</span>
            <?php else: ?>
                <strong>La autorización y el horario se administran aquí.</strong>
                <span>Para registrar asistencia, la persona necesita una cuenta activa y Telegram verificado.</span>
            <?php endif; ?>
        </div>

        <div class="d-flex flex-wrap align-items-center gap-2 ms-auto">
            <?php if (!$globalDirectory): ?>
                <form method="get" action="<?= $esc($baseUrl) ?>" class="d-flex flex-wrap align-items-center gap-2">
                    <label for="remote-workplace" class="visually-hidden">Localidad autorizada</label>
                    <select id="remote-workplace" name="workplace_id" class="form-select form-select-sm" style="min-width: 200px;" required>
                        <option value="">Selecciona una localidad</option>
                        <?php foreach ($workplaces as $workplace): ?>
                            <?php $id = (int) ($workplace['id'] ?? 0); ?>
                            <option value="<?= $id ?>" <?= $id === $selectedWorkplaceId ? 'selected' : '' ?>><?= $esc($workplace['name'] ?? '') ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button class="btn btn-sm btn-outline-primary" type="submit">Consultar</button>
                </form>
            <?php endif; ?>

            <?php if ($canLoadDirectory): ?>
                <button type="button" class="btn bg-primary-subtle text-primary" data-bs-toggle="modal" data-bs-target="#remote-add-modal">
                    <i class="ti ti-plus me-1" aria-hidden="true"></i>Agregar personal
                </button>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($canLoadDirectory): ?>
        <div class="row g-2 align-items-end mb-2">
            <div class="col-12 col-sm-6 col-lg-4">
                <label for="remote-directory-status-filter" class="form-label small mb-1">Filtrar por estado:</label>
                <select id="remote-directory-status-filter" class="form-select form-select-sm">
                    <option value="">Todos los estados</option>
                    <option value="UNLINKED">Sin vincular</option>
                    <option value="TELEGRAM_PENDING">Pendiente de Telegram</option>
                    <option value="SCHEDULE_PENDING">Pendiente de horario</option>
                    <option value="AUTH_PENDING">Pendiente de autorización</option>
                    <option value="ENABLED">Habilitados</option>
                    <option value="REVOKED_EXPIRED">Revocados o vencidos</option>
                </select>
            </div>
            <div class="col-12 col-sm-6 col-lg-8 small text-muted">El filtro se aplica al directorio completo y conserva su paginación.</div>
        </div>
        <div id="remote-directory-message" class="alert d-none mb-3" role="status" aria-live="polite"></div>
        <div class="datatables mt-3 mb-3">
            <div class="table-responsive mb-2 overflow-x-auto overflow-y-hidden pb-3">
                <table id="remote-attendance-table"
                       class="table table-striped table-bordered align-middle w-100"
                       data-portal-table-selection="false">
                    <thead>
                        <tr>
                            <th>Colaborador</th>
                            <th>Localidad</th>
                            <th>Cuenta Portal3</th>
                            <th>Telegram</th>
                            <th>Horario laboral</th>
                            <th>Estado</th>
                            <th class="text-center td-small" style="width: 1%;">
                                <a class="text-muted"><i class="ti ti-dots-vertical fs-6" aria-hidden="true"></i></a>
                            </th>
                        </tr>
                    </thead>
                    <tbody></tbody>
                </table>
            </div>
        </div>
    <?php elseif ($selectedWorkplaceId > 0 || $globalDirectory): ?>
        <div class="alert alert-secondary border-0 text-center text-body py-4">
            El padrón no se mostrará hasta que estén instaladas las tablas requeridas de autorización remota.
        </div>
    <?php else: ?>
        <div class="alert alert-secondary border-0 text-center text-muted py-4">
            Selecciona una localidad autorizada para consultar su padrón.
        </div>
    <?php endif; ?>
</div>

<div class="modal fade" id="remote-add-modal" tabindex="-1" data-bs-backdrop="static" aria-labelledby="remote-add-title" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header bg-primary">
                <h4 class="modal-title text-white" id="remote-add-title"><i class="ti ti-settings me-1" aria-hidden="true"></i>Configurar asistencia remota</h4>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                <div id="remote-add-message" class="alert d-none mb-3" role="status" aria-live="polite"></div>
                <section id="remote-identity-section" class="border rounded-2 p-3 mb-3">
                    <h5 class="fs-4 fw-semibold mb-3">Empleado y cuenta Portal3</h5>
                    <div id="remote-identity-steps" class="row g-3">
                        <div id="remote-employee-selector-wrap" class="col-12">
                            <label for="remote-worker-select" class="form-label mb-1">* Empleado activo de RH:</label>
                            <div class="select2-modal-field"><select id="remote-worker-select" class="form-select"></select></div>
                            <div class="form-text">Busca por nombre, número o ID del personal RH. La identidad se selecciona expresamente.</div>
                        </div>
                        <div id="remote-selected-employee" class="col-12 small text-muted d-none"></div>
                        <div id="remote-account-options" class="col-12 d-none">
                            <fieldset>
                                <legend class="form-label mb-2">* Acceso a Portal3:</legend>
                                <div class="d-flex flex-wrap gap-3">
                                    <div class="form-check">
                                        <input class="form-check-input" type="radio" name="remote-account-mode" id="remote-account-mode-existing" value="existing" checked>
                                        <label class="form-check-label" for="remote-account-mode-existing">Vincular cuenta existente</label>
                                    </div>
                                    <div class="form-check">
                                        <input class="form-check-input" type="radio" name="remote-account-mode" id="remote-account-mode-create" value="create">
                                        <label class="form-check-label" for="remote-account-mode-create">Crear cuenta Portal3</label>
                                    </div>
                                </div>
                            </fieldset>
                        </div>
                        <div id="remote-account-existing-fields" class="col-12">
                            <label for="remote-account-select" class="form-label mb-1">Cuenta activa de Portal3:</label>
                            <div class="select2-modal-field"><select id="remote-account-select" class="form-select" disabled></select></div>
                            <div class="form-text">Busca por ID, nombre, usuario o puesto. No se selecciona una cuenta por coincidencia de nombre.</div>
                            <div id="remote-account-link-confirmation" class="alert alert-warning text-body small mt-3 mb-0 d-none">
                                <div id="remote-account-link-confirmation-summary" class="mb-2"></div>
                                <div class="form-check">
                                    <input id="remote-account-link-confirmed" class="form-check-input" type="checkbox">
                                    <label class="form-check-label" for="remote-account-link-confirmed">Confirmo que esta cuenta Portal3 debe vincularse con el registro de Personal RH mostrado.</label>
                                </div>
                            </div>
                            <div id="remote-link-account-message" class="small text-muted mt-3" role="status" aria-live="polite">Selecciona un empleado RH y una cuenta Portal3 para preparar la vinculación.</div>
                            <button type="button" id="remote-link-account" class="btn btn-primary mt-3" disabled>Vincular cuenta</button>
                        </div>
                        <div id="remote-account-create-fields" class="col-12 d-none">
                            <div class="row g-3">
                                <div class="col-12 col-lg-4">
                                    <label for="remote-account-username" class="form-label mb-1">* Usuario:</label>
                                    <input id="remote-account-username" class="form-control" type="text" minlength="3" maxlength="50" autocomplete="off" required>
                                </div>
                                <div class="col-12 col-lg-4">
                                    <label for="remote-account-password" class="form-label mb-1">* Contraseña inicial:</label>
                                    <input id="remote-account-password" class="form-control" type="password" minlength="8" maxlength="128" autocomplete="new-password" required>
                                </div>
                                <div class="col-12 col-lg-4">
                                    <label for="remote-account-password-confirmation" class="form-label mb-1">* Confirmar contraseña:</label>
                                    <input id="remote-account-password-confirmation" class="form-control" type="password" minlength="8" maxlength="128" autocomplete="new-password" required>
                                </div>
                                <div class="col-12"><div class="form-text">Esta cuenta tendrá acceso únicamente a Inicio, Mi asistencia, Perfil y cierre de sesión.</div></div>
                            </div>
                        </div>
                    </div>
                </section>
                <section id="remote-source-policy-section" class="border rounded-2 p-3 mb-3 d-none" aria-labelledby="remote-source-policy-heading">
                    <h5 class="fs-4 fw-semibold mb-2" id="remote-source-policy-heading">Modalidad de asistencia</h5>
                    <div id="remote-source-policy-context" class="alert bg-body-secondary border small text-body mb-3"></div>
                    <div id="remote-source-policy-current" class="alert alert-secondary text-body small mb-3" role="status" aria-live="polite">Consultando modalidad y vigencia…</div>
                    <div class="row g-3">
                        <div class="col-12 col-md-6">
                            <label for="remote-source-policy-mode" class="form-label mb-1">Modalidad de asistencia</label>
                            <select id="remote-source-policy-mode" class="form-select" disabled aria-describedby="remote-source-policy-status">
                                <option value="" selected>Selecciona una modalidad</option>
                                <option value="BIOMETRIC_ONLY">Solo lector biométrico</option>
                                <option value="REMOTE_ONLY">Asistencia remota</option>
                                <option value="MIXED">Lector biométrico y asistencia remota</option>
                            </select>
                        </div>
                        <div class="col-12 col-md-6">
                            <label for="remote-source-policy-validity" class="form-label mb-1">* Vigente desde</label>
                            <input id="remote-source-policy-validity" class="form-control" type="date" required disabled>
                        </div>
                        <div class="col-12 col-md-6">
                            <label for="remote-source-policy-approval" class="form-label mb-1">* Referencia de autorización</label>
                            <input id="remote-source-policy-approval" class="form-control" type="text" maxlength="80" pattern="[A-Za-z0-9._:/-]{8,80}" autocomplete="off" required disabled>
                        </div>
                        <div class="col-12">
                            <label for="remote-source-policy-reason" class="form-label mb-1">* Motivo</label>
                            <textarea id="remote-source-policy-reason" class="form-control" rows="2" maxlength="500" required disabled></textarea>
                        </div>
                        <div class="col-12">
                            <span class="form-label d-block mb-1">Historial</span>
                            <div id="remote-source-policy-history" class="small text-body-secondary" role="status" aria-live="polite">Aún no se consultó el historial.</div>
                        </div>
                        <div class="col-12 d-flex flex-wrap align-items-center gap-3">
                            <button type="button" id="remote-source-policy-save" class="btn btn-primary" disabled>Programar modalidad</button>
                            <div id="remote-source-policy-revoke-note" class="small text-body-secondary d-none" role="status">La opción para revocar una modalidad aún no está disponible.</div>
                        </div>
                        <div class="col-12"><div id="remote-source-policy-status" class="small text-body-secondary" role="status" aria-live="polite"></div></div>
                    </div>
                </section>
                <section id="remote-schedule-section" class="border rounded-2 p-3 mb-3 d-none">
                    <h5 class="fs-4 fw-semibold mb-2">Horario laboral</h5>
                    <div id="remote-schedule-access-message" class="alert alert-warning text-body d-none mb-3" role="status"></div>
                    <div id="remote-schedule-no-locality" class="alert alert-secondary text-body d-none mb-3" role="status">
                        El horario estará disponible cuando el expediente RH tenga una localidad vigente y verificable.
                    </div>
                    <section id="remote-schedule-fields" class="d-none">
                    <p class="small text-muted mb-3">Indica el turno y los días laborales. Los días restantes serán descansos.</p>
                    <div class="row g-2 align-items-end mb-3">
                        <div class="col-12 col-sm-4">
                            <label for="remote-schedule-effective-start" class="form-label mb-1">* Vigente desde:</label>
                            <input id="remote-schedule-effective-start" class="form-control form-control-sm" type="date" required>
                            <div id="remote-schedule-date-hint" class="form-text" aria-live="polite">El horario puede iniciar a partir de la fecha indicada.</div>
                        </div>
                        <div class="col-12 col-sm-4">
                            <label for="remote-schedule-entry-hour" class="form-label mb-1">* Entrada</label>
                            <?= $renderTime12Control('remote-schedule-entry') ?>
                        </div>
                        <div class="col-12 col-sm-4">
                            <label for="remote-schedule-exit-hour" class="form-label mb-1">* Salida</label>
                            <?= $renderTime12Control('remote-schedule-exit') ?>
                        </div>
                    </div>
                    <div class="row g-2 align-items-end mb-3">
                        <div class="col-12 col-lg-4">
                            <div class="form-check form-switch">
                                <input id="remote-schedule-meal-enabled" class="form-check-input" type="checkbox" role="switch">
                                <label for="remote-schedule-meal-enabled" class="form-check-label">Incluir horario de comida</label>
                            </div>
                        </div>
                        <div id="remote-schedule-meal-fields" class="col-12 col-lg-8 d-none">
                            <div class="row g-2">
                                <div class="col-12 col-sm-6">
                                    <label for="remote-schedule-meal-start-hour" class="form-label mb-1">* Salida a comer</label>
                                    <?= $renderTime12Control('remote-schedule-meal-start') ?>
                                </div>
                                <div class="col-12 col-sm-6">
                                    <label for="remote-schedule-meal-end-hour" class="form-label mb-1">* Regreso de comida</label>
                                    <?= $renderTime12Control('remote-schedule-meal-end') ?>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="mb-3">
                        <div class="form-label mb-2">* Días laborales:</div>
                        <div class="d-flex flex-wrap gap-2 mb-2">
                            <button type="button" class="btn btn-sm btn-outline-secondary" data-weekday-preset="weekdays">Lunes a viernes</button>
                            <button type="button" class="btn btn-sm btn-outline-secondary" data-weekday-preset="saturday">Lunes a sábado</button>
                        </div>
                        <div id="remote-schedule-weekday-buttons" class="d-flex flex-wrap gap-2" role="group" aria-label="Días laborales">
                            <?php foreach ([['LUNES', 'Lun'], ['MARTES', 'Mar'], ['MIERCOLES', 'Mié'], ['JUEVES', 'Jue'], ['VIERNES', 'Vie'], ['SABADO', 'Sáb'], ['DOMINGO', 'Dom']] as [$weekday, $label]): ?>
                                <input class="btn-check" type="checkbox" id="remote-schedule-day-<?= htmlspecialchars($weekday, ENT_QUOTES, 'UTF-8') ?>" data-main-weekday="<?= htmlspecialchars($weekday, ENT_QUOTES, 'UTF-8') ?>" autocomplete="off">
                                <label class="btn btn-outline-primary btn-sm" for="remote-schedule-day-<?= htmlspecialchars($weekday, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div id="remote-schedule-summary" class="small text-muted mb-3" aria-live="polite"></div>
                    <details id="remote-schedule-custom-details" class="border rounded-2 p-3 mb-3">
                        <summary class="fw-semibold">Seleccionar horario existente o personalizar días</summary>
                        <p class="small text-muted mt-2 mb-2">Conserva las asignaciones actuales. Puedes elegir un horario disponible en la localidad, aplicar el turno principal, marcar descanso o definir otro horario para un día.</p>
                        <button type="button" id="remote-schedule-apply-main" class="btn btn-sm btn-outline-primary mb-2">Aplicar horario principal a los días seleccionados</button>
                        <div id="remote-schedule-custom-content" class="mt-2 text-muted">Elige una opción para cada día que quieras cambiar.</div>
                    </details>
                    <div id="remote-schedule-mode-hint" class="small text-muted mb-3" aria-live="polite"></div>
                    <div id="remote-schedule-message" class="alert d-none mb-3" role="status" aria-live="polite"></div>
                    <button type="button" id="remote-schedule-retry" class="btn btn-sm btn-outline-primary d-none">Reintentar consulta</button>
                    <div class="mt-3"><button type="button" id="remote-schedule-save" class="btn btn-primary" disabled>Guardar horario</button></div>
                    </section>
                </section>

                <section id="remote-authorization-section" class="border rounded-2 p-3 mb-3 d-none">
                    <h5 class="fs-4 fw-semibold mb-2">Asistencia remota</h5>
                    <p class="small text-muted mb-3">La autorización administrativa puede registrarse antes de completar Telegram. Para marcar asistencia se requiere Telegram verificado.</p>
                    <div id="remote-authorization-fields">
                    <div class="row g-3">
                        <div class="col-12 col-md-6"><label for="remote-mode" class="form-label mb-1">* Vigencia:</label><select id="remote-mode" class="form-select"><option value="PERMANENT">Permanente · sin vencimiento</option><option value="TEMPORARY">Temporal</option></select></div>
                        <div class="col-12 col-md-6"><label for="remote-valid-from" class="form-label mb-1">* Vigente desde (hora local):</label><input id="remote-valid-from" class="form-control" type="datetime-local" step="60" required></div>
                        <div id="remote-valid-until-wrap" class="col-12 col-md-6 d-none"><label for="remote-valid-until" class="form-label mb-1">* Vigente hasta (límite exclusivo):</label><input id="remote-valid-until" class="form-control" type="datetime-local" step="60"></div>
                        <div class="col-12"><div id="remote-authorization-status" class="small text-muted" aria-live="polite"></div></div>
                    </div>
                    <div id="remote-authorization-action-message" class="small text-muted mt-3" role="status" aria-live="polite"></div>
                    <button type="button" id="remote-authorize-attendance" class="btn btn-primary mt-3">Autorizar asistencia remota</button>
                    </div>
                </section>

                <section id="remote-identity-management-panel" class="border rounded-2 p-3 mb-3 d-none">
                    <h5 class="fs-4 fw-semibold mb-3">Administrar vínculo Portal3</h5>
                    <div id="remote-identity-person" class="alert bg-body-secondary border small text-body mb-3"></div>
                    <div id="remote-identity-current" class="alert bg-body-secondary border small text-body mb-3"></div>
                    <div id="remote-identity-self-note" class="alert alert-info text-body small d-none" role="status">Para vincular tu propia cuenta, otra persona administradora autorizada debe realizar la operación.</div>
                    <div id="remote-identity-picker-wrap" class="mb-3 d-none">
                        <label for="remote-identity-account-select" class="form-label mb-1">Cuenta existente de Portal3:</label>
                        <div class="select2-modal-field"><select id="remote-identity-account-select" class="form-select"></select></div>
                        <div class="form-text">Busca por ID de usuario, nombre, nombre de usuario o puesto. El sistema no elige por coincidencia de nombre.</div>
                    </div>
                    <label for="remote-identity-reason" class="form-label mb-1">* Motivo administrativo:</label>
                    <textarea id="remote-identity-reason" class="form-control" rows="3" minlength="5" maxlength="500" placeholder="Indica por qué se vincula, cambia o desvincula esta cuenta"></textarea>
                    <div id="remote-identity-review" class="alert alert-warning text-body small mt-3 d-none" role="status" aria-live="polite"></div>
                    <div id="remote-identity-message" class="alert alert-danger text-body small mt-2 d-none" aria-live="polite"></div>
                    <div class="d-flex flex-wrap gap-2 mt-3">
                        <button type="button" id="remote-identity-change-mode" class="btn btn-outline-primary d-none">Cambiar cuenta vinculada</button>
                        <button type="button" id="remote-identity-unlink-mode" class="btn btn-outline-danger d-none">Desvincular cuenta</button>
                        <button type="button" id="remote-identity-prepare-link" class="btn btn-primary d-none">Revisar vinculación</button>
                        <button type="button" id="remote-identity-confirm-link" class="btn btn-primary d-none">Confirmar vinculación</button>
                        <button type="button" id="remote-identity-confirm-unlink" class="btn btn-danger d-none">Confirmar desvinculación</button>
                    </div>
                </section>

            </div>
            <div class="modal-footer">
                <button type="button" class="btn bg-primary-subtle text-primary" data-bs-dismiss="modal"><i class="ti ti-x me-1" aria-hidden="true"></i>Cerrar</button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="remote-revoke-modal" tabindex="-1" data-bs-backdrop="static" aria-labelledby="remote-revoke-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header bg-primary">
                <h4 class="modal-title text-white" id="remote-revoke-title">
                    <i class="ti ti-ban me-1" aria-hidden="true"></i>Revocar autorización remota
                </h4>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                <p id="remote-revoke-person" class="fw-semibold mb-3"></p>
                <label for="remote-revoke-reason" class="form-label mb-1">* Motivo de revocación:</label>
                <textarea id="remote-revoke-reason" class="form-control" rows="3" minlength="5" maxlength="500" placeholder="Indica el motivo operativo de la revocación"></textarea>
                <div id="remote-revoke-message" class="small text-danger mt-2" aria-live="polite"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn bg-danger-subtle text-danger" data-bs-dismiss="modal">
                    <i class="ti ti-x me-1" aria-hidden="true"></i>Cancelar
                </button>
                <button type="button" id="remote-confirm-revoke" class="btn btn-danger">
                    <i class="ti ti-ban me-1" aria-hidden="true"></i>Revocar autorización
                </button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="remote-history-modal" tabindex="-1" aria-labelledby="remote-history-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-scrollable modal-lg">
        <div class="modal-content">
            <div class="modal-header bg-primary">
                <h4 class="modal-title text-white" id="remote-history-title">
                    <i class="ti ti-history me-1" aria-hidden="true"></i>Historial de asistencia remota
                </h4>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                <div id="remote-history-content" class="text-muted">Selecciona Historial en una fila.</div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn bg-danger-subtle text-danger" data-bs-dismiss="modal">
                    <i class="ti ti-x me-1" aria-hidden="true"></i>Cerrar
                </button>
            </div>
        </div>
    </div>
</div>
