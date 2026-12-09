function verificarAccesoForm(recuperacion = {}) {
    return {
        codigo: '',
        respaldo: '',
        canales: (recuperacion.canales || []).filter(medio => medio.disponible),
        respaldoDisponible: recuperacion.respaldo === true,
        motivoMedios: recuperacion.motivo || '',
        canal: recuperacion.canal || '',
        autenticador: recuperacion.autenticador !== false,
        etapa: recuperacion.canal ? 'recuperar' : (recuperacion.autenticador === false ? 'metodos' : 'autenticador'),
        loading: false,
        enviando: false,
        caducado: false,
        esperaEnvio: crearCuentaRegresiva(),
        esperaVerificacion: crearCuentaRegresiva(),
        error: '',

        init() {
            this.esperaEnvio.iniciar(recuperacion.espera_envio);
            this.esperaVerificacion.iniciar(recuperacion.espera_verificacion);
            this.enfocarEtapa();
        },

        destroy() {
            this.esperaEnvio.detener();
            this.esperaVerificacion.detener();
        },

        get tieneMetodosAlternativos() {
            return this.respaldoDisponible || this.canales.length > 0;
        },

        get titulo() {
            switch (this.etapa) {
                case 'respaldo': return 'Código de respaldo';
                case 'metodos': return 'Métodos de verificación';
                case 'recuperar': return 'Confirma tu código';
                default: return 'Verificación en dos pasos';
            }
        },

        get instrucciones() {
            switch (this.etapa) {
                case 'respaldo':
                    return 'Escribe uno de los códigos de respaldo que guardaste al activar la verificación.';
                case 'metodos':
                    return this.tieneMetodosAlternativos
                        ? 'Elige cómo quieres verificar tu acceso.'
                        : 'Tu cuenta no tiene métodos alternativos disponibles.';
                case 'recuperar':
                    return this.canal === 'correo'
                        ? 'Ingresa los 6 dígitos que enviamos a tu correo verificado.'
                        : 'Ingresa los 6 dígitos que enviamos por Telegram.';
                default:
                    return 'Abre tu aplicación de autenticación e ingresa el código de 6 dígitos.';
            }
        },

        actualizarCodigo(event) {
            this.codigo = event.target.value.replace(/[^0-9]/g, '').slice(0, 6);
            event.target.value = this.codigo;
            this.error = '';
        },

        cambiarEtapa(etapa) {
            this.etapa = etapa;
            this.codigo = this.respaldo = this.error = '';
            this.enfocarEtapa();
        },

        enfocarEtapa() {
            this.$nextTick(() => {
                const campo = this.etapa === 'respaldo' ? this.$refs.respaldo : this.$refs.codigo;
                const objetivo = this.etapa === 'metodos'
                    ? Array.from(this.$refs.metodos?.querySelectorAll('button:not([disabled])') || [])
                        .find(boton => boton.getClientRects().length > 0)
                    : campo;
                (objetivo || this.$refs.titulo)?.focus();
            });
        },

        async solicitarCodigo(canal) {
            if (this.loading || this.caducado || this.esperaEnvio.segundos > 0 || !this.canales.some(medio => medio.id === canal)) return;
            const reenviando = this.etapa === 'recuperar';
            this.enviando = true;
            await this.enviar('/login/verificar/recuperar', { accion: 'enviar', canal }, (data) => {
                this.esperaEnvio.iniciar(data.next_request_after);
                this.canal = canal;
                this.cambiarEtapa('recuperar');
            });
            this.enviando = false;
            if (reenviando && this.error && !this.caducado) this.$nextTick(() => this.$refs.codigo.focus());
        },

        async verificar() {
            if (this.loading || this.caducado || this.esperaVerificacion.segundos > 0 || this.etapa === 'metodos') return;

            const usarRespaldo = this.etapa === 'respaldo';
            const input = usarRespaldo ? this.$refs.respaldo : this.$refs.codigo;
            const valor = usarRespaldo ? this.respaldo.trim() : this.codigo;
            const formato = usarRespaldo ? /^[A-Za-z0-9]{4}-?[A-Za-z0-9]{4}$/ : /^[0-9]{6}$/;
            if (!formato.test(valor)) {
                this.error = usarRespaldo ? 'Ingresa un código de respaldo válido.' : 'Ingresa los 6 dígitos de tu código.';
                input.focus();
                return;
            }

            const porCanal = this.etapa === 'recuperar';
            const url = porCanal ? '/login/verificar/recuperar' : '/login/verificar';
            await this.enviar(url, porCanal ? { accion: 'confirmar', codigo: valor } : { codigo: valor }, () => {
                this.codigo = this.respaldo = '';
                window.location.replace('/home');
            });
            if (this.error && !this.caducado) this.$nextTick(() => input.select());
        },

        async enviar(url, body, onSuccess) {
            const meta = document.querySelector('meta[name="csrf-token"]');
            this.error = '';
            this.loading = true;
            try {
                const { data } = await axios.post(url, body, {
                    headers: { 'X-CSRF-TOKEN': meta.content, Accept: 'application/json' }
                });
                if (data.success !== true) throw new Error();
                this.loading = false;
                onSuccess(data);
            } catch (error) {
                const respuesta = error.response;
                this.caducado = respuesta?.data?.type === 'two_factor_expired' || respuesta?.data?.caducado === true;
                if (respuesta?.status === 419 && respuesta.data?.new_token) {
                    meta.content = respuesta.data.new_token;
                }
                const espera = body.accion === 'enviar' ? this.esperaEnvio : this.esperaVerificacion;
                const bloqueado = espera.iniciar(respuesta?.data?.retry_after ?? respuesta?.data?.next_request_after);
                if (!(bloqueado && respuesta.status === 429 && !this.caducado)) {
                    this.error = respuesta?.data?.message || 'No fue posible verificar el código. Inténtalo de nuevo.';
                }
                this.loading = false;
            }
        }
    };
}
