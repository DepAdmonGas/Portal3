(() => {
  'use strict';

  const root = document.getElementById('employee-remote-attendance');
  if (!root) return;

  const baseUrl = String(root.dataset.baseUrl || '/mi-asistencia').replace(/\/$/, '');
  const csrf = root.dataset.csrfToken || '';
  const allowed = root.dataset.canCapture === '1';

  const startButton = document.getElementById('employee-capture-start');
  const modalElement = document.getElementById('employee-capture-modal');
  const codeInput = document.getElementById('employee-capture-code');
  const confirmButton = document.getElementById('employee-capture-confirm');
  const resendButton = document.getElementById('employee-capture-resend');
  const retryButton = document.getElementById('ma-modal-retry-btn');
  const modalMessage = document.getElementById('employee-capture-modal-message');
  const pageMessage = document.getElementById('employee-capture-message');
  const countdown = document.getElementById('employee-capture-countdown');
  const countdownFill = document.getElementById('ma-countdown-fill');
  const modal = modalElement && window.bootstrap?.Modal ? window.bootstrap.Modal.getOrCreateInstance(modalElement) : null;

  let operationUuid = '';
  let operationIdempotencyKey = '';
  let challengeIdempotencyKey = '';
  let confirmationIdempotencyKey = '';
  let busy = false;
  let challengeReady = false;
  let challengeDeadline = 0;
  let challengeDurationSeconds = 180;
  let countdownTimer = null;
  let localClockTimer = null;
  let historyPage = 0;

  if (confirmButton) confirmButton.disabled = true;

  const setModalView = (mode) => {
    const viewMap = {
      input: ['ma-modal-view-input', 'ma-modal-footer-input'],
      success: ['ma-modal-view-success', 'ma-modal-footer-success'],
      expired: ['ma-modal-view-error', 'ma-modal-footer-error'],
    };
    [
      'ma-modal-view-input', 'ma-modal-view-success', 'ma-modal-view-error',
      'ma-modal-footer-input', 'ma-modal-footer-success', 'ma-modal-footer-error',
    ].forEach((id) => document.getElementById(id)?.classList.add('d-none'));
    (viewMap[mode] || viewMap.input).forEach((id) => document.getElementById(id)?.classList.remove('d-none'));
  };

  const updateConfirmState = () => {
    if (confirmButton) confirmButton.disabled = busy || !challengeReady;
  };

  const setBusy = (value, activeTarget = null) => {
    busy = value;
    [startButton, resendButton, retryButton].forEach((button) => {
      if (button) button.disabled = value;
    });
    if (startButton) {
      startButton.innerHTML = value && activeTarget === 'start'
        ? '<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span><span>Enviando código…</span>'
        : '<i class="ti ti-clock-check fs-6" aria-hidden="true"></i><span>Registrar asistencia</span>';
    }
    if (confirmButton) {
      confirmButton.innerHTML = value && activeTarget === 'confirm'
        ? '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>Confirmando…'
        : 'Registrar asistencia';
    }
    updateConfirmState();
  };

  const startCountdown = (seconds) => {
    const duration = Number(seconds);
    if (!Number.isFinite(duration) || duration < 1) return;
    challengeDurationSeconds = duration;
    challengeDeadline = performance.now() + duration * 1000;
    window.clearInterval(countdownTimer);
    const tick = () => {
      const remaining = Math.max(0, Math.ceil((challengeDeadline - performance.now()) / 1000));
      const pct = Math.max(0, Math.min(100, Math.round((remaining / challengeDurationSeconds) * 100)));
      if (countdown) {
        countdown.textContent = remaining > 0
          ? `Código vigente por ${String(Math.floor(remaining / 60)).padStart(2, '0')}:${String(remaining % 60).padStart(2, '0')}.`
          : 'El código venció. Solicita otro código para continuar.';
        countdown.className = `fw-semibold ${remaining === 0 ? 'text-danger' : (remaining <= 45 ? 'text-warning' : 'text-primary')}`;
      }
      if (countdownFill) {
        countdownFill.style.width = `${pct}%`;
        countdownFill.style.backgroundColor = remaining === 0 ? '#fa896b' : (remaining <= 45 ? '#ffae1f' : '');
      }
      if (remaining === 0) {
        challengeReady = false;
        updateConfirmState();
        window.clearInterval(countdownTimer);
        countdownTimer = null;
        if (modalElement?.classList.contains('show') && document.getElementById('ma-modal-view-success')?.classList.contains('d-none')) {
          setModalView('expired');
        }
      }
    };
    tick();
    countdownTimer = window.setInterval(tick, 1000);
  };

  const setServerClock = (value) => {
    const output = document.getElementById('employee-local-clock');
    const hmEl = document.getElementById('employee-local-clock-hm');
    const secEl = document.getElementById('employee-local-clock-sec');
    const dateFullEl = document.getElementById('ma-local-date-full');
    const timezone = String(root.dataset.timezone || '');
    const start = Date.parse(String(value || ''));
    if (!timezone || Number.isNaN(start)) return;
    window.clearInterval(localClockTimer);
    const base = performance.now();
    const fullFormatter = new Intl.DateTimeFormat('es-MX', {
      timeZone: timezone, day: '2-digit', month: '2-digit', year: 'numeric',
      hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23',
    });
    const timePartsFormatter = new Intl.DateTimeFormat('es-MX', {
      timeZone: timezone, hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23',
    });
    const dateLongFormatter = new Intl.DateTimeFormat('es-MX', {
      timeZone: timezone, weekday: 'long', day: 'numeric', month: 'long', year: 'numeric',
    });

    const tick = () => {
      const current = new Date(start + (performance.now() - base));
      if (output) output.textContent = fullFormatter.format(current);
      const parts = timePartsFormatter.formatToParts(current).reduce((acc, p) => {
        if (p.type !== 'literal') acc[p.type] = p.value;
        return acc;
      }, {});
      if (hmEl && parts.hour && parts.minute) hmEl.textContent = `${parts.hour}:${parts.minute}`;
      if (secEl && parts.second) secEl.textContent = `:${parts.second}`;
      if (dateFullEl) {
        const raw = dateLongFormatter.format(current);
        dateFullEl.textContent = raw ? raw.charAt(0).toUpperCase() + raw.slice(1) : '';
      }
    };
    tick();
    localClockTimer = window.setInterval(tick, 1000);
  };

  const badgeToneForStatus = (statusLabel) => {
    const norm = String(statusLabel || '').toLowerCase();
    if (norm.includes('procesad') || norm.includes('confirmad') || norm.includes('aplicad')) {
      return 'bg-success text-white';
    }
    if (norm.includes('rechaz') || norm.includes('error')) {
      return 'bg-danger text-white';
    }
    return 'bg-info text-white';
  };

  const renderTodayTimeline = (items) => {
    const container = document.getElementById('employee-today-marks');
    if (!container) return;
    container.replaceChildren();
    const rows = Array.isArray(items) ? items : [];
    if (!rows.length) {
      const wrap = document.createElement('div');
      wrap.className = 'ma-empty-compact';
      wrap.innerHTML = '<span class="ma-empty-icon" aria-hidden="true"><i class="ti ti-clock-pause"></i></span><div><div class="fw-semibold small text-body-emphasis">Sin marcaciones hoy</div><div class="small text-muted">Presiona «Registrar asistencia» cuando realices tu marcación.</div></div>';
      container.appendChild(wrap);
      return;
    }

    const list = document.createElement('ul');
    list.className = 'timeline-widget ma-marks-timeline position-relative';
    rows.forEach((item) => {
      const li = document.createElement('li');
      li.className = 'timeline-item d-flex position-relative overflow-hidden';

      const rawLocal = String(item.occurred_at_local || '');
      const match = rawLocal.match(/(\d{2}:\d{2})/);
      const timeText = match ? match[1] : (rawLocal || '--:--');

      const timeCol = document.createElement('div');
      timeCol.className = 'timeline-time text-body-emphasis flex-shrink-0 text-end';
      timeCol.textContent = timeText;

      const statusText = String(item.processing_status || 'Estado no disponible');
      const tone = badgeToneForStatus(statusText);
      const dotBorder = tone.includes('bg-success') ? 'border-success'
        : (tone.includes('bg-danger') ? 'border-danger' : 'border-primary');

      const badgeWrap = document.createElement('div');
      badgeWrap.className = 'timeline-badge-wrap d-flex flex-column align-items-center';
      badgeWrap.innerHTML = `<span class="timeline-badge border-2 border ${dotBorder} flex-shrink-0 my-8"></span><span class="timeline-badge-border d-block flex-shrink-0"></span>`;

      const desc = document.createElement('div');
      desc.className = 'timeline-desc';

      const topRow = document.createElement('div');
      topRow.className = 'd-flex flex-wrap align-items-center justify-content-between gap-2';
      const title = document.createElement('span');
      title.className = 'fw-semibold small text-body-emphasis';
      title.textContent = 'Marcación registrada';
      const statusBadge = document.createElement('span');
      statusBadge.className = `badge rounded-pill ${tone}`;
      statusBadge.textContent = statusText;
      topRow.append(title, statusBadge);

      const methodLine = document.createElement('div');
      methodLine.className = 'small text-muted mt-1';
      const methodIcon = document.createElement('i');
      methodIcon.className = 'ti ti-device-mobile-message me-1 text-primary';
      methodIcon.setAttribute('aria-hidden', 'true');
      methodLine.append(methodIcon, document.createTextNode(String(item.method || 'Origen no disponible')));

      desc.append(topRow, methodLine);
      li.append(timeCol, badgeWrap, desc);
      list.appendChild(li);
    });
    container.appendChild(list);
  };

  const renderHistoryTable = (items) => {
    const container = document.getElementById('employee-history-content');
    if (!container) return;
    container.replaceChildren();
    const rows = Array.isArray(items) ? items : [];
    if (!rows.length) {
      container.className = 'card-body py-3';
      const empty = document.createElement('div');
      empty.className = 'ma-empty-compact';
      empty.innerHTML = '<span class="ma-empty-icon" aria-hidden="true"><i class="ti ti-history"></i></span><div><div class="fw-semibold small text-body-emphasis">Sin registros en los últimos 30 días</div><div class="small text-muted">Cuando confirmes tus asistencias, aparecerán aquí ordenadas de la más reciente a la anterior.</div></div>';
      container.appendChild(empty);
      return;
    }

    container.className = 'card-body p-0';
    const responsive = document.createElement('div');
    responsive.className = 'table-responsive';
    const table = document.createElement('table');
    table.className = 'table table-striped table-bordered align-middle mb-0 portal-table';
    table.dataset.portalTableSelection = 'false';

    const head = document.createElement('thead');
    const headerRow = document.createElement('tr');
    [
      { label: 'Fecha y hora local', cls: '' },
      { label: 'Origen', cls: '' },
      { label: 'Estado', cls: 'text-center', width: '150px' },
    ].forEach((col) => {
      const th = document.createElement('th');
      th.textContent = col.label;
      if (col.cls) th.className = col.cls;
      if (col.width) th.style.width = col.width;
      headerRow.appendChild(th);
    });
    head.appendChild(headerRow);

    const body = document.createElement('tbody');
    body.id = 'employee-history-rows';
    rows.forEach((item) => {
      const tr = document.createElement('tr');

      const tdTime = document.createElement('td');
      tdTime.className = 'fw-semibold text-nowrap';
      tdTime.textContent = String(item.occurred_at_local || 'Hora local no disponible');

      const tdMethod = document.createElement('td');
      const mIcon = document.createElement('i');
      mIcon.className = 'ti ti-device-mobile-message text-primary me-1';
      mIcon.setAttribute('aria-hidden', 'true');
      tdMethod.append(mIcon, document.createTextNode(String(item.method || 'Origen no disponible')));

      const tdStatus = document.createElement('td');
      tdStatus.className = 'text-center';
      const statusText = String(item.processing_status || 'Estado no disponible');
      const badge = document.createElement('span');
      badge.className = `badge rounded-pill ${badgeToneForStatus(statusText)}`;
      badge.textContent = statusText;
      tdStatus.appendChild(badge);

      tr.append(tdTime, tdMethod, tdStatus);
      body.appendChild(tr);
    });

    table.append(head, body);
    responsive.appendChild(table);
    container.appendChild(responsive);
  };

  const updateHistoryPagination = () => {
    const rows = Array.from(document.querySelectorAll('#employee-history-content tbody tr'));
    const pageSize = 10;
    const pageCount = Math.max(1, Math.ceil(rows.length / pageSize));
    historyPage = Math.max(0, Math.min(historyPage, pageCount - 1));
    rows.forEach((row, index) => {
      row.hidden = index < historyPage * pageSize || index >= (historyPage + 1) * pageSize;
    });
    const info = document.getElementById('employee-history-page-info');
    const previous = document.getElementById('employee-history-previous');
    const next = document.getElementById('employee-history-next');
    if (info) {
      info.textContent = rows.length
        ? `Página ${historyPage + 1} de ${pageCount} · ${rows.length} registros consultados`
        : 'Sin registros para mostrar.';
    }
    if (previous) previous.disabled = historyPage <= 0 || rows.length === 0;
    if (next) next.disabled = historyPage >= pageCount - 1 || rows.length === 0;
  };

  const renderLatestMark = (item) => {
    const container = document.getElementById('employee-latest-mark');
    if (!container) return;
    container.replaceChildren();
    const latest = item && typeof item === 'object' ? item : null;
    if (!latest) {
      const empty = document.createElement('div');
      empty.className = 'd-flex align-items-center gap-2 text-muted';
      empty.innerHTML = '<i class="ti ti-clock-off text-primary" aria-hidden="true"></i><span>Última marcación: aún no tienes registros recientes.</span>';
      container.appendChild(empty);
      return;
    }

    const left = document.createElement('div');
    left.className = 'd-flex flex-wrap align-items-center gap-2';
    const label = document.createElement('span');
    label.className = 'text-muted';
    label.innerHTML = '<i class="ti ti-history me-1 text-primary" aria-hidden="true"></i>Última marcación:';
    const time = document.createElement('span');
    time.className = 'fw-semibold text-body-emphasis';
    time.textContent = String(latest.occurred_at_local || 'Hora local no disponible');
    const method = document.createElement('span');
    method.className = 'text-muted';
    method.textContent = `· ${String(latest.method || 'Origen no disponible')}`;
    left.append(label, time, method);

    const statusText = String(latest.processing_status || 'Estado no disponible');
    const badge = document.createElement('span');
    badge.className = `badge rounded-pill ${badgeToneForStatus(statusText)}`;
    badge.textContent = statusText;

    container.append(left, badge);
  };

  setServerClock(root.dataset.serverNowUtc || '');
  document.getElementById('employee-history-previous')?.addEventListener('click', () => {
    historyPage -= 1;
    updateHistoryPagination();
  });
  document.getElementById('employee-history-next')?.addEventListener('click', () => {
    historyPage += 1;
    updateHistoryPagination();
  });
  updateHistoryPagination();

  const historyCollapse = document.getElementById('ma-history-collapse');
  const historyToggle = document.getElementById('ma-history-toggle');
  historyCollapse?.addEventListener('shown.bs.collapse', () => {
    if (historyToggle) historyToggle.innerHTML = '<i class="ti ti-chevron-up" aria-hidden="true"></i><span>Ocultar</span>';
  });
  historyCollapse?.addEventListener('hidden.bs.collapse', () => {
    if (historyToggle) historyToggle.innerHTML = '<i class="ti ti-chevron-down" aria-hidden="true"></i><span>Ver historial</span>';
  });

  const requestKey = () => {
    if (!window.crypto?.getRandomValues) {
      throw new Error('No se pudo preparar una solicitud segura. Abre Portal3 mediante HTTPS y vuelve a intentarlo.');
    }
    const bytes = new Uint8Array(24);
    window.crypto.getRandomValues(bytes);
    return Array.from(bytes, (value) => value.toString(16).padStart(2, '0')).join('');
  };

  const show = (element, message, kind = 'info') => {
    if (!element) return;
    element.className = `alert alert-${kind} text-body mt-3 mb-0 small`;
    if (element === pageMessage) element.className = `alert alert-${kind} text-body mb-3`;
    element.textContent = message;
  };

  const hide = (element) => {
    if (!element) return;
    element.classList.add('d-none');
    element.textContent = '';
  };

  const post = async (command, payload) => {
    const response = await fetch(`${baseUrl}/${command}`, {
      method: 'POST',
      credentials: 'same-origin',
      cache: 'no-store',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf, Accept: 'application/json' },
      body: JSON.stringify(payload),
    });
    const result = await response.json().catch(() => ({}));
    if (!response.ok || result.success !== true) {
      const error = new Error(result.message || 'No fue posible completar la solicitud.');
      error.code = result.code || 'request_failed';
      error.status = response.status;
      throw error;
    }
    return result;
  };

  const issueCode = async (activeTarget = 'start') => {
    if (!allowed || busy) return;
    setBusy(true, activeTarget);
    hide(pageMessage);
    hide(modalMessage);
    try {
      if (!operationUuid) {
        if (!operationIdempotencyKey) operationIdempotencyKey = requestKey();
        const operation = await post('operacion', { idempotency_key: operationIdempotencyKey });
        operationIdempotencyKey = '';
        operationUuid = operation.operation_uuid || '';
        if (!operationUuid) throw new Error('No se recibió la referencia de la solicitud.');
      }
      if (!challengeIdempotencyKey) challengeIdempotencyKey = requestKey();
      const challenge = await post('desafio', {
        operation_uuid: operationUuid,
        idempotency_key: challengeIdempotencyKey,
      });
      challengeIdempotencyKey = '';
      setModalView('input');
      if (modal) modal.show();
      if (challenge.code === 'challenge_already_issued') {
        challengeReady = true;
        if (!challengeDeadline && countdown) {
          countdown.textContent = 'El servidor verificará la vigencia del código anterior al registrarlo.';
        }
        show(modalMessage, 'El código enviado anteriormente sigue vigente. Revisa tu Telegram.', 'info');
      } else {
        challengeReady = true;
        startCountdown(challenge.expires_in_seconds || 180);
        show(modalMessage, 'Código enviado a tu Telegram. Tienes tres minutos para confirmarlo.', 'success');
      }
      updateConfirmState();
      window.setTimeout(() => codeInput?.focus(), 180);
    } catch (error) {
      if (!error.status || error.status >= 500) challengeIdempotencyKey = '';
      show(pageMessage, error.message, 'danger');
    } finally {
      setBusy(false);
    }
  };

  codeInput?.addEventListener('input', (event) => {
    event.target.value = String(event.target.value || '').replace(/\D/g, '').slice(0, 8);
  });
  codeInput?.addEventListener('keydown', (event) => {
    if (event.key === 'Enter' && !confirmButton?.disabled) {
      event.preventDefault();
      confirmButton?.click();
    }
  });

  startButton?.addEventListener('click', () => issueCode('start'));
  resendButton?.addEventListener('click', () => issueCode('resend'));
  retryButton?.addEventListener('click', () => issueCode('resend'));

  confirmButton?.addEventListener('click', async () => {
    if (!allowed || busy || !operationUuid) return;
    const code = String(codeInput?.value || '').trim();
    if (!/^[0-9]{8}$/.test(code)) {
      show(modalMessage, 'Escribe el código de ocho dígitos enviado por Telegram.', 'warning');
      codeInput?.focus();
      return;
    }
    setBusy(true, 'confirm');
    hide(modalMessage);
    try {
      if (!confirmationIdempotencyKey) confirmationIdempotencyKey = requestKey();
      const result = await post('confirmar', {
        operation_uuid: operationUuid,
        code,
        idempotency_key: confirmationIdempotencyKey,
      });
      confirmationIdempotencyKey = '';
      if (result.status !== 'PUNCH_RECORDED') throw new Error('La marcación no quedó confirmada.');
      const confirmedAt = String(result.server_confirmed_at_local || '');
      if (!confirmedAt) {
        throw new Error('El servidor no devolvió la hora confirmada de la marcación. Consulta tu historial antes de volver a intentarlo.');
      }

      window.clearInterval(countdownTimer);
      countdownTimer = null;
      const successTimeEl = document.getElementById('ma-modal-success-time');
      if (successTimeEl) successTimeEl.textContent = `Confirmada por el servidor · ${confirmedAt}`;
      setModalView('success');
      show(pageMessage, `Asistencia registrada · ${confirmedAt}. El procesamiento de la jornada se realiza por separado.`, 'success');

      if (result.history_available === true && Array.isArray(result.history)) {
        renderHistoryTable(result.history);
        historyPage = 0;
        updateHistoryPagination();
        const count = document.getElementById('employee-history-count');
        if (count) count.textContent = String(result.history.length);
      }
      if (Array.isArray(result.today_marks)) {
        renderTodayTimeline(result.today_marks);
        const count = document.getElementById('employee-today-mark-count');
        if (count) count.textContent = String(result.today_marks.length);
      }
      if (Object.prototype.hasOwnProperty.call(result, 'latest_mark')) renderLatestMark(result.latest_mark);
      if (result.server_now_utc) {
        root.dataset.serverNowUtc = result.server_now_utc;
        setServerClock(result.server_now_utc);
      }
      if (codeInput) codeInput.value = '';
      operationUuid = '';
      operationIdempotencyKey = '';
      challengeIdempotencyKey = '';
      challengeReady = false;
      challengeDeadline = 0;
      updateConfirmState();
    } catch (error) {
      if (error.status && error.status < 500) confirmationIdempotencyKey = '';
      show(modalMessage, error.message, error.status === 422 || error.status === 429 ? 'warning' : 'danger');
    } finally {
      setBusy(false);
    }
  });

  modalElement?.addEventListener('hidden.bs.modal', () => {
    if (codeInput) codeInput.value = '';
    hide(modalMessage);
    setModalView('input');
  });
})();
