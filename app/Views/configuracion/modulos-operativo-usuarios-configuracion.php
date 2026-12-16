<div id="container" class="mt-4 mb-4" x-data="{ ...actions(), ...modulosUsuariosOperativoForm()}" data-id="<?=$idUsuario?>" >

<?php
echo !empty($permisos['crear']) ? '
<div class="row">
<div class="col-12 mb-4">
<button class="btn bg-primary-subtle text-primary float-end" @click="openNuevo()">
<i class="ti ti-plus"></i> Nuevo
</button>
</div>
</div>
' : '';
?>
 
<div class="datatables">
<div class="table-responsive overflow-x-auto overflow-y-hidden">
<table id="table-modulos-operativo-usuarios-configuracion" class="table table-striped table-bordered mb-0 text-nowrap align-middle">
<tbody></tbody>
</table>
</div>
</div>

<!---------- MODAL CREAR / EDITAR ---------->
<div class="modal fade" id="nuevo" x-ref="modalNuevo" tabindex="-1" aria-labelledby="cfg-registro-titulo" aria-hidden="true">

<div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
<div class="modal-content">

<!-- HEADER -->
<div class="modal-header modal-colored-header bg-primary text-white">
<h2 id="cfg-registro-titulo" class="modal-title h5 mb-0 text-white"><i class="ti ti-shield-check me-1" aria-hidden="true"></i><span x-text="mode !== 'edit' ? 'Nuevo permiso de módulo' : 'Editar permiso de módulo'"></span></h2>
<button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar" @click="resetModal()"></button>
</div>

<!-- BODY -->
<div class="modal-body">

<!-- MÓDULO -->
<label class="form-label" for="selectModulo"><span class="text-danger" aria-hidden="true">*</span> Módulo:</label>
<div class="select2-modal-field is-select2-pending mb-3" x-ref="moduloWrapper" :class="errors.modulo ? 'is-invalid' : ''">

<select id="selectModulo" aria-required="true" x-ref="selectModulo" x-model="modulo_id" data-width="100%">
<option value="">Selecciona una opción...</option>
<template x-for="m in modulos" :key="m.id">
<option :value="m.id" x-text="m.nombre"></option>
</template>
</select>
</div>

<!-- PERMISOS -->
<label class="form-label mt-1 mb-3">Permisos:</label>

<div class="row">
<div class="col-6 mb-3">
<div class="form-check">
<input class="form-check-input" type="checkbox" id="leer" x-ref="check_leer">
<label class="form-check-label" for="leer">Leer</label>
</div>
</div>

<div class="col-6 mb-3">
<div class="form-check">
<input class="form-check-input" type="checkbox" id="crear" x-ref="check_crear">
<label class="form-check-label" for="crear">Crear</label>
</div>
</div>

<div class="col-6 mb-3">
<div class="form-check">
<input class="form-check-input" type="checkbox" id="editar" x-ref="check_editar">
<label class="form-check-label" for="editar">Editar</label>
</div>
</div>

<div class="col-6 mb-3">
<div class="form-check">
<input class="form-check-input" type="checkbox" id="eliminar" x-ref="check_eliminar">
<label class="form-check-label" for="eliminar">Eliminar</label>
</div>
</div>

<div class="col-6 mb-3">
<div class="form-check">
<input class="form-check-input" type="checkbox" id="descargar" x-ref="check_descargar">
<label class="form-check-label" for="descargar">Descargar</label>
</div>
</div>
</div>

<!-- SUBMODULOS -->
<div x-show="modulo_id" x-transition>
<div class="mb-3" x-show="moduleConfigurable">
<label class="form-label" for="modoSubmodulos">Acceso a submódulos:</label>
<select id="modoSubmodulos" class="form-select" x-model="modoSubmodulos">
<option value="actual">Conservar configuración actual</option>
<option value="heredar">Heredar los submódulos habilitados para el puesto</option>
<option value="personalizar">Personalizar para este usuario</option>
</select>
<div class="form-text" x-show="modoSubmodulos === 'personalizar'">
Solo se mostrarán los submódulos seleccionados para este usuario.
</div>
<div class="form-text" x-show="modoSubmodulos === 'heredar'">
Se mostrarán los submódulos habilitados para el puesto del usuario.
</div>
</div>

<label class="form-label mt-1 mb-3" x-show="!moduleConfigurable || modoSubmodulos === 'personalizar'">Submódulos:</label>

<!-- LISTA DE SUBMODULOS-->
<div class="row" x-show="(!moduleConfigurable || modoSubmodulos === 'personalizar') && submodulos.length">
<template x-for="sub in submodulos" :key="sub.id">
<div class="col-6 mb-3">
<div class="form-check">
<input type="checkbox" class="form-check-input" :id="'sub_' + sub.id" :value="sub.id" x-model="submodulosSeleccionados">
<label class="form-check-label" :for="'sub_' + sub.id" x-text="sub.nombre"></label>
</div>
</div>
</template>
</div>

<!-- SIN SUBMODULOS -->
<div class="text-muted" x-show="(!moduleConfigurable || modoSubmodulos === 'personalizar') && modulo_id && !submodulos.length">El módulo no cuenta con submódulos disponibles</div>
<div class="text-muted" x-show="modulo_id && !moduleConfigurable">Este módulo conserva su configuración actual; sus submódulos se administran como antes.</div>
</div>

</div>

<!-- FOOTER -->
<div class="modal-footer">
<button type="button" class="btn bg-danger-subtle text-danger" data-bs-dismiss="modal" @click="resetModal()"><i class="ti ti-x me-1" aria-hidden="true"></i>Cancelar</button>
<button type="button" class="btn btn-success" @click="submit()" :disabled="loading">
<span x-show="!loading"><i class="ti ti-check me-1" aria-hidden="true"></i>Guardar</span>
<span x-show="loading">Guardando...</span>
</button>
</div>

</div>
</div>
</div>

</div>
