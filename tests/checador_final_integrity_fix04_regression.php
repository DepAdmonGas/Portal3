<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/vendor/autoload.php';
spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'App\\')) return;
    $path = dirname(__DIR__) . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($path)) require_once $path;
}, true, true);
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use App\Services\ChecadorJourneySqlReadService;
use App\Services\ChecadorAttendanceProjection;
use App\Services\ChecadorM01IncidenceReadService;
use App\Models\Usuario;
$_ENV['APP_ENV'] = 'test';
$passes = 0; $fails = 0;
$assert = static function (bool $condition, string $label) use (&$passes, &$fails): void {
    echo ($condition ? 'PASS ' : 'FAIL ') . $label . "\n";
    $condition ? $passes++ : $fails++;
};
$c = new Capsule(); $c->addConnection(['driver'=>'sqlite','database'=>':memory:','prefix'=>''],'default'); $c->setAsGlobal(); $c->bootEloquent(); $s = Capsule::schema();
$s->create('op_rh_localidades', static function(Blueprint $t):void{$t->integer('id')->primary();$t->integer('numlista')->unique();});
$s->create('tb_estaciones', static function(Blueprint $t):void{$t->integer('id')->primary();$t->integer('numlista')->unique();$t->integer('estatus');});
$s->create('op_rh_v2_jornadas_programadas', static function(Blueprint $t):void{$t->integer('id')->primary();$t->integer('id_personal');$t->integer('id_estacion');$t->date('fecha_jornada_local');$t->string('tipo_jornada');$t->dateTime('scheduled_start_utc');$t->dateTime('scheduled_end_utc');$t->string('timezone_local');});
$s->create('op_rh_v2_pareos_jornada', static function(Blueprint $t):void{$t->integer('id')->primary();$t->integer('id_jornada_programada');$t->integer('revision_numero');$t->string('estado_pareo');$t->string('estado_completitud_l2');});
$s->create('op_rh_v2_calculos_jornada', static function(Blueprint $t):void{$t->integer('id')->primary();$t->integer('id_jornada_programada');$t->integer('id_pareo_jornada');$t->integer('revision_numero');$t->string('estado_calculo');$t->integer('segundos_programados_totales');$t->integer('segundos_trabajados_totales');});
$s->create('op_rh_v2_calculos_segmentos', static function(Blueprint $t):void{$t->integer('id')->primary();$t->integer('id_calculo_jornada');$t->integer('delta_llegada_segundos')->nullable();$t->integer('delta_salida_segundos')->nullable();});
$s->create('op_rh_v2_marcaciones_crudas', static function(Blueprint $t):void{$t->integer('id')->primary();$t->string('event_uuid');$t->integer('id_dispositivo');$t->dateTime('ocurrido_at_utc');});
$s->create('op_rh_v2_attendance_policy_versions', static function(Blueprint $t):void{$t->integer('id')->primary();$t->integer('policy_version');$t->date('effective_from_local_date');});
$s->create('op_rh_v2_evaluaciones_administrativas', static function(Blueprint $t):void{$t->integer('id')->primary();$t->integer('id_jornada_programada');$t->integer('id_calculo_jornada');$t->integer('revision_numero');$t->string('estado_evaluacion');$t->string('estado_revision_humana');$t->integer('revisado_por_usuario_id')->nullable();$t->string('estado_retardo_automatico');$t->integer('id_politica_m11');$t->integer('tolerancia_retardo_segundos');$t->integer('id_calculo_segmento_entrada');$t->integer('id_marcacion_entrada');$t->string('estado_entrada_temporal')->nullable();$t->integer('umbral_posible_falta_segundos')->nullable();});
$s->create('op_rh_v2_evaluaciones_incidencias', static function(Blueprint $t):void{$t->integer('id_evaluacion_administrativa');$t->integer('id_incidencia_aplicacion');});
$s->create('op_rh_v2_incidencias_aplicaciones', static function(Blueprint $t):void{$t->integer('id')->primary();$t->integer('id_incidencia_revision');$t->integer('id_jornada_programada');$t->date('fecha_jornada_local');$t->string('estado_aplicacion');});
$s->create('op_rh_v2_incidencias_revisiones', static function(Blueprint $t):void{$t->integer('id')->primary();$t->integer('id_incidencia_maestro');$t->integer('revision_numero');$t->string('estado_revision');$t->integer('aprobado_por_usuario_id')->nullable();$t->integer('id_politica_m11');$t->string('motivo');});
$s->create('op_rh_v2_incidencias_maestro', static function(Blueprint $t):void{$t->integer('id')->primary();$t->string('uuid_incidencia');$t->integer('id_personal');$t->integer('id_estacion')->nullable();$t->integer('id_localidad');$t->string('tipo_incidencia');$t->string('alcance_incidencia');$t->date('fecha_inicio_local');$t->date('fecha_fin_local');$t->string('estado_actual');$t->integer('revision_actual');});
$s->create('op_rh_v2_evaluaciones_ajustes', static function(Blueprint $t):void{$t->integer('id_evaluacion_administrativa');$t->integer('id_ajuste_administrativo');});
$s->create('op_rh_v2_ajustes_administrativos', static function(Blueprint $t):void{$t->integer('id')->primary();$t->string('uuid_ajuste_logico');$t->integer('revision_numero');$t->string('estado_ajuste');$t->integer('id_jornada_programada');$t->integer('id_calculo_jornada');$t->string('tipo_ajuste');$t->integer('aprobado_por_usuario_id')->nullable();});
Capsule::table('op_rh_localidades')->insert([['id'=>1,'numlista'=>101],['id'=>2,'numlista'=>102]]);
Capsule::table('tb_estaciones')->insert([['id'=>1,'numlista'=>101,'estatus'=>0],['id'=>2,'numlista'=>102,'estatus'=>0]]);
Capsule::table('op_rh_v2_jornadas_programadas')->insert(['id'=>62,'id_personal'=>565,'id_estacion'=>1,'fecha_jornada_local'=>'2026-12-08','tipo_jornada'=>'SCHEDULED','scheduled_start_utc'=>'2026-12-08 12:00:00','scheduled_end_utc'=>'2026-12-08 20:00:00','timezone_local'=>'America/Mexico_City']);
Capsule::table('op_rh_v2_pareos_jornada')->insert(['id'=>230,'id_jornada_programada'=>62,'revision_numero'=>7,'estado_pareo'=>'WINDOW_OPEN','estado_completitud_l2'=>'UNKNOWN']);
Capsule::table('op_rh_v2_calculos_jornada')->insert(['id'=>230,'id_jornada_programada'=>62,'id_pareo_jornada'=>230,'revision_numero'=>3,'estado_calculo'=>'PENDING_SYNC','segundos_programados_totales'=>28800,'segundos_trabajados_totales'=>25284]);
Capsule::table('op_rh_v2_calculos_segmentos')->insert(['id'=>230,'id_calculo_jornada'=>230,'delta_llegada_segundos'=>7513,'delta_salida_segundos'=>397]);
Capsule::table('op_rh_v2_marcaciones_crudas')->insert(['id'=>92,'event_uuid'=>'FIX04-ENTRY-92','id_dispositivo'=>1,'ocurrido_at_utc'=>'2026-12-08 14:05:13']);
Capsule::table('op_rh_v2_attendance_policy_versions')->insert(['id'=>25,'policy_version'=>25,'effective_from_local_date'=>'2026-12-01']);
Capsule::table('op_rh_v2_evaluaciones_administrativas')->insert(['id'=>215,'id_jornada_programada'=>62,'id_calculo_jornada'=>230,'revision_numero'=>7,'estado_evaluacion'=>'AUTHORIZED_LATENESS_APPLIED','estado_revision_humana'=>'NOT_REQUIRED','revisado_por_usuario_id'=>null,'estado_retardo_automatico'=>'PROVISIONAL','id_politica_m11'=>25,'tolerancia_retardo_segundos'=>1800,'id_calculo_segmento_entrada'=>230,'id_marcacion_entrada'=>92,'estado_entrada_temporal'=>'ENTRADA_RECONOCIDA']);
Capsule::table('op_rh_v2_incidencias_maestro')->insert(['id'=>3,'uuid_incidencia'=>'5e5ec419-4178-5289-a401-ba5755b475c7','id_personal'=>565,'id_estacion'=>null,'id_localidad'=>1,'tipo_incidencia'=>'AUTHORIZED_LATENESS','alcance_incidencia'=>'WORKER','fecha_inicio_local'=>'2026-12-08','fecha_fin_local'=>'2026-12-08','estado_actual'=>'ACTIVE','revision_actual'=>1]);
Capsule::table('op_rh_v2_incidencias_revisiones')->insert(['id'=>5,'id_incidencia_maestro'=>3,'revision_numero'=>1,'estado_revision'=>'ACTIVE','aprobado_por_usuario_id'=>33,'id_politica_m11'=>25,'motivo'=>'No aplica retardo']);
Capsule::table('op_rh_v2_incidencias_aplicaciones')->insert(['id'=>1,'id_incidencia_revision'=>5,'id_jornada_programada'=>62,'fecha_jornada_local'=>'2026-12-08','estado_aplicacion'=>'APPLIED']);
Capsule::table('op_rh_v2_evaluaciones_incidencias')->insert(['id_evaluacion_administrativa'=>215,'id_incidencia_aplicacion'=>1]);
$journeys=[62=>['id'=>62,'worker_id'=>565,'context'=>['id_estacion'=>1,'fecha_local'=>'2026-12-08'],'pairing'=>['id'=>230],'calculation'=>['id'=>230,'segundos_trabajados_totales'=>25284],'p1_status'=>'PENDING_SYNC_COMPLETION','p2_status'=>'PENDING_SYNC']];
$service=new ChecadorJourneySqlReadService();(new ReflectionMethod($service,'attachAutomaticLateness'))->invokeArgs($service,[&$journeys,[]]);
$auto=$journeys[62]['automatic_lateness']??[];
$full=['uuid_incidencia'=>'5e5ec419-4178-5289-a401-ba5755b475c7','worker_id'=>565,'workplace_id'=>1,'scope'=>'WORKER','category'=>'AUTHORIZED_LATENESS','start_date'=>'2026-12-08','end_date'=>'2026-12-08','current_status'=>'ACTIVE','current_revision'=>1,'reason'=>'No aplica retardo','revisions'=>[['revision_number'=>1,'id'=>5,'status'=>'ACTIVE','approved_by_user_id'=>33,'policy_id'=>25,'reason'=>'No aplica retardo']]];
$reader=new ChecadorM01IncidenceReadService(static fn()=>['ok'=>true,'data'=>['items'=>[$full],'pagination'=>['page'=>1,'per_page'=>100,'total_records'=>1,'total_pages'=>1]]],static fn()=>true);
$projected=$reader->readForWorker(new Usuario(),1,'2026-12-08',565,[1]);$m01=$projected['data']['items'][0]??[];
$effective=ChecadorAttendanceProjection::hasEffectiveAuthorizedLateness([$m01],$auto,565,1,'2026-12-08');
$controllerSummary=[
    'worker_id'=>565,'workplace_id'=>1,'start_date'=>'2026-12-08','end_date'=>'2026-12-08',
    'scope'=>'WORKER','category'=>'AUTHORIZED_LATENESS','status'=>'ACTIVE','revision'=>1,
];
$assert(ChecadorAttendanceProjection::hasEffectiveAuthorizedLateness([$controllerSummary],$auto,565,1,'2026-12-08') === false,
    'before-fix controller summary lacks current_revision and revisions, reproducing the modal false-negative');
$assert(ChecadorAttendanceProjection::hasEffectiveAuthorizedLateness([$full],$auto,565,1,'2026-12-08') === true,
    'full current M06 item validates successfully for the modal without changing persisted values');
$controllerSource=(string) file_get_contents(dirname(__DIR__).'/app/Controllers/ChecadorController.php');
$assert(str_contains($controllerSource, "hasEffectiveAuthorizedLateness(\n                \$m06Items, \$automaticLateness ?? [], \$workerId, \$workplaceId, \$date"),
    'detail controller validates the full M06 row internally and returns only its reduced reason summary');
$assert(($auto['m06_justified'] ?? null) === true,
    'exact WORKER incident with null station, canonical locality 1, policy 25 and APPLIED link is effective');
$assert(($journeys[62]['temporary_attendance']['evaluation_status'] ?? '') === 'AUTHORIZED_LATENESS_APPLIED'
    && ($journeys[62]['temporary_attendance']['human_review_status'] ?? '') === 'NOT_REQUIRED'
    && Capsule::table('op_rh_v2_evaluaciones_administrativas')->where('id',215)->value('revisado_por_usuario_id') === null
    && ($auto['status'] ?? '') === 'PROVISIONAL'
    && ($journeys[62]['temporary_attendance']['level2_status'] ?? '') === 'UNKNOWN',
    '215 latest evaluation retains AUTHORIZED_LATENESS_APPLIED, NOT_REQUIRED, null reviewer and unknown L2');
$assert(($m01['current_revision'] ?? null) === 1
    && ($m01['revisions'][0]['revision_number'] ?? null) === 1
    && ($m01['revisions'][0]['policy_id'] ?? null) === 25
    && ($m01['reason'] ?? null) === 'No aplica retardo'
    && !array_key_exists('evidence_reference', $m01),
    'M01 projects revision number 1 (distinct from physical revision PK 5), policy and original reason only');
$assert($effective === true, 'daily effective-lateness projection accepts current worker, locality, date, revision and policy');
$assert(($journeys[62]['calculation']['segundos_trabajados_totales'] ?? null) === 25284
    && ($journeys[62]['p2_status'] ?? '') === 'PENDING_SYNC',
    '25284 seconds and provisional PENDING_SYNC state remain untouched');
$assert(($m01['worker_id'] ?? null) !== 566 && ($m01['workplace_id'] ?? null) === 1
    && ($m01['date_range']['start_date'] ?? '') === '2026-12-08',
    'effective M06 result remains bounded to worker 565, locality 1 and 2026-12-08');
$presentation=\App\Services\ChecadorAttendanceResultPresentation::classify(['status'=>'incomplete','automatic_lateness'=>$auto,'authorized_lateness'=>$effective,'active_lateness_awaiting_evaluation'=>!$effective && ($m01['current_status']??'')==='ACTIVE','confirmed_seconds'=>null,'has_marks'=>true,'is_rest'=>false,'is_future'=>false,'is_unscheduled'=>false,'schedule_unavailable'=>false,'has_incident'=>true,'has_daily'=>true,'show_future_schedule_only'=>false,'missing_slot_label'=>'']);
$assert(($presentation['label'] ?? null) === 'Retardo autorizado'
    && ($presentation['label'] ?? null) !== 'Posible retardo'
    && !(!$effective && ($m01['current_status'] ?? '') === 'ACTIVE'),
    'daily presentation shows Retardo autorizado without the false application-pending message');
$assert(is_string($m01['reason'] ?? null) && $m01['reason'] === 'No aplica retardo',
    'daily modal source has the exact original M06 motive');
Capsule::table('op_rh_v2_incidencias_maestro')->where('id',3)->update(['id_localidad'=>2]);
$foreignLocality=$journeys; (new ReflectionMethod($service,'attachAutomaticLateness'))->invokeArgs($service,[&$foreignLocality,[]]);
$assert(($foreignLocality[62]['automatic_lateness']['m06_justified'] ?? null) === false,
    'same applied incident is rejected when its canonical locality differs from the journey');
Capsule::table('op_rh_v2_incidencias_maestro')->where('id',3)->update(['id_localidad'=>1,'id_personal'=>566]);
$foreignWorker=$journeys; (new ReflectionMethod($service,'attachAutomaticLateness'))->invokeArgs($service,[&$foreignWorker,[]]);
$assert(($foreignWorker[62]['automatic_lateness']['m06_justified'] ?? null) === false,
    'same applied incident is rejected for a different worker');
Capsule::table('op_rh_v2_incidencias_maestro')->where('id',3)->update(['id_personal'=>565,'alcance_incidencia'=>'WORKPLACE']);
$invalidScope=$journeys; (new ReflectionMethod($service,'attachAutomaticLateness'))->invokeArgs($service,[&$invalidScope,[]]);
$assert(($invalidScope[62]['automatic_lateness']['m06_justified'] ?? null) === false,
    'WORKPLACE scope with null station is not treated as a universal worker authorization');
Capsule::table('op_rh_v2_incidencias_maestro')->where('id',3)->update(['alcance_incidencia'=>'WORKER']);
Capsule::table('op_rh_v2_incidencias_aplicaciones')->where('id',1)->update(['estado_aplicacion'=>'PENDING']);
$pending=$journeys; (new ReflectionMethod($service,'attachAutomaticLateness'))->invokeArgs($service,[&$pending,[]]);
$assert(($pending[62]['automatic_lateness']['m06_justified'] ?? null) === false,
    'an active incidence without APPLIED application is not effective');
Capsule::table('op_rh_v2_incidencias_aplicaciones')->where('id',1)->update(['estado_aplicacion'=>'APPLIED']);
Capsule::table('op_rh_v2_incidencias_maestro')->where('id',3)->update(['estado_actual'=>'REVOKED']);
$revoked=$journeys; (new ReflectionMethod($service,'attachAutomaticLateness'))->invokeArgs($service,[&$revoked,[]]);
$assert(($revoked[62]['automatic_lateness']['m06_justified'] ?? null) === false,
    'a revoked incidence is not effective');
echo "RESULT {$passes} PASS {$fails} FAIL\n";
exit($fails === 0 ? 0 : 1);
