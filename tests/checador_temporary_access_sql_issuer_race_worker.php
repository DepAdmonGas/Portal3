<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

$socket = (string) ($argv[1] ?? '');
$gate = (string) ($argv[2] ?? '');
$uuid = (string) ($argv[3] ?? '');
$device = filter_var($argv[4] ?? null, FILTER_VALIDATE_INT);
if ($socket === '' || $gate === '' || $uuid === '' || $device === false || $device < 1) exit(2);
$capsule = new Illuminate\Database\Capsule\Manager();
$capsule->addConnection(['driver'=>'mysql','unix_socket'=>$socket,'database'=>'checador_batch_isolated_v1',
    'username'=>'root','password'=>'','charset'=>'utf8mb4','collation'=>'utf8mb4_unicode_ci','prefix'=>''], 'default');
$capsule->setAsGlobal(); $capsule->bootEloquent();
$_SESSION = [];
App\Core\Session::set('usuario', ['id'=>9003]); App\Core\Auth::forget();
$user = App\Models\Usuario::findOrFail(9003);
echo "READY\n"; flush();
$deadline = microtime(true) + 10;
while (!is_file($gate) && microtime(true) < $deadline) usleep(10000);
if (!is_file($gate)) exit(3);
$out = (new App\Services\ChecadorTemporaryAccessSqlService())
    ->issueDirectAuthorization($user, 51, $device, 990001, $uuid, 'OTHER');
echo json_encode(['ok'=>(bool)($out['ok'] ?? false), 'kind'=>$out['error']['kind'] ?? 'issued'], JSON_THROW_ON_ERROR) . "\n";
