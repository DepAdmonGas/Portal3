document.addEventListener('alpine:init', () => {
    const camposMultiestacion = ['estaciones', 'departamentos_puestos', 'departamentos_localidades'];
    const formularioVacio = () => ({
        ...Object.fromEntries(camposMultiestacion.map(campo => [campo, { modo: 'sin-lista', ids: [] }])),
        modulo_key: '', tipo: 'stations_only', tipo_departamento: '', placeholder: 'Selecciona una estación',
        estaciones_soportadas: [], departamentos_soportados: [], allow_all: false,
        nombre: '', ruta: '', categoria_id: '', puestos_ids: [], usuarios_ids: [],
        etiqueta: '', icono: '', orden: 0, activo: true, obligatorio: false, modo: 'heredar',
    });
    const mismoId = (a, b) => String(a) === String(b);
    const lista = valores => Array.isArray(valores) ? valores.map(String) : [];
    const bandera = valor => Number(valor) === 1;

    Alpine.data('administracionConfiguracion', () => ({
        datos: {},
        ambito: '',
        id: '',
        usuario: '',
        formulario: formularioVacio(),
        tieneFormulario: false,
        existe: false,
        cargando: false,
        guardando: false,
        listo: false,
        error: '',
        errorFormulario: '',
        errores: {},
        seccion: '',
        permisos: {},

        init() {
            const { seccion, crear, editar, eliminar } = this.$root.dataset;
            this.seccion = seccion;
            this.permisos = { crear: bandera(crear), editar: bandera(editar), eliminar: bandera(eliminar) };
            this.ambito = this.$root.dataset.ambito || (seccion === 'multiestacion' ? 'puesto' : 'home');
            this.usuario = this.$root.dataset.usuario || '';
            this.$refs.modal.addEventListener('hidden.bs.modal', () => {
                (this.activador?.isConnected ? this.activador : this.$refs.ambito || this.$refs.nuevo)?.focus();
            });
            this.$refs.tabla?.addEventListener('click', evento => {
                const accion = evento.target.closest('[data-cfg-editar]');
                if (!accion) return;
                const fila = $(this.$refs.tabla).DataTable().row(accion.closest('tr')).data();
                const activador = accion.closest('.dropdown').querySelector('[data-bs-toggle="dropdown"]');
                if (!fila) return;
                if (this.seccion === 'sidebar' && this.ambito === 'usuario' && !this.usuario) {
                    window.location.assign('/configuracion/administracion/sidebar/usuarios/' + encodeURIComponent(fila.id));
                    return;
                }
                this.abrirRegistro(fila.id, activador);
            });
            if (this.ambito !== 'indice') this.cargar();
        },

        get endpoint() {
            return '/configuracion/administracion/' + this.seccion;
        },

        get opcionesSidebar() {
            if (this.ambito === 'usuario' && !this.usuario) return this.datos.usuarios || [];
            return (this.ambito === 'home' ? this.datos.home : this.datos.submodulos) || [];
        },

        get opcionesMultiestacion() {
            return (this.ambito === 'puesto' ? this.datos.puestos : this.datos.usuarios) || [];
        },

        get requiereUsuario() {
            return false;
        },

        get usuarioSeleccionado() {
            if (this.seccion !== 'sidebar' || this.ambito !== 'usuario' || !this.usuario) return '';
            return this.$root.dataset.usuarioNombre || '';
        },

        get opcionesDepartamentos() {
            if (this.formulario.tipo_departamento === 'puestos') return this.datos.puestos || [];
            if (this.formulario.tipo_departamento === 'localidades') return this.datos.localidades || [];
            return [];
        },

        get puedeGuardar() {
            if (!this.tieneFormulario) return false;
            if (this.seccion === 'sidebar' && this.ambito === 'usuario' && this.formulario.modo === 'heredar') {
                return this.existe && this.permisos.eliminar;
            }
            return this.existe ? this.permisos.editar : this.permisos.crear;
        },

        get puedeEditarFormulario() {
            return this.puedeGuardar || (this.seccion === 'sidebar' && this.ambito === 'usuario'
                && this.existe && (this.permisos.editar || this.permisos.eliminar));
        },

        get encabezadoElemento() {
            if (this.seccion === 'sidebar' && this.ambito === 'usuario' && !this.usuario) return 'Personal';
            if (this.seccion === 'selectores') return 'Módulo';
            if (this.seccion === 'multiestacion') return this.ambito === 'puesto' ? 'Puesto' : 'Usuario';
            return this.ambito === 'home' ? 'Entrada' : 'Submódulo';
        },

        get encabezadoGrupo() {
            if (this.seccion === 'sidebar' && this.ambito === 'usuario' && !this.usuario) return 'Puesto';
            if (this.seccion === 'selectores') return 'Tipo de selector';
            if (this.seccion === 'multiestacion') return 'No. Estaciones';
            return 'Grupo';
        },

        get encabezadoOrden() {
            if (this.seccion === 'multiestacion') return 'No. de Departamentos';
            return this.seccion === 'sidebar' ? 'Orden' : '—';
        },

        get tituloModal() {
            const verbo = this.puedeEditarFormulario ? (this.existe ? 'Editar' : 'Configurar') : 'Consultar';
            if (this.seccion === 'sidebar' && this.ambito === 'home') {
                return this.existe ? (this.puedeEditarFormulario ? 'Editar entrada de menú' : 'Consultar entrada de menú') : 'Nueva entrada de menú';
            }
            if (this.seccion === 'selectores' && !this.existe) return 'Nuevo selector';
            if (this.seccion === 'selectores') return verbo + ' selector';
            if (this.seccion === 'multiestacion') return verbo + ' multiestación';
            return verbo + (this.ambito === 'usuario' ? ' excepción de menú' : ' entrada de menú');
        },

        get contextoModal() {
            if (this.seccion === 'selectores') return this.id;
            if (this.seccion === 'multiestacion') {
                const titular = this.opcionesMultiestacion.find(fila => mismoId(fila.id, this.id));
                return titular ? (this.ambito === 'usuario' ? this.nombreUsuario(titular) : titular.nombre) : '';
            }
            const opcionesSidebar = Array.isArray(this.opcionesSidebar) ? this.opcionesSidebar : [];
            const entrada = opcionesSidebar.find(fila => mismoId(fila.id, this.id));
            const usuarios = Array.isArray(this.datos?.usuarios) ? this.datos.usuarios : [];
            const persona = this.ambito === 'usuario' ? usuarios.find(fila => mismoId(fila.id, this.usuario)) : null;
            return [entrada?.nombre, persona && this.nombreUsuario(persona)].filter(Boolean).join(' · ');
        },

        get filas() {
            let filas;
            if (this.seccion === 'sidebar') {
                if (this.ambito === 'usuario' && !this.usuario) {
                    filas = (this.datos.usuarios || []).map(persona => {
                        const cantidad = (this.datos.excepciones || []).filter(excepcion => mismoId(excepcion.id_usuario, persona.id)).length;
                        return this.crearFila(persona.id, persona.nombre, persona.puesto?.tipo_puesto || 'Sin puesto', '',
                            cantidad ? 'Con excepciones' : 'Sin excepciones', true, 'ti-settings', 'Configurar');
                    });
                    return filas;
                }
                filas = this.opcionesSidebar.map(entrada => this.filaSidebar(entrada));
            } else if (this.seccion === 'multiestacion') {
                const esPuesto = this.ambito === 'puesto';
                const registros = esPuesto ? this.datos.porPuesto : this.datos.porUsuario;
                const porId = new Map((registros || []).map(fila => [String(esPuesto ? fila.id_puesto : fila.id_usuario), fila]));
                filas = this.opcionesMultiestacion.map(titular => {
                    const regla = porId.get(String(titular.id));
                    const estaciones = lista(regla?.estaciones).length;
                    const departamentos = lista(regla?.departamentos_puestos).length + lista(regla?.departamentos_localidades).length;
                    return this.crearFila(titular.id, esPuesto ? titular.nombre : this.nombreUsuario(titular), estaciones, departamentos,
                        !regla ? 'Sin configurar' : (bandera(regla.activo) ? 'Activo' : 'Inactivo'), Boolean(regla));
                });
            } else {
                filas = (this.datos.selectores || []).map(selector => this.crearFila(
                    selector.modulo_key, selector.modulo_key, '',
                    selector.tipo === 'stations_and_departments' ? 'Estaciones y departamentos' : 'Solo estaciones',
                    bandera(selector.activo) ? 'Activo' : 'Inactivo', true
                ));
            }
            return filas;
        },

        actualizarTabla(reiniciar = false) {
            const elemento = this.$refs.tabla;
            if (!$.fn.dataTable.isDataTable(elemento)) {
                $(elemento).DataTable({
                    data: this.filas,
                    autoWidth: false,
                    order: [[0, 'asc']],
                    language: { url: '/assets/libs/datatables.net/js/es-ES.json' },
                    columns: [
                        { data: 'nombre', render: $.fn.dataTable.render.text() },
                        { data: 'grupo', className: 'text-center', render: $.fn.dataTable.render.text() },
                        {
                            data: 'orden', className: 'text-center',
                            visible: !(this.seccion === 'sidebar' && this.ambito === 'usuario' && !this.usuario),
                            render: $.fn.dataTable.render.text(),
                        },
                        {
                            data: 'estado', className: 'text-center', width: '140px',
                            render: (estado, tipo, fila) => tipo === 'display'
                ? `<span class="badge rounded-pill ${fila.claseEstado || 'bg-danger text-white'}">${$('<span>').text(estado).html()}</span>` : estado,
                        },
                        {
                            data: null, width: '1%', orderable: false, searchable: false, className: 'text-center td-small',
                            render: (dato, tipo, fila) => tipo === 'display' ? `
                                <div class="dropdown dropstart">
                                    <button type="button" class="btn btn-link text-muted border-0 p-0 text-decoration-none"
                                            data-bs-toggle="dropdown" data-bs-display="static" aria-expanded="false" aria-label="Acciones">
                                        <i class="ti ti-dots-vertical fs-6" aria-hidden="true"></i>
                                    </button>
                                    <ul class="dropdown-menu">
                                        <li><button type="button" class="dropdown-item d-flex align-items-center gap-2" data-cfg-editar>
                                            <i class="ti ${fila.iconoAccion} fs-6" aria-hidden="true"></i>${fila.accion}
                                        </button></li>
                                    </ul>
                                </div>` : '',
                        },
                    ],
                });
                return;
            }
            const tabla = $(elemento).DataTable();
            if (reiniciar) tabla.search('');
            tabla.clear().rows.add(this.filas).draw(reiniciar);
            tabla.columns.adjust();
        },

        crearFila(id, nombre, grupo, orden, estado, existe, iconoPersonalizado = null, accionPersonalizada = null) {
            const modificable = existe
                ? this.permisos.editar || (this.seccion === 'sidebar' && this.ambito === 'usuario' && this.permisos.eliminar)
                : this.permisos.crear;
            const accion = accionPersonalizada || (modificable ? (existe ? 'Editar' : 'Configurar') : 'Ver');
            const iconoAccion = iconoPersonalizado || (modificable ? (existe ? 'ti-edit' : 'ti-settings') : 'ti-eye');
            const claseEstado = {
                Activo: 'bg-success text-white', Visible: 'bg-success text-white',
                Prioritario: 'bg-success text-white', Heredado: 'bg-warning text-white',
                Oculto: 'bg-warning text-white', Inactivo: 'bg-danger text-white',
                'Sin configurar': 'bg-warning text-white',
                'Con excepciones': 'bg-success text-white',
                'Sin excepciones': 'bg-warning text-white',
            }[estado] || 'bg-danger text-white';
            return { id, nombre, grupo, orden, estado, accion, iconoAccion, claseEstado };
        },

        filaSidebar(entrada) {
            if (this.ambito === 'home') {
                return this.crearFila(entrada.id, entrada.nombre, entrada.categoria?.nombre || '—', entrada.orden,
                    bandera(entrada.activo) ? 'Activo' : 'Inactivo', true);
            }
            const regla = (this.datos.sidebar || []).find(fila => mismoId(fila.id_sub_modulo, entrada.id));
            const excepcion = this.ambito === 'usuario' && (this.datos.excepciones || [])
                .find(fila => mismoId(fila.id_sub_modulo, entrada.id) && mismoId(fila.id_usuario, this.usuario));
            const grupo = entrada.modulo?.nombre || '—';
            const orden = excepcion?.orden ?? regla?.orden ?? entrada.id;
            const estadoGeneral = !regla ? 'Sin configurar' : (!bandera(regla.activo) ? 'Oculto' : (bandera(regla.obligatorio) ? 'Prioritario' : 'Visible'));
            const estado = this.ambito === 'usuario' ? (excepcion ? (bandera(excepcion.visible) ? 'Visible' : 'Oculto') : 'Heredado') : estadoGeneral;
            return this.crearFila(entrada.id, entrada.nombre, grupo, orden, bandera(entrada.activo) ? estado : 'Inactivo',
                this.ambito === 'usuario' ? Boolean(excepcion) : Boolean(regla));
        },

        nombreUsuario(usuario) {
            const puesto = usuario.puesto?.tipo_puesto;
            return puesto ? `${usuario.nombre} · ${puesto}` : usuario.nombre;
        },

        async cargar() {
            this.cargando = true;
            this.error = '';
            try {
                this.datos = await this.solicitar('datos');
                this.listo = true;
                await this.$nextTick();
                this.actualizarTabla();
            } catch (error) {
                this.listo = false;
                this.error = error.message;
            } finally {
                this.cargando = false;
            }
        },

        cambiarAmbito() {
            this.id = '';
            this.usuario = '';
            this.$nextTick(() => {
                this.actualizarTabla(true);
                const tabla = $(this.$refs.tabla).DataTable();
                tabla.columns.adjust().draw(false);
            });
        },

        seleccionarAmbito(ambito) {
            if (!['home', 'operativo', 'usuario'].includes(ambito)) return;
            this.ambito = ambito;
            this.cambiarAmbito();
        },

        volverUsuarios() {
            this.usuario = '';
            this.$nextTick(() => this.actualizarTabla(true));
        },

        abrirRegistro(id, activador) {
            this.id = id;
            this.editar();
            if (this.tieneFormulario) this.mostrarModal(activador);
        },

        mostrarModal(activador = document.activeElement) {
            this.activador = activador;
            this.$nextTick(() => {
                this.prepararAccesosMenu();
                bootstrap.Modal.getOrCreateInstance(this.$refs.modal).show();
            });
        },

        prepararAccesosMenu() {
            if (this.seccion !== 'sidebar' || this.ambito !== 'home' || typeof $.fn.select2 !== 'function') return;
            [
                ['cfgPuestos', 'puestos_ids', 'Busca y selecciona puestos'],
                ['cfgUsuarios', 'usuarios_ids', 'Busca y selecciona personas'],
            ].forEach(([referencia, campo, placeholder]) => {
                const elemento = this.$refs[referencia];
                if (!elemento) return;
                const select = $(elemento);
                if (!select.hasClass('select2-hidden-accessible')) {
                    select.select2({
                        width: '100%',
                        placeholder,
                        allowClear: true,
                        language: 'es',
                        dropdownParent: $(this.$refs.modal),
                    });
                }
                select.off('change.configuracionMenu').on('change.configuracionMenu', () => {
                    this.formulario[campo] = lista(select.val());
                    delete this.errores.acceso;
                });
                select.val(lista(this.formulario[campo])).trigger('change.select2');
            });
        },

        actualizarAccesoMenu(campo, evento) {
            this.formulario[campo] = Array.from(evento.target.selectedOptions, opcion => String(opcion.value));
            delete this.errores.acceso;
        },

        cambiarCatalogoDepartamentos() {
            this.formulario.departamentos_soportados = [];
            delete this.errores.tipo_departamento;
        },

        cambiarCatalogoDepartamentos() {
            this.formulario.departamentos_soportados = [];
            delete this.errores.tipo_departamento;
        },

        editar() {
            this.formulario = formularioVacio();
            this.tieneFormulario = false;
            this.existe = false;
            this.errorFormulario = '';
            this.errores = {};
            if (!this.id) return;

            if (this.seccion === 'sidebar') {
                this.editarSidebar();
            } else if (this.seccion === 'multiestacion') {
                this.editarMultiestacion();
            } else {
                const actual = this.datos.selectores.find(fila => fila.modulo_key === this.id);
                if (!actual) return;
                this.existe = true;
                this.formulario = {
                    ...this.formulario, ...actual,
                    tipo_departamento: actual.tipo_departamento || '',
                    placeholder: actual.placeholder || (actual.tipo === 'stations_and_departments'
                        ? 'Selecciona una estación o departamento' : 'Selecciona una estación'),
                    allow_all: bandera(actual.allow_all),
                    activo: bandera(actual.activo),
                    estaciones_soportadas: lista(actual.estaciones_soportadas),
                    departamentos_soportados: lista(actual.departamentos_soportados),
                };
            }
            this.tieneFormulario = this.seccion !== 'sidebar' || this.ambito !== 'usuario' || Boolean(this.usuario);
        },

        editarSidebar() {
            if (this.ambito === 'home') {
                const entrada = this.opcionesSidebar.find(fila => mismoId(fila.id, this.id));
                this.existe = Boolean(entrada);
                if (entrada) Object.assign(this.formulario, {
                    nombre: entrada.nombre,
                    ruta: entrada.ruta || '',
                    categoria_id: entrada.categoria_id == null ? '' : String(entrada.categoria_id),
                    icono: entrada.icono || '',
                    orden: Number(entrada.orden),
                    activo: bandera(entrada.activo),
                    puestos_ids: lista((entrada.roles || [])
                        .filter(puesto => (this.datos.puestos || []).some(actual => mismoId(actual.id, puesto.id)))
                        .map(puesto => puesto.id)),
                    usuarios_ids: lista((entrada.usuarios || [])
                        .filter(usuario => usuario.pivot?.tipo === 'permitir'
                            && (this.datos.usuarios || []).some(actual => mismoId(actual.id, usuario.id)))
                        .map(usuario => usuario.id)),
                });
                return;
            }
            const regla = this.datos.sidebar.find(fila => mismoId(fila.id_sub_modulo, this.id));
            if (this.ambito === 'operativo') {
                this.existe = Boolean(regla);
                Object.assign(this.formulario, {
                    etiqueta: regla?.etiqueta || '', icono: regla?.icono || '', orden: Number(regla?.orden ?? this.id),
                    activo: bandera(regla?.activo), obligatorio: bandera(regla?.obligatorio),
                });
                return;
            }
            const excepcion = this.datos.excepciones.find(fila => mismoId(fila.id_sub_modulo, this.id) && mismoId(fila.id_usuario, this.usuario));
            this.existe = Boolean(excepcion);
            Object.assign(this.formulario, {
                modo: excepcion ? (bandera(excepcion.visible) ? 'mostrar' : 'ocultar') : 'heredar',
                orden: Number(excepcion?.orden ?? regla?.orden ?? this.id),
            });
        },

        editarMultiestacion() {
            const usuario = this.ambito === 'usuario';
            const actual = (usuario ? this.datos.porUsuario : this.datos.porPuesto)
                .find(fila => mismoId(usuario ? fila.id_usuario : fila.id_puesto, this.id));
            this.existe = Boolean(actual);
            this.formulario.activo = actual ? bandera(actual.activo) : true;
            for (const campo of camposMultiestacion) {
                const valores = actual?.[campo];
                const ids = lista(valores);
                const modo = ids.length ? 'seleccionar' : (usuario && (valores == null || valores === 'null') ? 'heredar' : 'sin-lista');
                this.formulario[campo] = { modo, ids };
            }
        },

        nuevoRegistro() {
            this.id = '';
            this.editar();
            this.tieneFormulario = true;
            if (this.seccion === 'sidebar' && this.ambito === 'home') {
                const ordenes = (this.datos.home || []).map(entrada => Number(entrada.orden) || 0);
                this.formulario.orden = (ordenes.length ? Math.max(...ordenes) : 0) + 1;
                this.formulario.icono = 'ti ti-box';
            }
            this.mostrarModal(this.$refs.nuevo);
        },

        nuevoSelector() {
            this.nuevoRegistro();
        },

        formularioValido() {
            const datos = this.formulario;
            const errores = {};
            if (this.seccion === 'sidebar') {
                if (this.ambito === 'home') {
                    if (!datos.nombre.trim()) errores.nombre = 'Escribe el nombre de la entrada.';
                    if (!datos.ruta.trim() || !datos.ruta.startsWith('/') || datos.ruta.startsWith('//')
                        || datos.ruta.includes('..') || datos.ruta.includes('\\')
                        || datos.ruta.length > 255 || /[\r\n]/.test(datos.ruta)) {
                        errores.ruta = 'Escribe una ruta interna de Portal3 que comience con /.';
                    }
                    if (!datos.categoria_id) errores.categoria_id = 'Selecciona la categoría del menú.';
                    if (!datos.puestos_ids.length && !datos.usuarios_ids.length) {
                        errores.acceso = 'Asigna al menos un puesto o usuario para mostrar esta entrada.';
                    }
                }
                if (this.ambito !== 'usuario' && datos.icono.trim() && !/^ti ti-[a-z0-9-]+$/.test(datos.icono.trim())) {
                    errores.icono = 'Usa un icono Tabler, por ejemplo ti ti-box.';
                }
                if ((this.ambito !== 'usuario' || datos.modo !== 'heredar')
                    && (!Number.isInteger(datos.orden) || datos.orden < 0 || datos.orden > 2147483647)) {
                    errores.orden = 'Escribe un orden válido.';
                }
                if (this.ambito === 'operativo' && !datos.activo && datos.obligatorio) {
                    errores.activo = 'Activa la visibilidad para que el submódulo pueda tener prioridad.';
                }
            } else if (this.seccion === 'multiestacion') {
                for (const campo of camposMultiestacion) {
                    if (datos[campo].modo === 'seleccionar' && !datos[campo].ids.length) {
                        errores[campo] = 'Selecciona al menos una opción de la lista.';
                    }
                }
            } else {
                if (!/^[a-z0-9][a-z0-9-]*$/.test(datos.modulo_key.trim())) errores.modulo_key = 'Escribe la clave del módulo.';
                if (datos.tipo === 'stations_and_departments' && !datos.tipo_departamento) {
                    errores.tipo_departamento = 'Selecciona el catálogo de departamentos.';
                }
            }
            this.errores = errores;
            const mensaje = Object.values(errores)[0];
            if (mensaje) window.Notify?.error(mensaje);
            return !mensaje;
        },

        async solicitar(accion, cuerpo = null) {
            const opciones = { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } };
            if (cuerpo !== null) {
                opciones.method = 'POST';
                opciones.headers['Content-Type'] = 'application/json';
                opciones.headers['X-CSRF-TOKEN'] = document.querySelector('meta[name="csrf-token"]')?.content || '';
                opciones.body = JSON.stringify(cuerpo);
            }
            const respuesta = await fetch(this.endpoint + '/' + accion, opciones);
            const resultado = await respuesta.json().catch(() => null);
            if (!respuesta.ok || !resultado?.success) {
                throw new Error(resultado?.message || 'No fue posible comunicar con Configuración.');
            }
            return resultado;
        },

        async guardar() {
            if (!this.puedeGuardar || this.guardando) return;
            this.errorFormulario = '';
            if (!this.formularioValido()) return;
            this.guardando = true;
            try {
                const resultado = await this.solicitar('guardar', {
                    ...this.formulario, ambito: this.ambito, id: this.id, usuario: this.usuario,
                });
                this.guardando = false;
                bootstrap.Modal.getOrCreateInstance(this.$refs.modal).hide();
                window.Notify?.success(resultado.message);
                await this.cargar();
            } catch (error) {
                this.errorFormulario = error.message;
                window.Notify?.error(error.message);
            } finally {
                this.guardando = false;
            }
        },
    }));
});
