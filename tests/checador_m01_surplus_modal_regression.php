<?php

declare(strict_types=1);
require __DIR__ . '/../vendor/autoload.php';
App\Core\Session::init();
use Illuminate\Database\Capsule\Manager as Capsule;
use App\Services\ChecadorJourneySqlReadService;
use App\Services\ChecadorAttendanceProjection;

$capsule = new Capsule();
$capsule->addConnection(['driver'=>'sqlite','database'=>':memory:','prefix'=>''], 'default');
$capsule->setAsGlobal();
$db = Capsule::connection();
foreach ([
 'CREATE TABLE op_rh_localidades (id INTEGER PRIMARY KEY)',
 'CREATE TABLE op_rh_personal (id INTEGER PRIMARY KEY,nombre_completo TEXT,no_colaborador TEXT)',
 'CREATE TABLE op_rh_v2_localidades_zonas_horarias (id_localidad INTEGER,timezone_iana TEXT,valido_desde TEXT,valido_hasta TEXT)',
 'CREATE TABLE op_rh_v2_jornadas_programadas (id INTEGER PRIMARY KEY,id_personal INTEGER,id_estacion INTEGER,fecha_jornada_local TEXT,id_asignacion_origen INTEGER,id_plantilla_origen INTEGER,tipo_jornada TEXT,scheduled_start_utc TEXT,scheduled_end_utc TEXT,timezone_local TEXT,payload_segmentos_json TEXT,creado_at_utc TEXT,actualizado_at_utc TEXT)',
 'CREATE TABLE op_rh_v2_pareos_jornada (id INTEGER PRIMARY KEY,id_jornada_programada INTEGER,id_personal INTEGER,id_estacion INTEGER,fecha_jornada_local TEXT,revision_numero INTEGER,version_algoritmo TEXT,estado_completitud_l2 TEXT,estado_pareo TEXT,fingerprint_ejecucion TEXT,supercedido_por_id INTEGER,creado_at_utc TEXT)',
 'CREATE TABLE op_rh_v2_pareos_segmentos (id INTEGER PRIMARY KEY,id_pareo_jornada INTEGER,ordinal_segmento INTEGER,id_marcacion_entrada INTEGER,id_marcacion_salida INTEGER,estado_segmento TEXT,creado_at_utc TEXT)',
 'CREATE TABLE op_rh_v2_pareos_marcaciones_asociadas (id INTEGER PRIMARY KEY,id_pareo_jornada INTEGER,id_pareo_segmento INTEGER,id_marcacion_cruda INTEGER,rol_marcacion TEXT,creado_at_utc TEXT)',
 'CREATE TABLE op_rh_v2_marcaciones_crudas (id INTEGER PRIMARY KEY,event_uuid TEXT,id_dispositivo INTEGER,id_estacion_resuelta INTEGER,id_personal_resuelto INTEGER,ocurrido_at_utc TEXT,recibido_at_utc TEXT,metodo_captura TEXT,processing_status TEXT)',
 'CREATE TABLE op_rh_v2_calculos_jornada (id INTEGER PRIMARY KEY,id_jornada_programada INTEGER,id_pareo_jornada INTEGER,id_personal INTEGER,id_estacion INTEGER,fecha_jornada_local TEXT,revision_numero INTEGER,version_algoritmo_calculo TEXT,estado_calculo TEXT,segundos_programados_totales INTEGER,segundos_trabajados_totales INTEGER,segundos_candidatos_fuera_horario INTEGER,fingerprint_ejecucion TEXT,creado_at_utc TEXT)',
 'CREATE TABLE op_rh_v2_calculos_segmentos (id INTEGER PRIMARY KEY,id_calculo_jornada INTEGER,id_pareo_segmento INTEGER,ordinal_segmento INTEGER,tipo_segmento TEXT,estado_segmento TEXT,segundos_programados INTEGER,segundos_trabajados INTEGER,delta_llegada_segundos INTEGER,delta_salida_segundos INTEGER,segundos_candidatos_fuera_horario INTEGER,creado_at_utc TEXT)',
] as $ddl) $db->statement($ddl);
$db->table('op_rh_localidades')->insert(['id'=>1]);
$db->table('op_rh_v2_localidades_zonas_horarias')->insert(['id_localidad'=>1,'timezone_iana'=>'UTC','valido_desde'=>'2026-01-01 00:00:00','valido_hasta'=>null]);
$db->table('op_rh_personal')->insert(['id'=>900001,'nombre_completo'=>'Persona sintética','no_colaborador'=>'FIX']);
// Isolated Interlomas locality 1 scenario for Jornada 9; every fixture identity/event stays in this in-memory SQLite database.
$db->table('op_rh_v2_jornadas_programadas')->insert(['id'=>9,'id_personal'=>900001,'id_estacion'=>1,'fecha_jornada_local'=>'2026-11-30','tipo_jornada'=>'SCHEDULED','timezone_local'=>'UTC','payload_segmentos_json'=>'[]','creado_at_utc'=>'2026-11-30 00:00:00','actualizado_at_utc'=>'2026-11-30 00:00:00']);
$raw = [];
for ($i=1;$i<=8;$i++) {
 $event=['id'=>$i,'event_uuid'=>'fixture-punch-'.$i,'id_dispositivo'=>2,'id_estacion_resuelta'=>1,'id_personal_resuelto'=>900001,'ocurrido_at_utc'=>sprintf('2026-11-30 %02d:00:00',$i+6),'recibido_at_utc'=>'2026-11-30 15:00:00','metodo_captura'=>'BIOMETRIC','processing_status'=>'RECEIVED'];
 $db->table('op_rh_v2_marcaciones_crudas')->insert($event);
 $event['integrity_seal_present']=true;
 $event['local_time']=['date'=>'2026-11-30','time'=>sprintf('%02d:00',$i+6)];
 $raw[]=$event;
}
foreach ([10=>1,14=>2,15=>3,16=>4] as $pairingId=>$rev) {
 $db->table('op_rh_v2_pareos_jornada')->insert(['id'=>$pairingId,'id_jornada_programada'=>9,'id_personal'=>900001,'id_estacion'=>1,'fecha_jornada_local'=>'2026-11-30','revision_numero'=>$rev,'version_algoritmo'=>'fixture','estado_completitud_l2'=>'UNKNOWN','estado_pareo'=>'PENDING_SYNC_COMPLETION','supercedido_por_id'=>null,'creado_at_utc'=>'2026-11-30 15:00:00']);
 $db->table('op_rh_v2_pareos_segmentos')->insert(['id'=>$pairingId,'id_pareo_jornada'=>$pairingId,'ordinal_segmento'=>1,'id_marcacion_entrada'=>1,'estado_segmento'=>'PARTIAL_MISSING_OUT','creado_at_utc'=>'2026-11-30 15:00:00']);
 $db->table('op_rh_v2_calculos_jornada')->insert(['id'=>100+$pairingId,'id_jornada_programada'=>9,'id_pareo_jornada'=>$pairingId,'id_personal'=>900001,'id_estacion'=>1,'fecha_jornada_local'=>'2026-11-30','revision_numero'=>$rev,'version_algoritmo_calculo'=>'fixture','estado_calculo'=>'PENDING_SYNC','creado_at_utc'=>'2026-11-30 15:00:00']);
 for ($i=1;$i<=($rev===4?7:1);$i++) $db->table('op_rh_v2_pareos_marcaciones_asociadas')->insert(['id'=>$pairingId*100+$i,'id_pareo_jornada'=>$pairingId,'id_pareo_segmento'=>$i===1?$pairingId:null,'id_marcacion_cruda'=>$i,'rol_marcacion'=>$i===1?'ENTRY':'SURPLUS','creado_at_utc'=>'2026-11-30 15:00:00']);
}
$reader = new ChecadorJourneySqlReadService(static fn(int $id): bool => $id===1,
 static fn(int $worker,int $workplace,string $effective,string $recorded): array => ['status'=>'RESOLVED_SINGLE','assignments'=>[['workplace_id'=>$workplace]]]);
$result=$reader->read(1,'2026-11-30','2026-11-30',900001);
$journey=$result['data']['journeys'][9]??[];
$row=ChecadorAttendanceProjection::workerRow(['worker_id'=>900001,'full_name'=>'Persona sintética'], $raw, $journey, 'UTC');
$row['p1_status']=$journey['p1_status']??null;
$row['p2_status']=$journey['p2_status']??null;
$row['journey_message']='P1: completitud de sincronización pendiente · P2: sincronización pendiente';
$row['incidence_count']=1;
$selectedWorkplaceId=1; $selectedWorkplaceName='Estación sintética'; $selectedDate='2026-11-30';
$attendanceRows=[$row]; $state='success'; $attendanceCoverage=['complete'=>false];
$administrativeIncidences=[900001=>[['category'=>'PERMISSION','current_status'=>'ACTIVE','current_revision'=>1,'uuid_incidencia'=>'INC-SYNTHETIC','date_range'=>['start_date'=>'2026-11-30','end_date'=>'2026-11-30']]]];
ob_start(); require __DIR__.'/../app/Views/departamento-operativo/2-recursos-humanos/checador/daily-attendance.php'; $html=(string)ob_get_clean();
$passed=0;$failed=0;
$assert=static function(bool $ok,string $label) use (&$passed,&$failed):void { echo ($ok?'PASS ':'FAIL ').$label."\n"; $ok?$passed++:$failed++; };
$assert(($result['ok']??false) && count($result['data']['journeys']??[])===1 && ($journey['pairing']['id']??0)==16 && ($journey['pairing']['revision_numero']??0)==4 && ($journey['calculation']['id_pareo_jornada']??0)==16 && count($journey['pairing_history']??[])===4, 'SQL C01 selects revision 4 and matching J2 while retaining history');
$assert(($journey['persisted_pairing_events'][0]['local_time']['time_seconds']??'')==='07:00:00' && ($journey['persisted_pairing_events'][0]['local_time']['utc']??'')==='2026-11-30 07:00:00', 'Jornada local display uses the capture-time zone and retains UTC');
$assert(($journey['p1_status']??'')==='PENDING_SYNC_COMPLETION' && ($journey['p2_status']??'')==='PENDING_SYNC', 'provisional statuses survive SQL read');
$assert(($row['slots']['ENTRY:1']['event']['event_uuid']??'')==='fixture-punch-1' && ($row['slots']['EXIT:1']['event']??null)===null && ($row['slots']['ENTRY:2']['event']??null)===null && ($row['slots']['EXIT:2']['event']??null)===null, 'only persisted ENTRY fills a position');
$assert(count($row['additional_events'])===7 && count(array_filter($row['additional_events'],static fn($e)=>($e['pairing_role']??'')==='SURPLUS'))===6 && count(array_unique(array_column($row['additional_events'],'event_uuid')))===7, 'raw events merge with six P1 SURPLUS associations without duplicates');
$assert(count(array_filter($row['additional_events'],static fn($e)=>($e['event_uuid']??'')==='fixture-punch-8' && !isset($e['pairing_role'])))===1, 'unassociated raw event remains pending');
preg_match('/<section[^>]*-punches-title[\s\S]*?<\/section>/', $html, $operationalSection);
$punchHtml=$operationalSection[0]??'';
$assert(substr_count($punchHtml,'>Marcación adicional</th>')===6 && substr_count($punchHtml,'>Registro pendiente de clasificación</th>')===1, 'operational modal table renders six surplus and one pending event');
$assert(str_contains($html,'fixture-punch-8') && str_contains($html,'Evidencia almacenada; verificación no confirmada') && str_contains($html,'Resultado provisional') && str_contains($html,'No se ha confirmado que el resultado incluya todas las marcaciones guardadas') && str_contains($html,'Permiso'), 'modal retains provenance, incidence and incomplete-evidence warnings in plain language');
$assert(($journey['evaluated_raw_events']??null)===null && ($row['persisted_pairing_subset']??false)===true, 'P1 subset is not represented as a complete evaluated-event snapshot');
$journeys=[$journey]; $journeyPagination=['page'=>1,'total_records'=>1,'total_pages'=>1];
$startDate='2026-11-30'; $endDate='2026-11-30'; $workerSelectOptions=[];
ob_start(); require __DIR__.'/../app/Views/departamento-operativo/2-recursos-humanos/checador/workspace-journeys.php'; $historyHtml=(string)ob_get_clean();
$assert(str_contains($historyHtml,'Marcaciones asociadas al pareo (7)') && str_contains($historyHtml,'fixture-punch-7') && str_contains($historyHtml,'Historial original de evaluaciones (8)'), 'Jornada traceability and revision history retain persisted associations');
$db->table('op_rh_v2_pareos_jornada')->where('id',16)->update(['estado_completitud_l2'=>'VERIFIED','estado_pareo'=>'EXACT_PAIR']);
$db->table('op_rh_v2_pareos_segmentos')->where('id',16)->update(['id_marcacion_salida'=>2,'estado_segmento'=>'PAIRED']);
$db->table('op_rh_v2_pareos_marcaciones_asociadas')->where('id',1602)->update(['rol_marcacion'=>'EXIT','id_pareo_segmento'=>16]);
$db->table('op_rh_v2_calculos_jornada')->where('id',116)->update(['estado_calculo'=>'CALCULATED','segundos_trabajados_totales'=>28800]);
$db->statement('CREATE TABLE op_rh_v2_incidencias_maestro (id INTEGER PRIMARY KEY, id_personal INTEGER, tipo_incidencia TEXT, estado_actual TEXT, revision_actual INTEGER, uuid_incidencia TEXT, fecha_inicio_local TEXT, fecha_fin_local TEXT)');
$db->table('op_rh_v2_incidencias_maestro')->insert(['id'=>1,'id_personal'=>900001,'tipo_incidencia'=>'PERMISSION','estado_actual'=>'ACTIVE','revision_actual'=>1,'uuid_incidencia'=>'INC-SYNTHETIC','fecha_inicio_local'=>'2026-11-30','fecha_fin_local'=>'2026-11-30']);
$definitiveResult=$reader->read(1,'2026-11-30','2026-11-30',900001);
$definitive=$definitiveResult['data']['journeys'][9]??[];
$definitiveRow=ChecadorAttendanceProjection::workerRow(['worker_id'=>900001,'full_name'=>'Persona sintética'],$raw,$definitive,'UTC');
$definitiveRow['incidence_count']=$db->table('op_rh_v2_incidencias_maestro')->where('id_personal',900001)->count();
$storedIncidence=$db->table('op_rh_v2_incidencias_maestro')->where('id_personal',900001)->first();
$administrativeIncidences=[900001=>[['category'=>$storedIncidence->tipo_incidencia,'current_status'=>$storedIncidence->estado_actual,'current_revision'=>$storedIncidence->revision_actual,'uuid_incidencia'=>$storedIncidence->uuid_incidencia,'date_range'=>['start_date'=>$storedIncidence->fecha_inicio_local,'end_date'=>$storedIncidence->fecha_fin_local]]]];
$attendanceRows=[$definitiveRow];
ob_start(); require __DIR__.'/../app/Views/departamento-operativo/2-recursos-humanos/checador/daily-attendance.php'; $definitiveHtml=(string)ob_get_clean();
$assert(($definitiveResult['ok']??false) && ($definitive['p1_status']??'')==='EXACT_PAIR' && ($definitive['p2_status']??'')==='CALCULATED' && (int)($definitive['calculation']['segundos_trabajados_totales']??0)===28800, 'isolated SQL reads persisted definitive J1 and J2 with eight worked hours');
$assert(($definitiveRow['slots']['ENTRY:1']['event']['event_uuid']??'')==='fixture-punch-1' && ($definitiveRow['slots']['EXIT:1']['event']['event_uuid']??'')==='fixture-punch-2' && ($definitiveRow['status']??'')==='evaluated' && str_contains($definitiveHtml,'Permiso'), 'definitive attendance displays persisted entry, exit, status and corresponding isolated incidence');
$journeys=[$definitive];
ob_start(); require __DIR__.'/../app/Views/departamento-operativo/2-recursos-humanos/checador/workspace-journeys.php'; $definitiveHistory=(string)ob_get_clean();
$assert(str_contains($definitiveHistory,'8 h') && str_contains($definitiveHistory,'Evaluación disponible'), 'journey view displays stored worked hours and definitive status');
printf("RESULT %d PASS / %d FAIL\n",$passed,$failed); exit($failed?1:0);
