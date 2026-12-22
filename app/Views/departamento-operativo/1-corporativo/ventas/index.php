<div id="container" class="mt-4 mb-4"
    data-id-dia="<?= $idDia ?>"
    data-id-year="<?= $idYear ?>"
    data-id-mes="<?= $idMes ?>"
    data-estado="<?= $estado ?>"
    data-multiestacion="<?= $multiestacion ? 'true' : 'false' ?>"
    data-puede-editar="<?= $puedeEditar ? 'true' : 'false' ?>"
    data-puede-crear="<?= $puedeCrear ? 'true' : 'false' ?>"
    data-puede-eliminar="<?= $puedeEliminar ? 'true' : 'false' ?>"
    data-puede-descargar="<?= $puedeDescargar ? 'true' : 'false' ?>"
    data-es-superviso="<?= $esSuperviso ? 'true' : 'false' ?>"
    data-es-vobo="<?= $esVoBo ? 'true' : 'false' ?>"
    x-data="ventasComponent()">


<div class="row w-100 g-0 mb-3 mt-3"
     :class="(!multiestacion && estado == 0)
        ? 'justify-content-between'
        : 'justify-content-end'">

    <!-- Descargar PDF -->
    <div class="col-12 col-md-auto d-grid mb-1">
        <button type="button" class="btn bg-danger-subtle text-danger" @click="downloadPdf">
            <i class="ti ti-file-type-pdf me-1"></i> Descargar PDF
        </button>
    </div>

    <!-- Finalizar -->
    <template x-if="!multiestacion && estado == 0">
        <div class="col-12 col-md-auto d-grid mb-1">
            <button type="button" class="btn btn-success" @click="abrirModalFirma">
                <i class="ti ti-check me-1"></i> Finalizar
            </button>
        </div>
    </template>

</div>




    <div class="row">
        <div class="col-xl-7 col-lg-7 col-md-12 col-sm-12 mb-3">
            <div class="row">

                <div class="col-12 mb-3">
                    <div class="card">
                        <div class="card-header text-bg-primary">
                            <div class="d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-2">
                                <h5 class="mb-0 text-white"><i class="ti ti-report-money me-2"></i>Concentrador de Ventas</h5>
                                <template x-if="!multiestacion && estado == 0">
                                    <button type="button" class="btn btn-success" @click="newVenta"><i class="ti ti-plus me-1"></i>Nuevo</button>
                                </template>
                            </div>
                        </div>

                        <div class="card-body p-0">
                            <div class="row">

                                <!-- CONCENTRADO DE VENTAS -->
                                <div class="col-12" id="divConcentradoVentas">
                                    <div class="table-responsive overflow-x-auto overflow-y-hidden">
                                        <table class="table table-striped table-bordered mb-0 text-nowrap align-middle ventas-detalle-seleccionable portal-table portal-table--selectable">

                                            <thead>
                                                <tr>
                                                    <th class="text-start align-middle">Producto</th>
                                                    <th class="text-center align-middle">Litros</th>
                                                    <th class="text-center align-middle">Jarras</th>
                                                    <th class="text-center align-middle">Total Litros</th>
                                                    <th class="text-center align-middle">Precio por litro</th>
                                                    <th class="text-center align-middle">Importe Total</th>
                                                    <th x-show="estado == 0 && !multiestacion && <?= $puedeEliminar ? 'true' : 'false' ?>" class="text-center align-middle" aria-label="Eliminar"><i class="ti ti-trash text-danger fs-6"></i></th>
                                                </tr>
                                            </thead>

                                            <tbody>

                                                <template x-for="v in ventas_dia" :key="v.id">
                                                    <tr class="pointer" :class="{ selected: selectedRows.ventasDia === v.id }" @click="seleccionarFila('ventasDia', v.id)">

                                                        <td class="p-0" :class="estado == 0 && !multiestacion ? '' : 'disabledOP'">
                                                            <template x-if="estado == 0 && !multiestacion">
                                                                <select class="form-select border-0" :class="{'is-invalid': erroresProducto[v.id]}" x-model="v.producto"
                                                                    @change="editVenta(v.id, 'producto', v.producto, $event.target)">
                                                                    <option value="">Selecciona una opción...</option>
                                                                    <option value="G SUPER">G SUPER</option>
                                                                    <option value="G PREMIUM">G PREMIUM</option>
                                                                    <option value="G DIESEL">G DIESEL</option>
                                                                </select>
                                                            </template>
                                                            <template x-if="estado != 0 || multiestacion">
                                                                <span class="p-3 d-block" x-text="v.producto || 'PRODUCTO'"></span>
                                                            </template>
                                                        </td>

                                                        <td class="p-0 align-middle" :class="estado == 0 && !multiestacion ? '' : 'disabledOP'">
                                                            <template x-if="estado == 0 && !multiestacion">
                                                                <input type="text" inputmode="decimal" class="border-0 p-3 text-end w-100 bg-transparent"
                                                                    :value="formatInputNumber(v.litros)"
                                                                    @input="formatNumericInput($event, v, 'litros')"
                                                                    @keyup.debounce="editVenta(v.id, 'litros', v.litros, $event.target)">
                                                            </template>
                                                            <template x-if="estado != 0 || multiestacion">
                                                                <span class="p-3 d-block text-end" x-text="formatNum(v.litros)"></span>
                                                            </template>
                                                        </td>

                                                        <td class="p-0 align-middle" :class="estado == 0 && !multiestacion ? '' : 'disabledOP'">
                                                            <template x-if="estado == 0 && !multiestacion">
                                                                <input type="text" inputmode="decimal" class="border-0 p-3 text-end w-100 bg-transparent"
                                                                    :value="formatInputNumber(v.jarras)"
                                                                    @input="formatNumericInput($event, v, 'jarras')"
                                                                    @keyup.debounce="editVenta(v.id, 'jarras', v.jarras, $event.target)">
                                                            </template>
                                                            <template x-if="estado != 0 || multiestacion">
                                                                <span class="p-3 d-block text-end" x-text="formatNum(v.jarras)"></span>
                                                            </template>
                                                        </td>

                                                        <td class="align-middle text-end" x-text="formatNum(calcTotalLitros(v))"></td>

                                                        <td class="p-0 align-middle fw-normal" :class="estado == 0 && !multiestacion ? '' : 'disabledOP'">
                                                            <!-- Editable -->
                                                            <template x-if="estado == 0 && !multiestacion">
                                                                <div class="position-relative">
                                                                    <span class="position-absolute top-50 start-0 translate-middle-y ps-3">$</span>
                                                                    <input type="text" inputmode="decimal" class="border-0 p-3 text-end w-100 bg-transparent" style="padding-left: 25px !important;" :value="formatInputNumber(v.precio_litro)" @input="formatNumericInput($event, v, 'precio_litro')" @keyup.debounce="editVenta(v.id, 'precio_litro', v.precio_litro, $event.target)">
                                                                </div>
                                                            </template>

                                                            <!-- Solo lectura -->
                                                            <template x-if="estado != 0 || multiestacion">
                                                                <span class="p-3 d-block text-end" x-text="'$ ' + formatNum(v.precio_litro)"></span>
                                                            </template>
                                                        </td>

                                                        <td class="align-middle text-end" x-text="'$ ' + formatNum(calcImporteTotal(v))"></td>
                                                        <td x-show="estado == 0 && !multiestacion && <?= $puedeEliminar ? 'true' : 'false' ?>" class="text-center align-middle"><button type="button" class="btn btn-link text-danger text-decoration-none p-1" @click.stop="eliminarVenta(v)" :disabled="eliminandoVenta" aria-label="Eliminar producto"><i class="ti ti-trash fs-6"></i></button></td>
                                                    </tr>
                                                </template>

                                                <tr  id="trSubTotale" x-show="ventas_dia.length > 0">
                                                    <td><strong>A SUB-TOTAL (1+2+3)</strong></td>
                                                    <td class="align-middle text-end"><strong x-text="formatNum(totales_ventas.subTLitros)"></strong></td>
                                                    <td class="align-middle text-end"><strong x-text="formatNum(totales_ventas.subJarras)"></strong></td>
                                                    <td class="align-middle text-end"><strong x-text="formatNum(totales_ventas.subTotalLitros)"></strong></td>
                                                    <td colspan="2" class="align-middle text-end"><strong x-text="'$ ' + formatNum(totales_ventas.subImporteTotal)"></strong></td>
                                                    <td x-show="estado == 0 && !multiestacion && <?= $puedeEliminar ? 'true' : 'false' ?>"></td>
                                                </tr>

                                                <template x-for="o in ventas_dia_otros" :key="o.id">
                                                    <tr class="pointer" :class="{ selected: selectedRows.ventasOtros === o.id }" @click="seleccionarFila('ventasOtros', o.id)">
                                                        <td x-text="o.concepto"></td>
                                                        <td class="align-middle text-end" x-text="o.piezas"></td>
                                                        <td class="align-middle text-end"></td>
                                                        <td class="align-middle text-end"></td>
                                                        <td class="align-middle text-end"></td>
                                                        <template x-if="o.concepto === '4 ACEITES Y LUBRICANTES'">
                                                            <td class="align-middle text-end"><b x-text="'$ ' + formatNum(o.importe)"></b></td>
                                                        </template>

                                                        <template x-if="o.concepto !== '4 ACEITES Y LUBRICANTES'">
                                                            <td class="p-0 align-middle"
                                                                :class="estado == 0 && !multiestacion ? '' : 'disabledOP'">

                                                                <template x-if="estado == 0 && !multiestacion">
                                                                    <div class="position-relative">
                                                                        <span class="position-absolute top-50 start-0 translate-middle-y ps-3">$</span>
                                                                        <input type="text" inputmode="decimal" class="border-0 p-3 text-end w-100 bg-transparent" style="padding-left: 25px !important;" :value="formatInputNumber(o.importe)" @input="formatNumericInput($event, o, 'importe')"
                                                                            @keyup.debounce="editVentaOtros(o.id, o.importe, $event.target)">
                                                                    </div>
                                                                </template>

                                                                <!-- Solo lectura -->
                                                                <template x-if="estado != 0 || multiestacion">
                                                                    <span class="p-3 d-block text-end" x-text="'$ ' + formatNum(o.importe)"></span>
                                                                </template>
                                                            </td>
                                                        </template>

                                                        <td x-show="estado == 0 && !multiestacion && <?= $puedeEliminar ? 'true' : 'false' ?>"></td>
                                                    </tr>
                                                </template>

                                                <tr class="table-dark text-white" id="trTotales" x-show="ventas_dia_otros.length > 0">
                                                    <th colspan="5" class="text-end text-white">B TOTAL (A+4+5+6)</th>
                                                    <td class="align-middle text-end "><strong x-text="'$ ' + formatNum(totales_ventas.totalNeto)"></strong></td>
                                                    <td x-show="estado == 0 && !multiestacion && <?= $puedeEliminar ? 'true' : 'false' ?>"></td>
                                                </tr>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>

                            </div>
                        </div>

                    </div>
                </div>

                <!---------- RELACION DE VENTA DE ACEITES Y LUBRICANTES ---------->
                <div class="col-12 mb-3">
                    <div class="card">
                        <div class="card-header text-bg-primary">
                            <div class="d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-2">
                                <h5 class="mb-0 text-white"><i class="ti ti-engine me-2"></i>Relacion de Ventas de Aceites y Lubricantes</h5>
                            </div>
                        </div>
                        <div class="card-body p-0">
                            <div class="row">
                                <div class="col-12" id="divAceitesLubricantes">
                                    <div class="table-responsive overflow-x-auto overflow-y-hidden">
                                        <table class="table table-striped table-bordered mb-0 text-nowrap align-middle ventas-detalle-seleccionable portal-table portal-table--selectable">
                                            <thead>
                                                <tr>
                                                    <th class="align-middle text-center">#</th>
                                                    <th class="align-middle text-center">Concepto</th>
                                                    <th class="align-middle text-center">Cantidad</th>
                                                    <th class="align-middle text-center">Precio Unitario</th>
                                                    <th class="align-middle text-center">Importe</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <template x-for="a in aceites" :key="a.id">
                                                    <tr class="pointer" :class="{ selected: selectedRows.aceites === a.id }" @click="seleccionarFila('aceites', a.id)">
                                                        <td class="align-middle text-center" x-text="a.id_aceite"></td>
                                                        <td class="align-middle text-center" x-text="a.concepto"></td>
                                                        <td class="p-0 align-middle" :class="estado == 0 && !multiestacion ? '' : 'disabledOP'">
                                                            <template x-if="estado == 0 && !multiestacion">
                                                                <input type="text" inputmode="numeric" class="border-0 p-3 text-center w-100 bg-transparent"
                                                                    :value="formatInputNumber(a.cantidad)"
                                                                    @input="formatNumericInput($event, a, 'cantidad')"
                                                                    @keyup.debounce="editAceite(a.id, 'cantidad', a.cantidad, $event.target)">
                                                            </template>
                                                            <template x-if="estado != 0 || multiestacion">
                                                                <span class="p-3 d-block text-center" x-text="a.cantidad"></span>
                                                            </template>
                                                        </td>
                                                        <td class="p-0 align-middle text-end" :class="estado == 0 && !multiestacion ? '' : 'disabledOP'">
                                                            <template x-if="estado == 0 && !multiestacion">
                                                                <div class="position-relative">
                                                                    <span class="position-absolute top-50 start-0 translate-middle-y ps-3">$</span>
                                                                    <input type="text" inputmode="decimal" class="border-0 p-3 text-center w-100 bg-transparent" style="padding-left: 25px !important;" :value="formatInputNumber(a.precio_unitario)" @input="formatNumericInput($event, a, 'precio_unitario')" @keyup.debounce="editAceite(a.id, 'precio_unitario', a.precio_unitario, $event.target)">
                                                                </div>
                                                            </template>

                                                            <template x-if="estado != 0 || multiestacion">
                                                                <span class="p-3 d-block text-end" x-text="'$ ' + formatNum(a.precio_unitario)"></span>
                                                            </template>
                                                        </td>
                                                        <td class="align-middle text-end " x-text="'$ ' + formatNum(calcAceiteImporte(a))"></td>
                                                    </tr>
                                                </template>
                                                <template x-if="aceites.length === 0">
                                                    <tr>
                                                        <th colspan="5" class="text-center text-secondary p-3 ">
                                                            <small>No se encontró información, verifica que el inventario del mes pasado este finalizado.</small>
                                                        </th>
                                                    </tr>
                                                </template>
                                                <tr x-show="aceites.length > 0">
                                                    <th colspan="2" class="text-center table-dark text-white">TOTAL (PRODUCTO):</th>
                                                    <td class="align-middle text-center table-dark text-white"><strong x-text="totales_aceites.totalCantidad"></strong></td>
                                                    <th class="align-middle text-center table-dark text-white">TOTAL (IMPORTE):</th>
                                                    <td class="align-middle text-end table-dark text-white"><strong x-text="'$ ' + formatNum(totales_aceites.totalPrecio)"></strong></td>
                                                </tr>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!---------- DOCUMENTACION ---------->
                <div class="col-12">
                    <div class="card">
                        <div class="card-header text-bg-primary">
                            <div class="d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-2">
                                <h5 class="mb-0 text-white"><i class="ti ti-file me-2"></i>Documentación</h5>
                                <template x-if="!multiestacion && <?= $puedeCrear ? 'true' : 'false' ?>">
                                    <button type="button" class="btn btn-success" @click="abrirModalDocumento"><i class="ti ti-plus"></i> Nuevo</button>
                                </template>
                            </div>
                        </div>
                        <div class="card-body p-0">
                            <div class="row">
                                <div class="col-12" id="divDocumentos">
                                    <div class="table-responsive overflow-x-auto overflow-y-hidden">
                                        <table class="table table-striped table-bordered mb-0 text-nowrap align-middle ventas-detalle-seleccionable portal-table portal-table--selectable">
                                            <thead>
                                                <tr>
                                                    <th class="text-center align-middle">Descripción</th>
                                                    <th class="text-center align-middle" width="48px"><i class="ti ti-download text-primary fs-6"></i></th>
                                                    <template x-if="!multiestacion && <?= $puedeEliminar ? 'true' : 'false' ?>">
                                                        <th class="text-center align-middle" width="48px"><i class="ti ti-trash text-danger fs-6"></i></th>
                                                    </template>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <template x-if="documentos.length === 0">
                                                    <tr>
                                                        <th :colspan="!multiestacion && <?= $puedeEliminar ? 'true' : 'false' ?> ? 3 : 2" class="text-center text-secondary">
                                                            <small>No se encontró información para mostrar</small>
                                                        </th>
                                                    </tr>
                                                </template>
                                                <template x-for="d in documentos" :key="d.id">
                                                    <tr class="pointer" :class="{ selected: selectedRows.documentos === d.id }" @click="seleccionarFila('documentos', d.id)">
                                                        <td class="text-center align-middle" x-text="d.detalle"></td>
                                                        <td class="text-center align-middle" width="88px">
                                                            <template x-if="d.archivo_disponible">
                                                                <div class="d-flex justify-content-center align-items-center gap-3">
                                                                    <span x-data="actions()">
                                                                        <a class="pointer text-primary" href="#" @click.prevent.stop="download('documentos-ventas', d.documento)" title="Descargar archivo" aria-label="Descargar archivo">
                                                                            <i class="ti ti-download text-primary fs-6"></i>
                                                                        </a>
                                                                    </span>
                                                                </div>
                                                            </template>
                                                            <template x-if="!d.archivo_disponible">
                                                                <span class="text-muted">
                                                                    <i class="ti ti-file-off me-1 fs-6"></i>
                                                                </span>
                                                            </template>
                                                        </td>
                                                        <template x-if="!multiestacion && <?= $puedeEliminar ? 'true' : 'false' ?>">
                                                            <td class=" text-center" width="48px">
                                                                <span x-data="actions()">
                                                                    <a @click.prevent="async () => { const r = await deleteAction({url: '/departamento-operativo/ventas/eliminar-documento', id: d.id, name: d.detalle}); if (r && r.success) loadData(); }" class="text-danger pointer">
                                                                        <i class="ti ti-trash fs-6"></i>
                                                                    </a>
                                                                </span>
                                                            </td>
                                                        </template>
                                                    </tr>
                                                </template>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

            </div>
        </div>


        <!---------- SEGUNDO APARTADO ---------->
        <div class="col-xl-5 col-lg-5 col-md-12 col-sm-12 mb-3">
            <div class="row">

                <!---------- PROSEGUR ---------->
                <div class="col-12">
                    <div class="card">
                        <div class="card-header text-bg-primary">
                            <div class="d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-2">
                                <h5 class="mb-0 text-white"><i class="ti ti-shield-lock me-2"></i>Prosegur</h5>
                            </div>
                        </div>
                        <div class="card-body p-0">
                            <div class="row">
                                <div class="col-12" id="divProsegur">
                                    <div class="table-responsive overflow-x-auto overflow-y-hidden">
                                        <table class="table table-striped table-bordered mb-0 text-nowrap align-middle ventas-detalle-seleccionable portal-table portal-table--selectable">
                                            <thead>
                                                <tr>
                                                    <th class="text-center">Denominación</th>
                                                    <th class="text-center">Recibo</th>
                                                    <th class="text-center">Importe</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <template x-for="p in prosegur" :key="p.id">
                                                    <tr class="pointer" :class="{ selected: selectedRows.prosegur === p.id }" @click="seleccionarFila('prosegur', p.id)">
                                                        <td class="text-center align-middle p-3" x-text="p.denominacion"></td>
                                                        <td class="p-0 align-middle" :class="estado == 0 && !multiestacion ? '' : 'disabledOP'">
                                                            <template x-if="estado == 0 && !multiestacion">
                                                                <input type="text" class="border-0 p-3 w-100 text-center bg-transparent"
                                                                    x-model="p.recibo"
                                                                    @keyup.debounce="editProsegur(p.id, 'recibo', p.recibo, $event.target)">
                                                            </template>
                                                            <template x-if="estado != 0 || multiestacion">
                                                                <span class="p-3 d-block text-center" x-text="p.recibo || ''"></span>
                                                            </template>
                                                        </td>
                                                        <td class="p-0 align-middle" :class="estado == 0 && !multiestacion ? '' : 'disabledOP'">
                                                            <template x-if="estado == 0 && !multiestacion">
                                                                <div class="position-relative">
                                                                    <span class="position-absolute top-50 start-0 translate-middle-y ps-3">$</span>
                                                                    <input type="text" inputmode="decimal" class="border-0 p-3 w-100 text-end bg-transparent" style="padding-left: 25px !important;" :value="formatInputNumber(p.importe)" @input="formatNumericInput($event, p, 'importe')"
                                                                        @keyup.debounce="editProsegur(p.id, 'importe', p.importe, $event.target)">
                                                                </div>
                                                            </template>
                                                            <template x-if="estado != 0 || multiestacion">
                                                                <span class="p-3 d-block text-end" x-text="'$ ' + formatNum(p.importe)"></span>
                                                            </template>
                                                        </td>
                                                    </tr>
                                                </template>
                                                <tr class="table-dark">
                                                    <th class="text-center text-white" colspan="2">TOTAL 1</th>
                                                    <td class="align-middle text-end text-white"><strong x-text="'$ ' + formatNum(totales1234.total1)"></strong></td>
                                                </tr>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!---------- PROSEGUR ---------->
                <div class="col-12">
                    <div class="card">
                        <div class="card-header text-bg-primary">
                            <div class="d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-2">
                                <h5 class="mb-0 text-white"><i class="ti ti-wallet me-2"></i>Monederos y Bancos</h5>
                            </div>
                        </div>
                        <div class="card-body p-0">
                            <div class="row">
                                <div class="col-12" id="divTarjetasBancarias">
                                    <div class="table-responsive overflow-x-auto overflow-y-hidden">
                                        <table class="table table-striped table-bordered mb-0 text-nowrap align-middle ventas-detalle-seleccionable portal-table portal-table--selectable">
                                            <thead>
                                                <tr>
                                                    <th class="text-center" colspan="2">Concepto / Banco</th>
                                                    <th class="text-center">Importe</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <template x-for="t in tarjetas_cb" :key="t.id">
                                                    <tr class="pointer" :class="{ selected: selectedRows.tarjetas === t.id }" @click="seleccionarFila('tarjetas', t.id)">
                                                        <th class="align-middle text-center "><b x-text="t.num"></b></th>
                                                        <td class="align-middle " x-text="t.concepto === 'G500 FLETT' ? 'TICKETCARD+' : t.concepto"></td>
                                                        <template x-if="['TICKETCARD', 'G500 FLETT', 'EFECTICARD', 'SODEXO', 'AMERICAN EXPRESS', 'BBVA BANCOMER SA', 'INBURGAS', 'ULTRAGAS', 'ENERGEX', 'SHELL FLEET NAVIGATOR', 'SANTANDER', 'INBURSA'].includes(t.concepto)">
                                                            <td class="align-middle text-end " x-text="'$ ' + formatNum(t.baucher)"></td>
                                                        </template>
                                                        <template x-if="!['TICKETCARD', 'G500 FLETT', 'EFECTICARD', 'SODEXO', 'AMERICAN EXPRESS', 'BBVA BANCOMER SA', 'INBURGAS', 'ULTRAGAS', 'ENERGEX', 'SHELL FLEET NAVIGATOR', 'SANTANDER', 'INBURSA'].includes(t.concepto)">
                                                            <td class="p-0 align-middle text-end" :class="estado == 0 && !multiestacion ? '' : 'disabledOP'" style="width: 50%">
                                                                <template x-if="estado == 0 && !multiestacion">
                                                                    <div class="position-relative">
                                                                        <span class="position-absolute top-50 start-0 translate-middle-y ps-2">$</span>
                                                                        <input type="text" inputmode="decimal" class="border-0 p-3 text-end w-100 bg-transparent" style="padding-left: 20px !important;" :value="formatInputNumber(t.baucher)" @input="formatNumericInput($event, t, 'baucher')"
                                                                            @keyup.debounce="editTarjeta(t.id, t.baucher, $event.target)">
                                                                    </div>
                                                                </template>
                                                                <template x-if="estado != 0 || multiestacion">
                                                                    <span class="p-3 d-block text-end" x-text="'$ ' + formatNum(t.baucher)">
                                                                    </span>
                                                                </template>
                                                            </td>
                                                        </template>
                                                    </tr>
                                                </template>
                                                <tr class="table-dark">
                                                    <th class="text-center text-white" colspan="2">TOTAL 2</th>
                                                    <td class="align-middle text-end text-white"><strong x-text="'$ ' + formatNum(totales1234.total2)"></strong></td>
                                                </tr>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!---------- CLIENTES (ATIO) ---------->
                <div class="col-12">
                    <div class="card">
                        <div class="card-header text-bg-primary">
                            <div class="d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-2">
                                <h5 class="mb-0 text-white"><i class="ti ti-users me-2"></i>Clientes (ATIO)</h5>
                            </div>
                        </div>
                        <div class="card-body p-0">
                            <div class="row">
                                <div class="col-12" id="divControlgas">
                                    <div class="table-responsive overflow-x-auto overflow-hidden">
                                        <table class="table table-striped table-bordered mb-0 text-nowrap align-middle ventas-detalle-seleccionable portal-table portal-table--selectable">
                                            <thead>
                                                <tr>
                                                    <th class="text-center align-middle">Concepto</th>
                                                    <th class="text-center align-middle">Pagos</th>
                                                    <th class="text-center align-middle">Consumos</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <template x-for="c in controlgas" :key="c.id">
                                                    <tr class="pointer" :class="{ selected: selectedRows.controlgas === c.id }" @click="seleccionarFila('controlgas', c.id)">
                                                        <td class="text-center align-middle p-3 " x-text="c.concepto"></td>
                                                        <td class="align-middle p-0" :class="estado == 0 && !multiestacion ? '' : 'disabledOP'">
                                                            <template x-if="estado == 0 && !multiestacion">
                                                                <div class="position-relative">
                                                                    <span class="position-absolute top-50 start-0 translate-middle-y ps-3">$</span>
                                                                    <input type="text" inputmode="decimal" class="border-0 p-3 text-end w-100 bg-transparent" style="padding-left: 25px !important;" :value="formatInputNumber(c.pago)" @input="formatNumericInput($event, c, 'pago')"
                                                                        @keyup.debounce="editControlgas(c.id, 'pago', c.pago, $event.target)">
                                                                </div>
                                                            </template>
                                                            <template x-if="estado != 0 || multiestacion">
                                                                <span class="p-3 d-block text-end" x-text="'$ ' + formatNum(c.pago)"></span>
                                                            </template>
                                                        </td>

                                                        <td class="align-middle p-0" :class="estado == 0 && !multiestacion ? '' : 'disabledOP'">
                                                            <template x-if="estado == 0 && !multiestacion">
                                                                <div class="position-relative">
                                                                    <span class="position-absolute top-50 start-0 translate-middle-y ps-3">$</span>
                                                                    <input type="text" inputmode="decimal" class="border-0 p-3 text-end w-100 bg-transparent" style="padding-left: 25px !important;" :value="formatInputNumber(c.consumo)" @input="formatNumericInput($event, c, 'consumo')"
                                                                        @keyup.debounce="editControlgas(c.id, 'consumo', c.consumo, $event.target)">
                                                                </div>
                                                            </template>

                                                            <template x-if="estado != 0 || multiestacion">
                                                                <span class="p-3 d-block text-end" x-text="'$ ' + formatNum(c.consumo)"></span>
                                                            </template>
                                                        </td>
                                                    </tr>
                                                </template>
                                                <tr class="table-dark">
                                                    <th class="text-center text-white">TOTAL 3</th>
                                                    <td class="align-middle text-end"><strong x-text="'$ ' + formatNum(pago_total)"></strong></td>
                                                    <td class="align-middle text-end"><strong x-text="'$ ' + formatNum(totales1234.total3)"></strong></td>
                                                </tr>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>

                    </div>
                </div>

                <!---------- DIFERENCIAS ---------->
                <div class="col-12">
                    <div class="card">
                        <div class="card-body p-0">
                            <div class="table-responsive overflow-x-auto overflow-hidden">
                                <table class="table table-striped table-bordered mb-0 text-nowrap align-middle">
                                    <tr>
                                        <th>C TOTAL (1+2+3)</th>
                                        <td class="align-middle pointer  text-end"><strong x-text="'$ ' + formatNum(totales1234.cTotal)"></strong></td>
                                    </tr>
                                    <tr>
                                        <th>DIFERENCIA (B-C)</th>
                                        <td class="align-middle pointer  text-end">
                                            <strong x-text="'$ ' + formatNum(totales1234.cTotal - totales_ventas.totalNeto)" :class="{'text-danger': (totales1234.cTotal - totales_ventas.totalNeto) < 0}"></strong>
                                        </td>
                                    </tr>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>

                <!---------- PAGO CLIENTES ---------->
                <div class="col-12">
                    <div class="card">
                        <div class="card-header text-bg-primary">
                            <div class="d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-2">
                                <h5 class="mb-0 text-white"><i class="ti ti-cash me-2"></i>Pago clientes</h5>
                            </div>
                        </div>
                        <div class="card-body p-0">
                            <div class="row">
                                <div class="col-12" id="divPagoClientes">
                                    <div class="table-responsive overflow-x-auto overflow-hidden">
                                        <table class="table table-striped table-bordered mb-0 text-nowrap align-middle ventas-detalle-seleccionable portal-table portal-table--selectable">
                                            <thead>
                                                <tr>
                                                    <th class="text-center align-middle">Concepto</th>
                                                    <th class="text-center align-middle">Importe</th>
                                                    <th class="text-center align-middle">Nota</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <template x-for="pc in pago_clientes" :key="pc.id">
                                                    <tr class="pointer" :class="{ selected: selectedRows.pagoClientes === pc.id }" @click="seleccionarFila('pagoClientes', pc.id)">
                                                        <th class="align-middle " x-text="pc.concepto"></th>
                                                        <td class="align-middle p-0" :class="estado == 0 && !multiestacion ? '' : 'disabledOP'">
                                                            <template x-if="estado == 0 && !multiestacion">
                                                                <div class="position-relative">
                                                                    <span
                                                                        class="position-absolute top-50 start-0 translate-middle-y ps-3">$</span>
                                                                    <input type="text" inputmode="decimal" class="border-0 p-3 text-end w-100 bg-transparent" style="padding-left: 25px !important;" :value="formatInputNumber(pc.importe)" @input="formatNumericInput($event, pc, 'importe')"
                                                                        @keyup.debounce="editPagoCliente(pc.id, 'importe', pc.importe, $event.target)">
                                                                </div>
                                                            </template>
                                                            <template x-if="estado != 0 || multiestacion">
                                                                <span class="p-3 d-block text-end" x-text="'$ ' + formatNum(pc.importe)"> </span></template>
                                                        </td>
                                                        <td class="align-middle p-0" :class="estado == 0 && !multiestacion ? '' : 'disabledOP'">
                                                            <template x-if="estado == 0 && !multiestacion">
                                                                <input type="text" class="border-0 p-3 w-100 text-center bg-transparent"
                                                                    x-model="pc.nota"
                                                                    @keyup.debounce="editPagoCliente(pc.id, 'nota', pc.nota, $event.target)">
                                                            </template>
                                                            <template x-if="estado != 0 || multiestacion">
                                                                <span class="p-3 d-block text-center" x-text="pc.nota || ''"></span>
                                                            </template>
                                                        </td>
                                                    </tr>
                                                </template>
                                                <tr class="table-dark">
                                                    <th class="text-center text-white">TOTAL 4</th>
                                                    <td class="align-middle text-end"><strong x-text="'$ ' + formatNum(total_pago_clientes)"></strong></td>
                                                    <td class="align-middle text-end"></td>
                                                </tr>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!---------- DIFERENCIAS PAGO CLIENTES ---------->
                <div class="col-12">
                    <div class="card">
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-striped table-bordered mb-0 text-nowrap align-middle">
                                    <tr>
                                        <td class="align-middle text-center">DIF PAGO DE CLIENTES</td>
                                        <td class="align-middle text-center">
                                            <strong x-text="'$ ' + formatNum(pago_total - total_pago_clientes)"></strong>
                                        </td>
                                        <td class="align-middle text-center">(4-5)</td>
                                    </tr>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>


                <!---------- OBSERVACIONES ---------->
                <div class="col-12">
                    <div class="card">
                        <div class="card-header text-bg-primary">
                            <div class="d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-2">
                                <h5 class="mb-0 text-white"><i class="ti ti-eye me-2"></i>Observaciones</h5>
                            </div>
                        </div>
                        <div class="card-body p-0">
                            <textarea class="form-control border-0 p-4" style="height:200px;" placeholder="Escribe tus observaciones aquí..." x-model="observaciones" @keyup="editObservaciones($event.target)"
                                :disabled="multiestacion || estado != 0">
</textarea>
                        </div>
                    </div>
                </div>

                <!---------- FIRMA ---------->
                <template x-if="!multiestacion && estado == 0">
                    <div class="col-12">
                        <div class="card border-0 bg-white">

                            <!-- Encabezado con icono circular -->
                            <div class="card-header text-bg-primary py-3 border-0">
                                <div class="d-flex align-items-center justify-content-between">
                                    <div class="d-flex align-items-center">
                                        <div class="rounded-circle bg-white text-primary d-flex align-items-center justify-content-center flex-shrink-0" style="width:45px;height:45px;">
                                            <i class="ti ti-signature fs-6"></i>
                                        </div>
                                        <div class="ms-3">
                                            <h5 class="mb-0 text-white">Firma de quien elabora</h5>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Cuerpo con pad punteado y checkbox de términos -->
                            <div class="card-body p-3">
                                <div id="signature-pad" class="signature-pad-wrapper" :style="firmaPadInvalido ? 'border: 2px dashed #dc3545; border-radius: 6px; cursor: crosshair;' : 'border: 2px dashed #adb5bd; border-radius: 6px; cursor: crosshair;'">
                                    <div class="signature-pad--body">
                                        <canvas id="canvas" style="width: 100%; height: 250px; display: block;"></canvas>
                                    </div>
                                </div>

                                <div class="form-check mt-3">
                                    <input class="form-check-input" :class="{'is-invalid': firmaTerminosInvalidos}" type="checkbox" id="terminosid" x-model="aceptoTerminos" @change="if (aceptoTerminos) firmaTerminosInvalidos = false">
                                    <label class="form-check-label" for="terminosid">
                                        <strong class="text-primary">Acepto los resultados del corte del día: <?= $fecha ?></strong>
                                    </label>
                                </div>
                            </div>

                            <!-- Botón inferior a lo ancho pegado a la tarjeta -->
                            <button type="button" class="btn bg-danger-subtle text-danger w-100 rounded-top-0" style="border-bottom-left-radius: 6px; border-bottom-right-radius: 6px;" @click="limpiarFirma">
                                <i class="ti ti-eraser me-1"></i> Repetir firma
                            </button>

                        </div>
                    </div>
                </template>

            </div>
        </div>


        <!---------- FIRMAS DEL PERSONAL ---------->
        <template x-if="estado == 1">
            <div class="col-12">
                <div class="row g-3 mt-1 align-items-stretch">

                    <!-- CARD DE QUIEN ELABORÓ -->
                    <div class="col-xl-4 col-lg-4 col-md-6">
                        <div class="card h-100">

                            <div class="card-header bg-primary text-white py-3 border-0">
                                <div class="d-flex align-items-center">
                                    <div class="rounded-circle bg-white text-primary d-flex align-items-center justify-content-center flex-shrink-0" style="width:50px;height:50px;">
                                        <i class="ti ti-signature fs-6"></i>
                                    </div>
                                    <div class="ms-3">
                                        <h6 class="mb-0 text-white">Nombre y firma de quien elaboró</h6>
                                    </div>
                                </div>
                            </div>

                            <div class="card-body flex-fill d-flex justify-content-center align-items-center text-center p-4">

                                <!-- YA FIRMÓ -->
                                <template x-if="firmasElaboro">
                                    <div class="w-100 h-100 d-flex justify-content-center align-items-center">
                                        <template x-if="firmasElaboro.firma_url">
                                            <div class="ratio ratio-1x1 w-100 mx-auto" style="max-width:220px;">
                                                <img :src="firmasElaboro.firma_url" class="img-fluid object-fit-contain p-3" :alt="'Firma de ' + firmasElaboro.nombre_usuario">
                                            </div>
                                        </template>
                                        <template x-if="!firmasElaboro.firma_url">
                                            <div class="ratio ratio-1x1 w-100 mx-auto" style="max-width:220px;">
                                                <div class="d-flex flex-column justify-content-center align-items-center text-center p-3">
                                                    <i class="ti ti-signature-off text-gray mb-3" style="font-size:100px;"></i>
                                                    <small class="text-muted">La firma está registrada, pero su imagen no está disponible.</small>
                                                </div>
                                            </div>
                                        </template>
                                    </div>
                                </template>

                                <!-- NO HA FIRMADO -->
                                <template x-if="!firmasElaboro">
                                    <div class="w-100 h-100 d-flex flex-column justify-content-center align-items-center">
                                        <i class="ti ti-signature-off text-gray mb-3" style="font-size:100px;"></i>
                                        <div class="text-muted">¡Falta la firma de quien elaboró!</div>
                                    </div>
                                </template>

                            </div>

                            <!-- Footer -->
                            <div class="card-footer bg-light text-center">
                                <template x-if="firmasElaboro">
                                    <h6 class="mb-0 fw-semibold" x-text="firmasElaboro.nombre_usuario"></h6>
                                </template>
                                <template x-if="!firmasElaboro"><small class="text-muted">Sin firmar</small></template>
                            </div>

                        </div>
                    </div>

                    <!-- CARD DE QUIEN SUPERVISÓ -->
                    <div class="col-xl-4 col-lg-4 col-md-6">
                        <div class="card h-100">

                            <div class="card-header bg-primary text-white py-3 border-0">
                                <div class="d-flex align-items-center">

                                    <div class="rounded-circle bg-white text-primary d-flex align-items-center justify-content-center flex-shrink-0" style="width:50px;height:50px;">
                                        <i class="ti ti-shield-check fs-6"></i>
                                    </div>

                                    <div class="ms-3">
                                        <h6 class="mb-0 text-white">Nombre y firma de4 quien supervisó</h6>
                                    </div>

                                </div>
                            </div>

                            <!-- Body -->
                            <div class="card-body d-flex justify-content-center align-items-center text-center">

                                <!-- YA FIRMÓ -->
                                <template x-if="firmasSuperviso">
                                    <div class="w-100 h-100 d-flex flex-column justify-content-center align-items-center">
                                        <i class="ti ti-signature text-primary mb-3" style="font-size:100px;"></i>
                                        <h6 class="text-dark mb-2">El formato se firmó por un medio electrónico.</h6>
                                        <h6 class="text-dark mb-0"><strong x-text="firmasSuperviso.fecha_formateada"></strong></h6>
                                    </div>
                                </template>

                                <!-- PUEDE FIRMAR -->
                                <template x-if="!firmasSuperviso && esSuperviso">
                                    <div class="w-100 h-100 d-flex flex-column justify-content-center align-items-center">

                                        <h4 class="text-primary">Recepción de Token</h4>
                                        <small class="text-secondary mb-3">Ingrese el token de seguridad que recibió por Telegram o correo electrónico. Si aún no lo ha generado, haga clic en alguno de los siguientes botones para solicitarlo:</small>

                                        <div class="row">

                                            <div class="col-md-6 mb-3">
                                                <button class="btn btn-success" @click="crearToken('telegram')" :disabled="enviandoToken">
                                                    <span x-show="enviandoToken" class="spinner-border spinner-border-sm me-1"></span>
                                                    <i class="ti ti-brand-telegram me-1" x-show="!enviandoToken"></i>Generar token Via Telegram
                                                </button>
                                            </div>

                                            <div class="col-md-6 mb-3">
                                                <button class="btn btn-info text-white" @click="crearToken('email')" :disabled="enviandoToken">
                                                    <span x-show="enviandoToken" class="spinner-border spinner-border-sm me-1"></span>
                                                    <i class="ti ti-mail me-1" x-show="!enviandoToken"></i>
                                                    Generar token Via Email
                                                </button>
                                            </div>

                                            <div class="col-12">
                                                <div class="input-group">
                                                    <input type="text" class="form-control" :class="{'is-invalid': tokenInputInvalido}" placeholder="Token de seguridad" x-model="tokenInput" @input="tokenInputInvalido = false">
                                                    <button class="btn btn-outline-success" type="button" @click="firmarConToken('Superviso')" :disabled="enviandoToken">
                                                        <span x-show="enviandoToken" class="spinner-border spinner-border-sm me-1"></span> Firmar
                                                    </button>
                                                </div>
                                            </div>

                                        </div>

                                    </div>
                                </template>

                                <!-- NO PUEDE FIRMAR -->
                                <template x-if="!firmasSuperviso && !esSuperviso">
                                    <div class="w-100 h-100 d-flex flex-column justify-content-center align-items-center">
                                        <i class="ti ti-signature-off text-gray mb-3" style="font-size:100px;"></i>
                                        <h6 class="text-muted mb-0">¡Falta la firma de quien supervisó!</h6>
                                    </div>
                                </template>
                            </div>

                            <!-- Footer -->
                            <div class="card-footer bg-light text-center">
                                <template x-if="firmasSuperviso">
                                    <h6 class="mb-1 fw-semibold" x-text="firmasSuperviso.nombre_usuario"></h6>
                                </template>

                                <template x-if="!firmasSuperviso">
                                    <small class="text-muted">Pendiente de firma</small>
                                </template>
                            </div>

                        </div>
                    </div>

                    <!-- CARD DEL VO.BO -->
                    <div class="col-xl-4 col-lg-4 col-md-6">
                        <div class="card h-100">

                            <div class="card-header bg-primary text-white py-3 border-0">
                                <div class="d-flex align-items-center">
                                    <div class="rounded-circle bg-white text-primary d-flex align-items-center justify-content-center flex-shrink-0" style="width:50px;height:50px;"><i class="ti ti-circle-check fs-6"></i></div>
                                    <div class="ms-3">
                                        <h6 class="mb-0 text-white">Nombre y firma de Vo.Bo.</h6>
                                    </div>
                                </div>
                            </div>

                            <!-- YA FIRMÓ -->
                            <template x-if="firmasVoBo">
                                <div class="w-100 h-100 d-flex flex-column justify-content-center align-items-center">

                                    <i class="ti ti-signature text-primary mb-3" style="font-size:100px;"></i>
                                    <h6 class="text-dark mb-2">El formato se firmó por un medio electrónico.</h6>
                                    <h6 class="text-dark mb-0"><strong x-text="firmasVoBo.fecha_formateada"></strong></h6>

                                </div>
                            </template>

                            <!-- PUEDE FIRMAR -->
                            <template x-if="!firmasVoBo && esVoBo">
                                <div class="w-100 h-100 d-flex flex-column justify-content-center align-items-center">

                                    <h4 class="text-primary">Recepción de Token</h4>
                                    <small class="text-secondary mb-3">
                                        Ingrese el token de seguridad que recibió por Telegram o correo electrónico.
                                        Si aún no lo ha generado, haga clic en alguno de los siguientes botones para solicitarlo.
                                    </small>

                                    <div class="row w-100">

                                        <div class="col-md-6 mb-3">
                                            <button class="btn btn-success w-100" @click="crearToken('telegram')" :disabled="enviandoToken">
                                                <span x-show="enviandoToken" class="spinner-border spinner-border-sm me-1"></span>
                                                <i class="ti ti-brand-telegram me-1" x-show="!enviandoToken"></i> Generar token vía Telegram
                                            </button>
                                        </div>

                                        <div class="col-md-6 mb-3">
                                            <button class="btn btn-info text-white w-100" @click="crearToken('email')" :disabled="enviandoToken">
                                                <span x-show="enviandoToken" class="spinner-border spinner-border-sm me-1"></span>
                                                <i class="ti ti-mail me-1" x-show="!enviandoToken"></i> Generar token vía Email
                                            </button>
                                        </div>

                                        <div class="col-12">
                                            <div class="input-group">
                                                <input type="text" class="form-control" :class="{'is-invalid': tokenInputInvalido}" placeholder="Token de seguridad" x-model="tokenInput" @input="tokenInputInvalido = false">
                                                <button class="btn btn-outline-success" type="button" @click="firmarConToken('VoBo')" :disabled="enviandoToken">
                                                    <span x-show="enviandoToken" class="spinner-border spinner-border-sm me-1"></span> Firmar
                                                </button>
                                            </div>
                                        </div>

                                    </div>

                                </div>
                            </template>

                            <!-- NO PUEDE FIRMAR -->
                            <template x-if="!firmasVoBo && !esVoBo">
                                <div class="w-100 h-100 d-flex flex-column justify-content-center align-items-center">
                                    <i class="ti ti-signature-off text-gray mb-3" style="font-size:100px;"></i>
                                    <h6 class="text-muted mb-0">¡Falta la firma de Vo.Bo.!</h6>
                                </div>
                            </template>

                            <!-- Footer -->
                            <div class="card-footer bg-light text-center">
                                <template x-if="firmasVoBo">
                                    <h6 class="mb-1 fw-semibold" x-text="firmasVoBo.nombre_usuario"></h6>
                                </template>
                                <template x-if="!firmasVoBo"><small class="text-muted"> Pendiente de firma </small></template>
                            </div>

                        </div>
                    </div>

                </div>
            </div>
        </template>

    </div>

    <div class="modal fade" id="modalDocumento" tabindex="-1" data-bs-backdrop="static" data-bs-keyboard="false">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header bg-primary">
                    <h5 class="modal-title text-white">
                    <i class="ti ti-clipboard-plus"></i>    
                    Agregar Documento</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <h6 class="mb-2 form-label">* Documento:</h6>
                    <select class="form-select mb-1" :class="{'is-invalid': erroresDocumento.nombre}" x-model="nuevoDocumento.nombre" @change="if (nuevoDocumento.nombre) erroresDocumento.nombre = false">
                        <option value="">Selecciona una opcion...</option>
                        <option value="Ficha prosegur">Ficha prosegur</option>
                        <option value="Ficha 1 prosegur">Ficha 1 prosegur</option>
                        <option value="Ficha 2 prosegur">Ficha 2 prosegur</option>
                        <option value="Ficha 3 prosegur">Ficha 3 prosegur</option>
                        <option value="Ficha banco">Ficha banco</option>
                        <option value="Corte cierre de efectivale">Corte cierre de efectivale</option>
                        <option value="Cierres de lote">Cierres de lote</option>
                        <option value="Corte">Corte</option>
                        <option value="Documento/archivo adicional">Documento/archivo adicional</option>
                        <option value="Ficha BBVA">Ficha BBVA</option>
                    </select>
                    <h6 class="mb-2 mt-3 form-label">* Documento:</h6>
                    <input class="form-control" :class="{'is-invalid': erroresDocumento.file}" type="file" id="inputDocumento" @change="nuevoDocumento.file = $event.target.files[0]; if (nuevoDocumento.file) erroresDocumento.file = false">
                </div>
                <div class="modal-footer">
                    <div class="row g-0 ms-auto w-100 justify-content-end">
                        <div class="col-12 col-md-auto d-grid mb-2">
<button type="button" class="btn bg-danger-subtle text-danger me-0 me-md-2" data-bs-dismiss="modal">
                        <i class="ti ti-x"></i>    
                        Cancelar</button>
                        </div>

<div class="col-12 col-md-auto d-grid mb-2">
                    <button type="button" class="btn btn-success" @click="guardarDocumento" :disabled="subiendoDocumento">
                        <span x-show="subiendoDocumento" class="spinner-border spinner-border-sm me-1"></span>
                        <i class="ti ti-check"></i>
                        <i x-show="!subiendoDocumento"></i> Guardar
                    </button>
</div>
                </div>
                </div>
                    
            </div>
        </div>
    </div>
