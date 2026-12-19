(function () {
    'use strict';

    function generateIdempotencyKey() {
        if (window.crypto && typeof window.crypto.randomUUID === 'function') {
            return 'resp-' + window.crypto.randomUUID();
        }
        return 'resp-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 12);
    }

    function deepClone(value) {
        return JSON.parse(JSON.stringify(value));
    }

    function createEmptyRuleEditor() {
        return {
            action: '',
            actionLabel: '',
            actionDescription: '',
            general: {
                mode: 'POSITION',
                position_ids: [],
                user_ids: []
            },
            specifics: [],
            positionSearch: '',
            userSearch: '',
            error: ''
        };
    }

    function createEmptyReview() {
        return {
            effectiveFromLocal: '',
            effectiveUntilLocal: '',
            reason: '',
            idempotencyKey: '',
            loading: false,
            error: '',
            conflict: false,
            preview: null
        };
    }

    function checadorResponsibilitiesWorkspace() {
        return {
            workplaceId: 0,
            workplaceName: '',
            dataUrl: '',
            previewUrl: '',
            publishUrl: '',
            csrfToken: '',
            requestSeq: 0,

            loading: false,
            submitting: false,
            activeTab: 'responsibilities',
            workspaceState: 'legacy_model',
            globalMessage: '',
            expectedVersion: 0,

            canConfigure: false,
            permissions: {
                can_configure: false,
                capability_label: 'Solo consulta',
                read_only_notice: null
            },
            serverTime: {
                local_iso: '',
                local_display: '',
                default_effective_from_local: ''
            },
            model: {
                state: 'legacy_model',
                badge_label: '',
                badge_variant: 'info',
                summary_title: '',
                summary_message: '',
                version: 0,
                effective_from_local: '',
                effective_until_local: '',
                next_scheduled: null
            },
            actions: [],
            draftSeedRules: [],
            policies: {
                status: 'unavailable',
                version_label: 'No disponible',
                effective_from: '—',
                message: 'No fue posible consultar las políticas vigentes de autorización de incidencias.',
                items: []
            },
            history: {
                status: 'unavailable',
                message: 'No fue posible consultar el historial de versiones en este momento.',
                items: []
            },
            catalogs: {
                actions: [],
                incidence_types: [],
                modes: [],
                positions: [],
                users: [],
                notices: []
            },

            draftMode: false,
            draftRules: [],
            ruleEditor: createEmptyRuleEditor(),
            review: createEmptyReview(),
            historyDetail: null,
            feedback: {
                type: 'success',
                message: '',
                requiresReload: false
            },

            init: function () {
                var root = this.$el;
                if (!root) return;

                this.workplaceId = parseInt(root.dataset.workplaceId || '0', 10) || 0;
                this.dataUrl = root.dataset.dataUrl || '';
                this.previewUrl = root.dataset.previewUrl || '';
                this.publishUrl = root.dataset.publishUrl || '';
                this.csrfToken = this.readCsrfToken(root.dataset.csrfToken || '');

                var bootstrapNode = document.getElementById('checador-responsibilities-bootstrap');
                if (bootstrapNode && bootstrapNode.textContent) {
                    try {
                        var initial = JSON.parse(bootstrapNode.textContent);
                        this.applyWorkspacePayload(initial);
                    } catch (e) {
                        this.workspaceState = 'load_error';
                    }
                }

                this.bindStationSelector();
            },

            readCsrfToken: function (fallback) {
                var meta = document.querySelector('meta[name="csrf-token"]');
                if (meta && meta.getAttribute('content')) {
                    return meta.getAttribute('content');
                }
                return fallback || '';
            },

            bindStationSelector: function () {
                var self = this;
                if (typeof window.ModuleStationSelector === 'undefined') {
                    return;
                }
                window.ModuleStationSelector.init('checador', {
                    customReload: function (selectorInstance) {
                        var val = selectorInstance ? selectorInstance.getValue() : { id_estacion: null, id_depto: null };
                        var nextId = val.id_depto || val.id_estacion || null;
                        self.draftMode = false;
                        self.draftRules = [];
                        self.clearFeedback();
                        if (nextId) {
                            self.workplaceId = nextId;
                        }
                        self.reloadWorkspace(false, nextId);
                    }
                });
            },

            applyWorkspacePayload: function (payload) {
                if (!payload || typeof payload !== 'object') {
                    this.workspaceState = 'load_error';
                    return;
                }
                this.workspaceState = payload.state || (payload.ok ? 'legacy_model' : 'load_error');
                this.globalMessage = payload.message || '';

                if (payload.workplace) {
                    this.workplaceId = parseInt(payload.workplace.id || this.workplaceId, 10) || this.workplaceId;
                    this.workplaceName = payload.workplace.name || '';
                }
                if (payload.server_time) {
                    this.serverTime = payload.server_time;
                }
                if (payload.permissions) {
                    this.permissions = payload.permissions;
                    this.canConfigure = !!payload.permissions.can_configure;
                } else {
                    this.canConfigure = false;
                }
                if (payload.model) {
                    this.model = payload.model;
                }
                this.expectedVersion = parseInt(payload.expected_version || 0, 10) || 0;
                this.actions = Array.isArray(payload.actions) ? payload.actions : [];
                this.draftSeedRules = Array.isArray(payload.draft_seed_rules) ? payload.draft_seed_rules : [];
                if (payload.policies && typeof payload.policies === 'object') {
                    this.policies = payload.policies;
                } else {
                    this.policies = {
                        status: 'unavailable',
                        version_label: 'No disponible',
                        effective_from: '—',
                        message: 'No fue posible consultar las políticas vigentes de autorización de incidencias.',
                        items: []
                    };
                }
                if (payload.history && typeof payload.history === 'object') {
                    this.history = payload.history;
                } else {
                    this.history = {
                        status: 'unavailable',
                        message: 'No fue posible consultar el historial de versiones en este momento.',
                        items: []
                    };
                }
                if (payload.catalogs) {
                    this.catalogs = payload.catalogs;
                }
            },

            postJson: function (url, body) {
                var self = this;
                var token = this.readCsrfToken(this.csrfToken);
                var headers = { 'X-CSRF-TOKEN': token, 'Accept': 'application/json' };
                var payload = Object.assign({ _csrf_token: token }, body || {});
                return window.axios.post(url, payload, { headers: headers }).catch(function (error) {
                    var resp = error && error.response;
                    var newToken = resp && resp.status === 419 && resp.data && resp.data.new_token ? resp.data.new_token : null;
                    if (!newToken) {
                        return Promise.reject(error);
                    }
                    self.csrfToken = newToken;
                    var meta = document.querySelector('meta[name="csrf-token"]');
                    if (meta) meta.setAttribute('content', newToken);
                    var retryHeaders = { 'X-CSRF-TOKEN': newToken, 'Accept': 'application/json' };
                    var retryPayload = Object.assign({ _csrf_token: newToken }, body || {});
                    return window.axios.post(url, retryPayload, { headers: retryHeaders });
                });
            },

            reloadWorkspace: function (closeModals, explicitWorkplaceId) {
                var self = this;
                var seq = ++this.requestSeq;
                var targetId = explicitWorkplaceId !== undefined ? explicitWorkplaceId : this.workplaceId;

                if (closeModals) {
                    this.hideModal('resp-review-modal');
                    this.hideModal('resp-rule-modal');
                    this.draftMode = false;
                    this.draftRules = [];
                }

                this.loading = true;
                this.postJson(this.dataUrl, { workplace_id: targetId || null }).then(function (response) {
                    if (seq !== self.requestSeq) return;
                    self.applyWorkspacePayload(response.data);
                }).catch(function (error) {
                    if (seq !== self.requestSeq) return;
                    var data = error && error.response && error.response.data ? error.response.data : null;
                    if (data && data.state === 'out_of_scope') {
                        self.applyWorkspacePayload(data);
                    } else if (data && data.model) {
                        self.applyWorkspacePayload(data);
                    } else {
                        self.setFeedback('error', (data && data.message) || 'No fue posible consultar las responsabilidades administrativas.', false);
                    }
                }).finally(function () {
                    if (seq === self.requestSeq) {
                        self.loading = false;
                    }
                });
            },

            startDraft: function () {
                if (!this.canConfigure) return;
                this.clearFeedback();
                this.draftRules = deepClone(this.draftSeedRules || []);
                this.draftMode = true;
                this.activeTab = 'responsibilities';
            },

            discardDraft: function () {
                this.draftMode = false;
                this.draftRules = [];
                this.review = createEmptyReview();
                this.clearFeedback();
            },

            displayedActionRows: function () {
                if (!this.draftMode) {
                    return this.actions;
                }
                var self = this;
                var positionsMap = {};
                (this.catalogs.positions || []).forEach(function (p) {
                    positionsMap[p.id] = p.name;
                });
                var usersMap = {};
                (this.catalogs.users || []).forEach(function (u) {
                    usersMap[u.id] = u;
                });

                return (this.catalogs.actions || []).map(function (meta) {
                    var generalRule = null;
                    var specificRules = [];
                    self.draftRules.forEach(function (rule) {
                        if (rule.action !== meta.key) return;
                        var presented = self.presentDraftRule(rule, positionsMap, usersMap);
                        if (rule.incidence_type === '*') {
                            generalRule = presented;
                        } else {
                            specificRules.push(presented);
                        }
                    });
                    return {
                        action: meta.key,
                        label: meta.label,
                        description: meta.description,
                        order: meta.order,
                        configured: generalRule !== null,
                        general: generalRule,
                        specific_rules: specificRules
                    };
                });
            },

            presentDraftRule: function (rule, positionsMap, usersMap) {
                var modeMeta = (this.catalogs.modes || []).find(function (m) { return m.key === rule.mode; });
                var typeMeta = (this.catalogs.incidence_types || []).find(function (t) { return t.key === rule.incidence_type; });
                var positions = (rule.position_ids || []).map(function (id) {
                    return { id: id, name: positionsMap[id] || 'Puesto' };
                });
                var users = (rule.user_ids || []).map(function (id) {
                    var u = usersMap[id];
                    return { id: id, name: u ? u.name : 'Persona', position_name: u ? u.position_name : '' };
                });
                var valid = (rule.mode === 'POSITION' && positions.length > 0 && users.length === 0)
                    || (rule.mode === 'USER' && users.length > 0 && positions.length === 0)
                    || (rule.mode === 'POSITION_AND_USER' && positions.length > 0 && users.length > 0);
                var hasSubstitutes = (rule.mode === 'POSITION' && positions.length > 1)
                    || (rule.mode === 'USER' && users.length > 1)
                    || (rule.mode === 'POSITION_AND_USER' && (positions.length > 1 || users.length > 1));

                return {
                    action: rule.action,
                    incidence_type: rule.incidence_type,
                    incidence_type_label: rule.incidence_type === '*' ? 'Regla general' : (typeMeta ? typeMeta.label : rule.incidence_type),
                    mode: rule.mode,
                    mode_label: modeMeta ? modeMeta.label : rule.mode,
                    positions: positions,
                    users: users,
                    valid: valid,
                    has_substitutes: hasSubstitutes
                };
            },

            configuredActionsCount: function () {
                return this.displayedActionRows().filter(function (row) {
                    return !!row.general;
                }).length;
            },

            specificRulesCount: function () {
                return this.displayedActionRows().reduce(function (acc, row) {
                    return acc + (row.specific_rules ? row.specific_rules.length : 0);
                }, 0);
            },

            cleanDisplayText: function (value) {
                var text = String(value || '');
                if (!text) return '';
                return text
                    .replace(/No aplica\s*\(\s*modelo heredado\s*\)/gi, 'No aplica')
                    .replace(/Modelo administrativo heredado/gi, 'Configuración general')
                    .replace(/Modelo heredado/g, 'Configuración general')
                    .replace(/modelo heredado/g, 'configuración general')
                    .replace(/reglas heredadas/g, 'reglas generales')
                    .replace(/permisos heredados/g, 'permisos generales');
            },

            actionsKpiValue: function () {
                if (this.workspaceState === 'load_error') {
                    return 'No determinado';
                }
                if (!this.draftMode && this.workspaceState === 'legacy_model') {
                    return 'Sin personalización';
                }
                return this.configuredActionsCount() + ' de 5';
            },

            actionsKpiSubtext: function () {
                if (this.workspaceState === 'load_error') {
                    return 'No disponible en este momento';
                }
                if (!this.draftMode && this.workspaceState === 'legacy_model') {
                    return 'Usando reglas por defecto';
                }
                var specific = this.specificRulesCount();
                return specific > 0 ? (specific + ' regla(s) específica(s)') : 'Solo reglas generales';
            },

            historyBadgeLabel: function () {
                if (!this.history || this.history.status === 'unavailable') {
                    return 'N/D';
                }
                return Array.isArray(this.history.items) ? this.history.items.length : 'N/D';
            },

            openRuleModal: function (actionKey) {
                if (!this.canConfigure || !this.draftMode) return;
                var meta = (this.catalogs.actions || []).find(function (a) { return a.key === actionKey; });
                if (!meta) return;

                var existingGeneral = this.draftRules.find(function (r) {
                    return r.action === actionKey && r.incidence_type === '*';
                });
                var existingSpecifics = this.draftRules.filter(function (r) {
                    return r.action === actionKey && r.incidence_type !== '*';
                });

                this.ruleEditor = {
                    action: actionKey,
                    actionLabel: meta.label,
                    actionDescription: meta.description,
                    general: existingGeneral ? deepClone({
                        mode: existingGeneral.mode,
                        position_ids: existingGeneral.position_ids || [],
                        user_ids: existingGeneral.user_ids || []
                    }) : {
                        mode: 'POSITION',
                        position_ids: [],
                        user_ids: []
                    },
                    specifics: deepClone(existingSpecifics.map(function (r) {
                        return {
                            incidence_type: r.incidence_type,
                            mode: r.mode,
                            position_ids: r.position_ids || [],
                            user_ids: r.user_ids || []
                        };
                    })),
                    positionSearch: '',
                    userSearch: '',
                    error: ''
                };

                this.showModal('resp-rule-modal');
            },

            saveRuleModal: function () {
                var ed = this.ruleEditor;
                ed.error = '';

                var gMode = ed.general.mode;
                var gPos = gMode === 'USER' ? [] : ed.general.position_ids.slice();
                var gUsr = gMode === 'POSITION' ? [] : ed.general.user_ids.slice();

                if (gMode === 'POSITION' && gPos.length === 0) {
                    ed.error = 'Selecciona al menos un puesto para la regla general.';
                    return;
                }
                if (gMode === 'USER' && gUsr.length === 0) {
                    ed.error = 'Selecciona al menos una persona para la regla general.';
                    return;
                }
                if (gMode === 'POSITION_AND_USER' && (gPos.length === 0 || gUsr.length === 0)) {
                    ed.error = 'En «Por puesto y persona» debes seleccionar al menos un puesto y al menos una persona.';
                    return;
                }

                var seenTypes = {};
                var cleanedSpecifics = [];
                for (var i = 0; i < ed.specifics.length; i++) {
                    var sp = ed.specifics[i];
                    if (!sp.incidence_type || seenTypes[sp.incidence_type]) {
                        ed.error = 'Cada regla específica debe corresponder a un tipo de incidencia distinto.';
                        return;
                    }
                    seenTypes[sp.incidence_type] = true;

                    var sPos = sp.mode === 'USER' ? [] : (sp.position_ids || []).slice();
                    var sUsr = sp.mode === 'POSITION' ? [] : (sp.user_ids || []).slice();
                    if (sp.mode === 'POSITION' && sPos.length === 0) {
                        ed.error = 'Selecciona al menos un puesto en la regla específica #' + (i + 1) + '.';
                        return;
                    }
                    if (sp.mode === 'USER' && sUsr.length === 0) {
                        ed.error = 'Selecciona al menos una persona en la regla específica #' + (i + 1) + '.';
                        return;
                    }
                    if (sp.mode === 'POSITION_AND_USER' && (sPos.length === 0 || sUsr.length === 0)) {
                        ed.error = 'En la regla específica #' + (i + 1) + ' selecciona al menos un puesto y al menos una persona.';
                        return;
                    }
                    cleanedSpecifics.push({
                        action: ed.action,
                        incidence_type: sp.incidence_type,
                        mode: sp.mode,
                        position_ids: sPos,
                        user_ids: sUsr
                    });
                }

                var remaining = this.draftRules.filter(function (r) {
                    return r.action !== ed.action;
                });
                remaining.push({
                    action: ed.action,
                    incidence_type: '*',
                    mode: gMode,
                    position_ids: gPos,
                    user_ids: gUsr
                });
                cleanedSpecifics.forEach(function (r) {
                    remaining.push(r);
                });
                this.draftRules = remaining;
                this.hideModal('resp-rule-modal');
            },

            addSpecificRuleRow: function () {
                var available = this.availableSpecificTypes();
                if (available.length === 0) return;
                this.ruleEditor.specifics.push({
                    incidence_type: available[0].key,
                    mode: 'POSITION',
                    position_ids: [],
                    user_ids: []
                });
            },

            removeSpecificRuleRow: function (idx) {
                this.ruleEditor.specifics.splice(idx, 1);
            },

            availableSpecificTypes: function () {
                var used = {};
                (this.ruleEditor.specifics || []).forEach(function (s) {
                    used[s.incidence_type] = true;
                });
                return (this.catalogs.incidence_types || []).filter(function (t) {
                    return !used[t.key];
                });
            },

            isTypeUsedByOtherSpecific: function (typeKey, currentIdx) {
                return (this.ruleEditor.specifics || []).some(function (s, idx) {
                    return idx !== currentIdx && s.incidence_type === typeKey;
                });
            },

            openReviewModal: function () {
                if (!this.canConfigure || !this.draftMode) return;
                this.review = {
                    effectiveFromLocal: this.serverTime.default_effective_from_local || this.serverTime.local_iso || '',
                    effectiveUntilLocal: '',
                    reason: '',
                    idempotencyKey: generateIdempotencyKey(),
                    loading: false,
                    error: '',
                    conflict: false,
                    preview: null
                };
                this.showModal('resp-review-modal');
                this.refreshServerPreview();
            },

            refreshServerPreview: function () {
                var self = this;
                this.review.loading = true;
                this.review.error = '';
                this.review.conflict = false;
                this.review.idempotencyKey = generateIdempotencyKey();

                this.postJson(this.previewUrl, {
                    workplace_id: this.workplaceId,
                    rules: this.draftRules,
                    effective_from_local: this.review.effectiveFromLocal,
                    effective_until_local: this.review.effectiveUntilLocal || null,
                    reason: this.review.reason,
                    expected_version: this.expectedVersion
                }).then(function (response) {
                    self.review.preview = response.data;
                }).catch(function (error) {
                    var data = error && error.response && error.response.data ? error.response.data : null;
                    self.review.error = (data && data.message) || 'No fue posible validar la vista previa en el servidor.';
                    self.review.preview = null;
                }).finally(function () {
                    self.review.loading = false;
                });
            },

            confirmPublish: function () {
                var self = this;
                if (this.submitting || !this.canConfigure) return;
                if (!this.review.idempotencyKey) {
                    this.review.idempotencyKey = generateIdempotencyKey();
                }

                this.submitting = true;
                this.review.error = '';
                this.review.conflict = false;

                this.postJson(this.publishUrl, {
                    workplace_id: this.workplaceId,
                    rules: this.draftRules,
                    effective_from_local: this.review.effectiveFromLocal,
                    effective_until_local: this.review.effectiveUntilLocal || null,
                    reason: this.review.reason,
                    expected_version: this.expectedVersion,
                    idempotency_key: this.review.idempotencyKey
                }).then(function (response) {
                    var data = response.data || {};
                    if (data.workspace) {
                        self.applyWorkspacePayload(data.workspace);
                    }
                    self.draftMode = false;
                    self.draftRules = [];
                    self.hideModal('resp-review-modal');
                    self.setFeedback('success', data.message || 'La configuración se publicó correctamente.', false);
                }).catch(function (error) {
                    var resp = error && error.response;
                    var data = resp && resp.data ? resp.data : null;
                    var code = data && data.code ? data.code : '';
                    self.review.error = (data && data.message) || 'No fue posible publicar la configuración.';
                    self.review.conflict = code === 'version_conflict';
                    if (code === 'version_conflict') {
                        self.setFeedback('warning', self.review.error, true);
                    }
                }).finally(function () {
                    self.submitting = false;
                });
            },

            openHistoryDetail: function (item) {
                this.historyDetail = item;
                this.showModal('resp-history-detail-modal');
            },

            filteredPositions: function (term) {
                var q = (term || '').trim().toLowerCase();
                var list = this.catalogs.positions || [];
                if (!q) return list;
                return list.filter(function (p) {
                    return (p.name || '').toLowerCase().indexOf(q) !== -1;
                });
            },

            filteredUsers: function (term) {
                var q = (term || '').trim().toLowerCase();
                var list = this.catalogs.users || [];
                if (!q) return list;
                return list.filter(function (u) {
                    return (u.name || '').toLowerCase().indexOf(q) !== -1
                        || (u.position_name || '').toLowerCase().indexOf(q) !== -1;
                });
            },

            hasId: function (list, id) {
                return Array.isArray(list) && list.indexOf(id) !== -1;
            },

            toggleId: function (list, id) {
                if (!Array.isArray(list)) return;
                var idx = list.indexOf(id);
                if (idx === -1) {
                    list.push(id);
                } else {
                    list.splice(idx, 1);
                }
            },

            modeDescription: function (modeKey) {
                var found = (this.catalogs.modes || []).find(function (m) {
                    return m.key === modeKey;
                });
                return found ? found.description : '';
            },

            formatRuleSummaryInline: function (rule) {
                if (!rule) return '—';
                var posNames = (rule.positions || []).map(function (p) { return p.name; });
                var usrNames = (rule.users || []).map(function (u) { return u.name; });
                if (rule.mode === 'POSITION') {
                    return posNames.length > 0 ? posNames.join(', ') : 'Sin puestos';
                }
                if (rule.mode === 'USER') {
                    return usrNames.length > 0 ? usrNames.join(', ') : 'Sin personas';
                }
                return 'Puestos: ' + (posNames.join(', ') || '—') + ' · Personas: ' + (usrNames.join(', ') || '—');
            },

            badgeClass: function (variant) {
                switch (variant) {
                    case 'success':
                        return 'bg-success-subtle text-success border border-success-subtle';
                    case 'danger':
                        return 'bg-danger-subtle text-danger border border-danger-subtle';
                    case 'warning':
                        return 'bg-warning-subtle text-warning border border-warning-subtle';
                    case 'primary':
                        return 'bg-primary-subtle text-primary border border-primary-subtle';
                    case 'info':
                        return 'bg-info-subtle text-info border border-info-subtle';
                    default:
                        return 'bg-secondary-subtle text-secondary border border-secondary-subtle';
                }
            },

            setFeedback: function (type, message, requiresReload) {
                this.feedback = {
                    type: type || 'info',
                    message: message || '',
                    requiresReload: !!requiresReload
                };
            },

            clearFeedback: function () {
                this.feedback = {
                    type: 'success',
                    message: '',
                    requiresReload: false
                };
            },

            showModal: function (id) {
                var el = document.getElementById(id);
                if (!el || !window.bootstrap || !window.bootstrap.Modal) return;
                window.bootstrap.Modal.getOrCreateInstance(el).show();
            },

            hideModal: function (id) {
                var el = document.getElementById(id);
                if (!el || !window.bootstrap || !window.bootstrap.Modal) return;
                var instance = window.bootstrap.Modal.getInstance(el);
                if (instance) instance.hide();
            }
        };
    }

    window.checadorResponsibilitiesWorkspace = checadorResponsibilitiesWorkspace;
    document.addEventListener('alpine:init', function () {
        if (window.Alpine && typeof window.Alpine.data === 'function') {
            window.Alpine.data('checadorResponsibilitiesWorkspace', checadorResponsibilitiesWorkspace);
        }
    });
})();
