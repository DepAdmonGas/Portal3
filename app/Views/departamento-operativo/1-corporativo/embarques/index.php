<div id="embarques-empty-message" class="alert alert-secondary border-0 text-center text-muted py-4 mt-4"<?= ($idEstacion || $modoGlobal) ? ' style="display:none"' : '' ?>>
Debes de seleccionar una estación del menú superior para poder visualizar la información de los Embarques.
</div>

<?php $mostrarDataTable = ($idEstacion || $modoGlobal) && !($multiestacion && $idEstacion === 8); ?>

<div id="embarques-content" class="mt-3 mb-4"<?= $mostrarDataTable ? '' : ' style="display:none"' ?>
data-id-year="<?= $idYear ?>"
data-id-mes="<?= $idMes ?>"
data-id-estacion="<?= $idEstacion ?>"
data-modo-global="<?= $modoGlobal ? 'true' : 'false' ?>"
data-puede-todas-estaciones="<?= $puedeTodasEstaciones ? 'true' : 'false' ?>"
data-id-mes-db="<?= $idMesDb ?? '' ?>"
data-puede-agregar="<?= $puedeAgregar ? 'true' : 'false' ?>"
data-puede-agregar-comentarios="<?= $puedeAgregarComentarios ? 'true' : 'false' ?>"
data-id-usuario="<?= $idUsuario ?>"
data-origen="<?= $origen ?>"
x-data="{ ...actions(), ...embarquesComponent() }">

<div class="row mb-3">
<div class="col-12 col-md-auto d-grid ms-md-auto">


<?php if ($esEncargadoAsistente): ?>
<button type="button" class="btn bg-primary-subtle text-primary " @click="abrirModalAgregar()"<?= $modoGlobal ? ' style="display:none"' : '' ?>>
<i class="ti ti-plus"></i> Nuevo
</button>
<?php endif; ?>

<?php if ($puedeAnalisisCompras && !$esEncargadoAsistente): ?>
<?php if ($esDireccionOperaciones): ?>
<div class="dropdown d-inline">
<button type="button" class="btn btn-light dropdown-toggle text-dark" data-bs-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
<i class="ti ti-dots-vertical fs-4"></i>
</button>
<ul class="dropdown-menu dropdown-menu-end">
<?php if ($puedeAgregar): ?>
<li<?= $modoGlobal ? ' style="display:none"' : '' ?>>
<a class="dropdown-item pointer" @click.prevent="abrirModalAgregar()">
<i class="ti ti-plus me-2"></i> Nuevo
</a>
</li>
<?php endif; ?>
<li>
<a class="dropdown-item pointer" @click.prevent="abrirAnalisisCompras()">
<i class="ti ti-chart-bar me-2"></i> Análisis de Compras
</a>
</li>
</ul>
</div>
<?php else: ?>
<button type="button" class="btn btn-info" @click.prevent="abrirAnalisisCompras()">
<i class="ti ti-chart-bar me-1"></i> Análisis de Compras
</button>
<?php endif; ?>
<?php endif; ?>


</div>
</div>

<div class="table-responsive pb-5" overflow-x-auto overflow-y-hidden>
<table id="tabla-embarques" class="table table-striped table-bordered mb-0 text-nowrap align-middle">
</table>
</div>

<?php if ($puedeAgregar || $puedeEditar): ?>
<div class="modal fade" id="modalEmbarque" tabindex="-1" data-bs-backdrop="static" data-bs-keyboard="false" x-ref="modalEmbarque">
<div class="modal-dialog modal-xl">
<div class="modal-content">
<style>
#modalEmbarque .select2-modal-field.is-invalid .select2-selection {
border-color: var(--bs-form-invalid-border-color, #dc3545) !important;
}
</style>
<div class="modal-header bg-primary">
    <h4 class="mb-0 modal-title text-white">
<i class="ti" :class="editando ? 'ti-edit' : 'ti-truck'"></i>
    <span  x-text="editando ? 'Editar embarque' : 'Nuevo   embarque'"></span>
    </h4>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
</div>


<div class="modal-body">
<h5>
ANEXO IV: Expediente de Transporte para la Reclamación de Producto
</h5>


    <div class="table-responsive overflow-x-auto overflow-y-hidden">
<table class="table table-striped table-bordered mb-0 align-middle mt-3 mb-3">
<tbody>
<tr><td class="text-start"><h6 class="fw-semibold ">La estación de servicio debe recabar la siguiente documentación:</h6></td></tr>
<tr><td class="text-start"><span class="badge bg-primary me-2">1</span>Hoja 1 <strong>"Acta de Balance (Estación)"</strong></td></tr>
<tr><td class="text-start"><span class="badge bg-primary me-2">2</span>Factura final de producto.</td></tr>
<tr><td class="text-start"><span class="badge bg-primary me-2">3</span>Nota de Embarque de Axfaltec.</td></tr>
<tr><td class="text-start"><span class="badge bg-primary me-2">4</span>Check List: <strong>"Lista de Verificación de la Descarga"</strong></td></tr>
<tr><td class="text-start"><span class="badge bg-primary me-2">5</span>Tirillas de inventarios (Veeder Root) inicial, final y de aumento.</td></tr>
<tr><td class="text-start"><span class="badge bg-primary me-2">6</span>Reporte de ventas (de ser el caso, de acuerdo con el punto 10 del checklist).</td></tr>
<tr><td class="text-start"><span class="badge bg-primary me-2">7</span>Firmas autógrafas de ambas partes.</td></tr>
</tbody>
</table>
</div>

<div class="row g-2">

<div class="col-md-4 mb-3">
<label class="form-label">* Fecha:</label>
<input type="date" class="form-control" x-model="form.fecha" @input="limpiarError('fecha')" :class="errores.fecha ? 'is-invalid' : ''">
</div>

<div class="col-md-4 mb-3">
<label class="form-label">* Embarque:</label>
<select class="form-select" x-model="form.embarque" @change="onEmbarqueChange(); limpiarError('embarque')" :class="errores.embarque ? 'is-invalid' : ''">
<option value="">Selecciona una opción...</option>
<option value="Pemex">Pemex</option>
<option value="Delivery">Delivery</option>
<option value="Pick Up">Pick Up</option>
</select>
</div>

<div class="col-md-4 mb-3">
<label class="form-label">* Producto:</label>
<select class="form-select" x-model="form.producto" @change="limpiarError('producto')" :class="errores.producto ? 'is-invalid' : ''">
<option value="">Selecciona una opción...</option>
<option value="G SUPER">G SUPER</option>
<option value="G PREMIUM">G PREMIUM</option>
<option value="G DIESEL">G DIESEL</option>
</select>
</div>

<div class="col-md-6 mb-3">
<label class="form-label">* Documento:</label>
<input type="file" class="form-control" x-ref="documento" @change="limpiarError('documento')" :class="errores.documento ? 'is-invalid' : ''">
</div>

<div class="col-md-6 mb-3">
<label class="form-label">No. Documento CV:</label>
<input type="text" class="form-control" x-model="form.documentocv">
</div>

<div class="col-md-4 mb-3">
<label class="form-label">Litros Factura:</label>
<input type="text" inputmode="decimal" class="form-control" x-model="form.importef" @input="formatearCantidad($event, 'importef')">
</div>

<div class="col-md-4 mb-3">
<label class="form-label">Precio por Litro:</label>
<input type="text" inputmode="decimal" class="form-control" x-model="form.precio_litro" @input="formatearCantidad($event, 'precio_litro')">
</div>

<div class="col-md-4 mb-3">
<label class="form-label">TAD:</label>
<select class="form-select mb-1" x-model="form.tad">
<option value="">Selecciona una opción...</option>
<option value="906 Tizayuca">906 Tizayuca</option>
<option value="904 Tuxpan">904 Tuxpan</option>
<option value="Pemex">Pemex</option>
<option value="903 Atlacomulco">903 Atlacomulco</option>
<option value="901 Vopack">901 Vopack</option>
<option value="908 Monterra">908 Monterra</option>
<option value="907 Puebla">907 Puebla</option>
<option value="907 Puebla">693 Tula, Hidalgo</option>
</select>
</div>

</div>


<div x-show="form.embarque === 'Pick Up'">
    <div class="table-responsive overflow-x-auto overflow-y-hidden">
<table class="table table-sm table-bordered">
<thead class="table-secondary">
<tr>
<th class="align-middle text-center">DESCRIPCION</th>
<th class="align-middle text-center">PDF</th>
<th class="align-middle text-center">XML</th>
</tr>
</thead>
<tbody>
<tr>
<td class="align-middle text-center bg-light">Factura</td>
<td class="align-middle text-center bg-light"><input type="file" class="form-control" x-ref="pdf"></td>
<td class="align-middle text-center bg-light"><input type="file" class="form-control" x-ref="xml"></td>
</tr>
<tr>
<td class="align-middle text-center bg-light">Comprobante de pago</td>
<td class="align-middle text-center bg-light"><input type="file" class="form-control" x-ref="comprobante_p"></td>
<td class="align-middle text-center bg-light">N/A</td>
</tr>
<tr>
<td class="align-middle text-center bg-light">Nota de credito</td>
<td class="align-middle text-center bg-light"><input type="file" class="form-control" x-ref="nc_pdf"></td>
<td class="align-middle text-center bg-light"><input type="file" class="form-control" x-ref="nc_xml"></td>
</tr>
<tr>
<td class="align-middle text-center bg-light">Complemento de pago</td>
<td class="align-middle text-center bg-light"><input type="file" class="form-control" x-ref="comPDF"></td>
<td class="align-middle text-center bg-light"><input type="file" class="form-control" x-ref="comXML"></td>
</tr>
</tbody>
</table>
</div>

</div>

<div class="row">
<div class="col-md-6 mb-3">
<label class="form-label mb-1">* Chofer:</label>
<div class="select2-modal-field is-select2-pending" :class="errores.chofer ? 'is-invalid' : ''" x-ref="choferWrapper">
<select class="form-select" x-ref="choferSelect" data-width="100%">
<option value="">Selecciona una opción...</option>
</select>
</div>
</div>

<div class="col-md-6 mb-0 mb-md-3">
<label class="form-label mb-1">* Unidad:</label>
<div class="select2-modal-field is-select2-pending" :class="errores.unidad ? 'is-invalid' : ''" x-ref="unidadWrapper">
<select class="form-select" x-ref="unidadSelect" data-width="100%">
<option value="">Selecciona una opción...</option>
</select>
</div>
</div>
</div>

<div x-show="form.embarque === 'Pick Up' || form.embarque === 'Delivery'">

<div class="row g-2">
<div class="col-md-6 mb-3">
<label class="form-label">Merma:</label>
<input type="text" inputmode="decimal" class="form-control" x-model="form.merma" @input="formatearCantidad($event, 'merma')">
</div>
<div class="col-md-6 mb-3">
<label class="form-label">Nombre del transporte:</label>
<div class="select2-modal-field is-select2-pending" x-ref="transporteWrapper">
<select class="form-select" x-ref="transporteSelect" data-width="100%">
<option value="">Selecciona una opción...</option>
</select>
</div>
</div>
</div>
</div>

</div>
<div class="modal-footer">
    <div class="row g-0 ms-auto w-100 justify-content-end">
<div class="col-12 col-md-auto d-grid me-0 me-md-2 mb-1 mb-md-0">
<button type="button" class="btn bg-danger-subtle text-danger" data-bs-dismiss="modal">
    <i class="ti ti-x"></i>
    Cancelar</button>
</div>

<div class="col-12 col-md-auto d-grid">
<button type="button" class="btn btn-success" @click="guardar()" :disabled="guardando">
    <i class="ti ti-check"></i>
<span x-text="guardando ? 'Guardando...' : 'Guardar'"></span>
</button>
</div>
    </div>




</div>
</div>
</div>
</div>
<?php endif; ?>

<div class="offcanvas offcanvas-end d-flex flex-column"
tabindex="-1"
id="modalComentarios"
style="width: 480px; max-height: 100dvh; overflow: hidden;">

<!-- HEADER -->
<div class="p-3 border-bottom d-flex align-items-center justify-content-between bg-primary flex-shrink-0">

<div class="hstack gap-3">
<div class="position-relative">
<div class="rounded-circle bg-white d-flex align-items-center justify-content-center"
style="width:48px; height:48px;">
<i class="ti ti-message-circle text-primary fs-7"></i>
</div>

<span class="position-absolute bottom-0 end-0 p-2 badge rounded-pill bg-success">
<span class="visually-hidden">online</span>
</span>
</div>

<div>
<h5 class="mb-1 text-white">COMENTARIOS</h5>
<p class="mb-0 text-white opacity-75">
Embarque #<span x-text="comentarioEmbarqueId"></span>
</p>
</div>
</div>

<button type="button"
class="btn-close btn-close-white"
data-bs-dismiss="offcanvas"></button>
</div>

<!-- BODY -->
<style>
    #modalComentarios .actividad-ticket-field {
        min-height: 62px;
        background: var(--bs-body-bg);
        font-size: .82rem;
    }
</style>
<div class="px-3 pt-3 pb-3 border-bottom flex-shrink-0"
     x-show="detalleComentarioEmbarque"
     x-cloak>
    <div class="row g-2">
        <div class="col-4">
            <div class="actividad-ticket-field border rounded-2 px-2 py-2 d-flex align-items-center gap-2 h-100">
                <span class="d-inline-flex align-items-center justify-content-center rounded bg-primary-subtle text-primary flex-shrink-0" style="width:34px;height:34px;">
                    <i class="ti ti-hash fs-6"></i>
                </span>
                <div class="flex-grow-1 overflow-hidden">
                    <div class="form-label small mb-0">#:</div>
                    <div x-text="detalleComentarioEmbarque ? detalleComentarioEmbarque.id : ''"></div>
                </div>
            </div>
        </div>
        <div class="col-8">
            <div class="actividad-ticket-field border rounded-2 px-2 py-2 d-flex align-items-center gap-2 h-100">
                <span class="d-inline-flex align-items-center justify-content-center rounded bg-primary-subtle text-primary flex-shrink-0" style="width:34px;height:34px;">
                    <i class="ti ti-calendar-event fs-6"></i>
                </span>
                <div class="flex-grow-1">
                    <div class="form-label small mb-0">Fecha:</div>
                    <div x-text="detalleComentarioEmbarque && detalleComentarioEmbarque.fecha ? detalleComentarioEmbarque.fecha : 'S/I'"></div>
                </div>
            </div>
        </div>
        <div class="col-6">
            <div class="actividad-ticket-field border rounded-2 px-2 py-2 d-flex align-items-center gap-2 h-100">
                <span class="d-inline-flex align-items-center justify-content-center rounded bg-info-subtle text-info flex-shrink-0" style="width:34px;height:34px;">
                    <i class="ti ti-truck-delivery fs-6"></i>
                </span>
                <div class="flex-grow-1 overflow-hidden">
                    <div class="form-label small mb-0">Embarque:</div>
                    <div x-text="detalleComentarioEmbarque && detalleComentarioEmbarque.embarque ? detalleComentarioEmbarque.embarque : 'S/I'"></div>
                </div>
            </div>
        </div>
        <div class="col-6">
            <div class="actividad-ticket-field border rounded-2 px-2 py-2 d-flex align-items-center gap-2 h-100">
                <span class="d-inline-flex align-items-center justify-content-center rounded bg-success-subtle text-success flex-shrink-0" style="width:34px;height:34px;">
                    <i class="ti ti-gas-station fs-6"></i>
                </span>
                <div class="flex-grow-1 overflow-hidden">
                    <div class="form-label small mb-0">Producto:</div>
                    <div x-text="detalleComentarioEmbarque && detalleComentarioEmbarque.producto ? detalleComentarioEmbarque.producto : 'S/I'"></div>
                </div>
            </div>
        </div>
    </div>
</div>
<div class="d-flex flex-column flex-grow-1 overflow-hidden" style="min-height: 0;">

<!-- CHAT WRAPPER -->
<div class="chat-box w-100 flex-grow-1 d-flex flex-column" style="min-height: 0;">

<!-- SCROLL AREA -->
<div class="chat-box-inner p-3 flex-grow-1 overflow-auto"
style="min-height: 0; overscroll-behavior: contain;"
x-ref="chatContainer">

<!-- EMPTY STATE -->
<template x-if="comentarios.length === 0 && !guardandoComentario">
<div class="d-flex flex-column align-items-center justify-content-center text-center"
style="min-height: 380px;">
<i class="ti ti-message-off text-muted mb-2"></i>
<p class="text-muted mb-0 fs-6">Sin comentarios</p>
</div>
</template>

<!-- COMMENTS LIST -->
<div class="chat-list active-chat p-2">

<template x-for="c in ordenarComentariosChat(comentarios)" :key="c.id">

<div class="d-flex mb-4"
:class="c.esMio ? 'justify-content-end' : 'justify-content-start'">

<!-- OTROS -->
<template x-if="!c.esMio">
<div class="d-flex gap-3 align-items-start">

<div class="flex-shrink-0">
<img class="rounded-circle object-fit-cover flex-shrink-0" style="width:45px;height:45px;" :src="fotoComentario(c)" alt="Foto de perfil" loading="lazy" data-profile-avatar>
</div>

<div>
<h6 class="fw-semibold mb-1"
x-text="c.usuario_nombre || 'Usuario'"></h6>

<div class="fs-3 text-muted mb-1"
x-text="c.fecha_formateada || ''"></div>

<div class="p-3 text-bg-success rounded-3 text-white mt-2"
style="max-width: 420px;"
x-text="c.comentario"></div>
</div>

</div>
</template>

<!-- MÍO -->
<template x-if="c.esMio">
<div class="d-flex flex-column align-items-end">

<div class="fs-3 text-muted mb-1 text-end"
x-text="c.fecha_formateada || ''"></div>

<div class="p-3 bg-primary text-white rounded-3 mt-2"
style="max-width: 420px;"
x-text="c.comentario"></div>

</div>
</template>

</div>

</template>

</div>


</div>
</div>
</div>
<?php \App\Core\View::renderPartial('partials/_chat-comment-sending', ['estadoEnvio' => 'guardandoComentario']); ?>




<!-- FOOTER -->
<template x-if="puedeAgregarComentarios">

<div class="px-3 py-3 border-top bg-white flex-shrink-0">

<div class="d-flex align-items-center gap-2">

<div class="flex-grow-1">
<textarea class="form-control border-0 bg-light rounded-pill px-3 py-2"
rows="1"
placeholder="Escribe un comentario..."
style="resize:none;"
x-model="nuevoComentario"
@keydown.enter.prevent="agregarComentario()"></textarea>
</div>

<div class="flex-shrink-0">
<button class="btn btn-primary rounded-circle d-flex align-items-center justify-content-center"
style="width:44px; height:44px;"
type="button"
@click="agregarComentario()"
:disabled="guardandoComentario || !nuevoComentario.trim()">

<template x-if="!guardandoComentario">
<i class="ti ti-send fs-6"></i>
</template>

<template x-if="guardandoComentario">
<span class="spinner-border spinner-border-sm"></span>
</template>

</button>
</div>

</div>

</div>
</template>

</div>
