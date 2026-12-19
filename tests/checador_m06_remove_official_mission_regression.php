<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Core\Session;
use App\Models\Operativo\AttendancePolicyVersion;
use App\Models\Usuario;
use App\Services\ChecadorAdministrativeIncidenceSqlService;
use App\Services\ChecadorAttendancePolicyStoreService;
use App\Services\ChecadorDailyReadService;
use App\Services\ChecadorResponsibilityUiService;
use App\Services\ChecadorStationIncidenceResponsibilitySqlService;
use App\Services\ChecadorV2PermissionService;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;

$passes = 0;
$fails = 0;
$assert = static function (bool $condition, string $label) use (&$passes, &$fails): void {
    if ($condition) {
        $passes++;
        echo "PASS {$label}\n";
        return;
    }
    $fails++;
    echo "FAIL {$label}\n";
};

echo "=== CHECADOR-M06-REMOVE-OFFICIAL-COMMISSION Regression ===\n";

// ---------------------------------------------------------------------------
// 1. Canonical active vs historical category constants & backend rejection
// ---------------------------------------------------------------------------
$expectedActive = [
    'VACATION',
    'PERMISSION',
    'DISABILITY',
    'AUTHORIZED_LATENESS',
    'AUTHORIZED_EARLY_DEPARTURE',
];
$assert(
    ChecadorAdministrativeIncidenceSqlService::CREATABLE_CATEGORIES === $expectedActive,
    'CREATABLE_CATEGORIES contains only the 5 active incidence types'
);
$assert(
    in_array('OFFICIAL_MISSION', ChecadorAdministrativeIncidenceSqlService::CATEGORIES, true)
    && in_array('OFFICIAL_MISSION', ChecadorAdministrativeIncidenceSqlService::RETIRED_CATEGORIES, true)
    && !in_array('OFFICIAL_MISSION', ChecadorAdministrativeIncidenceSqlService::CREATABLE_CATEGORIES, true),
    'OFFICIAL_MISSION is retired from creation while retained in CATEGORIES for historical reads'
);
$assert(
    ChecadorDailyReadService::CREATABLE_INCIDENCE_CATEGORIES === $expectedActive
    && in_array('OFFICIAL_MISSION', ChecadorDailyReadService::INCIDENCE_CATEGORIES, true),
    'ChecadorDailyReadService separates creatable (5) and historical (6) incidence categories'
);

$actor = new Usuario();
$actor->id = 77;
$actor->id_puesto = 13;

$dailyReadService = new ChecadorDailyReadService(null, static fn(): string => 'unused-token', 'https://example.invalid/');
$dailyReject = $dailyReadService->createIncidence($actor, [
    'worker_id' => 10,
    'workplace_id' => 1,
    'category' => 'OFFICIAL_MISSION',
    'start_date' => '2026-12-15',
    'end_date' => '2026-12-15',
    'reason' => 'Intento bloqueado',
], 'retired-daily-1');
$assert(
    ($dailyReject['ok'] ?? true) === false && (int) ($dailyReject['error']['status'] ?? 0) === 400,
    'ChecadorDailyReadService::createIncidence rejects OFFICIAL_MISSION before any transport'
);

// ---------------------------------------------------------------------------
// 2. Isolated SQLite test: reject new OFFICIAL_MISSION, preserve historical read
// ---------------------------------------------------------------------------
$capsule = new Capsule();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:'], 'default');
$capsule->setAsGlobal();
$capsule->bootEloquent();
$schema = $capsule->getConnection('default')->getSchemaBuilder();

$schema->create('op_rh_localidades', static function (Blueprint $table): void {
    $table->increments('id');
    $table->string('localidad');
    $table->integer('numlista')->nullable();
});
$schema->create('op_rh_personal', static function (Blueprint $table): void {
    $table->increments('id');
    $table->string('nombre_completo');
    $table->string('no_colaborador')->nullable();
    $table->integer('estado')->default(1);
});
$schema->create('tb_usuarios', static function (Blueprint $table): void {
    $table->increments('id');
    $table->string('nombre');
});
$schema->create('op_rh_v2_attendance_policy_versions', static function (Blueprint $table): void {
    $table->increments('id');
    $table->integer('workplace_id');
    $table->integer('policy_version');
    $table->string('effective_from_local_date');
    $table->string('timezone_id')->default('America/Mexico_City');
    $table->integer('retardo_tolerance_minutes')->default(10);
    $table->integer('possible_absence_threshold_minutes')->nullable();
    $table->integer('incidence_deadline_days')->default(7);
    $table->integer('early_entry_allowed_minutes')->default(5);
    $table->integer('duplicate_punch_window_minutes')->default(5);
    $table->integer('exit_priority_window_minutes')->default(60);
    $table->text('incidence_authorization_rules_json')->nullable();
    $table->integer('actor_portal_user_id')->default(77);
    $table->string('source')->default('PORTAL3_ADMIN');
    $table->string('idempotency_key')->default('k1');
    $table->string('created_at_utc')->default('2026-11-01 00:00:00');
});
$schema->create('op_rh_v2_incidencias_maestro', static function (Blueprint $table): void {
    $table->increments('id');
    $table->string('uuid_incidencia')->unique();
    $table->integer('id_personal');
    $table->integer('id_estacion')->nullable();
    $table->string('tipo_incidencia');
    $table->string('alcance_incidencia')->default('WORKER');
    $table->string('fecha_inicio_local');
    $table->string('fecha_fin_local');
    $table->string('estado_actual');
    $table->integer('revision_actual')->default(1);
    $table->string('creado_at_utc');
    $table->string('actualizado_at_utc');
});
$schema->create('op_rh_personal_localidad_version', static function (Blueprint $table): void {
    $table->increments('id');
    $table->integer('worker_id');
    $table->integer('workplace_id');
    $table->string('valid_from_utc');
    $table->string('valid_to_utc')->nullable();
    $table->string('recorded_at_utc');
    $table->integer('recorded_by')->nullable();
    $table->text('reason')->nullable();
    $table->integer('supersedes_id')->nullable();
});
$schema->create('op_rh_v2_incidencias_revisiones', static function (Blueprint $table): void {
    $table->increments('id');
    $table->integer('id_incidencia_maestro');
    $table->integer('revision_numero');
    $table->string('estado_revision');
    $table->text('motivo')->nullable();
    $table->string('folio_evidencia')->nullable();
    $table->integer('creado_por_usuario_id');
    $table->integer('aprobado_por_usuario_id')->nullable();
    $table->integer('id_politica_m11')->nullable();
    $table->string('creado_at_utc');
});
$schema->create('op_rh_v2_incidencias_aplicaciones', static function (Blueprint $table): void {
    $table->increments('id');
    $table->integer('id_incidencia_revision');
    $table->integer('id_jornada_programada')->nullable();
    $table->string('fecha_jornada_local')->nullable();
    $table->string('estado_aplicacion')->default('APPLIED');
});

Capsule::table('op_rh_localidades')->insert(['id' => 1, 'localidad' => 'Interlomas', 'numlista' => 1]);
Capsule::table('op_rh_personal')->insert(['id' => 23, 'nombre_completo' => 'María López', 'no_colaborador' => '1045', 'estado' => 1]);
Capsule::table('op_rh_personal_localidad_version')->insert([
    'worker_id' => 23,
    'workplace_id' => 1,
    'valid_from_utc' => '2025-01-01 00:00:00',
    'valid_to_utc' => null,
    'recorded_at_utc' => '2025-01-01 00:00:00',
    'recorded_by' => 77,
    'reason' => 'Adscripción de prueba',
    'supersedes_id' => null,
]);
Capsule::table('tb_usuarios')->insert(['id' => 77, 'nombre' => 'Director Prueba']);

$historicalSixRules = [
    'AUTHORIZED_LATENESS' => false,
    'AUTHORIZED_EARLY_DEPARTURE' => false,
    'VACATION' => true,
    'PERMISSION' => true,
    'DISABILITY' => true,
    'OFFICIAL_MISSION' => true,
];
$activeFiveRules = [
    'AUTHORIZED_LATENESS' => false,
    'AUTHORIZED_EARLY_DEPARTURE' => false,
    'VACATION' => true,
    'PERMISSION' => true,
    'DISABILITY' => true,
];
Capsule::table('op_rh_v2_attendance_policy_versions')->insert([
    [
        'id' => 1,
        'workplace_id' => 1,
        'policy_version' => 1,
        'effective_from_local_date' => '2026-11-01',
        'incidence_authorization_rules_json' => json_encode($historicalSixRules, JSON_THROW_ON_ERROR),
        'idempotency_key' => 'pol-v1',
    ],
    [
        'id' => 2,
        'workplace_id' => 1,
        'policy_version' => 2,
        'effective_from_local_date' => '2026-12-01',
        'incidence_authorization_rules_json' => json_encode($activeFiveRules, JSON_THROW_ON_ERROR),
        'idempotency_key' => 'pol-v2',
    ],
]);

// Seed one pre-existing historical OFFICIAL_MISSION record (untouched in DB)
$histUuid = '98d64f66-bf8b-5d7b-94d8-49d6f82a73f1';
$histMasterId = Capsule::table('op_rh_v2_incidencias_maestro')->insertGetId([
    'uuid_incidencia' => $histUuid,
    'id_personal' => 23,
    'id_estacion' => 1,
    'tipo_incidencia' => 'OFFICIAL_MISSION',
    'alcance_incidencia' => 'WORKER',
    'fecha_inicio_local' => '2026-11-10',
    'fecha_fin_local' => '2026-11-10',
    'estado_actual' => 'ACTIVE',
    'revision_actual' => 1,
    'creado_at_utc' => '2026-11-10 15:00:00',
    'actualizado_at_utc' => '2026-11-10 15:00:00',
]);
Capsule::table('op_rh_v2_incidencias_revisiones')->insert([
    'id_incidencia_maestro' => $histMasterId,
    'revision_numero' => 1,
    'estado_revision' => 'ACTIVE',
    'motivo' => 'Comisión histórica de noviembre',
    'folio_evidencia' => 'OF-HIST-001',
    'creado_por_usuario_id' => 77,
    'aprobado_por_usuario_id' => 77,
    'id_politica_m11' => 1,
    'creado_at_utc' => '2026-11-10 15:00:00',
]);

$clock = static fn(): DateTimeImmutable => new DateTimeImmutable('2026-12-15 18:00:00', new DateTimeZone('UTC'));
$m06Service = new ChecadorAdministrativeIncidenceSqlService(
    authorizeRead: static fn(Usuario $u, int $w): bool => true,
    authorizeCreate: static fn(Usuario $u, int $w): bool => true,
    authorizeRevision: static fn(Usuario $u, int $w): bool => true,
    authorizeLifecycle: static fn(Usuario $u, int $w, string $a): bool => true,
    workerCoversPeriod: static fn(int $worker, int $wp, string $s, string $e, string $tz): bool => true,
    readPolicy: static fn(int $wp, string $date): array => [
        'ok' => true,
        'data' => [
            'status' => 'VERSIONED',
            'timezone_id' => 'America/Mexico_City',
            'policy' => [
                'id' => 2,
                'incidence_deadline_days' => 7,
                'incidence_authorization_rules' => $activeFiveRules,
            ],
        ],
    ],
    schemaPreflight: static fn(): bool => true,
    clock: $clock,
    writerGate: static fn(): bool => true
);

// 2a. Reject new OFFICIAL_MISSION registration
$countBefore = Capsule::table('op_rh_v2_incidencias_maestro')->count();
$blockedCreate = $m06Service->create($actor, 1, 23, 'OFFICIAL_MISSION', '2026-12-15', '2026-12-15', 'Nueva comisión bloqueada', null, 'ret-create-1');
$assert(
    ($blockedCreate['ok'] ?? true) === false
    && ($blockedCreate['error'] ?? '') === 'category_retired'
    && Capsule::table('op_rh_v2_incidencias_maestro')->count() === $countBefore,
    'ChecadorAdministrativeIncidenceSqlService::create blocks OFFICIAL_MISSION with category_retired and zero DB writes'
);

// 2b. Creating an active incidence under a new 5-key policy succeeds!
$activeCreate = $m06Service->create($actor, 1, 23, 'PERMISSION', '2026-12-15', '2026-12-15', 'Permiso con política de 5 tipos', null, 'active-create-5keys');
$assert(
    ($activeCreate['ok'] ?? false) === true
    && ($activeCreate['data']['incidence']['category'] ?? '') === 'PERMISSION',
    'New active incidence (PERMISSION) succeeds against a 5-key M11 policy'
);

// 2c. Historical OFFICIAL_MISSION remains fully readable via list, filter, search & detail
$assert(
    $m06Service->hasHistoricalCategory(1, 'OFFICIAL_MISSION') === true
    && $m06Service->hasHistoricalCategory(999, 'OFFICIAL_MISSION') === false,
    'hasHistoricalCategory detects historical OFFICIAL_MISSION rows accurately by locality'
);
$histList = $m06Service->listForWorkplace($actor, 1, ['category' => 'OFFICIAL_MISSION']);
$assert(
    ($histList['ok'] ?? false) === true
    && count($histList['data']['items'] ?? []) === 1
    && ($histList['data']['items'][0]['uuid_incidencia'] ?? '') === $histUuid,
    'Historical OFFICIAL_MISSION record remains queryable via listForWorkplace() and category filter'
);
$histSearch = $m06Service->listForWorkplace($actor, 1, ['search' => 'Comisión oficial']);
$assert(
    ($histSearch['ok'] ?? false) === true
    && count($histSearch['data']['items'] ?? []) === 1
    && ($histSearch['data']['items'][0]['uuid_incidencia'] ?? '') === $histUuid,
    'Global search for "Comisión oficial" finds historical OFFICIAL_MISSION record'
);
$histDetail = $m06Service->detail($actor, 1, $histUuid);
$histInc = $histDetail['data']['incidence'] ?? $histDetail['data'] ?? [];
$assert(
    ($histDetail['ok'] ?? false) === true
    && ($histInc['category'] ?? '') === 'OFFICIAL_MISSION'
    && ($histInc['revisions'][0]['evidence_reference'] ?? '') === 'OF-HIST-001',
    'Historical OFFICIAL_MISSION detail and evidence traceability remain intact'
);

// ---------------------------------------------------------------------------
// 3. M11 AttendancePolicyVersion & ChecadorAttendancePolicyStoreService
// ---------------------------------------------------------------------------
$v1 = AttendancePolicyVersion::query()->find(1);
$v2 = AttendancePolicyVersion::query()->find(2);
$assert(
    $v1 !== null && ($v1->toPolicyArray()['incidence_authorization_rules'] ?? null) === $historicalSixRules,
    'AttendancePolicyVersion decodes historical 6-key policy rules (preserving OFFICIAL_MISSION)'
);
$assert(
    $v2 !== null && ($v2->toPolicyArray()['incidence_authorization_rules'] ?? null) === $activeFiveRules,
    'AttendancePolicyVersion decodes new 5-key active policy rules (without OFFICIAL_MISSION)'
);

$malformedModel = new AttendancePolicyVersion();
$malformedModel->incidence_authorization_rules_json = json_encode(['VACATION' => true], JSON_THROW_ON_ERROR);
$assert(
    $malformedModel->toPolicyArray()['incidence_authorization_rules'] === null,
    'AttendancePolicyVersion still fails closed on incomplete rule maps'
);

$validRulesMethod = new ReflectionMethod(ChecadorAttendancePolicyStoreService::class, 'validRules');
$validRulesMethod->setAccessible(true);
$assert(
    $validRulesMethod->invoke(null, $activeFiveRules) === true,
    'ChecadorAttendancePolicyStoreService::validRules accepts 5 active rules'
);
$assert(
    $validRulesMethod->invoke(null, $historicalSixRules) === false,
    'ChecadorAttendancePolicyStoreService::validRules rejects OFFICIAL_MISSION on new writes'
);

// ---------------------------------------------------------------------------
// 4. Responsabilidades administrativas (AUTH-02 / AUTH-04)
// ---------------------------------------------------------------------------
$assert(
    ChecadorStationIncidenceResponsibilitySqlService::ACTIVE_TYPES === $expectedActive
    && in_array('OFFICIAL_MISSION', ChecadorStationIncidenceResponsibilitySqlService::TYPES, true),
    'ChecadorStationIncidenceResponsibilitySqlService separates ACTIVE_TYPES (5) and historical TYPES (6)'
);

$sqlRespSvc = new ChecadorStationIncidenceResponsibilitySqlService();
$normMethod = new ReflectionMethod($sqlRespSvc, 'normalizeRules');
$normMethod->setAccessible(true);
$baseGeneralRules = [
    ['action' => 'CREATE', 'incidence_type' => '*', 'mode' => 'POSITION', 'position_ids' => [6], 'user_ids' => []],
    ['action' => 'REVISE', 'incidence_type' => '*', 'mode' => 'POSITION', 'position_ids' => [6], 'user_ids' => []],
    ['action' => 'APPROVE', 'incidence_type' => '*', 'mode' => 'POSITION', 'position_ids' => [13], 'user_ids' => []],
    ['action' => 'REJECT', 'incidence_type' => '*', 'mode' => 'POSITION', 'position_ids' => [13], 'user_ids' => []],
    ['action' => 'REVOKE', 'incidence_type' => '*', 'mode' => 'POSITION', 'position_ids' => [13], 'user_ids' => []],
];
$rejectedInSqlNorm = false;
try {
    $normMethod->invoke($sqlRespSvc, array_merge($baseGeneralRules, [[
        'action' => 'CREATE', 'incidence_type' => 'OFFICIAL_MISSION', 'mode' => 'POSITION', 'position_ids' => [6], 'user_ids' => [],
    ]]));
} catch (DomainException $e) {
    $rejectedInSqlNorm = $e->getMessage() === 'invalid_rules';
}
$assert($rejectedInSqlNorm, 'ChecadorStationIncidenceResponsibilitySqlService::normalizeRules blocks OFFICIAL_MISSION on new publications');

$uiTypeKeys = array_column(ChecadorResponsibilityUiService::incidenceTypeList(), 'key');
$assert(
    $uiTypeKeys === $expectedActive && !in_array('OFFICIAL_MISSION', $uiTypeKeys, true),
    'ChecadorResponsibilityUiService::incidenceTypeList exposes only the 5 active types'
);

$now = new DateTimeImmutable('2026-12-15 18:00:00', new DateTimeZone('UTC'));
$uiService = new ChecadorResponsibilityUiService(
    null,
    null,
    static fn(): DateTimeImmutable => $now,
    static fn(): string => 'America/Mexico_City',
    static fn(): array => ['ok' => true, 'data' => ['policy' => ['policy_version' => 2, 'effective_from_local_date' => '2026-12-01', 'incidence_authorization_rules' => $activeFiveRules]]],
    static fn(int $u, int $p, string $perm): array => ['allowed' => true, 'validity_supported' => true, 'reason' => 'allowed'],
    static fn(int $u, int $w): array => ['allowed' => true, 'workplace_id' => $w, 'workplaces' => [['id' => $w]]],
    static fn(): array => [['id' => 6, 'name' => 'Encargado'], ['id' => 13, 'name' => 'Dirección']],
    static fn(): array => [['id' => 77, 'name' => 'Director Prueba', 'position_id' => 13, 'position_name' => 'Dirección']],
    static fn(): array => [],
    static fn(): array => [
        'status' => 'EFFECTIVE',
        'version_id' => 10,
        'version' => 1,
        'effective_from_utc' => '2026-11-01 00:00:00.000000',
        'effective_until_utc' => null,
        'rules' => array_merge($baseGeneralRules, [[
            'action' => 'CREATE', 'incidence_type' => 'OFFICIAL_MISSION', 'mode' => 'POSITION', 'position_ids' => [6], 'user_ids' => [],
        ]]),
    ],
    static fn(): array => ['status' => 'OK', 'items' => []],
    static fn(): array => ['ok' => true]
);
$draftValidation = $uiService->buildReviewPreview(
    $actor,
    1,
    array_merge($baseGeneralRules, [[
        'action' => 'CREATE', 'incidence_type' => 'OFFICIAL_MISSION', 'mode' => 'POSITION', 'position_ids' => [6], 'user_ids' => [],
    ]]),
    '2026-12-16T08:00',
    null,
    'Intento con tipo retirado',
    1,
    [['id' => 1, 'nombre' => 'Interlomas']]
);
$draftBlockers = implode(' | ', $draftValidation['blockers'] ?? []);
$assert(
    ($draftValidation['can_publish'] ?? true) === false && str_contains($draftBlockers, 'Comisión oficial'),
    'ChecadorResponsibilityUiService::buildReviewPreview blocks OFFICIAL_MISSION with explicit Spanish blocker'
);
$ws = $uiService->loadWorkspace($actor, 1, [['id' => 1, 'nombre' => 'Interlomas']]);
$historicalRuleVisible = false;
foreach (($ws['actions'][0]['specific_rules'] ?? []) as $spec) {
    if (($spec['incidence_type'] ?? '') === 'OFFICIAL_MISSION' && ($spec['incidence_type_label'] ?? '') === 'Comisión oficial') {
        $historicalRuleVisible = true;
    }
}
$assert($historicalRuleVisible, 'Historical responsibility version with OFFICIAL_MISSION still renders with label "Comisión oficial"');

// ---------------------------------------------------------------------------
// 5. Portal3 Views & Controller verification (UX-02 preserved, forms clean)
// ---------------------------------------------------------------------------
$incidencesView = file_get_contents(__DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/workspace-incidences.php') ?: '';
$configView = file_get_contents(__DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/configuration.php') ?: '';
$controllerSrc = file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php') ?: '';
$policyStoreSrc = file_get_contents(__DIR__ . '/../app/Services/ChecadorAttendancePolicyStoreService.php') ?: '';

$assert(
    str_contains($incidencesView, 'foreach ($createCategories as $code => $label)')
    && str_contains($incidencesView, "array_diff_key(\$categories, ['OFFICIAL_MISSION' => true])")
    && !str_contains($incidencesView, '<style'),
    'workspace-incidences.php excludes OFFICIAL_MISSION from create modal while preserving UX-02 markup'
);
$assert(
    str_contains($controllerSrc, 'ChecadorAdministrativeIncidenceSqlService::RETIRED_CATEGORIES')
    && str_contains($controllerSrc, 'ChecadorAdministrativeIncidenceSqlService::CREATABLE_CATEGORIES')
    && str_contains($controllerSrc, "'incidenceCreateCategories' => \$incidenceCreateCategories")
    && str_contains($controllerSrc, 'normalizeSubmittedRules($rulesRaw)')
    && str_contains($policyStoreSrc, 'self::ACTIVE_RULE_TYPES')
    && str_contains($policyStoreSrc, 'private static function validRules(array $rules)'),
    'ChecadorController uses the canonical five-rule validator, blocks retired policy values, and separates create/filter catalogs'
);
// Verify editor modal in configuration.php omits OFFICIAL_MISSION while historical display table supports it conditionally
preg_match('/\$ruleLabelsForEditor\s*=\s*\[(.*?)\];/s', $configView, $editorMatch);
$assert(
    isset($editorMatch[1]) && !str_contains($editorMatch[1], 'OFFICIAL_MISSION'),
    'configuration.php attendance policy editor modal excludes OFFICIAL_MISSION'
);
$assert(
    str_contains($configView, "Comisión oficial (histórico)")
    && !preg_match('/\$initialApprovedIncidenceRules\s*=\s*\[[^\]]*OFFICIAL_MISSION/s', $configView),
    'configuration.php omits OFFICIAL_MISSION from default rules and shows it read-only only for historical policies'
);

// Historical read-only formatters preserved
$assert(
    str_contains(file_get_contents(__DIR__ . '/../public/assets/js/departamento-operativo/2-recursos-humanos/checador.incidences.datatable.init.js') ?: '', 'OFFICIAL_MISSION')
    && str_contains(file_get_contents(__DIR__ . '/../app/Services/ChecadorAuditSqlReadService.php') ?: '', 'OFFICIAL_MISSION')
    && str_contains(file_get_contents(__DIR__ . '/../app/Services/ChecadorIntegralReportSqlReadService.php') ?: '', 'OFFICIAL_MISSION')
    && str_contains(file_get_contents(__DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/daily-attendance.php') ?: '', 'OFFICIAL_MISSION')
    && str_contains(file_get_contents(__DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/payroll-comparison.php') ?: '', 'OFFICIAL_MISSION'),
    'Historical read-only display formatters in JS, audit, reports, daily attendance, and payroll preserve OFFICIAL_MISSION'
);

// ---------------------------------------------------------------------------
// 6. API backend enforcement & historical policy compatibility
// ---------------------------------------------------------------------------
$apiBase = '/home/silvinol/Proyectos/portal-api-v.1.0.1';
$apiIncCtrl = file_get_contents($apiBase . '/modelo/v2/AdministrativeIncidenceV2Controller.php') ?: '';
$apiPolicyCtrl = file_get_contents($apiBase . '/modelo/v2/AttendancePolicyV2Controller.php') ?: '';
$apiEvalSvc = file_get_contents($apiBase . '/modelo/v2/journey/AdministrativeEvaluationService.php') ?: '';
$apiJourneyRead = file_get_contents($apiBase . '/modelo/v2/journey/PersistedJourneyReadV2Controller.php') ?: '';

$assert(
    str_contains($apiIncCtrl, "if (\$category === 'OFFICIAL_MISSION')")
    && str_contains($apiIncCtrl, "'RETIRED_INCIDENCE_CATEGORY'")
    && str_contains($apiIncCtrl, "\$validCategories = ['VACATION', 'PERMISSION', 'DISABILITY', 'AUTHORIZED_LATENESS', 'AUTHORIZED_EARLY_DEPARTURE', 'PUNCH_ATTENDANCE'];"),
    'API AdministrativeIncidenceV2Controller blocks new OFFICIAL_MISSION registrations with RETIRED_INCIDENCE_CATEGORY'
);

require_once $apiBase . '/modelo/v2/AttendancePolicyV2Controller.php';
$apiPolicyReflect = new ReflectionClass('AttendancePolicyV2Controller');
$apiNorm = $apiPolicyReflect->getMethod('normalizeIncidenceAuthorizationRules');
$apiNorm->setAccessible(true);
$apiDecode = $apiPolicyReflect->getMethod('decodeIncidenceAuthorizationRules');
$apiDecode->setAccessible(true);
$apiPolicyInstance = $apiPolicyReflect->newInstanceWithoutConstructor();

$apiFiveInput = [
    ['type' => 'AUTHORIZED_LATENESS', 'requires_direction_approval' => false],
    ['type' => 'AUTHORIZED_EARLY_DEPARTURE', 'requires_direction_approval' => false],
    ['type' => 'VACATION', 'requires_direction_approval' => true],
    ['type' => 'PERMISSION', 'requires_direction_approval' => true],
    ['type' => 'DISABILITY', 'requires_direction_approval' => true],
];
$apiSixInput = array_merge($apiFiveInput, [['type' => 'OFFICIAL_MISSION', 'requires_direction_approval' => true]]);
$assert(
    $apiNorm->invoke(null, $apiFiveInput) === $activeFiveRules
    && $apiNorm->invoke(null, $apiSixInput) === null,
    'API AttendancePolicyV2Controller::normalizeIncidenceAuthorizationRules accepts 5 active rules and rejects OFFICIAL_MISSION'
);
$assert(
    $apiDecode->invoke($apiPolicyInstance, json_encode($activeFiveRules, JSON_THROW_ON_ERROR)) === $activeFiveRules
    && $apiDecode->invoke($apiPolicyInstance, json_encode($historicalSixRules, JSON_THROW_ON_ERROR)) === $historicalSixRules,
    'API AttendancePolicyV2Controller::decodeIncidenceAuthorizationRules decodes both new 5-key and historical 6-key policies'
);
$assert(
    str_contains($apiEvalSvc, 'OFFICIAL_MISSION_APPLIED')
    && str_contains($apiEvalSvc, '$activeRuleTypes')
    && str_contains($apiJourneyRead, 'OFFICIAL_MISSION')
    && str_contains($apiJourneyRead, '$activeRuleTypes'),
    'API AdministrativeEvaluationService & PersistedJourneyReadV2Controller support both 5-key active and 6-key historical policies while keeping OFFICIAL_MISSION history'
);

printf("CHECADOR_M06_REMOVE_OFFICIAL_MISSION: %d PASS / %d FAIL\n", $passes, $fails);
exit($fails === 0 ? 0 : 1);
