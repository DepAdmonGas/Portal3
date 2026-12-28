<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Models\Usuario;
use App\Core\Auth;
use App\Core\Session;
use App\Services\ChecadorAdministrativeIncidenceWriterGate;
use App\Services\ChecadorAdministrativeIncidenceSqlService;
use App\Services\ChecadorAccessService;
use App\Services\ChecadorV2PermissionService;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;

$passes = 0;
$fails = 0;
$assert = static function (bool $condition, string $label) use (&$passes, &$fails): void {
    echo ($condition ? 'PASS ' : 'FAIL ') . $label . "\n";
    $condition ? $passes++ : $fails++;
};

$capsule = new Capsule();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'default');
$capsule->setAsGlobal();
$capsule->bootEloquent();
$schema = Capsule::schema('default');
$schema->create('op_rh_localidades', static function (Blueprint $table): void {
    $table->increments('id');
    $table->string('localidad');
    $table->integer('numlista')->nullable();
});
$schema->create('tb_usuarios', static function (Blueprint $table): void {
    $table->integer('id')->primary();
    $table->string('nombre');
});
$capsule->table('tb_usuarios')->insert([
    ['id' => 7, 'nombre' => 'Encargada de prueba'],
    ['id' => 8, 'nombre' => 'Dirección de prueba'],
]);
$schema->create('op_rh_v2_attendance_policy_versions', static function (Blueprint $table): void {
    $table->increments('id');
    $table->integer('workplace_id');
    $table->unsignedInteger('policy_version');
    $table->text('incidence_authorization_rules_json')->nullable();
});
$schema->create('op_rh_personal', static function (Blueprint $table): void {
    $table->increments('id');
    $table->string('nombre_completo');
    $table->string('no_colaborador')->nullable();
    $table->integer('estado')->default(1);
});
$schema->create('op_rh_personal_localidad_version', static function (Blueprint $table): void {
    $table->increments('id');
    $table->integer('worker_id');
    $table->integer('workplace_id');
    $table->dateTime('valid_from_utc');
    $table->dateTime('valid_to_utc')->nullable();
    $table->dateTime('recorded_at_utc');
    $table->integer('recorded_by')->nullable();
    $table->text('reason')->nullable();
    $table->integer('supersedes_id')->nullable();
});
$schema->create('op_rh_v2_incidencias_maestro', static function (Blueprint $table): void {
    $table->bigIncrements('id');
    $table->string('uuid_incidencia', 64)->unique();
    $table->integer('id_personal');
    $table->integer('id_estacion')->nullable();
    $table->string('tipo_incidencia', 32);
    $table->string('alcance_incidencia', 32)->default('WORKER');
    $table->date('fecha_inicio_local');
    $table->date('fecha_fin_local');
    $table->string('estado_actual', 32);
    $table->unsignedInteger('revision_actual')->default(1);
    $table->dateTime('creado_at_utc');
    $table->dateTime('actualizado_at_utc');
});
$schema->create('op_rh_v2_incidencias_revisiones', static function (Blueprint $table): void {
    $table->bigIncrements('id');
    $table->unsignedBigInteger('id_incidencia_maestro');
    $table->unsignedInteger('revision_numero');
    $table->string('estado_revision', 32);
    $table->text('motivo')->nullable();
    $table->string('folio_evidencia', 100)->nullable();
    $table->integer('creado_por_usuario_id');
    $table->integer('aprobado_por_usuario_id')->nullable();
    $table->integer('id_politica_m11')->nullable();
    $table->dateTime('creado_at_utc');
    $table->unique(['id_incidencia_maestro', 'revision_numero']);
});

Capsule::table('op_rh_localidades')->insert([
    ['id' => 1, 'localidad' => 'Interlomas', 'numlista' => 1],
    ['id' => 2, 'localidad' => 'Palo Solo', 'numlista' => 2],
]);
Capsule::table('op_rh_personal')->insert([
    ['id' => 23, 'nombre_completo' => 'Trabajador Uno', 'no_colaborador' => 'A23', 'estado' => 1],
    ['id' => 41, 'nombre_completo' => 'Trabajador Dos', 'no_colaborador' => 'B41', 'estado' => 1],
]);
Capsule::table('op_rh_personal_localidad_version')->insert([
    ['worker_id' => 23, 'workplace_id' => 1, 'valid_from_utc' => '2025-01-01 00:00:00', 'valid_to_utc' => null,
        'recorded_at_utc' => '2025-01-01 00:00:00', 'recorded_by' => 7, 'reason' => 'Synthetic historical membership', 'supersedes_id' => null],
    ['worker_id' => 41, 'workplace_id' => 1, 'valid_from_utc' => '2025-01-01 00:00:00', 'valid_to_utc' => null,
        'recorded_at_utc' => '2025-01-01 00:00:00', 'recorded_by' => 7, 'reason' => 'Synthetic historical membership', 'supersedes_id' => null],
]);
$canonicalRulesJson = json_encode([
    'AUTHORIZED_LATENESS' => false, 'AUTHORIZED_EARLY_DEPARTURE' => false,
    'VACATION' => true, 'PERMISSION' => true, 'DISABILITY' => true, 'OFFICIAL_MISSION' => true,
], JSON_THROW_ON_ERROR);
Capsule::table('op_rh_v2_attendance_policy_versions')->insert([
    ['id' => 1, 'workplace_id' => 1, 'policy_version' => 1, 'incidence_authorization_rules_json' => $canonicalRulesJson],
    ['id' => 2, 'workplace_id' => 1, 'policy_version' => 2, 'incidence_authorization_rules_json' => null],
    ['id' => 3, 'workplace_id' => 1, 'policy_version' => 3, 'incidence_authorization_rules_json' => '{invalid-json'],
    ['id' => 4, 'workplace_id' => 1, 'policy_version' => 4, 'incidence_authorization_rules_json' => $canonicalRulesJson],
    ['id' => 5, 'workplace_id' => 1, 'policy_version' => 5, 'incidence_authorization_rules_json' => null],
]);
$actor = new Usuario();
$actor->id = 7;
$directionActor = new Usuario();
$directionActor->id = 8;
$clock = static fn(): DateTimeImmutable => new DateTimeImmutable('2026-11-20 18:00:00', new DateTimeZone('UTC'));
$canonicalRules = [
    'AUTHORIZED_LATENESS' => false,
    'AUTHORIZED_EARLY_DEPARTURE' => false,
    'VACATION' => true,
    'PERMISSION' => true,
    'DISABILITY' => true,
    'OFFICIAL_MISSION' => true,
];
$policy = static fn(int $workplaceId, string $date): array => ['ok' => true, 'data' => [
    'status' => 'VERSIONED',
    'timezone_id' => 'America/Mexico_City',
    'policy' => ['id' => 1, 'incidence_deadline_days' => 7, 'incidence_authorization_rules' => $canonicalRules],
]];
$service = new ChecadorAdministrativeIncidenceSqlService(
    authorizeRead: static fn(Usuario $user, int $workplace): bool => in_array((int) $user->id, [7, 8], true) && $workplace === 1,
    authorizeCreate: static fn(Usuario $user, int $workplace): bool => (int) $user->id === 7 && $workplace === 1,
    workerCoversPeriod: static fn(int $worker, int $workplace, string $start, string $end, string $timezone): bool => $worker === 23 && $workplace === 1,
    readPolicy: $policy,
    schemaPreflight: static fn(): bool => true,
    clock: $clock,
    authorizeRevision: static fn(Usuario $user, int $workplace): bool => (int) $user->id === 7 && $workplace === 1,
    authorizeLifecycle: static fn(Usuario $user, int $workplace, string $action): bool => in_array((int) $user->id, [7, 8], true) && $workplace === 1
        && in_array($action, ['resolve', 'authorize', 'reject', 'revoke'], true),
    writerGate: static fn(): bool => true
);
$policyForPeriodMethod = new ReflectionMethod(ChecadorAdministrativeIncidenceSqlService::class, 'policyForPeriod');
$policyForPeriodMethod->setAccessible(true);
$policyDatesRead = [];
$historicalPolicyService = new ChecadorAdministrativeIncidenceSqlService(
    readPolicy: static function (int $workplace, string $date) use (&$policyDatesRead, $canonicalRules): array {
        $policyDatesRead[] = $date;
        return ['ok' => true, 'data' => [
            'status' => 'VERSIONED', 'timezone_id' => 'America/Mexico_City',
            'policy' => ['id' => $date < '2026-11-27' ? 1 : 2, 'incidence_deadline_days' => $date < '2026-11-27' ? 7 : 10, 'incidence_authorization_rules' => $canonicalRules],
        ]];
    },
    clock: static fn(): DateTimeImmutable => new DateTimeImmutable('2026-11-27 05:59:59.999999', new DateTimeZone('UTC'))
);
$historicalPolicyResult = $policyForPeriodMethod->invoke($historicalPolicyService, 1, '2026-11-19', '2026-11-19');
$assert(($historicalPolicyResult['ok'] ?? false) === true && $policyDatesRead === ['2026-11-19'],
    'M06 reads the policy version effective on the incident end date, not a later configuration');
$inclusiveCutoffService = new ChecadorAdministrativeIncidenceSqlService(
    readPolicy: $policy,
    clock: static fn(): DateTimeImmutable => new DateTimeImmutable('2026-11-27 05:59:59.999999', new DateTimeZone('UTC'))
);
$afterCutoffService = new ChecadorAdministrativeIncidenceSqlService(
    readPolicy: $policy,
    clock: static fn(): DateTimeImmutable => new DateTimeImmutable('2026-11-27 06:00:00', new DateTimeZone('UTC'))
);
$assert(($policyForPeriodMethod->invoke($inclusiveCutoffService, 1, '2026-11-19', '2026-11-19')['ok'] ?? false) === true
    && ($policyForPeriodMethod->invoke($afterCutoffService, 1, '2026-11-19', '2026-11-19')['error'] ?? '') === 'registration_deadline_expired',
    'M06 deadline is inclusive through the end of the last authorized local calendar day');
$unversionedPolicyService = new ChecadorAdministrativeIncidenceSqlService(
    readPolicy: static fn(int $workplace, string $date): array => ['ok' => true, 'data' => [
        'status' => 'UNVERSIONED', 'timezone_id' => 'America/Mexico_City', 'policy' => ['incidence_deadline_days' => 7],
    ]],
    clock: $clock
);
$assert(($policyForPeriodMethod->invoke($unversionedPolicyService, 1, '2026-11-19', '2026-11-19')['error'] ?? '') === 'policy_unavailable',
    'M06 fails closed when no versioned historical M11 policy exists');
$nullRulesPolicy = static fn(int $workplace, string $date): array => ['ok' => true, 'data' => [
    'status' => 'VERSIONED', 'timezone_id' => 'America/Mexico_City',
    'policy' => ['id' => 2, 'incidence_deadline_days' => 7, 'incidence_authorization_rules' => null],
]];
$legacyPolicyService = new ChecadorAdministrativeIncidenceSqlService(
    authorizeRead: static fn(Usuario $user, int $workplace): bool => in_array((int) $user->id, [7, 8], true) && $workplace === 1,
    authorizeCreate: static fn(Usuario $user, int $workplace): bool => (int) $user->id === 7 && $workplace === 1,
    workerCoversPeriod: static fn(int $worker, int $workplace, string $start, string $end, string $timezone): bool => $worker === 23 && $workplace === 1,
    readPolicy: $nullRulesPolicy,
    schemaPreflight: static fn(): bool => true,
    clock: $clock,
    authorizeLifecycle: static fn(Usuario $user, int $workplace, string $action): bool => (int) $user->id === 8
        && $workplace === 1 && in_array($action, ['authorize', 'reject'], true),
    writerGate: static fn(): bool => true
);
$legacyPolicyResult = $policyForPeriodMethod->invoke($legacyPolicyService, 1, '2026-11-19', '2026-11-19');
$legacyIncidence = $legacyPolicyService->create($actor, 1, 23, 'AUTHORIZED_LATENESS', '2026-11-19', '2026-11-19', 'Retardo histórico', null, 'm06-legacy-null-rules');
$legacyUuid = (string) ($legacyIncidence['data']['incidence']['uuid_incidencia'] ?? '');
$legacyApproval = $legacyUuid !== ''
    ? $legacyPolicyService->transition($directionActor, 1, $legacyUuid, 'authorize', 1, '')
    : ['ok' => false];
$malformedHistoricalPolicy = new ChecadorAdministrativeIncidenceSqlService(
    readPolicy: static fn(int $workplace, string $date): array => ['ok' => true, 'data' => [
        'status' => 'VERSIONED', 'timezone_id' => 'America/Mexico_City',
        'policy' => ['id' => 3, 'incidence_deadline_days' => 7, 'incidence_authorization_rules' => null],
    ]],
    clock: $clock
);
$unconfiguredCurrentPolicy = new ChecadorAdministrativeIncidenceSqlService(
    readPolicy: static fn(int $workplace, string $date): array => ['ok' => true, 'data' => [
        'status' => 'VERSIONED', 'timezone_id' => 'America/Mexico_City',
        'policy' => ['id' => 5, 'incidence_deadline_days' => 7, 'incidence_authorization_rules' => null],
    ]],
    clock: $clock
);
$assert(($legacyPolicyResult['ok'] ?? false) === true
    && ($legacyPolicyResult['legacy_rules_unconfigured'] ?? false) === true
    && ($legacyPolicyResult['rules']['AUTHORIZED_LATENESS'] ?? false) === true
    && ($legacyPolicyResult['rules']['VACATION'] ?? false) === true
    && ($legacyIncidence['data']['incidence']['current_status'] ?? '') === 'PENDING_APPROVAL'
    && ($legacyIncidence['data']['incidence']['revisions'][0]['policy_id'] ?? 0) === 2
    && ($legacyApproval['data']['incidence']['current_status'] ?? '') === 'ACTIVE'
    && ($legacyApproval['data']['incidence']['revisions'][1]['approved_by_user_id'] ?? 0) === 8
    && ($legacyApproval['data']['incidence']['revisions'][1]['reason'] ?? '') === 'Retardo histórico',
    'historical SQL NULL rules preserve pending review, original motive and distinct Direction authorization');
$legacyMasterId = Capsule::table('op_rh_v2_incidencias_maestro')->where('uuid_incidencia', $legacyUuid)->value('id');
if ($legacyMasterId !== null) {
    Capsule::table('op_rh_v2_incidencias_revisiones')->where('id_incidencia_maestro', (int) $legacyMasterId)->delete();
    Capsule::table('op_rh_v2_incidencias_maestro')->where('id', (int) $legacyMasterId)->delete();
}
$assert(($policyForPeriodMethod->invoke($malformedHistoricalPolicy, 1, '2026-11-19', '2026-11-19')['error'] ?? '') === 'policy_unavailable',
    'malformed historical rule JSON remains unavailable and is never treated as a valid legacy NULL');
$assert(($policyForPeriodMethod->invoke($unconfiguredCurrentPolicy, 1, '2026-11-19', '2026-11-19')['error'] ?? '') === 'policy_unavailable',
    'a NULL policy without a later configured M11 version is not replaced by global authorization defaults');
Capsule::table('op_rh_v2_attendance_policy_versions')->insert([
    'id' => 6, 'workplace_id' => 1, 'policy_version' => 6,
    'incidence_authorization_rules_json' => $canonicalRulesJson,
]);

$assert($service->writeReadiness()['ready'] === true, 'isolated test writer can exercise the reviewed preflight path');
$closedByDefault = (new ChecadorAdministrativeIncidenceSqlService())->writeReadiness();
$assert(($closedByDefault['ready'] ?? true) === false
    && ($closedByDefault['reason'] ?? '') === 'm06_writer_gate_closed',
    'Portal3 M06 SQL writer stays closed outside production or a verified disposable E2E target');
$previousAppEnv = $_ENV['APP_ENV'] ?? null;
$previousProcessAppEnv = getenv('APP_ENV');
$previousDemoFlag = $_ENV['CHECADOR_ADVANCED_DEMO_ENABLED'] ?? null;
$_ENV['APP_ENV'] = 'production';
putenv('APP_ENV=production');
unset($_ENV['CHECADOR_ADVANCED_DEMO_ENABLED']);
$productionGate = ChecadorAdministrativeIncidenceWriterGate::allowsWrites();
$_ENV['APP_ENV'] = 'preprod';
putenv('APP_ENV=preprod');
$preprodGate = ChecadorAdministrativeIncidenceWriterGate::allowsWrites();
$_ENV['APP_ENV'] = 'development';
putenv('APP_ENV=development');
$developmentDenied = !ChecadorAdministrativeIncidenceWriterGate::allowsWrites();
$_ENV['APP_ENV'] = 'development';
putenv('APP_ENV=development');
$_ENV['CHECADOR_ADVANCED_DEMO_ENABLED'] = '1';
$demoDenied = !ChecadorAdministrativeIncidenceWriterGate::allowsWrites();
if ($previousAppEnv === null) unset($_ENV['APP_ENV']); else $_ENV['APP_ENV'] = $previousAppEnv;
putenv($previousProcessAppEnv === false ? 'APP_ENV' : 'APP_ENV=' . $previousProcessAppEnv);
if ($previousDemoFlag === null) unset($_ENV['CHECADOR_ADVANCED_DEMO_ENABLED']); else $_ENV['CHECADOR_ADVANCED_DEMO_ENABLED'] = $previousDemoFlag;
$assert($productionGate && $preprodGate && $developmentDenied && $demoDenied,
    'operational M06 gate accepts PREPROD/production, rejects development/demo, and remains separate from E2E isolation');
$schemaFailure = new ChecadorAdministrativeIncidenceSqlService(
    schemaPreflight: static fn(): bool => false,
    writerGate: static fn(): bool => true
);
$assert(($schemaFailure->writeReadiness()['reason'] ?? '') === 'schema_preflight_failed',
    'required schema preflight still blocks an incomplete destination');

$uuid = ChecadorAdministrativeIncidenceSqlService::uuidV5ForIdempotencyKey('m06-test-retry-01');
$assert($uuid === ChecadorAdministrativeIncidenceSqlService::uuidV5ForIdempotencyKey('m06-test-retry-01')
    && $uuid !== ChecadorAdministrativeIncidenceSqlService::uuidV5ForIdempotencyKey('m06-test-retry-02')
    && preg_match('/\A[0-9a-f-]{36}\z/', $uuid) === 1,
    'UUIDv5 identity is stable for a retry and differs for a new idempotency key');
$assert(ChecadorAdministrativeIncidenceSqlService::CATEGORIES === [
    'VACATION', 'PERMISSION', 'DISABILITY', 'AUTHORIZED_LATENESS', 'AUTHORIZED_EARLY_DEPARTURE', 'OFFICIAL_MISSION',
], 'only the six canonical categories are accepted');

$one = $service->create($actor, 1, 23, 'VACATION', '2026-11-19', '2026-11-19', 'Solicitud de vacaciones', 'FOLIO-23', 'm06-test-retry-01');
$assert(($one['ok'] ?? false) === true
    && ($one['data']['incidence']['current_status'] ?? '') === 'PENDING_APPROVAL'
    && ($one['data']['incidence']['workplace_id'] ?? 0) === 1
    && ($one['data']['incidence']['revisions'][0]['revision_number'] ?? 0) === 1
    && ($one['data']['incidence']['revisions'][0]['created_by_user_id'] ?? 0) === 7
    && ($one['data']['incidence']['revisions'][0]['created_by_user_name'] ?? '') === 'Encargada de prueba',
    'isolated transaction inserts master plus pending revision and confirms canonical readback');
$replay = $service->create($actor, 1, 23, 'VACATION', '2026-11-19', '2026-11-19', 'Solicitud de vacaciones', 'FOLIO-23', 'm06-test-retry-01');
$assert(($replay['ok'] ?? false) === true && ($replay['data']['replayed'] ?? false) === true
    && Capsule::table('op_rh_v2_incidencias_maestro')->count() === 1
    && Capsule::table('op_rh_v2_incidencias_revisiones')->count() === 1,
    'identical retry returns the original record without duplicate master or revision');
$conflict = $service->create($actor, 1, 23, 'VACATION', '2026-11-19', '2026-11-19', 'Contenido distinto', 'FOLIO-23', 'm06-test-retry-01');
$assert(($conflict['error'] ?? '') === 'idempotency_conflict'
    && Capsule::table('op_rh_v2_incidencias_maestro')->count() === 1,
    'replay with the same UUID but different original content is rejected without mutation');
$pdo = Capsule::connection('default')->getPdo();
$pdo->exec("CREATE TRIGGER m06_force_revision_failure BEFORE INSERT ON op_rh_v2_incidencias_revisiones BEGIN SELECT RAISE(ABORT, 'isolated failure'); END");
$failedPair = $service->create($actor, 1, 23, 'PERMISSION', '2026-11-20', '2026-11-20', 'Prueba rollback', null, 'm06-test-rollback');
$pdo->exec('DROP TRIGGER m06_force_revision_failure');
$assert(($failedPair['ok'] ?? false) === false
    && Capsule::table('op_rh_v2_incidencias_maestro')->count() === 1
    && Capsule::table('op_rh_v2_incidencias_revisiones')->count() === 1,
    'a failed initial revision rolls back the inserted master in the isolated transaction');
$wrongScope = $service->create($actor, 2, 41, 'PERMISSION', '2026-11-19', '2026-11-19', 'Permiso', null, 'm06-test-other-scope');
$assert(($wrongScope['error'] ?? '') === 'permission_denied'
    && Capsule::table('op_rh_v2_incidencias_maestro')->count() === 1,
    'a locality outside the actor allowlist is rejected before SQL writes');
$invalidCategory = $service->create($actor, 1, 23, 'FALTA', '2026-11-19', '2026-11-19', 'Falta', null, 'm06-test-falta');
$assert(($invalidCategory['error'] ?? '') === 'invalid_request', 'FALTA is not accepted as an incidence category');

$read = $service->listForWorkplace($actor, 1, [], 1, 25);
$otherRead = $service->listForWorkplace(new Usuario(), 2, [], 1, 25);
$assert(($read['ok'] ?? false) === true && count($read['data']['items'] ?? []) === 1
    && ($read['data']['items'][0]['revisions'][0]['reason'] ?? '') === 'Solicitud de vacaciones'
    && ($read['data']['pagination']['records_total'] ?? 0) === 1,
    'SQL list returns the selected locality and complete revision history');
$searchRead = $service->listForWorkplace($actor, 1, ['search' => 'Trabajador Uno'], 1, 10);
$searchReason = $service->listForWorkplace($actor, 1, ['search' => 'Solicitud de vacaciones'], 1, 10);
$searchCategory = $service->listForWorkplace($actor, 1, ['search' => 'Vacaciones'], 1, 10);
$searchStatus = $service->listForWorkplace($actor, 1, ['search' => 'Pendiente de autorización'], 1, 10);
$searchMiss = $service->listForWorkplace($actor, 1, ['search' => 'No existe'], 1, 10);
$rawAxiosEmpty = $service->listForWorkplace($actor, 1, [
    'worker_id' => '', 'category' => '', 'status' => '', 'start_date' => '', 'end_date' => '', 'search' => '',
], 1, 25);
$rawAxiosWorker = $service->listForWorkplace($actor, 1, ['worker_id' => '1'], 1, 25);
$invalidSort = $service->listForWorkplace($actor, 1, [], 1, 10, 'uuid_incidencia', 'desc');
$assert(($searchRead['ok'] ?? false) === true && count($searchRead['data']['items'] ?? []) === 1
    && ($searchRead['data']['pagination']['records_total'] ?? 0) === 1
    && ($searchRead['data']['pagination']['total_records'] ?? 0) === 1
    && ($searchCategory['data']['pagination']['total_records'] ?? 0) === 1
    && ($searchStatus['data']['pagination']['total_records'] ?? 0) === 1
    && ($searchReason['data']['pagination']['total_records'] ?? 0) === 1
    && ($rawAxiosEmpty['ok'] ?? false) === true
    && ($rawAxiosWorker['ok'] ?? false) === true
    && ($searchMiss['ok'] ?? false) === true && ($searchMiss['data']['pagination']['records_total'] ?? 0) === 1
    && ($searchMiss['data']['pagination']['total_records'] ?? 0) === 0
    && ($invalidSort['error'] ?? '') === 'invalid_request',
    'SQL global search is parameterized and returns scoped total plus filtered count for DataTables');
$m06PayloadNormalizer = new ReflectionMethod(\App\Controllers\ChecadorController::class, 'normalizeM06IncidenceDataPayload');
$m06PayloadNormalizer->setAccessible(true);
$baseDataTablePayload = [
    'draw' => 1, 'workplace_id' => 1, 'start' => 0, 'length' => 25,
    'worker_id' => '', 'category' => '', 'status' => '', 'start_date' => '', 'end_date' => '',
    'search' => ['value' => '', 'regex' => false], 'order' => [['column' => 6, 'dir' => 'desc']],
];
$payloadCases = [
    'initial' => $baseDataTablePayload,
    'worker string' => array_replace($baseDataTablePayload, ['worker_id' => '1']),
    'all category' => array_replace($baseDataTablePayload, ['category' => '']),
    'all status' => array_replace($baseDataTablePayload, ['status' => '']),
    'date range' => array_replace($baseDataTablePayload, ['start_date' => '2026-11-01', 'end_date' => '2026-11-30']),
    'combined' => array_replace($baseDataTablePayload, [
        'worker_id' => '23', 'category' => 'VACATION', 'status' => 'PENDING_APPROVAL',
        'start_date' => '2026-11-01', 'end_date' => '2026-11-30',
    ]),
    'clear' => $baseDataTablePayload,
    'page and order' => array_replace($baseDataTablePayload, [
        'start' => 25, 'order' => [['column' => 3, 'dir' => 'asc']],
    ]),
];
$payloadCasesOk = true;
foreach ($payloadCases as $payload) {
    $normalizedPayload = $m06PayloadNormalizer->invoke(null, $payload);
    if (!($normalizedPayload['ok'] ?? false)) { $payloadCasesOk = false; break; }
    $contractRead = $service->listForWorkplace(
        $actor,
        (int) $normalizedPayload['workplace_id'],
        $normalizedPayload['filters'],
        (int) $normalizedPayload['page'],
        (int) $normalizedPayload['length'],
        $normalizedPayload['sort_by'],
        $normalizedPayload['sort_direction']
    );
    if (!($contractRead['ok'] ?? false)) { $payloadCasesOk = false; break; }
}
$normalizedBlankPayload = $m06PayloadNormalizer->invoke(null, $baseDataTablePayload);
$normalizedWorkerString = $m06PayloadNormalizer->invoke(null, $payloadCases['worker string']);
$normalizedCombined = $m06PayloadNormalizer->invoke(null, $payloadCases['combined']);
$normalizedPageOrder = $m06PayloadNormalizer->invoke(null, $payloadCases['page and order']);
$combinedSqlRead = $normalizedCombined['ok'] ?? false
    ? $service->listForWorkplace(
        $actor, (int) $normalizedCombined['workplace_id'], $normalizedCombined['filters'],
        (int) $normalizedCombined['page'], (int) $normalizedCombined['length'],
        $normalizedCombined['sort_by'], $normalizedCombined['sort_direction']
    )
    : ['ok' => false];
$invalidWorkerPayload = $m06PayloadNormalizer->invoke(null, array_replace($baseDataTablePayload, ['worker_id' => 'worker-x']));
$invalidDatePayload = $m06PayloadNormalizer->invoke(null, array_replace($baseDataTablePayload, ['start_date' => '2026-02-30']));
$assert($payloadCasesOk
    && array_key_exists('category', $normalizedBlankPayload['filters'] ?? []) && $normalizedBlankPayload['filters']['category'] === null
    && array_key_exists('status', $normalizedBlankPayload['filters'] ?? []) && $normalizedBlankPayload['filters']['status'] === null
    && array_key_exists('start_date', $normalizedBlankPayload['filters'] ?? []) && $normalizedBlankPayload['filters']['start_date'] === null
    && array_key_exists('end_date', $normalizedBlankPayload['filters'] ?? []) && $normalizedBlankPayload['filters']['end_date'] === null
    && ($normalizedWorkerString['filters']['worker_id'] ?? null) === 1
    && ($normalizedCombined['filters']['worker_id'] ?? null) === 23
    && ($normalizedCombined['sort_by'] ?? '') === 'created_at'
    && ($normalizedPageOrder['page'] ?? 0) === 2
    && ($normalizedPageOrder['sort_by'] ?? '') === 'start_date'
    && ($normalizedPageOrder['sort_direction'] ?? '') === 'asc'
    && ($combinedSqlRead['ok'] ?? false) === true
    && count($combinedSqlRead['data']['items'] ?? []) === 1
    && ($combinedSqlRead['data']['items'][0]['worker_id'] ?? 0) === 23
    && ($invalidWorkerPayload['error'] ?? '') === 'invalid_filters'
    && ($invalidDatePayload['ok'] ?? false) === true
    && ($service->listForWorkplace($actor, 1, $invalidDatePayload['filters'], 1, 25)['error'] ?? '') === 'invalid_filter',
    'Axios/DataTables request contract normalizes empty optional values and string IDs, reaches SQL reader for initial/filter/page/sort cases, and still rejects invalid worker/date values');
$assert(($otherRead['error'] ?? '') === 'permission_denied', 'cross-locality reads are denied server-side');
$detail = $service->detail($actor, 1, $uuid);
$assert(($detail['ok'] ?? false) === true && count($detail['data']['revisions'] ?? []) === 1
    && ($detail['data']['revisions'][0]['evidence_reference'] ?? '') === 'FOLIO-23',
    'detail read returns persisted evidence and revision history after reload-equivalent query');

$pdo->exec("CREATE TRIGGER m06_revision_no_update BEFORE UPDATE ON op_rh_v2_incidencias_revisiones BEGIN SELECT RAISE(ABORT, 'revision append-only'); END");
$pdo->exec("CREATE TRIGGER m06_revision_no_delete BEFORE DELETE ON op_rh_v2_incidencias_revisiones BEGIN SELECT RAISE(ABORT, 'revision append-only'); END");
$revision = $service->appendRevision($actor, 1, $uuid, 1, 'Ajuste de periodo solicitado', 'FOLIO-REV-1');
$assert(($revision['ok'] ?? false) === true
    && ($revision['data']['incidence']['current_revision'] ?? 0) === 2
    && ($revision['data']['incidence']['revisions'][1]['reason'] ?? '') === 'Ajuste de periodo solicitado',
    'revision operation appends the next audit row, updates only the master projection, and confirms readback');
$revisionReplay = $service->appendRevision($actor, 1, $uuid, 1, 'Ajuste de periodo solicitado', 'FOLIO-REV-1');
$revisionConflict = $service->appendRevision($actor, 1, $uuid, 1, 'Contenido diferente', 'FOLIO-REV-1');
$assert(($revisionReplay['ok'] ?? false) === true && ($revisionReplay['data']['replayed'] ?? false) === true
    && Capsule::table('op_rh_v2_incidencias_revisiones')->count() === 2,
    'semantic retry of the same expected revision returns the existing persisted revision');
$assert(($revisionConflict['error'] ?? '') === 'stale_revision_conflict'
    && Capsule::table('op_rh_v2_incidencias_revisiones')->count() === 2,
    'a stale expected revision with a different payload is rejected without mutation');

$resolved = $service->transition($actor, 1, $uuid, 'resolve', 2, 'Revisión de resolución', 'FOLIO-RES-1');
$resolveReplay = $service->transition($actor, 1, $uuid, 'resolve', 2, 'Revisión de resolución', 'FOLIO-RES-1');
$authorized = $service->transition($directionActor, 1, $uuid, 'authorize', 3, '', 'FOLIO-AUTH-1');
$authorizeReplay = $service->transition($directionActor, 1, $uuid, 'authorize', 3, '', 'FOLIO-AUTH-1');
$revoked = $service->transition($directionActor, 1, $uuid, 'revoke', 4, 'Revocación documentada', 'FOLIO-REV-2');
$rejectRequest = $service->create($actor, 1, 23, 'PERMISSION', '2026-11-19', '2026-11-19', 'Solicitud para rechazar', null, 'm06-test-reject-request');
$rejectUuid = (string) ($rejectRequest['data']['incidence']['uuid_incidencia'] ?? '');
$beforeSelfAuthorization = Capsule::table('op_rh_v2_incidencias_revisiones')->count();
$selfAuthorization = $service->transition($actor, 1, $rejectUuid, 'authorize', 1, 'Autorización propia');
$assert(($selfAuthorization['error'] ?? '') === 'invalid_lifecycle_transition'
    && Capsule::table('op_rh_v2_incidencias_revisiones')->count() === $beforeSelfAuthorization,
    'the requester cannot authorize their own pending incidence');
$rejected = $service->transition($directionActor, 1, $rejectUuid, 'reject', 1, 'Rechazo documentado', 'FOLIO-REJ-1');
$revisionCountBeforeSelfCheck = Capsule::table('op_rh_v2_incidencias_revisiones')->count();
$actorTraceSource = file_get_contents(dirname(__DIR__) . '/app/Services/ChecadorAdministrativeIncidenceSqlService.php') ?: '';
$assert(Capsule::table('op_rh_v2_incidencias_revisiones')->count() === $revisionCountBeforeSelfCheck
    && !str_contains($actorTraceSource, 'actorWorkerResolver')
    && !str_contains($actorTraceSource, 'own_attendance_forbidden')
    && ($resolved['data']['incidence']['revisions'][2]['created_by_user_id'] ?? 0) === 7
    && ($authorized['data']['incidence']['revisions'][3]['approved_by_user_id'] ?? 0) === 8,
    'lifecycle keeps authenticated institutional actor and approval audit without correlating independent worker identity domains');
$actorCheck = new ReflectionMethod(ChecadorAdministrativeIncidenceSqlService::class, 'authenticatedActorMatches');
$actorCheck->setAccessible(true);
$_SESSION = ['usuario' => ['id' => 7]];
Auth::forget();
$differentActor = new Usuario();
$differentActor->id = 8;
$assert($actorCheck->invoke(null, $actor) === true && $actorCheck->invoke(null, $differentActor) === false,
    'service binds the audit actor to the active Portal3 session account before M06 authorization');
$_SESSION = ['usuario' => []];
Auth::forget();
$assert(($resolved['ok'] ?? false) === true
    && ($resolved['data']['incidence']['current_status'] ?? '') === 'RESOLVED_PENDING_AUTHORIZATION'
    && ($resolveReplay['data']['replayed'] ?? false) === true,
    'resolve appends its pending-authorization state and semantically replays without duplication');
$assert(($authorized['ok'] ?? false) === true && ($authorizeReplay['data']['replayed'] ?? false) === true
    && ($authorized['data']['incidence']['current_status'] ?? '') === 'ACTIVE'
    && ($authorized['data']['incidence']['revisions'][3]['approved_by_user_id'] ?? 0) === 8
    && ($authorized['data']['incidence']['revisions'][3]['reason'] ?? '') === 'Ajuste de periodo solicitado',
    'authorize persists ACTIVE with the authenticated decision actor and preserves the exact request revision motive');
$assert(($rejected['ok'] ?? false) === true
    && ($rejected['data']['incidence']['current_status'] ?? '') === 'REJECTED'
    && ($revoked['ok'] ?? false) === true
    && ($revoked['data']['incidence']['current_status'] ?? '') === 'CANCELLED',
    'reject and revoke append their canonical terminal statuses and read back from SQL');
$beforeInvalidTransition = Capsule::table('op_rh_v2_incidencias_revisiones')->count();
$invalidTransition = $service->transition($actor, 1, $uuid, 'authorize', 6, 'No debe autorizarse', null);
$assert(($invalidTransition['error'] ?? '') === 'invalid_lifecycle_transition'
    && Capsule::table('op_rh_v2_incidencias_revisiones')->count() === $beforeInvalidTransition,
    'a lifecycle transition from CANCELLED is rejected without adding a revision');

$legacyReadDates = [];
$legacyNullPolicyService = new ChecadorAdministrativeIncidenceSqlService(
    authorizeRead: static fn(Usuario $user, int $workplace): bool => in_array((int) $user->id, [7, 8], true) && $workplace === 1,
    authorizeLifecycle: static fn(Usuario $user, int $workplace, string $action): bool => (int) $user->id === 8
        && $workplace === 1 && in_array($action, ['authorize', 'reject', 'revoke'], true),
    readPolicy: static function (int $workplace, string $date) use (&$legacyReadDates, $canonicalRules): array {
        $legacyReadDates[] = $date;
        if ($workplace !== 1) return ['ok' => false, 'error' => 'policy_unavailable'];
        if ($date === '2025-10-03') return ['ok' => true, 'data' => [
            'status' => 'UNVERSIONED', 'timezone_id' => 'America/Mexico_City', 'policy' => null,
        ]];
        $policyId = $date < '2026-01-01' ? 2 : 6;
        return ['ok' => true, 'data' => [
            'status' => 'VERSIONED', 'timezone_id' => 'America/Mexico_City',
            'policy' => [
                'id' => $policyId, 'incidence_deadline_days' => 7,
                'incidence_authorization_rules' => $policyId === 2 ? null : $canonicalRules,
            ],
        ]];
    },
    schemaPreflight: static fn(): bool => true,
    clock: $clock,
    writerGate: static fn(): bool => true
);
$seedPreMigrationIncidence = static function (int $workerId, string $category, string $reason, string $date): string {
    $uuid = ChecadorAdministrativeIncidenceSqlService::uuidV5ForIdempotencyKey('m06-pre-migration-' . $workerId . '-' . $category . '-' . $date);
    $createdAt = $date . ' 18:00:00';
    $masterId = Capsule::table('op_rh_v2_incidencias_maestro')->insertGetId([
        'uuid_incidencia' => $uuid, 'id_personal' => $workerId, 'id_estacion' => null,
        'tipo_incidencia' => $category, 'alcance_incidencia' => 'WORKER',
        'fecha_inicio_local' => $date, 'fecha_fin_local' => $date, 'estado_actual' => 'PENDING_APPROVAL',
        'revision_actual' => 1, 'creado_at_utc' => $createdAt, 'actualizado_at_utc' => $createdAt,
    ]);
    Capsule::table('op_rh_v2_incidencias_revisiones')->insert([
        'id_incidencia_maestro' => $masterId, 'revision_numero' => 1, 'estado_revision' => 'PENDING_APPROVAL',
        'motivo' => $reason, 'folio_evidencia' => null, 'creado_por_usuario_id' => 7,
        'aprobado_por_usuario_id' => null, 'id_politica_m11' => null, 'creado_at_utc' => $createdAt,
    ]);
    return $uuid;
};
$legacyVacationUuid = $seedPreMigrationIncidence(23, 'VACATION', 'Vacaciones solicitadas', '2025-10-01');
$legacyPermissionUuid = $seedPreMigrationIncidence(41, 'PERMISSION', 'No aplicar retardo se le dio permiso', '2025-10-02');
$legacyVacationManagerAttempt = $legacyNullPolicyService->transition($actor, 1, $legacyVacationUuid, 'authorize', 1, 'Intento de Encargado');
$legacyVacationApproval = $legacyNullPolicyService->transition(
    $directionActor, 1, $legacyVacationUuid, 'authorize', 1, ''
);
$legacyPermissionApproval = $legacyNullPolicyService->transition(
    $directionActor, 1, $legacyPermissionUuid, 'authorize', 1, ''
);
$legacyVacationMasterId = (int) Capsule::table('op_rh_v2_incidencias_maestro')->where('uuid_incidencia', $legacyVacationUuid)->value('id');
$legacyPermissionMasterId = (int) Capsule::table('op_rh_v2_incidencias_maestro')->where('uuid_incidencia', $legacyPermissionUuid)->value('id');
$legacyVacationRows = Capsule::table('op_rh_v2_incidencias_revisiones')->where('id_incidencia_maestro', $legacyVacationMasterId)->orderBy('revision_numero')->get();
$legacyPermissionRows = Capsule::table('op_rh_v2_incidencias_revisiones')->where('id_incidencia_maestro', $legacyPermissionMasterId)->orderBy('revision_numero')->get();
$legacyApprovalChecks = [
    ($legacyVacationManagerAttempt['error'] ?? '') === 'permission_denied',
    ($legacyVacationApproval['ok'] ?? false) === true, ($legacyPermissionApproval['ok'] ?? false) === true,
    ($legacyVacationApproval['data']['incidence']['current_revision'] ?? 0) === 2,
    ($legacyPermissionApproval['data']['incidence']['current_revision'] ?? 0) === 2,
    ($legacyVacationApproval['data']['incidence']['revisions'][0]['policy_id'] ?? 0) === 0,
    ($legacyVacationApproval['data']['incidence']['revisions'][1]['policy_id'] ?? 0) === 2,
    ($legacyPermissionApproval['data']['incidence']['revisions'][1]['policy_id'] ?? 0) === 2,
    $legacyVacationRows[0]->id_politica_m11 === null, (int) $legacyVacationRows[1]->id_politica_m11 === 2,
    $legacyPermissionRows[0]->id_politica_m11 === null, (int) $legacyPermissionRows[1]->id_politica_m11 === 2,
    ($legacyVacationApproval['data']['incidence']['current_status'] ?? '') === 'ACTIVE',
    ($legacyPermissionApproval['data']['incidence']['current_status'] ?? '') === 'ACTIVE',
    !in_array('2026-01-01', $legacyReadDates, true), count($legacyReadDates) >= 2,
];
$legacyHistoryRowsIntact = count($legacyVacationRows) === 2 && count($legacyPermissionRows) === 2
    && $legacyVacationRows[0]->id_politica_m11 === null && $legacyPermissionRows[0]->id_politica_m11 === null;
$legacyHistoricalPolicyPinned = (int) $legacyVacationRows[1]->id_politica_m11 === 2
    && (int) $legacyPermissionRows[1]->id_politica_m11 === 2
    && !in_array('2026-01-01', $legacyReadDates, true);
$legacyDirectionApprovalsComplete = ($legacyVacationApproval['ok'] ?? false) === true
    && ($legacyPermissionApproval['ok'] ?? false) === true
    && ($legacyVacationApproval['data']['incidence']['current_status'] ?? '') === 'ACTIVE'
    && ($legacyPermissionApproval['data']['incidence']['current_status'] ?? '') === 'ACTIVE'
    && ($legacyVacationApproval['data']['incidence']['revisions'][1]['reason'] ?? '') === 'Vacaciones solicitadas'
    && ($legacyPermissionApproval['data']['incidence']['revisions'][1]['reason'] ?? '') === 'No aplicar retardo se le dio permiso';
$assert(!in_array(false, $legacyApprovalChecks, true) && $legacyHistoryRowsIntact,
    'pre-migration NULL-policy rows stay intact while each verifiable policy is resolved historically');
$assert($legacyHistoricalPolicyPinned,
    'pre-migration approvals pin policy 2 without applying the later policy');
$assert($legacyDirectionApprovalsComplete,
    'historical Direction approvals keep the original request motives and append distinct decisions');
$unverifiableUuid = $seedPreMigrationIncidence(23, 'VACATION', 'Política no verificable', '2025-10-03');
$unverifiableLegacyApproval = $legacyNullPolicyService->transition(
    $directionActor, 1, $unverifiableUuid, 'authorize', 1, 'No debe generarse revisión'
);
$unverifiableMasterId = (int) Capsule::table('op_rh_v2_incidencias_maestro')->where('uuid_incidencia', $unverifiableUuid)->value('id');
$unverifiableLegacyRows = Capsule::table('op_rh_v2_incidencias_revisiones')->where('id_incidencia_maestro', $unverifiableMasterId)->orderBy('revision_numero')->get();
$assert(($unverifiableLegacyApproval['error'] ?? '') === 'historical_policy_unavailable'
    && count($unverifiableLegacyRows) === 1 && $unverifiableLegacyRows[0]->id_politica_m11 === null
    && (int) Capsule::table('op_rh_v2_incidencias_maestro')->where('uuid_incidencia', $unverifiableUuid)->value('revision_actual') === 1,
    'a pre-migration NULL-policy incidence without a verifiable period policy stays pending and writes no revision');
$beforeInvalidTransition = Capsule::table('op_rh_v2_incidencias_revisiones')->count();

$noRevisionPermission = new ChecadorAdministrativeIncidenceSqlService(
    authorizeRead: static fn(Usuario $user, int $workplace): bool => true,
    schemaPreflight: static fn(): bool => true,
    clock: $clock,
    authorizeRevision: static fn(Usuario $user, int $workplace): bool => false
);
$deniedRevision = $noRevisionPermission->appendRevision($actor, 1, $uuid, 6, 'No autorizado');
$assert(($deniedRevision['error'] ?? '') === 'permission_denied'
    && Capsule::table('op_rh_v2_incidencias_revisiones')->count() === $beforeInvalidTransition,
    'revision ACL denial blocks before persistence');
$closedLifecycle = new ChecadorAdministrativeIncidenceSqlService(
    authorizeLifecycle: static fn(Usuario $user, int $workplace, string $action): bool => true,
    schemaPreflight: static fn(): bool => false,
    writerGate: static fn(): bool => true
);
$closedAction = $closedLifecycle->transition($actor, 1, $uuid, 'revoke', 6, 'Corte API aún no acreditado');
$assert(($closedAction['error'] ?? '') === 'schema_preflight_failed'
    && Capsule::table('op_rh_v2_incidencias_revisiones')->count() === $beforeInvalidTransition,
    'an incomplete SQL schema still blocks the lifecycle operation without mutating history');
$pdo->exec('DROP TRIGGER m06_revision_no_update');
$pdo->exec('DROP TRIGGER m06_revision_no_delete');

$secondWorkerService = new ChecadorAdministrativeIncidenceSqlService(
    authorizeRead: static fn(Usuario $user, int $workplace): bool => (int) $user->id === 7 && $workplace === 1,
    authorizeCreate: static fn(Usuario $user, int $workplace): bool => (int) $user->id === 7 && $workplace === 1,
    workerCoversPeriod: static fn(int $worker, int $workplace, string $start, string $end, string $timezone): bool => $worker === 41 && $workplace === 1,
    readPolicy: $policy,
    schemaPreflight: static fn(): bool => true,
    clock: $clock,
    writerGate: static fn(): bool => true
);
$otherWorkerIncidence = $secondWorkerService->create($actor, 1, 41, 'PERMISSION', '2026-11-19', '2026-11-19', 'Permiso de prueba', null, 'm06-test-second-worker');
$allWorkerRows = $service->listForWorkplace($actor, 1, [], 1, 25);
$individualWorkerRows = $service->listForWorkplace($actor, 1, [
    'worker_id' => 23, 'start_date' => '2026-11-19', 'end_date' => '2026-11-19',
], 1, 25);
$groupedWorkerRows = $service->listForWorkplace($actor, 1, [
    'worker_ids' => [41, 23, 41], 'start_date' => '2026-11-19', 'end_date' => '2026-11-19',
], 1, 100);
$assert(($otherWorkerIncidence['ok'] ?? false) === true
    && count($allWorkerRows['data']['items'] ?? []) === 6
    && count($individualWorkerRows['data']['items'] ?? []) === 2
    && (int) ($individualWorkerRows['data']['items'][0]['worker_id'] ?? 0) === 23,
    'the newly created incidence appears for its worker/date while a second worker remains outside the individual result');
$groupedWorkerIds = array_values(array_unique(array_map(
    static fn(array $item): int => (int) ($item['worker_id'] ?? 0),
    $groupedWorkerRows['data']['items'] ?? []
)));
sort($groupedWorkerIds, SORT_NUMERIC);
$assert(($groupedWorkerRows['ok'] ?? false) === true
    && count($groupedWorkerRows['data']['items'] ?? []) === 3
    && $groupedWorkerIds === [23, 41]
    && ($groupedWorkerRows['data']['pagination']['total_records'] ?? 0) === 3,
    'the scoped bulk-read filter deduplicates worker IDs and returns only selected workers for the requested period');

$controller = file_get_contents(dirname(__DIR__) . '/app/Controllers/ChecadorController.php') ?: '';
$routeSource = file_get_contents(dirname(__DIR__) . '/routes/web.php') ?: '';
$view = file_get_contents(dirname(__DIR__) . '/app/Views/departamento-operativo/2-recursos-humanos/checador/workspace-incidences.php') ?: '';
$incidenceItems = $read['data']['items'] ?? [];
$incidenceFilters = [];
$incidencePagination = $read['data']['pagination'] ?? [];
$incidenceWorkers = [];
$incidenceCategories = [
    'VACATION' => 'Vacaciones',
    'PERMISSION' => 'Permiso',
    'DISABILITY' => 'Incapacidad',
    'AUTHORIZED_LATENESS' => 'Retardo autorizado',
    'AUTHORIZED_EARLY_DEPARTURE' => 'Salida anticipada autorizada',
    'OFFICIAL_MISSION' => 'Misión oficial',
];
$incidenceFeedback = null;
$incidenceFormValues = [];
$incidenceState = 'ready';
$incidenceReadError = '';
$selectedWorkplaceId = 1;
$selectedWorkplaceName = 'Interlomas';
$incidenceCanCreate = false;
$incidenceCanRevise = true;
$incidenceLifecyclePermissions = ['resolve' => true, 'authorize' => true, 'reject' => true, 'revoke' => true];
$incidenceWriterReady = false;
$incidenceRosterAvailable = false;
$_SESSION = [];
ob_start();
require dirname(__DIR__) . '/app/Views/departamento-operativo/2-recursos-humanos/checador/workspace-incidences.php';
$renderedIncidenceView = (string) ob_get_clean();
$detailModalPosition = strpos($renderedIncidenceView, 'id="m06-incidence-detail-modal"');
$tableEndPosition = strpos($renderedIncidenceView, '</table>');
$assert($detailModalPosition !== false && $tableEndPosition !== false && $detailModalPosition > $tableEndPosition
    && str_contains($renderedIncidenceView, 'data-m06-history-list')
    && str_contains($renderedIncidenceView, 'class="tab-pane fade show active"')
    && str_contains($renderedIncidenceView, 'class="tab-pane fade"'),
    'shared detail/history modal is outside DataTables and retains valid Bootstrap tab panes');
$moduleJs = file_get_contents(dirname(__DIR__) . '/public/assets/js/departamento-operativo/2-recursos-humanos/checador.incidences.datatable.init.js') ?: '';
$assert(str_contains($moduleJs, 'showIncidence(row,')
    && str_contains($moduleJs, 'renderHistory(row)')
    && str_contains($moduleJs, 'Solicitud de vacaciones') === false
    && str_contains($moduleJs, 'revision.created_by_user_id')
    && str_contains($moduleJs, 'revision.created_by_user_name')
    && str_contains($moduleJs, 'revision.approved_by_user_name')
    && str_contains($moduleJs, 'row.uuid_incidencia'),
    'detail and persisted revision data are populated from the authorized SQL response after each asynchronous draw');
$assert(str_contains($renderedIncidenceView, 'class="btn-close btn-close-white" data-bs-dismiss="modal"')
    && !str_contains($renderedIncidenceView, '>Cerrar</button></div>'),
    'shared detail/history modal uses the right-aligned Portal3 red-soft close button');
$writeErrorMessage = new ReflectionMethod(\App\Controllers\ChecadorController::class, 'm06WriteErrorMessage');
$writeErrorMessage->setAccessible(true);
$historicalPolicyMessage = (string) $writeErrorMessage->invoke(null, 'historical_policy_unavailable');
$incidenceFeedback = ['type' => 'error', 'message' => $historicalPolicyMessage];
ob_start();
require dirname(__DIR__) . '/app/Views/departamento-operativo/2-recursos-humanos/checador/workspace-incidences.php';
$renderedHistoricalPolicyError = (string) ob_get_clean();
$incidenceFeedback = null;
$assert(str_contains($historicalPolicyMessage, 'No se generó una nueva revisión')
    && str_contains($historicalPolicyMessage, 'pendiente de autorización de Dirección')
    && str_contains($renderedHistoricalPolicyError, htmlspecialchars($historicalPolicyMessage, ENT_QUOTES, 'UTF-8'))
    && str_contains($renderedHistoricalPolicyError, 'role="status"'),
    'unverifiable historical policy failure is shown in the lifecycle feedback alert with a clear no-write and pending-review message');
$assert(str_contains($controller, 'm06AdministrativeIncidenceSqlService()')
    && !str_contains($controller, '$reader->createIncidence($user')
    && !str_contains($controller, '$reader->readApplicableIncidences($user, $workerId, $requestedWorkplace, $date)'),
    'M06 create/list controller flow no longer calls API or requires an attendance snapshot');
$closedUntilVerified = new ChecadorAdministrativeIncidenceSqlService(
    schemaPreflight: static fn(): bool => true
);
$readiness = $closedUntilVerified->writeReadiness();
$serviceSource = file_get_contents(dirname(__DIR__) . '/app/Services/ChecadorAdministrativeIncidenceSqlService.php') ?: '';
$cutoverReady = new ChecadorAdministrativeIncidenceSqlService(
    schemaPreflight: static fn(): bool => true,
    writerGate: static fn(): bool => true
);
$cutoverReadiness = $cutoverReady->writeReadiness();
$factoryStart = strpos($controller, 'private static function m06AdministrativeIncidenceSqlService');
$factoryEnd = $factoryStart === false ? false : strpos($controller, 'private static function loadSnapshotState', $factoryStart);
$factorySource = $factoryStart !== false && $factoryEnd !== false
    ? substr($controller, $factoryStart, $factoryEnd - $factoryStart)
    : '';
$assert($factorySource !== ''
    && !str_contains($factorySource, 'Database::isLocalDevelopmentDatabaseConnection()')
    && !str_contains($factorySource, 'apiWriterCutoverVerified')
    && !str_contains($factorySource, 'historyProtectionVerified:')
    && str_contains($serviceSource, 'ChecadorAdministrativeIncidenceWriterGate::class')
    && ($closedByDefault['ready'] ?? true) === false
    && ($closedByDefault['reason'] ?? '') === 'm06_writer_gate_closed',
    'M06 factory uses the separate operational/E2E gate and preserves the default closed state in tests');
$preflightStart = strpos($serviceSource, 'public function mariadbSchemaReady(');
$preflightEnd = strpos($serviceSource, 'private function policyForPeriod(', $preflightStart ?: 0);
$preflightSource = $preflightStart !== false && $preflightEnd !== false
    ? substr($serviceSource, $preflightStart, $preflightEnd - $preflightStart)
    : '';
$assert(($cutoverReadiness['ready'] ?? false) === true
    && $preflightSource !== ''
    && str_contains($preflightSource, 'information_schema.STATISTICS')
    && str_contains($preflightSource, 'SUB_PART')
    && !str_contains($preflightSource, 'information_schema.KEY_COLUMN_USAGE')
    && !str_contains($preflightSource, 'uk_v2_incidencia_uuid')
    && !str_contains($preflightSource, 'fk_v2_incid_maestro_localidad')
    && !str_contains($preflightSource, 'hasEffectiveTablePrivilege'),
    'M06 writer validates unique keys without requiring physical FK metadata once its isolated/cutover gate is explicitly satisfied');
$assert(str_contains($view, 'm06-incidence-search-modal')
    && str_contains($view, 'm06-incidence-create-modal')
    && str_contains($view, 'data-checador-m06-incidences')
    && str_contains($moduleJs, 'Ver historial')
    && !str_contains($view, 'INCAPACITY') && !str_contains($view, 'JUSTIFICATION'),
    'Portal3-native search, new-incidence modal, table, detail/history and canonical categories are rendered');
$assert(str_contains($view, '<th scope="col">Trabajador / número de empleado</th>')
    && str_contains($view, '<th scope="col">Estación</th>')
    && str_contains($view, '<th scope="col">Motivo</th>')
    && str_contains($moduleJs, 'row.employee_number')
    && str_contains($moduleJs, "data: 'reason'")
    && str_contains($moduleJs, 'table.dataset.m06WorkplaceName')
    && str_contains($serviceSource, "->orWhere('r.motivo', 'like', \$like)"),
    'M06 table presents employee number, authorized station and current revision reason, with server-side reason search');
$assert(str_contains($moduleJs, "lifecycle('revision'")
    && str_contains($moduleJs, "lifecycle('resolve'")
    && str_contains($moduleJs, "lifecycle('authorize'")
    && str_contains($moduleJs, "lifecycle('reject'")
    && str_contains($moduleJs, "lifecycle('revoke'")
    && str_contains($renderedIncidenceView, 'id="m06-incidence-action-modal"')
    && str_contains($renderedIncidenceView, 'data-m06-writer-ready="0"'),
    'existing M06 UI exposes ACL-controlled revision/lifecycle forms and keeps submit disabled when server readiness is false');
$assert(str_contains($view, '<i class="ti ti-search me-1"')
    && str_contains($view, '<i class="ti ti-plus me-1"')
    && str_contains($view, '<i class="ti ti-eye me-1"')
    && str_contains($view, '<i class="ti ti-history me-1"')
    && str_contains($view, 'btn-close btn-close-white'),
    'M06 dropdown actions and modal close control include the requested Tabler icons');
$searchOption = strpos($view, 'Buscar incidencias</button>');
$createOption = strpos($view, 'Nueva incidencia</button>');
$createPermissionGuard = strpos($view, "if ((\$incidenceCanCreate ?? false) === true):", $searchOption ?: 0);
$assert(str_contains($view, 'data-bs-target="#m06-incidence-search-modal"')
    && str_contains($view, 'data-bs-target="#m06-incidence-create-modal"')
    && !str_contains($view, 'id="m06-incidence-options"')
    && $searchOption !== false && $createOption !== false && $createPermissionGuard !== false && $createPermissionGuard < $createOption,
    'Header actions target both Bootstrap modals without duplicate options dropdown and keep the create action inside the server permission guard');
$assert(str_contains($moduleJs, 'No hay incidencias registradas para los filtros seleccionados')
    && str_contains($moduleJs, 'No fue posible consultar las incidencias')
    && str_contains($moduleJs, "setListState(message + (preserveRows")
    && str_contains($moduleJs, 'lastSuccessfulResponse ||')
    && !str_contains($view, 'alert alert-light border mb-0')
    && str_contains($view, 'if ($feedbackMessage !== null):')
    && substr_count($view, '<?= $esc($writerBlockMessage) ?>') === 1,
    'empty state is legible and exact, SQL failure remains distinct, and the blocked-write notice is not duplicated');
$assert(str_contains($view, 'class="card-header ')
    && !str_contains($view, 'card-header bg-primary')
    && str_contains($view, 'id="incidence-workspace-heading">Listado de incidencias</h4>')
    && str_contains($view, 'modal-header modal-colored-header bg-primary text-white')
    && str_contains($view, 'ti ti-plus me-1')
    && str_contains($view, 'btn bg-danger-subtle text-danger')
    && str_contains($view, 'btn btn-success')
    && str_contains($view, 'btn btn-primary'),
    'card, modal headers and modal footer buttons reuse the referenced Portal3 components');
$incidencePathWorkerId = 23;
$incidencePathWorkerName = 'Trabajador Uno';
$incidencePathDate = '2026-12-04';
ob_start();
require dirname(__DIR__) . '/app/Views/departamento-operativo/2-recursos-humanos/checador/workspace-incidences.php';
$renderedIndividualIncidenceView = (string) ob_get_clean();
$assert(str_contains($renderedIndividualIncidenceView, 'Nombre completo')
    && str_contains($renderedIndividualIncidenceView, 'Trabajador Uno')
    && str_contains($renderedIndividualIncidenceView, 'Fecha laboral')
    && str_contains($renderedIndividualIncidenceView, '2026-12-04')
    && str_contains($renderedIndividualIncidenceView, 'Estación')
    && str_contains($renderedIndividualIncidenceView, 'Interlomas'),
    'individual incidence view identifies authorized worker, selected work date and current station independently of incidence rows');
$assert(!str_contains($renderedIncidenceView, 'Persona y fecha consultadas')
    && str_contains($renderedIncidenceView, 'data-m06-workplace-name="Interlomas"'),
    'general incidence listing keeps its current presentation and station context');
$incidenceContextToken = str_repeat('a', 48);
$incidenceAttendanceHref = '/departamento-operativo/recursos-humanos/checador/asistencia';
$incidenceCanCreate = true;
ob_start();
require dirname(__DIR__) . '/app/Views/departamento-operativo/2-recursos-humanos/checador/workspace-incidences.php';
$renderedIndividualIncidenceView = (string) ob_get_clean();
$assert(str_contains($renderedIndividualIncidenceView, 'data-m06-data-url="/departamento-operativo/recursos-humanos/checador/incidencias/data"')
    && str_contains($renderedIndividualIncidenceView, 'name="incidence_context_token" value="' . $incidenceContextToken . '"'),
    'individual M06 data remains worker/date scoped');
$assert(str_contains($renderedIndividualIncidenceView, 'method="post" action="/departamento-operativo/recursos-humanos/checador/asistencia"'),
    'return uses the clean attendance route');
$assert(str_contains($renderedIndividualIncidenceView, 'name="_csrf_token"')
    && str_contains($renderedIndividualIncidenceView, 'name="workplace_id"')
    && str_contains($renderedIndividualIncidenceView, 'name="date"')
    && str_contains($renderedIndividualIncidenceView, 'Volver a Asistencia del día'),
    'individual view uses a CSRF-protected POST to return to the same authorized attendance station/date');
$select2MethodStart = strpos($controller, 'public function incidences(?string $workerIdPath = null, ?string $datePath = null): void');
$select2MethodEnd = strpos($controller, 'public function adjustments(): void', $select2MethodStart ?: 0);
$incidencesMethod = $select2MethodStart !== false && $select2MethodEnd !== false
    ? substr($controller, $select2MethodStart, $select2MethodEnd - $select2MethodStart)
    : '';
$moduleJs = file_get_contents(dirname(__DIR__) . '/public/assets/js/departamento-operativo/2-recursos-humanos/checador.incidences.datatable.init.js') ?: '';
$assert(str_contains($view, 'data-m06-worker-select="create"')
    && str_contains($view, 'data-m06-worker-select="filter"')
    && str_contains($view, '<option value="">Todos</option>')
    && !str_contains($view, "require __DIR__ . '/_workspace-context.php'")
    && str_contains($incidencesMethod, '/assets/libs/select2/dist/js/select2.full.min.js')
    && str_contains($incidencesMethod, '/assets/libs/select2/dist/js/i18n/es.js')
    && str_contains($incidencesMethod, '/assets/css/select2-modal.css'),
    'both authorized worker selectors use the existing Select2 assets, keep Todos, and omit only the M06 context bar');
$assert(str_contains($moduleJs, "width: '100%'")
    && str_contains($moduleJs, "language: 'es'")
    && str_contains($moduleJs, 'dropdownParent: $(modal)')
    && str_contains($moduleJs, "addEventListener('shown.bs.modal'")
    && str_contains($moduleJs, "addEventListener('hidden.bs.modal'")
    && str_contains($moduleJs, "select2('destroy')")
    && str_contains($moduleJs, 'select2-hidden-accessible'),
    'Select2 initializes once inside each modal on open and is destroyed before reopening');
$assert(str_contains($view, 'x-data="m06IncidenceFilters"')
    && str_contains($view, 'method="post" action="/departamento-operativo/recursos-humanos/checador/incidencias/data"')
    && str_contains($view, 'name="_csrf_token"')
    && str_contains($view, 'x-model="filters.worker_id"')
    && str_contains($view, '@submit.prevent="buscar"')
    && str_contains($moduleJs, 'axios.post(table.dataset.m06DataUrl')
    && str_contains($moduleJs, "'X-CSRF-TOKEN'")
    && str_contains($moduleJs, 'serverSide: true')
    && str_contains($moduleJs, 'order: request.order || []')
    && str_contains($moduleJs, 'requestId !== latestRequest')
    && str_contains($moduleJs, 'lastSuccessfulResponse')
    && str_contains($moduleJs, 'setListState(message + (preserveRows')
    && !str_contains($view, 'method="get" action="/departamento-operativo/recursos-humanos/checador/incidencias"')
    && !str_contains($view, '?workplace_id='),
    'M06 filters use Alpine state and Axios JSON POST with CSRF, server-side DataTables, stale-response protection, and no query-string filters');
$incidenceGetStart = strpos($controller, 'public function incidences(?string $workerIdPath = null, ?string $datePath = null): void');
$incidenceDataStart = strpos($controller, 'public function incidencesData(?string $workerIdPath = null, ?string $datePath = null): void', $incidenceGetStart ?: 0);
$incidenceCreateStart = strpos($controller, 'public function createIncidence(): void');
$incidenceCreateEnd = $incidenceCreateStart === false ? false : strpos($controller, 'public function ', $incidenceCreateStart + 20);
$incidenceGetSource = $incidenceGetStart !== false && $incidenceDataStart !== false
    ? substr($controller, $incidenceGetStart, $incidenceDataStart - $incidenceGetStart)
    : '';
$incidenceCreateSource = $incidenceCreateStart !== false && $incidenceCreateEnd !== false
    ? substr($controller, $incidenceCreateStart, $incidenceCreateEnd - $incidenceCreateStart)
    : '';
$contextHandoffStart = strpos($controller, 'private static function renderM06ContextHandoff(');
$contextHandoffEnd = $contextHandoffStart === false ? false : strpos($controller, 'private static function isM06AjaxMutation(', $contextHandoffStart);
$contextHandoffSource = $contextHandoffStart !== false && $contextHandoffEnd !== false
    ? substr($controller, $contextHandoffStart, $contextHandoffEnd - $contextHandoffStart)
    : '';
$assert(str_contains($incidenceGetSource, "Request::method() === 'GET' && !\$navigationStateRestored")
    && str_contains($incidenceGetSource, "&& (\$query !== [] || \$workerIdPath !== null || \$datePath !== null)")
    && str_contains($incidenceGetSource, "'incidencePathWorkerName' => \$pathWorkerName")
    && str_contains($incidenceGetSource, "self::renderM06ContextHandoff(\$handoff")
    && str_contains($contextHandoffSource, '<form method="post" action="')
    && str_contains($contextHandoffSource, "name=\"_csrf_token\"")
    && str_contains($contextHandoffSource, 'CsrfToken::token()')
    && str_contains($incidenceCreateSource, 'renderM06ActionReturn')
    && !str_contains($incidenceCreateSource, 'm06IncidenceReturnLocation'),
    'legacy GET links hand off only when browser state is not restored; the recovery POST is CSRF-protected and M06 creation returns through its bound clean context');
$assert(str_contains($controller, 'public function incidencesData(?string $workerIdPath = null, ?string $datePath = null): void')
    && str_contains($controller, 'normalizeM06IncidenceDataPayload($payload)')
    && str_contains($controller, 'authorizeIncidenceRead($workplaceId)')
    && str_contains($controller, 'selected_station_context_mismatch')
    && str_contains($routeSource, "'/recursos-humanos/checador/incidencias/data'")
    && str_contains($routeSource, "Route::auth(['ChecadorController', 'incidencesData'])"),
    'async M06 read route rechecks authenticated read ACL and selected session-locality context');
$incidenceDataMethodStart = strpos($controller, 'public function incidencesData(?string $workerIdPath = null, ?string $datePath = null): void');
$incidenceDataMethodEnd = strpos($controller, 'private static function storeM06IncidenceContext', $incidenceDataMethodStart ?: 0);
$incidenceDataMethod = $incidenceDataMethodStart !== false && $incidenceDataMethodEnd !== false
    ? substr($controller, $incidenceDataMethodStart, $incidenceDataMethodEnd - $incidenceDataMethodStart)
    : '';
$assert(str_contains($routeSource, "'/recursos-humanos/checador/incidencias/{workerId:\\d+}/{date:\\d{4}-\\d{2}-\\d{2}}/data'")
    && str_contains($routeSource, "'/recursos-humanos/checador/incidencias/{workerId:\\d+}/{date:\\d{4}-\\d{2}-\\d{2}}/data', Route::auth(['ChecadorController', 'incidencesData'])")
    && str_contains($incidenceDataMethod, 'isAuthorizedM06IncidencePathWorker($workplaceId, $pathWorkerId, (string) $datePath)')
    && str_contains($incidenceDataMethod, "\$request['filters']['worker_id'] = \$pathWorkerId")
    && str_contains($incidenceDataMethod, "\$request['filters']['start_date'] = \$datePath")
    && str_contains($incidenceDataMethod, "\$request['filters']['end_date'] = \$datePath"),
    'individual server read revalidates the worker and pins worker/date filters regardless of browser payload');
$assert(str_contains($controller, 'readM06ContextIncidence')
    && str_contains($controller, 'm06ContextMatchesIncidence')
    && str_contains($controller, "'Incidencia registrada correctamente. Pendiente de autorización'")
    && str_contains($controller, '->create(')
    && str_contains($controller, "'expires_at' => time() + 7200"),
    'M06 writes retain their verified SQL result and validate source context before creating or changing an incidence');
$assert(str_contains($moduleJs, 'row.action_context_token')
    && str_contains($controller, "['action_context_token'] = self::storeM06IncidenceContext(")
    && str_contains($controller, "\$isIndividual ? 'individual' : 'list'"),
    'revision and lifecycle actions receive per-incidence context tokens for individual and general-list origins');
$assert(str_contains($view, 'data-m06-context-token=')
    && str_contains($view, 'Volver a Asistencia del día')
    && str_contains($controller, "'workplace_id' => \$workplaceId")
    && str_contains($controller, "'date' => \$datePath"),
    'individual view retains station/date return navigation');
$assert(str_contains($routeSource, "'/recursos-humanos/checador/incidencias/crear'")
    && str_contains($routeSource, "'/recursos-humanos/checador/incidencias/{uuidIncidencia:[0-9a-fA-F-]{36}}/revisiones'")
    && str_contains($routeSource, "/resolver'") && str_contains($routeSource, "/autorizar'")
    && str_contains($routeSource, "/rechazar'") && str_contains($routeSource, "/revocar'"),
    'six authenticated Portal3 write routes cover creation, revision, resolve, authorize, reject, and revoke');
$lifecycleStart = strpos($controller, 'private function handleLifecycle(string $uuidIncidencia, string $action): void');
$lifecycleEnd = $lifecycleStart === false ? false : strpos($controller, 'private static function preparePunchReportRows', $lifecycleStart);
$lifecycleControllerSource = $lifecycleStart !== false && $lifecycleEnd !== false
    ? substr($controller, $lifecycleStart, $lifecycleEnd - $lifecycleStart)
    : '';
$assert($lifecycleControllerSource !== ''
    && str_contains($controller, '->appendRevision(')
    && str_contains($lifecycleControllerSource, '->transition(')
    && !str_contains($lifecycleControllerSource, 'ChecadorDailyReadService')
    && !str_contains($lifecycleControllerSource, 'lifecycleAction('),
    'M06 revision and lifecycle controller paths use the Portal3 SQL writer without HTTP API calls');
$access = file_get_contents(dirname(__DIR__) . '/app/Services/ChecadorAccessService.php') ?: '';
$responsibilityResolver = file_get_contents(dirname(__DIR__) . '/app/Services/ChecadorStationIncidenceResponsibilityResolver.php') ?: '';
$readAuthStart = strpos($access, 'public static function authorizeIncidenceRead(');
$revisionAuthStart = strpos($access, 'public static function authorizeIncidenceRevision(');
$evaluationAuthStart = strpos($access, 'public static function authorizeEvaluation(');
$readCreateSource = $readAuthStart !== false && $evaluationAuthStart !== false
    ? substr($access, $readAuthStart, $evaluationAuthStart - $readAuthStart)
    : '';
$readCreateChecks = [
    'read_role_matrix' => str_contains($readCreateSource, 'incidencePositionAllows($positionId, ChecadorV2PermissionService::INCIDENCE_READ)'),
    'read_effective_grant' => str_contains($readCreateSource, 'ChecadorV2PermissionService::allows((int) $user->id, $positionId, ChecadorV2PermissionService::INCIDENCE_READ)'),
    'create_role_matrix' => str_contains($readCreateSource, 'incidencePositionAllows($positionId, ChecadorV2PermissionService::INCIDENCE_CREATE)'),
    'create_effective_grant' => str_contains($readCreateSource, 'ChecadorV2PermissionService::INCIDENCE_CREATE)'),
    'correct_effective_grant' => str_contains($readCreateSource, 'ChecadorV2PermissionService::INCIDENCE_REVISE)'),
    'no_physical_rh_grant' => !str_contains($readCreateSource, 'ModuloDptoOperativoService::getPermiso'),
    'create_capability' => str_contains($readCreateSource, "'capability' => 'M06_CREATE'"),
    'correct_capability' => str_contains($readCreateSource, "'capability' => 'M06_CORRECT'"),
];
$assert(!in_array(false, $readCreateChecks, true)
    && $revisionAuthStart !== false
    && str_contains(substr($access, $revisionAuthStart, $evaluationAuthStart - $revisionAuthStart), 'incidencePositionAllows($positionId, ChecadorV2PermissionService::INCIDENCE_REVISE)')
    && str_contains(substr($access, $revisionAuthStart, $evaluationAuthStart - $revisionAuthStart), 'ChecadorV2PermissionService::INCIDENCE_REVISE)'),
    'M06 read/create/correct use explicit effective grants, the approved role allowlists, and canonical Checador scope');
if (in_array(false, $readCreateChecks, true)) echo 'M06_READ_CREATE_SOURCE_DIAGNOSTIC ' . json_encode($readCreateChecks) . PHP_EOL;
$lifecycleStart = strpos($access, 'public static function authorizeLifecycle(');
$lifecycleEnd = $lifecycleStart === false ? false : strpos($access, 'private static function lifecyclePositionAllows(', $lifecycleStart);
$lifecycleSource = $lifecycleStart !== false && $lifecycleEnd !== false
    ? substr($access, $lifecycleStart, $lifecycleEnd - $lifecycleStart) : '';
$positionCapability = new ReflectionMethod(ChecadorAccessService::class, 'lifecyclePositionAllows');
$positionCapability->setAccessible(true);
$functionalAclCases = [
    [6, 'resolve', true], [6, 'authorize', false], [6, 'reject', false], [6, 'revoke', false],
    [13, 'resolve', false], [13, 'authorize', true], [13, 'reject', true], [13, 'revoke', true],
    [14, 'authorize', false], [13, 'unknown', false],
];
$functionalAclCasesPass = true;
foreach ($functionalAclCases as [$position, $action, $expected]) {
    if ($positionCapability->invoke(null, $position, $action) !== $expected) { $functionalAclCasesPass = false; break; }
}
$incidencePositionAllows = new ReflectionMethod(ChecadorAccessService::class, 'incidencePositionAllows');
$incidencePositionAllows->setAccessible(true);
$functionalEligibilityCases = [
    [6, ChecadorV2PermissionService::INCIDENCE_READ, true],
    [7, ChecadorV2PermissionService::INCIDENCE_READ, true],
    [13, ChecadorV2PermissionService::INCIDENCE_READ, true],
    [6, ChecadorV2PermissionService::INCIDENCE_CREATE, true],
    [7, ChecadorV2PermissionService::INCIDENCE_CREATE, true],
    [13, ChecadorV2PermissionService::INCIDENCE_CREATE, false],
    [6, ChecadorV2PermissionService::INCIDENCE_REVISE, true],
    [7, ChecadorV2PermissionService::INCIDENCE_REVISE, true],
    [13, ChecadorV2PermissionService::INCIDENCE_REVISE, false],
    [7, ChecadorV2PermissionService::INCIDENCE_APPROVE, false],
];
$functionalEligibilityPass = true;
foreach ($functionalEligibilityCases as [$position, $permission, $expected]) {
    if ($incidencePositionAllows->invoke(null, $position, $permission) !== $expected) { $functionalEligibilityPass = false; break; }
}
$assert($functionalAclCasesPass && $functionalEligibilityPass
    && str_contains($responsibilityResolver, 'ChecadorAccessService::incidenceActionPositionEligible')
    && str_contains($responsibilityResolver, 'position_not_eligible_for_action')
    && str_contains($lifecycleSource, 'self::authorize($requestedLocalityId)')
    && str_contains($lifecycleSource, "where('estatus', 0)")
    && str_contains($lifecycleSource, 'incidenceActionPositionEligible($positionId, strtoupper($action))')
    && str_contains($lifecycleSource, 'ChecadorV2PermissionService::INCIDENCE_READ')
    && str_contains($lifecycleSource, 'ChecadorV2PermissionService::allows((int) $user->id, $positionId, $permission)')
    && !str_contains($lifecycleSource, 'ModuloDptoOperativoService::getPermiso')
    && str_contains($access, 'authorizeEvaluation(')
    && str_contains($access, 'authorizeFalta('),
    'M06 position 7 is blocked from lifecycle resolution even if a rule or stale grant exists; posts 6/13 retain eligible lifecycle actions and locality checks');
$assert(str_contains($controller, 'CsrfToken::validate($csrf)')
    && str_contains($controller, 'authorizeIncidenceCreate($workplaceId)')
    && str_contains($controller, '->create('),
    'POST validates CSRF, rechecks locality permission, then delegates to the SQL writer');
$listReadStart = strpos($serviceSource, 'public function listForWorkplace(');
$detailReadStart = strpos($serviceSource, 'public function detail(', $listReadStart ?: 0);
$listReadSource = $listReadStart !== false && $detailReadStart !== false
    ? substr($serviceSource, $listReadStart, $detailReadStart - $listReadStart)
    : '';
$assert(str_contains($listReadSource, "'exception_class' => \$exception::class")
    && str_contains($listReadSource, "'sqlstate' => \$sqlState")
    && str_contains($listReadSource, "'stage' => \$readStage")
    && str_contains($listReadSource, "Logger::error('M06 incidence SQL list read failed'")
    && !str_contains($listReadSource, 'getSql()')
    && !str_contains($listReadSource, 'toSql()'),
    'M06 list SQL failure logs exception class, SQLSTATE and fixed query stage without SQL or bindings');
$assert(str_contains($serviceSource, "connection('default')")
    && str_contains($serviceSource, '->transaction(')
    && str_contains($serviceSource, "'id_localidad' => \$workplaceId")
    && str_contains($serviceSource, "nullableMap['op_rh_v2_incidencias_maestro.id_estacion']")
    && str_contains($serviceSource, "nullableMap['op_rh_v2_incidencias_revisiones.aprobado_por_usuario_id']")
    && str_contains($serviceSource, 'readback_unconfirmed'),
    'writer uses default SQL connection, transaction, canonical locality and readback');

$lateService = new ChecadorAdministrativeIncidenceSqlService(
    authorizeRead: static fn(Usuario $user, int $workplace): bool => in_array((int) $user->id, [7, 8], true) && $workplace === 1,
    authorizeCreate: static fn(Usuario $user, int $workplace): bool => (int) $user->id === 7 && $workplace === 1,
    workerCoversPeriod: static fn(int $worker, int $workplace, string $start, string $end, string $timezone): bool => $worker === 23 && $workplace === 1,
    readPolicy: $policy, schemaPreflight: static fn(): bool => true,
    clock: static fn(): DateTimeImmutable => new DateTimeImmutable('2026-11-30 18:00:00', new DateTimeZone('UTC')),
    authorizeRevision: static fn(Usuario $user, int $workplace): bool => (int) $user->id === 7 && $workplace === 1,
    authorizeLifecycle: static fn(Usuario $user, int $workplace, string $action): bool => in_array((int) $user->id, [7, 8], true) && $workplace === 1,
    writerGate: static fn(): bool => true
);
$preview = $lateService->registrationDeadline($actor, 1, 23, '2026-11-19', '2026-11-19');
$previewTimely = $service->registrationDeadline($actor, 1, 23, '2026-11-19', '2026-11-19');
$assert(($preview['ok'] ?? false) && ($preview['expired'] ?? false) && ($preview['deadline_date'] ?? '') === '2026-11-26'
    && ($previewTimely['ok'] ?? false) && ($previewTimely['expired'] ?? true) === false
    && ($service->registrationDeadline($actor, 2, 23, '2026-11-19', '2026-11-19')['error'] ?? '') === 'permission_denied'
    && ($service->registrationDeadline($actor, 1, 41, '2026-11-19', '2026-11-19')['error'] ?? '') === 'worker_scope_unverified',
    'deadline preview returns the server decision and enforces locality and worker scope');
$beforeExpired = Capsule::table('op_rh_v2_incidencias_maestro')->count();
$expiredCreate = $lateService->create($actor, 1, 23, 'PERMISSION', '2026-11-19', '2026-11-19', 'Vencida', null, 'm06-expired-test');
$assert(($expiredCreate['error'] ?? '') === 'registration_deadline_expired'
    && Capsule::table('op_rh_v2_incidencias_maestro')->count() === $beforeExpired,
    'expired create is rejected before persistence');
$clockCalls = 0;
$crossMidnightService = new ChecadorAdministrativeIncidenceSqlService(
    authorizeCreate: static fn(): bool => true,
    workerCoversPeriod: static fn(): bool => true,
    readPolicy: $policy, schemaPreflight: static fn(): bool => true,
    clock: static function () use (&$clockCalls): DateTimeImmutable {
        return new DateTimeImmutable(++$clockCalls === 1 ? '2026-11-27 05:59:59 UTC' : '2026-11-27 06:00:00 UTC');
    },
    writerGate: static fn(): bool => true
);
$crossMidnight = $crossMidnightService->create($actor, 1, 23, 'PERMISSION', '2026-11-19', '2026-11-19', 'Medianoche', null, 'm06-midnight-test');
$assert(($crossMidnight['error'] ?? '') === 'registration_deadline_expired'
    && Capsule::table('op_rh_v2_incidencias_maestro')->count() === $beforeExpired,
    'deadline is rechecked inside the transaction when local midnight passes');
$timely = $service->create($actor, 1, 23, 'PERMISSION', '2026-11-19', '2026-11-19', 'Registrada a tiempo', null, 'm06-timely-test');
$timelyUuid = (string) ($timely['data']['incidence']['uuid_incidencia'] ?? '');
$beforeRevision = Capsule::table('op_rh_v2_incidencias_revisiones')->count();
$backdate = $lateService->appendRevision($actor, 1, $timelyUuid, 1, 'Cambiar fechas', null, '2026-11-01', '2026-11-01');
$assert(($timely['ok'] ?? false) && ($backdate['error'] ?? '') === 'registration_deadline_expired'
    && Capsule::table('op_rh_v2_incidencias_revisiones')->count() === $beforeRevision,
    'revision cannot backdate an incidence to a period already expired at original registration');
$lateRevision = $lateService->appendRevision($actor, 1, $timelyUuid, 1, 'Revisión posterior');
$lateResolve = $lateService->transition($actor, 1, $timelyUuid, 'resolve', 2, 'Revisión completa');
$lateAuthorize = $lateService->transition($directionActor, 1, $timelyUuid, 'authorize', 3, '');
$assert(($lateRevision['ok'] ?? false) && ($lateResolve['ok'] ?? false) && ($lateAuthorize['ok'] ?? false),
    'timely incidence remains reviewable and authorizable after the deadline');
$direct = $service->create($actor, 1, 23, 'AUTHORIZED_LATENESS', '2026-11-19', '2026-11-19', 'Autorización directa según M11', null, 'm06-test-direct-lateness');
$assert(($direct['ok'] ?? false) === true
    && ($direct['data']['incidence']['current_status'] ?? '') === 'ACTIVE'
    && ($direct['data']['incidence']['revisions'][0]['status'] ?? '') === 'ACTIVE'
    && ($direct['data']['incidence']['revisions'][0]['policy_id'] ?? 0) === 1
    && ($direct['data']['incidence']['revisions'][0]['approved_by_user_id'] ?? 0) === 0,
    'M11 false rule creates direct ACTIVE lateness with pinned policy and no fabricated approver');
$deniedRulePolicy = static function (int $workplaceId, string $date) use ($canonicalRules): array {
    $rules = $canonicalRules;
    $rules['PERMISSION'] = false;
    return ['ok' => true, 'data' => ['status' => 'VERSIONED', 'timezone_id' => 'America/Mexico_City',
        'policy' => ['id' => 2, 'incidence_deadline_days' => 7, 'incidence_authorization_rules' => $rules]]];
};
$invalidDirectService = new ChecadorAdministrativeIncidenceSqlService(
    authorizeRead: static fn(Usuario $user, int $workplace): bool => true,
    authorizeCreate: static fn(Usuario $user, int $workplace): bool => true,
    workerCoversPeriod: static fn(int $worker, int $workplace, string $start, string $end, string $timezone): bool => true,
    readPolicy: $deniedRulePolicy,
    schemaPreflight: static fn(): bool => true,
    clock: $clock,
    writerGate: static fn(): bool => true
);
$unauthorizedDirect = $invalidDirectService->create($actor, 1, 23, 'PERMISSION', '2026-11-19', '2026-11-19', 'No debe ser directa', null, 'm06-test-invalid-direct');
$assert(($unauthorizedDirect['ok'] ?? false) === false
    && ($unauthorizedDirect['error'] ?? '') === 'policy_unavailable',
    'M11 false rule cannot grant direct authority to a category outside the two approved types');
$retiredOfficialMission = $service->create($actor, 1, 23, 'OFFICIAL_MISSION', '2026-11-19', '2026-11-19', 'Comisión oficial retirada', null, 'm06-test-retired-official-mission');
$assert(($retiredOfficialMission['ok'] ?? false) === false
    && ($retiredOfficialMission['error'] ?? '') === 'category_retired',
    'OFFICIAL_MISSION is rejected server-side for new incidence registrations');
$directEarlyDeparture = $service->create($actor, 1, 23, 'AUTHORIZED_EARLY_DEPARTURE', '2026-11-19', '2026-11-19', 'Salida directa según M11', null, 'm06-test-direct-early-departure');
$assert(($directEarlyDeparture['ok'] ?? false) === true
    && ($directEarlyDeparture['data']['incidence']['current_status'] ?? '') === 'ACTIVE'
    && ($directEarlyDeparture['data']['incidence']['revisions'][0]['policy_id'] ?? 0) === 1,
    'M11 false rule also permits direct early-departure registration with policy provenance');

$motiveCountBefore = Capsule::table('op_rh_v2_incidencias_maestro')->count();
$nullMotive = $service->create($actor, 1, 23, 'PERMISSION', '2026-11-19', '2026-11-19', null, null, 'm06-null-motive');
$emptyMotive = $service->create($actor, 1, 23, 'PERMISSION', '2026-11-19', '2026-11-19', " \t\n ", null, 'm06-empty-motive');
$invalidUtf8Motive = $service->create($actor, 1, 23, 'PERMISSION', '2026-11-19', '2026-11-19', "\xC3\x28", null, 'm06-invalid-utf8-motive');
$tooLongMotive = $service->create($actor, 1, 23, 'PERMISSION', '2026-11-19', '2026-11-19', str_repeat('a', 2001), null, 'm06-long-motive');
$exactByteMotive = str_repeat('a', 1998) . 'ñ';
$exactByteCreate = $service->create($actor, 1, 23, 'PERMISSION', '2026-11-19', '2026-11-19', $exactByteMotive, null, 'm06-exact-byte-motive');
$exactByteIncidence = is_array($exactByteCreate['data']['incidence'] ?? null) ? $exactByteCreate['data']['incidence'] : [];
$exactByteMasterId = (int) ($exactByteIncidence['id'] ?? 0);
$exactByteReadback = $exactByteMasterId > 0
    ? Capsule::table('op_rh_v2_incidencias_revisiones')->where('id_incidencia_maestro', $exactByteMasterId)->where('revision_numero', 1)->value('motivo')
    : null;
$assert(($nullMotive['error'] ?? '') === 'invalid_request'
    && ($emptyMotive['error'] ?? '') === 'invalid_request'
    && ($invalidUtf8Motive['error'] ?? '') === 'invalid_request'
    && ($tooLongMotive['error'] ?? '') === 'invalid_request'
    && Capsule::table('op_rh_v2_incidencias_maestro')->count() === $motiveCountBefore + 1,
    'AUTH-03 motive contract rejects NULL, blank, invalid UTF-8, and 2001-byte motives before writes');
$assert(($exactByteCreate['ok'] ?? false) === true && strlen((string) $exactByteReadback) === 2000
    && (string) $exactByteReadback === $exactByteMotive,
    'AUTH-03 motive contract accepts and reads back the exact 2000-byte UTF-8 limit without truncation');
if ($exactByteMasterId > 0) {
    Capsule::table('op_rh_v2_incidencias_revisiones')->where('id_incidencia_maestro', $exactByteMasterId)->delete();
    Capsule::table('op_rh_v2_incidencias_maestro')->where('id', $exactByteMasterId)->delete();
}

printf("\nM06_SQL_INCIDENCE_ISOLATED: %d PASS / %d FAIL\n", $passes, $fails);
exit($fails === 0 ? 0 : 1);
