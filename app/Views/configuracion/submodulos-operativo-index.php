<div id="container" class="mt-4 mb-4" data-id="<?=$idModulo?>">

<?php
echo !empty($permisos['crear']) ? '
<div class="row">
<div class="col-12 mb-4">
<button class="btn bg-primary-subtle text-primary float-end" data-bs-toggle="modal" data-bs-target="#nuevo">
<i class="ti ti-plus"></i> Nuevo
</button>
</div>
</div>
' : '';
?>

<div class="datatables">
<div class="table-responsive overflow-x-auto overflow-y-hidden">
<table id="table-submodulos-operativo" class="table table-striped table-bordered mb-0 text-nowrap align-middle">
<tbody></tbody>
</table>
</div>
</div> 

<!---------- MODAL AGREGAR / EDITAR MODULO ---------->
<div class="modal fade" id="nuevo" tabindex="-1" data-bs-backdrop="static" data-bs-keyboard="false" aria-labelledby="cfg-registro-titulo" aria-hidden="true"
x-data="{ ...actions(), ...submoduloOperativoForm() }" @open-edit.window="openEdit($event.detail)">

<div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
<div class="modal-content">

<!-- HEADER -->
<div class="modal-header modal-colored-header bg-primary text-white">
<h2 id="cfg-registro-titulo" class="modal-title h5 mb-0 text-white"><i class="ti ti-sitemap me-1" aria-hidden="true"></i><span x-text="mode === 'create' ? 'Nuevo submódulo' : 'Editar submódulo'"></span></h2>
<button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar" @click="resetForm()"></button>
</div>

<div class="modal-body">

<!-- NOMBRE MODULO -->
<label class="form-label" for="cfg-registro-nombre_submodulo"><span class="text-danger" aria-hidden="true">*</span> Nombre del submódulo:</label>
<input type="text" class="form-control mb-3" id="cfg-registro-nombre_submodulo" aria-required="true" x-model="nombre_submodulo" @input="errors.nombre_submodulo = false" :class="errors.nombre_submodulo ? 'is-invalid' : ''">

<!-- CLAVE -->
<label class="form-label" for="cfg-registro-clave"><span class="text-danger" aria-hidden="true">*</span> Clave:</label>
<input type="text" class="form-control mb-3" id="cfg-registro-clave" aria-required="true" x-model="clave" @input="errors.clave = false" :class="errors.clave ? 'is-invalid' : ''">

<!-- RUTA -->
<label class="form-label" for="cfg-registro-ruta"><span class="text-danger" aria-hidden="true">*</span> Ruta:</label>
<input type="text" class="form-control mb-3" id="cfg-registro-ruta" aria-required="true" x-model="ruta" @input="errors.ruta = false" :class="errors.ruta ? 'is-invalid' : ''">

<!-- ICONO -->
<label class="form-label" for="cfg-registro-icono">Icono:</label>
<input type="text" class="form-control mb-3" id="cfg-registro-icono" x-model="icono" @input="errors.icono = false" :class="errors.icono ? 'is-invalid' : ''">

</div>

<!-- FOOTER -->
<div class="modal-footer">
<button type="button" class="btn bg-danger-subtle text-danger" data-bs-dismiss="modal" @click="resetForm()"><i class="ti ti-x me-1" aria-hidden="true"></i>Cancelar</button>
<button type="button" class="btn btn-success" @click="submit()" :disabled="loading">
<span x-show="!loading"><i class="ti ti-check me-1" aria-hidden="true"></i>Guardar</span>
<span x-show="loading">Guardando...</span>
</button>
</div>

</div>
</div>
</div>

</div>


