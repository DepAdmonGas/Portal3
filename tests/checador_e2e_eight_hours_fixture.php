<?php
declare(strict_types=1);
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
require_once getenv('E2E_API_ROOT').'/tests/test_mariadb_isolation_guard.php';
TestMariaDbIsolationGuard::requireExplicitAuthorization();
$socket=getenv('JOURNEY_BATCH_TEST_SOCKET');
if(!is_string($socket)||!preg_match('~^/tmp/checador-batch-validation-[A-Za-z0-9]+/mysql\.sock$~D',$socket)||is_link($socket))throw new RuntimeException('ISOLATED_SOCKET_REQUIRED');
$root=realpath(dirname($socket)); if($root!==dirname($socket))throw new RuntimeException('ISOLATED_ROOT_REQUIRED');
$db=mysqli_init();$db->real_connect('localhost','root','','checador_batch_isolated_v1',0,$socket);
$id=$db->query('SELECT DATABASE() db,@@datadir datadir,@@socket socket,@@port port')->fetch_assoc();
if($id['db']!=='checador_batch_isolated_v1'||realpath($id['datadir'])!==$root.'/data'||$id['socket']!==$socket||(int)$id['port']!==0||!str_contains($db->host_info,'socket'))throw new RuntimeException('ISOLATION_VERIFICATION_FAILED');
TestMariaDbIsolationGuard::assertConnection($db, $socket);
foreach(['op_rh_localidades','tb_estaciones','op_rh_v2_jornadas_programadas','op_rh_v2_attendance_policy_versions','op_rh_personal'] as $table)if((int)$db->query("SELECT COUNT(*) n FROM `$table`")->fetch_assoc()['n']!==0)throw new RuntimeException('BASELINE_MUST_BE_EMPTY');
require_once getenv('E2E_API_ROOT').'/scripts/JourneyBatchProcessor.php';
require_once getenv('E2E_API_ROOT').'/scripts/journey_batch_runtime.php';
require_once getenv('E2E_API_ROOT').'/modelo/v2/shift/ScheduleResolutionService.php';
require_once getenv('E2E_API_ROOT').'/modelo/v2/shift/WorkplaceTimezoneAuthorityService.php';
require_once getenv('E2E_API_ROOT').'/modelo/v2/shift/WorkplaceCoverageFeatureGate.php';
require_once getenv('E2E_API_ROOT').'/modelo/v2/journey/JourneyExecutionCoordinator.php';
require_once getenv('E2E_API_ROOT').'/modelo/v2/journey/JourneySharedExecutionService.php';
$db->query("SET SESSION time_zone='+00:00'"); date_default_timezone_set('UTC');
// Keep both synthetic work dates fully closed even when the runner starts late
// in the local evening and the API's responsibility window crosses UTC midnight.
$date=gmdate('Y-m-d',time()-2*86400);$date2=gmdate('Y-m-d',strtotime($date.' UTC')-86400);$p01Date=gmdate('Y-m-d',strtotime($date2.' UTC')-4*86400);$weekday=['LUNES','MARTES','MIERCOLES','JUEVES','VIERNES','SABADO','DOMINGO'][(int)gmdate('N',strtotime($date.' UTC'))-1];$weekday2=['LUNES','MARTES','MIERCOLES','JUEVES','VIERNES','SABADO','DOMINGO'][(int)gmdate('N',strtotime($date2.' UTC'))-1];$p01Weekday=['LUNES','MARTES','MIERCOLES','JUEVES','VIERNES','SABADO','DOMINGO'][(int)gmdate('N',strtotime($p01Date.' UTC'))-1];
$p02Timezone=new DateTimeZone('America/Mexico_City');$p02NowRaw=new DateTimeImmutable('now',$p02Timezone);$p02NowLocal=$p02NowRaw->setTime((int)$p02NowRaw->format('H'),(int)$p02NowRaw->format('i'),0);$p02StartLocal=$p02NowLocal->modify('-8 hours');$p02EndLocal=$p02NowLocal->modify('+2 hours');$p02Date=$p02StartLocal->format('Y-m-d');$p02Weekday=['LUNES','MARTES','MIERCOLES','JUEVES','VIERNES','SABADO','DOMINGO'][(int)$p02StartLocal->format('N')-1];$p04Date='2026-10-05';$p04Weekday='LUNES';
$coverageDate=(new DateTimeImmutable($date,new DateTimeZone('UTC')))->modify('last friday')->format('Y-m-d');
$coverageWeekStart=(new DateTimeImmutable($coverageDate,new DateTimeZone('UTC')))->modify('monday this week')->format('Y-m-d');
$coverageWeekEnd=(new DateTimeImmutable($coverageWeekStart,new DateTimeZone('UTC')))->modify('+7 days')->format('Y-m-d');
$db->query("INSERT INTO tb_estaciones(numlista,nombre,estatus) VALUES(991001,'Synthetic T01',0)");$homePhysical=(int)$db->insert_id;
$db->query("INSERT INTO op_rh_localidades(numlista,localidad,recuperacion_vapores) VALUES(991001,'Synthetic T01','')");$station=(int)$db->insert_id;
$db->query("INSERT INTO tb_estaciones(numlista,nombre,estatus) VALUES(991002,'Synthetic coverage station',0)");$coveragePhysical=(int)$db->insert_id;
$db->query("INSERT INTO op_rh_localidades(numlista,localidad,recuperacion_vapores) VALUES(991002,'Synthetic coverage station','')");$coverageLocality=(int)$db->insert_id;
// Reuse the canonical journey-local physical allowlist so every authorized
// module mapping has a unique active synthetic physical->locality mapping.
foreach ([3,4,5,6,7,8,14] as $servicePhysicalId) {
    $serviceNumlista=90200+$servicePhysicalId;
    $serviceLocalityId=60+$servicePhysicalId;
    $db->query("INSERT INTO tb_estaciones(id,numlista,nombre,estatus) VALUES($servicePhysicalId,$serviceNumlista,'Synthetic service scope station',0)");
    $db->query("INSERT INTO op_rh_localidades(id,numlista,localidad,recuperacion_vapores) VALUES($serviceLocalityId,$serviceNumlista,'Synthetic service scope locality','')");
    $db->query("INSERT INTO op_rh_v2_localidades_zonas_horarias(id_localidad,timezone_iana,valido_desde) VALUES($serviceLocalityId,'UTC','2026-01-01')");
}
$db->query("INSERT INTO op_rh_personal(id,no_colaborador,id_estacion,nombre_completo,estado) VALUES(990001,990001,$station,'Synthetic worker',1)");
$db->query("INSERT INTO op_rh_personal_localidad_version(worker_id,workplace_id,valid_from_utc,recorded_at_utc) VALUES(990001,$station,'2026-01-01 00:00:00','2026-01-01 00:00:00')");
$db->query("INSERT INTO op_rh_v2_localidades_zonas_horarias(id_localidad,timezone_iana,valido_desde) VALUES($station,'America/Mexico_City','2026-01-01')");
// Keep the synthetic journey date within the test policy while it remains old
// enough for the batch responsibility window to close; separate deadline tests
// below use an explicitly expired date outside this seven-day window.
$db->query("INSERT INTO op_rh_v2_attendance_policy_versions(workplace_id,policy_version,effective_from_local_date,timezone_id,retardo_tolerance_minutes,incidence_deadline_days,actor_portal_user_id,source,idempotency_key,early_entry_allowed_minutes,duplicate_punch_window_minutes,exit_priority_window_minutes) VALUES($station,1,'2026-01-01','America/Mexico_City',5,7,1,'TEST','synthetic-t01',10,5,60)");
$db->query("INSERT INTO op_rh_v2_turnos_plantillas(clave,version,nombre,tipo_turno) VALUES('T01',1,'Synthetic T01','REGULAR')");$template=(int)$db->insert_id;
$db->query("INSERT INTO op_rh_v2_turnos_segmentos(id_plantilla,ordinal,tipo_segmento,hora_inicio_local,hora_fin_local,dia_offset_inicio,dia_offset_fin) VALUES($template,1,'WORK','08:00:00','16:00:00',0,0)");
$db->query("INSERT INTO op_rh_v2_turnos_asignaciones(id_personal,id_estacion,id_plantilla,tipo_asignacion,dia_semana,valido_desde,es_activo) VALUES(990001,$station,$template,'HABITUAL','$weekday','$date2',1),(990001,$station,$template,'HABITUAL','$weekday2','$date2',1)");
// Additional employees cover a confirmed rest, a partial day, factual schedule
// deltas, and a local overnight shift through the same persisted schedule path.
$db->query("INSERT INTO op_rh_personal(id,no_colaborador,id_estacion,nombre_completo,estado) VALUES(990003,990003,$station,'Synthetic rest worker',1),(990004,990004,$station,'Synthetic night worker',1),(990005,990005,$station,'Synthetic partial worker',1),(990006,990006,$station,'Synthetic delta worker',1),(990007,990007,$station,'Synthetic authorized absence worker',1),(990008,990008,$station,'Synthetic comodines worker',1),(990009,990009,$station,'Synthetic P01 incomplete coverage worker',1),(990011,990011,$station,'Synthetic P02 open journey worker',1),(990012,990012,$coverageLocality,'Synthetic P04 ambiguous worker',1),(990015,990015,$station,'Synthetic Salinas Montoya Noel Mauricio',1),(990016,990016,$station,'Synthetic Chino Varela Urbano',1),(990017,990017,$station,'Synthetic M11 late open journey worker',1)");
$db->query("INSERT INTO op_rh_personal_localidad_version(worker_id,workplace_id,valid_from_utc,recorded_at_utc) VALUES(990003,$station,'2026-01-01 00:00:00','2026-01-01 00:00:00'),(990004,$station,'2026-01-01 00:00:00','2026-01-01 00:00:00'),(990005,$station,'2026-01-01 00:00:00','2026-01-01 00:00:00'),(990006,$station,'2026-01-01 00:00:00','2026-01-01 00:00:00'),(990007,$station,'2026-01-01 00:00:00','2026-01-01 00:00:00'),(990008,$station,'2026-01-01 00:00:00','2026-01-01 00:00:00'),(990009,$station,'2026-01-01 00:00:00','2026-01-01 00:00:00'),(990015,$station,'2026-01-01 00:00:00','2026-01-01 00:00:00'),(990016,$station,'2026-01-01 00:00:00','2026-01-01 00:00:00'),(990017,$station,'2026-01-01 00:00:00','2026-01-01 00:00:00')");
$db->query("INSERT INTO op_rh_personal_localidad_version(worker_id,workplace_id,valid_from_utc,recorded_at_utc) VALUES(990011,$station,'2026-01-01 00:00:00','2026-01-01 00:00:00'),(990012,$coverageLocality,'2026-01-01 00:00:00','2026-01-01 00:00:00')");
$db->query("INSERT INTO op_rh_v2_turnos_plantillas(clave,version,nombre,tipo_turno) VALUES('T02',1,'Synthetic night 22 to 06','NOCTURNO')");$nightTemplate=(int)$db->insert_id;
$db->query("INSERT INTO op_rh_v2_turnos_segmentos(id_plantilla,ordinal,tipo_segmento,hora_inicio_local,hora_fin_local,dia_offset_inicio,dia_offset_fin) VALUES($nightTemplate,1,'WORK','22:00:00','06:00:00',0,1)");
$db->query("INSERT INTO op_rh_v2_turnos_asignaciones(id_personal,id_estacion,id_plantilla,tipo_asignacion,dia_semana,valido_desde,es_activo) VALUES
    (990003,$station,NULL,'HABITUAL','$weekday2','$date2',1),
    (990016,$station,NULL,'HABITUAL','$weekday','$date',1),
    (990004,$station,$nightTemplate,'HABITUAL','$weekday2','$date2',1),
    (990005,$station,$template,'HABITUAL','$weekday','$date2',1),
    (990006,$station,$template,'HABITUAL','$weekday2','$date2',1),
    (990007,$station,$template,'HABITUAL','$weekday','$date2',1)");
$p02TemplateStart=$p02StartLocal->format('H:i:s');$p02TemplateEnd=$p02EndLocal->format('H:i:s');$p02EndOffset=$p02EndLocal->format('Y-m-d')!==$p02Date?1:0;
$db->query("INSERT INTO op_rh_v2_turnos_plantillas(clave,version,nombre,tipo_turno) VALUES('T04',1,'Synthetic open shift','NOCTURNO')");$p02Template=(int)$db->insert_id;
$db->query("INSERT INTO op_rh_v2_turnos_segmentos(id_plantilla,ordinal,tipo_segmento,hora_inicio_local,hora_fin_local,dia_offset_inicio,dia_offset_fin) VALUES($p02Template,1,'WORK','$p02TemplateStart','$p02TemplateEnd',0,$p02EndOffset)");
$db->query("INSERT INTO op_rh_v2_turnos_asignaciones(id_personal,id_estacion,id_plantilla,tipo_asignacion,dia_semana,valido_desde,es_activo) VALUES(990011,$station,$p02Template,'HABITUAL','$p02Weekday','$p02Date',1),(990017,$station,$p02Template,'HABITUAL','$p02Weekday','$p02Date',1)");
$db->query("INSERT INTO op_rh_v2_turnos_plantillas(clave,version,nombre,tipo_turno) VALUES('T05',1,'Synthetic ambiguous legacy shift','REGULAR')");$p04Template=(int)$db->insert_id;
$db->query("INSERT INTO op_rh_v2_turnos_segmentos(id_plantilla,ordinal,tipo_segmento,hora_inicio_local,hora_fin_local,dia_offset_inicio,dia_offset_fin) VALUES($p04Template,1,'WORK','08:00:00','16:00:00',0,0)");
$db->query("INSERT INTO op_rh_v2_turnos_asignaciones(id_personal,id_estacion,id_plantilla,tipo_asignacion,dia_semana,valido_desde,es_activo) VALUES(990012,$coverageLocality,$p04Template,'HABITUAL','$p04Weekday','$p04Date',1)");
$scope=['worker'=>990001,'station'=>$station,'date'=>$date];
$before=$db->query('SELECT (SELECT COUNT(*) FROM op_rh_v2_jornadas_programadas) shifts,(SELECT COUNT(*) FROM op_rh_v2_pareos_jornada) j1,(SELECT COUNT(*) FROM op_rh_v2_calculos_jornada) j2')->fetch_assoc();

require_once getenv('E2E_API_ROOT').'/modelo/v2/Level2ServerService.php';
$service=new Level2ServerService();
$from="$date2 10:00:00";$to=gmdate('Y-m-d H:i:s',strtotime("$date 22:00:00 UTC")+4*3600);
function evidence(Level2ServerService $service,mysqli $db,int $physical,string $from,string $to,string $suffix,?array $interruptionUtc=null,string $assignmentFromUtc='2026-01-01 00:00:00'): array {
 $uuid='SYNTH_'.$suffix;$generation='GEN_'.$suffix;$q=$db->prepare('INSERT INTO op_rh_v2_dispositivos(uuid_dispositivo,id_estacion,nombre,estado) VALUES(?,?,?,1)');$name='Synthetic T07';$q->bind_param('sis',$uuid,$physical,$name);$q->execute();$device=(int)$q->insert_id;$q->close();
 // This test evaluates a closed historical window. Seed the synthetic registry
 // fact before that window; registrarGeneracion() correctly records real server
 // time and would make this historical fixture unverifiable.
 $registered=gmdate('Y-m-d H:i:s',strtotime($from.' UTC')-1);
 $q=$db->prepare("INSERT INTO op_rh_v2_dispositivo_generaciones(id_dispositivo,device_uuid,device_generation,estado,registrado_at_utc) VALUES(?,?,?,'ACTIVE',?)");
 $q->bind_param('isss',$device,$uuid,$generation,$registered);$q->execute();$q->close();
 if(empty($service->registrarAsignacionEstacion($db,$device,$physical,$assignmentFromUtc)['success']))throw new RuntimeException('T07_DEVICE_FIXTURE_FAILED');
 $policy=$db->query("SELECT max_heartbeat_gap_seconds FROM op_rh_v2_coverage_policies WHERE coverage_policy_ref='POLICY_V1.0_DEFAULT' AND es_activo=1")->fetch_assoc();if(!$policy||(int)$policy['max_heartbeat_gap_seconds']<1)throw new RuntimeException('T07_POLICY_MISSING');
 $step=(int)$policy['max_heartbeat_gap_seconds'];$start=strtotime($from.' UTC');$end=strtotime($to.' UTC');$gapStart=is_array($interruptionUtc)?strtotime((string)($interruptionUtc['from']??'').' UTC'):false;$gapEnd=is_array($interruptionUtc)?strtotime((string)($interruptionUtc['to']??'').' UTC'):false;
 if(is_array($interruptionUtc)&&($gapStart===false||$gapEnd===false||$gapEnd<=$gapStart||$gapStart<$start||$gapEnd>$end))throw new RuntimeException('T07_INVALID_INTERRUPTION_WINDOW');
 $payload=['application_running'=>true,'sdk_initialized'=>true,'sensor_connected'=>true,'capture_thread_alive'=>true,'queue_writable'=>true];$seq=1;$sampleCount=0;
 for($t=$start;$t<=$end;$t+=$step){if($gapStart!==false&&$t>=$gapStart&&$t<=$gapEnd){$seq++;continue;}$time=gmdate('Y-m-d H:i:s',$t);$r=$service->registrarTelemetria($db,$device,$generation,$seq++,$time,100,'CONNECTED','SYNCED',$payload,$time);if(empty($r['success']))throw new RuntimeException('T07_TELEMETRY_FAILED '.json_encode($r));$sampleCount++;}
 if(($end-$start)%$step!==0){$time=gmdate('Y-m-d H:i:s',$end);$r=$service->registrarTelemetria($db,$device,$generation,$seq++,$time,100,'CONNECTED','SYNCED',$payload,$time);if(empty($r['success']))throw new RuntimeException('T07_TELEMETRY_FAILED');$sampleCount++;}
 return ['device'=>$device,'generation'=>$generation,'samples'=>$sampleCount,'sequences'=>$seq-1,'max_gap'=>$step,'interruption'=>$interruptionUtc];
}

require_once getenv('E2E_API_ROOT').'/modelo/v2/PunchEventIntegrityService.php';
$physical=(int)$db->query("SELECT id FROM tb_estaciones WHERE numlista=991001")->fetch_assoc()['id'];$fixture=evidence($service,$db,$physical,$from,$to,'BATCH');$device=$fixture['device'];$uuid='SYNTH_BATCH';$gen='GEN_BATCH';$key='T09-CREDENTIAL';$secret=bin2hex(random_bytes(24));$hash=password_hash($secret,PASSWORD_BCRYPT);$now=gmdate('Y-m-d H:i:s');
$q=$db->prepare("INSERT INTO op_rh_v2_dispositivo_credenciales(id_dispositivo,credential_key,secret_hash,valido_desde,valido_hasta,estado,creado_at) VALUES(?,?,?,'2020-01-01',NULL,'ACTIVE',?)");$q->bind_param('isss',$device,$key,$hash,$now);$q->execute();
$db->query("UPDATE op_rh_v2_dispositivos SET timezone='UTC' WHERE id=$device");$db->query("INSERT INTO op_rh_v2_dispositivo_identidad_personal(id_dispositivo,referencia_externa_personal,id_personal,valido_desde,valido_hasta,es_activo) VALUES($device,'synthetic-worker-1',990001,'2020-01-01',NULL,1),($device,'synthetic-worker-4',990004,'2020-01-01',NULL,1),($device,'synthetic-worker-5',990005,'2020-01-01',NULL,1),($device,'synthetic-worker-6',990006,'2020-01-01',NULL,1)");
$url=getenv('T09_TEST_URL');if($url!=='http://127.0.0.1:18091/api/v2/punch-events')throw new RuntimeException('HTTP_SCOPE_DENIED');
function ingestT09ForDate(int $seq,string $targetDate,string $targetUuid,string $targetKey,string $targetSecret,string $targetGeneration,string $eventPrefix,bool $entry,string $workerReference='synthetic-worker-1',?string $utcTimestamp=null,string $sourceTimezone='UTC'): void {global $url; $body=['event_uuid'=>$eventPrefix.'-'.$seq,'external_worker_reference'=>$workerReference,'source_timestamp'=>$utcTimestamp??("$targetDate".($entry ? 'T14:00:00Z' : 'T22:00:00Z')),'source_timezone'=>$sourceTimezone,'capture_method'=>'BIOMETRIC','device_generation'=>$targetGeneration,'device_sequence'=>$seq,'metadata'=>['fixture'=>'synthetic']];$ctx=stream_context_create(['http'=>['method'=>'POST','header'=>"Content-Type: application/json\r\nX-Device-Id: $targetUuid\r\nX-Credential-Key: $targetKey\r\nAuthorization: Bearer $targetSecret\r\n",'content'=>json_encode($body),'ignore_errors'=>true,'timeout'=>10]]);$out=file_get_contents($url,false,$ctx);$code=0;foreach(($http_response_header??[]) as $h)if(preg_match('~^HTTP/\\S+ (\\d+)~',$h,$m))$code=(int)$m[1];$r=json_decode((string)$out,true);if($code!==201||($r['status']??'')!=='ACCEPTED')throw new RuntimeException('HTTP_FAILED '.json_encode(['seq'=>$seq,'code'=>$code,'body'=>$r]));echo 'INGEST '.json_encode(['date'=>$targetDate,'seq'=>$seq,'http'=>$code]).PHP_EOL;}
function cycleT09() {global $db,$root,$station,$date;$cp=new JourneyBatchCheckpoint($root,hash('sha256','t09b'));ob_start();$rc=journeyBatchRunCycle($db,['service_id'=>'journey-local'],[$station],$date,true,false,$cp);$result=json_decode(ob_get_clean(),true,512,JSON_THROW_ON_ERROR);if($rc!==0)throw new RuntimeException('BATCH_FAILED '.json_encode($result));return $result;}
putenv('CHECADOR_J1_V11_PERSISTENCE_ENABLED=1');
putenv('CHECADOR_JOURNEY_CLI_EXECUTION_ENABLED=1');
// One device generation remains continuously responsible across both dates;
// this lets the API verify complete Level 2 telemetry for each work window.
$db->query("UPDATE op_rh_v2_dispositivos SET timezone='UTC' WHERE id=$device");
ingestT09ForDate(1,$date2,$uuid,$key,$secret,$gen,'T09-WEEKLY-DAY2',true);
$deltaEntryLocal=new DateTimeImmutable($date2.' 08:10:00',new DateTimeZone('America/Mexico_City'));
$deltaExitLocal=new DateTimeImmutable($date2.' 15:45:00',new DateTimeZone('America/Mexico_City'));
ingestT09ForDate(2,$date2,$uuid,$key,$secret,$gen,'T09-WEEKLY-DELTA',true,'synthetic-worker-6',$deltaEntryLocal->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s\\Z'));
ingestT09ForDate(3,$date2,$uuid,$key,$secret,$gen,'T09-WEEKLY-DELTA',false,'synthetic-worker-6',$deltaExitLocal->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s\\Z'));
ingestT09ForDate(4,$date2,$uuid,$key,$secret,$gen,'T09-WEEKLY-DAY2',false);
$nightEntryLocal=new DateTimeImmutable($date2.' 22:00:00',new DateTimeZone('America/Mexico_City'));
$nightExitLocal=(new DateTimeImmutable($date2.' 22:00:00',new DateTimeZone('America/Mexico_City')))->modify('+8 hours');
ingestT09ForDate(5,$date2,$uuid,$key,$secret,$gen,'T09-WEEKLY-NIGHT',true,'synthetic-worker-4',$nightEntryLocal->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s\\Z'));
ingestT09ForDate(6,$date2,$uuid,$key,$secret,$gen,'T09-WEEKLY-NIGHT',false,'synthetic-worker-4',$nightExitLocal->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s\\Z'));
ingestT09ForDate(7,$date,$uuid,$key,$secret,$gen,'T09-B',true);
ingestT09ForDate(8,$date,$uuid,$key,$secret,$gen,'T09-WEEKLY-PARTIAL',true,'synthetic-worker-5',"$date".'T14:10:00Z');
ingestT09ForDate(9,$date,$uuid,$key,$secret,$gen,'T09-B',false);
// Exercise the real CLI entry point with its ordinary development identity;
// never substitute a production schema or bypass the API's own scope checks.
$configPath=$root.'/journey-test-config.json';
file_put_contents($configPath,json_encode(['environment'=>'development','service_id'=>'journey-local','system_uid'=>posix_geteuid(),'stations'=>[$station,$coverageLocality],'execution_enabled'=>true],JSON_THROW_ON_ERROR));
chmod($configPath,0600);
$command=[PHP_BINARY,'-d','mysqli.default_socket='.$socket,getenv('E2E_API_ROOT').'/scripts/journey_processor.php','--execute','--config='.$configPath,'--station='.$station,'--worker=990001','--date='.$date];
$proc=proc_open($command,[1=>['pipe','w'],2=>['pipe','w']],$pipes,getenv('E2E_API_ROOT'));
if (!is_resource($proc)) throw new RuntimeException('CLI_PROCESS_START_FAILED');
$cliOut=stream_get_contents($pipes[1]); fclose($pipes[1]);
$cliErr=stream_get_contents($pipes[2]); fclose($pipes[2]);
$cliCode=proc_close($proc);
echo 'CLI_ENTRYPOINT '.json_encode(['exit'=>$cliCode,'stdout'=>trim($cliOut),'stderr'=>trim($cliErr)]).PHP_EOL;
if ($cliCode!==0 || (json_decode($cliOut,true)['status']??null)!=='EXECUTED') throw new RuntimeException('CLI_EXECUTION_FAILED');
$command2=$command;foreach($command2 as &$argument)if($argument==='--date='.$date)$argument='--date='.$date2;unset($argument);
$proc=proc_open($command2,[1=>['pipe','w'],2=>['pipe','w']],$pipes,getenv('E2E_API_ROOT'));
if (!is_resource($proc)) throw new RuntimeException('SECOND_CLI_PROCESS_START_FAILED');
$cliOut2=stream_get_contents($pipes[1]);fclose($pipes[1]);$cliErr2=stream_get_contents($pipes[2]);fclose($pipes[2]);$cliCode2=proc_close($proc);
echo 'SECOND_CLI_ENTRYPOINT '.json_encode(['date'=>$date2,'exit'=>$cliCode2,'stdout'=>trim($cliOut2),'stderr'=>trim($cliErr2)]).PHP_EOL;
if($cliCode2!==0||(json_decode($cliOut2,true)['status']??null)!=='EXECUTED')throw new RuntimeException('SECOND_CLI_EXECUTION_FAILED');
$runCliFor=static function(int $workerId,string $workDate,?int $targetStation=null)use($command,$date,$station):array {
    $targetStation??=$station;
    $args=$command;
    foreach($args as &$argument){if($argument==='--date='.$date)$argument='--date='.$workDate;if($argument==='--worker=990001')$argument='--worker='.$workerId;if($argument==='--station='.$station)$argument='--station='.$targetStation;}
    unset($argument);
    $proc=proc_open($args,[1=>['pipe','w'],2=>['pipe','w']],$pipes,getenv('E2E_API_ROOT'));
    if(!is_resource($proc))throw new RuntimeException('SCENARIO_CLI_START_FAILED');
    $stdout=stream_get_contents($pipes[1]);fclose($pipes[1]);$stderr=stream_get_contents($pipes[2]);fclose($pipes[2]);$exit=proc_close($proc);
    $payload=json_decode($stdout,true);
    echo 'SCENARIO_CLI '.json_encode(['worker'=>$workerId,'date'=>$workDate,'exit'=>$exit,'status'=>$payload['status']??null,'p2'=>$payload['p2_status']??null,'level2'=>$payload['level2']??null]).PHP_EOL;
    if($exit!==0||($payload['status']??null)!=='EXECUTED')throw new RuntimeException('SCENARIO_CLI_FAILED '.json_encode(['worker'=>$workerId,'date'=>$workDate,'stderr'=>trim($stderr),'response'=>trim($stdout)]));
    return $payload;
};
$deltaCli=$runCliFor(990006,$date2);
$nightCli=$runCliFor(990004,$date2);
$partialCli=$runCliFor(990005,$date);
$absenceCli=$runCliFor(990007,$date);
$absenceDateSql=$db->real_escape_string($date);
$absenceMembershipCount=(int)$db->query("SELECT COUNT(*) n FROM op_rh_personal_localidad_version m
    WHERE m.worker_id=990007 AND m.workplace_id=$station AND m.valid_from_utc<='$absenceDateSql 00:00:00'
      AND (m.valid_to_utc IS NULL OR m.valid_to_utc>'$absenceDateSql 00:00:00') AND m.recorded_at_utc<=UTC_TIMESTAMP(6)
      AND NOT EXISTS (SELECT 1 FROM op_rh_personal_localidad_version successor WHERE successor.supersedes_id=m.id)")->fetch_assoc()['n'];
$absenceProfile=$db->query("SELECT id_estacion,estado FROM op_rh_personal WHERE id=990007")->fetch_assoc();
if($absenceMembershipCount!==1||!$absenceProfile||(int)$absenceProfile['id_estacion']!==$station||(int)$absenceProfile['estado']!==1)
    throw new RuntimeException('P3G_D_SYNTHETIC_MEMBERSHIP_INVALID '.json_encode(['membership_count'=>$absenceMembershipCount,'profile'=>$absenceProfile]));
echo 'P3G_D_MEMBERSHIP_DATA_VALID '.json_encode(['worker'=>990007,'workplace'=>$station,'effective_date'=>$date,'history_rows'=>$absenceMembershipCount]).PHP_EOL;
if ($service->calcularAcceptedThrough($db,$device,$gen)!==9) throw new RuntimeException('WATERMARK_NOT_COMPLETE');

$eval=$db->query("SELECT window_level2_status FROM op_rh_v2_level2_window_evaluations ORDER BY id DESC LIMIT 1")->fetch_assoc();
$dateSql=$db->real_escape_string($date);$worked=$db->query("SELECT p.estado_pareo,c.estado_calculo,c.segundos_trabajados_totales,MAX(CASE WHEN a.rol_marcacion='ENTRY' THEN m.ocurrido_at_utc END) entry_utc,MAX(CASE WHEN a.rol_marcacion='EXIT' THEN m.ocurrido_at_utc END) exit_utc FROM op_rh_v2_pareos_jornada p JOIN op_rh_v2_calculos_jornada c ON c.id_pareo_jornada=p.id JOIN op_rh_v2_pareos_marcaciones_asociadas a ON a.id_pareo_jornada=p.id JOIN op_rh_v2_marcaciones_crudas m ON m.id=a.id_marcacion_cruda WHERE p.id_jornada_programada=(SELECT id FROM op_rh_v2_jornadas_programadas WHERE id_personal=990001 AND fecha_jornada_local='$dateSql' ORDER BY id DESC LIMIT 1) GROUP BY p.id,c.id ORDER BY c.id DESC LIMIT 1")->fetch_assoc();
echo 'READBACK '.json_encode(['level2'=>$eval,'worked'=>$worked,'samples'=>$fixture['samples']]).PHP_EOL;
if (($eval['window_level2_status']??null)!=='VERIFIED' || ($worked['estado_pareo']??null)!=='EXACT_PAIR' || ($worked['estado_calculo']??null)!=='CALCULATED' || (int)($worked['segundos_trabajados_totales']??-1)!==28800 || ($worked['entry_utc']??'')!=="$date 14:00:00" || ($worked['exit_utc']??'')!=="$date 22:00:00") throw new RuntimeException('EIGHT_HOUR_READBACK_FAILED');
echo "EIGHT_HOUR_API_SQL_PASS\n";
$day2Sql=$db->real_escape_string($date2);$day2Worked=$db->query("SELECT p.estado_pareo,c.estado_calculo,c.segundos_trabajados_totales,MAX(CASE WHEN a.rol_marcacion='ENTRY' THEN m.ocurrido_at_utc END) entry_utc,MAX(CASE WHEN a.rol_marcacion='EXIT' THEN m.ocurrido_at_utc END) exit_utc FROM op_rh_v2_pareos_jornada p JOIN op_rh_v2_calculos_jornada c ON c.id_pareo_jornada=p.id JOIN op_rh_v2_pareos_marcaciones_asociadas a ON a.id_pareo_jornada=p.id JOIN op_rh_v2_marcaciones_crudas m ON m.id=a.id_marcacion_cruda WHERE p.id_jornada_programada=(SELECT id FROM op_rh_v2_jornadas_programadas WHERE id_personal=990001 AND fecha_jornada_local='$day2Sql' ORDER BY id DESC LIMIT 1) GROUP BY p.id,c.id ORDER BY c.id DESC LIMIT 1")->fetch_assoc();
if(($day2Worked['estado_pareo']??'')!=='EXACT_PAIR'||($day2Worked['estado_calculo']??'')!=='CALCULATED'||(int)($day2Worked['segundos_trabajados_totales']??-1)!==28800||($day2Worked['entry_utc']??'')!=="$date2 14:00:00"||($day2Worked['exit_utc']??'')!=="$date2 22:00:00")throw new RuntimeException('SECOND_DAY_PERSISTED_READBACK_FAILED');
echo 'SECOND_DAY_API_SQL_PASS '.json_encode(['date'=>$date2,'p1'=>$day2Worked['estado_pareo'],'p2'=>$day2Worked['estado_calculo'],'seconds'=>(int)$day2Worked['segundos_trabajados_totales']]).PHP_EOL;
$readPersistedJourney=static function(int $workerId,string $workDate)use($db,$station):?array {
    $safeDate=$db->real_escape_string($workDate);
    return $db->query("SELECT p.id AS pairing_id,p.estado_pareo,c.id AS calculation_id,c.estado_calculo,c.segundos_trabajados_totales,
        MAX(CASE WHEN a.rol_marcacion='ENTRY' THEN m.ocurrido_at_utc END) AS entry_utc,
        MAX(CASE WHEN a.rol_marcacion='EXIT' THEN m.ocurrido_at_utc END) AS exit_utc
        FROM op_rh_v2_jornadas_programadas j JOIN op_rh_v2_pareos_jornada p ON p.id_jornada_programada=j.id
        JOIN op_rh_v2_calculos_jornada c ON c.id_pareo_jornada=p.id
        LEFT JOIN op_rh_v2_pareos_marcaciones_asociadas a ON a.id_pareo_jornada=p.id
        LEFT JOIN op_rh_v2_marcaciones_crudas m ON m.id=a.id_marcacion_cruda
        WHERE j.id_personal=$workerId AND j.id_estacion=$station AND j.fecha_jornada_local='$safeDate'
        GROUP BY p.id,c.id ORDER BY c.revision_numero DESC,c.id DESC LIMIT 1")->fetch_assoc()?:null;
};
$deltaJourney=$readPersistedJourney(990006,$date2);$nightJourney=$readPersistedJourney(990004,$date2);$partialJourney=$readPersistedJourney(990005,$date);$absenceJourney=$readPersistedJourney(990007,$date);
if(($deltaJourney['estado_pareo']??'')!=='EXACT_PAIR'||($deltaJourney['estado_calculo']??'')!=='CALCULATED'||(int)($deltaJourney['segundos_trabajados_totales']??-1)!==27300)throw new RuntimeException('DELTA_JOURNEY_READBACK_FAILED');
$deltaRows=$db->query('SELECT delta_llegada_segundos,delta_salida_segundos FROM op_rh_v2_calculos_segmentos WHERE id_calculo_jornada='.(int)$deltaJourney['calculation_id'].' ORDER BY ordinal_segmento')->fetch_all(MYSQLI_ASSOC);
if((int)($deltaRows[0]['delta_llegada_segundos']??PHP_INT_MIN)!==600||(int)($deltaRows[0]['delta_salida_segundos']??PHP_INT_MIN)!==-900)throw new RuntimeException('PERSISTED_TIME_DELTAS_FAILED');
if(($nightJourney['estado_pareo']??'')!=='EXACT_PAIR'||($nightJourney['estado_calculo']??'')!=='CALCULATED'||(int)($nightJourney['segundos_trabajados_totales']??-1)!==28800)throw new RuntimeException('NIGHT_JOURNEY_READBACK_FAILED');
$nightEntryUtc=$nightEntryLocal->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');$nightExitUtc=$nightExitLocal->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
if(($nightJourney['entry_utc']??'')!==$nightEntryUtc||($nightJourney['exit_utc']??'')!==$nightExitUtc)throw new RuntimeException('NIGHT_SHIFT_UTC_READBACK_FAILED');
if(($partialJourney['estado_pareo']??'')!=='PARTIAL_MISSING_OUT'||($partialJourney['estado_calculo']??'')!=='PARTIAL_DATA'||$partialJourney['segundos_trabajados_totales']!==null)throw new RuntimeException('PROVISIONAL_NULL_DURATION_NOT_PRESERVED');
if(($absenceJourney['estado_pareo']??'')!=='UNMATCHED_NO_PUNCHES'||($absenceJourney['estado_calculo']??'')!=='UNMATCHED_NO_PUNCHES'||$absenceJourney['segundos_trabajados_totales']!==null)throw new RuntimeException('ABSENCE_INPUT_NOT_CANONICAL');
echo 'WEEKLY_CANONICAL_STATES_PASS '.json_encode(['rest'=>'persisted explicit DAY_OFF schedule','provisional'=>$partialJourney['estado_pareo'].'/'.$partialJourney['estado_calculo'],'night_seconds'=>(int)$nightJourney['segundos_trabajados_totales'],'entry_delta_seconds'=>(int)$deltaRows[0]['delta_llegada_segundos'],'exit_delta_seconds'=>(int)$deltaRows[0]['delta_salida_segundos']]).PHP_EOL;
require getenv('E2E_API_ROOT').'/tests/v2_m11_lateness_e2e_assertions.php';
require_once getenv('E2E_PORTAL_ROOT').'/vendor/autoload.php';
$identity=$db->query('SELECT DATABASE() AS schema_name, @@hostname AS server_hostname, @@port AS server_port, CURRENT_USER() AS principal')->fetch_object();
$method=new ReflectionMethod(\App\Services\ChecadorDailyAttendanceSqlReadService::class,'approvedRuntimeProfile');
$approved=$method->invoke(null,'local',['driver'=>'mysql','database'=>'checador_batch_isolated_v1','host'=>'localhost','port'=>3306],$identity);
if ($approved !== null) throw new RuntimeException('UNEXPECTED_M01_CONNECTION_ACCEPTANCE');
echo 'PORTAL3_INSTITUTIONAL_PROFILE_REJECTS_FIXTURE '.json_encode(['schema'=>$identity->schema_name,'server_port'=>(int)$identity->server_port,'reason'=>'outside approved Fedora/preproduction profiles']).PHP_EOL;

$row=$db->query('SELECT DATABASE() AS db, @@socket AS socket, @@datadir AS datadir, @@port AS port, @@skip_networking AS skip_networking, @@pid_file AS pid_file, CURRENT_USER() AS principal')->fetch_assoc();
if (!\App\Services\ChecadorE2EIsolation::verify($row,$socket)) throw new RuntimeException('E2E_IDENTITY_REJECTED');
$bad=$row; $bad['db']='bd_admongas';
if (\App\Services\ChecadorE2EIsolation::verify($bad,$socket)) throw new RuntimeException('OPERATIONAL_SCHEMA_ACCEPTED');
$bad=$row; $bad['skip_networking']=0;
if (\App\Services\ChecadorE2EIsolation::verify($bad,$socket)) throw new RuntimeException('NETWORK_ENABLED_ACCEPTED');
echo "E2E_IDENTITY_AND_NEGATIVE_CASES_PASS\n";
$capsule=new \Illuminate\Database\Capsule\Manager();
$capsule->addConnection(['driver'=>'mysql','host'=>'localhost','database'=>'checador_batch_isolated_v1','username'=>'root','password'=>'','unix_socket'=>$socket,'charset'=>'utf8mb4','collation'=>'utf8mb4_unicode_ci','prefix'=>'']);
$capsule->setAsGlobal(); $capsule->bootEloquent();
$rawReader=new \App\Services\ChecadorRawPunchReadService();
$rawReadConnection=new ReflectionMethod($rawReader,'authorizedReadConnection');
$rawConnection=$rawReadConnection->invoke($rawReader);
if($rawConnection->getDatabaseName()!=='checador_batch_isolated_v1')throw new RuntimeException('RAW_REPORT_WRONG_E2E_DATABASE');
putenv('CHECADOR_E2E_ISOLATED=0');
try{$rawReadConnection->invoke($rawReader);throw new RuntimeException('RAW_REPORT_E2E_PROFILE_ENABLED_BY_DEFAULT');}
catch(\RuntimeException $e){if($e->getMessage()!=='Raw read E2E target is not the explicitly authorized isolated profile.')throw $e;}
putenv('CHECADOR_E2E_ISOLATED=1');
putenv('JOURNEY_BATCH_TEST_SOCKET=/tmp/invalid-checador-report.sock');
try{$rawReadConnection->invoke($rawReader);throw new RuntimeException('RAW_REPORT_INVALID_SOCKET_ACCEPTED');}
catch(\RuntimeException $e){if($e->getMessage()!=='Raw read E2E target is not the explicitly authorized isolated profile.')throw $e;}
putenv('JOURNEY_BATCH_TEST_SOCKET='.$socket);
echo "RAW_REPORT_E2E_CONNECTION_DEFAULT_OFF_AND_INVALID_SOCKET_REJECTED_PASS\n";
$reader=new \App\Services\ChecadorDailyAttendanceSqlReadService();
$readConnection=new ReflectionMethod($reader,'readConnection');
$actual=$readConnection->invoke($reader);
if ($actual->getDatabaseName()!=='checador_batch_isolated_v1') throw new RuntimeException('M01_WRONG_DATABASE');
echo "M01_REAL_READ_CONNECTION_PASS\n";

putenv('CHECADOR_E2E_ISOLATED=0');
try { $readConnection->invoke($reader); throw new RuntimeException('M01_PROFILE_ENABLED_BY_DEFAULT'); }
catch (RuntimeException $e) { if ($e->getMessage() !== 'M01 SQL connection identity is outside the approved Fedora/preproduction targets.') throw $e; }
$proc=proc_open($command,[1=>['pipe','w'],2=>['pipe','w']],$pipes,getenv('E2E_API_ROOT'));
if (!is_resource($proc)) throw new RuntimeException('NEGATIVE_CLI_START_FAILED');
stream_get_contents($pipes[1]); fclose($pipes[1]); $error=trim(stream_get_contents($pipes[2])); fclose($pipes[2]);
if (proc_close($proc)!==2 || $error!=='DATABASE_SCOPE_DENIED') throw new RuntimeException('CLI_PROFILE_ENABLED_BY_DEFAULT');
putenv('CHECADOR_E2E_ISOLATED=1');
echo "DEFAULT_DISABLED_M01_AND_CLI_PASS\n";
$format=new ReflectionMethod(\App\Services\ChecadorDailyAttendanceSqlReadService::class,'formatLocalTime');
$entry=$format->invoke(null,$worked['entry_utc'],'America/Mexico_City');
$exit=$format->invoke(null,$worked['exit_utc'],'America/Mexico_City');
if (($entry['time']??'')!=='08:00' || ($exit['time']??'')!=='16:00') throw new RuntimeException('LOCAL_TIME_CONVERSION_FAILED');
echo "PORTAL_LOCAL_TIME_FORMAT_PASS 08:00 16:00 America/Mexico_City\n";
// Synthetic institutional catalog and grants, created only after guard attestation.
foreach ([
 'CREATE TABLE tb_puestos (id INT PRIMARY KEY,tipo_puesto VARCHAR(80),estatus INT NOT NULL DEFAULT 0)',
 'CREATE TABLE modulos_sub_dpto_operativo (id INT PRIMARY KEY,id_modulo INT,nombre VARCHAR(100),clave VARCHAR(100),ruta VARCHAR(255),icono VARCHAR(100),activo INT)',
 'CREATE TABLE modulos_sub_puestos_do (id INT AUTO_INCREMENT PRIMARY KEY,id_sub_modulo INT,id_puesto INT)',
 'CREATE TABLE modulos_sub_usuarios_do (id INT AUTO_INCREMENT PRIMARY KEY,id_sub_modulo INT,id_usuario INT)',
 'CREATE TABLE sgm_control_documental (id INT PRIMARY KEY,id_documento INT,id_estacion INT,fecha DATE,archivo VARCHAR(255))',
 'CREATE TABLE sgm_documentos (id INT PRIMARY KEY,nombre VARCHAR(255))',
 "ALTER TABLE modulos_dpto_operativo ADD COLUMN ruta VARCHAR(255) NULL, ADD COLUMN icono VARCHAR(100) NULL",
 "ALTER TABLE tb_modulos_config ADD COLUMN placeholder VARCHAR(100) NULL",
 "INSERT INTO tb_puestos VALUES(6,'Encargado sintético',0)",
 "INSERT INTO tb_usuarios(id,usuario,id_gas,id_puesto,estatus) VALUES(990001,'synthetic-e2e',$homePhysical,6,0),(990010,'synthetic-comodines-e2e',$coveragePhysical,6,0)",
 "INSERT INTO modulos_dpto_operativo(id,nombre,clave,activo,ruta) VALUES(1,'Recursos Humanos','recursos-humanos',1,'/departamento-operativo/recursos-humanos')",
 "INSERT INTO modulos_puestos_do(id_modulo,id_puesto,leer,editar,descargar) VALUES(1,6,1,1,1)",
 "INSERT INTO modulos_sub_dpto_operativo VALUES(1,1,'Checador','checador','/departamento-operativo/recursos-humanos/checador','ti ti-clock',1)",
 "INSERT INTO modulos_sub_puestos_do(id_sub_modulo,id_puesto) VALUES(1,6)",
 "INSERT INTO modulos_dpto_operativo(id,nombre,clave,activo,ruta) VALUES(10,'Biométricos sintético','biometricos',1,'/biometricos')",
 "INSERT INTO modulos_puestos_do(id_modulo,id_puesto,leer,editar,descargar) VALUES(10,6,1,1,0)",
 "INSERT INTO tb_modulos_config(modulo_key,tipo,estaciones_soportadas,tipo_departamento,allow_all,activo) VALUES('checador','stations_only','".$db->real_escape_string(json_encode([$homePhysical,$coveragePhysical],JSON_THROW_ON_ERROR))."','puestos',0,1)",
 "INSERT INTO op_rh_v2_permission_grants(permission_key,principal_type,principal_id,active,granted,reason,source_task) VALUES('checador.jornadas.leer','POSITION',6,1,1,'synthetic','e2e')"
] as $sql) $db->query($sql);
function portalHttp(string $path,string $method='GET',?string $body=null,array $headers=[],bool $followRedirect=true): array {
    $h=['Connection: close']; foreach($headers as $header)$h[]=$header;
    $ctx=stream_context_create(['http'=>['method'=>$method,'header'=>implode("\r\n",$h),'content'=>$body??'','ignore_errors'=>true,'timeout'=>20,
        'follow_location'=>$followRedirect?1:0,'max_redirects'=>$followRedirect?5:0]]);
    $data=file_get_contents(getenv('E2E_PORTAL_URL').$path,false,$ctx);$code=0;
    foreach(($http_response_header??[]) as $line) if(preg_match('~^HTTP/\S+ (\d+)~',$line,$m))$code=(int)$m[1];
    return [$code,(string)$data,$http_response_header??[]];
}
[$code,$login,$headers]=portalHttp('/__fixture/login');
if($code!==200) throw new RuntimeException('PORTAL_LOGIN_HTTP_FAILED '.json_encode([$code,$login]));
$cookies=[];foreach($headers as $h) if(preg_match('/^Set-Cookie:\s*([^;]+)/i',$h,$m))$cookies[]=$m[1]; $cookie=implode('; ',$cookies);
$csrf=json_decode($login,true)['csrf']??'';if($cookie===''||$csrf==='')throw new RuntimeException('PORTAL_SESSION_MISSING');
$base='/departamento-operativo/recursos-humanos/checador';
[$code,$daily]=portalHttp($base.'/asistencia','POST',json_encode(['date'=>$date,'worker_id'=>990001]),['Cookie: '.$cookie,'Content-Type: application/json','X-Requested-With: XMLHttpRequest','X-CSRF-TOKEN: '.$csrf]);
echo 'PORTAL_DAILY_HTTP '.json_encode(['code'=>$code,'body'=>substr($daily,0,1000)]).PHP_EOL;
if($code!==200)throw new RuntimeException('PORTAL_DAILY_FAILED');
$monday=gmdate('Y-m-d',strtotime($date.' UTC')-(((int)gmdate('N',strtotime($date.' UTC'))-1)*86400));
[$code,$weekly]=portalHttp($base.'/asistencia-semanal?'.http_build_query(['workplace_id'=>$station,'week_start'=>$monday]),'GET',null,['Cookie: '.$cookie]);
echo 'PORTAL_WEEKLY_HTTP '.json_encode(['code'=>$code,'body'=>substr($weekly,0,1000)]).PHP_EOL;
if($code!==200)throw new RuntimeException('PORTAL_WEEKLY_FAILED');
$debugActor=\App\Models\Usuario::query()->whereKey(990001)->first();
$debugRead=(new \App\Services\ChecadorWeeklyScheduleSqlReadService(static fn($user,int $id):bool=>true))->readWeek($debugActor,$station,$monday,array_map(static fn(int $id):array=>['worker_id'=>$id],[990001,990003,990004,990005,990006]));
if(($debugRead['ok']??false)===true){$debugMatrix=\App\Services\ChecadorWeeklyScheduleService::matrix(array_map(static fn(int $id):array=>['worker_id'=>$id],[990001,990003,990004,990005,990006]),$debugRead['data']['assignments_by_worker'],$debugRead['data']['templates_by_id'],$monday);$debugCells=[];foreach($debugMatrix['workers'] as $debugWorker)$debugCells[(int)$debugWorker['worker_id']]=$debugWorker['cells'][$date2]??null;echo 'WEEKLY_SCHEDULE_SQL_DIAGNOSTIC '.json_encode(['ok'=>true,'rest'=>$debugCells[990003]??null,'night'=>$debugCells[990004]??null,'assignments'=>count($debugRead['data']['assignments_by_worker'][990003]??[])]).PHP_EOL;}else echo 'WEEKLY_SCHEDULE_SQL_DIAGNOSTIC '.json_encode(['ok'=>false,'error'=>$debugRead['error']??null]).PHP_EOL;
$dailyHtml=json_decode($daily,true)['html']??'';
if ((json_decode($daily,true)['success']??false)!==true
    || !str_contains($dailyHtml,'Synthetic worker') || !str_contains($dailyHtml,'Synthetic T01')
    || !str_contains($dailyHtml,$date.' 08:00:00') || !str_contains($dailyHtml,$date.' 16:00:00')
    || !str_contains($dailyHtml,'Tiempo trabajado: 8 h 00 min') || !str_contains($dailyHtml,'Entrada y salida registradas'))
    throw new RuntimeException('DAILY_PERSISTED_JOURNEY_NOT_DISPLAYED');
[$nightDailyCode,$nightDailyBody]=portalHttp($base.'/asistencia','POST',json_encode(['date'=>$date2,'worker_id'=>990004]),['Cookie: '.$cookie,'Content-Type: application/json','X-Requested-With: XMLHttpRequest','X-CSRF-TOKEN: '.$csrf]);
$nightDailyHtml=json_decode($nightDailyBody,true)['html']??'';$nightNextDate=(new DateTimeImmutable($date2,new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d');
if($nightDailyCode!==200||!str_contains($nightDailyHtml,$date2.' 22:00:00')||!str_contains($nightDailyHtml,$nightNextDate.' 06:00:00')||!str_contains($nightDailyHtml,'Tiempo trabajado: 8 h 00 min'))throw new RuntimeException('NIGHT_SHIFT_DAILY_LOCAL_DISPLAY_FAILED');
[$p03Http,$p03Body]=portalHttp($base.'/asistencia','POST',json_encode(['date'=>$date,'worker_id'=>990005]),['Cookie: '.$cookie,'Content-Type: application/json','X-Requested-With: XMLHttpRequest','X-CSRF-TOKEN: '.$csrf]);
$p03Html=json_decode($p03Body,true)['html']??'';$p03Match=[];
preg_match('~<tr data-worker-id="990005">(.*?)</tr>~su',$p03Html,$p03Match);
$p03Row=$p03Match[1]??'';
$p03Persisted=$db->query("SELECT p.estado_pareo,s.id_marcacion_entrada,s.id_marcacion_salida,c.estado_calculo FROM op_rh_v2_jornadas_programadas j JOIN op_rh_v2_pareos_jornada p ON p.id_jornada_programada=j.id AND p.revision_numero=(SELECT MAX(p2.revision_numero) FROM op_rh_v2_pareos_jornada p2 WHERE p2.id_jornada_programada=j.id) JOIN op_rh_v2_pareos_segmentos s ON s.id_pareo_jornada=p.id JOIN op_rh_v2_calculos_jornada c ON c.id_pareo_jornada=p.id AND c.revision_numero=(SELECT MAX(c2.revision_numero) FROM op_rh_v2_calculos_jornada c2 WHERE c2.id_pareo_jornada=p.id) WHERE j.id_personal=990005 AND j.id_estacion=$station AND j.fecha_jornada_local='$date'")->fetch_assoc();
if($p03Http!==200||!$p03Persisted||$p03Persisted['estado_pareo']!=='PARTIAL_MISSING_OUT'||$p03Persisted['id_marcacion_entrada']===null
    ||$p03Persisted['id_marcacion_salida']!==null||!str_contains($p03Row,'Pendiente de revisión')
    ||!str_contains($p03Row,'08:10')||str_contains($p03Row,'Falta'))
    throw new RuntimeException('P03_CLOSED_JOURNEY_FAILED '.json_encode(['http'=>$p03Http,'sql'=>$p03Persisted,'row'=>strip_tags($p03Row)]));
echo 'P03_CLOSED_JOURNEY_PASS '.json_encode(['http'=>$p03Http,'sql'=>$p03Persisted]).PHP_EOL;
$lateDailyCode=null;
[$lateDailyCode,$lateDailyBody]=portalHttp($base.'/asistencia','POST',json_encode(['date'=>$date2,'worker_id'=>990006]),['Cookie: '.$cookie,'Content-Type: application/json','X-Requested-With: XMLHttpRequest','X-CSRF-TOKEN: '.$csrf]);
$lateDailyHtml=json_decode($lateDailyBody,true)['html']??'';
if($lateDailyCode!==200||!str_contains($lateDailyHtml,'Retardo')
    ||!str_contains($lateDailyHtml,'Llegada:')||!str_contains($lateDailyHtml,'Tolerancia:')
    ||str_contains($lateDailyHtml,'Hora programada')||str_contains($lateDailyHtml,'Hora registrada')
    ||str_contains($lateDailyHtml,'2026-01-01'))
    throw new RuntimeException('M11_DAILY_RETARDO_PROVENANCE_NOT_DISPLAYED');
echo 'M11_PORTAL_DAILY_RETARDO_DISPLAY_PASS '.json_encode(['http'=>$lateDailyCode,'work_date'=>$date2,'worker'=>990006]).PHP_EOL;
$weeklyChecks=[
    'base_worker'=>str_contains($weekly,'Synthetic worker'), 'first_date'=>str_contains($weekly,$date),
    'eight_hour_cells'=>substr_count($weekly,'<div class="fw-semibold">8 h 00 min</div>'),
    'partial_total'=>str_contains($weekly,'Parcial: 16 h 00 min'), 'rest_worker'=>str_contains($weekly,'Synthetic rest worker'),
    'rest_label'=>str_contains($weekly,'Descanso'), 'partial_worker'=>str_contains($weekly,'Synthetic partial worker'),
    'provisional_label'=>str_contains($weekly,'Resultado provisional'),
    'arrival_delta'=>str_contains($weekly,'Llegada +10 min'), 'departure_delta'=>str_contains($weekly,'Salida −15 min'),
];
$nightRow=[];$nightRowVisible=preg_match('~<tr><th scope="row">Synthetic night worker</th>(.*?)</tr>~su',$weekly,$nightRow)===1;
$weeklyChecks['night_work_date_once']=$nightRowVisible
    && substr_count($nightRow[1],'<div class="fw-semibold">8 h 00 min</div>')===1
    && str_contains($nightRow[1],'Evaluación disponible');
$absenceRowBefore=[];$absenceRowBeforeVisible=preg_match('~<tr><th scope="row">Synthetic authorized absence worker</th>(.*?)</tr>~su',$weekly,$absenceRowBefore)===1;
$weeklyChecks['absence_not_inferred_before_authorization']=$absenceRowBeforeVisible&&!str_contains($absenceRowBefore[1],'Falta registrada');
echo 'WEEKLY_HTML_CHECKS '.json_encode($weeklyChecks).PHP_EOL;
if (!$weeklyChecks['base_worker'] || !$weeklyChecks['first_date'] || !$weeklyChecks['partial_total']
    || !$weeklyChecks['rest_worker'] || !$weeklyChecks['rest_label'] || !$weeklyChecks['partial_worker']
    || !$weeklyChecks['provisional_label'] || !$weeklyChecks['night_work_date_once'] || !$weeklyChecks['arrival_delta']
    || !$weeklyChecks['departure_delta'] || !$weeklyChecks['absence_not_inferred_before_authorization']
    || $weeklyChecks['eight_hour_cells']<2) throw new RuntimeException('WEEKLY_MULTI_DAY_PERSISTED_JOURNEYS_NOT_DISPLAYED');
echo "DAILY_AND_WEEKLY_PERSISTED_JOURNEYS_DISPLAYED 2x(08:00 16:00 8h) REST PROVISIONAL NIGHT DELTAS PARTIAL=16h\n";
[$denyCode,$denyHtml]=portalHttp($base.'/asistencia-semanal?workplace_id=999999&week_start='.$monday,'GET',null,['Cookie: '.$cookie]);
echo 'DENIED_STATION_HTTP '.json_encode(['code'=>$denyCode]).PHP_EOL;
if ($denyCode!==403) throw new RuntimeException('STATION_DENIAL_NOT_CONFIRMED');

// M06/PIN integration uses ordinary Portal3 routes, sessions, CSRF and the
// real database-backed institutional permission tables. These role grants are
// fixture records in this disposable schema; no authorization callbacks are mocked.
$db->query("INSERT INTO tb_puestos VALUES(13,'Dirección de operaciones sintética',0)");
$db->query("INSERT INTO tb_usuarios(id,usuario,id_gas,id_puesto,estatus) VALUES(990002,'synthetic-e2e-no-write',1,13,0)");
$db->query('INSERT INTO modulos_puestos_do(id_modulo,id_puesto,leer,descargar) VALUES(1,13,1,0)');
$db->query('INSERT INTO modulos_sub_puestos_do(id_sub_modulo,id_puesto) VALUES(1,13)');
$db->query("INSERT INTO modulos_dpto_operativo(id,nombre,clave,activo) VALUES(2,'Resolución M06','checador-v2-incidencias-resolucion',1),(3,'Autorización M06','checador-v2-incidencias-autorizacion',1)");
$db->query('INSERT INTO modulos_puestos_do(id_modulo,id_puesto,leer,crear,editar,eliminar,descargar) VALUES(2,6,1,0,1,0,0),(3,6,1,0,1,1,0)');
$db->query("INSERT INTO tb_modulos_config(modulo_key,tipo,estaciones_soportadas,tipo_departamento,allow_all,activo) VALUES('checador-v2-incidencias-resolucion','stations_only','[1]','puestos',0,1),('checador-v2-incidencias-autorizacion','stations_only','[1]','puestos',0,1)");
$today=(new DateTimeImmutable('now',new DateTimeZone('America/Mexico_City')))->format('Y-m-d');
$todayWeekday=['LUNES','MARTES','MIERCOLES','JUEVES','VIERNES','SABADO','DOMINGO'][(int)(new DateTimeImmutable($today,new DateTimeZone('UTC')))->format('N')-1];
$schedulePin=$db->prepare("INSERT INTO op_rh_v2_turnos_asignaciones(id_personal,id_estacion,id_plantilla,tipo_asignacion,dia_semana,valido_desde,es_activo) VALUES(990001,?,?, 'HABITUAL',?,?,1)");
$schedulePin->bind_param('iiss',$template,$station,$todayWeekday,$today);$schedulePin->execute();$schedulePin->close();

$uuid4=static function():string{$b=random_bytes(16);$b[6]=chr((ord($b[6])&0x0f)|0x40);$b[8]=chr((ord($b[8])&0x3f)|0x80);$h=bin2hex($b);return substr($h,0,8).'-'.substr($h,8,4).'-'.substr($h,12,4).'-'.substr($h,16,4).'-'.substr($h,20);};
$loginFixture=static function(int $id):array {
    [$status,$body,$headers]=portalHttp('/__fixture/login?user='.$id);
    if($status!==200)throw new RuntimeException('PORTAL_FIXTURE_LOGIN_FAILED '.$id.' '.$status);
    $cookies=[];foreach($headers as $header)if(preg_match('/^Set-Cookie:\s*([^;]+)/i',$header,$m))$cookies[]=$m[1];
    $result=json_decode($body,true);$session=implode('; ',$cookies);$csrf=(string)($result['csrf']??'');
    if($session===''||$csrf==='')throw new RuntimeException('PORTAL_FIXTURE_SESSION_MISSING '.$id);
    return [$session,$csrf];
};
$portalForm=static function(string $path,array $values,string $session,string $token):array {
    return portalHttp($path,'POST',http_build_query($values),[
        'Cookie: '.$session,'Content-Type: application/x-www-form-urlencoded','X-CSRF-TOKEN: '.$token,
    ],false);
};
$managerPath=$base.'/incidencias';
$deadlineRequest=static function(int $worker,string $start,string $end,int $locality,string $session,string $token) use ($managerPath):array {
    return portalHttp($managerPath.'/data','POST',json_encode([
        'operation'=>'registration_deadline','workplace_id'=>$locality,'worker_id'=>$worker,'start_date'=>$start,'end_date'=>$end,
    ]),['Cookie: '.$session,'Content-Type: application/json','X-Requested-With: XMLHttpRequest','X-CSRF-TOKEN: '.$token]);
};
$expiredDate=(new DateTimeImmutable($today,new DateTimeZone('UTC')))->modify('-8 days')->format('Y-m-d');
[$deadlineCode,$deadlineBody]=$deadlineRequest(990001,$today,$today,$station,$cookie,$csrf);
[$expiredCode,$expiredBody]=$deadlineRequest(990001,$expiredDate,$expiredDate,$station,$cookie,$csrf);
[$wrongDeadlineCode]=$deadlineRequest(990001,$today,$today,999999,$cookie,$csrf);
$deadline=json_decode($deadlineBody,true);$expiredDeadline=json_decode($expiredBody,true);
if($deadlineCode!==200||($deadline['success']??false)!==true||($deadline['expired']??true)!==false
    ||$expiredCode!==200||($expiredDeadline['success']??false)!==true||($expiredDeadline['expired']??false)!==true
    ||$wrongDeadlineCode!==403)throw new RuntimeException('M06_DEADLINE_HTTP_FAILED '.json_encode(['valid'=>$deadlineCode,'expired'=>$expiredCode,'scope'=>$wrongDeadlineCode]));
$expiredKey='m06-e2e-expired-'.$uuid4();
$expiredUuid=\App\Services\ChecadorAdministrativeIncidenceSqlService::uuidV5ForIdempotencyKey($expiredKey);
[$expiredPost]=$portalForm($managerPath.'/crear',[
    'workplace_id'=>$station,'worker_id'=>990001,'category'=>'PERMISSION','start_date'=>$expiredDate,'end_date'=>$expiredDate,
    'reason'=>'Solicitud sintética vencida','idempotency_key'=>$expiredKey,'confirm_create'=>'1','_csrf_token'=>$csrf,
],$cookie,$csrf);
if(!in_array($expiredPost,[302,303],true)||(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_incidencias_maestro WHERE uuid_incidencia='".$db->real_escape_string($expiredUuid)."'")->fetch_assoc()['n']!==0)
    throw new RuntimeException('M06_EXPIRED_POST_NOT_REJECTED');
$forgedKey='m06-e2e-forged-'.$uuid4();
$forgedUuid=\App\Services\ChecadorAdministrativeIncidenceSqlService::uuidV5ForIdempotencyKey($forgedKey);
[$forgedPost]=$portalForm($managerPath.'/crear',[
    'workplace_id'=>$station,'worker_id'=>999999,'category'=>'PERMISSION','start_date'=>$today,'end_date'=>$today,
    'reason'=>'Solicitud sintética manipulada','idempotency_key'=>$forgedKey,'confirm_create'=>'1','_csrf_token'=>$csrf,
],$cookie,$csrf);
if(!in_array($forgedPost,[302,303],true)||(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_incidencias_maestro WHERE uuid_incidencia='".$db->real_escape_string($forgedUuid)."'")->fetch_assoc()['n']!==0)
    throw new RuntimeException('M06_FORGED_WORKER_POST_NOT_REJECTED');
echo "M06_DEADLINE_HTTP_PASS valid expired scope-denied no-write\n";
$strictFailures=[];
foreach(['jornadas','reporte','incidencias'] as $module) {
    [$routeCode,$routeHtml]=portalHttp($base.'/'.$module.'/990001/'.$date,'GET',null,['Cookie: '.$cookie]);
    if($routeCode!==200||!str_contains($routeHtml,'Synthetic worker')||!str_contains($routeHtml,$date)) {
        preg_match_all('/<div[^>]*alert[^>]*>(.*?)<\/div>/s',$routeHtml,$alerts);
        $strictFailures[]='CLEAN_ROUTE_'.$module.'_FAILED';
        echo 'CLEAN_ROUTE_FAILED '.json_encode(['module'=>$module,'http'=>$routeCode,'worker'=>str_contains($routeHtml,'Synthetic worker'),'date'=>str_contains($routeHtml,$date),'alerts'=>array_map('strip_tags',$alerts[1]??[])]).PHP_EOL;
        continue;
    }
    if($module==='incidencias' && (!str_contains($routeHtml,'data-m06-initial-worker="990001"')
        || !str_contains($routeHtml,'data-m06-initial-date="'.$date.'"')
        || !preg_match('/id="m06-create-worker"[^>]*>.*?value="990001"\s+selected/s',$routeHtml)
        || !preg_match('/id="m06-create-start"[^>]*value="'.preg_quote($date,'/').'"/',$routeHtml))) {
        $strictFailures[]='CLEAN_INCIDENCE_CONTEXT_NOT_PREFILLED';
        echo "CLEAN_INCIDENCE_CONTEXT_FAILED\n";
    }
    echo 'CLEAN_ROUTE_HTTP_PASS '.json_encode(['module'=>$module,'http'=>$routeCode]).PHP_EOL;
}
// The report page and its server-side DataTables feed must both read the same
// isolated, API-produced punches and keep station scope in the authenticated session.
$reportUrl=$base.'/reporte/990001/'.$date;
[$reportHttp,$reportHtml]=portalHttp($reportUrl,'GET',null,['Cookie: '.$cookie]);
[$reportReloadHttp,$reportReloadHtml]=portalHttp($reportUrl,'GET',null,['Cookie: '.$cookie]);
if($reportHttp!==200||$reportReloadHttp!==200||!str_contains($reportHtml,'Synthetic worker')||!str_contains($reportHtml,$date)
    ||!str_contains($reportReloadHtml,'Synthetic worker')||!str_contains($reportReloadHtml,$date))
    throw new RuntimeException('CLEAN_REPORT_HTTP_OR_RELOAD_FAILED '.json_encode(['http'=>$reportHttp,'reload'=>$reportReloadHttp]));
$reportDataQuery=http_build_query([
    'draw'=>1,'workplace_id'=>$station,'from_date'=>$date,'to_date'=>$date,'worker_id'=>990001,
    'start'=>0,'length'=>25,'search'=>['value'=>'','regex'=>'false'],'order'=>[['column'=>1,'dir'=>'asc']],
    'capture_method'=>'','processing_status'=>'','device_id'=>'',
]);
[$reportDataHttp,$reportDataBody]=portalHttp($base.'/reporte/data?'.$reportDataQuery,'GET',null,['Cookie: '.$cookie]);
$reportData=json_decode($reportDataBody,true);
$reportRows=is_array($reportData['data']??null)?$reportData['data']:[];
$reportLocalTimes=[];
foreach($reportRows as $reportRow){
    $local=$reportRow['local_capture']??[];
    if(str_starts_with((string)($reportRow['collaborator']??''),'Synthetic worker')&&($local['status']??'')==='resolved')
        $reportLocalTimes[]=$local['local_datetime']??'';
}
sort($reportLocalTimes);
$expectedReportLocalTimes=["$date 08:00:00","$date 16:00:00"];
if($reportDataHttp!==200||count($reportRows)!==2||($reportData['recordsFiltered']??0)!==2||$reportLocalTimes!==$expectedReportLocalTimes)
    throw new RuntimeException('REPORT_PERSISTED_LOCAL_PUNCHES_NOT_DISPLAYED '.json_encode(['http'=>$reportDataHttp,'times'=>$reportLocalTimes,'rows'=>count($reportRows),
        'sample'=>isset($reportRows[0])?['collaborator'=>$reportRows[0]['collaborator']??null,'local_capture'=>$reportRows[0]['local_capture']??null,'event_time_display'=>$reportRows[0]['event_time_display']??null]:null]));
echo 'CLEAN_REPORT_PERSISTED_PUNCHES_PASS '.json_encode(['http'=>$reportHttp,'reload'=>$reportReloadHttp,'data_http'=>$reportDataHttp,'worker'=>'Synthetic worker','local_times'=>$reportLocalTimes]).PHP_EOL;
$unauthorizedReportQuery=http_build_query(['draw'=>1,'workplace_id'=>$station,'from_date'=>$date,'to_date'=>$date,'worker_id'=>999999,
    'start'=>0,'length'=>25,'search'=>['value'=>'','regex'=>'false'],'order'=>[['column'=>1,'dir'=>'asc']]]);
[$unauthorizedReportStatus]=portalHttp($base.'/reporte/data?'.$unauthorizedReportQuery,'GET',null,['Cookie: '.$cookie]);
$wrongStationReportQuery=http_build_query(['draw'=>1,'workplace_id'=>999999,'from_date'=>$date,'to_date'=>$date,'worker_id'=>990001,
    'start'=>0,'length'=>25,'search'=>['value'=>'','regex'=>'false'],'order'=>[['column'=>1,'dir'=>'asc']]]);
[$wrongStationReportStatus]=portalHttp($base.'/reporte/data?'.$wrongStationReportQuery,'GET',null,['Cookie: '.$cookie]);
[$invalidReportDateStatus]=portalHttp($base.'/reporte/990001/2026-02-30','GET',null,['Cookie: '.$cookie]);
[$outsideReportHttp,$outsideReportHtml]=portalHttp($base.'/reporte/999999/'.$date,'GET',null,['Cookie: '.$cookie]);
if($unauthorizedReportStatus!==403||$wrongStationReportStatus!==403||$invalidReportDateStatus!==403
    ||$outsideReportHttp!==200||str_contains($outsideReportHtml,'Synthetic worker')
    ||(!str_contains($outsideReportHtml,'El colaborador seleccionado no está disponible en esta localidad.')
        && !str_contains($outsideReportHtml,'No se pudo confirmar el colaborador seleccionado.')))
    throw new RuntimeException('REPORT_SCOPE_OR_INVALID_INPUT_NOT_REJECTED '.json_encode([
        'worker_http'=>$unauthorizedReportStatus,'station_http'=>$wrongStationReportStatus,
        'date_http'=>$invalidReportDateStatus,'outside_worker_page_http'=>$outsideReportHttp,
    ]));
echo 'REPORT_NEGATIVE_SCOPE_AND_DATE_PASS '.json_encode(['worker_http'=>$unauthorizedReportStatus,'station_http'=>$wrongStationReportStatus,'invalid_date_http'=>$invalidReportDateStatus,'outside_worker_page_http'=>$outsideReportHttp]).PHP_EOL;
$nightReportQuery=http_build_query(['draw'=>1,'workplace_id'=>$station,'from_date'=>$date2,'to_date'=>$date2,'worker_id'=>990004,
    'start'=>0,'length'=>25,'search'=>['value'=>'','regex'=>'false'],'order'=>[['column'=>1,'dir'=>'asc']]]);
[$nightReportHttp,$nightReportBody]=portalHttp($base.'/reporte/data?'.$nightReportQuery,'GET',null,['Cookie: '.$cookie]);
$nightReport=json_decode($nightReportBody,true);$nightLocal=[];
foreach(($nightReport['data']??[]) as $row)if(($row['local_capture']['status']??'')==='resolved')$nightLocal[]=$row['local_capture']['local_datetime']??'';
$nightExitDate=$nightExitLocal->format('Y-m-d');
$nightExitQuery=http_build_query(['draw'=>1,'workplace_id'=>$station,'from_date'=>$nightExitDate,'to_date'=>$nightExitDate,'worker_id'=>990004,
    'start'=>0,'length'=>25,'search'=>['value'=>'','regex'=>'false'],'order'=>[['column'=>1,'dir'=>'asc']]]);
[$nightExitHttp,$nightExitBody]=portalHttp($base.'/reporte/data?'.$nightExitQuery,'GET',null,['Cookie: '.$cookie]);
$nightExitResponse=json_decode($nightExitBody,true);$nightExitTimes=[];
foreach(($nightExitResponse['data']??[]) as $row)if(($row['local_capture']['status']??'')==='resolved')$nightExitTimes[]=$row['local_capture']['local_datetime']??'';
[$nightPathHttp,$nightPathHtml]=portalHttp($base.'/reporte/990004/'.$date2,'GET',null,['Cookie: '.$cookie]);
if($nightReportHttp!==200||$nightExitHttp!==200||$nightPathHttp!==200
    ||$nightLocal!==[$nightEntryLocal->format('Y-m-d H:i:s')]
    ||$nightExitTimes!==[$nightExitLocal->format('Y-m-d H:i:s')]
    ||!str_contains($nightPathHtml,'Synthetic night worker')||!str_contains($nightPathHtml,$date2))
    throw new RuntimeException('REPORT_NIGHT_SHIFT_LOCAL_TIME_FAILED '.json_encode(['entry_http'=>$nightReportHttp,'exit_http'=>$nightExitHttp,'route_http'=>$nightPathHttp,'entry'=>$nightLocal,'exit'=>$nightExitTimes]));
echo 'REPORT_NIGHT_SHIFT_LOCAL_TIME_PASS '.json_encode(['work_date'=>$date2,'entry'=>$nightLocal,'next_local_date_exit'=>$nightExitTimes]).PHP_EOL;
[$deniedIncidencePath]=portalHttp($base.'/incidencias/999999/'.$date,'GET',null,['Cookie: '.$cookie]);
if($deniedIncidencePath!==403)throw new RuntimeException('CLEAN_INCIDENCE_WORKER_SCOPE_FAILED '.$deniedIncidencePath);
$incidenceKey='m06-e2e-active-'.$uuid4();
$activeUuid=\App\Services\ChecadorAdministrativeIncidenceSqlService::uuidV5ForIdempotencyKey($incidenceKey);
$m06Before=(int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_incidencias_maestro')->fetch_assoc()['n'];
[$status,$response,$headers]=$portalForm($managerPath.'/crear',[
    'workplace_id'=>$station,'worker_id'=>990001,'category'=>'PERMISSION','start_date'=>$date,'end_date'=>$date,
    'reason'=>'Permiso sintético E2E','evidence_reference'=>'E2E-M06-ACTIVE','idempotency_key'=>$incidenceKey,
    'confirm_create'=>'1','_csrf_token'=>$csrf,
],$cookie,$csrf);
$master=$db->query("SELECT id,estado_actual,revision_actual FROM op_rh_v2_incidencias_maestro WHERE uuid_incidencia='".$db->real_escape_string($activeUuid)."'")->fetch_assoc();
if(!in_array($status,[302,303],true)||!$master||(string)$master['estado_actual']!=='PENDING_APPROVAL'||(int)$master['revision_actual']!==1)
    throw new RuntimeException('M06_CREATE_FAILED '.json_encode(['http'=>$status,'row'=>$master]));
echo "M06_CREATE_HTTP ".json_encode(['http'=>$status,'persisted'=>'PENDING_APPROVAL','revision'=>1]).PHP_EOL;

[$status]=$portalForm($managerPath.'/'.$activeUuid.'/revisiones',[
    'workplace_id'=>$station,'expected_current_revision'=>1,'reason'=>'Revisión sintética E2E',
    'evidence_reference'=>'E2E-M06-REV2','confirm_action'=>'1','_csrf_token'=>$csrf,
],$cookie,$csrf);
$master=$db->query("SELECT estado_actual,revision_actual FROM op_rh_v2_incidencias_maestro WHERE uuid_incidencia='".$db->real_escape_string($activeUuid)."'")->fetch_assoc();
if(!in_array($status,[302,303],true)||(int)$master['revision_actual']!==2)throw new RuntimeException('M06_REVISION_FAILED');

[$status]=$portalForm($managerPath.'/'.$activeUuid.'/resolver',[
    'workplace_id'=>$station,'expected_current_revision'=>2,'resolution_notes'=>'Revisada para E2E',
    'confirm_action'=>'1','_csrf_token'=>$csrf,
],$cookie,$csrf);
$master=$db->query("SELECT estado_actual,revision_actual FROM op_rh_v2_incidencias_maestro WHERE uuid_incidencia='".$db->real_escape_string($activeUuid)."'")->fetch_assoc();
if(!in_array($status,[302,303],true)||(string)$master['estado_actual']!=='RESOLVED_PENDING_AUTHORIZATION'||(int)$master['revision_actual']!==3)
    throw new RuntimeException('M06_RESOLUTION_FAILED');

[$status]=$portalForm($managerPath.'/'.$activeUuid.'/autorizar',[
    'workplace_id'=>$station,'expected_current_revision'=>3,'action_notes'=>'Autorización sintética E2E',
    'confirm_action'=>'1','_csrf_token'=>$csrf,
],$cookie,$csrf);
$master=$db->query("SELECT id,estado_actual,revision_actual FROM op_rh_v2_incidencias_maestro WHERE uuid_incidencia='".$db->real_escape_string($activeUuid)."'")->fetch_assoc();
if(!in_array($status,[302,303],true)||(string)$master['estado_actual']!=='ACTIVE'||(int)$master['revision_actual']!==4)
    throw new RuntimeException('M06_AUTHORIZATION_FAILED');
$historyCount=(int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_incidencias_revisiones WHERE id_incidencia_maestro='.(int)$master['id'])->fetch_assoc()['n'];
if($historyCount!==4)throw new RuntimeException('M06_HISTORY_COUNT_FAILED');

$rejectedKey='m06-e2e-reject-'.$uuid4();$rejectedUuid=\App\Services\ChecadorAdministrativeIncidenceSqlService::uuidV5ForIdempotencyKey($rejectedKey);
[$status]=$portalForm($managerPath.'/crear',[
    'workplace_id'=>$station,'worker_id'=>990001,'category'=>'VACATION','start_date'=>gmdate('Y-m-d',strtotime($date.' UTC')+86400),
    'end_date'=>gmdate('Y-m-d',strtotime($date.' UTC')+86400),'reason'=>'Rechazo sintético E2E','idempotency_key'=>$rejectedKey,
    'confirm_create'=>'1','_csrf_token'=>$csrf,
],$cookie,$csrf);
$rejectRecord=$db->query("SELECT id,revision_actual FROM op_rh_v2_incidencias_maestro WHERE uuid_incidencia='".$db->real_escape_string($rejectedUuid)."'")->fetch_assoc();
if(!in_array($status,[302,303],true)||!$rejectRecord)throw new RuntimeException('M06_REJECT_CREATE_FAILED');
[$status]=$portalForm($managerPath.'/'.$rejectedUuid.'/rechazar',[
    'workplace_id'=>$station,'expected_current_revision'=>1,'rejection_reason'=>'Rechazada por prueba E2E',
    'confirm_action'=>'1','_csrf_token'=>$csrf,
],$cookie,$csrf);
$rejected=$db->query("SELECT estado_actual,revision_actual FROM op_rh_v2_incidencias_maestro WHERE uuid_incidencia='".$db->real_escape_string($rejectedUuid)."'")->fetch_assoc();
if(!in_array($status,[302,303],true)||(string)$rejected['estado_actual']!=='REJECTED'||(int)$rejected['revision_actual']!==2)
    throw new RuntimeException('M06_REJECTION_FAILED');

$revokedKey='m06-e2e-revoke-'.$uuid4();$revokedUuid=\App\Services\ChecadorAdministrativeIncidenceSqlService::uuidV5ForIdempotencyKey($revokedKey);
$revokedDate=gmdate('Y-m-d',strtotime($date.' UTC')+2*86400);
[$status]=$portalForm($managerPath.'/crear',[
    'workplace_id'=>$station,'worker_id'=>990001,'category'=>'PERMISSION','start_date'=>$revokedDate,'end_date'=>$revokedDate,
    'reason'=>'Revocación sintética E2E','idempotency_key'=>$revokedKey,'confirm_create'=>'1','_csrf_token'=>$csrf,
],$cookie,$csrf);
$revoked=$db->query("SELECT id FROM op_rh_v2_incidencias_maestro WHERE uuid_incidencia='".$db->real_escape_string($revokedUuid)."'")->fetch_assoc();
if(!in_array($status,[302,303],true)||!$revoked)throw new RuntimeException('M06_REVOKE_CREATE_FAILED');
[$status]=$portalForm($managerPath.'/'.$revokedUuid.'/autorizar',[
    'workplace_id'=>$station,'expected_current_revision'=>1,'action_notes'=>'Autorización para revocar E2E',
    'confirm_action'=>'1','_csrf_token'=>$csrf,
],$cookie,$csrf);
if(!in_array($status,[302,303],true))throw new RuntimeException('M06_REVOKE_AUTHORIZE_FAILED');
[$status]=$portalForm($managerPath.'/'.$revokedUuid.'/revocar',[
    'workplace_id'=>$station,'expected_current_revision'=>2,'revocation_reason'=>'Revocada por prueba E2E',
    'confirm_action'=>'1','_csrf_token'=>$csrf,
],$cookie,$csrf);
$revoked=$db->query("SELECT estado_actual,revision_actual FROM op_rh_v2_incidencias_maestro WHERE uuid_incidencia='".$db->real_escape_string($revokedUuid)."'")->fetch_assoc();
if(!in_array($status,[302,303],true)||(string)$revoked['estado_actual']!=='CANCELLED'||(int)$revoked['revision_actual']!==3)
    throw new RuntimeException('M06_REVOCATION_FAILED');
echo "M06_ALL_LIFECYCLE_WRITES_READBACK_PASS ".json_encode(['active_revision_history'=>$historyCount,'rejected'=>'REJECTED','revoked'=>'CANCELLED']).PHP_EOL;

// The existing authorized API evaluation endpoint consumes persisted J2 and
// materializes the active incidence-to-shift relation. Portal3 does not apply it.
$jwtEncode=static fn(string $value):string=>rtrim(strtr(base64_encode($value),'+/','-_'),'=');
$jwtHeader=$jwtEncode(json_encode(['alg'=>'HS256','typ'=>'JWT'],JSON_THROW_ON_ERROR));
$jwtPayload=$jwtEncode(json_encode(['iss'=>'portal3_auth','sub'=>990001,'type'=>'access','exp'=>time()+900],JSON_THROW_ON_ERROR));
$apiToken=$jwtHeader.'.'.$jwtPayload.'.'.$jwtEncode(hash_hmac('sha256',$jwtHeader.'.'.$jwtPayload,(string)getenv('JWT_SECRET'),true));
$shiftId=(int)$db->query("SELECT id FROM op_rh_v2_jornadas_programadas WHERE id_personal=990001 AND fecha_jornada_local='".$db->real_escape_string($date)."' ORDER BY id DESC LIMIT 1")->fetch_assoc()['id'];
$calcId=(int)$db->query("SELECT id FROM op_rh_v2_calculos_jornada WHERE id_jornada_programada=".(int)$shiftId." ORDER BY revision_numero DESC LIMIT 1")->fetch_assoc()['id'];
$evalBody=['worker_id'=>990001,'workplace_id'=>$station,'work_date'=>$date,'expected_calculation_revision_id'=>$calcId];
$evalContext=stream_context_create(['http'=>['method'=>'POST','header'=>"Content-Type: application/json\r\nAuthorization: Bearer $apiToken\r\nIdempotency-Key: m06-e2e-eval-".$uuid4()."\r\n",
    'content'=>json_encode($evalBody,JSON_THROW_ON_ERROR),'ignore_errors'=>true,'timeout'=>20]]);
$evalResponse=file_get_contents(str_replace('/api/v2/punch-events','/api/v2/administrative-evaluations/evaluate',$url),false,$evalContext);$evalStatus=0;
foreach(($http_response_header??[]) as $header)if(preg_match('~^HTTP/\S+ (\d+)~',$header,$match))$evalStatus=(int)$match[1];
$evalPayload=json_decode((string)$evalResponse,true);
echo 'M06_CANONICAL_EVALUATION_RESULT '.json_encode(['http'=>$evalStatus,'status'=>$evalPayload['status']??null,'code'=>$evalPayload['code']??null,'message'=>$evalPayload['message']??$evalPayload['mensaje']??null]).PHP_EOL;
if($evalStatus!==200||($evalPayload['status']??'')!=='success')throw new RuntimeException('M06_CANONICAL_API_EVALUATION_FAILED');
$evalRowsBeforeReplay=(int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada='.$shiftId)->fetch_assoc()['n'];
$absenceShiftId=(int)$db->query("SELECT id FROM op_rh_v2_jornadas_programadas WHERE id_personal=990007 AND id_estacion=$station AND fecha_jornada_local='".$db->real_escape_string($date)."' ORDER BY id DESC LIMIT 1")->fetch_assoc()['id'];
$absenceCalcId=(int)($absenceJourney['calculation_id']??0);
if($absenceShiftId<1||$absenceCalcId<1)throw new RuntimeException('FALTA_E2E_JOURNEY_NOT_FOUND');
$absenceEvalBefore=(int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada='.$absenceShiftId)->fetch_assoc()['n'];
if($absenceEvalBefore!==0)throw new RuntimeException('FALTA_WAS_PREEXISTING_OR_INFERRED');
$absenceEvalBody=['worker_id'=>990007,'workplace_id'=>$station,'work_date'=>$date,'expected_calculation_revision_id'=>$absenceCalcId,'authorize_falta'=>true,'human_decision_reason'=>'Confirmación humana E2E tras revisar la evidencia canónica.'];
$absenceEvalContext=stream_context_create(['http'=>['method'=>'POST','header'=>"Content-Type: application/json\r\nAuthorization: Bearer $apiToken\r\nIdempotency-Key: p3g-d-falta-e2e-".$uuid4()."\r\n",
    'content'=>json_encode($absenceEvalBody,JSON_THROW_ON_ERROR),'ignore_errors'=>true,'timeout'=>20]]);
$absenceEvalResponse=file_get_contents(str_replace('/api/v2/punch-events','/api/v2/administrative-evaluations/evaluate',$url),false,$absenceEvalContext);$absenceEvalStatus=0;
foreach(($http_response_header??[]) as $header)if(preg_match('~^HTTP/\\S+ (\\d+)~',$header,$match))$absenceEvalStatus=(int)$match[1];
$absenceEvalPayload=json_decode((string)$absenceEvalResponse,true);
$persistedAbsenceEval=$db->query('SELECT id,id_calculo_jornada,estado_evaluacion,estado_revision_humana,revisado_por_usuario_id,revisado_por_puesto_id,motivo_revision_humana FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada='.$absenceShiftId.' ORDER BY revision_numero DESC LIMIT 1')->fetch_assoc();
if($absenceEvalStatus!==200||($absenceEvalPayload['data']['administrative_status']??'')!=='FALTA'
    ||!$persistedAbsenceEval||(string)$persistedAbsenceEval['estado_evaluacion']!=='FALTA'
    ||($absenceEvalPayload['data']['human_review_status']??'')!=='REVIEWED_APPROVED'
    ||(string)$persistedAbsenceEval['estado_revision_humana']!=='REVIEWED_APPROVED'
    ||(int)$persistedAbsenceEval['revisado_por_usuario_id']!==990001
    ||(int)$persistedAbsenceEval['revisado_por_puesto_id']!==6
    ||(string)$persistedAbsenceEval['motivo_revision_humana']!==$absenceEvalBody['human_decision_reason']
    ||(int)$persistedAbsenceEval['id_calculo_jornada']!==$absenceCalcId)
    throw new RuntimeException('AUTHORIZED_FALTA_EVALUATION_FAILED '.json_encode(['http'=>$absenceEvalStatus,'response'=>$absenceEvalPayload,'persisted'=>$persistedAbsenceEval]));
echo 'P3G_D_AUTHORIZED_FALTA_PERSISTED '.json_encode(['worker'=>990007,'date'=>$date,'http'=>$absenceEvalStatus,'evaluation_id'=>(int)$persistedAbsenceEval['id']]).PHP_EOL;
$absenceWeekUrl=$base.'/asistencia-semanal?'.http_build_query(['workplace_id'=>$station,'week_start'=>$monday]);
[$absenceWeekStatus,$absenceWeekHtml]=portalHttp($absenceWeekUrl,'GET',null,['Cookie: '.$cookie]);
$absenceRowAfter=[];$absenceRowAfterVisible=preg_match('~<tr><th scope="row">Synthetic authorized absence worker</th>(.*?)</tr>~su',$absenceWeekHtml,$absenceRowAfter)===1;
$absenceCells=[];if($absenceRowAfterVisible)preg_match_all('~<td\\b[^>]*>(.*?)</td>~su',$absenceRowAfter[1],$absenceCells);
$absenceWeekDates=array_column(\App\Services\ChecadorWeeklyScheduleService::dates($monday),'date');
$absenceDayIndex=array_search($date,$absenceWeekDates,true);
$absenceCellHtml=is_int($absenceDayIndex)?($absenceCells[1][$absenceDayIndex]??''):'';
if($absenceWeekStatus!==200||!$absenceRowAfterVisible||!str_contains($absenceCellHtml,'Falta registrada'))
    $strictFailures[]='AUTHORIZED_FALTA_NOT_DISPLAYED_IN_WEEKLY';
else echo 'P3G_D_FALTA_WEEKLY_PRESENTATION_PASS '.json_encode(['worker'=>990007,'date'=>$date,'cell'=>'Falta registrada']).PHP_EOL;
$activeRevision=(int)$db->query('SELECT id FROM op_rh_v2_incidencias_revisiones WHERE id_incidencia_maestro='.(int)$master['id'].' AND revision_numero=4')->fetch_assoc()['id'];
$application=$db->query('SELECT id,estado_aplicacion FROM op_rh_v2_incidencias_aplicaciones WHERE id_incidencia_revision='.$activeRevision.' AND id_jornada_programada='.$shiftId)->fetch_assoc();
$applicationCount=(int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_incidencias_aplicaciones WHERE id_incidencia_revision='.$activeRevision.' AND id_jornada_programada='.$shiftId)->fetch_assoc()['n'];
if(!$application||$applicationCount!==1||(string)$application['estado_aplicacion']!=='APPLIED')
    $strictFailures[]='M06_CANONICAL_APPLICATION_READBACK_FAILED';
$replayContext=stream_context_create(['http'=>['method'=>'POST','header'=>"Content-Type: application/json\r\nAuthorization: Bearer $apiToken\r\nIdempotency-Key: m06-e2e-eval-replay-".$uuid4()."\r\n",
    'content'=>json_encode($evalBody,JSON_THROW_ON_ERROR),'ignore_errors'=>true,'timeout'=>20]]);
$replayResponse=file_get_contents(str_replace('/api/v2/punch-events','/api/v2/administrative-evaluations/evaluate',$url),false,$replayContext);$replayStatus=0;
foreach(($http_response_header??[]) as $header)if(preg_match('~^HTTP/\S+ (\d+)~',$header,$match))$replayStatus=(int)$match[1];
$replayPayload=json_decode((string)$replayResponse,true);
$applicationAfterReplay=$db->query('SELECT id,estado_aplicacion FROM op_rh_v2_incidencias_aplicaciones WHERE id_incidencia_revision='.$activeRevision.' AND id_jornada_programada='.$shiftId)->fetch_assoc();
$applicationCountAfterReplay=(int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_incidencias_aplicaciones WHERE id_incidencia_revision='.$activeRevision.' AND id_jornada_programada='.$shiftId)->fetch_assoc()['n'];
$evalRowsAfterReplay=(int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada='.$shiftId)->fetch_assoc()['n'];
if($replayStatus!==200||($replayPayload['status']??'')!=='success'||$applicationCountAfterReplay!==1
    ||(int)($applicationAfterReplay['id']??0)!==(int)($application['id']??0)
    ||$evalRowsAfterReplay!==$evalRowsBeforeReplay)
    $strictFailures[]='M06_CANONICAL_APPLICATION_REPLAY_DUPLICATED';
$revokedMasterId=(int)$db->query("SELECT id FROM op_rh_v2_incidencias_maestro WHERE uuid_incidencia='".$db->real_escape_string($revokedUuid)."'")->fetch_assoc()['id'];
$revokedRevisionId=(int)$db->query('SELECT id FROM op_rh_v2_incidencias_revisiones WHERE id_incidencia_maestro='.$revokedMasterId.' AND revision_numero=3')->fetch_assoc()['id'];
$revokedApplicationCount=(int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_incidencias_aplicaciones WHERE id_incidencia_revision='.$revokedRevisionId.' AND id_jornada_programada='.$shiftId)->fetch_assoc()['n'];
if($revokedApplicationCount!==0)$strictFailures[]='CANCELLED_INCIDENCE_WAS_APPLIED';
echo 'M06_APPLICATION_STRICT_READBACK '.json_encode(['application_id'=>(int)($application['id']??0),'status'=>$application['estado_aplicacion']??null,'replay_count'=>$applicationCountAfterReplay,'cancelled_revision_applications'=>$revokedApplicationCount]).PHP_EOL;
[$applicationWeekStatus,$applicationWeekHtml]=portalHttp($base.'/asistencia-semanal?'.http_build_query(['workplace_id'=>$station,'week_start'=>$monday]),'GET',null,['Cookie: '.$cookie]);
$applicationRow=[];$applicationRowVisible=preg_match('~<tr><th scope="row">Synthetic worker</th>(.*?)</tr>~su',$applicationWeekHtml,$applicationRow)===1;
$applicationCells=[];if($applicationRowVisible)preg_match_all('~<td\b[^>]*>(.*?)</td>~su',$applicationRow[1],$applicationCells);
$applicationCellHtml=is_int($absenceDayIndex)?($applicationCells[1][$absenceDayIndex]??''):'';
if($applicationWeekStatus!==200||!$applicationRowVisible||!str_contains($applicationCellHtml,'1 incidencia'))
    $strictFailures[]='APPLIED_INCIDENCE_NOT_DISPLAYED_IN_WEEKLY';
else echo 'M06_APPLIED_INCIDENCE_WEEKLY_DISPLAY_PASS '.json_encode(['application_id'=>(int)($application['id']??0),'worker'=>990001,'date'=>$date,'cell'=>'1 incidencia']).PHP_EOL;
[$dataStatus,$incidenceData]=portalHttp($managerPath.'/data','POST',json_encode([
    'draw'=>1,'start'=>0,'length'=>25,'workplace_id'=>$station,
]),['Cookie: '.$cookie,'Content-Type: application/json','X-CSRF-TOKEN: '.$csrf,'X-Requested-With: XMLHttpRequest']);
$incidencePayload=json_decode($incidenceData,true);
if($dataStatus!==200||empty($incidencePayload['success'])||(int)($incidencePayload['recordsTotal']??0)<3)
    throw new RuntimeException('M06_HISTORY_ROUTE_READBACK_FAILED '.json_encode(['http'=>$dataStatus,'payload'=>$incidencePayload]));
[$dailyAfterStatus,$dailyAfterBody]=portalHttp($base.'/asistencia','POST',json_encode(['date'=>$date,'worker_id'=>990001]),[
    'Cookie: '.$cookie,'Content-Type: application/json','X-Requested-With: XMLHttpRequest','X-CSRF-TOKEN: '.$csrf,
]);
$dailyAfterHtml=json_decode($dailyAfterBody,true)['html']??'';
if($dailyAfterStatus!==200)throw new RuntimeException('M06_DAILY_READ_AFTER_LIFECYCLE_FAILED');
echo "M06_APPLIED_INCIDENCE_PRESENTATION ".json_encode(['application'=>$application['estado_aplicacion']??'NOT_CREATED','active_incidence_displayed'=>($application!==null&&str_contains($dailyAfterHtml,$activeUuid)),'history_records'=>$incidencePayload['recordsTotal']]).PHP_EOL;

// Dirección can read M06 but does not inherit the Encargado create capability.
[$directorCookie,$directorCsrf]=$loginFixture(990002);
$unauthorizedKey='m06-e2e-denied-'.$uuid4();$unauthorizedUuid=\App\Services\ChecadorAdministrativeIncidenceSqlService::uuidV5ForIdempotencyKey($unauthorizedKey);
$m06CountBeforeDenied=(int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_incidencias_maestro')->fetch_assoc()['n'];
[$denyWriteStatus]=$portalForm($managerPath.'/crear',[
    'workplace_id'=>$station,'worker_id'=>990001,'category'=>'PERMISSION','start_date'=>$date,'end_date'=>$date,
    'reason'=>'Debe rechazarse','idempotency_key'=>$unauthorizedKey,'confirm_create'=>'1','_csrf_token'=>$directorCsrf,
],$directorCookie,$directorCsrf);
$m06CountAfterDenied=(int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_incidencias_maestro')->fetch_assoc()['n'];
$deniedRow=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_incidencias_maestro WHERE uuid_incidencia='".$db->real_escape_string($unauthorizedUuid)."'")->fetch_assoc()['n'];
if(!in_array($denyWriteStatus,[302,303],true)||$m06CountAfterDenied!==$m06CountBeforeDenied||$deniedRow!==0)
    throw new RuntimeException('M06_UNAUTHORIZED_WRITE_NOT_REJECTED');
echo "M06_UNAUTHORIZED_CREATE_REJECTED_WITHOUT_WRITE\n";

// Portal3 emits the PIN by SQL. The real API is used only to validate it,
// consume it and accept/link the subsequent TEMPORARY_CODE PunchEvent.
$pinPath=$base.'/acceso-temporal/generar';$pinEndpoint=$url;
$issuePin=static function(string $requestUuid,string $session,string $token) use ($portalForm,$pinPath,$station,$device):array {
    [$status,$body]=$portalForm($pinPath,[
        'workplace_id'=>$station,'candidate'=>'990001:'.$device,'request_uuid'=>$requestUuid,
        'reason'=>'FINGERPRINT_NOT_RECOGNIZED','_csrf_token'=>$token,
    ],$session,$token);
    $reply=json_decode($body,true);
    $pin=$reply['data']['temporary_pin']??null;
    if($status!==201||empty($reply['ok'])||!is_string($pin)||!preg_match('/\A[0-9]{6}\z/D',$pin))
        throw new RuntimeException('PORTAL3_SQL_PIN_ISSUE_FAILED '.json_encode(['http'=>$status,'ok'=>$reply['ok']??false]));
    return [$pin,(string)($reply['data']['request_uuid']??''),(string)($reply['data']['pin_expires_at_utc']??'')];
};
$pinRequestUuid=$uuid4();[$pin,$pinRequest,$pinExpiry]=$issuePin($pinRequestUuid,$cookie,$csrf);
if($pinRequest!==$pinRequestUuid||$pinExpiry==='')throw new RuntimeException('PORTAL3_PIN_READBACK_SHAPE_FAILED');
$pinRow=$db->query("SELECT status,request_origin,id_personal_resuelto,pin_expires_at_utc FROM op_rh_v2_solicitudes_acceso_temporal WHERE request_uuid='".$db->real_escape_string($pinRequestUuid)."'")->fetch_assoc();
$pinTtl=(int)$db->query("SELECT TIMESTAMPDIFF(SECOND,UTC_TIMESTAMP(6),pin_expires_at_utc) s FROM op_rh_v2_solicitudes_acceso_temporal WHERE request_uuid='".$db->real_escape_string($pinRequestUuid)."'")->fetch_assoc()['s'];
if(!$pinRow||$pinRow['status']!=='AUTHORIZED'||$pinRow['request_origin']!=='MANAGER_DIRECT'||(int)$pinRow['id_personal_resuelto']!==990001||$pinTtl<1||$pinTtl>900)
    throw new RuntimeException('PORTAL3_PIN_SQL_PERSISTENCE_OR_TTL_FAILED');
echo "PORTAL3_SQL_PIN_ISSUED_WITH_VALID_TTL\n";

$apiHttp=static function(string $path,array $payload,array $headers) use ($pinEndpoint):array {
    $all="Content-Type: application/json\r\n";foreach($headers as $name=>$value)$all.=$name.': '.$value."\r\n";
    $context=stream_context_create(['http'=>['method'=>'POST','header'=>$all,'content'=>json_encode($payload,JSON_THROW_ON_ERROR),'ignore_errors'=>true,'timeout'=>15]]);
    $reply=file_get_contents(str_replace('/api/v2/punch-events',$path,$pinEndpoint),false,$context);$code=0;
    foreach(($http_response_header??[]) as $line)if(preg_match('~^HTTP/\S+ (\d+)~',$line,$match))$code=(int)$match[1];
    return [$code,json_decode((string)$reply,true)?:[]];
};
$deviceHeaders=['X-Device-Id'=>$uuid,'X-Credential-Key'=>$key,'Authorization'=>'Bearer '.$secret];
$validationUuid=$uuid4();[$validationStatus,$validationReply]=$apiHttp('/api/v2/temporary-access/validate',[
    'temporary_pin'=>$pin,'validation_uuid'=>$validationUuid,
],$deviceHeaders);
if($validationStatus!==200||($validationReply['status']??'')!=='VALID'||($validationReply['request_uuid']??'')!==$pinRequestUuid)
    throw new RuntimeException('REAL_API_PIN_VALIDATION_FAILED '.json_encode(['http'=>$validationStatus,'status'=>$validationReply['status']??null]));
$pinUsed=$db->query("SELECT status,punch_binding_state,pin_lookup_hmac FROM op_rh_v2_solicitudes_acceso_temporal WHERE request_uuid='".$db->real_escape_string($pinRequestUuid)."'")->fetch_assoc();
if(!$pinUsed||$pinUsed['status']!=='USED'||$pinUsed['punch_binding_state']!=='PENDING'||$pinUsed['pin_lookup_hmac']!==null)
    throw new RuntimeException('PIN_SINGLE_USE_NOT_PERSISTED');
$secondValidation=$apiHttp('/api/v2/temporary-access/validate',['temporary_pin'=>$pin,'validation_uuid'=>$uuid4()],$deviceHeaders);
if($secondValidation[0]!==400||($secondValidation[1]['status']??'')!=='INVALID_OR_UNAVAILABLE_PIN')
    throw new RuntimeException('PIN_REUSE_NOT_REJECTED');
$punchEventUuid=$uuid4();$temporaryPunch=[
    'event_uuid'=>$punchEventUuid,'external_worker_reference'=>'synthetic-worker-1',
    'source_timestamp'=>gmdate('Y-m-d\\TH:i:s\\Z'),'source_timezone'=>'UTC','capture_method'=>'TEMPORARY_CODE',
    'metadata'=>['request_uuid'=>$pinRequestUuid,'validation_uuid'=>$validationUuid],
];
[$punchStatus,$punchReply]=$apiHttp('/api/v2/punch-events',$temporaryPunch,$deviceHeaders);
$linked=$db->query("SELECT punch_binding_state,linked_punch_event_uuid FROM op_rh_v2_solicitudes_acceso_temporal WHERE request_uuid='".$db->real_escape_string($pinRequestUuid)."'")->fetch_assoc();
$rawPunch=$db->query("SELECT metodo_captura,event_uuid,id_personal_resuelto FROM op_rh_v2_marcaciones_crudas WHERE event_uuid='".$db->real_escape_string($punchEventUuid)."'")->fetch_assoc();
if($punchStatus!==201||($punchReply['status']??'')!=='ACCEPTED'||!$linked||$linked['punch_binding_state']!=='LINKED'
    ||$linked['linked_punch_event_uuid']!==$punchEventUuid||!$rawPunch||(int)$rawPunch['id_personal_resuelto']!==990001)
    throw new RuntimeException('TEMPORARY_CODE_PUNCH_LINK_FAILED '.json_encode(['http'=>$punchStatus,'status'=>$punchReply['status']??null]));
echo "REAL_API_PIN_CONSUMED_TEMPORARY_PUNCH_LINKED\n";

// Consecutive generation in the same browser session works after the first
// authorization has been consumed; never print either plaintext PIN.
$secondRequestUuid=$uuid4();[$secondPin,$secondRequest]=$issuePin($secondRequestUuid,$cookie,$csrf);
if($secondRequest!==$secondRequestUuid||!preg_match('/\A[0-9]{6}\z/D',$secondPin))throw new RuntimeException('CONSECUTIVE_PIN_ISSUE_FAILED');
$historyQuery=http_build_query(['draw'=>1,'start'=>0,'length'=>25,'table'=>'attendance','workplace_id'=>$station,
    'history_status'=>'','history_search'=>'','history_worker_id'=>'990001','history_from'=>'','history_to'=>'',
    'search'=>['value'=>'','regex'=>'false'],'order'=>[['column'=>3,'dir'=>'desc']]]);
[$historyStatus,$historyBody]=portalHttp($base.'/acceso-temporal?'.$historyQuery,'GET',null,['Cookie: '.$cookie]);
$pinHistory=json_decode($historyBody,true);
if($historyStatus!==200||(int)($pinHistory['recordsTotal']??0)<2||count($pinHistory['data']??[])<2)
    throw new RuntimeException('PORTAL3_PIN_HISTORY_NOT_UPDATED '.json_encode(['http'=>$historyStatus,'total'=>$pinHistory['recordsTotal']??null]));
$historyHasUsed=false;foreach($pinHistory['data'] as $row)if(($row['status_display']['label']??'')==='Utilizado')$historyHasUsed=true;
if(!$historyHasUsed)throw new RuntimeException('PORTAL3_PIN_HISTORY_USED_STATUS_MISSING');
echo "PORTAL3_PIN_CONSECUTIVE_ISSUANCE_AND_HISTORY_PASS\n";

// Exercise the actual history action and the API validator against the same
// disposable database; never print the synthetic PIN or session credentials.
$activeAction=null;$usedAction=null;
foreach($pinHistory['data'] as $row){
    if(str_contains((string)($row['actions_html']??''),$secondRequestUuid))$activeAction=$row['actions_html'];
    if(($row['status_display']['label']??'')==='Utilizado')$usedAction=$row['actions_html']??null;
}
if(!is_string($activeAction)||!str_contains($activeAction,'data-temporary-pin-cancel')||!str_contains($activeAction,'Cancelar PIN')
    ||str_contains($activeAction,'dropdown')||str_contains($activeAction,'checkbox')||$usedAction!=='—')
    throw new RuntimeException('PIN_CANCEL_HISTORY_ACTIONS_FAILED');
$cancelPath=$base.'/acceso-temporal/'.$secondRequestUuid.'/cancel';
$pinState=static function()use($db,$secondRequestUuid):array{return $db->query("SELECT status,pin_lookup_hmac FROM op_rh_v2_solicitudes_acceso_temporal WHERE request_uuid='".$db->real_escape_string($secondRequestUuid)."'")->fetch_assoc()?:[];};
$cancelValues=['workplace_id'=>$station,'history_cancel'=>'1','history_status'=>'AUTHORIZED','history_worker_id'=>'990001','confirm_action'=>'1','_csrf_token'=>$csrf];
$badCsrf=$cancelValues;$badCsrf['_csrf_token']='invalid';
[$badCsrfCookie]=$loginFixture(990001);
[$badCsrfStatus]=$portalForm($cancelPath,$badCsrf,$badCsrfCookie,'invalid');
if(!in_array($badCsrfStatus,[302,303,403,419,422],true)||($pinState()['status']??'')!=='AUTHORIZED')throw new RuntimeException('PIN_CANCEL_CSRF_NOT_REJECTED http='.$badCsrfStatus);
$badStation=$cancelValues;$badStation['workplace_id']=999999;
[$badStationStatus]=$portalForm($cancelPath,$badStation,$cookie,$csrf);
if(!in_array($badStationStatus,[302,303,403],true)||($pinState()['status']??'')!=='AUTHORIZED')throw new RuntimeException('PIN_CANCEL_STATION_NOT_REJECTED http='.$badStationStatus);
$withoutPermission=$cancelValues;$withoutPermission['_csrf_token']=$directorCsrf;
[$noPermissionStatus]=$portalForm($cancelPath,$withoutPermission,$directorCookie,$directorCsrf);
if(!in_array($noPermissionStatus,[302,303,403],true)||($pinState()['status']??'')!=='AUTHORIZED')throw new RuntimeException('PIN_CANCEL_PERMISSION_NOT_REJECTED http='.$noPermissionStatus);
$missingConfirm=$cancelValues;unset($missingConfirm['confirm_action']);
[$missingConfirmStatus]=$portalForm($cancelPath,$missingConfirm,$cookie,$csrf);
if(!in_array($missingConfirmStatus,[302,303],true)||($pinState()['status']??'')!=='AUTHORIZED')throw new RuntimeException('PIN_CANCEL_CONFIRMATION_NOT_REQUIRED');
[$cancelStatus,,$cancelHeaders]=$portalForm($cancelPath,$cancelValues,$cookie,$csrf);
$location='';foreach($cancelHeaders as $header)if(stripos($header,'Location:')===0)$location=trim(substr($header,9));
if(!in_array($cancelStatus,[302,303],true)||!str_contains($location,'history_status=AUTHORIZED')||!str_contains($location,'history_worker_id=990001')
    ||($pinState()['status']??'')!=='CANCELLED'||($pinState()['pin_lookup_hmac']??null)!==null)
    throw new RuntimeException('PIN_CANCEL_PERSISTENCE_OR_FILTERS_FAILED');
[$cancelPageStatus,$cancelPage]=portalHttp($location,'GET',null,['Cookie: '.$cookie]);
if($cancelPageStatus!==200||!str_contains($cancelPage,'La solicitud fue cancelada.'))throw new RuntimeException('PIN_CANCEL_FEEDBACK_FAILED');
[$cancelHistoryStatus,$cancelHistoryBody]=portalHttp($base.'/acceso-temporal?'.$historyQuery,'GET',null,['Cookie: '.$cookie]);
$cancelHistory=json_decode($cancelHistoryBody,true);$cancelledVisible=false;
foreach($cancelHistory['data']??[] as $row)if(($row['status_display']['label']??'')==='Cancelado'&&($row['actions_html']??null)==='—')$cancelledVisible=true;
if($cancelHistoryStatus!==200||!$cancelledVisible)throw new RuntimeException('PIN_CANCEL_HISTORY_READBACK_FAILED');
[$reloadStatus,$reloadHtml]=portalHttp($base.'/acceso-temporal?'.http_build_query(['workplace_id'=>$station]),'GET',null,['Cookie: '.$cookie]);
if($reloadStatus!==200||!str_contains($reloadHtml,'Cancelado'))throw new RuntimeException('PIN_CANCEL_RELOAD_NOT_PERSISTED');
$cancelledValidation=$apiHttp('/api/v2/temporary-access/validate',['temporary_pin'=>$secondPin,'validation_uuid'=>$uuid4()],$deviceHeaders);
if($cancelledValidation[0]!==400||($cancelledValidation[1]['status']??'')!=='INVALID_OR_UNAVAILABLE_PIN')throw new RuntimeException('CANCELLED_PIN_ACCEPTED_BY_API');
echo "PIN_CANCEL_HTTP_CSRF_SCOPE_CONFIRMATION_READBACK_API_REJECTION_PASS\n";

// Comodines are a mandatory E2E assertion. The isolated fixture must contain
// an effective, canonically authorized coverage and its API-produced J1/J2;
// a schedule row or a visual-only coverage badge does not satisfy this check.
$coverageWeekdayNames=['LUNES','MARTES','MIERCOLES','JUEVES','VIERNES','SABADO','DOMINGO'];
$coverageMembership=(int)$db->query("SELECT id FROM op_rh_personal_localidad_version WHERE worker_id=990008 AND workplace_id=$station ORDER BY id DESC LIMIT 1")->fetch_assoc()['id'];
if($coverageMembership<1)throw new RuntimeException('COMODINES_HOME_MEMBERSHIP_MISSING');
$coverageNow=(new DateTimeImmutable('now',new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
$coverageUuid=$uuid4();$coverageHash=hash('sha256','coverage-fixture-'.$coverageUuid);$coverageFingerprint=hash('sha256','coverage-payload-'.$coverageUuid);
$db->query("INSERT INTO op_rh_v2_localidades_zonas_horarias(id_localidad,timezone_iana,valido_desde) VALUES($coverageLocality,'UTC','2026-01-01')");
$db->query("INSERT INTO op_rh_v2_attendance_policy_versions(workplace_id,policy_version,effective_from_local_date,timezone_id,retardo_tolerance_minutes,incidence_deadline_days,actor_portal_user_id,source,idempotency_key,early_entry_allowed_minutes,duplicate_punch_window_minutes,exit_priority_window_minutes) VALUES($coverageLocality,1,'2026-11-01','UTC',5,1,990002,'TEST','synthetic-coverage-e2e',10,5,60)");
$db->query("INSERT INTO op_rh_v2_turnos_plantillas(clave,version,nombre,tipo_turno) VALUES('F05-COVERAGE',1,'Synthetic F05 coverage','REGULAR')");$coverageTemplate=(int)$db->insert_id;
$db->query("INSERT INTO op_rh_v2_turnos_segmentos(id_plantilla,ordinal,tipo_segmento,hora_inicio_local,hora_fin_local,dia_offset_inicio,dia_offset_fin) VALUES($coverageTemplate,1,'WORK','08:00:00','09:00:00',0,0)");
$coverageSchedule=[];
foreach($coverageWeekdayNames as $coverageDay){$isCoverageWorkday=$coverageDay==='VIERNES';$coverageSchedule[]=[
    'dia_semana'=>$coverageDay,'tipo'=>$isCoverageWorkday?'WORK':'DAY_OFF',
    'id_plantilla'=>$isCoverageWorkday?$coverageTemplate:null,
    'version_plantilla'=>$isCoverageWorkday?1:null,
];}
$coverageScheduleJson=$db->real_escape_string(json_encode($coverageSchedule,JSON_THROW_ON_ERROR));
$coverageUuidSql=$db->real_escape_string($coverageUuid);
$db->query("INSERT INTO op_rh_v2_worker_workplace_coverage_versions(coverage_uuid,revision_no,id_personal,id_home_workplace,id_home_membership_version,id_coverage_workplace,id_home_physical_station,id_coverage_physical_station,fecha_desde_local,fecha_hasta_local_exclusiva,timezone_iana,proposed_schedule_json,status,requested_by_usuario_id,requested_at_utc,approved_by_usuario_id,approved_at_utc,transition_actor_usuario_id,transition_action,motivo_solicitud,idempotency_key_hash,payload_fingerprint,recorded_at_utc) VALUES('$coverageUuidSql',1,990008,$station,$coverageMembership,$coverageLocality,$physical,$coveragePhysical,'$coverageWeekStart','$coverageWeekEnd','UTC','$coverageScheduleJson','AUTHORIZED',990002,'$coverageNow',990002,'$coverageNow',990002,'AUTHORIZE','Cobertura sintética E2E','$coverageHash','$coverageFingerprint','$coverageNow')");
$coverageRevisionId=(int)$db->insert_id;
foreach($coverageSchedule as $coverageAssignmentIndex=>$coverageEntry){
    $coverageAssignmentDay=$db->real_escape_string($coverageEntry['dia_semana']);
    $coverageAssignmentTemplate=$coverageEntry['id_plantilla']===null?'NULL':(string)$coverageEntry['id_plantilla'];
    $coverageAssignmentIdUser=990002;
    $db->query("INSERT INTO op_rh_v2_turnos_asignaciones(id_personal,id_estacion,id_plantilla,tipo_asignacion,dia_semana,valido_desde,valido_hasta,es_activo,creado_por_usuario_id,id_cobertura_version) VALUES(990008,$coverageLocality,$coverageAssignmentTemplate,'TEMPORAL','$coverageAssignmentDay','$coverageWeekStart','$coverageWeekEnd',1,$coverageAssignmentIdUser,$coverageRevisionId)");
    $coverageAssignmentId=(int)$db->insert_id;
    $coverageAssignmentDetails=$db->real_escape_string(json_encode([
        'coverage_revision_id'=>$coverageRevisionId,'coverage_uuid'=>$coverageUuid,
        'assignment_id'=>$coverageAssignmentId,'source'=>'WORKPLACE_COVERAGE',
    ],JSON_THROW_ON_ERROR));
    $coverageAuditVersion=$coverageEntry['id_plantilla']===null?'NULL':'1';
    $db->query("INSERT INTO op_rh_v2_turnos_audit_log(entity_type,entity_id,operacion,id_usuario_actor,id_estacion,id_personal,tipo_asignacion,valido_desde,valido_hasta,id_plantilla,version_plantilla,detalle_json,recorded_at_utc) VALUES('WORKPLACE_COVERAGE',$coverageRevisionId,'COVERAGE_ASSIGN',990002,$coverageLocality,990008,'TEMPORAL','$coverageWeekStart','$coverageWeekEnd',$coverageAssignmentTemplate,$coverageAuditVersion,'$coverageAssignmentDetails','$coverageNow')");
}
$coverageFrom="$coverageDate 04:00:00";$coverageTo="$coverageDate 12:00:00";
$coverageEvidence=evidence($service,$db,$coveragePhysical,$coverageFrom,$coverageTo,'COMODINES');
$coverageDevice=(int)$coverageEvidence['device'];$coverageDeviceUuid='SYNTH_COMODINES';$coverageDeviceGeneration='GEN_COMODINES';
$coverageCredentialKey='T09-COMODINES-CREDENTIAL';$coverageCredentialSecret=bin2hex(random_bytes(24));
$coverageCredentialHash=password_hash($coverageCredentialSecret,PASSWORD_BCRYPT);$coverageCreatedAt=gmdate('Y-m-d H:i:s');
$coverageCredential=$db->prepare("INSERT INTO op_rh_v2_dispositivo_credenciales(id_dispositivo,credential_key,secret_hash,valido_desde,valido_hasta,estado,creado_at) VALUES(?,?,?,'2020-01-01',NULL,'ACTIVE',?)");
$coverageCredential->bind_param('isss',$coverageDevice,$coverageCredentialKey,$coverageCredentialHash,$coverageCreatedAt);$coverageCredential->execute();$coverageCredential->close();
$db->query("UPDATE op_rh_v2_dispositivos SET timezone='UTC' WHERE id=$coverageDevice");
$db->query("INSERT INTO op_rh_v2_dispositivo_identidad_personal(id_dispositivo,referencia_externa_personal,id_personal,valido_desde,valido_hasta,es_activo) VALUES($coverageDevice,'synthetic-comodines-worker',990008,'2020-01-01',NULL,1)");
// Keep the effective-coverage journey deliberately late against its persisted
// 08:00 schedule so the canonical API M11 batch and Portal3 read are exercised
// together, using the same authorized coverage revision and J1/J2 rows.
ingestT09ForDate(1,$coverageDate,$coverageDeviceUuid,$coverageCredentialKey,$coverageCredentialSecret,$coverageDeviceGeneration,'T09-COMODINES',true,'synthetic-comodines-worker',$coverageDate.'T08:10:00Z');
ingestT09ForDate(2,$coverageDate,$coverageDeviceUuid,$coverageCredentialKey,$coverageCredentialSecret,$coverageDeviceGeneration,'T09-COMODINES',false,'synthetic-comodines-worker',$coverageDate.'T09:00:00Z');
$coverageScopeJson=$db->real_escape_string(json_encode([$physical,$coveragePhysical],JSON_THROW_ON_ERROR));
$db->query("INSERT INTO tb_modulos_config(modulo_key,tipo,estaciones_soportadas,tipo_departamento,allow_all,activo) VALUES('biometricos','stations_only','$coverageScopeJson','localidades',0,1)");
$policyEffectiveDate=(new DateTimeImmutable('now',new DateTimeZone('America/Mexico_City')))->modify('+3 days')->format('Y-m-d');
$policyIdempotencyKey='portal3-m11-e2e-'.str_replace('-','',$policyEffectiveDate);
$policyPost=[
    'workplace_id'=>$station,'effective_from_local_date'=>$policyEffectiveDate,
    'retardo_tolerance_minutes'=>'20','possible_absence_threshold_minutes'=>'45',
    'incidence_deadline_days'=>'3','early_entry_allowed_minutes'=>'3',
    'duplicate_punch_window_minutes'=>'6','exit_priority_window_minutes'=>'80',
    'confirm_policy'=>'1','idempotency_key'=>$policyIdempotencyKey,'_csrf_token'=>$csrf,
];
[$policyHttp,$policyBody]=portalHttp(
    $base.'/configuracion/politica-asistencia','POST',http_build_query($policyPost,'','&',PHP_QUERY_RFC3986),
    ['Cookie: '.$cookie,'Content-Type: application/x-www-form-urlencoded','Accept: application/json','X-CSRF-TOKEN: '.$csrf]
);
$policyResponse=json_decode($policyBody,true);
$policyRecord=is_array($policyResponse['policy']??null)?$policyResponse['policy']:[];
$safePolicyKey=$db->real_escape_string($policyIdempotencyKey);
$policySql=$db->query("SELECT id,workplace_id,policy_version,effective_from_local_date,timezone_id,retardo_tolerance_minutes,incidence_deadline_days,possible_absence_threshold_minutes,early_entry_allowed_minutes,duplicate_punch_window_minutes,exit_priority_window_minutes,actor_portal_user_id,source,idempotency_key FROM op_rh_v2_attendance_policy_versions WHERE workplace_id=$station AND idempotency_key='$safePolicyKey' LIMIT 1")->fetch_assoc();
if($policyHttp!==200||($policyResponse['ok']??false)!==true||(int)($policyRecord['possible_absence_threshold_minutes']??0)!==45
    ||(int)($policyRecord['retardo_tolerance_minutes']??-1)!==20||(int)($policyRecord['incidence_deadline_days']??-1)!==3
    ||!$policySql||(int)$policySql['actor_portal_user_id']!==990001||$policySql['source']!=='PORTAL3_ADMIN'
    ||(int)$policySql['possible_absence_threshold_minutes']!==45||$policySql['effective_from_local_date']!==$policyEffectiveDate
    ||(int)$policySql['early_entry_allowed_minutes']!==3||(int)$policySql['duplicate_punch_window_minutes']!==6||(int)$policySql['exit_priority_window_minutes']!==80)
    throw new RuntimeException('M11_PORTAL_ROUTE_POLICY_WRITE_READBACK_FAILED '.json_encode(['http'=>$policyHttp,'response'=>$policyResponse,'sql'=>$policySql]));
echo 'M11_PORTAL_ROUTE_POLICY_WRITE_READBACK_PASS '.json_encode(['http'=>$policyHttp,'workplace'=>$station,'policy_version'=>(int)$policySql['policy_version'],'effective_date'=>$policyEffectiveDate,'tolerance'=>20,'threshold'=>45,'incidence_deadline'=>3,'source'=>$policySql['source'],'actor'=>(int)$policySql['actor_portal_user_id']]).PHP_EOL;
[$policyPageHttp,$policyPage]=portalHttp(
    $base.'/configuracion?'.http_build_query(['workplace_id'=>$station]),'GET',null,['Cookie: '.$cookie]
);
$policyPageDecoded=html_entity_decode($policyPage,ENT_QUOTES|ENT_HTML5,'UTF-8');
if($policyPageHttp!==200||!str_contains($policyPage,'Umbral de posible falta')
    ||!str_contains($policyPageDecoded,'"possible_absence_threshold_minutes":45')
    ||!str_contains($policyPageDecoded,$policyEffectiveDate))
    throw new RuntimeException('M11_PORTAL_CONFIGURATION_HTTP_READBACK_FAILED '.json_encode(['http'=>$policyPageHttp,'threshold_label'=>str_contains($policyPage,'Umbral de posible falta'),'scheduled_policy_readback'=>str_contains($policyPageDecoded,'"possible_absence_threshold_minutes":45')]));
echo 'M11_PORTAL_CONFIGURATION_HTTP_READBACK_PASS '.json_encode(['http'=>$policyPageHttp,'threshold'=>45,'effective_date'=>$policyEffectiveDate]).PHP_EOL;
$outOfScopePolicyPost=$policyPost;
$outOfScopePolicyPost['workplace_id']=$coverageLocality;
$outOfScopePolicyPost['idempotency_key']=$policyIdempotencyKey.'-out-of-scope';
[$outOfScopePolicyHttp,$outOfScopePolicyBody]=portalHttp(
    $base.'/configuracion/politica-asistencia','POST',http_build_query($outOfScopePolicyPost,'','&',PHP_QUERY_RFC3986),
    ['Cookie: '.$cookie,'Content-Type: application/x-www-form-urlencoded','Accept: application/json','X-CSRF-TOKEN: '.$csrf]
);
$outOfScopePolicy=json_decode($outOfScopePolicyBody,true);
if($outOfScopePolicyHttp!==403||($outOfScopePolicy['code']??'')!=='permission_denied')
    throw new RuntimeException('M11_PORTAL_POLICY_OUT_OF_SCOPE_NOT_REJECTED '.json_encode(['http'=>$outOfScopePolicyHttp,'body'=>$outOfScopePolicy]));
$outOfScopeKey=$db->real_escape_string($outOfScopePolicyPost['idempotency_key']);
if((int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_attendance_policy_versions WHERE idempotency_key='$outOfScopeKey'")->fetch_assoc()['n']!==0)
    throw new RuntimeException('M11_OUT_OF_SCOPE_POLICY_WROTE_ROW');
echo 'M11_PORTAL_POLICY_OUT_OF_SCOPE_REJECTED_PASS '.json_encode(['http'=>$outOfScopePolicyHttp,'wrote'=>false]).PHP_EOL;
$csrfPolicy=$policyPost;unset($csrfPolicy['_csrf_token']);$csrfPolicy['idempotency_key']=$policyIdempotencyKey.'-csrf';
[$csrfPolicyHttp]=portalHttp($base.'/configuracion/politica-asistencia','POST',http_build_query($csrfPolicy,'','&',PHP_QUERY_RFC3986),['Cookie: '.$cookie,'Content-Type: application/x-www-form-urlencoded','Accept: application/json']);
if($csrfPolicyHttp!==419)throw new RuntimeException('M11_POLICY_CSRF_NOT_REJECTED '.json_encode(['http'=>$csrfPolicyHttp]));
echo "M11_POLICY_CSRF_REJECTED_PASS\n";
$db->query("INSERT INTO op_rh_v2_permission_grants(permission_key,principal_type,principal_id,active,granted,reason,source_task) VALUES('checador.configuracion.retardo_incidencias.editar','USER',990002,1,0,'synthetic explicit denial','e2e')");
$directorPolicy=$policyPost;$directorPolicy['idempotency_key']=$policyIdempotencyKey.'-director';$directorPolicy['_csrf_token']=$directorCsrf;
$directorPolicy['effective_from_local_date']=(new DateTimeImmutable($policyEffectiveDate))->modify('+1 day')->format('Y-m-d');
[$directorDeniedHttp]=portalHttp($base.'/configuracion/politica-asistencia','POST',http_build_query($directorPolicy,'','&',PHP_QUERY_RFC3986),['Cookie: '.$directorCookie,'Content-Type: application/x-www-form-urlencoded','Accept: application/json','X-CSRF-TOKEN: '.$directorCsrf]);
if($directorDeniedHttp!==403)throw new RuntimeException('M11_POLICY_EDIT_DENIAL_FAILED '.json_encode(['http'=>$directorDeniedHttp]));
$db->query("UPDATE op_rh_v2_permission_grants SET granted=1 WHERE permission_key='checador.configuracion.retardo_incidencias.editar' AND principal_type='USER' AND principal_id=990002");
$db->query("INSERT INTO op_rh_v2_permission_grants(permission_key,principal_type,principal_id,active,granted,reason,source_task) VALUES('checador.configuracion.leer','USER',990002,1,1,'synthetic direction read','e2e')");
[$directorPolicyHttp,$directorPolicyBody]=portalHttp($base.'/configuracion/politica-asistencia','POST',http_build_query($directorPolicy,'','&',PHP_QUERY_RFC3986),['Cookie: '.$directorCookie,'Content-Type: application/x-www-form-urlencoded','Accept: application/json','X-CSRF-TOKEN: '.$directorCsrf]);
$directorPolicyData=json_decode($directorPolicyBody,true);
if($directorPolicyHttp!==200||($directorPolicyData['ok']??false)!==true||(int)($directorPolicyData['policy']['actor_portal_user_id']??0)!==990002)throw new RuntimeException('M11_POLICY_DIRECTOR_WRITE_FAILED '.json_encode(['http'=>$directorPolicyHttp,'body'=>$directorPolicyData]));
echo 'M11_POLICY_DIRECTOR_AND_DENIAL_PASS '.json_encode(['denied_http'=>$directorDeniedHttp,'authorized_http'=>$directorPolicyHttp]).PHP_EOL;
[$cookie,$csrf]=$loginFixture(990001);
$servicePhysicalScope='[1,2,3,4,5,6,7,8,14]';
$db->query("INSERT INTO tb_modulos_config(modulo_key,tipo,tipo_departamento,estaciones_soportadas,allow_all,activo) VALUES('checador_journey_service','stations_only','localidades','$servicePhysicalScope',0,1)");
$db->query("INSERT INTO op_rh_v2_permission_grants(permission_key,principal_type,principal_id,granted,active,reason,source_task,valid_from_utc,valid_until_utc) VALUES('checador.comodines.leer','SERVICE',1,1,1,'Synthetic E2E read-only service scope','PORTAL3_E2E_M11_COMODINES',UTC_TIMESTAMP(6)-INTERVAL 1 DAY,UTC_TIMESTAMP(6)+INTERVAL 1 DAY)");
$db->query("INSERT INTO op_rh_v2_permission_grants(permission_key,principal_type,principal_id,granted,active,reason,source_task) VALUES('checador.comodines.leer','USER',990002,1,1,'Dirección autorizada para lectura de cobertura sintética','PORTAL3_E2E')");
$coverageM11ServiceContext=['principal_type'=>'SERVICE','service_id'=>'journey-local','system_uid'=>posix_geteuid(),'stations'=>[$station,$coverageLocality]];
$serviceGrantAuth=WorkplaceCoverageAuthorizationService::authorizeService($db,$coverageM11ServiceContext,WorkplaceCoveragePolicy::READ,$station,$coverageLocality);
if(empty($serviceGrantAuth['success']))throw new RuntimeException('COMODINES_SERVICE_AUTHORIZATION_FAILED '.json_encode($serviceGrantAuth));
$assertServiceDenied=static function(string $label,array $context,int $home,int $destination,string $expected)use($db):void{
    $result=WorkplaceCoverageAuthorizationService::authorizeService($db,$context,WorkplaceCoveragePolicy::READ,$home,$destination);
    if(!empty($result['success'])||($result['status']??null)!==$expected)throw new RuntimeException('COMODINES_SERVICE_NEGATIVE_CASE_FAILED '.$label.' '.json_encode($result));
    echo 'COMODINES_SERVICE_NEGATIVE_PASS '.json_encode(['case'=>$label,'status'=>$result['status']]).PHP_EOL;
};
$db->begin_transaction();
$db->query("DELETE FROM op_rh_v2_permission_grants WHERE permission_key='checador.comodines.leer' AND principal_type='SERVICE' AND principal_id=1");
$assertServiceDenied('grant_absent',$coverageM11ServiceContext,$station,$coverageLocality,'SERVICE_GRANT_DENIED');
$db->rollback();
$db->begin_transaction();
$db->query("UPDATE op_rh_v2_permission_grants SET valid_until_utc=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE permission_key='checador.comodines.leer' AND principal_type='SERVICE' AND principal_id=1");
$assertServiceDenied('grant_expired',$coverageM11ServiceContext,$station,$coverageLocality,'SERVICE_GRANT_DENIED');
$db->rollback();
$originOutOfScope=$coverageM11ServiceContext;$originOutOfScope['stations']=[$coverageLocality];
$assertServiceDenied('origin_out_of_scope',$originOutOfScope,$station,$coverageLocality,'STATION_SCOPE_DENIED');
$destinationOutOfScope=$coverageM11ServiceContext;$destinationOutOfScope['stations']=[$station];
$assertServiceDenied('destination_out_of_scope',$destinationOutOfScope,$station,$coverageLocality,'STATION_SCOPE_DENIED');
$oldE2eFlag=getenv('CHECADOR_E2E_ISOLATED');putenv('CHECADOR_E2E_ISOLATED=0');
try{$assertServiceDenied('e2e_profile_disabled',$coverageM11ServiceContext,$station,$coverageLocality,'SERVICE_IDENTITY_DENIED');}
finally{putenv('CHECADOR_E2E_ISOLATED='.(is_string($oldE2eFlag)?$oldE2eFlag:'1'));}
$operationalServiceContext=$coverageM11ServiceContext;$operationalServiceContext['service_id']='journey-preprod';$operationalServiceContext['preprod_verified']=true;
$assertServiceDenied('operational_service_identity_used_as_fixture',$operationalServiceContext,$station,$coverageLocality,'SERVICE_IDENTITY_DENIED');
$operationalSchemaIdentity=$db->query('SELECT DATABASE() db,@@datadir datadir,@@socket socket,@@port port,@@server_id server_id,@@hostname hostname,@@pid_file pid_file')->fetch_assoc();
$operationalSchemaIdentity['db']='bd_admongas';$operationalSchemaRejected=false;
try{TestMariaDbIsolationGuard::assertServerIdentity($operationalSchemaIdentity,$socket);}
catch(RuntimeException $exception){$operationalSchemaRejected=$exception->getMessage()==='TEST_GUARD_INSTANCE_IDENTITY_INVALID';}
if(!$operationalSchemaRejected)throw new RuntimeException('OPERATIONAL_SCHEMA_IDENTITY_ACCEPTED_AS_E2E_FIXTURE');
echo "COMODINES_SERVICE_AUTHORIZATION_PASS\n";
$coverageDateSql=$db->real_escape_string($coverageDate);
$coverageM11ConfigPath=$root.'/tmp/coverage-m11-service.json';
$coverageM11Config=[
    'environment'=>'development','service_id'=>'journey-local','system_uid'=>posix_geteuid(),
    'stations'=>[$station,$coverageLocality],'execution_enabled'=>true,'batch_execution_enabled'=>true,
    'batch_from_local_date'=>$coverageDate,'automatic_lateness_from_local_date'=>$coverageDate,
];
if(file_exists($coverageM11ConfigPath)||is_link($coverageM11ConfigPath)
    ||file_put_contents($coverageM11ConfigPath,json_encode($coverageM11Config,JSON_THROW_ON_ERROR))===false
    ||!chmod($coverageM11ConfigPath,0600)||fileowner($coverageM11ConfigPath)!==posix_geteuid()||(fileperms($coverageM11ConfigPath)&0077)!==0)
    throw new RuntimeException('COMODINES_SERVICE_CONFIG_NOT_PRIVATE');
$coverageM11ClockSource=realpath(getenv('E2E_API_ROOT').'/tests/fixtures/checador_m11_test_clock.c');
$coverageM11ClockLibrary=$root.'/tmp/checador-m11-test-clock.so';
if($coverageM11ClockSource===false)throw new RuntimeException('COMODINES_M11_TEST_CLOCK_SOURCE_MISSING');
$compileClock=proc_open(['cc','-shared','-fPIC','-O2','-o',$coverageM11ClockLibrary,$coverageM11ClockSource,'-ldl'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$clockPipes,getenv('E2E_API_ROOT'));
if(!is_resource($compileClock))throw new RuntimeException('COMODINES_M11_TEST_CLOCK_COMPILER_UNAVAILABLE');
fclose($clockPipes[0]);$clockCompileOut=stream_get_contents($clockPipes[1]);fclose($clockPipes[1]);$clockCompileErr=stream_get_contents($clockPipes[2]);fclose($clockPipes[2]);
if(proc_close($compileClock)!==0||!is_file($coverageM11ClockLibrary))throw new RuntimeException('COMODINES_M11_TEST_CLOCK_COMPILE_FAILED '.trim($clockCompileOut.' '.$clockCompileErr));
$coverageRunBatchAt=static function(int $epoch)use($socket,$coverageM11ConfigPath,$coverageM11ClockLibrary):array{
    $environment=getenv();if(!is_array($environment))throw new RuntimeException('COMODINES_M11_CHILD_ENV_UNAVAILABLE');
    $environment['LD_PRELOAD']=$coverageM11ClockLibrary;$environment['CHECADOR_TEST_CLOCK_EPOCH']=(string)$epoch;
    $args=[PHP_BINARY,'-n','-d','extension=mysqlnd','-d','extension=mysqli','-d','extension=posix','-d','mysqli.default_socket='.$socket,
        getenv('E2E_API_ROOT').'/scripts/journey_processor.php','--batch-execute','--config='.$coverageM11ConfigPath];
    $process=proc_open($args,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,getenv('E2E_API_ROOT'),$environment);
    if(!is_resource($process))throw new RuntimeException('COMODINES_M11_BATCH_START_FAILED');
    fclose($pipes[0]);$stdout=stream_get_contents($pipes[1]);fclose($pipes[1]);$stderr=stream_get_contents($pipes[2]);fclose($pipes[2]);
    $exit=proc_close($process);$data=json_decode($stdout,true);
    if(!is_array($data))throw new RuntimeException('COMODINES_M11_BATCH_INVALID_JSON '.trim($stderr.' '.$stdout));
    return ['exit'=>$exit,'data'=>$data,'stdout'=>trim($stdout),'stderr'=>trim($stderr)];
};
// I02/I03: a policy created through the real Portal3 and API route is used by
// the canonical API batch, with the API's test clock confined to its child process.
$m11Worker=990013;$m11Date=$policyEffectiveDate;
$m11Weekday=['LUNES','MARTES','MIERCOLES','JUEVES','VIERNES','SABADO','DOMINGO'][(int)(new DateTimeImmutable($m11Date,new DateTimeZone('UTC')))->format('N')-1];
$db->query("INSERT INTO op_rh_personal(id,no_colaborador,id_estacion,nombre_completo,estado) VALUES($m11Worker,$m11Worker,$station,'Synthetic M11 temporal worker',1)");
$db->query("INSERT INTO op_rh_personal_localidad_version(worker_id,workplace_id,valid_from_utc,recorded_at_utc) VALUES($m11Worker,$station,'2026-01-01 00:00:00','2026-01-01 00:00:00')");
$db->query("INSERT INTO op_rh_v2_turnos_plantillas(clave,version,nombre,tipo_turno) VALUES('M11-E2E',1,'Synthetic M11 temporal','REGULAR')");$m11Template=(int)$db->insert_id;
$db->query("INSERT INTO op_rh_v2_turnos_segmentos(id_plantilla,ordinal,tipo_segmento,hora_inicio_local,hora_fin_local,dia_offset_inicio,dia_offset_fin) VALUES($m11Template,1,'WORK','06:00:00','14:00:00',0,0)");
$db->query("INSERT INTO op_rh_v2_turnos_asignaciones(id_personal,id_estacion,id_plantilla,tipo_asignacion,dia_semana,valido_desde,es_activo) VALUES($m11Worker,$station,$m11Template,'HABITUAL','$m11Weekday','$m11Date',1)");
$runM11Temporal=static function(string $time,string $mode='run',string $source='-')use($coverageM11ClockLibrary,$socket,$m11Worker,$station,$m11Date,$device,$physical):array{
    $env=getenv();$env['LD_PRELOAD']=$coverageM11ClockLibrary;
    $env['CHECADOR_TEST_CLOCK_EPOCH']=(string)(new DateTimeImmutable($m11Date.' '.$time,new DateTimeZone('America/Mexico_City')))->getTimestamp();
    $args=[PHP_BINARY,'-d','mysqli.default_socket='.$socket,getenv('E2E_API_ROOT').'/tests/v2_m11_temporal_clock_worker.php',(string)$m11Worker,(string)$station,$m11Date,$mode,$source,'America/Mexico_City',(string)$device,(string)$physical];
    $proc=proc_open($args,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,getenv('E2E_API_ROOT'),$env);
    if(!is_resource($proc))throw new RuntimeException('I02_BATCH_START_FAILED');fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($proc);$data=json_decode($out,true);
    if($exit!==0||!is_array($data))throw new RuntimeException('I02_BATCH_FAILED '.json_encode(['exit'=>$exit,'stdout'=>$out,'stderr'=>$err]));return $data;
};
$readM11Temporal=static function()use($db,$m11Worker,$station,$m11Date):array{
    $d=$db->real_escape_string($m11Date);
    $row=$db->query("SELECT e.id,e.id_jornada_programada,e.id_calculo_jornada,e.id_politica_m11,e.tolerancia_retardo_segundos,e.umbral_posible_falta_segundos,e.estado_entrada_temporal,e.estado_retardo_automatico,e.estado_evaluacion,e.estado_revision_humana,e.id_marcacion_entrada,p.id AS pairing_id,p.estado_completitud_l2,c.estado_calculo FROM op_rh_v2_evaluaciones_administrativas e JOIN op_rh_v2_jornadas_programadas j ON j.id=e.id_jornada_programada JOIN op_rh_v2_calculos_jornada c ON c.id=e.id_calculo_jornada JOIN op_rh_v2_pareos_jornada p ON p.id=c.id_pareo_jornada WHERE j.id_personal=$m11Worker AND j.id_estacion=$station AND j.fecha_jornada_local='$d' ORDER BY e.revision_numero DESC,e.id DESC LIMIT 1")->fetch_assoc();
    if(!$row)throw new RuntimeException('I02_SQL_EVALUATION_MISSING');return $row;
};
$readM11Http=static function()use($base,$cookie,$csrf,$m11Date,$m11Worker):array{
    [$http,$body]=portalHttp($base.'/asistencia','POST',json_encode(['date'=>$m11Date,'worker_id'=>$m11Worker]),['Cookie: '.$cookie,'Content-Type: application/json','X-Requested-With: XMLHttpRequest','X-CSRF-TOKEN: '.$csrf]);
    $response=json_decode($body,true);$html=(string)($response['html']??'');preg_match('~<tr data-worker-id="'.$m11Worker.'">(.*?)</tr>~su',$html,$match);
    return ['http'=>$http,'success'=>$response['success']??false,'row'=>$match[1]??'','html'=>$html];
};
foreach([['06:00:00','ENTRADA_PENDIENTE','Entrada pendiente'],['06:21:00','ENTRADA_VENCIDA','Entrada vencida'],['06:45:00','POSIBLE_FALTA','Posible falta']] as [$time,$expected,$label]){
    $batch=$runM11Temporal($time);$sql=$readM11Temporal();$http=$readM11Http();
    if(($batch['batch']['automatic_lateness']['estado_entrada_temporal']??null)!==$expected||$sql['estado_entrada_temporal']!==$expected||(int)$sql['id_politica_m11']!==(int)$policySql['id']||(int)$sql['umbral_posible_falta_segundos']!==2700||$sql['estado_evaluacion']==='FALTA'||$sql['estado_completitud_l2']==='VERIFIED'||$http['http']!==200||!$http['success']||!str_contains($http['row'],$label))
        throw new RuntimeException('I02_TEMPORAL_TRANSITION_FAILED '.json_encode(['expected'=>$expected,'batch'=>$batch,'sql'=>$sql,'http'=>$http['http'],'row'=>strip_tags($http['row'])]));
    echo 'I02_SQL_HTTP_PASS '.json_encode(['state'=>$expected,'evaluation'=>$sql['id'],'http'=>$http['http']]).PHP_EOL;
}
$m11Evidence=evidence($service,$db,$physical,$m11Date.' 00:00:00',$m11Date.' 23:00:00','M11-RECOVERY',null,$m11Date.' 00:00:00');
$m11Device=(int)$m11Evidence['device'];$m11DeviceUuid='SYNTH_M11-RECOVERY';$m11Generation='GEN_M11-RECOVERY';$m11Key='M11-RECOVERY-CREDENTIAL';$m11Secret=bin2hex(random_bytes(24));$m11Hash=password_hash($m11Secret,PASSWORD_BCRYPT);
$m11Credential=$db->prepare("INSERT INTO op_rh_v2_dispositivo_credenciales(id_dispositivo,credential_key,secret_hash,valido_desde,valido_hasta,estado,creado_at) VALUES(?,?,?,'2020-01-01',NULL,'ACTIVE',?)");$m11Credential->bind_param('isss',$m11Device,$m11Key,$m11Hash,$now);$m11Credential->execute();$m11Credential->close();
$db->query("UPDATE op_rh_v2_dispositivos SET timezone='UTC' WHERE id=$m11Device");
$db->query("INSERT INTO op_rh_v2_dispositivo_identidad_personal(id_dispositivo,referencia_externa_personal,id_personal,valido_desde,valido_hasta,es_activo) VALUES($m11Device,'synthetic-m11-recovery',$m11Worker,'2026-01-01',NULL,1)");
$m11Source=(new DateTimeImmutable($m11Date.' 06:10:00',new DateTimeZone('America/Mexico_City')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s\\Z');
ingestT09ForDate(1,$m11Date,$m11DeviceUuid,$m11Key,$m11Secret,$m11Generation,'M11-RECOVERY',true,'synthetic-m11-recovery',$m11Source);
$m11Recovery=$runM11Temporal('06:50:00');$m11RecoverySql=$readM11Temporal();$m11RecoveryHttp=$readM11Http();$m11PunchId=(int)($m11RecoverySql['id_marcacion_entrada']??0);
$m11Punch=$db->query('SELECT id,event_uuid,source_timestamp_raw FROM op_rh_v2_marcaciones_crudas WHERE id='.$m11PunchId)->fetch_assoc();
$m11Replay=$runM11Temporal('06:50:00');$m11ReplaySql=$readM11Temporal();
$m11Count=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_marcaciones_crudas WHERE id_dispositivo=$m11Device AND event_uuid='M11-RECOVERY-1'")->fetch_assoc()['n'];
if(($m11Recovery['batch']['automatic_lateness']['estado_entrada_temporal']??null)!=='ENTRADA_RECONOCIDA'||$m11RecoverySql['estado_entrada_temporal']!=='ENTRADA_RECONOCIDA'||(int)$m11RecoverySql['id_marcacion_entrada']!==$m11PunchId||($m11Recovery['batch']['automatic_lateness']['indicacion_retardo_provisional']??null)!=='SIN_POSIBLE_RETARDO'||!$m11Punch||$m11Punch['event_uuid']!=='M11-RECOVERY-1'||$m11Punch['source_timestamp_raw']!==$m11Source||$m11RecoverySql['estado_evaluacion']==='FALTA'||$m11RecoveryHttp['http']!==200||!$m11RecoveryHttp['success']||str_contains($m11RecoveryHttp['row'],'Posible falta')||!str_contains($m11RecoveryHttp['row'],'06:10')||$m11Count!==1||($m11Replay['batch']['automatic_lateness']['is_existing']??false)!==true||$m11ReplaySql!==$m11RecoverySql)
    throw new RuntimeException('I03_RECOVERY_FAILED '.json_encode(['batch'=>$m11Recovery,'sql'=>$m11RecoverySql,'punch'=>$m11Punch,'http'=>$m11RecoveryHttp['http'],'row'=>strip_tags($m11RecoveryHttp['row']),'replay'=>$m11Replay,'count'=>$m11Count]));
echo 'I03_RECOVERY_SQL_HTTP_PASS '.json_encode(['punch_id'=>$m11PunchId,'uuid'=>$m11Punch['event_uuid'],'source'=>$m11Punch['source_timestamp_raw'],'http'=>$m11RecoveryHttp['http'],'count'=>$m11Count]).PHP_EOL;
$coverageOpenEpoch=strtotime($coverageDate.' 12:00:00 UTC');
$coverageOpenBatch=$coverageRunBatchAt($coverageOpenEpoch);
$coverageOpenResult=null;
foreach(($coverageOpenBatch['data']['results']??[]) as $candidate){
    $scope=$candidate['scope']??null;
    if(!is_array($scope))continue;
    if((int)($scope['worker']??0)===990008&&(int)($scope['station']??0)===$coverageLocality&&(string)($scope['date']??'')===$coverageDate){$coverageOpenResult=$candidate;break;}
}
$coverageOpenM11=$coverageOpenResult['automatic_lateness']??[];
if($coverageOpenBatch['exit']!==0||$coverageOpenResult===null||($coverageOpenResult['status']??null)!=='EXECUTED'
    ||($coverageOpenResult['level2']??null)!=='UNKNOWN'||($coverageOpenResult['level2_reason']??null)!=='WINDOW_OPEN'
    ||($coverageOpenM11['estado_retardo_automatico']??null)!=='PROVISIONAL'
    ||($coverageOpenM11['indicacion_retardo_provisional']??null)!=='POSIBLE_RETARDO')
    throw new RuntimeException('COMODINES_M11_PROVISIONAL_RETARDO_FAILED '.json_encode($coverageOpenBatch));
$coverageOpenReadback=$db->query("SELECT e.id,e.id_marcacion_entrada,e.id_politica_m11,e.tolerancia_retardo_segundos,e.estado_retardo_automatico,e.estado_revision_humana,
        c.estado_calculo,c.segundos_trabajados_totales,seg.delta_llegada_segundos
    FROM op_rh_v2_evaluaciones_administrativas e
    JOIN op_rh_v2_jornadas_programadas j ON j.id=e.id_jornada_programada
    JOIN op_rh_v2_calculos_jornada c ON c.id=e.id_calculo_jornada
    LEFT JOIN op_rh_v2_calculos_segmentos seg ON seg.id=e.id_calculo_segmento_entrada AND seg.id_calculo_jornada=c.id
    WHERE j.id_personal=990008 AND j.id_estacion=$coverageLocality AND j.fecha_jornada_local='$coverageDateSql'
    ORDER BY e.revision_numero DESC LIMIT 1")->fetch_assoc();
if(!$coverageOpenReadback||(string)$coverageOpenReadback['estado_retardo_automatico']!=='PROVISIONAL'
    ||(string)$coverageOpenReadback['estado_revision_humana']!=='PENDING_REVIEW'
    ||(int)$coverageOpenReadback['tolerancia_retardo_segundos']!==300||(int)$coverageOpenReadback['delta_llegada_segundos']!==600
    ||(int)$coverageOpenReadback['segundos_trabajados_totales']!==3000)
    throw new RuntimeException('COMODINES_M11_PROVISIONAL_SQL_READBACK_FAILED '.json_encode($coverageOpenReadback));
echo 'COMODINES_M11_POSSIBLE_RETARDO_PASS '.json_encode(['level2'=>$coverageOpenResult['level2'],'policy_id'=>$coverageOpenReadback['id_politica_m11'],'tolerance_seconds'=>(int)$coverageOpenReadback['tolerancia_retardo_segundos'],'delta_seconds'=>(int)$coverageOpenReadback['delta_llegada_segundos'],'worked_seconds'=>(int)$coverageOpenReadback['segundos_trabajados_totales']]).PHP_EOL;
$coverageTelemetryPayload=['application_running'=>true,'sdk_initialized'=>true,'sensor_connected'=>true,'capture_thread_alive'=>true,'queue_writable'=>true];
$coverageTelemetrySequence=(int)$db->query("SELECT COALESCE(MAX(telemetry_sequence),0)+1 n FROM op_rh_v2_dispositivo_telemetria WHERE id_dispositivo=$coverageDevice AND device_generation='$coverageDeviceGeneration'")->fetch_assoc()['n'];
$coverageTelemetryStep=max(1,(int)$coverageEvidence['max_gap']);$coverageTelemetryEnd=strtotime($coverageDate.' 13:00:00 UTC');
for($timestamp=$coverageOpenEpoch+$coverageTelemetryStep;$timestamp<=$coverageTelemetryEnd;$timestamp+=$coverageTelemetryStep){
    $time=gmdate('Y-m-d H:i:s',$timestamp);
    $accepted=$service->registrarTelemetria($db,$coverageDevice,$coverageDeviceGeneration,$coverageTelemetrySequence++,$time,100,'CONNECTED','SYNCED',$coverageTelemetryPayload,$time);
    if(empty($accepted['success']))throw new RuntimeException('COMODINES_M11_TELEMETRY_EXTENSION_FAILED '.json_encode($accepted));
}
if($timestamp-$coverageTelemetryStep<$coverageTelemetryEnd){
    $time=gmdate('Y-m-d H:i:s',$coverageTelemetryEnd);
    $accepted=$service->registrarTelemetria($db,$coverageDevice,$coverageDeviceGeneration,$coverageTelemetrySequence++,$time,100,'CONNECTED','SYNCED',$coverageTelemetryPayload,$time);
    if(empty($accepted['success']))throw new RuntimeException('COMODINES_M11_TELEMETRY_FINAL_SAMPLE_FAILED '.json_encode($accepted));
}
$coverageCloseBatch=$coverageRunBatchAt(strtotime($coverageDate.' 13:01:00 UTC'));
$coverageCloseResult=null;
foreach(($coverageCloseBatch['data']['results']??[]) as $candidate){
    $scope=$candidate['scope']??null;
    if(!is_array($scope))continue;
    if((int)($scope['worker']??0)===990008&&(int)($scope['station']??0)===$coverageLocality&&(string)($scope['date']??'')===$coverageDate){$coverageCloseResult=$candidate;break;}
}
$coverageM11Result=$coverageCloseResult['automatic_lateness']??[];
if($coverageCloseBatch['exit']!==0||$coverageCloseResult===null||($coverageCloseResult['status']??null)!=='EXECUTED'
    ||($coverageCloseResult['level2']??null)!=='VERIFIED'||($coverageM11Result['estado_retardo_automatico']??null)!=='RETARDO')
    throw new RuntimeException('COMODINES_M11_DEFINITIVE_RETARDO_FAILED '.json_encode($coverageCloseBatch));
echo 'COMODINES_M11_DEFINITIVE_BATCH_RESULT '.json_encode($coverageCloseResult).PHP_EOL;
$coverageExecution=['status'=>$coverageCloseResult['status'],'level2'=>$coverageCloseResult['level2']];
$coverageJourneyReadbackSql="SELECT j.id shift_id,j.id_personal worker_id,j.fecha_jornada_local,j.id_estacion effective_locality_id,
        cv.id_home_workplace origin_locality_id,cv.id_coverage_workplace coverage_locality_id,cv.id_coverage_physical_station physical_station_id,
        j.id_asignacion_origen,a.id_cobertura_version,p.id pairing_id,p.revision_numero p1_revision,p.estado_pareo,
        c.id calculation_id,c.id_pareo_jornada calculation_pairing_id,c.revision_numero p2_revision,c.estado_calculo,c.segundos_trabajados_totales,
        e.id evaluation_id,e.revision_numero evaluation_revision,e.id_calculo_jornada evaluation_calculation_id,
        e.estado_retardo_automatico,e.estado_revision_humana,e.id_marcacion_entrada,e.id_politica_m11,e.tolerancia_retardo_segundos,
        m.event_uuid entry_event_uuid,m.id_estacion_resuelta entry_physical_station_id,seg.delta_llegada_segundos,l2.window_level2_status
    FROM op_rh_v2_jornadas_programadas j
    JOIN op_rh_v2_pareos_jornada p ON p.id_jornada_programada=j.id AND p.revision_numero=(SELECT MAX(p2.revision_numero) FROM op_rh_v2_pareos_jornada p2 WHERE p2.id_jornada_programada=j.id)
    JOIN op_rh_v2_calculos_jornada c ON c.id_jornada_programada=j.id AND c.id_pareo_jornada=p.id
        AND c.revision_numero=(SELECT MAX(c2.revision_numero) FROM op_rh_v2_calculos_jornada c2 WHERE c2.id_jornada_programada=j.id AND c2.id_pareo_jornada=p.id)
    JOIN op_rh_v2_evaluaciones_administrativas e ON e.id_jornada_programada=j.id AND e.id_calculo_jornada=c.id
        AND e.revision_numero=(SELECT MAX(e2.revision_numero) FROM op_rh_v2_evaluaciones_administrativas e2 WHERE e2.id_jornada_programada=j.id AND e2.id_calculo_jornada=c.id)
    LEFT JOIN op_rh_v2_turnos_asignaciones a ON a.id=j.id_asignacion_origen
    LEFT JOIN op_rh_v2_worker_workplace_coverage_versions cv ON cv.id=a.id_cobertura_version
    LEFT JOIN op_rh_v2_marcaciones_crudas m ON m.id=e.id_marcacion_entrada
    LEFT JOIN op_rh_v2_calculos_segmentos seg ON seg.id=e.id_calculo_segmento_entrada AND seg.id_calculo_jornada=c.id
    LEFT JOIN op_rh_v2_level2_window_evaluations l2 ON l2.id_estacion=cv.id_coverage_physical_station AND DATE(l2.window_from_utc)=j.fecha_jornada_local
    WHERE j.id_personal=990008 AND j.id_estacion=$coverageLocality AND j.fecha_jornada_local='$coverageDateSql'
    ORDER BY p.revision_numero DESC,c.revision_numero DESC LIMIT 1";
$coverageJourney=$db->query($coverageJourneyReadbackSql)->fetch_assoc();
$coveragePersistedRows=[];
if(!$coverageJourney){
    foreach(['shift'=>'SELECT * FROM op_rh_v2_jornadas_programadas WHERE id_personal=990008 AND id_estacion='.$coverageLocality.' AND fecha_jornada_local=\''.$coverageDateSql.'\' ORDER BY id',
        'p1'=>'SELECT * FROM op_rh_v2_pareos_jornada WHERE id_personal=990008 AND id_estacion='.$coverageLocality.' AND fecha_jornada_local=\''.$coverageDateSql.'\' ORDER BY revision_numero',
        'p2'=>'SELECT * FROM op_rh_v2_calculos_jornada WHERE id_personal=990008 AND id_estacion='.$coverageLocality.' AND fecha_jornada_local=\''.$coverageDateSql.'\' ORDER BY revision_numero',
        'admin'=>'SELECT * FROM op_rh_v2_evaluaciones_administrativas WHERE id_personal=990008 AND id_estacion='.$coverageLocality.' AND fecha_jornada_local=\''.$coverageDateSql.'\' ORDER BY revision_numero'] as $key=>$sql)
        $coveragePersistedRows[$key]=$db->query($sql)->fetch_all(MYSQLI_ASSOC);
}
echo 'COMODINES_M11_DEFINITIVE_SQL_DIAGNOSTIC '.json_encode(['expected'=>['worker'=>990008,'date'=>$coverageDate,'home_locality'=>$station,'coverage_locality'=>$coverageLocality,'physical_station'=>$coveragePhysical],'current'=>$coverageJourney,'rows_when_unmatched'=>$coveragePersistedRows]).PHP_EOL;
$coverageInputPunch=(int)$db->query("SELECT id FROM op_rh_v2_marcaciones_crudas WHERE event_uuid='T09-COMODINES-1'")->fetch_assoc()['id'];
$coveragePolicyId=(int)$db->query("SELECT id FROM op_rh_v2_attendance_policy_versions WHERE workplace_id=$coverageLocality AND effective_from_local_date<='$coverageDateSql' ORDER BY effective_from_local_date DESC,policy_version DESC LIMIT 1")->fetch_assoc()['id'];
if(!$coverageJourney||(int)$coverageJourney['worker_id']!==990008||(string)$coverageJourney['fecha_jornada_local']!==$coverageDate
    ||(int)$coverageJourney['origin_locality_id']!==$station||(int)$coverageJourney['coverage_locality_id']!==$coverageLocality
    ||(int)$coverageJourney['effective_locality_id']!==$coverageLocality||(int)$coverageJourney['physical_station_id']!==$coveragePhysical
    ||(int)$coverageJourney['entry_physical_station_id']!==$coveragePhysical
    ||(string)$coverageJourney['estado_pareo']!=='EXACT_PAIR'||(string)$coverageJourney['estado_calculo']!=='CALCULATED'
    ||(int)$coverageJourney['p2_revision']<1||(int)$coverageJourney['p1_revision']<1
    ||(int)$coverageJourney['calculation_pairing_id']!==(int)$coverageJourney['pairing_id']
    ||(int)$coverageJourney['evaluation_calculation_id']!==(int)$coverageJourney['calculation_id']
    ||(int)$coverageJourney['segundos_trabajados_totales']!==3000||(string)$coverageJourney['estado_retardo_automatico']!=='RETARDO'
    ||(int)$coverageJourney['id_marcacion_entrada']!==$coverageInputPunch||(int)$coverageJourney['id_politica_m11']!==$coveragePolicyId
    ||(int)$coverageJourney['tolerancia_retardo_segundos']!==300||(int)$coverageJourney['delta_llegada_segundos']!==600
    ||(string)$coverageJourney['window_level2_status']!=='VERIFIED'||(int)$coverageJourney['id_asignacion_origen']<1)
    throw new RuntimeException('COMODINES_M11_DEFINITIVE_SQL_READBACK_FAILED '.json_encode($coverageJourney));
$coverageCountsSql="SELECT (SELECT COUNT(*) FROM op_rh_v2_jornadas_programadas WHERE id_personal=990008 AND id_estacion=$coverageLocality AND fecha_jornada_local='$coverageDateSql') shifts,
    (SELECT COUNT(*) FROM op_rh_v2_pareos_jornada p JOIN op_rh_v2_jornadas_programadas j ON j.id=p.id_jornada_programada WHERE j.id_personal=990008 AND j.id_estacion=$coverageLocality AND j.fecha_jornada_local='$coverageDateSql') j1,
    (SELECT COUNT(*) FROM op_rh_v2_calculos_jornada c JOIN op_rh_v2_jornadas_programadas j ON j.id=c.id_jornada_programada WHERE j.id_personal=990008 AND j.id_estacion=$coverageLocality AND j.fecha_jornada_local='$coverageDateSql') j2,
    (SELECT COUNT(*) FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=".(int)$coverageJourney['shift_id'].") evaluations";
$coverageCountsBeforeReplay=$db->query($coverageCountsSql)->fetch_assoc();
$coverageLevel2CountBeforeReplay=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_level2_window_evaluations WHERE id_estacion=$coveragePhysical AND DATE(window_from_utc)='$coverageDateSql'")->fetch_assoc()['n'];
$coverageReplayBatch=$coverageRunBatchAt(strtotime($coverageDate.' 13:01:00 UTC'));
$coverageReplayCounts=$db->query($coverageCountsSql)->fetch_assoc();
$coverageReplayResult=null;
foreach(($coverageReplayBatch['data']['results']??[]) as $candidate){
    $scope=$candidate['scope']??null;
    if(!is_array($scope))continue;
    if((int)($scope['worker']??0)===990008&&(int)($scope['station']??0)===$coverageLocality&&(string)($scope['date']??'')===$coverageDate){$coverageReplayResult=$candidate;break;}
}
$coverageReplayAutomatic=$coverageReplayResult['automatic_lateness']??[];
$coverageReplayJourney=$db->query($coverageJourneyReadbackSql)->fetch_assoc();
$coverageLevel2CountAfterReplay=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_level2_window_evaluations WHERE id_estacion=$coveragePhysical AND DATE(window_from_utc)='$coverageDateSql'")->fetch_assoc()['n'];
$coverageLevel2CountExpected=$coverageLevel2CountBeforeReplay+(empty($coverageReplayResult['level2_reused'])?1:0);
$coverageStableFields=['shift_id','pairing_id','p1_revision','calculation_id','p2_revision','evaluation_id','evaluation_revision',
    'evaluation_calculation_id','estado_retardo_automatico','segundos_trabajados_totales','id_marcacion_entrada','id_politica_m11',
    'tolerancia_retardo_segundos','delta_llegada_segundos'];
$coverageReplayStable=true;
foreach($coverageStableFields as $field)if(($coverageJourney[$field]??null)!==($coverageReplayJourney[$field]??null)){$coverageReplayStable=false;break;}
if($coverageReplayBatch['exit']!==0||$coverageReplayResult===null||($coverageReplayResult['status']??null)!=='EXECUTED'
    ||($coverageReplayResult['level2']??null)!=='VERIFIED'||empty($coverageReplayAutomatic['is_existing'])
    ||(int)($coverageReplayAutomatic['id_evaluacion']??0)!==(int)$coverageJourney['evaluation_id']
    ||(int)($coverageReplayAutomatic['revision_numero']??0)!==(int)$coverageJourney['evaluation_revision']
    ||$coverageCountsBeforeReplay!==$coverageReplayCounts||!$coverageReplayStable
    ||$coverageLevel2CountAfterReplay!==$coverageLevel2CountExpected)
    throw new RuntimeException('COMODINES_M11_REPLAY_NOT_IDEMPOTENT '.json_encode(['run'=>$coverageReplayBatch,'before'=>$coverageCountsBeforeReplay,'after'=>$coverageReplayCounts,
        'level2_counts'=>[$coverageLevel2CountBeforeReplay,$coverageLevel2CountAfterReplay],'stable_fields'=>$coverageReplayStable,
        'readback_before'=>$coverageJourney,'readback_after'=>$coverageReplayJourney]));
echo 'COMODINES_API_CANONICAL_EXECUTION '.json_encode(['status'=>$coverageCloseResult['status'],'level2'=>$coverageCloseResult['level2'],'j1'=>$coverageJourney['estado_pareo'],'j2'=>$coverageJourney['estado_calculo'],
    'm11_idempotent'=>!empty($coverageReplayAutomatic['is_existing']),'canonical_counts_stable'=>$coverageCountsBeforeReplay===$coverageReplayCounts,
    'level2_re_evaluation_count'=>[$coverageLevel2CountBeforeReplay,$coverageLevel2CountAfterReplay]]).PHP_EOL;
echo 'COMODINES_M11_FINAL_READBACK '.json_encode(['provisional'=>$coverageOpenReadback,'final'=>$coverageJourney,'counts'=>$coverageCountsBeforeReplay]).PHP_EOL;
$coverageDisplayCookie=$cookie;$coverageDisplayCsrf=$csrf;
[$coverageLoginCookie,$coverageLoginCsrf]=$loginFixture(990010);$coverageDisplayCookie=$coverageLoginCookie;$coverageDisplayCsrf=$coverageLoginCsrf;
[$coverageReportHttp,$coverageReportHtml]=portalHttp($base.'/reporte/990008/'.$coverageDate,'GET',null,['Cookie: '.$coverageDisplayCookie]);
$coverageReportQuery=http_build_query(['draw'=>1,'workplace_id'=>$coverageLocality,'from_date'=>$coverageDate,'to_date'=>$coverageDate,'worker_id'=>990008,
    'start'=>0,'length'=>25,'search'=>['value'=>'','regex'=>'false'],'order'=>[['column'=>1,'dir'=>'asc']]]);
[$coverageReportDataHttp,$coverageReportDataBody]=portalHttp($base.'/reporte/data?'.$coverageReportQuery,'GET',null,['Cookie: '.$coverageDisplayCookie]);
$coverageReportData=json_decode($coverageReportDataBody,true);
$coverageReportRows=is_array($coverageReportData['data']??null)?$coverageReportData['data']:[];
$coverageReportTimes=[];foreach($coverageReportRows as $row)if(($row['local_capture']['status']??'')==='resolved')$coverageReportTimes[]=$row['local_capture']['local_datetime']??'';
sort($coverageReportTimes);
$coverageReportDisplayed=$coverageReportHttp===200&&str_contains($coverageReportHtml,'Synthetic comodines worker')
    &&$coverageReportDataHttp===200&&count($coverageReportRows)===2&&$coverageReportTimes===["$coverageDate 08:10:00","$coverageDate 09:00:00"];
if(!$coverageReportDisplayed)$strictFailures[]='COMODINES_PUNCH_REPORT_NOT_DISPLAYED_AT_AUTHORIZED_STATION';
echo 'COMODINES_REPORT_SCOPE_ASSERTION '.json_encode(['page_http'=>$coverageReportHttp,'data_http'=>$coverageReportDataHttp,'rows'=>count($coverageReportRows),'local_times'=>$coverageReportTimes]).PHP_EOL;
[$coverageDailyHttp,$coverageDailyBody]=portalHttp($base.'/asistencia','POST',json_encode(['date'=>$coverageDate,'worker_id'=>990008]),['Cookie: '.$coverageDisplayCookie,'Content-Type: application/json','X-Requested-With: XMLHttpRequest','X-CSRF-TOKEN: '.$coverageDisplayCsrf]);
$coverageDailyHtml=json_decode($coverageDailyBody,true)['html']??'';
$coverageDailyRow=[];$coverageDailyStatusBadgeText='';
if(preg_match('~<tr data-worker-id="990008">(.*?)</tr>~su',$coverageDailyHtml,$coverageDailyRow)===1
    &&preg_match('~<span\b[^>]*class="[^"]*checador-attendance-status-badge[^"]*"[^>]*>(.*?)</span>~su',$coverageDailyRow[1],$coverageDailyBadge)===1)
    $coverageDailyStatusBadgeText=trim(preg_replace('/\s+/u',' ',strip_tags($coverageDailyBadge[1]))??'');
$coverageM11Displayed=$coverageDailyHttp===200&&str_contains($coverageDailyHtml,'Synthetic comodines worker')
    &&$coverageDailyStatusBadgeText==='Retardo'
    &&!str_contains($coverageDailyRow[1]??'','Puntualidad:')
    &&substr_count($coverageDailyRow[1]??'','checador-attendance-status-badge')===1
    &&str_contains($coverageDailyHtml,'Retardo')&&str_contains($coverageDailyHtml,'Llegada:')
    &&str_contains($coverageDailyHtml,'Tolerancia:')&&!str_contains($coverageDailyHtml,'Hora programada')
    &&!str_contains($coverageDailyHtml,'Hora registrada')&&!str_contains($coverageDailyHtml,'Diferencia de llegada');
if(!$coverageM11Displayed)$strictFailures[]='COMODINES_M11_DAILY_RETARDO_NOT_DISPLAYED';
echo 'COMODINES_M11_DAILY_DISPLAY '.json_encode(['http'=>$coverageDailyHttp,'worker'=>990008,'badge'=>$coverageDailyStatusBadgeText,'status'=>'RETARDO','displayed'=>$coverageM11Displayed]).PHP_EOL;
[$coverageWeekHttp,$coverageWeekHtml]=portalHttp($base.'/asistencia-semanal?'.http_build_query(['workplace_id'=>$coverageLocality,'week_start'=>$coverageWeekStart]),'GET',null,['Cookie: '.$coverageDisplayCookie]);
$coverageRow=[];$coverageRowVisible=preg_match('~<tr><th scope="row">Synthetic comodines worker</th>(.*?)</tr>~su',$coverageWeekHtml,$coverageRow)===1;
$coverageCells=[];if($coverageRowVisible)preg_match_all('~<td\\b[^>]*>(.*?)</td>~su',$coverageRow[1],$coverageCells);
$coverageWeekDates=array_column(\App\Services\ChecadorWeeklyScheduleService::dates($coverageWeekStart),'date');
$coverageDayIndex=array_search($coverageDate,$coverageWeekDates,true);$coverageCellHtml=is_int($coverageDayIndex)?($coverageCells[1][$coverageDayIndex]??''):'';
$coverageDisplayed=$coverageWeekHttp===200&&$coverageRowVisible&&str_contains($coverageCellHtml,'Retardo')
    &&str_contains($coverageCellHtml,'50 min')&&str_contains($coverageCellHtml,'Ver detalle');
if(!$coverageDisplayed)$strictFailures[]='COMODINES_JOURNEY_NOT_DISPLAYED_AT_AUTHORIZED_STATION';
foreach (['jornadas','incidencias'] as $module) {
    [$coveragePathCode,$coveragePathHtml]=portalHttp($base.'/'.$module.'/990008/'.$coverageDate,'GET',null,['Cookie: '.$coverageDisplayCookie]);
    $coveragePathOk=$coveragePathCode===200&&str_contains($coveragePathHtml,'Synthetic comodines worker')&&str_contains($coveragePathHtml,$coverageDate);
    if(!$coveragePathOk)$strictFailures[]='COMODINES_CLEAN_ROUTE_'.$module.'_FAILED';
    echo 'COMODINES_CLEAN_ROUTE '.json_encode(['module'=>$module,'http'=>$coveragePathCode,'worker_date_visible'=>$coveragePathOk]).PHP_EOL;
}
[$coverageOutsideStatus]=portalHttp($base.'/asistencia-semanal?'.http_build_query(['workplace_id'=>$station,'week_start'=>$coverageWeekStart]),'GET',null,['Cookie: '.$coverageDisplayCookie]);
if($coverageOutsideStatus!==403)$strictFailures[]='COMODINES_OUTSIDE_SCOPE_NOT_REJECTED';
[$coverageReportOutsideHttp,$coverageReportOutsideBody]=portalHttp($base.'/reporte/data?'.http_build_query(['draw'=>1,'workplace_id'=>$station,
    'from_date'=>$coverageDate,'to_date'=>$coverageDate,'worker_id'=>990008,'start'=>0,'length'=>25,
    'search'=>['value'=>'','regex'=>'false'],'order'=>[['column'=>1,'dir'=>'asc']]]),'GET',null,['Cookie: '.$coverageDisplayCookie]);
if($coverageReportOutsideHttp!==403)$strictFailures[]='COMODINES_REPORT_OUTSIDE_STATION_NOT_REJECTED';
echo 'COMODINES_REPORT_OUTSIDE_SCOPE '.json_encode(['http'=>$coverageReportOutsideHttp,'rejected'=>$coverageReportOutsideHttp===403]).PHP_EOL;
echo 'COMODINES_PORTAL_WEEKLY_ASSERTION '.json_encode(['http'=>$coverageWeekHttp,'worker_visible'=>$coverageRowVisible,'work_date'=>$coverageDate,'cell_contains_journey'=>$coverageDisplayed,'outside_scope_http'=>$coverageOutsideStatus]).PHP_EOL;
$effectiveCoverageCount=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_worker_workplace_coverage_versions c
    WHERE c.id=$coverageRevisionId AND c.id_personal=990008 AND c.id_coverage_workplace=$coverageLocality AND c.status='AUTHORIZED'
      AND c.fecha_desde_local<='$coverageDateSql' AND c.fecha_hasta_local_exclusiva>'$coverageDateSql'
      AND NOT EXISTS (SELECT 1 FROM op_rh_v2_worker_workplace_coverage_versions newer WHERE newer.supersedes_id=c.id)")->fetch_assoc()['n'];
$coverageJourneyCount=(int)$db->query("SELECT COUNT(DISTINCT j.id) n FROM op_rh_v2_jornadas_programadas j
    JOIN op_rh_v2_worker_workplace_coverage_versions c ON c.id=$coverageRevisionId AND c.id_personal=j.id_personal AND c.id_coverage_workplace=j.id_estacion
      AND c.status='AUTHORIZED' AND c.fecha_desde_local<=j.fecha_jornada_local AND c.fecha_hasta_local_exclusiva>j.fecha_jornada_local
      AND NOT EXISTS (SELECT 1 FROM op_rh_v2_worker_workplace_coverage_versions newer WHERE newer.supersedes_id=c.id)
    JOIN op_rh_v2_turnos_asignaciones a ON a.id=j.id_asignacion_origen AND a.id_cobertura_version=c.id
    JOIN op_rh_v2_pareos_jornada p ON p.id_jornada_programada=j.id AND p.estado_pareo='EXACT_PAIR'
    JOIN op_rh_v2_calculos_jornada calc ON calc.id_jornada_programada=j.id AND calc.estado_calculo='CALCULATED'
    WHERE j.id_personal=990008 AND j.id_estacion=$coverageLocality AND j.fecha_jornada_local='$coverageDateSql'")->fetch_assoc()['n'];
$level2CoverageCount=(string)($coverageExecution['level2']??'')==='VERIFIED'?1:0;
if($effectiveCoverageCount!==1||$coverageJourneyCount!==1||$level2CoverageCount!==1)$strictFailures[]='COMODINES_EFFECTIVE_COVERAGE_JOURNEY_NOT_VERIFIED';
echo 'WEEKLY_COMODINES_STRICT_ASSERTION '.json_encode(['authorized_coverage'=>$effectiveCoverageCount,'level2_verified'=>$level2CoverageCount,'api_j1_j2_journeys'=>$coverageJourneyCount,'result'=>($effectiveCoverageCount===1&&$coverageJourneyCount===1&&$coverageDisplayed&&$coverageOutsideStatus===403)?'PASS':'FAIL','station_out_of_scope_http'=>$coverageOutsideStatus]).PHP_EOL;
// P05: the closed partial shift receives its original event later through the
// real ingestion endpoint, then the canonical CLI re-evaluates that shift.
ingestT09ForDate(10,$date,$uuid,$key,$secret,$gen,'T09-LATE-EXIT',false,'synthetic-worker-5',"$date".'T22:00:00Z');
$retryBody=['event_uuid'=>'T09-LATE-EXIT-10','external_worker_reference'=>'synthetic-worker-5','source_timestamp'=>"$date".'T22:00:00Z',
    'source_timezone'=>'UTC','capture_method'=>'BIOMETRIC','device_generation'=>$gen,'device_sequence'=>10,'metadata'=>['fixture'=>'synthetic']];
$retryContext=stream_context_create(['http'=>['method'=>'POST','header'=>"Content-Type: application/json\r\nX-Device-Id: $uuid\r\nX-Credential-Key: $key\r\nAuthorization: Bearer $secret\r\n",'content'=>json_encode($retryBody),'ignore_errors'=>true,'timeout'=>10]]);
$retryResponse=file_get_contents($url,false,$retryContext);$retryCode=0;foreach(($http_response_header??[]) as $header)if(preg_match('~^HTTP/\S+ (\d+)~',$header,$match))$retryCode=(int)$match[1];
$rawRetry=$db->query("SELECT COUNT(*) n,MIN(ocurrido_at_utc) occurred FROM op_rh_v2_marcaciones_crudas WHERE event_uuid='T09-LATE-EXIT-10'")->fetch_assoc();
if($retryCode!==200||(int)$rawRetry['n']!==1||$rawRetry['occurred']!=="$date 22:00:00")throw new RuntimeException('P05_RETRANSMISSION_FAILED '.json_encode(['http'=>$retryCode,'body'=>json_decode((string)$retryResponse,true),'sql'=>$rawRetry]));
$p05Cli=$runCliFor(990005,$date);
$p05Sql=$readPersistedJourney(990005,$date);
[$p05Http,$p05Body]=portalHttp($base.'/asistencia','POST',json_encode(['date'=>$date,'worker_id'=>990005]),['Cookie: '.$cookie,'Content-Type: application/json','X-Requested-With: XMLHttpRequest','X-CSRF-TOKEN: '.$csrf]);
$p05Html=json_decode($p05Body,true)['html']??'';$p05RowMatch=[];preg_match('~<tr data-worker-id="990005">(.*?)</tr>~su',$p05Html,$p05RowMatch);$p05Row=$p05RowMatch[1]??'';
if(($p05Sql['estado_pareo']??'')!=='EXACT_PAIR'||($p05Sql['estado_calculo']??'')!=='CALCULATED'||$p05Http!==200
    ||!str_contains($p05Row,'08:10')||!str_contains($p05Row,'16:00')||!str_contains($p05Html,'T09-LATE-EXIT-10'))
    throw new RuntimeException('P05_LATE_DELIVERY_FAILED '.json_encode(['http'=>$p05Http,'sql'=>$p05Sql,'row'=>strip_tags($p05Row)]));
echo 'P05_LATE_DELIVERY_REEVALUATION_PASS '.json_encode(['http'=>$p05Http,'retry_http'=>$retryCode,'raw'=>$rawRetry,'sql'=>$p05Sql]).PHP_EOL;

// P01: a separate synthetic device has a real two-hour telemetry interruption
// inside an overnight work window. PunchEvents still enter through the API and
// J1/J2 are produced only by the canonical CLI processor.
$p01Timezone=new DateTimeZone('America/Mexico_City');
$db->query("INSERT INTO op_rh_v2_turnos_plantillas(clave,version,nombre,tipo_turno) VALUES('T03',1,'Synthetic interrupted coverage 20 to 06','NOCTURNO')");$p01Template=(int)$db->insert_id;
$db->query("INSERT INTO op_rh_v2_turnos_segmentos(id_plantilla,ordinal,tipo_segmento,hora_inicio_local,hora_fin_local,dia_offset_inicio,dia_offset_fin) VALUES($p01Template,1,'WORK','20:00:00','06:00:00',0,1)");
$db->query("INSERT INTO op_rh_v2_turnos_asignaciones(id_personal,id_estacion,id_plantilla,tipo_asignacion,dia_semana,valido_desde,es_activo) VALUES(990009,$station,$p01Template,'HABITUAL','$p01Weekday','$p01Date',1)");
$p01EntryLocal=new DateTimeImmutable($p01Date.' 19:50:00',$p01Timezone);
$p01ScheduledStartLocal=new DateTimeImmutable($p01Date.' 20:00:00',$p01Timezone);
$p01ExitLocal=$p01ScheduledStartLocal->modify('+11 hours 45 minutes');
$p01NextLocalDate=$p01ExitLocal->format('Y-m-d');
$p01EntryUtc=$p01EntryLocal->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s\\Z');
$p01ExitUtc=$p01ExitLocal->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s\\Z');
$p01NextUtcDate=gmdate('Y-m-d',strtotime($p01Date.' UTC')+86400);
$p01Gap=['from'=>$p01NextUtcDate.' 03:00:00','to'=>$p01NextUtcDate.' 05:00:00'];
$p01Telemetry=evidence($service,$db,$physical,$p01Date.' 00:00:00',$p01NextUtcDate.' 23:00:00','P01',$p01Gap);
$p01Device=(int)$p01Telemetry['device'];$p01DeviceUuid='SYNTH_P01';$p01DeviceGeneration='GEN_P01';
$p01CredentialKey='T09-P01-CREDENTIAL';$p01CredentialSecret=bin2hex(random_bytes(24));$p01CredentialHash=password_hash($p01CredentialSecret,PASSWORD_BCRYPT);
$p01CreatedAt=gmdate('Y-m-d H:i:s');
$p01Credential=$db->prepare("INSERT INTO op_rh_v2_dispositivo_credenciales(id_dispositivo,credential_key,secret_hash,valido_desde,valido_hasta,estado,creado_at) VALUES(?,?,?,'2020-01-01',NULL,'ACTIVE',?)");
$p01Credential->bind_param('isss',$p01Device,$p01CredentialKey,$p01CredentialHash,$p01CreatedAt);$p01Credential->execute();$p01Credential->close();
$db->query("UPDATE op_rh_v2_dispositivos SET timezone='UTC' WHERE id=$p01Device");
$db->query("INSERT INTO op_rh_v2_dispositivo_identidad_personal(id_dispositivo,referencia_externa_personal,id_personal,valido_desde,valido_hasta,es_activo) VALUES($p01Device,'synthetic-p01-worker',990009,'2020-01-01',NULL,1)");
ingestT09ForDate(1,$p01Date,$p01DeviceUuid,$p01CredentialKey,$p01CredentialSecret,$p01DeviceGeneration,'T09-P01-INTERRUPTED',true,'synthetic-p01-worker',$p01EntryUtc);
ingestT09ForDate(2,$p01Date,$p01DeviceUuid,$p01CredentialKey,$p01CredentialSecret,$p01DeviceGeneration,'T09-P01-INTERRUPTED',false,'synthetic-p01-worker',$p01ExitUtc);
$p01AcceptedThrough=$service->calcularAcceptedThrough($db,$p01Device,$p01DeviceGeneration);
if($p01AcceptedThrough!==2)throw new RuntimeException('P01_PUNCH_WATERMARK_FAILED '.json_encode(['watermark'=>$p01AcceptedThrough]));
$p01Cli=$runCliFor(990009,$p01Date);
$p01SqlDate=$db->real_escape_string($p01Date);
$p01Sql=$db->query("SELECT j.id AS shift_id,j.scheduled_start_utc,j.scheduled_end_utc,
        p.id AS j1_id,p.revision_numero AS j1_revision,p.estado_pareo AS j1_status,p.estado_completitud_l2 AS j1_l2_status,
        s.estado_segmento,s.id_marcacion_entrada,s.id_marcacion_salida,
        ei.event_uuid AS entry_uuid,ei.ocurrido_at_utc AS entry_utc,eo.event_uuid AS exit_uuid,eo.ocurrido_at_utc AS exit_utc,
        (SELECT COUNT(*) FROM op_rh_v2_pareos_marcaciones_asociadas a WHERE a.id_pareo_jornada=p.id AND a.rol_marcacion='ENTRY') AS entry_associations,
        (SELECT COUNT(*) FROM op_rh_v2_pareos_marcaciones_asociadas a WHERE a.id_pareo_jornada=p.id AND a.rol_marcacion='EXIT') AS exit_associations,
        c.id AS j2_id,c.revision_numero AS j2_revision,c.estado_calculo AS j2_status,c.segundos_trabajados_totales
    FROM op_rh_v2_jornadas_programadas j
    JOIN op_rh_v2_pareos_jornada p ON p.id_jornada_programada=j.id AND p.supercedido_por_id IS NULL
    JOIN op_rh_v2_pareos_segmentos s ON s.id_pareo_jornada=p.id AND s.ordinal_segmento=1
    LEFT JOIN op_rh_v2_marcaciones_crudas ei ON ei.id=s.id_marcacion_entrada
    LEFT JOIN op_rh_v2_marcaciones_crudas eo ON eo.id=s.id_marcacion_salida
    JOIN op_rh_v2_calculos_jornada c ON c.id_pareo_jornada=p.id AND c.id_jornada_programada=j.id
        AND c.revision_numero=(SELECT MAX(c2.revision_numero) FROM op_rh_v2_calculos_jornada c2 WHERE c2.id_jornada_programada=j.id AND c2.id_pareo_jornada=p.id)
    WHERE j.id_personal=990009 AND j.id_estacion=$station AND j.fecha_jornada_local='$p01SqlDate'
    ORDER BY p.revision_numero DESC LIMIT 1")->fetch_assoc();
$p01Level2Rows=[];
if($p01Sql){
    $p01Level2Result=$db->query("SELECT evaluation_ref,window_from_utc,window_to_utc,delivery_completeness,operational_coverage,window_level2_status
        FROM op_rh_v2_level2_window_evaluations WHERE id_estacion=$physical
          AND window_from_utc<='".$db->real_escape_string((string)$p01Sql['scheduled_end_utc'])."'
          AND window_to_utc>='".$db->real_escape_string((string)$p01Sql['scheduled_start_utc'])."' ORDER BY id DESC");
    $p01Level2Rows=$p01Level2Result->fetch_all(MYSQLI_ASSOC);
}
$p01GapFrom=$db->real_escape_string($p01Gap['from']);$p01GapTo=$db->real_escape_string($p01Gap['to']);
$p01GapReadback=$db->query("SELECT
    (SELECT MAX(observado_at_utc) FROM op_rh_v2_dispositivo_telemetria WHERE id_dispositivo=$p01Device AND observado_at_utc<'$p01GapFrom') AS before_gap,
    (SELECT MIN(observado_at_utc) FROM op_rh_v2_dispositivo_telemetria WHERE id_dispositivo=$p01Device AND observado_at_utc>'$p01GapTo') AS after_gap,
    (SELECT COUNT(*) FROM op_rh_v2_dispositivo_telemetria WHERE id_dispositivo=$p01Device AND observado_at_utc>='$p01GapFrom' AND observado_at_utc<='$p01GapTo') AS samples_inside_gap")->fetch_assoc();
$p01GapSeconds=isset($p01GapReadback['before_gap'],$p01GapReadback['after_gap'])
    ? strtotime((string)$p01GapReadback['after_gap'].' UTC')-strtotime((string)$p01GapReadback['before_gap'].' UTC') : 0;
$p01Http=0;$p01Html='';$p01Row='';$p01Badge='';
[$p01Http,$p01Body]=portalHttp($base.'/asistencia','POST',json_encode(['date'=>$p01Date,'worker_id'=>990009]),[
    'Cookie: '.$cookie,'Content-Type: application/json','X-Requested-With: XMLHttpRequest','X-CSRF-TOKEN: '.$csrf,
]);
$p01Html=json_decode($p01Body,true)['html']??'';
if(preg_match('~<tr data-worker-id="990009">(.*?)</tr>~su',$p01Html,$p01RowMatch)===1)$p01Row=$p01RowMatch[1];
if(preg_match('~<span\\b[^>]*class="[^"]*checador-attendance-status-badge[^"]*"[^>]*>(.*?)</span>~su',$p01Row,$p01BadgeMatch)===1)
    $p01Badge=trim(preg_replace('/\\s+/u',' ',strip_tags($p01BadgeMatch[1]))??'');
$p01Checks=[
    'canonical_cli_executed'=>($p01Cli['status']??null)==='EXECUTED',
    'telemetry_gap_is_real'=>(int)($p01GapReadback['samples_inside_gap']??-1)===0&&$p01GapSeconds>(int)$p01Telemetry['max_gap'],
    'entry_exit_are_exact_segment_associations'=>($p01Sql['estado_segmento']??'')==='EXACT_PAIR'
        &&(int)($p01Sql['entry_associations']??0)===1&&(int)($p01Sql['exit_associations']??0)===1
        &&(int)($p01Sql['id_marcacion_entrada']??0)>0&&(int)($p01Sql['id_marcacion_salida']??0)>0,
    'level2_is_incomplete'=>($p01Cli['level2']??'')==='INCOMPLETE'&&count($p01Level2Rows)===1
        &&($p01Level2Rows[0]['window_level2_status']??'')==='INCOMPLETE'
        &&($p01Level2Rows[0]['operational_coverage']??'')==='INCOMPLETE',
    'j1_header_remains_nonfinal'=>($p01Sql['j1_status']??'')==='PENDING_SYNC_COMPLETION',
    'j2_remains_nonfinal'=>in_array((string)($p01Sql['j2_status']??''),['PENDING_SYNC','PENDING_SYNC_COMPLETION'],true),
    'portal_http_200'=>$p01Http===200,
    'badge_is_recognized_without_suffix'=>$p01Badge==='Entrada y salida registradas'&&stripos($p01Badge,'provisional')===false,
    'both_local_punches_visible'=>str_contains($p01Row,'19:50')&&str_contains($p01Row,'07:45')
        &&str_contains($p01Html,$p01Date)&&str_contains($p01Html,$p01NextLocalDate)
        &&str_contains($p01Html,'T09-P01-INTERRUPTED-1')&&str_contains($p01Html,'T09-P01-INTERRUPTED-2'),
    'removed_technical_messages_stay_absent'=>!str_contains($p01Html,'La cobertura del Lector no está confirmada para esta jornada.')
        &&!str_contains($p01Html,'El resultado oficial de la jornada está pendiente.')
        &&!str_contains($p01Html,'Información adicional de la jornada'),
    'pending_candidate_duration_not_presented'=>!str_contains($p01Html,'Tiempo trabajado:'),
    'no_misleading_sync_claim'=>!str_contains($p01Row,'Sincronización pendiente')&&!str_contains($p01Badge,'Sincronización'),
];
$p01Failures=array_keys(array_filter($p01Checks,static fn(bool $passed):bool=>!$passed));
echo 'P01_SQL_READBACK '.json_encode(['shift_id'=>$p01Sql['shift_id']??null,'j1_id'=>$p01Sql['j1_id']??null,'j1_revision'=>$p01Sql['j1_revision']??null,
    'j1_status'=>$p01Sql['j1_status']??null,'segment_status'=>$p01Sql['estado_segmento']??null,'entry_punch_id'=>$p01Sql['id_marcacion_entrada']??null,
    'entry_uuid'=>$p01Sql['entry_uuid']??null,'entry_utc'=>$p01Sql['entry_utc']??null,'exit_punch_id'=>$p01Sql['id_marcacion_salida']??null,
    'exit_uuid'=>$p01Sql['exit_uuid']??null,'exit_utc'=>$p01Sql['exit_utc']??null,'association_counts'=>[(int)($p01Sql['entry_associations']??0),(int)($p01Sql['exit_associations']??0)],
    'level2'=>$p01Level2Rows,'j2_id'=>$p01Sql['j2_id']??null,'j2_revision'=>$p01Sql['j2_revision']??null,
    'j2_status'=>$p01Sql['j2_status']??null,'worked_seconds'=>$p01Sql['segundos_trabajados_totales']??null,
    'telemetry_gap'=>$p01GapReadback,'telemetry_gap_seconds'=>$p01GapSeconds]).PHP_EOL;
echo 'P01_HTTP_READBACK '.json_encode(['http'=>$p01Http,'worker'=>990009,'date'=>$p01Date,'badge'=>$p01Badge,
    'local_entry'=>[$p01Date,$p01EntryLocal->format('H:i:s')],'local_exit'=>[$p01NextLocalDate,$p01ExitLocal->format('H:i:s')],
    'html_markers'=>['entry'=>str_contains($p01Row,'19:50'),'exit'=>str_contains($p01Row,'07:45'),'official_nonfinal_sql'=>in_array((string)($p01Sql['j2_status']??''),['PENDING_SYNC','PENDING_SYNC_COMPLETION'],true)],
    'no_sync_claim'=>!str_contains($p01Row,'Sincronización pendiente')]).PHP_EOL;
echo 'P01_ASSERTIONS '.json_encode(['checks'=>$p01Checks,'failures'=>$p01Failures]).PHP_EOL;
if($p01Failures!==[])throw new RuntimeException('P01_INCOMPLETE_COVERAGE_RECOGNITION_FAILED '.json_encode(['failures'=>$p01Failures,'sql'=>$p01Sql,'level2'=>$p01Level2Rows,'gap'=>$p01GapReadback,'http'=>$p01Http,'badge'=>$p01Badge,'row'=>strip_tags($p01Row)]));
echo 'P01_PASS '.json_encode(['entry_punch_id'=>$p01Sql['id_marcacion_entrada'],'exit_punch_id'=>$p01Sql['id_marcacion_salida'],
    'j1'=>$p01Sql['j1_status'].'/'.$p01Sql['estado_segmento'],'level2'=>$p01Level2Rows[0]['window_level2_status'],
    'j2'=>$p01Sql['j2_status'],'http'=>$p01Http,'badge'=>$p01Badge]).PHP_EOL;

// P02: create a currently open scheduled shift and capture only its valid
// entry. The API ingests the event and the canonical CLI persists J1/J2.
$p02EntryLocal=$p02StartLocal->modify('-5 minutes');
$p02StartUtc=$p02StartLocal->setTimezone(new DateTimeZone('UTC'));
$p02EntryUtc=$p02EntryLocal->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s\\Z');
$p02TelemetryFrom=$p02StartUtc->modify('-3 hours')->format('Y-m-d H:i:s');
$p02TelemetryTo=gmdate('Y-m-d H:i:s');
$p02Telemetry=evidence($service,$db,$physical,$p02TelemetryFrom,$p02TelemetryTo,'P02');
$p02Device=(int)$p02Telemetry['device'];$p02DeviceUuid='SYNTH_P02';$p02DeviceGeneration='GEN_P02';
$p02CredentialKey='T09-P02-CREDENTIAL';$p02CredentialSecret=bin2hex(random_bytes(24));$p02CredentialHash=password_hash($p02CredentialSecret,PASSWORD_BCRYPT);$p02CreatedAt=gmdate('Y-m-d H:i:s');
$p02Credential=$db->prepare("INSERT INTO op_rh_v2_dispositivo_credenciales(id_dispositivo,credential_key,secret_hash,valido_desde,valido_hasta,estado,creado_at) VALUES(?,?,?,'2020-01-01',NULL,'ACTIVE',?)");
$p02Credential->bind_param('isss',$p02Device,$p02CredentialKey,$p02CredentialHash,$p02CreatedAt);$p02Credential->execute();$p02Credential->close();
$db->query("UPDATE op_rh_v2_dispositivos SET timezone='UTC' WHERE id=$p02Device");
$db->query("INSERT INTO op_rh_v2_dispositivo_identidad_personal(id_dispositivo,referencia_externa_personal,id_personal,valido_desde,valido_hasta,es_activo) VALUES($p02Device,'synthetic-p02-worker',990011,'2020-01-01',NULL,1)");
ingestT09ForDate(1,$p02Date,$p02DeviceUuid,$p02CredentialKey,$p02CredentialSecret,$p02DeviceGeneration,'T09-P02-OPEN',true,'synthetic-p02-worker',$p02EntryUtc);
$p02Cli=$runCliFor(990011,$p02Date);
$p02DateSql=$db->real_escape_string($p02Date);
$p02Sql=$db->query("SELECT j.id AS shift_id,j.scheduled_end_utc,p.id AS j1_id,p.estado_pareo AS j1_status,
        s.estado_segmento,s.id_marcacion_entrada,s.id_marcacion_salida,
        ei.event_uuid AS entry_uuid,ei.ocurrido_at_utc AS entry_utc,
        (SELECT COUNT(*) FROM op_rh_v2_pareos_marcaciones_asociadas a WHERE a.id_pareo_jornada=p.id AND a.rol_marcacion='ENTRY') AS entry_associations,
        (SELECT COUNT(*) FROM op_rh_v2_pareos_marcaciones_asociadas a WHERE a.id_pareo_jornada=p.id AND a.rol_marcacion='EXIT') AS exit_associations,
        c.estado_calculo AS j2_status,c.segundos_trabajados_totales
    FROM op_rh_v2_jornadas_programadas j
    JOIN op_rh_v2_pareos_jornada p ON p.id_jornada_programada=j.id AND p.supercedido_por_id IS NULL
    JOIN op_rh_v2_pareos_segmentos s ON s.id_pareo_jornada=p.id AND s.ordinal_segmento=1
    LEFT JOIN op_rh_v2_marcaciones_crudas ei ON ei.id=s.id_marcacion_entrada
    JOIN op_rh_v2_calculos_jornada c ON c.id_pareo_jornada=p.id AND c.id_jornada_programada=j.id
        AND c.revision_numero=(SELECT MAX(c2.revision_numero) FROM op_rh_v2_calculos_jornada c2 WHERE c2.id_jornada_programada=j.id AND c2.id_pareo_jornada=p.id)
    WHERE j.id_personal=990011 AND j.id_estacion=$station AND j.fecha_jornada_local='$p02DateSql'
    ORDER BY p.revision_numero DESC LIMIT 1")->fetch_assoc();
[$p02Http,$p02Body]=portalHttp($base.'/asistencia','POST',json_encode(['date'=>$p02Date,'worker_id'=>990011]),['Cookie: '.$cookie,'Content-Type: application/json','X-Requested-With: XMLHttpRequest','X-CSRF-TOKEN: '.$csrf]);
$p02Html=json_decode($p02Body,true)['html']??'';$p02RowMatch=[];preg_match('~<tr data-worker-id="990011">(.*?)</tr>~su',$p02Html,$p02RowMatch);$p02Row=$p02RowMatch[1]??'';$p02Badge='';
if(preg_match('~<span\\b[^>]*class="[^"]*checador-attendance-status-badge[^"]*"[^>]*>(.*?)</span>~su',$p02Row,$p02BadgeMatch)===1)$p02Badge=trim(preg_replace('/\\s+/u',' ',strip_tags($p02BadgeMatch[1]))??'');
$p02Checks=[
    'canonical_cli_executed'=>($p02Cli['status']??null)==='EXECUTED',
    'shift_still_open'=>is_array($p02Sql)&&(string)$p02Sql['scheduled_end_utc']>gmdate('Y-m-d H:i:s'),
    'entry_exactly_associated'=>is_array($p02Sql)&&(int)$p02Sql['id_marcacion_entrada']>0&&$p02Sql['id_marcacion_salida']===null
        &&(int)$p02Sql['entry_associations']===1&&(int)$p02Sql['exit_associations']===0&&($p02Sql['entry_uuid']??'')==='T09-P02-OPEN-1',
    'portal_http_200'=>$p02Http===200,
    'badge_exit_pending'=>$p02Badge==='Salida pendiente',
    'entry_visible'=>str_contains($p02Row,$p02EntryLocal->format('H:i')),
    'no_exit_or_absence'=>!str_contains($p02Row,'Falta')&&!str_contains($p02Row,'Falta automática'),
    'no_provisional_or_false_sync'=>stripos($p02Badge,'provisional')===false&&!str_contains($p02Row,'Sincronización pendiente'),
];
$p02Failures=array_keys(array_filter($p02Checks,static fn(bool $passed):bool=>!$passed));
echo 'P02_SQL_READBACK '.json_encode($p02Sql).PHP_EOL;
echo 'P02_HTTP_READBACK '.json_encode(['http'=>$p02Http,'date'=>$p02Date,'entry_local'=>$p02EntryLocal->format('Y-m-d H:i:s'),'badge'=>$p02Badge,'row'=>strip_tags($p02Row)]).PHP_EOL;
echo 'P02_ASSERTIONS '.json_encode(['checks'=>$p02Checks,'failures'=>$p02Failures]).PHP_EOL;
if($p02Failures!==[])$strictFailures=array_merge($strictFailures,array_map(static fn(string $failure):string=>'P02_'.$failure,$p02Failures));
else echo 'P02_OPEN_JOURNEY_PASS '.json_encode(['entry_punch_id'=>$p02Sql['id_marcacion_entrada'],'http'=>$p02Http,'badge'=>$p02Badge]).PHP_EOL;

// M11 integrated readback: separate worker, same currently open schedule,
// canonical API ingestion/J1/J2/M11 and authenticated Portal3 SQL projection.
$p02LateEntryLocal=$p02StartLocal->modify('+10 minutes');
$p02LateEntryUtc=$p02LateEntryLocal->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s\\Z');
$db->query("INSERT INTO op_rh_v2_dispositivo_identidad_personal(id_dispositivo,referencia_externa_personal,id_personal,valido_desde,valido_hasta,es_activo) VALUES($p02Device,'synthetic-p02-late-worker',990017,'2020-01-01',NULL,1)");
ingestT09ForDate(2,$p02Date,$p02DeviceUuid,$p02CredentialKey,$p02CredentialSecret,$p02DeviceGeneration,'T09-P02-LATE-OPEN',true,'synthetic-p02-late-worker',$p02LateEntryUtc);
$p02LateCli=$runCliFor(990017,$p02Date);
$p02LateM11Context=['principal_type'=>'SERVICE','service_id'=>'journey-local','system_uid'=>posix_geteuid(),'stations'=>[$station]];
$p02LateM11=journeyBatchProcessScope($db,['worker'=>990017,'station'=>$station,'date'=>$p02Date],true,$p02LateM11Context,$p02Date);
$p02LateM11Auto=$p02LateM11['automatic_lateness']??[];
$p02LateSql=$db->query("SELECT j.id AS shift_id,j.scheduled_end_utc,p.id AS j1_id,p.estado_pareo AS j1_status,
        s.id_marcacion_entrada,s.id_marcacion_salida,c.id AS calculation_id,c.estado_calculo AS j2_status,c.segundos_trabajados_totales,
        e.id AS evaluation_id,e.id_calculo_jornada AS evaluation_calculation_id,e.estado_retardo_automatico,
        e.id_marcacion_entrada AS evaluation_entry_id,e.id_calculo_segmento_entrada,e.id_politica_m11,e.tolerancia_retardo_segundos,cs.delta_llegada_segundos
    FROM op_rh_v2_jornadas_programadas j JOIN op_rh_v2_pareos_jornada p ON p.id_jornada_programada=j.id AND p.supercedido_por_id IS NULL
    JOIN op_rh_v2_pareos_segmentos s ON s.id_pareo_jornada=p.id AND s.ordinal_segmento=1
    JOIN op_rh_v2_calculos_jornada c ON c.id_pareo_jornada=p.id AND c.id_jornada_programada=j.id
        AND c.revision_numero=(SELECT MAX(c2.revision_numero) FROM op_rh_v2_calculos_jornada c2 WHERE c2.id_jornada_programada=j.id AND c2.id_pareo_jornada=p.id)
    LEFT JOIN op_rh_v2_evaluaciones_administrativas e ON e.id_jornada_programada=j.id AND e.id_calculo_jornada=c.id
        AND e.revision_numero=(SELECT MAX(e2.revision_numero) FROM op_rh_v2_evaluaciones_administrativas e2 WHERE e2.id_jornada_programada=j.id)
    LEFT JOIN op_rh_v2_calculos_segmentos cs ON cs.id=e.id_calculo_segmento_entrada AND cs.id_calculo_jornada=c.id
    WHERE j.id_personal=990017 AND j.id_estacion=$station AND j.fecha_jornada_local='$p02DateSql' ORDER BY p.revision_numero DESC LIMIT 1")->fetch_assoc();
[$p02LateHttp,$p02LateBody]=portalHttp($base.'/asistencia','POST',json_encode(['date'=>$p02Date,'worker_id'=>990017]),['Cookie: '.$cookie,'Content-Type: application/json','X-Requested-With: XMLHttpRequest','X-CSRF-TOKEN: '.$csrf]);
$p02LateHtml=json_decode($p02LateBody,true)['html']??'';preg_match('~<tr data-worker-id="990017">(.*?)</tr>~su',$p02LateHtml,$p02LateRowMatch);$p02LateRow=$p02LateRowMatch[1]??'';
$p02LateChecks=[
    'canonical_batch'=>($p02LateCli['status']??null)==='EXECUTED'&&($p02LateM11['status']??null)==='EXECUTED'
        &&($p02LateM11Auto['estado_retardo_automatico']??null)==='PROVISIONAL'
        &&($p02LateM11Auto['indicacion_retardo_provisional']??null)==='POSIBLE_RETARDO',
    'current_j2_and_entry_link'=>is_array($p02LateSql)&&($p02LateSql['estado_retardo_automatico']??null)==='PROVISIONAL'
        &&(int)($p02LateSql['evaluation_calculation_id']??0)===(int)($p02LateSql['calculation_id']??-1)
        &&(int)($p02LateSql['evaluation_entry_id']??0)===(int)($p02LateSql['id_marcacion_entrada']??-1)
        &&(int)($p02LateSql['id_politica_m11']??0)>0
        &&(int)($p02LateSql['delta_llegada_segundos']??0)>(int)($p02LateSql['tolerancia_retardo_segundos']??PHP_INT_MAX),
    'j1_j2_no_exit'=>is_array($p02LateSql)&&in_array($p02LateSql['j1_status']??null,['PARTIAL_MISSING_OUT','PENDING_SYNC_COMPLETION'],true)
        &&in_array($p02LateSql['j2_status']??null,['PARTIAL_DATA','PENDING_SYNC'],true)
        &&$p02LateSql['id_marcacion_entrada']!==null&&$p02LateSql['id_marcacion_salida']===null
        &&$p02LateSql['segundos_trabajados_totales']===null,
    'portal_displays_open_journey_and_provisional_lateness'=>$p02LateHttp===200
        &&str_contains($p02LateRow,'Pendiente de revisión')&&str_contains($p02LateRow,'Posible retardo')
        &&!str_contains($p02LateRow,'Puntualidad:')
        &&str_contains($p02LateRow,$p02LateEntryLocal->format('H:i'))&&!str_contains($p02LateRow,'Falta')
        &&!str_contains($p02LateRow,'Sincronización pendiente'),
];
$p02LateFailures=array_keys(array_filter($p02LateChecks,static fn(bool $passed):bool=>!$passed));
echo 'M11_RETARDO_PENDING_EXIT_SQL_HTTP '.json_encode(['sql'=>$p02LateSql,'http'=>$p02LateHttp,'row'=>strip_tags($p02LateRow),'checks'=>$p02LateChecks,'failures'=>$p02LateFailures]).PHP_EOL;
if($p02LateFailures!==[])$strictFailures=array_merge($strictFailures,array_map(static fn(string $failure):string=>'M11_PENDING_EXIT_'.$failure,$p02LateFailures));
else echo 'M11_RETARDO_PENDING_EXIT_SQL_HTTP_PASS '.json_encode(['evaluation_id'=>$p02LateSql['evaluation_id'],'calculation_id'=>$p02LateSql['calculation_id'],'http'=>$p02LateHttp,'j1'=>$p02LateSql['j1_status'],'j2'=>$p02LateSql['j2_status']]).PHP_EOL;

// P04: a historical no-policy journey uses the API's canonical legacy J1
// path. Invalid reported timezone is naturally flagged by HTTP ingestion;
// the server still resolves its registered UTC device timezone, preserving
// both original events while J1 refuses to classify either as a slot.
$p04EntryLocal=new DateTimeImmutable($p04Date.' 08:00:00',new DateTimeZone('UTC'));
$p04ExitLocal=new DateTimeImmutable($p04Date.' 16:00:00',new DateTimeZone('UTC'));
$p04EntryUtc=$p04EntryLocal->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s\\Z');
$p04ExitUtc=$p04ExitLocal->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s\\Z');
$p04Telemetry=evidence($service,$db,$coveragePhysical,'2026-10-05 00:00:00','2026-10-06 03:00:00','P04',null,'2026-10-01 00:00:00');
$p04Device=(int)$p04Telemetry['device'];$p04DeviceUuid='SYNTH_P04';$p04DeviceGeneration='GEN_P04';
$p04CredentialKey='T09-P04-CREDENTIAL';$p04CredentialSecret=bin2hex(random_bytes(24));$p04CredentialHash=password_hash($p04CredentialSecret,PASSWORD_BCRYPT);$p04CreatedAt=gmdate('Y-m-d H:i:s');
$p04Credential=$db->prepare("INSERT INTO op_rh_v2_dispositivo_credenciales(id_dispositivo,credential_key,secret_hash,valido_desde,valido_hasta,estado,creado_at) VALUES(?,?,?,'2020-01-01',NULL,'ACTIVE',?)");
$p04Credential->bind_param('isss',$p04Device,$p04CredentialKey,$p04CredentialHash,$p04CreatedAt);$p04Credential->execute();$p04Credential->close();
$db->query("UPDATE op_rh_v2_dispositivos SET timezone='UTC' WHERE id=$p04Device");
$db->query("INSERT INTO op_rh_v2_dispositivo_identidad_personal(id_dispositivo,referencia_externa_personal,id_personal,valido_desde,valido_hasta,es_activo) VALUES($p04Device,'synthetic-p04-worker',990012,'2020-01-01',NULL,1)");
ingestT09ForDate(1,$p04Date,$p04DeviceUuid,$p04CredentialKey,$p04CredentialSecret,$p04DeviceGeneration,'T09-P04-AMBIGUOUS',true,'synthetic-p04-worker',$p04EntryUtc,'Invalid/Reported');
ingestT09ForDate(2,$p04Date,$p04DeviceUuid,$p04CredentialKey,$p04CredentialSecret,$p04DeviceGeneration,'T09-P04-AMBIGUOUS',false,'synthetic-p04-worker',$p04ExitUtc,'Invalid/Reported');
$p04ScheduleDiagnostic=(new ScheduleResolutionService($db))->resolveSchedule(990012,$coverageLocality,$p04Date);
$p04CoverageDiagnostic=(new WorkplaceCoverageService($db))->resolveWorkerEffective(990012,$p04Date,['principal_type'=>'SERVICE','service_id'=>'journey-local','system_uid'=>posix_geteuid(),'stations'=>[$station,$coverageLocality]]);
echo 'P04_CANONICAL_INPUT_DIAGNOSTIC '.json_encode(['schedule_status'=>$p04ScheduleDiagnostic['estado_jornada']??null,'schedule_reason'=>$p04ScheduleDiagnostic['reason']??null,'effective_coverage'=>$p04CoverageDiagnostic]).PHP_EOL;
$p04Cli=$runCliFor(990012,$p04Date,$coverageLocality);
$p04DateSql=$db->real_escape_string($p04Date);
$p04Sql=$db->query("SELECT j.id AS shift_id,p.id AS j1_id,p.revision_numero,p.estado_pareo AS j1_status,
        s.estado_segmento,s.id_marcacion_entrada,s.id_marcacion_salida,
        a.rol_marcacion,a.id_marcacion_cruda,m.event_uuid,m.ocurrido_at_utc,m.validation_flags,
        c.id AS j2_id,c.estado_calculo AS j2_status,c.segundos_trabajados_totales,
        (SELECT COUNT(*) FROM op_rh_v2_marcaciones_crudas raw WHERE raw.id_personal_resuelto=990012 AND raw.event_uuid LIKE 'T09-P04-AMBIGUOUS-%') AS original_event_count
    FROM op_rh_v2_jornadas_programadas j
    JOIN op_rh_v2_pareos_jornada p ON p.id_jornada_programada=j.id AND p.supercedido_por_id IS NULL
    JOIN op_rh_v2_pareos_segmentos s ON s.id_pareo_jornada=p.id AND s.ordinal_segmento=1
    LEFT JOIN op_rh_v2_pareos_marcaciones_asociadas a ON a.id_pareo_jornada=p.id
    LEFT JOIN op_rh_v2_marcaciones_crudas m ON m.id=a.id_marcacion_cruda
    JOIN op_rh_v2_calculos_jornada c ON c.id_pareo_jornada=p.id AND c.id_jornada_programada=j.id
        AND c.revision_numero=(SELECT MAX(c2.revision_numero) FROM op_rh_v2_calculos_jornada c2 WHERE c2.id_jornada_programada=j.id AND c2.id_pareo_jornada=p.id)
    WHERE j.id_personal=990012 AND j.id_estacion=$coverageLocality AND j.fecha_jornada_local='$p04DateSql'
    ORDER BY p.revision_numero DESC,a.id ASC LIMIT 2")->fetch_all(MYSQLI_ASSOC);
[$p04Cookie,$p04Csrf]=$loginFixture(990010);
[$p04Http,$p04Body]=portalHttp($base.'/asistencia','POST',json_encode(['date'=>$p04Date,'worker_id'=>990012]),['Cookie: '.$p04Cookie,'Content-Type: application/json','X-Requested-With: XMLHttpRequest','X-CSRF-TOKEN: '.$p04Csrf]);
$p04Html=json_decode($p04Body,true)['html']??'';$p04RowMatch=[];preg_match('~<tr data-worker-id="990012">(.*?)</tr>~su',$p04Html,$p04RowMatch);$p04Row=$p04RowMatch[1]??'';$p04Badge='';
if(preg_match('~<span\\b[^>]*class="[^"]*checador-attendance-status-badge[^"]*"[^>]*>(.*?)</span>~su',$p04Row,$p04BadgeMatch)===1)$p04Badge=trim(preg_replace('/\\s+/u',' ',strip_tags($p04BadgeMatch[1]))??'');
$p04Cells=[];preg_match_all('~<td\\b[^>]*>(.*?)</td>~su',$p04Row,$p04Cells);$p04PunchCells=array_slice($p04Cells[1]??[],1,4);
$p04NoPunchSlots=count($p04PunchCells)===4
    &&substr_count(strip_tags($p04Row),'Marcación sin clasificar')===2
    &&str_contains(strip_tags($p04Row),'08:00')&&str_contains(strip_tags($p04Row),'16:00');
$p04EvidenceVisible=str_contains($p04Html,'T09-P04-AMBIGUOUS-1')&&str_contains($p04Html,'T09-P04-AMBIGUOUS-2');
$p04Checks=[
    'canonical_cli_executed'=>($p04Cli['status']??null)==='EXECUTED'&&($p04Cli['j1_algorithm']??'')==='v2.4-p1',
    'persisted_ambiguous_pairing'=>count($p04Sql)===2&&($p04Sql[0]['j1_status']??'')==='AMBIGUOUS_PAIRING'&&($p04Sql[0]['estado_segmento']??'')==='AMBIGUOUS_PAIRING',
    'original_events_conserved'=>count($p04Sql)===2&&(int)($p04Sql[0]['original_event_count']??0)===2
        &&str_contains((string)($p04Sql[0]['validation_flags']??''),'INVALID_TIMEZONE_REPORTED')
        &&str_contains((string)($p04Sql[1]['validation_flags']??''),'INVALID_TIMEZONE_REPORTED'),
    'ambiguous_segment_not_confirmed_as_slots'=>count($p04Sql)===2&&($p04Sql[0]['estado_segmento']??'')==='AMBIGUOUS_PAIRING',
    'portal_http_200'=>$p04Http===200,
    'badge_pending_review'=>$p04Badge==='Pendiente de revisión',
    'no_entry_or_exit_displayed'=>$p04NoPunchSlots,
    'original_events_visible_in_detail'=>$p04EvidenceVisible,
    'no_absence_or_false_sync'=>!str_contains($p04Row,'Falta')&&!str_contains($p04Row,'Sincronización pendiente'),
];
$p04Failures=array_keys(array_filter($p04Checks,static fn(bool $passed):bool=>!$passed));
echo 'P04_SQL_READBACK '.json_encode($p04Sql).PHP_EOL;
echo 'P04_HTTP_READBACK '.json_encode(['http'=>$p04Http,'date'=>$p04Date,'badge'=>$p04Badge,'events_visible'=>$p04EvidenceVisible,'row'=>strip_tags($p04Row)]).PHP_EOL;
echo 'P04_ASSERTIONS '.json_encode(['checks'=>$p04Checks,'failures'=>$p04Failures]).PHP_EOL;
if($p04Failures!==[])$strictFailures=array_merge($strictFailures,array_map(static fn(string $failure):string=>'P04_'.$failure,$p04Failures));
else echo 'P04_AMBIGUOUS_PUNCHES_PASS '.json_encode(['j1_id'=>$p04Sql[0]['j1_id'],'events'=>array_column($p04Sql,'event_uuid'),'http'=>$p04Http,'badge'=>$p04Badge]).PHP_EOL;

// P06/P07: raw biometrics without a scheduled shift and on a confirmed rest
// day remain visible as observations only. No J1/J2 rows are seeded or inferred.
$observedTelemetry=evidence($service,$db,$physical,"$date 00:00:00","$date 23:00:00",'M01-OBSERVED');
$observedDevice=(int)$observedTelemetry['device'];$observedUuid='SYNTH_M01-OBSERVED';$observedGeneration='GEN_M01-OBSERVED';
$observedKey='T09-M01-OBSERVED-CREDENTIAL';$observedSecret=bin2hex(random_bytes(24));$observedHash=password_hash($observedSecret,PASSWORD_BCRYPT);
$observedCredential=$db->prepare("INSERT INTO op_rh_v2_dispositivo_credenciales(id_dispositivo,credential_key,secret_hash,valido_desde,valido_hasta,estado,creado_at) VALUES(?,?,?,'2020-01-01',NULL,'ACTIVE',?)");
$observedCredential->bind_param('isss',$observedDevice,$observedKey,$observedHash,$now);$observedCredential->execute();$observedCredential->close();
$db->query("UPDATE op_rh_v2_dispositivos SET timezone='UTC' WHERE id=$observedDevice");
$observedIdentity=$db->prepare("INSERT INTO op_rh_v2_dispositivo_identidad_personal(id_dispositivo,referencia_externa_personal,id_personal,valido_desde,valido_hasta,es_activo) VALUES(?,?,?,'2020-01-01',NULL,1),(?,?,?,'2020-01-01',NULL,1)");
$observedWorkerRest='synthetic-day-off-worker';$observedWorkerUnscheduled='synthetic-unscheduled-worker';$observedRestId=990016;$observedUnscheduledId=990015;
$observedIdentity->bind_param('isiisi',$observedDevice,$observedWorkerRest,$observedRestId,$observedDevice,$observedWorkerUnscheduled,$observedUnscheduledId);$observedIdentity->execute();$observedIdentity->close();
ingestT09ForDate(1,$date,$observedUuid,$observedKey,$observedSecret,$observedGeneration,'T09-DAY-OFF',true,$observedWorkerRest,"$date".'T14:28:55Z');
ingestT09ForDate(2,$date,$observedUuid,$observedKey,$observedSecret,$observedGeneration,'T09-UNSCHEDULED',true,$observedWorkerUnscheduled,"$date".'T14:29:11Z');
$observedScenarios=[
    990015=>['uuid'=>'T09-UNSCHEDULED-2','local'=>'08:29','utc'=>$date.' 14:29:11','schedule'=>'UNSCHEDULED','badge'=>'Sin horario asignado'],
    990016=>['uuid'=>'T09-DAY-OFF-1','local'=>'08:28','utc'=>$date.' 14:28:55','schedule'=>'DAY_OFF','badge'=>'Marcación en descanso'],
];
$observedFailures=[];$observedResults=[];
foreach($observedScenarios as $workerId=>$expected){
    $workerDateSql=$db->real_escape_string($date);
    $raw=$db->query("SELECT id,event_uuid,id_personal_resuelto,metodo_captura,ocurrido_at_utc,source_timestamp_raw
        FROM op_rh_v2_marcaciones_crudas WHERE id_personal_resuelto=$workerId AND event_uuid='".$db->real_escape_string($expected['uuid'])."' LIMIT 1")->fetch_assoc();
    $schedule=(new ScheduleResolutionService($db))->resolveSchedule((int)$workerId,$station,$date);
    $scheduleCount=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_jornadas_programadas WHERE id_personal=$workerId AND id_estacion=$station AND fecha_jornada_local='$workerDateSql'")->fetch_assoc()['n'];
    $pairingCount=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_pareos_jornada p JOIN op_rh_v2_jornadas_programadas j ON j.id=p.id_jornada_programada WHERE j.id_personal=$workerId AND j.id_estacion=$station AND j.fecha_jornada_local='$workerDateSql'")->fetch_assoc()['n'];
    $calculationCount=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_calculos_jornada c JOIN op_rh_v2_jornadas_programadas j ON j.id=c.id_jornada_programada WHERE j.id_personal=$workerId AND j.id_estacion=$station AND j.fecha_jornada_local='$workerDateSql'")->fetch_assoc()['n'];
    $associatedCount=$raw?(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_pareos_marcaciones_asociadas WHERE id_marcacion_cruda=".(int)$raw['id'])->fetch_assoc()['n']:-1;
    [$http,$body]=portalHttp($base.'/asistencia','POST',json_encode(['date'=>$date,'worker_id'=>(int)$workerId]),['Cookie: '.$cookie,'Content-Type: application/json','X-Requested-With: XMLHttpRequest','X-CSRF-TOKEN: '.$csrf]);
    $html=json_decode($body,true)['html']??'';$rowMatch=[];preg_match('~<tr data-worker-id="'.(int)$workerId.'">(.*?)</tr>~su',$html,$rowMatch);$row=$rowMatch[1]??'';$badge='';
    if(preg_match('~<span\\b[^>]*class="[^"]*checador-attendance-status-badge[^"]*"[^>]*>(.*?)</span>~su',$row,$badgeMatch)===1)$badge=trim(preg_replace('/\\s+/u',' ',strip_tags($badgeMatch[1]))??'');
    $cells=[];preg_match_all('~<td\\b[^>]*>(.*?)</td>~su',$row,$cells);$entryCell=strip_tags($cells[1][1]??'');
    $checks=[
        'ingested_biometric'=>is_array($raw)&&(int)$raw['id_personal_resuelto']===(int)$workerId&&$raw['metodo_captura']==='BIOMETRIC'
            &&$raw['event_uuid']===$expected['uuid']&&$raw['ocurrido_at_utc']===$expected['utc']&&$raw['source_timestamp_raw']!==null,
        'schedule_resolution'=>$schedule['estado_jornada']===$expected['schedule'],
        'no_manufactured_journey'=>$scheduleCount===0&&$pairingCount===0&&$calculationCount===0&&$associatedCount===0,
        'portal_http_200'=>$http===200,
        'observed_local_time'=>str_contains($entryCell,$expected['local'])
            &&!str_contains($entryCell,'Observada')&&!str_contains($entryCell,'Primera marcación observada'),
        'clear_operational_status'=>$badge===$expected['badge'],
        'no_absence_or_sync_claim'=>!str_contains($row,'Falta')&&!str_contains($row,'Sincronización pendiente'),
    ];
    $failures=array_keys(array_filter($checks,static fn(bool $passed):bool=>!$passed));
    if($failures!==[])$observedFailures=array_merge($observedFailures,array_map(static fn(string $failure):string=>'WORKER_'.$workerId.'_'.$failure,$failures));
    $observedResults[(int)$workerId]=['sql'=>$raw,'schedule'=>$schedule['estado_jornada']??null,'counts'=>['journeys'=>$scheduleCount,'j1'=>$pairingCount,'j2'=>$calculationCount,'associations'=>$associatedCount],
        'http'=>$http,'entry'=>trim($entryCell),'badge'=>$badge,'checks'=>$checks,'failures'=>$failures];
}
echo 'UNSCHEDULED_AND_DAY_OFF_SQL_HTTP '.json_encode($observedResults).PHP_EOL;
if($observedFailures!==[])$strictFailures=array_merge($strictFailures,$observedFailures);
else echo "UNSCHEDULED_PUNCH_VISIBLE_PASS\nDAY_OFF_PUNCH_VISIBLE_PASS\n";

echo 'STRICT_E2E_ASSERTIONS '.json_encode(['failures'=>$strictFailures]).PHP_EOL;
if($strictFailures!==[])throw new RuntimeException('STRICT_E2E_ASSERTIONS_FAILED '.json_encode($strictFailures));
