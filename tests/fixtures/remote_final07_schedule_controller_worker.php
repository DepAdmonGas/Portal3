<?php

declare(strict_types=1);

use App\Controllers\ChecadorRemoteAttendanceController;
use App\Core\Auth;
use App\Core\Database;
use App\Services\ChecadorRemoteAttendanceService;
use Illuminate\Database\Capsule\Manager as Capsule;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

foreach (['DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD'] as $key) {
    $value = getenv($key);
    if (!is_string($value) || $value === '') exit(2);
    $_ENV[$key] = $value;
}
if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'remote_final07_test'
    || getenv('DB_HOST') !== '127.0.0.1') exit(2);

$_ENV['APP_ENV'] = 'testing';
$_ENV['CHECADOR_ADVANCED_DEMO_ENABLED'] = '0';
putenv('APP_ENV=testing');
putenv('CHECADOR_ADVANCED_DEMO_ENABLED=0');
Database::initialize();
$server = Capsule::connection()->selectOne('SELECT DATABASE() AS db, @@hostname AS host, @@datadir AS datadir');
$expectedServerHost = getenv('REMOTE_FINAL07_EXPECTED_HOST') ?: 'remote-final07-isolated';
$expectedDataDir = getenv('REMOTE_FINAL07_EXPECTED_DATADIR');
if (($server->db ?? '') !== 'remote_final07_test' || ($server->host ?? '') !== $expectedServerHost
    || ($expectedDataDir !== false && rtrim((string) ($server->datadir ?? ''), '/') !== rtrim($expectedDataDir, '/'))) exit(2);

$encoded = getenv('REMOTE_FINAL07_CONTROLLER_PAYLOAD') ?: '';
$payload = json_decode(base64_decode($encoded, true) ?: '', true);
if (!is_array($payload)) exit(2);
$csrf = str_repeat('a', 64);
$_SESSION = ['usuario' => ['id' => 9090], '_csrf_token' => $csrf, '_csrf_token_time' => time()];
$_POST = $payload;
$_GET = [];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_X_CSRF_TOKEN'] = $csrf;
Auth::forget();

$permission = static fn(int $actor, int $workplace): array => [
    'allowed' => $actor === 9090 && ($workplace === 0 || in_array($workplace, [1, 6], true)),
    'validity_supported' => true,
    'principal_type' => 'POSITION',
    'principal_id' => 25,
    'grant_id' => 25,
];
$scope = static function (int $workplace): array {
    $places = [['id' => 1, 'nombre' => 'Localidad sintética central'], ['id' => 6, 'nombre' => 'Localidad sintética norte']];
    return [
        'allowed' => $workplace === 0 || in_array($workplace, [1, 6], true),
        'workplaces' => $workplace === 0 ? $places : array_values(array_filter(
            $places, static fn(array $place): bool => $place['id'] === $workplace
        )),
    ];
};
$roster = static fn(int $workplace, string $timezone, string $today): array => ['status' => 'ready', 'workers' => []];
$timezone = static fn(int $workplace, ?string $date = null): ?string =>
    in_array($workplace, [1, 6], true) ? 'America/Mexico_City' : null;
$clock = static function (): DateTimeImmutable {
    $now = Capsule::connection()->selectOne('SELECT UTC_TIMESTAMP(6) AS now_utc')->now_utc;
    return new DateTimeImmutable((string) $now, new DateTimeZone('UTC'));
};
$service = new ChecadorRemoteAttendanceService($permission, $scope, $roster, $timezone, $clock);
$controller = new ChecadorRemoteAttendanceController($service);
if (getenv('REMOTE_FINAL07_CONTROLLER_ACTION') === 'directory') {
    $controller->data();
}
$controller->saveSchedule();
