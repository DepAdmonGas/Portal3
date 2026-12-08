<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Logger;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Capsule\Manager as Capsule;
use Throwable;

/** C01 read-only projection of persisted V2 journeys; never derives a result. */
final class ChecadorJourneySqlReadService
{
    public const MAX_RANGE_DAYS = 31;
    public const MAX_SCAN_ROWS = 5000;
    public const DEFAULT_PAGE_SIZE = 25;

    /** @var callable(int):bool */
    private $authorizeRead;
    /** @var callable(int,int,string,string):array */
    private $resolveMembership;
    /** @var callable():DateTimeImmutable */
    private $clock;

    /** @param callable(int):bool|null $authorizeRead @param callable(int,int,string,string):array|null $resolveMembership @param callable():DateTimeImmutable|null $clock */
    public function __construct(?callable $authorizeRead = null, ?callable $resolveMembership = null, ?callable $clock = null)
    {
        $this->authorizeRead = $authorizeRead ?? static function (int $workplaceId): bool {
            $scope = ChecadorAccessService::authorize($workplaceId);
            if (($scope['allowed'] ?? false) !== true) return false;
            foreach ($scope['workplaces'] ?? [] as $workplace) {
                if ((int) ($workplace['id'] ?? 0) === $workplaceId) return true;
            }
            return false;
        };
        $this->resolveMembership = $resolveMembership ?? static fn(int $workerId, int $workplaceId, string $effectiveAtUtc, string $recordedAsOfUtc): array =>
            (new WorkerWorkplaceAssignmentResolver())->resolveAssignments($workerId, $effectiveAtUtc, $recordedAsOfUtc);
        $this->clock = $clock ?? static fn(): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /** @return array{ok:bool,data?:array,error?:string} */
    public function read(int $workplaceId, string $startDate, string $endDate, ?int $workerId = null, int $page = 1, int $perPage = self::DEFAULT_PAGE_SIZE, string $workerSearch = ''): array
    {
        if ($workplaceId < 1 || $page < 1 || $page > 100000 || $perPage < 1 || $perPage > 100
            || ($workerId !== null && $workerId < 1)
            || (function_exists('mb_strlen') ? mb_strlen($workerSearch, 'UTF-8') : strlen($workerSearch)) > 120
            || !self::isCivilDate($startDate) || !self::isCivilDate($endDate)) {
            return self::failure('invalid_request');
        }
        $workerSearch = trim($workerSearch);
        $start = self::date($startDate);
        $end = self::date($endDate);
        if ($start === null || $end === null || $end < $start
            || (int) $start->diff($end)->format('%a') + 1 > self::MAX_RANGE_DAYS) {
            return self::failure('invalid_date_range');
        }
        if (!(($this->authorizeRead)($workplaceId))) return self::failure('permission_denied');

        try {
            $connection = Capsule::connection('default');
            return $connection->transaction(function () use ($connection, $workplaceId, $startDate, $endDate, $workerId, $page, $perPage, $workerSearch): array {
            $recordedAsOf = ($this->clock)()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
            $query = $connection->table('op_rh_v2_jornadas_programadas as j')
                ->leftJoin('op_rh_personal as p', 'p.id', '=', 'j.id_personal')
                ->leftJoin('op_rh_localidades as l', 'l.id', '=', 'j.id_estacion')
                ->where('j.id_estacion', $workplaceId)
                ->whereBetween('j.fecha_jornada_local', [$startDate, $endDate]);
            if ($workerId !== null) $query->where('j.id_personal', $workerId);
            $candidateRows = $query->orderBy('j.fecha_jornada_local')->orderBy('j.id_personal')->orderBy('j.id')
                ->limit(self::MAX_SCAN_ROWS + 1)
                ->get([
                    'j.id', 'j.id_personal', 'j.id_estacion', 'j.fecha_jornada_local',
                    'j.id_asignacion_origen', 'j.id_plantilla_origen', 'j.tipo_jornada',
                    'j.scheduled_start_utc', 'j.scheduled_end_utc', 'j.timezone_local',
                    'j.payload_segmentos_json', 'j.creado_at_utc', 'j.actualizado_at_utc',
                    'p.id as joined_worker_id', 'p.nombre_completo', 'p.no_colaborador', 'l.id as joined_workplace_id',
                ]);
            if ($candidateRows->count() > self::MAX_SCAN_ROWS) return self::failure('result_limit_exceeded');

            $verifiedRows = [];
            $excludedUnverified = 0;
            $assignmentCache = [];
            foreach ($candidateRows as $row) {
                $journeyId = (int) $row->id;
                $worker = (int) $row->id_personal;
                $workplace = (int) $row->id_estacion;
                $date = (string) $row->fecha_jornada_local;
                $timezone = trim((string) $row->timezone_local);
                if ($journeyId < 1 || $worker < 1 || $workplace !== $workplaceId
                    || (int) ($row->joined_worker_id ?? 0) !== $worker
                    || (int) ($row->joined_workplace_id ?? 0) !== $workplaceId) {
                    $excludedUnverified++;
                    continue;
                }
                $localDayStartUtc = self::localDayStartUtc($date, $timezone);
                if ($localDayStartUtc === null) {
                    $excludedUnverified++;
                    continue;
                }
                $membershipKey = $worker . '|' . $workplaceId . '|' . $localDayStartUtc;
                if (!array_key_exists($membershipKey, $assignmentCache)) {
                    $effectiveRfc3339 = str_replace(' ', 'T', $localDayStartUtc) . 'Z';
                    $recordedRfc3339 = str_replace(' ', 'T', $recordedAsOf) . 'Z';
                    $assignmentCache[$membershipKey] = ($this->resolveMembership)($worker, $workplaceId, $effectiveRfc3339, $recordedRfc3339);
                }
                $membership = $assignmentCache[$membershipKey];
                $matchesLocality = self::membershipConfirmsWorkplace($membership, $workplaceId);
                if (!$matchesLocality && $row->id_asignacion_origen !== null) {
                    $coverage = (new ChecadorDailyAttendanceSqlReadService())->readPersistedCoverageForDate(
                        $workplaceId, $date, [$workplaceId], $worker
                    );
                    $effective = $coverage['data']['by_worker'][$worker] ?? null;
                    $matchesLocality = ($coverage['ok'] ?? false) === true
                        && self::coverageConfirmsJourney($effective, $worker, $workplaceId, (int) $row->id_asignacion_origen);
                }
                if (!$matchesLocality) {
                    $excludedUnverified++;
                    continue;
                }
                if ($row->id_asignacion_origen !== null && !$this->sourceAssignmentMatches(
                    (int) $row->id_asignacion_origen,
                    $worker,
                    $workplaceId,
                    $date
                )) {
                    $excludedUnverified++;
                    continue;
                }
                $verifiedRows[] = [
                    'journey_id' => $journeyId,
                    'worker_id' => $worker,
                    'worker_name' => trim((string) ($row->nombre_completo ?? '')) ?: 'Nombre no disponible',
                    'workplace_id' => $workplaceId,
                    'work_date' => $date,
                    'row' => $row,
                ];
            }

            $workerOptionsById = [];
            foreach ($verifiedRows as $item) {
                $workerOptionsById[$item['worker_id']] = [
                    'worker_id' => $item['worker_id'], 'full_name' => $item['worker_name'],
                    'employee_number' => $item['row']->no_colaborador === null ? null : trim((string) $item['row']->no_colaborador),
                ];
            }
            $workerOptions = array_values($workerOptionsById);
            usort($workerOptions, static fn(array $left, array $right): int =>
                strcasecmp($left['full_name'], $right['full_name']) ?: ($left['worker_id'] <=> $right['worker_id'])
            );

            if ($workerSearch !== '') {
                $needle = function_exists('mb_strtolower') ? mb_strtolower($workerSearch, 'UTF-8') : strtolower($workerSearch);
                $verifiedRows = array_values(array_filter($verifiedRows, static function (array $item) use ($needle): bool {
                    $haystack = $item['worker_name'] . ' ' . (string) ($item['row']->no_colaborador ?? '');
                    $haystack = function_exists('mb_strtolower') ? mb_strtolower($haystack, 'UTF-8') : strtolower($haystack);
                    return str_contains($haystack, $needle);
                }));
            }

            $total = count($verifiedRows);
            $pages = max(1, (int) ceil($total / $perPage));
            if ($total > 0 && $page > $pages) return self::failure('page_out_of_range');
            $offset = ($page - 1) * $perPage;
            $pageRows = array_slice($verifiedRows, $offset, $perPage);
            $journeyIds = array_column($pageRows, 'journey_id');
            $details = $journeyIds === [] ? [] : $this->readDetails($journeyIds, $pageRows, $workplaceId);
            if ($details === null) return self::failure('persisted_data_inconsistent');

            $journeys = [];
            foreach ($pageRows as $item) {
                $journey = $this->projectJourney($item, $details[$item['journey_id']] ?? null);
                if ($journey === null) return self::failure('persisted_data_inconsistent');
                $journeys[$item['journey_id']] = $journey;
            }
            $this->attachAutomaticLateness($journeys, $pageRows);
            return ['ok' => true, 'data' => [
                'journeys' => $journeys,
                'worker_options' => $workerOptions,
                'pagination' => ['page' => $page, 'per_page' => $perPage, 'total_records' => $total, 'total_pages' => $pages],
                'excluded_unverified_count' => $excludedUnverified,
                'recorded_as_of_utc' => $recordedAsOf,
            ]];
            }, 1);
        } catch (Throwable $exception) {
            $sqlState = (string) $exception->getCode();
            if (in_array($sqlState, ['42S02', '42S22'], true)) return self::failure('schema_unavailable');
            return self::failure('sql_unavailable');
        }
    }

    /** Attach only the API's current M11 result, preserving old schemas and real SQL errors. */
    private function attachAutomaticLateness(array &$journeys, array $pageRows): void
    {
        if ($journeys === []) return;
        $connection = Capsule::connection('default');
        $requiredLatenessColumns = [
            'id', 'id_jornada_programada', 'id_calculo_jornada', 'revision_numero',
            'estado_retardo_automatico', 'id_politica_m11', 'tolerancia_retardo_segundos',
            'id_calculo_segmento_entrada', 'id_marcacion_entrada',
        ];
        if (!$connection->getSchemaBuilder()->hasColumns('op_rh_v2_evaluaciones_administrativas', $requiredLatenessColumns)) {
            Logger::warning('Checador M11 read unavailable: additive lateness schema is not installed.', [
                'service' => 'ChecadorJourneySqlReadService', 'reason' => 'lateness_schema_unavailable',
            ]);
            foreach ($journeys as &$journey) $journey['automatic_lateness'] = ['availability' => 'schema_unavailable'];
            unset($journey);
            return;
        }
        $temporaryAttendanceColumns = ['estado_entrada_temporal', 'umbral_posible_falta_segundos'];
        $temporaryAttendanceAvailable = $connection->getSchemaBuilder()->hasColumns(
            'op_rh_v2_evaluaciones_administrativas', $temporaryAttendanceColumns
        );
        $temporaryStateSelect = $temporaryAttendanceAvailable ? 'e.estado_entrada_temporal' : 'NULL';
        $temporaryThresholdSelect = $temporaryAttendanceAvailable ? 'e.umbral_posible_falta_segundos' : 'NULL';

        $justificationSchemas = [
            'op_rh_v2_evaluaciones_incidencias' => ['id_evaluacion_administrativa', 'id_incidencia_aplicacion'],
            'op_rh_v2_incidencias_aplicaciones' => ['id', 'id_incidencia_revision', 'id_jornada_programada', 'fecha_jornada_local', 'estado_aplicacion'],
            'op_rh_v2_incidencias_revisiones' => ['id', 'id_incidencia_maestro', 'revision_numero', 'estado_revision', 'aprobado_por_usuario_id'],
            'op_rh_v2_incidencias_maestro' => ['id', 'id_personal', 'id_estacion', 'tipo_incidencia', 'alcance_incidencia', 'fecha_inicio_local', 'fecha_fin_local', 'estado_actual', 'revision_actual'],
            'op_rh_v2_evaluaciones_ajustes' => ['id_evaluacion_administrativa', 'id_ajuste_administrativo'],
            'op_rh_v2_ajustes_administrativos' => ['id', 'uuid_ajuste_logico', 'revision_numero', 'estado_ajuste', 'id_jornada_programada', 'id_calculo_jornada', 'tipo_ajuste', 'aprobado_por_usuario_id'],
        ];
        $justificationAvailable = true;
        foreach ($justificationSchemas as $table => $columns) {
            if (!$connection->getSchemaBuilder()->hasColumns($table, $columns)) {
                $justificationAvailable = false;
                break;
            }
        }
        $m06JustificationAvailable = $justificationAvailable
            && $connection->getSchemaBuilder()->hasColumn('op_rh_v2_incidencias_revisiones', 'id_politica_m11')
            && $connection->getSchemaBuilder()->hasColumn('op_rh_v2_incidencias_maestro', 'id_localidad')
            && $connection->getSchemaBuilder()->hasColumns('op_rh_localidades', ['id', 'numlista'])
            && $connection->getSchemaBuilder()->hasColumns('tb_estaciones', ['id', 'numlista', 'estatus']);
        $earlyDepartureAvailable = $justificationAvailable
            && $connection->getSchemaBuilder()->hasColumns('op_rh_v2_calculos_segmentos', [
                'id_calculo_jornada', 'delta_salida_segundos',
            ]);

        $ids = array_values(array_map('intval', array_keys($journeys)));
        if ($ids === []) return;
        $justificationExpression = $justificationAvailable
            ? "CASE WHEN e.estado_retardo_automatico='RETARDO' AND e.estado_evaluacion='NORMAL_COMPLETED'\n"
                . " AND p.estado_pareo='EXACT_PAIR' AND c.estado_calculo='CALCULATED'\n"
                . " AND pol.id=e.id_politica_m11 AND m.id=e.id_marcacion_entrada\n"
                . " AND seg.id=e.id_calculo_segmento_entrada AND (\n"
                . " EXISTS (SELECT 1 FROM op_rh_v2_evaluaciones_incidencias ei\n"
                . " JOIN op_rh_v2_incidencias_aplicaciones ia ON ia.id=ei.id_incidencia_aplicacion\n"
                . " JOIN op_rh_v2_incidencias_revisiones ir ON ir.id=ia.id_incidencia_revision\n"
                . " JOIN op_rh_v2_incidencias_maestro im ON im.id=ir.id_incidencia_maestro\n"
                . " WHERE ei.id_evaluacion_administrativa=e.id AND ia.id_jornada_programada=j.id\n"
                . " AND ia.fecha_jornada_local=j.fecha_jornada_local AND ia.estado_aplicacion='APPLIED'\n"
                . " AND im.id_personal=j.id_personal AND im.tipo_incidencia='AUTHORIZED_LATENESS'\n"
                . " AND im.estado_actual='ACTIVE' AND im.revision_actual=ir.revision_numero\n"
                . " AND ir.estado_revision='ACTIVE' AND ir.aprobado_por_usuario_id IS NOT NULL\n"
                . " AND im.fecha_inicio_local<=j.fecha_jornada_local AND im.fecha_fin_local>=j.fecha_jornada_local\n"
                . " AND ((im.alcance_incidencia='WORKER' AND im.id_estacion IS NULL)\n"
                . " OR (im.alcance_incidencia='WORKPLACE' AND im.id_estacion=j.id_estacion)))\n"
                . " OR EXISTS (SELECT 1 FROM op_rh_v2_evaluaciones_ajustes ea\n"
                . " JOIN op_rh_v2_ajustes_administrativos aj ON aj.id=ea.id_ajuste_administrativo\n"
                . " WHERE ea.id_evaluacion_administrativa=e.id AND aj.id_jornada_programada=j.id\n"
                . " AND aj.id_calculo_jornada=c.id AND aj.tipo_ajuste='JUSTIFY_LATENESS'\n"
                . " AND aj.estado_ajuste='ACTIVE' AND aj.aprobado_por_usuario_id IS NOT NULL\n"
                . " AND aj.revision_numero=(SELECT MAX(aj2.revision_numero) FROM op_rh_v2_ajustes_administrativos aj2\n"
                . " WHERE aj2.uuid_ajuste_logico=aj.uuid_ajuste_logico))) THEN 1 ELSE 0 END"
            : 'NULL';
        $m06JustificationExpression = $m06JustificationAvailable
            ? "CASE WHEN ((e.estado_evaluacion='NORMAL_COMPLETED' AND e.estado_retardo_automatico='RETARDO')\n"
                . " OR (e.estado_evaluacion='AUTHORIZED_LATENESS_APPLIED' AND e.estado_retardo_automatico IN ('RETARDO','PROVISIONAL')))\n"
                . " AND pol.id=e.id_politica_m11 AND m.id=e.id_marcacion_entrada AND seg.id=e.id_calculo_segmento_entrada\n"
                . " AND EXISTS (SELECT 1 FROM op_rh_v2_evaluaciones_incidencias ei\n"
                . " JOIN op_rh_v2_incidencias_aplicaciones ia ON ia.id=ei.id_incidencia_aplicacion\n"
                . " JOIN op_rh_v2_incidencias_revisiones ir ON ir.id=ia.id_incidencia_revision\n"
                . " JOIN op_rh_v2_incidencias_maestro im ON im.id=ir.id_incidencia_maestro\n"
                . " WHERE ei.id_evaluacion_administrativa=e.id AND ia.id_jornada_programada=j.id\n"
                . " AND ia.fecha_jornada_local=j.fecha_jornada_local AND ia.estado_aplicacion='APPLIED'\n"
                . " AND im.id_personal=j.id_personal AND im.tipo_incidencia='AUTHORIZED_LATENESS'\n"
                . " AND ir.id_politica_m11=e.id_politica_m11\n"
                . " AND im.estado_actual='ACTIVE' AND im.revision_actual=ir.revision_numero\n"
                . " AND ir.estado_revision='ACTIVE'\n"
                . " AND im.fecha_inicio_local<=j.fecha_jornada_local AND im.fecha_fin_local>=j.fecha_jornada_local\n"
                . " AND im.id_localidad=j.id_estacion\n"
                . " AND ((im.alcance_incidencia='WORKER' AND im.id_estacion IS NULL)\n"
                . " OR (im.alcance_incidencia='WORKPLACE' AND EXISTS (SELECT 1 FROM tb_estaciones station\n"
                . " JOIN op_rh_localidades locality ON locality.numlista=station.numlista\n"
                . " WHERE station.id=im.id_estacion AND station.estatus=0\n"
                . " AND locality.id=im.id_localidad AND station.numlista>0\n"
                . " AND (SELECT COUNT(*) FROM tb_estaciones station_check WHERE station_check.numlista=station.numlista)=1\n"
                . " AND (SELECT COUNT(*) FROM op_rh_localidades locality_check WHERE locality_check.numlista=locality.numlista)=1))))\n"
                . " THEN 1 ELSE 0 END"
            : 'NULL';
        $earlyDepartureExpression = $earlyDepartureAvailable
            ? "CASE WHEN p.estado_pareo='EXACT_PAIR' AND c.estado_calculo='CALCULATED'\n"
                . " AND e.estado_evaluacion='NORMAL_COMPLETED'\n"
                . " AND EXISTS (SELECT 1 FROM op_rh_v2_calculos_segmentos exit_seg\n"
                . " WHERE exit_seg.id_calculo_jornada=c.id AND exit_seg.delta_salida_segundos<0)\n"
                . " AND EXISTS (SELECT 1 FROM op_rh_v2_evaluaciones_incidencias ei\n"
                . " JOIN op_rh_v2_incidencias_aplicaciones ia ON ia.id=ei.id_incidencia_aplicacion\n"
                . " JOIN op_rh_v2_incidencias_revisiones ir ON ir.id=ia.id_incidencia_revision\n"
                . " JOIN op_rh_v2_incidencias_maestro im ON im.id=ir.id_incidencia_maestro\n"
                . " WHERE ei.id_evaluacion_administrativa=e.id AND ia.id_jornada_programada=j.id\n"
                . " AND ia.fecha_jornada_local=j.fecha_jornada_local AND ia.estado_aplicacion='APPLIED'\n"
                . " AND im.id_personal=j.id_personal AND im.tipo_incidencia='AUTHORIZED_EARLY_DEPARTURE'\n"
                . " AND im.estado_actual='ACTIVE' AND im.revision_actual=ir.revision_numero\n"
                . " AND ir.estado_revision='ACTIVE' AND ir.aprobado_por_usuario_id IS NOT NULL\n"
                . " AND im.fecha_inicio_local<=j.fecha_jornada_local AND im.fecha_fin_local>=j.fecha_jornada_local\n"
                . " AND ((im.alcance_incidencia='WORKER' AND im.id_estacion IS NULL)\n"
                . " OR (im.alcance_incidencia='WORKPLACE' AND im.id_estacion=j.id_estacion)))\n"
                . " THEN 1 ELSE 0 END"
            : 'NULL';
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $sql = "SELECT j.id AS journey_id,j.id_personal,j.id_estacion,j.fecha_jornada_local,j.scheduled_start_utc,j.timezone_local,\n"
            . " p.id AS pairing_id,p.revision_numero AS pairing_revision,p.estado_pareo,p.estado_completitud_l2,\n"
            . " c.id AS calculation_id,c.revision_numero AS calculation_revision,c.estado_calculo,c.segundos_trabajados_totales,\n"
            . " e.id AS evaluation_id,e.revision_numero AS evaluation_revision,e.estado_evaluacion,e.estado_revision_humana,\n"
            . " {$temporaryStateSelect} AS estado_entrada_temporal,{$temporaryThresholdSelect} AS umbral_posible_falta_segundos,\n"
            . " e.estado_retardo_automatico,e.id_politica_m11,e.tolerancia_retardo_segundos,e.id_marcacion_entrada,\n"
            . " pol.policy_version,pol.effective_from_local_date,m.event_uuid,m.ocurrido_at_utc AS entry_occurred_at_utc,\n"
            . " seg.id AS calculation_segment_id,seg.delta_llegada_segundos,{$justificationExpression} AS authorized_justification,\n"
            . " {$m06JustificationExpression} AS authorized_m06_lateness,\n"
            . " {$earlyDepartureExpression} AS authorized_early_departure,\n"
            . " CASE WHEN e.estado_retardo_automatico='PROVISIONAL' AND e.id_politica_m11 IS NOT NULL\n"
            . " AND e.id_marcacion_entrada IS NOT NULL AND e.tolerancia_retardo_segundos IS NOT NULL\n"
            . " AND seg.delta_llegada_segundos IS NOT NULL AND seg.delta_llegada_segundos>e.tolerancia_retardo_segundos THEN 'POSIBLE_RETARDO'\n"
            . " WHEN e.estado_retardo_automatico='PROVISIONAL' AND e.id_politica_m11 IS NOT NULL\n"
            . " AND e.id_marcacion_entrada IS NOT NULL AND e.tolerancia_retardo_segundos IS NOT NULL\n"
            . " AND seg.delta_llegada_segundos IS NOT NULL AND seg.delta_llegada_segundos<=e.tolerancia_retardo_segundos THEN 'SIN_POSIBLE_RETARDO'\n"
            . " ELSE NULL END AS indicacion_retardo_provisional\n"
            . " FROM op_rh_v2_jornadas_programadas j\n"
            . " JOIN op_rh_v2_pareos_jornada p ON p.id_jornada_programada=j.id AND p.revision_numero=(\n"
            . " SELECT MAX(p2.revision_numero) FROM op_rh_v2_pareos_jornada p2 WHERE p2.id_jornada_programada=j.id)\n"
            . " JOIN op_rh_v2_calculos_jornada c ON c.id_pareo_jornada=p.id AND c.revision_numero=(\n"
            . " SELECT MAX(c2.revision_numero) FROM op_rh_v2_calculos_jornada c2 WHERE c2.id_pareo_jornada=p.id)\n"
            . " LEFT JOIN op_rh_v2_evaluaciones_administrativas e ON e.id=(SELECT e2.id\n"
            . " FROM op_rh_v2_evaluaciones_administrativas e2 WHERE e2.id_jornada_programada=j.id\n"
            . " ORDER BY e2.revision_numero DESC,e2.id DESC LIMIT 1)\n"
            . " AND e.id_jornada_programada=j.id AND e.id_calculo_jornada=c.id\n"
            . " LEFT JOIN op_rh_v2_attendance_policy_versions pol ON pol.id=e.id_politica_m11\n"
            . " LEFT JOIN op_rh_v2_calculos_segmentos seg ON seg.id=e.id_calculo_segmento_entrada AND seg.id_calculo_jornada=c.id\n"
            . " LEFT JOIN op_rh_v2_marcaciones_crudas m ON m.id=e.id_marcacion_entrada\n"
            . " WHERE j.id IN ({$placeholders})";
        $rows = $connection->select($sql, $ids);
        $byId = [];
        foreach ($rows as $row) {
            $value = (array) $row;
            $id = (int) ($value['journey_id'] ?? 0);
            if ($id < 1 || isset($byId[$id])) {
                throw new \RuntimeException('Current M11 read returned duplicate or invalid journey identity.');
            }
            $byId[$id] = $value;
        }
        foreach ($journeys as $journeyId => &$journey) {
            $row = $byId[(int) $journeyId] ?? null;
            if ($row === null) {
                $journey['automatic_lateness'] = ['availability' => 'not_classified'];
                $journey['temporary_attendance'] = ['availability' => $temporaryAttendanceAvailable ? 'not_classified' : 'schema_unavailable', 'status' => null];
                continue;
            }
            $expectedCalculation = (int) ($journey['calculation']['id'] ?? 0);
            $expectedPairing = (int) ($journey['pairing']['id'] ?? 0);
            if ((int) ($row['id_personal'] ?? 0) !== (int) ($journey['worker_id'] ?? 0)
                || (int) ($row['id_estacion'] ?? 0) !== (int) ($journey['context']['id_estacion'] ?? 0)
                || (string) ($row['fecha_jornada_local'] ?? '') !== (string) ($journey['context']['fecha_local'] ?? '')
                || (int) ($row['calculation_id'] ?? 0) !== $expectedCalculation
                || (int) ($row['pairing_id'] ?? 0) !== $expectedPairing) {
                Logger::warning('Checador M11 read ignored a result that does not match the projected current J1/J2.', [
                    'service' => 'ChecadorJourneySqlReadService', 'reason' => 'lateness_revision_mismatch',
                ]);
                $journey['automatic_lateness'] = ['availability' => 'revision_mismatch'];
                $journey['temporary_attendance'] = ['availability' => 'revision_mismatch', 'status' => null];
                continue;
            }
            $status = strtoupper(trim((string) ($row['estado_retardo_automatico'] ?? '')));
            $indicator = strtoupper(trim((string) ($row['indicacion_retardo_provisional'] ?? '')));
            $journey['automatic_lateness'] = [
                'availability' => 'available',
                'status' => in_array($status, ['RETARDO','SIN_RETARDO','INDETERMINADO','PROVISIONAL'], true) ? $status : null,
                'provisional_indicator' => in_array($indicator, ['POSIBLE_RETARDO','SIN_POSIBLE_RETARDO'], true) ? $indicator : null,
                'tolerance_seconds' => $row['tolerancia_retardo_segundos'] === null ? null : (int) $row['tolerancia_retardo_segundos'],
                'delta_seconds' => $row['delta_llegada_segundos'] === null ? null : (int) $row['delta_llegada_segundos'],
                'scheduled_start_utc' => $row['scheduled_start_utc'] === null ? null : (string) $row['scheduled_start_utc'],
                'entry_occurred_at_utc' => $row['entry_occurred_at_utc'] === null ? null : (string) $row['entry_occurred_at_utc'],
                'timezone' => (string) ($row['timezone_local'] ?? ''),
                'policy_version' => $row['policy_version'] === null ? null : (string) $row['policy_version'],
                'policy_id' => $row['id_politica_m11'] === null ? null : (int) $row['id_politica_m11'],
                'policy_effective_from' => $row['effective_from_local_date'] === null ? null : (string) $row['effective_from_local_date'],
                'justified' => $justificationAvailable && (int) ($row['authorized_justification'] ?? 0) === 1,
                'justification_available' => $justificationAvailable,
                'm06_justified' => $m06JustificationAvailable ? (int) ($row['authorized_m06_lateness'] ?? 0) === 1 : null,
                'm06_justification_available' => $m06JustificationAvailable,
            ];
            $journey['authorized_early_departure'] = $earlyDepartureAvailable
                ? (int) ($row['authorized_early_departure'] ?? 0) === 1
                : null;
            $rawTemporaryStatus = strtoupper(trim((string) ($row['estado_entrada_temporal'] ?? '')));
            $temporaryStatus = in_array($rawTemporaryStatus, [
                'ENTRADA_PENDIENTE', 'ENTRADA_VENCIDA', 'POSIBLE_FALTA',
                'ENTRADA_RECONOCIDA', 'NO_APLICA', 'INDETERMINADO',
            ], true) ? $rawTemporaryStatus : null;
            $journey['temporary_attendance'] = [
                'availability' => !$temporaryAttendanceAvailable ? 'schema_unavailable'
                    : ($row['evaluation_id'] === null || $temporaryStatus === null ? 'not_classified' : 'available'),
                'status' => $temporaryStatus,
                'threshold_seconds' => $row['umbral_posible_falta_segundos'] === null
                    ? null : (int) $row['umbral_posible_falta_segundos'],
                'evaluation_id' => $row['evaluation_id'] === null ? null : (int) $row['evaluation_id'],
                'evaluation_revision' => $row['evaluation_revision'] === null ? null : (int) $row['evaluation_revision'],
                'evaluation_status' => (string) ($row['estado_evaluacion'] ?? ''),
                'human_review_status' => (string) ($row['estado_revision_humana'] ?? ''),
                'calculation_id' => (int) $row['calculation_id'],
                'pairing_id' => (int) $row['pairing_id'],
                'level2_status' => strtoupper(trim((string) ($row['estado_completitud_l2'] ?? ''))),
            ];
        }
        unset($journey);
    }

    /** @return array{status:string,revision:?array,reason:?string} */
    public static function selectCurrentPairing(array $revisions): array
    {
        $journeyId = null;
        $ids = [];
        $numbers = [];
        $latest = null;
        foreach ($revisions as $revision) {
            if (!is_array($revision)) return ['status' => 'invalid', 'revision' => null, 'reason' => 'invalid_revision_row'];
            $id = (int) ($revision['id'] ?? 0);
            $number = (int) ($revision['revision_numero'] ?? 0);
            $revisionJourneyId = (int) ($revision['id_jornada_programada'] ?? 0);
            if ($id < 1 || $number < 1 || $revisionJourneyId < 1 || isset($ids[$id]) || isset($numbers[$number])
                || ($journeyId !== null && $journeyId !== $revisionJourneyId)) {
                return ['status' => 'invalid', 'revision' => null, 'reason' => 'invalid_revision_identity'];
            }
            $journeyId = $revisionJourneyId;
            $ids[$id] = true;
            $numbers[$number] = true;
            if ($latest === null || $number > (int) $latest['revision_numero']) $latest = $revision;
        }
        if ($revisions === []) return ['status' => 'missing', 'revision' => null, 'reason' => null];
        // The canonical physical model selects by the maximum revision number.
        // superseded pointers are optional metadata and never define the head.
        return ['status' => 'ready', 'revision' => $latest, 'reason' => null];
    }

    /** @return array{status:string,revision:?array,reason:?string} */
    public static function selectCurrentCalculation(array $calculations, int $currentPairingId, int $journeyId): array
    {
        $matching = [];
        $calculationIds = [];
        $revisionNumbers = [];
        foreach ($calculations as $calculation) {
            if (!is_array($calculation)
                || (int) ($calculation['id'] ?? 0) < 1
                || (int) ($calculation['id_jornada_programada'] ?? 0) !== $journeyId
                || (int) ($calculation['id_pareo_jornada'] ?? 0) < 1
                || (int) ($calculation['revision_numero'] ?? 0) < 1) {
                return ['status' => 'invalid', 'revision' => null, 'reason' => 'invalid_calculation_identity'];
            }
            $calculationId = (int) $calculation['id'];
            if (isset($calculationIds[$calculationId])) {
                return ['status' => 'invalid', 'revision' => null, 'reason' => 'duplicate_calculation_id'];
            }
            $calculationIds[$calculationId] = true;
            $revisionNumber = (int) $calculation['revision_numero'];
            if (isset($revisionNumbers[$revisionNumber])) {
                return ['status' => 'invalid', 'revision' => null, 'reason' => 'duplicate_calculation_revision'];
            }
            $revisionNumbers[$revisionNumber] = true;
            if ((int) $calculation['id_pareo_jornada'] === $currentPairingId) $matching[] = $calculation;
        }
        if ($currentPairingId < 1 || $matching === []) return ['status' => 'missing', 'revision' => null, 'reason' => null];
        usort($matching, static fn(array $left, array $right): int => (int) $left['revision_numero'] <=> (int) $right['revision_numero']);
        for ($index = 1; $index < count($matching); $index++) {
            if ((int) $matching[$index - 1]['revision_numero'] === (int) $matching[$index]['revision_numero']) {
                return ['status' => 'invalid', 'revision' => null, 'reason' => 'duplicate_calculation_revision'];
            }
        }
        return ['status' => 'ready', 'revision' => $matching[array_key_last($matching)], 'reason' => null];
    }

    /** A historical assignment is usable only when exactly one workplace is resolved. */
    public static function coverageConfirmsJourney(mixed $coverage, int $workerId, int $workplaceId, int $assignmentId): bool
    {
        return $workerId > 0 && $workplaceId > 0 && $assignmentId > 0 && is_array($coverage)
            && ($coverage['status'] ?? '') === 'authorized'
            && (int) ($coverage['worker_id'] ?? 0) === $workerId
            && (int) ($coverage['effective_workplace_id'] ?? 0) === $workplaceId
            && (int) ($coverage['assignment_id'] ?? 0) === $assignmentId;
    }

    public static function membershipConfirmsWorkplace(mixed $membership, int $workplaceId): bool
    {
        if (!is_array($membership) || $workplaceId < 1 || ($membership['status'] ?? '') !== 'RESOLVED_SINGLE') return false;
        $assignments = $membership['assignments'] ?? null;
        return is_array($assignments) && count($assignments) === 1
            && is_array($assignments[0] ?? null)
            && (int) ($assignments[0]['workplace_id'] ?? 0) === $workplaceId;
    }

    /** @return array<string,mixed>|null */
    private function readDetails(array $journeyIds, array $pageRows, int $workplaceId): ?array
    {
        $connection = Capsule::connection('default');
        $pairings = $connection->table('op_rh_v2_pareos_jornada')->whereIn('id_jornada_programada', $journeyIds)
            ->orderBy('id_jornada_programada')->orderBy('revision_numero')->get([
                'id', 'id_jornada_programada', 'id_personal', 'id_estacion', 'fecha_jornada_local',
                'revision_numero', 'version_algoritmo', 'estado_completitud_l2', 'estado_pareo',
                'fingerprint_ejecucion', 'supercedido_por_id', 'creado_at_utc',
            ]);
        $pairingsByJourney = [];
        $pairingIds = [];
        $journeyByPairingId = [];
        foreach ($pairings as $row) {
            $journeyId = (int) $row->id_jornada_programada;
            $expected = self::pageIdentity($pageRows, $journeyId);
            if ($expected === null || (int) $row->id_personal !== $expected['worker_id']
                || (int) $row->id_estacion !== $workplaceId || (string) $row->fecha_jornada_local !== $expected['work_date']) return null;
            $mapped = (array) $row;
            $pairingsByJourney[$journeyId][] = $mapped;
            $pairingIds[(int) $row->id] = true;
            $journeyByPairingId[(int) $row->id] = $journeyId;
        }

        $calculations = $connection->table('op_rh_v2_calculos_jornada')->whereIn('id_jornada_programada', $journeyIds)
            ->orderBy('id_jornada_programada')->orderBy('revision_numero')->get([
                'id', 'id_jornada_programada', 'id_pareo_jornada', 'id_personal', 'id_estacion',
                'fecha_jornada_local', 'revision_numero', 'version_algoritmo_calculo', 'estado_calculo',
                'segundos_programados_totales', 'segundos_trabajados_totales',
                'segundos_candidatos_fuera_horario', 'fingerprint_ejecucion', 'creado_at_utc',
            ]);
        $calculationsByJourney = [];
        $calculationIds = [];
        $calculationPairingIds = [];
        foreach ($calculations as $row) {
            $journeyId = (int) $row->id_jornada_programada;
            $expected = self::pageIdentity($pageRows, $journeyId);
            if ($expected === null || (int) $row->id_personal !== $expected['worker_id']
                || (int) $row->id_estacion !== $workplaceId || (string) $row->fecha_jornada_local !== $expected['work_date']
                || !isset($pairingIds[(int) $row->id_pareo_jornada])) return null;
            $mapped = self::normalizeObject($row);
            $calculationsByJourney[$journeyId][] = $mapped;
            $calculationIds[(int) $row->id] = true;
            $calculationPairingIds[(int) $row->id] = (int) $row->id_pareo_jornada;
        }

        $pairingSegmentRows = $pairingIds === [] ? collect() : $connection->table('op_rh_v2_pareos_segmentos')
            ->whereIn('id_pareo_jornada', array_keys($pairingIds))->orderBy('id_pareo_jornada')->orderBy('ordinal_segmento')
            ->get(['id', 'id_pareo_jornada', 'ordinal_segmento', 'id_marcacion_entrada', 'id_marcacion_salida', 'estado_segmento', 'creado_at_utc']);
        $pairingSegmentsById = [];
        foreach ($pairingSegmentRows as $row) $pairingSegmentsById[(int) $row->id] = self::normalizeObject($row);

        $associationRows = $pairingIds === [] ? collect() : $connection->table('op_rh_v2_pareos_marcaciones_asociadas')
            ->whereIn('id_pareo_jornada', array_keys($pairingIds))->orderBy('id_pareo_jornada')->orderBy('id')->get([
                'id', 'id_pareo_jornada', 'id_pareo_segmento', 'id_marcacion_cruda', 'rol_marcacion', 'creado_at_utc',
            ]);
        $rawIds = [];
        foreach ($associationRows as $row) $rawIds[(int) $row->id_marcacion_cruda] = true;
        foreach ($pairingSegmentRows as $row) {
            foreach (['id_marcacion_entrada', 'id_marcacion_salida'] as $column) {
                if ($row->{$column} !== null) $rawIds[(int) $row->{$column}] = true;
            }
        }
        $rawRows = $rawIds === [] ? collect() : $connection->table('op_rh_v2_marcaciones_crudas')->whereIn('id', array_keys($rawIds))
            ->get(['id', 'event_uuid', 'id_dispositivo', 'id_estacion_resuelta', 'id_personal_resuelto', 'ocurrido_at_utc', 'recibido_at_utc', 'metodo_captura', 'processing_status']);
        $rawById = [];
        foreach ($rawRows as $row) $rawById[(int) $row->id] = self::normalizeObject($row);
        $localTimeByRawId = $this->resolveLocalTimesAtCapture($connection, $workplaceId, $rawById);

        $pairingSegments = [];
        foreach ($pairingSegmentRows as $row) {
            $segment = self::normalizeObject($row);
            $journeyId = $journeyByPairingId[(int) $row->id_pareo_jornada] ?? null;
            $expected = $journeyId === null ? null : self::pageIdentity($pageRows, $journeyId);
            if ($expected === null) return null;
            foreach (['id_marcacion_entrada' => 'entry_event_uuid', 'id_marcacion_salida' => 'exit_event_uuid'] as $column => $uuidColumn) {
                $eventId = $row->{$column} === null ? null : (int) $row->{$column};
                $raw = $eventId === null ? null : ($rawById[$eventId] ?? null);
                if ($eventId !== null && ($raw === null || (int) ($raw['id_personal_resuelto'] ?? 0) !== $expected['worker_id']
                    || (int) ($raw['id_estacion_resuelta'] ?? 0) !== $workplaceId)) return null;
                $segment[$uuidColumn] = $raw['event_uuid'] ?? null;
            }
            $pairingSegments[(int) $row->id_pareo_jornada][] = $segment;
        }
        $associationsByPairing = [];
        foreach ($associationRows as $row) {
            $segmentId = $row->id_pareo_segmento === null ? null : (int) $row->id_pareo_segmento;
            if ($segmentId !== null && (!isset($pairingSegmentsById[$segmentId])
                || (int) $pairingSegmentsById[$segmentId]['id_pareo_jornada'] !== (int) $row->id_pareo_jornada)) return null;
            if (!self::associationMatchesSegment((string) $row->rol_marcacion, (int) $row->id_marcacion_cruda,
                $segmentId === null ? null : $pairingSegmentsById[$segmentId])) return null;
            $raw = $rawById[(int) $row->id_marcacion_cruda] ?? null;
            $journeyId = $journeyByPairingId[(int) $row->id_pareo_jornada] ?? null;
            $expected = $journeyId === null ? null : self::pageIdentity($pageRows, $journeyId);
            if ($raw === null || $expected === null || (int) ($raw['id_personal_resuelto'] ?? 0) !== $expected['worker_id']
                || (int) ($raw['id_estacion_resuelta'] ?? 0) !== $workplaceId) return null;
            $associationsByPairing[(int) $row->id_pareo_jornada][] = [
                'id_pareo_segmento' => $segmentId,
                'rol_marcacion' => (string) $row->rol_marcacion,
                'event' => [
                    'event_uuid' => (string) ($raw['event_uuid'] ?? ''),
                    'ocurrido_at_utc' => $raw['ocurrido_at_utc'] ?? null,
                    'local_time' => $localTimeByRawId[(int) $row->id_marcacion_cruda] ?? null,
                    'recibido_at_utc' => $raw['recibido_at_utc'] ?? null,
                    'id_dispositivo' => $raw['id_dispositivo'] === null ? null : (int) $raw['id_dispositivo'],
                    'metodo_captura' => $raw['metodo_captura'] ?? null,
                    'processing_status' => $raw['processing_status'] ?? null,
                ],
            ];
        }

        $calculationSegments = $calculationIds === [] ? collect() : $connection->table('op_rh_v2_calculos_segmentos')
            ->whereIn('id_calculo_jornada', array_keys($calculationIds))->orderBy('id_calculo_jornada')->orderBy('ordinal_segmento')
            ->get(['id', 'id_calculo_jornada', 'id_pareo_segmento', 'ordinal_segmento', 'tipo_segmento', 'estado_segmento',
                'segundos_programados', 'segundos_trabajados', 'delta_llegada_segundos', 'delta_salida_segundos', 'segundos_candidatos_fuera_horario', 'creado_at_utc']);
        $calculationSegmentsById = [];
        foreach ($calculationSegments as $row) {
            if ($row->id_pareo_segmento !== null
                && (!isset($pairingSegmentsById[(int) $row->id_pareo_segmento])
                    || (int) $pairingSegmentsById[(int) $row->id_pareo_segmento]['id_pareo_jornada'] !== ($calculationPairingIds[(int) $row->id_calculo_jornada] ?? 0))) return null;
            $calculationSegmentsById[(int) $row->id_calculo_jornada][] = self::normalizeObject($row);
        }

        $result = [];
        foreach ($journeyIds as $journeyId) {
            $p1 = $pairingsByJourney[$journeyId] ?? [];
            $currentPairing = self::selectCurrentPairing($p1);
            if ($currentPairing['status'] === 'invalid') return null;
            $selectedP1 = $currentPairing['revision'];
            $p2 = $calculationsByJourney[$journeyId] ?? [];
            $currentCalculation = self::selectCurrentCalculation($p2, (int) ($selectedP1['id'] ?? 0), (int) $journeyId);
            if ($currentCalculation['status'] === 'invalid') return null;
            $selectedP2 = $currentCalculation['revision'];
            if ($selectedP1 !== null) {
                $selectedP1['segments'] = [];
                foreach ($pairingSegments[$selectedP1['id']] ?? [] as $segment) {
                    $selectedP1['segments'][] = [
                        'id' => (int) $segment['id'],
                        'ordinal' => (int) $segment['ordinal_segmento'],
                        'status' => (string) $segment['estado_segmento'],
                        'created_at_utc' => (string) $segment['creado_at_utc'],
                    ];
                }
                $selectedP1['associated_events'] = $associationsByPairing[(int) $selectedP1['id']] ?? [];
            }
            if ($selectedP2 !== null) $selectedP2['segments'] = $calculationSegmentsById[(int) $selectedP2['id']] ?? [];
            foreach ($p1 as &$revision) {
                $revision['segments'] = $pairingSegments[(int) $revision['id']] ?? [];
            }
            unset($revision);
            foreach ($p2 as &$revision) {
                $revision['segments'] = $calculationSegmentsById[(int) $revision['id']] ?? [];
            }
            unset($revision);
            $result[$journeyId] = [
                'pairing_status' => $currentPairing['status'],
                'pairing' => $selectedP1,
                'pairing_history' => $p1,
                'calculation' => $selectedP2,
                'calculation_history' => $p2,
            ];
        }
        return $result;
    }

    /** Resolve capture-time zones from the institutional, historically versioned locality table. */
    private function resolveLocalTimesAtCapture(object $connection, int $workplaceId, array $rawById): array
    {
        $timestamps = [];
        foreach ($rawById as $rawId => $raw) {
            $timestamp = trim((string) ($raw['ocurrido_at_utc'] ?? ''));
            if ($rawId > 0 && preg_match('/\A\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.\d+)?\z/', $timestamp) === 1) {
                $timestamps[$rawId] = str_replace('T', ' ', $timestamp);
            }
        }
        if ($workplaceId < 1 || $timestamps === []) return [];

        try {
            $zoneRows = $connection->table('op_rh_v2_localidades_zonas_horarias')
                ->where('id_localidad', $workplaceId)
                ->where('valido_desde', '<=', max($timestamps))
                ->where(static function ($query) use ($timestamps): void {
                    $query->whereNull('valido_hasta')->orWhere('valido_hasta', '>', min($timestamps));
                })
                ->orderBy('valido_desde')->get(['timezone_iana', 'valido_desde', 'valido_hasta']);
        } catch (Throwable) {
            // Local rendering is optional to the C01 result. Keep UTC available in technical detail.
            return [];
        }

        $localTimes = [];
        foreach ($timestamps as $rawId => $_timestamp) {
            $local = self::localTimeFromHistoricalVersions($rawById[$rawId] ?? [], $zoneRows->all());
            if ($local !== null) $localTimes[$rawId] = $local;
        }
        return $localTimes;
    }

    /** @param list<object|array<string,mixed>> $zoneVersions */
    private static function localTimeFromHistoricalVersions(array $rawEvent, array $zoneVersions): ?array
    {
        $timestamp = trim((string) ($rawEvent['ocurrido_at_utc'] ?? ''));
        if (preg_match('/\A\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.\d+)?\z/', $timestamp) !== 1) return null;
        $timestamp = str_replace('T', ' ', $timestamp);
        $applicable = [];
        foreach ($zoneVersions as $zoneVersion) {
            $value = is_array($zoneVersion) ? $zoneVersion : get_object_vars($zoneVersion);
            $from = trim((string) ($value['valido_desde'] ?? ''));
            $until = ($value['valido_hasta'] ?? null) === null ? null : trim((string) $value['valido_hasta']);
            if ($from !== '' && $from <= $timestamp && ($until === null || ($until !== '' && $until > $timestamp))) {
                $applicable[] = trim((string) ($value['timezone_iana'] ?? ''));
            }
        }
        if (count($applicable) !== 1 || !ChecadorOperationalPeriod::isIanaTimezone($applicable[0])) return null;
        return ChecadorAttendanceProjection::localTime(['ocurrido_at_utc' => $timestamp], $applicable[0]);
    }

    private function projectJourney(array $item, ?array $detail): ?array
    {
        if ($detail === null) return null;
        $row = $item['row'];
        $scheduleType = strtoupper((string) $row->tipo_jornada);
        $segmentsJson = $row->payload_segmentos_json === null ? null : (string) $row->payload_segmentos_json;
        $decodedSegments = $segmentsJson === null ? null : json_decode($segmentsJson, true);
        if ($segmentsJson !== null && json_last_error() !== JSON_ERROR_NONE) return null;
        if ($segmentsJson !== null && $decodedSegments !== null && !is_array($decodedSegments)) return null;
        $pairing = $detail['pairing'];
        $calculation = $detail['calculation'];
        if (is_array($calculation)) {
            foreach (['segundos_programados_totales', 'segundos_trabajados_totales', 'segundos_candidatos_fuera_horario'] as $secondsColumn) {
                if (($calculation[$secondsColumn] ?? null) !== null && is_numeric($calculation[$secondsColumn])) {
                    $calculation[$secondsColumn] = (int) $calculation[$secondsColumn];
                }
            }
        }
        $segmentOrdinalById = [];
        foreach ($pairing['segments'] ?? [] as $segment) {
            if (!is_array($segment)) continue;
            $segmentId = (int) ($segment['id'] ?? 0);
            $ordinal = (int) ($segment['ordinal'] ?? 0);
            if ($segmentId > 0 && $ordinal > 0) $segmentOrdinalById[$segmentId] = $ordinal;
        }
        $associatedEvents = [];
        foreach ($pairing['associated_events'] ?? [] as $association) {
            if (!is_array($association) || !is_array($association['event'] ?? null)) continue;
            $segmentId = (int) ($association['id_pareo_segmento'] ?? 0);
            $associatedEvent = [
                'pairing_role' => (string) ($association['rol_marcacion'] ?? ''),
                ...$association['event'],
            ];
            if ($segmentId > 0 && isset($segmentOrdinalById[$segmentId])) {
                $associatedEvent['segment_ordinal'] = $segmentOrdinalById[$segmentId];
            }
            $associatedEvents[] = $associatedEvent;
        }
        $persistedStatus = $calculation['estado_calculo'] ?? $pairing['estado_pareo'] ?? null;
        return [
            'id' => $item['journey_id'],
            'worker_id' => $item['worker_id'],
            'worker_name' => $item['worker_name'],
            'journey_status' => is_string($persistedStatus) ? $persistedStatus : 'RESULT_NOT_AVAILABLE',
            'pairing_current_status' => (string) ($detail['pairing_status'] ?? 'missing'),
            'p1_status' => $pairing['estado_pareo'] ?? null,
            'p2_status' => $calculation['estado_calculo'] ?? null,
            'evaluated' => $calculation !== null,
            'evaluated_raw_event_count' => null,
            'context' => [
                'id_personal' => $item['worker_id'], 'id_estacion' => $item['workplace_id'],
                'fecha_local' => $item['work_date'], 'timezone' => (string) $row->timezone_local,
            ],
            'schedule' => [
                'estado_jornada' => $scheduleType,
                'scheduled_start_utc' => $row->scheduled_start_utc === null ? null : (string) $row->scheduled_start_utc,
                'scheduled_end_utc' => $row->scheduled_end_utc === null ? null : (string) $row->scheduled_end_utc,
                'payload_segmentos_json' => $segmentsJson,
            ],
            'pairing' => $pairing,
            'calculation' => $calculation,
            'pairing_history' => $detail['pairing_history'],
            'calculation_history' => $detail['calculation_history'],
            'provenance' => [
                'journey_created_at_utc' => (string) $row->creado_at_utc,
                'journey_updated_at_utc' => (string) $row->actualizado_at_utc,
                'p1_revision' => $pairing['revision_numero'] ?? null,
                'p1_algorithm_version' => $pairing['version_algoritmo'] ?? null,
                'p1_created_at_utc' => $pairing['creado_at_utc'] ?? null,
                'l2_status_persisted' => $pairing['estado_completitud_l2'] ?? null,
                'p1_fingerprint' => $pairing['fingerprint_ejecucion'] ?? null,
                'p2_revision' => $calculation['revision_numero'] ?? null,
                'p2_algorithm_version' => $calculation['version_algoritmo_calculo'] ?? null,
                'p2_created_at_utc' => $calculation['creado_at_utc'] ?? null,
                'p2_fingerprint' => $calculation['fingerprint_ejecucion'] ?? null,
            ],
            'source_evidence' => [
                'level2_status' => $pairing['estado_completitud_l2'] ?? null,
                'level2_verification' => 'not_independently_verifiable',
            ],
            // Associations are a persisted P1 subset, not a complete evaluated-event snapshot.
            'persisted_pairing_events' => $associatedEvents,
            'persisted_pairing_subset' => true,
            'evaluated_raw_events' => null,
        ];
    }

    private function sourceAssignmentMatches(int $assignmentId, int $workerId, int $workplaceId, string $workDate): bool
    {
        $row = Capsule::connection('default')->table('op_rh_v2_turnos_asignaciones')
            ->where('id', $assignmentId)->first(['id_personal', 'id_estacion', 'valido_desde', 'valido_hasta']);
        return $row !== null && (int) $row->id_personal === $workerId && (int) $row->id_estacion === $workplaceId
            && (string) $row->valido_desde <= $workDate
            && ($row->valido_hasta === null || $workDate < (string) $row->valido_hasta);
    }

    /** ENTRY/EXIT may populate a slot only when its persisted segment references the same raw event. */
    public static function associationMatchesSegment(string $role, int $rawId, ?array $segment): bool
    {
        $role = strtoupper(trim($role));
        if (!in_array($role, ['ENTRY', 'EXIT'], true)) return true;
        $column = $role === 'ENTRY' ? 'id_marcacion_entrada' : 'id_marcacion_salida';
        return $rawId > 0 && $segment !== null && (int) ($segment[$column] ?? 0) === $rawId;
    }

    private static function localDayStartUtc(string $date, string $timezone): ?string
    {
        if (!ChecadorOperationalPeriod::isIanaTimezone($timezone) || !self::isCivilDate($date)) return null;
        try {
            $zone = new DateTimeZone($timezone);
            $wall = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $date . ' 00:00:00', new DateTimeZone('UTC'));
            if (!$wall) return null;
            $wallTimestamp = $wall->getTimestamp();
            $transitions = $zone->getTransitions($wallTimestamp - 172800, $wallTimestamp + 172800);
            $offsets = [];
            if (is_array($transitions)) foreach ($transitions as $transition) $offsets[(int) $transition['offset']] = true;
            else $offsets[$zone->getOffset($wall)] = true;
            $matches = [];
            foreach (array_keys($offsets) as $offset) {
                $candidate = (new DateTimeImmutable('@' . ($wallTimestamp - (int) $offset)))->setTimezone(new DateTimeZone('UTC'));
                if ($candidate->setTimezone($zone)->format('Y-m-d H:i:s') === $date . ' 00:00:00') $matches[$candidate->getTimestamp()] = true;
            }
            if (count($matches) !== 1) return null;
            $timestamp = (int) array_key_first($matches);
            return (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
        } catch (Throwable) {
            return null;
        }
    }

    private static function pageIdentity(array $pageRows, int $journeyId): ?array
    {
        foreach ($pageRows as $item) if ((int) $item['journey_id'] === $journeyId) return $item;
        return null;
    }

    private static function normalizeObject(object $row): array
    {
        $result = [];
        foreach (get_object_vars($row) as $key => $value) $result[$key] = $value;
        return $result;
    }

    private static function isCivilDate(string $value): bool
    {
        return self::date($value) !== null;
    }

    private static function date(string $value): ?DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        return $date !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
            && $date->format('Y-m-d') === $value ? $date : null;
    }

    private static function failure(string $error): array
    {
        return ['ok' => false, 'error' => $error];
    }
}
