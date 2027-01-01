<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Models\Operativo\RhPersonal;
use App\Models\Operativo\TokenTelegram;
use App\Models\Usuario;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Capsule\Manager as Capsule;
use RuntimeException;
use Throwable;

/** Portal-owned administration of per-worker remote-attendance authorizations. */
final class ChecadorRemoteAttendanceService
{
    public const PERMISSION = ChecadorV2PermissionService::REMOTE_ATTENDANCE_MANAGE;
    public const AUTH_TABLE = 'op_rh_v2_portal_remote_attendance_authorizations';
    public const AUDIT_TABLE = 'op_rh_v2_portal_remote_attendance_authorization_audit';
    private const IDENTITY_TABLE = 'op_rh_v2_portal_worker_identity';
    private const IDENTITY_AUDIT_TABLE = 'op_rh_v2_portal_worker_identity_audit';
    private const PAGE_LENGTHS = [10, 25, 50, 100];
    private const DIRECTORY_STATUS_FILTERS = ['', 'UNLINKED', 'TELEGRAM_PENDING', 'SCHEDULE_PENDING', 'AUTH_PENDING', 'ENABLED', 'REVOKED_EXPIRED'];
    private const REQUIRED_TRIGGERS = [
        'trg_remote04_authorization_before_insert',
        'trg_remote04_authorization_before_update',
        'trg_remote04_authorization_before_delete',
        'trg_remote04_authorization_after_insert_audit',
        'trg_remote04_authorization_after_update_audit',
        'trg_remote04_audit_before_update',
        'trg_remote04_audit_before_delete',
    ];

    /** @var callable(int,int):?array */
    private $permissionResolver;
    /** @var callable(int):array */
    private $scopeResolver;
    /** @var callable(int,string,string):array */
    private $rosterResolver;
    /** @var callable(int,?string):?string */
    private $timezoneResolver;
    /** @var callable():DateTimeImmutable */
    private $utcClock;
    private ChecadorPortalWorkerIdentityService $identityService;

    /** Test seams isolate only authorization/time/roster resolution; production defaults remain institutional. */
    public function __construct(
        ?callable $permissionResolver = null,
        ?callable $scopeResolver = null,
        ?callable $rosterResolver = null,
        ?callable $timezoneResolver = null,
        ?callable $utcClock = null,
        ?ChecadorPortalWorkerIdentityService $identityService = null
    ) {
        $this->permissionResolver = $permissionResolver ?? fn(int $actorId, int $workplaceId): ?array =>
            $this->defaultPermission($actorId, $workplaceId);
        $this->scopeResolver = $scopeResolver ?? static fn(int $workplaceId): array =>
            ChecadorAccessService::authorizeRemoteAttendance($workplaceId > 0 ? $workplaceId : null);
        $this->rosterResolver = $rosterResolver ?? self::defaultRoster(...);
        $this->timezoneResolver = $timezoneResolver ?? self::defaultTimezone(...);
        $this->utcClock = $utcClock ?? static function (): DateTimeImmutable {
            $row = Capsule::connection('default')->selectOne('SELECT UTC_TIMESTAMP(6) AS now_utc');
            $value = is_object($row) ? (string) ($row->now_utc ?? '') : '';
            $date = self::parseDatabaseUtc($value);
            if ($date === null) throw new \RuntimeException('database_utc_unavailable');
            return $date;
        };
        $this->identityService = $identityService ?? new ChecadorPortalWorkerIdentityService();
    }

    /** @return array{ok:bool,code:string,workplaces?:array,timezone_by_workplace?:array,global_directory?:bool} */
    public function pageContext(int $actorId): array
    {
        $actor = $this->activeActor($actorId);
        if ($actor === null) return ['ok' => false, 'code' => 'permission_denied'];
        $scope = ChecadorAccessService::authorizeRemoteAttendance(null);
        if (empty($scope['allowed'])) return ['ok' => false, 'code' => 'scope_unavailable'];
        $workplaces = array_values(array_filter($scope['workplaces'] ?? [], static fn(array $item): bool => (int) ($item['id'] ?? 0) > 0));
        if ($workplaces === []) return ['ok' => false, 'code' => 'scope_unavailable'];
        $authorized = [];
        $timezones = [];
        $todayByWorkplace = [];
        foreach ($workplaces as $workplace) {
            $id = (int) $workplace['id'];
            $context = $this->authorizationContext($actorId, $id);
            if ($context === null) continue;
            $timezone = ($this->timezoneResolver)($id);
            if (!is_string($timezone) || !ChecadorOperationalPeriod::isIanaTimezone($timezone)) continue;
            $authorized[] = ['id' => $id, 'name' => (string) ($workplace['nombre'] ?? ''),
                'timezone' => $timezone, 'today_local' => (string) $context['today']];
            $timezones[$id] = $timezone;
            $todayByWorkplace[$id] = (string) $context['today'];
        }
        return $authorized === []
            ? ['ok' => false, 'code' => 'permission_denied']
            : ['ok' => true, 'code' => 'ok', 'workplaces' => $authorized,
                'timezone_by_workplace' => $timezones, 'today_by_workplace' => $todayByWorkplace,
                'schema_ready' => $this->schemaReady(),
                'technical_only' => !empty($scope['technical_only']),
                'systems_department_policy' => ChecadorAccessService::isActiveSystemsDepartmentMember($actorId),
                'global_directory' => count($authorized) === count($workplaces)
                    && ChecadorAccessService::hasGlobalRemoteDirectoryScope($actorId, $scope)];
    }

    /** Recheck the same effective remote-management permission and canonical locality scope for source-policy actions. */
    public function remoteSourcePolicyContext(int $actorId, int $workplaceId): ?array
    {
        $context = $this->authorizationContext($actorId, $workplaceId);
        return $this->canManageRemoteAuthorization($context) ? ['today_local' => (string) $context['today']] : null;
    }

    /** @return array{ok:bool,code:string,draw?:int,recordsTotal?:int,recordsFiltered?:int,data?:array,roster_message?:string} */
    public function directory(
        int $actorId,
        int $workplaceId,
        int $draw,
        int $start,
        int $length,
        string $search,
        string $orderDirection = 'asc',
        string $statusFilter = '',
        ?int $exactWorkerId = null
    ): array
    {
        $orderDirection = strtolower(trim($orderDirection));
        if ($draw < 0 || $start < 0 || $start > 10000
            || !in_array($length, self::PAGE_LENGTHS, true)
            || !in_array($orderDirection, ['asc', 'desc'], true)
            || !in_array($statusFilter, self::DIRECTORY_STATUS_FILTERS, true)) return self::failure('invalid_datatable_request');
        if ($exactWorkerId !== null && $exactWorkerId < 1) return self::failure('invalid_datatable_request');
        if ($workplaceId === 0) return $this->globalDirectory($actorId, $draw, $start, $length, $search, $orderDirection, $statusFilter, $exactWorkerId);
        $context = $this->authorizationContext($actorId, $workplaceId);
        if ($context === null) return self::failure('permission_denied');
        if (!$this->schemaReady()) return self::failure('authorization_schema_unavailable');

        $roster = ($this->rosterResolver)($workplaceId, (string) $context['timezone'], (string) $context['today']);
        if (!is_array($roster) || ($roster['status'] ?? '') !== 'ready') {
            return self::failure('roster_unavailable', (string) ($roster['message'] ?? 'No se pudo verificar el padrón activo de la localidad.'));
        }
        $workers = is_array($roster['workers'] ?? null) ? array_values($roster['workers']) : [];
        // Include active RH workers from the selected, uniquely mapped physical station even
        // when they have not yet received their first canonical assignment version.
        try {
            $physicalStationIds = $this->activePhysicalStationIdsForWorkplace($workplaceId);
            if ($physicalStationIds !== []) {
                $connection = Capsule::connection('default');
                $rhCandidates = $connection->table('op_rh_personal')->where('estado', 1)
                    ->whereIn('id_estacion', $physicalStationIds)->get(['id', 'nombre_completo', 'no_colaborador']);
                $candidateIds = $rhCandidates->map(static fn($row): int => (int) $row->id)->all();
                if ($candidateIds !== []) {
                    $nowIso = ($this->utcClock)()->format('Y-m-d\\TH:i:s.u\\Z');
                    $candidateMemberships = (new WorkerWorkplaceAssignmentResolver())->resolveAssignmentsForWorkersAndInstants(
                        $candidateIds, [$nowIso], $nowIso
                    );
                    $byId = [];
                    foreach ($workers as $row) $byId[(int) ($row['worker_id'] ?? 0)] = $row;
                    foreach ($rhCandidates as $candidate) {
                        $candidateId = (int) $candidate->id;
                        $membership = $candidateMemberships[$candidateId][0] ?? ['status' => 'DATA_INVALID', 'assignments' => []];
                        if (($membership['status'] ?? '') === 'RESOLVED_SINGLE'
                            && (int) ($membership['assignments'][0]['workplace_id'] ?? 0) !== $workplaceId) continue;
                        $byId[$candidateId] ??= ['worker_id' => $candidateId,
                            'full_name' => trim((string) $candidate->nombre_completo) ?: 'Nombre no disponible',
                            'employee_number' => $candidate->no_colaborador === null ? null : (string) $candidate->no_colaborador];
                    }
                    unset($byId[0]);
                    $workers = array_values($byId);
                }
            }
        } catch (Throwable) {
            // Preserve the verified canonical roster if the optional RH bridge lookup fails.
        }
        if ($exactWorkerId !== null) {
            $workers = array_values(array_filter($workers, static fn(array $worker): bool =>
                (int) ($worker['worker_id'] ?? 0) === $exactWorkerId));
        }
        $total = count($workers);
        $term = $exactWorkerId === null ? trim($search) : '';
        if (mb_strlen($term, 'UTF-8') > 80) return self::failure('invalid_search');
        if ($term !== '') {
            $needle = mb_strtolower($term, 'UTF-8');
            $workers = array_values(array_filter($workers, static function (array $worker) use ($needle): bool {
                return str_contains(mb_strtolower((string) ($worker['full_name'] ?? ''), 'UTF-8'), $needle)
                    || str_contains(mb_strtolower((string) ($worker['employee_number'] ?? ''), 'UTF-8'), $needle)
                    || str_contains((string) ((int) ($worker['worker_id'] ?? 0)), $needle);
            }));
        }
        usort($workers, static function (array $a, array $b) use ($orderDirection): int {
            $nameOrder = self::compareSpanishNames((string) ($a['full_name'] ?? ''), (string) ($b['full_name'] ?? ''));
            if ($orderDirection === 'desc') $nameOrder *= -1;
            return $nameOrder ?: ((int) ($a['worker_id'] ?? 0) <=> (int) ($b['worker_id'] ?? 0));
        });
        $filtered = count($workers);
        $page = $statusFilter === '' ? array_slice($workers, $start, $length) : $workers;
        $workerIds = array_values(array_unique(array_filter(array_map(static fn(array $row): int => (int) ($row['worker_id'] ?? 0), $page))));
        if ($workerIds === []) {
            return ['ok' => true, 'code' => 'ok', 'draw' => max(0, $draw), 'recordsTotal' => $total,
                'recordsFiltered' => $statusFilter === '' ? $filtered : 0, 'data' => [], 'roster_message' => (string) ($roster['message'] ?? '')];
        }

        try {
            $now = ($this->utcClock)()->format('Y-m-d H:i:s.u');
            $currentSchedules = $this->readCurrentSchedules(
                $actorId, $workplaceId, $workerIds, (string) $context['today'],
                (string) $context['timezone'], $context['actor'] ?? null
            );
            $futureCandidates = array_values(array_filter($workerIds, static fn(int $workerId): bool =>
                in_array((string) ($currentSchedules[$workerId]['status'] ?? ''), ['unassigned', 'unverified'], true)));
            $futureSchedules = [];
            if ($futureCandidates !== []) {
                $futureSchedules = $this->readNextScheduledDates($actorId, $workplaceId, $futureCandidates,
                    (string) $context['today'], (string) $context['timezone'], $context['actor'] ?? null);
            }
            $identityRows = Capsule::connection('default')->table(self::IDENTITY_TABLE . ' as i')
                ->join('tb_usuarios as u', 'u.id', '=', 'i.id_usuario')
                ->leftJoin('tb_puestos as p', 'p.id', '=', 'u.id_puesto')
                ->whereIn('i.id_personal', $workerIds)->orderByDesc('i.id')
                ->get(['i.id', 'i.id_personal', 'i.id_usuario', 'i.estado as identity_state', 'i.valido_desde_utc as identity_from',
                    'i.valido_hasta_utc as identity_until', 'u.nombre as account_name', 'u.usuario as account_username', 'u.estatus as account_status',
                    'u.id_puesto', 'p.tipo_puesto as position_name']);
            $identityByWorker = [];
            $activeIdentityByWorker = [];
            foreach ($identityRows as $row) {
                $wid = (int) $row->id_personal;
                $identityByWorker[$wid] ??= $row;
                if ((string) $row->identity_state === 'ACTIVE') $activeIdentityByWorker[$wid] = $row;
            }
            foreach ($activeIdentityByWorker as $wid => $row) $identityByWorker[$wid] = $row;
            $rhPeople = Capsule::connection('default')->table('op_rh_personal as rh')
                ->leftJoin('op_rh_puestos as rp', 'rp.id', '=', 'rh.puesto')->whereIn('rh.id', $workerIds)
                ->get(['rh.id', 'rh.id_estacion', 'rp.puesto as rh_position']);
            $rhByWorker = [];
            foreach ($rhPeople as $rh) $rhByWorker[(int) $rh->id] = $rh;
            $rhSources = self::resolveActiveRhWorkplaceSourcesForWorkers($rhPeople->all());
            $nowInstant = (new DateTimeImmutable($now, new DateTimeZone('UTC')))->format('Y-m-d\\TH:i:s.u\\Z');
            $memberships = (new WorkerWorkplaceAssignmentResolver())->resolveAssignmentsForWorkersAndInstants(
                $workerIds, [$nowInstant], $nowInstant
            );
            $futureFlags = $this->futureCanonicalAssignmentFlags($workerIds, $now);
            $workplaceName = (string) Capsule::connection('default')->table('op_rh_localidades')
                ->where('id', $workplaceId)->value('localidad');
            $identityIds = array_values(array_unique(array_map(static fn(object $row): int => (int) $row->id, array_values($identityByWorker))));
            $authorizationsByIdentity = [];
            if ($identityIds !== []) {
                foreach (Capsule::connection('default')->table(self::AUTH_TABLE . ' as a')
                    ->leftJoin('tb_usuarios as actor', 'actor.id', '=', 'a.autorizado_por_usuario_id')
                    ->whereIn('a.identity_id', $identityIds)->orderByDesc('a.id')->get([
                        'a.id', 'a.identity_id', 'a.workplace_id', 'a.estado', 'a.valido_desde_utc', 'a.valido_hasta_utc',
                        'a.autorizado_por_usuario_id', 'a.motivo', 'actor.nombre as actor_name',
                    ]) as $authorization) {
                    $authorizationsByIdentity[(int) $authorization->identity_id][] = $authorization;
                }
            }

            $data = [];
            $systemsActor = ChecadorAccessService::isActiveSystemsDepartmentMember($actorId);
            $scheduleReadDecision = ChecadorAccessService::authorizeRemoteScheduling($workplaceId, 'leer');
            $scheduleEditDecision = ChecadorAccessService::authorizeRemoteScheduling($workplaceId, 'editar');
            foreach ($page as $worker) {
                $workerId = (int) $worker['worker_id'];
                $identity = $identityByWorker[$workerId] ?? null;
                $accountId = $identity === null ? 0 : (int) $identity->id_usuario;
                $selfLinkedWorker = $identity !== null
                    && (string) $identity->identity_state === 'ACTIVE'
                    && $accountId === $actorId;
                $accountActive = $identity !== null && (int) $identity->account_status === 0;
                $identityActive = $identity !== null && (string) $identity->identity_state === 'ACTIVE';
                $telegramState = !$identityActive ? 'not_applicable' : $this->telegramState($accountId, $accountActive);
                $authorizationRows = $identity === null ? [] : ($authorizationsByIdentity[(int) $identity->id] ?? []);
                $authorization = $this->bestAuthorization($authorizationRows, $now);
                $authorizationState = $this->authorizationDisplayState($authorization, $accountActive, $telegramState, $now, $identityActive);
                $source = $rhSources[$workerId] ?? ['status' => 'SOURCE_UNAVAILABLE'];
                $membership = $memberships[$workerId][0] ?? ['status' => 'DATA_INVALID', 'assignments' => []];
                $configurationState = $this->configurationAssignmentState($membership, $source, !empty($futureFlags[$workerId]));
                $selfBridgeDenied = $configurationState === 'BRIDGE_REQUIRED' && $selfLinkedWorker && !$systemsActor;
                if ($configurationState === 'BRIDGE_REQUIRED') $authorizationState = 'UNCONFIGURED';
                $sourceMatches = ($source['status'] ?? '') === 'RESOLVED'
                    && (int) ($source['workplace_id'] ?? 0) === $workplaceId;
                if (($source['status'] ?? '') === 'RESOLVED' && !$sourceMatches) $configurationState = 'REVIEW';
                if ($sourceMatches && $configurationState === 'REVIEW'
                    && ($membership['status'] ?? '') === 'RESOLVED_SINGLE'
                    && (int) ($membership['assignments'][0]['workplace_id'] ?? 0) !== $workplaceId) {
                    $configurationState = 'REVIEW';
                }
                $canonicalAssignment = $membership['assignments'][0] ?? null;
                $scheduleMinimum = is_array($canonicalAssignment)
                    ? $this->scheduleMinimumDate($canonicalAssignment, (string) $context['timezone'], (string) $context['today'], false)
                    : (self::datePlusDays((string) $context['today'], 1) ?? (string) $context['today']);
                // Authorization ability belongs to the operator and locality, not
                // to whether this worker already has an identity row. The admin
                // flow may create/link the account before recording its first
                // authorization, so the directory must expose the actor's
                // effective capability independently of the target account.
                $actorCanAuthorizeAtWorkplace = $this->canManageRemoteAuthorization($context);
                $targetCanReceiveAuthorization = $identity === null
                    || ($identityActive && $accountActive);
                $canAuthorizeNewWindow = $actorCanAuthorizeAtWorkplace && $targetCanReceiveAuthorization
                    && ($authorization === null
                        || in_array($authorizationState, ['EXPIRED', 'REVOKED'], true)
                        || $authorization->valido_hasta_utc !== null);
                $data[] = [
                    'worker_id' => $workerId,
                    'employee_name' => (string) ($worker['full_name'] ?? 'Nombre no disponible'),
                    'employee_number' => $worker['employee_number'] === null ? '' : (string) $worker['employee_number'],
                    'workplace_id' => $workplaceId,
                    'workplace_today' => (string) $context['today'],
                    'assignment_state' => (string) ($membership['status'] ?? 'DATA_INVALID'),
                    'configuration_state' => $configurationState,
                    'configuration_message' => $selfBridgeDenied
                        ? 'Otra persona autorizada debe confirmar la localidad de este expediente.'
                        : ($configurationState === 'REVIEW'
                            ? self::rhWorkplaceIssueMessage((string) ($source['status'] ?? 'HISTORY')) : ''),
                    'rh_workplace' => $sourceMatches ? ['id' => $workplaceId, 'name' => $workplaceName,
                        'physical_station_name' => (string) ($source['physical_station_name'] ?? '')] : null,
                    'rh_position' => (string) ($rhByWorker[$workerId]->rh_position ?? ''),
                    'schedule_min_date' => $scheduleMinimum,
                    'can_configure' => $sourceMatches && in_array($configurationState, ['VERIFIED', 'BRIDGE_REQUIRED'], true)
                        && !$selfBridgeDenied,
                    'can_confirm_assignment' => $actorCanAuthorizeAtWorkplace && $configurationState === 'BRIDGE_REQUIRED' && (!$selfLinkedWorker || $systemsActor),
                    'current_schedule' => $currentSchedules[$workerId] ?? self::scheduleDisplay('unavailable'),
                    'future_schedule' => $futureSchedules[$workerId] ?? null,
                    'account_id' => $accountId ?: null,
                    'account_name' => $identity === null ? null : (string) ($identity->account_name ?? 'Cuenta no disponible'),
                    'account_username' => $identity === null ? null : (string) ($identity->account_username ?? ''),
                    'account_position' => $identity === null ? null : (string) ($identity->position_name ?? 'Puesto no disponible'),
                    'account_active' => $accountActive,
                    'telegram_state' => $telegramState,
                    'identity_id' => $identity === null ? null : (int) $identity->id,
                    'identity_state' => $identity === null ? null : (string) $identity->identity_state,
                    'can_manage_identity' => $identityActive && ($accountId !== $actorId || $systemsActor),
                    'remote_authorization_id' => $authorization === null ? null : (int) $authorization->id,
                    'remote_authorization_state' => $authorizationState,
                    'remote_valid_from_utc' => $authorization === null ? null : (string) $authorization->valido_desde_utc,
                    'remote_valid_until_utc' => $authorization === null || $authorization->valido_hasta_utc === null
                        ? null : (string) $authorization->valido_hasta_utc,
                    'authorized_by' => $authorization === null ? null : (string) ($authorization->actor_name ?? 'Usuario no disponible'),
                    'authorization_reason' => $authorization === null ? null : (string) $authorization->motivo,
                    'can_link' => !$identityActive && ($systemsActor || ($sourceMatches
                        && in_array($configurationState, ['VERIFIED', 'BRIDGE_REQUIRED'], true))),
                    'can_authorize' => in_array($configurationState, ['VERIFIED', 'BRIDGE_REQUIRED'], true)
                        && $canAuthorizeNewWindow && (!$selfLinkedWorker || $systemsActor),
                    'authorization_message' => !$systemsActor && in_array($configurationState, ['VERIFIED', 'BRIDGE_REQUIRED'], true)
                        && $canAuthorizeNewWindow && $selfLinkedWorker
                        ? 'Otra persona autorizada debe habilitar la cuenta que usas para administrar.' : '',
                    'can_revoke' => $actorCanAuthorizeAtWorkplace && $authorization !== null && (string) $authorization->estado === 'ACTIVE'
                        && (string) $authorizationState !== 'EXPIRED',
                    'can_manage_source_policy' => $actorCanAuthorizeAtWorkplace,
                    'can_read_schedule' => !empty($scheduleReadDecision['allowed']),
                    // Schedule administration is an actor + locality capability.
                    // A missing Portal3 identity must not hide the editor or make
                    // linking a prerequisite for preparing the worker's schedule.
                    'can_manage_schedule' => $configurationState === 'VERIFIED'
                        && !empty($scheduleEditDecision['allowed']),
                ];
            }
            if ($statusFilter !== '') {
                $data = array_values(array_filter($data, static fn(array $row): bool => self::matchesDirectoryStatus($row, $statusFilter)));
                $filtered = count($data);
                $data = array_slice($data, $start, $length);
            }
            return ['ok' => true, 'code' => 'ok', 'draw' => max(0, $draw), 'recordsTotal' => $total,
                'recordsFiltered' => $filtered, 'data' => $data, 'roster_message' => (string) ($roster['message'] ?? '')];
        } catch (Throwable) {
            return self::failure('directory_unavailable');
        }
    }

    /** @return array{ok:bool,code:string,workers?:array} */
    public function searchWorkers(int $actorId, int $workplaceId, string $search): array
    {
        if ($workplaceId === 0) return $this->searchWorkersGlobally($actorId, $search);
        $context = $this->authorizationContext($actorId, $workplaceId);
        if ($context === null) return self::failure('permission_denied');
        $term = trim($search);
        if (mb_strlen($term, 'UTF-8') < 2 || mb_strlen($term, 'UTF-8') > 80) return self::failure('invalid_search');
        $roster = ($this->rosterResolver)($workplaceId, (string) $context['timezone'], (string) $context['today']);
        if (!is_array($roster) || ($roster['status'] ?? '') !== 'ready') return self::failure('roster_unavailable');
        $needle = mb_strtolower($term, 'UTF-8');
        $workers = array_values(is_array($roster['workers'] ?? null) ? $roster['workers'] : []);
        try {
            $stationIds = $this->activePhysicalStationIdsForWorkplace($workplaceId);
            if ($stationIds !== []) {
                $connection = Capsule::connection('default');
                $candidates = $connection->table('op_rh_personal')->where('estado', 1)->whereIn('id_estacion', $stationIds)
                    ->get(['id', 'nombre_completo', 'no_colaborador']);
                $candidateIds = $candidates->map(static fn($row): int => (int) $row->id)->all();
                $instant = ($this->utcClock)()->format('Y-m-d\\TH:i:s.u\\Z');
                $memberships = $candidateIds === [] ? []
                    : (new WorkerWorkplaceAssignmentResolver())->resolveAssignmentsForWorkersAndInstants($candidateIds, [$instant], $instant);
                $byId = [];
                foreach ($workers as $worker) $byId[(int) ($worker['worker_id'] ?? 0)] = $worker;
                foreach ($candidates as $candidate) {
                    $id = (int) $candidate->id;
                    $membership = $memberships[$id][0] ?? ['status' => 'DATA_INVALID', 'assignments' => []];
                    if (($membership['status'] ?? '') === 'RESOLVED_SINGLE'
                        && (int) ($membership['assignments'][0]['workplace_id'] ?? 0) !== $workplaceId) continue;
                    $byId[$id] ??= ['worker_id' => $id,
                        'full_name' => trim((string) $candidate->nombre_completo) ?: 'Nombre no disponible',
                        'employee_number' => $candidate->no_colaborador === null ? null : (string) $candidate->no_colaborador];
                }
                unset($byId[0]);
                $workers = array_values($byId);
            }
        } catch (Throwable) {
            // Keep the canonical roster available; the global directory reports the RH fallback status.
        }
        $workers = array_values(array_filter($workers, static function (array $worker) use ($needle): bool {
            return str_contains(mb_strtolower((string) ($worker['full_name'] ?? ''), 'UTF-8'), $needle)
                || str_contains(mb_strtolower((string) ($worker['employee_number'] ?? ''), 'UTF-8'), $needle)
                || str_contains((string) ((int) ($worker['worker_id'] ?? 0)), $needle);
        }));
        $ids = array_map(static fn(array $worker): int => (int) ($worker['worker_id'] ?? 0), $workers);
        try {
            $linkedIds = $ids === [] ? [] : Capsule::connection('default')->table(self::IDENTITY_TABLE)
                ->where('estado', 'ACTIVE')->whereIn('id_personal', $ids)->pluck('id_personal')->map(static fn($id): int => (int) $id)->all();
        } catch (Throwable) {
            return self::failure('identity_schema_unavailable');
        }
        $linkedSet = array_fill_keys($linkedIds, true);
        $now = ($this->utcClock)();
        $people = $ids === [] ? [] : Capsule::connection('default')->table('op_rh_personal as rh')
            ->leftJoin('op_rh_puestos as rp', 'rp.id', '=', 'rh.puesto')->whereIn('rh.id', $ids)
            ->get(['rh.id', 'rh.id_estacion', 'rp.puesto as rh_position'])->all();
        $sources = self::resolveActiveRhWorkplaceSourcesForWorkers($people);
        $instant = $now->format('Y-m-d\\TH:i:s.u\\Z');
        $memberships = $ids === [] ? []
            : (new WorkerWorkplaceAssignmentResolver())->resolveAssignmentsForWorkersAndInstants($ids, [$instant], $instant);
        $futureFlags = $this->futureCanonicalAssignmentFlags($ids, $now->format('Y-m-d H:i:s.u'));
        $workplaceName = (string) Capsule::connection('default')->table('op_rh_localidades')
            ->where('id', $workplaceId)->value('localidad');
        $result = [];
        foreach ($workers as $worker) {
            $workerId = (int) ($worker['worker_id'] ?? 0);
            if ($workerId < 1 || isset($linkedSet[$workerId])) continue;
            $source = $sources[$workerId] ?? ['status' => 'SOURCE_UNAVAILABLE'];
            $membership = $memberships[$workerId][0] ?? ['status' => 'DATA_INVALID', 'assignments' => []];
            $configurationState = $this->configurationAssignmentState($membership, $source, !empty($futureFlags[$workerId]));
            if (($source['status'] ?? '') === 'RESOLVED' && (int) ($source['workplace_id'] ?? 0) !== $workplaceId) {
                $configurationState = 'REVIEW';
            }
            $workplaces = [];
            $assignment = $membership['assignments'][0] ?? null;
            $scheduleMinDate = is_array($assignment)
                ? $this->scheduleMinimumDate($assignment, (string) $context['timezone'], (string) $context['today'], false)
                : (self::datePlusDays((string) $context['today'], 1) ?? (string) $context['today']);
            if ($configurationState === 'VERIFIED' || $configurationState === 'BRIDGE_REQUIRED') {
                $workplaces[] = ['id' => $workplaceId, 'name' => $workplaceName,
                    'timezone' => (string) $context['timezone'], 'today_local' => (string) $context['today'],
                    'assignment_current' => $configurationState === 'VERIFIED',
                    'assignment_pre_bridge' => $configurationState === 'BRIDGE_REQUIRED',
                    'schedule_min_date' => $scheduleMinDate];
            }
            $workerProfile = null;
            foreach ($people as $person) if ((int) $person->id === $workerId) { $workerProfile = $person; break; }
            $result[] = ['worker_id' => $workerId, 'name' => (string) ($worker['full_name'] ?? ''),
                'employee_number' => $worker['employee_number'] === null ? '' : (string) $worker['employee_number'],
                'assignment_state' => (string) ($membership['status'] ?? 'DATA_INVALID'),
                'configuration_state' => $configurationState,
                'configuration_message' => $configurationState === 'REVIEW'
                    ? self::rhWorkplaceIssueMessage((string) ($source['status'] ?? 'HISTORY')) : '',
                'rh_workplace' => ($source['status'] ?? '') === 'RESOLVED'
                    ? ['id' => $workplaceId, 'name' => (string) ($source['workplace_name'] ?? ''),
                        'physical_station_name' => (string) ($source['physical_station_name'] ?? '')] : null,
                'rh_position' => (string) ($workerProfile->rh_position ?? ''),
                'can_configure' => in_array($configurationState, ['VERIFIED', 'BRIDGE_REQUIRED'], true),
                'can_confirm_assignment' => $configurationState === 'BRIDGE_REQUIRED',
                'schedule_min_date' => $workplaces[0]['schedule_min_date'] ?? null,
                'workplaces' => $workplaces];
            if (count($result) >= 20) break;
        }
        return ['ok' => true, 'code' => 'ok', 'workers' => $result];
    }

    /** @return array{ok:bool,code:string,data?:array} */
    public function linkExistingAccount(int $actorId, int $workplaceId, int $workerId, int $accountId, string $reason): array
    {
        if ($workplaceId === 0) {
            if ($this->globalDirectoryContext($actorId) === null) return self::failure('permission_denied');
            return $this->identityService->linkFromRemoteScreen($actorId, 0, $workerId, $accountId, $reason);
        }
        if ($this->authorizationContext($actorId, $workplaceId) === null) return self::failure('permission_denied');
        return $this->identityService->linkFromRemoteScreen($actorId, $workplaceId, $workerId, $accountId, $reason);
    }

    /** Atomically revoke the old identity and create a new active identity for the same RH worker. */
    public function replaceLinkedAccount(
        int $actorId,
        int $workplaceId,
        int $workerId,
        int $identityId,
        int $currentAccountId,
        int $accountId,
        string $reason
    ): array {
        if ($workplaceId === 0) {
            if ($this->globalDirectoryContext($actorId) === null) return self::failure('permission_denied');
        } elseif ($this->authorizationContext($actorId, $workplaceId) === null) {
            return self::failure('permission_denied');
        }
        $result = $this->identityService->replaceFromRemoteScreen(
            $actorId, $workplaceId, $workerId, $identityId, $currentAccountId, $accountId, $reason
        );
        return !empty($result['ok']) ? $result : self::failure((string) ($result['code'] ?? 'identity_write_unavailable'));
    }

    /** Revoke one active identity through the institutional append-only audit path. */
    public function unlinkLinkedAccount(
        int $actorId,
        int $workplaceId,
        int $workerId,
        int $identityId,
        int $currentAccountId,
        string $reason
    ): array {
        if ($workplaceId === 0) {
            if ($this->globalDirectoryContext($actorId) === null) return self::failure('permission_denied');
        } elseif ($this->authorizationContext($actorId, $workplaceId) === null) {
            return self::failure('permission_denied');
        }
        $result = $this->identityService->revokeFromRemoteScreen(
            $actorId, $workplaceId, $workerId, $identityId, $currentAccountId, $reason
        );
        return !empty($result['ok']) ? $result : self::failure((string) ($result['code'] ?? 'identity_write_unavailable'));
    }

    /** Create a least-privilege account and REMOTE-03 link in one transaction. */
    public function createLimitedAccount(
        int $actorId,
        int $workplaceId,
        int $workerId,
        string $username,
        string $password,
        string $passwordConfirmation,
        string $reason
    ): array {
        if ($workplaceId === 0) {
            if ($this->globalDirectoryContext($actorId) === null) return self::failure('permission_denied');
        } elseif ($this->authorizationContext($actorId, $workplaceId) === null) {
            return self::failure('permission_denied');
        }
        $result = $this->identityService->createLimitedAccountFromRemoteScreen(
            $actorId, $workplaceId, $workerId, $username, $password, $passwordConfirmation, $reason
        );
        return !empty($result['ok']) ? $result : self::failure((string) ($result['code'] ?? 'limited_account_write_unavailable'));
    }

    /** @return array{ok:bool,code:string,data?:array} */
    public function searchAccounts(int $actorId, int $workplaceId, int $workerId, string $search): array
    {
        if ($workplaceId === 0) {
            if ($this->globalDirectoryContext($actorId) === null) return self::failure('permission_denied');
        } elseif ($this->authorizationContext($actorId, $workplaceId) === null) {
            return self::failure('permission_denied');
        }
        $result = $this->identityService->searchAccountsFromRemoteScreen($actorId, $workplaceId, $workerId, $search);
        return !empty($result['ok'])
            ? ['ok' => true, 'code' => 'ok', 'data' => $result['data'] ?? []]
            : self::failure((string) ($result['code'] ?? 'account_search_unavailable'));
    }

    /**
     * Reuse the unambiguous active RH station as the source for a canonical
     * assignment. The request supplies no locality or effective date.
     */
    public function confirmWorkplaceAssignment(int $actorId, int $workerId): array
    {
        if ($workerId < 1) return self::failure('worker_unavailable');
        if (!empty(($this->scopeResolver)(0)['technical_only'])) return self::failure('permission_denied');
        $connection = Capsule::connection('default');
        try {
            if (!Capsule::schema()->hasColumns('op_rh_personal_localidad_version', [
                'id', 'worker_id', 'workplace_id', 'valid_from_utc', 'valid_to_utc',
                'recorded_at_utc', 'recorded_by', 'reason', 'supersedes_id',
            ])) return self::failure('assignment_schema_unavailable');

            return $connection->transaction(function () use ($actorId, $workerId, $connection): array {
                $worker = $connection->table('op_rh_personal')->where('id', $workerId)->where('estado', 1)
                    ->lockForUpdate()->first(['id', 'id_estacion']);
                if ($worker === null) return self::failure('worker_unavailable');

                $source = self::resolveActiveRhWorkplaceSource((int) $worker->id_estacion);
                if (($source['status'] ?? '') !== 'RESOLVED') {
                    return self::failure('rh_workplace_review', self::rhWorkplaceIssueMessage((string) ($source['status'] ?? 'INVALID')));
                }
                $workplaceId = (int) $source['workplace_id'];
                $context = $this->authorizationContext($actorId, $workplaceId, true);
                if (!$this->canManageRemoteAuthorization($context)) return self::failure('permission_denied');

                // Never let an operator write the canonical locality for their own linked employee record.
                try {
                    $selfLink = $connection->table(self::IDENTITY_TABLE)->where('id_personal', $workerId)
                        ->where('id_usuario', $actorId)->where('estado', 'ACTIVE')->exists();
                } catch (Throwable) {
                    return self::failure('identity_schema_unavailable');
                }
                if ($selfLink && !ChecadorAccessService::isActiveSystemsDepartmentMember($actorId)) {
                    return self::failure('self_assignment_denied');
                }

                $now = ($this->utcClock)();
                $nowText = $now->format('Y-m-d H:i:s.u');
                $nowIso = $now->format('Y-m-d\\TH:i:s.u\\Z');
                $resolver = new WorkerWorkplaceAssignmentResolver();
                $before = $resolver->resolveAssignments($workerId, $nowIso, $nowIso);
                if ($this->hasFutureCanonicalAssignment($workerId, $nowText)) {
                    return self::failure('rh_workplace_history_review', self::rhWorkplaceIssueMessage('HISTORY'));
                }
                if (($before['status'] ?? '') === 'RESOLVED_SINGLE'
                    && count($before['assignments'] ?? []) === 1) {
                    $existing = $before['assignments'][0];
                    if ((int) ($existing['workplace_id'] ?? 0) !== $workplaceId) {
                        return self::failure('rh_workplace_history_conflict', self::rhWorkplaceIssueMessage('MISMATCH'));
                    }
                    return $this->workplaceReadyResult($workerId, $source, $existing, $context, false, true);
                }
                if (($before['status'] ?? '') !== 'RESOLVED_NONE' || ($before['assignments'] ?? []) !== []) {
                    return self::failure('rh_workplace_history_review', self::rhWorkplaceIssueMessage('HISTORY'));
                }

                $recordReason = 'Habilitación de asistencia remota';
                $assignmentId = (new WorkerWorkplaceAssignmentVersionService())->appendVersion(
                    $workerId, $workplaceId, $nowIso, null, $actorId, $recordReason
                );
                if ($assignmentId < 1) throw new \RuntimeException('canonical_assignment_write_failed');
                $stored = $connection->table('op_rh_personal_localidad_version')->where('id', $assignmentId)->first([
                    'id', 'worker_id', 'workplace_id', 'valid_from_utc', 'valid_to_utc', 'recorded_at_utc',
                    'recorded_by', 'reason', 'supersedes_id',
                ]);
                if ($stored === null || (int) $stored->worker_id !== $workerId
                    || (int) $stored->workplace_id !== $workplaceId || $stored->valid_to_utc !== null
                    || (int) $stored->recorded_by !== $actorId || (string) $stored->reason !== $recordReason
                    || $stored->supersedes_id !== null) {
                    throw new \RuntimeException('canonical_assignment_readback_failed');
                }
                $recordedAt = self::parseDatabaseUtc((string) $stored->recorded_at_utc);
                if ($recordedAt === null) throw new \RuntimeException('canonical_assignment_timestamp_invalid');
                $after = $resolver->resolveAssignments($workerId, $nowIso,
                    $recordedAt->format('Y-m-d\\TH:i:s.u\\Z'));
                if (($after['status'] ?? '') !== 'RESOLVED_SINGLE' || count($after['assignments'] ?? []) !== 1
                    || (int) ($after['assignments'][0]['workplace_id'] ?? 0) !== $workplaceId
                    || (int) ($after['assignments'][0]['id'] ?? 0) !== $assignmentId) {
                    throw new \RuntimeException('canonical_assignment_resolution_failed');
                }
                return $this->workplaceReadyResult($workerId, $source, $after['assignments'][0], $context, true, false);
            });
        } catch (Throwable $exception) {
            $message = $exception->getMessage();
            if (str_contains($message, 'overlap') || str_contains($message, 'overlaps')) {
                return self::failure('rh_workplace_history_review', self::rhWorkplaceIssueMessage('HISTORY'));
            }
            return self::failure('assignment_write_unavailable');
        }
    }

    /** @return array{ok:bool,code:string,authorization_id?:int} */
    public function authorizeRemote(
        int $actorId,
        int $workplaceId,
        int $identityId,
        string $mode,
        string $localStart,
        string $localEnd,
        string $reason
    ): array {
        $reason = self::normalizeReason($reason);
        $mode = strtoupper(trim($mode));
        if ($identityId < 1 || $reason === null || !in_array($mode, ['PERMANENT', 'TEMPORARY'], true)) {
            return self::failure('invalid_input');
        }
        $context = $this->authorizationContext($actorId, $workplaceId);
        if (!$this->canManageRemoteAuthorization($context)) return self::failure('permission_denied');
        if (!$this->schemaReady()) return self::failure('authorization_schema_unavailable');
        $window = $this->normalizeWindow($workplaceId, $mode, $localStart, $localEnd);
        if ($window === null) return self::failure('invalid_validity');
        $connection = Capsule::connection('default');

        try {
            return $connection->transaction(function () use ($actorId, $workplaceId, $identityId, $mode, $reason, $window, $connection): array {
                $context = $this->authorizationContext($actorId, $workplaceId, true);
                if (!$this->canManageRemoteAuthorization($context)) return self::failure('permission_denied');
                $identity = $connection->table(self::IDENTITY_TABLE)->where('id', $identityId)
                    ->where('estado', 'ACTIVE')->lockForUpdate()->first();
                if ($identity === null) return self::failure('identity_unavailable');
                $account = Usuario::query()->where('id', (int) $identity->id_usuario)->where('estatus', 0)
                    ->lockForUpdate()->first(['id']);
                if ($account === null || ((int) $account->id === $actorId
                    && !ChecadorAccessService::isActiveSystemsDepartmentMember($actorId))) {
                    return self::failure('self_authorization_denied');
                }
                if (!$this->workerCurrentlyAssignedToWorkplace((int) $identity->id_personal, $workplaceId)) {
                    return self::failure('worker_out_of_scope');
                }
                $now = ($this->utcClock)()->format('Y-m-d H:i:s.u');
                $existingRows = $connection->table(self::AUTH_TABLE)->where('identity_id', $identityId)
                    ->where('estado', 'ACTIVE')->lockForUpdate()->get(['id', 'valido_desde_utc', 'valido_hasta_utc', 'motivo']);
                foreach ($existingRows as $existing) {
                    if ((string) $existing->valido_desde_utc === $window['from']
                        && ($existing->valido_hasta_utc === null ? null : (string) $existing->valido_hasta_utc) === $window['until']) {
                        if ((string) $existing->motivo !== $reason) return self::failure('authorization_conflict');
                        return ['ok' => true, 'code' => 'already_authorized', 'authorization_id' => (int) $existing->id];
                    }
                    if (self::windowsOverlap((string) $existing->valido_desde_utc,
                        $existing->valido_hasta_utc === null ? null : (string) $existing->valido_hasta_utc,
                        $window['from'], $window['until'])) {
                        return self::failure('authorization_conflict');
                    }
                }
                $evidence = $this->authorizationEvidenceJson(
                    $context, $identityId, $workplaceId, $mode, (int) $identity->id_usuario
                );
                if ($evidence === null) return self::failure('permission_denied');
                $authorizationId = (int) $connection->table(self::AUTH_TABLE)->insertGetId([
                    'identity_id' => $identityId,
                    'workplace_id' => $workplaceId,
                    'estado' => 'ACTIVE',
                    'valido_desde_utc' => $window['from'],
                    'valido_hasta_utc' => $window['until'],
                    'autorizado_por_usuario_id' => $actorId,
                    'motivo' => $reason,
                    'permission_key' => self::PERMISSION,
                    'autorizacion_json' => $evidence,
                    'creado_at_utc' => $now,
                ]);
                if ($authorizationId < 1
                    || !$connection->table(self::AUTH_TABLE)->where('id', $authorizationId)
                        ->where('identity_id', $identityId)->where('estado', 'ACTIVE')->exists()
                    || !$connection->table(self::AUDIT_TABLE)->where('authorization_id', $authorizationId)
                        ->where('event_type', 'AUTHORIZE')->exists()) {
                    throw new \RuntimeException('authorization_readback_failed');
                }
                return ['ok' => true, 'code' => 'authorized', 'authorization_id' => $authorizationId];
            });
        } catch (Throwable) {
            return self::failure('authorization_write_unavailable');
        }
    }

    /** @return array{ok:bool,code:string} */
    public function revokeRemote(int $actorId, int $workplaceId, int $authorizationId, string $reason): array
    {
        $reason = self::normalizeReason($reason);
        if ($authorizationId < 1 || $reason === null) return self::failure('invalid_input');
        if (!$this->canManageRemoteAuthorization($this->authorizationContext($actorId, $workplaceId))) return self::failure('permission_denied');
        if (!$this->schemaReady()) return self::failure('authorization_schema_unavailable');
        $connection = Capsule::connection('default');
        try {
            return $connection->transaction(function () use ($actorId, $workplaceId, $authorizationId, $reason, $connection): array {
                $context = $this->authorizationContext($actorId, $workplaceId, true);
                if (!$this->canManageRemoteAuthorization($context)) return self::failure('permission_denied');
                $authorization = $connection->table(self::AUTH_TABLE)->where('id', $authorizationId)
                    ->where('workplace_id', $workplaceId)->lockForUpdate()->first();
                if ($authorization === null) return self::failure('authorization_not_found');
                if ((string) $authorization->estado === 'REVOKED') return ['ok' => true, 'code' => 'already_revoked'];
                $identity = $connection->table(self::IDENTITY_TABLE)->where('id', (int) $authorization->identity_id)
                    ->lockForUpdate()->first(['id', 'id_usuario', 'id_personal', 'estado']);
                if ($identity === null || ((int) $identity->id_usuario === $actorId
                    && !ChecadorAccessService::isActiveSystemsDepartmentMember($actorId))) {
                    return self::failure('self_authorization_denied');
                }
                $now = ($this->utcClock)()->format('Y-m-d H:i:s.u');
                if ($authorization->valido_hasta_utc !== null && (string) $authorization->valido_hasta_utc <= $now) {
                    return self::failure('authorization_expired');
                }
                $evidence = $this->authorizationEvidenceJson(
                    $context, (int) $identity->id, $workplaceId, 'REVOKE', (int) $identity->id_usuario
                );
                if ($evidence === null) return self::failure('permission_denied');
                $connection->table(self::AUTH_TABLE)->where('id', $authorizationId)->update([
                    'estado' => 'REVOKED',
                    'revocado_por_usuario_id' => $actorId,
                    'revocado_at_utc' => $now,
                    'motivo_revocacion' => $reason,
                    'autorizacion_revocacion_json' => $evidence,
                ]);
                if (!$connection->table(self::AUTH_TABLE)->where('id', $authorizationId)
                        ->where('estado', 'REVOKED')->where('revocado_por_usuario_id', $actorId)->exists()
                    || !$connection->table(self::AUDIT_TABLE)->where('authorization_id', $authorizationId)
                        ->where('event_type', 'REVOKE')->where('actor_usuario_id', $actorId)->exists()) {
                    throw new \RuntimeException('revocation_readback_failed');
                }
                return ['ok' => true, 'code' => 'revoked'];
            });
        } catch (Throwable) {
            return self::failure('authorization_write_unavailable');
        }
    }

    /** @return array{ok:bool,code:string,items?:array} */
    public function history(int $actorId, int $workplaceId, int $workerId): array
    {
        if ($this->authorizationContext($actorId, $workplaceId) === null) return self::failure('permission_denied');
        if (!$this->schemaReady()) return self::failure('authorization_schema_unavailable');
        try {
            $connection = Capsule::connection('default');
            $identityRows = $connection->table(self::IDENTITY_TABLE)->where('id_personal', $workerId)
                ->orderBy('id')->get(['id', 'id_usuario', 'valido_desde_utc', 'valido_hasta_utc']);
            $identityIds = $identityRows->map(static fn($row): int => (int) $row->id)->all();
            if ($identityIds === []) return ['ok' => true, 'code' => 'ok', 'items' => []];
            $identityById = [];
            foreach ($identityRows as $identity) $identityById[(int) $identity->id] = $identity;
            $items = [];
            $authorizationRows = $connection->table(self::AUTH_TABLE)->whereIn('identity_id', $identityIds)
                ->where('workplace_id', $workplaceId)->get(['id', 'identity_id', 'valido_desde_utc', 'valido_hasta_utc']);
            $authorizationById = [];
            foreach ($authorizationRows as $authorization) $authorizationById[(int) $authorization->id] = $authorization;
            foreach ($connection->table(self::AUDIT_TABLE . ' as a')
                ->leftJoin('tb_usuarios as actor', 'actor.id', '=', 'a.actor_usuario_id')
                ->whereIn('a.authorization_id', array_keys($authorizationById))
                ->orderByDesc('a.id')->limit(100)->get([
                    'a.id', 'a.authorization_id', 'a.event_type', 'a.actor_usuario_id', 'actor.nombre as actor_name', 'a.motivo',
                    'a.created_at_utc', 'a.before_json', 'a.after_json',
                ]) as $row) {
                $authorization = $authorizationById[(int) $row->authorization_id] ?? null;
                if ($authorization === null) continue;
                $identity = $identityById[(int) $authorization->identity_id] ?? null;
                $items[] = ['event' => (string) $row->event_type, 'actor_id' => (int) $row->actor_usuario_id,
                    'actor_name' => (string) ($row->actor_name ?? 'Usuario no disponible'), 'reason' => (string) $row->motivo,
                    'created_at_utc' => (string) $row->created_at_utc,
                    'worker_id' => $workerId, 'identity_id' => (int) $authorization->identity_id,
                    'account_id' => $identity === null ? null : (int) $identity->id_usuario,
                    'authorization_id' => (int) $row->authorization_id,
                    'valid_from_utc' => (string) $authorization->valido_desde_utc,
                    'valid_until_utc' => $authorization->valido_hasta_utc === null ? null : (string) $authorization->valido_hasta_utc,
                    'before' => json_decode((string) $row->before_json, true) ?: [],
                    'after' => json_decode((string) $row->after_json, true) ?: []];
            }
            foreach ($connection->table(self::IDENTITY_AUDIT_TABLE . ' as a')
                ->leftJoin('tb_usuarios as actor', 'actor.id', '=', 'a.actor_usuario_id')
                ->whereIn('a.identity_id', $identityIds)->orderByDesc('a.id')->limit(100)->get([
                    'a.identity_id', 'a.event_type', 'a.actor_usuario_id', 'actor.nombre as actor_name',
                    'a.motivo', 'a.created_at_utc', 'a.before_json', 'a.after_json',
                ]) as $row) {
                $identity = $identityById[(int) $row->identity_id] ?? null;
                $before = json_decode((string) $row->before_json, true) ?: [];
                $after = json_decode((string) $row->after_json, true) ?: [];
                $items[] = [
                    'event' => (string) $row->event_type === 'LINK' ? 'IDENTITY_LINKED' : 'IDENTITY_REVOKED',
                    'actor_id' => (int) $row->actor_usuario_id,
                    'actor_name' => (string) ($row->actor_name ?? 'Usuario no disponible'),
                    'reason' => (string) $row->motivo,
                    'created_at_utc' => (string) $row->created_at_utc,
                    'worker_id' => $workerId,
                    'identity_id' => (int) $row->identity_id,
                    'account_id' => (int) ($after['id_usuario'] ?? $before['id_usuario'] ?? $identity->id_usuario ?? 0),
                    'authorization_id' => null,
                    'valid_from_utc' => (string) ($after['valido_desde_utc'] ?? $before['valido_desde_utc'] ?? $identity->valido_desde_utc ?? ''),
                    'valid_until_utc' => $after['valido_hasta_utc'] ?? $before['valido_hasta_utc'] ?? $identity->valido_hasta_utc ?? null,
                    'before' => $before,
                    'after' => $after,
                ];
            }
            usort($items, static fn(array $a, array $b): int => strcmp((string) $b['created_at_utc'], (string) $a['created_at_utc']));
            $items = array_slice($items, 0, 100);
            return ['ok' => true, 'code' => 'ok', 'items' => $items];
        } catch (Throwable) {
            return self::failure('history_unavailable');
        }
    }

    /** Read one remotely authorized employee's M03 schedule from an effective local date. */
    public function scheduleEditor(int $actorId, int $workplaceId, int $workerId, string $effectiveStart): array
    {
        $context = $this->authorizationContext($actorId, $workplaceId);
        if ($context === null) return self::failure('permission_denied');
        if (!$this->schemaReady()) return self::failure('authorization_schema_unavailable');
        if (empty(ChecadorAccessService::authorizeRemoteScheduling($workplaceId, 'leer')['allowed'])) {
            return self::failure('schedule_read_permission_denied');
        }
        $configuration = $this->workerConfigurationContext($actorId, $workerId, $workplaceId);
        $minimumStart = in_array((string) ($configuration['state'] ?? ''), ['VERIFIED', 'BRIDGE_REQUIRED'], true)
            ? (string) ($configuration['schedule_min_date'] ?? '') : '';
        if (self::datePlusDays($minimumStart, 0) !== $minimumStart) {
            $minimumStart = self::datePlusDays((string) $context['today'], 1) ?? (string) $context['today'];
        }
        $effectiveStart = self::normalizeScheduleEditorStartDate(trim($effectiveStart), $minimumStart);
        if ($effectiveStart === null) return self::failure('invalid_schedule_period');
        $periodEnd = self::datePlusDays($effectiveStart, 6);
        $days = self::scheduleTargetDays($effectiveStart);
        if ($days === null || $periodEnd === null || $effectiveStart < (string) $context['today']) {
            return self::failure('invalid_schedule_period');
        }
        $targetDates = array_column($days, 'date');
        $preBridge = false;
        $workplaceFailure = $this->canonicalWorkplaceFailureForDates($workerId, $workplaceId, $targetDates, (string) $context['timezone']);
        if ($workplaceFailure !== null) {
            $assignmentContext = $this->workerConfigurationContext($actorId, $workerId, $workplaceId);
            if (($assignmentContext['state'] ?? '') !== 'BRIDGE_REQUIRED'
                || $effectiveStart < (string) ($assignmentContext['schedule_min_date'] ?? '')) {
                return self::failure($workplaceFailure);
            }
            $preBridge = true;
        }

        try {
            $person = Capsule::connection('default')->table('op_rh_personal')->where('id', $workerId)
                ->where('estado', 1)->first(['id', 'nombre_completo', 'no_colaborador']);
            if ($person === null) return self::failure('worker_out_of_scope');
            $authorizationGuard = function (Usuario $user, int $requested) use ($actorId, $workplaceId): bool {
                return (int) $user->id === $actorId && $requested === $workplaceId
                    && $this->authorizationContext($actorId, $workplaceId) !== null;
            };
            $read = new ChecadorWeeklyScheduleSqlReadService($authorizationGuard);
            $readerActor = $context['actor'] ?? null;
            if (!$readerActor instanceof Usuario) return self::failure('permission_denied');
            $cellsByDate = [];
            $templateById = [];
            $datesByWeek = [];
            foreach ($days as $day) $datesByWeek[ChecadorWeeklyScheduleService::monday($day['date'])][] = $day;
            foreach ($datesByWeek as $monday => $weekDays) {
                $weekWorker = [[
                    'worker_id' => $workerId,
                    'verified_dates' => array_column($weekDays, 'date'),
                    'schedule_read_status' => 'available',
                ]];
                $readResult = $read->readWeek($readerActor, $workplaceId, (string) $monday, $weekWorker);
                if (empty($readResult['ok'])) {
                    $readError = (string) ($readResult['error']['kind'] ?? 'schedule_read_unavailable');
                    ChecadorLocalDiagnosticTrace::log('schedule_sql_read_failed', ['read_error_kind' => $readError]);
                    return self::failure($readError === 'permission_denied' ? 'schedule_read_permission_denied' : 'schedule_read_unavailable');
                }
                foreach (($readResult['data']['templates'] ?? []) as $template) {
                    $templateById[(int) ($template['id'] ?? 0)] = $template;
                }
                $projection = ChecadorWeeklyScheduleService::matrix($weekWorker,
                    $readResult['data']['assignments_by_worker'] ?? [], $readResult['data']['templates_by_id'] ?? [], (string) $monday);
                $matrixWorker = $projection['workers'][0] ?? [];
                foreach ($weekDays as $day) {
                    $cell = $matrixWorker['cells'][$day['date']] ?? null;
                    if (is_array($cell) && strtoupper((string) ($cell['assignment']['tipo_asignacion'] ?? '')) === 'TEMPORAL') {
                        return self::failure('temporary_schedule_conflict');
                    }
                    if (!is_array($cell) || !in_array((string) ($cell['status'] ?? ''), ['assigned', 'rest', 'unassigned'], true)) {
                        return self::failure('assignment_conflict');
                    }
                    $cellsByDate[$day['date']] = $cell;
                }
            }
            $schedule = [];
            $expected = [];
            foreach ($days as $day) {
                $cell = $cellsByDate[$day['date']] ?? [];
                $assignment = is_array($cell['assignment'] ?? null) ? $cell['assignment'] : null;
                $expected[$day['weekday']] = $assignment === null ? 0 : (int) ($assignment['id'] ?? 0);
                $schedule[$day['weekday']] = (string) ($cell['status'] ?? '') === 'assigned'
                    ? (string) ($assignment['id_plantilla'] ?? '')
                    : ((string) ($cell['status'] ?? '') === 'rest' ? 'REST' : '');
            }
            $templateById = $this->attachRemoteScheduleMetadata($templateById, $workplaceId);
            $scheduleEditDecision = ChecadorAccessService::authorizeRemoteScheduling($workplaceId, 'editar');
            return ['ok' => true, 'code' => 'ok', 'editor' => [
                'workplace_id' => $workplaceId, 'worker_id' => $workerId,
                'worker_name' => trim((string) $person->nombre_completo) ?: 'Nombre no disponible',
                'employee_number' => $person->no_colaborador === null ? '' : (string) $person->no_colaborador,
                'effective_start_date' => $effectiveStart, 'period_start' => $effectiveStart, 'period_end' => $periodEnd,
                'today_local' => (string) $context['today'],
                'schedule_min_date' => $minimumStart,
                'assignment_pre_bridge' => $preBridge,
                'days' => $days, 'templates' => array_values($templateById),
                'schedule' => $schedule, 'expected_assignment_ids' => $expected,
                'write_enabled' => ChecadorWeeklyScheduleSqlWriteService::enabled(),
                'write_allowed' => !empty($scheduleEditDecision['allowed']),
                'write_permission_message' => empty($scheduleEditDecision['allowed'])
                    ? 'Tu perfil puede consultar el horario, pero no modificarlo. Solicita a una persona autorizada que realice el cambio.'
                    : '',
                'can_create_fixed_template' => $this->canCreateFixedTemplateAtWorkplace($actorId, $workplaceId),
            ]];
        } catch (Throwable $exception) {
            ChecadorLocalDiagnosticTrace::log('schedule_query_exception', ['exception_class' => $exception::class]);
            return self::failure('schedule_read_unavailable');
        }
    }

    /** Create a station template through the canonical M04 writer for the explicitly authorized Systems scope. */
    public function createRemoteFixedTemplate(
        int $actorId,
        int $workplaceId,
        int $workerId,
        string $periodStart,
        string $name,
        string $startTime,
        string $endTime,
        string $idempotencyKey,
        string $reason
    ): array {
        $context = $this->authorizationContext($actorId, $workplaceId);
        if ($context === null || !ChecadorAccessService::isActiveSystemsDepartmentMember($actorId)
            || !$this->canCreateFixedTemplateAtWorkplace($actorId, $workplaceId)) return self::failure('permission_denied');
        $periodStart = trim($periodStart);
        $targetDays = self::scheduleTargetDays($periodStart);
        $targetDates = $targetDays === null ? [] : array_column($targetDays, 'date');
        $name = trim($name);
        $startTime = trim($startTime);
        $endTime = trim($endTime);
        $reason = self::normalizeReason($reason);
        if ($targetDays === null || $periodStart < (string) $context['today']
            || !self::validScheduleKey($idempotencyKey)
            || $reason === null
            || $name === '' || mb_strlen($name, 'UTF-8') > 128
            || preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/D', $startTime) !== 1
            || preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/D', $endTime) !== 1
            || $startTime === $endTime
            || !$this->targetHasCanonicalWorkplaceForDates($workerId, $workplaceId, $targetDates, (string) $context['timezone'])) {
            return self::failure('invalid_template');
        }
        $actor = $context['actor'] ?? null;
        if (!$actor instanceof Usuario) return self::failure('permission_denied');
        $endOffset = $endTime < $startTime ? 1 : 0;
        $timezone = (string) $context['timezone'];
        $authorizeTemplate = function (Usuario $requestedActor, int $requestedWorkplace) use (
            $actorId, $workplaceId, $workerId, $targetDates, $timezone
        ): bool {
            return (int) $requestedActor->id === $actorId && $requestedWorkplace === $workplaceId
                && ChecadorAccessService::isActiveSystemsDepartmentMember($actorId)
                && $this->authorizationContext($actorId, $workplaceId) !== null
                && $this->canCreateFixedTemplateAtWorkplace($actorId, $workplaceId)
                && $this->targetHasCanonicalWorkplaceForDates($workerId, $workplaceId, $targetDates, $timezone);
        };
        $reader = new ChecadorShiftTemplateSqlReadService($authorizeTemplate);
        $readback = static fn(Usuario $requestedActor, string $key, int $version, int $requestedWorkplace, int $templateId): array =>
            $reader->getShiftTemplateVersion($requestedActor, $key, $version, $requestedWorkplace, $templateId, 'STATION', $requestedWorkplace);
        $writer = new ChecadorShiftTemplateSqlWriteService($authorizeTemplate, $readback);
        $result = $writer->write($actor, $workplaceId, [
            'operation' => 'create',
            'template_name' => $name,
            'template_type' => 'FIJO',
            'segments' => [[
                'ordinal' => 1,
                'tipo_segmento' => 'WORK',
                'hora_inicio_local' => $startTime,
                'hora_fin_local' => $endTime,
                'dia_offset_inicio' => 0,
                'dia_offset_fin' => $endOffset,
            ]],
            'idempotency_key' => $idempotencyKey,
            'reason' => $reason,
            'confirm_action' => '1',
        ]);
        if (empty($result['ok'])) {
            $error = (string) ($result['error'] ?? 'schedule_template_write_unavailable');
            return self::failure($error === 'permission_denied' ? 'permission_denied' : $error);
        }
        return ['ok' => true, 'code' => 'ok', 'template_id' => (int) ($result['template']['id'] ?? 0),
            'template_name' => (string) ($result['template']['nombre'] ?? $name), 'replayed' => !empty($result['replayed'])];
    }

    private function canCreateFixedTemplateAtWorkplace(int $actorId, int $workplaceId): bool
    {
        $context = $this->globalDirectoryContext($actorId);
        if ($context === null) return false;
        foreach ($context['workplaces'] as $workplace) {
            if ((int) ($workplace['id'] ?? 0) === $workplaceId) return true;
        }
        return false;
    }

    /** Resolve/create an exact station-local template through M04; no cross-workplace reuse is allowed. */
    private function resolveRemoteScheduleTemplate(
        int $actorId,
        int $workplaceId,
        int $workerId,
        array $targetDates,
        array $profile,
        string $idempotencyKey,
        string $reason,
        Usuario $actor,
        string $timezone
    ): array {
        if ((int) ($actor->id ?? 0) !== $actorId || !ChecadorAccessService::isActiveSystemsDepartmentMember($actorId)
            || $this->authorizationContext($actorId, $workplaceId) === null
            || !$this->targetHasCanonicalWorkplaceForDates($workerId, $workplaceId, $targetDates, $timezone)) {
            return self::failure('permission_denied');
        }
        $segments = $profile['segments'] ?? [];
        $metadata = $profile['source_metadata'] ?? null;
        if (!is_array($segments) || !is_array($metadata)) return self::failure('invalid_schedule');
        $existing = $this->findExactRemoteScheduleTemplate($workplaceId, $segments, $metadata);
        if ($existing > 0) return ['ok' => true, 'template_id' => $existing, 'reused' => true];
        if (!$this->canCreateFixedTemplateAtWorkplace($actorId, $workplaceId)) return self::failure('permission_denied');

        $connection = Capsule::connection('default');
        $baseName = (string) $profile['name'];
        $baseHash = hash('sha256', json_encode(['segments' => $segments, 'metadata' => $metadata], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $authorizeTemplate = function (Usuario $requestedActor, int $requestedWorkplace) use (
            $actorId, $workplaceId, $workerId, $targetDates, $timezone
        ): bool {
            return (int) $requestedActor->id === $actorId && $requestedWorkplace === $workplaceId
                && ChecadorAccessService::isActiveSystemsDepartmentMember($actorId)
                && $this->authorizationContext($actorId, $workplaceId) !== null
                && $this->canCreateFixedTemplateAtWorkplace($actorId, $workplaceId)
                && $this->targetHasCanonicalWorkplaceForDates($workerId, $workplaceId, $targetDates, $timezone);
        };
        $reader = new ChecadorShiftTemplateSqlReadService($authorizeTemplate);
        $readback = static fn(Usuario $requestedActor, string $key, int $version, int $requestedWorkplace, int $templateId): array =>
            $reader->getShiftTemplateVersion($requestedActor, $key, $version, $requestedWorkplace, $templateId, 'STATION', $requestedWorkplace);
        $writer = new ChecadorShiftTemplateSqlWriteService($authorizeTemplate, $readback);
        for ($suffix = 1; $suffix <= 20; $suffix++) {
            $name = $suffix === 1 ? $baseName : $baseName . ' (' . $suffix . ')';
            if (mb_strlen($name, 'UTF-8') > 128) return self::failure('invalid_schedule');
            $occupied = $connection->table('op_rh_v2_turnos_plantillas')->where('scope', 'STATION')
                ->where('id_estacion', $workplaceId)->where('nombre', $name)->where('es_activo', 1)->exists();
            if ($occupied) {
                $existing = $this->findExactRemoteScheduleTemplate($workplaceId, $segments, $metadata);
                if ($existing > 0) return ['ok' => true, 'template_id' => $existing, 'reused' => true];
                continue;
            }
            $templateKey = hash('sha256', $idempotencyKey . '|' . $baseHash . '|' . $name);
            $result = $writer->write($actor, $workplaceId, [
                'operation' => 'create', 'template_name' => $name, 'template_type' => 'FIJO',
                'segments' => $segments, 'source_metadata' => $metadata,
                'idempotency_key' => $templateKey,
                'reason' => $reason, 'confirm_action' => '1',
            ]);
            if (!empty($result['ok'])) {
                return ['ok' => true, 'template_id' => (int) ($result['template']['id'] ?? 0), 'reused' => false];
            }
            $error = (string) ($result['error'] ?? 'schedule_template_write_unavailable');
            if ($error === 'duplicate_template_name') {
                $existing = $this->findExactRemoteScheduleTemplate($workplaceId, $segments, $metadata);
                if ($existing > 0) return ['ok' => true, 'template_id' => $existing, 'reused' => true];
                continue;
            }
            return self::failure($error === 'permission_denied' ? $error : 'schedule_template_write_unavailable');
        }
        return self::failure('schedule_template_name_conflict');
    }

    /** Exact reuse requires the same station, segments and immutable REMOTE schedule meaning. */
    private function findExactRemoteScheduleTemplate(int $workplaceId, array $segments, array $metadata): int
    {
        $connection = Capsule::connection('default');
        $rows = $connection->table('op_rh_v2_turnos_plantillas')->where('scope', 'STATION')
            ->where('id_estacion', $workplaceId)->where('tipo_turno', 'FIJO')->where('es_activo', 1)
            ->orderByDesc('id')->get(['id', 'version']);
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $persistedSegments = $connection->table('op_rh_v2_turnos_segmentos')->where('id_plantilla', $id)
                ->orderBy('ordinal')->get(['ordinal', 'tipo_segmento', 'hora_inicio_local', 'hora_fin_local', 'dia_offset_inicio', 'dia_offset_fin'])
                ->map(static fn(object $segment): array => [
                    'ordinal' => (int) $segment->ordinal, 'tipo_segmento' => (string) $segment->tipo_segmento,
                    'hora_inicio_local' => (string) $segment->hora_inicio_local, 'hora_fin_local' => (string) $segment->hora_fin_local,
                    'dia_offset_inicio' => (int) $segment->dia_offset_inicio, 'dia_offset_fin' => (int) $segment->dia_offset_fin,
                ])->all();
            if ($persistedSegments !== $segments) continue;
            $audit = $connection->table('op_rh_v2_turnos_audit_log')->where('entity_type', 'TEMPLATE')
                ->where('entity_id', $id)->where('id_estacion', $workplaceId)
                ->where('version_plantilla', (int) $row->version)->orderByDesc('id')->value('detalle_json');
            $detail = is_string($audit) ? json_decode($audit, true) : null;
            if (!is_array($detail) || ($detail['segments'] ?? null) !== $segments) continue;
            $persistedMetadata = $detail['source_metadata'] ?? null;
            $isMeal = ($metadata['meal_segment_ordinal'] ?? null) === 2;
            if ($isMeal ? $persistedMetadata !== $metadata
                : ($persistedMetadata !== null && $persistedMetadata !== $metadata)) continue;
            return $id;
        }
        return 0;
    }

    /** Save one employee's reviewed habitual week through the canonical atomic M03 writer. */
    public function saveRemoteWorkerSchedule(int $actorId, int $workplaceId, int $workerId, array $input): array
    {
        $actorContext = $this->authorizationContext($actorId, $workplaceId);
        if ($actorContext === null) return self::failure('permission_denied');
        $reason = self::normalizeReason(is_string($input['reason'] ?? null) ? $input['reason'] : '');
        if ($reason === null) return self::failure('invalid_request');
        $writerActor = $actorContext['actor'] ?? null;
        if (!$writerActor instanceof Usuario) return self::failure('permission_denied');
        $effectiveStart = is_string($input['effective_start_date'] ?? null) ? trim($input['effective_start_date']) : '';
        $days = self::scheduleTargetDays($effectiveStart);
        $periodEnd = self::datePlusDays($effectiveStart, 6);
        if ($days === null || $periodEnd === null || $effectiveStart < (string) $actorContext['today']) {
            return self::failure('invalid_schedule_period');
        }
        $minimumStart = self::datePlusDays((string) $actorContext['today'], 1) ?? (string) $actorContext['today'];
        if ($effectiveStart < $minimumStart) {
            return self::failure('same_day_not_safe',
                'El horario puede iniciar a partir del ' . self::formatLocalDate($minimumStart) . '.');
        }
        $targetDates = array_column($days, 'date');
        $workplaceFailure = $this->canonicalWorkplaceFailureForDates($workerId, $workplaceId, $targetDates, (string) $actorContext['timezone']);
        if ($workplaceFailure !== null) {
            return self::failure($workplaceFailure);
        }
        $m03CoverageFailure = $this->canonicalM03DayCoverageFailure($workerId, $workplaceId, $targetDates, (string) $actorContext['timezone']);
        if ($m03CoverageFailure !== null) {
            $nextSafeDate = self::datePlusDays($effectiveStart, 1) ?? $minimumStart;
            return self::failure($m03CoverageFailure,
                'La adscripción no cubre el día completo desde su inicio. Primer día completo posible: '
                . self::formatLocalDate(max($minimumStart, $nextSafeDate)) . '.');
        }
        if ($this->hasActiveTemporaryOverride($workerId, $workplaceId, $targetDates)) {
            return self::failure('temporary_schedule_conflict');
        }
        $schedule = is_array($input['schedule'] ?? null) ? $input['schedule'] : [];
        $profilesByDay = is_array($input['profiles_by_day'] ?? null) ? $input['profiles_by_day'] : [];
        $expected = is_array($input['expected_assignment_ids'] ?? null) ? $input['expected_assignment_ids'] : [];
        $idempotencyKey = is_string($input['idempotency_key'] ?? null) ? trim($input['idempotency_key']) : '';
        if (!self::validScheduleKey($idempotencyKey)) return self::failure('invalid_request');
        $weekdays = ['LUNES', 'MARTES', 'MIERCOLES', 'JUEVES', 'VIERNES', 'SABADO', 'DOMINGO'];
        if (array_diff(array_keys($schedule), $weekdays) !== [] || array_diff(array_keys($expected), $weekdays) !== []
            || array_diff(array_keys($profilesByDay), $weekdays) !== []) return self::failure('invalid_schedule');
        $normalizedProfilesByDay = [];
        foreach ($weekdays as $weekday) {
            $value = is_string($schedule[$weekday] ?? null) ? trim($schedule[$weekday]) : '';
            $expectedId = filter_var($expected[$weekday] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($expectedId === false) return self::failure('invalid_schedule');
            if ($value === 'PROFILE') {
                $profile = is_array($profilesByDay[$weekday] ?? null) ? self::normalizeRemoteScheduleProfile($profilesByDay[$weekday]) : null;
                if ($profile === null) return self::failure('invalid_schedule_profile');
                $normalizedProfilesByDay[$weekday] = $profile;
                continue;
            }
            if (array_key_exists($weekday, $profilesByDay)
                || ($value !== 'REST' && filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false)) {
                return self::failure('invalid_schedule');
            }
        }
        $writeGuard = function (Usuario $actor, int $requestedWorkplace) use ($actorId, $workplaceId, $workerId, $targetDates, $actorContext): bool {
            return (int) $actor->id === $actorId && $requestedWorkplace === $workplaceId
                && $this->authorizationContext($actorId, $workplaceId) !== null
                && $this->targetHasCanonicalWorkplaceForDates($workerId, $workplaceId, $targetDates, (string) $actorContext['timezone'])
                && !$this->hasActiveTemporaryOverride($workerId, $workplaceId, $targetDates);
        };
        try {
            // M04 templates and M03 assignments share one outer transaction. The two canonical
            // writers may use nested transactions; a failed M03 readback rolls back new M04 rows too.
            $result = Capsule::connection('default')->transaction(function () use (
                $actorId, $workplaceId, $workerId, $targetDates, $normalizedProfilesByDay, $idempotencyKey,
                $writerActor, $actorContext, &$schedule, $writeGuard, $effectiveStart, $periodEnd, $reason, $expected
            ): array {
                $profileTemplateIds = [];
                foreach ($normalizedProfilesByDay as $weekday => $profile) {
                    $profileKey = hash('sha256', json_encode(['segments' => $profile['segments'], 'metadata' => $profile['source_metadata']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
                    if (!isset($profileTemplateIds[$profileKey])) {
                        $resolvedTemplate = $this->resolveRemoteScheduleTemplate(
                            $actorId, $workplaceId, $workerId, $targetDates, $profile, $idempotencyKey,
                            'Horario administrativo de asistencia remota', $writerActor, (string) $actorContext['timezone']
                        );
                        if (empty($resolvedTemplate['ok']) || (int) ($resolvedTemplate['template_id'] ?? 0) < 1) {
                            throw new RuntimeException('remote_schedule_write:' . (string) ($resolvedTemplate['error'] ?? 'schedule_template_write_unavailable'));
                        }
                        $profileTemplateIds[$profileKey] = (int) $resolvedTemplate['template_id'];
                    }
                    $schedule[$weekday] = (string) $profileTemplateIds[$profileKey];
                }

                $writer = new ChecadorWeeklyScheduleSqlWriteService(
                    $writeGuard,
                    auditAuthorization: static fn(int $locality): array =>
                        ChecadorAccessService::authorizeRemoteScheduling($locality, 'editar')
                );
                $saved = $writer->saveHabitualRoleBatch($writerActor, [
                    'workplace_id' => $workplaceId,
                    'period_start' => $effectiveStart,
                    'period_end' => $periodEnd,
                    'mode' => 'update',
                    'reason' => $reason,
                    'idempotency_key' => $idempotencyKey,
                    'workers' => [[
                        'worker_id' => $workerId,
                        'effective_start_date' => $effectiveStart,
                        'schedule' => $schedule,
                        'expected_assignment_ids' => $expected,
                    ]],
                ]);
                if (empty($saved['ok'])) {
                    throw new RuntimeException('remote_schedule_write:' . (string) ($saved['error'] ?? 'schedule_write_unavailable'));
                }
                return $saved;
            }, 1);
        } catch (Throwable $exception) {
            $error = $exception->getMessage();
            if (str_starts_with($error, 'remote_schedule_write:')) {
                $code = substr($error, strlen('remote_schedule_write:'));
                $known = ['permission_denied', 'worker_unavailable', 'membership_unverified', 'membership_conflict',
                    'assignment_conflict', 'template_not_allowed', 'invalid_template_segments', 'invalid_validity',
                    'invalid_effective_date', 'same_day_not_safe', 'journey_already_materialized', 'timezone_unresolved',
                    'stale_assignment', 'readback_mismatch', 'audit_readback_failed', 'schedule_template_write_unavailable',
                    'database_write_failed', 'concurrent_write_busy', 'idempotency_conflict'];
                return self::failure(in_array($code, $known, true) ? $code : 'schedule_write_unavailable');
            }
            return self::failure('schedule_write_unavailable');
        }
        return ['ok' => true, 'code' => 'ok', 'changed' => !empty($result['changed']), 'replayed' => !empty($result['replayed'])];
    }

    /** M03 resolves membership from local midnight; a noon-only authorization is not enough. */
    private function canonicalM03DayCoverageFailure(int $workerId, int $workplaceId, array $dates, string $timezone): ?string
    {
        if ($dates === [] || !ChecadorOperationalPeriod::isIanaTimezone($timezone)) return 'schedule_target_unavailable';
        try {
            $instants = [];
            foreach ($dates as $date) {
                if (!is_string($date) || self::datePlusDays($date, 0) !== $date) return 'schedule_target_unavailable';
                $dayTimezone = ($this->timezoneResolver)($workplaceId, $date);
                if (!is_string($dayTimezone) || !ChecadorOperationalPeriod::isIanaTimezone($dayTimezone)) return 'schedule_timezone_unavailable';
                if ($dayTimezone !== $timezone) return 'schedule_timezone_mismatch';
                $instants[$date] = (new DateTimeImmutable($date . ' 00:00:00', new DateTimeZone($dayTimezone)))
                    ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s.u\\Z');
            }
            $resolved = (new WorkerWorkplaceAssignmentResolver())->resolveAssignmentsForInstants($workerId, array_values($instants));
            if (count($resolved) !== count($dates)) return 'membership_unverified';
            foreach (array_values($dates) as $index => $date) {
                $set = $resolved[$index] ?? [];
                if (($set['status'] ?? '') !== 'RESOLVED_SINGLE' || count($set['assignments'] ?? []) !== 1) {
                    return 'membership_partial_day';
                }
                $assignment = $set['assignments'][0];
                if ((int) ($assignment['workplace_id'] ?? 0) !== $workplaceId) return 'schedule_workplace_mismatch';
                $validTo = is_string($assignment['valid_to_utc'] ?? null) ? trim($assignment['valid_to_utc']) : '';
                if ($validTo !== '') {
                    $endLocalDate = (new DateTimeImmutable($validTo, new DateTimeZone('UTC')))
                        ->setTimezone(new DateTimeZone($timezone))->format('Y-m-d');
                    if ($endLocalDate <= $date) return 'membership_partial_day';
                }
            }
            return null;
        } catch (Throwable) {
            return 'membership_unverified';
        }
    }

    /** Recheck the active RH worker's canonical workplace and timezone for every target date. */
    private function canonicalWorkplaceFailureForDates(int $workerId, int $workplaceId, array $dates, string $timezone): ?string
    {
        if ($workerId < 1 || $workplaceId < 1 || $dates === [] || count($dates) > 7
            || !ChecadorOperationalPeriod::isIanaTimezone($timezone)) return 'schedule_target_unavailable';
        try {
            $connection = Capsule::connection('default');
            if (!$connection->table('op_rh_personal')->where('id', $workerId)->where('estado', 1)->exists()) return 'worker_unavailable';
            $instants = [];
            foreach ($dates as $date) {
                if (!is_string($date) || self::datePlusDays($date, 0) !== $date) return 'schedule_target_unavailable';
                $dayTimezone = ($this->timezoneResolver)($workplaceId, $date);
                if (!is_string($dayTimezone) || !ChecadorOperationalPeriod::isIanaTimezone($dayTimezone)) return 'schedule_timezone_unavailable';
                if ($dayTimezone !== $timezone) return 'schedule_timezone_mismatch';
                $instants[] = (new DateTimeImmutable($date . ' 12:00:00', new DateTimeZone($dayTimezone)))
                    ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s.u\\Z');
            }
            $membership = (new WorkerWorkplaceAssignmentResolver())->resolveAssignmentsForInstants($workerId, $instants);
            foreach ($membership as $assignmentSet) {
                if (($assignmentSet['status'] ?? '') !== 'RESOLVED_SINGLE'
                    || count($assignmentSet['assignments'] ?? []) !== 1) return 'membership_unverified';
                if ((int) ($assignmentSet['assignments'][0]['workplace_id'] ?? 0) !== $workplaceId) return 'schedule_workplace_mismatch';
            }
            return count($membership) === count($dates) ? null : 'membership_unverified';
        } catch (Throwable) {
            return 'membership_unverified';
        }
    }

    private function targetHasCanonicalWorkplaceForDates(int $workerId, int $workplaceId, array $dates, string $timezone): bool
    {
        return $this->canonicalWorkplaceFailureForDates($workerId, $workplaceId, $dates, $timezone) === null;
    }

    /** Do not let a habitual edit be mistaken for an effective change under an active temporary override. */
    private function hasActiveTemporaryOverride(int $workerId, int $workplaceId, array $targetDates): bool
    {
        if ($workerId < 1 || $workplaceId < 1 || $targetDates === []) return true;
        $dateWeekdays = [];
        foreach ($targetDates as $date) {
            if (!is_string($date) || self::datePlusDays($date, 0) !== $date) return true;
            $weekday = ChecadorWeeklyScheduleService::weekdayFor($date);
            if ($weekday === null) return true;
            $dateWeekdays[$date] = $weekday;
        }
        try {
            $rows = Capsule::connection('default')->table('op_rh_v2_turnos_asignaciones')
                ->where('id_personal', $workerId)->where('id_estacion', $workplaceId)
                ->where('tipo_asignacion', 'TEMPORAL')->where('es_activo', 1)
                ->where('valido_desde', '<=', max(array_keys($dateWeekdays)))
                ->where(static function ($query) use ($targetDates): void {
                    $query->whereNull('valido_hasta')->orWhere('valido_hasta', '>', min($targetDates));
                })->get(['dia_semana', 'valido_desde', 'valido_hasta']);
            foreach ($rows as $row) {
                foreach ($dateWeekdays as $date => $weekday) {
                    if (strtoupper((string) $row->dia_semana) === $weekday
                        && (string) $row->valido_desde <= $date
                        && ($row->valido_hasta === null || (string) $row->valido_hasta > $date)) return true;
                }
            }
            return false;
        } catch (Throwable) {
            return true;
        }
    }

    /** Clamp an editor's initial read to the server-computed first safe date; writes still validate independently. */
    private static function normalizeScheduleEditorStartDate(string $requested, string $minimum): ?string
    {
        if (self::datePlusDays($minimum, 0) !== $minimum) return null;
        if ($requested === '') return $minimum;
        if (self::datePlusDays($requested, 0) !== $requested) return null;
        return $requested < $minimum ? $minimum : $requested;
    }

    /** Build one target occurrence for each M03 weekday, starting on or after the selected date. */
    private static function scheduleTargetDays(string $effectiveStart): ?array
    {
        if (self::datePlusDays($effectiveStart, 0) !== $effectiveStart) return null;
        $labels = ['LUNES' => 'Lunes', 'MARTES' => 'Martes', 'MIERCOLES' => 'Miércoles',
            'JUEVES' => 'Jueves', 'VIERNES' => 'Viernes', 'SABADO' => 'Sábado', 'DOMINGO' => 'Domingo'];
        $days = [];
        foreach ($labels as $weekday => $label) {
            $date = ChecadorWeeklyScheduleService::firstWeekdayOnOrAfter($weekday, $effectiveStart);
            if ($date === null) return null;
            $days[] = ['weekday' => $weekday, 'label' => $label, 'date' => $date];
        }
        return $days;
    }

    /** Batch-read today's M03 schedule for a locality; authorization is per actor/request, never cached across users. */
    private function readCurrentSchedules(
        int $actorId,
        int $workplaceId,
        array $workerIds,
        string $localDate,
        string $timezone,
        mixed $actor
    ): array {
        $unavailable = array_fill_keys($workerIds, self::scheduleDisplay('unavailable'));
        if ($workerIds === [] || !$actor instanceof Usuario || self::datePlusDays($localDate, 0) !== $localDate
            || !ChecadorOperationalPeriod::isIanaTimezone($timezone)) return $unavailable;
        $context = $this->authorizationContext($actorId, $workplaceId);
        if ($context === null || (int) ($context['actor']->id ?? 0) !== $actorId) return $unavailable;
        try {
            $instant = (new DateTimeImmutable($localDate . ' 12:00:00', new DateTimeZone($timezone)))
                ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s.u\\Z');
            $memberships = (new WorkerWorkplaceAssignmentResolver())->resolveAssignmentsForWorkersAndInstants(
                $workerIds, [$instant]
            );
            $verified = [];
            foreach ($workerIds as $workerId) {
                $assignmentSet = $memberships[$workerId][0] ?? [];
                $assignment = $assignmentSet['assignments'][0] ?? null;
                if (($assignmentSet['status'] ?? '') !== 'RESOLVED_SINGLE' || !is_array($assignment)
                    || (int) ($assignment['workplace_id'] ?? 0) !== $workplaceId) {
                    $unavailable[$workerId] = self::scheduleDisplay('unverified');
                    continue;
                }
                $verified[] = ['worker_id' => (int) $workerId, 'verified_dates' => [$localDate], 'schedule_read_status' => 'available'];
            }
            if ($verified === []) return $unavailable;
            $reader = new ChecadorWeeklyScheduleSqlReadService(fn(Usuario $user, int $requestedWorkplace): bool =>
                (int) $user->id === $actorId && $requestedWorkplace === $workplaceId
                    && $this->authorizationContext($actorId, $workplaceId) !== null);
            $monday = ChecadorWeeklyScheduleService::monday($localDate);
            if ($monday === null) return $unavailable;
            $result = $reader->readWeek($actor, $workplaceId, $monday, $verified);
            if (empty($result['ok'])) return $unavailable;
            $templatesById = $this->attachRemoteScheduleMetadata($result['data']['templates_by_id'] ?? [], $workplaceId);
            $matrix = ChecadorWeeklyScheduleService::matrix($verified, $result['data']['assignments_by_worker'] ?? [],
                $templatesById, $monday);
            foreach ($matrix['workers'] ?? [] as $projected) {
                $workerId = (int) ($projected['worker_id'] ?? 0);
                $cell = $projected['cells'][$localDate] ?? null;
                if ($workerId > 0 && is_array($cell)) $unavailable[$workerId] = self::scheduleDisplay(
                    (string) ($cell['status'] ?? 'unavailable'), $cell
                );
            }
        } catch (Throwable) {
            return $unavailable;
        }
        return $unavailable;
    }

    /** Find a real future M03 assignment for workers without a schedule today, using grouped week reads. */
    private function readNextScheduledDates(
        int $actorId,
        int $workplaceId,
        array $workerIds,
        string $localDate,
        string $timezone,
        mixed $actor
    ): array {
        if ($workerIds === [] || !$actor instanceof Usuario || self::datePlusDays($localDate, 0) !== $localDate
            || !ChecadorOperationalPeriod::isIanaTimezone($timezone)
            || $this->authorizationContext($actorId, $workplaceId) === null) return [];
        try {
            $dates = [];
            $instants = [];
            for ($offset = 1; $offset <= 30; $offset++) {
                $date = self::datePlusDays($localDate, $offset);
                if ($date === null) continue;
                $dates[] = $date;
                $instants[] = (new DateTimeImmutable($date . ' 12:00:00', new DateTimeZone($timezone)))
                    ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s.u\\Z');
            }
            if ($dates === [] || $instants === []) return [];
            $memberships = (new WorkerWorkplaceAssignmentResolver())->resolveAssignmentsForWorkersAndInstants($workerIds, $instants);
            $weeks = [];
            foreach ($workerIds as $workerId) {
                foreach ($dates as $index => $date) {
                    $set = $memberships[$workerId][$index] ?? [];
                    $assignment = $set['assignments'][0] ?? null;
                    if (($set['status'] ?? '') !== 'RESOLVED_SINGLE' || !is_array($assignment)
                        || (int) ($assignment['workplace_id'] ?? 0) !== $workplaceId) continue;
                    $monday = ChecadorWeeklyScheduleService::monday($date);
                    if ($monday === null) continue;
                    $weeks[$monday][$workerId]['worker_id'] = $workerId;
                    $weeks[$monday][$workerId]['schedule_read_status'] = 'available';
                    $weeks[$monday][$workerId]['verified_dates'][] = $date;
                }
            }
            if ($weeks === []) return [];
            $reader = new ChecadorWeeklyScheduleSqlReadService(fn(Usuario $user, int $requestedWorkplace): bool =>
                (int) $user->id === $actorId && $requestedWorkplace === $workplaceId
                    && $this->authorizationContext($actorId, $workplaceId) !== null);
            $found = [];
            foreach ($weeks as $monday => $workers) {
                $read = $reader->readWeek($actor, $workplaceId, (string) $monday, array_values($workers));
                if (empty($read['ok'])) continue;
                $templates = $this->attachRemoteScheduleMetadata($read['data']['templates_by_id'] ?? [], $workplaceId);
                $matrix = ChecadorWeeklyScheduleService::matrix(array_values($workers),
                    $read['data']['assignments_by_worker'] ?? [], $templates, (string) $monday);
                foreach ($matrix['workers'] ?? [] as $projected) {
                    $workerId = (int) ($projected['worker_id'] ?? 0);
                    foreach ($workers[$workerId]['verified_dates'] ?? [] as $date) {
                        $cell = $projected['cells'][$date] ?? null;
                        $status = (string) ($cell['status'] ?? '');
                        if (!is_array($cell) || !in_array($status, ['assigned', 'rest'], true)
                            || (string) ($found[$workerId]['status'] ?? '') === 'future_assigned') continue;
                        if ($status === 'rest') {
                            $found[$workerId] ??= ['status' => 'future_rest', 'label' => 'Descanso programado · ' . self::formatLocalDate($date), 'description' => ''];
                            continue;
                        }
                        $template = is_array($cell['template'] ?? null) ? $cell['template'] : [];
                        $display = self::scheduleDisplay('assigned', ['template' => $template]);
                        if (($display['status'] ?? '') !== 'assigned') continue;
                        $weekdayLabels = ['Monday' => 'Lunes', 'Tuesday' => 'Martes', 'Wednesday' => 'Miércoles',
                            'Thursday' => 'Jueves', 'Friday' => 'Viernes', 'Saturday' => 'Sábado', 'Sunday' => 'Domingo'];
                        $weekdayLabel = $weekdayLabels[(new DateTimeImmutable($date))->format('l')] ?? '';
                        $found[$workerId] = ['status' => 'future_assigned',
                            'label' => 'Programado · ' . $weekdayLabel . ' ' . self::formatLocalDate($date) . ' · ' . $display['label'],
                            'description' => $display['description']];
                    }
                }
            }
            return $found;
        } catch (Throwable) {
            return [];
        }
    }

    private static function formatLocalDate(string $date): string
    {
        if (self::datePlusDays($date, 0) !== $date) return 'fecha no disponible';
        return substr($date, 8, 2) . '/' . substr($date, 5, 2) . '/' . substr($date, 0, 4);
    }

    private static function formatLocalTime12(string $value): string
    {
        if (preg_match('/\A([01][0-9]|2[0-3]):([0-5][0-9])\z/D', $value, $matches) !== 1) return '';
        $hour = (int) $matches[1];
        return sprintf('%02d:%s %s', $hour % 12 ?: 12, $matches[2], $hour >= 12 ? 'PM' : 'AM');
    }

    /** @return array{status:string,label:string,description:string} */
    private static function scheduleDisplay(string $status, array $cell = []): array
    {
        if ($status === 'assigned') {
            $template = is_array($cell['template'] ?? null) ? $cell['template'] : [];
            $segments = is_array($template['segmentos'] ?? null) ? $template['segmentos'] : [];
            if ($segments === []) return ['status' => 'unverified', 'label' => 'Requiere revisión', 'description' => ''];
            $first = $segments[0];
            $last = $segments[array_key_last($segments)];
            $startRaw = substr((string) ($first['hora_inicio_local'] ?? ''), 0, 5);
            $endRaw = substr((string) ($last['hora_fin_local'] ?? ''), 0, 5);
            $start = self::formatLocalTime12($startRaw);
            $end = self::formatLocalTime12($endRaw);
            if ($start === '' || $end === '') return ['status' => 'unverified', 'label' => 'Requiere revisión', 'description' => ''];
            $overnight = (int) ($last['dia_offset_fin'] ?? 0) > (int) ($first['dia_offset_inicio'] ?? 0) || $endRaw <= $startRaw;
            $label = $start . ' – ' . $end . ($overnight ? ' · salida al día siguiente' : '');
            $breaks = array_values(array_filter($segments, static fn(array $segment): bool =>
                strtoupper((string) ($segment['tipo_segmento'] ?? '')) === 'BREAK'));
            $description = '';
            if (count($breaks) === 1) {
                $break = $breaks[0];
                $breakStart = self::formatLocalTime12(substr((string) ($break['hora_inicio_local'] ?? ''), 0, 5));
                $breakEnd = self::formatLocalTime12(substr((string) ($break['hora_fin_local'] ?? ''), 0, 5));
                $metadata = $template['remote_schedule_metadata'] ?? [];
                $isMeal = is_array($metadata) && ($metadata['purpose'] ?? '') === 'REMOTE_ATTENDANCE_SCHEDULE'
                    && (int) ($metadata['meal_segment_ordinal'] ?? 0) === (int) ($break['ordinal'] ?? -1);
                $description = ($isMeal ? 'Comida: ' : 'Pausa programada: ') . $breakStart . ' – ' . $breakEnd;
            }
            return ['status' => 'assigned', 'label' => $label, 'description' => $description];
        }
        $labels = ['rest' => 'Descanso', 'unassigned' => 'Sin horario',
            'unverified' => 'Requiere revisión', 'ambiguous' => 'Requiere revisión',
            'unavailable' => 'Horario no disponible'];
        return ['status' => $status, 'label' => $labels[$status] ?? 'Horario no disponible', 'description' => ''];
    }

    /** Attach meal meaning only to M04 templates whose immutable audit says this flow created them as a meal. */
    private function attachRemoteScheduleMetadata(array $templatesById, int $workplaceId): array
    {
        if ($templatesById === [] || $workplaceId < 1) return $templatesById;
        $ids = array_values(array_unique(array_filter(array_map('intval', array_keys($templatesById)))));
        if ($ids === []) return $templatesById;
        $latestById = [];
        foreach (Capsule::connection('default')->table('op_rh_v2_turnos_audit_log')
            ->where('entity_type', 'TEMPLATE')->where('id_estacion', $workplaceId)
            ->whereIn('entity_id', $ids)->orderByDesc('id')
            ->get(['entity_id', 'detalle_json']) as $row) {
            $id = (int) $row->entity_id;
            if (isset($latestById[$id])) continue;
            $detail = json_decode((string) ($row->detalle_json ?? ''), true);
            $metadata = is_array($detail) ? ($detail['source_metadata'] ?? null) : null;
            if (!is_array($metadata) || ($metadata['purpose'] ?? '') !== 'REMOTE_ATTENDANCE_SCHEDULE') continue;
            $ordinal = $metadata['meal_segment_ordinal'] ?? null;
            $segments = $templatesById[$id]['segmentos'] ?? [];
            if ($ordinal !== null && (!is_array($segments) || count($segments) !== 3
                || (int) ($segments[1]['ordinal'] ?? 0) !== (int) $ordinal
                || strtoupper((string) ($segments[1]['tipo_segmento'] ?? '')) !== 'BREAK')) continue;
            if ($ordinal === null && count((array) $segments) !== 1) continue;
            $latestById[$id] = ['purpose' => 'REMOTE_ATTENDANCE_SCHEDULE', 'meal_segment_ordinal' => $ordinal === null ? null : (int) $ordinal];
        }
        foreach ($latestById as $id => $metadata) $templatesById[$id]['remote_schedule_metadata'] = $metadata;
        return $templatesById;
    }

    /** Validate a direct-entry profile and compile it to the existing M04 WORK[/BREAK/WORK] contract. */
    public static function normalizeRemoteScheduleProfile(array $profile): ?array
    {
        $allowed = ['start_time', 'end_time', 'meal_enabled', 'meal_start', 'meal_end'];
        if (array_diff(array_keys($profile), $allowed) !== []) return null;
        $start = is_string($profile['start_time'] ?? null) ? trim($profile['start_time']) : '';
        $end = is_string($profile['end_time'] ?? null) ? trim($profile['end_time']) : '';
        $mealEnabled = ($profile['meal_enabled'] ?? false) === true;
        if (preg_match('/\\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\\z/D', $start) !== 1
            || preg_match('/\\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\\z/D', $end) !== 1) return null;
        $startMinute = ((int) substr($start, 0, 2) * 60) + (int) substr($start, 3, 2);
        $endMinute = ((int) substr($end, 0, 2) * 60) + (int) substr($end, 3, 2);
        $shiftMinutes = ($endMinute - $startMinute + 1440) % 1440;
        if ($shiftMinutes < 1) return null;
        $endOffset = $endMinute < $startMinute ? 1 : 0;
        $segments = [[
            'ordinal' => 1, 'tipo_segmento' => 'WORK', 'hora_inicio_local' => $start . ':00',
            'hora_fin_local' => $end . ':00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => $endOffset,
        ]];
        $mealMinutes = 0;
        $mealStart = '';
        $mealEnd = '';
        if ($mealEnabled) {
            $mealStart = is_string($profile['meal_start'] ?? null) ? trim($profile['meal_start']) : '';
            $mealEnd = is_string($profile['meal_end'] ?? null) ? trim($profile['meal_end']) : '';
            if (preg_match('/\\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\\z/D', $mealStart) !== 1
                || preg_match('/\\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\\z/D', $mealEnd) !== 1
                || $mealStart === $mealEnd) return null;
            $mealStartMinute = ((int) substr($mealStart, 0, 2) * 60) + (int) substr($mealStart, 3, 2);
            $mealEndMinute = ((int) substr($mealEnd, 0, 2) * 60) + (int) substr($mealEnd, 3, 2);
            $mealStartElapsed = ($mealStartMinute - $startMinute + 1440) % 1440;
            $mealEndElapsed = ($mealEndMinute - $startMinute + 1440) % 1440;
            if ($mealStartElapsed < 1 || $mealEndElapsed <= $mealStartElapsed || $mealEndElapsed >= $shiftMinutes) return null;
            $mealMinutes = $mealEndElapsed - $mealStartElapsed;
            $mealStartOffset = intdiv($startMinute + $mealStartElapsed, 1440);
            $mealEndOffset = intdiv($startMinute + $mealEndElapsed, 1440);
            $segments = [
                ['ordinal' => 1, 'tipo_segmento' => 'WORK', 'hora_inicio_local' => $start . ':00',
                    'hora_fin_local' => $mealStart . ':00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => $mealStartOffset],
                ['ordinal' => 2, 'tipo_segmento' => 'BREAK', 'hora_inicio_local' => $mealStart . ':00',
                    'hora_fin_local' => $mealEnd . ':00', 'dia_offset_inicio' => $mealStartOffset, 'dia_offset_fin' => $mealEndOffset],
                ['ordinal' => 3, 'tipo_segmento' => 'WORK', 'hora_inicio_local' => $mealEnd . ':00',
                    'hora_fin_local' => $end . ':00', 'dia_offset_inicio' => $mealEndOffset, 'dia_offset_fin' => $endOffset],
            ];
        }
        $name = 'Horario remoto ' . $start . '–' . $end . ($mealEnabled ? ' · comida ' . $mealStart . '–' . $mealEnd : '');
        return ['segments' => $segments, 'name' => $name, 'shift_minutes' => $shiftMinutes,
            'meal_minutes' => $mealMinutes, 'meal_enabled' => $mealEnabled,
            'source_metadata' => ['purpose' => 'REMOTE_ATTENDANCE_SCHEDULE', 'meal_segment_ordinal' => $mealEnabled ? 2 : null]];
    }

    private static function datePlusDays(string $date, int $days): ?string
    {
        if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $date) !== 1) return null;
        try {
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
            if (!$parsed || $parsed->format('Y-m-d') !== $date) return null;
            return $parsed->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
        } catch (Throwable) {
            return null;
        }
    }

    private static function validScheduleKey(string $key): bool
    {
        return preg_match('/\A[A-Za-z0-9._~-]{16,128}\z/D', $key) === 1;
    }

    private function authorizationContext(int $actorId, int $workplaceId, bool $insideTransaction = false): ?array
    {
        if ($actorId < 1 || $workplaceId < 1) return null;
        $actor = $this->activeActor($actorId, $insideTransaction);
        if ($actor === null) return null;
        $scope = ($this->scopeResolver)($workplaceId);
        if (!is_array($scope) || empty($scope['allowed'])) return null;
        $decision = ($this->permissionResolver)($actorId, $workplaceId);
        if (!is_array($decision) || empty($decision['allowed'])) return null;
        $now = ($this->utcClock)();
        $timezone = ($this->timezoneResolver)($workplaceId);
        if (!is_string($timezone) || !ChecadorOperationalPeriod::isIanaTimezone($timezone)) return null;
        $today = ChecadorOperationalPeriod::currentLocalDate($timezone, $now);
        if (!is_string($today) || $today === '') return null;
        return ['actor' => $actor, 'decision' => $decision, 'timezone' => $timezone, 'today' => $today,
            'technical_only' => !empty($scope['technical_only'])];
    }

    /**
     * The global personnel directory requires an effective remote capability
     * and the complete configured locality scope. It does not turn
     * missing/ambiguous workplace history into a valid assignment: employees
     * remain visible while locality-bound actions stay unavailable until the
     * canonical resolver returns a scope.
     */
    private function globalDirectoryContext(int $actorId): ?array
    {
        if ($actorId < 1) return null;
        $actor = $this->activeActor($actorId);
        if ($actor === null) return null;
        $decision = ($this->permissionResolver)($actorId, 0);
        if (!is_array($decision) || empty($decision['allowed'])) return null;
        $scope = ($this->scopeResolver)(0);
        if (!is_array($scope) || empty($scope['allowed'])
            || !ChecadorAccessService::hasGlobalRemoteDirectoryScope($actorId, $scope)) return null;
        $workplaces = array_values(array_filter($scope['workplaces'] ?? [], static fn($item): bool =>
            is_array($item) && (int) ($item['id'] ?? 0) > 0));
        if ($workplaces === []) return null;
        return ['actor' => $actor, 'decision' => $decision, 'scope' => $scope, 'workplaces' => $workplaces];
    }

    /** Server-side global directory; the active roster is paged before resolving canonical assignments. */
    private function globalDirectory(int $actorId, int $draw, int $start, int $length, string $search, string $orderDirection, string $statusFilter = '', ?int $exactWorkerId = null): array
    {
        if ($this->globalDirectoryContext($actorId) === null) return self::failure('permission_denied');
        if (!$this->schemaReady()) return self::failure('authorization_schema_unavailable');
        if ($start < 0 || $start > 10000 || !in_array($length, self::PAGE_LENGTHS, true)
            || !in_array($orderDirection, ['asc', 'desc'], true)) return self::failure('invalid_datatable_request');
        $term = trim($search);
        if (mb_strlen($term, 'UTF-8') > 80) return self::failure('invalid_search');

        try {
            $connection = Capsule::connection('default');
            $base = $connection->table('op_rh_personal')->where('estado', 1);
            $total = (clone $base)->count();
            $filteredQuery = clone $base;
            if ($exactWorkerId !== null) {
                $filteredQuery->where('id', $exactWorkerId);
            } elseif ($term !== '') {
                $escaped = strtr($term, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']);
                $filteredQuery->where(static function ($query) use ($escaped, $term): void {
                    if (ctype_digit($term)) $query->where('id', (int) $term)->orWhere(function ($nested) use ($escaped): void {
                        $nested->where('nombre_completo', 'like', '%' . $escaped . '%')
                            ->orWhere('no_colaborador', 'like', '%' . $escaped . '%');
                    });
                    else $query->where('nombre_completo', 'like', '%' . $escaped . '%')
                        ->orWhere('no_colaborador', 'like', '%' . $escaped . '%');
                });
            }
            $filtered = $filteredQuery->count();
            $peopleQuery = $filteredQuery->orderBy('nombre_completo', $orderDirection)->orderBy('id');
            $people = $statusFilter === '' && $exactWorkerId === null ? $peopleQuery->offset($start)->limit($length)
                ->get(['id', 'nombre_completo', 'no_colaborador', 'id_estacion', 'puesto'])
                : $peopleQuery->get(['id', 'nombre_completo', 'no_colaborador', 'id_estacion', 'puesto']);
            $workerIds = $people->map(static fn($row): int => (int) $row->id)->all();
            if ($workerIds === []) return ['ok' => true, 'code' => 'ok', 'draw' => max(0, $draw),
                'recordsTotal' => $total, 'recordsFiltered' => $statusFilter === '' ? $filtered : 0, 'data' => []];

            $now = ($this->utcClock)();
            $nowText = $now->format('Y-m-d H:i:s.u');
            $instant = $now->format('Y-m-d\\TH:i:s.u\\Z');
            $memberships = (new WorkerWorkplaceAssignmentResolver())->resolveAssignmentsForWorkersAndInstants(
                $workerIds, [$instant], $instant
            );
            $globalContext = $this->globalDirectoryContext($actorId);
            if ($globalContext === null) return self::failure('permission_denied');
            $allowedWorkplaces = [];
            $authorizationCapabilityByWorkplace = [];
            $scheduleReadCapabilityByWorkplace = [];
            $scheduleEditCapabilityByWorkplace = [];
            foreach ($globalContext['workplaces'] as $item) {
                $localityId = (int) ($item['id'] ?? 0);
                $workplaceContext = $localityId > 0 ? $this->authorizationContext($actorId, $localityId) : null;
                if ($workplaceContext !== null) {
                    $allowedWorkplaces[$localityId] = true;
                    $authorizationCapabilityByWorkplace[$localityId] = !empty($workplaceContext['decision']['allowed'])
                        && !empty($workplaceContext['decision']['validity_supported']);
                    $scheduleReadCapabilityByWorkplace[$localityId] = !empty(
                        ChecadorAccessService::authorizeRemoteScheduling($localityId, 'leer')['allowed']
                    );
                    $scheduleEditCapabilityByWorkplace[$localityId] = !empty(
                        ChecadorAccessService::authorizeRemoteScheduling($localityId, 'editar')['allowed']
                    );
                }
            }
            $membershipByWorker = [];
            foreach ($workerIds as $workerId) {
                $membership = $memberships[$workerId][0] ?? ['status' => 'DATA_INVALID', 'assignments' => []];
                $assignments = [];
                foreach ($membership['assignments'] ?? [] as $assignment) {
                    $localityId = (int) ($assignment['workplace_id'] ?? 0);
                    if ($localityId < 1 || !isset($allowedWorkplaces[$localityId])) continue;
                    $assignments[] = $assignment;
                }
                $membershipByWorker[$workerId] = ['status' => (string) ($membership['status'] ?? 'DATA_INVALID'),
                    'assignments' => $assignments];
            }
            $rhSources = self::resolveActiveRhWorkplaceSourcesForWorkers($people->all());
            $futureFlags = $this->futureCanonicalAssignmentFlags($workerIds, $nowText);
            $rhPositionByWorker = $connection->table('op_rh_personal as rh')
                ->leftJoin('op_rh_puestos as rp', 'rp.id', '=', 'rh.puesto')->whereIn('rh.id', $workerIds)
                ->pluck('rp.puesto', 'rh.id')->mapWithKeys(static fn($name, $id): array => [(int) $id => (string) ($name ?? '')])->all();
            $configurationByWorker = [];
            foreach ($workerIds as $workerId) {
                $source = $rhSources[$workerId] ?? ['status' => 'SOURCE_UNAVAILABLE'];
                if (($source['status'] ?? '') === 'RESOLVED'
                    && !isset($allowedWorkplaces[(int) ($source['workplace_id'] ?? 0)])) {
                    $source = ['status' => 'OUT_OF_SCOPE'];
                }
                $source['rh_position'] = $rhPositionByWorker[$workerId] ?? '';
                $state = $this->configurationAssignmentState($membershipByWorker[$workerId], $source,
                    !empty($futureFlags[$workerId]));
                $configurationByWorker[$workerId] = ['state' => $state, 'source' => $source,
                    'can_configure' => in_array($state, ['VERIFIED', 'BRIDGE_REQUIRED'], true),
                    'schedule_min_date' => null];
            }
            $authorizedWorkplaceIds = array_values(array_map('intval', array_keys($allowedWorkplaces)));
            $names = $authorizedWorkplaceIds === [] ? [] : $connection->table('op_rh_localidades')->whereIn('id', $authorizedWorkplaceIds)
                ->pluck('localidad', 'id')->mapWithKeys(static fn($name, $id): array => [(int) $id => (string) $name])->all();
            $assignmentActorIds = [];
            foreach ($membershipByWorker as $membership) {
                foreach ($membership['assignments'] as $assignment) {
                    $recordedBy = (int) ($assignment['recorded_by'] ?? 0);
                    if ($recordedBy > 0) $assignmentActorIds[$recordedBy] = $recordedBy;
                }
            }
            $assignmentActorNames = $assignmentActorIds === [] ? [] : $connection->table('tb_usuarios')
                ->whereIn('id', array_values($assignmentActorIds))->pluck('nombre', 'id')
                ->mapWithKeys(static fn($name, $id): array => [(int) $id => (string) $name])->all();
            $timezoneByWorkplace = [];
            foreach ($authorizedWorkplaceIds as $localityId) {
                $zone = ($this->timezoneResolver)($localityId);
                if (is_string($zone) && ChecadorOperationalPeriod::isIanaTimezone($zone)) {
                    $timezoneByWorkplace[$localityId] = $zone;
                }
            }
            foreach ($configurationByWorker as $workerId => &$configuration) {
                if ($configuration['state'] !== 'BRIDGE_REQUIRED') continue;
                $localityId = (int) ($configuration['source']['workplace_id'] ?? 0);
                $zone = $timezoneByWorkplace[$localityId] ?? null;
                if (!is_string($zone)) {
                    $configuration['state'] = 'REVIEW';
                    $configuration['can_configure'] = false;
                    $configuration['source'] = ['status' => 'TIMEZONE_UNAVAILABLE'];
                    continue;
                }
                $localToday = $now->setTimezone(new DateTimeZone($zone))->format('Y-m-d');
                $configuration['schedule_min_date'] = self::datePlusDays($localToday, 1) ?? $localToday;
            }
            unset($configuration);
            $todayByWorkplace = [];
            $scheduleWorkerIdsByWorkplace = [];
            foreach ($membershipByWorker as $workerId => $membership) {
                foreach ($membership['assignments'] as $assignment) {
                    $localityId = (int) ($assignment['workplace_id'] ?? 0);
                    if ($localityId < 1 || !isset($timezoneByWorkplace[$localityId])) continue;
                    $zone = new DateTimeZone($timezoneByWorkplace[$localityId]);
                    $localDate = $now->setTimezone($zone)->format('Y-m-d');
                    $todayByWorkplace[$localityId] = $localDate;
                    $scheduleWorkerIdsByWorkplace[$localityId][] = (int) $workerId;
                }
            }
            foreach ($configurationByWorker as $workerId => $configuration) {
                if ($configuration['state'] !== 'BRIDGE_REQUIRED') continue;
                $localityId = (int) ($configuration['source']['workplace_id'] ?? 0);
                if ($localityId < 1 || !isset($allowedWorkplaces[$localityId])
                    || !isset($timezoneByWorkplace[$localityId])) continue;
                $zone = new DateTimeZone($timezoneByWorkplace[$localityId]);
                $todayByWorkplace[$localityId] ??= $now->setTimezone($zone)->format('Y-m-d');
                $scheduleWorkerIdsByWorkplace[$localityId][] = (int) $workerId;
            }
            $currentSchedulesByWorkplace = [];
            foreach ($scheduleWorkerIdsByWorkplace as $localityId => $scheduleWorkerIds) {
                $currentSchedulesByWorkplace[$localityId] = $this->readCurrentSchedules(
                    $actorId, (int) $localityId, array_values(array_unique($scheduleWorkerIds)),
                    (string) ($todayByWorkplace[$localityId] ?? ''), (string) ($timezoneByWorkplace[$localityId] ?? ''),
                    $globalContext['actor'] ?? null
                );
            }
            $futureSchedulesByWorkplace = [];
            foreach ($scheduleWorkerIdsByWorkplace as $localityId => $scheduleWorkerIds) {
                $candidates = array_values(array_filter(array_unique(array_map('intval', $scheduleWorkerIds)),
                    static fn(int $workerId): bool =>
                        in_array((string) ($currentSchedulesByWorkplace[$localityId][$workerId]['status'] ?? ''),
                            ['unassigned', 'unverified'], true)));
                if ($candidates === []) continue;
                $futureSchedulesByWorkplace[$localityId] = $this->readNextScheduledDates(
                    $actorId, (int) $localityId, $candidates,
                    (string) ($todayByWorkplace[$localityId] ?? ''),
                    (string) ($timezoneByWorkplace[$localityId] ?? ''),
                    $globalContext['actor'] ?? null
                );
            }

            $identityRows = $connection->table(self::IDENTITY_TABLE . ' as i')
                ->join('tb_usuarios as u', 'u.id', '=', 'i.id_usuario')
                ->leftJoin('tb_puestos as p', 'p.id', '=', 'u.id_puesto')
                ->whereIn('i.id_personal', $workerIds)->orderByDesc('i.id')->get([
                    'i.id', 'i.id_personal', 'i.id_usuario', 'i.estado as identity_state', 'u.nombre as account_name', 'u.usuario as account_username',
                    'u.estatus as account_status', 'u.id_puesto', 'p.tipo_puesto as position_name',
                ]);
            $identityByWorker = [];
            foreach ($identityRows as $row) {
                $workerId = (int) $row->id_personal;
                $identityByWorker[$workerId] ??= $row;
                if ((string) $row->identity_state === 'ACTIVE') $identityByWorker[$workerId] = $row;
            }
            $identityIds = array_values(array_unique(array_map(static fn(object $row): int => (int) $row->id,
                array_values($identityByWorker))));
            $authByIdentity = [];
            if ($identityIds !== []) {
                foreach ($connection->table(self::AUTH_TABLE . ' as a')
                    ->leftJoin('tb_usuarios as actor', 'actor.id', '=', 'a.autorizado_por_usuario_id')
                    ->whereIn('a.identity_id', $identityIds)->whereIn('a.workplace_id', array_keys($allowedWorkplaces))
                    ->orderByDesc('a.id')->get(['a.id', 'a.identity_id', 'a.workplace_id', 'a.estado',
                        'a.valido_desde_utc', 'a.valido_hasta_utc', 'a.motivo', 'actor.nombre as actor_name']) as $authorization) {
                    $authByIdentity[(int) $authorization->identity_id][(int) $authorization->workplace_id][] = $authorization;
                }
            }

            $data = [];
            $systemsActor = ChecadorAccessService::isActiveSystemsDepartmentMember($actorId);
            foreach ($people as $person) {
                $workerId = (int) $person->id;
                $identity = $identityByWorker[$workerId] ?? null;
                $accountId = $identity === null ? 0 : (int) $identity->id_usuario;
                $accountActive = $identity !== null && (int) $identity->account_status === 0;
                $identityActive = $identity !== null && (string) $identity->identity_state === 'ACTIVE';
                $selfLinkedWorker = $identityActive && $accountId === $actorId;
                $selfBridgeDenied = $configurationByWorker[$workerId]['state'] === 'BRIDGE_REQUIRED'
                    && $selfLinkedWorker && !$systemsActor;
                $telegramState = !$identityActive ? 'not_applicable' : $this->telegramState($accountId, $accountActive);
                $assigned = [];
                $currentAssignments = [];
                foreach ($membershipByWorker[$workerId]['assignments'] as $assignment) {
                    $localityId = (int) ($assignment['workplace_id'] ?? 0);
                    if ($localityId > 0) $currentAssignments[$localityId] = $assignment;
                }
                $identityAuthRows = $identity === null ? [] : ($authByIdentity[(int) $identity->id] ?? []);
                $displayWorkplaceIds = array_values(array_unique(array_merge(
                    array_keys($currentAssignments), array_keys($identityAuthRows)
                )));
                if ($configurationByWorker[$workerId]['state'] === 'BRIDGE_REQUIRED') {
                    $candidateWorkplaceId = (int) ($configurationByWorker[$workerId]['source']['workplace_id'] ?? 0);
                    if ($candidateWorkplaceId > 0 && isset($allowedWorkplaces[$candidateWorkplaceId])) {
                        $displayWorkplaceIds[] = $candidateWorkplaceId;
                    }
                }
                $displayWorkplaceIds = array_values(array_unique($displayWorkplaceIds));
                sort($displayWorkplaceIds, SORT_NUMERIC);
                foreach ($displayWorkplaceIds as $workplaceId) {
                    if (!isset($allowedWorkplaces[$workplaceId])) continue;
                    $assignmentCurrent = isset($currentAssignments[$workplaceId]);
                    $bridgeCandidate = !$assignmentCurrent
                        && $configurationByWorker[$workerId]['state'] === 'BRIDGE_REQUIRED'
                        && (int) ($configurationByWorker[$workerId]['source']['workplace_id'] ?? 0) === $workplaceId;
                    $authorization = $identity === null ? null : $this->bestAuthorization(
                        $identityAuthRows[$workplaceId] ?? [], $nowText
                    );
                    $authState = $this->authorizationDisplayState($authorization, $accountActive, $telegramState, $nowText, $identityActive);
                    $actorCanAuthorizeAtWorkplace = !empty($authorizationCapabilityByWorkplace[$workplaceId]);
                    $targetCanReceiveAuthorization = $identity === null
                        || ($identityActive && $accountActive);
                    $canAuthorizeAtWorkplace = $actorCanAuthorizeAtWorkplace && $targetCanReceiveAuthorization
                        && (!$selfLinkedWorker || $systemsActor)
                        && ($authorization === null
                            || in_array($authState, ['EXPIRED', 'REVOKED'], true)
                            || $authorization->valido_hasta_utc !== null);
                    $assigned[] = ['id' => $workplaceId, 'name' => $names[$workplaceId] ?? 'Localidad no disponible',
                        'timezone' => $timezoneByWorkplace[$workplaceId] ?? null,
                        'today_local' => $todayByWorkplace[$workplaceId] ?? null,
                        'current_schedule' => $currentSchedulesByWorkplace[$workplaceId][$workerId]
                            ?? self::scheduleDisplay('unverified'),
                        'future_schedule' => $futureSchedulesByWorkplace[$workplaceId][$workerId] ?? null,
                        'assignment_valid_from_utc' => (string) ($currentAssignments[$workplaceId]['valid_from_utc'] ?? ''),
                        'assignment_recorded_at_utc' => (string) ($currentAssignments[$workplaceId]['recorded_at_utc'] ?? ''),
                        'assignment_recorded_by' => (int) ($currentAssignments[$workplaceId]['recorded_by'] ?? 0) ?: null,
                        'assignment_recorded_by_name' => $assignmentActorNames[(int) ($currentAssignments[$workplaceId]['recorded_by'] ?? 0)] ?? null,
                        'assignment_reason' => (string) ($currentAssignments[$workplaceId]['reason'] ?? ''),
                        'assignment_current' => $assignmentCurrent,
                        'authorization_id' => $authorization === null ? null : (int) $authorization->id,
                        'authorization_state' => $authState,
                        'valid_from_utc' => $authorization === null ? null : (string) $authorization->valido_desde_utc,
                        'valid_until_utc' => $authorization === null || $authorization->valido_hasta_utc === null
                            ? null : (string) $authorization->valido_hasta_utc,
                        'authorized_by' => $authorization === null ? null : (string) ($authorization->actor_name ?? 'Usuario no disponible'),
                        'reason' => $authorization === null ? null : (string) $authorization->motivo,
                        'can_authorize' => ($assignmentCurrent || $bridgeCandidate) && $canAuthorizeAtWorkplace,
                        'can_authorize_after_bridge' => $bridgeCandidate && $canAuthorizeAtWorkplace,
                        'authorization_message' => !$systemsActor && ($assignmentCurrent || $bridgeCandidate) && $identityActive && $accountActive && $selfLinkedWorker
                            && ($authorization === null || in_array($authState, ['EXPIRED', 'REVOKED'], true)
                                || $authorization->valido_hasta_utc !== null)
                            ? 'Otra persona autorizada debe habilitar la cuenta que usas para administrar.' : '',
                        'can_revoke' => $authorization !== null && (string) $authorization->estado === 'ACTIVE'
                            && $authState !== 'EXPIRED',
                        'can_manage_source_policy' => !empty($authorizationCapabilityByWorkplace[$workplaceId]),
                        'can_read_schedule' => $assignmentCurrent
                            && !empty($scheduleReadCapabilityByWorkplace[$workplaceId]),
                        'can_manage_schedule' => $assignmentCurrent
                            && !empty($scheduleEditCapabilityByWorkplace[$workplaceId]),
                        'assignment_pre_bridge' => $bridgeCandidate];
                }
                $assignmentState = (string) ($membershipByWorker[$workerId]['status'] ?? 'DATA_INVALID');
                $configuration = $configurationByWorker[$workerId];
                $configurationState = (string) $configuration['state'];
                $canConfirmAssignment = $configurationState === 'BRIDGE_REQUIRED';
                $currentAuthCount = count(array_filter($assigned, static fn(array $item): bool => $item['authorization_state'] === 'CURRENT'));
                $remoteState = match (true) {
                    $configurationState === 'BRIDGE_REQUIRED' => 'UNCONFIGURED',
                    $configurationState === 'REVIEW' => 'WORKPLACE_REVIEW',
                    $assignmentState !== 'RESOLVED_SINGLE' => 'WORKPLACE_REVIEW',
                    $assigned === [] => 'NO_WORKPLACE',
                    $identity !== null && (string) $identity->identity_state === 'REVOKED' => 'BLOCKED_IDENTITY',
                    !$identityActive => 'NO_ACCOUNT',
                    !$accountActive => 'BLOCKED_ACCOUNT',
                    $telegramState !== 'VERIFIED' => 'BLOCKED_TELEGRAM',
                    $currentAuthCount === count($assigned) => 'CURRENT',
                    $currentAuthCount > 0 => 'PARTIAL_AUTHORIZATION',
                    count(array_filter($assigned, static fn(array $item): bool => $item['authorization_state'] === 'SCHEDULED')) > 0 => 'SCHEDULED',
                    count(array_filter($assigned, static fn(array $item): bool => $item['authorization_state'] === 'EXPIRED')) > 0 => 'EXPIRED',
                    count(array_filter($assigned, static fn(array $item): bool => $item['authorization_state'] === 'REVOKED')) > 0 => 'REVOKED',
                    default => 'NONE',
                };
                $data[] = ['worker_id' => $workerId,
                    'employee_name' => trim((string) $person->nombre_completo) ?: 'Nombre no disponible',
                    'employee_number' => $person->no_colaborador === null ? '' : (string) $person->no_colaborador,
                    'assignment_state' => $assignmentState, 'configuration_state' => $configurationState,
                    'configuration_message' => $selfBridgeDenied
                        ? 'Otra persona autorizada debe confirmar la localidad de este expediente.'
                        : ($configurationState === 'REVIEW'
                            ? self::rhWorkplaceIssueMessage((string) ($configuration['source']['status'] ?? 'HISTORY')) : ''),
                    'rh_workplace' => ($configuration['source']['status'] ?? '') === 'RESOLVED'
                        ? ['id' => (int) ($configuration['source']['workplace_id'] ?? 0),
                            'name' => (string) ($configuration['source']['workplace_name'] ?? ''),
                            'physical_station_name' => (string) ($configuration['source']['physical_station_name'] ?? '')]
                        : null,
                    'rh_position' => (string) ($configuration['source']['rh_position'] ?? ''),
                    'schedule_min_date' => $configuration['schedule_min_date'],
                    'can_configure' => !empty($configuration['can_configure']) && !$selfBridgeDenied,
                        'can_confirm_assignment' => $canConfirmAssignment && (!$selfLinkedWorker || $systemsActor),
                    'workplaces' => $assigned,
                    'account_id' => $accountId ?: null, 'account_name' => $identity === null ? null : (string) ($identity->account_name ?? 'Cuenta no disponible'),
                    'account_username' => $identity === null ? null : (string) ($identity->account_username ?? ''),
                    'account_position' => $identity === null ? null : (string) ($identity->position_name ?? 'Puesto no disponible'),
                    'account_active' => $accountActive, 'telegram_state' => $telegramState,
                    'remote_authorization_state' => $remoteState,
                    'identity_id' => $identity === null ? null : (int) $identity->id,
                    'identity_state' => $identity === null ? null : (string) $identity->identity_state,
                    // A Systems remote administrator may prepare an explicit
                    // identity link for any active RH record even when its
                    // locality history needs review. This operation grants no
                    // locality, schedule, authorization, Telegram or capture
                    // access; those remain independently blocked until RH data
                    // resolves and their own controls are completed.
                    'can_link' => !$identityActive,
                    'can_manage_identity' => $identityActive && ($accountId !== $actorId || $systemsActor)];
            }
            if ($statusFilter !== '') {
                $data = array_values(array_filter($data, static fn(array $row): bool => self::matchesDirectoryStatus($row, $statusFilter)));
                $filtered = count($data);
                $data = array_slice($data, $start, $length);
            }
            return ['ok' => true, 'code' => 'ok', 'draw' => max(0, $draw), 'recordsTotal' => $total,
                'recordsFiltered' => $filtered, 'data' => $data, 'global_directory' => true];
        } catch (Throwable) {
            return self::failure('directory_unavailable');
        }
    }

    /** Search active RH personnel globally for the verified Systems administrator only. */
    private function searchWorkersGlobally(int $actorId, string $search): array
    {
        if ($this->globalDirectoryContext($actorId) === null) return self::failure('permission_denied');
        $term = trim($search);
        if ((mb_strlen($term, 'UTF-8') < 2 && !ctype_digit($term)) || mb_strlen($term, 'UTF-8') > 80) return self::failure('invalid_search');
        try {
            $escaped = strtr($term, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']);
            $people = Capsule::connection('default')->table('op_rh_personal as p')
                ->leftJoin('op_rh_puestos as rp', 'rp.id', '=', 'p.puesto')
                ->where('p.estado', 1)->where(static function ($query) use ($escaped, $term): void {
                    if (ctype_digit($term)) $query->where('p.id', (int) $term)->orWhere(function ($nested) use ($escaped): void {
                        $nested->where('p.nombre_completo', 'like', '%' . $escaped . '%')
                            ->orWhere('p.no_colaborador', 'like', '%' . $escaped . '%');
                    });
                    else $query->where('p.nombre_completo', 'like', '%' . $escaped . '%')
                        ->orWhere('p.no_colaborador', 'like', '%' . $escaped . '%');
                })->whereNotExists(static function ($query): void {
                    $query->selectRaw('1')->from(self::IDENTITY_TABLE . ' as i')
                        ->where('i.estado', 'ACTIVE')->whereColumn('i.id_personal', 'p.id');
                })->orderBy('p.nombre_completo')->orderBy('p.id')->limit(20)
                ->get(['p.id', 'p.nombre_completo', 'p.no_colaborador', 'p.id_estacion', 'p.puesto', 'rp.puesto as rh_position']);
            $ids = $people->map(static fn($row): int => (int) $row->id)->all();
            $now = ($this->utcClock)();
            $resolved = $ids === [] ? [] : (new WorkerWorkplaceAssignmentResolver())->resolveAssignmentsForWorkersAndInstants(
                $ids, [$now->format('Y-m-d\\TH:i:s.u\\Z')], $now->format('Y-m-d\\TH:i:s.u\\Z')
            );
            $globalContext = $this->globalDirectoryContext($actorId);
            if ($globalContext === null) return self::failure('permission_denied');
            $allowedWorkplaces = [];
            foreach ($globalContext['workplaces'] as $item) {
                $localityId = (int) ($item['id'] ?? 0);
                if ($localityId > 0 && $this->authorizationContext($actorId, $localityId) !== null) {
                    $allowedWorkplaces[$localityId] = true;
                }
            }
            $rhSources = self::resolveActiveRhWorkplaceSourcesForWorkers($people->all());
            $futureFlags = $this->futureCanonicalAssignmentFlags($ids, $now->format('Y-m-d H:i:s.u'));
            $localityIds = array_fill_keys(array_map('intval', array_keys($allowedWorkplaces)), true);
            foreach ($resolved as $items) foreach (($items[0]['assignments'] ?? []) as $assignment) {
                $localityId = (int) ($assignment['workplace_id'] ?? 0);
                if ($localityId > 0 && isset($allowedWorkplaces[$localityId])) $localityIds[$localityId] = true;
            }
            $names = $localityIds === [] ? [] : Capsule::connection('default')->table('op_rh_localidades')
                ->whereIn('id', array_keys($localityIds))->pluck('localidad', 'id')
                ->mapWithKeys(static fn($name, $id): array => [(int) $id => (string) $name])->all();
            $timezoneByWorkplace = [];
            foreach (array_keys($localityIds) as $localityId) {
                $zone = ($this->timezoneResolver)($localityId);
                if (is_string($zone) && ChecadorOperationalPeriod::isIanaTimezone($zone)) $timezoneByWorkplace[$localityId] = $zone;
            }
            $result = [];
            foreach ($people as $person) {
                $id = (int) $person->id;
                $membership = $resolved[$id][0] ?? ['status' => 'DATA_INVALID', 'assignments' => []];
                $source = $rhSources[$id] ?? ['status' => 'SOURCE_UNAVAILABLE'];
                if (($source['status'] ?? '') === 'RESOLVED'
                    && !isset($allowedWorkplaces[(int) ($source['workplace_id'] ?? 0)])) $source = ['status' => 'OUT_OF_SCOPE'];
                $configurationState = $this->configurationAssignmentState($membership, $source, !empty($futureFlags[$id]));
                $workplaces = [];
                foreach ($membership['assignments'] ?? [] as $assignment) {
                    $localityId = (int) ($assignment['workplace_id'] ?? 0);
                    if ($localityId < 1 || !isset($allowedWorkplaces[$localityId])) continue;
                    $localTimezone = $timezoneByWorkplace[$localityId] ?? null;
                    $todayLocal = is_string($localTimezone)
                        ? $now->setTimezone(new DateTimeZone($localTimezone))->format('Y-m-d') : null;
                    $workplaces[] = ['id' => $localityId, 'name' => $names[$localityId] ?? 'Localidad no disponible',
                        'timezone' => $localTimezone, 'today_local' => $todayLocal,
                        'assignment_current' => true,
                        'assignment_valid_from_utc' => (string) ($assignment['valid_from_utc'] ?? '')];
                }
                if ($configurationState === 'BRIDGE_REQUIRED') {
                    $localityId = (int) ($source['workplace_id'] ?? 0);
                    $localTimezone = $timezoneByWorkplace[$localityId] ?? null;
                    if ($localityId > 0 && isset($allowedWorkplaces[$localityId]) && is_string($localTimezone)) {
                        $workplaces[] = ['id' => $localityId, 'name' => $names[$localityId] ?? (string) $source['workplace_name'],
                            'timezone' => $localTimezone,
                            'today_local' => $now->setTimezone(new DateTimeZone($localTimezone))->format('Y-m-d'),
                            'assignment_current' => false, 'assignment_pre_bridge' => true,
                            'schedule_min_date' => self::datePlusDays($now->setTimezone(new DateTimeZone($localTimezone))->format('Y-m-d'), 1)];
                    }
                }
                $result[] = ['worker_id' => $id, 'name' => trim((string) $person->nombre_completo) ?: 'Nombre no disponible',
                    'employee_number' => $person->no_colaborador === null ? '' : (string) $person->no_colaborador,
                    'assignment_state' => (string) $membership['status'],
                    'configuration_state' => $configurationState,
                    'configuration_message' => $configurationState === 'REVIEW'
                        ? self::rhWorkplaceIssueMessage((string) ($source['status'] ?? 'HISTORY')) : '',
                    'rh_workplace' => ($source['status'] ?? '') === 'RESOLVED'
                        ? ['id' => (int) $source['workplace_id'], 'name' => (string) $source['workplace_name'],
                            'physical_station_name' => (string) ($source['physical_station_name'] ?? '')] : null,
                    'rh_position' => (string) ($person->rh_position ?? ''),
                    'can_configure' => in_array($configurationState, ['VERIFIED', 'BRIDGE_REQUIRED'], true),
                    'can_confirm_assignment' => $configurationState === 'BRIDGE_REQUIRED',
                    'schedule_min_date' => $configurationState === 'BRIDGE_REQUIRED' && $workplaces !== []
                        ? (string) ($workplaces[0]['schedule_min_date'] ?? '') : null,
                    'workplaces' => $workplaces];
            }
            return ['ok' => true, 'code' => 'ok', 'workers' => $result];
        } catch (Throwable) {
            return self::failure('directory_unavailable');
        }
    }

    private function activeActor(int $actorId, bool $lock = false): ?Usuario
    {
        if (!Auth::check() || (int) Auth::id() !== $actorId) return null;
        try {
            $query = Usuario::query()->where('id', $actorId)->where('estatus', 0);
            if ($lock && Capsule::connection('default')->transactionLevel() > 0) $query->lockForUpdate();
            return $query->first(['id', 'id_puesto']);
        } catch (Throwable) {
            return null;
        }
    }

    /** Verify current active employment and bitemporal locality without the roster's display-page ceiling. */
    private function workerCurrentlyAssignedToWorkplace(int $workerId, int $workplaceId): bool
    {
        if ($workerId < 1 || $workplaceId < 1) return false;
        try {
            if (!Capsule::connection('default')->table('op_rh_personal')->where('id', $workerId)
                ->where('estado', 1)->exists()) return false;
            $now = ($this->utcClock)();
            $resolved = (new WorkerWorkplaceAssignmentResolver())->resolveAssignmentsForWorkersAndInstants(
                [$workerId], [$now->format('Y-m-d\\TH:i:s.u\\Z')], $now->format('Y-m-d\\TH:i:s.u\\Z')
            );
            $membership = $resolved[$workerId][0] ?? null;
            if (!is_array($membership) || !in_array($membership['status'] ?? '', ['RESOLVED_SINGLE', 'RESOLVED_MULTIPLE'], true)) return false;
            foreach ($membership['assignments'] ?? [] as $assignment) {
                if ((int) ($assignment['workplace_id'] ?? 0) === $workplaceId) return true;
            }
            return false;
        } catch (Throwable) {
            return false;
        }
    }

    private function authorizationEvidenceJson(
        array $context,
        int $identityId,
        int $workplaceId,
        string $operation,
        ?int $targetAccountId = null
    ): ?string
    {
        try {
            $actorId = (int) ($context['actor']->id ?? 0);
            $systemsPolicy = ChecadorAccessService::systemsDepartmentPolicy($actorId, $targetAccountId);
            return json_encode([
                'permission' => self::PERMISSION,
                'operation' => $operation,
                'actor_user_id' => $actorId,
                'position_id' => (int) ($context['actor']->id_puesto ?? 0),
                'identity_id' => $identityId,
                'workplace_id' => $workplaceId,
                'grant' => $context['decision'],
                'authorization_policy' => $context['decision']['policy_source']
                    ?? (!empty($systemsPolicy['allowed']) ? 'SYSTEMS_EXPLICIT_GRANT_AND_ACL' : 'EFFECTIVE_CAPABILITY_GRANT'),
                'policy_version' => $context['decision']['policy_version']
                    ?? (!empty($systemsPolicy['allowed']) ? $systemsPolicy['policy_version'] : null),
                'actor_is_target_account' => !empty($systemsPolicy['allowed'])
                    && !empty($systemsPolicy['actor_is_target_account']),
                'checked_at_utc' => ($this->utcClock)()->format('Y-m-d H:i:s.u'),
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }
    }

    /** Convert local wall times on the server and reject nonexistent or ambiguous DST times. */
    private function normalizeWindow(int $workplaceId, string $mode, string $localStart, string $localEnd): ?array
    {
        $startDate = substr($localStart, 0, 10);
        if (!self::isLocalDateTime($localStart) || !self::isCivilDate($startDate)) return null;
        $startZone = ($this->timezoneResolver)($workplaceId, $startDate);
        if (!is_string($startZone) || !ChecadorOperationalPeriod::isIanaTimezone($startZone)) return null;
        $from = self::localDateTimeToUtc($localStart, $startZone);
        if ($from === null) return null;
        $until = null;
        if ($mode === 'TEMPORARY') {
            if (!self::isLocalDateTime($localEnd) || !self::isCivilDate(substr($localEnd, 0, 10))) return null;
            $endZone = ($this->timezoneResolver)($workplaceId, substr($localEnd, 0, 10));
            if (!is_string($endZone) || !ChecadorOperationalPeriod::isIanaTimezone($endZone)) return null;
            $until = self::localDateTimeToUtc($localEnd, $endZone);
            if ($until === null || $until <= $from) return null;
        } elseif ($localEnd !== '') {
            return null;
        }
        $now = ($this->utcClock)()->format('Y-m-d H:i:s.u');
        if ($from < $now) return null;
        return ['from' => $from, 'until' => $until];
    }

    private static function localDateTimeToUtc(string $value, string $timezone): ?string
    {
        if (!self::isLocalDateTime($value)) return null;
        try {
            $zone = new DateTimeZone($timezone);
            $wall = DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i', $value, new DateTimeZone('UTC'));
            $errors = DateTimeImmutable::getLastErrors();
            if ($wall === false || (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) return null;
            $wallTimestamp = $wall->getTimestamp();
            $transitions = $zone->getTransitions($wallTimestamp - 172800, $wallTimestamp + 172800);
            $offsets = [];
            foreach (is_array($transitions) ? $transitions : [] as $transition) {
                $offsets[(int) ($transition['offset'] ?? 0)] = true;
            }
            if ($offsets === []) $offsets[$zone->getOffset($wall)] = true;
            $candidates = [];
            foreach (array_keys($offsets) as $offset) {
                $candidate = (new DateTimeImmutable('@' . ($wallTimestamp - (int) $offset)))->setTimezone($zone);
                if ($candidate->format('Y-m-d\\TH:i') === $value) $candidates[$candidate->getTimestamp()] = $candidate;
            }
            if (count($candidates) !== 1) return null;
            $utc = array_values($candidates)[0]->setTimezone(new DateTimeZone('UTC'));
            return $utc->format('Y-m-d H:i:s') . '.000000';
        } catch (Throwable) {
            return null;
        }
    }

    private static function isLocalDateTime(string $value): bool
    {
        return preg_match('/^\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}$/D', $value) === 1;
    }

    private static function isCivilDate(string $value): bool
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        return $date !== false && $date->format('Y-m-d') === $value
            && (!is_array($errors) || ($errors['warning_count'] === 0 && $errors['error_count'] === 0));
    }

    private static function compareSpanishNames(string $left, string $right): int
    {
        if (class_exists(\Collator::class)) {
            static $collator = null;
            if ($collator === null) $collator = \Collator::create('es_MX');
            if ($collator instanceof \Collator) {
                $result = $collator->compare($left, $right);
                if (is_int($result)) return $result;
            }
        }
        $normalize = static function (string $value): string {
            $lower = mb_strtolower($value, 'UTF-8');
            $ascii = function_exists('iconv') ? @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $lower) : false;
            return is_string($ascii) ? $ascii : $lower;
        };
        return strcmp($normalize($left), $normalize($right));
    }

    private static function windowsOverlap(string $aStart, ?string $aEnd, string $bStart, ?string $bEnd): bool
    {
        return ($aEnd === null || $aEnd > $bStart) && ($bEnd === null || $aStart < $bEnd);
    }

    private function bestAuthorization(array $rows, string $now): ?object
    {
        foreach ($rows as $row) {
            if ((string) $row->estado !== 'ACTIVE') continue;
            if ((string) $row->valido_desde_utc <= $now
                && ($row->valido_hasta_utc === null || (string) $row->valido_hasta_utc > $now)) return $row;
        }
        $scheduled = array_values(array_filter($rows, static fn(object $row): bool =>
            (string) $row->estado === 'ACTIVE' && (string) $row->valido_desde_utc > $now));
        if ($scheduled !== []) {
            usort($scheduled, static fn(object $a, object $b): int =>
                strcmp((string) $a->valido_desde_utc, (string) $b->valido_desde_utc));
            return $scheduled[0];
        }
        return $rows[0] ?? null;
    }

    private function authorizationDisplayState(?object $row, bool $accountActive, string $telegramState, string $now, bool $identityActive): string
    {
        if ($row === null) return 'NONE';
        if ((string) $row->estado === 'REVOKED') return 'REVOKED';
        if ((string) $row->valido_desde_utc > $now) return 'SCHEDULED';
        if ($row->valido_hasta_utc !== null && (string) $row->valido_hasta_utc <= $now) return 'EXPIRED';
        if (!$identityActive) return 'BLOCKED_IDENTITY';
        if (!$accountActive) return 'BLOCKED_ACCOUNT';
        if ($telegramState !== 'VERIFIED') return 'BLOCKED_TELEGRAM';
        return 'CURRENT';
    }

    /** The directory status filter uses the same persisted fields shown in each row. */
    private static function matchesDirectoryStatus(array $row, string $filter): bool
    {
        $linked = (int) ($row['identity_id'] ?? 0) > 0 && (string) ($row['identity_state'] ?? '') === 'ACTIVE';
        $accountActive = !empty($row['account_active']);
        $places = is_array($row['workplaces'] ?? null) && $row['workplaces'] !== []
            ? $row['workplaces']
            : [[
                'current_schedule' => $row['current_schedule'] ?? ['status' => 'unavailable'],
                'authorization_state' => $row['remote_authorization_state'] ?? 'NONE',
            ]];
        $scheduleReady = $places !== [] && count(array_filter($places, static function (array $place): bool {
            $status = (string) ($place['current_schedule']['status'] ?? 'unavailable');
            return in_array($status, ['assigned', 'rest'], true);
        })) === count($places);
        $authorizationStates = array_map(static fn(array $place): string => (string) ($place['authorization_state'] ?? 'NONE'), $places);
        $authorizationReady = $places !== [] && count(array_filter($authorizationStates,
            static fn(string $state): bool => $state === 'CURRENT')) === count($places);
        $telegramReady = (string) ($row['telegram_state'] ?? '') === 'VERIFIED';
        $hasRevokedOrExpired = (bool) array_intersect($authorizationStates, ['REVOKED', 'EXPIRED']);
        return match ($filter) {
            'UNLINKED' => !$linked,
            'TELEGRAM_PENDING' => $linked && $accountActive && !$telegramReady,
            'SCHEDULE_PENDING' => $linked && $accountActive && !$scheduleReady,
            'AUTH_PENDING' => $linked && $accountActive && !$authorizationReady,
            'ENABLED' => $linked && $accountActive && $telegramReady && $scheduleReady && $authorizationReady,
            'REVOKED_EXPIRED' => $hasRevokedOrExpired,
            default => true,
        };
    }

    private function telegramState(int $accountId, bool $accountActive): string
    {
        if (!$accountActive || $accountId < 1) return 'UNAVAILABLE';
        try {
            if (TokenTelegram::verifiedBindingForUser($accountId) !== null) return 'VERIFIED';
            $latest = TokenTelegram::query()->where('id_usuario', $accountId)->orderByDesc('id')->first(['estatus', 'chat_id']);
            if ($latest === null) return 'NOT_LINKED';
            if ((int) $latest->estatus === 1 && (int) $latest->chat_id > 0
                && TokenTelegram::query()->verified()->where('chat_id', (int) $latest->chat_id)->count() > 1) return 'AMBIGUOUS';
            return 'UNVERIFIED';
        } catch (Throwable) {
            return 'UNAVAILABLE';
        }
    }

    private function schemaReady(): bool
    {
        try {
            $connection = Capsule::connection('default');
            $schema = (string) $connection->getDatabaseName();
            foreach ([self::AUTH_TABLE, self::AUDIT_TABLE, self::IDENTITY_TABLE, self::IDENTITY_AUDIT_TABLE] as $table) {
                if (!$connection->table('information_schema.TABLES')->where('TABLE_SCHEMA', $schema)->where('TABLE_NAME', $table)->exists()) return false;
            }
            $required = [
                self::AUTH_TABLE => ['id','identity_id','workplace_id','estado','valido_desde_utc','valido_hasta_utc','autorizado_por_usuario_id','motivo','permission_key','autorizacion_json','creado_at_utc','revocado_por_usuario_id','revocado_at_utc','motivo_revocacion','autorizacion_revocacion_json'],
                self::AUDIT_TABLE => ['id','authorization_id','workplace_id','event_type','actor_usuario_id','permission_key','autorizacion_json','motivo','before_json','after_json','created_at_utc'],
            ];
            foreach ($required as $table => $columns) {
                $found = $connection->table('information_schema.COLUMNS')->where('TABLE_SCHEMA', $schema)
                    ->where('TABLE_NAME', $table)->whereIn('COLUMN_NAME', $columns)->count();
                if ($found !== count($columns)) return false;
            }
            $triggers = $connection->table('information_schema.TRIGGERS')->where('TRIGGER_SCHEMA', $schema)
                ->whereIn('TRIGGER_NAME', self::REQUIRED_TRIGGERS)->count();
            return $triggers === count(self::REQUIRED_TRIGGERS);
        } catch (Throwable) {
            return false;
        }
    }

    private static function normalizeReason(string $reason): ?string
    {
        $reason = trim(preg_replace('/[\\x00-\\x1F\\x7F]/u', ' ', $reason) ?? '');
        if (mb_strlen($reason, 'UTF-8') < 5 || mb_strlen($reason, 'UTF-8') > 500
            || preg_match('/(?:password|contrase(?:n|ñ)a|secret|secreto)\\s*[:=]|\\bBearer\\s+[A-Za-z0-9._~-]{20,}|\\b(?:pin|token)\\s*[:=]\\s*\\S{4,}|\\b[0-9]{6}\\b|\\b[a-f0-9]{32,}\\b/i', $reason) === 1) return null;
        return $reason;
    }

    private static function parseDatabaseUtc(string $value): ?DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $value, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        return $date !== false && (!is_array($errors) || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
            ? $date
            : null;
    }

    /** Resolve the current RH physical station to exactly one canonical locality via numlista. */
    private static function resolveActiveRhWorkplaceSource(int $physicalStationId): array
    {
        if ($physicalStationId < 1) return ['status' => 'NO_STATION'];
        try {
            $connection = Capsule::connection('default');
            $stationRows = $connection->table('tb_estaciones')->where('id', $physicalStationId)
                ->get(['id', 'numlista', 'nombre', 'estatus']);
            if ($stationRows->count() !== 1) return ['status' => $stationRows->isEmpty() ? 'STATION_MISSING' : 'STATION_AMBIGUOUS'];
            $station = $stationRows->first();
            $numlista = filter_var($station->numlista ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($numlista === false) return ['status' => 'INVALID_NUMLISTA'];
            $physicalCount = $connection->table('tb_estaciones')->where('numlista', $numlista)->count();
            if ($physicalCount !== 1) return ['status' => 'PHYSICAL_MAPPING_AMBIGUOUS'];
            if ((int) $station->estatus !== 0) return ['status' => 'STATION_INACTIVE'];
            $localities = $connection->table('op_rh_localidades')->where('numlista', $numlista)
                ->get(['id', 'numlista', 'localidad']);
            if ($localities->count() !== 1) return ['status' => $localities->isEmpty() ? 'LOCALITY_MISSING' : 'LOCALITY_AMBIGUOUS'];
            $locality = $localities->first();
            if ((int) $locality->id < 1 || trim((string) $locality->localidad) === '') return ['status' => 'LOCALITY_INVALID'];
            return ['status' => 'RESOLVED', 'physical_station_id' => (int) $station->id,
                'physical_station_name' => (string) $station->nombre, 'numlista' => (int) $numlista,
                'workplace_id' => (int) $locality->id, 'workplace_name' => (string) $locality->localidad];
        } catch (Throwable) {
            return ['status' => 'SOURCE_UNAVAILABLE'];
        }
    }

    /** Return only the active physical station uniquely mapped to the requested canonical locality. */
    private function activePhysicalStationIdsForWorkplace(int $workplaceId): array
    {
        if ($workplaceId < 1) return [];
        try {
            $connection = Capsule::connection('default');
            $locality = $connection->table('op_rh_localidades')->where('id', $workplaceId)->first(['id', 'numlista']);
            $numlista = filter_var($locality->numlista ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($locality === null || $numlista === false
                || $connection->table('op_rh_localidades')->where('numlista', $numlista)->count() !== 1) return [];
            $stations = $connection->table('tb_estaciones')->where('numlista', $numlista)->get(['id', 'estatus']);
            if ($stations->count() !== 1 || (int) $stations[0]->estatus !== 0) return [];
            return [(int) $stations[0]->id];
        } catch (Throwable) {
            return [];
        }
    }

    /** Resolve current RH rows in a bounded batch; never equate physical IDs with locality IDs. */
    private static function resolveActiveRhWorkplaceSourcesForWorkers(array $workers): array
    {
        $result = [];
        $stationIds = [];
        foreach ($workers as $worker) {
            $workerId = (int) (is_object($worker) ? ($worker->id ?? 0) : ($worker['id'] ?? 0));
            $stationId = (int) (is_object($worker) ? ($worker->id_estacion ?? 0) : ($worker['id_estacion'] ?? 0));
            if ($workerId < 1) continue;
            if ($stationId < 1) {
                $result[$workerId] = ['status' => 'NO_STATION'];
                continue;
            }
            $stationIds[$stationId] = $stationId;
        }
        if ($stationIds === []) return $result;
        try {
            $connection = Capsule::connection('default');
            $stations = $connection->table('tb_estaciones')->whereIn('id', array_values($stationIds))
                ->get(['id', 'numlista', 'nombre', 'estatus']);
            $stationById = [];
            $numlistas = [];
            foreach ($stations as $station) {
                $stationById[(int) $station->id] = $station;
                $numlista = filter_var($station->numlista ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($numlista !== false) $numlistas[$numlista] = (int) $numlista;
            }
            $stationCounts = [];
            $localitiesByNumlista = [];
            if ($numlistas !== []) {
                foreach ($connection->table('tb_estaciones')->selectRaw('numlista, COUNT(*) AS row_count')
                    ->whereIn('numlista', array_values($numlistas))->groupBy('numlista')->get() as $row) {
                    $stationCounts[(int) $row->numlista] = (int) $row->row_count;
                }
                foreach ($connection->table('op_rh_localidades')->whereIn('numlista', array_values($numlistas))
                    ->get(['id', 'numlista', 'localidad']) as $locality) {
                    $localitiesByNumlista[(int) $locality->numlista][] = $locality;
                }
            }
            foreach ($workers as $worker) {
                $workerId = (int) (is_object($worker) ? ($worker->id ?? 0) : ($worker['id'] ?? 0));
                $stationId = (int) (is_object($worker) ? ($worker->id_estacion ?? 0) : ($worker['id_estacion'] ?? 0));
                if ($workerId < 1 || $stationId < 1) continue;
                $station = $stationById[$stationId] ?? null;
                if ($station === null) {
                    $result[$workerId] = ['status' => 'STATION_MISSING'];
                    continue;
                }
                $numlista = filter_var($station->numlista ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($numlista === false) {
                    $result[$workerId] = ['status' => 'INVALID_NUMLISTA'];
                    continue;
                }
                if (($stationCounts[(int) $numlista] ?? 0) !== 1) {
                    $result[$workerId] = ['status' => 'PHYSICAL_MAPPING_AMBIGUOUS'];
                    continue;
                }
                if ((int) $station->estatus !== 0) {
                    $result[$workerId] = ['status' => 'STATION_INACTIVE'];
                    continue;
                }
                $matches = $localitiesByNumlista[(int) $numlista] ?? [];
                if (count($matches) !== 1) {
                    $result[$workerId] = ['status' => $matches === [] ? 'LOCALITY_MISSING' : 'LOCALITY_AMBIGUOUS'];
                    continue;
                }
                $locality = $matches[0];
                if ((int) $locality->id < 1 || trim((string) $locality->localidad) === '') {
                    $result[$workerId] = ['status' => 'LOCALITY_INVALID'];
                    continue;
                }
                $result[$workerId] = ['status' => 'RESOLVED', 'physical_station_id' => $stationId,
                    'physical_station_name' => (string) $station->nombre, 'numlista' => (int) $numlista,
                    'workplace_id' => (int) $locality->id, 'workplace_name' => (string) $locality->localidad];
            }
        } catch (Throwable) {
            foreach ($workers as $worker) {
                $workerId = (int) (is_object($worker) ? ($worker->id ?? 0) : ($worker['id'] ?? 0));
                if ($workerId > 0) $result[$workerId] = ['status' => 'SOURCE_UNAVAILABLE'];
            }
        }
        return $result;
    }

    /** Return workers whose recorded, unsuperseded canonical assignment begins in the future. */
    private function futureCanonicalAssignmentFlags(array $workerIds, string $nowUtc): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $workerIds), static fn(int $id): bool => $id > 0)));
        $flags = array_fill_keys($ids, false);
        if ($flags === []) return [];
        try {
            $rows = Capsule::connection('default')->table('op_rh_personal_localidad_version')
                ->whereIn('worker_id', array_keys($flags))
                ->where('recorded_at_utc', '<=', $nowUtc)
                ->get(['id', 'worker_id', 'valid_from_utc', 'supersedes_id']);
            $superseded = [];
            foreach ($rows as $row) if ($row->supersedes_id !== null) $superseded[(int) $row->supersedes_id] = true;
            foreach ($rows as $row) {
                if ((string) $row->valid_from_utc > $nowUtc && !isset($superseded[(int) $row->id])) {
                    $flags[(int) $row->worker_id] = true;
                }
            }
            return $flags;
        } catch (Throwable) {
            return array_fill_keys(array_keys($flags), true);
        }
    }

    private function hasFutureCanonicalAssignment(int $workerId, string $nowUtc): bool
    {
        return !empty($this->futureCanonicalAssignmentFlags([$workerId], $nowUtc)[$workerId]);
    }

    /**
     * Resolve the only locality that can be configured for an employee and fail closed on
     * disagreement between current RH physical station and bitemporal history.
     */
    private function configurationAssignmentState(array $membership, array $source, bool $hasFuture): string
    {
        if ($hasFuture || ($source['status'] ?? '') !== 'RESOLVED') return 'REVIEW';
        $status = (string) ($membership['status'] ?? 'DATA_INVALID');
        $assignments = is_array($membership['assignments'] ?? null) ? $membership['assignments'] : [];
        if ($status === 'RESOLVED_SINGLE' && count($assignments) === 1) {
            return (int) ($assignments[0]['workplace_id'] ?? 0) === (int) ($source['workplace_id'] ?? 0)
                ? 'VERIFIED' : 'REVIEW';
        }
        if ($status === 'RESOLVED_NONE' && $assignments === []) return 'BRIDGE_REQUIRED';
        return 'REVIEW';
    }

    /** Revalidate actor, active RH source, canonical history and future versions for one operation. */
    private function workerConfigurationContext(int $actorId, int $workerId, int $workplaceId): array
    {
        $context = $this->authorizationContext($actorId, $workplaceId);
        if ($context === null || $workerId < 1) return ['state' => 'REVIEW'];
        try {
            $worker = Capsule::connection('default')->table('op_rh_personal')->where('id', $workerId)
                ->where('estado', 1)->first(['id', 'id_estacion', 'puesto']);
            if ($worker === null) return ['state' => 'REVIEW'];
            $source = self::resolveActiveRhWorkplaceSource((int) $worker->id_estacion);
            if (($source['status'] ?? '') !== 'RESOLVED'
                || (int) ($source['workplace_id'] ?? 0) !== $workplaceId) return ['state' => 'REVIEW'];
            $positionName = Capsule::connection('default')->table('op_rh_puestos')
                ->where('id', (int) $worker->puesto)->value('puesto');
            $source['rh_position'] = is_string($positionName) ? $positionName : '';
            $now = ($this->utcClock)();
            $instant = $now->format('Y-m-d\\TH:i:s.u\\Z');
            $membership = (new WorkerWorkplaceAssignmentResolver())->resolveAssignments($workerId, $instant, $instant);
            $future = $this->hasFutureCanonicalAssignment($workerId, $now->format('Y-m-d H:i:s.u'));
            $state = $this->configurationAssignmentState($membership, $source, $future);
            $assignment = ($membership['assignments'][0] ?? null);
            $minDate = is_array($assignment)
                ? $this->scheduleMinimumDate($assignment, (string) $context['timezone'], (string) $context['today'], false)
                : (self::datePlusDays((string) $context['today'], 1) ?? (string) $context['today']);
            return ['state' => $state, 'source' => $source, 'membership' => $membership,
                'context' => $context, 'schedule_min_date' => $minDate];
        } catch (Throwable) {
            return ['state' => 'REVIEW'];
        }
    }

    /** M03 requires full local-day coverage and refuses edits for the current local day. */
    private function scheduleMinimumDate(array $assignment, string $timezone, string $today, bool $newBridge): string
    {
        $tomorrow = self::datePlusDays($today, 1) ?? $today;
        if ($newBridge) return $tomorrow;
        if (!ChecadorOperationalPeriod::isIanaTimezone($timezone)) return $tomorrow;
        $raw = (string) ($assignment['valid_from_utc'] ?? '');
        $instant = self::parseDatabaseUtc($raw);
        if ($instant === null) return $tomorrow;
        $localDate = $instant->setTimezone(new DateTimeZone($timezone))->format('Y-m-d');
        $localDayStart = (new DateTimeImmutable($localDate . ' 00:00:00', new DateTimeZone($timezone)))
            ->setTimezone(new DateTimeZone('UTC'));
        $minimum = $localDayStart >= $instant ? $localDate : (self::datePlusDays($localDate, 1) ?? $localDate);
        return $minimum < $tomorrow ? $tomorrow : $minimum;
    }

    private function workplaceReadyResult(int $workerId, array $source, array $assignment, array $context, bool $bridged, bool $reused): array
    {
        $workplaceId = (int) ($source['workplace_id'] ?? 0);
        $nowIso = ($this->utcClock)()->format('Y-m-d\\TH:i:s.u\\Z');
        $membership = (new WorkerWorkplaceAssignmentResolver())->resolveAssignments($workerId, $nowIso, $nowIso);
        if (($membership['status'] ?? '') !== 'RESOLVED_SINGLE'
            || count($membership['assignments'] ?? []) !== 1
            || (int) ($membership['assignments'][0]['workplace_id'] ?? 0) !== $workplaceId) {
            return self::failure('rh_workplace_history_review', self::rhWorkplaceIssueMessage('HISTORY'));
        }
        $assignment = $membership['assignments'][0];
        $timezone = (string) ($context['timezone'] ?? '');
        return ['ok' => true, 'code' => 'workplace_ready', 'bridged' => $bridged, 'reused' => $reused,
            'worker_id' => $workerId, 'workplace_id' => $workplaceId,
            'workplace_name' => (string) ($source['workplace_name'] ?? ''),
            'rh_position' => (string) ($source['rh_position'] ?? ''),
            'timezone' => $timezone, 'today_local' => (string) ($context['today'] ?? ''),
            'schedule_min_date' => $this->scheduleMinimumDate($assignment, $timezone, (string) $context['today'], $bridged),
            'assignment_id' => (int) ($assignment['id'] ?? 0),
            'assignment_valid_from_utc' => (string) ($assignment['valid_from_utc'] ?? ''),
            'assignment_recorded_at_utc' => (string) ($assignment['recorded_at_utc'] ?? ''),
            'assignment_recorded_by' => (int) ($assignment['recorded_by'] ?? 0) ?: null,
            'assignment_reason' => (string) ($assignment['reason'] ?? '')];
    }

    private static function rhWorkplaceIssueMessage(string $status): string
    {
        return match ($status) {
            'STATION_INACTIVE' => 'La estación registrada en RH aparece inactiva. Recursos Humanos debe actualizar la localidad del expediente; esto no significa que el empleado esté inactivo.',
            'STATION_MISSING', 'NO_STATION' => 'El expediente RH no tiene una estación física verificable.',
            'PHYSICAL_MAPPING_AMBIGUOUS', 'LOCALITY_AMBIGUOUS' => 'La relación de estación y localidad no es única; Recursos Humanos debe revisar el catálogo.',
            'LOCALITY_MISSING', 'LOCALITY_INVALID' => 'No se pudo resolver una localidad laboral válida desde la estación registrada en RH.',
            'MISMATCH' => 'La localidad del expediente RH no coincide con el historial laboral vigente. Recursos Humanos debe revisarlos.',
            default => 'El historial de localidad requiere revisión de Recursos Humanos; no se realizará una asignación automática.',
        };
    }

    private function defaultPermission(int $actorId, int $workplaceId): ?array
    {
        if (!Auth::check() || (int) Auth::id() !== $actorId) return null;
        $scope = ChecadorAccessService::authorizeRemoteAttendance($workplaceId > 0 ? $workplaceId : null);
        if (empty($scope['allowed'])) return null;
        return $scope['remote_grant'] + [
            'policy_source' => $scope['policy_source'] ?? 'EFFECTIVE_CAPABILITY_GRANT',
            'policy_version' => $scope['policy_version'] ?? null,
        ];
    }

    private function canManageRemoteAuthorization(?array $context): bool
    {
        return $context !== null && empty($context['technical_only'])
            && !empty($context['decision']['allowed']) && !empty($context['decision']['validity_supported']);
    }

    private static function defaultRoster(int $workplaceId, string $timezone, string $today): array
    {
        return (new ChecadorAttendanceRosterService())->currentRoster($workplaceId, $today, $timezone, false);
    }

    private static function defaultTimezone(int $workplaceId, ?string $date = null): ?string
    {
        $date ??= gmdate('Y-m-d');
        return (new ChecadorWeeklyScheduleSqlReadService())->timezoneForDate($workplaceId, $date);
    }

    private static function failure(string $code, string $message = ''): array
    {
        return ['ok' => false, 'code' => $code, 'message' => $message];
    }
}
