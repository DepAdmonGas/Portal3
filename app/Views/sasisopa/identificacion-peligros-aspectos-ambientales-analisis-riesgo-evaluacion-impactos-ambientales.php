<div id="container" data-elemento="2" data-herramienta="1" data-arsh-estacion="<?= (int)$estacionId ?>">

<?php if (empty($estacionId)): ?>
 
    <div id="sasisopa-empty-message"
         class="alert alert-secondary border-0 text-center text-muted py-4 mt-4">
        Debes de seleccionar una estación del menú superior para poder visualizar los elementos de SASISOPA.
    </div>

<?php else: ?>

<div class="row mt-4">
    <!-- Card 1 -->
    <div class="col-12 col-md-6 d-flex align-items-stretch mb-4">
        <a href="identificacion-peligros-aspectos-ambientales-analisis-riesgo-evaluacion-impactos-ambientales/aspectos-ambientales-pdf" 
        class="card h-100 w-100 border-0 overflow-hidden position-relative card-hover" aria-label="Descargar PDF">
            <div class="card-body p-4 pb-0 mb-0 d-flex flex-column justify-content-between ">
                <!-- Bloque Superior: Icono + Título alineados -->
                <div class="d-flex align-items-center gap-3">
                    <!-- Icono de Categoría -->
                    <div class="rounded-circle bg-primary text-white fw-bold d-flex align-items-center justify-content-center flex-shrink-0"
                         style="width: 60px; height: 60px; font-size: 1.1rem;">
                        <i class="ti ti-file-text text-white display-6"></i> 
                    </div>

                    <!-- Título alineado a la derecha y centrado verticalmente -->
                    <div class="flex-grow-1 d-flex flex-column align-items-end justify-content-center text-end h-100">
                        <h4 class="fw-bold text-dark mb-0 lh-sm">
                            Identificación y evaluación de Aspectos e Impactos Ambientales.
                        </h4>
                    </div>
                </div>
            </div>

            <!-- Pie de la tarjeta: Acción -->
            <div class="card-footer bg-transparent border-top border-light px-4 py-3 d-flex align-items-center justify-content-between text-primary fw-semibold mt-auto">
                <span class="small">Descargar documento</span>
                <div class="icon-transition">
                    <i class="ti ti-download fs-6"></i>
                </div>
            </div>
</a>
    </div>

    <!-- Card 2 -->
    <div class="col-12 col-md-6 d-flex align-items-stretch mb-4">
        <a href="identificacion-peligros-aspectos-ambientales-analisis-riesgo-evaluacion-impactos-ambientales/riesgos-peligros-pdf"
         class="card h-100 w-100 border-0 overflow-hidden position-relative card-hover" aria-label="Descargar PDF">
            <div class="card-body p-4 pb-0 mb-0 d-flex flex-column justify-content-between">
                <!-- Bloque Superior: Icono + Título alineados -->
                <div class="d-flex align-items-center gap-3">
                    <!-- Icono de Categoría -->
                    <div class="rounded-circle bg-primary text-white fw-bold d-flex align-items-center justify-content-center flex-shrink-0"
                         style="width: 60px; height: 60px; font-size: 1.1rem;">
                        <i class="ti ti-file-text text-white display-6"></i> 
                    </div>

                    <!-- Título alineado a la derecha y centrado verticalmente -->
                    <div class="flex-grow-1 d-flex flex-column align-items-end justify-content-center text-end h-100">
                        <h4 class="fw-bold text-dark mb-0 lh-sm">
                            Identificación y evaluación de Riesgos y Peligros para registrar el análisis.
                        </h4>
                    </div>
                </div>
            </div>

            <!-- Pie de la tarjeta: Acción -->
            <div class="card-footer bg-transparent border-top border-light px-4 py-3 d-flex align-items-center justify-content-between text-primary fw-semibold mt-auto">
                <span class="small">Descargar documento</span>
                <div class="icon-transition">
                    <i class="ti ti-download fs-6"></i>
                </div>
            </div>
</a>
    </div>
</div>

<div class="row">
<div class="col-md-6">

<div class="card">

<div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
    <h4 class="card-title mb-0">Análisis de Riesgo del Sector Hidrocarburos (ARSH)</h4>
    <?php if (!empty($permisos['crear'])): ?>
        <button type="button" id="nuevo-arsh" class="btn bg-primary-subtle text-primary" data-bs-toggle="modal" data-bs-target="#modalArsh">
            <i class="ti ti-plus" aria-hidden="true"></i> Nuevo
        </button>
    <?php endif; ?>
</div>


<div class="card-body pb-2">



<div class="datatables">
<div class="table-responsive overflow-y-hidden overflow-x-auto">
<table id="table-lista-analisis-riesgo" class="table table-striped table-bordered text-nowrap align-middle portal-table portal-table--selectable">
<thead>
<tr>
<th>#</th>
<th>Fecha</th>
<th>Descripción</th>
<th class="text-center">
<a class="text-muted"><i class="ti ti-dots-vertical fs-6"></i></a>
</th>
</tr>
</thead>
<tbody></tbody>
</table>
</div>
</div>

</div>
</div>

</div>

<div class="col-md-6">

<div class="card">

<div class="card-header">
<div class="row align-items-center">
<div class="col-12 col-md-9">
<h4 class="card-title mb-0">Fo.ADMONGAS.010 (Registro de la atención y el seguimiento a la comunicación interna y externa.)</h4>

</div>
<div x-data="{ ...actions(), ...listaasistenciaForm() }"
class="col-12 col-md-3 d-grid text-end mt-3 mt-md-0">
<?= 
!empty($permisos['crear']) ? 
'<button type="button" class="btn bg-primary-subtle text-primary" @click="crearAsistencia()">
<i class="ti ti-plus"></i> Nuevo
</button>' 
: '' 
?>   

</div>  
</div>
</div>

<div class="card-body pb-2">
<!----------------HEADER DE FO ADMONGAS 010 (REGISTRO DE LA ATENCION Y EL SEGUIMIENTO)---------->
<div class="datatables">
<div class="table-responsive overflow-x-auto overflow-y-hidden">
<table id="table-lista-asistencia" class="table table-bordered table-striped mb-0 text-nowrap align-middle">
<thead>
<tr>
<th>#</th>
<th>Fecha</th>
<th>Estatus</th>
<th class="text-center">
<a class="text-muted"><i class="ti ti-dots-vertical fs-6"></i></a>
</th>
</tr>
</thead>
<tbody></tbody>
</table>
</div>
</div>

</div>
</div>


</div>

</div>

<?php if (!empty($permisos['crear']) || !empty($permisos['editar'])): ?>
    <?php \App\Core\View::renderPartial('sasisopa/analisis-riesgo-formulario'); ?>
<?php endif; ?>
    <?php endif; ?>


</div>

<div class="modal fade"
id="anexos"
tabindex="-1"
data-bs-backdrop="static"
data-bs-keyboard="false"
x-data="{ ...actions(), ...anexosForm() }"
@open-edit.window="getEdit($event.detail)">

<div class="modal-dialog modal-dialog-scrollable modal-lg modal-dialog-centered">
<div class="modal-content">

<!-- HEADER -->
<div class="modal-header modal-colored-header bg-primary text-white">
<h4 class="modal-title text-white"> 
<i class="ti ti-chart-bar"></i>
Análisis de riesgo Anexos
</h4>

<button type="button" 
class="btn-close btn-close-white"
data-bs-dismiss="modal">
</button>
</div>

<!-- BODY -->
<div class="modal-body">

<!-- LOADING -->
<div x-show="loading" class="text-center py-3">
Cargando...
</div>

<!-- CONTENIDO -->
<div x-show="!loading">

<div class="pb-2">
<div style="font-size: 1.2em;">
<b>Fecha:</b> <span x-text="fecha"></span>
</div>

<div style="font-size: 1.2em;">
<b>Descripción:</b> <span x-text="descripcion"></span>
</div>
</div>

<div class="datatables">
<div class="table-responsive"> 
<table class="table table-bordered table-striped table-hover">
<thead>
<tr>
<th>Descripción</th>
<th width="32"><i class="ti ti-download fs-6 text-muted"></i></th>
</tr>
</thead>

<tbody>

<!-- SI HAY DATOS -->
<template x-if="anexos.length > 0">
<template x-for="anexo in anexos" :key="anexo.id">
<tr>
<td x-text="anexo.descripcion"></td>
<td class="text-center">
<a :href="anexo.documento_url || '#'"
   :class="{ 'disabled': !anexo.documento_disponible }"
   :aria-disabled="anexo.documento_disponible ? 'false' : 'true'"
   :aria-label="anexo.documento_disponible ? 'Descargar PDF' : 'Archivo no disponible'"
   @click.prevent="true">
<i :class="anexo.documento_disponible ? 'ti ti-download text-danger fs-6' : 'ti ti-file-off text-muted fs-6'"></i>
</a>
</td>
</tr>
</template>
</template>

<!-- SIN DATOS -->
<template x-if="anexos.length === 0">
<tr>
<td colspan="2" class="text-center text-muted">
No se encontró información para mostrar.
</td>
</tr>
</template>

</tbody>
</table>
</div>
</div>

</div>
</div>
<!-- FOOTER -->
<div class="modal-footer">
<div class="row g-0 ms-auto w-100 justify-content-end">
    <div class="col-12 col-md-auto d-grid">
<button type="button"
class="btn bg-danger-subtle text-danger"
data-bs-dismiss="modal">
<i class="ti ti-x"></i> Cancelar
</button>
    </div>
</div>


</div>


</div>
</div>

<!-- ------------------------- -->
<!-- inicio offcanvas -------- -->
<div class="offcanvas offcanvas-end" tabindex="-1" id="offcanvasHelp" aria-labelledby="offcanvasHelpLabel">
<div class="offcanvas-header">
<h5 class="offcanvas-title" id="offcanvasExampleLabel">
Bienvenido al elemento 2. IDENTIFICACIÓN DE PELIGROS Y ASPECTOS AMBIENTALES, ANÁLISIS DE RIESGO Y EVALUACIÓN DE IMPACTOS AMBIENTALES, del Sistema de Administración
</h5>
<button type="button" class="btn-close text-reset" data-bs-dismiss="offcanvas" aria-label="Close"></button>
</div>
<div class="offcanvas-body fs-4">

<p >
En este apartado podrás consultar las matrices para la identificación de aspectos e impactos ambientales así 
como la de Riesgos y peligros dela estación de servicio.
</p>

<hr>

<label class="fw-bold">Como hacerlo:</label>
<ul class="list-group list-group-flush">
<li class="list-group-item disabled">Da clic en recuadro Identificación y evaluación de Aspectos e Impactos Ambientales para visualizar la matriz </li>
<li class="list-group-item disabled">Da clic en el recuadro Identificación y evaluación de Riesgos y Peligros para registrar el análisis para visualizar la matriz</li>
</ul>

<hr>

<label class="fw-bold">Responsables:</label>
<p>Recuerda que es responsabilidad del <label class="text-danger fw-bold">Representante Técnico</label> (RT), <label class="text-danger fw-bold">Gerente de la Estación</label> dar a conocer los aspectos ambientales significativos a todo el personal de la estación de servicio puede ser mediante trípticos, capacitaciones o enviando comunicados mediante el elemento numero 7. COMUNICACIÓN, PARTICIPACIÓN Y CONSULTA.</p>

<small>Nota:<br>
Recuerda que para aquellos riesgos y peligros significativos se deben generar e implementar medidas de mitigación.
</small>

</div>
</div>
<!-- ------------------------- -->
<!-- fin offcanvas -------- -->
