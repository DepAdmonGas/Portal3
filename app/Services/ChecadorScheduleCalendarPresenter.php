<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Pure read-only presentation helper for the M03/ROL07 principal calendar matrix.
 * Derives collision-free shift abbreviations from the real template catalog and
 * computes server-side personnel scheduling summary indicators without touching
 * persistence, write services, or labor demand rules.
 */
final class ChecadorScheduleCalendarPresenter
{
    public static function cleanTemplateName(mixed $value): string
    {
        $rawName = trim(is_string($value) ? $value : '');
        $displayName = preg_replace('/^Legacy\s+[^—–-]+[—–-]\s*/iu', '', $rawName) ?? $rawName;
        $displayName = preg_replace('/(?<![\p{L}\p{N}])legacy(?![\p{L}\p{N}])/iu', '', $displayName) ?? $displayName;
        $displayName = preg_replace('/(?<![\p{L}\p{N}])v\d+(?![\p{L}\p{N}])/iu', '', $displayName) ?? $displayName;
        $displayName = preg_replace('/\s*(?:[—–-]\s*)?\b\d{1,2}:\d{2}(?::\d{2})?\s*[—–-]\s*\d{1,2}:\d{2}(?::\d{2})?(?:\s*\(\+?\d+\s*d[ií]a\))?\s*$/u', '', $displayName) ?? $displayName;
        $displayName = preg_replace('/\s*([·|])\s*(?:[·|]\s*)+/u', ' · ', $displayName) ?? $displayName;
        $displayName = preg_replace('/\s{2,}/u', ' ', $displayName) ?? $displayName;
        $displayName = trim(preg_replace('/[—–-]\s*$/u', '', $displayName) ?? $displayName);
        $displayName = trim($displayName, " \t\n\r\0\x0B·|—–-_");

        return $displayName !== '' ? $displayName : 'Turno sin nombre';
    }

    /**
     * @param array<string, mixed> $template
     * @return array{range:string, start:string, end:string, break_range:string, detail:string, is_night:bool}
     */
    public static function templateTimeDetails(array $template): array
    {
        $segments = is_array($template['segmentos'] ?? null) ? $template['segmentos'] : [];
        usort($segments, static fn(array $left, array $right): int => (int) ($left['ordinal'] ?? 0) <=> (int) ($right['ordinal'] ?? 0));
        $work = array_values(array_filter($segments, static fn(array $segment): bool => strtoupper((string) ($segment['tipo_segmento'] ?? '')) === 'WORK'));
        $breaks = array_values(array_filter($segments, static fn(array $segment): bool => strtoupper((string) ($segment['tipo_segmento'] ?? '')) === 'BREAK'));
        $formatEndpoint = static function (array $segment, string $timeKey, string $offsetKey): string {
            $time = substr((string) ($segment[$timeKey] ?? ''), 0, 5);
            $offset = (int) ($segment[$offsetKey] ?? 0);

            return $time . ($offset > 0 ? ' (+' . $offset . ' día)' : '');
        };

        $start = '';
        $end = '';
        $range = '';
        $breakRange = '';
        $detail = '';
        if ($work !== []) {
            $start = substr((string) ($work[0]['hora_inicio_local'] ?? ''), 0, 5);
            $end = substr((string) ($work[count($work) - 1]['hora_fin_local'] ?? ''), 0, 5);
            $range = $formatEndpoint($work[0], 'hora_inicio_local', 'dia_offset_inicio')
                . '–' . $formatEndpoint($work[count($work) - 1], 'hora_fin_local', 'dia_offset_fin');
            $detail = $range;
            if ($breaks !== []) {
                $breakRange = $formatEndpoint($breaks[0], 'hora_inicio_local', 'dia_offset_inicio')
                    . '–' . $formatEndpoint($breaks[count($breaks) - 1], 'hora_fin_local', 'dia_offset_fin');
                $detail .= ' · descanso ' . $breakRange;
            }
        }

        return [
            'range' => $range,
            'start' => $start,
            'end' => $end,
            'break_range' => $breakRange,
            'detail' => $detail,
            'is_night' => strtoupper((string) ($template['tipo_turno'] ?? '')) === 'NOCTURNO',
        ];
    }

    /**
     * @param array<string, mixed> $template
     */
    public static function templateOptionLabel(array $template): string
    {
        $label = self::cleanTemplateName($template['nombre'] ?? null);
        $time = self::templateTimeDetails($template);
        if ($time['detail'] !== '') {
            $label .= ' · ' . $time['detail'];
        }

        return $label;
    }

    /**
     * Canonical identity key for a shift template so identical templates map to
     * the same abbreviation while distinct templates are guaranteed distinct codes.
     *
     * @param array<string, mixed> $template
     */
    public static function templateKey(array $template): string
    {
        $id = (int) ($template['id'] ?? 0);
        if ($id > 0) {
            return 'id:' . $id;
        }
        $name = mb_strtolower(self::cleanTemplateName($template['nombre'] ?? null), 'UTF-8');
        $time = self::templateTimeDetails($template);

        return 'sig:' . sha1($name . '|' . $time['range'] . '|' . ($time['is_night'] ? 'N' : 'R'));
    }

    /**
     * Build a collision-free abbreviation map for all templates in the station catalog
     * and rendered matrix cells.
     *
     * @param array<int, array<string, mixed>> $templates
     * @param array<int, array<string, mixed>> $scheduleRows
     * @return array{
     *   by_key: array<string, array{key:string, id:int, code:string, name:string, full_label:string, hours:string, is_night:bool}>,
     *   used_legend: list<array{key:string, id:int, code:string, name:string, full_label:string, hours:string, is_night:bool}>
     * }
     */
    public static function buildAbbreviationCatalog(array $templates, array $scheduleRows): array
    {
        $entries = [];
        $usedKeys = [];

        $register = static function (array $template, bool $usedInMatrix) use (&$entries, &$usedKeys): void {
            if ($template === []) {
                return;
            }
            $key = self::templateKey($template);
            if ($usedInMatrix) {
                $usedKeys[$key] = true;
            }
            if (isset($entries[$key])) {
                return;
            }
            $name = self::cleanTemplateName($template['nombre'] ?? null);
            $time = self::templateTimeDetails($template);
            $entries[$key] = [
                'key' => $key,
                'id' => (int) ($template['id'] ?? 0),
                'base_code' => self::deriveBaseCode($name, $time['is_night']),
                'code' => '',
                'name' => $name,
                'full_label' => self::templateOptionLabel($template),
                'hours' => $time['range'],
                'start' => $time['start'],
                'end' => $time['end'],
                'is_night' => $time['is_night'],
            ];
        };

        foreach ($templates as $template) {
            if (is_array($template)) {
                $register($template, false);
            }
        }
        foreach ($scheduleRows as $row) {
            if (!is_array($row)) {
                continue;
            }
            foreach (is_array($row['cells'] ?? null) ? $row['cells'] : [] as $cell) {
                if (!is_array($cell) || ($cell['status'] ?? '') !== 'assigned') {
                    continue;
                }
                if (is_array($cell['template'] ?? null) && $cell['template'] !== []) {
                    $register($cell['template'], true);
                }
            }
        }

        // Group by case-insensitive base code to detect collisions.
        $groups = [];
        foreach ($entries as $key => $entry) {
            $norm = mb_strtolower($entry['base_code'], 'UTF-8');
            $groups[$norm][] = $key;
        }

        $assignedLower = [];
        foreach ($groups as $keys) {
            if (count($keys) === 1) {
                $key = $keys[0];
                $code = $entries[$key]['base_code'];
                $entries[$key]['code'] = $code;
                $assignedLower[mb_strtolower($code, 'UTF-8')] = true;
                continue;
            }

            // Step 1: try disambiguating with shift type (Noc/Reg) or start hour (e.g. 06h, 07:50).
            $candidates = [];
            $hasNightMix = count(array_unique(array_map(static fn(string $k): string => $entries[$k]['is_night'] ? 'N' : 'R', $keys))) > 1;
            $startTokens = [];
            foreach ($keys as $k) {
                $start = $entries[$k]['start'];
                $startTokens[$k] = $start !== ''
                    ? (str_ends_with($start, ':00') ? substr($start, 0, 2) . 'h' : $start)
                    : '';
            }
            $allStartsDistinct = count(array_filter($startTokens, static fn(string $s): bool => $s !== '')) === count($keys)
                && count(array_unique($startTokens)) === count($keys);

            foreach ($keys as $k) {
                $base = $entries[$k]['base_code'];
                if ($allStartsDistinct) {
                    $candidates[$k] = $base . ' ' . $startTokens[$k];
                } elseif ($hasNightMix) {
                    $suffix = $entries[$k]['is_night'] ? 'Noc' : ($startTokens[$k] !== '' ? $startTokens[$k] : 'Reg');
                    $candidates[$k] = $base . ' ' . $suffix;
                } elseif ($startTokens[$k] !== '') {
                    $candidates[$k] = $base . ' ' . $startTokens[$k];
                } else {
                    $candidates[$k] = $base;
                }
            }

            // Step 2: resolve any remaining collision inside the group or globally via #id / sequential index.
            $localCounts = array_count_values(array_map(static fn(string $c): string => mb_strtolower($c, 'UTF-8'), $candidates));
            $seq = 1;
            foreach ($keys as $k) {
                $candidate = $candidates[$k];
                $normCand = mb_strtolower($candidate, 'UTF-8');
                if (($localCounts[$normCand] ?? 0) > 1 || isset($assignedLower[$normCand])) {
                    $id = $entries[$k]['id'];
                    $fallbackBase = $entries[$k]['base_code'];
                    $candidate = $id > 0 ? ($fallbackBase . ' #' . $id) : ($fallbackBase . ' (' . $seq++ . ')');
                    while (isset($assignedLower[mb_strtolower($candidate, 'UTF-8')])) {
                        $candidate = $fallbackBase . ' #' . ($id > 0 ? $id . '-' . $seq : $seq);
                        $seq++;
                    }
                }
                $entries[$k]['code'] = $candidate;
                $assignedLower[mb_strtolower($candidate, 'UTF-8')] = true;
            }
        }

        $byKey = [];
        $usedLegend = [];
        foreach ($entries as $key => $entry) {
            $item = [
                'key' => $entry['key'],
                'id' => $entry['id'],
                'code' => $entry['code'],
                'name' => $entry['name'],
                'full_label' => $entry['full_label'],
                'hours' => $entry['hours'],
                'is_night' => $entry['is_night'],
            ];
            $byKey[$key] = $item;
            if (isset($usedKeys[$key])) {
                $usedLegend[] = $item;
            }
        }

        usort($usedLegend, static fn(array $a, array $b): int => strnatcasecmp($a['code'], $b['code']));

        return [
            'by_key' => $byKey,
            'used_legend' => $usedLegend,
        ];
    }

    /**
     * Compute server-side personnel scheduling summary counts and percentage of
     * personnel scheduled (strictly distinct from labor demand coverage).
     *
     * @param array<int, array<string, mixed>> $scheduleRows
     * @param array<int, array<string, mixed>> $weekDates
     * @return array{total:int, scheduled:int, pending:int, unverified:int, scheduled_percent:float, scheduled_percent_label:string}
     */
    public static function summarizePeriodCounts(array $scheduleRows, array $weekDates): array
    {
        $counts = ['total' => count($scheduleRows), 'scheduled' => 0, 'pending' => 0, 'unverified' => 0];
        $requiredDays = count($weekDates);

        foreach ($scheduleRows as $summaryRow) {
            if (!is_array($summaryRow)) {
                continue;
            }
            $verified = is_array($summaryRow['versioned_verified_dates'] ?? null) ? $summaryRow['versioned_verified_dates'] : [];
            $covered = 0;
            $unassigned = 0;
            $unknown = 0;
            foreach ($weekDates as $summaryDay) {
                $summaryDate = (string) ($summaryDay['date'] ?? '');
                $summaryCell = is_array($summaryRow['cells'][$summaryDate] ?? null) ? $summaryRow['cells'][$summaryDate] : [];
                $status = (string) ($summaryCell['status'] ?? 'unknown');
                if (in_array($status, ['assigned', 'rest'], true)) {
                    $covered++;
                } elseif ($status === 'unassigned') {
                    $unassigned++;
                } else {
                    $unknown++;
                }
            }
            if ($verified === [] || $unknown > 0 || $covered + $unassigned < $requiredDays) {
                $counts['unverified']++;
            } elseif ($unassigned > 0) {
                $counts['pending']++;
            } else {
                $counts['scheduled']++;
            }
        }

        $percent = $counts['total'] > 0
            ? round(($counts['scheduled'] / $counts['total']) * 100, 1)
            : 0.0;
        $percentLabel = $counts['total'] > 0
            ? (fmod($percent, 1.0) === 0.0 ? number_format($percent, 0) . '%' : number_format($percent, 1) . '%')
            : '0%';

        return $counts + [
            'scheduled_percent' => $percent,
            'scheduled_percent_label' => $percentLabel,
        ];
    }

    private static function deriveBaseCode(string $cleanName, bool $isNight): string
    {
        $upper = mb_strtoupper(trim($cleanName), 'UTF-8');
        if ($upper === '') {
            return $isNight ? 'Noc' : 'Hor';
        }

        // Pure numeric name (e.g. "5")
        if (preg_match('/^\d+$/', $upper) === 1) {
            return 'H' . $upper;
        }

        // Canonical Turno N patterns (including compound "TURNO 1 / ENCARGADO 1")
        if (preg_match('/^TURNO\s+(\d+)\b/u', $upper, $m) === 1) {
            return 'T' . $m[1];
        }
        if (preg_match('/^PRIMER\s+TURNO\b/u', $upper) === 1) {
            return 'T1';
        }
        if (preg_match('/^SEGUNDO\s+TURNO\b/u', $upper) === 1) {
            return 'T2';
        }
        if (preg_match('/^TERCER\s+TURNO\b/u', $upper) === 1) {
            return 'T3';
        }

        // Institutional role-based shift templates
        if (preg_match('/^ENCARGADO\s+(\d+)\b/u', $upper, $m) === 1) {
            return 'Enc ' . $m[1];
        }
        if (preg_match('/^FACTURISTA\s+(\d+)\b/u', $upper, $m) === 1) {
            return 'Fact ' . $m[1];
        }
        if (preg_match('/^BANDERERO\s+FULL\b/u', $upper) === 1) {
            return 'Band F';
        }
        if (preg_match('/^BANDERERO\b.*?(\d+)\b/u', $upper, $m) === 1) {
            return 'Band ' . $m[1];
        }
        if (str_contains($upper, 'ASISTENTE') && str_contains($upper, 'INTENDENCIA')) {
            return 'Asist/Int';
        }
        if (preg_match('/^ASISTENTE\s+S[ÁA]BADO\b/u', $upper) === 1) {
            return 'Asist S';
        }
        if (preg_match('/^INTENDENCIA\s+S[ÁA]BADO\b/u', $upper) === 1) {
            return 'Int S';
        }
        if (preg_match('/^NOCTURNO\b/u', $upper) === 1) {
            return 'Noc';
        }
        if (preg_match('/^MATUTINO\b/u', $upper) === 1) {
            return 'Mat';
        }
        if (preg_match('/^VESPERTINO\b/u', $upper) === 1) {
            return 'Vesp';
        }
        if (preg_match('/^MIXTO\b/u', $upper) === 1) {
            return 'Mix';
        }

        // General concise abbreviation derived from real words (no invented arbitrary codes)
        $tokens = preg_split('/[\s\/·—–\-]+/u', $cleanName, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $stopWords = ['de', 'del', 'la', 'el', 'los', 'las', 'en', 'por', 'para', 'con', 'y', 'local', 'turno'];
        $meaningful = array_values(array_filter(
            $tokens,
            static fn(string $token): bool => !in_array(mb_strtolower($token, 'UTF-8'), $stopWords, true)
        ));
        if ($meaningful === []) {
            $meaningful = $tokens;
        }

        if (count($meaningful) === 1) {
            $word = $meaningful[0];
            if (mb_strlen($word, 'UTF-8') <= 8) {
                return $word;
            }

            return mb_substr($word, 0, 7, 'UTF-8') . '.';
        }

        $first = $meaningful[0];
        $second = $meaningful[1];
        if (preg_match('/^\d+$/', $second) === 1) {
            return mb_substr($first, 0, 4, 'UTF-8') . ' ' . $second;
        }
        $candidate = mb_substr($first, 0, 4, 'UTF-8') . ' ' . mb_substr($second, 0, 3, 'UTF-8');

        return trim($candidate);
    }
}
