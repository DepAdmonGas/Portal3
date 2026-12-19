(function () {
    'use strict';

    let activeFilters = { worker_id: '', category: '', status: '', start_date: '', end_date: '' };
    let dataTable = null;
    let latestRequest = 0;
    let closeSearchAfterDraw = false;
    let hasSuccessfulResponse = false;
    let lastSuccessfulResponse = null;

    if (typeof document !== 'undefined') {
        document.addEventListener('alpine:init', function () {
        Alpine.data('m06IncidenceFilters', function () {
            return {
                filters: { worker_id: '', category: '', status: '', start_date: '', end_date: '' },
                cargando: false,
                init: function () {
                    const table = document.querySelector('[data-checador-m06-incidences]');
                    if (table) {
                        const individual = /^[1-9]\d*$/.test(table.dataset.m06InitialWorker || '')
                            && /^\d{4}-\d{2}-\d{2}$/.test(table.dataset.m06InitialDate || '');
                        this.filters = {
                            worker_id: table.dataset.m06InitialWorker || '',
                            category: table.dataset.m06InitialCategory || '',
                            status: table.dataset.m06InitialStatus || '',
                            start_date: individual ? table.dataset.m06InitialDate : (table.dataset.m06InitialStart || ''),
                            end_date: individual ? table.dataset.m06InitialDate : (table.dataset.m06InitialEnd || '')
                        };
                    }
                    window.addEventListener('m06-incidences:loading', (event) => {
                        this.cargando = Boolean(event.detail && event.detail.loading);
                    });
                },
                buscar: function () {
                    const form = document.querySelector('[data-m06-filter-form]');
                    if (form) {
                        const values = new FormData(form);
                        this.filters = {
                            worker_id: values.get('worker_id') || '',
                            category: values.get('category') || '',
                            status: values.get('status') || '',
                            start_date: values.get('start_date') || '',
                            end_date: values.get('end_date') || ''
                        };
                    }
                    this.cargando = true;
                    window.dispatchEvent(new CustomEvent('m06-incidences:search', {
                        detail: Object.assign({}, this.filters)
                    }));
                },
                limpiar: function () {
                    this.filters = { worker_id: '', category: '', status: '', start_date: '', end_date: '' };
                    const worker = document.getElementById('m06-filter-worker');
                    if (worker && window.jQuery) window.jQuery(worker).val('').trigger('change');
                    this.buscar();
                }
            };
        });
        });
    }

    function escapeHtml(value) {
        return String(value == null ? '' : value).replace(/[&<>"']/g, function (character) {
            return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[character];
        });
    }

    function sanitizeEmployeeNumber(value) {
        if (value == null) return null;
        const trimmed = String(value).trim();
        if (trimmed === '' || /^0+$/.test(trimmed)) return null;
        return trimmed;
    }

    function formatActor(name, position) {
        const cleanName = String(name || '').trim();
        const cleanPos = String(position || '').trim();
        if (!cleanName && !cleanPos) return 'No disponible';
        if (cleanName && cleanPos) return cleanName + ' · ' + cleanPos;
        return cleanName || cleanPos;
    }

    function formatIsoDateEsMx(isoDate) {
        const m = String(isoDate || '').trim().match(/^(\d{4})-(\d{2})-(\d{2})$/);
        if (!m) return null;
        const months = [
            'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio',
            'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'
        ];
        const mon = months[parseInt(m[2], 10) - 1];
        if (!mon) return null;
        return parseInt(m[3], 10) + ' de ' + mon + ' de ' + parseInt(m[1], 10);
    }

    function formatPeriodDisplay(row) {
        if (row && typeof row.period_display === 'string' && row.period_display.trim() !== '') {
            return row.period_display.trim();
        }
        const s = String(row?.start_date || '');
        const e = String(row?.end_date || '');
        const sf = formatIsoDateEsMx(s);
        const ef = formatIsoDateEsMx(e);
        if (!sf && !ef) return 'No disponible';
        if (s === e || !ef) return sf || ef;
        if (!sf) return ef;
        if (s.slice(0, 7) === e.slice(0, 7)) return parseInt(s.slice(8, 10), 10) + ' al ' + ef;
        return sf + ' al ' + ef;
    }

    function setListState(message, kind, preserveRows) {
        const state = document.querySelector('[data-m06-list-state]');
        const wrapper = document.querySelector('[data-m06-table-wrapper]');
        const dtContainer = document.querySelector('[data-m06-datatables-container]') || (wrapper ? wrapper.closest('.datatables') : null);
        if (!state) return;
        state.textContent = message || '';
        state.hidden = !message;
        state.classList.toggle('d-none', !message);
        state.classList.toggle('alert', kind === 'error');
        state.classList.toggle('alert-danger', kind === 'error');
        state.classList.toggle('text-body-secondary', kind !== 'error');
        state.classList.toggle('text-center', kind !== 'error');
        state.setAttribute('role', kind === 'error' ? 'alert' : 'status');
        const isEmptyOrLoading = kind !== 'error' && (
            message === 'No hay incidencias registradas para los filtros seleccionados'
            || message === 'Cargando incidencias…'
        );
        const hideTable = (kind === 'error' && !preserveRows) || isEmptyOrLoading;
        if (wrapper) {
            wrapper.hidden = hideTable;
            wrapper.classList.toggle('d-none', hideTable);
        }
        if (dtContainer) {
            dtContainer.hidden = hideTable;
            dtContainer.classList.toggle('d-none', hideTable);
        }
    }

    function categoryLabel(code) {
        return ({
            VACATION: 'Vacaciones', PERMISSION: 'Permiso', DISABILITY: 'Incapacidad',
            AUTHORIZED_LATENESS: 'Retardo autorizado',
            AUTHORIZED_EARLY_DEPARTURE: 'Salida anticipada autorizada', OFFICIAL_MISSION: 'Misión oficial'
        })[code] || 'Tipo no disponible';
    }

    function statusLabel(code, hadPriorActive) {
        if (code === 'CANCELLED' && hadPriorActive) return 'Revocada';
        return ({
            PENDING_APPROVAL: 'Pendiente de autorización',
            RESOLVED_PENDING_AUTHORIZATION: 'Resuelta · pendiente de autorización',
            ACTIVE: 'Activa', CANCELLED: 'Cancelada', SUPERSEDED: 'Sustituida',
            REVIEW_REQUIRED: 'Requiere revisión', REJECTED: 'Rechazada', REVOKED: 'Revocada'
        })[code] || 'Estado no disponible';
    }

    function statusBadgeClass(code) {
        if (code === 'ACTIVE') return 'bg-success text-white';
        if (code === 'PENDING_APPROVAL' || code === 'RESOLVED_PENDING_AUTHORIZATION' || code === 'REVIEW_REQUIRED') {
            return 'bg-warning text-white';
        }
        if (code === 'REJECTED' || code === 'CANCELLED' || code === 'REVOKED') {
            return 'bg-danger text-white';
        }
        return 'bg-secondary text-white';
    }

    function renderStatusBadgeHtml(code, hadPriorActive) {
        const icon = code === 'ACTIVE'
            ? 'ti-circle-check'
            : (code === 'REJECTED' || code === 'CANCELLED' || code === 'REVOKED' ? 'ti-ban' : 'ti-clock');
        return '<span class="badge checador-status-badge rounded-pill fw-semibold d-inline-flex align-items-center gap-1 '
            + statusBadgeClass(code)
            + '"><i class="ti ' + icon + '" aria-hidden="true"></i>'
            + escapeHtml(statusLabel(code, hadPriorActive))
            + '</span>';
    }

    function resolveAllowedActions(row, table) {
        if (row && row.allowed_actions && typeof row.allowed_actions === 'object') {
            return {
                revise: row.allowed_actions.revise === true,
                resolve: row.allowed_actions.resolve === true,
                authorize: row.allowed_actions.authorize === true,
                reject: row.allowed_actions.reject === true,
                revoke: row.allowed_actions.revoke === true
            };
        }
        const status = String(row?.current_status || '');
        const requiresDirection = row?.requires_direction;
        const terminal = ['CANCELLED', 'REVOKED', 'REJECTED'].includes(status);
        const dataset = table?.dataset || {};
        return {
            revise: dataset.m06CanRevise === '1' && !terminal,
            resolve: dataset.m06CanResolve === '1'
                && requiresDirection === true
                && ['PENDING_APPROVAL', 'REVIEW_REQUIRED'].includes(status),
            authorize: dataset.m06CanAuthorize === '1'
                && requiresDirection === true
                && ['PENDING_APPROVAL', 'RESOLVED_PENDING_AUTHORIZATION'].includes(status),
            reject: dataset.m06CanReject === '1'
                && requiresDirection === true
                && ['PENDING_APPROVAL', 'RESOLVED_PENDING_AUTHORIZATION'].includes(status),
            revoke: dataset.m06CanRevoke === '1' && status === 'ACTIVE'
        };
    }

    function renderActions(row, table) {
        const uuid = String(row.uuid_incidencia || '');
        if (!/^[0-9a-f-]{36}$/i.test(uuid)) return '';
        const workplaceId = Number(row.workplace_id) || 0;
        const revision = Number(row.current_revision) || 0;
        const status = String(row.current_status || '');
        const perms = resolveAllowedActions(row, table);
        const base = '/departamento-operativo/recursos-humanos/checador/incidencias/' + encodeURIComponent(uuid);
        let html = '<div class="dropdown dropstart"><button class="btn p-0 border-0 bg-transparent text-body" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Acciones para ' + escapeHtml(row.worker_name || 'trabajador') + '"><i class="ti ti-dots-vertical fs-5" aria-hidden="true"></i></button><ul class="dropdown-menu shadow-sm">';
        html += '<li><button type="button" class="dropdown-item" data-m06-incidence-view="detail"><i class="ti ti-eye me-1" aria-hidden="true"></i>Ver detalle</button></li>';
        html += '<li><button type="button" class="dropdown-item" data-m06-incidence-view="history"><i class="ti ti-history me-1" aria-hidden="true"></i>Ver historial</button></li>';
        if (perms.revise || perms.resolve || perms.authorize || perms.reject || perms.revoke) {
            html += '<li><hr class="dropdown-divider"></li>';
        }
        function lifecycle(action, endpoint, label, icon, dates) {
            return '<li><button type="button" class="dropdown-item" data-bs-toggle="modal" data-bs-target="#m06-incidence-action-modal" data-m06-open-action data-m06-action="' + action + '" data-m06-action-url="' + base + '/' + endpoint + '" data-m06-current-revision="' + revision + '" data-m06-current-status="' + escapeHtml(status) + '" data-m06-workplace="' + workplaceId + '" data-m06-context-token="' + escapeHtml(row.action_context_token || '') + '"' + (dates ? ' data-m06-start="' + escapeHtml(row.start_date || '') + '" data-m06-end="' + escapeHtml(row.end_date || '') + '"' : '') + '><i class="ti ' + icon + ' me-1" aria-hidden="true"></i>' + label + '</button></li>';
        }
        if (perms.revise) html += lifecycle('revision', 'revisiones', 'Corregir datos', 'ti-edit', true);
        if (perms.resolve) html += lifecycle('resolve', 'resolver', 'Enviar a revisión', 'ti-send', false);
        if (perms.authorize) html += lifecycle('authorize', 'autorizar', 'Autorizar', 'ti-shield-check', false);
        if (perms.reject) html += lifecycle('reject', 'rechazar', 'Rechazar', 'ti-ban', false);
        if (perms.revoke) html += lifecycle('revoke', 'revocar', 'Revocar autorización', 'ti-arrow-back-up', false);
        html += '</ul></div>';
        return html;
    }

    /**
     * Clasifica cada revisión persistida en un único evento comprensible (sin generar
     * eventos ficticios cuando una incidencia directa nace activa en una sola revisión).
     */
    function buildHistoryEvents(row) {
        const revisions = Array.isArray(row?.revisions) ? row.revisions : [];
        const requiresDirection = row?.requires_direction;
        let seenActive = false;

        return revisions.map(function (revision, index) {
            const st = String(revision.status || '');
            const hasApprover = revision.approved_by_user_id !== null && revision.approved_by_user_id !== undefined;
            const creatorId = Number(revision.created_by_user_id) || 0;
            const approverId = hasApprover ? (Number(revision.approved_by_user_id) || 0) : 0;
            const isDirectCreation = index === 0
                && st === 'ACTIVE'
                && (requiresDirection === false || (approverId > 0 && approverId === creatorId));

            let actionTitle = 'Evento registrado';
            let actorName = revision.created_by_user_name;
            let actorPosition = revision.created_by_position;
            let reasonLabel = 'Motivo';

            if (index === 0) {
                if (isDirectCreation) {
                    actionTitle = 'Incidencia activada directamente';
                } else if (st === 'PENDING_APPROVAL') {
                    actionTitle = 'Solicitud pendiente de autorización';
                } else {
                    actionTitle = 'Incidencia registrada';
                }
                reasonLabel = 'Motivo original';
            } else if (st === 'RESOLVED_PENDING_AUTHORIZATION') {
                actionTitle = 'Enviada a revisión de Dirección';
                reasonLabel = 'Notas para revisión';
            } else if (st === 'REJECTED') {
                actionTitle = 'Incidencia rechazada';
                actorName = revision.approved_by_user_name || revision.created_by_user_name;
                actorPosition = revision.approved_by_position || revision.created_by_position;
                reasonLabel = 'Motivo del rechazo';
            } else if (st === 'CANCELLED' || st === 'REVOKED') {
                actionTitle = seenActive ? 'Autorización revocada' : 'Solicitud cancelada';
                actorName = revision.approved_by_user_name || revision.created_by_user_name;
                actorPosition = revision.approved_by_position || revision.created_by_position;
                reasonLabel = seenActive ? 'Motivo de la revocación' : 'Motivo de la cancelación';
            } else if (st === 'ACTIVE' && hasApprover && (requiresDirection === true || approverId !== creatorId)) {
                actionTitle = 'Incidencia autorizada';
                actorName = revision.approved_by_user_name || revision.created_by_user_name;
                actorPosition = revision.approved_by_position || revision.created_by_position;
                reasonLabel = 'Notas de autorización';
            } else {
                actionTitle = 'Datos corregidos';
                reasonLabel = 'Motivo de la corrección';
            }

            const eventHadPriorActive = seenActive;
            if (st === 'ACTIVE') seenActive = true;

            return {
                actionTitle: actionTitle,
                timestampLocal: revision.created_at_local || 'Fecha no disponible',
                actorDisplay: formatActor(actorName, actorPosition),
                reasonLabel: reasonLabel,
                reason: String(revision.reason || '').trim(),
                evidence: String(revision.evidence_reference || '').trim(),
                statusCode: st,
                statusLabel: statusLabel(st, eventHadPriorActive)
            };
        });
    }

    function renderHistory(row) {
        const list = document.querySelector('[data-m06-history-list]');
        const empty = document.querySelector('[data-m06-history-empty]');
        if (!list || !empty) return;
        list.replaceChildren();
        const events = buildHistoryEvents(row);
        empty.hidden = events.length > 0;

        events.forEach(function (ev) {
            const item = document.createElement('li');
            item.className = 'list-group-item px-0 py-3';

            const heading = document.createElement('div');
            heading.className = 'd-flex flex-wrap align-items-center justify-content-between gap-2 mb-1';
            const title = document.createElement('strong');
            title.textContent = ev.actionTitle;
            const meta = document.createElement('div');
            meta.className = 'd-flex flex-wrap align-items-center gap-2';
            const created = document.createElement('span');
            created.className = 'small text-body-secondary';
            created.textContent = ev.timestampLocal;
            const badge = document.createElement('span');
            badge.className = 'badge rounded-pill ' + statusBadgeClass(ev.statusCode);
            badge.textContent = ev.statusLabel;
            meta.append(created, badge);
            heading.append(title, meta);
            item.append(heading);

            const addLine = function (label, value, muted) {
                if (!value) return;
                const line = document.createElement('div');
                line.className = 'small mt-1' + (muted ? ' text-body-secondary' : '');
                const strong = document.createElement('strong');
                strong.textContent = label + ': ';
                line.append(strong, document.createTextNode(value));
                item.append(line);
            };
            addLine('Realizado por', ev.actorDisplay);
            if (ev.reason !== '') addLine(ev.reasonLabel, ev.reason);
            if (ev.evidence !== '') addLine('Evidencia', ev.evidence, true);

            list.append(item);
        });
        const count = document.querySelector('[data-m06-history-count]');
        if (count) count.textContent = String(events.length);
    }

    function showIncidence(row, tabName) {
        const modal = document.getElementById('m06-incidence-detail-modal');
        if (!modal || !row) return;
        const setText = function (selector, value) {
            const target = modal.querySelector(selector);
            if (target) target.textContent = value || 'No disponible';
        };
        const toggleRow = function (attrName, visible) {
            modal.querySelectorAll('[' + attrName + ']').forEach(function (el) {
                el.hidden = !visible;
            });
        };

        const stationName = document.querySelector('[data-checador-m06-incidences]')?.dataset.m06WorkplaceName || 'Estación autorizada';
        const empNumber = sanitizeEmployeeNumber(row.employee_number);
        const statusCode = String(row.current_status || '');
        const hadPriorActive = Boolean(row.had_prior_active);

        // Bloque 1: Identificación
        setText('[data-m06-detail-heading]', 'Detalle de incidencia · ' + categoryLabel(row.category));
        setText('[data-m06-detail-worker]', row.worker_name || 'Nombre no disponible');
        toggleRow('data-m06-detail-employee-row', empNumber !== null);
        if (empNumber !== null) setText('[data-m06-detail-employee]', empNumber);
        setText('[data-m06-detail-workplace]', stationName);
        setText('[data-m06-detail-category]', categoryLabel(row.category));
        setText('[data-m06-detail-period]', formatPeriodDisplay(row));
        const statusEl = modal.querySelector('[data-m06-detail-status]');
        if (statusEl) statusEl.innerHTML = renderStatusBadgeHtml(statusCode, hadPriorActive);

        // Bloque 2: Información de la incidencia
        const originalReason = String(row.original_reason || row.reason || '').trim();
        setText('[data-m06-detail-reason]', originalReason || 'Sin motivo registrado');
        const evidence = String(row.evidence_reference || '').trim();
        toggleRow('data-m06-detail-evidence-row', evidence !== '');
        if (evidence !== '') setText('[data-m06-detail-evidence]', evidence);
        const hasAuthRule = typeof row.requires_direction === 'boolean';
        toggleRow('data-m06-detail-requires-auth-row', hasAuthRule);
        if (hasAuthRule) {
            setText('[data-m06-detail-requires-auth]', row.requires_direction ? 'Sí (autorización de Dirección)' : 'No (aplicación directa)');
        }
        setText('[data-m06-detail-situation]', row.administrative_situation_label || statusLabel(statusCode, hadPriorActive));

        // Bloque 3: Registro y decisión
        const firstRev = Array.isArray(row.revisions) && row.revisions.length > 0 ? row.revisions[0] : null;
        const regName = row.registered_by_user_name || firstRev?.created_by_user_name || '';
        const regPos = row.registered_by_position || firstRev?.created_by_position || '';
        setText('[data-m06-detail-registered-by]', formatActor(regName, regPos));
        setText('[data-m06-detail-created]', row.registered_at_local || row.created_at_local || 'No disponible');

        const hasAuthActor = Boolean(row.authorized_by_user_name);
        toggleRow('data-m06-detail-authorized-row', hasAuthActor);
        if (hasAuthActor) setText('[data-m06-detail-authorized-by]', formatActor(row.authorized_by_user_name, row.authorized_by_position));
        const hasAuthAt = hasAuthActor && Boolean(row.authorized_at_local);
        toggleRow('data-m06-detail-authorized-at-row', hasAuthAt);
        if (hasAuthAt) setText('[data-m06-detail-authorized-at]', row.authorized_at_local);

        const hasDecisionActor = Boolean(row.decision_by_user_name);
        toggleRow('data-m06-detail-decision-row', hasDecisionActor);
        if (hasDecisionActor) {
            const dLabel = row.decision_kind === 'rejected'
                ? 'Rechazada por'
                : (row.decision_kind === 'revoked' ? 'Revocada por' : 'Cancelada por');
            setText('[data-m06-detail-decision-label]', dLabel);
            setText('[data-m06-detail-decision-by]', formatActor(row.decision_by_user_name, row.decision_by_position));
        }
        const hasDecisionAt = hasDecisionActor && Boolean(row.decision_at_local);
        toggleRow('data-m06-detail-decision-at-row', hasDecisionAt);
        if (hasDecisionAt) setText('[data-m06-detail-decision-at]', row.decision_at_local);

        const decisionReason = String(row.decision_reason || '').trim();
        const showDecisionReason = decisionReason !== '' && decisionReason !== originalReason;
        toggleRow('data-m06-detail-decision-reason-row', showDecisionReason);
        if (showDecisionReason) setText('[data-m06-detail-decision-reason]', decisionReason);

        const referenceUuid = extractIncidenceReference(row);
        const hasReference = referenceUuid !== '';
        ['data-m06-detail-reference-box', 'data-m06-history-reference-box'].forEach(function (attr) {
            const box = modal.querySelector('[' + attr + ']');
            if (box) box.hidden = !hasReference;
        });
        setText('[data-m06-detail-reference]', referenceUuid);
        setText('[data-m06-history-reference]', referenceUuid);
        modal.querySelectorAll('[data-m06-copy-reference]').forEach(function (btn) {
            btn.setAttribute('data-m06-reference-value', referenceUuid);
            btn.disabled = !hasReference;
        });

        renderHistory(row);
        modal.addEventListener('shown.bs.modal', function () {
            const target = document.getElementById(tabName === 'history' ? 'm06-incidence-history-tab' : 'm06-incidence-detail-tab');
            if (target) window.bootstrap.Tab.getOrCreateInstance(target).show();
        }, { once: true });
        window.bootstrap.Modal.getOrCreateInstance(modal).show();
    }

    function extractIncidenceReference(row) {
        const raw = typeof row?.uuid_incidencia === 'string' ? row.uuid_incidencia.trim() : '';
        return /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i.test(raw) ? raw : '';
    }

    async function copyIncidenceReference(value, triggerButton) {
        const reference = typeof value === 'string' ? value.trim() : '';
        if (!reference) return false;
        let copied = false;
        try {
            if (typeof navigator !== 'undefined' && navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
                await navigator.clipboard.writeText(reference);
                copied = true;
            }
        } catch (error) {
            copied = false;
        }
        if (!copied && typeof document !== 'undefined' && document.body && typeof document.execCommand === 'function') {
            const helper = document.createElement('textarea');
            helper.value = reference;
            helper.setAttribute('readonly', '');
            helper.className = 'visually-hidden';
            document.body.appendChild(helper);
            helper.select();
            try {
                copied = Boolean(document.execCommand('copy'));
            } catch (error) {
                copied = false;
            }
            document.body.removeChild(helper);
        }
        if (copied) {
            if (typeof window !== 'undefined' && window.Notify && typeof window.Notify.success === 'function') {
                window.Notify.success('Referencia copiada');
            } else if (triggerButton) {
                const originalHtml = triggerButton.innerHTML;
                triggerButton.innerHTML = '<i class="ti ti-check me-1" aria-hidden="true"></i>Referencia copiada';
                setTimeout(function () { triggerButton.innerHTML = originalHtml; }, 1800);
            }
            return true;
        }
        if (typeof window !== 'undefined' && window.Notify && typeof window.Notify.warning === 'function') {
            window.Notify.warning('No fue posible copiar la referencia al portapapeles.');
        }
        return false;
    }

    function initializeWorkerSelect2(modal) {
        if (!window.jQuery || !window.jQuery.fn || !window.jQuery.fn.select2 || !modal) return;
        const $ = window.jQuery;
        modal.querySelectorAll('[data-m06-worker-select]').forEach(function (select) {
            const $select = $(select);
            if (!$select.hasClass('select2-hidden-accessible')) {
                const isFilter = select.getAttribute('data-m06-worker-select') === 'filter';
                $select.select2({
                    width: '100%', language: 'es', minimumResultsForSearch: 0,
                    dropdownParent: $(modal), placeholder: isFilter ? 'Todos' : 'Selecciona un trabajador',
                    dropdownCssClass: 'm06-incidence-worker-dropdown',
                    allowClear: isFilter
                });
            }
            $select.css('width', '100%');
            $select.next('.select2-container').css('width', '100%');
        });
    }

    function destroyWorkerSelect2(modal) {
        if (!window.jQuery || !window.jQuery.fn || !window.jQuery.fn.select2 || !modal) return;
        modal.querySelectorAll('[data-m06-worker-select]').forEach(function (select) {
            const $select = window.jQuery(select);
            if ($select.hasClass('select2-hidden-accessible')) {
                $select.off('.m06IncidenceSelect2');
                $select.select2('destroy');
            }
        });
    }

    function bindModalWorkerSelect2(modal) {
        if (!modal || modal.dataset.m06Select2Bound === '1') return;
        modal.dataset.m06Select2Bound = '1';
        modal.addEventListener('shown.bs.modal', function () { initializeWorkerSelect2(modal); });
        modal.addEventListener('hidden.bs.modal', function () { destroyWorkerSelect2(modal); });
        if (modal.classList.contains('show')) initializeWorkerSelect2(modal);
    }

    function initializeM06Incidences() {
        const table = document.querySelector('[data-checador-m06-incidences]');
        if (table) {
            const individual = /^[1-9]\d*$/.test(table.dataset.m06InitialWorker || '')
                && /^\d{4}-\d{2}-\d{2}$/.test(table.dataset.m06InitialDate || '');
            activeFilters = {
                worker_id: individual ? table.dataset.m06InitialWorker : '',
                category: table.dataset.m06InitialCategory || '',
                status: table.dataset.m06InitialStatus || '',
                start_date: individual ? table.dataset.m06InitialDate : (table.dataset.m06InitialStart || ''),
                end_date: individual ? table.dataset.m06InitialDate : (table.dataset.m06InitialEnd || '')
            };
        }
        if (table && window.jQuery && window.jQuery.fn && window.jQuery.fn.DataTable
            && !window.jQuery.fn.DataTable.isDataTable(table)) {
            const $ = window.jQuery;
            const filterModal = document.getElementById('m06-incidence-search-modal');
            const tokenMeta = document.querySelector('meta[name="csrf-token"]');
            const lang = '/assets/libs/datatables.net/js/es-ES.json';
            dataTable = $(table).DataTable({
                processing: true,
                serverSide: true,
                autoWidth: false,
                stateSave: false,
                order: [[6, 'desc']],
                pageLength: Number(table.dataset.m06InitialLength) || 25,
                displayStart: Math.max(0, ((Number(table.dataset.m06InitialPage) || 1) - 1) * (Number(table.dataset.m06InitialLength) || 25)),
                search: { search: table.dataset.m06InitialSearch || '' },
                lengthMenu: [25, 50, 75, 100],
                columnDefs: [{ targets: [1, 4, 7], orderable: false, searchable: false }],
                language: {
                    url: lang,
                    emptyTable: '', zeroRecords: '',
                    info: 'Mostrando _START_ a _END_ de _TOTAL_ incidencias',
                    infoEmpty: 'Sin incidencias',
                    infoFiltered: '(filtrado de _MAX_ incidencias)',
                    lengthMenu: 'Mostrar _MENU_ incidencias',
                    loadingRecords: 'Cargando…', processing: 'Procesando…',
                    search: 'Buscar incidencias:',
                    paginate: { first: 'Primera', last: 'Última', next: 'Siguiente', previous: 'Anterior' }
                },
                columns: [
                    { data: 'worker_name', render: function (value, type, row) {
                        if (type !== 'display') return value;
                        const empNo = sanitizeEmployeeNumber(row.employee_number);
                        const empHtml = empNo ? '<span class="d-block small text-body-secondary">No. empleado ' + escapeHtml(empNo) + '</span>' : '';
                        return '<span class="fw-semibold">' + escapeHtml(value || 'Nombre no disponible') + '</span>' + empHtml;
                    } },
                    { data: null, render: function (_value, type) {
                        const name = table.dataset.m06WorkplaceName || 'Estación no disponible';
                        return type === 'display' ? escapeHtml(name) : name;
                    } },
                    { data: 'category', render: function (value, type) { return type === 'display' ? escapeHtml(categoryLabel(value)) : value; } },
                    { data: 'start_date', render: function (value, type, row) {
                        return type === 'display' ? '<span class="text-nowrap">' + escapeHtml(formatPeriodDisplay(row)) + '</span>' : value;
                    } },
                    { data: 'reason', render: function (value, type, row) {
                        const reason = String((row && row.original_reason) || value || 'Sin motivo registrado');
                        if (type !== 'display') return reason;
                        const excerpt = reason.length > 160 ? reason.slice(0, 157) + '…' : reason;
                        return '<span class="text-break" title="' + escapeHtml(reason) + '">' + escapeHtml(excerpt) + '</span>';
                    } },
                    { data: 'current_status', render: function (value, type, row) {
                        return type === 'display' ? renderStatusBadgeHtml(value, Boolean(row && row.had_prior_active)) : value;
                    } },
                    { data: 'created_at_utc', render: function (value, type, row) {
                        if (type !== 'display') return value;
                        return '<span class="text-nowrap">' + escapeHtml((row && row.created_at_local) || 'No disponible') + '</span>';
                    } },
                    { data: null, className: 'text-center', defaultContent: '', render: function (_value, type, row) { return type === 'display' ? renderActions(row, table) : ''; } }
                ],
                ajax: function (request, callback) {
                    const requestId = ++latestRequest;
                    const body = Object.assign({}, activeFilters, {
                        workplace_id: Number(table.dataset.m06WorkplaceId),
                        draw: request.draw, start: request.start, length: request.length,
                        search: request.search || { value: '', regex: false },
                        order: request.order || [],
                        incidence_context_token: table.dataset.m06ContextToken || ''
                    });
                    const headers = { 'Content-Type': 'application/json' };
                    if (tokenMeta && tokenMeta.content) headers['X-CSRF-TOKEN'] = tokenMeta.content;
                    window.dispatchEvent(new CustomEvent('m06-incidences:loading', { detail: { loading: true } }));
                    window.axios.post(table.dataset.m06DataUrl, body, { headers: headers }).then(function (response) {
                        const result = response.data || {};
                        if (requestId !== latestRequest || Number(result.draw) !== Number(request.draw)) return;
                        if (result.success !== true || !Array.isArray(result.data)) {
                            throw new Error(result.message || 'La respuesta de incidencias no tiene el formato esperado.');
                        }
                        hasSuccessfulResponse = true;
                        lastSuccessfulResponse = {
                            recordsTotal: Number(result.recordsTotal) || 0,
                            recordsFiltered: Number(result.recordsFiltered) || 0,
                            data: result.data.slice()
                        };
                        callback(result);
                        setListState(Number(result.recordsFiltered) === 0 ? 'No hay incidencias registradas para los filtros seleccionados' : '', '');
                        window.dispatchEvent(new CustomEvent('m06-incidences:loading', { detail: { loading: false } }));
                        if (closeSearchAfterDraw && filterModal && window.bootstrap) {
                            window.bootstrap.Modal.getOrCreateInstance(filterModal).hide();
                            closeSearchAfterDraw = false;
                        }
                    }).catch(function (error) {
                        if (requestId !== latestRequest) return;
                        const response = error && error.response;
                        const message = response && response.data && response.data.message
                            ? response.data.message
                            : (error && error.message && !response
                                ? error.message
                                : (response && response.status === 419
                                ? 'La sesión de seguridad venció. Actualiza la página y vuelve a consultar.'
                                : 'No fue posible consultar las incidencias. Intenta nuevamente.'));
                        const preserveRows = hasSuccessfulResponse && Array.isArray(lastSuccessfulResponse?.data)
                            && lastSuccessfulResponse.data.length > 0;
                        setListState(message + (preserveRows ? ' Se conservan los resultados de la consulta anterior.' : ''), 'error', preserveRows);
                        callback(Object.assign({ draw: request.draw }, lastSuccessfulResponse || {
                            recordsTotal: 0, recordsFiltered: 0, data: []
                        }));
                        window.dispatchEvent(new CustomEvent('m06-incidences:loading', { detail: { loading: false } }));
                        closeSearchAfterDraw = false;
                    });
                }
            });

            $(table).on('draw.dt', function () {
                if (hasSuccessfulResponse && lastSuccessfulResponse && Number(lastSuccessfulResponse.recordsFiltered) === 0) {
                    setListState('No hay incidencias registradas para los filtros seleccionados', '');
                }
            });
            window.addEventListener('m06-incidences:search', function (event) {
                activeFilters = Object.assign({ worker_id: '', category: '', status: '', start_date: '', end_date: '' }, event.detail || {});
                closeSearchAfterDraw = true;
                if (dataTable) dataTable.ajax.reload(null, true);
            });
            $(table).on('click', '[data-m06-incidence-view]', function () {
                const row = dataTable.row($(this).closest('tr')).data();
                showIncidence(row, this.getAttribute('data-m06-incidence-view'));
            });
        }

        document.querySelectorAll('[data-m06-select2-modal]').forEach(bindModalWorkerSelect2);

        const detailModal = document.querySelector('#m06-incidence-detail-modal');
        if (detailModal && detailModal.dataset.m06CopyBound !== '1') {
            detailModal.dataset.m06CopyBound = '1';
            detailModal.addEventListener('click', function (event) {
                const button = event.target.closest('[data-m06-copy-reference]');
                if (!button) return;
                const value = button.getAttribute('data-m06-reference-value') || '';
                copyIncidenceReference(value, button);
            });
        }

        const createForm = document.querySelector('[data-m06-create-form]');
        if (createForm && createForm.dataset.m06DeadlineBound !== '1') {
            createForm.dataset.m06DeadlineBound = '1';
            const notice = createForm.querySelector('[data-m06-deadline]');
            const submit = createForm.querySelector('[data-m06-create-submit]');
            const worker = createForm.elements.worker_id;
            let requestNumber = 0;
            const refreshDeadline = async function () {
                const request = ++requestNumber;
                submit.disabled = true;
                const start = createForm.elements.start_date.value;
                const end = createForm.elements.end_date.value;
                if (!worker.value || !start || !end || end < start) {
                    notice.textContent = 'Selecciona al trabajador y un periodo válido para consultar la fecha límite.';
                    return;
                }
                notice.textContent = 'Consultando la fecha límite…';
                try {
                    const response = await window.axios.post(createForm.dataset.m06DeadlineUrl, {
                        operation: 'registration_deadline', workplace_id: createForm.elements.workplace_id.value,
                        worker_id: worker.value, start_date: start, end_date: end
                    }, { headers: { 'X-CSRF-TOKEN': createForm.elements._csrf_token.value, 'Accept': 'application/json' } });
                    if (request !== requestNumber) return;
                    const data = response.data;
                    if (!data || data.success !== true || typeof data.expired !== 'boolean'
                        || !/^\d{4}-\d{2}-\d{2}$/.test(data.deadline_date || '')) throw new Error();
                    const parts = data.deadline_date.split('-');
                    notice.textContent = 'Fecha límite de registro: ' + parts[2] + '/' + parts[1] + '/' + parts[0] + '. '
                        + (data.expired ? 'Plazo vencido. Ya no es posible registrar este periodo.' : 'Dentro del plazo.');
                    submit.disabled = data.expired || createForm.dataset.m06CreateReady !== '1';
                } catch (error) {
                    if (request !== requestNumber) return;
                    notice.textContent = error.response?.data?.message || 'No se pudo confirmar la fecha límite. Intenta nuevamente.';
                }
            };
            createForm.elements.start_date.addEventListener('change', refreshDeadline);
            createForm.elements.end_date.addEventListener('change', refreshDeadline);
            createForm.elements.start_date.addEventListener('input', refreshDeadline);
            createForm.elements.end_date.addEventListener('input', refreshDeadline);
            if (window.jQuery) window.jQuery(worker).on('change.m06Deadline', refreshDeadline);
            else worker.addEventListener('change', refreshDeadline);
            createForm.closest('.modal')?.addEventListener('shown.bs.modal', refreshDeadline);
        }

        const actionModal = document.querySelector('[data-m06-action-modal]');
        if (actionModal && actionModal.dataset.m06Bound !== '1') {
            actionModal.dataset.m06Bound = '1';
            const form = actionModal.querySelector('[data-m06-action-form]');
            const reason = actionModal.querySelector('[data-m06-reason]');
            const reasonLabel = actionModal.querySelector('[data-m06-reason-label]');
            const summaryWrap = actionModal.querySelector('[data-m06-action-summary-wrap]');
            const summaryBox = actionModal.querySelector('[data-m06-action-summary]');
            const dateFields = Array.from(actionModal.querySelectorAll('[data-m06-revision-date]'));
            const dateInputs = dateFields.map(function (field) { return field.querySelector('input'); }).filter(Boolean);
            const actionTitle = actionModal.querySelector('[data-m06-action-title]');
            const confirmLabel = actionModal.querySelector('[data-m06-confirm-label]');
            const submitLabel = actionModal.querySelector('[data-m06-submit-label]');
            const reasonConfig = {
                revision: [
                    'reason', 'Motivo de la corrección', true, 'Corregir datos de la incidencia',
                    'Registra una actualización del motivo, evidencia o periodo conservando el historial anterior.'
                ],
                resolve: [
                    'resolution_notes', 'Notas para revisión de Dirección', true, 'Enviar a revisión',
                    'Envía la incidencia con tus notas para decisión de Dirección. Esta acción no autoriza ni aplica la incidencia.'
                ],
                authorize: [
                    'action_notes', 'Notas de autorización (opcional)', false, 'Autorizar incidencia',
                    'Aprueba la incidencia y la deja activa para evaluación administrativa.'
                ],
                reject: [
                    'rejection_reason', 'Motivo del rechazo', true, 'Rechazar incidencia',
                    'Rechaza definitivamente la solicitud. No se aplicará en la asistencia del trabajador.'
                ],
                revoke: [
                    'revocation_reason', 'Motivo de la revocación', true, 'Revocar autorización',
                    'Deja sin efecto una incidencia activa y conserva el registro en el historial.'
                ]
            };
            document.addEventListener('click', function (event) {
                const trigger = event.target.closest('[data-m06-open-action]');
                if (!trigger || !form || !reason) return;
                const action = trigger.getAttribute('data-m06-action') || '';
                const endpoint = trigger.getAttribute('data-m06-action-url') || '';
                const config = reasonConfig[action];
                if (!config || !/^\/departamento-operativo\/recursos-humanos\/checador\/incidencias\/[0-9a-f-]{36}\/(revisiones|resolver|autorizar|rechazar|revocar)$/i.test(endpoint)) {
                    form.action = '';
                    return;
                }
                form.action = endpoint;
                form.querySelector('[name="workplace_id"]').value = trigger.getAttribute('data-m06-workplace') || '';
                form.querySelector('[name="expected_current_revision"]').value = trigger.getAttribute('data-m06-current-revision') || '';
                form.querySelector('[name="incidence_context_token"]').value = trigger.getAttribute('data-m06-context-token') || '';
                reason.name = config[0];
                reason.value = '';
                reason.required = config[2];
                reasonLabel.textContent = config[1];
                if (summaryWrap && summaryBox) {
                    summaryBox.textContent = config[4] || '';
                    summaryWrap.hidden = !config[4];
                }
                const revisionAction = action === 'revision';
                dateFields.forEach(function (field) { field.hidden = !revisionAction; });
                dateInputs.forEach(function (input, index) {
                    input.disabled = !revisionAction;
                    input.value = revisionAction ? (trigger.getAttribute(index === 0 ? 'data-m06-start' : 'data-m06-end') || '') : '';
                });
                const actionLabel = config[3];
                if (actionTitle) actionTitle.textContent = actionLabel;
                if (submitLabel) submitLabel.textContent = actionLabel;
                if (confirmLabel) confirmLabel.textContent = 'Confirmo ' + actionLabel.toLowerCase() + '.';
                const confirm = form.querySelector('[name="confirm_action"]');
                if (confirm) confirm.checked = false;
            });
            actionModal.addEventListener('hidden.bs.modal', function () {
                if (form) form.reset();
                if (form) form.action = '';
                if (summaryWrap) summaryWrap.hidden = true;
            });
        }

        const mutationFeedback = document.querySelector('[data-m06-operation-feedback]');
        if (mutationFeedback && mutationFeedback.dataset.m06Bound !== '1') {
            mutationFeedback.dataset.m06Bound = '1';
            document.addEventListener('submit', async function (event) {
                const form = event.target.closest('[data-m06-create-form], [data-m06-action-form]');
                if (!form || !window.axios || !form.action) return;
                const actionUrl = new URL(form.action, window.location.origin);
                if (actionUrl.origin !== window.location.origin
                    || !actionUrl.pathname.startsWith('/departamento-operativo/recursos-humanos/checador/incidencias/')) return;
                event.preventDefault();
                const submit = form.querySelector('[type="submit"]');
                if (submit?.disabled) return;
                if (submit) submit.disabled = true;
                mutationFeedback.className = 'alert alert-info text-body';
                mutationFeedback.textContent = 'Procesando la operación…';
                mutationFeedback.hidden = false;
                try {
                    const response = await window.axios.post(actionUrl.pathname, new FormData(form), {
                        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                        withCredentials: true
                    });
                    const result = response.data || {};
                    if (result.success !== true || typeof result.message !== 'string') {
                        throw new Error(result.message || 'La operación no pudo confirmarse.');
                    }
                    mutationFeedback.className = 'alert alert-success text-body';
                    mutationFeedback.textContent = result.message;
                    if (window.Notify && typeof window.Notify.success === 'function') {
                        window.Notify.success(result.message);
                    }
                    if (form.matches('[data-m06-create-form]')
                        && /^[A-Za-z0-9._:-]{1,64}$/.test(result.data?.idempotency_key || '')) {
                        form.elements.idempotency_key.value = result.data.idempotency_key;
                    }
                    const modal = form.closest('.modal');
                    if (modal && window.bootstrap?.Modal) window.bootstrap.Modal.getOrCreateInstance(modal).hide();
                    if (dataTable) dataTable.ajax.reload(null, false);
                } catch (error) {
                    const payload = error?.response?.data || {};
                    const errMsg = payload.message || error.message || 'La operación no pudo confirmarse.';
                    mutationFeedback.className = 'alert alert-warning text-body';
                    mutationFeedback.textContent = errMsg;
                    if (window.Notify && typeof window.Notify.warning === 'function') {
                        window.Notify.warning(errMsg);
                    }
                } finally {
                    if (submit) submit.disabled = false;
                }
            });
        }

        document.querySelectorAll('[data-m06-auto-open="1"]').forEach(function (modal) {
            if (window.bootstrap && window.bootstrap.Modal) window.bootstrap.Modal.getOrCreateInstance(modal).show();
        });
    }

    if (typeof document !== 'undefined') {
        document.addEventListener('m06-incidences:search', function (event) {
            activeFilters = Object.assign({ worker_id: '', category: '', status: '', start_date: '', end_date: '' }, event.detail || {});
        });
    }

    const exported = {
        sanitizeEmployeeNumber: sanitizeEmployeeNumber,
        formatActor: formatActor,
        formatPeriodDisplay: formatPeriodDisplay,
        categoryLabel: categoryLabel,
        statusLabel: statusLabel,
        resolveAllowedActions: resolveAllowedActions,
        renderActions: renderActions,
        buildHistoryEvents: buildHistoryEvents,
        extractIncidenceReference: extractIncidenceReference,
        copyIncidenceReference: copyIncidenceReference
    };
    if (typeof module === 'object' && module.exports) {
        module.exports = exported;
    } else {
        window.M06IncidencePresentation = exported;
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initializeM06Incidences, { once: true });
        } else {
            initializeM06Incidences();
        }
    }
}());
