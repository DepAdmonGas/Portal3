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
 * The sole application publication entry point for AUTH-02 responsibility
 * snapshots. It validates the acting administrator and every selected
 * responsibility before delegating the immutable write to AUTH-02B storage.
 */
final class ChecadorStationIncidenceResponsibilityPublicationService extends ChecadorStationIncidenceResponsibilitySqlService
{
    private const ACTION_MAP = [
        'CREATE' => ['resolver' => 'CREATE', 'capability' => ChecadorV2PermissionService::INCIDENCE_CREATE],
        'REVISE' => ['resolver' => 'CORRECT', 'capability' => ChecadorV2PermissionService::INCIDENCE_REVISE],
        'APPROVE' => ['resolver' => 'AUTHORIZE', 'capability' => ChecadorV2PermissionService::INCIDENCE_APPROVE],
        'REJECT' => ['resolver' => 'REJECT', 'capability' => ChecadorV2PermissionService::INCIDENCE_REJECT],
        'REVOKE' => ['resolver' => 'REVOKE', 'capability' => ChecadorV2PermissionService::INCIDENCE_REVOKE],
    ];

    /** @var null|callable():int|null */
    private $identityProvider;
    /** @var null|callable(int,int):array */
    private $scopeAuthorizer;
    /** @var null|callable(int,int,int,string):bool|array */
    private $legacyAuthorizer;
    /** @var null|callable():DateTimeInterface */
    private $clock;
    /** @var null|callable(array):void Test-only concurrency barrier. */
    private $beforePersist;
    /** @var ChecadorStationIncidenceResponsibilityResolver */
    private $resolver;

    /**
     * Optional identity/scope/clock seams exist only for disposable AUTH-02D
     * integration tests. Production callers cannot provide those values.
     */
    public function __construct(
        ?callable $identityProvider = null,
        ?callable $scopeAuthorizer = null,
        ?callable $legacyAuthorizer = null,
        ?callable $clock = null,
        ?callable $beforePersist = null
    ) {
        $hasTestSeams = $identityProvider !== null || $scopeAuthorizer !== null
            || $legacyAuthorizer !== null || $clock !== null || $beforePersist !== null;
        if ($hasTestSeams && (getenv('APP_ENV') !== 'test'
            || getenv('CHECADOR_AUTH02D_ISOLATED_MARIADB') !== '1')) {
            throw new \InvalidArgumentException('publication_test_seams_disabled');
        }
        parent::__construct();
        $this->identityProvider = $identityProvider;
        $this->scopeAuthorizer = $scopeAuthorizer;
        $this->legacyAuthorizer = $legacyAuthorizer;
        $this->clock = $clock;
        $this->beforePersist = $beforePersist;
        $this->resolver = new ChecadorStationIncidenceResponsibilityResolver(
            $this,
            $identityProvider,
            $scopeAuthorizer,
            $legacyAuthorizer,
            $clock
        );
    }

    /**
     * Publish a complete locality snapshot. Actor identity and recorded time
     * are sourced internally; the caller may only supply the effective dates.
     *
     * @param list<array{action:string,incidence_type?:string|null,mode:string,position_ids?:list<int>,user_ids?:list<int>}> $rules
     * @return array{ok:bool,error?:string,version_id?:int,version?:int,effective_from_utc?:string,idempotent?:bool}
     */
    public function publish(
        int $canonicalLocalityId,
        array $rules,
        string $effectiveFromUtc,
        string $idempotencyKey,
        string $reason,
        int $expectedVersion,
        ?string $effectiveUntilUtc = null
    ): array {
        if ($canonicalLocalityId < 1 || $expectedVersion < 0 || trim($reason) === '' || mb_strlen($reason) > 500
            || trim($idempotencyKey) === '' || strlen($idempotencyKey) > 255) {
            return ['ok' => false, 'error' => 'invalid_input'];
        }

        try {
            $normalized = $this->normalizeRules($rules);
            $effectiveFrom = self::parseUtc($effectiveFromUtc);
            $effectiveUntil = $effectiveUntilUtc === null ? null : self::parseUtc($effectiveUntilUtc);
            if ($effectiveUntil !== null && $effectiveUntil <= $effectiveFrom) {
                return ['ok' => false, 'error' => 'invalid_effective_date'];
            }
            $actorId = $this->authenticatedActorId();
            if ($actorId === null) return ['ok' => false, 'error' => 'unauthenticated'];

            return Capsule::connection()->transaction(function () use (
                $actorId,
                $canonicalLocalityId,
                $normalized,
                $effectiveFrom,
                $effectiveUntil,
                $effectiveFromUtc,
                $effectiveUntilUtc,
                $idempotencyKey,
                $reason,
                $expectedVersion
            ): array {
                // Shared ACL lock is first: every in-app department ACL writer
                // acquires this same stable row before reading or mutating
                // grants. This makes absent child ACL rows serializable too.
                ChecadorAclSerializationService::lockForPublication();

                // Then lock identity rows and positions before the locality control.
                // Grant administration locks those same principal rows first;
                // publication then captures one UTC instant after all blocking
                // locks, and evaluates grants while their rows remain locked.
                $candidateIds = [$actorId => true];
                $selectedPositionIds = [];
                foreach ($normalized as $rule) {
                    foreach ($rule['user_ids'] as $id) $candidateIds[$id] = true;
                    foreach ($rule['position_ids'] as $id) $selectedPositionIds[$id] = true;
                }
                $candidateUserIds = array_map('intval', array_keys($candidateIds));
                $selectedPositionIds = array_map('intval', array_keys($selectedPositionIds));
                if ($selectedPositionIds !== []) {
                    $rosterIds = Capsule::table('tb_usuarios')->whereIn('id_puesto', $selectedPositionIds)
                        ->orderBy('id')->pluck('id')->map(static fn($id): int => (int) $id)->all();
                    $candidateUserIds = array_values(array_unique(array_merge($candidateUserIds, $rosterIds)));
                }
                sort($candidateUserIds, SORT_NUMERIC);
                $users = Capsule::table('tb_usuarios')->whereIn('id', $candidateUserIds)
                    ->orderBy('id')->lockForUpdate()->get(['id', 'estatus', 'id_puesto'])->keyBy('id');
                $positionSet = array_fill_keys($selectedPositionIds, true);
                // The identity's current position and every explicitly selected
                // user's current position are also locked and checked as active.
                foreach ($users as $userRow) {
                    $candidatePositionId = (int) $userRow->id_puesto;
                    if ($candidatePositionId > 0) $positionSet[$candidatePositionId] = true;
                }
                $positionIds = array_map('intval', array_keys($positionSet));
                sort($positionIds, SORT_NUMERIC);
                $positions = $positionIds === [] ? collect() : Capsule::table('op_rh_puestos')
                    ->whereIn('id', $positionIds)->orderBy('id')->lockForUpdate()->get(['id', 'status'])->keyBy('id');

                $actorRow = $users->get($actorId);
                if ($actorRow === null || (int) $actorRow->estatus !== 0 || (int) $actorRow->id_puesto < 1) {
                    throw new \DomainException('active_administrator_required');
                }
                $actorPosition = $positions->get((int) $actorRow->id_puesto);
                if ($actorPosition === null || (int) $actorPosition->status !== 1) {
                    throw new \DomainException('active_administrator_position_required');
                }
                if (!Capsule::table('op_rh_localidades')->where('id', $canonicalLocalityId)->exists()) {
                    throw new \DomainException('canonical_locality_invalid');
                }
                $scope = $this->authorizeAdministratorScope($actorId, $canonicalLocalityId);
                if (empty($scope['allowed']) || !$this->scopeContains($scope, $canonicalLocalityId)) {
                    throw new \DomainException('administrator_locality_scope_denied');
                }

                $controlSeedAt = $this->serverUtcNow()->format('Y-m-d H:i:s.u');
                Capsule::table('op_rh_v2_m06_responsibility_workplace_control')->insertOrIgnore([
                    'id_localidad' => $canonicalLocalityId,
                    'ultima_version_numero' => 0,
                    'ultima_version_id' => null,
                    'creado_at_utc' => $controlSeedAt,
                    'actualizado_at_utc' => $controlSeedAt,
                ]);
                $control = Capsule::table('op_rh_v2_m06_responsibility_workplace_control')
                    ->where('id_localidad', $canonicalLocalityId)->lockForUpdate()->first();
                if ($control === null) throw new \DomainException('publication_control_unavailable');

                $operationalCapabilities = array_values(array_unique(array_column(self::ACTION_MAP, 'capability')));
                $grantPrincipals = Capsule::table('op_rh_v2_permission_grants')
                    ->whereIn('permission_key', array_merge([ChecadorV2PermissionService::INCIDENCE_CONFIGURE], $operationalCapabilities))
                    ->where(function ($query) use ($candidateUserIds, $positionIds): void {
                        $query->where(function ($usersQuery) use ($candidateUserIds): void {
                            $usersQuery->where('principal_type', 'USER')->whereIn('principal_id', $candidateUserIds);
                        })->orWhere(function ($positionsQuery) use ($positionIds): void {
                            $positionsQuery->where('principal_type', 'POSITION')->whereIn('principal_id', $positionIds);
                        });
                    })->orderBy('permission_key')->orderBy('principal_type')->orderBy('principal_id')
                    ->lockForUpdate()->get(['id']);
                unset($grantPrincipals);

                // All relevant row locks have been acquired. This one trusted
                // instant is used for administrator, candidate and actor checks.
                $recordedAt = $this->serverUtcNow();
                $adminGrant = ChecadorV2PermissionService::resolveEffectiveGrantAt(
                    $actorId,
                    (int) $actorRow->id_puesto,
                    ChecadorV2PermissionService::INCIDENCE_CONFIGURE,
                    $recordedAt
                );
                if (empty($adminGrant['allowed']) || empty($adminGrant['validity_supported'])) {
                    throw new \DomainException('configuration_capability_denied');
                }
                $grantRow = Capsule::table('op_rh_v2_permission_grants')
                    ->where('id', (int) ($adminGrant['grant_id'] ?? 0))
                    ->where('permission_key', ChecadorV2PermissionService::INCIDENCE_CONFIGURE)
                    ->first();
                if ($grantRow === null || (int) $grantRow->active !== 1 || (int) $grantRow->granted !== 1) {
                    throw new \DomainException('configuration_permission_evidence_unavailable');
                }
                $idempotencyHash = hash('sha256', $idempotencyKey);
                $payload = [
                    'workplace_id' => $canonicalLocalityId,
                    'expected_version' => $expectedVersion,
                    'effective_from_utc' => $effectiveFrom->format('Y-m-d H:i:s.u'),
                    'effective_until_utc' => $effectiveUntil?->format('Y-m-d H:i:s.u'),
                    'reason' => trim($reason),
                    'rules' => $normalized,
                ];
                $payloadJson = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                $payloadHash = hash('sha256', $payloadJson);
                $prior = Capsule::table('op_rh_v2_m06_responsibility_versions')
                    ->where('id_localidad', $canonicalLocalityId)
                    ->where('creado_por_usuario_id', $actorId)
                    ->where('idempotency_key_hash', $idempotencyHash)
                    ->where('estado', 'PUBLISHED')->lockForUpdate()->first();
                if ($prior !== null) {
                    if (!hash_equals((string) $prior->payload_sha256, $payloadHash)) {
                        throw new \DomainException('idempotency_key_conflict');
                    }
                    return [
                        'ok' => true,
                        'version_id' => (int) $prior->id,
                        'version' => (int) $prior->version_numero,
                        'effective_from_utc' => (string) $prior->efectiva_desde_utc,
                        'idempotent' => true,
                    ];
                }
                if ($effectiveFrom < $recordedAt) throw new \DomainException('effective_date_in_past');
                if ((int) ($control->ultima_version_numero ?? 0) !== $expectedVersion) {
                    throw new \DomainException('version_conflict');
                }

                foreach ($selectedPositionIds as $positionId) {
                    $position = $positions->get($positionId);
                    if ($position === null || (int) $position->status !== 1) {
                        throw new \DomainException('selected_position_inactive');
                    }
                }
                foreach ($normalized as $rule) {
                    foreach ($rule['user_ids'] as $userId) {
                        $user = $users->get($userId);
                        $userPosition = $user === null ? null : $positions->get((int) $user->id_puesto);
                        if ($user === null || (int) $user->estatus !== 0 || (int) $user->id_puesto < 1
                            || $userPosition === null || (int) $userPosition->status !== 1) {
                            throw new \DomainException('selected_user_inactive');
                        }
                    }
                }
                $responsibilityEvidence = $this->validateSelectedResponsibilities(
                    $normalized,
                    $users,
                    $positions,
                    $canonicalLocalityId,
                    $recordedAt,
                    $effectiveFrom
                );

                $this->assertNoActorPrivilegeExpansion(
                    $canonicalLocalityId,
                    $normalized,
                    $recordedAt,
                    $effectiveFrom,
                    $effectiveUntil
                );

                $permissionSnapshot = [
                    'grant_id' => (int) $grantRow->id,
                    'permission_key' => ChecadorV2PermissionService::INCIDENCE_CONFIGURE,
                    'principal_type' => (string) $adminGrant['principal_type'],
                    'principal_id' => (int) $adminGrant['principal_id'],
                    'active' => (int) $grantRow->active,
                    'granted' => (int) $grantRow->granted,
                    'valid_from_utc' => $adminGrant['valid_from_utc'],
                    'valid_until_utc' => $adminGrant['valid_until_utc'],
                    'checked_at_utc' => $recordedAt->format('Y-m-d H:i:s.u'),
                    'validity_supported' => true,
                ];
                $verifiedAuthorization = [
                    'allowed' => true,
                    'position_id' => (int) $actorRow->id_puesto,
                    'grant_id' => (int) $grantRow->id,
                    'principal_type' => (string) $adminGrant['principal_type'],
                    'principal_id' => (int) $adminGrant['principal_id'],
                    'grant_snapshot' => $permissionSnapshot,
                    'scope_snapshot' => [
                        'locality_id' => $canonicalLocalityId,
                        'actor_id' => $actorId,
                        'checked_at_utc' => $recordedAt->format('Y-m-d H:i:s.u'),
                        'source' => 'ChecadorAccessService',
                        'scope' => $scope['workplaces'] ?? [],
                    ],
                ];
                $securityAssessment = [
                    'contract' => 'CHECADOR-AUTH-02D-SECURE-RESPONSIBILITY-PUBLICATION',
                    'recorded_at_utc' => $recordedAt->format('Y-m-d H:i:s.u'),
                    'actor' => ['user_id' => $actorId, 'position_id' => (int) $actorRow->id_puesto],
                    'administrator_capability' => $permissionSnapshot,
                    'locality_scope_verified' => true,
                    'expected_version' => $expectedVersion,
                    'previous_configuration' => [
                        'version_id' => $control->ultima_version_id === null ? null : (int) $control->ultima_version_id,
                        'version' => (int) ($control->ultima_version_numero ?? 0),
                    ],
                    'new_version_number' => $expectedVersion + 1,
                    'payload_sha256' => $payloadHash,
                    'idempotency_key_sha256' => $idempotencyHash,
                    'effective_from_utc' => $effectiveFrom->format('Y-m-d H:i:s.u'),
                    'effective_until_utc' => $effectiveUntil?->format('Y-m-d H:i:s.u'),
                    'requested_effective_from_utc' => $effectiveFromUtc,
                    'requested_effective_until_utc' => $effectiveUntilUtc,
                    'responsibilities' => $responsibilityEvidence,
                    'auto_escalation' => ['result' => 'DENIED_IF_NEW_ALLOW', 'matrix' => $this->lastEscalationMatrix],
                    'concurrency' => [
                        'lock_order' => ['checador_acl_catalog_root', 'tb_usuarios_ascending_id', 'op_rh_puestos_ascending_id', 'responsibility_control', 'permission_grants'],
                        'shared_acl_row_locked_before_scope_reads' => true,
                        'actor_and_selected_user_rows_locked' => true,
                        'position_rows_locked' => true,
                        'effective_grant_rows_locked' => true,
                        'in_app_department_acl_writers' => 'shared_catalog_root_lock',
                        'external_locality_scope_writers' => 'not_serialized_by_portal3',
                    ],
                ];

                if ($this->beforePersist !== null) ($this->beforePersist)($securityAssessment);

                $actor = Usuario::query()->where('id', $actorId)->first();
                if ($actor === null) throw new \DomainException('active_administrator_required');
                $result = parent::publishVersion(
                    $actor,
                    $canonicalLocalityId,
                    $normalized,
                    $effectiveFrom->format('Y-m-d\TH:i:s.u\Z'),
                    $idempotencyKey,
                    $reason,
                    $expectedVersion,
                    $effectiveUntil?->format('Y-m-d\TH:i:s.u\Z'),
                    $verifiedAuthorization,
                    $securityAssessment,
                    $recordedAt
                );
                if (empty($result['ok'])) throw new \DomainException((string) ($result['error'] ?? 'publication_failed'));
                return $result;
            }, 3);
        } catch (\DomainException $exception) {
            return ['ok' => false, 'error' => $exception->getMessage()];
        } catch (Throwable) {
            return ['ok' => false, 'error' => 'responsibility_publication_unavailable'];
        }
    }

    /** @var array<string,mixed> */
    private array $lastEscalationMatrix = [];

    private function authenticatedActorId(): ?int
    {
        try {
            if ($this->identityProvider !== null) {
                $id = ($this->identityProvider)();
                return is_int($id) && $id > 0 ? $id : null;
            }
            if (!Auth::check()) return null;
            $id = Auth::id();
            $user = Auth::user();
            return is_numeric($id) && (int) $id > 0 && $user !== null && (int) ($user->id ?? 0) === (int) $id
                ? (int) $id : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function authorizeAdministratorScope(int $actorId, int $localityId): array
    {
        try {
            if ($this->scopeAuthorizer !== null) return ($this->scopeAuthorizer)($actorId, $localityId);
            return ChecadorAccessService::authorize($localityId);
        } catch (Throwable) {
            return ['allowed' => false, 'reason' => 'scope_lookup_failed', 'workplaces' => []];
        }
    }

    private function authorizeSelectedUserScope(int $userId, int $localityId): array
    {
        try {
            if ($this->scopeAuthorizer !== null) return ($this->scopeAuthorizer)($userId, $localityId);
            return ChecadorAccessService::authorizeResponsibilityCandidate($userId, $localityId);
        } catch (Throwable) {
            return ['allowed' => false, 'reason' => 'scope_lookup_failed', 'workplaces' => []];
        }
    }

    private function scopeContains(array $scope, int $localityId): bool
    {
        foreach (is_array($scope['workplaces'] ?? null) ? $scope['workplaces'] : [] as $workplace) {
            if (is_array($workplace) && (int) ($workplace['id'] ?? 0) === $localityId) return true;
        }
        return false;
    }

    /** @return list<array<string,mixed>> */
    private function validateSelectedResponsibilities(
        array $rules,
        $users,
        $positions,
        int $localityId,
        DateTimeImmutable $recordedAt,
        DateTimeImmutable $effectiveAt
    ): array {
        $memberIdsByPosition = [];
        $selectedPositionIds = [];
        foreach ($rules as $rule) foreach ($rule['position_ids'] as $id) $selectedPositionIds[$id] = $id;
        if ($selectedPositionIds !== []) {
            foreach ($users as $row) {
                if ((int) $row->estatus === 0 && in_array((int) $row->id_puesto, $selectedPositionIds, true)) {
                    $memberIdsByPosition[(int) $row->id_puesto][] = (int) $row->id;
                }
            }
        }

        $evidence = [];
        $grantCache = [];
        $scopeCache = [];
        foreach ($rules as $rule) {
            $capability = self::ACTION_MAP[$rule['action']]['capability'];
            $candidateIds = [];
            if ($rule['mode'] === 'USER') {
                $candidateIds = $rule['user_ids'];
            } elseif ($rule['mode'] === 'POSITION') {
                foreach ($rule['position_ids'] as $positionId) {
                    foreach ($memberIdsByPosition[$positionId] ?? [] as $userId) $candidateIds[$userId] = $userId;
                }
                $candidateIds = array_values($candidateIds);
            } else {
                foreach ($rule['user_ids'] as $userId) {
                    $row = $users->get($userId);
                    if ($row !== null && in_array((int) $row->id_puesto, $rule['position_ids'], true)) $candidateIds[] = $userId;
                }
            }
            sort($candidateIds, SORT_NUMERIC);
            $candidates = [];
            $hasEffectiveAtPublication = false;
            foreach ($candidateIds as $userId) {
                $row = $users->get($userId);
                if ($row === null) {
                    $row = Capsule::table('tb_usuarios')->where('id', (int) $userId)->lockForUpdate()->first(['id', 'estatus', 'id_puesto']);
                }
                if ($row === null || (int) $row->estatus !== 0 || (int) $row->id_puesto < 1) {
                    $candidates[] = ['user_id' => (int) $userId, 'status' => 'INACTIVE_OR_UNAVAILABLE'];
                    continue;
                }
                $scopeKey = (int) $userId . ':' . $localityId;
                if (!array_key_exists($scopeKey, $scopeCache)) {
                    $scopeCache[$scopeKey] = $this->authorizeSelectedUserScope((int) $userId, $localityId);
                }
                $userScope = $scopeCache[$scopeKey];
                if (empty($userScope['allowed']) || !$this->scopeContains($userScope, $localityId)) {
                    $candidates[] = ['user_id' => (int) $userId, 'position_id' => (int) $row->id_puesto, 'status' => 'OUT_OF_LOCALITY_SCOPE'];
                    continue;
                }
                $grantKey = (int) $userId . ':' . (int) $row->id_puesto . ':' . $capability;
                if (!isset($grantCache[$grantKey])) {
                    $grantCache[$grantKey] = [
                        'now' => ChecadorV2PermissionService::resolveEffectiveGrantAt((int) $userId, (int) $row->id_puesto, $capability, $recordedAt),
                        'effective' => ChecadorV2PermissionService::resolveEffectiveGrantAt((int) $userId, (int) $row->id_puesto, $capability, $effectiveAt),
                    ];
                }
                $nowGrant = $grantCache[$grantKey]['now'];
                $effectiveGrant = $grantCache[$grantKey]['effective'];
                $isModeMatch = $rule['mode'] !== 'POSITION_AND_USER'
                    || in_array((int) $row->id_puesto, $rule['position_ids'], true);
                $isEffective = $isModeMatch && !empty($effectiveGrant['allowed']) && !empty($effectiveGrant['validity_supported']);
                if ($isEffective) $hasEffectiveAtPublication = true;
                $status = !$isModeMatch ? 'POSITION_USER_PAIR_MISMATCH'
                    : ($isEffective
                        ? (!empty($nowGrant['allowed']) ? 'CURRENTLY_EFFECTIVE' : 'FUTURE_EFFECTIVE_AT_CONFIGURATION_START')
                        : (($effectiveGrant['reason'] ?? '') === 'grant_not_yet_valid' ? 'FUTURE_GRANT_AFTER_CONFIGURATION_START'
                            : (($effectiveGrant['reason'] ?? '') === 'grant_validity_unavailable' ? 'VALIDITY_UNVERIFIABLE'
                                : 'NO_EFFECTIVE_CAPABILITY')));
                $candidates[] = [
                    'user_id' => (int) $userId,
                    'position_id' => (int) $row->id_puesto,
                    'status' => $status,
                    'permission' => $capability,
                    'grant_id' => $effectiveGrant['grant_id'] ?? null,
                    'permission_source' => $effectiveGrant['principal_type'] ?? null,
                    'permission_reason' => $effectiveGrant['reason'] ?? 'grant_unavailable',
                    'valid_from_utc' => $effectiveGrant['valid_from_utc'] ?? null,
                    'valid_until_utc' => $effectiveGrant['valid_until_utc'] ?? null,
                    'scope_verified_at_utc' => $recordedAt->format('Y-m-d H:i:s.u'),
                    'future_scope_revalidation_required' => $effectiveAt > $recordedAt,
                ];
            }
            if (!$hasEffectiveAtPublication) {
                throw new \DomainException('no_effective_responsible:' . $rule['action'] . ':' . $rule['incidence_type']);
            }
            $positionEvidence = [];
            foreach ($rule['position_ids'] as $positionId) {
                $position = $positions->get($positionId);
                $positionEvidence[] = [
                    'position_id' => (int) $positionId,
                    'status' => $position !== null && (int) $position->status === 1 ? 'ACTIVE' : 'INACTIVE_OR_UNAVAILABLE',
                    'active_members' => count($memberIdsByPosition[$positionId] ?? []),
                ];
            }
            $evidence[] = [
                'action' => $rule['action'],
                'incidence_type' => $rule['incidence_type'],
                'mode' => $rule['mode'],
                'selected_positions' => $positionEvidence,
                'selected_users' => $candidates,
                'effective_responsible_at_configuration_start' => true,
                'selection_is_not_a_grant' => true,
            ];
        }
        return $evidence;
    }

    private function assertNoActorPrivilegeExpansion(
        int $localityId,
        array $rules,
        DateTimeImmutable $recordedAt,
        DateTimeImmutable $effectiveFrom,
        ?DateTimeImmutable $effectiveUntil
    ): void {
        $actorId = $this->authenticatedActorId();
        if ($actorId === null) throw new \DomainException('unauthenticated');
        $actor = Capsule::table('tb_usuarios')->where('id', $actorId)->where('estatus', 0)->first(['id', 'id_puesto']);
        if ($actor === null || (int) $actor->id_puesto < 1) throw new \DomainException('active_administrator_required');
        $positionId = (int) $actor->id_puesto;

        $capabilities = array_values(array_unique(array_column(self::ACTION_MAP, 'capability')));
        $boundaryQuery = Capsule::table('op_rh_v2_permission_grants')
            ->whereIn('permission_key', $capabilities)
            ->where(function ($query) use ($actorId, $positionId): void {
                $query->where(function ($userQuery) use ($actorId): void {
                    $userQuery->where('principal_type', 'USER')->where('principal_id', $actorId);
                })->orWhere(function ($positionQuery) use ($positionId): void {
                    $positionQuery->where('principal_type', 'POSITION')->where('principal_id', $positionId);
                });
            })->orderBy('permission_key')->orderBy('principal_type')->orderBy('principal_id')->lockForUpdate()->get([
                'permission_key', 'principal_type', 'principal_id', 'valid_from_utc', 'valid_until_utc',
            ]);
        $evaluationTimes = [$effectiveFrom->format('Y-m-d H:i:s.u') => $effectiveFrom];
        if ($recordedAt >= $effectiveFrom && ($effectiveUntil === null || $recordedAt < $effectiveUntil)) {
            $evaluationTimes[$recordedAt->format('Y-m-d H:i:s.u')] = $recordedAt;
        }
        foreach ($boundaryQuery as $grant) {
            foreach (['valid_from_utc', 'valid_until_utc'] as $field) {
                if ($grant->{$field} === null) continue;
                $boundary = new DateTimeImmutable((string) $grant->{$field}, new DateTimeZone('UTC'));
                if ($boundary < $effectiveFrom || ($effectiveUntil !== null && $boundary >= $effectiveUntil)) continue;
                $evaluationTimes[$boundary->format('Y-m-d H:i:s.u')] = $boundary;
                $before = $boundary->modify('-1 microsecond');
                if ($before >= $effectiveFrom) $evaluationTimes[$before->format('Y-m-d H:i:s.u')] = $before;
            }
        }
        ksort($evaluationTimes, SORT_STRING);

        $this->lastEscalationMatrix = [];
        foreach ($evaluationTimes as $at) {
            foreach (self::ACTION_MAP as $storedAction => $mapping) {
                foreach (self::TYPES as $type) {
                    $before = $this->resolver->resolveAt($mapping['resolver'], $localityId, $type, $at);
                    $after = $this->resolver->assessCandidateConfigurationAt($mapping['resolver'], $localityId, $type, $rules, $at);
                    $beforeAllowed = ($before['decision'] ?? '') === 'ALLOW';
                    $afterAllowed = ($after['decision'] ?? '') === 'ALLOW';
                    $this->lastEscalationMatrix[] = [
                        'at_utc' => $at->format('Y-m-d H:i:s.u'),
                        'action' => $storedAction,
                        'incidence_type' => $type,
                        'before' => $beforeAllowed ? 'ALLOW' : 'DENY',
                        'before_reason' => (string) ($before['reason'] ?? 'unavailable'),
                        'after' => $afterAllowed ? 'ALLOW' : 'DENY',
                        'after_reason' => (string) ($after['reason'] ?? 'unavailable'),
                    ];
                    if (!$beforeAllowed && $afterAllowed) throw new \DomainException('actor_privilege_expansion');
                    if (in_array((string) ($before['reason'] ?? ''), [
                        'canonical_locality_unavailable', 'canonical_scope_mismatch', 'institutional_access_denied',
                        'identity_unavailable', 'configuration_unavailable', 'configuration_invalid',
                    ], true)
                        || in_array((string) ($after['reason'] ?? ''), [
                            'canonical_locality_unavailable', 'canonical_scope_mismatch', 'institutional_access_denied',
                            'identity_unavailable', 'configuration_unavailable', 'configuration_invalid',
                        ], true)) {
                        throw new \DomainException('security_dependency_unavailable');
                    }
                }
            }
        }
    }

    private function serverUtcNow(): DateTimeImmutable
    {
        $now = $this->clock !== null ? ($this->clock)() : new DateTimeImmutable('now', new DateTimeZone('UTC'));
        if (!$now instanceof DateTimeInterface) throw new \DomainException('server_time_unavailable');
        return DateTimeImmutable::createFromInterface($now)->setTimezone(new DateTimeZone('UTC'));
    }
}
