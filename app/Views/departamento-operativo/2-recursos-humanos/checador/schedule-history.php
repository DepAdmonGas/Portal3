<div id="container" class="mt-4 mb-5" data-portal-table-selection="false">
    <?php
    $returnHref = '/departamento-operativo/recursos-humanos/checador/asistencia';
    $historyHref = '/departamento-operativo/recursos-humanos/checador/horarios-turnos';
    $configurationHref = '/departamento-operativo/recursos-humanos/checador/configuracion';
    $catalogStatus = (string) ($templateCatalogStatus ?? 'unavailable');
    $csrfToken = '';
    try {
        if (session_status() === PHP_SESSION_ACTIVE || isset($_SESSION)) {
            $csrfToken = (string) \App\Core\CsrfToken::token();
        }
    } catch (\Throwable) {
        $csrfToken = '';
    }
    ?>

    <section class="card border shadow-sm mb-3" aria-label="Navegación de horarios y turnos">
        <div class="card-body py-3 px-3 px-lg-4 d-flex flex-wrap align-items-center justify-content-between gap-3">
            <div>
                <p class="fw-semibold mb-1">Catálogo permanente de horarios y turnos</p>
                <p class="small text-body-secondary mb-0">Consulta y administra plantillas globales, turnos por localidad, segmentos y vigencias.</p>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <a class="btn btn-sm btn-light border text-body fw-semibold" href="<?= htmlspecialchars($configurationHref, ENT_QUOTES, 'UTF-8') ?>">
                    <i class="ti ti-arrow-left me-1" aria-hidden="true"></i>Volver a Configuración
                </a>
                <a class="btn btn-sm btn-outline-primary fw-semibold" href="<?= htmlspecialchars($returnHref, ENT_QUOTES, 'UTF-8') ?>">
                    <i class="ti ti-calendar-check me-1" aria-hidden="true"></i>Asistencia del día
                </a>
                <?php if (($selectedWorkerId ?? null) !== null && ($selectedDate ?? '') !== ''): ?>
                    <form method="post" action="<?= htmlspecialchars($historyHref, ENT_QUOTES, 'UTF-8') ?>" class="m-0">
                        <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="worker_id" value="<?= (int) $selectedWorkerId ?>">
                        <input type="hidden" name="date" value="<?= htmlspecialchars((string) $selectedDate, ENT_QUOTES, 'UTF-8') ?>">
                        <button class="btn btn-sm btn-outline-primary fw-semibold" type="submit"><i class="ti ti-history me-1" aria-hidden="true"></i>Consultar historial</button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </section>

    <?php if (($demoMode ?? false) === true): ?>
        <div class="alert alert-warning" role="status">
            <strong>Modo de demostración activo.</strong>
            No se muestran horarios operativos en esta consulta.
        </div>
    <?php endif; ?>
    <?php if (is_array($feedback ?? null)): ?><div class="alert alert-<?= htmlspecialchars(in_array(($feedback['type'] ?? ''), ['success', 'info'], true) ? (string) $feedback['type'] : 'warning', ENT_QUOTES, 'UTF-8') ?>" role="status"><?= htmlspecialchars((string) ($feedback['message'] ?? ''), ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>

    <section class="card mb-4" id="m04-template-catalog" aria-labelledby="m04-template-catalog-heading"
        x-data="m04TurnCreation()"
        data-save-url="/departamento-operativo/recursos-humanos/checador/horarios-turnos/plantillas"
        data-customize-url="/departamento-operativo/recursos-humanos/checador/horarios-turnos/plantillas"
        data-edit-url="/departamento-operativo/recursos-humanos/checador/horarios-turnos/plantillas"
        data-edit-enabled="<?= !empty($canManageStationTemplates) ? '1' : '0' ?>"
        data-write-enabled="<?= !empty($templateWritesEnabled) ? '1' : '0' ?>"
        data-write-block-message="<?= htmlspecialchars((string) ($templateWriteBlockMessage ?? ''), ENT_QUOTES, 'UTF-8') ?>"
        data-workplace-id="<?= (int) ($selectedWorkplaceId ?? 0) ?>"
        data-workplace-name="<?= htmlspecialchars((string) ($selectedWorkplaceName ?? ''), ENT_QUOTES, 'UTF-8') ?>"
        data-csrf-token="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
        <div class="card-header bg-primary text-white d-flex align-items-center gap-2 gap-md-3">
            <span class="rounded-circle bg-white text-primary d-inline-flex align-items-center justify-content-center p-2" aria-hidden="true"><i class="ti ti-clock fs-5"></i></span>
            <div>
                <h2 class="h5 mb-0 text-white" id="m04-template-catalog-heading">Turnos disponibles</h2>
                <span class="small text-white-50">Horarios configurados para el centro seleccionado</span>
            </div>
            <?php if (!empty($canManageStationTemplates)): ?>
                <button type="button" class="btn btn-sm btn-light text-primary fw-semibold ms-auto" @click="openCreate()" id="m04-btn-new-template">
                    <i class="ti ti-plus me-1" aria-hidden="true"></i>Nuevo
                </button>
            <?php endif; ?>
        </div>
        <div class="card-body">
            <?php if (!empty($canManageStationTemplates) && empty($templateWritesEnabled)): ?>
                <div class="alert alert-warning py-2" role="status">
                    <i class="ti ti-lock me-1" aria-hidden="true"></i>
                    <?= htmlspecialchars((string) ($templateWriteBlockMessage ?? 'El modo demostración es de consulta.'), ENT_QUOTES, 'UTF-8') ?>
                </div>
            <?php endif; ?>
            <div class="alert alert-danger py-2 mb-3" role="alert" x-show="error" x-cloak x-text="error"></div>
            <div class="alert alert-warning py-2 mb-3" role="status" x-show="refreshWarning" x-cloak x-text="refreshWarning"></div>
            <div class="alert alert-success py-2 mb-3" role="status" x-show="success" x-cloak x-text="success"></div>

            <?php if ($catalogStatus === 'not_requested'): ?>
                <p class="mb-0 text-muted" role="status">Selecciona una estación o departamento autorizado para consultar sus horarios.</p>
            <?php elseif ($catalogStatus === 'database_error'): ?>
                <p class="mb-0 text-warning-emphasis" role="alert"><?= htmlspecialchars((string) ($templateCatalogMessage ?? 'No se pudieron consultar los horarios. Actualiza la página; si el problema continúa, contacta a soporte.'), ENT_QUOTES, 'UTF-8') ?></p>
            <?php elseif ($catalogStatus === 'render_error'): ?>
                <p class="mb-0 text-warning-emphasis" role="alert"><?= htmlspecialchars((string) ($templateCatalogMessage ?? 'No se pudieron procesar los horarios. Actualiza la página para intentarlo de nuevo.'), ENT_QUOTES, 'UTF-8') ?></p>
            <?php elseif ($catalogStatus === 'unavailable'): ?>
                <p class="mb-0 text-warning-emphasis" role="status"><?= htmlspecialchars((string) ($templateCatalogMessage ?? 'No se pudieron confirmar los horarios disponibles. Actualiza la página para intentarlo de nuevo.'), ENT_QUOTES, 'UTF-8') ?></p>
            <?php elseif ($catalogStatus === 'permission_denied'): ?>
                <p class="mb-0 text-warning-emphasis" role="status">No tienes autorización para consultar los horarios de este centro.</p>
            <?php elseif (($catalogStatus === 'partial') && ($scheduleTemplates ?? []) === []): ?>
                <p class="mb-0 text-warning-emphasis" role="status">La consulta no pudo confirmar los horarios disponibles.</p>
            <?php elseif (($scheduleTemplates ?? []) === [] && $catalogStatus === 'received'): ?>
                <p class="mb-0 text-muted" role="status">Aún no hay horarios configurados para este centro de trabajo.</p>
            <?php else: ?>
                <?php if ($catalogStatus === 'partial'): ?>
                    <p class="small text-warning-emphasis" role="status"><?= htmlspecialchars((string) ($templateCatalogMessage ?? 'La información de horarios puede estar incompleta.'), ENT_QUOTES, 'UTF-8') ?></p>
                <?php elseif ($catalogStatus === 'database_error'): ?>
                    <p class="small text-warning-emphasis" role="alert"><?= htmlspecialchars((string) ($templateCatalogMessage ?? 'No se pudieron consultar todos los horarios. Actualiza la página; si el problema continúa, contacta a soporte.'), ENT_QUOTES, 'UTF-8') ?></p>
                <?php endif; ?>
                <div class="datatables"><div class="table-responsive">
                    <table class="table table-striped table-bordered align-middle mb-0 w-100 portal-table" style="font-size: .82rem;" id="m04-template-table" data-portal-table-selection="false">
                        <caption class="visually-hidden">Horarios disponibles para el centro de trabajo seleccionado</caption>
                        <thead><tr>
                            <th scope="col">Turno</th>
                            <th scope="col">Entrada</th>
                            <th scope="col">Inicio de descanso</th>
                            <th scope="col">Fin de descanso</th>
                            <th scope="col">Salida final</th>
                            <th scope="col">Estado</th>
                            <?php if (!empty($canManageStationTemplates)): ?>
                                <th scope="col" class="text-center text-nowrap" data-m04-actions-header aria-label="Acciones">
                                    <span class="visually-hidden">Acciones</span><i class="ti ti-dots-vertical fs-6" aria-hidden="true"></i>
                                </th>
                            <?php endif; ?>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($scheduleTemplates as $template): ?>
                            <?php
                                $segments = is_array($template['segmentos'] ?? null) ? $template['segmentos'] : [];
                                usort($segments, static fn(array $a, array $b): int => (int) ($a['ordinal'] ?? 0) <=> (int) ($b['ordinal'] ?? 0));
                                $workSegments = array_values(array_filter($segments, static fn(array $segment): bool => strtoupper((string) ($segment['tipo_segmento'] ?? '')) === 'WORK'));
                                $breakSegments = array_values(array_filter($segments, static fn(array $segment): bool => strtoupper((string) ($segment['tipo_segmento'] ?? '')) === 'BREAK'));
                                $endpointMarkup = static function (array $segment, string $timeKey, string $offsetKey): string {
                                    $time = substr((string) ($segment[$timeKey] ?? ''), 0, 5);
                                    $offset = (int) ($segment[$offsetKey] ?? 0);
                                    return '<span data-m04-time24="' . htmlspecialchars($time, ENT_QUOTES, 'UTF-8') . '" data-m04-day-offset="' . $offset . '">' . htmlspecialchars($time, ENT_QUOTES, 'UTF-8') . '</span>';
                                };
                                $rawName = trim((string) ($template['nombre'] ?? ''));
                                $stationPrefix = trim((string) ($selectedWorkplaceName ?? ''));
                                $displayTemplateName = $rawName;
                                if ($stationPrefix !== '') {
                                    $quotedStation = preg_quote($stationPrefix, '/');
                                    $displayTemplateName = preg_replace('/\ALegacy\s+' . $quotedStation . '(?:\s*[—–\-:·]\s*|\s+)/iu', '', $displayTemplateName) ?? $displayTemplateName;
                                    $displayTemplateName = preg_replace('/\A' . $quotedStation . '\s*[—–\-:·]\s*/iu', '', $displayTemplateName) ?? $displayTemplateName;
                                }
                                $displayTemplateName = preg_replace('/\ALegacy\s+[^—–\-:·]+[—–\-:·]\s*/iu', '', $displayTemplateName) ?? $displayTemplateName;
                                $displayTemplateName = preg_replace('/\ALegacy(?:\s*[—–\-:·]\s*|\s+)/iu', '', $displayTemplateName) ?? $displayTemplateName;
                                $displayTemplateName = preg_replace('/\s*(?:[—–-]\s*)?\b\d{1,2}:\d{2}(?::\d{2})?\s*[—–-]\s*\d{1,2}:\d{2}(?::\d{2})?(?:\s*\(\+?\d+\s*d[ií]a\))?\s*\z/u', '', $displayTemplateName) ?? $displayTemplateName;
                                $displayTemplateName = trim(preg_replace('/[—–\-:·]\s*\z/u', '', $displayTemplateName) ?? $displayTemplateName);
                                if ($displayTemplateName === '' || strcasecmp($displayTemplateName, (string) ($template['clave'] ?? '')) === 0 || preg_match('/\ALegacy(?:\s+.*)?\z/iu', $displayTemplateName) === 1) {
                                    $fallbackName = trim(preg_replace('/\ALegacy\s*/iu', '', $rawName) ?? $rawName);
                                    $displayTemplateName = $fallbackName !== '' ? $fallbackName : 'Turno';
                                }
                            ?>
                            <tr data-template-key="<?= htmlspecialchars((string) ($template['clave'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" data-template-version="<?= (int) ($template['version'] ?? 0) ?>">
                                <th scope="row"><?= htmlspecialchars($displayTemplateName, ENT_QUOTES, 'UTF-8') ?></th>
                                <td><?= $workSegments !== [] ? $endpointMarkup($workSegments[0], 'hora_inicio_local', 'dia_offset_inicio') : '—' ?></td>
                                <td><?= $breakSegments !== [] ? implode('<br>', array_map(static fn(array $segment): string => $endpointMarkup($segment, 'hora_inicio_local', 'dia_offset_inicio'), $breakSegments)) : '—' ?></td>
                                <td><?= $breakSegments !== [] ? implode('<br>', array_map(static fn(array $segment): string => $endpointMarkup($segment, 'hora_fin_local', 'dia_offset_fin'), $breakSegments)) : '—' ?></td>
                                <td><?= $workSegments !== [] ? $endpointMarkup($workSegments[array_key_last($workSegments)], 'hora_fin_local', 'dia_offset_fin') : '—' ?></td>
                                <td><?= (int) ($template['es_activo'] ?? 0) === 1 ? '<span class="badge checador-status-badge rounded-pill fw-semibold d-inline-flex align-items-center gap-1 bg-success-subtle border border-success-subtle text-body-emphasis"><i class="ti ti-circle-check" aria-hidden="true"></i>Activa</span>' : '<span class="badge checador-status-badge rounded-pill fw-semibold d-inline-flex align-items-center gap-1 bg-body-secondary border text-body-emphasis"><i class="ti ti-minus" aria-hidden="true"></i>Inactiva</span>' ?></td>
                                <?php if (!empty($canManageStationTemplates)): ?>
                                    <td class="text-center">
                                        <?php if (strtoupper((string) ($template['scope'] ?? '')) === 'STATION'
                                            && (int) ($template['id_estacion'] ?? 0) === (int) ($selectedWorkplaceId ?? 0)
                                            && is_array($template['edit_fields'] ?? null)): ?>
                                            <?php
                                                $editData = ['key' => (string) $template['clave'], 'version' => (int) $template['version'],
                                                    'name' => $displayTemplateName, 'type' => (string) ($template['tipo_turno'] ?? 'REGULAR'),
                                                    'fields' => $template['edit_fields']];
                                                $editJson = json_encode($editData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
                                            ?>
                                            <div class="dropdown dropstart">
                                                <a class="pointer" data-bs-toggle="dropdown" aria-label="Opciones del turno" aria-expanded="false" role="button" tabindex="0">
                                                    <i class="ti ti-dots-vertical fs-6"></i>
                                                </a>
                                                <ul class="dropdown-menu">
                                                    <li><a class="dropdown-item pointer" href="#" data-m04-edit-template="<?= htmlspecialchars((string) $editJson, ENT_QUOTES, 'UTF-8') ?>">
                                                        <i class="ti ti-edit"></i> Editar
                                                    </a></li>
                                                </ul>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div></div>
            <?php endif; ?>
        </div>

        <?php if (!empty($globalScheduleTemplates) || !empty($globalTemplateError)): ?>
            <div class="card-body border-top">
                <h3 class="h6">Horarios globales</h3>
                <?php if (!empty($globalTemplateError)): ?><p class="text-warning-emphasis" role="alert"><?= htmlspecialchars((string) $globalTemplateError, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
                <?php if (!empty($globalScheduleTemplates)): ?>
                    <div class="datatables"><div class="table-responsive"><table id="m04-global-template-table" class="table table-striped table-bordered align-middle mb-0 w-100 portal-table" style="font-size: .82rem;" data-portal-table-selection="false">
                        <thead><tr><th>Horario</th><th>Disponibilidad</th><?php if (!empty($canManageStationTemplates)): ?><th data-m04-actions-header>Acciones</th><?php endif; ?></tr></thead>
                        <tbody><?php foreach ($globalScheduleTemplates as $global): ?>
                            <?php
                                $copy = $global['station_customization']['template'] ?? null;
                                $payload = null;
                                $action = '';
                                if (is_array($copy) && strtoupper((string) ($copy['scope'] ?? '')) === 'STATION'
                                    && (int) ($copy['id_estacion'] ?? 0) === (int) ($selectedWorkplaceId ?? 0)
                                    && is_array($copy['edit_fields'] ?? null)) {
                                    $payload = ['key' => (string) $copy['clave'], 'version' => (int) $copy['version'], 'name' => (string) $copy['nombre'], 'type' => (string) ($copy['tipo_turno'] ?? 'REGULAR'), 'fields' => $copy['edit_fields']];
                                    $action = 'edit';
                                } elseif (empty($global['station_customization']) && (int) ($global['es_activo'] ?? 0) === 1 && is_array($global['customize_fields'] ?? null)) {
                                    $payload = ['key' => (string) $global['clave'], 'version' => (int) $global['version'], 'name' => (string) $global['nombre'], 'fields' => $global['customize_fields'], 'segments' => $global['segmentos'] ?? []];
                                    $action = 'customize';
                                }
                                $json = $payload === null ? '' : json_encode($payload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
                                $globalRawName = trim((string) ($global['nombre'] ?? ''));
                                $globalDisplayName = preg_replace('/\ALegacy\s+[^—–\-:·]+[—–\-:·]\s*/iu', '', $globalRawName) ?? $globalRawName;
                                $globalDisplayName = trim(preg_replace('/\ALegacy(?:\s*[—–\-:·]\s*|\s+)/iu', '', $globalDisplayName) ?? $globalDisplayName);
                                if ($globalDisplayName === '') {
                                    $globalDisplayName = $globalRawName !== '' ? $globalRawName : 'Horario';
                                }
                            ?>
                            <tr><td><?= htmlspecialchars($globalDisplayName, ENT_QUOTES, 'UTF-8') ?></td><td><?= !empty($global['station_customization']) ? 'Personalizada para este centro' : 'Disponible para personalizar' ?></td>
                                <?php if (!empty($canManageStationTemplates)): ?><td>
                                    <?php if ($action === 'customize'): ?><a class="dropdown-item pointer" href="#" data-m04-customize-template="<?= htmlspecialchars((string) $json, ENT_QUOTES, 'UTF-8') ?>">Personalizar</a>
                                    <?php elseif ($action === 'edit'): ?><a class="dropdown-item pointer" href="#" data-m04-edit-template="<?= htmlspecialchars((string) $json, ENT_QUOTES, 'UTF-8') ?>">Editar personalización</a><?php endif; ?>
                                </td><?php endif; ?>
                            </tr>
                        <?php endforeach; ?></tbody>
                    </table></div></div>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if (!empty($canManageStationTemplates)): ?>
            <div class="modal fade" id="m04-create-template-modal" tabindex="-1" aria-labelledby="m04-create-template-modal-title" aria-hidden="true"
                data-bs-backdrop="static" data-bs-keyboard="false">
                <div class="modal-dialog modal-md modal-dialog-centered modal-dialog-scrollable">
                    <div class="modal-content">
                        <div class="modal-header bg-primary">
                            <h4 class="modal-title text-white" id="m04-create-template-modal-title">
                                <i class="ti ti-clock-plus me-2" aria-hidden="true"></i><span x-text="customizationSource ? 'Personalizar para mi estación' : 'Nuevo turno'"></span>
                            </h4>
                            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar" :disabled="loading"></button>
                        </div>
                        <form @submit.prevent="save()" novalidate>
                            <div class="modal-body text-start">
                                <div class="alert alert-info py-2" role="status" x-show="customizationSource" x-cloak>
                                    Se creará una copia local de este turno. El horario global original y las asignaciones actuales permanecerán sin cambios.
                                </div>
                                <div class="mb-3">
                                    <label class="form-label" for="m04-turn-name">Nombre del turno <span class="text-danger">*</span></label>
                                    <input class="form-control" id="m04-turn-name" type="text" maxlength="128" required
                                        placeholder="Ej. Turno 4"
                                        x-model="name" @input="fieldErrors.name = ''; error = ''"
                                        :class="fieldErrors.name ? 'is-invalid' : ''"
                                        :disabled="loading" autocomplete="off">
                                    <div class="invalid-feedback" x-show="fieldErrors.name" x-text="fieldErrors.name"></div>
                                </div>

                                <div class="row g-3 mb-3">
                                    <div class="col-6">
                                        <label class="form-label" for="m04-turn-start">Hora de entrada <span class="text-danger">*</span></label>
                                        <input class="form-control" id="m04-turn-start" type="time" lang="en-US" step="60" required
                                            x-model="startTime" @input="fieldErrors.startTime = ''; error = ''"
                                            :class="fieldErrors.startTime ? 'is-invalid' : ''"
                                            :disabled="loading">
                                        <div class="invalid-feedback" x-show="fieldErrors.startTime" x-text="fieldErrors.startTime"></div>
                                    </div>
                                    <div class="col-6">
                                        <label class="form-label" for="m04-turn-end">Hora de salida final <span class="text-danger">*</span></label>
                                        <input class="form-control" id="m04-turn-end" type="time" lang="en-US" step="60" required
                                            x-model="endTime" @input="fieldErrors.endTime = ''; error = ''"
                                            :class="fieldErrors.endTime ? 'is-invalid' : ''"
                                            :disabled="loading">
                                        <div class="invalid-feedback" x-show="fieldErrors.endTime" x-text="fieldErrors.endTime"></div>
                                    </div>
                                </div>

                                <div class="border rounded p-3 mb-3 bg-body-tertiary">
                                    <span class="form-label d-block text-body fw-semibold mb-2">
                                        Descanso intermedio <span class="text-body-secondary fw-normal small">(opcional)</span>
                                    </span>
                                    <div class="row g-3">
                                        <div class="col-6">
                                            <label class="form-label small text-body-secondary" for="m04-turn-break-start">Inicio de descanso</label>
                                            <input class="form-control form-control-sm" id="m04-turn-break-start" type="time" lang="en-US" step="60"
                                                x-model="breakStart" @input="fieldErrors.break = ''; error = ''"
                                                :class="fieldErrors.break ? 'is-invalid' : ''"
                                                :disabled="loading">
                                        </div>
                                        <div class="col-6">
                                            <label class="form-label small text-body-secondary" for="m04-turn-break-end">Fin de descanso</label>
                                            <input class="form-control form-control-sm" id="m04-turn-break-end" type="time" lang="en-US" step="60"
                                                x-model="breakEnd" @input="fieldErrors.break = ''; error = ''"
                                                :class="fieldErrors.break ? 'is-invalid' : ''"
                                                :disabled="loading">
                                        </div>
                                    </div>
                                    <div class="invalid-feedback d-block" x-show="fieldErrors.break" x-text="fieldErrors.break"></div>
                                </div>

                                <div class="text-danger small mt-2" role="alert" x-show="error" x-text="error"></div>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-light border text-body fw-semibold" data-bs-dismiss="modal" :disabled="loading">
                                    <i class="ti ti-x me-1" aria-hidden="true"></i>Cancelar
                                </button>
                                <button type="submit" class="btn btn-primary fw-semibold" :disabled="loading || !writeEnabled">
                                    <i class="ti ti-check me-1" aria-hidden="true"></i><span x-text="loading ? 'Guardando…' : 'Guardar turno'"></span>
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <?php if (!empty($canManageStationTemplates)): ?>
            <div class="modal fade" id="m04-edit-template-modal" tabindex="-1" aria-labelledby="m04-edit-template-modal-title" aria-hidden="true" data-bs-backdrop="static" data-bs-keyboard="false">
                <div class="modal-dialog modal-md modal-dialog-centered modal-dialog-scrollable">
                    <div class="modal-content">
                        <div class="modal-header bg-primary">
                            <h4 class="modal-title text-white" id="m04-edit-template-modal-title"><i class="ti ti-edit me-2" aria-hidden="true"></i>Editar turno</h4>
                            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar" :disabled="editLoading"></button>
                        </div>
                        <form @submit.prevent="saveEdit()" novalidate>
                            <div class="modal-body text-start">
                                <div class="mb-3">
                                    <label class="form-label" for="m04-edit-turn-name">Nombre del turno <span class="text-danger">*</span></label>
                                    <input class="form-control" id="m04-edit-turn-name" type="text" maxlength="128" required x-model="editName" @input="editFieldErrors.name = ''; editError = ''" :class="editFieldErrors.name ? 'is-invalid' : ''" :disabled="editLoading" autocomplete="off">
                                    <div class="invalid-feedback" x-show="editFieldErrors.name" x-text="editFieldErrors.name"></div>
                                </div>
                                <div class="row g-3 mb-3">
                                    <div class="col-6"><label class="form-label" for="m04-edit-turn-start">Hora de entrada <span class="text-danger">*</span></label><input class="form-control" id="m04-edit-turn-start" type="time" lang="en-US" step="60" required x-model="editStartTime" @input="editFieldErrors.startTime = ''; editError = ''" :class="editFieldErrors.startTime ? 'is-invalid' : ''" :disabled="editLoading"><div class="invalid-feedback" x-show="editFieldErrors.startTime" x-text="editFieldErrors.startTime"></div></div>
                                    <div class="col-6"><label class="form-label" for="m04-edit-turn-end">Hora de salida final <span class="text-danger">*</span></label><input class="form-control" id="m04-edit-turn-end" type="time" lang="en-US" step="60" required x-model="editEndTime" @input="editFieldErrors.endTime = ''; editError = ''" :class="editFieldErrors.endTime ? 'is-invalid' : ''" :disabled="editLoading"><div class="invalid-feedback" x-show="editFieldErrors.endTime" x-text="editFieldErrors.endTime"></div></div>
                                </div>
                                <div class="border rounded p-3 mb-3 bg-body-tertiary">
                                    <span class="form-label d-block text-body fw-semibold mb-2">Descanso intermedio <span class="text-body-secondary fw-normal small">(opcional)</span></span>
                                    <div class="row g-3">
                                        <div class="col-6"><label class="form-label small text-body-secondary" for="m04-edit-turn-break-start">Inicio de descanso</label><input class="form-control form-control-sm" id="m04-edit-turn-break-start" type="time" lang="en-US" step="60" x-model="editBreakStart" @input="editFieldErrors.break = ''; editError = ''" :class="editFieldErrors.break ? 'is-invalid' : ''" :disabled="editLoading"></div>
                                        <div class="col-6"><label class="form-label small text-body-secondary" for="m04-edit-turn-break-end">Fin de descanso</label><input class="form-control form-control-sm" id="m04-edit-turn-break-end" type="time" lang="en-US" step="60" x-model="editBreakEnd" @input="editFieldErrors.break = ''; editError = ''" :class="editFieldErrors.break ? 'is-invalid' : ''" :disabled="editLoading"></div>
                                    </div>
                                    <div class="invalid-feedback d-block" x-show="editFieldErrors.break" x-text="editFieldErrors.break"></div>
                                </div>
                                <div class="small text-body-secondary mb-2" x-show="editVersion">Se creará una versión nueva; el historial y las asignaciones anteriores se conservan.</div>
                                <div class="text-danger small mt-2" role="alert" x-show="editError" x-text="editError"></div>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-light border text-body fw-semibold" data-bs-dismiss="modal" :disabled="editLoading"><i class="ti ti-x me-1" aria-hidden="true"></i>Cancelar</button>
                                <button type="submit" class="btn btn-primary fw-semibold" :disabled="editLoading || !writeEnabled"><i class="ti ti-check me-1" aria-hidden="true"></i><span x-text="editLoading ? 'Guardando…' : 'Guardar cambios'"></span></button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        <?php endif; ?>
    </section>

</div>
