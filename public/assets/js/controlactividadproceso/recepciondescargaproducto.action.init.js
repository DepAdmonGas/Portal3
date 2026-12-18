document.addEventListener('alpine:init', () => {

    Alpine.data('recepcionDescargaProducto', () => ({

        modalBuscar: null,

        years: [],

        filtros: {
            year: '',
            mes: ''
        },
        errors: {
        year: false
        },

        periodoTexto: '',

        modalDetalle: null,
        modalTrigger: null,
       detalle: {
            tanques: {
                items: [],
                merma: '0.00'
            },
            sellos: {
                sellos: [],
                nice: []
            }
        },

        pdfUrl: '/sasisopa/control-actividades-procesos/recepcion-descarga-producto/pdf?year=',

        init() {
            const currentYear = new Date().getFullYear();
            window.recepcionDescargaProducto = this;
            const modalBuscarEl = document.getElementById('ModalBuscar');
            const modalDetalleEl = document.getElementById('modalDetalle');
            this.modalBuscar = modalBuscarEl
                ? bootstrap.Modal.getOrCreateInstance(modalBuscarEl)
                : null;
            this.modalDetalle = modalDetalleEl
                ? bootstrap.Modal.getOrCreateInstance(modalDetalleEl)
                : null;
            if (modalDetalleEl) {
                modalDetalleEl.addEventListener('hide.bs.modal', () => {
                    if (modalDetalleEl.contains(document.activeElement)) {
                        document.activeElement.blur();
                    }
                });
                modalDetalleEl.addEventListener('hidden.bs.modal', () => {
                    const trigger = this.modalTrigger;
                    this.modalTrigger = null;
                    if (!(trigger instanceof HTMLElement) || !trigger.isConnected) return;

                    const addTemporaryTabIndex = !trigger.hasAttribute('tabindex');
                    if (addTemporaryTabIndex) trigger.setAttribute('tabindex', '-1');
                    trigger.focus({ preventScroll: true });
                    if (addTemporaryTabIndex) {
                        trigger.addEventListener('blur', () => trigger.removeAttribute('tabindex'), { once: true });
                    }
                });
            }
            this.pdfUrl = '/sasisopa/control-actividades-procesos/recepcion-descarga-producto/pdf?year=' + currentYear;
            this.actualizarPeriodo(currentYear, '');
            
            for (let i = 2020; i <= currentYear; i++) {
                this.years.push(i);
            }

        },

        openBuscarModal() {
            this.modalBuscar?.show();
        },

        validate() {
            Object.keys(this.errors).forEach(k => this.errors[k] = false);
            let valid = true;

            if (!this.filtros.year) {
            this.errors.year = true;
            valid = false;
            }

            return valid;
        },

        limpiar(){
             Object.keys(this.errors).forEach(k => this.errors[k] = false);
        },

        actualizarPeriodo(year, mes) {
            this.periodoTexto = mes
                ? `Registros de ${mes} ${year}`
                : `Registros de ${year}`;
        },

        buscar() {

            if (!this.validate()) {
                this.notify('error', 'Completa todos los campos obligatorios');
                return;
            }

               const url =
                    '/sasisopa/control-actividades-procesos/recepcion-descarga-producto/datatable'
                    + '?year=' + this.filtros.year
                    + '&mes=' + this.filtros.mes;

                table1
                    .ajax
                    .url(url)
                    .load();

                this.modalBuscar?.hide();

                this.pdfUrl = '/sasisopa/control-actividades-procesos/recepcion-descarga-producto/pdf?year=' + this.filtros.year + '&mes=' + this.filtros.mes;
            
        },

        openModal(data, trigger = null) {

            if (!this.modalDetalle) return;

            this.detalle = data;
            this.modalTrigger = trigger instanceof HTMLElement ? trigger : document.activeElement;
            this.modalDetalle.show();
            
        }

    }));

});
