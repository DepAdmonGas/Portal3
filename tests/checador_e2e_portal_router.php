<?php
declare(strict_types=1);
$socket=(string)getenv('JOURNEY_BATCH_TEST_SOCKET');
require_once __DIR__.'/../vendor/autoload.php';
require_once getenv('E2E_API_ROOT').'/tests/test_mariadb_isolation_guard.php';
// The API test guard requires CLI; the HTTP harness checks the same effective
// fixture via the production E2E attestation before setting a test session.
$db=mysqli_init(); $db->real_connect('localhost','root','','checador_batch_isolated_v1',0,$socket);
$row=$db->query('SELECT DATABASE() AS db, @@socket AS socket, @@datadir AS datadir, @@port AS port, @@skip_networking AS skip_networking, @@pid_file AS pid_file, CURRENT_USER() AS principal')->fetch_assoc();
if (!\App\Services\ChecadorE2EIsolation::verify($row,$socket)) { http_response_code(503); exit('fixture identity denied'); }
$db->close();
ini_set('session.save_path',dirname($socket).'/sessions');
if (parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH)==='/__fixture/login') {
    $userId=filter_input(INPUT_GET,'user',FILTER_VALIDATE_INT) ?: 990001;
    if (!in_array($userId,[990001,990002,990010],true)) { http_response_code(403); exit('fixture identity denied'); }
    $authDb=mysqli_init(); $authDb->real_connect('localhost','root','','checador_batch_isolated_v1',0,$socket);
    $identity=$authDb->prepare('SELECT id,id_gas,estatus FROM tb_usuarios WHERE id=?');
    $identity->bind_param('i',$userId); $identity->execute(); $record=$identity->get_result()->fetch_assoc();
    $identity->close(); $authDb->close();
    if (!$record || (int)$record['estatus']!==0) { http_response_code(403); exit('fixture user unavailable'); }
    \App\Core\Session::init();
    \App\Core\Session::set('usuario',['id'=>$userId,'id_estacion'=>(int)$record['id_gas'],'nombre_estacion'=>'Synthetic T01','multiestacion'=>false]);
    \App\Core\Cookie::set('token', \App\Core\JWTService::createAccessToken(['sub'=>$userId,'nombre'=>'Synthetic']));
    header('Content-Type: application/json');
    echo json_encode(['csrf'=>\App\Core\CsrfToken::token()]);
    exit;
}
$_ENV['JWT_SECRET']='synthetic-portal-e2e-only-secret'; $_ENV['APP_ENV']='test'; $_ENV['DB_CONNECTION']='mysql'; $_ENV['DB_HOST']='localhost';
$_ENV['DB_PORT']='3306'; $_ENV['DB_DATABASE']='checador_batch_isolated_v1';
$_ENV['DB_USERNAME']='root'; $_ENV['DB_PASSWORD']='';
$_ENV['CHECADOR_API_BASE_URL']='http://127.0.0.1:18092';
$_ENV['CHECADOR_API_JWT_SECRET']=(string)getenv('JWT_SECRET');
$policyWritePath='/departamento-operativo/recursos-humanos/checador/configuracion/politica-asistencia';
if ((string)($_SERVER['REQUEST_METHOD']??'')==='POST'
    && parse_url((string)($_SERVER['REQUEST_URI']??''),PHP_URL_PATH)===$policyWritePath
    && getenv('APP_ENV')==='test' && getenv('CHECADOR_E2E_ISOLATED')==='1'
    && getenv('CHECADOR_E2E_ALLOW_M11_POLICY_WRITE')==='1') {
    // The explicit test-only request uses the existing development-only
    // controller gate while the process-level isolation attestation remains
    // APP_ENV=test and continues to protect the disposable socket profile.
    $_ENV['APP_ENV']='dev';
    $_ENV['CHECADOR_API_REAL_POSTS_ENABLED']='1';
    $_ENV['CHECADOR_ATTENDANCE_POLICY_POSTS_ENABLED']='1';
}
require __DIR__.'/../public/index.php';
