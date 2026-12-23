<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
$api = dirname(__DIR__, 2) . '/portal-api-v.1.0.1';
require_once $api . '/tests/test_mariadb_isolation_guard.php';
require_once $api . '/modelo/v2/TemporaryAccessPinIssuanceV11.php';
require_once $api . '/modelo/v2/TemporaryAccessV2Service.php';

$socket = (string) ($argv[1] ?? '');
$gate = (string) ($argv[2] ?? '');
$operation = (string) ($argv[3] ?? '');
$requestUuid = strtolower((string) ($argv[4] ?? ''));
$pin = (string) ($argv[5] ?? '');
$validationUuid = strtolower((string) ($argv[6] ?? ''));
$deviceId = filter_var($argv[7] ?? null, FILTER_VALIDATE_INT);
if ($socket === '' || $gate === '' || !in_array($operation, ['cancel', 'consume'], true)
    || !preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D', $requestUuid)
    || !preg_match('/\A[0-9]{6}\z/D', $pin) || $deviceId === false || $deviceId < 1
    || !preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D', $validationUuid)) exit(2);

$socket = TestMariaDbIsolationGuard::requireExplicitAuthorization($socket);
$db = new mysqli('localhost', 'root', '', TestMariaDbIsolationGuard::SCHEMA, 0, $socket);
TestMariaDbIsolationGuard::assertConnection($db, $socket);
$db->set_charset('utf8mb4');

if ($operation === 'cancel') {
    $capsule = new Illuminate\Database\Capsule\Manager();
    $capsule->addConnection([
        'driver' => 'mysql', 'unix_socket' => $socket, 'database' => TestMariaDbIsolationGuard::SCHEMA,
        'username' => 'root', 'password' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '',
    ], 'default');
    $capsule->setAsGlobal();
    $capsule->bootEloquent();
    $_SESSION = [];
    App\Core\Session::set('usuario', ['id' => 9003]);
    App\Core\Auth::forget();
}

$readyPath = $gate . '.' . getmypid() . '.ready';
file_put_contents($readyPath, "ready\n", LOCK_EX);
$deadline = microtime(true) + 10;
while (!is_file($gate . '.go') && microtime(true) < $deadline) usleep(10000);
if (!is_file($gate . '.go')) exit(3);

if ($operation === 'cancel') {
    putenv('CHECADOR_M08_HUMAN_WRITER=PORTAL3');
    $result = (new App\Services\ChecadorTemporaryAccessSqlService())->action(
        App\Models\Usuario::findOrFail(9003), 51, $requestUuid, 'cancel'
    );
    $out = ['ok' => ($result['ok'] ?? false) === true, 'kind' => $result['error']['kind'] ?? null];
} else {
    $result = (new TemporaryAccessV2Service())->validatePin($db, $deviceId, 41, 'synthetic-portal3-sql-worker', $pin, $validationUuid);
    $out = ['ok' => ($result['success'] ?? false) === true, 'status' => $result['status'] ?? null];
}

echo json_encode($out, JSON_UNESCAPED_SLASHES) . "\n";
$db->close();
