document.addEventListener('DOMContentLoaded', () => {
    const modal = document.getElementById('modalArsh');
    if (!modal) return;

    const formulario = document.getElementById('formArsh');
    const titulo = document.getElementById('textoTituloArsh');
    const iconoTitulo = document.getElementById('iconoTituloArsh');
    const documentoObligatorio = document.getElementById('documentoArshObligatorio');
    const error = document.getElementById('errorArsh');
    const ayuda = document.getElementById('ayudaDocumentoArsh');
    const guardar = formulario.querySelector('button[type="submit"]');
    const { fecha, descripcion, documento } = formulario.elements;
    const campos = [fecha, descripcion, documento];
    const tabla = $('#table-lista-analisis-riesgo');
    const idEstacion = modal.closest('[data-arsh-estacion]').dataset.arshEstacion;

    function mostrarError(mensaje) {
        error.textContent = mensaje;
        error.classList.toggle('d-none', !mensaje);
    }

    function marcarCampo(campo, invalido) {
        campo.classList.toggle('is-invalid', invalido);
        campo.setAttribute('aria-invalid', String(invalido));
    }

    function validarCampo(campo) {
        const invalido = !campo.validity.valid || (campo === descripcion && !campo.value.trim());
        marcarCampo(campo, invalido);
        return !invalido;
    }

    for (const campo of campos) {
        campo.addEventListener(campo === documento ? 'change' : 'input', () => {
            if (campo.classList.contains('is-invalid')) validarCampo(campo);
        });
    }

    modal.addEventListener('show.bs.modal', event => {
        const boton = event.relatedTarget;
        const editando = boton?.classList.contains('editar-arsh');
        const fila = editando ? tabla.DataTable().row(boton.closest('tr')).data() : null;
        if (guardar.disabled || (editando && !fila)) {
            event.preventDefault();
            return;
        }

        formulario.reset();
        mostrarError('');
        campos.forEach(campo => marcarCampo(campo, false));
        titulo.textContent = fila ? 'Editar análisis de riesgo' : 'Nuevo análisis de riesgo';
        iconoTitulo.classList.toggle('ti-plus', !fila);
        iconoTitulo.classList.toggle('ti-edit', Boolean(fila));
        formulario.elements.id.value = fila?.id ?? 0;
        fecha.value = fila?.fecha ?? '';
        descripcion.value = fila?.descripcion ?? '';
        documento.required = !fila;
        documentoObligatorio.hidden = Boolean(fila);
        ayuda.textContent = fila
            ? 'Selecciona un PDF de hasta 10 MB si deseas reemplazar el documento.'
            : 'Selecciona el documento del análisis (PDF de hasta 10 MB).';
    });

    modal.addEventListener('hide.bs.modal', event => {
        if (guardar.disabled) event.preventDefault();
    });

    formulario.addEventListener('submit', async event => {
        event.preventDefault();
        if (guardar.disabled) return;

        mostrarError('');
        const errores = campos.filter(campo => !validarCampo(campo));
        if (errores.length > 0) {
            window.Notify.error('Completa los campos obligatorios.');
            errores[0].focus();
            return;
        }

        const datos = new FormData(formulario);
        datos.set('id_estacion', idEstacion);
        guardar.disabled = true;
        try {
            const { data } = await axios.post('/sasisopa/analisis-riesgo/guardar', datos);
            if (!data.success) {
                mostrarError(data.message || 'No se pudo guardar el análisis.');
                return;
            }

            guardar.disabled = false;
            bootstrap.Modal.getInstance(modal).hide();
            tabla.DataTable().ajax.reload(null, false);
            window.Notify?.success(data.message);
        } catch (err) {
            mostrarError(err.response?.data?.message || 'No se pudo guardar el análisis.');
        } finally {
            guardar.disabled = false;
        }
    });
});

document.addEventListener('alpine:init', () => {

    Alpine.data('anexosForm', () => ({

        fecha: '',
        descripcion: '',
        anexos: [],
        loading: false,

        init() {

            window.addEventListener('open-anexos', (e) => {
                this.cargarAnexos(e.detail.id);
            });

        },

        async cargarAnexos(id) {

            this.loading = true;

            try {

                const res = await axios.get('/sasisopa/identificacion-peligros-aspectos-ambientales-analisis-riesgo-evaluacion-impactos-ambientales/analisis-riesgo-anexos/' + id);

                if (res.data.success) {

                    this.fecha = res.data.data.fecha;
                    this.descripcion = res.data.data.descripcion;
                    this.anexos = res.data.data.anexos;

                } else {
                    this.notify('error', res.data.message);
                }

            } catch (error) {
                this.notify('error', 'Error al cargar');
            } finally {
                this.loading = false;
            }
        }

    }));

});
