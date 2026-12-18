document.addEventListener('alpine:init', () => {

    Alpine.data('preparacionEmergencias', () => ({

        //  Protocolo de respuestas a emergencias

        modoProtocolo: 'create',
        editIdProtocolo: null,
        protocoloModal: null,
        protocolos: [],

        protocolo: {
            fecha: '',
            archivo: null
        },

        idProtocoloActual: null,

        inicializarTablaProtocolos() {
            const selector = '#table-protocolos-emergencias';

            if (!window.jQuery?.fn?.DataTable || !document.querySelector(selector)) {
                return;
            }

            const componente = this;
            const $tabla = $(selector);
            const columnas = [
                {
                    data: 'fecha_formateada',
                    render: (fecha, tipo, fila) => tipo === 'display'
                        ? fecha
                        : (fila.fechacreacion || fecha)
                },
                {
                    data: 'archivo',
                    className: 'text-center align-middle',
                    orderable: false,
                    searchable: false,
                    render: archivo => archivo
                        ? `<a href="${archivo}" data-download-loader aria-label="Descargar protocolo"><i class="ti ti-file-type-pdf text-danger fs-6"></i></a>`
                        : '<i class="ti ti-file-off text-muted fs-6" aria-label="Protocolo no disponible"></i>'
                },
                {
                    data: 'id',
                    className: 'text-center align-middle',
                    orderable: false,
                    searchable: false,
                    render: id => `<a class="pointer" data-protocolo-action="anexos" data-id="${id}" aria-label="Ver anexos"><i class="ti ti-paperclip fs-6 text-info"></i></a>`
                },
                {
                    data: 'id',
                    className: 'text-center align-middle',
                    orderable: false,
                    searchable: false,
                    render: id => `
                        <div class="dropdown dropcenter">
                            <a class="pointer" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Opciones del protocolo">
                                <i class="ti ti-dots-vertical fs-6"></i>
                            </a>
                            <ul class="dropdown-menu">
                                <li><a class="dropdown-item pointer d-flex align-items-center gap-3" data-protocolo-action="editar" data-id="${id}"><i class="ti ti-edit fs-4"></i> Editar</a></li>
                                <li><a class="dropdown-item pointer d-flex align-items-center gap-3" data-protocolo-action="eliminar" data-id="${id}"><i class="ti ti-trash fs-4"></i> Eliminar</a></li>
                            </ul>
                        </div>`
                }
            ];

            let tabla;
            if ($.fn.DataTable.isDataTable(selector)) {
                tabla = $tabla.DataTable();
                tabla.clear().rows.add(this.protocolos).draw();
            } else {
                tabla = $tabla.DataTable({
                    data: this.protocolos,
                    columns: columnas,
                    autoWidth: false,
                    stateSave: true,
                    order: [],
                    language: {
                        url: '/assets/libs/datatables.net/js/es-ES.json',
                        emptyTable: 'No se encontró información para mostrar'
                    }
                });
            }

            $tabla.off('click.preparacionProtocolos').on(
                'click.preparacionProtocolos',
                '[data-protocolo-action]',
                function (event) {
                    event.preventDefault();
                    const id = Number(this.dataset.id);
                    const accion = this.dataset.protocoloAction;
                    const protocolo = componente.protocolos.find(item => Number(item.id) === id);

                    if (accion === 'anexos') componente.abrirAnexos(id);
                    if (accion === 'editar' && protocolo) componente.editarProtocolo(protocolo);
                    if (accion === 'eliminar') componente.eliminarProtocolo(id);
                }
            );
        },

        errors: {
            protocolo: {
                fecha: false,
                archivo: false
            }
        },

        anexoModal: null,
        protocoloAnexoId: null,
        anexos: [],

        anexo: {
            nombre: '',
            archivo: null

        },

        errors: {
            protocolo: {
                fecha: false,
                archivo: false
            },

            anexo: {
                nombre: false,
                archivo: false
            },

            programa: {
                nombre_simulacro: false,
                fecha: false
            },

            personal: {

                usuarios: false
            },

            resumen: {
                resumen: false
            },

             evaluacion: {
                archivo: false
            }

        },

        // Telefonos de emergencia
        modalTelefonos: null,
        telefonos: [],
        mostrarFormulario: false,
        modoTelefono: 'create',
        telefono: {
            id: null,
            titulo: '',
            telefono: ''
        },

        //  Programa anual

        programaModal: null,
        modoPrograma: 'create',
        editIdPrograma: null,

        programa: {
            nombre_simulacro: '',
            periodicidad: 'Trimestral',
            fecha: ''
        },

        // Modal personal

        personalModal: null,
        idProgramaPersonal: null,
        personalAsistente: [],
        usuariosDisponibles: [],
        usuariosSeleccionados: [],

        // Modal Resumen

        resumenModal: null,
        idProgramaResumen: null,
        resumenSimulacro: {
            resumen: ''
        },

        // Modal evaluacion

        evaluacionModal: null,
        idProgramaEvaluacion: null,
        evaluacion: {
            archivo: null
        },

        pdfUrl: '',
        modalBuscar: null,
        errorsBuscar: {
        year: false
        },   
        years: [],

        filtro: {
            year: '',
            mes: ''
        },
        periodoBuscado: '',

        crearModalSiExiste(id) {
            const elemento = document.getElementById(id);
            return elemento ? bootstrap.Modal.getOrCreateInstance(elemento) : null;
        },

        init() {
             const currentYear = new Date().getFullYear();

            window.preparacionEmergencias = this;
            this.protocoloModal = this.crearModalSiExiste('modalProtocolo');
            this.modalTelefonos = this.crearModalSiExiste('modalTelefonosEmergencia');
            this.anexoModal = this.crearModalSiExiste('modalAnexos');
            this.programaModal = this.crearModalSiExiste('modalPrograma');
            this.personalModal = this.crearModalSiExiste('modalPersonal');
            this.resumenModal = this.crearModalSiExiste('modalResumen');
            this.evaluacionModal = this.crearModalSiExiste('modalEvaluacion');
            this.modalBuscar = this.crearModalSiExiste('ModalBuscar');
            
             this.pdfUrl = '/sasisopa/preparacion-emergencias/simulacro/pdf';

            for(let i = 2020; i <= currentYear; i++){
                this.years.push(i);
            }

            if (this.protocoloModal) {
                this.obtenerProtocolos();
            }

        },

    //------- Protocolos

    async obtenerProtocolos()
    {
        if (!this.protocoloModal) return;

        try {

            const response = await axios.get(
                    '/sasisopa/preparacion-emergencias/protocolo/get'
                );

            if(!response.data.success){
                this.notify(
                    'error',
                    'No fue posible consultar'
                );
                return;
            }

            this.protocolos = response.data.data ?? [];
            this.inicializarTablaProtocolos();

        } catch(error){
            this.notify(
                'error',
                'Error al consultar protocolos'
            );
        }
    },

    nuevoProtocolo()
    {
        if (!this.protocoloModal) return;

        this.limpiarProtocolo();
        this.modoProtocolo = 'create';

        this.editIdProtocolo = null;

        this.protocolo = {
            fecha: '',
            archivo: null
        };

        const file = document.getElementById('archivoProtocolo');

        if(file){
            file.value = '';
        }

        this.protocoloModal.show();
    },

    validarProtocolo()
    {
        let valido = true;

        this.errors.protocolo.fecha = false;
        this.errors.protocolo.archivo = false;

        if (!this.protocolo.fecha) {

            this.errors.protocolo.fecha = true;
            valido = false;
        }

        // Solo obligatorio al crear
        if (
            this.modoProtocolo === 'create'
            &&
            !this.protocolo.archivo
        ) {

            this.errors.protocolo.archivo = true;
            valido = false;
        }

        return valido;
    },

    limpiarProtocolo()
    {
        this.modoProtocolo = 'create';

        this.editIdProtocolo = null;

        this.protocolo = {
            fecha: '',
            archivo: null
        };

        this.errors.protocolo.fecha = false;
        this.errors.protocolo.archivo = false;

        const archivo =
            document.getElementById(
                'archivoProtocolo'
            );

        if (archivo) {
            archivo.value = '';
        }
    },

    editarProtocolo(item)
    {
        if (!this.protocoloModal) return;

        this.modoProtocolo = 'edit';

        this.editIdProtocolo = item.id;

        this.protocolo = {
            fecha: item.fechacreacion,
            archivo: null
        };

        const file = document.getElementById( 'archivoProtocolo');

        if(file){
            file.value = '';
        }

        this.protocoloModal.show();
    },

    async guardarProtocolo()
    {

        if (!this.validarProtocolo()) {

            this.notify(
                'error',
                'Completa los campos obligatorios'
            );

            return;
        }

        try {

            const formData = new FormData();

            formData.append(
                'fecha',
                this.protocolo.fecha
            );

            if(this.editIdProtocolo){

                formData.append(
                    'id',
                    this.editIdProtocolo
                );
            }

            if(this.protocolo.archivo){

                formData.append(
                    'archivo',
                    this.protocolo.archivo
                );
            }

            const url =
                this.modoProtocolo === 'create'
                ? '/sasisopa/preparacion-emergencias/protocolo/create'
                : '/sasisopa/preparacion-emergencias/protocolo/update';

            const res =
                await this.createAction({
                    url,
                    data: formData
                });

            if (res && res.success) {

            await this.obtenerProtocolos();
            this.protocoloModal?.hide();
            this.limpiarProtocolo();

            }

        } catch(error){

            this.notify(
                'error',
                'Error al guardar protocolo'
            );
        }
    },

    async eliminarProtocolo(id)
    {
        const res =
            await this.deleteAction({
                url:'/sasisopa/preparacion-emergencias/protocolo/delete',
                id,
                name: 'Protocolo'
            });

        if(!res?.success){
            return;
        }

        await this.obtenerProtocolos();
    },

    async abrirAnexos(idProtocolo)
    {
        if (!this.anexoModal) return;

        this.limpiarAnexo();
        this.protocoloAnexoId = idProtocolo;

        await this.obtenerAnexos();

        this.anexoModal.show();
    },

    async obtenerAnexos()
    {
        try {

            const response =
                await axios.get(
                    '/sasisopa/preparacion-emergencias/protocolo/anexos/get/' +
                    this.protocoloAnexoId
                );

            this.anexos =
                response.data.data ?? [];

        } catch(error){

            this.notify(
                'error',
                'Error al consultar anexos'
            );
        }
    },

    validarAnexo()
    {
        let valido = true;

        this.errors.anexo.nombre = false;
        this.errors.anexo.archivo = false;

        if (!this.anexo.nombre) {

            this.errors.anexo.nombre = true;

            valido = false;
        }

        if (!this.anexo.archivo) {

            this.errors.anexo.archivo = true;

            valido = false;
        }

        return valido;
    },

    limpiarAnexo()
    {
        this.anexo = {

            nombre: '',

            archivo: null
        };

        this.errors.anexo.nombre = false;
        this.errors.anexo.archivo = false;

        const archivo =
            document.getElementById(
                'archivoAnexo'
            );

        if (archivo) {

            archivo.value = '';
        }
    },

    async guardarAnexo()
    {
        if (!this.validarAnexo()) {

            this.notify(
                'error',
                'Completa los campos obligatorios'
            );

            return;
        }

        try {

            const formData =
                new FormData();

            formData.append(
                'id_protocolo',
                this.protocoloAnexoId
            );

            formData.append(
                'nombre_anexo',
                this.anexo.nombre
            );

            formData.append(
                'archivo',
                this.anexo.archivo
            );

            const res =
                await this.createAction({

                    url:
                    '/sasisopa/preparacion-emergencias/protocolo/anexos/create',

                    data:
                    formData
                });

            if (!res?.success) {

                return;
            }

            this.limpiarAnexo();

            await this.obtenerAnexos();

        } catch (error) {

            console.error(error);

            this.notify(
                'error',
                error?.message ??
                'Error al guardar anexo'
            );
        }
    },

    async eliminarAnexo(id)
    {
        const res =
            await this.deleteAction({

                url:
                '/sasisopa/preparacion-emergencias/protocolo/anexos/delete',

                id,

                name:
                'Anexo'
            });

        if(!res?.success){
            return;
        }

        await this.obtenerAnexos();
    },
        
        //---- Telefonos de emergencia
        async abrirModalTelefonos() {

            if (!this.modalTelefonos) return;

            await this.obtenerTelefonos();

            this.modalTelefonos?.show();

        },

        async obtenerTelefonos() {

            try {

                const response = await axios.get(
                    '/sasisopa/preparacion-emergencias/telefonos/get'
                );

                this.telefonos = response.data.data || [];

            } catch (error) {

                this.notify(
                    'error',
                    'Error al cargar teléfonos'
                );

            }

        },

        nuevoTelefono() {

            this.modoTelefono = 'create';

            this.telefono = {
                id: null,
                titulo: '',
                telefono: ''
            };

            this.mostrarFormulario = true;

        },

        editarTelefono(item) {

            this.modoTelefono = 'edit';

            this.telefono = {
                id: item.id,
                titulo: item.titulo,
                telefono: item.telefono
            };

            this.mostrarFormulario = true;

        },

        cancelarTelefono() {

            this.telefono = {
                id: null,
                titulo: '',
                telefono: ''
            };

            this.mostrarFormulario = false;

        },

        async guardarTelefono() {

            if (
                !this.telefono.titulo.trim() ||
                !this.telefono.telefono.trim()
            ) {

                this.notify(
                    'error',
                    'Completa todos los campos'
                );

                return;
            }

            let url =
                '/sasisopa/preparacion-emergencias/telefonos/create';

            if (this.modoTelefono === 'edit') {

                url =
                    '/sasisopa/preparacion-emergencias/telefonos/update';
            }

            try {

                const response = await axios.post(
                    url,
                    this.telefono
                );

                if (!response.data.success) {

                    this.notify(
                        'error',
                        response.data.message
                    );

                    return;
                }

                this.notify(
                    'success',
                    response.data.message
                );

                this.cancelarTelefono();

                await this.obtenerTelefonos();

            } catch (error) {

                this.notify(
                    'error',
                    'Error al guardar'
                );

            }

        },

        async eliminarTelefono(id, nombre) {

            const response = await this.deleteAction({

                url:
                    '/sasisopa/preparacion-emergencias/telefonos/delete',

                id,

                name: nombre

            });

            if (response?.success) {

                await this.obtenerTelefonos();

            }

        },
    //-----------------------------------------------
    //------ programa Anual -----------------------

    nuevoPrograma()
    {
        if (!this.programaModal) return;

        this.modoPrograma = 'create';

        this.limpiarPrograma();

        this.programaModal.show();
    },

    limpiarPrograma()
    {
        this.editIdPrograma = null;

        this.programa = {

            nombre_simulacro: '',

            periodicidad: 'Trimestral',

            fecha: ''
        };

        this.errors.programa.nombre_simulacro = false;

        this.errors.programa.fecha = false;
    },

    validarPrograma()
    {
        let valido = true;

        this.errors.programa.nombre_simulacro = false;

        this.errors.programa.fecha = false;

        if (!this.programa.nombre_simulacro) {

            this.errors.programa.nombre_simulacro = true;

            valido = false;
        }

        if (!this.programa.fecha) {

            this.errors.programa.fecha = true;

            valido = false;
        }

        return valido;
    },

    editarPrograma(item)
    {
        if (!this.programaModal) return;

        this.limpiarPrograma();

        this.modoPrograma = 'edit';

        this.editIdPrograma =
            item.id;

        this.programa.nombre_simulacro =
            item.nombre_simulacro;

        this.programa.fecha =
            item.fecha;

        this.programaModal.show();
    },

    async guardarPrograma()
    {
        if (!this.validarPrograma()) {

            this.notify(
                'error',
                'Completa los campos obligatorios'
            );

            return;
        }

        const payload = {

            nombre_simulacro:
                this.programa.nombre_simulacro,

            periodicidad:
                'Trimestral',

            fecha:
                this.programa.fecha
        };

        let url =
            '/sasisopa/preparacion-emergencias/simulacro/create';

        if (
            this.modoPrograma === 'edit'
        ) {

            payload.id =
                this.editIdPrograma;

            url =
                '/sasisopa/preparacion-emergencias/simulacro/update';
        }

        const res =
            await this.createAction({

                url,

                data: payload,

                table:'#table-programa-simulacro'
            });

        if (!res?.success) {

            return;
        }

        this.programaModal?.hide();

    },

    async eliminarPrograma(id, nombre) {

        const response = await this.deleteAction({

            url: '/sasisopa/preparacion-emergencias/simulacro/delete',
            id,
            name: nombre,
            table:'#table-programa-simulacro'

        });

    },

    async abrirPersonal(idPrograma)
    {
        if (!this.personalModal) return;

        this.idProgramaPersonal =
            idPrograma;

        await Promise.all([

            this.obtenerPersonal(),

            this.obtenerUsuariosDisponibles()
        ]);

        this.personalModal.show();

        this.$nextTick(() => {

            this.inicializarSelect2();

        });
    },

    inicializarSelect2()
    {
        const self = this;

        $('#selectPersonal')
            .off()
            .empty();

        this.usuariosDisponibles
            .forEach(usuario => {

                $('#selectPersonal').append(

                    new Option(
                        usuario.nombre,
                        usuario.nombre
                    )
                );
            });

        $('#selectPersonal')
            .select2({

                width: '100%',

                dropdownParent:
                    $('#modalPersonal')
            });

        $('#selectPersonal')
            .on(
                'change',
                function () {

                    self.usuariosSeleccionados =
                        $(this).val() || [];

                    self.errors.personal.usuarios =
                        false;
                }
            );
    },

    async obtenerPersonal()
    {
        const response =
            await axios.get(

                '/sasisopa/preparacion-emergencias/simulacro/personal/get/' +

                this.idProgramaPersonal
            );

        this.personalAsistente =
            response.data.data || [];
    },

    async obtenerUsuariosDisponibles()
    {
        const response =
            await axios.get(

                '/sasisopa/preparacion-emergencias/simulacro/personal/usuarios/' +

                this.idProgramaPersonal
            );

        this.usuariosDisponibles =
            response.data.data || [];
    },

    async agregarPersonal()
    {
        if (
            this.usuariosSeleccionados.length === 0
        ) {

            this.errors.personal.usuarios =
                true;

            this.notify(
                'error',
                'Seleccione al menos un usuario'
            );

            return;
        }

        const res =
            await this.createAction({

                url:
                '/sasisopa/preparacion-emergencias/simulacro/personal/create',

                data: {

                    id_programa:
                        this.idProgramaPersonal,

                    usuarios:
                        this.usuariosSeleccionados
                },
                table:'#table-programa-simulacro'
            });

        if (!res?.success) {

            return;
        }

        this.usuariosSeleccionados = [];

        await this.obtenerPersonal();

        await this.obtenerUsuariosDisponibles();

        this.inicializarSelect2();
    },

    async eliminarPersonal(id)
    {
        const res =
            await this.deleteAction({

                url:
                '/sasisopa/preparacion-emergencias/simulacro/personal/delete',

                id,

                name: 'Personal',
                table:'#table-programa-simulacro'
            });

        if (!res?.success) {

            return;
        }

        await this.obtenerPersonal();

        await this.obtenerUsuariosDisponibles();

        this.inicializarSelect2();
    },

    async abrirResumen(idPrograma)
    {
        if (!this.resumenModal) return;

        this.idProgramaResumen =
            idPrograma;

        this.resumenSimulacro = {

            resumen: ''
        };

        this.errors.resumen.resumen =
            false;

        try {

            const response =
                await axios.get(

                    '/sasisopa/preparacion-emergencias/simulacro/resumen/get/' +

                    idPrograma
                );

            if(response.data.success){

                this.resumenSimulacro.resumen =
                    response.data.data?.resumen ?? '';
            }

            this.resumenModal.show();

        } catch(error){

            this.notify(
                'error',
                'Error al obtener resumen'
            );
        }
    },

    validarResumen()
    {
        let valido = true;

        this.errors.resumen.resumen =
            false;

        if(
            !this.resumenSimulacro.resumen ||
            !this.resumenSimulacro.resumen.trim()
        ){

            this.errors.resumen.resumen =
                true;

            valido = false;
        }

        return valido;
    },

    async guardarResumen()
    {
        if(!this.validarResumen()){

            this.notify(
                'error',
                'Completa los campos obligatorios'
            );

            return;
        }

        const res =
            await this.createAction({

                url:
                '/sasisopa/preparacion-emergencias/simulacro/resumen/create',

                data: {

                    id_programa:
                        this.idProgramaResumen,

                    resumen:
                        this.resumenSimulacro.resumen
                },
                table:'#table-programa-simulacro'
            });

        if(!res?.success){

            return;
        }

        this.resumenModal?.hide();
    },

    abrirEvaluacion(idPrograma)
    {
        if (!this.evaluacionModal) return;

        this.idProgramaEvaluacion =
            idPrograma;

        this.evaluacion = {

            archivo: null
        };

        this.errors.evaluacion.archivo =
            false;

        const file =
            document.getElementById(
                'archivoEvaluacion'
            );

        if(file){

            file.value = '';
        }

        this.evaluacionModal.show();
    },

    validarEvaluacion()
    {
        let valido = true;

        this.errors.evaluacion.archivo =
            false;

        if(!this.evaluacion.archivo){

            this.errors.evaluacion.archivo =
                true;

            valido = false;
        }

        return valido;
    },

    async guardarEvaluacion()
    {
        if(
            !this.validarEvaluacion()
        ){

            this.notify(
                'error',
                'Selecciona un archivo PDF'
            );

            return;
        }

        try {

            const formData =
                new FormData();

            formData.append(

                'id_programa',

                this.idProgramaEvaluacion
            );

            formData.append(

                'archivo',

                this.evaluacion.archivo
            );

            const res =
                await this.createAction({

                    url: '/sasisopa/preparacion-emergencias/simulacro/evaluacion/create',
                    data: formData,
                    table:'#table-programa-simulacro'
                });

            if(!res?.success){

                return;
            }

            this.evaluacionModal?.hide();

            this.evaluacion.archivo =
                null;

            document.getElementById(
                'archivoEvaluacion'
            ).value = '';


        } catch(error){

            this.notify(
                'error',
                'Error al guardar evaluación'
            );
        }
    },

    limpiarBuscar(){
        Object.keys(this.errorsBuscar).forEach(k => this.errorsBuscar[k] = false);
    },

    openBuscarModal(){
        this.modalBuscar?.show();
    },

    validateBuscar() {
        Object.keys(this.errorsBuscar).forEach(k => this.errorsBuscar[k] = false);
        let valid = true;

        if (!this.filtro.year) {
        this.errorsBuscar.year = true;
        valid = false;
        }

        return valid;
    },

     async buscar(){

        if (!this.modalBuscar) return;

        if (!this.validateBuscar()) {
            this.notify('error', 'Completa todos los campos obligatorios');
            return;
        }

        const url = '/sasisopa/preparacion-emergencias/simulacro/datatable'
            + '?year=' + this.filtro.year
            + '&mes=' + this.filtro.mes;

        const mes = Number(this.filtro.mes);
        this.periodoBuscado = mes
            ? `${new Intl.DateTimeFormat('es-MX', { month: 'long' }).format(new Date(2000, mes - 1, 1))} ${this.filtro.year}`
            : String(this.filtro.year);

            table1
            .ajax
            .url(url)
            .load();

            this.modalBuscar?.hide();

            this.pdfUrl = '/sasisopa/preparacion-emergencias/simulacro/pdf?year=' + this.filtro.year + '&mes=' + this.filtro.mes;

    },

    }));

});
