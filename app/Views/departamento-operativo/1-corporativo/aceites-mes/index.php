<?php if (!$idEstacion): ?>
<div class="row mt-4">
<div class="col-12">
<div class="alert alert-secondary border-0 text-center text-muted py-4">
Debes de seleccionar una estación del menú superior para poder visualizar la información del Resumen Aceites.
</div>
</div>
</div>
<?php else: ?>
<div class="row pb-4"
id="aceites-mes-container"
data-year="<?= $idYear ?>"
data-mes="<?= $idMes ?>"
data-id-mes-db="<?= $idMesDb ?>"
data-id-estacion="<?= $idEstacion ?>"
data-multiestacion="<?= $multiestacion ? 'true' : 'false' ?>"
data-finalizado="<?= $finalizado ? 'true' : 'false' ?>"
data-puede-editar="<?= $puedeEditar ? 'true' : 'false' ?>"
data-puede-eliminar="<?= $puedeEliminar ? 'true' : 'false' ?>"
data-dias-en-mes="<?= $diasEnMes ?>"
data-nombre-estacion="<?= htmlspecialchars($nombreEstacion, ENT_QUOTES, 'UTF-8') ?>"
data-module-station-key="corte-diario"
x-data="aceitesMesComponent()"
@refresh-documentos.window="cargarDocumentos()"
@refresh-facturas.window="cargarFacturas()">

<div class="col-12 mt-3 mb-4">
<div class="float-end ">

<div class="d-flex gap-2">
<template x-if="!finalizado && !multiestacion && puedeEditar">
<button class="btn btn-primary" @click="finalizarInventario()" :disabled="loading || errorCargaReporte || rows.length === 0">
<i class="ti ti-check"></i>    
Finalizar Resumen</button>
</template>
<template x-if="finalizado">
<span class="badge bg-success d-flex align-items-center px-3">
<i class="ti ti-circle-check me-1"></i>
 Resumen Finalizado
</span>
</template>

<div class="dropdown">
<button type="button" class="btn btn-light dropdown-toggle text-dark" data-bs-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
<i class="ti ti-dots-vertical fs-4"></i>
</button>
<ul class="dropdown-menu dropdown-menu-end">

<!-- TODOS -->
<li>
<a class="dropdown-item pointer" @click.prevent="abrirModalFacturas()">
<i class="ti ti-files"></i> Archivos Aceites
</a>
</li>

<li>
<a class="dropdown-item pointer" @click.prevent="abrirModalDocumentos()">
<i class="ti ti-file-text"></i> Documentos de Aceites
</a>
</li>

<?php if ($multiestacion): ?>
<li><hr class="dropdown-divider"></li>

<li>
<a class="dropdown-item pointer" @click.prevent="descargarResumenExcel()">
<i class="ti ti-file-spreadsheet"></i> Descargar Resumen Excel
</a>
</li>

<li>
<a class="dropdown-item pointer" @click.prevent="abrirListaAceites()">
<i class="ti ti-list"></i> Lista de Aceites
</a>
</li>

<li>
<a class="dropdown-item pointer" @click.prevent="abrirResumenImpuestos()">
<i class="ti ti-report"></i> Resumen Impuestos/Monederos
</a>
</li>
<?php endif; ?>

<?php if ($esDireccionOperaciones): ?>

<li><hr class="dropdown-divider"></li>

<li>
<a class="dropdown-item pointer" @click.prevent="abrirEvaluacionKpi()">
<i class="ti ti-chart-bar"></i> Evaluación de Aceites (KPI's)
</a>
</li>

<?php endif; ?>

</ul>
</div>

</div>
</div>

</div>

<div class="col-12">

<div x-show="loading" class="text-center py-5">
<div class="spinner-border text-primary" role="status"><span class="visually-hidden">Cargando...</span></div>
<p class="mt-2 text-muted">Cargando datos...</p>
</div>

<div x-show="!loading && errorCargaReporte" x-cloak class="alert alert-danger" role="alert">
No se pudo cargar el resumen de aceites. <button type="button" class="btn btn-sm btn-outline-danger ms-2" @click="cargarDatos()">Volver a cargar</button>
</div>
<div x-show="!loading && !errorCargaReporte && rows.length === 0" class="alert alert-secondary border-0 text-center text-muted py-4 ">
No hay registros de aceites para este mes
</div>

<div class="table-responsive" x-show="!loading && !errorCargaReporte && rows.length > 0" style="overflow-x:auto;">
<table id="table-aceites-mes" class="table table-striped table-bordered mb-0 text-nowrap align-middle">
<thead>
<tr>
<th class="text-center">#</th>
<th colspan="2">Concepto</th>
<template x-if="multiestacion">
<th class="text-center">Pzas caja</th>
</template>
<th class="text-end">Precio Unitario</th>
<th class="text-end">Bodega</th>
<th class="text-end">Exhibidores</th>
<th class="text-end">Inventario Inicial</th>
<th class="text-end">Compras / Pedido</th>
<th class="text-end">Ventas del mes</th>
<th class="text-end">Inventario Final</th>
<th class="text-end">Inventario fisico Bodega</th>
<th class="text-end">Inventario fisico Exhibidores</th>
<th class="text-end">Inventario fisico Final</th>
<th class="text-end">Diferencia</th>
<th class="text-end">Diferencia $</th>
<th class="text-end">Prod. Facturados</th>
<th class="text-end">Factura venta mostrador</th>
<th class="text-end">Fac. total</th>
<th class="text-end">Dif. En Facturacion</th>
<template x-for="d in totalDias" :key="'hc'+d">
<th class="text-center" x-text="d"></th>
</template>
<th class="text-center">Total</th>
<template x-for="d in totalDias" :key="'hi'+d">
<th class="text-center" x-text="d"></th>
</template>
<th class="text-center">Total</th>
</tr>
</thead>
<tbody>
<template x-for="(row, idx) in rows" :key="row.id">
<tr class="pointer" :class="{ selected: selectedRowId === row.id }" @click="seleccionarFila(row)">
<th class="text-center align-middle" x-text="row.id"></th>
<td class="text-center align-middle" x-text="row.id_aceite"></td>
<td class="text-start align-middle" x-text="row.concepto"></td>
<template x-if="multiestacion">
<td class="text-center align-middle" x-text="formatNum(row.piezas, 0)"></td>
</template>
<td class="text-center align-middle" x-text="(multiestacion ? '$ ' : '$ ') + formatNum(row.precio)"></td>
<td class="text-center align-middle" x-text="formatNum(row.bodega, 0)"></td>
<td class="text-center align-middle" x-text="formatNum(row.exibidores, 0)"></td>
<td class="text-center align-middle fw-semibold table-primary" x-text="formatNum(inventarioInicial(row), 0)"></td>
<template x-if="multiestacion">
<td class="text-center align-middle" x-text="formatNum(row.pedido, 0)"></td>
</template>
<template x-if="!multiestacion">
<td class="text-center align-middle p-0">
<template x-if="!finalizado && puedeEditar">
<div class="position-relative">
<input class="form-control border-0 text-end shadow-none p-3 pe-5" type="text" inputmode="decimal"
:value="formatInputNumber(tempValues[row.id].pedido)" :disabled="finalizandoInventario" @input="formatNumericInput($event, row, 'pedido')" @change="guardarCampo(row, 'pedido', $event.target)">
</div>
</template>
<template x-if="finalizado || !puedeEditar">
<span x-text="formatNum(row.pedido, 0)"></span>
</template>
</td>
</template>
<td class="text-center align-middle" x-text="formatNum(row.ventas_mes, 0)"></td>
<td class="text-center align-middle fw-semibold table-primary" x-text="formatNum(inventarioFinal(row), 0)"></td>
<template x-if="multiestacion">
<td class="text-center align-middle" x-text="formatNum(row.inventario_bodega, 0)"></td>
</template>
<template x-if="!multiestacion">
<td class="text-center align-middle p-0">
<template x-if="!finalizado && puedeEditar">
<div class="position-relative">
<input class="form-control border-0 text-end shadow-none p-3 pe-5" type="text" inputmode="decimal"
:value="formatInputNumber(tempValues[row.id].inventario_bodega)" :disabled="finalizandoInventario" @input="formatNumericInput($event, row, 'inventario_bodega')"
@change="guardarCampo(row, 'inventario_bodega', $event.target)">
</div>
</template>
<template x-if="finalizado || !puedeEditar">
<span x-text="formatNum(row.inventario_bodega, 0)"></span>
</template>
</td>
</template>
<template x-if="multiestacion">
<td class="text-center align-middle" x-text="formatNum(row.inventario_exibidores, 0)"></td>
</template>
<template x-if="!multiestacion">
<td class="text-center align-middle p-0">
<template x-if="!finalizado && puedeEditar">
<div class="position-relative">
<input class="form-control border-0 text-end shadow-none p-3 pe-5" type="text" inputmode="decimal"
:value="formatInputNumber(tempValues[row.id].inventario_exibidores)" :disabled="finalizandoInventario" @input="formatNumericInput($event, row, 'inventario_exibidores')"
@change="guardarCampo(row, 'inventario_exibidores', $event.target)">
</div>
</template>
<template x-if="finalizado || !puedeEditar">
<span x-text="formatNum(row.inventario_exibidores, 0)"></span>
</template>
</td>
</template>
<td class="text-center align-middle" x-text="formatNum(fisicoFinal(row), 0)"></td>
<td class="text-center align-middle">
<span x-text="formatNum(diferencia(row), 0)"></span>
<template x-if="!multiestacion">
<template x-if="diferencia(row) < 0 && finalizado">
<span>
<i x-show="pagoExiste(row.id, row.id_aceite)"
class="ti ti-circle-check text-success ms-1 pointer fs-7"
@click="verDetalleDiferencia(row.id, row.id_aceite, row.concepto)"
title="Pago realizado"></i>
<i x-show="!pagoExiste(row.id, row.id_aceite)"
class="ti ti-alert-triangle text-warning ms-1 pointer fs-7"
@click="abrirModalDiferencia(row.id, row.id_aceite, row.concepto, diferencia(row))"
title="Agregar diferencia de pago"></i>
</span>
</template>
</template>
</td>
<td class="text-end fw-semibold table-primary" x-text="'$ ' + formatNum(diferenciaPrecio(row))"></td>
<template x-if="multiestacion">
<td class="text-end" x-text="formatNum(row.producto_facturado)"></td>
</template>
<template x-if="!multiestacion">
<td class="text-center align-middle p-0">
<template x-if="!finalizado && puedeEditar">
<div class="position-relative">
<input class="form-control border-0 text-end shadow-none p-3 pe-5" type="text" inputmode="decimal"
:value="formatInputNumber(tempValues[row.id].producto_facturado)" :disabled="finalizandoInventario" @input="formatNumericInput($event, row, 'producto_facturado')"
@change="guardarCampo(row, 'producto_facturado', $event.target)">
</div>
</template>
<template x-if="finalizado || !puedeEditar">
<span x-text="formatNum(row.producto_facturado)"></span>
</template>
</td>
</template>
<template x-if="multiestacion">
<td class="text-center align-middle" x-text="formatNum(row.factura_venta_mostrador)"></td>
</template>
<template x-if="!multiestacion">
<td class="text-center align-middle p-0">
<template x-if="!finalizado && puedeEditar">
<div class="position-relative">
<input class="form-control border-0 text-end shadow-none p-3 pe-5" type="text" inputmode="decimal"
:value="formatInputNumber(tempValues[row.id].factura_venta_mostrador)" :disabled="finalizandoInventario" @input="formatNumericInput($event, row, 'factura_venta_mostrador')"
@change="guardarCampo(row, 'factura_venta_mostrador', $event.target)">
</div>
</template>
<template x-if="finalizado || !puedeEditar">
<span x-text="formatNum(row.factura_venta_mostrador)"></span>
</template>
</td>
</template>
<td class="text-center align-middle" x-text="formatNum(factotal(row))"></td>
<td class="text-center align-middle" x-text="formatNum(diffactura(row))"></td>
<template x-for="d in totalDias" :key="'dc'+row.id+'-'+d">
<td class="text-center" x-text="getDiaria(row, d, 'cantidad')"></td>
</template>
<td class="text-center align-middle fw-semibold table-primary" x-text="totalDiariaCantidad(row)"></td>
<template x-for="d in totalDias" :key="'di'+row.id+'-'+d">
<td class="text-end" x-text="'$ ' + getDiaria(row, d, 'importe')"></td>
</template>
<td class="text-end fw-semibold table-primary" x-text="'$ ' + totalDiariaImporte(row)"></td>
</tr>
</template>
</tbody>
<tfoot class="table-light fw-semibold table-primary">
<tr class="table-dark fw-semibold">
<td :colspan="multiestacion ? 5 : 4">Total</td>
<td class="text-center align-middle" x-text="formatNum(sum('bodega'), 0)"></td>
<td class="text-center align-middle" x-text="formatNum(sum('exibidores'), 0)"></td>
<td class="text-center align-middle" x-text="formatNum(sum('inventarioI'), 0)"></td>
<td class="text-center align-middle" x-text="formatNum(sum('pedido'), 0)"></td>
<td class="text-center align-middle" x-text="formatNum(sum('ventasM'), 0)"></td>
<td class="text-center align-middle" x-text="formatNum(sum('inventarioF'), 0)"></td>
<td class="text-center align-middle" x-text="formatNum(sum('inventario_bodega'), 0)"></td>
<td class="text-center align-middle" x-text="formatNum(sum('inventario_exibidores'), 0)"></td>
<td class="text-center align-middle" x-text="formatNum(sum('inventario_final'), 0)"></td>
<td class="text-center align-middle" x-text="formatNum(sum('diferencia'), 0)"></td>
<td class="text-end align-middle" x-text="'$ ' + formatNum(sum('difPrecio'))"></td>
<td colspan="4"></td>
<template x-for="d in totalDias" :key="'ftc'+d">
<td class="text-center align-middle" x-text="formatNum(sumDiaria(d, 'cantidad'), 0)"></td>
</template>
<td class="text-center align-middle" x-text="formatNum(sumDiariaTotal('cantidad'), 0)"></td>
<template x-for="d in totalDias" :key="'fti'+d">
<td class="text-end" x-text="'$ ' + formatNum(sumDiaria(d, 'importe'))"></td>
</template>
<td class="text-end" x-text="'$ ' + formatNum(sumDiariaTotal('importe'))"></td>
</tr>
</tfoot>
</table>
</div>
</div>

<!-- Modal Documentos -->
<div class="modal fade" id="modalDocumentos" tabindex="-1" data-bs-backdrop="static" data-bs-keyboard="false" x-ref="modalDocumentos">
<div class="modal-dialog modal-lg">
<div class="modal-content">
<div class="modal-header bg-primary">
<h5 class="modal-title text-white">
<i class="ti ti-clipboard-text"></i>    
Documentos de Aceites</h5>
<button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
</div>
<div class="modal-body">

<div class="row">
<div class="col-12 mb-3">
<h6 class="form-label">Ficha Depósito:</h6>
<template x-if="documentoEditId && documentoEdit.ficha_deposito_disponible">
<div class="mt-1">
<span x-data="actions()"><a href="" @click.prevent="download('aceites-documentos', documentoEdit.ficha_deposito)" class="text-primary">
<i class="ti ti-download"></i> <span x-text="documentoEdit.ficha_deposito"></span>
</a></span>
</div>
</template>
<template x-if="documentoEditId && documentoEdit.ficha_deposito && !documentoEdit.ficha_deposito_disponible"><i class="ti ti-file-off fs-6 text-muted"></i></template>
<input type="file" class="form-control mt-1 aceite-documento-input" accept=".pdf,.jpg,.png" @change="documentoFiles.ficha_deposito = $event.target.files[0]; limpiarErrorCampo($event.target)">
</div>

<div class="col-12 mb-3">
<h6 class="form-label">Imagen Bodega:</h6>
<template x-if="documentoEditId && documentoEdit.imagen_bodega_disponible">
<div class="mt-1">
<span x-data="actions()"><a href="" @click.prevent="download('aceites-documentos', documentoEdit.imagen_bodega)" class="text-primary">
<i class="ti ti-download"></i> <span x-text="documentoEdit.imagen_bodega"></span>
</a></span>
</div>
</template>
<template x-if="documentoEditId && documentoEdit.imagen_bodega && !documentoEdit.imagen_bodega_disponible"><i class="ti ti-file-off fs-6 text-muted"></i></template>
<input type="file" class="form-control mt-1 aceite-documento-input" accept=".jpg,.png" @change="documentoFiles.imagen_bodega = $event.target.files[0]; limpiarErrorCampo($event.target)">
</div>

<div class="col-12 mb-3">
<h6 class="form-label">Factura Venta:</h6>
<template x-if="documentoEditId && documentoEdit.factura_venta_disponible">
<div class="mb-1">
<span x-data="actions()">
<a href="" @click.prevent="download('aceites-documentos', documentoEdit.factura_venta)" class="text-primary">
<i class="ti ti-download"></i> <span x-text="documentoEdit.factura_venta">

</span>
</a>
</span>
</div>
</template>
<template x-if="documentoEditId && documentoEdit.factura_venta && !documentoEdit.factura_venta_disponible"><i class="ti ti-file-off fs-6 text-muted"></i></template>
<input type="file" class="form-control mt-1 aceite-documento-input" @change="documentoFiles.factura_venta = $event.target.files[0]; limpiarErrorCampo($event.target)">
</div>

<div class="col-12 col-md-auto d-grid ms-md-auto mb-3" x-show="!documentoEditId">
<button
    class="btn btn-success"
    @click="subirDocumento"
    :disabled="subiendoDocumento"
    x-show="!documentoEditId">

    <span x-show="subiendoDocumento" class="spinner-border spinner-border-sm me-1"></span>
    <i x-show="!subiendoDocumento"></i>

    <span>
    <i class="ti ti-check"></i>    
    Guardar</span>
</button>
</div>

</div>

<div class="table-responsive" x-show="!documentoEditId">
<table id="table-aceites-documentos" class="table table-striped table-bordered mb-0 text-nowrap align-middle">
<thead>
<tr>
<th class="text-start align-middle">Fecha</th>
<th class="text-center align-middle">Ficha Depósito</th>
<th class="text-center align-middle">Imagen Bodega</th>
<th class="text-center align-middle">Factura Venta</th>
<th class="text-center align-middle" width="60px"><i class="ti ti-edit text-info fs-6"></i></th>
<th class="text-center align-middle" width="60px"><i class="ti ti-trash text-danger fs-6"></i></th>
</tr>
</thead>
<tbody>
<template x-for="doc in documentos" :key="doc.id">
<tr class="pointer" :class="{ selected: selectedModalRows.documentos === doc.id }" @click="seleccionarFilaModal('documentos', doc.id)">
<td class="text-start align-middle" x-text="doc.fecha_formateada"></td>
<td class="text-center align-middle">
<template x-if="doc.ficha_deposito_disponible">
<span x-data="actions()">
<a href="" @click.prevent="download('aceites-documentos', doc.ficha_deposito)" class="text-primary"><i class="ti ti-download fs-6"></i></a>
</span>
</template>
<template x-if="!doc.ficha_deposito_disponible"><i class="ti ti-file-off fs-6 text-muted"></i></template>
</td>
<td class="text-center align-middle">
<template x-if="doc.imagen_bodega_disponible">
<span x-data="actions()"><a href="" @click.prevent="download('aceites-documentos', doc.imagen_bodega)" class="text-primary">
<i class="ti ti-download fs-6"></i>
</a></span>
</template>
<template x-if="!doc.imagen_bodega_disponible">
<i class="ti ti-file-off fs-6 text-muted"></i>
</template>
</td>
<td class="text-center align-middle">
<template x-if="doc.factura_venta_disponible">
<span x-data="actions()"><a href="" @click.prevent="download('aceites-documentos', doc.factura_venta)" class="text-primary">
<i class="ti ti-download fs-6"></i>
</a></span>
</template>
<template x-if="!doc.factura_venta_disponible">
<i class="ti ti-file-off fs-6 text-muted"></i>
</template>
</td>
<td class="text-center align-middle">
<i class="ti ti-edit text-primary fs-6 pointer" @click="editarDocumento(doc)"></i>
</td>
<td class="text-center align-middle">
<template x-if="puedeEliminar">
<span x-data="actions()">
<i class="ti ti-trash text-danger fs-6 pointer" @click="deleteAction({url: '/departamento-operativo/aceites-mes/eliminar-documento', id: doc.id, name: 'del dia ' + doc.fecha_formateada, table: null}).then(r => r?.success && $dispatch('refresh-documentos'))"></i>
</span>
</template>
</td>
</tr>
</template>
<tr x-show="documentos.length === 0">
<td colspan="6" class="text-center text-muted">No se encontro información</td>
</tr>
</tbody>
</table>
</div>

</div>

<!----------------------------- Modal Footer ----------------->
<div class="modal-footer">
<div class="row g-0 ms-auto w-100 justify-content-end">
<div class="col-12 col-md-auto d-grid mb-1">
<button class="btn bg-primary-subtle text-primary me-0 me-md-2" x-show="documentoEditId" @click="cancelarEdicionDocumento()">
  <i class="ti ti-arrow-left"></i>  
Regresar</button>
    </div>

<div class="col-12 col-md-auto d-grid mb-1">
<button type="button" class="btn bg-danger-subtle text-danger" data-bs-dismiss="modal">
    <i class="ti ti-x"></i>
Cancelar</button>
    </div>


<div class="col-12 col-md-auto d-grid mb-1 ms-2">
<button class="btn btn-success float-end" @click="subirDocumento" :disabled="subiendoDocumento" x-show="documentoEditId">
<span x-show="subiendoDocumento" class="spinner-border spinner-border-sm me-1"></span>

<i x-show="!subiendoDocumento"></i>
<i class="ti ti-check"></i>
<span x-text="documentoEditId ? 'Actualizar' : 'Guardar'"></span>
</button>
</div>
</div>
</div>
</div>
</div>
</div>

<!-- Modal Facturas / Archivos Aceites -->
<div class="modal fade" id="modalFacturas" tabindex="-1" data-bs-backdrop="static" data-bs-keyboard="false" x-ref="modalFacturas">
<div class="modal-dialog modal-lg">
<div class="modal-content">
<div class="modal-header bg-primary">
<h5 class="modal-title text-white">
<i class="ti ti-archive"></i>   
Archivos Aceites</h5>
<button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
</div>
<div class="modal-body">

<div class="row">
<div class="col-12">
<h6 class="mb-1 form-label" >* Fecha:</h6>
<input type="date" id="aceite-factura-fecha" class="form-control mb-3" x-model="facturaForm.fecha" @change="limpiarErrorCampo($event.target)">
</div>
<div class="col-12">
<h6 class="mb-1 form-label">* Concepto:</h6>
<select id="aceite-factura-concepto" class="form-select mb-3" x-model="facturaForm.concepto" @change="limpiarErrorCampo($event.target)">
<option value="">Selecciona una opción...</option>
<option value="Nota de remisión QUAKER STATE">Nota de remisión QUAKER STATE</option>
<option value="Factura QUAKER STATE">Factura QUAKER STATE</option>
<option value="Nota de remisión G5">Nota de remisión G5</option>
<option value="Factura G5">Factura G5</option>
<option value="Nota de remisión BARDAHL">Nota de remisión BARDAHL</option>
<option value="Factura BARDAHL">Factura BARDAHL</option>
</select>
</div>
<div class="col-12">
<h6 class="mb-1 form-label">* Archivo:</h6>
</div>
</div>

<div class="row g-0 w-100 mb-3">
    <div class="col-12">
        <div class="input-group">
            <input 
                type="file" 
                id="aceite-factura-archivo"
                class="form-control" 
                @change="facturaArchivo = $event.target.files[0]; limpiarErrorCampo($event.target)"
            >

            <button 
                type="button"
                class="btn btn-success" 
                @click="subirFactura" 
                :disabled="subiendoFactura"
            >
                <span 
                    x-show="subiendoFactura" 
                    class="spinner-border spinner-border-sm me-1"
                ></span>

                <i 
                    class="ti ti-check"
                    x-show="!subiendoFactura"
                ></i>

                Guardar
            </button>
        </div>
    </div>
</div>


<div class="table-responsive">
<table id="table-aceites-facturas" class="table table-striped table-bordered mt-3 text-nowrap align-middle">
<thead>
<tr>
<th class="text-center align-middle">Fecha</th>
<th class="text-center align-middle">Concepto</th>
<th class="text-center align-middle" width="48px"><i class="ti ti-download text-info fs-6"></i></th>
<th class="text-center align-middle" width="48px"><i class="ti ti-trash text-danger fs-6"></i></th>
</tr>
</thead>
<tbody>
<template x-for="fac in facturas" :key="fac.id">
<tr class="pointer" :class="{ selected: selectedModalRows.facturas === fac.id }" @click="seleccionarFilaModal('facturas', fac.id)">
<td class="text-center align-middle" x-text="fac.fecha_formateada"></td>
<td class="text-center align-middle" x-text="fac.nombre_anexo"></td>
<td class="text-center align-middle">
<template x-if="fac.archivo_disponible">
<span x-data="actions()">
<a href="" @click.prevent="download('aceites-facturas', fac.archivo)" class="text-primary">
<i class="ti ti-download text-info fs-6"></i>
</a>
</span>
</template>
<template x-if="!fac.archivo_disponible">
<i class="ti ti-file-off fs-6 text-muted"></i>
</template>
</td>
<td class="text-center align-middle">
<template x-if="puedeEliminar">
<span x-data="actions()">
<a href="" @click.prevent="deleteAction({url: '/departamento-operativo/aceites-mes/eliminar-factura', id: fac.id, name: fac.nombre_anexo, table: null}).then(r => r?.success && $dispatch('refresh-facturas'))" class="text-primary">
<i class="ti ti-trash text-danger fs-6"></i>
</a>
</span>
</template>
</td>
</tr>
</template>
<tr x-show="facturas.length === 0">
<td colspan="4" class="text-center text-secondary">No se encontro información</td>
</tr>
</tbody>
</table>
</div>

</div>
<div class="modal-footer">
    <div class="row w-100 g-0 ms-auto justify-content-end">
        <div class="col-12 col-md-auto d-grid">
<button type="button" class="btn bg-danger-subtle text-danger" data-bs-dismiss="modal">
 <i class="ti ti-x"></i>   
Cancelar
</button>
        </div>
    </div>

</div>
</div>
</div>
</div>

<!-- Modal Diferencias de Pago (Lista) -->
<div class="modal fade" id="modalDiferencias" tabindex="-1" data-bs-backdrop="static" data-bs-keyboard="false" x-ref="modalDiferencias">
<div class="modal-dialog modal-lg">
<div class="modal-content">
<div class="modal-header">
<h5 class="modal-title">Diferencias de Pago</h5>
<button type="button" class="btn-close" data-bs-dismiss="modal"></button>
</div>
<div class="modal-body">
<div class="table-responsive">
<table id="table-aceites-diferencias" class="table table-striped table-bordered mb-0 text-nowrap align-middle">
<thead>
<tr>
<th>Fecha</th>
<th>Aceite</th>
<th>Diferencia</th>
<th>Documento</th>
<th>Comentario</th>
<th>Estado</th>
</tr>
</thead>
<tbody>
<template x-for="d in diferencias" :key="d.id">
<tr class="pointer" :class="{ selected: selectedModalRows.diferencias === d.id }" @click="seleccionarFilaModal('diferencias', d.id)">
<td x-text="d.fecha_formateada || ''"></td>
<td x-text="d.nomaceite || d.id_aceite"></td>
<td class="text-end" x-text="d.diferencia"></td>
<td class="text-center">
<template x-if="d.documento_disponible">
<span x-data="actions()"><a href="" @click.prevent="download('aceites-diferencias', d.documento)" class="text-primary">
<i class="ti ti-download fs-6"></i>
</a></span>
</template>
<template x-if="!d.documento_disponible">
<i class="ti ti-file-off fs-6 text-muted"></i>
</template>
</td>
<td x-text="d.comentario || 'S/C'"></td>
<td>
<span class="badge" :class="d.estado == 1 ? 'bg-success' : 'bg-warning'" x-text="d.estado == 1 ? 'Pagado' : 'Pendiente'"></span>
</td>
</tr>
</template>
<tr x-show="diferencias.length === 0">
<td colspan="6" class="text-center text-muted">No hay diferencias registradas</td>
</tr>
</tbody>
</table>
</div>
</div>
<div class="modal-footer">
<button type="button" class="btn btn-danger" data-bs-dismiss="modal">Cancelar</button>
</div>
</div>
</div>
</div>

<!-- Modal Pago de Diferencia -->
<div class="modal fade" id="modalPagoDiferencia" tabindex="-1" data-bs-backdrop="static" data-bs-keyboard="false" x-ref="modalPagoDiferencia">
<div class="modal-dialog modal-dialog-centered modal-lg">
<div class="modal-content">
<div class="modal-header bg-primary">
<h5 class="modal-title text-white">
<i class="ti ti-cash me-1" aria-hidden="true"></i>
Pago de diferencia</h5>
<button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
</div>
<div class="modal-body">
<div class="alert alert-warning d-flex align-items-center gap-2 mb-3" role="alert">
<i class="ti ti-clock-exclamation fs-5 flex-shrink-0" aria-hidden="true"></i>
<span>Solo cuentas con <strong>5 días</strong> para realizar el pago de diferencias.</span>
</div>
<p class="mb-1">Se debe pagar la cantidad de <strong class="text-primary" x-text="Math.abs(diferenciaForm.diferencia) + ' pzs'"></strong>, del siguiente aceite o lubricante:</p>
<span class="badge rounded-pill bg-primary mb-3"><strong x-text="diferenciaForm.concepto"></strong></span>

<div class="mb-3">
<label for="docDiferencia" class="form-label">* Documento de pago (PDF):</label>
<input type="file" class="form-control" id="docDiferencia" accept=".pdf" @change="limpiarErrorCampo($event.target)">
</div>
<div>
<label for="diferencia-comentario" class="form-label">* Comentarios:</label>
<textarea class="form-control" id="diferencia-comentario" x-model="diferenciaForm.comentario" rows="4" @input="limpiarErrorCampo($event.target)"></textarea>
</div>
</div>
<div class="modal-footer">
<div class="row g-0 ms-auto w-100 justify-content-end">
<div class="col-12 col-md-auto d-grid mb-1 mb-md-0">
<button type="button" class="btn bg-danger-subtle text-danger" data-bs-dismiss="modal">
<i class="ti ti-x" aria-hidden="true"></i> Cancelar
</button>
 </div>
<div class="col-12 col-md-auto d-grid ms-0 ms-md-2">
<button type="button" class="btn btn-success" @click="pagarDiferencia()" :disabled="loading">
<span x-show="loading" class="spinner-border spinner-border-sm me-1"></span>
<i x-show="!loading" class="ti ti-check" aria-hidden="true"></i>
<span x-text="loading ? 'Guardando...' : 'Guardar'"></span>
</button>
</div>
</div>
</div>
</div>
</div>
</div>

<!-- Modal Detalle Pago de Diferencia -->
<div class="modal fade" id="modalDetalleDiferencia" tabindex="-1" data-bs-backdrop="static" data-bs-keyboard="false" x-ref="modalDetalleDiferencia">
<div class="modal-dialog modal-dialog-centered modal-lg">
<div class="modal-content">
<div class="modal-header bg-primary">
<h5 class="modal-title text-white">
<i class="ti ti-file-dollar me-1" aria-hidden="true"></i>
Detalle pago de diferencia</h5>
<button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
</div>
<div class="modal-body">
<div class="mb-3">
<label class="form-label mb-1">Fecha de pago:</label>
<div x-text="detalleDiferencia.fecha_formateada || detalleDiferencia.fecha || ''"></div>
</div>
<p class="mb-1">Se pagó la cantidad de <strong class="text-success" x-text="Math.abs(detalleDiferencia.diferencia) + ' pzs'"></strong>, del siguiente aceite o lubricante:</p>
<span class="badge rounded-pill bg-primary mb-3"><strong x-text="detalleDiferencia.concepto"></strong></span>

<div class="mb-3">
<label class="form-label mb-1">Ficha de pago:</label>
<template x-if="detalleDiferencia.documento && detalleDiferencia.documento_disponible">
<span x-data="actions()">
<a href="" class="d-block mt-1" @click.prevent="download('aceites-diferencias', detalleDiferencia.documento)">
<i class="ti ti-download fs-6"></i> Descargar Documento
</a>
</span>
</template>
<template x-if="!detalleDiferencia.documento_disponible">
<div class="d-flex gap-2 align-items-center">
<input type="file" class="form-control" id="docDiferenciaUpdate" accept=".pdf">
<button class="btn btn-primary" @click="actualizarDocumentoDiferencia()" :disabled="loading">
<span x-show="loading" class="spinner-border spinner-border-sm me-1"></span>
<i x-show="!loading" class="ti ti-upload"></i> Subir
</button>
</div>
</template>
</div>
<div class="mb-3">
<label class="form-label mb-1">Comentario:</label>
<div x-text="detalleDiferencia.comentario || 'S/C'"></div>
</div>
</div>
<div class="modal-footer">
<div class="row g-0 ms-auto w-100 justify-content-end">
<div class="col-12 col-md-auto d-grid mb-1 mb-md-0">
<button type="button" class="btn bg-danger-subtle text-danger" data-bs-dismiss="modal">
<i class="ti ti-x" aria-hidden="true"></i> Cancelar
</button>
</div>
</div>
</div>
</div>
</div>
</div>

<!-- Modal Importar Facturas (CSV) -->
<div class="modal fade" id="modalImportar" tabindex="-1" data-bs-backdrop="static" data-bs-keyboard="false" x-ref="modalImportar">
<div class="modal-dialog modal-dialog-centered">
<div class="modal-content">
<div class="modal-header">
<h5 class="modal-title"><i class="ti ti-upload"></i> Importar Facturas (CSV)</h5>
<button type="button" class="btn-close" data-bs-dismiss="modal"></button>
</div>
<div class="modal-body">
<div class="mb-3">
<label class="form-label">Archivo CSV</label>
<input type="file" id="aceite-importar-csv" class="form-control" accept=".csv" @change="csvFile = $event.target.files[0]; limpiarErrorCampo($event.target)">
</div>
<p class="small text-muted">Formato: fecha, concepto, archivo (nombre del archivo)</p>
</div>
<div class="modal-footer">
<button type="button" class="btn btn-danger" data-bs-dismiss="modal">Cancelar</button>
<button class="btn btn-primary" @click="importarFacturas" :disabled="importando">
<span x-show="importando" class="spinner-border spinner-border-sm me-1"></span>
<i x-show="!importando" class="ti ti-upload"></i> Importar
</button>
</div>
</div>
</div>
</div>

<!-- Modal Evaluación de Aceites (KPI's) -->
<div class="modal fade" id="modalPuntajes" tabindex="-1" data-bs-backdrop="static" data-bs-keyboard="false" x-ref="modalPuntajes">
<div class="modal-dialog modal-dialog-centered">
<div class="modal-content">
<div class="modal-header">
<h5 class="modal-title"><i class="ti ti-chart-bar"></i> Evaluación de Aceites (KPI's)</h5>
<button type="button" class="btn-close" data-bs-dismiss="modal"></button>
</div>
<div class="modal-body">
<div class="table-responsive">
<table id="table-aceites-puntajes" class="table table-bordered mb-0">
<thead>
<tr>
<th>Indicador</th>
<th class="text-center">Promedio</th>
</tr>
</thead>
<tbody>
<tr class="pointer" :class="{ selected: selectedModalRows.puntajes === 'ficha' }" @click="seleccionarFilaModal('puntajes', 'ficha')">
<td>Evaluación Ficha Depòsito</td>
<td class="text-center"><strong x-text="puntajes.promedio_ficha"></strong></td>
</tr>
<tr class="pointer" :class="{ selected: selectedModalRows.puntajes === 'documentos' }" @click="seleccionarFilaModal('puntajes', 'documentos')">
<td>Evaluación Factura (Documentos)</td>
<td class="text-center"><strong x-text="puntajes.promedio_factura_doc"></strong></td>
</tr>
<tr class="pointer" :class="{ selected: selectedModalRows.puntajes === 'anexos' }" @click="seleccionarFilaModal('puntajes', 'anexos')">
<td>Evaluación Factura (Anexos)</td>
<td class="text-center"><strong x-text="puntajes.promedio_factura_anexo"></strong></td>
</tr>
</tbody>
</table>
</div>
</div>
<div class="modal-footer">
<button type="button" class="btn btn-danger" data-bs-dismiss="modal">Cancelar</button>
</div>
</div>
</div>
</div>

</div>
<?php endif; ?>
