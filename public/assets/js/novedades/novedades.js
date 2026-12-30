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
    const fuentes = {
        notificaciones: { campo: 'notificaciones', intervalo: 5000 },
        novedades: { campo: 'avisos', intervalo: 15000 }
    };
    const consultas = {};
    const enCurso = {};
    const conocidos = {};
    const intervalos = [];
    const claveAlertaEntrada = 'portal3:alerta-pendientes:mostrada';
    let alVolver;
    let alAbrir;
    let temporizadorAlerta;

    return {
        listas: {}, cargando: true, errores: {}, errorLectura: '',
        toastVisible: false, toastTitulo: '', toastCantidad: 0, toastTipo: 'notificaciones', toastTimerKey: 0,
        filtro: 'pendientes', marcandoTodas: false,
        get pendientes() {
            return (this.listas.notificaciones?.pendientes ?? 0) + (this.listas.novedades?.pendientes ?? 0);
        },
        get total() {
            return (this.listas.notificaciones?.total ?? 0) + (this.listas.novedades?.total ?? 0);
        },
        get error() {
            return this.errorLectura || [this.errores.notificaciones, this.errores.novedades].filter(Boolean).join(' ');
        },
        mostrarAlerta(titulo, cantidad, tipo) {
            this.toastTitulo = titulo;
            this.toastCantidad = cantidad;
            this.toastTipo = tipo;
            this.toastTimerKey++;
            this.toastVisible = true;
            window.clearTimeout(temporizadorAlerta);
            temporizadorAlerta = window.setTimeout(() => this.cerrarAlerta(), 10000);
        },
        init() {
            alVolver = () => {
                if (!document.hidden) this.cargar();
            };
            alAbrir = () => {
                this.filtro = 'pendientes';
                this.cerrarAlerta();
                this.cargar();
            };
            document.addEventListener('visibilitychange', alVolver);
            this.$root.addEventListener('show.bs.dropdown', alAbrir);
            this.cargar();
            for (const [tipo, { intervalo }] of Object.entries(fuentes)) {
                intervalos.push(window.setInterval(() => {
                    if (!document.hidden && !enCurso[tipo]) this.actualizar(tipo);
                }, intervalo));
            }
        },
        destroy() {
            intervalos.forEach(intervalo => window.clearInterval(intervalo));
            window.clearTimeout(temporizadorAlerta);
            document.removeEventListener('visibilitychange', alVolver);
            this.$root.removeEventListener('show.bs.dropdown', alAbrir);
            for (const tipo of Object.keys(fuentes)) consultas[tipo]++;
        },
        cargar() {
            this.errorLectura = '';
            return Promise.all(Object.keys(fuentes).map(tipo => this.actualizar(tipo))).then(() => {
                if (Object.keys(fuentes).some(tipo => this.errores[tipo])) return;

                try {
                    if (window.sessionStorage.getItem(claveAlertaEntrada)) return;
                    window.sessionStorage.setItem(claveAlertaEntrada, '1');
                } catch {
                    return;
                }

                if (!this.pendientes) return;
                const notificacion = this.listas.notificaciones?.sinLeer?.[0];
                const novedad = this.listas.novedades?.sinLeer?.[0];
                const tipo = notificacion ? 'notificaciones' : 'novedades';
                const titulo = notificacion?.titulo || (novedad ? this.tituloNovedad(novedad) : 'Tienes avisos pendientes');
                this.mostrarAlerta(titulo, this.pendientes, tipo);
            });
        },
        async actualizar(tipo) {
            const { campo } = fuentes[tipo];
            const consulta = (consultas[tipo] || 0) + 1;
            consultas[tipo] = consulta;
            enCurso[tipo] = true;
            try {
                const { data } = await axios.get('/' + tipo + '/campana', { timeout: 8000 });
                if (consulta !== consultas[tipo]) return;
                const filas = data?.[campo];
                if (!Array.isArray(filas)) throw new Error('Respuesta de campana no válida.');

                const anteriores = conocidos[tipo];
                const nuevas = anteriores ? filas.filter(fila => fila.pendiente && !anteriores.has(fila.id)) : [];
                conocidos[tipo] = new Set([...new Set([...(anteriores || []), ...filas.map(fila => fila.id)])].slice(-100));
                this.listas[tipo] = {
                    todas: filas,
                    sinLeer: data[campo + '_pendientes'] ?? filas.filter(fila => fila.pendiente),
                    pendientes: Number(data.pendientes || 0),
                    total: Number(data.total ?? filas.length)
                };
                this.errores[tipo] = '';

                if (nuevas.length) {
                    const titulo = tipo === 'novedades' ? this.tituloNovedad(nuevas[0]) : nuevas[0].titulo;
                    this.mostrarAlerta(titulo, this.toastCantidad + nuevas.length, tipo);
                    this.$dispatch('avisos-nuevos', { tipo });
                }
            } catch {
                if (consulta === consultas[tipo]) this.errores[tipo] = 'No fue posible consultar ' + tipo + '.';
            } finally {
                if (consulta === consultas[tipo]) {
                    enCurso[tipo] = false;
                    this.cargando = !conocidos.notificaciones && !conocidos.novedades
                        && Boolean(enCurso.notificaciones || enCurso.novedades);
                }
            }
        },
        abrir(id) {
            const boton = this.$root.querySelector('[data-bs-toggle="dropdown"]');
            bootstrap.Dropdown.getOrCreateInstance(boton).hide();
            boton.focus();
            this.cerrarAlerta();
            this.$dispatch('abrir-novedad', { id });
        },
        abrirNotificacion(aviso) {
            const boton = this.$root.querySelector('[data-bs-toggle="dropdown"]');
            bootstrap.Dropdown.getOrCreateInstance(boton).hide();
            boton.focus();
            this.cerrarAlerta();
            this.$dispatch('abrir-notificacion', { notificacion: aviso });
        },
        cerrarAlerta() {
            window.clearTimeout(temporizadorAlerta);
            this.toastVisible = false;
            this.toastCantidad = 0;
        },
        mostrarNotificaciones() {
            this.cerrarAlerta();
            this.filtro = 'pendientes';
            const boton = this.$root.querySelector('[data-bs-toggle="dropdown"]');
            if (!boton?.getClientRects().length) {
                window.location.assign('/' + this.toastTipo + '?estado=pendiente');
                return;
            }
            bootstrap.Dropdown.getOrCreateInstance(boton).show();
            boton.focus();
        },
        elementosCampana() {
            const lista = this.filtro === 'pendientes' ? 'sinLeer' : 'todas';
            const elementos = [
                ...(this.listas.notificaciones?.[lista] ?? []).map(dato => ({
                    tipo: 'notificacion', id: dato.id, fecha: dato.fecha, titulo: dato.titulo,
                    resumen: this.resumenCampana(dato.mensaje), pendiente: dato.pendiente, dato
                })),
                ...(this.listas.novedades?.[lista] ?? []).map(dato => {
                    const secciones = dato.secciones || [];
                    const titulo = this.tituloNovedad(dato);
                    const resumen = secciones.map(seccion => {
                        const encabezado = encabezadoNovedad(seccion);
                        return encabezado.contexto || seccion.resumen || seccion.modulo || '';
                    }).filter(Boolean).join(' · ');
                    return { tipo: 'novedad', id: dato.id, fecha: dato.fecha, titulo, resumen, pendiente: dato.pendiente, dato };
                })
            ].sort((a, b) => new Date(String(b.fecha).replace(' ', 'T')) - new Date(String(a.fecha).replace(' ', 'T')));
            return elementos;
        },
        tituloNovedad(dato) {
            return (dato.secciones || []).map(seccion => encabezadoNovedad(seccion).titulo).filter(Boolean).join(' · ')
                || 'Novedad publicada';
        },
        resumenCampana(mensaje) {
            const lineas = String(mensaje || '').split(/\r?\n/u).map(linea => linea.trim()).filter(Boolean);
            const total = lineas.find(linea => /Pendientes vencidos/u.test(linea));
            const desglose = lineas.filter(linea => /(?:Actividades|Cursos):/u.test(linea));
            return total ? [total, ...desglose].join(' · ') : lineas.slice(-2).join(' · ');
        },
        async marcarTodas() {
            if (!this.pendientes || this.marcandoTodas) return;
            this.marcandoTodas = true;
            this.errorLectura = '';
            try {
                const [notificaciones, novedades] = await Promise.allSettled([
                    axios.post('/notificaciones/lectura-todas'),
                    axios.post('/novedades/lectura-todas')
                ]);
                if (notificaciones.status === 'fulfilled') this.$dispatch('notificacion-leida');
                if (novedades.status === 'fulfilled') this.$dispatch('novedad-leida');
                if (notificaciones.status === 'rejected' || novedades.status === 'rejected') {
                    this.errorLectura = 'No se pudieron marcar todas como leídas.';
                }
            } finally {
                this.marcandoTodas = false;
            }
        }
    };
}

function historialAvisos(tipo) {
    const esNovedad = tipo === 'novedades';
    const porPagina = 25;
    // Las fechas del servidor representan la hora de Ciudad de México.
    const reloj = new Intl.DateTimeFormat('sv-SE', {
        timeZone: 'America/Mexico_City', year: 'numeric', month: '2-digit', day: '2-digit',
        hour: '2-digit', minute: '2-digit', second: '2-digit'
    });
    const formatoHora = new Intl.DateTimeFormat('es-MX', { timeZone: 'UTC', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' });
    const formatoFecha = new Intl.DateTimeFormat('es-MX', { timeZone: 'UTC', day: 'numeric', month: 'short' });
    const formatoFechaAnterior = new Intl.DateTimeFormat('es-MX', { timeZone: 'UTC', dateStyle: 'medium' });
    const diaMs = 86400000;

    function marca(fecha) {
        const iso = String(fecha ?? '').match(/^\d{4}-\d{2}-\d{2}(?:[ T]\d{2}:\d{2}(?::\d{2})?)?/u)?.[0];
        return iso ? Date.parse(iso.replace(' ', 'T') + (iso.length > 10 ? 'Z' : '')) : NaN;
    }

    function periodo(dia, hoy) {
        if (dia > hoy) return 'Próximos';
        if (dia === hoy) return 'Hoy';
        if (dia === hoy - diaMs) return 'Ayer';
        const lunes = hoy - ((new Date(hoy).getUTCDay() + 6) % 7) * diaMs;
        if (dia >= lunes) return 'Esta semana';
        if (dia >= lunes - 7 * diaMs) return 'La semana pasada';
        if (dia >= Date.UTC(new Date(hoy).getUTCFullYear(), new Date(hoy).getUTCMonth(), 1)) return 'Este mes';
        return 'Más antiguas';
    }

    function presentar(dato) {
        if (esNovedad) {
            const secciones = dato.secciones || [];
            return {
                dato,
                titulo: secciones.map(parte => encabezadoNovedad(parte).titulo).filter(Boolean).join(' · ') || 'Novedad publicada',
                resumen: secciones.map(parte => parte.resumen).filter(Boolean).join(' · '),
                etiquetas: [...new Set(secciones.map(parte => [parte.modulo, parte.version].filter(Boolean).join(' · ')).filter(Boolean))],
                icono: 'ti-speakerphone'
            };
        }
        const fuente = {
            bitacora: 'Bitácora', prueba_bitacora: 'Bitácora · Prueba', calendario: 'Calendario SASISOPA',
            calendario_sgm: 'Calendario SGM', prueba_calendario: 'Calendario SASISOPA · Prueba',
            prueba_calendario_sgm: 'Calendario SGM · Prueba'
        }[dato.fuente];
        const lineas = String(dato.mensaje || '').split(/\r?\n/u).map(linea => linea.trim()).filter(Boolean);
        const datosAviso = lineas.filter(linea => /(?:Estación:|Pendientes vencidos:|Actividades:|Cursos:|Criterio)/u.test(linea));
        const calendario = String(dato.fuente || '').includes('calendario');
        return {
            dato, titulo: dato.titulo, resumen: (datosAviso.length ? datosAviso : lineas).join(' · '),
            etiquetas: fuente ? [fuente] : [],
            icono: calendario ? 'ti-calendar-event' : 'ti-clipboard-check'
        };
    }

    return {
        filas: [], cargando: true, error: '', consulta: 0,
        soloPendientes: true,
        busqueda: '', pendientes: 0, pagina: 1, hayMas: false, ahora: fechaActual(), intervalo: null,
        init() {
            this.cargar();
            this.intervalo = window.setInterval(() => {
                if (!document.hidden && !this.cargando) this.cargar();
            }, 30000);
            if (esNovedad) {
                const aviso = new URLSearchParams(window.location.search).get('aviso');
                if (aviso && /^[1-9]\d{0,19}$/.test(aviso)) {
                    this.$nextTick(() => this.$dispatch('abrir-novedad', { id: aviso }));
                }
            }
        },
        destroy() {
            window.clearInterval(this.intervalo);
            this.consulta++;
        },
        filtrar(soloPendientes) {
            if (this.soloPendientes === soloPendientes) return;
            this.soloPendientes = soloPendientes;
            this.buscar();
        },
        buscar() {
            if (esNovedad) this.cargar(1, true);
        },
        async cargar(pagina = this.pagina, mostrarCarga = false) {
            const consulta = ++this.consulta;
            if (mostrarCarga || pagina !== this.pagina) this.cargando = true;
            try {
                const { data } = await axios.get('/' + tipo + '/datos', esNovedad ? {
                    params: { pagina, por_pagina: porPagina, q: this.busqueda, estado: this.soloPendientes ? 'pendiente' : '' }
                } : {});
                if (consulta !== this.consulta) return;

                if (esNovedad && pagina > 1 && !data.avisos.length) {
                    const ultimaPagina = Math.max(1, Math.ceil(data.total / porPagina));
                    if (ultimaPagina < pagina) {
                        await this.cargar(ultimaPagina);
                        return;
                    }
                }

                this.filas = (esNovedad ? data.avisos : data.notificaciones).map(presentar);
                this.pendientes = Number(data.pendientes || 0);
                this.pagina = pagina;
                this.hayMas = Boolean(data.mas);
                this.ahora = fechaActual();
                this.error = '';
            } catch (error) {
                if (consulta === this.consulta) this.error = error.response?.data?.message || 'No fue posible consultar el historial.';
            } finally {
                if (consulta === this.consulta) this.cargando = false;
            }
        },
        get grupos() {
            const hoy = Math.floor(this.ahora / diaMs) * diaMs;
            const busqueda = this.busqueda.toLocaleLowerCase('es-MX');
            const grupos = new Map();

            for (const fila of this.filas) {
                const dato = fila.dato;
                if (this.soloPendientes && !dato.pendiente) continue;
                if (!esNovedad && busqueda) {
                    const texto = [dato.titulo, dato.mensaje, ...fila.etiquetas].join(' ');
                    if (!texto.toLocaleLowerCase('es-MX').includes(busqueda)) continue;
                }
                const fecha = marca(dato.fecha);
                const nombre = periodo(Math.floor(fecha / diaMs) * diaMs, hoy);
                if (!grupos.has(nombre)) grupos.set(nombre, []);
                grupos.get(nombre).push({
                    ...fila, id: dato.id, fecha: dato.fecha || '', pendiente: dato.pendiente,
                    hora: horaDeFila(fecha, nombre, this.ahora)
                });
            }
            return Array.from(grupos, ([nombre, elementos]) => ({ nombre, elementos }));
        },
        abrir(fila) {
            if (esNovedad) this.$dispatch('abrir-novedad', { id: fila.id });
            else this.$dispatch('abrir-notificacion', { notificacion: fila.dato });
        }
    };

    function fechaActual() {
        return marca(reloj.format(new Date()));
    }

    function horaDeFila(fecha, grupo, ahora) {
        if (!Number.isFinite(fecha)) return '';
        const hora = formatoHora.format(fecha);
        if (grupo === 'Hoy') {
            const minutos = Math.floor((ahora - fecha) / 60000);
            if (minutos < 0) return hora;
            if (minutos === 0) return 'Hace un momento';
            if (minutos < 60) return 'Hace ' + minutos + ' min';
            return 'Hace ' + Math.floor(minutos / 60) + ' h';
        }
        if (grupo === 'Ayer') return 'Ayer, ' + hora;
        const formato = new Date(fecha).getUTCFullYear() === new Date(ahora).getUTCFullYear() ? formatoFecha : formatoFechaAnterior;
        return formato.format(fecha) + ', ' + hora;
    }
}


function novedadesDetalle(administrativo = false) {
    return {
        novedad: null, notificacion: null, cargando: false, error: '', abierto: false, consulta: 0, lectura: null,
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
            this.notificacion = null;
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
        async abrirNotificacion(notificacion) {
            if (!notificacion || !notificacion.id) return;
            this.activador = document.activeElement;
            const consulta = ++this.consulta;
            this.notificacion = notificacion;
            this.novedad = null;
            this.error = '';
            this.cargando = false;
            this.lectura = null;
            bootstrap.Modal.getOrCreateInstance(this.$root).show();
            if (!notificacion.pendiente) return;
            try {
                await axios.post('/notificaciones/' + encodeURIComponent(notificacion.id) + '/lectura');
                if (consulta !== this.consulta) return;
                notificacion.pendiente = false;
                this.$dispatch('notificacion-leida');
            } catch (error) {
                if (consulta !== this.consulta) return;
                this.error = error.response?.data?.message || 'No se pudo registrar la lectura.';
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
