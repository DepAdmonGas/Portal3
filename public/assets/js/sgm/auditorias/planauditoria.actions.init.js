document.addEventListener('alpine:init', () => {

    Alpine.data('planauditoria', (idAuditoria) => ({

        idAuditoria,

        plan: {},

        responsables: [],

        usuarios: [],
        usuariosDisponibles: [],

        auditores: [],

        auxiliares: [],

        modalTipo: '',

        usuarioResponsable: '',

        actualizarUsuariosDisponibles() {

            const idsResponsables = this.responsables.map(
                responsable => Number(responsable.id_responsable)
            );

            this.usuariosDisponibles = this.usuarios.filter(
                usuario => !idsResponsables.includes(Number(usuario.id))
            );

        },

        formAuditor: {
            id_plan: '',
            id_usuario: '',
            categoria: '',
            nombre: '',
            area_actividad: '',
            auditorInterno: '',
        },

        

        tieneNombreAuditor() {
            return String(this.formAuditor.nombre || '').trim() !== '';
        },

        tieneAuditorInterno() {
            return String(this.formAuditor.auditorInterno || '').trim() !== '';
        },

        limpiarNombreAuditor() {
            if (this.formAuditor.auditorInterno) {
                this.formAuditor.nombre = '';
                this.errors.nombre = false;
                this.errors.auditorInterno = false;
            }
        },

        limpiarAuditorInterno() {
            if (String(this.formAuditor.nombre || '').trim() !== '') {
                this.formAuditor.auditorInterno = '';
                this.errors.nombre = false;
                this.errors.auditorInterno = false;
            }
        },

        formAuxiliar: {
            id_plan: '',
            categoria: '',
            nombre: ''
        },

        errors:{
          categoria: false,
          nombre: false,
          auditorInterno: false,
          area_actividad: false,

          hora_inicio: false,
          hora_termino: false,
          proceso: false,
          elemento_sistema: false,
          nombre_rol: false
        },

        elementos: [],

        agenda: [],

        formAgenda: {
            hora_inicio: '',
            hora_termino: '',
            proceso: '',
            elemento_sistema: '',
            nombre_rol: '',
            guia: '',
        },


        async init() {

             this.cargar();

        },

        async cargar() {

            try {

                const response = await fetch(
                    '/sgm/auditorias-internas-externas-atencion-hallazgos/plan-auditoria/' +
                    this.idAuditoria +
                    '/data',
                    {
                        method: 'GET',
                        headers: {
                            'Accept': 'application/json'
                        }
                    }
                );

                const res = await response.json();

                this.plan = res.data.plan || {};

                this.responsables = res.data.responsables || [];

                this.usuarios = res.data.usuarios || [];

                this.auditores = res.data.auditores || [];

                this.auxiliares = res.data.auxiliares || [];

                this.elementos = res.data.elementos || [];

                this.agenda = res.data.agenda || [];

                this.actualizarUsuariosDisponibles();

            } catch (error) {

                this.notify('error', 'No se incontro información');

            }

        },

        async agregarResponsable() {

          if (!this.usuarioResponsable) {
              return;
          }

          try {

              const idUsuario = this.usuarioResponsable;

              const res = await this.createAction({

                  url:
                      '/sgm/auditorias-internas-externas-atencion-hallazgos/plan-auditoria/responsable/create',

                  data: {
                      id: this.idAuditoria,
                      id_responsable: idUsuario
                  },
                  notify: false

              });

              if (res.success) {

                  this.responsables.push(res.data);

                  this.usuarioResponsable = '';

                  // Quita automáticamente el usuario del select
                  this.actualizarUsuariosDisponibles();

              }

          } catch (error) {

              console.error(error);

              this.notify(
                  'error',
                  'Error al agregar responsable'
              );

          }

        },

        async eliminarResponsable(id) {

            const resultado = await this.deleteAction({

                url: '/sgm/auditorias-internas-externas-atencion-hallazgos/plan-auditoria/responsable/delete',
                id,
                name: 'Responsable',

            });

            if (!resultado?.success) return;
            this.responsables = this.responsables.filter(
                responsable => Number(responsable.id) !== Number(id)
            );
            this.actualizarUsuariosDisponibles();

        },

        async editar(campo) {

          
            try {

            const res = await this.createAction({
                url: `/sgm/auditorias-internas-externas-atencion-hallazgos/plan-auditoria/editar`,
                data: {
                    id: this.plan.id,
                    campo: campo,
                    valor: this.plan[campo]
                  },
                  notify: false
            });

            } catch (error) {

            this.notify(
                  'error',
                  'Error al editar'
              );

            }

        },

        abrirAuditor() {

            if (!this.plan.id) {
                console.error('No existe ID del plan');
                return;
            }

            this.formAuditor = {
                id_plan: this.plan.id,
                categoria: '',
                nombre: '',
                id_usuario: '',
                area_actividad: '',
                auditorInterno: ''
            };

            this.modalTipo = 'auditor';
            this.resetErrors();

            const elemento = document.getElementById('modalPrincipal');
            const modal = bootstrap.Modal.getOrCreateInstance(elemento);

            modal.show();

        },

        async guardarAuditor() {

        try {

            if (!this.validaFormAuditor()) {

                this.notify(
                    'error',
                    'Completa todos los campos obligatorios'
                );

                return;
            }

            const res = await this.createAction({

                url:
                    '/sgm/auditorias-internas-externas-atencion-hallazgos/plan-auditoria/auditor/create',

                data: {

                    id: this.idAuditoria,

                    equipo: this.formAuditor.categoria,

                    auditor: this.formAuditor.nombre,

                    auditor_interno: this.formAuditor.auditorInterno,

                    area_actividad:
                        this.formAuditor.area_actividad

                },

                notify: false

            });

            if (res.success) {
                const auditorGuardado = res.data?.data ?? res.data ?? {};
                const auditorInterno = this.usuarios.find(
                    usuario => Number(usuario.id) === Number(this.formAuditor.auditorInterno)
                );

                this.auditores.push({
                    ...auditorGuardado,
                    nombre: String(auditorGuardado.nombre || '').trim()
                        || auditorInterno?.nombre
                        || String(this.formAuditor.nombre || '').trim(),
                    categoria: auditorGuardado.categoria || this.formAuditor.categoria,
                    area_actividad: auditorGuardado.area_actividad || this.formAuditor.area_actividad
                });

                // Limpiar formulario
                this.formAuditor = {
                    id_plan: '',
                    id_usuario: '',
                    categoria: '',
                    nombre: '',
                    area_actividad: '',
                    auditorInterno: '',
                };
              
              const elemento = document.getElementById('modalPrincipal');
              const modal = bootstrap.Modal.getOrCreateInstance(elemento);
              modal.hide();

            }

        } catch (error) {

            console.error(error);

            this.notify(
                'error',
                'Error al agregar auditor'
            );

        }

        },

        validaFormAuditor() {

            this.resetErrors();
            
            let valid = true;

            if (!this.formAuditor.categoria) {
                this.errors.categoria = true;
                valid = false;
            }

            if (!String(this.formAuditor.area_actividad || '').trim()) {
                this.errors.area_actividad = true;
                valid = false;
            }

            if (!this.tieneNombreAuditor() && !this.tieneAuditorInterno()) {
                this.errors.nombre = true;
                this.errors.auditorInterno = true;
                valid = false;
            }
          
            return valid;

        },

        async eliminarAuditor(id) {

            const resultado = await this.deleteAction({

                url: '/sgm/auditorias-internas-externas-atencion-hallazgos/plan-auditoria/auditor/delete',
                id,
                name: 'Auditor',

            });

             if (!resultado?.success) return;
             this.auditores = this.auditores.filter(
            auditor => Number(auditor.id) !== Number(id)
        );

        },

       
        abrirAuxiliar() {


            this.formAuxiliar = {
                id_plan: this.plan.id,
                categoria: '',
                nombre: ''
            };
            
            this.modalTipo = 'auxiliar';
            this.resetErrors();

            const elemento = document.getElementById('modalPrincipal');
            const modal = bootstrap.Modal.getOrCreateInstance(elemento);
            modal.show();

        },

        async guardarAuxiliar() {

        try {

         if (!this.validaFormAudxiliar()) {

                this.notify(
                    'error',
                    'Completa todos los campos obligatorios'
                );

                return;
            }

        const res = await this.createAction({

            url:
                '/sgm/auditorias-internas-externas-atencion-hallazgos/plan-auditoria/auxiliar/create',

            data: {

                id: this.idAuditoria,

                categoria:
                    this.formAuxiliar.categoria,

                nombre:
                    this.formAuxiliar.nombre.trim()

            },

            notify: false

        });


        if (res.success) {

            // Actualizar tabla inmediatamente
            this.auxiliares.push(res.data);

            // Limpiar formulario
            this.formAuxiliar = {
                id_plan: '',
                categoria: '',
                nombre: ''
            };

            const elemento = document.getElementById('modalPrincipal');
            const modal = bootstrap.Modal.getOrCreateInstance(elemento);
            modal.hide();


        }

    } catch (error) {


        this.notify(
            'error',
            'Error al agregar auxiliar'
        );

    }

        },

        validaFormAudxiliar() {

            this.resetErrors();
            
            let valid = true;

            if (!this.formAuxiliar.categoria) {
                this.errors.categoria = true;
                valid = false;
            }

            if (!this.formAuxiliar.nombre) {
                this.errors.nombre = true;
                valid = false;
            }
          
            return valid;

        },

        async eliminarAuxiliar(id) {

            try {

                const resultado = await this.deleteAction({

                    url:
                        '/sgm/auditorias-internas-externas-atencion-hallazgos/plan-auditoria/auxiliar/delete',

                    id,

                    name: 'Auxiliar',

                });

                if (!resultado?.success) return;
                // Actualizar tabla inmediatamente
                this.auxiliares = this.auxiliares.filter(
                    auxiliar =>
                        Number(auxiliar.id) !== Number(id)
                );

            } catch (error) {

                console.error(error);

                this.notify(
                    'error',
                    'Error al eliminar auxiliar'
                );

            }

        },

        abrirAgenda() {

          this.formAgenda = {
                hora_inicio: '',
                hora_termino: '',
                proceso: '',
                elemento_sistema: '',
                nombre_rol: '',
                guia: '',
            };

            this.resetErrors();
            const elemento = document.getElementById('modalAgenda');
            const modal = bootstrap.Modal.getOrCreateInstance(elemento);
            modal.show();

        },

        async guardarAgenda() {

            try {

               if (!this.validaFormAgenda()) {

                this.notify(
                    'error',
                    'Completa todos los campos obligatorios'
                );

                return;
            }

                const res = await this.createAction({

                    url: '/sgm/auditorias-internas-externas-atencion-hallazgos/plan-auditoria/agenda/create',

                    data: {
                        id: this.idAuditoria,

                        hora_inicio:
                            this.formAgenda.hora_inicio,

                        hora_termino:
                            this.formAgenda.hora_termino,

                        proceso:
                            this.formAgenda.proceso,

                        elemento_sistema:
                            this.formAgenda.elemento_sistema,

                        nombre_rol:
                            this.formAgenda.nombre_rol,

                        guia:
                            this.formAgenda.guia,
                    },

                    notify: false

                });

                if (res.success) {

                    this.agenda.push(res.data);

                    this.formAgenda = {
                        hora_inicio: '',
                        hora_termino: '',
                        proceso: '',
                        elemento_sistema: '',
                        nombre_rol: '',
                        guia: '',
                    };

                    const elemento = document.getElementById('modalAgenda');
                    const modal = bootstrap.Modal.getOrCreateInstance(elemento);
                    modal.hide();


                }

            } catch (error) {

                console.log(error);

                this.notify(
                    'error',
                    'Error al agregar agenda'
                );

            }
        },

        validaFormAgenda() {

            this.resetErrors();
            
            let valid = true;

            if (!this.formAgenda.hora_inicio) {
                this.errors.hora_inicio = true;
                valid = false;
            }

            if (!this.formAgenda.hora_termino) {
                this.errors.hora_termino = true;
                valid = false;
            }

            if (!this.formAgenda.proceso) {
                this.errors.proceso = true;
                valid = false;
            }

            if (!this.formAgenda.elemento_sistema) {
                this.errors.elemento_sistema = true;
                valid = false;
            }

            if (!this.formAgenda.nombre_rol) {
                this.errors.nombre_rol = true;
                valid = false;
            }
          
            return valid;

        },

        async eliminarAgenda(id) {

            try {

                const resultado = await this.deleteAction({

                    url:
                        '/sgm/auditorias-internas-externas-atencion-hallazgos/plan-auditoria/agenda/delete',

                    id,

                    name: 'Agenda',

                });


                if (!resultado?.success) return;
                this.agenda = this.agenda.filter(
                    agenda =>
                        Number(agenda.id) !== Number(id)
                );

            } catch (error) {

                console.error(error);

                this.notify(
                    'error',
                    'Error al eliminar agenda'
                );

            }

        },

        formatearHora(hora) {
            if (!hora) return '';

            const partes = String(hora).trim().match(/^(\d{1,2}):(\d{2})/);
            if (!partes) return hora;

            const hora24 = Number(partes[1]);
            if (hora24 < 0 || hora24 > 23) return hora;

            const sufijo = hora24 < 12 ? 'a. m.' : 'p. m.';
            const hora12 = hora24 % 12 || 12;
            return `${hora12}:${partes[2]} ${sufijo}`;
        },

        finalizar(){
           window.history.back();
        },        

        resetErrors() {

            Object.keys(this.errors).forEach(key => {
                this.errors[key] = false;
            });

        },

    }));

});
