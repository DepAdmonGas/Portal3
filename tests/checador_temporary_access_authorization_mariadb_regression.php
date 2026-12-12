<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
$api = dirname(__DIR__, 2) . '/portal-api-v.1.0.1';
require_once $api . '/tests/test_mariadb_isolation_guard.php';
$socket = TestMariaDbIsolationGuard::requireExplicitAuthorization();
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$verify = new mysqli('localhost', 'root', '', TestMariaDbIsolationGuard::SCHEMA, 0, $socket);
TestMariaDbIsolationGuard::assertConnection($verify, $socket);
// The API fixture intentionally omits Portal3's menu relations.
$verify->query('CREATE TABLE IF NOT EXISTS tb_puestos (id INT PRIMARY KEY) ENGINE=InnoDB');
$verify->query('INSERT IGNORE INTO tb_puestos(id) VALUES (6),(13)');
$verify->query('CREATE TABLE IF NOT EXISTS modulos_sub_usuarios_do (id INT PRIMARY KEY AUTO_INCREMENT,id_sub_modulo INT NOT NULL,id_usuario INT NOT NULL) ENGINE=InnoDB');
$capsule = new Illuminate\Database\Capsule\Manager();
$capsule->addConnection(['driver' => 'mysql', 'unix_socket' => $socket, 'database' => TestMariaDbIsolationGuard::SCHEMA,
    'username' => 'root', 'password' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => ''], 'default');
$capsule->setAsGlobal();
$capsule->bootEloquent();
$_SESSION = [];
App\Core\Session::set('usuario', ['id' => 9003]);
App\Core\Auth::forget();
$user = App\Models\Usuario::findOrFail(9003);
$db = $capsule->getConnection('default');
$db->table('tb_usuarios')->insertOrIgnore(['id'=>9001,'usuario'=>'synthetic_coverage_approver','id_gas'=>42,'id_puesto'=>13,'estatus'=>0]);
$db->table('op_rh_v2_turnos_plantillas')->insertOrIgnore(['clave'=>'F05','version'=>1,'nombre'=>'Synthetic coverage shift','tipo_turno'=>'REGULAR','es_activo'=>1]);
$db->table('op_rh_localidades')->insertOrIgnore(['id'=>52,'numlista'=>42,'localidad'=>'Synthetic coverage station']);
$db->table('tb_estaciones')->insertOrIgnore(['id'=>42,'numlista'=>42,'nombre'=>'Synthetic coverage station','estatus'=>0]);
$db->table('op_rh_v2_localidades_zonas_horarias')->insertOrIgnore([
    'id_localidad'=>52,'timezone_iana'=>'UTC','valido_desde'=>'2020-01-01','valido_hasta'=>null,
]);
$db->table('tb_modulos_config')->where('modulo_key','checador')->update(['estaciones_soportadas'=>'[41,42]']);
foreach ([['SYNTH_PIN_VALIDATION_DEVICE',41],['SYNTH_F05',42]] as [$deviceUuid,$stationId]) {
    $db->table('op_rh_v2_dispositivos')->insertOrIgnore(['uuid_dispositivo'=>$deviceUuid,'id_estacion'=>$stationId,
        'nombre'=>'Synthetic coverage regression device','timezone'=>'UTC','estado'=>1]);
    $deviceId=(int)$db->table('op_rh_v2_dispositivos')->where('uuid_dispositivo',$deviceUuid)->value('id');
    if ($deviceUuid === 'SYNTH_PIN_VALIDATION_DEVICE') {
        $db->table('op_rh_v2_dispositivo_identidad_personal')->insertOrIgnore(['id_dispositivo'=>$deviceId,
            'referencia_externa_personal'=>'synthetic-portal3-sql-worker','id_personal'=>990001,
            'valido_desde'=>'2020-01-01 00:00:00','valido_hasta'=>null,'es_activo'=>1]);
    }
}
$acl = App\Services\ChecadorAccessService::authorizeTemporaryAccess(51, 'editar');
if (empty($acl['allowed'])) {
    $scope = App\Services\ChecadorAccessService::authorize(51);
    throw new RuntimeException('fixture actor denied: ' . ($acl['reason'] ?? 'unknown') . '/' . ($scope['reason'] ?? 'unknown'));
}
$device = (int) $verify->query("SELECT id FROM op_rh_v2_dispositivos WHERE uuid_dispositivo='SYNTH_PIN_VALIDATION_DEVICE'")->fetch_assoc()['id'];
$service = new App\Services\ChecadorTemporaryAccessSqlService();
$db->statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
$db->beginTransaction();
if (($service->authorizeDirectWorker($user, 51, $device, 990001)['ok'] ?? true) !== false) {
    throw new RuntimeException('repeatable-read transaction accepted');
}
$db->rollBack();
$db->statement('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
$db->beginTransaction();
try {
    echo "PASS unsafe transaction isolation denied\n";
    $allowed = $service->authorizeDirectWorker($user, 51, $device, 990001);
    if (($allowed['ok'] ?? false) !== true || ($allowed['physical_station_id'] ?? 0) !== 41) {
        throw new RuntimeException('authorized home worker rejected: ' . ($allowed['error'] ?? 'unknown'));
    }
    echo "PASS authorized home worker and physical station\n";
    $denied = $service->authorizeDirectWorker($user, 52, $device, 990001);
    if (($denied['ok'] ?? true) !== false) throw new RuntimeException('unauthorized station accepted');
    echo "PASS unauthorized station denied\n";
    $denied = $service->authorizeDirectWorker($user, 51, $device, 999999);
    if (($denied['ok'] ?? true) !== false) throw new RuntimeException('unrelated worker accepted');
    echo "PASS unauthorized worker denied\n";
    $today = (string) $db->selectOne('SELECT UTC_DATE() AS d')->d;
    $tomorrow = (new DateTimeImmutable($today, new DateTimeZone('UTC')))->modify('+3 days')->format('Y-m-d');
    $days = ['LUNES','MARTES','MIERCOLES','JUEVES','VIERNES','SABADO','DOMINGO'];
    $weekday = $days[(int) (new DateTimeImmutable($today, new DateTimeZone('UTC')))->format('N') - 1];
    $template = (int) $db->table('op_rh_v2_turnos_plantillas')->where('clave', 'F05')->value('id');
    $schedule = [];
    foreach ($days as $day) $schedule[] = ['dia_semana'=>$day, 'tipo'=>$day === $weekday ? 'WORK' : 'DAY_OFF',
        'id_plantilla'=>$day === $weekday ? $template : null, 'version_plantilla'=>$day === $weekday ? 1 : null];
    $historicalSchedule = [];
    foreach ($days as $day) $historicalSchedule[] = ['dia_semana'=>$day, 'tipo'=>$day === 'VIERNES' ? 'WORK' : 'DAY_OFF',
        'id_plantilla'=>$day === 'VIERNES' ? $template : null, 'version_plantilla'=>$day === 'VIERNES' ? 1 : null];
    $membership = (int) $db->table('op_rh_personal_localidad_version')->where('worker_id', 990001)->value('id');
    $now = (string) $db->selectOne('SELECT UTC_TIMESTAMP(6) AS t')->t;
    $coverage = $db->table('op_rh_v2_worker_workplace_coverage_versions')->insertGetId([
        'coverage_uuid'=>'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'revision_no'=>1,
        'id_personal'=>990001, 'id_home_workplace'=>51, 'id_home_membership_version'=>$membership,
        'id_coverage_workplace'=>52, 'id_home_physical_station'=>41, 'id_coverage_physical_station'=>42,
        'fecha_desde_local'=>$today, 'fecha_hasta_local_exclusiva'=>$tomorrow, 'timezone_iana'=>'UTC',
        'proposed_schedule_json'=>json_encode($schedule, JSON_THROW_ON_ERROR), 'status'=>'AUTHORIZED',
        'requested_by_usuario_id'=>9001, 'requested_at_utc'=>$now, 'approved_by_usuario_id'=>9001,
        'approved_at_utc'=>$now, 'transition_actor_usuario_id'=>9001, 'transition_action'=>'AUTHORIZE',
        'motivo_solicitud'=>'fixture', 'idempotency_key_hash'=>hash('sha256','fixture-current'),
        'payload_fingerprint'=>hash('sha256','fixture-current-payload'), 'recorded_at_utc'=>$now,
    ]);
    foreach ($days as $day) {
        $db->table('op_rh_v2_turnos_asignaciones')->insert(['id_personal'=>990001,'id_estacion'=>52,
            'id_plantilla'=>in_array($day,[$weekday,'VIERNES'],true) ? $template : null,'tipo_asignacion'=>'TEMPORAL','dia_semana'=>$day,
            'valido_desde'=>$today,'valido_hasta'=>$tomorrow,'es_activo'=>1,'id_cobertura_version'=>$coverage]);
    }
    $historicalCoverage = $db->table('op_rh_v2_worker_workplace_coverage_versions')->insertGetId([
        'coverage_uuid'=>'cccccccc-cccc-4ccc-8ccc-cccccccccccc','revision_no'=>1,
        'id_personal'=>990001,'id_home_workplace'=>51,'id_home_membership_version'=>$membership,
        'id_coverage_workplace'=>52,'id_home_physical_station'=>41,'id_coverage_physical_station'=>42,
        'fecha_desde_local'=>'2026-11-20','fecha_hasta_local_exclusiva'=>'2026-11-21','timezone_iana'=>'UTC',
        'proposed_schedule_json'=>json_encode($historicalSchedule,JSON_THROW_ON_ERROR),'status'=>'AUTHORIZED',
        'requested_by_usuario_id'=>9001,'requested_at_utc'=>$now,'approved_by_usuario_id'=>9001,
        'approved_at_utc'=>$now,'transition_actor_usuario_id'=>9001,'transition_action'=>'AUTHORIZE',
        'motivo_solicitud'=>'fixture histórico','idempotency_key_hash'=>hash('sha256','fixture-historical'),
        'payload_fingerprint'=>hash('sha256','fixture-historical-payload'),'recorded_at_utc'=>$now,
    ]);
    $db->table('op_rh_v2_turnos_asignaciones')->insert(['id_personal'=>990001,'id_estacion'=>52,
        'id_plantilla'=>$template,'tipo_asignacion'=>'TEMPORAL','dia_semana'=>'VIERNES',
        'valido_desde'=>'2026-11-20','valido_hasta'=>'2026-11-21','es_activo'=>1,'id_cobertura_version'=>$historicalCoverage]);
    $coverageDevice = (int) $db->table('op_rh_v2_dispositivos')->where('uuid_dispositivo', 'SYNTH_F05')->value('id');
    $db->table('op_rh_v2_dispositivo_identidad_personal')->insert(['id_dispositivo'=>$coverageDevice,
        'referencia_externa_personal'=>'fixture-destination','id_personal'=>990001,
        'valido_desde'=>'2020-01-01 00:00:00','valido_hasta'=>null,'es_activo'=>1]);
    $db->table('tb_usuarios')->where('id',9003)->update(['id_gas'=>42]);
    $covered = $service->authorizeDirectWorker($user, 52, $coverageDevice, 990001);
    if (($covered['ok'] ?? false) !== true) throw new RuntimeException('effective coverage rejected: ' . ($covered['error'] ?? 'unknown'));
    echo "PASS authorized effective coverage at destination\n";
    $wrongDevice = $service->authorizeDirectWorker($user, 52, $device, 990001);
    if (($wrongDevice['ok'] ?? true) !== false) throw new RuntimeException('wrong physical device accepted');
    echo "PASS device at wrong physical station denied\n";
    $db->table('tb_estaciones')->where('id',42)->update(['numlista'=>90101]);
    if (($service->authorizeDirectWorker($user, 52, $coverageDevice, 990001)['ok'] ?? true) !== false) {
        throw new RuntimeException('ambiguous physical mapping accepted');
    }
    $db->table('tb_estaciones')->where('id',42)->update(['numlista'=>90102]);
    echo "PASS ambiguous physical station mapping denied\n";
    $db->table('tb_estaciones')->where('id',42)->update(['numlista'=>42]);
    $duplicateAssignment = $db->table('op_rh_v2_turnos_asignaciones')->insertGetId(['id_personal'=>990001,'id_estacion'=>52,
        'id_plantilla'=>$template,'tipo_asignacion'=>'TEMPORAL','dia_semana'=>$weekday,
        'valido_desde'=>$today,'valido_hasta'=>$tomorrow,'es_activo'=>1,'id_cobertura_version'=>$coverage]);
    if (($service->authorizeDirectWorker($user, 52, $coverageDevice, 990001)['ok'] ?? true) !== false) {
        throw new RuntimeException('conflicting effective schedules accepted');
    }
    $db->table('op_rh_v2_turnos_asignaciones')->where('id',$duplicateAssignment)->delete();
    echo "PASS conflicting effective schedules denied\n";
    $copy = (array) $db->table('op_rh_v2_worker_workplace_coverage_versions')->where('id', $coverage)->first();
    unset($copy['id']);
    $copy['coverage_uuid'] = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
    $copy['idempotency_key_hash'] = hash('sha256', 'fixture-second');
    $duplicate = $db->table('op_rh_v2_worker_workplace_coverage_versions')->insertGetId($copy);
    if (($service->authorizeDirectWorker($user, 52, $coverageDevice, 990001)['ok'] ?? true) !== false) {
        throw new RuntimeException('ambiguous coverage accepted');
    }
    echo "PASS ambiguous coverage denied\n";
    $db->table('op_rh_v2_worker_workplace_coverage_versions')->where('id', $duplicate)->delete();
    $cancel = (array) $db->table('op_rh_v2_worker_workplace_coverage_versions')->where('id', $coverage)->first();
    unset($cancel['id']);
    $cancel['revision_no'] = 2; $cancel['supersedes_id'] = $coverage; $cancel['status'] = 'CANCELLED';
    $cancel['transition_action'] = 'CANCEL'; $cancel['idempotency_key_hash'] = hash('sha256', 'fixture-cancel');
    $cancelId = $db->table('op_rh_v2_worker_workplace_coverage_versions')->insertGetId($cancel);
    $db->table('op_rh_v2_turnos_audit_log')->insert(['entity_type'=>'WORKPLACE_COVERAGE','entity_id'=>$cancelId,
        'operacion'=>'CANCEL','id_usuario_actor'=>9001,'id_estacion'=>52,
        'detalle_json'=>json_encode(['cancel_effective_from_local'=>$today], JSON_THROW_ON_ERROR),'recorded_at_utc'=>$now]);
    if (($service->authorizeDirectWorker($user, 52, $coverageDevice, 990001)['ok'] ?? true) !== false) {
        throw new RuntimeException('cancelled coverage accepted');
    }
    echo "PASS cancelled coverage denied on effective date\n";
    $db->table('op_rh_v2_turnos_audit_log')->where('entity_type','WORKPLACE_COVERAGE')->where('entity_id',$cancelId)->delete();
    $db->table('op_rh_v2_worker_workplace_coverage_versions')->where('id', $cancelId)->delete();
    $yesterday = (new DateTimeImmutable($today, new DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d');
    $db->table('op_rh_v2_worker_workplace_coverage_versions')->where('id',$coverage)
        ->update(['fecha_desde_local'=>$yesterday,'fecha_hasta_local_exclusiva'=>$today]);
    if (($service->authorizeDirectWorker($user, 52, $coverageDevice, 990001)['ok'] ?? true) !== false) {
        throw new RuntimeException('expired coverage accepted');
    }
    echo "PASS expired coverage denied\n";
    App\Core\Session::set('usuario', ['id'=>999999]); App\Core\Auth::forget();
    if (($service->authorizeDirectWorker($user, 52, $coverageDevice, 990001)['ok'] ?? true) !== false) {
        throw new RuntimeException('unauthenticated actor accepted');
    }
    echo "PASS actor without authorization denied\n";
    App\Core\Session::set('usuario', ['id'=>9003]); App\Core\Auth::forget();
    $db->table('op_rh_v2_worker_workplace_coverage_versions')->where('id',$coverage)
        ->update(['fecha_desde_local'=>$today,'fecha_hasta_local_exclusiva'=>$tomorrow]);
    $db->table('op_rh_v2_permission_grants')->insert(['permission_key'=>'checador.comodines.cancelar',
        'principal_type'=>'USER','principal_id'=>9001,'granted'=>1,'active'=>1,'reason'=>'fixture',
        'source_task'=>'fixture','created_at_utc'=>$now,'updated_at_utc'=>$now]);
    $db->commit();
    require_once $api . '/modelo/v2/Portal3JwtAuthHelper.php';
    require_once $api . '/modelo/v2/shift/WorkplaceCoverageService.php';
    $verify->begin_transaction();
    try {
        $apiAccess = Portal3JwtAuthHelper::authorizeTemporaryAccessInheritedPrepared($verify, ['user_id'=>9003], 'editar');
        if (!(new WorkplaceCoverageService($verify))->allowsTemporaryAccessAtDevice(9003, 990001, $coverageDevice)) {
            throw new RuntimeException('real API resolver rejected the equivalent fixture');
        }
    } finally {
        $verify->rollback();
    }
    echo "PASS real API resolver agrees on effective coverage\n";
    $db->beginTransaction();
    $locked = $service->authorizeDirectWorker($user, 52, $coverageDevice, 990001);
    if (($locked['ok'] ?? false) !== true) throw new RuntimeException('coverage authorization before race failed');
    $pipes = [];
    $process = proc_open([PHP_BINARY, __DIR__ . '/checador_temporary_access_coverage_cancel_worker.php', $socket],
        [0=>['pipe','r'], 1=>['pipe','w'], 2=>['pipe','w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException('cannot launch isolated writer');
    fclose($pipes[0]); stream_set_timeout($pipes[1], 10);
    if (trim((string) fgets($pipes[1])) !== 'READY') throw new RuntimeException('writer did not start');
    $read = [$pipes[1]]; $write = null; $except = null;
    if (stream_select($read, $write, $except, 0, 500000) !== 0) {
        $earlyOutput = (string)fgets($pipes[1]);
        $earlyError = stream_get_contents($pipes[2]);
        throw new RuntimeException('writer returned before authorization transaction ended: '.trim($earlyOutput).' '.trim($earlyError));
    }
    $db->commit();
    $line = fgets($pipes[1]);
    $writerResult = is_string($line) ? json_decode($line, true) : null;
    $workerError = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]); $exit = proc_close($process);
    if ($exit !== 0 || !is_array($writerResult) || empty($writerResult['ok'])) {
        throw new RuntimeException('real coverage writer did not complete: ' . json_encode($writerResult) . ' ' . $workerError);
    }
    $db->beginTransaction();
    $after = $service->authorizeDirectWorker($user, 52, $coverageDevice, 990001);
    $latest = $db->table('op_rh_v2_worker_workplace_coverage_versions')
        ->where('coverage_uuid', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa')->orderByDesc('id')->first(['id', 'status']);
    $audit = $db->table('op_rh_v2_turnos_audit_log')->where('entity_type', 'WORKPLACE_COVERAGE')
        ->where('entity_id', $latest->id)->where('operacion', 'CANCEL')->orderByDesc('id')->first(['detalle_json']);
    $cut = $audit ? (json_decode((string) $audit->detalle_json, true)['cancel_effective_from_local'] ?? null) : null;
    if (($latest->status ?? '') !== 'CANCELLED' || !is_string($cut) || (($after['ok'] ?? false) !== ($today < $cut))) {
        throw new RuntimeException('cancelled coverage was not revalidated at its effective boundary');
    }
    echo "PASS real coverage cancellation waits for authorization and is revalidated\n";
} finally {
    if ($db->transactionLevel() > 0) $db->rollBack();
    $verify->close();
}
echo "RESULT: 14 PASS / 0 FAIL (isolated MariaDB; full authorization)\n";
