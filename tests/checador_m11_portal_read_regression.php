<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;

$passes = 0;
$failures = 0;
$assert = static function (bool $condition, string $label) use (&$passes, &$failures): void {
    echo ($condition ? 'PASS ' : 'FAIL ') . $label . "\n";
    $condition ? $passes++ : $failures++;
};

$reader = file_get_contents(__DIR__ . '/../app/Services/ChecadorJourneySqlReadService.php') ?: '';
$controller = file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php') ?: '';
$view = file_get_contents(__DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/daily-attendance.php') ?: '';
$projection = file_get_contents(__DIR__ . '/../app/Services/ChecadorAttendanceProjection.php') ?: '';
$start = strpos($reader, 'private function attachAutomaticLateness(');
$end = strpos($reader, 'private function select', $start === false ? 0 : $start);
$method = $start !== false ? substr($reader, $start, $end === false ? null : $end - $start) : '';

$assert(str_contains($reader, '$this->attachAutomaticLateness($journeys, $pageRows)')
    && str_contains($method, "'estado_retardo_automatico'")
    && str_contains($method, "'id_politica_m11'")
    && str_contains($method, "'tolerancia_retardo_segundos'")
    && str_contains($method, "'id_calculo_segmento_entrada'")
    && str_contains($method, "'id_marcacion_entrada'"), 'M11 SQL reads the five persisted provenance columns and attaches to the projected journey');
$assert(str_contains($method, 'estado_entrada_temporal') && str_contains($method, 'umbral_posible_falta_segundos')
    && str_contains($method, "'temporary_attendance'") && str_contains($method, "'level2_status'")
    && str_contains($method, "'schema_unavailable'"), 'temporary attendance state and threshold snapshot are read separately with a pre-migration fallback');
$assert(str_contains($method, 'MAX(p2.revision_numero)')
    && str_contains($method, 'MAX(c2.revision_numero)')
    && str_contains($method, 'e.id_calculo_jornada=c.id')
    && str_contains($method, 'seg.id_calculo_jornada=c.id'), 'only the current P1, its current P2 and matching latest administrative evaluation are read');
$assert(str_contains($method, 'ORDER BY e2.revision_numero DESC,e2.id DESC LIMIT 1')
    && str_contains($method, 'AND e.id_calculo_jornada=c.id')
    && str_contains($method, 'p.estado_completitud_l2'), 'the last evaluation is exposed only when it references the current J2 and J1 coverage remains separate');
$assert(str_contains($method, "THEN 'POSIBLE_RETARDO'")
    && str_contains($method, "THEN 'SIN_POSIBLE_RETARDO'")
    && str_contains($method, 'seg.delta_llegada_segundos>e.tolerancia_retardo_segundos')
    && str_contains($method, 'seg.delta_llegada_segundos<=e.tolerancia_retardo_segundos')
    && !str_contains($method, 'retardo_tolerance_minutes'), 'provisional label follows the canonical SQL CASE and never recalculates the threshold in PHP');
$assert(str_contains($method, "im.tipo_incidencia='AUTHORIZED_LATENESS'")
    && str_contains($method, "ia.estado_aplicacion='APPLIED'")
    && str_contains($method, 'im.revision_actual=ir.revision_numero')
    && str_contains($method, 'ir.aprobado_por_usuario_id IS NOT NULL')
    && str_contains($method, "aj.tipo_ajuste='JUSTIFY_LATENESS'")
    && str_contains($method, 'aj.aprobado_por_usuario_id IS NOT NULL'), 'a justified label requires a linked, active, current and approved canonical authorization');
$assert(str_contains($method, "['availability' => 'schema_unavailable']")
    && str_contains($method, 'Logger::warning')
    && str_contains($method, 'hasColumns')
    && !preg_match('/\b(INSERT|UPDATE|DELETE|REPLACE)\b/i', $method), 'an unapplied additive migration logs a controlled diagnostic and retains read-only behavior');
$assert(str_contains($controller, "\$row['automatic_lateness']")
    && str_contains($controller, "\$row['temporary_attendance']")
    && str_contains($view, "'Posible retardo'") && str_contains($view, "'Retardo justificado'")
    && str_contains($view, "'ENTRADA_PENDIENTE'") && str_contains($view, "'ENTRADA_VENCIDA'") && str_contains($view, "'POSIBLE_FALTA'")
    && str_contains($view, "\$viewRow['secondary_attendance_label']")
    && !str_contains($view, 'Puntualidad: <?=')
    && str_contains($view, 'Diferencia de llegada')
    && !str_contains($view, 'Retardo automático:'), 'daily controller and view present M11 in plain language without a second business rule');

$assert(str_contains($projection, "'no_absence_inference' => true")
    && !str_contains($method, 'time()') && !str_contains($method, 'time(')
    && !str_contains($method, 'possible_absence_threshold_minutes >'), 'Portal3 does not calculate temporary absence thresholds or alter M01 absence semantics');

// Exercise the explicit old-schema fallback with an isolated in-memory SQLite connection.
$_ENV['APP_ENV'] = 'test';
$_ENV['LOG_PATH'] = sys_get_temp_dir() . '/portal3-checador-m11-schema-' . getmypid() . '.log';
$capsule = new Capsule();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$capsule->setAsGlobal();
$capsule->bootEloquent();
$schema = $capsule->schema();
$service = new App\Services\ChecadorJourneySqlReadService();
$methodReflection = new ReflectionMethod($service, 'attachAutomaticLateness');
$journeys = [10 => ['id' => 10], 11 => ['id' => 11]];
$methodReflection->invokeArgs($service, [&$journeys, []]);
$assert(($journeys[10]['automatic_lateness']['availability'] ?? '') === 'schema_unavailable'
    && ($journeys[11]['automatic_lateness']['availability'] ?? '') === 'schema_unavailable', 'old schemas keep daily journey results and mark only the optional M11 projection unavailable');

// Exercise the temporal-column fallback while the established lateness columns still exist.
$schema->create('op_rh_v2_jornadas_programadas', static function (Blueprint $table): void {
    $table->integer('id'); $table->integer('id_personal'); $table->integer('id_estacion');
    $table->date('fecha_jornada_local'); $table->dateTime('scheduled_start_utc')->nullable(); $table->string('timezone_local');
});
$schema->create('op_rh_v2_pareos_jornada', static function (Blueprint $table): void {
    $table->integer('id'); $table->integer('id_jornada_programada'); $table->integer('revision_numero');
    $table->string('estado_pareo'); $table->string('estado_completitud_l2')->nullable();
});
$schema->create('op_rh_v2_calculos_jornada', static function (Blueprint $table): void {
    $table->integer('id'); $table->integer('id_jornada_programada'); $table->integer('id_pareo_jornada');
    $table->integer('revision_numero'); $table->string('estado_calculo'); $table->integer('segundos_trabajados_totales')->nullable();
});
$schema->create('op_rh_v2_calculos_segmentos', static function (Blueprint $table): void {
    $table->integer('id'); $table->integer('id_calculo_jornada'); $table->integer('delta_llegada_segundos')->nullable();
});
$schema->create('op_rh_v2_marcaciones_crudas', static function (Blueprint $table): void {
    $table->integer('id'); $table->string('event_uuid'); $table->dateTime('ocurrido_at_utc')->nullable();
});
$schema->create('op_rh_v2_attendance_policy_versions', static function (Blueprint $table): void {
    $table->integer('id'); $table->integer('policy_version'); $table->date('effective_from_local_date');
});
$schema->create('op_rh_v2_evaluaciones_administrativas', static function (Blueprint $table): void {
    $table->integer('id'); $table->integer('id_jornada_programada'); $table->integer('id_calculo_jornada');
    $table->integer('revision_numero'); $table->string('estado_evaluacion')->nullable(); $table->string('estado_revision_humana')->nullable();
    $table->string('estado_retardo_automatico')->nullable(); $table->integer('id_politica_m11')->nullable();
    $table->integer('tolerancia_retardo_segundos')->nullable(); $table->integer('id_calculo_segmento_entrada')->nullable();
    $table->integer('id_marcacion_entrada')->nullable();
});
Capsule::table('op_rh_v2_jornadas_programadas')->insert(['id'=>1,'id_personal'=>100,'id_estacion'=>4,
    'fecha_jornada_local'=>'2026-12-03','scheduled_start_utc'=>'2026-12-03 14:00:00','timezone_local'=>'America/Mexico_City']);
Capsule::table('op_rh_v2_pareos_jornada')->insert([
    ['id'=>1,'id_jornada_programada'=>1,'revision_numero'=>1,'estado_pareo'=>'OLD','estado_completitud_l2'=>'INCOMPLETE'],
    ['id'=>2,'id_jornada_programada'=>1,'revision_numero'=>2,'estado_pareo'=>'CURRENT','estado_completitud_l2'=>'UNKNOWN'],
]);
Capsule::table('op_rh_v2_calculos_jornada')->insert([
    ['id'=>1,'id_jornada_programada'=>1,'id_pareo_jornada'=>1,'revision_numero'=>1,'estado_calculo'=>'OLD','segundos_trabajados_totales'=>0],
    ['id'=>2,'id_jornada_programada'=>1,'id_pareo_jornada'=>2,'revision_numero'=>1,'estado_calculo'=>'CURRENT','segundos_trabajados_totales'=>null],
]);
Capsule::table('op_rh_v2_evaluaciones_administrativas')->insert([
    ['id'=>1,'id_jornada_programada'=>1,'id_calculo_jornada'=>1,'revision_numero'=>1,'estado_evaluacion'=>'REVIEW_REQUIRED','estado_revision_humana'=>'PENDING_REVIEW','estado_retardo_automatico'=>'INDETERMINADO'],
    ['id'=>2,'id_jornada_programada'=>1,'id_calculo_jornada'=>2,'revision_numero'=>2,'estado_evaluacion'=>'PENDING_REVIEW','estado_revision_humana'=>'PENDING_REVIEW','estado_retardo_automatico'=>'PROVISIONAL'],
]);
Capsule::table('op_rh_v2_calculos_segmentos')->insert(['id'=>2,'id_calculo_jornada'=>2,'delta_llegada_segundos'=>null]);
$temporaryJourneys = [1 => ['id'=>1,'worker_id'=>100,'context'=>['id_estacion'=>4,'fecha_local'=>'2026-12-03'],
    'pairing'=>['id'=>2],'calculation'=>['id'=>2]]];
$methodReflection->invokeArgs($service, [&$temporaryJourneys, []]);
$assert(($temporaryJourneys[1]['automatic_lateness']['availability'] ?? '') === 'available'
    && ($temporaryJourneys[1]['temporary_attendance']['availability'] ?? '') === 'schema_unavailable'
    && ($temporaryJourneys[1]['temporary_attendance']['status'] ?? null) === null,
    'old M11 evaluation schemas retain lateness read while temporal status is explicitly unavailable');

// A current status can only attach when it belongs to the current J2; latest historical rows are never substituted.
$schema->table('op_rh_v2_evaluaciones_administrativas', static function (Blueprint $table): void {
    $table->string('estado_entrada_temporal')->nullable(); $table->integer('umbral_posible_falta_segundos')->nullable();
});
Capsule::table('op_rh_v2_evaluaciones_administrativas')->where('id',2)->update([
    'estado_entrada_temporal'=>'POSIBLE_FALTA','umbral_posible_falta_segundos'=>3600,
]);
$methodReflection->invokeArgs($service, [&$temporaryJourneys, []]);
$assert(($temporaryJourneys[1]['temporary_attendance']['status'] ?? '') === 'POSIBLE_FALTA'
    && ($temporaryJourneys[1]['temporary_attendance']['threshold_seconds'] ?? null) === 3600
    && ($temporaryJourneys[1]['temporary_attendance']['level2_status'] ?? '') === 'UNKNOWN',
    'current persisted temporary state and threshold are attached while Level 2 remains a separate dimension');
Capsule::table('op_rh_v2_evaluaciones_administrativas')->insert([
    'id'=>3,'id_jornada_programada'=>1,'id_calculo_jornada'=>1,'revision_numero'=>3,
    'estado_evaluacion'=>'PENDING_REVIEW','estado_revision_humana'=>'PENDING_REVIEW',
    'estado_retardo_automatico'=>'INDETERMINADO','estado_entrada_temporal'=>'ENTRADA_VENCIDA','umbral_posible_falta_segundos'=>3600,
]);
$methodReflection->invokeArgs($service, [&$temporaryJourneys, []]);
$assert(($temporaryJourneys[1]['temporary_attendance']['availability'] ?? '') === 'not_classified'
    && ($temporaryJourneys[1]['temporary_attendance']['status'] ?? null) === null,
    'a latest evaluation tied to historical J2 is not reused as a current temporal classification');

printf("CHECADOR_M11_PORTAL_READ_RESULT: %d PASS / %d FAIL\n", $passes, $failures);
exit($failures === 0 ? 0 : 1);
