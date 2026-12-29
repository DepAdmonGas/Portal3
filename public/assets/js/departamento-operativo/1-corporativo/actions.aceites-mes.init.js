document.addEventListener('alpine:init', () => {
Alpine.data('aceitesMesComponent', () => ({
year: null,
mes: null,
idMesDb: null,
idEstacion: null,
multiestacion: false,
finalizado: false,
puedeEditar: false,
puedeEliminar: false,
totalDias: 0,
nombreEstacion: '',

loading: false,
errorCargaReporte: false,
rows: [],
selectedRowId: null,
totals: {},
documentos: [],
facturas: [],
diferencias: [],
selectedModalRows: { documentos: null, facturas: null, diferencias: null, puntajes: null },
puntajes: { promedio_ficha: 0, promedio_factura_doc: 0, promedio_factura_anexo: 0 },

tempValues: {},
saveCounters: new WeakMap(),
saveIndicators: new WeakMap(),
saveParentStates: new Map(),
saveTimeouts: new Map(),
saveRequests: new Set(),
saveRequestByInput: new WeakMap(),
saveFailures: new Map(),
saveLastNoticeAt: 0,
finalizandoInventario: false,
documentoEditId: null,
documentoEdit: {},
documentoFiles: { ficha_deposito: null, imagen_bodega: null, factura_venta: null },
facturaForm: { fecha: '', concepto: '' },
facturaArchivo: null,
csvFile: null,
diferenciaForm: { id_aceite: 0, idAceiteCode: 0, concepto: '', diferencia: 0, comentario: '' },
detalleDiferencia: { id: 0, fecha: '', fecha_formateada: '', concepto: '', diferencia: 0, documento: '', documento_disponible: false, comentario: '' },

subiendoDocumento: false,
subiendoFactura: false,
importando: false,
descargandoExcel: false,
_editTimeout: null,

get nombreMes() {
return ['Enero','Febrero','Marzo','Abril','Mayo','Junio',
'Julio','Agosto','Septiembre','Octubre','Noviembre','Diciembre'][this.mes - 1] || '';
},

init() {
const c = document.getElementById('aceites-mes-container');
if (!c) return;
this.year = parseInt(c.dataset.year);
this.mes = parseInt(c.dataset.mes);
this.idMesDb = parseInt(c.dataset.idMesDb);
this.idEstacion = parseInt(c.dataset.idEstacion);
this.multiestacion = c.dataset.multiestacion === 'true';
this.finalizado = c.dataset.finalizado === 'true';
this.puedeEditar = c.dataset.puedeEditar === 'true';
this.puedeEliminar = c.dataset.puedeEliminar === 'true';
this.totalDias = parseInt(c.dataset.diasEnMes);
this.nombreEstacion = c.dataset.nombreEstacion || '';
this.cargarDatos();
this.cargarDiferencias();
},

async cargarDatos() {
this.loading = true;
this.errorCargaReporte = false;
try {
const resp = await axios.get('/departamento-operativo/aceites-mes/data', {
params: { id_mes: this.idMesDb }
});
if (resp.data?.success !== true) throw new Error('No fue posible cargar el resumen de aceites.');
this.rows = resp.data.data;
this.totals = resp.data.totals;
this.finalizado = resp.data.finalizado;
this.initTempValues();
} catch (err) {
this.errorCargaReporte = true;
console.error('Error cargando datos de aceites', err);
} finally {
this.loading = false;
}
},

initTempValues() {
const tv = {};
for (const row of this.rows) {
tv[row.id] = {
pedido: row.pedido || 0,
inventario_bodega: row.inventario_bodega || 0,
inventario_exibidores: row.inventario_exibidores || 0,
producto_facturado: row.producto_facturado || 0,
factura_venta_mostrador: row.factura_venta_mostrador || 0,
};
}
this.tempValues = tv;
},

formatInputNumber(value) {
if (value === null || value === undefined || value === '') return '';
const normalized = String(value).replace(/,/g, '').replace(/[^0-9.]/g, '');
const parts = normalized.split('.');
const integer = parts.shift() || '';
const decimals = parts.join('');
const grouped = integer.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
return normalized.includes('.') ? grouped + '.' + decimals : grouped;
},

formatNumericInput(event, row, field) {
const input = event.target;
const raw = input.value;
const cursor = input.selectionStart ?? raw.length;
const digitsBeforeCursor = raw.slice(0, cursor).replace(/,/g, '').replace(/[^0-9.]/g, '').length;
const normalized = raw.replace(/,/g, '').replace(/[^0-9.]/g, '');
const parts = normalized.split('.');
const integer = parts.shift() || '';
const decimals = parts.join('');
const grouped = integer.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
const formatted = normalized.includes('.') ? grouped + '.' + decimals : grouped;
this.tempValues[row.id][field] = normalized;
row[field] = normalized;
input.value = formatted;
let nextCursor = 0;
let numericChars = 0;
while (nextCursor < formatted.length && numericChars < digitsBeforeCursor) {
if (/[0-9.]/.test(formatted[nextCursor])) numericChars++;
nextCursor++;
}
input.setSelectionRange(nextCursor, nextCursor);
},

limpiarErrorCampo(elemento) {
if (elemento) elemento.classList.remove('is-invalid');
},

marcarCamposObligatorios(ids) {
ids.forEach(id => document.getElementById(id)?.classList.add('is-invalid'));
Notify['error']('Completa los campos obligatorios.');
},

seleccionarFila(row) {
if (this.selectedRowId === row.id) return;
this.selectedRowId = row.id;
},

seleccionarFilaModal(tabla, id) {
if (this.selectedModalRows[tabla] === id) return;
this.selectedModalRows[tabla] = id;
},

getDiaria(row, dia, campo) {
if (!row.diarias || !row.diarias[dia]) return campo === 'importe' ? '0.00' : 0;
return campo === 'importe' ? formatNum(row.diarias[dia].importe) : formatNum(row.diarias[dia].cantidad, 0);
},

totalDiariaCantidad(row) {
if (!row.diarias) return '0';
let total = 0;
for (let d = 1; d <= this.totalDias; d++) {
if (row.diarias[d]) total += parseFloat(row.diarias[d].cantidad) || 0;
}
return formatNum(total, 0);
},

totalDiariaImporte(row) {
if (!row.diarias) return '0.00';
let total = 0;
for (let d = 1; d <= this.totalDias; d++) {
if (row.diarias[d]) total += parseFloat(row.diarias[d].importe) || 0;
}
return formatNum(total);
},

sumDiaria(dia, campo) {
let total = 0;
for (const row of this.rows) {
if (row.diarias && row.diarias[dia]) {
total += parseFloat(row.diarias[dia][campo]) || 0;
}
}
return total;
},

sumDiariaTotal(campo) {
let total = 0;
for (const row of this.rows) {
if (!row.diarias) continue;
for (let d = 1; d <= this.totalDias; d++) {
if (row.diarias[d]) total += parseFloat(row.diarias[d][campo]) || 0;
}
}
return total;
},

inventarioInicial(row) {
return (parseInt(row.bodega) || 0) + (parseInt(row.exibidores) || 0);
},

inventarioFinal(row) {
return this.inventarioInicial(row) + (parseInt(row.pedido) || 0) - (parseInt(row.ventas_mes) || 0);
},

fisicoFinal(row) {
return (parseInt(row.inventario_bodega) || 0) + (parseInt(row.inventario_exibidores) || 0);
},

diferencia(row) {
return this.fisicoFinal(row) - this.inventarioFinal(row);
},

diferenciaPrecio(row) {
return (parseFloat(row.precio) || 0) * this.diferencia(row);
},

factotal(row) {
return (parseFloat(row.producto_facturado) || 0) + (parseFloat(row.factura_venta_mostrador) || 0);
},

diffactura(row) {
return this.factotal(row);
},

sum(campo) {
let total = 0;
for (const row of this.rows) {
switch (campo) {
case 'bodega': total += parseInt(row.bodega) || 0; break;
case 'exibidores': total += parseInt(row.exibidores) || 0; break;
case 'inventarioI': total += this.inventarioInicial(row); break;
case 'pedido': total += parseInt(row.pedido) || 0; break;
case 'ventasM': total += parseInt(row.ventas_mes) || 0; break;
case 'inventarioF': total += this.inventarioFinal(row); break;
case 'inventario_bodega': total += parseInt(row.inventario_bodega) || 0; break;
case 'inventario_exibidores': total += parseInt(row.inventario_exibidores) || 0; break;
case 'inventario_final': total += this.fisicoFinal(row); break;
case 'diferencia': total += this.diferencia(row); break;
case 'difPrecio': total += this.diferenciaPrecio(row); break;
case 'factotal': total += this.factotal(row); break;
}
}
return total;
},

setInputSaving(input, active) {
if (!input || !input.parentElement) return;
const parent = input.parentElement;
let counter = this.saveCounters.get(input) || 0;
let indicator = this.saveIndicators.get(input);

if (active) {
this.limpiarErrorGuardado(input);
counter++;
this.saveCounters.set(input, counter);
if (!indicator) {
const parentState = this.saveParentStates.get(parent) || {
count: 0,
addedPosition: !parent.classList.contains('position-relative'),
};
if (parentState.addedPosition) parent.classList.add('position-relative');
parentState.count++;
this.saveParentStates.set(parent, parentState);
indicator = document.createElement('span');
indicator.className = 'spinner-border spinner-border-sm text-primary position-absolute top-50 end-0 translate-middle-y me-2';
indicator.setAttribute('role', 'status');
indicator.setAttribute('aria-label', 'Guardando');
indicator.style.pointerEvents = 'none';
parent.appendChild(indicator);
this.saveIndicators.set(input, indicator);
}
return;
}

counter = Math.max(0, counter - 1);
if (counter > 0) {
this.saveCounters.set(input, counter);
return;
}
this.saveCounters.delete(input);
indicator?.remove();
this.saveIndicators.delete(input);
const parentState = this.saveParentStates.get(parent);
if (parentState) {
parentState.count--;
if (parentState.count <= 0) {
if (parentState.addedPosition) parent.classList.remove('position-relative');
this.saveParentStates.delete(parent);
}
}
},

limpiarErrorGuardado(input) {
if (!input) return;
input.classList.remove('is-invalid');
input.removeAttribute('aria-invalid');
input.removeAttribute('title');
},

marcarErrorGuardado(input, error) {
const agotado = error?.code === 'ECONNABORTED' || error?.code === 'ETIMEDOUT';
const mensaje = agotado
? 'El servidor tardó más de 15 segundos y no confirmó el guardado. El valor pudo haberse procesado; actualiza la página antes de volver a capturarlo.'
: (error?.response?.data?.message || error?.message || 'No fue posible confirmar el guardado. Actualiza la página antes de volver a capturar el valor.');

if (input) {
input.classList.add('is-invalid');
input.setAttribute('aria-invalid', 'true');
input.setAttribute('title', mensaje);
}

const ahora = Date.now();
if (ahora - this.saveLastNoticeAt > 3000) {
this.saveLastNoticeAt = ahora;
Notify['error'](agotado ? mensaje : 'No se confirmó el guardado. Revisa el campo marcado.');
}
},

persistirCampoPendiente(input, token) {
const pendiente = this.saveTimeouts.get(input);
if (!pendiente || pendiente.token !== token) return Promise.resolve();
this.saveTimeouts.delete(input);

const anterior = this.saveRequestByInput.get(input) || Promise.resolve();
let request;
request = anterior.catch(() => {}).then(async () => {
const resp = await axios.post('/departamento-operativo/aceites-mes/editar-campo', {
id: pendiente.id,
campo: pendiente.campo,
valor: pendiente.valor,
log: 1
}, { timeout: 15000 });
if (resp.data?.success !== true) throw new Error(resp.data?.message || 'Error al actualizar el campo');
const valores = this.tempValues[pendiente.id];
if (valores && valores[pendiente.campo] === pendiente.captura && typeof resp.data.valor === 'number') {
const fila = this.rows.find(row => row.id === pendiente.id);
if (fila) fila[pendiente.campo] = resp.data.valor;
valores[pendiente.campo] = resp.data.valor;
}
this.saveFailures.delete(input);
this.limpiarErrorGuardado(input);
}).catch(error => {
this.saveFailures.set(input, error);
this.marcarErrorGuardado(input, error);
throw error;
}).finally(() => {
this.saveRequests.delete(request);
if (this.saveRequestByInput.get(input) === request) this.saveRequestByInput.delete(input);
this.setInputSaving(input, false);
});

this.saveRequestByInput.set(input, request);
this.saveRequests.add(request);
return request;
},

async esperarGuardadosPendientes() {
const pendientes = [...this.saveTimeouts.entries()];
for (const [input, pendiente] of pendientes) {
clearTimeout(pendiente.timer);
this.persistirCampoPendiente(input, pendiente.token);
}

await Promise.allSettled([...this.saveRequests]);
if (this.saveFailures.size > 0) {
throw this.saveFailures.values().next().value;
}
},

guardarCampo(row, campo, input) {
if (this.finalizado || this.finalizandoInventario || !this.puedeEditar) return;
const tv = this.tempValues[row.id];
if (!tv) return;
const captura = tv[campo];
const valor = parseFloat(String(captura ?? '').replace(/,/g, '')) || 0;
row[campo] = valor;
const previousTimeout = this.saveTimeouts.get(input);
if (previousTimeout) {
clearTimeout(previousTimeout.timer);
this.saveTimeouts.delete(input);
this.setInputSaving(input, false);
}
this.saveFailures.delete(input);
this.setInputSaving(input, true);
// Alpine devuelve una versión reactiva del objeto guardado en el Map.
const token = Symbol();
const pendiente = { id: row.id, campo, captura, valor, token, timer: null };
pendiente.timer = setTimeout(() => {
this.persistirCampoPendiente(input, token).catch(err => console.error('Error editando campo', err));
}, 400);
this.saveTimeouts.set(input, pendiente);
},

abrirModalDocumentos() { this.cargarDocumentos(); new bootstrap.Modal(this.$refs.modalDocumentos).show(); },

async cargarDocumentos() {
this.documentos = [];
try {
const resp = await axios.get('/departamento-operativo/aceites-mes/documentos', { params: { id_mes: this.idMesDb } });
if (resp.data.success) this.documentos = resp.data.data;
} catch (err) { console.error('Error cargando documentos', err); }
},

async subirDocumento() {
if (this.subiendoDocumento) return;
if (!this.documentoFiles.ficha_deposito && !this.documentoFiles.imagen_bodega && !this.documentoFiles.factura_venta && !this.documentoEditId) {
this.marcarCamposObligatorios([]);
document.querySelectorAll('.aceite-documento-input').forEach(input => input.classList.add('is-invalid'));
return;
}
this.subiendoDocumento = true;
const data = new FormData();
data.append('id_mes', this.idMesDb);
if (this.documentoEditId) {
data.append('id', this.documentoEditId);
}
const campos = ['ficha_deposito', 'imagen_bodega', 'factura_venta'];
for (const c of campos) {
if (this.documentoFiles[c]) data.append(c, this.documentoFiles[c]);
}
try {
const url = this.documentoEditId
? '/departamento-operativo/aceites-mes/actualizar-documento'
: '/departamento-operativo/aceites-mes/upload-documento';
const resp = await axios.post(url, data);
if (resp.data.success) {
Notify['success'](resp.data.message);
this.documentoFiles = { ficha_deposito: null, imagen_bodega: null, factura_venta: null };
this.documentoEditId = null;
this.documentoEdit = {};
document.querySelectorAll('.aceite-documento-input').forEach(input => { input.value = ''; input.classList.remove('is-invalid'); });
await this.cargarDocumentos();
} else {
Notify['error'](resp.data.message);
}
} catch (err) {
Notify['error']('Error al subir documento');
} finally {
this.subiendoDocumento = false;
}
},

editarDocumento(doc) {
this.documentoEdit = Object.assign({}, doc);
this.documentoEditId = doc.id;
this.documentoFiles = { ficha_deposito: null, imagen_bodega: null, factura_venta: null };
},

cancelarEdicionDocumento() {
this.documentoEditId = null;
this.documentoEdit = {};
this.documentoFiles = { ficha_deposito: null, imagen_bodega: null, factura_venta: null };
},

abrirModalFacturas() { this.cargarFacturas(); new bootstrap.Modal(this.$refs.modalFacturas).show(); },

async cargarFacturas() {
this.facturas = [];
try {
const resp = await axios.get('/departamento-operativo/aceites-mes/facturas', { params: { id_mes: this.idMesDb } });
if (resp.data.success) this.facturas = resp.data.data;
} catch (err) { console.error('Error cargando facturas', err); }
},

async subirFactura() {
if (this.subiendoFactura) return;
const faltantes = [];
if (!this.facturaForm.fecha) faltantes.push('aceite-factura-fecha');
if (!this.facturaForm.concepto) faltantes.push('aceite-factura-concepto');
if (!this.facturaArchivo) faltantes.push('aceite-factura-archivo');
if (faltantes.length) { this.marcarCamposObligatorios(faltantes); return; }
this.subiendoFactura = true;
const data = new FormData();
data.append('id_mes', this.idMesDb);
data.append('fecha', this.facturaForm.fecha);
data.append('concepto', this.facturaForm.concepto);
data.append('archivo', this.facturaArchivo);
try {
const resp = await axios.post('/departamento-operativo/aceites-mes/upload-factura', data);
if (resp.data.success) {
Notify['success'](resp.data.message);
this.facturaForm = { fecha: '', concepto: '' };
this.facturaArchivo = null;
['aceite-factura-fecha', 'aceite-factura-concepto', 'aceite-factura-archivo'].forEach(id => {
const input = document.getElementById(id);
if (input) { input.classList.remove('is-invalid'); if (input.type === 'file') input.value = ''; }
});
await this.cargarFacturas();
} else {
Notify['error'](resp.data.message);
}
} catch (err) {
Notify['error']('Error al subir factura');
} finally {
this.subiendoFactura = false;
}
},

abrirModalDiferencias() { this.cargarDiferencias(); new bootstrap.Modal(this.$refs.modalDiferencias).show(); },

async cargarDiferencias() {
this.diferencias = [];
try {
const resp = await axios.get('/departamento-operativo/aceites-mes/diferencias', { params: { id_mes: this.idMesDb } });
if (resp.data.success) this.diferencias = resp.data.data;
} catch (err) { console.error('Error cargando diferencias', err); }
},

pagoExiste(reportId, idAceite) {
return this.diferencias.some(d =>
String(d.id_aceite) === String(reportId) ||
String(d.nomaceite) === String(idAceite)
);
},

abrirModalDiferencia(reportId, noAceite, concepto, diferencia) {
this.diferenciaForm = { id_aceite: reportId, idAceiteCode: noAceite, concepto: concepto, diferencia: diferencia, comentario: '' };
new bootstrap.Modal(this.$refs.modalPagoDiferencia).show();
},

verDetalleDiferencia(reportId, idAceite, concepto) {
const diff = this.diferencias.find(d =>
String(d.id_aceite) === String(reportId) ||
String(d.nomaceite) === String(idAceite)
);
if (diff) {
this.detalleDiferencia = {
id: diff.id || 0,
fecha: diff.fecha || '',
fecha_formateada: diff.fecha_formateada || '',
concepto: concepto || '',
diferencia: diff.diferencia || 0,
documento: diff.documento || '',
documento_disponible: Boolean(diff.documento_disponible),
comentario: diff.comentario || ''
};
new bootstrap.Modal(this.$refs.modalDetalleDiferencia).show();
}
},

async pagarDiferencia() {
const fileInput = document.getElementById('docDiferencia');
const comentarioInput = document.getElementById('diferencia-comentario');
const faltantes = [];
if (!fileInput || !fileInput.files[0]) faltantes.push('docDiferencia');
if (!comentarioInput || !comentarioInput.value.trim()) faltantes.push('diferencia-comentario');
if (faltantes.length) {
this.marcarCamposObligatorios(faltantes);
return;
}
const ext = fileInput.value.split('.').pop().toLowerCase();
if (ext !== 'pdf') {
Notify['error']('Solo se permiten archivos PDF');
fileInput.classList.add('is-invalid');
return;
}
fileInput.classList.remove('is-invalid');
const data = new FormData();
data.append('id_aceite', this.diferenciaForm.id_aceite);
data.append('id_mes', this.idMesDb);
data.append('nombre_aceite', this.diferenciaForm.idAceiteCode);
data.append('diferencia', Math.abs(this.diferenciaForm.diferencia));
data.append('comentario', this.diferenciaForm.comentario);
data.append('documento', fileInput.files[0]);
this.loading = true;
try {
const resp = await axios.post('/departamento-operativo/aceites-mes/agregar-diferencia', data);
if (resp.data.success) {
Notify['success'](resp.data.message);
bootstrap.Modal.getInstance(this.$refs.modalPagoDiferencia).hide();
await this.cargarDatos();
await this.cargarDiferencias();
} else {
Notify['error'](resp.data.message);
}
} catch (err) {
Notify['error']('Error al guardar diferencia');
} finally {
this.loading = false;
}
},

async actualizarDocumentoDiferencia() {
const fileInput = document.getElementById('docDiferenciaUpdate');
if (!fileInput || !fileInput.files[0]) {
Notify['error']('Selecciona un archivo PDF');
return;
}
const ext = fileInput.value.split('.').pop().toLowerCase();
if (ext !== 'pdf') {
Notify['error']('Solo se permiten archivos PDF');
return;
}
const data = new FormData();
data.append('id', this.detalleDiferencia.id);
data.append('documento', fileInput.files[0]);
this.loading = true;
try {
const resp = await axios.post('/departamento-operativo/aceites-mes/actualizar-documento-diferencia', data);
if (resp.data.success) {
Notify['success'](resp.data.message);
bootstrap.Modal.getInstance(this.$refs.modalDetalleDiferencia).hide();
await this.cargarDiferencias();
} else {
Notify['error'](resp.data.message);
}
} catch (err) {
Notify['error']('Error al subir documento');
} finally {
this.loading = false;
}
},

async finalizarInventario() {
if (this.loading || this.errorCargaReporte || !this.puedeEditar) return;
if (this.finalizado) { Notify['error']('El inventario ya fue finalizado'); return; }

const conInventarioCalculado = this.rows.filter(row => this.inventarioFinal(row) > 0);
const cierreFisicoPendiente = conInventarioCalculado.filter(row => this.fisicoFinal(row) === 0);
const mensajeCierre = 'Al finalizar, el resumen queda cerrado para edición.';
let contenidoConfirmacion = { text: mensajeCierre };

if (cierreFisicoPendiente.length) {
const detalleCierre = document.createElement('div');
detalleCierre.className = 'text-start';
detalleCierre.innerHTML = `
<p class="mb-3">${mensajeCierre}</p>
<p class="mb-2"><strong>Atención</strong></p>
<ul class="list-unstyled mb-3" role="list">
<li class="d-flex gap-2 mb-1"><span aria-hidden="true">•</span><span><strong>${conInventarioCalculado.length}</strong> con inventario calculado positivo</span></li>
<li class="d-flex gap-2 mb-1"><span aria-hidden="true">•</span><span><strong>${this.rows.length - conInventarioCalculado.length}</strong> con inventario calculado en cero o negativo</span></li>
<li class="d-flex gap-2">
<span aria-hidden="true">•</span>
<div>De los que tienen inventario positivo, <strong>${cierreFisicoPendiente.length}</strong> con cierre físico en cero
<small class="d-block text-break" data-aceites-pendientes></small></div>
</li>
</ul>
<p class="mb-0">Revisa esos ceros antes de finalizar. El cierre físico pasa al mes siguiente.</p>
`;
const conceptos = cierreFisicoPendiente.slice(0, 8).map(row => row.concepto).join(', ');
detalleCierre.querySelector('[data-aceites-pendientes]').textContent =
`${conceptos}${cierreFisicoPendiente.length > 8 ? ', …' : ''}`;
contenidoConfirmacion = { html: detalleCierre };
}

const result = await Swal.fire({
title: '¿Finalizar inventario?',
...contenidoConfirmacion,
icon: 'warning',
showCancelButton: true,
confirmButtonText: 'Sí, finalizar',
cancelButtonText: 'Cancelar',
confirmButtonColor: '#28a745',
});
if (!result.isConfirmed) return;

const warning = await Swal.fire({
title: 'Mensaje',
html: '<p style="font-size: 1.2em">En caso de tener alguna diferencia en algún aceite o lubricante, se contara con 5 días para realizar los pagos de los mismos.</p>',
icon: 'info',
showCancelButton: false,
confirmButtonText: 'Aceptar y continuar',
confirmButtonColor: '#28a745',
});
if (!warning.isConfirmed) return;

this.loading = true;
this.finalizandoInventario = true;
try {
await this.esperarGuardadosPendientes();
const resp = await axios.post('/departamento-operativo/aceites-mes/finalizar', { id_mes: this.idMesDb });
if (resp.data.success) {
const traspaso = resp.data.traspaso;
let detalleFinalizacion = { text: resp.data.message };
if (traspaso) {
const nombresMeses = ['Enero','Febrero','Marzo','Abril','Mayo','Junio','Julio','Agosto','Septiembre','Octubre','Noviembre','Diciembre'];
const resumen = document.createElement('div');
resumen.className = 'text-start';
const introduccion = document.createElement('p');
introduccion.className = 'mb-3';
introduccion.textContent = 'El inventario quedó finalizado. El mes siguiente recibirá:';
resumen.appendChild(introduccion);

const lista = document.createElement('ul');
lista.className = 'list-unstyled mb-0';
const elementos = [
['Mes siguiente', `${nombresMeses[Number(traspaso.mes) - 1] || traspaso.mes} ${traspaso.year}`],
['Aceites transferidos', traspaso.aceites],
['Bodega', traspaso.bodega],
['Exhibidores', traspaso.exhibidores],
['Total de unidades', traspaso.total],
];
for (const [etiqueta, valor] of elementos) {
const item = document.createElement('li');
item.className = 'd-flex gap-2 mb-2';
const viñeta = document.createElement('span');
viñeta.setAttribute('aria-hidden', 'true');
viñeta.textContent = '•';
const texto = document.createElement('span');
const cantidad = document.createElement('strong');
cantidad.textContent = String(valor);
texto.append(`${etiqueta}: `, cantidad);
item.append(viñeta, texto);
lista.appendChild(item);
}
resumen.appendChild(lista);
detalleFinalizacion = { html: resumen };
}
await Swal.fire({
icon: 'success',
title: 'Inventario finalizado',
...detalleFinalizacion,
confirmButtonText: 'Aceptar',
confirmButtonColor: '#28a745',
});
this.finalizado = true;
await this.cargarDatos();
} else {
Notify['error'](resp.data.message);
}
} catch (err) {
console.error('Error finalizando inventario de aceites', err);
Notify['error'](this.saveFailures.size > 0
? 'Hay campos sin confirmación de guardado. Revisa los valores antes de finalizar.'
: 'No fue posible finalizar el inventario.');
} finally {
this.loading = false;
this.finalizandoInventario = false;
}
},

async descargarResumenExcel() {
if (this.descargandoExcel) return;
this.descargandoExcel = true;
if (window.loader && typeof window.loader.show === 'function') window.loader.show();

try {
const url = '/departamento-operativo/aceites-mes/' + this.year + '/' + this.mes + '/excel';
const response = await axios.get(url, { responseType: 'blob' });
const contentType = response.headers?.['content-type'] || response.data?.type || '';
if (contentType.includes('text/html') || contentType.includes('application/json')) {
throw new Error('El servidor no generó el archivo Excel.');
}

const disposition = response.headers?.['content-disposition'] || '';
const encodedName = disposition.match(/filename\*=UTF-8''([^;]+)/i);
const plainName = disposition.match(/filename="?([^";]+)"?/i);
const filename = encodedName
? decodeURIComponent(encodedName[1])
: (plainName ? plainName[1] : 'Resumen_Aceites_' + this.nombreMes + '_' + this.year + '.xlsx');
const objectUrl = URL.createObjectURL(new Blob([response.data], { type: contentType || 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' }));
const link = document.createElement('a');
link.href = objectUrl;
link.download = filename;
document.body.appendChild(link);
link.click();
link.remove();
window.setTimeout(() => URL.revokeObjectURL(objectUrl), 1000);
} catch (error) {
console.error('Error descargando el resumen de aceites', error);
Notify['error']('No fue posible descargar el archivo Excel.');
} finally {
if (window.loader && typeof window.loader.hide === 'function') window.loader.hide();
this.descargandoExcel = false;
}
},

abrirResumenImpuestos() {
    window.location.href = '/departamento-operativo/resumen-aceites-mes/' + this.year + '/' + this.mes;
},

abrirEvaluacionKpi() {
    window.location.href = '/departamento-operativo/resumen-kpi-aceites/' + this.year;
},

async abrirListaAceites() {
try {
await fetch('/departamento-operativo/corporativo/lista-aceites/guardar-contexto', {
method: 'POST',
headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
body: 'idEstacion=' + this.idEstacion + '&idYear=' + this.year + '&idMes=' + this.mes
});
} catch (e) { console.error(e); }
window.location.href = '/departamento-operativo/corporativo/lista-aceites';
},

abrirModalPuntajes() { this.cargarPuntajes(); new bootstrap.Modal(this.$refs.modalPuntajes).show(); },

async cargarPuntajes() {
this.puntajes = { promedio_ficha: 0, promedio_factura_doc: 0, promedio_factura_anexo: 0 };
try {
const resp = await axios.get('/departamento-operativo/aceites-mes/resumen-puntajes', { params: { id_mes: this.idMesDb } });
if (resp.data.success) this.puntajes = resp.data.data;
} catch (err) { console.error('Error cargando puntajes', err); }
},

abrirModalImportar() {
this.csvFile = null;
new bootstrap.Modal(this.$refs.modalImportar).show();
},

async importarFacturas() {
if (this.importando) return;
if (!this.csvFile) { this.marcarCamposObligatorios(['aceite-importar-csv']); return; }
this.importando = true;
try {
const text = await this.csvFile.text();
const data = text.split('\n').filter(l => l.trim()).map(l => { const p = l.split(','); return p.length >= 3 ? { fecha: p[0].trim(), concepto: p[1].trim(), archivo: p[2].trim() } : null; }).filter(Boolean);
if (data.length === 0) { Notify['error']('No se encontraron datos válidos en el CSV'); this.importando = false; return; }
const resp = await axios.post('/departamento-operativo/aceites-mes/importar-facturas', { id_mes: this.idMesDb, data });
if (resp.data.success) {
Notify['success'](resp.data.message);
bootstrap.Modal.getInstance(this.$refs.modalImportar).hide();
this.csvFile = null;
await this.cargarFacturas();
} else {
Notify['error'](resp.data.message);
}
} catch (err) {
Notify['error']('Error al importar');
} finally {
this.importando = false;
}
},

}));
});
