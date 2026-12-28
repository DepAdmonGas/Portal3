<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/Services/ChecadorRemoteSourcePolicyAdapter.php';
require_once __DIR__ . '/../app/Services/ChecadorApiRemoteSourcePolicyAdapter.php';
require_once __DIR__ . '/../app/Services/ChecadorPortalCaptureClient.php';
require_once __DIR__ . '/../app/Services/ChecadorRemoteSourcePolicyService.php';

use App\Services\ChecadorApiRemoteSourcePolicyAdapter;
use App\Services\ChecadorPortalCaptureClient;

$passed = 0;
$failed = 0;
$assert = static function (bool $condition, string $label) use (&$passed, &$failed): void {
    if ($condition) { $passed++; echo "PASS {$label}\n"; }
    else { $failed++; echo "FAIL {$label}\n"; }
};
$keys = [
    'APP_ENV', 'CHECADOR_PORTAL_CAPTURE_ENABLED', 'CHECADOR_PORTAL_CAPTURE_PROD_ENABLED',
    'CHECADOR_API_BASE_URL', 'CHECADOR_PORTAL_CAPTURE_PROD_API_BASE_URL',
    'CHECADOR_PORTAL_CAPTURE_SERVICE_HMAC_SECRET', 'CHECADOR_PORTAL_CAPTURE_PROD_SERVICE_HMAC_SECRET',
    'CHECADOR_REMOTE_SOURCE_POLICY_API_ENABLED', 'CHECADOR_REMOTE_SOURCE_POLICY_PROD_API_ENABLED',
    'CHECADOR_REMOTE_SOURCE_POLICY_PROD_API_BASE_URL',
    'CHECADOR_REMOTE_SOURCE_POLICY_SERVICE_HMAC_SECRET', 'CHECADOR_REMOTE_SOURCE_POLICY_PROD_SERVICE_HMAC_SECRET',
];
$saved = [];
foreach ($keys as $key) $saved[$key] = [array_key_exists($key, $_ENV), $_ENV[$key] ?? null, getenv($key)];
$setEnv = static function (string $key, ?string $value): void {
    if ($value === null) { unset($_ENV[$key]); putenv($key); return; }
    $_ENV[$key] = $value;
    putenv($key . '=' . $value);
};
$callPrivateStatic = static function (string $class, string $method, mixed ...$args): mixed {
    return (new ReflectionMethod($class, $method))->invoke(null, ...$args);
};

try {
    $setEnv('APP_ENV', 'production');
    $setEnv('CHECADOR_PORTAL_CAPTURE_PROD_ENABLED', null);
    $assert(!ChecadorPortalCaptureClient::enabled(), 'telegram_capture_production_gate_defaults_off');
    $setEnv('CHECADOR_PORTAL_CAPTURE_PROD_ENABLED', '1');
    $assert(ChecadorPortalCaptureClient::enabled(), 'telegram_capture_requires_production_gate');
    $setEnv('CHECADOR_PORTAL_CAPTURE_PROD_API_BASE_URL', 'https://api.example.invalid');
    $setEnv('CHECADOR_PORTAL_CAPTURE_PROD_SERVICE_HMAC_SECRET', str_repeat('p', 40));
    $assert($callPrivateStatic(ChecadorPortalCaptureClient::class, 'configuredApiBase') === 'https://api.example.invalid',
        'telegram_capture_accepts_public_https_production_base');
    $assert($callPrivateStatic(ChecadorPortalCaptureClient::class, 'configuredServiceSecret') === str_repeat('p', 40),
        'telegram_capture_uses_separate_production_hmac_key');
    $setEnv('CHECADOR_PORTAL_CAPTURE_PROD_API_BASE_URL', 'http://api.example.invalid');
    $assert($callPrivateStatic(ChecadorPortalCaptureClient::class, 'configuredApiBase') === null,
        'telegram_capture_rejects_plain_http_production_base');
    $setEnv('CHECADOR_PORTAL_CAPTURE_PROD_API_BASE_URL', 'https://127.0.0.1:8080');
    $assert($callPrivateStatic(ChecadorPortalCaptureClient::class, 'configuredApiBase') === null,
        'telegram_capture_rejects_loopback_production_base');

    $setEnv('CHECADOR_REMOTE_SOURCE_POLICY_PROD_API_ENABLED', null);
    $assert(!ChecadorApiRemoteSourcePolicyAdapter::enabled(), 'source_policy_production_gate_defaults_off');
    $setEnv('CHECADOR_REMOTE_SOURCE_POLICY_PROD_API_ENABLED', '1');
    $setEnv('CHECADOR_REMOTE_SOURCE_POLICY_PROD_API_BASE_URL', 'https://api.example.invalid');
    $setEnv('CHECADOR_REMOTE_SOURCE_POLICY_SERVICE_HMAC_SECRET', str_repeat('l', 40));
    $setEnv('CHECADOR_REMOTE_SOURCE_POLICY_PROD_SERVICE_HMAC_SECRET', str_repeat('p', 40));
    $assert(ChecadorApiRemoteSourcePolicyAdapter::enabled(), 'source_policy_production_gate_is_explicit');
    $assert($callPrivateStatic(ChecadorApiRemoteSourcePolicyAdapter::class, 'configuredApiBase') === 'https://api.example.invalid',
        'source_policy_production_uses_https_profile_base');
    $assert($callPrivateStatic(ChecadorApiRemoteSourcePolicyAdapter::class, 'configuredServiceSecret') === str_repeat('p', 40),
        'source_policy_production_key_is_separate_from_local_key');
    $setEnv('CHECADOR_REMOTE_SOURCE_POLICY_PROD_API_BASE_URL', 'https://10.0.0.8');
    $assert($callPrivateStatic(ChecadorApiRemoteSourcePolicyAdapter::class, 'configuredApiBase') === null,
        'source_policy_production_rejects_private_ip_base');
    $setEnv('CHECADOR_REMOTE_SOURCE_POLICY_PROD_API_BASE_URL', 'https://api.example.invalid');

    $assert($callPrivateStatic(ChecadorApiRemoteSourcePolicyAdapter::class, 'validApprovalRef', 'RH-APPROVAL-2026-001')
        && !$callPrivateStatic(ChecadorApiRemoteSourcePolicyAdapter::class, 'validApprovalRef', 'short'),
        'portal3_approval_reference_matches_api_length_and_character_contract');
    $assert($callPrivateStatic(ChecadorApiRemoteSourcePolicyAdapter::class, 'validReason', 'Motivo documentado')
        && !$callPrivateStatic(ChecadorApiRemoteSourcePolicyAdapter::class, 'validReason', 'x'),
        'portal3_reason_matches_api_minimum_and_maximum');
    $assert($callPrivateStatic(ChecadorApiRemoteSourcePolicyAdapter::class, 'validIdempotencyKey', str_repeat('a', 48))
        && !$callPrivateStatic(ChecadorApiRemoteSourcePolicyAdapter::class, 'validIdempotencyKey', str_repeat('a', 65))
        && !$callPrivateStatic(ChecadorApiRemoteSourcePolicyAdapter::class, 'validIdempotencyKey', 'policy~invalid'),
        'portal3_idempotency_key_matches_api_character_and_length_contract');
    $assert($callPrivateStatic(App\Services\ChecadorRemoteSourcePolicyService::class, 'validApprovalRef', 'RH-APPROVAL-2026-001')
        && !$callPrivateStatic(App\Services\ChecadorRemoteSourcePolicyService::class, 'validApprovalRef', 'invalid space'),
        'portal3_local_policy_service_rejects_values_api_would_reject');
    $view = file_get_contents(__DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/remote-attendance.php') ?: '';
    $script = file_get_contents(__DIR__ . '/../public/assets/js/departamento-operativo/2-recursos-humanos/checador.remote-attendance.init.js') ?: '';
    $assert(str_contains($view, 'maxlength="80"') && str_contains($view, 'pattern="[A-Za-z0-9._:/-]{8,80}"')
        && str_contains($script, 'reasonValue.length < 5'),
        'modal_validation_matches_addendum_without_changing_history_rendering');

    $setEnv('APP_ENV', 'local');
    $setEnv('CHECADOR_PORTAL_CAPTURE_ENABLED', '1');
    $setEnv('CHECADOR_API_BASE_URL', 'http://127.0.0.1:8080');
    $setEnv('CHECADOR_PORTAL_CAPTURE_SERVICE_HMAC_SECRET', str_repeat('l', 40));
    $assert(ChecadorPortalCaptureClient::enabled()
        && $callPrivateStatic(ChecadorPortalCaptureClient::class, 'configuredApiBase') === 'http://127.0.0.1:8080',
        'existing_local_capture_profile_is_preserved');
} finally {
    foreach ($saved as $key => [$existed, $value, $processValue]) {
        if ($existed) $_ENV[$key] = $value; else unset($_ENV[$key]);
        if (is_string($processValue)) putenv($key . '=' . $processValue); else putenv($key);
    }
}

printf("REMOTE_CAPTURE_PRODUCTION_COMPATIBILITY=%d/%d failed=%d\n", $passed, $passed + $failed, $failed);
exit($failed === 0 ? 0 : 1);
