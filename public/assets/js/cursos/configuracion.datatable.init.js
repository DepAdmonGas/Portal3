document.addEventListener('DOMContentLoaded', () => {
    const tabla = document.getElementById('table-cursos');
    if (!tabla || !window.jQuery?.fn?.DataTable) return;

    const texto = $.fn.dataTable.render.text();
    $(tabla).DataTable({
        processing: true,
        stateSave: true,
        autoWidth: false,
        pageLength: 10,
        order: [[1, 'asc'], [0, 'asc']],
        language: { url: '/assets/libs/datatables.net/js/es-ES.json' },
        ajax: {
            url: '/cursos/datatable',
            dataSrc: respuesta => {
                if (!respuesta.success) window.Notify?.error(respuesta.message || 'No se pudieron consultar los temas.');
                return respuesta.data || [];
            }
        },
        columns: [
            { data: 'num_tema', width: '48px', className: 'text-center', render: texto },
            { data: 'modulo', render: texto },
            { data: 'titulo', render: texto },
            { data: 'categoria', className: 'text-center', defaultContent: '', render: texto },
            {
                data: 'archivo_url', width: '48px', className: 'text-center px-0', orderable: false, searchable: false,
                render: (url, tipo, fila) => {
                    if (tipo !== 'display') return '';
                    if (!url || !fila.archivo_disponible) {
                        return '<i class="ti ti-file-off text-muted fs-7" title="Archivo PDF no disponible" aria-label="Archivo PDF no disponible" role="img"></i>';
                    }
                    return `<a href="${url}" download title="Descargar curso PDF" aria-label="Descargar curso PDF"><i class="ti ti-file-type-pdf text-danger fs-7"></i></a>`;
                }
            },
            {
                data: null, width: '48px', className: 'text-center px-0', orderable: false, searchable: false,
                render: (valor, tipo, fila) => tipo === 'display'
                    ? `<div class="dropdown dropstart">
                            <button type="button" class="btn btn-link p-0 text-muted text-decoration-none" data-bs-toggle="dropdown" aria-label="Acciones del tema" aria-expanded="false"><i class="ti ti-dots-vertical fs-6"></i></button>
                            <ul class="dropdown-menu">
                                <li><button type="button" class="dropdown-item" data-editar-curso><i class="ti ti-edit me-2"></i>Editar</button></li>
                                <li><a href="/cursos/cuestionario/${Number(fila.id)}" class="dropdown-item"><i class="ti ti-list-check me-2"></i>Cuestionario</a></li>
                            </ul>
                        </div>` : ''
            }
        ]
    });
});
