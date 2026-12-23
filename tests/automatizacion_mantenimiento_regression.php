<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Services\AutomatizacionMantenimientoService;
use Illuminate\Database\Capsule\Manager as DB;

$capsule = new DB();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$capsule->setAsGlobal();
$capsule->bootEloquent();
$db = DB::connection();
$db->statement('CREATE TABLE tb_estaciones (id INTEGER PRIMARY KEY, nombre TEXT, numlista INTEGER)');
$db->statement('CREATE TABLE po_programa_anual_mantenimiento (id INTEGER PRIMARY KEY AUTOINCREMENT, id_estacion INTEGER, year TEXT, estado INTEGER)');
$db->statement('CREATE TABLE po_mantenimiento_lista (id INTEGER PRIMARY KEY, periodicidad TEXT)');
$meses = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
$columnas = implode(', ', array_map(static fn ($mes) => $mes . ' TEXT', $meses));
$db->statement('CREATE TABLE po_programa_anual_mantenimiento_detalle (id INTEGER PRIMARY KEY AUTOINCREMENT, id_programa_fecha INTEGER, id_mantenimiento INTEGER, ultimafecha TEXT, ' . $columnas . ', estado INTEGER)');
$db->statement('CREATE TABLE po_programa_anual_mantenimiento_calendario (id INTEGER PRIMARY KEY AUTOINCREMENT, id_estacion INTEGER, id_mantenimiento INTEGER, fecha TEXT)');
$db->table('tb_estaciones')->insert([
    ['id' => 1, 'nombre' => 'Estación ficticia', 'numlista' => 1],
    ['id' => 14, 'nombre' => 'Bosque ficticio', 'numlista' => 8],
    ['id' => 99, 'nombre' => 'Fuera de alcance', 'numlista' => 9],
]);
$db->table('po_programa_anual_mantenimiento')->insert([
    ['id' => 1, 'id_estacion' => 1, 'year' => '2026', 'estado' => 0],
    ['id' => 2, 'id_estacion' => 14, 'year' => '2026', 'estado' => 0],
    ['id' => 3, 'id_estacion' => 14, 'year' => '2027', 'estado' => 1],
]);
$db->table('po_mantenimiento_lista')->insert([
    ['id' => 1, 'periodicidad' => 'mensual'], ['id' => 2, 'periodicidad' => 'bianual'],
    ['id' => 3, 'periodicidad' => 'semanal'],
]);
$base = array_fill_keys($meses, '0000-00-00');
$db->table('po_programa_anual_mantenimiento_detalle')->insert([
    array_merge($base, ['id_programa_fecha' => 1, 'id_mantenimiento' => 1, 'ultimafecha' => '2026-01-01', 'enero' => '2026-01-15', 'estado' => 1]),
    array_merge($base, ['id_programa_fecha' => 1, 'id_mantenimiento' => 2, 'ultimafecha' => '2026-02-01', 'febrero' => '2026-02-20', 'estado' => 1]),
    array_merge($base, ['id_programa_fecha' => 1, 'id_mantenimiento' => 3, 'ultimafecha' => '2026-01-01', 'estado' => 1]),
]);
$db->table('po_programa_anual_mantenimiento_calendario')->insert(['id_estacion' => 1, 'id_mantenimiento' => 3, 'fecha' => '2026-12-27']);
$service = new AutomatizacionMantenimientoService();
$db->enableQueryLog();
$simulacion = $service->ejecutar(2027, true);
foreach ($db->getQueryLog() as $query) {
    if (!preg_match('/^\s*select\b/i', $query['query'])) throw new RuntimeException('La simulación no es de solo lectura.');
}
if (count($simulacion['estaciones']) !== 2 || $db->table('po_programa_anual_mantenimiento')->count() !== 3) {
    throw new RuntimeException('La simulación alteró datos o incluyó una estación ajena.');
}
$lock = static function (): void {};
$resultado = $service->ejecutar(2027, false, $lock);
$nuevo = $db->table('po_programa_anual_mantenimiento')->where('id_estacion', 1)->where('year', '2027')->first();
$mensual = $db->table('po_programa_anual_mantenimiento_detalle')->where('id_programa_fecha', $nuevo->id)->where('id_mantenimiento', 1)->first();
$bianual = $db->table('po_programa_anual_mantenimiento_detalle')->where('id_programa_fecha', $nuevo->id)->where('id_mantenimiento', 2)->first();
if ($resultado['nuevos'] !== 1 || $resultado['existentes'] !== 1 || $mensual->enero !== '2027-01-15'
    || $bianual->febrero !== '2028-02-20'
    || $db->table('po_programa_anual_mantenimiento_calendario')->count() !== 54
    || (int) $db->table('po_programa_anual_mantenimiento')->where('id', 3)->value('estado') !== 1) {
    throw new RuntimeException('La copia no conservó las reglas o los registros existentes.');
}
$repeticion = $service->ejecutar(2027, false, $lock);
if ($repeticion['nuevos'] !== 0 || $db->table('po_programa_anual_mantenimiento')->count() !== 4
    || $db->table('po_programa_anual_mantenimiento_detalle')->where('id_programa_fecha', $nuevo->id)->count() !== 3) {
    throw new RuntimeException('La repetición creó registros adicionales.');
}
$db->table('po_programa_anual_mantenimiento_detalle')->insert(
    array_merge($base, ['id_programa_fecha' => 2, 'id_mantenimiento' => 1, 'ultimafecha' => '2026-01-01', 'estado' => 1])
);
try {
    $service->ejecutar(2027, false, $lock);
    throw new RuntimeException('No se detectó un programa de destino vacío.');
} catch (RuntimeException $e) {
    if (!str_contains($e->getMessage(), 'está vacío')) throw $e;
}
$db->table('po_programa_anual_mantenimiento_detalle')->insert(
    array_merge($base, ['id_programa_fecha' => 3, 'id_mantenimiento' => 1, 'ultimafecha' => '2026-01-01', 'estado' => 1])
);
$db->table('tb_estaciones')->insert(['id' => 15, 'nombre' => 'Sin programa anterior', 'numlista' => 7]);
try {
    $service->ejecutar(2028, false, $lock);
    throw new RuntimeException('No se detectó la falta de programa anterior.');
} catch (RuntimeException $e) {
    if (!str_contains($e->getMessage(), 'exactamente un programa')) throw $e;
}
if ($db->table('po_programa_anual_mantenimiento')->where('year', '2028')->count() !== 0) {
    throw new RuntimeException('Se conservaron cambios parciales ante un error.');
}
echo "Mantenimiento: copia, semanal, bianual, reintentos y reversión verificados con SQLite en memoria.\n";
