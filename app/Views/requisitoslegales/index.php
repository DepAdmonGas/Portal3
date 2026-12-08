<div id="container" data-elemento="3" data-herramienta="1"
data-module-station-key="<?= htmlspecialchars($moduleStationKey ?? '', ENT_QUOTES, 'UTF-8') ?>"
data-estacion-id="<?= (int) ($estacionId ?? 0) ?>">
<?php
/** @var array<string, array<string, int|float|string>> $requisitos */
?>


<?php if (empty($estacionId)): ?>

<div id="sasisopa-empty-message"
class="alert alert-secondary border-0 text-center text-muted py-4 mt-4">
Debes de seleccionar una estación del menú superior para poder visualizar los elementos de SASISOPA.
</div>

<?php else: ?>

<div class="text-end mt-3 mb-3">
<div class="btn-group">
<button type="button" class="btn btn-light dropdown-toggle text-dark" data-bs-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
<i class="ti ti-dots-vertical fs-4"></i>
</button>
<ul class="dropdown-menu animated rubberBand">
<li>
<a class="dropdown-item pointer" href="requisitos-legales/configuracion"><i class="ti ti-list-check"></i> Requisitos</a>
</li>
<li>
<a class="dropdown-item pointer" href="/sasisopa/requisitos-legales/calendario-pdf"><i class="ti ti-calendar"></i> Calendario</a>
</li>
<?php if ($esGestoria ?? false): ?>
<li>
<button type="button" class="dropdown-item pointer" data-bs-toggle="modal" data-bs-target="#modalCalendarioColor"><i class="ti ti-calendar-event"></i> Calendario de Requisitos Legales</button>
</li>
<?php endif; ?>
</ul>
</div>
</div>

<?php if ($esGestoria ?? false): ?>
<div class="modal fade" id="modalCalendarioColor" tabindex="-1" aria-labelledby="modalCalendarioColorLabel" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header bg-primary">
        <h5 class="modal-title text-white" id="modalCalendarioColorLabel">Color del encabezado</h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
      </div>
      <div class="modal-body">
        <p class="text-secondary mb-3">Elige el color para el encabezado del calendario.</p>
        <div class="row text-center g-2">
          <div class="col-4"><label class="w-100 border rounded p-2" for="colorCalendarioAzul" style="cursor:pointer"><span class="d-block rounded mb-2" style="height:32px;background:#0087ca"></span><input type="radio" name="colorEncabezadoCalendario" id="colorCalendarioAzul" value="0087ca" checked> Azul</label></div>
          <div class="col-4"><label class="w-100 border rounded p-2" for="colorCalendarioVerde" style="cursor:pointer"><span class="d-block rounded mb-2" style="height:32px;background:#008b52"></span><input type="radio" name="colorEncabezadoCalendario" id="colorCalendarioVerde" value="008b52"> Verde</label></div>
          <div class="col-4"><label class="w-100 border rounded p-2" for="colorCalendarioRojo" style="cursor:pointer"><span class="d-block rounded mb-2" style="height:32px;background:#da291c"></span><input type="radio" name="colorEncabezadoCalendario" id="colorCalendarioRojo" value="da291c"> Rojo</label></div>
        </div>
        <hr>
        <p class="text-secondary mb-2">Formato de descarga</p>
        <div class="form-check"><input class="form-check-input" type="radio" name="formatoCalendario" id="calendarioFormatoPredeterminado" value="predeterminada" checked><label class="form-check-label" for="calendarioFormatoPredeterminado">Predeterminada (una sola hoja extendida)</label></div>
        <div class="form-check"><input class="form-check-input" type="radio" name="formatoCalendario" id="calendarioFormatoA4" value="a4"><label class="form-check-label" for="calendarioFormatoA4">Varias hojas tamaño A4</label></div>
      </div>
      <div class="modal-footer">
        <div class="row g-0 ms-auto w-100 justify-content-end">
          <div class="col-12 col-md-auto d-grid mb-1 mb-md-0">
            <button type="button" class="btn bg-danger-subtle text-danger" data-bs-dismiss="modal">
              <i class="ti ti-x me-1"></i>Cancelar
            </button>
          </div>
          <div class="col-12 col-md-auto d-grid ms-0 ms-md-2">
            <button type="button" class="btn btn-success" onclick="descargarCalendarioRequisitosLegales()">
              <i class="ti ti-download me-1"></i>Descargar PDF
            </button>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>
<script>
function descargarCalendarioRequisitosLegales() {
  const color = document.querySelector('input[name="colorEncabezadoCalendario"]:checked')?.value;
  const formato = document.querySelector('input[name="formatoCalendario"]:checked')?.value;
  if (!color || !formato) return;
  const query = new URLSearchParams({ color, formato });
  const descarga = document.getElementById('descargarCalendarioRequisitosLegales');
  descarga.href = '/sasisopa/requisitos-legales/calendario-requisitos-legales-pdf?' + query.toString();
  descarga.click();
}
</script>
<a id="descargarCalendarioRequisitosLegales" class="d-none" data-action-loader="download" aria-label="Descargar PDF"></a>
<?php endif; ?>

<div class="row mt-1 mb-3 g-3">


<!-- Municipal -->
<div class="col-md-3 d-flex align-items-stretch">
<a href="/sasisopa/requisitos-legales/Municipal" 
class="card h-100 w-100 text-decoration-none card-hover overflow-hidden position-relative">

<div class="card-body p-4 pb-0 mb-0 d-flex flex-column justify-content-between">


<!-- Bloque Superior: Icono + Título alineados en Grid/Flex -->
<div class="d-flex align-items-start gap-3">
<!-- Icono de Categoría -->
<div class="rounded-circle bg-primary text-white fw-bold d-flex align-items-center justify-content-center flex-shrink-0"
style="width: 60px; height: 60px; font-size: 0.95rem;">
<?= $requisitos['Municipal']['Cumplimiento'].'%' ?>
</div>

<!-- Título y Número -->
<div class="flex-grow-1">
<span class="badge bg-primary-subtle text-primary fw-bold mb-3 float-end">
<?= $requisitos['Municipal']['ToReFin'].' de '.$requisitos['Municipal']['ToRe'].' Requisitos' ?>
</span>
<div class="clearfix"></div>
<h4 class="fw-bold text-dark mb-0 lh-sm float-end">
Municipal
</h4>
</div>
</div>

</div>

<!-- Pie de la tarjeta -->
            <div class="card-footer bg-transparent border-top border-light px-4 py-3 d-flex align-items-center justify-content-between text-primary fw-semibold mt-auto">
<span class="small">Ver detalle</span>
<div class="icon-transition">
<i class="ti ti-arrow-right fs-5"></i>
</div>
</div>
</a>
</div>

<!-- Estatal -->
<div class="col-md-3 d-flex align-items-stretch">
<a href="/sasisopa/requisitos-legales/Estatal" 
class="card h-100 w-100 text-decoration-none card-hover overflow-hidden position-relative">

<div class="card-body p-4 pb-0 mb-0 d-flex flex-column justify-content-between">

<!-- Bloque Superior: Icono + Título alineados en Grid/Flex -->
<div class="d-flex align-items-start gap-3">
<!-- Icono de Categoría -->
<div class="rounded-circle bg-primary text-white fw-bold d-flex align-items-center justify-content-center flex-shrink-0"
style="width: 60px; height: 60px; font-size: 0.95rem;">
<?= $requisitos['Estatal']['Cumplimiento'].'%' ?>
</div>

<!-- Título y Número -->
<div class="flex-grow-1">
<span class="badge bg-primary-subtle text-primary fw-bold mb-3 float-end">
<?= $requisitos['Estatal']['ToReFin'].' de '.$requisitos['Estatal']['ToRe'].' Requisitos' ?>
</span>
<div class="clearfix"></div>
<h4 class="fw-bold text-dark mb-0 lh-sm float-end">
Estatal
</h4>
</div>
</div>

</div>

<!-- Pie de la tarjeta -->
            <div class="card-footer bg-transparent border-top border-light px-4 py-3 d-flex align-items-center justify-content-between text-primary fw-semibold mt-auto">
<span class="small">Ver detalle</span>
<div class="icon-transition">
<i class="ti ti-arrow-right fs-5"></i>
</div>
</div>
</a>
</div>

<!-- Federal -->
<div class="col-md-3 d-flex align-items-stretch">
<a href="/sasisopa/requisitos-legales/Federal" 
class="card h-100 w-100 text-decoration-none card-hover overflow-hidden position-relative">

<div class="card-body p-4 pb-0 mb-0 d-flex flex-column justify-content-between">

<!-- Bloque Superior: Icono + Título alineados en Grid/Flex -->
<div class="d-flex align-items-start gap-3">
<!-- Icono de Categoría -->
<div class="rounded-circle bg-primary text-white fw-bold d-flex align-items-center justify-content-center flex-shrink-0"
style="width: 60px; height: 60px; font-size: 0.95rem;">
<?= $requisitos['Federal']['Cumplimiento'].'%' ?>
</div>

<!-- Título y Número -->
<div class="flex-grow-1">
<span class="badge bg-primary-subtle text-primary fw-bold mb-3 float-end">
<?= $requisitos['Federal']['ToReFin'].' de '.$requisitos['Federal']['ToRe'].' Requisitos' ?>
</span>
<div class="clearfix"></div>
<h4 class="fw-bold text-dark mb-0 lh-sm float-end">
Federal
</h4>
</div>
</div>

</div>

<!-- Pie de la tarjeta -->
            <div class="card-footer bg-transparent border-top border-light px-4 py-3 d-flex align-items-center justify-content-between text-primary fw-semibold mt-auto">
<span class="small">Ver detalle</span>
<div class="icon-transition">
<i class="ti ti-arrow-right fs-5"></i>
</div>
</div>
</a>
</div>

<!-- Varios -->
<div class="col-md-3 d-flex align-items-stretch">
<a href="/sasisopa/requisitos-legales/Varios" 
class="card h-100 w-100 text-decoration-none card-hover overflow-hidden position-relative">

<div class="card-body p-4 pb-0 mb-0 d-flex flex-column justify-content-between">

<!-- Bloque Superior: Icono + Título alineados en Grid/Flex -->
<div class="d-flex align-items-start gap-3">
<!-- Icono de Categoría -->
<div class="rounded-circle bg-primary text-white fw-bold d-flex align-items-center justify-content-center flex-shrink-0"
style="width: 60px; height: 60px; font-size: 0.95rem;">
<?= $requisitos['Varios']['Cumplimiento'].'%' ?>
</div>

<!-- Título y Número -->
<div class="flex-grow-1">
<span class="badge bg-primary-subtle text-primary fw-bold mb-3 float-end">
<?= $requisitos['Varios']['ToReFin'].' de '.$requisitos['Varios']['ToRe'].' Requisitos' ?>
</span>
<div class="clearfix"></div>
<h4 class="fw-bold text-dark mb-0 lh-sm float-end">
Varios
</h4>
</div>
</div>

</div>

<!-- Pie de la tarjeta -->
            <div class="card-footer bg-transparent border-top border-light px-4 py-3 d-flex align-items-center justify-content-between text-primary fw-semibold mt-auto">
<span class="small">Ver detalle</span>
<div class="icon-transition">
<i class="ti ti-arrow-right fs-5"></i>
</div>
</div>
</a>
</div>



</div>

<div class="mb-2"><small>Porcentaje de cumplimiento general</small></div>

<?php 
$totalRequisitos = 
$requisitos['Municipal']['ToRe'] +
$requisitos['Estatal']['ToRe'] +
$requisitos['Federal']['ToRe'] +
$requisitos['Varios']['ToRe'];

$totalCumplimiento = 
($requisitos['Municipal']['Cumplimiento'] * $requisitos['Municipal']['ToRe']) +
($requisitos['Estatal']['Cumplimiento'] * $requisitos['Estatal']['ToRe']) +
($requisitos['Federal']['Cumplimiento'] * $requisitos['Federal']['ToRe']) +
($requisitos['Varios']['Cumplimiento'] * $requisitos['Varios']['ToRe']);

$cumplimiento = $totalRequisitos > 0 
? round($totalCumplimiento / $totalRequisitos, 0) 
: 0;
?>
<div class="progress" style="height: 20px;">
<div 
class="progress-bar progress-bar-striped progress-bar-animated 
<?= $cumplimiento == 100 ? 'text-bg-success' : ($cumplimiento >= 50 ? 'text-bg-warning' : 'text-bg-danger') ?>"
role="progressbar"
aria-valuenow="<?= $cumplimiento ?>"
aria-valuemin="0"
aria-valuemax="100"
style="width: <?= $cumplimiento ?>%;">

Cumple <?= $cumplimiento ?>%

</div>
</div>

<div class="row mt-4">
<div class="col-md-7">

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
'<button type="button" class="btn bg-primary-subtle text primary"  @click="crearAsistencia()">
<i class="ti ti-plus"></i> Nuevo
</button>' 
: '' 
?>   
</div>  
</div>


</div>

<div class="card-body">

<div class="datatables">
<div class="table-responsive pb-4 overflow-x-auto overflow-y-hidden">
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
<?php endif; ?>

</div>

<!-- ------------------------- -->
<!-- inicio offcanvas -------- -->
<div class="offcanvas offcanvas-end" tabindex="-1" id="offcanvasHelp" aria-labelledby="offcanvasHelpLabel">
<div class="offcanvas-header">
<h5 class="offcanvas-title" id="offcanvasExampleLabel">
Bienvenido al elemento 3 REQUISITOS LEGALES, del Sistema de Administración
</h5>
<button type="button" class="btn-close text-reset" data-bs-dismiss="offcanvas" aria-label="Close"></button>
</div>
<div class="offcanvas-body fs-4">

<p>
Aquí vas a poder consultar, descargar e imprimir los requisitos legales aplicables a tu estación de servicio, así como también identificar el porcentaje de cumplimiento en los diferentes niveles de gobierno regulatorio.
</p>

<hr>

<label class="fw-bold">Como hacerlo:</label>
<ul class="list-group list-group-flush">
<li class="list-group-item">Da clic en el botón de Requisitos Legales</li>
<li class="list-group-item">Selecciona el nivel de gobierno para visualizar los requisitos aplicables</li>
<li class="list-group-item">Da clic en el icono PDF para visualizar o descargar</li>
</ul>

<p><small class="text-danger">* La barra indica el porcentaje de cumplimiento general de tus requisitos legales</small></p>

<hr>

<label class="fw-bold">Responsables:</label>
<p>Recuerda que es responsabilidad del <label class="text-danger fw-bold">Representante Técnico</label> (RT), <label class="text-danger fw-bold">Gerente de la Estación</label> y <label class="text-danger fw-bold">Departamento de Gestión</label> el actualizar aquellos requisitos legales que cuentes con vigencia.</p>
</div>
</div>
<!-- ------------------------- -->
<!-- fin offcanvas -------- -->
