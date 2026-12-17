<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Models\Usuario;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Database\Capsule\Manager as Capsule;
use Throwable;

/**
 * Read-only M06 responsibility decision for one trusted server request.
 * Operational M06 writers remain responsible for invoking this again inside
 * their own transaction before appending a revision (AUTH-03).
 */
final class ChecadorStationIncidenceResponsibilityResolver
{
    private const ACTION_MAP = [
        'CREATE' => [
            'capability' => ChecadorV2PermissionService::INCIDENCE_CREATE,
            'stored_action' => 'CREATE',
            'legacy_action' => 'create',
        ],
        'CORRECT' => [
            'capability' => ChecadorV2PermissionService::INCIDENCE_REVISE,
            'stored_action' => 'REVISE',
            'legacy_action' => 'correct',
        ],
        'AUTHORIZE' => [
            'capability' => ChecadorV2PermissionService::INCIDENCE_APPROVE,
            'stored_action' => 'APPROVE',
            'legacy_action' => 'authorize',
        ],
        'REJECT' => [
            'capability' => ChecadorV2PermissionService::INCIDENCE_REJECT,
            'stored_action' => 'REJECT',
            'legacy_action' => 'reject',
        ],
        'REVOKE' => [
            'capability' => ChecadorV2PermissionService::INCIDENCE_REVOKE,
            'stored_action' => 'REVOKE',
            'legacy_action' => 'revoke',
        ],
        // Resolve-to-review remains an ACL V1.1 legacy action only. A migrated
        // locality is explicitly denied below; AUTH-02 has no RESOLVE grant.
        'RESOLVE' => [
            'capability' => ChecadorV2PermissionService::INCIDENCE_REVISE,
            'stored_action' => 'REVISE',
            'legacy_action' => 'resolve',
        ],
    ];

    /** @var ChecadorStationIncidenceResponsibilitySqlService */
    private $responsibilities;
    /** @var null|callable():int|null Test-only server identity seam. */
    private $identityProvider;
    /** @var null|callable(int,int):array Test-only scope seam. */
    private $scopeAuthorizer;
    /** @var null|callable(int,int,int,string):bool|array Test-only legacy ACL seam. */
    private $legacyAuthorizer;
    /** @var null|callable():DateTimeInterface Test-only clock seam. */
    private $clock;
    /** @var null|callable(int,DateTimeImmutable):array Test-only config failure seam. */
    private $configurationReader;

    /**
     * Test seams are accepted only by the disposable AUTH-02C runner. Runtime
     * callers always use Portal3 Auth, ChecadorAccessService and server UTC.
     *
     * @param null|callable():int|null $identityProvider
     * @param null|callable(int,int):array $scopeAuthorizer
     * @param null|callable(int,int,int,string):bool|array $legacyAuthorizer
     * @param null|callable():DateTimeInterface $clock
     * @param null|callable(int,DateTimeImmutable):array $configurationReader
     */
    public function __construct(
        ?ChecadorStationIncidenceResponsibilitySqlService $responsibilities = null,
        ?callable $identityProvider = null,
        ?callable $scopeAuthorizer = null,
        ?callable $legacyAuthorizer = null,
        ?callable $clock = null,
        ?callable $configurationReader = null
    ) {
        $hasTestSeams = $identityProvider !== null || $scopeAuthorizer !== null
            || $legacyAuthorizer !== null || $clock !== null || $configurationReader !== null;
        if ($hasTestSeams && (getenv('APP_ENV') !== 'test'
            || (getenv('CHECADOR_AUTH02C_ISOLATED_MARIADB') !== '1'
                && getenv('CHECADOR_AUTH02D_ISOLATED_MARIADB') !== '1'))) {
            throw new \InvalidArgumentException('resolver_test_seams_disabled');
        }
        $this->responsibilities = $responsibilities ?? new ChecadorStationIncidenceResponsibilitySqlService();
        $this->identityProvider = $identityProvider;
        $this->scopeAuthorizer = $scopeAuthorizer;
        $this->legacyAuthorizer = $legacyAuthorizer;
        $this->clock = $clock;
        $this->configurationReader = $configurationReader;
    }

    /**
     * Resolve an action for one positive canonical op_rh_localidades.id.
     * The caller cannot supply actor, position, capability or evaluation time.
     */
    public function resolve(string $action, ?int $canonicalLocalityId, string $incidenceType): array
    {
        $at = $this->evaluationTime();
        if ($at === null) return $this->deny('evaluation_time_unavailable', strtoupper(trim($action)), $canonicalLocalityId, strtoupper(trim($incidenceType)));
        return $this->resolveAt($action, $canonicalLocalityId, $incidenceType, $at);
    }

    /** Server-internal decision at a trusted publication/effective instant. */
    public function resolveAt(
        string $action,
        ?int $canonicalLocalityId,
        string $incidenceType,
        DateTimeInterface $trustedServerEvaluationTime
    ): array {
        $action = strtoupper(trim($action));
        $incidenceType = strtoupper(trim($incidenceType));
        $at = DateTimeImmutable::createFromInterface($trustedServerEvaluationTime)->setTimezone(new DateTimeZone('UTC'));
        if (!isset(self::ACTION_MAP[$action])) return $this->deny('unknown_action', $action, $canonicalLocalityId, $incidenceType, $at);
        if (!in_array($incidenceType, ChecadorStationIncidenceResponsibilitySqlService::TYPES, true)) {
            return $this->deny('unknown_incidence_type', $action, $canonicalLocalityId, $incidenceType, $at);
        }
        if ($canonicalLocalityId === null || $canonicalLocalityId < 1) {
            return $this->deny('canonical_locality_required', $action, $canonicalLocalityId, $incidenceType, $at);
        }

        $actorId = $this->authenticatedActorId();
        if ($actorId === null) return $this->deny('unauthenticated', $action, $canonicalLocalityId, $incidenceType, $at);
        $actor = $this->loadActiveActor($actorId);
        if (($actor['status'] ?? '') !== 'ACTIVE') {
            $reason = ($actor['status'] ?? '') === 'INACTIVE' ? 'inactive_user' : 'identity_unavailable';
            return $this->deny($reason, $action, $canonicalLocalityId, $incidenceType, $at, ['actor_id' => $actorId]);
        }
        return $this->resolveForActor($actor, $action, $canonicalLocalityId, $incidenceType, $at);
    }

    /**
     * Compare the authenticated actor's real effective decision against an
     * unpublished candidate snapshot at its trusted effective instant.
     * This is an internal server operation; browser-supplied snapshots/times
     * must never be passed here.
     *
     * @param list<array{action:string,incidence_type:string,mode:string,position_ids:list<int>,user_ids:list<int>,valid?:bool}> $candidateRules
     */
    public function assessCandidateConfigurationAt(
        string $action,
        ?int $canonicalLocalityId,
        string $incidenceType,
        array $candidateRules,
        DateTimeInterface $trustedServerEvaluationTime
    ): array {
        $action = strtoupper(trim($action));
        $incidenceType = strtoupper(trim($incidenceType));
        $at = DateTimeImmutable::createFromInterface($trustedServerEvaluationTime)->setTimezone(new DateTimeZone('UTC'));
        if (!isset(self::ACTION_MAP[$action])) return $this->deny('unknown_action', $action, $canonicalLocalityId, $incidenceType, $at);
        if (!in_array($incidenceType, ChecadorStationIncidenceResponsibilitySqlService::TYPES, true)) {
            return $this->deny('unknown_incidence_type', $action, $canonicalLocalityId, $incidenceType, $at);
        }
        if ($canonicalLocalityId === null || $canonicalLocalityId < 1 || !array_is_list($candidateRules)) {
            return $this->deny('invalid_candidate_context', $action, $canonicalLocalityId, $incidenceType, $at);
        }
        $rules = [];
        foreach ($candidateRules as $rule) {
            if (!is_array($rule)) return $this->deny('configuration_invalid', $action, $canonicalLocalityId, $incidenceType, $at);
            $positions = $rule['position_ids'] ?? null;
            $users = $rule['user_ids'] ?? null;
            if (!is_array($positions) || !is_array($users)) {
                return $this->deny('configuration_invalid', $action, $canonicalLocalityId, $incidenceType, $at);
            }
            $mode = $rule['mode'] ?? '';
            $valid = match ($mode) {
                'POSITION' => $positions !== [] && $users === [],
                'USER' => $users !== [] && $positions === [],
                'POSITION_AND_USER' => $positions !== [] && $users !== [],
                default => false,
            };
            $rules[] = $rule + ['valid' => $valid];
            if (!$valid) return $this->deny('configuration_invalid', $action, $canonicalLocalityId, $incidenceType, $at);
        }

        $actorId = $this->authenticatedActorId();
        if ($actorId === null) return $this->deny('unauthenticated', $action, $canonicalLocalityId, $incidenceType, $at);
        $actor = $this->loadActiveActor($actorId);
        if (($actor['status'] ?? '') !== 'ACTIVE') {
            $reason = ($actor['status'] ?? '') === 'INACTIVE' ? 'inactive_user' : 'identity_unavailable';
            return $this->deny($reason, $action, $canonicalLocalityId, $incidenceType, $at, ['actor_id' => $actorId]);
        }
        $configuration = [
            'status' => 'EFFECTIVE',
            'version_id' => 0,
            'version' => 0,
            'effective_from_utc' => $at->format('Y-m-d H:i:s.u'),
            'effective_until_utc' => null,
            'rules' => $rules,
        ];
        return $this->resolveForActor($actor, $action, $canonicalLocalityId, $incidenceType, $at, $configuration);
    }

    /**
     * Resolve a cross-locality operation only when every authoritative affected
     * locality independently allows it. The supplied list must come from a
     * server-side worker/incidence projection, never directly from a browser.
     *
     * @param list<int> $canonicalLocalityIds
     */
    public function resolveForAffectedLocalities(string $action, array $canonicalLocalityIds, string $incidenceType): array
    {
        $action = strtoupper(trim($action));
        $incidenceType = strtoupper(trim($incidenceType));
        $at = $this->evaluationTime();
        if ($at === null) return $this->deny('evaluation_time_unavailable', $action, null, $incidenceType);
        if (!isset(self::ACTION_MAP[$action])) return $this->deny('unknown_action', $action, null, $incidenceType, $at);
        if (!in_array($incidenceType, ChecadorStationIncidenceResponsibilitySqlService::TYPES, true)) {
            return $this->deny('unknown_incidence_type', $action, null, $incidenceType, $at);
        }
        if (!array_is_list($canonicalLocalityIds) || $canonicalLocalityIds === []) {
            return $this->deny('canonical_locality_required', $action, null, $incidenceType, $at);
        }
        $ids = [];
        foreach ($canonicalLocalityIds as $id) {
            if (!is_int($id) || $id < 1 || isset($ids[$id])) {
                return $this->deny('canonical_locality_invalid', $action, null, $incidenceType, $at);
            }
            $ids[$id] = true;
        }

        $actorId = $this->authenticatedActorId();
        if ($actorId === null) return $this->deny('unauthenticated', $action, null, $incidenceType, $at);
        $actor = $this->loadActiveActor($actorId);
        if (($actor['status'] ?? '') !== 'ACTIVE') {
            $reason = ($actor['status'] ?? '') === 'INACTIVE' ? 'inactive_user' : 'identity_unavailable';
            return $this->deny($reason, $action, null, $incidenceType, $at, ['actor_id' => $actorId]);
        }

        ksort($ids, SORT_NUMERIC);
        $decisions = [];
        foreach (array_keys($ids) as $localityId) {
            $decisions[] = $this->resolveForActor($actor, $action, (int) $localityId, $incidenceType, $at);
        }
        $allAllowed = count(array_filter($decisions, static fn(array $decision): bool => ($decision['decision'] ?? '') === 'ALLOW')) === count($decisions);
        $allLegacy = count(array_filter($decisions, static fn(array $decision): bool => ($decision['state'] ?? '') === 'LEGACY_NOT_MIGRATED')) === count($decisions);
        $allNew = count(array_filter($decisions, static fn(array $decision): bool => ($decision['state'] ?? '') === 'NEW_MODEL_ACTIVE')) === count($decisions);
        return [
            'decision' => $allAllowed ? 'ALLOW' : 'DENY',
            'reason' => $allAllowed ? 'all_affected_localities_allowed' : 'affected_locality_denied',
            'state' => $allLegacy ? 'LEGACY_NOT_MIGRATED' : ($allNew ? 'NEW_MODEL_ACTIVE' : 'MIXED_OR_BLOCKED'),
            'path' => $allLegacy ? 'LEGACY' : ($allNew ? 'NEW' : 'MULTI_LOCALITY'),
            'action' => $action,
            'capability' => self::ACTION_MAP[$action]['capability'],
            'incidence_type' => $incidenceType,
            'actor_id' => $actorId,
            'position_id' => (int) $actor['position_id'],
            'evaluated_at_utc' => $at->format('Y-m-d H:i:s.u'),
            'affected_locality_ids' => array_map('intval', array_keys($ids)),
            'decisions' => $decisions,
        ];
    }

    /**
     * Fresh in-transaction revalidation for an AUTH-03 writer. It locks the
     * responsibility-control rows in numeric order (when present); effective
     * grant and active-user rows are also locked by their existing services.
     * It does not write or persist authorization evidence.
     *
     * @param list<int> $canonicalLocalityIds
     */
    public function revalidateInCurrentTransaction(string $action, array $canonicalLocalityIds, string $incidenceType): array
    {
        $action = strtoupper(trim($action));
        $incidenceType = strtoupper(trim($incidenceType));
        $at = $this->evaluationTime();
        if ($at === null) {
            return $this->deny('evaluation_time_unavailable', $action, null, $incidenceType);
        }
        if (!isset(self::ACTION_MAP[$action])) {
            return $this->deny('unknown_action', $action, null, $incidenceType, $at);
        }
        if (!in_array($incidenceType, ChecadorStationIncidenceResponsibilitySqlService::TYPES, true)) {
            return $this->deny('unknown_incidence_type', $action, null, $incidenceType, $at);
        }
        try {
            if (Capsule::connection()->transactionLevel() < 1) {
                return $this->deny('transaction_required', $action, null, $incidenceType, $at);
            }
        } catch (Throwable) {
            return $this->deny('transaction_state_unavailable', $action, null, $incidenceType, $at);
        }
        if (!array_is_list($canonicalLocalityIds) || $canonicalLocalityIds === []) {
            return $this->deny('canonical_locality_required', $action, null, $incidenceType, $at);
        }
        $ids = [];
        foreach ($canonicalLocalityIds as $id) {
            if (!is_int($id) || $id < 1 || isset($ids[$id])) {
                return $this->deny('canonical_locality_invalid', $action, null, $incidenceType, $at);
            }
            $ids[$id] = true;
        }
        try {
            if (!Capsule::schema()->hasTable('op_rh_v2_m06_responsibility_workplace_control')) {
                return $this->deny('configuration_unavailable', $action, null, $incidenceType, $at, [
                    'state' => 'CONFIGURATION_UNAVAILABLE',
                ]);
            }
            ksort($ids, SORT_NUMERIC);
            foreach (array_keys($ids) as $localityId) {
                Capsule::table('op_rh_v2_m06_responsibility_workplace_control')->where('id_localidad', (int) $localityId)
                    ->lockForUpdate()->first();
            }
        } catch (Throwable) {
            return $this->deny('configuration_unavailable', $action, null, $incidenceType, $at, [
                'state' => 'CONFIGURATION_UNAVAILABLE',
            ]);
        }
        return count($ids) === 1
            ? $this->resolve($action, (int) array_key_first($ids), $incidenceType)
            : $this->resolveForAffectedLocalities($action, array_map('intval', array_keys($ids)), $incidenceType);
    }

    /** Restrict a rich internal decision to a non-sensitive public message. */
    public static function publicSummary(array $decision): array
    {
        $allowed = ($decision['decision'] ?? '') === 'ALLOW';
        return [
            'allowed' => $allowed,
            'code' => $allowed ? 'authorized' : 'not_authorized',
            'message' => $allowed ? 'La operación está autorizada.' : 'No cuenta con autorización para esta operación.',
        ];
    }

    private function resolveForActor(
        array $actor,
        string $action,
        int $localityId,
        string $incidenceType,
        DateTimeImmutable $at,
        ?array $providedConfiguration = null
    ): array
    {
        $base = [
            'action' => $action,
            'incidence_type' => $incidenceType,
            'locality_id' => $localityId,
            'actor_id' => (int) $actor['user_id'],
            'position_id' => (int) $actor['position_id'],
            'capability' => self::ACTION_MAP[$action]['capability'],
            'evaluated_at_utc' => $at->format('Y-m-d H:i:s.u'),
        ];

        try {
            $localityExists = Capsule::table('op_rh_localidades')->where('id', $localityId)->exists();
        } catch (Throwable) {
            return $this->deny('canonical_locality_unavailable', $action, $localityId, $incidenceType, $at, $base);
        }
        if (!$localityExists) return $this->deny('canonical_locality_invalid', $action, $localityId, $incidenceType, $at, $base);

        $scope = $this->authorizeScope((int) $actor['user_id'], $localityId);
        if (empty($scope['allowed'])) {
            return $this->deny('institutional_access_denied', $action, $localityId, $incidenceType, $at,
                $base + ['scope_reason' => (string) ($scope['reason'] ?? 'scope_denied')]);
        }
        $scopedLocalities = [];
        foreach (is_array($scope['workplaces'] ?? null) ? $scope['workplaces'] : [] as $workplace) {
            if (is_array($workplace) && isset($workplace['id']) && (int) $workplace['id'] > 0) {
                $scopedLocalities[] = (int) $workplace['id'];
            }
        }
        if (!in_array($localityId, $scopedLocalities, true)) {
            return $this->deny('canonical_scope_mismatch', $action, $localityId, $incidenceType, $at, $base);
        }
        if (isset($scope['position_id']) && (int) $scope['position_id'] !== (int) $actor['position_id']) {
            return $this->deny('identity_context_changed', $action, $localityId, $incidenceType, $at, $base);
        }
        if (!ChecadorAccessService::incidenceActionPositionEligible((int) $actor['position_id'], $action)) {
            return $this->deny('position_not_eligible_for_action', $action, $localityId, $incidenceType, $at, $base);
        }

        try {
            if ($providedConfiguration !== null) {
                $configuration = $providedConfiguration;
            } else {
                $lockConfigurationRows = Capsule::connection()->transactionLevel() > 0;
                $configuration = $this->configurationReader !== null
                    ? ($this->configurationReader)($localityId, $at)
                    : $this->responsibilities->readEffectiveConfiguration($localityId, $at, $lockConfigurationRows);
            }
            if (!is_array($configuration)) $configuration = ['status' => 'DEPENDENCY_UNAVAILABLE'];
        } catch (Throwable) {
            $configuration = ['status' => 'DEPENDENCY_UNAVAILABLE'];
        }
        $configurationStatus = (string) ($configuration['status'] ?? 'DEPENDENCY_UNAVAILABLE');
        if ($configurationStatus === 'NOT_MIGRATED') {
            $legacy = $this->authorizeLegacy((int) $actor['user_id'], (int) $actor['position_id'], $localityId, $action);
            $allowed = !empty($legacy['allowed']);
            return [
                'decision' => $allowed ? 'ALLOW' : 'DENY',
                'reason' => $allowed ? 'legacy_acl_allowed' : 'legacy_acl_denied',
                'state' => 'LEGACY_NOT_MIGRATED',
                'path' => 'LEGACY',
                'legacy_reason' => (string) ($legacy['reason'] ?? ($allowed ? 'authorized' : 'permission_denied')),
            ] + $base;
        }
        if ($configurationStatus === 'EXPIRED') {
            return $this->deny('configuration_expired', $action, $localityId, $incidenceType, $at, $base + [
                'state' => 'CONFIGURATION_EXPIRED',
                'configuration_version_id' => (int) ($configuration['version_id'] ?? 0),
                'configuration_version' => (int) ($configuration['version'] ?? 0),
                'effective_until_utc' => $configuration['effective_until_utc'] ?? null,
            ]);
        }
        if ($configurationStatus !== 'EFFECTIVE') {
            $invalid = in_array($configurationStatus, ['INVALID_CONFIGURATION'], true);
            $future = $configurationStatus === 'FUTURE_ONLY';
            $state = $invalid ? 'CONFIGURATION_INVALID' : 'CONFIGURATION_UNAVAILABLE';
            return $this->deny($invalid ? 'configuration_invalid' : 'configuration_unavailable', $action,
                $localityId, $incidenceType, $at, $base + [
                    'state' => $state,
                    'configuration_source_status' => $configurationStatus,
                    'configuration_reason' => $future ? 'configuration_not_yet_effective' : 'dependency_unavailable',
                    'next_version' => $configuration['next_version'] ?? null,
                    'next_effective_from_utc' => $configuration['next_effective_from_utc'] ?? null,
                ]);
        }

        if ($action === 'RESOLVE') {
            return $this->deny('action_not_supported_by_versioned_contract', $action, $localityId, $incidenceType, $at,
                $base + ['state' => 'NEW_MODEL_ACTIVE', 'configuration_version_id' => (int) ($configuration['version_id'] ?? 0)]);
        }

        $permission = ChecadorV2PermissionService::resolveEffectiveGrantAt(
            (int) $actor['user_id'], (int) $actor['position_id'], self::ACTION_MAP[$action]['capability'], $at
        );
        if (empty($permission['allowed'])) {
            return $this->deny('effective_capability_denied', $action, $localityId, $incidenceType, $at, $base + [
                'state' => 'NEW_MODEL_ACTIVE',
                'permission_source' => $permission['principal_type'] ?? null,
                'permission_principal_id' => $permission['principal_id'] ?? null,
                'permission_grant_id' => $permission['grant_id'] ?? null,
                'permission_reason' => (string) ($permission['reason'] ?? 'grant_unavailable'),
                'validity_supported' => (bool) ($permission['validity_supported'] ?? false),
            ]);
        }

        $selected = $this->responsibilities->selectEffectiveRuleFromConfiguration(
            $configuration, self::ACTION_MAP[$action]['stored_action'], $incidenceType
        );
        $ruleStatus = (string) ($selected['status'] ?? 'GENERAL_INVALID');
        if (!in_array($ruleStatus, ['SPECIFIC', 'GENERAL'], true)) {
            return $this->deny('configuration_invalid', $action, $localityId, $incidenceType, $at, $base + [
                'state' => 'CONFIGURATION_INVALID',
                'configuration_version_id' => (int) ($configuration['version_id'] ?? 0),
                'configuration_version' => (int) ($configuration['version'] ?? 0),
                'rule_status' => $ruleStatus,
            ]);
        }

        $rule = is_array($selected['rule'] ?? null) ? $selected['rule'] : [];
        if (!$this->actorMatchesRule($rule, (int) $actor['user_id'], (int) $actor['position_id'])) {
            return $this->deny('responsibility_mismatch', $action, $localityId, $incidenceType, $at, $base + [
                'state' => 'NEW_MODEL_ACTIVE',
                'configuration_version_id' => (int) ($configuration['version_id'] ?? 0),
                'configuration_version' => (int) ($configuration['version'] ?? 0),
                'rule_precedence' => $ruleStatus,
                'responsibility_mode' => (string) ($rule['mode'] ?? ''),
                'permission_source' => $permission['principal_type'],
                'permission_principal_id' => $permission['principal_id'],
                'permission_grant_id' => $permission['grant_id'],
            ]);
        }

        return [
            'decision' => 'ALLOW',
            'reason' => 'responsibility_and_capability_allowed',
            'state' => 'NEW_MODEL_ACTIVE',
            'path' => 'NEW',
            'permission_source' => $permission['principal_type'],
            'permission_principal_id' => (int) $permission['principal_id'],
            'permission_grant_id' => (int) $permission['grant_id'],
            'permission_valid_from_utc' => $permission['valid_from_utc'],
            'permission_valid_until_utc' => $permission['valid_until_utc'],
            'validity_supported' => (bool) $permission['validity_supported'],
            'configuration_version_id' => (int) $configuration['version_id'],
            'configuration_version' => (int) $configuration['version'],
            'configuration_effective_from_utc' => (string) $configuration['effective_from_utc'],
            'configuration_effective_until_utc' => $configuration['effective_until_utc'] ?? null,
            'rule_precedence' => $ruleStatus,
            'responsibility_mode' => (string) $rule['mode'],
        ] + $base;
    }

    private function authenticatedActorId(): ?int
    {
        try {
            if ($this->identityProvider !== null) {
                $id = ($this->identityProvider)();
                return is_int($id) && $id > 0 ? $id : null;
            }
            if (!Auth::check()) return null;
            $sessionId = Auth::id();
            $authenticated = Auth::user();
            if (!is_numeric($sessionId) || (int) $sessionId < 1 || $authenticated === null
                || (int) ($authenticated->id ?? 0) !== (int) $sessionId) return null;
            return (int) $sessionId;
        } catch (Throwable) {
            return null;
        }
    }

    private function loadActiveActor(int $actorId): array
    {
        try {
            $query = Capsule::table('tb_usuarios')->where('id', $actorId);
            if (Capsule::connection()->transactionLevel() > 0) $query->lockForUpdate();
            $user = $query->first(['id', 'estatus', 'id_puesto']);
            if ($user === null) return ['status' => 'UNAVAILABLE'];
            if ((int) $user->estatus !== 0) return ['status' => 'INACTIVE'];
            $positionId = (int) $user->id_puesto;
            if ($positionId < 1) return ['status' => 'UNAVAILABLE'];
            return ['status' => 'ACTIVE', 'user_id' => (int) $user->id, 'position_id' => $positionId];
        } catch (Throwable) {
            return ['status' => 'UNAVAILABLE'];
        }
    }

    private function authorizeScope(int $actorId, int $localityId): array
    {
        try {
            if ($this->scopeAuthorizer !== null) return ($this->scopeAuthorizer)($actorId, $localityId);
            return ChecadorAccessService::authorize($localityId);
        } catch (Throwable) {
            return ['allowed' => false, 'reason' => 'authorization_lookup_failed', 'workplaces' => []];
        }
    }

    private function authorizeLegacy(int $actorId, int $positionId, int $localityId, string $action): array
    {
        try {
            if ($this->legacyAuthorizer !== null) {
                $result = ($this->legacyAuthorizer)($actorId, $positionId, $localityId, self::ACTION_MAP[$action]['legacy_action']);
                return is_array($result) ? $result : ['allowed' => (bool) $result];
            }
            $result = match ($action) {
                'CREATE' => ChecadorAccessService::authorizeIncidenceCreate($localityId),
                'CORRECT' => ChecadorAccessService::authorizeIncidenceRevision($localityId),
                'RESOLVE' => ChecadorAccessService::authorizeLifecycle($localityId, 'resolve'),
                'AUTHORIZE', 'REJECT', 'REVOKE' => ChecadorAccessService::authorizeLifecycle(
                    $localityId, self::ACTION_MAP[$action]['legacy_action']
                ),
                default => ['allowed' => false, 'reason' => 'unknown_lifecycle_action'],
            };
            return is_array($result) ? $result : ['allowed' => false];
        } catch (Throwable) {
            return ['allowed' => false, 'reason' => 'legacy_acl_unavailable'];
        }
    }

    private function actorMatchesRule(array $rule, int $actorId, int $positionId): bool
    {
        if (empty($rule['valid'])) return false;
        $positions = $rule['position_ids'] ?? null;
        $users = $rule['user_ids'] ?? null;
        if (!is_array($positions) || !is_array($users)) return false;
        foreach ([$positions, $users] as $ids) {
            foreach ($ids as $id) if (!is_int($id) || $id < 1) return false;
        }
        $positionMatch = in_array($positionId, $positions, true);
        $userMatch = in_array($actorId, $users, true);
        return match ($rule['mode'] ?? '') {
            'POSITION' => $positions !== [] && $users === [] && $positionMatch,
            'USER' => $users !== [] && $positions === [] && $userMatch,
            'POSITION_AND_USER' => $positions !== [] && $users !== [] && $positionMatch && $userMatch,
            default => false,
        };
    }

    private function evaluationTime(): ?DateTimeImmutable
    {
        try {
            $now = $this->clock !== null ? ($this->clock)() : new DateTimeImmutable('now', new DateTimeZone('UTC'));
            if (!$now instanceof DateTimeInterface) return null;
            return DateTimeImmutable::createFromInterface($now)->setTimezone(new DateTimeZone('UTC'));
        } catch (Throwable) {
            return null;
        }
    }

    private function deny(string $reason, string $action, ?int $localityId, string $incidenceType, ?DateTimeInterface $at = null, array $extra = []): array
    {
        return array_replace([
            'decision' => 'DENY',
            'reason' => $reason,
            'state' => 'NOT_EVALUATED',
            'path' => null,
            'action' => $action,
            'locality_id' => $localityId,
            'incidence_type' => $incidenceType,
            'actor_id' => null,
            'position_id' => null,
            'capability' => self::ACTION_MAP[$action]['capability'] ?? null,
            'evaluated_at_utc' => $at === null ? null
                : DateTimeImmutable::createFromInterface($at)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
        ], $extra);
    }
}
