document.addEventListener('DOMContentLoaded', () => {
    const tabla = document.getElementById('tablaPersonalCursos');
    if (!tabla || !window.jQuery?.fn?.DataTable) return;

    const escapar = $.fn.dataTable.render.text();
    const selector = document.getElementById('filtroEstacion');
    const collator = new Intl.Collator('es', { sensitivity: 'base', numeric: true });
    $.fn.dataTable.ext.type.order['nombre-personal-asc'] = (a, b) => collator.compare(a, b);
    $.fn.dataTable.ext.type.order['nombre-personal-desc'] = (a, b) => collator.compare(b, a);
    const datatable = $('#tablaPersonalCursos').DataTable({
        processing: true,
        serverSide: false,
        autoWidth: false,
        stateSave: false,
        order: [[1, 'asc']],
        language: { url: '/assets/libs/datatables.net/js/es-ES.json' },
        ajax: {
            url: '/sistemas/cursos/habilitar/datos',
            type: 'GET',
            dataSrc: json => json.data || [],
            error: () => {
                if (window.Swal) {
                    Swal.fire({ icon: 'error', title: 'No se pudo consultar', text: 'No fue posible cargar el personal. Intenta nuevamente.' });
                }
            }
        },
        columns: [
            { data: 'id', className: 'text-center align-middle', width: '48px', render: escapar },
            { data: 'nombre', type: 'nombre-personal', render: escapar },
            { data: 'puesto', defaultContent: '', className: 'text-center align-middle', render: escapar },
            { data: 'estacion', name: 'estacion', visible: !selector?.value, className: 'text-center align-middle', render: escapar },
            {
                data: 'estatus',
                className: 'text-center',
                width: '96px',
                render: (estatus, type) => {
                    const activo = Number(estatus) === 0;
                    const label = activo ? 'Activo' : 'Inactivo';
                    if (type !== 'display') return label;
                    return `<span class="badge ${activo ? 'text-bg-success' : 'text-bg-danger'}">${label}</span>`;
                }
            },
            {
                data: 'id',
                className: 'text-center align-middle',
                orderable: false,
                searchable: false,
                width: '56px',
                render: (id, type) => {
                    if (type !== 'display') return '';
                    const userId = Number(id);
                    return `<a class="pointer" href="/sistemas/cursos/habilitar/${userId}" title="Consultar cursos" aria-label="Consultar cursos"><i class="ti ti-school fs-6"></i></a>`;
                }
            }
        ]
    });

    selector?.addEventListener('change', async () => {
        selector.disabled = true;
        try {
            const { data } = await axios.post('/sistemas/cursos/habilitar/filtro-estacion', {
                idEstacion: selector.value || null
            });
            if (!data?.success) throw new Error(data?.message || 'No se pudo guardar la estación.');

            const badge = document.getElementById('filtroEstacionBadge');
            if (badge) {
                if (selector.value) {
                    badge.textContent = selector.options[selector.selectedIndex].textContent.trim();
                    badge.style.display = '';
                } else {
                    badge.textContent = '';
                    badge.style.display = 'none';
                }
            }

            datatable.column('estacion:name').visible(!selector.value);
            datatable.ajax.reload();
        } catch (error) {
            if (window.Swal) {
                Swal.fire({ icon: 'error', title: 'No se pudo cambiar la estación', text: error.response?.data?.message || error.message || 'Intenta nuevamente.' });
            }
            window.location.reload();
        } finally {
            selector.disabled = false;
        }
    });
});
