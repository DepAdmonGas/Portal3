window.initChecadorAttendanceDataTable = function (root) {
    root = root || document;
    var tableElement = root.querySelector('#checador-daily-attendance-table');
    var pageContainer = root.querySelector('#container')
        || (root.closest ? root.closest('#container') : null)
        || root;
    if (!tableElement || !window.jQuery || !jQuery.fn || !jQuery.fn.DataTable) return false;

    var body = tableElement.tBodies && tableElement.tBodies[0];
    if (!body) return false;
    if (body.rows.length > 0 && body.rows[0].cells.length !== 9) {
        var resultsRoot = tableElement.closest
            ? tableElement.closest('[data-checador-attendance-results]')
            : null;
        var emptyStateRow = body.rows.length === 1
            && body.rows[0].cells.length === 1
            && body.rows[0].cells[0].colSpan === 9;
        var verifiedRosterFallback = resultsRoot
            && resultsRoot.dataset.attendanceRosterFallback === 'true';
        if (!emptyStateRow || !resultsRoot
            || (resultsRoot.dataset.attendanceState !== 'success' && !verifiedRosterFallback)) return false;
        body.removeChild(body.rows[0]);
    }
    if (jQuery.fn.DataTable.isDataTable(tableElement)) return true;

    var $table = jQuery(tableElement);
    var resultsScope = tableElement.closest ? tableElement.closest('[data-checador-attendance-results]') : null;
    var activeStatusFilter = 'all';
    var actionDropdownSelector = '[data-checador-attendance-actions]';
    var initializeActionDropdowns = function () {
        if (!window.bootstrap || !window.bootstrap.Dropdown) return;
        tableElement.querySelectorAll(actionDropdownSelector).forEach(function (trigger) {
            window.bootstrap.Dropdown.getOrCreateInstance(trigger, {
                popperConfig: { strategy: 'fixed' }
            });
        });
    };

    if (!window.__portal3DailyStatusFilterRegistered) {
        window.__portal3DailyStatusFilterRegistered = true;
        jQuery.fn.dataTable.ext.search.push(function (settings, _data, dataIndex) {
            var currentTable = settings && settings.nTable;
            if (!currentTable || currentTable.id !== 'checador-daily-attendance-table') return true;
            var filter = currentTable.dataset.activeStatusFilter || 'all';
            if (filter === 'all') return true;
            var rowMeta = settings.aoData && settings.aoData[dataIndex];
            var rowNode = rowMeta && rowMeta.nTr;
            if (!rowNode) return true;
            var flags = String(rowNode.dataset.dailyFilterFlags || '').split(/\s+/).filter(Boolean);
            return flags.indexOf(filter) !== -1;
        });
    }
    tableElement.dataset.activeStatusFilter = activeStatusFilter;

    $table.on('preDraw.dt.portal3AttendanceDropdown', function () {
        if (!window.bootstrap || !window.bootstrap.Dropdown) return;
        tableElement.querySelectorAll(actionDropdownSelector).forEach(function (trigger) {
            var dropdown = window.bootstrap.Dropdown.getInstance(trigger);
            if (dropdown) dropdown.dispose();
        });
    });
    $table.on('draw.dt.portal3AttendanceDropdown', initializeActionDropdowns);

    var dtApi = $table.DataTable({
        processing: false,
        serverSide: false,
        deferRender: true,
        autoWidth: false,
        stateSave: false,
        searching: true,
        lengthChange: true,
        paging: true,
        info: true,
        ordering: true,
        pageLength: 10,
        lengthMenu: [10, 25, 50, 100],
        order: [[0, 'asc']],
        columnDefs: [
            { orderable: false, searchable: false, targets: [8] }
        ],
        language: {
            url: '/assets/libs/datatables.net/js/es-ES.json',
            emptyTable: pageContainer && pageContainer.dataset.attendanceEmptyMessage
                ? pageContainer.dataset.attendanceEmptyMessage
                : 'No hay marcaciones observadas para esta consulta.',
            zeroRecords: 'No hay colaboradores que coincidan con los filtros aplicados.'
        }
    });

    if (resultsScope) {
        var filterButtons = Array.from(resultsScope.querySelectorAll('[data-daily-status-filter]'));
        filterButtons.forEach(function (button) {
            button.addEventListener('click', function () {
                activeStatusFilter = button.dataset.dailyStatusFilter || 'all';
                tableElement.dataset.activeStatusFilter = activeStatusFilter;
                filterButtons.forEach(function (item) {
                    var isActive = item === button;
                    item.classList.toggle('active', isActive);
                    item.setAttribute('aria-pressed', isActive ? 'true' : 'false');
                });
                dtApi.draw();
            });
        });
    }

    initializeActionDropdowns();
    return true;
};

document.addEventListener('DOMContentLoaded', function () {
    window.initChecadorAttendanceDataTable(document);
});
