<?php

declare(strict_types=1);
require dirname(__DIR__) . '/vendor/autoload.php';

use App\Services\CalendarioAvisosPendientesService;
use Illuminate\Database\Capsule\Manager as DB;

$capsule = new DB();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$capsule->setAsGlobal();
$capsule->bootEloquent();
$db = DB::connection();
$db->statement('CREATE TABLE tb_estaciones (id INTEGER, nombre TEXT, numlista INTEGER)');
$db->statement('CREATE TABLE tb_usuarios (id INTEGER, id_gas INTEGER, id_puesto INTEGER, estatus INTEGER, email TEXT)');
$db->statement('CREATE TABLE tb_calendario_actividades (id INTEGER, id_estacion INTEGER, fecha_inicio TEXT, estado INTEGER)');
$db->statement('CREATE TABLE tb_cursos_calendario (id INTEGER, id_estacion INTEGER, fecha_programada TEXT, estado INTEGER)');
$db->statement('CREATE TABLE op_token_telegram (id INTEGER, id_usuario INTEGER, chat_id INTEGER, estatus INTEGER)');
$db->table('tb_estaciones')->insert([
    ['id' => 14, 'nombre' => 'Estación ficticia', 'numlista' => 8],
    ['id' => 99, 'nombre' => 'Sin alcance', 'numlista' => 9],
]);
$db->table('tb_usuarios')->insert([
    ['id' => 1, 'id_gas' => 14, 'id_puesto' => 6, 'estatus' => 0, 'email' => 'prueba@example.test'],
    ['id' => 2, 'id_gas' => 14, 'id_puesto' => 6, 'estatus' => 1, 'email' => 'inactivo@example.test'],
    ['id' => 3, 'id_gas' => 14, 'id_puesto' => 5, 'estatus' => 0, 'email' => 'otro@example.test'],
    ['id' => 4, 'id_gas' => 14, 'id_puesto' => 6, 'estatus' => 0, 'email' => ''],
]);
$db->table('tb_calendario_actividades')->insert([
    ['id' => 1, 'id_estacion' => 14, 'fecha_inicio' => '2026-12-20', 'estado' => 0],
    ['id' => 2, 'id_estacion' => 14, 'fecha_inicio' => '2026-12-22', 'estado' => 0],
    ['id' => 3, 'id_estacion' => 14, 'fecha_inicio' => '2026-12-20', 'estado' => 1],
]);
$db->table('tb_cursos_calendario')->insert(['id' => 1, 'id_estacion' => 14, 'fecha_programada' => '2026-12-21', 'estado' => 0]);
$db->table('op_token_telegram')->insert([
    ['id' => 1, 'id_usuario' => 1, 'chat_id' => 100, 'estatus' => 1],
    ['id' => 2, 'id_usuario' => 4, 'chat_id' => 200, 'estatus' => 0],
]);
$db->enableQueryLog();
$servicio = new CalendarioAvisosPendientesService();
$fecha = new DateTimeImmutable('2026-12-22', new DateTimeZone('America/Mexico_City'));
$resumen = $servicio->diagnosticar($fecha);
$fila = $resumen['estaciones'][0] ?? [];
if (count($resumen['estaciones']) !== 1 || ($fila['actividades_vencidas'] ?? 0) !== 1
    || ($fila['cursos_vencidos'] ?? 0) !== 1 || ($fila['responsables'] ?? 0) !== 2
    || ($fila['telegram_verificado'] ?? 0) !== 1) {
    throw new RuntimeException('La selección de pendientes o destinatarios no corresponde.');
}
$limitado = $servicio->planificar($fecha, [1]);
if (count($limitado['destinatarios']) !== 1 || $limitado['destinatarios'][0]['id'] !== 1) {
    throw new RuntimeException('La lista autorizada no limita a los destinatarios.');
}
foreach ($db->getQueryLog() as $query) {
    if (!preg_match('/^\s*select\b/i', $query['query'])) {
        throw new RuntimeException('El diagnóstico ejecutó una operación que no es SELECT.');
    }
}
echo "Avisos: vencimientos, responsables, contactos verificados y solo lectura comprobados en SQLite.\n";
