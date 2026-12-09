<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Usuario;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Capsule\Manager as Capsule;
use Throwable;

/**
 * Strictly read-only SQL audit query service for Auditoría del Checador (AUD01.2).
 *
 * Architectural invariants enforced by construction:
 * - Zero database writes (no INSERT, UPDATE, DELETE, DDL, or migrations).
 * - Zero HTTP calls to API V2 (never invokes Guzzle, curl, or API JWT clients).
 * - Zero execution or recalculation of J1, J2, or M11 engines.
 * - Zero access to biometric templates, passwords, PIN hashes, session hashes,
 *   link tokens, HMAC keys (RAW_PUNCH_KEY_RING), or salary/payroll amounts.
 * - Explicit column lists, parameterized queries, bounded date windows/pagination,
 *   and server-enforced workplace/station scope on every query.
 */
final class ChecadorAuditSqlReadService
{
    public const DEFAULT_TIMEZONE = 'America/Mexico_City';
    public const MAX_DETAILED_SPAN_DAYS = 31;
    public const MAX_OVERVIEW_SPAN_DAYS = 93;
    public const MAX_PER_PAGE = 100;
    public const DEFAULT_PER_PAGE = 25;

    public const STATE_NO_FINDINGS = 'evaluated_no_findings';
    public const STATE_REVIEW_REQUIRED = 'review_required';
    public const STATE_INSUFFICIENT = 'insufficient_information';
    public const STATE_PENDING_VALIDATION = 'pending_validation';
    public const STATE_NOT_APPLICABLE = 'not_applicable';
    public const STATE_UNAVAILABLE = 'control_unavailable';

    /** @var array<string, string> */
    public const STATE_LABELS = [
        self::STATE_NO_FINDINGS => 'Control evaluado sin observaciones',
        self::STATE_REVIEW_REQUIRED => 'Requiere revisión',
        self::STATE_INSUFFICIENT => 'Información insuficiente',
        self::STATE_PENDING_VALIDATION => 'Pendiente de validación',
        self::STATE_NOT_APPLICABLE => 'No aplicable',
        self::STATE_UNAVAILABLE => 'Control no disponible',
    ];

    /** @var callable(int):?int */
    private $stationResolver;

    /** @var callable(int):bool */
    private $departmentChecker;

    /** @var callable():DateTimeImmutable */
    private $clock;

    /** @var callable(Usuario, int, int, string, string):array<string,mixed>|null */
    private $payrollComparisonReader;

    /** Nesting counter to prevent nested SET TRANSACTION READ ONLY on MariaDB/MySQL */
    private int $readOnlyTxDepth = 0;

    /**
     * @param callable(int):?int|null $stationResolver
     * @param callable(int):bool|null $departmentChecker
     * @param callable():DateTimeImmutable|null $clock
     * @param callable(Usuario, int, int, string, string):array<string,mixed>|null $payrollComparisonReader
     */
    public function __construct(
        ?callable $stationResolver = null,
        ?callable $departmentChecker = null,
        ?callable $clock = null,
        ?callable $payrollComparisonReader = null
    ) {
        $this->stationResolver = $stationResolver ?? static fn(int $localityId): ?int => ChecadorAccessService::resolveActiveStationIdForLocality($localityId);
        $this->departmentChecker = $departmentChecker ?? static fn(int $localityId): bool => ChecadorAccessService::isDepartmentLocality($localityId);
        $this->clock = $clock ?? static fn(): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $this->payrollComparisonReader = $payrollComparisonReader;
    }

    /**
     * Resolve authorized locality IDs and mapped active physical station IDs.
     *
     * @param array<int, array<string, mixed>> $authorizedWorkplaces
     * @return array{
     *   workplaces:list<array{id:int,nombre:string,station_id:?int,is_department:bool}>,
     *   locality_ids:list<int>,
     *   station_ids:list<int>,
     *   locality_names:array<int,string>,
     *   station_to_locality:array<int,int>,
     *   locality_to_station:array<int,?int>
     * }
     */
    public function resolveScope(array $authorizedWorkplaces, ?int $selectedLocalityId = null): array
    {
        $workplaces = [];
        $localityIds = [];
        $stationIds = [];
        $localityNames = [];
        $stationToLocality = [];
        $localityToStation = [];

        foreach ($authorizedWorkplaces as $wp) {
            $locId = (int) ($wp['id'] ?? 0);
            if ($locId < 1) {
                continue;
            }
            if ($selectedLocalityId !== null && $locId !== $selectedLocalityId) {
                continue;
            }
            $name = trim((string) ($wp['nombre'] ?? ('Estación ' . $locId)));
            $isDept = (bool) ($this->departmentChecker)($locId);
            $stationId = ($this->stationResolver)($locId);
            if ($stationId !== null && $stationId < 1) {
                $stationId = null;
            }

            $workplaces[] = [
                'id' => $locId,
                'nombre' => $name,
                'station_id' => $stationId,
                'is_department' => $isDept,
            ];
            $localityIds[] = $locId;
            $localityNames[$locId] = $name;
            $localityToStation[$locId] = $stationId;
            if ($stationId !== null) {
                $stationIds[] = $stationId;
                $stationToLocality[$stationId] = $locId;
            }
        }

        return [
            'workplaces' => $workplaces,
            'locality_ids' => array_values(array_unique($localityIds)),
            'station_ids' => array_values(array_unique($stationIds)),
            'locality_names' => $localityNames,
            'station_to_locality' => $stationToLocality,
            'locality_to_station' => $localityToStation,
        ];
    }

    /**
     * List active workers within authorized scope for filter dropdowns (minimal identity only).
     *
     * @param array<string, mixed> $scope
     * @return array<string, mixed>
     */
    public function readScopedWorkers(array $scope): array
    {
        $localityIds = $scope['locality_ids'] ?? [];
        $stationIds = $scope['station_ids'] ?? [];
        $stationToLocality = $scope['station_to_locality'] ?? [];
        $localityNames = $scope['locality_names'] ?? [];

        if ($localityIds === []) {
            return $this->envelope(['workers' => []]);
        }

        return $this->runReadOnlySnapshot(function () use ($localityIds, $stationIds, $stationToLocality, $localityNames): array {
            $c = Capsule::connection('default');
            $schema = Capsule::schema('default');
            if (!$schema->hasTable('op_rh_personal')) {
                return $this->unavailable('workers_source_unavailable', 'El padrón institucional no está disponible en este momento.');
            }

            $versionedByWorker = [];
            if ($schema->hasTable('op_rh_personal_localidad_version')) {
                $vRows = $c->table('op_rh_personal_localidad_version')
                    ->whereIn('workplace_id', $localityIds)
                    ->whereNull('valid_to_utc')
                    ->get(['worker_id', 'workplace_id']);
                foreach ($vRows as $vr) {
                    $versionedByWorker[(int) $vr->worker_id] = (int) $vr->workplace_id;
                }
            }

            $directIds = array_values(array_unique(array_merge($stationIds, $localityIds)));
            $query = $c->table('op_rh_personal')
                ->where('estado', 1)
                ->where(static function ($q) use ($directIds, $versionedByWorker): void {
                    if ($directIds !== []) {
                        $q->whereIn('id_estacion', $directIds);
                    }
                    if ($versionedByWorker !== []) {
                        $q->orWhereIn('id', array_keys($versionedByWorker));
                    }
                })
                ->orderBy('nombre_completo')
                ->limit(500);

            $rows = $query->get(['id', 'nombre_completo', 'no_colaborador', 'id_estacion']);
            $workers = [];
            foreach ($rows as $row) {
                $wid = (int) $row->id;
                $locId = $versionedByWorker[$wid] ?? ($stationToLocality[(int) ($row->id_estacion ?? 0)] ?? null);
                if ($locId === null && in_array((int) ($row->id_estacion ?? 0), $localityIds, true)) {
                    $locId = (int) $row->id_estacion;
                }
                if ($locId === null || !isset($localityNames[$locId])) {
                    continue;
                }
                $workers[] = [
                    'worker_id' => $wid,
                    'full_name' => trim((string) $row->nombre_completo) ?: 'Nombre no disponible',
                    'employee_number' => self::sanitizeEmployeeNumber($row->no_colaborador ?? null),
                    'workplace_id' => $locId,
                    'workplace_name' => $localityNames[$locId],
                ];
            }

            return $this->envelope(['workers' => $workers]);
        });
    }

    /**
     * Tab 1 — Resumen ejecutivo.
     *
     * @param array<string, mixed> $scope
     * @return array<string, mixed>
     */
    public function readExecutiveSummary(array $scope, string $dateFrom, string $dateTo, ?int $workerId = null): array
    {
        $localityIds = $scope['locality_ids'] ?? [];
        $stationIds = $scope['station_ids'] ?? [];
        [$utcFrom, $utcToExclusive] = self::utcWindowForCivilDates($dateFrom, $dateTo, self::DEFAULT_TIMEZONE);

        return $this->runReadOnlySnapshot(function () use ($scope, $localityIds, $stationIds, $dateFrom, $dateTo, $utcFrom, $utcToExclusive, $workerId): array {
            $c = Capsule::connection('default');
            $schema = Capsule::schema('default');
            $alerts = [];
            $sourcesAvailable = [];
            $sourcesUnavailable = [];

            // 1. Raw punches (reconciled canonical capture methods: BIOMETRIC + PIN/TEMPORARY_CODE + other known + unknown === total)
            $punchesTotal = null;
            $punchesBiometric = null;
            $punchesPin = null;
            $punchesOtherKnown = null;
            $punchesUnknownMethod = null;
            $punchesMethodsBreakdown = [];
            $punchesWithSeal = null;
            $punchesWithoutSeal = null;
            $lastPunchUtc = null;
            if ($schema->hasTable('op_rh_v2_marcaciones_crudas')) {
                $sourcesAvailable[] = 'op_rh_v2_marcaciones_crudas';
                if ($stationIds !== []) {
                    $q = $c->table('op_rh_v2_marcaciones_crudas')
                        ->whereIn('id_estacion_resuelta', $stationIds)
                        ->where('ocurrido_at_utc', '>=', $utcFrom)
                        ->where('ocurrido_at_utc', '<', $utcToExclusive);
                    if ($workerId !== null) {
                        $q->where('id_personal_resuelto', $workerId);
                    }
                    $agg = (clone $q)->selectRaw(
                        "COUNT(*) as total,
                         SUM(CASE WHEN UPPER(TRIM(COALESCE(metodo_captura, ''))) = 'BIOMETRIC' THEN 1 ELSE 0 END) as biometric_cnt,
                         SUM(CASE WHEN UPPER(TRIM(COALESCE(metodo_captura, ''))) IN ('PIN', 'TEMPORARY_CODE')
                                    OR UPPER(TRIM(COALESCE(metodo_captura, ''))) LIKE '%PIN%' THEN 1 ELSE 0 END) as pin_cnt,
                         SUM(CASE WHEN UPPER(TRIM(COALESCE(metodo_captura, ''))) IN ('CARD', 'NFC', 'MOBILE', 'WEB_TERMINAL', 'WEB_CAPTURE', 'PORTAL_TELEGRAM_VERIFIED') THEN 1 ELSE 0 END) as other_known_cnt,
                         SUM(CASE WHEN integrity_seal IS NOT NULL AND TRIM(integrity_seal) <> '' THEN 1 ELSE 0 END) as sealed_cnt,
                         SUM(CASE WHEN integrity_seal IS NULL OR TRIM(integrity_seal) = '' THEN 1 ELSE 0 END) as unsealed_cnt,
                         MAX(recibido_at_utc) as last_received_utc"
                    )->first();
                    $punchesTotal = (int) ($agg->total ?? 0);
                    $punchesBiometric = (int) ($agg->biometric_cnt ?? 0);
                    $punchesPin = (int) ($agg->pin_cnt ?? 0);
                    $punchesOtherKnown = (int) ($agg->other_known_cnt ?? 0);
                    $punchesUnknownMethod = max(0, $punchesTotal - $punchesBiometric - $punchesPin - $punchesOtherKnown);
                    $punchesWithSeal = (int) ($agg->sealed_cnt ?? 0);
                    $punchesWithoutSeal = (int) ($agg->unsealed_cnt ?? 0);
                    $lastPunchUtc = $agg->last_received_utc !== null ? (string) $agg->last_received_utc : null;

                    $mRows = (clone $q)
                        ->groupByRaw("UPPER(TRIM(COALESCE(metodo_captura, '')))")
                        ->selectRaw("UPPER(TRIM(COALESCE(metodo_captura, ''))) as method_code, COUNT(*) as cnt")
                        ->get();
                    foreach ($mRows as $mr) {
                        $code = (string) ($mr->method_code ?? '');
                        $punchesMethodsBreakdown[] = [
                            'code' => $code !== '' ? $code : 'UNKNOWN',
                            'label' => self::formatCaptureMethod($code),
                            'count' => (int) ($mr->cnt ?? 0),
                        ];
                    }
                } else {
                    $punchesTotal = 0;
                    $punchesBiometric = 0;
                    $punchesPin = 0;
                    $punchesOtherKnown = 0;
                    $punchesUnknownMethod = 0;
                    $punchesWithSeal = 0;
                    $punchesWithoutSeal = 0;
                }
            } else {
                $sourcesUnavailable[] = 'op_rh_v2_marcaciones_crudas';
            }

            // 2. Journeys (deduplicated canonical journey identity + effective revision per MAX(revision_numero))
            $journeysUnique = null;
            $journeysProcessed = null;
            $journeysCalculatedValid = null;
            $journeysDefinitive = null;
            $journeysPendingSync = null;
            $journeysIncomplete = null;
            $journeysProvisional = null;
            $journeysWithoutCalc = null;
            $journeysHistoricalRevisions = null;
            if ($schema->hasTable('op_rh_v2_jornadas_programadas') || $schema->hasTable('op_rh_v2_calculos_jornada')) {
                if ($schema->hasTable('op_rh_v2_jornadas_programadas')) {
                    $sourcesAvailable[] = 'op_rh_v2_jornadas_programadas';
                }
                if ($schema->hasTable('op_rh_v2_calculos_jornada')) {
                    $sourcesAvailable[] = 'op_rh_v2_calculos_jornada';
                }
                $effJourneys = $this->resolveEffectiveJourneys($c, $schema, $stationIds, $dateFrom, $dateTo, $workerId);
                $jStats = $effJourneys['stats'];
                $journeysUnique = $jStats['unique_journeys'];
                $journeysProcessed = $jStats['with_effective_calculation'];
                $journeysCalculatedValid = $jStats['calculated_valid'];
                $journeysDefinitive = $jStats['definitive'];
                $journeysPendingSync = $jStats['pending_sync'];
                $journeysIncomplete = $jStats['non_definitive_total'];
                $journeysProvisional = $jStats['provisional'];
                $journeysWithoutCalc = $jStats['without_calculation'];
                $journeysHistoricalRevisions = $jStats['historical_calculation_revisions'];
            } else {
                $sourcesUnavailable[] = 'op_rh_v2_calculos_jornada';
            }

            // 3. Delivery verification (Level 2) evaluations — consistent temporal overlap + deduplicated unique windows
            $level2Evaluations = null;
            $level2UniqueWindows = null;
            $level2TotalRevisions = null;
            $level2DeliveryIncomplete = 0;
            $level2DeliveryNullOrUnknown = 0;
            $level2CoverageIncomplete = 0;
            $level2CoverageNullOrUnknown = 0;
            $level2NonComplete = 0;
            if ($schema->hasTable('op_rh_v2_level2_window_evaluations')) {
                $sourcesAvailable[] = 'op_rh_v2_level2_window_evaluations';
                $l2Data = $this->resolveLevel2WindowEvaluations(
                    $c, $schema, $stationIds, $scope['station_to_locality'] ?? [], $scope['locality_names'] ?? [], $utcFrom, $utcToExclusive
                );
                $level2UniqueWindows = $l2Data['in_period_unique_count'];
                $level2TotalRevisions = $l2Data['in_period_total_revisions'];
                $level2Evaluations = $level2UniqueWindows;
                $level2DeliveryIncomplete = $l2Data['in_period_delivery_incomplete_count'];
                $level2DeliveryNullOrUnknown = $l2Data['in_period_delivery_null_or_unknown_count'];
                $level2CoverageIncomplete = $l2Data['in_period_coverage_incomplete_count'];
                $level2CoverageNullOrUnknown = $l2Data['in_period_coverage_null_or_unknown_count'];
                $level2NonComplete = $l2Data['in_period_window_non_verified_count'];
            } else {
                $sourcesUnavailable[] = 'op_rh_v2_level2_window_evaluations';
            }

            // 4. Pending M06 incidences
            $pendingIncidences = null;
            if ($schema->hasTable('op_rh_v2_incidencias_maestro')) {
                $sourcesAvailable[] = 'op_rh_v2_incidencias_maestro';
                if ($localityIds !== []) {
                    $iq = $c->table('op_rh_v2_incidencias_maestro')
                        ->whereIn('id_localidad', $localityIds)
                        ->whereIn('estado_actual', ['PENDING_APPROVAL', 'RESOLVED_PENDING_AUTHORIZATION', 'REVIEW_REQUIRED'])
                        ->where('fecha_inicio_local', '<=', $dateTo)
                        ->where('fecha_fin_local', '>=', $dateFrom);
                    if ($workerId !== null) {
                        $iq->where('id_personal', $workerId);
                    }
                    $pendingIncidences = (int) $iq->count();
                } else {
                    $pendingIncidences = 0;
                }
            } else {
                $sourcesUnavailable[] = 'op_rh_v2_incidencias_maestro';
            }

            // 5. Linked devices & last observed telemetry/communication
            $linkedDevices = null;
            $lastTelemetryUtc = null;
            $lastGlobalPunchUtc = null;
            if ($schema->hasTable('op_rh_v2_dispositivos')) {
                $sourcesAvailable[] = 'op_rh_v2_dispositivos';
                if ($stationIds !== []) {
                    $deviceIds = $c->table('op_rh_v2_dispositivos')
                        ->whereIn('id_estacion', $stationIds)
                        ->pluck('id')
                        ->map(static fn(mixed $v): int => (int) $v)
                        ->all();
                    $linkedDevices = count($deviceIds);
                    if ($deviceIds !== [] && $schema->hasTable('op_rh_v2_dispositivo_telemetria')) {
                        $sourcesAvailable[] = 'op_rh_v2_dispositivo_telemetria';
                        $lastTel = $c->table('op_rh_v2_dispositivo_telemetria')
                            ->whereIn('id_dispositivo', $deviceIds)
                            ->max('server_received_at_utc');
                        $lastTelemetryUtc = $lastTel !== null ? (string) $lastTel : null;
                    }
                    if ($schema->hasTable('op_rh_v2_marcaciones_crudas')) {
                        $lastGP = $c->table('op_rh_v2_marcaciones_crudas')
                            ->whereIn('id_estacion_resuelta', $stationIds)
                            ->max('recibido_at_utc');
                        $lastGlobalPunchUtc = $lastGP !== null ? (string) $lastGP : null;
                    }
                } else {
                    $linkedDevices = 0;
                }
            } else {
                $sourcesUnavailable[] = 'op_rh_v2_dispositivos';
            }

            $nowUtc = ($this->clock)();
            $lastCommUtc = self::latestUtc($lastTelemetryUtc, self::latestUtc($lastPunchUtc, $lastGlobalPunchUtc));
            $lastCommAgeDays = null;
            if ($lastCommUtc !== null) {
                $parsedLastComm = self::parseUtc($lastCommUtc);
                if ($parsedLastComm !== null) {
                    $lastCommAgeDays = intdiv(max(0, $nowUtc->getTimestamp() - $parsedLastComm->getTimestamp()), 86400);
                }
            }
            $lastCommInPeriod = $lastCommUtc !== null && strcmp($lastCommUtc, $utcFrom) >= 0 && strcmp($lastCommUtc, $utcToExclusive) < 0;
            $lastCommIsHistorical = $lastCommUtc !== null && (!$lastCommInPeriod || ($lastCommAgeDays !== null && $lastCommAgeDays >= 7));

            if ($lastCommUtc === null) {
                $lastCommState = self::STATE_INSUFFICIENT;
                $lastCommStateLabel = 'Sin telemetría ni actividad';
                $lastCommCategory = 'sin_telemetria';
            } elseif ($lastCommIsHistorical) {
                $lastCommState = self::STATE_PENDING_VALIDATION;
                $lastCommStateLabel = 'Información histórica · Umbral operativo no configurado';
                $lastCommCategory = 'informacion_historica';
            } else {
                $lastCommState = self::STATE_INSUFFICIENT;
                $lastCommStateLabel = 'Comunicación observada · Umbral operativo no configurado';
                $lastCommCategory = 'comunicacion_observada';
            }

            // Operational alerts strictly backed by real observed evidence (never false reassurance)
            if ($linkedDevices !== null && $linkedDevices > 0 && $lastCommUtc === null) {
                $alerts[] = [
                    'severity' => 'secondary',
                    'state' => self::STATE_INSUFFICIENT,
                    'state_label' => 'Sin telemetría',
                    'title' => 'Lectores vinculados sin telemetría ni marcaciones registradas',
                    'detail' => 'No existe telemetría ni recepción registrada para evaluar el estado actual de comunicación de los lectores vinculados.',
                    'source' => 'Telemetría y recepción de lectores',
                ];
            } elseif ($lastCommIsHistorical) {
                $alerts[] = [
                    'severity' => 'warning',
                    'state' => self::STATE_PENDING_VALIDATION,
                    'state_label' => 'Información histórica',
                    'title' => 'Última comunicación fuera del periodo actual (' . (self::humanAgeFromUtc($lastCommUtc, $nowUtc) ?? 'antigüedad no determinada') . ')',
                    'detail' => 'El último registro observado corresponde a evidencia histórica y no existe umbral operativo configurado; no se declara desconexión automática, pero el estado actual no es verificable.',
                    'source' => 'Telemetría y recepción de lectores',
                ];
            }
            if ($punchesWithoutSeal !== null && $punchesWithoutSeal > 0) {
                $alerts[] = [
                    'severity' => 'warning',
                    'state' => self::STATE_REVIEW_REQUIRED,
                    'state_label' => self::STATE_LABELS[self::STATE_REVIEW_REQUIRED],
                    'title' => 'Marcaciones sin sello de integridad almacenado en el periodo',
                    'detail' => $punchesWithoutSeal . ' de ' . $punchesTotal . ' marcación(es) consultada(s) no registran sello de integridad criptográfica almacenado.',
                    'source' => 'Registro de marcaciones originales',
                ];
            }
            if ($punchesWithSeal !== null && $punchesWithSeal > 0) {
                $alerts[] = [
                    'severity' => 'info',
                    'state' => self::STATE_PENDING_VALIDATION,
                    'state_label' => self::STATE_LABELS[self::STATE_PENDING_VALIDATION],
                    'title' => 'Verificación criptográfica pendiente de validación independiente',
                    'detail' => $punchesWithSeal . ' marcación(es) presentan sello almacenado; la validez criptográfica no se verifica desde Portal3.',
                    'source' => 'Verificación independiente',
                ];
            }
            if ($pendingIncidences !== null && $pendingIncidences > 0) {
                $alerts[] = [
                    'severity' => 'warning',
                    'state' => self::STATE_PENDING_VALIDATION,
                    'state_label' => self::STATE_LABELS[self::STATE_PENDING_VALIDATION],
                    'title' => 'Incidencias pendientes de autorización o revisión',
                    'detail' => $pendingIncidences . ' incidencia(s) en el periodo siguen pendientes de decisión administrativa.',
                    'source' => 'Gestión de incidencias',
                ];
            }
            if ($journeysIncomplete !== null && $journeysIncomplete > 0) {
                $alerts[] = [
                    'severity' => 'warning',
                    'state' => self::STATE_REVIEW_REQUIRED,
                    'state_label' => self::STATE_LABELS[self::STATE_REVIEW_REQUIRED],
                    'title' => 'Jornadas con cálculo incompleto o provisional',
                    'detail' => $journeysIncomplete . ' de ' . $journeysProcessed . ' jornada(s) procesada(s) presentan estado incompleto o provisional.',
                    'source' => 'Cálculos de jornada',
                ];
            }
            if ($punchesTotal !== null && $punchesTotal > 0 && $journeysProcessed === 0) {
                $alerts[] = [
                    'severity' => 'secondary',
                    'state' => self::STATE_INSUFFICIENT,
                    'state_label' => self::STATE_LABELS[self::STATE_INSUFFICIENT],
                    'title' => 'Marcaciones recibidas sin cálculos de jornada persistidos en el periodo',
                    'detail' => 'Se registraron ' . $punchesTotal . ' marcación(es) original(es), pero no existen cálculos de jornada persistidos en este periodo.',
                    'source' => 'Marcaciones y cálculos de jornada',
                ];
            }
            if ($level2DeliveryIncomplete > 0) {
                $alerts[] = [
                    'severity' => 'warning',
                    'state' => self::STATE_REVIEW_REQUIRED,
                    'state_label' => self::STATE_LABELS[self::STATE_REVIEW_REQUIRED],
                    'title' => 'Ventanas con completitud de entrega no verificada',
                    'detail' => $level2DeliveryIncomplete . ' de ' . $level2UniqueWindows . ' ventana(s) única(s) del periodo presentan completitud de entrega no verificada.',
                    'source' => 'Evaluaciones de verificación de entrega',
                ];
            } elseif ($level2CoverageIncomplete > 0 || $level2NonComplete > 0) {
                $alerts[] = [
                    'severity' => 'info',
                    'state' => self::STATE_PENDING_VALIDATION,
                    'state_label' => self::STATE_LABELS[self::STATE_PENDING_VALIDATION],
                    'title' => 'Ventanas con cobertura operativa parcial o estado no definitivo',
                    'detail' => $level2NonComplete . ' de ' . $level2UniqueWindows . ' ventana(s) única(s) presentan cobertura operativa incompleta o estado no determinado; la cobertura operativa incompleta no equivale automáticamente a pérdida de marcaciones.',
                    'source' => 'Evaluaciones de verificación de entrega',
                ];
            }

            $policyRef = ChecadorLaborPolicy::referenceForDate($dateFrom) ?? ChecadorLaborPolicy::referenceForDate($dateTo);
            $policyShort = $policyRef !== null
                ? ('Tope ' . $policyRef['year'] . ': ' . $policyRef['ordinary_weekly_max_hours'] . ' h/sem')
                : 'Sin regla versionada';

            $punchMethodParts = [];
            if ($punchesTotal !== null && $punchesTotal > 0) {
                $punchMethodParts[] = $punchesBiometric . ' biométricas';
                $punchMethodParts[] = $punchesPin . ' por PIN / código temporal';
                if ($punchesOtherKnown > 0) {
                    $punchMethodParts[] = $punchesOtherKnown . ' por otros métodos';
                }
                if ($punchesUnknownMethod > 0) {
                    $punchMethodParts[] = $punchesUnknownMethod . ' sin método reconocido';
                }
            }
            $punchMethodSubtitle = $punchesTotal === null
                ? 'Fuente no disponible'
                : ($punchesTotal === 0 ? 'Sin capturas registradas en el periodo' : implode(' · ', $punchMethodParts));

            // 6 Operative Status Components (§4) — strictly distinguishing unevaluated from healthy
            $operativeStatus = [
                [
                    'key' => 'punch_reception',
                    'label' => 'Recepción de marcaciones',
                    'state' => $punchesTotal === null
                        ? self::STATE_UNAVAILABLE
                        : ($punchesTotal > 0 ? self::STATE_NO_FINDINGS : self::STATE_INSUFFICIENT),
                    'state_label' => $punchesTotal === null
                        ? self::STATE_LABELS[self::STATE_UNAVAILABLE]
                        : ($punchesTotal > 0 ? 'Actividad recibida' : 'Sin marcaciones en el periodo'),
                    'summary' => $punchesTotal === null
                        ? 'Fuente de marcaciones no disponible.'
                        : ($punchesTotal > 0
                            ? $punchesTotal . ' marcación(es) recibida(s) (' . $punchMethodSubtitle . ').'
                            : 'No se recibieron marcaciones en el periodo seleccionado; la ausencia de marcaciones no equivale a falla.'),
                ],
                [
                    'key' => 'journey_processing',
                    'label' => 'Procesamiento de jornadas',
                    'state' => $journeysUnique === null
                        ? self::STATE_UNAVAILABLE
                        : ($journeysUnique === 0
                            ? self::STATE_INSUFFICIENT
                            : ($journeysIncomplete > 0 || $journeysPendingSync > 0 || $journeysWithoutCalc > 0
                                ? self::STATE_PENDING_VALIDATION
                                : self::STATE_NO_FINDINGS)),
                    'state_label' => $journeysUnique === null
                        ? self::STATE_LABELS[self::STATE_UNAVAILABLE]
                        : ($journeysUnique === 0
                            ? self::STATE_LABELS[self::STATE_INSUFFICIENT]
                            : ($journeysPendingSync > 0
                                ? 'Pendiente de sincronización'
                                : ($journeysIncomplete > 0 || $journeysWithoutCalc > 0
                                    ? self::STATE_LABELS[self::STATE_PENDING_VALIDATION]
                                    : self::STATE_LABELS[self::STATE_NO_FINDINGS]))),
                    'summary' => $journeysUnique === null
                        ? 'Fuente de jornadas no disponible.'
                        : ($journeysUnique === 0
                            ? 'Sin jornadas únicas persistidas en el periodo.'
                            : ($journeysUnique . ' jornada(s) única(s) · ' . $journeysCalculatedValid . ' calculada(s) · ' . $journeysPendingSync . ' pendiente(s) de sincronización · ' . $journeysIncomplete . ' no definitiva(s) (' . $journeysHistoricalRevisions . ' revisión(es) histórica(s) de cálculo).')),
                ],
                [
                    'key' => 'reader_communication',
                    'label' => 'Comunicación de lectores',
                    'state' => $lastCommState,
                    'state_label' => $lastCommStateLabel,
                    'summary' => $lastCommUtc !== null
                        ? ('Última actividad observada: ' . (self::formatUtcToLocalDisplay($lastCommUtc, self::DEFAULT_TIMEZONE) ?? '—') . ' (' . (self::humanAgeFromUtc($lastCommUtc, $nowUtc) ?? '—') . ').')
                        : 'Sin telemetría ni actividad reciente observable en los lectores del alcance.',
                ],
                [
                    'key' => 'delivery_continuity',
                    'label' => 'Continuidad de entrega',
                    'state' => $level2Evaluations === null
                        ? self::STATE_UNAVAILABLE
                        : ($level2Evaluations === 0
                            ? self::STATE_INSUFFICIENT
                            : ($level2DeliveryIncomplete > 0 ? self::STATE_REVIEW_REQUIRED : self::STATE_PENDING_VALIDATION)),
                    'state_label' => $level2Evaluations === null
                        ? self::STATE_LABELS[self::STATE_UNAVAILABLE]
                        : ($level2Evaluations === 0
                            ? 'Sin evaluaciones en el periodo'
                            : ($level2DeliveryIncomplete > 0 ? self::STATE_LABELS[self::STATE_REVIEW_REQUIRED] : ($level2CoverageIncomplete > 0 ? 'Entrega verificada · cobertura parcial' : 'Ventanas evaluadas'))),
                    'summary' => $level2Evaluations === null
                        ? 'Fuente de verificación de entrega no disponible.'
                        : ($level2Evaluations === 0
                            ? 'No existen evaluaciones de verificación de entrega correspondientes al periodo consultado.'
                            : ($level2UniqueWindows . ' ventana(s) única(s) en el periodo (' . $level2TotalRevisions . ' evaluación(es) registradas) · ' . $level2DeliveryIncomplete . ' con entrega incompleta · ' . $level2CoverageIncomplete . ' con cobertura operativa incompleta.')),
                ],
                [
                    'key' => 'cryptographic_integrity',
                    'label' => 'Integridad criptográfica',
                    'state' => $punchesWithoutSeal !== null && $punchesWithoutSeal > 0
                        ? self::STATE_REVIEW_REQUIRED
                        : self::STATE_PENDING_VALIDATION,
                    'state_label' => $punchesWithoutSeal !== null && $punchesWithoutSeal > 0
                        ? self::STATE_LABELS[self::STATE_REVIEW_REQUIRED]
                        : self::STATE_LABELS[self::STATE_PENDING_VALIDATION],
                    'summary' => $punchesTotal === null
                        ? 'Fuente de sellos no disponible.'
                        : ($punchesTotal === 0
                            ? 'Sin marcaciones en el periodo; verificador criptográfico independiente pendiente de despliegue.'
                            : ($punchesWithSeal . ' con sello almacenado, ' . $punchesWithoutSeal . ' sin sello · Verificación criptográfica pendiente.')),
                ],
                [
                    'key' => 'labor_supervision',
                    'label' => 'Supervisión laboral',
                    'state' => $journeysProcessed === null || $journeysProcessed === 0
                        ? self::STATE_INSUFFICIENT
                        : self::STATE_PENDING_VALIDATION,
                    'state_label' => $journeysProcessed === null || $journeysProcessed === 0
                        ? self::STATE_LABELS[self::STATE_INSUFFICIENT]
                        : 'Revisión operativa disponible',
                    'summary' => $policyShort . ' · ' . ($journeysProcessed === null || $journeysProcessed === 0
                        ? 'Sin jornadas calculadas para revisar topes diarios/semanales en el periodo.'
                        : 'Sujeto a revisión en pestaña Cumplimiento laboral (usando exclusivamente la revisión efectiva por jornada); sin jornada pactada individual estructurada.'),
                ],
            ];

            $unevaluatedControls = 0;
            foreach ($operativeStatus as $os) {
                if (in_array($os['state'], [self::STATE_INSUFFICIENT, self::STATE_PENDING_VALIDATION, self::STATE_UNAVAILABLE], true)) {
                    $unevaluatedControls++;
                }
            }

            $punchDetails = [
                ['label' => 'Registro biométrico', 'value' => $punchesBiometric !== null ? (string) $punchesBiometric : 'No disponible'],
                ['label' => 'PIN / Código temporal', 'value' => $punchesPin !== null ? (string) $punchesPin : 'No disponible'],
            ];
            if ($punchesOtherKnown !== null && $punchesOtherKnown > 0) {
                $punchDetails[] = ['label' => 'Otros métodos institucionales', 'value' => (string) $punchesOtherKnown];
            }
            if ($punchesUnknownMethod !== null && $punchesUnknownMethod > 0) {
                $punchDetails[] = ['label' => 'Métodos no reconocidos', 'value' => (string) $punchesUnknownMethod];
            }
            foreach ($punchesMethodsBreakdown as $mb) {
                if (!in_array($mb['code'], ['BIOMETRIC', 'PIN', 'TEMPORARY_CODE'], true)) {
                    $punchDetails[] = ['label' => $mb['label'] . ' (' . $mb['code'] . ')', 'value' => (string) $mb['count']];
                }
            }
            $punchDetails[] = ['label' => 'Alcance del filtro', 'value' => $workerId !== null ? 'Filtrado por colaborador seleccionado' : 'Alcance de estación/red autorizada'];
            $punchDetails[] = ['label' => 'Origen técnico', 'value' => 'op_rh_v2_marcaciones_crudas'];

            // 6 Executive Indicator Groups (§4) — zero SQL table names on main card; technical details expandable
            $executiveGroups = [
                [
                    'key' => 'linked_devices',
                    'label' => 'Lectores vinculados',
                    'value' => $linkedDevices,
                    'value_display' => $linkedDevices !== null ? (string) $linkedDevices : 'No disponible',
                    'state' => $linkedDevices === null ? self::STATE_UNAVAILABLE : $lastCommState,
                    'state_label' => $linkedDevices === null
                        ? self::STATE_LABELS[self::STATE_UNAVAILABLE]
                        : ($lastCommUtc !== null ? ($lastCommIsHistorical ? 'Información histórica' : 'Con actividad observada') : 'Sin telemetría'),
                    'subtitle' => $lastCommUtc !== null
                        ? ('Última actividad: ' . (self::humanAgeFromUtc($lastCommUtc, $nowUtc) ?? '—'))
                        : 'Sin comunicación registrada',
                    'applies_worker_filter' => false,
                    'details' => [
                        ['label' => 'Alcance del filtro', 'value' => 'Alcance de estación/red (no se filtra por colaborador)'],
                        ['label' => 'Última fecha/hora local', 'value' => $lastCommUtc !== null ? (self::formatUtcToLocalDisplay($lastCommUtc, self::DEFAULT_TIMEZONE) ?? '—') : 'No disponible'],
                        ['label' => 'Umbral operativo', 'value' => 'No configurado (no se declara desconexión automática)'],
                        ['label' => 'Origen técnico', 'value' => 'op_rh_v2_dispositivos · op_rh_v2_dispositivo_telemetria'],
                    ],
                ],
                [
                    'key' => 'punches_received',
                    'label' => 'Marcaciones recibidas',
                    'value' => $punchesTotal,
                    'value_display' => $punchesTotal !== null ? (string) $punchesTotal : 'No disponible',
                    'state' => $punchesTotal === null ? self::STATE_UNAVAILABLE : ($punchesTotal > 0 ? self::STATE_NO_FINDINGS : self::STATE_INSUFFICIENT),
                    'state_label' => $punchesTotal === null ? self::STATE_LABELS[self::STATE_UNAVAILABLE] : ($punchesTotal > 0 ? 'Dato observado' : 'Sin registros en periodo'),
                    'subtitle' => $punchMethodSubtitle,
                    'applies_worker_filter' => true,
                    'details' => $punchDetails,
                ],
                [
                    'key' => 'journeys_processed',
                    'label' => 'Jornadas procesadas',
                    'value' => $journeysUnique,
                    'value_display' => $journeysUnique !== null ? (string) $journeysUnique : 'No disponible',
                    'state' => $journeysUnique === null
                        ? self::STATE_UNAVAILABLE
                        : ($journeysUnique === 0
                            ? self::STATE_INSUFFICIENT
                            : ($journeysIncomplete > 0 || $journeysPendingSync > 0 || $journeysWithoutCalc > 0
                                ? self::STATE_PENDING_VALIDATION
                                : self::STATE_NO_FINDINGS)),
                    'state_label' => $journeysUnique === null
                        ? self::STATE_LABELS[self::STATE_UNAVAILABLE]
                        : ($journeysUnique === 0
                            ? 'Sin jornadas en periodo'
                            : ($journeysPendingSync > 0
                                ? 'Incluye pendientes de sincronización'
                                : ($journeysIncomplete > 0 ? self::STATE_LABELS[self::STATE_PENDING_VALIDATION] : 'Dato observado'))),
                    'subtitle' => $journeysUnique === null
                        ? 'Fuente no disponible'
                        : ($journeysUnique === 0
                            ? 'Sin jornadas únicas persistidas en el periodo'
                            : ($journeysCalculatedValid . ' calculada(s) · ' . $journeysPendingSync . ' pendiente(s) · ' . $journeysIncomplete . ' no definitiva(s)')),
                    'applies_worker_filter' => true,
                    'details' => [
                        ['label' => 'Jornadas únicas en el periodo', 'value' => $journeysUnique !== null ? (string) $journeysUnique : 'No disponible'],
                        ['label' => 'Jornadas con cálculo efectivo', 'value' => $journeysCalculatedValid !== null ? (string) $journeysCalculatedValid : 'No disponible'],
                        ['label' => 'Jornadas con resultado definitivo', 'value' => $journeysDefinitive !== null ? (string) $journeysDefinitive : 'No disponible'],
                        ['label' => 'Pendientes de sincronización', 'value' => $journeysPendingSync !== null ? (string) $journeysPendingSync : 'No disponible'],
                        ['label' => 'Incompletas / provisionales / no definitivas', 'value' => $journeysUnique === 0 ? 'No aplicable' : ($journeysIncomplete !== null ? (string) $journeysIncomplete : 'No disponible')],
                        ['label' => 'Sin cálculo persistido', 'value' => $journeysWithoutCalc !== null ? (string) $journeysWithoutCalc : 'No disponible'],
                        ['label' => 'Revisiones históricas de cálculo (auditoría)', 'value' => $journeysHistoricalRevisions !== null ? (string) $journeysHistoricalRevisions : 'No disponible'],
                        ['label' => 'Ventanas únicas de entrega en periodo (alcance estación)', 'value' => $level2UniqueWindows !== null ? ($level2UniqueWindows . ' (' . $level2TotalRevisions . ' evaluaciones)') : 'No disponible'],
                        ['label' => 'Alcance del filtro', 'value' => $workerId !== null ? 'Jornadas filtradas por colaborador · Entregas a nivel estación' : 'Alcance de estación/red autorizada'],
                        ['label' => 'Origen técnico', 'value' => 'op_rh_v2_jornadas_programadas · op_rh_v2_calculos_jornada (revisión efectiva)'],
                    ],
                ],
                [
                    'key' => 'pending_incidences',
                    'label' => 'Incidencias pendientes',
                    'value' => $pendingIncidences,
                    'value_display' => $pendingIncidences !== null ? (string) $pendingIncidences : 'No disponible',
                    'state' => $pendingIncidences === null
                        ? self::STATE_UNAVAILABLE
                        : ($pendingIncidences > 0 ? self::STATE_PENDING_VALIDATION : self::STATE_NOT_APPLICABLE),
                    'state_label' => $pendingIncidences === null
                        ? self::STATE_LABELS[self::STATE_UNAVAILABLE]
                        : ($pendingIncidences > 0 ? self::STATE_LABELS[self::STATE_PENDING_VALIDATION] : 'Sin pendientes en periodo'),
                    'subtitle' => $pendingIncidences !== null
                        ? ($pendingIncidences > 0 ? 'Requieren resolución administrativa' : 'Sin solicitudes pendientes en este rango')
                        : 'Fuente no disponible',
                    'applies_worker_filter' => true,
                    'details' => [
                        ['label' => 'Alcance', 'value' => $workerId !== null ? 'Incidencias del colaborador traslapadas con el periodo' : 'Incidencias traslapadas con el periodo consultado'],
                        ['label' => 'Origen técnico', 'value' => 'op_rh_v2_incidencias_maestro'],
                    ],
                ],
                [
                    'key' => 'integrity_controls',
                    'label' => 'Controles de integridad',
                    'value' => $punchesTotal === 0 ? null : $punchesWithSeal,
                    'value_display' => $punchesTotal === null
                        ? 'No disponible'
                        : ($punchesTotal === 0 ? 'Sin marcaciones en el periodo' : ($punchesWithSeal . ' / ' . $punchesTotal)),
                    'state' => $punchesTotal === null
                        ? self::STATE_UNAVAILABLE
                        : ($punchesWithoutSeal !== null && $punchesWithoutSeal > 0
                            ? self::STATE_REVIEW_REQUIRED
                            : self::STATE_PENDING_VALIDATION),
                    'state_label' => $punchesTotal === null
                        ? self::STATE_LABELS[self::STATE_UNAVAILABLE]
                        : ($punchesWithoutSeal !== null && $punchesWithoutSeal > 0
                            ? self::STATE_LABELS[self::STATE_REVIEW_REQUIRED]
                            : 'Verificación pendiente'),
                    'subtitle' => $punchesTotal === null
                        ? 'Fuente no disponible'
                        : ($punchesTotal === 0
                            ? 'Validación criptográfica pendiente (no acredita ausencia de alteraciones)'
                            : ('Con sello almacenado · ' . $punchesWithoutSeal . ' sin sello')),
                    'applies_worker_filter' => true,
                    'details' => [
                        ['label' => 'Marcaciones consultadas en periodo', 'value' => $punchesTotal !== null ? (string) $punchesTotal : 'No disponible'],
                        ['label' => 'Con sello de integridad almacenado', 'value' => $punchesWithSeal !== null ? (string) $punchesWithSeal : 'No disponible'],
                        ['label' => 'Sin sello almacenado', 'value' => $punchesWithoutSeal !== null ? (string) $punchesWithoutSeal : 'No disponible'],
                        ['label' => 'Validación criptográfica', 'value' => 'Pendiente de verificador independiente (presencia ≠ validez; ausencia de marcaciones no acredita ausencia de alteraciones)'],
                    ],
                ],
                [
                    'key' => 'labor_supervision',
                    'label' => 'Supervisión laboral',
                    'value' => $policyRef['ordinary_weekly_max_hours'] ?? null,
                    'value_display' => $policyShort,
                    'state' => $journeysProcessed === null || $journeysProcessed === 0
                        ? self::STATE_INSUFFICIENT
                        : self::STATE_PENDING_VALIDATION,
                    'state_label' => $journeysProcessed === null || $journeysProcessed === 0
                        ? self::STATE_LABELS[self::STATE_INSUFFICIENT]
                        : 'Revisión disponible',
                    'subtitle' => $journeysProcessed === null || $journeysProcessed === 0
                        ? 'Sin jornadas calculadas para evaluar topes'
                        : 'Consultar matriz detallada en Cumplimiento laboral',
                    'applies_worker_filter' => true,
                    'details' => [
                        ['label' => 'Referencia Art. 66 LFT', 'value' => $policyRef !== null ? ($policyRef['extraordinary_weekly_reference_hours'] . ' h/sem') : 'No disponible'],
                        ['label' => 'Jornada pactada individual', 'value' => 'No disponible de forma estructurada'],
                        ['label' => 'Nota jurídica', 'value' => 'No emite porcentaje ni certificación de cumplimiento legal'],
                    ],
                ],
            ];

            $scopeLabel = count($scope['workplaces']) === 1
                ? $scope['workplaces'][0]['nombre']
                : ('Red autorizada (' . count($scope['workplaces']) . ' localidades)');

            $filterScopeNote = $workerId !== null
                ? 'Filtro de colaborador aplicado a marcaciones, jornadas, incidencias y sellos; lectores vinculados, comunicación y continuidad de entrega corresponden al alcance de la estación o red.'
                : 'Consulta agregada sobre el alcance de estación/red autorizado.';

            return $this->envelope([
                'scope_label' => $scopeLabel,
                'period_label' => self::formatPeriodEsMx($dateFrom, $dateTo),
                'worker_filter_applied' => $workerId !== null,
                'filter_scope_note' => $filterScopeNote,
                'executive_groups' => $executiveGroups,
                'operative_status' => $operativeStatus,
                'punch_methods_reconciliation' => [
                    'total' => $punchesTotal,
                    'biometric' => $punchesBiometric,
                    'pin_or_temporary_code' => $punchesPin,
                    'other_known' => $punchesOtherKnown,
                    'unknown' => $punchesUnknownMethod,
                    'reconciles' => $punchesTotal === null ? null : (($punchesBiometric + $punchesPin + $punchesOtherKnown + $punchesUnknownMethod) === $punchesTotal),
                    'breakdown' => $punchesMethodsBreakdown,
                ],
                'journey_reconciliation' => [
                    'unique_journeys' => $journeysUnique,
                    'with_effective_calculation' => $journeysProcessed,
                    'calculated_valid' => $journeysCalculatedValid,
                    'definitive' => $journeysDefinitive,
                    'pending_sync' => $journeysPendingSync,
                    'non_definitive_total' => $journeysIncomplete,
                    'provisional' => $journeysProvisional,
                    'without_calculation' => $journeysWithoutCalc,
                    'historical_calculation_revisions' => $journeysHistoricalRevisions,
                ],
                'delivery_reconciliation' => [
                    'unique_windows_in_period' => $level2UniqueWindows,
                    'total_revisions_in_period' => $level2TotalRevisions,
                    'delivery_incomplete_count' => $level2DeliveryIncomplete,
                    'delivery_null_or_unknown_count' => $level2DeliveryNullOrUnknown,
                    'coverage_incomplete_count' => $level2CoverageIncomplete,
                    'coverage_null_or_unknown_count' => $level2CoverageNullOrUnknown,
                ],
                'kpis' => [
                    'punches_total' => self::kpi($punchesTotal, 'Marcaciones originales recibidas', 'op_rh_v2_marcaciones_crudas'),
                    'punches_biometric' => self::kpi($punchesBiometric, 'Capturas biométricas', 'op_rh_v2_marcaciones_crudas'),
                    'punches_pin' => self::kpi($punchesPin, 'Capturas mediante PIN / código temporal', 'op_rh_v2_marcaciones_crudas'),
                    'punches_other_methods' => self::kpi($punchesOtherKnown, 'Otros métodos institucionales', 'op_rh_v2_marcaciones_crudas'),
                    'punches_unknown_method' => self::kpi($punchesUnknownMethod, 'Métodos no reconocidos', 'op_rh_v2_marcaciones_crudas'),
                    'journeys_processed' => self::kpi($journeysProcessed, 'Jornadas con cálculo efectivo', 'op_rh_v2_calculos_jornada'),
                    'journeys_unique' => self::kpi($journeysUnique, 'Jornadas únicas del periodo', 'op_rh_v2_jornadas_programadas'),
                    'journeys_incomplete' => self::kpi($journeysIncomplete, 'Jornadas incompletas, pendientes o provisionales', 'op_rh_v2_calculos_jornada'),
                    'level2_evaluations' => self::kpi($level2Evaluations, 'Ventanas únicas de verificación de entrega', 'op_rh_v2_level2_window_evaluations'),
                    'pending_incidences' => self::kpi($pendingIncidences, 'Incidencias pendientes', 'op_rh_v2_incidencias_maestro'),
                    'linked_devices' => self::kpi($linkedDevices, 'Lectores vinculados', 'op_rh_v2_dispositivos'),
                    'punches_with_seal' => self::kpi($punchesWithSeal, 'Marcaciones con sello almacenado', 'op_rh_v2_marcaciones_crudas'),
                    'punches_without_seal' => self::kpi($punchesWithoutSeal, 'Marcaciones sin sello almacenado', 'op_rh_v2_marcaciones_crudas'),
                ],
                'last_communication' => [
                    'utc' => $lastCommUtc,
                    'local_display' => $lastCommUtc !== null ? self::formatUtcToLocalDisplay($lastCommUtc, self::DEFAULT_TIMEZONE) : null,
                    'age_human' => $lastCommUtc !== null ? self::humanAgeFromUtc($lastCommUtc, $nowUtc) : null,
                    'age_days' => $lastCommAgeDays,
                    'in_selected_period' => $lastCommInPeriod,
                    'is_historical' => $lastCommIsHistorical,
                    'category' => $lastCommCategory,
                    'state' => $lastCommState,
                    'state_label' => $lastCommStateLabel,
                    'source' => 'Telemetría y recepción de lectores',
                ],
                'alerts' => $alerts,
                'alerts_summary' => [
                    'detected_count' => count($alerts),
                    'unevaluated_controls_count' => $unevaluatedControls,
                    'can_conclude_normal_operation' => count($alerts) === 0 && $unevaluatedControls === 0,
                    'empty_state_message' => $unevaluatedControls > 0
                        ? ('No se detectaron alertas activas en los controles evaluados, pero ' . $unevaluatedControls . ' componente(s) operativo(s) tienen información insuficiente o validación pendiente; esto no acredita operación normal.')
                        : 'No se detectaron alertas operativas en los controles evaluados del periodo seleccionado.',
                ],
                'sources_available' => array_values(array_unique($sourcesAvailable)),
                'sources_unavailable' => array_values(array_unique($sourcesUnavailable)),
                'disclaimer' => 'Estos indicadores reflejan evidencia técnica y administrativa persistida; no constituyen una calificación porcentual ni certificación jurídica de cumplimiento laboral.',
            ]);
        });
    }

    /**
     * Tab 2 — Registro de asistencia (original immutable raw punches, never returning HMAC seal content).
     *
     * @param array<string, mixed> $scope
     * @return array<string, mixed>
     */
    public function readAttendanceRecords(
        array $scope,
        string $dateFrom,
        string $dateTo,
        ?int $workerId = null,
        ?string $methodFilter = null,
        ?string $statusFilter = null,
        int $page = 1,
        int $perPage = self::DEFAULT_PER_PAGE
    ): array {
        $stationIds = $scope['station_ids'] ?? [];
        $stationToLocality = $scope['station_to_locality'] ?? [];
        $localityNames = $scope['locality_names'] ?? [];
        [$utcFrom, $utcToExclusive] = self::utcWindowForCivilDates($dateFrom, $dateTo, self::DEFAULT_TIMEZONE);
        $page = max(1, $page);
        $perPage = max(1, min(self::MAX_PER_PAGE, $perPage));

        return $this->runReadOnlySnapshot(function () use ($stationIds, $stationToLocality, $localityNames, $utcFrom, $utcToExclusive, $workerId, $methodFilter, $statusFilter, $page, $perPage): array {
            $c = Capsule::connection('default');
            $schema = Capsule::schema('default');
            if (!$schema->hasTable('op_rh_v2_marcaciones_crudas')) {
                return $this->unavailable('raw_punches_unavailable', 'La fuente de marcaciones originales no está disponible.');
            }
            if ($stationIds === []) {
                return $this->envelope(['items' => [], 'pagination' => self::paginationMeta(0, $page, $perPage), 'note' => 'Las localidades seleccionadas no tienen estación física vinculada para marcaciones crudas.']);
            }

            $base = $c->table('op_rh_v2_marcaciones_crudas as m')
                ->whereIn('m.id_estacion_resuelta', $stationIds)
                ->where('m.ocurrido_at_utc', '>=', $utcFrom)
                ->where('m.ocurrido_at_utc', '<', $utcToExclusive);
            if ($workerId !== null) {
                $base->where('m.id_personal_resuelto', $workerId);
            }
            if ($methodFilter === 'BIOMETRIC') {
                $base->whereRaw("UPPER(TRIM(COALESCE(m.metodo_captura, ''))) = 'BIOMETRIC'");
            } elseif ($methodFilter === 'PIN') {
                $base->whereRaw("UPPER(TRIM(COALESCE(m.metodo_captura, ''))) IN ('PIN', 'TEMPORARY_CODE') OR UPPER(TRIM(COALESCE(m.metodo_captura, ''))) LIKE '%PIN%'");
            } elseif ($methodFilter === 'TEMPORARY_CODE') {
                $base->whereRaw("UPPER(TRIM(COALESCE(m.metodo_captura, ''))) = 'TEMPORARY_CODE'");
            }
            if ($statusFilter === 'review_required') {
                $base->where(static function ($q): void {
                    $q->whereNull('m.integrity_seal')
                        ->orWhereRaw("TRIM(m.integrity_seal) = ''")
                        ->orWhere('m.timezone_fallback_applied', 1)
                        ->orWhereNull('m.id_personal_resuelto');
                });
            }

            $total = (int) (clone $base)->count();
            $rows = (clone $base)
                ->leftJoin('op_rh_personal as p', 'p.id', '=', 'm.id_personal_resuelto')
                ->leftJoin('op_rh_v2_dispositivos as d', 'd.id', '=', 'm.id_dispositivo')
                ->orderByDesc('m.ocurrido_at_utc')
                ->orderByDesc('m.id')
                ->offset(($page - 1) * $perPage)
                ->limit($perPage)
                ->get([
                    'm.id',
                    'm.event_uuid',
                    'm.id_dispositivo',
                    'm.id_estacion_resuelta',
                    'm.id_personal_resuelto',
                    'm.source_timestamp_raw',
                    'm.source_timezone_reported',
                    'm.effective_timezone',
                    'm.timezone_fallback_applied',
                    'm.ocurrido_at_utc',
                    'm.recibido_at_utc',
                    'm.metodo_captura',
                    'm.secuencia_dispositivo',
                    'm.processing_status',
                    'm.validation_flags',
                    'm.integrity_version',
                    'm.integrity_key_id',
                    Capsule::raw("CASE WHEN m.integrity_seal IS NOT NULL AND TRIM(m.integrity_seal) <> '' THEN 1 ELSE 0 END as has_seal"),
                    'p.nombre_completo as worker_name',
                    'p.no_colaborador as employee_number',
                    'd.nombre as device_name',
                ]);

            // Batch-resolve credited labor date ONLY from effective persisted pairings (never from recibido_at_utc or civil capture date)
            $punchIds = $rows->map(static fn(object $r): int => (int) $r->id)->all();
            $laborDatesByPunch = $this->resolveCreditedLaborDatesByPunch($c, $schema, $punchIds);
            $unaccreditedReasons = $this->resolveUnaccreditedLaborDateReasons($c, $schema, $rows->all(), $laborDatesByPunch);

            $items = [];
            foreach ($rows as $row) {
                $pid = (int) $row->id;
                $stationId = (int) ($row->id_estacion_resuelta ?? 0);
                $locId = $stationToLocality[$stationId] ?? null;
                $tz = self::validTimezoneOrDefault((string) ($row->effective_timezone ?? ''));
                $hasSeal = (int) ($row->has_seal ?? 0) === 1;
                $laborDate = $laborDatesByPunch[$pid] ?? null;
                $unaccreditedReason = $laborDate === null ? ($unaccreditedReasons[$pid] ?? 'Marcación no asociada a jornada acreditada') : null;
                $latencySec = self::utcDiffSeconds((string) ($row->ocurrido_at_utc ?? ''), (string) ($row->recibido_at_utc ?? ''));

                $items[] = [
                    'event_uuid' => (string) $row->event_uuid,
                    'worker_id' => $row->id_personal_resuelto === null ? null : (int) $row->id_personal_resuelto,
                    'worker_name' => trim((string) ($row->worker_name ?? '')) ?: 'Identidad no resuelta',
                    'employee_number' => self::sanitizeEmployeeNumber($row->employee_number ?? null),
                    'workplace_id' => $locId,
                    'workplace_name' => $locId !== null ? ($localityNames[$locId] ?? 'Estación autorizada') : 'Estación sin mapeo canónico',
                    'labor_date' => $laborDate,
                    'labor_date_display' => $laborDate !== null ? self::formatCivilDateEsMx($laborDate) : 'Sin fecha laboral acreditada',
                    'labor_date_unaccredited_reason' => $unaccreditedReason,
                    'source_timestamp_raw' => $row->source_timestamp_raw !== null ? (string) $row->source_timestamp_raw : null,
                    'source_timezone_reported' => $row->source_timezone_reported !== null ? (string) $row->source_timezone_reported : null,
                    'effective_timezone' => $tz,
                    'timezone_fallback_applied' => (int) ($row->timezone_fallback_applied ?? 0) === 1,
                    'capture_local_display' => self::formatUtcToLocalDisplay((string) ($row->ocurrido_at_utc ?? ''), $tz),
                    'received_local_display' => self::formatUtcToLocalDisplay((string) ($row->recibido_at_utc ?? ''), $tz),
                    'delivery_latency_seconds' => $latencySec,
                    'capture_method' => self::formatCaptureMethod((string) ($row->metodo_captura ?? '')),
                    'capture_method_code' => (string) ($row->metodo_captura ?? ''),
                    'device_id' => $row->id_dispositivo === null ? null : (int) $row->id_dispositivo,
                    'device_name' => trim((string) ($row->device_name ?? '')) ?: 'Dispositivo sin nombre',
                    'device_sequence' => $row->secuencia_dispositivo === null ? null : (int) $row->secuencia_dispositivo,
                    'has_seal' => $hasSeal,
                    'seal_status_label' => $hasSeal ? 'Sello almacenado (validez criptográfica pendiente)' : 'Sin sello almacenado',
                    'integrity_version' => $row->integrity_version !== null ? (string) $row->integrity_version : null,
                    'processing_status' => (string) ($row->processing_status ?? 'DESCONOCIDO'),
                    'review_state' => (!$hasSeal || $row->id_personal_resuelto === null || (int) ($row->timezone_fallback_applied ?? 0) === 1)
                        ? self::STATE_REVIEW_REQUIRED
                        : self::STATE_NO_FINDINGS,
                ];
            }

            return $this->envelope([
                'items' => $items,
                'pagination' => self::paginationMeta($total, $page, $perPage),
                'latency_note' => 'La diferencia entre la hora de captura y la hora de recepción representa latencia de entrega de red/cola local y no equivale automáticamente a un desfase del reloj.',
            ]);
        });
    }

    /**
     * Read-only single punch detail by event_uuid, strictly scoped to authorized stations.
     * Never exposes HMAC seal content, biometric templates, or cryptographic keys.
     *
     * @param array<string, mixed> $scope
     * @return array<string, mixed>
     */
    public function readPunchDetail(array $scope, string $eventUuid): array
    {
        $stationIds = $scope['station_ids'] ?? [];
        $stationToLocality = $scope['station_to_locality'] ?? [];
        $localityNames = $scope['locality_names'] ?? [];

        return $this->runReadOnlySnapshot(function () use ($stationIds, $stationToLocality, $localityNames, $eventUuid): array {
            $c = Capsule::connection('default');
            $schema = Capsule::schema('default');
            if (!$schema->hasTable('op_rh_v2_marcaciones_crudas')) {
                return $this->unavailable('raw_punches_unavailable', 'La fuente de marcaciones originales no está disponible.');
            }
            if ($stationIds === []) {
                return ['ok' => false, 'status' => 404, 'error' => ['code' => 'punch_not_found', 'message' => 'La marcación no existe dentro de tu alcance autorizado.']];
            }

            $row = $c->table('op_rh_v2_marcaciones_crudas as m')
                ->leftJoin('op_rh_personal as p', 'p.id', '=', 'm.id_personal_resuelto')
                ->leftJoin('op_rh_v2_dispositivos as d', 'd.id', '=', 'm.id_dispositivo')
                ->where('m.event_uuid', $eventUuid)
                ->whereIn('m.id_estacion_resuelta', $stationIds)
                ->first([
                    'm.id',
                    'm.event_uuid',
                    'm.id_dispositivo',
                    'm.id_estacion_resuelta',
                    'm.id_personal_resuelto',
                    'm.source_timestamp_raw',
                    'm.source_timezone_reported',
                    'm.effective_timezone',
                    'm.timezone_fallback_applied',
                    'm.ocurrido_at_utc',
                    'm.recibido_at_utc',
                    'm.metodo_captura',
                    'm.external_event_id',
                    'm.secuencia_dispositivo',
                    'm.processing_status',
                    'm.validation_flags',
                    'm.integrity_version',
                    'm.integrity_key_id',
                    Capsule::raw("CASE WHEN m.integrity_seal IS NOT NULL AND TRIM(m.integrity_seal) <> '' THEN 1 ELSE 0 END as has_seal"),
                    'p.nombre_completo as worker_name',
                    'p.no_colaborador as employee_number',
                    'd.nombre as device_name',
                    'd.uuid_dispositivo as device_uuid',
                ]);

            if ($row === null) {
                return ['ok' => false, 'status' => 404, 'error' => ['code' => 'punch_not_found', 'message' => 'La marcación no existe dentro de tu alcance autorizado.']];
            }

            $pid = (int) $row->id;
            $laborDates = $this->resolveCreditedLaborDatesByPunch($c, $schema, [$pid]);
            $laborDate = $laborDates[$pid] ?? null;
            $tz = self::validTimezoneOrDefault((string) ($row->effective_timezone ?? ''));
            $stationId = (int) ($row->id_estacion_resuelta ?? 0);
            $locId = $stationToLocality[$stationId] ?? null;
            $hasSeal = (int) ($row->has_seal ?? 0) === 1;

            return $this->envelope([
                'punch' => [
                    'event_uuid' => (string) $row->event_uuid,
                    'worker_name' => trim((string) ($row->worker_name ?? '')) ?: 'Identidad no resuelta',
                    'employee_number' => self::sanitizeEmployeeNumber($row->employee_number ?? null),
                    'workplace_name' => $locId !== null ? ($localityNames[$locId] ?? 'Estación autorizada') : 'Estación sin mapeo canónico',
                    'labor_date' => $laborDate,
                    'labor_date_display' => $laborDate !== null ? self::formatCivilDateEsMx($laborDate) : 'Sin fecha laboral acreditada',
                    'source_timestamp_raw' => $row->source_timestamp_raw !== null ? (string) $row->source_timestamp_raw : null,
                    'source_timezone_reported' => $row->source_timezone_reported !== null ? (string) $row->source_timezone_reported : null,
                    'effective_timezone' => $tz,
                    'timezone_fallback_applied' => (int) ($row->timezone_fallback_applied ?? 0) === 1,
                    'capture_local_display' => self::formatUtcToLocalDisplay((string) ($row->ocurrido_at_utc ?? ''), $tz),
                    'received_local_display' => self::formatUtcToLocalDisplay((string) ($row->recibido_at_utc ?? ''), $tz),
                    'delivery_latency_seconds' => self::utcDiffSeconds((string) ($row->ocurrido_at_utc ?? ''), (string) ($row->recibido_at_utc ?? '')),
                    'capture_method' => self::formatCaptureMethod((string) ($row->metodo_captura ?? '')),
                    'device_name' => trim((string) ($row->device_name ?? '')) ?: 'Dispositivo sin nombre',
                    'device_sequence' => $row->secuencia_dispositivo === null ? null : (int) $row->secuencia_dispositivo,
                    'processing_status' => (string) ($row->processing_status ?? 'DESCONOCIDO'),
                    'processing_status_label' => self::translateTechnicalStatus((string) ($row->processing_status ?? '')),
                    'validation_flags' => $row->validation_flags !== null ? (string) $row->validation_flags : null,
                    'has_seal' => $hasSeal,
                    'integrity_version' => $row->integrity_version !== null ? (string) $row->integrity_version : null,
                    'integrity_key_id' => $row->integrity_key_id !== null ? (string) $row->integrity_key_id : null,
                    'cryptographic_verification_status' => self::STATE_PENDING_VALIDATION,
                    'cryptographic_verification_note' => 'Auditoría solo verifica presencia del sello de integridad criptográfica almacenado; no consulta ni muestra su contenido ni accede a llaves de verificación.',
                    'read_only_notice' => 'Registro original de solo lectura; las correcciones administrativas se registran por separado sin alterar la marcación original.',
                ],
            ]);
        });
    }

    /**
     * Tab 3 — Jornadas laborales (verifiable provenance chain without recalculation).
     *
     * @param array<string, mixed> $scope
     * @return array<string, mixed>
     */
    public function readJourneys(
        array $scope,
        string $dateFrom,
        string $dateTo,
        ?int $workerId = null,
        ?string $statusFilter = null,
        int $page = 1,
        int $perPage = self::DEFAULT_PER_PAGE
    ): array {
        $stationIds = $scope['station_ids'] ?? [];
        $stationToLocality = $scope['station_to_locality'] ?? [];
        $localityNames = $scope['locality_names'] ?? [];
        $page = max(1, $page);
        $perPage = max(1, min(self::MAX_PER_PAGE, $perPage));

        return $this->runReadOnlySnapshot(function () use ($stationIds, $stationToLocality, $localityNames, $dateFrom, $dateTo, $workerId, $statusFilter, $page, $perPage): array {
            $c = Capsule::connection('default');
            $schema = Capsule::schema('default');
            if (!$schema->hasTable('op_rh_v2_jornadas_programadas')) {
                return $this->unavailable('journeys_source_unavailable', 'La fuente de jornadas programadas no está disponible.');
            }
            if ($stationIds === []) {
                return $this->envelope(['items' => [], 'pagination' => self::paginationMeta(0, $page, $perPage)]);
            }

            $base = $c->table('op_rh_v2_jornadas_programadas as jp')
                ->whereIn('jp.id_estacion', $stationIds)
                ->whereBetween('jp.fecha_jornada_local', [$dateFrom, $dateTo]);
            if ($workerId !== null) {
                $base->where('jp.id_personal', $workerId);
            }

            $total = (int) (clone $base)->count();
            $schedules = (clone $base)
                ->leftJoin('op_rh_personal as p', 'p.id', '=', 'jp.id_personal')
                ->orderByDesc('jp.fecha_jornada_local')
                ->orderBy('p.nombre_completo')
                ->offset(($page - 1) * $perPage)
                ->limit($perPage)
                ->get([
                    'jp.id',
                    'jp.id_personal',
                    'jp.id_estacion',
                    'jp.fecha_jornada_local',
                    'jp.tipo_jornada',
                    'jp.scheduled_start_utc',
                    'jp.scheduled_end_utc',
                    'jp.timezone_local',
                    'p.nombre_completo as worker_name',
                    'p.no_colaborador as employee_number',
                ]);

            $scheduleIds = $schedules->map(static fn(object $r): int => (int) $r->id)->all();
            $pairingsBySchedule = [];
            $segmentsByPairing = [];
            $calcsBySchedule = [];
            $evalsBySchedule = [];
            $incidencesBySchedule = [];

            if ($scheduleIds !== [] && $schema->hasTable('op_rh_v2_pareos_jornada')) {
                $pRows = $c->table('op_rh_v2_pareos_jornada')
                    ->whereIn('id_jornada_programada', $scheduleIds)
                    ->orderByDesc('revision_numero')
                    ->get(['id', 'id_jornada_programada', 'revision_numero', 'estado_completitud_l2', 'estado_pareo', 'creado_at_utc']);
                $pairingIds = [];
                foreach ($pRows as $pr) {
                    $sid = (int) $pr->id_jornada_programada;
                    $pairingsBySchedule[$sid][] = $pr;
                    $pairingIds[] = (int) $pr->id;
                }
                if ($pairingIds !== [] && $schema->hasTable('op_rh_v2_pareos_segmentos')) {
                    $segRows = $c->table('op_rh_v2_pareos_segmentos')
                        ->whereIn('id_pareo_jornada', $pairingIds)
                        ->orderBy('ordinal_segmento')
                        ->get(['id_pareo_jornada', 'ordinal_segmento', 'id_marcacion_entrada', 'id_marcacion_salida', 'estado_segmento']);
                    foreach ($segRows as $sr) {
                        $segmentsByPairing[(int) $sr->id_pareo_jornada][] = $sr;
                    }
                }
            }

            if ($scheduleIds !== [] && $schema->hasTable('op_rh_v2_calculos_jornada')) {
                $cRows = $c->table('op_rh_v2_calculos_jornada')
                    ->whereIn('id_jornada_programada', $scheduleIds)
                    ->orderByDesc('revision_numero')
                    ->get([
                        'id', 'id_jornada_programada', 'id_pareo_jornada', 'revision_numero',
                        'estado_calculo', 'segundos_programados_totales', 'segundos_trabajados_totales',
                        'segundos_candidatos_fuera_horario', 'creado_at_utc',
                    ]);
                foreach ($cRows as $cr) {
                    $calcsBySchedule[(int) $cr->id_jornada_programada][] = $cr;
                }
            }

            if ($scheduleIds !== [] && $schema->hasTable('op_rh_v2_evaluaciones_administrativas')) {
                $eRows = $c->table('op_rh_v2_evaluaciones_administrativas')
                    ->whereIn('id_jornada_programada', $scheduleIds)
                    ->orderByDesc('revision_numero')
                    ->get(['id', 'id_jornada_programada', 'id_calculo_jornada', 'revision_numero', 'estado_evaluacion', 'estado_revision_humana', 'creado_at_utc']);
                foreach ($eRows as $er) {
                    $evalsBySchedule[(int) $er->id_jornada_programada][] = $er;
                }
            }

            if ($scheduleIds !== [] && $schema->hasTable('op_rh_v2_incidencias_aplicaciones')) {
                $iaRows = $c->table('op_rh_v2_incidencias_aplicaciones as ia')
                    ->leftJoin('op_rh_v2_incidencias_revisiones as ir', 'ir.id', '=', 'ia.id_incidencia_revision')
                    ->leftJoin('op_rh_v2_incidencias_maestro as im', 'im.id', '=', 'ir.id_incidencia_maestro')
                    ->whereIn('ia.id_jornada_programada', $scheduleIds)
                    ->get(['ia.id_jornada_programada', 'ia.estado_aplicacion', 'im.tipo_incidencia', 'im.uuid_incidencia']);
                foreach ($iaRows as $ia) {
                    $incidencesBySchedule[(int) $ia->id_jornada_programada][] = [
                        'category' => (string) ($ia->tipo_incidencia ?? ''),
                        'application_status' => (string) ($ia->estado_aplicacion ?? ''),
                        'uuid_incidencia' => $ia->uuid_incidencia !== null ? (string) $ia->uuid_incidencia : null,
                    ];
                }
            }

            $items = [];
            foreach ($schedules as $s) {
                $sid = (int) $s->id;
                $stationId = (int) $s->id_estacion;
                $locId = $stationToLocality[$stationId] ?? null;
                $pairings = $pairingsBySchedule[$sid] ?? [];
                $latestPairing = self::pickEffectiveRevision($pairings);
                $calcs = $calcsBySchedule[$sid] ?? [];
                $latestCalc = self::pickEffectiveCalculation($calcs, $latestPairing !== null ? (int) $latestPairing->id : null);
                $evals = $evalsBySchedule[$sid] ?? [];
                $latestEval = self::pickEffectiveEvaluation($evals, $latestCalc !== null ? (int) $latestCalc->id : null);
                $segs = $latestPairing !== null ? ($segmentsByPairing[(int) $latestPairing->id] ?? []) : [];

                $punchesLinkedCount = 0;
                foreach ($segs as $sg) {
                    if ($sg->id_marcacion_entrada !== null) {
                        $punchesLinkedCount++;
                    }
                    if ($sg->id_marcacion_salida !== null) {
                        $punchesLinkedCount++;
                    }
                }

                $classification = self::classifyJourneyAuditState($latestPairing, $latestCalc, $latestEval);
                if ($statusFilter !== null && $statusFilter !== '' && $classification['state'] !== $statusFilter) {
                    continue;
                }

                $hasValidCalc = self::hasEffectiveCalculatedMetrics($latestCalc);
                $workedMinutes = $latestCalc !== null && $latestCalc->segundos_trabajados_totales !== null && ($hasValidCalc || (int) $latestCalc->segundos_trabajados_totales > 0)
                    ? round(((int) $latestCalc->segundos_trabajados_totales) / 60, 1)
                    : null;
                $outsideMinutes = $latestCalc !== null && $latestCalc->segundos_candidatos_fuera_horario !== null && ($hasValidCalc || (int) $latestCalc->segundos_candidatos_fuera_horario > 0)
                    ? round(((int) $latestCalc->segundos_candidatos_fuera_horario) / 60, 1)
                    : null;

                $items[] = [
                    'worker_id' => (int) $s->id_personal,
                    'worker_name' => trim((string) ($s->worker_name ?? '')) ?: 'Nombre no disponible',
                    'employee_number' => self::sanitizeEmployeeNumber($s->employee_number ?? null),
                    'workplace_id' => $locId,
                    'workplace_name' => $locId !== null ? ($localityNames[$locId] ?? 'Estación autorizada') : 'Estación sin mapeo',
                    'labor_date' => (string) $s->fecha_jornada_local,
                    'labor_date_display' => self::formatCivilDateEsMx((string) $s->fecha_jornada_local),
                    'schedule_type' => (string) ($s->tipo_jornada ?? 'No disponible'),
                    'schedule_type_label' => self::translateScheduleType((string) ($s->tipo_jornada ?? '')),
                    'chain' => [
                        'linked_punches_count' => $punchesLinkedCount,
                        'pairing_status' => $latestPairing !== null ? (string) $latestPairing->estado_pareo : 'Sin pareo persistido',
                        'pairing_status_label' => $latestPairing !== null ? self::translateTechnicalStatus((string) $latestPairing->estado_pareo) : 'Sin pareo persistido',
                        'pairing_revisions' => count($pairings),
                        'level2_status' => $latestPairing !== null ? (string) ($latestPairing->estado_completitud_l2 ?? 'No disponible') : 'Sin evaluación de entrega',
                        'level2_status_label' => $latestPairing !== null ? self::translateTechnicalStatus((string) ($latestPairing->estado_completitud_l2 ?? '')) : 'Sin verificación de entrega',
                        'calculation_status' => $latestCalc !== null ? (string) $latestCalc->estado_calculo : 'Sin cálculo persistido',
                        'calculation_status_label' => $latestCalc !== null ? self::translateTechnicalStatus((string) $latestCalc->estado_calculo) : 'Sin cálculo persistido',
                        'calculation_revisions' => count($calcs),
                        'has_effective_calculation' => $hasValidCalc,
                        'scheduled_minutes' => $latestCalc !== null && $latestCalc->segundos_programados_totales !== null ? round(((int) $latestCalc->segundos_programados_totales) / 60, 1) : null,
                        'worked_minutes' => $workedMinutes,
                        'outside_schedule_minutes' => $outsideMinutes,
                        'admin_evaluation_status' => $latestEval !== null ? (string) $latestEval->estado_evaluacion : 'Sin evaluación administrativa',
                        'admin_evaluation_status_label' => $latestEval !== null ? self::translateTechnicalStatus((string) $latestEval->estado_evaluacion) : 'Sin evaluación administrativa',
                        'human_review_status' => $latestEval !== null ? (string) ($latestEval->estado_revision_humana ?? '') : null,
                        'applied_incidences' => $incidencesBySchedule[$sid] ?? [],
                    ],
                    'audit_state' => $classification['state'],
                    'audit_state_label' => self::STATE_LABELS[$classification['state']],
                    'audit_detail' => $classification['detail'],
                ];
            }

            return $this->envelope([
                'items' => $items,
                'pagination' => self::paginationMeta($total, $page, $perPage),
                'empty_notice' => $total === 0 ? 'No existen jornadas programadas persistidas en el periodo seleccionado; Auditoría no recalcula ni genera jornadas.' : null,
            ]);
        });
    }

    /**
     * Tab 4 — Cumplimiento laboral (versioned legal reference indicators from persisted results).
     * Never calculates salaries/discounts/sanctions, never applies future limits retroactively,
     * never labels out-of-schedule minutes as recognized/authorized/paid overtime.
     *
     * @param array<string, mixed> $scope
     * @return array<string, mixed>
     */
    public function readLaborCompliance(
        Usuario $actor,
        array $scope,
        string $dateFrom,
        string $dateTo,
        ?int $workerId = null
    ): array {
        $localityIds = $scope['locality_ids'] ?? [];
        $stationIds = $scope['station_ids'] ?? [];
        $policyStart = ChecadorLaborPolicy::referenceForDate($dateFrom);
        $policyEnd = ChecadorLaborPolicy::referenceForDate($dateTo);
        $dailyRefs = ChecadorLaborPolicy::generalDailyReferences();

        return $this->runReadOnlySnapshot(function () use ($actor, $scope, $localityIds, $stationIds, $dateFrom, $dateTo, $workerId, $policyStart, $policyEnd, $dailyRefs): array {
            $c = Capsule::connection('default');
            $schema = Capsule::schema('default');

            $activePolicy = $policyStart ?? $policyEnd;
            $spansMultipleYears = $policyStart !== null && $policyEnd !== null && $policyStart['year'] !== $policyEnd['year'];
            $ruleVersionLabel = $activePolicy !== null
                ? ($spansMultipleYears
                    ? ('Regla transitoria ' . $policyStart['year'] . ' (' . $policyStart['ordinary_weekly_max_hours'] . ' h) / ' . $policyEnd['year'] . ' (' . $policyEnd['ordinary_weekly_max_hours'] . ' h)')
                    : ('Regla vigente ' . $activePolicy['year'] . ' · Máx. legal ' . $activePolicy['ordinary_weekly_max_hours'] . ' h/sem · Ref. Art. 66: ' . $activePolicy['extraordinary_weekly_reference_hours'] . ' h/sem'))
                : 'Sin regla versionada para el año consultado';

            // Deduplicated canonical effective calculations: strictly ONE effective calculation per unique journey (NEVER sums historical revisions!)
            $effJourneys = $this->resolveEffectiveJourneys($c, $schema, $stationIds, $dateFrom, $dateTo, $workerId);
            $effectiveItems = $effJourneys['items'];
            $journeyStats = $effJourneys['stats'];

            $calcRows = [];
            foreach ($effectiveItems as $ej) {
                if ($ej['calc'] !== null) {
                    $calcRows[] = $ej;
                }
            }

            $dailyExceeded = 0;
            $dailyEvaluated = 0;
            $shiftTypeMix = ['DIURNA' => 0, 'NOCTURNA' => 0, 'MIXTA' => 0, 'SIN_CLASIFICAR' => 0];
            $outsideScheduleCases = 0;
            $outsideScheduleMinutesTotal = 0.0;
            $sundayWorkedCases = 0;
            $workedSecondsByWorkerWeek = [];
            $workedDaysByWorkerWeek = [];
            $weeklyLimitExceededWorkers = 0;
            $pendingOrUnusableCalcCount = 0;

            foreach ($calcRows as $ej) {
                $row = $ej['calc'];
                $dateStr = (string) $ej['labor_date'];
                $isUsableForTotals = $ej['has_usable_metrics'];
                if (!$isUsableForTotals) {
                    $pendingOrUnusableCalcCount++;
                    continue;
                }

                $workedSec = $row->segundos_trabajados_totales !== null ? (int) $row->segundos_trabajados_totales : null;
                $outSec = $row->segundos_candidatos_fuera_horario !== null ? (int) $row->segundos_candidatos_fuera_horario : 0;
                $tipo = strtoupper(trim((string) ($ej['schedule_type'] ?? '')));

                if (str_contains($tipo, 'NOCT')) {
                    $shiftTypeMix['NOCTURNA']++;
                    $dailyCapHours = $dailyRefs['nocturna'];
                } elseif (str_contains($tipo, 'MIXT')) {
                    $shiftTypeMix['MIXTA']++;
                    $dailyCapHours = $dailyRefs['mixta'];
                } elseif (str_contains($tipo, 'DIURN')) {
                    $shiftTypeMix['DIURNA']++;
                    $dailyCapHours = $dailyRefs['diurna'];
                } else {
                    $shiftTypeMix['SIN_CLASIFICAR']++;
                    $dailyCapHours = null;
                }

                if ($workedSec !== null && $dailyCapHours !== null) {
                    $dailyEvaluated++;
                    if (($workedSec / 3600) > $dailyCapHours + 0.01) {
                        $dailyExceeded++;
                    }
                }
                if ($outSec > 0) {
                    $outsideScheduleCases++;
                    $outsideScheduleMinutesTotal += round($outSec / 60, 1);
                }

                $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $dateStr, new DateTimeZone('UTC'));
                if ($dt !== false) {
                    if ((int) $dt->format('N') === 7 && $workedSec !== null && $workedSec > 0) {
                        $sundayWorkedCases++;
                    }
                    $isoWeekKey = ((int) $ej['worker_id']) . ':' . $dt->format('o-W');
                    $yearRef = ChecadorLaborPolicy::referenceForDate($dateStr);
                    $workedSecondsByWorkerWeek[$isoWeekKey] = [
                        'seconds' => ($workedSecondsByWorkerWeek[$isoWeekKey]['seconds'] ?? 0) + ($workedSec ?? 0),
                        'cap_hours' => $yearRef['ordinary_weekly_max_hours'] ?? null,
                    ];
                    if ($workedSec !== null && $workedSec > 0) {
                        $workedDaysByWorkerWeek[$isoWeekKey][$dateStr] = true;
                    }
                }
            }

            $sevenDayStreaks = 0;
            foreach ($workedSecondsByWorkerWeek as $key => $agg) {
                if ($agg['cap_hours'] !== null && ($agg['seconds'] / 3600) > $agg['cap_hours'] + 0.01) {
                    $weeklyLimitExceededWorkers++;
                }
                if (count($workedDaysByWorkerWeek[$key] ?? []) >= 7) {
                    $sevenDayStreaks++;
                }
            }

            // Active/pending justified incidences in period
            $activeIncidences = null;
            $pendingIncidences = null;
            if ($schema->hasTable('op_rh_v2_incidencias_maestro') && $localityIds !== []) {
                $incAgg = $c->table('op_rh_v2_incidencias_maestro')
                    ->whereIn('id_localidad', $localityIds)
                    ->where('fecha_inicio_local', '<=', $dateTo)
                    ->where('fecha_fin_local', '>=', $dateFrom)
                    ->when($workerId !== null, static fn($q) => $q->where('id_personal', $workerId))
                    ->selectRaw(
                        "SUM(CASE WHEN estado_actual = 'ACTIVE' THEN 1 ELSE 0 END) as active_cnt,
                         SUM(CASE WHEN estado_actual IN ('PENDING_APPROVAL','RESOLVED_PENDING_AUTHORIZATION','REVIEW_REQUIRED') THEN 1 ELSE 0 END) as pending_cnt"
                    )->first();
                $activeIncidences = (int) ($incAgg->active_cnt ?? 0);
                $pendingIncidences = (int) ($incAgg->pending_cnt ?? 0);
            }

            // Payroll comparison double-ACL availability check (never reads monetary amounts)
            $payrollAuthAllowed = false;
            try {
                $firstLoc = $localityIds[0] ?? null;
                $payrollAuth = (new ChecadorPayrollComparisonReadService())->authorization($firstLoc);
                $payrollAuthAllowed = (bool) ($payrollAuth['allowed'] ?? false);
            } catch (Throwable) {
                $payrollAuthAllowed = false;
            }

            $usableCalculationsCount = count($calcRows) - $pendingOrUnusableCalcCount;
            $hasCalculations = $usableCalculationsCount > 0;
            $hasIncompleteCalcs = ($journeyStats['non_definitive_total'] > 0)
                || ($journeyStats['pending_sync'] > 0)
                || ($journeyStats['without_calculation'] > 0);

            $todayLocal = ($this->clock)()->setTimezone(new DateTimeZone(self::DEFAULT_TIMEZONE))->format('Y-m-d');
            $dtStart = DateTimeImmutable::createFromFormat('!Y-m-d', $dateFrom, new DateTimeZone('UTC'));
            $dtEnd = DateTimeImmutable::createFromFormat('!Y-m-d', $dateTo, new DateTimeZone('UTC'));
            $spanDays = ($dtStart !== false && $dtEnd !== false) ? ((int) $dtStart->diff($dtEnd)->days + 1) : 1;
            $includesFutureDays = $dateTo > $todayLocal;
            $includesCurrentDay = $dateFrom <= $todayLocal && $dateTo >= $todayLocal;
            $isOpenPeriod = $includesFutureDays || $includesCurrentDay;
            $isIncompleteWeekRange = $spanDays < 7;

            if ($isOpenPeriod) {
                $periodStatusCode = 'open_calendar_period';
                $periodStatusLabel = $includesFutureDays
                    ? 'Semana calendario seleccionada · Incluye días futuros (en curso)'
                    : 'Semana calendario seleccionada · Periodo en curso';
                $periodStatusState = self::STATE_PENDING_VALIDATION;
                $openPeriodNotice = 'El periodo consultado incluye el día en curso o fechas futuras (hasta ' . (self::formatCivilDateEsMx($dateTo) ?? $dateTo) . '). No constituye una semana cerrada; se permiten observaciones parciales acreditadas sin emitir conclusiones definitivas sobre límites semanales, descansos ni tiempo extraordinario.';
            } elseif ($isIncompleteWeekRange) {
                $periodStatusCode = 'incomplete_week';
                $periodStatusLabel = 'Semana con información incompleta (< 7 días)';
                $periodStatusState = self::STATE_PENDING_VALIDATION;
                $openPeriodNotice = null;
            } elseif (!$hasCalculations || $hasIncompleteCalcs) {
                $periodStatusCode = 'elapsed_incomplete_evidence';
                $periodStatusLabel = 'Semana transcurrida · Información incompleta';
                $periodStatusState = self::STATE_INSUFFICIENT;
                $openPeriodNotice = 'La semana seleccionada ya transcurrió, pero carece de cálculos completos cerrados en el periodo; las observaciones son parciales y no permiten conclusiones definitivas.';
            } else {
                $periodStatusCode = 'closed_week';
                $periodStatusLabel = 'Semana cerrada (cálculos persistidos disponibles)';
                $periodStatusState = self::STATE_NO_FINDINGS;
                $openPeriodNotice = null;
            }

            $weeklyNotClosed = $isOpenPeriod || $isIncompleteWeekRange || $hasIncompleteCalcs;

            $incompleteWeekNotice = $isIncompleteWeekRange
                ? 'El periodo consultado cubre ' . $spanDays . ' día(s) (semana incompleta); los controles semanales y de descanso 6+1 requieren semanas completas de 7 días para una evaluación íntegra.'
                : null;
            $multiYearNotice = $spansMultipleYears
                ? 'El periodo cruza más de un ejercicio legal (' . ($policyStart['year'] ?? '—') . ' → ' . ($policyEnd['year'] ?? '—') . '); cada jornada se revisa con el tope vigente de su fecha laboral sin retroactividad.'
                : null;

            $controls = [
                [
                    'key' => 'weekly_ordinary_limit',
                    'title' => 'Límites ordinarios semanales (LFT Art. 59)',
                    'legal_basis' => 'CPEUM Art. 123-A fr. IV · LFT Art. 59 (regla vigente en el periodo)',
                    'applies_worker_filter' => true,
                    'state' => !$hasCalculations || $activePolicy === null
                        ? self::STATE_INSUFFICIENT
                        : ($weeklyLimitExceededWorkers > 0
                            ? self::STATE_REVIEW_REQUIRED
                            : ($weeklyNotClosed ? self::STATE_PENDING_VALIDATION : self::STATE_NO_FINDINGS)),
                    'result_short' => !$hasCalculations
                        ? 'Sin cálculos en el periodo'
                        : ($weeklyLimitExceededWorkers > 0
                            ? $weeklyLimitExceededWorkers . ' semana(s)-colaborador sobre tope (observación acreditada)'
                            : ($isOpenPeriod
                                ? 'Periodo abierto / en curso (sin conclusión definitiva)'
                                : ($isIncompleteWeekRange
                                    ? 'Semana incompleta (evaluación parcial)'
                                    : ($hasIncompleteCalcs ? 'Cálculos provisionales / incompletos' : '0 excesos sobre tope legal')))),
                    'summary' => !$hasCalculations
                        ? 'Sin cálculos de jornada persistidos en el periodo; no se puede evaluar el tope semanal.'
                        : ($weeklyLimitExceededWorkers > 0
                            ? $weeklyLimitExceededWorkers . ' semana(s)-colaborador superan el tope legal vigente del periodo (' . ($activePolicy['ordinary_weekly_max_hours'] ?? '—') . ' h).'
                            : ($isOpenPeriod
                                ? 'No se observó exceso en las jornadas ya persistidas, pero el periodo sigue abierto o incluye días futuros; no procede una conclusión definitiva semanal.'
                                : ($isIncompleteWeekRange
                                    ? 'No se observó exceso en el rango parcial de ' . $spanDays . ' día(s), pero el periodo no cubre una semana completa de 7 días.'
                                    : ($hasIncompleteCalcs
                                        ? 'Existen jornadas con cálculo incompleto o provisional en el periodo; el tope semanal no puede darse por cerrado.'
                                        : 'Ninguna semana-colaborador con cálculo persistido superó el tope legal máximo del periodo.')))),
                    'limitation' => 'Evalúa tope máximo legal del periodo; no existe jornada pactada individual estructurada en MariaDB.',
                ],
                [
                    'key' => 'daily_ordinary_limit',
                    'title' => 'Límites ordinarios diarios y tipo de jornada (LFT Arts. 58–61)',
                    'legal_basis' => 'LFT Arts. 58, 60 y 61 (Diurna 8 h · Nocturna 7 h · Mixta 7.5 h)',
                    'applies_worker_filter' => true,
                    'state' => $dailyEvaluated === 0
                        ? self::STATE_INSUFFICIENT
                        : ($dailyExceeded > 0
                            ? self::STATE_REVIEW_REQUIRED
                            : ($hasIncompleteCalcs ? self::STATE_PENDING_VALIDATION : self::STATE_NO_FINDINGS)),
                    'result_short' => $dailyEvaluated === 0
                        ? 'Sin jornadas clasificadas'
                        : ($dailyExceeded > 0
                            ? $dailyExceeded . ' de ' . $dailyEvaluated . ' sobre referencia diaria'
                            : ($hasIncompleteCalcs ? $dailyEvaluated . ' evaluada(s) · con cálculos provisionales' : $dailyEvaluated . ' dentro de referencia diaria')),
                    'summary' => $dailyEvaluated === 0
                        ? 'Sin jornadas clasificadas y calculadas en el periodo (' . $shiftTypeMix['SIN_CLASIFICAR'] . ' sin clasificar).'
                        : ($dailyExceeded > 0
                            ? $dailyExceeded . ' de ' . $dailyEvaluated . ' jornada(s) evaluada(s) superaron la referencia diaria del tipo de turno.'
                            : $dailyEvaluated . ' jornada(s) evaluada(s) dentro de la referencia diaria general.'),
                    'limitation' => 'Distribución observada: Diurna ' . $shiftTypeMix['DIURNA'] . ' · Nocturna ' . $shiftTypeMix['NOCTURNA'] . ' · Mixta ' . $shiftTypeMix['MIXTA'] . ' · Sin clasificar ' . $shiftTypeMix['SIN_CLASIFICAR'] . '.',
                ],
                [
                    'key' => 'outside_schedule_time',
                    'title' => 'Tiempo fuera de horario observado (revisión Art. 66–68 LFT)',
                    'legal_basis' => 'LFT Arts. 66–68 (Ref. Art. 66 vigente en periodo: ' . ($activePolicy['extraordinary_weekly_reference_hours'] ?? '—') . ' h/sem)',
                    'applies_worker_filter' => true,
                    'state' => !$hasCalculations
                        ? self::STATE_INSUFFICIENT
                        : ($outsideScheduleCases > 0
                            ? self::STATE_REVIEW_REQUIRED
                            : ($weeklyNotClosed ? self::STATE_PENDING_VALIDATION : self::STATE_NO_FINDINGS)),
                    'result_short' => !$hasCalculations
                        ? 'No determinado (sin cálculos)'
                        : ($outsideScheduleCases > 0
                            ? $outsideScheduleCases . ' caso(s) · ' . round($outsideScheduleMinutesTotal / 60, 2) . ' h candidatas'
                            : ($weeklyNotClosed ? '0 casos parciales (periodo abierto/incompleto)' : '0 casos candidatos')),
                    'summary' => !$hasCalculations
                        ? 'Sin cálculos persistidos para revisar tiempo fuera de horario.'
                        : ($outsideScheduleCases > 0
                            ? $outsideScheduleCases . ' jornada(s) con ' . round($outsideScheduleMinutesTotal / 60, 2) . ' h acumuladas candidatas fuera de horario (requieren revisión humana).'
                            : ($weeklyNotClosed
                                ? 'Sin minutos candidatos en los cálculos ya persistidos; el periodo permanece abierto o con información incompleta.'
                                : 'Sin minutos candidatos fuera de horario en las jornadas calculadas.')),
                    'limitation' => 'Los segundos candidatos fuera de horario NO se clasifican automáticamente como horas extraordinarias reconocidas, autorizadas ni pagadas.',
                ],
                [
                    'key' => 'weekly_rest',
                    'title' => 'Descanso semanal (LFT Art. 69)',
                    'legal_basis' => 'CPEUM Art. 123-A fr. IV · LFT Art. 69 (al menos 1 día de descanso por cada 6 laborados)',
                    'applies_worker_filter' => true,
                    'state' => !$hasCalculations
                        ? self::STATE_INSUFFICIENT
                        : ($sevenDayStreaks > 0
                            ? self::STATE_REVIEW_REQUIRED
                            : ($weeklyNotClosed ? self::STATE_PENDING_VALIDATION : self::STATE_NO_FINDINGS)),
                    'result_short' => !$hasCalculations
                        ? 'Sin cálculos en el periodo'
                        : ($sevenDayStreaks > 0
                            ? $sevenDayStreaks . ' racha(s) de 7 días laborados'
                            : ($isOpenPeriod
                                ? 'Periodo abierto / en curso'
                                : ($isIncompleteWeekRange ? 'Semana incompleta (< 7 días)' : ($hasIncompleteCalcs ? 'Evidencia incompleta' : '0 rachas de 7 días')))),
                    'summary' => !$hasCalculations
                        ? 'Sin jornadas calculadas para revisar continuidad de 7 días.'
                        : ($sevenDayStreaks > 0
                            ? $sevenDayStreaks . ' semana(s)-colaborador presentan 7 días con tiempo trabajado registrado.'
                            : ($isOpenPeriod
                                ? 'El periodo seleccionado sigue abierto o incluye días futuros; no es posible cerrar la verificación de descanso semanal 6+1.'
                                : ($isIncompleteWeekRange
                                    ? 'Periodo menor a 7 días (' . $spanDays . ' día(s)); no permite acreditar disfrute del descanso semanal 6+1.'
                                    : ($hasIncompleteCalcs
                                        ? 'Existen cálculos provisionales o incompletos; el descanso semanal permanece pendiente de cierre.'
                                        : 'No se detectaron semanas-colaborador con 7 días continuos trabajados en los cálculos persistidos.')))),
                    'limitation' => 'Sujeto a completitud de jornadas calculadas en semanas completas y cerradas de 7 días.',
                ],
                [
                    'key' => 'intermediate_rest',
                    'title' => 'Descansos intermedios durante la jornada (LFT Arts. 63–64)',
                    'legal_basis' => 'LFT Arts. 63 (mín. 30 min) y 64 (tiempo efectivo a disposición del patrón)',
                    'applies_worker_filter' => true,
                    'state' => self::STATE_INSUFFICIENT,
                    'result_short' => 'No verificable con datos actuales',
                    'summary' => 'Requiere 4 marcaciones pareadas con registro de pausa y acreditación de libre disposición del tiempo.',
                    'limitation' => 'Un intervalo registrado entre marcaciones no acredita por sí solo libre disposición del tiempo fuera del centro de trabajo.',
                ],
                [
                    'key' => 'sunday_work',
                    'title' => 'Trabajo dominical · insumo para prima dominical (LFT Art. 71)',
                    'legal_basis' => 'LFT Art. 71 (prima dominical mínima del 25%)',
                    'applies_worker_filter' => true,
                    'state' => !$hasCalculations
                        ? self::STATE_INSUFFICIENT
                        : ($sundayWorkedCases > 0 ? self::STATE_PENDING_VALIDATION : ($isOpenPeriod ? self::STATE_PENDING_VALIDATION : self::STATE_NOT_APPLICABLE)),
                    'result_short' => !$hasCalculations
                        ? 'Sin cálculos en el periodo'
                        : ($sundayWorkedCases > 0
                            ? $sundayWorkedCases . ' jornada(s) en domingo'
                            : ($isOpenPeriod ? 'Periodo abierto / sin labor dominical aún' : 'Sin labor dominical')),
                    'summary' => !$hasCalculations
                        ? 'Sin jornadas calculadas para identificar labor dominical.'
                        : ($sundayWorkedCases > 0
                            ? $sundayWorkedCases . ' jornada(s) trabajada(s) en domingo; pendiente verificar pago de prima en Nómina.'
                            : 'No se registraron jornadas trabajadas en domingo en el periodo.'),
                    'limitation' => 'Auditoría no calcula salarios ni verifica montos de prima dominical en CFDI.',
                ],
                [
                    'key' => 'mandatory_holidays',
                    'title' => 'Días de descanso obligatorio (LFT Arts. 73–75)',
                    'legal_basis' => 'LFT Arts. 73, 74 y 75',
                    'applies_worker_filter' => false,
                    'state' => self::STATE_UNAVAILABLE,
                    'result_short' => 'Catálogo oficial no disponible',
                    'summary' => 'No existe un catálogo oficial versionado de días de descanso obligatorio (incluyendo jornadas electorales y 1 de octubre sexenal) en MariaDB.',
                    'limitation' => 'Control de alcance institucional general; requiere catálogo versionado aprobado por Jurídico/RH.',
                ],
                [
                    'key' => 'justified_incidences',
                    'title' => 'Incidencias administrativas justificadas',
                    'legal_basis' => 'LFT Arts. 784 y 804 · Gestión administrativa de incidencias',
                    'applies_worker_filter' => true,
                    'state' => $activeIncidences === null
                        ? self::STATE_UNAVAILABLE
                        : ($pendingIncidences > 0
                            ? self::STATE_PENDING_VALIDATION
                            : ($activeIncidences > 0 ? self::STATE_NO_FINDINGS : self::STATE_NOT_APPLICABLE)),
                    'custom_state_label' => ($activeIncidences === 0 && $pendingIncidences === 0) ? 'Sin incidencias registradas' : null,
                    'result_short' => $activeIncidences === null
                        ? 'Fuente no disponible'
                        : (($activeIncidences === 0 && $pendingIncidences === 0)
                            ? 'Sin incidencias registradas'
                            : ($activeIncidences . ' activa(s) · ' . $pendingIncidences . ' pendiente(s)')),
                    'summary' => $activeIncidences === null
                        ? 'Fuente de incidencias no disponible.'
                        : (($activeIncidences === 0 && $pendingIncidences === 0)
                            ? 'Sin incidencias registradas en el periodo seleccionado. La ausencia de incidencias no acredita cumplimiento laboral integral.'
                            : ($activeIncidences . ' incidencia(s) activa(s) y ' . $pendingIncidences . ' pendiente(s) de autorización/revisión en el periodo.')),
                    'limitation' => 'Incidencias pendientes no producen efecto administrativo hasta autorización efectiva y evaluación persistida; encontrar cero incidencias no acredita cumplimiento integral.',
                ],
                [
                    'key' => 'payroll_reference',
                    'title' => 'Referencia de nómina autorizada (conciliación no monetaria)',
                    'legal_basis' => 'LFT Arts. 784 y 804 · Doble autorización Checador + Recursos Humanos',
                    'applies_worker_filter' => false,
                    'state' => $payrollAuthAllowed ? self::STATE_PENDING_VALIDATION : self::STATE_UNAVAILABLE,
                    'result_short' => $payrollAuthAllowed ? 'Consulta individual disponible' : 'Requiere autorización adicional RH',
                    'summary' => $payrollAuthAllowed
                        ? 'Disponible consulta individual no monetaria por trabajador en la pestaña Expediente laboral (sin importes ni descuentos).'
                        : 'Tu perfil no cuenta con doble autorización efectiva de Checador + Recursos Humanos para referencias de nómina.',
                    'limitation' => 'Control de habilitación de perfil; la conciliación monetaria con CFDI (prima dominical, horas dobles/triples, feriados) no está implementada ni autorizada en esta fase.',
                ],
            ];

            foreach ($controls as &$ctrl) {
                $ctrl['state_label'] = is_string($ctrl['custom_state_label'] ?? null) && $ctrl['custom_state_label'] !== ''
                    ? $ctrl['custom_state_label']
                    : (self::STATE_LABELS[$ctrl['state']] ?? 'No disponible');
                unset($ctrl['custom_state_label']);
            }
            unset($ctrl);

            return $this->envelope([
                'period_display' => self::formatPeriodEsMx($dateFrom, $dateTo),
                'worker_filter_applied' => $workerId !== null,
                'filter_scope_note' => $workerId !== null
                    ? 'Filtro de colaborador aplicado a límites diarios/semanales, tiempo fuera de horario, descanso semanal, trabajo dominical e incidencias; los controles de catálogo oficial y autorización de nómina corresponden al alcance institucional.'
                    : 'Revisión agregada sobre el alcance de estación/red autorizado.',
                'deduplication_summary' => [
                    'unique_journeys_in_period' => $journeyStats['unique_journeys'],
                    'usable_effective_calculations' => $usableCalculationsCount,
                    'pending_or_unusable_calculations' => $pendingOrUnusableCalcCount,
                    'historical_calculation_revisions' => $journeyStats['historical_calculation_revisions'],
                    'outside_schedule_cases' => $outsideScheduleCases,
                    'outside_schedule_minutes_total' => round($outsideScheduleMinutesTotal, 1),
                    'weekly_limit_exceeded_workers' => $weeklyLimitExceededWorkers,
                    'rule' => 'Cada jornada única contribuye una sola vez usando su revisión efectiva (máximo revision_numero del pareo efectivo); nunca se suman revisiones históricas.',
                ],
                'period_classification' => [
                    'code' => $periodStatusCode,
                    'label' => $periodStatusLabel,
                    'state' => $periodStatusState,
                    'is_open_period' => $isOpenPeriod,
                    'includes_current_day' => $includesCurrentDay,
                    'includes_future_days' => $includesFutureDays,
                    'is_incomplete_week_range' => $isIncompleteWeekRange,
                    'has_incomplete_calculations' => $hasIncompleteCalcs,
                    'reference_today_local' => $todayLocal,
                    'notice' => $openPeriodNotice,
                ],
                'rule_version' => [
                    'label' => $ruleVersionLabel,
                    'spans_multiple_years' => $spansMultipleYears,
                    'multi_year_notice' => $multiYearNotice,
                    'is_incomplete_week_range' => $isIncompleteWeekRange,
                    'is_open_period' => $isOpenPeriod,
                    'open_period_notice' => $openPeriodNotice,
                    'span_days' => $spanDays,
                    'incomplete_week_notice' => $incompleteWeekNotice,
                    'start_year_policy' => $policyStart,
                    'end_year_policy' => $policyEnd,
                    'daily_references' => $dailyRefs,
                    'individual_contract_notice' => 'No existe jornada pactada individual estructurada; los controles revisan topes máximos legales del periodo.',
                    'non_retroactive_notice' => 'Cada periodo se revisa exclusivamente con la regla legal vigente en esas fechas; los límites 2027–2030 nunca se aplican retroactivamente.',
                ],
                'controls' => $controls,
                'legal_disclaimer' => 'Indicadores exclusivamente de revisión operativa. No calculan salarios, descuentos ni sanciones y no constituyen dictamen ni certificación de cumplimiento legal.',
            ]);
        });
    }

    /**
     * Tab 5 — Dispositivos (linked readers, generations, telemetry, sequence ranges, Level 2).
     * Never claims synchronized solely from SYNCED, never assumes empty local queue,
     * never treats absence of punches as disconnection.
     *
     * @param array<string, mixed> $scope
     * @return array<string, mixed>
     */
    public function readDevices(array $scope, string $dateFrom, string $dateTo): array
    {
        $stationIds = $scope['station_ids'] ?? [];
        $stationToLocality = $scope['station_to_locality'] ?? [];
        $localityNames = $scope['locality_names'] ?? [];
        [$utcFrom, $utcToExclusive] = self::utcWindowForCivilDates($dateFrom, $dateTo, self::DEFAULT_TIMEZONE);
        $nowUtc = ($this->clock)();
        $periodDisplay = self::formatPeriodEsMx($dateFrom, $dateTo);

        return $this->runReadOnlySnapshot(function () use ($stationIds, $stationToLocality, $localityNames, $utcFrom, $utcToExclusive, $nowUtc, $periodDisplay): array {
            $c = Capsule::connection('default');
            $schema = Capsule::schema('default');
            if (!$schema->hasTable('op_rh_v2_dispositivos')) {
                return $this->unavailable('devices_source_unavailable', 'El catálogo de lectores vinculados no está disponible.');
            }
            if ($stationIds === []) {
                return $this->envelope([
                    'period_display' => $periodDisplay,
                    'devices' => [],
                    'level2_windows' => [],
                    'level2_windows_in_period' => [],
                    'level2_windows_historical' => [],
                ]);
            }

            $devices = $c->table('op_rh_v2_dispositivos')
                ->whereIn('id_estacion', $stationIds)
                ->orderBy('id_estacion')
                ->orderBy('nombre')
                ->get(['id', 'uuid_dispositivo', 'id_estacion', 'nombre', 'timezone', 'estado', 'creado_at']);

            $deviceIds = $devices->map(static fn(object $d): int => (int) $d->id)->all();

            // Batch effective + historical generations per device:
            // Prioritize ACTIVE generation first, then latest registrado_at_utc DESC, id DESC.
            // NEVER cast VARCHAR device_generation to (int)!
            $genByDevice = [];
            $histGensByDevice = [];
            if ($deviceIds !== [] && $schema->hasTable('op_rh_v2_dispositivo_generaciones')) {
                $hasCerradoCol = $schema->hasColumn('op_rh_v2_dispositivo_generaciones', 'cerrado_at_utc');
                $genSelect = ['id', 'id_dispositivo', 'device_generation', 'estado', 'registrado_at_utc'];
                if ($hasCerradoCol) {
                    $genSelect[] = 'cerrado_at_utc';
                }
                $gRows = $c->table('op_rh_v2_dispositivo_generaciones')
                    ->whereIn('id_dispositivo', $deviceIds)
                    ->orderByRaw("CASE WHEN UPPER(COALESCE(estado, '')) = 'ACTIVE' THEN 0 ELSE 1 END ASC")
                    ->orderByDesc('registrado_at_utc')
                    ->orderByDesc('id')
                    ->get($genSelect);
                foreach ($gRows as $gr) {
                    $did = (int) $gr->id_dispositivo;
                    if (!isset($genByDevice[$did])) {
                        $genByDevice[$did] = $gr;
                    } else {
                        $stRaw = (string) ($gr->estado ?? 'UNKNOWN');
                        $histGensByDevice[$did][] = [
                            'generation' => trim((string) $gr->device_generation),
                            'status' => $stRaw,
                            'status_label' => self::translateTechnicalStatus($stRaw),
                            'registered_at_local' => $gr->registrado_at_utc !== null
                                ? self::formatUtcToLocalDisplay((string) $gr->registrado_at_utc, self::DEFAULT_TIMEZONE)
                                : null,
                            'closed_at_local' => $hasCerradoCol && $gr->cerrado_at_utc !== null
                                ? self::formatUtcToLocalDisplay((string) $gr->cerrado_at_utc, self::DEFAULT_TIMEZONE)
                                : null,
                        ];
                    }
                }
            }

            // Batch latest telemetry per device (A: latest historical snapshot) + period telemetry count (B)
            $telByDevice = [];
            $periodTelCountByDevice = [];
            if ($deviceIds !== [] && $schema->hasTable('op_rh_v2_dispositivo_telemetria')) {
                $tRows = $c->table('op_rh_v2_dispositivo_telemetria')
                    ->whereIn('id_dispositivo', $deviceIds)
                    ->orderByDesc('server_received_at_utc')
                    ->orderByDesc('id')
                    ->get(['id_dispositivo', 'device_generation', 'telemetry_sequence', 'observado_at_utc', 'server_received_at_utc', 'battery_level', 'network_status', 'clock_status']);
                foreach ($tRows as $tr) {
                    $did = (int) $tr->id_dispositivo;
                    if (!isset($telByDevice[$did])) {
                        $telByDevice[$did] = $tr;
                    }
                    $rcv = (string) ($tr->server_received_at_utc ?? '');
                    if ($rcv !== '' && strcmp($rcv, $utcFrom) >= 0 && strcmp($rcv, $utcToExclusive) < 0) {
                        $periodTelCountByDevice[$did] = ($periodTelCountByDevice[$did] ?? 0) + 1;
                    }
                }
            }

            // Batch punch sequence stats & latest punch per device (A) + period punches count (B)
            $punchByDevice = [];
            $periodPunchByDevice = [];
            if ($deviceIds !== [] && $schema->hasTable('op_rh_v2_marcaciones_crudas')) {
                $pRows = $c->table('op_rh_v2_marcaciones_crudas')
                    ->whereIn('id_dispositivo', $deviceIds)
                    ->groupBy('id_dispositivo')
                    ->selectRaw('id_dispositivo, COUNT(*) as total_punches, MAX(recibido_at_utc) as last_punch_utc, MIN(secuencia_dispositivo) as min_seq, MAX(secuencia_dispositivo) as max_seq')
                    ->get();
                foreach ($pRows as $pr) {
                    $punchByDevice[(int) $pr->id_dispositivo] = $pr;
                }

                $ppRows = $c->table('op_rh_v2_marcaciones_crudas')
                    ->whereIn('id_dispositivo', $deviceIds)
                    ->where('ocurrido_at_utc', '>=', $utcFrom)
                    ->where('ocurrido_at_utc', '<', $utcToExclusive)
                    ->groupBy('id_dispositivo')
                    ->selectRaw('id_dispositivo, COUNT(*) as period_punches')
                    ->get();
                foreach ($ppRows as $ppr) {
                    $periodPunchByDevice[(int) $ppr->id_dispositivo] = (int) $ppr->period_punches;
                }
            }

            // Batch Level 2 capture frontier metadata
            $l2MetaByDevice = [];
            if ($deviceIds !== [] && $schema->hasTable('op_rh_v2_marcaciones_nivel2_metadata')) {
                $mRows = $c->table('op_rh_v2_marcaciones_nivel2_metadata')
                    ->whereIn('id_dispositivo', $deviceIds)
                    ->groupBy('id_dispositivo')
                    ->selectRaw('id_dispositivo, MAX(device_sequence) as max_governed_seq, COUNT(*) as governed_cnt')
                    ->get();
                foreach ($mRows as $mr) {
                    $l2MetaByDevice[(int) $mr->id_dispositivo] = $mr;
                }
            }

            // Delivery verification (Level 2) window evaluations: unified temporal overlap + deduplicated effective windows (§6)
            $l2Data = $this->resolveLevel2WindowEvaluations(
                $c, $schema, $stationIds, $stationToLocality, $localityNames, $utcFrom, $utcToExclusive
            );
            $l2WindowsInPeriod = $l2Data['in_period_windows'];
            $l2WindowsHistorical = $l2Data['historical_windows'];
            $l2Windows = array_merge($l2WindowsInPeriod, $l2WindowsHistorical);
            $l2CountByStation = $l2Data['total_unique_by_station'];
            $l2PeriodCountByStation = $l2Data['in_period_unique_by_station'];

            $deviceItems = [];
            foreach ($devices as $d) {
                $did = (int) $d->id;
                $stId = (int) $d->id_estacion;
                $locId = $stationToLocality[$stId] ?? null;
                $tz = self::validTimezoneOrDefault((string) ($d->timezone ?? ''));
                $gen = $genByDevice[$did] ?? null;
                $histGens = $histGensByDevice[$did] ?? [];
                $tel = $telByDevice[$did] ?? null;
                $ps = $punchByDevice[$did] ?? null;
                $l2m = $l2MetaByDevice[$did] ?? null;

                $lastTelUtc = $tel !== null && $tel->server_received_at_utc !== null ? (string) $tel->server_received_at_utc : null;
                $lastPunchUtc = $ps !== null && $ps->last_punch_utc !== null ? (string) $ps->last_punch_utc : null;
                $lastCommUtc = self::latestUtc($lastTelUtc, $lastPunchUtc);

                $periodPunchesCount = $periodPunchByDevice[$did] ?? 0;
                $periodTelCount = $periodTelCountByDevice[$did] ?? 0;
                $lastCommInPeriod = $lastCommUtc !== null && strcmp($lastCommUtc, $utcFrom) >= 0 && strcmp($lastCommUtc, $utcToExclusive) < 0;
                $isHistoricalOnly = $lastCommUtc !== null && !$lastCommInPeriod;

                $clockReported = $tel !== null && $tel->clock_status !== null ? (string) $tel->clock_status : null;
                $clockLabel = $clockReported === null
                    ? 'Sin reporte de reloj'
                    : ($clockReported === 'SYNCED'
                        ? 'Sincronización reportada (no acredita sincronización independiente)'
                        : self::translateTechnicalStatus($clockReported) . ' (requiere revisión)');

                $deviceStatusRaw = (string) ($d->estado ?? 'UNKNOWN');
                $genValueStr = $gen !== null ? trim((string) $gen->device_generation) : null;
                $genStatusRaw = $gen !== null ? (string) ($gen->estado ?? '') : null;

                if ($lastTelUtc === null && $lastPunchUtc === null) {
                    $monitoringState = self::STATE_INSUFFICIENT;
                    $monitoringLabel = 'Sin telemetría · Estado actual no verificable';
                } elseif ($clockReported !== null && $clockReported !== 'SYNCED') {
                    $monitoringState = self::STATE_REVIEW_REQUIRED;
                    $monitoringLabel = self::STATE_LABELS[self::STATE_REVIEW_REQUIRED];
                } elseif ($isHistoricalOnly) {
                    $monitoringState = self::STATE_PENDING_VALIDATION;
                    $monitoringLabel = 'Información histórica · Umbral operativo no configurado';
                } else {
                    $monitoringState = self::STATE_INSUFFICIENT;
                    $monitoringLabel = 'Comunicación observada · Umbral operativo no configurado';
                }

                $deviceItems[] = [
                    'device_id' => $did,
                    'device_name' => trim((string) $d->nombre) ?: ('Lector #' . $did),
                    'workplace_id' => $locId,
                    'workplace_name' => $locId !== null ? ($localityNames[$locId] ?? 'Estación autorizada') : 'Estación ' . $stId,
                    'device_status' => $deviceStatusRaw,
                    'device_status_label' => self::translateTechnicalStatus($deviceStatusRaw),
                    'generation' => $genValueStr !== '' ? $genValueStr : null,
                    'generation_status' => $genStatusRaw,
                    'generation_status_label' => $genStatusRaw !== null && $genStatusRaw !== '' ? self::translateTechnicalStatus($genStatusRaw) : null,
                    'historical_generations_count' => count($histGens),
                    'historical_generations' => $histGens,
                    'last_telemetry_local' => $lastTelUtc !== null ? self::formatUtcToLocalDisplay($lastTelUtc, $tz) : null,
                    'last_telemetry_age' => $lastTelUtc !== null ? self::humanAgeFromUtc($lastTelUtc, $nowUtc) : null,
                    'last_punch_local' => $lastPunchUtc !== null ? self::formatUtcToLocalDisplay($lastPunchUtc, $tz) : null,
                    'last_punch_age' => $lastPunchUtc !== null ? self::humanAgeFromUtc($lastPunchUtc, $nowUtc) : null,
                    'last_communication_age' => $lastCommUtc !== null ? self::humanAgeFromUtc($lastCommUtc, $nowUtc) : null,
                    'is_historical_outside_period' => $isHistoricalOnly,
                    'period_punches_count' => $periodPunchesCount,
                    'period_telemetry_count' => $periodTelCount,
                    'observed_punches_total' => $ps !== null ? (int) $ps->total_punches : 0,
                    'sequence_min' => $ps !== null && $ps->min_seq !== null ? (int) $ps->min_seq : null,
                    'sequence_max' => $ps !== null && $ps->max_seq !== null ? (int) $ps->max_seq : null,
                    'capture_frontier_seq' => $l2m !== null && $l2m->max_governed_seq !== null ? (int) $l2m->max_governed_seq : null,
                    'ack_frontier_status' => 'Sin frontera de confirmación de entrega independiente persistida (no se asume cola local vacía)',
                    'level2_evaluations_count' => $l2CountByStation[$stId] ?? 0,
                    'level2_period_evaluations_count' => $l2PeriodCountByStation[$stId] ?? 0,
                    'clock_status_reported' => $clockReported,
                    'clock_status_label' => $clockLabel,
                    'network_status_reported' => $tel !== null && $tel->network_status !== null ? (string) $tel->network_status : null,
                    'network_status_label' => $tel !== null && $tel->network_status !== null ? self::translateTechnicalStatus((string) $tel->network_status) : null,
                    'battery_level' => $tel !== null && $tel->battery_level !== null ? (int) $tel->battery_level : null,
                    'monitoring_state' => $monitoringState,
                    'monitoring_state_label' => $monitoringLabel,
                ];
            }

            return $this->envelope([
                'period_display' => $periodDisplay,
                'worker_filter_applied' => false,
                'filter_scope_note' => 'Control de alcance por estación/red (el selector individual de colaborador no filtra lectores ni evaluaciones de entrega).',
                'devices' => $deviceItems,
                'level2_windows' => $l2Windows,
                'level2_windows_in_period' => $l2WindowsInPeriod,
                'level2_windows_historical' => $l2WindowsHistorical,
                'level2_summary' => [
                    'temporal_criterion' => 'Ventanas cuya franja semiabierta [window_from_utc, window_to_utc) traslapa estrictamente el periodo seleccionado (window_to_utc > inicio AND window_from_utc < fin); cada ventana única muestra su evaluación efectiva más reciente.',
                    'in_period_unique_windows' => $l2Data['in_period_unique_count'],
                    'in_period_total_revisions' => $l2Data['in_period_total_revisions'],
                    'in_period_delivery_incomplete_count' => $l2Data['in_period_delivery_incomplete_count'],
                    'in_period_delivery_null_or_unknown_count' => $l2Data['in_period_delivery_null_or_unknown_count'],
                    'in_period_coverage_incomplete_count' => $l2Data['in_period_coverage_incomplete_count'],
                    'in_period_coverage_null_or_unknown_count' => $l2Data['in_period_coverage_null_or_unknown_count'],
                    'historical_unique_windows_total' => $l2Data['historical_unique_total'],
                    'historical_total_revisions' => $l2Data['historical_total_revisions'],
                ],
                'methodology_notes' => [
                    'El estado «Sincronización reportada» proviene únicamente de telemetría autodeclarada del lector; no acredita sincronización independiente de reloj.',
                    'Una cobertura operativa incompleta NO equivale automáticamente a pérdida de marcaciones cuando la completitud de entrega está verificada.',
                    'La ausencia de marcaciones en el periodo consultado no constituye prueba de desconexión del lector.',
                    'No se declara que la cola local de un lector esté vacía sin evidencia explícita de frontera de captura y confirmación de entrega.',
                    'Sin umbral operativo autorizado formal, se muestra la antigüedad exacta de la última comunicación observada sin declarar desconexión automática.',
                ],
            ]);
        });
    }

    /**
     * Tab 6 — Historial administrativo cronológico unificado.
     *
     * @param array<string, mixed> $scope
     * @return array<string, mixed>
     */
    public function readAdministrativeHistory(
        array $scope,
        string $dateFrom,
        string $dateTo,
        ?int $workerId = null,
        ?string $eventType = null,
        int $page = 1,
        int $perPage = self::DEFAULT_PER_PAGE
    ): array {
        $localityIds = $scope['locality_ids'] ?? [];
        $stationIds = $scope['station_ids'] ?? [];
        $stationToLocality = $scope['station_to_locality'] ?? [];
        $localityNames = $scope['locality_names'] ?? [];
        [$utcFrom, $utcToExclusive] = self::utcWindowForCivilDates($dateFrom, $dateTo, self::DEFAULT_TIMEZONE);
        $page = max(1, $page);
        $perPage = max(1, min(self::MAX_PER_PAGE, $perPage));

        return $this->runReadOnlySnapshot(function () use ($localityIds, $stationIds, $stationToLocality, $localityNames, $utcFrom, $utcToExclusive, $workerId, $eventType, $page, $perPage): array {
            $c = Capsule::connection('default');
            $schema = Capsule::schema('default');
            $events = [];
            $actorIds = [];
            $workerIds = [];

            // 1. M06 Incidences & revisions
            if (($eventType === null || $eventType === '' || $eventType === 'incidences')
                && $schema->hasTable('op_rh_v2_incidencias_revisiones')
                && $schema->hasTable('op_rh_v2_incidencias_maestro')
                && $localityIds !== []) {
                $rows = $c->table('op_rh_v2_incidencias_revisiones as ir')
                    ->join('op_rh_v2_incidencias_maestro as im', 'im.id', '=', 'ir.id_incidencia_maestro')
                    ->whereIn('im.id_localidad', $localityIds)
                    ->where('ir.creado_at_utc', '>=', $utcFrom)
                    ->where('ir.creado_at_utc', '<', $utcToExclusive)
                    ->when($workerId !== null, static fn($q) => $q->where('im.id_personal', $workerId))
                    ->orderByDesc('ir.creado_at_utc')
                    ->limit(250)
                    ->get([
                        'im.uuid_incidencia', 'im.id_localidad', 'im.id_personal', 'im.tipo_incidencia',
                        'ir.revision_numero', 'ir.estado_revision', 'ir.motivo', 'ir.folio_evidencia',
                        'ir.creado_por_usuario_id', 'ir.aprobado_por_usuario_id', 'ir.creado_at_utc',
                    ]);
                foreach ($rows as $r) {
                    $actorId = $r->aprobado_por_usuario_id !== null ? (int) $r->aprobado_por_usuario_id : (int) ($r->creado_por_usuario_id ?? 0);
                    if ($actorId > 0) $actorIds[$actorId] = true;
                    if ($r->id_personal !== null) $workerIds[(int) $r->id_personal] = true;
                    $events[] = [
                        'event_type' => 'incidences',
                        'event_type_label' => 'Incidencia',
                        'action' => self::formatIncidenceRevisionAction((int) $r->revision_numero, (string) $r->estado_revision, (string) $r->tipo_incidencia),
                        'occurred_at_utc' => (string) $r->creado_at_utc,
                        'workplace_id' => (int) $r->id_localidad,
                        'worker_id' => $r->id_personal !== null ? (int) $r->id_personal : null,
                        'actor_id' => $actorId > 0 ? $actorId : null,
                        'reason' => $r->motivo !== null ? (string) $r->motivo : null,
                        'reference' => (string) $r->uuid_incidencia . ($r->folio_evidencia ? (' · Evidencia: ' . $r->folio_evidencia) : ''),
                    ];
                }
            }

            // 2. Administrative adjustments
            if (($eventType === null || $eventType === '' || $eventType === 'adjustments')
                && $schema->hasTable('op_rh_v2_ajustes_administrativos')
                && $schema->hasTable('op_rh_v2_jornadas_programadas')
                && $stationIds !== []) {
                $rows = $c->table('op_rh_v2_ajustes_administrativos as a')
                    ->join('op_rh_v2_jornadas_programadas as jp', 'jp.id', '=', 'a.id_jornada_programada')
                    ->whereIn('jp.id_estacion', $stationIds)
                    ->where('a.creado_at_utc', '>=', $utcFrom)
                    ->where('a.creado_at_utc', '<', $utcToExclusive)
                    ->when($workerId !== null, static fn($q) => $q->where('jp.id_personal', $workerId))
                    ->orderByDesc('a.creado_at_utc')
                    ->limit(250)
                    ->get(['a.uuid_ajuste', 'a.tipo_ajuste', 'a.estado_ajuste', 'a.motivo_ajuste', 'a.creado_por_usuario_id', 'a.aprobado_por_usuario_id', 'a.creado_at_utc', 'jp.id_estacion', 'jp.id_personal']);
                foreach ($rows as $r) {
                    $actorId = $r->aprobado_por_usuario_id !== null ? (int) $r->aprobado_por_usuario_id : (int) ($r->creado_por_usuario_id ?? 0);
                    if ($actorId > 0) $actorIds[$actorId] = true;
                    if ($r->id_personal !== null) $workerIds[(int) $r->id_personal] = true;
                    $events[] = [
                        'event_type' => 'adjustments',
                        'event_type_label' => 'Ajuste administrativo',
                        'action' => ChecadorPresentationFormatter::administrativeAdjustmentTypeLabel($r->tipo_ajuste)
                            . ' (' . ChecadorPresentationFormatter::administrativeAdjustmentStatusLabel($r->estado_ajuste) . ')',
                        'technical_action' => trim((string) $r->tipo_ajuste . ' (' . (string) $r->estado_ajuste . ')'),
                        'occurred_at_utc' => (string) $r->creado_at_utc,
                        'workplace_id' => $stationToLocality[(int) $r->id_estacion] ?? null,
                        'worker_id' => $r->id_personal !== null ? (int) $r->id_personal : null,
                        'actor_id' => $actorId > 0 ? $actorId : null,
                        'reason' => $r->motivo_ajuste !== null ? (string) $r->motivo_ajuste : null,
                        'reference' => (string) $r->uuid_ajuste,
                    ];
                }
            }

            // 3. Shifts & scheduling audit log
            if (($eventType === null || $eventType === '' || $eventType === 'scheduling')
                && $schema->hasTable('op_rh_v2_turnos_audit_log')
                && ($localityIds !== [] || $stationIds !== [])) {
                $scopeUnion = array_values(array_unique(array_merge($localityIds, $stationIds)));
                $rows = $c->table('op_rh_v2_turnos_audit_log')
                    ->whereIn('id_estacion', $scopeUnion)
                    ->where('recorded_at_utc', '>=', $utcFrom)
                    ->where('recorded_at_utc', '<', $utcToExclusive)
                    ->when($workerId !== null, static fn($q) => $q->where('id_personal', $workerId))
                    ->orderByDesc('recorded_at_utc')
                    ->limit(250)
                    ->get(['entity_type', 'entity_id', 'operacion', 'id_usuario_actor', 'id_estacion', 'id_personal', 'valido_desde', 'valido_hasta', 'recorded_at_utc']);
                foreach ($rows as $r) {
                    $actorId = (int) ($r->id_usuario_actor ?? 0);
                    if ($actorId > 0) $actorIds[$actorId] = true;
                    if ($r->id_personal !== null) $workerIds[(int) $r->id_personal] = true;
                    $locId = isset($localityNames[(int) $r->id_estacion]) ? (int) $r->id_estacion : ($stationToLocality[(int) $r->id_estacion] ?? null);
                    $events[] = [
                        'event_type' => 'scheduling',
                        'event_type_label' => 'Horarios y programación',
                        'action' => self::formatHistoryEntityOperation((string) $r->entity_type, (string) $r->operacion),
                        'technical_action' => trim((string) $r->entity_type . ' · ' . (string) $r->operacion),
                        'occurred_at_utc' => (string) $r->recorded_at_utc,
                        'workplace_id' => $locId,
                        'worker_id' => $r->id_personal !== null ? (int) $r->id_personal : null,
                        'actor_id' => $actorId > 0 ? $actorId : null,
                        'reason' => $r->valido_desde !== null ? ('Vigencia: ' . $r->valido_desde . ($r->valido_hasta ? (' al ' . $r->valido_hasta) : ' en adelante')) : null,
                        'reference' => 'Registro #' . (int) $r->entity_id,
                    ];
                }
            }

            // 4. M11 Configuration & permissions audit
            if (($eventType === null || $eventType === '' || $eventType === 'configuration')
                && $schema->hasTable('op_rh_v2_m11_configuration_audit')
                && $workerId === null) {
                $rows = $c->table('op_rh_v2_m11_configuration_audit')
                    ->where(static function ($q) use ($localityIds): void {
                        $q->whereNull('workplace_id');
                        if ($localityIds !== []) {
                            $q->orWhereIn('workplace_id', $localityIds);
                        }
                    })
                    ->where('created_at_utc', '>=', $utcFrom)
                    ->where('created_at_utc', '<', $utcToExclusive)
                    ->orderByDesc('created_at_utc')
                    ->limit(250)
                    ->get(['actor_portal_user_id', 'permission_key', 'workplace_id', 'entity_type', 'entity_id', 'action', 'created_at_utc']);
                foreach ($rows as $r) {
                    $actorId = (int) ($r->actor_portal_user_id ?? 0);
                    if ($actorId > 0) $actorIds[$actorId] = true;
                    $events[] = [
                        'event_type' => 'configuration',
                        'event_type_label' => 'Configuración y permisos',
                        'action' => self::formatHistoryEntityOperation((string) $r->entity_type, (string) $r->action),
                        'technical_action' => trim((string) $r->entity_type . ' · ' . (string) $r->action),
                        'occurred_at_utc' => (string) $r->created_at_utc,
                        'workplace_id' => $r->workplace_id !== null ? (int) $r->workplace_id : null,
                        'worker_id' => null,
                        'actor_id' => $actorId > 0 ? $actorId : null,
                        'reason' => $r->permission_key !== null ? ('Capacidad: ' . (string) $r->permission_key) : null,
                        'reference' => 'Registro #' . (string) ($r->entity_id ?? '—'),
                    ];
                }
            }

            // 5. Temporary access (NEVER exposing pin_hash)
            if (($eventType === null || $eventType === '' || $eventType === 'temporary_access')
                && $schema->hasTable('op_rh_v2_solicitudes_acceso_temporal')
                && $stationIds !== []) {
                $rows = $c->table('op_rh_v2_solicitudes_acceso_temporal')
                    ->whereIn('id_estacion', $stationIds)
                    ->where('requested_at_utc', '>=', $utcFrom)
                    ->where('requested_at_utc', '<', $utcToExclusive)
                    ->when($workerId !== null, static fn($q) => $q->where('id_personal_resuelto', $workerId))
                    ->orderByDesc('requested_at_utc')
                    ->limit(250)
                    ->get(['request_uuid', 'id_estacion', 'id_personal_resuelto', 'reason', 'status', 'requested_at_utc', 'authorized_by_user_id', 'rejected_by_user_id', 'cancelled_by_user_id']);
                foreach ($rows as $r) {
                    $actorId = (int) ($r->authorized_by_user_id ?? $r->rejected_by_user_id ?? $r->cancelled_by_user_id ?? 0);
                    if ($actorId > 0) $actorIds[$actorId] = true;
                    if ($r->id_personal_resuelto !== null) $workerIds[(int) $r->id_personal_resuelto] = true;
                    $events[] = [
                        'event_type' => 'temporary_access',
                        'event_type_label' => 'Acceso temporal',
                        'action' => 'Solicitud de acceso temporal · ' . self::translateTechnicalStatus((string) $r->status),
                        'technical_action' => (string) $r->status,
                        'occurred_at_utc' => (string) $r->requested_at_utc,
                        'workplace_id' => $stationToLocality[(int) $r->id_estacion] ?? null,
                        'worker_id' => $r->id_personal_resuelto !== null ? (int) $r->id_personal_resuelto : null,
                        'actor_id' => $actorId > 0 ? $actorId : null,
                        'reason' => $r->reason !== null ? (string) $r->reason : null,
                        'reference' => (string) $r->request_uuid,
                    ];
                }
            }

            // 6. Comodines coverage versions
            if (($eventType === null || $eventType === '' || $eventType === 'comodines')
                && $schema->hasTable('op_rh_v2_worker_workplace_coverage_versions')
                && $localityIds !== []) {
                $rows = $c->table('op_rh_v2_worker_workplace_coverage_versions')
                    ->where(static function ($q) use ($localityIds): void {
                        $q->whereIn('id_coverage_workplace', $localityIds)
                            ->orWhereIn('id_home_workplace', $localityIds);
                    })
                    ->where('recorded_at_utc', '>=', $utcFrom)
                    ->where('recorded_at_utc', '<', $utcToExclusive)
                    ->when($workerId !== null, static fn($q) => $q->where('id_personal', $workerId))
                    ->orderByDesc('recorded_at_utc')
                    ->limit(250)
                    ->get(['coverage_uuid', 'id_personal', 'id_coverage_workplace', 'status', 'transition_action', 'motivo_solicitud', 'motivo_transicion', 'requested_by_usuario_id', 'transition_actor_usuario_id', 'recorded_at_utc']);
                foreach ($rows as $r) {
                    $actorId = (int) ($r->transition_actor_usuario_id ?? $r->requested_by_usuario_id ?? 0);
                    if ($actorId > 0) $actorIds[$actorId] = true;
                    if ($r->id_personal !== null) $workerIds[(int) $r->id_personal] = true;
                    $rawAct = (string) ($r->transition_action ?: $r->status);
                    $events[] = [
                        'event_type' => 'comodines',
                        'event_type_label' => 'Comodines',
                        'action' => 'Cobertura de comodín · ' . self::translateTechnicalStatus($rawAct),
                        'technical_action' => $rawAct,
                        'occurred_at_utc' => (string) $r->recorded_at_utc,
                        'workplace_id' => (int) $r->id_coverage_workplace,
                        'worker_id' => (int) $r->id_personal,
                        'actor_id' => $actorId > 0 ? $actorId : null,
                        'reason' => (string) ($r->motivo_transicion ?: $r->motivo_solicitud ?: ''),
                        'reference' => (string) $r->coverage_uuid,
                    ];
                }
            }

            // 7. Device link events (NEVER exposing token_sha256)
            if (($eventType === null || $eventType === '' || $eventType === 'devices')
                && $schema->hasTable('op_rh_v2_device_link_tokens')
                && $stationIds !== []
                && $workerId === null) {
                $rows = $c->table('op_rh_v2_device_link_tokens')
                    ->whereIn('id_estacion', $stationIds)
                    ->where('emitido_at_utc', '>=', $utcFrom)
                    ->where('emitido_at_utc', '<', $utcToExclusive)
                    ->orderByDesc('emitido_at_utc')
                    ->limit(100)
                    ->get(['id', 'id_dispositivo', 'id_estacion', 'emitido_por_usuario_id', 'emitido_at_utc', 'consumido_at_utc', 'revocado_at_utc']);
                foreach ($rows as $r) {
                    $actorId = (int) ($r->emitido_por_usuario_id ?? 0);
                    if ($actorId > 0) $actorIds[$actorId] = true;
                    $st = $r->revocado_at_utc !== null ? 'Revocado' : ($r->consumido_at_utc !== null ? 'Vinculado' : 'Emitido');
                    $events[] = [
                        'event_type' => 'devices',
                        'event_type_label' => 'Vinculación de lectores',
                        'action' => 'Token de vinculación · ' . $st,
                        'occurred_at_utc' => (string) $r->emitido_at_utc,
                        'workplace_id' => $stationToLocality[(int) $r->id_estacion] ?? null,
                        'worker_id' => null,
                        'actor_id' => $actorId > 0 ? $actorId : null,
                        'reason' => 'Dispositivo #' . (string) ($r->id_dispositivo ?? 'pendiente'),
                        'reference' => 'Vinculación #' . (int) $r->id,
                    ];
                }
            }

            usort($events, static fn(array $a, array $b): int => strcmp($b['occurred_at_utc'], $a['occurred_at_utc']));
            $total = count($events);
            $sliced = array_slice($events, ($page - 1) * $perPage, $perPage);

            // Batch-resolve actors and workers (zero N+1)
            $actorsMap = $this->resolveActorsById($c, $schema, array_keys($actorIds));
            $workersMap = $this->resolveWorkersById($c, $schema, array_keys($workerIds));

            $items = array_map(static function (array $ev) use ($actorsMap, $workersMap, $localityNames): array {
                $actor = $ev['actor_id'] !== null ? ($actorsMap[$ev['actor_id']] ?? null) : null;
                $worker = $ev['worker_id'] !== null ? ($workersMap[$ev['worker_id']] ?? null) : null;
                $locId = $ev['workplace_id'];
                return [
                    'event_type' => $ev['event_type'],
                    'event_type_label' => $ev['event_type_label'],
                    'action' => $ev['action'],
                    'date_local_display' => self::formatUtcToLocalDisplay($ev['occurred_at_utc'], self::DEFAULT_TIMEZONE),
                    'workplace_name' => $locId !== null ? ($localityNames[$locId] ?? 'Alcance global') : 'Alcance institucional',
                    'worker_name' => $worker !== null ? $worker['full_name'] : null,
                    'actor_name' => $actor !== null ? $actor['display'] : 'Sistema / actor no registrado',
                    'reason' => $ev['reason'] !== null && trim($ev['reason']) !== '' ? $ev['reason'] : null,
                    'reference' => $ev['reference'],
                ];
            }, $sliced);

            return $this->envelope([
                'items' => $items,
                'pagination' => self::paginationMeta($total, $page, $perPage),
                'limitations' => [
                    'Las fechas anteriores de una incidencia corregida no se reconstruyen cuando no fueron almacenadas en el historial de revisiones.',
                    'Las revisiones de incidencias conservan historial aplicativo, pero no se presentan como inmutables a nivel SQL mientras no existan triggers dedicados acreditados.',
                ],
            ]);
        });
    }

    /**
     * Tab 7 — Expediente laboral (single authorized worker + period, read-only, no export in this phase).
     *
     * @param array<string, mixed> $scope
     * @return array<string, mixed>
     */
    public function readLaborFile(
        Usuario $actor,
        array $scope,
        int $workerId,
        string $dateFrom,
        string $dateTo
    ): array {
        $localityIds = $scope['locality_ids'] ?? [];
        $stationIds = $scope['station_ids'] ?? [];
        $stationToLocality = $scope['station_to_locality'] ?? [];
        $localityNames = $scope['locality_names'] ?? [];

        return $this->runReadOnlySnapshot(function () use ($actor, $scope, $localityIds, $stationIds, $stationToLocality, $localityNames, $workerId, $dateFrom, $dateTo): array {
            $c = Capsule::connection('default');
            $schema = Capsule::schema('default');
            if (!$schema->hasTable('op_rh_personal')) {
                return $this->unavailable('workers_source_unavailable', 'El padrón institucional no está disponible.');
            }

            // Verify worker belongs to authorized scope before returning any data (strict fail-closed)
            $hasPuestoCol = $schema->hasColumn('op_rh_personal', 'puesto');
            $hasIdPuestoCol = $schema->hasColumn('op_rh_personal', 'id_puesto');
            $workerSelect = ['id', 'nombre_completo', 'no_colaborador', 'id_estacion', 'estado'];
            if ($hasPuestoCol) {
                $workerSelect[] = 'puesto';
            }
            if ($hasIdPuestoCol) {
                $workerSelect[] = 'id_puesto';
            }

            $workerRow = $c->table('op_rh_personal')
                ->where('id', $workerId)
                ->first($workerSelect);
            if ($workerRow === null) {
                return ['ok' => false, 'status' => 404, 'error' => ['code' => 'worker_not_found', 'message' => 'El colaborador no existe o no pertenece a tu alcance autorizado.']];
            }

            $adscriptionLocId = null;
            if ($schema->hasTable('op_rh_personal_localidad_version')) {
                $ver = $c->table('op_rh_personal_localidad_version')
                    ->where('worker_id', $workerId)
                    ->whereIn('workplace_id', $localityIds)
                    ->orderByDesc('valid_from_utc')
                    ->first(['workplace_id', 'valid_from_utc', 'valid_to_utc']);
                if ($ver !== null) {
                    $adscriptionLocId = (int) $ver->workplace_id;
                }
            }
            if ($adscriptionLocId === null) {
                $directStation = (int) ($workerRow->id_estacion ?? 0);
                if (isset($stationToLocality[$directStation])) {
                    $adscriptionLocId = $stationToLocality[$directStation];
                } elseif (in_array($directStation, $localityIds, true)) {
                    $adscriptionLocId = $directStation;
                }
            }
            if ($adscriptionLocId === null || !isset($localityNames[$adscriptionLocId])) {
                return ['ok' => false, 'status' => 403, 'error' => ['code' => 'worker_out_of_scope', 'message' => 'El colaborador no pertenece a las estaciones autorizadas en tu alcance.']];
            }

            $positionName = null;
            $rawPosition = $hasPuestoCol
                ? ($workerRow->puesto ?? null)
                : ($hasIdPuestoCol ? ($workerRow->id_puesto ?? null) : null);
            if ($rawPosition !== null && trim((string) $rawPosition) !== '') {
                if (is_numeric($rawPosition) && $schema->hasTable('op_rh_puestos')) {
                    $pos = $c->table('op_rh_puestos')->where('id', (int) $rawPosition)->first(['puesto']);
                    $positionName = $pos !== null ? trim((string) $pos->puesto) : null;
                } elseif (!is_numeric($rawPosition)) {
                    $positionName = trim((string) $rawPosition);
                }
            }

            $scopedSingle = $this->resolveScope($scope['workplaces'], $adscriptionLocId);
            $sourceAvailability = [];
            $sourceWarnings = [];

            // Optional Source 1: Raw punches (isolated so failure never collapses the whole labor file)
            $punchItems = [];
            try {
                $punches = $this->readAttendanceRecords($scopedSingle, $dateFrom, $dateTo, $workerId, null, null, 1, 100);
                if (!empty($punches['ok'])) {
                    $punchItems = $punches['data']['items'] ?? [];
                    $sourceAvailability['punches'] = ['available' => true, 'state' => self::STATE_NO_FINDINGS, 'message' => 'Fuente consultada correctamente.'];
                } else {
                    $msg = (string) ($punches['error']['message'] ?? 'Fuente de marcaciones no disponible.');
                    $sourceAvailability['punches'] = ['available' => false, 'state' => self::STATE_UNAVAILABLE, 'message' => $msg];
                    $sourceWarnings[] = ['source' => 'Registro de marcaciones', 'state' => self::STATE_UNAVAILABLE, 'state_label' => self::STATE_LABELS[self::STATE_UNAVAILABLE], 'detail' => $msg];
                }
            } catch (Throwable) {
                $msg = 'No fue posible consultar las marcaciones originales de este colaborador.';
                $sourceAvailability['punches'] = ['available' => false, 'state' => self::STATE_UNAVAILABLE, 'message' => $msg];
                $sourceWarnings[] = ['source' => 'Registro de marcaciones', 'state' => self::STATE_UNAVAILABLE, 'state_label' => self::STATE_LABELS[self::STATE_UNAVAILABLE], 'detail' => $msg];
            }

            // Optional Source 2: Journeys chain (isolated)
            $journeyItems = [];
            try {
                $journeys = $this->readJourneys($scopedSingle, $dateFrom, $dateTo, $workerId, null, 1, 100);
                if (!empty($journeys['ok'])) {
                    $journeyItems = $journeys['data']['items'] ?? [];
                    $sourceAvailability['journeys'] = ['available' => true, 'state' => self::STATE_NO_FINDINGS, 'message' => 'Fuente consultada correctamente.'];
                } else {
                    $msg = (string) ($journeys['error']['message'] ?? 'Fuente de jornadas persistidas no disponible.');
                    $sourceAvailability['journeys'] = ['available' => false, 'state' => self::STATE_UNAVAILABLE, 'message' => $msg];
                    $sourceWarnings[] = ['source' => 'Jornadas laborales persistidas', 'state' => self::STATE_UNAVAILABLE, 'state_label' => self::STATE_LABELS[self::STATE_UNAVAILABLE], 'detail' => $msg];
                }
            } catch (Throwable) {
                $msg = 'No fue posible consultar las jornadas laborales persistidas de este colaborador.';
                $sourceAvailability['journeys'] = ['available' => false, 'state' => self::STATE_UNAVAILABLE, 'message' => $msg];
                $sourceWarnings[] = ['source' => 'Jornadas laborales persistidas', 'state' => self::STATE_UNAVAILABLE, 'state_label' => self::STATE_LABELS[self::STATE_UNAVAILABLE], 'detail' => $msg];
            }

            // Optional Source 3: Incidences & revisions for worker in period (isolated)
            $incidences = [];
            try {
                if ($schema->hasTable('op_rh_v2_incidencias_maestro') && $schema->hasTable('op_rh_v2_incidencias_revisiones')) {
                    $mRows = $c->table('op_rh_v2_incidencias_maestro')
                        ->where('id_personal', $workerId)
                        ->where('id_localidad', $adscriptionLocId)
                        ->where('fecha_inicio_local', '<=', $dateTo)
                        ->where('fecha_fin_local', '>=', $dateFrom)
                        ->orderByDesc('fecha_inicio_local')
                        ->get(['id', 'uuid_incidencia', 'tipo_incidencia', 'fecha_inicio_local', 'fecha_fin_local', 'estado_actual', 'revision_actual']);
                    $mIds = $mRows->map(static fn(object $r): int => (int) $r->id)->all();
                    $revsByMaster = [];
                    if ($mIds !== []) {
                        $rRows = $c->table('op_rh_v2_incidencias_revisiones')
                            ->whereIn('id_incidencia_maestro', $mIds)
                            ->orderBy('revision_numero')
                            ->get(['id_incidencia_maestro', 'revision_numero', 'estado_revision', 'motivo', 'folio_evidencia', 'creado_at_utc']);
                        foreach ($rRows as $rr) {
                            $stRaw = (string) $rr->estado_revision;
                            $revsByMaster[(int) $rr->id_incidencia_maestro][] = [
                                'revision_number' => (int) $rr->revision_numero,
                                'status' => $stRaw,
                                'status_label' => self::translateTechnicalStatus($stRaw),
                                'reason' => $rr->motivo !== null ? (string) $rr->motivo : null,
                                'evidence_reference' => $rr->folio_evidencia !== null ? (string) $rr->folio_evidencia : null,
                                'created_at_local' => self::formatUtcToLocalDisplay((string) $rr->creado_at_utc, self::DEFAULT_TIMEZONE),
                            ];
                        }
                    }
                    foreach ($mRows as $mr) {
                        $catRaw = (string) $mr->tipo_incidencia;
                        $stRaw = (string) $mr->estado_actual;
                        $incidences[] = [
                            'uuid_incidencia' => (string) $mr->uuid_incidencia,
                            'category' => $catRaw,
                            'category_label' => self::translateIncidenceCategory($catRaw),
                            'period_display' => self::formatPeriodEsMx((string) $mr->fecha_inicio_local, (string) $mr->fecha_fin_local),
                            'current_status' => $stRaw,
                            'current_status_label' => self::translateTechnicalStatus($stRaw),
                            'revisions' => $revsByMaster[(int) $mr->id] ?? [],
                        ];
                    }
                    $sourceAvailability['incidences'] = ['available' => true, 'state' => self::STATE_NO_FINDINGS, 'message' => 'Fuente consultada correctamente.'];
                } else {
                    $sourceAvailability['incidences'] = ['available' => false, 'state' => self::STATE_UNAVAILABLE, 'message' => 'Fuente de incidencias no disponible en este entorno.'];
                    $sourceWarnings[] = ['source' => 'Incidencias administrativas', 'state' => self::STATE_UNAVAILABLE, 'state_label' => self::STATE_LABELS[self::STATE_UNAVAILABLE], 'detail' => 'Las tablas de incidencias no están disponibles en esta base de datos.'];
                }
            } catch (Throwable) {
                $msg = 'No fue posible consultar el historial de incidencias de este colaborador.';
                $sourceAvailability['incidences'] = ['available' => false, 'state' => self::STATE_UNAVAILABLE, 'message' => $msg];
                $sourceWarnings[] = ['source' => 'Incidencias administrativas', 'state' => self::STATE_UNAVAILABLE, 'state_label' => self::STATE_LABELS[self::STATE_UNAVAILABLE], 'detail' => $msg];
            }

            // Optional Source 4: Historical schedule assignments in period (real schema: valido_desde/valido_hasta + op_rh_v2_turnos_segmentos)
            $schedules = [];
            try {
                if ($schema->hasTable('op_rh_v2_turnos_asignaciones') && $schema->hasTable('op_rh_v2_turnos_plantillas')) {
                    $fromCol = $schema->hasColumn('op_rh_v2_turnos_asignaciones', 'valido_desde') ? 'valido_desde' : 'fecha_inicio';
                    $toCol = $schema->hasColumn('op_rh_v2_turnos_asignaciones', 'valido_hasta') ? 'valido_hasta' : 'fecha_fin';
                    $hasActiveCol = $schema->hasColumn('op_rh_v2_turnos_asignaciones', 'es_activo');
                    $hasTipoAsigCol = $schema->hasColumn('op_rh_v2_turnos_asignaciones', 'tipo_asignacion');
                    $hasDiaCol = $schema->hasColumn('op_rh_v2_turnos_asignaciones', 'dia_semana');
                    $hasLegacyTimes = $schema->hasColumn('op_rh_v2_turnos_plantillas', 'hora_entrada')
                        && $schema->hasColumn('op_rh_v2_turnos_plantillas', 'hora_salida');

                    $selectCols = [
                        'ta.id_plantilla',
                        'ta.' . $fromCol . ' as valid_from',
                        'ta.' . $toCol . ' as valid_to',
                        'tp.nombre as template_name',
                    ];
                    if ($hasTipoAsigCol) {
                        $selectCols[] = 'ta.tipo_asignacion';
                    }
                    if ($hasDiaCol) {
                        $selectCols[] = 'ta.dia_semana';
                    }
                    if ($hasLegacyTimes) {
                        $selectCols[] = 'tp.hora_entrada';
                        $selectCols[] = 'tp.hora_salida';
                    }

                    $sq = $c->table('op_rh_v2_turnos_asignaciones as ta')
                        ->leftJoin('op_rh_v2_turnos_plantillas as tp', 'tp.id', '=', 'ta.id_plantilla')
                        ->where('ta.id_personal', $workerId)
                        ->where('ta.' . $fromCol, '<=', $dateTo)
                        ->where(static function ($q) use ($toCol, $dateFrom): void {
                            $q->whereNull('ta.' . $toCol)->orWhere('ta.' . $toCol, '>=', $dateFrom);
                        });
                    if ($hasActiveCol) {
                        $sq->where('ta.es_activo', 1);
                    }
                    $sRows = $sq->orderByDesc('ta.' . $fromCol)->limit(50)->get($selectCols);

                    // Batch resolve shift windows from op_rh_v2_turnos_segmentos (zero N+1)
                    $windowsByTemplate = [];
                    if (!$hasLegacyTimes && $schema->hasTable('op_rh_v2_turnos_segmentos')) {
                        $templateIds = array_values(array_unique(array_filter(
                            $sRows->map(static fn(object $r): int => (int) ($r->id_plantilla ?? 0))->all(),
                            static fn(int $id): bool => $id > 0
                        )));
                        if ($templateIds !== []) {
                            $segRows = $c->table('op_rh_v2_turnos_segmentos')
                                ->whereIn('id_plantilla', $templateIds)
                                ->orderBy('ordinal')
                                ->get(['id_plantilla', 'tipo_segmento', 'hora_inicio_local', 'hora_fin_local']);
                            foreach ($segRows as $sg) {
                                $tid = (int) $sg->id_plantilla;
                                $hi = substr((string) ($sg->hora_inicio_local ?? ''), 0, 5);
                                $hf = substr((string) ($sg->hora_fin_local ?? ''), 0, 5);
                                if ($hi !== '' && $hf !== '') {
                                    $windowsByTemplate[$tid][] = $hi . '–' . $hf;
                                }
                            }
                        }
                    }

                    $dayLabels = [1 => 'Lun', 2 => 'Mar', 3 => 'Mié', 4 => 'Jue', 5 => 'Vie', 6 => 'Sáb', 7 => 'Dom'];
                    foreach ($sRows as $sr) {
                        $tid = (int) ($sr->id_plantilla ?? 0);
                        $tipoAsig = $hasTipoAsigCol ? strtoupper(trim((string) ($sr->tipo_asignacion ?? ''))) : '';
                        $diaNum = $hasDiaCol && $sr->dia_semana !== null ? (int) $sr->dia_semana : null;
                        if ($tipoAsig === 'REST' || $tipoAsig === 'DESCANSO') {
                            $tplName = 'Descanso programado';
                            $winText = 'Sin turno laboral';
                        } else {
                            $tplName = trim((string) ($sr->template_name ?? '')) ?: 'Turno asignado';
                            if ($hasLegacyTimes && !empty($sr->hora_entrada) && !empty($sr->hora_salida)) {
                                $winText = substr((string) $sr->hora_entrada, 0, 5) . '–' . substr((string) $sr->hora_salida, 0, 5);
                            } elseif (!empty($windowsByTemplate[$tid])) {
                                $winText = implode(' / ', $windowsByTemplate[$tid]);
                            } else {
                                $winText = 'Horario no detallado';
                            }
                        }
                        if ($diaNum !== null && isset($dayLabels[$diaNum])) {
                            $tplName .= ' · ' . $dayLabels[$diaNum];
                        }
                        $schedules[] = [
                            'template_name' => $tplName,
                            'schedule_window' => $winText,
                            'valid_from' => self::formatCivilDateEsMx((string) $sr->valid_from) ?? (string) $sr->valid_from,
                            'valid_to' => $sr->valid_to !== null ? (self::formatCivilDateEsMx((string) $sr->valid_to) ?? (string) $sr->valid_to) : 'Vigente',
                        ];
                    }
                    $sourceAvailability['schedules'] = ['available' => true, 'state' => self::STATE_NO_FINDINGS, 'message' => 'Fuente consultada correctamente.'];
                } else {
                    $sourceAvailability['schedules'] = ['available' => false, 'state' => self::STATE_UNAVAILABLE, 'message' => 'Fuente de programación de turnos no disponible en este entorno.'];
                }
            } catch (Throwable) {
                $msg = 'No fue posible consultar las asignaciones de horarios de este colaborador.';
                $sourceAvailability['schedules'] = ['available' => false, 'state' => self::STATE_UNAVAILABLE, 'message' => $msg];
                $sourceWarnings[] = ['source' => 'Programación de horarios', 'state' => self::STATE_UNAVAILABLE, 'state_label' => self::STATE_LABELS[self::STATE_UNAVAILABLE], 'detail' => $msg];
            }

            // Optional Source 5: Non-monetary payroll reference ONLY via ChecadorPayrollComparisonReadService double ACL
            $payrollReference = [
                'state' => self::STATE_UNAVAILABLE,
                'state_label' => self::STATE_LABELS[self::STATE_UNAVAILABLE],
                'message' => 'Referencia de nómina no disponible o restringida por doble autorización de Recursos Humanos.',
                'receipts_count' => null,
            ];
            try {
                if ($this->payrollComparisonReader !== null) {
                    $pr = ($this->payrollComparisonReader)($actor, $adscriptionLocId, $workerId, $dateFrom, $dateTo);
                } else {
                    $svc = new ChecadorPayrollComparisonReadService();
                    $auth = $svc->authorization($adscriptionLocId);
                    $pr = !empty($auth['allowed'])
                        ? ['ok' => true, 'authorized' => true, 'message' => 'Doble autorización acreditada; consulta de referencias no monetarias disponible en Comparación con Nómina (sin importes).']
                        : ['ok' => false, 'authorized' => false, 'message' => 'Sin doble autorización de Checador + Recursos Humanos para referencias de nómina.'];
                }
                if (!empty($pr['authorized'])) {
                    $payrollReference = [
                        'state' => self::STATE_PENDING_VALIDATION,
                        'state_label' => 'Referencia no monetaria autorizada',
                        'message' => (string) ($pr['message'] ?? 'Disponible sin importes de nómina.'),
                        'receipts_count' => isset($pr['receipts_count']) ? (int) $pr['receipts_count'] : null,
                    ];
                }
                $sourceAvailability['payroll_reference'] = ['available' => !empty($pr['authorized']), 'state' => $payrollReference['state'], 'message' => $payrollReference['message']];
            } catch (Throwable) {
                $sourceAvailability['payroll_reference'] = ['available' => false, 'state' => self::STATE_UNAVAILABLE, 'message' => $payrollReference['message']];
            }

            // Only compute outside-schedule minutes when persisted journey calculations exist;
            // NEVER report 0.0 h when 0 journeys or zero persisted calculations exist (prevent false zero).
            $outsideMinutes = null;
            $calculatedOutsideJourneys = 0;
            if (!empty($sourceAvailability['journeys']['available']) && $journeyItems !== []) {
                $sumOutside = 0.0;
                foreach ($journeyItems as $jItem) {
                    $val = $jItem['chain']['outside_schedule_minutes'] ?? null;
                    if ($val !== null) {
                        $sumOutside += (float) $val;
                        $calculatedOutsideJourneys++;
                    }
                }
                if ($calculatedOutsideJourneys > 0) {
                    $outsideMinutes = round($sumOutside, 1);
                }
            }
            $outsideMinutesState = $outsideMinutes === null
                ? self::STATE_INSUFFICIENT
                : ($outsideMinutes > 0 ? self::STATE_REVIEW_REQUIRED : self::STATE_NO_FINDINGS);
            $outsideMinutesDisplay = $outsideMinutes === null
                ? 'Tiempo fuera de horario: No determinado'
                : ('Tiempo fuera de horario: ' . number_format($outsideMinutes / 60, 1, '.', ',') . ' h');

            return $this->envelope([
                'worker' => [
                    'worker_id' => $workerId,
                    'full_name' => trim((string) $workerRow->nombre_completo) ?: 'Nombre no disponible',
                    'employee_number' => self::sanitizeEmployeeNumber($workerRow->no_colaborador ?? null),
                    'position_name' => $positionName ?: 'Sin puesto asignado',
                    'workplace_id' => $adscriptionLocId,
                    'workplace_name' => $localityNames[$adscriptionLocId],
                    'active' => (int) ($workerRow->estado ?? 0) === 1,
                ],
                'period_display' => self::formatPeriodEsMx($dateFrom, $dateTo),
                'worker_filter_applied' => true,
                'filter_scope_note' => 'Expediente individual acotado exclusivamente al colaborador autorizado seleccionado y al periodo consultado.',
                'schedules' => $schedules,
                'punches' => $punchItems,
                'journeys' => $journeyItems,
                'incidences' => $incidences,
                'outside_schedule_minutes_total' => $outsideMinutes,
                'outside_schedule_calculated_journeys' => $calculatedOutsideJourneys,
                'outside_schedule_minutes_state' => $outsideMinutesState,
                'outside_schedule_minutes_display' => $outsideMinutesDisplay,
                'payroll_reference' => $payrollReference,
                'source_availability' => $sourceAvailability,
                'source_warnings' => $sourceWarnings,
                'missing_evidence' => [
                    [
                        'title' => 'Jornada pactada individual estructurada',
                        'state' => self::STATE_UNAVAILABLE,
                        'state_label' => self::STATE_LABELS[self::STATE_UNAVAILABLE],
                        'detail' => 'No existe fuente estructurada de horas contratadas individuales por colaborador en la base de datos.',
                    ],
                    [
                        'title' => 'Acuerdo trabajador–empleador sobre registro electrónico (LFT Art. 132 fr. XXXIV)',
                        'state' => self::STATE_PENDING_VALIDATION,
                        'state_label' => self::STATE_LABELS[self::STATE_PENDING_VALIDATION],
                        'detail' => 'Sin evidencia estructurada ni tipificada del acuerdo en el sistema; no se incorporan documentos personales ajenos a la finalidad de Auditoría.',
                    ],
                    [
                        'title' => 'Exportación probatoria estructurada',
                        'state' => self::STATE_NOT_APPLICABLE,
                        'state_label' => 'Fuera de alcance en esta fase',
                        'detail' => 'La exportación probatoria auditada (PDF/JSON con manifiesto) se habilitará en una fase posterior autorizada.',
                    ],
                ],
            ]);
        });
    }

    /**
     * Tab 8 — Integridad y privacidad.
     * Strictly separated into:
     * A) Observable technical controls (live SQL counts — NEVER hardcoded constants!).
     * B) Independent verifications (HMAC CLI verifier undeployed -> pending validation).
     * C) Legal & documentary requirements (LFT 132-XXXIV, LFPDPPP 2025/SABG, ARCO, retention, Legal Hold, NOM-151).
     *
     * @param array<string, mixed> $scope
     * @return array<string, mixed>
     */
    public function readIntegrityAndPrivacy(array $scope, string $dateFrom, string $dateTo): array
    {
        $stationIds = $scope['station_ids'] ?? [];
        [$utcFrom, $utcToExclusive] = self::utcWindowForCivilDates($dateFrom, $dateTo, self::DEFAULT_TIMEZONE);

        return $this->runReadOnlySnapshot(function () use ($stationIds, $utcFrom, $utcToExclusive, $dateFrom, $dateTo): array {
            $c = Capsule::connection('default');
            $schema = Capsule::schema('default');

            // A1. Live punch seal & integrity version stats (never hardcoded!)
            $sealStats = [
                'available' => false,
                'total_queried' => null,
                'with_seal' => null,
                'without_seal' => null,
                'versions' => [],
            ];
            if ($schema->hasTable('op_rh_v2_marcaciones_crudas')) {
                $sealStats['available'] = true;
                if ($stationIds !== []) {
                    $agg = $c->table('op_rh_v2_marcaciones_crudas')
                        ->whereIn('id_estacion_resuelta', $stationIds)
                        ->where('ocurrido_at_utc', '>=', $utcFrom)
                        ->where('ocurrido_at_utc', '<', $utcToExclusive)
                        ->selectRaw(
                            "COUNT(*) as total,
                             SUM(CASE WHEN integrity_seal IS NOT NULL AND TRIM(integrity_seal) <> '' THEN 1 ELSE 0 END) as with_seal,
                             SUM(CASE WHEN integrity_seal IS NULL OR TRIM(integrity_seal) = '' THEN 1 ELSE 0 END) as without_seal"
                        )->first();
                    $sealStats['total_queried'] = (int) ($agg->total ?? 0);
                    $sealStats['with_seal'] = (int) ($agg->with_seal ?? 0);
                    $sealStats['without_seal'] = (int) ($agg->without_seal ?? 0);

                    $verRows = $c->table('op_rh_v2_marcaciones_crudas')
                        ->whereIn('id_estacion_resuelta', $stationIds)
                        ->where('ocurrido_at_utc', '>=', $utcFrom)
                        ->where('ocurrido_at_utc', '<', $utcToExclusive)
                        ->groupBy('integrity_version')
                        ->selectRaw("COALESCE(integrity_version, 'Sin versión') as ver, COUNT(*) as cnt")
                        ->get();
                    foreach ($verRows as $vr) {
                        $sealStats['versions'][] = ['version' => (string) $vr->ver, 'count' => (int) $vr->cnt];
                    }
                } else {
                    $sealStats['total_queried'] = 0;
                    $sealStats['with_seal'] = 0;
                    $sealStats['without_seal'] = 0;
                }
            }

            // A2. Live SQL immutability trigger inspection (never hardcoded to 10!)
            $sqlTriggers = [
                'available' => false,
                'count' => null,
                'tables_protected' => [],
                'm06_revisions_protected' => false,
                'note' => 'No fue posible consultar information_schema.TRIGGERS en esta conexión.',
            ];
            try {
                $driver = $c->getDriverName();
                if (in_array($driver, ['mysql', 'mariadb'], true)) {
                    $trRows = $c->select(
                        "SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE, EVENT_MANIPULATION
                         FROM information_schema.TRIGGERS
                         WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE LIKE 'op_rh_v2_%'
                         ORDER BY EVENT_OBJECT_TABLE, EVENT_MANIPULATION"
                    );
                    $tablesMap = [];
                    foreach ($trRows as $tr) {
                        $tbl = (string) $tr->EVENT_OBJECT_TABLE;
                        $tablesMap[$tbl][] = (string) $tr->EVENT_MANIPULATION;
                    }
                    $sqlTriggers = [
                        'available' => true,
                        'count' => count($trRows),
                        'tables_with_triggers_count' => count($tablesMap),
                        'tables_protected' => array_keys($tablesMap),
                        'm06_revisions_protected' => isset($tablesMap['op_rh_v2_incidencias_revisiones']),
                        'note' => 'Conteo dinámico de disparadores observados en este entorno; el conteo por sí solo no acredita inmutabilidad integral sin verificación técnica independiente.',
                    ];
                } else {
                    $sqlTriggers['note'] = 'Inspección de disparadores de base de datos disponible únicamente en MariaDB/MySQL.';
                }
            } catch (Throwable) {
                // Fail closed gracefully
            }

            // A3. Biometric grants metadata (NEVER querying templates!)
            $biometricGrants = ['available' => false, 'active' => null, 'revoked' => null];
            if ($schema->hasTable('op_rh_v2_device_biometric_grants')) {
                $biometricGrants['available'] = true;
                if ($stationIds !== []) {
                    $bgAgg = $c->table('op_rh_v2_device_biometric_grants')
                        ->whereIn('id_estacion', $stationIds)
                        ->selectRaw("SUM(CASE WHEN activo = 1 AND revocado_at_utc IS NULL THEN 1 ELSE 0 END) as active_cnt, SUM(CASE WHEN activo = 0 OR revocado_at_utc IS NOT NULL THEN 1 ELSE 0 END) as revoked_cnt")
                        ->first();
                    $biometricGrants['active'] = (int) ($bgAgg->active_cnt ?? 0);
                    $biometricGrants['revoked'] = (int) ($bgAgg->revoked_cnt ?? 0);
                } else {
                    $biometricGrants['active'] = 0;
                    $biometricGrants['revoked'] = 0;
                }
            }

            // A4. Device temporal status summary (distinguishing latest historical vs period)
            $clockIssues = 0;
            $clockReportedTotal = 0;
            $clockPeriodTotal = 0;
            if ($schema->hasTable('op_rh_v2_dispositivo_telemetria') && $schema->hasTable('op_rh_v2_dispositivos') && $stationIds !== []) {
                $devIds = $c->table('op_rh_v2_dispositivos')->whereIn('id_estacion', $stationIds)->pluck('id')->all();
                if ($devIds !== []) {
                    $tRows = $c->table('op_rh_v2_dispositivo_telemetria')
                        ->whereIn('id_dispositivo', $devIds)
                        ->orderByDesc('server_received_at_utc')
                        ->get(['id_dispositivo', 'clock_status', 'server_received_at_utc']);
                    $seen = [];
                    foreach ($tRows as $tr) {
                        $did = (int) $tr->id_dispositivo;
                        $rcv = (string) ($tr->server_received_at_utc ?? '');
                        if ($rcv !== '' && strcmp($rcv, $utcFrom) >= 0 && strcmp($rcv, $utcToExclusive) < 0) {
                            $clockPeriodTotal++;
                        }
                        if (isset($seen[$did])) continue;
                        $seen[$did] = true;
                        $clockReportedTotal++;
                        if ($tr->clock_status !== null && (string) $tr->clock_status !== 'SYNCED') {
                            $clockIssues++;
                        }
                    }
                }
            }

            return $this->envelope([
                'period_display' => self::formatPeriodEsMx($dateFrom, $dateTo),
                'worker_filter_applied' => false,
                'filter_scope_note' => 'Controles de integridad, disparadores y requisitos normativos de alcance por estación/red (no filtrados por colaborador individual).',
                'section_a_technical_controls' => [
                    'punches_seal_stats' => $sealStats,
                    'sql_immutability_triggers' => $sqlTriggers,
                    'immutability_verification_note' => 'Un conteo de disparadores observados no acredita por sí solo inmutabilidad integral ni cubre tablas sin protección activa; las revisiones de incidencias no se declaran inmutables a nivel de base de datos mientras no exista control verificado.',
                    'm06_history_limitation' => 'Las revisiones de incidencias no se declaran inmutables a nivel de base de datos mientras no existan controles acreditados en el entorno activo; además, las fechas anteriores corregidas no se reconstruyen si no están almacenadas.',
                    'biometric_grants_metadata' => $biometricGrants,
                    'biometric_protection_guarantee' => 'Las consultas y respuestas del módulo Auditoría no consultan, muestran ni exportan plantillas biométricas, contraseñas, PIN en claro, tokens ni llaves criptográficas.',
                    'device_clock_summary' => [
                        'devices_with_telemetry' => $clockReportedTotal,
                        'telemetry_in_selected_period' => $clockPeriodTotal,
                        'devices_with_non_synced_clock' => $clockIssues,
                        'note' => 'El estado «Sincronización reportada» proviene de telemetría autodeclarada del lector (puede ser evidencia histórica) y no sustituye una verificación independiente de reloj.',
                    ],
                ],
                'section_b_independent_verifications' => [
                    [
                        'title' => 'Validez criptográfica individual de sellos de integridad',
                        'state' => self::STATE_PENDING_VALIDATION,
                        'state_label' => self::STATE_LABELS[self::STATE_PENDING_VALIDATION],
                        'detail' => 'El verificador criptográfico independiente permanece sin desplegar. El módulo Auditoría no ejecuta el verificador ni accede a llaves criptográficas de firma; la presencia de un sello almacenado no acredita validez criptográfica.',
                        'technical_detail' => 'Sello HMAC-SHA256 almacenado en marcaciones originales; pendiente verificación externa con verificador CLI.',
                    ],
                    [
                        'title' => 'Equivalencia jurídica del sello criptográfico frente a e.firma y NOM-151-SCFI-2016',
                        'state' => self::STATE_NOT_APPLICABLE,
                        'state_label' => 'No equivalente',
                        'detail' => 'Un sello de integridad criptográfica interno NO equivale a firma electrónica certificada ni a una constancia de conservación NOM-151-SCFI-2016 emitida por un Prestador de Servicios de Certificación (PSC).',
                        'technical_detail' => 'HMAC interno ≠ constancia NOM-151-SCFI-2016.',
                    ],
                    [
                        'title' => 'Conservación inmutable independiente (repositorio de solo escritura / PSC NOM-151)',
                        'state' => self::STATE_UNAVAILABLE,
                        'state_label' => self::STATE_LABELS[self::STATE_UNAVAILABLE],
                        'detail' => 'Evaluación de aplicabilidad NOM-151: no obligatoria expresamente por la LFT actual, pero recomendada para evaluación jurídica y de costo-beneficio en cierres periódicos y acuerdos Art. 132 fr. XXXIV.',
                        'technical_detail' => 'Almacenamiento WORM externo o sellado PSC NOM-151 no implementado en esta fase.',
                    ],
                ],
                'section_c_legal_documentary_requirements' => [
                    [
                        'title' => 'Acuerdo trabajador–empleador sobre registro electrónico (LFT Art. 132 fr. XXXIV)',
                        'state' => self::STATE_PENDING_VALIDATION,
                        'state_label' => self::STATE_LABELS[self::STATE_PENDING_VALIDATION],
                        'detail' => 'Condición legal para valor probatorio pleno (exigibilidad plena prevista a partir del 01/01/2027). Pendiente formalización documental y fuente estructurada.',
                    ],
                    [
                        'title' => 'Aviso de Privacidad integral y simplificado (LFPDPPP 2025 · SABG)',
                        'state' => self::STATE_PENDING_VALIDATION,
                        'state_label' => self::STATE_LABELS[self::STATE_PENDING_VALIDATION],
                        'detail' => 'Sujeto a la base jurídica aplicable y excepciones previstas por la LFPDPPP vigente (DOF 20/03/2025, ref. 14/11/2025) ante la Secretaría Anticorrupción y Buen Gobierno. Aplica también al tratamiento de datos reales en entornos previos a producción.',
                    ],
                    [
                        'title' => 'Base jurídica y consentimiento expreso para datos biométricos',
                        'state' => self::STATE_PENDING_VALIDATION,
                        'state_label' => self::STATE_LABELS[self::STATE_PENDING_VALIDATION],
                        'detail' => 'Sujeto a la base jurídica y excepciones legales aplicables bajo la LFPDPPP. El consentimiento sobre datos personales biométricos es jurídicamente distinto e independiente del acuerdo laboral sobre registro electrónico (LFT Art. 132 fr. XXXIV).',
                    ],
                    [
                        'title' => 'Política de conservación documental y preservación por requerimiento legal (LFT Arts. 804–805)',
                        'state' => self::STATE_PENDING_VALIDATION,
                        'state_label' => self::STATE_LABELS[self::STATE_PENDING_VALIDATION],
                        'detail' => 'Pendiente aprobación jurídica formal de plazos de conservación y bloqueo ante inspecciones o controversias (Legal Hold); no existe eliminación automática de evidencia.',
                    ],
                    [
                        'title' => 'Procedimientos de Derechos ARCO y registro de vulneraciones',
                        'state' => self::STATE_UNAVAILABLE,
                        'state_label' => self::STATE_LABELS[self::STATE_UNAVAILABLE],
                        'detail' => 'Requiere procedimiento institucional formalizado ante Oficial de Privacidad/Jurídico (plazos legales de 20 días para respuesta y 15 días para efectividad).',
                    ],
                ],
            ]);
        });
    }

    /**
     * Execute a strictly read-only snapshot transaction on MariaDB/MySQL (safe fallback on SQLite).
     * Reuses the active READ ONLY transaction when called recursively (e.g. from readLaborFile).
     *
     * @param callable():array<string,mixed> $callback
     * @return array<string,mixed>
     */
    private function runReadOnlySnapshot(callable $callback): array
    {
        try {
            $c = Capsule::connection('default');
            $driver = $c->getDriverName();
            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                if ($this->readOnlyTxDepth > 0) {
                    $this->readOnlyTxDepth++;
                    try {
                        return $callback();
                    } finally {
                        $this->readOnlyTxDepth--;
                    }
                }
                $pdo = $c->getPdo();
                if ($pdo->inTransaction()) {
                    return $callback();
                }
                $pdo->exec('SET TRANSACTION READ ONLY');
                $pdo->beginTransaction();
                $this->readOnlyTxDepth = 1;
                try {
                    $result = $callback();
                    $pdo->commit();
                    return $result;
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $e;
                } finally {
                    $this->readOnlyTxDepth = 0;
                }
            }
            return $callback();
        } catch (Throwable) {
            return $this->unavailable('audit_sql_read_failed', 'No fue posible consultar las fuentes institucionales de auditoría en este momento.');
        }
    }

    /** @return array{ok:true,status:200,data:array<string,mixed>} */
    private function envelope(array $data): array
    {
        $nowUtc = ($this->clock)();
        $utcStr = $nowUtc->format('Y-m-d H:i:s');
        $data['refreshed_at_utc'] = $utcStr;
        $data['refreshed_at_local'] = self::formatUtcToLocalDisplay($utcStr, self::DEFAULT_TIMEZONE);
        return ['ok' => true, 'status' => 200, 'data' => $data];
    }

    /** @return array{ok:false,status:int,error:array{code:string,message:string}} */
    private function unavailable(string $code, string $message, int $status = 503): array
    {
        return ['ok' => false, 'status' => $status, 'error' => ['code' => $code, 'message' => $message]];
    }

    /** @return array{value:?int,label:string,source:string,state:string,state_label:string} */
    private static function kpi(?int $value, string $label, string $source): array
    {
        $available = $value !== null;
        return [
            'value' => $value,
            'label' => $label,
            'source' => $source,
            'state' => $available ? self::STATE_NO_FINDINGS : self::STATE_UNAVAILABLE,
            'state_label' => $available ? 'Dato observado' : self::STATE_LABELS[self::STATE_UNAVAILABLE],
        ];
    }

    /**
     * Canonical journey deduplication & effective revision resolver (§4 & §5).
     * Identity = op_rh_v2_jornadas_programadas.id; effective pairing = MAX(revision_numero);
     * effective calculation = MAX(revision_numero) linked to effective pairing (or per journey when pairing is null).
     * Never sums historical calculation revisions.
     *
     * @param list<int> $stationIds
     * @return array{
     *   items:list<array<string,mixed>>,
     *   stats:array{
     *     unique_journeys:int,
     *     with_effective_calculation:int,
     *     calculated_valid:int,
     *     pending_sync:int,
     *     incomplete:int,
     *     provisional:int,
     *     non_definitive_total:int,
     *     without_calculation:int,
     *     historical_calculation_revisions:int
     *   }
     * }
     */
    private function resolveEffectiveJourneys(
        mixed $c,
        mixed $schema,
        array $stationIds,
        string $dateFrom,
        string $dateTo,
        ?int $workerId = null
    ): array {
        $emptyStats = [
            'unique_journeys' => 0,
            'with_effective_calculation' => 0,
            'calculated_valid' => 0,
            'definitive' => 0,
            'pending_sync' => 0,
            'incomplete' => 0,
            'provisional' => 0,
            'non_definitive_total' => 0,
            'without_calculation' => 0,
            'historical_calculation_revisions' => 0,
        ];
        if ($stationIds === []) {
            return ['items' => [], 'stats' => $emptyStats];
        }

        $hasJourneysTable = $schema->hasTable('op_rh_v2_jornadas_programadas');
        $hasCalcsTable = $schema->hasTable('op_rh_v2_calculos_jornada');
        $hasPairingsTable = $schema->hasTable('op_rh_v2_pareos_jornada');

        $journeysById = [];
        if ($hasJourneysTable) {
            $jq = $c->table('op_rh_v2_jornadas_programadas')
                ->whereIn('id_estacion', $stationIds)
                ->whereBetween('fecha_jornada_local', [$dateFrom, $dateTo]);
            if ($workerId !== null) {
                $jq->where('id_personal', $workerId);
            }
            foreach ($jq->get(['id', 'id_personal', 'id_estacion', 'fecha_jornada_local', 'tipo_jornada']) as $jr) {
                $journeysById[(int) $jr->id] = $jr;
            }
        }

        $calcRowsAll = [];
        if ($hasCalcsTable) {
            $cq = $c->table('op_rh_v2_calculos_jornada')
                ->whereIn('id_estacion', $stationIds)
                ->whereBetween('fecha_jornada_local', [$dateFrom, $dateTo]);
            if ($workerId !== null) {
                $cq->where('id_personal', $workerId);
            }
            $calcRowsAll = $cq->get([
                'id', 'id_jornada_programada', 'id_pareo_jornada', 'id_personal', 'id_estacion',
                'fecha_jornada_local', 'revision_numero', 'estado_calculo',
                'segundos_programados_totales', 'segundos_trabajados_totales', 'segundos_candidatos_fuera_horario',
            ])->all();
        }

        $calcsByJourney = [];
        foreach ($calcRowsAll as $cr) {
            $jid = (int) $cr->id_jornada_programada;
            $calcsByJourney[$jid][] = $cr;
            // Support minimal fixtures where op_rh_v2_calculos_jornada exists without matching op_rh_v2_jornadas_programadas row
            if (!isset($journeysById[$jid]) && !$hasJourneysTable) {
                $journeysById[$jid] = (object) [
                    'id' => $jid,
                    'id_personal' => (int) $cr->id_personal,
                    'id_estacion' => (int) $cr->id_estacion,
                    'fecha_jornada_local' => (string) $cr->fecha_jornada_local,
                    'tipo_jornada' => null,
                ];
            }
        }

        $journeyIds = array_keys($journeysById);
        $pairingsByJourney = [];
        if ($journeyIds !== [] && $hasPairingsTable) {
            foreach ($c->table('op_rh_v2_pareos_jornada')
                ->whereIn('id_jornada_programada', $journeyIds)
                ->get(['id', 'id_jornada_programada', 'revision_numero', 'estado_completitud_l2', 'estado_pareo']) as $pr) {
                $pairingsByJourney[(int) $pr->id_jornada_programada][] = $pr;
            }
        }

        $items = [];
        $stats = $emptyStats;
        $stats['unique_journeys'] = count($journeysById);
        $stats['historical_calculation_revisions'] = count($calcRowsAll);

        foreach ($journeysById as $jid => $jr) {
            $effectivePairing = self::pickEffectiveRevision($pairingsByJourney[$jid] ?? []);
            $effectiveCalc = self::pickEffectiveCalculation(
                $calcsByJourney[$jid] ?? [],
                $effectivePairing !== null ? (int) $effectivePairing->id : null
            );

            $calcSt = $effectiveCalc !== null ? strtoupper(trim((string) ($effectiveCalc->estado_calculo ?? ''))) : '';
            $pairSt = $effectivePairing !== null ? strtoupper(trim((string) ($effectivePairing->estado_pareo ?? ''))) : '';
            $l2St = $effectivePairing !== null ? strtoupper(trim((string) ($effectivePairing->estado_completitud_l2 ?? ''))) : '';

            $isPendingSync = str_contains($calcSt, 'PENDING_SYNC')
                || str_contains($pairSt, 'PENDING_SYNC')
                || ($l2St !== '' && str_contains($l2St, 'PENDING'));
            $isIncomplete = str_contains($calcSt, 'INCOMPLETE')
                || str_contains($calcSt, 'PARTIAL')
                || str_contains($calcSt, 'AMBIGUOUS')
                || str_contains($pairSt, 'INCOMPLETE')
                || str_contains($pairSt, 'MISSING')
                || str_contains($pairSt, 'SINGLE');
            $l2Verified = $effectivePairing === null
                ? true
                : in_array($l2St, ['COMPLETE', 'VERIFIED', 'SUFFICIENT'], true);
            $isProvisional = str_contains($calcSt, 'PROVISIONAL')
                || ($effectiveCalc !== null && $effectivePairing !== null && !$l2Verified);
            $hasUsableMetrics = self::hasEffectiveCalculatedMetrics($effectiveCalc);

            if ($effectiveCalc === null) {
                $stats['without_calculation']++;
            } else {
                $stats['with_effective_calculation']++;
            }
            if ($hasUsableMetrics && !$isPendingSync) {
                $stats['calculated_valid']++;
                if (!$isIncomplete && !$isProvisional && $l2Verified) {
                    $stats['definitive']++;
                }
            }
            if ($isPendingSync) {
                $stats['pending_sync']++;
            }
            if ($isIncomplete) {
                $stats['incomplete']++;
            }
            if ($isProvisional) {
                $stats['provisional']++;
            }
            if ($effectiveCalc !== null && ($isPendingSync || $isIncomplete || $isProvisional)) {
                $stats['non_definitive_total']++;
            }

            $items[] = [
                'journey_id' => $jid,
                'worker_id' => (int) $jr->id_personal,
                'station_id' => (int) $jr->id_estacion,
                'labor_date' => (string) $jr->fecha_jornada_local,
                'schedule_type' => $jr->tipo_jornada !== null ? (string) $jr->tipo_jornada : null,
                'pairing' => $effectivePairing,
                'calc' => $effectiveCalc,
                'has_usable_metrics' => $hasUsableMetrics,
                'is_pending_sync' => $isPendingSync,
                'is_incomplete' => $isIncomplete,
                'is_provisional' => $isProvisional,
            ];
        }

        return ['items' => $items, 'stats' => $stats];
    }

    /**
     * Select canonical effective revision by highest revision_numero (tie-breaker: highest id).
     *
     * @param list<object> $revisions
     */
    private static function pickEffectiveRevision(array $revisions): ?object
    {
        $best = null;
        foreach ($revisions as $rev) {
            if ($best === null) {
                $best = $rev;
                continue;
            }
            $rNum = (int) ($rev->revision_numero ?? 0);
            $bNum = (int) ($best->revision_numero ?? 0);
            if ($rNum > $bNum || ($rNum === $bNum && (int) ($rev->id ?? 0) > (int) ($best->id ?? 0))) {
                $best = $rev;
            }
        }
        return $best;
    }

    /**
     * Select canonical effective calculation linked to the effective pairing (MAX(revision_numero));
     * falls back to MAX(revision_numero) for the journey when pairing linkage is absent in minimal fixtures.
     *
     * @param list<object> $calculations
     */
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

    /**
     * Select canonical effective administrative evaluation linked to effective calculation (MAX(revision_numero)).
     *
     * @param list<object> $evaluations
     */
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

    /**
     * Determine whether a persisted calculation row carries usable computed time metrics
     * (never treats PENDING_SYNC / PENDING_SYNC_COMPLETION / UNPAIRED / NO_PUNCHES zero-placeholders as valid 0.0 h).
     */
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
        // Provisional/partial calculations are usable for partial observations only when worked seconds were explicitly computed (>0)
        return $calc->segundos_trabajados_totales !== null && (int) $calc->segundos_trabajados_totales > 0;
    }

    /**
     * Shared Level 2 delivery verification window resolver (§6).
     * Ensures 100% consistency between Executive Summary and Devices tab by filtering in-period vs historical
     * directly in SQL using canonical half-open interval overlap [window_from_utc, window_to_utc) ∩ [utcFrom, utcToExclusive):
     *   in-period:  window_to_utc > utcFrom AND window_from_utc < utcToExclusive (excludes contiguous prior window ending at utcFrom!)
     *   historical: window_to_utc <= utcFrom OR window_from_utc >= utcToExclusive
     * Deduplicates re-evaluations of the same (station, window_from_utc, window_to_utc) keeping latest (evaluated_at_utc DESC, id DESC),
     * normalizes NULL/empty states to UNKNOWN (never satisfactory), and separates delivery_completeness from operational_coverage.
     *
     * @param list<int> $stationIds
     * @param array<int,int> $stationToLocality
     * @param array<int,string> $localityNames
     * @return array<string,mixed>
     */
    private function resolveLevel2WindowEvaluations(
        mixed $c,
        mixed $schema,
        array $stationIds,
        array $stationToLocality,
        array $localityNames,
        string $utcFrom,
        string $utcToExclusive
    ): array {
        $empty = [
            'in_period_windows' => [],
            'historical_windows' => [],
            'in_period_unique_count' => 0,
            'in_period_total_revisions' => 0,
            'in_period_delivery_incomplete_count' => 0,
            'in_period_delivery_null_or_unknown_count' => 0,
            'in_period_coverage_incomplete_count' => 0,
            'in_period_coverage_null_or_unknown_count' => 0,
            'in_period_window_non_verified_count' => 0,
            'historical_unique_total' => 0,
            'historical_total_revisions' => 0,
            'in_period_unique_by_station' => [],
            'total_unique_by_station' => [],
        ];
        if ($stationIds === [] || !$schema->hasTable('op_rh_v2_level2_window_evaluations')) {
            return $empty;
        }

        $cols = [
            'id', 'evaluation_ref', 'id_estacion', 'window_from_utc', 'window_to_utc',
            'delivery_completeness', 'operational_coverage', 'time_window_attribution',
            'window_level2_status', 'has_zero_governed_events', 'evaluated_at_utc',
        ];

        $inPeriodRows = $c->table('op_rh_v2_level2_window_evaluations')
            ->whereIn('id_estacion', $stationIds)
            ->where('window_to_utc', '>', $utcFrom)
            ->where('window_from_utc', '<', $utcToExclusive)
            ->orderByDesc('evaluated_at_utc')
            ->orderByDesc('id')
            ->get($cols)
            ->all();

        $historicalRows = $c->table('op_rh_v2_level2_window_evaluations')
            ->whereIn('id_estacion', $stationIds)
            ->where(static function ($q) use ($utcFrom, $utcToExclusive): void {
                $q->where('window_to_utc', '<=', $utcFrom)
                    ->orWhere('window_from_utc', '>=', $utcToExclusive);
            })
            ->orderByDesc('evaluated_at_utc')
            ->orderByDesc('id')
            ->limit(500)
            ->get($cols)
            ->all();

        $normalizeStatus = static function (mixed $raw): string {
            $s = strtoupper(trim((string) ($raw ?? '')));
            return $s !== '' ? $s : 'UNKNOWN';
        };

        $projectGroup = static function (array $rows, bool $inPeriod) use ($stationToLocality, $localityNames, $normalizeStatus): array {
            $grouped = [];
            foreach ($rows as $wr) {
                $stId = (int) $wr->id_estacion;
                $wFrom = (string) ($wr->window_from_utc ?? '');
                $wTo = (string) ($wr->window_to_utc ?? '');
                $winKey = $stId . '|' . $wFrom . '|' . $wTo;
                if (!isset($grouped[$winKey])) {
                    $grouped[$winKey] = ['latest' => $wr, 'revisions' => 1];
                } else {
                    $grouped[$winKey]['revisions']++;
                }
            }
            $out = [];
            foreach ($grouped as $entry) {
                $wr = $entry['latest'];
                $stId = (int) $wr->id_estacion;
                $locId = $stationToLocality[$stId] ?? null;
                $wFrom = (string) ($wr->window_from_utc ?? '');
                $wTo = (string) ($wr->window_to_utc ?? '');
                $dcRaw = $normalizeStatus($wr->delivery_completeness ?? null);
                $ocRaw = $normalizeStatus($wr->operational_coverage ?? null);
                $wsRaw = $normalizeStatus($wr->window_level2_status ?? null);
                $out[] = [
                    'station_id' => $stId,
                    'evaluation_ref' => (string) $wr->evaluation_ref,
                    'workplace_name' => $locId !== null ? ($localityNames[$locId] ?? 'Estación autorizada') : 'Estación ' . $stId,
                    'window_from_local' => self::formatUtcToLocalDisplay($wFrom, self::DEFAULT_TIMEZONE),
                    'window_to_local' => self::formatUtcToLocalDisplay($wTo, self::DEFAULT_TIMEZONE),
                    'delivery_completeness' => $dcRaw,
                    'delivery_completeness_label' => self::translateTechnicalStatus($dcRaw),
                    'operational_coverage' => $ocRaw,
                    'operational_coverage_label' => self::translateTechnicalStatus($ocRaw),
                    'window_status' => $wsRaw,
                    'window_status_label' => self::translateTechnicalStatus($wsRaw),
                    'evaluated_at_local' => self::formatUtcToLocalDisplay((string) $wr->evaluated_at_utc, self::DEFAULT_TIMEZONE),
                    'revisions_count' => $entry['revisions'],
                    'in_selected_period' => $inPeriod,
                    'temporal_scope_label' => $inPeriod ? 'Dentro del periodo consultado' : 'Evidencia histórica fuera del periodo',
                ];
            }
            return $out;
        };

        $inPeriodUnique = $projectGroup($inPeriodRows, true);
        $historicalUniqueAll = $projectGroup($historicalRows, false);

        $deliveryIncomplete = 0;
        $deliveryNullOrUnknown = 0;
        $coverageIncomplete = 0;
        $coverageNullOrUnknown = 0;
        $windowNonVerified = 0;
        $inPeriodByStation = [];
        $totalByStation = [];

        foreach ($inPeriodUnique as $w) {
            $stId = (int) $w['station_id'];
            $inPeriodByStation[$stId] = ($inPeriodByStation[$stId] ?? 0) + 1;
            $totalByStation[$stId] = ($totalByStation[$stId] ?? 0) + 1;
            if (!in_array($w['delivery_completeness'], ['VERIFIED', 'COMPLETE', 'SUFFICIENT'], true)) {
                $deliveryIncomplete++;
                if ($w['delivery_completeness'] === 'UNKNOWN') {
                    $deliveryNullOrUnknown++;
                }
            }
            if (!in_array($w['operational_coverage'], ['VERIFIED', 'COMPLETE', 'SUFFICIENT'], true)) {
                $coverageIncomplete++;
                if ($w['operational_coverage'] === 'UNKNOWN') {
                    $coverageNullOrUnknown++;
                }
            }
            if (!in_array($w['window_status'], ['VERIFIED', 'COMPLETE', 'SUFFICIENT'], true)) {
                $windowNonVerified++;
            }
        }
        foreach ($historicalUniqueAll as $w) {
            $stId = (int) $w['station_id'];
            $totalByStation[$stId] = ($totalByStation[$stId] ?? 0) + 1;
        }

        return [
            'in_period_windows' => array_slice($inPeriodUnique, 0, 100),
            'historical_windows' => array_slice($historicalUniqueAll, 0, 50),
            'in_period_unique_count' => count($inPeriodUnique),
            'in_period_total_revisions' => count($inPeriodRows),
            'in_period_delivery_incomplete_count' => $deliveryIncomplete,
            'in_period_delivery_null_or_unknown_count' => $deliveryNullOrUnknown,
            'in_period_coverage_incomplete_count' => $coverageIncomplete,
            'in_period_coverage_null_or_unknown_count' => $coverageNullOrUnknown,
            'in_period_window_non_verified_count' => $windowNonVerified,
            'historical_unique_total' => count($historicalUniqueAll),
            'historical_total_revisions' => count($historicalRows),
            'in_period_unique_by_station' => $inPeriodByStation,
            'total_unique_by_station' => $totalByStation,
        ];
    }

    /** @return array{state:string,detail:string} */
    private static function classifyJourneyAuditState(?object $pairing, ?object $calc, ?object $eval): array
    {
        if ($pairing === null && $calc === null) {
            return ['state' => self::STATE_INSUFFICIENT, 'detail' => 'Sin pareo ni cálculo persistido para esta jornada programada.'];
        }
        $calcSt = strtoupper(trim((string) ($calc->estado_calculo ?? '')));
        $pairSt = strtoupper(trim((string) ($pairing->estado_pareo ?? '')));
        $l2St = strtoupper(trim((string) ($pairing->estado_completitud_l2 ?? '')));

        if (str_contains($calcSt, 'PENDING_SYNC') || str_contains($pairSt, 'PENDING_SYNC')) {
            return ['state' => self::STATE_PENDING_VALIDATION, 'detail' => 'Jornada pendiente de cierre de sincronización; no constituye resultado definitivo.'];
        }
        if ($calc === null || str_contains($calcSt, 'INCOMPLETE') || str_contains($calcSt, 'PARTIAL') || str_contains($calcSt, 'PROVISIONAL') || str_contains($calcSt, 'AMBIGUOUS')) {
            return ['state' => self::STATE_PENDING_VALIDATION, 'detail' => 'Cálculo provisional, parcial o incompleto; no constituye resultado definitivo.'];
        }
        if ($l2St !== '' && !in_array($l2St, ['COMPLETE', 'VERIFIED', 'SUFFICIENT'], true)) {
            return ['state' => self::STATE_REVIEW_REQUIRED, 'detail' => 'Verificación de entrega no definitiva (' . self::translateTechnicalStatus($l2St) . ').'];
        }
        if ($eval === null) {
            return ['state' => self::STATE_PENDING_VALIDATION, 'detail' => 'Cálculo persistido sin evaluación administrativa registrada.'];
        }
        return ['state' => self::STATE_NO_FINDINGS, 'detail' => 'Cadena verificable completa (marcación → pareo → cálculo → evaluación).'];
    }

    /**
     * Resolve credited labor date ONLY from effective pairing revisions (MAX(revision_numero) per journey),
     * checking both op_rh_v2_pareos_segmentos and op_rh_v2_pareos_marcaciones_asociadas.
     * Never substitutes civil capture date.
     *
     * @param list<int> $punchIds
     * @return array<int, string>
     */
    private function resolveCreditedLaborDatesByPunch(mixed $c, mixed $schema, array $punchIds): array
    {
        if ($punchIds === [] || !$schema->hasTable('op_rh_v2_pareos_jornada')) {
            return [];
        }
        $rawLinks = [];
        $journeyIds = [];
        if ($schema->hasTable('op_rh_v2_pareos_segmentos')) {
            $rows = $c->table('op_rh_v2_pareos_segmentos as ps')
                ->join('op_rh_v2_pareos_jornada as pj', 'pj.id', '=', 'ps.id_pareo_jornada')
                ->where(static function ($q) use ($punchIds): void {
                    $q->whereIn('ps.id_marcacion_entrada', $punchIds)
                        ->orWhereIn('ps.id_marcacion_salida', $punchIds);
                })
                ->get(['ps.id_marcacion_entrada', 'ps.id_marcacion_salida', 'pj.id as pareo_id', 'pj.id_jornada_programada', 'pj.revision_numero', 'pj.fecha_jornada_local']);
            foreach ($rows as $r) {
                $d = (string) ($r->fecha_jornada_local ?? '');
                if ($d === '') continue;
                $jid = (int) ($r->id_jornada_programada ?? 0);
                $pareoId = (int) ($r->pareo_id ?? 0);
                $rev = (int) ($r->revision_numero ?? 0);
                if ($jid > 0) {
                    $journeyIds[$jid] = true;
                }
                if ($r->id_marcacion_entrada !== null) {
                    $rawLinks[] = ['pid' => (int) $r->id_marcacion_entrada, 'jid' => $jid, 'pareo_id' => $pareoId, 'rev' => $rev, 'date' => $d, 'priority' => 2];
                }
                if ($r->id_marcacion_salida !== null) {
                    $rawLinks[] = ['pid' => (int) $r->id_marcacion_salida, 'jid' => $jid, 'pareo_id' => $pareoId, 'rev' => $rev, 'date' => $d, 'priority' => 2];
                }
            }
        }
        if ($schema->hasTable('op_rh_v2_pareos_marcaciones_asociadas')) {
            $aRows = $c->table('op_rh_v2_pareos_marcaciones_asociadas as pma')
                ->join('op_rh_v2_pareos_jornada as pj', 'pj.id', '=', 'pma.id_pareo_jornada')
                ->whereIn('pma.id_marcacion_cruda', $punchIds)
                ->get(['pma.id_marcacion_cruda', 'pj.id as pareo_id', 'pj.id_jornada_programada', 'pj.revision_numero', 'pj.fecha_jornada_local']);
            foreach ($aRows as $r) {
                $d = (string) ($r->fecha_jornada_local ?? '');
                if ($d === '') continue;
                $jid = (int) ($r->id_jornada_programada ?? 0);
                $pareoId = (int) ($r->pareo_id ?? 0);
                $rev = (int) ($r->revision_numero ?? 0);
                if ($jid > 0) {
                    $journeyIds[$jid] = true;
                }
                $rawLinks[] = ['pid' => (int) $r->id_marcacion_cruda, 'jid' => $jid, 'pareo_id' => $pareoId, 'rev' => $rev, 'date' => $d, 'priority' => 1];
            }
        }

        // Keep only links belonging to each journey's effective pairing revision (MAX(revision_numero), tie-break MAX(id))
        $effectivePareoByJourney = [];
        if ($journeyIds !== []) {
            $effRows = $c->table('op_rh_v2_pareos_jornada')
                ->whereIn('id_jornada_programada', array_keys($journeyIds))
                ->orderByDesc('revision_numero')
                ->orderByDesc('id')
                ->get(['id', 'id_jornada_programada']);
            foreach ($effRows as $er) {
                $jid = (int) $er->id_jornada_programada;
                if (!isset($effectivePareoByJourney[$jid])) {
                    $effectivePareoByJourney[$jid] = (int) $er->id;
                }
            }
        }

        $candidates = [];
        foreach ($rawLinks as $link) {
            $jid = $link['jid'];
            if ($jid > 0 && isset($effectivePareoByJourney[$jid]) && $link['pareo_id'] !== $effectivePareoByJourney[$jid]) {
                continue;
            }
            $pid = $link['pid'];
            if (!isset($candidates[$pid])) {
                $candidates[$pid] = $link;
                continue;
            }
            $cur = $candidates[$pid];
            if (
                $link['priority'] > $cur['priority']
                || ($link['priority'] === $cur['priority'] && $link['rev'] > $cur['rev'])
                || ($link['priority'] === $cur['priority'] && $link['rev'] === $cur['rev'] && $link['pareo_id'] > $cur['pareo_id'])
            ) {
                $candidates[$pid] = $link;
            }
        }

        $out = [];
        foreach ($candidates as $pid => $info) {
            $out[$pid] = $info['date'];
        }
        return $out;
    }

    /**
     * Batch-classify canonical reason why punches have no credited labor date (§8), without assigning civil date.
     *
     * @param list<object> $punchRows
     * @param array<int,string> $creditedDates
     * @return array<int,string>
     */
    private function resolveUnaccreditedLaborDateReasons(mixed $c, mixed $schema, array $punchRows, array $creditedDates): array
    {
        $uncredited = [];
        $workerIds = [];
        $minDate = null;
        $maxDate = null;
        foreach ($punchRows as $row) {
            $pid = (int) $row->id;
            if (isset($creditedDates[$pid])) {
                continue;
            }
            $wid = $row->id_personal_resuelto !== null ? (int) $row->id_personal_resuelto : null;
            $tz = self::validTimezoneOrDefault((string) ($row->effective_timezone ?? ''));
            $dtUtc = self::parseUtc((string) ($row->ocurrido_at_utc ?? ''));
            $localDate = $dtUtc !== null ? $dtUtc->setTimezone(new DateTimeZone($tz))->format('Y-m-d') : null;
            $uncredited[$pid] = ['worker_id' => $wid, 'local_date' => $localDate];
            if ($wid !== null) {
                $workerIds[$wid] = true;
            }
            if ($localDate !== null) {
                if ($minDate === null || $localDate < $minDate) $minDate = $localDate;
                if ($maxDate === null || $localDate > $maxDate) $maxDate = $localDate;
            }
        }

        if ($uncredited === []) {
            return [];
        }

        $journeysByWorkerDate = [];
        $pairingStateByJourney = [];
        if ($workerIds !== [] && $minDate !== null && $maxDate !== null && $schema->hasTable('op_rh_v2_jornadas_programadas')) {
            $fromPad = (new DateTimeImmutable($minDate, new DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d');
            $toPad = (new DateTimeImmutable($maxDate, new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d');
            $jRows = $c->table('op_rh_v2_jornadas_programadas')
                ->whereIn('id_personal', array_keys($workerIds))
                ->whereBetween('fecha_jornada_local', [$fromPad, $toPad])
                ->get(['id', 'id_personal', 'fecha_jornada_local']);
            $jIds = [];
            foreach ($jRows as $jr) {
                $jid = (int) $jr->id;
                $jIds[] = $jid;
                $journeysByWorkerDate[(int) $jr->id_personal][(string) $jr->fecha_jornada_local][] = $jid;
            }
            if ($jIds !== [] && $schema->hasTable('op_rh_v2_pareos_jornada')) {
                $pRows = $c->table('op_rh_v2_pareos_jornada')
                    ->whereIn('id_jornada_programada', $jIds)
                    ->get(['id', 'id_jornada_programada', 'revision_numero', 'estado_pareo', 'estado_completitud_l2']);
                $groupedP = [];
                foreach ($pRows as $pr) {
                    $groupedP[(int) $pr->id_jornada_programada][] = $pr;
                }
                foreach ($groupedP as $jid => $revs) {
                    $eff = self::pickEffectiveRevision($revs);
                    if ($eff !== null) {
                        $pairingStateByJourney[$jid] = strtoupper(trim((string) ($eff->estado_pareo ?? '')));
                    }
                }
            }
        }

        $reasons = [];
        foreach ($uncredited as $pid => $meta) {
            if ($meta['worker_id'] === null) {
                $reasons[$pid] = 'Identidad del colaborador no resuelta';
                continue;
            }
            $wid = $meta['worker_id'];
            $ld = $meta['local_date'];
            if ($ld === null || !isset($journeysByWorkerDate[$wid])) {
                $reasons[$pid] = 'Sin jornada programada persistida';
                continue;
            }
            $nearbyJourneyIds = [];
            foreach ([-1, 0, 1] as $offset) {
                $dKey = (new DateTimeImmutable($ld, new DateTimeZone('UTC')))->modify(($offset >= 0 ? '+' : '') . $offset . ' day')->format('Y-m-d');
                foreach (($journeysByWorkerDate[$wid][$dKey] ?? []) as $jid) {
                    $nearbyJourneyIds[] = $jid;
                }
            }
            if ($nearbyJourneyIds === []) {
                $reasons[$pid] = 'Sin jornada programada persistida';
                continue;
            }
            $hasPending = false;
            foreach ($nearbyJourneyIds as $jid) {
                $pSt = $pairingStateByJourney[$jid] ?? null;
                if ($pSt === null || str_contains($pSt, 'PENDING')) {
                    $hasPending = true;
                    break;
                }
            }
            $reasons[$pid] = $hasPending
                ? 'Pendiente de pareo o sincronización de jornada'
                : 'Marcación no asociada a segmento de jornada';
        }

        return $reasons;
    }

    private static function formatHistoryEntityOperation(string $entityType, string $operation): string
    {
        $ent = match (strtoupper(trim($entityType))) {
            'TEMPLATE', 'SHIFT_TEMPLATE', 'PLANTILLA' => 'Plantilla de turno',
            'ASSIGNMENT', 'SHIFT_ASSIGNMENT', 'ASIGNACION' => 'Asignación de horario',
            'SCHEDULE', 'WEEKLY_SCHEDULE', 'PROGRAMACION' => 'Programación semanal',
            'COVERAGE', 'COMODIN_COVERAGE' => 'Cobertura de comodín',
            'ATTENDANCE_POLICY', 'POLICY', 'M11_POLICY' => 'Política de asistencia',
            'PERMISSION_GRANT', 'PERMISSION' => 'Concesión de permiso',
            'WORKPLACE_POLICY', 'STATION_POLICY' => 'Política de estación',
            'DEVICE', 'READER' => 'Lector vinculado',
            default => $entityType !== '' ? $entityType : 'Registro operativo',
        };
        $op = match (strtoupper(trim($operation))) {
            'CREATE', 'CREATED', 'INSERT', 'ALTA' => 'Creación',
            'UPDATE', 'UPDATED', 'UPSERT', 'UPSERTED', 'MODIFICACION' => 'Actualización',
            'DELETE', 'DELETED', 'REMOVE', 'REMOVED', 'BAJA' => 'Eliminación / Baja',
            'DEACTIVATE', 'DEACTIVATED', 'CLOSE', 'CLOSED' => 'Desactivación / Cierre',
            'ACTIVATE', 'ACTIVATED' => 'Activación',
            'GRANT', 'GRANTED' => 'Concesión',
            'REVOKE', 'REVOKED' => 'Revocación',
            'PUBLISH', 'PUBLISHED' => 'Publicación',
            'ASSIGN', 'ASSIGNED' => 'Asignación',
            'APPROVE', 'APPROVED' => 'Autorización',
            'REJECT', 'REJECTED' => 'Rechazo',
            'CANCEL', 'CANCELLED' => 'Cancelación',
            default => self::translateTechnicalStatus($operation),
        };
        return $ent . ' · ' . $op;
    }

    /**
     * @param list<int> $actorIds
     * @return array<int, array{display:string}>
     */
    private function resolveActorsById(mixed $c, mixed $schema, array $actorIds): array
    {
        if ($actorIds === [] || !$schema->hasTable('tb_usuarios')) {
            return [];
        }
        $hasNombre = $schema->hasColumn('tb_usuarios', 'nombre');
        $hasUsuario = $schema->hasColumn('tb_usuarios', 'usuario');
        $hasPuesto = $schema->hasColumn('tb_usuarios', 'id_puesto') && $schema->hasTable('op_rh_puestos');

        $select = ['u.id'];
        if ($hasNombre) $select[] = 'u.nombre';
        if ($hasUsuario) $select[] = 'u.usuario';
        if ($hasPuesto) $select[] = 'p.puesto as position_name';

        $q = $c->table('tb_usuarios as u')->whereIn('u.id', $actorIds);
        if ($hasPuesto) {
            $q->leftJoin('op_rh_puestos as p', 'p.id', '=', 'u.id_puesto');
        }
        $out = [];
        foreach ($q->get($select) as $r) {
            $name = trim((string) ($r->nombre ?? ''));
            if ($name === '') $name = trim((string) ($r->usuario ?? ''));
            if ($name === '') $name = 'Usuario autorizado';
            $pos = trim((string) ($r->position_name ?? ''));
            $out[(int) $r->id] = ['display' => $pos !== '' ? ($name . ' · ' . $pos) : $name];
        }
        return $out;
    }

    /**
     * @param list<int> $workerIds
     * @return array<int, array{full_name:string}>
     */
    private function resolveWorkersById(mixed $c, mixed $schema, array $workerIds): array
    {
        if ($workerIds === [] || !$schema->hasTable('op_rh_personal')) {
            return [];
        }
        $out = [];
        foreach ($c->table('op_rh_personal')->whereIn('id', $workerIds)->get(['id', 'nombre_completo']) as $r) {
            $out[(int) $r->id] = ['full_name' => trim((string) ($r->nombre_completo ?? '')) ?: 'Nombre no disponible'];
        }
        return $out;
    }

    /** @return array{0:string,1:string} */
    public static function utcWindowForCivilDates(string $dateFrom, string $dateTo, string $timezone): array
    {
        $tz = new DateTimeZone(self::validTimezoneOrDefault($timezone));
        $startUtc = (new DateTimeImmutable($dateFrom . ' 00:00:00', $tz))->setTimezone(new DateTimeZone('UTC'));
        $endUtcExclusive = (new DateTimeImmutable($dateTo . ' 00:00:00', $tz))->modify('+1 day')->setTimezone(new DateTimeZone('UTC'));
        return [$startUtc->format('Y-m-d H:i:s'), $endUtcExclusive->format('Y-m-d H:i:s')];
    }

    public static function validTimezoneOrDefault(string $tz): string
    {
        $clean = trim($tz);
        if ($clean !== '' && ChecadorOperationalPeriod::isIanaTimezone($clean)) {
            return $clean;
        }
        return self::DEFAULT_TIMEZONE;
    }

    public static function formatUtcToLocalDisplay(string $utcTimestamp, string $timezone): ?string
    {
        return ChecadorAdministrativeIncidenceSqlService::formatUtcToLocalDisplay($utcTimestamp, self::validTimezoneOrDefault($timezone));
    }

    public static function formatCivilDateEsMx(string $isoDate): ?string
    {
        return ChecadorAdministrativeIncidenceSqlService::formatCivilDateEsMx($isoDate);
    }

    public static function formatPeriodEsMx(string $startDate, string $endDate): string
    {
        return ChecadorAdministrativeIncidenceSqlService::formatPeriodEsMx($startDate, $endDate);
    }

    public static function sanitizeEmployeeNumber(mixed $raw): ?string
    {
        return ChecadorAdministrativeIncidenceSqlService::sanitizeEmployeeNumber($raw);
    }

    public static function translateTechnicalStatus(string $raw): string
    {
        $u = strtoupper(trim($raw));
        if ($u === '') {
            return 'No determinado';
        }
        return match ($u) {
            'VERIFIED' => 'Verificado',
            'UNKNOWN' => 'No determinado',
            'INCOMPLETE' => 'Incompleto',
            'INCOMPLETE_PROVISIONAL' => 'Incompleto · Provisional',
            'PROVISIONAL' => 'Provisional',
            'PARTIAL' => 'Parcial',
            'PARTIAL_DATA' => 'Datos parciales',
            'AMBIGUOUS' => 'Resultado ambiguo',
            'COMPLETE', 'SUFFICIENT' => 'Completo',
            'ACTIVE', '1' => 'Activo',
            'INACTIVE', '0' => 'Inactivo',
            'REVOKED' => 'Revocado',
            'CANCELLED' => 'Cancelado',
            'CLOSED' => 'Cerrado',
            'USED' => 'Utilizado',
            'EXPIRED' => 'Expirado',
            'SYNCED' => 'Sincronización reportada',
            'UNSYNCED', 'DRIFT', 'OUT_OF_SYNC' => 'Desfase reportado',
            'CONNECTED', 'ONLINE' => 'Conectado (reportado)',
            'DISCONNECTED', 'OFFLINE' => 'Desconectado (reportado)',
            'RECEIVED' => 'Recibida',
            'PROCESSED' => 'Procesada',
            'PAIRED' => 'Pareada',
            'EXACT_PAIR' => 'Pareo exacto',
            'UNPAIRED' => 'Sin parear',
            'SINGLE_ENTRY', 'SINGLE_PUNCH' => 'Marcación única',
            'MISSING_EXIT' => 'Sin salida registrada',
            'MISSING_ENTRY' => 'Sin entrada registrada',
            'NO_PUNCHES' => 'Sin marcaciones',
            'CALCULATED' => 'Calculado',
            'PENDING_SYNC' => 'Sincronización pendiente',
            'PENDING_SYNC_COMPLETION' => 'Pendiente de cierre de sincronización',
            'SCHEDULED' => 'Jornada programada',
            'DAY_OFF' => 'Día de descanso',
            'UNSCHEDULED', 'UNSCHEDULED_DAY' => 'Sin programación',
            'TEMPORARY_CODE' => 'Código temporal',
            'AUTHORIZED_LATENESS_APPLIED' => 'Retardo autorizado aplicado',
            'AUTHORIZED_EARLY_DEPARTURE_APPLIED' => 'Salida anticipada autorizada aplicada',
            'EVALUATED' => 'Evaluada',
            'NOT_REQUIRED' => 'No requerida',
            'PENDING_REVIEW' => 'Pendiente de revisión',
            'AUTHORIZED', 'APPROVED' => 'Autorizada',
            'REJECTED' => 'Rechazada',
            'PENDING', 'PENDING_APPROVAL' => 'Pendiente de autorización',
            'RESOLVED_PENDING_AUTHORIZATION' => 'En revisión para autorización',
            'REVIEW_REQUIRED' => 'Requiere revisión',
            'APPLIED' => 'Aplicada',
            default => $raw,
        };
    }

    public static function translateIncidenceCategory(string $category): string
    {
        return match (strtoupper(trim($category))) {
            'VACATION' => 'Vacaciones',
            'PERMISSION' => 'Permiso',
            'DISABILITY' => 'Incapacidad',
            'AUTHORIZED_LATENESS' => 'Retardo autorizado',
            'AUTHORIZED_EARLY_DEPARTURE' => 'Salida anticipada autorizada',
            'OFFICIAL_MISSION' => 'Comisión oficial',
            default => $category !== '' ? $category : 'Sin categoría',
        };
    }

    public static function translateScheduleType(string $type): string
    {
        $u = strtoupper(trim($type));
        if ($u === '') return 'Sin clasificar';
        if ($u === 'SCHEDULED') return 'Jornada programada';
        if ($u === 'DAY_OFF') return 'Día de descanso';
        if ($u === 'UNSCHEDULED' || $u === 'UNSCHEDULED_DAY') return 'Sin programación';
        if (str_contains($u, 'NOCT')) return 'Nocturna';
        if (str_contains($u, 'MIXT')) return 'Mixta';
        if (str_contains($u, 'DIURN')) return 'Diurna';
        return self::translateTechnicalStatus($type);
    }

    private static function formatCaptureMethod(string $method): string
    {
        $u = strtoupper(trim($method));
        if ($u === '') {
            return 'No especificado';
        }
        return ChecadorPresentationFormatter::captureMethodLabel($u);
    }

    private static function formatIncidenceRevisionAction(int $revNo, string $status, string $category): string
    {
        $cat = match ($category) {
            'VACATION' => 'Vacaciones',
            'PERMISSION' => 'Permiso',
            'DISABILITY' => 'Incapacidad',
            'AUTHORIZED_LATENESS' => 'Retardo autorizado',
            'AUTHORIZED_EARLY_DEPARTURE' => 'Salida anticipada autorizada',
            'OFFICIAL_MISSION' => 'Misión oficial',
            default => $category,
        };
        $st = match ($status) {
            'ACTIVE' => $revNo === 1 ? 'Activada directamente' : 'Autorizada',
            'PENDING_APPROVAL' => $revNo === 1 ? 'Registrada (pendiente)' : 'Datos corregidos',
            'RESOLVED_PENDING_AUTHORIZATION' => 'Enviada a revisión',
            'REJECTED' => 'Rechazada',
            'CANCELLED', 'REVOKED' => 'Revocada / Cancelada',
            default => $status,
        };
        return $cat . ' · ' . $st;
    }

    private static function latestUtc(?string $a, ?string $b): ?string
    {
        if ($a === null || $a === '') return $b !== '' ? $b : null;
        if ($b === null || $b === '') return $a;
        return strcmp($a, $b) >= 0 ? $a : $b;
    }

    private static function utcDiffSeconds(string $fromUtc, string $toUtc): ?int
    {
        $a = self::parseUtc($fromUtc);
        $b = self::parseUtc($toUtc);
        if ($a === null || $b === null) return null;
        return $b->getTimestamp() - $a->getTimestamp();
    }

    private static function humanAgeFromUtc(string $utcTimestamp, DateTimeImmutable $nowUtc): ?string
    {
        $dt = self::parseUtc($utcTimestamp);
        if ($dt === null) return null;
        $diff = max(0, $nowUtc->getTimestamp() - $dt->getTimestamp());
        if ($diff < 60) return 'Hace menos de 1 min';
        if ($diff < 3600) return 'Hace ' . intdiv($diff, 60) . ' min';
        if ($diff < 86400) return 'Hace ' . intdiv($diff, 3600) . ' h';
        return 'Hace ' . intdiv($diff, 86400) . ' día(s)';
    }

    private static function parseUtc(string $raw): ?DateTimeImmutable
    {
        $s = trim($raw);
        if ($s === '') return null;
        $fmt = str_contains($s, '.') ? 'Y-m-d H:i:s.u' : 'Y-m-d H:i:s';
        $dt = DateTimeImmutable::createFromFormat('!' . $fmt, $s, new DateTimeZone('UTC'));
        return $dt === false ? null : $dt;
    }

    /** @return array{total:int,page:int,per_page:int,total_pages:int} */
    private static function paginationMeta(int $total, int $page, int $perPage): array
    {
        return [
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'total_pages' => max(1, (int) ceil($total / max(1, $perPage))),
        ];
    }
}
