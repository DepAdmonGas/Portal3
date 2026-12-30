<?php

declare(strict_types=1);
require dirname(__DIR__) . '/vendor/autoload.php';

use App\Services\CalendarioAvisosPendientesService;
use App\Services\CalendarioService;
use App\Services\Portal3NotificacionesService;
use Illuminate\Database\Capsule\Manager as DB;

$capsule = new DB();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$capsule->setAsGlobal();
$capsule->bootEloquent();
$db = DB::connection();
$db->statement('CREATE TABLE tb_estaciones (id INTEGER, nombre TEXT, numlista INTEGER)');
$db->statement('CREATE TABLE tb_usuarios (id INTEGER, id_gas INTEGER, id_puesto INTEGER, estatus INTEGER, email TEXT)');
$db->statement('CREATE TABLE tb_calendario_actividades (id INTEGER, id_estacion INTEGER, fecha_inicio TEXT, estado INTEGER)');
$db->statement('CREATE TABLE tb_calendario_actividades_sgm (id INTEGER, id_estacion INTEGER, fecha_inicio TEXT, estado INTEGER)');
$db->statement('CREATE TABLE tb_cursos_calendario (id INTEGER, id_estacion INTEGER, fecha_programada TEXT, id_tema INTEGER, estado INTEGER)');
$db->statement('CREATE TABLE tb_cursos_temas (id INTEGER, categoria TEXT)');
$db->statement('CREATE TABLE op_token_telegram (id INTEGER, id_usuario INTEGER, chat_id INTEGER, estatus INTEGER)');
$db->statement('CREATE TABLE portal3_notificaciones (id INTEGER PRIMARY KEY AUTOINCREMENT, usuario_id INTEGER, estacion_id INTEGER, fuente TEXT, evento_clave TEXT, titulo TEXT, mensaje TEXT, creado_en TEXT, leido_en TEXT, UNIQUE(usuario_id, fuente, evento_clave))');
$db->table('tb_estaciones')->insert([
    ['id' => 14, 'nombre' => 'Estación Uno', 'numlista' => 8],
    ['id' => 15, 'nombre' => 'Estación Dos', 'numlista' => 7],
    ['id' => 99, 'nombre' => 'Fuera de alcance', 'numlista' => 9],
]);
$db->table('tb_usuarios')->insert([
    ['id' => 1, 'id_gas' => 14, 'id_puesto' => 6, 'estatus' => 0, 'email' => 'uno@example.test'],
    ['id' => 2, 'id_gas' => 15, 'id_puesto' => 6, 'estatus' => 0, 'email' => 'dos@example.test'],
    ['id' => 3, 'id_gas' => 14, 'id_puesto' => 5, 'estatus' => 0, 'email' => 'otro-puesto@example.test'],
]);
$db->table('tb_calendario_actividades')->insert([
    ['id' => 1, 'id_estacion' => 14, 'fecha_inicio' => '2026-12-21', 'estado' => 0], // ayer
    ['id' => 2, 'id_estacion' => 14, 'fecha_inicio' => '2026-12-22', 'estado' => 0], // hoy
    ['id' => 3, 'id_estacion' => 14, 'fecha_inicio' => '2026-12-23', 'estado' => 0], // futuro
    ['id' => 4, 'id_estacion' => 14, 'fecha_inicio' => '2026-12-20', 'estado' => 1], // finalizada
    ['id' => 5, 'id_estacion' => 15, 'fecha_inicio' => '2026-12-22', 'estado' => 0], // otra estación
]);
$db->table('tb_calendario_actividades_sgm')->insert([
    ['id' => 1, 'id_estacion' => 14, 'fecha_inicio' => '2026-12-21', 'estado' => 0],
    ['id' => 2, 'id_estacion' => 14, 'fecha_inicio' => '2026-12-22', 'estado' => 0],
    ['id' => 3, 'id_estacion' => 14, 'fecha_inicio' => '2026-12-23', 'estado' => 0],
    ['id' => 4, 'id_estacion' => 14, 'fecha_inicio' => '2026-12-20', 'estado' => 1],
]);
$db->table('tb_cursos_temas')->insert([
    ['id' => 1, 'categoria' => 'SASISOPA'], ['id' => 2, 'categoria' => 'SGM'],
]);
$db->table('tb_cursos_calendario')->insert([
    ['id' => 1, 'id_estacion' => 14, 'fecha_programada' => '2026-12-21', 'id_tema' => 1, 'estado' => 0],
    ['id' => 2, 'id_estacion' => 14, 'fecha_programada' => '2026-12-22', 'id_tema' => 1, 'estado' => 0],
    ['id' => 3, 'id_estacion' => 14, 'fecha_programada' => '2026-12-23', 'id_tema' => 1, 'estado' => 0],
    ['id' => 4, 'id_estacion' => 14, 'fecha_programada' => '2026-12-20', 'id_tema' => 1, 'estado' => 1],
    ['id' => 5, 'id_estacion' => 14, 'fecha_programada' => '2026-12-21', 'id_tema' => 2, 'estado' => 0], // SGM no cruza a SASISOPA
    ['id' => 6, 'id_estacion' => 14, 'fecha_programada' => '2026-12-22', 'id_tema' => 2, 'estado' => 0],
]);
$db->table('op_token_telegram')->insert([
    ['id' => 1, 'id_usuario' => 1, 'chat_id' => 100, 'estatus' => 1],
    ['id' => 2, 'id_usuario' => 2, 'chat_id' => 200, 'estatus' => 1],
]);

$hasta = '2026-12-22';
$sasisopa = CalendarioService::desgloseVencidos('sasisopa', 14, $hasta);
$sgm = CalendarioService::desgloseVencidos('sgm', 14, $hasta);
$estacionDos = CalendarioService::desgloseVencidos('sasisopa', 15, $hasta);
if ($sasisopa !== ['actividades' => 2, 'cursos' => 2, 'total' => 4]
    || $sgm !== ['actividades' => 2, 'cursos' => 2, 'total' => 4]
    || $estacionDos !== ['actividades' => 1, 'cursos' => 0, 'total' => 1]) {
    throw new RuntimeException('El conteo no respeta estado, fecha, categoría o estación.');
}
$periodoVisible = CalendarioService::desgloseVencidos('sasisopa', 14, $hasta, '2026-12-22', '2026-12-23');
if ($periodoVisible !== ['actividades' => 1, 'cursos' => 1, 'total' => 2]) {
    throw new RuntimeException('El conteo del periodo visible incluye fechas futuras o usa otro criterio.');
}

$db->enableQueryLog();
$plan = (new CalendarioAvisosPendientesService())->planificar(new DateTimeImmutable($hasta, new DateTimeZone('America/Mexico_City')));
$objetivos = array_values(array_filter($plan['destinatarios'], static fn (array $d): bool => $d['id_estacion'] === 14));
if (count($objetivos) !== 2 || $objetivos[0]['modulo'] !== 'sasisopa' || $objetivos[1]['modulo'] !== 'sgm'
    || $objetivos[0]['total'] !== 4 || $objetivos[1]['total'] !== 4) {
    throw new RuntimeException('La planificación no conserva la separación por módulo y estación.');
}
foreach ($db->getQueryLog() as $query) {
    if (!preg_match('/^\s*select\b/i', $query['query'])) {
        throw new RuntimeException('El diagnóstico ejecutó una operación que no es SELECT.');
    }
}
$insertadas = (new Portal3NotificacionesService())->registrarCalendario($plan, '10:00');
$avisos = $db->table('portal3_notificaciones')->where('estacion_id', 14)->orderBy('fuente')->get();
if ($insertadas !== 3 || count($avisos) !== 2
    || $avisos->firstWhere('fuente', 'calendario')?->mensaje === null
    || !str_contains((string) $avisos->firstWhere('fuente', 'calendario')?->mensaje, '⛽ Estación: Uno')
    || !str_contains((string) $avisos->firstWhere('fuente', 'calendario')?->mensaje, '⚠️ Pendientes vencidos: 4')
    || !str_contains((string) $avisos->firstWhere('fuente', 'calendario_sgm')?->mensaje, '📋 Actividades: 2')) {
    throw new RuntimeException('La campana no conserva el mismo total y desglose que el badge por módulo y estación.');
}
echo "Calendario: límites, categorías, estaciones, campana igual al badge y lectura sin escrituras comprobados en SQLite.\n";
