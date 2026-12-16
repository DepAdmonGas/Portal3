<?php

declare(strict_types=1);

namespace App\Models\Operativo;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** Append-only M11 attendance-policy version stored in the authorized V2 table. */
final class AttendancePolicyVersion extends Model
{
    protected $table = 'op_rh_v2_attendance_policy_versions';
    public $timestamps = false;

    protected $fillable = [
        'workplace_id', 'policy_version', 'effective_from_local_date', 'timezone_id',
        'retardo_tolerance_minutes', 'incidence_deadline_days', 'early_entry_allowed_minutes',
        'duplicate_punch_window_minutes', 'exit_priority_window_minutes', 'actor_portal_user_id',
        'source', 'idempotency_key', 'incidence_authorization_rules_json',
    ];

    protected $casts = [
        'id' => 'integer', 'workplace_id' => 'integer', 'policy_version' => 'integer',
        'retardo_tolerance_minutes' => 'integer', 'incidence_deadline_days' => 'integer',
        'possible_absence_threshold_minutes' => 'integer',
        'early_entry_allowed_minutes' => 'integer', 'duplicate_punch_window_minutes' => 'integer',
        'exit_priority_window_minutes' => 'integer',
        'actor_portal_user_id' => 'integer',
    ];

    protected function performUpdate(Builder $query)
    {
        throw new LogicException('Attendance policy history is append-only; corrections require a new prospective version.');
    }

    protected function performDeleteOnModel()
    {
        throw new LogicException('Attendance policy history is append-only and cannot be deleted.');
    }

    /** @return array<string,mixed> */
    public function toPolicyArray(): array
    {
        return [
            'id' => (int) $this->id,
            'workplace_id' => (int) $this->workplace_id,
            'policy_version' => (int) $this->policy_version,
            'effective_from_local_date' => (string) $this->effective_from_local_date,
            'timezone_id' => (string) $this->timezone_id,
            'retardo_tolerance_minutes' => (int) $this->retardo_tolerance_minutes,
            'possible_absence_threshold_minutes' => $this->possible_absence_threshold_minutes === null
                ? null : (int) $this->possible_absence_threshold_minutes,
            'incidence_deadline_days' => (int) $this->incidence_deadline_days,
            'early_entry_allowed_minutes' => $this->early_entry_allowed_minutes,
            'duplicate_punch_window_minutes' => $this->duplicate_punch_window_minutes,
            'exit_priority_window_minutes' => $this->exit_priority_window_minutes,
            'incidence_authorization_rules' => self::decodeIncidenceAuthorizationRules(
                $this->incidence_authorization_rules_json ?? null
            ),
            'actor_portal_user_id' => (int) $this->actor_portal_user_id,
            'source' => (string) $this->source,
            'created_at_utc' => (string) $this->created_at_utc,
        ];
    }

    /** Active incidence authorization rule keys required on every policy version. */
    public const ACTIVE_RULE_TYPES = [
        'AUTHORIZED_LATENESS', 'AUTHORIZED_EARLY_DEPARTURE', 'VACATION',
        'PERMISSION', 'DISABILITY',
    ];

    /** Canonical rule keys including retired OFFICIAL_MISSION for historical policy versions. */
    public const HISTORICAL_RULE_TYPES = [
        'AUTHORIZED_LATENESS', 'AUTHORIZED_EARLY_DEPARTURE', 'VACATION',
        'PERMISSION', 'DISABILITY', 'OFFICIAL_MISSION',
    ];

    /** Return canonical active (5-rule) or historical (6-rule) maps; malformed history fails closed. */
    private static function decodeIncidenceAuthorizationRules(mixed $json): ?array
    {
        if (!is_string($json) || $json === '') return null;
        $rules = json_decode($json, true);
        if (!is_array($rules) || array_is_list($rules)) return null;
        $count = count($rules);
        if ($count !== count(self::ACTIVE_RULE_TYPES) && $count !== count(self::HISTORICAL_RULE_TYPES)) return null;
        foreach (self::ACTIVE_RULE_TYPES as $type) {
            if (!array_key_exists($type, $rules) || !is_bool($rules[$type])) return null;
        }
        foreach ($rules as $type => $value) {
            if (!in_array($type, self::HISTORICAL_RULE_TYPES, true) || !is_bool($value)) return null;
        }
        return $rules;
    }
}
