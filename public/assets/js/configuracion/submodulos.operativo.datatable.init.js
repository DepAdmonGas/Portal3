
document.addEventListener('DOMContentLoaded', () => {
const idModulo = document.getElementById('container').dataset.id;

const table = $('#table-submodulos-operativo').DataTable({
processing: true,
serverSide: false,
autoWidth: false,
stateSave: true,
order: [[0, 'asc']],

language: {
url: '/assets/libs/datatables.net/js/es-ES.json'
},

ajax: {
url: '/configuracion/datatable-submodulos-operativo/idModulo/' + idModulo,
type: 'GET',
dataSrc: function (json) {
//guardas permisos globalmente
return json.data;
}
},
   
columns: [
{ title: '#', data: 'idSubmodulo', width: '60px', className: 'text-center align-middle' },
{ title: 'Nombre del Módulo', data: 'nombre', className: 'text-center align-middle'},
{ title: 'Clave', data: 'clave', className: 'text-center align-middle'},
{ title: 'Ruta', data: 'ruta', className: 'text-center align-middle'},
{ title: 'Icono', data: 'icono', className: 'text-center align-middle',
render: function (data) {
return `<i class="${data} fs-8"></i>`;
}
},
{ title: 'Estatus', data: 'estatus', width: '80px', className: 'text-center align-middle',
render: function (data) {
const estatus = Number(data);

if (!data || !data.titulo) return '';
return `
<span class="badge rounded-pill ${data.color_badge}">
${data.titulo}
</span>
`;
}
},
{
title: '<i class="ti ti-dots-vertical fs-6" aria-hidden="true"></i>',
data: null,
width: '1%',
orderable: false,
searchable: false,
className: 'text-center align-middle td-small',
render: function (data, type, row) {

const permisos = row.permisos;
let disabledEdit = permisos.disabledEdit ? 'disabled opacity-50 pointer-events-none' : '';
let disabledDelete = permisos.disabledDelete ? 'disabled opacity-50 pointer-events-none' : '';

return `
<div x-data="actions()" class="d-flex gap-1 justify-content-center">
<div class="dropdown dropstart">

<button type="button" class="btn btn-sm p-0 border-0 bg-transparent text-muted text-decoration-none shadow-none" aria-label="Acciones del submódulo" data-bs-toggle="dropdown" data-bs-display="static"><i class="ti ti-dots-vertical fs-6" aria-hidden="true"></i></button>

<ul class="dropdown-menu">

<!-- EDITAR -->
<li>
<a 
class="dropdown-item pointer d-flex align-items-center gap-2 ${disabledEdit}"
${!permisos.disabledEdit 
? `@click='$dispatch("open-edit", ${JSON.stringify(row)})'` : ''}>
<i class="fs-4 ti ti-edit"></i> Editar
</a>
</li>

<!-- ELIMINAR -->
<li>
<a
class="dropdown-item pointer d-flex align-items-center gap-2 ${disabledDelete}"
${permisos.disabledDelete ? '' : `
@click="async () => {
await deleteAction({
url: '/configuracion/delete-submodulos-operativo',
id: ${row.idSubmodulo},
name: '${row.nombre}',
table: '#table-submodulos-operativo'
});
}"
`}
>
<i class="fs-4 ti ti-trash"></i> Eliminar  
</a>
</li>

</ul>
</div>
</div>`;
}
}

]

});

$("#table-submodulos-operativo tbody").on("click", "tr", function () {
if ($(this).hasClass("selected")) {
} else {
table.$("tr.selected").removeClass("selected");
$(this).addClass("selected");
}
});

});
