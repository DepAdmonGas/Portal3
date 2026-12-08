<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Logger;
use App\Core\Auth;
use App\Models\Operativo\RhLocalidad;
use App\Models\Operativo\RhPersonal;
use App\Models\Operativo\RhPersonalLocalidadVersion;
use App\Models\Usuario;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Illuminate\Database\Capsule\Manager as Capsule;
use Throwable;

/** Canonical M06 SQL reader and gated writer for administrative incidences. */
final class ChecadorAdministrativeIncidenceSqlService
{
    public const CATEGORIES = [
        'VACATION',
        'PERMISSION',
        'DISABILITY',
        'AUTHORIZED_LATENESS',
        'AUTHORIZED_EARLY_DEPARTURE',
        'OFFICIAL_MISSION',
    ];

    private const UUID_NAMESPACE = '98d64f66-bf8b-5d7b-b4d8-49d6f82a73f0';
    private const STATUS_PENDING = 'PENDING_APPROVAL';
    private const STATUS_RESOLVED = 'RESOLVED_PENDING_AUTHORIZATION';
    private const STATUS_ACTIVE = 'ACTIVE';
    private const STATUS_REJECTED = 'REJECTED';
    private const STATUS_CANCELLED = 'CANCELLED';
    private const DIRECT_CATEGORIES = ['AUTHORIZED_LATENESS', 'AUTHORIZED_EARLY_DEPARTURE'];
    private const RULE_TYPES = [
        'AUTHORIZED_LATENESS', 'AUTHORIZED_EARLY_DEPARTURE', 'VACATION',
        'PERMISSION', 'DISABILITY', 'OFFICIAL_MISSION',
    ];

    /** @var callable(Usuario,int):bool */
    private $authorizeRead;
    /** @var callable(Usuario,int):bool */
    private $authorizeCreate;
    /** @var callable(Usuario,int):bool */
    private $authorizeRevision;
    /** @var callable(Usuario,int,string):bool */
    private $authorizeLifecycle;
    /** @var callable(int,int,string,string,string):bool */
    private $workerCoversPeriod;
    /** @var callable(int,string):array */
    private $readPolicy;
    /** @var callable():bool */
    private $schemaPreflight;
    /** @var callable():bool */
    private $writerGate;
    /** @var callable():DateTimeImmutable */
    private $clock;
    /** History append-only is an application rule; the owner accepted that the
     * shared default principal does not let MariaDB enforce it independently. */
    public function __construct(
        ?callable $authorizeRead = null,
        ?callable $authorizeCreate = null,
        ?callable $workerCoversPeriod = null,
        ?callable $readPolicy = null,
        ?callable $schemaPreflight = null,
        ?callable $clock = null,
        ?callable $authorizeRevision = null,
        ?callable $authorizeLifecycle = null,
        ?callable $writerGate = null
    ) {
        $this->authorizeRead = $authorizeRead ?? static fn(Usuario $actor, int $workplaceId): bool =>
            self::authenticatedActorMatches($actor)
            && (ChecadorAccessService::authorizeIncidenceRead($workplaceId)['allowed'] ?? false) === true;
        $this->authorizeCreate = $authorizeCreate ?? static fn(Usuario $actor, int $workplaceId): bool =>
            self::authenticatedActorMatches($actor)
            && (ChecadorAccessService::authorizeIncidenceCreate($workplaceId)['allowed'] ?? false) === true;
        $this->authorizeRevision = $authorizeRevision ?? static fn(Usuario $actor, int $workplaceId): bool =>
            self::authenticatedActorMatches($actor)
            && (ChecadorAccessService::authorizeIncidenceRevision($workplaceId)['allowed'] ?? false) === true;
        $this->authorizeLifecycle = $authorizeLifecycle ?? static fn(Usuario $actor, int $workplaceId, string $action): bool =>
            self::authenticatedActorMatches($actor)
            && (ChecadorAccessService::authorizeLifecycle($workplaceId, $action)['allowed'] ?? false) === true;
        $this->workerCoversPeriod = $workerCoversPeriod ?? [$this, 'canonicalWorkerCoversPeriod'];
        $this->readPolicy = $readPolicy ?? static fn(int $workplaceId, string $date): array =>
            (new ChecadorAttendancePolicyStoreService())->readForEffectiveDate($workplaceId, $date);
        $this->schemaPreflight = $schemaPreflight ?? [$this, 'mariadbSchemaReady'];
        $this->writerGate = $writerGate ?? [ChecadorAdministrativeIncidenceWriterGate::class, 'allowsWrites'];
        $this->clock = $clock ?? static fn(): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /** @return array{ok:bool,data?:array,error?:string} */
    public function listForWorkplace(
        Usuario $actor,
        int $workplaceId,
        array $filters = [],
        int $page = 1,
        int $perPage = 25,
        string $sortBy = 'created_at',
        string $sortDirection = 'desc'
    ): array
    {
        $sortColumns = [
            'worker_name' => 'p.nombre_completo',
            'category' => 'm.tipo_incidencia',
            'start_date' => 'm.fecha_inicio_local',
            'status' => 'm.estado_actual',
            'created_at' => 'm.creado_at_utc',
        ];
        if ($workplaceId < 1 || $page < 1 || $perPage < 1 || $perPage > 100
            || !isset($sortColumns[$sortBy]) || !in_array($sortDirection, ['asc', 'desc'], true)) {
            return ['ok' => false, 'error' => 'invalid_request'];
        }
        if (!(($this->authorizeRead)($actor, $workplaceId))) {
            return ['ok' => false, 'error' => 'permission_denied'];
        }
        $normalized = self::normalizeFilters($filters);
        if ($normalized === null) return ['ok' => false, 'error' => 'invalid_filter'];

        $readStage = 'build_filtered_query';
        try {
            $base = $this->baseListQuery($workplaceId, $normalized);
            $readStage = 'count_filtered';
            $total = (int) (clone $base)->count();

            $readStage = 'build_scope_query';
            $scopeOnly = self::normalizeFilters([]);
            $readStage = 'count_scope';
            $recordsTotal = (int) $this->baseListQuery($workplaceId, $scopeOnly)->count();

            $readStage = 'fetch_page';
            $rows = $base->orderBy($sortColumns[$sortBy], $sortDirection)
                ->orderByDesc('m.id')
                ->offset(($page - 1) * $perPage)
                ->limit($perPage)
                ->get();

            $readStage = 'map_page';
            $items = $rows->map(static fn(object $row): array => self::mapListRow($row))->all();
            $masterIds = array_values(array_filter(array_map(static fn(array $item): int => (int) $item['_master_id'], $items)));
            $revisionMap = [];
            $currentRevisionIdByMaster = [];
            if ($masterIds !== []) {
                $readStage = 'fetch_revisions';
                $actorMeta = self::actorJoinSchemaMetadata();
                $hasPolicyProvenance = Capsule::schema('default')->hasColumn('op_rh_v2_incidencias_revisiones', 'id_politica_m11');
                $revisionSelect = [
                    'op_rh_v2_incidencias_revisiones.id as revision_id',
                    'op_rh_v2_incidencias_revisiones.id_incidencia_maestro',
                    'op_rh_v2_incidencias_revisiones.revision_numero',
                    'op_rh_v2_incidencias_revisiones.estado_revision',
                    'op_rh_v2_incidencias_revisiones.motivo',
                    'op_rh_v2_incidencias_revisiones.folio_evidencia',
                    'op_rh_v2_incidencias_revisiones.creado_por_usuario_id',
                    'op_rh_v2_incidencias_revisiones.aprobado_por_usuario_id',
                    'op_rh_v2_incidencias_revisiones.creado_at_utc',
                ];
                if ($actorMeta['has_nombre']) {
                    $revisionSelect[] = 'created_actor.nombre as created_by_full_name';
                    $revisionSelect[] = 'decision_actor.nombre as approved_by_full_name';
                }
                if ($actorMeta['has_usuario']) {
                    $revisionSelect[] = 'created_actor.usuario as created_by_login';
                    $revisionSelect[] = 'decision_actor.usuario as approved_by_login';
                }
                if ($actorMeta['has_position_join']) {
                    $revisionSelect[] = 'created_pos.puesto as created_by_position';
                    $revisionSelect[] = 'decision_pos.puesto as approved_by_position';
                }
                if ($hasPolicyProvenance) {
                    $revisionSelect[] = 'op_rh_v2_incidencias_revisiones.id_politica_m11';
                }
                $revQuery = Capsule::connection('default')->table('op_rh_v2_incidencias_revisiones')
                    ->leftJoin('tb_usuarios as created_actor', 'created_actor.id', '=', 'op_rh_v2_incidencias_revisiones.creado_por_usuario_id')
                    ->leftJoin('tb_usuarios as decision_actor', 'decision_actor.id', '=', 'op_rh_v2_incidencias_revisiones.aprobado_por_usuario_id');
                if ($actorMeta['has_position_join']) {
                    $revQuery->leftJoin('op_rh_puestos as created_pos', 'created_pos.id', '=', 'created_actor.id_puesto')
                        ->leftJoin('op_rh_puestos as decision_pos', 'decision_pos.id', '=', 'decision_actor.id_puesto');
                }
                $revisionRows = $revQuery
                    ->whereIn('op_rh_v2_incidencias_revisiones.id_incidencia_maestro', $masterIds)
                    ->orderBy('op_rh_v2_incidencias_revisiones.id_incidencia_maestro')
                    ->orderBy('op_rh_v2_incidencias_revisiones.revision_numero')
                    ->get($revisionSelect);
                foreach ($revisionRows as $revision) {
                    $mId = (int) $revision->id_incidencia_maestro;
                    $revNum = (int) $revision->revision_numero;
                    $revisionMap[$mId][] = self::mapRevisionRow($revision, $hasPolicyProvenance);
                    $currentRevisionIdByMaster[$mId][$revNum] = (int) ($revision->revision_id ?? 0);
                }
            }
            $readStage = 'attach_revisions';
            $workplaceTimezone = $this->resolveDisplayTimezone($workplaceId);
            $appliedRevisionIds = $this->readAppliedRevisionIdSet($items, $currentRevisionIdByMaster);
            $policyRulesCache = [];
            foreach ($items as &$item) {
                $mId = (int) $item['_master_id'];
                $revs = $revisionMap[$mId] ?? [];
                $currRevNum = (int) ($item['current_revision'] ?? 0);
                $currRevId = $currentRevisionIdByMaster[$mId][$currRevNum] ?? 0;
                $item['revisions'] = $revs;
                $item = $this->enrichIncidencePresentation(
                    $item,
                    $workplaceId,
                    $workplaceTimezone,
                    $currRevId > 0 && isset($appliedRevisionIds[$currRevId]),
                    $policyRulesCache
                );
                unset($item['_master_id']);
            }
            unset($item);
            return ['ok' => true, 'data' => [
                'items' => $items,
                'pagination' => [
                    'page' => $page,
                    'per_page' => $perPage,
                    'total_records' => $total,
                    'records_total' => $recordsTotal,
                    'total_pages' => $total === 0 ? 0 : (int) ceil($total / $perPage),
                ],
            ]];
        } catch (Throwable $exception) {
            $sqlState = null;
            for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
                $candidate = $cause instanceof \PDOException && is_array($cause->errorInfo ?? null)
                    ? ($cause->errorInfo[0] ?? null)
                    : null;
                if (!is_string($candidate)) {
                    $candidate = (string) $cause->getCode();
                }
                if (preg_match('/\A[A-Z0-9]{5}\z/i', $candidate) === 1) {
                    $sqlState = strtoupper($candidate);
                    break;
                }
            }
            Logger::error('M06 incidence SQL list read failed', [
                'exception_class' => $exception::class,
                'sqlstate' => $sqlState,
                'stage' => $readStage,
            ]);
            return ['ok' => false, 'error' => 'sql_read_failed'];
        }
    }

    /** @return array{ok:bool,data?:array,error?:string} */
    public function detail(Usuario $actor, int $workplaceId, string $uuid): array
    {
        if ($workplaceId < 1 || !self::isUuid($uuid)) return ['ok' => false, 'error' => 'invalid_request'];
        if (!(($this->authorizeRead)($actor, $workplaceId))) return ['ok' => false, 'error' => 'permission_denied'];
        try {
            $master = Capsule::connection('default')->table('op_rh_v2_incidencias_maestro as m')
                ->leftJoin('op_rh_personal as p', 'p.id', '=', 'm.id_personal')
                ->where('m.uuid_incidencia', $uuid)
                ->where('m.id_localidad', $workplaceId)
                ->select([
                    'm.id', 'm.uuid_incidencia', 'm.id_personal', 'm.id_localidad', 'm.id_estacion',
                    'm.tipo_incidencia', 'm.alcance_incidencia', 'm.fecha_inicio_local', 'm.fecha_fin_local',
                    'm.estado_actual', 'm.revision_actual', 'm.creado_at_utc', 'm.actualizado_at_utc',
                    'p.nombre_completo', 'p.no_colaborador',
                ])->first();
            if ($master === null) return ['ok' => false, 'error' => 'not_found'];
            $actorMeta = self::actorJoinSchemaMetadata();
            $hasPolicyProvenance = Capsule::schema('default')->hasColumn('op_rh_v2_incidencias_revisiones', 'id_politica_m11');
            $revisionSelect = [
                'op_rh_v2_incidencias_revisiones.id as revision_id',
                'op_rh_v2_incidencias_revisiones.revision_numero',
                'op_rh_v2_incidencias_revisiones.estado_revision',
                'op_rh_v2_incidencias_revisiones.motivo',
                'op_rh_v2_incidencias_revisiones.folio_evidencia',
                'op_rh_v2_incidencias_revisiones.creado_por_usuario_id',
                'op_rh_v2_incidencias_revisiones.aprobado_por_usuario_id',
                'op_rh_v2_incidencias_revisiones.creado_at_utc',
            ];
            if ($actorMeta['has_nombre']) {
                $revisionSelect[] = 'created_actor.nombre as created_by_full_name';
                $revisionSelect[] = 'decision_actor.nombre as approved_by_full_name';
            }
            if ($actorMeta['has_usuario']) {
                $revisionSelect[] = 'created_actor.usuario as created_by_login';
                $revisionSelect[] = 'decision_actor.usuario as approved_by_login';
            }
            if ($actorMeta['has_position_join']) {
                $revisionSelect[] = 'created_pos.puesto as created_by_position';
                $revisionSelect[] = 'decision_pos.puesto as approved_by_position';
            }
            if ($hasPolicyProvenance) {
                $revisionSelect[] = 'op_rh_v2_incidencias_revisiones.id_politica_m11';
            }
            $revQuery = Capsule::connection('default')->table('op_rh_v2_incidencias_revisiones')
                ->leftJoin('tb_usuarios as created_actor', 'created_actor.id', '=', 'op_rh_v2_incidencias_revisiones.creado_por_usuario_id')
                ->leftJoin('tb_usuarios as decision_actor', 'decision_actor.id', '=', 'op_rh_v2_incidencias_revisiones.aprobado_por_usuario_id');
            if ($actorMeta['has_position_join']) {
                $revQuery->leftJoin('op_rh_puestos as created_pos', 'created_pos.id', '=', 'created_actor.id_puesto')
                    ->leftJoin('op_rh_puestos as decision_pos', 'decision_pos.id', '=', 'decision_actor.id_puesto');
            }
            $rawRevisions = $revQuery
                ->where('op_rh_v2_incidencias_revisiones.id_incidencia_maestro', (int) $master->id)
                ->orderBy('op_rh_v2_incidencias_revisiones.revision_numero')
                ->get($revisionSelect);
            $revisions = [];
            $currentRevId = 0;
            foreach ($rawRevisions as $row) {
                $revisions[] = self::mapRevisionRow($row, $hasPolicyProvenance);
                if ((int) $row->revision_numero === (int) $master->revision_actual) {
                    $currentRevId = (int) ($row->revision_id ?? 0);
                }
            }
            $detail = self::mapDetail($master, $revisions);
            $workplaceTimezone = $this->resolveDisplayTimezone($workplaceId);
            $appliedIds = $currentRevId > 0
                ? $this->readAppliedRevisionIdSet([['_master_id' => (int) $master->id, 'current_status' => (string) $master->estado_actual, 'current_revision' => (int) $master->revision_actual]], [(int) $master->id => [(int) $master->revision_actual => $currentRevId]])
                : [];
            $policyRulesCache = [];
            $detail = $this->enrichIncidencePresentation($detail, $workplaceId, $workplaceTimezone, $currentRevId > 0 && isset($appliedIds[$currentRevId]), $policyRulesCache);
            return ['ok' => true, 'data' => $detail];
        } catch (Throwable) {
            return ['ok' => false, 'error' => 'sql_read_failed'];
        }
    }

    /** @return array{ready:bool,reason:string} */
    public function writeReadiness(): array
    {
        try {
            if (!(($this->writerGate)())) return ['ready' => false, 'reason' => 'm06_writer_gate_closed'];
        } catch (Throwable) {
            return ['ready' => false, 'reason' => 'm06_writer_gate_closed'];
        }
        try {
            if (!(($this->schemaPreflight)())) return ['ready' => false, 'reason' => 'schema_preflight_failed'];
        } catch (Throwable) {
            return ['ready' => false, 'reason' => 'schema_preflight_failed'];
        }
        return ['ready' => true, 'reason' => 'ready'];
    }

    /** @return array{ok:bool,data?:array,error?:string} */
    public function create(
        Usuario $actor,
        int $workplaceId,
        int $workerId,
        string $category,
        string $startDate,
        string $endDate,
        string $reason,
        ?string $evidenceReference,
        string $idempotencyKey
    ): array {
        if ($workplaceId < 1 || $workerId < 1 || !in_array($category, self::CATEGORIES, true)
            || !self::isCivilDate($startDate) || !self::isCivilDate($endDate) || $endDate < $startDate
            || trim($reason) === '' || mb_strlen($reason, 'UTF-8') > 5000
            || ($evidenceReference !== null && mb_strlen($evidenceReference, 'UTF-8') > 100)
            || !preg_match('/\A[A-Za-z0-9._:-]{1,64}\z/D', $idempotencyKey)) {
            return ['ok' => false, 'error' => 'invalid_request'];
        }
        if (!(($this->authorizeCreate)($actor, $workplaceId))) return ['ok' => false, 'error' => 'permission_denied'];
        $readiness = $this->writeReadiness();
        if (!$readiness['ready']) return ['ok' => false, 'error' => $readiness['reason']];

        $reason = trim(str_replace(["\r\n", "\r"], "\n", $reason));
        $evidenceReference = $evidenceReference === null || trim($evidenceReference) === '' ? null : trim($evidenceReference);
        $uuid = self::uuidV5ForIdempotencyKey($idempotencyKey);
        $policy = $this->policyForPeriod($workplaceId, $startDate, $endDate);
        if (!($policy['ok'] ?? false)) return ['ok' => false, 'error' => (string) ($policy['error'] ?? 'policy_unavailable')];
        $requiresDirection = $policy['rules'][$category] ?? null;
        if (!is_bool($requiresDirection) || (int) ($policy['policy_id'] ?? 0) < 1
            || (!$requiresDirection && !in_array($category, self::DIRECT_CATEGORIES, true))) {
            return ['ok' => false, 'error' => 'policy_unavailable'];
        }
        $initialStatus = $requiresDirection ? self::STATUS_PENDING : self::STATUS_ACTIVE;
        $initialApprover = $requiresDirection ? null : (int) $actor->id;
        if (!(($this->workerCoversPeriod)($workerId, $workplaceId, $startDate, $endDate, (string) $policy['timezone']))) {
            return ['ok' => false, 'error' => 'worker_scope_unverified'];
        }

        $connection = Capsule::connection('default');
        try {
            $created = $connection->transaction(function () use (
                $connection, $actor, $workplaceId, $workerId, $category, $startDate, $endDate,
                $reason, $evidenceReference, $uuid, $initialStatus, $initialApprover, $policy, $requiresDirection
            ): array {
                $locality = RhLocalidad::query()->whereKey($workplaceId)->lockForUpdate()->first();
                if ($locality === null) throw new DomainException('workplace_not_found');
                $worker = RhPersonal::query()->whereKey($workerId)->where('estado', 1)->lockForUpdate()->first();
                if ($worker === null) throw new DomainException('worker_not_found');

                $existing = Capsule::connection('default')->table('op_rh_v2_incidencias_maestro')
                    ->where('uuid_incidencia', $uuid)->lockForUpdate()->first();
                if ($existing !== null) {
                    $revision = Capsule::connection('default')->table('op_rh_v2_incidencias_revisiones')
                        ->where('id_incidencia_maestro', (int) $existing->id)
                        ->where('revision_numero', 1)->lockForUpdate()->first();
                    if (!self::sameCreatePayload($existing, $revision, $actor, $workplaceId, $workerId, $category,
                        $startDate, $endDate, $reason, $evidenceReference, $initialStatus, (int) $policy['policy_id'])) {
                        throw new DomainException('idempotency_conflict');
                    }
                    return ['uuid' => $uuid, 'replayed' => true];
                }

                // Recheck at the point of insertion; an earlier preview or a
                // request that crossed local midnight cannot authorize a late write.
                $currentPolicy = $this->policyForPeriod($workplaceId, $startDate, $endDate);
                if (!($currentPolicy['ok'] ?? false)) throw new DomainException((string) ($currentPolicy['error'] ?? 'policy_unavailable'));
                if ((int) ($currentPolicy['policy_id'] ?? 0) !== (int) $policy['policy_id']
                    || ($currentPolicy['rules'][$category] ?? null) !== $requiresDirection) {
                    throw new DomainException('policy_changed_retry');
                }
                if (!(($this->workerCoversPeriod)($workerId, $workplaceId, $startDate, $endDate, (string) $currentPolicy['timezone']))) {
                    throw new DomainException('worker_scope_unverified');
                }

                $createdAt = ($this->clock)()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
                $masterId = (int) Capsule::connection('default')->table('op_rh_v2_incidencias_maestro')->insertGetId([
                    'uuid_incidencia' => $uuid,
                    'id_personal' => $workerId,
                    'id_estacion' => null,
                    'id_localidad' => $workplaceId,
                    'tipo_incidencia' => $category,
                    'alcance_incidencia' => 'WORKER',
                    'fecha_inicio_local' => $startDate,
                    'fecha_fin_local' => $endDate,
                    'estado_actual' => $initialStatus,
                    'revision_actual' => 1,
                    'creado_at_utc' => $createdAt,
                    'actualizado_at_utc' => $createdAt,
                ]);
                if ($masterId < 1) throw new DomainException('master_insert_failed');
                Capsule::connection('default')->table('op_rh_v2_incidencias_revisiones')->insert([
                    'id_incidencia_maestro' => $masterId,
                    'revision_numero' => 1,
                    'estado_revision' => $initialStatus,
                    'motivo' => $reason,
                    'folio_evidencia' => $evidenceReference,
                    'creado_por_usuario_id' => (int) $actor->id,
                    'aprobado_por_usuario_id' => $initialApprover,
                    'id_politica_m11' => (int) $policy['policy_id'],
                    'creado_at_utc' => $createdAt,
                ]);
                return ['uuid' => $uuid, 'replayed' => false];
            });
        } catch (DomainException $exception) {
            return ['ok' => false, 'error' => $exception->getMessage()];
        } catch (Throwable) {
            // A concurrent replay can win the unique UUID index. Re-read and
            // compare the persisted original payload before calling it success.
            $created = ['uuid' => $uuid, 'replayed' => true];
        }

        $readback = $this->detail($actor, $workplaceId, (string) $created['uuid']);
        $data = $readback['data'] ?? [];
        $first = is_array($data['revisions'][0] ?? null) ? $data['revisions'][0] : [];
        if (($readback['ok'] ?? false) !== true
            || (int) ($data['worker_id'] ?? 0) !== $workerId
            || (int) ($data['workplace_id'] ?? 0) !== $workplaceId
            || (string) ($data['category'] ?? '') !== $category
            || (string) ($data['scope'] ?? '') !== 'WORKER'
            || (string) ($data['start_date'] ?? '') !== $startDate
            || (string) ($data['end_date'] ?? '') !== $endDate
            || (string) ($data['current_status'] ?? '') !== $initialStatus
            || (int) ($data['current_revision'] ?? 0) !== 1
            || (int) ($first['revision_number'] ?? 0) !== 1
            || (string) ($first['status'] ?? '') !== $initialStatus
            || (int) ($first['policy_id'] ?? 0) !== (int) $policy['policy_id']
            || (int) ($first['created_by_user_id'] ?? 0) !== (int) $actor->id
            || (string) ($first['reason'] ?? '') !== $reason
            || ($first['evidence_reference'] ?? null) !== $evidenceReference
            || (int) ($first['approved_by_user_id'] ?? 0) !== (int) ($initialApprover ?? 0)) {
            return ['ok' => false, 'error' => 'readback_unconfirmed'];
        }
        return ['ok' => true, 'data' => ['incidence' => $data, 'replayed' => (bool) ($created['replayed'] ?? false)]];
    }

    /** Append a content revision while preserving the current lifecycle state. */
    public function appendRevision(
        Usuario $actor,
        int $workplaceId,
        string $uuid,
        int $expectedRevision,
        string $reason,
        ?string $evidenceReference = null,
        ?string $startDate = null,
        ?string $endDate = null
    ): array {
        $reason = self::normalizeText($reason);
        $evidenceReference = self::normalizeOptionalText($evidenceReference);
        if ($workplaceId < 1 || !self::isUuid($uuid) || $expectedRevision < 1
            || $reason === '' || mb_strlen($reason, 'UTF-8') > 5000
            || ($evidenceReference !== null && mb_strlen($evidenceReference, 'UTF-8') > 100)
            || ($startDate !== null && !self::isCivilDate($startDate))
            || ($endDate !== null && !self::isCivilDate($endDate))) {
            return ['ok' => false, 'error' => 'invalid_request'];
        }
        if (!(($this->authorizeRevision)($actor, $workplaceId))) return ['ok' => false, 'error' => 'permission_denied'];
        $readiness = $this->writeReadiness();
        if (!$readiness['ready']) return ['ok' => false, 'error' => $readiness['reason']];

        return $this->appendPersistedRevision(
            $actor, $workplaceId, $uuid, $expectedRevision, null, $reason,
            $evidenceReference, $startDate, $endDate
        );
    }

    /** Execute one of the four contract-defined lifecycle transitions. */
    public function transition(
        Usuario $actor,
        int $workplaceId,
        string $uuid,
        string $action,
        int $expectedRevision,
        string $reason,
        ?string $evidenceReference = null
    ): array {
        $targets = [
            'resolve' => self::STATUS_RESOLVED,
            'authorize' => self::STATUS_ACTIVE,
            'reject' => self::STATUS_REJECTED,
            'revoke' => self::STATUS_CANCELLED,
        ];
        $reason = self::normalizeText($reason);
        $evidenceReference = self::normalizeOptionalText($evidenceReference);
        $requiredReason = $action !== 'authorize';
        if ($workplaceId < 1 || !self::isUuid($uuid) || $expectedRevision < 1 || !isset($targets[$action])
            || ($requiredReason && $reason === '') || mb_strlen($reason, 'UTF-8') > 5000
            || ($evidenceReference !== null && mb_strlen($evidenceReference, 'UTF-8') > 100)) {
            return ['ok' => false, 'error' => 'invalid_request'];
        }
        if (!(($this->authorizeLifecycle)($actor, $workplaceId, $action))) return ['ok' => false, 'error' => 'permission_denied'];
        $readiness = $this->writeReadiness();
        if (!$readiness['ready']) return ['ok' => false, 'error' => $readiness['reason']];

        return $this->appendPersistedRevision(
            $actor, $workplaceId, $uuid, $expectedRevision, $targets[$action],
            $reason, $evidenceReference, null, null, $action
        );
    }

    /** @return array{ok:bool,data?:array,error?:string} */
    private function appendPersistedRevision(
        Usuario $actor,
        int $workplaceId,
        string $uuid,
        int $expectedRevision,
        ?string $targetStatus,
        string $reason,
        ?string $evidenceReference,
        ?string $startDate,
        ?string $endDate,
        ?string $action = null
    ): array {
        $connection = Capsule::connection('default');
        $newRevision = $expectedRevision + 1;
        $statusForRetry = $targetStatus;
        try {
            $write = $connection->transaction(function () use (
                $connection, $actor, $workplaceId, $uuid, $expectedRevision, $newRevision,
                $targetStatus, $statusForRetry, $reason, $evidenceReference, $startDate, $endDate, $action
            ): array {
                $master = $connection->table('op_rh_v2_incidencias_maestro')
                    ->where('uuid_incidencia', $uuid)->where('id_localidad', $workplaceId)
                    ->lockForUpdate()->first();
                if ($master === null) throw new DomainException('incidence_not_found');
                if ((int) ($actor->id ?? 0) < 1) throw new DomainException('unauthenticated');
                $currentNumber = (int) $master->revision_actual;
                $latest = $connection->table('op_rh_v2_incidencias_revisiones')
                    ->where('id_incidencia_maestro', (int) $master->id)
                    ->orderByDesc('revision_numero')->lockForUpdate()->first();
                if ($latest === null || (int) $latest->revision_numero !== $currentNumber) {
                    throw new DomainException('persisted_data_inconsistent');
                }
                $effectiveStart = $startDate ?? (string) $master->fecha_inicio_local;
                $effectiveEnd = $endDate ?? (string) $master->fecha_fin_local;
                $nextStatus = $targetStatus ?? (string) $master->estado_actual;
                $approvedBy = in_array($action, ['authorize', 'reject', 'revoke'], true) ? (int) $actor->id : null;
                $policyId = $latest->id_politica_m11 === null ? null : (int) $latest->id_politica_m11;
                $legacyPolicyResolved = $policyId === null || $policyId < 1;
                if ($legacyPolicyResolved) {
                    $originalTimestamp = (string) $master->creado_at_utc;
                    $timestampFormat = str_contains($originalTimestamp, '.') ? 'Y-m-d H:i:s.u' : 'Y-m-d H:i:s';
                    $originalCreatedAt = DateTimeImmutable::createFromFormat(
                        '!' . $timestampFormat, $originalTimestamp, new DateTimeZone('UTC')
                    );
                    if (!$originalCreatedAt || $originalCreatedAt->format('Y-m-d H:i:s') !== substr($originalTimestamp, 0, 19)
                        || !preg_match('/\\A\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2}:\\d{2}(?:\\.\\d{1,6})?\\z/D', $originalTimestamp)) {
                        throw new DomainException('historical_policy_unavailable');
                    }
                    $historicalPolicy = $this->policyForPeriod(
                        $workplaceId,
                        (string) $master->fecha_inicio_local,
                        (string) $master->fecha_fin_local,
                        $originalCreatedAt,
                        false
                    );
                    if (!($historicalPolicy['ok'] ?? false)
                        || !is_int($historicalPolicy['policy_id'] ?? null)
                        || $historicalPolicy['policy_id'] < 1
                        || !is_bool($historicalPolicy['rules'][(string) $master->tipo_incidencia] ?? null)) {
                        throw new DomainException('historical_policy_unavailable');
                    }
                    $policyId = $historicalPolicy['policy_id'];
                }
                if ($policyId === null || $policyId < 1) throw new DomainException('historical_policy_unavailable');
                $pinnedRules = $this->readPinnedPolicyRules($connection, $policyId, $workplaceId);
                $requiresDirection = $pinnedRules[(string) $master->tipo_incidencia] ?? null;
                if (!is_bool($requiresDirection)) {
                    throw new DomainException($legacyPolicyResolved ? 'historical_policy_unavailable' : 'policy_unavailable');
                }
                // Pre-migration pending incidences must remain subject to Direction review,
                // even when their original revision did not persist the M11 policy ID.
                if ($legacyPolicyResolved) $requiresDirection = true;
                if ($currentNumber === $newRevision && $this->matchesSemanticReplay(
                    $master, $latest, $actor, $nextStatus, $reason, $evidenceReference,
                    $effectiveStart, $effectiveEnd, $approvedBy
                )) {
                    return ['revision' => $newRevision, 'status' => $nextStatus, 'policy_id' => $policyId, 'replayed' => true];
                }
                if ($action === 'authorize'
                    && (!$requiresDirection || (int) $latest->creado_por_usuario_id === (int) $actor->id
                        || !in_array((string) $master->estado_actual, [self::STATUS_PENDING, self::STATUS_RESOLVED], true))) {
                    throw new DomainException('invalid_lifecycle_transition');
                }
                if ($action === 'reject' && (!$requiresDirection
                    || !in_array((string) $master->estado_actual, [self::STATUS_PENDING, self::STATUS_RESOLVED], true))) {
                    throw new DomainException('invalid_lifecycle_transition');
                }
                if ($action === 'revoke' && (string) $master->estado_actual !== self::STATUS_ACTIVE) {
                    throw new DomainException('invalid_lifecycle_transition');
                }

                if ($currentNumber !== $expectedRevision) throw new DomainException('stale_revision_conflict');
                if ($effectiveEnd < $effectiveStart) throw new DomainException('invalid_request');
                $blockedStatuses = match ($action) {
                    null => [self::STATUS_CANCELLED, 'REVOKED', self::STATUS_REJECTED],
                    'resolve', 'revoke' => [self::STATUS_CANCELLED, 'REVOKED'],
                    default => [self::STATUS_CANCELLED, 'REVOKED', self::STATUS_REJECTED],
                };
                if (in_array((string) $master->estado_actual, $blockedStatuses, true)) {
                    throw new DomainException('invalid_lifecycle_transition');
                }

                if ($effectiveStart !== (string) $master->fecha_inicio_local || $effectiveEnd !== (string) $master->fecha_fin_local) {
                    $originalTimestamp = (string) $master->creado_at_utc;
                    $timestampFormat = str_contains($originalTimestamp, '.') ? 'Y-m-d H:i:s.u' : 'Y-m-d H:i:s';
                    $originalCreatedAt = DateTimeImmutable::createFromFormat('!' . $timestampFormat, $originalTimestamp, new DateTimeZone('UTC'));
                    if (!$originalCreatedAt || $originalCreatedAt->format('Y-m-d H:i:s') !== substr($originalTimestamp, 0, 19)
                        || !preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d{1,6})?\z/D', $originalTimestamp)) {
                        throw new DomainException('persisted_data_inconsistent');
                    }
                    $periodPolicy = $this->policyForPeriod($workplaceId, $effectiveStart, $effectiveEnd, $originalCreatedAt);
                    if (!($periodPolicy['ok'] ?? false)) throw new DomainException((string) ($periodPolicy['error'] ?? 'policy_unavailable'));
                    $timezone = (string) $periodPolicy['timezone'];
                    $policyId = (int) $periodPolicy['policy_id'];
                    $requiresDirection = $periodPolicy['rules'][(string) $master->tipo_incidencia] ?? null;
                    if (!is_bool($requiresDirection)
                        || (!$requiresDirection && !in_array((string) $master->tipo_incidencia, self::DIRECT_CATEGORIES, true))) {
                        throw new DomainException('policy_unavailable');
                    }
                    $nextStatus = $requiresDirection ? self::STATUS_PENDING : self::STATUS_ACTIVE;
                    $approvedBy = $requiresDirection ? null : (int) $actor->id;
                    if (!(($this->workerCoversPeriod)(
                        (int) $master->id_personal, $workplaceId, $effectiveStart, $effectiveEnd, $timezone
                    ))) throw new DomainException('worker_scope_unverified');
                }

                if ($action === null) {
                    $nextStatus = $requiresDirection ? self::STATUS_PENDING : self::STATUS_ACTIVE;
                    $approvedBy = $requiresDirection ? null : (int) $actor->id;
                }

                $createdAt = ($this->clock)()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
                $connection->table('op_rh_v2_incidencias_revisiones')->insert([
                    'id_incidencia_maestro' => (int) $master->id,
                    'revision_numero' => $newRevision,
                    'estado_revision' => $nextStatus,
                    'motivo' => $reason === '' ? null : $reason,
                    'folio_evidencia' => $evidenceReference,
                    'creado_por_usuario_id' => (int) $actor->id,
                    'aprobado_por_usuario_id' => $approvedBy,
                    'id_politica_m11' => $policyId,
                    'creado_at_utc' => $createdAt,
                ]);
                $updated = $connection->table('op_rh_v2_incidencias_maestro')
                    ->where('id', (int) $master->id)->where('id_localidad', $workplaceId)
                    ->where('revision_actual', $expectedRevision)
                    ->update([
                        'fecha_inicio_local' => $effectiveStart,
                        'fecha_fin_local' => $effectiveEnd,
                        'estado_actual' => $nextStatus,
                        'revision_actual' => $newRevision,
                        'actualizado_at_utc' => $createdAt,
                    ]);
                if ($updated !== 1) throw new DomainException('stale_revision_conflict');
                return ['revision' => $newRevision, 'status' => $nextStatus, 'policy_id' => $policyId, 'replayed' => false];
            });
        } catch (DomainException $exception) {
            return ['ok' => false, 'error' => $exception->getMessage()];
        } catch (Throwable) {
            return ['ok' => false, 'error' => 'sql_write_failed'];
        }

        $readback = $this->detail($actor, $workplaceId, $uuid);
        $data = $readback['data'] ?? [];
        $latestRead = is_array($data['revisions'] ?? null) ? end($data['revisions']) : null;
        $expectedStart = $startDate ?? (string) ($data['start_date'] ?? '');
        $expectedEnd = $endDate ?? (string) ($data['end_date'] ?? '');
        $target = $statusForRetry ?? (string) ($data['current_status'] ?? '');
        if (!($readback['ok'] ?? false) || !is_array($latestRead)
            || (int) ($data['workplace_id'] ?? 0) !== $workplaceId
            || (int) ($data['current_revision'] ?? 0) !== (int) $write['revision']
            || (string) ($data['current_status'] ?? '') !== $target
            || (string) ($data['start_date'] ?? '') !== $expectedStart
            || (string) ($data['end_date'] ?? '') !== $expectedEnd
            || (int) ($latestRead['revision_number'] ?? 0) !== (int) $write['revision']
            || (string) ($latestRead['status'] ?? '') !== $target
            || (int) ($latestRead['policy_id'] ?? 0) !== (int) ($write['policy_id'] ?? 0)
            || (int) ($latestRead['created_by_user_id'] ?? 0) !== (int) $actor->id
            || (string) ($latestRead['reason'] ?? '') !== $reason
            || ($latestRead['evidence_reference'] ?? null) !== $evidenceReference
            || (in_array($action, ['authorize', 'reject', 'revoke'], true)
                && (int) ($latestRead['approved_by_user_id'] ?? 0) !== (int) $actor->id)) {
            return ['ok' => false, 'error' => 'readback_unconfirmed'];
        }
        return ['ok' => true, 'data' => ['incidence' => $data, 'replayed' => (bool) $write['replayed']]];
    }

    private function matchesSemanticReplay(
        object $master,
        object $revision,
        Usuario $actor,
        string $status,
        string $reason,
        ?string $evidenceReference,
        string $startDate,
        string $endDate,
        ?int $approvedBy
    ): bool {
        return (string) $master->estado_actual === $status
            && (string) $master->fecha_inicio_local === $startDate
            && (string) $master->fecha_fin_local === $endDate
            && (string) $revision->estado_revision === $status
            && (string) ($revision->motivo ?? '') === $reason
            && ($revision->folio_evidencia === null ? null : (string) $revision->folio_evidencia) === $evidenceReference
            && (int) $revision->creado_por_usuario_id === (int) $actor->id
            && ($revision->aprobado_por_usuario_id === null ? null : (int) $revision->aprobado_por_usuario_id) === $approvedBy;
    }

    private function timezoneForPeriod(int $workplaceId, string $startDate, string $endDate): ?string
    {
        try {
            $start = ($this->readPolicy)($workplaceId, $startDate);
            $end = $startDate === $endDate ? $start : ($this->readPolicy)($workplaceId, $endDate);
            $startZone = (string) ($start['data']['timezone_id'] ?? '');
            $endZone = (string) ($end['data']['timezone_id'] ?? '');
            return ($start['ok'] ?? false) && ($end['ok'] ?? false)
                && $startZone !== '' && $startZone === $endZone
                && ChecadorOperationalPeriod::isIanaTimezone($startZone)
                ? $startZone : null;
        } catch (Throwable) {
            return null;
        }
    }

    private static function normalizeText(string $value): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", $value));
    }

    private static function normalizeOptionalText(?string $value): ?string
    {
        if ($value === null) return null;
        $value = trim($value);
        return $value === '' ? null : $value;
    }

    /** Deterministic v5 aggregate identity; the idempotency key remains client-held on retry. */
    public static function uuidV5ForIdempotencyKey(string $key): string
    {
        $namespace = hex2bin(str_replace('-', '', self::UUID_NAMESPACE));
        if ($namespace === false) throw new DomainException('invalid_uuid_namespace');
        $hash = sha1($namespace . 'PORTAL3-M06:' . $key, true);
        $hash[6] = chr((ord($hash[6]) & 0x0f) | 0x50);
        $hash[8] = chr((ord($hash[8]) & 0x3f) | 0x80);
        $hex = bin2hex(substr($hash, 0, 16));
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
            . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
    }

    /** Read-only structural preflight on Portal3's default connection. */
    public function mariadbSchemaReady(): bool
    {
        try {
            $connection = Capsule::connection('default');
            if ($connection->getDriverName() !== 'mysql') return false;
            $schema = Capsule::schema('default');
            $required = [
                'op_rh_v2_incidencias_maestro' => [
                    'id', 'uuid_incidencia', 'id_personal', 'id_estacion', 'id_localidad', 'tipo_incidencia',
                    'alcance_incidencia', 'fecha_inicio_local', 'fecha_fin_local', 'estado_actual', 'revision_actual',
                    'creado_at_utc', 'actualizado_at_utc',
                ],
                'op_rh_v2_incidencias_revisiones' => [
                    'id', 'id_incidencia_maestro', 'revision_numero', 'estado_revision', 'motivo', 'folio_evidencia',
                    'creado_por_usuario_id', 'aprobado_por_usuario_id', 'id_politica_m11', 'creado_at_utc',
                ],
            ];
            foreach ($required as $table => $columns) {
                foreach ($columns as $column) if (!$schema->hasColumn($table, $column)) return false;
            }
            if (!$schema->hasColumn('op_rh_v2_attendance_policy_versions', 'incidence_authorization_rules_json')) return false;
            $nullableColumns = $connection->select(
                "SELECT TABLE_NAME, COLUMN_NAME, IS_NULLABLE FROM information_schema.COLUMNS "
                . "WHERE TABLE_SCHEMA = DATABASE() AND ((TABLE_NAME = ? AND COLUMN_NAME = ?) "
                . "OR (TABLE_NAME = ? AND COLUMN_NAME = ?))",
                ['op_rh_v2_incidencias_maestro', 'id_estacion', 'op_rh_v2_incidencias_revisiones', 'aprobado_por_usuario_id']
            );
            $nullableMap = [];
            foreach ($nullableColumns as $column) {
                $nullableMap[$column->TABLE_NAME . '.' . $column->COLUMN_NAME] = strtoupper((string) $column->IS_NULLABLE);
            }
            if (($nullableMap['op_rh_v2_incidencias_maestro.id_estacion'] ?? '') !== 'YES'
                || ($nullableMap['op_rh_v2_incidencias_revisiones.aprobado_por_usuario_id'] ?? '') !== 'YES') {
                return false;
            }
            foreach ([
                'op_rh_localidades', 'op_rh_personal', 'op_rh_personal_localidad_version',
                'op_rh_v2_localidades_zonas_horarias', 'op_rh_v2_attendance_policy_versions',
            ] as $table) {
                if (!$schema->hasTable($table)) return false;
            }
            $tables = $connection->select(
                "SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (?, ?)",
                array_keys($required)
            );
            if (count($tables) !== 2) return false;
            foreach ($tables as $table) if (strtoupper((string) $table->ENGINE) !== 'INNODB') return false;
            $indexes = $connection->select(
                "SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, SUB_PART "
                . "FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() "
                . "AND TABLE_NAME IN (?, ?) ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX",
                array_keys($required)
            );
            $uniqueIndexes = [];
            foreach ($indexes as $index) {
                if ((int) $index->NON_UNIQUE !== 0) continue;
                $key = (string) $index->TABLE_NAME . '.' . (string) $index->INDEX_NAME;
                $uniqueIndexes[$key]['table'] = (string) $index->TABLE_NAME;
                $uniqueIndexes[$key]['columns'][] = (string) $index->COLUMN_NAME;
                $uniqueIndexes[$key]['full_columns'] = ($uniqueIndexes[$key]['full_columns'] ?? true)
                    && $index->SUB_PART === null;
            }
            $hasUniqueColumns = static function (string $table, array $columns) use ($uniqueIndexes): bool {
                foreach ($uniqueIndexes as $index) {
                    if (($index['table'] ?? '') === $table
                        && ($index['columns'] ?? []) === $columns
                        && ($index['full_columns'] ?? false) === true) {
                        return true;
                    }
                }
                return false;
            };
            if (!$hasUniqueColumns('op_rh_v2_incidencias_maestro', ['uuid_incidencia'])
                || !$hasUniqueColumns('op_rh_v2_incidencias_revisiones', ['id_incidencia_maestro', 'revision_numero'])) {
                return false;
            }

            // This existing production schema can lack physical foreign keys.
            // The M06 writer verifies the canonical locality and worker before
            // inserting, and scopes revision/lifecycle operations to the master.
            // Do not reject the entire module solely for absent FK metadata.

            // MariaDB enforces unavailable privileges at each statement; writer
            // transactions roll back on error, and the owner approved the existing
            // shared default principal and its broad grants.
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /** Preview the same historical policy and worker scope enforced on creation. */
    public function registrationDeadline(Usuario $actor, int $workplaceId, int $workerId, string $startDate, string $endDate): array
    {
        if ($workplaceId < 1 || $workerId < 1 || !self::isCivilDate($startDate)
            || !self::isCivilDate($endDate) || $endDate < $startDate) {
            return ['ok' => false, 'error' => 'invalid_request'];
        }
        if (!(($this->authorizeCreate)($actor, $workplaceId))) return ['ok' => false, 'error' => 'permission_denied'];
        $policy = $this->policyForPeriod($workplaceId, $startDate, $endDate);
        if (!($policy['ok'] ?? false) && ($policy['error'] ?? '') !== 'registration_deadline_expired') return $policy;
        if (!(($this->workerCoversPeriod)($workerId, $workplaceId, $startDate, $endDate, (string) $policy['timezone']))) {
            return ['ok' => false, 'error' => 'worker_scope_unverified'];
        }
        return ['ok' => true, 'deadline_date' => $policy['deadline_date'], 'expired' => !($policy['ok'] ?? false)];
    }

    /** @return array{ok:bool,timezone?:string,deadline_date?:string,policy_id?:int,rules?:array<string,bool>,legacy_rules_unconfigured?:bool,error?:string} */
    private function policyForPeriod(
        int $workplaceId,
        string $startDate,
        string $endDate,
        ?DateTimeImmutable $asOf = null,
        bool $enforceDeadline = true
    ): array
    {
        try {
            $start = ($this->readPolicy)($workplaceId, $startDate);
            $end = $startDate === $endDate ? $start : ($this->readPolicy)($workplaceId, $endDate);
            if (!($start['ok'] ?? false) || !($end['ok'] ?? false)) return ['ok' => false, 'error' => 'policy_unavailable'];
            $startData = $start['data'] ?? [];
            $endData = $end['data'] ?? [];
            $startPolicy = $startData['policy'] ?? null;
            $timezone = (string) ($endData['timezone_id'] ?? '');
            if (!ChecadorOperationalPeriod::isIanaTimezone($timezone)
                || !ChecadorOperationalPeriod::isIanaTimezone((string) ($startData['timezone_id'] ?? ''))
                || (string) $startData['timezone_id'] !== $timezone) {
                return ['ok' => false, 'error' => 'workplace_timezone_unresolved'];
            }
            if (($endData['status'] ?? '') !== 'VERSIONED'
                || !is_array($endData['policy'] ?? null)
                || !is_int($endData['policy']['incidence_deadline_days'] ?? null)
                || $endData['policy']['incidence_deadline_days'] < 0
                || $endData['policy']['incidence_deadline_days'] > 30) {
                return ['ok' => false, 'error' => 'policy_unavailable'];
            }
            if (($startData['status'] ?? '') !== 'VERSIONED' || !is_array($startPolicy)
                || !is_int($startPolicy['id'] ?? null) || $startPolicy['id'] < 1) {
                return ['ok' => false, 'error' => 'policy_unavailable'];
            }
            $rules = $startPolicy['incidence_authorization_rules'] ?? null;
            $legacyRulesUnconfigured = false;
            if (self::isCanonicalAuthorizationRules($rules)) {
                // Use the policy effective on the incidence start date.
            } elseif (array_key_exists('incidence_authorization_rules', $startPolicy) && $rules === null) {
                $resolvedRules = $this->readPolicyAuthorizationRules((int) $startPolicy['id'], $workplaceId);
                if (($resolvedRules['status'] ?? '') === 'legacy_null') {
                    $rules = $resolvedRules['rules'];
                    $legacyRulesUnconfigured = true;
                } elseif (($resolvedRules['status'] ?? '') === 'configured') {
                    $rules = $resolvedRules['rules'];
                } else {
                    return ['ok' => false, 'error' => 'policy_unavailable'];
                }
            } else {
                return ['ok' => false, 'error' => 'policy_unavailable'];
            }
            $deadlineDays = $endData['policy']['incidence_deadline_days'];
            $cutoffDate = (new DateTimeImmutable($endDate, new DateTimeZone($timezone)))
                ->modify('+' . $deadlineDays . ' days')->format('Y-m-d');
            $today = ($asOf ?? ($this->clock)())->setTimezone(new DateTimeZone($timezone))->format('Y-m-d');
            if ($enforceDeadline && $today > $endDate && $today > $cutoffDate) return ['ok' => false, 'error' => 'registration_deadline_expired', 'timezone' => $timezone, 'deadline_date' => $cutoffDate];
            return [
                'ok' => true,
                'timezone' => $timezone,
                'deadline_date' => $cutoffDate,
                'policy_id' => (int) $startPolicy['id'],
                'rules' => $rules,
                'legacy_rules_unconfigured' => $legacyRulesUnconfigured,
            ];
        } catch (Throwable) {
            return ['ok' => false, 'error' => 'policy_unavailable'];
        }
    }

    private static function isCanonicalAuthorizationRules(mixed $rules): bool
    {
        if (!is_array($rules) || array_is_list($rules) || count($rules) !== count(self::RULE_TYPES)) return false;
        foreach (self::RULE_TYPES as $type) if (!array_key_exists($type, $rules) || !is_bool($rules[$type])) return false;
        return true;
    }

    private function readPinnedPolicyRules(mixed $connection, int $policyId, int $workplaceId): ?array
    {
        $resolved = $this->readPolicyAuthorizationRules($policyId, $workplaceId, $connection);
        return in_array(($resolved['status'] ?? ''), ['configured', 'legacy_null'], true)
            && is_array($resolved['rules'] ?? null) ? $resolved['rules'] : null;
    }

    /** A genuinely NULL historical JSON remains conservative: all six types require Direction. */
    private function readPolicyAuthorizationRules(int $policyId, int $workplaceId, mixed $connection = null): array
    {
        if ($policyId < 1 || $workplaceId < 1) return ['status' => 'unavailable'];
        try {
            $connection ??= Capsule::connection('default');
            $row = $connection->table('op_rh_v2_attendance_policy_versions')
                ->where('id', $policyId)->where('workplace_id', $workplaceId)
                ->first(['policy_version', 'incidence_authorization_rules_json']);
            if ($row === null) return ['status' => 'unavailable'];
            $json = $row->incidence_authorization_rules_json ?? null;
            if ($json === null) {
                $futureRows = $connection->table('op_rh_v2_attendance_policy_versions')
                    ->where('workplace_id', $workplaceId)
                    ->where('policy_version', '>', (int) ($row->policy_version ?? 0))
                    ->orderBy('policy_version')->get(['incidence_authorization_rules_json']);
                foreach ($futureRows as $futureRow) {
                    $futureJson = $futureRow->incidence_authorization_rules_json ?? null;
                    if (!is_string($futureJson) || $futureJson === '') continue;
                    $futureRules = json_decode($futureJson, true);
                    if (self::isCanonicalAuthorizationRules($futureRules)) {
                        return ['status' => 'legacy_null', 'rules' => self::legacyDirectionRequiredRules()];
                    }
                }
                return ['status' => 'unconfigured'];
            }
            if (!is_string($json) || $json === '') return ['status' => 'invalid'];
            $rules = json_decode($json, true);
            return self::isCanonicalAuthorizationRules($rules)
                ? ['status' => 'configured', 'rules' => $rules] : ['status' => 'invalid'];
        } catch (Throwable) {
            return ['status' => 'unavailable'];
        }
    }

    /** @return array<string,bool> */
    private static function legacyDirectionRequiredRules(): array
    {
        return array_fill_keys(self::RULE_TYPES, true);
    }

    private function canonicalWorkerCoversPeriod(int $workerId, int $workplaceId, string $startDate, string $endDate, string $timezone): bool
    {
        try {
            if (!RhPersonal::query()->whereKey($workerId)->where('estado', 1)->exists()
                || !RhLocalidad::query()->whereKey($workplaceId)->exists()) return false;
            $zone = new DateTimeZone($timezone);
            $rangeStart = (new DateTimeImmutable($startDate . ' 00:00:00', $zone))
                ->setTimezone(new DateTimeZone('UTC'));
            $rangeEnd = (new DateTimeImmutable($endDate . ' 00:00:00', $zone))->modify('+1 day')
                ->setTimezone(new DateTimeZone('UTC'));
            $asOf = ($this->clock)()->setTimezone(new DateTimeZone('UTC'));
            $points = [$rangeStart->format('Y-m-d\TH:i:s.u\Z') => $rangeStart];
            $versions = RhPersonalLocalidadVersion::query()->where('worker_id', $workerId)
                ->where('recorded_at_utc', '<=', $asOf->format('Y-m-d H:i:s.u'))->orderBy('id')->get([
                    'valid_from_utc', 'valid_to_utc', 'recorded_at_utc', 'supersedes_id',
                ]);
            foreach ($versions as $version) {
                foreach ([$version->valid_from_utc, $version->valid_to_utc] as $raw) {
                    if ($raw === null) continue;
                    $point = new DateTimeImmutable((string) $raw, new DateTimeZone('UTC'));
                    if ($point > $rangeStart && $point < $rangeEnd) {
                        $points[$point->format('Y-m-d\TH:i:s.u\Z')] = $point;
                    }
                }
            }
            ksort($points, SORT_STRING);
            $resolver = new WorkerWorkplaceAssignmentResolver($this->clock);
            foreach ($points as $point) {
                if ($point >= $rangeEnd) continue;
                $resolved = $resolver->resolveAssignments(
                    $workerId,
                    $point->format('Y-m-d\TH:i:s.u\Z'),
                    $asOf->format('Y-m-d\TH:i:s.u\Z')
                );
                $assignments = $resolved['assignments'] ?? [];
                if (($resolved['status'] ?? '') !== 'RESOLVED_SINGLE' || count($assignments) !== 1
                    || (int) ($assignments[0]['workplace_id'] ?? 0) !== $workplaceId) return false;
            }
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function baseListQuery(int $workplaceId, array $filters): mixed
    {
        $query = Capsule::connection('default')->table('op_rh_v2_incidencias_maestro as m')
            ->leftJoin('op_rh_v2_incidencias_revisiones as r', static function ($join): void {
                $join->on('r.id_incidencia_maestro', '=', 'm.id')->on('r.revision_numero', '=', 'm.revision_actual');
            })
            ->leftJoin('op_rh_personal as p', 'p.id', '=', 'm.id_personal')
            ->where('m.id_localidad', $workplaceId)
            ->select([
                'm.uuid_incidencia', 'm.id_personal', 'm.id_localidad', 'm.tipo_incidencia', 'm.alcance_incidencia',
                'm.fecha_inicio_local', 'm.fecha_fin_local', 'm.estado_actual', 'm.revision_actual',
                'm.id as _master_id', 'm.creado_at_utc', 'p.nombre_completo', 'p.no_colaborador', 'r.motivo', 'r.folio_evidencia',
                'r.creado_por_usuario_id', 'r.creado_at_utc as revision_creado_at_utc',
            ]);
        if ($filters['worker_id'] !== null) $query->where('m.id_personal', $filters['worker_id']);
        if ($filters['category'] !== null) $query->where('m.tipo_incidencia', $filters['category']);
        if ($filters['status'] !== null) $query->where('m.estado_actual', $filters['status']);
        if ($filters['start_date'] !== null) $query->where('m.fecha_fin_local', '>=', $filters['start_date']);
        if ($filters['end_date'] !== null) $query->where('m.fecha_inicio_local', '<=', $filters['end_date']);
        if ($filters['search'] !== null) {
            $term = addcslashes($filters['search'], "\\%_");
            $like = '%' . $term . '%';
            $categoryLabels = [
                'VACATION' => 'Vacaciones', 'PERMISSION' => 'Permiso', 'DISABILITY' => 'Incapacidad',
                'AUTHORIZED_LATENESS' => 'Retardo autorizado',
                'AUTHORIZED_EARLY_DEPARTURE' => 'Salida anticipada autorizada', 'OFFICIAL_MISSION' => 'Misión oficial',
            ];
            $statusLabels = [
                'PENDING_APPROVAL' => 'Pendiente de autorización',
                'RESOLVED_PENDING_AUTHORIZATION' => 'Resuelta pendiente de autorización', 'ACTIVE' => 'Activa',
                'CANCELLED' => 'Cancelada', 'SUPERSEDED' => 'Sustituida', 'REVIEW_REQUIRED' => 'Requiere revisión',
                'REJECTED' => 'Rechazada', 'REVOKED' => 'Revocada',
            ];
            $categoryMatches = array_keys(array_filter($categoryLabels, static fn(string $label): bool => mb_stripos($label, $filters['search'], 0, 'UTF-8') !== false));
            $statusMatches = array_keys(array_filter($statusLabels, static fn(string $label): bool => mb_stripos($label, $filters['search'], 0, 'UTF-8') !== false));
            $query->where(static function ($searchQuery) use ($like, $categoryMatches, $statusMatches): void {
                $searchQuery->where('p.nombre_completo', 'like', $like)
                    ->orWhere('p.no_colaborador', 'like', $like)
                    ->orWhere('r.motivo', 'like', $like)
                    ->orWhere('m.id_personal', 'like', $like)
                    ->orWhere('m.tipo_incidencia', 'like', $like)
                    ->orWhere('m.estado_actual', 'like', $like)
                    ->orWhere('m.fecha_inicio_local', 'like', $like)
                    ->orWhere('m.fecha_fin_local', 'like', $like)
                    ->orWhere('m.uuid_incidencia', 'like', $like);
                if ($categoryMatches !== []) $searchQuery->orWhereIn('m.tipo_incidencia', $categoryMatches);
                if ($statusMatches !== []) $searchQuery->orWhereIn('m.estado_actual', $statusMatches);
            });
        }
        return $query;
    }

    /** Inspect actor display/position schema safely for both MariaDB and isolated SQLite tests. */
    private static function actorJoinSchemaMetadata(): array
    {
        $schema = Capsule::schema('default');
        $hasNombre = $schema->hasColumn('tb_usuarios', 'nombre');
        $hasUsuario = $schema->hasColumn('tb_usuarios', 'usuario');
        $hasPositionJoin = $schema->hasColumn('tb_usuarios', 'id_puesto')
            && $schema->hasTable('op_rh_puestos')
            && $schema->hasColumn('op_rh_puestos', 'id')
            && $schema->hasColumn('op_rh_puestos', 'puesto');
        return [
            'has_nombre' => $hasNombre,
            'has_usuario' => $hasUsuario,
            'has_position_join' => $hasPositionJoin,
        ];
    }

    private static function mapRevisionRow(object $row, bool $hasPolicyProvenance): array
    {
        $createdFull = trim((string) ($row->created_by_full_name ?? ''));
        $createdLogin = trim((string) ($row->created_by_login ?? ''));
        $approvedFull = trim((string) ($row->approved_by_full_name ?? ''));
        $approvedLogin = trim((string) ($row->approved_by_login ?? ''));
        $createdPos = trim((string) ($row->created_by_position ?? ''));
        $approvedPos = trim((string) ($row->approved_by_position ?? ''));

        return [
            'revision_number' => (int) $row->revision_numero,
            'status' => (string) $row->estado_revision,
            'reason' => $row->motivo === null ? null : (string) $row->motivo,
            'evidence_reference' => $row->folio_evidencia === null ? null : (string) $row->folio_evidencia,
            'policy_id' => !$hasPolicyProvenance || ($row->id_politica_m11 ?? null) === null ? null : (int) $row->id_politica_m11,
            'created_by_user_id' => (int) $row->creado_por_usuario_id,
            'created_by_user_name' => $createdFull !== '' ? $createdFull : ($createdLogin !== '' ? $createdLogin : null),
            'created_by_position' => $createdPos !== '' ? $createdPos : null,
            'approved_by_user_id' => $row->aprobado_por_usuario_id === null ? null : (int) $row->aprobado_por_usuario_id,
            'approved_by_user_name' => $approvedFull !== '' ? $approvedFull : ($approvedLogin !== '' ? $approvedLogin : null),
            'approved_by_position' => $approvedPos !== '' ? $approvedPos : null,
            'created_at_utc' => (string) $row->creado_at_utc,
        ];
    }

    private function resolveDisplayTimezone(int $workplaceId): string
    {
        try {
            $today = gmdate('Y-m-d');
            $policy = ($this->readPolicy)($workplaceId, $today);
            $zone = trim((string) ($policy['data']['timezone_id'] ?? ''));
            if (($policy['ok'] ?? false) && $zone !== '' && ChecadorOperationalPeriod::isIanaTimezone($zone)) {
                return $zone;
            }
        } catch (Throwable) {
        }
        $systemTz = trim((string) date_default_timezone_get());
        if ($systemTz !== '' && ChecadorOperationalPeriod::isIanaTimezone($systemTz)) {
            return $systemTz;
        }
        return 'America/Mexico_City';
    }

    /**
     * Read persisted APPLIED linkage for current ACTIVE revisions without recalculating journeys.
     *
     * @param list<array<string,mixed>> $items
     * @param array<int,array<int,int>> $revisionIdsByMaster
     * @return array<int,true>
     */
    private function readAppliedRevisionIdSet(array $items, array $revisionIdsByMaster): array
    {
        $activeRevIds = [];
        foreach ($items as $item) {
            if ((string) ($item['current_status'] ?? '') !== self::STATUS_ACTIVE) {
                continue;
            }
            $mId = (int) ($item['_master_id'] ?? 0);
            $revNum = (int) ($item['current_revision'] ?? 0);
            $revId = $revisionIdsByMaster[$mId][$revNum] ?? 0;
            if ($revId > 0) {
                $activeRevIds[] = $revId;
            }
        }
        if ($activeRevIds === []) {
            return [];
        }
        try {
            $schema = Capsule::schema('default');
            if (!$schema->hasTable('op_rh_v2_incidencias_aplicaciones')
                || !$schema->hasColumn('op_rh_v2_incidencias_aplicaciones', 'id_incidencia_revision')
                || !$schema->hasColumn('op_rh_v2_incidencias_aplicaciones', 'estado_aplicacion')) {
                return [];
            }
            $rows = Capsule::connection('default')->table('op_rh_v2_incidencias_aplicaciones')
                ->whereIn('id_incidencia_revision', array_values(array_unique($activeRevIds)))
                ->where('estado_aplicacion', 'APPLIED')
                ->pluck('id_incidencia_revision');
            $out = [];
            foreach ($rows as $id) {
                $out[(int) $id] = true;
            }
            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Enrich incidence read payload with local timestamps, M11 effective rule,
     * preserved original reason, administrative situation, and persisted engine linkage.
     *
     * @param array<string,mixed> $item
     * @param array<int,?array<string,bool>> $policyRulesCache
     * @return array<string,mixed>
     */
    private function enrichIncidencePresentation(
        array $item,
        int $workplaceId,
        string $timezone,
        bool $effectiveEngineApplied,
        array &$policyRulesCache
    ): array {
        $revisions = is_array($item['revisions'] ?? null) ? $item['revisions'] : [];
        foreach ($revisions as &$rev) {
            $rev['created_at_local'] = self::formatUtcToLocalDisplay((string) ($rev['created_at_utc'] ?? ''), $timezone);
        }
        unset($rev);
        $item['revisions'] = $revisions;

        $category = (string) ($item['category'] ?? '');
        $status = (string) ($item['current_status'] ?? '');
        $firstRev = $revisions[0] ?? null;
        $latestRev = $revisions !== [] ? $revisions[count($revisions) - 1] : null;

        // Resolve effective M11 requires_direction strictly from pinned policy (or verified historical period policy)
        $requiresDirection = null;
        $pinnedPolicyId = is_array($latestRev) && isset($latestRev['policy_id']) ? (int) $latestRev['policy_id'] : 0;
        if ($pinnedPolicyId > 0) {
            if (!array_key_exists($pinnedPolicyId, $policyRulesCache)) {
                $policyRulesCache[$pinnedPolicyId] = $this->readPinnedPolicyRules(Capsule::connection('default'), $pinnedPolicyId, $workplaceId);
            }
            $rules = $policyRulesCache[$pinnedPolicyId];
            if (is_array($rules) && is_bool($rules[$category] ?? null)) {
                $requiresDirection = $rules[$category];
            }
        } elseif ($latestRev !== null) {
            // Pre-migration NULL policy: legacy conservative treatment requires Direction unless a single direct revision was approved by its creator
            $isSingleDirectActive = count($revisions) === 1
                && $status === self::STATUS_ACTIVE
                && in_array($category, self::DIRECT_CATEGORIES, true)
                && (int) ($latestRev['approved_by_user_id'] ?? 0) === (int) ($latestRev['created_by_user_id'] ?? -1);
            if ($isSingleDirectActive) {
                $requiresDirection = false;
            } else {
                $originalTs = (string) ($item['created_at_utc'] ?? '');
                $fmt = str_contains($originalTs, '.') ? 'Y-m-d H:i:s.u' : 'Y-m-d H:i:s';
                $createdAt = DateTimeImmutable::createFromFormat('!' . $fmt, $originalTs, new DateTimeZone('UTC'));
                if ($createdAt !== false) {
                    $hist = $this->policyForPeriod($workplaceId, (string) ($item['start_date'] ?? ''), (string) ($item['end_date'] ?? ''), $createdAt, false);
                    if (($hist['ok'] ?? false) && is_bool($hist['rules'][$category] ?? null)) {
                        $requiresDirection = true; // Legacy NULL policy stays conservative for Direction review
                    }
                }
            }
        }

        // Preserve original reason separately from decision/resolution notes
        $originalReason = is_array($firstRev) ? self::normalizeOptionalText($firstRev['reason'] ?? null) : null;
        $latestContentReason = $originalReason;
        $decisionReason = null;
        $hadPriorActive = false;
        $authorizationActor = null;
        $authorizationPosition = null;
        $authorizationAtLocal = null;
        $decisionActor = null;
        $decisionPosition = null;
        $decisionAtLocal = null;
        $decisionKind = null;

        foreach ($revisions as $idx => $rev) {
            $revStatus = (string) ($rev['status'] ?? '');
            $revApprovedBy = $rev['approved_by_user_id'] ?? null;
            $revCreatedBy = (int) ($rev['created_by_user_id'] ?? 0);
            $revReason = self::normalizeOptionalText($rev['reason'] ?? null);
            $isDirectCreation = $idx === 0
                && $revStatus === self::STATUS_ACTIVE
                && $revApprovedBy !== null
                && (int) $revApprovedBy === $revCreatedBy
                && $requiresDirection === false;

            if ($idx > 0 && $revApprovedBy === null && $revStatus !== self::STATUS_RESOLVED) {
                // Content revision by Encargado
                if ($revReason !== null) {
                    $latestContentReason = $revReason;
                }
            }
            if ($revStatus === self::STATUS_ACTIVE && !$isDirectCreation && $revApprovedBy !== null) {
                $authorizationActor = $rev['approved_by_user_name'] ?? null;
                $authorizationPosition = $rev['approved_by_position'] ?? null;
                $authorizationAtLocal = $rev['created_at_local'] ?? null;
                if ($revReason !== null) {
                    $decisionReason = $revReason;
                }
            }
            if (in_array($revStatus, [self::STATUS_REJECTED, self::STATUS_CANCELLED, 'REVOKED'], true)) {
                $decisionActor = $rev['approved_by_user_name'] ?? $rev['created_by_user_name'] ?? null;
                $decisionPosition = $rev['approved_by_position'] ?? $rev['created_by_position'] ?? null;
                $decisionAtLocal = $rev['created_at_local'] ?? null;
                $decisionKind = $revStatus === self::STATUS_REJECTED ? 'rejected' : ($hadPriorActive ? 'revoked' : 'cancelled');
                $decisionReason = $revReason;
            }
            if ($revStatus === self::STATUS_RESOLVED && $revReason !== null) {
                $decisionReason = $revReason;
            }
            if ($revStatus === self::STATUS_ACTIVE) {
                $hadPriorActive = true;
            }
        }

        // Administrative situation (never claim applied solely from ACTIVE status)
        [$situationCode, $situationLabel] = match (true) {
            $status === self::STATUS_ACTIVE && $effectiveEngineApplied => [
                'applied_effective',
                'Aplicación efectiva del motor',
            ],
            $status === self::STATUS_ACTIVE && $requiresDirection === false => [
                'active_direct_pending_engine',
                'Incidencia activa · aplicación directa (evaluación administrativa pendiente)',
            ],
            $status === self::STATUS_ACTIVE && $requiresDirection === true => [
                'active_authorized_pending_engine',
                'Autorización efectiva · evaluación administrativa pendiente',
            ],
            $status === self::STATUS_ACTIVE => [
                'active_pending_engine',
                'Incidencia activa · evaluación administrativa pendiente',
            ],
            $status === self::STATUS_PENDING => [
                'pending_authorization',
                'Pendiente de autorización de Dirección',
            ],
            $status === self::STATUS_RESOLVED => [
                'resolved_pending_authorization',
                'Enviada a revisión · pendiente de autorización de Dirección',
            ],
            $status === 'REVIEW_REQUIRED' => [
                'review_required',
                'Requiere revisión administrativa',
            ],
            $status === self::STATUS_REJECTED => [
                'rejected',
                'Rechazada por Dirección',
            ],
            in_array($status, [self::STATUS_CANCELLED, 'REVOKED'], true) && $hadPriorActive => [
                'revoked',
                'Autorización revocada por Dirección',
            ],
            in_array($status, [self::STATUS_CANCELLED, 'REVOKED'], true) => [
                'cancelled',
                'Incidencia cancelada',
            ],
            default => [
                'unknown',
                'Situación administrativa no disponible',
            ],
        };

        $item['timezone'] = $timezone;
        $item['created_at_local'] = self::formatUtcToLocalDisplay((string) ($item['created_at_utc'] ?? ''), $timezone);
        $item['registered_at_local'] = is_array($firstRev)
            ? ($firstRev['created_at_local'] ?? $item['created_at_local'])
            : $item['created_at_local'];
        $item['registered_by_user_name'] = is_array($firstRev) ? ($firstRev['created_by_user_name'] ?? null) : null;
        $item['registered_by_position'] = is_array($firstRev) ? ($firstRev['created_by_position'] ?? null) : null;
        $item['period_display'] = self::formatPeriodEsMx((string) ($item['start_date'] ?? ''), (string) ($item['end_date'] ?? ''));
        $item['original_reason'] = $originalReason;
        $item['latest_content_reason'] = $latestContentReason;
        $item['decision_reason'] = $decisionReason;
        $item['requires_direction'] = $requiresDirection;
        $item['application_mode'] = $requiresDirection === null
            ? 'unknown'
            : ($requiresDirection ? 'requires_authorization' : 'direct');
        $item['effective_engine_applied'] = $effectiveEngineApplied;
        $item['had_prior_active'] = $hadPriorActive;
        $item['administrative_situation_code'] = $situationCode;
        $item['administrative_situation_label'] = $situationLabel;
        $item['authorized_by_user_name'] = $authorizationActor;
        $item['authorized_by_position'] = $authorizationPosition;
        $item['authorized_at_local'] = $authorizationAtLocal;
        $item['decision_by_user_name'] = $decisionActor;
        $item['decision_by_position'] = $decisionPosition;
        $item['decision_at_local'] = $decisionAtLocal;
        $item['decision_kind'] = $decisionKind;

        return $item;
    }

    /**
     * Compute exact row-level permitted administrative actions strictly from M06 V1.1
     * actor capabilities, M11 effective rule, persisted status, revision and anti-self-approval.
     *
     * @param array<string,mixed> $row
     * @param array{revise?:bool,resolve?:bool,authorize?:bool,reject?:bool,revoke?:bool} $actorCapabilities
     * @return array{revise:bool,resolve:bool,authorize:bool,reject:bool,revoke:bool}
     */
    public static function evaluateRowAllowedActions(array $row, array $actorCapabilities, int $actorUserId): array
    {
        $status = (string) ($row['current_status'] ?? '');
        $requiresDirection = $row['requires_direction'] ?? null;
        $terminal = in_array($status, [self::STATUS_CANCELLED, 'REVOKED', self::STATUS_REJECTED], true);
        $revisions = is_array($row['revisions'] ?? null) ? $row['revisions'] : [];
        $latestRev = $revisions !== [] ? $revisions[count($revisions) - 1] : null;
        $latestCreatorId = is_array($latestRev)
            ? (int) ($latestRev['created_by_user_id'] ?? 0)
            : (int) ($row['created_by_user_id'] ?? 0);

        $canRevise = !empty($actorCapabilities['revise']) && !$terminal;
        // Resolve transitions PENDING_APPROVAL / REVIEW_REQUIRED -> RESOLVED_PENDING_AUTHORIZATION for Direction review.
        // Never offer resolve on direct-application incidences, already-ACTIVE incidences, or already-resolved incidences.
        $canResolve = !empty($actorCapabilities['resolve'])
            && $requiresDirection === true
            && in_array($status, [self::STATUS_PENDING, 'REVIEW_REQUIRED'], true);
        $canAuthorize = !empty($actorCapabilities['authorize'])
            && $requiresDirection === true
            && in_array($status, [self::STATUS_PENDING, self::STATUS_RESOLVED], true)
            && $actorUserId > 0
            && $latestCreatorId !== $actorUserId;
        $canReject = !empty($actorCapabilities['reject'])
            && $requiresDirection === true
            && in_array($status, [self::STATUS_PENDING, self::STATUS_RESOLVED], true);
        // Server enforces revoke strictly on ACTIVE incidences (line 565).
        $canRevoke = !empty($actorCapabilities['revoke'])
            && $status === self::STATUS_ACTIVE;

        return [
            'revise' => $canRevise,
            'resolve' => $canResolve,
            'authorize' => $canAuthorize,
            'reject' => $canReject,
            'revoke' => $canRevoke,
        ];
    }

    /** Convert a persisted UTC timestamp into localized DD/MM/YYYY · HH:MM using an authorized IANA timezone. */
    public static function formatUtcToLocalDisplay(string $utcTimestamp, string $timezone): ?string
    {
        $raw = trim($utcTimestamp);
        if ($raw === '' || !ChecadorOperationalPeriod::isIanaTimezone($timezone)) {
            return null;
        }
        $format = str_contains($raw, '.') ? 'Y-m-d H:i:s.u' : 'Y-m-d H:i:s';
        $dt = DateTimeImmutable::createFromFormat('!' . $format, $raw, new DateTimeZone('UTC'));
        if ($dt === false) {
            return null;
        }
        $local = $dt->setTimezone(new DateTimeZone($timezone));
        return $local->format('d/m/Y') . ' · ' . $local->format('H:i');
    }

    /** Format YYYY-MM-DD in natural Mexican Spanish (e.g., "8 de diciembre de 2026"). */
    public static function formatCivilDateEsMx(string $isoDate): ?string
    {
        if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', trim($isoDate), $m) !== 1) {
            return null;
        }
        $months = [
            1 => 'enero', 2 => 'febrero', 3 => 'marzo', 4 => 'abril',
            5 => 'mayo', 6 => 'junio', 7 => 'julio', 8 => 'agosto',
            9 => 'septiembre', 10 => 'octubre', 11 => 'noviembre', 12 => 'diciembre',
        ];
        $monthName = $months[(int) $m[2]] ?? null;
        if ($monthName === null) {
            return null;
        }
        return ((int) $m[3]) . ' de ' . $monthName . ' de ' . ((int) $m[1]);
    }

    public static function formatPeriodEsMx(string $startDate, string $endDate): string
    {
        $startFmt = self::formatCivilDateEsMx($startDate);
        $endFmt = self::formatCivilDateEsMx($endDate);
        if ($startFmt === null && $endFmt === null) {
            return 'No disponible';
        }
        if ($startDate === $endDate || $endFmt === null) {
            return $startFmt ?? $endFmt ?? 'No disponible';
        }
        if ($startFmt === null) {
            return $endFmt;
        }
        if (substr($startDate, 0, 7) === substr($endDate, 0, 7)) {
            return ((int) substr($startDate, 8, 2)) . ' al ' . $endFmt;
        }
        if (substr($startDate, 0, 4) === substr($endDate, 0, 4)) {
            $startNoYear = preg_replace('/ de \d{4}\z/', '', $startFmt);
            return $startNoYear . ' al ' . $endFmt;
        }
        return $startFmt . ' al ' . $endFmt;
    }

    public static function sanitizeEmployeeNumber(mixed $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $trimmed = trim((string) $raw);
        if ($trimmed === '' || preg_match('/\A0+\z/', $trimmed) === 1) {
            return null;
        }
        return $trimmed;
    }

    private static function normalizeFilters(array $filters): ?array
    {
        $worker = $filters['worker_id'] ?? null;
        if (is_string($worker)) {
            $worker = trim($worker);
            if ($worker === '') $worker = null;
            else {
                $validatedWorker = filter_var($worker, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($validatedWorker === false) return null;
                $worker = $validatedWorker;
            }
        }
        if ($worker !== null && (!is_int($worker) || $worker < 1)) return null;
        $category = $filters['category'] ?? null;
        if (is_string($category)) $category = trim($category);
        if ($category === '') $category = null;
        if ($category !== null && !in_array($category, self::CATEGORIES, true)) return null;
        $status = $filters['status'] ?? null;
        if (is_string($status)) $status = trim($status);
        if ($status === '') $status = null;
        if ($status !== null && !in_array($status, [self::STATUS_PENDING, self::STATUS_RESOLVED, self::STATUS_ACTIVE,
            self::STATUS_CANCELLED, 'SUPERSEDED', 'REVIEW_REQUIRED', self::STATUS_REJECTED, 'REVOKED'], true)) return null;
        $start = $filters['start_date'] ?? null;
        $end = $filters['end_date'] ?? null;
        if (is_string($start)) { $start = trim($start); if ($start === '') $start = null; }
        if (is_string($end)) { $end = trim($end); if ($end === '') $end = null; }
        $search = $filters['search'] ?? null;
        if (is_string($search)) { $search = trim($search); if ($search === '') $search = null; }
        if (($start !== null && (!is_string($start) || !self::isCivilDate($start)))
            || ($end !== null && (!is_string($end) || !self::isCivilDate($end)))
            || ($start !== null && $end !== null && $end < $start)
            || ($search !== null && (!is_string($search) || mb_strlen($search, 'UTF-8') > 120))) return null;
        return ['worker_id' => $worker, 'category' => $category, 'status' => $status,
            'start_date' => $start, 'end_date' => $end, 'search' => $search === null || trim($search) === '' ? null : trim($search)];
    }

    private static function authenticatedActorMatches(Usuario $actor): bool
    {
        $sessionId = (int) (Auth::id() ?? 0);
        $authenticated = Auth::user();
        return Auth::check() && $sessionId > 0 && $authenticated !== null
            && (int) ($authenticated->id ?? 0) === $sessionId
            && (int) ($actor->id ?? 0) === $sessionId;
    }

    private static function mapListRow(object $row): array
    {
        return [
            '_master_id' => (int) $row->_master_id,
            'uuid_incidencia' => (string) $row->uuid_incidencia,
            'worker_id' => (int) $row->id_personal,
            'worker_name' => trim((string) ($row->nombre_completo ?? '')) ?: 'Nombre no disponible',
            'employee_number' => self::sanitizeEmployeeNumber($row->no_colaborador ?? null),
            'workplace_id' => (int) $row->id_localidad,
            'category' => (string) $row->tipo_incidencia,
            'scope' => (string) $row->alcance_incidencia,
            'start_date' => (string) $row->fecha_inicio_local,
            'end_date' => (string) $row->fecha_fin_local,
            'current_status' => (string) $row->estado_actual,
            'current_revision' => (int) $row->revision_actual,
            'reason' => $row->motivo === null ? null : (string) $row->motivo,
            'evidence_reference' => $row->folio_evidencia === null ? null : (string) $row->folio_evidencia,
            'created_by_user_id' => $row->creado_por_usuario_id === null ? null : (int) $row->creado_por_usuario_id,
            'created_at_utc' => (string) ($row->revision_creado_at_utc ?? $row->creado_at_utc),
        ];
    }

    private static function mapDetail(object $master, array $revisions): array
    {
        return [
            'id' => (int) $master->id,
            'uuid_incidencia' => (string) $master->uuid_incidencia,
            'worker_id' => (int) $master->id_personal,
            'worker_name' => trim((string) ($master->nombre_completo ?? '')) ?: 'Nombre no disponible',
            'employee_number' => self::sanitizeEmployeeNumber($master->no_colaborador ?? null),
            'workplace_id' => (int) $master->id_localidad,
            'station_id' => $master->id_estacion === null ? null : (int) $master->id_estacion,
            'category' => (string) $master->tipo_incidencia,
            'scope' => (string) $master->alcance_incidencia,
            'start_date' => (string) $master->fecha_inicio_local,
            'end_date' => (string) $master->fecha_fin_local,
            'current_status' => (string) $master->estado_actual,
            'current_revision' => (int) $master->revision_actual,
            'created_at_utc' => (string) $master->creado_at_utc,
            'updated_at_utc' => (string) $master->actualizado_at_utc,
            'revisions' => $revisions,
        ];
    }

    private static function sameCreatePayload(
        object $master,
        ?object $revision,
        Usuario $actor,
        int $workplaceId,
        int $workerId,
        string $category,
        string $startDate,
        string $endDate,
        string $reason,
        ?string $evidenceReference,
        string $expectedStatus,
        int $expectedPolicyId
    ): bool {
        return $revision !== null
            && (int) $master->id_personal === $workerId
            && (int) $master->id_localidad === $workplaceId
            && $master->id_estacion === null
            && (string) $master->tipo_incidencia === $category
            && (string) $master->alcance_incidencia === 'WORKER'
            && (string) $master->fecha_inicio_local === $startDate
            && (string) $master->fecha_fin_local === $endDate
            && (string) $master->estado_actual === $expectedStatus
            && (int) $master->revision_actual === 1
            && (int) $revision->revision_numero === 1
            && (string) $revision->estado_revision === $expectedStatus
            && (string) ($revision->motivo ?? '') === $reason
            && ($revision->folio_evidencia === null ? null : (string) $revision->folio_evidencia) === $evidenceReference
            && (int) $revision->creado_por_usuario_id === (int) $actor->id
            && (int) ($revision->id_politica_m11 ?? 0) === $expectedPolicyId
            && (int) ($revision->aprobado_por_usuario_id ?? 0) === ($expectedStatus === self::STATUS_ACTIVE ? (int) $actor->id : 0);
    }

    private static function isCivilDate(string $value): bool
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        return $date !== false && $date->format('Y-m-d') === $value;
    }

    private static function isUuid(string $value): bool
    {
        return preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i', $value) === 1;
    }
}
