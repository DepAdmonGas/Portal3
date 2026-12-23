<?php

declare(strict_types=1);
require dirname(__DIR__) . '/vendor/autoload.php';

use App\Services\AutomatizacionCursosSasisopaService;
use Illuminate\Database\Capsule\Manager as DB;

$db = new DB();
$db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$db->setAsGlobal();
$db->bootEloquent();
$c = DB::connection();
$c->statement('CREATE TABLE tb_estaciones (id INTEGER, numlista INTEGER)');
$c->statement('CREATE TABLE tb_usuarios (id INTEGER, id_gas INTEGER, estatus INTEGER)');
$c->statement('CREATE TABLE tb_cursos_temas (id INTEGER, categoria TEXT, confi_mes INTEGER, confi_lista INTEGER)');
$c->statement('CREATE TABLE tb_cursos_calendario (id INTEGER PRIMARY KEY, fecha_programada TEXT, fecha_real TEXT, id_estacion INTEGER, id_personal INTEGER, id_tema INTEGER, resultado INTEGER, observaciones TEXT, estado INTEGER)');
$c->table('tb_estaciones')->insert([['id'=>1,'numlista'=>1], ['id'=>2,'numlista'=>9]]);
$c->table('tb_usuarios')->insert([['id'=>10,'id_gas'=>1,'estatus'=>0], ['id'=>11,'id_gas'=>1,'estatus'=>1], ['id'=>12,'id_gas'=>2,'estatus'=>0]]);
$c->table('tb_cursos_temas')->insert([
    ['id'=>1,'categoria'=>'SASISOPA','confi_mes'=>0,'confi_lista'=>1],
    ['id'=>2,'categoria'=>'SASISOPA','confi_mes'=>12,'confi_lista'=>2],
    ['id'=>3,'categoria'=>'SGM','confi_mes'=>0,'confi_lista'=>0],
]);
$servicio = new AutomatizacionCursosSasisopaService();
$lock = static function (): void {};
$plan = $servicio->ejecutar(2026, true, $lock);
if ($plan['nuevos'] !== 2 || $c->table('tb_cursos_calendario')->count() !== 0) throw new RuntimeException('La simulación escribió o incluyó registros ajenos.');
$primera = $servicio->ejecutar(2026, false, $lock);
$filas = $c->table('tb_cursos_calendario')->orderBy('id_tema')->get();
if ($primera['nuevos'] !== 2 || count($filas) !== 2 || $filas[0]->id_tema !== 1 || $filas[1]->id_tema !== 2
    || substr($filas[0]->fecha_programada, 0, 7) !== '2026-01' || (int) substr($filas[0]->fecha_programada, 8, 2) > 15
    || substr($filas[1]->fecha_programada, 0, 7) !== '2027-01' || (int) substr($filas[1]->fecha_programada, 8, 2) < 16) {
    throw new RuntimeException('Separación, alcance o fechas incorrectos.');
}
$segunda = $servicio->ejecutar(2026, false, $lock);
if ($segunda['nuevos'] !== 0 || $segunda['existentes'] !== 2 || $c->table('tb_cursos_calendario')->count() !== 2) throw new RuntimeException('El reintento creó duplicados.');
$c->table('tb_cursos_temas')->where('id', 2)->update(['confi_lista' => 9]);
try {
    $servicio->ejecutar(2028, false, $lock);
    throw new RuntimeException('Se aceptó una configuración inválida.');
} catch (RuntimeException $e) {
    if (!str_contains($e->getMessage(), 'Configuración inválida')) throw $e;
}
if ($c->table('tb_cursos_calendario')->count() !== 2) throw new RuntimeException('Se guardaron datos con configuración inválida.');
echo "SASISOPA: separación, fechas, simulación, reintento y configuración inválida verificados con SQLite en memoria.\n";
