<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/** Projects only the API's explicit P3-H role and segment metadata. */
final class ChecadorAttendanceProjection
{
    /** Require the current persisted M06 application, not merely an ACTIVE M06 revision. */
    public static function hasEffectiveAuthorizedLateness(array $incidences, array $automaticLateness, int $workerId, int $workplaceId, string $date): bool
    {
        $latenessStatus = strtoupper(trim((string) ($automaticLateness['status'] ?? '')));
        $policyId = filter_var($automaticLateness['policy_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($workerId < 1 || $workplaceId < 1 || !self::isCivilDate($date)
            || !in_array($latenessStatus, ['RETARDO', 'PROVISIONAL'], true)
            || $policyId === false || ($automaticLateness['m06_justified'] ?? null) !== true) return false;

        foreach ($incidences as $item) {
            if (!is_array($item)) continue;
            $range = is_array($item['date_range'] ?? null) ? $item['date_range'] : [];
            $start = $item['start_date'] ?? $range['start_date'] ?? null;
            $end = $item['end_date'] ?? $range['end_date'] ?? null;
            $currentRevision = filter_var($item['current_revision'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $revisions = is_array($item['revisions'] ?? null) ? $item['revisions'] : [];
            $scope = $item['scope'] ?? null;
            $activeRevision = null;
            foreach ($revisions as $revision) {
                if (is_array($revision) && (int) ($revision['revision_number'] ?? 0) === $currentRevision) {
                    $activeRevision = $revision;
                    break;
                }
            }
            if ((int) ($item['worker_id'] ?? 0) === $workerId
                && (int) ($item['workplace_id'] ?? 0) === $workplaceId
                && ($item['category'] ?? null) === 'AUTHORIZED_LATENESS'
                && ($item['current_status'] ?? $item['status'] ?? null) === 'ACTIVE'
                && $currentRevision !== false && is_array($activeRevision)
                && ($activeRevision['status'] ?? null) === 'ACTIVE'
                && (int) ($activeRevision['policy_id'] ?? 0) === $policyId
                && in_array($scope, ['WORKER', 'WORKPLACE'], true)
                && is_string($start) && self::isCivilDate($start) && $start <= $date
                && is_string($end) && self::isCivilDate($end) && $end >= $date) return true;
        }
        return false;
    }

    /** Map only persisted administrative/M11 effects into concise user-facing labels. */
    public static function administrativeEffectLabels(array $row): array
    {
        $evaluation = is_array($row['administrative_evaluation'] ?? null) ? $row['administrative_evaluation'] : [];
        $lateness = is_array($row['automatic_lateness'] ?? null) ? $row['automatic_lateness'] : [];
        $labels = [];
        $evaluationStatus = strtoupper(trim((string) ($evaluation['status'] ?? '')));
        foreach ([
            'PERMISSION_APPLIED' => 'Permiso aplicado',
            'VACATION_APPLIED' => 'Vacaciones aplicadas',
            'DISABILITY_APPLIED' => 'Incapacidad aplicada',
        ] as $status => $label) {
            if ($evaluationStatus === $status) $labels[] = $label;
        }
        $latenessStatus = strtoupper(trim((string) ($lateness['status'] ?? '')));
        $indicator = strtoupper(trim((string) ($lateness['provisional_indicator'] ?? '')));
        if ($latenessStatus === 'RETARDO') {
            $labels[] = !empty($lateness['justified']) ? 'Retardo justificado' : 'Retardo';
        } elseif ($latenessStatus === 'PROVISIONAL' && $indicator === 'POSIBLE_RETARDO') {
            $labels[] = 'Posible retardo';
        } elseif ($latenessStatus === 'PROVISIONAL' && $indicator === 'SIN_POSIBLE_RETARDO') {
            $labels[] = 'Dentro de tolerancia';
        }
        if (($row['authorized_early_departure'] ?? null) === true) $labels[] = 'Salida justificada';
        return array_values(array_unique($labels));
    }

    /** Keep protected or unresolved daily states ahead of administrative overlays in P03. */
    public static function weeklyAdministrativeStatusLabel(array $row): ?string
    {
        if (in_array((string) ($row['status'] ?? ''), [
            'ambiguous', 'review', 'pending_review', 'journey_unavailable', 'punches_unavailable',
            'calculation_unavailable', 'day_off_recorded', 'day_off_marked', 'unscheduled_marked',
        ], true)) return null;
        $evaluation = is_array($row['administrative_evaluation'] ?? null) ? $row['administrative_evaluation'] : [];
        $evaluationStatus = strtoupper(trim((string) ($evaluation['status'] ?? '')));
        $humanStatus = strtoupper(trim((string) ($evaluation['human_review_status'] ?? '')));
        if ($evaluationStatus === 'FALTA' && $humanStatus !== 'REVIEWED_REJECTED') return 'Falta registrada';
        if ($evaluationStatus === 'REVIEW_REQUIRED' || $humanStatus === 'PENDING_REVIEW') return null;
        $labels = self::administrativeEffectLabels($row);
        return $labels === [] ? null : implode(' · ', $labels);
    }

    /** Describe only associations validated against the current persisted P1. */
    public static function recognizedAttendance(?array $journey, array $slots, string $status, ?int $now = null): ?string
    {
        if (!is_array($journey) || ($journey['pairing_current_status'] ?? '') !== 'ready'
            || !is_array($journey['pairing']['segments'] ?? null)
            || in_array($status, ['ambiguous', 'review', 'pending_review'], true)) return null;
        $snapshot = json_decode((string) ($journey['schedule']['payload_segmentos_json'] ?? ''), true);
        if (!is_array($snapshot) || ($journey['schedule']['estado_jornada'] ?? '') !== 'SCHEDULED') return null;
        $required = [];
        foreach ($snapshot as $segment) {
            if (!is_array($segment)) return null;
            if (strtoupper((string) ($segment['tipo_segmento'] ?? '')) !== 'WORK') continue;
            $ordinal = (int) ($segment['ordinal'] ?? $segment['ordinal_segmento'] ?? 0);
            if ($ordinal < 1 || $ordinal > 2 || isset($required[$ordinal])) return null;
            $required[$ordinal] = true;
        }
        if ($required === []) return null;
        $p1Segments = [];
        foreach ($journey['pairing']['segments'] as $segment) {
            $ordinal = (int) ($segment['ordinal'] ?? 0);
            if (isset($p1Segments[$ordinal]) || str_contains(strtoupper((string) ($segment['status'] ?? '')), 'AMBIGUOUS')) return 'pending_review';
            $p1Segments[$ordinal] = true;
        }
        $entries = 0; $exits = 0;
        foreach (array_keys($required) as $ordinal) {
            if (!isset($p1Segments[$ordinal])) return 'pending_review';
            foreach (['ENTRY', 'EXIT'] as $role) {
                $slot = $slots[$role . ':' . $ordinal] ?? null;
                if (!is_array($slot) || !empty($slot['ambiguous'])) return 'pending_review';
                if (is_array($slot['event'] ?? null)) { if ($role === 'ENTRY') $entries++; else $exits++; }
            }
        }
        if ($entries === count($required) && $exits === count($required)) return 'entry_exit_recorded';
        if ($entries === 0 && $exits === 0) return null;
        if ($entries > 0 && $exits < count($required)) {
            $end = (string) ($journey['schedule']['scheduled_end_utc'] ?? '');
            if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $end)) return 'pending_review';
            $timestamp = strtotime($end . ' UTC');
            return $timestamp !== false && ($now ?? time()) < $timestamp ? 'exit_pending' : 'pending_review';
        }
        return 'pending_review';
    }
    /** Present signed persisted J2 segment deltas without applying attendance policy. */
    public static function factualScheduleDifferences(?array $journey): array
    {
        $facts = [];
        foreach (is_array($journey['calculation']['segments'] ?? null) ? $journey['calculation']['segments'] : [] as $segment) {
            if (!is_array($segment)) continue;
            foreach (['delta_llegada_segundos' => 'Llegada', 'delta_salida_segundos' => 'Salida'] as $field => $label) {
                $value = $segment[$field] ?? null;
                if (!is_int($value) && !(is_string($value) && preg_match('/^-?\d+$/D', $value))) continue;
                $seconds = (int) $value;
                if (($field === 'delta_llegada_segundos' && $seconds <= 0)
                    || ($field === 'delta_salida_segundos' && $seconds >= 0)) continue;
                $absolute = abs($seconds);
                $duration = intdiv($absolute, 60) . ' min';
                if ($absolute % 60 !== 0) $duration .= ' ' . ($absolute % 60) . ' s';
                $facts[] = $label . ' ' . ($seconds > 0 ? '+' : '−') . $duration;
            }
        }
        return $facts;
    }

    /** Select the latest authorized evaluation only when it consumed the current J2. */
    public static function currentAdministrativeEvaluation(array $items, array $journey): ?array
    {
        $journeyId = (int) ($journey['id'] ?? 0);
        $calculationId = (int) ($journey['calculation']['id'] ?? 0);
        if ($journeyId < 1 || $calculationId < 1) return null;
        $latest = null;
        $seen = [];
        foreach ($items as $item) {
            if (!is_array($item) || (int) ($item['journey_id'] ?? 0) !== $journeyId) continue;
            $revision = (int) ($item['revision'] ?? 0);
            if ($revision < 1 || isset($seen[$revision])) return null;
            $seen[$revision] = true;
            if ($latest === null || $revision > (int) $latest['revision']) $latest = $item;
        }
        return $latest !== null && (int) ($latest['calculation_id'] ?? 0) === $calculationId ? $latest : null;
    }

    /**
     * Present only the persisted P1/P2 outcome. P1 completeness/review states
     * take precedence over a calculated P2 row so a partial pairing is never
     * shown as an unqualified successful evaluation.
     */
    public static function persistedJourneyStatus(array $journey): string
    {
        $pairing = strtoupper(trim((string) ($journey['p1_status'] ?? '')));
        $calculation = strtoupper(trim((string) ($journey['p2_status'] ?? '')));
        $pairingCurrent = strtolower(trim((string) ($journey['pairing_current_status'] ?? '')));

        if (in_array($pairing, ['AMBIGUOUS_PAIRING'], true) || $calculation === 'AMBIGUOUS') {
            return 'ambiguous';
        }
        if ($pairing === 'PENDING_REVIEW' || $calculation === 'PENDING_REVIEW') return 'pending_review';
        if (in_array($pairing, ['WORKPLACE_MISMATCH', 'REVIEW_REQUIRED'], true)
            || in_array($calculation, ['WORKPLACE_MISMATCH', 'REVIEW_REQUIRED'], true)) {
            return 'review';
        }
        if ($pairingCurrent === 'ready' && $pairing !== '' && $calculation === '') return 'calculation_pending';
        if (in_array($pairing, [
            'PARTIAL_MISSING_IN', 'PARTIAL_MISSING_OUT', 'UNMATCHED_NO_PUNCHES', 'PENDING_SYNC_COMPLETION',
        ], true) || in_array($calculation, [
            'PARTIAL_DATA', 'PENDING_SYNC', 'PENDING_SYNC_COMPLETION', 'UNKNOWN_SCHEDULE',
            'PARTIAL_MISSING_IN', 'PARTIAL_MISSING_OUT', 'UNSCHEDULED_RECORDED', 'UNMATCHED_NO_PUNCHES',
        ], true)) {
            return 'incomplete';
        }
        if ($calculation === 'DAY_OFF_RECORDED') return 'day_off_recorded';
        if ($calculation === 'CALCULATED') return 'evaluated';
        if ($pairingCurrent === 'missing') return 'journey_not_evaluated';
        if ($calculation === '') return 'calculation_unavailable';

        return 'unknown';
    }

    /** @return array<string,mixed> */
    public static function workerRow(array $profile, array $events, ?array $journey, ?string $timezone): array
    {
        $slots = [
            'ENTRY:1' => null,
            'EXIT:1' => null,
            'ENTRY:2' => null,
            'EXIT:2' => null,
        ];
        $duplicates = [];
        $extra = [];
        $classifiedIds = [];
        $slotEvents = is_array($journey['persisted_pairing_events'] ?? null)
            ? $journey['persisted_pairing_events']
            : (is_array($journey['evaluated_raw_events'] ?? null)
            ? $journey['evaluated_raw_events']
            : []);
        $evaluatedEvents = is_array($journey['evaluated_raw_events'] ?? null)
            ? $journey['evaluated_raw_events']
            : [];
        $ambiguousPersistedJourney = is_array($journey)
            && (strtoupper((string) ($journey['journey_status'] ?? '')) === 'AMBIGUOUS_PAIRING'
                || self::persistedJourneyStatus($journey) === 'ambiguous');

        // Preserve the complete stable snapshot even when Journey has not
        // been evaluated for this worker/page. P3-H role metadata is the only
        // source for slots; raw events without it remain visible as pending.
        $sourceEvents = [];
        foreach ($events as $index => $event) {
            if (!is_array($event)) continue;
            $sourceEvents[self::eventKey($event, 'raw-' . $index)] = $event;
        }
        foreach ($slotEvents as $index => $event) {
            if (!is_array($event)) continue;
            $eventKey = self::eventKey($event, 'pairing-' . $index);
            if (!isset($sourceEvents[$eventKey])) {
                $sourceEvents[$eventKey] = $event;
            } else {
                // Keep raw provenance while taking classification only from P1.
                unset($sourceEvents[$eventKey]['pairing_role'], $sourceEvents[$eventKey]['segment_ordinal']);
                if (array_key_exists('pairing_role', $event)) $sourceEvents[$eventKey]['pairing_role'] = $event['pairing_role'];
                if (array_key_exists('segment_ordinal', $event)) $sourceEvents[$eventKey]['segment_ordinal'] = $event['segment_ordinal'];
            }
        }

        // Keep the earliest persisted event available separately from J1 slot
        // associations. Callers may show it as observed evidence when no
        // schedule/association exists, without presenting it as a classified
        // ENTRY or changing the canonical pairing.
        $firstObserved = null;
        $firstObservedTimestamp = null;
        $ambiguousFirstObserved = false;
        foreach ($sourceEvents as $event) {
            $occurredAt = trim((string) ($event['ocurrido_at_utc'] ?? $event['captured_at_utc'] ?? ''));
            if ($occurredAt === '') continue;
            try {
                $occurred = new DateTimeImmutable($occurredAt, new DateTimeZone('UTC'));
                $local = self::localTime($event, $timezone);
                if ($local === null) continue;
                $event['local_time'] = is_array($event['local_time'] ?? null) ? $event['local_time'] : $local;
                $timestamp = $occurred->getTimestamp();
                if ($firstObservedTimestamp === null || $timestamp < $firstObservedTimestamp) {
                    $firstObservedTimestamp = $timestamp;
                    $firstObserved = ['event' => $event, 'local' => $local];
                    $ambiguousFirstObserved = false;
                } elseif ($timestamp === $firstObservedTimestamp) {
                    $ambiguousFirstObserved = true;
                }
            } catch (Throwable) {
                continue;
            }
        }
        if ($ambiguousFirstObserved) $firstObserved = null;

        foreach ($ambiguousPersistedJourney ? [] : $slotEvents as $event) {
            if (!is_array($event)) {
                continue;
            }
            $role = $event['pairing_role'] ?? null;
            $ordinal = $event['segment_ordinal'] ?? null;
            $key = is_string($role) && is_int($ordinal) && $ordinal > 0 ? $role . ':' . $ordinal : null;
            $eventKey = self::eventKey($event, 'pairing-' . count($classifiedIds));
            if ($key !== null && array_key_exists($key, $slots)) {
                if ($slots[$key] === null) {
                    $slots[$key] = $sourceEvents[$eventKey] ?? $event;
                    $classifiedIds[$eventKey] = true;
                } else {
                    $duplicates[$key] = true;
                }
                continue;
            }
        }

        foreach ($sourceEvents as $eventKey => $event) {
            if (!isset($classifiedIds[$eventKey])) {
                if (!is_array($event['local_time'] ?? null)) $event['local_time'] = self::localTime($event, $timezone);
                if ($ambiguousPersistedJourney) {
                    $nonDirectionalRole = strtoupper(trim((string) ($event['pairing_role'] ?? '')));
                    if (!in_array($nonDirectionalRole, ['SURPLUS', 'UNMATCHED'], true)) {
                        unset($event['pairing_role'], $event['segment_ordinal']);
                    }
                }
                $extra[] = $event;
            }
        }

        $observedCount = count($sourceEvents);
        $journeyStatus = (string) ($journey['journey_status'] ?? 'UNKNOWN');
        if ($journey === null) {
            $status = $observedCount === 0 ? 'no_observed_event' : 'classification_pending';
        } elseif (count($duplicates) > 0 || $journeyStatus === 'AMBIGUOUS_PAIRING'
            || (is_array($journey) && self::persistedJourneyStatus($journey) === 'ambiguous')) {
            $status = 'ambiguous';
        } elseif ($journeyStatus === 'REVIEW_REQUIRED'
            || (is_array($journey) && self::persistedJourneyStatus($journey) === 'review')) {
            $status = 'review';
        } elseif (is_array($journey)
            && (array_key_exists('p1_status', $journey)
                || array_key_exists('p2_status', $journey)
                || array_key_exists('pairing_current_status', $journey))) {
            $status = self::persistedJourneyStatus($journey);
        } elseif (in_array($journeyStatus, ['CALCULATED', 'EVALUATED'], true) && $observedCount > 0) {
            $status = 'evaluated';
        } elseif (in_array($journeyStatus, ['DATA_INCOMPLETE', 'PARTIAL_DATA', 'PENDING_SYNC', 'UNKNOWN_SCHEDULE', 'UNSCHEDULED_RECORDED', 'UNMATCHED_NO_PUNCHES'], true)) {
            $status = 'incomplete';
        } elseif (in_array($journeyStatus, ['AMBIGUOUS', 'AMBIGUOUS_PAIRING'], true)) {
            $status = 'ambiguous';
        } elseif (in_array($journeyStatus, ['WORKPLACE_MISMATCH', 'REVIEW_REQUIRED'], true)) {
            $status = 'review';
        } else {
            $status = 'unknown';
        }

        $renderedSlots = [];
        foreach ($slots as $key => $event) {
            $renderedSlots[$key] = [
                'event' => $event,
                'ambiguous' => isset($duplicates[$key]),
                'time_local' => $event === null ? null : self::localTime($event, $timezone),
                'event_reference' => $event === null ? null : (string) ($event['id_evento'] ?? $event['event_uuid'] ?? $event['id'] ?? ''),
            ];
        }

        return [
            'worker_id' => (int) ($profile['worker_id'] ?? 0),
            'full_name' => (string) ($profile['full_name'] ?? 'Nombre no disponible'),
            'employee_number' => $profile['employee_number'] ?? null,
            'observed_count' => $observedCount,
            'first_observed_event' => $firstObserved === null ? null : [
                'event' => $firstObserved['event'],
                'time_local' => $firstObserved['local'],
            ],
            'evaluated' => is_array($journey) && is_bool($journey['evaluated'] ?? null) ? $journey['evaluated'] : null,
            'evaluated_raw_event_count' => is_array($journey) && is_int($journey['evaluated_raw_event_count'] ?? null)
                ? $journey['evaluated_raw_event_count'] : null,
            'evaluated_raw_events' => is_array($journey) && is_array($journey['evaluated_raw_events'] ?? null)
                ? $journey['evaluated_raw_events'] : null,
            'persisted_pairing_subset' => is_array($journey) && ($journey['persisted_pairing_subset'] ?? false) === true,
            'recognized_attendance' => self::recognizedAttendance($journey, $renderedSlots, $status),
            'p1_coverage_status' => $journey['source_evidence']['level2_status'] ?? null,
            'slots' => $renderedSlots,
            'additional_events' => $extra,
            'status' => $status,
            'journey_status' => $journeyStatus,
            'no_absence_inference' => true,
        ];
    }

    private static function eventKey(array $event, string $fallback): string
    {
        foreach (['event_uuid', 'id_evento', 'id'] as $field) {
            if (is_string($event[$field] ?? null) && trim($event[$field]) !== '') {
                return 'event:' . trim($event[$field]);
            }
        }
        $encoded = json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $encoded === false ? 'fallback:' . $fallback : 'payload:' . hash('sha256', $encoded);
    }

    private static function isCivilDate(string $date): bool
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
        return $parsed !== false && $parsed->format('Y-m-d') === $date
            && !array_filter(DateTimeImmutable::getLastErrors() ?: []);
    }

    /** Format an already-resolved event timezone; callers must resolve it from an authorized source. */
    public static function localTime(array $event, ?string $timezone): ?array
    {
        $utcValue = $event['ocurrido_at_utc'] ?? $event['captured_at_utc'] ?? null;
        if (!is_string($utcValue) || !ChecadorOperationalPeriod::isIanaTimezone($timezone)) {
            return null;
        }
        try {
            $local = (new DateTimeImmutable($utcValue, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone($timezone));
            return ['time' => $local->format('H:i'), 'time_seconds' => $local->format('H:i:s'), 'date' => $local->format('Y-m-d'), 'utc' => $utcValue];
        } catch (Throwable) {
            return null;
        }
    }
}
