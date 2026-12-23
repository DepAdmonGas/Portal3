<?php

declare(strict_types=1);
require dirname(__DIR__) . '/vendor/autoload.php';

use App\Services\BitacoraProgramacionPlanService;
use Illuminate\Database\Capsule\Manager as DB;

$capsule = new DB();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$capsule->setAsGlobal();
$capsule->bootEloquent();
$db = DB::connection();
$db->statement('CREATE TABLE tb_estaciones (id INTEGER, nombre TEXT, ubicacion INTEGER)');
$db->statement('CREATE TABLE po_mantenimiento_lista (id INTEGER, detalle TEXT)');
$db->statement('CREATE TABLE po_programa_anual_mantenimiento (id INTEGER, id_estacion INTEGER, year TEXT)');
$db->statement('CREATE TABLE po_programa_anual_mantenimiento_detalle (id_programa_fecha INTEGER, id_mantenimiento INTEGER, diciembre TEXT)');
$db->statement('CREATE TABLE po_programa_anual_mantenimiento_calendario (id_estacion INTEGER, id_mantenimiento INTEGER, fecha TEXT)');
$db->statement('CREATE TABLE po_mantenimiento_verificar (id INTEGER, id_estacion INTEGER, id_equipo INTEGER, fechacreacion TEXT)');
$db->table('tb_estaciones')->insert([
    ['id' => 1, 'nombre' => 'Estación ficticia', 'ubicacion' => 1],
    ['id' => 2, 'nombre' => 'Fuera de alcance', 'ubicacion' => 0],
]);
$db->table('po_mantenimiento_lista')->insert([
    ['id' => 1, 'detalle' => 'Limpieza'], ['id' => 20, 'detalle' => 'Extintores ficticios'],
    ['id' => 48, 'detalle' => 'Detector ficticio'],
]);
$db->table('po_programa_anual_mantenimiento')->insert(['id' => 10, 'id_estacion' => 1, 'year' => '2026']);
$db->table('po_programa_anual_mantenimiento_detalle')->insert(['id_programa_fecha' => 10, 'id_mantenimiento' => 20, 'diciembre' => '2026-12-22']);
$db->table('po_programa_anual_mantenimiento_calendario')->insert([
    ['id_estacion' => 1, 'id_mantenimiento' => 48, 'fecha' => '2026-12-22'],
    ['id_estacion' => 1, 'id_mantenimiento' => 48, 'fecha' => '2026-12-22'],
]);
$db->table('po_mantenimiento_verificar')->insert(['id' => 1, 'id_estacion' => 1, 'id_equipo' => 1, 'fechacreacion' => '2026-12-22']);
$db->enableQueryLog();
$service = new BitacoraProgramacionPlanService();
$fecha = new DateTimeImmutable('2026-12-22');
$limpieza = $service->planificar('limpieza', $fecha);
$mantenimiento = $service->planificar('mantenimiento', $fecha);
$semanal = $service->planificar('semanal', $fecha);
if ($limpieza['estaciones'] !== 1 || count($limpieza['candidatos']) !== 1 || $limpieza['candidatos'][0]['existentes'] !== 1
    || count($mantenimiento['candidatos']) !== 1 || $mantenimiento['candidatos'][0]['id_equipo'] !== 20
    || count($semanal['candidatos']) !== 1 || $semanal['candidatos'][0]['id_equipo'] !== 48) {
    throw new RuntimeException('El plan no respeta estaciones, fechas o deduplicación.');
}
foreach ($db->getQueryLog() as $query) {
    if (!preg_match('/^\s*select\b/i', $query['query'])) throw new RuntimeException('El plan no es de solo lectura.');
}
echo "Bitácora: planes de limpieza, mantenimiento y semanal verificados con SQLite sin escrituras.\n";
