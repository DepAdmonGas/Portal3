<?php

declare(strict_types=1);
require dirname(__DIR__) . '/vendor/autoload.php';

use App\Services\BitacoraAvisosDiagnosticoService;
use App\Services\BitacoraAvisosPlanService;
use Illuminate\Database\Capsule\Manager as DB;

$capsule = new DB();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$capsule->setAsGlobal();
$capsule->bootEloquent();
$db = DB::connection();
$db->statement('CREATE TABLE tb_estaciones (id INTEGER, nombre TEXT, numlista INTEGER)');
$db->statement('CREATE TABLE po_mantenimiento_verificar (id INTEGER, id_estacion INTEGER, estado INTEGER)');
$db->statement('CREATE TABLE tb_usuarios (id INTEGER, id_gas INTEGER, id_puesto INTEGER, estatus INTEGER)');
$db->statement('CREATE TABLE tb_usuarios_token (id INTEGER, id_usuario INTEGER, herramienta TEXT, token TEXT)');
$db->statement('CREATE TABLE op_token_telegram (id INTEGER, id_usuario INTEGER, chat_id INTEGER, estatus INTEGER)');
$db->table('tb_estaciones')->insert([
    ['id' => 1, 'nombre' => 'Estación ficticia', 'numlista' => 1],
    ['id' => 9, 'nombre' => 'Otra estación ficticia', 'numlista' => 9],
]);
$db->table('po_mantenimiento_verificar')->insert([
    ['id' => 1, 'id_estacion' => 1, 'estado' => 0], ['id' => 2, 'id_estacion' => 1, 'estado' => 1],
    ['id' => 3, 'id_estacion' => 9, 'estado' => 0],
]);
$db->table('tb_usuarios')->insert([
    ['id' => 1, 'id_gas' => 1, 'id_puesto' => 6, 'estatus' => 0],
    ['id' => 2, 'id_gas' => 1, 'id_puesto' => 6, 'estatus' => 1],
    ['id' => 3, 'id_gas' => 1, 'id_puesto' => 5, 'estatus' => 0],
]);
$db->table('tb_usuarios_token')->insert([
    ['id' => 1, 'id_usuario' => 1, 'herramienta' => 'token-bitacora', 'token' => 'ficticio-1'],
    ['id' => 2, 'id_usuario' => 1, 'herramienta' => 'token-bitacora', 'token' => 'ficticio-2'],
    ['id' => 3, 'id_usuario' => 1, 'herramienta' => 'otra', 'token' => 'ficticio-3'],
]);
$db->table('op_token_telegram')->insert(['id' => 1, 'id_usuario' => 1, 'chat_id' => 123, 'estatus' => 1]);
$db->enableQueryLog();
$resultado = (new BitacoraAvisosDiagnosticoService())->analizar();
$fila = $resultado['estaciones'][0] ?? [];
if (count($resultado['estaciones']) !== 2 || ($fila['verificaciones_pendientes'] ?? null) !== 1
    || ($fila['responsables_activos'] ?? null) !== 1 || ($fila['responsables_con_token_app'] ?? null) !== 1
    || ($fila['tokens_app_distintos'] ?? null) !== 2 || ($fila['responsables_telegram_verificado'] ?? null) !== 1
    || ($resultado['estaciones'][1]['id_estacion'] ?? null) !== 9) {
    throw new RuntimeException('El diagnóstico no refleja pendientes y canales.');
}
foreach ($db->getQueryLog() as $query) {
    if (!preg_match('/^\s*select\b/i', $query['query'])) throw new RuntimeException('El diagnóstico no es de solo lectura.');
}
$db->table('tb_usuarios_token')->insert(['id' => 4, 'id_usuario' => 99, 'herramienta' => 'token-bitacora', 'token' => 'ficticio-1']);
$plan = (new BitacoraAvisosPlanService())->planificar([1]);
if (count($plan) !== 1 || $plan[0]['id'] !== 1 || $plan[0]['chat_id'] !== 123 || array_key_exists('dispositivos', $plan[0])) {
    throw new RuntimeException('El plan Telegram no respetó la lista permitida.');
}

$selector = new BitacoraAvisosPlanService();
$db->table('op_token_telegram')->insert(['id' => 2, 'id_usuario' => 2, 'chat_id' => 123, 'estatus' => 1]);
if ($selector->planificar([1])[0]['chat_id'] !== 0) {
    throw new RuntimeException('El selector normal aceptó un chat compartido.');
}
try {
    $selector->planificar([1], 123);
    throw new LogicException('El resumen compartido se admitió fuera de Demo.');
} catch (RuntimeException $error) {
    if (!str_contains($error->getMessage(), 'requiere la base de Demo')) throw $error;
}

// Simular la identificación de la base de Demo sin conectarse al servidor.
$db->setDatabaseName('bd_admongas_v2_preprod');
$db->getPdo()->sqliteCreateFunction('DATABASE', static fn (): string => 'bd_admongas_v2_preprod', 0);
$resumen = $selector->planificar([1, 2], 123);
if (count($resumen) !== 1 || $resumen[0]['id'] !== 1 || $resumen[0]['chat_id'] !== 123
    || $resumen[0]['id_estacion'] !== 1 || $selector->planificar([1], 456)[0]['chat_id'] !== 0) {
    throw new RuntimeException('Demo no limitó el resumen a responsables activos vinculados al chat configurado.');
}
echo "Bitácora: pendientes y canales verificados con SQLite, sin envíos.\n";
