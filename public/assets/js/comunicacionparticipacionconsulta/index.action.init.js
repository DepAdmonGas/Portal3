document.addEventListener('alpine:init', () => {
    Alpine.data('comunicacionParticipacionConsulta', () => ({

        mode: 'create',
        modalComunicacion: null,
        modalQuejas: null,
        modalEvidencia: null,
        modalDetalleComunicacion: null,

        idComunicacion: null,
        pdfUrl: '/sasisopa/comunicacion-participacion-consulta/pdf-registro-comunicacion',
        year: '',

        //----- Registro atencion
        comie: {
        tema: '',
        detalle: '',
        tipo_comunicacion: '',
        material: '',
        dirigidoa: [],
        seguimiento: ''
        },

        errorscomie: {
        tema: false,
        detalle: false,
        tipo_comunicacion: false,
        material: false,
        dirigidoa: false,
        seguimiento: false
        },

        dirigidoaPayload() {
            const selected = this.comie.dirigidoa;
            const values = Array.isArray(selected)
                ? selected
                : (typeof selected === 'string' && selected.trim() !== ''
                    ? selected.split(',')
                    : []);

            return [...new Set(values
                .map(value => Number(value))
                .filter(value => Number.isInteger(value) && value > 0))];
        },

         puestos: [],

         evidencia: {
            id_comunicacion: null,
            tema: ''
        },

        evidencias: [],

        detalle: {
            id: null,
            fecha: '',
            tema: '',
            detalle: '',
            encargado_comunicacion: '',
            tipo_comunicacion: '',
            material: '',
            seguimiento: '',
            dirigidoa: '',
            puestos: [],
            url: '',
            asistencia_url: ''
        },

        //---- Quejas y sugerencias

        qs: {
        fecha: '',
        nombre: '',
        motivos: '',
        dirigido: '',
        contacto: '',
        nombre_puesto: '',
        efectos: '',
        solucion: '',
        plazo: '',
        confirmacion: ''
        },

        errorsqs: {
        fecha: false,
        nombre: false,
        motivos: false,
        dirigido: false,
        contacto: false,
        nombre_puesto: false,
        efectos: false,
        solucion: false,
        plazo: false,
        confirmacion: false
        },

        init(){

            window.comunicacionParticipacionConsulta = this;
            const modal = id => {
                const element = document.getElementById(id);
                return element ? bootstrap.Modal.getOrCreateInstance(element) : null;
            };
            this.modalComunicacion = modal('modalComunicacion');
            this.modalEvidencia = modal('modalEvidencia');
            this.modalQuejas = modal('modalQS');
            this.modalDetalleComunicacion = modal('modalDetalleComunicacion');

            if (this.modalComunicacion) this.bindModalSelect2({
                modalRef: 'modalComunicacion',
                selectRef: 'selectDirigidoa',
                model: 'comie.dirigidoa',
                namespace: 'comunicacionParticipacionConsulta',
                options: {
                    placeholder: 'Selecciona',
                    multiple: true,
                    closeOnSelect: false
                },
                onShown() {
                    if (!this.puestos.length) {
                        this.getPuestos();
                        return false;
                    }
                    return true;
                }
            });

            this.year = document.getElementById('container')?.dataset.year || '';
            this.actualizarPdfUrl();
            
        },

       //---- Comunicacion Interna y Externa

       validateComie(){

        Object.keys(this.errorscomie).forEach(k => {
            this.errorscomie[k] = false;
        });

        let valid = true;

        if (!this.comie.tema) {
            this.errorscomie.tema = true;
            valid = false;
        }

        if (!this.comie.detalle) {
            this.errorscomie.detalle = true;
            valid = false;
        }

        if (!this.comie.tipo_comunicacion) {
            this.errorscomie.tipo_comunicacion = true;
            valid = false;
        }

        if (!this.comie.material) {
            this.errorscomie.material = true;
            valid = false;
        }

        // Interna requiere dirigidoa
        if (
            this.comie.tipo_comunicacion === 'Interna' &&
            this.comie.dirigidoa.length === 0
        ) {

            this.errorscomie.dirigidoa = true;
            valid = false;
        }

        // Externa requiere seguimiento
        if (
            this.comie.tipo_comunicacion === 'Externa' &&
            !this.comie.seguimiento
        ) {

            this.errorscomie.seguimiento = true;
            valid = false;
        }

        return valid;
    },

       
        limpiarModalComunicacion(){

            this.comie = {
                tema: '',
                detalle: '',
                tipo_comunicacion: '',
                material: '',
                dirigidoa: [],
                seguimiento: ''
            };

            Object.keys(this.errorscomie).forEach(key => {
                this.errorscomie[key] = false;
            });

            this.$nextTick(() => {
                const select = this.$refs.selectDirigidoa;
                if (select && $(select).hasClass('select2-hidden-accessible')) {
                    $(select).val(null).trigger('change');
                }
            });
        },

       openModalComunicacion(){
            if (!this.modalComunicacion) return;
            this.mode = 'create';
            this.id = null;

            this.limpiarModalComunicacion();
            this.modalComunicacion.show();
       },

        async getPuestos() {

            try {

                const res = await axios.get(
                    '/puestos/get-puestos'
                );

                this.puestos = res.data;

                 this.$nextTick(() => {
                    const modal = this.$refs.modalComunicacion;
                    if (modal?.classList.contains('show')) {
                        this.initModalSelect2({
                            modalRef: 'modalComunicacion',
                            selectRef: 'selectDirigidoa',
                            model: 'comie.dirigidoa',
                            namespace: 'comunicacionParticipacionConsulta',
                            options: {
                                placeholder: 'Selecciona',
                                multiple: true,
                                closeOnSelect: false
                            }
                        });
                    }
                });

            } catch (e) {

                this.notify('error', 'Error al obtener puestos');
            }
        },

        tipoComunicacion() {

            const disabled =
                this.comie.tipo_comunicacion !== 'Interna';

            // bloquear/desbloquear select2
            const dirigidoa = $(this.$refs.selectDirigidoa);
            dirigidoa.prop('disabled', disabled);

            // refrescar select2
            dirigidoa.trigger('change.select2');

            // limpiar cuando NO sea interna
            if (disabled) {

                this.comie.dirigidoa = [];

                dirigidoa.val(null).trigger('change');
            } else {
                this.comie.seguimiento = '';
            }
        },

       async guardarComunicacion(){

        if (!this.validateComie()) {

            this.notify(
                'error',
                'Completa todos los campos obligatorios'
            );

            return;
        }

        try {

            const res = await this.createAction({

                url: '/sasisopa/comunicacion-participacion-consulta/create-registro-comunicacion',

                data: {
                    tema: this.comie.tema,
                    detalle: this.comie.detalle,
                    tipo_comunicacion: this.comie.tipo_comunicacion,
                    material: this.comie.material,
                    dirigidoa: this.dirigidoaPayload(),
                    seguimiento: this.comie.seguimiento
                },

                headers: {
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || ''
                },

                table: '#table-registro-comunicacion'
            });

            if (res.success) {

                this.limpiarModalComunicacion();
                this.modalComunicacion.hide();
            }

        } catch (e) {

            this.notify(
                'error',
                'Error al guardar'
            );
        }
    },

    async editarComunicacion(row) {
        if (!this.modalComunicacion) return;

        this.mode = 'edit';
        this.idComunicacion = row.id;

        await this.getPuestos();

        this.comie = {
            tema: row.tema ?? '',
            detalle: row.detalle ?? '',
            tipo_comunicacion: row.tipo_comunicacion ?? '',
            material: row.material ?? '',
            dirigidoa: row.dirigidoa
                ? row.dirigidoa.split(',')
                : [],
            seguimiento:
                row.seguimiento && row.seguimiento !== 'S/I'
                    ? row.seguimiento
                    : ''
        };

        this.modalComunicacion.show();
        this.$nextTick(() => this.tipoComunicacion());
    },

    async updateComunicacion() {

    if (!this.validateComie()) {

        this.notify(
            'error',
            'Completa todos los campos obligatorios'
        );

        return;
    }

    try {

        const res = await this.createAction({

            url: '/sasisopa/comunicacion-participacion-consulta/update-registro-comunicacion',

            data: {
                id: this.idComunicacion,
                tema: this.comie.tema,
                detalle: this.comie.detalle,
                tipo_comunicacion: this.comie.tipo_comunicacion,
                material: this.comie.material,
                dirigidoa: this.dirigidoaPayload(),
                seguimiento: this.comie.tipo_comunicacion === 'Externa'
                    ? this.comie.seguimiento
                    : ''
            },

            headers: {
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || ''
            },

            table: '#table-registro-comunicacion'
        });

        if (res.success) {

            this.modalComunicacion.hide();
            this.limpiarModalComunicacion();
        }

    } catch (e) {

        this.notify(
            'error',
            'Error al guardar'
        );
    }
},

    async eliminarComunicacion(id, name) {

        const res = await this.deleteAction({

            url: '/sasisopa/comunicacion-participacion-consulta/delete-registro-comunicacion',

            id: id,
            name: name,

            table: '#table-registro-comunicacion'
        });

    },

    //------------ Evidencia

    async openModalEvidencia(id, tema) {
        if (!this.modalEvidencia) return;

        this.evidencia.id_comunicacion = id;
        this.evidencia.tema = tema;

        this.modalEvidencia.show();

        await this.obtenerEvidencias();
    },

    async obtenerEvidencias() {

        try {

            const res = await axios.get(
                `/sasisopa/comunicacion-participacion-consulta/get-evidencias/${this.evidencia.id_comunicacion}`
            );

            this.evidencias = res.data;

        } catch (e) {

            this.notify(
                'error',
                'Error al obtener evidencias'
            );
        }
    },

    async guardarEvidencia() {

        const file =
            this.$refs?.fileEvidencia?.files?.[0] || null;

        if (!file) {

            this.notify(
                'error',
                'Selecciona una imagen'
            );

            return;
        }

        const formData = new FormData();

        formData.append(
            'id_comunicacion',
            this.evidencia.id_comunicacion
        );

        formData.append(
            'evidencia',
            file
        );

        try {

            const res = await this.createAction({

                url: '/sasisopa/comunicacion-participacion-consulta/create-evidencia',

                data: formData
            });

            if (res.success) {

                this.$refs.fileEvidencia.value = '';
                await this.obtenerEvidencias();
            }

        } catch (e) {

            this.notify(
                'error',
                'Error al guardar evidencia'
            );
        }
    },

    async eliminarEvidencia(id) {

         try {

            const res = await this.deleteAction({

                url: '/sasisopa/comunicacion-participacion-consulta/delete-evidencia',

                id: id,
                name: 'evidencia'
            });

            if (res.success) {

                await this.obtenerEvidencias();
            }

        } catch (e) {

            this.notify(
                'error',
                'Error al eliminar evidencia'
            );
        }
    },

    //----------------- Detalle

    formatFecha(fecha) {

    if (!fecha) {
        return 'S/I';
    }

    return new Date(fecha).toLocaleDateString('es-MX', {
        day: 'numeric',
        month: 'long',
        year: 'numeric'
    });
},

limpiarDetalle() {

    this.detalle = {
        id: null,
        fecha: '',
        tema: '',
        detalle: '',
        encargado_comunicacion: '',
        tipo_comunicacion: '',
        material: '',
        seguimiento: '',
        dirigidoa: '',
        puestos: [],
        url: '',
        asistencia_url: ''
    };
},

async openModalDetalle(id) {
    if (!this.modalDetalleComunicacion) return;

    try {

        const res = await axios.get(
            `/sasisopa/comunicacion-participacion-consulta/get-detalle-comunicacion/${id}`
        );

        if (!res.data.success) {

            this.notify(
                'error',
                res.data.message || 'No se pudo obtener el detalle'
            );

            return;
        }

        this.detalle = res.data.data;

        this.modalDetalleComunicacion.show();

    } catch (error) {

        this.notify(
            'error',
            'Error al obtener detalle'
        );
    }
},

    async descargarConLoader(event) {
        event.preventDefault();

        const link = event.currentTarget;
        const url = link?.href;
        if (!url || link.dataset.downloadBusy === '1') return;

        link.dataset.downloadBusy = '1';
        link.setAttribute('aria-busy', 'true');
        link.classList.add('disabled');
        window.loader?.show();

        try {
            const response = await fetch(url, { credentials: 'same-origin' });
            if (!response.ok) throw new Error(`HTTP ${response.status}`);

            const blob = await response.blob();
            const disposition = response.headers.get('Content-Disposition') || '';
            const encodedName = disposition.match(/filename\*=UTF-8''([^;]+)/i)?.[1];
            const plainName = disposition.match(/filename="?([^";]+)"?/i)?.[1];
            let filename = link.getAttribute('download') || plainName || 'descarga';
            if (encodedName) {
                try { filename = decodeURIComponent(encodedName); } catch (_) { filename = encodedName; }
            }

            const objectUrl = URL.createObjectURL(blob);
            const download = document.createElement('a');
            download.href = objectUrl;
            download.download = filename;
            document.body.appendChild(download);
            download.click();
            download.remove();
            window.setTimeout(() => URL.revokeObjectURL(objectUrl), 1000);
        } catch (error) {
            console.error('Error al descargar archivo de comunicación:', error);
            this.notify('error', 'No se pudo descargar el archivo. Intenta nuevamente.');
        } finally {
            link.dataset.downloadBusy = '0';
            link.removeAttribute('aria-busy');
            link.classList.remove('disabled');
            window.loader?.hide();
        }
    },

    //---------------- Filtro anual

        actualizarPdfUrl() {
            const base = '/sasisopa/comunicacion-participacion-consulta/pdf-registro-comunicacion';
            this.pdfUrl = this.year ? `${base}?year=${encodeURIComponent(this.year)}` : base;
        },

        filtrarPorAnio() {
            const base = '/sasisopa/comunicacion-participacion-consulta/datatable-registro-comunicacion';
            const url = this.year ? `${base}?year=${encodeURIComponent(this.year)}` : base;

            this.actualizarPdfUrl();
            if (typeof table1 !== 'undefined' && table1) {
                table1.ajax.url(url).load();
            }
        },


       //---- Quejas y Sugerenias

        openModalQS(){
            if (!this.modalQuejas) return;
            this.mode = 'create';
            this.id = null;

            this.limpiarQS();
            this.modalQuejas.show();
       },

       validateQS() {

            Object.keys(this.errorsqs).forEach(k => {
                this.errorsqs[k] = false;
            });

            let valid = true;

            if (!this.qs.fecha) {
                this.errorsqs.fecha = true;
                valid = false;
            }

            if (!this.qs.nombre) {
                this.errorsqs.nombre = true;
                valid = false;
            }

            if (!this.qs.motivos) {
                this.errorsqs.motivos = true;
                valid = false;
            }

            if (!this.qs.dirigido) {
                this.errorsqs.dirigido = true;
                valid = false;
            }

            if (!this.qs.contacto) {
                this.errorsqs.contacto = true;
                valid = false;
            }

            if (!this.qs.nombre_puesto) {
                this.errorsqs.nombre_puesto = true;
                valid = false;
            }

            if (!this.qs.efectos) {
                this.errorsqs.efectos = true;
                valid = false;
            }

            if (!this.qs.solucion) {
                this.errorsqs.solucion = true;
                valid = false;
            }

            if (!this.qs.plazo) {
                this.errorsqs.plazo = true;
                valid = false;
            }

            if (!this.qs.confirmacion) {
                this.errorsqs.confirmacion = true;
                valid = false;
            }

            return valid;
        },

        limpiarQS(){

            this.qs = {
                fecha: '',
                nombre: '',
                motivos: '',
                dirigido: '',
                contacto: '',
                nombre_puesto: '',
                efectos: '',
                solucion: '',
                plazo: '',
                confirmacion: ''
            };

            Object.keys(this.errorsqs)
                .forEach(key => this.errorsqs[key] = false);
        },

        async guardarQS(){

             if (!this.validateQS()) {
                this.notify('error', 'Completa todos los campos obligatorios');
                return;
            }

             try {

            const res = await this.createAction({
                url: '/sasisopa/comunicacion-participacion-consulta/create-quejas-sugerencias',
                data: {
                    fecha: this.qs.fecha,
                    nombre: this.qs.nombre,
                    motivos: this.qs.motivos,
                    dirigido: this.qs.dirigido,
                    contacto: this.qs.contacto,
                    nombre_puesto: this.qs.nombre_puesto,
                    efectos: this.qs.efectos,
                    solucion: this.qs.solucion,
                    plazo: this.qs.plazo,
                    confirmacion: this.qs.confirmacion
                },
                    table: '#table-quejas-sugerencia'
            });

           
              if (res.success) {
                    this.limpiarQS();
                    this.modalQuejas.hide();
             }  

        } catch (e) {

            this.notify(
                'error',
                'Error al guardar'
            );
        }

        },

        async eliminarQS(id, name) {

        const res = await this.deleteAction({
            url: '/sasisopa/comunicacion-participacion-consulta/delete-quejas-sugerencias',
            id: id,
            name: name,
            table: '#table-quejas-sugerencia'
        });
    }       

    }));
});
