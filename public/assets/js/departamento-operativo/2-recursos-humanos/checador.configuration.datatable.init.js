window.checadorConfigurationWorkspace = function () {
    return {
        activeSection: 'directory',
        rulesTab: 'policy',
        readersTab: 'devices',
        init: function () {
            const data = (this.$el && this.$el.dataset) || {};
            const initialReadersTab = data.readersInitialTab || 'devices';
            this.readersTab = initialReadersTab;
            const hash = (window.location.hash || '').toLowerCase();
            if (hash === '#reglas-asistencia' || hash === '#attendance-policy-v2' || hash === '#incidence-authorization-rules') {
                this.activeSection = 'rules'; this.rulesTab = 'policy';
            } else if (hash === '#puestos' || hash === '#people-positions') {
                this.activeSection = 'rules'; this.rulesTab = 'positions';
            } else if (hash === '#permisos-efectivos' || hash === '#m11-effective-permissions' || hash === '#m11-change-history') {
                this.activeSection = 'rules'; this.rulesTab = 'audit';
            } else if (hash === '#lectores-biometricos' || hash === '#m11-reader-link' || hash === '#m11-devices' || hash === '#m11-station-readers') {
                this.activeSection = 'readers'; this.readersTab = initialReadersTab;
            } else if (hash === '#pin-administrativo' && data.canOpenAdministrativePin === '1') {
                this.activeSection = 'readers'; this.readersTab = 'pin';
            } else if ((hash === '#compatibilidad-lector' || hash === '#reader-access') && data.canOpenLegacyReader === '1') {
                this.activeSection = 'readers'; this.readersTab = 'legacy';
            }
        },
        openSection: function (section, tab) {
            this.activeSection = section;
            if (section === 'rules' && tab) this.rulesTab = tab;
            if (section === 'readers' && tab) this.readersTab = tab;
            if (window.jQuery && window.jQuery.fn && window.jQuery.fn.dataTable
                && typeof window.jQuery.fn.dataTable.tables === 'function') {
                setTimeout(function () {
                    try {
                        window.jQuery.fn.dataTable.tables({ visible: true, api: true }).columns.adjust();
                    } catch (e) {}
                }, 80);
            }
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }
    };
};

document.addEventListener('DOMContentLoaded', function () {
    if (!window.jQuery || !jQuery.fn || !jQuery.fn.DataTable) return;

    document.querySelectorAll('[data-checador-configuration-datatable]').forEach(function (table) {
        if (jQuery.fn.DataTable.isDataTable(table)) return;

        const hasActions = table.tHead && table.tHead.rows.length > 0
            && table.tHead.rows[0].querySelector('th:last-child .ti-dots-vertical');

        jQuery(table).DataTable({
            autoWidth: false,
            pageLength: 25,
            lengthMenu: [25, 50, 75, 100],
            paging: true,
            searching: true,
            lengthChange: true,
            info: true,
            order: [[0, 'asc']],
            columnDefs: hasActions ? [{ orderable: false, searchable: false, targets: -1 }] : [],
            language: {
                url: '/assets/libs/datatables.net/js/es-ES.json'
            },
            drawCallback: function () {
                if (!window.bootstrap || !window.bootstrap.Dropdown) return;
                this.api().table().container().querySelectorAll('[data-bs-toggle="dropdown"]').forEach(function (button) {
                    window.bootstrap.Dropdown.getOrCreateInstance(button, {
                        popperConfig: function (defaultConfig) {
                            return Object.assign({}, defaultConfig || {}, { strategy: 'fixed' });
                        }
                    });
                });
            }
        });
    });
});
