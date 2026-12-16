<?php
declare(strict_types=1);
use App\Core\Auth;
use App\Models\Usuario;
use App\Services\ChecadorAdministrativeIncidenceSqlService;
use App\Services\ChecadorE2EIsolation;
use App\Services\ChecadorStationIncidenceResponsibilityPublicationService;
use App\Services\ChecadorStationIncidenceResponsibilityResolver;
use App\Services\ChecadorStationIncidenceResponsibilitySqlService;
use Illuminate\Database\Capsule\Manager as Capsule;
$root=(string)(getenv('AUTH03_PORTAL_SOURCE_ROOT')?:dirname(__DIR__,2));
require_once $root.'/vendor/autoload.php';
$socket=(string)(getenv('JOURNEY_BATCH_TEST_SOCKET')?:'');
$capsule=new Capsule();
$capsule->addConnection(['driver'=>'mysql','host'=>'localhost','port'=>3306,'database'=>'checador_batch_isolated_v1','username'=>'root','password'=>'','unix_socket'=>$socket,'charset'=>'utf8mb4','collation'=>'utf8mb4_unicode_ci','prefix'=>''],'default');
$capsule->setAsGlobal();$capsule->bootEloquent();
$db=Capsule::connection('default');
if(getenv('APP_ENV')!=='test'||getenv('CHECADOR_E2E_ISOLATED')!=='1'||$socket===''||!ChecadorE2EIsolation::currentConnectionVerified())throw new RuntimeException('ISOLATED_WORKER_CONNECTION_REQUIRED');
$payload=json_decode(base64_decode((string)($argv[2]??''),true)?:'',true,32,JSON_THROW_ON_ERROR);
$actorId=(int)($payload['actor_id']??0);
$_SESSION=['usuario'=>['id'=>$actorId]];Auth::forget();
$actor=Usuario::query()->find($actorId);if(!$actor)throw new RuntimeException('WORKER_ACTOR_NOT_FOUND');
$id=(int)$db->selectOne('SELECT CONNECTION_ID() AS id')->id;
echo "READY $id\n";flush();
switch((string)($argv[1]??'')){
 case 'create':
   $result=(new ChecadorAdministrativeIncidenceSqlService())->create($actor,1,565,'PERMISSION','2026-12-04','2026-12-04',(string)$payload['reason'],null,(string)$payload['idempotency_key']);break;
 case 'authorize':
   $preflight=(new ChecadorStationIncidenceResponsibilityResolver())->resolve('AUTHORIZE',1,'PERMISSION');
   $config=(new ChecadorStationIncidenceResponsibilitySqlService())->readEffectiveConfiguration(1,new DateTimeImmutable('now',new DateTimeZone('UTC')));
   $isolation=(array)$db->selectOne('SELECT @@tx_isolation AS value');
   $result=(new ChecadorAdministrativeIncidenceSqlService())->transition($actor,1,(string)$payload['uuid'],'authorize',1,null);
   $result['_test_debug']=['preflight'=>$preflight,'configuration'=>$config,'isolation'=>$isolation['value']??null];break;
 case 'publish':
   $result=(new ChecadorStationIncidenceResponsibilityPublicationService())->publish(1,$payload['rules'],(string)$payload['effective_from_utc'],(string)$payload['idempotency_key'],(string)$payload['reason'],(int)$payload['expected_version']);break;
 default:throw new RuntimeException('UNKNOWN_WORKER_ACTION');
}
echo 'RESULT '.json_encode($result,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n";flush();
