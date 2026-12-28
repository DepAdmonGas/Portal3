<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Models\Usuario;
use App\Services\ChecadorEmployeeRemoteAttendanceService;
use App\Services\ChecadorPortalCaptureClient;

$passed = 0;
$failed = 0;
$assert = static function (bool $condition, string $label) use (&$passed, &$failed): void {
    if ($condition) { $passed++; echo "PASS {$label}\n"; }
    else { $failed++; echo "FAIL {$label}\n"; }
};
$keys = [
    'APP_ENV', 'CHECADOR_PORTAL_CAPTURE_ENABLED', 'CHECADOR_PORTAL_CAPTURE_PREPROD_ENABLED',
    'CHECADOR_PORTAL_CAPTURE_PROD_ENABLED', 'CHECADOR_API_BASE_URL',
    'CHECADOR_PORTAL_CAPTURE_PREPROD_API_BASE_URL', 'CHECADOR_PORTAL_CAPTURE_PROD_API_BASE_URL',
    'CHECADOR_PORTAL_CAPTURE_SERVICE_HMAC_SECRET', 'CHECADOR_PORTAL_CAPTURE_PREPROD_SERVICE_HMAC_SECRET',
    'CHECADOR_PORTAL_CAPTURE_PROD_SERVICE_HMAC_SECRET', 'CHECADOR_REMOTE_ATTENDANCE_TELEGRAM_PREPROD_ENABLED',
    'CHECADOR_REMOTE_ATTENDANCE_TELEGRAM_PREPROD_BOT_TOKEN',
    'CHECADOR_REMOTE_ATTENDANCE_TELEGRAM_PREPROD_TEST_USER_IDS',
    'CHECADOR_REMOTE_ATTENDANCE_TELEGRAM_PREPROD_TEST_CHAT_ID',
];
$saved = [];
foreach ($keys as $key) $saved[$key] = [array_key_exists($key, $_ENV), $_ENV[$key] ?? null, getenv($key)];
$setEnv = static function (string $key, ?string $value): void {
    if ($value === null) { unset($_ENV[$key]); putenv($key); return; }
    $_ENV[$key] = $value;
    putenv($key . '=' . $value);
};
$readPrivateStatic = static fn(string $method): mixed =>
    (new ReflectionMethod(ChecadorPortalCaptureClient::class, $method))->invoke(null);

try {
    $user = new Usuario();
    $user->id = 9901;
    $setEnv('APP_ENV', 'preprod');
    foreach (array_slice($keys, 1) as $key) $setEnv($key, null);
    $setEnv('CHECADOR_PORTAL_CAPTURE_PROD_ENABLED', '1');
    $setEnv('CHECADOR_PORTAL_CAPTURE_PROD_API_BASE_URL', 'https://prod.example.invalid');
    $setEnv('CHECADOR_PORTAL_CAPTURE_PROD_SERVICE_HMAC_SECRET', str_repeat('p', 40));
    $assert(!ChecadorPortalCaptureClient::enabled(), 'preproduction_capture_gate_defaults_off');

    $setEnv('CHECADOR_PORTAL_CAPTURE_PREPROD_ENABLED', '1');
    $setEnv('CHECADOR_PORTAL_CAPTURE_PREPROD_API_BASE_URL', 'https://preprod.example.invalid');
    $setEnv('CHECADOR_PORTAL_CAPTURE_PREPROD_SERVICE_HMAC_SECRET', str_repeat('s', 40));
    $assert(ChecadorPortalCaptureClient::enabled(), 'preprod_alias_selects_only_preproduction_gate');
    $assert($readPrivateStatic('configuredApiBase') === 'https://preprod.example.invalid',
        'preproduction_profile_uses_its_explicit_https_base');
    $assert($readPrivateStatic('configuredServiceSecret') === str_repeat('s', 40),
        'preproduction_profile_uses_its_dedicated_hmac_secret');

    $calls = [];
    $client = new ChecadorPortalCaptureClient(
        static function (string $url, array $headers, string $body) use (&$calls): array {
            $calls[] = compact('url', 'headers', 'body');
            return [201, json_encode([
                'operation_uuid' => '6f7e6e5a-83d2-4c8c-a89f-94fb17996001', 'status' => 'PENDING',
            ], JSON_THROW_ON_ERROR)];
        },
        static fn(Usuario $account): string => 'eyJhbGciOiJIUzI1NiJ9.e30.Zml4dHVyZS1zaWduYXR1cmU',
        static fn(): int => 1797953400,
        static fn(): string => str_repeat('a', 32)
    );
    $response = $client->createOperation($user, 'capture-preprod-test-key-0001');
    $assert(!empty($response['ok']) && count($calls) === 1
        && $calls[0]['url'] === 'https://preprod.example.invalid/api/v2/portal-capture/operations',
        'preproduction_capture_uses_injected_transport_and_never_calls_live_api');
    $headers = $calls[0]['headers'] ?? [];
    $findHeader = static function (array $headers, string $name): string {
        foreach ($headers as $header) if (str_starts_with($header, $name . ': ')) return substr($header, strlen($name) + 2);
        return '';
    };
    $timestamp = $findHeader($headers, 'X-Portal-Service-Timestamp');
    $nonce = $findHeader($headers, 'X-Portal-Service-Nonce');
    $correlation = $findHeader($headers, 'X-Correlation-ID');
    $signature = $findHeader($headers, 'X-Portal-Service-Signature');
    $canonical = implode("\n", [
        'POST', '/api/v2/portal-capture/operations', $timestamp, $nonce,
        'capture-preprod-test-key-0001', $correlation, hash('sha256', (string) $calls[0]['body']),
    ]);
    $assert($signature === hash_hmac('sha256', $canonical, str_repeat('s', 40)),
        'preproduction_capture_signature_uses_preproduction_key');

    $setEnv('CHECADOR_PORTAL_CAPTURE_PREPROD_API_BASE_URL', 'http://preprod.example.invalid');
    $assert($readPrivateStatic('configuredApiBase') === null, 'preproduction_capture_rejects_plain_http');
    $setEnv('CHECADOR_PORTAL_CAPTURE_PREPROD_API_BASE_URL', 'https://127.0.0.1:8080');
    $assert($readPrivateStatic('configuredApiBase') === null, 'preproduction_capture_rejects_loopback_destination');
    $setEnv('CHECADOR_PORTAL_CAPTURE_PREPROD_API_BASE_URL', null);
    $assert($readPrivateStatic('configuredApiBase') === null, 'preproduction_capture_never_falls_back_to_production_base');
    $setEnv('CHECADOR_PORTAL_CAPTURE_PREPROD_SERVICE_HMAC_SECRET', null);
    $assert($readPrivateStatic('configuredServiceSecret') === null,
        'preproduction_capture_never_falls_back_to_production_hmac');

    $setEnv('APP_ENV', 'local');
    $setEnv('CHECADOR_PORTAL_CAPTURE_ENABLED', null);
    $assert(!ChecadorPortalCaptureClient::enabled(), 'local_profile_does_not_use_preproduction_gate');
    $setEnv('CHECADOR_API_BASE_URL', 'http://127.0.0.1:8080');
    $setEnv('CHECADOR_PORTAL_CAPTURE_SERVICE_HMAC_SECRET', str_repeat('l', 40));
    $setEnv('CHECADOR_PORTAL_CAPTURE_ENABLED', '1');
    $assert(ChecadorPortalCaptureClient::enabled()
        && $readPrivateStatic('configuredApiBase') === 'http://127.0.0.1:8080'
        && $readPrivateStatic('configuredServiceSecret') === str_repeat('l', 40),
        'existing_local_capture_profile_remains_unchanged');

    $setEnv('APP_ENV', 'preproduction');
    $setEnv('CHECADOR_REMOTE_ATTENDANCE_TELEGRAM_PREPROD_ENABLED', '1');
    $setEnv('CHECADOR_REMOTE_ATTENDANCE_TELEGRAM_PREPROD_BOT_TOKEN', null);
    $setEnv('CHECADOR_REMOTE_ATTENDANCE_TELEGRAM_PREPROD_TEST_USER_IDS', '9901');
    $setEnv('CHECADOR_REMOTE_ATTENDANCE_TELEGRAM_PREPROD_TEST_CHAT_ID', '9909');
    $assert(ChecadorEmployeeRemoteAttendanceService::preproductionTelegramTestChatId(9901) === null,
        'preproduction_telegram_requires_dedicated_bot_token');
    $setEnv('CHECADOR_REMOTE_ATTENDANCE_TELEGRAM_PREPROD_BOT_TOKEN', '123456:ABCDEFGHIJKLMNOPQRSTUVWXYZ_123456789');
    $setEnv('CHECADOR_REMOTE_ATTENDANCE_TELEGRAM_PREPROD_ENABLED', '0');
    $assert(ChecadorEmployeeRemoteAttendanceService::preproductionTelegramTestChatId(9901) === null,
        'preproduction_telegram_gate_defaults_off');
    $setEnv('CHECADOR_REMOTE_ATTENDANCE_TELEGRAM_PREPROD_ENABLED', '1');
    $assert(ChecadorEmployeeRemoteAttendanceService::preproductionTelegramTestChatId(9901) === 9909,
        'allowlisted_synthetic_account_routes_only_to_dedicated_test_chat');
    $assert(ChecadorEmployeeRemoteAttendanceService::preproductionTelegramTestChatId(9902) === null,
        'preproduction_telegram_rejects_accounts_outside_allowlist');
    $setEnv('CHECADOR_REMOTE_ATTENDANCE_TELEGRAM_PREPROD_TEST_CHAT_ID', '-9909');
    $assert(ChecadorEmployeeRemoteAttendanceService::preproductionTelegramTestChatId(9901) === null,
        'preproduction_telegram_rejects_group_or_invalid_destination');
    $setEnv('APP_ENV', 'production');
    $assert(ChecadorEmployeeRemoteAttendanceService::preproductionTelegramTestChatId(9901) === null,
        'production_never_uses_preproduction_telegram_destination');

    $service = file_get_contents(__DIR__ . '/../app/Services/ChecadorEmployeeRemoteAttendanceService.php') ?: '';
    $assert(str_contains($service, 'new TelegramService((string) $preproductionBotToken)')
        && str_contains($service, '$preproductionChatId ?? (int) $strict->chat_id')
        && !str_contains($service, 'new TelegramService($preproductionBotToken ?? telegramBotToken())'),
        'preproduction_telegram_does_not_fall_back_to_worker_chat_or_global_bot_token');
} finally {
    foreach ($saved as $key => [$existed, $value, $processValue]) {
        if ($existed) $_ENV[$key] = $value; else unset($_ENV[$key]);
        if (is_string($processValue)) putenv($key . '=' . $processValue); else putenv($key);
    }
}

printf("REMOTE_CAPTURE_PREPRODUCTION_PROFILE=%d/%d failed=%d\n", $passed, $passed + $failed, $failed);
exit($failed === 0 ? 0 : 1);
