function loginForm(esperaInicial = 0) {
    return {
        usuario: '',
        password: '',
        errors: { usuario: '', password: '' },
        message: '',
        loading: false,
        avanzando: false,
        mensajeAvance: '',
        espera: crearCuentaRegresiva(),

        init() {
            this.espera.iniciar(esperaInicial);
        },

        destroy() {
            this.espera.detener();
        },

        async login() {
            if (this.loading || this.avanzando || this.espera.segundos > 0) return;

            this.message = '';
            this.errors.usuario = this.usuario.trim() ? '' : 'El usuario es obligatorio.';
            this.errors.password = this.password.trim() ? '' : 'La contraseña es obligatoria.';
            if (this.errors.usuario || this.errors.password) return;

            this.loading = true;
            try {
                const { data } = await axios.post('/login/acceso', {
                    usuario: this.usuario.trim(),
                    password: this.password
                });

                if (data.type === 'success' || data.type === 'two_factor_required') {
                    const verificar = data.type === 'two_factor_required';
                    this.avanzando = true;
                    this.mensajeAvance = verificar ? 'Abriendo la verificación…' : 'Abriendo Portal3…';
                    this.password = '';
                    window.location.assign(verificar ? '/login/verificar' : '/home');
                    return;
                }

                this.espera.iniciar(data.next_request_after);
                this.message = data.message || 'No fue posible iniciar sesión.';
            } catch (error) {
                const respuesta = error.response;
                const enEspera = this.espera.iniciar(respuesta?.data?.retry_after ?? respuesta?.data?.next_request_after);
                this.message = enEspera && respuesta.status === 429
                    ? ''
                    : (respuesta?.data?.message || 'No fue posible iniciar sesión.');
            } finally {
                this.loading = false;
            }
        }
    };
}
