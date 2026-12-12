<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Capsule\Manager as Capsule;
use Throwable;

/**
 * Strictly read-only SQL data engine for REP-01 (Integral Reports in hours)
 * and NOM-01 (Payroll & Attendance consolidation).
 *
 * Guarantees:
 * - Zero database writes (reentrant SET TRANSACTION READ ONLY snapshot on MariaDB/MySQL).
 * - Zero HTTP calls to API V2; consumes persisted canonical MariaDB projections only.
 * - Zero recalculation of journeys from raw punches; deduplicates strictly to effective revisions.
 * - Internal calculation unit is integer seconds; sums seconds first, converts to HH:mm / Excel / decimal at the end.
 * - Never masks NULL/uncalculated/PENDING_SYNC as zero ("No determinado").
 * - Never treats candidate out-of-schedule seconds as authorized overtime.
 * - Never infers absences or credited rests from missing punches or schedules alone.
 * - Never filters out synthetic workers by name.
 * - Never queries biometric templates, PIN secrets, HMAC keys, or individual salaries.
 */
final class ChecadorIntegralReportSqlReadService
{
    public const DEFAULT_TIMEZONE = 'America/Mexico_City';
    public const MAX_RANGE_DAYS = 31;
    public const MAX_JOURNEYS = 10000;
    public const MAX_PUNCHES = 25000;
    public const MAX_INCIDENCES = 5000;

    private const WEEKDAYS_ES = [
        1 => 'Lunes',
        2 => 'Martes',
        3 => 'Miércoles',
        4 => 'Jueves',
        5 => 'Viernes',
        6 => 'Sábado',
        7 => 'Domingo',
    ];

    private const MONTHS_ES = [
        1 => 'enero', 2 => 'febrero', 3 => 'marzo', 4 => 'abril',
        5 => 'mayo', 6 => 'junio', 7 => 'julio', 8 => 'agosto',
        9 => 'septiembre', 10 => 'octubre', 11 => 'noviembre', 12 => 'diciembre',
    ];

    /** @var callable():DateTimeImmutable */
    private $clock;

    /** @var callable(int):?int */
    private $stationResolver;

    /** @param callable():DateTimeImmutable|null $clock @param callable(int):?int|null $stationResolver */
    public function __construct(?callable $clock = null, ?callable $stationResolver = null)
    {
        $this->clock = $clock ?? static fn(): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $this->stationResolver = $stationResolver ?? static fn(int $localityId): ?int => self::resolvePhysicalStationId($localityId);
    }

    /**
     * Resolve a report or payroll period reusing PER-01 (ChecadorPayrollPeriodService)
     * and RecibosNominaService rules.
     *
     * Modes:
     * - auto_payroll: automatically follows station periodicity (weekly Thu-Wed or fortnightly 1-15/16-end)
     * - weekly / fortnightly: explicit report cadence via ChecadorPayrollPeriodService, independent of the station's auto-payroll setting
     * - monthly: calendar month
     * - custom: explicit from_date..to_date (<= 31 days)
     *
     * @param array<string,mixed> $params
     * @return array<string,mixed>|null
     */
    public function resolvePeriod(int $localityId, array $params): ?array
    {
        if ($localityId < 1) {
            return null;
        }
        $nowUtc = ($this->clock)();
        $tz = new DateTimeZone(self::DEFAULT_TIMEZONE);
        $todayLocal = $nowUtc->setTimezone($tz)->format('Y-m-d');

        $mode = strtolower(trim((string) ($params['mode'] ?? 'weekly')));
        if (!in_array($mode, ['auto_payroll', 'weekly', 'fortnightly', 'monthly', 'custom'], true)) {
            return null;
        }

        $direction = strtolower(trim((string) ($params['direction'] ?? 'current')));
        if (!in_array($direction, ['previous', 'current', 'next'], true)) {
            $direction = 'current';
        }

        $isStationWeekly = RecibosNominaService::esSemanal($localityId);
        $payrollPeriodicity = $isStationWeekly ? 'week' : 'fortnight';
        $payrollPeriodicityLabel = $isStationWeekly ? 'Semanal (jueves a miércoles)' : 'Quincenal (1–15 / 16–fin de mes)';

        $anchorDate = self::parseCivilDate((string) ($params['anchor_date'] ?? '')) !== null
            ? trim((string) $params['anchor_date'])
            : $todayLocal;

        $yearInput = isset($params['year']) && is_numeric($params['year']) ? (int) $params['year'] : null;
        $numberInput = isset($params['number']) && is_numeric($params['number']) ? (int) $params['number'] : null;
        $monthInput = isset($params['month']) && is_numeric($params['month']) ? (int) $params['month'] : null;

        $startDate = '';
        $endDate = '';
        $label = '';
        $periodType = $mode;
        $resolvedYear = (int) substr($anchorDate, 0, 4);
        $resolvedNumber = null;
        $resolvedMonth = (int) substr($anchorDate, 5, 2);
        $periodDates = [];

        if ($mode === 'auto_payroll' || $mode === 'weekly' || $mode === 'fortnightly') {
            // Strictly delegate ALL weekly, fortnightly, and automatic payroll period resolution
            // to Codex's canonical PER-01 service (ChecadorPayrollPeriodService) — ZERO duplicate period resolver!
            if ($mode === 'auto_payroll') {
                $period = ($yearInput !== null && $numberInput !== null)
                    ? ChecadorPayrollPeriodService::byNumber($localityId, $yearInput, $numberInput)
                    : ChecadorPayrollPeriodService::currentForDate($localityId, $anchorDate);
            } else {
                $explicitCadence = $mode === 'weekly'
                    ? ChecadorPayrollPeriodConfigurationService::WEEKLY
                    : ChecadorPayrollPeriodConfigurationService::FORTNIGHTLY;
                $period = ($yearInput !== null && $numberInput !== null)
                    ? ChecadorPayrollPeriodService::byCadenceNumber($localityId, $explicitCadence, $yearInput, $numberInput)
                    : ChecadorPayrollPeriodService::currentForCadence($localityId, $explicitCadence, $anchorDate);
            }
            if ($period === null) {
                return null;
            }
            if ($direction === 'previous') {
                $period = $mode === 'auto_payroll'
                    ? ChecadorPayrollPeriodService::adjacent($period, -1)
                    : ChecadorPayrollPeriodService::adjacentForCadence($period, -1);
            } elseif ($direction === 'next') {
                $period = $mode === 'auto_payroll'
                    ? ChecadorPayrollPeriodService::adjacent($period, 1)
                    : ChecadorPayrollPeriodService::adjacentForCadence($period, 1);
            }
            if ($period === null) {
                return null;
            }
            $startDate = (string) $period['start_date'];
            $endDate = (string) $period['end_date'];
            $periodType = (string) $period['type'];
            $resolvedYear = (int) $period['year'];
            $resolvedNumber = (int) $period['number'];
            $resolvedMonth = (int) substr($startDate, 5, 2);
            $periodDates = is_array($period['dates'] ?? null) ? $period['dates'] : [];
            $payrollPeriodicity = $periodType;
            $payrollPeriodicityLabel = $periodType === 'week'
                ? 'Semanal (jueves a miércoles)'
                : 'Quincenal (1–15 / 16–fin de mes)';
            $prefix = $periodType === 'week'
                ? sprintf('Semana %d de %d · Jue–Mié', $resolvedNumber, $resolvedYear)
                : sprintf('Quincena %d de %d', $resolvedNumber, $resolvedYear);
            $label = sprintf(
                '%s (%s a %s)',
                $prefix,
                self::formatCivilDateEsMx($startDate),
                self::formatCivilDateEsMx($endDate)
            );
        } elseif ($mode === 'monthly') {
            $y = $yearInput !== null && $yearInput >= 2000 && $yearInput <= 2100 ? $yearInput : (int) substr($anchorDate, 0, 4);
            $m = $monthInput !== null && $monthInput >= 1 && $monthInput <= 12 ? $monthInput : (int) substr($anchorDate, 5, 2);
            $first = DateTimeImmutable::createFromFormat('!Y-m-d', sprintf('%04d-%02d-01', $y, $m), new DateTimeZone('UTC'));
            if ($first === false) {
                return null;
            }
            if ($direction === 'previous') {
                $first = $first->modify('-1 month');
            } elseif ($direction === 'next') {
                $first = $first->modify('+1 month');
            }
            $last = $first->modify('last day of this month');
            $startDate = $first->format('Y-m-d');
            $endDate = $last->format('Y-m-d');
            $periodType = 'month';
            $resolvedYear = (int) $first->format('Y');
            $resolvedMonth = (int) $first->format('n');
            $monthName = ucfirst(self::MONTHS_ES[$resolvedMonth] ?? '');
            $label = sprintf('%s %d (%s a %s)', $monthName, $resolvedYear, self::formatCivilDateEsMx($startDate), self::formatCivilDateEsMx($endDate));
        } else {
            $from = trim((string) ($params['from_date'] ?? ''));
            $to = trim((string) ($params['to_date'] ?? ''));
            $startObj = self::parseCivilDate($from);
            $endObj = self::parseCivilDate($to);
            if ($startObj === null || $endObj === null || $endObj < $startObj) {
                return null;
            }
            $spanDays = (int) $startObj->diff($endObj)->format('%a') + 1;
            if ($spanDays > self::MAX_RANGE_DAYS) {
                return null;
            }
            if ($direction === 'previous') {
                $endObj = $startObj->modify('-1 day');
                $startObj = $endObj->modify('-' . ($spanDays - 1) . ' days');
            } elseif ($direction === 'next') {
                $startObj = $endObj->modify('+1 day');
                $endObj = $startObj->modify('+' . ($spanDays - 1) . ' days');
            }
            $startDate = $startObj->format('Y-m-d');
            $endDate = $endObj->format('Y-m-d');
            $periodType = 'custom';
            $resolvedYear = (int) $startObj->format('Y');
            $resolvedMonth = (int) $startObj->format('n');
            $label = sprintf('Rango personalizado (%s a %s)', self::formatCivilDateEsMx($startDate), self::formatCivilDateEsMx($endDate));
        }

        $startObj = self::parseCivilDate($startDate);
        $endObj = self::parseCivilDate($endDate);
        if ($startObj === null || $endObj === null || $endObj < $startObj) {
            return null;
        }
        $daysCount = (int) $startObj->diff($endObj)->format('%a') + 1;
        if ($daysCount > self::MAX_RANGE_DAYS) {
            return null;
        }

        $includesFutureDays = strcmp($endDate, $todayLocal) >= 0;
        $periodState = $includesFutureDays ? 'open_or_current' : 'elapsed';
        $periodStateLabel = $includesFutureDays
            ? 'Periodo en curso o con días futuros (resultados provisionales)'
            : 'Periodo transcurrido';

        $prevAnchor = $startObj->modify('-1 day')->format('Y-m-d');
        $nextAnchor = $endObj->modify('+1 day')->format('Y-m-d');

        if ($periodDates === []) {
            foreach (self::dateRangeList($startDate, $endDate) as $d) {
                $periodDates[] = ['date' => $d];
            }
        }

        return [
            'mode' => $mode,
            'period_type' => $periodType,
            'label' => $label,
            'year' => $resolvedYear,
            'number' => $resolvedNumber,
            'month' => $resolvedMonth,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'dates' => $periodDates,
            'days_count' => $daysCount,
            'today_local' => $todayLocal,
            'includes_future_days' => $includesFutureDays,
            'period_state' => $periodState,
            'period_state_label' => $periodStateLabel,
            'payroll_periodicity' => $payrollPeriodicity,
            'payroll_periodicity_label' => $payrollPeriodicityLabel,
            'prev_anchor' => $prevAnchor,
            'next_anchor' => $nextAnchor,
        ];
    }

    /**
     * Build the complete integral dataset for REP-01 (7-sheet workbook + UI preview)
     * or NOM-01 (Payroll consolidation + Excel export).
     *
     * @param array<string,mixed> $period Resolved period from resolvePeriod()
     * @param array<string,mixed> $options ['worker_id' => ?int, 'workplace_name' => string, 'actor_name' => string, 'include_payroll_references' => bool]
     * @return array{ok:bool,data?:array<string,mixed>,error?:string,message?:string}
     */
    public function buildIntegralDataset(int $localityId, array $period, array $options = []): array
    {
        $startDate = (string) ($period['start_date'] ?? '');
        $endDate = (string) ($period['end_date'] ?? '');
        if ($localityId < 1 || self::parseCivilDate($startDate) === null || self::parseCivilDate($endDate) === null || $endDate < $startDate) {
            return ['ok' => false, 'error' => 'invalid_period', 'message' => 'El periodo solicitado no es válido.'];
        }
        $startObj = self::parseCivilDate($startDate);
        $endObj = self::parseCivilDate($endDate);
        if ($startObj === null || $endObj === null || ((int) $startObj->diff($endObj)->format('%a') + 1) > self::MAX_RANGE_DAYS) {
            return ['ok' => false, 'error' => 'range_too_large', 'message' => 'El periodo excede el máximo seguro de 31 días naturales.'];
        }

        $workerIdFilter = isset($options['worker_id']) && is_numeric($options['worker_id']) && (int) $options['worker_id'] > 0
            ? (int) $options['worker_id']
            : null;
        $workplaceName = trim((string) ($options['workplace_name'] ?? 'Estación autorizada'));
        $actorName = trim((string) ($options['actor_name'] ?? 'Usuario autorizado'));
        $includePayrollReferences = !empty($options['include_payroll_references']);

        return $this->runReadOnlySnapshot(function () use (
            $localityId, $period, $startDate, $endDate, $workerIdFilter, $workplaceName, $actorName, $includePayrollReferences
        ): array {
            $c = Capsule::connection('default');
            $schema = Capsule::schema('default');
            $nowUtc = ($this->clock)();
            $timezone = $this->resolveLocalityTimezone($c, $schema, $localityId, $startDate);
            [$utcFrom, $utcToExclusive] = self::utcWindowForCivilDates($startDate, $endDate, $timezone);

            $localityMap = $this->loadLocalityNames($c, $schema);
            if ($workplaceName === '' && isset($localityMap[$localityId])) {
                $workplaceName = $localityMap[$localityId];
            }
            $positionMap = $this->loadPositionNames($c, $schema);
            $holidaysMap = $this->loadInstitutionalHolidays($c, $schema);
            $physicalStationId = ($this->stationResolver)($localityId);
            $stationQueryIds = array_values(array_unique(array_filter(
                [$localityId, $physicalStationId],
                static fn(mixed $v): bool => is_int($v) && $v > 0
            )));

            // 1. Load canonical journeys for the locality/station & period (never truncated silently)
            $journeyRows = [];
            $templateNames = [];
            $templateSegmentsByTemplate = [];
            if ($schema->hasTable('op_rh_v2_jornadas_programadas')) {
                $jq = $c->table('op_rh_v2_jornadas_programadas')
                    ->whereIn('id_estacion', [$localityId])
                    ->whereBetween('fecha_jornada_local', [$startDate, $endDate]);
                if ($workerIdFilter !== null) {
                    $jq->where('id_personal', $workerIdFilter);
                }
                $fetched = $jq->orderBy('fecha_jornada_local')
                    ->orderBy('id_personal')
                    ->orderBy('id')
                    ->limit(self::MAX_JOURNEYS + 1)
                    ->get([
                        'id', 'id_personal', 'id_estacion', 'fecha_jornada_local',
                        'id_plantilla_origen', 'tipo_jornada', 'scheduled_start_utc',
                        'scheduled_end_utc', 'timezone_local', 'payload_segmentos_json',
                    ]);
                if ($fetched->count() > self::MAX_JOURNEYS) {
                    return [
                        'ok' => false,
                        'error' => 'result_limit_exceeded',
                        'message' => 'La consulta excede el límite seguro de ' . self::MAX_JOURNEYS . ' jornadas. Selecciona un periodo más corto o un colaborador específico.',
                    ];
                }
                $journeyRows = $fetched->all();

                $tplIds = [];
                foreach ($journeyRows as $jr) {
                    if ($jr->id_plantilla_origen !== null && (int) $jr->id_plantilla_origen > 0) {
                        $tplIds[(int) $jr->id_plantilla_origen] = true;
                    }
                }
                if ($tplIds !== [] && $schema->hasTable('op_rh_v2_turnos_plantillas')) {
                    foreach ($c->table('op_rh_v2_turnos_plantillas')->whereIn('id', array_keys($tplIds))->get(['id', 'nombre', 'tipo_turno']) as $tr) {
                        $templateNames[(int) $tr->id] = trim((string) ($tr->nombre ?? ''));
                    }
                }
                if ($tplIds !== [] && $schema->hasTable('op_rh_v2_turnos_segmentos')) {
                    foreach ($c->table('op_rh_v2_turnos_segmentos')->whereIn('id_plantilla', array_keys($tplIds))->orderBy('ordinal')->get([
                        'id_plantilla', 'ordinal', 'tipo_segmento', 'hora_inicio_local', 'hora_fin_local', 'dia_offset_inicio', 'dia_offset_fin',
                    ]) as $ts) {
                        $templateSegmentsByTemplate[(int) $ts->id_plantilla][] = $ts;
                    }
                }
            }

            $journeyIds = array_map(static fn(object $r): int => (int) $r->id, $journeyRows);

            // 2. Load effective pairing, calculation, segment calculations, and admin evaluations (DEDUPLICATED!)
            $pairingsByJourney = [];
            if ($journeyIds !== [] && $schema->hasTable('op_rh_v2_pareos_jornada')) {
                foreach ($c->table('op_rh_v2_pareos_jornada')
                    ->whereIn('id_jornada_programada', $journeyIds)
                    ->get(['id', 'id_jornada_programada', 'revision_numero', 'estado_completitud_l2', 'estado_pareo', 'creado_at_utc']) as $pr) {
                    $pairingsByJourney[(int) $pr->id_jornada_programada][] = $pr;
                }
            }

            $calcsByJourney = [];
            $totalHistoricalCalcRevisions = 0;
            if ($journeyIds !== [] && $schema->hasTable('op_rh_v2_calculos_jornada')) {
                foreach ($c->table('op_rh_v2_calculos_jornada')
                    ->whereIn('id_jornada_programada', $journeyIds)
                    ->get([
                        'id', 'id_jornada_programada', 'id_pareo_jornada', 'revision_numero',
                        'estado_calculo', 'segundos_programados_totales', 'segundos_trabajados_totales',
                        'segundos_candidatos_fuera_horario', 'creado_at_utc',
                    ]) as $cr) {
                    $calcsByJourney[(int) $cr->id_jornada_programada][] = $cr;
                    $totalHistoricalCalcRevisions++;
                }
            }

            $evalsByJourney = [];
            if ($journeyIds !== [] && $schema->hasTable('op_rh_v2_evaluaciones_administrativas')) {
                $evalCols = ['id', 'id_jornada_programada', 'id_calculo_jornada', 'revision_numero', 'estado_evaluacion', 'estado_revision_humana', 'creado_at_utc'];
                if ($schema->hasColumn('op_rh_v2_evaluaciones_administrativas', 'estado_retardo_automatico')) {
                    $evalCols[] = 'estado_retardo_automatico';
                }
                foreach ($c->table('op_rh_v2_evaluaciones_administrativas')
                    ->whereIn('id_jornada_programada', $journeyIds)
                    ->get($evalCols) as $er) {
                    $evalsByJourney[(int) $er->id_jornada_programada][] = $er;
                }
            }

            $effectivePairings = [];
            $effectiveCalcs = [];
            $effectiveEvals = [];
            $effectivePairingIds = [];
            $effectiveCalcIds = [];

            foreach ($journeyRows as $jr) {
                $jid = (int) $jr->id;
                $ep = self::pickEffectiveRevision($pairingsByJourney[$jid] ?? []);
                $ec = self::pickEffectiveCalculation($calcsByJourney[$jid] ?? [], $ep !== null ? (int) $ep->id : null);
                $ee = self::pickEffectiveEvaluation($evalsByJourney[$jid] ?? [], $ec !== null ? (int) $ec->id : null);
                $effectivePairings[$jid] = $ep;
                $effectiveCalcs[$jid] = $ec;
                $effectiveEvals[$jid] = $ee;
                if ($ep !== null) {
                    $effectivePairingIds[] = (int) $ep->id;
                }
                if ($ec !== null) {
                    $effectiveCalcIds[] = (int) $ec->id;
                }
            }

            // Effective pairing segments -> actual first entry / last exit punch timestamps
            $pairingSegmentsByPairing = [];
            $punchIdsFromSegments = [];
            if ($effectivePairingIds !== [] && $schema->hasTable('op_rh_v2_pareos_segmentos')) {
                foreach ($c->table('op_rh_v2_pareos_segmentos')
                    ->whereIn('id_pareo_jornada', $effectivePairingIds)
                    ->orderBy('ordinal_segmento')
                    ->get(['id', 'id_pareo_jornada', 'ordinal_segmento', 'id_marcacion_entrada', 'id_marcacion_salida', 'estado_segmento']) as $ps) {
                    $pairingSegmentsByPairing[(int) $ps->id_pareo_jornada][] = $ps;
                    if ($ps->id_marcacion_entrada !== null) {
                        $punchIdsFromSegments[(int) $ps->id_marcacion_entrada] = true;
                    }
                    if ($ps->id_marcacion_salida !== null) {
                        $punchIdsFromSegments[(int) $ps->id_marcacion_salida] = true;
                    }
                }
            }

            $segmentPunchesById = [];
            if ($punchIdsFromSegments !== [] && $schema->hasTable('op_rh_v2_marcaciones_crudas')) {
                foreach ($c->table('op_rh_v2_marcaciones_crudas')
                    ->whereIn('id', array_keys($punchIdsFromSegments))
                    ->get(['id', 'ocurrido_at_utc', 'effective_timezone']) as $mp) {
                    $segmentPunchesById[(int) $mp->id] = $mp;
                }
            }

            // Effective calculation segments -> tardiness, early departure, credited breaks (NEVER invented!)
            $calcSegmentsByCalc = [];
            if ($effectiveCalcIds !== [] && $schema->hasTable('op_rh_v2_calculos_segmentos')) {
                foreach ($c->table('op_rh_v2_calculos_segmentos')
                    ->whereIn('id_calculo_jornada', $effectiveCalcIds)
                    ->orderBy('ordinal_segmento')
                    ->get([
                        'id', 'id_calculo_jornada', 'id_pareo_segmento', 'ordinal_segmento',
                        'tipo_segmento', 'estado_segmento', 'segundos_programados',
                        'segundos_trabajados', 'delta_llegada_segundos', 'delta_salida_segundos',
                        'segundos_candidatos_fuera_horario',
                    ]) as $cs) {
                    $calcSegmentsByCalc[(int) $cs->id_calculo_jornada][] = $cs;
                }
            }

            // 3. Load raw punches for the locality/station & period (never truncated silently, zero secrets!)
            $rawPunchRows = [];
            $deviceNames = [];
            if ($schema->hasTable('op_rh_v2_marcaciones_crudas')) {
                $pq = $c->table('op_rh_v2_marcaciones_crudas')
                    ->whereIn('id_estacion_resuelta', $stationQueryIds)
                    ->where('ocurrido_at_utc', '>=', $utcFrom)
                    ->where('ocurrido_at_utc', '<', $utcToExclusive);
                if ($workerIdFilter !== null) {
                    $pq->where('id_personal_resuelto', $workerIdFilter);
                }
                $pFetched = $pq->orderBy('ocurrido_at_utc')
                    ->orderBy('id')
                    ->limit(self::MAX_PUNCHES + 1)
                    ->get([
                        'id', 'event_uuid', 'id_dispositivo', 'id_estacion_resuelta',
                        'id_personal_resuelto', 'effective_timezone', 'ocurrido_at_utc',
                        'recibido_at_utc', 'metodo_captura', 'processing_status',
                    ]);
                if ($pFetched->count() > self::MAX_PUNCHES) {
                    return [
                        'ok' => false,
                        'error' => 'result_limit_exceeded',
                        'message' => 'La consulta excede el límite seguro de ' . self::MAX_PUNCHES . ' marcaciones. Acorta el rango o filtra por colaborador.',
                    ];
                }
                $rawPunchRows = $pFetched->all();

                $devIds = [];
                foreach ($rawPunchRows as $pr) {
                    if ($pr->id_dispositivo !== null && (int) $pr->id_dispositivo > 0) {
                        $devIds[(int) $pr->id_dispositivo] = true;
                    }
                }
                if ($devIds !== [] && $schema->hasTable('op_rh_v2_dispositivos')) {
                    foreach ($c->table('op_rh_v2_dispositivos')->whereIn('id', array_keys($devIds))->get(['id', 'nombre']) as $dr) {
                        $deviceNames[(int) $dr->id] = trim((string) ($dr->nombre ?? ''));
                    }
                }
            }

            $rawPunchIds = array_map(static fn(object $r): int => (int) $r->id, $rawPunchRows);
            $creditedLaborDatesByPunch = $this->resolveCreditedLaborDatesByPunch($c, $schema, $rawPunchIds);

            // 4. Load incidences (effective revision only!) & administrative applications
            $incidenceRows = [];
            $incidenceRevisionsByMaster = [];
            $incidenceAppsByRevision = [];
            $incidenceAppsByJourney = [];
            $actorIds = [];
            if ($schema->hasTable('op_rh_v2_incidencias_maestro')) {
                $iq = $c->table('op_rh_v2_incidencias_maestro')
                    ->where('id_localidad', $localityId)
                    ->where('fecha_inicio_local', '<=', $endDate)
                    ->where('fecha_fin_local', '>=', $startDate);
                if ($workerIdFilter !== null) {
                    $iq->where('id_personal', $workerIdFilter);
                }
                $iFetched = $iq->orderBy('fecha_inicio_local')
                    ->orderBy('id')
                    ->limit(self::MAX_INCIDENCES + 1)
                    ->get([
                        'id', 'uuid_incidencia', 'id_personal', 'id_estacion', 'id_localidad',
                        'tipo_incidencia', 'alcance_incidencia', 'fecha_inicio_local',
                        'fecha_fin_local', 'estado_actual', 'revision_actual', 'creado_at_utc', 'actualizado_at_utc',
                    ]);
                if ($iFetched->count() > self::MAX_INCIDENCES) {
                    return [
                        'ok' => false,
                        'error' => 'result_limit_exceeded',
                        'message' => 'La consulta excede el límite seguro de ' . self::MAX_INCIDENCES . ' incidencias.',
                    ];
                }
                $incidenceRows = $iFetched->all();
                $masterIds = array_map(static fn(object $r): int => (int) $r->id, $incidenceRows);

                if ($masterIds !== [] && $schema->hasTable('op_rh_v2_incidencias_revisiones')) {
                    foreach ($c->table('op_rh_v2_incidencias_revisiones')
                        ->whereIn('id_incidencia_maestro', $masterIds)
                        ->orderBy('revision_numero')
                        ->orderBy('id')
                        ->get([
                            'id', 'id_incidencia_maestro', 'revision_numero', 'estado_revision',
                            'motivo', 'creado_por_usuario_id', 'aprobado_por_usuario_id', 'creado_at_utc',
                        ]) as $rv) {
                        $mid = (int) $rv->id_incidencia_maestro;
                        $incidenceRevisionsByMaster[$mid][] = $rv;
                        if ($rv->creado_por_usuario_id !== null) {
                            $actorIds[(int) $rv->creado_por_usuario_id] = true;
                        }
                        if ($rv->aprobado_por_usuario_id !== null) {
                            $actorIds[(int) $rv->aprobado_por_usuario_id] = true;
                        }
                    }

                    $revIds = [];
                    foreach ($incidenceRevisionsByMaster as $revs) {
                        foreach ($revs as $rv) {
                            $revIds[] = (int) $rv->id;
                        }
                    }
                    if ($revIds !== [] && $schema->hasTable('op_rh_v2_incidencias_aplicaciones')) {
                        foreach ($c->table('op_rh_v2_incidencias_aplicaciones')
                            ->whereIn('id_incidencia_revision', $revIds)
                            ->get(['id', 'id_incidencia_revision', 'id_jornada_programada', 'fecha_jornada_local', 'estado_aplicacion']) as $ap) {
                            $incidenceAppsByRevision[(int) $ap->id_incidencia_revision][] = $ap;
                            if ($ap->id_jornada_programada !== null) {
                                $incidenceAppsByJourney[(int) $ap->id_jornada_programada][] = $ap;
                            }
                        }
                    }
                }
            }

            // Load active administrative adjustments linked to effective journeys
            $adjustmentsByJourney = [];
            if ($journeyIds !== [] && $schema->hasTable('op_rh_v2_ajustes_administrativos')) {
                foreach ($c->table('op_rh_v2_ajustes_administrativos')
                    ->whereIn('id_jornada_programada', $journeyIds)
                    ->where('estado_ajuste', 'ACTIVE')
                    ->get(['id', 'id_jornada_programada', 'tipo_ajuste', 'revision_numero', 'aprobado_por_usuario_id']) as $adj) {
                    $adjustmentsByJourney[(int) $adj->id_jornada_programada][] = $adj;
                }
            }

            $actorNames = $this->loadActorNames($c, $schema, array_keys($actorIds));

            // 5. Build canonical worker roster (active station roster + comodines/coverage + any worker observed in journeys/punches/incidences)
            $observedWorkerIds = [];
            foreach ($journeyRows as $jr) {
                $observedWorkerIds[(int) $jr->id_personal] = true;
            }
            foreach ($rawPunchRows as $pr) {
                if ($pr->id_personal_resuelto !== null && (int) $pr->id_personal_resuelto > 0) {
                    $observedWorkerIds[(int) $pr->id_personal_resuelto] = true;
                }
            }
            foreach ($incidenceRows as $ir) {
                $observedWorkerIds[(int) $ir->id_personal] = true;
            }
            if ($workerIdFilter !== null) {
                $observedWorkerIds[$workerIdFilter] = true;
            }

            $workersById = $this->loadCanonicalWorkers($c, $schema, $localityId, $workerIdFilter, array_keys($observedWorkerIds), $positionMap, $localityMap);

            // 6. Optional non-monetary payroll document references (NOM-01)
            $payrollRefsByWorker = [];
            $payrollRefSourceAvailable = false;
            if ($includePayrollReferences && $schema->hasTable('op_recibos_nomina_v2') && $period['number'] !== null) {
                $payrollRefSourceAvailable = true;
                $desc = ($period['period_type'] ?? '') === 'week' ? 'Semana' : 'Quincena';
                $prq = $c->table('op_recibos_nomina_v2')
                    ->where('id_estacion', $localityId)
                    ->where('year', (int) $period['year'])
                    ->where('no_semana_quincena', (int) $period['number'])
                    ->where('descripcion', $desc);
                if ($workerIdFilter !== null) {
                    $prq->where('id_usuario', $workerIdFilter);
                }
                foreach ($prq->get(['id', 'id_usuario', 'archivo_nomina', 'archivo_firma', 'archivo_aguinaldo', 'archivo_original']) as $prRow) {
                    $wid = (int) $prRow->id_usuario;
                    $payrollRefsByWorker[$wid][] = [
                        'record_id' => (int) $prRow->id,
                        'has_payroll_doc' => trim((string) ($prRow->archivo_nomina ?? '')) !== '',
                        'has_signature_doc' => trim((string) ($prRow->archivo_firma ?? '')) !== '',
                        'has_bonus_doc' => trim((string) ($prRow->archivo_aguinaldo ?? '')) !== '',
                        'has_original_ref' => trim((string) ($prRow->archivo_original ?? '')) !== '',
                    ];
                }
            }

            // 7. Index incidences by (worker, date) and prepare Sheet 5 rows
            $incidencesSheetRows = [];
            $incidencesByWorkerDate = [];
            $workerIncidenceStats = [];
            $pendingIncidencesTotal = 0;

            foreach ($incidenceRows as $ir) {
                $mid = (int) $ir->id;
                $wid = (int) $ir->id_personal;
                $wInfo = $workersById[$wid] ?? self::fallbackWorker($wid, $localityId, $workplaceName);
                $revs = $incidenceRevisionsByMaster[$mid] ?? [];
                $effRev = self::pickEffectiveIncidenceRevision($revs, (int) ($ir->revision_actual ?? 0));
                $origRev = $revs !== [] ? $revs[0] : null;
                $apps = $effRev !== null ? ($incidenceAppsByRevision[(int) $effRev->id] ?? []) : [];

                $typeCode = strtoupper(trim((string) ($ir->tipo_incidencia ?? '')));
                $statusCode = strtoupper(trim((string) ($ir->estado_actual ?? '')));
                $isActive = in_array($statusCode, ['ACTIVE', 'AUTHORIZED', 'APPROVED'], true);
                $isPending = in_array($statusCode, ['PENDING_APPROVAL', 'PENDING_REVIEW', 'PENDING', 'RESOLVED_PENDING_AUTHORIZATION', 'REVIEW_REQUIRED'], true);
                if ($isPending) {
                    $pendingIncidencesTotal++;
                }

                // Compute overlap days inside selected period
                $overlapStart = strcmp((string) $ir->fecha_inicio_local, $startDate) >= 0 ? (string) $ir->fecha_inicio_local : $startDate;
                $overlapEnd = strcmp((string) $ir->fecha_fin_local, $endDate) <= 0 ? (string) $ir->fecha_fin_local : $endDate;
                $overlapDates = self::dateRangeList($overlapStart, $overlapEnd);

                if (!isset($workerIncidenceStats[$wid])) {
                    $workerIncidenceStats[$wid] = ['vacations' => 0, 'permissions' => 0, 'disabilities' => 0, 'pending' => 0];
                }
                if ($isPending) {
                    $workerIncidenceStats[$wid]['pending']++;
                }
                if ($isActive) {
                    $days = count($overlapDates);
                    if ($typeCode === 'VACATION') {
                        $workerIncidenceStats[$wid]['vacations'] += $days;
                    } elseif (in_array($typeCode, ['PERMISSION', 'OFFICIAL_MISSION'], true)) {
                        $workerIncidenceStats[$wid]['permissions'] += $days;
                    } elseif (in_array($typeCode, ['DISABILITY', 'INCAPACITY'], true)) {
                        $workerIncidenceStats[$wid]['disabilities'] += $days;
                    }
                }

                $typeLabel = self::incidenceTypeLabel($typeCode);
                $statusLabel = ChecadorPresentationFormatter::incidenceStatusLabel($statusCode);
                foreach ($overlapDates as $od) {
                    $incidencesByWorkerDate[$wid][$od][] = $typeLabel . ' (' . $statusLabel . ')';
                }

                $appliedCount = 0;
                foreach ($apps as $ap) {
                    if (strtoupper(trim((string) ($ap->estado_aplicacion ?? ''))) === 'APPLIED') {
                        $appliedCount++;
                    }
                }
                $effectLabel = $appliedCount > 0
                    ? ('Aplicada en ' . $appliedCount . ' jornada(s)')
                    : ($isActive ? 'Activa (pendiente de aplicación efectiva en motor)' : ($isPending ? 'Pendiente de resolución administrativa' : 'Sin efecto activo sobre jornada'));

                // Sanitize medical details: never include raw medical attachments/evidence references
                $rawReason = trim((string) ($origRev->motivo ?? ($effRev->motivo ?? '')));
                $authorizedReason = in_array($typeCode, ['DISABILITY', 'INCAPACITY'], true)
                    ? ($rawReason !== '' ? 'Incapacidad registrada (detalle clínico reservado)' : 'Incapacidad registrada')
                    : ($rawReason !== '' ? $rawReason : 'Sin motivo registrado');

                $approverId = $effRev !== null && $effRev->aprobado_por_usuario_id !== null ? (int) $effRev->aprobado_por_usuario_id : null;
                $creatorId = $effRev !== null && $effRev->creado_por_usuario_id !== null ? (int) $effRev->creado_por_usuario_id : null;
                $responsibleName = $approverId !== null
                    ? ($actorNames[$approverId] ?? 'Usuario autorizado #' . $approverId)
                    : ($creatorId !== null ? ($actorNames[$creatorId] ?? 'Usuario autorizado #' . $creatorId) : 'No disponible');
                $authDateLocal = ($isActive && $effRev !== null && $effRev->creado_at_utc !== null)
                    ? self::formatUtcToLocalDisplay((string) $effRev->creado_at_utc, $timezone)
                    : null;

                $origRangeLabel = $ir->fecha_inicio_local === $ir->fecha_fin_local
                    ? (string) $ir->fecha_inicio_local
                    : ($ir->fecha_inicio_local . ' a ' . $ir->fecha_fin_local);
                $overlapRangeLabel = $overlapStart === $overlapEnd
                    ? $overlapStart
                    : ($overlapStart . ' a ' . $overlapEnd);
                $crossesBoundary = strcmp((string) $ir->fecha_inicio_local, $startDate) < 0
                    || strcmp((string) $ir->fecha_fin_local, $endDate) > 0;

                $incidencesSheetRows[] = [
                    'worker_id' => $wid,
                    'employee_number' => $wInfo['employee_number'],
                    'worker_name' => $wInfo['full_name'],
                    'date_range' => $origRangeLabel,
                    'original_date_range' => $origRangeLabel,
                    'overlap_date_range' => $overlapRangeLabel,
                    'overlap_days_count' => count($overlapDates),
                    'crosses_period_boundary' => $crossesBoundary,
                    'start_date' => (string) $ir->fecha_inicio_local,
                    'end_date' => (string) $ir->fecha_fin_local,
                    'type_code' => $typeCode,
                    'type_label' => $typeLabel,
                    'authorized_reason' => $authorizedReason,
                    'status_code' => $statusCode,
                    'status_label' => $statusLabel,
                    'is_pending' => $isPending,
                    'authorized_at_local' => $authDateLocal,
                    'responsible_name' => $responsibleName,
                    'journey_effect' => $effectLabel,
                    'associated_seconds' => null,
                    'associated_hours_display' => ChecadorDurationFormatter::NOT_DETERMINED_LABEL,
                    'effective_revision' => $effRev !== null ? (int) $effRev->revision_numero : (int) ($ir->revision_actual ?? 1),
                    'uuid_incidencia' => (string) $ir->uuid_incidencia,
                ];
            }

            // 8. Process each unique effective journey -> Sheet 2 (Daily), Sheet 4 (Journeys & Rests), Summary accumulators, Sheet 6 (Compliance)
            $dailyRows = [];
            $journeysAndRestsRows = [];
            $workerAcc = [];
            $weekComplianceBuckets = [];
            $per01JourneysByWorker = [];
            $per01RestDatesByWorker = [];
            $periodDateEntries = is_array($period['dates'] ?? null) && $period['dates'] !== []
                ? $period['dates']
                : array_map(static fn(string $d): array => ['date' => $d], self::dateRangeList($startDate, $endDate));

            foreach ($workersById as $wid => $wInfo) {
                $workerAcc[$wid] = self::initWorkerAccumulator($wInfo, $workerIncidenceStats[$wid] ?? null);
            }

            foreach ($journeyRows as $jr) {
                $jid = (int) $jr->id;
                $wid = (int) $jr->id_personal;
                $stId = (int) $jr->id_estacion;
                $laborDate = (string) $jr->fecha_jornada_local;
                $jTz = self::validTimezoneOrDefault((string) ($jr->timezone_local ?? $timezone));
                if (!isset($workerAcc[$wid])) {
                    $wFallback = $workersById[$wid] ?? self::fallbackWorker($wid, $stId, $localityMap[$stId] ?? $workplaceName);
                    $workersById[$wid] = $wFallback;
                    $workerAcc[$wid] = self::initWorkerAccumulator($wFallback, $workerIncidenceStats[$wid] ?? null);
                }

                $acc = &$workerAcc[$wid];
                $workedStationName = $localityMap[$stId] ?? $workplaceName;
                $acc['worked_stations'][$workedStationName] = true;

                $ep = $effectivePairings[$jid] ?? null;
                $ec = $effectiveCalcs[$jid] ?? null;
                $ee = $effectiveEvals[$jid] ?? null;
                $calcSegs = $ec !== null ? ($calcSegmentsByCalc[(int) $ec->id] ?? []) : [];
                $pairSegs = $ep !== null ? ($pairingSegmentsByPairing[(int) $ep->id] ?? []) : [];

                $tipoJornada = strtoupper(trim((string) ($jr->tipo_jornada ?? '')));
                $calcStatus = $ec !== null ? strtoupper(trim((string) ($ec->estado_calculo ?? ''))) : '';
                $pairStatus = $ep !== null ? strtoupper(trim((string) ($ep->estado_pareo ?? ''))) : '';
                $l2Status = $ep !== null ? strtoupper(trim((string) ($ep->estado_completitud_l2 ?? ''))) : '';
                $evalStatus = $ee !== null ? strtoupper(trim((string) ($ee->estado_evaluacion ?? ''))) : '';

                $hasValidCalc = self::hasEffectiveCalculatedMetrics($ec);
                $isPendingSync = str_contains($calcStatus, 'PENDING_SYNC') || str_contains($pairStatus, 'PENDING_SYNC');
                $isIncomplete = $ec === null
                    || $isPendingSync
                    || str_contains($calcStatus, 'INCOMPLETE')
                    || str_contains($calcStatus, 'PARTIAL')
                    || str_contains($calcStatus, 'AMBIGUOUS')
                    || str_contains($pairStatus, 'INCOMPLETE')
                    || str_contains($pairStatus, 'MISSING')
                    || str_contains($pairStatus, 'SINGLE');
                $l2Verified = $ep !== null && in_array($l2Status, ['COMPLETE', 'VERIFIED', 'SUFFICIENT'], true);
                $isDefinitive = $hasValidCalc && !$isIncomplete && !str_contains($calcStatus, 'PROVISIONAL') && $l2Verified;

                // Feed Codex's canonical PER-01 projection (ChecadorPayrollAttendanceProjection::summarize)
                if ($tipoJornada === 'DAY_OFF' && ($ec === null || (int) ($ec->segundos_trabajados_totales ?? 0) === 0)) {
                    $per01RestDatesByWorker[$wid][] = $laborDate;
                } else {
                    $per01JourneysByWorker[$wid][] = [
                        'context' => [
                            'id_personal' => $wid,
                            'id_estacion' => $stId,
                            'fecha_local' => $laborDate,
                        ],
                        'p1_status' => $pairStatus,
                        'p2_status' => $calcStatus,
                        'pairing_current_status' => $ep === null ? 'missing' : ($l2Verified ? 'ready' : 'provisional'),
                        'calculation' => [
                            'estado_calculo' => $calcStatus,
                            'segundos_trabajados_totales' => $ec !== null && $ec->segundos_trabajados_totales !== null
                                ? (int) $ec->segundos_trabajados_totales
                                : null,
                        ],
                    ];
                }

                $resultNature = $ec === null
                    ? 'Sin cálculo persistido'
                    : ($isDefinitive ? 'Definitivo' : 'Provisional');

                // Parse scheduled segments (payload_segmentos_json or fallback template segments)
                $parsedSchedule = self::parseScheduledSegments(
                    is_string($jr->payload_segmentos_json ?? null) ? $jr->payload_segmentos_json : null,
                    $jr->id_plantilla_origen !== null ? ($templateSegmentsByTemplate[(int) $jr->id_plantilla_origen] ?? []) : []
                );

                // Scheduled seconds (prefer persisted calculation scheduled seconds if non-null, else parsed segments, else scheduled_start..end)
                $scheduledSeconds = null;
                if ($ec !== null && $ec->segundos_programados_totales !== null) {
                    $scheduledSeconds = (int) $ec->segundos_programados_totales;
                } elseif ($parsedSchedule['work_seconds'] !== null) {
                    $scheduledSeconds = $parsedSchedule['work_seconds'];
                } elseif ($jr->scheduled_start_utc !== null && $jr->scheduled_end_utc !== null) {
                    $s1 = self::parseUtc((string) $jr->scheduled_start_utc);
                    $s2 = self::parseUtc((string) $jr->scheduled_end_utc);
                    if ($s1 !== null && $s2 !== null && $s2 >= $s1) {
                        $scheduledSeconds = $s2->getTimestamp() - $s1->getTimestamp();
                    }
                }

                // Worked & out-of-schedule candidate seconds (ONLY when effective calculation is valid — ZERO false zeros!)
                $workedSeconds = $hasValidCalc && $ec->segundos_trabajados_totales !== null
                    ? (int) $ec->segundos_trabajados_totales
                    : null;
                $outsideScheduleSeconds = $hasValidCalc && $ec->segundos_candidatos_fuera_horario !== null
                    ? (int) $ec->segundos_candidatos_fuera_horario
                    : null;

                // Rest seconds: scheduled vs credited vs computable-as-work (strictly separated!)
                $restScheduledSeconds = $parsedSchedule['break_seconds'];
                $restCreditedSeconds = null;
                $restComputableAsWorkSeconds = null; // No canonical LFT Art. 64 table/column credits break time as work

                // Tardiness & early departure from persisted op_rh_v2_calculos_segmentos (NEVER invented!)
                $tardinessSeconds = null;
                $earlyDepartureSeconds = null;
                $workSegmentsSummary = [];

                if ($hasValidCalc && $calcSegs !== []) {
                    $hasWorkSegMetrics = false;
                    $tardinessAccum = 0;
                    $earlyAccum = 0;
                    $hasBreakSegMetrics = false;
                    $breakCreditedAccum = 0;

                    foreach ($calcSegs as $cs) {
                        $segType = strtoupper(trim((string) ($cs->tipo_segmento ?? 'WORK')));
                        $segSt = strtoupper(trim((string) ($cs->estado_segmento ?? '')));
                        $segComplete = !str_contains($segSt, 'PENDING') && !str_contains($segSt, 'INCOMPLETE') && !str_contains($segSt, 'MISSING');

                        if (in_array($segType, ['BREAK', 'DESCANSO', 'REST'], true)) {
                            if ($segComplete && $cs->segundos_trabajados !== null) {
                                $hasBreakSegMetrics = true;
                                $breakCreditedAccum += max(0, (int) $cs->segundos_trabajados);
                            }
                        } else {
                            if ($segComplete) {
                                $hasWorkSegMetrics = true;
                                if ($cs->delta_llegada_segundos !== null && (int) $cs->delta_llegada_segundos > 0) {
                                    $tardinessAccum += (int) $cs->delta_llegada_segundos;
                                }
                                if ($cs->delta_salida_segundos !== null && (int) $cs->delta_salida_segundos < 0) {
                                    $earlyAccum += abs((int) $cs->delta_salida_segundos);
                                }
                            }
                            $workSegmentsSummary[] = sprintf(
                                'Seg %d (%s): %s',
                                (int) $cs->ordinal_segmento,
                                ChecadorAuditSqlReadService::translateTechnicalStatus($segSt !== '' ? $segSt : 'CALCULATED'),
                                ChecadorDurationFormatter::formatHoursMinutes($cs->segundos_trabajados !== null ? (int) $cs->segundos_trabajados : null)
                            );
                        }
                    }

                    if ($hasWorkSegMetrics) {
                        $tardinessSeconds = $tardinessAccum;
                        $earlyDepartureSeconds = $earlyAccum;
                    }
                    if ($hasBreakSegMetrics) {
                        $restCreditedSeconds = $breakCreditedAccum;
                    }
                }

                // Recorded entry & exit local timestamps from effective pairing segments
                $recordedEntryLocal = null;
                $recordedExitLocal = null;
                foreach ($pairSegs as $ps) {
                    if ($ps->id_marcacion_entrada !== null && isset($segmentPunchesById[(int) $ps->id_marcacion_entrada])) {
                        $inUtc = (string) $segmentPunchesById[(int) $ps->id_marcacion_entrada]->ocurrido_at_utc;
                        $inLocal = self::formatUtcToLocalTime($inUtc, $jTz);
                        if ($recordedEntryLocal === null) {
                            $recordedEntryLocal = $inLocal;
                        }
                    }
                    if ($ps->id_marcacion_salida !== null && isset($segmentPunchesById[(int) $ps->id_marcacion_salida])) {
                        $outUtc = (string) $segmentPunchesById[(int) $ps->id_marcacion_salida]->ocurrido_at_utc;
                        $recordedExitLocal = self::formatUtcToLocalTime($outUtc, $jTz);
                    }
                }

                $scheduledStartLocal = $jr->scheduled_start_utc !== null
                    ? self::formatUtcToLocalTime((string) $jr->scheduled_start_utc, $jTz)
                    : ($parsedSchedule['first_start_local'] ?? null);
                $scheduledEndLocal = $jr->scheduled_end_utc !== null
                    ? self::formatUtcToLocalTime((string) $jr->scheduled_end_utc, $jTz)
                    : ($parsedSchedule['last_end_local'] ?? null);

                // Day classifications (Sunday, weekly rest DAY_OFF, institutional holiday)
                $dateObj = self::parseCivilDate($laborDate);
                $dayOfWeek = $dateObj !== null ? (int) $dateObj->format('N') : 0;
                $dayName = self::WEEKDAYS_ES[$dayOfWeek] ?? '';
                $isDayOff = $tipoJornada === 'DAY_OFF';
                $isSunday = $dayOfWeek === 7;
                $monthDayKey = $dateObj !== null ? $dateObj->format('m-d') : '';
                $holidayName = $holidaysMap[$monthDayKey] ?? null;
                $isHoliday = $holidayName !== null;

                // Explicit credited absence ONLY from persisted administrative evaluation
                $isCreditedAbsence = in_array($evalStatus, ['ABSENCE', 'FALTA', 'UNJUSTIFIED_ABSENCE', 'UNJUSTIFIED_FALTA'], true);

                // Accumulate worker summary totals in integer seconds (NEVER accumulate rounded values!)
                if ($isDayOff) {
                    $acc['rest_days']++;
                    if ($workedSeconds !== null && $workedSeconds > 0) {
                        $acc['weekly_rest_worked_seconds'] = ($acc['weekly_rest_worked_seconds'] ?? 0) + $workedSeconds;
                        $acc['worked_days']++;
                    }
                } else {
                    $acc['scheduled_days']++;
                    if ($workedSeconds !== null && $workedSeconds > 0) {
                        $acc['worked_days']++;
                    }
                }
                if ($isCreditedAbsence) {
                    $acc['credited_absences']++;
                }
                if ($isIncomplete && !$isDayOff) {
                    $acc['incomplete_journeys']++;
                }
                if ($scheduledSeconds !== null) {
                    $acc['scheduled_seconds'] = ($acc['scheduled_seconds'] ?? 0) + $scheduledSeconds;
                }
                if ($workedSeconds !== null) {
                    $acc['worked_seconds'] = ($acc['worked_seconds'] ?? 0) + $workedSeconds;
                }
                if ($restScheduledSeconds !== null) {
                    $acc['rest_scheduled_seconds'] = ($acc['rest_scheduled_seconds'] ?? 0) + $restScheduledSeconds;
                }
                if ($restCreditedSeconds !== null) {
                    $acc['rest_credited_seconds'] = ($acc['rest_credited_seconds'] ?? 0) + $restCreditedSeconds;
                }
                if ($tardinessSeconds !== null) {
                    $acc['tardiness_seconds'] = ($acc['tardiness_seconds'] ?? 0) + $tardinessSeconds;
                }
                if ($earlyDepartureSeconds !== null) {
                    $acc['early_departure_seconds'] = ($acc['early_departure_seconds'] ?? 0) + $earlyDepartureSeconds;
                }
                if ($outsideScheduleSeconds !== null) {
                    $acc['outside_schedule_seconds'] = ($acc['outside_schedule_seconds'] ?? 0) + $outsideScheduleSeconds;
                    $acc['extraordinary_candidate_seconds'] = ($acc['extraordinary_candidate_seconds'] ?? 0) + $outsideScheduleSeconds;
                }
                if ($workedSeconds !== null && $isSunday) {
                    $acc['sunday_worked_seconds'] = ($acc['sunday_worked_seconds'] ?? 0) + $workedSeconds;
                }
                if ($workedSeconds !== null && $isHoliday) {
                    $acc['holiday_worked_seconds'] = ($acc['holiday_worked_seconds'] ?? 0) + $workedSeconds;
                }
                if ($workedSeconds !== null && $scheduledSeconds !== null) {
                    $acc['delta_seconds'] = ($acc['delta_seconds'] ?? 0) + ($workedSeconds - $scheduledSeconds);
                }
                if ($isDefinitive) {
                    $acc['definitive_journeys']++;
                }
                $acc['total_journeys']++;

                // Journey display labels
                $shiftName = ($jr->id_plantilla_origen !== null && ($templateNames[(int) $jr->id_plantilla_origen] ?? '') !== '')
                    ? $templateNames[(int) $jr->id_plantilla_origen]
                    : ChecadorAuditSqlReadService::translateTechnicalStatus($tipoJornada !== '' ? $tipoJornada : 'SCHEDULED');

                $journeyStatusLabel = $ec !== null
                    ? ChecadorAuditSqlReadService::translateTechnicalStatus($calcStatus)
                    : ($ep !== null ? ChecadorAuditSqlReadService::translateTechnicalStatus($pairStatus) : 'Sin cálculo persistido');
                if ($evalStatus !== '') {
                    $journeyStatusLabel .= ' · ' . ChecadorAuditSqlReadService::translateTechnicalStatus($evalStatus);
                }

                $dayIncidencesList = $incidencesByWorkerDate[$wid][$laborDate] ?? [];
                if (!empty($adjustmentsByJourney[$jid])) {
                    foreach ($adjustmentsByJourney[$jid] as $adj) {
                        $dayIncidencesList[] = ChecadorPresentationFormatter::administrativeAdjustmentTypeLabel($adj->tipo_ajuste ?? null);
                    }
                }
                $dayIncidencesText = $dayIncidencesList !== [] ? implode('; ', array_unique($dayIncidencesList)) : 'Sin incidencias';

                $dailyRows[] = [
                    'journey_id' => $jid,
                    'worker_id' => $wid,
                    'employee_number' => $acc['employee_number'],
                    'worker_name' => $acc['full_name'],
                    'labor_date' => $laborDate,
                    'weekday' => $dayName,
                    'shift_name' => $shiftName,
                    'scheduled_start_local' => $scheduledStartLocal ?? 'No disponible',
                    'scheduled_end_local' => $scheduledEndLocal ?? 'No disponible',
                    'recorded_entry_local' => $recordedEntryLocal ?? 'Sin registro',
                    'recorded_exit_local' => $recordedExitLocal ?? 'Sin registro',
                    'scheduled_seconds' => $scheduledSeconds,
                    'scheduled_hours' => ChecadorDurationFormatter::formatHoursMinutes($scheduledSeconds),
                    'worked_seconds' => $workedSeconds,
                    'worked_hours' => ChecadorDurationFormatter::formatHoursMinutes($workedSeconds),
                    'worked_decimal' => ChecadorDurationFormatter::toDecimalHours($workedSeconds),
                    'rest_seconds' => $restCreditedSeconds ?? $restScheduledSeconds,
                    'rest_hours' => $restCreditedSeconds !== null
                        ? ChecadorDurationFormatter::formatHoursMinutes($restCreditedSeconds)
                        : ($restScheduledSeconds !== null
                            ? (ChecadorDurationFormatter::formatHoursMinutes($restScheduledSeconds) . ' (prog.)')
                            : ChecadorDurationFormatter::NOT_DETERMINED_LABEL),
                    'rest_is_credited' => $restCreditedSeconds !== null,
                    'tardiness_seconds' => $tardinessSeconds,
                    'tardiness_hours' => ChecadorDurationFormatter::formatHoursMinutes($tardinessSeconds),
                    'early_departure_seconds' => $earlyDepartureSeconds,
                    'early_departure_hours' => ChecadorDurationFormatter::formatHoursMinutes($earlyDepartureSeconds),
                    'outside_schedule_seconds' => $outsideScheduleSeconds,
                    'outside_schedule_hours' => ChecadorDurationFormatter::formatHoursMinutes($outsideScheduleSeconds),
                    'incidences_text' => $dayIncidencesText,
                    'journey_status' => $journeyStatusLabel,
                    'is_incomplete' => $isIncomplete,
                    'result_nature' => $resultNature,
                    'is_definitive' => $isDefinitive,
                ];

                $journeysAndRestsRows[] = [
                    'journey_id' => $jid,
                    'worker_id' => $wid,
                    'employee_number' => $acc['employee_number'],
                    'worker_name' => $acc['full_name'],
                    'labor_date' => $laborDate,
                    'shift_type' => ChecadorAuditSqlReadService::translateTechnicalStatus($tipoJornada !== '' ? $tipoJornada : 'UNKNOWN'),
                    'work_segments_detail' => $workSegmentsSummary !== []
                        ? implode(' | ', $workSegmentsSummary)
                        : ($workedSeconds !== null ? ('Jornada consolidada: ' . ChecadorDurationFormatter::formatHoursMinutes($workedSeconds)) : 'Sin segmentos calculados'),
                    'scheduled_seconds' => $scheduledSeconds,
                    'worked_seconds' => $workedSeconds,
                    'rest_scheduled_seconds' => $restScheduledSeconds,
                    'rest_credited_seconds' => $restCreditedSeconds,
                    'rest_computable_as_work_seconds' => $restComputableAsWorkSeconds,
                    'extraordinary_candidate_seconds' => $outsideScheduleSeconds,
                    'extraordinary_recognized_seconds' => null,
                    'effective_calc_revision' => $ec !== null ? ('P2 rev. ' . (int) $ec->revision_numero . ($ep !== null ? ' / P1 rev. ' . (int) $ep->revision_numero : '')) : 'Sin cálculo',
                    'completeness_status' => $l2Status !== '' ? ChecadorAuditSqlReadService::translateTechnicalStatus($l2Status) : 'No determinado',
                    'result_nature' => $resultNature,
                ];

                // Group into ISO labor week (Monday-Sunday) for Sheet 6 (NEVER payroll period!)
                if ($dateObj !== null) {
                    $isoMonday = $dateObj->modify('monday this week')->format('Y-m-d');
                    $isoSunday = $dateObj->modify('sunday this week')->format('Y-m-d');
                    $wkKey = $wid . '|' . $isoMonday;
                    if (!isset($weekComplianceBuckets[$wkKey])) {
                        $weekComplianceBuckets[$wkKey] = [
                            'worker_id' => $wid,
                            'employee_number' => $acc['employee_number'],
                            'worker_name' => $acc['full_name'],
                            'week_start' => $isoMonday,
                            'week_end' => $isoSunday,
                            'worked_seconds' => null,
                            'outside_schedule_seconds' => null,
                            'sunday_worked_seconds' => null,
                            'holiday_worked_seconds' => null,
                            'rest_days_observed' => 0,
                            'worked_days_count' => 0,
                            'incomplete_count' => 0,
                            'valid_calcs' => 0,
                            'total_journeys' => 0,
                        ];
                    }
                    $wb = &$weekComplianceBuckets[$wkKey];
                    $wb['total_journeys']++;
                    if ($isDayOff) {
                        $wb['rest_days_observed']++;
                    }
                    if ($workedSeconds !== null) {
                        $wb['valid_calcs']++;
                        $wb['worked_seconds'] = ($wb['worked_seconds'] ?? 0) + $workedSeconds;
                        if ($workedSeconds > 0) {
                            $wb['worked_days_count']++;
                        }
                        if ($isSunday) {
                            $wb['sunday_worked_seconds'] = ($wb['sunday_worked_seconds'] ?? 0) + $workedSeconds;
                        }
                        if ($isHoliday) {
                            $wb['holiday_worked_seconds'] = ($wb['holiday_worked_seconds'] ?? 0) + $workedSeconds;
                        }
                    }
                    if ($outsideScheduleSeconds !== null) {
                        $wb['outside_schedule_seconds'] = ($wb['outside_schedule_seconds'] ?? 0) + $outsideScheduleSeconds;
                    }
                    if ($isIncomplete && !$isDayOff) {
                        $wb['incomplete_count']++;
                    }
                    unset($wb);
                }

                unset($acc);
            }

            // 8b. Canonical shift schedule supplement (op_rh_v2_turnos_asignaciones + op_rh_v2_turnos_segmentos)
            // ONLY supplies scheduled hours & scheduled rest days for worker-dates that have NO persisted
            // op_rh_v2_jornadas_programadas row yet. NEVER invents worked hours, pairings, or calculations!
            $journeyWorkerDateSet = [];
            foreach ($journeyRows as $jr) {
                $journeyWorkerDateSet[((int) $jr->id_personal) . '|' . ((string) $jr->fecha_jornada_local)] = true;
            }
            $scheduledFromAssignmentsDays = 0;
            $workerHasAssignmentSchedule = [];
            if ($schema->hasTable('op_rh_v2_turnos_asignaciones') && $schema->hasTable('op_rh_v2_turnos_segmentos')) {
                $assignQuery = $c->table('op_rh_v2_turnos_asignaciones')
                    ->where('id_estacion', $localityId)
                    ->where('es_activo', 1)
                    ->where('valido_desde', '<=', $endDate)
                    ->where(static function ($q) use ($startDate): void {
                        $q->whereNull('valido_hasta')->orWhere('valido_hasta', '>=', $startDate);
                    });
                if ($workerIdFilter !== null) {
                    $assignQuery->where('id_personal', $workerIdFilter);
                }
                $assignRows = $assignQuery->orderBy('id')->get([
                    'id', 'id_personal', 'id_estacion', 'id_plantilla', 'tipo_asignacion', 'dia_semana', 'valido_desde', 'valido_hasta',
                ])->all();

                if ($assignRows !== []) {
                    $assignTplIds = [];
                    foreach ($assignRows as $ar) {
                        if ($ar->id_plantilla !== null && (int) $ar->id_plantilla > 0 && !isset($templateSegmentsByTemplate[(int) $ar->id_plantilla])) {
                            $assignTplIds[(int) $ar->id_plantilla] = true;
                        }
                    }
                    if ($assignTplIds !== []) {
                        if ($schema->hasTable('op_rh_v2_turnos_plantillas')) {
                            foreach ($c->table('op_rh_v2_turnos_plantillas')
                                ->whereIn('id', array_keys($assignTplIds))
                                ->get(['id', 'nombre']) as $tp) {
                                $templateNames[(int) $tp->id] = trim((string) ($tp->nombre ?? ''));
                            }
                        }
                        foreach ($c->table('op_rh_v2_turnos_segmentos')
                            ->whereIn('id_plantilla', array_keys($assignTplIds))
                            ->orderBy('ordinal')
                            ->get(['id_plantilla', 'ordinal', 'tipo_segmento', 'hora_inicio_local', 'hora_fin_local', 'dia_offset_inicio', 'dia_offset_fin']) as $ts) {
                            $templateSegmentsByTemplate[(int) $ts->id_plantilla][] = $ts;
                        }
                    }

                    $weekdayCodeByIso = [
                        1 => 'LUNES', 2 => 'MARTES', 3 => 'MIERCOLES', 4 => 'JUEVES',
                        5 => 'VIERNES', 6 => 'SABADO', 7 => 'DOMINGO',
                    ];
                    // Group assignments by worker + weekday
                    $assignByWorkerDay = [];
                    foreach ($assignRows as $ar) {
                        $awid = (int) $ar->id_personal;
                        $wd = strtoupper(trim((string) ($ar->dia_semana ?? '')));
                        if ($awid > 0 && $wd !== '') {
                            $assignByWorkerDay[$awid][$wd][] = $ar;
                        }
                    }

                    foreach ($assignByWorkerDay as $awid => $byWd) {
                        if (!isset($workerAcc[$awid])) {
                            continue;
                        }
                        foreach ($periodDateEntries as $pde) {
                            $pDate = (string) ($pde['date'] ?? '');
                            if ($pDate === '' || isset($journeyWorkerDateSet[$awid . '|' . $pDate])) {
                                continue;
                            }
                            $pObj = self::parseCivilDate($pDate);
                            if ($pObj === null) {
                                continue;
                            }
                            $wdCode = $weekdayCodeByIso[(int) $pObj->format('N')] ?? '';
                            $cands = $byWd[$wdCode] ?? [];
                            if ($cands === []) {
                                continue;
                            }
                            // Canonical precedence: TEMPORAL overrides HABITUAL, tie-break highest id
                            $winner = null;
                            foreach ($cands as $cand) {
                                $vf = (string) ($cand->valido_desde ?? '');
                                $vt = $cand->valido_hasta !== null ? (string) $cand->valido_hasta : null;
                                if ($vf > $pDate || ($vt !== null && $vt < $pDate)) {
                                    continue;
                                }
                                if ($winner === null) {
                                    $winner = $cand;
                                    continue;
                                }
                                $cPrio = strtoupper(trim((string) ($cand->tipo_asignacion ?? ''))) === 'TEMPORAL' ? 2 : 1;
                                $wPrio = strtoupper(trim((string) ($winner->tipo_asignacion ?? ''))) === 'TEMPORAL' ? 2 : 1;
                                if ($cPrio > $wPrio || ($cPrio === $wPrio && (int) $cand->id > (int) $winner->id)) {
                                    $winner = $cand;
                                }
                            }
                            if ($winner === null) {
                                continue;
                            }
                            $scheduledFromAssignmentsDays++;
                            $workerHasAssignmentSchedule[$awid] = true;
                            $dayIncidencesForSched = $incidencesByWorkerDate[$awid][$pDate] ?? [];
                            $dayIncText = $dayIncidencesForSched !== [] ? implode('; ', array_unique($dayIncidencesForSched)) : 'Sin incidencias';
                            $dayNameEs = self::WEEKDAYS_ES[(int) $pObj->format('N')] ?? '';

                            if ($winner->id_plantilla === null) {
                                $workerAcc[$awid]['rest_days']++;
                                $dailyRows[] = [
                                    'journey_id' => null,
                                    'is_schedule_only' => true,
                                    'worker_id' => $awid,
                                    'employee_number' => $workerAcc[$awid]['employee_number'],
                                    'worker_name' => $workerAcc[$awid]['full_name'],
                                    'labor_date' => $pDate,
                                    'weekday' => $dayNameEs,
                                    'shift_name' => 'Descanso programado',
                                    'scheduled_start_local' => 'Descanso programado',
                                    'scheduled_end_local' => 'Descanso programado',
                                    'recorded_entry_local' => 'N/D',
                                    'recorded_exit_local' => 'N/D',
                                    'scheduled_seconds' => null,
                                    'scheduled_hours' => ChecadorDurationFormatter::NOT_DETERMINED_LABEL,
                                    'worked_seconds' => null,
                                    'worked_hours' => ChecadorDurationFormatter::NOT_DETERMINED_LABEL,
                                    'worked_decimal' => null,
                                    'rest_seconds' => null,
                                    'rest_hours' => 'Descanso programado',
                                    'rest_is_credited' => false,
                                    'tardiness_seconds' => null,
                                    'tardiness_hours' => ChecadorDurationFormatter::NOT_DETERMINED_LABEL,
                                    'early_departure_seconds' => null,
                                    'early_departure_hours' => ChecadorDurationFormatter::NOT_DETERMINED_LABEL,
                                    'outside_schedule_seconds' => null,
                                    'outside_schedule_hours' => ChecadorDurationFormatter::NOT_DETERMINED_LABEL,
                                    'incidences_text' => $dayIncText,
                                    'journey_status' => 'Descanso programado · Asistencia pendiente de determinar',
                                    'is_incomplete' => false,
                                    'result_nature' => 'Programación vigente',
                                    'is_definitive' => false,
                                ];
                            } else {
                                $tplId = (int) $winner->id_plantilla;
                                $parsedAssign = self::parseScheduledSegments(null, $templateSegmentsByTemplate[$tplId] ?? []);
                                $workerAcc[$awid]['scheduled_days']++;
                                if ($parsedAssign['work_seconds'] !== null) {
                                    $workerAcc[$awid]['scheduled_seconds'] = ($workerAcc[$awid]['scheduled_seconds'] ?? 0) + $parsedAssign['work_seconds'];
                                }
                                if ($parsedAssign['break_seconds'] !== null) {
                                    $workerAcc[$awid]['rest_scheduled_seconds'] = ($workerAcc[$awid]['rest_scheduled_seconds'] ?? 0) + $parsedAssign['break_seconds'];
                                }
                                $tplLabel = ($templateNames[$tplId] ?? '') !== '' ? $templateNames[$tplId] : 'Horario programado';
                                if (($parsedAssign['first_start_local'] ?? null) !== null && ($parsedAssign['last_end_local'] ?? null) !== null) {
                                    $tplLabel .= ' (' . $parsedAssign['first_start_local'] . '–' . $parsedAssign['last_end_local'] . ')';
                                }
                                $dailyRows[] = [
                                    'journey_id' => null,
                                    'is_schedule_only' => true,
                                    'worker_id' => $awid,
                                    'employee_number' => $workerAcc[$awid]['employee_number'],
                                    'worker_name' => $workerAcc[$awid]['full_name'],
                                    'labor_date' => $pDate,
                                    'weekday' => $dayNameEs,
                                    'shift_name' => $tplLabel,
                                    'scheduled_start_local' => $parsedAssign['first_start_local'] ?? 'No disponible',
                                    'scheduled_end_local' => $parsedAssign['last_end_local'] ?? 'No disponible',
                                    'recorded_entry_local' => 'N/D',
                                    'recorded_exit_local' => 'N/D',
                                    'scheduled_seconds' => $parsedAssign['work_seconds'],
                                    'scheduled_hours' => ChecadorDurationFormatter::formatHoursMinutes($parsedAssign['work_seconds']),
                                    'worked_seconds' => null,
                                    'worked_hours' => ChecadorDurationFormatter::NOT_DETERMINED_LABEL,
                                    'worked_decimal' => null,
                                    'rest_seconds' => $parsedAssign['break_seconds'],
                                    'rest_hours' => $parsedAssign['break_seconds'] !== null
                                        ? (ChecadorDurationFormatter::formatHoursMinutes($parsedAssign['break_seconds']) . ' (programado)')
                                        : ChecadorDurationFormatter::NOT_DETERMINED_LABEL,
                                    'rest_is_credited' => false,
                                    'tardiness_seconds' => null,
                                    'tardiness_hours' => ChecadorDurationFormatter::NOT_DETERMINED_LABEL,
                                    'early_departure_seconds' => null,
                                    'early_departure_hours' => ChecadorDurationFormatter::NOT_DETERMINED_LABEL,
                                    'outside_schedule_seconds' => null,
                                    'outside_schedule_hours' => ChecadorDurationFormatter::NOT_DETERMINED_LABEL,
                                    'incidences_text' => $dayIncText,
                                    'journey_status' => 'Asistencia pendiente de determinar',
                                    'is_incomplete' => false,
                                    'result_nature' => 'Programación vigente',
                                    'is_definitive' => false,
                                ];
                            }
                        }
                    }
                    usort($dailyRows, static fn(array $a, array $b): int =>
                        strcasecmp((string) $a['worker_name'], (string) $b['worker_name'])
                        ?: strcmp((string) $a['labor_date'], (string) $b['labor_date'])
                    );
                }
            }

            // 9. Finalize Sheet 1 (Summary rows per worker + grand totals in integer seconds)
            $summaryRows = [];
            $grandTotals = self::initGrandTotals();
            $workersComplete = 0;
            $workersPartial = 0;
            $workersWithoutEvidence = 0;
            $determinedCounts = [];
            $secColsList = [
                'scheduled_seconds', 'worked_seconds', 'rest_scheduled_seconds', 'rest_credited_seconds',
                'tardiness_seconds', 'early_departure_seconds', 'outside_schedule_seconds',
                'extraordinary_candidate_seconds', 'sunday_worked_seconds', 'weekly_rest_worked_seconds',
                'holiday_worked_seconds', 'delta_seconds',
            ];
            foreach ($secColsList as $sc) {
                $determinedCounts[$sc] = 0;
            }

            uasort($workerAcc, static fn(array $a, array $b): int => strcasecmp($a['full_name'], $b['full_name']) ?: ($a['worker_id'] <=> $b['worker_id']));

            foreach ($workerAcc as $wid => $acc) {
                $workedStationsList = array_keys($acc['worked_stations']);
                $workedStationLabel = $workedStationsList !== [] ? implode(', ', $workedStationsList) : 'Sin jornadas en periodo';

                // Reutilizar directamente ChecadorPayrollAttendanceProjection::summarize() (PER-01)
                $per01Summary = ChecadorPayrollAttendanceProjection::summarize(
                    $periodDateEntries,
                    $per01JourneysByWorker[$wid] ?? [],
                    array_values(array_unique($per01RestDatesByWorker[$wid] ?? []))
                );
                $per01ConfirmedSec = $per01Summary['total_seconds'] ?? $per01Summary['partial_seconds'];
                $per01ConfirmedDays = (int) $per01Summary['confirmed_days'];
                $per01PeriodDays = (int) $per01Summary['period_days'];
                $hasAssignSched = !empty($workerHasAssignmentSchedule[$wid]);

                $hasAttendanceEvidence = $acc['total_journeys'] > 0;
                if (!$hasAttendanceEvidence) {
                    $completenessCode = $hasAssignSched ? 'scheduled_only' : 'no_evidence';
                    $completenessLabel = $hasAssignSched
                        ? 'Asistencia pendiente de determinar'
                        : 'Sin información de asistencia';
                    $workersWithoutEvidence++;
                } elseif ($acc['incomplete_journeys'] > 0) {
                    $completenessCode = 'incomplete';
                    $completenessLabel = 'Provisional / Incompleto (' . $per01ConfirmedDays . '/' . $per01PeriodDays . ' confirmados · ' . $acc['incomplete_journeys'] . ' pendiente(s))';
                    $workersPartial++;
                } elseif ($per01Summary['total_seconds'] !== null) {
                    $completenessCode = 'complete';
                    $completenessLabel = 'Definitivo (' . $per01ConfirmedDays . '/' . $per01PeriodDays . ' días confirmados)';
                    $workersComplete++;
                } elseif ($acc['definitive_journeys'] === $acc['total_journeys']) {
                    $completenessCode = 'partial';
                    $completenessLabel = 'Parcial confirmado (' . $per01ConfirmedDays . '/' . $per01PeriodDays . ' días del periodo)';
                    $workersPartial++;
                } else {
                    $completenessCode = 'provisional';
                    $completenessLabel = 'Provisional (' . $per01ConfirmedDays . '/' . $per01PeriodDays . ' confirmados)';
                    $workersPartial++;
                }

                $payrollRefSummary = 'No consultado';
                $payrollRefCount = 0;
                if ($includePayrollReferences) {
                    if (!$payrollRefSourceAvailable) {
                        $payrollRefSummary = 'Fuente documental no disponible';
                    } elseif (!empty($payrollRefsByWorker[$wid])) {
                        $refs = $payrollRefsByWorker[$wid];
                        $payrollRefCount = count($refs);
                        $r0 = $refs[0];
                        $docs = [];
                        if ($r0['has_payroll_doc']) $docs[] = 'Nómina';
                        if ($r0['has_signature_doc']) $docs[] = 'Firma';
                        if ($r0['has_bonus_doc']) $docs[] = 'Aguinaldo';
                        $payrollRefSummary = 'Referencia #' . $r0['record_id'] . ($docs !== [] ? ' (' . implode(', ', $docs) . ')' : ' (sin archivos)');
                    } else {
                        $payrollRefSummary = 'Sin referencia documental';
                    }
                }

                $row = [
                    'worker_id' => $wid,
                    'employee_number' => $acc['employee_number'],
                    'worker_name' => $acc['full_name'],
                    'position_name' => $acc['position_name'],
                    'adscription_station' => $acc['adscription_station'],
                    'worked_station' => $workedStationLabel,
                    'scheduled_days' => $acc['scheduled_days'],
                    'worked_days' => $acc['worked_days'],
                    'worked_days_accredited' => $hasAttendanceEvidence ? $acc['worked_days'] : null,
                    'worked_days_accredited_display' => $hasAttendanceEvidence ? (string) $acc['worked_days'] : 'N/D',
                    'rest_days' => $acc['rest_days'],
                    'rest_days_source_label' => $acc['rest_days'] > 0 ? 'Descansos programados' : 'Sin descansos programados',
                    'has_attendance_evidence' => $hasAttendanceEvidence,
                    'credited_absences' => $acc['credited_absences'],
                    'vacations' => $acc['vacations'],
                    'permissions' => $acc['permissions'],
                    'disabilities' => $acc['disabilities'],
                    'incomplete_journeys' => $acc['incomplete_journeys'],
                    'scheduled_seconds' => $acc['scheduled_seconds'],
                    'worked_seconds' => $acc['worked_seconds'],
                    'rest_scheduled_seconds' => $acc['rest_scheduled_seconds'],
                    'rest_credited_seconds' => $acc['rest_credited_seconds'],
                    'rest_computable_as_work_seconds' => null,
                    'tardiness_seconds' => $acc['tardiness_seconds'],
                    'early_departure_seconds' => $acc['early_departure_seconds'],
                    'outside_schedule_seconds' => $acc['outside_schedule_seconds'],
                    'extraordinary_candidate_seconds' => $acc['extraordinary_candidate_seconds'],
                    'extraordinary_recognized_seconds' => null,
                    'sunday_worked_seconds' => $acc['sunday_worked_seconds'],
                    'weekly_rest_worked_seconds' => $acc['weekly_rest_worked_seconds'],
                    'holiday_worked_seconds' => $acc['holiday_worked_seconds'],
                    'delta_seconds' => $acc['delta_seconds'],
                    'pending_incidences' => $acc['pending_incidences'],
                    'completeness_code' => $completenessCode,
                    'completeness_status' => $completenessLabel,
                    'per01_projection' => [
                        'confirmed_days' => $per01ConfirmedDays,
                        'period_days' => $per01PeriodDays,
                        'total_seconds' => $per01Summary['total_seconds'],
                        'partial_seconds' => $per01Summary['partial_seconds'],
                        'confirmed_hours' => ChecadorDurationFormatter::formatHoursMinutes($per01ConfirmedSec),
                    ],
                    'payroll_reference_summary' => $payrollRefSummary,
                    'payroll_reference_count' => $payrollRefCount,
                    // Pre-formatted HH:mm and decimal hours for Portal3 UI
                    'formatted' => [
                        'scheduled_hours' => ChecadorDurationFormatter::formatHoursMinutes($acc['scheduled_seconds']),
                        'scheduled_decimal' => ChecadorDurationFormatter::formatDecimalHours($acc['scheduled_seconds']),
                        'worked_hours' => ChecadorDurationFormatter::formatHoursMinutes($acc['worked_seconds']),
                        'worked_decimal' => ChecadorDurationFormatter::formatDecimalHours($acc['worked_seconds']),
                        'rest_scheduled_hours' => ChecadorDurationFormatter::formatHoursMinutes($acc['rest_scheduled_seconds']),
                        'rest_credited_hours' => ChecadorDurationFormatter::formatHoursMinutes($acc['rest_credited_seconds']),
                        'rest_computable_hours' => ChecadorDurationFormatter::NOT_DETERMINED_LABEL,
                        'tardiness_hours' => ChecadorDurationFormatter::formatHoursMinutes($acc['tardiness_seconds']),
                        'tardiness_decimal' => ChecadorDurationFormatter::formatDecimalHours($acc['tardiness_seconds']),
                        'early_departure_hours' => ChecadorDurationFormatter::formatHoursMinutes($acc['early_departure_seconds']),
                        'early_departure_decimal' => ChecadorDurationFormatter::formatDecimalHours($acc['early_departure_seconds']),
                        'outside_schedule_hours' => ChecadorDurationFormatter::formatHoursMinutes($acc['outside_schedule_seconds']),
                        'outside_schedule_decimal' => ChecadorDurationFormatter::formatDecimalHours($acc['outside_schedule_seconds']),
                        'extraordinary_candidate_hours' => ChecadorDurationFormatter::formatHoursMinutes($acc['extraordinary_candidate_seconds']),
                        'extraordinary_recognized_hours' => ChecadorDurationFormatter::NOT_DETERMINED_LABEL,
                        'sunday_worked_hours' => ChecadorDurationFormatter::formatHoursMinutes($acc['sunday_worked_seconds']),
                        'sunday_worked_decimal' => ChecadorDurationFormatter::formatDecimalHours($acc['sunday_worked_seconds']),
                        'weekly_rest_worked_hours' => ChecadorDurationFormatter::formatHoursMinutes($acc['weekly_rest_worked_seconds']),
                        'holiday_worked_hours' => ChecadorDurationFormatter::formatHoursMinutes($acc['holiday_worked_seconds']),
                        'holiday_worked_decimal' => ChecadorDurationFormatter::formatDecimalHours($acc['holiday_worked_seconds']),
                        'delta_hours' => ChecadorDurationFormatter::formatHoursMinutes($acc['delta_seconds'], true),
                    ],
                ];
                $summaryRows[] = $row;

                foreach (['scheduled_days', 'worked_days', 'rest_days', 'credited_absences', 'vacations', 'permissions', 'disabilities', 'incomplete_journeys', 'pending_incidences'] as $intCol) {
                    $grandTotals[$intCol] += $row[$intCol];
                }
                foreach ($secColsList as $secCol) {
                    if ($row[$secCol] !== null) {
                        $grandTotals[$secCol] = ($grandTotals[$secCol] ?? 0) + $row[$secCol];
                        $determinedCounts[$secCol]++;
                    }
                }
            }

            $totalWorkersCount = count($summaryRows);
            $workedDet = $determinedCounts['worked_seconds'] ?? 0;
            $totalsCompletenessState = $totalWorkersCount === 0 || $workedDet === 0
                ? 'none'
                : ($workersComplete === $totalWorkersCount ? 'complete' : 'partial');
            $totalsStatusLabel = match ($totalsCompletenessState) {
                'complete' => 'Total completo (' . $workersComplete . ' de ' . $totalWorkersCount . ' colaboradores confirmados)',
                'partial' => 'Total parcial (' . $workedDet . ' de ' . $totalWorkersCount . ' colaboradores con asistencia evaluada)',
                default => 'Sin evaluación de asistencia (0 faltas acreditadas ≠ asistencia completa)',
            };

            // Independent per-metric completeness classification (§2)
            $metricDefs = [
                'scheduled_seconds' => ['singular' => 'Horas programadas', 'partial_prefix' => 'Horas programadas parciales'],
                'worked_seconds' => ['singular' => 'Horas trabajadas', 'partial_prefix' => 'Horas trabajadas parciales'],
                'rest_credited_seconds' => ['singular' => 'Horas de descanso acreditadas', 'partial_prefix' => 'Descanso acreditado parcial'],
                'tardiness_seconds' => ['singular' => 'Tiempo de retardo', 'partial_prefix' => 'Tiempo de retardo parcial'],
                'early_departure_seconds' => ['singular' => 'Salida anticipada', 'partial_prefix' => 'Salida anticipada parcial'],
                'outside_schedule_seconds' => ['singular' => 'Horas fuera de horario', 'partial_prefix' => 'Horas fuera de horario parciales'],
            ];
            $metricCompleteness = [];
            foreach ($metricDefs as $mKey => $mMeta) {
                $det = (int) ($determinedCounts[$mKey] ?? 0);
                $undet = max(0, $totalWorkersCount - $det);
                $mState = $totalWorkersCount === 0 || $det === 0
                    ? 'none'
                    : ($det === $totalWorkersCount ? 'complete' : 'partial');
                $valHhmm = ChecadorDurationFormatter::formatHoursMinutes($grandTotals[$mKey] ?? null);
                $mLabel = match ($mState) {
                    'complete' => $mMeta['singular'] . ': ' . $valHhmm,
                    'partial' => $mMeta['partial_prefix'] . ': ' . $valHhmm,
                    default => $mMeta['singular'] . ': No determinado',
                };
                $mDetail = match ($mState) {
                    'complete' => $det . ' de ' . $totalWorkersCount . ' colaboradores con información',
                    'partial' => $det . ' de ' . $totalWorkersCount . ' colaboradores con información',
                    default => '0 de ' . $totalWorkersCount . ' colaboradores con información',
                };
                $metricCompleteness[$mKey] = [
                    'state' => $mState,
                    'determined_count' => $det,
                    'undetermined_count' => $undet,
                    'total_workers' => $totalWorkersCount,
                    'value_hhmm' => $valHhmm,
                    'label' => $mLabel,
                    'detail' => $mDetail,
                ];
            }

            $workersWithAttendanceEvidence = 0;
            $qaLikeWorkersCount = 0;
            foreach ($summaryRows as $srCheck) {
                if (!empty($srCheck['has_attendance_evidence'])) {
                    $workersWithAttendanceEvidence++;
                }
                if (preg_match('/\b(QA|PRUEBA|SYNTHETIC)\b/i', (string) ($srCheck['worker_name'] ?? '')) === 1) {
                    $qaLikeWorkersCount++;
                }
            }
            $scopeSummary = $workerIdFilter !== null
                ? ('Consulta individual — ' . ($workersById[$workerIdFilter]['full_name'] ?? 'Colaborador autorizado'))
                : ('Todo el personal autorizado (' . $totalWorkersCount . ' colaborador' . ($totalWorkersCount === 1 ? '' : 'es') . ')');

            $grandTotals['determined_counts'] = $determinedCounts;
            $grandTotals['metric_completeness'] = $metricCompleteness;
            $grandTotals['worked_days_accredited'] = $workersWithAttendanceEvidence > 0 ? $grandTotals['worked_days'] : null;
            $grandTotals['worked_days_accredited_display'] = $workersWithAttendanceEvidence > 0 ? (string) $grandTotals['worked_days'] : 'N/D';
            $grandTotals['totals_state'] = $totalsCompletenessState;
            $grandTotals['totals_status_label'] = $totalsStatusLabel;
            $grandTotals['scope_summary'] = $scopeSummary;
            $grandTotals['qa_records_observed'] = $qaLikeWorkersCount;

            $grandTotals['formatted'] = [
                'scheduled_hours' => ChecadorDurationFormatter::formatHoursMinutes($grandTotals['scheduled_seconds']),
                'scheduled_decimal' => ChecadorDurationFormatter::formatDecimalHours($grandTotals['scheduled_seconds']),
                'worked_hours' => ChecadorDurationFormatter::formatHoursMinutes($grandTotals['worked_seconds']),
                'worked_decimal' => ChecadorDurationFormatter::formatDecimalHours($grandTotals['worked_seconds']),
                'rest_scheduled_hours' => ChecadorDurationFormatter::formatHoursMinutes($grandTotals['rest_scheduled_seconds']),
                'rest_credited_hours' => ChecadorDurationFormatter::formatHoursMinutes($grandTotals['rest_credited_seconds']),
                'rest_computable_hours' => ChecadorDurationFormatter::NOT_DETERMINED_LABEL,
                'tardiness_hours' => ChecadorDurationFormatter::formatHoursMinutes($grandTotals['tardiness_seconds']),
                'tardiness_decimal' => ChecadorDurationFormatter::formatDecimalHours($grandTotals['tardiness_seconds']),
                'early_departure_hours' => ChecadorDurationFormatter::formatHoursMinutes($grandTotals['early_departure_seconds']),
                'early_departure_decimal' => ChecadorDurationFormatter::formatDecimalHours($grandTotals['early_departure_seconds']),
                'outside_schedule_hours' => ChecadorDurationFormatter::formatHoursMinutes($grandTotals['outside_schedule_seconds']),
                'outside_schedule_decimal' => ChecadorDurationFormatter::formatDecimalHours($grandTotals['outside_schedule_seconds']),
                'extraordinary_candidate_hours' => ChecadorDurationFormatter::formatHoursMinutes($grandTotals['extraordinary_candidate_seconds']),
                'extraordinary_recognized_hours' => ChecadorDurationFormatter::NOT_DETERMINED_LABEL,
                'sunday_worked_hours' => ChecadorDurationFormatter::formatHoursMinutes($grandTotals['sunday_worked_seconds']),
                'sunday_worked_decimal' => ChecadorDurationFormatter::formatDecimalHours($grandTotals['sunday_worked_seconds']),
                'weekly_rest_worked_hours' => ChecadorDurationFormatter::formatHoursMinutes($grandTotals['weekly_rest_worked_seconds']),
                'holiday_worked_hours' => ChecadorDurationFormatter::formatHoursMinutes($grandTotals['holiday_worked_seconds']),
                'holiday_worked_decimal' => ChecadorDurationFormatter::formatDecimalHours($grandTotals['holiday_worked_seconds']),
                'delta_hours' => ChecadorDurationFormatter::formatHoursMinutes($grandTotals['delta_seconds'], true),
            ];

            // 10. Prepare Sheet 3 (Original punches — zero secrets, zero biometrics!)
            $rawPunchesSheetRows = [];
            foreach ($rawPunchRows as $pr) {
                $pid = (int) $pr->id;
                $wid = $pr->id_personal_resuelto !== null ? (int) $pr->id_personal_resuelto : null;
                $wName = $wid !== null && isset($workersById[$wid]) ? $workersById[$wid]['full_name'] : 'Colaborador no identificado';
                $pTz = self::validTimezoneOrDefault((string) ($pr->effective_timezone ?? $timezone));
                $devId = $pr->id_dispositivo !== null ? (int) $pr->id_dispositivo : null;
                $devName = $devId !== null && ($deviceNames[$devId] ?? '') !== '' ? $deviceNames[$devId] : ($devId !== null ? 'Dispositivo #' . $devId : 'No disponible');
                $stName = $localityMap[(int) $pr->id_estacion_resuelta] ?? $workplaceName;

                $rawPunchesSheetRows[] = [
                    'punch_id' => $pid,
                    'worker_id' => $wid,
                    'worker_name' => $wName,
                    'station_name' => $stName,
                    'occurred_local' => self::formatUtcToLocalDisplay((string) $pr->ocurrido_at_utc, $pTz) ?? 'No disponible',
                    'occurred_utc' => (string) $pr->ocurrido_at_utc,
                    'device_name' => $devName,
                    'capture_method_code' => (string) ($pr->metodo_captura ?? ''),
                    'capture_method_label' => ChecadorPresentationFormatter::captureMethodLabel($pr->metodo_captura ?? null),
                    'event_uuid' => (string) $pr->event_uuid,
                    'received_local' => self::formatUtcToLocalDisplay((string) $pr->recibido_at_utc, $pTz) ?? 'No disponible',
                    'received_utc' => (string) $pr->recibido_at_utc,
                    'credited_labor_date' => $creditedLaborDatesByPunch[$pid] ?? 'No acreditada',
                    'processing_status_label' => ChecadorPresentationFormatter::processingStatusLabel($pr->processing_status ?? null),
                ];
            }

            // 11. Finalize Sheet 6 (Labor Compliance by ISO Monday–Sunday week, NOT payroll period!)
            $complianceRows = [];
            $todayLocal = (string) ($period['today_local'] ?? $nowUtc->setTimezone(new DateTimeZone($timezone))->format('Y-m-d'));
            foreach ($weekComplianceBuckets as $wb) {
                $policyStart = ChecadorLaborPolicy::referenceForDate($wb['week_start']);
                $policyEnd = ChecadorLaborPolicy::referenceForDate($wb['week_end']);
                $crossesPolicyYear = $policyStart !== null && $policyEnd !== null && $policyStart['year'] !== $policyEnd['year'];
                $policy = $policyStart ?? $policyEnd;
                $weeklyLimitSeconds = $policy !== null ? ((int) $policy['ordinary_weekly_max_hours']) * 3600 : null;
                $weeklyLimitLabel = $policy !== null
                    ? (ChecadorDurationFormatter::formatHoursMinutes($weeklyLimitSeconds) . ' (' . $policy['year'] . ')')
                    : ChecadorDurationFormatter::NOT_DETERMINED_LABEL;
                if ($crossesPolicyYear) {
                    $weeklyLimitLabel .= ' · Cruza ejercicio legal';
                }

                $worked = $wb['worked_seconds'];
                $ordinarySeconds = null;
                $possibleExcessSeconds = null;
                if ($worked !== null && $weeklyLimitSeconds !== null) {
                    $ordinarySeconds = min($worked, $weeklyLimitSeconds);
                    $possibleExcessSeconds = max(0, $worked - $weeklyLimitSeconds);
                }

                $weekOpen = strcmp($wb['week_end'], $todayLocal) >= 0;
                $partialRange = strcmp($wb['week_start'], $startDate) < 0 || strcmp($wb['week_end'], $endDate) > 0;
                $hasSevenDayStreak = $wb['worked_days_count'] >= 7;

                if ($wb['valid_calcs'] === 0) {
                    $verifState = 'Información insuficiente / No determinado';
                } elseif (($possibleExcessSeconds !== null && $possibleExcessSeconds > 0) || $hasSevenDayStreak) {
                    $verifState = $weekOpen || $partialRange || $wb['incomplete_count'] > 0
                        ? 'Requiere revisión (observación parcial)'
                        : 'Requiere revisión';
                } elseif ($weekOpen || $partialRange || $wb['incomplete_count'] > 0) {
                    $verifState = 'Provisional (semana abierta o corte parcial)';
                } else {
                    $verifState = 'Observado sin excesos (no certifica cumplimiento legal integral)';
                }

                $possibleExcessText = $possibleExcessSeconds === null
                    ? ChecadorDurationFormatter::NOT_DETERMINED_LABEL
                    : ($possibleExcessSeconds > 0
                        ? (ChecadorDurationFormatter::formatHoursMinutes($possibleExcessSeconds) . ' sobre referencia semanal')
                        : ($hasSevenDayStreak ? 'Racha de 7 días laborados sin descanso' : 'Sin exceso observado'));

                $complianceRows[] = [
                    'worker_id' => $wb['worker_id'],
                    'employee_number' => $wb['employee_number'],
                    'worker_name' => $wb['worker_name'],
                    'evaluation_week' => $wb['week_start'] . ' a ' . $wb['week_end'] . ' (Lun–Dom)',
                    'weekly_limit_seconds' => $weeklyLimitSeconds,
                    'weekly_limit_label' => $weeklyLimitLabel,
                    'worked_seconds' => $worked,
                    'worked_hours' => ChecadorDurationFormatter::formatHoursMinutes($worked),
                    'ordinary_seconds' => $ordinarySeconds,
                    'ordinary_hours' => ChecadorDurationFormatter::formatHoursMinutes($ordinarySeconds),
                    'extraordinary_candidate_seconds' => $wb['outside_schedule_seconds'],
                    'extraordinary_candidate_hours' => ChecadorDurationFormatter::formatHoursMinutes($wb['outside_schedule_seconds']),
                    'rest_days_observed' => $wb['rest_days_observed'],
                    'sunday_worked_seconds' => $wb['sunday_worked_seconds'],
                    'sunday_worked_hours' => ChecadorDurationFormatter::formatHoursMinutes($wb['sunday_worked_seconds']),
                    'holiday_worked_seconds' => $wb['holiday_worked_seconds'],
                    'holiday_worked_hours' => ChecadorDurationFormatter::formatHoursMinutes($wb['holiday_worked_seconds']),
                    'possible_excess_seconds' => $possibleExcessSeconds,
                    'possible_excess_text' => $possibleExcessText,
                    'verification_state' => $verifState,
                ];
            }

            // 12. Traceability & limitations metadata (Sheet 7)
            $unavailableMetrics = [
                'Horas de descanso computables como trabajo (LFT Art. 64): No determinado — no existe fuente canónica persistida que acredite libre disposición vs. permanencia a disposición del patrón.',
                'Horas extraordinarias reconocidas/autorizadas: No determinado — el sistema sólo persiste segundos candidatos fuera de horario (segundos_candidatos_fuera_horario), los cuales no equivalen automáticamente a tiempo extraordinario autorizado ni pagable.',
                'Jornadas contractuales individuales pactadas: No disponible en fuentes consultadas — las referencias de ChecadorLaborPolicy (48/46/44/42/40 h) se aplican únicamente como referencia normativa general.',
                'Días festivos móviles (LFT Art. 74 lunes móviles): El catálogo institucional op_rh_dias_dobles registra fechas fijas (día/mes); verificar traslados oficiales del ejercicio.',
                'Datos monetarios, salarios, deducciones o timbrado CFDI: Excluidos intencionalmente por alcance de solo lectura.',
            ];

            $traceability = [
                'generated_at_local' => self::formatUtcToLocalDisplay($nowUtc->format('Y-m-d H:i:s'), $timezone) ?? $nowUtc->format('Y-m-d H:i:s'),
                'generated_at_utc' => $nowUtc->format('Y-m-d H:i:s') . ' UTC',
                'authorized_user' => $actorName,
                'workplace_id' => $localityId,
                'workplace_name' => $workplaceName,
                'period_label' => (string) $period['label'],
                'period_start' => $startDate,
                'period_end' => $endDate,
                'period_mode' => (string) $period['mode'],
                'payroll_periodicity' => (string) $period['payroll_periodicity_label'],
                'timezone' => $timezone,
                'filters_applied' => $workerIdFilter !== null
                    ? ('Estación: ' . $workplaceName . ' · Colaborador ID interno filtrado (' . ($workersById[$workerIdFilter]['full_name'] ?? 'Colaborador') . ')')
                    : ('Estación: ' . $workplaceName . ' · Todo el personal autorizado'),
                'data_sources' => 'Servicios PER-01 reutilizados: ChecadorPayrollPeriodService, ChecadorPayrollAttendanceProjection, RecibosNominaService. Tablas SQL de solo lectura: op_rh_personal, op_rh_puestos, op_rh_localidades, op_rh_v2_jornadas_programadas, op_rh_v2_pareos_jornada, op_rh_v2_pareos_segmentos, op_rh_v2_calculos_jornada, op_rh_v2_calculos_segmentos, op_rh_v2_evaluaciones_administrativas, op_rh_v2_incidencias_maestro/revisiones/aplicaciones, op_rh_v2_ajustes_administrativos, op_rh_v2_marcaciones_crudas, op_rh_v2_dispositivos, op_rh_dias_dobles' . ($includePayrollReferences ? ', op_recibos_nomina_v2 (solo referencias documentales no monetarias)' : ''),
                'effective_revision_criterion' => sprintf(
                    'Solo revisiones efectivas (MAX(revision_numero), desempate MAX(id)) por jornada única (%d jornadas únicas procesadas; %d revisiones históricas de cálculo inspeccionadas sin duplicar).',
                    count($journeyRows),
                    $totalHistoricalCalcRevisions
                ),
                'original_unit' => 'Segundos enteros persistidos (segundos_programados_totales, segundos_trabajados_totales, segundos_candidatos_fuera_horario, delta_llegada_segundos, delta_salida_segundos).',
                'conversion_and_rounding' => ChecadorDurationFormatter::DOCUMENTED_ROUNDING_CRITERION,
                'limitations' => $unavailableMetrics,
                'period_state' => (string) $period['period_state_label'],
                'legal_disclaimer' => 'Este reporte es informativo y de control operativo. No certifica cumplimiento legal integral, no calcula nómina ni sustituye dictámenes jurídicos o contables.',
            ];

            return [
                'ok' => true,
                'data' => [
                    'period' => $period,
                    'workplace' => ['id' => $localityId, 'nombre' => $workplaceName, 'timezone' => $timezone],
                    'worker_filter' => $workerIdFilter,
                    'export_scope' => [
                        'type' => $workerIdFilter !== null ? 'individual' : 'all_personnel',
                        'label' => $scopeSummary,
                    ],
                    'summary_rows' => $summaryRows,
                    'grand_totals' => $grandTotals,
                    'daily_rows' => $dailyRows,
                    'raw_punches_rows' => $rawPunchesSheetRows,
                    'journeys_and_rests_rows' => $journeysAndRestsRows,
                    'incidences_rows' => $incidencesSheetRows,
                    'compliance_rows' => $complianceRows,
                    'traceability' => $traceability,
                    'counts' => [
                        'workers' => $totalWorkersCount,
                        'workers_complete' => $workersComplete,
                        'workers_partial' => $workersPartial,
                        'workers_without_evidence' => $workersWithoutEvidence,
                        'workers_pending_or_undetermined' => $workersPartial + $workersWithoutEvidence,
                        'scheduled_from_assignments_days' => $scheduledFromAssignmentsDays,
                        'unique_journeys' => count($journeyRows),
                        'historical_calc_revisions' => $totalHistoricalCalcRevisions,
                        'raw_punches' => count($rawPunchesSheetRows),
                        'incidences' => count($incidencesSheetRows),
                        'pending_incidences' => $pendingIncidencesTotal,
                        'incomplete_journeys' => $grandTotals['incomplete_journeys'],
                        'compliance_weeks' => count($complianceRows),
                    ],
                ],
            ];
        });
    }

    /**
     * Execute read-only transaction snapshot safely (reentrant for MariaDB/MySQL and compatible with SQLite fixtures).
     *
     * @param callable():array<string,mixed> $fn
     * @return array<string,mixed>
     */
    private function runReadOnlySnapshot(callable $fn): array
    {
        $c = Capsule::connection('default');
        $pdo = $c->getPdo();
        $driver = strtolower((string) $c->getDriverName());
        $startedTx = false;

        try {
            if ($driver === 'mysql' && !$pdo->inTransaction()) {
                $pdo->exec('SET TRANSACTION READ ONLY');
                $pdo->beginTransaction();
                $startedTx = true;
            }
            $result = $fn();
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->commit();
                $startedTx = false;
            }
            return $result;
        } catch (Throwable $e) {
            if ($startedTx && $pdo->inTransaction()) {
                try {
                    $pdo->rollBack();
                } catch (Throwable) {
                }
            }
            return [
                'ok' => false,
                'error' => 'sql_read_failed',
                'message' => 'No fue posible consultar las fuentes institucionales en este momento.',
            ];
        } finally {
            if ($startedTx && $pdo->inTransaction()) {
                try {
                    $pdo->rollBack();
                } catch (Throwable) {
                }
            }
        }
    }

    /** @return array<int,string> */
    private function loadLocalityNames(mixed $c, mixed $schema): array
    {
        $map = [];
        if ($schema->hasTable('op_rh_localidades')) {
            foreach ($c->table('op_rh_localidades')->get(['id', 'localidad']) as $r) {
                $map[(int) $r->id] = trim((string) ($r->localidad ?? ''));
            }
        }
        return $map;
    }

    /** @return array<int,string> */
    private function loadPositionNames(mixed $c, mixed $schema): array
    {
        $map = [];
        if ($schema->hasTable('op_rh_puestos')) {
            foreach ($c->table('op_rh_puestos')->get(['id', 'puesto']) as $r) {
                $map[(int) $r->id] = trim((string) ($r->puesto ?? ''));
            }
        }
        return $map;
    }

    /** @return array<string,string> key = "MM-DD" */
    private function loadInstitutionalHolidays(mixed $c, mixed $schema): array
    {
        $map = [];
        if ($schema->hasTable('op_rh_dias_dobles')) {
            foreach ($c->table('op_rh_dias_dobles')->get(['mes', 'dia', 'descripcion']) as $r) {
                $m = (int) ($r->mes ?? 0);
                $d = (int) ($r->dia ?? 0);
                if ($m >= 1 && $m <= 12 && $d >= 1 && $d <= 31) {
                    $map[sprintf('%02d-%02d', $m, $d)] = trim((string) ($r->descripcion ?? 'Día festivo'));
                }
            }
        }
        return $map;
    }

    /** @param list<int> $actorIds @return array<int,string> */
    private function loadActorNames(mixed $c, mixed $schema, array $actorIds): array
    {
        $map = [];
        if ($actorIds === [] || !$schema->hasTable('tb_usuarios')) {
            return $map;
        }
        $cols = ['id', 'nombre'];
        if ($schema->hasColumn('tb_usuarios', 'usuario')) {
            $cols[] = 'usuario';
        }
        foreach ($c->table('tb_usuarios')->whereIn('id', $actorIds)->get($cols) as $u) {
            $name = trim((string) ($u->nombre ?? ''));
            if ($name === '' && isset($u->usuario)) {
                $name = trim((string) $u->usuario);
            }
            $map[(int) $u->id] = $name !== '' ? $name : ('Usuario #' . (int) $u->id);
        }
        return $map;
    }

    /**
     * Load canonical active workers of the locality + any observed workers (e.g. comodines or historical).
     * Never queries salary column `sd`. Never excludes synthetic workers by name.
     *
     * @param list<int> $observedIds
     * @param array<int,string> $positionMap
     * @param array<int,string> $localityMap
     * @return array<int,array{worker_id:int,employee_number:string,full_name:string,position_name:string,adscription_station:string}>
     */
    private function loadCanonicalWorkers(
        mixed $c,
        mixed $schema,
        int $localityId,
        ?int $workerIdFilter,
        array $observedIds,
        array $positionMap,
        array $localityMap
    ): array {
        $workers = [];
        if (!$schema->hasTable('op_rh_personal')) {
            return $workers;
        }

        $q = $c->table('op_rh_personal')
            ->select(['id', 'id_estacion', 'no_colaborador', 'nombre_completo', 'puesto', 'estado']);
        if ($workerIdFilter !== null) {
            $q->where('id', $workerIdFilter);
        } else {
            $q->where(static function ($sub) use ($localityId, $observedIds): void {
                $sub->where(static function ($s) use ($localityId): void {
                    $s->where('id_estacion', $localityId)->where('estado', 1);
                });
                if ($observedIds !== []) {
                    $sub->orWhereIn('id', $observedIds);
                }
            });
        }

        foreach ($q->get() as $p) {
            $wid = (int) $p->id;
            $empNoRaw = $p->no_colaborador !== null ? trim((string) $p->no_colaborador) : '';
            $empNo = ($empNoRaw !== '' && $empNoRaw !== '0') ? $empNoRaw : 'Sin número';
            $posId = $p->puesto !== null ? (int) $p->puesto : 0;
            $adscId = $p->id_estacion !== null ? (int) $p->id_estacion : 0;

            $workers[$wid] = [
                'worker_id' => $wid,
                'employee_number' => $empNo,
                'full_name' => trim((string) ($p->nombre_completo ?? '')) ?: ('Colaborador #' . $wid),
                'position_name' => $posId > 0 && ($positionMap[$posId] ?? '') !== '' ? $positionMap[$posId] : 'Sin puesto asignado',
                'adscription_station' => $adscId > 0 && ($localityMap[$adscId] ?? '') !== '' ? $localityMap[$adscId] : 'No disponible',
            ];
        }

        return $workers;
    }

    /** @return array{worker_id:int,employee_number:string,full_name:string,position_name:string,adscription_station:string} */
    private static function fallbackWorker(int $wid, int $localityId, string $workplaceName): array
    {
        return [
            'worker_id' => $wid,
            'employee_number' => 'Sin número',
            'full_name' => 'Colaborador #' . $wid,
            'position_name' => 'Sin puesto asignado',
            'adscription_station' => $workplaceName !== '' ? $workplaceName : ('Localidad #' . $localityId),
        ];
    }

    /** @param array<string,mixed> $wInfo @param array<string,int>|null $incStats @return array<string,mixed> */
    private static function initWorkerAccumulator(array $wInfo, ?array $incStats): array
    {
        return [
            'worker_id' => (int) $wInfo['worker_id'],
            'employee_number' => (string) $wInfo['employee_number'],
            'full_name' => (string) $wInfo['full_name'],
            'position_name' => (string) $wInfo['position_name'],
            'adscription_station' => (string) $wInfo['adscription_station'],
            'worked_stations' => [],
            'scheduled_days' => 0,
            'worked_days' => 0,
            'rest_days' => 0,
            'credited_absences' => 0,
            'vacations' => (int) ($incStats['vacations'] ?? 0),
            'permissions' => (int) ($incStats['permissions'] ?? 0),
            'disabilities' => (int) ($incStats['disabilities'] ?? 0),
            'pending_incidences' => (int) ($incStats['pending'] ?? 0),
            'incomplete_journeys' => 0,
            'definitive_journeys' => 0,
            'total_journeys' => 0,
            'scheduled_seconds' => null,
            'worked_seconds' => null,
            'rest_scheduled_seconds' => null,
            'rest_credited_seconds' => null,
            'tardiness_seconds' => null,
            'early_departure_seconds' => null,
            'outside_schedule_seconds' => null,
            'extraordinary_candidate_seconds' => null,
            'sunday_worked_seconds' => null,
            'weekly_rest_worked_seconds' => null,
            'holiday_worked_seconds' => null,
            'delta_seconds' => null,
        ];
    }

    /** @return array<string,mixed> */
    private static function initGrandTotals(): array
    {
        return [
            'scheduled_days' => 0,
            'worked_days' => 0,
            'rest_days' => 0,
            'credited_absences' => 0,
            'vacations' => 0,
            'permissions' => 0,
            'disabilities' => 0,
            'incomplete_journeys' => 0,
            'pending_incidences' => 0,
            'scheduled_seconds' => null,
            'worked_seconds' => null,
            'rest_scheduled_seconds' => null,
            'rest_credited_seconds' => null,
            'rest_computable_as_work_seconds' => null,
            'tardiness_seconds' => null,
            'early_departure_seconds' => null,
            'outside_schedule_seconds' => null,
            'extraordinary_candidate_seconds' => null,
            'extraordinary_recognized_seconds' => null,
            'sunday_worked_seconds' => null,
            'weekly_rest_worked_seconds' => null,
            'holiday_worked_seconds' => null,
            'delta_seconds' => null,
        ];
    }

    /**
     * Parse scheduled work & break durations from payload_segmentos_json or fallback template segments.
     *
     * @param list<object> $fallbackSegments
     * @return array{work_seconds:?int,break_seconds:?int,first_start_local:?string,last_end_local:?string}
     */
    private static function parseScheduledSegments(?string $payloadJson, array $fallbackSegments): array
    {
        $segments = [];
        if ($payloadJson !== null && trim($payloadJson) !== '') {
            $decoded = json_decode($payloadJson, true);
            if (is_array($decoded)) {
                $list = isset($decoded['segmentos']) && is_array($decoded['segmentos'])
                    ? $decoded['segmentos']
                    : (isset($decoded['segments']) && is_array($decoded['segments']) ? $decoded['segments'] : $decoded);
                foreach ($list as $item) {
                    if (!is_array($item)) continue;
                    $segments[] = [
                        'type' => strtoupper(trim((string) ($item['tipo_segmento'] ?? $item['type'] ?? 'WORK'))),
                        'start' => trim((string) ($item['hora_inicio_local'] ?? $item['start_local'] ?? '')),
                        'end' => trim((string) ($item['hora_fin_local'] ?? $item['end_local'] ?? '')),
                        'start_offset' => (int) ($item['dia_offset_inicio'] ?? $item['start_day_offset'] ?? 0),
                        'end_offset' => (int) ($item['dia_offset_fin'] ?? $item['end_day_offset'] ?? 0),
                    ];
                }
            }
        }
        if ($segments === [] && $fallbackSegments !== []) {
            foreach ($fallbackSegments as $ts) {
                $segments[] = [
                    'type' => strtoupper(trim((string) ($ts->tipo_segmento ?? 'WORK'))),
                    'start' => trim((string) ($ts->hora_inicio_local ?? '')),
                    'end' => trim((string) ($ts->hora_fin_local ?? '')),
                    'start_offset' => (int) ($ts->dia_offset_inicio ?? 0),
                    'end_offset' => (int) ($ts->dia_offset_fin ?? 0),
                ];
            }
        }

        if ($segments === []) {
            return ['work_seconds' => null, 'break_seconds' => null, 'first_start_local' => null, 'last_end_local' => null];
        }

        $workSec = 0;
        $hasWork = false;
        $breakSec = 0;
        $hasBreak = false;
        $firstStart = null;
        $lastEnd = null;

        foreach ($segments as $seg) {
            $dur = self::segmentDurationSeconds($seg['start'], $seg['end'], $seg['start_offset'], $seg['end_offset']);
            if ($dur === null) {
                continue;
            }
            if (in_array($seg['type'], ['BREAK', 'DESCANSO', 'REST'], true)) {
                $hasBreak = true;
                $breakSec += $dur;
            } else {
                $hasWork = true;
                $workSec += $dur;
                if ($firstStart === null && $seg['start'] !== '') {
                    $firstStart = substr($seg['start'], 0, 5);
                }
                if ($seg['end'] !== '') {
                    $lastEnd = substr($seg['end'], 0, 5) . ($seg['end_offset'] > 0 ? ' (+1d)' : '');
                }
            }
        }

        return [
            'work_seconds' => $hasWork ? $workSec : null,
            'break_seconds' => $hasBreak ? $breakSec : null,
            'first_start_local' => $firstStart,
            'last_end_local' => $lastEnd,
        ];
    }

    private static function segmentDurationSeconds(string $start, string $end, int $startOffset, int $endOffset): ?int
    {
        if (!preg_match('/^(\d{2}):(\d{2})(?::(\d{2}))?$/', $start, $m1)
            || !preg_match('/^(\d{2}):(\d{2})(?::(\d{2}))?$/', $end, $m2)) {
            return null;
        }
        $s1 = ($startOffset * 86400) + ((int) $m1[1] * 3600) + ((int) $m1[2] * 60) + (int) ($m1[3] ?? 0);
        $s2 = ($endOffset * 86400) + ((int) $m2[1] * 3600) + ((int) $m2[2] * 60) + (int) ($m2[3] ?? 0);
        if ($s2 < $s1 && $endOffset === $startOffset) {
            $s2 += 86400; // Cross-midnight segment
        }
        return $s2 >= $s1 ? ($s2 - $s1) : null;
    }

    /** @param list<int> $punchIds @return array<int,string> */
    private function resolveCreditedLaborDatesByPunch(mixed $c, mixed $schema, array $punchIds): array
    {
        if ($punchIds === [] || !$schema->hasTable('op_rh_v2_pareos_jornada')) {
            return [];
        }
        $rawLinks = [];
        $journeyIds = [];
        if ($schema->hasTable('op_rh_v2_pareos_segmentos')) {
            foreach ($c->table('op_rh_v2_pareos_segmentos as ps')
                ->join('op_rh_v2_pareos_jornada as pj', 'pj.id', '=', 'ps.id_pareo_jornada')
                ->where(static function ($q) use ($punchIds): void {
                    $q->whereIn('ps.id_marcacion_entrada', $punchIds)
                        ->orWhereIn('ps.id_marcacion_salida', $punchIds);
                })
                ->get(['ps.id_marcacion_entrada', 'ps.id_marcacion_salida', 'pj.id as pareo_id', 'pj.id_jornada_programada', 'pj.revision_numero', 'pj.fecha_jornada_local']) as $r) {
                $d = (string) ($r->fecha_jornada_local ?? '');
                if ($d === '') continue;
                $jid = (int) ($r->id_jornada_programada ?? 0);
                if ($jid > 0) $journeyIds[$jid] = true;
                if ($r->id_marcacion_entrada !== null) {
                    $rawLinks[] = ['pid' => (int) $r->id_marcacion_entrada, 'jid' => $jid, 'pareo_id' => (int) $r->pareo_id, 'rev' => (int) $r->revision_numero, 'date' => $d];
                }
                if ($r->id_marcacion_salida !== null) {
                    $rawLinks[] = ['pid' => (int) $r->id_marcacion_salida, 'jid' => $jid, 'pareo_id' => (int) $r->pareo_id, 'rev' => (int) $r->revision_numero, 'date' => $d];
                }
            }
        }

        $effectivePareoByJourney = [];
        if ($journeyIds !== []) {
            foreach ($c->table('op_rh_v2_pareos_jornada')
                ->whereIn('id_jornada_programada', array_keys($journeyIds))
                ->orderByDesc('revision_numero')
                ->orderByDesc('id')
                ->get(['id', 'id_jornada_programada']) as $er) {
                $jid = (int) $er->id_jornada_programada;
                if (!isset($effectivePareoByJourney[$jid])) {
                    $effectivePareoByJourney[$jid] = (int) $er->id;
                }
            }
        }

        $out = [];
        $best = [];
        foreach ($rawLinks as $link) {
            $jid = $link['jid'];
            if ($jid > 0 && isset($effectivePareoByJourney[$jid]) && $link['pareo_id'] !== $effectivePareoByJourney[$jid]) {
                continue;
            }
            $pid = $link['pid'];
            if (!isset($best[$pid]) || $link['rev'] > $best[$pid]['rev'] || ($link['rev'] === $best[$pid]['rev'] && $link['pareo_id'] > $best[$pid]['pareo_id'])) {
                $best[$pid] = $link;
                $out[$pid] = $link['date'];
            }
        }
        return $out;
    }

    /** @param list<object> $revisions */
    private static function pickEffectiveRevision(array $revisions): ?object
    {
        $best = null;
        foreach ($revisions as $rev) {
            if ($best === null) {
                $best = $rev;
                continue;
            }
            $rn = (int) ($rev->revision_numero ?? 0);
            $bn = (int) ($best->revision_numero ?? 0);
            if ($rn > $bn || ($rn === $bn && (int) ($rev->id ?? 0) > (int) ($best->id ?? 0))) {
                $best = $rev;
            }
        }
        return $best;
    }

    /** @param list<object> $calculations */
    private static function pickEffectiveCalculation(array $calculations, ?int $effectivePairingId): ?object
    {
        if ($calculations === []) {
            return null;
        }
        if ($effectivePairingId !== null) {
            $linked = [];
            foreach ($calculations as $calc) {
                if ($calc->id_pareo_jornada !== null && (int) $calc->id_pareo_jornada === $effectivePairingId) {
                    $linked[] = $calc;
                }
            }
            if ($linked !== []) {
                return self::pickEffectiveRevision($linked);
            }
        }
        return self::pickEffectiveRevision($calculations);
    }

    /** @param list<object> $evaluations */
    private static function pickEffectiveEvaluation(array $evaluations, ?int $effectiveCalcId): ?object
    {
        if ($evaluations === []) {
            return null;
        }
        if ($effectiveCalcId !== null) {
            $linked = [];
            foreach ($evaluations as $ev) {
                if ($ev->id_calculo_jornada !== null && (int) $ev->id_calculo_jornada === $effectiveCalcId) {
                    $linked[] = $ev;
                }
            }
            if ($linked !== []) {
                return self::pickEffectiveRevision($linked);
            }
        }
        return self::pickEffectiveRevision($evaluations);
    }

    /** @param list<object> $revisions */
    private static function pickEffectiveIncidenceRevision(array $revisions, int $revisionActual): ?object
    {
        if ($revisions === []) {
            return null;
        }
        if ($revisionActual > 0) {
            foreach ($revisions as $rv) {
                if ((int) ($rv->revision_numero ?? 0) === $revisionActual) {
                    return $rv;
                }
            }
        }
        return self::pickEffectiveRevision($revisions);
    }

    private static function hasEffectiveCalculatedMetrics(?object $calc): bool
    {
        if ($calc === null) {
            return false;
        }
        $st = strtoupper(trim((string) ($calc->estado_calculo ?? '')));
        if ($st === '' || str_contains($st, 'PENDING_SYNC') || in_array($st, ['UNPAIRED', 'NO_PUNCHES', 'AMBIGUOUS', 'NOT_CALCULATED'], true)) {
            return false;
        }
        if ($st === 'CALCULATED' || $st === 'COMPLETE') {
            return true;
        }
        return $calc->segundos_trabajados_totales !== null && (int) $calc->segundos_trabajados_totales > 0;
    }

    private function resolveLocalityTimezone(mixed $c, mixed $schema, int $localityId, string $date): string
    {
        if ($schema->hasTable('op_rh_v2_localidades_zonas_horarias')) {
            $row = $c->table('op_rh_v2_localidades_zonas_horarias')
                ->where('id_localidad', $localityId)
                ->where('valido_desde', '<=', $date)
                ->where(static function ($q) use ($date): void {
                    $q->whereNull('valido_hasta')->orWhere('valido_hasta', '>', $date);
                })
                ->orderByDesc('valido_desde')
                ->first(['timezone_iana']);
            if ($row !== null && is_string($row->timezone_iana ?? null)) {
                return self::validTimezoneOrDefault($row->timezone_iana);
            }
        }
        return self::DEFAULT_TIMEZONE;
    }

    private static function resolvePhysicalStationId(int $localityId): ?int
    {
        try {
            $c = Capsule::connection('default');
            $schema = Capsule::schema('default');
            if (!$schema->hasTable('op_rh_localidades') || !$schema->hasTable('tb_estaciones')) {
                return $localityId;
            }
            $loc = $c->table('op_rh_localidades')->where('id', $localityId)->first(['numlista']);
            if ($loc === null || $loc->numlista === null) {
                return $localityId;
            }
            $stations = $c->table('tb_estaciones')
                ->where('numlista', (int) $loc->numlista)
                ->where('estatus', 0)
                ->pluck('id')
                ->all();
            return count($stations) === 1 ? (int) $stations[0] : $localityId;
        } catch (Throwable) {
            return $localityId;
        }
    }

    private static function incidenceTypeLabel(string $code): string
    {
        return match ($code) {
            'VACATION' => 'Vacaciones',
            'PERMISSION' => 'Permiso',
            'DISABILITY', 'INCAPACITY' => 'Incapacidad',
            'AUTHORIZED_LATENESS' => 'Retardo autorizado',
            'AUTHORIZED_EARLY_DEPARTURE' => 'Salida anticipada autorizada',
            'OFFICIAL_MISSION' => 'Comisión oficial',
            '' => 'Tipo no disponible',
            default => ChecadorAuditSqlReadService::translateTechnicalStatus($code),
        };
    }

    private static function parseCivilDate(string $date): ?DateTimeImmutable
    {
        $date = trim($date);
        if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date) !== 1) {
            return null;
        }
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
        return $parsed instanceof DateTimeImmutable && $parsed->format('Y-m-d') === $date
            && !array_filter(DateTimeImmutable::getLastErrors() ?: []) ? $parsed : null;
    }

    private static function shiftDate(string $date, int $days): ?string
    {
        $parsed = self::parseCivilDate($date);
        if ($parsed === null) {
            return null;
        }
        $op = $days >= 0 ? ('+' . $days . ' days') : ($days . ' days');
        return $parsed->modify($op)->format('Y-m-d');
    }

    /** @return list<string> */
    private static function dateRangeList(string $startDate, string $endDate): array
    {
        $s = self::parseCivilDate($startDate);
        $e = self::parseCivilDate($endDate);
        if ($s === null || $e === null || $e < $s) {
            return [];
        }
        $out = [];
        for ($d = $s; $d <= $e; $d = $d->modify('+1 day')) {
            $out[] = $d->format('Y-m-d');
        }
        return $out;
    }

    private static function formatCivilDateEsMx(string $date): string
    {
        $p = self::parseCivilDate($date);
        if ($p === null) {
            return $date;
        }
        $m = self::MONTHS_ES[(int) $p->format('n')] ?? '';
        return (int) $p->format('j') . ' de ' . $m . ' de ' . $p->format('Y');
    }

    private static function validTimezoneOrDefault(string $tz): string
    {
        $tz = trim($tz);
        if ($tz !== '' && in_array($tz, timezone_identifiers_list(), true)) {
            return $tz;
        }
        return self::DEFAULT_TIMEZONE;
    }

    /** @return array{0:string,1:string} */
    private static function utcWindowForCivilDates(string $from, string $to, string $tzName): array
    {
        $tz = new DateTimeZone(self::validTimezoneOrDefault($tzName));
        $utc = new DateTimeZone('UTC');
        $start = new DateTimeImmutable($from . ' 00:00:00', $tz);
        $endExcl = (new DateTimeImmutable($to . ' 00:00:00', $tz))->modify('+1 day');
        return [
            $start->setTimezone($utc)->format('Y-m-d H:i:s'),
            $endExcl->setTimezone($utc)->format('Y-m-d H:i:s'),
        ];
    }

    private static function parseUtc(string $utc): ?DateTimeImmutable
    {
        $utc = trim($utc);
        if ($utc === '') {
            return null;
        }
        try {
            return new DateTimeImmutable($utc, new DateTimeZone('UTC'));
        } catch (Throwable) {
            return null;
        }
    }

    private static function formatUtcToLocalDisplay(string $utc, string $tzName): ?string
    {
        $dt = self::parseUtc($utc);
        if ($dt === null) {
            return null;
        }
        return $dt->setTimezone(new DateTimeZone(self::validTimezoneOrDefault($tzName)))->format('d/m/Y · H:i');
    }

    private static function formatUtcToLocalTime(string $utc, string $tzName): ?string
    {
        $dt = self::parseUtc($utc);
        if ($dt === null) {
            return null;
        }
        return $dt->setTimezone(new DateTimeZone(self::validTimezoneOrDefault($tzName)))->format('H:i');
    }
}
