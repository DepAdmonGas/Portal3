<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Models\Usuario;
use App\Services\ChecadorShiftTemplateSqlWriteService;
use App\Services\ChecadorWeeklyScheduleSqlWriteService;
use Illuminate\Database\Capsule\Manager as Capsule;

$_SESSION = [];
$_ENV['APP_ENV'] = 'testing';
$_ENV['CHECADOR_ADVANCED_DEMO_ENABLED'] = '0';
putenv('APP_ENV=testing');
putenv('CHECADOR_ADVANCED_DEMO_ENABLED=0');

$capsule = new Capsule();
$capsule->addConnection([
    'driver' => 'mysql', 'host' => (string) getenv('DB_HOST'), 'port' => (string) getenv('DB_PORT'),
    'database' => (string) getenv('DB_DATABASE'), 'username' => (string) getenv('DB_USERNAME'),
    'password' => (string) getenv('DB_PASSWORD'), 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '', 'strict' => true, 'engine' => 'InnoDB',
    'options' => [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false],
], 'default');
$capsule->setAsGlobal();
$capsule->getDatabaseManager()->setDefaultConnection('default');
$capsule->bootEloquent();

$passes = 0;
$fails = 0;
$assert = static function (bool $condition, string $message) use (&$passes, &$fails): void {
    echo ($condition ? 'PASS ' : 'FAIL ') . $message . "\n";
    $condition ? $passes++ : $fails++;
};

$connection = Capsule::connection('default');
if ($connection->getDriverName() !== 'mysql') {
    fwrite(STDERR, "Refused: this regression requires the isolated MariaDB/MySQL driver.\n");
    exit(2);
}
$server = $connection->selectOne('SELECT VERSION() AS version, DATABASE() AS db, @@hostname AS host');
if (stripos((string) ($server->version ?? ''), 'MariaDB') === false
    || !preg_match('/\Aremote_s05_[a-z0-9_]+\z/D', (string) ($server->db ?? ''))) {
    fwrite(STDERR, "Refused: expected a disposable remote_s05_* MariaDB database.\n");
    exit(3);
}
echo 'ISOLATED_IDENTITY=' . (string) $server->host . ' ' . (string) $server->version . ' ' . (string) $server->db . "\n";

$actor = new Usuario();
$actor->id = 90;
$actor->id_puesto = 25;
$readback = static function (Usuario $requestActor, string $key, int $version, int $workplaceId, int $templateId): array {
    if ((int) $requestActor->id !== 90 || $workplaceId !== 1) return ['ok' => false];
    $template = Capsule::table('op_rh_v2_turnos_plantillas')->where('id', $templateId)
        ->where('scope', 'STATION')->where('id_estacion', $workplaceId)->first();
    if ($template === null || (string) $template->clave !== $key || (int) $template->version !== $version) return ['ok' => false];
    $segments = Capsule::table('op_rh_v2_turnos_segmentos')->where('id_plantilla', $templateId)->orderBy('ordinal')->get()
        ->map(static fn(object $row): array => [
            'ordinal' => (int) $row->ordinal,
            'tipo_segmento' => (string) $row->tipo_segmento,
            'hora_inicio_local' => (string) $row->hora_inicio_local,
            'hora_fin_local' => (string) $row->hora_fin_local,
            'dia_offset_inicio' => (int) $row->dia_offset_inicio,
            'dia_offset_fin' => (int) $row->dia_offset_fin,
        ])->all();
    return ['ok' => true, 'data' => [
        'id' => (int) $template->id, 'clave' => (string) $template->clave,
        'version' => (int) $template->version, 'nombre' => (string) $template->nombre,
        'tipo_turno' => (string) $template->tipo_turno, 'scope' => (string) $template->scope,
        'id_estacion' => (int) $template->id_estacion, 'es_activo' => (int) $template->es_activo,
        'segmentos' => $segments,
    ]];
};
$m04 = new ChecadorShiftTemplateSqlWriteService(
    static fn(Usuario $requestedActor, int $workplaceId): bool => (int) $requestedActor->id === 90 && $workplaceId === 1,
    $readback
);
$m03 = new ChecadorWeeklyScheduleSqlWriteService(
    static fn(Usuario $requestedActor, int $workplaceId): bool => (int) $requestedActor->id === 90 && $workplaceId === 1,
    static fn(int $workerId, int $workplaceId, string $from, string $to): array =>
        $workplaceId === 1 && $workerId === 501 ? ['ok' => true, 'valid_to' => null] : ['ok' => false, 'error' => 'membership_unverified'],
    static fn(string $lockName): bool => true,
    static fn(): DateTimeImmutable => new DateTimeImmutable('2026-12-18T12:00:00Z', new DateTimeZone('UTC'))
);

$historicalBefore = hash('sha256', json_encode([
    (array) Capsule::table('op_rh_v2_turnos_plantillas')->where('id', 900)->first(),
    Capsule::table('op_rh_v2_turnos_segmentos')->where('id_plantilla', 900)->orderBy('ordinal')->get()->toArray(),
    Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 502)->get()->toArray(),
    Capsule::table('op_rh_v2_turnos_audit_log')->where('id_personal', 502)->get()->toArray(),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

$mealSegments = [
    ['ordinal' => 1, 'tipo_segmento' => 'WORK', 'hora_inicio_local' => '08:00', 'hora_fin_local' => '14:00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 0],
    ['ordinal' => 2, 'tipo_segmento' => 'BREAK', 'hora_inicio_local' => '14:00', 'hora_fin_local' => '15:00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 0],
    ['ordinal' => 3, 'tipo_segmento' => 'WORK', 'hora_inicio_local' => '15:00', 'hora_fin_local' => '17:00', 'dia_offset_inicio' => 0, 'dia_offset_fin' => 0],
];
$workMinutes = 0;
$mealMinutes = 0;
foreach ($mealSegments as $segment) {
    $minutes = (strtotime($segment['hora_fin_local']) - strtotime($segment['hora_inicio_local'])) / 60;
    if ($segment['tipo_segmento'] === 'BREAK') $mealMinutes += (int) $minutes;
    else $workMinutes += (int) $minutes;
}
$assert($workMinutes === 480 && $mealMinutes === 60 && $workMinutes + $mealMinutes === 540
    && $workMinutes * 5 === 2400 && $mealMinutes * 5 === 300
    && ($workMinutes + $mealMinutes) * 5 === 2700,
    '08:00–17:00 with a 14:00–15:00 meal represents 9 gross, 1 meal and 8 work hours per day, and 45/5/40 across five days');
$mealWrite = $m04->write($actor, 1, [
    'operation' => 'create', 'confirm_action' => '1', 'template_name' => 'Horario remoto 08:00–17:00 · comida 14:00–15:00',
    'template_type' => 'FIJO', 'reason' => 'Fixture aislado de horario administrativo',
    'source_metadata' => ['purpose' => 'REMOTE_ATTENDANCE_SCHEDULE', 'meal_segment_ordinal' => 2],
    'segments' => $mealSegments, 'idempotency_key' => 'remote-s05-meal-template-0001',
]);
$templateId = (int) ($mealWrite['template']['id'] ?? 0);
$auditDetails = $templateId > 0
    ? json_decode((string) Capsule::table('op_rh_v2_turnos_audit_log')->where('entity_type', 'TEMPLATE')
        ->where('entity_id', $templateId)->where('id_estacion', 1)->value('detalle_json'), true)
    : null;
$storedSegments = $templateId > 0
    ? Capsule::table('op_rh_v2_turnos_segmentos')->where('id_plantilla', $templateId)->orderBy('ordinal')->get()
        ->map(static fn(object $row): array => [
            'ordinal' => (int) $row->ordinal, 'tipo_segmento' => (string) $row->tipo_segmento,
            'hora_inicio_local' => (string) $row->hora_inicio_local, 'hora_fin_local' => (string) $row->hora_fin_local,
            'dia_offset_inicio' => (int) $row->dia_offset_inicio, 'dia_offset_fin' => (int) $row->dia_offset_fin,
        ])->all()
    : [];
$expectedPersistedSegments = array_map(static function (array $segment): array {
    $segment['hora_inicio_local'] .= ':00';
    $segment['hora_fin_local'] .= ':00';
    return $segment;
}, $mealSegments);
$assert(!empty($mealWrite['ok']) && $storedSegments === $expectedPersistedSegments,
    'M04 persists exact WORK/BREAK/WORK local intervals and reads the three segments back from MariaDB');
if (empty($mealWrite['ok']) || $storedSegments !== $expectedPersistedSegments) {
    fwrite(STDERR, 'M04_PERSISTENCE_DIAGNOSTIC=' . json_encode([
        'ok' => $mealWrite['ok'] ?? false, 'error' => $mealWrite['error'] ?? null,
        'template_id' => $templateId, 'stored_segments' => $storedSegments, 'expected_segments' => $expectedPersistedSegments,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
}
$assert(($auditDetails['source_metadata'] ?? null) === ['purpose' => 'REMOTE_ATTENDANCE_SCHEDULE', 'meal_segment_ordinal' => 2],
    'M04 immutable audit records the explicit meal meaning without a schema migration');
$serviceReflection = (new ReflectionClass(App\Services\ChecadorRemoteAttendanceService::class))->newInstanceWithoutConstructor();
$exactTemplateLookup = new ReflectionMethod(App\Services\ChecadorRemoteAttendanceService::class, 'findExactRemoteScheduleTemplate');
$exactTemplateLookup->setAccessible(true);
$exactLocalTemplate = (int) $exactTemplateLookup->invoke($serviceReflection, 1,
    $expectedPersistedSegments,
    ['purpose' => 'REMOTE_ATTENDANCE_SCHEDULE', 'meal_segment_ordinal' => 2]);
$foreignLocalTemplate = (int) $exactTemplateLookup->invoke($serviceReflection, 2,
    $expectedPersistedSegments,
    ['purpose' => 'REMOTE_ATTENDANCE_SCHEDULE', 'meal_segment_ordinal' => 2]);
$assert($exactLocalTemplate === $templateId && $foreignLocalTemplate === 0,
    'exact M04 reuse finds the template only at its canonical locality, never across workplaces');
$mealReplay = $m04->write($actor, 1, [
    'operation' => 'create', 'confirm_action' => '1', 'template_name' => 'Horario remoto 08:00–17:00 · comida 14:00–15:00',
    'template_type' => 'FIJO', 'reason' => 'Texto de motivo actualizado',
    'source_metadata' => ['purpose' => 'REMOTE_ATTENDANCE_SCHEDULE', 'meal_segment_ordinal' => 2],
    'segments' => $mealSegments, 'idempotency_key' => 'remote-s05-meal-template-0001',
]);
$assert(!empty($mealReplay['ok']) && !empty($mealReplay['replayed'])
    && (int) ($mealReplay['template']['id'] ?? 0) === $templateId,
    'M04 template replay is idempotent while reason text remains audit evidence, not payload semantics');
$badScope = $m04->write($actor, 2, [
    'operation' => 'create', 'confirm_action' => '1', 'template_name' => 'No debe publicarse en otra localidad',
    'template_type' => 'FIJO', 'segments' => $mealSegments, 'idempotency_key' => 'remote-s05-wrong-scope-001',
]);
$assert(($badScope['error'] ?? '') === 'permission_denied'
    && Capsule::table('op_rh_v2_turnos_plantillas')->where('nombre', 'No debe publicarse en otra localidad')->count() === 0,
    'M04 rejects a different workplace before any template write');

$weekdays = ['LUNES', 'MARTES', 'MIERCOLES', 'JUEVES', 'VIERNES', 'SABADO', 'DOMINGO'];
$schedule = array_fill_keys($weekdays, 'REST');
$expected = array_fill_keys($weekdays, 0);
foreach (array_slice($weekdays, 0, 5) as $weekday) $schedule[$weekday] = (string) $templateId;
$batchInput = [
    'workplace_id' => 1, 'period_start' => '2027-01-04', 'period_end' => '2027-01-10', 'mode' => 'update',
    'reason' => 'Fixture aislado de asignación remota', 'idempotency_key' => 'remote-s05-habitual-batch-0001',
    'workers' => [['worker_id' => 501, 'effective_start_date' => '2027-01-04',
        'schedule' => $schedule, 'expected_assignment_ids' => $expected]],
];
$batch = $m03->saveHabitualRoleBatch($actor, $batchInput);
$assignments = Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 501)->where('id_estacion', 1)
    ->where('valido_desde', '>=', '2027-01-04')->orderBy('dia_semana')->get();
$activeByDay = [];
foreach ($assignments as $row) $activeByDay[(string) $row->dia_semana] = $row->id_plantilla === null ? 'REST' : (string) $row->id_plantilla;
$assignmentAudits = (int) Capsule::table('op_rh_v2_turnos_audit_log')->where('entity_type', 'ASSIGNMENT')
    ->where('id_usuario_actor', 90)->where('id_estacion', 1)->where('id_personal', 501)->count();
$assert(!empty($batch['ok']) && count($assignments) === 7
    && $activeByDay['LUNES'] === (string) $templateId && $activeByDay['VIERNES'] === (string) $templateId
    && $activeByDay['SABADO'] === 'REST' && $activeByDay['DOMINGO'] === 'REST' && $assignmentAudits === 7,
    'M03 persists the weekly habitual schedule atomically, including explicit rest days and audit rows');
if (empty($batch['ok']) || count($assignments) !== 7 || $assignmentAudits !== 7
    || ($activeByDay['SABADO'] ?? null) !== 'REST' || ($activeByDay['DOMINGO'] ?? null) !== 'REST') {
    fwrite(STDERR, 'M03_PERSISTENCE_DIAGNOSTIC=' . json_encode([
        'ok' => $batch['ok'] ?? false, 'error' => $batch['error'] ?? null, 'assignment_rows' => count($assignments),
        'audit_rows' => $assignmentAudits, 'day_templates' => $activeByDay,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
}
$assignmentCountBeforeReplay = Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 501)->count();
$auditCountBeforeReplay = Capsule::table('op_rh_v2_turnos_audit_log')->count();
$batchReplay = $m03->saveHabitualRoleBatch($actor, $batchInput);
$assert(!empty($batchReplay['ok']) && !empty($batchReplay['replayed'])
    && Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 501)->count() === $assignmentCountBeforeReplay
    && Capsule::table('op_rh_v2_turnos_audit_log')->count() === $auditCountBeforeReplay,
    'M03 retry returns the existing assignment batch without duplicate assignments or audit entries');
$conflictingBatch = $batchInput;
$conflictingBatch['workers'][0]['schedule']['VIERNES'] = 'REST';
$assert(($m03->saveHabitualRoleBatch($actor, $conflictingBatch)['error'] ?? '') === 'idempotency_conflict',
    'M03 rejects reuse of an idempotency key with a changed schedule');
$otherWorkplaceInput = $batchInput;
$otherWorkplaceInput['workplace_id'] = 2;
$assert(($m03->saveHabitualRoleBatch($actor, $otherWorkplaceInput)['error'] ?? '') === 'permission_denied'
    && Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 501)->where('id_estacion', 2)->count() === 0,
    'M03 rejects another workplace before assignment persistence');

$historicalAfter = hash('sha256', json_encode([
    (array) Capsule::table('op_rh_v2_turnos_plantillas')->where('id', 900)->first(),
    Capsule::table('op_rh_v2_turnos_segmentos')->where('id_plantilla', 900)->orderBy('ordinal')->get()->toArray(),
    Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 502)->get()->toArray(),
    Capsule::table('op_rh_v2_turnos_audit_log')->where('id_personal', 502)->get()->toArray(),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
$assert(hash_equals($historicalBefore, $historicalAfter),
    'existing template, assignment and audit history remains byte-equivalent in the fixture');
$immutable = false;
try {
    Capsule::table('op_rh_v2_turnos_audit_log')->where('id_personal', 502)->update(['detalle_json' => '{"tampered":true}']);
} catch (Throwable) {
    $immutable = true;
}
$assert($immutable && hash_equals($historicalBefore, hash('sha256', json_encode([
    (array) Capsule::table('op_rh_v2_turnos_plantillas')->where('id', 900)->first(),
    Capsule::table('op_rh_v2_turnos_segmentos')->where('id_plantilla', 900)->orderBy('ordinal')->get()->toArray(),
    Capsule::table('op_rh_v2_turnos_asignaciones')->where('id_personal', 502)->get()->toArray(),
    Capsule::table('op_rh_v2_turnos_audit_log')->where('id_personal', 502)->get()->toArray(),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))),
    'append-only M04/M03 audit trigger rejects mutation of historical audit evidence');

echo sprintf("SUMMARY %d PASS / %d FAIL\n", $passes, $fails);
exit($fails === 0 ? 0 : 1);
