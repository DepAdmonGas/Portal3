<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

$socket = (string) ($argv[1] ?? '');
$deviceId = filter_var($argv[2] ?? null, FILTER_VALIDATE_INT);
$requestUuid = (string) ($argv[3] ?? '');
$actorId = filter_var($argv[4] ?? null, FILTER_VALIDATE_INT);
$locality = filter_var($argv[5] ?? null, FILTER_VALIDATE_INT);
$csrfMode = (string) ($argv[6] ?? 'valid');
$gate = (string) ($argv[7] ?? '');
if ($socket === '' || $deviceId === false || $deviceId < 1 || $requestUuid === '' || $actorId === false || $actorId < 1
    || $locality === false || $locality < 1 || !in_array($csrfMode, ['valid','invalid'], true)) exit(2);

$capsule = new Illuminate\Database\Capsule\Manager();
$capsule->addConnection(['driver'=>'mysql','unix_socket'=>$socket,'database'=>'checador_batch_isolated_v1',
    'username'=>'root','password'=>'','charset'=>'utf8mb4','collation'=>'utf8mb4_unicode_ci','prefix'=>''], 'default');
$capsule->setAsGlobal(); $capsule->bootEloquent();
$_SESSION = [];
App\Core\Session::set('usuario', ['id'=>$actorId]); App\Core\Auth::forget();
$token = App\Core\CsrfToken::token();
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = [
    '_csrf_token' => $csrfMode === 'valid' ? $token : 'invalid-csrf-token',
    'workplace_id' => (string)$locality,
    'candidate' => '990001:' . $deviceId,
    'request_uuid' => $requestUuid,
    'reason' => 'OTHER',
];
$_GET = [];
if ($gate !== '') {
    $readyPath = $gate . '.' . $requestUuid . '.ready';
    file_put_contents($readyPath, "ready\n", FILE_APPEND | LOCK_EX);
    $deadline = microtime(true) + 10;
    while (!is_file($gate . '.go') && microtime(true) < $deadline) usleep(10000);
    if (!is_file($gate . '.go')) exit(3);
}
register_shutdown_function(static function (): void {
    file_put_contents('php://stderr', 'CONTROLLER_STATUS=' . http_response_code() . "\n");
});
(new App\Controllers\ChecadorController())->temporaryAccessDirect();
