(function (window, document) {
    'use strict';

    var endpoint = '/departamento-operativo/recursos-humanos/checador/ajustes';
    var activeRequest = null;
    var requestSequence = 0;
    var lastRequest = null;

    function initializeTable() {
        var table = document.querySelector('[data-checador-adjustments]');
        if (table && window.jQuery && window.jQuery.fn && window.jQuery.fn.DataTable
            && !window.jQuery.fn.DataTable.isDataTable(table)) {
            window.jQuery(table).DataTable({
                pageLength: 25,
                lengthMenu: [25, 50, 75, 100],
                autoWidth: false,
                paging: false,
                searching: false,
                info: false,
                ordering: false,
                dom: 't',
                columnDefs: [{ targets: [5], orderable: false, searchable: false }],
                language: {
                    url: '/assets/libs/datatables.net/js/es-ES.json',
                    emptyTable: 'No hay ajustes en este resultado.',
                    info: 'Mostrando _START_ a _END_ de _TOTAL_ ajustes',
                    infoEmpty: 'Sin ajustes',
                    infoFiltered: '(filtrado de _MAX_ ajustes)',
                    lengthMenu: 'Mostrar _MENU_ ajustes',
                    loadingRecords: 'Cargando…',
                    processing: 'Procesando…',
                    search: 'Buscar en esta página:',
                    zeroRecords: 'No se encontraron ajustes',
                    paginate: { first: 'Primera', last: 'Última', next: 'Siguiente', previous: 'Anterior' },
                    aria: { sortAscending: ': ordenar ascendente', sortDescending: ': ordenar descendente' }
                }
            });
        }
    }

    function bindWorkerSelect(modal) {
        var $ = window.jQuery;
        if (!$ || !$.fn || !$.fn.select2 || !modal || modal.dataset.m07Select2Bound === '1') return;
        modal.dataset.m07Select2Bound = '1';
        function initialize() {
            modal.querySelectorAll('[data-m07-worker-select]').forEach(function (select) {
                var $select = $(select);
                if (!$select.hasClass('select2-hidden-accessible')) {
                    $select.select2({ width: '100%', language: 'es', minimumResultsForSearch: 0, dropdownParent: $(modal), placeholder: 'Todos', allowClear: true });
                }
                $select.css('width', '100%');
                $select.next('.select2-container').css('width', '100%');
            });
        }
        function destroy() {
            modal.querySelectorAll('[data-m07-worker-select]').forEach(function (select) {
                var $select = $(select);
                if ($select.hasClass('select2-hidden-accessible')) $select.select2('destroy');
            });
        }
        modal.addEventListener('shown.bs.modal', initialize);
        modal.addEventListener('hidden.bs.modal', destroy);
        if (modal.classList.contains('show')) initialize();
    }

    function bindDetailTabs() {
        if (document.documentElement.dataset.m07DetailTabsBound === '1') return;
        document.documentElement.dataset.m07DetailTabsBound = '1';
        document.addEventListener('click', function (event) {
            var action = event.target.closest('[data-adjustment-tab]');
            if (action) {
                var selector = action.getAttribute('data-bs-target');
                var targetTab = action.getAttribute('data-adjustment-tab');
                var modal = selector ? document.querySelector(selector) : null;
                if (!modal) return;
                modal.addEventListener('shown.bs.modal', function () {
                    var tab = modal.querySelector('[id$="-' + (targetTab === 'history' ? 'history-tab' : 'detail-tab') + '"]');
                    if (tab && window.bootstrap && window.bootstrap.Tab) window.bootstrap.Tab.getOrCreateInstance(tab).show();
                }, { once: true });
            }
        });
    }

    function bindStationNavigation() {
        var currentPath = window.location.pathname.replace(/\/$/, '');
        if (currentPath !== endpoint || document.documentElement.dataset.m07StationBound === '1') return;
        document.documentElement.dataset.m07StationBound = '1';
        var selectorApi = typeof ModuleStationSelector !== 'undefined' ? ModuleStationSelector : window.ModuleStationSelector;
        if (!selectorApi) return;
        selectorApi.init('checador', {
            customReload: function (instance) {
                window.location.assign(new URL(endpoint, window.location.origin).toString());
            }
        });
    }

    function validateDateRange(form) {
            var start = form.querySelector('[name="start_date"]');
            var end = form.querySelector('[name="end_date"]');
            if (!start || !end || !start.value || !end.value) return true;
            var startTime = Date.parse(start.value + 'T00:00:00Z');
            var endTime = Date.parse(end.value + 'T00:00:00Z');
            var days = Math.floor((endTime - startTime) / 86400000) + 1;
            if (!Number.isFinite(days) || days < 1 || days > 31) {
                end.setCustomValidity('El rango debe contener de 1 a 31 fechas laborales.');
                end.reportValidity();
                end.addEventListener('input', function clearRangeError() {
                    end.setCustomValidity('');
                    end.removeEventListener('input', clearRangeError);
                });
                return false;
            }
            end.setCustomValidity('');
            return true;
    }

    function queryUrl(formData) {
        var params = new URLSearchParams();
        ['workplace_id', 'worker_id', 'type', 'status', 'start_date', 'end_date', 'search', 'per_page', 'page'].forEach(function (key) {
            var value = formData.get(key);
            if (value !== null && String(value).trim() !== '') params.set(key, String(value).trim());
        });
        var query = params.toString();
        return endpoint + (query ? '?' + query : '');
    }

    function showError(message) {
        var root = document.querySelector('[data-m07-adjustments-workspace]');
        var alert = root && root.querySelector('[data-m07-ajax-error]');
        var text = alert && alert.querySelector('[data-m07-ajax-error-message]');
        if (!alert || !text) return;
        text.textContent = message || 'No fue posible actualizar la consulta. Tus resultados actuales se conservan.';
        alert.classList.remove('d-none');
    }

    function replaceWorkspace(html) {
        var parsed = new DOMParser().parseFromString(html, 'text/html');
        var next = parsed.querySelector('[data-m07-adjustments-workspace]');
        var current = document.querySelector('[data-m07-adjustments-workspace]');
        if (!next || !current) throw new Error('La respuesta no contiene la consulta de ajustes.');
        var table = current.querySelector('[data-checador-adjustments]');
        if (table && window.jQuery && window.jQuery.fn && window.jQuery.fn.DataTable
            && window.jQuery.fn.DataTable.isDataTable(table)) window.jQuery(table).DataTable().destroy();
        current.replaceWith(document.importNode(next, true));
        initializeTable();
        document.querySelectorAll('[data-m07-adjustment-search-modal]').forEach(bindWorkerSelect);
    }

    function setBusy(busy, form) {
        var root = document.querySelector('[data-m07-adjustments-workspace]');
        if (root) root.setAttribute('aria-busy', busy ? 'true' : 'false');
        if (form) {
            form.querySelectorAll('button[type="submit"], [data-m07-page-size]').forEach(function (control) {
                control.disabled = busy;
            });
        }
    }

    async function requestWorkspace(url, formData, historyMode, form, stateUrl) {
        lastRequest = { url: url, formData: formData, historyMode: historyMode, form: form, stateUrl: stateUrl };
        if (activeRequest) activeRequest.abort();
        var controller = new AbortController();
        activeRequest = controller;
        var sequence = ++requestSequence;
        setBusy(true, form);
        try {
            var response = await fetch(url, {
                method: formData ? 'POST' : 'GET',
                body: formData || undefined,
                credentials: 'same-origin',
                cache: 'no-store',
                headers: formData ? { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' } : { 'X-Requested-With': 'XMLHttpRequest' },
                signal: controller.signal
            });
            if (sequence !== requestSequence) return;
            var payload;
            if (formData) {
                payload = await response.json().catch(function () { return { success: false }; });
                if (sequence !== requestSequence) return;
                if (!response.ok || !payload.success || typeof payload.html !== 'string') throw new Error(payload.message || 'No fue posible actualizar la consulta.');
                var openModal = document.querySelector('#m07-adjustments-search-modal.show');
                if (openModal && window.bootstrap && window.bootstrap.Modal) {
                    await new Promise(function (resolve) {
                        openModal.addEventListener('hidden.bs.modal', resolve, { once: true });
                        window.bootstrap.Modal.getOrCreateInstance(openModal).hide();
                    });
                }
                replaceWorkspace(payload.html);
                if (historyMode === 'push') window.history.pushState({ adjustments: true }, '', stateUrl || url);
                else if (historyMode === 'replace') window.history.replaceState({ adjustments: true }, '', stateUrl || url);
            } else {
                var html = await response.text();
                if (sequence !== requestSequence) return;
                if (!response.ok) throw new Error('No fue posible recuperar los filtros guardados. Recarga la página e inténtalo de nuevo.');
                replaceWorkspace(html);
            }
        } catch (error) {
            if (error.name !== 'AbortError' && sequence === requestSequence) showError(error.message);
        } finally {
            if (sequence === requestSequence) {
                activeRequest = null;
                setBusy(false, form);
            }
        }
    }

    function bindAsyncNavigation() {
        if (document.documentElement.dataset.m07AjaxBound === '1') return;
        document.documentElement.dataset.m07AjaxBound = '1';
        document.addEventListener('submit', function (event) {
            var form = event.target;
            if (!form.matches('[data-m07-adjustment-filter-form], [data-m07-table-filter], .pagination form')) return;
            event.preventDefault();
            if (!validateDateRange(form)) return;
            var formData = new FormData(form);
            var url = queryUrl(formData);
            requestWorkspace(endpoint, formData, 'push', form, url);
        });
        document.addEventListener('click', function (event) {
            if (!event.target.closest('[data-m07-ajax-retry]') || !lastRequest) return;
            var retry = lastRequest;
            requestWorkspace(retry.url, retry.formData, retry.historyMode, retry.form, retry.stateUrl);
        });
        window.addEventListener('popstate', function () {
            if (window.location.pathname.replace(/\/$/, '') !== endpoint) return;
            requestWorkspace(window.location.pathname + window.location.search, null, 'none', null);
        });
    }

    function initialize() {
        initializeTable();
        var form = document.querySelector('[data-m07-table-filter]');
        var pageSize = form && form.querySelector('[data-m07-page-size]');
        if (pageSize && pageSize.dataset.m07Bound !== '1') {
            pageSize.dataset.m07Bound = '1';
            pageSize.addEventListener('change', function () { form.requestSubmit(); });
        }
        document.querySelectorAll('[data-m07-adjustment-search-modal]').forEach(bindWorkerSelect);
        bindDetailTabs();
        bindStationNavigation();
        bindAsyncNavigation();
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initialize, { once: true });
    else initialize();
})(window, document);
