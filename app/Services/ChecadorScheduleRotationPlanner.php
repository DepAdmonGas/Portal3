<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;

/** Read-only projection of a finite rotation over the existing M03 schedule. */
final class ChecadorScheduleRotationPlanner
{
    private const MODES = ['EVERY_7_DAYS', 'EVERY_14_DAYS', 'EVERY_15_DAYS', 'CALENDAR_FORTNIGHT', 'FIXED'];

    /**
     * @param list<array<string,mixed>> $workers
     * @param list<string> $dates
     * @param array<int,array<string,mixed>> $effectiveByWorkerDate
     * @param array<int,array<string,mixed>> $habitualByWorkerDate
     * @param array<int,array<string,mixed>> $templates
     * @param array<int,int> $offsets
     * @param array<int,array<string,mixed>> $incidencesByWorker
     * @return array<string,mixed>
     */
    public static function build(
        string $startDate,
        string $mode,
        array $workers,
        array $dates,
        array $effectiveByWorkerDate,
        array $habitualByWorkerDate,
        array $templates,
        array $sequence,
        int $groupOffset,
        array $offsets = [],
        array $incidencesByWorker = [],
        array $boundaryByWorkerDate = []
    ): array {
        $mode = strtoupper(trim($mode));
        if (!self::isDate($startDate) || !in_array($mode, self::MODES, true) || $dates === [] || $sequence === []) {
            return ['ok' => false, 'error' => 'invalid_request'];
        }
        $sequence = array_values(array_map('intval', $sequence));
        if (($mode === 'FIXED' && count($sequence) !== 1)
            || ($mode !== 'FIXED' && (count($sequence) < 2 || count($sequence) > 4))
            || count(array_unique($sequence)) !== count($sequence)) {
            return ['ok' => false, 'error' => 'invalid_sequence'];
        }

        $entries = [];
        $conflicts = [];
        $warnings = [];
        $workerSummaries = [];
        $cycleIndexes = [];
        foreach ($workers as $worker) {
            $workerId = (int) ($worker['worker_id'] ?? 0);
            if ($workerId < 1) continue;
            $offset = array_key_exists($workerId, $offsets) ? (int) $offsets[$workerId] : $groupOffset;
            if ($offset < 0 || $offset >= count($sequence)) $offset = 0;
            $workerName = trim((string) ($worker['full_name'] ?? 'Nombre no disponible'));
            $plannedMinutes = 0;
            $shiftRanges = [];
            foreach ($dates as $date) {
                $date = (string) $date;
                $cycleIndexes[self::cycleIndex($startDate, $date, $mode)] = true;
                $weekday = ChecadorWeeklyScheduleService::weekdayFor($date);
                $effective = $effectiveByWorkerDate[$workerId][$date] ?? null;
                $habitual = $habitualByWorkerDate[$workerId][$date] ?? null;
                $reasons = [];
                if (!is_array($effective) || !is_array($habitual)) {
                    $reasons[] = 'No hay lectura completa del horario vigente y habitual.';
                } elseif (strtoupper((string) ($effective['assignment_type'] ?? '')) === 'TEMPORAL') {
                    $reasons[] = 'Ya existe un cambio temporal para esta fecha; debe resolverse por separado.';
                } elseif (!in_array((string) ($habitual['status'] ?? ''), ['assigned', 'rest'], true)) {
                    $reasons[] = (string) ($habitual['status'] ?? '') === 'ambiguous'
                        ? 'La programación habitual tiene más de una asignación vigente.'
                        : 'La programación habitual no confirma turno o descanso; no se inferirá descanso.';
                }

                $baselineStatus = is_array($habitual) ? (string) ($habitual['status'] ?? '') : '';
                $baselineTemplate = is_array($habitual) && is_array($habitual['template'] ?? null)
                    ? $habitual['template'] : null;
                $baselineLabel = $baselineStatus === 'rest' ? 'Descanso programado'
                    : (string) ($baselineTemplate['nombre'] ?? (is_array($habitual) ? ($habitual['label'] ?? 'No confirmado') : 'No confirmado'));
                $effectiveStatus = is_array($effective) ? (string) ($effective['status'] ?? '') : '';
                $effectiveTemplate = is_array($effective) && is_array($effective['template'] ?? null)
                    ? $effective['template'] : null;
                $currentLabel = $effectiveStatus === 'rest' ? (string) ($effective['label'] ?? 'Descanso')
                    : (string) ($effectiveTemplate['nombre'] ?? (is_array($effective) ? ($effective['label'] ?? $baselineLabel) : $baselineLabel));
                if (strtoupper((string) ($effective['assignment_type'] ?? '')) === 'TEMPORAL') {
                    $currentLabel = 'Cambio temporal vigente · ' . $currentLabel;
                }
                $proposedTemplate = null;
                $proposedLabel = 'Descanso programado';
                $minutes = 0;

                if ($reasons === [] && $baselineStatus === 'assigned') {
                    $cycle = self::cycleIndex($startDate, $date, $mode);
                    $templateId = $sequence[($offset + $cycle) % count($sequence)];
                    $proposedTemplate = $templates[$templateId] ?? null;
                    if (!is_array($proposedTemplate) || (int) ($proposedTemplate['es_activo'] ?? 0) !== 1) {
                        $reasons[] = 'La plantilla propuesta no está activa en el catálogo autorizado de esta localidad.';
                    } else {
                        $proposedLabel = (string) ($proposedTemplate['nombre'] ?? 'Turno');
                        $range = self::workRange($date, $proposedTemplate);
                        if ($range === null) {
                            $reasons[] = 'La plantilla no contiene segmentos laborales válidos.';
                        } else {
                            $minutes = $range['minutes'];
                            $shiftRanges[] = [
                                'date' => $date, 'start' => $range['start'], 'end' => $range['end'],
                                'periods' => $range['periods'], 'entry_index' => count($entries),
                            ];
                            $plannedMinutes += $minutes;
                        }
                    }
                }

                $incidenceItems = $incidencesByWorker[$workerId] ?? [];
                foreach ($incidenceItems as $incidence) {
                    if (!is_array($incidence)) continue;
                    if ((string) ($incidence['start_date'] ?? '') <= $date && (string) ($incidence['end_date'] ?? '') >= $date) {
                        $warnings[] = [
                            'worker_id' => $workerId,
                            'date' => $date,
                            'message' => 'Existe una incidencia administrativa que cubre esta fecha: ' . (string) ($incidence['category_label'] ?? 'incidencia') . '.',
                        ];
                    }
                }

                $entry = [
                    'worker_id' => $workerId,
                    'worker_name' => $workerName,
                    'date' => $date,
                    'weekday' => $weekday ?? '',
                    'baseline' => $currentLabel,
                    'proposed' => $proposedLabel,
                    'template_id' => $proposedTemplate === null ? null : (int) $proposedTemplate['id'],
                    'planned_hours' => round($minutes / 60, 2),
                    'status' => $reasons === [] ? 'ready' : 'blocked',
                    'reasons' => array_values(array_unique($reasons)),
                    'rest_gap_hours' => null,
                ];
                $entries[] = $entry;
                if ($reasons !== []) {
                    foreach ($reasons as $reason) $conflicts[] = ['worker_id' => $workerId, 'date' => $date, 'message' => $reason];
                }
            }

            foreach (['previous', 'next'] as $side) {
                $boundary = $boundaryByWorkerDate[$workerId][$side] ?? null;
                $cell = is_array($boundary) && is_array($boundary['cell'] ?? null) ? $boundary['cell'] : null;
                $boundaryDate = is_array($boundary) ? (string) ($boundary['date'] ?? '') : '';
                $template = is_array($cell) && ($cell['status'] ?? '') === 'assigned' && is_array($cell['template'] ?? null)
                    ? $cell['template'] : null;
                if ($template === null || !self::isDate($boundaryDate)) continue;
                $range = self::workRange($boundaryDate, $template);
                if ($range !== null) {
                    $shiftRanges[] = $range + ['date' => $boundaryDate, 'entry_index' => null, 'boundary_side' => $side];
                }
            }

            usort($shiftRanges, static fn(array $left, array $right): int => [$left['start'], $left['end']] <=> [$right['start'], $right['end']]);
            $overlapMessage = 'Los turnos propuestos se superponen.';
            for ($leftIndex = 0, $rangeCount = count($shiftRanges); $leftIndex < $rangeCount; $leftIndex++) {
                for ($rightIndex = $leftIndex + 1; $rightIndex < $rangeCount; $rightIndex++) {
                    $leftRange = $shiftRanges[$leftIndex];
                    $rightRange = $shiftRanges[$rightIndex];
                    if (!self::periodsOverlap($leftRange['periods'] ?? [], $rightRange['periods'] ?? [])) continue;
                    foreach ([$leftRange, $rightRange] as $overlappingRange) {
                        $entryIndex = $overlappingRange['entry_index'] ?? null;
                        if (is_int($entryIndex)) {
                            $entries[$entryIndex]['status'] = 'blocked';
                            if (!in_array($overlapMessage, $entries[$entryIndex]['reasons'], true)) {
                                $entries[$entryIndex]['reasons'][] = $overlapMessage;
                            }
                        }
                    }
                    $conflictDate = (string) ($rightRange['date'] ?? '');
                    $conflicts[] = ['worker_id' => $workerId, 'date' => $conflictDate, 'message' => $overlapMessage];
                }
            }

            for ($rangeIndex = 1, $rangeCount = count($shiftRanges); $rangeIndex < $rangeCount; $rangeIndex++) {
                $previous = $shiftRanges[$rangeIndex - 1];
                $range = $shiftRanges[$rangeIndex];
                if (self::periodsOverlap($previous['periods'] ?? [], $range['periods'] ?? [])) continue;
                $gapMinutes = self::minimumGapMinutes($previous['periods'] ?? [], $range['periods'] ?? []);
                $proposalIndex = $range['entry_index'] ?? ($previous['entry_index'] ?? null);
                if ($gapMinutes !== null && is_int($proposalIndex)) {
                    $entries[$proposalIndex]['rest_gap_hours'] = round($gapMinutes / 60, 2);
                    $warnings[] = [
                        'worker_id' => $workerId, 'date' => (string) $range['date'],
                        'message' => 'Transición de turno con ' . number_format($gapMinutes / 60, 2, '.', '') . ' horas entre jornadas; no hay un umbral institucional de descanso disponible para evaluarla.',
                    ];
                }
            }
            $workerSummaries[$workerId] = [
                'worker_id' => $workerId, 'worker_name' => $workerName,
                'planned_hours' => round($plannedMinutes / 60, 2),
                'incidence_read' => isset($incidencesByWorker[$workerId]),
            ];
        }

        return [
            'ok' => true,
            'mode' => $mode,
            'start_date' => $startDate,
            'end_date' => (string) end($dates),
            'dates' => array_values($dates),
            'entries' => $entries,
            'workers' => array_values($workerSummaries),
            'cycle_count' => max(1, count($cycleIndexes)),
            'conflicts' => self::uniqueConflicts($conflicts),
            'warnings' => $warnings,
            'can_confirm' => false,
            'confirmation_block' => 'El guardado por lote requiere una extensión atómica del escritor M03. Esta pantalla solo genera una propuesta de lectura; no guarda asignaciones.',
        ];
    }

    /** @return list<string>|null */
    public static function dates(string $startDate, string $mode, string $horizon): ?array
    {
        if (!self::isDate($startDate)) return null;
        $mode = strtoupper(trim($mode));
        $horizon = strtoupper(trim($horizon));
        $start = new DateTimeImmutable($startDate, new DateTimeZone('UTC'));
        if ($mode === 'CALENDAR_FORTNIGHT') {
            if ($horizon !== 'TWO_CALENDAR_FORTNIGHTS') return null;
            $endExclusive = (int) $start->format('j') < 16
                ? $start->modify('first day of next month')
                : $start->modify('first day of next month')->modify('+15 days');
        } else {
            if ($horizon !== 'FOUR_WEEKS') return null;
            $endExclusive = $start->modify('+28 days');
        }
        $dates = [];
        for ($cursor = $start; $cursor < $endExclusive; $cursor = $cursor->modify('+1 day')) {
            $dates[] = $cursor->format('Y-m-d');
            if (count($dates) > 31) return null;
        }
        return $dates === [] ? null : $dates;
    }

    private static function cycleIndex(string $startDate, string $date, string $mode): int
    {
        $start = new DateTimeImmutable($startDate, new DateTimeZone('UTC'));
        $target = new DateTimeImmutable($date, new DateTimeZone('UTC'));
        if ($mode === 'FIXED') return 0;
        if ($mode === 'EVERY_7_DAYS') return intdiv((int) $start->diff($target)->format('%a'), 7);
        if ($mode === 'EVERY_14_DAYS') return intdiv((int) $start->diff($target)->format('%a'), 14);
        if ($mode === 'EVERY_15_DAYS') return intdiv((int) $start->diff($target)->format('%a'), 15);
        $ordinal = static fn(DateTimeImmutable $value): int => ((int) $value->format('Y') * 24)
            + (((int) $value->format('n') - 1) * 2)
            + ((int) $value->format('j') >= 16 ? 1 : 0);
        return max(0, $ordinal($target) - $ordinal($start));
    }

    /** @return array{start:int,end:int,minutes:int,periods:list<array{start:int,end:int}>}|null */
    private static function workRange(string $date, array $template): ?array
    {
        $segments = array_values(array_filter(is_array($template['segmentos'] ?? null) ? $template['segmentos'] : [],
            static fn(array $segment): bool => strtoupper((string) ($segment['tipo_segmento'] ?? '')) === 'WORK'));
        if ($segments === []) return null;
        usort($segments, static fn(array $a, array $b): int => (int) ($a['ordinal'] ?? 0) <=> (int) ($b['ordinal'] ?? 0));
        // Use an absolute Gregorian ordinal so overnight offsets compare across month/year boundaries.
        $baseDay = (int) floor((float) (new DateTimeImmutable($date, new DateTimeZone('UTC')))->format('U') / 86400);
        $periods = [];
        $minutes = 0;
        foreach ($segments as $segment) {
            $from = self::timeMinutes((string) ($segment['hora_inicio_local'] ?? ''));
            $to = self::timeMinutes((string) ($segment['hora_fin_local'] ?? ''));
            $start = $baseDay * 1440 + (int) ($segment['dia_offset_inicio'] ?? 0) * 1440 + $from;
            $end = $baseDay * 1440 + (int) ($segment['dia_offset_fin'] ?? 0) * 1440 + $to;
            if ($from < 0 || $to < 0 || $end <= $start) return null;
            $periods[] = ['start' => $start, 'end' => $end];
            $minutes += $end - $start;
        }
        usort($periods, static fn(array $left, array $right): int => [$left['start'], $left['end']] <=> [$right['start'], $right['end']]);
        for ($index = 1, $periodCount = count($periods); $index < $periodCount; $index++) {
            if ($periods[$index]['start'] < $periods[$index - 1]['end']) return null;
        }
        return [
            'start' => $periods[0]['start'], 'end' => $periods[array_key_last($periods)]['end'],
            'minutes' => $minutes, 'periods' => $periods,
        ];
    }

    /** @param list<array{start:int,end:int}> $left @param list<array{start:int,end:int}> $right */
    private static function periodsOverlap(array $left, array $right): bool
    {
        foreach ($left as $leftPeriod) {
            foreach ($right as $rightPeriod) {
                if ((int) $leftPeriod['start'] < (int) $rightPeriod['end']
                    && (int) $rightPeriod['start'] < (int) $leftPeriod['end']) return true;
            }
        }
        return false;
    }

    /** @param list<array{start:int,end:int}> $left @param list<array{start:int,end:int}> $right */
    private static function minimumGapMinutes(array $left, array $right): ?int
    {
        $minimum = null;
        foreach ($left as $leftPeriod) {
            foreach ($right as $rightPeriod) {
                $gap = (int) $leftPeriod['end'] <= (int) $rightPeriod['start']
                    ? (int) $rightPeriod['start'] - (int) $leftPeriod['end']
                    : ((int) $rightPeriod['end'] <= (int) $leftPeriod['start']
                        ? (int) $leftPeriod['start'] - (int) $rightPeriod['end'] : null);
                if ($gap !== null && ($minimum === null || $gap < $minimum)) $minimum = $gap;
            }
        }
        return $minimum;
    }

    /** @param list<array{worker_id:int,date:string,message:string}> $conflicts @return list<array{worker_id:int,date:string,message:string}> */
    private static function uniqueConflicts(array $conflicts): array
    {
        $unique = [];
        foreach ($conflicts as $conflict) {
            $key = (int) ($conflict['worker_id'] ?? 0) . '|' . (string) ($conflict['date'] ?? '') . '|' . (string) ($conflict['message'] ?? '');
            $unique[$key] = $conflict;
        }
        return array_values($unique);
    }

    private static function timeMinutes(string $time): int
    {
        if (preg_match('/\A([01][0-9]|2[0-3]):([0-5][0-9])(?::[0-5][0-9])?\z/', $time, $matches) !== 1) return -1;
        return ((int) $matches[1] * 60) + (int) $matches[2];
    }

    private static function isDate(string $value): bool
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        return $date !== false && $date->format('Y-m-d') === $value && !array_filter(DateTimeImmutable::getLastErrors() ?: []);
    }
}
