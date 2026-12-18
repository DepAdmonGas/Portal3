document.addEventListener('alpine:init', () => {

    Alpine.data('mantenimientoPreventivo', () => ({

        pdfUrl: '',
        descargaPdf: null,
        tiemposPreparacionPdf: {},

        modalBuscar: null,

        equipos: [],

        years: [],

        periodoTexto: '',
        filtrosAplicados: {
            equipo: '',
            equipoNombre: '',
            year: '',
            mes: ''
        },

        filtro: {
            equipo: '',
            year: '',
            mes: ''
        },

        modalDetalle: null,

         detalle: {
            folio: '',
            fechacreacion: '',
            horacreacion: '',
            nombre_equipo: '',
            evidencias: []
        },

        modalEvidencia: null,
        idMantenimiento: null,
        files: [],
        previewImages: [],
        evidencias: [],

        init() {

            const currentYear = new Date().getFullYear();
            window.mantenimientoPreventivo = this;
            this.filtrosAplicados.year = String(currentYear);
            this.actualizarPeriodo();

            const modalBuscarEl = this.$refs.ModalBuscar || document.getElementById('ModalBuscar');
            const modalDetalleEl = document.getElementById('ModalDetalle');
            const modalEvidenciaEl = document.getElementById('ModalEvidencia');
            this.modalBuscar = modalBuscarEl
                ? bootstrap.Modal.getOrCreateInstance(modalBuscarEl)
                : null;
            this.modalDetalle = modalDetalleEl
                ? bootstrap.Modal.getOrCreateInstance(modalDetalleEl)
                : null;
            this.modalEvidencia = modalEvidenciaEl
                ? bootstrap.Modal.getOrCreateInstance(modalEvidenciaEl)
                : null;

            // YEARS
            for (let i = 2020; i <= currentYear; i++) {
                this.years.push(i);
            }

            // PDF DEFAULT
            this.updatePdfUrl();

            // EQUIPOS
            if (modalBuscarEl) {
                this.getEquipos();
            }

        },

        // =====================================================
        // MODAL
        // =====================================================

        openBuscarModal() {
            if (!this.modalBuscar) return;
            this.limpiarBuscar();
            this.modalBuscar.show();
        },

        limpiarBuscar() {

            this.filtro = {
                equipo: '',
                year: '',
                mes: ''
            };

            $('#selectEquipo')
                .val(null)
                .trigger('change');
        },

        actualizarPeriodo() {
            const meses = [
                'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio',
                'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'
            ];
            const partes = [];
            const mes = Number(this.filtrosAplicados.mes);

            if (mes >= 1 && mes <= 12) {
                partes.push(meses[mes - 1]);
            }
            if (this.filtrosAplicados.year) {
                partes.push(this.filtrosAplicados.year);
            }
            if (this.filtrosAplicados.equipoNombre) {
                partes.push(this.filtrosAplicados.equipoNombre);
            }

            this.periodoTexto = partes.join(' · ');
        },

        // =====================================================
        // EQUIPOS
        // =====================================================

        async getEquipos() {

            try {

                const response = await fetch(
                    '/sasisopa/control-actividades-procesos/mantenimiento-preventivo/get'
                );

                this.equipos = await response.json();

                this.$nextTick(() => {

                    $('#selectEquipo').select2({
                        dropdownParent: $('#ModalBuscar'),
                        placeholder: 'Todos',
                        width: '100%'
                    });

                    $('#selectEquipo').on(
                        'change',
                        (e) => {
                            this.filtro.equipo = e.target.value;
                        }
                    );

                });

            } catch (error) {

                this.notify(
                    'error',
                    'Error al cargar equipos'
                );
            }
        },

        // =====================================================
        // BUSCAR
        // =====================================================

        async buscar() {
            const params = new URLSearchParams();
            if (this.filtro.equipo) {
                params.set('id_equipo', this.filtro.equipo);
            }

            if (this.filtro.year) {
                params.set('year', this.filtro.year);
            }

            if (this.filtro.mes) {
                params.set('mes', this.filtro.mes);
            }

            const query = params.toString();
            const url = '/sasisopa/control-actividades-procesos/mantenimiento-preventivo/datatable'
                + (query ? `?${query}` : '');

            const equipoSeleccionado = this.filtro.equipo
                ? this.equipos.find(equipo => String(equipo.id) === String(this.filtro.equipo))
                : null;
            const filtrosNuevos = {
                equipo: this.filtro.equipo || '',
                equipoNombre: equipoSeleccionado?.detalle || '',
                year: this.filtro.year || '',
                mes: this.filtro.mes || ''
            };

            table1
                .ajax
                .url(url)
                .load(() => {
                    this.filtrosAplicados = filtrosNuevos;
                    this.actualizarPeriodo();
                    this.updatePdfUrl();
                });

            this.modalBuscar?.hide();
        },

        // =====================================================
        // PDF
        // =====================================================

        updatePdfUrl() {
            const baseUrl = '/sasisopa/control-actividades-procesos/mantenimiento-preventivo/pdf';
            const params = new URLSearchParams();
            const { equipo, year, mes } = this.filtrosAplicados;

            if (equipo) params.set('equipo', equipo);
            if (year) params.set('year', year);
            if (mes) params.set('mes', mes);

            const query = params.toString();
            this.pdfUrl = baseUrl + (query ? `?${query}` : '');
        },

        formatoTiempoPdf(segundos) {
            const minutos = Math.floor(segundos / 60);
            return `${minutos}:${String(segundos % 60).padStart(2, '0')}`;
        },

        detalleDescargaPdf() {
            const { recibiendo, porcentaje, estimado, segundos } = this.descargaPdf;
            if (recibiendo) {
                return porcentaje === null ? '' : ` · Recibido: ${porcentaje}%`;
            }
            if (estimado === null) return '';

            const restante = estimado - segundos;
            return restante > 0
                ? ` · Tiempo restante aproximado: ${this.formatoTiempoPdf(restante)}`
                : ' · El servidor sigue preparando el reporte.';
        },

        async descargarReporte() {
            if (this.descargaPdf || !this.pdfUrl) return;

            const url = this.pdfUrl;
            const filas = typeof table1 !== 'undefined' ? table1?.ajax?.json()?.data : null;
            const filtrado = Boolean(new URL(url, window.location.href).search);
            const cantidad = Array.isArray(filas)
                ? (filtrado ? filas.filter(fila => Number(fila.estado) >= 1).length : filas.length)
                : null;
            const clave = `${url}|${cantidad}`;
            // Referencia local de preparación: 40 s para 2,284 registros de prueba.
            const estimado = this.tiemposPreparacionPdf[clave]
                ?? (cantidad === null ? null : Math.max(5, Math.ceil(cantidad * 40 / 2284 / 5) * 5));
            const inicio = performance.now();
            let preparacion = null;
            this.descargaPdf = { estimado, segundos: 0, recibiendo: false, porcentaje: null };
            const reloj = window.setInterval(() => {
                this.descargaPdf.segundos = Math.floor((performance.now() - inicio) / 1000);
            }, 1000);

            try {
                const archivo = await new Promise((resolve, reject) => {
                    const solicitud = new XMLHttpRequest();
                    solicitud.open('GET', url);
                    solicitud.responseType = 'blob';
                    solicitud.setRequestHeader('X-Portal3-Skip-Action-Loader', '1');
                    solicitud.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
                    solicitud.addEventListener('readystatechange', () => {
                        const tipo = solicitud.readyState === XMLHttpRequest.HEADERS_RECEIVED
                            ? solicitud.getResponseHeader('Content-Type') : null;
                        if (solicitud.status === 200 && tipo?.startsWith('application/pdf')) {
                            preparacion = Math.max(1, Math.ceil((performance.now() - inicio) / 1000));
                            this.descargaPdf.recibiendo = true;
                        }
                    });
                    solicitud.addEventListener('progress', evento => {
                        if (!this.descargaPdf.recibiendo) return;
                        if (evento.lengthComputable && evento.total > 0) {
                            this.descargaPdf.porcentaje = Math.min(100, Math.floor(evento.loaded / evento.total * 100));
                        }
                    });
                    solicitud.addEventListener('load', () => resolve(solicitud));
                    solicitud.addEventListener('error', () => reject(new Error('Se interrumpió la conexión al descargar el PDF.')));
                    solicitud.addEventListener('abort', () => reject(new Error('Se interrumpió la descarga del PDF.')));
                    solicitud.send();
                });
                if (archivo.status !== 200 || archivo.response?.type !== 'application/pdf' || !archivo.response.size) {
                    const error = await archivo.response?.text().then(JSON.parse).catch(() => null);
                    throw new Error(error?.message || 'No se pudo descargar el PDF de mantenimiento preventivo.');
                }

                this.tiemposPreparacionPdf[clave] = preparacion ?? Math.max(1, Math.ceil((performance.now() - inicio) / 1000));
                const objectUrl = URL.createObjectURL(archivo.response);
                const enlace = document.createElement('a');
                enlace.href = objectUrl;
                enlace.download = 'Reporte_Mantenimiento_Preventivo.pdf';
                enlace.hidden = true;
                document.body.appendChild(enlace);
                enlace.click();
                enlace.remove();
                window.setTimeout(() => URL.revokeObjectURL(objectUrl), 1000);
            } catch (error) {
                this.notify('error', error.message);
            } finally {
                window.clearInterval(reloj);
                this.descargaPdf = null;
            }
        },

        async openModalDetalle(row){

             if (!this.modalDetalle) return;

             try {
                const response = await fetch(
                    `/sasisopa/control-actividades-procesos/mantenimiento-preventivo/evidencias/${row.id}`
                );
                const json = await response.json();
                this.detalle = {
                    folio: row.folio ?? '',
                    fechacreacion: row.fechacreacion_larga ?? '',
                    horacreacion: row.horacreacion ?? '',
                    nombre_equipo: row.detalle ?? '',
                    evidencias: json.data ?? []
                };
                this.modalDetalle.show();
            } catch (e) {
                this.notify('error', 'Error al cargar evidencias');
            }
        },

        async evidencia(row){

            if (!this.modalEvidencia) return;

            this.idMantenimiento = row.id;

            this.files = [];
            this.previewImages = [];

            try{

                const response = await fetch(
                    `/sasisopa/control-actividades-procesos/mantenimiento-preventivo/evidencias/${row.id}`
                );

                const json = await response.json();

                this.evidencias = json.data ?? [];

                this.modalEvidencia.show();

            }catch(e){

                this.notify(
                    'error',
                    'Error al cargar evidencias'
                );
            }
        },

        handleFiles(event){

            const files = Array.from(event.target.files);

            files.forEach(file => {

                // VALIDAR SOLO IMAGENES
                if(!file.type.startsWith('image/')){

                    this.notify(
                        'error',
                        'Solo se permiten imágenes'
                    );

                    return;
                }

                this.files.push(file);

                this.previewImages.push(
                    URL.createObjectURL(file)
                );
            });
        },

        removePreview(index){

            this.files.splice(index,1);

            this.previewImages.splice(index,1);
        },

        async guardarEvidencias(){

        if(this.files.length <= 0){

            this.notify(
                'error',
                'Selecciona al menos una imagen'
            );

            return;
        }

        try{

            const formData = new FormData();

            formData.append(
                'id_mantenimiento',
                this.idMantenimiento
            );

            this.files.forEach(file => {

                formData.append(
                    'imagenes[]',
                    file
                );
            });

            const res = await this.createAction({

                url: '/sasisopa/control-actividades-procesos/mantenimiento-preventivo/evidencias/create',

                data: formData,

                isFile: true
            });

            if(res && res.success){

                // LIMPIAR INPUTS
                this.files = [];
                this.previewImages = [];

                // RECARGAR EVIDENCIAS
                const response = await fetch(

                    `/sasisopa/control-actividades-procesos/mantenimiento-preventivo/evidencias/${this.idMantenimiento}`
                );

                const json = await response.json();

                this.evidencias = json.data ?? [];

                // LIMPIAR INPUT FILE
                const input = document.querySelector(
                    '#ModalEvidencia input[type="file"]'
                );

                if(input){
                    input.value = '';
                }

            }else{

                this.notify(
                    'error',
                    res.message || 'Error al guardar'
                );
            }

        }catch(e){

            this.notify(
                'error',
                'Error al guardar evidencias'
            );
        }
    },


         async eliminarEvidencia(id,index){

        let name = 'evidencia';

            const res = await this.deleteAction({
                url: '/sasisopa/control-actividades-procesos/mantenimiento-preventivo/evidencias/delete',
                id,
                name
            });


            if(res.success){
                this.evidencias.splice(index,1);
            }
    },

    }));

});
