<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Controllers\ChecadorAuditController;
use App\Controllers\ChecadorController;
use App\Models\Usuario;
use App\Services\ChecadorAuditSqlReadService;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;

$passes = 0;
$failures = [];
$assert = static function (bool $condition, string $label) use (&$passes, &$failures): void {
    if ($condition) {
        $passes++;
    } else {
        $failures[] = $label;
    }
};

// ---------------------------------------------------------------------------
// 1. Authorization & access boundaries (puesto 13 only, no new Auditor role)
// ---------------------------------------------------------------------------
$unauth = ChecadorAuditController::evaluateAccess(static fn(): ?object => null);
$assert(!$unauth['allowed'] && $unauth['status'] === 401, 'Unauthenticated user must receive 401');

$encargado = new Usuario();
$encargado->id = 50;
$encargado->id_puesto = 6;
$denyEnc = ChecadorAuditController::evaluateAccess(
    static fn(): ?object => $encargado,
    static fn(): array => ['allowed' => true, 'workplaces' => [['id' => 1, 'nombre' => 'Interlomas']]]
);
$assert(!$denyEnc['allowed'] && $denyEnc['status'] === 403 && $denyEnc['reason'] === 'operations_direction_required', 'Encargado (puesto 6) must be denied with 403');

$otherRole = new Usuario();
$otherRole->id = 51;
$otherRole->id_puesto = 8;
$denyOther = ChecadorAuditController::evaluateAccess(
    static fn(): ?object => $otherRole,
    static fn(): array => ['allowed' => true, 'workplaces' => [['id' => 1, 'nombre' => 'Interlomas']]]
);
$assert(!$denyOther['allowed'] && $denyOther['status'] === 403, 'Non-Direction role (puesto 8) must be denied with 403');

$dirUser = new Usuario();
$dirUser->id = 19;
$dirUser->id_puesto = 13;
$denyNoScope = ChecadorAuditController::evaluateAccess(
    static fn(): ?object => $dirUser,
    static fn(): array => ['allowed' => true, 'workplaces' => []]
);
$assert(!$denyNoScope['allowed'] && $denyNoScope['status'] === 403, 'Direction with empty station scope must be denied with 403');

$allowDir = ChecadorAuditController::evaluateAccess(
    static fn(): ?object => $dirUser,
    static fn(): array => ['allowed' => true, 'workplaces' => [['id' => 1, 'nombre' => 'Interlomas'], ['id' => 9, 'nombre' => 'Autolavado']]]
);
$assert($allowDir['allowed'] && $allowDir['status'] === 200 && count($allowDir['workplaces']) === 2, 'Authorized Direction (puesto 13) with valid scope must be allowed');

// Date / UUID / span validation helpers
$assert(ChecadorAuditController::isCivilDate('2026-12-08') && !ChecadorAuditController::isCivilDate('2026-02-30'), 'Civil date validator must accept valid dates and reject invalid ones');
$assert(ChecadorAuditController::inclusiveSpanDays('2026-12-01', '2026-12-31') === 31, 'Inclusive span calculation must be exact');
$assert(ChecadorAuditController::isUuid('550e8400-e29b-41d4-a716-446655440000') && !ChecadorAuditController::isUuid('12345'), 'UUID validator must reject numeric/malformed values');

// ---------------------------------------------------------------------------
// 2. Isolated SQLite fixture testing all 8 tabs, scope boundaries, secrets & states
// ---------------------------------------------------------------------------
$capsule = new Capsule();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'default');
$capsule->setAsGlobal();
$capsule->bootEloquent();
$schema = Capsule::schema('default');

$schema->create('tb_usuarios', static function (Blueprint $t): void {
    $t->integer('id')->primary();
    $t->string('nombre')->nullable();
    $t->string('usuario')->nullable();
    $t->integer('id_puesto')->nullable();
});
$schema->create('op_rh_puestos', static function (Blueprint $t): void {
    $t->integer('id')->primary();
    $t->string('puesto');
});
$schema->create('op_rh_personal', static function (Blueprint $t): void {
    $t->integer('id')->primary();
    $t->string('nombre_completo');
    $t->string('no_colaborador')->nullable();
    $t->integer('id_estacion')->nullable();
    $t->integer('id_puesto')->nullable();
    $t->integer('estado')->default(1);
});
$schema->create('op_rh_personal_localidad_version', static function (Blueprint $t): void {
    $t->increments('id');
    $t->integer('worker_id');
    $t->integer('workplace_id');
    $t->dateTime('valid_from_utc');
    $t->dateTime('valid_to_utc')->nullable();
});
$schema->create('op_rh_v2_dispositivos', static function (Blueprint $t): void {
    $t->integer('id')->primary();
    $t->string('uuid_dispositivo');
    $t->integer('id_estacion');
    $t->string('nombre');
    $t->string('timezone')->nullable();
    $t->string('estado');
    $t->dateTime('creado_at')->nullable();
});
$schema->create('op_rh_v2_dispositivo_generaciones', static function (Blueprint $t): void {
    $t->increments('id');
    $t->integer('id_dispositivo');
    $t->integer('device_generation');
    $t->string('estado');
    $t->dateTime('registrado_at_utc')->nullable();
});
$schema->create('op_rh_v2_dispositivo_telemetria', static function (Blueprint $t): void {
    $t->increments('id');
    $t->integer('id_dispositivo');
    $t->integer('device_generation')->nullable();
    $t->integer('telemetry_sequence')->nullable();
    $t->dateTime('observado_at_utc')->nullable();
    $t->dateTime('server_received_at_utc')->nullable();
    $t->integer('battery_level')->nullable();
    $t->string('network_status')->nullable();
    $t->string('clock_status')->nullable();
});
$schema->create('op_rh_v2_marcaciones_crudas', static function (Blueprint $t): void {
    $t->increments('id');
    $t->string('event_uuid');
    $t->integer('id_dispositivo')->nullable();
    $t->integer('id_estacion_resuelta');
    $t->integer('id_personal_resuelto')->nullable();
    $t->string('source_timestamp_raw')->nullable();
    $t->string('source_timezone_reported')->nullable();
    $t->string('effective_timezone')->nullable();
    $t->integer('timezone_fallback_applied')->default(0);
    $t->dateTime('ocurrido_at_utc');
    $t->dateTime('recibido_at_utc');
    $t->string('metodo_captura')->nullable();
    $t->string('external_event_id')->nullable();
    $t->integer('secuencia_dispositivo')->nullable();
    $t->string('processing_status')->nullable();
    $t->text('validation_flags')->nullable();
    $t->string('integrity_version')->nullable();
    $t->string('integrity_key_id')->nullable();
    $t->string('integrity_seal')->nullable();
});
$schema->create('op_rh_v2_marcaciones_nivel2_metadata', static function (Blueprint $t): void {
    $t->increments('id');
    $t->integer('id_raw_punch');
    $t->integer('id_dispositivo');
    $t->integer('device_generation')->nullable();
    $t->integer('device_sequence')->nullable();
    $t->integer('es_governado_nivel2')->default(1);
    $t->dateTime('creado_at_utc')->nullable();
});
$schema->create('op_rh_v2_jornadas_programadas', static function (Blueprint $t): void {
    $t->integer('id')->primary();
    $t->integer('id_personal');
    $t->integer('id_estacion');
    $t->date('fecha_jornada_local');
    $t->string('tipo_jornada')->nullable();
    $t->dateTime('scheduled_start_utc')->nullable();
    $t->dateTime('scheduled_end_utc')->nullable();
    $t->string('timezone_local')->nullable();
});
$schema->create('op_rh_v2_pareos_jornada', static function (Blueprint $t): void {
    $t->integer('id')->primary();
    $t->integer('id_jornada_programada');
    $t->integer('id_personal');
    $t->integer('id_estacion');
    $t->date('fecha_jornada_local');
    $t->integer('revision_numero')->default(1);
    $t->string('estado_completitud_l2')->nullable();
    $t->string('estado_pareo')->nullable();
    $t->dateTime('creado_at_utc')->nullable();
});
$schema->create('op_rh_v2_pareos_segmentos', static function (Blueprint $t): void {
    $t->increments('id');
    $t->integer('id_pareo_jornada');
    $t->integer('ordinal_segmento');
    $t->integer('id_marcacion_entrada')->nullable();
    $t->integer('id_marcacion_salida')->nullable();
    $t->string('estado_segmento')->nullable();
});
$schema->create('op_rh_v2_calculos_jornada', static function (Blueprint $t): void {
    $t->increments('id');
    $t->integer('id_jornada_programada');
    $t->integer('id_pareo_jornada')->nullable();
    $t->integer('id_personal');
    $t->integer('id_estacion');
    $t->date('fecha_jornada_local');
    $t->integer('revision_numero')->default(1);
    $t->string('estado_calculo');
    $t->integer('segundos_programados_totales')->nullable();
    $t->integer('segundos_trabajados_totales')->nullable();
    $t->integer('segundos_candidatos_fuera_horario')->nullable();
    $t->dateTime('creado_at_utc')->nullable();
});
$schema->create('op_rh_v2_evaluaciones_administrativas', static function (Blueprint $t): void {
    $t->increments('id');
    $t->integer('id_jornada_programada');
    $t->integer('id_calculo_jornada')->nullable();
    $t->integer('revision_numero')->default(1);
    $t->string('estado_evaluacion');
    $t->string('estado_revision_humana')->nullable();
    $t->dateTime('creado_at_utc')->nullable();
});
$schema->create('op_rh_v2_level2_window_evaluations', static function (Blueprint $t): void {
    $t->increments('id');
    $t->string('evaluation_ref');
    $t->integer('id_estacion');
    $t->dateTime('window_from_utc');
    $t->dateTime('window_to_utc');
    $t->string('delivery_completeness')->nullable();
    $t->string('operational_coverage')->nullable();
    $t->string('time_window_attribution')->nullable();
    $t->string('window_level2_status')->nullable();
    $t->integer('has_zero_governed_events')->default(0);
    $t->dateTime('evaluated_at_utc')->nullable();
});
$schema->create('op_rh_v2_incidencias_maestro', static function (Blueprint $t): void {
    $t->integer('id')->primary();
    $t->string('uuid_incidencia');
    $t->integer('id_personal');
    $t->integer('id_localidad');
    $t->string('tipo_incidencia');
    $t->date('fecha_inicio_local');
    $t->date('fecha_fin_local');
    $t->string('estado_actual');
    $t->integer('revision_actual')->default(1);
});
$schema->create('op_rh_v2_incidencias_revisiones', static function (Blueprint $t): void {
    $t->increments('id');
    $t->integer('id_incidencia_maestro');
    $t->integer('revision_numero');
    $t->string('estado_revision');
    $t->text('motivo')->nullable();
    $t->string('folio_evidencia')->nullable();
    $t->integer('creado_por_usuario_id')->nullable();
    $t->integer('aprobado_por_usuario_id')->nullable();
    $t->dateTime('creado_at_utc');
});
$schema->create('op_rh_v2_incidencias_aplicaciones', static function (Blueprint $t): void {
    $t->increments('id');
    $t->integer('id_incidencia_revision');
    $t->integer('id_jornada_programada')->nullable();
    $t->string('estado_aplicacion');
});
$schema->create('op_rh_v2_solicitudes_acceso_temporal', static function (Blueprint $t): void {
    $t->increments('id');
    $t->string('request_uuid');
    $t->integer('id_estacion');
    $t->integer('id_personal_resuelto')->nullable();
    $t->string('reason')->nullable();
    $t->string('status');
    $t->string('pin_hash')->nullable();
    $t->dateTime('requested_at_utc');
    $t->integer('authorized_by_user_id')->nullable();
    $t->integer('rejected_by_user_id')->nullable();
    $t->integer('cancelled_by_user_id')->nullable();
});
$schema->create('op_rh_v2_device_link_tokens', static function (Blueprint $t): void {
    $t->increments('id');
    $t->string('token_sha256');
    $t->integer('id_dispositivo')->nullable();
    $t->integer('id_estacion');
    $t->integer('emitido_por_usuario_id')->nullable();
    $t->dateTime('emitido_at_utc');
    $t->dateTime('consumido_at_utc')->nullable();
    $t->dateTime('revocado_at_utc')->nullable();
});
$schema->create('op_rh_v2_device_biometric_grants', static function (Blueprint $t): void {
    $t->increments('id');
    $t->integer('id_dispositivo');
    $t->integer('id_estacion');
    $t->integer('id_credencial')->nullable();
    $t->integer('activo')->default(1);
    $t->dateTime('revocado_at_utc')->nullable();
});

$capsule->table('op_rh_puestos')->insert([
    ['id' => 4, 'puesto' => 'Despachador'],
    ['id' => 6, 'puesto' => 'Encargado de estación'],
    ['id' => 13, 'puesto' => 'Dirección de Operaciones'],
]);
$capsule->table('tb_usuarios')->insert([
    ['id' => 19, 'nombre' => 'Directora de Operaciones', 'usuario' => 'dirop', 'id_puesto' => 13],
    ['id' => 50, 'nombre' => 'Encargado Estación 1', 'usuario' => 'enc1', 'id_puesto' => 6],
]);
$capsule->table('op_rh_personal')->insert([
    ['id' => 1001, 'nombre_completo' => 'Juan Pérez', 'no_colaborador' => '1042', 'id_estacion' => 10, 'id_puesto' => 4, 'estado' => 1],
    ['id' => 2002, 'nombre_completo' => 'Persona Fuera Alcance', 'no_colaborador' => '9999', 'id_estacion' => 99, 'id_puesto' => 4, 'estado' => 1],
]);
$capsule->table('op_rh_v2_dispositivos')->insert([
    ['id' => 1, 'uuid_dispositivo' => 'dev-uuid-1', 'id_estacion' => 10, 'nombre' => 'Lector Interlomas 1', 'timezone' => 'America/Mexico_City', 'estado' => 'ACTIVE', 'creado_at' => '2026-12-01 00:00:00'],
]);
$capsule->table('op_rh_v2_dispositivo_generaciones')->insert([
    ['id_dispositivo' => 1, 'device_generation' => 2, 'estado' => 'ACTIVE', 'registrado_at_utc' => '2026-12-01 00:00:00'],
]);
$capsule->table('op_rh_v2_dispositivo_telemetria')->insert([
    ['id_dispositivo' => 1, 'device_generation' => 2, 'telemetry_sequence' => 5, 'observado_at_utc' => '2026-12-08 18:00:00', 'server_received_at_utc' => '2026-12-08 18:01:00', 'battery_level' => 95, 'network_status' => 'CONNECTED', 'clock_status' => 'SYNCED'],
]);
$capsule->table('op_rh_v2_marcaciones_crudas')->insert([
    [
        'id' => 1, 'event_uuid' => '550e8400-e29b-41d4-a716-446655440001', 'id_dispositivo' => 1,
        'id_estacion_resuelta' => 10, 'id_personal_resuelto' => 1001,
        'source_timestamp_raw' => '2026-12-08T06:00:00-06:00', 'source_timezone_reported' => 'America/Mexico_City',
        'effective_timezone' => 'America/Mexico_City', 'timezone_fallback_applied' => 0,
        'ocurrido_at_utc' => '2026-12-08 12:00:00', 'recibido_at_utc' => '2026-12-08 12:00:05',
        'metodo_captura' => 'BIOMETRIC', 'secuencia_dispositivo' => 10, 'processing_status' => 'RECEIVED',
        'integrity_version' => 'v1', 'integrity_key_id' => 'k1', 'integrity_seal' => 'SECRET-HMAC-HEX-NEVER-EXPOSE',
    ],
    [
        'id' => 2, 'event_uuid' => '550e8400-e29b-41d4-a716-446655440002', 'id_dispositivo' => 1,
        'id_estacion_resuelta' => 10, 'id_personal_resuelto' => 1001,
        'source_timestamp_raw' => '2026-12-08T15:00:00-06:00', 'source_timezone_reported' => 'America/Mexico_City',
        'effective_timezone' => 'America/Mexico_City', 'timezone_fallback_applied' => 0,
        'ocurrido_at_utc' => '2026-12-08 21:00:00', 'recibido_at_utc' => '2026-12-08 21:01:00',
        'metodo_captura' => 'PIN', 'secuencia_dispositivo' => 11, 'processing_status' => 'RECEIVED',
        'integrity_version' => null, 'integrity_key_id' => null, 'integrity_seal' => null,
    ],
    [
        'id' => 3, 'event_uuid' => '550e8400-e29b-41d4-a716-446655440099', 'id_dispositivo' => 1,
        'id_estacion_resuelta' => 99, 'id_personal_resuelto' => 2002,
        'source_timestamp_raw' => '2026-12-08T08:00:00-06:00', 'source_timezone_reported' => 'America/Mexico_City',
        'effective_timezone' => 'America/Mexico_City', 'timezone_fallback_applied' => 0,
        'ocurrido_at_utc' => '2026-12-08 14:00:00', 'recibido_at_utc' => '2026-12-08 14:00:01',
        'metodo_captura' => 'BIOMETRIC', 'secuencia_dispositivo' => 1, 'processing_status' => 'RECEIVED',
        'integrity_version' => 'v1', 'integrity_key_id' => 'k1', 'integrity_seal' => 'OTHER-STATION-HMAC',
    ],
]);
$capsule->table('op_rh_v2_jornadas_programadas')->insert([
    ['id' => 100, 'id_personal' => 1001, 'id_estacion' => 10, 'fecha_jornada_local' => '2026-12-08', 'tipo_jornada' => 'DIURNA', 'timezone_local' => 'America/Mexico_City'],
]);
$capsule->table('op_rh_v2_pareos_jornada')->insert([
    ['id' => 200, 'id_jornada_programada' => 100, 'id_personal' => 1001, 'id_estacion' => 10, 'fecha_jornada_local' => '2026-12-08', 'revision_numero' => 1, 'estado_completitud_l2' => 'COMPLETE', 'estado_pareo' => 'PAIRED', 'creado_at_utc' => '2026-12-08 21:05:00'],
]);
$capsule->table('op_rh_v2_pareos_segmentos')->insert([
    ['id_pareo_jornada' => 200, 'ordinal_segmento' => 1, 'id_marcacion_entrada' => 1, 'id_marcacion_salida' => 2, 'estado_segmento' => 'COMPLETE'],
]);
$capsule->table('op_rh_v2_calculos_jornada')->insert([
    ['id_jornada_programada' => 100, 'id_pareo_jornada' => 200, 'id_personal' => 1001, 'id_estacion' => 10, 'fecha_jornada_local' => '2026-12-08', 'revision_numero' => 1, 'estado_calculo' => 'INCOMPLETE_PROVISIONAL', 'segundos_programados_totales' => 28800, 'segundos_trabajados_totales' => 32400, 'segundos_candidatos_fuera_horario' => 3600, 'creado_at_utc' => '2026-12-08 21:06:00'],
]);
$capsule->table('op_rh_v2_incidencias_maestro')->insert([
    ['id' => 300, 'uuid_incidencia' => '660e8400-e29b-41d4-a716-446655440000', 'id_personal' => 1001, 'id_localidad' => 1, 'tipo_incidencia' => 'VACATION', 'fecha_inicio_local' => '2026-12-08', 'fecha_fin_local' => '2026-12-09', 'estado_actual' => 'PENDING_APPROVAL', 'revision_actual' => 1],
]);
$capsule->table('op_rh_v2_incidencias_revisiones')->insert([
    ['id_incidencia_maestro' => 300, 'revision_numero' => 1, 'estado_revision' => 'PENDING_APPROVAL', 'motivo' => 'Vacaciones anuales', 'creado_por_usuario_id' => 50, 'creado_at_utc' => '2026-12-08 16:00:00'],
]);
$capsule->table('op_rh_v2_solicitudes_acceso_temporal')->insert([
    ['request_uuid' => '770e8400-e29b-41d4-a716-446655440000', 'id_estacion' => 10, 'id_personal_resuelto' => 1001, 'reason' => 'Dedo lastimado', 'status' => 'AUTHORIZED', 'pin_hash' => 'SECRET-PIN-HASH-NEVER-EXPOSE', 'requested_at_utc' => '2026-12-08 15:00:00', 'authorized_by_user_id' => 19],
]);
$capsule->table('op_rh_v2_device_link_tokens')->insert([
    ['token_sha256' => 'SECRET-LINK-TOKEN-SHA256-NEVER-EXPOSE', 'id_dispositivo' => 1, 'id_estacion' => 10, 'emitido_por_usuario_id' => 19, 'emitido_at_utc' => '2026-12-08 14:00:00'],
]);
$capsule->table('op_rh_v2_device_biometric_grants')->insert([
    ['id_dispositivo' => 1, 'id_estacion' => 10, 'id_credencial' => 77, 'activo' => 1],
]);

$svc = new ChecadorAuditSqlReadService(
    stationResolver: static fn(int $locId): ?int => $locId === 1 ? 10 : null,
    departmentChecker: static fn(int $locId): bool => $locId === 9,
    clock: static fn(): DateTimeImmutable => new DateTimeImmutable('2026-12-08 22:00:00', new DateTimeZone('UTC')),
    payrollComparisonReader: static fn(): array => ['ok' => true, 'authorized' => true, 'receipts_count' => 2, 'message' => 'Referencia no monetaria disponible.']
);
$scope = $svc->resolveScope([['id' => 1, 'nombre' => 'Interlomas']]);

// Tab 1: Executive summary
$sum = $svc->readExecutiveSummary($scope, '2026-12-07', '2026-12-13');
$assert($sum['ok'] === true, 'Summary read succeeds on isolated fixture');
$assert(($sum['data']['kpis']['punches_total']['value'] ?? -1) === 2, 'Summary counts ONLY in-scope station punches (excludes station 99)');
$assert(($sum['data']['kpis']['punches_biometric']['value'] ?? -1) === 1 && ($sum['data']['kpis']['punches_pin']['value'] ?? -1) === 1, 'Summary splits biometric and PIN counts accurately');
$assert(($sum['data']['kpis']['punches_with_seal']['value'] ?? -1) === 1 && ($sum['data']['kpis']['punches_without_seal']['value'] ?? -1) === 1, 'Summary distinguishes sealed vs unsealed punches');
$assert(($sum['data']['kpis']['journeys_processed']['value'] ?? -1) === 1 && ($sum['data']['kpis']['journeys_incomplete']['value'] ?? -1) === 1, 'Summary counts processed and incomplete journeys');
$assert(($sum['data']['kpis']['pending_incidences']['value'] ?? -1) === 1, 'Summary counts pending M06 incidences');
$assert(!array_key_exists('compliance_percentage', $sum['data']), 'Summary must never emit a synthetic global compliance percentage');

// Tab 2: Attendance & Punch Detail (no HMAC seal content exposed, out-of-scope denied)
$att = $svc->readAttendanceRecords($scope, '2026-12-07', '2026-12-13');
$assert($att['ok'] === true && count($att['data']['items']) === 2, 'Attendance returns only in-scope punches');
$attJson = json_encode($att, JSON_THROW_ON_ERROR);
$assert(!str_contains($attJson, 'SECRET-HMAC-HEX-NEVER-EXPOSE'), 'Attendance list must NEVER expose raw HMAC seal content');
$assert(($att['data']['items'][0]['labor_date'] ?? null) === '2026-12-08', 'Credited labor date comes from persisted pairing');

$detailOk = $svc->readPunchDetail($scope, '550e8400-e29b-41d4-a716-446655440001');
$assert($detailOk['ok'] === true && ($detailOk['data']['punch']['has_seal'] ?? false) === true, 'Authorized punch detail reports seal presence');
$assert(!str_contains(json_encode($detailOk, JSON_THROW_ON_ERROR), 'SECRET-HMAC-HEX-NEVER-EXPOSE'), 'Punch detail must NEVER expose HMAC seal content');
$assert(($detailOk['data']['punch']['cryptographic_verification_status'] ?? '') === ChecadorAuditSqlReadService::STATE_PENDING_VALIDATION, 'Cryptographic validity stays pending_validation');

$detailDenied = $svc->readPunchDetail($scope, '550e8400-e29b-41d4-a716-446655440099');
$assert($detailDenied['ok'] === false && $detailDenied['status'] === 404, 'Out-of-scope station punch UUID must be rejected');

// Tab 3: Journeys
$jour = $svc->readJourneys($scope, '2026-12-07', '2026-12-13');
$assert($jour['ok'] === true && count($jour['data']['items']) === 1, 'Journeys returns persisted provenance chain');
$assert(($jour['data']['items'][0]['audit_state'] ?? '') === ChecadorAuditSqlReadService::STATE_PENDING_VALIDATION, 'Incomplete/provisional calculation is classified as pending_validation');
$assert(($jour['data']['items'][0]['chain']['linked_punches_count'] ?? 0) === 2, 'Verifiable chain counts linked punches accurately');

// Tab 4: Labor Compliance (non-retroactive rule versioning + no false overtime claim)
$comp2026 = $svc->readLaborCompliance($dirUser, $scope, '2026-12-07', '2026-12-13');
$assert($comp2026['ok'] === true && ($comp2026['data']['rule_version']['start_year_policy']['ordinary_weekly_max_hours'] ?? 0) === 48, '2026 period uses 48h rule (never applies 46h/40h retroactively)');
$comp2030 = $svc->readLaborCompliance($dirUser, $scope, '2030-01-07', '2030-01-13');
$assert(($comp2030['data']['rule_version']['start_year_policy']['ordinary_weekly_max_hours'] ?? 0) === 40
    && ($comp2030['data']['rule_version']['start_year_policy']['extraordinary_weekly_reference_hours'] ?? 0) === 12,
    '2030 period uses 40h / 12h versioned rule');
$compByKey = array_column($comp2026['data']['controls'], null, 'key');
$assert(($compByKey['daily_ordinary_limit']['state'] ?? '') === ChecadorAuditSqlReadService::STATE_REVIEW_REQUIRED, '9h worked on DIURNA (8h ref) triggers review_required');
$assert(($compByKey['outside_schedule_time']['state'] ?? '') === ChecadorAuditSqlReadService::STATE_REVIEW_REQUIRED
    && str_contains((string) ($compByKey['outside_schedule_time']['limitation'] ?? ''), 'NO se clasifican automáticamente'),
    'Out-of-schedule time triggers review without auto-classifying as recognized/paid overtime');
$assert(($compByKey['mandatory_holidays']['state'] ?? '') === ChecadorAuditSqlReadService::STATE_UNAVAILABLE, 'Mandatory holidays without official catalog returns control_unavailable');

// Tab 5: Devices
$devs = $svc->readDevices($scope, '2026-12-07', '2026-12-13');
$assert($devs['ok'] === true && count($devs['data']['devices']) === 1, 'Devices lists authorized reader');
$assert(str_contains((string) ($devs['data']['devices'][0]['clock_status_label'] ?? ''), 'no acredita sincronización independiente'), 'SYNCED telemetry never declares independent synchronization');

// Tab 6: Administrative History (no pin_hash / token_sha256 leakage!)
$hist = $svc->readAdministrativeHistory($scope, '2026-12-07', '2026-12-13');
$assert($hist['ok'] === true && count($hist['data']['items']) === 3, 'History aggregates incidence, temp access, and device link events');
$histJson = json_encode($hist, JSON_THROW_ON_ERROR);
$assert(!str_contains($histJson, 'SECRET-PIN-HASH-NEVER-EXPOSE') && !str_contains($histJson, 'SECRET-LINK-TOKEN-SHA256-NEVER-EXPOSE'), 'History must NEVER expose pin_hash or token_sha256');
$assert(count($hist['data']['limitations'] ?? []) >= 2, 'History explicitly documents M06 prior-date and SQL-immutability limitations');

// Tab 7: Labor File (in-scope allowed, out-of-scope worker 2002 denied with 403)
$lfOk = $svc->readLaborFile($dirUser, $scope, 1001, '2026-12-07', '2026-12-13');
$assert($lfOk['ok'] === true && ($lfOk['data']['worker']['full_name'] ?? '') === 'Juan Pérez' && count($lfOk['data']['incidences']) === 1, 'In-scope worker labor file consolidates evidence');
$assert(count($lfOk['data']['missing_evidence']) === 3, 'Labor file explicitly lists missing contracted hours, Art. 132-XXXIV agreement, and deferred export');

$lfDenied = $svc->readLaborFile($dirUser, $scope, 2002, '2026-12-07', '2026-12-13');
$assert($lfDenied['ok'] === false && $lfDenied['status'] === 403, 'Out-of-scope worker in Labor File must be rejected with 403');

// Tab 8: Integrity & Privacy (A/B/C separation, zero hardcoded counts)
$int = $svc->readIntegrityAndPrivacy($scope, '2026-12-07', '2026-12-13');
$assert($int['ok'] === true
    && ($int['data']['section_a_technical_controls']['punches_seal_stats']['total_queried'] ?? -1) === 2
    && ($int['data']['section_a_technical_controls']['biometric_grants_metadata']['active'] ?? -1) === 1
    && count($int['data']['section_b_independent_verifications']) === 3
    && count($int['data']['section_c_legal_documentary_requirements']) === 5,
    'Integrity & Privacy cleanly separates A/B/C sections with live counts');

// ---------------------------------------------------------------------------
// 2b. AUD01.3 Regressions: executive summary, 130-day stale communication,
//     temporal separation, zero-incidence compliance, Spanish translations &
//     optional-source fault isolation in Labor File
// ---------------------------------------------------------------------------
// Insert historical Level 2 window from August & October (outside Dec 9)
$capsule->table('op_rh_v2_level2_window_evaluations')->insert([
    [
        'evaluation_ref' => 'eval-aug-01', 'id_estacion' => 10,
        'window_from_utc' => '2026-08-01 07:55:00', 'window_to_utc' => '2026-08-01 08:15:00',
        'delivery_completeness' => 'VERIFIED', 'operational_coverage' => 'INCOMPLETE',
        'window_level2_status' => 'INCOMPLETE', 'evaluated_at_utc' => '2026-10-05 20:55:59',
    ],
    [
        'evaluation_ref' => 'eval-oct-12', 'id_estacion' => 10,
        'window_from_utc' => '2026-10-12 06:00:00', 'window_to_utc' => '2026-10-13 06:00:00',
        'delivery_completeness' => 'VERIFIED', 'operational_coverage' => 'UNKNOWN',
        'window_level2_status' => 'UNKNOWN', 'evaluated_at_utc' => '2026-10-13 17:03:21',
    ],
]);

// Simulate 130-day stale telemetry (2026-08-01) evaluated on 2026-12-09
$capsule->table('op_rh_v2_dispositivo_telemetria')->delete();
$capsule->table('op_rh_v2_dispositivo_telemetria')->insert([
    ['id_dispositivo' => 1, 'device_generation' => 2, 'telemetry_sequence' => 1, 'observado_at_utc' => '2026-08-01 08:15:00', 'server_received_at_utc' => '2026-08-01 08:15:05', 'battery_level' => 90, 'network_status' => 'CONNECTED', 'clock_status' => 'SYNCED'],
]);
$staleSvc = new ChecadorAuditSqlReadService(
    stationResolver: static fn(int $locId): ?int => $locId === 1 ? 10 : null,
    departmentChecker: static fn(int $locId): bool => $locId === 9,
    clock: static fn(): DateTimeImmutable => new DateTimeImmutable('2026-12-09 14:00:00', new DateTimeZone('UTC')),
    payrollComparisonReader: static fn(): array => ['ok' => false, 'authorized' => false, 'message' => 'Sin doble autorización.']
);

$sumDec9 = $staleSvc->readExecutiveSummary($scope, '2026-12-09', '2026-12-09');
$assert($sumDec9['ok'] === true
    && count($sumDec9['data']['executive_groups'] ?? []) === 6
    && count($sumDec9['data']['operative_status'] ?? []) === 6,
    'AUD01.3 summary provides 6 executive groups and 6 separate operative status components');
$assert(($sumDec9['data']['last_communication']['state'] ?? '') !== ChecadorAuditSqlReadService::STATE_NO_FINDINGS
    && ($sumDec9['data']['last_communication']['is_historical'] ?? false) === true,
    'AUD01.3 stale/historical communication NEVER receives green evaluated_no_findings state');
$assert(($sumDec9['data']['alerts_summary']['can_conclude_normal_operation'] ?? true) === false
    && ($sumDec9['data']['alerts_summary']['unevaluated_controls_count'] ?? 0) > 0
    && count($sumDec9['data']['alerts'] ?? []) >= 1,
    'AUD01.3 summary prevents false "no alerts = normal operation" when communication is historical or controls are unevaluated');

// Temporal separation in Devices (Dec 9 filter excludes Aug/Oct evaluations from in-period list while preserving historical)
$devDec9 = $staleSvc->readDevices($scope, '2026-12-09', '2026-12-09');
$assert($devDec9['ok'] === true
    && count($devDec9['data']['level2_windows_in_period'] ?? []) === 0
    && count($devDec9['data']['level2_windows_historical'] ?? []) === 2,
    'AUD01.3 Devices separates Dec 9 period evaluations (0) from historical Aug/Oct evaluations (2)');
$assert(($devDec9['data']['devices'][0]['is_historical_outside_period'] ?? false) === true
    && ($devDec9['data']['devices'][0]['period_punches_count'] ?? -1) === 0
    && ($devDec9['data']['devices'][0]['device_status'] ?? '') === 'ACTIVE'
    && ($devDec9['data']['devices'][0]['device_status_label'] ?? '') === 'Activo',
    'AUD01.3 Devices preserves internal status ACTIVE while translating visible label to Activo and flagging historical status');
$histWin = $devDec9['data']['level2_windows_historical'][0] ?? [];
$assert(($histWin['delivery_completeness'] ?? '') === 'VERIFIED'
    && ($histWin['delivery_completeness_label'] ?? '') === 'Verificado'
    && ($histWin['window_status'] ?? '') === 'UNKNOWN'
    && ($histWin['window_status_label'] ?? '') === 'No determinado',
    'AUD01.3 delivery verification preserves internal VERIFIED/UNKNOWN codes and provides Mexican Spanish labels');

// Compliance on incomplete week (Dec 9) & multi-year crossing (2026->2027) & zero incidences
$compDec9 = $staleSvc->readLaborCompliance($dirUser, $scope, '2026-12-09', '2026-12-09');
$assert(($compDec9['data']['rule_version']['is_incomplete_week_range'] ?? false) === true
    && !empty($compDec9['data']['rule_version']['incomplete_week_notice']),
    'AUD01.3 Compliance flags incomplete week ranges (< 7 days)');
$compCross = $staleSvc->readLaborCompliance($dirUser, $scope, '2026-12-28', '2027-01-03');
$assert(($compCross['data']['rule_version']['spans_multiple_years'] ?? false) === true
    && !empty($compCross['data']['rule_version']['multi_year_notice']),
    'AUD01.3 Compliance flags periods crossing legal years (2026 -> 2027)');
$compZeroInc = $staleSvc->readLaborCompliance($dirUser, $scope, '2026-11-01', '2026-11-07');
$compZeroByKey = array_column($compZeroInc['data']['controls'], null, 'key');
$assert(($compZeroByKey['justified_incidences']['state'] ?? '') !== ChecadorAuditSqlReadService::STATE_NO_FINDINGS
    && ($compZeroByKey['justified_incidences']['state_label'] ?? '') === 'Sin incidencias registradas',
    'AUD01.3 zero incidences shows "Sin incidencias registradas" and never claims integral compliance');

// Integrity & Privacy: zero RAW_PUNCH_KEY_RING in JSON, scoped biometric statement, trigger count != verified immutability
$intJson = json_encode($int, JSON_THROW_ON_ERROR);
$assert(!str_contains($intJson, 'RAW_PUNCH_KEY_RING'), 'AUD01.3 executive JSON responses never expose environment variable names like RAW_PUNCH_KEY_RING');
$assert(str_contains((string) ($int['data']['section_a_technical_controls']['biometric_protection_guarantee'] ?? ''), 'módulo Auditoría')
    && str_contains((string) ($int['data']['section_a_technical_controls']['immutability_verification_note'] ?? ''), 'no acredita por sí solo'),
    'AUD01.3 Integrity & Privacy scopes biometric guarantee to Auditoría module and distinguishes trigger count from verified immutability');

// ---------------------------------------------------------------------------
// 2c. AUD01.4 Regressions: false-zero overtime fix, empty integrity card,
//     open/elapsed/closed/incomplete period handling, and filter scope clarity
// ---------------------------------------------------------------------------
// §3 Empty integrity card must display "Sin marcaciones en el periodo" (never "0 / 0")
$execGroupsDec9 = array_column($sumDec9['data']['executive_groups'] ?? [], null, 'key');
$assert(($execGroupsDec9['integrity_controls']['value_display'] ?? '') === 'Sin marcaciones en el periodo'
    && ($execGroupsDec9['integrity_controls']['state'] ?? '') === ChecadorAuditSqlReadService::STATE_PENDING_VALIDATION
    && count($execGroupsDec9['integrity_controls']['details'] ?? []) >= 3,
    'AUD01.4 empty integrity card displays "Sin marcaciones en el periodo" instead of "0 / 0" while keeping counts in expandable detail');

// §2 False-zero overtime fix: 0 journeys -> null + "Tiempo fuera de horario: No determinado"
$lfZeroJourneys = $staleSvc->readLaborFile($dirUser, $scope, 1001, '2026-12-09', '2026-12-09');
$assert($lfZeroJourneys['ok'] === true
    && count($lfZeroJourneys['data']['journeys'] ?? []) === 0
    && array_key_exists('outside_schedule_minutes_total', $lfZeroJourneys['data'])
    && $lfZeroJourneys['data']['outside_schedule_minutes_total'] === null
    && ($lfZeroJourneys['data']['outside_schedule_minutes_display'] ?? '') === 'Tiempo fuera de horario: No determinado',
    'AUD01.4 Labor File with 0 journeys reports "Tiempo fuera de horario: No determinado" (never 0.0 h)');

// §2 Legitimate zero overtime preserved when a persisted calculation exists with 0 outside-schedule seconds
$capsule->table('op_rh_v2_jornadas_programadas')->insert([
    ['id' => 101, 'id_personal' => 1001, 'id_estacion' => 10, 'fecha_jornada_local' => '2026-11-18', 'tipo_jornada' => 'DIURNA', 'timezone_local' => 'America/Mexico_City'],
]);
$capsule->table('op_rh_v2_calculos_jornada')->insert([
    ['id_jornada_programada' => 101, 'id_pareo_jornada' => null, 'id_personal' => 1001, 'id_estacion' => 10, 'fecha_jornada_local' => '2026-11-18', 'revision_numero' => 1, 'estado_calculo' => 'COMPLETE', 'segundos_programados_totales' => 28800, 'segundos_trabajados_totales' => 28800, 'segundos_candidatos_fuera_horario' => 0, 'creado_at_utc' => '2026-11-18 22:00:00'],
]);
$lfLegitZero = $staleSvc->readLaborFile($dirUser, $scope, 1001, '2026-11-16', '2026-11-22');
$assert($lfLegitZero['ok'] === true
    && $lfLegitZero['data']['outside_schedule_minutes_total'] === 0.0
    && ($lfLegitZero['data']['outside_schedule_minutes_display'] ?? '') === 'Tiempo fuera de horario: 0.0 h',
    'AUD01.4 Labor File preserves legitimate 0.0 h when persisted journey calculations actually exist');

// §4 Open calendar week (includes future days relative to 2026-12-09 clock) vs elapsed incomplete vs closed week
$compOpenWeek = $staleSvc->readLaborCompliance($dirUser, $scope, '2026-12-07', '2026-12-13');
$openByKey = array_column($compOpenWeek['data']['controls'], null, 'key');
$assert(($compOpenWeek['data']['period_classification']['code'] ?? '') === 'open_calendar_period'
    && ($compOpenWeek['data']['period_classification']['includes_future_days'] ?? false) === true
    && ($openByKey['weekly_ordinary_limit']['state'] ?? '') !== ChecadorAuditSqlReadService::STATE_NO_FINDINGS
    && ($openByKey['weekly_rest']['state'] ?? '') !== ChecadorAuditSqlReadService::STATE_NO_FINDINGS
    && ($openByKey['daily_ordinary_limit']['state'] ?? '') === ChecadorAuditSqlReadService::STATE_REVIEW_REQUIRED,
    'AUD01.4 open calendar week with future days blocks conclusive green weekly status while keeping accredited partial observations');

$compElapsedIncomplete = $staleSvc->readLaborCompliance($dirUser, $scope, '2026-11-01', '2026-11-07');
$assert(($compElapsedIncomplete['data']['period_classification']['code'] ?? '') === 'elapsed_incomplete_evidence',
    'AUD01.4 elapsed week with missing calculations is classified as elapsed_incomplete_evidence');

$compClosedWeek = $staleSvc->readLaborCompliance($dirUser, $scope, '2026-11-16', '2026-11-22');
$assert(($compClosedWeek['data']['period_classification']['code'] ?? '') === 'closed_week',
    'AUD01.4 elapsed week with complete persisted calculations is classified as closed_week');

// §6 Filter scope clarity across worker-filtered and station-wide tabs
$sumWorkerScoped = $staleSvc->readExecutiveSummary($scope, '2026-12-09', '2026-12-09', 1001);
$assert(($sumWorkerScoped['data']['worker_filter_applied'] ?? false) === true
    && str_contains((string) ($sumWorkerScoped['data']['filter_scope_note'] ?? ''), 'Filtro de colaborador aplicado')
    && ($devDec9['data']['worker_filter_applied'] ?? true) === false
    && ($int['data']['worker_filter_applied'] ?? true) === false,
    'AUD01.4 clearly distinguishes worker-filtered indicators from station/institutional controls');

// ---------------------------------------------------------------------------
// 2d. AUD01.5 PREPROD Reconciliation Fixtures:
//     - 16 BIOMETRIC + 1 TEMPORARY_CODE (+ unknown method reconciliation)
//     - Multiple calculation revisions per journey (NO duplication in Summary/Compliance)
//     - PENDING_SYNC / PENDING_SYNC_COMPLETION classification & no false 0.0 h
//     - Level 2 window deduplication + delivery vs coverage separation (>50 historical rows)
//     - Active VARCHAR device_generation vs CLOSED historical generation (never cast to 0)
//     - Unaccredited labor date canonical reason (never substitutes civil capture date)
//     - Complete Spanish executive translations
// ---------------------------------------------------------------------------
$schema->create('op_rh_v2_dispositivo_generaciones_v5check', static function (Blueprint $t): void {
    $t->increments('id');
});
$schema->drop('op_rh_v2_dispositivo_generaciones_v5check');

// Dedicated isolated SQLite connection for clean AUD01.5 PREPROD scenarios
$aud5Capsule = new Capsule();
$aud5Capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'default');
$aud5Capsule->setAsGlobal();
$aud5Capsule->bootEloquent();
$s5 = Capsule::schema('default');

$s5->create('op_rh_personal', static function (Blueprint $t): void {
    $t->integer('id')->primary();
    $t->string('nombre_completo');
    $t->string('no_colaborador')->nullable();
    $t->integer('id_estacion')->nullable();
    $t->integer('puesto')->nullable();
    $t->integer('estado')->default(1);
});
$s5->create('op_rh_v2_dispositivos', static function (Blueprint $t): void {
    $t->integer('id')->primary();
    $t->string('uuid_dispositivo');
    $t->integer('id_estacion');
    $t->string('nombre');
    $t->string('timezone')->nullable();
    $t->string('estado');
    $t->dateTime('creado_at')->nullable();
});
$s5->create('op_rh_v2_dispositivo_generaciones', static function (Blueprint $t): void {
    $t->increments('id');
    $t->integer('id_dispositivo');
    $t->string('device_generation');
    $t->string('estado');
    $t->dateTime('registrado_at_utc')->nullable();
    $t->dateTime('cerrado_at_utc')->nullable();
});
$s5->create('op_rh_v2_dispositivo_telemetria', static function (Blueprint $t): void {
    $t->increments('id');
    $t->integer('id_dispositivo');
    $t->string('device_generation')->nullable();
    $t->integer('telemetry_sequence')->nullable();
    $t->dateTime('observado_at_utc')->nullable();
    $t->dateTime('server_received_at_utc')->nullable();
    $t->integer('battery_level')->nullable();
    $t->string('network_status')->nullable();
    $t->string('clock_status')->nullable();
});
$s5->create('op_rh_v2_marcaciones_crudas', static function (Blueprint $t): void {
    $t->increments('id');
    $t->string('event_uuid');
    $t->integer('id_dispositivo')->nullable();
    $t->integer('id_estacion_resuelta');
    $t->integer('id_personal_resuelto')->nullable();
    $t->string('source_timestamp_raw')->nullable();
    $t->string('source_timezone_reported')->nullable();
    $t->string('effective_timezone')->nullable();
    $t->integer('timezone_fallback_applied')->default(0);
    $t->dateTime('ocurrido_at_utc');
    $t->dateTime('recibido_at_utc');
    $t->string('metodo_captura')->nullable();
    $t->integer('secuencia_dispositivo')->nullable();
    $t->string('processing_status')->nullable();
    $t->text('validation_flags')->nullable();
    $t->string('integrity_version')->nullable();
    $t->string('integrity_key_id')->nullable();
    $t->string('integrity_seal')->nullable();
});
$s5->create('op_rh_v2_jornadas_programadas', static function (Blueprint $t): void {
    $t->integer('id')->primary();
    $t->integer('id_personal');
    $t->integer('id_estacion');
    $t->date('fecha_jornada_local');
    $t->string('tipo_jornada')->nullable();
    $t->dateTime('scheduled_start_utc')->nullable();
    $t->dateTime('scheduled_end_utc')->nullable();
    $t->string('timezone_local')->nullable();
});
$s5->create('op_rh_v2_pareos_jornada', static function (Blueprint $t): void {
    $t->integer('id')->primary();
    $t->integer('id_jornada_programada');
    $t->integer('id_personal');
    $t->integer('id_estacion');
    $t->date('fecha_jornada_local');
    $t->integer('revision_numero')->default(1);
    $t->string('estado_completitud_l2')->nullable();
    $t->string('estado_pareo')->nullable();
    $t->dateTime('creado_at_utc')->nullable();
});
$s5->create('op_rh_v2_pareos_segmentos', static function (Blueprint $t): void {
    $t->increments('id');
    $t->integer('id_pareo_jornada');
    $t->integer('ordinal_segmento');
    $t->integer('id_marcacion_entrada')->nullable();
    $t->integer('id_marcacion_salida')->nullable();
    $t->string('estado_segmento')->nullable();
});
$s5->create('op_rh_v2_calculos_jornada', static function (Blueprint $t): void {
    $t->increments('id');
    $t->integer('id_jornada_programada');
    $t->integer('id_pareo_jornada')->nullable();
    $t->integer('id_personal');
    $t->integer('id_estacion');
    $t->date('fecha_jornada_local');
    $t->integer('revision_numero')->default(1);
    $t->string('estado_calculo');
    $t->integer('segundos_programados_totales')->nullable();
    $t->integer('segundos_trabajados_totales')->nullable();
    $t->integer('segundos_candidatos_fuera_horario')->nullable();
    $t->dateTime('creado_at_utc')->nullable();
});
$s5->create('op_rh_v2_evaluaciones_administrativas', static function (Blueprint $t): void {
    $t->increments('id');
    $t->integer('id_jornada_programada');
    $t->integer('id_calculo_jornada')->nullable();
    $t->integer('revision_numero')->default(1);
    $t->string('estado_evaluacion');
    $t->string('estado_revision_humana')->nullable();
    $t->dateTime('creado_at_utc')->nullable();
});
$s5->create('op_rh_v2_level2_window_evaluations', static function (Blueprint $t): void {
    $t->increments('id');
    $t->string('evaluation_ref');
    $t->integer('id_estacion');
    $t->dateTime('window_from_utc');
    $t->dateTime('window_to_utc');
    $t->string('delivery_completeness')->nullable();
    $t->string('operational_coverage')->nullable();
    $t->string('time_window_attribution')->nullable();
    $t->string('window_level2_status')->nullable();
    $t->integer('has_zero_governed_events')->default(0);
    $t->dateTime('evaluated_at_utc')->nullable();
});

$aud5Capsule->table('op_rh_personal')->insert([
    ['id' => 501, 'nombre_completo' => 'Colaborador Real A', 'no_colaborador' => '5001', 'id_estacion' => 10, 'puesto' => 4, 'estado' => 1],
    ['id' => 502, 'nombre_completo' => 'Colaborador Sin Turno', 'no_colaborador' => '5002', 'id_estacion' => 10, 'puesto' => 4, 'estado' => 1],
]);
$aud5Capsule->table('op_rh_v2_dispositivos')->insert([
    ['id' => 10, 'uuid_dispositivo' => 'dev-preprod-win', 'id_estacion' => 10, 'nombre' => 'Lector Windows Piloto Preprod', 'timezone' => 'America/Mexico_City', 'estado' => '1', 'creado_at' => '2026-10-01 00:00:00'],
]);
// CLOSED generation sorts lexicographically AFTER ACTIVE generation to reproduce PREPROD bug
$aud5Capsule->table('op_rh_v2_dispositivo_generaciones')->insert([
    ['id' => 1, 'id_dispositivo' => 10, 'device_generation' => 'gen-z-20261001-legacy', 'estado' => 'CLOSED', 'registrado_at_utc' => '2026-10-01 00:00:00', 'cerrado_at_utc' => '2026-11-15 00:00:00'],
    ['id' => 2, 'id_dispositivo' => 10, 'device_generation' => 'gen-a-20261201-active', 'estado' => 'ACTIVE', 'registrado_at_utc' => '2026-12-01 00:00:00', 'cerrado_at_utc' => null],
]);
$aud5Capsule->table('op_rh_v2_dispositivo_telemetria')->insert([
    ['id_dispositivo' => 10, 'device_generation' => 'gen-a-20261201-active', 'telemetry_sequence' => 12, 'observado_at_utc' => '2026-12-09 13:00:00', 'server_received_at_utc' => '2026-12-09 13:00:05', 'battery_level' => 100, 'network_status' => 'CONNECTED', 'clock_status' => 'SYNCED'],
]);

// 16 BIOMETRIC + 1 TEMPORARY_CODE = 17 punches
$punchBatch = [];
for ($i = 1; $i <= 16; $i++) {
    $punchBatch[] = [
        'id' => $i, 'event_uuid' => sprintf('880e8400-e29b-41d4-a716-44665544%04d', $i),
        'id_dispositivo' => 10, 'id_estacion_resuelta' => 10, 'id_personal_resuelto' => $i === 16 ? 502 : 501,
        'effective_timezone' => 'America/Mexico_City', 'ocurrido_at_utc' => '2026-12-07 14:00:00', 'recibido_at_utc' => '2026-12-07 14:00:05',
        'metodo_captura' => 'BIOMETRIC', 'secuencia_dispositivo' => $i, 'processing_status' => 'RECEIVED', 'integrity_seal' => 'SEAL-OK',
    ];
}
$punchBatch[] = [
    'id' => 17, 'event_uuid' => '880e8400-e29b-41d4-a716-446655440017',
    'id_dispositivo' => 10, 'id_estacion_resuelta' => 10, 'id_personal_resuelto' => 501,
    'effective_timezone' => 'America/Mexico_City', 'ocurrido_at_utc' => '2026-12-07 20:43:00', 'recibido_at_utc' => '2026-12-07 20:43:04',
    'metodo_captura' => 'TEMPORARY_CODE', 'secuencia_dispositivo' => 17, 'processing_status' => 'RECEIVED', 'integrity_seal' => 'SEAL-OK',
];
$aud5Capsule->table('op_rh_v2_marcaciones_crudas')->insert($punchBatch);

// 3 unique journeys:
// - Journey 500: 4 historical calculation revisions (8h worked + 1h outside schedule each) -> MUST NOT sum to 32h / 4h!
// - Journey 501: PENDING_SYNC_COMPLETION with 0 placeholders -> MUST NOT render false 0.0 h!
// - Journey 502: CALCULATED with legitimate 0 outside schedule -> MUST preserve 0.0 h!
$aud5Capsule->table('op_rh_v2_jornadas_programadas')->insert([
    ['id' => 500, 'id_personal' => 501, 'id_estacion' => 10, 'fecha_jornada_local' => '2026-12-07', 'tipo_jornada' => 'DIURNA', 'timezone_local' => 'America/Mexico_City'],
    ['id' => 501, 'id_personal' => 501, 'id_estacion' => 10, 'fecha_jornada_local' => '2026-12-08', 'tipo_jornada' => 'SCHEDULED', 'timezone_local' => 'America/Mexico_City'],
    ['id' => 502, 'id_personal' => 501, 'id_estacion' => 10, 'fecha_jornada_local' => '2026-12-09', 'tipo_jornada' => 'DIURNA', 'timezone_local' => 'America/Mexico_City'],
]);
$aud5Capsule->table('op_rh_v2_pareos_jornada')->insert([
    ['id' => 600, 'id_jornada_programada' => 500, 'id_personal' => 501, 'id_estacion' => 10, 'fecha_jornada_local' => '2026-12-07', 'revision_numero' => 1, 'estado_completitud_l2' => 'UNKNOWN', 'estado_pareo' => 'EXACT_PAIR'],
    ['id' => 601, 'id_jornada_programada' => 500, 'id_personal' => 501, 'id_estacion' => 10, 'fecha_jornada_local' => '2026-12-07', 'revision_numero' => 2, 'estado_completitud_l2' => 'VERIFIED', 'estado_pareo' => 'EXACT_PAIR'],
    ['id' => 602, 'id_jornada_programada' => 501, 'id_personal' => 501, 'id_estacion' => 10, 'fecha_jornada_local' => '2026-12-08', 'revision_numero' => 1, 'estado_completitud_l2' => 'UNKNOWN', 'estado_pareo' => 'PENDING_SYNC'],
    ['id' => 603, 'id_jornada_programada' => 502, 'id_personal' => 501, 'id_estacion' => 10, 'fecha_jornada_local' => '2026-12-09', 'revision_numero' => 1, 'estado_completitud_l2' => 'VERIFIED', 'estado_pareo' => 'EXACT_PAIR'],
]);
$aud5Capsule->table('op_rh_v2_pareos_segmentos')->insert([
    ['id_pareo_jornada' => 601, 'ordinal_segmento' => 1, 'id_marcacion_entrada' => 1, 'id_marcacion_salida' => 17, 'estado_segmento' => 'COMPLETE'],
]);
$aud5Capsule->table('op_rh_v2_calculos_jornada')->insert([
    // 4 revisions for Journey 500 (naive sum would be 32h worked + 4h outside schedule!)
    ['id_jornada_programada' => 500, 'id_pareo_jornada' => 600, 'id_personal' => 501, 'id_estacion' => 10, 'fecha_jornada_local' => '2026-12-07', 'revision_numero' => 1, 'estado_calculo' => 'CALCULATED', 'segundos_programados_totales' => 28800, 'segundos_trabajados_totales' => 32400, 'segundos_candidatos_fuera_horario' => 3600],
    ['id_jornada_programada' => 500, 'id_pareo_jornada' => 600, 'id_personal' => 501, 'id_estacion' => 10, 'fecha_jornada_local' => '2026-12-07', 'revision_numero' => 2, 'estado_calculo' => 'CALCULATED', 'segundos_programados_totales' => 28800, 'segundos_trabajados_totales' => 32400, 'segundos_candidatos_fuera_horario' => 3600],
    ['id_jornada_programada' => 500, 'id_pareo_jornada' => 601, 'id_personal' => 501, 'id_estacion' => 10, 'fecha_jornada_local' => '2026-12-07', 'revision_numero' => 1, 'estado_calculo' => 'CALCULATED', 'segundos_programados_totales' => 28800, 'segundos_trabajados_totales' => 32400, 'segundos_candidatos_fuera_horario' => 3600],
    ['id_jornada_programada' => 500, 'id_pareo_jornada' => 601, 'id_personal' => 501, 'id_estacion' => 10, 'fecha_jornada_local' => '2026-12-07', 'revision_numero' => 2, 'estado_calculo' => 'CALCULATED', 'segundos_programados_totales' => 28800, 'segundos_trabajados_totales' => 32400, 'segundos_candidatos_fuera_horario' => 3600],
    // Journey 501: PENDING_SYNC_COMPLETION with 0 placeholders
    ['id_jornada_programada' => 501, 'id_pareo_jornada' => 602, 'id_personal' => 501, 'id_estacion' => 10, 'fecha_jornada_local' => '2026-12-08', 'revision_numero' => 1, 'estado_calculo' => 'PENDING_SYNC_COMPLETION', 'segundos_programados_totales' => 28800, 'segundos_trabajados_totales' => 0, 'segundos_candidatos_fuera_horario' => 0],
    // Journey 502: CALCULATED with legitimate 0 outside schedule
    ['id_jornada_programada' => 502, 'id_pareo_jornada' => 603, 'id_personal' => 501, 'id_estacion' => 10, 'fecha_jornada_local' => '2026-12-09', 'revision_numero' => 1, 'estado_calculo' => 'CALCULATED', 'segundos_programados_totales' => 28800, 'segundos_trabajados_totales' => 28800, 'segundos_candidatos_fuera_horario' => 0],
]);
$aud5Capsule->table('op_rh_v2_evaluaciones_administrativas')->insert([
    ['id_jornada_programada' => 502, 'id_calculo_jornada' => 6, 'revision_numero' => 1, 'estado_evaluacion' => 'AUTHORIZED_LATENESS_APPLIED', 'estado_revision_humana' => 'NOT_REQUIRED'],
]);

// Level 2: 2 revisions of SAME in-period window (delivery VERIFIED, coverage INCOMPLETE) + 55 older historical rows!
$l2Batch = [
    ['evaluation_ref' => 'l2-dec-r1', 'id_estacion' => 10, 'window_from_utc' => '2026-12-07 06:00:00', 'window_to_utc' => '2026-12-08 06:00:00', 'delivery_completeness' => 'VERIFIED', 'operational_coverage' => 'INCOMPLETE', 'window_level2_status' => 'INCOMPLETE', 'evaluated_at_utc' => '2026-12-08 07:00:00'],
    ['evaluation_ref' => 'l2-dec-r2', 'id_estacion' => 10, 'window_from_utc' => '2026-12-07 06:00:00', 'window_to_utc' => '2026-12-08 06:00:00', 'delivery_completeness' => 'VERIFIED', 'operational_coverage' => 'INCOMPLETE', 'window_level2_status' => 'INCOMPLETE', 'evaluated_at_utc' => '2026-12-08 08:00:00'],
];
for ($h = 1; $h <= 55; $h++) {
    $day = sprintf('2026-10-%02d', (($h - 1) % 28) + 1);
    $l2Batch[] = [
        'evaluation_ref' => 'l2-hist-' . $h, 'id_estacion' => 10,
        'window_from_utc' => $day . ' 06:00:00', 'window_to_utc' => $day . ' 18:00:00',
        'delivery_completeness' => 'VERIFIED', 'operational_coverage' => 'UNKNOWN',
        'window_level2_status' => 'UNKNOWN', 'evaluated_at_utc' => '2026-12-09 10:00:00',
    ];
}
$aud5Capsule->table('op_rh_v2_level2_window_evaluations')->insert($l2Batch);

$aud5Svc = new ChecadorAuditSqlReadService(
    stationResolver: static fn(int $locId): ?int => $locId === 1 ? 10 : null,
    departmentChecker: static fn(int $locId): bool => $locId === 9,
    clock: static fn(): DateTimeImmutable => new DateTimeImmutable('2026-12-09 14:00:00', new DateTimeZone('UTC'))
);
$aud5Scope = $aud5Svc->resolveScope([['id' => 1, 'nombre' => 'Interlomas']]);

// 1. Capture method reconciliation (16 BIOMETRIC + 1 TEMPORARY_CODE = 17)
$s5Sum = $aud5Svc->readExecutiveSummary($aud5Scope, '2026-12-07', '2026-12-13');
$assert($s5Sum['ok'] === true
    && ($s5Sum['data']['kpis']['punches_total']['value'] ?? -1) === 17
    && ($s5Sum['data']['kpis']['punches_biometric']['value'] ?? -1) === 16
    && ($s5Sum['data']['kpis']['punches_pin']['value'] ?? -1) === 1
    && ($s5Sum['data']['punch_methods_reconciliation']['reconciles'] ?? false) === true,
    'AUD01.5 classifies TEMPORARY_CODE with PIN/temporary code and reconciles 16 + 1 = 17 punches');

// Unrecognized capture method explicitly accounted for without arbitrary reclassification
$aud5Capsule->table('op_rh_v2_marcaciones_crudas')->insert([
    'id' => 18, 'event_uuid' => '880e8400-e29b-41d4-a716-446655440018',
    'id_dispositivo' => 10, 'id_estacion_resuelta' => 10, 'id_personal_resuelto' => 501,
    'effective_timezone' => 'America/Mexico_City', 'ocurrido_at_utc' => '2026-12-07 21:00:00', 'recibido_at_utc' => '2026-12-07 21:00:02',
    'metodo_captura' => 'FUTURE_METHOD_X', 'secuencia_dispositivo' => 18, 'processing_status' => 'RECEIVED', 'integrity_seal' => 'SEAL-OK',
]);
$s5SumUnk = $aud5Svc->readExecutiveSummary($aud5Scope, '2026-12-07', '2026-12-13');
$assert(($s5SumUnk['data']['punch_methods_reconciliation']['total'] ?? -1) === 18
    && ($s5SumUnk['data']['punch_methods_reconciliation']['unknown'] ?? -1) === 1
    && ($s5SumUnk['data']['punch_methods_reconciliation']['reconciles'] ?? false) === true,
    'AUD01.5 accounts for unrecognized capture methods explicitly while reconciling total === 18');

// Attendance method filter 'PIN' matches TEMPORARY_CODE and formats as 'Código temporal'
$s5AttPin = $aud5Svc->readAttendanceRecords($aud5Scope, '2026-12-07', '2026-12-13', null, 'PIN');
$assert($s5AttPin['ok'] === true
    && count($s5AttPin['data']['items']) === 1
    && ($s5AttPin['data']['items'][0]['capture_method_code'] ?? '') === 'TEMPORARY_CODE'
    && ($s5AttPin['data']['items'][0]['capture_method'] ?? '') === 'Código temporal',
    'AUD01.5 PIN filter includes TEMPORARY_CODE and reuses ChecadorPresentationFormatter ("Código temporal")');

// 2. Journey deduplication: 3 unique journeys (NOT 6 raw calculation revisions!), pending_sync = 1
$s5Jour = $aud5Svc->readJourneys($aud5Scope, '2026-12-07', '2026-12-13');
$assert(($s5Sum['data']['journey_reconciliation']['unique_journeys'] ?? -1) === 3
    && ($s5Jour['data']['pagination']['total'] ?? -1) === 3
    && ($s5Sum['data']['journey_reconciliation']['historical_calculation_revisions'] ?? -1) === 6
    && ($s5Sum['data']['journey_reconciliation']['pending_sync'] ?? -1) === 1
    && ($s5Sum['data']['kpis']['journeys_incomplete']['value'] ?? -1) === 1,
    'AUD01.5 reconciles Summary unique journeys (3) with Jornadas list (3), separates 6 historical revisions, and detects PENDING_SYNC_COMPLETION');

// 3. Compliance deduplication: Journey 500 contributes ONCE (9h + 8h = 17h, NOT 36h+; 1 outside-schedule case = 60 min, NOT 4 cases / 240 min!)
$s5Comp = $aud5Svc->readLaborCompliance($dirUser, $aud5Scope, '2026-12-07', '2026-12-13');
$assert($s5Comp['ok'] === true
    && ($s5Comp['data']['deduplication_summary']['unique_journeys_in_period'] ?? -1) === 3
    && ($s5Comp['data']['deduplication_summary']['usable_effective_calculations'] ?? -1) === 2
    && ($s5Comp['data']['deduplication_summary']['pending_or_unusable_calculations'] ?? -1) === 1
    && ($s5Comp['data']['deduplication_summary']['outside_schedule_cases'] ?? -1) === 1
    && ($s5Comp['data']['deduplication_summary']['outside_schedule_minutes_total'] ?? -1.0) === 60.0
    && ($s5Comp['data']['deduplication_summary']['weekly_limit_exceeded_workers'] ?? -1) === 0,
    'AUD01.5 Compliance deduplicates calculation revisions (1 case / 60 min, 0 false weekly breaches) and excludes PENDING_SYNC_COMPLETION from worked totals');

// 4. False zero eliminated on PENDING_SYNC_COMPLETION journey while legitimate 0.0 h preserved on CALCULATED journey + Spanish labels
$jourByDate = [];
foreach ($s5Jour['data']['items'] as $ji) {
    $jourByDate[$ji['labor_date']] = $ji;
}
$assert(array_key_exists('outside_schedule_minutes', $jourByDate['2026-12-08']['chain'])
    && $jourByDate['2026-12-08']['chain']['outside_schedule_minutes'] === null
    && ($jourByDate['2026-12-08']['chain']['calculation_status_label'] ?? '') === 'Pendiente de cierre de sincronización'
    && ($jourByDate['2026-12-08']['schedule_type_label'] ?? '') === 'Jornada programada',
    'AUD01.5 PENDING_SYNC_COMPLETION journey emits null (No determinado) instead of false 0.0 h and translates labels to Spanish');
$assert(($jourByDate['2026-12-09']['chain']['outside_schedule_minutes'] ?? -1.0) === 0.0
    && ($jourByDate['2026-12-09']['chain']['pairing_status_label'] ?? '') === 'Pareo exacto'
    && ($jourByDate['2026-12-09']['chain']['calculation_status_label'] ?? '') === 'Calculado'
    && ($jourByDate['2026-12-09']['chain']['admin_evaluation_status_label'] ?? '') === 'Retardo autorizado aplicado',
    'AUD01.5 CALCULATED journey preserves legitimate 0.0 h and translates EXACT_PAIR / CALCULATED / AUTHORIZED_LATENESS_APPLIED');

// 5. Level 2 reconciliation (Summary === Devices = 1 unique window / 2 revisions, NOT truncated by 55 historical rows!) & delivery vs coverage separation
$s5Dev = $aud5Svc->readDevices($aud5Scope, '2026-12-07', '2026-12-13');
$assert(($s5Sum['data']['delivery_reconciliation']['unique_windows_in_period'] ?? -1) === 1
    && ($s5Dev['data']['level2_summary']['in_period_unique_windows'] ?? -1) === 1
    && ($s5Dev['data']['level2_summary']['in_period_total_revisions'] ?? -1) === 2
    && ($s5Dev['data']['level2_summary']['in_period_delivery_incomplete_count'] ?? -1) === 0
    && ($s5Dev['data']['level2_summary']['in_period_coverage_incomplete_count'] ?? -1) === 1,
    'AUD01.5 reconciles Summary and Devices Level 2 counts (1 unique window / 2 revisions) despite >50 historical rows and separates delivery vs coverage');

// 6. Active VARCHAR device_generation selected over CLOSED lexicographically-greater generation (never cast to 0!)
$dev0 = $s5Dev['data']['devices'][0] ?? [];
$assert(($dev0['generation'] ?? '') === 'gen-a-20261201-active'
    && ($dev0['generation_status_label'] ?? '') === 'Activo'
    && ($dev0['device_status_label'] ?? '') === 'Activo'
    && ($dev0['historical_generations_count'] ?? -1) === 1
    && ($dev0['historical_generations'][0]['generation'] ?? '') === 'gen-z-20261001-legacy',
    'AUD01.5 Devices preserves VARCHAR active generation (never casts to 0) and separates CLOSED historical generation');

// 7. Unaccredited labor date provides canonical reason without assigning civil capture date
$s5AttAll = $aud5Svc->readAttendanceRecords($aud5Scope, '2026-12-07', '2026-12-13', 502);
$assert($s5AttAll['ok'] === true
    && count($s5AttAll['data']['items']) === 1
    && array_key_exists('labor_date', $s5AttAll['data']['items'][0])
    && $s5AttAll['data']['items'][0]['labor_date'] === null
    && ($s5AttAll['data']['items'][0]['labor_date_unaccredited_reason'] ?? '') === 'Sin jornada programada persistida',
    'AUD01.5 explains unaccredited labor date canonically without assigning civil capture date');

// 8. Contiguous Level 2 boundary window [2026-12-06 06:00:00, 2026-12-07 06:00:00) MUST be excluded from Dec 7–13 (half-open boundary)
$aud5Capsule->table('op_rh_v2_level2_window_evaluations')->insert([
    [
        'evaluation_ref' => 'l2-contiguous-prev',
        'id_estacion' => 10,
        'window_from_utc' => '2026-12-06 06:00:00',
        'window_to_utc' => '2026-12-07 06:00:00',
        'delivery_completeness' => 'VERIFIED',
        'operational_coverage' => 'VERIFIED',
        'window_level2_status' => 'VERIFIED',
        'evaluated_at_utc' => '2026-12-07 07:00:00',
    ],
    // NULL and empty-string Level 2 statuses MUST normalize to UNKNOWN (never satisfactory/verified!)
    [
        'evaluation_ref' => 'l2-null-status',
        'id_estacion' => 10,
        'window_from_utc' => '2026-12-08 06:00:00',
        'window_to_utc' => '2026-12-09 06:00:00',
        'delivery_completeness' => null,
        'operational_coverage' => '',
        'window_level2_status' => null,
        'evaluated_at_utc' => '2026-12-09 07:00:00',
    ],
]);
$s5DevEdge = $aud5Svc->readDevices($aud5Scope, '2026-12-07', '2026-12-13');
$s5SumEdge = $aud5Svc->readExecutiveSummary($aud5Scope, '2026-12-07', '2026-12-13');
$inPeriodRefs = array_column($s5DevEdge['data']['level2_windows_in_period'] ?? [], 'evaluation_ref');
$nullWinRow = null;
foreach ($s5DevEdge['data']['level2_windows_in_period'] ?? [] as $wRow) {
    if (($wRow['evaluation_ref'] ?? '') === 'l2-null-status') {
        $nullWinRow = $wRow;
    }
}
$assert(!in_array('l2-contiguous-prev', $inPeriodRefs, true)
    && ($s5DevEdge['data']['level2_summary']['in_period_unique_windows'] ?? -1) === 2
    && ($s5SumEdge['data']['delivery_reconciliation']['unique_windows_in_period'] ?? -1) === 2,
    'AUD01.5 half-open Level 2 boundary excludes contiguous previous window [2026-12-06 06:00, 2026-12-07 06:00) from Dec 7-13');
$assert($nullWinRow !== null
    && ($nullWinRow['delivery_completeness'] ?? '') === 'UNKNOWN'
    && ($nullWinRow['operational_coverage'] ?? '') === 'UNKNOWN'
    && ($nullWinRow['window_status'] ?? '') === 'UNKNOWN'
    && ($s5DevEdge['data']['level2_summary']['in_period_delivery_incomplete_count'] ?? -1) === 1
    && ($s5DevEdge['data']['level2_summary']['in_period_delivery_null_or_unknown_count'] ?? -1) === 1
    && ($s5SumEdge['data']['delivery_reconciliation']['delivery_null_or_unknown_count'] ?? -1) === 1,
    'AUD01.5 Level 2 normalizes NULL/empty statuses to UNKNOWN and counts them as non-verified (never satisfactory)');

// 9. Calculation revision_numero tie breaks deterministically by highest id + separates calculated_valid vs definitive
$aud5Capsule->table('op_rh_v2_calculos_jornada')->insert([
    // Tie on revision_numero = 2 for Journey 500 with newer id and 1800s (30 min) outside schedule -> MUST win over earlier rev=2 (3600s), no duplication!
    [
        'id_jornada_programada' => 500, 'id_pareo_jornada' => 601, 'id_personal' => 501, 'id_estacion' => 10,
        'fecha_jornada_local' => '2026-12-07', 'revision_numero' => 2, 'estado_calculo' => 'CALCULATED',
        'segundos_programados_totales' => 28800, 'segundos_trabajados_totales' => 30600, 'segundos_candidatos_fuera_horario' => 1800,
    ],
]);
// Add Journey 503 with CALCULATED effective metrics but NULL Level 2 completeness -> calculated_valid YES, definitive NO!
$aud5Capsule->table('op_rh_v2_jornadas_programadas')->insert([
    ['id' => 503, 'id_personal' => 501, 'id_estacion' => 10, 'fecha_jornada_local' => '2026-12-10', 'tipo_jornada' => 'DIURNA', 'timezone_local' => 'America/Mexico_City'],
]);
$aud5Capsule->table('op_rh_v2_pareos_jornada')->insert([
    ['id' => 604, 'id_jornada_programada' => 503, 'id_personal' => 501, 'id_estacion' => 10, 'fecha_jornada_local' => '2026-12-10', 'revision_numero' => 1, 'estado_completitud_l2' => null, 'estado_pareo' => 'EXACT_PAIR'],
]);
$aud5Capsule->table('op_rh_v2_calculos_jornada')->insert([
    [
        'id_jornada_programada' => 503, 'id_pareo_jornada' => 604, 'id_personal' => 501, 'id_estacion' => 10,
        'fecha_jornada_local' => '2026-12-10', 'revision_numero' => 1, 'estado_calculo' => 'CALCULATED',
        'segundos_programados_totales' => 28800, 'segundos_trabajados_totales' => 28800, 'segundos_candidatos_fuera_horario' => 0,
    ],
]);
$s5CompTie = $aud5Svc->readLaborCompliance($dirUser, $aud5Scope, '2026-12-07', '2026-12-13');
$s5SumTie = $aud5Svc->readExecutiveSummary($aud5Scope, '2026-12-07', '2026-12-13');
$assert(($s5CompTie['data']['deduplication_summary']['outside_schedule_minutes_total'] ?? -1.0) === 30.0
    && ($s5CompTie['data']['deduplication_summary']['outside_schedule_cases'] ?? -1) === 1
    && ($s5SumTie['data']['journey_reconciliation']['unique_journeys'] ?? -1) === 4
    && ($s5SumTie['data']['journey_reconciliation']['calculated_valid'] ?? -1) === 3
    && ($s5SumTie['data']['journey_reconciliation']['definitive'] ?? -1) === 2,
    'AUD01.5 resolves revision_numero ties deterministically by highest id without duplication and separates calculated_valid (3) vs definitive (2)');

// 10. Credited labor date ignores superseded pairing revisions (punch only linked to obsolete rev=1 pairing is NOT falsely credited)
$aud5Capsule->table('op_rh_v2_pareos_segmentos')->insert([
    ['id_pareo_jornada' => 600, 'ordinal_segmento' => 1, 'id_marcacion_entrada' => 2, 'id_marcacion_salida' => null, 'estado_segmento' => 'INCOMPLETE'],
]);
$s5AttSup = $aud5Svc->readAttendanceRecords($aud5Scope, '2026-12-07', '2026-12-13', 501);
$punch2Item = null;
foreach ($s5AttSup['data']['items'] ?? [] as $pi) {
    if (($pi['event_uuid'] ?? '') === '880e8400-e29b-41d4-a716-446655440002') {
        $punch2Item = $pi;
    }
}
$assert($punch2Item !== null && array_key_exists('labor_date', $punch2Item) && $punch2Item['labor_date'] === null,
    'AUD01.5 does not credit labor_date from a superseded pairing revision (rev=1 when rev=2 is effective)');

// Restore primary SQLite fixture before optional-source drop test
$capsule->setAsGlobal();

// Optional-source fault isolation in Labor File (drop optional tables -> core worker file still loads cleanly + reports warnings, out-of-scope STILL denied 403)
$schema->drop('op_rh_v2_jornadas_programadas');
$schema->drop('op_rh_v2_incidencias_maestro');
$lfPartial = $staleSvc->readLaborFile($dirUser, $scope, 1001, '2026-12-09', '2026-12-09');
$assert($lfPartial['ok'] === true
    && ($lfPartial['data']['worker']['full_name'] ?? '') === 'Juan Pérez'
    && ($lfPartial['data']['source_availability']['journeys']['available'] ?? true) === false
    && ($lfPartial['data']['source_availability']['incidences']['available'] ?? true) === false
    && array_key_exists('outside_schedule_minutes_total', $lfPartial['data'])
    && $lfPartial['data']['outside_schedule_minutes_total'] === null
    && count($lfPartial['data']['source_warnings'] ?? []) >= 2,
    'AUD01.3 Labor File stays operational when optional sources are unavailable, surfacing explicit warnings without fake zeros');
$lfPartialDenied = $staleSvc->readLaborFile($dirUser, $scope, 2002, '2026-12-09', '2026-12-09');
$assert($lfPartialDenied['ok'] === false && $lfPartialDenied['status'] === 403,
    'AUD01.3 Labor File still enforces strict 403 out-of-scope rejection even when optional sources are unavailable');

// ---------------------------------------------------------------------------
// 3. Controlled read-only local MariaDB smoke (ZERO writes, ZERO PREPROD)
// ---------------------------------------------------------------------------
$realCapsule = new Capsule();
Dotenv\Dotenv::createImmutable(__DIR__ . '/..')->safeLoad();
$appEnv = strtolower(trim((string) ($_ENV['APP_ENV'] ?? '')));
if (in_array($appEnv, ['dev', 'development', 'local', ''], true) && ($_ENV['DB_HOST'] ?? '') === 'localhost') {
    $realCapsule->addConnection([
        'driver' => 'mysql',
        'host' => $_ENV['DB_HOST'] ?? 'localhost',
        'port' => (int) ($_ENV['DB_PORT'] ?? 3306),
        'database' => $_ENV['DB_DATABASE'] ?? 'bd_admongas',
        'username' => $_ENV['DB_USERNAME'] ?? 'root',
        'password' => $_ENV['DB_PASSWORD'] ?? '',
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
        'prefix' => '',
    ], 'default');
    $realCapsule->setAsGlobal();
    $realCapsule->bootEloquent();

    $realSvc = new ChecadorAuditSqlReadService();
    $realScope = $realSvc->resolveScope([['id' => 1, 'nombre' => 'Interlomas'], ['id' => 2, 'nombre' => 'Palo Solo'], ['id' => 9, 'nombre' => 'Autolavado']]);
    $realInterlomasScope = $realSvc->resolveScope([['id' => 1, 'nombre' => 'Interlomas'], ['id' => 2, 'nombre' => 'Palo Solo'], ['id' => 9, 'nombre' => 'Autolavado']], 1);
    $realSum = $realSvc->readExecutiveSummary($realScope, '2026-11-01', '2026-12-08');
    $realInt = $realSvc->readIntegrityAndPrivacy($realScope, '2026-11-01', '2026-12-08');
    $realDev = $realSvc->readDevices($realScope, '2026-11-01', '2026-12-08');
    $realHist = $realSvc->readAdministrativeHistory($realScope, '2026-11-01', '2026-12-08');
    $assert(($realSum['ok'] ?? false) === true, 'Real local MariaDB read-only summary executes cleanly under SET TRANSACTION READ ONLY');
    $assert(($realInt['ok'] ?? false) === true && ($realInt['data']['section_a_technical_controls']['sql_immutability_triggers']['available'] ?? false) === true, 'Real local MariaDB dynamically reads live information_schema.TRIGGERS');
    $assert(($realDev['ok'] ?? false) === true && ($realHist['ok'] ?? false) === true, 'Real local MariaDB devices and administrative history execute cleanly');

    // Exact owner scenario regression on real local MariaDB: Interlomas worker on 2026-12-09 + shift schedule in Nov 2026
    $realWorkers = $realSvc->readScopedWorkers($realInterlomasScope);
    $firstInterlomasWorkerId = (int) ($realWorkers['data']['workers'][0]['worker_id'] ?? 0);
    $realLfDec9 = $realSvc->readLaborFile($dirUser, $realInterlomasScope, $firstInterlomasWorkerId, '2026-12-09', '2026-12-09');
    $assert(($realLfDec9['ok'] ?? false) === true && ($realLfDec9['data']['worker']['workplace_id'] ?? 0) === 1,
        'AUD01.3 exact owner scenario: Interlomas worker Labor File on 2026-12-09 succeeds on real local MariaDB (no nested READ ONLY tx error or missing id_puesto column)');
    $assert(array_key_exists('outside_schedule_minutes_total', $realLfDec9['data'] ?? [])
        && $realLfDec9['data']['outside_schedule_minutes_total'] === null
        && ($realLfDec9['data']['outside_schedule_minutes_display'] ?? '') === 'Tiempo fuera de horario: No determinado',
        'AUD01.4 real local MariaDB Labor File with 0 journeys reports "Tiempo fuera de horario: No determinado" (never 0.0 h)');
    $realPdo = Capsule::connection('default')->getPdo();
    $assert($realPdo->inTransaction() === false,
        'AUD01.4 reentrant READ ONLY transaction closes cleanly on real MariaDB without dangling transaction');
    $refTx = new ReflectionMethod(ChecadorAuditSqlReadService::class, 'runReadOnlySnapshot');
    $refTx->setAccessible(true);
    $txFailRes = $refTx->invoke($realSvc, static function (): array {
        throw new RuntimeException('Simulated failure inside READ ONLY transaction');
    });
    $assert(($txFailRes['ok'] ?? true) === false && $realPdo->inTransaction() === false,
        'AUD01.4 READ ONLY transaction rolls back and closes cleanly when an exception occurs');
    $realLfSchedules = $realSvc->readLaborFile($dirUser, $realInterlomasScope, 1004, '2026-11-16', '2026-11-30');
    $assert(($realLfSchedules['ok'] ?? false) === true && count($realLfSchedules['data']['schedules'] ?? []) >= 1,
        'AUD01.3 real local MariaDB Labor File loads historical shift assignments via valido_desde/valido_hasta + op_rh_v2_turnos_segmentos');
    $realLfOctPunches = $realSvc->readLaborFile($dirUser, $realInterlomasScope, 1005, '2026-10-28', '2026-10-28');
    $assert(($realLfOctPunches['ok'] ?? false) === true && count($realLfOctPunches['data']['punches'] ?? []) >= 1,
        'AUD01.3 real local MariaDB Labor File loads real raw punches for worker 1005 on 2026-10-28');
}

// ---------------------------------------------------------------------------
// 4. Static security, zero-write, API-independence, route & UI guardrails
// ---------------------------------------------------------------------------
$serviceCode = (string) file_get_contents(__DIR__ . '/../app/Services/ChecadorAuditSqlReadService.php');
$controllerCode = (string) file_get_contents(__DIR__ . '/../app/Controllers/ChecadorAuditController.php');
$routesCode = (string) file_get_contents(__DIR__ . '/../routes/web.php');
$checadorCtrlCode = (string) file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php');
$viewCode = (string) file_get_contents(__DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/audit.php');

$backend = $serviceCode . "\n" . $controllerCode;
$assert(!preg_match('/\b(INSERT\s+INTO|UPDATE\s+\w+\s+SET|DELETE\s+FROM|TRUNCATE\s+TABLE|ALTER\s+TABLE|CREATE\s+TABLE)\b/i', $backend), 'AUD01 backend contains zero SQL write statements');
$assert(!preg_match('/->\s*(insert|insertGetId|update|upsert|delete|truncate|save|create)\s*\(/i', $backend), 'AUD01 backend contains zero ORM write calls');
$assert(!preg_match('/(GuzzleHttp|curl_init|ChecadorApiClient|\/api\/v2|file_get_contents\s*\(\s*[\'"]https?:)/i', $backend), 'AUD01 backend makes zero HTTP calls to API V2');
$assert(!preg_match('/(biometric_template|plantilla_biometrica|password_hash|op_rh_personal_nomina|->sd\b|[\'"]sd[\'"])/i', $backend), 'AUD01 backend never queries biometric templates, passwords, or salaries');
$assert(str_contains($serviceCode, 'SET TRANSACTION READ ONLY'), 'AUD01 SQL service uses SET TRANSACTION READ ONLY snapshots on MariaDB');
$assert(str_contains($routesCode, "addRoute('GET', '/recursos-humanos/checador/auditoria', Route::auth(['ChecadorAuditController', 'index']))")
    && str_contains($routesCode, "addRoute('POST', '/recursos-humanos/checador/auditoria/datos', Route::auth(['ChecadorAuditController', 'data']))"),
    'AUD01 GET and POST routes registered under /departamento-operativo with Route::auth');
$assert(str_contains($checadorCtrlCode, "'label' => 'Auditoría del Checador'")
    && str_contains($checadorCtrlCode, "'href' => \$base . '/auditoria'"),
    'AUD01 card registered in Checador module directory');
$assert(!str_contains($viewCode, '<style')
    && !preg_match('/<h[1-4][^>]*>[^<]*V2[^<]*<\/h[1-4]>/i', $viewCode)
    && str_contains($viewCode, 'Auditoría del Checador')
    && str_contains($viewCode, 'Control operativo y cumplimiento laboral'),
    'AUD01 view contains zero custom CSS, zero V2 in ordinary titles, and exact official title/subtitle');

if ($failures !== []) {
    fwrite(STDERR, "FAILURES:\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}

echo "ChecadorAuditControllerTest OK ({$passes} assertions passed)\n";
