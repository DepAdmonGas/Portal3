document.addEventListener('alpine:init', () => {
    Alpine.data('cursos', () => ({
        nuevoModulo: '',
        nuevoTema: { id_modulo: '', titulo: '', archivo: null },
        edicion: {
            id: null,
            titulo: '',
            modulo: '',
            categoria: '',
            archivo: '',
            archivoDisponible: false,
            archivoUrl: '',
            archivoNuevo: null,
            original: {}
        },
        errores: [],
        guardando: false,

        abrirModalModulo() {
            this.nuevoModulo = '';
            this.abrir('modalModulo');
        },

        abrirModalTema() {
            this.nuevoTema = { id_modulo: '', titulo: '', archivo: null };
            const input = document.getElementById('archivoNuevoTema');
            if (input) input.value = '';
            this.abrir('modalTema');
        },

        abrir(id) {
            this.errores = [];
            bootstrap.Modal.getOrCreateInstance(document.getElementById(id)).show();
        },

        limpiarError(campo) {
            this.errores = this.errores.filter(error => error !== campo);
        },

        validarArchivoPdf(archivo) {
            if (!archivo) return true;
            if (!/\.pdf$/i.test(archivo.name) || archivo.size > 10 * 1024 * 1024) {
                this.notify('error', 'Selecciona un archivo PDF de hasta 10 MB.');
                return false;
            }
            return true;
        },

        editarCurso(evento) {
            const boton = evento.target.closest('[data-editar-curso]');
            if (!boton) return;
            const fila = $('#table-cursos').DataTable().row(boton.closest('tr')).data();
            if (!fila) return;
            const original = {
                titulo: fila.titulo ?? '',
                modulo: fila.modulo ?? '',
                categoria: fila.categoria ?? '',
                archivo: fila.archivo ?? ''
            };
            this.edicion = {
                id: Number(fila.id),
                ...original,
                archivoDisponible: fila.archivo_disponible === true,
                archivoUrl: fila.archivo_url ?? '',
                archivoNuevo: null,
                original
            };
            const input = document.getElementById('archivoEditarTema');
            if (input) input.value = '';
            this.abrir('modalEditarCurso');
        },

        async guardarModulo() {
            const titulo = this.nuevoModulo.trim();
            if (!titulo) {
                this.errores = ['modulo'];
                this.notify('error', 'Ingresa el nombre del módulo.');
                return;
            }
            await this.enviar('/cursos/modulos/create', { titulo }, 'modalModulo', true);
        },

        async guardarTema() {
            const titulo = this.nuevoTema.titulo.trim();
            this.errores = [];
            if (!this.nuevoTema.id_modulo) this.errores.push('modulo');
            if (!titulo) this.errores.push('titulo');
            if (this.errores.length) {
                this.notify('error', 'Completa el módulo y el nombre del tema.');
                return;
            }
            if (!this.validarArchivoPdf(this.nuevoTema.archivo)) return;
            const payload = new FormData();
            payload.append('id_modulo', this.nuevoTema.id_modulo);
            payload.append('titulo', titulo);
            if (this.nuevoTema.archivo) payload.append('archivo', this.nuevoTema.archivo);
            await this.enviar('/cursos/temas/create', payload, 'modalTema');
        },

        async guardarEdicion() {
            const { id, original } = this.edicion;
            const titulo = this.edicion.titulo.trim();
            const modulo = this.edicion.modulo.trim();
            const categoria = this.edicion.categoria.trim();
            this.errores = [];
            if (!titulo) this.errores.push('titulo');
            if (!modulo) this.errores.push('modulo');
            if (this.errores.length) {
                this.notify('error', 'Completa el nombre del tema y del módulo.');
                return;
            }
            if (!this.validarArchivoPdf(this.edicion.archivoNuevo)) return;
            const payload = new FormData();
            payload.append('titulo', titulo);
            payload.append('modulo', modulo);
            payload.append('categoria', categoria);
            payload.append('original', JSON.stringify(original));
            if (this.edicion.archivoNuevo) payload.append('archivo', this.edicion.archivoNuevo);
            await this.enviar('/sistemas/cursos/configuracion/tema/' + id, payload, 'modalEditarCurso', modulo !== original.modulo);
        },

        async enviar(url, payload, idModal, recargarVista = false) {
            if (this.guardando) return;
            this.guardando = true;
            try {
                const opciones = payload instanceof FormData
                    ? { headers: { 'Content-Type': 'multipart/form-data' } }
                    : {};
                const { data } = await axios.post(url, payload, opciones);
                if (!data.success) throw new Error(data.message || 'No se pudo guardar.');
                this.notify('success', data.message);
                if (recargarVista) {
                    window.location.reload();
                } else {
                    bootstrap.Modal.getInstance(document.getElementById(idModal))?.hide();
                    $('#table-cursos').DataTable().ajax.reload(null, false);
                }
            } catch (error) {
                if (error.response?.status === 409) $('#table-cursos').DataTable().ajax.reload(null, false);
                this.notify('error', error.response?.data?.message || error.message || 'No se pudo guardar.');
            } finally {
                this.guardando = false;
            }
        }
    }));
});
