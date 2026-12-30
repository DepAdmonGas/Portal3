<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Operativo\AttendancePolicyVersion;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Illuminate\Database\Capsule\Manager as Capsule;
use Throwable;

/** SQL boundary for reading and append-only, explicitly gated M11 policy version writes. */
final class ChecadorAttendancePolicyStoreService
{
    public const ACTIVE_RULE_TYPES = [
        'AUTHORIZED_LATENESS', 'AUTHORIZED_EARLY_DEPARTURE', 'VACATION',
        'PERMISSION', 'DISABILITY',
    ];

    private const RULE_TYPES = self::ACTIVE_RULE_TYPES;
    /** @var callable():DateTimeImmutable */
    private $clock;

    public function __construct(?callable $clock = null)
    {
        $this->clock = $clock ?? static fn(): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /** @return array{ok:bool,data?:array<string,mixed>,error?:string} */
    public function readCurrent(int $workplaceId): array
    {
        if ($workplaceId < 1) return ['ok' => false, 'error' => 'invalid_workplace'];
        try {
            $now = ($this->clock)()->setTimezone(new DateTimeZone('UTC'));
            $candidateDate = $now->format('Y-m-d');
            $timezone = '';
            for ($attempt = 0; $attempt < 4; $attempt++) {
                $timezone = $this->timezoneForDate($workplaceId, $candidateDate);
                $localDate = $now->setTimezone(new DateTimeZone($timezone))->format('Y-m-d');
                if ($localDate === $candidateDate) break;
                $candidateDate = $localDate;
            }
            $timezone = $this->timezoneForDate($workplaceId, $candidateDate);
            $verifiedLocalDate = $now->setTimezone(new DateTimeZone($timezone))->format('Y-m-d');
            if ($verifiedLocalDate !== $candidateDate) return ['ok' => false, 'error' => 'workplace_timezone_unresolved'];
            return $this->readForEffectiveDate($workplaceId, $candidateDate, $timezone, $candidateDate);
        } catch (Throwable) {
            return ['ok' => false, 'error' => 'attendance_policy_read_failed'];
        }
    }

    /** The writer stays fail-closed until the API POST cut is deployed and operations enable Portal3 ownership. */
    public static function writesEnabled(): bool
    {
        $readFlag = static fn(string $key): string => strtolower(trim((string) ($_ENV[$key] ?? getenv($key) ?: '')));
        return $readFlag('CHECADOR_M11_API_WRITER_CUT_CONFIRMED') === '1'
            && $readFlag('CHECADOR_M11_SQL_WRITER_ENABLED') === '1'
            && !ChecadorDailyReadService::demoModeEnabled();
    }

    /** Normalize user-supplied rule values without inventing defaults. */
    public static function normalizeSubmittedRules(mixed $input): array
    {
        if (!is_array($input)) {
            return ['status' => 'invalid', 'rules' => null, 'missing' => []];
        }
        if ($input !== [] && array_is_list($input)) {
            return ['status' => 'invalid', 'rules' => null, 'missing' => []];
        }

        $invalidKeys = array_diff(array_keys($input), self::ACTIVE_RULE_TYPES);
        $missing = [];
        $rules = [];
        $invalidValue = false;
        foreach (self::ACTIVE_RULE_TYPES as $type) {
            if (!array_key_exists($type, $input) || $input[$type] === '' || $input[$type] === null) {
                $missing[] = $type;
                continue;
            }
            $value = $input[$type];
            if (!in_array($value, ['0', '1', 0, 1, false, true], true)) {
                $invalidValue = true;
                continue;
            }
            $rules[$type] = in_array($value, ['1', 1, true], true);
        }

        if ($invalidKeys !== [] || $invalidValue) {
            return ['status' => 'invalid', 'rules' => null, 'missing' => $missing];
        }
        if ($missing !== []) {
            return ['status' => 'incomplete', 'rules' => null, 'missing' => $missing];
        }

        return ['status' => 'complete', 'rules' => $rules, 'missing' => []];
    }

    /**
     * Read-only schema check for versioned M11 attendance-policy writes.
     *
     * Never modifies the database; fails closed as 'unavailable' if metadata cannot be read.
     *
     * @return array{status:string,missing_columns:list<string>,pending_migrations:list<string>}
     */
    public static function schemaStatus(): array
    {
        $requiredColumns = [
            'possible_absence_threshold_minutes' => '2026_12_03_000001_add_m11_temporal_attendance_status.sql',
            'incidence_authorization_rules_json' => '2026_12_07_000001_add_incidence_authorization_policy_provenance.sql',
        ];
        try {
            $connection = Capsule::connection('default');
            $tableExists = $connection->select(
                'SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1',
                ['op_rh_v2_attendance_policy_versions']
            );
            if ($tableExists === []) {
                return [
                    'status' => 'schema_pending',
                    'missing_columns' => array_keys($requiredColumns),
                    'pending_migrations' => array_values(array_unique(array_values($requiredColumns))),
                ];
            }

            $rows = $connection->select(
                'SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                ['op_rh_v2_attendance_policy_versions']
            );
            $present = [];
            foreach ($rows as $row) {
                $name = (string) ($row->COLUMN_NAME ?? $row->column_name ?? '');
                if ($name !== '') {
                    $present[$name] = true;
                }
            }

            $missingColumns = [];
            $pendingMigrations = [];
            foreach ($requiredColumns as $column => $migration) {
                if (!isset($present[$column])) {
                    $missingColumns[] = $column;
                    if (!in_array($migration, $pendingMigrations, true)) {
                        $pendingMigrations[] = $migration;
                    }
                }
            }

            return [
                'status' => $missingColumns === [] ? 'ready' : 'schema_pending',
                'missing_columns' => $missingColumns,
                'pending_migrations' => $pendingMigrations,
            ];
        } catch (Throwable) {
            return [
                'status' => 'unavailable',
                'missing_columns' => [],
                'pending_migrations' => [],
            ];
        }
    }

    public static function initializationAuditReady(): bool
    {
        try {
            return Capsule::connection('default')->getSchemaBuilder()
                ->hasColumn('op_rh_v2_m11_configuration_audit', 'permission_change_json');
        } catch (Throwable) {
            return false;
        }
    }

    /** @return array{ok:bool,created?:bool,policy?:array<string,mixed>,current_local_date?:string,error?:string} */
    public function createVersion(
        int $actorId,
        int $workplaceId,
        string $effectiveDate,
        int $toleranceMinutes,
        int $deadlineDays,
        ?int $possibleAbsenceMinutes,
        ?array $classification,
        ?array $incidenceRules,
        string $idempotencyKey,
        ?string $initializationReason = null
    ): array {
        if (!self::writesEnabled()) return ['ok' => false, 'error' => 'm11_writer_cut_not_enabled'];
        if ($initializationReason !== null) {
            $initializationReason = trim($initializationReason);
            if (mb_strlen($initializationReason) < 5 || mb_strlen($initializationReason) > 200) {
                return ['ok' => false, 'error' => 'invalid_initialization_reason'];
            }
        }
        if ($actorId < 1 || $workplaceId < 1 || !self::isCivilDate($effectiveDate)
            || $toleranceMinutes < 0 || $toleranceMinutes > 120
            || $deadlineDays < 0 || $deadlineDays > 30
            || ($possibleAbsenceMinutes !== null && ($possibleAbsenceMinutes <= $toleranceMinutes || $possibleAbsenceMinutes > 1440))
            || !preg_match('/\A[A-Za-z0-9._:-]{1,64}\z/D', $idempotencyKey)
            || ($classification !== null && !self::validClassification($classification))
            || ($incidenceRules !== null && !self::validRules($incidenceRules))) {
            return ['ok' => false, 'error' => 'invalid_policy_input'];
        }

        try {
            $connection = Capsule::connection('default');
            return $connection->transaction(function () use (
                $connection, $actorId, $workplaceId, $effectiveDate, $toleranceMinutes,
                $deadlineDays, $possibleAbsenceMinutes, $classification, $incidenceRules, $idempotencyKey, $initializationReason
            ): array {
                if ($initializationReason !== null && !ChecadorAccessService::canInitializeAttendancePolicy($actorId, $workplaceId)) {
                    throw new DomainException('initialization_permission_denied');
                }
                $workplace = $connection->table('op_rh_localidades')->where('id', $workplaceId)->lockForUpdate()->first(['id']);
                if ($workplace === null) throw new DomainException('workplace_not_found');

                // Use a locking read after acquiring the canonical locality lock.
                // A concurrent writer may have committed since the ACL queries.
                if ($initializationReason !== null && AttendancePolicyVersion::query()->where('workplace_id', $workplaceId)
                    ->lockForUpdate()->first(['id']) !== null) {
                    throw new DomainException('policy_already_initialized');
                }

                $existing = AttendancePolicyVersion::query()->where('workplace_id', $workplaceId)
                    ->where('idempotency_key', $idempotencyKey)->first();
                if ($existing !== null) {
                    $latestBefore = AttendancePolicyVersion::query()->where('workplace_id', $workplaceId)
                        ->where('policy_version', '<', (int) $existing->policy_version)
                        ->orderByDesc('policy_version')->first();
                    $inheritedRules = $incidenceRules ?? self::rulesFrom($latestBefore);
                    $inheritedClass = $classification ?? self::classificationFrom($latestBefore);
                    if ((int) $existing->actor_portal_user_id !== $actorId
                        || (string) $existing->effective_from_local_date !== $effectiveDate
                        || (int) $existing->retardo_tolerance_minutes !== $toleranceMinutes
                        || (int) $existing->incidence_deadline_days !== $deadlineDays
                        || ($existing->possible_absence_threshold_minutes === null ? null : (int) $existing->possible_absence_threshold_minutes) !== $possibleAbsenceMinutes
                        || self::rulesFrom($existing) !== $inheritedRules
                        || self::classificationFrom($existing) !== $inheritedClass) {
                        throw new DomainException('idempotency_conflict');
                    }
                    $read = $this->readForEffectiveDate($workplaceId, $effectiveDate, (string) $existing->timezone_id);
                    if (!($read['ok'] ?? false)) throw new RuntimeException('policy_readback_failed');
                    return ['ok' => true, 'created' => false, 'policy' => $existing->toPolicyArray(),
                        'current_local_date' => (string) ($read['data']['current_local_date'] ?? ''),
                        'next_scheduled_policy' => $read['data']['next_scheduled_policy'] ?? null];
                }

                $timezone = (new ChecadorWeeklyScheduleSqlReadService())->timezoneForDate($workplaceId, $effectiveDate);
                if ($timezone === null || !self::isIanaTimezone($timezone)) throw new DomainException('workplace_timezone_unresolved');
                $todayLocal = ($this->clock)()->setTimezone(new DateTimeZone($timezone))->format('Y-m-d');
                if ($effectiveDate <= $todayLocal) throw new DomainException('policy_must_be_prospective');

                $latest = AttendancePolicyVersion::query()->where('workplace_id', $workplaceId)
                    ->orderByDesc('policy_version')->lockForUpdate()->first();
                if ($latest !== null && $effectiveDate <= (string) $latest->effective_from_local_date) {
                    throw new DomainException('policy_version_date_conflict');
                }
                $effectiveRules = $incidenceRules ?? self::rulesFrom($latest);
                $effectiveClassification = $classification ?? self::classificationFrom($latest);
                if ($effectiveRules === null) throw new DomainException($latest === null
                    ? 'first_policy_rules_required' : 'incidence_rules_incomplete');
                if ($effectiveClassification === null) {
                    throw new DomainException($latest === null
                        ? 'first_policy_classification_required' : 'classification_policy_incomplete');
                }
                $threshold = $possibleAbsenceMinutes
                    ?? ($latest?->possible_absence_threshold_minutes === null ? null : (int) $latest->possible_absence_threshold_minutes);
                if ($threshold === null) throw new DomainException($latest === null
                    ? 'first_policy_threshold_required' : 'policy_threshold_incomplete');
                if ($threshold !== null && $threshold <= $toleranceMinutes) throw new DomainException('policy_threshold_incompatible');

                $policy = new AttendancePolicyVersion();
                $policy->workplace_id = $workplaceId;
                $policy->policy_version = $latest === null ? 1 : ((int) $latest->policy_version + 1);
                $policy->effective_from_local_date = $effectiveDate;
                $policy->timezone_id = $timezone;
                $policy->retardo_tolerance_minutes = $toleranceMinutes;
                $policy->incidence_deadline_days = $deadlineDays;
                $policy->possible_absence_threshold_minutes = $threshold;
                $policy->early_entry_allowed_minutes = $effectiveClassification['early_entry_allowed_minutes'];
                $policy->duplicate_punch_window_minutes = $effectiveClassification['duplicate_punch_window_minutes'];
                $policy->exit_priority_window_minutes = $effectiveClassification['exit_priority_window_minutes'];
                $policy->incidence_authorization_rules_json = json_encode($effectiveRules, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                $policy->actor_portal_user_id = $actorId;
                $policy->source = 'PORTAL3_ADMIN';
                $policy->idempotency_key = $idempotencyKey;
                $policy->created_at_utc = ($this->clock)()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
                $policy->save();

                $rulesWereSubmitted = $incidenceRules !== null;
                $permissionKey = $rulesWereSubmitted
                    ? ChecadorV2PermissionService::INCIDENCE_AUTHORIZATION_EDIT
                    : ChecadorV2PermissionService::ATTENDANCE_POLICY_EDIT;
                $auditAction = $rulesWereSubmitted ? 'INCIDENCE_RULES_VERSIONED' : 'POLICY_VERSION_CREATED';
                $audit = [
                    'actor_portal_user_id' => $actorId,
                    'permission_key' => $permissionKey,
                    'workplace_id' => $workplaceId,
                    'entity_type' => 'ATTENDANCE_POLICY',
                    'entity_id' => (int) $policy->id,
                    'action' => $auditAction,
                    'created_at_utc' => ($this->clock)()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
                ];
                $auditTable = $connection->table('op_rh_v2_m11_configuration_audit');
                if ($initializationReason !== null) {
                    $audit['permission_key'] = ChecadorV2PermissionService::ATTENDANCE_POLICY_INITIALIZE;
                    $audit['action'] = 'POLICY_INITIALIZED';
                    $audit['permission_change_json'] = json_encode([
                        'schema_version' => 1,
                        'reason' => $initializationReason,
                        'effective_from_local_date' => $effectiveDate,
                    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                    $auditId = $auditTable->insertGetId($audit);
                    $auditReadback = $connection->table('op_rh_v2_m11_configuration_audit')
                        ->where('id', $auditId)->where($audit)->first(['id']);
                    if ($auditReadback === null) throw new RuntimeException('policy_readback_mismatch');
                } else {
                    $auditTable->insert($audit);
                }

                $readback = AttendancePolicyVersion::query()->where('id', (int) $policy->id)
                    ->where('workplace_id', $workplaceId)->lockForUpdate()->first();
                if ($readback === null || $readback->toPolicyArray() !== $policy->toPolicyArray()) {
                    throw new RuntimeException('policy_readback_mismatch');
                }
                $read = $this->readForEffectiveDate($workplaceId, $effectiveDate, $timezone, $todayLocal);
                if (!($read['ok'] ?? false)) throw new RuntimeException('policy_readback_failed');
                return ['ok' => true, 'created' => true, 'policy' => $readback->toPolicyArray(),
                    'current_local_date' => $todayLocal,
                    'next_scheduled_policy' => $read['data']['next_scheduled_policy'] ?? null];
            }, 1);
        } catch (DomainException $exception) {
            return ['ok' => false, 'error' => $exception->getMessage()];
        } catch (Throwable $exception) {
            return ['ok' => false, 'error' => $exception->getMessage() === 'policy_readback_mismatch'
                ? 'policy_readback_mismatch' : 'attendance_policy_write_failed'];
        }
    }

    /** @return array<string,int>|null */
    private static function classificationFrom(?AttendancePolicyVersion $policy): ?array
    {
        if ($policy === null || $policy->early_entry_allowed_minutes === null
            || $policy->duplicate_punch_window_minutes === null || $policy->exit_priority_window_minutes === null) return null;
        return ['early_entry_allowed_minutes' => (int) $policy->early_entry_allowed_minutes,
            'duplicate_punch_window_minutes' => (int) $policy->duplicate_punch_window_minutes,
            'exit_priority_window_minutes' => (int) $policy->exit_priority_window_minutes];
    }

    /** @return array<string,bool>|null */
    private static function rulesFrom(?AttendancePolicyVersion $policy): ?array
    {
        return $policy === null ? null : ($policy->toPolicyArray()['incidence_authorization_rules'] ?? null);
    }

    private static function validClassification(array $classification): bool
    {
        return count($classification) === 3
            && isset($classification['early_entry_allowed_minutes'], $classification['duplicate_punch_window_minutes'], $classification['exit_priority_window_minutes'])
            && is_int($classification['early_entry_allowed_minutes']) && $classification['early_entry_allowed_minutes'] >= 0 && $classification['early_entry_allowed_minutes'] <= 10
            && is_int($classification['duplicate_punch_window_minutes']) && $classification['duplicate_punch_window_minutes'] >= 1 && $classification['duplicate_punch_window_minutes'] <= 10
            && is_int($classification['exit_priority_window_minutes']) && $classification['exit_priority_window_minutes'] >= 30 && $classification['exit_priority_window_minutes'] <= 120;
    }

    private static function validRules(array $rules): bool
    {
        if (count($rules) !== count(self::RULE_TYPES) || array_is_list($rules)) return false;
        foreach (self::RULE_TYPES as $type) if (!array_key_exists($type, $rules) || !is_bool($rules[$type])) return false;
        foreach ($rules as $type => $_) if (!in_array($type, self::RULE_TYPES, true)) return false;
        return true;
    }

    /** @return array{ok:bool,data?:array<string,mixed>,error?:string} */
    public function readForEffectiveDate(int $workplaceId, string $effectiveDate, ?string $timezone = null, ?string $currentLocalDate = null): array
    {
        if ($workplaceId < 1 || !self::isCivilDate($effectiveDate)) return ['ok' => false, 'error' => 'invalid_request'];
        try {
            $timezone ??= $this->timezoneForDate($workplaceId, $effectiveDate);
            if (!self::isIanaTimezone($timezone)) return ['ok' => false, 'error' => 'workplace_timezone_unresolved'];
            $now = ($this->clock)()->setTimezone(new DateTimeZone('UTC'));
            $currentLocalDate ??= $now->setTimezone(new DateTimeZone($timezone))->format('Y-m-d');
            $effective = AttendancePolicyVersion::query()
                ->where('workplace_id', $workplaceId)
                ->where('effective_from_local_date', '<=', $effectiveDate)
                ->orderByDesc('effective_from_local_date')->orderByDesc('policy_version')->first();
            $next = AttendancePolicyVersion::query()
                ->where('workplace_id', $workplaceId)
                ->where('effective_from_local_date', '>', $currentLocalDate)
                ->orderBy('effective_from_local_date')->orderBy('policy_version')->first();
            $latest = AttendancePolicyVersion::query()->where('workplace_id', $workplaceId)
                ->orderByDesc('policy_version')->first();

            return ['ok' => true, 'data' => [
                'workplace_id' => $workplaceId,
                'effective_date' => $effectiveDate,
                'timezone_id' => $timezone,
                'current_local_date' => $currentLocalDate,
                'status' => $effective === null ? 'LEGACY_UNVERSIONED' : 'VERSIONED',
                'policy' => $effective?->toPolicyArray(),
                'next_scheduled_policy' => $next?->toPolicyArray(),
                'latest_scheduled_policy' => $latest?->toPolicyArray(),
                'history' => AttendancePolicyVersion::query()->where('workplace_id', $workplaceId)->orderByDesc('policy_version')->limit(200)->get()->map(static fn($row): array => $row->toPolicyArray())->all(),
            ]];
        } catch (Throwable) {
            return ['ok' => false, 'error' => 'attendance_policy_read_failed'];
        }
    }

    private function timezoneForDate(int $workplaceId, string $date): string
    {
        $rows = Capsule::table('op_rh_v2_localidades_zonas_horarias')
            ->where('id_localidad', $workplaceId)
            ->where('valido_desde', '<=', $date)
            ->where(static function ($query) use ($date): void {
                $query->whereNull('valido_hasta')->orWhere('valido_hasta', '>', $date);
            })->orderBy('valido_desde')->get(['timezone_iana']);
        if ($rows->count() !== 1) throw new DomainException('workplace_timezone_unresolved');
        $timezone = (string) $rows[0]->timezone_iana;
        if (!self::isIanaTimezone($timezone)) throw new DomainException('workplace_timezone_unresolved');
        return $timezone;
    }

    private static function isCivilDate(string $value): bool
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        return $date !== false && $date->format('Y-m-d') === $value;
    }

    private static function isIanaTimezone(string $value): bool
    {
        return $value !== '' && $value === trim($value) && in_array($value, DateTimeZone::listIdentifiers(), true);
    }
}
