function loginForm() {
    return {
        usuario: '',
        password: '',
        errors: { usuario: '', password: '' },
        message: '',
        loading: false,
        avanzando: false,
        mensajeAvance: '',

        async login() {
            if (this.loading || this.avanzando) return;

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

                this.message = data.message || 'No fue posible iniciar sesión.';
            } catch (error) {
                this.message = error.response?.data?.message || 'No fue posible iniciar sesión.';
            } finally {
                this.loading = false;
            }
        }
    };
}
