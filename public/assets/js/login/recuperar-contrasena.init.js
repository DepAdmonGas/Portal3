function recuperarContrasenaForm() {
    return {
        usuario: '',
        usuarioInvalido: false,
        mensajeConfirmacion: '',
        loading: false,
        solicitudAceptada: false,

        get pasoRecuperacion() {
            return this.solicitudAceptada ? 2 : 1;
        },

        async solicitarCodigo() {
            if (this.loading || this.solicitudAceptada) return;

            const usuario = this.usuario.trim();
            this.usuarioInvalido = !usuario || new TextEncoder().encode(usuario).length > 255;
            if (this.usuarioInvalido) {
                Notify.error(usuario ? 'Ingresa un nombre de usuario válido.' : 'Completa los campos obligatorios.');
                this.$refs.usuario.focus();
                return;
            }

            const meta = document.querySelector('meta[name="csrf-token"]');
            if (!meta?.content) {
                Notify.error('Actualiza la página para iniciar una nueva sesión de seguridad.');
                return;
            }

            this.loading = true;
            const errorSolicitud = 'No fue posible registrar la solicitud. Inténtalo de nuevo.';
            try {
                const { data } = await axios.post('/recuperar-password', { usuario }, {
                    headers: { 'X-CSRF-TOKEN': meta.content, Accept: 'application/json' }
                });

                if (data?.success !== true || typeof data.message !== 'string') {
                    Notify.error(errorSolicitud);
                    return;
                }

                this.solicitudAceptada = true;
                this.mensajeConfirmacion = data.message;
                this.$nextTick(() => this.$refs.ingresarCodigo.focus());
            } catch (error) {
                const respuesta = error.response;
                if (respuesta?.status === 419) {
                    const token = respuesta.data?.new_token;
                    if (typeof token === 'string' && /^[a-f0-9]{64}$/i.test(token)) {
                        meta.content = token;
                        Notify.error('La sesión de seguridad se renovó. Pulsa Solicitar código de nuevo.');
                    } else {
                        Notify.error('La sesión de seguridad venció. Actualiza la página e inténtalo de nuevo.');
                    }
                } else {
                    this.usuarioInvalido = respuesta?.status === 422;
                    Notify.error(this.usuarioInvalido ? 'Ingresa un nombre de usuario válido.' : errorSolicitud);
                }
            } finally {
                this.loading = false;
                if (!this.solicitudAceptada) this.$nextTick(() => this.$refs.usuario.focus());
            }
        },

        nuevaSolicitud() {
            this.solicitudAceptada = false;
            this.mensajeConfirmacion = '';
            this.$nextTick(() => this.$refs.usuario.focus());
        }
    };
}
