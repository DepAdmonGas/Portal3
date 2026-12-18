document.addEventListener('DOMContentLoaded', () => {
    const tabla = document.getElementById('tablaCursosUsuario');
    if (!tabla) return;

    const config = document.getElementById('cursosHabilitarConfig');
    const usuarioId = Number(config?.dataset.userId);
    const csrfToken = config?.dataset.csrfToken || document.querySelector('meta[name="csrf-token"]')?.content || '';

    if (window.jQuery?.fn?.DataTable) {
        const renderTexto = $.fn.dataTable.render.text();
        const escaparHtml = renderTexto.display;
        $('#tablaCursosUsuario').DataTable({
            processing: false,
            serverSide: false,
            autoWidth: false,
            stateSave: false,
            order: [[0, 'desc']],
            columnDefs: [{ targets: [6, 7], orderable: false, searchable: false }],
            language: { url: '/assets/libs/datatables.net/js/es-ES.json' },
            ajax: {
                url: `/sistemas/cursos/habilitar/${usuarioId}/datos`,
                type: 'GET',
                dataSrc: respuesta => respuesta.data || [],
                error: () => {
                    if (window.Swal) {
                        Swal.fire({ icon: 'error', title: 'No se pudo consultar', text: 'No fue posible cargar los cursos. Intenta nuevamente.' });
                    }
                }
            },
            columns: [
                {
                    data: 'fecha_programada',
                    className: 'text-center',
                    render: (valor, tipo, fila) => ['sort', 'type'].includes(tipo)
                        ? (fila.fecha_programada_orden || '')
                        : escaparHtml(valor ?? '')
                },
                { data: 'modulo', render: renderTexto },
                { data: 'tema', render: renderTexto },
                {
                    data: 'fecha_real',
                    className: 'text-center',
                    render: (valor, tipo, fila) => ['sort', 'type'].includes(tipo)
                        ? (fila.fecha_real_orden || '')
                        : escaparHtml(valor ?? 'S/I')
                },
                {
                    data: 'resultado',
                    className: 'text-center',
                    render: (valor, tipo, fila) => ['sort', 'type'].includes(tipo)
                        ? (fila.resultado_orden ?? -1)
                        : escaparHtml(valor ?? 'S/I')
                },
                {
                    data: 'estado',
                    className: 'text-center',
                    render: (estado, tipo) => {
                        const finalizado = Number(estado) === 1;
                        const etiqueta = finalizado ? 'Finalizado' : 'Pendiente';
                        if (tipo !== 'display') return etiqueta;
                        return `<span class="badge ${finalizado ? 'text-bg-success' : 'text-bg-danger'}">${etiqueta}</span>`;
                    }
                },
                {
                    data: 'archivo_url',
                    className: 'text-center',
                    orderable: false,
                    searchable: false,
                    render: (url, tipo, fila) => {
                        if (tipo !== 'display') return '';
                        if (!fila.archivo_disponible || !url) {
                            return '<i class="ti ti-file-off text-muted" title="PDF no disponible" aria-label="PDF no disponible"></i>';
                        }
                        return `<a href="${escaparHtml(url)}" download title="Descargar material del curso" aria-label="Descargar material del curso"><i class="ti ti-file-type-pdf text-danger fs-6"></i></a>`;
                    }
                },
                {
                    data: 'id',
                    className: 'text-center',
                    orderable: false,
                    searchable: false,
                    render: (id, tipo, fila) => {
                        if (tipo !== 'display') return '';
                        const cursoId = Number(id);
                        const finalizado = Number(fila.estado) === 1;
                        if (!finalizado) return '<span class="badge text-bg-secondary">No disponible</span>';

                        const nombreCurso = escaparHtml(`${fila.modulo || ''} · ${fila.tema || ''}`);
                        return `<button type="button" class="btn btn-sm btn-outline-primary js-habilitar-curso" data-url="/sistemas/cursos/habilitar/${usuarioId}/curso/${cursoId}" data-curso="${nombreCurso}"><i class="ti ti-refresh me-1" aria-hidden="true"></i>Habilitar</button>`;
                    }
                }
            ]
        });
    }

    document.addEventListener('click', async event => {
        const boton = event.target.closest('.js-habilitar-curso');
        if (!boton) return;

        const nombreCurso = boton.dataset.curso || 'este curso';
        const confirmacion = window.Swal
            ? await Swal.fire({
                icon: 'warning',
                title: 'Habilitar curso',
                text: `Se reiniciará ${nombreCurso}: se borrarán las respuestas de la evaluación anterior y el curso quedará pendiente para iniciar de nuevo.`,
                showCancelButton: true,
                confirmButtonText: 'Sí, habilitar',
                cancelButtonText: 'Cancelar',
                confirmButtonColor: '#635bff'
            })
            : { isConfirmed: window.confirm(`Habilitar ${nombreCurso} reiniciará y borrará las respuestas anteriores. ¿Continuar?`) };

        if (!confirmacion.isConfirmed) return;

        boton.disabled = true;
        try {
            const response = await fetch(boton.dataset.url, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                },
                body: '{}'
            });
            const payload = await response.json();
            if (!response.ok || !payload.success) throw new Error(payload.message || 'No se pudo habilitar el curso.');

            if (window.Swal) {
                await Swal.fire({ icon: 'success', title: 'Curso habilitado', text: payload.message || 'El curso quedó pendiente para realizarse nuevamente.' });
            }
            window.location.reload();
        } catch (error) {
            boton.disabled = false;
            if (window.Swal) {
                Swal.fire({ icon: 'error', title: 'No se pudo habilitar', text: error.message || 'Ocurrió un error al actualizar el curso.' });
            } else {
                window.alert(error.message || 'Ocurrió un error al actualizar el curso.');
            }
        }
    });
});
