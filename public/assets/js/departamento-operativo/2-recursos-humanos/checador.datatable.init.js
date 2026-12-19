document.addEventListener('DOMContentLoaded', function () {
    var periodForm = document.getElementById('punch-report-period-form');
    var periodSelect = document.getElementById('punch-report-period');
    var monthControl = document.querySelector('[data-period-month]');
    var yearControl = document.querySelector('[data-period-year]');
    var filterModal = document.getElementById('punch-report-filter-modal');
    var filterForm = document.getElementById('punch-report-filter-form');
    var workerFilter = document.getElementById('punch-report-worker');
    var periodWorkerValue = document.getElementById('punch-report-worker-value');
    var navigationError = document.getElementById('punch-report-navigation-error');
    var navigationBusy = false;

    function submitReportNavigation(form, event) {
        if (navigationBusy || !form || event.defaultPrevented) return;
        event.preventDefault();
        var body = new FormData(form);
        var submitter = event.submitter;
        if (submitter && submitter.name && submitter.value && !body.has(submitter.name)) {
            body.append(submitter.name, submitter.value);
        }
        var controls = Array.from(form.querySelectorAll('button[type="submit"], input[type="submit"]'));
        controls.forEach(function (control) { control.disabled = true; });
        form.setAttribute('aria-busy', 'true');
        navigationBusy = true;
        if (navigationError) {
            navigationError.textContent = '';
            navigationError.classList.add('d-none');
        }
        fetch(form.action || window.location.pathname, {
            method: 'POST',
            body: body,
            credentials: 'same-origin',
            cache: 'no-store',
            redirect: 'follow',
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
        }).then(function (response) {
            return response.json().catch(function () { return null; }).then(function (payload) {
                if (!response.ok || !payload || payload.success !== true || typeof payload.redirect !== 'string') {
                    throw new Error(payload && typeof payload.message === 'string'
                        ? payload.message
                        : 'No se pudo procesar la consulta. Tus filtros siguen disponibles para reintentar.');
                }
                var target = new URL(payload.redirect, window.location.origin);
                if (target.origin !== window.location.origin
                    || target.pathname !== '/departamento-operativo/recursos-humanos/checador/reporte'
                    || !/^[a-f0-9]{32}$/.test(target.searchParams.get('state') || '')) {
                    throw new Error('El destino de la consulta no es válido. Vuelve a intentarlo.');
                }
                window.location.assign(target.pathname + target.search);
            });
        }).catch(function (error) {
            if (navigationError) {
                navigationError.textContent = error && error.message
                    ? error.message
                    : 'No se pudo procesar la consulta. Tus filtros siguen disponibles para reintentar.';
                navigationError.classList.remove('d-none');
            }
            controls.forEach(function (control) { control.disabled = false; });
            form.setAttribute('aria-busy', 'false');
            navigationBusy = false;
        });
    }

    if (workerFilter && window.jQuery && jQuery.fn && jQuery.fn.select2
        && !jQuery(workerFilter).hasClass('select2-hidden-accessible')) {
        jQuery(workerFilter).select2({
            width: '100%',
            dropdownParent: filterModal ? jQuery(filterModal) : jQuery(document.body),
            dropdownCssClass: 'punch-report-worker-dropdown',
            placeholder: 'Todos los colaboradores',
            allowClear: true,
            tags: false,
            minimumInputLength: 0,
            language: {
                noResults: function () { return 'No se encontraron colaboradores en esta localidad.'; },
                searching: function () { return 'Buscando colaboradores…'; },
                errorLoading: function () { return 'No se pudo consultar la lista de colaboradores.'; }
            },
            ajax: {
                url: workerFilter.dataset.searchUrl,
                dataType: 'json',
                delay: 250,
                cache: false,
                data: function (params) {
                    return { term: params.term || '', page: params.page || 1 };
                },
                processResults: function (payload) {
                    return {
                        results: Array.isArray(payload && payload.results) ? payload.results : [],
                        pagination: { more: Boolean(payload && payload.pagination && payload.pagination.more) }
                    };
                }
            }
        });
    }

    function syncPeriodControls() {
        var isSpecific = periodSelect && periodSelect.value === 'specific';
        if (monthControl) monthControl.classList.toggle('d-none', !isSpecific);
        if (yearControl) yearControl.classList.toggle('d-none', !isSpecific);
    }

    function openCustomRange() {
        if (filterModal && window.bootstrap && window.bootstrap.Modal) {
            window.bootstrap.Modal.getOrCreateInstance(filterModal).show();
        }
    }

    function setHiddenValue(formElement, name, value) {
        if (!formElement) return;
        var input = formElement.querySelector('input[name="' + name + '"]');
        if (!input) {
            input = document.createElement('input');
            input.type = 'hidden';
            input.name = name;
            formElement.appendChild(input);
        }
        input.value = value;
    }

    if (periodForm && periodSelect) {
        syncPeriodControls();
        periodSelect.addEventListener('change', syncPeriodControls);
        periodForm.addEventListener('submit', function (event) {
            if (periodWorkerValue && workerFilter) periodWorkerValue.value = workerFilter.value;
            if (periodSelect.value === 'custom') {
                event.preventDefault();
                openCustomRange();
                return;
            }
            if (periodSelect.value !== 'specific') return;

            event.preventDefault();
            var yearInput = document.getElementById('punch-report-year');
            var monthInput = document.getElementById('punch-report-month');
            var year = Number(yearInput && yearInput.value);
            var month = Number(monthInput && monthInput.value);
            if (!Number.isInteger(year) || year < 2000 || year > 9999
                || !Number.isInteger(month) || month < 1 || month > 12) {
                if (yearInput && typeof yearInput.reportValidity === 'function') yearInput.reportValidity();
                return;
            }
            var firstDate = new Date(Date.UTC(year, month - 1, 1)).toISOString().slice(0, 10);
            var lastDate = new Date(Date.UTC(year, month, 0)).toISOString().slice(0, 10);
            setHiddenValue(periodForm, 'from_date', firstDate);
            setHiddenValue(periodForm, 'to_date', lastDate);
            periodSelect.value = 'year';
            periodForm.requestSubmit();
        });
    }

    if (filterModal && filterForm) {
        filterModal.addEventListener('show.bs.modal', function () {
            var workerInput = filterForm.querySelector('input[name="worker_id"]');
            if (workerInput && workerFilter) workerInput.value = workerFilter.value;
        });
        var clearFiltersButton = filterForm.querySelector('[data-checador-clear-filters]');
        if (clearFiltersButton) {
            clearFiltersButton.addEventListener('click', function () {
                ['from_date', 'to_date', 'worker_id', 'capture_method', 'processing_status', 'device_id'].forEach(function (name) {
                    var input = filterForm.querySelector('[name="' + name + '"]');
                    if (input) input.value = '';
                });
                if (workerFilter) jQuery(workerFilter).val('').trigger('change');
                var searchInput = document.getElementById('dt_search');
                if (searchInput) searchInput.value = '';
                setHiddenValue(filterForm, 'period', 'today');
                filterForm.requestSubmit();
            });
        }
        filterForm.addEventListener('submit', function (event) {
            var workerInput = filterForm.querySelector('input[name="worker_id"]');
            if (workerInput && workerFilter) workerInput.value = workerFilter.value;
            var start = filterForm.querySelector('[name="from_date"]');
            var end = filterForm.querySelector('[name="to_date"]');
            if (start && end && start.value && end.value) setHiddenValue(filterForm, 'period', 'custom');
        });
    }

    [periodForm, filterForm, document.getElementById('punch-report-previous-period-form'), document.getElementById('punch-report-csv-form')]
        .filter(Boolean)
        .forEach(function (reportForm) {
            reportForm.addEventListener('submit', function (event) {
                submitReportNavigation(reportForm, event);
            });
        });

    var tableElement = document.getElementById('checador-punch-table');
    if (!tableElement) return;
    if (!window.jQuery || !jQuery.fn || !jQuery.fn.DataTable) {
        var libraryError = document.getElementById('punch-report-ajax-error');
        var tableWrapper = document.getElementById('punch-report-table-wrap');
        if (libraryError) {
            libraryError.textContent = 'La tabla no pudo inicializarse. Actualiza la página e inténtalo nuevamente.';
            libraryError.classList.remove('d-none');
        }
        if (tableWrapper) tableWrapper.classList.add('d-none');
        return;
    }

    var $tableElement = jQuery(tableElement);
    var form = document.getElementById('punch-report-filter-form');
    var errorElement = document.getElementById('punch-report-ajax-error');
    var tableWrap = document.getElementById('punch-report-table-wrap');
    var emptyState = document.getElementById('punch-report-empty-state');
    var searchField = document.getElementById('dt_search');
    var orderColumnField = document.getElementById('dt_order_column');
    var orderDirectionField = document.getElementById('dt_order_direction');
    var allowedOrderColumns = [1, 2, 3, 4, 5, 6];

    function findTableSearchInput(dataTable) {
        var container = dataTable.table().container();
        var scope = container && typeof container.querySelector === 'function'
            ? container
            : (tableWrap || document);
        return scope.querySelector('.dataTables_filter input, .dt-search input');
    }

    function escapeHtml(value) {
        return String(value == null ? '' : value).replace(/[&<>"']/g, function (character) {
            return {
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#39;'
            }[character];
        });
    }

    // Format stored UTC fields without Date parsing or browser-zone conversion.
    function utcTimestampParts(value) {
        var match = String(value == null ? '' : value).match(/^(\d{4}-\d{2}-\d{2})[ T](\d{2}):(\d{2})(?::\d{2})?(?: UTC)?$/);
        if (!match) return null;
        var hour = Number(match[2]);
        var minute = Number(match[3]);
        if (hour > 23 || minute > 59) return null;
        return { date: match[1], hour: hour, minute: match[3] };
    }

    function formatUtc12Hour(value) {
        var parts = utcTimestampParts(value);
        if (!parts) return value == null || value === '' ? 'No disponible' : String(value);
        var suffix = parts.hour < 12 ? 'am' : 'pm';
        var hour12 = parts.hour % 12 || 12;
        return parts.date + ' · ' + String(hour12).padStart(2, '0') + ':' + parts.minute + ' ' + suffix + ' UTC';
    }

    function formatUtcTime12Hour(value) {
        var parts = utcTimestampParts(value);
        if (!parts) return 'No disponible';
        var suffix = parts.hour < 12 ? 'am' : 'pm';
        var hour12 = parts.hour % 12 || 12;
        return String(hour12).padStart(2, '0') + ':' + parts.minute + ' ' + suffix;
    }

    function formatUtcDate(value) {
        var parts = utcTimestampParts(value);
        return parts ? parts.date : 'No disponible';
    }

    function rowLocalDate(row) {
        var local = row && row.local_capture || {};
        return escapeHtml(local.status === 'resolved' ? formatUtcDate(local.local_datetime) : 'No disponible');
    }

    function showRequestError() {
        if (errorElement) errorElement.classList.remove('d-none');
        if (tableWrap) tableWrap.classList.add('d-none');
        if (emptyState) emptyState.classList.add('d-none');
    }

    function showRequestSuccess() {
        if (errorElement) errorElement.classList.add('d-none');
        if (tableWrap) tableWrap.classList.remove('d-none');
    }

    function updateEmptyState(dataTable) {
        if (!emptyState || !tableWrap) return;
        var response = dataTable.ajax.json();
        var hasNoRows = response && Number(response.recordsTotal) === 0;
        emptyState.classList.toggle('d-none', !hasNoRows);
        tableWrap.classList.toggle('d-none', hasNoRows);
        if (!hasNoRows) return;
        var title = emptyState.querySelector('[data-empty-title]');
        var description = emptyState.querySelector('[data-empty-description]');
        if (title) title.textContent = 'Sin marcaciones en el periodo consultado';
        if (description) description.textContent = 'Prueba con otro periodo o ajusta los filtros.';
    }

    function updateCsvState(dataTable) {
        if (!form) return;
        var searchInput = findTableSearchInput(dataTable);
        if (searchField) {
            searchField.value = searchInput ? searchInput.value : dataTable.search();
        }
        var order = dataTable.order();
        if (order && order.length && allowedOrderColumns.indexOf(Number(order[0][0])) !== -1) {
            if (orderColumnField) orderColumnField.value = String(order[0][0]);
            if (orderDirectionField) orderDirectionField.value = order[0][1] === 'desc' ? 'desc' : 'asc';
        }
    }

    function setDetailText(id, value) {
        var element = document.getElementById(id);
        if (element) element.textContent = value == null || value === '' ? 'No disponible' : String(value);
    }

    function showDetail(row) {
        setDetailText('punch-detail-event-uuid', row.event_uuid);
        setDetailText('punch-detail-station', row.station);
        setDetailText('punch-detail-collaborator', row.collaborator);
        setDetailText('punch-detail-device', row.device);
        setDetailText('punch-detail-method', row.capture_method);
        setDetailText('punch-detail-source-time', row.source_timestamp_raw);
        setDetailText('punch-detail-source-zone', row.source_timezone_reported);
        setDetailText('punch-detail-occurred', row.ocurrido_at_utc
            ? formatUtc12Hour(row.ocurrido_at_utc)
            : 'Hora de marcación no determinada. La tabla muestra la fecha y hora de recepción.');
        setDetailText('punch-detail-received', row.recibido_at_utc_detail
            ? formatUtc12Hour(row.recibido_at_utc_detail)
            : 'No disponible');
        setDetailText('punch-detail-integrity', row.integrity || 'Integridad no verificada por Portal3');

        var statusElement = document.getElementById('punch-detail-status');
        if (statusElement) {
            statusElement.textContent = '';
            var badge = document.createElement('span');
            var solidClasses = {
                'text-bg-info': 'bg-info text-white',
                'text-bg-warning': 'bg-warning text-white',
                'text-bg-danger': 'bg-danger text-white',
                'text-bg-secondary': 'bg-secondary text-white'
            };
            badge.className = 'badge checador-status-badge rounded-pill fw-semibold d-inline-flex align-items-center gap-1 ' + (solidClasses[row.processing_status_class] || 'bg-secondary text-white');
            badge.textContent = row.processing_status || 'Estado no disponible';
            statusElement.appendChild(badge);
            if (row.processing_explanation) {
                var explanation = document.createElement('span');
                explanation.className = 'd-block small text-muted mt-1';
                explanation.textContent = row.processing_explanation;
                statusElement.appendChild(explanation);
            }
        }

        var modalElement = document.getElementById('checador-punch-detail-modal');
        if (modalElement && window.bootstrap && bootstrap.Modal) {
            bootstrap.Modal.getOrCreateInstance(modalElement).show();
        }
    }

    if (jQuery.fn.DataTable.isDataTable(tableElement)) {
        $tableElement.DataTable().destroy();
    }
    $tableElement.find('tbody').empty();

    // This page has one table; suppress DataTables' generic alert so the page
    // can present a Spanish, non-empty-state error instead.
    jQuery.fn.dataTable.ext.errMode = 'none';

    var initialColumn = Number(orderColumnField ? orderColumnField.value : 1);
    if (allowedOrderColumns.indexOf(initialColumn) === -1) initialColumn = 1;
    var initialDirection = orderDirectionField && orderDirectionField.value === 'desc' ? 'desc' : 'asc';

    var dataTable = $tableElement.DataTable({
        processing: false,
        serverSide: true,
        deferRender: true,
        autoWidth: false,
        stateSave: false,
        pageLength: 25,
        lengthMenu: [25, 50, 75, 100],
        order: [[initialColumn, initialDirection]],
        language: {
            url: '/assets/libs/datatables.net/js/es-ES.json',
            emptyTable: '',
            zeroRecords: 'No hay registros que coincidan con la búsqueda actual.'
        },
        ajax: {
            url: tableElement.dataset.endpoint,
            type: 'GET',
            data: function (request) {
                request.from_date = document.getElementById('from_date').value;
                request.to_date = document.getElementById('to_date').value;
                request.worker_id = workerFilter ? workerFilter.value : '';
                request.capture_method = document.getElementById('capture_method').value;
                request.processing_status = document.getElementById('processing_status').value;
                request.device_id = document.getElementById('device_id').value;
            },
            dataSrc: function (json) {
                if (!json || !Array.isArray(json.data)
                    || !Number.isInteger(json.draw)
                    || !Number.isInteger(json.recordsTotal)
                    || !Number.isInteger(json.recordsFiltered)) {
                    showRequestError();
                    return [];
                }
                showRequestSuccess();
                return json.data;
            },
            error: function () {
                showRequestError();
            }
        },
        columnDefs: [
            { orderable: false, searchable: false, targets: [0, 7] }
        ],
        columns: [
            {
                data: 'station',
                title: 'Estación',
                className: 'align-middle',
                render: function (value, type) { return type === 'display' ? escapeHtml(value) : value; }
            },
            {
                data: 'event_time_display',
                title: 'Fecha local de captura',
                className: 'align-middle',
                render: function (value, type) {
                    if (type !== 'display') return value;
                    return rowLocalDate(arguments[2]);
                }
            },
            {
                data: 'event_time_display',
                title: 'Hora local de captura',
                className: 'align-middle',
                render: function (value, type, row) {
                    if (type !== 'display') return value;
                    var local = row.local_capture || {};
                    var html = '<span>' + escapeHtml(local.status === 'resolved' ? formatUtcTime12Hour(local.local_datetime) : 'No disponible') + '</span>';
                    if (local.status === 'resolved') html += '<span class="d-block small text-muted">' + escapeHtml(local.timezone + ' ' + local.offset) + '</span>';
                    if (!row.occurrence_available) html += '<span class="d-block small text-muted">Hora de captura no determinada; consulta la recepción en el detalle.</span>';
                    return html;
                }
            },
            {
                data: 'collaborator',
                title: 'Colaborador',
                className: 'align-middle',
                render: function (value, type) { return type === 'display' ? escapeHtml(value) : value; }
            },
            {
                data: 'capture_method',
                title: 'Método de captura',
                className: 'align-middle',
                render: function (value, type) { return type === 'display' ? escapeHtml(value) : value; }
            },
            {
                data: 'device',
                title: 'Origen',
                className: 'align-middle',
                render: function (value, type) { return type === 'display' ? escapeHtml(value) : value; }
            },
            {
                data: null,
                title: 'Estado de la marcación',
                className: 'align-middle',
                render: function (value, type, row) {
                    if (type !== 'display') return row.processing_status;
                    var classes = ['text-bg-info', 'text-bg-warning', 'text-bg-danger', 'text-bg-secondary'];
                    var badgeClass = classes.indexOf(row.processing_status_class) !== -1
                        ? row.processing_status_class
                        : 'text-bg-secondary';
                    var labels = {entry:'Entrada', exit:'Salida', surplus:'Marcación adicional', unmatched:'Sin pareja', ambiguous:'Clasificación ambigua', pending:'Pendiente de clasificación', unavailable:'Clasificación no disponible'};
                    var classification = labels[row.j1_classification] || labels.unavailable;
                    var solidMap = {
                        'text-bg-info': 'bg-info text-white',
                        'text-bg-warning': 'bg-warning text-white',
                        'text-bg-danger': 'bg-danger text-white',
                        'text-bg-secondary': 'bg-secondary text-white'
                    };
                    return '<span class="badge checador-status-badge rounded-pill fw-semibold d-inline-flex align-items-center gap-1 ' + (solidMap[badgeClass] || 'bg-secondary text-white') + '">' + escapeHtml(row.processing_status) + '</span><span class="d-block small text-muted mt-1">' + escapeHtml(classification) + '</span>';
                }
            },
            {
                data: null,
                title: 'Acciones',
                orderable: false,
                searchable: false,
                className: 'table-actions-cell',
                render: function (value, type) {
                    if (type !== 'display') return '';
                    return '<div class="dropdown dropstart"><button type="button" class="btn p-0 border-0 bg-transparent text-body" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Acciones de la marcación"><i class="ti ti-dots-vertical fs-6" aria-hidden="true"></i></button>' +
                        '<div class="dropdown-menu"><button type="button" class="dropdown-item" data-checador-detail><i class="ti ti-eye me-1" aria-hidden="true"></i>Ver detalle</button></div></div>';
                }
            }
        ]
    });

    $tableElement.on('error.dt', function () {
        showRequestError();
        return false;
    });
    $tableElement.on('xhr.dt', function (event, settings, json) {
        if (json && Array.isArray(json.data)) showRequestSuccess();
        else showRequestError();
    });
    $tableElement.on('draw.dt', function () {
        updateEmptyState(dataTable);
    });
    $tableElement.on('order.dt', function () {
        updateCsvState(dataTable);
    });
    $tableElement.on('click', '[data-checador-detail]', function () {
        var row = dataTable.row(jQuery(this).closest('tr')).data();
        if (row) showDetail(row);
    });

    if (form) {
        // The report wrapper is part of this view and remains stable even if a
        // DataTables integration returns no API container for its generated UI.
        var searchEventRoot = tableWrap || dataTable.table().container() || document;
        searchEventRoot.addEventListener('input', function (event) {
            if (event.target && event.target.matches('.dataTables_filter input, .dt-search input')) {
                if (searchField) searchField.value = event.target.value;
            }
        });
        form.addEventListener('submit', function () {
            updateCsvState(dataTable);
        });
    }
});
