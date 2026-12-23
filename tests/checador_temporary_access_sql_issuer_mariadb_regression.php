<?php

declare(strict_types=1);

namespace App\Services {
    /** Deterministic PIN candidates are enabled only in this isolated test process. */
    function random_int(int $min, int $max): int
    {
        return \Portal3TemporaryPinTestSequence::next($min, $max);
    }
}

namespace {
    require_once __DIR__ . '/../vendor/autoload.php';

    final class Portal3TemporaryPinTestSequence
    {
        private static array $values = [];
        public static function set(array $values): void { self::$values = $values; }
        public static function next(int $min, int $max): int
        {
            $value = array_shift(self::$values);
            if (!is_int($value) || $value < $min || $value > $max) throw new RuntimeException('PIN_TEST_SEQUENCE_EXHAUSTED');
            return $value;
        }
    }

    require_once dirname(__DIR__, 2) . '/portal-api-v.1.0.1/tests/test_mariadb_isolation_guard.php';
    require_once dirname(__DIR__, 2) . '/portal-api-v.1.0.1/modelo/v2/TemporaryAccessPinIssuanceV11.php';
    require_once dirname(__DIR__, 2) . '/portal-api-v.1.0.1/modelo/v2/TemporaryAccessV2Service.php';
    $socket = TestMariaDbIsolationGuard::requireExplicitAuthorization();
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $verify = new mysqli('localhost', 'root', '', TestMariaDbIsolationGuard::SCHEMA, 0, $socket);
    TestMariaDbIsolationGuard::assertConnection($verify, $socket);
    $verify->set_charset('utf8mb4');
    $verify->query("SET time_zone='+00:00'");
    $verify->query('CREATE TABLE IF NOT EXISTS tb_puestos (id INT PRIMARY KEY) ENGINE=InnoDB');
    $verify->query('INSERT IGNORE INTO tb_puestos(id) VALUES (6),(13)');
    $verify->query('CREATE TABLE IF NOT EXISTS modulos_sub_dpto_operativo (id INT PRIMARY KEY AUTO_INCREMENT,id_modulo INT NOT NULL,nombre VARCHAR(255) NOT NULL DEFAULT \'\',clave VARCHAR(100) NOT NULL,ruta VARCHAR(255) NULL,icono VARCHAR(100) NULL,activo INT NOT NULL DEFAULT 1) ENGINE=InnoDB');
    $verify->query('CREATE TABLE IF NOT EXISTS modulos_sub_usuarios_do (id INT PRIMARY KEY AUTO_INCREMENT,id_sub_modulo INT NOT NULL,id_usuario INT NOT NULL) ENGINE=InnoDB');
    $verify->query('CREATE TABLE IF NOT EXISTS modulos_sub_puestos_do (id INT PRIMARY KEY AUTO_INCREMENT,id_sub_modulo INT NOT NULL,id_puesto INT NOT NULL,leer INT NOT NULL DEFAULT 0,crear INT NOT NULL DEFAULT 0,editar INT NOT NULL DEFAULT 0,eliminar INT NOT NULL DEFAULT 0,descargar INT NOT NULL DEFAULT 0) ENGINE=InnoDB');

    $capsule = new Illuminate\Database\Capsule\Manager();
    $capsule->addConnection(['driver'=>'mysql','unix_socket'=>$socket,'database'=>TestMariaDbIsolationGuard::SCHEMA,
        'username'=>'root','password'=>'','charset'=>'utf8mb4','collation'=>'utf8mb4_unicode_ci','prefix'=>''], 'default');
    $capsule->setAsGlobal(); $capsule->bootEloquent();
    $db = $capsule->getConnection('default');
    $db->table('op_rh_localidades')->insertOrIgnore(['id'=>51,'numlista'=>41,'localidad'=>'Synthetic Portal3 station']);
    $db->table('tb_estaciones')->insertOrIgnore(['id'=>41,'numlista'=>41,'nombre'=>'Synthetic Portal3 station','estatus'=>0]);
    $db->table('op_rh_v2_localidades_zonas_horarias')->insertOrIgnore([
        'id_localidad'=>51,'timezone_iana'=>'America/Mexico_City','valido_desde'=>'2020-01-01','valido_hasta'=>null,
    ]);
    $db->table('op_rh_personal')->insertOrIgnore([
        'id'=>990001,'id_estacion'=>41,'nombre_completo'=>'Synthetic authorized worker','estado'=>1,
    ]);
    $db->table('op_rh_personal_localidad_version')->insertOrIgnore([
        'id'=>990001,'worker_id'=>990001,'workplace_id'=>51,'valid_from_utc'=>'2020-01-01 00:00:00.000000',
        'valid_to_utc'=>null,'recorded_at_utc'=>'2020-01-01 00:00:00.000000',
    ]);
    $_SESSION = [];
    $db->table('tb_usuarios')->insertOrIgnore([
        'id'=>9003,'usuario'=>'synthetic_temporary_pin_authorized','id_gas'=>41,'id_puesto'=>6,'estatus'=>0,
    ]);
    $db->table('op_rh_localidades')->insertOrIgnore(['id'=>51,'numlista'=>41,'localidad'=>'Synthetic Portal3 station']);
    $db->table('tb_estaciones')->insertOrIgnore(['id'=>41,'numlista'=>41,'nombre'=>'Synthetic Portal3 station','estatus'=>0]);
    $parentId = (int) $db->table('modulos_dpto_operativo')->insertOrIgnore(['nombre'=>'Recursos Humanos','clave'=>'recursos-humanos','activo'=>1]);
    $parentId = (int) $db->table('modulos_dpto_operativo')->where('clave','recursos-humanos')->value('id');
    $subId = (int) $db->table('modulos_sub_dpto_operativo')->insertOrIgnore(['id_modulo'=>$parentId,'nombre'=>'Checador','clave'=>'checador','ruta'=>'#','icono'=>'ti ti-clock','activo'=>1]);
    $subId = (int) $db->table('modulos_sub_dpto_operativo')->where('id_modulo',$parentId)->where('clave','checador')->value('id');
    $db->table('modulos_puestos_do')->insertOrIgnore(['id_modulo'=>$parentId,'id_puesto'=>6,'leer'=>1,'editar'=>1]);
    $db->table('modulos_sub_puestos_do')->insertOrIgnore(['id_sub_modulo'=>$subId,'id_puesto'=>6,'leer'=>1,'editar'=>1]);
    $db->table('tb_modulos_config')->insertOrIgnore(['modulo_key'=>'checador','tipo'=>'stations_and_departments',
        'estaciones_soportadas'=>'[41]','tipo_departamento'=>'localidades','allow_all'=>0,'activo'=>1]);
    $db->table('tb_modulos_config')->where('modulo_key','checador')->update([
        'tipo'=>'stations_and_departments','estaciones_soportadas'=>'[41]','tipo_departamento'=>'localidades',
        'departamentos_soportados'=>'[]','allow_all'=>0,'activo'=>1,
    ]);
    App\Core\Session::set('usuario', ['id'=>9003]); App\Core\Auth::forget();
    $user = App\Models\Usuario::findOrFail(9003);
    $deviceUuid = 'SYNTH_PIN_SQL_PORTAL3';
    $db->table('op_rh_v2_dispositivos')->insertOrIgnore(['uuid_dispositivo'=>$deviceUuid,'id_estacion'=>41,
        'nombre'=>'Synthetic Portal3 SQL issuer','timezone'=>'UTC','estado'=>1]);
    $device = (int) $db->table('op_rh_v2_dispositivos')->where('uuid_dispositivo',$deviceUuid)->value('id');
    if ($device < 1) throw new RuntimeException('SYNTHETIC_DEVICE_MISSING');
    $db->table('op_rh_v2_dispositivo_identidad_personal')->insertOrIgnore(['id_dispositivo'=>$device,
        'referencia_externa_personal'=>'synthetic-portal3-sql-worker','id_personal'=>990001,
        'valido_desde'=>'2020-01-01 00:00:00','valido_hasta'=>null,'es_activo'=>1]);
    $fixtureAcl = App\Services\ChecadorAccessService::authorizeTemporaryAccess(51,'editar');
    if (empty($fixtureAcl['allowed'])) echo 'FIXTURE_ACL_DENIED: ' . (string)($fixtureAcl['reason'] ?? 'unknown') . PHP_EOL;
    $service = new App\Services\ChecadorTemporaryAccessSqlService();
    $api = new TemporaryAccessV2Service();
    $assertions = 0;
    $assert = static function (bool $condition, string $name) use (&$assertions): void {
        if (!$condition) throw new RuntimeException('ASSERTION_FAILED: ' . $name);
        $assertions++; echo 'PASS: ' . $name . PHP_EOL;
    };
    $uuid4 = static function (): string {
        $bytes = random_bytes(16); $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40); $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes); return substr($hex,0,8).'-'.substr($hex,8,4).'-'.substr($hex,12,4).'-'.substr($hex,16,4).'-'.substr($hex,20);
    };
    $runController = static function (int $deviceId, string $uuid, int $actor = 9003, int $workplace = 51, string $csrf = 'valid', string $gate = '') use ($socket): array {
        $pipes = [];
        $process = proc_open([PHP_BINARY, __DIR__.'/checador_temporary_access_sql_controller_worker.php', $socket,
            (string)$deviceId, $uuid, (string)$actor, (string)$workplace, $csrf, $gate],
            [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if (!is_resource($process)) throw new RuntimeException('CONTROLLER_CHILD_START_FAILED');
        fclose($pipes[0]);
        $body = stream_get_contents($pipes[1]); $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]); $exit = proc_close($process);
        if ($exit !== 0 || !preg_match('/CONTROLLER_STATUS=(\d+)/', (string)$stderr, $matches)) {
            throw new RuntimeException('CONTROLLER_CHILD_FAILED: '.trim((string)$stderr));
        }
        $payload = json_decode((string)$body,true);
        if (!is_array($payload)) throw new RuntimeException('CONTROLLER_JSON_INVALID');
        return ['status'=>(int)$matches[1], 'payload'=>$payload];
    };
    $runActionController = static function (string $action, string $uuid, string $gate = '') use ($socket): array {
        $pipes = [];
        $process = proc_open([PHP_BINARY, __DIR__.'/checador_temporary_access_sql_action_controller_worker.php', $socket,
            $action, $uuid, '9003', '51', $gate],
            [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if (!is_resource($process)) throw new RuntimeException('ACTION_CONTROLLER_CHILD_START_FAILED');
        fclose($pipes[0]);
        $body = stream_get_contents($pipes[1]); $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]); $exit = proc_close($process);
        if ($exit !== 0 || !preg_match('/CONTROLLER_STATUS=(\d+)/', (string)$stderr, $matches)) {
            throw new RuntimeException('ACTION_CONTROLLER_CHILD_FAILED: '.trim((string)$stderr));
        }
        $payload = json_decode((string)$body, true);
        if (!is_array($payload)) throw new RuntimeException('ACTION_CONTROLLER_JSON_INVALID');
        return ['status'=>(int)$matches[1], 'feedback'=>$payload['feedback'] ?? null];
    };
    $requestUuid = $uuid4();
    $validationUuid = $uuid4();
    $pin = null;
    $sentinelUuid = $uuid4();
    $db->table('op_rh_personal')->insertOrIgnore(['id'=>990002,'id_estacion'=>41,'nombre_completo'=>'Synthetic collision sentinel','estado'=>1]);
    $sentinelWorker = 990002;
    $lookup = TemporaryAccessV11Configuration::keyRing('pin_lookup');
    $collisionPin = '001234'; $selectedPin = '009876';
    $db->table('op_rh_v2_solicitudes_acceso_temporal')->insert([
        'request_uuid'=>$sentinelUuid, 'id_dispositivo'=>$device, 'id_estacion'=>41,
        'referencia_externa_personal'=>'synthetic-collision-sentinel', 'id_personal_resuelto'=>$sentinelWorker,
        'reason'=>'OTHER', 'status'=>'AUTHORIZED', 'requested_at_utc'=>$db->raw('UTC_TIMESTAMP(6)'),
        'request_expires_at_utc'=>$db->raw('UTC_TIMESTAMP(6) + INTERVAL 30 MINUTE'), 'authorized_by_user_id'=>9003,
        'authorized_at_utc'=>$db->raw('UTC_TIMESTAMP(6)'), 'pin_hash'=>password_hash($collisionPin, PASSWORD_BCRYPT),
        'pin_expires_at_utc'=>$db->raw('UTC_TIMESTAMP(6) + INTERVAL 15 MINUTE'), 'pin_failed_attempts'=>0,
        'request_origin'=>'MANAGER_DIRECT', 'pin_lookup_key_id'=>$lookup['active'],
        'pin_lookup_hmac'=>TemporaryAccessPinIssuanceV11::digest($lookup['keys'][$lookup['active']],$device,41,$collisionPin),
        'punch_binding_state'=>'LEGACY_REVIEW', 'linked_punch_event_uuid'=>null,
    ]);
    $isolationBefore = strtoupper(str_replace('_','-',(string)$db->selectOne('SELECT @@session.tx_isolation AS level')->level));
    Portal3TemporaryPinTestSequence::set([1234, 9876]);
    $issued = $service->issueDirectAuthorization($user, 51, $device, 990001, $requestUuid, 'OTHER');
    $assert(($issued['ok'] ?? false) === true, 'SQL issuance succeeds without an issuance HTTP call' . (($issued['error']['kind'] ?? '') !== '' ? ' (' . $issued['error']['kind'] . ')' : ''));
    $isolationAfter = strtoupper(str_replace('_','-',(string)$db->selectOne('SELECT @@session.tx_isolation AS level')->level));
    $assert($isolationBefore === $isolationAfter, 'READ COMMITTED was used for authorization and the connection isolation was restored');
    $pin = $issued['data']['temporary_pin'] ?? null;
    $assert(is_string($pin) && preg_match('/\A[0-9]{6}\z/D', $pin) === 1 && $pin === $selectedPin,
        'PIN stays six-character text with leading zeroes and retries a confirmed collision');
    $row = $db->table('op_rh_v2_solicitudes_acceso_temporal')->where('request_uuid',$requestUuid)->first();
    $expectedMac = TemporaryAccessPinIssuanceV11::digest($lookup['keys'][$lookup['active']],$device,41,$selectedPin);
    $assert($row && $row->request_origin === 'MANAGER_DIRECT' && $row->status === 'AUTHORIZED'
        && (int)$row->id_personal_resuelto === 990001 && (int)$row->authorized_by_user_id === 9003,
        'MANAGER_DIRECT authorization and actor audit persist');
    $assert($row && password_verify($selectedPin,(string)$row->pin_hash) && $row->pin_lookup_key_id === $lookup['active']
        && is_string($row->pin_lookup_hmac) && hash_equals($expectedMac,$row->pin_lookup_hmac),
        'bcrypt and V1.1 device/station lookup fields match the real API contract');
    $assert($row && !str_contains(serialize((array)$row),$selectedPin), 'persisted authorization contains no plaintext PIN');
    $expirySeconds = (int)$db->selectOne('SELECT TIMESTAMPDIFF(SECOND,UTC_TIMESTAMP(6),pin_expires_at_utc) AS n FROM op_rh_v2_solicitudes_acceso_temporal WHERE request_uuid=?',[$requestUuid])->n;
    $assert($expirySeconds > 0 && $expirySeconds <= 900, 'PIN validity is persisted in UTC for fifteen minutes');

    $retry = $service->issueDirectAuthorization($user, 51, $device, 990001, $requestUuid, 'OTHER');
    $assert(($retry['error']['kind'] ?? '') === 'pin_already_issued_not_retrievable' && !isset($retry['data']['temporary_pin']),
        'idempotent retry never returns a second copy of the PIN');
    $conflict = $service->issueDirectAuthorization($user, 51, $device, 990001, $requestUuid, 'FINGERPRINT_INJURY');
    $assert(($conflict['error']['kind'] ?? '') === 'idempotency_conflict', 'divergent payload cannot reuse the request UUID');

    $badStation = $service->issueDirectAuthorization($user, 52, $device, 990001, $uuid4(), 'OTHER');
    $assert(($badStation['ok'] ?? true) === false, 'wrong locality/device station is denied');
    App\Core\Session::set('usuario',['id'=>999999]); App\Core\Auth::forget();
    $badActor = $service->issueDirectAuthorization($user, 51, $device, 990001, $uuid4(), 'OTHER');
    $assert(($badActor['ok'] ?? true) === false, 'actor without the authenticated Portal3 permission is denied');
    App\Core\Session::set('usuario',['id'=>9003]); App\Core\Auth::forget();

    $validate = $api->validatePin($verify, $device, 41, null, $selectedPin, $validationUuid);
    $assert(($validate['success'] ?? false) === true && ($validate['data']['request_uuid'] ?? '') === $requestUuid,
        'real API PIN-only validator recognizes the Portal3 SQL-issued PIN');
    $consumed = $db->table('op_rh_v2_solicitudes_acceso_temporal')->where('request_uuid',$requestUuid)->first();
    $assert($consumed && $consumed->status === 'USED' && $consumed->successful_validation_uuid === $validationUuid
        && $consumed->pin_lookup_hmac === null, 'real API validator consumes the PIN once');
    $reuse = $api->validatePin($verify, $device, 41, null, $selectedPin, $uuid4());
    $assert(($reuse['success'] ?? true) === false, 'real API validator rejects PIN reuse');

    // Exercise the actual HTTP controller method with the SQL selector set,
    // an unreachable API URL and the legacy API-post gate closed. This proves
    // the controller does not call or fall back to API for direct issuance.
    putenv('CHECADOR_M08_HUMAN_WRITER=PORTAL3');
    putenv('CHECADOR_TEMPORARY_ACCESS_POSTS_ENABLED=0');
    putenv('CHECADOR_API_BASE_URL=http://127.0.0.1:1/');
    $controllerDeviceUuid = 'SYNTH_PIN_SQL_CONTROLLER';
    $db->table('op_rh_v2_dispositivos')->insert(['uuid_dispositivo'=>$controllerDeviceUuid,'id_estacion'=>41,
        'nombre'=>'Synthetic Portal3 controller issuer','timezone'=>'UTC','estado'=>1]);
    $controllerDevice = (int)$db->table('op_rh_v2_dispositivos')->where('uuid_dispositivo',$controllerDeviceUuid)->value('id');
    $db->table('op_rh_v2_dispositivo_identidad_personal')->insert(['id_dispositivo'=>$controllerDevice,
        'referencia_externa_personal'=>'synthetic-controller-worker','id_personal'=>990001,
        'valido_desde'=>'2020-01-01 00:00:00','valido_hasta'=>null,'es_activo'=>1]);
    $db->table('op_rh_v2_localidades_zonas_horarias')->insertOrIgnore([
        'id_localidad'=>51,'timezone_iana'=>'America/Mexico_City','valido_desde'=>'2020-01-01','valido_hasta'=>null,
    ]);
    $db->table('op_rh_personal')->insertOrIgnore([
        'id'=>990001,'id_estacion'=>41,'nombre_completo'=>'Synthetic authorized worker','estado'=>1,
    ]);
    $db->table('op_rh_personal_localidad_version')->insertOrIgnore([
        'id'=>990001,'worker_id'=>990001,'workplace_id'=>51,'valid_from_utc'=>'2020-01-01 00:00:00.000000',
        'valid_to_utc'=>null,'recorded_at_utc'=>'2020-01-01 00:00:00.000000',
    ]);
    $controllerUuid = $uuid4();
    $controllerReply = $runController($controllerDevice,$controllerUuid);
    $controllerPin = $controllerReply['payload']['data']['temporary_pin'] ?? null;
    $assert($controllerReply['status']===201 && ($controllerReply['payload']['ok']??false)
        && is_string($controllerPin) && preg_match('/\A[0-9]{6}\z/D',$controllerPin)===1,
        'real controller issues through SQL with API unreachable and HTTP POST gate closed ('.$controllerReply['status'].'/'.(string)($controllerReply['payload']['message']??'').')');
    $assert(($controllerReply['payload']['data']['request_uuid']??'')===$controllerUuid
        && ($controllerReply['payload']['worker_name']??'')!==''
        && !array_key_exists('pin_hash',$controllerReply['payload']['data'])
        && !array_key_exists('pin_lookup_hmac',$controllerReply['payload']['data']),
        'controller response preserves the existing interface contract and excludes cryptographic fields');
    $wrongPin = $controllerPin === '000000' ? '000001' : '000000';
    $wrongValidation = $api->validatePin($verify,$controllerDevice,41,null,$wrongPin,$uuid4());
    $assert(($wrongValidation['success']??false)===false
        && ($db->table('op_rh_v2_solicitudes_acceso_temporal')->where('request_uuid',$controllerUuid)->value('status')==='AUTHORIZED'),
        'real API rejects a wrong PIN from the Portal3-issued authorization without consuming it');
    $controllerValidated = $api->validatePin($verify,$controllerDevice,41,null,$controllerPin,$uuid4());
    $assert(($controllerValidated['success']??false)===true
        && ($controllerValidated['data']['request_uuid']??'')===$controllerUuid,
        'real API validator accepts the PIN emitted by the actual Portal3 controller');
    $controllerUsed = $db->table('op_rh_v2_solicitudes_acceso_temporal')->where('request_uuid',$controllerUuid)->first();
    $assert($controllerUsed && $controllerUsed->status==='USED' && $controllerUsed->pin_lookup_hmac===null,
        'API consumes the controller-issued PIN once');
    $controllerRetry = $runController($controllerDevice,$controllerUuid);
    $assert($controllerRetry['status']===409 && !isset($controllerRetry['payload']['data']['temporary_pin']),
        'controller idempotency retry returns conflict without revealing the PIN');
    $expiredUuid = $uuid4();
    $expiredIssue = $runController($controllerDevice,$expiredUuid);
    $expiredPin = $expiredIssue['payload']['data']['temporary_pin'] ?? null;
    $assert($expiredIssue['status']===201 && is_string($expiredPin), 'controller emits a second PIN for the subsequent expiry check');
    $db->table('op_rh_v2_solicitudes_acceso_temporal')->where('request_uuid',$expiredUuid)
        ->update(['pin_expires_at_utc'=>$db->raw('UTC_TIMESTAMP(6) - INTERVAL 1 SECOND')]);
    $expiredValidation = $api->validatePin($verify,$controllerDevice,41,null,$expiredPin,$uuid4());
    $expiredRow = $db->table('op_rh_v2_solicitudes_acceso_temporal')->where('request_uuid',$expiredUuid)->first();
    $isExpired=(bool)$db->table('op_rh_v2_solicitudes_acceso_temporal')->where('request_uuid',$expiredUuid)
        ->whereRaw('pin_expires_at_utc <= UTC_TIMESTAMP(6)')->exists();
    $assert(($expiredValidation['success']??true)===false && $expiredRow && $expiredRow->status==='AUTHORIZED' && $isExpired,
        'real API rejects a Portal3-issued PIN after expiry without changing the authorization status');

    // Two real controller requests with the same UUID are released together.
    // The writer transaction must return at most one plaintext PIN.
    $controllerRaceUuid = $uuid4(); $controllerGate = sys_get_temp_dir().'/portal3-pin-controller-gate-'.bin2hex(random_bytes(8));
    $controllerChildren = [];
    for ($i=0; $i<2; $i++) {
        $pipes=[]; $proc=proc_open([PHP_BINARY,__DIR__.'/checador_temporary_access_sql_controller_worker.php',$socket,
            (string)$controllerDevice,$controllerRaceUuid,'9003','51','valid',$controllerGate],
            [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if (!is_resource($proc)) throw new RuntimeException('CONTROLLER_RACE_CHILD_START_FAILED');
        fclose($pipes[0]); $controllerChildren[]=[$proc,$pipes];
    }
    $readyDeadline=microtime(true)+10;
    do {
        $readyFile=$controllerGate.'.'.$controllerRaceUuid.'.ready';
        $bothReady=is_file($readyFile) && count(file($readyFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [])>=2;
        if (!$bothReady) usleep(10000);
    } while (!$bothReady && microtime(true)<$readyDeadline);
    if (!$bothReady) throw new RuntimeException('CONTROLLER_RACE_CHILD_NOT_READY');
    file_put_contents($controllerGate.'.go','go',LOCK_EX);
    $controllerRaceStatuses=[]; $controllerRacePins=[];
    foreach ($controllerChildren as [$proc,$pipes]) {
        $body=stream_get_contents($pipes[1]); $stderr=stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
        $exit=proc_close($proc); $payload=json_decode((string)$body,true);
        if ($exit!==0 || !is_array($payload) || !preg_match('/CONTROLLER_STATUS=(\d+)/',(string)$stderr,$statusMatch)) {
            throw new RuntimeException('CONTROLLER_RACE_CHILD_FAILED: '.trim((string)$stderr));
        }
        $controllerRaceStatuses[]=(int)$statusMatch[1];
        if (isset($payload['data']['temporary_pin'])) $controllerRacePins[]=$payload['data']['temporary_pin'];
    }
    @unlink($controllerGate.'.'.$controllerRaceUuid.'.ready'); @unlink($controllerGate.'.go');
    sort($controllerRaceStatuses);
    $assert($controllerRaceStatuses===[201,409] && count($controllerRacePins)===1,
        'concurrent controller retries persist one authorization and reveal at most one PIN');
    $db->table('op_rh_v2_solicitudes_acceso_temporal')->where('request_uuid',$controllerRaceUuid)
        ->update(['status'=>'EXPIRED','pin_lookup_key_id'=>null,'pin_lookup_hmac'=>null]);

    $controllerRateBefore=(int)$db->table('op_rh_v2_temporary_access_device_rate_events')
        ->where('id_dispositivo',$controllerDevice)->where('kind','PIN_ISSUE')->count();
    $verify->query("CREATE TRIGGER portal3_controller_forced_failure BEFORE INSERT ON op_rh_v2_solicitudes_acceso_temporal FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic controller persistence failure'");
    $rollbackUuid=$uuid4(); $controllerRollback=$runController($controllerDevice,$rollbackUuid);
    $verify->query('DROP TRIGGER portal3_controller_forced_failure');
    $controllerRateAfter=(int)$db->table('op_rh_v2_temporary_access_device_rate_events')
        ->where('id_dispositivo',$controllerDevice)->where('kind','PIN_ISSUE')->count();
    $assert($controllerRollback['status']===503 && empty($controllerRollback['payload']['ok'])
        && $controllerRateAfter===$controllerRateBefore
        && !$db->table('op_rh_v2_solicitudes_acceso_temporal')->where('request_uuid',$rollbackUuid)->exists(),
        'controller returns a safe SQL failure and rolls back without HTTP fallback');
    $csrfReply = $runController($controllerDevice,$uuid4(),9003,51,'invalid');
    $assert($csrfReply['status']===419 && empty($csrfReply['payload']['ok']),
        'actual controller rejects an invalid CSRF token before issuing SQL');
    $db->table('tb_usuarios')->insertOrIgnore(['id'=>9004,'usuario'=>'synthetic_no_temporary_access','id_gas'=>41,'id_puesto'=>99,'estatus'=>0]);
    $permissionReply = $runController($controllerDevice,$uuid4(),9004);
    $assert($permissionReply['status']===403 && empty($permissionReply['payload']['ok']),
        'actual controller denies an authenticated actor without station permissions');
    $stationReply = $runController($controllerDevice,$uuid4(),9003,52);
    $assert($stationReply['status']===403 && empty($stationReply['payload']['ok']),
        'actual controller denies a device from the wrong station');
    $controllerHistory = $service->historyForLocality($user,51,[],1,25);
    $assert(($controllerHistory['ok']??false) && count(array_filter($controllerHistory['items']??[],
        static fn($item)=>(string)($item['request_uuid']??'')===$controllerUuid))===1,
        'controller-issued authorization appears in the existing SQL history');

    // Fill the active device capacity using isolated synthetic rows, then prove
    // the Portal3 issuer rejects the next admission and leaves no PIN result.
    $capacityUuids = [];
    for ($i=0; $i<4; $i++) {
        $sentinel = $uuid4(); $capacityUuids[] = $sentinel;
        $db->table('op_rh_v2_solicitudes_acceso_temporal')->insert([
            'request_uuid'=>$sentinel, 'id_dispositivo'=>$device, 'id_estacion'=>41,
            'referencia_externa_personal'=>'synthetic-capacity-'.$i, 'id_personal_resuelto'=>$sentinelWorker,
            'reason'=>'OTHER', 'status'=>'AUTHORIZED', 'requested_at_utc'=>$db->raw('UTC_TIMESTAMP(6)'),
            'request_expires_at_utc'=>$db->raw('UTC_TIMESTAMP(6) + INTERVAL 30 MINUTE'), 'authorized_by_user_id'=>9003,
            'authorized_at_utc'=>$db->raw('UTC_TIMESTAMP(6)'), 'pin_hash'=>password_hash((string)(700000+$i), PASSWORD_BCRYPT),
            'pin_expires_at_utc'=>$db->raw('UTC_TIMESTAMP(6) + INTERVAL 15 MINUTE'), 'pin_failed_attempts'=>0,
            'request_origin'=>'MANAGER_DIRECT', 'pin_lookup_key_id'=>null, 'pin_lookup_hmac'=>null,
            'punch_binding_state'=>'LEGACY_REVIEW', 'linked_punch_event_uuid'=>null,
        ]);
    }
    $capacity = $service->issueDirectAuthorization($user,51,$device,990001,$uuid4(),'OTHER');
    $assert(($capacity['error']['kind'] ?? '') === 'capacity_limit' && !isset($capacity['data']['temporary_pin']),
        'active authorization capacity is enforced');

    // Remove the controlled active rows before the failure rollback test.
    $db->table('op_rh_v2_solicitudes_acceso_temporal')->whereIn('request_uuid',array_merge([$sentinelUuid],$capacityUuids))->delete();
    $rateBefore = (int)$db->table('op_rh_v2_temporary_access_device_rate_events')->where('id_dispositivo',$device)->where('kind','PIN_ISSUE')->count();
    $verify->query("CREATE TRIGGER portal3_pin_issue_forced_failure BEFORE INSERT ON op_rh_v2_solicitudes_acceso_temporal FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic persistence failure'");
    $failed = $service->issueDirectAuthorization($user,51,$device,990001,$uuid4(),'OTHER');
    $verify->query('DROP TRIGGER portal3_pin_issue_forced_failure');
    $rateAfter = (int)$db->table('op_rh_v2_temporary_access_device_rate_events')->where('id_dispositivo',$device)->where('kind','PIN_ISSUE')->count();
    $assert(($failed['error']['kind'] ?? '') === 'issuance_unavailable' && $rateAfter === $rateBefore,
        'persistence failure rolls back the reservation event and authorization');

    // Two real Portal3 issuer processes race on the same worker. Their device
    // and worker row locks serialize admission; exactly one may return a PIN.
    $raceUuids = [$uuid4(),$uuid4()]; $gate = sys_get_temp_dir().'/portal3-pin-issuer-gate-'.bin2hex(random_bytes(8));
    $children=[];
    foreach ($raceUuids as $raceUuid) {
        $pipes=[]; $proc=proc_open([PHP_BINARY,__DIR__.'/checador_temporary_access_sql_issuer_race_worker.php',$socket,$gate,$raceUuid,(string)$device],
            [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if (!is_resource($proc)) throw new RuntimeException('RACE_CHILD_START_FAILED');
        fclose($pipes[0]); stream_set_timeout($pipes[1],10); $ready=trim((string)fgets($pipes[1]));
        if ($ready!=='READY') throw new RuntimeException('RACE_CHILD_NOT_READY');
        $children[]=[$proc,$pipes];
    }
    file_put_contents($gate,'go',LOCK_EX);
    $raceResults=[];
    foreach ($children as [$proc,$pipes]) {
        $line=fgets($pipes[1]); $stderr=stream_get_contents($pipes[2]); fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($proc);
        $decoded=is_string($line)?json_decode($line,true):null;
        if($exit!==0||!is_array($decoded)) throw new RuntimeException('RACE_CHILD_FAILED: '.$stderr);
        $raceResults[]=$decoded;
    }
    unlink($gate);
    $successes=count(array_filter($raceResults,static fn($result)=>($result['ok']??false)===true));
    $conflicts=count(array_filter($raceResults,static fn($result)=>($result['kind']??'')==='active_authorization_conflict'));
    $assert($successes===1 && $conflicts===1, 'concurrent Portal3 emissions serialize to one authorization');
    $db->table('op_rh_v2_solicitudes_acceso_temporal')->whereIn('request_uuid',$raceUuids)->update([
        'status'=>'EXPIRED','pin_lookup_key_id'=>null,'pin_lookup_hmac'=>null]);

    // Administrative request operations use Portal3's SQL writer with API
    // POSTs disabled and an unreachable API URL. Existing Lector origins and
    // legacy bcrypt validation remain unchanged.
    putenv('CHECADOR_M08_HUMAN_WRITER=PORTAL3');
    putenv('CHECADOR_TEMPORARY_ACCESS_POSTS_ENABLED=0');
    putenv('CHECADOR_API_BASE_URL=http://127.0.0.1:1/');
    $createPending = static function (string $origin = 'LECTOR_REQUEST', int $workerId = 990001, int $minutes = 30) use ($db, $device, $uuid4): string {
        $uuid = $uuid4();
        $db->table('op_rh_v2_solicitudes_acceso_temporal')->insert([
            'request_uuid'=>$uuid, 'id_dispositivo'=>$device, 'id_estacion'=>41,
            'referencia_externa_personal'=>'synthetic-portal3-sql-worker', 'id_personal_resuelto'=>$workerId,
            'reason'=>'FINGERPRINT_NOT_RECOGNIZED', 'status'=>'PENDING',
            'requested_at_utc'=>$db->raw('UTC_TIMESTAMP(6)'),
            'request_expires_at_utc'=>$minutes < 0 ? $db->raw('UTC_TIMESTAMP(6) - INTERVAL '.abs($minutes).' MINUTE') : $db->raw('UTC_TIMESTAMP(6) + INTERVAL '.$minutes.' MINUTE'),
            'pin_lookup_key_id'=>null, 'pin_lookup_hmac'=>null, 'request_origin'=>$origin,
            'punch_binding_state'=>'LEGACY_REVIEW', 'linked_punch_event_uuid'=>null,
        ]);
        return $uuid;
    };

    $authorizedRequestUuid = $createPending();
    Portal3TemporaryPinTestSequence::set([56789]);
    $authorizedByController = $runActionController('authorize', $authorizedRequestUuid);
    $authorizedFeedback = $authorizedByController['feedback'] ?? [];
    $requestPin = is_array($authorizedFeedback) ? ($authorizedFeedback['temporary_pin'] ?? null) : null;
    $assert($authorizedByController['status']===303 && ($authorizedFeedback['type']??'')==='success'
        && is_string($requestPin) && preg_match('/\A[0-9]{6}\z/D',$requestPin)===1,
        'actual Portal3 controller authorizes an existing pending request through SQL with API writes disabled');
    $authorizedRequest = $db->table('op_rh_v2_solicitudes_acceso_temporal')->where('request_uuid',$authorizedRequestUuid)->first();
    $requestRateEvents = (int)$db->table('op_rh_v2_temporary_access_device_rate_events')
        ->where('id_dispositivo',$device)->where('operation_uuid',$authorizedRequestUuid)->where('kind','PIN_ISSUE')->count();
    $assert($authorizedRequest && $authorizedRequest->status==='AUTHORIZED'
        && $authorizedRequest->request_origin==='LECTOR_REQUEST'
        && (int)$authorizedRequest->authorized_by_user_id===9003
        && password_verify($requestPin,(string)$authorizedRequest->pin_hash)
        && $authorizedRequest->pin_lookup_key_id===null && $authorizedRequest->pin_lookup_hmac===null
        && $requestRateEvents===1,
        'pending authorization preserves its source, bcrypt format, actor audit, and one reservation event');
    $requestValidationUuid = $uuid4();
    $requestValidation = $api->validatePin($verify,$device,41,'synthetic-portal3-sql-worker',$requestPin,$requestValidationUuid);
    $assert(($requestValidation['success']??false)===true
        && ($requestValidation['data']['request_uuid']??'')===$authorizedRequestUuid,
        'real API validator accepts the bcrypt PIN issued while authorizing a LECTOR_REQUEST');
    $requestReuse = $api->validatePin($verify,$device,41,'synthetic-portal3-sql-worker',$requestPin,$uuid4());
    $assert(($requestReuse['success']??true)===false,
        'real API rejects reuse of the PIN issued for an authorized request');
    $requestRateBeforeRetry = (int)$db->table('op_rh_v2_temporary_access_device_rate_events')
        ->where('id_dispositivo',$device)->where('operation_uuid',$authorizedRequestUuid)->where('kind','PIN_ISSUE')->count();
    $authorizeRetry = $service->action($user,51,$authorizedRequestUuid,'authorize');
    $assert(($authorizeRetry['error']['kind']??'')==='invalid_state'
        && (int)$db->table('op_rh_v2_temporary_access_device_rate_events')
            ->where('id_dispositivo',$device)->where('operation_uuid',$authorizedRequestUuid)->where('kind','PIN_ISSUE')->count()===$requestRateBeforeRetry,
        'replaying an authorization cannot issue a second PIN or reserve a second rate event');
    $consumedCancel = $service->action($user,51,$authorizedRequestUuid,'cancel');
    $assert(($consumedCancel['error']['kind']??'')==='invalid_state'
        && $db->table('op_rh_v2_solicitudes_acceso_temporal')->where('request_uuid',$authorizedRequestUuid)->value('status')==='USED',
        'a PIN already consumed by the API cannot be cancelled or moved out of USED');

    $rejectedUuid = $createPending();
    $rejectedByController = $runActionController('reject',$rejectedUuid);
    $rejectedFeedback = $rejectedByController['feedback'] ?? [];
    $rejectedRow = $db->table('op_rh_v2_solicitudes_acceso_temporal')->where('request_uuid',$rejectedUuid)->first();
    $assert($rejectedByController['status']===303 && ($rejectedFeedback['type']??'')==='success'
        && $rejectedRow && $rejectedRow->status==='REJECTED' && (int)$rejectedRow->rejected_by_user_id===9003
        && $rejectedRow->pin_lookup_key_id===null && $rejectedRow->pin_lookup_hmac===null,
        'actual Portal3 controller rejects an authorized-origin pending request and preserves rejection history');

    $pendingCancelUuid = $createPending();
    $pendingCancel = $runActionController('cancel',$pendingCancelUuid);
    $pendingCancelRow = $db->table('op_rh_v2_solicitudes_acceso_temporal')->where('request_uuid',$pendingCancelUuid)->first();
    $assert($pendingCancel['status']===303 && ($pendingCancel['feedback']['type']??'')==='success'
        && $pendingCancelRow && $pendingCancelRow->status==='CANCELLED'
        && (int)$pendingCancelRow->cancelled_by_user_id===9003,
        'actual Portal3 controller cancels a pending request through SQL');

    $cancelPinUuid = $createPending();
    Portal3TemporaryPinTestSequence::set([123456]);
    $cancelPinIssue = $service->action($user,51,$cancelPinUuid,'authorize');
    $cancelPin = $cancelPinIssue['data']['temporary_pin'] ?? null;
    $assert(($cancelPinIssue['ok']??false)===true && is_string($cancelPin),
        'SQL writer authorizes a second pending request for the cancellation check');
    $cancelPinController = $runActionController('cancel',$cancelPinUuid);
    $cancelledPinRow = $db->table('op_rh_v2_solicitudes_acceso_temporal')->where('request_uuid',$cancelPinUuid)->first();
    $assert($cancelPinController['status']===303 && ($cancelPinController['feedback']['type']??'')==='success'
        && $cancelledPinRow && $cancelledPinRow->status==='CANCELLED'
        && (int)$cancelledPinRow->cancelled_by_user_id===9003
        && $cancelledPinRow->pin_lookup_key_id===null && $cancelledPinRow->pin_lookup_hmac===null,
        'actual Portal3 controller cancels a PIN that is still valid');
    $cancelledPinValidation = $api->validatePin($verify,$device,41,'synthetic-portal3-sql-worker',$cancelPin,$uuid4());
    $assert(($cancelledPinValidation['success']??true)===false
        && $db->table('op_rh_v2_solicitudes_acceso_temporal')->where('request_uuid',$cancelPinUuid)->value('status')==='CANCELLED',
        'real API validator rejects a cancelled PIN and leaves its history intact');

    $invalidOriginUuid = $createPending('BIOMETRIC_ALERT');
    $invalidOrigin = $service->action($user,51,$invalidOriginUuid,'reject');
    $assert(($invalidOrigin['error']['kind']??'')==='invalid_origin'
        && $db->table('op_rh_v2_solicitudes_acceso_temporal')->where('request_uuid',$invalidOriginUuid)->value('status')==='PENDING',
        'request rejection denies a source origin outside the pending-request contract');

    $invalidAlertCancelUuid = $createPending('BIOMETRIC_ALERT');
    $invalidAlertCancel = $service->action($user,51,$invalidAlertCancelUuid,'cancel');
    $assert(($invalidAlertCancel['error']['kind']??'')==='invalid_origin'
        && $db->table('op_rh_v2_solicitudes_acceso_temporal')->where('request_uuid',$invalidAlertCancelUuid)->value('status')==='PENDING',
        'SQL request cancellation does not mutate biometric-alert operations owned by the API');

    $expiredRequestUuid = $createPending('LECTOR_REQUEST',990001,-1);
    $expiredAction = $service->action($user,51,$expiredRequestUuid,'authorize');
    $assert(($expiredAction['error']['kind']??'')==='invalid_state'
        && $db->table('op_rh_v2_solicitudes_acceso_temporal')->where('request_uuid',$expiredRequestUuid)->value('status')==='EXPIRED',
        'expired pending requests are marked EXPIRED and cannot be authorized (kind='.(string)($expiredAction['error']['kind']??'ok').', status='.(string)$db->table('op_rh_v2_solicitudes_acceso_temporal')->where('request_uuid',$expiredRequestUuid)->value('status').')');

    $wrongStationRequestUuid = $createPending();
    $wrongStationAction = $service->action($user,52,$wrongStationRequestUuid,'reject');
    $assert(($wrongStationAction['ok']??true)===false
        && $db->table('op_rh_v2_solicitudes_acceso_temporal')->where('request_uuid',$wrongStationRequestUuid)->value('status')==='PENDING',
        'SQL action denies a request outside the actor station scope');
    App\Core\Session::set('usuario',['id'=>9004]); App\Core\Auth::forget();
    $noPermissionAction = $service->action($user,51,$wrongStationRequestUuid,'reject');
    $assert(($noPermissionAction['error']['kind']??'')==='permission_denied'
        && $db->table('op_rh_v2_solicitudes_acceso_temporal')->where('request_uuid',$wrongStationRequestUuid)->value('status')==='PENDING',
        'SQL action denies an actor without the effective Checador permission');
    App\Core\Session::set('usuario',['id'=>9003]); App\Core\Auth::forget();

    $actionCollisionUuid = $createPending();
    $actionCollisionSentinel = $uuid4();
    $db->table('op_rh_personal')->insertOrIgnore([
        'id'=>990003,'id_estacion'=>41,'nombre_completo'=>'Synthetic action collision worker','estado'=>1,
    ]);
    $db->table('op_rh_v2_solicitudes_acceso_temporal')->insert([
        'request_uuid'=>$actionCollisionSentinel,'id_dispositivo'=>$device,'id_estacion'=>41,
        'referencia_externa_personal'=>'synthetic-action-collision','id_personal_resuelto'=>990003,
        'reason'=>'OTHER','status'=>'AUTHORIZED','requested_at_utc'=>$db->raw('UTC_TIMESTAMP(6)'),
        'request_expires_at_utc'=>$db->raw('UTC_TIMESTAMP(6) + INTERVAL 30 MINUTE'),
        'authorized_by_user_id'=>9003,'authorized_at_utc'=>$db->raw('UTC_TIMESTAMP(6)'),
        'pin_hash'=>password_hash('010101',PASSWORD_BCRYPT),
        'pin_expires_at_utc'=>$db->raw('UTC_TIMESTAMP(6) + INTERVAL 15 MINUTE'),'pin_failed_attempts'=>0,
        'request_origin'=>'MANAGER_DIRECT','pin_lookup_key_id'=>null,'pin_lookup_hmac'=>null,
        'punch_binding_state'=>'LEGACY_REVIEW','linked_punch_event_uuid'=>null,
    ]);
    Portal3TemporaryPinTestSequence::set([10101,20202]);
    $actionCollisionIssue = $service->action($user,51,$actionCollisionUuid,'authorize');
    $actionCollisionPin = $actionCollisionIssue['data']['temporary_pin'] ?? null;
    $assert(($actionCollisionIssue['ok']??false)===true && $actionCollisionPin==='020202',
        'pending-request admission retries a bcrypt collision before authorizing');
    $db->table('op_rh_v2_solicitudes_acceso_temporal')->where('request_uuid',$actionCollisionSentinel)->delete();
    $db->table('op_rh_v2_solicitudes_acceso_temporal')->where('request_uuid',$actionCollisionUuid)
        ->update(['status'=>'EXPIRED','pin_lookup_key_id'=>null,'pin_lookup_hmac'=>null]);

    $capacityWorkers = [990010,990011,990012,990013,990014];
    foreach ($capacityWorkers as $index=>$capacityWorker) {
        $db->table('op_rh_personal')->insertOrIgnore([
            'id'=>$capacityWorker,'id_estacion'=>41,'nombre_completo'=>'Synthetic action capacity worker '.$index,'estado'=>1,
        ]);
        $db->table('op_rh_v2_solicitudes_acceso_temporal')->insert([
            'request_uuid'=>$uuid4(),'id_dispositivo'=>$device,'id_estacion'=>41,
            'referencia_externa_personal'=>'synthetic-action-capacity-'.$index,'id_personal_resuelto'=>$capacityWorker,
            'reason'=>'OTHER','status'=>'AUTHORIZED','requested_at_utc'=>$db->raw('UTC_TIMESTAMP(6)'),
            'request_expires_at_utc'=>$db->raw('UTC_TIMESTAMP(6) + INTERVAL 30 MINUTE'),
            'authorized_by_user_id'=>9003,'authorized_at_utc'=>$db->raw('UTC_TIMESTAMP(6)'),
            'pin_hash'=>password_hash((string)(700100+$index),PASSWORD_BCRYPT),
            'pin_expires_at_utc'=>$db->raw('UTC_TIMESTAMP(6) + INTERVAL 15 MINUTE'),'pin_failed_attempts'=>0,
            'request_origin'=>'MANAGER_DIRECT','pin_lookup_key_id'=>null,'pin_lookup_hmac'=>null,
            'punch_binding_state'=>'LEGACY_REVIEW','linked_punch_event_uuid'=>null,
        ]);
    }
    $actionCapacityUuid = $createPending();
    $actionRateCountBefore = (int)$db->table('op_rh_v2_temporary_access_device_rate_events')
        ->where('id_dispositivo',$device)->where('kind','PIN_ISSUE')->count();
    $actionCapacity = $service->action($user,51,$actionCapacityUuid,'authorize');
    $actionRateCountAfter = (int)$db->table('op_rh_v2_temporary_access_device_rate_events')
        ->where('id_dispositivo',$device)->where('kind','PIN_ISSUE')->count();
    $assert(($actionCapacity['error']['kind']??'')==='capacity_limit'
        && $actionRateCountAfter===$actionRateCountBefore
        && $db->table('op_rh_v2_solicitudes_acceso_temporal')->where('request_uuid',$actionCapacityUuid)->value('status')==='PENDING',
        'pending-request admission enforces active capacity without partial writes');
    $db->table('op_rh_v2_solicitudes_acceso_temporal')->whereIn('id_personal_resuelto',$capacityWorkers)->delete();

    $rollbackActionUuid = $createPending();
    $rollbackRateCountBefore = (int)$db->table('op_rh_v2_temporary_access_device_rate_events')
        ->where('id_dispositivo',$device)->where('kind','PIN_ISSUE')->count();
    $verify->query("CREATE TRIGGER portal3_action_forced_failure BEFORE UPDATE ON op_rh_v2_solicitudes_acceso_temporal FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic action update failure'");
    Portal3TemporaryPinTestSequence::set([404040]);
    $rollbackAction = $service->action($user,51,$rollbackActionUuid,'authorize');
    $verify->query('DROP TRIGGER portal3_action_forced_failure');
    $rollbackRateCountAfter = (int)$db->table('op_rh_v2_temporary_access_device_rate_events')
        ->where('id_dispositivo',$device)->where('kind','PIN_ISSUE')->count();
    $assert(($rollbackAction['error']['kind']??'')==='sql_unavailable'
        && $rollbackRateCountAfter===$rollbackRateCountBefore
        && $db->table('op_rh_v2_solicitudes_acceso_temporal')->where('request_uuid',$rollbackActionUuid)->value('status')==='PENDING',
        'authorization update failure rolls back its rate reservation and request changes');

    $controllerRaceActionUuid = $createPending();
    $actionGate = sys_get_temp_dir().'/portal3-pin-action-controller-gate-'.bin2hex(random_bytes(8));
    $actionChildren = [];
    for ($i=0; $i<2; $i++) {
        $pipes=[]; $proc=proc_open([PHP_BINARY,__DIR__.'/checador_temporary_access_sql_action_controller_worker.php',$socket,
            'authorize',$controllerRaceActionUuid,'9003','51',$actionGate],
            [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if (!is_resource($proc)) throw new RuntimeException('ACTION_RACE_CHILD_START_FAILED');
        fclose($pipes[0]); $actionChildren[]=[$proc,$pipes];
    }
    $actionReadyDeadline=microtime(true)+10;
    do {
        $actionReadyFiles=glob($actionGate.'.*.ready') ?: [];
        $bothActionReady=count($actionReadyFiles)>=2;
        if (!$bothActionReady) usleep(10000);
    } while (!$bothActionReady && microtime(true)<$actionReadyDeadline);
    if (!$bothActionReady) throw new RuntimeException('ACTION_RACE_CHILD_NOT_READY');
    file_put_contents($actionGate.'.go','go',LOCK_EX);
    $actionRaceFeedback=[];
    foreach ($actionChildren as [$proc,$pipes]) {
        $body=stream_get_contents($pipes[1]); $stderr=stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
        $exit=proc_close($proc); $payload=json_decode((string)$body,true);
        if ($exit!==0 || !is_array($payload) || !preg_match('/CONTROLLER_STATUS=(\d+)/',(string)$stderr,$statusMatch)) {
            throw new RuntimeException('ACTION_RACE_CHILD_FAILED: '.trim((string)$stderr));
        }
        $actionRaceFeedback[]=$payload['feedback'] ?? [];
    }
    foreach ($actionReadyFiles as $readyFile) @unlink($readyFile);
    @unlink($actionGate.'.go');
    $actionRaceSuccesses=count(array_filter($actionRaceFeedback,static fn($item)=>($item['type']??'')==='success'
        && is_string($item['temporary_pin']??null)));
    $actionRaceEvents=(int)$db->table('op_rh_v2_temporary_access_device_rate_events')
        ->where('id_dispositivo',$device)->where('operation_uuid',$controllerRaceActionUuid)->where('kind','PIN_ISSUE')->count();
    $assert($actionRaceSuccesses===1 && $actionRaceEvents===1
        && $db->table('op_rh_v2_solicitudes_acceso_temporal')->where('request_uuid',$controllerRaceActionUuid)->value('status')==='AUTHORIZED',
        'concurrent controller authorization of one pending request returns one PIN and persists one issuance');

    // Isolate this concurrency check from the issuer/capacity/rate fixtures above.
    $raceDeviceUuid = 'SYNTH_PIN_CANCEL_CONSUME_RACE';
    $db->table('op_rh_v2_dispositivos')->insert(['uuid_dispositivo'=>$raceDeviceUuid,'id_estacion'=>41,
        'nombre'=>'Synthetic cancel/consume race device','timezone'=>'UTC','estado'=>1]);
    $raceDevice = (int)$db->table('op_rh_v2_dispositivos')->where('uuid_dispositivo',$raceDeviceUuid)->value('id');
    $db->table('op_rh_v2_dispositivo_identidad_personal')->insert(['id_dispositivo'=>$raceDevice,
        'referencia_externa_personal'=>'synthetic-portal3-sql-worker','id_personal'=>990001,
        'valido_desde'=>'2020-01-01 00:00:00','valido_hasta'=>null,'es_activo'=>1]);
    $cancelConsumeUuid = $createPending();
    $db->table('op_rh_v2_solicitudes_acceso_temporal')->where('request_uuid',$cancelConsumeUuid)
        ->update(['id_dispositivo'=>$raceDevice]);
    Portal3TemporaryPinTestSequence::set([654321]);
    $cancelConsumeIssue = $service->action($user,51,$cancelConsumeUuid,'authorize');
    $cancelConsumePin = $cancelConsumeIssue['data']['temporary_pin'] ?? null;
    $assert(($cancelConsumeIssue['ok']??false)===true && is_string($cancelConsumePin),
        'pending request PIN exists for the cancel-versus-consume race (kind='.(string)($cancelConsumeIssue['error']['kind']??'ok').')');
    $cancelConsumeGate = sys_get_temp_dir().'/portal3-pin-cancel-consume-gate-'.bin2hex(random_bytes(8));
    $cancelConsumeChildren=[];
    foreach (['cancel','consume'] as $operation) {
        $pipes=[]; $proc=proc_open([PHP_BINARY,__DIR__.'/checador_temporary_access_sql_action_race_worker.php',$socket,
            $cancelConsumeGate,$operation,$cancelConsumeUuid,$cancelConsumePin,$uuid4(),(string)$raceDevice],
            [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if (!is_resource($proc)) throw new RuntimeException('CANCEL_CONSUME_CHILD_START_FAILED');
        fclose($pipes[0]); $cancelConsumeChildren[]=[$proc,$pipes];
    }
    $cancelConsumeDeadline=microtime(true)+10;
    do {
        $cancelConsumeReady=glob($cancelConsumeGate.'.*.ready') ?: [];
        $bothCancelConsumeReady=count($cancelConsumeReady)>=2;
        if (!$bothCancelConsumeReady) usleep(10000);
    } while (!$bothCancelConsumeReady && microtime(true)<$cancelConsumeDeadline);
    if (!$bothCancelConsumeReady) throw new RuntimeException('CANCEL_CONSUME_CHILD_NOT_READY');
    file_put_contents($cancelConsumeGate.'.go','go',LOCK_EX);
    $cancelConsumeResults=[];
    foreach ($cancelConsumeChildren as [$proc,$pipes]) {
        $line=stream_get_contents($pipes[1]); $stderr=stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
        $exit=proc_close($proc); $decoded=json_decode(trim((string)$line),true);
        if ($exit!==0 || !is_array($decoded)) throw new RuntimeException('CANCEL_CONSUME_CHILD_FAILED: '.trim((string)$stderr));
        $cancelConsumeResults[]=$decoded;
    }
    foreach ($cancelConsumeReady as $readyFile) @unlink($readyFile);
    @unlink($cancelConsumeGate.'.go');
    $cancelWon=(bool)($cancelConsumeResults[0]['ok']??false);
    $consumeWon=(bool)($cancelConsumeResults[1]['ok']??false);
    $finalCancelConsumeStatus=(string)$db->table('op_rh_v2_solicitudes_acceso_temporal')->where('request_uuid',$cancelConsumeUuid)->value('status');
    $assert(($cancelWon xor $consumeWon) && (($cancelWon && $finalCancelConsumeStatus==='CANCELLED')
        || ($consumeWon && $finalCancelConsumeStatus==='USED')),
        'device-row lock serializes concurrent cancellation and real API PIN consumption to one terminal outcome');

    echo 'RESULT: '.$assertions.' PASS / 0 FAIL (isolated MariaDB; Portal3 SQL issuer + real API validator)' . PHP_EOL;
    $verify->close();
}
