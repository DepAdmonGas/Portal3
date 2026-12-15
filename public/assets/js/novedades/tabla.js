function novedadesTabla(elemento, { url, administrativa = false, recibir, fallar, abrir, eliminar }) {
    const escapar = $.fn.dataTable.render.text().display;
    const columnaCentrada = { className: 'text-center' };
    const indiceFecha = administrativa ? 3 : 2;
    let ultimaConsulta = 0;
    const tabla = $(elemento).DataTable({
        processing: true,
        serverSide: true,
        autoWidth: false,
        orderMulti: false,
        order: [[indiceFecha, 'desc']],
        lengthMenu: [10, 25, 50, 100],
        searchDelay: 400,
        language: {
            url: '/assets/libs/datatables.net/js/es-ES.json',
            emptyTable: administrativa ? 'Todavía no hay publicaciones' : 'Todavía no hay novedades',
        },
        async ajax(solicitud, mostrar) {
            const consulta = ++ultimaConsulta;
            try {
                const { data } = await axios.get(url, {
                    params: {
                        pagina: solicitud.start / solicitud.length + 1,
                        por_pagina: solicitud.length,
                        q: solicitud.search.value,
                        orden: solicitud.order[0]?.dir,
                        columna: solicitud.columns[solicitud.order[0]?.column]?.name,
                    },
                });
                if (consulta !== ultimaConsulta) return;
                recibir(data);
                mostrar({
                    draw: solicitud.draw,
                    recordsTotal: data.total_sin_busqueda,
                    recordsFiltered: data.total,
                    data: administrativa ? data.publicaciones : data.avisos,
                });
            } catch (error) {
                if (consulta !== ultimaConsulta) return;
                fallar(error);
                mostrar({ draw: solicitud.draw, recordsTotal: 0, recordsFiltered: 0, data: [] });
            }
        },
        columns: [
            ...(administrativa ? [{ data: 'id', name: 'id', className: 'text-center fw-bolder' }] : []),
            {
                data: 'secciones',
                name: 'publicacion',
                render: (secciones, tipo, fila) => {
                    const titulo = secciones.map(parte => escapar(parte.titulo)).join('<br>') || 'Borrador sin secciones';
                    const clases = 'btn btn-link p-0 text-center fw-semibold text-body-emphasis text-decoration-none novedades-titulo';
                    return administrativa
                        ? '<a href="' + rutaPublicacionNovedades(fila.id) + '" class="' + clases + '">' + titulo + '</a>'
                        : '<button type="button" class="' + clases + ' novedades-abrir">' + titulo + '</button>';
                },
            },
            {
                data: 'secciones',
                name: 'modulo',
                render: secciones => '<div class="novedades-etiquetas justify-content-center">' + secciones.map(parte =>
                    '<span class="badge bg-primary-subtle text-primary-emphasis">'
                    + escapar([parte.modulo, parte.version].filter(Boolean).join(' · ')) + '</span>'
                ).join('') + '</div>',
            },
            {
                name: 'fecha',
                data: fila => fila.fecha || fila.publicado_en || fila.creado_en,
                className: 'text-center',
                render: fecha => fechaNovedad(fecha),
            },
            ...(administrativa ? [{
                ...columnaCentrada,
                name: 'responsable',
                data: fila => fila.editor || fila.autor || 'Sin registro',
                render: $.fn.dataTable.render.text(),
            }] : []),
            {
                ...columnaCentrada,
                name: 'estado',
                data: null,
                render: fila => {
                    const [color, etiqueta] = administrativa
                        ? (fila.publicado_en ? ['success', 'Publicada'] : ['warning', 'Borrador'])
                        : (fila.pendiente ? ['primary', 'Sin leer'] : ['secondary', 'Leída']);
                    const clases = administrativa ? 'bg-' + color + ' text-white' : 'bg-' + color + '-subtle text-' + color + '-emphasis';
                    return '<span class="badge ' + clases + '">' + etiqueta + '</span>';
                },
            },
            {
                ...columnaCentrada,
                data: null,
                orderable: false,
                searchable: false,
                render: fila => {
                    return [
                        '<div class="dropdown dropstart">',
                        '<button type="button" class="btn btn-sm bg-transparent border-0 px-1 py-0 text-body-emphasis"',
                        ' data-bs-toggle="dropdown" aria-expanded="false" aria-label="Opciones de publicación ' + Number(fila.id) + '">',
                        '<i class="ti ti-dots-vertical fs-6" aria-hidden="true"></i></button>',
                        '<ul class="dropdown-menu"><li>',
                        administrativa ? '<button type="button" class="dropdown-item d-flex align-items-center gap-3 novedades-abrir">'
                            + '<i class="ti ti-eye fs-4" aria-hidden="true"></i>Detalle</button></li><li>' : '',
                        administrativa
                            ? '<a href="' + rutaPublicacionNovedades(fila.id) + '" class="dropdown-item d-flex align-items-center gap-3">'
                            : '<button type="button" class="dropdown-item d-flex align-items-center gap-3 novedades-abrir">',
                        '<i class="ti fs-4 ' + (administrativa ? 'ti-edit' : 'ti-eye') + '" aria-hidden="true"></i>',
                        administrativa ? 'Editar' : 'Ver publicación',
                        administrativa ? '</a></li>' : '</button></li>',
                        administrativa && eliminar ? '<li><button type="button" class="dropdown-item d-flex align-items-center gap-3 text-danger novedades-eliminar">'
                            + '<i class="ti ti-trash fs-4" aria-hidden="true"></i>Eliminar</button></li>' : '',
                        '</ul></div>',
                    ].join('');
                },
            },
        ],
    });

    $(elemento).on('click', '.novedades-abrir, .novedades-eliminar', function () {
        const fila = tabla.row(this.closest('tr')).data();
        if (!fila) return;
        const selector = this.closest('.dropdown')?.querySelector('[data-bs-toggle="dropdown"]');
        if (selector) {
            bootstrap.Dropdown.getInstance(selector)?.hide();
            selector.focus();
        }
        if (this.classList.contains('novedades-eliminar')) eliminar(fila);
        else abrir(fila);
    });

    return reiniciar => tabla.ajax.reload(null, reiniciar);
}

function novedadesHistorial() {
    let recargar;
    return {
        error: '',
        init() {
            recargar = novedadesTabla(this.$refs.tabla, {
                url: '/novedades/datos',
                recibir: () => {
                    this.error = '';
                },
                fallar: error => {
                    this.error = error.response?.data?.message || 'No fue posible consultar el historial.';
                },
                abrir: fila => this.$dispatch('abrir-novedad', { id: fila.id }),
            });
            const aviso = new URLSearchParams(window.location.search).get('aviso');
            if (aviso && /^[1-9]\d{0,19}$/.test(aviso)) {
                this.$nextTick(() => this.$dispatch('abrir-novedad', { id: aviso }));
            }
        },
        cargar(reiniciar = false) {
            recargar?.(reiniciar);
        },
    };
}
