document.addEventListener('alpine:init', () => {
    Alpine.data('cuestionario', idTema => ({
        pregunta: { id: null, titulo: '' },
        nuevaRespuesta: { id_pregunta: '', titulo: '' },
        errores: [],
        guardando: false,
        marcandoRespuesta: false,

        abrirModalPregunta(id = null, titulo = '') {
            this.pregunta = { id, titulo };
            this.abrir('modalPregunta');
        },

        abrirModalRespuesta(id = '') {
            this.nuevaRespuesta = { id_pregunta: String(id), titulo: '' };
            this.abrir('modalRespuesta');
        },

        abrir(id) {
            this.errores = [];
            bootstrap.Modal.getOrCreateInstance(document.getElementById(id)).show();
        },

        limpiarError(campo) {
            this.errores = this.errores.filter(error => error !== campo);
        },

        async guardarPregunta() {
            const titulo = this.pregunta.titulo.trim();
            if (!titulo) {
                this.errores = ['pregunta'];
                this.notify('error', 'Ingresa el texto de la pregunta.');
                return;
            }

            if (this.pregunta.id) {
                await this.enviar('/cursos/preguntas/update', { id: this.pregunta.id, titulo });
            } else {
                await this.enviar('/cursos/preguntas/create', { id_tema: idTema, titulo });
            }
        },

        async guardarRespuesta() {
            const { id_pregunta } = this.nuevaRespuesta;
            const titulo = this.nuevaRespuesta.titulo.trim();
            this.errores = [];
            if (!id_pregunta) this.errores.push('pregunta');
            if (!titulo) this.errores.push('respuesta');
            if (this.errores.length) {
                this.notify('error', 'Selecciona la pregunta e ingresa la respuesta.');
                return;
            }
            await this.enviar('/cursos/respuestas/create', { id_pregunta, titulo });
        },

        async enviar(url, payload) {
            if (this.guardando) return;
            this.guardando = true;
            try {
                const { data } = await axios.post(url, payload);
                if (!data.success) throw new Error(data.message || 'No se pudo guardar.');
                this.notify('success', data.message);
                window.location.reload();
            } catch (error) {
                this.notify('error', error.response?.data?.message || error.message || 'No se pudo guardar.');
                this.guardando = false;
            }
        },

        async marcarRespuesta(evento, idPregunta) {
            if (this.marcandoRespuesta) return;
            const elegida = evento.currentTarget;
            const opciones = elegida.closest('fieldset').querySelectorAll('input[type="radio"]');
            this.marcandoRespuesta = true;
            try {
                const { data } = await axios.post('/cursos/respuestas/correcta', {
                    id_pregunta: idPregunta,
                    id_respuesta: Number(elegida.value)
                });
                if (!data.success) throw new Error(data.message || 'No se pudo marcar la respuesta correcta.');
                opciones.forEach(opcion => { opcion.defaultChecked = opcion === elegida; });
                this.notify('success', data.message);
            } catch (error) {
                opciones.forEach(opcion => { opcion.checked = opcion.defaultChecked; });
                this.notify('error', error.response?.data?.message || error.message || 'No se pudo marcar la respuesta correcta.');
            } finally {
                this.marcandoRespuesta = false;
            }
        }
    }));
});
