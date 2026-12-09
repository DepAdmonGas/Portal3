function crearCuentaRegresiva() {
    return {
        segundos: 0,
        intervalo: null,

        get texto() {
            const minutos = Math.floor(this.segundos / 60);
            const segundos = String(this.segundos % 60).padStart(2, '0');
            return this.segundos > 0 ? 'Reintentar en ' + minutos + ':' + segundos : '';
        },

        iniciar(segundos) {
            if (!Number.isSafeInteger(segundos) || segundos <= 0) return false;

            this.detener();
            const vence = Date.now() + segundos * 1000;
            const actualizar = () => {
                this.segundos = Math.max(0, Math.ceil((vence - Date.now()) / 1000));
                if (this.segundos === 0) this.detener();
            };
            actualizar();
            this.intervalo = window.setInterval(actualizar, 250);
            return true;
        },

        detener() {
            if (this.intervalo !== null) window.clearInterval(this.intervalo);
            this.intervalo = null;
            this.segundos = 0;
        }
    };
}
