document.addEventListener('alpine:init', () => {
    Alpine.data('corteNuevo', (config) => ({

       /*
    =====================================
    CONFIGURACIÓN
    =====================================
    */

    modo: config.modo,          // nuevo | editar
    idReporteCre: config.idReporteCre,
    fecha: config.fecha ?? '',

    /*
    =====================================
    DATOS
    =====================================
    */

    productos: [],

    loading: false,

    saving: false,
    errorCarga: '',
    autoEstado: '',
    autoPendiente: false,
    autoTimer: null,
    autoRevision: 0,
    camposPendientes: new Map(),
    avisosPipas: [],

    /*
    =====================================
    VALIDACIONES
    =====================================
    */

    errors: {

        fecha: false,

        volumen: {}

    },

    /*
    =====================================
    INIT
    =====================================
    */

    async init(){
        try {
            if(this.modo === 'editar') await this.cargarEdicion();
            else await this.cargarBase();
            if (!this.productos.length) this.errorCarga = 'No hay productos configurados para esta estación.';
            if (this.modo === 'editar') {
                window.addEventListener('beforeunload', (event) => {
                    if (!this.autoPendiente && !this.saving) return;
                    event.preventDefault();
                    event.returnValue = '';
                });
            }
        } catch (error) {
            this.errorCarga = error.response?.data?.message || 'No fue posible cargar los productos. Intenta nuevamente.';
        }

    },

        async cargarBase(){

        this.loading = true;

        try{

            const {data} = await axios.get(
                '/sasisopa/reporte-diario/nuevo/base-reporte-diario'
            );

            if(data.success){

                this.productos = data.data;

                this.inicializarErrores();

            } else { throw new Error(data.message || 'No fue posible cargar los productos.'); }

        }finally{

            this.loading = false;

        }

    },

        async cargarEdicion(){

         this.loading = true;

        try{

            const {data} = await axios.get(

                `/sasisopa/reporte-diario/editar/base/${this.idReporteCre}/${this.fecha}`

            );

            if(data.success){

                this.productos = data.data;

                this.inicializarErrores();

            } else { throw new Error(data.message || 'No fue posible cargar los productos.'); }

        }finally{

            this.loading = false;

        }

    },

        inicializarErrores(){

        this.errors.volumen = {};

        this.productos.forEach((producto,index)=>{

            this.errors.volumen[index]={

                inicial:false,
                venta:false,
                final:false

            };

        });

    },

        agregarPipa(producto){

        producto.pipas.push({

            id:null,

            volumen:null,

            precio:null,

            costo:null,

            factura:'',

            transportista:'',

            importe:null,

            nueva:true

        });

    },

        eliminarPipa(producto,index){

        producto.pipas.splice(index,1);

    },

        calcularPrecio(pipa){

        const volumen = parseFloat(pipa.volumen);

        const importe = parseFloat(pipa.importe);

        if(!volumen || volumen<=0 || !importe){

            pipa.precio='';

            return;

        }

        pipa.precio=(importe/volumen).toFixed(2);

    },

            /*=====================================================
        =            CARGAR INFORMACIÓN BASE / EDITAR         =
        =====================================================*/

        async cargar() {

            this.loading = true;

            try {

                let url = '/sasisopa/reporte-diario/nuevo/base-reporte-diario';

                if (this.modo === 'editar') {

                    url = `/sasisopa/reporte-diario/editar/base/${this.idReporteCre}/${this.fecha}`;

                }

                const { data } = await axios.get(url);

                if (data.success) {

                    this.productos = data.data;

                    this.productos.forEach((producto, index) => {

                        this.errors.volumen[index] = {
                            inicial: false,
                            venta: false,
                            final: false
                        };

                        if (!producto.pipas) {
                            producto.pipas = [];
                        }

                        producto.pipas.forEach(pipa => {

                            this.calcularPrecio(pipa);

                        });

                    });

                }

            } finally {

                this.loading = false;

            }

        },

        /*=====================================================
        =            AGREGAR PIPA                             =
        =====================================================*/

        agregarPipa(producto) {

            producto.pipas.push({

                id: null,

                volumen: null,
                precio: null,
                costo: null,
                factura: '',
                transportista: '',
                importe: null,

                eliminar: false,
                guardar_vacia: true

            });

            this.programarAutoguardado();
            this.registrarAvisoPipa('agregada', producto.pipas[producto.pipas.length - 1]);

        },

        /*=====================================================
        =            ELIMINAR PIPA                            =
        =====================================================*/

        eliminarPipa(producto,pipa){

            /*
                Si todavía no existe en BD simplemente la quitamos
            */

            if(!pipa.id){

                if (this.saving) pipa.eliminar = true;
                else {
                    producto.pipas.splice(producto.pipas.indexOf(pipa),1);
                    this.avisosPipas = this.avisosPipas.filter(aviso => aviso.pipa !== pipa);
                    this.notify('success', 'Pipa eliminada del formulario.');
                    this.programarAutoguardado();
                    return;
                }

                this.programarAutoguardado();
                this.registrarAvisoPipa('eliminada', pipa);

                return;

            }

            /*
                Si existe la marcamos para eliminar
            */

            pipa.eliminar = true;
            this.programarAutoguardado();
            this.registrarAvisoPipa('eliminada', pipa);

        },

        /*=====================================================
        =            CALCULAR PRECIO                          =
        =====================================================*/

        calcularPrecio(pipa){

            const volumen = parseFloat(pipa.volumen);
            const importe = parseFloat(pipa.importe);

            if(!volumen || volumen<=0 || !importe){

                pipa.precio='';

                return;

            }

            pipa.precio=(importe/volumen).toFixed(2);

        },

        /*=====================================================
        =            TOTAL MERMA                             =
        =====================================================*/

        totalMerma(producto){

            let compra=0;

            producto.pipas
                .filter(p=>!p.eliminar)
                .forEach(p=>{

                    compra += parseFloat(p.volumen || 0);

                });

            return (
                parseFloat(producto.volumen.inicial || 0)
                +
                compra
                -
                parseFloat(producto.volumen.venta || 0)
                -
                parseFloat(producto.volumen.final || 0)
            ).toFixed(2);

        },

        /*=====================================================
        =            VALIDAR                                  =
        =====================================================*/

        validar(){

            let valido=true;

            this.errors.fecha=false;

            Object.keys(this.errors.volumen).forEach(index=>{

                this.errors.volumen[index].inicial=false;
                this.errors.volumen[index].venta=false;
                this.errors.volumen[index].final=false;

            });

            if(!this.fecha){

                this.errors.fecha=true;

                valido=false;

            }

            this.productos.forEach((producto,index)=>{

                if(producto.volumen.inicial==='' || producto.volumen.inicial===null){

                    this.errors.volumen[index].inicial=true;

                    valido=false;

                }

                if(producto.volumen.venta==='' || producto.volumen.venta===null){

                    this.errors.volumen[index].venta=true;

                    valido=false;

                }

                if(producto.volumen.final==='' || producto.volumen.final===null){

                    this.errors.volumen[index].final=true;

                    valido=false;

                }

            });

            if(!valido){

                this.notify(
                    'error',
                    'Complete todos los campos obligatorios.'
                );

            }

            return valido;

        },

        /*=====================================================
        =            GUARDAR                                  =
        =====================================================*/

        registrarAvisoPipa(accion, pipa) {
            if (this.modo === 'editar') {
                this.avisosPipas.push({ revision: this.autoRevision, accion, pipa });
            } else {
                this.notify('success', `Pipa ${accion} en el formulario.`);
            }
        },

        indicarCampo(input, estado) {
            if (!input || !input.parentElement) return;
            const parent = input.parentElement;
            parent.classList.add('position-relative');
            let indicador = input._reporteSaveIndicator;
            if (!indicador) {
                indicador = document.createElement('span');
                indicador.className = 'position-absolute top-50 end-0 translate-middle-y me-2 small';
                indicador.style.pointerEvents = 'none';
                indicador.setAttribute('aria-live', 'polite');
                parent.appendChild(indicador);
                input._reporteSaveIndicator = indicador;
            }
            indicador.className = 'position-absolute top-50 end-0 translate-middle-y me-2 small ' + (estado === 'error' ? 'text-danger' : 'text-success');
            indicador.textContent = estado === 'guardado' ? '✓' : estado === 'error' ? '!' : '…';
            indicador.setAttribute('aria-label', estado === 'guardado' ? 'Guardado' : estado === 'error' ? 'Error al guardar' : 'Guardando');
        },

        programarAutoguardado(event) {
            if (this.modo !== 'editar' || this.loading) return;
            if (event && !event.target?.matches('input:not([readonly])')) return;
            this.autoRevision++;
            if (event?.target?.matches('input:not([readonly])')) {
                this.camposPendientes.set(event.target, this.autoRevision);
                this.indicarCampo(event.target, 'pendiente');
            }
            this.autoPendiente = true;
            this.autoEstado = 'Cambios pendientes de guardar';
            clearTimeout(this.autoTimer);
            // Los cambios de filas se envían de inmediato; la escritura en un
            // campo conserva una pausa breve para agrupar las pulsaciones.
            this.autoTimer = setTimeout(() => this.guardarAutomatico(), event ? 900 : 0);
        },

        async guardarAutomatico() {
            if (this.saving || !this.autoPendiente || !this.productos.length) return;
            if (!this.validar()) { this.autoEstado = 'Completa los campos obligatorios para guardar.'; return; }
            this.saving = true;
            this.autoEstado = 'Guardando cambios...';
            const revision = this.autoRevision;
            const referencias = this.productos.map(p => ({ producto: p, pipas: p.pipas.slice() }));
            const payload = JSON.parse(JSON.stringify({ idReporteCre: this.idReporteCre, fecha: this.fecha, productos: this.productos }));
            try {
                const { data } = await axios.post('/sasisopa/reporte-diario/editar/update', payload, { headers: { 'X-Portal3-Skip-Action-Loader': '1' } });
                if (!data.success) throw new Error(data.message || 'No fue posible guardar los cambios.');
                (data.ids_guardados || []).forEach((guardado, i) => {
                    if (!referencias[i]) return;
                    referencias[i].producto.id = guardado.id;
                    Object.entries(guardado.pipas || {}).forEach(([j, id]) => {
                        if (referencias[i].pipas[j]) {
                            referencias[i].pipas[j].id = id;
                            referencias[i].pipas[j].guardar_vacia = false;
                        }
                    });
                });
                this.autoPendiente = revision !== this.autoRevision;
                this.camposPendientes.forEach((version, input) => {
                    if (version <= revision) { this.indicarCampo(input, 'guardado'); this.camposPendientes.delete(input); }
                });
                const avisosCompletados = this.avisosPipas.filter(aviso => aviso.revision <= revision);
                this.avisosPipas = this.avisosPipas.filter(aviso => aviso.revision > revision);
                avisosCompletados.forEach(aviso => this.notify('success', `Pipa ${aviso.accion} correctamente.`));
                this.autoEstado = this.autoPendiente ? 'Cambios pendientes de guardar' : 'Cambios guardados';
            } catch (error) {
                this.camposPendientes.forEach((version, input) => { if (version <= revision) this.indicarCampo(input, 'error'); });
                this.autoEstado = error.response?.data?.message || error.message || 'No fue posible guardar los cambios.';
                this.notify('error', this.autoEstado);
            } finally {
                this.saving = false;
                if (this.autoPendiente && revision !== this.autoRevision) this.autoTimer = setTimeout(() => this.guardarAutomatico(), 900);
            }
        },

        async submit(){

            if (this.modo === 'editar') {
                clearTimeout(this.autoTimer);
                if (this.autoPendiente) await this.guardarAutomatico();
                if (!this.autoPendiente && !this.saving) this.back();
                return;
            }

            if (this.loading || this.saving || !this.productos.length) return;

            if(!this.validar()){

                return;

            }

            this.saving = true;
            try{

                const url = this.modo==='crear'
                    ? '/sasisopa/reporte-diario/nuevo/create'
                    : '/sasisopa/reporte-diario/editar/update';

                const res = await this.createAction({

                    url,

                    data:{

                        idReporteCre:this.idReporteCre,

                        fecha:this.fecha,

                        productos:this.productos

                    }

                });

                if(res && res.success){

                    this.back();

                }

            }catch(e){

                this.notify(
                    'error',
                    e.message
                );

            } finally { this.saving = false; }

        }

    }));

});
