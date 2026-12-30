(function () {
  'use strict';

  const root = document.getElementById('checador-remote-attendance-root');
  if (!root) return;

  const $ = window.jQuery || null;
  const baseUrl = root.dataset.baseUrl || '';
  const workplaceId = Number(root.dataset.workplaceId || 0);
  const globalDirectory = root.dataset.globalDirectory === '1';
  const systemsDepartmentPolicy = root.dataset.systemsDepartmentPolicy === '1';
  const technicalOnly = root.dataset.technicalOnly === '1';
  const timezone = root.dataset.timezone || 'America/Mexico_City';
  let currentOperationTimezone = timezone;
  const csrfToken = root.dataset.csrfToken || '';
  const schemaReady = root.dataset.schemaReady === '1';

  const tableElement = document.getElementById('remote-attendance-table');
  const directoryStatusFilter = document.getElementById('remote-directory-status-filter');
  const addModalElement = document.getElementById('remote-add-modal');
  const identityModalElement = addModalElement;
  const revokeModalElement = document.getElementById('remote-revoke-modal');
  const historyModalElement = document.getElementById('remote-history-modal');
  const workerSelectElement = document.getElementById('remote-worker-select');
  const accountSelectElement = document.getElementById('remote-account-select');
  const identityAccountSelectElement = document.getElementById('remote-identity-account-select');
  const accountOptionsElement = document.getElementById('remote-account-options');
  const existingAccountFields = document.getElementById('remote-account-existing-fields');
  const createAccountFields = document.getElementById('remote-account-create-fields');

  const addModal = addModalElement && window.bootstrap ? bootstrap.Modal.getOrCreateInstance(addModalElement) : null;
  const identityModal = addModal;
  const revokeModal = revokeModalElement && window.bootstrap ? bootstrap.Modal.getOrCreateInstance(revokeModalElement) : null;
  const historyModal = historyModalElement && window.bootstrap ? bootstrap.Modal.getOrCreateInstance(historyModalElement) : null;

  let table = null;
  let selectedWorker = null;
  let selectedAccount = null;
  let identityTargetRow = null;
  let identitySelectedAccount = null;
  let identityMode = 'view';
  let accountMode = 'existing';
  let currentIdentityId = 0;
  let currentConfigurationWorkerId = 0;
  let currentConfigurationWorkplaceId = 0;
  let currentAuthorizationId = 0;
  let currentScheduleEditor = null;
  let currentScheduleTarget = null;
  let scheduleBaseline = null;
  let scheduleTouched = false;
  let scheduleWriteAllowed = false;
  let scheduleReadError = '';
  let scheduleSaveIdempotencyKey = '';
  let scheduleTemplateIdempotencyKey = '';
  let customScheduleMode = false;
  let scheduleBaselineComplex = false;
  let currentOperationWorkplaceId = workplaceId;
  let scheduleRequestSequence = 0;
  let busy = false;
  let identityBusy = false;
  let skipNextAddReset = false;
  let hideEmployeeSelectorForDirectoryRow = false;
  let sourcePolicyTarget = null;
  let sourcePolicyRequestBusy = false;
  let sourcePolicyIdempotency = null;
  let sourcePolicyRequestSequence = 0;

  const endpoint = (name) => `${baseUrl}/${name}`;
  const secureIdempotencyKey = () => {
    if (!window.crypto?.getRandomValues) throw new Error('El navegador no ofrece un generador seguro. Abre Portal3 por su conexión institucional y vuelve a intentarlo.');
    const bytes = new Uint8Array(24);
    window.crypto.getRandomValues(bytes);
    return Array.from(bytes, (value) => value.toString(16).padStart(2, '0')).join('');
  };
  const escapeHtml = (value) => String(value == null ? '' : value).replace(/[&<>"']/g, (char) => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'
  }[char]));
  const time12 = window.ChecadorRemoteTime12;
  const setTime12Value = (fieldOrId, value) => {
    const hidden = typeof fieldOrId === 'string' ? document.getElementById(fieldOrId) : fieldOrId;
    if (!hidden) return;
    const parts = time12?.from24(String(value || '')) || null;
    hidden.value = parts ? `${String(value).slice(0, 5)}` : '';
    const control = hidden.closest('[data-time12-control]');
    if (!control) return;
    const hour = control.querySelector('[data-time12-hour]');
    const minute = control.querySelector('[data-time12-minute]');
    const period = control.querySelector('[data-time12-period]');
    if (hour) hour.value = parts?.hour || '';
    if (minute) minute.value = parts?.minute || '';
    if (period) period.value = parts?.period || 'AM';
  };
  const syncTime12Value = (control) => {
    if (!control || !time12) return '';
    const hour = control.querySelector('[data-time12-hour]')?.value || '';
    const minute = control.querySelector('[data-time12-minute]')?.value || '';
    const period = control.querySelector('[data-time12-period]')?.value || '';
    const value = time12.to24(hour, minute, period);
    const hidden = control.querySelector('[data-time12-value]');
    if (hidden) hidden.value = value;
    return value;
  };
  const time12ControlMarkup = (fieldId, customAttribute = '', weekday = '') => {
    const hours = ['<option value="">hh</option>', ...Array.from({ length: 12 }, (_, index) => {
      const value = String(index + 1).padStart(2, '0');
      return `<option value="${value}">${value}</option>`;
    })].join('');
    const minutes = ['<option value="">mm</option>', ...Array.from({ length: 60 }, (_, index) => {
      const value = String(index).padStart(2, '0');
      return `<option value="${value}">${value}</option>`;
    })].join('');
    const allowedAttributes = ['data-custom-entry', 'data-custom-exit', 'data-custom-meal-start', 'data-custom-meal-end'];
    const extra = allowedAttributes.includes(customAttribute) ? ` ${customAttribute}="${escapeHtml(weekday)}"` : '';
    return `<div class="input-group input-group-sm time12-control" data-time12-control>
      <select id="${escapeHtml(fieldId)}-hour" class="form-select time12-hour" data-time12-hour aria-label="Hora, de 01 a 12">${hours}</select>
      <span class="input-group-text" aria-hidden="true">:</span>
      <select id="${escapeHtml(fieldId)}-minute" class="form-select time12-minute" data-time12-minute aria-label="Minutos, de 00 a 59">${minutes}</select>
      <select id="${escapeHtml(fieldId)}-period" class="form-select time12-period" data-time12-period aria-label="AM o PM"><option value="AM">AM</option><option value="PM">PM</option></select>
      <input type="hidden" id="${escapeHtml(fieldId)}" data-time12-value value=""${extra}>
    </div>`;
  };
  const formatEmployeeNumber = (raw) => {
    const clean = String(raw == null ? '' : raw).trim();
    if (!clean || clean === '0' || /^0+$/.test(clean)) return '';
    return `No. ${clean}`;
  };
  const post = async (name, data) => {
    if (!window.axios || typeof window.axios.post !== 'function') throw new Error('No está disponible el servicio de consulta.');
    let response;
    try {
      response = await window.axios.post(endpoint(name), data, {
        headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken }
      });
    } catch (cause) {
      const status = Number(cause?.response?.status || 0);
      const body = cause?.response?.data;
      const fallback = status === 403
        ? 'No tienes permiso para realizar esta acción.'
        : status === 419
          ? 'La sesión venció. Actualiza la página.'
          : status === 503
            ? 'El servicio no está disponible en este momento. Vuelve a intentarlo.'
            : 'No fue posible completar la operación. Revisa los datos e inténtalo nuevamente.';
      const error = new Error(typeof body?.message === 'string' ? body.message : fallback);
      error.status = status;
      error.code = typeof body?.code === 'string' ? body.code : '';
      throw error;
    }
    if (!response.data || response.data.success !== true) {
      const error = new Error(response.data?.message || 'No fue posible completar la operación.');
      error.status = response.status;
      error.code = response.data?.code || '';
      throw error;
    }
    return response.data;
  };
  const localNowPlusMinutes = (minutes) => {
    const date = new Date(Date.now() + minutes * 60000);
    const parts = new Intl.DateTimeFormat('en-CA', {
      timeZone: currentOperationTimezone, year: 'numeric', month: '2-digit', day: '2-digit',
      hour: '2-digit', minute: '2-digit', hourCycle: 'h23'
    }).formatToParts(date).reduce((result, part) => {
      if (part.type !== 'literal') result[part.type] = part.value;
      return result;
    }, {});
    return `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}`;
  };
  const localDateTimeForSchedule = (date, today) => {
    const selected = String(date || '');
    if (!/^\d{4}-\d{2}-\d{2}$/.test(selected)) return localNowPlusMinutes(5);
    return selected === String(today || '') ? localNowPlusMinutes(5) : `${selected}T00:00`;
  };
  const localDisplay = (value, displayTimezone = currentOperationTimezone) => {
    if (!value) return '—';
    const parsed = new Date(`${String(value).replace(' ', 'T').replace(/\.\d+$/, '')}Z`);
    if (Number.isNaN(parsed.getTime())) return 'Fecha no disponible';
    return new Intl.DateTimeFormat('es-MX', {
      timeZone: displayTimezone, dateStyle: 'medium', timeStyle: 'short'
    }).format(parsed);
  };
  const showMessage = (element, message, type) => {
    if (!element) return;
    element.className = `alert alert-${type || 'info'} text-body`;
    element.textContent = message;
  };
  const hideMessage = (element) => {
    if (!element) return;
    element.className = 'alert d-none';
    element.textContent = '';
  };
  const syncAccountMode = (requestedMode = accountMode) => {
    accountMode = requestedMode === 'create' ? 'create' : 'existing';
    const hasExistingIdentity = Boolean(currentIdentityId && selectedAccount?.id);
    accountOptionsElement?.classList.toggle('d-none', !selectedWorker || hasExistingIdentity);
    existingAccountFields?.classList.toggle('d-none', accountMode !== 'existing');
    createAccountFields?.classList.toggle('d-none', accountMode !== 'create' || hasExistingIdentity);
    if ($ && accountSelectElement) {
      $(accountSelectElement).prop('disabled', !selectedWorker || accountMode !== 'existing' || hasExistingIdentity).trigger('change.select2');
    }
    ['remote-account-username', 'remote-account-password', 'remote-account-password-confirmation'].forEach((id) => {
      const input = document.getElementById(id);
      if (input) input.required = accountMode === 'create' && Boolean(selectedWorker) && !hasExistingIdentity;
    });
  };
  const clearLimitedAccountCredentials = () => {
    ['remote-account-username', 'remote-account-password', 'remote-account-password-confirmation'].forEach((id) => {
      const input = document.getElementById(id);
      if (input) input.value = '';
    });
  };
  const badge = (label, tone) => `<span class="badge rounded-pill ${tone}">${escapeHtml(label)}</span>`;
  const telegramBadge = (state, identityState) => {
    if (identityState === 'REVOKED') return badge('Vínculo revocado', 'bg-secondary');
    const map = {
      VERIFIED: ['Verificado', 'bg-success'],
      NOT_LINKED: ['Sin vincular', 'bg-secondary'],
      AMBIGUOUS: ['Compartido · revisar', 'bg-warning text-dark'],
      UNVERIFIED: ['Sin verificar', 'bg-warning text-dark'],
      UNAVAILABLE: ['No disponible', 'bg-secondary'],
      not_applicable: ['Sin vínculo', 'bg-secondary']
    };
    const item = map[state] || ['Sin verificar', 'bg-warning text-dark'];
    return badge(item[0], item[1]);
  };
  const authorizationBadge = (state) => {
    const map = {
      CURRENT: ['Habilitada', 'bg-success'],
      SCHEDULED: ['Programada', 'bg-info'],
      PARTIAL_AUTHORIZATION: ['Parcial por localidad', 'bg-warning text-dark'],
      UNCONFIGURED: ['Sin configurar', 'bg-secondary'],
      NO_WORKPLACE: ['Sin adscripción', 'bg-warning text-dark'],
      WORKPLACE_REVIEW: ['Revisar adscripción', 'bg-danger'],
      NO_ACCOUNT: ['Sin cuenta vinculada', 'bg-secondary'],
      BLOCKED_TELEGRAM: ['Requiere Telegram', 'bg-warning text-dark'],
      BLOCKED_ACCOUNT: ['Cuenta inactiva', 'bg-danger'],
      BLOCKED_IDENTITY: ['Vínculo revocado', 'bg-secondary'],
      EXPIRED: ['Vencida', 'bg-secondary'],
      REVOKED: ['Revocada', 'bg-secondary'],
      NONE: ['Pendiente', 'bg-secondary']
    };
    const item = map[state] || ['No disponible', 'bg-secondary'];
    return badge(item[0], item[1]);
  };
  const historyEventLabel = (eventCode) => {
    const map = {
      AUTHORIZE: 'Asistencia remota autorizada',
      AUTHORIZED: 'Autorización registrada',
      CREATED: 'Autorización registrada',
      REVOKE: 'Asistencia remota revocada',
      REVOKED: 'Autorización revocada',
      IDENTITY_LINKED: 'Cuenta vinculada',
      IDENTITY_REVOKED: 'Cuenta desvinculada',
      UPDATED: 'Actualización'
    };
    return map[String(eventCode || '').toUpperCase()] || String(eventCode || 'Movimiento');
  };
  const humanAuditChanges = (changes, displayTimezone = currentOperationTimezone) => {
    const labels = {
      id: 'Registro', identity_id: 'Vínculo', authorization_id: 'Autorización',
      id_usuario: 'Usuario Portal3', id_personal: 'Personal RH', workplace_id: 'Localidad',
      estado: 'Estado', valido_desde_utc: 'Vigente desde', valido_hasta_utc: 'Vigente hasta',
      revocado_at_utc: 'Revocado el', motivo: 'Motivo', motivo_revocacion: 'Motivo de revocación'
    };
    const source = changes && typeof changes === 'object' && !Array.isArray(changes) ? changes : {};
    return Object.entries(source).filter(([key]) => Object.hasOwn(labels, key)).map(([key, value]) => {
      let rendered = value;
      if (key === 'id_usuario') rendered = `ID #${Number(value)}`;
      else if (key === 'id_personal') rendered = `ID #${Number(value)}`;
      else if (key === 'workplace_id') rendered = `ID #${Number(value)}`;
      else if (key === 'estado') rendered = String(value).toUpperCase() === 'ACTIVE' ? 'Vigente' : 'Revocada';
      else if (key === 'valido_desde_utc' || key === 'revocado_at_utc') rendered = localDisplay(value, displayTimezone);
      else if (key === 'valido_hasta_utc') rendered = value ? localDisplay(value, displayTimezone) : 'Permanente';
      else if (value === null || value === '') rendered = '—';
      return `<div><strong>${escapeHtml(labels[key])}:</strong> ${escapeHtml(String(rendered))}</div>`;
    }).join('') || '<span class="text-muted">Sin cambios adicionales.</span>';
  };
  const refreshTable = () => {
    if (table) table.ajax.reload(null, false);
  };
  const refreshTableConfirmed = () => new Promise((resolve, reject) => {
    if (!table) { resolve(true); return; }
    table.ajax.reload((response) => {
      if (response?.success === true) resolve(true);
      else reject(new Error(response?.message || 'No se pudo actualizar la lista con los datos guardados.'));
    }, false);
  });
  const readPersistedWorkerRow = async (worker, targetWorkplaceId) => {
    const searchTerm = String(worker?.worker_id || '').trim();
    if (!searchTerm) throw new Error('No fue posible verificar el resultado porque falta un dato de búsqueda del expediente.');
    const result = await post('datos', {
      workplace_id: globalDirectory ? 0 : workplaceId,
      draw: 1,
      start: 0,
      length: 10,
      worker_id: Number(worker.worker_id),
      search: { value: searchTerm, regex: false },
      order: [{ column: 0, dir: 'asc' }],
      status: ''
    });
    const row = (Array.isArray(result.data) ? result.data : []).find((item) => Number(item.worker_id) === Number(worker.worker_id));
    if (!row) throw new Error('El servidor no devolvió el expediente actualizado. No repitas el guardado; actualiza la lista e inténtalo de nuevo.');
    const place = globalDirectory
      ? (Array.isArray(row.workplaces) ? row.workplaces.find((item) => Number(item.id) === Number(targetWorkplaceId)) : null)
      : row;
    if (!place || Number(place.workplace_id || place.id || targetWorkplaceId) !== Number(targetWorkplaceId)
        || row.configuration_state !== 'VERIFIED') {
      throw new Error('El servidor no confirmó la adscripción laboral vigente para la localidad seleccionada. No repitas el guardado; revisa el historial laboral.');
    }
    return { row, workplace: place };
  };
  const rowWorkplaces = (row) => {
    if (Array.isArray(row?.workplaces) && row.workplaces.length) return row.workplaces;
    if (Number(row?.workplace_id || 0) > 0) return [{
      id: Number(row.workplace_id),
      name: row.rh_workplace?.name || root.dataset.workplaceName || 'Localidad RH verificada',
      timezone,
      today_local: row.workplace_today || root.dataset.workplaceToday || '',
      schedule_min_date: row.schedule_min_date || '',
      assignment_pre_bridge: row.configuration_state === 'BRIDGE_REQUIRED',
      assignment_current: row.configuration_state === 'VERIFIED',
      current_schedule: row.current_schedule || { status: 'unavailable', label: 'Sin asignar', description: '' },
      future_schedule: row.future_schedule || null,
      authorization_id: row.remote_authorization_id || null,
      authorization_state: row.remote_authorization_state || 'NONE',
      valid_from_utc: row.remote_valid_from_utc || null,
      valid_until_utc: row.remote_valid_until_utc || null,
      authorized_by: row.authorized_by || null,
      reason: row.authorization_reason || null,
      can_authorize: Boolean(row.can_authorize || row.can_authorize_after_bridge),
      can_authorize_after_bridge: Boolean(row.can_authorize_after_bridge),
      can_revoke: Boolean(row.can_revoke),
      can_manage_source_policy: Boolean(row.can_manage_source_policy),
      can_manage_schedule: Boolean(row.can_manage_schedule),
      can_read_schedule: Boolean(row.can_read_schedule)
    }];
    return [];
  };

  const updateSelectedSummary = () => {
    const target = document.getElementById('remote-selected-target');
    if (!target) return;
    if (!selectedWorker) {
      target.className = 'text-muted';
      target.textContent = 'Selecciona primero a una persona activa del padrón.';
      return;
    }
    const workerName = selectedWorker.employee_name || selectedWorker.name || '';
    const locations = rowWorkplaces(selectedWorker);
    const rhLocation = selectedWorker.rh_workplace?.name || (locations.length ? locations.map((loc) => loc.name).join(', ') : 'Localidad no verificable');
    const rhPosition = String(selectedWorker.rh_position || '');
    let accountHtml = selectedAccount
      ? `<div><strong>Usuario Portal3 ID #${Number(selectedAccount.id)}:</strong> ${escapeHtml(selectedAccount.name)} <span class="text-muted">(@${escapeHtml(selectedAccount.username || 'usuario no disponible')} · ${escapeHtml(selectedAccount.position || 'Puesto no disponible')})</span></div>`
      : (selectedWorker.account_name
        ? `<div><strong>Usuario Portal3 ID #${Number(selectedWorker.account_id || 0)}:</strong> ${escapeHtml(selectedWorker.account_name)} <span class="text-muted">(@${escapeHtml(selectedWorker.account_username || 'usuario no disponible')} · ${escapeHtml(selectedWorker.account_position || 'Puesto no disponible')})</span></div>`
        : accountMode === 'create'
          ? '<div class="text-muted"><strong>Cuenta Portal3:</strong> Se creará una cuenta con acceso limitado a asistencia.</div>'
          : '<div class="text-muted"><strong>Cuenta Portal3:</strong> Pendiente de seleccionar</div>');
    if (selectedWorker.identity_state === 'REVOKED' && !selectedAccount) {
      accountHtml = '<div class="text-muted"><strong>Cuenta Portal3:</strong> El vínculo anterior está revocado. Selecciona una cuenta activa para crear un nuevo vínculo.</div>';
    }
    target.className = 'text-body';
    target.innerHTML = `<div class="mb-1"><strong>Personal RH ID #${Number(selectedWorker.worker_id)} — ${escapeHtml(workerName)}</strong></div><div class="mb-1"><strong>Localidad registrada en RH:</strong> ${escapeHtml(rhLocation)}${rhPosition ? `<span class="text-muted"> · ${escapeHtml(rhPosition)}</span>` : ''}</div>${selectedWorker.identity_id ? `<div class="small text-muted">Vínculo ID #${Number(selectedWorker.identity_id)}</div>` : ''}${accountHtml}`;

    const prerequisite = document.getElementById('remote-configuration-prerequisite');
    if (prerequisite) {
      const configurationState = String(selectedWorker.configuration_state || 'REVIEW');
      const message = configurationState === 'BRIDGE_REQUIRED'
        ? (selectedWorker.can_confirm_assignment === true
          ? 'La localidad del expediente está identificada. Al guardar, una persona autorizada registrará el cambio con su nombre y fecha.'
          : (selectedWorker.configuration_message || 'Otra persona autorizada debe confirmar la localidad de este expediente.'))
        : configurationState === 'REVIEW'
          ? (selectedWorker.configuration_message || 'Recursos Humanos debe revisar la localidad del expediente antes de continuar.')
          : '';
      prerequisite.textContent = message;
      prerequisite.className = message
        ? `alert text-body ${configurationState === 'BRIDGE_REQUIRED' ? 'alert-warning' : 'alert-danger'} py-2 px-3 mt-2 mb-0`
        : 'd-none mt-2';
    }
  };

  const initSelect2Fields = () => {
    if (!$ || !$.fn?.select2 || !addModalElement) return;
    const $modalContent = $('#remote-add-modal .modal-content');

    if (workerSelectElement && !$(workerSelectElement).hasClass('select2-hidden-accessible')) {
      $(workerSelectElement).select2({
        dropdownParent: $modalContent,
        width: '100%',
        language: 'es',
        allowClear: true,
        minimumInputLength: 2,
        placeholder: 'Buscar empleado activo por nombre o número...',
        ajax: {
          delay: 300,
          transport: (params, success, failure) => {
            const term = String(params?.data?.term || '').trim();
            post('empleados', { workplace_id: globalDirectory ? 0 : workplaceId, search: term })
              .then((response) => success(response))
              .catch((error) => {
                showMessage(document.getElementById('remote-add-message'), error.message, 'danger');
                failure(error);
              });
          },
          processResults: (data) => ({
            results: (data?.workers || []).map((item) => ({
              id: String(item.worker_id),
              text: `${item.name}${formatEmployeeNumber(item.employee_number) ? ` (${formatEmployeeNumber(item.employee_number)})` : ''} · ID #${Number(item.worker_id)}`,
              worker: item
            }))
          })
        },
        templateResult: (option) => {
          if (option.loading || !option.worker) return option.text;
          const w = option.worker;
          const loc = Array.isArray(w.workplaces) && w.workplaces.length
            ? w.workplaces.map((item) => item.name).join(', ')
            : 'Sin adscripción confirmada';
          const numberLabel = formatEmployeeNumber(w.employee_number);
          return $(`<div><div class="fw-semibold">${escapeHtml(w.name)}</div><div class="small text-muted">${numberLabel ? `${escapeHtml(numberLabel)} · ` : ''}ID #${Number(w.worker_id)} · ${escapeHtml(loc)}</div></div>`);
        },
        templateSelection: (option) => option.text || 'Buscar empleado activo por nombre o número...'
      });

      $(workerSelectElement).on('select2:select', (event) => {
        const data = event.params?.data;
        const worker = data?.worker || null;
        selectedAccount = null;
        currentIdentityId = 0;
        if (accountSelectElement) {
          $(accountSelectElement).val(null).empty().prop('disabled', !worker).trigger('change.select2');
        }
        prepareConfigurationForWorker(worker, Boolean(worker && worker.can_configure === true));
        hideMessage(document.getElementById('remote-add-message'));
      });

      $(workerSelectElement).on('select2:clear', () => {
        selectedWorker = null;
        selectedAccount = null;
        currentIdentityId = 0;
        if (accountSelectElement) {
          $(accountSelectElement).val(null).empty().prop('disabled', true).trigger('change.select2');
        }
        prepareConfigurationForWorker(null, false);
      });
    }

    if (accountSelectElement && !$(accountSelectElement).hasClass('select2-hidden-accessible')) {
      $(accountSelectElement).select2({
        dropdownParent: $modalContent,
        width: '100%',
        language: 'es',
        allowClear: true,
        minimumInputLength: 2,
        placeholder: 'Buscar cuenta activa de Portal3 por nombre o usuario...',
        ajax: {
          delay: 300,
          transport: (params, success, failure) => {
            if (!selectedWorker) { success({ data: [] }); return; }
            const term = String(params?.data?.term || '').trim();
            post('cuentas', { workplace_id: globalDirectory ? 0 : workplaceId, worker_id: selectedWorker.worker_id, search: term })
              .then((response) => success(response))
              .catch((error) => {
                showMessage(document.getElementById('remote-add-message'), error.message, 'danger');
                failure(error);
              });
          },
          processResults: (data) => ({
            results: (data?.data || []).map((item) => ({
              id: String(item.id),
              text: `${item.name} (@${item.username} · ID #${Number(item.id)} · ${item.position || 'Puesto no disponible'})`,
              account: item,
              disabled: item.is_self === true && item.self_operation_allowed !== true
            }))
          })
        },
        templateResult: (option) => {
          if (option.loading || !option.account) return option.text;
          const acc = option.account;
          const selfNote = acc.is_self && acc.self_operation_allowed !== true ? ' · requiere otra persona autorizada' : '';
          return $(`<div><div class="fw-semibold">${escapeHtml(acc.name)}</div><div class="small text-muted">@${escapeHtml(acc.username)} · ID #${Number(acc.id)} · ${escapeHtml(acc.position || 'Puesto no disponible')}${selfNote}</div></div>`);
        },
        templateSelection: (option) => option.text || 'Buscar cuenta activa de Portal3...'
      });

      $(accountSelectElement).on('select2:select', (event) => {
        selectedAccount = event.params?.data?.account || null;
        if (selectedAccount) hideMessage(document.getElementById('remote-add-message'));
        const confirmation = document.getElementById('remote-account-link-confirmation');
        const confirmationSummary = document.getElementById('remote-account-link-confirmation-summary');
        const confirmed = document.getElementById('remote-account-link-confirmed');
        if (confirmation) confirmation.classList.toggle('d-none', !selectedAccount);
        if (confirmed) confirmed.checked = false;
        if (confirmationSummary && selectedAccount) {
          const locality = selectedWorker?.rh_workplace?.name
            || rowWorkplaces(selectedWorker).map((item) => item.name).join(', ')
            || 'Localidad pendiente';
          confirmationSummary.innerHTML = `Personal RH: <strong>${Number(selectedWorker?.worker_id || 0)} — ${escapeHtml(selectedWorker?.employee_name || selectedWorker?.name || '')} — ${escapeHtml(locality)}</strong><br>Usuario Portal3: <strong>${escapeHtml(identityAccountLabel(selectedAccount.id, selectedAccount.name, selectedAccount.username, selectedAccount.position))}</strong>`;
        }
        updateSelectedSummary();
        syncConfigurationSections(selectedWorker, false);
      });

      $(accountSelectElement).on('select2:clear', () => {
        selectedAccount = null;
        document.getElementById('remote-account-link-confirmation')?.classList.add('d-none');
        const confirmed = document.getElementById('remote-account-link-confirmed');
        if (confirmed) confirmed.checked = false;
        updateSelectedSummary();
        syncConfigurationSections(selectedWorker, false);
      });
    }

    if (identityAccountSelectElement && !$(identityAccountSelectElement).hasClass('select2-hidden-accessible')) {
      const $identityModalContent = $('#remote-add-modal .modal-content');
      $(identityAccountSelectElement).select2({
        dropdownParent: $identityModalContent,
        width: '100%',
        language: 'es',
        allowClear: true,
        minimumInputLength: 1,
        placeholder: 'Buscar por ID, nombre, usuario o puesto...',
        ajax: {
          delay: 300,
          transport: (params, success, failure) => {
            if (!identityTargetRow) { success({ data: [] }); return; }
            const term = String(params?.data?.term || '').trim();
            post('cuentas', {
              workplace_id: globalDirectory ? 0 : Number(identityTargetRow.workplace_id || workplaceId),
              worker_id: Number(identityTargetRow.worker_id), search: term
            }).then((response) => success(response)).catch((error) => {
              showMessage(document.getElementById('remote-identity-message'), error.message, 'danger');
              failure(error);
            });
          },
          processResults: (data) => ({
            results: (data?.data || []).map((item) => ({
              id: String(item.id),
              text: `${item.name} (@${item.username} · ID #${Number(item.id)} · ${item.position || 'Puesto no disponible'})`,
              account: item,
              disabled: item.is_self === true && item.self_operation_allowed !== true
            }))
          })
        },
        templateResult: (option) => {
          if (option.loading || !option.account) return option.text;
          const acc = option.account;
          const selfNote = acc.is_self && acc.self_operation_allowed !== true ? ' · requiere otra persona autorizada' : '';
          return $(`<div><div class="fw-semibold">${escapeHtml(acc.name)}</div><div class="small text-muted">@${escapeHtml(acc.username)} · ID #${Number(acc.id)} · ${escapeHtml(acc.position || 'Puesto no disponible')}${selfNote}</div></div>`);
        },
        templateSelection: (option) => option.text || 'Buscar por ID, nombre, usuario o puesto...'
      });
      $(identityAccountSelectElement).on('select2:select', (event) => {
        identitySelectedAccount = event.params?.data?.account || null;
        document.getElementById('remote-identity-review')?.classList.add('d-none');
        document.getElementById('remote-identity-confirm-link')?.classList.add('d-none');
        if (identityMode === 'link' || identityMode === 'change') {
          document.getElementById('remote-identity-prepare-link')?.classList.remove('d-none');
        }
        hideMessage(document.getElementById('remote-identity-message'));
      });
      $(identityAccountSelectElement).on('select2:clear', () => {
        identitySelectedAccount = null;
        document.getElementById('remote-identity-review')?.classList.add('d-none');
        document.getElementById('remote-identity-confirm-link')?.classList.add('d-none');
        if (identityMode === 'link' || identityMode === 'change') {
          document.getElementById('remote-identity-prepare-link')?.classList.remove('d-none');
        }
      });
    }
  };

  document.querySelectorAll('input[name="remote-account-mode"]').forEach((input) => {
    input.addEventListener('change', (event) => {
      if (!event.currentTarget.checked) return;
      selectedAccount = null;
      if (accountMode !== event.currentTarget.value) clearLimitedAccountCredentials();
      if ($ && accountSelectElement) {
        $(accountSelectElement).val(null).empty().trigger('change.select2');
      }
      syncAccountMode(event.currentTarget.value);
      updateSelectedSummary();
      syncConfigurationSections(selectedWorker, false);
    });
  });

  const resetAddFlow = () => {
    selectedWorker = null;
    selectedAccount = null;
    sourcePolicyRequestSequence++;
    sourcePolicyTarget = null;
    currentIdentityId = 0;
    currentConfigurationWorkerId = 0;
    currentConfigurationWorkplaceId = 0;
    currentAuthorizationId = 0;
    accountMode = 'existing';
    hideEmployeeSelectorForDirectoryRow = false;
    document.getElementById('remote-employee-selector-wrap')?.classList.remove('d-none');
    const existingModeInput = document.getElementById('remote-account-mode-existing');
    if (existingModeInput) existingModeInput.checked = true;
    clearLimitedAccountCredentials();
    document.getElementById('remote-identity-steps')?.classList.remove('d-none');
    document.getElementById('remote-account-link-confirmation')?.classList.add('d-none');
    const identityConfirmation = document.getElementById('remote-account-link-confirmed');
    if (identityConfirmation) identityConfirmation.checked = false;
    document.getElementById('remote-identity-management-panel')?.classList.add('d-none');
    document.getElementById('remote-schedule-section')?.classList.add('d-none');
    document.getElementById('remote-authorization-section')?.classList.add('d-none');
    document.getElementById('remote-identity-section')?.classList.remove('d-none');
    document.getElementById('remote-source-policy-section')?.classList.add('d-none');
    document.getElementById('remote-source-policy-revoke-note')?.classList.add('d-none');
    ['remote-source-policy-mode', 'remote-source-policy-validity', 'remote-source-policy-approval', 'remote-source-policy-reason']
      .forEach((id) => { const field = document.getElementById(id); if (field) field.disabled = true; });
    const sourcePolicySave = document.getElementById('remote-source-policy-save');
    if (sourcePolicySave) {
      sourcePolicySave.disabled = true;
      sourcePolicySave.textContent = 'Programar modalidad';
      sourcePolicySave.removeAttribute('aria-busy');
    }
    if ($ && workerSelectElement) {
      $(workerSelectElement).val(null).empty().prop('disabled', false).trigger('change.select2');
    }
    if ($ && accountSelectElement) {
      $(accountSelectElement).val(null).empty().prop('disabled', true).trigger('change.select2');
    }
    syncAccountMode('existing');
    document.getElementById('remote-schedule-fields')?.classList.add('d-none');
    document.getElementById('remote-schedule-access-message')?.classList.add('d-none');
    document.getElementById('remote-schedule-no-locality')?.classList.add('d-none');
    const titleEl = document.getElementById('remote-add-title');
    if (titleEl) titleEl.innerHTML = '<i class="ti ti-settings me-1" aria-hidden="true"></i>Configurar asistencia remota';
    const modeSelect = document.getElementById('remote-mode');
    if (modeSelect) modeSelect.value = 'PERMANENT';
    const validFrom = document.getElementById('remote-valid-from');
    if (validFrom) {
      validFrom.value = localNowPlusMinutes(5);
      delete validFrom.dataset.userEdited;
    }
    const validUntil = document.getElementById('remote-valid-until');
    if (validUntil) validUntil.value = '';
    document.getElementById('remote-valid-until-wrap')?.classList.add('d-none');
    const linkButton = document.getElementById('remote-link-account');
    if (linkButton) linkButton.disabled = true;
    const scheduleButton = document.getElementById('remote-schedule-save');
    if (scheduleButton) scheduleButton.disabled = true;
    const authorizationButton = document.getElementById('remote-authorize-attendance');
    if (authorizationButton) authorizationButton.disabled = false;
    clearScheduleEditor();
    hideMessage(document.getElementById('remote-add-message'));
    updateSelectedSummary();
  };

  const clearScheduleEditor = () => {
    destroyScheduleSelect2();
    currentScheduleEditor = null;
    currentScheduleTarget = null;
    scheduleBaseline = null;
    scheduleTouched = false;
    scheduleWriteAllowed = false;
    scheduleReadError = '';
    customScheduleMode = false;
    scheduleBaselineComplex = false;
    scheduleSaveIdempotencyKey = '';
    scheduleTemplateIdempotencyKey = '';
    const content = document.getElementById('remote-schedule-custom-content');
    if (content) content.textContent = 'Elige una opción para cada día que quieras cambiar.';
    const details = document.getElementById('remote-schedule-custom-details');
    if (details) details.open = false;
    document.querySelectorAll('[data-main-weekday]').forEach((input) => { input.checked = false; });
    ['remote-schedule-entry', 'remote-schedule-exit', 'remote-schedule-meal-start', 'remote-schedule-meal-end']
      .forEach((id) => setTime12Value(id, ''));
    const meal = document.getElementById('remote-schedule-meal-enabled');
    if (meal) meal.checked = false;
    updateScheduleModeHint();
    updateScheduleControlPermissions();
    document.getElementById('remote-schedule-retry')?.classList.add('d-none');
    hideMessage(document.getElementById('remote-schedule-message'));
  };

  const chooseCurrentLocation = (row) => {
    const locations = rowWorkplaces(row);
    if (locations.length !== 1 || row.can_configure !== true
        || !['VERIFIED', 'BRIDGE_REQUIRED'].includes(String(row.configuration_state || ''))) return null;
    return locations[0];
  };

  const syncConfigurationSections = async (row, loadSchedule = true) => {
    const scheduleSection = document.getElementById('remote-schedule-section');
    const scheduleFields = document.getElementById('remote-schedule-fields');
    const noLocality = document.getElementById('remote-schedule-no-locality');
    const authorizationFields = document.getElementById('remote-authorization-fields');
    const authorizationSection = document.getElementById('remote-authorization-section');
    const scheduleAccessMessage = document.getElementById('remote-schedule-access-message');
    const linkButton = document.getElementById('remote-link-account');
    const linkMessage = document.getElementById('remote-link-account-message');
    const authorizationButton = document.getElementById('remote-authorize-attendance');
    if (!row) {
      scheduleSection?.classList.add('d-none');
      scheduleFields?.classList.add('d-none');
      noLocality?.classList.add('d-none');
      authorizationSection?.classList.add('d-none');
      scheduleAccessMessage?.classList.add('d-none');
      if (linkButton) linkButton.disabled = true;
      if (linkMessage) linkMessage.textContent = 'Selecciona un empleado RH y una cuenta Portal3 para preparar la vinculación.';
      clearScheduleEditor();
      return;
    }

    syncAccountMode(accountMode);
    const location = chooseCurrentLocation(row);
    const hasTargetLocation = Boolean(location);
    const systemActor = systemsDepartmentPolicy && !technicalOnly;
    const canLink = !currentIdentityId && (systemActor || row.can_link === true);
    const linkConfirmed = accountMode === 'create'
      ? Boolean(document.getElementById('remote-account-username')?.value.trim()
        && document.getElementById('remote-account-password')?.value
        && document.getElementById('remote-account-password-confirmation')?.value)
      : Boolean(selectedAccount && document.getElementById('remote-account-link-confirmed')?.checked === true);
    if (linkButton) {
      linkButton.disabled = busy || !canLink || !selectedWorker || !linkConfirmed;
      linkButton.textContent = accountMode === 'create' ? 'Crear cuenta y vincular' : 'Vincular cuenta';
      linkButton.setAttribute('aria-busy', busy ? 'true' : 'false');
    }
    if (linkMessage) {
      linkMessage.textContent = currentIdentityId > 0
        ? `Vínculo #${currentIdentityId} activo.`
        : !selectedWorker ? 'Selecciona un empleado RH.'
          : !canLink ? 'Tu perfil no puede administrar esta vinculación.'
            : accountMode === 'create' && !linkConfirmed ? 'Completa los datos de la cuenta Portal3.'
              : accountMode === 'existing' && !selectedAccount ? 'Selecciona una cuenta activa de Portal3.'
                : accountMode === 'existing' && !document.getElementById('remote-account-link-confirmed')?.checked
                  ? 'Revisa las identidades y marca la confirmación para habilitar la vinculación.'
                  : 'La vinculación sólo guardará la relación entre este empleado RH y esta cuenta Portal3.';
    }

    const canReadSchedule = hasTargetLocation && (systemActor
      || row.can_read_schedule === true || location.can_read_schedule === true);
    scheduleSection?.classList.remove('d-none');
    scheduleFields?.classList.toggle('d-none', !canReadSchedule);
    noLocality?.classList.toggle('d-none', hasTargetLocation);
    scheduleAccessMessage?.classList.toggle('d-none', !hasTargetLocation || canReadSchedule);
    authorizationSection?.classList.toggle('d-none', technicalOnly);

    if (location) {
      currentOperationWorkplaceId = Number(location.id);
      currentOperationTimezone = location.timezone || timezone;
      const authStatus = document.getElementById('remote-authorization-status');
      const authorizationState = String(location.authorization_state || 'NONE');
      const authorizationExists = Number(location.authorization_id || 0) > 0
        && ['CURRENT', 'SCHEDULED', 'BLOCKED_TELEGRAM', 'BLOCKED_ACCOUNT', 'BLOCKED_IDENTITY'].includes(authorizationState);
      authorizationFields?.classList.remove('d-none');
      const canWriteAuthorization = systemActor || location.can_authorize === true || location.can_authorize_after_bridge === true;
      const authorizationMessage = document.getElementById('remote-authorization-action-message');
      if (authorizationButton) authorizationButton.disabled = busy || authorizationExists;
      if (authorizationMessage) authorizationMessage.textContent = authorizationExists
        ? `Ya existe una autorización ${authorizationState === 'CURRENT' ? 'vigente' : 'registrada'} para ${location.name}.`
        : !canWriteAuthorization ? (location.authorization_message || 'Tu perfil no tiene permiso para autorizar asistencia en esta localidad.')
          : !currentIdentityId ? 'Vincula primero la cuenta Portal3 para registrar la autorización de esta persona.'
            : 'Telegram se valida al registrar asistencia; no bloquea esta configuración administrativa.';
      if (authStatus) authStatus.textContent = authorizationExists
        ? `La autorización ya está ${authorizationState === 'CURRENT' ? 'vigente' : 'registrada'} para ${location.name}.`
        : (canWriteAuthorization
          ? `La autorización se aplicará a ${location.name}.`
          : (location.authorization_message || 'Tu perfil no puede registrar esta autorización. Solicita que la complete una persona autorizada.'));
      document.querySelectorAll('#remote-authorization-fields input, #remote-authorization-fields select')
        .forEach((control) => { control.disabled = busy || !canWriteAuthorization || authorizationExists; });
      const scheduleStart = document.getElementById('remote-schedule-effective-start');
      const minimum = String(location.schedule_min_date || row.schedule_min_date || location.today_local || '');
      const isNewContext = currentConfigurationWorkerId !== Number(row.worker_id)
        || currentConfigurationWorkplaceId !== Number(location.id);
      if (scheduleStart) {
        scheduleStart.min = minimum;
        if (isNewContext || !scheduleStart.value || scheduleStart.value < minimum) scheduleStart.value = minimum;
      }
      if (isNewContext) {
        const validFrom = document.getElementById('remote-valid-from');
        if (validFrom) {
          delete validFrom.dataset.userEdited;
          validFrom.value = localDateTimeForSchedule(scheduleStart?.value || minimum, location.today_local || minimum);
        }
        currentConfigurationWorkerId = Number(row.worker_id);
        currentConfigurationWorkplaceId = Number(location.id);
      } else {
        const validFrom = document.getElementById('remote-valid-from');
        if (validFrom && !validFrom.dataset.userEdited && scheduleStart?.value) {
          validFrom.value = localDateTimeForSchedule(scheduleStart.value, location.today_local || minimum);
        }
      }
      if (loadSchedule && canReadSchedule && !currentScheduleEditor) {
        scheduleFields?.classList.remove('d-none');
        await openScheduleEditor(row, location, scheduleStart?.value || minimum);
      } else if (!canReadSchedule && currentScheduleEditor) {
        clearScheduleEditor();
      }
      if (authorizationButton) authorizationButton.disabled = busy || authorizationExists;
      return;
    }
    authorizationFields?.classList.remove('d-none');
    document.querySelectorAll('#remote-authorization-fields input, #remote-authorization-fields select')
      .forEach((control) => { control.disabled = busy || !systemActor; });
    const authorizationMessage = document.getElementById('remote-authorization-action-message');
    if (authorizationMessage) authorizationMessage.textContent = 'Se requiere una localidad laboral vigente para autorizar; la vinculación de cuenta puede realizarse antes.';
    if (authorizationButton) authorizationButton.disabled = busy;
    scheduleAccessMessage?.classList.add('d-none');
    clearScheduleEditor();
  };

  const prepareConfigurationForWorker = (row, loadSchedule = true) => {
    selectedWorker = row ? {
      ...row,
      name: row.employee_name || row.name || '',
      employee_name: row.employee_name || row.name || '',
      worker_id: Number(row.worker_id || 0),
      employee_number: row.employee_number || ''
    } : null;
    currentIdentityId = selectedWorker?.identity_state === 'ACTIVE' ? Number(selectedWorker.identity_id || 0) : 0;
    selectedAccount = currentIdentityId ? {
      id: Number(selectedWorker.account_id || 0),
      name: selectedWorker.account_name || '',
      username: selectedWorker.account_username || '',
      position: selectedWorker.account_position || 'Puesto no disponible'
    } : null;
    accountMode = 'existing';
    document.getElementById('remote-employee-selector-wrap')?.classList.toggle('d-none', hideEmployeeSelectorForDirectoryRow);
    const existingModeInput = document.getElementById('remote-account-mode-existing');
    if (existingModeInput) existingModeInput.checked = true;
    clearLimitedAccountCredentials();
    if ($ && workerSelectElement && selectedWorker) {
      const employeeNumber = formatEmployeeNumber(selectedWorker.employee_number);
      const label = `${selectedWorker.name}${employeeNumber ? ` (${employeeNumber})` : ''} · ID #${selectedWorker.worker_id}`;
      $(workerSelectElement).empty().append(new Option(label, String(selectedWorker.worker_id), true, true))
        .prop('disabled', true).trigger('change.select2');
    } else if ($ && workerSelectElement) {
      $(workerSelectElement).val(null).empty().prop('disabled', false).trigger('change.select2');
    }
    if ($ && accountSelectElement) {
      if (selectedAccount && selectedAccount.id > 0) {
        const label = `${selectedAccount.name} (@${selectedAccount.username} · ID #${selectedAccount.id} · ${selectedAccount.position})`;
        $(accountSelectElement).empty().append(new Option(label, String(selectedAccount.id), true, true))
          .prop('disabled', true).trigger('change.select2');
      } else {
        $(accountSelectElement).val(null).empty().prop('disabled', !selectedWorker).trigger('change.select2');
      }
    }
    syncAccountMode('existing');
    updateSelectedSummary();
    currentScheduleEditor = null;
    currentScheduleTarget = null;
    scheduleBaseline = null;
    syncConfigurationSections(selectedWorker, loadSchedule).catch((error) => {
      showMessage(document.getElementById('remote-add-message'), error.message, 'danger');
    });
    const linkButton = document.getElementById('remote-link-account');
    if (linkButton) linkButton.disabled = busy || !selectedWorker || !selectedAccount;
  };

  const openConfiguration = (row = null) => {
    initSelect2Fields();
    resetAddFlow();
    hideEmployeeSelectorForDirectoryRow = Boolean(row);
    prepareConfigurationForWorker(row, false);
    skipNextAddReset = true;
    addModal?.show();
    if (row) syncConfigurationSections(selectedWorker, true);
  };

  const sourcePolicyModeLabel = (mode) => ({
    BIOMETRIC_ONLY: 'Solo lector biométrico',
    REMOTE_ONLY: 'Asistencia remota',
    MIXED: 'Lector biométrico y asistencia remota'
  })[String(mode || '')] || '';
  const syncSourcePolicySave = () => {
    const button = document.getElementById('remote-source-policy-save');
    const mode = document.getElementById('remote-source-policy-mode');
    const effectiveDate = document.getElementById('remote-source-policy-validity');
    const approvalRef = document.getElementById('remote-source-policy-approval');
    const reason = document.getElementById('remote-source-policy-reason');
    const approvalValue = String(approvalRef?.value || '').trim();
    const reasonValue = String(reason?.value || '').trim();
    if (!button) return;
    button.disabled = sourcePolicyRequestBusy || !sourcePolicyTarget?.currentPolicy
      || !['BIOMETRIC_ONLY', 'REMOTE_ONLY', 'MIXED'].includes(String(mode?.value || ''))
      || !/^\d{4}-\d{2}-\d{2}$/.test(String(effectiveDate?.value || ''))
      || String(effectiveDate?.value || '') <= String(sourcePolicyTarget?.todayLocal || '')
      || !/^[A-Za-z0-9._:\/-]{8,80}$/.test(approvalValue)
      || reasonValue.length < 5 || reasonValue.length > 500;
  };
  const plusOneLocalDate = (value) => {
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(value || ''));
    if (!match) return '';
    const date = new Date(Date.UTC(Number(match[1]), Number(match[2]) - 1, Number(match[3]) + 1));
    return `${date.getUTCFullYear()}-${String(date.getUTCMonth() + 1).padStart(2, '0')}-${String(date.getUTCDate()).padStart(2, '0')}`;
  };
  const renderSourcePolicyHistory = (data) => {
    const target = document.getElementById('remote-source-policy-history');
    if (!target) return;
    if (!Array.isArray(data?.history)) {
      target.textContent = 'No fue posible consultar el historial de modalidades.';
      return;
    }
    const history = data.history;
    if (!history.length) {
      target.textContent = 'No hay versiones registradas en el historial.';
      return;
    }
    const effectiveDate = String(data?.effective_date || '');
    const effectivePolicy = data?.effective_policy && typeof data.effective_policy === 'object'
      ? data.effective_policy : null;
    const samePolicy = (left, right) => Boolean(left && right)
      && String(left.id) === String(right.id)
      && Number(left.policy_version) === Number(right.policy_version);
    const rowState = (policy) => {
      if (String(policy.effective_from_local_date || '') > effectiveDate) {
        return policy.policy_state === 'REVOKED' ? 'Revocación programada' : 'Cambio programado';
      }
      if (samePolicy(policy, effectivePolicy)) {
        return policy.policy_state === 'REVOKED' ? 'Revocada' : 'Vigente';
      }
      return policy.policy_state === 'REVOKED' ? 'Revocada' : 'Anterior';
    };
    const renderRows = (items) => `<div class="table-responsive"><table class="table table-sm align-middle mb-0">
      <thead><tr><th scope="col">Fecha efectiva</th><th scope="col">Modalidad</th><th scope="col">Estado</th><th scope="col">Responsable</th><th scope="col">Referencia</th></tr></thead>
      <tbody>${items.map((policy) => `<tr>
        <td class="text-nowrap">${escapeHtml(policy.effective_from_local_date)}</td>
        <td>${escapeHtml(sourcePolicyModeLabel(policy.source_mode) || 'Modalidad no disponible')}</td>
        <td>${escapeHtml(rowState(policy))}</td>
        <td class="text-nowrap">${Number.isInteger(policy.approved_by_user_id) && policy.approved_by_user_id > 0
          ? `Usuario Portal3 #${policy.approved_by_user_id}` : 'No disponible'}</td>
        <td>${escapeHtml(policy.approval_ref)}</td>
      </tr>${String(policy.reason || '').trim() ? `<tr class="border-top-0"><td colspan="5" class="pt-0 small text-body-secondary">${escapeHtml(policy.reason)}</td></tr>` : ''}`).join('')}</tbody>
    </table></div>`;
    const future = history.filter((policy) => String(policy?.effective_from_local_date || '') > effectiveDate);
    const prior = history.filter((policy) => String(policy?.effective_from_local_date || '') <= effectiveDate);
    const sections = [];
    if (future.length) sections.push(`<h6 class="fw-semibold mt-2 mb-2">Cambios futuros programados</h6>${renderRows(future)}`);
    if (prior.length) sections.push(`<h6 class="fw-semibold ${future.length ? 'mt-4' : 'mt-2'} mb-2">Historial de cambios</h6>${renderRows(prior)}`);
    if (data?.history_may_be_truncated === true) {
      sections.push(`<div class="alert alert-info text-body small mt-3 mb-0" role="status">Se muestran las ${Number(data.history_limit)} versiones más recientes; puede haber versiones anteriores.</div>`);
    }
    target.innerHTML = sections.join('');
  };
  const renderSourcePolicyState = (data) => {
    const current = document.getElementById('remote-source-policy-current');
    const revokeNote = document.getElementById('remote-source-policy-revoke-note');
    const mode = String(data?.effective_source_mode || '');
    const state = String(data?.status || '');
    if (!current) return;
    current.className = 'alert small mb-3';
    if (state === 'NO_EFFECTIVE_POLICY') {
      current.classList.add('alert-warning', 'text-body');
      current.textContent = 'Sin modalidad configurada para la fecha consultada. El estado de las fuentes permanece pendiente de definición.';
      revokeNote?.classList.add('d-none');
      return;
    }
    if (state === 'ACTIVE' && sourcePolicyModeLabel(mode)) {
      current.classList.add('alert-success', 'text-body');
      current.textContent = `Modalidad vigente para la fecha consultada: ${sourcePolicyModeLabel(mode)}.`;
      revokeNote?.classList.remove('d-none');
      return;
    }
    if (state === 'REVOKED') {
      current.classList.add('alert-secondary', 'text-body');
      current.textContent = 'La modalidad está revocada para la fecha consultada.';
      revokeNote?.classList.add('d-none');
      return;
    }
    current.classList.add('alert-warning', 'text-body');
    current.textContent = 'No se pudo interpretar la modalidad recibida. No se habilitó ningún cambio.';
    revokeNote?.classList.add('d-none');
  };
  const loadSourcePolicy = async () => {
    if (!sourcePolicyTarget) return;
    const requestSequence = ++sourcePolicyRequestSequence;
    const requestTarget = sourcePolicyTarget;
    const current = document.getElementById('remote-source-policy-current');
    const mode = document.getElementById('remote-source-policy-mode');
    const effectiveDate = document.getElementById('remote-source-policy-validity');
    const approvalRef = document.getElementById('remote-source-policy-approval');
    const reason = document.getElementById('remote-source-policy-reason');
    const save = document.getElementById('remote-source-policy-save');
    const today = String(sourcePolicyTarget.location.today_local || '');
    if (!today) {
      if (current) current.textContent = 'No se pudo confirmar la fecha local de esta localidad. No se consultó ni habilitó la modalidad.';
      return;
    }
    const nextDate = plusOneLocalDate(today);
    if (effectiveDate) {
      effectiveDate.min = nextDate;
      effectiveDate.value = nextDate;
    }
    if (current) current.textContent = 'Consultando modalidad y vigencia…';
    if (save) save.disabled = true;
    [mode, effectiveDate, approvalRef, reason].forEach((field) => { if (field) field.disabled = true; });
    try {
      const response = await post('modalidad', {
        worker_id: Number(requestTarget.row.worker_id),
        workplace_id: Number(requestTarget.location.id),
        effective_date: today
      });
      if (requestSequence !== sourcePolicyRequestSequence || sourcePolicyTarget !== requestTarget) return;
      const data = response.data || {};
      sourcePolicyTarget.todayLocal = today;
      sourcePolicyTarget.currentPolicy = data;
      renderSourcePolicyState(data);
      renderSourcePolicyHistory(data);
      const supported = ['NO_EFFECTIVE_POLICY', 'ACTIVE', 'REVOKED'].includes(String(data.status || ''))
        && (data.status !== 'ACTIVE' || Boolean(sourcePolicyModeLabel(data.effective_source_mode)));
      if (supported) {
        [mode, effectiveDate, approvalRef, reason].forEach((field) => { if (field) field.disabled = false; });
        if (mode && data.status === 'ACTIVE') mode.value = String(data.effective_source_mode || '');
        syncSourcePolicySave();
      } else if (save) {
        save.disabled = true;
      }
    } catch (error) {
      if (requestSequence !== sourcePolicyRequestSequence || sourcePolicyTarget !== requestTarget) return;
      if (current) {
        current.className = 'alert alert-warning text-body small mb-3';
        current.textContent = error.message || 'No fue posible consultar la modalidad.';
      }
      const history = document.getElementById('remote-source-policy-history');
      if (history) history.textContent = 'No se pudo consultar el historial.';
    }
  };
  const openSourcePolicy = (row, location) => {
    if (!row || !location || Number(row.worker_id || 0) < 1 || Number(location.id || 0) < 1) return;
    initSelect2Fields();
    resetAddFlow();
    sourcePolicyTarget = { row, location };
    document.getElementById('remote-identity-section')?.classList.add('d-none');
    document.getElementById('remote-identity-management-panel')?.classList.add('d-none');
    document.getElementById('remote-schedule-section')?.classList.add('d-none');
    document.getElementById('remote-authorization-section')?.classList.add('d-none');
    document.getElementById('remote-source-policy-section')?.classList.remove('d-none');
    const title = document.getElementById('remote-add-title');
    if (title) title.innerHTML = '<i class="ti ti-adjustments me-1" aria-hidden="true"></i>Modalidad de asistencia';
    const account = Number(row.account_id || 0) > 0
      ? `Usuario Portal3: ${Number(row.account_id)} — ${row.account_name || 'Cuenta disponible'}`
      : 'Sin cuenta Portal3 vinculada';
    const context = document.getElementById('remote-source-policy-context');
    if (context) context.innerHTML = `<strong>Personal RH:</strong> ${Number(row.worker_id)} — ${escapeHtml(row.employee_name || row.name || 'Nombre no disponible')}<br><strong>Localidad:</strong> ${escapeHtml(location.name || 'Localidad no disponible')}<br><strong>${escapeHtml(account)}</strong>`;
    const current = document.getElementById('remote-source-policy-current');
    if (current) {
      current.className = 'alert alert-secondary text-body small mb-3';
      current.textContent = 'Consultando modalidad y vigencia…';
    }
    const mode = document.getElementById('remote-source-policy-mode');
    if (mode) mode.value = '';
    const approvalRef = document.getElementById('remote-source-policy-approval');
    const reason = document.getElementById('remote-source-policy-reason');
    if (approvalRef) approvalRef.value = '';
    if (reason) reason.value = '';
    const status = document.getElementById('remote-source-policy-status');
    if (status) status.textContent = '';
    const history = document.getElementById('remote-source-policy-history');
    if (history) history.textContent = 'Consultando historial…';
    skipNextAddReset = true;
    addModal?.show();
    loadSourcePolicy();
  };
  ['remote-source-policy-mode', 'remote-source-policy-validity', 'remote-source-policy-approval', 'remote-source-policy-reason']
    .forEach((id) => document.getElementById(id)?.addEventListener('input', syncSourcePolicySave));
  document.getElementById('remote-source-policy-mode')?.addEventListener('change', syncSourcePolicySave);

  const identityAccountLabel = (id, name, username, position) =>
    `${Number(id) > 0 ? `ID #${Number(id)} — ` : ''}${String(name || 'Cuenta no disponible')}${username ? ` (@${username})` : ''}${position ? ` — ${position}` : ''}`;

  const resetIdentityReview = () => {
    document.getElementById('remote-identity-review')?.classList.add('d-none');
    document.getElementById('remote-identity-confirm-link')?.classList.add('d-none');
    document.getElementById('remote-identity-confirm-unlink')?.classList.add('d-none');
    hideMessage(document.getElementById('remote-identity-message'));
  };

  const openIdentityManagement = (row, intent = 'manage') => {
    if (!row || Number(row.worker_id || 0) < 1) return;
    sourcePolicyRequestSequence++;
    sourcePolicyTarget = null;
    initSelect2Fields();
    identityTargetRow = row;
    identitySelectedAccount = null;
    const active = row.identity_state === 'ACTIVE' && Number(row.identity_id || 0) > 0;
    const unlinkIntent = active && intent === 'unlink';
    identityMode = active ? 'view' : 'link';
    const location = String(row.rh_workplace?.name || rowWorkplaces(row)[0]?.name || 'Localidad no verificable');
    const personalLabel = `${Number(row.worker_id)} — ${row.employee_name || row.name || 'Nombre no disponible'} — ${location}`;
    document.getElementById('remote-identity-person').textContent = `Personal RH: ${personalLabel}`;
    const current = document.getElementById('remote-identity-current');
    if (active) {
      current.innerHTML = `<div><strong>Vínculo ID:</strong> ${Number(row.identity_id)}</div><div><strong>Personal RH ID:</strong> ${Number(row.worker_id)}</div><div><strong>Usuario Portal3:</strong> ${escapeHtml(identityAccountLabel(row.account_id, row.account_name, row.account_username, row.account_position))}</div><div><strong>Estado:</strong> Vigente</div>`;
    } else if (Number(row.identity_id || 0) > 0) {
      current.innerHTML = `<div><strong>Vínculo histórico ID:</strong> ${Number(row.identity_id)} · Revocado</div><div><strong>Personal RH ID:</strong> ${Number(row.worker_id)}</div><div>Selecciona una cuenta existente para crear un nuevo vínculo.</div>`;
    } else {
      current.innerHTML = `<div><strong>Personal RH ID:</strong> ${Number(row.worker_id)}</div><div>Sin cuenta Portal3 vinculada.</div>`;
    }
    if (!row.rh_workplace && rowWorkplaces(row).length === 0) {
      current.innerHTML += '<div class="mt-2 text-warning-emphasis">Localidad no verificada. El vínculo puede guardarse; el horario y la asistencia remota quedarán pendientes hasta corregirla.</div>';
    }
    document.getElementById('remote-identity-self-note')?.classList.toggle('d-none', systemsDepartmentPolicy);
    document.getElementById('remote-identity-reason').value = '';
    document.getElementById('remote-identity-management-panel')?.classList.remove('d-none');
    document.getElementById('remote-identity-section')?.classList.add('d-none');
    document.getElementById('remote-schedule-section')?.classList.add('d-none');
    document.getElementById('remote-schedule-fields')?.classList.add('d-none');
    document.getElementById('remote-authorization-section')?.classList.add('d-none');
    document.getElementById('remote-source-policy-section')?.classList.add('d-none');
    const title = document.getElementById('remote-add-title');
    if (title) title.innerHTML = unlinkIntent
      ? '<i class="ti ti-link-off me-1" aria-hidden="true"></i>Desvincular cuenta Portal3'
      : '<i class="ti ti-link me-1" aria-hidden="true"></i>Vínculo de cuenta Portal3';
    document.getElementById('remote-identity-picker-wrap')?.classList.toggle('d-none', active);
    document.getElementById('remote-identity-change-mode')?.classList.toggle('d-none', !active || unlinkIntent);
    document.getElementById('remote-identity-unlink-mode')?.classList.toggle('d-none', !active);
    document.getElementById('remote-identity-prepare-link')?.classList.toggle('d-none', active);
    if ($ && identityAccountSelectElement) {
      $(identityAccountSelectElement).val(null).empty().trigger('change.select2');
    }
    resetIdentityReview();
    skipNextAddReset = true;
    identityModal?.show();
  };

  const destroyScheduleSelect2 = () => {
    if (!$ || !$.fn?.select2) return;
    $('#remote-schedule-custom-content select[data-custom-day]').each(function () {
      if ($(this).hasClass('select2-hidden-accessible')) {
        $(this).select2('destroy');
      }
    });
  };

  const scheduleWeekdays = ['LUNES', 'MARTES', 'MIERCOLES', 'JUEVES', 'VIERNES', 'SABADO', 'DOMINGO'];
  const timeMinute = (value) => /^([01]\d|2[0-3]):[0-5]\d$/.test(String(value || ''))
    ? Number(String(value).slice(0, 2)) * 60 + Number(String(value).slice(3, 5)) : null;
  const formatScheduleDate = (iso) => {
    const match = String(iso || '').match(/^(\d{4})-(\d{2})-(\d{2})$/);
    return match ? `${match[3]}/${match[2]}/${match[1]}` : 'fecha no disponible';
  };
  const readProfileControls = (prefix) => ({
    start_time: String(document.getElementById(`${prefix}-entry`)?.value || ''),
    end_time: String(document.getElementById(`${prefix}-exit`)?.value || ''),
    meal_enabled: document.getElementById(`${prefix}-meal-enabled`)?.checked === true,
    meal_start: String(document.getElementById(`${prefix}-meal-start`)?.value || ''),
    meal_end: String(document.getElementById(`${prefix}-meal-end`)?.value || '')
  });
  const validateScheduleProfile = (profile) => {
    const start = timeMinute(profile.start_time);
    const end = timeMinute(profile.end_time);
    if (start === null || end === null) return null;
    const shiftMinutes = (end - start + 1440) % 1440;
    if (shiftMinutes < 1) return null;
    let mealMinutes = 0;
    if (profile.meal_enabled) {
      const mealStart = timeMinute(profile.meal_start);
      const mealEnd = timeMinute(profile.meal_end);
      if (mealStart === null || mealEnd === null || profile.meal_start === profile.meal_end) return null;
      const mealStartOffset = (mealStart - start + 1440) % 1440;
      const mealEndOffset = (mealEnd - start + 1440) % 1440;
      if (mealStartOffset < 1 || mealEndOffset <= mealStartOffset || mealEndOffset >= shiftMinutes) return null;
      mealMinutes = mealEndOffset - mealStartOffset;
    }
    return { shiftMinutes, mealMinutes };
  };
  const updateScheduleSummary = () => {
    const summary = document.getElementById('remote-schedule-summary');
    if (!summary) return;
    const profile = readProfileControls('remote-schedule');
    const durations = validateScheduleProfile(profile);
    const selectedDays = customScheduleMode ? 0 : document.querySelectorAll('[data-main-weekday]:checked').length;
    const hours = (minutes) => `${Math.floor(minutes / 60)} h${minutes % 60 ? ` ${minutes % 60} min` : ''}`;
    document.getElementById('remote-schedule-meal-fields')?.classList.toggle('d-none', !profile.meal_enabled);
    if (!durations) {
      summary.textContent = 'Completa una entrada y una salida válidas. Si el turno cruza medianoche, indica una salida anterior a la entrada.';
    } else {
      const startMinute = timeMinute(profile.start_time);
      const endMinute = timeMinute(profile.end_time);
      const overnight = endMinute <= startMinute;
      const range = `${time12.format24(profile.start_time)} a ${time12.format24(profile.end_time)}${overnight ? ' · Salida al día siguiente' : ''}`;
      const workMinutes = durations.shiftMinutes - durations.mealMinutes;
      const mealLabel = profile.meal_enabled
        ? ` · Comida: ${time12.format24(profile.meal_start)} a ${time12.format24(profile.meal_end)} (${hours(durations.mealMinutes)})`
        : '';
      const dailyLabel = `Duración diaria: ${hours(durations.shiftMinutes)}${mealLabel} · Trabajo diario programado: ${hours(workMinutes)}`;
      const weeklyLabel = selectedDays
        ? ` · Duración semanal incluyendo comida: ${hours(durations.shiftMinutes * selectedDays)} · Comida semanal: ${hours(durations.mealMinutes * selectedDays)} · Trabajo semanal programado: ${hours(workMinutes * selectedDays)} (${selectedDays} días)`
        : '';
      summary.textContent = `${range}. ${dailyLabel}${weeklyLabel}. El tiempo efectivo o remunerado no se calcula.`;
    }
    document.querySelectorAll('[data-custom-day]').forEach((select) => {
      const weekday = select.dataset.customDay || '';
      const customSummary = document.querySelector(`[data-custom-summary="${CSS.escape(weekday)}"]`);
      if (!customSummary || select.value !== 'CUSTOM') {
        if (customSummary) customSummary.textContent = '';
        return;
      }
      const customProfile = readProfileControls(`remote-custom-${weekday}`);
      const customDurations = validateScheduleProfile(customProfile);
      if (!customDurations) {
        customSummary.textContent = 'Completa entrada y salida válidas para este día.';
        return;
      }
      const customStart = timeMinute(customProfile.start_time);
      const customEnd = timeMinute(customProfile.end_time);
      const customRange = `${time12.format24(customProfile.start_time)} a ${time12.format24(customProfile.end_time)}${customEnd <= customStart ? ' · Salida al día siguiente' : ''}`;
      customSummary.textContent = `${customRange} · Duración del turno: ${hours(customDurations.shiftMinutes)}${customProfile.meal_enabled ? ` · Comida: ${time12.format24(customProfile.meal_start)} a ${time12.format24(customProfile.meal_end)}` : ''}.`;
    });
  };
  const updateScheduleModeHint = () => {
    const hint = document.getElementById('remote-schedule-mode-hint');
    document.querySelectorAll('[data-main-weekday]').forEach((input) => {
      input.disabled = customScheduleMode || !scheduleWriteAllowed;
    });
    if (!hint) return;
    if (customScheduleMode && scheduleBaselineComplex) {
      hint.className = 'alert alert-warning text-dark py-2 px-3 mb-3 small';
      hint.textContent = 'El horario actual tiene variaciones. Mantén abierta la personalización para conservarlas; cierra el panel solo si quieres reemplazar la semana completa con un turno sencillo.';
    } else if (customScheduleMode) {
      hint.className = 'small text-muted mb-3';
      hint.textContent = 'El guardado respetará la elección de cada día. Para aplicar el horario principal, selecciona “Aplicar horario principal” en los días correspondientes.';
    } else if (scheduleBaselineComplex) {
      hint.className = 'alert alert-warning text-dark py-2 px-3 mb-3 small';
      hint.textContent = 'El horario anterior tiene variaciones. En el modo sencillo, los siete días se reemplazarán por el turno principal o descanso según la selección.';
    } else {
      hint.className = 'small text-muted mb-3';
      hint.textContent = 'Los días no seleccionados se guardarán como descansos explícitos.';
    }
    updateScheduleSummary();
  };
  const updateScheduleControlPermissions = () => {
    document.querySelectorAll('#remote-schedule-fields .time12-control select, #remote-schedule-fields #remote-schedule-meal-enabled, #remote-schedule-fields [data-weekday-preset], #remote-schedule-fields #remote-schedule-apply-main, #remote-schedule-fields #remote-schedule-custom-content select')
      .forEach((control) => { control.disabled = busy || !scheduleWriteAllowed; });
    const saveButton = document.getElementById('remote-schedule-save');
    if (saveButton) saveButton.disabled = busy || !scheduleWriteAllowed;
    updateScheduleModeHint();
  };
  const profileFromTemplate = (template) => {
    const segments = Array.isArray(template?.segmentos) ? template.segmentos : [];
    if (segments.length !== 1 && segments.length !== 3) return null;
    const metadata = template?.remote_schedule_metadata || {};
    const mealEnabled = segments.length === 3 && metadata.purpose === 'REMOTE_ATTENDANCE_SCHEDULE'
      && Number(metadata.meal_segment_ordinal) === 2 && String(segments[1]?.tipo_segmento || '').toUpperCase() === 'BREAK';
    if (segments.length === 3 && !mealEnabled) return null;
    const profile = {
      start_time: String(segments[0]?.hora_inicio_local || '').slice(0, 5),
      end_time: String(segments[segments.length - 1]?.hora_fin_local || '').slice(0, 5),
      meal_enabled: mealEnabled,
      meal_start: mealEnabled ? String(segments[1]?.hora_inicio_local || '').slice(0, 5) : '',
      meal_end: mealEnabled ? String(segments[1]?.hora_fin_local || '').slice(0, 5) : ''
    };
    return validateScheduleProfile(profile) ? profile : null;
  };
  const sameScheduleProfile = (left, right) => {
    if (!left || !right) return false;
    const normalize = (profile) => ({
      start_time: String(profile.start_time || ''),
      end_time: String(profile.end_time || ''),
      meal_enabled: profile.meal_enabled === true,
      meal_start: profile.meal_enabled === true ? String(profile.meal_start || '') : '',
      meal_end: profile.meal_enabled === true ? String(profile.meal_end || '') : ''
    });
    return JSON.stringify(normalize(left)) === JSON.stringify(normalize(right));
  };
  const setMainProfile = (profile) => {
    if (!profile) return false;
    setTime12Value('remote-schedule-entry', profile.start_time);
    setTime12Value('remote-schedule-exit', profile.end_time);
    setTime12Value('remote-schedule-meal-start', profile.meal_start);
    setTime12Value('remote-schedule-meal-end', profile.meal_end);
    const meal = document.getElementById('remote-schedule-meal-enabled');
    if (meal) meal.checked = profile.meal_enabled;
    updateScheduleSummary();
    return true;
  };
  const customProfileRow = (weekday) => `<div class="row g-2 align-items-end py-2 border-top d-none" data-custom-profile-row="${escapeHtml(weekday)}">
    <div class="col-12 col-lg-3"><label class="form-label small mb-1" for="remote-custom-${escapeHtml(weekday)}-entry-hour">Entrada</label>${time12ControlMarkup(`remote-custom-${weekday}-entry`, 'data-custom-entry', weekday)}</div>
    <div class="col-12 col-lg-3"><label class="form-label small mb-1" for="remote-custom-${escapeHtml(weekday)}-exit-hour">Salida</label>${time12ControlMarkup(`remote-custom-${weekday}-exit`, 'data-custom-exit', weekday)}</div>
    <div class="col-6 col-lg-2"><div class="form-check"><input id="remote-custom-${escapeHtml(weekday)}-meal-enabled" data-custom-meal-enabled="${escapeHtml(weekday)}" class="form-check-input" type="checkbox"><label class="form-check-label small" for="remote-custom-${escapeHtml(weekday)}-meal-enabled">Comida</label></div></div>
    <div class="col-6 col-lg-2" data-custom-meal-fields="${escapeHtml(weekday)}"><label class="form-label small mb-1" for="remote-custom-${escapeHtml(weekday)}-meal-start-hour">Sale</label>${time12ControlMarkup(`remote-custom-${weekday}-meal-start`, 'data-custom-meal-start', weekday)}</div>
    <div class="col-6 col-lg-2" data-custom-meal-fields="${escapeHtml(weekday)}"><label class="form-label small mb-1" for="remote-custom-${escapeHtml(weekday)}-meal-end-hour">Regresa</label>${time12ControlMarkup(`remote-custom-${weekday}-meal-end`, 'data-custom-meal-end', weekday)}</div>
    <div class="col-12 small text-muted" data-custom-summary="${escapeHtml(weekday)}" aria-live="polite"></div>
  </div>`;

  const renderCustomSchedule = (editor, templates) => {
    const content = document.getElementById('remote-schedule-custom-content');
    if (!content) return;
    const rows = editor.days.map((day) => {
      const weekday = String(day.weekday || '');
      const value = String(editor.schedule?.[weekday] || '');
      const expected = Number(editor.expected_assignment_ids?.[weekday] || 0);
      const safeWeekday = escapeHtml(weekday);
      let existingOption = '';
      if (value && value !== 'REST' && !templates.some((item) => String(item.id) === value)) {
        existingOption = `<option value="${Number(value)}" selected>Asignación actual #${Number(value)} · requiere revisión</option>`;
      }
      const selected = value === 'REST' ? 'REST' : value;
      const templateOptions = templates.map((item) => {
        const scopeLabel = item.scope === 'GLOBAL' ? ' · Compartido' : ' · Esta localidad';
        const profile = profileFromTemplate(item);
        const times = profile
          ? ` (${time12.format24(profile.start_time)}–${time12.format24(profile.end_time)}${timeMinute(profile.end_time) <= timeMinute(profile.start_time) ? ' · salida al día siguiente' : ''}${profile.meal_enabled ? ` · Comida ${time12.format24(profile.meal_start)}–${time12.format24(profile.meal_end)}` : ''})`
          : '';
        const isSelected = String(item.id) === selected ? ' selected' : '';
        return `<option value="${Number(item.id)}"${isSelected}>${escapeHtml(item.nombre || item.clave || `Horario ${Number(item.id)}`)}${escapeHtml(times + scopeLabel)}</option>`;
      }).join('');
      const options = `<option value=""${selected === '' ? ' selected' : ''}>Sin asignación verificada · seleccionar</option><option value="REST"${selected === 'REST' ? ' selected' : ''}>Descanso explícito</option><option value="MAIN">Aplicar horario principal</option><option value="CUSTOM">Capturar horario para este día</option>${existingOption}${templateOptions}`;
      return `<tr><th scope="row" class="fw-medium">${escapeHtml(day.label || weekday)} <span class="text-muted small">· ${escapeHtml(formatScheduleDate(day.date))}</span></th><td><select class="form-select form-select-sm" data-custom-day="${safeWeekday}" data-expected-assignment-id="${expected}" data-initial-value="${escapeHtml(selected)}">${options}</select>${customProfileRow(safeWeekday)}</td></tr>`;
    }).join('');
    content.innerHTML = `<div class="table-responsive"><table class="table table-striped table-bordered table-sm align-middle mb-0" data-portal-table-selection="false"><thead><tr><th style="width:35%">Día y fecha efectiva</th><th>Horario</th></tr></thead><tbody>${rows}</tbody></table></div>`;
    if ($ && $.fn?.select2 && addModalElement) {
      $('#remote-schedule-custom-content select[data-custom-day]').select2({
        dropdownParent: $('#remote-add-modal .modal-content'), width: '100%', language: 'es', minimumResultsForSearch: 6
      });
    }
    content.querySelectorAll('[data-custom-day]').forEach((select) => {
      select.addEventListener('change', () => {
        const row = content.querySelector(`[data-custom-profile-row="${CSS.escape(select.dataset.customDay)}"]`);
        row?.classList.toggle('d-none', select.value !== 'CUSTOM');
        if (select.value === 'CUSTOM') {
          const previousChoice = String(select.dataset.lastValue || select.dataset.initialValue || '');
          const previousTemplate = templates.find((item) => String(item.id) === previousChoice);
          const main = previousTemplate ? profileFromTemplate(previousTemplate) : readProfileControls('remote-schedule');
          const source = main || { start_time: '', end_time: '', meal_enabled: false, meal_start: '', meal_end: '' };
          setTime12Value(content.querySelector(`[data-custom-entry="${CSS.escape(select.dataset.customDay)}"]`), source.start_time);
          setTime12Value(content.querySelector(`[data-custom-exit="${CSS.escape(select.dataset.customDay)}"]`), source.end_time);
          content.querySelector(`[data-custom-meal-enabled="${CSS.escape(select.dataset.customDay)}"]`).checked = source.meal_enabled;
          setTime12Value(content.querySelector(`[data-custom-meal-start="${CSS.escape(select.dataset.customDay)}"]`), source.meal_start);
          setTime12Value(content.querySelector(`[data-custom-meal-end="${CSS.escape(select.dataset.customDay)}"]`), source.meal_end);
          content.querySelectorAll(`[data-custom-meal-fields="${CSS.escape(select.dataset.customDay)}"]`)
            .forEach((field) => field.classList.toggle('d-none', !source.meal_enabled));
          updateScheduleSummary();
        }
        select.dataset.lastValue = select.value;
      });
    });
    content.querySelectorAll('[data-custom-meal-enabled]').forEach((input) => {
      input.addEventListener('change', () => {
        content.querySelectorAll(`[data-custom-meal-fields="${CSS.escape(input.dataset.customMealEnabled)}"]`)
          .forEach((field) => field.classList.toggle('d-none', !input.checked));
        updateScheduleSummary();
      });
    });
  };

  const openScheduleEditor = async (row, location, requestedStart = '') => {
    const requestSequence = ++scheduleRequestSequence;
    currentScheduleTarget = { row, location };
    const content = document.getElementById('remote-schedule-custom-content');
    const status = document.getElementById('remote-schedule-message');
    const effectiveDateInput = document.getElementById('remote-schedule-effective-start');
    if (!content || !status) return;
    destroyScheduleSelect2();
    currentScheduleEditor = null;
    scheduleBaseline = null;
    scheduleTouched = false;
    scheduleWriteAllowed = false;
    scheduleReadError = '';
    updateScheduleControlPermissions();
    document.getElementById('remote-schedule-retry')?.classList.add('d-none');
    content.textContent = 'Consultando el horario vigente…';
    hideMessage(status);
    const todayLocal = String(location.schedule_min_date || row.schedule_min_date || location.today_local || root.dataset.workplaceToday || '');
    if (effectiveDateInput) {
      effectiveDateInput.min = todayLocal;
      effectiveDateInput.value = requestedStart || todayLocal;
    }
    try {
      const effectiveStart = effectiveDateInput?.value || todayLocal;
      const response = await post('horario', {
        workplace_id: Number(location.id), worker_id: Number(row.worker_id), effective_start_date: effectiveStart
      });
      if (requestSequence !== scheduleRequestSequence) return;
      const editor = response.editor;
      if (!editor || !Array.isArray(editor.days) || !Array.isArray(editor.templates)) {
        throw new Error('No fue posible preparar el horario.');
      }
      currentScheduleEditor = editor;
      if (effectiveDateInput && editor.schedule_min_date) {
        effectiveDateInput.min = String(editor.schedule_min_date);
        if (!effectiveDateInput.value || effectiveDateInput.value < effectiveDateInput.min) {
          effectiveDateInput.value = String(editor.effective_start_date || effectiveDateInput.min);
        }
      }
      const dateHint = document.getElementById('remote-schedule-date-hint');
      if (dateHint) dateHint.textContent = editor.schedule_min_date
        ? `El horario puede iniciar a partir del ${formatScheduleDate(editor.schedule_min_date)}.`
        : 'El horario puede iniciar a partir de la fecha indicada.';
      scheduleBaseline = JSON.parse(JSON.stringify(editor.schedule || {}));
      const templates = editor.templates.filter((item) => Number(item.id || 0) > 0);
      renderCustomSchedule(editor, templates);

      const values = scheduleWeekdays.map((weekday) => String(editor.schedule?.[weekday] || ''));
      const assignedValues = values.filter((value) => value && value !== 'REST');
      const distinctAssigned = [...new Set(assignedValues)];
      const hasPartiallyUnassigned = values.some((value) => !value) && values.some((value) => value === 'REST' || value !== '');
      const sameTemplate = distinctAssigned.length <= 1;
      const template = distinctAssigned.length === 1 ? templates.find((item) => String(item.id) === distinctAssigned[0]) : null;
      const mainProfile = template ? profileFromTemplate(template) : null;
      const safeSimple = sameTemplate && !hasPartiallyUnassigned && (distinctAssigned.length === 0 || mainProfile !== null);
      scheduleBaselineComplex = !safeSimple;
      const details = document.getElementById('remote-schedule-custom-details');
      customScheduleMode = !safeSimple;
      if (details) details.open = customScheduleMode;
      updateScheduleModeHint();
      document.querySelectorAll('[data-main-weekday]').forEach((input) => {
        input.checked = values[input.dataset.mainWeekday === 'LUNES' ? 0 : scheduleWeekdays.indexOf(input.dataset.mainWeekday)] !== 'REST'
          && Boolean(values[scheduleWeekdays.indexOf(input.dataset.mainWeekday)]);
      });
      if (mainProfile) setMainProfile(mainProfile);
      else {
        ['remote-schedule-entry', 'remote-schedule-exit', 'remote-schedule-meal-start', 'remote-schedule-meal-end']
          .forEach((id) => setTime12Value(id, ''));
        const meal = document.getElementById('remote-schedule-meal-enabled');
        if (meal) meal.checked = false;
        updateScheduleSummary();
      }

      scheduleWriteAllowed = editor.write_enabled === true && editor.write_allowed === true;
      updateScheduleControlPermissions();
      const hasAssignedSchedule = values.some((value) => value !== '');
      if (!hasAssignedSchedule) {
        showMessage(status, scheduleWriteAllowed
          ? 'No hay un horario laboral registrado para esta fecha. Puedes consultar el resto de la semana o configurar uno.'
          : 'No hay un horario laboral registrado para esta fecha. Tu perfil puede consultar la semana, pero no modificarla.',
        scheduleWriteAllowed ? 'info' : 'warning');
      } else if (!editor.write_enabled) {
        showMessage(status, 'El guardado de horarios no está disponible en este entorno. Puedes consultar el horario vigente.', 'warning');
      } else if (editor.write_allowed !== true) {
        showMessage(status, editor.write_permission_message
          || 'Tu perfil puede consultar el horario, pero no modificarlo.', 'warning');
      }
    } catch (error) {
      if (requestSequence !== scheduleRequestSequence) return;
      scheduleReadError = error.message || 'No se pudo consultar el horario. Actualiza la ventana e inténtalo nuevamente.';
      content.textContent = 'No fue posible consultar el horario autorizado.';
      showMessage(status, scheduleReadError, 'danger');
      const retry = document.getElementById('remote-schedule-retry');
      retry?.classList.toggle('d-none', error.code === 'schedule_read_permission_denied');
    }
  };

  document.getElementById('remote-schedule-retry')?.addEventListener('click', async () => {
    if (!currentScheduleTarget || busy) return;
    await openScheduleEditor(currentScheduleTarget.row, currentScheduleTarget.location,
      document.getElementById('remote-schedule-effective-start')?.value || '');
  });

  if (tableElement && schemaReady && (workplaceId > 0 || globalDirectory) && $?.fn?.DataTable) {
    if ($.fn.DataTable.isDataTable(tableElement)) {
      table = $(tableElement).DataTable();
    } else {
      table = $(tableElement).DataTable({
        processing: true,
        serverSide: true,
        searching: true,
        ordering: true,
        order: [[0, 'asc']],
        lengthChange: true,
        pageLength: 10,
        lengthMenu: [10, 25, 50, 100],
        autoWidth: false,
        language: {
          url: '/assets/libs/datatables.net/js/es-ES.json'
        },
        ajax: async (request, callback) => {
          if (!busy) hideMessage(document.getElementById('remote-directory-message'));
          try {
            const response = await post('datos', {
              workplace_id: globalDirectory ? 0 : workplaceId,
              draw: request.draw,
              start: request.start,
              length: request.length,
              search: { value: request.search?.value || '', regex: request.search?.regex === true },
              order: request.order || [],
              status: directoryStatusFilter?.value || ''
            });
            callback(response);
            const message = response.roster_message || '';
            if (!busy && message) showMessage(document.getElementById('remote-directory-message'), message, 'info');
          } catch (error) {
            callback({ success: false, message: error.message, draw: request.draw, recordsTotal: 0, recordsFiltered: 0, data: [] });
            if (!busy) showMessage(document.getElementById('remote-directory-message'), error.message || 'No fue posible cargar el padrón. Actualiza la búsqueda e inténtalo nuevamente.', 'danger');
          }
        },
        columns: [
          {
            data: 'employee_name',
            className: 'align-middle',
            orderable: true,
            render: (value, type, row) => {
              if (type !== 'display') return value;
              const numLabel = formatEmployeeNumber(row.employee_number);
              const issue = row.configuration_state === 'REVIEW'
                ? '<div class="small text-danger fw-medium">Adscripción por revisar</div>' : '';
              return `<div class="fw-semibold">${escapeHtml(value)}</div><div class="small text-muted">Personal RH ID #${Number(row.worker_id)}</div>${numLabel ? `<div class="small text-muted">${escapeHtml(numLabel)}</div>` : ''}${issue}`;
            }
          },
          {
            data: 'rh_workplace.name',
            className: 'align-middle',
            orderable: false,
            render: (value, type, row) => {
              if (type !== 'display') return value || '';
              const locations = rowWorkplaces(row);
              if (locations.length) return locations.map((item) => `<div class="small">${escapeHtml(item.name || 'Localidad')}</div>`).join('');
              if (row.rh_workplace?.name) return `<div class="small">${escapeHtml(row.rh_workplace.name)}</div>${row.configuration_state === 'REVIEW' ? '<div class="small text-danger">Revisar expediente</div>' : ''}`;
              return `<span class="small text-danger">${escapeHtml(row.configuration_message || 'Localidad no verificable')}</span>`;
            }
          },
          {
            data: 'account_name',
            className: 'align-middle',
            orderable: false,
            render: (value, type, row) => type !== 'display' ? value : row.identity_id
              ? `<div class="fw-semibold">${escapeHtml(value)}</div><div class="small text-muted">Usuario Portal3 ID #${Number(row.account_id || 0)} · @${escapeHtml(row.account_username || 'usuario no disponible')} · ${escapeHtml(row.account_position || 'Puesto no disponible')}</div><div class="small text-muted">Personal RH ID #${Number(row.worker_id)} · Vínculo ID #${Number(row.identity_id)}</div>${row.identity_state === 'REVOKED' ? '<div class="small text-muted">Vínculo revocado</div>' : ''}${row.account_active ? '' : '<div class="small text-danger">Cuenta inactiva</div>'}`
              : '<span class="text-muted">Sin vínculo</span>'
          },
          {
            data: 'telegram_state',
            className: 'text-center align-middle',
            orderable: false,
            render: (value, type, row) => type !== 'display' ? value : telegramBadge(value, row.identity_state)
          },
          {
            data: 'current_schedule',
            className: 'align-middle',
            orderable: false,
            render: (value, type, row) => {
              if (type !== 'display') return `${value?.status || ''} ${row.future_schedule?.status || ''}`;
              const locations = globalDirectory ? rowWorkplaces(row) : [{
                name: root.dataset.workplaceName || 'Localidad',
                timezone,
                today_local: row.workplace_today || root.dataset.workplaceToday || '',
                current_schedule: row.current_schedule || value,
                future_schedule: row.future_schedule || null
              }];
              if (!locations.length) return '<span class="text-muted small">Sin horario</span>';
              return locations.map((item) => {
                const schedule = item.current_schedule || {};
                const status = schedule.status || '';
                const label = status === 'unassigned' ? 'Sin horario' : (schedule.label || 'Horario no disponible');
                const description = schedule.description ? `<div class="small text-muted">${escapeHtml(schedule.description)}</div>` : '';
                const future = item.future_schedule;
                const futureHtml = future && ['future_assigned', 'future_rest'].includes(String(future.status || ''))
                  ? `<div class="small fw-semibold text-primary mt-1">${escapeHtml(future.label || '')}</div>${future.description ? `<div class="small text-muted">${escapeHtml(future.description)}</div>` : ''}`
                  : '';
                const locPrefix = globalDirectory && locations.length > 1 ? `<div class="small fw-semibold">${escapeHtml(item.name)}</div>` : '';
                const labelClass = status === 'assigned' || status === 'future_assigned' ? 'fw-semibold text-body'
                  : status === 'rest' ? 'text-muted'
                    : status === 'future_rest' ? 'text-info-emphasis'
                      : status === 'unassigned' ? 'text-muted'
                      : status === 'unverified' || status === 'ambiguous' ? 'text-danger' : 'text-muted';
                return `<div>${locPrefix}<span class="small ${labelClass}">${escapeHtml(label)}</span>${description}${futureHtml}</div>`;
              }).join('');
            }
          },
          {
            data: 'remote_authorization_state',
            className: 'text-center align-middle',
            orderable: false,
            render: (value, type, row) => {
              if (type !== 'display') return value;
              if (globalDirectory) {
                const locations = rowWorkplaces(row);
                if (!locations.length) return authorizationBadge(value);
                return locations.map((item) => {
                  const locPrefix = locations.length > 1 ? `<div class="small fw-semibold">${escapeHtml(item.name)}</div>` : '';
                  const timing = item.valid_from_utc
                    ? `<div class="small text-muted">${item.valid_until_utc ? `Hasta ${escapeHtml(localDisplay(item.valid_until_utc, item.timezone || timezone))}` : 'Permanente'}</div>`
                    : '';
                  const status = item.assignment_pre_bridge === true ? 'UNCONFIGURED' : item.authorization_state;
                  return `<div>${locPrefix}${authorizationBadge(status)}${timing}</div>`;
                }).join('');
              }
              const timing = row.remote_valid_from_utc
                ? `<div class="small text-muted mt-1">${row.remote_valid_until_utc ? `Hasta ${escapeHtml(localDisplay(row.remote_valid_until_utc))}` : 'Permanente'}</div>`
                : '';
              return `${authorizationBadge(value)}${timing}`;
            }
          },
          {
            data: null,
            searchable: false,
            orderable: false,
            width: '1%',
            className: 'text-center align-middle td-small',
            render: (value, type, row) => {
              if (type !== 'display') return '';
              const items = [
                '<li><a class="dropdown-item pointer d-flex align-items-center gap-2" data-action="configure"><i class="fs-4 ti ti-settings" aria-hidden="true"></i> Configurar empleado</a></li>'
              ];
              if (row.identity_state === 'ACTIVE' && row.can_manage_identity === true) {
                items.push('<li><a class="dropdown-item pointer d-flex align-items-center gap-2" data-action="identity"><i class="fs-4 ti ti-link" aria-hidden="true"></i> Cambiar cuenta vinculada</a></li>');
                items.push('<li><a class="dropdown-item pointer d-flex align-items-center gap-2 text-danger" data-action="identity-unlink"><i class="fs-4 ti ti-link-off" aria-hidden="true"></i> Desvincular cuenta</a></li>');
              } else if (row.identity_state !== 'ACTIVE' && row.can_link === true) {
                items.push('<li><a class="dropdown-item pointer d-flex align-items-center gap-2" data-action="identity"><i class="fs-4 ti ti-link" aria-hidden="true"></i> Vincular cuenta existente</a></li>');
              }
              const locations = rowWorkplaces(row);
              if (row.can_manage_schedule === true || locations.some((item) => item.can_manage_schedule === true)) {
                const hasSchedule = locations.some((item) => item.current_schedule?.status === 'assigned'
                  || item.future_schedule !== null && item.future_schedule !== undefined);
                items.push(`<li><a class="dropdown-item pointer d-flex align-items-center gap-2" data-action="schedule"><i class="fs-4 ti ti-clock-edit" aria-hidden="true"></i> ${hasSchedule ? 'Modificar horario' : 'Configurar horario'}</a></li>`);
              }
              const sourcePolicyLocations = locations.filter((item) => item.can_manage_source_policy === true);
              sourcePolicyLocations.forEach((item) => {
                const suffix = sourcePolicyLocations.length > 1 ? ` · ${escapeHtml(item.name)}` : '';
                items.push(`<li><a class="dropdown-item pointer d-flex align-items-center gap-2" data-action="source-policy" data-workplace-id="${Number(item.id)}"><i class="fs-4 ti ti-adjustments" aria-hidden="true"></i> Modalidad de asistencia${suffix}</a></li>`);
              });
              const canRevokeAuthorization = locations.some((item) => item.can_revoke === true);
              if (!canRevokeAuthorization && (row.can_authorize === true || locations.some((item) => item.can_authorize === true))) {
                items.push('<li><a class="dropdown-item pointer d-flex align-items-center gap-2" data-action="authorize"><i class="fs-4 ti ti-check" aria-hidden="true"></i> Autorizar asistencia remota</a></li>');
              }
              if (locations.length === 1) {
                items.push(`<li><a class="dropdown-item pointer d-flex align-items-center gap-2" data-action="history" data-workplace-id="${Number(locations[0].id)}"><i class="fs-4 ti ti-history" aria-hidden="true"></i> Ver historial</a></li>`);
              } else if (locations.length > 1) {
                locations.forEach((item) => items.push(`<li><a class="dropdown-item pointer d-flex align-items-center gap-2" data-action="history" data-workplace-id="${Number(item.id)}"><i class="fs-4 ti ti-history" aria-hidden="true"></i> Ver historial · ${escapeHtml(item.name)}</a></li>`));
              }
              locations.filter((item) => item.can_revoke).forEach((item) => {
                const suffix = globalDirectory && locations.length > 1 ? ` · ${escapeHtml(item.name)}` : '';
                items.push(`<li><a class="dropdown-item pointer d-flex align-items-center gap-2 text-danger" data-action="revoke" data-workplace-id="${Number(item.id)}" data-authorization-id="${Number(item.authorization_id)}"><i class="fs-4 ti ti-ban" aria-hidden="true"></i> Revocar asistencia remota${suffix}</a></li>`);
              });
              return `<div class="d-flex gap-1 justify-content-center"><div class="dropdown dropstart"><a class="pointer" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Acciones"><i class="ti ti-dots-vertical fs-6" aria-hidden="true"></i></a><ul class="dropdown-menu">${items.join('')}</ul></div></div>`;
            }
          }
        ]
      });
    }

    tableElement.addEventListener('click', async (event) => {
      const actionButton = event.target.closest('[data-action]');
      if (!actionButton) return;
      event.preventDefault();
      const row = table.row(actionButton.closest('tr')).data();
      if (!row) return;
      const action = actionButton.dataset.action;
      if (action === 'configure') {
        openConfiguration(row);
        return;
      }
      if (action === 'identity') {
        openIdentityManagement(row);
        return;
      }
      if (action === 'identity-unlink') {
        openIdentityManagement(row, 'unlink');
        return;
      }
      if (action === 'schedule' || action === 'authorize') {
        openConfiguration(row);
        return;
      }
      if (action === 'source-policy') {
        const location = rowWorkplaces(row).find((item) => Number(item.id) === Number(actionButton.dataset.workplaceId || 0));
        if (location?.can_manage_source_policy === true) openSourcePolicy(row, location);
        return;
      }
      if (action === 'history') {
        const historyWorkplace = rowWorkplaces(row).find((item) => Number(item.id) === Number(actionButton.dataset.workplaceId || 0));
        currentOperationTimezone = historyWorkplace?.timezone || timezone;
        const content = document.getElementById('remote-history-content');
        content.textContent = 'Consultando el historial…';
        historyModal?.show();
        try {
          const response = await post('historial', {
            workplace_id: Number(actionButton.dataset.workplaceId || workplaceId), worker_id: row.worker_id
          });
          const items = response.items || [];
          if (!items.length) {
            content.textContent = 'No hay movimientos de autorización remota en el historial.';
            return;
          }
          content.innerHTML = `<div class="small text-body mb-3"><strong>Personal RH:</strong> ${Number(row.worker_id)} — ${escapeHtml(row.employee_name || 'Nombre no disponible')}</div><div class="table-responsive"><table class="table table-striped table-bordered table-sm align-middle mb-0" data-portal-table-selection="false"><thead><tr><th>Movimiento</th><th>Fecha y hora</th><th>Cuenta Portal3</th><th>Vigencia</th><th>Responsable</th><th>Motivo</th><th class="text-center">Cambios</th></tr></thead><tbody>${items.map((item) => `<tr><td>${escapeHtml(historyEventLabel(item.event))}</td><td>${escapeHtml(localDisplay(item.created_at_utc))}</td><td>${Number(item.account_id || 0) > 0 ? `ID #${Number(item.account_id)}` : '—'}</td><td>${item.valid_from_utc ? `${escapeHtml(localDisplay(item.valid_from_utc))}<div class="small text-muted">${item.valid_until_utc ? `Hasta ${escapeHtml(localDisplay(item.valid_until_utc))}` : 'Permanente'}</div>` : '—'}</td><td>${escapeHtml(item.actor_name)}</td><td>${escapeHtml(item.reason)}</td><td class="text-center"><button type="button" class="btn btn-sm btn-outline-primary" data-history-detail="${escapeHtml(JSON.stringify({ before: item.before, after: item.after }))}">Ver cambios</button></td></tr>`).join('')}</tbody></table></div>`;
        } catch (error) {
          content.textContent = error.message;
        }
        return;
      }
      if (action === 'revoke') {
        currentAuthorizationId = Number(actionButton.dataset.authorizationId || row.remote_authorization_id || 0);
        currentOperationWorkplaceId = Number(actionButton.dataset.workplaceId || workplaceId);
        currentOperationTimezone = rowWorkplaces(row).find((item) => Number(item.id) === currentOperationWorkplaceId)?.timezone || timezone;
        document.getElementById('remote-revoke-person').textContent = `${row.employee_name} · Cuenta: ${row.account_name || 'No disponible'}`;
        document.getElementById('remote-revoke-reason').value = '';
        document.getElementById('remote-revoke-message').textContent = '';
        revokeModal?.show();
      }
    });
  }

  document.getElementById('remote-identity-change-mode')?.addEventListener('click', () => {
    identityMode = 'change';
    identitySelectedAccount = null;
    document.getElementById('remote-identity-picker-wrap')?.classList.remove('d-none');
    document.getElementById('remote-identity-change-mode')?.classList.add('d-none');
    document.getElementById('remote-identity-unlink-mode')?.classList.add('d-none');
    document.getElementById('remote-identity-prepare-link')?.classList.remove('d-none');
    if ($ && identityAccountSelectElement) $(identityAccountSelectElement).val(null).empty().trigger('change.select2');
    resetIdentityReview();
  });

  document.getElementById('remote-identity-unlink-mode')?.addEventListener('click', () => {
    if (!identityTargetRow || identityTargetRow.identity_state !== 'ACTIVE') return;
    const reason = String(document.getElementById('remote-identity-reason')?.value || '').trim();
    if (reason.length < 5 || reason.length > 500) {
      showMessage(document.getElementById('remote-identity-message'), 'Escribe un motivo de 5 a 500 caracteres.', 'warning');
      return;
    }
    identityMode = 'unlink';
    const review = document.getElementById('remote-identity-review');
    review.innerHTML = `Personal RH: <strong>${Number(identityTargetRow.worker_id)} — ${escapeHtml(identityTargetRow.employee_name || identityTargetRow.name || '')}</strong><br>Usuario Portal3 que se desvinculará: <strong>${escapeHtml(identityAccountLabel(identityTargetRow.account_id, identityTargetRow.account_name, identityTargetRow.account_username, identityTargetRow.account_position))}</strong><br>Vínculo ID: <strong>${Number(identityTargetRow.identity_id)}</strong><br>Motivo: ${escapeHtml(reason)}<br>El historial se conservará y el acceso de asistencia dejará de reconocer esta asociación.`;
    review.classList.remove('d-none');
    document.getElementById('remote-identity-change-mode')?.classList.add('d-none');
    document.getElementById('remote-identity-unlink-mode')?.classList.add('d-none');
    document.getElementById('remote-identity-confirm-unlink')?.classList.remove('d-none');
    document.getElementById('remote-identity-prepare-link')?.classList.add('d-none');
  });

  document.getElementById('remote-identity-prepare-link')?.addEventListener('click', () => {
    if (!identityTargetRow || !identitySelectedAccount || Number(identitySelectedAccount.id || 0) < 1) {
      showMessage(document.getElementById('remote-identity-message'), 'Selecciona expresamente una cuenta activa de Portal3.', 'warning');
      return;
    }
    if (identitySelectedAccount.is_self === true && identitySelectedAccount.self_operation_allowed !== true) {
      showMessage(document.getElementById('remote-identity-message'), 'Otra persona administradora debe vincular tu propia cuenta.', 'warning');
      return;
    }
    const reason = String(document.getElementById('remote-identity-reason')?.value || '').trim();
    if (reason.length < 5 || reason.length > 500) {
      showMessage(document.getElementById('remote-identity-message'), 'Escribe un motivo de 5 a 500 caracteres.', 'warning');
      return;
    }
    const active = identityTargetRow.identity_state === 'ACTIVE';
    const review = document.getElementById('remote-identity-review');
    review.innerHTML = `Personal RH: <strong>${Number(identityTargetRow.worker_id)} — ${escapeHtml(identityTargetRow.employee_name || identityTargetRow.name || '')} — ${escapeHtml(identityTargetRow.rh_workplace?.name || 'Localidad no verificada')}</strong><br>${active ? `Vínculo vigente ID: <strong>${Number(identityTargetRow.identity_id)}</strong><br>Cuenta actual: <strong>${escapeHtml(identityAccountLabel(identityTargetRow.account_id, identityTargetRow.account_name, identityTargetRow.account_username, identityTargetRow.account_position))}</strong><br>` : ''}Usuario Portal3 que se vinculará: <strong>${escapeHtml(identityAccountLabel(identitySelectedAccount.id, identitySelectedAccount.name, identitySelectedAccount.username, identitySelectedAccount.position))}</strong><br>Motivo: ${escapeHtml(reason)}<br>Verifica ambos identificadores antes de confirmar.`;
    review.classList.remove('d-none');
    document.getElementById('remote-identity-prepare-link')?.classList.add('d-none');
    document.getElementById('remote-identity-confirm-link')?.classList.remove('d-none');
    document.getElementById('remote-identity-confirm-link').textContent = active ? 'Confirmar cambio de cuenta' : 'Confirmar vinculación';
    hideMessage(document.getElementById('remote-identity-message'));
  });

  document.getElementById('remote-identity-confirm-link')?.addEventListener('click', async (event) => {
    if (identityBusy || !identityTargetRow || !identitySelectedAccount) return;
    const button = event.currentTarget;
    identityBusy = true;
    button.disabled = true;
    const targetWorkplaceId = globalDirectory ? 0 : Number(identityTargetRow.workplace_id || workplaceId);
    const reason = String(document.getElementById('remote-identity-reason')?.value || '').trim();
    try {
      if (identityMode === 'change') {
        await post('vincular/cambiar', {
          workplace_id: targetWorkplaceId,
          worker_id: Number(identityTargetRow.worker_id),
          identity_id: Number(identityTargetRow.identity_id),
          current_account_id: Number(identityTargetRow.account_id),
          account_id: Number(identitySelectedAccount.id),
          reason
        });
      } else {
        await post('vincular', {
          workplace_id: targetWorkplaceId,
          worker_id: Number(identityTargetRow.worker_id),
          account_id: Number(identitySelectedAccount.id),
          reason
        });
      }
      identityModal?.hide();
      refreshTable();
      const localityPending = !identityTargetRow.rh_workplace && rowWorkplaces(identityTargetRow).length === 0;
      showMessage(document.getElementById('remote-directory-message'), localityPending
        ? 'Cuenta vinculada. Es necesario corregir la localidad del colaborador para configurar su horario y habilitar la asistencia remota.'
        : 'El vínculo de identidad se guardó y verificó. Telegram, permisos y autorizaciones no fueron transferidos.', 'success');
    } catch (error) {
      showMessage(document.getElementById('remote-identity-message'), error.message, 'danger');
    } finally {
      identityBusy = false;
      button.disabled = false;
    }
  });

  document.getElementById('remote-identity-confirm-unlink')?.addEventListener('click', async (event) => {
    if (identityBusy || !identityTargetRow) return;
    const button = event.currentTarget;
    identityBusy = true;
    button.disabled = true;
    try {
      await post('vincular/desvincular', {
        workplace_id: globalDirectory ? 0 : Number(identityTargetRow.workplace_id || workplaceId),
        worker_id: Number(identityTargetRow.worker_id),
        identity_id: Number(identityTargetRow.identity_id),
        current_account_id: Number(identityTargetRow.account_id),
        reason: String(document.getElementById('remote-identity-reason')?.value || '').trim()
      });
      identityModal?.hide();
      refreshTable();
      showMessage(document.getElementById('remote-directory-message'), 'La vinculación fue revocada y el historial se conservó.', 'success');
    } catch (error) {
      showMessage(document.getElementById('remote-identity-message'), error.message, 'danger');
    } finally {
      identityBusy = false;
      button.disabled = false;
    }
  });

  document.getElementById('remote-identity-reason')?.addEventListener('input', () => {
    document.getElementById('remote-identity-review')?.classList.add('d-none');
    document.getElementById('remote-identity-confirm-link')?.classList.add('d-none');
    document.getElementById('remote-identity-confirm-unlink')?.classList.add('d-none');
    if (identityMode === 'unlink') {
      document.getElementById('remote-identity-unlink-mode')?.classList.remove('d-none');
    } else if (identityMode === 'link' || identityMode === 'change') {
      document.getElementById('remote-identity-prepare-link')?.classList.remove('d-none');
    }
  });

  directoryStatusFilter?.addEventListener('change', () => table?.ajax.reload(null, true));

  document.getElementById('remote-schedule-effective-start')?.addEventListener('change', async (event) => {
    if (busy || !currentScheduleTarget) return;
    const input = event.currentTarget;
    const start = input.value || '';
    if (!start || (input.min && start < input.min)) {
      if (input.min) input.value = input.min;
      showMessage(document.getElementById('remote-schedule-message'),
        `El horario puede iniciar a partir del ${formatScheduleDate(input.min || '')}.`, 'warning');
      return;
    }
    const location = currentScheduleTarget.location;
    const authorizationStart = document.getElementById('remote-valid-from');
    if (authorizationStart && !authorizationStart.dataset.userEdited) {
      authorizationStart.value = localDateTimeForSchedule(start, location.today_local || location.schedule_min_date || '');
    }
    await openScheduleEditor(currentScheduleTarget.row, currentScheduleTarget.location, start);
  });

  document.getElementById('remote-schedule-fields')?.addEventListener('change', (event) => {
    if (event.target?.id !== 'remote-schedule-effective-start' && scheduleWriteAllowed) scheduleTouched = true;
  });
  document.getElementById('remote-account-link-confirmed')?.addEventListener('change', () => {
    syncConfigurationSections(selectedWorker, false);
  });
  ['remote-account-username', 'remote-account-password', 'remote-account-password-confirmation'].forEach((id) => {
    document.getElementById(id)?.addEventListener('input', () => syncConfigurationSections(selectedWorker, false));
  });

  addModalElement?.addEventListener('change', (event) => {
    if (!event.target.matches('.time12-hour, .time12-minute, .time12-period')) return;
    syncTime12Value(event.target.closest('[data-time12-control]'));
    updateScheduleSummary();
  });
  document.getElementById('remote-schedule-meal-enabled')?.addEventListener('change', updateScheduleSummary);
  document.querySelectorAll('[data-main-weekday]').forEach((input) => input.addEventListener('change', updateScheduleSummary));
  document.getElementById('remote-schedule-custom-details')?.addEventListener('toggle', (event) => {
    customScheduleMode = event.currentTarget.open;
    if (!customScheduleMode) hideMessage(document.getElementById('remote-schedule-message'));
    updateScheduleModeHint();
  });
  document.getElementById('remote-schedule-apply-main')?.addEventListener('click', () => {
    if (scheduleWriteAllowed) scheduleTouched = true;
    const selected = Array.from(document.querySelectorAll('[data-main-weekday]:checked'));
    if (!selected.length) {
      showMessage(document.getElementById('remote-schedule-message'), 'Selecciona primero los días laborales que recibirán el horario principal.', 'warning');
      return;
    }
    selected.forEach((input) => {
      const select = document.querySelector(`[data-custom-day="${CSS.escape(input.dataset.mainWeekday)}"]`);
      if ($ && select && $(select).hasClass('select2-hidden-accessible')) $(select).val('MAIN').trigger('change');
      else if (select) { select.value = 'MAIN'; select.dispatchEvent(new Event('change', { bubbles: true })); }
    });
    customScheduleMode = true;
  });

  addModalElement?.addEventListener('show.bs.modal', () => {
    initSelect2Fields();
    if (skipNextAddReset) {
      skipNextAddReset = false;
      return;
    }
    resetAddFlow();
  });
  addModalElement?.addEventListener('hidden.bs.modal', () => {
    scheduleRequestSequence++;
    destroyScheduleSelect2();
    currentScheduleEditor = null;
    currentScheduleTarget = null;
    scheduleBaseline = null;
    scheduleSaveIdempotencyKey = '';
    scheduleTemplateIdempotencyKey = '';
    if ($ && workerSelectElement) $(workerSelectElement).prop('disabled', false).trigger('change.select2');
  });

  document.getElementById('remote-mode')?.addEventListener('change', (event) => {
    const temporary = event.target.value === 'TEMPORARY';
    document.getElementById('remote-valid-until-wrap')?.classList.toggle('d-none', !temporary);
    const validUntil = document.getElementById('remote-valid-until');
    if (validUntil) {
      validUntil.required = temporary;
      if (!temporary) validUntil.value = '';
    }
  });

  document.getElementById('remote-valid-from')?.addEventListener('input', (event) => {
    event.currentTarget.dataset.userEdited = '1';
  });

  document.querySelectorAll('[data-weekday-preset]').forEach((button) => {
    button.addEventListener('click', () => {
      if (scheduleWriteAllowed) scheduleTouched = true;
      if (customScheduleMode) {
        const details = document.getElementById('remote-schedule-custom-details');
        if (details) details.open = false;
        customScheduleMode = false;
        updateScheduleModeHint();
      }
      hideMessage(document.getElementById('remote-schedule-message'));
      const days = new Set(button.dataset.weekdayPreset === 'saturday'
        ? ['LUNES', 'MARTES', 'MIERCOLES', 'JUEVES', 'VIERNES', 'SABADO']
        : ['LUNES', 'MARTES', 'MIERCOLES', 'JUEVES', 'VIERNES']);
      document.querySelectorAll('[data-main-weekday]').forEach((input) => { input.checked = days.has(input.dataset.mainWeekday); });
      updateScheduleSummary();
    });
  });

  const buildSchedulePlan = () => {
    if (!currentScheduleEditor) throw new Error('No se pudo consultar el horario. Actualiza la ventana e inténtalo nuevamente.');
    const dateInput = document.getElementById('remote-schedule-effective-start');
    const effectiveStart = String(dateInput?.value || currentScheduleEditor.effective_start_date || '');
    if (!scheduleTouched) {
      return {
        effectiveStart,
        schedule: currentScheduleEditor.schedule || {},
        expectedAssignmentIds: currentScheduleEditor.expected_assignment_ids || {},
        profilesByDay: {},
        changed: false
      };
    }
    if (!effectiveStart || (dateInput?.min && effectiveStart < dateInput.min)) {
      throw new Error('Selecciona una fecha de inicio igual o posterior a la indicada.');
    }
    const schedule = {};
    const expectedAssignmentIds = {};
    const profilesByDay = {};
    const mainProfile = readProfileControls('remote-schedule');
    const selectedMainDays = new Set(Array.from(document.querySelectorAll('[data-main-weekday]:checked'))
      .map((input) => input.dataset.mainWeekday));
    const addProfileForDay = (weekday, profile) => {
      if (!validateScheduleProfile(profile)) {
        throw new Error('Revisa el horario. Completa entrada y salida; la comida debe quedar dentro del turno.');
      }
      const baselineValue = String(scheduleBaseline?.[weekday] || '');
      const baselineTemplate = /^[1-9]\d*$/.test(baselineValue)
        ? currentScheduleEditor.templates.find((item) => Number(item.id) === Number(baselineValue))
        : null;
      const existingProfile = baselineTemplate ? profileFromTemplate(baselineTemplate) : null;
      if (existingProfile && sameScheduleProfile(existingProfile, profile)) {
        schedule[weekday] = baselineValue;
      } else {
        schedule[weekday] = 'PROFILE';
        profilesByDay[weekday] = profile;
      }
    };
    if (!customScheduleMode) {
      if (!selectedMainDays.size) throw new Error('Selecciona los días laborales. Los demás días serán descansos.');
      if (!validateScheduleProfile(mainProfile)) {
        throw new Error('Completa la entrada y la salida. Si agregas comida, indica su salida y regreso dentro del turno.');
      }
      scheduleWeekdays.forEach((weekday) => {
        expectedAssignmentIds[weekday] = Number(currentScheduleEditor.expected_assignment_ids?.[weekday] || 0);
        if (selectedMainDays.has(weekday)) addProfileForDay(weekday, mainProfile);
        else schedule[weekday] = 'REST';
      });
    } else {
      document.querySelectorAll('#remote-schedule-custom-content [data-custom-day]').forEach((select) => {
        const weekday = select.dataset.customDay;
        const choice = String(select.value || '');
        expectedAssignmentIds[weekday] = Number(select.dataset.expectedAssignmentId || 0);
        if (choice === 'MAIN') addProfileForDay(weekday, mainProfile);
        else if (choice === 'CUSTOM') {
          addProfileForDay(weekday, {
            start_time: String(document.querySelector(`[data-custom-entry="${CSS.escape(weekday)}"]`)?.value || ''),
            end_time: String(document.querySelector(`[data-custom-exit="${CSS.escape(weekday)}"]`)?.value || ''),
            meal_enabled: document.querySelector(`[data-custom-meal-enabled="${CSS.escape(weekday)}"]`)?.checked === true,
            meal_start: String(document.querySelector(`[data-custom-meal-start="${CSS.escape(weekday)}"]`)?.value || ''),
            meal_end: String(document.querySelector(`[data-custom-meal-end="${CSS.escape(weekday)}"]`)?.value || '')
          });
        } else schedule[weekday] = choice;
      });
      if (scheduleWeekdays.some((weekday) => !Object.hasOwn(schedule, weekday)
          || (schedule[weekday] !== 'REST' && schedule[weekday] !== 'PROFILE'
            && !/^[1-9]\d*$/.test(String(schedule[weekday] || ''))))) {
        throw new Error('Elige una opción para cada día: horario principal, horario existente, otro horario o descanso.');
      }
    }
    const changed = scheduleWeekdays.some((day) => String(schedule[day]) !== String(scheduleBaseline?.[day] || ''));
    if (changed && !currentScheduleEditor.write_enabled) {
      throw new Error('La programación de horarios no está habilitada en este entorno; no se guardó ningún paso.');
    }
    if (changed && currentScheduleEditor.write_allowed !== true) {
      throw new Error(`${currentScheduleEditor.write_permission_message || 'Tu perfil no puede modificar este horario. Solicita a una persona autorizada que realice el cambio.'} No se guardó ningún paso.`);
    }
    return { effectiveStart, schedule, expectedAssignmentIds, profilesByDay, changed };
  };

  const clearConfigurationAlerts = () => {
    ['remote-add-message', 'remote-schedule-message', 'remote-authorization-status',
      'remote-configuration-prerequisite', 'remote-directory-message'].forEach((id) =>
      hideMessage(document.getElementById(id)));
  };
  const setSaveBusy = (button, saving) => {
    const label = button?.querySelector('[data-save-label]');
    const spinner = button?.querySelector('[data-save-spinner]');
    if (button) {
      button.disabled = saving;
      button.setAttribute('aria-busy', saving ? 'true' : 'false');
    }
    if (label) label.textContent = saving ? 'Guardando configuración…' : 'Guardar configuración';
    spinner?.classList.toggle('d-none', !saving);
  };
  const utcAsLocalDateTime = (utcValue, zone) => {
    const parsed = new Date(`${String(utcValue || '').replace(' ', 'T').replace(/\.\d+$/, '')}Z`);
    if (Number.isNaN(parsed.getTime())) return '';
    const parts = new Intl.DateTimeFormat('en-CA', {
      timeZone: zone, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23'
    }).formatToParts(parsed).reduce((result, part) => {
      if (part.type !== 'literal') result[part.type] = part.value;
      return result;
    }, {});
    return `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}`;
  };

  document.getElementById('remote-link-account')?.addEventListener('click', async (event) => {
    if (busy) return;
    const button = event.currentTarget;
    const message = document.getElementById('remote-link-account-message');
    if (!selectedWorker || Number(selectedWorker.worker_id) < 1) {
      showMessage(message, 'Selecciona un empleado activo de RH.', 'warning');
      return;
    }
    if (currentIdentityId > 0) {
      showMessage(message, `Este empleado ya tiene el vínculo activo #${currentIdentityId}.`, 'info');
      return;
    }
    if (!systemsDepartmentPolicy && selectedWorker.can_link !== true) {
      showMessage(message, 'Tu perfil no tiene permiso para vincular esta cuenta.', 'warning');
      return;
    }

    const creatingAccount = accountMode === 'create';
    if (!creatingAccount && (!selectedAccount || Number(selectedAccount.id) < 1)) {
      showMessage(message, 'Selecciona una cuenta activa de Portal3.', 'warning');
      return;
    }
    if (!creatingAccount && document.getElementById('remote-account-link-confirmed')?.checked !== true) {
      document.getElementById('remote-account-link-confirmation')?.classList.remove('d-none');
      showMessage(message, 'Confirma que la cuenta Portal3 seleccionada corresponde al registro RH mostrado.', 'warning');
      document.getElementById('remote-account-link-confirmed')?.focus();
      return;
    }
    const username = String(document.getElementById('remote-account-username')?.value || '').trim();
    const password = String(document.getElementById('remote-account-password')?.value || '');
    const passwordConfirmation = String(document.getElementById('remote-account-password-confirmation')?.value || '');
    if (creatingAccount && (!username || password.length < 8 || password.length > 128 || password !== passwordConfirmation)) {
      showMessage(message, password !== passwordConfirmation
        ? 'La confirmación de la contraseña no coincide.'
        : 'Completa usuario y contraseña; la contraseña debe tener de 8 a 128 caracteres.', 'warning');
      return;
    }

    busy = true;
    button.disabled = true;
    button.setAttribute('aria-busy', 'true');
    button.textContent = creatingAccount ? 'Creando y vinculando…' : 'Vinculando…';
    try {
      const reason = 'Vinculación de cuenta Portal3 desde asistencia remota';
      const result = creatingAccount
        ? await post('cuenta-limitada', {
          workplace_id: globalDirectory ? 0 : workplaceId,
          worker_id: Number(selectedWorker.worker_id), username, password,
          password_confirmation: passwordConfirmation, reason
        })
        : await post('vincular', {
          workplace_id: globalDirectory ? 0 : workplaceId,
          worker_id: Number(selectedWorker.worker_id),
          account_id: Number(selectedAccount.id), reason
        });
      const identityId = Number(result.identity_id || 0);
      if (identityId < 1) throw new Error('El servidor no confirmó el vínculo. Actualiza el directorio antes de repetir la operación.');
      if (creatingAccount) {
        selectedAccount = result.account || null;
        if (!selectedAccount || Number(selectedAccount.id) < 1) {
          throw new Error('El servidor vinculó la cuenta, pero no devolvió su identidad para continuar el expediente.');
        }
        clearLimitedAccountCredentials();
      }
      currentIdentityId = identityId;
      selectedWorker.identity_id = identityId;
      selectedWorker.account_id = Number(selectedAccount.id);
      selectedWorker.account_name = selectedAccount.name;
      selectedWorker.account_username = selectedAccount.username;
      selectedWorker.account_position = selectedAccount.position;
      selectedWorker.identity_state = 'ACTIVE';
      selectedWorker.account_active = true;
      selectedWorker.can_link = false;
      syncAccountMode('existing');
      updateSelectedSummary();
      await syncConfigurationSections(selectedWorker, false);
      try { await refreshTableConfirmed(); } catch (_) { /* The link endpoint has already confirmed the write. */ }
      showMessage(message, `Vinculación #${identityId} guardada. El expediente sigue abierto para continuar con horario y autorización.`, 'success');
      if (window.Notify?.success) window.Notify.success('Cuenta Portal3 vinculada correctamente.');
    } catch (error) {
      showMessage(message, error.message || 'No fue posible guardar la vinculación.', error.status === 422 || error.status === 409 ? 'warning' : 'danger');
    } finally {
      busy = false;
      button.setAttribute('aria-busy', 'false');
      await syncConfigurationSections(selectedWorker, false);
      if (button && !currentIdentityId) button.textContent = accountMode === 'create' ? 'Crear cuenta y vincular' : 'Vincular cuenta';
    }
  });

  document.getElementById('remote-schedule-save')?.addEventListener('click', async (event) => {
    if (busy) return;
    const button = event.currentTarget;
    const message = document.getElementById('remote-schedule-message');
    if (!selectedWorker || Number(selectedWorker.worker_id) < 1) {
      showMessage(message, 'Selecciona un empleado activo de RH.', 'warning');
      return;
    }
    const location = chooseCurrentLocation(selectedWorker);
    if (!location) {
      showMessage(message, selectedWorker.configuration_message || 'El horario requiere una localidad laboral vigente y verificable.', 'warning');
      return;
    }

    busy = true;
    button.disabled = true;
    button.setAttribute('aria-busy', 'true');
    const originalLabel = button.textContent;
    button.textContent = 'Guardando horario…';
    try {
      if (!currentScheduleEditor) {
        const effectiveStart = document.getElementById('remote-schedule-effective-start')?.value
          || location.schedule_min_date || location.today_local || '';
        await openScheduleEditor(selectedWorker, location, effectiveStart);
      }
      if (!currentScheduleEditor) {
        throw new Error(scheduleReadError || 'No se pudo consultar el horario antes de guardarlo.');
      }
      if (currentScheduleEditor.write_enabled !== true || currentScheduleEditor.write_allowed !== true) {
        throw new Error(currentScheduleEditor.write_permission_message
          || 'El guardado de horarios no está disponible para esta localidad en este entorno.');
      }
      const plan = buildSchedulePlan();
      if (!plan.changed) {
        showMessage(message, 'No hay cambios de horario pendientes.', 'info');
        return;
      }
      if (!scheduleSaveIdempotencyKey) scheduleSaveIdempotencyKey = secureIdempotencyKey();
      await post('horario/guardar', {
        workplace_id: Number(location.id), worker_id: Number(selectedWorker.worker_id),
        effective_start_date: plan.effectiveStart,
        schedule: plan.schedule, profiles_by_day: plan.profilesByDay,
        expected_assignment_ids: plan.expectedAssignmentIds,
        idempotency_key: scheduleSaveIdempotencyKey,
        reason: 'Programación de horario laboral desde asistencia remota'
      });
      const persisted = await readPersistedWorkerRow(selectedWorker, Number(location.id));
      selectedWorker = { ...selectedWorker, ...persisted.row, worker_id: Number(selectedWorker.worker_id) };
      await openScheduleEditor(selectedWorker, { ...persisted.workplace, id: Number(location.id) }, plan.effectiveStart);
      if (!currentScheduleEditor || buildSchedulePlan().changed) {
        throw new Error('La lectura posterior no coincide con el horario guardado. Revisa el expediente antes de repetir.');
      }
      scheduleSaveIdempotencyKey = '';
      try { await refreshTableConfirmed(); } catch (_) { /* Keep the verified schedule open for the operator. */ }
      showMessage(message, 'Horario laboral guardado y verificado.', 'success');
      if (window.Notify?.success) window.Notify.success('Horario laboral guardado correctamente.');
    } catch (error) {
      showMessage(message, error.message || 'No fue posible guardar el horario.', error.status === 422 || error.status === 409 ? 'warning' : 'danger');
    } finally {
      busy = false;
      button.textContent = originalLabel || 'Guardar horario';
      button.setAttribute('aria-busy', 'false');
      updateScheduleControlPermissions();
    }
  });

  document.getElementById('remote-authorize-attendance')?.addEventListener('click', async (event) => {
    if (busy) return;
    const button = event.currentTarget;
    const message = document.getElementById('remote-authorization-action-message');
    if (!selectedWorker || Number(selectedWorker.worker_id) < 1) {
      showMessage(message, 'Selecciona un empleado activo de RH.', 'warning');
      return;
    }
    const location = chooseCurrentLocation(selectedWorker);
    if (!location) {
      showMessage(message, 'Se requiere una localidad laboral vigente y verificable para registrar la autorización.', 'warning');
      return;
    }
    if (currentIdentityId < 1) {
      showMessage(message, 'Vincula primero la cuenta Portal3 de esta persona. La vinculación es independiente y no requiere horario ni Telegram.', 'warning');
      return;
    }
    if (technicalOnly || (!systemsDepartmentPolicy && location.can_authorize !== true && location.can_authorize_after_bridge !== true)) {
      showMessage(message, location.authorization_message || 'Tu perfil no tiene permiso para autorizar asistencia en esta localidad.', 'warning');
      return;
    }
    const state = String(location.authorization_state || 'NONE');
    if (Number(location.authorization_id || 0) > 0
        && ['CURRENT', 'SCHEDULED', 'BLOCKED_TELEGRAM', 'BLOCKED_ACCOUNT', 'BLOCKED_IDENTITY'].includes(state)) {
      showMessage(message, `Ya existe una autorización ${state === 'CURRENT' ? 'vigente' : 'registrada'} para esta persona.`, 'info');
      return;
    }
    const mode = String(document.getElementById('remote-mode')?.value || '');
    const validFrom = String(document.getElementById('remote-valid-from')?.value || '');
    const validUntil = mode === 'TEMPORARY' ? String(document.getElementById('remote-valid-until')?.value || '') : '';
    if (!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/.test(validFrom)
        || !['PERMANENT', 'TEMPORARY'].includes(mode)
        || (mode === 'TEMPORARY' && (!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/.test(validUntil) || validUntil <= validFrom))) {
      showMessage(message, mode === 'TEMPORARY'
        ? 'Revisa el inicio y el término de la autorización temporal.'
        : 'Indica cuándo inicia la autorización permanente.', 'warning');
      return;
    }

    busy = true;
    button.disabled = true;
    button.setAttribute('aria-busy', 'true');
    const originalLabel = button.textContent;
    button.textContent = 'Autorizando…';
    try {
      const result = await post('autorizar', {
        workplace_id: Number(location.id), identity_id: currentIdentityId,
        mode, valid_from_local: validFrom, valid_until_local: validUntil,
        reason: 'Autorización administrativa de asistencia remota'
      });
      currentAuthorizationId = Number(result.authorization_id || 0);
      try {
        const persisted = await readPersistedWorkerRow(selectedWorker, Number(location.id));
        selectedWorker = { ...selectedWorker, ...persisted.row, worker_id: Number(selectedWorker.worker_id) };
      } catch (_) { /* The authorization endpoint already performs a transactional readback. */ }
      try { await refreshTableConfirmed(); } catch (_) { /* Keep the authorization result visible in this expediente. */ }
      showMessage(message, `Autorización remota ${currentAuthorizationId > 0 ? `#${currentAuthorizationId} ` : ''}guardada. Telegram se valida al registrar asistencia.`, 'success');
      if (window.Notify?.success) window.Notify.success('Autorización remota guardada.');
    } catch (error) {
      showMessage(message, error.message || 'No fue posible guardar la autorización remota.', error.status === 422 || error.status === 409 ? 'warning' : 'danger');
    } finally {
      busy = false;
      button.textContent = originalLabel || 'Autorizar asistencia remota';
      button.setAttribute('aria-busy', 'false');
      await syncConfigurationSections(selectedWorker, false);
    }
  });

  document.getElementById('remote-source-policy-save')?.addEventListener('click', async (event) => {
    if (sourcePolicyRequestBusy || !sourcePolicyTarget) return;
    const button = event.currentTarget;
    const mode = String(document.getElementById('remote-source-policy-mode')?.value || '');
    const effectiveDate = String(document.getElementById('remote-source-policy-validity')?.value || '');
    const approvalRef = String(document.getElementById('remote-source-policy-approval')?.value || '').trim();
    const reason = String(document.getElementById('remote-source-policy-reason')?.value || '').trim();
    const message = document.getElementById('remote-source-policy-status');
    if (!['BIOMETRIC_ONLY', 'REMOTE_ONLY', 'MIXED'].includes(mode)
        || !/^\d{4}-\d{2}-\d{2}$/.test(effectiveDate)
        || effectiveDate <= String(sourcePolicyTarget.todayLocal || '')
        || !/^[A-Za-z0-9._:\/-]{8,80}$/.test(approvalRef) || reason.length < 5 || reason.length > 500) {
      if (message) message.textContent = 'Revisa la modalidad, la fecha futura, la referencia de 8 a 80 caracteres y el motivo de al menos 5 caracteres.';
      return;
    }
    const command = {
      action: 'SET_MODE',
      worker_id: Number(sourcePolicyTarget.row.worker_id),
      workplace_id: Number(sourcePolicyTarget.location.id),
      source_mode: mode,
      effective_from_local_date: effectiveDate,
      approval_ref: approvalRef,
      reason
    };
    const fingerprint = JSON.stringify(command);
    if (!sourcePolicyIdempotency || sourcePolicyIdempotency.fingerprint !== fingerprint) {
      try { sourcePolicyIdempotency = { fingerprint, key: secureIdempotencyKey() }; }
      catch (error) {
        if (message) message.textContent = error.message;
        return;
      }
    }
    sourcePolicyRequestBusy = true;
    const requestTarget = sourcePolicyTarget;
    button.disabled = true;
    button.setAttribute('aria-busy', 'true');
    const originalLabel = button.textContent;
    button.textContent = 'Guardando…';
    if (message) message.textContent = '';
    try {
      await post('modalidad/guardar', { ...command, idempotency_key: sourcePolicyIdempotency.key });
      sourcePolicyIdempotency = null;
      if (sourcePolicyTarget !== requestTarget) return;
      if (message) message.textContent = `Cambio programado a partir del ${effectiveDate}.`;
      if (window.Notify?.success) window.Notify.success('Modalidad programada correctamente.');
      await loadSourcePolicy();
      const refreshedMode = document.getElementById('remote-source-policy-mode');
      if (refreshedMode) refreshedMode.value = mode;
    } catch (error) {
      if (sourcePolicyTarget === requestTarget && message) message.textContent = error.message || 'No fue posible programar la modalidad.';
    } finally {
      sourcePolicyRequestBusy = false;
      button.textContent = originalLabel || 'Programar modalidad';
      button.removeAttribute('aria-busy');
      syncSourcePolicySave();
    }
  });

  document.getElementById('remote-confirm-revoke')?.addEventListener('click', async (event) => {
    if (busy || currentAuthorizationId < 1) return;
    const button = event.currentTarget;
    busy = true;
    button.disabled = true;
    try {
      await post('revocar', {
        workplace_id: currentOperationWorkplaceId,
        authorization_id: currentAuthorizationId,
        reason: document.getElementById('remote-revoke-reason').value.trim()
      });
      revokeModal?.hide();
      refreshTable();
    } catch (error) {
      document.getElementById('remote-revoke-message').textContent = error.message;
    } finally {
      busy = false;
      button.disabled = false;
    }
  });

  document.getElementById('remote-history-content')?.addEventListener('click', (event) => {
    const button = event.target.closest('[data-history-detail]');
    if (!button) return;
    let details = {};
    try { details = JSON.parse(button.dataset.historyDetail || '{}'); } catch (_) { /* safe empty detail */ }
    const detail = document.createElement('div');
    detail.className = 'small bg-body-secondary text-body border rounded p-2 mt-1 mb-0';
    detail.innerHTML = `<div class="fw-semibold mb-1">Antes</div>${humanAuditChanges(details.before)}<div class="fw-semibold mt-2 mb-1">Después</div>${humanAuditChanges(details.after)}`;
    button.closest('tr')?.after(Object.assign(document.createElement('tr'), {
      innerHTML: '<td colspan="5"></td>'
    }));
    const cell = button.closest('tr')?.nextElementSibling?.firstElementChild;
    if (cell) cell.appendChild(detail);
    button.disabled = true;
  });

  if (!schemaReady && tableElement) tableElement.setAttribute('aria-disabled', 'true');
})();
