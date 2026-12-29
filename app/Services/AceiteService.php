<?php

namespace App\Services;

use App\Models\Operativo\Aceite;
use App\Models\Operativo\AceiteLubricante;
use App\Models\Operativo\AceiteLubricanteReporte;
use App\Models\Operativo\AceiteLubricanteReporteFinalizar;
use App\Models\Operativo\AceiteLubricanteReportePagoDiferencia;
use App\Models\Operativo\AceiteDocumento;
use App\Models\Operativo\AceiteFactura;
use App\Models\Operativo\CorteYear;
use App\Models\Operativo\CorteMes;
use App\Models\Operativo\CorteDia;
use App\Models\Operativo\InventarioAceite;
use App\Models\EventoPortal2025;
use App\Models\Estacion;
use App\Core\Auth;
use App\Core\Session;
use Illuminate\Database\Capsule\Manager as Capsule;

class AceiteService
{
public static function getNombreEstacion(int $idEstacion): string
{

$estacion = Estacion::find($idEstacion);
return $estacion ? $estacion->nombre : '';
}
public static function getPermisos(): array
{
$sessionUsuario = Session::get('usuario');
$multiEstacion = $sessionUsuario['multiestacion'] ?? false;

$usuario = Auth::user();
$esDireccionOperaciones = false;
if ($usuario && $usuario->puesto) {
$esDireccionOperaciones = ($usuario->puesto->tipo_puesto ?? '') === 'Dirección de operaciones';
}

$permisos = ModuloDptoOperativoService::permisosSesion('corporativo');

return [
'multiestacion' => $multiEstacion,
'es_direccion_operaciones' => $esDireccionOperaciones,
'id_usuario' => $sessionUsuario['id'] ?? 0,
'puedeLeer' => !empty($permisos['leer']),
'puedeCrear' => !empty($permisos['crear']),
'puedeEditar' => !empty($permisos['editar']),
'puedeEliminar' => !empty($permisos['eliminar']),
];
}

public static function getMesId(int $idEstacion, int $idYear, int $idMes): ?int
{
$corteYear = CorteYear::where('id_estacion', $idEstacion)
->where('year', $idYear)
->first();
if (!$corteYear) return null;

$corteMes = CorteMes::where('id_year', $corteYear->id)
->where('mes', $idMes)
->first();
return $corteMes ? $corteMes->id : null;
}

public static function mesDeEstacion(int $idMes, int $idEstacion): bool
{
    return CorteMes::whereKey($idMes)
        ->whereHas('year', fn ($query) => $query->where('id_estacion', $idEstacion))->exists();
}

private static function asegurarRegistros(int $idMes, int $idEstacion): void
{
$aceites = InventarioAceite::where('id_estacion', $idEstacion)
->where('id_mes', $idMes)
->join('op_aceites', 'op_inventario_aceites.id_aceite', '=', 'op_aceites.id')
->select('op_aceites.id', 'op_aceites.id_aceite', 'op_aceites.concepto', 'op_aceites.precio',
'op_inventario_aceites.exhibidores', 'op_inventario_aceites.bodega')
->get();

foreach ($aceites as $a) {
$existe = AceiteLubricanteReporte::where('id_mes', $idMes)
->where('id_aceite', $a->id_aceite)
->exists();

if (!$existe) {
AceiteLubricanteReporte::create([
'id_mes' => $idMes,
'id_aceite' => $a->id_aceite,
'concepto' => $a->concepto,
'precio' => $a->precio,
'bodega' => $a->bodega,
'exibidores' => $a->exhibidores,
'pedido' => 0,
'inventario_bodega' => 0,
'inventario_exibidores' => 0,
'producto_facturado' => 0,
'factura_venta_mostrador' => 0,
]);
}
}
}

public static function mesAnteriorFinalizado(int $idEstacion, int $year, int $mes): ?int
{
    $id = self::getMesId($idEstacion, $mes === 1 ? $year - 1 : $year, $mes === 1 ? 12 : $mes - 1);
    return $id && self::estaFinalizado($id) ? $id : null;
}

public static function prepararReporteMensual(int $idEstacion, int $year, int $mes): ?int
{
    $idAnterior = self::getMesId($idEstacion, $mes === 1 ? $year - 1 : $year, $mes === 1 ? 12 : $mes - 1);

    return Capsule::transaction(function () use ($idEstacion, $year, $mes, $idAnterior): ?int {
        if ($idAnterior) {
            CorteMes::lockForUpdate()->findOrFail($idAnterior);
        }
        $anteriorCerrado = $idAnterior && self::estaFinalizado($idAnterior, true);
        $idMes = $anteriorCerrado
            ? self::obtenerOCrearMes($idEstacion, $year, $mes)
            : self::getMesId($idEstacion, $year, $mes);
        if (!$idMes) return null;

        CorteMes::lockForUpdate()->findOrFail($idMes);
        if (self::estaFinalizado($idMes, true)) return $idMes;

        if ($anteriorCerrado) {
            self::traspasarApertura($idAnterior, $idMes, $idEstacion, true);
        }
        self::asegurarRegistros($idMes, $idEstacion);
        return $idMes;
    });
}

private static function obtenerOCrearMes(int $idEstacion, int $year, int $mes): int
{
    $corteYear = CorteYear::firstOrCreate(['id_estacion' => $idEstacion, 'year' => $year]);
    return CorteMes::firstOrCreate(['id_year' => $corteYear->id, 'mes' => $mes])->id;
}

private static function traspasarApertura(int $idOrigen, int $idDestino, int $idEstacion, bool $soloReparar = false): array
{
    $cierres = AceiteLubricanteReporte::where('id_mes', $idOrigen)
        ->where('id_aceite', '>', 0)->orderBy('id')->get()->unique('id_aceite');
    $catalogo = Aceite::whereIn('id_aceite', $cierres->pluck('id_aceite'))
        ->orderBy('id')->get()->unique('id_aceite')->keyBy('id_aceite');
    $inventarios = InventarioAceite::where('id_mes', $idDestino)
        ->where('id_estacion', $idEstacion)->get()->keyBy('id_aceite');
    $aperturas = AceiteLubricanteReporte::where('id_mes', $idDestino)->get()->keyBy('id_aceite');
    $totales = ['aceites' => 0, 'bodega' => 0, 'exhibidores' => 0];

    foreach ($cierres as $cierre) {
        $aceite = $catalogo->get($cierre->id_aceite);
        if (!$aceite) continue;

        $inventario = $inventarios->get($aceite->id);
        $apertura = $aperturas->get($cierre->id_aceite);
        $bodega = (int) $cierre->inventario_bodega;
        $exhibidores = (int) $cierre->inventario_exibidores;

        // En meses ya abiertos, conservar las aperturas que ya tienen cantidades.
        if ($soloReparar) {
            if ($inventario && ($inventario->bodega || $inventario->exhibidores)) {
                $bodega = $inventario->bodega;
                $exhibidores = $inventario->exhibidores;
            } elseif ($apertura && ($apertura->bodega || $apertura->exibidores)) {
                $bodega = $apertura->bodega;
                $exhibidores = $apertura->exibidores;
            }
        }

        $inventario ??= new InventarioAceite([
            'id_mes' => $idDestino, 'id_estacion' => $idEstacion, 'id_aceite' => $aceite->id,
        ]);
        $inventario->fill(['bodega' => $bodega, 'exhibidores' => $exhibidores]);
        if ($inventario->isDirty()) $inventario->save();

        if ($apertura && (!$soloReparar || (!$apertura->bodega && !$apertura->exibidores))) {
            $apertura->fill(['bodega' => $bodega, 'exibidores' => $exhibidores]);
            if ($apertura->isDirty()) $apertura->save();
        }

        $totales['aceites']++;
        $totales['bodega'] += $bodega;
        $totales['exhibidores'] += $exhibidores;
    }

    return $totales;
}

public static function getReporte(int $idMes): array
{
$rows = AceiteLubricanteReporte::where('id_mes', $idMes)
->where('id_aceite', '!=', 0)
->orderBy('id_aceite', 'ASC')
->get()
->toArray();

// Pre-cargar todas las ventas diarias para todos los aceites usando SUM(cantidad) por día/aceite
$dias = CorteDia::where('id_mes', $idMes)->orderBy('fecha', 'ASC')->get();
$idAceites = array_column($rows, 'id_aceite');
$ventasPorDia = [];

if (!empty($idAceites) && $dias->isNotEmpty()) {
$diaIds = $dias->pluck('id')->toArray();
$diaNumByDiaId = [];
foreach ($dias as $dia) {
$diaNumByDiaId[$dia->id] = (int) $dia->fecha->format('d');
}

// Aggregate SUM(cantidad) and SUM(cantidad*precio_unitario) per aceite per day
$agregado = AceiteLubricante::whereIn('id_aceite', $idAceites)
->whereIn('idreporte_dia', $diaIds)
->select('id_aceite', 'idreporte_dia')
->selectRaw('SUM(cantidad) as total_cantidad')
->selectRaw('SUM(cantidad * precio_unitario) as total_importe')
->groupBy('id_aceite', 'idreporte_dia')
->get();

foreach ($agregado as $row) {
$idAceite = (int) $row->id_aceite;
$diaId = (int) $row->idreporte_dia;
$diaNum = $diaNumByDiaId[$diaId] ?? 0;
$cantidad = (int) $row->total_cantidad;

if (!isset($ventasPorDia[$idAceite])) {
$ventasPorDia[$idAceite] = [];
}
$ventasPorDia[$idAceite][$diaNum] = [
'cantidad' => $cantidad,
'importe' => (float) $row->total_importe,
];
}

// Fill in zeros for days with no sales, ensuring all days are represented
foreach ($idAceites as $idAceite) {
if (!isset($ventasPorDia[$idAceite])) {
$ventasPorDia[$idAceite] = [];
}
foreach ($dias as $dia) {
$diaNum = (int) $dia->fecha->format('d');
if (!isset($ventasPorDia[$idAceite][$diaNum])) {
$ventasPorDia[$idAceite][$diaNum] = [
'cantidad' => 0,
'importe' => 0,
];
}
}
}
}

$data = [];
$totals = [
'bodega' => 0, 'exibidores' => 0, 'inventarioI' => 0,
'pedido' => 0, 'ventasM' => 0, 'inventarioF' => 0,
'inventario_bodega' => 0, 'inventario_exibidores' => 0,
'inventario_final' => 0, 'diferencia' => 0, 'difPrecio' => 0,
'factotal' => 0, 'diffactura' => 0,
];

foreach ($rows as &$r) {
$bodega = (int)$r['bodega'];
$exibidores = (int)$r['exibidores'];
$pedido = (int)$r['pedido'];
$invBodega = (int)$r['inventario_bodega'];
$invExibidores = (int)$r['inventario_exibidores'];
$prodFacturado = (float)$r['producto_facturado'];
$factVtaMostrador = (float)$r['factura_venta_mostrador'];

$ventasMes = 0;
if (isset($ventasPorDia[$r['id_aceite']])) {
foreach ($ventasPorDia[$r['id_aceite']] as $diaData) {
$ventasMes += (int)$diaData['cantidad'];
}
}

$inventarioI = $bodega + $exibidores;
$inventarioF = $inventarioI + $pedido - $ventasMes;
$inventarioFinal = $invBodega + $invExibidores;
$diferencia = $inventarioFinal - $inventarioF;
$difPrecio = (float)$r['precio'] * $diferencia;
$factotal = $factVtaMostrador + $prodFacturado;

$r['piezas'] = self::getPiezas($r['id_aceite']);
$r['ventas_mes'] = $ventasMes;
$r['inventario_inicial'] = $inventarioI;
$r['inventario_final_calc'] = $inventarioF;
$r['inventario_final_fisico'] = $inventarioFinal;
$r['diferencia'] = $diferencia;
$r['diferencia_precio'] = $difPrecio;
$r['factotal'] = $factotal;
$r['diffactura'] = $factotal;
$r['diarias'] = $ventasPorDia[$r['id_aceite']] ?? [];

$totals['bodega'] += $bodega;
$totals['exibidores'] += $exibidores;
$totals['inventarioI'] += $inventarioI;
$totals['pedido'] += $pedido;
$totals['ventasM'] += $ventasMes;
$totals['inventarioF'] += $inventarioF;
$totals['inventario_bodega'] += $invBodega;
$totals['inventario_exibidores'] += $invExibidores;
$totals['inventario_final'] += $inventarioFinal;
$totals['diferencia'] += $diferencia;
$totals['difPrecio'] += $difPrecio;
$totals['factotal'] += $factotal;
}
unset($r);

return [
'rows' => $rows,
'totals' => $totals,
];
}

public static function getVentasDiarias(int $idMes, int $idAceite): array
{
$dias = CorteDia::where('id_mes', $idMes)
->orderBy('fecha', 'ASC')
->get();

$agregado = AceiteLubricante::whereIn('idreporte_dia', $dias->pluck('id')->toArray())
->where('id_aceite', $idAceite)
->select('idreporte_dia')
->selectRaw('SUM(cantidad) as total_cantidad')
->selectRaw('SUM(cantidad * precio_unitario) as total_importe')
->groupBy('idreporte_dia')
->get()
->keyBy('idreporte_dia');

$result = [];
foreach ($dias as $dia) {
$row = $agregado->get($dia->id);
$cantidad = $row ? (int) $row->total_cantidad : 0;

$result[] = [
'fecha' => $dia->fecha->format('Y-m-d'),
'cantidad' => $cantidad,
'importe' => $row ? (float) $row->total_importe : 0,
];
}

return $result;
}

private static function getPiezas(int $idAceite): int
{
$aceite = Aceite::where('id_aceite', $idAceite)->first();
return $aceite ? (int)$aceite->piezas : 0;
}

public static function guardarCampo(int $id, int $idEstacion, string $campo, $valor, bool $log = false): ?float
{
$permitidos = ['pedido', 'inventario_bodega', 'inventario_exibidores',
'producto_facturado', 'factura_venta_mostrador'];
if (!in_array($campo, $permitidos, true)) return null;

$valor = is_string($valor) ? str_replace(',', '', $valor) : $valor;
if (!is_numeric($valor) || !is_finite((float) $valor)) return null;

$reporte = AceiteLubricanteReporte::find($id);
if (!$reporte) return null;

$guardado = Capsule::transaction(function () use ($reporte, $idEstacion, $campo, $valor): ?float {
    $idMes = $reporte->id_mes;
    $mes = CorteMes::whereHas('year', fn ($query) => $query->where('id_estacion', $idEstacion))
        ->lockForUpdate()->find($idMes);
    if (!$mes || self::estaFinalizado($idMes, true)) return null;

    $actual = AceiteLubricanteReporte::where('id_mes', $idMes)->find($reporte->id);
    if (!$actual) return null;
    $actual->$campo = $valor;
    return $actual->save() ? (float) $actual->refresh()->$campo : null;
});

if ($guardado !== null && $log) {
    self::guardarLog($id, $campo, $guardado);
}

return $guardado;
}

private static function guardarLog(int $idReporte, string $campo, $valor): void
{
$usuario = Auth::user();
$nombre = $usuario ? ($usuario->nombre . ' ' . $usuario->apellidos) : 'Sistema';
$logFile = __DIR__ . '/../../storage/logs/aceites.log';
$line = date('Y-m-d H:i:s') . " | $nombre | $campo=$valor | reporte_id=$idReporte\n";
@file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
}

public static function getDocumentos(int $idMes): array
{
$documentos = AceiteDocumento::where('id_mes', $idMes)
->orderBy('fecha', 'DESC')
->get()
->toArray();

return array_map(function ($f) {
$f['fecha_formateada'] = !empty($f['fecha']) ? formatearFecha($f['fecha']) : '';
foreach (['ficha_deposito', 'imagen_bodega', 'factura_venta'] as $campo) {
$f[$campo . '_disponible'] = !empty($f[$campo]) && self::archivoAceiteDisponible('aceites-documentos', $f[$campo]);
}
return $f;
}, $documentos);

}

public static function subirDocumento(int $idMes, array $files): array
{
$uploadDir = self::directorioCargaAceite('aceites-documentos');
if (!$uploadDir) return ['success' => false, 'message' => 'No fue posible preparar el almacenamiento de documentos'];

$data = ['id_mes' => $idMes, 'fecha' => date('Y-m-d')];
$campos = ['ficha_deposito', 'imagen_bodega', 'factura_venta'];
$saved = [];

foreach ($campos as $campo) {
if (!empty($files[$campo]) && $files[$campo]['error'] === UPLOAD_ERR_OK) {
$aleatorio = uniqid();
$nombre = $aleatorio . '-' . basename($files[$campo]['name']);
if (move_uploaded_file($files[$campo]['tmp_name'], $uploadDir . $nombre)) {
$data[$campo] = $nombre;
$saved[] = $campo;
} else {
return ['success' => false, 'message' => 'No fue posible guardar uno de los archivos'];
}
}
}

if (empty($saved)) {
return ['success' => false, 'message' => 'No se subió ningún archivo'];
}

AceiteDocumento::create($data);
return ['success' => true, 'message' => 'Documento(s) guardado(s) correctamente'];
}

public static function actualizarDocumento(int $id, int $idMes, array $files): array
{
$doc = AceiteDocumento::find($id);
if (!$doc) return ['success' => false, 'message' => 'Documento no encontrado'];

$uploadDir = self::directorioCargaAceite('aceites-documentos');
if (!$uploadDir) return ['success' => false, 'message' => 'No fue posible preparar el almacenamiento de documentos'];

$campos = ['ficha_deposito', 'imagen_bodega', 'factura_venta'];
foreach ($campos as $campo) {
if (!empty($files[$campo]) && $files[$campo]['error'] === UPLOAD_ERR_OK) {
if ($doc->$campo && file_exists($uploadDir . $doc->$campo)) {
unlink($uploadDir . $doc->$campo);
}
$aleatorio = uniqid();
$nombre = $aleatorio . '-' . basename($files[$campo]['name']);
if (move_uploaded_file($files[$campo]['tmp_name'], $uploadDir . $nombre)) {
$doc->$campo = $nombre;
} else {
return ['success' => false, 'message' => 'No fue posible guardar uno de los archivos'];
}
}
}

$doc->save();
return ['success' => true, 'message' => 'Documento actualizado correctamente'];
}

public static function eliminarDocumento(int $id): array
{
$doc = AceiteDocumento::find($id);
if (!$doc) return ['success' => false, 'message' => 'Documento no encontrado'];

$uploadDir = self::directorioCargaAceite('aceites-documentos');
foreach (['ficha_deposito', 'imagen_bodega', 'factura_venta'] as $campo) {
if ($doc->$campo) {
$rutaArchivo = self::resolverArchivoAceite('aceites-documentos', $doc->$campo);
if ($rutaArchivo && $uploadDir && str_starts_with($rutaArchivo, $uploadDir) && is_file($rutaArchivo)) unlink($rutaArchivo);
}
}

$doc->delete();
return ['success' => true, 'message' => 'Documento eliminado correctamente'];
}

public static function evaluarDocumento(int $id, string $campo, string $fecha, int $puntaje): array
{
$doc = AceiteDocumento::find($id);
if (!$doc) return ['success' => false, 'message' => 'Documento no encontrado'];

$doc->$campo = $fecha;
$campoPuntaje = $campo === 'fecha_evaluacion_ficha' ? 'puntaje_ficha' : 'puntaje_factura';
$doc->$campoPuntaje = $puntaje;
$doc->save();

return ['success' => true, 'message' => 'Evaluación guardada'];
}

public static function getFacturas(int $idMes): array
{
$facturas = AceiteFactura::where('id_mes', $idMes)
->orderBy('fecha', 'DESC')
->get()
->toArray();

return array_map(function ($f) {
$f['fecha_formateada'] = !empty($f['fecha']) ? formatearFecha($f['fecha']) : '';
$f['archivo_disponible'] = !empty($f['archivo']) && self::archivoAceiteDisponible('aceites-facturas', $f['archivo']);
return $f;
}, $facturas);
}

public static function subirFactura(int $idMes, string $fecha, string $concepto, array $file): array
{
$uploadDir = self::directorioCargaAceite('aceites-facturas');
if (!$uploadDir) return ['success' => false, 'message' => 'No fue posible preparar el almacenamiento de facturas'];

if (empty($file) || $file['error'] !== UPLOAD_ERR_OK) {
return ['success' => false, 'message' => 'Archivo no válido'];
}

$aleatorio = uniqid();
$nombre = $aleatorio . '-' . basename($file['name']);

if (!move_uploaded_file($file['tmp_name'], $uploadDir . $nombre)) {
return ['success' => false, 'message' => 'Error al guardar archivo'];
}

AceiteFactura::create([
'id_mes' => $idMes,
'fecha' => $fecha,
'nombre_anexo' => $concepto,
'archivo' => $nombre,
]);

return ['success' => true, 'message' => 'Factura subida correctamente'];
}

public static function eliminarFactura(int $id): array
{
$factura = AceiteFactura::find($id);
if (!$factura) return ['success' => false, 'message' => 'Factura no encontrada'];

$uploadDir = self::directorioCargaAceite('aceites-facturas');
if ($factura->archivo) {
$rutaArchivo = self::resolverArchivoAceite('aceites-facturas', $factura->archivo);
if ($rutaArchivo && $uploadDir && str_starts_with($rutaArchivo, $uploadDir) && is_file($rutaArchivo)) unlink($rutaArchivo);
}

$factura->delete();
return ['success' => true, 'message' => 'Factura eliminada correctamente'];
}

public static function evaluarFactura(int $id, string $fecha, int $puntaje): array
{
$factura = AceiteFactura::find($id);
if (!$factura) return ['success' => false, 'message' => 'Factura no encontrada'];

$factura->fecha_evaluacion = $fecha;
$factura->puntaje = $puntaje;
$factura->save();

return ['success' => true, 'message' => 'Evaluación guardada'];
}

public static function getDiferenciasPago(int $idMes): array
{
$diferencias = AceiteLubricanteReportePagoDiferencia::where('id_reporte', $idMes)
->orderBy('fecha', 'DESC')
->get()
->toArray();

return array_map(function ($d) {
$d['fecha_formateada'] = !empty($d['fecha']) ? formatearFecha($d['fecha']) : '';
$d['documento_disponible'] = !empty($d['documento']) && self::archivoAceiteDisponible('aceites-diferencias', $d['documento']);
return $d;
}, $diferencias);
}

public static function agregarDiferenciaPago(int $idAceite, int $idMes, string $nombreAceite, int $diferencia, string $comentario, array $file): array
{
$uploadDir = self::directorioCargaAceite('aceites-diferencias');
if (!$uploadDir) return ['success' => false, 'message' => 'No fue posible preparar el almacenamiento de diferencias'];

$documento = '';
if (!empty($file) && $file['error'] === UPLOAD_ERR_OK) {
$aleatorio = uniqid();
$documento = $aleatorio . '-' . basename($file['name']);
if (!move_uploaded_file($file['tmp_name'], $uploadDir . $documento)) {
return ['success' => false, 'message' => 'No fue posible guardar el documento de pago'];
}
}

AceiteLubricanteReportePagoDiferencia::create([
'id_aceite' => $idAceite,
'id_reporte' => $idMes,
'nomaceite' => $nombreAceite,
'diferencia' => $diferencia,
'fecha' => date('Y-m-d H:i:s'),
'documento' => $documento,
'comentario' => $comentario,
'estado' => 0,
]);

return ['success' => true, 'message' => 'Diferencia de pago registrada'];
}

public static function actualizarDocumentoDiferenciaPago(int $id, array $file): array
{
$pago = AceiteLubricanteReportePagoDiferencia::find($id);
if (!$pago) {
return ['success' => false, 'message' => 'Registro no encontrado'];
}

if (empty($file) || $file['error'] !== UPLOAD_ERR_OK) {
return ['success' => false, 'message' => 'Seleccione un archivo PDF'];
}

$uploadDir = self::directorioCargaAceite('aceites-diferencias');
if (!$uploadDir) return ['success' => false, 'message' => 'No fue posible preparar el almacenamiento de diferencias'];

$aleatorio = uniqid();
$documento = $aleatorio . '-' . basename($file['name']);
if (!move_uploaded_file($file['tmp_name'], $uploadDir . $documento)) {
return ['success' => false, 'message' => 'No fue posible guardar el documento de pago'];
}

$pago->documento = $documento;
$pago->save();

return ['success' => true, 'message' => 'Documento actualizado'];
}

private static function directorioCargaAceite(string $tipo): ?string
{
$tiposPermitidos = ['aceites-documentos', 'aceites-facturas', 'aceites-diferencias'];
if (!in_array($tipo, $tiposPermitidos, true)) return null;
$directorio = dirname(__DIR__, 2) . '/public/uploads/archivos/';
if (!is_dir($directorio) && !@mkdir($directorio, 0755, true) && !is_dir($directorio)) return null;
return rtrim($directorio, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
}

public static function getDirectoriosArchivoAceite(string $tipo): array
{
$raizActual = dirname(__DIR__, 2) . '/public/uploads/archivos/';
$subdirectoriosLegado = [
'aceites-facturas' => $raizActual . 'aceites-facturas/',
];

if (!in_array($tipo, ['aceites-documentos', 'aceites-facturas', 'aceites-diferencias'], true)) {
return [];
}

// Las cargas nuevas se guardan en la raíz; las facturas importadas conservan
// la subcarpeta usada por el sistema anterior: archivos/aceites-facturas/.
return array_values(array_filter([
$subdirectoriosLegado[$tipo] ?? null,
$raizActual,
], static fn ($directorio) => $directorio !== null));
}

public static function resolverArchivoAceite(string $tipo, string $nombre): ?string
{
$nombre = basename(str_replace('\\', '/', $nombre));
foreach (self::getDirectoriosArchivoAceite($tipo) as $directorio) {
$ruta = rtrim($directorio, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $nombre;
if (is_file($ruta)) return $ruta;
}
return null;
}

private static function archivoAceiteDisponible(string $tipo, string $nombre): bool
{
return self::resolverArchivoAceite($tipo, $nombre) !== null;
}

public static function finalizarInventario(int $idMes, int $idEstacion): array
{
$contexto = null;
try {
    Capsule::transaction(function () use ($idMes, $idEstacion, &$contexto): void {
        $corteMes = CorteMes::with('year')
            ->whereHas('year', fn ($query) => $query->where('id_estacion', $idEstacion))
            ->lockForUpdate()->find($idMes);
        if (!$corteMes || !$corteMes->year) {
            throw new \DomainException('El mes no corresponde a la estación seleccionada.');
        }
        if (self::estaFinalizado($idMes, true)) {
            throw new \DomainException('El inventario ya ha sido finalizado.');
        }

        $yearNum = (int) $corteMes->year->year;
        $mesNum = (int) $corteMes->mes;
        $nextMes = $mesNum === 12 ? 1 : $mesNum + 1;
        $nextYear = $mesNum === 12 ? $yearNum + 1 : $yearNum;

        $idSiguiente = self::obtenerOCrearMes($idEstacion, $nextYear, $nextMes);
        CorteMes::lockForUpdate()->findOrFail($idSiguiente);
        if (self::estaFinalizado($idSiguiente, true)) {
            throw new \DomainException('El mes siguiente ya está cerrado. No se puede cambiar su apertura.');
        }

        $traspaso = self::traspasarApertura($idMes, $idSiguiente, $idEstacion);
        if ($traspaso['aceites'] === 0) {
            throw new \DomainException('No hay productos para traspasar al mes siguiente.');
        }
        self::asegurarRegistros($idSiguiente, $idEstacion);
        self::aplicarDiferenciasMesSiguiente($idMes, $idSiguiente);

        AceiteLubricanteReporteFinalizar::create([
            'id_mes' => $idMes,
            'fecha' => date('Y-m-d H:i:s'),
        ]);

        $contexto = [
            $idEstacion,
            $yearNum,
            $mesNum,
            $nextYear,
            $nextMes,
            $traspaso['aceites'],
            $traspaso['bodega'],
            $traspaso['exhibidores'],
        ];
    });
} catch (\Throwable $e) {
    error_log('Error al finalizar inventario de aceites #' . $idMes . ': ' . $e->getMessage());
    return [
        'success' => false,
        'message' => $e instanceof \DomainException ? $e->getMessage() : 'No fue posible finalizar el inventario.',
    ];
}

[$idEstacion, $yearNum, $mesNum, $nextYear, $nextMes, $aceitesTransferidos, $totalBodegaTransferida, $totalExhibidoresTransferidos] = $contexto;

$usuario = Auth::user();
$nombreUsuario = $usuario ? ($usuario->nombre . ' ' . $usuario->apellidos) : 'Sistema';
$sessionUsuario = Session::get('usuario');
$idUsuario = $sessionUsuario['id'] ?? 0;

register_shutdown_function(function () use ($idEstacion, $idUsuario, $nombreUsuario, $yearNum, $mesNum) {
self::notificarFinalizarAceite($idEstacion, $idUsuario, $nombreUsuario, $yearNum, $mesNum);
});

$mesSiguienteNombre = nombremes($nextMes) . ' ' . $nextYear;
$totalTransferido = $totalBodegaTransferida + $totalExhibidoresTransferidos;
$message = 'Inventario finalizado. Para ' . $mesSiguienteNombre . ' se transfirieron '
    . $aceitesTransferidos . ' aceites: Bodega ' . $totalBodegaTransferida
    . ', Exhibidores ' . $totalExhibidoresTransferidos . ' (total ' . $totalTransferido . ').';

return [
    'success' => true,
    'message' => $message,
    'traspaso' => [
        'year' => $nextYear,
        'mes' => $nextMes,
        'aceites' => $aceitesTransferidos,
        'bodega' => $totalBodegaTransferida,
        'exhibidores' => $totalExhibidoresTransferidos,
        'total' => $totalTransferido,
    ],
];
}

public static function estaFinalizado(int $idMes, bool $bloquear = false): bool
{
$consulta = AceiteLubricanteReporteFinalizar::where('id_mes', $idMes);
return $bloquear ? $consulta->lockForUpdate()->first(['id']) !== null : $consulta->exists();
}

private static function aplicarDiferenciasMesSiguiente(int $idMesActual, int $idMesSiguiente): void
{
$diferencias = AceiteLubricanteReportePagoDiferencia::where('id_reporte', $idMesActual)
->where('estado', 0)
->get();

foreach ($diferencias as $diff) {
$nextReporte = AceiteLubricanteReporte::where('id_mes', $idMesSiguiente)
->where('id_aceite', $diff->nomaceite)
->first();

if (!$nextReporte) continue;

$nextReporte->inventario_bodega = (int)$nextReporte->inventario_bodega + (int)$diff->diferencia;
$nextReporte->save();

$diff->estado = 1;
$diff->save();
}

}

public static function notificarFinalizarAceite(int $idEstacion, int $idUsuario, string $nombreUsuario, int $yearNum, int $mesNum): void
{
try {
$estacion = Estacion::find($idEstacion);
$nombreES = $estacion ? $estacion->nombre : 'Desconocida';

$mensaje = '✅ Se ha finalizado el apartado de <b>Resumen de Aceites</b>, correspondiente al periodo de <b>' . nombremes($mesNum) . ' ' . $yearNum . '</b>:' . PHP_EOL . PHP_EOL
. '👤 <b>Responsable:</b> ' . $nombreUsuario . PHP_EOL
. '⛽ <b>Estación:</b> ' . $nombreES;

self::enviarTelegramAceite($idEstacion, $idUsuario, $mensaje);
} catch (\Throwable $e) {
error_log('Error en notificarFinalizarAceite: ' . $e->getMessage());
}
}

public static function getResumenPuntajes(int $idMes): array
{
$documentos = AceiteDocumento::where('id_mes', $idMes)->get();
$totalFicha = 0;
$totalFactura = 0;
$countFicha = 0;
$countFactura = 0;

foreach ($documentos as $doc) {
if ($doc->puntaje_ficha !== null) {
$totalFicha += $doc->puntaje_ficha;
$countFicha++;
}
if ($doc->puntaje_factura !== null) {
$totalFactura += $doc->puntaje_factura;
$countFactura++;
}
}

$facturas = AceiteFactura::where('id_mes', $idMes)->get();
$totalFacturaAnexo = 0;
$countFacturaAnexo = 0;
foreach ($facturas as $f) {
if ($f->puntaje !== null) {
$totalFacturaAnexo += $f->puntaje;
$countFacturaAnexo++;
}
}

return [
'promedio_ficha' => $countFicha > 0 ? round($totalFicha / $countFicha, 2) : 0,
'promedio_factura_doc' => $countFactura > 0 ? round($totalFactura / $countFactura, 2) : 0,
'promedio_factura_anexo' => $countFacturaAnexo > 0 ? round($totalFacturaAnexo / $countFacturaAnexo, 2) : 0,
];
}

public static function procesarImportacionFacturas(int $idMes, array $data): array
{
$count = 0;
$omitidas = 0;
$uploadDir = self::directorioCargaAceite('aceites-facturas');
if (!$uploadDir) {
return ['success' => false, 'message' => 'No fue posible preparar el almacenamiento de facturas'];
}

foreach ($data as $row) {
if (!is_array($row)) {
$omitidas++;
continue;
}

$fecha = trim((string) ($row['fecha'] ?? ''));
$concepto = trim((string) ($row['concepto'] ?? ''));
$nombreOriginal = basename(trim((string) ($row['archivo'] ?? '')));
$fechaValida = \DateTime::createFromFormat('!Y-m-d', $fecha);
if (!$fechaValida || $fechaValida->format('Y-m-d') !== $fecha || $concepto === '' || $nombreOriginal === '') {
$omitidas++;
continue;
}

$rutaOrigen = self::resolverArchivoAceite('aceites-facturas', $nombreOriginal);
if (!$rutaOrigen) {
$omitidas++;
continue;
}

$nombreArchivo = uniqid() . '-' . $nombreOriginal;
$rutaDestino = $uploadDir . $nombreArchivo;
if (!@copy($rutaOrigen, $rutaDestino)) {
$omitidas++;
continue;
}

try {
AceiteFactura::create([
'id_mes' => $idMes,
'fecha' => $fecha,
'nombre_anexo' => $concepto,
'archivo' => $nombreArchivo,
]);
$count++;
} catch (\Throwable $e) {
if (is_file($rutaDestino)) @unlink($rutaDestino);
error_log('Error importando factura de aceites: ' . $e->getMessage());
$omitidas++;
}
}

$mensaje = "$count factura(s) importada(s)";
if ($omitidas > 0) $mensaje .= "; $omitidas omitida(s) por datos incompletos o archivo no encontrado";
return [
'success' => $count > 0,
'message' => $count > 0 ? $mensaje : 'No se importaron facturas: revisa que el CSV tenga datos válidos y que los archivos existan en las rutas de aceites.',
];
}

public static function getListaAceites(): array
{
return Aceite::orderBy('id_aceite', 'asc')->get()->toArray();
}

public static function actualizarAceite(int $id, string $campo, $valor): bool
{
$camposNumericos = ['piezas', 'precio'];
if (in_array($campo, $camposNumericos, true)) {
$valor = is_string($valor) ? str_replace(',', '', trim($valor)) : $valor;
if (!is_numeric($valor) || (float) $valor < 0) return false;
if ($campo === 'piezas' && (float) $valor !== (float) (int) $valor) return false;
}
$actualizado = Aceite::where('id', $id)->update([$campo => $valor]);
return $actualizado > 0;
}

public static function crearAceite(): array
{
$ultimo = Aceite::orderBy('id_aceite', 'desc')->first();
$nuevoIdAceite = $ultimo ? $ultimo->id_aceite + 1 : 1;

$aceite = Aceite::create([
'id_aceite' => $nuevoIdAceite,
'concepto' => '',
'piezas' => 0,
'precio' => 0,
]);

return $aceite->toArray();
}

public static function eliminarAceite(int $id): array
{
$aceite = Aceite::find($id);
if (!$aceite) {
return ['success' => false, 'message' => 'Aceite no encontrado'];
}
$aceite->delete();
return ['success' => true, 'message' => 'Aceite eliminado correctamente'];
}

public static function notificarSubirFacturaAceite(int $idMes, int $idUsuario, string $nombreUsuario, string $concepto = '', string $fecha = ''): void
{
try {
$corteMes = CorteMes::with('year')->find($idMes);
if (!$corteMes || !$corteMes->year) return;

$idEstacion = $corteMes->year->id_estacion;
$estacion = Estacion::find($idEstacion);
$nombreES = $estacion ? $estacion->nombre : 'Desconocida';

$mensaje = '📄 Se ha agregado una nueva factura en la sección de <b>Archivos Aceites</b>, correspondiente Resumen de Aceites del periodo de <b>' . nombremes((int) $corteMes->mes) . ' ' . $corteMes->year->year . '</b>:' . PHP_EOL . PHP_EOL
. '📄 <b>Concepto:</b> ' . ($concepto ?: 'N/A') . PHP_EOL
. '📅 <b>Fecha de factura:</b> ' . ($fecha ?: 'N/A') . PHP_EOL . PHP_EOL
. '👤 <b>Responsable:</b> ' . $nombreUsuario . PHP_EOL
. '⛽ <b>Estación:</b> ' . $nombreES;

self::enviarTelegramAceite($idEstacion, $idUsuario, $mensaje);
} catch (\Throwable $e) {
error_log('Error en notificarSubirFacturaAceite: ' . $e->getMessage());
}
}

public static function notificarEliminarFacturaAceite(int $idMes, int $idUsuario, string $nombreUsuario, string $concepto = ''): void
{
try {
$corteMes = CorteMes::with('year')->find($idMes);
if (!$corteMes || !$corteMes->year) return;

$idEstacion = $corteMes->year->id_estacion;
$estacion = Estacion::find($idEstacion);
$nombreES = $estacion ? $estacion->nombre : 'Desconocida';

$mensaje = '🗑️ Se ha eliminado un archivo del apartado de <b>Archivos Aceites</b>, correspondiente al <b>Resumen de Aceites</b> del periodo de <b>' . nombremes((int) $corteMes->mes) . ' ' . $corteMes->year->year . '</b>:' . PHP_EOL . PHP_EOL
. '📄 <b>Concepto:</b> ' . ($concepto ?: 'N/A') . PHP_EOL
. '👤 <b>Responsable:</b> ' . $nombreUsuario . PHP_EOL
. '⛽ <b>Estación:</b> ' . $nombreES;

self::enviarTelegramAceite($idEstacion, $idUsuario, $mensaje);
} catch (\Throwable $e) {
error_log('Error en notificarEliminarFacturaAceite: ' . $e->getMessage());
}
}

public static function notificarAgregarDiferenciaAceite(int $idMes, int $idUsuario, string $nombreUsuario, string $concepto = '', int $diferencia = 0, string $comentario = ''): void
{
try {
$corteMes = CorteMes::with('year')->find($idMes);
if (!$corteMes || !$corteMes->year) return;

$idEstacion = $corteMes->year->id_estacion;
$estacion = Estacion::find($idEstacion);
$nombreES = $estacion ? $estacion->nombre : 'Desconocida';
$fechaHora = date('Y-m-d H:i:s');

$mensaje = '💰 Se ha agregado una diferencia de pago en el apartado de <b>Resumen de Aceites</b>, correspondiente al periodo <b>'
. nombremes((int) $corteMes->mes) . ' ' . $corteMes->year->year . '</b>:' . PHP_EOL . PHP_EOL
. '📦 <b>Concepto:</b> ' . ($concepto ?: 'N/A') . PHP_EOL
. '📊 <b>Diferencia:</b> ' . ($diferencia ? $diferencia . ' pzs' : '0 pzs') . PHP_EOL
. '📝 <b>Comentario:</b> ' . ($comentario ?: 'S/C') . PHP_EOL . PHP_EOL
. '👤 <b>Responsable:</b> ' . $nombreUsuario . PHP_EOL
. '⛽ <b>Estación:</b> ' . $nombreES;

self::enviarTelegramAceite($idEstacion, $idUsuario, $mensaje);
} catch (\Throwable $e) {
error_log('Error en notificarAgregarDiferenciaAceite: ' . $e->getMessage());
}
}

private static function enviarTelegramAceite(int $idEstacion, int $excludeUserId, string $mensaje): void
{
$telegram = new TelegramService();
$userIds = $telegram->getUserIdsByStation($idEstacion, $excludeUserId);

if (in_array($idEstacion, [6, 7])) {
$extraIds = $telegram->getUserIdsComercializadora($excludeUserId);
$userIds = array_values(array_unique(array_merge($userIds, $extraIds)));
} elseif (in_array($idEstacion, [1, 2, 3, 4, 5, 14])) {
$extraIds = $telegram->getUserIdsContabilidad($excludeUserId);
$userIds = array_values(array_unique(array_merge($userIds, $extraIds)));
}

$telegram->sendMessageToMultiple($userIds, $mensaje);
}

public static function notificarSubirDocumentoAceite(int $idMes, int $idUsuario, string $nombreUsuario, array $extra = []): void
{
try {
$corteMes = CorteMes::with('year')->find($idMes);
if (!$corteMes || !$corteMes->year) return;

$idEstacion = $corteMes->year->id_estacion;
$estacion = Estacion::find($idEstacion);
$nombreES = $estacion ? $estacion->nombre : 'Desconocida';

$mensaje = '📎 Se ha agregado un nuevo documento en la sección de <b>Documentos de Aceites</b>, correspondiente Resumen de Aceites del periodo de <b>'
. nombremes((int) $corteMes->mes) . ' ' . $corteMes->year->year . '</b>:' . PHP_EOL . PHP_EOL

. '👤 <b>Responsable:</b> ' . $nombreUsuario . PHP_EOL
. '⛽ <b>Estación:</b> ' . $nombreES;


self::enviarTelegramAceite($idEstacion, $idUsuario, $mensaje);
} catch (\Throwable $e) {
error_log('Error en notificarSubirDocumentoAceite: ' . $e->getMessage());
}
}

public static function notificarActualizarDocumentoAceite(int $idMes, int $idUsuario, string $nombreUsuario, array $extra = []): void
{
try {
$corteMes = CorteMes::with('year')->find($idMes);
if (!$corteMes || !$corteMes->year) return;

$idEstacion = $corteMes->year->id_estacion;
$estacion = Estacion::find($idEstacion);
$nombreES = $estacion ? $estacion->nombre : 'Desconocida';
$fechaHora = date('Y-m-d H:i:s');

$detalle = '';
if (!empty($extra['archivos'])) $detalle .= PHP_EOL . '📎 Archivos: ' . $extra['archivos'];

$mensaje = '✏️ Se ha actualizado un documento en la sección de <b>Documentos de Aceites</b>, correspondiente al <b>Resumen de Aceites</b> del periodo de <b>'
. nombremes((int) $corteMes->mes) . ' ' . $corteMes->year->year . '</b>:' . PHP_EOL . PHP_EOL
. '👤 <b>Responsable:</b> ' . $nombreUsuario . PHP_EOL
. '⛽ <b>Estación:</b> ' . $nombreES;

self::enviarTelegramAceite($idEstacion, $idUsuario, $mensaje);
} catch (\Throwable $e) {
error_log('Error en notificarActualizarDocumentoAceite: ' . $e->getMessage());
}
}

public static function notificarEliminarDocumentoAceite(int $idMes, int $idUsuario, string $nombreUsuario, array $extra = []): void
{
try {
$corteMes = CorteMes::with('year')->find($idMes);
if (!$corteMes || !$corteMes->year) return;

$idEstacion = $corteMes->year->id_estacion;
$estacion = Estacion::find($idEstacion);
$nombreES = $estacion ? $estacion->nombre : 'Desconocida';

$detalle = '';
if (!empty($extra['fecha'])) $detalle .=  '📅 Fecha: ' . $extra['fecha'] . PHP_EOL;

$mensaje = '🗑️ Se ha registrado la eliminación de un documento en la sección de <b>Documentos de Aceites</b>, correspondiente al <b>Resumen de Aceites</b> del periodo <b>'
. nombremes((int) $corteMes->mes) . ' ' . $corteMes->year->year . '</b>:' . PHP_EOL . PHP_EOL
. $detalle
. '👤 <b>Responsable:</b> ' . $nombreUsuario . PHP_EOL
. '⛽ <b>Estación:</b> ' . $nombreES;

self::enviarTelegramAceite($idEstacion, $idUsuario, $mensaje);
} catch (\Throwable $e) {
error_log('Error en notificarEliminarDocumentoAceite: ' . $e->getMessage());
}
}
}
