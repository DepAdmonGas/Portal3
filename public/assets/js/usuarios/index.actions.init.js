document.addEventListener('alpine:init', () => {

    Alpine.data(
        'usuarios',
        (initialStationId = null) => ({

            loading: false,

            modo: 'create',

            modal: null,
            modalRecuperacion: null,
            recuperacion: null,
            recuperacionOcupada: false,
            esperaGeneracion: crearCuentaRegresiva(),
            esperaEnvio: crearCuentaRegresiva(),

            destroy() {
                this.esperaGeneracion.detener();
                this.esperaEnvio.detener();
            },
            correoOriginal: '',
            correoVerificado: false,
            usuarioOriginal: '',
            mostrarPassword: false,
            mostrarConfirmacion: false,

            filtroEstacion:
                initialStationId
                    ? String(initialStationId)
                    : '',


            form: {
                id: null,

                nombre: '',

                email: '',

                telefono: '',

                usuario: '',

                password: '',
                password_confirmacion: '',

                id_gas: '',

                id_puesto: '',

                fecha_nacimiento: '',

                estado_civil: '',

                seguro_social: '',

                domicilio: '',

                fecha_ingreso: '',

                responsabilidad_sgm: ''
            },


            errors: {
                nombre: false,
                email: false,

                usuario: false,

                password: false,
                password_confirmacion: false,

                id_gas: false,

                id_puesto: false,

                fecha_nacimiento: false,

                fecha_ingreso: false,
            },


            init() {

                const modalElement =
                    document.getElementById(
                        'modalUsuario'
                    );

                if (modalElement) {

                    this.modal =
                        new bootstrap.Modal(
                            modalElement
                        );
                }

                const recoveryElement = document.getElementById('modalRecuperacionAsistida');
                if (recoveryElement) {
                    this.modalRecuperacion = new bootstrap.Modal(recoveryElement, {
                        backdrop: 'static',
                        keyboard: false
                    });
                    recoveryElement.addEventListener('hidden.bs.modal', () => {
                        this.recuperacion = null;
                    });
                }

                const stationSelector = document.getElementById('filtroEstacion');
                if (stationSelector) {
                    stationSelector.addEventListener('change', () => {
                        this.filtroEstacion = stationSelector.value;
                        this.cambiarEstacion();
                    });
                }

                this.$nextTick(() => {

                    this.inicializarEventosTabla();

                });
            },


            /**
             * ----------------------------------------------------
             * FILTRO ESTACIÓN
             * ----------------------------------------------------
             */
            cambiarEstacion() {
                const selector = document.getElementById('filtroEstacion');
                if (selector) selector.disabled = true;

                axios.post('/usuarios/filtro-estacion', {
                    idEstacion: this.filtroEstacion || null
                }).then(({ data }) => {
                    if (!data?.success) {
                        throw new Error(data?.message || 'No se pudo guardar la estación.');
                    }

                    const badge = document.getElementById('filtroEstacionBadge');
                    if (badge) {
                        if (this.filtroEstacion && selector) {
                            badge.textContent = selector.options[selector.selectedIndex].textContent.trim();
                            badge.style.display = '';
                        } else {
                            badge.textContent = '';
                            badge.style.display = 'none';
                        }
                    }

                    this.recargarTabla();
                }).catch(error => {
                    console.error(error);
                    this.notify('error', error.response?.data?.message || error.message || 'No se pudo cambiar la estación.');
                    window.location.reload();
                }).finally(() => {
                    if (selector) selector.disabled = false;
                });
            },


            /**
             * ----------------------------------------------------
             * CREAR
             * ----------------------------------------------------
             */
            openModalCrear() {

                this.modo = 'create';

                this.limpiarFormulario();

                /**
                 * Si existe filtro activo,
                 * seleccionamos automáticamente
                 * la estación.
                 */
                if (this.filtroEstacion) {

                    this.form.id_gas =
                        String(
                            this.filtroEstacion
                        );
                }

                this.modal?.show();
            },


            /**
             * ----------------------------------------------------
             * EDITAR
             * ----------------------------------------------------
             */
            async openModalEditar(id) {

                this.loading = true;

                try {

                    const { data } =
                        await axios.get(
                            '/usuarios/detail',
                            {
                                params: {
                                    id: id
                                }
                            }
                        );

                    if (!data.success) {

                        this.notify(
                            'error',
                            data.message
                        );

                        return;
                    }

                    this.modo = 'edit';

                    this.limpiarErrores();
                    this.correoOriginal = (data.data.email ?? '').trim();
                    this.correoVerificado = data.data.correo_verificado === true;
                    this.usuarioOriginal = (data.data.usuario ?? '').trim();
                    this.mostrarPassword = false;
                    this.mostrarConfirmacion = false;

                    this.form = {

                        id:
                            data.data.id,

                        nombre:
                            data.data.nombre ?? '',

                        email:
                            data.data.email ?? '',

                        telefono:
                            data.data.telefono ?? '',

                        usuario:
                            data.data.usuario ?? '',

                        /**
                         * Nunca regresamos el password
                         * almacenado.
                         */
                        password:
                            '',
                        password_confirmacion: '',

                        id_gas:
                            data.data.id_gas
                                ? String(
                                    data.data.id_gas
                                )
                                : '',

                        id_puesto:
                            data.data.id_puesto
                                ? String(
                                    data.data.id_puesto
                                )
                                : '',

                        fecha_nacimiento:
                            this.formatearFecha(
                                data.data.fecha_nacimiento
                            ),

                        estado_civil:
                            data.data.estado_civil ?? '',

                        seguro_social:
                            data.data.seguro_social ?? '',

                        domicilio:
                            data.data.domicilio ?? '',

                        fecha_ingreso:
                            this.formatearFecha(
                                data.data.fecha_ingreso
                            ),

                        responsabilidad_sgm:
                            data.data.responsabilidad_sgm ?? ''
                    };

                    this.modal?.show();

                } catch (error) {

                    console.error(error);

                    this.notify(
                        'error',
                        'No fue posible cargar el usuario'
                    );

                } finally {

                    this.loading = false;
                }
            },


            /**
             * ----------------------------------------------------
             * LIMPIAR FORMULARIO
             * ----------------------------------------------------
             */
            limpiarFormulario() {

                this.form = {
                    id: null,

                    nombre: '',

                    email: '',

                    telefono: '',

                    usuario: '',

                    password: '',
                    password_confirmacion: '',

                    id_gas: '',

                    id_puesto: '',

                    fecha_nacimiento: '',

                    estado_civil: '',

                    seguro_social: '',

                    domicilio: '',

                    fecha_ingreso: '',

                    responsabilidad_sgm: ''
                };

                this.correoOriginal = '';
                this.correoVerificado = false;
                this.usuarioOriginal = '';
                this.mostrarPassword = false;
                this.mostrarConfirmacion = false;
                this.limpiarErrores();
            },


            limpiarErrores() {

                Object.keys(
                    this.errors
                ).forEach(
                    campo => {

                        this.errors[campo] =
                            false;
                    }
                );
            },


            /**
             * ----------------------------------------------------
             * VALIDACIÓN FRONTEND
             * ----------------------------------------------------
             */
            validar() {
                this.limpiarErrores();

                const requeridos = ['nombre', 'id_gas', 'id_puesto', 'fecha_nacimiento', 'fecha_ingreso'];
                if (this.modo === 'create') requeridos.push('usuario', 'password', 'password_confirmacion');
                for (const campo of requeridos) {
                    this.errors[campo] = !String(this.form[campo] ?? '').trim();
                }

                const usuario = this.form.usuario.trim();
                const email = this.form.email.trim();
                let mensaje = '';
                if ((this.modo === 'create' || usuario !== this.usuarioOriginal)
                    && ([...usuario].length < 3 || [...usuario].length > 50 || !/^[\p{L}\p{N}._-]+$/u.test(usuario))) {
                    this.errors.usuario = true;
                    mensaje = 'Escribe un usuario de 3 a 50 caracteres; utiliza letras, números, punto, guion o guion bajo.';
                }

                if (!this.correoVerificado && email !== this.correoOriginal && email
                    && (email.length > 190 || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email))) {
                    this.errors.email = true;
                    mensaje ||= 'Escribe un correo electrónico válido.';
                }

                const password = this.form.password;
                if (password !== '' || this.form.password_confirmacion !== '') {
                    const errorPassword = this.fortalezaPassword.error;
                    this.errors.password = Boolean(errorPassword);
                    this.errors.password_confirmacion = password !== this.form.password_confirmacion;
                    mensaje ||= errorPassword || (this.errors.password_confirmacion ? 'La confirmación de la contraseña no coincide.' : '');
                }

                if (Object.values(this.errors).some(Boolean)) {
                    this.notify('error', mensaje || 'Completa los campos obligatorios.');
                    return false;
                }
                return true;
            },

            get fortalezaPassword() {
                const password = this.form.password;
                const mayuscula = /[A-Z]/.test(password);
                const minuscula = /[a-z]/.test(password);
                const numero = /[0-9]/.test(password);
                const simbolo = /[!@#$%^&*()_+\-=\[\]{};:'",.<>/?|\x60~]/.test(password);
                const requisitos = [
                    [password.length >= 8, 'La contraseña debe tener al menos 8 caracteres.'],
                    [new TextEncoder().encode(password).length <= 128, 'La contraseña no puede superar 128 caracteres.'],
                    [mayuscula, 'Agrega al menos una letra mayúscula.'],
                    [minuscula, 'Agrega al menos una letra minúscula.'],
                    [numero, 'Agrega al menos un número.'],
                    [simbolo, 'Agrega al menos un símbolo.'],
                ];
                const error = requisitos.find(([cumple]) => !cumple)?.[1] || '';

                let score = Math.min(30, password.length * 2);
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
                return { score, label, color, textClass, error };
            },

            mostrarErrorFormulario(data) {
                for (const campo of Object.keys(this.errors)) {
                    if (data?.errors?.[campo]) this.errors[campo] = true;
                }
                const aviso = document.createElement('span');
                aviso.textContent = data?.message || 'No fue posible guardar el usuario.';
                this.notify('error', aviso.innerHTML);
            },

            async guardar() {
                if (this.loading || !this.validar()) return;

                this.loading = true;
                try {
                    const creando = this.modo === 'create';
                    const datos = { ...this.form };
                    if (!creando && datos.usuario.trim() === this.usuarioOriginal) delete datos.usuario;
                    if (this.correoVerificado || (!creando && datos.email.trim() === this.correoOriginal)) delete datos.email;
                    if (datos.password === '') {
                        delete datos.password;
                        delete datos.password_confirmacion;
                    }

                    const { data } = await axios.post(creando ? '/usuarios/create' : '/usuarios/update', datos);
                    if (!data.success) {
                        this.mostrarErrorFormulario(data);
                        return;
                    }

                    this.form.password = this.form.password_confirmacion = '';
                    this.notify('success', data.message);
                    this.modal?.hide();
                    this.recargarTabla();
                } catch (error) {
                    this.mostrarErrorFormulario(error.response?.data);
                } finally {
                    this.loading = false;
                }
            },

            /**
             * ----------------------------------------------------
             * ELIMINAR
             * ----------------------------------------------------
             */
            async eliminar(
                id,
                nombre
            ) {

                const result =
                    await Swal.fire({

                        title:
                            'Eliminar usuario',

                        html:
                            `¿Deseas eliminar a <strong>${this.escapeHtml(nombre)}</strong>?`,

                        icon:
                            'warning',

                        showCancelButton:
                            true,

                        confirmButtonText:
                            'Sí, eliminar',

                        cancelButtonText:
                            'Cancelar',

                        reverseButtons:
                            true
                    });

                if (!result.isConfirmed) {
                    return;
                }

                this.loading = true;

                try {

                    const { data } =
                        await axios.post(
                            '/usuarios/delete',
                            {
                                id: id
                            }
                        );

                    this.notify(
                        data.type
                            || (
                                data.success
                                    ? 'success'
                                    : 'error'
                            ),

                        data.message
                    );

                    if (data.success) {

                        this.recargarTabla();
                    }

                } catch (error) {

                    console.error(error);

                    this.notify(
                        'error',
                        'No fue posible eliminar el usuario'
                    );

                } finally {

                    this.loading = false;
                }
            },


            /**
             * ----------------------------------------------------
             * EVENTOS DEL DATATABLE
             * ----------------------------------------------------
             */
            inicializarEventosTabla() {

                const tabla =
                    document.getElementById(
                        'table-usuarios'
                    );

                if (!tabla) {
                    return;
                }

                tabla.addEventListener(
                    'click',
                    event => {

                        const recovery = event.target.closest('.btn-recovery');
                        if (recovery) {
                            this.abrirRecuperacion(Number(recovery.dataset.id));
                            return;
                        }

                        const editar =
                            event.target.closest(
                                '.btn-edit'
                            );

                        if (editar) {

                            event.preventDefault();

                            const id =
                                parseInt(
                                    editar.dataset.id,
                                    10
                                );

                            if (id > 0) {

                                this.openModalEditar(id);
                            }

                            return;
                        }


                        const eliminar =
                            event.target.closest(
                                '.btn-delete'
                            );

                        if (eliminar) {

                            event.preventDefault();

                            const id =
                                parseInt(
                                    eliminar.dataset.id,
                                    10
                                );

                            if (id > 0) {

                                this.eliminar(
                                    id,
                                    eliminar.dataset.nombre
                                        || ''
                                );
                            }
                        }
                    }
                );
            },

            async abrirRecuperacion(id) {
                if (!Number.isInteger(id) || id <= 0 || this.recuperacionOcupada) return;

                this.recuperacionOcupada = true;
                try {
                    const { data } = await axios.get('/usuarios/recuperacion/' + id);
                    this.recuperacion = {
                        id: id,
                        nombre: data.nombre,
                        verificada: false,
                        resultado: null,
                        error: '',
                        urlCanje: '',
                        avisoCopia: '',
                        correo: '',
                        correoIntentado: false,
                        avisoCorreo: '',
                        errorCorreo: false
                    };
                    this.modalRecuperacion?.show();
                } catch (error) {
                    this.notify('error', error.response?.data?.message || 'No fue posible consultar la recuperación.');
                } finally {
                    this.recuperacionOcupada = false;
                }
            },

            async registrarRecuperacion() {
                const cuenta = this.recuperacion;
                if (!cuenta?.verificada || cuenta.resultado || this.recuperacionOcupada || this.esperaGeneracion.segundos > 0) return;

                this.recuperacionOcupada = true;
                cuenta.error = '';
                try {
                    const { data } = await axios.post('/usuarios/recuperacion/' + cuenta.id, {
                        identidad_verificada: true
                    });
                    cuenta.urlCanje = data.url_canje || new URL('/recuperacion-asistida', window.location.origin).href;
                    this.esperaGeneracion.iniciar(data.next_request_after);
                    cuenta.resultado = data;
                } catch (error) {
                    if (error.response?.status === 429 && this.esperaGeneracion.iniciar(error.response.data?.retry_after)) return;
                    cuenta.error = error.response?.data?.message || 'No fue posible registrar la recuperación.';
                } finally {
                    this.recuperacionOcupada = false;
                }
            },

            async copiarUrlRecuperacion() {
                const cuenta = this.recuperacion;
                const input = this.$refs.urlRecuperacion;
                if (!cuenta?.urlCanje || !input) return;

                try {
                    if (navigator.clipboard?.writeText) {
                        await navigator.clipboard.writeText(cuenta.urlCanje);
                        cuenta.avisoCopia = 'URL copiada.';
                        return;
                    }
                } catch (_) {
                    // En HTTP o con permisos restringidos, usar el campo seleccionable.
                }

                input.focus();
                input.select();
                try {
                    if (document.execCommand('copy')) {
                        cuenta.avisoCopia = 'URL copiada.';
                        return;
                    }
                } catch (_) {
                    // La selección permite copiar manualmente.
                }
                cuenta.avisoCopia = 'URL seleccionada. Copia el texto con Ctrl+C.';
            },

            async enviarRecuperacionPorCorreo() {
                const cuenta = this.recuperacion;
                if (!cuenta?.resultado?.codigo || !cuenta.correo.trim() || cuenta.correoIntentado || this.recuperacionOcupada || this.esperaEnvio.segundos > 0) return;

                this.recuperacionOcupada = true;
                cuenta.avisoCorreo = '';
                try {
                    const { data } = await axios.post('/usuarios/recuperacion/' + cuenta.id + '/correo', {
                        correo: cuenta.correo.trim(),
                        codigo: cuenta.resultado.codigo
                    });
                    this.esperaEnvio.iniciar(data.next_request_after);
                    cuenta.correoIntentado = true;
                    cuenta.errorCorreo = false;
                    cuenta.avisoCorreo = data.message;
                } catch (error) {
                    if (error.response?.status === 429 && this.esperaEnvio.iniciar(error.response.data?.retry_after)) return;
                    cuenta.correoIntentado = error.response?.data?.correo_intentado === true;
                    cuenta.errorCorreo = true;
                    cuenta.avisoCorreo = error.response?.data?.message || 'No se pudo confirmar el envío.';
                } finally {
                    this.recuperacionOcupada = false;
                }
            },


            /**
             * ----------------------------------------------------
             * DATATABLE
             * ----------------------------------------------------
             */
            recargarTabla() {

                if (
                    $.fn.DataTable
                        .isDataTable(
                            '#table-usuarios'
                        )
                ) {

                    $('#table-usuarios')
                        .DataTable()
                        .ajax
                        .reload(
                            null,
                            false
                        );
                }
            },


            /**
             * ----------------------------------------------------
             * UTILIDADES
             * ----------------------------------------------------
             */
            formatearFecha(fecha) {

                if (!fecha) {
                    return '';
                }

                return String(fecha)
                    .substring(
                        0,
                        10
                    );
            },


            escapeHtml(value) {

                const element =
                    document.createElement(
                        'div'
                    );

                element.textContent =
                    value ?? '';

                return element.innerHTML;
            }

        })
    );
});
