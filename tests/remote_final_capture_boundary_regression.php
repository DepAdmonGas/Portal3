<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/Services/ChecadorPortalCaptureClient.php';

$client = new ReflectionClass(App\Services\ChecadorPortalCaptureClient::class);
$method = $client->getMethod('isLocalApiBase');
$method->setAccessible(true);
$cases = [
    ['local loopback IPv4 HTTP', 'http://127.0.0.1:8081', true],
    ['local loopback IPv6 HTTPS', 'https://[::1]:8081', true],
    ['non-loopback test hostname', 'http://api.test:8081', false],
    ['public service endpoint', 'https://api.example.com', false],
    ['URL credentials', 'http://user:secret@127.0.0.1:8081', false],
    ['query string', 'http://127.0.0.1:8081?target=elsewhere', false],
    ['nested base path', 'http://127.0.0.1:8081/proxy', false],
];
$failures = 0;
foreach ($cases as [$name, $url, $expected]) {
    $actual = (bool) $method->invoke(null, $url);
    $pass = $actual === $expected;
    printf("%s %s\n", $pass ? 'PASS' : 'FAIL', $name);
    if (!$pass) $failures++;
}

$root = dirname(__DIR__);
$clientSource = file_get_contents($root . '/app/Services/ChecadorPortalCaptureClient.php');
$captureService = file_get_contents($root . '/app/Services/ChecadorEmployeeRemoteAttendanceService.php');
$controller = file_get_contents($root . '/app/Controllers/ChecadorEmployeeAttendanceController.php');
$javascript = file_get_contents($root . '/public/assets/js/home/mi-asistencia.init.js');
$assertions = [
    'client has exactly four narrow commands' => is_string($clientSource)
        && substr_count($clientSource, 'return $this->post(') === 4,
    'employee Telegram lookup uses strict current binding' => is_string($captureService)
        && str_contains($captureService, 'TokenTelegram::verifiedBindingForUser')
        && str_contains($captureService, 'new TelegramService()')
        && str_contains($captureService, 'return $telegram->sendMessage')
        && !str_contains($captureService, 'getChatId('),
    'raw marks are read for the own resolved worker only' => is_string($captureService)
        && str_contains($captureService, 'where(\'id_personal_resuelto\', (int) $context[\'worker_id\'])')
        && str_contains($captureService, 'private function recentOwnMarks')
        && str_contains($captureService, 'where(\'ocurrido_at_utc\', \'>=\', $cutoff)')
        && str_contains($captureService, 'effective_timezone')
        && str_contains($captureService, '\'history\' => $history[\'items\']')
        && !preg_match('/(?:insert|update|delete)\s*\([^\n]*op_rh_v2_marcaciones_crudas/i', $captureService),
    'browser never receives chat identifiers or direct API tokens' => is_string($javascript)
        && !str_contains($javascript, 'chat_id')
        && !str_contains($javascript, 'Authorization')
        && !str_contains($javascript, 'Math.random'),
    'Portal response maps API OTP to Telegram delivery, not JSON' => is_string($captureService)
        && str_contains($captureService, '$payload[\'otp\']')
        && str_contains($captureService, 'return $telegram->sendMessage')
        && is_string($controller)
        && !str_contains($controller, "['otp' =>"),
    'Portal maps capture rate limits to HTTP 429 with a Spanish message' => is_string($controller)
        && str_contains($controller, "'operation_rate_limit', 'challenge_rate_limit', 'challenge_limit' => 429")
        && str_contains($controller, 'Se alcanzó el límite de solicitudes de asistencia.'),
];
foreach ($assertions as $name => $pass) {
    printf("%s %s\n", $pass ? 'PASS' : 'FAIL', $name);
    if (!$pass) $failures++;
}
printf("SUMMARY %d PASS / %d FAIL\n", count($cases) + count($assertions) - $failures, $failures);
exit($failures === 0 ? 0 : 1);
