<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Services\ChecadorJourneySqlReadService;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;

$_ENV['APP_ENV'] = 'test';
$_ENV['LOG_PATH'] = sys_get_temp_dir() . '/portal3-m01-m11-' . getmypid() . '.log';

$passes = 0;
$failures = 0;
$assert = static function (bool $condition, string $label) use (&$passes, &$failures): void {
    echo ($condition ? 'PASS ' : 'FAIL ') . $label . "\n";
    $condition ? $passes++ : $failures++;
};

$capsule = new Capsule();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'default');
$capsule->setAsGlobal();
$capsule->bootEloquent();
$schema = Capsule::schema();
$schema->create('op_rh_localidades', static function (Blueprint $table): void {
    $table->integer('id')->primary(); $table->integer('numlista')->unique();
});
$schema->create('tb_estaciones', static function (Blueprint $table): void {
    $table->integer('id')->primary(); $table->integer('numlista')->unique(); $table->integer('estatus');
});
$schema->create('op_rh_v2_jornadas_programadas', static function (Blueprint $table): void {
    $table->integer('id')->primary(); $table->integer('id_personal'); $table->integer('id_estacion');
    $table->date('fecha_jornada_local'); $table->string('tipo_jornada');
    $table->dateTime('scheduled_start_utc')->nullable(); $table->dateTime('scheduled_end_utc')->nullable();
    $table->string('timezone_local');
});
$schema->create('op_rh_v2_pareos_jornada', static function (Blueprint $table): void {
    $table->integer('id')->primary(); $table->integer('id_jornada_programada'); $table->integer('revision_numero');
    $table->string('estado_pareo'); $table->string('estado_completitud_l2')->nullable();
});
$schema->create('op_rh_v2_calculos_jornada', static function (Blueprint $table): void {
    $table->integer('id')->primary(); $table->integer('id_jornada_programada'); $table->integer('id_pareo_jornada');
    $table->integer('revision_numero'); $table->string('estado_calculo'); $table->integer('segundos_trabajados_totales')->nullable();
});
$schema->create('op_rh_v2_calculos_segmentos', static function (Blueprint $table): void {
    $table->integer('id')->primary(); $table->integer('id_calculo_jornada');
    $table->integer('delta_llegada_segundos')->nullable(); $table->integer('delta_salida_segundos')->nullable();
});
$schema->create('op_rh_v2_marcaciones_crudas', static function (Blueprint $table): void {
    $table->integer('id')->primary(); $table->string('event_uuid'); $table->integer('id_dispositivo')->nullable();
    $table->dateTime('ocurrido_at_utc')->nullable();
});
$schema->create('op_rh_v2_attendance_policy_versions', static function (Blueprint $table): void {
    $table->integer('id')->primary(); $table->integer('policy_version'); $table->date('effective_from_local_date');
});
$schema->create('op_rh_v2_evaluaciones_administrativas', static function (Blueprint $table): void {
    $table->integer('id')->primary(); $table->integer('id_jornada_programada'); $table->integer('id_calculo_jornada');
    $table->integer('revision_numero'); $table->string('estado_evaluacion')->nullable();
    $table->string('estado_revision_humana')->nullable(); $table->string('estado_retardo_automatico')->nullable();
    $table->integer('id_politica_m11')->nullable(); $table->integer('tolerancia_retardo_segundos')->nullable();
    $table->integer('id_calculo_segmento_entrada')->nullable(); $table->integer('id_marcacion_entrada')->nullable();
    $table->string('estado_entrada_temporal')->nullable(); $table->integer('umbral_posible_falta_segundos')->nullable();
});
$schema->create('op_rh_v2_evaluaciones_incidencias', static function (Blueprint $table): void {
    $table->integer('id_evaluacion_administrativa'); $table->integer('id_incidencia_aplicacion');
});
$schema->create('op_rh_v2_incidencias_aplicaciones', static function (Blueprint $table): void {
    $table->integer('id')->primary(); $table->integer('id_incidencia_revision'); $table->integer('id_jornada_programada');
    $table->date('fecha_jornada_local'); $table->string('estado_aplicacion');
});
$schema->create('op_rh_v2_incidencias_revisiones', static function (Blueprint $table): void {
    $table->integer('id')->primary(); $table->integer('id_incidencia_maestro'); $table->integer('revision_numero');
    $table->string('estado_revision'); $table->integer('aprobado_por_usuario_id')->nullable(); $table->integer('id_politica_m11')->nullable();
});
$schema->create('op_rh_v2_incidencias_maestro', static function (Blueprint $table): void {
    $table->integer('id')->primary(); $table->integer('id_personal'); $table->integer('id_estacion')->nullable();
    $table->integer('id_localidad');
    $table->string('tipo_incidencia'); $table->string('alcance_incidencia'); $table->date('fecha_inicio_local');
    $table->date('fecha_fin_local'); $table->string('estado_actual'); $table->integer('revision_actual');
});
$schema->create('op_rh_v2_evaluaciones_ajustes', static function (Blueprint $table): void {
    $table->integer('id_evaluacion_administrativa'); $table->integer('id_ajuste_administrativo');
});
$schema->create('op_rh_v2_ajustes_administrativos', static function (Blueprint $table): void {
    $table->integer('id')->primary(); $table->string('uuid_ajuste_logico'); $table->integer('revision_numero');
    $table->string('estado_ajuste'); $table->integer('id_jornada_programada'); $table->integer('id_calculo_jornada');
    $table->string('tipo_ajuste'); $table->integer('aprobado_por_usuario_id')->nullable();
});

Capsule::table('op_rh_localidades')->insert([
    ['id' => 1, 'numlista' => 101], ['id' => 2, 'numlista' => 102],
]);
Capsule::table('tb_estaciones')->insert([
    ['id' => 1, 'numlista' => 101, 'estatus' => 0], ['id' => 2, 'numlista' => 102, 'estatus' => 0],
]);

Capsule::table('op_rh_v2_jornadas_programadas')->insert([
    'id' => 34, 'id_personal' => 565, 'id_estacion' => 1, 'fecha_jornada_local' => '2026-12-04',
    'tipo_jornada' => 'SCHEDULED', 'scheduled_start_utc' => '2026-12-04 12:00:00',
    'scheduled_end_utc' => '2026-12-04 20:00:00', 'timezone_local' => 'America/Mexico_City',
]);
Capsule::table('op_rh_v2_pareos_jornada')->insert([
    'id' => 45, 'id_jornada_programada' => 34, 'revision_numero' => 3,
    'estado_pareo' => 'PENDING_SYNC_COMPLETION', 'estado_completitud_l2' => 'PENDING_SYNC_COMPLETION',
]);
Capsule::table('op_rh_v2_calculos_jornada')->insert([
    'id' => 86, 'id_jornada_programada' => 34, 'id_pareo_jornada' => 45, 'revision_numero' => 1,
    'estado_calculo' => 'PENDING_SYNC', 'segundos_trabajados_totales' => null,
]);
Capsule::table('op_rh_v2_calculos_segmentos')->insert([
    'id' => 101, 'id_calculo_jornada' => 86, 'delta_llegada_segundos' => 8946,
]);
Capsule::table('op_rh_v2_marcaciones_crudas')->insert([
    'id' => 73, 'event_uuid' => 'm11-case-entry-73', 'id_dispositivo' => 2, 'ocurrido_at_utc' => '2026-12-04 14:29:06',
]);
Capsule::table('op_rh_v2_attendance_policy_versions')->insert([
    'id' => 4, 'policy_version' => 4, 'effective_from_local_date' => '2026-12-04',
]);
Capsule::table('op_rh_v2_evaluaciones_administrativas')->insert([
    'id' => 4, 'id_jornada_programada' => 34, 'id_calculo_jornada' => 85, 'revision_numero' => 4,
    'estado_evaluacion' => 'OLD', 'estado_revision_humana' => 'NOT_REQUIRED', 'estado_retardo_automatico' => 'INDETERMINADO',
]);
Capsule::table('op_rh_v2_evaluaciones_administrativas')->insert([
    'id' => 5, 'id_jornada_programada' => 34, 'id_calculo_jornada' => 86, 'revision_numero' => 5,
    'estado_evaluacion' => 'NORMAL_COMPLETED', 'estado_revision_humana' => 'NOT_REQUIRED',
    'estado_retardo_automatico' => 'PROVISIONAL', 'id_politica_m11' => 4, 'tolerancia_retardo_segundos' => 1200,
    'id_calculo_segmento_entrada' => 101, 'id_marcacion_entrada' => 73,
    'estado_entrada_temporal' => 'ENTRADA_RECONOCIDA', 'umbral_posible_falta_segundos' => null,
]);

$service = new ChecadorJourneySqlReadService();
$attach = new ReflectionMethod($service, 'attachAutomaticLateness');
$journeys = [34 => [
    'id' => 34, 'worker_id' => 565, 'context' => ['id_estacion' => 1, 'fecha_local' => '2026-12-04'],
    'pairing' => ['id' => 45], 'calculation' => ['id' => 86],
    'p1_status' => 'PENDING_SYNC_COMPLETION', 'p2_status' => 'PENDING_SYNC',
]];
$attach->invokeArgs($service, [&$journeys, []]);
$lateness = $journeys[34]['automatic_lateness'] ?? [];
$assert(($lateness['status'] ?? '') === 'PROVISIONAL'
    && ($lateness['provisional_indicator'] ?? '') === 'POSIBLE_RETARDO'
    && ($lateness['delta_seconds'] ?? null) === 8946
    && ($lateness['tolerance_seconds'] ?? null) === 1200
    && ($lateness['policy_version'] ?? null) === '4'
    && ($lateness['entry_occurred_at_utc'] ?? '') === '2026-12-04 14:29:06',
    'canonical SQL projection reads the M11 case from its latest evaluation and referenced J1/J2/policy/punch');
$assert(($lateness['m06_justified'] ?? null) === false,
    'an active direct M06 revision without an APPLIED link in the current administrative evaluation is not effective');
$assert(($journeys[34]['temporary_attendance']['status'] ?? '') === 'ENTRADA_RECONOCIDA'
    && ($journeys[34]['temporary_attendance']['level2_status'] ?? '') === 'PENDING_SYNC_COMPLETION'
    && ($journeys[34]['p1_status'] ?? '') === 'PENDING_SYNC_COMPLETION'
    && ($journeys[34]['p2_status'] ?? '') === 'PENDING_SYNC',
    'pending synchronization dimensions remain distinct from the provisional lateness result');

Capsule::table('op_rh_v2_calculos_segmentos')->where('id', 101)->update(['delta_llegada_segundos' => 1200]);
$attach->invokeArgs($service, [&$journeys, []]);
$assert(($journeys[34]['automatic_lateness']['provisional_indicator'] ?? '') === 'SIN_POSIBLE_RETARDO',
    'the canonical inclusive tolerance boundary stays within tolerance');
Capsule::table('op_rh_v2_calculos_segmentos')->where('id', 101)->update(['delta_llegada_segundos' => 1201]);
$attach->invokeArgs($service, [&$journeys, []]);
$assert(($journeys[34]['automatic_lateness']['provisional_indicator'] ?? '') === 'POSIBLE_RETARDO',
    'the canonical projection flags one second beyond the tolerance');

$mismatched = $journeys;
$mismatched[34]['worker_id'] = 566;
$attach->invokeArgs($service, [&$mismatched, []]);
$assert(($mismatched[34]['automatic_lateness']['availability'] ?? '') === 'revision_mismatch',
    'a worker identity mismatch blocks attachment of the M11 result');

Capsule::table('op_rh_v2_evaluaciones_administrativas')->where('id', 5)->update(['id_calculo_jornada' => 85]);
$stale = $journeys;
$attach->invokeArgs($service, [&$stale, []]);
$assert(($stale[34]['automatic_lateness']['status'] ?? null) === null
    && ($stale[34]['temporary_attendance']['evaluation_id'] ?? null) === null,
    'an administrative evaluation for stale J2 is not attached to the current calculation');

Capsule::table('op_rh_v2_calculos_jornada')->insert([
    'id' => 87, 'id_jornada_programada' => 34, 'id_pareo_jornada' => 45, 'revision_numero' => 1,
    'estado_calculo' => 'DUPLICATE', 'segundos_trabajados_totales' => null,
]);
$duplicateRejected = false;
try {
    $duplicate = $journeys;
    $attach->invokeArgs($service, [&$duplicate, []]);
} catch (RuntimeException $exception) {
    $duplicateRejected = str_contains($exception->getMessage(), 'duplicate or invalid journey identity');
}
$assert($duplicateRejected, 'duplicate current J1 references fail the read instead of selecting one silently');

Capsule::table('op_rh_v2_calculos_jornada')->where('id', 87)->delete();
Capsule::table('op_rh_v2_pareos_jornada')->where('id', 45)->update([
    'estado_pareo' => 'EXACT_PAIR', 'estado_completitud_l2' => 'VERIFIED',
]);
Capsule::table('op_rh_v2_calculos_jornada')->where('id', 86)->update(['estado_calculo' => 'CALCULATED']);
Capsule::table('op_rh_v2_calculos_segmentos')->where('id', 101)->update([
    'delta_llegada_segundos' => 8946, 'delta_salida_segundos' => -3600,
]);
Capsule::table('op_rh_v2_evaluaciones_administrativas')->where('id', 5)->update([
    'id_calculo_jornada' => 86, 'estado_evaluacion' => 'NORMAL_COMPLETED', 'estado_retardo_automatico' => 'RETARDO',
]);
Capsule::table('op_rh_v2_incidencias_maestro')->insert([
    ['id' => 1, 'id_personal' => 565, 'id_estacion' => null, 'id_localidad' => 1, 'tipo_incidencia' => 'AUTHORIZED_LATENESS',
        'alcance_incidencia' => 'WORKER', 'fecha_inicio_local' => '2026-12-04', 'fecha_fin_local' => '2026-12-04',
        'estado_actual' => 'ACTIVE', 'revision_actual' => 1],
    ['id' => 2, 'id_personal' => 565, 'id_estacion' => 1, 'id_localidad' => 1, 'tipo_incidencia' => 'AUTHORIZED_EARLY_DEPARTURE',
        'alcance_incidencia' => 'WORKPLACE', 'fecha_inicio_local' => '2026-12-04', 'fecha_fin_local' => '2026-12-04',
        'estado_actual' => 'ACTIVE', 'revision_actual' => 1],
]);
Capsule::table('op_rh_v2_incidencias_revisiones')->insert([
    ['id' => 1, 'id_incidencia_maestro' => 1, 'revision_numero' => 1, 'estado_revision' => 'ACTIVE', 'aprobado_por_usuario_id' => null, 'id_politica_m11' => 4],
    ['id' => 2, 'id_incidencia_maestro' => 2, 'revision_numero' => 1, 'estado_revision' => 'ACTIVE', 'aprobado_por_usuario_id' => 7, 'id_politica_m11' => 4],
]);
Capsule::table('op_rh_v2_incidencias_aplicaciones')->insert([
    ['id' => 1, 'id_incidencia_revision' => 1, 'id_jornada_programada' => 34, 'fecha_jornada_local' => '2026-12-04', 'estado_aplicacion' => 'APPLIED'],
    ['id' => 2, 'id_incidencia_revision' => 2, 'id_jornada_programada' => 34, 'fecha_jornada_local' => '2026-12-04', 'estado_aplicacion' => 'APPLIED'],
]);
Capsule::table('op_rh_v2_evaluaciones_incidencias')->insert([
    ['id_evaluacion_administrativa' => 5, 'id_incidencia_aplicacion' => 1],
    ['id_evaluacion_administrativa' => 5, 'id_incidencia_aplicacion' => 2],
]);
$authorized = $journeys;
$attach->invokeArgs($service, [&$authorized, []]);
$assert(($authorized[34]['automatic_lateness']['status'] ?? '') === 'RETARDO'
    && ($authorized[34]['automatic_lateness']['justified'] ?? false) === false
    && ($authorized[34]['automatic_lateness']['m06_justified'] ?? false) === true
    && ($authorized[34]['authorized_early_departure'] ?? false) === true,
    'direct M06 effect and generic approval-based justification or early-departure effects remain distinct');
$assert(($authorized[34]['automatic_lateness']['m06_justified'] ?? false) === true,
    'M11 direct application is recognized from AUTHORIZED_LATENESS_APPLIED without an extra human approval');
$lateEvaluationId = Capsule::table('op_rh_v2_evaluaciones_administrativas')->where('id', 5)->value('id');
Capsule::table('op_rh_v2_evaluaciones_administrativas')->where('id', $lateEvaluationId)->update([
    'estado_evaluacion' => 'AUTHORIZED_LATENESS_APPLIED', 'estado_retardo_automatico' => 'PROVISIONAL',
]);
Capsule::table('op_rh_v2_pareos_jornada')->where('id', 45)->update([
    'estado_pareo' => 'PENDING_SYNC_COMPLETION', 'estado_completitud_l2' => 'UNKNOWN',
]);
Capsule::table('op_rh_v2_calculos_jornada')->where('id', 86)->update(['estado_calculo' => 'PENDING_SYNC']);
$provisionalApplied = $journeys;
$attach->invokeArgs($service, [&$provisionalApplied, []]);
$assert(($provisionalApplied[34]['automatic_lateness']['status'] ?? '') === 'PROVISIONAL'
    && ($provisionalApplied[34]['automatic_lateness']['m06_justified'] ?? false) === true
    && ($provisionalApplied[34]['temporary_attendance']['level2_status'] ?? '') === 'UNKNOWN'
    && ($provisionalApplied[34]['temporary_attendance']['evaluation_status'] ?? '') === 'AUTHORIZED_LATENESS_APPLIED'
    && ($provisionalApplied[34]['temporary_attendance']['human_review_status'] ?? '') === 'NOT_REQUIRED',
    'AUTHORIZED_LATENESS_APPLIED remains effective with provisional J1/J2, Level 2 UNKNOWN and NOT_REQUIRED review');
$assert(($provisionalApplied[34]['automatic_lateness']['m06_justified'] ?? false) === true
    && Capsule::table('op_rh_v2_incidencias_revisiones')->where('id', 1)->value('aprobado_por_usuario_id') === null,
    'direct NOT_REQUIRED application does not require a human approver to remain effective');
Capsule::table('op_rh_v2_evaluaciones_administrativas')->where('id', 5)->update([
    'estado_evaluacion' => 'AUTHORIZED_LATENESS_APPLIED', 'estado_retardo_automatico' => 'RETARDO',
]);
Capsule::table('op_rh_v2_pareos_jornada')->where('id', 45)->update([
    'estado_pareo' => 'EXACT_PAIR', 'estado_completitud_l2' => 'VERIFIED',
]);
Capsule::table('op_rh_v2_calculos_jornada')->where('id', 86)->update(['estado_calculo' => 'CALCULATED']);
$definitiveApplied = $journeys;
$attach->invokeArgs($service, [&$definitiveApplied, []]);
$assert(($definitiveApplied[34]['automatic_lateness']['status'] ?? '') === 'RETARDO'
    && ($definitiveApplied[34]['automatic_lateness']['m06_justified'] ?? false) === true
    && ($definitiveApplied[34]['temporary_attendance']['level2_status'] ?? '') === 'VERIFIED',
    'AUTHORIZED_LATENESS_APPLIED remains effective after current J2 and Level 2 become definitive');
$contextCases = [
    'worker' => ['table' => 'op_rh_v2_incidencias_maestro', 'values' => ['id_personal' => 566], 'restore' => ['id_personal' => 565]],
    'station' => ['table' => 'op_rh_v2_incidencias_maestro', 'values' => ['id_estacion' => 2], 'restore' => ['id_estacion' => null]],
    'locality' => ['table' => 'op_rh_v2_incidencias_maestro', 'values' => ['id_localidad' => 2], 'restore' => ['id_localidad' => 1]],
    'date' => ['table' => 'op_rh_v2_incidencias_maestro', 'values' => ['fecha_inicio_local' => '2026-12-05', 'fecha_fin_local' => '2026-12-05'], 'restore' => ['fecha_inicio_local' => '2026-12-04', 'fecha_fin_local' => '2026-12-04']],
    'policy' => ['table' => 'op_rh_v2_incidencias_revisiones', 'values' => ['id_politica_m11' => 99], 'restore' => ['id_politica_m11' => 4]],
    'application date' => ['table' => 'op_rh_v2_incidencias_aplicaciones', 'values' => ['fecha_jornada_local' => '2026-12-05'], 'restore' => ['fecha_jornada_local' => '2026-12-04']],
];
foreach ($contextCases as $contextLabel => $contextCase) {
    Capsule::table($contextCase['table'])->where('id', 1)->update($contextCase['values']);
    $mismatchedContext = $journeys;
    $attach->invokeArgs($service, [&$mismatchedContext, []]);
    $assert(($mismatchedContext[34]['automatic_lateness']['m06_justified'] ?? false) !== true,
        "a mismatched M06 {$contextLabel} is not projected as the current effect");
    Capsule::table($contextCase['table'])->where('id', 1)->update($contextCase['restore']);
}
$stationMapping = Capsule::table('tb_estaciones')->where('id', 1)->update(['id' => 5001]);
Capsule::table('op_rh_v2_incidencias_maestro')->where('id', 1)->update([
    'id_estacion' => 5001, 'alcance_incidencia' => 'WORKPLACE',
]);
$explicitStation = $journeys;
$attach->invokeArgs($service, [&$explicitStation, []]);
$assert(($explicitStation[34]['automatic_lateness']['m06_justified'] ?? false) === true,
    'explicit M06 station resolves to its canonical locality through unique numlista instead of ID equality');
Capsule::table('op_rh_v2_incidencias_maestro')->where('id', 1)->update(['id_estacion' => 1]);
$unmappedStation = $journeys;
$attach->invokeArgs($service, [&$unmappedStation, []]);
$assert(($unmappedStation[34]['automatic_lateness']['m06_justified'] ?? false) !== true,
    'explicit station without the canonical unique mapping is not treated as an effective M06 application');
Capsule::table('tb_estaciones')->where('id', 5001)->update(['id' => 1]);
Capsule::table('op_rh_v2_incidencias_maestro')->where('id', 1)->update([
    'id_estacion' => null, 'alcance_incidencia' => 'WORKER',
]);
$staleApplied = $journeys;
$staleApplied[34]['calculation']['id'] = 85;
$attach->invokeArgs($service, [&$staleApplied, []]);
$assert(($staleApplied[34]['automatic_lateness']['m06_justified'] ?? null) !== true,
    'an application linked to a historical calculation cannot authorize the current J2');
Capsule::table('op_rh_v2_evaluaciones_administrativas')->where('id', 5)->update([
    'estado_evaluacion' => 'NORMAL_COMPLETED', 'estado_retardo_automatico' => 'RETARDO',
]);
Capsule::table('op_rh_v2_pareos_jornada')->where('id', 45)->update(['estado_pareo' => 'EXACT_PAIR']);
Capsule::table('op_rh_v2_calculos_jornada')->where('id', 86)->update(['estado_calculo' => 'CALCULATED']);
Capsule::table('op_rh_v2_incidencias_aplicaciones')->where('id', 1)->update(['estado_aplicacion' => 'PENDING']);
Capsule::table('op_rh_v2_incidencias_maestro')->where('id', 2)->update(['estado_actual' => 'REVOKED']);
$nonApplied = $journeys;
$attach->invokeArgs($service, [&$nonApplied, []]);
$assert(($nonApplied[34]['automatic_lateness']['justified'] ?? true) === false
    && ($nonApplied[34]['automatic_lateness']['m06_justified'] ?? true) === false
    && ($nonApplied[34]['authorized_early_departure'] ?? true) === false,
    'pending or revoked M06 records never produce an administrative effect');

printf("CHECADOR_M01_CANONICAL_M11_READ_RESULT: %d PASS / %d FAIL\n", $passes, $failures);
exit($failures === 0 ? 0 : 1);
