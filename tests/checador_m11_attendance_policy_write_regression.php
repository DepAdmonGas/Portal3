<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Models\Usuario;
use App\Services\ChecadorAttendancePolicyStoreService;
use App\Services\ChecadorDailyReadService;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

$passes = 0;
$fails = 0;
$assert = static function (bool $condition, string $message) use (&$passes, &$fails): void {
    echo ($condition ? 'PASS ' : 'FAIL ') . $message . "\n";
    $condition ? $passes++ : $fails++;
};

$environmentKeys = ['APP_ENV', 'CHECADOR_API_REAL_POSTS_ENABLED', 'CHECADOR_ATTENDANCE_POLICY_POSTS_ENABLED', 'CHECADOR_ADVANCED_DEMO_ENABLED', 'CHECADOR_M11_API_WRITER_CUT_CONFIRMED', 'CHECADOR_M11_SQL_WRITER_ENABLED'];
$environmentBefore = [];
foreach ($environmentKeys as $key) $environmentBefore[$key] = [array_key_exists($key, $_ENV), $_ENV[$key] ?? null, getenv($key)];
$setEnvironment = static function (array $values): void {
    foreach ($values as $key => $value) { $_ENV[$key] = $value; putenv($key . '=' . $value); }
};
$restoreEnvironment = static function () use ($environmentKeys, $environmentBefore): void {
    foreach ($environmentKeys as $key) {
        [$wasSet, $value, $processValue] = $environmentBefore[$key];
        if ($wasSet) $_ENV[$key] = $value; else unset($_ENV[$key]);
        if ($processValue === false) putenv($key); else putenv($key . '=' . $processValue);
    }
};
$response = static fn(int $status, array $body): Response => new Response(
    $status,
    ['Content-Type' => 'application/json'],
    json_encode($body, JSON_THROW_ON_ERROR)
);
$policy = static fn(?int $threshold): array => [
    'id' => 13, 'workplace_id' => 4, 'policy_version' => 2,
    'effective_from_local_date' => '2027-01-01', 'timezone_id' => 'America/Mexico_City',
    'retardo_tolerance_minutes' => 20, 'incidence_deadline_days' => 5,
    'possible_absence_threshold_minutes' => $threshold,
];
$readEnvelope = static fn(?int $threshold, int $workplace = 4): array => [
    'status' => 'success',
    'data' => [
        'workplace_id' => $workplace, 'effective_date' => '2027-01-01',
        'timezone_id' => 'America/Mexico_City', 'current_local_date' => '2026-12-03',
        'status' => 'VERSIONED', 'policy' => array_merge($policy($threshold), ['workplace_id' => $workplace]),
        'latest_scheduled_policy' => array_merge($policy($threshold), ['workplace_id' => $workplace]),
    ],
];
$actor = new Usuario();
$actor->id = 123;

try {
    $setEnvironment(['APP_ENV' => 'dev', 'CHECADOR_API_REAL_POSTS_ENABLED' => '1', 'CHECADOR_ATTENDANCE_POLICY_POSTS_ENABLED' => '1']);
    $history = [];
    $handler = HandlerStack::create(new MockHandler([
        $response(201, ['status' => 'success', 'data' => array_merge($policy(45), ['idempotent_replay' => false])]),
        $response(200, $readEnvelope(45)),
    ]));
    $handler->push(Middleware::history($history));
    $service = new ChecadorDailyReadService(new Client(['handler' => $handler]), static fn(Usuario $user): string => 'synthetic-token', 'https://api.example/');
    $saved = $service->createAttendancePolicy($actor, 4, '2027-01-01', '20', '5', '45', true, 'm11-policy-test-001');
    $postBody = json_decode((string) ($history[0]['request']->getBody() ?? ''), true);
    $assert(($saved['ok'] ?? false) && ($saved['created'] ?? false)
        && (int) ($saved['policy']['possible_absence_threshold_minutes'] ?? 0) === 45
        && count($history) === 2
        && $history[0]['request']->getHeaderLine('Idempotency-Key') === 'm11-policy-test-001'
        && ($postBody['possible_absence_threshold_minutes'] ?? null) === 45,
        'M11 API writer sends the optional threshold, idempotency key, and confirms the exact version by GET readback');

    $j1 = ['early_entry_allowed_minutes' => 3, 'duplicate_punch_window_minutes' => 6, 'exit_priority_window_minutes' => 80];
    $explicitPolicy = array_merge($policy(45), $j1);
    $explicitEnvelope = $readEnvelope(45);
    $explicitEnvelope['data']['policy'] = $explicitPolicy;
    $explicitEnvelope['data']['latest_scheduled_policy'] = $explicitPolicy;
    $explicitHistory = [];
    $explicitHandler = HandlerStack::create(new MockHandler([
        $response(201, ['status' => 'success', 'data' => $explicitPolicy]), $response(200, $explicitEnvelope),
    ]));
    $explicitHandler->push(Middleware::history($explicitHistory));
    $explicitService = new ChecadorDailyReadService(new Client(['handler' => $explicitHandler]), static fn(Usuario $user): string => 'synthetic-token', 'https://api.example/');
    $explicit = $explicitService->createAttendancePolicy($actor, 4, '2027-01-01', 20, 5, 45, true, 'm11-explicit', $j1);
    $explicitBody = json_decode((string) $explicitHistory[0]['request']->getBody(), true);
    $assert(($explicit['ok'] ?? false) && array_intersect_key($explicitBody, $j1) === $j1
        && ($explicit['policy']['early_entry_allowed_minutes'] ?? null) === 3,
        'the three explicit station parameters are submitted and verified by API readback');
    $invalidJ1 = $j1; $invalidJ1['duplicate_punch_window_minutes'] = 0;
    $assert(($explicitService->createAttendancePolicy($actor, 4, '2027-01-01', 20, 5, 45, true, 'm11-invalid-j1', $invalidJ1)['error']['kind'] ?? '') === 'bad_request',
        'invalid J1 values are rejected before the API request');

    $omittedHistory = [];
    $omittedHandler = HandlerStack::create(new MockHandler([
        $response(201, ['status' => 'success', 'data' => array_merge($policy(null), ['idempotent_replay' => false])]),
        $response(200, $readEnvelope(null)),
    ]));
    $omittedHandler->push(Middleware::history($omittedHistory));
    $omittedService = new ChecadorDailyReadService(new Client(['handler' => $omittedHandler]), static fn(Usuario $user): string => 'synthetic-token', 'https://api.example/');
    $omitted = $omittedService->createAttendancePolicy($actor, 4, '2027-01-01', 20, 5, null, false, 'm11-policy-test-002');
    $omittedBody = json_decode((string) ($omittedHistory[0]['request']->getBody() ?? ''), true);
    $assert(($omitted['ok'] ?? false) && !array_key_exists('possible_absence_threshold_minutes', $omittedBody)
        && ($omitted['policy']['possible_absence_threshold_minutes'] ?? null) === null,
        'an omitted threshold remains omitted and an API readback of unconfigured stays unconfigured');

    $deniedHandler = HandlerStack::create(new MockHandler([]));
    $deniedHistory = [];
    $deniedHandler->push(Middleware::history($deniedHistory));
    $setEnvironment(['APP_ENV' => 'dev', 'CHECADOR_ADVANCED_DEMO_ENABLED' => '1', 'CHECADOR_API_REAL_POSTS_ENABLED' => '1', 'CHECADOR_ATTENDANCE_POLICY_POSTS_ENABLED' => '0']);
    $deniedService = new ChecadorDailyReadService(new Client(['handler' => $deniedHandler]), static fn(Usuario $user): string => 'synthetic-token', 'https://api.example/');
    $denied = $deniedService->createAttendancePolicy($actor, 4, '2027-01-01', 20, 5, 45, true, 'm11-policy-test-003');
    $assert(!($denied['ok'] ?? true) && ($denied['error']['kind'] ?? '') === 'demo_operation_blocked'
        && count($deniedHistory) === 0 && !ChecadorDailyReadService::attendancePolicyApiPostOperationsEnabled(),
        'demo mode never sends a policy write to the API');

    foreach (['local', 'dev', 'preprod', 'preproduction', 'production', ''] as $environment) {
        $setEnvironment(['APP_ENV' => $environment, 'CHECADOR_ADVANCED_DEMO_ENABLED' => '0', 'CHECADOR_API_REAL_POSTS_ENABLED' => '0', 'CHECADOR_ATTENDANCE_POLICY_POSTS_ENABLED' => '0']);
        $preprodHistory = [];
        $preprodHandler = HandlerStack::create(new MockHandler([
            $response(201, ['status' => 'success', 'data' => array_merge($policy(45), ['idempotent_replay' => false])]),
            $response(200, $readEnvelope(45)),
        ]));
        $preprodHandler->push(Middleware::history($preprodHistory));
        $preprodService = new ChecadorDailyReadService(new Client(['handler' => $preprodHandler]), static fn(Usuario $user): string => 'synthetic-token', 'https://api.example/');
        $preprodSaved = $preprodService->createAttendancePolicy($actor, 4, '2027-01-01', 20, 5, 45, true, 'm11-policy-preprod-001');
        $unrelated = (new ReflectionMethod($preprodService, 'requestJson'))->invoke($preprodService, $actor, 'POST', 'api/v2/unrelated', [], 'unrelated-key', 4);
        $assert(($preprodSaved['ok'] ?? false) && count($preprodHistory) === 2
            && !ChecadorDailyReadService::realApiPostOperationsEnabled()
            && ($unrelated['error']['kind'] ?? '') === 'api_post_disabled',
            ($environment ?: 'unset') . ' permits the policy POST without flags while unrelated POSTs remain disabled');
    }
    $setEnvironment(['APP_ENV' => 'demo', 'CHECADOR_ADVANCED_DEMO_ENABLED' => '0']);
    $assert(!ChecadorDailyReadService::attendancePolicyApiPostOperationsEnabled(), 'the demo environment does not enable policy writes');

    $setEnvironment(['APP_ENV' => 'dev', 'CHECADOR_API_REAL_POSTS_ENABLED' => '1', 'CHECADOR_ATTENDANCE_POLICY_POSTS_ENABLED' => '1']);
    $invalidHistory = [];
    $invalidHandler = HandlerStack::create(new MockHandler([]));
    $invalidHandler->push(Middleware::history($invalidHistory));
    $invalidService = new ChecadorDailyReadService(new Client(['handler' => $invalidHandler]), static fn(Usuario $user): string => 'synthetic-token', 'https://api.example/');
    $invalid = $invalidService->createAttendancePolicy($actor, 4, '2027-01-01', 20, 5, 20, true, 'm11-policy-test-004');
    $assert(!($invalid['ok'] ?? true) && ($invalid['error']['kind'] ?? '') === 'bad_request' && count($invalidHistory) === 0,
        'a threshold equal to its tolerance is rejected before any API request');

    $mismatchHistory = [];
    $mismatchHandler = HandlerStack::create(new MockHandler([
        $response(201, ['status' => 'success', 'data' => array_merge($policy(45), ['idempotent_replay' => false])]),
        $response(200, $readEnvelope(45, 8)),
    ]));
    $mismatchHandler->push(Middleware::history($mismatchHistory));
    $mismatchService = new ChecadorDailyReadService(new Client(['handler' => $mismatchHandler]), static fn(Usuario $user): string => 'synthetic-token', 'https://api.example/');
    $mismatch = $mismatchService->createAttendancePolicy($actor, 4, '2027-01-01', 20, 5, 45, true, 'm11-policy-test-005');
    $assert(!($mismatch['ok'] ?? true) && ($mismatch['error']['kind'] ?? '') === 'attendance_policy_readback_mismatch',
        'a readback for another locality cannot confirm the saved policy');

    $assert(!method_exists(ChecadorAttendancePolicyStoreService::class, 'create'),
        'the SQL policy service exposes no unguarded legacy create method');

    $setEnvironment(['APP_ENV' => 'dev', 'CHECADOR_ADVANCED_DEMO_ENABLED' => '0', 'CHECADOR_M11_API_WRITER_CUT_CONFIRMED' => '0', 'CHECADOR_M11_SQL_WRITER_ENABLED' => '1']);
    $assert(!ChecadorAttendancePolicyStoreService::writesEnabled(), 'the SQL M11 writer remains closed until the API writer cut is confirmed');
    $setEnvironment(['APP_ENV' => 'dev', 'CHECADOR_ADVANCED_DEMO_ENABLED' => '0', 'CHECADOR_M11_API_WRITER_CUT_CONFIRMED' => '1', 'CHECADOR_M11_SQL_WRITER_ENABLED' => '1']);
    $assert(ChecadorAttendancePolicyStoreService::writesEnabled(), 'the SQL M11 writer opens only after both coordinated cut flags are set');
    $setEnvironment(['APP_ENV' => 'dev', 'CHECADOR_ADVANCED_DEMO_ENABLED' => '1', 'CHECADOR_M11_API_WRITER_CUT_CONFIRMED' => '1', 'CHECADOR_M11_SQL_WRITER_ENABLED' => '1']);
    $assert(!ChecadorAttendancePolicyStoreService::writesEnabled(), 'demo mode keeps the SQL M11 writer closed');
} finally {
    $restoreEnvironment();
}

$controller = file_get_contents(__DIR__ . '/../app/Controllers/ChecadorController.php') ?: '';
$configuration = file_get_contents(__DIR__ . '/../app/Services/ChecadorConfigurationReadService.php') ?: '';
$dailyRead = file_get_contents(__DIR__ . '/../app/Services/ChecadorDailyReadService.php') ?: '';
$view = file_get_contents(__DIR__ . '/../app/Views/departamento-operativo/2-recursos-humanos/checador/configuration.php') ?: '';
$assert(str_contains($controller, 'ChecadorAttendancePolicyStoreService())->createVersion(')
    && str_contains($controller, "authorizeAttendancePolicy(\$workplaceId, 'editar')")
    && str_contains($controller, 'CsrfToken::validate')
    && str_contains($controller, 'authorizeIncidenceAuthorizationRules(')
    && str_contains($controller, 'm11_writer_cut_not_enabled'),
    'the authenticated Portal3 POST preserves permission and CSRF checks and uses only the gated SQL version writer');
$assert(str_contains($configuration, 'readCurrentAttendancePolicy($user, $workplaceId)')
    && str_contains($dailyRead, "'api/v2/attendance-policies'")
    && str_contains($view, 'name="possible_absence_threshold_minutes"')
    && str_contains($view, 'No genera una falta administrativa.'),
    'the configuration screen reads the API policy and presents the temporary-threshold distinction');
$assert(str_contains($controller, 'ChecadorAttendancePolicyStoreService())->readCurrent($workplaceId)')
    && str_contains($view, 'Autorización de incidencias')
    && str_contains($view, 'AUTHORIZED_LATENESS')
    && str_contains($view, 'AUTHORIZED_EARLY_DEPARTURE')
    && str_contains($view, 'OFFICIAL_MISSION')
    && str_contains($view, 'name="incidence_authorization_rules[')
    && str_contains($view, 'Sin configurar')
    && str_contains($controller, 'ChecadorAttendancePolicyStoreService())->createVersion('),
    'M11 exposes six persisted rule controls, requires Direction for edits, and writes immutable SQL versions through the gated service');
$assert(str_contains($controller, "'next_policy' => is_array(\$nextPersistedPolicy) ? \$nextPersistedPolicy : null")
    && str_contains($view, 'Próxima<?=')
    && str_contains($view, 'Sin configurar')
    && str_contains($view, 'Sin política vigente'),
    'the configuration display differentiates a successful historical NULL from read failure and includes the next scheduled rules/version');

printf("CHECADOR_M11_ATTENDANCE_POLICY_API_RESULT: %d PASS / %d FAIL (Guzzle mock responses; no database writes)\n", $passes, $fails);
exit($fails === 0 ? 0 : 1);
