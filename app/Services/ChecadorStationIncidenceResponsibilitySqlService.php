<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Models\Operativo\RhPuestos;
use App\Models\Usuario;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Database\Capsule\Manager as Capsule;
use Throwable;

/**
 * Versioned M06 responsibility persistence. This service does not authorize
 * incidence operations; AUTH-02C owns that resolver and AUTH-03 owns M06 use.
 */
class ChecadorStationIncidenceResponsibilitySqlService
{
    public const ACTIONS = ['CREATE', 'REVISE', 'APPROVE', 'REJECT', 'REVOKE'];
    /** All canonical types preserved for reading and resolving historical responsibility snapshots. */
    public const TYPES = [
        'VACATION', 'PERMISSION', 'DISABILITY', 'AUTHORIZED_LATENESS',
        'AUTHORIZED_EARLY_DEPARTURE', 'OFFICIAL_MISSION',
    ];
    /** Active incidence types available for new responsibility configurations. */
    public const ACTIVE_TYPES = [
        'VACATION', 'PERMISSION', 'DISABILITY', 'AUTHORIZED_LATENESS',
        'AUTHORIZED_EARLY_DEPARTURE',
    ];
    private const TABLE_VERSIONS = 'op_rh_v2_m06_responsibility_versions';
    private const TABLE_CONTROL = 'op_rh_v2_m06_responsibility_workplace_control';
    private const TABLE_RULES = 'op_rh_v2_m06_responsibility_rules';
    private const TABLE_POSITIONS = 'op_rh_v2_m06_responsibility_rule_positions';
    private const TABLE_USERS = 'op_rh_v2_m06_responsibility_rule_users';
    private const TABLE_PUBLICATION = 'op_rh_v2_m06_responsibility_publication_evidence';
    private const TABLE_AUTH_EVIDENCE = 'op_rh_v2_m06_authorization_evidence';
    private const TABLE_EVIDENCE_REVISIONS = 'op_rh_v2_m06_authorization_evidence_revisions';

    /** @var null|callable(int,int):array{allowed:bool,position_id?:int,grant_id?:int,grant_snapshot?:array,scope_snapshot?:array} */
    private $authorizationFixture;

    /** The callback seam is for isolated tests; production authorization is resolved internally. */
    public function __construct(?callable $authorizationFixture = null)
    {
        $isolatedTest = getenv('APP_ENV') === 'test'
            && (getenv('CHECADOR_AUTH02B_ISOLATED_MARIADB') === '1'
                || getenv('CHECADOR_AUTH02C_ISOLATED_MARIADB') === '1'
                || getenv('CHECADOR_AUTH02D_ISOLATED_MARIADB') === '1');
        if ($authorizationFixture !== null && !$isolatedTest) {
            throw new \InvalidArgumentException('responsibility_test_authorization_disabled');
        }
        $this->authorizationFixture = $authorizationFixture;
    }

    /**
     * Publish one complete immutable locality snapshot. `expectedVersion` is
     * zero for first publication and otherwise the latest published number.
     *
     * @param list<array{action:string,incidence_type?:string|null,mode:string,position_ids?:list<int>,user_ids?:list<int>}> $rules
     * @return array{ok:bool,error?:string,version_id?:int,version?:int,effective_from_utc?:string,idempotent?:bool}
     */
    protected function publishVersion(
        Usuario $actor,
        int $workplaceId,
        array $rules,
        string $effectiveFromUtc,
        string $idempotencyKey,
        string $reason,
        int $expectedVersion,
        ?string $effectiveUntilUtc = null,
        ?array $verifiedAuthorization = null,
        array $securityAssessment = [],
        ?DateTimeInterface $recordedAtUtc = null
    ): array {
        if ($workplaceId < 1 || $expectedVersion < 0 || trim($reason) === '' || mb_strlen($reason) > 500
            || trim($idempotencyKey) === '' || strlen($idempotencyKey) > 255) {
            return self::failure('invalid_input');
        }

        try {
            $effectiveFrom = self::parseUtc($effectiveFromUtc);
            $effectiveUntil = $effectiveUntilUtc === null ? null : self::parseUtc($effectiveUntilUtc);
            $recordedAt = $recordedAtUtc === null
                ? null
                : DateTimeImmutable::createFromInterface($recordedAtUtc)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
            if ($effectiveUntil !== null && $effectiveUntil <= $effectiveFrom) {
                return self::failure('invalid_effective_date');
            }
            $normalized = $this->normalizeRules($rules);
            $actorId = (int) ($actor->id ?? 0);
            if ($actorId < 1) return self::failure('permission_denied');
            $this->assertSelectionsExistAndAreActive($normalized);
            $auth = $verifiedAuthorization ?? $this->authorizePublication($actorId, $workplaceId);
            if (empty($auth['allowed'])) return self::failure('permission_denied');
            $positionId = (int) ($auth['position_id'] ?? 0);
            $grantId = (int) ($auth['grant_id'] ?? 0);
            if ($positionId < 1 || $grantId < 1) return self::failure('permission_evidence_unavailable');

            $payload = [
                'workplace_id' => $workplaceId,
                'expected_version' => $expectedVersion,
                'effective_from_utc' => $effectiveFrom->format('Y-m-d H:i:s.u'),
                'effective_until_utc' => $effectiveUntil?->format('Y-m-d H:i:s.u'),
                'reason' => trim($reason),
                'rules' => $normalized,
            ];
            $payloadJson = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $payloadHash = hash('sha256', $payloadJson);
            $idempotencyHash = hash('sha256', $idempotencyKey);

            $result = Capsule::connection()->transaction(function () use (
                $actorId, $workplaceId, $normalized, $effectiveFrom, $effectiveUntil, $idempotencyHash,
                $payloadHash, $payloadJson, $reason, $expectedVersion, $positionId, $grantId, $auth,
                $securityAssessment, $recordedAt
            ): array {
                $now = $recordedAt ?? self::utcNow();
                Capsule::table(self::TABLE_CONTROL)->insertOrIgnore([
                    'id_localidad' => $workplaceId,
                    'ultima_version_numero' => 0,
                    'ultima_version_id' => null,
                    'creado_at_utc' => $now,
                    'actualizado_at_utc' => $now,
                ]);
                $control = Capsule::table(self::TABLE_CONTROL)->where('id_localidad', $workplaceId)->lockForUpdate()->first();
                if ($control === null) throw new \DomainException('control_unavailable');

                $prior = Capsule::table(self::TABLE_VERSIONS)
                    ->where('id_localidad', $workplaceId)
                    ->where('creado_por_usuario_id', $actorId)
                    ->where('idempotency_key_hash', $idempotencyHash)
                    ->where('estado', 'PUBLISHED')->first();
                if ($prior !== null) {
                    if (!hash_equals((string) $prior->payload_sha256, $payloadHash)) {
                        throw new \DomainException('idempotency_key_conflict');
                    }
                    return [
                        'version_id' => (int) $prior->id,
                        'version' => (int) $prior->version_numero,
                        'effective_from_utc' => (string) $prior->efectiva_desde_utc,
                        'idempotent' => true,
                    ];
                }

                $latestVersion = (int) ($control->ultima_version_numero ?? 0);
                if ($latestVersion !== $expectedVersion) throw new \DomainException('version_conflict');
                $lastVersion = $control->ultima_version_id === null ? null : Capsule::table(self::TABLE_VERSIONS)
                    ->where('id', (int) $control->ultima_version_id)->where('estado', 'PUBLISHED')
                    ->first(['efectiva_desde_utc', 'efectiva_hasta_utc']);
                if ($lastVersion !== null) {
                    $lastStart = new DateTimeImmutable((string) $lastVersion->efectiva_desde_utc, new DateTimeZone('UTC'));
                    $lastEnd = $lastVersion->efectiva_hasta_utc === null ? null
                        : new DateTimeImmutable((string) $lastVersion->efectiva_hasta_utc, new DateTimeZone('UTC'));
                    if ($effectiveFrom <= $lastStart || ($lastEnd !== null && $effectiveFrom < $lastEnd)) {
                        throw new \DomainException('effective_date_overlap');
                    }
                }

                $versionId = (int) Capsule::table(self::TABLE_VERSIONS)->insertGetId([
                    'id_localidad' => $workplaceId,
                    'version_numero' => $latestVersion + 1,
                    'id_version_anterior' => $control->ultima_version_id === null ? null : (int) $control->ultima_version_id,
                    'efectiva_desde_utc' => $effectiveFrom->format('Y-m-d H:i:s.u'),
                    'efectiva_hasta_utc' => $effectiveUntil?->format('Y-m-d H:i:s.u'),
                    'creado_por_usuario_id' => $actorId,
                    'publicado_por_usuario_id' => null,
                    'motivo' => trim($reason),
                    'idempotency_key_hash' => $idempotencyHash,
                    'payload_sha256' => $payloadHash,
                    'estado' => 'DRAFT',
                    'creado_at_utc' => $now,
                    'publicado_at_utc' => null,
                ]);

                foreach ($normalized as $rule) {
                    $ruleId = (int) Capsule::table(self::TABLE_RULES)->insertGetId([
                        'id_version' => $versionId,
                        'accion' => $rule['action'],
                        'tipo_incidencia' => $rule['incidence_type'],
                        'modalidad' => $rule['mode'],
                    ]);
                    foreach ($rule['position_ids'] as $selectedPositionId) {
                        Capsule::table(self::TABLE_POSITIONS)->insert([
                            'id_rule' => $ruleId, 'id_puesto' => $selectedPositionId,
                        ]);
                    }
                    foreach ($rule['user_ids'] as $selectedUserId) {
                        Capsule::table(self::TABLE_USERS)->insert([
                            'id_rule' => $ruleId, 'id_usuario' => $selectedUserId,
                        ]);
                    }
                }

                $grantSnapshot = json_encode($auth['grant_snapshot'] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                $scope = is_array($auth['scope_snapshot'] ?? null) ? $auth['scope_snapshot'] : [];
                if ($securityAssessment !== []) $scope['publication_security_assessment'] = $securityAssessment;
                $scopeSnapshot = json_encode($scope, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                Capsule::table(self::TABLE_PUBLICATION)->insert([
                    'id_version' => $versionId,
                    'id_actor_usuario' => $actorId,
                    'id_puesto_actor' => $positionId,
                    'id_permission_grant' => $grantId,
                    'permission_key' => ChecadorV2PermissionService::INCIDENCE_CONFIGURE,
                    'permission_principal_type' => (string) ($auth['principal_type'] ?? 'POSITION'),
                    'permission_principal_id' => (int) ($auth['principal_id'] ?? $positionId),
                    'permission_grant_snapshot_json' => $grantSnapshot,
                    'alcance_snapshot_json' => $scopeSnapshot,
                    'payload_sha256' => $payloadHash,
                    'idempotency_key_hash' => $idempotencyHash,
                    'publicado_at_utc' => $now,
                ]);

                Capsule::table(self::TABLE_VERSIONS)->where('id', $versionId)->where('estado', 'DRAFT')->update([
                    'estado' => 'PUBLISHED',
                    'publicado_por_usuario_id' => $actorId,
                    'publicado_at_utc' => $now,
                ]);
                Capsule::table(self::TABLE_CONTROL)->where('id_localidad', $workplaceId)->update([
                    'ultima_version_numero' => $latestVersion + 1,
                    'ultima_version_id' => $versionId,
                    'actualizado_at_utc' => $now,
                ]);

                $readback = Capsule::table(self::TABLE_VERSIONS)->where('id', $versionId)
                    ->where('estado', 'PUBLISHED')->where('payload_sha256', $payloadHash)->first();
                if ($readback === null
                    || Capsule::table(self::TABLE_RULES)->where('id_version', $versionId)->count() !== count($normalized)
                    || Capsule::table(self::TABLE_PUBLICATION)->where('id_version', $versionId)->count() !== 1) {
                    throw new \RuntimeException('publication_readback_failed');
                }
                return [
                    'version_id' => $versionId,
                    'version' => $latestVersion + 1,
                    'effective_from_utc' => (string) $readback->efectiva_desde_utc,
                    'idempotent' => false,
                ];
            }, 3);

            return ['ok' => true] + $result;
        } catch (\DomainException $exception) {
            return self::failure($exception->getMessage());
        } catch (Throwable) {
            return self::failure('responsibility_persistence_unavailable');
        }
    }

    /** Return the effective published snapshot, not an allow/deny decision. */
    public function readEffectiveConfiguration(int $workplaceId, DateTimeInterface $atUtc, bool $lockRows = false): array
    {
        if ($workplaceId < 1) return ['status' => 'INVALID_INPUT'];
        try {
            if (!$this->schemaAvailable()) return ['status' => 'DEPENDENCY_UNAVAILABLE'];
            $at = DateTimeImmutable::createFromInterface($atUtc)->setTimezone(new DateTimeZone('UTC'));
            $versionsQuery = Capsule::table(self::TABLE_VERSIONS)->where('id_localidad', $workplaceId)
                ->where('estado', 'PUBLISHED')->orderBy('efectiva_desde_utc');
            if ($lockRows) $versionsQuery->lockForUpdate();
            $versions = $versionsQuery->get();
            if ($versions->isEmpty()) return ['status' => 'NOT_MIGRATED'];

            $effective = null;
            $next = null;
            foreach ($versions as $version) {
                $start = new DateTimeImmutable((string) $version->efectiva_desde_utc, new DateTimeZone('UTC'));
                if ($start <= $at) $effective = $version;
                elseif ($next === null) $next = $version;
            }
            if ($effective === null) {
                return ['status' => 'FUTURE_ONLY', 'next_version' => (int) $next->version_numero,
                    'next_effective_from_utc' => (string) $next->efectiva_desde_utc];
            }

            $effectiveEnd = $effective->efectiva_hasta_utc === null ? null
                : new DateTimeImmutable((string) $effective->efectiva_hasta_utc, new DateTimeZone('UTC'));
            if ($next !== null) {
                $nextStart = new DateTimeImmutable((string) $next->efectiva_desde_utc, new DateTimeZone('UTC'));
                if ($effectiveEnd === null || $nextStart < $effectiveEnd) $effectiveEnd = $nextStart;
            }
            if ($effectiveEnd !== null && $at >= $effectiveEnd) {
                return [
                    'status' => 'EXPIRED',
                    'version_id' => (int) $effective->id,
                    'version' => (int) $effective->version_numero,
                    'effective_until_utc' => $effectiveEnd->format('Y-m-d H:i:s.u'),
                ];
            }

            $rules = $this->loadRules((int) $effective->id, $lockRows);
            if (!$this->isCompleteSnapshot($rules)) {
                return ['status' => 'INVALID_CONFIGURATION', 'version' => (int) $effective->version_numero];
            }
            $publicationQuery = Capsule::table(self::TABLE_PUBLICATION)->where('id_version', (int) $effective->id);
            if ($lockRows) $publicationQuery->lockForUpdate();
            $publication = $publicationQuery->first();
            if ($publication === null
                || (int) $publication->id_actor_usuario !== (int) $effective->publicado_por_usuario_id
                || !hash_equals((string) $publication->payload_sha256, (string) $effective->payload_sha256)) {
                return ['status' => 'INVALID_CONFIGURATION', 'version' => (int) $effective->version_numero];
            }
            return [
                'status' => 'EFFECTIVE',
                'version_id' => (int) $effective->id,
                'version' => (int) $effective->version_numero,
                'effective_from_utc' => (string) $effective->efectiva_desde_utc,
                'effective_until_utc' => $effectiveEnd?->format('Y-m-d H:i:s.u'),
                'declared_until_utc' => $effective->efectiva_hasta_utc === null ? null : (string) $effective->efectiva_hasta_utc,
                'published_by_user_id' => (int) $effective->publicado_por_usuario_id,
                'published_by_position_id' => (int) $publication->id_puesto_actor,
                'rules' => $rules,
            ];
        } catch (Throwable) {
            return ['status' => 'DEPENDENCY_UNAVAILABLE'];
        }
    }

    /** Version ends are derived from the next immutable effective start (exclusive). */
    public function history(int $workplaceId): array
    {
        if ($workplaceId < 1) return ['status' => 'INVALID_INPUT', 'items' => []];
        try {
            if (!$this->schemaAvailable()) return ['status' => 'DEPENDENCY_UNAVAILABLE', 'items' => []];
            $rows = Capsule::table(self::TABLE_VERSIONS)->where('id_localidad', $workplaceId)
                ->where('estado', 'PUBLISHED')->orderBy('version_numero')->get();
            if ($rows->isEmpty()) return ['status' => 'NOT_MIGRATED', 'items' => []];
            $items = [];
            foreach ($rows as $index => $row) {
                $next = $rows[$index + 1] ?? null;
                $publication = Capsule::table(self::TABLE_PUBLICATION)->where('id_version', (int) $row->id)->first();
                if ($publication === null || (int) $publication->id_actor_usuario !== (int) $row->publicado_por_usuario_id) {
                    return ['status' => 'INVALID_CONFIGURATION', 'items' => []];
                }
                $declaredEnd = $row->efectiva_hasta_utc === null ? null
                    : new DateTimeImmutable((string) $row->efectiva_hasta_utc, new DateTimeZone('UTC'));
                $nextStart = $next === null ? null : new DateTimeImmutable((string) $next->efectiva_desde_utc, new DateTimeZone('UTC'));
                $effectiveEnd = $declaredEnd;
                $endBySuccessor = $nextStart !== null && ($effectiveEnd === null || $nextStart < $effectiveEnd);
                if ($endBySuccessor) $effectiveEnd = $nextStart;
                $state = $effectiveEnd === null ? 'LATEST'
                    : ($endBySuccessor ? 'SUPERSEDED'
                        : ($effectiveEnd <= new DateTimeImmutable('now', new DateTimeZone('UTC')) ? 'EXPIRED' : 'SCHEDULED_EXPIRY'));
                $items[] = [
                    'version_id' => (int) $row->id,
                    'version' => (int) $row->version_numero,
                    'effective_from_utc' => (string) $row->efectiva_desde_utc,
                    'effective_until_utc' => $effectiveEnd?->format('Y-m-d H:i:s.u'),
                    'declared_until_utc' => $declaredEnd?->format('Y-m-d H:i:s.u'),
                    'status' => $state,
                    'published_by_user_id' => (int) $row->publicado_por_usuario_id,
                    'published_by_position_id' => (int) $publication->id_puesto_actor,
                ];
            }
            return ['status' => 'OK', 'items' => $items];
        } catch (Throwable) {
            return ['status' => 'DEPENDENCY_UNAVAILABLE', 'items' => []];
        }
    }

    /**
     * Resolve only which stored rule applies. It deliberately does not decide
     * whether the current actor has the M06 capability or locality scope.
     */
    public function selectEffectiveRule(int $workplaceId, DateTimeInterface $atUtc, string $action, string $incidenceType): array
    {
        $action = strtoupper(trim($action));
        $incidenceType = strtoupper(trim($incidenceType));
        if (!in_array($action, self::ACTIONS, true) || !in_array($incidenceType, self::TYPES, true)) {
            return ['status' => 'INVALID_INPUT'];
        }
        return $this->selectEffectiveRuleFromConfiguration(
            $this->readEffectiveConfiguration($workplaceId, $atUtc), $action, $incidenceType
        );
    }

    /** Select from one already-read immutable configuration snapshot. */
    public function selectEffectiveRuleFromConfiguration(array $configuration, string $action, string $incidenceType): array
    {
        $action = strtoupper(trim($action));
        $incidenceType = strtoupper(trim($incidenceType));
        if (!in_array($action, self::ACTIONS, true) || !in_array($incidenceType, self::TYPES, true)) {
            return ['status' => 'INVALID_INPUT'];
        }
        if (($configuration['status'] ?? '') !== 'EFFECTIVE') return $configuration;
        $specific = null;
        $general = null;
        foreach ($configuration['rules'] as $rule) {
            if ($rule['action'] !== $action) continue;
            if ($rule['incidence_type'] === $incidenceType) $specific = $rule;
            elseif ($rule['incidence_type'] === '*') $general = $rule;
        }
        if ($specific !== null) {
            return !empty($specific['valid'])
                ? ['status' => 'SPECIFIC', 'rule' => $specific] + $configuration
                : ['status' => 'SPECIFIC_INVALID', 'rule' => $specific] + $configuration;
        }
        if ($general === null || empty($general['valid'])) {
            return ['status' => 'GENERAL_INVALID', 'rule' => $general] + $configuration;
        }
        return ['status' => 'GENERAL', 'rule' => $general] + $configuration;
    }

    protected function authorizePublication(int $actorId, int $workplaceId): array
    {
        if ($this->authorizationFixture !== null) {
            try {
                return ($this->authorizationFixture)($actorId, $workplaceId);
            } catch (Throwable) {
                return ['allowed' => false];
            }
        }

        try {
            $authenticated = Auth::user();
            if (!Auth::check() || $authenticated === null || (int) ($authenticated->id ?? 0) !== $actorId) return ['allowed' => false];
            $user = Usuario::query()->where('id', $actorId)->where('estatus', 0)->first(['id', 'id_puesto']);
            if ($user === null) return ['allowed' => false];
            $positionId = (int) $user->id_puesto;
            if ($positionId < 1 || !ChecadorAccessService::authorize($workplaceId)['allowed']) return ['allowed' => false];
            if (!ChecadorV2PermissionService::allows($actorId, $positionId, ChecadorV2PermissionService::INCIDENCE_CONFIGURE)) {
                return ['allowed' => false];
            }

            // Capture the exact effective row used by the existing user-over-position ACL.
            $grant = Capsule::table('op_rh_v2_permission_grants')->where('permission_key', ChecadorV2PermissionService::INCIDENCE_CONFIGURE)
                ->where('principal_type', 'USER')->where('principal_id', $actorId)->first();
            $principalType = 'USER';
            $principalId = $actorId;
            if ($grant === null) {
                $grant = Capsule::table('op_rh_v2_permission_grants')->where('permission_key', ChecadorV2PermissionService::INCIDENCE_CONFIGURE)
                    ->where('principal_type', 'POSITION')->where('principal_id', $positionId)->first();
                $principalType = 'POSITION';
                $principalId = $positionId;
            }
            if ($grant === null || (int) $grant->active !== 1 || (int) $grant->granted !== 1) return ['allowed' => false];
            $now = self::utcNow();
            if (property_exists($grant, 'valid_from_utc') && $grant->valid_from_utc !== null && (string) $grant->valid_from_utc > $now) return ['allowed' => false];
            if (property_exists($grant, 'valid_until_utc') && $grant->valid_until_utc !== null && (string) $grant->valid_until_utc <= $now) return ['allowed' => false];

            return [
                'allowed' => true,
                'position_id' => $positionId,
                'grant_id' => (int) $grant->id,
                'principal_type' => $principalType,
                'principal_id' => $principalId,
                'grant_snapshot' => [
                    'grant_id' => (int) $grant->id,
                    'permission_key' => (string) $grant->permission_key,
                    'principal_type' => $principalType,
                    'principal_id' => (int) $principalId,
                    'active' => (int) $grant->active,
                    'granted' => (int) $grant->granted,
                    'valid_from_utc' => $grant->valid_from_utc ?? null,
                    'valid_until_utc' => $grant->valid_until_utc ?? null,
                    'checked_at_utc' => $now,
                ],
                'scope_snapshot' => [
                    'locality_id' => $workplaceId,
                    'checked_at_utc' => $now,
                    'source' => 'ChecadorAccessService::authorize',
                ],
            ];
        } catch (Throwable) {
            return ['allowed' => false];
        }
    }

    /** @return list<array{action:string,incidence_type:string,mode:string,position_ids:list<int>,user_ids:list<int>}> */
    protected function normalizeRules(array $rules): array
    {
        if (!array_is_list($rules) || count($rules) > count(self::ACTIONS) * (count(self::ACTIVE_TYPES) + 1)) {
            throw new \DomainException('invalid_rules');
        }
        $normalized = [];
        $keys = [];
        foreach ($rules as $input) {
            if (!is_array($input)) throw new \DomainException('invalid_rules');
            $action = strtoupper(trim((string) ($input['action'] ?? '')));
            $type = strtoupper(trim((string) ($input['incidence_type'] ?? '*')));
            $type = $type === '' ? '*' : $type;
            $mode = strtoupper(trim((string) ($input['mode'] ?? '')));
            if (!in_array($action, self::ACTIONS, true) || ($type !== '*' && !in_array($type, self::ACTIVE_TYPES, true))
                || !in_array($mode, ['POSITION', 'USER', 'POSITION_AND_USER'], true)) {
                throw new \DomainException('invalid_rules');
            }
            $key = $action . ':' . $type;
            if (isset($keys[$key])) throw new \DomainException('duplicate_rule');
            $keys[$key] = true;
            $positionIds = self::positiveUniqueIds($input['position_ids'] ?? []);
            $userIds = self::positiveUniqueIds($input['user_ids'] ?? []);
            $hasPositions = $positionIds !== [];
            $hasUsers = $userIds !== [];
            if (($mode === 'POSITION' && (!$hasPositions || $hasUsers))
                || ($mode === 'USER' && (!$hasUsers || $hasPositions))
                || ($mode === 'POSITION_AND_USER' && (!$hasPositions || !$hasUsers))) {
                throw new \DomainException('invalid_selections');
            }
            $normalized[] = [
                'action' => $action, 'incidence_type' => $type, 'mode' => $mode,
                'position_ids' => $positionIds, 'user_ids' => $userIds,
            ];
        }
        foreach (self::ACTIONS as $action) {
            if (!isset($keys[$action . ':*'])) throw new \DomainException('initial_configuration_incomplete');
        }
        usort($normalized, static fn(array $a, array $b): int => [$a['action'], $a['incidence_type']] <=> [$b['action'], $b['incidence_type']]);
        return $normalized;
    }

    protected function assertSelectionsExistAndAreActive(array $rules): void
    {
        $positions = [];
        $users = [];
        foreach ($rules as $rule) {
            foreach ($rule['position_ids'] as $id) $positions[$id] = true;
            foreach ($rule['user_ids'] as $id) $users[$id] = true;
        }
        if ($positions !== []) {
            $ids = array_map('intval', array_keys($positions));
            $count = RhPuestos::query()->whereIn('id', $ids)->where('status', 1)->count();
            if ($count !== count($ids)) throw new \DomainException('invalid_selections');
        }
        if ($users !== []) {
            $ids = array_map('intval', array_keys($users));
            $count = Usuario::query()->whereIn('id', $ids)->where('estatus', 0)->count();
            if ($count !== count($ids)) throw new \DomainException('invalid_selections');
        }
    }

    /** @return list<array<string,mixed>> */
    private function loadRules(int $versionId, bool $lockRows = false): array
    {
        $items = [];
        $rulesQuery = Capsule::table(self::TABLE_RULES)->where('id_version', $versionId)
            ->orderBy('accion')->orderBy('tipo_incidencia');
        if ($lockRows) $rulesQuery->lockForUpdate();
        $rules = $rulesQuery->get();
        foreach ($rules as $rule) {
            $id = (int) $rule->id;
            $positionsQuery = Capsule::table(self::TABLE_POSITIONS)->where('id_rule', $id)->orderBy('id_puesto');
            $usersQuery = Capsule::table(self::TABLE_USERS)->where('id_rule', $id)->orderBy('id_usuario');
            if ($lockRows) {
                $positionsQuery->lockForUpdate();
                $usersQuery->lockForUpdate();
            }
            $positions = $positionsQuery->pluck('id_puesto')->map(static fn($v): int => (int) $v)->all();
            $users = $usersQuery->pluck('id_usuario')->map(static fn($v): int => (int) $v)->all();
            $item = [
                'action' => (string) $rule->accion,
                'incidence_type' => (string) $rule->tipo_incidencia,
                'mode' => (string) $rule->modalidad,
                'position_ids' => $positions,
                'user_ids' => $users,
            ];
            $item['valid'] = $this->ruleIsValid($item);
            $items[] = $item;
        }
        return $items;
    }

    private function isCompleteSnapshot(array $rules): bool
    {
        $general = [];
        foreach ($rules as $rule) {
            if (($rule['incidence_type'] ?? null) === '*') {
                if (isset($general[(string) ($rule['action'] ?? '')]) || empty($rule['valid'])) return false;
                $general[(string) $rule['action']] = true;
            }
        }
        return count($general) === count(self::ACTIONS) && array_diff(self::ACTIONS, array_keys($general)) === [];
    }

    private function ruleIsValid(array $rule): bool
    {
        $positions = $rule['position_ids'] ?? [];
        $users = $rule['user_ids'] ?? [];
        return match ($rule['mode'] ?? '') {
            'POSITION' => count($positions) > 0 && count($users) === 0,
            'USER' => count($users) > 0 && count($positions) === 0,
            'POSITION_AND_USER' => count($users) > 0 && count($positions) > 0,
            default => false,
        };
    }

    private function schemaAvailable(): bool
    {
        foreach ([self::TABLE_VERSIONS, self::TABLE_CONTROL, self::TABLE_RULES, self::TABLE_POSITIONS,
            self::TABLE_USERS, self::TABLE_PUBLICATION, self::TABLE_AUTH_EVIDENCE, self::TABLE_EVIDENCE_REVISIONS] as $table) {
            if (!Capsule::schema()->hasTable($table)) return false;
        }
        return Capsule::schema()->hasColumn('op_rh_v2_incidencias_revisiones', 'id_m06_responsibility_version')
            && Capsule::schema()->hasColumn('op_rh_v2_incidencias_revisiones', 'id_m06_authorization_evidence')
            && Capsule::schema()->hasColumn(self::TABLE_VERSIONS, 'efectiva_hasta_utc');
    }

    /** @return list<int> */
    private static function positiveUniqueIds(mixed $values): array
    {
        if (!is_array($values)) throw new \DomainException('invalid_selections');
        $ids = [];
        foreach ($values as $value) {
            if (!is_int($value) || $value < 1 || isset($ids[$value])) throw new \DomainException('invalid_selections');
            $ids[$value] = true;
        }
        $result = array_map('intval', array_keys($ids));
        sort($result, SORT_NUMERIC);
        return $result;
    }

    protected static function parseUtc(string $value): DateTimeImmutable
    {
        try {
            $parsed = new DateTimeImmutable($value);
            if ($parsed->getOffset() !== 0 || !preg_match('/(?:Z|\+00:00|\+0000)$/i', trim($value))) {
                throw new \DomainException('invalid_effective_date');
            }
            return $parsed->setTimezone(new DateTimeZone('UTC'));
        } catch (\DomainException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new \DomainException('invalid_effective_date');
        }
    }

    private static function utcNow(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
    }

    private static function failure(string $error): array
    {
        $allowed = [
            'invalid_input', 'permission_denied', 'permission_evidence_unavailable', 'self_assignment_denied',
            'invalid_effective_date', 'invalid_rules', 'duplicate_rule', 'invalid_selections',
            'initial_configuration_incomplete', 'idempotency_key_conflict', 'version_conflict',
            'effective_date_overlap', 'control_unavailable', 'responsibility_persistence_unavailable',
        ];
        return ['ok' => false, 'error' => in_array($error, $allowed, true) ? $error : 'responsibility_persistence_unavailable'];
    }
}
