<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;

/** Single period resolver for Checador; legacy dates keep RecibosNominaService calendars. */
final class ChecadorPayrollPeriodService
{
    private const WEEKDAYS = [
        1 => ['LUNES', 'Lun'], 2 => ['MARTES', 'Mar'], 3 => ['MIERCOLES', 'Mié'],
        4 => ['JUEVES', 'Jue'], 5 => ['VIERNES', 'Vie'], 6 => ['SABADO', 'Sáb'],
        7 => ['DOMINGO', 'Dom'],
    ];

    /** @return array<string,mixed>|null */
    public static function currentForDate(int $localityId, string $localDate): ?array
    {
        $resolution = self::resolutionForDate($localityId, $localDate);
        return ($resolution['status'] ?? '') === 'resolved' && is_array($resolution['period'] ?? null)
            ? $resolution['period'] : null;
    }

    /** Resolve an explicitly requested report cadence without borrowing the locality's configured cadence. */
    public static function currentForCadence(int $localityId, string $cadence, string $localDate): ?array
    {
        $date = self::parseDate($localDate);
        if ($localityId < 1 || $date === null || !in_array($cadence, [
            ChecadorPayrollPeriodConfigurationService::WEEKLY,
            ChecadorPayrollPeriodConfigurationService::FORTNIGHTLY,
        ], true)) return null;

        $candidate = null;
        if ($cadence === ChecadorPayrollPeriodConfigurationService::WEEKLY) {
            $year = (int) $date->format('Y');
            for ($periodYear = max(1, $year - 1); $periodYear <= min(9998, $year + 1); $periodYear++) {
                $total = RecibosNominaService::getTotalSemanasPeriodo($periodYear);
                for ($number = 1; $number <= $total; $number++) {
                    $period = self::buildPeriod($localityId, $cadence, $periodYear, $number);
                    if ($period !== null && $localDate >= $period['start_date'] && $localDate <= $period['end_date']) {
                        $candidate = $period;
                        break 2;
                    }
                }
            }
        } else {
            $year = (int) $date->format('Y');
            $number = (((int) $date->format('n') - 1) * 2) + ((int) $date->format('j') <= 15 ? 1 : 2);
            $candidate = self::buildPeriod($localityId, $cadence, $year, $number);
        }

        return $candidate === null ? null : self::markExplicitCadence($candidate);
    }

    /** Resolve a numbered report period for an explicitly requested cadence. */
    public static function byCadenceNumber(int $localityId, string $cadence, int $year, int $number): ?array
    {
        if ($localityId < 1 || !in_array($cadence, [
            ChecadorPayrollPeriodConfigurationService::WEEKLY,
            ChecadorPayrollPeriodConfigurationService::FORTNIGHTLY,
        ], true)) return null;
        $period = self::buildPeriod($localityId, $cadence, $year, $number);
        return $period === null ? null : self::markExplicitCadence($period);
    }

    /** Navigate an explicit report cadence without switching to the locality's payroll configuration. */
    public static function adjacentForCadence(array $period, int $direction): ?array
    {
        if (!in_array($direction, [-1, 1], true)) return null;
        $localityId = (int) ($period['locality_id'] ?? 0);
        $cadence = ($period['type'] ?? '') === 'week'
            ? ChecadorPayrollPeriodConfigurationService::WEEKLY
            : (($period['type'] ?? '') === 'fortnight' ? ChecadorPayrollPeriodConfigurationService::FORTNIGHTLY : '');
        $boundary = $direction < 0 ? (string) ($period['start_date'] ?? '') : (string) ($period['end_date'] ?? '');
        $date = self::parseDate($boundary);
        if ($localityId < 1 || $date === null || $cadence === '') return null;
        return self::currentForCadence($localityId, $cadence, $date->modify($direction < 0 ? '-1 day' : '+1 day')->format('Y-m-d'));
    }

    /** @return array{status:string,message:string,period:?array,configuration:array<string,mixed>} */
    public static function resolutionForDate(int $localityId, string $localDate): array
    {
        $date = self::parseDate($localDate);
        if ($localityId < 1 || $date === null) {
            return ['status' => 'invalid_request', 'message' => 'La localidad o fecha no es válida.', 'period' => null, 'configuration' => []];
        }
        $configuration = ChecadorPayrollPeriodConfigurationService::resolveForDate($localityId, $localDate);
        $cadence = $configuration['cadence'] ?? null;
        if (!in_array($cadence, [ChecadorPayrollPeriodConfigurationService::WEEKLY, ChecadorPayrollPeriodConfigurationService::FORTNIGHTLY], true)) {
            return [
                'status' => $configuration['status'] ?? 'unavailable',
                'message' => (string) ($configuration['message'] ?? 'No fue posible confirmar la periodicidad.'),
                'period' => null,
                'configuration' => $configuration,
            ];
        }

        $year = (int) $date->format('Y');
        $candidate = null;
        if ($cadence === ChecadorPayrollPeriodConfigurationService::WEEKLY) {
            for ($periodYear = max(1, $year - 1); $periodYear <= min(9998, $year + 1); $periodYear++) {
                $total = RecibosNominaService::getTotalSemanasPeriodo($periodYear);
                for ($number = 1; $number <= $total; $number++) {
                    $period = self::buildPeriod($localityId, ChecadorPayrollPeriodConfigurationService::WEEKLY, $periodYear, $number);
                    if ($period !== null && $localDate >= $period['start_date'] && $localDate <= $period['end_date']) {
                        $candidate = $period;
                        break 2;
                    }
                }
            }
        } else {
            $number = (((int) $date->format('n') - 1) * 2) + ((int) $date->format('j') <= 15 ? 1 : 2);
            $candidate = self::buildPeriod($localityId, ChecadorPayrollPeriodConfigurationService::FORTNIGHTLY, $year, $number);
        }

        if ($candidate === null || !self::periodFitsConfiguration($candidate, $configuration)) {
            return ['status' => 'unavailable', 'message' => 'No se pudo resolver un periodo completo dentro de la vigencia configurada.', 'period' => null, 'configuration' => $configuration];
        }
        $candidate['configuration_source'] = (string) ($configuration['source'] ?? 'none');
        $candidate['configuration_status'] = (string) ($configuration['status'] ?? 'unavailable');
        $candidate['configuration_revision'] = $configuration['revision_no'] ?? null;
        $candidate['configuration_effective_from'] = $configuration['effective_from'] ?? null;
        $candidate['configuration_effective_to_exclusive'] = $configuration['effective_to_exclusive'] ?? null;
        return [
            'status' => 'resolved',
            'message' => (string) ($configuration['message'] ?? ''),
            'period' => $candidate,
            'configuration' => $configuration,
        ];
    }

    /** @return array<string,mixed>|null */
    public static function byNumber(int $localityId, int $year, int $number): ?array
    {
        if ($localityId < 1 || $year < 1 || $year > 9998 || $number < 1) return null;
        foreach ([ChecadorPayrollPeriodConfigurationService::WEEKLY, ChecadorPayrollPeriodConfigurationService::FORTNIGHTLY] as $cadence) {
            $period = self::buildPeriod($localityId, $cadence, $year, $number);
            if ($period === null) continue;
            $configuration = ChecadorPayrollPeriodConfigurationService::resolveForDate($localityId, $period['start_date']);
            if (($configuration['cadence'] ?? null) !== $cadence || !self::periodFitsConfiguration($period, $configuration)) continue;
            $period['configuration_source'] = (string) ($configuration['source'] ?? 'none');
            $period['configuration_status'] = (string) ($configuration['status'] ?? 'unavailable');
            $period['configuration_revision'] = $configuration['revision_no'] ?? null;
            $period['configuration_effective_from'] = $configuration['effective_from'] ?? null;
            $period['configuration_effective_to_exclusive'] = $configuration['effective_to_exclusive'] ?? null;
            return $period;
        }
        return null;
    }

    /** The first date shared by the Thursday weekly boundary and 1/16 quincena boundaries. */
    public static function nextCompatibleTransitionDate(string $afterDate, int $maxDays = 400): ?string
    {
        $date = self::parseDate($afterDate);
        if ($date === null || $maxDays < 1 || $maxDays > 800) return null;
        for ($offset = 1; $offset <= $maxDays; $offset++) {
            $candidate = $date->modify('+' . $offset . ' days');
            if ((int) $candidate->format('N') === 4 && in_array((int) $candidate->format('j'), [1, 16], true)) {
                return $candidate->format('Y-m-d');
            }
        }
        return null;
    }

    /** @return array<string,mixed>|null */
    private static function buildPeriod(int $localityId, string $cadence, int $year, int $number): ?array
    {
        if ($year < 1 || $year > 9998 || $number < 1) return null;
        $weekly = $cadence === ChecadorPayrollPeriodConfigurationService::WEEKLY;
        $total = $weekly ? RecibosNominaService::getTotalSemanasPeriodo($year) : 24;
        if ($number > $total) return null;
        $range = $weekly
            ? RecibosNominaService::getRangoFechasSemana($year, $number)
            : RecibosNominaService::getRangoFechasQuincena($year, $number);
        $start = (string) ($range['inicio'] ?? '');
        $end = (string) ($range['fin'] ?? '');
        $startDate = self::parseDate($start);
        $endDate = self::parseDate($end);
        if ($startDate === null || $endDate === null || $endDate < $startDate) return null;
        $dates = [];
        for ($date = $startDate; $date <= $endDate; $date = $date->modify('+1 day')) {
            $weekday = self::WEEKDAYS[(int) $date->format('N')];
            $dates[] = ['date' => $date->format('Y-m-d'), 'weekday' => $weekday[0], 'label' => $weekday[1]];
        }
        return [
            'locality_id' => $localityId, 'type' => $weekly ? 'week' : 'fortnight',
            'label' => $weekly ? 'Semana' : 'Quincena', 'number' => $number, 'year' => $year,
            'start_date' => $start, 'end_date' => $end, 'dates' => $dates,
        ];
    }

    /** @param array<string,mixed> $period @param array<string,mixed> $configuration */
    private static function periodFitsConfiguration(array $period, array $configuration): bool
    {
        $from = $configuration['effective_from'] ?? null;
        $to = $configuration['effective_to_exclusive'] ?? null;
        return (!is_string($from) || $period['start_date'] >= $from)
            && (!is_string($to) || $period['end_date'] < $to);
    }

    /** @param array<string,mixed> $period @return array<string,mixed> */
    private static function markExplicitCadence(array $period): array
    {
        $period['configuration_source'] = 'explicit_query';
        $period['configuration_status'] = 'explicit_query';
        $period['configuration_revision'] = null;
        $period['configuration_effective_from'] = null;
        $period['configuration_effective_to_exclusive'] = null;
        return $period;
    }

    /** @param array<string,mixed> $period @return array<string,mixed>|null */
    public static function adjacent(array $period, int $direction): ?array
    {
        if (!in_array($direction, [-1, 1], true)) return null;
        $localityId = (int) ($period['locality_id'] ?? 0);
        $boundary = $direction < 0 ? (string) ($period['start_date'] ?? '') : (string) ($period['end_date'] ?? '');
        $date = self::parseDate($boundary);
        if ($localityId < 1 || $date === null) return null;
        $date = $date->modify($direction < 0 ? '-1 day' : '+1 day');
        return self::currentForDate($localityId, $date->format('Y-m-d'));
    }

    /** Split a quincena into presentation blocks; this does not change period scope. @return list<array<string,mixed>> */
    public static function presentationBlocks(array $period, int $maxDays = 7): array
    {
        $dates = is_array($period['dates'] ?? null) ? array_values($period['dates']) : [];
        if ($dates === [] || $maxDays < 1 || $maxDays > 7) return [];
        $blocks = [];
        foreach (array_chunk($dates, $maxDays) as $index => $blockDates) {
            $start = (string) ($blockDates[0]['date'] ?? '');
            $end = (string) ($blockDates[count($blockDates) - 1]['date'] ?? '');
            if (self::parseDate($start) === null || self::parseDate($end) === null) return [];
            $blocks[] = [
                'index' => $index + 1,
                'start_date' => $start,
                'end_date' => $end,
                'dates' => $blockDates,
                'label' => self::formatBlockDate($start, $end),
            ];
        }
        return $blocks;
    }

    /** Split a programming period into two balanced fortnight tabs (8/7 or 8/8). */
    public static function schedulePresentationBlocks(array $period): array
    {
        $dates = is_array($period['dates'] ?? null) ? array_values($period['dates']) : [];
        if ($dates === []) return [];
        $chunks = ($period['type'] ?? '') === 'fortnight'
            ? array_chunk($dates, max(1, (int) ceil(count($dates) / 2)))
            : [$dates];
        $blocks = [];
        foreach ($chunks as $index => $blockDates) {
            $start = (string) ($blockDates[0]['date'] ?? '');
            $end = (string) ($blockDates[count($blockDates) - 1]['date'] ?? '');
            if (self::parseDate($start) === null || self::parseDate($end) === null || $end < $start) return [];
            $blocks[] = [
                'index' => $index + 1,
                'start_date' => $start,
                'end_date' => $end,
                'dates' => $blockDates,
                'label' => self::formatBlockDate($start, $end),
            ];
        }
        return $blocks;
    }

    /** Resolve a 1-based presentation block without changing the underlying period. */
    public static function blockIndexForDate(array $blocks, string $date): ?int
    {
        if (self::parseDate($date) === null) return null;
        foreach ($blocks as $block) {
            if ($date >= (string) ($block['start_date'] ?? '') && $date <= (string) ($block['end_date'] ?? '')) {
                return (int) ($block['index'] ?? 0) ?: null;
            }
        }
        return null;
    }

    private static function formatBlockDate(string $start, string $end): string
    {
        $startDate = self::parseDate($start);
        $endDate = self::parseDate($end);
        if ($startDate === null || $endDate === null) return '';
        $months = [1 => 'ene.', 'feb.', 'mar.', 'abr.', 'may.', 'jun.', 'jul.', 'ago.', 'sep.', 'oct.', 'nov.', 'dic.'];
        $startDay = (int) $startDate->format('j');
        $endDay = (int) $endDate->format('j');
        $startMonth = $months[(int) $startDate->format('n')];
        $endMonth = $months[(int) $endDate->format('n')];
        if ($start === $end) return $startDay . ' ' . $endMonth;
        if ($startDate->format('Y-m') === $endDate->format('Y-m')) return $startDay . '–' . $endDay . ' ' . $endMonth;
        return $startDay . ' ' . $startMonth . '–' . $endDay . ' ' . $endMonth;
    }

    private static function parseDate(string $date): ?DateTimeImmutable
    {
        if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date) !== 1) return null;
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
        return $parsed instanceof DateTimeImmutable && $parsed->format('Y-m-d') === $date
            && !array_filter(DateTimeImmutable::getLastErrors() ?: []) ? $parsed : null;
    }
}
