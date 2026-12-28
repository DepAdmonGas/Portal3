<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Logger;
use App\Models\Operativo\RhPersonal;
use App\Models\Usuario;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Capsule\Manager as Capsule;
use RuntimeException;
use Throwable;

/** Single Portal3 SQL writer for M03 assignment facts. */
final class ChecadorWeeklyScheduleSqlWriteService
{
    public const MAX_TEMPORARY_RANGE_DAYS = 31;
    /** @var callable(Usuario,int):bool */
    private $authorizeWrite;
    /** @var callable(int,int,string,string):array */
    private $membership;
    /** @var callable(string):bool|null */
    private $testLock;
    /** @var callable():DateTimeImmutable */
    private $clock;
    /** @var callable(Usuario,int,array):array */
    private $rotationPreview;
    /** @var callable(int):array */
    private $auditAuthorization;

    /**
     * @param callable(Usuario,int):bool|null $authorizeWrite
     * @param callable(int,int,string,string):array|null $membership
     * @param callable(string):bool|null $testLock
     * @param callable():DateTimeImmutable|null $clock
     * @param callable(Usuario,int,array):array|null $rotationPreview Test seam; production rebuilds through the canonical preview service.
     * @param callable(int):array|null $auditAuthorization Decision from the workflow that invoked the writer.
     */
    public function __construct(
        ?callable $authorizeWrite = null,
        ?callable $membership = null,
        ?callable $testLock = null,
        ?callable $clock = null,
        ?callable $rotationPreview = null,
        ?callable $auditAuthorization = null
    )
    {
        $this->authorizeWrite = $authorizeWrite ?? static function (Usuario $user, int $workplaceId): bool {
            $authenticated = Auth::user();
            return $authenticated !== null
                && (int) ($authenticated->id ?? 0) === (int) ($user->id ?? 0)
                && (ChecadorAccessService::authorizeScheduling($workplaceId, 'editar')['allowed'] ?? false) === true;
        };
        $this->membership = $membership ?? [$this, 'resolveMembership'];
        $this->testLock = $testLock;
        $this->clock = $clock ?? static fn(): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $this->rotationPreview = $rotationPreview ?? static fn(Usuario $actor, int $workplaceId, array $input): array =>
            (new ChecadorScheduleRotationPreviewService())->preview($actor, $workplaceId, $input);
        $this->auditAuthorization = $auditAuthorization ?? static fn(int $workplaceId): array =>
            ChecadorAccessService::authorizeScheduling($workplaceId, 'editar');
    }

    public static function enabled(): bool
    {
        return self::operationalWritesAllowed();
    }

    /** @return array{ok:bool,assignment?:array,error?:string,status?:int,replayed?:bool} */
    public function create(Usuario $user, array $input): array
    {
        $workplaceId = (int) ($input['workplace_id'] ?? 0);
        $workerId = (int) ($input['worker_id'] ?? 0);
        $targetDate = trim((string) ($input['target_date'] ?? ''));
        $effectiveStart = trim((string) ($input['effective_start_date'] ?? ''));
        $weekStart = trim((string) ($input['week_start'] ?? ''));
        $type = strtoupper(trim((string) ($input['tipo_asignacion'] ?? '')));
        $templateValue = trim((string) ($input['template_id'] ?? ''));
        $reason = trim((string) ($input['motivo'] ?? ''));
        $key = trim((string) ($input['idempotency_key'] ?? ''));
        if ($workplaceId < 1 || $workerId < 1 || !self::isDate($targetDate)
            || !in_array($type, ['HABITUAL', 'TEMPORAL'], true)
            || ($type === 'HABITUAL' && !self::isDate($effectiveStart))
            || ($type === 'TEMPORAL' && $effectiveStart !== '')
            || ($templateValue !== 'REST' && filter_var($templateValue, FILTER_VALIDATE_INT) === false)
            || mb_strlen($reason) > 255 || !self::validKey($key)) {
            return self::failure('invalid_request', 422);
        }
        $templateId = $templateValue === 'REST' ? null : (int) $templateValue;
        if ($templateId !== null && $templateId < 1) return self::failure('invalid_template', 422);
        if (!($this->authorizeWrite)($user, $workplaceId)) return self::failure('permission_denied', 403);
        if (!self::operationalWritesAllowed()) return self::failure('m03_demo_mode_read_only', 403);

        $weekday = ChecadorWeeklyScheduleService::weekdayFor($targetDate);
        if ($weekday === null || ($type === 'HABITUAL'
            && ChecadorWeeklyScheduleService::firstWeekdayOnOrAfter($weekday, $effectiveStart) !== $targetDate)) {
            return self::failure('invalid_effective_date', 422);
        }
        $weekDates = ChecadorWeeklyScheduleService::dates($weekStart);
        if ($weekDates === [] || ($type === 'TEMPORAL' && !in_array($targetDate, array_column($weekDates, 'date'), true))
            || ($type === 'HABITUAL' && (!in_array($effectiveStart, array_column($weekDates, 'date'), true)
                || $targetDate < $weekStart || $targetDate > (new DateTimeImmutable($weekStart, new DateTimeZone('UTC')))->modify('+13 days')->format('Y-m-d')))) {
            return self::failure('invalid_effective_date', 422);
        }
        $effectiveDate = $type === 'TEMPORAL' ? $targetDate : $effectiveStart;
        $timezone = (new ChecadorWeeklyScheduleSqlReadService())->timezoneForDate($workplaceId, $effectiveDate);
        $today = $timezone === null ? null : ChecadorOperationalPeriod::currentLocalDate($timezone, ($this->clock)());
        if ($today === null || ($type === 'TEMPORAL' ? $targetDate < $today : $effectiveStart < $today)) {
            return self::failure('invalid_effective_date', 422);
        }
        $validFrom = $type === 'TEMPORAL' ? $targetDate : $effectiveStart;
        $validTo = $type === 'TEMPORAL'
            ? (new DateTimeImmutable($targetDate, new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d')
            : null;

        return $this->mutate($user, $workplaceId, $workerId, $weekday, 'CREATE', $key, [
            'kind' => 'create', 'template_id' => $templateId, 'assignment_type' => $type,
            'weekday' => $weekday, 'target_date' => $targetDate, 'valid_from' => $validFrom, 'valid_to' => $validTo,
            'reason' => $reason,
        ]);
    }

    /**
     * Persist a future inclusive temporary range as daily M03 assignments in
     * one transaction. The range is deliberately independent of payroll
     * periods; dates at or before the locality's current day remain blocked
     * because the Motor/punch ingestion path does not share this writer lock.
     *
     * @return array{ok:bool,assignments?:list<array<string,mixed>>,error?:string,status?:int,replayed?:bool,changed?:bool}
     */
    public function createTemporaryRange(Usuario $user, array $input): array
    {
        $workplaceId = filter_var($input['workplace_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $workerId = filter_var($input['worker_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $startDate = is_string($input['start_date'] ?? null) ? trim($input['start_date']) : '';
        $endDate = is_string($input['end_date'] ?? null) ? trim($input['end_date']) : '';
        $templateValue = is_string($input['template_id'] ?? null) ? trim($input['template_id']) : '';
        $preserveRests = in_array($input['preserve_habitual_rests'] ?? null, [true, 1, '1', 'on'], true);
        $rawTemporaryRests = $input['temporary_rest_weekdays'] ?? [];
        $reason = is_string($input['motivo'] ?? null) ? trim($input['motivo']) : '';
        $key = is_string($input['idempotency_key'] ?? null) ? trim($input['idempotency_key']) : '';
        $validWeekdays = ['LUNES', 'MARTES', 'MIERCOLES', 'JUEVES', 'VIERNES', 'SABADO', 'DOMINGO'];
        if (!is_array($rawTemporaryRests) || count($rawTemporaryRests) > count($validWeekdays)) {
            return self::failure('invalid_request', 422);
        }
        $temporaryRestWeekdays = [];
        foreach ($rawTemporaryRests as $weekday) {
            if (!is_string($weekday)) return self::failure('invalid_request', 422);
            $weekday = strtoupper(trim($weekday));
            if (!in_array($weekday, $validWeekdays, true) || in_array($weekday, $temporaryRestWeekdays, true)) {
                return self::failure('invalid_request', 422);
            }
            $temporaryRestWeekdays[] = $weekday;
        }
        sort($temporaryRestWeekdays, SORT_STRING);
        if ($workplaceId === false || $workerId === false || !self::isDate($startDate) || !self::isDate($endDate)
            || $endDate < $startDate || ($templateValue !== 'REST' && filter_var($templateValue, FILTER_VALIDATE_INT) === false)
            || ($templateValue === 'REST' && $temporaryRestWeekdays !== [])
            || mb_strlen($reason) > 255 || !self::validKey($key)) {
            return self::failure('invalid_request', 422);
        }
        $templateId = $templateValue === 'REST' ? null : (int) $templateValue;
        if ($templateId !== null && $templateId < 1) return self::failure('invalid_template', 422);
        $start = new DateTimeImmutable($startDate, new DateTimeZone('UTC'));
        $end = new DateTimeImmutable($endDate, new DateTimeZone('UTC'));
        $days = (int) $start->diff($end)->format('%a') + 1;
        if ($days < 1 || $days > self::MAX_TEMPORARY_RANGE_DAYS) return self::failure('range_limit_exceeded', 422);
        if (!($this->authorizeWrite)($user, (int) $workplaceId)) return self::failure('permission_denied', 403);
        if (!self::operationalWritesAllowed()) return self::failure('m03_demo_mode_read_only', 403);
        $workplaceId = (int) $workplaceId;
        $workerId = (int) $workerId;
        $actorId = (int) ($user->id ?? 0);
        if ($actorId < 1) return self::failure('unauthenticated', 401);

        $endExclusive = $end->modify('+1 day')->format('Y-m-d');
        $payload = [
            'kind' => 'create_temporary_range', 'workplace_id' => (int) $workplaceId,
            'worker_id' => (int) $workerId, 'start_date' => $startDate, 'end_date' => $endDate,
            'end_exclusive' => $endExclusive, 'template_id' => $templateId,
            'preserve_habitual_rests' => $preserveRests, 'temporary_rest_weekdays' => $temporaryRestWeekdays,
            'reason' => $reason,
        ];
        $fingerprint = hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $keyHash = hash('sha256', $key);
        $connection = Capsule::connection();
        $lockName = 'checador_m03_assignment_writer';
        $lockAcquired = false;
        try {
            $lockAcquired = $this->acquireLock($connection, $lockName);
            if (!$lockAcquired) return self::failure('concurrent_write_busy', 409);
            $existing = $this->findIdempotentAudit($actorId, $keyHash);
            if ($existing !== null) {
                $manifest = $existing['temporary_range'] ?? null;
                if (!hash_equals((string) ($existing['fingerprint'] ?? ''), $fingerprint) || !is_array($manifest)) {
                    return self::failure('idempotency_conflict', 409);
                }
                $snapshots = $manifest['snapshots'] ?? null;
                $expectedCount = (int) ($manifest['assignment_count'] ?? 0);
                if (!is_array($snapshots) || $expectedCount < 1 || count($snapshots) !== $expectedCount
                    || $this->auditCount($actorId, $keyHash, $fingerprint) !== $expectedCount) {
                    return self::failure('idempotency_readback_failed', 502);
                }
                foreach ($snapshots as $snapshot) {
                    if (!is_array($snapshot)) return self::failure('idempotency_readback_failed', 502);
                    $persisted = $this->readRotationAssignment((int) ($snapshot['id'] ?? 0), (int) $workplaceId, (int) $workerId);
                    if ($persisted === null || $persisted !== $snapshot) return self::failure('idempotency_readback_failed', 502);
                }
                return ['ok' => true, 'assignments' => $snapshots, 'replayed' => true, 'changed' => true];
            }

            $result = $connection->transaction(function () use (
                $connection, $user, $actorId, $workplaceId, $workerId, $startDate, $endDate,
                $endExclusive, $templateId, $preserveRests, $temporaryRestWeekdays, $reason, $keyHash, $fingerprint
            ): array {
                if (!($this->authorizeWrite)($user, (int) $workplaceId)) throw new RuntimeException('permission_denied');
                $locality = $connection->table('op_rh_localidades')->where('id', (int) $workplaceId)->lockForUpdate()->first(['id']);
                if ($locality === null) throw new RuntimeException('workplace_unavailable');
                $worker = $connection->table('op_rh_personal')->where('id', (int) $workerId)->lockForUpdate()->first(['id', 'estado']);
                if ($worker === null || (int) $worker->estado !== 1) throw new RuntimeException('worker_unavailable');

                $readService = new ChecadorWeeklyScheduleSqlReadService();
                $template = $templateId === null ? null : $this->authorizedTemplate($connection, (int) $workplaceId, $templateId);
                if ($templateId !== null && $template === null) throw new RuntimeException('template_not_allowed');
                $this->assertSegments($connection, $templateId);

                $priorDate = (new DateTimeImmutable($startDate, new DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d');
                $afterDate = $endExclusive;
                $materialized = $connection->table('op_rh_v2_jornadas_programadas')
                    ->where('id_personal', (int) $workerId)->where('id_estacion', (int) $workplaceId)
                    ->where('fecha_jornada_local', '>=', $priorDate)->where('fecha_jornada_local', '<=', $afterDate)
                    ->orderBy('fecha_jornada_local')->lockForUpdate()->exists();
                if ($materialized) throw new RuntimeException('journey_already_materialized');

                $overlap = $connection->table('op_rh_v2_turnos_asignaciones')
                    ->where('id_personal', (int) $workerId)->where('id_estacion', (int) $workplaceId)
                    ->where('tipo_asignacion', 'TEMPORAL')->where('valido_desde', '<', $endExclusive)
                    ->where(static function ($query) use ($startDate): void {
                        $query->whereNull('valido_hasta')->orWhere('valido_hasta', '>', $startDate);
                    })->orderBy('valido_desde')->orderBy('id')->lockForUpdate()->first(['id']);
                if ($overlap !== null) throw new RuntimeException('assignment_conflict');

                $plans = [];
                $cursor = new DateTimeImmutable($startDate, new DateTimeZone('UTC'));
                $last = new DateTimeImmutable($endDate, new DateTimeZone('UTC'));
                $todayByTimezone = [];
                while ($cursor <= $last) {
                    $date = $cursor->format('Y-m-d');
                    $nextDate = $cursor->modify('+1 day')->format('Y-m-d');
                    $weekday = ChecadorWeeklyScheduleService::weekdayFor($date);
                    if ($weekday === null) throw new RuntimeException('invalid_effective_date');
                    $timezone = $readService->timezoneForDate((int) $workplaceId, $date);
                    if (!ChecadorOperationalPeriod::isIanaTimezone($timezone)) throw new RuntimeException('timezone_unresolved');
                    $today = $todayByTimezone[$timezone] ??= ChecadorOperationalPeriod::currentLocalDate($timezone, ($this->clock)());
                    if ($today === null || $date <= $today) throw new RuntimeException('same_day_not_safe');
                    $validity = ($this->membership)((int) $workerId, (int) $workplaceId, $date, $nextDate);
                    if (($validity['ok'] ?? false) !== true) throw new RuntimeException((string) ($validity['error'] ?? 'membership_unverified'));
                    if (is_string($validity['valid_to'] ?? null) && $validity['valid_to'] < $nextDate) {
                        throw new RuntimeException('membership_unverified');
                    }

                    $habitual = $this->readEffectiveHabitualAssignment($connection, (int) $workerId, (int) $workplaceId, $weekday, $date);
                    $habitualCount = $connection->table('op_rh_v2_turnos_asignaciones')->where('id_personal', (int) $workerId)
                        ->where('id_estacion', (int) $workplaceId)->where('tipo_asignacion', 'HABITUAL')->where('dia_semana', $weekday)
                        ->where('es_activo', 1)->where('valido_desde', '<=', $date)
                        ->where(static function ($query) use ($date): void {
                            $query->whereNull('valido_hasta')->orWhere('valido_hasta', '>', $date);
                        })->lockForUpdate()->count();
                    if ($habitualCount > 1) throw new RuntimeException('assignment_conflict');
                    if ($preserveRests && $habitual !== null && ($habitual['id_plantilla'] ?? null) === null) {
                        $cursor = $cursor->modify('+1 day');
                        continue;
                    }
                    $dayTemplateId = in_array($weekday, $temporaryRestWeekdays, true) ? null : $templateId;
                    $plans[] = [
                        'date' => $date, 'day_after' => $nextDate, 'weekday' => $weekday,
                        'timezone' => $timezone, 'valid_to' => $nextDate, 'template_id' => $dayTemplateId,
                    ];
                    $cursor = $cursor->modify('+1 day');
                }

                if ($plans === []) return ['snapshots' => [], 'changed' => false];
                $snapshots = [];
                foreach ($plans as $plan) {
                    $id = (int) $connection->table('op_rh_v2_turnos_asignaciones')->insertGetId([
                        'id_personal' => (int) $workerId, 'id_estacion' => (int) $workplaceId,
                        'id_plantilla' => $plan['template_id'], 'tipo_asignacion' => 'TEMPORAL', 'dia_semana' => $plan['weekday'],
                        'valido_desde' => $plan['date'], 'valido_hasta' => $plan['valid_to'], 'es_activo' => 1,
                        'creado_at' => self::utcExpression($connection), 'registrado_at_utc' => self::utcExpression($connection),
                        'creado_por_usuario_id' => $actorId, 'motivo' => $reason !== '' ? $reason : 'CAMBIO TEMPORAL POR RANGO',
                    ]);
                    $snapshot = $this->readRotationAssignment($id, (int) $workplaceId, (int) $workerId);
                    if ($snapshot === null || (int) $snapshot['es_activo'] !== 1
                        || $snapshot['tipo_asignacion'] !== 'TEMPORAL' || $snapshot['valido_desde'] !== $plan['date']
                        || $snapshot['valido_hasta'] !== $plan['valid_to'] || $snapshot['id_plantilla'] !== $plan['template_id']) {
                        throw new RuntimeException('readback_mismatch');
                    }
                    $snapshots[] = $snapshot;
                }
                $manifest = [
                    'start_date' => $startDate, 'end_date' => $endDate, 'end_exclusive' => $endExclusive,
                    'assignment_count' => count($snapshots), 'snapshots' => $snapshots,
                ];
                foreach ($snapshots as $snapshot) {
                    $this->audit($connection, $actorId, (int) $workplaceId, (int) $workerId, (int) $snapshot['id'],
                        'TEMPORARY_RANGE_CREATE', 'TEMPORAL', (string) $snapshot['valido_desde'], $snapshot['valido_hasta'],
                        $snapshot['id_plantilla'], $snapshot['id_plantilla'] === null ? null : ($template['version'] ?? null), $keyHash, $fingerprint,
                        ['assignment_id' => (int) $snapshot['id'], 'snapshot' => $snapshot, 'temporary_range' => $manifest]);
                }
                if ($this->auditCount($actorId, $keyHash, $fingerprint) !== count($snapshots)) {
                    throw new RuntimeException('audit_readback_failed');
                }
                foreach ($snapshots as $snapshot) {
                    $persisted = $this->readRotationAssignment((int) $snapshot['id'], (int) $workplaceId, (int) $workerId);
                    if ($persisted === null || $persisted !== $snapshot) throw new RuntimeException('readback_mismatch');
                }
                return ['snapshots' => $snapshots, 'changed' => true];
            });

            if (($result['changed'] ?? false) !== true) {
                return ['ok' => true, 'assignments' => [], 'replayed' => false, 'changed' => false];
            }
            foreach ($result['snapshots'] as $snapshot) {
                $persisted = $this->readRotationAssignment((int) $snapshot['id'], (int) $workplaceId, (int) $workerId);
                if ($persisted === null || $persisted !== $snapshot) return self::failure('readback_mismatch', 502);
            }
            return ['ok' => true, 'assignments' => $result['snapshots'], 'replayed' => false, 'changed' => true];
        } catch (Throwable $error) {
            $kind = $error->getMessage();
            if (!in_array($kind, ['permission_denied', 'workplace_unavailable', 'worker_unavailable', 'membership_unverified',
                'membership_conflict', 'invalid_membership_date', 'assignment_conflict', 'template_not_allowed',
                'invalid_template_segments', 'timezone_unresolved', 'same_day_not_safe', 'journey_already_materialized',
                'readback_mismatch', 'audit_readback_failed'], true)) $kind = 'database_write_failed';
            Logger::warning('Checador M03 temporary range write failed', [
                'operation' => 'm03_temporary_range_create', 'workplace_id' => (int) $workplaceId,
                'worker_id' => (int) $workerId, 'start_date' => $startDate, 'end_date' => $endDate, 'error_code' => $kind,
            ]);
            $status = in_array($kind, ['readback_mismatch', 'audit_readback_failed', 'database_write_failed'], true) ? 503
                : (in_array($kind, ['permission_denied'], true) ? 403 : 409);
            return self::failure($kind, $status);
        } finally {
            if ($lockAcquired) $this->releaseLock($connection, $lockName);
        }
    }

    /** Create selected weekdays as one immutable habitual pattern in a single SQL transaction. */
    public function createHabitualPattern(Usuario $user, array $input): array
    {
        $workplaceId = (int) ($input['workplace_id'] ?? 0);
        $workerId = (int) ($input['worker_id'] ?? 0);
        $weekStart = trim((string) ($input['week_start'] ?? ''));
        $effectiveStart = trim((string) ($input['effective_start_date'] ?? ''));
        $key = trim((string) ($input['idempotency_key'] ?? ''));
        $scheduleInput = $input['schedule'] ?? null;
        if ($workplaceId < 1 || $workerId < 1 || !is_array($scheduleInput)
            || ChecadorWeeklyScheduleService::monday($weekStart) !== $weekStart
            || !self::isDate($effectiveStart) || !self::validKey($key)) {
            return self::failure('invalid_request', 422);
        }
        $windowEnd = (new DateTimeImmutable($weekStart, new DateTimeZone('UTC')))->modify('+13 days')->format('Y-m-d');
        if ($effectiveStart < $weekStart || $effectiveStart > $windowEnd) return self::failure('invalid_effective_date', 422);

        $schedule = [];
        foreach ($scheduleInput as $weekday => $templateValue) {
            $weekday = strtoupper(trim((string) $weekday));
            $templateValue = trim((string) $templateValue);
            if ($templateValue === '') continue;
            if (!in_array($weekday, ['LUNES', 'MARTES', 'MIERCOLES', 'JUEVES', 'VIERNES', 'SABADO', 'DOMINGO'], true)
                || ($templateValue !== 'REST' && filter_var($templateValue, FILTER_VALIDATE_INT) === false)) {
                return self::failure('invalid_request', 422);
            }
            $templateId = $templateValue === 'REST' ? null : (int) $templateValue;
            if ($templateId !== null && $templateId < 1) return self::failure('invalid_template', 422);
            $targetDate = ChecadorWeeklyScheduleService::firstWeekdayOnOrAfter($weekday, $effectiveStart);
            if ($targetDate === null || $targetDate > $windowEnd || isset($schedule[$weekday])) {
                return self::failure('invalid_effective_date', 422);
            }
            $schedule[$weekday] = ['date' => $targetDate, 'template_id' => $templateId];
        }
        if ($schedule === []) return self::failure('invalid_request', 422);
        uasort($schedule, static fn(array $a, array $b): int => $a['date'] <=> $b['date']);
        if (!($this->authorizeWrite)($user, $workplaceId)) return self::failure('permission_denied', 403);
        if (!self::operationalWritesAllowed()) return self::failure('m03_demo_mode_read_only', 403);

        $readService = new ChecadorWeeklyScheduleSqlReadService();
        $timezone = $readService->timezoneForDate($workplaceId, $effectiveStart);
        $today = $timezone === null ? null : ChecadorOperationalPeriod::currentLocalDate(
            $timezone, ($this->clock)()
        );
        if ($today === null || $effectiveStart < $today) return self::failure('invalid_effective_date', 422);

        $actorId = (int) ($user->id ?? 0);
        if ($actorId < 1) return self::failure('unauthenticated', 401);
        $payload = [
            'kind' => 'create_habitual_pattern', 'workplace_id' => $workplaceId, 'worker_id' => $workerId,
            'effective_start_date' => $effectiveStart, 'assignments' => $schedule,
        ];
        $keyHash = hash('sha256', $key);
        $fingerprint = hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $connection = Capsule::connection();
        $lockName = 'checador_m03_assignment_writer';
        $lockAcquired = false;
        try {
            $lockAcquired = $this->acquireLock($connection, $lockName);
            if (!$lockAcquired) return self::failure('concurrent_write_busy', 409);
            $existing = $this->findIdempotentAudit($actorId, $keyHash);
            if ($existing !== null) {
                if (!hash_equals((string) ($existing['fingerprint'] ?? ''), $fingerprint)) {
                    return self::failure('idempotency_conflict', 409);
                }
                $snapshots = $existing['habitual_batch']['assignments'] ?? null;
                if (!is_array($snapshots) || count($snapshots) !== count($schedule)) {
                    return self::failure('idempotency_readback_failed', 502);
                }
                $rows = [];
                foreach ($snapshots as $snapshot) {
                    $row = is_array($snapshot) ? $this->readAssignment((int) ($snapshot['id'] ?? 0), $workplaceId, $workerId) : null;
                    if ($row === null || $row !== $snapshot) return self::failure('idempotency_readback_failed', 502);
                    $rows[] = $row;
                }
                return ['ok' => true, 'assignments' => $rows, 'assignment' => $rows[0] ?? null, 'replayed' => true];
            }

            $created = $connection->transaction(function () use (
                $connection, $user, $actorId, $workplaceId, $workerId, $effectiveStart,
                $schedule, $timezone, $keyHash, $fingerprint
            ): array {
                $worker = RhPersonal::query()->whereKey($workerId)->lockForUpdate()->first(['id', 'estado']);
                if ($worker === null || (int) $worker->estado !== 1) throw new RuntimeException('worker_unavailable');
                if (!($this->authorizeWrite)($user, $workplaceId)) throw new RuntimeException('permission_denied');
                $snapshots = [];
                foreach ($schedule as $weekday => $item) {
                    $targetDate = (string) $item['date'];
                    $targetTimezone = (new ChecadorWeeklyScheduleSqlReadService())->timezoneForDate($workplaceId, $targetDate);
                    if (!ChecadorOperationalPeriod::isIanaTimezone($targetTimezone)) {
                        throw new RuntimeException('timezone_unresolved');
                    }
                    $validity = ($this->membership)($workerId, $workplaceId, $targetDate, '');
                    if (($validity['ok'] ?? false) !== true) throw new RuntimeException((string) ($validity['error'] ?? 'membership_unverified'));

                    $history = $connection->table('op_rh_v2_turnos_asignaciones')->where('id_personal', $workerId)
                        ->where('id_estacion', $workplaceId)->where('dia_semana', $weekday)
                        ->where('tipo_asignacion', 'HABITUAL')->orderBy('valido_desde')->orderBy('id')
                        ->lockForUpdate()->get()->map(static fn($row): array => (array) $row)->all();
                    $interval = ChecadorWeeklyScheduleService::habitualAssignmentInterval(
                        $history, $workerId, $workplaceId, $weekday, $targetDate
                    );
                    if (!($interval['ok'] ?? false)) throw new RuntimeException('assignment_conflict');
                    $validTo = self::earliestDate($interval['valid_to'] ?? null, $validity['valid_to'] ?? null);
                    if ($validTo !== null && $validTo <= $targetDate) throw new RuntimeException('invalid_validity');

                    $template = $item['template_id'] === null
                        ? null
                        : $this->authorizedTemplate($connection, $workplaceId, (int) $item['template_id']);
                    if ($item['template_id'] !== null && $template === null) throw new RuntimeException('template_not_allowed');
                    $this->assertSegments($connection, $item['template_id']);
                    $this->assertAssignmentDateIsSafe(
                        $connection, $workerId, $workplaceId, $targetDate, $targetTimezone
                    );
                    $id = (int) $connection->table('op_rh_v2_turnos_asignaciones')->insertGetId([
                        'id_personal' => $workerId, 'id_estacion' => $workplaceId, 'id_plantilla' => $item['template_id'],
                        'tipo_asignacion' => 'HABITUAL', 'dia_semana' => $weekday,
                        'valido_desde' => $targetDate, 'valido_hasta' => $validTo, 'es_activo' => 1,
                        'creado_at' => self::utcExpression($connection), 'registrado_at_utc' => self::utcExpression($connection),
                        'creado_por_usuario_id' => $actorId, 'motivo' => null,
                    ]);
                    $snapshots[] = [
                        'id' => $id, 'id_personal' => $workerId, 'id_estacion' => $workplaceId,
                        'id_plantilla' => $item['template_id'], 'tipo_asignacion' => 'HABITUAL', 'dia_semana' => $weekday,
                        'valido_desde' => $targetDate, 'valido_hasta' => $validTo, 'es_activo' => 1,
                    ];
                }
                $batch = ['effective_start_date' => $effectiveStart, 'assignments' => $snapshots];
                foreach ($snapshots as $snapshot) {
                    $template = $snapshot['id_plantilla'] === null
                        ? null
                        : $this->templateVersion($connection, (int) $snapshot['id_plantilla']);
                    $this->audit($connection, $actorId, $workplaceId, $workerId, (int) $snapshot['id'], 'CREATE',
                        'HABITUAL', (string) $snapshot['valido_desde'], $snapshot['valido_hasta'],
                        $snapshot['id_plantilla'], $template['version'] ?? null, $keyHash, $fingerprint,
                        ['assignment_id' => (int) $snapshot['id'], 'snapshot' => $snapshot, 'habitual_batch' => $batch]);
                }

                // Read back every persisted row and audit event before COMMIT so a
                // mismatch rolls the whole seven-day pattern back atomically.
                $confirmed = [];
                foreach ($snapshots as $snapshot) {
                    $row = $this->readAssignment((int) $snapshot['id'], $workplaceId, $workerId);
                    if ($row === null || $row !== $snapshot) throw new RuntimeException('readback_mismatch');
                    $confirmed[] = $row;
                }
                if ($this->auditCount($actorId, $keyHash, $fingerprint) !== count($schedule)) {
                    throw new RuntimeException('audit_readback_failed');
                }
                return $confirmed;
            }, 1);

            $rows = [];
            foreach ($created as $confirmed) {
                $row = $this->readAssignment((int) $confirmed['id'], $workplaceId, $workerId);
                if ($row === null || $row !== $confirmed) return self::failure('readback_mismatch', 502);
                $rows[] = $row;
            }
            return ['ok' => true, 'assignments' => $rows, 'assignment' => $rows[0] ?? null, 'replayed' => false];
        } catch (Throwable $exception) {
            $kind = $exception instanceof RuntimeException ? $exception->getMessage() : 'database_write_failed';
            if (!in_array($kind, ['permission_denied', 'worker_unavailable', 'membership_unverified', 'membership_conflict',
                'assignment_conflict', 'template_not_allowed', 'invalid_template_segments', 'invalid_validity',
                'invalid_effective_date', 'same_day_not_safe', 'journey_already_materialized', 'timezone_unresolved',
                'readback_mismatch', 'audit_readback_failed'], true)) {
                $kind = 'database_write_failed';
            }
            Logger::warning('Checador M03 SQL habitual pattern write failed', [
                'operation' => 'm03_habitual_pattern_create', 'workplace_id' => $workplaceId,
                'worker_id' => $workerId, 'error_code' => $kind,
            ]);
            return self::failure($kind, in_array($kind, ['database_write_failed', 'readback_mismatch', 'audit_readback_failed'], true) ? 503 : 409);
        } finally {
            if ($lockAcquired) $this->releaseLock($connection, $lockName);
        }
    }

    /**
     * Save one reviewed station role as recurring HABITUAL M03 assignments.
     * Changed rows, closures, audit events, and readback are one transaction;
     * unchanged workers/days produce no duplicate assignments.
     *
     * @return array{ok:bool,assignments?:list<array<string,mixed>>,error?:string,status?:int,replayed?:bool,changed?:bool}
     */
    public function saveHabitualRoleBatch(Usuario $user, array $input): array
    {
        $workplaceId = filter_var($input['workplace_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $periodStart = is_string($input['period_start'] ?? null) ? trim($input['period_start']) : '';
        $periodEnd = is_string($input['period_end'] ?? null) ? trim($input['period_end']) : '';
        $mode = strtolower(trim((string) ($input['mode'] ?? '')));
        $key = is_string($input['idempotency_key'] ?? null) ? trim($input['idempotency_key']) : '';
        $reason = is_string($input['reason'] ?? null) ? trim($input['reason']) : '';
        if (mb_strlen($reason, 'UTF-8') > 500) return self::failure('invalid_request', 422);
        $auditReason = $reason !== '' ? $reason : 'ROL HABITUAL';
        $workerInput = $input['workers'] ?? null;
        if ($workplaceId === false || !self::isDate($periodStart) || !self::isDate($periodEnd)
            || $periodEnd < $periodStart || !in_array($mode, ['initial', 'update'], true)
            || !is_array($workerInput) || $workerInput === [] || count($workerInput) > ChecadorAttendanceRosterService::MAX_ROSTER_ROWS
            || !self::validKey($key)) {
            return self::failure('invalid_request', 422);
        }
        $weekdays = ['LUNES', 'MARTES', 'MIERCOLES', 'JUEVES', 'VIERNES', 'SABADO', 'DOMINGO'];
        $workers = [];
        foreach ($workerInput as $workerEntry) {
            if (!is_array($workerEntry)) return self::failure('invalid_request', 422);
            $workerId = filter_var($workerEntry['worker_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $effectiveStart = is_string($workerEntry['effective_start_date'] ?? null)
                ? trim($workerEntry['effective_start_date']) : '';
            $scheduleInput = $workerEntry['schedule'] ?? null;
            $expectedInput = $workerEntry['expected_assignment_ids'] ?? null;
            if ($workerId === false || !self::isDate($effectiveStart) || $effectiveStart < $periodStart || $effectiveStart > $periodEnd
                || !is_array($scheduleInput) || !is_array($expectedInput) || isset($workers[(int) $workerId])) {
                return self::failure('invalid_request', 422);
            }
            $schedule = [];
            $expected = [];
            foreach ($weekdays as $weekday) {
                $value = is_string($scheduleInput[$weekday] ?? null) ? trim($scheduleInput[$weekday]) : '';
                $expectedId = filter_var($expectedInput[$weekday] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
                if (($value !== 'REST' && filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false)
                    || $expectedId === false) {
                    return self::failure('invalid_request', 422);
                }
                $schedule[$weekday] = $value === 'REST' ? null : (int) $value;
                $expected[$weekday] = (int) $expectedId;
            }
            $workers[(int) $workerId] = [
                'worker_id' => (int) $workerId,
                'effective_start_date' => $effectiveStart,
                'schedule' => $schedule,
                'expected_assignment_ids' => $expected,
            ];
        }
        ksort($workers, SORT_NUMERIC);
        if (!($this->authorizeWrite)($user, (int) $workplaceId)) return self::failure('permission_denied', 403);
        if (!self::operationalWritesAllowed()) return self::failure('m03_demo_mode_read_only', 403);
        $actorId = (int) ($user->id ?? 0);
        if ($actorId < 1) return self::failure('unauthenticated', 401);

        $payload = [
            'kind' => 'save_habitual_role_batch', 'mode' => $mode, 'workplace_id' => (int) $workplaceId,
            'period_start' => $periodStart, 'period_end' => $periodEnd, 'reason' => $auditReason,
            'workers' => array_values($workers),
        ];
        $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $fingerprint = hash('sha256', $encoded);
        $keyHash = hash('sha256', $key);
        $connection = Capsule::connection();
        $lockName = 'checador_m03_assignment_writer';
        $lockAcquired = false;
        try {
            $lockAcquired = $this->acquireLock($connection, $lockName);
            if (!$lockAcquired) return self::failure('concurrent_write_busy', 409);
            $existing = $this->findIdempotentAudit($actorId, $keyHash);
            if ($existing !== null) {
                if (!hash_equals((string) ($existing['fingerprint'] ?? ''), $fingerprint)) {
                    return self::failure('idempotency_conflict', 409);
                }
                $manifest = $existing['habitual_role_batch'] ?? null;
                $snapshots = is_array($manifest) ? ($manifest['snapshots'] ?? null) : null;
                if (!is_array($snapshots) || $snapshots === [] || count($snapshots) !== $this->auditCount($actorId, $keyHash, $fingerprint)) {
                    return self::failure('idempotency_readback_failed', 502);
                }
                $confirmed = [];
                foreach ($snapshots as $snapshot) {
                    $row = is_array($snapshot) ? $this->readAssignment(
                        (int) ($snapshot['id'] ?? 0), (int) $workplaceId, (int) ($snapshot['id_personal'] ?? 0),
                        array_key_exists('motivo', $snapshot)
                    ) : null;
                    if ($row === null || $row !== $snapshot) return self::failure('idempotency_readback_failed', 502);
                    if ((int) ($row['es_activo'] ?? 0) === 1) $confirmed[] = $row;
                }
                return ['ok' => true, 'assignments' => $confirmed, 'replayed' => true, 'changed' => true];
            }

            $created = $connection->transaction(function () use (
                $connection, $user, $actorId, $mode, $workplaceId, $periodStart, $periodEnd, $workers, $weekdays,
                $keyHash, $fingerprint, $auditReason
            ): array {
                $locality = $connection->table('op_rh_localidades')->where('id', (int) $workplaceId)
                    ->lockForUpdate()->first(['id']);
                if ($locality === null) throw new RuntimeException('workplace_unavailable');
                if (!($this->authorizeWrite)($user, (int) $workplaceId)) throw new RuntimeException('permission_denied');

                $workerIds = array_keys($workers);
                $workerRows = $connection->table('op_rh_personal')->whereIn('id', $workerIds)
                    ->orderBy('id')->lockForUpdate()->get(['id', 'estado']);
                if ($workerRows->count() !== count($workerIds)) throw new RuntimeException('worker_unavailable');
                foreach ($workerRows as $workerRow) {
                    if ((int) $workerRow->estado !== 1) throw new RuntimeException('worker_unavailable');
                }

                $plans = [];
                $readService = new ChecadorWeeklyScheduleSqlReadService();
                foreach ($workers as $workerId => $worker) {
                    $effectiveStart = (string) $worker['effective_start_date'];
                    $timezoneAtStart = $readService->timezoneForDate((int) $workplaceId, $effectiveStart);
                    $today = ChecadorOperationalPeriod::isIanaTimezone($timezoneAtStart)
                        ? ChecadorOperationalPeriod::currentLocalDate($timezoneAtStart, ($this->clock)()) : null;
                    if ($today === null || $effectiveStart < $today) throw new RuntimeException('invalid_effective_date');
                    foreach ($weekdays as $weekday) {
                        $targetDate = ChecadorWeeklyScheduleService::firstWeekdayOnOrAfter($weekday, $effectiveStart);
                        if ($targetDate === null) throw new RuntimeException('invalid_effective_date');
                        $history = $connection->table('op_rh_v2_turnos_asignaciones')->where('id_personal', (int) $workerId)
                            ->where('id_estacion', (int) $workplaceId)->where('tipo_asignacion', 'HABITUAL')->where('dia_semana', $weekday)
                            ->orderBy('valido_desde')->orderBy('id')->lockForUpdate()->get()->map(static fn($row): array => (array) $row)->all();
                        $covering = array_values(array_filter($history, static function (array $row) use ($targetDate, $weekday): bool {
                            $from = (string) ($row['valido_desde'] ?? '');
                            $to = $row['valido_hasta'] ?? null;
                            $active = (int) ($row['es_activo'] ?? 0) === 1;
                            $closedHistory = !$active && is_string($to) && $to > $from;
                            return ($active || $closedHistory) && strtoupper((string) ($row['dia_semana'] ?? '')) === $weekday
                                && $from <= $targetDate && ($to === null || $targetDate < (string) $to);
                        }));
                        if (count($covering) > 1) throw new RuntimeException('assignment_conflict');
                        $source = $covering[0] ?? null;
                        $sourceId = $source === null ? 0 : (int) ($source['id'] ?? 0);
                        if ($sourceId !== (int) $worker['expected_assignment_ids'][$weekday]) throw new RuntimeException('stale_assignment');
                        if ($source !== null && (int) ($source['es_activo'] ?? 0) !== 1) throw new RuntimeException('assignment_conflict');
                        $desiredTemplateId = $worker['schedule'][$weekday];
                        if ($mode === 'initial' && $source !== null && ($source['id_plantilla'] === null ? null : (int) $source['id_plantilla']) !== $desiredTemplateId) {
                            throw new RuntimeException('assignment_conflict');
                        }
                        $sourceTemplateId = $source === null || $source['id_plantilla'] === null ? null : (int) $source['id_plantilla'];
                        $historyWithoutSource = array_values(array_filter($history, static fn(array $row): bool => (int) ($row['id'] ?? 0) !== $sourceId));
                        $nextInterval = ChecadorWeeklyScheduleService::habitualAssignmentInterval(
                            $historyWithoutSource, (int) $workerId, (int) $workplaceId, $weekday, $targetDate
                        );
                        if (!($nextInterval['ok'] ?? false)) throw new RuntimeException('assignment_conflict');
                        if ($source !== null && $sourceTemplateId === $desiredTemplateId) continue;

                        $membership = ($this->membership)((int) $workerId, (int) $workplaceId, $targetDate, '');
                        if (($membership['ok'] ?? false) !== true) throw new RuntimeException((string) ($membership['error'] ?? 'membership_unverified'));
                        $timezone = $readService->timezoneForDate((int) $workplaceId, $targetDate);
                        if (!ChecadorOperationalPeriod::isIanaTimezone($timezone)) throw new RuntimeException('timezone_unresolved');
                        $this->assertAssignmentDateIsSafe($connection, (int) $workerId, (int) $workplaceId, $targetDate, $timezone);
                        $materializedDates = $connection->table('op_rh_v2_jornadas_programadas')
                            ->where('id_personal', (int) $workerId)->where('id_estacion', (int) $workplaceId)
                            ->where('fecha_jornada_local', '>=', $targetDate)->orderBy('fecha_jornada_local')
                            ->lockForUpdate()->pluck('fecha_jornada_local')->all();
                        foreach ($materializedDates as $materializedDate) {
                            if (ChecadorWeeklyScheduleService::weekdayFor((string) $materializedDate) === $weekday) {
                                throw new RuntimeException('journey_already_materialized');
                            }
                        }
                        $template = $desiredTemplateId === null ? null : $this->authorizedTemplate($connection, (int) $workplaceId, $desiredTemplateId);
                        if ($desiredTemplateId !== null && $template === null) throw new RuntimeException('template_not_allowed');
                        $this->assertSegments($connection, $desiredTemplateId);

                        $validTo = self::earliestDate($nextInterval['valid_to'] ?? null, $membership['valid_to'] ?? null);
                        if ($validTo !== null && $validTo <= $targetDate) throw new RuntimeException('invalid_validity');
                        $plans[] = [
                            'worker_id' => (int) $workerId, 'weekday' => $weekday, 'target_date' => $targetDate,
                            'template_id' => $desiredTemplateId, 'valid_to' => $validTo, 'source' => $source,
                            'template_version' => $template['version'] ?? null,
                        ];
                    }
                }
                if ($plans === []) return ['snapshots' => [], 'assignments' => [], 'changed' => false];

                $events = [];
                $activeAssignments = [];
                foreach ($plans as $plan) {
                    $workerId = (int) $plan['worker_id'];
                    $source = $plan['source'];
                    if (is_array($source)) {
                        $closeDate = (string) $plan['target_date'];
                        $updated = $connection->table('op_rh_v2_turnos_asignaciones')->where('id', (int) $source['id'])
                            ->where('id_personal', $workerId)->where('id_estacion', (int) $workplaceId)
                            ->where('es_activo', 1)->update([
                                'es_activo' => 0, 'valido_hasta' => $closeDate, 'actualizado_por_usuario_id' => $actorId,
                            ]);
                        if ($updated !== 1) throw new RuntimeException('stale_assignment');
                        $closed = $this->readAssignment((int) $source['id'], (int) $workplaceId, $workerId);
                        if ($closed === null || (int) $closed['es_activo'] !== 0 || $closed['valido_hasta'] !== $closeDate) {
                            throw new RuntimeException('readback_mismatch');
                        }
                        $events[] = ['operation' => 'REPLACE', 'snapshot' => $closed, 'template_version' => null];
                    }
                    $id = (int) $connection->table('op_rh_v2_turnos_asignaciones')->insertGetId([
                        'id_personal' => $workerId, 'id_estacion' => (int) $workplaceId,
                        'id_plantilla' => $plan['template_id'], 'tipo_asignacion' => 'HABITUAL',
                        'dia_semana' => (string) $plan['weekday'], 'valido_desde' => (string) $plan['target_date'],
                        'valido_hasta' => $plan['valid_to'], 'es_activo' => 1,
                        'creado_at' => self::utcExpression($connection), 'registrado_at_utc' => self::utcExpression($connection),
                        'creado_por_usuario_id' => $actorId, 'motivo' => $auditReason,
                    ]);
                    $createdRow = $this->readAssignment($id, (int) $workplaceId, $workerId, true);
                    if ($createdRow === null || (int) $createdRow['es_activo'] !== 1
                        || ($createdRow['id_plantilla'] ?? null) !== $plan['template_id']
                        || $createdRow['valido_desde'] !== $plan['target_date']
                        || $createdRow['valido_hasta'] !== $plan['valid_to']) throw new RuntimeException('readback_mismatch');
                    $activeAssignments[] = $createdRow;
                    $events[] = ['operation' => 'REPLACE', 'snapshot' => $createdRow, 'template_version' => $plan['template_version']];
                }
                $snapshots = array_values(array_map(static fn(array $event): array => $event['snapshot'], $events));
                $manifest = [
                    'mode' => $mode, 'period_start' => $periodStart, 'period_end' => $periodEnd,
                    'reason' => $auditReason, 'snapshots' => $snapshots,
                ];
                foreach ($events as $event) {
                    $snapshot = $event['snapshot'];
                    $this->audit($connection, $actorId, (int) $workplaceId, (int) $snapshot['id_personal'], (int) $snapshot['id'],
                        (string) $event['operation'], 'HABITUAL', (string) $snapshot['valido_desde'], $snapshot['valido_hasta'],
                        $snapshot['id_plantilla'], $event['template_version'], $keyHash, $fingerprint,
                        ['assignment_id' => (int) $snapshot['id'], 'snapshot' => $snapshot, 'habitual_role_batch' => $manifest]);
                }
                foreach ($plans as $plan) {
                    $effective = $this->readEffectiveHabitualAssignment(
                        $connection, (int) $plan['worker_id'], (int) $workplaceId,
                        (string) $plan['weekday'], (string) $plan['target_date']
                    );
                    if ($effective === null || ($effective['id_plantilla'] ?? null) !== $plan['template_id']) {
                        throw new RuntimeException('readback_mismatch');
                    }
                }
                if ($this->auditCount($actorId, $keyHash, $fingerprint) !== count($events)) {
                    throw new RuntimeException('audit_readback_failed');
                }
                return ['snapshots' => $snapshots, 'assignments' => $activeAssignments, 'changed' => true];
            }, 1);

            if (!($created['changed'] ?? false)) {
                return ['ok' => true, 'assignments' => [], 'replayed' => false, 'changed' => false];
            }
            return ['ok' => true, 'assignments' => $created['assignments'], 'replayed' => false, 'changed' => true];
        } catch (Throwable $exception) {
            $kind = $exception instanceof RuntimeException ? $exception->getMessage() : 'database_write_failed';
            if (!in_array($kind, ['permission_denied', 'workplace_unavailable', 'worker_unavailable', 'membership_unverified',
                'membership_conflict', 'assignment_conflict', 'template_not_allowed', 'invalid_template_segments', 'invalid_validity',
                'invalid_effective_date', 'same_day_not_safe', 'journey_already_materialized', 'timezone_unresolved', 'stale_assignment',
                'readback_mismatch', 'audit_readback_failed'], true)) $kind = 'database_write_failed';
            Logger::warning('Checador M03 habitual role batch write failed', [
                'operation' => 'm03_habitual_role_batch', 'workplace_id' => (int) $workplaceId,
                'worker_count' => count($workers), 'error_code' => $kind,
            ]);
            return self::failure($kind, in_array($kind, ['database_write_failed', 'readback_mismatch', 'audit_readback_failed'], true) ? 503 : 409);
        } finally {
            if ($lockAcquired) $this->releaseLock($connection, $lockName);
        }
    }

    /**
     * Persist a reviewed finite rotation as one M03 transaction. The browser
     * submits configuration plus an opaque idempotency token; every assignment
     * is rebuilt from the canonical preview service inside the transaction.
     *
     * @return array{ok:bool,assignments?:array,assignment?:array,error?:string,status?:int,replayed?:bool}
     */
    public function createRotationBatch(Usuario $user, array $input): array
    {
        $workplaceId = (int) ($input['workplace_id'] ?? 0);
        $key = trim((string) ($input['idempotency_key'] ?? ''));
        $expectedPreview = strtolower(trim((string) ($input['confirmation_fingerprint'] ?? '')));
        $rotationInput = self::normalizedRotationInput($input);
        if ($workplaceId < 1 || $rotationInput === null || !self::validKey($key)
            || preg_match('/\A[a-f0-9]{64}\z/', $expectedPreview) !== 1) {
            return self::failure('invalid_request', 422);
        }
        if (!($this->authorizeWrite)($user, $workplaceId)) return self::failure('permission_denied', 403);
        if (!self::operationalWritesAllowed()) return self::failure('m03_demo_mode_read_only', 403);
        $actorId = (int) ($user->id ?? 0);
        if ($actorId < 1) return self::failure('unauthenticated', 401);

        $payload = [
            'kind' => 'create_rotation_batch',
            'actor_id' => $actorId,
            'workplace_id' => $workplaceId,
            'rotation' => $rotationInput,
            'confirmation_fingerprint' => $expectedPreview,
        ];
        try {
            $encodedPayload = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return self::failure('invalid_request', 422);
        }
        $keyHash = hash('sha256', $key);
        $fingerprint = hash('sha256', $encodedPayload);
        $connection = Capsule::connection();
        $lockName = 'checador_m03_assignment_writer';
        $lockAcquired = false;
        try {
            $lockAcquired = $this->acquireLock($connection, $lockName);
            if (!$lockAcquired) return self::failure('concurrent_write_busy', 409);

            $existing = $this->findIdempotentRotationBatch($actorId, $keyHash);
            if ($existing !== null) {
                if (!hash_equals((string) ($existing['fingerprint'] ?? ''), $fingerprint)) {
                    return self::failure('idempotency_conflict', 409);
                }
                return $this->readBackRotationBatch($existing, $workplaceId, true);
            }

            $created = $connection->transaction(function () use (
                $connection, $user, $actorId, $workplaceId, $rotationInput, $expectedPreview,
                $keyHash, $fingerprint
            ): array {
                $workerIds = $rotationInput['worker_ids'];
                $sortedWorkerIds = $workerIds;
                sort($sortedWorkerIds, SORT_NUMERIC);
                $workerRows = $connection->table('op_rh_personal')->whereIn('id', $sortedWorkerIds)
                    ->orderBy('id')->lockForUpdate()->get(['id', 'estado']);
                if ($workerRows->count() !== count($sortedWorkerIds)) throw new RuntimeException('worker_unavailable');
                foreach ($workerRows as $workerRow) {
                    if ((int) $workerRow->estado !== 1) throw new RuntimeException('worker_unavailable');
                }
                $locality = $connection->table('op_rh_localidades')->where('id', $workplaceId)
                    ->lockForUpdate()->first(['id']);
                if ($locality === null) throw new RuntimeException('workplace_unavailable');
                if (!($this->authorizeWrite)($user, $workplaceId)) throw new RuntimeException('permission_denied');

                // Lock membership, coverage, schedule, and materialization rows
                // in a stable order before rebuilding the reviewed proposal.
                $connection->table('op_rh_personal_localidad_version')->whereIn('worker_id', $sortedWorkerIds)
                    ->orderBy('worker_id')->orderBy('id')->lockForUpdate()->get(['id']);
                $coverageRows = $connection->table('op_rh_v2_worker_workplace_coverage_versions')
                    ->whereIn('id_personal', $sortedWorkerIds)->orderBy('id')->lockForUpdate()->get([
                        'id', 'coverage_uuid', 'id_personal', 'status', 'fecha_desde_local', 'fecha_hasta_local_exclusiva',
                    ]);
                $coverageLatest = [];
                foreach ($coverageRows as $row) {
                    $coverageLatest[(int) $row->id_personal][(string) $row->coverage_uuid] = $row;
                }

                $startDate = $rotationInput['start_date'];
                $dates = ChecadorScheduleRotationPlanner::dates(
                    $startDate, $rotationInput['mode'], $rotationInput['horizon']
                );
                if ($dates === null || $dates === []) throw new RuntimeException('invalid_horizon');
                $endExclusive = (new DateTimeImmutable((string) end($dates), new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d');
                $boundaryStart = (new DateTimeImmutable($startDate, new DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d');
                $boundaryEndDate = $endExclusive;
                $boundaryEndExclusive = (new DateTimeImmutable($boundaryEndDate, new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d');
                $assignmentRows = $connection->table('op_rh_v2_turnos_asignaciones')
                    ->whereIn('id_personal', $sortedWorkerIds)->where('id_estacion', $workplaceId)
                    ->where('valido_desde', '<', $boundaryEndExclusive)
                    ->where(static function ($query) use ($boundaryStart): void {
                        $query->whereNull('valido_hasta')->orWhere('valido_hasta', '>', $boundaryStart);
                    })
                    ->orderBy('id_personal')->orderBy('valido_desde')->orderBy('id')->lockForUpdate()->get(['id', 'id_plantilla']);
                $templateIdsToLock = array_values(array_unique(array_filter(array_merge(
                    array_map('intval', $rotationInput['sequence']),
                    $assignmentRows->pluck('id_plantilla')->filter(static fn($id): bool => $id !== null)
                        ->map(static fn($id): int => (int) $id)->all()
                ), static fn(int $id): bool => $id > 0)));
                sort($templateIdsToLock, SORT_NUMERIC);
                if ($templateIdsToLock !== []) {
                    $connection->table('op_rh_v2_turnos_plantillas')->whereIn('id', $templateIdsToLock)
                        ->orderBy('id')->lockForUpdate()->get(['id']);
                    $connection->table('op_rh_v2_turnos_segmentos')->whereIn('id_plantilla', $templateIdsToLock)
                        ->orderBy('id_plantilla')->orderBy('ordinal')->lockForUpdate()->get(['id']);
                }
                $timezoneRows = $connection->table('op_rh_v2_localidades_zonas_horarias')
                    ->where('id_localidad', $workplaceId)->where('valido_desde', '<=', $boundaryEndDate)
                    ->where(static function ($query) use ($boundaryStart): void {
                        $query->whereNull('valido_hasta')->orWhere('valido_hasta', '>', $boundaryStart);
                    })
                    ->orderBy('valido_desde')->lockForUpdate()->get(['id_localidad']);
                if ($timezoneRows->isEmpty()) throw new RuntimeException('timezone_unresolved');
                $materializedRows = $connection->table('op_rh_v2_jornadas_programadas')
                    ->whereIn('id_personal', $sortedWorkerIds)->where('id_estacion', $workplaceId)
                    ->where('fecha_jornada_local', '>=', $startDate)->where('fecha_jornada_local', '<', $endExclusive)
                    ->orderBy('id_personal')->orderBy('fecha_jornada_local')->orderBy('id')->lockForUpdate()->get([
                        'id', 'id_personal', 'fecha_jornada_local',
                    ]);
                if ($materializedRows->isNotEmpty()) throw new RuntimeException('journey_already_materialized');
                foreach ($coverageLatest as $workerId => $versions) {
                    foreach ($versions as $coverage) {
                        if (in_array((string) $coverage->status, ['REQUESTED', 'AUTHORIZED'], true)
                            && (string) $coverage->fecha_desde_local < $endExclusive
                            && (string) $coverage->fecha_hasta_local_exclusiva > $startDate) {
                            throw new RuntimeException('coverage_overlap_conflict');
                        }
                    }
                }

                $fresh = ($this->rotationPreview)($user, $workplaceId, $rotationInput);
                $freshPreview = is_array($fresh['preview'] ?? null) ? $fresh['preview'] : [];
                if (($fresh['ok'] ?? false) !== true || ($freshPreview['can_confirm'] ?? false) !== true) {
                    throw new RuntimeException('preview_conflict');
                }
                $freshFingerprint = strtolower((string) ($freshPreview['_confirmation_fingerprint'] ?? ''));
                if ($freshFingerprint === '' || !hash_equals($expectedPreview, $freshFingerprint)) {
                    throw new RuntimeException('preview_stale');
                }
                $entries = array_values(array_filter($freshPreview['entries'] ?? [], 'is_array'));
                $expectedCount = count($workerIds) * count($dates);
                if (count($entries) !== $expectedCount || $expectedCount < 1 || $expectedCount > 775) {
                    throw new RuntimeException('preview_stale');
                }
                $expectedEntryKeys = [];
                foreach ($workerIds as $workerId) {
                    foreach ($dates as $date) $expectedEntryKeys[(int) $workerId . ':' . (string) $date] = true;
                }
                $actualEntryKeys = [];
                foreach ($entries as $entry) {
                    $workerId = (int) ($entry['worker_id'] ?? 0);
                    $date = (string) ($entry['date'] ?? '');
                    $key = $workerId . ':' . $date;
                    if (!isset($expectedEntryKeys[$key]) || isset($actualEntryKeys[$key])) {
                        throw new RuntimeException('preview_stale');
                    }
                    $actualEntryKeys[$key] = true;
                }
                if (count($actualEntryKeys) !== $expectedCount) throw new RuntimeException('preview_stale');
                $templateVersions = is_array($freshPreview['_template_versions'] ?? null)
                    ? $freshPreview['_template_versions'] : [];
                foreach (array_values(array_unique(array_filter(array_map(
                    static fn(array $entry): int => (int) ($entry['template_id'] ?? 0), $entries
                ), static fn(int $id): bool => $id > 0))) as $templateId) {
                    $template = $this->authorizedTemplate($connection, $workplaceId, $templateId);
                    if ($template === null || (int) ($templateVersions[$templateId] ?? 0) !== (int) $template['version']) {
                        throw new RuntimeException('template_not_allowed');
                    }
                    $this->assertSegments($connection, $templateId);
                }

                $beforeByKey = is_array($freshPreview['_before_assignments'] ?? null)
                    ? $freshPreview['_before_assignments'] : [];
                foreach ($workerIds as $workerId) {
                    foreach ($dates as $date) {
                        $dayAfter = (new DateTimeImmutable($date, new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d');
                        $validity = ($this->membership)((int) $workerId, $workplaceId, (string) $date, $dayAfter);
                        if (($validity['ok'] ?? false) !== true) {
                            throw new RuntimeException((string) ($validity['error'] ?? 'membership_unverified'));
                        }
                        $timezone = (new ChecadorWeeklyScheduleSqlReadService())->timezoneForDate($workplaceId, (string) $date);
                        if (!ChecadorOperationalPeriod::isIanaTimezone($timezone)) throw new RuntimeException('timezone_unresolved');
                        $this->assertAssignmentDateIsSafe($connection, (int) $workerId, $workplaceId, (string) $date, $timezone);
                        $weekday = ChecadorWeeklyScheduleService::weekdayFor((string) $date);
                        $before = $beforeByKey[$workerId][$date] ?? null;
                        if ($weekday === null || !is_array($before)) throw new RuntimeException('preview_stale');
                    }
                }

                $this->assertNoRotationTemporalConflicts(
                    $connection, $sortedWorkerIds, $workplaceId, $startDate, $endExclusive
                );
                usort($entries, static fn(array $left, array $right): int =>
                    [(int) ($left['worker_id'] ?? 0), (string) ($left['date'] ?? '')]
                    <=> [(int) ($right['worker_id'] ?? 0), (string) ($right['date'] ?? '')]
                );
                $snapshots = [];
                foreach ($entries as $entry) {
                    $workerId = (int) ($entry['worker_id'] ?? 0);
                    $date = (string) ($entry['date'] ?? '');
                    $templateId = isset($entry['template_id']) ? (int) $entry['template_id'] : null;
                    if ($workerId < 1 || !in_array($workerId, $workerIds, true)
                        || !in_array($date, $dates, true) || ($entry['status'] ?? '') !== 'ready'
                        || ($templateId !== null && $templateId < 1)) {
                        throw new RuntimeException('preview_stale');
                    }
                    $dayAfter = (new DateTimeImmutable($date, new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d');
                    $weekday = ChecadorWeeklyScheduleService::weekdayFor($date);
                    if ($weekday === null) throw new RuntimeException('invalid_effective_date');
                    $id = (int) $connection->table('op_rh_v2_turnos_asignaciones')->insertGetId([
                        'id_personal' => $workerId, 'id_estacion' => $workplaceId, 'id_plantilla' => $templateId,
                        'tipo_asignacion' => 'TEMPORAL', 'dia_semana' => $weekday,
                        'valido_desde' => $date, 'valido_hasta' => $dayAfter, 'es_activo' => 1,
                        'creado_at' => self::utcExpression($connection), 'registrado_at_utc' => self::utcExpression($connection),
                        'creado_por_usuario_id' => $actorId, 'motivo' => $rotationInput['reason'],
                        'id_cobertura_version' => null,
                    ]);
                    $expectedRow = [
                        'id' => $id, 'id_personal' => $workerId, 'id_estacion' => $workplaceId,
                        'id_plantilla' => $templateId, 'tipo_asignacion' => 'TEMPORAL', 'dia_semana' => $weekday,
                        'valido_desde' => $date, 'valido_hasta' => $dayAfter, 'es_activo' => 1,
                        'creado_por_usuario_id' => $actorId, 'actualizado_por_usuario_id' => null,
                        'motivo' => $rotationInput['reason'], 'id_cobertura_version' => null,
                    ];
                    $persisted = $this->readRotationAssignment($id, $workplaceId, $workerId);
                    if ($persisted === null) throw new RuntimeException('readback_mismatch');
                    foreach ($expectedRow as $column => $value) {
                        if (($persisted[$column] ?? null) !== $value) throw new RuntimeException('readback_mismatch');
                    }
                    if ($persisted['creado_at'] === '' || $persisted['registrado_at_utc'] === '') {
                        throw new RuntimeException('readback_mismatch');
                    }
                    $snapshots[] = [
                        'row' => $persisted,
                        'worker_name' => (string) ($entry['worker_name'] ?? ''),
                        'date' => $date,
                        'before' => $beforeByKey[$workerId][$date] ?? null,
                    ];
                }

                $manifestSnapshots = array_column($snapshots, 'row');
                $batchManifest = [
                    'batch_id' => $keyHash,
                    'request_fingerprint' => $fingerprint,
                    'preview_fingerprint' => $expectedPreview,
                    'assignment_count' => count($snapshots),
                    'assignments' => $manifestSnapshots,
                    'post_horizon' => $freshPreview['post_horizon'] ?? [],
                ];
                foreach ($snapshots as $index => $snapshot) {
                    $assignment = $snapshot['row'];
                    $template = $assignment['id_plantilla'] === null
                        ? null : $this->templateVersion($connection, (int) $assignment['id_plantilla']);
                    $details = [
                        'batch_id' => $keyHash,
                        'batch_index' => $index + 1,
                        'batch_count' => count($snapshots),
                        'assignment_id' => (int) $assignment['id'],
                        'worker_name' => (string) $snapshot['worker_name'],
                        'local_date' => (string) $snapshot['date'],
                        'reason' => $rotationInput['reason'],
                        'before' => $snapshot['before'],
                        'snapshot' => $assignment,
                    ];
                    if ($index === 0) $details['rotation_batch'] = $batchManifest;
                    $this->audit(
                        $connection, $actorId, $workplaceId, (int) $assignment['id_personal'], (int) $assignment['id'],
                        'ROTATION_BATCH_CREATE', 'TEMPORAL', (string) $assignment['valido_desde'],
                        (string) $assignment['valido_hasta'], $assignment['id_plantilla'], $template['version'] ?? null,
                        $keyHash, $fingerprint, $details
                    );
                }
                $confirmed = [];
                foreach ($manifestSnapshots as $snapshot) {
                    $row = $this->readRotationAssignment((int) $snapshot['id'], $workplaceId, (int) $snapshot['id_personal']);
                    if ($row === null || $row !== $snapshot) throw new RuntimeException('readback_mismatch');
                    $confirmed[] = $row;
                }
                if ($this->auditCount($actorId, $keyHash, $fingerprint) !== count($manifestSnapshots)) {
                    throw new RuntimeException('audit_readback_failed');
                }
                return [
                    'assignments' => $confirmed,
                    'manifest' => $batchManifest,
                ];
            }, 1);

            $rows = [];
            foreach ($created['assignments'] as $snapshot) {
                $row = $this->readRotationAssignment((int) $snapshot['id'], (int) $snapshot['id_estacion'], (int) $snapshot['id_personal']);
                if ($row === null || $row !== $snapshot) return self::failure('readback_mismatch', 502);
                $rows[] = $row;
            }
            return [
                'ok' => true, 'assignments' => $rows, 'assignment' => $rows[0] ?? null,
                'post_horizon' => $created['manifest']['post_horizon'] ?? [], 'replayed' => false,
            ];
        } catch (Throwable $exception) {
            $kind = $exception instanceof RuntimeException ? $exception->getMessage() : 'database_write_failed';
            $allowed = [
                'permission_denied', 'worker_unavailable', 'workplace_unavailable', 'membership_unverified',
                'membership_conflict', 'invalid_membership_date', 'invalid_effective_date', 'invalid_horizon',
                'template_not_allowed', 'invalid_template_segments', 'timezone_unresolved',
                'same_day_not_safe', 'journey_already_materialized', 'coverage_overlap_conflict', 'assignment_conflict',
                'preview_conflict', 'preview_stale', 'readback_mismatch', 'audit_readback_failed',
            ];
            if (!in_array($kind, $allowed, true)) $kind = 'database_write_failed';
            Logger::warning('Checador M03 SQL rotation batch write failed', [
                'operation' => 'm03_rotation_batch_create', 'workplace_id' => $workplaceId,
                'worker_count' => count($rotationInput['worker_ids']), 'error_code' => $kind,
            ]);
            $status = in_array($kind, ['database_write_failed', 'readback_mismatch', 'audit_readback_failed'], true)
                ? 503 : (in_array($kind, ['permission_denied'], true) ? 403 : 409);
            return self::failure($kind, $status);
        } finally {
            if ($lockAcquired) $this->releaseLock($connection, $lockName);
        }
    }

    /** @return array{ok:bool,assignment?:array,error?:string,status?:int,replayed?:bool} */
    public function close(Usuario $user, array $input): array
    {
        $workplaceId = (int) ($input['workplace_id'] ?? 0);
        $workerId = (int) ($input['worker_id'] ?? 0);
        $assignmentId = (int) ($input['assignment_id'] ?? 0);
        $closeDate = trim((string) ($input['effective_close_date'] ?? ''));
        $expectedFrom = trim((string) ($input['expected_valido_desde'] ?? ''));
        $expectedTo = trim((string) ($input['expected_valido_hasta'] ?? '')) ?: null;
        $key = trim((string) ($input['idempotency_key'] ?? ''));
        if ($workplaceId < 1 || $workerId < 1 || $assignmentId < 1 || !self::isDate($closeDate)
            || !self::isDate($expectedFrom) || ($expectedTo !== null && !self::isDate($expectedTo)) || !self::validKey($key)) {
            return self::failure('invalid_request', 422);
        }
        if (!($this->authorizeWrite)($user, $workplaceId)) return self::failure('permission_denied', 403);
        if (!self::operationalWritesAllowed()) return self::failure('m03_demo_mode_read_only', 403);
        return $this->mutate($user, $workplaceId, $workerId, '', 'CLOSE', $key, [
            'kind' => 'close', 'assignment_id' => $assignmentId, 'close_date' => $closeDate,
            'expected_from' => $expectedFrom, 'expected_to' => $expectedTo,
        ]);
    }

    /** @return array{ok:bool,assignment?:array,error?:string,status?:int,replayed?:bool} */
    public function replace(Usuario $user, array $input): array
    {
        $workplaceId = (int) ($input['workplace_id'] ?? 0);
        $workerId = (int) ($input['worker_id'] ?? 0);
        $assignmentId = (int) ($input['assignment_id'] ?? 0);
        $closeDate = trim((string) ($input['effective_close_date'] ?? ''));
        $expectedFrom = trim((string) ($input['expected_valido_desde'] ?? ''));
        $expectedTo = trim((string) ($input['expected_valido_hasta'] ?? '')) ?: null;
        $replacementTo = trim((string) ($input['replacement_valido_hasta'] ?? '')) ?: null;
        $templateValue = trim((string) ($input['replacement_template_id'] ?? ''));
        $key = trim((string) ($input['idempotency_key'] ?? ''));
        if ($workplaceId < 1 || $workerId < 1 || $assignmentId < 1 || !self::isDate($closeDate)
            || !self::isDate($expectedFrom) || ($expectedTo !== null && !self::isDate($expectedTo))
            || ($replacementTo !== null && !self::isDate($replacementTo))
            || ($templateValue !== 'REST' && filter_var($templateValue, FILTER_VALIDATE_INT) === false)
            || !self::validKey($key)) return self::failure('invalid_request', 422);
        if ($replacementTo !== null && $replacementTo <= $closeDate) return self::failure('invalid_validity', 422);
        $templateId = $templateValue === 'REST' ? null : (int) $templateValue;
        if ($templateId !== null && $templateId < 1) return self::failure('invalid_template', 422);
        if (!($this->authorizeWrite)($user, $workplaceId)) return self::failure('permission_denied', 403);
        if (!self::operationalWritesAllowed()) return self::failure('m03_demo_mode_read_only', 403);
        return $this->mutate($user, $workplaceId, $workerId, '', 'REPLACE', $key, [
            'kind' => 'replace', 'assignment_id' => $assignmentId, 'close_date' => $closeDate,
            'expected_from' => $expectedFrom, 'expected_to' => $expectedTo,
            'replacement_to' => $replacementTo, 'template_id' => $templateId,
        ]);
    }

    private function mutate(Usuario $user, int $workplaceId, int $workerId, string $weekday, string $operation, string $key, array $payload): array
    {
        $actorId = (int) ($user->id ?? 0);
        if ($actorId < 1) return self::failure('unauthenticated', 401);
        // The existing schema has no dedicated unique idempotency column. The
        // durable key hash/fingerprint lives in the assignment audit JSON written
        // in the same transaction; this DB-wide lock serializes lookup and writes
        // across Portal3 instances. It does not replace the durable audit record,
        // and the API writer must be cut off before this service is enabled.
        $lockName = 'checador_m03_assignment_writer';
        $connection = Capsule::connection();
        $lockAcquired = false;
        $keyHash = hash('sha256', $key);
        $fingerprint = hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        try {
            $lockAcquired = $this->acquireLock($connection, $lockName);
            if (!$lockAcquired) return self::failure('concurrent_write_busy', 409);
            $existing = $this->findIdempotentAudit($actorId, $keyHash);
            if ($existing !== null) {
                if (!hash_equals((string) ($existing['fingerprint'] ?? ''), $fingerprint)) {
                    return self::failure('idempotency_conflict', 409);
                }
                $row = is_array($existing['snapshot'] ?? null) ? $existing['snapshot'] : null;
                $id = (int) ($existing['assignment_id'] ?? 0);
                if ($row === null) $row = $id > 0 ? $this->readAssignment($id, $workplaceId, $workerId) : null;
                return $row === null ? self::failure('idempotency_readback_failed', 502)
                    : ['ok' => true, 'assignment' => $row, 'replayed' => true];
            }

            $timezone = null;
            if (($payload['kind'] ?? '') === 'create') {
                $timezone = (new ChecadorWeeklyScheduleSqlReadService())->timezoneForDate(
                    $workplaceId, (string) ($payload['target_date'] ?? $payload['valid_from'] ?? '')
                );
            }
            if (($payload['kind'] ?? '') === 'create' && !ChecadorOperationalPeriod::isIanaTimezone($timezone)) {
                return self::failure('timezone_unresolved', 422);
            }
            $result = $connection->transaction(function () use (
                $connection, $user, $actorId, $workplaceId, $workerId, $weekday, $operation, $payload, $timezone, $keyHash, $fingerprint
            ): array {
                $worker = RhPersonal::query()->whereKey($workerId)->lockForUpdate()->first(['id', 'estado']);
                if ($worker === null || (int) $worker->estado !== 1) throw new RuntimeException('worker_unavailable');
                if (!($this->authorizeWrite)($user, $workplaceId)) throw new RuntimeException('permission_denied');

                if ($payload['kind'] === 'create') {
                    $validity = ($this->membership)($workerId, $workplaceId, (string) $payload['valid_from'], (string) ($payload['valid_to'] ?? ''));
                    if (($validity['ok'] ?? false) !== true) throw new RuntimeException((string) ($validity['error'] ?? 'membership_unverified'));
                    $validTo = $payload['valid_to'] ?? $validity['valid_to'];
                    if ($payload['assignment_type'] === 'HABITUAL') {
                        $history = $connection->table('op_rh_v2_turnos_asignaciones')->where('id_personal', $workerId)
                            ->where('id_estacion', $workplaceId)->where('dia_semana', $weekday)
                            ->orderBy('valido_desde')->orderBy('id')->lockForUpdate()->get()->map(static fn($row): array => (array) $row)->all();
                        $interval = ChecadorWeeklyScheduleService::habitualAssignmentInterval(
                            $history, $workerId, $workplaceId, $weekday, (string) $payload['valid_from']
                        );
                        if (!($interval['ok'] ?? false)) throw new RuntimeException('assignment_conflict');
                        $validTo = self::earliestDate($interval['valid_to'] ?? null, $validTo);
                    } else {
                        $conflict = $connection->table('op_rh_v2_turnos_asignaciones')->where('id_personal', $workerId)
                            ->where('id_estacion', $workplaceId)->where('dia_semana', $weekday)->where('tipo_asignacion', 'TEMPORAL')
                            ->where('valido_desde', '<', (string) $payload['valid_to'])
                            ->where(static function ($query) use ($payload): void {
                                $query->whereNull('valido_hasta')->orWhere('valido_hasta', '>', (string) $payload['valid_from']);
                            })->lockForUpdate()->exists();
                        if ($conflict) throw new RuntimeException('assignment_conflict');
                    }
                    if ($validTo !== null && $validTo <= (string) $payload['valid_from']) {
                        throw new RuntimeException('invalid_validity');
                    }
                    $template = $payload['template_id'] === null ? null : $this->authorizedTemplate($connection, $workplaceId, (int) $payload['template_id']);
                    if ($payload['template_id'] !== null && $template === null) throw new RuntimeException('template_not_allowed');
                    $this->assertSegments($connection, $payload['template_id']);
                    $this->assertAssignmentDateIsSafe(
                        $connection, $workerId, $workplaceId, (string) ($payload['target_date'] ?? $payload['valid_from']), $timezone
                    );
                    $id = (int) $connection->table('op_rh_v2_turnos_asignaciones')->insertGetId([
                        'id_personal' => $workerId, 'id_estacion' => $workplaceId,
                        'id_plantilla' => $payload['template_id'], 'tipo_asignacion' => $payload['assignment_type'],
                        'dia_semana' => $weekday, 'valido_desde' => $payload['valid_from'], 'valido_hasta' => $validTo,
                        'es_activo' => 1, 'creado_at' => self::utcExpression($connection),
                        'registrado_at_utc' => self::utcExpression($connection), 'creado_por_usuario_id' => $actorId,
                        'motivo' => $payload['reason'] !== '' ? $payload['reason'] : null,
                    ]);
                    $this->audit($connection, $actorId, $workplaceId, $workerId, $id, $operation, $payload['assignment_type'],
                        (string) $payload['valid_from'], $validTo, $payload['template_id'], $template['version'] ?? null,
                        $keyHash, $fingerprint, ['assignment_id' => $id, 'snapshot' => [
                            'id' => $id, 'id_personal' => $workerId, 'id_estacion' => $workplaceId,
                            'id_plantilla' => $payload['template_id'], 'tipo_asignacion' => $payload['assignment_type'],
                            'dia_semana' => $weekday, 'valido_desde' => $payload['valid_from'],
                            'valido_hasta' => $validTo, 'es_activo' => 1,
                        ]]);
                    return ['assignment_id' => $id, 'valid_to' => $validTo];
                }

                $source = $connection->table('op_rh_v2_turnos_asignaciones')->where('id', (int) $payload['assignment_id'])
                    ->where('id_personal', $workerId)->where('id_estacion', $workplaceId)->lockForUpdate()->first();
                if ($source === null || (int) $source->es_activo !== 1
                    || (string) $source->valido_desde !== (string) $payload['expected_from']
                    || ($source->valido_hasta === null ? null : (string) $source->valido_hasta) !== ($payload['expected_to'] ?? null)) {
                    throw new RuntimeException('stale_assignment');
                }
                $closeDate = (string) $payload['close_date'];
                if ($closeDate <= (string) $source->valido_desde
                    || ($source->valido_hasta !== null && $closeDate > (string) $source->valido_hasta)
                    || ChecadorWeeklyScheduleService::weekdayFor($closeDate) !== (string) $source->dia_semana) {
                    throw new RuntimeException('invalid_close_date');
                }
                $closeTimezone = (new ChecadorWeeklyScheduleSqlReadService())->timezoneForDate($workplaceId, $closeDate);
                if (!ChecadorOperationalPeriod::isIanaTimezone($closeTimezone)) throw new RuntimeException('timezone_unresolved');
                $todayLocal = ChecadorOperationalPeriod::currentLocalDate($closeTimezone, ($this->clock)());
                if ($todayLocal === null || $closeDate < $todayLocal) throw new RuntimeException('invalid_close_date');
                if ($closeDate === $todayLocal) throw new RuntimeException('same_day_not_safe');
                $adjacentStart = (new DateTimeImmutable($closeDate, new DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d');
                $adjacentEnd = (new DateTimeImmutable($closeDate, new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d');
                if ($connection->table('op_rh_v2_jornadas_programadas')->where('id_personal', $workerId)
                    ->where('id_estacion', $workplaceId)->whereBetween('fecha_jornada_local', [$adjacentStart, $adjacentEnd])
                    ->lockForUpdate()->exists()) {
                    throw new RuntimeException('journey_already_materialized');
                }
                $updated = $connection->table('op_rh_v2_turnos_asignaciones')->where('id', (int) $source->id)
                    ->where('es_activo', 1)->update([
                        'es_activo' => 0, 'valido_hasta' => $closeDate, 'actualizado_por_usuario_id' => $actorId,
                    ]);
                if ($updated !== 1) throw new RuntimeException('stale_assignment');
                $oldTemplate = $source->id_plantilla === null ? null : $this->templateVersion($connection, (int) $source->id_plantilla);
                $this->audit($connection, $actorId, $workplaceId, $workerId, (int) $source->id, $operation,
                    (string) $source->tipo_asignacion, (string) $source->valido_desde, $closeDate,
                    $source->id_plantilla === null ? null : (int) $source->id_plantilla, $oldTemplate['version'] ?? null,
                    $keyHash, $fingerprint, ['assignment_id' => (int) $source->id, 'snapshot' => [
                        'id' => (int) $source->id, 'id_personal' => $workerId, 'id_estacion' => $workplaceId,
                        'id_plantilla' => $source->id_plantilla === null ? null : (int) $source->id_plantilla,
                        'tipo_asignacion' => (string) $source->tipo_asignacion, 'dia_semana' => (string) $source->dia_semana,
                        'valido_desde' => (string) $source->valido_desde, 'valido_hasta' => $closeDate, 'es_activo' => 0,
                    ]]);
                if ($payload['kind'] === 'close') return ['assignment_id' => (int) $source->id, 'closed_id' => (int) $source->id];

                $validity = ($this->membership)($workerId, $workplaceId, $closeDate, (string) ($payload['replacement_to'] ?? ''));
                if (($validity['ok'] ?? false) !== true) throw new RuntimeException((string) ($validity['error'] ?? 'membership_unverified'));
                $nextBoundary = null;
                if ((string) $source->tipo_asignacion === 'HABITUAL') {
                    $history = $connection->table('op_rh_v2_turnos_asignaciones')->where('id_personal', $workerId)
                        ->where('id_estacion', $workplaceId)->where('dia_semana', (string) $source->dia_semana)
                        ->where('tipo_asignacion', 'HABITUAL')->orderBy('valido_desde')->orderBy('id')
                        ->lockForUpdate()->get()->map(static fn($row): array => (array) $row)->all();
                    $interval = ChecadorWeeklyScheduleService::habitualAssignmentInterval(
                        $history, $workerId, $workplaceId, (string) $source->dia_semana, $closeDate
                    );
                    if (!($interval['ok'] ?? false)) throw new RuntimeException('assignment_conflict');
                    $nextBoundary = $interval['valid_to'] ?? null;
                } else {
                    $nextBoundary = (new DateTimeImmutable($closeDate, new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d');
                }
                $replacementTo = self::earliestDate(
                    self::earliestDate($payload['replacement_to'] ?? null, $nextBoundary),
                    $validity['valid_to'] ?? null
                );
                if ($replacementTo !== null && $replacementTo <= $closeDate) throw new RuntimeException('invalid_validity');
                $template = $payload['template_id'] === null ? null : $this->authorizedTemplate($connection, $workplaceId, (int) $payload['template_id']);
                if ($payload['template_id'] !== null && $template === null) throw new RuntimeException('template_not_allowed');
                $this->assertSegments($connection, $payload['template_id']);
                $newId = (int) $connection->table('op_rh_v2_turnos_asignaciones')->insertGetId([
                    'id_personal' => $workerId, 'id_estacion' => $workplaceId,
                    'id_plantilla' => $payload['template_id'], 'tipo_asignacion' => (string) $source->tipo_asignacion,
                    'dia_semana' => (string) $source->dia_semana, 'valido_desde' => $closeDate, 'valido_hasta' => $replacementTo,
                    'es_activo' => 1, 'creado_at' => self::utcExpression($connection),
                    'registrado_at_utc' => self::utcExpression($connection), 'creado_por_usuario_id' => $actorId,
                    'motivo' => 'REEMPLAZO M03',
                ]);
                $this->audit($connection, $actorId, $workplaceId, $workerId, $newId, 'REPLACE',
                    (string) $source->tipo_asignacion, $closeDate, $replacementTo, $payload['template_id'], $template['version'] ?? null,
                    $keyHash, $fingerprint, ['assignment_id' => $newId, 'replaces_assignment_id' => (int) $source->id,
                        'snapshot' => [
                            'id' => $newId, 'id_personal' => $workerId, 'id_estacion' => $workplaceId,
                            'id_plantilla' => $payload['template_id'], 'tipo_asignacion' => (string) $source->tipo_asignacion,
                            'dia_semana' => (string) $source->dia_semana, 'valido_desde' => $closeDate,
                            'valido_hasta' => $replacementTo, 'es_activo' => 1,
                        ]]);
                return ['assignment_id' => $newId, 'closed_id' => (int) $source->id, 'close_date' => $closeDate,
                    'valid_to' => $replacementTo, 'template_id' => $payload['template_id']];
            }, 1);

            $row = $this->readAssignment((int) $result['assignment_id'], $workplaceId, $workerId);
            if ($row === null) return self::failure('readback_failed', 502);
            if ($payload['kind'] === 'create'
                && ((string) $row['valido_desde'] !== (string) $payload['valid_from']
                    || (($row['id_plantilla'] ?? null) !== ($payload['template_id'] ?? null))
                    || (string) $row['tipo_asignacion'] !== (string) $payload['assignment_type']
                    || (string) $row['dia_semana'] !== (string) $weekday
                    || (($row['valido_hasta'] ?? null) !== ($result['valid_to'] ?? null))
                    || (int) $row['es_activo'] !== 1)) return self::failure('readback_mismatch', 502);
            if ($payload['kind'] === 'close'
                && ((int) $row['es_activo'] !== 0 || (string) $row['valido_hasta'] !== (string) $payload['close_date'])) {
                return self::failure('readback_mismatch', 502);
            }
            if ($payload['kind'] === 'replace') {
                $closed = $this->readAssignment((int) $result['closed_id'], $workplaceId, $workerId);
                if ($closed === null || (int) $closed['es_activo'] !== 0
                    || (string) $closed['valido_hasta'] !== (string) $result['close_date']
                    || (int) $row['es_activo'] !== 1 || (string) $row['valido_desde'] !== (string) $result['close_date']
                    || (($row['id_plantilla'] ?? null) !== ($result['template_id'] ?? null))
                    || (($row['valido_hasta'] ?? null) !== ($result['valid_to'] ?? null))) {
                    return self::failure('readback_mismatch', 502);
                }
            }
            $auditCount = $this->auditCount($actorId, $keyHash, $fingerprint);
            if ($auditCount < 1) return self::failure('audit_readback_failed', 502);
            return ['ok' => true, 'assignment' => $row, 'replayed' => false];
        } catch (Throwable $exception) {
            $kind = $exception instanceof RuntimeException ? $exception->getMessage() : 'database_write_failed';
            if (!in_array($kind, ['permission_denied', 'worker_unavailable', 'membership_unverified', 'membership_conflict',
                'assignment_conflict', 'template_not_allowed', 'invalid_template_segments', 'stale_assignment',
                'invalid_close_date', 'invalid_validity', 'invalid_membership_date', 'invalid_effective_date',
                'same_day_not_safe', 'journey_already_materialized', 'timezone_unresolved'], true)) $kind = 'database_write_failed';
            Logger::warning('Checador M03 SQL assignment write failed', [
                'operation' => 'm03_assignment_' . strtolower($operation), 'workplace_id' => $workplaceId,
                'worker_id' => $workerId, 'error_code' => $kind,
            ]);
            return self::failure($kind, $kind === 'database_write_failed' ? 503 : 409);
        } finally {
            if ($lockAcquired) $this->releaseLock($connection, $lockName);
        }
    }

    private function resolveMembership(int $workerId, int $workplaceId, string $from, string $to): array
    {
        $reader = new ChecadorWeeklyScheduleSqlReadService();
        $timezone = $reader->timezoneForDate($workplaceId, $from);
        if ($timezone === null) return ['ok' => false, 'error' => 'membership_unverified'];
        $start = (new DateTimeImmutable($from . ' 00:00:00', new DateTimeZone($timezone)))
            ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
        $resolved = (new WorkerWorkplaceAssignmentResolver())->resolveAssignments($workerId, $start);
        if (!in_array($resolved['status'] ?? '', ['RESOLVED_SINGLE', 'RESOLVED_MULTIPLE'], true)) {
            return ['ok' => false, 'error' => 'membership_unverified'];
        }
        $matches = array_values(array_filter($resolved['assignments'] ?? [], static fn(array $row): bool =>
            (int) ($row['workplace_id'] ?? 0) === $workplaceId));
        if (count($matches) !== 1) return ['ok' => false, 'error' => count($matches) > 1 ? 'membership_conflict' : 'membership_unverified'];
        $validToUtc = $matches[0]['valid_to_utc'] ?? null;
        $membershipEndLocal = null;
        if (is_string($validToUtc) && $validToUtc !== '') {
            $membershipEndLocal = (new DateTimeImmutable($validToUtc))->setTimezone(new DateTimeZone($timezone))->format('Y-m-d');
            if ($membershipEndLocal <= $from) return ['ok' => false, 'error' => 'invalid_membership_date'];
            if ($to !== null && $to !== '' && $membershipEndLocal < $to) {
                return ['ok' => true, 'valid_to' => $membershipEndLocal];
            }
        }
        return ['ok' => true, 'valid_to' => $membershipEndLocal];
    }

    private function authorizedTemplate($connection, int $workplaceId, int $templateId): ?array
    {
        $query = $connection->table('op_rh_v2_turnos_plantillas')->where('id', $templateId)->where('es_activo', 1);
        if ($workplaceId === ChecadorAccessService::AUTOLAVADO_LOCALITY_ID) {
            $query->where('scope', 'STATION')->where('id_estacion', $workplaceId);
        } else {
            $query->where(static function ($scope) use ($workplaceId): void {
                $scope->where(static function ($global): void { $global->where('scope', 'GLOBAL')->whereNull('id_estacion'); })
                    ->orWhere(static function ($station) use ($workplaceId): void { $station->where('scope', 'STATION')->where('id_estacion', $workplaceId); });
            });
        }
        $row = $query->lockForUpdate()->first(['id', 'version', 'scope', 'id_estacion']);
        return $row === null ? null : ['id' => (int) $row->id, 'version' => (int) $row->version];
    }

    private function assertSegments($connection, ?int $templateId): void
    {
        if ($templateId === null) return;
        $segments = $connection->table('op_rh_v2_turnos_segmentos')->where('id_plantilla', $templateId)
            ->orderBy('ordinal')->lockForUpdate()->get(['tipo_segmento', 'hora_inicio_local', 'hora_fin_local', 'dia_offset_inicio', 'dia_offset_fin']);
        $workCount = 0;
        foreach ($segments as $segment) {
            if (strtoupper((string) $segment->tipo_segmento) === 'WORK') {
                $workCount++;
            }
            if (!self::validTime((string) $segment->hora_inicio_local) || !self::validTime((string) $segment->hora_fin_local)
                || !in_array((int) $segment->dia_offset_inicio, [0, 1], true)
                || !in_array((int) $segment->dia_offset_fin, [0, 1], true)) throw new RuntimeException('invalid_template_segments');
        }
        if ($workCount < 1) throw new RuntimeException('invalid_template_segments');
    }

    /** Never alter today's schedule while punches or the Motor may still be processing it. */
    private function assertAssignmentDateIsSafe(
        $connection,
        int $workerId,
        int $workplaceId,
        string $targetDate,
        string $timezone
    ): void {
        if ($connection->table('op_rh_v2_jornadas_programadas')
            ->where('id_personal', $workerId)->where('id_estacion', $workplaceId)
            ->where('fecha_jornada_local', $targetDate)->exists()) {
            throw new RuntimeException('journey_already_materialized');
        }

        $nowUtc = ($this->clock)()->setTimezone(new DateTimeZone('UTC'));
        $today = ChecadorOperationalPeriod::currentLocalDate($timezone, $nowUtc);
        if ($today === null || $targetDate < $today) throw new RuntimeException('invalid_effective_date');
        if ($targetDate === $today) throw new RuntimeException('same_day_not_safe');
    }

    private function audit($connection, int $actorId, int $workplaceId, int $workerId, int $assignmentId, string $operation,
        string $type, string $from, ?string $to, ?int $templateId, ?int $templateVersion,
        string $keyHash, string $fingerprint, array $extra): void
    {
        $targetAccountId = null;
        try {
            $target = $connection->table('op_rh_v2_portal_worker_identity')->where('id_personal', $workerId)
                ->where('estado', 'ACTIVE')->orderByDesc('id')->value('id_usuario');
            $targetAccountId = filter_var($target, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
        } catch (Throwable) {
            // Identity is optional for non-remote M03 use; the assignment audit still records the actor.
        }
        $systemsPolicy = ChecadorAccessService::systemsDepartmentPolicy($actorId, $targetAccountId);
        $scheduleDecision = ($this->auditAuthorization)($workplaceId);
        $details = json_encode($extra + [
            'idempotency_key_hash' => $keyHash, 'payload_fingerprint' => $fingerprint,
            'writer' => 'portal3_m03_sql_v1',
            'authorization_policy' => !empty($scheduleDecision['allowed'])
                && is_string($scheduleDecision['policy_source'] ?? null)
                ? $scheduleDecision['policy_source'] : 'M03_SCHEDULE_CAPABILITY',
            'policy_version' => !empty($scheduleDecision['allowed'])
                ? ($scheduleDecision['policy_version'] ?? null) : null,
            'actor_is_target_account' => !empty($systemsPolicy['allowed'])
                && !empty($systemsPolicy['actor_is_target_account']),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($details)) throw new RuntimeException('database_write_failed');
        $connection->table('op_rh_v2_turnos_audit_log')->insert([
            'entity_type' => 'ASSIGNMENT', 'entity_id' => $assignmentId,
            'operacion' => $operation, 'id_usuario_actor' => $actorId, 'id_estacion' => $workplaceId,
            'id_personal' => $workerId, 'tipo_asignacion' => $type,
            'valido_desde' => $from, 'valido_hasta' => $to,
            'id_plantilla' => $templateId, 'version_plantilla' => $templateVersion,
            'detalle_json' => $details, 'recorded_at_utc' => self::utcExpression($connection),
        ]);
    }

    /** @return array<string,mixed>|null */
    private function findIdempotentRotationBatch(int $actorId, string $keyHash): ?array
    {
        $jsonValue = "JSON_UNQUOTE(JSON_EXTRACT(detalle_json, '$.idempotency_key_hash'))";
        $rows = Capsule::table('op_rh_v2_turnos_audit_log')->where('entity_type', 'ASSIGNMENT')
            ->where('id_usuario_actor', $actorId)->whereRaw($jsonValue . ' = ?', [$keyHash])
            ->orderBy('id')->get(['entity_id', 'detalle_json']);
        if ($rows->isEmpty()) return null;
        $fingerprint = '';
        $manifest = null;
        $count = 0;
        foreach ($rows as $row) {
            $details = json_decode((string) $row->detalle_json, true);
            if (!is_array($details)) return ['malformed' => true];
            $count++;
            $currentFingerprint = (string) ($details['payload_fingerprint'] ?? '');
            if ($fingerprint !== '' && !hash_equals($fingerprint, $currentFingerprint)) return ['malformed' => true];
            $fingerprint = $currentFingerprint;
            if (is_array($details['rotation_batch'] ?? null)) $manifest = $details['rotation_batch'];
        }
        return ['fingerprint' => $fingerprint, 'manifest' => $manifest, 'audit_count' => $count];
    }

    /** @param array<string,mixed> $existing @return array<string,mixed> */
    private function readBackRotationBatch(array $existing, int $workplaceId, bool $replayed): array
    {
        if (!empty($existing['malformed']) || !is_array($existing['manifest'] ?? null)) {
            return self::failure('idempotency_readback_failed', 502);
        }
        $manifest = $existing['manifest'];
        $snapshots = $manifest['assignments'] ?? null;
        $expectedCount = (int) ($manifest['assignment_count'] ?? 0);
        if (!is_array($snapshots) || $expectedCount < 1 || count($snapshots) !== $expectedCount
            || (int) ($existing['audit_count'] ?? 0) !== $expectedCount) {
            return self::failure('idempotency_readback_failed', 502);
        }
        $rows = [];
        foreach ($snapshots as $snapshot) {
            if (!is_array($snapshot) || (int) ($snapshot['id_estacion'] ?? 0) !== $workplaceId) {
                return self::failure('idempotency_readback_failed', 502);
            }
            $row = $this->readRotationAssignment(
                (int) ($snapshot['id'] ?? 0), $workplaceId, (int) ($snapshot['id_personal'] ?? 0)
            );
            if ($row === null || $row !== $snapshot) return self::failure('idempotency_readback_failed', 502);
            $rows[] = $row;
        }
        return [
            'ok' => true, 'assignments' => $rows, 'assignment' => $rows[0] ?? null,
            'post_horizon' => is_array($manifest['post_horizon'] ?? null) ? $manifest['post_horizon'] : [],
            'replayed' => $replayed,
        ];
    }

    /** @param list<int> $workerIds */
    private function assertNoRotationTemporalConflicts(
        $connection,
        array $workerIds,
        int $workplaceId,
        string $startDate,
        string $endExclusive
    ): void {
        $conflict = $connection->table('op_rh_v2_turnos_asignaciones')->whereIn('id_personal', $workerIds)
            ->where('id_estacion', $workplaceId)->where('tipo_asignacion', 'TEMPORAL')->where('es_activo', 1)
            ->where('valido_desde', '<', $endExclusive)
            ->where(static function ($query) use ($startDate): void {
                $query->whereNull('valido_hasta')->orWhere('valido_hasta', '>', $startDate);
            })->orderBy('id_personal')->orderBy('valido_desde')->orderBy('id')->lockForUpdate()->first(['id']);
        if ($conflict !== null) throw new RuntimeException('assignment_conflict');
    }

    /** @return array<string,mixed>|null */
    private static function normalizedRotationInput(array $input): ?array
    {
        $workplaceId = filter_var($input['workplace_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $startDate = is_string($input['start_date'] ?? null) ? trim($input['start_date']) : '';
        $mode = strtoupper(trim((string) ($input['mode'] ?? '')));
        $horizon = strtoupper(trim((string) ($input['horizon'] ?? '')));
        $reason = is_string($input['reason'] ?? null) ? trim($input['reason']) : '';
        $workerInput = $input['worker_ids'] ?? null;
        $sequenceInput = $input['sequence'] ?? null;
        $groupOffset = filter_var($input['group_offset'] ?? null, FILTER_VALIDATE_INT);
        $offsetInput = $input['worker_offsets'] ?? [];
        if ($workplaceId === false || !self::isDate($startDate) || $reason === '' || mb_strlen($reason) > 255
            || !is_array($workerInput) || $workerInput === [] || count($workerInput) > 25
            || !is_array($sequenceInput) || $sequenceInput === [] || count($sequenceInput) > 4
            || $groupOffset === false || $groupOffset < 0 || !is_array($offsetInput)) return null;
        $workerIds = [];
        foreach ($workerInput as $worker) {
            $id = filter_var($worker, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) return null;
            $workerIds[] = (int) $id;
        }
        if (count(array_unique($workerIds)) !== count($workerIds)) return null;
        $sequence = [];
        foreach ($sequenceInput as $template) {
            $id = filter_var($template, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) return null;
            $sequence[] = (int) $id;
        }
        if (count(array_unique($sequence)) !== count($sequence)
            || ($mode === 'FIXED' ? count($sequence) !== 1 : count($sequence) < 2)
            || !in_array($mode, ['EVERY_7_DAYS', 'EVERY_14_DAYS', 'EVERY_15_DAYS', 'CALENDAR_FORTNIGHT', 'FIXED'], true)
            || ($mode !== 'FIXED' && $groupOffset >= count($sequence))
            || ChecadorScheduleRotationPlanner::dates($startDate, $mode, $horizon) === null) return null;
        $offsets = [];
        foreach ($offsetInput as $workerId => $offset) {
            $id = filter_var((string) $workerId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $value = filter_var($offset, FILTER_VALIDATE_INT);
            if ($id === false || !in_array((int) $id, $workerIds, true) || $value === false
                || $value < 0 || $value >= count($sequence)) return null;
            $offsets[(int) $id] = (int) $value;
        }
        ksort($offsets, SORT_NUMERIC);
        return [
            'workplace_id' => (int) $workplaceId,
            'start_date' => $startDate,
            'mode' => $mode,
            'horizon' => $horizon,
            'worker_ids' => $workerIds,
            'sequence' => $sequence,
            'group_offset' => (int) $groupOffset,
            'worker_offsets' => $offsets,
            'reason' => $reason,
        ];
    }

    private function findIdempotentAudit(int $actorId, string $keyHash): ?array
    {
        $query = Capsule::table('op_rh_v2_turnos_audit_log')->where('entity_type', 'ASSIGNMENT')
            ->where('id_usuario_actor', $actorId);
        $jsonValue = Capsule::connection()->getDriverName() === 'mysql'
            ? "JSON_UNQUOTE(JSON_EXTRACT(detalle_json, '$.idempotency_key_hash'))"
            : "JSON_EXTRACT(detalle_json, '$.idempotency_key_hash')";
        $row = $query->whereRaw($jsonValue . ' = ?', [$keyHash])
            ->orderByDesc('id')->first(['entity_id', 'detalle_json']);
        if ($row === null) return null;
        $details = json_decode((string) $row->detalle_json, true);
        if (!is_array($details)) return null;
        return [
            'assignment_id' => (int) ($details['assignment_id'] ?? $row->entity_id),
            'fingerprint' => (string) ($details['payload_fingerprint'] ?? ''),
            'snapshot' => is_array($details['snapshot'] ?? null) ? $details['snapshot'] : null,
            'habitual_batch' => is_array($details['habitual_batch'] ?? null) ? $details['habitual_batch'] : null,
            'habitual_role_batch' => is_array($details['habitual_role_batch'] ?? null) ? $details['habitual_role_batch'] : null,
            'temporary_range' => is_array($details['temporary_range'] ?? null) ? $details['temporary_range'] : null,
        ];
    }

    private function auditCount(int $actorId, string $keyHash, string $fingerprint): int
    {
        $query = Capsule::table('op_rh_v2_turnos_audit_log')->where('entity_type', 'ASSIGNMENT')
            ->where('id_usuario_actor', $actorId);
        $keyExpr = Capsule::connection()->getDriverName() === 'mysql'
            ? "JSON_UNQUOTE(JSON_EXTRACT(detalle_json, '$.idempotency_key_hash'))"
            : "JSON_EXTRACT(detalle_json, '$.idempotency_key_hash')";
        $fingerprintExpr = Capsule::connection()->getDriverName() === 'mysql'
            ? "JSON_UNQUOTE(JSON_EXTRACT(detalle_json, '$.payload_fingerprint'))"
            : "JSON_EXTRACT(detalle_json, '$.payload_fingerprint')";
        return (int) $query->whereRaw($keyExpr . ' = ?', [$keyHash])
            ->whereRaw($fingerprintExpr . ' = ?', [$fingerprint])
            ->count();
    }

    private function readAssignment(int $id, int $workplaceId, int $workerId, bool $includeReason = false): ?array
    {
        $row = Capsule::table('op_rh_v2_turnos_asignaciones')->where('id', $id)->where('id_estacion', $workplaceId)
            ->where('id_personal', $workerId)->first([
                'id', 'id_personal', 'id_estacion', 'id_plantilla', 'tipo_asignacion', 'dia_semana',
                'valido_desde', 'valido_hasta', 'es_activo', 'creado_por_usuario_id', 'actualizado_por_usuario_id', 'motivo',
            ]);
        if ($row === null) return null;
        $assignment = [
            'id' => (int) $row->id, 'id_personal' => (int) $row->id_personal, 'id_estacion' => (int) $row->id_estacion,
            'id_plantilla' => $row->id_plantilla === null ? null : (int) $row->id_plantilla,
            'tipo_asignacion' => (string) $row->tipo_asignacion, 'dia_semana' => (string) $row->dia_semana,
            'valido_desde' => (string) $row->valido_desde, 'valido_hasta' => $row->valido_hasta === null ? null : (string) $row->valido_hasta,
            'es_activo' => (int) $row->es_activo,
        ];
        if ($includeReason) $assignment['motivo'] = $row->motivo === null ? null : (string) $row->motivo;
        return $assignment;
    }

    /** @return array<string,mixed>|null One active HABITUAL row for this date, or null on ambiguity. */
    private function readEffectiveHabitualAssignment($connection, int $workerId, int $workplaceId, string $weekday, string $date): ?array
    {
        $rows = $connection->table('op_rh_v2_turnos_asignaciones')->where('id_personal', $workerId)
            ->where('id_estacion', $workplaceId)->where('tipo_asignacion', 'HABITUAL')->where('dia_semana', $weekday)
            ->where('valido_desde', '<=', $date)
            ->where(static function ($query) use ($date): void {
                $query->whereNull('valido_hasta')->orWhere('valido_hasta', '>', $date);
            })
            ->orderBy('valido_desde')->orderBy('id')->get(['id', 'es_activo']);
        if ($rows->count() !== 1 || (int) $rows[0]->es_activo !== 1) return null;
        return $this->readAssignment((int) $rows[0]->id, $workplaceId, $workerId);
    }

    /** Read every persisted field written by a rotation row for exact readback. */
    private function readRotationAssignment(int $id, int $workplaceId, int $workerId): ?array
    {
        $row = Capsule::table('op_rh_v2_turnos_asignaciones')->where('id', $id)->where('id_estacion', $workplaceId)
            ->where('id_personal', $workerId)->first([
                'id', 'id_personal', 'id_estacion', 'id_plantilla', 'tipo_asignacion', 'dia_semana',
                'valido_desde', 'valido_hasta', 'es_activo', 'creado_por_usuario_id', 'actualizado_por_usuario_id',
                'motivo', 'id_cobertura_version', 'creado_at', 'registrado_at_utc',
            ]);
        return $row === null ? null : [
            'id' => (int) $row->id,
            'id_personal' => (int) $row->id_personal,
            'id_estacion' => (int) $row->id_estacion,
            'id_plantilla' => $row->id_plantilla === null ? null : (int) $row->id_plantilla,
            'tipo_asignacion' => (string) $row->tipo_asignacion,
            'dia_semana' => (string) $row->dia_semana,
            'valido_desde' => (string) $row->valido_desde,
            'valido_hasta' => $row->valido_hasta === null ? null : (string) $row->valido_hasta,
            'es_activo' => (int) $row->es_activo,
            'creado_por_usuario_id' => $row->creado_por_usuario_id === null ? null : (int) $row->creado_por_usuario_id,
            'actualizado_por_usuario_id' => $row->actualizado_por_usuario_id === null ? null : (int) $row->actualizado_por_usuario_id,
            'motivo' => $row->motivo === null ? null : (string) $row->motivo,
            'id_cobertura_version' => $row->id_cobertura_version === null ? null : (int) $row->id_cobertura_version,
            'creado_at' => (string) $row->creado_at,
            'registrado_at_utc' => (string) $row->registrado_at_utc,
        ];
    }

    private function templateVersion($connection, int $templateId): ?array
    {
        $row = $connection->table('op_rh_v2_turnos_plantillas')->where('id', $templateId)->first(['version']);
        return $row === null ? null : ['version' => (int) $row->version];
    }

    private function acquireLock($connection, string $name): bool
    {
        if ($this->testLock !== null) return (bool) ($this->testLock)($name);
        if ($connection->getDriverName() !== 'mysql') return false;
        $row = $connection->selectOne('SELECT GET_LOCK(?, 8) AS acquired', [$name]);
        return (int) ($row->acquired ?? 0) === 1;
    }

    private function releaseLock($connection, string $name): void
    {
        if ($this->testLock !== null) return;
        if ($connection->getDriverName() === 'mysql') $connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$name]);
    }

    private static function operationalWritesAllowed(): bool
    {
        return !ChecadorDailyReadService::demoModeEnabled();
    }

    private static function earliestDate(?string $a, ?string $b): ?string
    {
        if ($a === null || $a === '') return $b;
        if ($b === null || $b === '') return $a;
        return min($a, $b);
    }

    private static function isDate(string $value): bool
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        return $date !== false && $date->format('Y-m-d') === $value;
    }

    private static function validTime(string $value): bool
    {
        return preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9](?::[0-5][0-9])?\z/', $value) === 1;
    }

    private static function validKey(string $key): bool
    {
        return strlen($key) >= 16 && strlen($key) <= 128 && preg_match('/\A[A-Za-z0-9._:-]+\z/', $key) === 1;
    }

    private static function utcExpression($connection): mixed
    {
        return $connection->getDriverName() === 'mysql'
            ? Capsule::raw('UTC_TIMESTAMP()')
            : gmdate('Y-m-d H:i:s');
    }

    private static function failure(string $kind, int $status): array
    {
        return ['ok' => false, 'error' => $kind, 'status' => $status];
    }
}
