<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Services\AutomatizacionCursosSgmService;
use Illuminate\Database\Capsule\Manager as DB;

$capsule = new DB();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$capsule->setAsGlobal();
$capsule->bootEloquent();
$db = DB::connection();
$db->statement('CREATE TABLE tb_estaciones (id INTEGER, numlista INTEGER)');
$db->statement('CREATE TABLE tb_usuarios (id INTEGER, id_gas INTEGER, estatus INTEGER)');
$db->statement('CREATE TABLE tb_cursos_temas (id INTEGER, categoria TEXT, confi_mes INTEGER, confi_lista INTEGER)');
$db->statement('CREATE TABLE tb_cursos_calendario (id INTEGER PRIMARY KEY, fecha_programada TEXT, fecha_real TEXT, id_estacion INTEGER, id_personal INTEGER, id_tema INTEGER, resultado INTEGER, observaciones TEXT, estado INTEGER)');
$db->table('tb_estaciones')->insert([
    ['id' => 14, 'numlista' => 8], ['id' => 2, 'numlista' => 9],
]);
$db->table('tb_usuarios')->insert([
    ['id' => 10, 'id_gas' => 14, 'estatus' => 0],
    ['id' => 11, 'id_gas' => 14, 'estatus' => 1],
    ['id' => 12, 'id_gas' => 2, 'estatus' => 0],
]);
$db->table('tb_cursos_temas')->insert([
    ['id' => 1, 'categoria' => 'SGM', 'confi_mes' => 0, 'confi_lista' => 1],
    ['id' => 2, 'categoria' => 'SGM', 'confi_mes' => 12, 'confi_lista' => 2],
    ['id' => 3, 'categoria' => 'SGM', 'confi_mes' => 1, 'confi_lista' => 0],
    ['id' => 4, 'categoria' => 'SASISOPA', 'confi_mes' => 0, 'confi_lista' => 0],
]);
$db->table('tb_cursos_calendario')->insert([
    'fecha_programada' => '2026-01-04', 'fecha_real' => '2026-01-05', 'id_estacion' => 14,
    'id_personal' => 10, 'id_tema' => 1, 'resultado' => 80, 'observaciones' => 'Conservar', 'estado' => 1,
]);
$service = new AutomatizacionCursosSgmService();
$db->enableQueryLog();
$simulacion = $service->ejecutar(2026, true);
foreach ($db->getQueryLog() as $query) {
    if (!preg_match('/^\s*select\b/i', $query['query'])) {
        throw new RuntimeException('La simulación ejecutó una operación distinta de SELECT.');
    }
}
if ($simulacion['temas_sgm'] !== 3 || $simulacion['personal'] !== 1
    || $simulacion['existentes'] !== 1 || $simulacion['nuevos'] !== 2
    || $db->table('tb_cursos_calendario')->count() !== 1) {
    throw new RuntimeException('La simulación no respeta estación, personal, categoría o registros existentes.');
}
$lock = static function (): void {};
$primera = $service->ejecutar(2026, false, $lock);
$filas = $db->table('tb_cursos_calendario')->orderBy('id_tema')->get();
if ($primera['nuevos'] !== 2 || count($filas) !== 3 || $filas[0]->observaciones !== 'Conservar'
    || $filas[0]->resultado !== 80 || substr($filas[1]->fecha_programada, 0, 7) !== '2027-01'
    || (int) substr($filas[1]->fecha_programada, 8, 2) < 16
    || substr($filas[2]->fecha_programada, 0, 7) !== '2026-02') {
    throw new RuntimeException('No se conservaron registros o las fechas no corresponden.');
}
$segunda = $service->ejecutar(2026, false, $lock);
if ($segunda['nuevos'] !== 0 || $segunda['existentes'] !== 3 || $db->table('tb_cursos_calendario')->count() !== 3) {
    throw new RuntimeException('La repetición creó duplicados.');
}
$db->statement("CREATE TRIGGER rechazar_sgm BEFORE INSERT ON tb_cursos_calendario WHEN NEW.id_tema = 2 BEGIN SELECT RAISE(ABORT, 'fallo de prueba'); END");
try {
    $service->ejecutar(2028, false, $lock);
    throw new RuntimeException('No se detectó el fallo esperado.');
} catch (Throwable $e) {
    if (!str_contains($e->getMessage(), 'fallo de prueba')) {
        throw $e;
    }
}
if ($db->table('tb_cursos_calendario')->count() !== 3) {
    throw new RuntimeException('Una escritura parcial no se revirtió.');
}
echo "SGM: simulación SELECT, Bosque Real, separación, reintentos y reversión verificados con SQLite en memoria.\n";
