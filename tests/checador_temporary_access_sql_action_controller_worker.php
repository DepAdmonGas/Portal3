<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

$socket = (string) ($argv[1] ?? '');
$method = (string) ($argv[2] ?? '');
$requestUuid = strtolower((string) ($argv[3] ?? ''));
$actorId = filter_var($argv[4] ?? null, FILTER_VALIDATE_INT);
$locality = filter_var($argv[5] ?? null, FILTER_VALIDATE_INT);
$gate = (string) ($argv[6] ?? '');
if ($socket === '' || !in_array($method, ['authorize', 'reject', 'cancel'], true)
    || !preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D', $requestUuid)
    || $actorId === false || $actorId < 1 || $locality === false || $locality < 1) exit(2);

$capsule = new Illuminate\Database\Capsule\Manager();
$capsule->addConnection([
    'driver' => 'mysql', 'unix_socket' => $socket, 'database' => 'checador_batch_isolated_v1',
    'username' => 'root', 'password' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '',
], 'default');
$capsule->setAsGlobal();
$capsule->bootEloquent();
$_SESSION = [];
App\Core\Session::set('usuario', ['id' => $actorId]);
App\Core\Auth::forget();
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI'] = '/departamento-operativo/recursos-humanos/checador/acceso-temporal/' . $requestUuid . '/' . $method;
$_POST = [
    '_csrf_token' => App\Core\CsrfToken::token(),
    'workplace_id' => (string) $locality,
    'confirm_action' => '1',
];
$_GET = [];
if ($gate !== '') {
    $readyPath = $gate . '.' . getmypid() . '.ready';
    file_put_contents($readyPath, "ready\n", LOCK_EX);
    $deadline = microtime(true) + 10;
    while (!is_file($gate . '.go') && microtime(true) < $deadline) usleep(10000);
    if (!is_file($gate . '.go')) exit(3);
}

register_shutdown_function(static function (): void {
    $feedback = App\Core\Session::get('checador_temporary_access_feedback');
    echo json_encode(['feedback' => is_array($feedback) ? $feedback : null], JSON_UNESCAPED_SLASHES);
    file_put_contents('php://stderr', 'CONTROLLER_STATUS=' . http_response_code() . "\n");
});

$controller = new App\Controllers\ChecadorController();
match ($method) {
    'authorize' => $controller->temporaryAccessAuthorize($requestUuid),
    'reject' => $controller->temporaryAccessReject($requestUuid),
    'cancel' => $controller->temporaryAccessCancel($requestUuid),
};
