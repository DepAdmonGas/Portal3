<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
$api = dirname(__DIR__, 2) . '/portal-api-v.1.0.1';
require_once $api . '/tests/test_mariadb_isolation_guard.php';
$socket = TestMariaDbIsolationGuard::requireExplicitAuthorization($argv[1] ?? null);
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$verify = new mysqli('localhost', 'root', '', TestMariaDbIsolationGuard::SCHEMA, 0, $socket);
TestMariaDbIsolationGuard::assertConnection($verify, $socket);
$capsule = new Illuminate\Database\Capsule\Manager();
$capsule->addConnection(['driver'=>'mysql','unix_socket'=>$socket,'database'=>TestMariaDbIsolationGuard::SCHEMA,
    'username'=>'root','password'=>'','charset'=>'utf8mb4','collation'=>'utf8mb4_unicode_ci','prefix'=>''], 'default');
$capsule->setAsGlobal(); $capsule->bootEloquent();
echo "READY\n"; flush();
$result = (new App\Services\RolComodinesPortalWriterService())->transition(
    'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'CANCEL', 9001, [51,52], 'fixture', 'fixture-cancel-concurrent-001'
);
echo json_encode(['ok'=>$result['ok'] ?? false,'code'=>$result['code'] ?? null], JSON_THROW_ON_ERROR) . "\n";
