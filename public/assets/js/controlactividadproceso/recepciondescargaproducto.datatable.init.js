document.addEventListener('DOMContentLoaded', () => {

const year = new Date().getFullYear();
const tablaFirmas = document.getElementById('table-recepcion-descarga-producto');

tablaFirmas?.addEventListener('error', (event) => {
    const imagen = event.target;
    if (!(imagen instanceof HTMLImageElement) || !imagen.matches('[data-signature-image]')) return;

    const firmaNoDisponible = document.createElement('span');
    firmaNoDisponible.className = 'd-inline-flex flex-column align-items-center text-secondary-emphasis';
    firmaNoDisponible.title = 'Sin firma registrada';
    firmaNoDisponible.setAttribute('aria-label', 'Sin firma registrada');

    const icono = document.createElement('i');
    icono.className = 'ti ti-signature-off fs-6';
    firmaNoDisponible.append(icono, document.createTextNode('Sin firma registrada'));
    imagen.replaceWith(firmaNoDisponible);
}, true);

    table1 = $('#table-recepcion-descarga-producto').DataTable({
        processing: true,
        serverSide: false,
        autoWidth: true,
        stateSave: true,
        language: {
            url: '/assets/libs/datatables.net/js/es-ES.json'
        },
        ajax: {
            url:
            '/sasisopa/control-actividades-procesos/recepcion-descarga-producto/datatable?year=' + year,
            type: 'GET',
             dataSrc: function (json) {
                permisos = json.permisos;
                if (json.success && window.recepcionDescargaProducto) {
                    window.recepcionDescargaProducto.actualizarPeriodo(json.year, json.mes);
                }
                return json.data;
            }
        },

        columns: [

            {
                data: 'folio', className: 'text-center align-middle'
            }, 
            
            {
                data: 'fecha', className: 'text-center align-middle',
                render: function(data, type) {

                    if (type === 'sort' || type === 'type') {
                        return data.sort;
                    }

                    return data.display;
                }
            },

           {
                data: 'hora_llegada',
                className: 'text-center align-middle',
                render: function(data, type) {

                    if (type === 'sort' || type === 'type') {
                        return data.sort;
                    }

                    return data.display;
                }
            },

           {
                data: 'hora_salida',
                className: 'text-center align-middle',
                render: function(data, type) {

                    if (type === 'sort' || type === 'type') {
                        return data.sort;
                    }

                    return data.display;
                }
            },
                        
            {
                data: 'placa', className: 'text-center align-middle'
            },

            {
                data: 'operador', className: 'text-center align-middle'
            },

            {
                data: 'no_factura', className: 'text-center align-middle'
            },

           {
                data: 'litros_compra',
                className: 'text-end',
                render: function(data, type) {

                    if (type === 'sort' || type === 'type') {
                        return data.sort;
                    }

                    return data.display;
                }
            },

            {
                data: 'producto',
                className: 'text-center align-middle',
                render: function(data) {

                    return `
                        <strong
                            style="color:${data.color}">
                            ${data.nombre}
                        </strong>
                    `;
                }
            },

            {
                data: 'firma_recibe',
                className: 'text-center align-middle',
                orderable: false,
                render: function(data) {

                    if (!data.firma) {
                        return `
                            <div class="d-flex flex-column align-items-center">
                                <i class="ti ti-signature-off fs-6 text-secondary-emphasis" title="Sin firma registrada" aria-label="Sin firma registrada"></i>
                                <small class="text-secondary-emphasis">Sin firma registrada</small>
                            </div>
                            <div><small>${data.nombre}</small></div>`;
                    }

                    return `
                        <img
                            data-signature-image
                            style="width:64px;max-height:40px;object-fit:contain"
                            src="${data.firma}">

                        <div>
                            <small>${data.nombre}</small>
                        </div>
                    `;
                }
            },

            {
                data: 'firma_supervisa',
                className: 'text-center align-middle',
                orderable: false,
                render: function(data) {

                    if (!data.firma) {
                        return `
                            <div class="d-flex flex-column align-items-center">
                                <i class="ti ti-signature-off fs-6 text-secondary-emphasis" title="Sin firma registrada" aria-label="Sin firma registrada"></i>
                                <small class="text-secondary-emphasis">Sin firma registrada</small>
                            </div>
                            <div><small>${data.nombre}</small></div>`;
                    }

                    return `
                        <img
                            data-signature-image
                            style="width:64px;max-height:40px;object-fit:contain"
                            src="${data.firma}">

                        <div>
                            <small>${data.nombre}</small>
                        </div>
                    `;
                }
            },

    
          
        ]
    });

    $("#table-recepcion-descarga-producto tbody").on("click", "tr", function () {

    const data = table1.row(this).data();

    if (!data) {
        return;
    }
    
    window.recepcionDescargaProducto.openModal(data, this);

    if ($(this).hasClass("selected")) {
    } else {
    table1.$("tr.selected").removeClass("selected");
    $(this).addClass("selected");
    }
    });

});
