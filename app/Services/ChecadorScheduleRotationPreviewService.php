<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Models\Usuario;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Capsule\Manager as Capsule;

/** Builds an M03/M04 backed, read-only ROL-01 proposal. */
final class ChecadorScheduleRotationPreviewService
{
    /** @return array<string,mixed> */
    public function preview(Usuario $user, int $workplaceId, array $input): array
    {
        if ((int) (Auth::id() ?? 0) !== (int) ($user->id ?? 0)
            || !(ChecadorAccessService::authorizeScheduling($workplaceId, 'editar')['allowed'] ?? false)) {
            return self::failure('permission_denied', 403, 'No tienes permiso para preparar una rotación en esta localidad.');
        }
        $startDate = is_string($input['start_date'] ?? null) ? trim($input['start_date']) : '';
        $mode = is_string($input['mode'] ?? null) ? strtoupper(trim($input['mode'])) : '';
        $horizon = is_string($input['horizon'] ?? null) ? strtoupper(trim($input['horizon'])) : '';
        $workerIds = self::positiveIds($input['worker_ids'] ?? null, 25);
        $sequence = self::positiveIds($input['sequence'] ?? null, 4);
        $groupOffset = self::integer($input['group_offset'] ?? null);
        $reason = is_string($input['reason'] ?? null) ? trim($input['reason']) : '';
        $offsetInput = $input['worker_offsets'] ?? [];
        if ($workplaceId < 1 || $workerIds === null || $sequence === null || $groupOffset === null
            || !is_array($offsetInput) || $startDate === '' || !self::isDate($startDate)
            || $reason === '' || mb_strlen($reason) > 255) {
            return self::failure('invalid_request', 422, 'Revisa los colaboradores, fecha de inicio y secuencia de turnos.');
        }
        $workerIds = array_values(array_unique($workerIds));
        $sequence = array_values($sequence);
        if (count($workerIds) < 1 || count($sequence) < 1 || $groupOffset < 0
            || count(array_unique($sequence)) !== count($sequence)
            || ($mode === 'FIXED' ? count($sequence) !== 1 : count($sequence) < 2)
            || ($mode !== 'FIXED' && $groupOffset >= count($sequence))) {
            return self::failure('invalid_sequence', 422, 'La frecuencia, secuencia o turno inicial no coincide con la modalidad.');
        }
        $offsets = [];
        foreach ($offsetInput as $workerId => $offset) {
            $id = filter_var((string) $workerId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $value = self::integer($offset);
            if ($id === false || !in_array((int) $id, $workerIds, true) || $value === null
                || $value < 0 || $value >= count($sequence)) {
                return self::failure('invalid_sequence', 422, 'El turno inicial individual no es válido.');
            }
            $offsets[(int) $id] = $value;
        }
        ksort($offsets, SORT_NUMERIC);
        $dates = ChecadorScheduleRotationPlanner::dates($startDate, $mode, $horizon);
        if ($dates === null || count($dates) * count($workerIds) > 775) {
            return self::failure('invalid_horizon', 422, 'La fecha o el horizonte no corresponde a una programación futura limitada.');
        }

        $reader = new ChecadorWeeklyScheduleSqlReadService();
        $timezone = $reader->timezoneForDate($workplaceId, $startDate);
        if (!ChecadorOperationalPeriod::isIanaTimezone($timezone)) {
            return self::failure('timezone_unresolved', 422, 'No se confirmó la zona horaria laboral de la localidad.');
        }
        $today = ChecadorOperationalPeriod::currentLocalDate($timezone, new DateTimeImmutable('now', new DateTimeZone('UTC')));
        if ($today === null || $startDate <= $today) {
            return self::failure('invalid_effective_date', 422, 'La fecha inicial debe ser posterior al día laboral actual de la localidad.');
        }

        $weeks = [];
        $workersById = [];
        $effectiveByWorkerDate = [];
        $habitualByWorkerDate = [];
        $templates = [];
        $weekSnapshots = [];
        foreach ($dates as $date) {
            $monday = ChecadorWeeklyScheduleService::monday($date);
            if ($monday === null) return self::failure('invalid_horizon', 422, 'No se pudo calcular el periodo semanal de lectura.');
            if (isset($weeks[$monday])) continue;
            $weekTimezone = $reader->timezoneForDate($workplaceId, $date);
            if (!ChecadorOperationalPeriod::isIanaTimezone($weekTimezone)) {
                return self::failure('timezone_unresolved', 422, 'No se confirmó la zona horaria de todas las fechas propuestas.');
            }
            $rosterResult = (new ChecadorAttendanceRosterService())->workersForScheduleWeek($workplaceId, $monday, $weekTimezone, false);
            $rosterById = [];
            foreach ($rosterResult['workers'] ?? [] as $worker) {
                $id = (int) ($worker['worker_id'] ?? 0);
                if ($id > 0) $rosterById[$id] = $worker;
            }
            $selected = [];
            foreach ($workerIds as $workerId) {
                $worker = $rosterById[$workerId] ?? null;
                if (!is_array($worker) || ($worker['has_versioned_membership'] ?? false) !== true) {
                    return self::failure('membership_unverified', 409, 'Uno o más colaboradores no tienen adscripción versionada verificable para el periodo propuesto.');
                }
                $verifiedDates = array_fill_keys(array_filter($worker['versioned_verified_dates'] ?? [], 'is_string'), true);
                $weekDates = array_values(array_filter($dates, static fn(string $target): bool => ChecadorWeeklyScheduleService::monday($target) === $monday));
                foreach ($weekDates as $targetDate) {
                    if (!isset($verifiedDates[$targetDate])) {
                        return self::failure('membership_unverified', 409, 'La adscripción de un colaborador no está acreditada para cada día de la rotación.');
                    }
                }
                $selected[] = $worker;
            }
            $scheduleRead = $reader->readWeek($user, $workplaceId, $monday, $selected);
            if (($scheduleRead['ok'] ?? false) !== true) {
                return self::failure('schedule_unavailable', (int) ($scheduleRead['error']['status'] ?? 503), 'No fue posible confirmar la programación M03 vigente para todas las fechas.');
            }
            $data = $scheduleRead['data'];
            $matrix = ChecadorWeeklyScheduleService::matrix(
                $selected,
                $data['assignments_by_worker'] ?? [],
                $data['templates_by_id'] ?? [],
                $monday
            );
            $effectiveRows = [];
            foreach ($matrix['workers'] ?? [] as $row) $effectiveRows[(int) ($row['worker_id'] ?? 0)] = $row;
            $habitualRows = [];
            foreach ($matrix['habitual_workers'] ?? [] as $row) $habitualRows[(int) ($row['worker_id'] ?? 0)] = $row;
            foreach ($weekDates as $targetDate) {
                foreach ($workerIds as $workerId) {
                    $effectiveByWorkerDate[$workerId][$targetDate] = $effectiveRows[$workerId]['cells'][$targetDate] ?? null;
                    $habitualByWorkerDate[$workerId][$targetDate] = $habitualRows[$workerId]['cells'][$targetDate] ?? null;
                }
            }
            foreach ($data['templates'] ?? [] as $template) {
                if ((int) ($template['es_activo'] ?? 0) === 1) $templates[(int) $template['id']] = $template;
            }
            $weekSnapshots[$monday] = [
                'assignments_by_worker' => $data['assignments_by_worker'] ?? [],
                'templates_by_id' => $data['templates_by_id'] ?? [],
            ];
            $workersById += $rosterById;
            $weeks[$monday] = true;
        }

        foreach ($sequence as $templateId) {
            if (!isset($templates[$templateId])) {
                return self::failure('template_not_allowed', 422, 'Una plantilla no está activa o no pertenece al catálogo autorizado de esta localidad.');
            }
        }
        $workers = [];
        foreach ($workerIds as $workerId) $workers[] = $workersById[$workerId];

        $boundaryDates = [
            'previous' => (new DateTimeImmutable($startDate, new DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d'),
            'next' => (new DateTimeImmutable((string) end($dates), new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d'),
        ];
        $boundaryMembership = [];
        $boundaryByWorkerDate = [];
        $boundaryTimezoneBySide = [];
        $resolver = new WorkerWorkplaceAssignmentResolver();
        foreach ($boundaryDates as $side => $boundaryDate) {
            $boundaryMonday = ChecadorWeeklyScheduleService::monday($boundaryDate);
            if ($boundaryMonday === null) return self::failure('invalid_horizon', 422, 'No se pudo validar el límite de la rotación.');
            if (!isset($weekSnapshots[$boundaryMonday])) {
                $boundaryTimezone = $reader->timezoneForDate($workplaceId, $boundaryDate);
                if (!ChecadorOperationalPeriod::isIanaTimezone($boundaryTimezone)) {
                    return self::failure('timezone_unresolved', 422, 'No se pudo confirmar la zona horaria del límite de la rotación.');
                }
                $boundaryRead = $reader->readWeek($user, $workplaceId, $boundaryMonday, $workers);
                if (($boundaryRead['ok'] ?? false) !== true) {
                    return self::failure('schedule_unavailable', (int) ($boundaryRead['error']['status'] ?? 503), 'No fue posible consultar el horario vigente en el límite de la rotación.');
                }
                $weekSnapshots[$boundaryMonday] = [
                    'assignments_by_worker' => $boundaryRead['data']['assignments_by_worker'] ?? [],
                    'templates_by_id' => $boundaryRead['data']['templates_by_id'] ?? [],
                ];
                foreach ($boundaryRead['data']['templates'] ?? [] as $template) {
                    if ((int) ($template['es_activo'] ?? 0) === 1) $templates[(int) $template['id']] = $template;
                }
            }
            $timezoneAtBoundary = $reader->timezoneForDate($workplaceId, $boundaryDate);
            if (!ChecadorOperationalPeriod::isIanaTimezone($timezoneAtBoundary)) {
                return self::failure('timezone_unresolved', 422, 'No se pudo confirmar la zona horaria del límite de la rotación.');
            }
            $boundaryTimezoneBySide[$side] = $timezoneAtBoundary;
            $boundaryWorkers = [];
            foreach ($workers as $worker) {
                $workerId = (int) ($worker['worker_id'] ?? 0);
                $effectiveAt = (new DateTimeImmutable($boundaryDate . ' 12:00:00', new DateTimeZone($timezoneAtBoundary)))
                    ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
                $membership = $resolver->resolveAssignments($workerId, $effectiveAt);
                $matches = array_values(array_filter($membership['assignments'] ?? [], static fn(array $assignment): bool =>
                    (int) ($assignment['workplace_id'] ?? 0) === $workplaceId));
                $verified = in_array($membership['status'] ?? '', ['RESOLVED_SINGLE', 'RESOLVED_MULTIPLE'], true)
                    && count($matches) === 1;
                $boundaryMembership[$workerId][$side] = $verified
                    ? ['status' => 'verified', 'membership_id' => (int) ($matches[0]['id'] ?? 0)]
                    : ['status' => (string) ($membership['status'] ?? 'DATA_INVALID'), 'membership_id' => null];
                if ($verified) {
                    $boundaryWorkers[] = array_replace($worker, [
                        'verified_dates' => [$boundaryDate], 'versioned_verified_dates' => [$boundaryDate],
                    ]);
                }
            }
            $boundaryData = $weekSnapshots[$boundaryMonday];
            $boundaryMatrix = ChecadorWeeklyScheduleService::matrix(
                $boundaryWorkers,
                $boundaryData['assignments_by_worker'],
                $boundaryData['templates_by_id'],
                $boundaryMonday
            );
            foreach ($boundaryMatrix['workers'] ?? [] as $row) {
                $workerId = (int) ($row['worker_id'] ?? 0);
                if ($workerId < 1) continue;
                $boundaryByWorkerDate[$workerId][$side] = [
                    'date' => $boundaryDate,
                    'cell' => $row['cells'][$boundaryDate] ?? null,
                ];
            }
        }

        $membershipByWorkerDate = [];
        $timezoneByDate = [];
        foreach ($workerIds as $workerId) {
            foreach ($dates as $date) {
                $localityTimezone = $reader->timezoneForDate($workplaceId, $date);
                if (!ChecadorOperationalPeriod::isIanaTimezone($localityTimezone)) {
                    return self::failure('timezone_unresolved', 422, 'No se confirmó la zona horaria de una fecha de la rotación.');
                }
                $timezoneByDate[$date] = $localityTimezone;
                $effectiveAt = (new DateTimeImmutable($date . ' 12:00:00', new DateTimeZone($localityTimezone)))
                    ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
                $membership = $resolver->resolveAssignments($workerId, $effectiveAt);
                $matches = array_values(array_filter($membership['assignments'] ?? [], static fn(array $assignment): bool =>
                    (int) ($assignment['workplace_id'] ?? 0) === $workplaceId));
                if (!in_array($membership['status'] ?? '', ['RESOLVED_SINGLE', 'RESOLVED_MULTIPLE'], true) || count($matches) !== 1) {
                    return self::failure('membership_unverified', 409, 'La adscripción versionada cambió o no pudo confirmarse para cada fecha. Genera una vista previa nueva.');
                }
                $membershipByWorkerDate[$workerId][$date] = (int) ($matches[0]['id'] ?? 0);
            }
        }

        try {
            $materializedRows = Capsule::table('op_rh_v2_jornadas_programadas')
                ->whereIn('id_personal', $workerIds)
                ->where('id_estacion', $workplaceId)
                ->where('fecha_jornada_local', '>=', (string) $dates[0])
                ->where('fecha_jornada_local', '<', (new DateTimeImmutable((string) end($dates), new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d'))
                ->orderBy('id_personal')->orderBy('fecha_jornada_local')->orderBy('id')
                ->get(['id_personal', 'fecha_jornada_local', 'id']);
            $materializedByWorkerDate = [];
            foreach ($materializedRows as $row) {
                $materializedByWorkerDate[(int) $row->id_personal][(string) $row->fecha_jornada_local] = (int) $row->id;
            }
            $coverageRows = Capsule::table('op_rh_v2_worker_workplace_coverage_versions')
                ->whereIn('id_personal', $workerIds)->orderBy('id')->get([
                    'id', 'coverage_uuid', 'id_personal', 'status', 'fecha_desde_local', 'fecha_hasta_local_exclusiva',
                ]);
        } catch (\Throwable) {
            return self::failure('schedule_unavailable', 503, 'No fue posible validar las jornadas materializadas y coberturas existentes.');
        }
        $latestCoverageByWorker = [];
        foreach ($coverageRows as $row) {
            $latestCoverageByWorker[(int) $row->id_personal][(string) $row->coverage_uuid] = [
                'id' => (int) $row->id,
                'status' => (string) $row->status,
                'start_date' => (string) $row->fecha_desde_local,
                'end_date' => (string) $row->fecha_hasta_local_exclusiva,
            ];
        }
        $coverageConflicts = [];
        $horizonEndExclusive = (new DateTimeImmutable((string) end($dates), new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d');
        foreach ($latestCoverageByWorker as $workerId => $versions) {
            foreach ($versions as $coverage) {
                if (!in_array($coverage['status'], ['REQUESTED', 'AUTHORIZED'], true)
                    || $coverage['start_date'] >= $horizonEndExclusive || $coverage['end_date'] <= (string) $dates[0]) continue;
                $coverageConflicts[] = ['worker_id' => $workerId, 'coverage' => $coverage];
            }
        }

        $incidencesByWorker = [];
        $incidenceReadComplete = true;
        $incidenceService = new ChecadorAdministrativeIncidenceSqlService();
        foreach ($workerIds as $workerId) $incidencesByWorker[$workerId] = [];
        $incidencePage = 1;
        $incidencePageCount = 1;
        while ($incidencePage <= $incidencePageCount && $incidencePage <= 50) {
            $incidences = $incidenceService->listForWorkplace($user, $workplaceId, [
                'worker_ids' => $workerIds,
                'start_date' => $startDate,
                'end_date' => (string) end($dates),
            ], $incidencePage, 100);
            if (($incidences['ok'] ?? false) !== true) {
                $incidenceReadComplete = false;
                break;
            }
            $items = $incidences['data']['items'] ?? [];
            $pagination = $incidences['data']['pagination'] ?? [];
            $incidencePageCount = max(1, (int) ($pagination['total_pages'] ?? 1));
            foreach (array_values(array_filter($items, 'is_array')) as $item) {
                $workerId = (int) ($item['worker_id'] ?? 0);
                if (!isset($incidencesByWorker[$workerId])) {
                    $incidenceReadComplete = false;
                    continue;
                }
                $labels = [
                    'VACATION' => 'Vacaciones', 'PERMISSION' => 'Permiso', 'DISABILITY' => 'Incapacidad',
                    'AUTHORIZED_LATENESS' => 'Retardo autorizado', 'AUTHORIZED_EARLY_DEPARTURE' => 'Salida anticipada autorizada',
                    'OFFICIAL_MISSION' => 'Misión oficial',
                ];
                $incidencesByWorker[$workerId][] = $item + ['category_label' => ($labels[(string) ($item['category'] ?? '')] ?? 'Incidencia')
                    . ' · ' . (string) ($item['current_status'] ?? 'estado no disponible')];
            }
            $incidencePage++;
        }
        if ($incidencePage <= $incidencePageCount) $incidenceReadComplete = false;

        $preview = ChecadorScheduleRotationPlanner::build(
            $startDate, $mode, $workers, $dates, $effectiveByWorkerDate, $habitualByWorkerDate,
            $templates, $sequence, $groupOffset, $offsets, $incidencesByWorker, $boundaryByWorkerDate
        );
        if (($preview['ok'] ?? false) !== true) return self::failure((string) ($preview['error'] ?? 'invalid_request'), 422, 'No se pudo preparar la propuesta de rotación.');
        $preview['horizon'] = $horizon;
        $preview['timezone'] = $timezone;
        $preview['incidence_read_complete'] = $incidenceReadComplete;
        $entryIndexes = [];
        foreach ($preview['entries'] as $index => $entry) {
            $entryIndexes[(int) $entry['worker_id']][(string) $entry['date']] = $index;
        }
        foreach ($materializedByWorkerDate as $workerId => $days) {
            foreach ($days as $date => $journeyId) {
                $index = $entryIndexes[$workerId][$date] ?? null;
                if ($index === null) continue;
                $message = 'Ya existe una jornada materializada para esta fecha; no se modificará.';
                $preview['entries'][$index]['status'] = 'blocked';
                $preview['entries'][$index]['reasons'][] = $message;
                $preview['conflicts'][] = ['worker_id' => (int) $workerId, 'date' => $date, 'message' => $message];
            }
        }
        foreach ($coverageConflicts as $conflict) {
            $coverage = $conflict['coverage'];
            foreach ($dates as $date) {
                if ($date < $coverage['start_date'] || $date >= $coverage['end_date']) continue;
                $index = $entryIndexes[(int) $conflict['worker_id']][$date] ?? null;
                if ($index === null) continue;
                $message = 'Hay una solicitud o cobertura autorizada que se cruza con esta fecha; resuélvela antes de rotar.';
                $preview['entries'][$index]['status'] = 'blocked';
                $preview['entries'][$index]['reasons'][] = $message;
                $preview['conflicts'][] = ['worker_id' => (int) $conflict['worker_id'], 'date' => $date, 'message' => $message];
            }
        }
        foreach ($boundaryMembership as $workerId => $sides) {
            foreach ($sides as $side => $membership) {
                if (($membership['status'] ?? '') === 'verified' || ($membership['status'] ?? '') === 'RESOLVED_NONE') continue;
                $message = 'No se pudo verificar el contexto laboral inmediatamente ' . ($side === 'previous' ? 'anterior' : 'posterior') . ' a la rotación.';
                $preview['conflicts'][] = ['worker_id' => (int) $workerId, 'date' => $boundaryDates[$side], 'message' => $message];
            }
        }
        $postHorizon = [];
        foreach ($workers as $worker) {
            $workerId = (int) ($worker['worker_id'] ?? 0);
            $cell = $boundaryByWorkerDate[$workerId]['next']['cell'] ?? null;
            $membership = $boundaryMembership[$workerId]['next'] ?? [];
            $postHorizon[] = [
                'worker_id' => $workerId,
                'worker_name' => (string) ($worker['full_name'] ?? 'Colaborador'),
                'date' => $boundaryDates['next'],
                'status' => ($membership['status'] ?? '') === 'verified' && is_array($cell)
                    ? (string) ($cell['status'] ?? 'unknown') : 'membership_unverified',
                'assignment_type' => is_array($cell) ? ($cell['assignment_type'] ?? null) : null,
                'label' => ($membership['status'] ?? '') === 'verified' && is_array($cell)
                    ? (string) ($cell['label'] ?? 'Horario no confirmado')
                    : 'Sin horario consultable en esta localidad',
            ];
        }
        $preview['post_horizon'] = $postHorizon;
        $preview['_before_assignments'] = [];
        foreach ($workerIds as $workerId) {
            foreach ($dates as $date) {
                $cell = $effectiveByWorkerDate[$workerId][$date] ?? null;
                $assignment = is_array($cell) && is_array($cell['assignment'] ?? null)
                    ? $cell['assignment'] : null;
                if ($assignment === null) {
                    $preview['_before_assignments'][$workerId][$date] = null;
                } else {
                    $preview['_before_assignments'][$workerId][$date] = $assignment;
                }
            }
        }
        if (!$incidenceReadComplete) {
            $preview['warnings'][] = [
                'worker_id' => 0, 'date' => $startDate,
                'message' => 'La consulta autorizada de incidencias M06 no estuvo disponible para todos los colaboradores; deben revisarse antes de cualquier confirmación.',
            ];
        }
        $preview['can_confirm'] = $preview['conflicts'] === []
            && count(array_filter($preview['entries'], static fn(array $entry): bool => ($entry['status'] ?? '') !== 'ready')) === 0;
        $preview['confirmation_block'] = $preview['can_confirm']
            ? 'La propuesta coincide con las fuentes M03/M04 consultadas y podrá confirmarse mientras no cambien antes de guardar.'
            : 'Resuelve los conflictos y genera una vista previa nueva antes de confirmar.';
        $templateFacts = [];
        $preview['_template_versions'] = [];
        foreach ($sequence as $templateId) {
            $templateFacts[$templateId] = $templates[$templateId] ?? null;
            $preview['_template_versions'][$templateId] = (int) ($templates[$templateId]['version'] ?? 0);
        }
        $canonicalFacts = [
            'workplace_id' => $workplaceId,
            'start_date' => $startDate,
            'mode' => $mode,
            'horizon' => $horizon,
            'worker_ids' => $workerIds,
            'sequence' => $sequence,
            'group_offset' => $groupOffset,
            'worker_offsets' => $offsets,
            'reason' => $reason,
            'dates' => $dates,
            'memberships' => $membershipByWorkerDate,
            'timezone_by_date' => $timezoneByDate,
            'effective_schedule' => $effectiveByWorkerDate,
            'habitual_schedule' => $habitualByWorkerDate,
            'boundary_membership' => $boundaryMembership,
            'boundary_timezone' => $boundaryTimezoneBySide,
            'boundary_schedule' => $boundaryByWorkerDate,
            'templates' => $templateFacts,
            'coverage' => $latestCoverageByWorker,
            'materialized' => $materializedByWorkerDate,
            'entries' => $preview['entries'],
            'post_horizon' => $postHorizon,
        ];
        $encodedFacts = json_encode($canonicalFacts, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $preview['_confirmation_fingerprint'] = hash('sha256', $encodedFacts);
        return ['ok' => true, 'workplace_id' => $workplaceId, 'preview' => $preview];
    }

    /** @return list<int>|null */
    private static function positiveIds(mixed $value, int $max): ?array
    {
        if (!is_array($value) || $value === [] || count($value) > $max) return null;
        $ids = [];
        foreach ($value as $item) {
            if (!is_int($item) && !is_string($item)) return null;
            $id = filter_var($item, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) return null;
            $ids[] = (int) $id;
        }
        return $ids;
    }

    private static function integer(mixed $value): ?int
    {
        if (!is_int($value) && !is_string($value)) return null;
        $parsed = filter_var($value, FILTER_VALIDATE_INT);
        return $parsed === false ? null : (int) $parsed;
    }

    private static function isDate(string $value): bool
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        return $date !== false && $date->format('Y-m-d') === $value && !array_filter(DateTimeImmutable::getLastErrors() ?: []);
    }

    /** @return array<string,mixed> */
    private static function failure(string $code, int $status, string $message): array
    {
        return ['ok' => false, 'code' => $code, 'status' => $status, 'message' => $message];
    }
}
