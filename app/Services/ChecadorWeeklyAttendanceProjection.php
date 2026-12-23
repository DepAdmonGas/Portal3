<?php

declare(strict_types=1);

namespace App\Services;

/** Groups already authorized C01 projections; it does not determine attendance. */
final class ChecadorWeeklyAttendanceProjection
{
    /** @return array{days:array<string,array>,total_seconds:?int} */
    public static function summarize(string $monday, array $journeys, array $confirmedRestDates = []): array
    {
        $dates = ChecadorWeeklyScheduleService::dates($monday);
        if (count($dates) !== 7 || ChecadorWeeklyScheduleService::monday($monday) !== $monday) {
            throw new \InvalidArgumentException('invalid_week');
        }
        $days = [];
        $identity = null;
        foreach ($dates as $date) $days[(string) $date['date']] = [];
        foreach ($journeys as $journey) {
            if (!is_array($journey)) throw new \InvalidArgumentException('invalid_journey');
            $worker = (int) ($journey['context']['id_personal'] ?? 0);
            $workplace = (int) ($journey['context']['id_estacion'] ?? 0);
            if ($worker < 1 || $workplace < 1) throw new \InvalidArgumentException('invalid_journey_identity');
            $currentIdentity = [$worker, $workplace];
            if ($identity !== null && $identity !== $currentIdentity) throw new \InvalidArgumentException('mixed_journey_identity');
            $identity = $currentIdentity;
            $date = (string) ($journey['context']['fecha_local'] ?? '');
            if (!array_key_exists($date, $days)) throw new \InvalidArgumentException('journey_outside_week');
            $days[$date][] = $journey;
        }
        $total = 0;
        $confirmedDays = 0;
        $complete = true;
        foreach ($days as $date => $items) {
            if ($items === [] && in_array($date, $confirmedRestDates, true)) {
                $days[$date] = ['status' => 'rest', 'journey' => null, 'seconds' => 0];
                $confirmedDays++;
                continue;
            }
            if (count($items) !== 1) {
                $days[$date] = ['status' => count($items) === 0 ? 'unavailable' : 'ambiguous', 'journey' => null, 'seconds' => null];
                $complete = false;
                continue;
            }
            $journey = $items[0];
            $status = ChecadorAttendanceProjection::persistedJourneyStatus($journey);
            $seconds = $journey['calculation']['segundos_trabajados_totales'] ?? null;
            $confirmed = $status === 'evaluated' && ($journey['pairing_current_status'] ?? '') === 'ready'
                && in_array(strtoupper((string) ($journey['p1_status'] ?? '')), ['EXACT_PAIR', 'PAIRED'], true)
                && is_int($seconds) && $seconds >= 0;
            $confirmed = $confirmed || ($status === 'day_off_recorded'
                && ($journey['pairing_current_status'] ?? '') === 'ready' && $seconds === 0);
            $days[$date] = ['status' => $status, 'journey' => $journey, 'seconds' => $confirmed ? $seconds : null];
            if ($confirmed) { $total += $seconds; $confirmedDays++; }
            else $complete = false;
        }
        return ['days' => $days, 'total_seconds' => $complete ? $total : null,
            'partial_seconds' => !$complete && $confirmedDays > 0 ? $total : null];
    }
}
