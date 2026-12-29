<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Core\RuntimeEnvironment;
use App\Services\ChecadorDailyAttendanceSqlReadService;

$passes = 0;
$fails = 0;
$assert = static function (bool $condition, string $message) use (&$passes, &$fails): void {
    echo ($condition ? 'PASS ' : 'FAIL ') . $message . "\n";
    $condition ? $passes++ : $fails++;
};

$savedServer = [array_key_exists('APP_ENV', $_SERVER), $_SERVER['APP_ENV'] ?? null];
$savedEnv = [array_key_exists('APP_ENV', $_ENV), $_ENV['APP_ENV'] ?? null];
$savedProcess = getenv('APP_ENV');
$setSources = static function (?string $server, ?string $env, string|false $process): void {
    if ($server === null) unset($_SERVER['APP_ENV']); else $_SERVER['APP_ENV'] = $server;
    if ($env === null) unset($_ENV['APP_ENV']); else $_ENV['APP_ENV'] = $env;
    putenv($process === false ? 'APP_ENV' : 'APP_ENV=' . $process);
};

$environmentMethod = new ReflectionMethod(ChecadorDailyAttendanceSqlReadService::class, 'environment');
$environmentMethod->setAccessible(true);
$safeEnvironmentClassMethod = new ReflectionMethod(ChecadorDailyAttendanceSqlReadService::class, 'safeEnvironmentClass');
$safeEnvironmentClassMethod->setAccessible(true);
$profileMethod = new ReflectionMethod(ChecadorDailyAttendanceSqlReadService::class, 'runtimeProfileDecision');
$profileMethod->setAccessible(true);
$productionConfig = [
    'driver' => 'mysql', 'database' => 'admongas_portal', 'host' => '82e9a5d.online-server.cloud',
    'port' => 3306, 'username' => 'fixture_sql_user',
];
$productionIdentity = (object) [
    'schema_name' => 'admongas_portal', 'server_hostname' => '82e9a5d.online-server.cloud',
    'server_port' => 3306, 'principal' => 'fixture_sql_user@localhost',
];

try {
    $setSources('prod', 'development', 'preprod');
    $legacyEnvironment = strtolower(trim((string) ($_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: '')));
    $legacyDecision = $profileMethod->invoke(null, $legacyEnvironment, $productionConfig, $productionIdentity);
    $httpResolution = RuntimeEnvironment::resolve('APP_ENV');
    $httpEnvironment = $environmentMethod->invoke(null);
    $httpDecision = $profileMethod->invoke(null, $httpEnvironment, $productionConfig, $productionIdentity);
    $assert($legacyEnvironment === 'development'
        && ($legacyDecision['reason'] ?? null) === 'environment_profile_not_approved'
        && $httpResolution === ['value' => 'prod', 'source' => 'server']
        && $httpEnvironment === 'prod' && ($httpDecision['profile'] ?? null) === 'production',
        'legacy $_ENV-first HTTP resolution reproduces the rejection; canonical server resolution approves the same authorized production identity');

    $setSources(null, null, 'prod');
    $cliResolution = RuntimeEnvironment::resolve('APP_ENV');
    $cliEnvironment = $environmentMethod->invoke(null);
    $cliDecision = $profileMethod->invoke(null, $cliEnvironment, $productionConfig, $productionIdentity);
    $assert($cliResolution === ['value' => 'prod', 'source' => 'process']
        && $cliEnvironment === 'prod' && ($cliDecision['profile'] ?? null) === 'production',
        'CLI process environment resolves to the same approved production profile');

    $setSources('preview', 'prod', 'prod');
    $unknownDecision = $profileMethod->invoke(null, RuntimeEnvironment::value('APP_ENV'), $productionConfig, $productionIdentity);
    $assert(RuntimeEnvironment::value('APP_ENV') === 'preview'
        && ($unknownDecision['profile'] ?? null) === null
        && ($unknownDecision['reason'] ?? null) === 'environment_profile_not_approved',
        'an unknown HTTP environment stays rejected even when lower-priority sources contain prod');

    $setSources('', '', 'production');
    $emptyFallback = RuntimeEnvironment::resolve('APP_ENV');
    $assert($emptyFallback === ['value' => 'production', 'source' => 'process'],
        'empty HTTP values do not mask a non-empty process environment');

    $assert($safeEnvironmentClassMethod->invoke(null, 'prod') === 'production'
        && $safeEnvironmentClassMethod->invoke(null, 'secret-or-unrecognized-value') === 'unknown',
        'failure diagnostics classify APP_ENV without logging its raw value');

    $rawPunchSource = file_get_contents(__DIR__ . '/../app/Services/ChecadorRawPunchReadService.php');
    $assert(is_string($rawPunchSource)
        && str_contains($rawPunchSource, "RuntimeEnvironment::value('APP_ENV')")
        && !str_contains($rawPunchSource, "\$_ENV['APP_ENV'] ?? getenv('APP_ENV')"),
        'raw punch report uses the same runtime environment resolver');
} finally {
    if ($savedServer[0]) $_SERVER['APP_ENV'] = $savedServer[1]; else unset($_SERVER['APP_ENV']);
    if ($savedEnv[0]) $_ENV['APP_ENV'] = $savedEnv[1]; else unset($_ENV['APP_ENV']);
    putenv($savedProcess === false ? 'APP_ENV' : 'APP_ENV=' . $savedProcess);
}

echo "SUMMARY {$passes} PASS / {$fails} FAIL (environment fixtures only; no database or HTTP writes)\n";
exit($fails === 0 ? 0 : 1);
