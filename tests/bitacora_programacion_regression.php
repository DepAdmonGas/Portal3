<?php

declare(strict_types=1);
require dirname(__DIR__) . '/vendor/autoload.php';

use App\Services\BitacoraProgramacionService;
use Illuminate\Database\Capsule\Manager as DB;

$capsule = new DB();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$capsule->setAsGlobal();
$capsule->bootEloquent();
$db = DB::connection();
$db->statement('CREATE TABLE tb_estaciones (id INTEGER PRIMARY KEY, nombre TEXT, ubicacion INTEGER)');
$db->statement('CREATE TABLE po_mantenimiento_lista (id INTEGER PRIMARY KEY, detalle TEXT)');
$db->statement('CREATE TABLE po_mantenimiento_detalle (id INTEGER PRIMARY KEY, id_lista INTEGER)');
$db->statement('CREATE TABLE po_programa_anual_mantenimiento (id INTEGER PRIMARY KEY, id_estacion INTEGER, year TEXT)');
$db->statement('CREATE TABLE po_programa_anual_mantenimiento_detalle (id_programa_fecha INTEGER, id_mantenimiento INTEGER, diciembre TEXT)');
$db->statement('CREATE TABLE po_programa_anual_mantenimiento_calendario (id_estacion INTEGER, id_mantenimiento INTEGER, fecha TEXT)');
$db->statement('CREATE TABLE po_mantenimiento_verificar (id INTEGER PRIMARY KEY AUTOINCREMENT, folio INTEGER, id_estacion INTEGER, id_equipo INTEGER, fechacreacion TEXT, horacreacion TEXT, estado INTEGER)');
$db->statement('CREATE TABLE po_mantenimiento_verificar_detalle (id INTEGER PRIMARY KEY AUTOINCREMENT, id_verificar INTEGER, id_detalle INTEGER, resultado TEXT)');
$db->statement('CREATE TABLE tb_detector_humo (id INTEGER, id_estacion INTEGER, estado INTEGER)');
$db->statement('CREATE TABLE po_mantenimiento_detector_humo (id_verificar INTEGER, id_detector INTEGER, revision TEXT, resultado TEXT)');
$db->statement('CREATE TABLE po_extintores_estacion (id INTEGER, id_estacion INTEGER, estado INTEGER)');
$db->statement('CREATE TABLE po_extintores_estacion_detalle (id_verificar INTEGER, id_extintor INTEGER, ultima_recarga TEXT, manometro TEXT, boquilla_descarga TEXT, manguera TEXT, funcionalidad TEXT, observaciones TEXT)');
$db->statement('CREATE TABLE tb_tanque_almacenamiento (id INTEGER, id_estacion INTEGER)');
$db->statement('CREATE TABLE po_mantenimiento_prueba_hermeticidad (id_verificar INTEGER, id_tanque INTEGER, fecha TEXT, hora_inicio TEXT, hora_termino TEXT, resultado TEXT)');
$db->statement('CREATE TABLE po_mantenimiento_prueba_hermeticidad_sf (id_verificar INTEGER, id_tanque INTEGER, hora_inicio TEXT, hora_termino TEXT, tirilla_resultado TEXT)');
$db->table('tb_estaciones')->insert([['id'=>1, 'nombre'=>'Ficticia', 'ubicacion'=>1], ['id'=>2, 'nombre'=>'Fuera', 'ubicacion'=>0]]);
$db->table('po_mantenimiento_lista')->insert([
    ['id'=>44,'detalle'=>'Limpieza'], ['id'=>20,'detalle'=>'Extintores'], ['id'=>45,'detalle'=>'Otro'],
    ['id'=>46,'detalle'=>'Hermeticidad'], ['id'=>49,'detalle'=>'Hermeticidad SF'], ['id'=>48,'detalle'=>'Detector'],
]);
$db->table('po_mantenimiento_detalle')->insert([
    ['id'=>4401,'id_lista'=>44], ['id'=>4402,'id_lista'=>44], ['id'=>4501,'id_lista'=>45], ['id'=>4601,'id_lista'=>46],
]);
$db->table('po_programa_anual_mantenimiento')->insert(['id'=>1,'id_estacion'=>1,'year'=>'2026']);
foreach ([20,45,46,49] as $id) {
    $db->table('po_programa_anual_mantenimiento_detalle')->insert(['id_programa_fecha'=>1,'id_mantenimiento'=>$id,'diciembre'=>'2026-12-23']);
}
$db->table('po_programa_anual_mantenimiento_calendario')->insert(['id_estacion'=>1,'id_mantenimiento'=>48,'fecha'=>'2026-12-23']);
$db->table('po_mantenimiento_verificar')->insert(['id'=>10,'folio'=>2,'id_estacion'=>1,'id_equipo'=>45,'fechacreacion'=>'2026-12-01','horacreacion'=>'08:00:00','estado'=>1]);
$db->table('po_mantenimiento_verificar_detalle')->insert(['id_verificar'=>10,'id_detalle'=>4501,'resultado'=>'previo']);
$db->table('tb_detector_humo')->insert(['id'=>1,'id_estacion'=>1,'estado'=>1]);
$db->table('po_extintores_estacion')->insert(['id'=>1,'id_estacion'=>1,'estado'=>1]);
$db->table('tb_tanque_almacenamiento')->insert(['id'=>1,'id_estacion'=>1]);
$service = new BitacoraProgramacionService();
$fecha = new DateTimeImmutable('2026-12-23');
$lock = static function (): void {};
foreach (['semanal'=>1, 'limpieza'=>1, 'mantenimiento'=>4] as $tipo => $cantidad) {
    $resultado = $service->ejecutar($tipo, $fecha, false, $lock);
    if ($resultado['nuevos'] !== $cantidad) throw new RuntimeException('Cantidad incorrecta para ' . $tipo);
}
$nueva45 = $db->table('po_mantenimiento_verificar')->where('id_equipo',45)->where('fechacreacion','2026-12-23')->first();
if (!$nueva45 || (int) $nueva45->folio !== 3
    || $db->table('po_mantenimiento_verificar_detalle')->where('id_verificar',$nueva45->id)->value('resultado') !== 'previo'
    || $db->table('po_mantenimiento_detector_humo')->count() !== 6
    || $db->table('po_extintores_estacion_detalle')->count() !== 1
    || $db->table('po_mantenimiento_prueba_hermeticidad')->count() !== 1
    || $db->table('po_mantenimiento_prueba_hermeticidad_sf')->count() !== 1) {
    throw new RuntimeException('No se reprodujeron los detalles especiales o el folio.');
}
foreach (['semanal', 'limpieza', 'mantenimiento'] as $tipo) {
    if ($service->ejecutar($tipo, $fecha, false, $lock)['nuevos'] !== 0) throw new RuntimeException('El reintento creó una verificación duplicada.');
}
$cantidad = $db->table('po_mantenimiento_verificar')->count();
$db->statement("CREATE TRIGGER rechazar_detalle BEFORE INSERT ON po_mantenimiento_verificar_detalle WHEN NEW.id_detalle = 4402 BEGIN SELECT RAISE(ABORT, 'fallo de prueba'); END");
try {
    $service->ejecutar('limpieza', new DateTimeImmutable('2026-12-24'), false, $lock);
    throw new RuntimeException('No se detectó el fallo esperado.');
} catch (Throwable $error) {
    if (!str_contains($error->getMessage(), 'fallo de prueba')) throw $error;
}
if ($db->table('po_mantenimiento_verificar')->count() !== $cantidad
    || $db->table('po_mantenimiento_verificar')->where('fechacreacion','2026-12-24')->exists()) {
    throw new RuntimeException('Quedó una verificación parcial después del error.');
}
echo "Bitácora: creación, detalles especiales, folios, reintentos y reversión verificados con SQLite en memoria.\n";
