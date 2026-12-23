<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Services\AutomatizacionCursosDiagnosticoService;
use Illuminate\Database\Capsule\Manager as DB;

$db = new DB();
$db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$db->setAsGlobal();
$db->bootEloquent();
$connection = DB::connection();
$connection->statement('CREATE TABLE tb_estaciones (id INTEGER, nombre TEXT, numlista INTEGER)');
$connection->statement('CREATE TABLE tb_usuarios (id INTEGER, id_gas INTEGER, estatus INTEGER)');
$connection->statement('CREATE TABLE tb_cursos_temas (id INTEGER, categoria TEXT, id_modulo INTEGER, confi_mes INTEGER, confi_lista INTEGER)');
$connection->statement('CREATE TABLE tb_cursos_calendario (id INTEGER, id_estacion INTEGER, id_personal INTEGER, id_tema INTEGER, fecha_programada TEXT)');
$connection->table('tb_estaciones')->insert([
    ['id' => 1, 'nombre' => 'Estación de prueba', 'numlista' => 1],
    ['id' => 2, 'nombre' => 'Fuera de alcance', 'numlista' => 9],
]);
$connection->table('tb_usuarios')->insert([
    ['id' => 10, 'id_gas' => 1, 'estatus' => 0],
    ['id' => 11, 'id_gas' => 1, 'estatus' => 1],
]);
$connection->table('tb_cursos_temas')->insert([
    ['id' => 1, 'categoria' => 'SASISOPA', 'id_modulo' => 1, 'confi_mes' => 0, 'confi_lista' => 0],
    ['id' => 2, 'categoria' => 'SGM', 'id_modulo' => 6, 'confi_mes' => 1, 'confi_lista' => 1],
    ['id' => 3, 'categoria' => null, 'id_modulo' => 2, 'confi_mes' => null, 'confi_lista' => 5],
]);
$connection->table('tb_cursos_calendario')->insert([
    ['id' => 1, 'id_estacion' => 1, 'id_personal' => 10, 'id_tema' => 1, 'fecha_programada' => '2026-01-01'],
    ['id' => 2, 'id_estacion' => 1, 'id_personal' => 10, 'id_tema' => 1, 'fecha_programada' => '2026-05-01'],
    ['id' => 3, 'id_estacion' => 1, 'id_personal' => 10, 'id_tema' => 1, 'fecha_programada' => '2027-01-01'],
]);
$connection->enableQueryLog();
$resultado = (new AutomatizacionCursosDiagnosticoService())->analizar(2026);
if (count($resultado['estaciones']) !== 1 || $resultado['estaciones'][0]['usuarios_activos'] !== 1
    || $resultado['estaciones'][0]['registros_en_ano'] !== 2
    || $resultado['estaciones'][0]['pares_persona_tema_duplicados'] !== 1
    || $resultado['estaciones'][0]['registros_excedentes'] !== 1
    || $resultado['temas_por_categoria']['SGM'] !== 1
    || $resultado['temas_con_configuracion_incompleta'] !== 1) {
    throw new RuntimeException('El diagnóstico no coincide con los datos de prueba.');
}
foreach ($connection->getQueryLog() as $query) {
    if (!preg_match('/^\s*select\b/i', $query['query'])) {
        throw new RuntimeException('El diagnóstico ejecutó una consulta que no es de lectura.');
    }
}
echo "Diagnóstico de cursos: alcance, duplicados y sólo lectura verificados con SQLite en memoria.\n";
