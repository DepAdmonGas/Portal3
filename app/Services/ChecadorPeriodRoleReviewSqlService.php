<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Logger;
use App\Models\Usuario;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Capsule\Manager as Capsule;
use Throwable;

/**
 * Administrative review evidence for one complete weekly or fortnightly role.
 * The snapshot contains only server-resolved habitual assignment facts.
 */
final class ChecadorPeriodRoleReviewSqlService
{
    public const ACTIVATION_DATE_LOCAL = '2026-12-10';
    private const TABLE = 'op_rh_v2_turnos_confirmaciones_periodo';
    private const M03_ASSIGNMENT_LOCK = 'checador_m03_assignment_writer';

    /** @var callable(Usuario,int,string):bool|null */
    private $authorize;
    /** @var callable(Usuario,int,array):array|null Test seam; production rebuilds from M03 and canonical roster SQL. */
    private $snapshotProvider;
    /** @var callable(int,int,int):?array */
    private $periodResolver;
    /** @var callable():DateTimeImmutable */
    private $clock;
    private int $lockTimeoutSeconds;

    public function __construct(
        ?callable $authorize = null,
        ?callable $snapshotProvider = null,
        ?callable $periodResolver = null,
        ?callable $clock = null,
        int $lockTimeoutSeconds = 8
    ) {
        $this->authorize = $authorize;
        $this->snapshotProvider = $snapshotProvider;
        $this->periodResolver = $periodResolver ?? static fn(int $localityId, int $year, int $number): ?array =>
            ChecadorPayrollPeriodService::byNumber($localityId, $year, $number);
        $this->clock = $clock ?? static fn(): DateTimeImmutable =>
            new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $this->lockTimeoutSeconds = max(0, min(30, $lockTimeoutSeconds));
    }

    /**
     * Build a stable SHA-256 snapshot from already server-resolved M03 matrices.
     * The caller must provide every Monday group in the selected payroll period.
     *
     * @param array<string,mixed> $period
     * @param array<string,array<string,mixed>> $weeks
     * @return array<string,mixed>
     */
    public static function snapshotFromWeeks(array $period, array $weeks): array
    {
        $context = self::periodContext($period);
        $dates = self::periodDates($period);
        if ($context === null || $dates === []) return self::failure('invalid_period', 422);

        $datesByMonday = [];
        foreach ($dates as $date) {
            $monday = ChecadorWeeklyScheduleService::monday($date);
            if ($monday === null) return self::failure('invalid_period', 422);
            $datesByMonday[$monday][] = $date;
        }
        $entries = [];
        $counts = ['scheduled' => 0, 'rest' => 0, 'unassigned' => 0];
        foreach ($datesByMonday as $monday => $periodWeekDates) {
            $week = $weeks[$monday] ?? null;
            if (!is_array($week) || ($week['roster_status'] ?? '') !== 'ready'
                || (string) ($week['monday'] ?? $monday) !== $monday
                || !is_array($week['workers'] ?? null)) {
                return self::failure('membership_unverified', 422);
            }
            $seenWorkers = [];
            foreach ($week['workers'] as $worker) {
                if (!is_array($worker)) return self::failure('snapshot_unavailable', 502);
                $workerId = (int) ($worker['worker_id'] ?? 0);
                $verifiedDates = $worker['verified_dates'] ?? null;
                $versionedDates = $worker['versioned_verified_dates'] ?? null;
                if ($workerId < 1 || isset($seenWorkers[$workerId])
                    || !is_array($verifiedDates) || !is_array($versionedDates)) {
                    return self::failure('membership_unverified', 422);
                }
                $seenWorkers[$workerId] = true;
                $verified = array_fill_keys(array_filter($verifiedDates, 'is_string'), true);
                $versioned = array_fill_keys(array_filter($versionedDates, 'is_string'), true);
                foreach ($versioned as $date => $_) {
                    if (!isset($verified[$date])) return self::failure('membership_unverified', 422);
                }
                foreach ($periodWeekDates as $date) {
                    $isVerified = isset($verified[$date]);
                    $isVersioned = isset($versioned[$date]);
                    if ($isVerified && !$isVersioned) return self::failure('membership_unverified', 422);
                    if (!$isVersioned) continue;

                    $cell = $worker['cells'][$date] ?? null;
                    if (!is_array($cell)) return self::failure('schedule_unavailable', 502);
                    $status = (string) ($cell['status'] ?? '');
                    if (!in_array($status, ['assigned', 'rest', 'unassigned'], true)) {
                        return self::failure('schedule_unavailable', 502);
                    }
                    $assignment = is_array($cell['assignment'] ?? null) ? $cell['assignment'] : null;
                    $template = is_array($cell['template'] ?? null) ? $cell['template'] : null;
                    if ($status === 'unassigned') {
                        if ($assignment !== null || $template !== null) return self::failure('schedule_unavailable', 502);
                        $counts['unassigned']++;
                        $entries[] = ['worker_id' => $workerId, 'date' => $date, 'status' => 'UNASSIGNED',
                            'assignment' => null, 'template' => null];
                        continue;
                    }

                    if ($assignment === null
                        || strtoupper((string) ($assignment['tipo_asignacion'] ?? 'HABITUAL')) !== 'HABITUAL'
                        || (int) ($assignment['id_personal'] ?? 0) !== $workerId
                        || (int) ($assignment['id_estacion'] ?? 0) !== (int) $context['locality_id']
                        || !in_array(strtoupper((string) ($cell['assignment_type'] ?? 'HABITUAL')), ['HABITUAL'], true)) {
                        return self::failure('schedule_unavailable', 502);
                    }
                    $assignmentId = (int) ($assignment['id'] ?? 0);
                    $templateId = $assignment['id_plantilla'] === null ? null : (int) $assignment['id_plantilla'];
                    if ($assignmentId < 1 || ($status === 'rest' && $templateId !== null)
                        || ($status === 'assigned' && ($templateId === null || $template === null
                            || (int) ($template['id'] ?? 0) !== $templateId))) {
                        return self::failure('schedule_unavailable', 502);
                    }

                    $segments = [];
                    foreach (is_array($template['segmentos'] ?? null) ? $template['segmentos'] : [] as $segment) {
                        if (!is_array($segment)) return self::failure('schedule_unavailable', 502);
                        $segments[] = [
                            'ordinal' => (int) ($segment['ordinal'] ?? 0),
                            'type' => (string) ($segment['tipo_segmento'] ?? ''),
                            'start' => (string) ($segment['hora_inicio_local'] ?? ''),
                            'end' => (string) ($segment['hora_fin_local'] ?? ''),
                            'start_offset' => (int) ($segment['dia_offset_inicio'] ?? 0),
                            'end_offset' => (int) ($segment['dia_offset_fin'] ?? 0),
                        ];
                    }
                    if ($status === 'assigned' && ($segments === [] || (int) ($template['version'] ?? 0) < 1)) {
                        return self::failure('schedule_unavailable', 502);
                    }
                    $segments = self::sortSegments($segments);
                    $assignmentSnapshot = [
                        'id' => $assignmentId,
                        'template_id' => $templateId,
                        'type' => 'HABITUAL',
                        'weekday' => strtoupper((string) ($assignment['dia_semana'] ?? '')),
                        'valid_from' => (string) ($assignment['valido_desde'] ?? ''),
                        'valid_to' => $assignment['valido_hasta'] === null ? null : (string) $assignment['valido_hasta'],
                        'active' => (int) ($assignment['es_activo'] ?? 0),
                        'coverage_version_id' => $assignment['id_cobertura_version'] === null
                            ? null : (int) $assignment['id_cobertura_version'],
                    ];
                    $templateSnapshot = $templateId === null ? null : [
                        'id' => $templateId,
                        'version' => (int) ($template['version'] ?? 0),
                        'type' => (string) ($template['tipo_turno'] ?? ''),
                        'scope' => (string) ($template['scope'] ?? ''),
                        'station_id' => $template['id_estacion'] === null ? null : (int) $template['id_estacion'],
                        'active' => (int) ($template['es_activo'] ?? 0),
                        'segments' => $segments,
                    ];
                    if ($status === 'assigned') $counts['scheduled']++;
                    else $counts['rest']++;
                    $entries[] = [
                        'worker_id' => $workerId, 'date' => $date,
                        'status' => $status === 'rest' ? 'REST' : 'ASSIGNED',
                        'assignment' => $assignmentSnapshot, 'template' => $templateSnapshot,
                    ];
                }
            }
        }

        usort($entries, static fn(array $left, array $right): int =>
            [$left['date'], $left['worker_id']] <=> [$right['date'], $right['worker_id']]);
        $document = [
            'schema_version' => 1,
            'period' => $context,
            'entries' => $entries,
        ];
        try {
            $json = json_encode($document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return self::failure('snapshot_unavailable', 502);
        }
        return [
            'ok' => true, 'snapshot_json' => $json, 'snapshot_sha256' => hash('sha256', $json),
            'counts' => $counts, 'entry_count' => count($entries),
        ];
    }

    /** Read status/history using a server-built schedule matrix; no write occurs. */
    public function summaryFromWeeks(
        Usuario $user,
        int $localityId,
        array $period,
        array $weeks,
        string $timezone
    ): array {
        $actor = $this->activeActor($user, [6, 13]);
        if ($actor === null || !$this->accessAllowed($user, $localityId, 'read')) {
            return self::unavailable('permission_denied');
        }
        $context = self::periodContext($period);
        if ($context === null || (int) $context['locality_id'] !== $localityId
            || !ChecadorOperationalPeriod::isIanaTimezone($timezone)) {
            return self::unavailable('period_unavailable');
        }
        try {
            $snapshot = self::snapshotFromWeeks($period, $weeks);
            $query = Capsule::table(self::TABLE . ' AS c')
                ->where('c.localidad_id', $localityId)
                ->where('c.periodicidad', $context['cadence'])
                ->where('c.periodo_anio', $context['year'])
                ->where('c.periodo_numero', $context['number'])
                ->where('c.fecha_inicio', $context['start_date'])
                ->where('c.fecha_fin', $context['end_date']);
            $latest = (clone $query)->leftJoin('tb_usuarios AS u', 'u.id', '=', 'c.responsable_usuario_id')
                ->orderByDesc('c.revision_no')->first([
                    'c.id', 'c.revision_no', 'c.snapshot_json', 'c.snapshot_sha256',
                    'c.confirmada_en_utc', 'u.nombre AS actor_name',
                ]);
            $historyRows = (clone $query)->leftJoin('tb_usuarios AS u', 'u.id', '=', 'c.responsable_usuario_id')
                ->orderByDesc('c.revision_no')->limit(10)->get([
                    'c.revision_no', 'c.confirmada_en_utc', 'u.nombre AS actor_name',
                ]);
        } catch (Throwable $exception) {
            Logger::warning('Checador ROL-05 confirmation status unavailable', [
                'operation' => 'rol05_review_status', 'locality_id' => $localityId,
                'exception' => get_class($exception),
            ]);
            return self::unavailable('storage_unavailable');
        }

        $now = ($this->clock)();
        $deadline = self::deadlineDetails($period, $timezone, $now);
        if ($deadline === null) return self::unavailable('period_unavailable');
        $snapshotReady = ($snapshot['ok'] ?? false) === true;
        $latestValid = $latest !== null
            && self::storedSnapshotIsValid($latest)
            && $snapshotReady
            && hash_equals((string) $latest->snapshot_sha256, (string) $snapshot['snapshot_sha256']);
        $requiresNewReview = $latest !== null && !$latestValid;
        $overdue = !$latestValid && ($deadline['eligible'] ?? false) === true && ($deadline['overdue'] ?? false) === true;
        $status = $latestValid ? 'confirmed'
            : ($overdue ? 'overdue' : ($requiresNewReview ? 'requires_new_review' : 'pending_review'));
        $history = [];
        foreach ($historyRows as $row) {
            $history[] = [
                'revision' => (int) $row->revision_no,
                'actor_name' => trim((string) ($row->actor_name ?? '')) ?: 'Responsable registrado',
                'confirmed_at' => self::localTimestamp((string) $row->confirmada_en_utc, $timezone),
            ];
        }
        $isManager = (int) ($actor->id_puesto ?? 0) === 6;
        $canConfirm = $isManager && $snapshotReady && $this->accessAllowed($user, $localityId, 'review');
        return [
            'available' => true, 'status' => $status, 'requires_new_review' => $requiresNewReview,
            'snapshot_ready' => $snapshotReady, 'snapshot_error' => $snapshotReady ? null : (string) ($snapshot['error'] ?? 'snapshot_unavailable'),
            'counts' => $snapshot['counts'] ?? null,
            'deadline_text' => $deadline['deadline_text'],
            'reminder_start_text' => $deadline['reminder_start_text'],
            'activation_date' => self::ACTIVATION_DATE_LOCAL,
            'reminder_eligible' => $deadline['eligible'],
            'reminder_visible' => $isManager && $deadline['eligible'] && $deadline['reminder_started'] && !$latestValid,
            'overdue' => $overdue,
            'can_confirm' => $canConfirm,
            'latest' => $latest === null ? null : [
                'revision' => (int) $latest->revision_no,
                'actor_name' => trim((string) ($latest->actor_name ?? '')) ?: 'Responsable registrado',
                'confirmed_at' => self::localTimestamp((string) $latest->confirmada_en_utc, $timezone),
            ],
            'history' => $history,
        ];
    }

    /**
     * Persist one immutable review revision. Input contains only context and an
     * idempotency key; the snapshot is always rebuilt from SQL on the server.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function confirmPeriodReview(Usuario $user, array $input): array
    {
        $allowedKeys = ['workplace_id', 'period_year', 'period_number', 'period_start', 'period_end', 'cadence', 'idempotency_key'];
        if (array_diff(array_keys($input), $allowedKeys) !== []) return self::failure('invalid_request', 422);
        $localityId = self::positiveInteger($input['workplace_id'] ?? null);
        $year = self::positiveInteger($input['period_year'] ?? null);
        $number = self::positiveInteger($input['period_number'] ?? null);
        $start = is_string($input['period_start'] ?? null) ? trim($input['period_start']) : '';
        $end = is_string($input['period_end'] ?? null) ? trim($input['period_end']) : '';
        $cadence = is_string($input['cadence'] ?? null) ? strtoupper(trim($input['cadence'])) : '';
        $key = is_string($input['idempotency_key'] ?? null) ? trim($input['idempotency_key']) : '';
        if ($localityId === null || $year === null || $number === null
            || !self::isDate($start) || !self::isDate($end) || $end < $start
            || !in_array($cadence, ['SEMANAL', 'QUINCENAL'], true)
            || !preg_match('/^[A-Za-z0-9._:-]{20,128}$/D', $key)) {
            return self::failure('invalid_request', 422);
        }
        if ($this->activeActor($user, [6]) === null || !$this->accessAllowed($user, $localityId, 'review')) {
            return self::failure('permission_denied', 403);
        }
        if (ChecadorDailyReadService::demoModeEnabled()) return self::failure('demo_mode', 403);

        $context = [
            'locality_id' => $localityId, 'cadence' => $cadence, 'year' => $year,
            'number' => $number, 'start_date' => $start, 'end_date' => $end,
        ];
        $fingerprint = hash('sha256', self::canonicalJson($context));
        $keyHash = hash('sha256', $key);
        $connection = Capsule::connection();
        $lockAcquired = false;
        try {
            if ($connection->getDriverName() !== 'mysql') return self::failure('database_unavailable', 503);
            $lock = $connection->selectOne('SELECT GET_LOCK(?, ?) AS acquired', [
                self::M03_ASSIGNMENT_LOCK, $this->lockTimeoutSeconds,
            ]);
            $lockAcquired = (int) ($lock->acquired ?? 0) === 1;
            if (!$lockAcquired) return self::failure('concurrent_write_busy', 409);

            return $connection->transaction(function () use (
                $connection, $user, $localityId, $year, $number, $start, $end, $cadence,
                $context, $fingerprint, $keyHash
            ): array {
                if ($this->activeActor($user, [6]) === null || !$this->accessAllowed($user, $localityId, 'review')) {
                    throw new \RuntimeException('permission_denied');
                }
                $existing = $connection->table(self::TABLE)
                    ->where('responsable_usuario_id', (int) $user->id)
                    ->where('idempotency_key_sha256', $keyHash)->first();
                if ($existing !== null) {
                    if (!hash_equals((string) $existing->payload_fingerprint, $fingerprint)
                        || !$this->storedRowMatchesContext($existing, $context)) {
                        throw new \RuntimeException('idempotency_conflict');
                    }
                    if (!self::storedSnapshotIsValid($existing)) throw new \RuntimeException('readback_mismatch');
                    return self::successFromRow($existing, true, false);
                }

                $period = ($this->periodResolver)($localityId, $year, $number);
                $resolvedContext = is_array($period) ? self::periodContext($period) : null;
                if ($resolvedContext === null || $resolvedContext !== $context) {
                    throw new \RuntimeException('invalid_period');
                }
                $snapshot = $this->snapshotProvider !== null
                    ? ($this->snapshotProvider)($user, $localityId, $period)
                    : $this->snapshotFromDatabase($user, $localityId, $period);
                if (($snapshot['ok'] ?? false) !== true
                    || !is_string($snapshot['snapshot_json'] ?? null)
                    || !is_string($snapshot['snapshot_sha256'] ?? null)
                    || !self::snapshotMatchesContext($snapshot, $context)) {
                    throw new \RuntimeException((string) ($snapshot['error'] ?? 'snapshot_unavailable'));
                }

                $latest = $connection->table(self::TABLE)
                    ->where('localidad_id', $localityId)->where('periodicidad', $cadence)
                    ->where('periodo_anio', $year)->where('periodo_numero', $number)
                    ->where('fecha_inicio', $start)->where('fecha_fin', $end)
                    ->orderByDesc('revision_no')->lockForUpdate()->first();
                if ($latest !== null && !self::storedSnapshotIsValid($latest)) {
                    throw new \RuntimeException('readback_mismatch');
                }
                if ($latest !== null && hash_equals((string) $latest->snapshot_sha256, (string) $snapshot['snapshot_sha256'])) {
                    return self::successFromRow($latest, false, true);
                }
                $revision = $latest === null ? 1 : ((int) $latest->revision_no + 1);
                $previousId = $latest === null ? null : (int) $latest->id;
                $id = (int) $connection->table(self::TABLE)->insertGetId([
                    'localidad_id' => $localityId,
                    'periodicidad' => $cadence,
                    'periodo_anio' => $year,
                    'periodo_numero' => $number,
                    'fecha_inicio' => $start,
                    'fecha_fin' => $end,
                    'revision_no' => $revision,
                    'confirmacion_anterior_id' => $previousId,
                    'responsable_usuario_id' => (int) $user->id,
                    'confirmada_en_utc' => Capsule::raw('UTC_TIMESTAMP(6)'),
                    'snapshot_json' => (string) $snapshot['snapshot_json'],
                    'snapshot_sha256' => (string) $snapshot['snapshot_sha256'],
                    'idempotency_key_sha256' => $keyHash,
                    'payload_fingerprint' => $fingerprint,
                ]);
                $readback = $connection->table(self::TABLE)->where('id', $id)->first();
                if ($readback === null || !$this->storedRowMatchesContext($readback, $context)
                    || (int) $readback->revision_no !== $revision
                    || (int) $readback->responsable_usuario_id !== (int) $user->id
                    || !hash_equals((string) $readback->snapshot_sha256, (string) $snapshot['snapshot_sha256'])
                    || !hash_equals((string) $readback->payload_fingerprint, $fingerprint)
                    || !self::storedSnapshotIsValid($readback)
                    || trim((string) $readback->confirmada_en_utc) === '') {
                    throw new \RuntimeException('readback_mismatch');
                }
                return self::successFromRow($readback, false, false);
            });
        } catch (Throwable $exception) {
            $message = $exception->getMessage();
            $known = [
                'permission_denied', 'idempotency_conflict', 'invalid_period', 'membership_unverified',
                'schedule_unavailable', 'snapshot_unavailable', 'readback_mismatch', 'roster_unavailable',
            ];
            $code = in_array($message, $known, true) ? $message : 'database_write_failed';
            Logger::warning('Checador ROL-05 confirmation failed', [
                'operation' => 'rol05_period_review_confirm', 'locality_id' => $localityId,
                'exception' => get_class($exception), 'error_code' => $code,
            ]);
            $status = match ($code) {
                'permission_denied' => 403,
                'idempotency_conflict', 'readback_mismatch' => 409,
                'database_write_failed', 'snapshot_unavailable', 'schedule_unavailable', 'roster_unavailable' => 503,
                default => 422,
            };
            return self::failure($code, $status);
        } finally {
            if ($lockAcquired) {
                try { $connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [self::M03_ASSIGNMENT_LOCK]); }
                catch (Throwable) { /* connection cleanup will release the session lock */ }
            }
        }
    }

    /** @return array<string,mixed> */
    private function snapshotFromDatabase(Usuario $user, int $localityId, array $period): array
    {
        if (ChecadorDailyReadService::demoModeEnabled()) return self::failure('demo_mode', 403);
        $dates = self::periodDates($period);
        if ($dates === []) return self::failure('invalid_period', 422);
        $reader = new ChecadorWeeklyScheduleSqlReadService();
        $rosterService = new ChecadorAttendanceRosterService();
        $groups = [];
        foreach ($dates as $date) {
            $monday = ChecadorWeeklyScheduleService::monday($date);
            if ($monday === null) return self::failure('invalid_period', 422);
            $groups[$monday][] = $date;
        }
        $weeks = [];
        foreach ($groups as $monday => $weekDates) {
            $timezone = $reader->timezoneForDate($localityId, $weekDates[0]) ?? '';
            if (!ChecadorOperationalPeriod::isIanaTimezone($timezone)) {
                return self::failure('snapshot_unavailable', 502);
            }
            $roster = $rosterService->workersForScheduleWeek($localityId, $monday, $timezone, false);
            if (($roster['status'] ?? '') !== 'ready' || !is_array($roster['workers'] ?? null)) {
                return self::failure('membership_unverified', 422);
            }
            $workers = $roster['workers'];
            $read = $reader->readWeek($user, $localityId, $monday, $workers);
            if (($read['ok'] ?? false) !== true) {
                $kind = (string) ($read['error']['kind'] ?? '');
                return self::failure($kind === 'permission_denied' ? 'permission_denied' : 'schedule_unavailable', 502);
            }
            $matrix = ChecadorWeeklyScheduleService::matrix(
                $workers,
                $read['data']['assignments_by_worker'] ?? [],
                $read['data']['templates_by_id'] ?? [],
                $monday
            );
            $weeks[$monday] = [
                'monday' => $monday,
                'roster_status' => (string) $roster['status'],
                'workers' => $matrix['habitual_workers'] ?? [],
            ];
        }
        return self::snapshotFromWeeks($period, $weeks);
    }

    /** @return array<string,mixed>|null */
    private static function periodContext(array $period): ?array
    {
        $localityId = self::positiveInteger($period['locality_id'] ?? null);
        $year = self::positiveInteger($period['year'] ?? null);
        $number = self::positiveInteger($period['number'] ?? null);
        $type = (string) ($period['type'] ?? '');
        $cadence = $type === 'week' ? 'SEMANAL' : ($type === 'fortnight' ? 'QUINCENAL' : '');
        $start = (string) ($period['start_date'] ?? '');
        $end = (string) ($period['end_date'] ?? '');
        if ($localityId === null || $year === null || $number === null || $cadence === ''
            || !self::isDate($start) || !self::isDate($end) || $end < $start) return null;
        return [
            'locality_id' => $localityId, 'cadence' => $cadence, 'year' => $year,
            'number' => $number, 'start_date' => $start, 'end_date' => $end,
        ];
    }

    /** @return list<string> */
    private static function periodDates(array $period): array
    {
        if (is_array($period['dates'] ?? null)) {
            $dates = array_map(static fn(array $entry): string => (string) ($entry['date'] ?? ''), array_filter($period['dates'], 'is_array'));
            if ($dates !== [] && count(array_unique($dates)) === count($dates)
                && self::isDate($dates[0]) && self::isDate($dates[count($dates) - 1])
                && $dates[0] === (string) ($period['start_date'] ?? '')
                && $dates[count($dates) - 1] === (string) ($period['end_date'] ?? '')) {
                for ($index = 1; $index < count($dates); $index++) {
                    $expected = (new DateTimeImmutable($dates[$index - 1], new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d');
                    if ($dates[$index] !== $expected) return [];
                }
                return $dates;
            }
            return [];
        }
        $start = self::parseDate((string) ($period['start_date'] ?? ''));
        $end = self::parseDate((string) ($period['end_date'] ?? ''));
        if ($start === null || $end === null || $end < $start) return [];
        $dates = [];
        for ($date = $start; $date <= $end; $date = $date->modify('+1 day')) $dates[] = $date->format('Y-m-d');
        return $dates;
    }

    private function activeActor(Usuario $user, array $allowedPositions): ?Usuario
    {
        $actorId = (int) ($user->id ?? 0);
        $authenticated = Auth::user();
        if ($actorId < 1 || $authenticated === null || (int) (Auth::id() ?? 0) !== $actorId) return null;
        try {
            $row = Usuario::query()->where('id', $actorId)->where('estatus', 0)->first(['id', 'nombre', 'id_puesto']);
            if ($row === null || !in_array((int) $row->id_puesto, $allowedPositions, true)) return null;
            return $row;
        } catch (Throwable) {
            return null;
        }
    }

    private function accessAllowed(Usuario $user, int $localityId, string $operation): bool
    {
        if ($this->authorize !== null) return (bool) ($this->authorize)($user, $localityId, $operation);
        $action = $operation === 'read' ? 'leer' : 'editar';
        return (ChecadorAccessService::authorizeScheduling($localityId, $action)['allowed'] ?? false) === true;
    }

    private static function deadlineDetails(array $period, string $timezone, DateTimeImmutable $nowUtc): ?array
    {
        $context = self::periodContext($period);
        $start = self::parseDate((string) ($period['start_date'] ?? ''));
        if ($context === null || $start === null || !ChecadorOperationalPeriod::isIanaTimezone($timezone)) return null;
        try {
            $zone = new DateTimeZone($timezone);
            $startLocal = new DateTimeImmutable((string) $period['start_date'] . ' 00:00:00', $zone);
            $reminderStart = $startLocal->modify('-3 days');
            $deadline = $startLocal->modify('-1 day')->setTime(18, 0);
            $activation = new DateTimeImmutable(self::ACTIVATION_DATE_LOCAL . ' 00:00:00', $zone);
            $nowLocal = $nowUtc->setTimezone($zone);
            $eligible = $reminderStart >= $activation;
            return [
                'eligible' => $eligible,
                'reminder_started' => $eligible && $nowLocal >= $reminderStart,
                'overdue' => $eligible && $nowLocal > $deadline,
                'reminder_start_text' => self::spanishDateTime($reminderStart),
                'deadline_text' => self::spanishDateTime($deadline),
            ];
        } catch (Throwable) {
            return null;
        }
    }

    private static function spanishDateTime(DateTimeImmutable $date): string
    {
        $weekdays = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
        $months = [1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio',
            'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
        return ucfirst($weekdays[(int) $date->format('w')]) . ' ' . $date->format('j') . ' de '
            . $months[(int) $date->format('n')] . ' de ' . $date->format('Y') . ', '
            . $date->format('H:i') . ' h';
    }

    private static function localTimestamp(string $value, string $timezone): string
    {
        try {
            return self::spanishDateTime((new DateTimeImmutable($value, new DateTimeZone('UTC')))
                ->setTimezone(new DateTimeZone($timezone)));
        } catch (Throwable) {
            return 'Fecha no disponible';
        }
    }

    private static function snapshotMatchesContext(array $snapshot, array $context): bool
    {
        $json = (string) ($snapshot['snapshot_json'] ?? '');
        $hash = (string) ($snapshot['snapshot_sha256'] ?? '');
        if ($json === '' || preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1
            || !hash_equals($hash, hash('sha256', $json))) return false;
        try {
            $document = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return false;
        }
        return is_array($document)
            && is_array($document['period'] ?? null)
            && $document['period'] === $context
            && is_array($document['entries'] ?? null);
    }

    private static function storedSnapshotIsValid(object $row): bool
    {
        $json = (string) ($row->snapshot_json ?? '');
        $hash = (string) ($row->snapshot_sha256 ?? '');
        return $json !== '' && preg_match('/^[a-f0-9]{64}$/D', $hash) === 1
            && hash_equals($hash, hash('sha256', $json));
    }

    private function storedRowMatchesContext(object $row, array $context): bool
    {
        return (int) $row->localidad_id === (int) $context['locality_id']
            && (string) $row->periodicidad === (string) $context['cadence']
            && (int) $row->periodo_anio === (int) $context['year']
            && (int) $row->periodo_numero === (int) $context['number']
            && (string) $row->fecha_inicio === (string) $context['start_date']
            && (string) $row->fecha_fin === (string) $context['end_date'];
    }

    private static function successFromRow(object $row, bool $replayed, bool $alreadyCurrent): array
    {
        return [
            'ok' => true, 'id' => (int) $row->id, 'revision' => (int) $row->revision_no,
            'replayed' => $replayed, 'already_current' => $alreadyCurrent,
            'confirmed_at_utc' => (string) $row->confirmada_en_utc,
        ];
    }

    private static function sortSegments(array $segments): array
    {
        usort($segments, static fn(array $left, array $right): int =>
            [$left['ordinal'], $left['type'], $left['start'], $left['end']] <=> [$right['ordinal'], $right['type'], $right['start'], $right['end']]);
        return $segments;
    }

    private static function canonicalJson(array $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private static function positiveInteger(mixed $value): ?int
    {
        if (is_int($value) && $value > 0) return $value;
        if (!is_string($value) || preg_match('/^[1-9][0-9]{0,8}$/D', $value) !== 1) return null;
        $parsed = filter_var($value, FILTER_VALIDATE_INT);
        return $parsed === false ? null : (int) $parsed;
    }

    private static function isDate(string $value): bool
    {
        return self::parseDate($value) !== null;
    }

    private static function parseDate(string $value): ?DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        return $date instanceof DateTimeImmutable && $date->format('Y-m-d') === $value
            && !array_filter(DateTimeImmutable::getLastErrors() ?: []) ? $date : null;
    }

    private static function unavailable(string $reason): array
    {
        return [
            'available' => false, 'status' => 'unavailable', 'reason' => $reason,
            'can_confirm' => false, 'reminder_visible' => false,
        ];
    }

    private static function failure(string $code, int $status): array
    {
        return ['ok' => false, 'error' => $code, 'status' => $status];
    }
}
