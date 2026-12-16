<?php

declare(strict_types=1);

use App\Models\Usuario;
use App\Services\ChecadorStationIncidenceResponsibilitySqlService;
use App\Services\ChecadorV2PermissionService;
use Illuminate\Database\Capsule\Manager as Capsule;

require __DIR__ . '/../vendor/autoload.php';

final class Auth02BIsolatedPublicationHarness extends ChecadorStationIncidenceResponsibilitySqlService
{
    public function publishForTest(Usuario $actor, int $locality, array $rules, string $at, string $key, string $reason, int $version, ?string $until = null): array
    {
        return parent::publishVersion($actor, $locality, $rules, $at, $key, $reason, $version, $until);
    }
}

if (getenv('CHECADOR_AUTH02B_ISOLATED_MARIADB') !== '1'
    || getenv('DB_DATABASE') !== 'auth02b_upgrade') {
    fwrite(STDERR, "AUTH-02B tests require the disposable auth02b_upgrade database runner.\n");
    exit(2);
}

$capsule = new Capsule();
$capsule->addConnection([
    'driver' => 'mysql', 'host' => getenv('DB_HOST') ?: '127.0.0.1',
    'port' => getenv('DB_PORT') ?: '3306', 'database' => 'auth02b_upgrade',
    'username' => getenv('DB_USERNAME') ?: 'root', 'password' => getenv('DB_PASSWORD') ?: '',
    'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '',
]);
$capsule->setAsGlobal();
$capsule->bootEloquent();

$passed = 0;
$failed = 0;
$assert = static function (bool $condition, string $id, string $description) use (&$passed, &$failed): void {
    if ($condition) {
        $passed++;
        echo "$id PASS — $description\n";
        return;
    }
    $failed++;
    fwrite(STDERR, "$id FAIL — $description\n");
};
$expectError = static function (callable $operation, string $expectedCode, string $id, string $description) use (&$passed, &$failed, $assert): void {
    try {
        $result = $operation();
        $matched = is_array($result) && ($result['error'] ?? '') === $expectedCode;
    } catch (Throwable $exception) {
        $matched = str_contains(strtolower($exception->getMessage()), strtolower($expectedCode));
    }
    $assert($matched, $id, $description);
};

$db = Capsule::connection();
$versionTables = [
    'op_rh_v2_m06_responsibility_versions', 'op_rh_v2_m06_responsibility_workplace_control',
    'op_rh_v2_m06_responsibility_rules', 'op_rh_v2_m06_responsibility_rule_positions',
    'op_rh_v2_m06_responsibility_rule_users', 'op_rh_v2_m06_responsibility_publication_evidence',
    'op_rh_v2_m06_authorization_evidence', 'op_rh_v2_m06_authorization_evidence_revisions',
];
$tableCheck = true;
foreach ($versionTables as $table) $tableCheck = $tableCheck && Capsule::schema()->hasTable($table);
$assert($tableCheck
    && Capsule::schema()->hasColumn('op_rh_v2_incidencias_revisiones', 'id_m06_responsibility_version')
    && Capsule::schema()->hasColumn('op_rh_v2_incidencias_revisiones', 'modalidad_autorizacion_m06')
    && Capsule::schema()->hasColumn('op_rh_v2_incidencias_revisiones', 'id_m06_authorization_evidence'),
    'B01', 'the additive responsibility and provenance schema is installed');

$historical = $db->table('op_rh_v2_incidencias_revisiones')->where('id', 1)->first();
$assert($historical !== null && $historical->id_m06_responsibility_version === null
    && $historical->modalidad_autorizacion_m06 === null && $historical->id_m06_authorization_evidence === null,
    'B02', 'upgrade preserves the pre-migration revision with nullable provenance');
$assert($historical !== null && (int) $historical->id_incidencia_maestro === 1
    && (string) $historical->estado_revision === 'PENDING_APPROVAL',
    'B03', 'historical incidence revision identity and state remain unchanged');

$targetTypes = Capsule::select("SELECT TABLE_NAME, COLUMN_TYPE FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA=DATABASE() AND COLUMN_NAME='id'
      AND TABLE_NAME IN ('tb_usuarios','op_rh_puestos','op_rh_localidades')");
$targetTypeMap = [];
foreach ($targetTypes as $targetType) $targetTypeMap[(string) $targetType->TABLE_NAME] = strtolower((string) $targetType->COLUMN_TYPE);
$assert(($targetTypeMap['tb_usuarios'] ?? '') === 'int(11)'
    && ($targetTypeMap['op_rh_puestos'] ?? '') === 'int(11)'
    && ($targetTypeMap['op_rh_localidades'] ?? '') === 'int(11)',
    'B04a', 'institutional signed INT foreign-key targets remain compatible');
$fkRejected = false;
try {
    $db->table('op_rh_v2_m06_responsibility_rule_users')->insert(['id_rule' => 99999, 'id_usuario' => 99999]);
} catch (Throwable) {
    $fkRejected = true;
}
$assert($fkRejected, 'B04', 'foreign keys reject nonexistent rule and account references');

$actor = new Usuario();
$actor->id = 1;
$authFixture = static fn(int $actorId, int $workplaceId): array => [
    'allowed' => in_array($actorId, [1, 5], true) && in_array($workplaceId, [1, 3, 4], true),
    'position_id' => 9,
    'grant_id' => 1,
    'principal_type' => 'POSITION',
    'principal_id' => 9,
    'grant_snapshot' => ['grant_id' => 1, 'permission_key' => 'checador.incidencias.configurar', 'checked' => true],
    'scope_snapshot' => ['locality_id' => $workplaceId, 'checked' => true],
];
$service = new Auth02BIsolatedPublicationHarness($authFixture);
$generalRules = static function (): array {
    return [
        ['action' => 'CREATE', 'mode' => 'POSITION', 'position_ids' => [6], 'user_ids' => []],
        ['action' => 'REVISE', 'mode' => 'USER', 'position_ids' => [], 'user_ids' => [2]],
        ['action' => 'APPROVE', 'mode' => 'POSITION_AND_USER', 'position_ids' => [6, 7], 'user_ids' => [2, 3]],
        ['action' => 'REJECT', 'mode' => 'POSITION', 'position_ids' => [7], 'user_ids' => []],
        ['action' => 'REVOKE', 'mode' => 'USER', 'position_ids' => [], 'user_ids' => [3]],
    ];
};
$publish = static function (int $version, string $at, string $key, array $rules, string $reason = 'synthetic publication', int $actorId = 1, int $locality = 1, ?string $until = null) use ($service): array {
    $user = new Usuario();
    $user->id = $actorId;
    return $service->publishForTest($user, $locality, $rules, $at, $key, $reason, $version, $until);
};

$configCountBefore = (int) $db->table('op_rh_v2_permission_grants')->count();
$incompleteTriggerRejected = false;
try {
    $db->transaction(static function () use ($db): void {
        $now = '2026-12-11 00:00:00.000000';
        $db->table('op_rh_v2_m06_responsibility_workplace_control')->insert([
            'id_localidad' => 2, 'ultima_version_numero' => 0, 'ultima_version_id' => null,
            'creado_at_utc' => $now, 'actualizado_at_utc' => $now,
        ]);
        $versionId = (int) $db->table('op_rh_v2_m06_responsibility_versions')->insertGetId([
            'id_localidad' => 2, 'version_numero' => 1, 'id_version_anterior' => null,
            'efectiva_desde_utc' => '2027-01-01 00:00:00.000000', 'creado_por_usuario_id' => 1,
            'publicado_por_usuario_id' => null, 'motivo' => 'incomplete trigger fixture',
            'idempotency_key_hash' => hash('sha256', 'incomplete-trigger'),
            'payload_sha256' => hash('sha256', 'incomplete-payload'), 'estado' => 'DRAFT',
            'creado_at_utc' => $now, 'publicado_at_utc' => null,
        ]);
        $db->table('op_rh_v2_m06_responsibility_rules')->insert([
            'id_version' => $versionId, 'accion' => 'CREATE', 'tipo_incidencia' => '*', 'modalidad' => 'POSITION',
        ]);
        $db->table('op_rh_v2_m06_responsibility_versions')->where('id', $versionId)->update([
            'estado' => 'PUBLISHED', 'publicado_por_usuario_id' => 1, 'publicado_at_utc' => $now,
        ]);
    });
} catch (Throwable $exception) {
    $incompleteTriggerRejected = str_contains(strtolower($exception->getMessage()), 'all five general rules');
}
$assert($incompleteTriggerRejected
    && (int) $db->table('op_rh_v2_m06_responsibility_workplace_control')->where('id_localidad', 2)->count() === 0
    && (int) $db->table('op_rh_v2_m06_responsibility_versions')->where('id_localidad', 2)->count() === 0,
    'B05', 'database trigger rejects incomplete initial publication and transaction leaves no partial rows');
$incomplete = $generalRules();
array_pop($incomplete);
$expectError(static fn() => $publish(0, '2027-01-01T00:00:00Z', 'bad-incomplete', $incomplete), 'initial_configuration_incomplete',
    'B05a', 'service rejects an initial configuration missing one general action');
$general = $generalRules();
$specific = $general;
$specific[] = ['action' => 'CREATE', 'incidence_type' => 'VACATION', 'mode' => 'USER', 'position_ids' => [], 'user_ids' => [3]];
$v1 = $publish(0, '2027-01-01T00:00:00Z', 'v1-initial', $general);
$assert(($v1['ok'] ?? false) && ($v1['version'] ?? 0) === 1, 'B06', 'all five general action rules publish atomically');

$positionSelections = (int) $db->table('op_rh_v2_m06_responsibility_rules as r')
    ->join('op_rh_v2_m06_responsibility_rule_positions as p', 'p.id_rule', '=', 'r.id')
    ->where('r.id_version', (int) $v1['version_id'])->count();
$assert($positionSelections === 4, 'B07', 'multiple selected positions persist with OR set semantics');
$userSelections = (int) $db->table('op_rh_v2_m06_responsibility_rules as r')
    ->join('op_rh_v2_m06_responsibility_rule_users as u', 'u.id_rule', '=', 'r.id')
    ->where('r.id_version', (int) $v1['version_id'])->count();
$assert($userSelections === 4, 'B08', 'multiple selected users persist with OR set semantics');

$duplicateRules = $generalRules();
$duplicateRules[] = $duplicateRules[0];
$expectError(static fn() => $publish(1, '2027-02-01T00:00:00Z', 'duplicate-rule', $duplicateRules), 'duplicate_rule',
    'B10a', 'duplicate action and type rows are rejected');
$badSelection = $generalRules();
$badSelection[0]['position_ids'] = [6, 6];
$expectError(static fn() => $publish(1, '2027-02-01T00:00:00Z', 'duplicate-select', $badSelection), 'invalid_selections',
    'B10', 'duplicate selected positions are rejected before persistence');
$badReference = $generalRules();
$badReference[0]['position_ids'] = [99999];
$expectError(static fn() => $publish(1, '2027-02-01T00:00:00Z', 'missing-position', $badReference), 'invalid_selections',
    'B09', 'a nonexistent institutional position cannot be selected');
$badUser = $generalRules();
$badUser[1]['user_ids'] = [4];
$expectError(static fn() => $publish(1, '2027-02-01T00:00:00Z', 'inactive-user', $badUser), 'invalid_selections',
    'B09a', 'an inactive user cannot be selected as an effective responsibility');
$duplicateGeneral = $generalRules();
$duplicateGeneral[] = ['action' => 'CREATE', 'incidence_type' => '*', 'mode' => 'POSITION', 'position_ids' => [7], 'user_ids' => []];
$expectError(static fn() => $publish(1, '2027-02-01T00:00:00Z', 'duplicate-general', $duplicateGeneral), 'duplicate_rule',
    'B11', 'a duplicate general rule is rejected before SQL');

$beforeStart = $service->readEffectiveConfiguration(1, new DateTimeImmutable('2026-12-31T23:59:59.999999Z'));
$atStart = $service->readEffectiveConfiguration(1, new DateTimeImmutable('2027-01-01T00:00:00.000000Z'));
$assert(($beforeStart['status'] ?? '') === 'FUTURE_ONLY'
    && ($atStart['status'] ?? '') === 'EFFECTIVE' && ($atStart['version'] ?? 0) === 1,
    'B12', 'future configuration begins exactly at its inclusive UTC boundary');

$v2 = $publish(1, '2027-02-01T00:00:00Z', 'v2-specific', $specific, 'specific override');
$assert(($v2['ok'] ?? false) && ($v2['version'] ?? 0) === 2, 'B13', 'specific configuration version publishes after its predecessor');
$specificBefore = $service->selectEffectiveRule(1, new DateTimeImmutable('2027-01-31T23:59:59.999999Z'), 'CREATE', 'VACATION');
$specificAt = $service->selectEffectiveRule(1, new DateTimeImmutable('2027-02-01T00:00:00.000000Z'), 'CREATE', 'VACATION');
$assert(($specificBefore['status'] ?? '') === 'GENERAL'
    && ($specificAt['status'] ?? '') === 'SPECIFIC'
    && ($specificAt['rule']['user_ids'] ?? []) === [3],
    'B06a', 'the type-specific rule takes precedence at the exact version boundary');
$assert(($specificBefore['effective_until_utc'] ?? '') === '2027-02-01 00:00:00.000000'
    && ($specificAt['effective_from_utc'] ?? '') === '2027-02-01 00:00:00.000000',
    'B18', 'UTC version intervals are inclusive at start and exclusive at successor');

$v3 = $publish(2, '2027-03-01T00:00:00Z', 'v3-general-transition', $general, 'explicit return to general');
$afterSpecific = $service->selectEffectiveRule(1, new DateTimeImmutable('2027-03-01T00:00:00.000000Z'), 'CREATE', 'VACATION');
$assert(($v3['ok'] ?? false) && ($afterSpecific['status'] ?? '') === 'GENERAL',
    'B06b', 'a successor without a specific rule explicitly transitions to general');

$history = $service->history(1);
$assert(($history['items'][0]['effective_until_utc'] ?? '') === '2027-02-01 00:00:00.000000'
    && ($history['items'][0]['status'] ?? '') === 'SUPERSEDED',
    'B15', 'prior version end is derived exclusively from the next version start');
$assert(($history['items'][1]['effective_until_utc'] ?? '') === '2027-03-01 00:00:00.000000'
    && ($history['items'][1]['status'] ?? '') === 'SUPERSEDED',
    'B13a', 'the specific snapshot expires at the successor boundary without changing its row');

$bounded = $publish(0, '2027-04-01T00:00:00Z', 'bounded-version', $specific,
    'explicitly bounded synthetic version', 1, 4, '2027-05-01T00:00:00Z');
$beforeExpiry = $service->readEffectiveConfiguration(4, new DateTimeImmutable('2027-04-30T23:59:59.999999Z'));
$atExpiry = $service->readEffectiveConfiguration(4, new DateTimeImmutable('2027-05-01T00:00:00.000000Z'));
$selectedAtExpiry = $service->selectEffectiveRule(4, new DateTimeImmutable('2027-05-01T00:00:00.000000Z'), 'CREATE', 'VACATION');
$assert(($bounded['ok'] ?? false) && ($beforeExpiry['status'] ?? '') === 'EFFECTIVE'
    && ($beforeExpiry['declared_until_utc'] ?? '') === '2027-05-01 00:00:00.000000'
    && ($atExpiry['status'] ?? '') === 'EXPIRED'
    && ($selectedAtExpiry['status'] ?? '') === 'EXPIRED',
    'B13', 'explicit expiration is end-exclusive and expired configuration never falls back');
$overlapBeforeExplicitEnd = $publish(1, '2027-04-30T23:59:59Z', 'bounded-overlap', $general,
    'overlap before explicit end', 1, 4);
$assert(($overlapBeforeExplicitEnd['error'] ?? '') === 'effective_date_overlap',
    'B14', 'a successor cannot begin before its predecessor explicit end');
$successorAtEnd = $publish(1, '2027-05-01T00:00:00Z', 'bounded-successor', $general,
    'successor begins at exclusive end', 1, 4);
$atSuccessorBoundary = $service->readEffectiveConfiguration(4, new DateTimeImmutable('2027-05-01T00:00:00.000000Z'));
$assert(($successorAtEnd['ok'] ?? false) && ($atSuccessorBoundary['status'] ?? '') === 'EFFECTIVE'
    && ($atSuccessorBoundary['version'] ?? 0) === 2,
    'B18', 'a successor may begin exactly at the predecessor exclusive end');

$conflicting = $publish(1, '2027-04-01T00:00:00Z', 'version-conflict', $specific);
$assert(($conflicting['error'] ?? '') === 'version_conflict', 'B14a', 'stale expected version is rejected');
$overlap = $publish(3, '2027-02-15T00:00:00Z', 'overlap', $general);
$assert(($overlap['error'] ?? '') === 'effective_date_overlap', 'B14', 'backdated or overlapping successor is rejected');

$idempotent = $publish(0, '2027-01-01T00:00:00Z', 'v1-initial', $general);
$assert(($idempotent['ok'] ?? false) && !empty($idempotent['idempotent'])
    && (int) $idempotent['version_id'] === (int) $v1['version_id'],
    'B19', 'same actor and idempotency key returns the existing version');
$idempotencyConflict = $publish(0, '2027-01-01T00:00:00Z', 'v1-initial', $general, 'different payload');
$assert(($idempotencyConflict['error'] ?? '') === 'idempotency_key_conflict',
    'B19a', 'idempotency key reuse with a different payload is rejected');

$scopeDenied = $publish(0, '2027-01-01T00:00:00Z', 'out-of-scope', $general, 'outside fixture', 1, 2);
$notMigrated = $service->readEffectiveConfiguration(2, new DateTimeImmutable('2027-01-02T00:00:00Z'));
$assert(($scopeDenied['error'] ?? '') === 'permission_denied' && ($notMigrated['status'] ?? '') === 'NOT_MIGRATED',
    'B20', 'locality scope is isolated and an unconfigured locality is not merged');

$capabilityNames = [
    ChecadorV2PermissionService::INCIDENCE_CREATE => 'checador.incidencias.crear',
    ChecadorV2PermissionService::INCIDENCE_REVISE => 'checador.incidencias.corregir',
    ChecadorV2PermissionService::INCIDENCE_APPROVE => 'checador.incidencias.autorizar',
    ChecadorV2PermissionService::INCIDENCE_REJECT => 'checador.incidencias.rechazar',
    ChecadorV2PermissionService::INCIDENCE_REVOKE => 'checador.incidencias.revocar',
    ChecadorV2PermissionService::INCIDENCE_CONFIGURE => 'checador.incidencias.configurar',
];
$assert(array_keys($capabilityNames) === array_values($capabilityNames)
    && !ChecadorV2PermissionService::effectiveGrantDecision(['active' => 1, 'granted' => 0], ['active' => 1, 'granted' => 1])
    && !ChecadorV2PermissionService::allows(2, 6, ChecadorV2PermissionService::INCIDENCE_CREATE),
    'B21', 'six capabilities retain their names and user denial overrides a position grant');
$assert((int) $db->table('op_rh_v2_permission_grants')->count() === $configCountBefore,
    'B22', 'AUTH-02B publication and schema create no permission grants');

$revisionBefore = $db->table('op_rh_v2_incidencias_revisiones')->where('id', 1)->first();
$punchBefore = $db->table('op_rh_v2_marcaciones_crudas')->where('id', 1)->first();
$assert((int) $revisionBefore->id === 1 && $revisionBefore->id_m06_responsibility_version === null
    && (string) $revisionBefore->estado_revision === 'PENDING_APPROVAL'
    && (string) $punchBefore->event_uuid === '00000000-0000-4000-8000-000000000001',
    'B23', 'historical incidence and raw punch fixtures remain unchanged');

$db->table('op_rh_v2_incidencias_revisiones')->insert([
    'id_incidencia_maestro' => 1, 'revision_numero' => 2, 'estado_revision' => 'PENDING_APPROVAL',
    'creado_por_usuario_id' => 1, 'creado_at_utc' => '2027-01-01 00:00:00',
]);
$legacyInsert = $db->table('op_rh_v2_incidencias_revisiones')->where('id_incidencia_maestro', 1)
    ->where('revision_numero', 2)->first();
$assert($legacyInsert !== null && $legacyInsert->id_m06_responsibility_version === null
    && $legacyInsert->id_m06_authorization_evidence === null,
    'B24', 'an older writer omitting new nullable provenance columns remains compatible');

$versionId = (int) $v1['version_id'];
$ruleId = (int) $db->table('op_rh_v2_m06_responsibility_rules')->where('id_version', $versionId)
    ->where('accion', 'CREATE')->where('tipo_incidencia', '*')->value('id');
$positionId = (int) $db->table('op_rh_v2_m06_responsibility_rule_positions')->where('id_rule', $ruleId)->value('id_puesto');
$expectError(static function () use ($db, $versionId): void {
    $db->table('op_rh_v2_m06_responsibility_versions')->where('id', $versionId)->update(['motivo' => 'tamper']);
}, 'immutable', 'B16', 'published version header rejects mutation');
$expectError(static function () use ($db, $ruleId, $positionId): void {
    $db->table('op_rh_v2_m06_responsibility_rule_positions')->where('id_rule', $ruleId)
        ->where('id_puesto', $positionId)->delete();
}, 'cannot be deleted', 'B17', 'published responsibility selection rejects deletion');
$expectError(static function () use ($db, $ruleId): void {
    $db->table('op_rh_v2_m06_responsibility_rule_positions')->insert(['id_rule' => $ruleId, 'id_puesto' => 7]);
}, 'published', 'B17a', 'published responsibility selection rejects insertion');
$expectError(static function () use ($db, $versionId): void {
    $db->table('op_rh_v2_m06_responsibility_publication_evidence')->where('id_version', $versionId)
        ->update(['payload_sha256' => str_repeat('0', 64)]);
}, 'immutable', 'B16a', 'published administrative evidence rejects mutation');
$expectError(static function () use ($db): void {
    $db->table('op_rh_v2_m06_responsibility_workplace_control')->where('id_localidad', 1)->delete();
}, 'cannot be deleted', 'B25a', 'stable locality activation lock cannot be deleted');
$assert((int) $db->table('op_rh_v2_marcaciones_crudas')->count() === 1
    && (int) $db->table('op_rh_v2_m06_responsibility_versions')->where('id', $versionId)->count() === 1,
    'B23a', 'failed validations leave no partial publication or raw-punch changes');

// First-publication race: both independent PHP workers share locality lock and idempotency key.
$raceService = new Auth02BIsolatedPublicationHarness($authFixture);
$raceKey = 'concurrent-first-publication';
$raceResults = [];
if (!function_exists('pcntl_fork') || !function_exists('stream_socket_pair')) {
    $assert(false, 'B25', 'pcntl is required to exercise the first-publication race');
} else {
    $raceDir = sys_get_temp_dir() . '/checador-auth02b-race-' . getmypid();
    mkdir($raceDir, 0700, true);
    $gatePath = $raceDir . '/go';
    $children = [];
    for ($i = 0; $i < 2; $i++) {
        $pid = pcntl_fork();
        if ($pid === -1) break;
        if ($pid === 0) {
            while (!is_file($gatePath)) usleep(1000);
            Capsule::connection()->disconnect();
            $localService = new Auth02BIsolatedPublicationHarness($authFixture);
            $raceActor = new Usuario();
            $raceActor->id = 5;
            $raceResult = $localService->publishForTest($raceActor, 3, $generalRules(), '2027-01-01T00:00:00Z',
                $raceKey, 'concurrent synthetic publication', 0);
            file_put_contents($raceDir . '/result-' . $i . '.json', json_encode($raceResult, JSON_THROW_ON_ERROR));
            exit(($raceResult['ok'] ?? false) ? 0 : 1);
        }
        $children[] = $pid;
    }
    usleep(20000);
    file_put_contents($gatePath, 'go');
    foreach ($children as $pid) { pcntl_waitpid($pid, $status); $raceResults[] = pcntl_wexitstatus($status); }
    $responses = [];
    foreach ([0, 1] as $index) {
        $path = $raceDir . '/result-' . $index . '.json';
        if (is_file($path)) $responses[] = json_decode((string) file_get_contents($path), true);
    }
    $sameVersion = count($responses) === 2 && !empty($responses[0]['ok']) && !empty($responses[1]['ok'])
        && (int) ($responses[0]['version_id'] ?? 0) === (int) ($responses[1]['version_id'] ?? -1);
    $assert(count($children) === 2 && $raceResults === [0, 0] && $sameVersion
        && (int) $db->table('op_rh_v2_m06_responsibility_versions')->where('id_localidad', 3)->where('estado', 'PUBLISHED')->count() === 1,
        'B25', 'concurrent first publication produces one complete immutable version');
    foreach (glob($raceDir . '/*') ?: [] as $file) unlink($file);
    rmdir($raceDir);
}

echo "AUTH-02B MariaDB regression: {$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
