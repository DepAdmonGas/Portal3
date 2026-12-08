document.addEventListener(
    'DOMContentLoaded',
    () => {

        const text = $.fn.dataTable.render.text();
        const columnaEstado = (data, iconoActivo, etiquetaActiva, etiquetaInactiva) => ({
            data,
            defaultContent: '',
            width: '48px',
            className: 'text-center align-middle px-0',
            orderable: false,
            searchable: false,
            render: function (activo, type) {
                const etiqueta = activo === true ? etiquetaActiva : etiquetaInactiva;
                if (type !== 'display') return etiqueta;

                const icono = activo === true ? iconoActivo : 'ti-x text-danger';
                return `<span title="${etiqueta}"><i class="ti ${icono} fs-8" aria-hidden="true"></i><span class="visually-hidden">${etiqueta}</span></span>`;
            }
        });

        $('#table-usuarios')
            .DataTable({

                processing:
                    true,

                serverSide:
                    false,

                autoWidth:
                    false,

                stateSave:
                    true,

                order: [
                    [0, 'desc']
                ],

                language: {
                    url:
                        '/assets/libs/datatables.net/js/es-ES.json'
                },


                ajax: {

                    url:
                        '/usuarios/datatable',

                    type:
                        'GET',

                    dataSrc:
                        function (json) {

                            return json.data || [];

                        }

                },


                columns: [

                    {
                        data:
                            'id',

                        width:
                            '60px',

                        className:
                            'text-center'
                    },


                    {
                        data:
                            'nombre',
                        render: text
                    },


                    {
                        data:
                            'email',
                        render: text
                    },


                    {
                        data:
                            'telefono',

                        defaultContent:
                            '',
                        render: text
                    },


                    {
                        data:
                            'puesto',

                        defaultContent:
                            '',
                        render: text
                    },


                    {
                        data:
                            'razonsocial',

                        render:
                            function (data, type) {
                                const station = data && String(data).trim() !== '' ? data : 'Todas';
                                return type === 'display' || type === 'filter' ? text.display(station) : station;
                            }
                    },


                    columnaEstado(
                        'autenticacion_dos_pasos', 'ti-auth-2fa text-info',
                        'Autenticación en dos pasos activa', 'Autenticación en dos pasos inactiva'
                    ),

                    columnaEstado(
                        'correo_verificado', 'ti-mail-check text-success',
                        'Correo verificado', 'Correo sin verificar'
                    ),

                    columnaEstado(
                        'telegram_vinculado', 'ti-brand-telegram text-primary',
                        'Telegram vinculado', 'Sin Telegram vinculado'
                    ),


                    {
                        data:
                            'estatus',

                        width:
                            '80px',

                        className:
                            'text-center',


                        render:
                            function (data) {

                                return Number(data) === 0

                                    ? `
                                        <span
                                            class="mb-1 badge text-bg-success"
                                        >
                                            Activo
                                        </span>
                                      `

                                    : `
                                        <span
                                            class="mb-1 badge text-bg-danger"
                                        >
                                            Eliminado
                                        </span>
                                      `;

                            }
                    },


                    {
                        data:
                            null,

                        width:
                            '1%',

                        orderable:
                            false,

                        searchable:
                            false,

                        className:
                            'text-center align-middle td-small',


                        render:
                            function (
                                data,
                                type,
                                row
                            ) {

                                const id = Number(row.id);
                                const nombre = text.display(row.nombre || '').replace(/"/g, '&quot;');
                                const canRecover = row.recuperacion_asistida === true;
                                const recoveryDisabledReason = Number(row.estatus) === 0
                                    ? 'Solicita la recuperación de tu cuenta a otra persona del puesto 25.'
                                    : 'La recuperación asistida requiere una cuenta activa.';


                                return `
                                    <div class="dropdown dropstart">

                                        <button
                                            type="button"
                                            data-bs-toggle="dropdown"
                                            class="btn btn-sm btn-icon text-muted"
                                            aria-expanded="false"
                                            aria-label="Más acciones"
                                        >
                                            <i
                                                class="ti ti-dots-vertical fs-6"
                                                aria-hidden="true"
                                            ></i>
                                        </button>


                                        <ul
                                            class="dropdown-menu"
                                        >

                                            <li>

                                                <a
                                                  
                                                    class="dropdown-item pointer d-flex align-items-center gap-3 btn-edit"
                                                    data-id="${id}"
                                                >
                                                    <i
                                                        class="fs-4 ti ti-edit"
                                                    ></i>

                                                    Editar
                                                </a>

                                            </li>


                                            <li ${canRecover ? '' : `title="${recoveryDisabledReason}"`}>
                                                <button type="button"
                                                    class="dropdown-item d-flex align-items-center gap-3 ${canRecover ? 'btn-recovery' : 'disabled'}"
                                                    data-id="${id}" ${canRecover ? '' : 'disabled'}>
                                                    <i class="fs-4 ti ti-key" aria-hidden="true"></i>
                                                    Recuperación asistida
                                                </button>
                                            </li>

                                            ${
                                                Number(row.estatus) === 0

                                                    ? `
                                                        <li>

                                                            <a
                                                                
                                                                class="dropdown-item pointer d-flex align-items-center gap-3 btn-delete"
                                                                data-id="${id}"
                                                                data-nombre="${nombre}"
                                                            >
                                                                <i
                                                                    class="fs-4 ti ti-trash"
                                                                ></i>

                                                                Eliminar
                                                            </a>

                                                        </li>
                                                      `

                                                    : ''
                                            }

                                        </ul>

                                    </div>
                                `;

                            }
                    }

                ]

            });

    }
);
