<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Operativo\RhLocalidad;
use App\Models\Operativo\RhPersonal;
use App\Models\Operativo\RhPersonalLocalidadVersion;
use App\Models\Usuario;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Capsule\Manager as Capsule;
use Throwable;

/** Read-only, grouped preparation notice based on the existing payroll period. */
final class ChecadorProgrammingNoticeService
{
    private ChecadorWeeklyScheduleSqlReadService $scheduleReader;

    public function __construct(?ChecadorWeeklyScheduleSqlReadService $scheduleReader = null)
    {
        $this->scheduleReader = $scheduleReader ?? new ChecadorWeeklyScheduleSqlReadService();
    }

    /** @param list<array{id:int,nombre:string}> $authorizedWorkplaces @return list<array<string,mixed>> */
    public function notices(Usuario $user, array $authorizedWorkplaces, ?string $todayUtc = null): array
    {
        $notices = [];
        foreach ($authorizedWorkplaces as $workplace) {
            $id = (int) ($workplace['id'] ?? 0);
            if ($id < 1 || !(ChecadorAccessService::authorizeScheduling($id, 'leer')['allowed'] ?? false)) continue;
            $notice = $this->noticeForWorkplace($user, $id, (string) ($workplace['nombre'] ?? ''), $todayUtc);
            if (is_array($notice)) $notices[] = $notice;
        }
        return $notices;
    }

    /** Administrative proposal: the previous period's final date, at 18:00 local time. */
    public static function deadlineForPeriod(array $period, string $timezone): ?DateTimeImmutable
    {
        $start = self::parseDate((string) ($period['start_date'] ?? ''));
        if ($start === null || !ChecadorOperationalPeriod::isIanaTimezone($timezone)
            || !in_array((string) ($period['type'] ?? ''), ['week', 'fortnight'], true)) return null;
        $deadlineDate = ($period['type'] ?? '') === 'week'
            ? $start->modify('previous wednesday')
            : $start->modify('-1 day');
        return new DateTimeImmutable($deadlineDate->format('Y-m-d') . ' 18:00:00', new DateTimeZone($timezone));
    }

    /** Show preventive notices from three days before the payroll period through its first day. */
    public static function isNoticeWindow(string $localDate, array $period): bool
    {
        $today = self::parseDate($localDate);
        $start = self::parseDate((string) ($period['start_date'] ?? ''));
        return $today !== null && $start !== null
            && $localDate >= $start->modify('-3 days')->format('Y-m-d')
            && $localDate <= $start->format('Y-m-d');
    }

    /** @param list<string> $verifiedDates @param array<string,string> $statusByDate @return array{complete:int,pending:int,unassigned:int,incomplete:int} */
    public static function summarizeWorkerCoverage(array $verifiedDates, array $statusByDate): array
    {
        $empty = ['complete' => 0, 'pending' => 0, 'unassigned' => 0, 'incomplete' => 0];
        if ($verifiedDates === []) return $empty;
        $scheduled = 0;
        foreach ($verifiedDates as $date) {
            $status = $statusByDate[$date] ?? 'unknown';
            if (in_array($status, ['assigned', 'rest'], true)) { $scheduled++; continue; }
            if ($status !== 'unassigned') return array_replace($empty, ['pending' => 1]);
        }
        if ($scheduled === count($verifiedDates)) return array_replace($empty, ['complete' => 1]);
        if ($scheduled === 0) return array_replace($empty, ['pending' => 1, 'unassigned' => 1]);
        return array_replace($empty, ['pending' => 1, 'incomplete' => 1]);
    }

    /** @param array<string,mixed>|null $summary */
    public static function noticeState(?array $summary, bool $deadlinePassed): ?string
    {
        if (($summary['available'] ?? false) !== true) return 'unavailable';
        $pending = (int) ($summary['pending'] ?? 0);
        $unconfirmed = (int) ($summary['unconfirmed'] ?? 0);
        if ($pending > 0 || $unconfirmed > 0) return $deadlinePassed ? 'overdue' : 'pending';
        return null;
    }

    /** Spanish natural-language range, e.g. "Del 10 al 16 de diciembre de 2026". */
    public static function displayPeriodRange(array $period): string
    {
        $start = self::parseDate((string) ($period['start_date'] ?? ''));
        $end = self::parseDate((string) ($period['end_date'] ?? ''));
        if ($start === null || $end === null || $end < $start) return '';
        $months = [1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
        $startDay = (int) $start->format('j');
        $endDay = (int) $end->format('j');
        $startMonth = $months[(int) $start->format('n')];
        $endMonth = $months[(int) $end->format('n')];
        $startYear = $start->format('Y');
        $endYear = $end->format('Y');
        if ($start->format('Y-m') === $end->format('Y-m')) return 'Del ' . $startDay . ' al ' . $endDay . ' de ' . $endMonth . ' de ' . $endYear;
        return 'Del ' . $startDay . ' de ' . $startMonth . ' al ' . $endDay . ' de ' . $endMonth . ' de ' . $endYear;
    }

    /** Spanish human-readable cutoff, with no timezone or ISO date exposed. */
    public static function displayDeadline(DateTimeImmutable $deadline): string
    {
        $weekdays = [1 => 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado', 'domingo'];
        $months = [1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
        return $weekdays[(int) $deadline->format('N')] . ' ' . (int) $deadline->format('j') . ' de '
            . $months[(int) $deadline->format('n')] . ', ' . $deadline->format('H:i') . ' h.';
    }

    public static function displayPeriodLabel(array $period): string
    {
        $kind = match ((string) ($period['type'] ?? '')) { 'week' => 'Semana', 'fortnight' => 'Quincena', default => 'Periodo' };
        $number = (int) ($period['number'] ?? 0);
        return $number > 0 ? $kind . ' ' . $number : $kind;
    }

    /** @return list<int>|null null means the audit evidence could not be verified. */
    public function rotationExpiringWorkerIds(int $workplaceId, string $today): ?array
    {
        try {
            $start = self::parseDate($today);
            if ($start === null || $workplaceId < 1) return null;
            $through = $start->modify('+3 days')->format('Y-m-d');
            $candidates = Capsule::table('op_rh_v2_turnos_audit_log')->where('entity_type', 'ASSIGNMENT')
                ->where('operacion', 'ROTATION_BATCH_CREATE')->where('id_estacion', $workplaceId)
                ->where('valido_hasta', '>', $today)->where('valido_hasta', '<=', $start->modify('+4 days')->format('Y-m-d'))
                ->get(['id_estacion', 'id_personal', 'entity_id', 'valido_desde', 'valido_hasta', 'detalle_json']);
            $batchIds = [];
            foreach ($candidates as $row) {
                $details = json_decode((string) $row->detalle_json, true);
                $batchId = is_array($details) ? (string) ($details['batch_id'] ?? '') : '';
                if (preg_match('/\A[a-f0-9]{64}\z/i', $batchId)) $batchIds[$batchId] = true;
            }
            if ($batchIds === []) return [];
            $jsonBatchId = "JSON_UNQUOTE(JSON_EXTRACT(detalle_json, '$.batch_id'))";
            $all = Capsule::table('op_rh_v2_turnos_audit_log')->where('entity_type', 'ASSIGNMENT')
                ->where('operacion', 'ROTATION_BATCH_CREATE')->where('id_estacion', $workplaceId)
                ->whereRaw($jsonBatchId . ' IN (' . implode(',', array_fill(0, count($batchIds), '?')) . ')', array_keys($batchIds))
                ->orderBy('id')->get(['entity_id', 'id_personal', 'id_estacion', 'tipo_asignacion', 'valido_desde', 'valido_hasta', 'detalle_json']);
            $groups = [];
            foreach ($all as $row) {
                $details = json_decode((string) $row->detalle_json, true);
                if (!is_array($details)) return null;
                $batchId = (string) ($details['batch_id'] ?? '');
                if (!isset($batchIds[$batchId])) continue;
                $groups[$batchId][] = ['row' => (array) $row, 'details' => $details];
            }
            $expiring = [];
            foreach ($groups as $batchId => $events) {
                $manifest = null;
                foreach ($events as $event) if (is_array($event['details']['rotation_batch'] ?? null)) {
                    if ($manifest !== null) return null;
                    $manifest = $event['details']['rotation_batch'];
                }
                if (!is_array($manifest) || !hash_equals($batchId, (string) ($manifest['batch_id'] ?? ''))) return null;
                $snapshots = $manifest['assignments'] ?? null;
                $expected = (int) ($manifest['assignment_count'] ?? 0);
                if (!is_array($snapshots) || $expected < 1 || count($snapshots) !== $expected || count($events) !== $expected) return null;
                $eventIds = [];
                $indexes = [];
                foreach ($events as $event) {
                    $details = $event['details'];
                    $row = $event['row'];
                    $id = (int) ($row['entity_id'] ?? 0);
                    if ($id < 1 || isset($eventIds[$id]) || (int) ($details['assignment_id'] ?? 0) !== $id
                        || (int) ($row['id_personal'] ?? 0) < 1 || !is_array($details['snapshot'] ?? null)
                        || (int) ($details['snapshot']['id'] ?? 0) !== $id
                        || (int) ($details['batch_count'] ?? 0) !== $expected
                        || strtoupper((string) ($row['tipo_asignacion'] ?? '')) !== 'TEMPORAL') return null;
                    $eventIds[$id] = true;
                    $indexes[(int) ($details['batch_index'] ?? 0)] = true;
                }
                if (count($indexes) !== $expected) return null;
                for ($index = 1; $index <= $expected; $index++) if (!isset($indexes[$index])) return null;
                $byWorker = [];
                foreach ($snapshots as $snapshot) {
                    if (!is_array($snapshot) || !isset($eventIds[(int) ($snapshot['id'] ?? 0)])) return null;
                    $workerId = (int) ($snapshot['id_personal'] ?? 0);
                    $date = (string) ($snapshot['valido_desde'] ?? '');
                    if ($workerId < 1 || !preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $date)) return null;
                    $matchingEvent = null;
                    foreach ($events as $event) if ((int) ($event['row']['entity_id'] ?? 0) === (int) $snapshot['id']) { $matchingEvent = $event; break; }
                    if ($matchingEvent === null || (int) ($matchingEvent['row']['id_personal'] ?? 0) !== $workerId
                        || (int) ($matchingEvent['row']['id_estacion'] ?? 0) !== $workplaceId
                        || (string) ($matchingEvent['row']['valido_desde'] ?? '') !== $date
                        || ($matchingEvent['row']['valido_hasta'] ?? null) !== ($snapshot['valido_hasta'] ?? null)
                        || (string) ($matchingEvent['details']['local_date'] ?? '') !== $date
                        || (int) ($matchingEvent['details']['snapshot']['id_personal'] ?? 0) !== $workerId
                        || (int) ($matchingEvent['details']['snapshot']['id_estacion'] ?? 0) !== $workplaceId
                        || (int) ($matchingEvent['details']['batch_index'] ?? 0) < 1) return null;
                    $byWorker[$workerId][] = $date;
                }
                $postHorizon = $manifest['post_horizon'] ?? null;
                if (!is_array($postHorizon)) return null;
                $returned = [];
                foreach ($postHorizon as $item) {
                    if (!is_array($item)) return null;
                    $workerId = (int) ($item['worker_id'] ?? 0);
                    if ($workerId > 0 && in_array((string) ($item['status'] ?? ''), ['assigned', 'rest'], true)
                        && strtoupper((string) ($item['assignment_type'] ?? '')) !== 'TEMPORAL') $returned[$workerId] = (string) ($item['date'] ?? '');
                }
                if (array_diff_key($byWorker, $returned) !== []) return null;
                foreach ($byWorker as $workerId => $workerDates) {
                    if (!isset($returned[$workerId])) return null;
                    $endDate = max($workerDates);
                    $expectedReturn = self::parseDate($endDate)?->modify('+1 day')->format('Y-m-d');
                    if ($expectedReturn === null || $returned[$workerId] !== $expectedReturn) return null;
                    if ($endDate >= $today && $endDate <= $through) $expiring[$workerId] = true;
                }
            }
            return array_map('intval', array_keys($expiring));
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array<string,mixed>|null */
    private function noticeForWorkplace(Usuario $user, int $workplaceId, string $name, ?string $todayUtc): ?array
    {
        try {
            $timezone = $this->scheduleReader->timezoneForDate($workplaceId, gmdate('Y-m-d'));
            if (!ChecadorOperationalPeriod::isIanaTimezone((string) $timezone)) return null;
            $now = $todayUtc !== null ? new DateTimeImmutable($todayUtc, new DateTimeZone('UTC')) : new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $today = ChecadorOperationalPeriod::currentLocalDate((string) $timezone, $now);
            if ($today === null) return null;
            $rotationIds = $this->rotationExpiringWorkerIds($workplaceId, $today);
            $current = ChecadorPayrollPeriodService::currentForDate($workplaceId, $today);
            $notice = null;
            if (is_array($current)) {
                $deadline = self::deadlineForPeriod($current, (string) $timezone);
                if ($deadline !== null) {
                    $deadlinePassed = $now >= $deadline->setTimezone(new DateTimeZone('UTC'));
                    $currentSummary = $this->coverage($user, $workplaceId, $today, $current, (string) $timezone);
                    $currentState = self::noticeState($currentSummary, $deadlinePassed);
                    if ($currentState !== null) {
                        $notice = self::buildNotice($workplaceId, $name, $current, $deadline, (string) $timezone,
                            $deadlinePassed, $currentState, $currentSummary, $rotationIds);
                    }
                }
                if ($notice === null) {
                    $next = ChecadorPayrollPeriodService::adjacent($current, 1);
                    if (is_array($next) && self::isNoticeWindow($today, $next)) {
                        $deadline = self::deadlineForPeriod($next, (string) $timezone);
                        if ($deadline !== null) {
                            $deadlinePassed = $now >= $deadline->setTimezone(new DateTimeZone('UTC'));
                            $nextSummary = $this->coverage($user, $workplaceId, $today, $next, (string) $timezone);
                            $nextState = self::noticeState($nextSummary, $deadlinePassed);
                            if ($nextState !== null) {
                                $notice = self::buildNotice($workplaceId, $name, $next, $deadline, (string) $timezone,
                                    $deadlinePassed, $nextState, $nextSummary, $rotationIds);
                            }
                        }
                    }
                }
            }
            if ($notice !== null) return $notice;
            if (is_array($rotationIds) && $rotationIds !== []) return [
                'workplace_id' => $workplaceId, 'workplace_name' => $name, 'period' => null,
                'deadline_display' => null, 'deadline_passed' => false,
                'summary' => ['available' => true, 'rotation_expiring' => count($rotationIds)], 'status' => 'rotation',
            ];
            return null;
        } catch (Throwable) {
            return null;
        }
    }

    /** @param array<string,mixed>|null $summary @param list<int>|null $rotationIds @return array<string,mixed> */
    private static function buildNotice(int $workplaceId, string $name, array $period, DateTimeImmutable $deadline,
        string $timezone, bool $deadlinePassed, string $state, ?array $summary, ?array $rotationIds): array
    {
        $summary ??= ['available' => false];
        $summary['rotation_expiring'] = is_array($rotationIds) ? count($rotationIds) : null;
        return [
            'workplace_id' => $workplaceId, 'workplace_name' => $name, 'period' => $period,
            'period_display' => self::displayPeriodLabel($period),
            'period_range_display' => self::displayPeriodRange($period),
            'deadline_display' => self::displayDeadline($deadline),
            'deadline_passed' => $deadlinePassed, 'timezone' => $timezone,
            'summary' => $summary, 'status' => $state,
        ];
    }

    /** @param array<string,mixed> $period @return array<string,mixed> */
    private function coverage(Usuario $user, int $workplaceId, string $today, array $period, string $timezone): array
    {
        $dateRows = is_array($period['dates'] ?? null) ? $period['dates'] : [];
        $dates = array_values(array_map(static fn(mixed $date): string => is_array($date) ? (string) ($date['date'] ?? '') : '', $dateRows));
        $dates = array_values(array_filter($dates, static fn(string $date): bool => preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $date) === 1));
        if ($dates === []) return ['available' => false];
        $locality = RhLocalidad::query()->whereKey($workplaceId)->first(['id', 'numlista']);
        if ($locality === null) return ['available' => false];
        $stationId = ChecadorAccessService::resolveActiveStationIdForLocality($workplaceId);
        $department = ChecadorAccessService::isDepartmentLocality($workplaceId);
        $legacyId = $stationId ?? ($department ? $workplaceId : null);
        if ((int) ($locality->numlista ?? 0) > 0 && $stationId === null && !$department) return ['available' => false];
        $versionedIds = RhPersonalLocalidadVersion::query()->where('workplace_id', $workplaceId)->distinct()->pluck('worker_id')->all();
        $versionedSet = array_fill_keys(array_map('intval', $versionedIds), true);
        $candidates = RhPersonal::query()->where('estado', 1)->where(static function ($query) use ($legacyId, $workplaceId): void {
            if ($legacyId !== null) $query->where('id_estacion', $legacyId)->orWhereIn('id', RhPersonalLocalidadVersion::query()->where('workplace_id', $workplaceId)->select('worker_id')->distinct());
            else $query->whereIn('id', RhPersonalLocalidadVersion::query()->where('workplace_id', $workplaceId)->select('worker_id')->distinct());
        })->orderBy('id')->limit(ChecadorAttendanceRosterService::MAX_ROSTER_ROWS + 1)
            ->get(['id', 'id_estacion', 'nombre_completo', 'no_colaborador']);
        if ($candidates->count() > ChecadorAttendanceRosterService::MAX_ROSTER_ROWS) return ['available' => false];
        $workerIds = $candidates->map(static fn($person): int => (int) $person->id)->all();
        $nowRecorded = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
        $membershipRows = $workerIds === [] ? [] : Capsule::table('op_rh_personal_localidad_version')->whereIn('worker_id', $workerIds)
            ->where('recorded_at_utc', '<=', $nowRecorded)->orderBy('worker_id')->orderBy('id')
            ->get(['id', 'worker_id', 'workplace_id', 'valid_from_utc', 'valid_to_utc', 'recorded_at_utc', 'supersedes_id'])->all();
        $rowsByWorker = [];
        foreach ($membershipRows as $row) $rowsByWorker[(int) $row->worker_id][] = (array) $row;
        $workers = [];
        $unconfirmed = 0;
        foreach ($candidates as $person) {
            $id = (int) $person->id;
            $verified = [];
            $invalid = false;
            if (isset($versionedSet[$id])) {
                foreach ($dates as $date) {
                    $instant = (new DateTimeImmutable((string) $date . ' 12:00:00', new DateTimeZone($timezone)))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
                    $belongs = self::membershipAt($rowsByWorker[$id] ?? [], $workplaceId, $instant);
                    if ($belongs === null) { $invalid = true; continue; }
                    if ($belongs) $verified[] = (string) $date;
                }
            } elseif ($legacyId !== null && (int) ($person->id_estacion ?? 0) === $legacyId && in_array($today, $dates, true)) {
                $verified[] = $today;
            }
            if ($invalid || !isset($versionedSet[$id])) $unconfirmed++;
            if ($verified === [] && !$invalid) continue;
            if ($verified !== []) $workers[] = [
                'worker_id' => $id, 'full_name' => trim((string) $person->nombre_completo),
                'employee_number' => $person->no_colaborador === null ? null : (string) $person->no_colaborador,
                'verified_dates' => $verified,
                'schedule_read_status' => 'available',
            ];
        }

        $cellsByWorker = [];
        $weekStarts = [];
        foreach ($dates as $date) $weekStarts[ChecadorWeeklyScheduleService::monday((string) $date)] = true;
        foreach (array_keys($weekStarts) as $monday) {
            if ($workers === []) break;
            $read = $this->scheduleReader->readWeek($user, $workplaceId, $monday, $workers);
            if (empty($read['ok'])) return ['available' => false];
            $matrix = ChecadorWeeklyScheduleService::matrix($workers, $read['data']['assignments_by_worker'] ?? [], $read['data']['templates_by_id'] ?? [], $monday);
            foreach ($matrix['workers'] as $worker) foreach ($dates as $date) {
                if (isset($worker['cells'][$date])) $cellsByWorker[(int) $worker['worker_id']][$date] = $worker['cells'][$date];
            }
        }
        $pending = 0;
        $complete = 0;
        $unassigned = 0;
        $incomplete = 0;
        foreach ($workers as $worker) {
            $statusByDate = [];
            foreach ($worker['verified_dates'] as $date) {
                $statusByDate[$date] = (string) ($cellsByWorker[$worker['worker_id']][$date]['status'] ?? 'unknown');
            }
            $workerSummary = self::summarizeWorkerCoverage($worker['verified_dates'], $statusByDate);
            $pending += $workerSummary['pending'];
            $complete += $workerSummary['complete'];
            $unassigned += $workerSummary['unassigned'];
            $incomplete += $workerSummary['incomplete'];
        }
        return ['available' => true, 'applicable' => count($workers), 'complete' => $complete,
            'pending' => $pending, 'unassigned' => $unassigned, 'incomplete' => $incomplete,
            'unconfirmed' => $unconfirmed];
    }

    /** null means malformed/ambiguous history; false is verified no membership. @param list<array<string,mixed>> $rows */
    private static function membershipAt(array $rows, int $workplaceId, string $instant): ?bool
    {
        $byId = [];
        $superseded = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id < 1) return null;
            $byId[$id] = $row;
            if (($row['supersedes_id'] ?? null) !== null) {
                $target = (int) $row['supersedes_id'];
                if (isset($superseded[$target])) return null;
                $superseded[$target] = $id;
            }
        }
        foreach ($superseded as $target => $_) if (!isset($byId[$target])) return null;
        $active = [];
        foreach ($rows as $row) {
            if (isset($superseded[(int) $row['id']])) continue;
            if ((int) ($row['workplace_id'] ?? 0) < 1) return null;
            if (self::dbTimestamp((string) ($row['recorded_at_utc'] ?? '')) === null) return null;
            $from = self::dbTimestamp((string) ($row['valid_from_utc'] ?? ''));
            $to = ($row['valid_to_utc'] ?? null) === null ? null : self::dbTimestamp((string) $row['valid_to_utc']);
            if ($from === null || (($row['valid_to_utc'] ?? null) !== null && ($to === null || $to <= $from))) return null;
            $active[] = [(int) ($row['workplace_id'] ?? 0), $from, $to];
        }
        for ($i = 0; $i < count($active); $i++) for ($j = $i + 1; $j < count($active); $j++) {
            if ($active[$i][0] === $active[$j][0] && ($active[$i][2] === null || $active[$j][1] < $active[$i][2]) && ($active[$j][2] === null || $active[$i][1] < $active[$j][2])) return null;
        }
        foreach ($active as [$site, $from, $to]) if ($site > 0 && $site === $workplaceId && $from <= $instant && ($to === null || $instant < $to)) return true;
        return false;
    }

    private static function dbTimestamp(string $value): ?string
    {
        if (!preg_match('/\A(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2}:\d{2})(?:\.(\d{1,6}))?\z/D', $value, $match)) return null;
        $normalized = $match[1] . 'T' . $match[2] . '.' . str_pad($match[3] ?? '', 6, '0') . 'Z';
        try {
            $parsed = new DateTimeImmutable($normalized);
            return $parsed->format('Y-m-d\TH:i:s.u\Z') === $normalized ? $normalized : null;
        } catch (Throwable) {
            return null;
        }
    }

    private static function parseDate(string $date): ?DateTimeImmutable
    {
        $value = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
        return $value !== false && $value->format('Y-m-d') === $date ? $value : null;
    }
}
