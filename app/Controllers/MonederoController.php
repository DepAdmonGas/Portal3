<?php
namespace App\Controllers;

use App\Core\View;
use App\Core\Breadcrumb;
use App\Models\Operativo\CorteDia;
use App\Services\MonederoService;
use App\Services\DropdownYearMesService;
use App\Services\ModuloDptoOperativoService;
use App\Services\ModuleStationService;
use App\Services\ResumenMonederoService;

class MonederoController extends BaseController
{
protected string $modulo = 'corporativo';

public function index($idYear, $idMes, $idDia)
{
$validados = DropdownYearMesService::validarYearMes($idYear, $idMes);
$idYear = $validados['idYear'];
$idMes = $validados['idMes'];

$permisos = MonederoService::getPermisos();
$estado = MonederoService::getEstado((int) $idDia);
$fecha = MonederoService::getFecha((int) $idDia);
$moduleCtx = ModuleStationService::getContext('corte-diario');
$idEstacion = $moduleCtx['id_estacion'] ?? $this->estacionId();

$title = 'Monedero (' . formatearFecha($fecha) . ')';

Breadcrumb::add('Home', '/home');
Breadcrumb::add('Dirección de Operaciones', '/departamento-operativo');
Breadcrumb::add('Corporativo', '/departamento-operativo/corporativo');
Breadcrumb::add('Corte Diario ' . nombremes($idMes) . ' ' . $idYear . '', '/departamento-operativo/corporativo/corte-diario/' . $idYear . '/' . $idMes . '');
Breadcrumb::add('<span class="breadcrumb-item active">Monedero (' . formatearFecha($fecha) . ')</span>', '');

if (!$this->guardModuleAccess('corte-diario', $title, 'departamento-operativo')) {
return;
}

$data = [
'title' => $title,
'idYear' => $idYear,
'idMes' => $idMes,
'idDia' => (int) $idDia,
'estado' => $estado,
'fecha' => formatearFecha($fecha),
'multiestacion' => $permisos['multiestacion'],
'esDireccionOperaciones' => $permisos['es_direccion_operaciones'],
'idEstacion' => $idEstacion,
'ocultarSelectorEstacion' => true,
'moduleStationKey' => 'corte-diario',
'scripts' => [
'/assets/js/vendor.min.js?v=' . time(),
'/assets/js/core/module-station-selector.js?v=' . time(),
'/assets/js/departamento-operativo/1-corporativo/actions.monedero.init.js?v=' . time(),
],
'help' => false
];

View::render('departamento-operativo/1-corporativo/monedero/index', $data, 'departamento-operativo');
}

public function getData($idDia)
{
header('Content-Type: application/json; charset=utf-8');
$idReporte = (int) $idDia;

$puedeLeer = ModuloDptoOperativoService::validaPermiso('corporativo', 'leer')
    || ModuloDptoOperativoService::validaPermiso('personal-general', 'leer');
$corte = $puedeLeer ? CorteDia::find($idReporte) : null;
$idEstacion = $corte ? ResumenMonederoService::getEstacionIdFromMes((int) $corte->id_mes) : 0;
$estaciones = array_map('intval', array_column(ModuleStationService::getAvailableStations('corte-diario'), 'id'));
if (!$corte || !in_array($idEstacion, $estaciones, true)) {
http_response_code(403);
echo json_encode(['success' => false, 'message' => 'No tienes acceso a este corte de Monedero.']);
exit;
}

$data = MonederoService::getData($idReporte);

echo json_encode([
'success' => true,
'estado' => (int) $corte->monedero,
'data' => $data,
]);
exit;
}
}
