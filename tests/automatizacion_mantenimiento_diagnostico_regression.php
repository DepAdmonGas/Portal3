<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Services\AutomatizacionMantenimientoDiagnosticoService;
use Illuminate\Database\Capsule\Manager as DB;

$capsule = new DB();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$capsule->setAsGlobal();
$capsule->bootEloquent();
$db = DB::connection();
$db->statement('CREATE TABLE tb_estaciones (id INTEGER, nombre TEXT, numlista INTEGER)');
$db->statement('CREATE TABLE po_programa_anual_mantenimiento (id INTEGER, id_estacion INTEGER, year TEXT)');
$db->statement('CREATE TABLE po_programa_anual_mantenimiento_detalle (id INTEGER, id_programa_fecha INTEGER, id_mantenimiento INTEGER)');
$db->statement('CREATE TABLE po_mantenimiento_lista (id INTEGER, periodicidad TEXT)');
$db->table('tb_estaciones')->insert([
    ['id' => 14, 'nombre' => 'Bosque ficticio', 'numlista' => 8],
    ['id' => 2, 'nombre' => 'Fuera de alcance', 'numlista' => 9],
]);
$db->table('po_programa_anual_mantenimiento')->insert([
    ['id' => 1, 'id_estacion' => 14, 'year' => '2026'],
    ['id' => 2, 'id_estacion' => 14, 'year' => '2027'],
]);
$db->table('po_mantenimiento_lista')->insert(['id' => 1, 'periodicidad' => ' Semanal ']);
$db->table('po_programa_anual_mantenimiento_detalle')->insert([
    ['id' => 1, 'id_programa_fecha' => 1, 'id_mantenimiento' => 1],
    ['id' => 2, 'id_programa_fecha' => 1, 'id_mantenimiento' => 99],
]);
$db->enableQueryLog();
$resultado = (new AutomatizacionMantenimientoDiagnosticoService())->analizar(2027);
$fila = $resultado['estaciones'][0] ?? [];
if (count($resultado['estaciones']) !== 1 || ($fila['programas_ano_anterior'] ?? null) !== 1
    || ($fila['programas_ano_destino'] ?? null) !== 1 || ($fila['detalles_ano_anterior'] ?? null) !== 2
    || ($fila['detalles_sin_catalogo'] ?? null) !== 1 || ($fila['detalles_semanales'] ?? null) !== 1) {
    throw new RuntimeException('El diagnóstico no coincide con los datos ficticios.');
}
foreach ($db->getQueryLog() as $query) {
    if (!preg_match('/^\s*select\b/i', $query['query'])) {
        throw new RuntimeException('El diagnóstico ejecutó una operación distinta de SELECT.');
    }
}
echo "Mantenimiento: alcance, programas, detalles y lectura verificados con SQLite en memoria.\n";
