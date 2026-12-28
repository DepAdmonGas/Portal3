(function () {
    'use strict';

    var root = document.getElementById('checador-capabilities-page');
    if (!root || root.dataset.capViewMode !== 'directory') return;

    var baseUrl = root.dataset.capBaseUrl || window.location.pathname;
    var storageKey = 'portal3.checador.capabilities.ui.v1:' + baseUrl;

    function normalizeText(value) {
        return String(value || '')
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '')
            .toLowerCase()
            .trim();
    }

    function readState() {
        try {
            var parsed = JSON.parse(window.sessionStorage.getItem(storageKey) || 'null');
            return parsed && typeof parsed === 'object' ? parsed : {};
        } catch (_) {
            return {};
        }
    }

    function writeState(partial) {
        try {
            var next = Object.assign(readState(), partial);
            window.sessionStorage.setItem(storageKey, JSON.stringify(next));
        } catch (_) {
            // sessionStorage unavailable
        }
    }

    function init() {
        if (!window.jQuery || !jQuery.fn || !jQuery.fn.DataTable) return;

        var saved = readState();
        var langUrl = '/assets/libs/datatables.net/js/es-ES.json';

        var searchInput = document.getElementById('cap-users-search');
        var positionSelect = document.getElementById('cap-users-position-filter');
        var clearBtn = document.getElementById('cap-users-clear-btn');

        // Restore user filters BEFORE initializing DataTable
        if (searchInput && typeof saved.userSearch === 'string') {
            searchInput.value = saved.userSearch;
        }
        if (positionSelect && typeof saved.userPosition === 'string') {
            var hasOpt = Array.from(positionSelect.options).some(function (o) {
                return o.value === saved.userPosition;
            });
            if (hasOpt) positionSelect.value = saved.userPosition;
        }

        function syncClearButton() {
            if (!clearBtn) return;
            var hasFilter = (searchInput && searchInput.value.trim() !== '')
                || (positionSelect && positionSelect.value !== '');
            clearBtn.classList.toggle('d-none', !hasFilter);
        }
        syncClearButton();

        // Register accent- & case-insensitive custom filter scoped strictly to #cap-users-table
        if (!window.__portal3CapUsersFilterRegistered && jQuery.fn.dataTable && jQuery.fn.dataTable.ext && jQuery.fn.dataTable.ext.search) {
            window.__portal3CapUsersFilterRegistered = true;
            jQuery.fn.dataTable.ext.search.push(function (settings, _data, dataIndex) {
                if (!settings || !settings.nTable || settings.nTable.id !== 'cap-users-table') {
                    return true;
                }
                var rowNode = settings.aoData && settings.aoData[dataIndex] ? settings.aoData[dataIndex].nTr : null;
                if (!rowNode) return true;

                var qInput = document.getElementById('cap-users-search');
                var pSelect = document.getElementById('cap-users-position-filter');
                var query = normalizeText(qInput ? qInput.value : '');
                var posFilter = pSelect ? pSelect.value : '';

                if (posFilter !== '') {
                    var rowPos = rowNode.getAttribute('data-user-position') || '';
                    if (rowPos !== posFilter) return false;
                }
                if (query !== '') {
                    var hay = normalizeText(
                        (rowNode.getAttribute('data-user-search') || '') + ' ' + (rowNode.getAttribute('data-user-position') || '')
                    );
                    if (hay.indexOf(query) === -1) return false;
                }
                return true;
            });
        }

        var tables = {};

        var posTableEl = document.getElementById('cap-positions-table');
        if (posTableEl && !jQuery.fn.DataTable.isDataTable(posTableEl)) {
            var posLen = [10, 25, 50, 100].indexOf(Number(saved.positionLength)) !== -1 ? Number(saved.positionLength) : 10;
            tables.positions = jQuery(posTableEl).DataTable({
                processing: false,
                serverSide: false,
                deferRender: true,
                autoWidth: false,
                stateSave: false,
                pageLength: posLen,
                lengthMenu: [10, 25, 50, 100],
                order: [[0, 'asc']],
                language: { url: langUrl },
                columnDefs: [{ targets: [2], orderable: false, searchable: false }]
            });
            if (Number.isInteger(saved.positionPage) && saved.positionPage > 0) {
                var posInfo = tables.positions.page.info();
                if (saved.positionPage < posInfo.pages) {
                    tables.positions.page(saved.positionPage).draw('page');
                }
            }
            jQuery(posTableEl).on('page.dt length.dt', function () {
                var info = tables.positions.page.info();
                writeState({ positionPage: info.page, positionLength: info.length });
            });
        }

        var usersTableEl = document.getElementById('cap-users-table');
        if (usersTableEl && !jQuery.fn.DataTable.isDataTable(usersTableEl)) {
            var userLen = [10, 25, 50, 100].indexOf(Number(saved.userLength)) !== -1 ? Number(saved.userLength) : 10;
            tables.users = jQuery(usersTableEl).DataTable({
                processing: false,
                serverSide: false,
                deferRender: true,
                autoWidth: false,
                stateSave: false,
                pageLength: userLen,
                lengthMenu: [10, 25, 50, 100],
                order: [[0, 'asc']],
                dom: 'lrtip',
                language: {
                    url: langUrl,
                    zeroRecords: 'No se encontraron usuarios que coincidan con la búsqueda.'
                },
                columnDefs: [{ targets: [2], orderable: false, searchable: false }]
            });
            if (Number.isInteger(saved.userPage) && saved.userPage > 0) {
                var userInfo = tables.users.page.info();
                if (saved.userPage < userInfo.pages) {
                    tables.users.page(saved.userPage).draw('page');
                }
            }
            jQuery(usersTableEl).on('page.dt length.dt', function () {
                var info = tables.users.page.info();
                writeState({ userPage: info.page, userLength: info.length });
            });
        }

        var histTableEl = document.getElementById('cap-history-table');
        if (histTableEl && !jQuery.fn.DataTable.isDataTable(histTableEl)) {
            var histLen = [10, 25, 50, 100].indexOf(Number(saved.historyLength)) !== -1 ? Number(saved.historyLength) : 10;
            tables.history = jQuery(histTableEl).DataTable({
                processing: false,
                serverSide: false,
                deferRender: true,
                autoWidth: false,
                stateSave: false,
                pageLength: histLen,
                lengthMenu: [10, 25, 50, 100],
                order: [[0, 'desc']],
                language: { url: langUrl }
            });
            if (Number.isInteger(saved.historyPage) && saved.historyPage > 0) {
                var histInfo = tables.history.page.info();
                if (saved.historyPage < histInfo.pages) {
                    tables.history.page(saved.historyPage).draw('page');
                }
            }
            jQuery(histTableEl).on('page.dt length.dt', function () {
                var info = tables.history.page.info();
                writeState({ historyPage: info.page, historyLength: info.length });
            });
        }

        // Instant accent/case-insensitive search & position filter bindings
        if (searchInput && tables.users) {
            searchInput.addEventListener('input', function () {
                syncClearButton();
                writeState({ userSearch: searchInput.value, userPage: 0 });
                tables.users.draw();
            });
        }
        if (positionSelect && tables.users) {
            positionSelect.addEventListener('change', function () {
                syncClearButton();
                writeState({ userPosition: positionSelect.value, userPage: 0 });
                tables.users.draw();
            });
        }
        if (clearBtn && tables.users) {
            clearBtn.addEventListener('click', function () {
                if (searchInput) searchInput.value = '';
                if (positionSelect) positionSelect.value = '';
                syncClearButton();
                writeState({ userSearch: '', userPosition: '', userPage: 0 });
                tables.users.draw();
            });
        }

        // Persist active tab & adjust DataTables column widths on tab show
        var tabButtons = root.querySelectorAll('#checador-capabilities-tabs [data-cap-tab]');
        tabButtons.forEach(function (btn) {
            btn.addEventListener('shown.bs.tab', function () {
                var tabKey = btn.getAttribute('data-cap-tab') || 'positions';
                writeState({ tab: tabKey });
                if (tables[tabKey]) {
                    tables[tabKey].columns.adjust();
                }
            });
        });

        // Restore previously active tab
        if (saved.tab && saved.tab !== 'positions') {
            var targetBtn = root.querySelector('#checador-capabilities-tabs [data-cap-tab="' + saved.tab + '"]');
            if (targetBtn && window.bootstrap && bootstrap.Tab) {
                bootstrap.Tab.getOrCreateInstance(targetBtn).show();
            }
        }

        // Ensure current state is saved right before navigating to any detail link
        root.addEventListener('click', function (event) {
            var link = event.target && event.target.closest ? event.target.closest('[data-cap-detail-link]') : null;
            if (!link) return;
            var activeBtn = root.querySelector('#checador-capabilities-tabs .nav-link.active');
            var payload = {
                tab: activeBtn ? (activeBtn.getAttribute('data-cap-tab') || 'positions') : 'positions',
                userSearch: searchInput ? searchInput.value : '',
                userPosition: positionSelect ? positionSelect.value : ''
            };
            if (tables.users) {
                var uInfo = tables.users.page.info();
                payload.userPage = uInfo.page;
                payload.userLength = uInfo.length;
            }
            if (tables.positions) {
                var pInfo = tables.positions.page.info();
                payload.positionPage = pInfo.page;
                payload.positionLength = pInfo.length;
            }
            if (tables.history) {
                var hInfo = tables.history.page.info();
                payload.historyPage = hInfo.page;
                payload.historyLength = hInfo.length;
            }
            writeState(payload);
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init, { once: true });
    } else {
        init();
    }
}());
