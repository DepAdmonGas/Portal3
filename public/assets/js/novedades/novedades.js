function novedadesCambios(detalle) {
    return (detalle || '').split(/\r?\n/u)
        .map(linea => linea.replace(/^\s*(?:[•●–—]|[-*]\s+)\s*/u, '').trim())
        .filter(Boolean);
}

function novedadesResumenPropio(parte) {
    const primerCambio = novedadesCambios(parte.detalle)[0];
    return parte.resumen && parte.resumen !== primerCambio
        && !(parte.resumen.endsWith('…') && primerCambio?.startsWith(parte.resumen.slice(0, -1)));
}

function fechaNovedad(fecha) {
    if (!fecha) return '';
    const valor = new Date(fecha.replace(' ', 'T'));
    return Number.isNaN(valor.getTime()) ? '' : new Intl.DateTimeFormat('es-MX', {
        dateStyle: 'medium'
    }).format(valor);
}

function rutaPublicacionNovedades(id) {
    return '/sistemas/novedades/' + encodeURIComponent(id);
}

function encabezadoNovedad(seccion) {
    const tituloAutomatico = seccion.modulo_id === 0 ? 'Novedades de Portal3' : 'Actualización de ' + seccion.modulo;
    const tituloRecortado = seccion.titulo.endsWith('…') && tituloAutomatico.startsWith(seccion.titulo.slice(0, -1));
    if (seccion.titulo === tituloAutomatico || tituloRecortado) {
        const ruta = seccion.modulo.split(' · ');
        return { titulo: ruta.pop(), contexto: ruta.join(' · ') };
    }
    return { titulo: seccion.titulo, contexto: seccion.titulo === seccion.modulo ? '' : seccion.modulo };
}

function novedadesCampana() {
    return {
        avisos: [], pendientes: 0, cargando: false, error: '', consulta: 0,
        init() {
            this.$root.addEventListener('show.bs.dropdown', () => this.cargar());
            this.cargar();
        },
        async cargar() {
            const consulta = ++this.consulta;
            this.cargando = true;
            this.error = '';
            try {
                const { data } = await axios.get('/novedades/campana');
                if (consulta !== this.consulta) return;
                this.avisos = data.avisos;
                this.pendientes = data.pendientes;
            } catch (error) {
                if (consulta !== this.consulta) return;
                this.avisos = [];
                this.error = error.response?.data?.message || 'No fue posible consultar las novedades.';
            } finally {
                if (consulta === this.consulta) this.cargando = false;
            }
        },
        abrir(id) {
            const boton = this.$root.querySelector('[data-bs-toggle="dropdown"]');
            bootstrap.Dropdown.getOrCreateInstance(boton).hide();
            boton.focus();
            this.$dispatch('abrir-novedad', { id });
        }
    };
}

function novedadesDetalle(administrativo = false) {
    return {
        novedad: null, cargando: false, error: '', abierto: false, consulta: 0, lectura: null,
        init() {
            this.$root.addEventListener('shown.bs.modal', () => {
                this.abierto = true;
                this.confirmarLectura();
            });
            this.$root.addEventListener('hidden.bs.modal', () => {
                if (this.activador?.isConnected) this.activador.focus();
            });
            this.$root.addEventListener('hide.bs.modal', () => {
                this.abierto = false;
                this.consulta++;
            });
        },
        async abrir(id) {
            this.activador = document.activeElement;
            const consulta = ++this.consulta;
            this.novedad = null;
            this.error = '';
            this.cargando = true;
            this.lectura = null;
            bootstrap.Modal.getOrCreateInstance(this.$root).show();
            try {
                const url = administrativo ? rutaPublicacionNovedades(id) + '/detalle' : '/novedades/' + id;
                const { data } = await axios.get(url);
                if (consulta !== this.consulta) return;
                this.novedad = data.novedad;
                await this.$nextTick();
                if (consulta === this.consulta) this.confirmarLectura();
            } catch (error) {
                if (consulta === this.consulta) {
                    this.error = error.response?.data?.message || 'No fue posible abrir la novedad.';
                }
            } finally {
                if (consulta === this.consulta) this.cargando = false;
            }
        },
        async confirmarLectura() {
            if (administrativo || !this.abierto || !this.novedad || this.lectura === this.consulta) return;
            const consulta = this.consulta;
            this.lectura = consulta;
            try {
                await axios.post('/novedades/' + this.novedad.id + '/lectura');
                this.$dispatch('novedad-leida');
            } catch (error) {
                if (consulta !== this.consulta) return;
                if (error.response?.status === 404) this.novedad = null;
                this.error = error.response?.data?.message || 'No se pudo registrar la lectura.';
            }
        }
    };
}
