<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Models\Usuario;
use Illuminate\Database\Capsule\Manager as Capsule;
use Throwable;

final class DirectTemporaryPinIssuanceDenied extends \RuntimeException
{
    public function __construct(public readonly string $kind)
    {
        parent::__construct($kind);
    }
}

/** M08: SQL read and prepared administrative writer. Device operations remain with API. */
final class ChecadorTemporaryAccessSqlService
{
    /** Encode the V1.1 device-scoped PIN lookup exactly as the API validator does. */
    private static function directPinLookupDigest(string $key, int $deviceId, int $stationId, string $pin): string
    {
        if (strlen($key) !== 32 || $deviceId < 1 || $stationId < 1 || preg_match('/\A[0-9]{6}\z/D', $pin) !== 1) {
            throw new \InvalidArgumentException('invalid_pin_lookup_context');
        }
        return hash_hmac('sha256', json_encode(['TEMPORARY_ACCESS_PIN_LOOKUP_V1', $deviceId, $stationId, $pin], JSON_THROW_ON_ERROR), $key, true);
    }

    /**
     * Select the effective coverage revision while holding the worker lock.
     * This is only one part of PIN eligibility: callers must also validate
     * membership, schedule, physical mapping, identity and actor permission.
     *
     * @return array{status:string,coverage?:array<string,mixed>}
     */
    private static function selectEffectiveCoverageRevision($db, int $workerId, string $localDate): array
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $localDate, new \DateTimeZone('UTC'));
        if ($db->transactionLevel() < 1 || $workerId < 1 || $date === false || $date->format('Y-m-d') !== $localDate) {
            return ['status' => 'unknown'];
        }
        $worker = $db->table('op_rh_personal')->where('id', $workerId)->lockForUpdate()->first(['id', 'estado']);
        if (!$worker || (int) $worker->estado !== 1) return ['status' => 'unknown'];

        $latest = $db->table('op_rh_v2_worker_workplace_coverage_versions')
            ->selectRaw('coverage_uuid, MAX(id) AS id')->groupBy('coverage_uuid');
        $rows = $db->table('op_rh_v2_worker_workplace_coverage_versions as current')
            ->joinSub($latest, 'latest', static function ($join): void {
                $join->on('latest.id', '=', 'current.id');
            })
            ->where('current.id_personal', $workerId)
            ->where('current.fecha_desde_local', '<=', $localDate)
            ->where('current.fecha_hasta_local_exclusiva', '>', $localDate)
            ->whereIn('current.status', ['AUTHORIZED', 'CANCELLED'])
            ->orderBy('current.id')->lockForUpdate()->get(['current.*']);
        $effective = [];
        foreach ($rows as $row) {
            if ($row->status === 'AUTHORIZED') {
                $effective[] = (array) $row;
                continue;
            }
            $audit = $db->table('op_rh_v2_turnos_audit_log')
                ->where('entity_type', 'WORKPLACE_COVERAGE')->where('entity_id', $row->id)
                ->where('operacion', 'CANCEL')->orderByDesc('id')->first(['detalle_json']);
            $details = $audit ? json_decode((string) $audit->detalle_json, true) : null;
            $cut = is_array($details) ? ($details['cancel_effective_from_local'] ?? null) : null;
            $cutDate = is_string($cut) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $cut, new \DateTimeZone('UTC')) : false;
            if (!$cutDate || $cutDate->format('Y-m-d') !== $cut || $localDate >= $cut) continue;
            $prior = $db->table('op_rh_v2_worker_workplace_coverage_versions')
                ->where('id', $row->supersedes_id)->lockForUpdate()->first();
            if ($prior && $prior->status === 'AUTHORIZED') $effective[] = (array) $prior;
        }
        if (count($effective) > 1) return ['status' => 'unknown'];
        return $effective === [] ? ['status' => 'none'] : ['status' => 'authorized', 'coverage' => $effective[0]];
    }

    /** Revalidate the authenticated actor, station and device identity under the caller's transaction. */
    private static function lockDirectIdentity($db, Usuario $user, int $locality, int $deviceId, int $workerId): ?array
    {
        if ($db->transactionLevel() < 1 || $deviceId < 1 || $workerId < 1) return null;
        $device = $db->table('op_rh_v2_dispositivos')->where('id', $deviceId)->lockForUpdate()->first(['id', 'id_estacion', 'estado']);
        if (!$device || (int) $device->estado !== 1) return null;
        $stationId = (int) $device->id_estacion;
        $station = $db->table('tb_estaciones')->where('id', $stationId)->lockForUpdate()->first(['id', 'estatus']);
        $worker = $db->table('op_rh_personal')->where('id', $workerId)->lockForUpdate()->first(['id', 'estado']);
        if (!$station || (int) $station->estatus !== 0 || !$worker || (int) $worker->estado !== 1) return null;
        if (!self::allowed($user, $locality, 'leer') || !self::allowed($user, $locality, 'editar')
            || self::directStation($db, $locality) !== $stationId) return null;
        $identities = $db->table('op_rh_v2_dispositivo_identidad_personal')
            ->where('id_dispositivo', $deviceId)->where('id_personal', $workerId)->where('es_activo', 1)
            ->whereRaw('valido_desde <= UTC_TIMESTAMP(6)')
            ->whereRaw('(valido_hasta IS NULL OR valido_hasta > UTC_TIMESTAMP(6))')
            ->lockForUpdate()->get(['referencia_externa_personal']);
        if ($identities->count() !== 1) return null;
        $reference = (string) $identities[0]->referencia_externa_personal;
        if ($reference === '') return null;
        $reverse = $db->table('op_rh_v2_dispositivo_identidad_personal')
            ->where('id_dispositivo', $deviceId)->where('referencia_externa_personal', $reference)->where('es_activo', 1)
            ->whereRaw('valido_desde <= UTC_TIMESTAMP(6)')
            ->whereRaw('(valido_hasta IS NULL OR valido_hasta > UTC_TIMESTAMP(6))')
            ->lockForUpdate()->get(['id_personal']);
        if ($reverse->count() !== 1 || (int) $reverse[0]->id_personal !== $workerId) return null;
        if (!self::allowed($user, $locality, 'leer') || !self::allowed($user, $locality, 'editar')) return null;
        return ['physical_station_id' => $stationId, 'external_reference' => $reference];
    }

    /** Find a single canonical home membership covering the complete local day. */
    private static function resolveDirectHomeMembership($db, int $workerId, string $localDate): ?array
    {
        if ($db->transactionLevel() < 1 || $workerId < 1) return null;
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $localDate, new \DateTimeZone('UTC'));
        if (!$day || $day->format('Y-m-d') !== $localDate) return null;
        $nextDate = $day->modify('+1 day')->format('Y-m-d');
        $workplaces = $db->table('op_rh_personal_localidad_version')
            ->where('worker_id', $workerId)->whereRaw('recorded_at_utc <= UTC_TIMESTAMP(6)')
            ->distinct()->pluck('workplace_id');
        $resolver = new WorkerWorkplaceAssignmentResolver();
        $timezones = new ChecadorWeeklyScheduleSqlReadService();
        $matches = [];
        foreach ($workplaces as $workplace) {
            $workplaceId = (int) $workplace;
            $timezone = $timezones->timezoneForDate($workplaceId, $localDate);
            if ($timezone === null || $timezone !== $timezones->timezoneForDate($workplaceId, $nextDate)) continue;
            $zone = new \DateTimeZone($timezone);
            $start = (new \DateTimeImmutable($localDate . ' 00:00:00', $zone))->setTimezone(new \DateTimeZone('UTC'));
            $end = (new \DateTimeImmutable($nextDate . ' 00:00:00', $zone))->setTimezone(new \DateTimeZone('UTC'));
            $first = $resolver->resolveAssignments($workerId, $start->format('Y-m-d\TH:i:s.u\Z'));
            $last = $resolver->resolveAssignments($workerId, $end->modify('-1 microsecond')->format('Y-m-d\TH:i:s.u\Z'));
            if (($first['status'] ?? '') !== 'RESOLVED_SINGLE' || ($last['status'] ?? '') !== 'RESOLVED_SINGLE'
                || count($first['assignments'] ?? []) !== 1 || count($last['assignments'] ?? []) !== 1) continue;
            $assignment = $first['assignments'][0];
            if ((int) ($assignment['workplace_id'] ?? 0) !== $workplaceId
                || (int) ($assignment['id'] ?? 0) !== (int) ($last['assignments'][0]['id'] ?? 0)
                || (int) ($assignment['id'] ?? 0) < 1) continue;
            $matches[] = ['workplace_id' => $workplaceId, 'membership_id' => (int) $assignment['id']];
        }
        return count($matches) === 1 ? $matches[0] : null;
    }

    /** Resolve the API schedule precedence needed for direct PIN eligibility. */
    private static function resolveDirectSchedule($db, int $workerId, int $workplaceId, string $localDate): array
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $localDate, new \DateTimeZone('UTC'));
        if ($db->transactionLevel() < 1 || $workerId < 1 || $workplaceId < 1 || !$date
            || $date->format('Y-m-d') !== $localDate || $localDate < '2026-01-01') return ['status' => 'UNKNOWN'];
        $days = ['LUNES', 'MARTES', 'MIERCOLES', 'JUEVES', 'VIERNES', 'SABADO', 'DOMINGO'];
        $weekday = $days[(int) $date->format('N') - 1];
        $rows = $db->table('op_rh_v2_turnos_asignaciones')->where('id_personal', $workerId)
            ->where('id_estacion', $workplaceId)->where('dia_semana', $weekday)
            ->where('valido_desde', '<=', $localDate)
            ->where(static function ($query) use ($localDate): void {
                $query->where(static function ($active) use ($localDate): void {
                    $active->where('es_activo', 1)->where(static function ($end) use ($localDate): void {
                        $end->whereNull('valido_hasta')->orWhere('valido_hasta', '>', $localDate);
                    });
                })->orWhere(static function ($closed) use ($localDate): void {
                    $closed->where('es_activo', 0)->whereNotNull('valido_hasta')
                        ->whereColumn('valido_hasta', '>', 'valido_desde')->where('valido_hasta', '>', $localDate);
                });
            })->orderBy('id')->lockForUpdate()->get();
        $temporary = []; $habitual = [];
        foreach ($rows as $row) {
            if (strtoupper((string) ($row->tipo_asignacion ?? 'HABITUAL')) === 'TEMPORAL') $temporary[] = $row;
            else $habitual[] = $row;
        }
        if (count($temporary) > 1 || ($temporary === [] && count($habitual) > 1)) return ['status' => 'UNKNOWN'];
        $assignment = $temporary[0] ?? $habitual[0] ?? null;
        if ($assignment === null) return ['status' => 'UNSCHEDULED'];
        if ($assignment->id_plantilla === null) return ['status' => 'DAY_OFF', 'assignment_id' => (int) $assignment->id];
        $template = $db->table('op_rh_v2_turnos_plantillas')->where('id', $assignment->id_plantilla)->lockForUpdate()->first(['id', 'version']);
        $timezone = (new ChecadorWeeklyScheduleSqlReadService())->timezoneForDate($workplaceId, $localDate);
        if (!$template || $timezone === null) return ['status' => 'UNKNOWN'];
        $db->table('op_rh_v2_turnos_segmentos')->where('id_plantilla', $template->id)->orderBy('ordinal')->lockForUpdate()->get();
        return ['status' => 'SCHEDULED', 'assignment_id' => (int) $assignment->id,
            'template_id' => (int) $template->id, 'template_version' => (int) $template->version];
    }

    /** Check the selected coverage against the matching membership, station and persisted schedule. */
    private static function directCoverageMatches($db, array $coverage, array $home, int $locality, int $station, int $workerId, string $date): bool
    {
        if ((int) ($coverage['id_personal'] ?? 0) !== $workerId
            || (int) ($coverage['id_home_workplace'] ?? 0) !== (int) ($home['workplace_id'] ?? 0)
            || (int) ($coverage['id_home_membership_version'] ?? 0) !== (int) ($home['membership_id'] ?? 0)
            || (int) ($coverage['id_coverage_workplace'] ?? 0) !== $locality
            || (int) ($coverage['id_home_workplace'] ?? 0) === $locality
            || (int) ($coverage['approved_by_usuario_id'] ?? 0) < 1
            || ($coverage['status'] ?? '') !== 'AUTHORIZED') return false;
        $homeStation = self::directStation($db, (int) $home['workplace_id']);
        if (($coverage['id_home_physical_station'] ?? null) !== null && (int) $coverage['id_home_physical_station'] !== $homeStation) return false;
        if (($coverage['id_coverage_physical_station'] ?? null) !== null && (int) $coverage['id_coverage_physical_station'] !== $station) return false;
        $timezone = (new ChecadorWeeklyScheduleSqlReadService())->timezoneForDate($locality, $date);
        if ($timezone === null || $timezone !== (string) ($coverage['timezone_iana'] ?? '')) return false;
        if ($db->table('op_rh_v2_jornadas_programadas')->where('id_personal', $workerId)
            ->where('fecha_jornada_local', $date)->where('id_estacion', '<>', $locality)
            ->where('tipo_jornada', 'SCHEDULED')->exists()) return false;
        $days = ['LUNES', 'MARTES', 'MIERCOLES', 'JUEVES', 'VIERNES', 'SABADO', 'DOMINGO'];
        $schedule = json_decode((string) ($coverage['proposed_schedule_json'] ?? ''), true);
        if (!is_array($schedule) || !array_is_list($schedule) || count($schedule) !== 7) return false;
        $byDay = [];
        foreach ($schedule as $entry) {
            if (!is_array($entry)) return false;
            $day = strtoupper(trim((string) ($entry['dia_semana'] ?? '')));
            $type = strtoupper(trim((string) ($entry['tipo'] ?? '')));
            if (!in_array($day, $days, true) || isset($byDay[$day]) || !in_array($type, ['WORK', 'DAY_OFF'], true)) return false;
            $templateId = $entry['id_plantilla'] ?? null; $version = $entry['version_plantilla'] ?? null;
            if ($type === 'WORK') {
                $templateId = filter_var($templateId, FILTER_VALIDATE_INT); $version = filter_var($version, FILTER_VALIDATE_INT);
                if ($templateId === false || $version === false || $templateId < 1 || $version < 1) return false;
            } elseif ($templateId !== null || $version !== null) return false;
            $byDay[$day] = ['type' => $type, 'template_id' => $templateId, 'version' => $version];
        }
        $weekday = $days[(int) (new \DateTimeImmutable($date, new \DateTimeZone('UTC')))->format('N') - 1];
        $day = $byDay[$weekday] ?? null;
        if (!$day) return false;
        $linked = $db->table('op_rh_v2_turnos_asignaciones as a')
            ->leftJoin('op_rh_v2_turnos_plantillas as p', 'p.id', '=', 'a.id_plantilla')
            ->where('a.id_cobertura_version', (int) $coverage['id'])->where('a.id_personal', $workerId)
            ->where('a.id_estacion', $locality)->where('a.tipo_asignacion', 'TEMPORAL')
            ->where('a.dia_semana', $weekday)->where('a.valido_desde', '<=', $date)
            ->where(static function ($q) use ($date): void { $q->whereNull('a.valido_hasta')->orWhere('a.valido_hasta', '>', $date); })
            ->lockForUpdate()->get(['a.id', 'a.id_plantilla', 'p.version']);
        $matching = $linked->filter(static function ($row) use ($day): bool {
            return $day['type'] === 'DAY_OFF' ? $row->id_plantilla === null
                : (int) $row->id_plantilla === $day['template_id'] && (int) $row->version === $day['version'];
        });
        if ($matching->count() !== 1) return false;
        if ($day['type'] === 'DAY_OFF') return true;
        $resolved = self::resolveDirectSchedule($db, $workerId, $locality, $date);
        return ($resolved['status'] ?? '') === 'SCHEDULED'
            && (int) ($resolved['assignment_id'] ?? 0) === (int) $matching->first()->id;
    }

    /** The caller must start a READ COMMITTED institutional SQL transaction and keep it open through issuance. */
    public function authorizeDirectWorker(Usuario $user, int $locality, int $deviceId, int $workerId): array
    {
        try {
            $db = Capsule::connection('default');
            if ($db->transactionLevel() < 1 || $db->getDriverName() !== 'mysql') return ['ok' => false, 'error' => 'scope_unavailable'];
            $isolation = $db->selectOne('SELECT @@session.tx_isolation AS isolation_level');
            if (strtoupper(str_replace('_', '-', (string) ($isolation->isolation_level ?? ''))) !== 'READ-COMMITTED') {
                return ['ok' => false, 'error' => 'scope_unavailable'];
            }
            $identity = self::lockDirectIdentity($db, $user, $locality, $deviceId, $workerId);
            if ($identity === null) return ['ok' => false, 'error' => 'not_authorized'];
            $clock = $db->selectOne('SELECT UTC_TIMESTAMP(6) AS now_utc');
            $now = new \DateTimeImmutable((string) $clock->now_utc, new \DateTimeZone('UTC'));
            $date = $now->format('Y-m-d');
            $timezoneReader = new ChecadorWeeklyScheduleSqlReadService();
            $stable = false;
            for ($attempt = 0; $attempt < 3; $attempt++) {
                $timezone = $timezoneReader->timezoneForDate($locality, $date);
                if ($timezone === null) break;
                $resolvedDate = $now->setTimezone(new \DateTimeZone($timezone))->format('Y-m-d');
                if ($resolvedDate === $date) { $stable = true; break; }
                $date = $resolvedDate;
            }
            if (!$stable) return ['ok' => false, 'error' => 'scope_unavailable'];
            $home = self::resolveDirectHomeMembership($db, $workerId, $date);
            $coverage = self::selectEffectiveCoverageRevision($db, $workerId, $date);
            if ($home === null || ($coverage['status'] ?? '') === 'unknown') return ['ok' => false, 'error' => 'scope_unavailable'];
            if ($coverage['status'] === 'authorized') {
                if (!self::directCoverageMatches($db, $coverage['coverage'], $home, $locality,
                    (int) $identity['physical_station_id'], $workerId, $date)) return ['ok' => false, 'error' => 'not_authorized'];
            } else {
                if ((int) $home['workplace_id'] !== $locality) return ['ok' => false, 'error' => 'not_authorized'];
                $schedule = self::resolveDirectSchedule($db, $workerId, $locality, $date);
                if (($schedule['status'] ?? 'UNKNOWN') === 'UNKNOWN') return ['ok' => false, 'error' => 'scope_unavailable'];
            }
            if (!self::allowed($user, $locality, 'leer') || !self::allowed($user, $locality, 'editar')) return ['ok' => false, 'error' => 'not_authorized'];
            return ['ok' => true, 'physical_station_id' => $identity['physical_station_id'],
                'external_reference' => $identity['external_reference'], 'local_date' => $date];
        } catch (Throwable) {
            return ['ok' => false, 'error' => 'scope_unavailable'];
        }
    }

    /**
     * Issue one V1.1 MANAGER_DIRECT authorization. The plaintext PIN is returned
     * once to the already-authorized caller and is never persisted or logged.
     * All scope checks, reservation reads, the audit row and readback share one
     * READ COMMITTED transaction on Portal3's normal MariaDB connection.
     */
    public function issueDirectAuthorization(Usuario $user, int $locality, int $deviceId, int $workerId, string $requestUuid, string $reason): array
    {
        $uuidPattern = '/\\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\\z/D';
        $reasons = ['FINGERPRINT_NOT_RECOGNIZED', 'FINGERPRINT_INJURY', 'FINGERPRINT_NOT_ENROLLED', 'OTHER'];
        if ($locality < 1 || $deviceId < 1 || $workerId < 1 || preg_match($uuidPattern, $requestUuid) !== 1
            || !in_array($reason, $reasons, true)) {
            return ['ok' => false, 'error' => ['kind' => 'invalid_payload']];
        }

        $db = Capsule::connection('default');
        if ($db->getDriverName() !== 'mysql' || $db->transactionLevel() !== 0) {
            return ['ok' => false, 'error' => ['kind' => 'issuance_unavailable']];
        }
        $previousIsolation = null;
        $previousIsolationSql = null;
        $isolationChanged = false;
        $started = false;
        try {
            $isolationRow = $db->selectOne('SELECT @@session.tx_isolation AS isolation_level');
            $previousIsolation = strtoupper(str_replace('_', '-', (string) ($isolationRow->isolation_level ?? '')));
            if (!in_array($previousIsolation, ['READ-COMMITTED', 'REPEATABLE-READ', 'SERIALIZABLE', 'READ-UNCOMMITTED'], true)) {
                throw new \RuntimeException('isolation_unavailable');
            }
            $previousIsolationSql = [
                'READ-COMMITTED' => 'READ COMMITTED', 'REPEATABLE-READ' => 'REPEATABLE READ',
                'SERIALIZABLE' => 'SERIALIZABLE', 'READ-UNCOMMITTED' => 'READ UNCOMMITTED',
            ][$previousIsolation];
            if ($previousIsolation !== 'READ-COMMITTED') {
                $db->statement('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
                $isolationChanged = true;
            }
            $db->beginTransaction();
            $started = true;

            // authorizeDirectWorker locks device, station, worker, identity,
            // effective membership/schedule and coverage on this transaction.
            $scope = $this->authorizeDirectWorker($user, $locality, $deviceId, $workerId);
            if (empty($scope['ok'])) {
                throw new DirectTemporaryPinIssuanceDenied(($scope['error'] ?? '') === 'not_authorized' ? 'not_authorized' : 'scope_unavailable');
            }
            $stationId = (int) ($scope['physical_station_id'] ?? 0);
            $externalReference = (string) ($scope['external_reference'] ?? '');
            if ($stationId < 1 || $externalReference === '') throw new DirectTemporaryPinIssuanceDenied('scope_unavailable');

            // UUID is global. An exact retry cannot recover a PIN that was
            // already shown; a divergent retry is a conflict.
            $prior = $db->table('op_rh_v2_solicitudes_acceso_temporal')->where('request_uuid', $requestUuid)
                ->lockForUpdate()->first(['request_origin', 'id_dispositivo', 'id_estacion', 'referencia_externa_personal',
                    'id_personal_resuelto', 'authorized_by_user_id', 'reason']);
            if ($prior) {
                $same = $prior->request_origin === 'MANAGER_DIRECT'
                    && (int) $prior->id_dispositivo === $deviceId && (int) $prior->id_estacion === $stationId
                    && (int) $prior->id_personal_resuelto === $workerId && (int) $prior->authorized_by_user_id === (int) $user->id
                    && hash_equals((string) $prior->referencia_externa_personal, $externalReference)
                    && hash_equals((string) $prior->reason, $reason);
                throw new DirectTemporaryPinIssuanceDenied($same ? 'pin_already_issued_not_retrievable' : 'idempotency_conflict');
            }

            $ring = self::directLookupKeyRing();
            $limits = self::directIssuanceLimits();
            $clock = $db->selectOne('SELECT UTC_TIMESTAMP(6) AS now_utc');
            if (!$clock || !is_string($clock->now_utc ?? null)) throw new \RuntimeException('clock_unavailable');

            // Expire only this device's stale rows, preserving the existing
            // transition semantics and clearing only the now-invalid lookup.
            $db->table('op_rh_v2_solicitudes_acceso_temporal')->where('id_dispositivo', $deviceId)
                ->where(static function ($query): void {
                    $query->where(static function ($pending): void {
                        $pending->where('status', 'PENDING')->whereRaw('request_expires_at_utc <= UTC_TIMESTAMP(6)');
                    })->orWhere(static function ($authorized): void {
                        $authorized->where('status', 'AUTHORIZED')->whereRaw('pin_expires_at_utc <= UTC_TIMESTAMP(6)');
                    });
                })->update(['status' => 'EXPIRED', 'pin_lookup_key_id' => null, 'pin_lookup_hmac' => null]);

            $active = $db->table('op_rh_v2_solicitudes_acceso_temporal')->where('id_dispositivo', $deviceId)
                ->where('status', 'AUTHORIZED')->orderBy('id')->limit(6)->lockForUpdate()
                ->get(['id', 'id_estacion', 'id_personal_resuelto', 'pin_hash', 'pin_lookup_key_id', 'pin_lookup_hmac', 'pin_expires_at_utc']);
            foreach ($active as $row) {
                if ((int) $row->id_personal_resuelto === $workerId) throw new DirectTemporaryPinIssuanceDenied('active_authorization_conflict');
            }
            if ($active->count() >= $limits['active_authorizations']) throw new DirectTemporaryPinIssuanceDenied('capacity_limit');
            $pending = $db->table('op_rh_v2_solicitudes_acceso_temporal')->where('id_dispositivo', $deviceId)
                ->where('id_personal_resuelto', $workerId)->where('status', 'PENDING')
                ->whereRaw('request_expires_at_utc > UTC_TIMESTAMP(6)')->orderBy('id')->lockForUpdate()->first(['id']);
            if ($pending) throw new DirectTemporaryPinIssuanceDenied('active_authorization_conflict');

            $eventCount = (int) $db->table('op_rh_v2_temporary_access_device_rate_events')->where('id_dispositivo', $deviceId)
                ->where('kind', 'PIN_ISSUE')->whereRaw('recorded_at_utc > UTC_TIMESTAMP(6) - INTERVAL 600 SECOND')->count();
            $authorizationCount = (int) $db->table('op_rh_v2_solicitudes_acceso_temporal')->where('id_dispositivo', $deviceId)
                ->whereRaw('authorized_at_utc > UTC_TIMESTAMP(6) - INTERVAL 600 SECOND')->count();
            if (max($eventCount, $authorizationCount) >= $limits['issuances']) throw new DirectTemporaryPinIssuanceDenied('capacity_limit');

            foreach ($active as $row) {
                $hash = (string) ($row->pin_hash ?? '');
                if ($row->pin_expires_at_utc === null || preg_match('/\\A\\$2[aby]\\$(?:0[4-9]|1[0-4])\\$[.\\/A-Za-z0-9]{53}\\z/D', $hash) !== 1
                    || (($row->pin_lookup_key_id === null) !== ($row->pin_lookup_hmac === null))) {
                    throw new DirectTemporaryPinIssuanceDenied('issuance_unavailable');
                }
                if ($row->pin_lookup_key_id !== null && (!isset($ring['keys'][(string) $row->pin_lookup_key_id])
                    || !is_string($row->pin_lookup_hmac) || strlen($row->pin_lookup_hmac) !== 32)) {
                    throw new DirectTemporaryPinIssuanceDenied('issuance_unavailable');
                }
            }

            $pin = null;
            for ($attempt = 0; $attempt < 5; $attempt++) {
                $candidate = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
                $collision = false;
                foreach ($active as $row) {
                    if (password_verify($candidate, (string) $row->pin_hash)) { $collision = true; break; }
                    if ($row->pin_lookup_key_id !== null) {
                        $candidateMac = self::directPinLookupDigest($ring['keys'][(string) $row->pin_lookup_key_id],
                            $deviceId, (int) $row->id_estacion, $candidate);
                        if (hash_equals((string) $row->pin_lookup_hmac, $candidateMac)) { $collision = true; break; }
                    }
                }
                if (!$collision) { $pin = $candidate; break; }
            }
            if ($pin === null) throw new DirectTemporaryPinIssuanceDenied('issuance_unavailable');
            $pinHash = password_hash($pin, PASSWORD_BCRYPT);
            if (!is_string($pinHash)) throw new \RuntimeException('pin_hash_failed');
            $keyId = $ring['active'];
            $lookupMac = self::directPinLookupDigest($ring['keys'][$keyId], $deviceId, $stationId, $pin);

            $db->table('op_rh_v2_temporary_access_device_rate_events')->insert([
                'id_dispositivo' => $deviceId, 'operation_uuid' => $requestUuid, 'kind' => 'PIN_ISSUE',
                'recorded_at_utc' => $clock->now_utc,
            ]);
            $db->table('op_rh_v2_solicitudes_acceso_temporal')->insert([
                'request_uuid' => $requestUuid, 'id_dispositivo' => $deviceId, 'id_estacion' => $stationId,
                'referencia_externa_personal' => $externalReference, 'id_personal_resuelto' => $workerId,
                'reason' => $reason, 'status' => 'AUTHORIZED', 'requested_at_utc' => $db->raw('UTC_TIMESTAMP(6)'),
                'request_expires_at_utc' => $db->raw('UTC_TIMESTAMP(6) + INTERVAL 30 MINUTE'),
                'authorized_by_user_id' => (int) $user->id, 'authorized_at_utc' => $db->raw('UTC_TIMESTAMP(6)'),
                'pin_hash' => $pinHash, 'pin_expires_at_utc' => $db->raw('UTC_TIMESTAMP(6) + INTERVAL 15 MINUTE'),
                'pin_failed_attempts' => 0, 'request_origin' => 'MANAGER_DIRECT',
                'pin_lookup_key_id' => $keyId, 'pin_lookup_hmac' => $lookupMac,
                'punch_binding_state' => 'LEGACY_REVIEW', 'linked_punch_event_uuid' => null,
            ]);

            $persisted = $db->table('op_rh_v2_solicitudes_acceso_temporal')->where('request_uuid', $requestUuid)
                ->where('id_dispositivo', $deviceId)->where('request_origin', 'MANAGER_DIRECT')->lockForUpdate()
                ->first(['id', 'request_uuid', 'id_dispositivo', 'id_estacion', 'referencia_externa_personal',
                    'id_personal_resuelto', 'reason', 'status', 'authorized_by_user_id', 'pin_hash',
                    'pin_lookup_key_id', 'pin_lookup_hmac', 'punch_binding_state', 'linked_punch_event_uuid',
                    'requested_at_utc', 'request_expires_at_utc', 'authorized_at_utc', 'pin_expires_at_utc']);
            if (!$persisted || $persisted->status !== 'AUTHORIZED' || (int) $persisted->id_estacion !== $stationId
                || (int) $persisted->id_personal_resuelto !== $workerId || (int) $persisted->authorized_by_user_id !== (int) $user->id
                || !hash_equals((string) $persisted->referencia_externa_personal, $externalReference)
                || !hash_equals((string) $persisted->reason, $reason) || !password_verify($pin, (string) $persisted->pin_hash)
                || $persisted->pin_lookup_key_id !== $keyId || !is_string($persisted->pin_lookup_hmac)
                || !hash_equals($lookupMac, $persisted->pin_lookup_hmac) || $persisted->punch_binding_state !== 'LEGACY_REVIEW'
                || $persisted->linked_punch_event_uuid !== null || !$persisted->requested_at_utc || !$persisted->authorized_at_utc
                || !$persisted->request_expires_at_utc || !$persisted->pin_expires_at_utc) {
                throw new \RuntimeException('issuance_readback_failed');
            }
            $db->commit();
            $started = false;
            return ['ok' => true, 'data' => [
                'code' => 201, 'status' => 'AUTHORIZED', 'request_uuid' => $requestUuid,
                'pin_expires_at_utc' => (string) $persisted->pin_expires_at_utc, 'temporary_pin' => $pin,
            ]];
        } catch (DirectTemporaryPinIssuanceDenied $e) {
            if ($started) { try { $db->rollBack(); } catch (Throwable) {} }
            return ['ok' => false, 'error' => ['kind' => $e->kind]];
        } catch (Throwable $e) {
            if ($started) { try { $db->rollBack(); } catch (Throwable) {} }
            if ((int) $e->getCode() === 1062) return ['ok' => false, 'error' => ['kind' => 'idempotency_conflict']];
            return ['ok' => false, 'error' => ['kind' => 'issuance_unavailable']];
        } finally {
            if ($isolationChanged && is_string($previousIsolationSql)) {
                try { $db->statement('SET SESSION TRANSACTION ISOLATION LEVEL ' . $previousIsolationSql); } catch (Throwable) {}
            }
        }
    }

    /** API-compatible limits: defaults are fixed; existing settings may only lower them. */
    private static function directIssuanceLimits(): array
    {
        $limits = ['active_authorizations' => 5, 'issuances' => 10, 'challenge_rate' => 10, 'alert_rate' => 10];
        foreach (['active_authorizations' => 'CHECADOR_TEMPORARY_MAX_ACTIVE', 'issuances' => 'CHECADOR_TEMPORARY_MAX_ISSUANCES',
            'challenge_rate' => 'CHECADOR_TEMPORARY_CHALLENGE_RATE_LIMIT', 'alert_rate' => 'CHECADOR_TEMPORARY_ALERT_RATE_LIMIT'] as $key => $name) {
            $raw = $_ENV[$name] ?? getenv($name);
            if ($raw === false) continue;
            if (!is_string($raw) || preg_match('/\\A[1-9][0-9]*\\z/D', $raw) !== 1 || (int) $raw > $limits[$key]) {
                throw new DirectTemporaryPinIssuanceDenied('issuance_unavailable');
            }
            $limits[$key] = (int) $raw;
        }
        return ['active_authorizations' => $limits['active_authorizations'], 'issuances' => $limits['issuances']];
    }

    /** Resolve the same purpose-separated lookup-key ring used by the API validator. */
    private static function directLookupKeyRing(): array
    {
        $active = $_ENV['CHECADOR_TEMPORARY_PIN_LOOKUP_ACTIVE_KEY_ID'] ?? getenv('CHECADOR_TEMPORARY_PIN_LOOKUP_ACTIVE_KEY_ID');
        $encodedRing = $_ENV['CHECADOR_TEMPORARY_PIN_LOOKUP_HMAC_KEY_RING'] ?? getenv('CHECADOR_TEMPORARY_PIN_LOOKUP_HMAC_KEY_RING');
        $values = is_string($encodedRing) ? json_decode($encodedRing, true) : null;
        if (!is_string($active) || !is_array($values) || $values === [] || !isset($values[$active])) {
            throw new DirectTemporaryPinIssuanceDenied('issuance_unavailable');
        }
        $keys = [];
        foreach ($values as $id => $encoded) {
            if (!is_string($id) || preg_match('/\\A[A-Za-z0-9_-]{1,32}\\z/D', $id) !== 1 || !is_string($encoded)) {
                throw new DirectTemporaryPinIssuanceDenied('issuance_unavailable');
            }
            $key = base64_decode($encoded, true);
            if (!is_string($key) || strlen($key) !== 32) throw new DirectTemporaryPinIssuanceDenied('issuance_unavailable');
            $keys[$id] = $key;
        }
        $otherKeys = [];
        foreach (['JWT_SECRET', 'CHECADOR_ADMIN_PIN_HMAC_SECRET'] as $name) {
            $value = $_ENV[$name] ?? getenv($name);
            if (is_string($value) && $value !== '') {
                $otherKeys[] = $value;
                $decoded = base64_decode($value, true);
                if (is_string($decoded)) $otherKeys[] = $decoded;
            }
        }
        foreach (['RAW_PUNCH_KEY_RING', 'CHECADOR_DEVICE_OPERATION_HMAC_KEY_RING', 'CHECADOR_TEMPORARY_ALERT_HMAC_KEY_RING', 'CHECADOR_TEMPORARY_ALERT_PAYLOAD_HMAC_KEY_RING'] as $name) {
            $raw = $_ENV[$name] ?? getenv($name);
            if ($raw === false || $raw === '') continue;
            $ring = json_decode($raw, true);
            if (!is_array($ring) || $ring === []) throw new DirectTemporaryPinIssuanceDenied('issuance_unavailable');
            foreach ($ring as $value) {
                if (!is_string($value) || $value === '') throw new DirectTemporaryPinIssuanceDenied('issuance_unavailable');
                $otherKeys[] = $value;
                $decoded = base64_decode($value, true);
                if (is_string($decoded)) $otherKeys[] = $decoded;
            }
        }
        foreach ($keys as $key) foreach ($otherKeys as $other) {
            if (hash_equals($key, $other)) throw new DirectTemporaryPinIssuanceDenied('issuance_unavailable');
        }
        return ['active' => $active, 'keys' => $keys];
    }

    public static function writerMode(): string
    {
        $value = $_ENV['CHECADOR_M08_HUMAN_WRITER'] ?? getenv('CHECADOR_M08_HUMAN_WRITER');
        return $value === false || $value === null ? 'API' : (in_array($value, ['API', 'PORTAL3'], true) ? $value : 'INVALID');
    }

    private static function allowed(Usuario $user, int $locality, string $action): bool
    {
        $current = Auth::user();
        return $current && (int) $current->id === (int) $user->id && $locality > 0
            && (ChecadorAccessService::authorizeTemporaryAccess($locality, $action)['allowed'] ?? false) === true;
    }

    /** New V1.1 readers reuse the same one-to-one physical station mapping as legacy reads. */
    private static function directStation($db, int $locality): int
    {
        $local = $db->table('op_rh_localidades')->where('id', $locality)->first(['numlista']);
        if (!$local || (int)$local->numlista < 1 || $db->table('op_rh_localidades')->where('numlista', $local->numlista)->count() !== 1) throw new \RuntimeException('mapping');
        $stations = $db->table('tb_estaciones')->where('numlista', $local->numlista)->get(['id']);
        if ($stations->count() !== 1) throw new \RuntimeException('mapping');
        $station = (int)$stations[0]->id;
        if (!ChecadorAccessService::temporaryAccessRequestBelongsToLocality($station, $locality)) throw new \RuntimeException('mapping');
        return $station;
    }

    /** Open alerts are anonymous, scoped by both physical station and current device. */
    public function openAlertsForLocality(Usuario $user, int $locality): array
    {
        if (!self::allowed($user, $locality, 'leer')) return ['ok'=>false,'items'=>[]];
        try {
            $db = Capsule::connection('default');
            $station = self::directStation($db, $locality);
            $rows = $db->table('op_rh_v2_temporary_access_biometric_alerts as a')
                ->join('op_rh_v2_dispositivos as d','d.id','=','a.id_dispositivo')
                ->where('a.id_estacion',$station)->where('d.id_estacion',$station)->where('d.estado',1)
                ->where('a.status','OPEN')->whereRaw('a.expires_at_utc > UTC_TIMESTAMP(6)')
                ->orderBy('a.received_at_utc','desc')->orderBy('a.id','desc')->limit(101)
                ->get(['a.alert_uuid','a.id_dispositivo as device_id','d.nombre as device_name','a.received_at_utc','a.expires_at_utc','a.failed_capture_count']);
            if ($rows->count() > 100) return ['ok'=>false,'items'=>[]];
            return ['ok'=>true,'items'=>array_map(static fn($row)=>(array)$row,$rows->all())];
        } catch (Throwable) { return ['ok'=>false,'items'=>[]]; }
    }

    /** Candidate pairs only; the API rechecks effective membership, coverage and identity under locks. */
    public function directCandidates(Usuario $user, int $locality, array $profiles): array
    {
        if (!self::allowed($user, $locality, 'editar')) return ['ok'=>false, 'items'=>[]];
        if ($profiles === []) return ['ok'=>true, 'items'=>[]];
        try {
            $db = Capsule::connection('default');
            $station = self::directStation($db, $locality);
            $rows = $db->table('op_rh_v2_dispositivo_identidad_personal as i')
                ->join('op_rh_v2_dispositivos as d', 'd.id', '=', 'i.id_dispositivo')
                ->join('op_rh_personal as p', 'p.id', '=', 'i.id_personal')
                ->where('d.id_estacion', $station)->where('d.estado', 1)->where('p.estado', 1)
                ->where('i.es_activo', 1)->whereIn('i.id_personal', array_keys($profiles))
                ->whereRaw('i.valido_desde <= UTC_TIMESTAMP(6)')
                ->whereRaw('(i.valido_hasta IS NULL OR i.valido_hasta > UTC_TIMESTAMP(6))')
                ->orderBy('p.nombre_completo')->orderBy('d.nombre')
                ->get(['i.id_personal','d.id as device_id','d.nombre as device_name','p.nombre_completo as worker_name']);
            $pairs = []; $ambiguous = [];
            foreach ($rows as $row) {
                $key = (int)$row->id_personal . ':' . (int)$row->device_id;
                if (isset($pairs[$key])) $ambiguous[$key] = true;
                $pairs[$key] = ['worker_id'=>(int)$row->id_personal,'device_id'=>(int)$row->device_id,
                    'worker_name'=>(string)$row->worker_name,'device_name'=>(string)$row->device_name];
            }
            return ['ok'=>true,'items'=>array_values(array_diff_key($pairs,$ambiguous))];
        } catch (Throwable) { return ['ok'=>false,'items'=>[]]; }
    }

    /** Scope check for cancellation of persisted active authorizations, including direct V1.1. */
    public function activeAuthorizationBelongsToLocality(Usuario $user, int $locality, string $uuid): bool
    {
        if (!self::allowed($user, $locality, 'editar')) return false;
        try {
            $row = Capsule::connection('default')->table('op_rh_v2_solicitudes_acceso_temporal')
                ->where('request_uuid', $uuid)->where('status', 'AUTHORIZED')
                ->whereRaw('pin_expires_at_utc > UTC_TIMESTAMP(6)')->first(['id_estacion']);
            return $row && ChecadorAccessService::temporaryAccessRequestBelongsToLocality((int)$row->id_estacion, $locality);
        } catch (Throwable) { return false; }
    }

    public function listForLocality(Usuario $user, int $locality): array
    {
        if (!self::allowed($user, $locality, 'leer')) return ['ok'=>false, 'error'=>['kind'=>'permission_denied']];
        try {
            $db = Capsule::connection('default');
            $local = $db->table('op_rh_localidades')->where('id', $locality)->first(['numlista']);
            if (!$local || (int)$local->numlista < 1 || $db->table('op_rh_localidades')->where('numlista', $local->numlista)->count() !== 1) throw new \RuntimeException('mapping');
            $stations = $db->table('tb_estaciones')->where('numlista', $local->numlista)->get(['id']);
            if ($stations->count() !== 1) throw new \RuntimeException('mapping');
            $station = (int)$stations[0]->id;
            if (!ChecadorAccessService::temporaryAccessRequestBelongsToLocality($station, $locality)) throw new \RuntimeException('mapping');
            $rows = $db->table('op_rh_v2_solicitudes_acceso_temporal as r')
                ->join('op_rh_v2_dispositivos as d', 'd.id', '=', 'r.id_dispositivo')
                ->leftJoin('op_rh_personal as p', 'p.id', '=', 'r.id_personal_resuelto')
                ->where('r.id_estacion', $station)->where('r.status', 'PENDING')
                ->whereRaw('r.request_expires_at_utc > UTC_TIMESTAMP(6)')
                ->orderBy('r.requested_at_utc')->orderBy('r.id')
                ->get(['r.request_uuid','r.id_personal_resuelto','p.nombre_completo as nombre_trabajador','r.id_estacion','d.nombre as dispositivo_nombre','r.reason','r.requested_at_utc','r.request_expires_at_utc']);
            return ['ok'=>true, 'requests'=>array_map(static fn($row)=>(array)$row, $rows->all())];
        } catch (Throwable $e) {
            return ['ok'=>false, 'error'=>['kind'=>'sql_unavailable']];
        }
    }

    /** Current persisted state, not an audit trail of transitions. */
    public function historyForLocality(Usuario $user, int $locality, array $filters = [], int $page = 1, int $perPage = 25): array
    {
        if (!self::allowed($user, $locality, 'leer')) return ['ok'=>false,'error'=>['kind'=>'permission_denied']];
        $states = ['PENDING','AUTHORIZED','REJECTED','CANCELLED','EXPIRED','USED','LOCKED'];
        $status = trim((string)($filters['status'] ?? ''));
        $search = trim((string)($filters['search'] ?? ''));
        $globalSearch = trim((string)($filters['global_search'] ?? ''));
        $worker = $filters['worker_id'] ?? null;
        $from = trim((string)($filters['from'] ?? ''));
        $to = trim((string)($filters['to'] ?? ''));
        $sort = (string)($filters['sort'] ?? 'date');
        $direction = strtolower((string)($filters['direction'] ?? 'desc'));
        $columns = [
            'date'=>'r.requested_at_utc','worker'=>'p.nombre_completo','device'=>'d.nombre',
            'reason'=>'r.reason','status'=>'r.status','expiry'=>'r.pin_expires_at_utc',
        ];
        $dateValid = static function (string $date): bool {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, new \DateTimeZone('UTC'));
            return $parsed !== false && $parsed->format('Y-m-d') === $date;
        };
        if ($page < 1 || !in_array($perPage, [25,50,75,100], true) || strlen($search) > 100 || strlen($globalSearch) > 100
            || ($status !== '' && !in_array($status, $states, true))
            || ($worker !== null && $worker !== '' && (!ctype_digit((string)$worker) || (int)$worker < 1))
            || ($from !== '' && !$dateValid($from)) || ($to !== '' && !$dateValid($to))
            || ($from !== '' && $to !== '' && $from > $to) || !isset($columns[$sort]) || !in_array($direction, ['asc','desc'], true)) {
            return ['ok'=>false,'error'=>['kind'=>'invalid_filter']];
        }
        try {
            $db = Capsule::connection('default');
            $local = $db->table('op_rh_localidades')->where('id',$locality)->first(['numlista']);
            if (!$local || (int)$local->numlista < 1 || $db->table('op_rh_localidades')->where('numlista',$local->numlista)->count() !== 1) throw new \RuntimeException('mapping');
            $stations = $db->table('tb_estaciones')->where('numlista',$local->numlista)->get(['id']);
            if ($stations->count() !== 1) throw new \RuntimeException('mapping');
            $station = (int)$stations[0]->id;
            if (!ChecadorAccessService::temporaryAccessRequestBelongsToLocality($station,$locality)) throw new \RuntimeException('mapping');
            $query = $db->table('op_rh_v2_solicitudes_acceso_temporal as r')
                ->join('op_rh_v2_dispositivos as d','d.id','=','r.id_dispositivo')
                ->leftJoin('op_rh_personal as p','p.id','=','r.id_personal_resuelto')
                ->where('r.id_estacion',$station);
            $recordsTotal = (int) (clone $query)->count();
            if ($status === 'AUTHORIZED') {
                $query->where('r.status','AUTHORIZED')->whereNotNull('r.pin_expires_at_utc')->whereRaw('r.pin_expires_at_utc > UTC_TIMESTAMP(6)');
            } elseif ($status === 'EXPIRED') {
                $query->where(static function ($q): void {
                    $q->where('r.status','EXPIRED')->orWhere(static function ($effective): void {
                        $effective->where('r.status','AUTHORIZED')->whereNotNull('r.pin_expires_at_utc')->whereRaw('r.pin_expires_at_utc <= UTC_TIMESTAMP(6)');
                    });
                });
            } elseif ($status !== '') {
                $query->where('r.status',$status);
            }
            if ($worker !== null && $worker !== '') $query->where('r.id_personal_resuelto',(int)$worker);
            if ($from !== '') $query->where('r.requested_at_utc','>=',$from.' 00:00:00');
            if ($to !== '') $query->where('r.requested_at_utc','<',(new \DateTimeImmutable($to,new \DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d').' 00:00:00');
            if ($search !== '') $query->where(function ($q) use ($search) { $q->where('p.nombre_completo','like','%'.$search.'%')->orWhere('d.nombre','like','%'.$search.'%'); });
            if ($globalSearch !== '') {
                $reasonLabels = [
                    'FINGERPRINT_NOT_RECOGNIZED'=>'Huella no reconocida',
                    'FINGERPRINT_INJURY'=>'Lesión en el dedo',
                    'FINGERPRINT_NOT_ENROLLED'=>'Huella no registrada',
                    'OTHER'=>'Otro motivo',
                ];
                $statusLabels = [
                    'AUTHORIZED'=>'Vigente','USED'=>'Utilizado','EXPIRED'=>'Vencido','PENDING'=>'Pendiente',
                    'CANCELLED'=>'Cancelado','REJECTED'=>'Rechazado','LOCKED'=>'Bloqueado',
                ];
                $matchingReasons = array_keys(array_filter($reasonLabels, static fn(string $label, string $code): bool =>
                    stripos($label, $globalSearch) !== false, ARRAY_FILTER_USE_BOTH));
                $matchingStatuses = array_keys(array_filter($statusLabels, static fn(string $label, string $code): bool =>
                    stripos($label, $globalSearch) !== false, ARRAY_FILTER_USE_BOTH));
                $like = '%' . $globalSearch . '%';
                $searchingExpired = stripos($globalSearch, 'vencid') !== false;
                $searchingCurrent = stripos('Vigente', $globalSearch) !== false;
                $query->where(function ($q) use ($like, $matchingReasons, $matchingStatuses, $searchingExpired, $searchingCurrent): void {
                    $q->where('p.nombre_completo','like',$like)
                        ->orWhere('d.nombre','like',$like)
                        ->orWhere('r.requested_at_utc','like',$like)
                        ->orWhere('r.pin_expires_at_utc','like',$like);
                    if ($matchingReasons !== []) $q->orWhereIn('r.reason',$matchingReasons);
                    foreach ($matchingStatuses as $matchingStatus) {
                        if ($matchingStatus === 'AUTHORIZED' && $searchingCurrent) {
                            $q->orWhere(static function ($state) use ($matchingStatus): void {
                                $state->where('r.status',$matchingStatus)->whereRaw('r.pin_expires_at_utc > UTC_TIMESTAMP(6)');
                            });
                        } else {
                            $q->orWhere('r.status',$matchingStatus);
                        }
                    }
                    if ($searchingExpired) {
                        $q->orWhere(static function ($state): void {
                            $state->where('r.status','AUTHORIZED')->whereNotNull('r.pin_expires_at_utc')->whereRaw('r.pin_expires_at_utc <= UTC_TIMESTAMP(6)');
                        });
                    }
                });
            }
            $total = (clone $query)->count();
            $rows = $query->orderBy($columns[$sort],$direction)->orderBy('r.id',$direction)
                ->offset(($page-1)*$perPage)->limit($perPage)->get([
                    'r.request_uuid','r.id_personal_resuelto','p.nombre_completo as nombre_trabajador','r.id_estacion',
                    'd.nombre as dispositivo_nombre','r.reason','r.status','r.requested_at_utc','r.request_expires_at_utc',
                    'r.authorized_by_user_id','r.authorized_at_utc','r.rejected_by_user_id','r.rejected_at_utc',
                    'r.cancelled_by_user_id','r.cancelled_at_utc','r.pin_expires_at_utc','r.used_at_utc'
                ]);
            $nowUtc = (string) $db->selectOne('SELECT UTC_TIMESTAMP(6) AS now_utc')->now_utc;
            try {
                $timezoneRows = $db->table('op_rh_v2_localidades_zonas_horarias')->where('id_localidad',$locality)
                    ->orderBy('valido_desde')->get(['timezone_iana','valido_desde','valido_hasta']);
                $timezoneVersions = array_map(static fn($row): array => (array)$row,$timezoneRows->all());
            } catch (Throwable) { $timezoneVersions = []; }
            $items = [];
            foreach ($rows as $row) {
                $item = (array)$row;
                $item['persisted_status'] = (string)$row->status;
                $item['device_display'] = ChecadorTemporaryAccessPresentation::deviceName($row->dispositivo_nombre ?? '');
                $item['reason_display'] = ChecadorTemporaryAccessPresentation::reasonLabel($row->reason ?? '');
                $item['presentation_status'] = ChecadorTemporaryAccessPresentation::attendanceStatus($row->status ?? '', $row->pin_expires_at_utc ?? null, $nowUtc);
                $item['requested_display'] = ChecadorTemporaryAccessPresentation::dateTime($row->requested_at_utc ?? '',$timezoneVersions);
                $item['expiry_display'] = ChecadorTemporaryAccessPresentation::dateTime($row->pin_expires_at_utc ?? '',$timezoneVersions);
                $item['can_cancel'] = (string)$row->status === 'AUTHORIZED'
                    && $row->pin_expires_at_utc !== null && (string)$row->pin_expires_at_utc > $nowUtc;
                $items[] = $item;
            }
            return ['ok'=>true,'items'=>$items,'records_total'=>$recordsTotal,'total'=>$total,'page'=>$page,'per_page'=>$perPage,'as_of_utc'=>$nowUtc];
        } catch (Throwable $e) {
            return ['ok'=>false,'error'=>['kind'=>'sql_unavailable']];
        }
    }

    public function action(Usuario $user, int $locality, string $uuid, string $action): array
    {
        if (self::writerMode() !== 'PORTAL3') return ['ok'=>false,'error'=>['kind'=>'writer_disabled']];
        if (!self::allowed($user, $locality, 'editar') || !in_array($action, ['authorize','reject','cancel'], true)
            || !preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i', $uuid)) return ['ok'=>false,'error'=>['kind'=>'permission_denied']];
        $db = Capsule::connection('default');
        if ($db->getDriverName() !== 'mysql' || $db->transactionLevel() !== 0) return ['ok'=>false,'error'=>['kind'=>'sql_unavailable']];
        $previousIsolation = null;
        $previousIsolationSql = null;
        $isolationChanged = false;
        $started = false;
        try {
            $isolationRow = $db->selectOne('SELECT @@session.tx_isolation AS isolation_level');
            $previousIsolation = strtoupper(str_replace('_', '-', (string) ($isolationRow->isolation_level ?? '')));
            if (!in_array($previousIsolation, ['READ-COMMITTED', 'REPEATABLE-READ', 'SERIALIZABLE', 'READ-UNCOMMITTED'], true)) {
                throw new \RuntimeException('isolation_unavailable');
            }
            $previousIsolationSql = [
                'READ-COMMITTED' => 'READ COMMITTED', 'REPEATABLE-READ' => 'REPEATABLE READ',
                'SERIALIZABLE' => 'SERIALIZABLE', 'READ-UNCOMMITTED' => 'READ UNCOMMITTED',
            ][$previousIsolation];
            if ($previousIsolation !== 'READ-COMMITTED') {
                $db->statement('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
                $isolationChanged = true;
            }

            $db->beginTransaction();
            $started = true;
            $hint = $db->table('op_rh_v2_solicitudes_acceso_temporal')->where('request_uuid', $uuid)->first(['id_dispositivo']);
            if (!$hint) throw new \RuntimeException('not_found');

            // The device row is the canonical serialization point shared with PIN validation/consumption.
            $device = $db->table('op_rh_v2_dispositivos')->where('id', $hint->id_dispositivo)
                ->lockForUpdate()->first(['id', 'id_estacion', 'estado']);
            if (!$device || (int) $device->estado !== 1) throw new \RuntimeException('scope');

            // Match API request handling: expire stale rows before deciding the requested transition.
            $db->table('op_rh_v2_solicitudes_acceso_temporal')->where('request_uuid', $uuid)
                ->where('id_dispositivo', $device->id)
                ->where(static function ($query): void {
                    $query->where(static function ($pending): void {
                        $pending->where('status', 'PENDING')->whereRaw('request_expires_at_utc <= UTC_TIMESTAMP(6)');
                    })->orWhere(static function ($authorized): void {
                        $authorized->where('status', 'AUTHORIZED')->whereRaw('pin_expires_at_utc <= UTC_TIMESTAMP(6)');
                    });
                })->update(['status' => 'EXPIRED', 'pin_lookup_key_id' => null, 'pin_lookup_hmac' => null]);

            $request = $db->table('op_rh_v2_solicitudes_acceso_temporal')->where('request_uuid', $uuid)
                ->where('id_dispositivo', $device->id)->lockForUpdate()->first([
                    'id', 'request_uuid', 'request_origin', 'id_dispositivo', 'id_estacion', 'id_personal_resuelto',
                    'referencia_externa_personal', 'status', 'request_expires_at_utc', 'pin_expires_at_utc', 'pin_hash',
                    'successful_validation_uuid', 'punch_binding_state', 'linked_punch_event_uuid',
                ]);
            if (!$request) throw new \RuntimeException('not_found');
            if ((int) $device->id_estacion !== (int) $request->id_estacion
                || !self::allowed($user, $locality, 'editar')
                || !ChecadorAccessService::temporaryAccessRequestBelongsToLocality((int) $request->id_estacion, $locality)) {
                throw new \RuntimeException('scope');
            }

            $station = $db->table('tb_estaciones')->where('id', $request->id_estacion)->lockForUpdate()->first(['estatus']);
            $workerId = (int) ($request->id_personal_resuelto ?? 0);
            $worker = $workerId > 0
                ? $db->table('op_rh_personal')->where('id', $workerId)->lockForUpdate()->first(['id', 'estado', 'id_estacion'])
                : null;
            $reference = (string) ($request->referencia_externa_personal ?? '');
            $identity = $reference === '' ? collect() : $db->table('op_rh_v2_dispositivo_identidad_personal')
                ->where('id_dispositivo', $device->id)->where('referencia_externa_personal', $reference)->where('es_activo', 1)
                ->whereRaw('valido_desde <= UTC_TIMESTAMP(6)')
                ->whereRaw('(valido_hasta IS NULL OR valido_hasta > UTC_TIMESTAMP(6))')
                ->lockForUpdate()->get(['id_personal']);
            if (!$station || (int) $station->estatus !== 0 || !$worker || (int) $worker->estado !== 1
                || (int) $worker->id_estacion !== (int) $request->id_estacion || $identity->count() !== 1
                || (int) $identity[0]->id_personal !== $workerId) throw new \RuntimeException('scope');

            $validOrigins = ['LEGACY_V1', 'LECTOR_REQUEST'];
            if (in_array($action, ['authorize', 'reject'], true) && !in_array((string) $request->request_origin, $validOrigins, true)) {
                throw new \RuntimeException('invalid_origin');
            }
            if ($action === 'cancel' && !in_array((string) $request->request_origin,
                ['LEGACY_V1', 'LECTOR_REQUEST', 'MANAGER_DIRECT'], true)) {
                throw new \RuntimeException('invalid_origin');
            }

            $clock = $db->selectOne('SELECT UTC_TIMESTAMP() AS now_utc, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 15 MINUTE) AS pin_expiry');
            if (!$clock || !is_string($clock->now_utc ?? null) || !is_string($clock->pin_expiry ?? null)) {
                throw new \RuntimeException('clock_unavailable');
            }
            $now = (string) $clock->now_utc;
            $status = (string) $request->status;
            $bindingReady = $request->successful_validation_uuid === null
                && (string) ($request->punch_binding_state ?? 'LEGACY_REVIEW') === 'LEGACY_REVIEW'
                && $request->linked_punch_event_uuid === null;
            if ($status === 'EXPIRED') {
                // Expiry is a terminal persisted transition, even though the requested
                // administrative action must be refused. Committing here preserves it.
                $db->commit();
                $started = false;
                return ['ok' => false, 'error' => ['kind' => 'invalid_state']];
            }
            if ($action === 'authorize' || $action === 'reject') {
                if ($status !== 'PENDING' || (string) $request->request_expires_at_utc <= $now || !$bindingReady) {
                    throw new \RuntimeException('invalid_state');
                }
            } elseif (!in_array($status, ['PENDING', 'AUTHORIZED'], true) || !$bindingReady
                || ($status === 'PENDING' && (string) $request->request_expires_at_utc <= $now)
                || ($status === 'AUTHORIZED' && ($request->pin_expires_at_utc === null || (string) $request->pin_expires_at_utc <= $now))) {
                throw new \RuntimeException('invalid_state');
            }

            $pin = null;
            $values = ['pin_lookup_key_id' => null, 'pin_lookup_hmac' => null];
            if ($action === 'authorize') {
                $reservation = self::reservePendingRequestPin($db, (int) $device->id, (int) $request->id_estacion, $workerId, $uuid);
                $pin = $reservation['pin'];
                $values += [
                    'status' => 'AUTHORIZED', 'pin_hash' => $reservation['hash'], 'pin_failed_attempts' => 0,
                    'authorized_by_user_id' => (int) $user->id, 'authorized_at_utc' => $now,
                    'pin_expires_at_utc' => $reservation['expires_at_utc'],
                ];
            } elseif ($action === 'reject') {
                $values += ['status' => 'REJECTED', 'rejected_by_user_id' => (int) $user->id, 'rejected_at_utc' => $now];
            } else {
                $values += ['status' => 'CANCELLED', 'cancelled_by_user_id' => (int) $user->id, 'cancelled_at_utc' => $now];
            }

            $update = $db->table('op_rh_v2_solicitudes_acceso_temporal')->where('id', $request->id)->where('status', $status)
                ->whereNull('successful_validation_uuid')->where('punch_binding_state', 'LEGACY_REVIEW')->whereNull('linked_punch_event_uuid');
            if ($action === 'authorize') $update->where('request_origin', $request->request_origin)->where('request_expires_at_utc', '>', $now);
            if ($action === 'reject') $update->where('request_origin', $request->request_origin)->where('request_expires_at_utc', '>', $now);
            if ($action === 'cancel' && $status === 'PENDING') $update->where('request_expires_at_utc', '>', $now);
            if ($action === 'cancel' && $status === 'AUTHORIZED') $update->where('pin_expires_at_utc', '>', $now);
            if ($update->update($values) !== 1) throw new \RuntimeException('conflict');

            $saved = $db->table('op_rh_v2_solicitudes_acceso_temporal')->where('id', $request->id)->first([
                'status', 'request_origin', 'pin_expires_at_utc', 'pin_hash', 'pin_lookup_key_id', 'pin_lookup_hmac',
                'authorized_by_user_id', 'rejected_by_user_id', 'cancelled_by_user_id', 'successful_validation_uuid',
                'punch_binding_state', 'linked_punch_event_uuid',
            ]);
            $targetStatus = ['authorize' => 'AUTHORIZED', 'reject' => 'REJECTED', 'cancel' => 'CANCELLED'][$action];
            $actorColumn = ['authorize' => 'authorized_by_user_id', 'reject' => 'rejected_by_user_id', 'cancel' => 'cancelled_by_user_id'][$action];
            if (!$saved || $saved->status !== $targetStatus || $saved->request_origin !== $request->request_origin
                || (int) $saved->$actorColumn !== (int) $user->id || $saved->successful_validation_uuid !== null
                || $saved->linked_punch_event_uuid !== null || $saved->punch_binding_state !== 'LEGACY_REVIEW'
                || $saved->pin_lookup_key_id !== null || $saved->pin_lookup_hmac !== null
                || ($pin !== null && ((string) $saved->pin_expires_at_utc !== (string) $reservation['expires_at_utc']
                    || !password_verify($pin, (string) $saved->pin_hash)))
                || ($pin === null && $action === 'cancel' && $status === 'AUTHORIZED'
                    && ((string) $saved->pin_hash !== (string) $request->pin_hash))) {
                throw new \RuntimeException('readback');
            }
            $db->commit();
            $started = false;
            $data = ['status' => $saved->status];
            if ($pin !== null) {
                $data['temporary_pin'] = $pin;
                $data['pin_expires_at_utc'] = (string) $saved->pin_expires_at_utc;
            }
            return ['ok' => true, 'data' => $data];
        } catch (Throwable $e) {
            if ($started) { try { $db->rollBack(); } catch (Throwable) {} }
            $kind = $e instanceof DirectTemporaryPinIssuanceDenied ? $e->kind
                : ($e instanceof \RuntimeException && in_array($e->getMessage(),
                    ['not_found', 'scope', 'invalid_origin', 'invalid_state', 'conflict', 'readback'], true)
                    ? $e->getMessage() : 'sql_unavailable');
            return ['ok'=>false,'error'=>['kind'=>$kind]];
        } finally {
            if ($isolationChanged && is_string($previousIsolationSql)) {
                try { $db->statement('SET SESSION TRANSACTION ISOLATION LEVEL ' . $previousIsolationSql); } catch (Throwable) {}
            }
        }
    }

    /** API-compatible V1.1 admission for existing LECTOR_REQUEST/LEGACY_V1 rows. */
    private static function reservePendingRequestPin($db, int $deviceId, int $stationId, int $workerId, string $uuid): array
    {
        if ($db->transactionLevel() < 1 || $deviceId < 1 || $stationId < 1 || $workerId < 1) {
            throw new \RuntimeException('reservation_unavailable');
        }
        $limits = self::directIssuanceLimits();
        $db->table('op_rh_v2_solicitudes_acceso_temporal')->where('id_dispositivo', $deviceId)
            ->where(static function ($query): void {
                $query->where(static function ($pending): void {
                    $pending->where('status', 'PENDING')->whereRaw('request_expires_at_utc <= UTC_TIMESTAMP(6)');
                })->orWhere(static function ($authorized): void {
                    $authorized->where('status', 'AUTHORIZED')->whereRaw('pin_expires_at_utc <= UTC_TIMESTAMP(6)');
                });
            })->update(['status' => 'EXPIRED', 'pin_lookup_key_id' => null, 'pin_lookup_hmac' => null]);

        $active = $db->table('op_rh_v2_solicitudes_acceso_temporal')->where('id_dispositivo', $deviceId)
            ->where('status', 'AUTHORIZED')->orderBy('id')->limit(6)->lockForUpdate()
            ->get(['id', 'id_personal_resuelto', 'pin_hash', 'pin_lookup_key_id', 'pin_lookup_hmac', 'pin_expires_at_utc']);
        foreach ($active as $row) {
            if ((int) $row->id_personal_resuelto === $workerId) throw new DirectTemporaryPinIssuanceDenied('active_authorization_conflict');
        }
        if ($active->count() >= $limits['active_authorizations']) throw new DirectTemporaryPinIssuanceDenied('capacity_limit');
        foreach ($active as $row) {
            if ($row->pin_expires_at_utc === null
                || preg_match('/\A\$2[aby]\$(?:0[4-9]|1[0-4])\$[.\/A-Za-z0-9]{53}\z/D', (string) $row->pin_hash) !== 1
                || (($row->pin_lookup_key_id === null) !== ($row->pin_lookup_hmac === null))) {
                throw new DirectTemporaryPinIssuanceDenied('issuance_unavailable');
            }
        }
        $eventCount = (int) $db->table('op_rh_v2_temporary_access_device_rate_events')->where('id_dispositivo', $deviceId)
            ->where('kind', 'PIN_ISSUE')->whereRaw('recorded_at_utc > UTC_TIMESTAMP(6) - INTERVAL 600 SECOND')->count();
        $authorizationCount = (int) $db->table('op_rh_v2_solicitudes_acceso_temporal')->where('id_dispositivo', $deviceId)
            ->whereRaw('authorized_at_utc > UTC_TIMESTAMP(6) - INTERVAL 600 SECOND')->count();
        if (max($eventCount, $authorizationCount) >= $limits['issuances']) throw new DirectTemporaryPinIssuanceDenied('capacity_limit');

        $pin = null;
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $candidate = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $collision = false;
            foreach ($active as $row) {
                if (password_verify($candidate, (string) $row->pin_hash)) { $collision = true; break; }
            }
            if (!$collision) { $pin = $candidate; break; }
        }
        if ($pin === null) throw new DirectTemporaryPinIssuanceDenied('issuance_unavailable');
        $hash = password_hash($pin, PASSWORD_BCRYPT);
        if (!is_string($hash)) throw new \RuntimeException('pin_hash_failed');
        $clock = $db->selectOne('SELECT DATE_ADD(UTC_TIMESTAMP(), INTERVAL 15 MINUTE) AS pin_expiry');
        if (!$clock || !is_string($clock->pin_expiry ?? null)) throw new \RuntimeException('clock_unavailable');
        $db->table('op_rh_v2_temporary_access_device_rate_events')->insert([
            'id_dispositivo' => $deviceId, 'operation_uuid' => $uuid, 'kind' => 'PIN_ISSUE',
            'recorded_at_utc' => $db->raw('UTC_TIMESTAMP(6)'),
        ]);
        return ['pin' => $pin, 'hash' => $hash, 'expires_at_utc' => (string) $clock->pin_expiry];
    }
}
