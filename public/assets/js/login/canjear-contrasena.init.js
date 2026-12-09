function canjearContrasenaForm(esAsistida = false, esperaCanje = 0, esperaSolicitud = 0) {
    return {
        pasoRecuperacion: 3,
        usuario: '',
        codigo: '',
        password: '',
        confirmacion: '',
        errores: {},
        loading: false,
        completado: false,
        espera: crearCuentaRegresiva(),
        solicitud: crearCuentaRegresiva(),

        init() {
            this.espera.iniciar(esperaCanje);
            this.solicitud.iniciar(esperaSolicitud);
        },

        destroy() {
            this.espera.detener();
            this.solicitud.detener();
        },

        get fortalezaPassword() {
            const longitud = new TextEncoder().encode(this.password).length;
            const mayuscula = /[A-Z]/.test(this.password);
            const minuscula = /[a-z]/.test(this.password);
            const numero = /[0-9]/.test(this.password);
            const simbolo = /[!@#$%^&*()_+\-=\[\]{};:'",.<>/?|\x60~]/.test(this.password);
            const cumpleRequisitos = longitud >= 8 && longitud <= 128 && mayuscula && minuscula && numero && simbolo;

            let score = Math.min(30, longitud * 2);
            if (mayuscula) score += 15;
            if (minuscula) score += 15;
            if (numero) score += 15;
            if (simbolo) score += 25;

            const niveles = [
                [20, 'Muy débil', '#dc3545', 'text-danger'],
                [40, 'Débil', '#fd7e14', 'text-warning'],
                [60, 'Media', '#ffc107', 'text-warning'],
                [80, 'Fuerte', '#198754', 'text-success'],
                [100, 'Muy fuerte', '#20c997', 'text-success'],
            ];
            const [, label, color, textClass] = niveles.find(([maximo]) => score <= maximo);
            return { score, label, color, textClass, cumpleRequisitos };
        },

        validarCampos(datos) {
            this.errores = {};
            const camposVacios = Object.keys(datos).filter(campo => !datos[campo]);
            if (camposVacios.length) {
                for (const campo of camposVacios) this.errores[campo] = true;
                this.notificarError('Completa los campos obligatorios.');
                return false;
            }

            if (!esAsistida && new TextEncoder().encode(datos.usuario).length > 255) {
                this.errores.usuario = true;
                this.notificarError('Ingresa un nombre de usuario válido.');
            } else if (!/^[0-9a-f]{32}$/i.test(datos.codigo)) {
                this.errores.codigo = true;
                this.notificarError('Ingresa el código de recuperación de 32 caracteres.');
            } else if (datos.password !== datos.password_confirmacion) {
                this.errores.password_confirmacion = true;
                this.notificarError('La confirmación debe coincidir con la contraseña nueva.');
            } else {
                return true;
            }

            return false;
        },

        notificarError(mensaje) {
            const texto = document.createElement('span');
            texto.textContent = mensaje;
            Notify.error(texto.innerHTML);
            const primerCampo = Object.keys(this.errores).find(campo => this.errores[campo]);
            if (primerCampo) this.$nextTick(() => this.$refs[primerCampo]?.focus());
        },

        async canjearCodigo() {
            if (this.loading || this.completado || this.espera.segundos > 0) return;

            const datos = {
                ...(!esAsistida && { usuario: this.usuario.trim() }),
                codigo: this.codigo.trim(),
                password: this.password,
                password_confirmacion: this.confirmacion
            };
            if (!this.validarCampos(datos)) return;

            const meta = document.querySelector('meta[name="csrf-token"]');
            if (!meta?.content) {
                this.notificarError('Actualiza la página para iniciar una nueva sesión de seguridad.');
                return;
            }

            const errorCanje = 'No fue posible completar el canje. Inténtalo más tarde.';
            const ruta = esAsistida ? '/recuperacion-asistida' : '/recuperar-contrasena/restablecer';
            this.loading = true;
            try {
                const { data } = await axios.post(ruta, datos, {
                    headers: { 'X-CSRF-TOKEN': meta.content, Accept: 'application/json' }
                });

                if (data?.success !== true) {
                    this.notificarError(errorCanje);
                    return;
                }

                this.completado = true;
                this.codigo = '';
                this.password = '';
                this.confirmacion = '';
                window.location.assign('/login');
            } catch (error) {
                const respuesta = error.response;
                if (respuesta?.status === 419) {
                    const token = respuesta.data?.new_token;
                    if (typeof token === 'string' && /^[a-f0-9]{64}$/i.test(token)) {
                        meta.content = token;
                        this.notificarError('La sesión de seguridad se renovó. Pulsa Actualizar contraseña de nuevo.');
                    } else {
                        this.notificarError('La sesión de seguridad venció. Actualiza la página e inténtalo de nuevo.');
                    }
                    return;
                }

                const bloqueado = this.espera.iniciar(respuesta?.data?.retry_after ?? respuesta?.data?.next_request_after);
                if (bloqueado && respuesta.status === 429) return;

                if (respuesta?.status === 422) {
                    for (const campo of Object.keys(datos)) {
                        this.errores[campo] = Boolean(respuesta.data?.errors?.[campo]);
                    }
                }
                const mensaje = respuesta?.data?.message;
                this.notificarError(typeof mensaje === 'string' && mensaje ? mensaje : errorCanje);
            } finally {
                this.loading = false;
            }
        }
    };
}
