document.addEventListener('DOMContentLoaded', () => {
    const modulo = document.getElementById('cursosCalificar');
    if (!modulo || !window.jQuery?.fn?.DataTable) return;

    const url = '/sistemas/cursos/calificar/' + modulo.dataset.year;
    const formularioLote = document.getElementById('formCalificarLote');
    const selector = document.getElementById('filtroEstacion');
    const badge = document.getElementById('filtroEstacionBadge');
    const acciones = document.getElementById('accionesCalificacion');
    const modalEstacionElemento = document.getElementById('modalCalificarEstacion');
    const modalEstacion = new bootstrap.Modal(modalEstacionElemento);
    const umbral = formularioLote.elements.umbral;
    const errorConsulta = document.getElementById('errorCalificaciones');
    const abrirLote = document.getElementById('abrirLoteCalificaciones');
    const estadoPeriodo = document.getElementById('estadoPeriodoCalificacion');
    const botonLote = document.getElementById('guardarLoteCalificaciones');
    const errorLote = document.getElementById('errorLoteCalificaciones');
    const estacionGuardada = sessionStorage.getItem('cursos-calificar-estacion');
    if ([...selector.options].some(opcion => !opcion.disabled && opcion.value === estacionGuardada)) {
        selector.value = estacionGuardada;
    }
    let consulta;
    let cursosEstacion = [];
    let guardandoLote = false;

    const texto = $.fn.dataTable.render.text();
    const sinInformacion = '<span class="text-muted">S/I</span>';
    const fecha = (campoOrden) => (valor, tipo, fila) => {
        if (tipo === 'sort' || tipo === 'type') return fila[campoOrden];
        if (tipo === 'display') return valor ? texto.display(valor) : sinInformacion;
        return valor || 'S/I';
    };

    const tabla = $('#tablaCalificaciones').DataTable({
        processing: true,
        autoWidth: false,
        order: [[5, 'desc']],
        language: { url: '/assets/libs/datatables.net/js/es-ES.json' },
        ajax: (parametros, responder) => {
            errorConsulta.classList.add('d-none');
            abrirLote.disabled = true;
            estadoPeriodo.textContent = '';
            cursosEstacion = [];
            consulta?.abort();
            consulta = $.getJSON(url + '/datos', {
                estaciones: selector.value ? [selector.value] : []
            })
                .done(respuesta => {
                    responder(respuesta);
                    if (!selector.value) return;
                    cursosEstacion = respuesta.data;
                    const completo = cursosEstacion.length > 0 && cursosEstacion.every(curso => curso.estado === 1 && curso.resultado !== null);
                    abrirLote.disabled = completo || !cursosEstacion.length;
                    if (!cursosEstacion.length) estadoPeriodo.textContent = 'Sin cursos para este periodo';
                })
                .fail((respuesta, estado) => {
                    if (estado === 'abort') return;
                    responder({ data: [] });
                    errorConsulta.textContent = respuesta.responseJSON?.message || 'No se pudieron consultar los cursos.';
                    errorConsulta.classList.remove('d-none');
                });
        },
        columns: [
            { data: 'id', className: 'text-center', width: '48px', render: texto },
            { data: 'personal', render: texto },
            { data: 'estacion', name: 'estacion', visible: !selector.value, className: 'text-center', render: texto, defaultContent: '' },
            { data: 'modulo', render: texto },
            { data: 'tema', render: texto },
            { data: 'fechaProgramadaTexto', className: 'text-center', render: fecha('fechaProgramada') },
            { data: 'fechaRealTexto', className: 'text-center', render: fecha('fechaReal') },
            {
                data: 'resultado',
                className: 'text-center',
                render: (valor, tipo) => {
                    if (tipo === 'sort' || tipo === 'type') return valor ?? -1;
                    if (valor === null) return tipo === 'display' ? sinInformacion : 'S/I';
                    return valor + '%';
                }
            },
            {
                data: 'estado',
                className: 'text-center',
                render: (estado, tipo) => {
                    const finalizado = estado === 1;
                    const etiqueta = finalizado ? 'Finalizado' : 'Pendiente';
                    return tipo === 'display'
                        ? '<span class="badge ' + (finalizado ? 'text-bg-success' : 'text-bg-danger') + '">' + etiqueta + '</span>'
                        : etiqueta;
                }
            },
            {
                data: null,
                className: 'text-center',
                orderable: false,
                searchable: false,
                defaultContent: '<button type="button" class="btn btn-sm btn-outline-primary js-calificar"><i class="ti ti-edit me-1"></i>Calificar</button>'
            }
        ]
    });

    const actualizarEstacion = () => {
        badge.textContent = selector.value ? selector.selectedOptions[0].textContent.trim() : '';
        badge.style.display = selector.value ? '' : 'none';
        acciones.classList.toggle('d-none', !selector.value);
        tabla.column('estacion:name').visible(!selector.value);
    };
    actualizarEstacion();
    selector.addEventListener('change', () => {
        sessionStorage.setItem('cursos-calificar-estacion', selector.value);
        actualizarEstacion();
        tabla.ajax.reload();
    });
    modalEstacionElemento.addEventListener('show.bs.modal', evento => {
        if (!selector.value || abrirLote.disabled || guardandoLote) {
            evento.preventDefault();
            return;
        }
        document.getElementById('estacionCalificacion').textContent = badge.textContent;
        errorLote.classList.add('d-none');
        prepararLote();
    });

    function prepararLote() {
        const conteo = document.getElementById('conteoLoteCalificaciones');
        if (!umbral.validity.valid) {
            conteo.textContent = 'Captura un límite de 0 a 100.';
            botonLote.disabled = true;
            return 0;
        }
        const limite = umbral.valueAsNumber;
        const seleccionados = cursosEstacion.filter(curso => curso.resultado !== null && curso.resultado <= limite);
        const finalizados = seleccionados.filter(curso => curso.estado === 1).length;
        conteo.textContent = seleccionados.length
            + ' (' + (seleccionados.length - finalizados) + ' pendientes y ' + finalizados + ' finalizados).';
        botonLote.disabled = guardandoLote || abrirLote.disabled || seleccionados.length === 0;
        return seleccionados.length;
    }
    umbral.addEventListener('input', prepararLote);
    modalEstacionElemento.addEventListener('hide.bs.modal', evento => {
        if (guardandoLote) evento.preventDefault();
    });

    formularioLote.addEventListener('submit', async evento => {
        evento.preventDefault();
        const cantidad = prepararLote();
        if (botonLote.disabled || !selector.value) return;

        guardandoLote = true;
        botonLote.disabled = true;
        umbral.readOnly = true;
        errorLote.classList.add('d-none');
        try {
            const respuesta = await fetch(url + '/lote', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
                },
                body: JSON.stringify({ estacion: selector.value, umbral: umbral.valueAsNumber, cantidad })
            });
            const resultado = await respuesta.json();
            if (!respuesta.ok || !resultado.success) throw new Error(resultado.message || 'No se pudo calificar el lote.');
            guardandoLote = false;
            modalEstacionElemento.addEventListener('hidden.bs.modal', () => {
                Swal.fire({ icon: 'success', title: 'Calificaciones guardadas', text: 'Cursos actualizados: ' + resultado.actualizados });
            }, { once: true });
            modalEstacion.hide();
            tabla.ajax.reload(null, false);
        } catch (error) {
            errorLote.textContent = error.message || 'No se pudo calificar el lote.';
            errorLote.classList.remove('d-none');
        } finally {
            guardandoLote = false;
            umbral.readOnly = false;
            prepararLote();
        }
    });

    const modal = new bootstrap.Modal(document.getElementById('modalCalificacion'));
    const formulario = document.getElementById('formCalificacion');
    const errorGuardar = document.getElementById('errorGuardarCalificacion');
    const botonGuardar = formulario.querySelector('[type="submit"]');
    let cursoSeleccionado;

    tabla.table().body().addEventListener('click', evento => {
        const boton = evento.target.closest('.js-calificar');
        if (!boton || botonGuardar.disabled || consulta?.readyState !== 4) return;
        cursoSeleccionado = tabla.row(boton.closest('tr')).data();
        if (!cursoSeleccionado) return;
        document.getElementById('estacionCalificacionIndividual').textContent = cursoSeleccionado.estacion;
        document.getElementById('detalleCalificacion').textContent =
            [cursoSeleccionado.personal, cursoSeleccionado.tema].join(' · ');
        formulario.elements.resultado.value = cursoSeleccionado.estado === 1 ? (cursoSeleccionado.resultado ?? '') : '';
        errorGuardar.classList.add('d-none');
        modal.show();
    });

    formulario.addEventListener('submit', async evento => {
        evento.preventDefault();
        if (!cursoSeleccionado || botonGuardar.disabled) return;
        botonGuardar.disabled = true;
        errorGuardar.classList.add('d-none');
        try {
            const respuesta = await fetch(url + '/curso/' + cursoSeleccionado.id, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
                },
                body: JSON.stringify({
                    resultado: formulario.elements.resultado.value,
                    estadoAnterior: cursoSeleccionado.estado,
                    resultadoAnterior: cursoSeleccionado.resultado,
                    fechaAnterior: cursoSeleccionado.fechaReal
                })
            });
            const datos = await respuesta.json();
            if (!respuesta.ok || !datos.success) throw new Error(datos.message || 'No se pudo guardar la calificación.');
            modal.hide();
            tabla.ajax.reload(null, false);
            Swal.fire({ icon: 'success', title: 'Calificación guardada', text: 'Se actualizó 1 curso.' });
        } catch (error) {
            errorGuardar.textContent = error.message || 'No se pudo guardar la calificación.';
            errorGuardar.classList.remove('d-none');
        } finally {
            botonGuardar.disabled = false;
        }
    });

});
