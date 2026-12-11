<?php

declare(strict_types=1);

namespace App\Services;

/** Aggregate persisted daily journeys over a payroll period without recalculating attendance. */
final class ChecadorPayrollAttendanceProjection
{
    /** @param list<array{date:string}> $dates @param list<array<string,mixed>> $journeys */
    public static function summarize(array $dates, array $journeys, array $confirmedRestDates = []): array
    {
        if ($dates === [] || count($dates) > 31) throw new \InvalidArgumentException('invalid_period_dates');
        $dateSet = [];
        foreach ($dates as $day) {
            $date = is_array($day) ? (string) ($day['date'] ?? '') : '';
            if (!self::isCivilDate($date) || isset($dateSet[$date])) throw new \InvalidArgumentException('invalid_period_date');
            $dateSet[$date] = true;
        }

        $journeysByDate = [];
        $identity = null;
        foreach ($journeys as $journey) {
            if (!is_array($journey)) throw new \InvalidArgumentException('invalid_journey');
            $worker = (int) ($journey['context']['id_personal'] ?? 0);
            $workplace = (int) ($journey['context']['id_estacion'] ?? 0);
            $date = (string) ($journey['context']['fecha_local'] ?? '');
            if ($worker < 1 || $workplace < 1 || !isset($dateSet[$date])) throw new \InvalidArgumentException('journey_outside_period');
            $currentIdentity = [$worker, $workplace];
            if ($identity !== null && $identity !== $currentIdentity) throw new \InvalidArgumentException('mixed_journey_identity');
            $identity = $currentIdentity;
            $journeysByDate[$date][] = $journey;
        }

        $restSet = array_fill_keys(array_filter($confirmedRestDates, static fn(mixed $date): bool => is_string($date) && isset($dateSet[$date])), true);
        $days = [];
        $total = 0;
        $confirmedDays = 0;
        foreach (array_keys($dateSet) as $date) {
            $monday = ChecadorWeeklyScheduleService::monday($date);
            if ($monday === null) throw new \InvalidArgumentException('invalid_period_date');
            $projection = ChecadorWeeklyAttendanceProjection::summarize(
                $monday,
                $journeysByDate[$date] ?? [],
                isset($restSet[$date]) ? [$date] : []
            );
            $day = $projection['days'][$date] ?? ['status' => 'unavailable', 'journey' => null, 'seconds' => null];
            $days[$date] = $day;
            if (is_int($day['seconds'] ?? null) && $day['seconds'] >= 0) {
                $total += $day['seconds'];
                $confirmedDays++;
            }
        }

        $complete = $confirmedDays === count($dateSet);
        return [
            'days' => $days,
            'total_seconds' => $complete ? $total : null,
            'partial_seconds' => !$complete && $confirmedDays > 0 ? $total : null,
            'confirmed_days' => $confirmedDays,
            'period_days' => count($dateSet),
        ];
    }

    private static function isCivilDate(string $date): bool
    {
        if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date) !== 1) return false;
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, new \DateTimeZone('UTC'));
        return $parsed instanceof \DateTimeImmutable && $parsed->format('Y-m-d') === $date
            && !array_filter(\DateTimeImmutable::getLastErrors() ?: []);
    }
}
