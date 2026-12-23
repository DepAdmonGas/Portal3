<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Operativo\RhPersonal;
use App\Models\Operativo\RhPuestos;
use App\Models\Usuario;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Capsule\Manager as Capsule;
use Throwable;

/**
 * Strictly read-only SQL baseline reader for Planeación de cobertura (Checador · Dirección de Operaciones).
 *
 * Reuses existing Portal3 institutional services (ChecadorAccessService scope,
 * ChecadorAttendanceRosterService, ChecadorWeeklyScheduleSqlReadService,
 * ChecadorWeeklyScheduleService, ChecadorRolComodinesService, ChecadorLaborPolicy).
 *
 * Prohibitions enforced by construction:
 * - No database writes.
 * - No HTTP calls to API V2.
 * - No salary (op_rh_personal.sd), payroll, biometric, or credential fields ever queried.
 * - No invented operational demand or silent fallback to synthetic/illustrative data.
 */
final class ChecadorCoverageBaselineSqlReadService
{
    private const DEFAULT_TIMEZONE = 'America/Mexico_City';
    private const NOCTURNAL_START_MINUTE = 20 * 60; // 20:00
    private const NOCTURNAL_END_MINUTE = 6 * 60;    // 06:00
    private const MIXED_NOCTURNAL_LIMIT_EXCLUSIVE = 210; // < 3.5 h nocturnas = mixta

    private ChecadorAttendanceRosterService $rosterService;
    private ChecadorWeeklyScheduleSqlReadService $weeklyScheduleService;

    public function __construct(
        ?ChecadorAttendanceRosterService $rosterService = null,
        ?ChecadorWeeklyScheduleSqlReadService $weeklyScheduleService = null
    ) {
        $this->rosterService = $rosterService ?? new ChecadorAttendanceRosterService();
        $this->weeklyScheduleService = $weeklyScheduleService ?? new ChecadorWeeklyScheduleSqlReadService();
    }

    /**
     * Build the read-only institutional baseline for all authorized localities in scope.
     *
     * @param array<string, mixed> $access Validated output of ChecadorAccessService::authorize().
     * @return array{ok:bool,status:int,data?:array<string,mixed>,error?:array{code:string,message:string}}
     */
    public function readBaseline(Usuario $user, array $access, ?string $requestedWeekStart = null): array
    {
        if (empty($access['allowed'])) {
            return self::failure('access_denied', 'No tienes autorización vigente para consultar el alcance de Checador.', 403);
        }

        $stationWorkplaces = is_array($access['station_workplaces'] ?? null) ? $access['station_workplaces'] : [];
        $departmentWorkplaces = is_array($access['department_workplaces'] ?? null) ? $access['department_workplaces'] : [];
        $allWorkplaces = self::normalizeAuthorizedWorkplaces($stationWorkplaces, $departmentWorkplaces);
        if ($allWorkplaces === []) {
            return self::failure('empty_scope', 'No existen localidades autorizadas dentro de tu alcance institucional.', 403);
        }

        $todayLocal = (new DateTimeImmutable('now', new DateTimeZone(self::DEFAULT_TIMEZONE)))->format('Y-m-d');
        $monday = $requestedWeekStart !== null && trim($requestedWeekStart) !== ''
            ? ChecadorWeeklyScheduleService::monday(trim($requestedWeekStart))
            : ChecadorWeeklyScheduleService::monday($todayLocal);
        if ($monday === null) {
            return self::failure('invalid_week_start', 'Selecciona una fecha de semana válida (formato AAAA-MM-DD).', 422);
        }

        $weekDates = ChecadorWeeklyScheduleService::dates($monday);
        $weekEnd = $weekDates !== [] ? (string) $weekDates[count($weekDates) - 1]['date'] : $monday;
        $mondayObj = new DateTimeImmutable($monday, new DateTimeZone('UTC'));
        $weekEndExclusive = $mondayObj->modify('+7 days')->format('Y-m-d');
        $previousWeek = $mondayObj->modify('-7 days')->format('Y-m-d');
        $nextWeek = $mondayObj->modify('+7 days')->format('Y-m-d');

        try {
            $positionCatalog = self::readPositionCatalog();
            $comodinesSummary = $this->readComodinesBaseline($allWorkplaces, $monday, $weekEndExclusive);
            $authorizedComodinWorkerIds = array_fill_keys($comodinesSummary['worker_ids'], true);
            $legacyOperatingHours = self::readLegacyOperatingHoursReference(array_column($allWorkplaces, 'id'));
        } catch (Throwable) {
            return self::failure('baseline_read_unavailable', 'No fue posible consultar el catálogo institucional en MariaDB. Intenta nuevamente.', 503);
        }

        $seenCanonicalWorkerIds = [];
        $localitiesPayload = [];
        $missingInformation = [];

        $totalActiveFixed = 0;
        $totalScheduledWorkers = 0;
        $totalUnscheduledWorkers = 0;
        $totalWorkersWithoutPosition = 0;
        $totalDistinctTemplates = [];
        $localitiesWithoutSchedule = 0;
        $localitiesWithPartialSchedule = 0;
        $globalPositionsAgg = [];

        foreach ($allWorkplaces as $wp) {
            $localityId = (int) $wp['id'];
            $timezone = $this->weeklyScheduleService->timezoneForDate($localityId, $monday) ?? self::DEFAULT_TIMEZONE;
            $localityTodayLocal = (new DateTimeImmutable('now', new DateTimeZone($timezone)))->format('Y-m-d');

            // Active fixed staff is evaluated against today's operational roster in the station's
            // IANA timezone so stations without historical bitemporal backfill stay accurate on
            // Tuesday–Sunday and when navigating planning weeks.
            $roster = $this->rosterService->workersForAttendanceFilter($localityId, $localityTodayLocal, $timezone, false);
            $rosterReady = in_array((string) ($roster['status'] ?? ''), ['ready', 'partial'], true);
            $rawWorkers = $rosterReady && is_array($roster['workers'] ?? null) ? $roster['workers'] : [];

            // Deduplicate canonical worker IDs across localities and exclude comodines (puesto 14) from fixed headcount.
            $uniqueWorkerIds = [];
            $uniqueWorkers = [];
            foreach ($rawWorkers as $w) {
                $wid = (int) ($w['worker_id'] ?? 0);
                if ($wid < 1 || isset($seenCanonicalWorkerIds[$wid]) || isset($authorizedComodinWorkerIds[$wid])) {
                    continue;
                }
                $seenCanonicalWorkerIds[$wid] = $localityId;
                $uniqueWorkerIds[] = $wid;
                $uniqueWorkers[] = $w;
            }

            $workerPositions = self::readWorkerPositionMap($uniqueWorkerIds);
            $positionsAgg = [];
            $sinPuestoCount = 0;
            foreach ($uniqueWorkers as $w) {
                $wid = (int) $w['worker_id'];
                $posId = $workerPositions[$wid] ?? 0;
                $posName = $posId > 0 && isset($positionCatalog[$posId])
                    ? $positionCatalog[$posId]
                    : 'Sin puesto asignado';
                if ($posId <= 0 || !isset($positionCatalog[$posId])) {
                    $sinPuestoCount++;
                    $posId = 0;
                }
                if (!isset($positionsAgg[$posId])) {
                    $positionsAgg[$posId] = ['id' => $posId, 'nombre' => $posName, 'cantidad' => 0];
                }
                $positionsAgg[$posId]['cantidad']++;

                if (!isset($globalPositionsAgg[$posId])) {
                    $globalPositionsAgg[$posId] = ['id' => $posId, 'nombre' => $posName, 'cantidad' => 0];
                }
                $globalPositionsAgg[$posId]['cantidad']++;
            }
            usort($positionsAgg, static fn(array $a, array $b): int => ($b['cantidad'] <=> $a['cantidad']) ?: strcmp($a['nombre'], $b['nombre']));

            // Read M03 weekly schedule and M04 templates via existing SQL service.
            $weekRead = $rosterReady
                ? $this->weeklyScheduleService->readWeek($user, $localityId, $monday, $uniqueWorkers)
                : ['ok' => false, 'error' => ['kind' => 'roster_unavailable', 'status' => 503]];

            $templatesPayload = [];
            $scheduleSummary = self::emptyScheduleSummary($weekDates);
            $referenceDemand = null;

            if (!empty($weekRead['ok']) && is_array($weekRead['data'] ?? null)) {
                $weekData = $weekRead['data'];
                $templatesById = is_array($weekData['templates_by_id'] ?? null) ? $weekData['templates_by_id'] : [];
                $assignmentsByWorker = is_array($weekData['assignments_by_worker'] ?? null) ? $weekData['assignments_by_worker'] : [];

                foreach ($templatesById as $tplId => $tpl) {
                    if ((int) ($tpl['es_activo'] ?? 0) !== 1) {
                        continue;
                    }
                    $normalizedTpl = self::describeTemplate($tpl);
                    $templatesPayload[] = $normalizedTpl;
                    $totalDistinctTemplates[(int) $tplId] = true;
                }
                usort($templatesPayload, static fn(array $a, array $b): int => strcmp($a['hora_inicio'], $b['hora_inicio']) ?: strcmp($a['nombre'], $b['nombre']));

                $matrix = ChecadorWeeklyScheduleService::matrix($uniqueWorkers, $assignmentsByWorker, $templatesById, $monday);
                $scheduleSummary = self::summarizeWeeklyMatrix(
                    $matrix,
                    $weekDates,
                    $templatesById,
                    $workerPositions,
                    $positionCatalog
                );

                if ($scheduleSummary['trabajadores_programados'] > 0 && $scheduleSummary['turnos_programados'] !== []) {
                    $referenceDemand = self::buildReferenceDemandFromSchedule(
                        $scheduleSummary['turnos_programados'],
                        $legacyOperatingHours[$localityId] ?? null,
                        (string) ($scheduleSummary['estado'] ?? 'parcial')
                    );
                }
            } else {
                $errKind = (string) ($weekRead['error']['kind'] ?? 'unavailable');
                $scheduleSummary['estado'] = $errKind === 'permission_denied' ? 'restringida' : 'no_disponible';
                $scheduleSummary['mensaje'] = $errKind === 'permission_denied'
                    ? 'Tu perfil no cuenta con permiso de lectura de programación semanal para esta localidad.'
                    : 'No fue posible consultar la programación semanal en MariaDB para esta localidad.';
            }

            $fixedCount = count($uniqueWorkers);
            $totalActiveFixed += $fixedCount;
            $totalWorkersWithoutPosition += $sinPuestoCount;
            $totalScheduledWorkers += $scheduleSummary['trabajadores_programados'];
            $totalUnscheduledWorkers += $scheduleSummary['trabajadores_sin_programacion'];

            if ($scheduleSummary['estado'] === 'sin_programacion') {
                $localitiesWithoutSchedule++;
            } elseif ($scheduleSummary['estado'] === 'parcial') {
                $localitiesWithPartialSchedule++;
            }

            $comodinesAssignedHere = (int) ($comodinesSummary['assigned_by_locality'][$localityId] ?? 0);

            $localitiesPayload[] = [
                'id' => $localityId,
                'nombre' => (string) $wp['nombre'],
                'tipo' => (string) $wp['tipo'], // 'estacion' | 'departamento'
                'zona_horaria' => $timezone,
                'roster_status' => $rosterReady ? 'ready' : 'unavailable',
                'personal_fijo' => $fixedCount,
                'comodines_asignados' => $comodinesAssignedHere,
                'puestos' => array_values($positionsAgg),
                'sin_puesto_asignado' => $sinPuestoCount,
                'plantillas_activas' => $templatesPayload,
                'plantillas_count' => count($templatesPayload),
                'programacion_semanal' => $scheduleSummary,
                'horario_legado_referencia' => $legacyOperatingHours[$localityId] ?? null,
                'demanda_referencia' => $referenceDemand,
            ];
        }

        usort($globalPositionsAgg, static fn(array $a, array $b): int => ($b['cantidad'] <=> $a['cantidad']) ?: strcmp($a['nombre'], $b['nombre']));

        if ($localitiesWithoutSchedule > 0) {
            $missingInformation[] = $localitiesWithoutSchedule . ' localidad(es) no cuentan todavía con programación semanal registrada para la semana seleccionada; su demanda operativa aparece como "Demanda por configurar".';
        }
        if ($localitiesWithPartialSchedule > 0) {
            $missingInformation[] = $localitiesWithPartialSchedule . ' localidad(es) tienen programación semanal parcial (solo una fracción del personal activo tiene turnos asignados en Checador).';
        }
        if ($totalWorkersWithoutPosition > 0) {
            $missingInformation[] = $totalWorkersWithoutPosition . ' colaborador(es) activo(s) aparecen sin puesto asignado en el padrón institucional.';
        }
        if ($comodinesSummary['active_coverages_count'] === 0) {
            $missingInformation[] = 'No existen coberturas canónicas activas de personal comodín registradas para la semana seleccionada (' . $comodinesSummary['total'] . ' comodines disponibles en catálogo).';
        }
        $missingInformation[] = 'No existe información contractual individual verificable de horas contratadas por trabajador; los escenarios 2026–2030 aplican topes referenciales de simulación sin asumir que todo el personal tiene contratada la jornada máxima ni declarar cumplimiento legal.';

        $weekContainsRosterDate = $todayLocal >= $monday && $todayLocal <= $weekEnd;
        $rosterDateEsMx = self::formatDateShortEsMx($todayLocal);
        $weekRangeEsMx = self::formatWeekRangeEsMx($monday, $weekEnd);

        return [
            'ok' => true,
            'status' => 200,
            'data' => [
                'meta' => [
                    'titulo' => 'Planeación de cobertura operativa',
                    'origen_datos' => 'Fuentes institucionales de solo lectura (Portal3 · MariaDB)',
                    'aviso_simulacion' => 'Información institucional de solo lectura. Los escenarios de reducción laboral, la demanda operativa configurada y las estimaciones económicas se ejecutan únicamente en simulación y no modifican horarios, programación real ni nómina.',
                    'limitacion_contractual' => 'No existe información contractual individual verificable de jornada contratada; los escenarios 2026–2030 son parámetros referenciales y no constituyen evaluación ni declaración de cumplimiento legal.',
                    'padron_fecha_referencia' => $todayLocal,
                    'padron_fecha_referencia_es_mx' => $rosterDateEsMx,
                    'padron_es_vigente_actual' => true,
                    'semana_contiene_fecha_padron' => $weekContainsRosterDate,
                    'aviso_padron_vigente' => $weekContainsRosterDate
                        ? 'Padrón activo vigente al ' . $rosterDateEsMx . ' · Programación semanal del ' . $weekRangeEsMx . '.'
                        : 'Padrón activo vigente al ' . $rosterDateEsMx . ' (referencia actual, no corresponde a un padrón histórico verificado) · Programación semanal consultada: ' . $weekRangeEsMx . '.',
                ],
                'semana' => [
                    'week_start' => $monday,
                    'week_end' => $weekEnd,
                    'week_start_es_mx' => self::formatDateShortEsMx($monday),
                    'week_end_es_mx' => self::formatDateShortEsMx($weekEnd),
                    'label_es_mx' => $weekRangeEsMx,
                    'previous_week' => $previousWeek,
                    'next_week' => $nextWeek,
                    'dates' => $weekDates,
                ],
                'escenarios_jornada' => self::referenceScenarios(),
                'parametros_default' => [
                    'escenario_id' => '2026',
                    'horas_semanales' => 48,
                    'descansos_semana' => 1,
                    'ausentismo_pct' => 4,
                    'comodines_totales' => $comodinesSummary['total'],
                    'eficiencia_comodines_pct' => 95,
                    'estrategia' => 'hibrida',
                    'economico' => [
                        'costo_mensual_plaza' => 13500,
                        'carga_patronal_pct' => 28,
                        'costo_hora_adicional' => 135,
                        'costo_incorporacion' => 3500,
                        'pct_nuevas_plazas' => 80,
                    ],
                ],
                'catalogo_puestos' => array_values($globalPositionsAgg),
                'comodines' => [
                    'totales' => $comodinesSummary['total'],
                    'asignados_red' => $comodinesSummary['assigned_total'],
                    'disponibles_red' => $comodinesSummary['available_total'],
                    'coberturas_activas_semana' => $comodinesSummary['active_coverages_count'],
                ],
                'localidades' => $localitiesPayload,
                'resumen_fuentes' => [
                    'estaciones_autorizadas' => count($stationWorkplaces),
                    'departamentos_autorizados' => count($departmentWorkplaces),
                    'personal_activo_fijo' => $totalActiveFixed,
                    'comodines_catalogo' => $comodinesSummary['total'],
                    'comodines_asignados_semana' => $comodinesSummary['assigned_total'],
                    'personal_total_red' => $totalActiveFixed + $comodinesSummary['total'],
                    'puestos_distintos' => count($globalPositionsAgg),
                    'sin_puesto_asignado' => $totalWorkersWithoutPosition,
                    'plantillas_activas_distintas' => count($totalDistinctTemplates),
                    'trabajadores_programados_semana' => $totalScheduledWorkers,
                    'trabajadores_sin_programacion_semana' => $totalUnscheduledWorkers,
                    'localidades_sin_programacion' => $localitiesWithoutSchedule,
                    'localidades_programacion_parcial' => $localitiesWithPartialSchedule,
                    'faltantes' => $missingInformation,
                ],
            ],
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $stations
     * @param array<int, array<string, mixed>> $departments
     * @return list<array{id:int,nombre:string,tipo:string}>
     */
    private static function normalizeAuthorizedWorkplaces(array $stations, array $departments): array
    {
        $list = [];
        $seen = [];
        foreach ($stations as $item) {
            $id = (int) ($item['id'] ?? 0);
            $name = trim((string) ($item['nombre'] ?? ''));
            if ($id > 0 && $name !== '' && !isset($seen[$id])) {
                $seen[$id] = true;
                $list[] = ['id' => $id, 'nombre' => $name, 'tipo' => 'estacion'];
            }
        }
        foreach ($departments as $item) {
            $id = (int) ($item['id'] ?? 0);
            $name = trim((string) ($item['nombre'] ?? ''));
            if ($id > 0 && $name !== '' && !isset($seen[$id])) {
                $seen[$id] = true;
                $list[] = ['id' => $id, 'nombre' => $name, 'tipo' => 'departamento'];
            }
        }
        return $list;
    }

    /** @return array<int, string> */
    private static function readPositionCatalog(): array
    {
        $rows = RhPuestos::query()->get(['id', 'puesto']);
        $map = [];
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $label = trim((string) $row->puesto);
            if ($id > 0 && $label !== '') {
                $map[$id] = $label;
            }
        }
        return $map;
    }

    /**
     * @param list<int> $workerIds
     * @return array<int, int>
     */
    private static function readWorkerPositionMap(array $workerIds): array
    {
        if ($workerIds === []) {
            return [];
        }
        // Explicitly select only canonical id and puesto; never query sd (salary) or sensitive columns.
        $rows = RhPersonal::query()->whereIn('id', $workerIds)->get(['id', 'puesto']);
        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row->id] = (int) ($row->puesto ?? 0);
        }
        return $map;
    }

    /**
     * Read Comodines (puesto 14 per owner policy) and canonical authorized coverages overlapping the week.
     *
     * @param list<array{id:int,nombre:string,tipo:string}> $authorizedWorkplaces
     * @return array{total:int,assigned_total:int,available_total:int,active_coverages_count:int,worker_ids:list<int>,assigned_by_locality:array<int,int>}
     */
    private function readComodinesBaseline(array $authorizedWorkplaces, string $weekStart, string $weekEndExclusive): array
    {
        $authorizedIds = array_map(static fn(array $w): int => (int) $w['id'], $authorizedWorkplaces);
        $authorizedSet = array_fill_keys($authorizedIds, true);

        $comodinWorkers = RhPersonal::query()
            ->where('puesto', ChecadorRolComodinesService::COVERAGE_WORKER_POSITION_ID)
            ->whereIn('estado', ChecadorRolComodinesService::COVERAGE_WORKER_ALLOWED_STATES)
            ->orderBy('id')
            ->get(['id']);

        $workerIds = [];
        foreach ($comodinWorkers as $row) {
            $wid = (int) $row->id;
            if ($wid > 0) {
                $workerIds[$wid] = $wid;
            }
        }
        $workerIdList = array_values($workerIds);
        $totalComodines = count($workerIdList);

        $assignedByLocality = [];
        $assignedWorkersSeen = [];
        $activeCoveragesCount = 0;

        try {
            $connection = Capsule::connection();
            $latest = $connection->table('op_rh_v2_worker_workplace_coverage_versions')
                ->select('coverage_uuid')
                ->selectRaw('MAX(id) AS latest_id')
                ->groupBy('coverage_uuid');

            $coverages = $connection->table('op_rh_v2_worker_workplace_coverage_versions AS c')
                ->joinSub($latest, 'l', static function ($join): void {
                    $join->on('c.id', '=', 'l.latest_id');
                })
                ->where('c.status', 'AUTHORIZED')
                ->where('c.valid_from_local', '<', $weekEndExclusive)
                ->where('c.valid_to_local_exclusive', '>', $weekStart)
                ->get(['c.id_worker', 'c.id_coverage_workplace']);

            foreach ($coverages as $cov) {
                $wid = (int) ($cov->id_worker ?? 0);
                $targetLoc = (int) ($cov->id_coverage_workplace ?? 0);
                if ($wid < 1 || !isset($authorizedSet[$targetLoc])) {
                    continue;
                }
                $activeCoveragesCount++;
                // Never double-count the same comodín simultaneously in two localities.
                if (isset($assignedWorkersSeen[$wid])) {
                    continue;
                }
                if (!isset($workerIds[$wid])) {
                    $workerIds[$wid] = $wid;
                    $workerIdList[] = $wid;
                    $totalComodines = count($workerIdList);
                }
                $assignedWorkersSeen[$wid] = $targetLoc;
                $assignedByLocality[$targetLoc] = ($assignedByLocality[$targetLoc] ?? 0) + 1;
            }
        } catch (Throwable) {
            // Canonical coverage table unavailable: keep 0 assigned without inventing assignments.
        }

        $assignedTotal = count($assignedWorkersSeen);
        $availableTotal = max(0, $totalComodines - $assignedTotal);

        return [
            'total' => $totalComodines,
            'assigned_total' => $assignedTotal,
            'available_total' => $availableTotal,
            'active_coverages_count' => $activeCoveragesCount,
            'worker_ids' => $workerIdList,
            'assigned_by_locality' => $assignedByLocality,
        ];
    }

    /**
     * @param list<int> $localityIds
     * @return array<int, array{horarios_registrados:int,hora_inicio_min:string,hora_fin_max:string}>
     */
    private static function readLegacyOperatingHoursReference(array $localityIds): array
    {
        if ($localityIds === []) {
            return [];
        }
        try {
            $rows = Capsule::connection()->table('op_rh_localidades_horario')
                ->selectRaw('id_estacion, COUNT(*) AS n, MIN(hora_entrada) AS min_in, MAX(hora_salida) AS max_out')
                ->whereIn('id_estacion', $localityIds)
                ->groupBy('id_estacion')
                ->get();
            $out = [];
            foreach ($rows as $row) {
                $out[(int) $row->id_estacion] = [
                    'horarios_registrados' => (int) $row->n,
                    'hora_inicio_min' => substr((string) ($row->min_in ?? ''), 0, 5),
                    'hora_fin_max' => substr((string) ($row->max_out ?? ''), 0, 5),
                ];
            }
            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Normalize an M04 template and classify its jornada strictly from WORK segment minutes.
     *
     * @param array<string, mixed> $tpl
     * @return array<string, mixed>
     */
    public static function describeTemplate(array $tpl): array
    {
        $segments = is_array($tpl['segmentos'] ?? null) ? $tpl['segmentos'] : [];
        usort($segments, static fn(array $a, array $b): int => (int) ($a['ordinal'] ?? 0) <=> (int) ($b['ordinal'] ?? 0));

        $workSegments = array_values(array_filter(
            $segments,
            static fn(array $s): bool => strtoupper((string) ($s['tipo_segmento'] ?? '')) === 'WORK'
        ));
        $breakSegments = array_values(array_filter(
            $segments,
            static fn(array $s): bool => strtoupper((string) ($s['tipo_segmento'] ?? '')) === 'BREAK'
        ));

        $workMinutes = 0;
        $nocturnalWorkMinutes = 0;
        $breakMinutes = 0;
        $crossesMidnight = false;

        foreach ($workSegments as $seg) {
            [$startMin, $endMin, $segCrosses] = self::segmentMinuteBounds($seg);
            if ($endMin > $startMin) {
                $workMinutes += ($endMin - $startMin);
                $nocturnalWorkMinutes += self::nocturnalOverlapMinutes($startMin, $endMin);
            }
            if ($segCrosses) {
                $crossesMidnight = true;
            }
        }
        foreach ($breakSegments as $seg) {
            [$startMin, $endMin] = self::segmentMinuteBounds($seg);
            if ($endMin > $startMin) {
                $breakMinutes += ($endMin - $startMin);
            }
        }

        $horaInicio = $workSegments !== [] ? substr((string) ($workSegments[0]['hora_inicio_local'] ?? ''), 0, 5) : '';
        $lastWork = $workSegments !== [] ? $workSegments[count($workSegments) - 1] : null;
        $horaFin = $lastWork !== null ? substr((string) ($lastWork['hora_fin_local'] ?? ''), 0, 5) : '';
        if ($lastWork !== null && (int) ($lastWork['dia_offset_fin'] ?? 0) > (int) ($workSegments[0]['dia_offset_inicio'] ?? 0)) {
            $crossesMidnight = true;
        }

        $clasificacion = 'por_determinar';
        if ($workMinutes > 0) {
            if ($nocturnalWorkMinutes === 0) {
                $clasificacion = 'diurna';
            } elseif ($nocturnalWorkMinutes < self::MIXED_NOCTURNAL_LIMIT_EXCLUSIVE) {
                $clasificacion = 'mixta';
            } else {
                $clasificacion = 'nocturna';
            }
        }

        $tipoTurnoDb = strtoupper((string) ($tpl['tipo_turno'] ?? 'REGULAR'));
        $esNocturno = $clasificacion === 'nocturna' || $tipoTurnoDb === 'NOCTURNO' || $crossesMidnight;

        return [
            'id' => (int) ($tpl['id'] ?? 0),
            'clave' => (string) ($tpl['clave'] ?? ''),
            'nombre' => self::cleanTemplateName((string) ($tpl['nombre'] ?? '')),
            'scope' => strtoupper((string) ($tpl['scope'] ?? 'GLOBAL')),
            'tipo_turno' => $tipoTurnoDb,
            'hora_inicio' => $horaInicio !== '' ? $horaInicio : 'No definida',
            'hora_fin' => $horaFin !== '' ? $horaFin : 'No definida',
            'duracion_minutos' => $workMinutes,
            'duracion_horas' => round($workMinutes / 60, 2),
            'descanso_intermedio_horas' => round($breakMinutes / 60, 2),
            'minutos_nocturnos' => $nocturnalWorkMinutes,
            'clasificacion' => $clasificacion,
            'cruza_medianoche' => $crossesMidnight,
            'es_nocturno' => $esNocturno,
        ];
    }

    /**
     * @param array<string, mixed> $seg
     * @return array{0:int,1:int,2:bool}
     */
    private static function segmentMinuteBounds(array $seg): array
    {
        $startClock = self::clockToMinutes((string) ($seg['hora_inicio_local'] ?? ''));
        $endClock = self::clockToMinutes((string) ($seg['hora_fin_local'] ?? ''));
        if ($startClock === null || $endClock === null) {
            return [0, 0, false];
        }
        $offStart = max(0, (int) ($seg['dia_offset_inicio'] ?? 0));
        $offEnd = max(0, (int) ($seg['dia_offset_fin'] ?? 0));
        $start = $offStart * 1440 + $startClock;
        $end = $offEnd * 1440 + $endClock;
        if ($end < $start) {
            $end += 1440;
            $offEnd++;
        }
        $crosses = ($offEnd > $offStart) || ($end > 1440 && $start < 1440);
        return [$start, $end, $crosses];
    }

    private static function clockToMinutes(string $clock): ?int
    {
        if (preg_match('/\A([01]\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?\z/', trim($clock), $m) !== 1) {
            return null;
        }
        return ((int) $m[1]) * 60 + (int) $m[2];
    }

    private static function nocturnalOverlapMinutes(int $start, int $end): int
    {
        if ($end <= $start) {
            return 0;
        }
        $overlap = 0;
        $startDay = intdiv($start, 1440);
        $endDay = intdiv(max(0, $end - 1), 1440);
        for ($d = $startDay; $d <= $endDay; $d++) {
            $dayBase = $d * 1440;
            // Early morning window 00:00–06:00
            $overlap += max(0, min($end, $dayBase + self::NOCTURNAL_END_MINUTE) - max($start, $dayBase));
            // Evening/night window 20:00–24:00
            $overlap += max(0, min($end, $dayBase + 1440) - max($start, $dayBase + self::NOCTURNAL_START_MINUTE));
        }
        return $overlap;
    }

    private static function cleanTemplateName(string $raw): string
    {
        $display = trim($raw);
        $display = preg_replace('/^Legacy\s+[^—–-]+[—–-]\s*/iu', '', $display) ?? $display;
        $display = preg_replace('/\s*(?:[—–-]\s*)?\b\d{1,2}:\d{2}(?::\d{2})?\s*[—–-]\s*\d{1,2}:\d{2}(?::\d{2})?(?:\s*\(\+?\d+\s*d[ií]a\))?\s*$/u', '', $display) ?? $display;
        $display = preg_replace('/\s{2,}/u', ' ', $display) ?? $display;
        $display = trim($display, " \t\n\r\0\x0B·|—–-_");
        return $display !== '' ? $display : 'Turno sin nombre';
    }

    /**
     * @param list<array<string, mixed>> $weekDates
     * @return array<string, mixed>
     */
    private static function emptyScheduleSummary(array $weekDates): array
    {
        $days = [];
        foreach ($weekDates as $d) {
            $days[] = [
                'fecha' => (string) ($d['date'] ?? ''),
                'dia' => (string) ($d['label'] ?? ''),
                'programados' => 0,
                'descansos' => 0,
                'sin_asignacion' => 0,
                'horas_programadas' => 0.0,
            ];
        }
        return [
            'estado' => 'sin_programacion',
            'mensaje' => 'Sin programación semanal registrada para esta semana.',
            'trabajadores_programados' => 0,
            'trabajadores_sin_programacion' => 0,
            'horas_programadas_semana' => 0.0,
            'turnos_programados_semana' => 0,
            'descansos_programados_semana' => 0,
            'turnos_nocturnos_programados' => 0,
            'turnos_medianoche_programados' => 0,
            'conflictos_mismo_colaborador' => 0,
            'turnos_programados' => [],
            'resumen_diario' => $days,
        ];
    }

    /**
     * Aggregate M03 weekly matrix without returning individual PII.
     *
     * @param array<string, mixed> $matrix
     * @param list<array<string, mixed>> $weekDates
     * @param array<int, array<string, mixed>> $templatesById
     * @param array<int, int> $workerPositions
     * @param array<int, string> $positionCatalog
     * @return array<string, mixed>
     */
    private static function summarizeWeeklyMatrix(
        array $matrix,
        array $weekDates,
        array $templatesById,
        array $workerPositions,
        array $positionCatalog
    ): array {
        $summary = self::emptyScheduleSummary($weekDates);
        $workers = is_array($matrix['workers'] ?? null) ? $matrix['workers'] : [];
        if ($workers === []) {
            return $summary;
        }

        $describedTemplates = [];
        foreach ($templatesById as $tid => $tpl) {
            $describedTemplates[(int) $tid] = self::describeTemplate($tpl);
        }

        $dayIndexByDate = [];
        foreach ($summary['resumen_diario'] as $idx => $d) {
            $dayIndexByDate[$d['fecha']] = $idx;
        }

        $programmedByTemplate = [];
        $workersWithSchedule = 0;
        $workersWithoutSchedule = 0;

        foreach ($workers as $worker) {
            $wid = (int) ($worker['worker_id'] ?? 0);
            $posId = $workerPositions[$wid] ?? 0;
            $posName = $posId > 0 && isset($positionCatalog[$posId]) ? $positionCatalog[$posId] : 'Sin puesto asignado';
            if ($posId <= 0 || !isset($positionCatalog[$posId])) {
                $posId = 0;
            }

            $cells = is_array($worker['cells'] ?? null) ? $worker['cells'] : [];
            $workerHasAny = false;

            foreach ($weekDates as $dayInfo) {
                $date = (string) ($dayInfo['date'] ?? '');
                $dIdx = $dayIndexByDate[$date] ?? null;
                $cell = is_array($cells[$date] ?? null) ? $cells[$date] : [];
                $status = (string) ($cell['status'] ?? 'unassigned');

                if ($status === 'assigned') {
                    $workerHasAny = true;
                    $tplId = (int) (
                        $cell['template']['id']
                        ?? $cell['assignment']['id_plantilla']
                        ?? $cell['template_id']
                        ?? 0
                    );
                    $tplDesc = $describedTemplates[$tplId] ?? (
                        is_array($cell['template'] ?? null)
                            ? self::describeTemplate($cell['template'])
                            : [
                                'id' => $tplId,
                                'clave' => '',
                                'nombre' => 'Turno asignado',
                                'hora_inicio' => 'No definida',
                                'hora_fin' => 'No definida',
                                'duracion_horas' => 0.0,
                                'clasificacion' => 'por_determinar',
                                'cruza_medianoche' => false,
                                'es_nocturno' => false,
                            ]
                    );

                    $durMin = (int) ($tplDesc['duracion_minutos'] ?? round(((float) ($tplDesc['duracion_horas'] ?? 0)) * 60));
                    $dur = $durMin / 60;
                    $summary['horas_programadas_semana'] += $dur;
                    $summary['turnos_programados_semana']++;
                    if (!empty($tplDesc['es_nocturno'])) {
                        $summary['turnos_nocturnos_programados']++;
                    }
                    if (!empty($tplDesc['cruza_medianoche'])) {
                        $summary['turnos_medianoche_programados']++;
                    }
                    if ($dIdx !== null) {
                        $summary['resumen_diario'][$dIdx]['programados']++;
                        $summary['resumen_diario'][$dIdx]['horas_programadas'] += $dur;
                    }

                    if (!isset($programmedByTemplate[$tplId])) {
                        $programmedByTemplate[$tplId] = [
                            'template_id' => $tplId,
                            'clave' => $tplDesc['clave'],
                            'nombre' => $tplDesc['nombre'],
                            'hora_inicio' => $tplDesc['hora_inicio'],
                            'hora_fin' => $tplDesc['hora_fin'],
                            'duracion_horas' => $dur,
                            'clasificacion' => $tplDesc['clasificacion'],
                            'cruza_medianoche' => $tplDesc['cruza_medianoche'],
                            'es_nocturno' => $tplDesc['es_nocturno'],
                            'turnos_semana' => 0,
                            'horas_semana' => 0.0,
                            'por_dia' => array_fill(0, count($weekDates), 0),
                            'puestos_por_dia' => [],
                            'puestos_totales' => [],
                        ];
                    }
                    $programmedByTemplate[$tplId]['turnos_semana']++;
                    $programmedByTemplate[$tplId]['horas_semana'] += $dur;
                    if ($dIdx !== null) {
                        $programmedByTemplate[$tplId]['por_dia'][$dIdx]++;
                        $programmedByTemplate[$tplId]['puestos_por_dia'][$dIdx][$posId] =
                            ($programmedByTemplate[$tplId]['puestos_por_dia'][$dIdx][$posId] ?? 0) + 1;
                    }
                    if (!isset($programmedByTemplate[$tplId]['puestos_totales'][$posId])) {
                        $programmedByTemplate[$tplId]['puestos_totales'][$posId] = [
                            'puesto_id' => $posId,
                            'nombre' => $posName,
                            'turnos_semana' => 0,
                            'horas_semana' => 0.0,
                            'pico_diario' => 0,
                            'por_dia' => array_fill(0, count($weekDates), 0),
                        ];
                    }
                    $programmedByTemplate[$tplId]['puestos_totales'][$posId]['turnos_semana']++;
                    $programmedByTemplate[$tplId]['puestos_totales'][$posId]['horas_semana'] += $dur;
                    if ($dIdx !== null) {
                        $programmedByTemplate[$tplId]['puestos_totales'][$posId]['por_dia'][$dIdx]++;
                    }
                } elseif ($status === 'rest') {
                    $workerHasAny = true;
                    $summary['descansos_programados_semana']++;
                    if ($dIdx !== null) {
                        $summary['resumen_diario'][$dIdx]['descansos']++;
                    }
                } elseif ($status === 'ambiguous') {
                    $workerHasAny = true;
                    $summary['conflictos_mismo_colaborador']++;
                    if ($dIdx !== null) {
                        $summary['resumen_diario'][$dIdx]['sin_asignacion']++;
                    }
                } else {
                    if ($dIdx !== null) {
                        $summary['resumen_diario'][$dIdx]['sin_asignacion']++;
                    }
                }
            }

            if ($workerHasAny) {
                $workersWithSchedule++;
            } else {
                $workersWithoutSchedule++;
            }
        }

        foreach ($summary['resumen_diario'] as &$d) {
            $d['horas_programadas'] = round((float) $d['horas_programadas'], 1);
        }
        unset($d);

        $turnosResumen = [];
        foreach ($programmedByTemplate as $item) {
            $diasActivos = count(array_filter($item['por_dia'], static fn(int $c): bool => $c > 0));
            $picoDiario = $item['por_dia'] !== [] ? max($item['por_dia']) : 0;
            foreach ($item['puestos_por_dia'] as $dayCounts) {
                foreach ($dayCounts as $pid => $cnt) {
                    if (isset($item['puestos_totales'][$pid]) && $cnt > $item['puestos_totales'][$pid]['pico_diario']) {
                        $item['puestos_totales'][$pid]['pico_diario'] = $cnt;
                    }
                }
            }
            foreach ($item['puestos_totales'] as &$pt) {
                $pt['horas_semana'] = round((float) $pt['horas_semana'], 2);
                $pt['dias_activos'] = count(array_filter($pt['por_dia'], static fn(int $c): bool => $c > 0));
            }
            unset($pt);
            $puestosList = array_values($item['puestos_totales']);
            usort($puestosList, static fn(array $a, array $b): int => $b['turnos_semana'] <=> $a['turnos_semana']);

            $turnosResumen[] = [
                'template_id' => $item['template_id'],
                'clave' => $item['clave'],
                'nombre' => $item['nombre'],
                'hora_inicio' => $item['hora_inicio'],
                'hora_fin' => $item['hora_fin'],
                'duracion_horas' => round((float) $item['duracion_horas'], 2),
                'clasificacion' => $item['clasificacion'],
                'cruza_medianoche' => (bool) $item['cruza_medianoche'],
                'es_nocturno' => (bool) $item['es_nocturno'],
                'dias_activos' => $diasActivos,
                'pico_diario' => $picoDiario,
                'turnos_semana' => $item['turnos_semana'],
                'horas_semana' => round((float) $item['horas_semana'], 1),
                'por_dia' => $item['por_dia'],
                'puestos' => $puestosList,
            ];
        }
        usort($turnosResumen, static fn(array $a, array $b): int => strcmp($a['hora_inicio'], $b['hora_inicio']) ?: strcmp($a['nombre'], $b['nombre']));

        $summary['horas_programadas_semana'] = round((float) $summary['horas_programadas_semana'], 1);
        $summary['trabajadores_programados'] = $workersWithSchedule;
        $summary['trabajadores_sin_programacion'] = $workersWithoutSchedule;
        $summary['turnos_programados'] = $turnosResumen;

        if ($workersWithSchedule === 0) {
            $summary['estado'] = 'sin_programacion';
            $summary['mensaje'] = 'Sin programación semanal registrada para esta semana.';
        } elseif ($workersWithoutSchedule > 0) {
            $summary['estado'] = 'parcial';
            $summary['mensaje'] = 'Programación semanal parcial: ' . $workersWithSchedule . ' de ' . count($workers) . ' colaboradores activos cuentan con asignación esta semana.';
        } else {
            $summary['estado'] = 'completa';
            $summary['mensaje'] = 'Todos los colaboradores activos cuentan con programación semanal registrada.';
        }

        return $summary;
    }

    /**
     * Build an explicit optional reference demand derived strictly from real programmed shifts.
     *
     * Preserves exact observed daily counts and weekly hours without extrapolating peak headcount
     * across inactive/lower days and without auto-validating partial schedules as operational demand.
     *
     * @param list<array<string, mixed>> $programmedShifts
     * @param array{horarios_registrados:int,hora_inicio_min:string,hora_fin_max:string}|null $legacyHours
     * @param string $scheduleState
     * @return array<string, mixed>
     */
    private static function buildReferenceDemandFromSchedule(
        array $programmedShifts,
        ?array $legacyHours,
        string $scheduleState = 'parcial'
    ): array {
        $turnos = [];
        $usedKeys = [];
        $maxDays = 0;
        $totalObservedHours = 0.0;

        foreach ($programmedShifts as $idx => $sh) {
            $dur = (float) ($sh['duracion_horas'] ?? 0);
            if ($dur <= 0) {
                continue;
            }
            $dias = max(1, (int) ($sh['dias_activos'] ?? 1));
            $maxDays = max($maxDays, $dias);
            $totalObservedHours += (float) ($sh['horas_semana'] ?? 0);

            $puestosReq = [];
            foreach ($sh['puestos'] ?? [] as $p) {
                $pico = max(1, (int) ($p['pico_diario'] ?? 1));
                $turnosObs = max(1, (int) ($p['turnos_semana'] ?? $pico));
                $porDia = is_array($p['por_dia'] ?? null) ? array_values(array_map('intval', $p['por_dia'])) : [];
                $pid = (int) ($p['puesto_id'] ?? 0);
                $puestosReq[] = [
                    'puesto_id' => $pid,
                    'nombre' => $pid === 0 ? 'Sin puesto asignado' : (string) ($p['nombre'] ?? 'Sin puesto asignado'),
                    'posiciones' => $pico,
                    'turnos_semana_observados' => $turnosObs,
                    'dias_observados' => max(1, (int) ($p['dias_activos'] ?? $dias)),
                    'horas_observadas_semana' => round((float) ($p['horas_semana'] ?? ($turnosObs * $dur)), 2),
                    'por_dia' => $porDia,
                ];
            }
            if ($puestosReq === []) {
                $turnosObs = max(1, (int) ($sh['turnos_semana'] ?? 1));
                $puestosReq[] = [
                    'puesto_id' => 0,
                    'nombre' => 'Sin puesto asignado',
                    'posiciones' => max(1, (int) ($sh['pico_diario'] ?? 1)),
                    'turnos_semana_observados' => $turnosObs,
                    'dias_observados' => $dias,
                    'horas_observadas_semana' => round($turnosObs * $dur, 2),
                    'por_dia' => is_array($sh['por_dia'] ?? null) ? array_values(array_map('intval', $sh['por_dia'])) : [],
                ];
            }

            $baseKey = trim((string) ($sh['clave'] ?? ''));
            if ($baseKey === '') {
                $baseKey = 'REF-' . ($idx + 1);
            }
            $tplId = (int) ($sh['template_id'] ?? 0);
            $uniqueKey = isset($usedKeys[$baseKey])
                ? $baseKey . '-' . ($tplId > 0 ? $tplId : ($idx + 1))
                : $baseKey;
            $usedKeys[$uniqueKey] = true;

            $turnos[] = [
                'clave' => $uniqueKey,
                'template_id' => $tplId,
                'nombre' => (string) ($sh['nombre'] ?? 'Turno programado'),
                'hora_inicio' => (string) ($sh['hora_inicio'] ?? 'No definida'),
                'hora_fin' => (string) ($sh['hora_fin'] ?? 'No definida'),
                'horario' => $sh['hora_inicio'] . '–' . $sh['hora_fin'] . (!empty($sh['cruza_medianoche']) ? ' (+1 día)' : ''),
                'tipo' => (string) ($sh['clasificacion'] ?? 'por_determinar'),
                'cruza_medianoche' => (bool) ($sh['cruza_medianoche'] ?? false),
                'horas' => round($dur, 2),
                'dias' => $dias,
                'modo_calculo' => 'observado_diario',
                'turnos_semana_observados' => (int) ($sh['turnos_semana'] ?? 0),
                'horas_observadas_semana' => round((float) ($sh['horas_semana'] ?? 0), 2),
                'por_dia' => is_array($sh['por_dia'] ?? null) ? array_values(array_map('intval', $sh['por_dia'])) : [],
                'puestos_requeridos' => $puestosReq,
            ];
        }

        $isPartial = $scheduleState === 'parcial';
        return [
            'fuente' => 'referencia_programacion_real',
            'etiqueta_fuente' => $isPartial
                ? 'Referencia de programación semanal parcial (pendiente de validar como demanda operativa)'
                : 'Referencia derivada de la programación semanal real (pendiente de validar)',
            'validada' => false,
            'es_programacion_parcial' => $isPartial,
            'ventana_operacion_horas' => 0,
            'dias_operacion' => max(1, $maxDays),
            'horas_especiales_semana' => 0,
            'horas_observadas_semana' => round($totalObservedHours, 2),
            'horario_legado_ref' => $legacyHours,
            'turnos' => $turnos,
        ];
    }

    private static function formatDateShortEsMx(string $isoDate): string
    {
        if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $isoDate, $m) !== 1) {
            return $isoDate;
        }
        return $m[3] . '/' . $m[2] . '/' . $m[1];
    }

    private static function formatWeekRangeEsMx(string $mondayIso, string $sundayIso): string
    {
        $months = [
            1 => 'enero', 2 => 'febrero', 3 => 'marzo', 4 => 'abril',
            5 => 'mayo', 6 => 'junio', 7 => 'julio', 8 => 'agosto',
            9 => 'septiembre', 10 => 'octubre', 11 => 'noviembre', 12 => 'diciembre',
        ];
        if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $mondayIso, $s) !== 1
            || preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $sundayIso, $e) !== 1) {
            return $mondayIso . ' al ' . $sundayIso;
        }
        $sDay = (int) $s[3];
        $sMon = $months[(int) $s[2]] ?? $s[2];
        $sYr = (int) $s[1];
        $eDay = (int) $e[3];
        $eMon = $months[(int) $e[2]] ?? $e[2];
        $eYr = (int) $e[1];

        if ($sYr === $eYr && $sMon === $eMon) {
            return "{$sDay} al {$eDay} de {$eMon} de {$eYr}";
        }
        if ($sYr === $eYr) {
            return "{$sDay} de {$sMon} al {$eDay} de {$eMon} de {$eYr}";
        }
        return "{$sDay} de {$sMon} de {$sYr} al {$eDay} de {$eMon} de {$eYr}";
    }

    /** @return list<array<string, mixed>> */
    private static function referenceScenarios(): array
    {
        $defs = [
            2026 => 'Referencia vigente',
            2027 => 'Etapa 1 (-2 h)',
            2028 => 'Etapa 2 (-4 h)',
            2029 => 'Etapa 3 (-6 h)',
            2030 => 'Etapa final (-8 h)',
        ];
        $out = [];
        foreach ($defs as $year => $title) {
            $policy = ChecadorLaborPolicy::referenceForDate($year . '-01-01');
            $hours = (int) ($policy['ordinary_weekly_max_hours'] ?? (48 - ($year - 2026) * 2));
            $extra = (int) ($policy['extraordinary_weekly_reference_hours'] ?? 9);
            $out[] = [
                'id' => (string) $year,
                'anio' => $year,
                'etiqueta' => $year . ' · ' . $hours . ' h',
                'titulo' => $title,
                'horas_semanales' => $hours,
                'horas_adic_ref_semanal' => $extra,
                'delta_vs_base' => $hours - 48,
            ];
        }
        return $out;
    }

    /** @return array{ok:false,status:int,error:array{code:string,message:string}} */
    private static function failure(string $code, string $message, int $status): array
    {
        return [
            'ok' => false,
            'status' => $status,
            'error' => ['code' => $code, 'message' => $message],
        ];
    }
}
