<?php

declare(strict_types=1);

use App\Core\Auth;
use App\Core\Database;
use App\Models\Usuario;
use App\Services\ChecadorAccessService;
use App\Services\ChecadorPortalWorkerIdentityService;
use App\Services\ChecadorRemoteAttendanceService;
use App\Services\ChecadorOperationalPeriod;
use App\Services\ChecadorWeeklyScheduleService;
use App\Services\WorkerWorkplaceAssignmentResolver;
use App\Services\WorkerWorkplaceAssignmentVersionService;
use Illuminate\Database\Capsule\Manager as Capsule;

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../scripts/migrate_worker_workplace_assignment_versions.php';

foreach (['DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD'] as $key) {
    $value = getenv($key);
    if (!is_string($value) || $value === '') {
        fwrite(STDERR, "REFUSED: incomplete isolated MariaDB connection settings.\n");
        exit(2);
    }
    $_ENV[$key] = $value;
}
if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'remote_final07_test'
    || getenv('DB_HOST') !== '127.0.0.1') {
    fwrite(STDERR, "REFUSED: test writes are restricted to remote_final07_test on loopback.\n");
    exit(2);
}
$_ENV['APP_ENV'] = 'testing';
$_ENV['CHECADOR_ADVANCED_DEMO_ENABLED'] = '0';
putenv('APP_ENV=testing');
putenv('CHECADOR_ADVANCED_DEMO_ENABLED=0');

Database::initialize();
$connection = Capsule::connection('default');
$server = $connection->selectOne('SELECT DATABASE() AS db, @@hostname AS host, VERSION() AS version');
$expectedServerHost = getenv('REMOTE_FINAL07_EXPECTED_HOST') ?: 'remote-final07-isolated';
$expectedDataDir = getenv('REMOTE_FINAL07_EXPECTED_DATADIR');
$actualDataDir = (string) $connection->selectOne('SELECT @@datadir AS datadir')->datadir;
if ((string) ($server->db ?? '') !== 'remote_final07_test'
    || (string) ($server->host ?? '') !== $expectedServerHost
    || ($expectedDataDir !== false && rtrim($actualDataDir, '/') !== rtrim($expectedDataDir, '/'))
    || !str_contains((string) ($server->version ?? ''), 'MariaDB')) {
    fwrite(STDERR, "REFUSED: MariaDB identity did not match the disposable target.\n");
    exit(2);
}
echo 'ISOLATED_DATABASE=' . $server->db . ' ' . $server->version . "\n";

if (!Capsule::schema()->hasTable('op_rh_personal_localidad_version')) {
    WorkerWorkplaceAssignmentVersionsMigration::up();
}

$passed = 0;
$failed = 0;
$assert = static function (bool $condition, string $name) use (&$passed, &$failed): void {
    echo ($condition ? 'PASS ' : 'FAIL ') . $name . "\n";
    $condition ? $passed++ : $failed++;
};
$diagnose = static function (string $label, array $result): void {
    if (!empty($result['ok'])) return;
    $safe = array_intersect_key($result, array_flip(['code', 'error', 'message', 'state', 'configuration_state']));
    echo 'DIAGNOSTIC ' . $label . '=' . json_encode($safe, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
};

$_SESSION = ['usuario' => ['id' => 9090, 'nombre' => 'Operador autorizado fixture']];
Auth::forget();
$fixedClock = null;
$utcClock = static function () use ($connection, &$fixedClock): DateTimeImmutable {
    if ($fixedClock instanceof DateTimeImmutable) return $fixedClock;
    $row = $connection->selectOne('SELECT UTC_TIMESTAMP(6) AS now_utc');
    return new DateTimeImmutable((string) $row->now_utc, new DateTimeZone('UTC'));
};
$scopeResolver = static function (int $workplaceId): array {
    $workplaces = [
        ['id' => 1, 'nombre' => 'Localidad sintética central'],
        ['id' => 6, 'nombre' => 'Localidad sintética norte'],
    ];
    return [
        'allowed' => $workplaceId === 0 || in_array($workplaceId, [1, 6], true),
        'workplaces' => $workplaceId === 0 ? $workplaces : array_values(array_filter(
            $workplaces,
            static fn(array $place): bool => $place['id'] === $workplaceId
        )),
    ];
};
$permissionResolver = static fn(int $actorId, int $workplaceId): array => [
    'allowed' => $actorId === 9090 && ($workplaceId === 0 || in_array($workplaceId, [1, 6], true)),
    'validity_supported' => true,
    'principal_type' => 'POSITION',
    'principal_id' => 25,
    'grant_id' => 25,
];
$rosterResolver = static function (int $workplaceId, string $timezone, string $today): array {
    $workers = $workplaceId === 1
        ? [['worker_id' => 9300, 'full_name' => 'Empleado de prueba central', 'employee_number' => '9300']]
        : [
            ['worker_id' => 9312, 'full_name' => 'Empleado de prueba norte', 'employee_number' => '9312'],
            ['worker_id' => 9313, 'full_name' => 'Recuperación parcial', 'employee_number' => '9313'],
            ['worker_id' => 9320, 'full_name' => 'Autorización propia fixture', 'employee_number' => '9320'],
            ['worker_id' => 9314, 'full_name' => 'Vigencia parcial fixture', 'employee_number' => '9314'],
        ];
    return ['status' => 'ready', 'workers' => $workers];
};
$timezoneResolver = static fn(int $workplaceId, ?string $date = null): ?string =>
    in_array($workplaceId, [1, 6], true) ? 'America/Mexico_City' : null;
$service = static fn(): ChecadorRemoteAttendanceService => new ChecadorRemoteAttendanceService(
    $permissionResolver,
    $scopeResolver,
    $rosterResolver,
    $timezoneResolver,
    $utcClock
);

$systemsGrantCount = Capsule::table('op_rh_v2_permission_grants')
    ->whereIn('permission_key', [
        'checador.asistencia.remota.administrar',
        'checador.programacion.leer',
        'checador.programacion.editar',
    ])->count();
$positionTwoPolicy = ChecadorAccessService::systemsDepartmentPolicy(9093);
$positionTwentyFivePolicy = ChecadorAccessService::systemsDepartmentPolicy(9090);
$nonSystemsPolicy = ChecadorAccessService::systemsDepartmentPolicy(9091);
$inactiveSystemsPolicy = ChecadorAccessService::systemsDepartmentPolicy(9092);
$systemsScopeWithoutGrant = ChecadorAccessService::authorizeRemoteAttendance();
$systemsScheduleWithoutGrant = ChecadorAccessService::authorizeRemoteScheduling(6, 'editar');
$defaultAdminService = new ChecadorRemoteAttendanceService();
$defaultContextWithoutGrant = $defaultAdminService->remoteSourcePolicyContext(9090, 6);
$defaultGlobalDirectoryWithoutGrant = $defaultAdminService->directory(9090, 0, 1, 0, 10, '');
$assert($systemsGrantCount === 0 && !empty($positionTwoPolicy['allowed'])
    && !empty($positionTwentyFivePolicy['allowed']) && empty($nonSystemsPolicy['allowed'])
    && empty($inactiveSystemsPolicy['allowed']) && empty($systemsScopeWithoutGrant['allowed'])
    && empty($systemsScheduleWithoutGrant['allowed']) && $defaultContextWithoutGrant === null
    && empty($defaultGlobalDirectoryWithoutGrant['ok']),
    'active Systems membership alone does not authorize remote administration, schedules or the global directory without explicit grants');

$grantStart = $utcClock()->format('Y-m-d H:i:s.u');
Capsule::table('op_rh_v2_permission_grants')->insert([
    [
        'permission_key' => 'checador.asistencia.remota.administrar',
        'principal_type' => 'POSITION', 'principal_id' => 25,
        'granted' => 1, 'active' => 1,
        'valid_from_utc' => $grantStart, 'valid_until_utc' => null,
        'reason' => 'Grant sintético explícito por puesto para prueba aislada',
        'source_task' => 'REMOTE-FINAL-PORTAL3-05-TEST', 'updated_by_user_id' => 9090,
    ],
    [
        'permission_key' => 'checador.programacion.leer',
        'principal_type' => 'USER', 'principal_id' => 9090,
        'granted' => 1, 'active' => 1,
        'valid_from_utc' => $grantStart, 'valid_until_utc' => null,
        'reason' => 'Grant sintético individual para prueba aislada',
        'source_task' => 'REMOTE-FINAL-PORTAL3-05-TEST', 'updated_by_user_id' => 9090,
    ],
    [
        'permission_key' => 'checador.programacion.editar',
        'principal_type' => 'USER', 'principal_id' => 9090,
        'granted' => 1, 'active' => 1,
        'valid_from_utc' => $grantStart, 'valid_until_utc' => null,
        'reason' => 'Grant sintético individual para prueba aislada',
        'source_task' => 'REMOTE-FINAL-PORTAL3-05-TEST', 'updated_by_user_id' => 9090,
    ],
]);
$systemsScope = ChecadorAccessService::authorizeRemoteAttendance();
$systemsSchedule = ChecadorAccessService::authorizeRemoteScheduling(6, 'editar');
$technicalSchedule = ChecadorAccessService::authorizeScheduling(6, 'editar');
$defaultContextWithGrant = $defaultAdminService->remoteSourcePolicyContext(9090, 6);
$assert(!empty($systemsScope['allowed']) && count($systemsScope['workplaces'] ?? []) === 2
    && !empty($systemsSchedule['allowed']) && array_column($systemsSchedule['workplaces'] ?? [], 'id') === [6]
    && empty($technicalSchedule['allowed'])
    && is_array($defaultContextWithGrant) && ($defaultContextWithGrant['today_local'] ?? '') !== '',
    'an explicit position grant plus editable Systems ACL authorizes the complete remote scope; individual schedule grant stays locality-bound and the production resolver returns effective permission');
$positionRemoteGrant = Capsule::table('op_rh_v2_permission_grants')
    ->where('permission_key', 'checador.asistencia.remota.administrar')
    ->where('principal_type', 'POSITION')->where('principal_id', 25);
$positionRemoteGrant->update(['valid_from_utc' => '2099-01-01 00:00:00.000000']);
$futureSystemsScope = ChecadorAccessService::authorizeRemoteAttendance(6);
$positionRemoteGrant->update(['valid_from_utc' => $grantStart]);
Capsule::table('op_rh_v2_permission_grants')->insert([
    'permission_key' => 'checador.asistencia.remota.administrar',
    'principal_type' => 'USER', 'principal_id' => 9090,
    'granted' => 0, 'active' => 1,
    'valid_from_utc' => $grantStart, 'valid_until_utc' => null,
    'reason' => 'Denegación individual sintética',
    'source_task' => 'REMOTE-FINAL-PORTAL3-05-TEST', 'updated_by_user_id' => 9090,
]);
$individuallyDeniedSystemsScope = ChecadorAccessService::authorizeRemoteAttendance(6);
Capsule::table('op_rh_v2_permission_grants')->where('permission_key', 'checador.asistencia.remota.administrar')
    ->where('principal_type', 'USER')->where('principal_id', 9090)->delete();
$assert(empty($futureSystemsScope['allowed']) && empty($individuallyDeniedSystemsScope['allowed']),
    'MariaDB rejects a future role grant and an individual denial overrides the active position grant');

$_SESSION['usuario']['id'] = 9093;
Auth::forget();
$positionTwoScope = ChecadorAccessService::authorizeRemoteAttendance();
$positionTwoSchedule = ChecadorAccessService::authorizeRemoteScheduling(1, 'leer');
$_SESSION['usuario']['id'] = 9090;
Auth::forget();
$assert(empty($positionTwoScope['allowed']) && empty($positionTwoSchedule['allowed']),
    'a different active Systems position without an effective grant remains denied');
Capsule::table('op_rh_v2_permission_grants')->where('permission_key', 'checador.programacion.editar')
    ->where('principal_type', 'USER')->where('principal_id', 9090)
    ->update(['valid_until_utc' => '2000-01-01 00:00:00.000000']);
$expiredSystemsSchedule = ChecadorAccessService::authorizeScheduling(6, 'editar');
Capsule::table('op_rh_v2_permission_grants')->where('permission_key', 'checador.programacion.editar')
    ->where('principal_type', 'USER')->where('principal_id', 9090)->update(['valid_until_utc' => null]);
$assert(empty($expiredSystemsSchedule['allowed']),
    'MariaDB schedule permission rejects an expired individual UTC window');

$identityInsert = static function (int $userId, int $workerId, string $reason) use ($connection): int {
    return (int) $connection->table('op_rh_v2_portal_worker_identity')->insertGetId([
        'id_usuario' => $userId,
        'id_personal' => $workerId,
        'valido_desde_utc' => '2026-12-18 00:00:00.000000',
        'valido_hasta_utc' => null,
        'estado' => 'ACTIVE',
        'asignado_por_usuario_id' => 9090,
        'motivo' => $reason,
        'autorizacion_json' => json_encode(['fixture' => 'remote-final07', 'actor' => 9090], JSON_THROW_ON_ERROR),
        'creado_at_utc' => $connection->selectOne('SELECT UTC_TIMESTAMP(6) AS now_utc')->now_utc,
    ]);
};

$identity9312 = $identityInsert(9001, 9312, 'Cuenta vinculada fixture RH9312');
$identity9313 = $identityInsert(9002, 9313, 'Cuenta vinculada fixture recuperación parcial');
$identity9300 = $identityInsert(9003, 9300, 'Cuenta vinculada fixture Localidad sintética central');
$identity9320 = $identityInsert(9090, 9320, 'Vínculo propio fixture para denegación');
$versionWriter = new WorkerWorkplaceAssignmentVersionService();
$versionWriter->appendVersion(9300, 1, '2020-01-01T00:00:00.000000Z', null, 9090, 'Adscripción histórica fixture Localidad sintética central');
$versionWriter->appendVersion(9313, 6, '2020-01-01T00:00:00.000000Z', null, 9090, 'Adscripción existente fixture recuperación parcial');
$versionWriter->appendVersion(9315, 6, '2020-01-01T00:00:00.000000Z', null, 9090, 'Adscripción existente fixture capacidades sin vínculo');
$versionWriter->appendVersion(9320, 6, '2020-01-01T00:00:00.000000Z', null, 9090, 'Adscripción existente fixture autoautorización');
$personalPage = (new App\Services\ChecadorEmployeeRemoteAttendanceService())->page(9090);
$personalPending = array_column($personalPage['pending_requirements'] ?? [], 'code');
$assert(!empty($personalPage['ok']) && (int) ($personalPage['worker_id'] ?? 0) === 9320
    && (int) ($personalPage['workplace_id'] ?? 0) === 6
    && ($personalPage['authorization_state'] ?? '') === 'NONE'
    && ($personalPage['schedule']['status'] ?? '') !== 'assigned'
    && ($personalPage['telegram_state'] ?? '') !== 'VERIFIED'
    && empty($personalPage['can_capture'])
    && in_array('authorization', $personalPending, true)
    && in_array('schedule', $personalPending, true)
    && in_array('telegram', $personalPending, true),
    'a valid linked employee can load Mi asistencia with pending schedule, authorization and Telegram while capture stays disabled');

$dateForSunday = static function (string $today): string {
    $date = ChecadorWeeklyScheduleService::firstWeekdayOnOrAfter('DOMINGO', $today);
    if ($date === null) throw new RuntimeException('Could not determine the fixture Sunday.');
    if ($date === $today) $date = (new DateTimeImmutable($date, new DateTimeZone('UTC')))->modify('+7 days')->format('Y-m-d');
    return $date;
};
$now = $utcClock();
$todayLocal = ChecadorOperationalPeriod::currentLocalDate('America/Mexico_City', $now);
if (!is_string($todayLocal) || $todayLocal === '') throw new RuntimeException('Could not resolve local fixture date.');
$effectiveSunday = $dateForSunday($todayLocal);
$effectiveEnd = (new DateTimeImmutable($effectiveSunday, new DateTimeZone('UTC')))->modify('+6 days')->format('Y-m-d');
$startLocal = $effectiveSunday . 'T00:00';

$assert(Capsule::table('op_rh_personal_localidad_version')->where('worker_id', 9312)->count() === 0
    && Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 9312)->count() === 0
    && Capsule::table('op_rh_v2_portal_remote_attendance_authorizations')->where('identity_id', $identity9312)->count() === 0,
    'RH9312 begins with a linked account but no canonical assignment, schedule or remote authorization');

$resolver = new WorkerWorkplaceAssignmentResolver();
$preBridge = $service()->scheduleEditor(9090, 6, 9312, $effectiveSunday);
$diagnose('pre_bridge_editor', $preBridge);
$assert(!empty($preBridge['ok']) && !empty($preBridge['editor']['assignment_pre_bridge']),
    'the editor clearly marks a missing assignment as pre-bridge before the operator confirms RH locality');
$preBridgeSchedule = [
    'effective_start_date' => $effectiveSunday,
    'schedule' => array_fill_keys(['LUNES', 'MARTES', 'MIERCOLES', 'JUEVES', 'VIERNES', 'SABADO', 'DOMINGO'], 'REST'),
    'profiles_by_day' => [],
    'expected_assignment_ids' => array_fill_keys(['LUNES', 'MARTES', 'MIERCOLES', 'JUEVES', 'VIERNES', 'SABADO', 'DOMINGO'], 0),
    'idempotency_key' => 'remote-final07-pre-bridge-0001',
    'reason' => 'Debe rechazarse mientras no exista adscripción canónica',
];
$preBridgeRowsBefore = Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 9312)->count();
$preBridgeAuditsBefore = Capsule::table('op_rh_v2_turnos_audit_log')->where('id_personal', 9312)->count();
$preBridgeWrite = $service()->saveRemoteWorkerSchedule(9090, 6, 9312, $preBridgeSchedule);
$assert(empty($preBridgeWrite['ok']) && ($preBridgeWrite['code'] ?? '') === 'membership_unverified'
    && Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 9312)->count() === $preBridgeRowsBefore
    && Capsule::table('op_rh_v2_turnos_audit_log')->where('id_personal', 9312)->count() === $preBridgeAuditsBefore,
    'pre-bridge schedule save fails closed without creating assignment or audit rows');
$bridge = $service()->confirmWorkplaceAssignment(9090, 9312);
$assignment = Capsule::table('op_rh_personal_localidad_version')->where('worker_id', 9312)->first();
$assignmentNow = $utcClock()->format('Y-m-d\\TH:i:s.u\\Z');
$assignmentResolved = $resolver->resolveAssignments(9312, $assignmentNow, $assignmentNow);
$assert(!empty($bridge['ok']) && !empty($bridge['bridged']) && (int) ($bridge['workplace_id'] ?? 0) === 6
    && (int) ($assignment->recorded_by ?? 0) === 9090
    && (string) ($assignment->reason ?? '') === 'Habilitación de asistencia remota'
    && ($assignmentResolved['status'] ?? '') === 'RESOLVED_SINGLE'
    && (int) ($assignmentResolved['assignments'][0]['workplace_id'] ?? 0) === 6,
    'RH9312 bridge maps physical station 6 to canonical Localidad sintética norte 6 and reads back the actual actor and locality');
$bridgeRetry = $service()->confirmWorkplaceAssignment(9090, 9312);
$assert(!empty($bridgeRetry['ok']) && !empty($bridgeRetry['reused'])
    && Capsule::table('op_rh_personal_localidad_version')->where('worker_id', 9312)->count() === 1,
    'retry after assignment confirmation reuses the same canonical history without duplicating it');
$existingPartialIdentity = Capsule::table('op_rh_v2_portal_worker_identity')->where('id_personal', 9312)
    ->where('id_usuario', 9001)->where('estado', 'ACTIVE')->count();
$assert($existingPartialIdentity === 1
    && (int) ($assignment->workplace_id ?? 0) === 6
    && Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 9312)->count() === 0
    && Capsule::table('op_rh_v2_portal_remote_attendance_authorizations')->where('identity_id', $identity9312)->count() === 0,
    'existing RH9312 partial state (linked account and confirmed Localidad sintética norte locality, no schedule or authorization) is recognized for recovery');

$editorBeforeSave = $service()->scheduleEditor(9090, 6, 9312, $effectiveSunday);
$diagnose('editor_before_save', $editorBeforeSave);
$assert(!empty($editorBeforeSave['ok']) && empty($editorBeforeSave['editor']['assignment_pre_bridge'])
    && count($editorBeforeSave['editor']['days'] ?? []) === 7,
    'the same Sunday-through-Saturday week is immediately editable after the bridge readback');

$weekdays = ['LUNES', 'MARTES', 'MIERCOLES', 'JUEVES', 'VIERNES', 'SABADO', 'DOMINGO'];
$profile = ['start_time' => '08:00', 'end_time' => '17:00', 'meal_enabled' => false, 'meal_start' => '', 'meal_end' => ''];
$scheduleInput = static function (int $workerId, string $start, string $key) use ($weekdays, $profile): array {
    $schedule = array_fill_keys($weekdays, 'REST');
    $profiles = [];
    foreach (array_slice($weekdays, 0, 5) as $weekday) {
        $schedule[$weekday] = 'PROFILE';
        $profiles[$weekday] = $profile;
    }
    return [
        'effective_start_date' => $start,
        'schedule' => $schedule,
        'profiles_by_day' => $profiles,
        'expected_assignment_ids' => array_fill_keys($weekdays, 0),
        'idempotency_key' => $key,
        'reason' => 'Horario administrativo autorizado para asistencia remota',
    ];
};

$ownScheduleInput = $scheduleInput(9320, $effectiveSunday, 'remote13-own-schedule-meal-0001');
$ownMealProfile = [
    'start_time' => '08:00', 'end_time' => '17:00', 'meal_enabled' => true,
    'meal_start' => '14:00', 'meal_end' => '15:00',
];
foreach (array_slice($weekdays, 0, 5) as $weekday) {
    $ownScheduleInput['profiles_by_day'][$weekday] = $ownMealProfile;
}
$ownSchedule = $service()->saveRemoteWorkerSchedule(9090, 6, 9320, $ownScheduleInput);
$ownScheduleRows = Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 9320)
    ->orderBy('dia_semana')->get(['dia_semana', 'id_plantilla', 'es_activo']);
$ownTemplateId = (int) ($ownScheduleRows->firstWhere('dia_semana', 'LUNES')->id_plantilla ?? 0);
$ownSegments = $ownTemplateId > 0
    ? Capsule::table('op_rh_v2_turnos_segmentos')->where('id_plantilla', $ownTemplateId)->orderBy('ordinal')->get()->map(static fn($row): array => [
        'kind' => (string) $row->tipo_segmento,
        'start' => (string) $row->hora_inicio_local,
        'end' => (string) $row->hora_fin_local,
    ])->all()
    : [];
$ownScheduleAudit = Capsule::table('op_rh_v2_turnos_audit_log')->where('id_personal', 9320)
    ->orderByDesc('id')->value('detalle_json');
$ownScheduleAuditData = is_string($ownScheduleAudit) ? json_decode($ownScheduleAudit, true) : null;
$assert(!empty($ownSchedule['ok']) && count($ownScheduleRows) === 7
    && array_column($ownSegments, 'kind') === ['WORK', 'BREAK', 'WORK']
    && array_column($ownSegments, 'start') === ['08:00:00', '14:00:00', '15:00:00']
    && array_column($ownSegments, 'end') === ['14:00:00', '15:00:00', '17:00:00']
    && count(array_filter($ownScheduleRows->all(), static fn($row): bool => $row->id_plantilla !== null)) === 5
    && in_array(($ownScheduleAuditData['authorization_policy'] ?? ''), ['SYSTEMS_EXPLICIT_GRANT_AND_ACL'], true)
    && ($ownScheduleAuditData['actor_is_target_account'] ?? false) === true,
    'Systems can create their own M03/M04 schedule with the 08–17 and 14–15 BREAK profile; audit records the explicit grant and ACL with self operation');

// Reproduce the confirmed production boundary: noon is in the new assignment,
// but M03 resolves eligibility at local midnight. Invoke the actual HTTP
// controller in a child process because its JSON response intentionally exits.
$tomorrowLocal = (new DateTimeImmutable($todayLocal, new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d');
$partialStartUtc = (new DateTimeImmutable($tomorrowLocal . ' 11:37:47.381571', new DateTimeZone('America/Mexico_City')))
    ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
$versionWriter->appendVersion(9314, 6, $partialStartUtc, null, 9090, 'Fixture de adscripción con inicio parcial del día');
$runScheduleController = static function (array $payload, string $action = 'schedule'): array {
    putenv('REMOTE_FINAL07_CONTROLLER_PAYLOAD=' . base64_encode(json_encode($payload, JSON_THROW_ON_ERROR)));
    putenv('REMOTE_FINAL07_CONTROLLER_ACTION=' . $action);
    $pipes = [];
    $process = proc_open([PHP_BINARY, __DIR__ . '/fixtures/remote_final07_schedule_controller_worker.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__));
    if (!is_resource($process)) throw new RuntimeException('Could not start the isolated schedule controller worker.');
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $exit = proc_close($process);
    putenv('REMOTE_FINAL07_CONTROLLER_PAYLOAD');
    putenv('REMOTE_FINAL07_CONTROLLER_ACTION');
    $result = is_string($stdout) ? json_decode($stdout, true) : null;
    if ($exit !== 0 || !is_array($result)) {
        throw new RuntimeException('Isolated controller request did not return JSON: ' . substr((string) $stderr, 0, 240));
    }
    return $result;
};
$partialScheduleInput = ['workplace_id' => 6, 'worker_id' => 9314]
    + $scheduleInput(9314, $tomorrowLocal, 'remote-final07-partial-day-0001');
$partialBefore = [
    'assignments' => Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 9314)->count(),
    'assignment_audits' => Capsule::table('op_rh_v2_turnos_audit_log')->where('entity_type', 'ASSIGNMENT')->where('id_personal', 9314)->count(),
    'station_templates' => Capsule::table('op_rh_v2_turnos_plantillas')->where('scope', 'STATION')->where('id_estacion', 6)->count(),
    'template_audits' => Capsule::table('op_rh_v2_turnos_audit_log')->where('entity_type', 'TEMPLATE')->where('id_estacion', 6)->count(),
];
$partialHttp = $runScheduleController($partialScheduleInput);
$partialAfter = [
    'assignments' => Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 9314)->count(),
    'assignment_audits' => Capsule::table('op_rh_v2_turnos_audit_log')->where('entity_type', 'ASSIGNMENT')->where('id_personal', 9314)->count(),
    'station_templates' => Capsule::table('op_rh_v2_turnos_plantillas')->where('scope', 'STATION')->where('id_estacion', 6)->count(),
    'template_audits' => Capsule::table('op_rh_v2_turnos_audit_log')->where('entity_type', 'TEMPLATE')->where('id_estacion', 6)->count(),
];
if (($partialHttp['success'] ?? null) !== false || ($partialHttp['code'] ?? '') !== 'membership_partial_day') {
    echo 'DIAGNOSTIC partial_controller=' . json_encode(array_intersect_key($partialHttp, array_flip(['success', 'code', 'message'])), JSON_UNESCAPED_UNICODE) . "\n";
}
$assert(($partialHttp['success'] ?? null) === false && ($partialHttp['code'] ?? '') === 'membership_partial_day'
    && str_contains((string) ($partialHttp['message'] ?? ''), 'día completo')
    && $partialBefore === $partialAfter,
    'actual schedule controller rejects partial-day canonical membership before creating M04, M03 or audit rows');

$safeStartLocal = (new DateTimeImmutable($tomorrowLocal, new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d');
$staleInput = ['workplace_id' => 6, 'worker_id' => 9314]
    + $scheduleInput(9314, $safeStartLocal, 'remote-final07-partial-day-stale-0001');
$staleInput['expected_assignment_ids'] = array_fill_keys($weekdays, 999999);
$staleHttp = $runScheduleController($staleInput);
$staleAfter = [
    'assignments' => Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 9314)->count(),
    'assignment_audits' => Capsule::table('op_rh_v2_turnos_audit_log')->where('entity_type', 'ASSIGNMENT')->where('id_personal', 9314)->count(),
    'station_templates' => Capsule::table('op_rh_v2_turnos_plantillas')->where('scope', 'STATION')->where('id_estacion', 6)->count(),
    'template_audits' => Capsule::table('op_rh_v2_turnos_audit_log')->where('entity_type', 'TEMPLATE')->where('id_estacion', 6)->count(),
];
if (($staleHttp['success'] ?? null) !== false || ($staleHttp['code'] ?? '') !== 'stale_assignment') {
    echo 'DIAGNOSTIC stale_controller=' . json_encode(array_intersect_key($staleHttp, array_flip(['success', 'code', 'message'])), JSON_UNESCAPED_UNICODE) . "\n";
}
$assert(($staleHttp['success'] ?? null) === false && ($staleHttp['code'] ?? '') === 'stale_assignment'
    && $partialBefore === $staleAfter,
    'a real M03 stale-assignment failure rolls back the newly attempted M04 template and both audit streams');

$safeInput = ['workplace_id' => 6, 'worker_id' => 9314]
    + $scheduleInput(9314, $safeStartLocal, 'remote-final07-partial-day-safe-0001');
$safeHttp = $runScheduleController($safeInput);
$safeRows = Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 9314)
    ->where('id_estacion', 6)->where('tipo_asignacion', 'HABITUAL')->orderBy('dia_semana')->get();
$safeProfileIds = $safeRows->whereIn('dia_semana', array_slice($weekdays, 0, 5))
    ->pluck('id_plantilla')->map(static fn($id): int => (int) $id)->unique()->values()->all();
$safeEditor = $service()->scheduleEditor(9090, 6, 9314, $safeStartLocal);
$safeReadSchedule = $safeEditor['editor']['schedule'] ?? [];
if (($safeHttp['success'] ?? null) !== true) {
    echo 'DIAGNOSTIC safe_controller=' . json_encode(array_intersect_key($safeHttp, array_flip(['success', 'code', 'message'])), JSON_UNESCAPED_UNICODE) . "\n";
}
$assert(($safeHttp['success'] ?? null) === true && count($safeRows) === 7 && count($safeProfileIds) === 1
    && ($safeReadSchedule['SABADO'] ?? '') === 'REST' && ($safeReadSchedule['DOMINGO'] ?? '') === 'REST'
    && count($safeReadSchedule) === 7,
    'the actual controller writes the next full-day M03 week and readback preserves Mon–Fri 08:00–17:00 plus explicit weekend rest');

$schedule9312 = $scheduleInput(9312, $effectiveSunday, 'remote-final07-cuenta-norte-sintetica-week-0001');
$saveSchedule = $service()->saveRemoteWorkerSchedule(9090, 6, 9312, $schedule9312);
$diagnose('save_schedule', $saveSchedule);
$scheduleRows = Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 9312)
    ->where('id_estacion', 6)->where('tipo_asignacion', 'HABITUAL')->orderBy('dia_semana')->get();
$profileTemplateIds = $scheduleRows->whereIn('dia_semana', array_slice($weekdays, 0, 5))
    ->pluck('id_plantilla')->map(static fn($id): int => (int) $id)->unique()->values()->all();
$template = count($profileTemplateIds) === 1
    ? Capsule::table('op_rh_v2_turnos_plantillas')->where('id', $profileTemplateIds[0])->first()
    : null;
$segments = $template === null ? [] : Capsule::table('op_rh_v2_turnos_segmentos')->where('id_plantilla', $template->id)->orderBy('ordinal')->get();
$weekMap = [];
foreach ($scheduleRows as $row) $weekMap[(string) $row->dia_semana] = $row->id_plantilla === null ? 'REST' : (string) $row->id_plantilla;
$m03AuditRows = Capsule::table('op_rh_v2_turnos_audit_log')->where('entity_type', 'ASSIGNMENT')
    ->where('id_personal', 9312)->where('id_usuario_actor', 9090)->count();
$m04Audit = $template === null ? null : Capsule::table('op_rh_v2_turnos_audit_log')->where('entity_type', 'TEMPLATE')
    ->where('entity_id', (int) $template->id)->where('id_usuario_actor', 9090)->first();
$m04Details = $m04Audit === null ? null : json_decode((string) $m04Audit->detalle_json, true);
$assert(!empty($saveSchedule['ok']) && count($scheduleRows) === 7
    && count($profileTemplateIds) === 1 && count($segments) === 1
    && (string) $segments[0]->hora_inicio_local === '08:00:00'
    && (string) $segments[0]->hora_fin_local === '17:00:00'
    && (string) ($segments[0]->tipo_segmento ?? '') === 'WORK'
    && ($weekMap['SABADO'] ?? '') === 'REST' && ($weekMap['DOMINGO'] ?? '') === 'REST'
    && $m03AuditRows === 7 && $m04Audit !== null
    && ($m04Details['source_metadata']['purpose'] ?? '') === 'REMOTE_ATTENDANCE_SCHEDULE',
    'M04 template and Sunday-started M03 week persist Mon–Fri 08:00–17:00, explicit Sat/Sun rest, actor audit and immutable schedule purpose');

$countsAfterSchedule = [
    'assignments' => Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 9312)->count(),
    'audits' => Capsule::table('op_rh_v2_turnos_audit_log')->where('entity_type', 'ASSIGNMENT')->where('id_personal', 9312)->count(),
    'templates' => Capsule::table('op_rh_v2_turnos_plantillas')->where('scope', 'STATION')->where('id_estacion', 6)->count(),
];
$scheduleReplay = $service()->saveRemoteWorkerSchedule(9090, 6, 9312, $schedule9312);
$diagnose('schedule_replay', $scheduleReplay);
$assert(!empty($scheduleReplay['ok']) && !empty($scheduleReplay['replayed'])
    && Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 9312)->count() === $countsAfterSchedule['assignments']
    && Capsule::table('op_rh_v2_turnos_audit_log')->where('entity_type', 'ASSIGNMENT')->where('id_personal', 9312)->count() === $countsAfterSchedule['audits']
    && Capsule::table('op_rh_v2_turnos_plantillas')->where('scope', 'STATION')->where('id_estacion', 6)->count() === $countsAfterSchedule['templates'],
    'partial state with M03 saved and no authorization recovers by idempotent retry without duplicate template, schedule or audit rows');
$assert(Capsule::table('op_rh_v2_portal_remote_attendance_authorizations')->where('identity_id', $identity9312)->count() === 0,
    'the integrated flow leaves authorization absent until the authorization step is explicitly reached');

$scheduleRowsBeforeAuth = Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 9312)->count();
$auditRowsBeforeAuth = Capsule::table('op_rh_v2_portal_remote_attendance_authorization_audit')->count();
$authorizationStart = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
    ->setTimezone(new DateTimeZone('America/Mexico_City'))->modify('+2 minutes')->format('Y-m-d\\TH:i');
$authorization = $service()->authorizeRemote(9090, 6, $identity9312, 'PERMANENT', $authorizationStart, '',
    'Autorización permanente para prueba integrada REMOTE-FINAL-07');
$authorizationRow = Capsule::table('op_rh_v2_portal_remote_attendance_authorizations')->where('identity_id', $identity9312)->first();
$authAudit = $authorizationRow === null ? null : Capsule::table('op_rh_v2_portal_remote_attendance_authorization_audit')
    ->where('authorization_id', (int) $authorizationRow->id)->where('event_type', 'AUTHORIZE')->first();
$localStartUtc = (new DateTimeImmutable($authorizationStart, new DateTimeZone('America/Mexico_City')))
    ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
$assert(!empty($authorization['ok']) && ($authorization['code'] ?? '') === 'authorized'
    && $authorizationRow !== null && $authorizationRow->valido_hasta_utc === null
    && (string) $authorizationRow->valido_desde_utc === $localStartUtc
    && (int) $authorizationRow->autorizado_por_usuario_id === 9090
    && $authAudit !== null && (int) $authAudit->actor_usuario_id === 9090
    && $scheduleRowsBeforeAuth === Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 9312)->count()
    && Capsule::table('op_rh_v2_portal_remote_attendance_authorization_audit')->count() > $auditRowsBeforeAuth,
    'permanent authorization stores the server-converted future local start as UTC, NULL expiry, actor 9090 and trigger-audited readback');
$authRowCount = Capsule::table('op_rh_v2_portal_remote_attendance_authorizations')->where('identity_id', $identity9312)->count();
$authAuditCount = Capsule::table('op_rh_v2_portal_remote_attendance_authorization_audit')->where('authorization_id', (int) ($authorization['authorization_id'] ?? 0))->count();
$authorizationReplay = $service()->authorizeRemote(9090, 6, $identity9312, 'PERMANENT', $authorizationStart, '',
    'Autorización permanente para prueba integrada REMOTE-FINAL-07');
$assert(!empty($authorizationReplay['ok']) && ($authorizationReplay['code'] ?? '') === 'already_authorized'
    && Capsule::table('op_rh_v2_portal_remote_attendance_authorizations')->where('identity_id', $identity9312)->count() === $authRowCount
    && Capsule::table('op_rh_v2_portal_remote_attendance_authorization_audit')->where('authorization_id', (int) ($authorization['authorization_id'] ?? 0))->count() === $authAuditCount,
    'authorization retry returns the existing grant and does not duplicate authorization or audit rows');

$editorReadback = $service()->scheduleEditor(9090, 6, 9312, $effectiveSunday);
$diagnose('editor_readback', $editorReadback);
$editorSchedule = $editorReadback['editor']['schedule'] ?? [];
$assert(!empty($editorReadback['ok']) && ($editorReadback['editor']['effective_start_date'] ?? '') === $effectiveSunday
    && count($editorReadback['editor']['days'] ?? []) === 7
    && count(array_filter($weekdays, static fn(string $day): bool => isset($editorSchedule[$day]))) === 7
    && (string) ($editorSchedule['SABADO'] ?? '') === 'REST'
    && (string) ($editorSchedule['DOMINGO'] ?? '') === 'REST',
    'reopened schedule editor reads all seven persisted dates, template assignments and explicit rests from MariaDB');
$directory9312 = $service()->directory(9090, 6, 1, 0, 10, '9312');
$diagnose('directory9312', $directory9312);
$row9312 = current(array_filter($directory9312['data'] ?? [], static fn(array $row): bool => (int) ($row['worker_id'] ?? 0) === 9312)) ?: [];
$assert(!empty($directory9312['ok']) && ($row9312['configuration_state'] ?? '') === 'VERIFIED'
    && ($row9312['identity_state'] ?? '') === 'ACTIVE'
    && in_array((string) ($row9312['remote_authorization_state'] ?? ''), ['SCHEDULED', 'CURRENT'], true)
    && is_array($row9312['future_schedule'] ?? null),
    'directory reads the saved locality, identity, authorization and future schedule rather than form values');
$exactDirectory9312 = $service()->directory(9090, 0, 2, 0, 10, '0', 'asc', '', 9312);
$exactRows9312 = array_values(array_filter($exactDirectory9312['data'] ?? [], static fn(array $row): bool => (int) ($row['worker_id'] ?? 0) === 9312));
$exactRow9312 = $exactRows9312[0] ?? [];
$exactWorkplace9312 = $exactRow9312['workplaces'][0] ?? [];
$assert(!empty($exactDirectory9312['ok']) && (int) ($exactDirectory9312['recordsFiltered'] ?? 0) === 1
    && count($exactRows9312) === 1 && ($exactRow9312['identity_state'] ?? '') === 'ACTIVE'
    && (int) ($exactWorkplace9312['authorization_id'] ?? 0) > 0
    && in_array((string) ($exactWorkplace9312['authorization_state'] ?? ''), ['SCHEDULED', 'CURRENT'], true),
    'exact global-directory readback by RH ID returns one persisted identity and authorization row even when the ID contains the search text');

$unlinkedCapabilities = $service()->directory(9090, 0, 4, 0, 10, '9315', 'asc', '', 9315);
$unlinkedCapabilityRow = current(array_filter($unlinkedCapabilities['data'] ?? [],
    static fn(array $row): bool => (int) ($row['worker_id'] ?? 0) === 9315)) ?: [];
$unlinkedCapabilityWorkplace = $unlinkedCapabilityRow['workplaces'][0] ?? [];
$assert(!empty($unlinkedCapabilities['ok']) && ($unlinkedCapabilityRow['identity_state'] ?? null) === null
    && !empty($unlinkedCapabilityRow['can_link'])
    && !empty($unlinkedCapabilityWorkplace['can_read_schedule'])
    && !empty($unlinkedCapabilityWorkplace['can_manage_schedule'])
    && !empty($unlinkedCapabilityWorkplace['can_authorize']),
    'global Systems directory serializes locality schedule-read, schedule-edit and authorization capabilities for an unlinked employee independently of identity state');
$capabilityHttp = $runScheduleController([
    'workplace_id' => 0, 'draw' => 5, 'start' => 0, 'length' => 10,
    'search' => ['value' => '9315', 'regex' => false], 'order' => [['column' => 0, 'dir' => 'asc']],
    'status' => '', 'worker_id' => 9315,
], 'directory');
$capabilityHttpRow = current(array_filter($capabilityHttp['data'] ?? [],
    static fn(array $row): bool => (int) ($row['worker_id'] ?? 0) === 9315)) ?: [];
$capabilityHttpWorkplace = $capabilityHttpRow['workplaces'][0] ?? [];
$assert(($capabilityHttp['success'] ?? false) === true && !empty($capabilityHttpWorkplace['can_read_schedule'])
    && !empty($capabilityHttpWorkplace['can_manage_schedule']) && !empty($capabilityHttpWorkplace['can_authorize'])
    && !empty($capabilityHttpRow['can_link']),
    'authenticated controller JSON preserves effective Systems capabilities needed by the frontend DTO');

// Model the real partial state of RH9300 separately: linked identity, verified Localidad sintética central assignment,
// pending Telegram binding, and no M03 schedule. Authorization configuration must still persist.
$auth9300 = $service()->authorizeRemote(9090, 1, $identity9300, 'PERMANENT', $startLocal, '',
    'Autorización administrativa fixture Localidad sintética central con Telegram pendiente');
$telegramBefore = Capsule::table('op_token_telegram')->where('id_usuario', 9003)->get(['id_usuario', 'estatus', 'chat_id'])->map(
    static fn(object $row): array => [(int) $row->id_usuario, (int) $row->estatus, (string) $row->chat_id]
)->all();
$clockAtAuthStart = (new DateTimeImmutable($effectiveSunday . 'T00:01', new DateTimeZone('America/Mexico_City')))->setTimezone(new DateTimeZone('UTC'));
$fixedClock = $clockAtAuthStart;
$directory9300 = $service()->directory(9090, 1, 2, 0, 10, '9300');
$fixedClock = null;
$row9300 = current(array_filter($directory9300['data'] ?? [], static fn(array $row): bool => (int) ($row['worker_id'] ?? 0) === 9300)) ?: [];
$telegramAfter = Capsule::table('op_token_telegram')->where('id_usuario', 9003)->get(['id_usuario', 'estatus', 'chat_id'])->map(
    static fn(object $row): array => [(int) $row->id_usuario, (int) $row->estatus, (string) $row->chat_id]
)->all();
$assert(!empty($auth9300['ok']) && ($auth9300['code'] ?? '') === 'authorized'
    && ($row9300['telegram_state'] ?? '') === 'UNVERIFIED'
    && ($row9300['remote_authorization_state'] ?? '') === 'BLOCKED_TELEGRAM'
    && $telegramBefore === $telegramAfter
    && Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 9300)->count() === 0,
    'RH9300 Localidad sintética central authorization is administratively recorded while pending Telegram remains visibly unverified and unchanged');

$beforeSelf = [
    'authorization' => Capsule::table('op_rh_v2_portal_remote_attendance_authorizations')->count(),
    'authorization_audit' => Capsule::table('op_rh_v2_portal_remote_attendance_authorization_audit')->count(),
    'schedule' => Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 9320)->count(),
    'schedule_audit' => Capsule::table('op_rh_v2_turnos_audit_log')->where('id_personal', 9320)->count(),
];
$selfAuthorized = $service()->authorizeRemote(9090, 6, $identity9320, 'PERMANENT', $startLocal, '',
    'Autorizar asistencia propia del fixture de Sistemas');
$afterSelf = [
    'authorization' => Capsule::table('op_rh_v2_portal_remote_attendance_authorizations')->count(),
    'authorization_audit' => Capsule::table('op_rh_v2_portal_remote_attendance_authorization_audit')->count(),
    'schedule' => Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 9320)->count(),
    'schedule_audit' => Capsule::table('op_rh_v2_turnos_audit_log')->where('id_personal', 9320)->count(),
];
$selfAuthorizationRow = !empty($selfAuthorized['authorization_id'])
    ? Capsule::table('op_rh_v2_portal_remote_attendance_authorizations')->where('id', (int) $selfAuthorized['authorization_id'])->first()
    : null;
$selfAuthorizationEvidence = $selfAuthorizationRow === null ? null : json_decode((string) $selfAuthorizationRow->autorizacion_json, true);
$assert(!empty($selfAuthorized['ok']) && ($selfAuthorized['code'] ?? '') === 'authorized'
    && $selfAuthorizationRow !== null && (int) $selfAuthorizationRow->identity_id === $identity9320
    && ($selfAuthorizationEvidence['authorization_policy'] ?? '') === 'SYSTEMS_EXPLICIT_GRANT_AND_ACL'
    && ($selfAuthorizationEvidence['actor_is_target_account'] ?? false) === true
    && $afterSelf['authorization'] === $beforeSelf['authorization'] + 1
    && $afterSelf['authorization_audit'] === $beforeSelf['authorization_audit'] + 1
    && $afterSelf['schedule'] === $beforeSelf['schedule'] && $afterSelf['schedule_audit'] === $beforeSelf['schedule_audit'],
    'Systems can authorize their own active identity; REMOTE-04 audit records department policy and self operation without changing the schedule');

$crossScopeBefore = Capsule::table('op_rh_v2_portal_remote_attendance_authorizations')->count();
$crossScope = $service()->authorizeRemote(9090, 1, $identity9312, 'PERMANENT', $startLocal, '',
    'No debe autorizarse fuera de Localidad sintética norte');
$assert(empty($crossScope['ok']) && ($crossScope['code'] ?? '') === 'worker_out_of_scope'
    && Capsule::table('op_rh_v2_portal_remote_attendance_authorizations')->count() === $crossScopeBefore,
    'an Localidad sintética norte employee cannot receive an Localidad sintética central authorization and the rejection writes nothing');

$identityAdmin = new App\Services\ChecadorPortalWorkerIdentityService();
$blockingAuthorizationMethod = new ReflectionMethod($identityAdmin, 'blockingRemoteAuthorization');
$blockingAuthorizationMethod->setAccessible(true);
$nowUtc = new DateTimeImmutable((string) $connection->selectOne('SELECT UTC_TIMESTAMP(6) AS now_utc')->now_utc, new DateTimeZone('UTC'));
$nowText = $nowUtc->format('Y-m-d H:i:s.u');
$activeAuthorizationGuard = $connection->transaction(static fn() => $blockingAuthorizationMethod->invoke(
    $identityAdmin, $connection, $identity9312, $nowText
));
$assert($activeAuthorizationGuard !== null && (int) $activeAuthorizationGuard->id === (int) ($authorization['authorization_id'] ?? 0),
    'identity replacement detects a current permanent authorization on the old account');
$expiredFrom = $nowUtc->modify('-2 days')->format('Y-m-d H:i:s.u');
$expiredUntil = $nowUtc->modify('-1 day')->format('Y-m-d H:i:s.u');
$expiredAuthorizationId = (int) Capsule::table('op_rh_v2_portal_remote_attendance_authorizations')->insertGetId([
    'identity_id' => $identity9313, 'workplace_id' => 6, 'estado' => 'ACTIVE',
    'valido_desde_utc' => $expiredFrom, 'valido_hasta_utc' => $expiredUntil,
    'autorizado_por_usuario_id' => 9090, 'motivo' => 'Autorización vencida del fixture',
    'permission_key' => ChecadorRemoteAttendanceService::PERMISSION,
    'autorizacion_json' => '{"fixture":"remote-final07-expired"}', 'creado_at_utc' => $nowText,
]);
$expiredAuthorizationGuard = $connection->transaction(static fn() => $blockingAuthorizationMethod->invoke(
    $identityAdmin, $connection, $identity9313, $nowText
));
$futureStart = $nowUtc->modify('+1 day')->format('Y-m-d H:i:s.u');
$futureEnd = $nowUtc->modify('+2 days')->format('Y-m-d H:i:s.u');
$futureAuthorizationId = (int) Capsule::table('op_rh_v2_portal_remote_attendance_authorizations')->insertGetId([
    'identity_id' => $identity9313, 'workplace_id' => 6, 'estado' => 'ACTIVE',
    'valido_desde_utc' => $futureStart, 'valido_hasta_utc' => $futureEnd,
    'autorizado_por_usuario_id' => 9090, 'motivo' => 'Autorización futura del fixture',
    'permission_key' => ChecadorRemoteAttendanceService::PERMISSION,
    'autorizacion_json' => '{"fixture":"remote-final07-future"}', 'creado_at_utc' => $nowText,
]);
$futureAuthorizationGuard = $connection->transaction(static fn() => $blockingAuthorizationMethod->invoke(
    $identityAdmin, $connection, $identity9313, $nowText
));
$assert($expiredAuthorizationId > 0 && $expiredAuthorizationGuard === null
    && $futureAuthorizationId > 0 && $futureAuthorizationGuard !== null
    && (int) $futureAuthorizationGuard->id === $futureAuthorizationId,
    'identity replacement ignores an expired window but blocks a future authorization until explicit revocation');

$_SESSION['usuario']['id'] = 9090;
Auth::forget();
$otherAccountSearch = $identityAdmin->searchAccountsFromRemoteScreen(9090, 0, 9322, 'empleado-sin-localidad');
$otherEmployeeLink = $identityAdmin->linkFromRemoteScreen(9090, 0, 9322, 9094, 'Vínculo de otro empleado sin localidad');
$otherEmployeeIdentityId = (int) ($otherEmployeeLink['identity_id'] ?? 0);
$otherEmployeeIdentity = $otherEmployeeIdentityId > 0
    ? Capsule::table('op_rh_v2_portal_worker_identity')->where('id', $otherEmployeeIdentityId)->first()
    : null;
$otherEmployeeEvidence = $otherEmployeeIdentity === null
    ? null : json_decode((string) $otherEmployeeIdentity->autorizacion_json, true);
$duplicateOtherLink = $identityAdmin->linkFromRemoteScreen(9090, 0, 9322, 9094, 'Reintento de vínculo sin duplicar');
$otherEmployeeUnlink = $otherEmployeeIdentityId > 0
    ? $identityAdmin->revokeFromRemoteScreen(9090, 0, 9322, $otherEmployeeIdentityId, 9094, 'Cierre de vínculo de otro empleado')
    : ['ok' => false];
$otherEmployeeAfter = $otherEmployeeIdentityId > 0
    ? Capsule::table('op_rh_v2_portal_worker_identity')->where('id', $otherEmployeeIdentityId)->value('estado')
    : null;
$assert(!empty($otherAccountSearch['ok']) && !empty($otherEmployeeLink['ok'])
    && $otherEmployeeIdentity !== null && (int) $otherEmployeeIdentity->id_usuario === 9094
    && (int) $otherEmployeeIdentity->id_personal === 9322
    && ($otherEmployeeEvidence['authorization_policy'] ?? '') === 'SYSTEMS_EXPLICIT_GRANT_AND_ACL'
    && ($otherEmployeeEvidence['actor_is_target_account'] ?? true) === false
    && ($duplicateOtherLink['code'] ?? '') === 'already_linked'
    && !empty($otherEmployeeUnlink['ok']) && $otherEmployeeAfter === 'REVOKED',
    'Systems can link and unlink a different active account to an RH worker without locality through audited REMOTE-03, without duplicates or a target-account inference');

$_SESSION['usuario']['id'] = 9093;
Auth::forget();
$selfAccountSearch = $identityAdmin->searchAccountsFromRemoteScreen(9093, 0, 9321, 'systems-position-two');
$noLocalityLink = $identityAdmin->linkFromRemoteScreen(9093, 0, 9321, 9093, 'Vínculo propio sin localidad verificada');
$noLocalityIdentityId = (int) ($noLocalityLink['identity_id'] ?? 0);
$noLocalityIdentity = $noLocalityIdentityId > 0
    ? Capsule::table('op_rh_v2_portal_worker_identity')->where('id', $noLocalityIdentityId)->first()
    : null;
$duplicateOwnLink = $identityAdmin->linkFromRemoteScreen(9093, 0, 9321, 9093, 'Reintento de vínculo propio sin duplicar');
$selfUnlink = $noLocalityIdentityId > 0
    ? $identityAdmin->revokeFromRemoteScreen(9093, 0, 9321, $noLocalityIdentityId, 9093, 'Cierre de vínculo propio fixture')
    : ['ok' => false];
$noLocalityAfter = $noLocalityIdentityId > 0
    ? Capsule::table('op_rh_v2_portal_worker_identity')->where('id', $noLocalityIdentityId)->value('estado')
    : null;
$_SESSION['usuario']['id'] = 9091;
Auth::forget();
$nonSystemsNoLocalityLink = $identityAdmin->linkFromRemoteScreen(9091, 0, 9321, 9091, 'No debe vincular sin Sistemas');
$_SESSION['usuario']['id'] = 9092;
Auth::forget();
$inactiveSystemsNoLocalityLink = $identityAdmin->linkFromRemoteScreen(9092, 0, 9321, 9092, 'Cuenta inactiva');
$_SESSION['usuario']['id'] = 9090;
Auth::forget();
$assert(empty($selfAccountSearch['ok']) && empty($noLocalityLink['ok'])
    && $noLocalityIdentity === null && $noLocalityIdentityId === 0
    && empty($duplicateOwnLink['ok']) && empty($selfUnlink['ok']) && $noLocalityAfter === null
    && empty($nonSystemsNoLocalityLink['ok']) && empty($inactiveSystemsNoLocalityLink['ok']),
    'Systems membership without an effective remote grant cannot search or mutate identity links; non-Systems and inactive actors are also denied');

$historicalSnapshot = static function () use ($connection): string {
    $values = [];
    foreach ([
        ['op_rh_v2_turnos_plantillas', 'id', 900],
        ['op_rh_v2_turnos_segmentos', 'id_plantilla', 900],
        ['op_rh_v2_turnos_asignaciones', 'id_personal', 502],
        ['op_rh_v2_turnos_audit_log', 'id_personal', 502],
    ] as [$table, $column, $id]) {
        $values[$table] = $connection->table($table)->where($column, $id)->orderBy('id')->get()->map(
            static fn(object $row): array => (array) $row
        )->all();
    }
    return hash('sha256', json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
};
$fixtureHistoryBefore = hash('sha256', json_encode([
    Capsule::table('op_rh_v2_turnos_plantillas')->where('id', 900)->first(),
    Capsule::table('op_rh_v2_turnos_segmentos')->where('id_plantilla', 900)->orderBy('ordinal')->get()->all(),
    Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 502)->get()->all(),
    Capsule::table('op_rh_v2_turnos_audit_log')->where('id_personal', 502)->get()->all(),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
$fixtureHistoryAfter = hash('sha256', json_encode([
    Capsule::table('op_rh_v2_turnos_plantillas')->where('id', 900)->first(),
    Capsule::table('op_rh_v2_turnos_segmentos')->where('id_plantilla', 900)->orderBy('ordinal')->get()->all(),
    Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 502)->get()->all(),
    Capsule::table('op_rh_v2_turnos_audit_log')->where('id_personal', 502)->get()->all(),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
$assert(hash_equals($fixtureHistoryBefore, $fixtureHistoryAfter) && strlen($historicalSnapshot()) === 64,
    'pre-existing historical M04/M03 fixture rows remain unchanged after integrated writes and retries');

printf("INTEGRATED_REMOTE_FINAL07=%d PASS / %d FAIL\n", $passed, $failed);
echo "EFFECTIVE_SUNDAY={$effectiveSunday} PERIOD_END={$effectiveEnd}\n";
exit($failed === 0 ? 0 : 1);
