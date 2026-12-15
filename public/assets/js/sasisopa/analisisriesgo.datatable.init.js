document.addEventListener('DOMContentLoaded', () => {

    const tabla = $('#table-lista-analisis-riesgo');
    if (!tabla.length) return;

    const idEstacion = Number(tabla.closest('[data-arsh-estacion]').data('arsh-estacion'));
    let permisos = {};
    tabla.DataTable({
        processing: true,
        serverSide: false,
        autoWidth: false,
        stateSave: true, 
        order: [[1, 'desc']],
        language: {
            url: '/assets/libs/datatables.net/js/es-ES.json'
        },
        ajax: {
            url: '/sasisopa/datatable-lista-analisis-riesgo',
            type: 'GET',
            dataSrc: function (json) {
                permisos = json.permisos || {};
                return json.data || [];
            }
        },
        columns: [
            { data: 'id', width: '60px', className: 'text-center' },
            {
                data: 'fecha',
                render: function (data, type) {

                    if (!data) return '';

                    const fecha = new Date(data + 'T00:00:00');

                    const fechaFormateada = fecha.toLocaleDateString('es-MX', {
                        day: 'numeric',
                        month: 'long',
                        year: 'numeric'
                    });

                    if (type === 'display' || type === 'filter') {
                        return fechaFormateada;
                    }

                    return data;
                },
                orderable: true,
                searchable: true
            },
            { data: 'descripcion', defaultContent: '', render: $.fn.dataTable.render.text() },

           {
                data: null,
                width: '1%',
                orderable: false,
                searchable: false,
                className: 'text-center align-middle td-small',
                render: function (data, type, row) {
                    if (type !== 'display') return '';
                    const id = Number(row.id);
                    const archivoDisponible = Boolean(row.documento_disponible && row.documento_url);
                    const puedeDescargar = Boolean(permisos.descargar && archivoDisponible);
                    const descarga = puedeDescargar
                        ? `href="${row.documento_url}"`
                        : 'href="#" aria-disabled="true" tabindex="-1"';
                    const etiquetaDescarga = archivoDisponible ? 'Descargar PDF' : 'Archivo no disponible';
                    const iconoDescarga = archivoDisponible ? 'ti-download' : 'ti-file-off';
                    
                    return `
                    <div x-data="actions()" class="d-flex gap-1 justify-content-center">
                        <div class="dropdown dropstart">
                            <button type="button" class="btn btn-link text-reset text-decoration-none p-0" data-bs-toggle="dropdown" aria-label="Acciones">
                                <i class="ti ti-dots-vertical fs-6"></i>
                            </button>
                            <ul class="dropdown-menu">
                                ${permisos.editar ? `<li><button type="button" class="dropdown-item editar-arsh" data-bs-toggle="modal" data-bs-target="#modalArsh">
                                    <i class="ti ti-edit me-2"></i>Editar
                                </button></li>` : ''}
                              
                                 <li>
                                    <a
                                    class="dropdown-item pointer d-flex align-items-center gap-3 ${puedeDescargar ? '' : 'disabled'}"
                                    ${descarga}
                                    aria-label="${etiquetaDescarga}">
                                        <i class="ti ${iconoDescarga} fs-6"></i>Descargar
                                    </a>
                                </li>

                                <li>
                                    <a class="dropdown-item pointer d-flex align-items-center gap-3 ${!permisos.descargar ? 'disabled' : ''}"
                                    data-bs-toggle="modal" 
                                    data-bs-target="#anexos"
                                    @click="$dispatch('open-anexos', { id: ${id} })">
                                        <i class="ti ti-file fs-6"></i>Anexos
                                    </a>
                                </li>
                                ${permisos.eliminar ? `<li><button type="button" class="dropdown-item"
                                    @click="deleteAction({ url: '/sasisopa/analisis-riesgo/eliminar', id: ${id}, name: 'ARSH #${id} (incluye sus anexos)', table: '#table-lista-analisis-riesgo', data: { id_estacion: ${idEstacion} } })">
                                    <i class="ti ti-trash me-2"></i>Eliminar
                                </button></li>` : ''}
                                
                            </ul>
                        </div>
                    </div>
                    `;
                }
            }
        ]
    });

});
