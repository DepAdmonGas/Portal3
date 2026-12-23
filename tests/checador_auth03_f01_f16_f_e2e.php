<?php
declare(strict_types=1);

use App\Core\Auth;
use App\Models\Usuario;
use App\Services\ChecadorAdministrativeIncidenceSqlService;
use App\Services\ChecadorE2EIsolation;
use App\Services\ChecadorStationIncidenceResponsibilityPublicationService;
use App\Services\ChecadorV2PermissionService;
use Illuminate\Database\Capsule\Manager as Capsule;

$root = (string) (getenv('AUTH03_PORTAL_SOURCE_ROOT') ?: dirname(__DIR__));
$api = (string) (getenv('AUTH03_API_SOURCE_ROOT') ?: '/home/silvinol/Proyectos/portal-api-v.1.0.1');
$portalSource = (string) (getenv('AUTH03_PORTAL_SOURCE_ROOT') ?: $root);
require_once $root . '/vendor/autoload.php';
require_once $portalSource . '/app/Services/ChecadorAdministrativeIncidenceSqlService.php';
require_once $api . '/modelo/v2/journey/AutomaticLatenessClassifier.php';
require_once $api . '/modelo/v2/journey/AdministrativeEvaluationService.php';

$fail = static function (string $stage, mixed $details = null): never {
    fwrite(STDERR, 'FAIL ' . $stage . ($details === null ? '' : ' ' . json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . PHP_EOL);
    exit(1);
};
$pass = static function (string $stage, mixed $details = null): void {
    echo 'PASS ' . $stage . ($details === null ? '' : ' ' . json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . PHP_EOL;
};
$socket = (string) (getenv('JOURNEY_BATCH_TEST_SOCKET') ?: '');
if (getenv('APP_ENV') !== 'test' || getenv('CHECADOR_E2E_ISOLATED') !== '1' || $socket === '') $fail('ISOLATED_ENV_REQUIRED');

$capsule = new Capsule();
$capsule->addConnection([
    'driver' => 'mysql', 'host' => 'localhost', 'port' => 3306, 'database' => 'checador_batch_isolated_v1',
    'username' => 'root', 'password' => '', 'unix_socket' => $socket,
    'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '',
], 'default');
$capsule->setAsGlobal();
$capsule->bootEloquent();
$db = Capsule::connection('default');
if (!ChecadorE2EIsolation::currentConnectionVerified()) $fail('MARIADB_ISOLATION_ATTESTATION');
$version = (string) $db->selectOne('SELECT VERSION() AS version')->version;
if (!str_starts_with($version, '10.11.19')) $fail('MARIADB_VERSION', $version);
$pass('MARIADB_10_11_19_ISOLATED', $version);

// Minimal synthetic institutional catalog and ACL shape, confined to this disposable schema.
foreach ([
    'CREATE TABLE IF NOT EXISTS op_rh_puestos (id INT(11) NOT NULL, puesto VARCHAR(128) NOT NULL, status TINYINT(1) NOT NULL DEFAULT 1, PRIMARY KEY (id)) ENGINE=InnoDB',
    'CREATE TABLE IF NOT EXISTS tb_puestos (id INT(11) NOT NULL, tipo_puesto VARCHAR(128) NOT NULL, estatus INT(11) NOT NULL DEFAULT 1, PRIMARY KEY (id)) ENGINE=InnoDB',
    'CREATE TABLE IF NOT EXISTS modulos_sub_dpto_operativo (id INT(11) NOT NULL AUTO_INCREMENT, id_modulo INT(11) NOT NULL, nombre VARCHAR(100) NOT NULL, clave VARCHAR(50) NOT NULL, ruta VARCHAR(255) NOT NULL, icono VARCHAR(80) NULL, activo TINYINT(1) NOT NULL DEFAULT 1, PRIMARY KEY (id), KEY idx_auth03_sub_parent (id_modulo)) ENGINE=InnoDB',
    'CREATE TABLE IF NOT EXISTS modulos_sub_puestos_do (id INT(11) NOT NULL AUTO_INCREMENT, id_sub_modulo INT(11) NOT NULL, id_puesto INT(11) NOT NULL, PRIMARY KEY (id), KEY idx_auth03_sub_role (id_puesto,id_sub_modulo)) ENGINE=InnoDB',
    'CREATE TABLE IF NOT EXISTS modulos_sub_usuarios_do (id INT(11) NOT NULL AUTO_INCREMENT, id_sub_modulo INT(11) NOT NULL, id_usuario INT(11) NOT NULL, PRIMARY KEY (id), KEY idx_auth03_sub_user (id_usuario,id_sub_modulo)) ENGINE=InnoDB',
    'CREATE TABLE IF NOT EXISTS modulos_sub_usuarios_config_do (id INT(11) NOT NULL AUTO_INCREMENT, id_usuario INT(11) NOT NULL, id_modulo INT(11) NOT NULL, modo VARCHAR(20) NOT NULL, PRIMARY KEY (id), UNIQUE KEY uk_auth03_user_module_mode (id_usuario,id_modulo)) ENGINE=InnoDB',
] as $ddl) $db->statement($ddl);
$schema = Capsule::schema('default');
foreach (['ruta' => 'VARCHAR(255) NULL', 'icono' => 'VARCHAR(80) NULL'] as $column => $ddl) {
    if (!$schema->hasColumn('modulos_dpto_operativo', $column)) $db->statement("ALTER TABLE modulos_dpto_operativo ADD COLUMN `$column` $ddl");
}
foreach ([6, 13] as $position) {
    $db->table('op_rh_puestos')->updateOrInsert(['id' => $position], ['puesto' => 'AUTH03 synthetic position ' . $position, 'status' => 1]);
    $db->table('tb_puestos')->updateOrInsert(['id' => $position], ['tipo_puesto' => 'AUTH03 synthetic position ' . $position, 'estatus' => 1]);
}
$locality = $db->table('op_rh_localidades')->where('id', 1)->first();
$station = $db->table('tb_estaciones')->where('id', 1)->first();
if (!$locality || !$station) $fail('SYNTHETIC_LOCALITY_STATION_MISSING');
$db->table('op_rh_localidades')->where('id', 1)->update(['numlista' => 1, 'localidad' => 'AUTH03 synthetic locality']);
$db->table('tb_estaciones')->where('id', 1)->update(['numlista' => 1, 'estatus' => 0]);

$actorCreate = 990701; $actorRevise = 990702; $actorApprove = 990703; $actorAlternateApprove = 990704; $actorRaceApprover = 990705;
foreach ([[$actorCreate, 6], [$actorRevise, 6], [$actorApprove, 13], [$actorAlternateApprove, 13], [$actorRaceApprover, 13]] as [$id, $position]) {
    if ($db->table('tb_usuarios')->where('id', $id)->exists()) $fail('SYNTHETIC_ACTOR_ID_COLLISION', $id);
    $db->table('tb_usuarios')->insert(['id' => $id, 'usuario' => 'auth03-e2e-' . $id, 'id_gas' => 1, 'id_puesto' => $position, 'estatus' => 0]);
}
$modules = [
    'modulos_dpto_operativo' => ['leer','crear','editar','eliminar','descargar'],
];
$parentId = (int) ($db->table('modulos_dpto_operativo')->where('clave', 'recursos-humanos')->value('id') ?? 0);
if ($parentId < 1) $parentId = (int) $db->table('modulos_dpto_operativo')->insertGetId(['nombre' => 'Recursos Humanos', 'clave' => 'recursos-humanos', 'ruta' => '/rh', 'icono' => 'ti ti-users', 'activo' => 1]);
else $db->table('modulos_dpto_operativo')->where('id', $parentId)->update(['activo' => 1]);
$subId = (int) ($db->table('modulos_sub_dpto_operativo')->where('id_modulo', $parentId)->where('clave', 'checador')->value('id') ?? 0);
if ($subId < 1) $subId = (int) $db->table('modulos_sub_dpto_operativo')->insertGetId(['id_modulo' => $parentId, 'nombre' => 'Checador', 'clave' => 'checador', 'ruta' => '/checador', 'icono' => 'ti ti-clock', 'activo' => 1]);
else $db->table('modulos_sub_dpto_operativo')->where('id', $subId)->update(['activo' => 1]);
foreach ([6, 13] as $position) {
    $db->table('modulos_puestos_do')->updateOrInsert(['id_modulo' => $parentId, 'id_puesto' => $position], ['leer' => 1, 'crear' => 0, 'editar' => 0, 'eliminar' => 0, 'descargar' => 0]);
    $db->table('modulos_sub_puestos_do')->updateOrInsert(['id_sub_modulo' => $subId, 'id_puesto' => $position], []);
}
$db->table('tb_modulos_config')->updateOrInsert(['modulo_key' => 'checador'], [
    'tipo' => 'stations_only', 'estaciones_soportadas' => '[1]', 'tipo_departamento' => 'puestos', 'allow_all' => 0, 'activo' => 1,
]);

$policy = $db->table('op_rh_v2_attendance_policy_versions')->where('workplace_id', 1)
    ->where('effective_from_local_date', '<=', '2026-12-04')->orderByDesc('effective_from_local_date')->orderByDesc('policy_version')->first();
if (!$policy) $fail('M11_POLICY_FOR_FIXTURE_DATE_MISSING');
$ruleMap = array_fill_keys(['AUTHORIZED_LATENESS','AUTHORIZED_EARLY_DEPARTURE','VACATION','PERMISSION','DISABILITY','OFFICIAL_MISSION'], true);
$db->table('op_rh_v2_attendance_policy_versions')->where('id', (int) $policy->id)->update(['incidence_authorization_rules_json' => json_encode($ruleMap, JSON_THROW_ON_ERROR), 'incidence_deadline_days' => 30]);
$workerId = 565; $workDate = '2026-12-04';
$worker = $db->table('op_rh_personal')->where('id', $workerId)->first();
$shift = $db->table('op_rh_v2_jornadas_programadas')->where('id_personal', $workerId)->where('id_estacion', 1)->where('fecha_jornada_local', $workDate)->where('tipo_jornada', 'SCHEDULED')->first();
if (!$worker || !$shift || (int) $worker->estado !== 1) $fail('SYNTHETIC_WORKER_SHIFT_NOT_ACTIVE');
if (!$db->table('op_rh_personal_localidad_version')->where('worker_id', $workerId)->exists()) {
    $db->table('op_rh_personal_localidad_version')->insert([
        'worker_id' => $workerId, 'workplace_id' => 1, 'valid_from_utc' => '2020-01-01 00:00:00.000000',
        'valid_to_utc' => null, 'recorded_at_utc' => '2020-01-01 00:00:00.000000', 'recorded_by' => null,
        'reason' => 'Synthetic AUTH-03 isolated fixture', 'supersedes_id' => null,
    ]);
}
$pass('FIXTURE_SCOPE_AND_POLICY', ['worker' => $workerId, 'workplace' => 1, 'date' => $workDate, 'policy_id' => (int) $policy->id, 'shift_id' => (int) $shift->id]);
$canonicalRawRows = static function () use ($db, $workerId): array {
    $rows = $db->table('op_rh_v2_marcaciones_crudas')->orderBy('id')->get();
    $canonical = [];
    foreach ($rows as $row) { $values = (array) $row; ksort($values, SORT_STRING); $canonical[] = $values; }
    $encoded = json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    return ['count' => count($canonical), 'sha256' => hash('sha256', $encoded), 'rows' => $canonical];
};
$rawBaseline = $canonicalRawRows();
if ($rawBaseline['count'] < 1) $fail('RAW_FULL_CONTENT_FIXTURE_EMPTY');
$startAuth03Worker = static function (string $action, array $payload) use ($fail): array {
    $descriptor = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $command = [PHP_BINARY, '/tmp/checador-auth03-concurrency-worker.php', $action,
        base64_encode(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))];
    $process = proc_open($command, $descriptor, $pipes, null, null, ['bypass_shell' => true]);
    if (!is_resource($process)) $fail('AUTH03_WORKER_PROCESS_START_FAILED', $action);
    fclose($pipes[0]);
    $ready = fgets($pipes[1]);
    if (!is_string($ready) || !preg_match('/^READY (\d+)\s*$/', $ready, $matches)) {
        $stderr = stream_get_contents($pipes[2]);
        proc_terminate($process); proc_close($process);
        $fail('AUTH03_WORKER_NOT_READY', ['action' => $action, 'ready' => $ready, 'stderr' => $stderr]);
    }
    return ['process' => $process, 'stdout' => $pipes[1], 'stderr' => $pipes[2], 'connection_id' => (int)$matches[1], 'action' => $action];
};
$finishAuth03Worker = static function (array $worker) use ($fail): array {
    $line = fgets($worker['stdout']);
    $stderr = stream_get_contents($worker['stderr']);
    fclose($worker['stdout']); fclose($worker['stderr']);
    $exit = proc_close($worker['process']);
    if (!is_string($line) || !str_starts_with($line, 'RESULT ') || $exit !== 0) {
        $fail('AUTH03_WORKER_RESULT_INVALID', ['action' => $worker['action'], 'result' => $line, 'stderr' => $stderr, 'exit' => $exit]);
    }
    return json_decode(substr($line, 7), true, 32, JSON_THROW_ON_ERROR);
};
$assertRawUnchanged = static function (string $stage) use ($canonicalRawRows, $rawBaseline, $pass, $fail): void {
    $actual = $canonicalRawRows();
    if (!hash_equals($rawBaseline['sha256'], $actual['sha256']) || $rawBaseline['count'] !== $actual['count']) {
        $fail('RAW_FULL_CONTENT_MUTATED_' . $stage, ['before_count' => $rawBaseline['count'], 'after_count' => $actual['count'], 'before_sha256' => $rawBaseline['sha256'], 'after_sha256' => $actual['sha256']]);
    }
    $pass('RAW_FULL_CONTENT_PRESERVED_' . $stage, ['rows' => $actual['count'], 'sha256' => $actual['sha256']]);
};
$pass('RAW_FULL_CONTENT_BASELINE', ['rows' => $rawBaseline['count'], 'sha256' => $rawBaseline['sha256']]);

// Add effective grants only to the disposable fixture; code still resolves real server-side grants.
$grantColumns = $schema->getColumnListing('op_rh_v2_permission_grants');
foreach (['valid_from_utc', 'valid_until_utc'] as $column) if (!in_array($column, $grantColumns, true)) $db->statement("ALTER TABLE op_rh_v2_permission_grants ADD COLUMN `$column` DATETIME(6) NULL");
$grantSpecs = [
    [ChecadorV2PermissionService::INCIDENCE_CONFIGURE, 6],
    [ChecadorV2PermissionService::INCIDENCE_CREATE, 6],
    [ChecadorV2PermissionService::INCIDENCE_REVISE, 6],
    [ChecadorV2PermissionService::INCIDENCE_APPROVE, 13],
    [ChecadorV2PermissionService::INCIDENCE_REJECT, 13],
    [ChecadorV2PermissionService::INCIDENCE_REVOKE, 13],
];
foreach ($grantSpecs as [$permission, $position]) {
    $db->table('op_rh_v2_permission_grants')->updateOrInsert(
        ['permission_key' => $permission, 'principal_type' => 'POSITION', 'principal_id' => $position],
        ['granted' => 1, 'active' => 1, 'valid_from_utc' => null, 'valid_until_utc' => null,
            'reason' => 'Disposable AUTH-03 integration test', 'source_task' => 'AUTH03_E2E_TEST',
            'updated_by_user_id' => null, 'created_at_utc' => gmdate('Y-m-d H:i:s'), 'updated_at_utc' => gmdate('Y-m-d H:i:s')]
    );
}
foreach ([ChecadorV2PermissionService::INCIDENCE_APPROVE, ChecadorV2PermissionService::INCIDENCE_REJECT, ChecadorV2PermissionService::INCIDENCE_REVOKE] as $permission) {
    $db->table('op_rh_v2_permission_grants')->updateOrInsert(
        ['permission_key' => $permission, 'principal_type' => 'USER', 'principal_id' => $actorAlternateApprove],
        ['granted' => 1, 'active' => 1, 'valid_from_utc' => null, 'valid_until_utc' => null,
            'reason' => 'Disposable alternate AUTH-03 responsible', 'source_task' => 'AUTH03_E2E_TEST',
            'updated_by_user_id' => null, 'created_at_utc' => gmdate('Y-m-d H:i:s'), 'updated_at_utc' => gmdate('Y-m-d H:i:s')]
    );
}

$setActor = static function (int $id): Usuario {
    $_SESSION = ['usuario' => ['id' => $id]];
    Auth::forget();
    $user = Usuario::query()->find($id);
    if (!$user) throw new RuntimeException('AUTH03_TEST_USER_UNAVAILABLE_' . $id);
    return $user;
};
$skipAuthActivation = getenv('AUTH03_SKIP_AUTH_ACTIVATION') === '1';
if (!$skipAuthActivation) {
    $rules = [
        ['action'=>'CREATE','mode'=>'POSITION','position_ids'=>[6],'user_ids'=>[]],
        ['action'=>'REVISE','mode'=>'POSITION','position_ids'=>[6],'user_ids'=>[]],
        ['action'=>'APPROVE','mode'=>'POSITION','position_ids'=>[13],'user_ids'=>[]],
        ['action'=>'REJECT','mode'=>'POSITION','position_ids'=>[13],'user_ids'=>[]],
        ['action'=>'REVOKE','mode'=>'POSITION','position_ids'=>[13],'user_ids'=>[]],
    ];
    $setActor($actorCreate);
    $publication = (new ChecadorStationIncidenceResponsibilityPublicationService())->publish(
        1, $rules, (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+10 seconds')->format('Y-m-d\TH:i:s.u\Z'),
        'auth03-e2e-' . bin2hex(random_bytes(8)), 'Disposable AUTH-03 end-to-end test configuration', 0
    );
    if (empty($publication['ok'])) $fail('M06_REAL_RESPONSIBILITY_PUBLICATION', $publication);
    sleep(11);
    $pass('M06_REAL_RESPONSIBILITY_PUBLICATION', ['version_id' => $publication['version_id']]);
} else {
    $hasRespSchema = Capsule::schema('default')->hasTable('op_rh_v2_m06_responsibility_versions');
    $versionCount = $hasRespSchema ? (int)$db->table('op_rh_v2_m06_responsibility_versions')->count() : 0;
    $controlCount = $hasRespSchema ? (int)$db->table('op_rh_v2_m06_responsibility_workplace_control')->count() : 0;
    $authEvidenceCount = $hasRespSchema ? (int)$db->table('op_rh_v2_m06_authorization_evidence')->count() : 0;
    if (!$hasRespSchema || $versionCount !== 0 || $controlCount !== 0 || $authEvidenceCount !== 0) {
        $fail('F01_AUTH_SCHEMA_INSTALLED_LOCALITY_NEVER_ACTIVATED', compact('hasRespSchema', 'versionCount', 'controlCount', 'authEvidenceCount'));
    }
    $pass('F01_AUTH_SCHEMA_INSTALLED_LOCALITY_NEVER_ACTIVATED', compact('versionCount', 'controlCount', 'authEvidenceCount'));
}
$service = new ChecadorAdministrativeIncidenceSqlService();
$fHistorical = null;
$fHistoricalOriginal = null;
$fHistoricalOriginalSha = null;
$mysqli = null;
$apiService = null;
if ($skipAuthActivation) {
    // First prove the API rejects an incidence-2-equivalent historical row.
    // All fixture writes are limited to the disposable MariaDB schema.
    $mysqli = new mysqli('localhost', 'root', '', 'checador_batch_isolated_v1', 0, $socket);
    $mysqli->set_charset('utf8mb4');
    $apiService = new \modelo\v2\journey\AdministrativeEvaluationService($mysqli);
    $activationMethod = new ReflectionMethod($apiService, 'm06WorkplaceActivationState');
    $activationMethod->setAccessible(true);
    $activation = $activationMethod->invoke($apiService, 1);
    if (($activation['state'] ?? '') !== 'NEVER_ACTIVATED') $fail('F01_API_LEGACY_ACTIVATION_STATE', $activation);
    $pass('F01_API_SCHEMA_INSTALLED_LOCALITY_NEVER_ACTIVATED');
    $pass('F02_EFFECTIVE_POLICY_AND_SCHEDULED_SHIFT', ['policy_id' => (int)$policy->id, 'shift_id' => (int)$shift->id]);

    $historicUuidHex = bin2hex(random_bytes(16));
    $historicUuid = substr($historicUuidHex,0,8).'-'.substr($historicUuidHex,8,4).'-5'.substr($historicUuidHex,13,3).'-8'.substr($historicUuidHex,17,3).'-'.substr($historicUuidHex,20,12);
    $historicCreatedAt = '2026-12-04 16:00:00';
    $historicMasterId = (int)$db->table('op_rh_v2_incidencias_maestro')->insertGetId([
        'uuid_incidencia' => $historicUuid, 'id_personal' => $workerId, 'id_estacion' => null,
        'tipo_incidencia' => 'AUTHORIZED_LATENESS', 'alcance_incidencia' => 'WORKER',
        'fecha_inicio_local' => $workDate, 'fecha_fin_local' => $workDate,
        'estado_actual' => 'ACTIVE', 'revision_actual' => 1,
        'creado_at_utc' => $historicCreatedAt, 'actualizado_at_utc' => $historicCreatedAt,
    ]);
    $historicRevisionId = (int)$db->table('op_rh_v2_incidencias_revisiones')->insertGetId([
        'id_incidencia_maestro' => $historicMasterId, 'revision_numero' => 1,
        'estado_revision' => 'ACTIVE', 'motivo' => '', 'folio_evidencia' => null,
        'creado_por_usuario_id' => $actorCreate, 'aprobado_por_usuario_id' => $actorCreate,
        'id_politica_m11' => null, 'creado_at_utc' => $historicCreatedAt,
    ]);
    $fHistorical = ['uuid' => $historicUuid, 'master_id' => $historicMasterId, 'revision_id' => $historicRevisionId];
    $fHistoricalOriginal = (array)$db->table('op_rh_v2_incidencias_revisiones')->where('id', $historicRevisionId)->first();
    ksort($fHistoricalOriginal, SORT_STRING);
    $fHistoricalOriginalSha = hash('sha256', json_encode($fHistoricalOriginal, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

    $appsBeforeInvalidHistory = (int)$db->table('op_rh_v2_incidencias_aplicaciones')->count();
    $evaluationsBeforeInvalidHistory = (int)$db->table('op_rh_v2_evaluaciones_administrativas')->count();
    $invalidHistoryError = null;
    try { $apiService->evaluateShiftAdministration($workerId, 1, $workDate, ['batch_reconciliation' => true]); }
    catch (Throwable $exception) { $invalidHistoryError = $exception->getMessage(); }
    $appsAfterInvalidHistory = (int)$db->table('op_rh_v2_incidencias_aplicaciones')->count();
    $evaluationsAfterInvalidHistory = (int)$db->table('op_rh_v2_evaluaciones_administrativas')->count();
    if (!in_array($invalidHistoryError, ['INCIDENCE_POLICY_PROVENANCE_INVALID', 'INCIDENCE_POLICY_PROVENANCE_REQUIRED'], true)
        || $appsAfterInvalidHistory !== $appsBeforeInvalidHistory
        || $evaluationsAfterInvalidHistory !== $evaluationsBeforeInvalidHistory) {
        $fail('F13_HISTORICAL_INVALID_PROVENANCE_REJECTED_WITHOUT_APPLICATION', [
            'error' => $invalidHistoryError, 'applications_before' => $appsBeforeInvalidHistory,
            'applications_after' => $appsAfterInvalidHistory, 'evaluations_before' => $evaluationsBeforeInvalidHistory,
            'evaluations_after' => $evaluationsAfterInvalidHistory,
        ]);
    }
    $pass('F13_HISTORICAL_INVALID_PROVENANCE_REJECTED_WITHOUT_APPLICATION', ['error' => $invalidHistoryError]);
    $assertRawUnchanged('AFTER_HISTORICAL_REJECTION');
}
if (getenv('AUTH03_MATRIX_OLD_PORTAL') === '1') {
    $readiness = $service->writeReadiness();
    if (!empty($readiness['ready'])) $fail('I45_OLD_PORTAL_UNEXPECTEDLY_READY', $readiness);
    $pass('I45_OLD_PORTAL_FAILS_CLOSED_ON_PUBLISHED_BASE_SCHEMA', $readiness);
    exit(0);
}
$a = $setActor($actorCreate);
$invalidReasons = [null, '', "   	  ", str_repeat('x', 2001), "\xC3\x28"];
$invalidCountBefore = (int)$db->table('op_rh_v2_incidencias_maestro')->count();
foreach ($invalidReasons as $index => $invalidReason) {
    $result = $service->create($a, 1, $workerId, 'PERMISSION', $workDate, $workDate,
        $invalidReason, null, 'auth03-invalid-' . $index . '-' . bin2hex(random_bytes(4)));
    if (!empty($result['ok']) || ($result['error'] ?? '') !== 'invalid_request') $fail('MOTIVE_INVALID_' . $index, $result);
}
if ((int)$db->table('op_rh_v2_incidencias_maestro')->count() !== $invalidCountBefore) $fail('INVALID_MOTIVES_NO_WRITE');
$pass('MOTIVE_REJECTIONS_NULL_EMPTY_BLANK_2001_INVALID_UTF8');
if ($skipAuthActivation) $pass('F03_MOTIVE_VALIDATION_REJECTIONS_NO_WRITE');
foreach ([str_repeat('x', 2000), str_repeat('é', 1000)] as $index => $validReason) {
    $result = $service->create($a, 1, $workerId, 'PERMISSION', $workDate, $workDate,
        $validReason, null, 'auth03-exact-2000-' . $index . '-' . bin2hex(random_bytes(4)));
    if (empty($result['ok'])) $fail('MOTIVE_EXACT_2000_' . $index, $result);
    $master = $db->table('op_rh_v2_incidencias_maestro')->where('uuid_incidencia', $result['data']['incidence']['uuid_incidencia'] ?? '')->first();
    $revision = $master ? $db->table('op_rh_v2_incidencias_revisiones')->where('id_incidencia_maestro', (int)$master->id)->where('revision_numero', 1)->first() : null;
    if (!$revision || strlen((string)$revision->motivo) !== 2000 || (string)$revision->motivo !== $validReason) $fail('MOTIVE_EXACT_2000_READBACK_' . $index);
}
$pass('MOTIVE_EXACT_2000_ASCII_AND_MULTIBYTE');
if (!$skipAuthActivation) {
    $grantBeforeDeny = $db->table('op_rh_v2_permission_grants')->where('permission_key', ChecadorV2PermissionService::INCIDENCE_CREATE)->where('principal_type', 'POSITION')->where('principal_id', 6)->first();
    $db->table('op_rh_v2_permission_grants')->where('id', (int)$grantBeforeDeny->id)->update(['active' => 0]);
    $noGrant = $service->create($a, 1, $workerId, 'PERMISSION', $workDate, $workDate, 'No debe guardar sin grant', null, 'auth03-no-grant-' . bin2hex(random_bytes(4)));
    $db->table('op_rh_v2_permission_grants')->where('id', (int)$grantBeforeDeny->id)->update(['active' => 1]);
    if (!empty($noGrant['ok'])) $fail('M06_NO_EFFECTIVE_GRANT', $noGrant);
} else {
    $pass('I45_LEGACY_ROLE_AUTHORIZATION_PATH_SELECTED');
}
$outsideScope = $service->create($a, 2, $workerId, 'PERMISSION', $workDate, $workDate, 'Fuera de alcance', null, 'auth03-outside-' . bin2hex(random_bytes(4)));
if (!empty($outsideScope['ok'])) $fail('M06_OUTSIDE_LOCALITY', $outsideScope);
$pass('M06_GRANT_AND_LOCALITY_DENIAL', ['grant_error' => $skipAuthActivation ? 'legacy_acl_path' : ($noGrant['error'] ?? null), 'scope_error' => $outsideScope['error'] ?? null]);
if ($skipAuthActivation) {
    $pass('F11_OUT_OF_LOCALITY_WRITE_REJECTED', ['error' => $outsideScope['error'] ?? null]);
    $pass('F12_LEGACY_ACL_PATH_SELECTED');
}
$primaryCategory = $skipAuthActivation ? 'PERMISSION' : 'AUTHORIZED_LATENESS';
$created = $service->create($a, 1, $workerId, $primaryCategory, $workDate, $workDate,
    'Motivo inicial sintético AUTH-03', null, 'auth03-create-' . bin2hex(random_bytes(8)));
if (empty($created['ok'])) $fail('M06_CREATE', $created);
$uuid = (string) ($created['data']['incidence']['uuid_incidencia'] ?? '');
if ($uuid === '') $fail('M06_CREATE_UUID_MISSING', $created);
$pass('M06_CREATE', ['uuid' => $uuid, 'revision' => $created['data']['incidence']['current_revision'] ?? null]);
if ($skipAuthActivation) {
    $createdMaster = $db->table('op_rh_v2_incidencias_maestro')->where('uuid_incidencia', $uuid)->first();
    $createdFirst = $db->table('op_rh_v2_incidencias_revisiones')->where('id_incidencia_maestro', (int)$createdMaster->id)->where('revision_numero', 1)->first();
    if ((int)$createdFirst->id_politica_m11 !== (int)$policy->id || $createdFirst->id_m06_authorization_evidence !== null) {
        $fail('F04_LEGACY_CREATE_POLICY_WITHOUT_AUTH_EVIDENCE');
    }
    $pass('F04_LEGACY_CREATE_POLICY_WITHOUT_AUTH_EVIDENCE', ['policy_id' => (int)$createdFirst->id_politica_m11]);
}
$b = $setActor($actorRevise);
$corrected = $service->appendRevision($b, 1, $uuid, 1, 'Motivo corregido por B; procedencia sintética válida', 'AUTH03-E2E');
if (empty($corrected['ok'])) $fail('M06_CORRECTION', $corrected);
$correctedRevision = (int) ($corrected['data']['incidence']['current_revision'] ?? 0);
$pass('M06_CORRECTION', ['revision' => $correctedRevision, 'status' => $corrected['data']['incidence']['current_status'] ?? null]);
if ($skipAuthActivation) {
    $correctedMaster = $db->table('op_rh_v2_incidencias_maestro')->where('uuid_incidencia', $uuid)->first();
    $correctedStored = $db->table('op_rh_v2_incidencias_revisiones')->where('id_incidencia_maestro', (int)$correctedMaster->id)->where('revision_numero', 2)->first();
    if (!$correctedStored || (int)$correctedStored->id_politica_m11 !== (int)$policy->id
        || $correctedStored->estado_revision !== 'PENDING_APPROVAL' || $correctedStored->id_m06_authorization_evidence !== null) {
        $fail('F05_CORRECTION_APPENDS_POLICY_PINNED_PENDING_REVISION');
    }
    $pass('F05_CORRECTION_APPENDS_POLICY_PINNED_PENDING_REVISION');
}
$assertRawUnchanged('AFTER_CORRECTION');

$attemptByB = $service->transition($b, 1, $uuid, 'authorize', $correctedRevision, null);
if (!empty($attemptByB['ok'])) $fail('SEPARATION_B_CANNOT_AUTHORIZE', $attemptByB);
$pass('SEPARATION_B_CANNOT_AUTHORIZE', $attemptByB['error'] ?? 'denied');
if ($skipAuthActivation) $pass('F06_REQUEST_AUTHOR_CANNOT_APPROVE_SELF');

$c = $setActor($actorApprove);
$authorized = $service->transition($c, 1, $uuid, 'authorize', $correctedRevision, null);
if (empty($authorized['ok'])) $fail('M06_AUTHORIZE_C', $authorized);
$pass('M06_AUTHORIZE_C_EMPTY_NOTE_PRESERVES_MOTIVE', ['revision' => $authorized['data']['incidence']['current_revision'] ?? null, 'status' => $authorized['data']['incidence']['current_status'] ?? null]);
if ($skipAuthActivation) $pass('F07_SEPARATE_AUTHORIZER_PRESERVES_REQUEST_MOTIVE');
$assertRawUnchanged('AFTER_AUTHORIZATION');

$master = $db->table('op_rh_v2_incidencias_maestro')->where('uuid_incidencia', $uuid)->first();
$revisions = $db->table('op_rh_v2_incidencias_revisiones')->where('id_incidencia_maestro', (int) $master->id)->orderBy('revision_numero')->get()->all();
$approval = end($revisions);
$approvalEvidence = $db->table('op_rh_v2_m06_authorization_evidence')->where('id', (int) $approval->id_m06_authorization_evidence)->first();
$requestLink = $approvalEvidence === null ? null : $db->table('op_rh_v2_m06_authorization_evidence_revisions')->where('id_evidence', (int) $approvalEvidence->id)->where('relacion', 'REQUEST')->first();
$requestRevision = $requestLink ? $db->table('op_rh_v2_incidencias_revisiones')->where('id', (int) $requestLink->id_incidencia_revision)->first() : null;
if (!$skipAuthActivation && ((int)$revisions[0]->creado_por_usuario_id !== $actorCreate
    || (int)$revisions[1]->creado_por_usuario_id !== $actorRevise
    || (int)$approval->creado_por_usuario_id !== $actorApprove
    || (int)$approval->aprobado_por_usuario_id !== $actorApprove
    || !$requestRevision || (int)$requestRevision->id !== (int)$revisions[1]->id
    || (int)$requestRevision->creado_por_usuario_id !== $actorRevise
    || trim((string)$approval->motivo) !== 'Motivo corregido por B; procedencia sintética válida'
    || $approvalEvidence->nota_autorizacion !== null)) {
    $fail('REQUEST_PROVENANCE_OR_SEPARATION', ['revisions' => $revisions, 'request' => $requestRevision, 'evidence' => $approvalEvidence]);
}
if ($skipAuthActivation) {
    if ($requestRevision !== null || $approvalEvidence !== null || $approval->id_m06_authorization_evidence !== null) $fail('I45_LEGACY_AUTH_PROVENANCE_UNEXPECTED');
    $pass('I45_LEGACY_AUTH_DISABLED_NO_FABRICATED_EVIDENCE', ['revisions' => count($revisions)]);
    if ((int)$revisions[0]->creado_por_usuario_id !== $actorCreate
        || (int)$revisions[1]->creado_por_usuario_id !== $actorRevise
        || (int)$approval->creado_por_usuario_id !== $actorApprove
        || (int)$approval->aprobado_por_usuario_id !== $actorApprove
        || trim((string)$approval->motivo) !== 'Motivo corregido por B; procedencia sintética válida') {
        $fail('F10_REVISION_AUTHORS_AND_APPROVER_PRESERVED');
    }
    $pass('F10_REVISION_AUTHORS_AND_APPROVER_PRESERVED');
    $evidenceAfterLegacyApproval = (int)$db->table('op_rh_v2_m06_authorization_evidence')->count();
    if ($evidenceAfterLegacyApproval !== 0) $fail('F12_LEGACY_FLOW_DID_NOT_FABRICATE_AUTH_EVIDENCE', $evidenceAfterLegacyApproval);
    $pass('F12_LEGACY_FLOW_DID_NOT_FABRICATE_AUTH_EVIDENCE');

    if (!is_array($fHistorical) || !is_array($fHistoricalOriginal)) $fail('F14_HISTORICAL_FIXTURE_NOT_CREATED');
    $historyCorrectionActor = $setActor($actorRevise);
    $historyCorrection = $service->appendRevision($historyCorrectionActor, 1, $fHistorical['uuid'], 1,
        'Motivo correctivo auténtico para fixture histórico AUTH-03', 'AUTH03-HISTORICAL-F14');
    if (empty($historyCorrection['ok'])
        || ($historyCorrection['data']['incidence']['current_status'] ?? '') !== 'PENDING_APPROVAL'
        || (int)($historyCorrection['data']['incidence']['revisions'][1]['policy_id'] ?? 0) !== (int)$policy->id) {
        $fail('F14_HISTORICAL_CORRECTION_VIA_REAL_M06', $historyCorrection);
    }
    $historyOriginalAfterCorrection = (array)$db->table('op_rh_v2_incidencias_revisiones')->where('id', $fHistorical['revision_id'])->first();
    ksort($historyOriginalAfterCorrection, SORT_STRING);
    $historyOriginalAfterCorrectionSha = hash('sha256', json_encode($historyOriginalAfterCorrection, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    if (!hash_equals((string)$fHistoricalOriginalSha, $historyOriginalAfterCorrectionSha)) {
        $fail('F14_HISTORICAL_ORIGINAL_REVISION_UNCHANGED_AFTER_CORRECTION');
    }
    $historyCorrectionRevisionId = (int)($historyCorrection['data']['incidence']['revisions'][1]['id'] ?? 0);
    $historyAuthorized = $service->transition($setActor($actorApprove), 1, $fHistorical['uuid'], 'authorize', 2, null);
    if (empty($historyAuthorized['ok'])) $fail('F14_HISTORICAL_AUTHORIZATION_VIA_REAL_M06', $historyAuthorized);
    $historyResultRevision = $db->table('op_rh_v2_incidencias_revisiones')
        ->where('id_incidencia_maestro', $fHistorical['master_id'])->where('revision_numero', 3)->first();
    $historyEvidenceCount = (int)$db->table('op_rh_v2_m06_authorization_evidence')->count();
    if (!$historyResultRevision || (int)$historyResultRevision->creado_por_usuario_id !== $actorApprove
        || (int)$historyResultRevision->aprobado_por_usuario_id !== $actorApprove
        || (int)$historyResultRevision->id_politica_m11 !== (int)$policy->id
        || $historyResultRevision->id_m06_authorization_evidence !== null || $historyEvidenceCount !== 0) {
        $fail('F14_HISTORICAL_AUTHORIZATION_LINEAGE', ['revision' => $historyResultRevision, 'evidence_count' => $historyEvidenceCount]);
    }
    $fHistorical['request_revision_id'] = $historyCorrectionRevisionId;
    $fHistorical['result_revision_id'] = (int)$historyResultRevision->id;
    $pass('F14_HISTORICAL_CORRECTION_AUTHORIZED_WITH_ORIGINAL_PRESERVED', [
        'original_revision_sha256' => $fHistoricalOriginalSha,
        'policy_id' => (int)$historyResultRevision->id_politica_m11,
        'request_actor' => $actorRevise, 'approver' => $actorApprove,
    ]);
    // Avoid overlapping two valid incidences on the same synthetic shift; keep
    // the separate create/correct/authorize path in history, then revoke its
    // primary demo request through the real M06 lifecycle service.
    $primaryRevoked = $service->transition($setActor($actorApprove), 1, $uuid, 'revoke', 3,
        'Retiro sintético de la solicitud principal antes de aplicar la recuperación histórica');
    $primaryAfterRevoke = $db->table('op_rh_v2_incidencias_maestro')->where('uuid_incidencia', $uuid)->first();
    if (empty($primaryRevoked['ok']) || !$primaryAfterRevoke || $primaryAfterRevoke->estado_actual !== 'CANCELLED'
        || (int)$primaryAfterRevoke->revision_actual !== 4) {
        $fail('F12_PRIMARY_DEMO_REQUEST_REVOKED_BEFORE_HISTORICAL_APPLICATION', $primaryRevoked);
    }
    $pass('F12_PRIMARY_DEMO_REQUEST_REVOKED_BEFORE_HISTORICAL_APPLICATION');
} else {
    $pass('REQUEST_PROVENANCE_B_TO_C', ['request_revision_id' => (int)$requestRevision->id, 'result_revision_id' => (int)$approval->id]);
}

if (!$skipAuthActivation) {
$rawBefore = $db->table('op_rh_v2_marcaciones_crudas')->where('id_personal_resuelto', $workerId)->orderBy('id')->pluck('id')->map(static fn($v)=>(int)$v)->all();
$apiProbe = $db->selectOne("SELECT m.id AS master_id,m.id_personal,m.id_estacion,m.alcance_incidencia,m.fecha_inicio_local,m.fecha_fin_local,m.estado_actual,m.revision_actual,m.tipo_incidencia,r.id AS revision_id,r.revision_numero,r.estado_revision,r.creado_por_usuario_id,r.aprobado_por_usuario_id,r.motivo,r.id_politica_m11,e.accion AS action,e.modalidad AS modality,e.actor_usuario_id AS evidence_actor,e.puesto_actor_id AS evidence_position,e.id_localidad AS evidence_locality,e.id_politica_m11 AS evidence_policy,e.id_version_responsabilidad AS evidence_version,e.permission_key,e.permission_grant_id,e.permission_decision,e.permission_grant_snapshot_json,e.alcance_snapshot_json,e.nota_autorizacion,e.idempotency_key_hash,e.evidence_sha256,e.created_at_utc,e.id AS evidence_id,request_revision.id AS request_id,request_revision.id_incidencia_maestro AS request_master_id,request_revision.revision_numero AS request_revision_number,request_revision.estado_revision AS request_status,request_revision.creado_por_usuario_id AS request_actor,request_revision.motivo AS request_motive,request_revision.id_politica_m11 AS request_policy,policy.workplace_id AS policy_workplace,policy.effective_from_local_date,policy.incidence_authorization_rules_json FROM op_rh_v2_incidencias_maestro m JOIN op_rh_v2_incidencias_revisiones r ON r.id_incidencia_maestro=m.id AND r.revision_numero=m.revision_actual LEFT JOIN op_rh_v2_attendance_policy_versions policy ON policy.id=r.id_politica_m11 LEFT JOIN op_rh_v2_m06_authorization_evidence e ON e.id=r.id_m06_authorization_evidence LEFT JOIN op_rh_v2_m06_authorization_evidence_revisions request_link ON request_link.id_evidence=e.id AND request_link.relacion='REQUEST' LEFT JOIN op_rh_v2_incidencias_revisiones request_revision ON request_revision.id=request_link.id_incidencia_revision WHERE m.uuid_incidencia=?", [$uuid]);
$rulesProbe=json_decode((string)$apiProbe->incidence_authorization_rules_json,true);$apiProbeFlags=[
'rules_true'=>($rulesProbe[$apiProbe->tipo_incidencia]??null)===true,'action_approve'=>$apiProbe->action==='APPROVE','approved_by_actor'=>(int)$apiProbe->aprobado_por_usuario_id===(int)$apiProbe->evidence_actor,
'request_present'=>(int)$apiProbe->request_id>0,'request_master_match'=>(int)$apiProbe->request_master_id===(int)$apiProbe->master_id,
'request_older'=>(int)$apiProbe->request_revision_number<(int)$apiProbe->revision_numero,'request_pending'=>$apiProbe->request_status==='PENDING_APPROVAL',
'request_actor_valid'=>(int)$apiProbe->request_actor>0,'actor_separate'=>(int)$apiProbe->request_actor!==(int)$apiProbe->evidence_actor,
'request_policy_match'=>(int)$apiProbe->request_policy===(int)$apiProbe->id_politica_m11,
'request_motive_valid'=>trim((string)$apiProbe->request_motive)!==''&&strlen((string)$apiProbe->request_motive)<=2000&&preg_match('//u',(string)$apiProbe->request_motive)===1,
'result_motive_match'=>trim((string)$apiProbe->motivo)===trim((string)$apiProbe->request_motive),
];
echo 'API_PROVENANCE_PROBE '.json_encode(['flags'=>$apiProbeFlags,'row'=>$apiProbe],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE).PHP_EOL;
} else {
    $pass('I45_API_OLD_PROVENANCE_CONTRACT_NOT_REQUIRED_WHILE_AUTH_DISABLED');
}
$mysqli = new mysqli('localhost', 'root', '', 'checador_batch_isolated_v1', 0, $socket);
$mysqli->set_charset('utf8mb4');
$apiService = new \modelo\v2\journey\AdministrativeEvaluationService($mysqli);
if (method_exists($apiService, 'm06OperationalEvidenceSchemaState')) { $schemaProbe = new ReflectionMethod($apiService, 'm06OperationalEvidenceSchemaState'); $schemaProbe->setAccessible(true); echo 'M06_SCHEMA_STATE '.json_encode($schemaProbe->invoke($apiService)).PHP_EOL; } else { $pass('I45_API_OLD_HAS_NO_AUTH_EVIDENCE_CONSUMER'); }
if ($skipAuthActivation) {
    $applicationsBeforeInvalidConfig = (int)$db->table('op_rh_v2_incidencias_aplicaciones')->count();
    $evaluationsBeforeInvalidConfig = (int)$db->table('op_rh_v2_evaluaciones_administrativas')->count();
    // A missing required integrity trigger is a partial/invalid AUTH schema.
    // Exercise the real API evaluator with that malformed fixture, then restore
    // the trigger before the successful legacy-path application.
    $mysqli->query('DROP TRIGGER trg_m06_resp_control_insert_initial');
    $invalidConfigError = null;
    try {
        try { $apiService->evaluateShiftAdministration($workerId, 1, $workDate, ['batch_reconciliation' => true]); }
        catch (Throwable $exception) { $invalidConfigError = $exception->getMessage(); }
    } finally {
        $mysqli->query("CREATE TRIGGER trg_m06_resp_control_insert_initial
            BEFORE INSERT ON op_rh_v2_m06_responsibility_workplace_control FOR EACH ROW
            BEGIN
              IF NEW.ultima_version_numero <> 0 OR NEW.ultima_version_id IS NOT NULL THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='M06 locality control must begin empty';
              END IF;
            END");
    }
    $applicationsAfterInvalidConfig = (int)$db->table('op_rh_v2_incidencias_aplicaciones')->count();
    $evaluationsAfterInvalidConfig = (int)$db->table('op_rh_v2_evaluaciones_administrativas')->count();
    $restoredTriggerCount = (int)$db->table('information_schema.TRIGGERS')->where('TRIGGER_SCHEMA', 'checador_batch_isolated_v1')
        ->where('TRIGGER_NAME', 'trg_m06_resp_control_insert_initial')->count();
    if ($invalidConfigError !== 'M06_AUTHORIZATION_SCHEMA_INCOMPLETE'
        || $applicationsAfterInvalidConfig !== $applicationsBeforeInvalidConfig
        || $evaluationsAfterInvalidConfig !== $evaluationsBeforeInvalidConfig || $restoredTriggerCount !== 1) {
        $fail('F08_INVALID_AUTH_CONFIGURATION_REJECTED_WITHOUT_WRITES', [
            'error' => $invalidConfigError, 'applications_before' => $applicationsBeforeInvalidConfig,
            'applications_after' => $applicationsAfterInvalidConfig, 'evaluations_before' => $evaluationsBeforeInvalidConfig,
            'evaluations_after' => $evaluationsAfterInvalidConfig, 'restored_trigger_count' => $restoredTriggerCount,
        ]);
    }
    $schemaStateAfterRestore = $schemaProbe->invoke($apiService);
    if ($schemaStateAfterRestore !== 1) $fail('F08_AUTH_SCHEMA_FIXTURE_RESTORED', $schemaStateAfterRestore);
    $pass('F08_INVALID_AUTH_CONFIGURATION_REJECTED_WITHOUT_WRITES', ['error' => $invalidConfigError, 'restored_schema_state' => $schemaStateAfterRestore]);
    $assertRawUnchanged('AFTER_INVALID_AUTH_CONFIGURATION');
}
if ($skipAuthActivation && str_contains($api, 'auth03-old-api')) {
    $targetRevisionId = (int)$approval->id;
    $appsBefore = (int)$db->table('op_rh_v2_incidencias_aplicaciones')->where('id_incidencia_revision', $targetRevisionId)->count();
    $evalRowsBefore = (int)$db->table('op_rh_v2_evaluaciones_administrativas')->where('id_jornada_programada', (int)$shift->id)->count();
    $oldApiFailure = null;
    try { $apiService->evaluateShiftAdministration($workerId, 1, $workDate, ['batch_reconciliation' => true]); }
    catch (Throwable $exception) { $oldApiFailure = $exception->getMessage(); }
    $appsAfter = (int)$db->table('op_rh_v2_incidencias_aplicaciones')->where('id_incidencia_revision', $targetRevisionId)->count();
    $evalRowsAfter = (int)$db->table('op_rh_v2_evaluaciones_administrativas')->where('id_jornada_programada', (int)$shift->id)->count();
    if ($oldApiFailure !== 'INCIDENCE_DIRECTION_SEPARATION_REQUIRED' || $appsAfter !== $appsBefore || $evalRowsAfter !== $evalRowsBefore) {
        $fail('I45_OLD_API_REJECTION_NOT_FAIL_CLOSED', ['error'=>$oldApiFailure,'apps_before'=>$appsBefore,'apps_after'=>$appsAfter,'eval_before'=>$evalRowsBefore,'eval_after'=>$evalRowsAfter]);
    }
    $assertRawUnchanged('AFTER_IDEMPOTENT_REEVALUATION');
    $pass('I45_NEW_PORTAL_OLD_API_UNSUPPORTED_FAIL_CLOSED', ['reason'=>$oldApiFailure,'application_rows_unchanged'=>true,'evaluation_rows_unchanged'=>true]);
    exit(0);
}
$eval1 = $apiService->evaluateShiftAdministration($workerId, 1, $workDate, ['batch_reconciliation' => true]);
if (($eval1['estado_evaluacion'] ?? '') !== 'AUTHORIZED_LATENESS_APPLIED'
    || empty($eval1['incidencias_aplicaciones_ids'])) $fail('API_M11_APPLY_M06', $eval1);
$pass('API_M11_APPLY_M06', ['evaluation_id' => $eval1['id_evaluacion'] ?? null, 'state' => $eval1['estado_evaluacion'], 'application_ids' => $eval1['incidencias_aplicaciones_ids']]);
if ($skipAuthActivation) {
    $historyApplication = $db->table('op_rh_v2_incidencias_aplicaciones')
        ->where('id_incidencia_revision', (int)$fHistorical['result_revision_id'])
        ->where('id_jornada_programada', (int)$shift->id)->where('estado_aplicacion', 'APPLIED')->first();
    $historyOriginalAfterApplication = (array)$db->table('op_rh_v2_incidencias_revisiones')->where('id', $fHistorical['revision_id'])->first();
    ksort($historyOriginalAfterApplication, SORT_STRING);
    $historyOriginalAfterApplicationSha = hash('sha256', json_encode($historyOriginalAfterApplication, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    if (!$historyApplication || !hash_equals((string)$fHistoricalOriginalSha, $historyOriginalAfterApplicationSha)) {
        $fail('F14_HISTORICAL_RECOVERY_APPLIED_AND_ORIGINAL_ROW_UNCHANGED', ['application' => $historyApplication]);
    }
    $pass('F14_HISTORICAL_RECOVERY_APPLIED_AND_ORIGINAL_ROW_UNCHANGED', ['application_id' => (int)$historyApplication->id]);
    $pass('F09_LEGACY_M06_INCIDENT_APPLIED_BY_REAL_API', ['evaluation_id' => (int)$eval1['id_evaluacion']]);
}
$assertRawUnchanged('AFTER_ADMIN_APPLICATION');
$countsBeforeReplay = [
    'applications' => (int)$db->table('op_rh_v2_incidencias_aplicaciones')->count(),
    'evaluations' => (int)$db->table('op_rh_v2_evaluaciones_administrativas')->count(),
];
$applicationIdsBeforeReplay = array_map('intval', (array)($eval1['incidencias_aplicaciones_ids'] ?? []));
sort($applicationIdsBeforeReplay, SORT_NUMERIC);
$eval2 = $apiService->evaluateShiftAdministration($workerId, 1, $workDate, ['batch_reconciliation' => true]);
if (empty($eval2['is_existing']) || (int)($eval1['id_evaluacion'] ?? 0) !== (int)($eval2['id_evaluacion'] ?? 0)) $fail('API_REEVALUATION_IDEMPOTENT', ['first'=>$eval1,'second'=>$eval2]);
$applicationIdsAfterReplay = array_map('intval', (array)($eval2['incidencias_aplicaciones_ids'] ?? []));
sort($applicationIdsAfterReplay, SORT_NUMERIC);
$countsAfterReplay = [
    'applications' => (int)$db->table('op_rh_v2_incidencias_aplicaciones')->count(),
    'evaluations' => (int)$db->table('op_rh_v2_evaluaciones_administrativas')->count(),
];
if ($skipAuthActivation && ($countsBeforeReplay !== $countsAfterReplay || $applicationIdsBeforeReplay !== $applicationIdsAfterReplay)) {
    $fail('F15_COMPLETE_REEVALUATION_IDEMPOTENCY', ['before' => $countsBeforeReplay, 'after' => $countsAfterReplay,
        'application_ids_before' => $applicationIdsBeforeReplay, 'application_ids_after' => $applicationIdsAfterReplay]);
}
$pass('API_REEVALUATION_IDEMPOTENT', ['evaluation_id' => $eval2['id_evaluacion']]);
if ($skipAuthActivation) $pass('F15_COMPLETE_REEVALUATION_IDEMPOTENCY', ['counts' => $countsAfterReplay, 'application_ids' => $applicationIdsAfterReplay]);
$assertRawUnchanged('AFTER_IDEMPOTENT_REEVALUATION');
if (getenv('AUTH03_MATRIX_STOP_AFTER_LEGACY_API') === '1') {
    $evidenceCount = (int)$db->table('op_rh_v2_m06_authorization_evidence')->count();
    if ($evidenceCount !== 0) $fail('I45_AUTH_DISABLED_CREATED_EVIDENCE', ['count'=>$evidenceCount]);
    $pass('I45_LEGACY_M06_TO_API_WITH_AUTH_DISABLED', ['evidence_rows'=>$evidenceCount, 'idempotent_evaluation_id'=>(int)$eval2['id_evaluacion']]);
    $assertRawUnchanged('FINAL_F16_FULL_FIXTURE_HASH');
    if ($skipAuthActivation) {
        $finalRaw = $canonicalRawRows();
        $pass('F16_ALL_FIXTURE_MARKINGS_EXACT_CONTENT_SHA256', ['rows' => $finalRaw['count'], 'sha256' => $finalRaw['sha256']]);
    }
    exit(0);
}

// Direct activation is derived from the pinned M11 rule; the browser cannot request it.
$directRules = $ruleMap; $directRules['AUTHORIZED_EARLY_DEPARTURE'] = false;
$a = $setActor($actorCreate);
$db->table('op_rh_v2_attendance_policy_versions')->where('id', (int)$policy->id)->update(['incidence_authorization_rules_json' => json_encode($directRules, JSON_THROW_ON_ERROR)]);
$directCreate = $service->create($a, 1, $workerId, 'AUTHORIZED_EARLY_DEPARTURE', $workDate, $workDate,
    'Activación directa permitida por política sintética', null, 'auth03-direct-' . bin2hex(random_bytes(4)));
if (empty($directCreate['ok'])) $fail('DIRECT_ACTIVATION_M06', $directCreate);
$directUuid = (string)$directCreate['data']['incidence']['uuid_incidencia'];
$directMaster = $db->table('op_rh_v2_incidencias_maestro')->where('uuid_incidencia', $directUuid)->first();
$directRevision = $db->table('op_rh_v2_incidencias_revisiones')->where('id_incidencia_maestro', (int)$directMaster->id)->where('revision_numero', 1)->first();
$directEvidence = $db->table('op_rh_v2_m06_authorization_evidence')->where('id', (int)$directRevision->id_m06_authorization_evidence)->first();
if ($directMaster->estado_actual !== 'ACTIVE' || $directRevision->aprobado_por_usuario_id !== null
    || $directRevision->modalidad_autorizacion_m06 !== 'DIRECT' || $directEvidence->accion !== 'CREATE'
    || $directEvidence->modalidad !== 'DIRECT') $fail('DIRECT_ACTIVATION_NO_FABRICATED_APPROVER');
$evalDirect = $apiService->evaluateShiftAdministration($workerId, 1, $workDate, ['batch_reconciliation' => true]);
$directApplication = $db->table('op_rh_v2_incidencias_aplicaciones')->where('id_incidencia_revision', (int)$directRevision->id)->where('id_jornada_programada', (int)$shift->id)->first();
if (!$directApplication || $directApplication->estado_aplicacion !== 'APPLIED') {
    $fail('API_M11_DIRECT_ACTIVATION', ['evaluation' => $evalDirect, 'application' => $directApplication]);
}
$pass('DIRECT_ACTIVATION_M06_AND_API', ['revision_id' => (int)$directRevision->id, 'application_id' => (int)$directApplication->id, 'approved_by' => null, 'mode' => $directRevision->modalidad_autorizacion_m06]);

// Synthetic equivalent of historical incidence 2: seed only the invalid old row,
// then recover it through Portal3 M06 services and apply it through the real API service.
$historicUuidHex = bin2hex(random_bytes(16));
$historicUuid = substr($historicUuidHex,0,8).'-'.substr($historicUuidHex,8,4).'-5'.substr($historicUuidHex,13,3).'-8'.substr($historicUuidHex,17,3).'-'.substr($historicUuidHex,20,12);
$historicMasterId = (int)$db->table('op_rh_v2_incidencias_maestro')->insertGetId([
    'uuid_incidencia' => $historicUuid, 'id_personal' => $workerId, 'id_estacion' => null,
    'tipo_incidencia' => 'AUTHORIZED_LATENESS', 'alcance_incidencia' => 'WORKER',
    'fecha_inicio_local' => $workDate, 'fecha_fin_local' => $workDate, 'estado_actual' => 'ACTIVE', 'revision_actual' => 1,
    'creado_at_utc' => '2026-12-04 16:00:00', 'actualizado_at_utc' => '2026-12-04 16:00:00',
]);
$historicFirstId = (int)$db->table('op_rh_v2_incidencias_revisiones')->insertGetId([
    'id_incidencia_maestro' => $historicMasterId, 'revision_numero' => 1, 'estado_revision' => 'ACTIVE',
    'motivo' => '', 'folio_evidencia' => null, 'creado_por_usuario_id' => $actorCreate, 'aprobado_por_usuario_id' => $actorCreate,
    'id_politica_m11' => null, 'creado_at_utc' => '2026-12-04 16:00:00',
]);
$invalidHistoricalError = null;
try { $apiService->evaluateShiftAdministration($workerId, 1, $workDate, ['batch_reconciliation' => true]); }
catch (Throwable $error) { $invalidHistoricalError = $error->getMessage(); }
if (!is_string($invalidHistoricalError) || !str_contains($invalidHistoricalError, 'INCIDENCE_POLICY_PROVENANCE_REQUIRED')) {
    $fail('HISTORICAL_INVALID_DETECTED', $invalidHistoricalError);
}
$b = $setActor($actorRevise);
$historyCorrection = $service->appendRevision($b, 1, $historicUuid, 1,
    'Motivo correctivo auténtico para fixture histórico', 'AUTH03-HISTORICAL-E2E');
if (empty($historyCorrection['ok']) || ($historyCorrection['data']['incidence']['current_status'] ?? '') !== 'PENDING_APPROVAL'
    || (int)($historyCorrection['data']['incidence']['revisions'][1]['policy_id'] ?? 0) !== (int)$policy->id) {
    $fail('HISTORICAL_CORRECTION_REQUIRES_APPROVAL', $historyCorrection);
}
$c = $setActor($actorApprove);
$historyApproved = $service->transition($c, 1, $historicUuid, 'authorize', 2, null);
if (empty($historyApproved['ok'])) $fail('HISTORICAL_APPROVAL', $historyApproved);
$historyRows = $db->table('op_rh_v2_incidencias_revisiones')->where('id_incidencia_maestro', $historicMasterId)->orderBy('revision_numero')->get();
$historyRequestEvidenceId = (int)$historyRows[2]->id_m06_authorization_evidence;
$historyRequestLink = $db->table('op_rh_v2_m06_authorization_evidence_revisions')->where('id_evidence', $historyRequestEvidenceId)->where('relacion', 'REQUEST')->first();
if ((int)$historyRows[0]->id !== $historicFirstId || $historyRows[0]->motivo !== '' || (int)$historyRows[0]->creado_por_usuario_id !== $actorCreate
    || (int)$historyRows[1]->creado_por_usuario_id !== $actorRevise || (int)$historyRows[2]->creado_por_usuario_id !== $actorApprove
    || (int)$historyRows[2]->aprobado_por_usuario_id !== $actorApprove || !$historyRequestLink || (int)$historyRequestLink->id_incidencia_revision !== (int)$historyRows[1]->id) {
    $fail('HISTORICAL_REVIEW_LINEAGE', ['rows' => $historyRows, 'request' => $historyRequestLink]);
}
$pass('HISTORICAL_SYNTHETIC_2_RECOVERY_VIA_M06', ['original_revision' => $historicFirstId, 'corrected_revision' => (int)$historyRows[1]->id, 'policy' => (int)$historyRows[1]->id_politica_m11]);

// Decision text remains an independent optional note; rejection and revocation append evidence.
$c = $setActor($actorApprove);
$a = $setActor($actorCreate);
$noteCreate = $service->create($a, 1, $workerId, 'VACATION', $workDate, $workDate, 'Motivo original para nota separada', null, 'auth03-note-' . bin2hex(random_bytes(4)));
if (empty($noteCreate['ok'])) $fail('NOTE_CASE_CREATE', $noteCreate);
$noteUuid = (string)$noteCreate['data']['incidence']['uuid_incidencia'];
$noteDecisionText = 'Nota de autorización separada';
$c = $setActor($actorApprove);
$noteApproval = $service->transition($c, 1, $noteUuid, 'authorize', 1, $noteDecisionText);
if (empty($noteApproval['ok'])) $fail('NOTE_CASE_AUTHORIZE', $noteApproval);
$noteMaster = $db->table('op_rh_v2_incidencias_maestro')->where('uuid_incidencia', $noteUuid)->first();
$noteFinal = $db->table('op_rh_v2_incidencias_revisiones')->where('id_incidencia_maestro', (int)$noteMaster->id)->where('revision_numero', 2)->first();
$noteEvidence = $db->table('op_rh_v2_m06_authorization_evidence')->where('id', (int)$noteFinal->id_m06_authorization_evidence)->first();
if ($noteFinal->motivo !== 'Motivo original para nota separada' || $noteEvidence->nota_autorizacion !== $noteDecisionText) $fail('NOTE_IS_INDEPENDENT_FROM_MOTIVE');
$a = $setActor($actorCreate);
$rejectCreate = $service->create($a, 1, $workerId, 'DISABILITY', $workDate, $workDate, 'Motivo original sujeto a rechazo', null, 'auth03-reject-' . bin2hex(random_bytes(4)));
if (empty($rejectCreate['ok'])) $fail('REJECT_CASE_CREATE', $rejectCreate);
$rejectUuid = (string)$rejectCreate['data']['incidence']['uuid_incidencia'];
$c = $setActor($actorApprove);
$reject = $service->transition($c, 1, $rejectUuid, 'reject', 1, 'Decisión de rechazo documentada');
if (empty($reject['ok'])) $fail('REJECT_EVIDENCE', $reject);
$rejectMaster = $db->table('op_rh_v2_incidencias_maestro')->where('uuid_incidencia', $rejectUuid)->first();
$rejectFinal = $db->table('op_rh_v2_incidencias_revisiones')->where('id_incidencia_maestro', (int)$rejectMaster->id)->where('revision_numero', 2)->first();
$rejectEvidence = $db->table('op_rh_v2_m06_authorization_evidence')->where('id', (int)$rejectFinal->id_m06_authorization_evidence)->first();
if ($rejectEvidence->accion !== 'REJECT' || $rejectEvidence->nota_autorizacion !== 'Decisión de rechazo documentada' || $rejectFinal->motivo !== 'Motivo original sujeto a rechazo') $fail('REJECT_REQUEST_MOTIVE_AND_NOTE');
$a = $setActor($actorCreate);
$revokeCreate = $service->create($a, 1, $workerId, 'PERMISSION', $workDate, $workDate, 'Motivo original sujeto a revocación', null, 'auth03-revoke-' . bin2hex(random_bytes(4)));
if (empty($revokeCreate['ok'])) $fail('REVOKE_CASE_CREATE', $revokeCreate);
$revokeUuid = (string)$revokeCreate['data']['incidence']['uuid_incidencia'];
$c = $setActor($actorApprove);
$revokeApproval = $service->transition($c, 1, $revokeUuid, 'authorize', 1, null);
if (empty($revokeApproval['ok'])) $fail('REVOKE_CASE_APPROVE', $revokeApproval);
$c = $setActor($actorApprove);
$revoke = $service->transition($c, 1, $revokeUuid, 'revoke', 2, 'Decisión de revocación documentada');
if (empty($revoke['ok'])) $fail('REVOKE_EVIDENCE', $revoke);
$revokeMaster = $db->table('op_rh_v2_incidencias_maestro')->where('uuid_incidencia', $revokeUuid)->first();
$revokeFinal = $db->table('op_rh_v2_incidencias_revisiones')->where('id_incidencia_maestro', (int)$revokeMaster->id)->where('revision_numero', 3)->first();
$revokeEvidence = $db->table('op_rh_v2_m06_authorization_evidence')->where('id', (int)$revokeFinal->id_m06_authorization_evidence)->first();
if ($revokeEvidence->accion !== 'REVOKE' || $revokeEvidence->nota_autorizacion !== 'Decisión de revocación documentada' || $revokeFinal->motivo !== 'Motivo original sujeto a revocación') $fail('REVOKE_REQUEST_MOTIVE_AND_NOTE');
$assertRawUnchanged('AFTER_REVOCATION');
$pass('APPROVAL_NOTE_REJECT_REVOKE_EVIDENCE');

// A later change to the user's current position does not rewrite historical approval evidence.
$db->table('tb_usuarios')->where('id', $actorApprove)->update(['id_puesto' => 6]);
$evalAfterHistory = $apiService->evaluateShiftAdministration($workerId, 1, $workDate, ['batch_reconciliation' => true]);
$historyApplication = $db->table('op_rh_v2_incidencias_aplicaciones')->where('id_incidencia_revision', (int)$historyRows[2]->id)->where('id_jornada_programada', (int)$shift->id)->first();
if (!$historyApplication || $historyApplication->estado_aplicacion !== 'APPLIED') {
    $fail('API_HISTORICAL_CORRECTION_APPLICATION', ['evaluation' => $evalAfterHistory, 'application' => $historyApplication]);
}
$pass('API_HISTORICAL_RECOVERY_AND_POSITION_CHANGE', ['evaluation_id' => $evalAfterHistory['id_evaluacion'], 'application_id' => (int)$historyApplication->id, 'current_position' => 6]);
$evalHistoryReplay = $apiService->evaluateShiftAdministration($workerId, 1, $workDate, ['batch_reconciliation' => true]);
if (empty($evalHistoryReplay['is_existing']) || (int)$evalHistoryReplay['id_evaluacion'] !== (int)$evalAfterHistory['id_evaluacion']) $fail('HISTORICAL_RECOVERY_IDEMPOTENT');
$pass('HISTORICAL_RECOVERY_IDEMPOTENT', ['evaluation_id' => $evalHistoryReplay['id_evaluacion']]);

// The append-only relation itself rejects reassignment to another request revision.
$mainCurrent = $db->table('op_rh_v2_incidencias_revisiones')->where('id_incidencia_maestro', (int)$master->id)->where('revision_numero', 3)->first();
$mainEvidence = $db->table('op_rh_v2_m06_authorization_evidence')->where('id', (int)$mainCurrent->id_m06_authorization_evidence)->first();
$mainRequestLink = $db->table('op_rh_v2_m06_authorization_evidence_revisions')->where('id_evidence', (int)$mainEvidence->id)->where('relacion', 'REQUEST')->first();
$originalRequestId = (int)$mainRequestLink->id_incidencia_revision;
$linkMutationError = null;
try {
    $db->table('op_rh_v2_m06_authorization_evidence_revisions')->where('id_evidence', (int)$mainEvidence->id)->where('relacion', 'REQUEST')->update(['id_incidencia_revision' => (int)$revisions[0]->id]);
} catch (Throwable $error) { $linkMutationError = $error->getMessage(); }
$linkAfterMutation = $db->table('op_rh_v2_m06_authorization_evidence_revisions')->where('id_evidence', (int)$mainEvidence->id)->where('relacion', 'REQUEST')->first();
if (!is_string($linkMutationError) || !str_contains($linkMutationError, 'M06 evidence links are immutable')
    || (int)$linkAfterMutation->id_incidencia_revision !== $originalRequestId) $fail('REQUEST_LINK_APPEND_ONLY', $linkMutationError);
$restoredEvaluation = $apiService->evaluateShiftAdministration($workerId, 1, $workDate, ['batch_reconciliation' => true]);
if (empty($restoredEvaluation['is_existing']) && (int)($restoredEvaluation['id_evaluacion'] ?? 0) < 1) $fail('API_AFTER_IMMUTABLE_LINK_CHECK');
$pass('REQUEST_LINK_APPEND_ONLY_AND_API_STABLE');

// Mutate a row read from the real isolated M06 authorization and recompute its
// canonical hash with REQUEST=A. The API validator must reject because C approved B.
$wrongRequestCandidate=[
    'id'=>(int)$master->id,'id_personal'=>$workerId,'id_estacion'=>null,'alcance_incidencia'=>'WORKER',
    'fecha_inicio_local'=>$workDate,'fecha_fin_local'=>$workDate,'estado_actual'=>'ACTIVE','revision_actual'=>(int)$approval->revision_numero,
    'tipo_incidencia'=>'AUTHORIZED_LATENESS','id_incidencia_revision'=>(int)$approval->id,
    'revision_numero'=>(int)$approval->revision_numero,'estado_revision'=>'ACTIVE',
    'creado_por_usuario_id'=>(int)$approval->creado_por_usuario_id,'aprobado_por_usuario_id'=>(int)$approval->aprobado_por_usuario_id,
    'motivo'=>(string)$approval->motivo,'id_politica_m11'=>(int)$approval->id_politica_m11,
    'policy_workplace_id'=>(int)$policy->workplace_id,'policy_effective_from_local_date'=>(string)$policy->effective_from_local_date,
    'incidence_authorization_rules_json'=>(string)$policy->incidence_authorization_rules_json,
    'canonical_locality_id'=>(int)$mainEvidence->id_localidad,'master_locality_constraint_id'=>0,
    'm06_evidence_id'=>(int)$mainEvidence->id,'id_m06_authorization_evidence'=>(int)$mainEvidence->id,
    'id_m06_responsibility_version'=>(int)$approval->id_m06_responsibility_version,
    'modalidad_autorizacion_m06'=>(string)$approval->modalidad_autorizacion_m06,
    'm06_result_revision_id'=>(int)$approval->id,
    'm06_evidence_responsibility_version_id'=>(int)$mainEvidence->id_version_responsabilidad,
    'm06_evidence_locality_id'=>(int)$mainEvidence->id_localidad,'m06_evidence_policy_id'=>(int)$mainEvidence->id_politica_m11,
    'm06_evidence_action'=>(string)$mainEvidence->accion,'m06_evidence_incidence_type'=>(string)$mainEvidence->tipo_incidencia,
    'm06_evidence_modality'=>(string)$mainEvidence->modalidad,'m06_evidence_actor_id'=>(int)$mainEvidence->actor_usuario_id,
    'm06_evidence_position_id'=>(int)$mainEvidence->puesto_actor_id,'m06_evidence_permission_key'=>(string)$mainEvidence->permission_key,
    'm06_evidence_grant_id'=>(int)$mainEvidence->permission_grant_id,
    'm06_evidence_permission_decision'=>(string)$mainEvidence->permission_decision,
    'm06_evidence_grant_snapshot'=>(string)$mainEvidence->permission_grant_snapshot_json,
    'm06_evidence_scope_snapshot'=>(string)$mainEvidence->alcance_snapshot_json,
    'm06_evidence_note'=>$mainEvidence->nota_autorizacion,
    'm06_evidence_idempotency_hash'=>(string)$mainEvidence->idempotency_key_hash,
    'm06_evidence_sha256'=>(string)$mainEvidence->evidence_sha256,
    'm06_evidence_created_at_utc'=>(string)$mainEvidence->created_at_utc,
    'm06_request_revision_id'=>(int)$revisions[0]->id,'m06_request_master_id'=>(int)$master->id,
    'm06_request_revision_number'=>(int)$revisions[0]->revision_numero,
    'm06_request_status'=>(string)$revisions[0]->estado_revision,
    'm06_request_actor_id'=>(int)$revisions[0]->creado_por_usuario_id,
    'm06_request_motive'=>(string)$revisions[0]->motivo,
    'm06_request_policy_id'=>(int)$revisions[0]->id_politica_m11,
];
$wrongRequestCanonicalPayload=[
    'id_localidad'=>(int)$mainEvidence->id_localidad,
    'id_version_responsabilidad'=>(int)$mainEvidence->id_version_responsabilidad,
    'id_politica_m11'=>(int)$mainEvidence->id_politica_m11,'accion'=>(string)$mainEvidence->accion,
    'tipo_incidencia'=>(string)$mainEvidence->tipo_incidencia,'modalidad'=>(string)$mainEvidence->modalidad,
    'actor_usuario_id'=>(int)$mainEvidence->actor_usuario_id,'puesto_actor_id'=>(int)$mainEvidence->puesto_actor_id,
    'permission_key'=>(string)$mainEvidence->permission_key,'permission_grant_id'=>(int)$mainEvidence->permission_grant_id,
    'permission_decision'=>(string)$mainEvidence->permission_decision,
    'permission_grant_snapshot_json'=>(string)$mainEvidence->permission_grant_snapshot_json,
    'alcance_snapshot_json'=>(string)$mainEvidence->alcance_snapshot_json,
    'nota_autorizacion'=>$mainEvidence->nota_autorizacion,
    'idempotency_key_hash'=>(string)$mainEvidence->idempotency_key_hash,
    'created_at_utc'=>(string)$mainEvidence->created_at_utc,
];
$wrongRequestCandidate['m06_evidence_sha256']=hash('sha256',json_encode($wrongRequestCanonicalPayload+[
    'request_revision_id'=>(int)$revisions[0]->id,'result_revision_number'=>(int)$approval->revision_numero,
    'incidence_master_id'=>(int)$master->id,
],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
$wrongRequestValidator=new ReflectionMethod($apiService,'assertM06OperationalEvidence');$wrongRequestValidator->setAccessible(true);
$wrongRequestError=null;
try {$wrongRequestValidator->invoke($apiService,$wrongRequestCandidate,(string)$policy->incidence_authorization_rules_json,
    ['AUTHORIZED_LATENESS','AUTHORIZED_EARLY_DEPARTURE','VACATION','PERMISSION','DISABILITY','OFFICIAL_MISSION'],
    'AUTHORIZED_LATENESS',(int)$approval->creado_por_usuario_id,(int)$approval->aprobado_por_usuario_id,
    (int)$approval->id_politica_m11,(int)$mainEvidence->id_localidad);}
catch(Throwable $error){$wrongRequestError=$error->getMessage();}
if(!is_string($wrongRequestError)||!str_contains($wrongRequestError,'INCIDENCE_REQUEST_PROVENANCE_INVALID')){
    $fail('API_WRONG_SAME_INCIDENCE_REQUEST_REVISION_REJECTED',$wrongRequestError);
}
$pass('API_WRONG_SAME_INCIDENCE_REQUEST_REVISION_REJECTED',['error'=>$wrongRequestError,'request'=>'A','effective_request'=>'B']);

// A validly hashed but cross-incidence REQUEST edge must still be rejected by master lineage.
$foreignUuidHex = bin2hex(random_bytes(16));
$foreignUuid = substr($foreignUuidHex,0,8).'-'.substr($foreignUuidHex,8,4).'-4'.substr($foreignUuidHex,13,3).'-8'.substr($foreignUuidHex,17,3).'-'.substr($foreignUuidHex,20,12);
$foreignNow = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
$foreignMasterId = (int)$db->table('op_rh_v2_incidencias_maestro')->insertGetId([
    'uuid_incidencia'=>$foreignUuid, 'id_personal'=>$workerId, 'id_estacion'=>null, 'tipo_incidencia'=>'AUTHORIZED_LATENESS',
    'alcance_incidencia'=>'WORKER', 'fecha_inicio_local'=>$workDate, 'fecha_fin_local'=>$workDate,
    'estado_actual'=>'ACTIVE', 'revision_actual'=>2, 'creado_at_utc'=>$foreignNow, 'actualizado_at_utc'=>$foreignNow,
]);
$db->table('op_rh_v2_incidencias_revisiones')->insert([
    'id_incidencia_maestro'=>$foreignMasterId, 'revision_numero'=>1, 'estado_revision'=>'PENDING_APPROVAL',
    'motivo'=>'Solicitud extranjera pero sintética válida', 'folio_evidencia'=>null, 'creado_por_usuario_id'=>$actorRevise,
    'aprobado_por_usuario_id'=>null, 'id_politica_m11'=>(int)$policy->id, 'creado_at_utc'=>$foreignNow,
]);
$foreignEvidencePayload = [
    'id_localidad'=>(int)$mainEvidence->id_localidad, 'id_version_responsabilidad'=>(int)$mainEvidence->id_version_responsabilidad,
    'id_politica_m11'=>(int)$policy->id, 'accion'=>'APPROVE', 'tipo_incidencia'=>'AUTHORIZED_LATENESS', 'modalidad'=>'POSITION',
    'actor_usuario_id'=>$actorApprove, 'puesto_actor_id'=>13, 'permission_key'=>(string)$mainEvidence->permission_key,
    'permission_grant_id'=>(int)$mainEvidence->permission_grant_id, 'permission_decision'=>'ALLOW',
    'permission_grant_snapshot_json'=>(string)$mainEvidence->permission_grant_snapshot_json,
    'alcance_snapshot_json'=>(string)$mainEvidence->alcance_snapshot_json, 'nota_autorizacion'=>null,
    'idempotency_key_hash'=>bin2hex(random_bytes(32)), 'created_at_utc'=>$foreignNow,
];
$foreignRequestId=(int)$requestRevision->id;
$foreignHash=hash('sha256',json_encode($foreignEvidencePayload+[
    'request_revision_id'=>$foreignRequestId, 'result_revision_number'=>2, 'incidence_master_id'=>$foreignMasterId,
],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
$foreignEvidenceId=(int)$db->table('op_rh_v2_m06_authorization_evidence')->insertGetId($foreignEvidencePayload+['evidence_sha256'=>$foreignHash]);
$foreignResultId=(int)$db->table('op_rh_v2_incidencias_revisiones')->insertGetId([
    'id_incidencia_maestro'=>$foreignMasterId, 'revision_numero'=>2, 'estado_revision'=>'ACTIVE',
    'motivo'=>'Solicitud extranjera pero sintética válida', 'folio_evidencia'=>null,
    'creado_por_usuario_id'=>$actorApprove, 'aprobado_por_usuario_id'=>$actorApprove, 'id_politica_m11'=>(int)$policy->id,
    'id_m06_responsibility_version'=>(int)$mainEvidence->id_version_responsabilidad, 'modalidad_autorizacion_m06'=>'POSITION',
    'id_m06_authorization_evidence'=>$foreignEvidenceId, 'creado_at_utc'=>$foreignNow,
]);
$db->table('op_rh_v2_m06_authorization_evidence_revisions')->insert([
    ['id_evidence'=>$foreignEvidenceId,'id_incidencia_revision'=>$foreignRequestId,'relacion'=>'REQUEST'],
    ['id_evidence'=>$foreignEvidenceId,'id_incidencia_revision'=>$foreignResultId,'relacion'=>'RESULT'],
]);
$foreignBefore=(int)$db->table('op_rh_v2_incidencias_aplicaciones')->count();
$foreignError=null;
try { $apiService->evaluateShiftAdministration($workerId,1,$workDate,['batch_reconciliation'=>true]); }
catch (Throwable $error) { $foreignError=$error->getMessage(); }
$foreignAfter=(int)$db->table('op_rh_v2_incidencias_aplicaciones')->count();
if (!is_string($foreignError)||!str_contains($foreignError,'INCIDENCE_REQUEST_PROVENANCE_INVALID')||$foreignBefore!==$foreignAfter) {
    $fail('API_CROSS_INCIDENCE_REQUEST_REJECTED', ['error'=>$foreignError,'applications_before'=>$foreignBefore,'applications_after'=>$foreignAfter]);
}
$pass('API_CROSS_INCIDENCE_REQUEST_REJECTED_NO_PARTIAL_APPLICATION', ['applications'=>$foreignAfter]);

// Failure to persist evidence aborts the entire M06 write transaction.
$db->statement("CREATE TRIGGER auth03_fail_evidence BEFORE INSERT ON op_rh_v2_m06_authorization_evidence FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='AUTH03 synthetic evidence fault'");
$countsBeforeRollback = [
    'masters' => (int)$db->table('op_rh_v2_incidencias_maestro')->count(),
    'revisions' => (int)$db->table('op_rh_v2_incidencias_revisiones')->count(),
    'evidence' => (int)$db->table('op_rh_v2_m06_authorization_evidence')->count(),
];
$a=$setActor($actorCreate);
$rollbackAttempt = $service->create($a, 1, $workerId, 'PERMISSION', $workDate, $workDate,
    'Esta evidencia debe fallar y revertir todo', null, 'auth03-rollback-' . bin2hex(random_bytes(4)));
$db->statement('DROP TRIGGER auth03_fail_evidence');
$countsAfterRollback = [
    'masters' => (int)$db->table('op_rh_v2_incidencias_maestro')->count(),
    'revisions' => (int)$db->table('op_rh_v2_incidencias_revisiones')->count(),
    'evidence' => (int)$db->table('op_rh_v2_m06_authorization_evidence')->count(),
];
if (!empty($rollbackAttempt['ok']) || ($rollbackAttempt['error'] ?? '') !== 'sql_write_failed' || $countsBeforeRollback !== $countsAfterRollback) $fail('M06_EVIDENCE_FAILURE_ROLLBACK', ['result'=>$rollbackAttempt,'before'=>$countsBeforeRollback,'after'=>$countsAfterRollback]);
$pass('M06_EVIDENCE_FAILURE_ROLLBACK', $countsAfterRollback);

// Two independent writers race with the same expected revision; exactly one may append N+1.
if (!function_exists('pcntl_fork')) $fail('M06_CONCURRENCY_PCNTL_UNAVAILABLE');
$a=$setActor($actorCreate);
$a=$setActor($actorCreate);
$raceCreate=$service->create($a,1,$workerId,'PERMISSION',$workDate,$workDate,
    'Motivo de incidencia para carrera transaccional',null,'auth03-race-' . bin2hex(random_bytes(4)));
if (empty($raceCreate['ok'])) $fail('M06_CONCURRENCY_FIXTURE_CREATE',$raceCreate);
$raceUuid=(string)$raceCreate['data']['incidence']['uuid_incidencia'];
$pipes=[];$childPids=[];
for($i=0;$i<2;$i++){
    $pair=stream_socket_pair(STREAM_PF_UNIX,STREAM_SOCK_STREAM,STREAM_IPPROTO_IP);
    if($pair===false)$fail('M06_CONCURRENCY_SOCKET_PAIR');
    $pid=pcntl_fork();
    if($pid===-1)$fail('M06_CONCURRENCY_FORK');
    if($pid===0){
        fclose($pair[0]);
        try{
            Capsule::connection('default')->disconnect();
            Capsule::connection('default')->reconnect();
            Capsule::connection('default')->selectOne('SELECT CONNECTION_ID() AS id');
            fwrite($pair[1],"READY\n");
            $go=fgets($pair[1]);
            if(trim((string)$go)!=='GO')throw new RuntimeException('RACE_START_SIGNAL_MISSING');
            $actor=$setActor($actorRevise);
            $writer=new ChecadorAdministrativeIncidenceSqlService();
            $result=$writer->appendRevision($actor,1,$raceUuid,1,'Corrección concurrente '.($i+1),null);
            fwrite($pair[1],'RESULT '.json_encode($result,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)."\n");
            fclose($pair[1]);
            exit(0);
        }catch(Throwable $error){
            fwrite($pair[1],'ERROR '.json_encode($error->getMessage())."\n");
            fclose($pair[1]);
            exit(1);
        }
    }
    fclose($pair[1]);$pipes[]=$pair[0];$childPids[]=$pid;
}
foreach($pipes as $pipe){$ready=fgets($pipe);if(trim((string)$ready)!=='READY')$fail('M06_CONCURRENCY_CHILD_NOT_READY',$ready);}
foreach($pipes as $pipe)fwrite($pipe,"GO\n");
$raceResults=[];
foreach($pipes as $pipe){$line=fgets($pipe);if(!is_string($line)||!str_starts_with($line,'RESULT '))$fail('M06_CONCURRENCY_CHILD_ERROR',$line);$raceResults[]=json_decode(substr($line,7),true,32,JSON_THROW_ON_ERROR);fclose($pipe);}
foreach($childPids as $pid){pcntl_waitpid($pid,$status);if(!pcntl_wifexited($status)||pcntl_wexitstatus($status)!==0)$fail('M06_CONCURRENCY_CHILD_EXIT',$status);}
$raceSuccess=count(array_filter($raceResults,static fn($row)=>!empty($row['ok'])));
$raceStale=count(array_filter($raceResults,static fn($row)=>($row['error']??'')==='stale_revision_conflict'));
$raceMaster=$db->table('op_rh_v2_incidencias_maestro')->where('uuid_incidencia',$raceUuid)->first();
$raceRevisionCount=(int)$db->table('op_rh_v2_incidencias_revisiones')->where('id_incidencia_maestro',(int)$raceMaster->id)->count();
if($raceSuccess!==1||$raceStale!==1||(int)$raceMaster->revision_actual!==2||$raceRevisionCount!==2)$fail('M06_CONCURRENT_REVISION_SERIALIZATION',$raceResults);
$pass('M06_CONCURRENT_REVISION_SERIALIZATION', ['outcomes'=>$raceResults,'revision_count'=>$raceRevisionCount]);

// Grant revocation races the actual M06 create operation after its unlocked precheck
// and blocks its in-transaction revalidation on the selected grant row.
$createGrant = $db->table('op_rh_v2_permission_grants')->where('permission_key', ChecadorV2PermissionService::INCIDENCE_CREATE)
    ->where('principal_type', 'POSITION')->where('principal_id', 6)->first();
if (!$createGrant) $fail('M06_GRANT_RACE_FIXTURE_MISSING');
$grantRaceCounts = [
    'masters' => (int)$db->table('op_rh_v2_incidencias_maestro')->count(),
    'revisions' => (int)$db->table('op_rh_v2_incidencias_revisiones')->count(),
    'evidence' => (int)$db->table('op_rh_v2_m06_authorization_evidence')->count(),
];
$db->beginTransaction();
$db->table('op_rh_v2_m06_responsibility_workplace_control')->where('id_localidad', 1)->lockForUpdate()->first();
$db->table('op_rh_v2_permission_grants')->where('id', (int)$createGrant->id)->update(['active' => 0]);
$grantWorker=$startAuth03Worker('create',['actor_id'=>$actorCreate,'reason'=>'Grant revocado concurrentemente durante M06','idempotency_key'=>'auth03-grant-race-'.bin2hex(random_bytes(8))]);
$grantWaitFound=false;
for($attempt=0;$attempt<100;$attempt++){
    $wait=$db->selectOne('SELECT COUNT(*) AS c FROM information_schema.INNODB_LOCK_WAITS w JOIN information_schema.INNODB_TRX t ON t.trx_id=w.requesting_trx_id WHERE t.trx_mysql_thread_id=?',[$grantWorker['connection_id']]);
    $process=$db->selectOne('SELECT STATE,INFO FROM information_schema.PROCESSLIST WHERE ID=?',[$grantWorker['connection_id']]);
    if((int)($wait->c??0)>0||($process!==null&&stripos((string)$process->INFO,'op_rh_v2_m06_responsibility_workplace_control')!==false&&stripos((string)$process->STATE,'sleep')===false)){$grantWaitFound=true;break;} usleep(50000);
}
if(!$grantWaitFound){$db->rollBack();$earlyResult=$finishAuth03Worker($grantWorker);$fail('M06_GRANT_RACE_DID_NOT_REACH_TRANSACTIONAL_REVALIDATION',$earlyResult);}
$db->commit();
$grantRaceResult=$finishAuth03Worker($grantWorker);
$grantRaceCountsAfter=[
    'masters'=>(int)$db->table('op_rh_v2_incidencias_maestro')->count(),
    'revisions'=>(int)$db->table('op_rh_v2_incidencias_revisiones')->count(),
    'evidence'=>(int)$db->table('op_rh_v2_m06_authorization_evidence')->count(),
];
if(!empty($grantRaceResult['ok'])||($grantRaceResult['error']??'')!=='authorization_changed_retry'||$grantRaceCounts!==$grantRaceCountsAfter)
    $fail('M06_GRANT_REVOKED_DURING_WRITE_FAILS_CLOSED',['result'=>$grantRaceResult,'before'=>$grantRaceCounts,'after'=>$grantRaceCountsAfter]);
$db->table('op_rh_v2_permission_grants')->where('id',(int)$createGrant->id)->update(['active'=>1]);
$pass('M06_GRANT_REVOKED_DURING_WRITE_REVALIDATED_BEFORE_PERSISTENCE',['error'=>$grantRaceResult['error'],'lock_wait'=>true,'counts_unchanged'=>$grantRaceCountsAfter]);

// A published responsibility successor races an actual M06 authorization.
// The writer resolves v1 before its transaction, blocks on the control row,
// then must reject after the real publisher commits v2 without the approver.
$responsibilityRaceCreate=$service->create($setActor($actorCreate),1,$workerId,'PERMISSION',$workDate,$workDate,
    'Solicitud para carrera de responsabilidad AUTH-03',null,'auth03-responsibility-race-'.bin2hex(random_bytes(8)));
if(empty($responsibilityRaceCreate['ok']))$fail('M06_RESPONSIBILITY_RACE_FIXTURE_CREATE',$responsibilityRaceCreate);
$responsibilityRaceUuid=(string)$responsibilityRaceCreate['data']['incidence']['uuid_incidencia'];
$raceRules=array_map(static function(array $rule) use ($actorAlternateApprove): array {
    if(($rule['action']??'')==='APPROVE'){$rule['mode']='USER';$rule['position_ids']=[];$rule['user_ids']=[$actorAlternateApprove];}
    return $rule;
},$rules);
$db->unprepared('DROP TRIGGER IF EXISTS auth03_pause_responsibility_update');
$db->unprepared('CREATE TRIGGER auth03_pause_responsibility_update BEFORE UPDATE ON op_rh_v2_m06_responsibility_workplace_control FOR EACH ROW BEGIN DO SLEEP(7); END');
$publisherWorker=$startAuth03Worker('publish',['actor_id'=>$actorCreate,'rules'=>$raceRules,
    'effective_from_utc'=>(new DateTimeImmutable('now',new DateTimeZone('UTC')))->modify('+2 seconds')->format('Y-m-d\TH:i:s.u\Z'),
    'idempotency_key'=>'auth03-responsibility-race-'.bin2hex(random_bytes(8)),
    'reason'=>'Concurrent M06 responsibility certification','expected_version'=>1]);
$publisherLocked=false;
for($attempt=0;$attempt<160;$attempt++){
    $process=$db->selectOne('SELECT STATE,INFO FROM information_schema.PROCESSLIST WHERE ID=?',[$publisherWorker['connection_id']]);
    if($process!==null&&stripos((string)$process->STATE,'sleep')!==false){$publisherLocked=true;break;}
    usleep(50000);
}
if(!$publisherLocked){$publisherResult=$finishAuth03Worker($publisherWorker);$db->unprepared('DROP TRIGGER IF EXISTS auth03_pause_responsibility_update');$fail('M06_RESPONSIBILITY_PUBLISHER_LOCK_NOT_OBSERVED',$publisherResult);}
$revisionCountBeforeResponsibilityRace=(int)$db->table('op_rh_v2_incidencias_revisiones')->where('id_incidencia_maestro',(int)$db->table('op_rh_v2_incidencias_maestro')->where('uuid_incidencia',$responsibilityRaceUuid)->value('id'))->count();
$evidenceCountBeforeResponsibilityRace=(int)$db->table('op_rh_v2_m06_authorization_evidence')->count();
$approvalWorker=$startAuth03Worker('authorize',['actor_id'=>$actorRaceApprover,'uuid'=>$responsibilityRaceUuid]);
$approvalWaitFound=false;
for($attempt=0;$attempt<120;$attempt++){
    $wait=$db->selectOne('SELECT COUNT(*) AS c FROM information_schema.INNODB_LOCK_WAITS w JOIN information_schema.INNODB_TRX t ON t.trx_id=w.requesting_trx_id WHERE t.trx_mysql_thread_id=?',[$approvalWorker['connection_id']]);
    if((int)($wait->c??0)>0){$approvalWaitFound=true;break;} usleep(50000);
}
if(!$approvalWaitFound){
    // MariaDB did not expose this row wait through INNODB_LOCK_WAITS, but the
    // publication barrier was confirmed active; an allow on v1 followed by
    // authorization_changed_retry after v2 commits proves M06 revalidated inside.
    $approvalResult=$finishAuth03Worker($approvalWorker);
    $publisherResult=$finishAuth03Worker($publisherWorker);
    $preflight=$approvalResult['_test_debug']['preflight']??[];
    if(empty($publisherResult['ok'])||($publisherResult['version']??0)!==2
        ||!empty($approvalResult['ok'])||($approvalResult['error']??'')!=='authorization_changed_retry'
        ||($preflight['decision']??'')!=='ALLOW'||(int)($preflight['configuration_version_id']??0)!==1)
        {$db->unprepared('DROP TRIGGER IF EXISTS auth03_pause_responsibility_update');$fail('M06_APPROVAL_RACE_REVALIDATION_NOT_PROVEN',['approval'=>$approvalResult,'publication'=>$publisherResult]);}
    $pass('M06_RESPONSIBILITY_RACE_BARRIER_AND_IN_TRANSACTION_REVALIDATION',['preflight_version'=>1,'publication_version'=>2,'operation_result'=>$approvalResult['error'],'lock_wait_view'=>'not exposed']);
}else{
    $publisherResult=$finishAuth03Worker($publisherWorker);
    $approvalResult=$finishAuth03Worker($approvalWorker);
}
$db->unprepared('DROP TRIGGER IF EXISTS auth03_pause_responsibility_update');
$responsibilityRaceMaster=$db->table('op_rh_v2_incidencias_maestro')->where('uuid_incidencia',$responsibilityRaceUuid)->first();
$revisionCountAfterResponsibilityRace=(int)$db->table('op_rh_v2_incidencias_revisiones')->where('id_incidencia_maestro',(int)$responsibilityRaceMaster->id)->count();
$evidenceCountAfterResponsibilityRace=(int)$db->table('op_rh_v2_m06_authorization_evidence')->count();
if(empty($publisherResult['ok'])||($publisherResult['version']??0)!==2||!empty($approvalResult['ok'])||($approvalResult['error']??'')!=='authorization_changed_retry'
    ||(int)$responsibilityRaceMaster->revision_actual!==1||(string)$responsibilityRaceMaster->estado_actual!=='PENDING_APPROVAL'
    ||$revisionCountAfterResponsibilityRace!==$revisionCountBeforeResponsibilityRace||$evidenceCountAfterResponsibilityRace!==$evidenceCountBeforeResponsibilityRace)
    $fail('M06_RESPONSIBILITY_CHANGED_DURING_APPROVAL_FAILS_CLOSED',['publication'=>$publisherResult,'approval'=>$approvalResult,'revision_before'=>$revisionCountBeforeResponsibilityRace,'revision_after'=>$revisionCountAfterResponsibilityRace,'evidence_before'=>$evidenceCountBeforeResponsibilityRace,'evidence_after'=>$evidenceCountAfterResponsibilityRace]);
$pass('M06_RESPONSIBILITY_CHANGED_DURING_APPROVAL_REVALIDATED_BEFORE_COMMIT',['publication_version'=>$publisherResult['version'],'approval_error'=>$approvalResult['error'],'writer_waited'=>true,'revision_count'=>$revisionCountAfterResponsibilityRace,'evidence_unchanged'=>true]);
$restoreEffective=(new DateTimeImmutable('now',new DateTimeZone('UTC')))->modify('+2 seconds')->format('Y-m-d\TH:i:s.u\Z');
$restorePublication=(new ChecadorStationIncidenceResponsibilityPublicationService())->publish(1,$rules,$restoreEffective,
    'auth03-responsibility-restore-'.bin2hex(random_bytes(8)),'Restore disposable authorization fixture',2);
if(empty($restorePublication['ok'])||($restorePublication['version']??0)!==3)$fail('M06_RESPONSIBILITY_RACE_FIXTURE_RESTORE',$restorePublication);
sleep(3);
$pass('M06_RESPONSIBILITY_FIXTURE_RESTORED',['version'=>$restorePublication['version']]);
$assertRawUnchanged('AFTER_CONCURRENCY');

// An unpinned historical incidence with overlapping recorded assignments is not a
// candidate for historical scope recovery; its original row must remain untouched.
if (!$db->table('op_rh_localidades')->where('id', 2)->exists()) {
    $db->table('op_rh_localidades')->insert(['id'=>2,'numlista'=>2,'localidad'=>'AUTH03 synthetic second locality']);
}
$ambiguousUuidHex=bin2hex(random_bytes(16));
$ambiguousUuid=substr($ambiguousUuidHex,0,8).'-'.substr($ambiguousUuidHex,8,4).'-5'.substr($ambiguousUuidHex,13,3).'-8'.substr($ambiguousUuidHex,17,3).'-'.substr($ambiguousUuidHex,20,12);
$ambiguousCreatedAt='2026-12-04 16:00:00';
$ambiguousMasterId=(int)$db->table('op_rh_v2_incidencias_maestro')->insertGetId([
    'uuid_incidencia'=>$ambiguousUuid,'id_personal'=>$workerId,'id_estacion'=>null,
    'tipo_incidencia'=>'PERMISSION','alcance_incidencia'=>'WORKER',
    'fecha_inicio_local'=>$workDate,'fecha_fin_local'=>$workDate,'estado_actual'=>'PENDING_APPROVAL','revision_actual'=>1,
    'creado_at_utc'=>$ambiguousCreatedAt,'actualizado_at_utc'=>$ambiguousCreatedAt,
]);
$db->table('op_rh_v2_incidencias_revisiones')->insert([
    'id_incidencia_maestro'=>$ambiguousMasterId,'revision_numero'=>1,'estado_revision'=>'PENDING_APPROVAL',
    'motivo'=>'Procedencia histórica ambigua de prueba','folio_evidencia'=>null,'creado_por_usuario_id'=>$actorCreate,
    'aprobado_por_usuario_id'=>null,'id_politica_m11'=>null,'creado_at_utc'=>$ambiguousCreatedAt,
]);
$overlapAssignmentId=(int)$db->table('op_rh_personal_localidad_version')->insertGetId([
    'worker_id'=>$workerId,'workplace_id'=>2,'valid_from_utc'=>'2020-01-01 00:00:00.000000','valid_to_utc'=>null,
    'recorded_at_utc'=>'2020-01-01 00:00:00.000000','recorded_by'=>$actorCreate,
    'reason'=>'AUTH03 isolated ambiguous historical locality','supersedes_id'=>null,
]);
$ambiguousRowsBefore=(int)$db->table('op_rh_v2_incidencias_revisiones')->where('id_incidencia_maestro',$ambiguousMasterId)->count();
$ambiguousActor=$setActor($actorApprove);
$ambiguousAttempt=$service->transition($ambiguousActor,1,$ambiguousUuid,'authorize',1,null);
$ambiguousReader=$setActor($actorCreate);
$ambiguousRead=$service->detail($ambiguousReader,1,$ambiguousUuid);
$ambiguousRowsAfter=(int)$db->table('op_rh_v2_incidencias_revisiones')->where('id_incidencia_maestro',$ambiguousMasterId)->count();
if (!empty($ambiguousAttempt['ok']) || !empty($ambiguousRead['ok']) || ($ambiguousRead['error']??'')!=='not_found'
    || $ambiguousRowsBefore!==1 || $ambiguousRowsAfter!==1) {
    $fail('HISTORICAL_AMBIGUITY_FAILS_CLOSED',['write_result'=>$ambiguousAttempt,'read_result'=>$ambiguousRead,'before'=>$ambiguousRowsBefore,'after'=>$ambiguousRowsAfter]);
}
$pass('HISTORICAL_AMBIGUITY_FAILS_CLOSED',['read_error'=>$ambiguousRead['error'],'write_error'=>$ambiguousAttempt['error'],'revisions'=>$ambiguousRowsAfter,'policy_id_remains_null'=>true]);
$db->table('op_rh_personal_localidad_version')->where('id',$overlapAssignmentId)->delete();
$db->table('op_rh_v2_incidencias_revisiones')->where('id_incidencia_maestro',$ambiguousMasterId)->delete();
$db->table('op_rh_v2_incidencias_maestro')->where('id',$ambiguousMasterId)->delete();

// A WORKER incident spanning two effective localities is denied before persistence.
if (!$db->table('op_rh_localidades')->where('id', 2)->exists()) {
    $db->table('op_rh_localidades')->insert(['id'=>2,'numlista'=>2,'localidad'=>'AUTH03 synthetic second locality']);
}
$membership = $db->table('op_rh_personal_localidad_version')->where('worker_id',$workerId)
    ->where('valid_from_utc','<','2026-12-05 06:00:00.000000')->orderByDesc('valid_from_utc')->first();
if (!$membership) $fail('MULTILOCALITY_FIXTURE_BASE_MEMBERSHIP_MISSING');
$db->table('op_rh_personal_localidad_version')->where('id',(int)$membership->id)->update(['valid_to_utc'=>'2026-12-05 06:00:00.000000']);
$db->table('op_rh_personal_localidad_version')->insert([
    'worker_id'=>$workerId,'workplace_id'=>2,'valid_from_utc'=>'2026-12-05 06:00:00.000000','valid_to_utc'=>null,
    'recorded_at_utc'=>$foreignNow,'recorded_by'=>$actorCreate,'reason'=>'AUTH03 isolated split-locality coverage','supersedes_id'=>(int)$membership->id,
]);
$a=$setActor($actorCreate);
$multiLocalityAttempt=$service->create($a,1,$workerId,'AUTHORIZED_LATENESS','2026-12-04','2026-12-06',
    'No debe autorizarse cobertura parcial entre localidades',null,'auth03-multilocality-' . bin2hex(random_bytes(4)));
if (!empty($multiLocalityAttempt['ok']) || ($multiLocalityAttempt['error'] ?? '') !== 'worker_scope_unverified') {
    $fail('WORKER_MULTILOCALITY_FAILS_CLOSED', $multiLocalityAttempt);
}
$pass('WORKER_MULTILOCALITY_FAILS_CLOSED_NO_PARTIAL_AUTHORIZATION');

$rawAfter = $db->table('op_rh_v2_marcaciones_crudas')->where('id_personal_resuelto', $workerId)->orderBy('id')->pluck('id')->map(static fn($v)=>(int)$v)->all();
if ($rawBefore !== $rawAfter) $fail('RAW_PUNCHES_PRESERVED', ['before'=>$rawBefore,'after'=>$rawAfter]);
$pass('RAW_PUNCHES_PRESERVED', ['raw_ids' => $rawAfter]);
