<?php

declare(strict_types=1);

use App\Models\Usuario;
use App\Services\ChecadorStationIncidenceResponsibilityResolver;
use App\Services\ChecadorStationIncidenceResponsibilitySqlService;
use Illuminate\Database\Capsule\Manager as Capsule;

require __DIR__ . '/../vendor/autoload.php';

final class Auth02CTestPublicationHarness extends ChecadorStationIncidenceResponsibilitySqlService
{
    public function publishForTest(Usuario $actor, int $locality, array $rules, string $from, string $key, string $reason, int $expected = 0, ?string $until = null): array
    {
        return parent::publishVersion($actor, $locality, $rules, $from, $key, $reason, $expected, $until);
    }
}

if (getenv('APP_ENV') !== 'test'
    || getenv('CHECADOR_AUTH02C_ISOLATED_MARIADB') !== '1'
    || getenv('DB_DATABASE') !== 'auth02c_upgrade'
    || getenv('CHECADOR_AUTH02B_REGRESSION_PASS') !== '1') {
    fwrite(STDERR, "AUTH-02C tests require the disposable MariaDB runner and a passing AUTH-02B regression.\n");
    exit(2);
}

$capsule = new Capsule();
$capsule->addConnection([
    'driver' => 'mysql', 'host' => getenv('DB_HOST') ?: '127.0.0.1',
    'port' => getenv('DB_PORT') ?: '3306', 'database' => 'auth02c_upgrade',
    'username' => getenv('DB_USERNAME') ?: 'root', 'password' => getenv('DB_PASSWORD') ?: '',
    'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '',
]);
$capsule->setAsGlobal();
$capsule->bootEloquent();

$db = Capsule::connection();
$passed = 0;
$failed = 0;
$assert = static function (bool $condition, string $id, string $scenario) use (&$passed, &$failed): void {
    if ($condition) {
        $passed++;
        echo "$id PASS — $scenario\n";
        return;
    }
    $failed++;
    fwrite(STDERR, "$id FAIL — $scenario\n");
};

$testNow = new DateTimeImmutable('2026-12-14T12:00:00.000000Z');
$currentActorId = 6;
$scopeMode = 'normal';
$legacyDeniedLocality = null;
$identity = static function () use (&$currentActorId): ?int { return $currentActorId; };
$scope = static function (int $actorId, int $localityId) use (&$scopeMode): array {
    $actor = Capsule::table('tb_usuarios')->where('id', $actorId)->first(['id_puesto']);
    if ($scopeMode === 'deny') return ['allowed' => false, 'reason' => 'fixture_scope_denied', 'workplaces' => []];
    if ($scopeMode === 'mismatch') return [
        'allowed' => true, 'reason' => 'fixture_scope_mismatch',
        'position_id' => (int) ($actor->id_puesto ?? 0), 'workplaces' => [['id' => 6]],
    ];
    if (!in_array($localityId, [2, 5, 6, 7, 8, 9], true)) {
        return ['allowed' => false, 'reason' => 'fixture_out_of_scope', 'workplaces' => []];
    }
    return [
        'allowed' => true, 'reason' => 'fixture_scope_allowed',
        'position_id' => (int) ($actor->id_puesto ?? 0), 'workplaces' => [['id' => $localityId]],
    ];
};
$legacy = static function (int $actorId, int $positionId, int $localityId, string $action) use (&$legacyDeniedLocality): array {
    if ($legacyDeniedLocality === $localityId) return ['allowed' => false, 'reason' => 'fixture_legacy_denial'];
    $allowed = in_array($action, ['create', 'correct', 'resolve'], true)
        ? $positionId === 6
        : (in_array($action, ['authorize', 'reject', 'revoke'], true) && in_array($positionId, [6, 13], true));
    return ['allowed' => $allowed, 'reason' => 'fixture_legacy_matrix'];
};
$clock = static function () use (&$testNow): DateTimeImmutable { return $testNow; };
$persistence = new Auth02CTestPublicationHarness(
    static fn(int $actorId, int $localityId): array => [
        'allowed' => $actorId === 1 && in_array($localityId, [5, 6, 7, 8], true),
        'position_id' => 9,
        'grant_id' => 1,
        'principal_type' => 'POSITION',
        'principal_id' => 9,
        'grant_snapshot' => ['grant_id' => 1, 'permission_key' => 'checador.incidencias.configurar'],
        'scope_snapshot' => ['locality_id' => $localityId],
    ]
);
$rule = static fn(string $action, string $mode, array $positions, array $users, string $type = '*'): array => [
    'action' => $action, 'incidence_type' => $type, 'mode' => $mode,
    'position_ids' => $positions, 'user_ids' => $users,
];
$interlomasRules = static function () use ($rule): array {
    $rules = [
        $rule('CREATE', 'POSITION_AND_USER', [6], [2, 6]),
        $rule('REVISE', 'POSITION_AND_USER', [6], [2, 6]),
        $rule('APPROVE', 'POSITION_AND_USER', [13], [7, 9]),
        $rule('REJECT', 'POSITION', [13], []),
        $rule('REVOKE', 'POSITION', [13], []),
    ];
    foreach (ChecadorStationIncidenceResponsibilitySqlService::ACTIVE_TYPES as $type) {
        $rules[] = $rule('CREATE', 'POSITION_AND_USER', [6], [2, 6], $type);
        $rules[] = $rule('REVISE', 'POSITION_AND_USER', [6], [2, 6], $type);
        $rules[] = $rule('APPROVE', 'POSITION_AND_USER', [13], [7, 9], $type);
        $rules[] = $rule('REJECT', 'POSITION', [13], [], $type);
        $rules[] = $rule('REVOKE', 'POSITION', [13], [], $type);
    }
    return $rules;
};
$generalRules = static function () use ($rule): array {
    return [
        $rule('CREATE', 'POSITION', [6], []),
        $rule('REVISE', 'POSITION', [6], []),
        $rule('APPROVE', 'POSITION', [13], []),
        $rule('REJECT', 'POSITION', [13], []),
        $rule('REVOKE', 'POSITION', [13], []),
    ];
};
$specificRules = static function () use ($rule, $generalRules): array {
    $rules = $generalRules();
    $rules[] = $rule('CREATE', 'USER', [], [8], 'VACATION');
    $rules[] = $rule('REVISE', 'POSITION_AND_USER', [6], [8], 'VACATION');
    $rules[] = $rule('REVOKE', 'POSITION', [6, 13], [], 'DISABILITY');
    $rules[] = $rule('CREATE', 'USER', [], [8, 10], 'DISABILITY');
    $rules[] = $rule('APPROVE', 'POSITION_AND_USER', [13], [11], 'DISABILITY');
    return $rules;
};
$publish = static function (int $locality, array $rules, string $from, string $key, int $expected = 0, ?string $until = null) use ($persistence): array {
    $actor = new Usuario();
    $actor->id = 1;
    return $persistence->publishForTest(
        $actor, $locality, $rules, $from, $key, 'synthetic AUTH-02C test configuration', $expected, $until
    );
};

$v5 = $publish(5, $interlomasRules(), '2026-01-01T00:00:00Z', 'auth02c-interlomas');
$db->table('tb_usuarios')->where('id', 11)->update(['id_puesto' => 13]);
$db->table('op_rh_v2_permission_grants')->insert([
    'permission_key' => 'checador.incidencias.autorizar', 'principal_type' => 'USER', 'principal_id' => 11,
    'granted' => 0, 'active' => 1, 'reason' => 'Synthetic explicit denial for AUTH-02C eligibility fixture',
    'source_task' => 'AUTH02C_TEST',
]);
$v6 = $publish(6, $specificRules(), '2026-01-01T00:00:00Z', 'auth02c-specific');
$v7 = $publish(7, $interlomasRules(), '2025-01-01T00:00:00Z', 'auth02c-expired', 0, '2025-12-31T00:00:00Z');
$v8 = $publish(8, $interlomasRules(), '2027-01-01T00:00:00Z', 'auth02c-future');
if (!($v5['ok'] ?? false) || !($v6['ok'] ?? false) || !($v7['ok'] ?? false) || !($v8['ok'] ?? false)) {
    fwrite(STDERR, "AUTH-02C synthetic configuration setup failed.\n");
    exit(3);
}

$resolver = new ChecadorStationIncidenceResponsibilityResolver($persistence, $identity, $scope, $legacy, $clock);
$resolveAs = static function (?int $actorId, string $action, ?int $locality, string $type = 'PERMISSION') use (&$currentActorId, $resolver): array {
    $currentActorId = $actorId;
    return $resolver->resolve($action, $locality, $type);
};
$fixedGrant = static function () use ($db): void {
    $db->table('op_rh_v2_permission_grants')->where('id', 13)->update([
        'active' => 1, 'granted' => 1, 'valid_from_utc' => null, 'valid_until_utc' => null,
    ]);
};

// R01–R04: trusted identity, account state, institutional access and locality scope.
$r = $resolveAs(6, 'CREATE', 5);
$assert(($r['decision'] ?? '') === 'ALLOW' && ($r['actor_id'] ?? 0) === 6 && ($r['position_id'] ?? 0) === 6,
    'R01', 'active institutional user with authorized Checador locality resolves');
$r = $resolveAs(4, 'CREATE', 5);
$assert(($r['decision'] ?? '') === 'DENY' && ($r['reason'] ?? '') === 'inactive_user',
    'R02', 'inactive account is rejected after active-user lookup');
$scopeMode = 'deny';
$r = $resolveAs(6, 'CREATE', 5);
$scopeMode = 'normal';
$assert(($r['decision'] ?? '') === 'DENY' && ($r['reason'] ?? '') === 'institutional_access_denied',
    'R03', 'user without institutional Checador access is rejected');
$r = $resolveAs(6, 'CREATE', 4);
$assert(($r['decision'] ?? '') === 'DENY' && ($r['reason'] ?? '') === 'institutional_access_denied',
    'R04', 'a user outside the authorized locality is rejected');

// R05–R09: effective grant source, direct-user precedence, and grant windows.
$r = $resolveAs(6, 'CREATE', 5);
$assert(($r['decision'] ?? '') === 'ALLOW' && ($r['permission_source'] ?? '') === 'USER'
    && ($r['permission_grant_id'] ?? 0) === 13,
    'R05', 'effective user grant is identified as the winning grant');
$r = $resolveAs(2, 'CORRECT', 5);
$assert(($r['decision'] ?? '') === 'ALLOW' && ($r['permission_source'] ?? '') === 'POSITION'
    && ($r['permission_grant_id'] ?? 0) === 3,
    'R06', 'position grant applies only when no direct-user row exists');
$r = $resolveAs(2, 'CREATE', 5);
$assert(($r['decision'] ?? '') === 'DENY' && ($r['permission_source'] ?? '') === 'USER'
    && ($r['permission_reason'] ?? '') === 'grant_denied',
    'R07', 'direct-user denial overrides an allowing position grant');
$db->table('op_rh_v2_permission_grants')->where('id', 13)->update(['valid_until_utc' => '2026-12-14 11:59:59.000000']);
$r = $resolveAs(6, 'CREATE', 5);
$assert(($r['decision'] ?? '') === 'DENY' && ($r['permission_reason'] ?? '') === 'grant_expired',
    'R08', 'expired direct-user grant is denied without position fallback');
$db->table('op_rh_v2_permission_grants')->where('id', 13)->update(['valid_until_utc' => null, 'valid_from_utc' => '2026-12-14 12:00:01.000000']);
$r = $resolveAs(6, 'CREATE', 5);
$assert(($r['decision'] ?? '') === 'DENY' && ($r['permission_reason'] ?? '') === 'grant_not_yet_valid',
    'R09', 'future direct-user grant is denied without position fallback');
$fixedGrant();

// R10–R20: persisted selector modes, set semantics and effective capability.
$r = $resolveAs(6, 'CREATE', 6, 'PERMISSION');
$assert(($r['decision'] ?? '') === 'ALLOW' && ($r['responsibility_mode'] ?? '') === 'POSITION'
    && ($r['permission_source'] ?? '') === 'USER',
    'R10', 'POSITION mode accepts a matching current institutional position');
$r = $resolveAs(8, 'CREATE', 6, 'PERMISSION');
$assert(($r['decision'] ?? '') === 'DENY' && ($r['reason'] ?? '') === 'responsibility_mismatch',
    'R11', 'POSITION mode rejects a nonmatching current position');
$r = $resolveAs(8, 'CREATE', 6, 'VACATION');
$assert(($r['decision'] ?? '') === 'ALLOW' && ($r['responsibility_mode'] ?? '') === 'USER'
    && ($r['rule_precedence'] ?? '') === 'SPECIFIC',
    'R12', 'USER mode accepts the selected identity on its specific type rule');
$r = $resolveAs(10, 'CREATE', 6, 'VACATION');
$assert(($r['decision'] ?? '') === 'DENY' && ($r['reason'] ?? '') === 'responsibility_mismatch',
    'R13', 'USER mode rejects an identity absent from the specific selector');
$r = $resolveAs(6, 'CREATE', 5, 'DISABILITY');
$assert(($r['decision'] ?? '') === 'ALLOW' && ($r['responsibility_mode'] ?? '') === 'POSITION_AND_USER',
    'R14', 'combined mode requires and accepts both selected position and identity');
$r = $resolveAs(12, 'CREATE', 5, 'PERMISSION');
$assert(($r['decision'] ?? '') === 'DENY' && ($r['reason'] ?? '') === 'responsibility_mismatch',
    'R15', 'matching position cannot substitute for a person absent from POSITION_AND_USER');
$r = $resolveAs(8, 'CORRECT', 6, 'VACATION');
$assert(($r['decision'] ?? '') === 'DENY' && ($r['reason'] ?? '') === 'responsibility_mismatch',
    'R16', 'selected person with a different current position fails POSITION_AND_USER');
$r = $resolveAs(6, 'REVOKE', 6, 'DISABILITY');
$assert(($r['decision'] ?? '') === 'ALLOW' && ($r['responsibility_mode'] ?? '') === 'POSITION',
    'R17', 'multiple selected positions use OR semantics within POSITION');
$r = $resolveAs(10, 'CREATE', 6, 'DISABILITY');
$assert(($r['decision'] ?? '') === 'ALLOW' && ($r['responsibility_mode'] ?? '') === 'USER',
    'R18', 'multiple selected users use OR semantics within USER');
$r = $resolveAs(2, 'CORRECT', 5, 'DISABILITY');
$assert(($r['decision'] ?? '') === 'ALLOW' && ($r['permission_source'] ?? '') === 'POSITION',
    'R19', 'valid selected substitute under an active rule remains subject to the same effective capability');
$r = $resolveAs(11, 'AUTHORIZE', 6, 'DISABILITY');
$assert(($r['decision'] ?? '') === 'DENY' && ($r['permission_reason'] ?? '') === 'grant_denied',
    'R20', 'eligible selected substitute with an explicit denial is rejected despite inherited role capability');

// R21–R24: general/specific and temporal configuration states.
$r = $resolveAs(6, 'CREATE', 6, 'PERMISSION');
$assert(($r['decision'] ?? '') === 'ALLOW' && ($r['rule_precedence'] ?? '') === 'GENERAL',
    'R21', 'general rule applies only when no specific rule exists for the type');
$r = $resolveAs(8, 'CREATE', 6, 'VACATION');
$assert(($r['decision'] ?? '') === 'ALLOW' && ($r['rule_precedence'] ?? '') === 'SPECIFIC',
    'R22', 'valid type-specific rule takes precedence over general rule');
$r = $resolveAs(6, 'CREATE', 7, 'VACATION');
$assert(($r['decision'] ?? '') === 'DENY' && ($r['state'] ?? '') === 'CONFIGURATION_EXPIRED'
    && ($r['reason'] ?? '') === 'configuration_expired',
    'R23', 'expired version with a specific rule denies without general fallback');
$r = $resolveAs(6, 'CREATE', 8, 'PERMISSION');
$assert(($r['decision'] ?? '') === 'DENY' && ($r['state'] ?? '') === 'CONFIGURATION_UNAVAILABLE'
    && ($r['configuration_reason'] ?? '') === 'configuration_not_yet_effective',
    'R24', 'future-only configuration denies without reverting to legacy ACL');

// R25–R30: migration cutover, dependency failures, and locality isolation.
$r = $resolveAs(2, 'CREATE', 2, 'PERMISSION');
$assert(($r['decision'] ?? '') === 'ALLOW' && ($r['state'] ?? '') === 'LEGACY_NOT_MIGRATED'
    && ($r['permission_grant_id'] ?? null) === null,
    'R25', 'unmigrated locality preserves the legacy M06 role matrix without a new grant');
$r = $resolveAs(6, 'CREATE', 5, 'PERMISSION');
$assert(($r['decision'] ?? '') === 'ALLOW' && ($r['state'] ?? '') === 'NEW_MODEL_ACTIVE'
    && ($r['configuration_version_id'] ?? 0) === (int) $v5['version_id'],
    'R26', 'migrated locality requires the new effective capability and responsibility rule');
$r = $resolveAs(6, 'CREATE', 7, 'PERMISSION');
$assert(($r['decision'] ?? '') === 'DENY' && ($r['state'] ?? '') === 'CONFIGURATION_EXPIRED',
    'R27', 'migrated locality with expired configuration remains closed');
$unavailableResolver = new ChecadorStationIncidenceResponsibilityResolver(
    $persistence, $identity, $scope, $legacy, $clock,
    static fn(int $localityId, DateTimeImmutable $at): array => ['status' => 'DEPENDENCY_UNAVAILABLE']
);
$currentActorId = 6;
$r = $unavailableResolver->resolve('CREATE', 5, 'PERMISSION');
$assert(($r['decision'] ?? '') === 'DENY' && ($r['state'] ?? '') === 'CONFIGURATION_UNAVAILABLE',
    'R28', 'unavailable responsibility persistence fails closed');
$invalidResolver = new ChecadorStationIncidenceResponsibilityResolver(
    $persistence, $identity, $scope, $legacy, $clock,
    static fn(int $localityId, DateTimeImmutable $at): array => [
        'status' => 'EFFECTIVE', 'version_id' => 991, 'version' => 1,
        'effective_from_utc' => '2026-01-01 00:00:00.000000', 'effective_until_utc' => null,
        'rules' => [],
    ]
);
$r = $invalidResolver->resolve('CREATE', 5, 'PERMISSION');
$assert(($r['decision'] ?? '') === 'DENY' && ($r['state'] ?? '') === 'CONFIGURATION_INVALID',
    'R29', 'incomplete or ambiguous effective snapshot fails closed');
$legacyDeniedLocality = 9;
$r = $resolveAs(6, 'CREATE', 9, 'PERMISSION');
$legacyDeniedLocality = null;
$assert(($r['decision'] ?? '') === 'DENY' && ($r['state'] ?? '') === 'LEGACY_NOT_MIGRATED',
    'R30', 'responsibility published at one locality is not inherited by another');

$r = $resolveAs(6, 'RESOLVE', 2, 'PERMISSION');
$assert(($r['decision'] ?? '') === 'ALLOW' && ($r['state'] ?? '') === 'LEGACY_NOT_MIGRATED'
    && ($r['legacy_reason'] ?? '') === 'fixture_legacy_matrix',
    'R48', 'legacy-only RESOLVE preserves the V1.1 role-6 path after the shared M06 role guard');
$r = $resolveAs(2, 'AUTHORIZE', 2, 'PERMISSION');
$assert(($r['decision'] ?? '') === 'ALLOW' && ($r['state'] ?? '') === 'LEGACY_NOT_MIGRATED',
    'R49', 'legacy fallback permits Encargado lifecycle authorization only through the explicit V1.2 matrix');

$db->table('tb_usuarios')->where('id', 6)->update(['id_puesto' => 7]);
$assistantCannotAuthorize = $resolveAs(6, 'AUTHORIZE', 5, 'PERMISSION');
$db->table('tb_usuarios')->where('id', 6)->update(['id_puesto' => 6]);
$directorCannotCreate = $resolveAs(7, 'CREATE', 5, 'PERMISSION');
$assert(($assistantCannotAuthorize['decision'] ?? '') === 'DENY'
    && ($assistantCannotAuthorize['reason'] ?? '') === 'position_not_eligible_for_action'
    && ($directorCannotCreate['decision'] ?? '') === 'DENY'
    && ($directorCannotCreate['reason'] ?? '') === 'position_not_eligible_for_action',
    'R50', 'role eligibility is enforced by the resolver before either legacy fallback or active responsibility rules');

// R31–R39: current account changes, worker scope, canonical context and revalidation.
$rBeforePositionChange = $resolveAs(6, 'CREATE', 5, 'PERMISSION');
$db->table('tb_usuarios')->where('id', 6)->update(['id_puesto' => 7]);
$rAfterPositionChange = $resolveAs(6, 'CREATE', 5, 'PERMISSION');
$db->table('tb_usuarios')->where('id', 6)->update(['id_puesto' => 6]);
$assert(($rBeforePositionChange['decision'] ?? '') === 'ALLOW'
    && ($rAfterPositionChange['decision'] ?? '') === 'DENY'
    && ($rAfterPositionChange['position_id'] ?? 0) === 7,
    'R31', 'position changes are reloaded from the current institutional account');
$db->table('op_rh_v2_permission_grants')->where('id', 13)->update(['active' => 0]);
$r = $resolveAs(6, 'CREATE', 5, 'PERMISSION');
$fixedGrant();
$assert(($r['decision'] ?? '') === 'DENY' && ($r['permission_reason'] ?? '') === 'grant_inactive',
    'R32', 'grant revocation/inactivation is honored immediately');
$rNull = $resolveAs(6, 'CREATE', null, 'PERMISSION');
$legacyDeniedLocality = 9;
$rMulti = $resolver->resolveForAffectedLocalities('CREATE', [5, 9], 'PERMISSION');
$legacyDeniedLocality = null;
$assert(($rNull['decision'] ?? '') === 'DENY' && ($rNull['reason'] ?? '') === 'canonical_locality_required'
    && ($rMulti['decision'] ?? '') === 'DENY'
    && count(array_filter($rMulti['decisions'] ?? [], static fn(array $item): bool => ($item['decision'] ?? '') === 'ALLOW')) === 1,
    'R33', 'WORKER NULL scope is denied and a multi-locality action requires every affected locality');
$scopeMode = 'mismatch';
$r = $resolveAs(6, 'CREATE', 5, 'PERMISSION');
$scopeMode = 'normal';
$assert(($r['decision'] ?? '') === 'DENY' && ($r['reason'] ?? '') === 'canonical_scope_mismatch',
    'R34', 'inconsistent canonical locality in scope response is rejected');
$r = $resolveAs(6, 'DELETE', 5, 'PERMISSION');
$assert(($r['decision'] ?? '') === 'DENY' && ($r['reason'] ?? '') === 'unknown_action',
    'R35', 'unknown administrative action is denied');
$r = $resolveAs(6, 'CREATE', 5, 'UNRECOGNIZED_TYPE');
$assert(($r['decision'] ?? '') === 'DENY' && ($r['reason'] ?? '') === 'unknown_incidence_type',
    'R36', 'unknown incidence type is denied');
$db->table('op_rh_v2_permission_grants')->where('id', 13)->update([
    'valid_from_utc' => '2026-12-14 12:00:00.000000', 'valid_until_utc' => '2026-12-14 13:00:00.000000',
]);
$atStart = $resolveAs(6, 'CREATE', 5, 'PERMISSION');
$db->table('op_rh_v2_permission_grants')->where('id', 13)->update(['valid_until_utc' => '2026-12-14 12:00:00.000000']);
$atEnd = $resolveAs(6, 'CREATE', 5, 'PERMISSION');
$fixedGrant();
$assert(($atStart['decision'] ?? '') === 'ALLOW' && ($atEnd['decision'] ?? '') === 'DENY'
    && ($atEnd['permission_reason'] ?? '') === 'grant_expired',
    'R37', 'grant interval includes its start and excludes its exact end');

$oldConfigDecision = $resolveAs(6, 'CREATE', 5, 'PERMISSION');
$rulesV2 = $interlomasRules();
foreach ($rulesV2 as &$item) {
    if (($item['action'] ?? '') === 'CREATE') {
        $item['mode'] = 'POSITION_AND_USER';
        $item['position_ids'] = [7];
        $item['user_ids'] = [8];
    }
}
unset($item);
$v5Next = $publish(5, $rulesV2, '2026-12-15T00:00:00Z', 'auth02c-next-version', 1);
$testNow = new DateTimeImmutable('2026-12-16T00:00:00.000000Z');
$freshInTransaction = null;
$db->transaction(static function () use ($resolver, &$freshInTransaction): void {
    $freshInTransaction = $resolver->revalidateInCurrentTransaction('CREATE', [5], 'PERMISSION');
});
$testNow = new DateTimeImmutable('2026-12-14T12:00:00.000000Z');
$assert(($oldConfigDecision['decision'] ?? '') === 'ALLOW' && ($v5Next['ok'] ?? false)
    && ($freshInTransaction['decision'] ?? '') === 'DENY'
    && ($freshInTransaction['configuration_version_id'] ?? 0) === (int) $v5Next['version_id'],
    'R38', 'in-transaction revalidation sees a newly effective responsibility version');
$oldGrantDecision = $resolveAs(6, 'CREATE', 5, 'PERMISSION');
$db->table('op_rh_v2_permission_grants')->where('id', 13)->update(['active' => 0]);
$freshAfterGrantRevocation = null;
$db->transaction(static function () use ($resolver, &$freshAfterGrantRevocation): void {
    $freshAfterGrantRevocation = $resolver->revalidateInCurrentTransaction('CREATE', [5], 'PERMISSION');
});
$fixedGrant();
$assert(($oldGrantDecision['decision'] ?? '') === 'ALLOW'
    && ($freshAfterGrantRevocation['decision'] ?? '') === 'DENY'
    && ($freshAfterGrantRevocation['permission_reason'] ?? '') === 'grant_inactive',
    'R39', 'in-transaction revalidation rejects a grant revoked after prior authorization');

// R40–R45: decision provenance, safe output, no side effects, and AUTH-02B gate.
$currentActorId = 6;
$r = $resolver->resolve('CREATE', 5, 'PERMISSION');
$assert(($r['decision'] ?? '') === 'ALLOW' && ($r['actor_id'] ?? 0) === 6
    && ($r['position_id'] ?? 0) === 6 && ($r['capability'] ?? '') === 'checador.incidencias.crear'
    && ($r['permission_grant_id'] ?? 0) === 13 && ($r['configuration_version_id'] ?? 0) === (int) $v5['version_id']
    && ($r['responsibility_mode'] ?? '') === 'POSITION_AND_USER'
    && ($r['rule_precedence'] ?? '') === 'SPECIFIC' && !empty($r['evaluated_at_utc']),
    'R40', 'internal decision contains actor, capability, grant, locality version, rule and trusted time provenance');
$public = ChecadorStationIncidenceResponsibilityResolver::publicSummary($r);
$assert(array_keys($public) === ['allowed', 'code', 'message'] && !array_key_exists('actor_id', $public)
    && !array_key_exists('permission_grant_id', $public) && !array_key_exists('token', $public),
    'R41', 'public summary exposes only a generic decision and message');
$grantCountBefore = (int) $db->table('op_rh_v2_permission_grants')->count();
$versionCountBefore = (int) $db->table('op_rh_v2_m06_responsibility_versions')->count();
$evidenceCountBefore = (int) $db->table('op_rh_v2_m06_authorization_evidence')->count();
$punchRowsBefore = (int) $db->table('op_rh_v2_marcaciones_crudas')->count();
$resolver->resolve('CREATE', 5, 'PERMISSION');
$assert((int) $db->table('op_rh_v2_permission_grants')->count() === $grantCountBefore
    && (int) $db->table('op_rh_v2_m06_responsibility_versions')->count() === $versionCountBefore
    && (int) $db->table('op_rh_v2_m06_authorization_evidence')->count() === $evidenceCountBefore,
    'R42', 'resolution performs no writes, publication, evidence creation or grant creation');
$assert((int) $db->table('op_rh_v2_marcaciones_crudas')->count() === $punchRowsBefore
    && $punchRowsBefore === 1
    && $db->table('op_rh_v2_marcaciones_crudas')->where('id', 1)
        ->where('event_uuid', '00000000-0000-4000-8000-000000000001')->exists(),
    'R43', 'original raw punch fixture remains intact');

$activeTypeSet = ChecadorStationIncidenceResponsibilitySqlService::ACTIVE_TYPES;
$completeRoles = count($activeTypeSet) === 5;
foreach ($activeTypeSet as $type) {
    $assistantCreate = $resolveAs(6, 'CREATE', 5, $type);
    $assistantCorrect = $resolveAs(6, 'CORRECT', 5, $type);
    $directorApprove = $resolveAs(7, 'AUTHORIZE', 5, $type);
    $directorReject = $resolveAs(7, 'REJECT', 5, $type);
    $directorRevoke = $resolveAs(7, 'REVOKE', 5, $type);
    $assistantCannotApprove = $resolveAs(6, 'AUTHORIZE', 5, $type);
    $completeRoles = $completeRoles
        && ($assistantCreate['decision'] ?? '') === 'ALLOW'
        && ($assistantCorrect['decision'] ?? '') === 'ALLOW'
        && ($directorApprove['decision'] ?? '') === 'ALLOW'
        && ($directorReject['decision'] ?? '') === 'ALLOW'
        && ($directorRevoke['decision'] ?? '') === 'ALLOW'
        && ($assistantCannotApprove['decision'] ?? '') === 'DENY';
}
$assert($completeRoles, 'R44', 'synthetic Interlomas responsibility matrix covers all five active types with assistant/director separation');
$assert(getenv('CHECADOR_AUTH02B_REGRESSION_PASS') === '1'
    && Capsule::schema()->hasTable('op_rh_v2_m06_responsibility_versions')
    && Capsule::schema()->hasColumn('op_rh_v2_incidencias_revisiones', 'id_m06_responsibility_version'),
    'R45', 'AUTH-02B B01–B25 regression completed successfully before this resolver suite');

// Extra guard beyond R01–R45: an older grant schema without temporal columns
// cannot prove a capability's effective window and must not silently allow it.
$db->statement('ALTER TABLE op_rh_v2_permission_grants DROP COLUMN valid_from_utc, DROP COLUMN valid_until_utc');
$grantWithoutValidity = App\Services\ChecadorV2PermissionService::resolveEffectiveGrantAt(
    6, 6, App\Services\ChecadorV2PermissionService::INCIDENCE_CREATE, $testNow
);
$assert(empty($grantWithoutValidity['allowed'])
    && ($grantWithoutValidity['reason'] ?? '') === 'grant_validity_unavailable'
    && empty($grantWithoutValidity['validity_supported']),
    'R46', 'grant schema without validity columns fails closed instead of treating permission as open-ended');
$db->flushQueryLog();
$db->enableQueryLog();
$lockedConfiguration = null;
$db->transaction(static function () use ($persistence, $testNow, &$lockedConfiguration): void {
    $lockedConfiguration = $persistence->readEffectiveConfiguration(5, $testNow, true);
});
$lockedReads = array_filter($db->getQueryLog(), static fn(array $query): bool => str_contains(strtolower($query['query']), 'for update'));
$db->disableQueryLog();
$assert(($lockedConfiguration['status'] ?? '') === 'EFFECTIVE' && count($lockedReads) >= 4,
    'R47', 'transactional configuration revalidation uses current locking reads for versions and selected rule evidence');

echo "AUTH-02C resolver MariaDB regression: {$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
