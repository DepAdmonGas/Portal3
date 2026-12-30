function novedadesSistemas() {
    let recargar;
    return {
        modulos: {}, gruposModulos: {}, vista: null, seccion: null, indice: null, solicitud: '',
        borradorPendiente: null, listadoCargado: false,
        regresarAVista: false, modalAbierto: false, modalListo: false, cierrePendiente: false,
        ocupado: false, campoInvalido: '', errorEditor: '',
        error: '',

        init() {
            this.$refs.modal?.addEventListener('shown.bs.modal', () => {
                this.modalListo = true;
                if (this.cierrePendiente) this.cerrarModal();
                else this.initModalSelect2({
                    selectRef: 'modulo', modalRef: 'modal', wrapperRef: 'moduloWrapper', model: 'seccion.modulo_id',
                    options: { placeholder: 'Selecciona un módulo', language: 'es' },
                });
            });
            this.$watch('seccion?.modulo_id', () => {
                if (this.campoInvalido === 'modulo') this.campoInvalido = '';
            });
            this.$refs.modal?.addEventListener('hide.bs.modal', event => {
                if (this.ocupado) {
                    event.preventDefault();
                }
            });
            this.$refs.modal?.addEventListener('hidden.bs.modal', () => {
                this.modalAbierto = this.modalListo = this.cierrePendiente = false;
                this.destroyModalSelect2({ selectRef: 'modulo', wrapperRef: 'moduloWrapper' });
                this.seccion = null;
                this.indice = null;
                this.errorEditor = this.campoInvalido = '';
                this.$nextTick(() => {
                    if (this.regresarAVista) this.$refs.previewTitulo?.focus();
                    else if (this.activador?.isConnected) this.activador.focus();
                });
            });
            if (this.$root.dataset.publicacion) {
                const { publicacion, modulos, gruposModulos, mensaje } = JSON.parse(this.$root.dataset.publicacion);
                this.modulos = modulos;
                this.gruposModulos = gruposModulos;
                this.mostrarVista(publicacion);
                if (mensaje) this.notificar('success', mensaje);
                return;
            }
            if (this.$root.dataset.aviso) this.notificar('success', this.$root.dataset.aviso);
            recargar = novedadesTabla(this.$refs.tabla, {
                url: '/sistemas/novedades/datos',
                administrativa: true,
                recibir: datos => {
                    this.borradorPendiente = datos.borrador_pendiente;
                    this.listadoCargado = true;
                    this.error = '';
                },
                fallar: error => {
                    this.error = error.response?.data?.message || 'No fue posible consultar las publicaciones.';
                },
                abrir: fila => this.$dispatch('abrir-novedad-admin', { id: fila.id }),
                eliminar: fila => this.eliminarPublicacion(fila),
            });
        },

        get puedeAgregar() {
            return this.vista && !this.vista.publicado_en && this.vista.secciones.length < 12;
        },

        cargar() {
            recargar?.(true);
        },

        eliminarPublicacion(fila) {
            return this.eliminarNovedad(fila);
        },

        async eliminarNovedad(fila, parte = null) {
            if (this.ocupado || this.modalAbierto) return;
            this.ocupado = true;
            try {
                const ruta = rutaPublicacionNovedades(fila.id)
                    + (parte ? '/secciones/' + parte.modulo_id : '') + '/eliminar';
                const data = await this.deleteAction({
                    url: ruta, id: fila.id,
                    name: parte?.modulo || (fila.publicado_en ? 'Publicación #' : 'Borrador #') + fila.id,
                    data: { revision: fila.revision, volver_listado: Boolean(this.vista) },
                });
                if (!data?.success) return;
                if (this.vista && data.eliminada) {
                    window.location.replace('/sistemas/novedades');
                } else if (this.vista) {
                    this.mostrarVista(data.publicacion);
                } else {
                    this.cargar();
                }
            } finally {
                this.ocupado = false;
            }
        },

        async crear() {
            if (this.ocupado || this.borradorPendiente || !this.listadoCargado) return;
            this.ocupado = true;
            try {
                if (!this.solicitud) {
                    const bytes = window.crypto.getRandomValues(new Uint8Array(16));
                    const hex = Array.from(bytes, valor => valor.toString(16).padStart(2, '0')).join('');
                    this.solicitud = [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join('-');
                }
                await this.guardarSecciones([]);
            } finally {
                this.ocupado = false;
            }
        },

        mostrarVista(publicacion) {
            this.vista = publicacion;
        },

        editar(indice = null) {
            if (this.modalAbierto || !this.vista || (indice === null && !this.puedeAgregar)) return;
            this.activador = document.activeElement;
            this.indice = indice;
            const parte = indice === null ? null : this.vista.secciones[indice];
            const tituloAutomatico = Number(parte?.modulo_id) === 0 ? 'Novedades de Portal3' : 'Actualización de ' + parte?.modulo;
            this.seccion = {
                modulo_id: parte ? String(parte.modulo_id) : '',
                detalle: parte?.detalle || '',
                titulo: parte?.titulo === tituloAutomatico ? '' : (parte?.titulo || ''),
                resumen: parte && novedadesResumenPropio(parte) ? parte.resumen : '',
            };
            this.errorEditor = this.campoInvalido = '';
            this.regresarAVista = false;
            this.modalAbierto = true;
            this.$nextTick(() => bootstrap.Modal.getOrCreateInstance(this.$refs.modal, { backdrop: 'static' }).show());
        },

        cerrarModal() {
            if (this.modalListo) bootstrap.Modal.getInstance(this.$refs.modal).hide();
            else this.cierrePendiente = true;
        },

        notificar(tipo, mensaje) {
            const texto = document.createElement('span');
            texto.textContent = mensaje;
            Notify.show(tipo, texto.innerHTML);
        },

        notificarError(mensaje, campo = '') {
            this.campoInvalido = campo;
            this.errorEditor = mensaje;
            this.notificar('error', mensaje);
            if (campo) this.$nextTick(() => this.$refs[campo]?.focus());
        },

        moduloOcupado(id) {
            return this.vista?.secciones.some((parte, indice) => indice !== this.indice
                && String(parte.modulo_id) === id);
        },

        async guardar() {
            if (this.ocupado || !this.seccion) return;
            const { modulo_id, detalle } = this.seccion;
            if (!Object.hasOwn(this.modulos, modulo_id) || this.moduloOcupado(modulo_id)) {
                this.notificarError('Selecciona un módulo disponible.', 'modulo');
                return;
            }
            if (!novedadesCambios(detalle).length) {
                this.notificarError('Escribe al menos un cambio o corrección.', 'detalle');
                return;
            }

            const partes = [...(this.vista?.secciones || [])];
            partes[this.indice ?? partes.length] = { ...this.seccion };
            this.ocupado = true;
            this.errorEditor = this.campoInvalido = '';
            const guardado = this.vista.publicado_en
                ? await this.guardarSeccionPublicada()
                : await this.guardarSecciones(partes);
            this.ocupado = false;
            if (!guardado) return;

            this.regresarAVista = true;
            this.cerrarModal();
        },

        async guardarSecciones(secciones) {
            try {
                const { data } = await axios.post('/sistemas/novedades/borrador', {
                    id: this.vista?.id || 0,
                    revision: this.vista?.revision || 0,
                    solicitud: this.solicitud,
                    secciones,
                });
                if (!this.vista) {
                    window.location.assign(rutaPublicacionNovedades(data.publicacion.id));
                    return true;
                }
                this.mostrarVista(data.publicacion);
                this.notificar('success', 'Borrador guardado.');
                return true;
            } catch (error) {
                this.notificarError(error.response?.data?.message || 'No fue posible guardar el borrador.');
                return false;
            }
        },

        async guardarSeccionPublicada() {
            try {
                const ruta = rutaPublicacionNovedades(this.vista.id) + '/secciones/' + this.seccion.modulo_id + '/editar';
                const { data } = await axios.post(ruta, { revision: this.vista.revision, seccion: this.seccion });
                this.mostrarVista(data.publicacion);
                this.notificar('success', data.message);
                return true;
            } catch (error) {
                this.notificarError(error.response?.data?.message || 'No fue posible editar la sección.');
                return false;
            }
        },

        async publicar() {
            if (this.ocupado || !this.vista || this.vista.publicado_en || !this.vista.secciones.length) return;
            this.ocupado = true;
            try {
                await axios.post('/sistemas/novedades/' + this.vista.id + '/publicar', {
                    revision: this.vista.revision,
                });
                window.location.replace('/sistemas/novedades');
            } catch (error) {
                this.notificarError(error.response?.data?.message || 'No fue posible publicar la novedad.');
            } finally {
                this.ocupado = false;
            }
        },
    };
}
