document.addEventListener('DOMContentLoaded', () => {
    const vista = document.getElementById('cursosProgramar');
    const selector = document.getElementById('filtroEstacion');
    if (!vista || !selector || !window.jQuery?.fn?.DataTable) return;

    const badge = document.getElementById('filtroEstacionBadge');
    const estado = document.getElementById('estadoProgramacionCursos');
    const resumen = document.getElementById('resumenProgramacionCursos');
    const error = document.getElementById('errorProgramacionCursos');
    const errorGuardar = document.getElementById('errorGuardarProgramacion');
    const abrir = document.getElementById('abrirProgramacionCursos');
    const guardar = document.getElementById('guardarProgramacionCursos');
    const todo = document.getElementById('seleccionarPersonalProgramacion');
    const conteo = document.getElementById('conteoProgramacionCursos');
    const modalElemento = document.getElementById('modalProgramacionCursos');
    const modal = bootstrap.Modal.getOrCreateInstance(modalElemento);
    const ruta = '/sistemas/cursos/programar/' + vista.dataset.year;
    const claveEstacion = 'cursos-programar-estacion';
    const formato = new Intl.NumberFormat('es-MX');
    const texto = $.fn.dataTable.render.text();
    const seleccionados = new Set();
    let elegibles = new Map();
    let consulta;
    let guardando = false;

    try {
        const guardada = sessionStorage.getItem(claveEstacion);
        if ([...selector.options].some(opcion => !opcion.disabled && opcion.value === guardada)) selector.value = guardada;
    } catch {
        // La estación se puede seleccionar aunque el navegador bloquee el almacenamiento.
    }

    mostrarContextoEstacion();
    const tabla = $('#tablaProgramacionCursos').DataTable({
        processing: true,
        autoWidth: false,
        order: [[1, 'asc']],
        language: { url: '/assets/libs/datatables.net/js/es-ES.json' },
        ajax: (parametros, responder) => {
            consultar(responder);
        },
        columns: [
            { data: 'id', width: '48px', className: 'text-center', render: texto },
            { data: 'nombre', render: texto },
            { data: 'existentes', className: 'text-center' },
            { data: 'programables', className: 'text-center' },
            { data: 'sinEspacio', className: 'text-center' },
            {
                data: 'estatus', className: 'text-center',
                render: (valor, tipo) => {
                    const activo = valor === 0;
                    const etiqueta = activo ? 'Activo' : 'Inactivo';
                    return tipo === 'display'
                        ? '<span class="badge ' + (activo ? 'text-bg-success' : 'text-bg-danger') + '">' + etiqueta + '</span>'
                        : etiqueta;
                }
            },
            {
                data: null, className: 'text-center px-0', width: '48px', orderable: false, searchable: false,
                render: (valor, tipo, persona) => {
                    if (tipo !== 'display') return '';
                    if (persona.existentes > 0 && persona.programables === 0 && persona.sinEspacio === 0) {
                        return '<i class="ti ti-school fs-6 text-success" title="Todos los cursos asignados" aria-hidden="true"></i>' +
                            '<span class="visually-hidden">Todos los cursos asignados</span>';
                    }
                    return '<input type="checkbox" class="form-check-input js-personal-programacion" aria-label="Seleccionar personal #' +
                        Number(persona.id) + '"' + (persona.programables ? '' : ' disabled') + '>';
                }
            }
        ],
        rowCallback: (fila, persona) => {
            const casilla = fila.querySelector('.js-personal-programacion');
            if (casilla) casilla.checked = seleccionados.has(persona.id);
        }
    });

    function cursosSeleccionados() {
        return [...seleccionados].reduce((total, id) => total + elegibles.get(id).programables, 0);
    }

    function actualizarSeleccion() {
        todo.disabled = elegibles.size === 0;
        todo.checked = elegibles.size > 0 && seleccionados.size === elegibles.size;
        todo.indeterminate = seleccionados.size > 0 && !todo.checked;
        abrir.disabled = seleccionados.size === 0;
        conteo.textContent = formato.format(seleccionados.size) + ' personas seleccionadas · ' +
            formato.format(cursosSeleccionados()) + ' cursos por programar';
    }

    todo.addEventListener('change', () => {
        seleccionados.clear();
        if (todo.checked) elegibles.forEach((persona, id) => seleccionados.add(id));
        tabla.draw(false);
        actualizarSeleccion();
    });

    tabla.table().body().addEventListener('change', evento => {
        const casilla = evento.target.closest('.js-personal-programacion');
        if (!casilla) return;
        const persona = tabla.row(casilla.closest('tr')).data();
        if (!persona || !elegibles.has(persona.id)) return;
        if (casilla.checked) seleccionados.add(persona.id);
        else seleccionados.delete(persona.id);
        actualizarSeleccion();
    });

    function mostrarContextoEstacion() {
        const estacion = selector.value;
        badge.textContent = estacion ? selector.selectedOptions[0].textContent.trim() : '';
        badge.style.display = estacion ? '' : 'none';
        estado.classList.toggle('d-none', Boolean(estacion));
        resumen.classList.toggle('d-none', !estacion);
    }

    async function consultar(responder) {
        consulta?.abort();
        seleccionados.clear();
        elegibles.clear();
        actualizarSeleccion();
        error.classList.add('d-none');
        const avisoFechas = document.getElementById('avisoFechasProgramacionCursos');
        avisoFechas.classList.add('d-none');
        const estacion = selector.value;
        mostrarContextoEstacion();

        if (!estacion) {
            responder({ data: [] });
            return;
        }

        consulta = new AbortController();
        const { signal } = consulta;
        try {
            const respuesta = await fetch(ruta + '/datos?' + new URLSearchParams({ estacion }), {
                headers: { Accept: 'application/json' },
                signal
            });
            const resultado = await respuesta.json();
            if (signal.aborted) return;
            if (!respuesta.ok || !resultado.success) throw new Error(resultado.message || 'No se pudo consultar el calendario.');

            elegibles = new Map(resultado.personal.filter(persona => persona.programables > 0).map(persona => [persona.id, persona]));
            avisoFechas.classList.toggle('d-none', resultado.resumen.sinEspacio === 0);
            responder({ data: resultado.personal });
            actualizarSeleccion();
        } catch (problema) {
            if (signal.aborted) return;
            responder({ data: [] });
            error.textContent = problema.message || 'No se pudo consultar el calendario.';
            error.classList.remove('d-none');
        }
    }

    selector.addEventListener('change', () => {
        try {
            sessionStorage.setItem(claveEstacion, selector.value);
        } catch {
            // El cambio se aplica en esta página aunque no se pueda guardar.
        }
        tabla.ajax.reload();
        if (selector.value) tabla.columns.adjust();
    });

    modalElemento.addEventListener('show.bs.modal', evento => {
        if (abrir.disabled || !selector.value) {
            evento.preventDefault();
            return;
        }
        document.getElementById('estacionProgramacionCursos').textContent = badge.textContent;
        document.getElementById('detalleProgramacionCursos').textContent = conteo.textContent;
        errorGuardar.classList.add('d-none');
        guardar.disabled = false;
    });
    modalElemento.addEventListener('hide.bs.modal', evento => {
        if (guardando) evento.preventDefault();
    });

    document.getElementById('formProgramacionCursos').addEventListener('submit', async evento => {
        evento.preventDefault();
        if (guardando || abrir.disabled) return;
        guardando = true;
        guardar.disabled = true;
        errorGuardar.classList.add('d-none');
        try {
            const respuesta = await fetch(ruta, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
                },
                body: JSON.stringify({ estacion: selector.value, cantidad: cursosSeleccionados(), personal: [...seleccionados] })
            });
            const resultado = await respuesta.json();
            if (!respuesta.ok || !resultado.success) {
                if (respuesta.status === 409) tabla.ajax.reload();
                throw new Error(resultado.message || 'No se pudieron programar los cursos.');
            }

            guardando = false;
            modalElemento.addEventListener('hidden.bs.modal', () => {
                const mensaje = 'Cursos programados: ' + formato.format(resultado.creados) + '.';
                if (window.Swal) Swal.fire({ title: 'Cursos programados', text: mensaje, icon: 'success' });
                else window.alert(mensaje);
            }, { once: true });
            modal.hide();
            tabla.ajax.reload(null, false);
        } catch (problema) {
            errorGuardar.textContent = problema.message || 'No se pudieron programar los cursos.';
            errorGuardar.classList.remove('d-none');
        } finally {
            guardando = false;
            guardar.disabled = abrir.disabled;
        }
    });
});
